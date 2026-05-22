<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-cleanup-errors.log');

putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

$adminAddress = 'addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal';

// ============================================================================
// STEP 1: QUERY ADMIN WALLET UTXOS
// ============================================================================

$tmpFile = '/tmp/admin-utxos-cleanup-' . time() . '.json';
$cmd = "cardano-cli conway query utxo --address $adminAddress --mainnet --out-file $tmpFile 2>&1";
exec($cmd, $output, $returnCode);

if ($returnCode !== 0 || !file_exists($tmpFile)) {
    error_log("Failed to query admin UTxOs: " . implode("\n", $output));
    echo json_encode([
        'success' => false,
        'error' => 'Failed to query blockchain: ' . implode(' ', $output)
    ]);
    exit;
}

$utxos = json_decode(file_get_contents($tmpFile), true);
unlink($tmpFile);

if (empty($utxos)) {
    echo json_encode([
        'success' => false,
        'error' => 'No UTxOs found in admin wallet'
    ]);
    exit;
}

// ============================================================================
// STEP 2: IDENTIFY SMALL UTXOS (< 5 ADA)
// ============================================================================

$smallUtxos = [];
$largeUtxos = [];
$totalSmall = 0;

foreach ($utxos as $utxoKey => $utxo) {
    if (isset($utxo['value']['lovelace'])) {
        $lovelace = $utxo['value']['lovelace'];
        if ($lovelace < 5000000) {
            $smallUtxos[$utxoKey] = $lovelace;
            $totalSmall += $lovelace;
        } else {
            $largeUtxos[$utxoKey] = $lovelace;
        }
    }
}

if (empty($smallUtxos)) {
    echo json_encode([
        'success' => false,
        'error' => 'No small UTxOs found (all UTxOs are 5+ ADA)'
    ]);
    exit;
}

if (count($largeUtxos) < 1) {
    echo json_encode([
        'success' => false,
        'error' => 'Need at least 1 large UTxO (5+ ADA) to cover transaction fees'
    ]);
    exit;
}

// ============================================================================
// STEP 3: BUILD TRANSACTION TO ABSORB SMALL UTXOS
// ============================================================================

// Use all small UTxOs as inputs, plus one large UTxO for fees
$buildCmd = "cardano-cli conway transaction build";

// Add all small UTxOs as inputs
foreach ($smallUtxos as $utxoKey => $lovelace) {
    $buildCmd .= " --tx-in $utxoKey";
}

// Add one large UTxO for fees
$largeUtxoKey = array_keys($largeUtxos)[0];
$buildCmd .= " --tx-in $largeUtxoKey";

// Send everything back to admin address (will be combined into change output)
$buildCmd .= " --change-address $adminAddress";
$buildCmd .= " --mainnet";
$buildCmd .= " --out-file /tmp/cleanup.raw 2>&1";

exec($buildCmd, $buildOutput, $buildReturnCode);

if ($buildReturnCode !== 0) {
    $errorDetails = implode("\n", $buildOutput);
    error_log("Transaction build failed: " . $errorDetails);
    echo json_encode([
        'success' => false,
        'error' => 'Transaction build failed',
        'details' => $errorDetails
    ]);
    exit;
}

// ============================================================================
// STEP 4: SIGN TRANSACTION
// ============================================================================

$signCmd = "cardano-cli conway transaction sign";
$signCmd .= " --tx-body-file /tmp/cleanup.raw";
$signCmd .= " --signing-key-file /home/russell/Oracle_Project_v86/wallets/payment.skey";
$signCmd .= " --mainnet";
$signCmd .= " --out-file /tmp/cleanup.signed 2>&1";

exec($signCmd, $signOutput, $signReturnCode);

if ($signReturnCode !== 0) {
    echo json_encode([
        'success' => false,
        'error' => 'Transaction signing failed',
        'details' => implode("\n", $signOutput)
    ]);
    exit;
}

// ============================================================================
// STEP 5: SUBMIT TRANSACTION
// ============================================================================

$submitCmd = "cardano-cli conway transaction submit --mainnet --tx-file /tmp/cleanup.signed 2>&1";
exec($submitCmd, $submitOutput, $submitReturnCode);

if ($submitReturnCode !== 0) {
    echo json_encode([
        'success' => false,
        'error' => 'Transaction submission failed',
        'details' => implode("\n", $submitOutput)
    ]);
    exit;
}

// Extract TX hash
$txHashJson = shell_exec("cardano-cli conway transaction txid --tx-file /tmp/cleanup.signed");
$txHashData = json_decode($txHashJson, true);
$txHash = $txHashData['txhash'] ?? trim($txHashJson);

// ============================================================================
// SUCCESS RESPONSE
// ============================================================================

echo json_encode([
    'success' => true,
    'tx_hash' => $txHash,
    'small_utxos_absorbed' => count($smallUtxos),
    'total_small_ada' => round($totalSmall / 1000000, 2),
    'message' => 'Small UTxOs absorbed. They will be combined with change into larger UTxOs.',
    'cardanoscan_url' => 'https://cardanoscan.io/transaction/' . $txHash
]);
?>
