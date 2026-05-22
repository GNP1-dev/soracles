<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Log errors to file instead of displaying
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-prediction-errors.log');
putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$code = $input['code'] ?? '';
$username = $input['username'] ?? '';
$address = $input['address'] ?? '';
$prediction = $input['prediction'] ?? '';

// ============================================================================
// STEP 1: VALIDATE THE PREDICTION SUBMISSION
// ============================================================================

// Validate all inputs present
if (empty($code) || empty($username) || empty($address) || empty($prediction)) {
    echo json_encode(['success' => false, 'error' => 'All fields required']);
    exit;
}

// Validate prediction is numeric and within range
if (!is_numeric($prediction)) {
    echo json_encode(['success' => false, 'error' => 'Prediction must be a number']);
    exit;
}

$predictionFloat = floatval($prediction);
    $predictionMicro = $input["prediction_micro"] ?? null;
if ($predictionFloat < 0.10 || $predictionFloat > 10.00) {
    echo json_encode(['success' => false, 'error' => 'Prediction must be between $0.10 and $10.00']);
    exit;
}

// File paths
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$predictionsFile = '/home/russell/Oracle_Project_v86/codes/oracle_predictions.json';
$usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';
$validCodesFile = '/home/russell/Oracle_Project_v86/codes/oracle_valid_codes.json';

// Check all files exist
if (!file_exists($registrationsFile) || !file_exists($predictionsFile) || 
    !file_exists($usageFile) || !file_exists($validCodesFile)) {
    echo json_encode(['success' => false, 'error' => 'System files not found']);
    exit;
}

// Load data
$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
$predictions = json_decode(file_get_contents($predictionsFile), true) ?? [];
$usage = json_decode(file_get_contents($usageFile), true) ?? [];
$validCodes = json_decode(file_get_contents($validCodesFile), true) ?? [];

// Validate session - check user exists and credentials match
if (!isset($registrations[$username])) {
    echo json_encode(['success' => false, 'error' => 'User not registered']);
    exit;
}

$userData = $registrations[$username];

if ($userData['code'] !== $code || $userData['address'] !== $address) {
    echo json_encode(['success' => false, 'error' => 'Invalid session credentials']);
    exit;
}

// Verify code exists in valid codes
$codeFound = false;
foreach ($validCodes as $item) {
    if ($item['code'] === $code) {
        $codeFound = true;
        break;
    }
}

if (!$codeFound) {
    echo json_encode(['success' => false, 'error' => 'Code not found in system']);
    exit;
}

// Check code usage - ALL codes limited to 5 uses
$usedCount = $usage[$code] ?? 0;
if ($usedCount >= 8) {
    echo json_encode(['success' => false, 'error' => 'Code has reached maximum uses (8/8)']);
    exit;
}

// Check if user already has an active prediction
foreach ($predictions as $pred) {
    if ($pred['username'] === $username && $pred['status'] === 'active') {
        echo json_encode([
            'success' => false, 
            'error' => 'You already have an active prediction. Please wait for points award before submitting another.'
        ]);
        exit;
    }
}

// ============================================================================
// STEP 2: QUERY CURRENT SCRIPT UTXO
// ============================================================================

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';
$scriptUtxosFile = '/tmp/script-utxos-' . time() . '.json';

$queryCmd = "cardano-cli conway query utxo --address $scriptAddress --mainnet --out-file $scriptUtxosFile 2>&1";
exec($queryCmd, $queryOutput, $queryReturnCode);

if ($queryReturnCode !== 0) {
    error_log("Failed to query script UTxO: " . implode("\n", $queryOutput));
    echo json_encode(['success' => false, 'error' => 'Failed to query blockchain']);
    exit;
}

