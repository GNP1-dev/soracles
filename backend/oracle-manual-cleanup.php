<?php
session_start();

// Authentication check
if (!isset($_SESSION['oracle_admin_logged_in']) || $_SESSION['oracle_admin_logged_in'] !== true) {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-manual-cleanup-errors.log');

putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

// ============================================================================
// STEP 1: CHECK FOR USERS MARKED FOR REMOVAL
// ============================================================================

$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];

$cleanupThreshold = 300; // 5 minutes for testing (43200 for 12 hours in production)
$currentTime = time();

// Find users eligible for cleanup
$usersToRemove = [];
foreach ($leaderboard as $user) {
    if (isset($user['pending_removal']) && $user['pending_removal'] === true) {
        $markedTime = $user['removal_marked_at'] ?? 0;
        if (($currentTime - $markedTime) >= $cleanupThreshold) {
            $usersToRemove[] = $user['username'];
        }
    }
}

if (empty($usersToRemove)) {
    echo json_encode([
        'success' => false,
        'error' => 'No users eligible for cleanup',
        'message' => 'Either no users are marked for removal, or they haven\'t exceeded the 5-minute threshold yet.'
    ]);
    exit;
}

// ============================================================================
// STEP 2: QUERY CURRENT SCRIPT UTXO
// ============================================================================

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';
$scriptUtxosFile = '/tmp/manual-cleanup-utxos-' . time() . '.json';

$queryCmd = "cardano-cli conway query utxo --address $scriptAddress --mainnet --out-file $scriptUtxosFile 2>&1";
exec($queryCmd, $queryOutput, $queryReturnCode);

if ($queryReturnCode !== 0 || !file_exists($scriptUtxosFile)) {
    error_log("Failed to query script UTxO: " . implode("\n", $queryOutput));
    echo json_encode(['success' => false, 'error' => 'Failed to query blockchain']);
    exit;
}

$scriptUtxos = json_decode(file_get_contents($scriptUtxosFile), true);
if (empty($scriptUtxos)) {
    echo json_encode(['success' => false, 'error' => 'No UTxOs found at script address']);
    exit;
}

// Get the first (and should be only) UTxO
$scriptUtxoKey = array_keys($scriptUtxos)[0];
$scriptUtxoData = $scriptUtxos[$scriptUtxoKey];
$scriptUtxoValue = $scriptUtxoData['value']['lovelace'];

// ============================================================================
// STEP 3: EXTRACT AND CLEAN DATUM
// ============================================================================

if (!isset($scriptUtxoData['inlineDatum'])) {
    echo json_encode(['success' => false, 'error' => 'No inline datum found']);
    exit;
}

$currentDatum = $scriptUtxoData['inlineDatum'];
$existingPredictions = $currentDatum['fields'][0]['list'] ?? [];
$pointsLedger = $currentDatum['fields'][1]['list'] ?? [];
$adminPkh = $currentDatum['fields'][2]['bytes'] ?? '';

// Filter out users marked for removal
$cleanedLedger = array_values(array_filter($pointsLedger, function($entry) use ($usersToRemove) {
    $usernameHex = $entry['fields'][1]['bytes'];
    $username = hex2bin($usernameHex);
    return !in_array($username, $usersToRemove);
}));

$removedCount = count($pointsLedger) - count($cleanedLedger);

if ($removedCount === 0) {
    echo json_encode([
        'success' => false,
        'error' => 'No users removed from datum',
        'message' => 'Marked users were not found in datum (may have been cleaned already)'
    ]);
    exit;
}

// ============================================================================
// STEP 4: BUILD NEW DATUM
// ============================================================================

$newDatum = [
    'constructor' => 0,
    'fields' => [
        ['list' => $existingPredictions],
        ['list' => $cleanedLedger],
        ['bytes' => $adminPkh]
    ]
];

