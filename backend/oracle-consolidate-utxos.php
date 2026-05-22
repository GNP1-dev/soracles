<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-consolidate-errors.log');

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

$tmpFile = '/tmp/admin-utxos-consolidate-' . time() . '.json';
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
// STEP 2: CALCULATE TOTAL BALANCE
// ============================================================================

$totalLovelace = 0;
$utxoKeys = [];

foreach ($utxos as $utxoKey => $utxo) {
    if (isset($utxo['value']['lovelace'])) {
        $totalLovelace += $utxo['value']['lovelace'];
        $utxoKeys[] = $utxoKey;
    }
}

if ($totalLovelace < 10000000) {
    echo json_encode([
        'success' => false,
        'error' => 'Insufficient balance for consolidation (minimum 10 ADA required)',
        'current_balance_ada' => $totalLovelace / 1000000
    ]);
    exit;
}

// Separate large and small UTxOs (threshold: 5 ADA for suitable collateral)
$largeUtxos = [];
$smallUtxos = [];
$totalLargeLovelace = 0;
$totalSmallLovelace = 0;

foreach ($utxos as $utxoKey => $utxo) {
    $lovelace = $utxo['value']['lovelace'];
    if ($lovelace >= 5000000) {
        $largeUtxos[$utxoKey] = $lovelace;
        $totalLargeLovelace += $lovelace;
    } else {
        $smallUtxos[$utxoKey] = $lovelace;
        $totalSmallLovelace += $lovelace;
    }
}

// ============================================================================
// STEP 3: BUILD CONSOLIDATION TRANSACTION (Reserve enough for min UTxO change)
// ============================================================================

// Reserve 2 ADA for fees + minimum UTxO change requirement
$reserve = 2000000;
$usableAmount = $totalLovelace - $reserve;

// Split into 2 equal outputs
$outputAmount = intval($usableAmount / 2);

// Sanity check
if ($outputAmount < 5000000) {
    echo json_encode([
        'success' => false,
        'error' => 'Insufficient balance for consolidation',
        'total_ada' => $totalLovelace / 1000000
    ]);
    exit;
}

$buildCmd = "cardano-cli conway transaction build";

// Add all UTxOs as inputs
foreach ($utxoKeys as $utxoKey) {
    $buildCmd .= " --tx-in $utxoKey";
}

// Create 2 equal outputs
$buildCmd .= " --tx-out \"$adminAddress+$outputAmount\"";
$buildCmd .= " --tx-out \"$adminAddress+$outputAmount\"";

$buildCmd .= " --change-address $adminAddress";
$buildCmd .= " --mainnet";
$buildCmd .= " --out-file /tmp/consolidate.raw 2>&1";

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
$signCmd .= " --tx-body-file /tmp/consolidate.raw";
$signCmd .= " --signing-key-file /home/russell/Oracle_Project_v86/wallets/payment.skey";
$signCmd .= " --mainnet";
$signCmd .= " --out-file /tmp/consolidate.signed 2>&1";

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

$submitCmd = "cardano-cli conway transaction submit --mainnet --tx-file /tmp/consolidate.signed 2>&1";
exec($submitCmd, $submitOutput, $submitReturnCode);

if ($submitReturnCode !== 0) {
    echo json_encode([
        'success' => false,
        'error' => 'Transaction submission failed',
        'details' => implode("\n", $submitOutput)
    ]);
    exit;
}

// Extract TX hash (cardano-cli now outputs JSON)
$txHashOutput = trim(shell_exec("cardano-cli conway transaction txid --tx-file /tmp/consolidate.signed"));
$txHashJson = json_decode($txHashOutput, true);
$txHash = $txHashJson['txhash'] ?? $txHashOutput;

// ============================================================================
// SUCCESS RESPONSE
// ============================================================================

echo json_encode([
    'success' => true,
    'tx_hash' => $txHash,
    'consolidated_from' => count($utxoKeys) . ' UTxOs',
    'consolidated_to' => '2 main UTxOs + change',
    'original_balance_ada' => round($totalLovelace / 1000000, 2),
    'each_output_ada' => 40,
    'note' => 'Small change UTxO created - use cleanup script if needed',
    'cardanoscan_url' => 'https://cardanoscan.io/transaction/' . $txHash
]);
?>