if (!file_exists($scriptUtxosFile)) {
    echo json_encode(['success' => false, 'error' => 'UTxO query file not created']);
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

// ============================================================================
// STEP 3: EXTRACT CURRENT DATUM
// ============================================================================

if (!isset($scriptUtxoData['inlineDatum'])) {
    echo json_encode(['success' => false, 'error' => 'No inline datum found in script UTxO']);
    exit;
}

$currentDatum = $scriptUtxoData['inlineDatum'];

// Extract existing predictions list (fields[0].list)
$existingPredictions = $currentDatum['fields'][0]['list'] ?? [];

// Extract points ledger (fields[1].list) - should be empty during prediction phase
$pointsLedger = $currentDatum['fields'][1]['list'] ?? [];

// Extract admin PKH (fields[2].bytes)
$adminPkh = $currentDatum['fields'][2]['bytes'] ?? '';

if (empty($adminPkh)) {
    echo json_encode(['success' => false, 'error' => 'Invalid datum structure - missing admin PKH']);
    exit;
}

// ============================================================================
// STEP 4: ADD NEW USER TO PREDICTIONS LIST
// ============================================================================

// Generate unique ID (28 bytes = 56 hex characters)
$uniqueId = bin2hex(random_bytes(28));

// Extract PKH from address using cardano-cli
$addrInfoFile = '/tmp/addr-info-' . time() . '.json';
$addrCmd = "cardano-cli address info --address $address --out-file $addrInfoFile 2>&1";
exec($addrCmd, $addrOutput, $addrReturnCode);

if ($addrReturnCode !== 0 || !file_exists($addrInfoFile)) {
    error_log("Failed to extract PKH from address: " . implode("\n", $addrOutput));
    echo json_encode(['success' => false, 'error' => 'Failed to extract PKH from address']);
    exit;
}

$addrInfo = json_decode(file_get_contents($addrInfoFile), true);
$userPkh = substr($addrInfo['base16'], 2, 56);

if (strlen($userPkh) !== 56) {
    echo json_encode(['success' => false, 'error' => 'Invalid PKH extracted from address']);
    exit;
}

// Convert username to hex
$usernameHex = bin2hex($username);

// Convert prediction to 6 decimals (e.g., 0.66 -> 660000)
$predictionInt = (int) round($predictionFloat * 1000000);

// Get timestamp in milliseconds
$timestamp = intval(microtime(true) * 1000);

// Create new prediction entry
$newPrediction = [
    'constructor' => 0,
    'fields' => [
        ['bytes' => $uniqueId],
        ['bytes' => $userPkh],
        ['bytes' => $usernameHex],
        ['int' => $predictionInt],
        ['int' => $timestamp]
    ]
];

// PREPEND new prediction to existing list (newest first)
$updatedPredictions = array_merge([$newPrediction], $existingPredictions);

// ============================================================================
// STEP 5: BUILD DATUM FILE
// ============================================================================

$newDatum = [
    'constructor' => 0,
    'fields' => [
        ['list' => $updatedPredictions],
        ['list' => $pointsLedger],
        ['bytes' => $adminPkh]
    ]
];

$datumFile = '/tmp/tx1-datum-' . $username . '-' . time() . '.json';
if (!file_put_contents($datumFile, json_encode($newDatum, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to create datum file']);
    exit;
}

// ============================================================================
// STEP 6: BUILD METADATA FILE
// ============================================================================

$metadata = [
    '674' => [
        'msg' => [
            'ADA Price Prediction',
            'Oracle Source: Charli3',
            'Contract by GrahamsNumberPlus1 (GNP1)',
            'URL: https://grahamsnumberplus1.com',
            "User: $username",
            sprintf("Prediction: %.6f USD", $predictionFloat),
            "Timestamp: $timestamp"
        ]
    ]
];

$metadataFile = '/tmp/tx1-metadata-' . $username . '-' . time() . '.json';
if (!file_put_contents($metadataFile, json_encode($metadata, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to create metadata file']);
    exit;
}

// ============================================================================
// STEP 7: EXECUTE CARDANO-CLI TRANSACTION BUILD/SIGN/SUBMIT
// ============================================================================

// Get current slot for invalid-before
$slotCmd = "cardano-cli conway query tip --mainnet 2>&1";
exec($slotCmd, $slotOutput, $slotReturnCode);

if ($slotReturnCode !== 0) {
    error_log("Failed to query tip: " . implode("\n", $slotOutput));
    echo json_encode(['success' => false, 'error' => 'Failed to query current slot']);
    exit;
}

$tipData = json_decode(implode('', $slotOutput), true);
$currentSlot = $tipData['slot'] ?? 0;

if ($currentSlot === 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid slot number']);
    exit;
}

// Query admin wallet for UTxOs
$adminAddress = 'addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal';
$walletUtxosFile = '/tmp/wallet-utxos-' . time() . '.json';

$walletQueryCmd = "cardano-cli conway query utxo --address $adminAddress --mainnet --out-file $walletUtxosFile 2>&1";
exec($walletQueryCmd, $walletQueryOutput, $walletQueryReturnCode);

if ($walletQueryReturnCode !== 0 || !file_exists($walletUtxosFile)) {
    error_log("Failed to query wallet UTxOs: " . implode("\n", $walletQueryOutput));
    echo json_encode(['success' => false, 'error' => 'Failed to query wallet UTxOs']);
    exit;
}

$walletUtxos = json_decode(file_get_contents($walletUtxosFile), true);
if (empty($walletUtxos)) {
    echo json_encode(['success' => false, 'error' => 'No UTxOs found in admin wallet']);
    exit;
}

// Get first suitable wallet UTxO (must have at least 5 ADA for fees)
$walletUtxo = null;
$collateralUtxo = null;

foreach ($walletUtxos as $utxoKey => $utxoData) {
    $lovelace = $utxoData['value']['lovelace'] ?? 0;
    if ($lovelace >= 5000000) {
        if ($walletUtxo === null) {
            $walletUtxo = $utxoKey;
        } elseif ($collateralUtxo === null) {
            $collateralUtxo = $utxoKey;
        }
        if ($walletUtxo && $collateralUtxo) break;
    }
}

if (!$walletUtxo || !$collateralUtxo) {
    echo json_encode(['success' => false, 'error' => 'Insufficient UTxOs in admin wallet']);
    exit;
}

// File paths
$plutusScript = '/home/russell/Oracle_Project_v86/plutus-binaries/oracle-prediction-v86.plutus';
$redeemerFile = '/home/russell/Oracle_Project_v86/datums/tx1-submit-v4-timing.json';
$adminSkey = '/home/russell/Oracle_Project_v86/wallets/payment.skey';
$adminPkhValue = '7ef6aab53e0146eed1071b38d12d2b6a76cd0c1ffb8844ee81900cad';

$rawTxFile = '/tmp/tx1-' . $username . '-' . time() . '.raw';
$signedTxFile = '/tmp/tx1-' . $username . '-' . time() . '.signed';

// Build transaction
$buildCmd = "cardano-cli conway transaction build " .
    "--tx-in $scriptUtxoKey " .
    "--tx-in-script-file $plutusScript " .
    "--tx-in-inline-datum-present " .
    "--tx-in-redeemer-file $redeemerFile " .
    "--tx-in $walletUtxo " .
    "--tx-in-collateral $collateralUtxo " .
    "--tx-out \"$scriptAddress+20000000\" " .
    "--tx-out-inline-datum-file $datumFile " .
    "--change-address $adminAddress " .
    "--invalid-before $currentSlot " .
    "--required-signer-hash $adminPkhValue " .
    "--metadata-json-file $metadataFile " .
    "--mainnet " .
    "--out-file $rawTxFile 2>&1";

exec($buildCmd, $buildOutput, $buildReturnCode);

if ($buildReturnCode !== 0 || !file_exists($rawTxFile)) {
    $buildError = implode("\n", $buildOutput);
    error_log("TX BUILD FAILED: " . $buildError);
    
    // Check if this is a UTxO conflict (race condition)
    if (strpos($buildError, 'already been spent') !== false || 
        strpos($buildError, 'does not exist') !== false) {
        echo json_encode([
            'success' => false, 
            'error' => 'Another player submitted a prediction at the same time. Please wait around 2 minutes and try again.',
            'race_condition' => true
        ]);
        exit;
    }
    
    // Other build errors
    echo json_encode([
        'success' => false, 
        'error' => 'Transaction build failed - please try again in around 2 minutes',
        'details' => $buildError
    ]);
    exit;
}

// Sign transaction
$signCmd = "cardano-cli conway transaction sign " .
    "--tx-body-file $rawTxFile " .
    "--signing-key-file $adminSkey " .
    "--mainnet " .
    "--out-file $signedTxFile 2>&1";

exec($signCmd, $signOutput, $signReturnCode);

if ($signReturnCode !== 0 || !file_exists($signedTxFile)) {
    error_log("TX SIGN FAILED: " . implode("\n", $signOutput));
    echo json_encode(['success' => false, 'error' => 'Transaction signing failed']);
    exit;
}

// Submit transaction
$submitCmd = "cardano-cli conway transaction submit --mainnet --tx-file $signedTxFile 2>&1";
exec($submitCmd, $submitOutput, $submitReturnCode);

if ($submitReturnCode !== 0) {
    $submitError = implode("\n", $submitOutput);
    error_log("TX SUBMIT FAILED: " . $submitError);
    
    // Check if this is a UTxO conflict (race condition)
    if (strpos($submitError, 'already been spent') !== false || 
        strpos($submitError, 'does not exist') !== false) {
        echo json_encode([
            'success' => false, 
            'error' => 'Another player submitted a prediction at the same time. Please wait around 2 minutes and try again.',
            'race_condition' => true
        ]);
        exit;
    }
    
    // Other submission errors
    echo json_encode([
        'success' => false, 
        'error' => 'Transaction submission failed',
        'details' => $submitError
    ]);
    exit;
}

// Extract TX hash
$txHashCmd = "cardano-cli conway transaction txid --tx-file $signedTxFile 2>&1";
exec($txHashCmd, $txHashOutput, $txHashReturnCode);

$txHashRaw = trim(implode('', $txHashOutput));

// Parse JSON if present
if (strpos($txHashRaw, 'txhash') !== false) {
    $txHashJson = json_decode($txHashRaw, true);
    $txHash = $txHashJson['txhash'] ?? $txHashRaw;
} else {
    $txHash = $txHashRaw;
}

if (empty($txHash) || $txHashReturnCode !== 0) {
    error_log("Failed to extract TX hash");
    $txHash = 'unknown';
}

// ============================================================================
// STEP 8: UPDATE STATE AND RETURN SUCCESS
// ============================================================================

// Increment code usage
$usage[$code] = $usedCount + 1;
file_put_contents($usageFile, json_encode($usage, JSON_PRETTY_PRINT));

// Save prediction to oracle_predictions.json with tx_hash
$newPredictionRecord = [
    'username' => $username,
    'address' => $address,
    'code' => $code,
    'price' => $predictionInt,         // Already calculated as 6 decimals
    'timestamp' => $timestamp,         // Already calculated in milliseconds
    'status' => 'active',
    'tx_hash' => $txHash
];

$predictions[] = $newPredictionRecord;
file_put_contents($predictionsFile, json_encode($predictions, JSON_PRETTY_PRINT));

// Calculate remaining uses
$remainingUses = 8 - ($usedCount + 1);

// Clean up temporary files (optional - keep for debugging)
// @unlink($scriptUtxosFile);
// @unlink($addrInfoFile);
// @unlink($walletUtxosFile);

echo json_encode([
    'success' => true,
    'message' => 'Prediction submitted successfully to blockchain',
    'tx_hash' => $txHash,
    'prediction' => $predictionFloat,
    'remaining_uses' => $remainingUses,
    'total_uses' => $usedCount + 1,
    'cardanoscan_url' => "https://cardanoscan.io/transaction/$txHash"
]);
?>