$datumFile = '/tmp/manual-cleanup-datum-' . time() . '.json';
if (!file_put_contents($datumFile, json_encode($newDatum, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to create datum file']);
    exit;
}

// ============================================================================
// STEP 5: BUILD CLEANUP TRANSACTION (Admin pays self, updates datum)
// ============================================================================

$adminAddress = 'addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal';
$walletUtxosFile = '/tmp/manual-cleanup-wallet-' . time() . '.json';

$walletQueryCmd = "cardano-cli conway query utxo --address $adminAddress --mainnet --out-file $walletUtxosFile 2>&1";
exec($walletQueryCmd, $walletQueryOutput, $walletQueryReturnCode);

if ($walletQueryReturnCode !== 0 || !file_exists($walletUtxosFile)) {
    echo json_encode(['success' => false, 'error' => 'Failed to query admin wallet']);
    exit;
}

$walletUtxos = json_decode(file_get_contents($walletUtxosFile), true);
if (empty($walletUtxos)) {
    echo json_encode(['success' => false, 'error' => 'No UTxOs in admin wallet']);
    exit;
}

// Get fee and collateral UTxOs
$feeUtxo = null;
$collateralUtxo = null;

foreach ($walletUtxos as $utxoKey => $utxo) {
    $lovelace = $utxo['value']['lovelace'] ?? 0;
    if ($lovelace >= 5000000) {
        if ($feeUtxo === null) {
            $feeUtxo = $utxoKey;
        } elseif ($collateralUtxo === null) {
            $collateralUtxo = $utxoKey;
        }
        if ($feeUtxo && $collateralUtxo) break;
    }
}

if (!$feeUtxo || !$collateralUtxo) {
    echo json_encode(['success' => false, 'error' => 'Insufficient UTxOs in admin wallet']);
    exit;
}

$currentSlot = intval(shell_exec("cardano-cli conway query tip --mainnet | jq -r '.slot'"));

// Build transaction - using emergency drain redeemer (constructor 3)
$buildCmd = "cardano-cli conway transaction build";
$buildCmd .= " --tx-in $scriptUtxoKey";
$buildCmd .= " --tx-in-script-file /var/www/html/Oracle_Project/plutus-pioneer-program/code/Week02/assets/oracle-prediction-v83.plutus";
$buildCmd .= " --tx-in-inline-datum-present";
$buildCmd .= " --tx-in-redeemer-file /home/russell/Oracle_Project_v86/datums/emergency-drain-redeemer.json";
$buildCmd .= " --tx-in $feeUtxo";
$buildCmd .= " --tx-in-collateral $collateralUtxo";
$buildCmd .= " --tx-out \"$scriptAddress+$scriptUtxoValue\"";
$buildCmd .= " --tx-out-inline-datum-file $datumFile";
$buildCmd .= " --change-address $adminAddress";
$buildCmd .= " --invalid-before $currentSlot";
$buildCmd .= " --required-signer-hash 7ef6aab53e0146eed1071b38d12d2b6a76cd0c1ffb8844ee81900cad";
$buildCmd .= " --mainnet";
$buildCmd .= " --out-file /tmp/manual-cleanup.raw 2>&1";

exec($buildCmd, $buildOutput, $buildReturnCode);

if ($buildReturnCode !== 0 || !file_exists('/tmp/manual-cleanup.raw')) {
    error_log("Cleanup TX BUILD FAILED: " . implode("\n", $buildOutput));
    echo json_encode([
        'success' => false,
        'error' => 'Transaction build failed',
        'details' => implode("\n", $buildOutput)
    ]);
    exit;
}

// ============================================================================
// STEP 6: SIGN TRANSACTION
// ============================================================================

$signCmd = "cardano-cli conway transaction sign";
$signCmd .= " --tx-body-file /tmp/manual-cleanup.raw";
$signCmd .= " --signing-key-file /home/russell/Oracle_Project_v86/wallets/payment.skey";
$signCmd .= " --mainnet";
$signCmd .= " --out-file /tmp/manual-cleanup.signed 2>&1";

exec($signCmd, $signOutput, $signReturnCode);

if ($signReturnCode !== 0 || !file_exists('/tmp/manual-cleanup.signed')) {
    error_log("Cleanup TX SIGN FAILED: " . implode("\n", $signOutput));
    echo json_encode(['success' => false, 'error' => 'Transaction signing failed']);
    exit;
}

// ============================================================================
// STEP 7: SUBMIT TRANSACTION
// ============================================================================

$submitCmd = "cardano-cli conway transaction submit --mainnet --tx-file /tmp/manual-cleanup.signed 2>&1";
exec($submitCmd, $submitOutput, $submitReturnCode);

if ($submitReturnCode !== 0) {
    error_log("Cleanup TX SUBMIT FAILED: " . implode("\n", $submitOutput));
    echo json_encode([
        'success' => false,
        'error' => 'Transaction submission failed',
        'details' => implode("\n", $submitOutput)
    ]);
    exit;
}

// Extract TX hash
$txHashOutput = trim(shell_exec("cardano-cli conway transaction txid --tx-file /tmp/manual-cleanup.signed"));
$txHashJson = json_decode($txHashOutput, true);
$txHash = $txHashJson['txhash'] ?? $txHashOutput;

// ============================================================================
// SUCCESS RESPONSE
// ============================================================================

echo json_encode([
    'success' => true,
    'tx_hash' => $txHash,
    'users_removed' => $usersToRemove,
    'removed_count' => $removedCount,
    'cardanoscan_url' => "https://cardanoscan.io/transaction/$txHash"
]);
?>
