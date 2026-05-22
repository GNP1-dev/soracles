<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Log errors to file instead of displaying
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-tx2-errors.log');
putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

// File paths
$predictionsFile = '/home/russell/Oracle_Project_v86/codes/oracle_predictions.json';
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';

// Check all files exist
if (!file_exists($predictionsFile) || !file_exists($leaderboardFile)) {
    echo json_encode(['success' => false, 'error' => 'System files not found']);
    exit;
}

// Load data
$predictions = json_decode(file_get_contents($predictionsFile), true) ?? [];
$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];
$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
$codeUsage = json_decode(file_get_contents($usageFile), true) ?? [];

// ============================================================================
// STEP 1: QUERY CHARLI3 ORACLE FOR CURRENT PRICE
// ============================================================================

$oracleAddress = 'addr1wyvxns52tsgz8ggvrh4np5gjyfk0g5fshqq2ytvu9t7pe8qp3adw6';
$policyId = '08c56c0fa73748a23c3bc1d9e6a60a4187416fc4ff8fe3475506990e';
$tokenName = '4f7261636c6546656564'; // OracleFeed

$oracleUtxosFile = '/tmp/oracle-utxos-' . time() . '.json';
$oracleQueryCmd = "cardano-cli conway query utxo --address $oracleAddress --mainnet --out-file $oracleUtxosFile 2>&1";
exec($oracleQueryCmd, $oracleQueryOutput, $oracleQueryReturnCode);

if ($oracleQueryReturnCode !== 0 || !file_exists($oracleUtxosFile)) {
    error_log("Failed to query oracle UTxOs: " . implode("\n", $oracleQueryOutput));
    echo json_encode(['success' => false, 'error' => 'Failed to query Charli3 oracle']);
    exit;
}

$oracleUtxos = json_decode(file_get_contents($oracleUtxosFile), true);
if (empty($oracleUtxos)) {
    echo json_encode(['success' => false, 'error' => 'No UTxOs found at oracle address']);
    exit;
}

// Find the UTxO with OracleFeed token
$oracleUtxoKey = null;
$oracleDatum = null;

foreach ($oracleUtxos as $utxoKey => $utxoData) {
    if (isset($utxoData['value'][$policyId][$tokenName]) && 
        $utxoData['value'][$policyId][$tokenName] == 1) {
        $oracleUtxoKey = $utxoKey;
        $oracleDatum = $utxoData['inlineDatum'] ?? null;
        break;
    }
}

if (!$oracleUtxoKey || !$oracleDatum) {
    echo json_encode(['success' => false, 'error' => 'OracleFeed token not found']);
    exit;
}

// Extract oracle price from datum
// Structure: Constructor 0 [ Constructor 2 [ Map [(0, price), (1, timestamp), (2, expiry)] ] ]
try {
    if ($oracleDatum['constructor'] !== 0) {
        throw new Exception("Unexpected oracle datum constructor");
    }
    
    $priceData = $oracleDatum['fields'][0];
    if ($priceData['constructor'] !== 2) {
        throw new Exception("Unexpected price data constructor");
    }
    
    $priceMap = $priceData['fields'][0]['map'];
    $oraclePriceInt = null;
    
    foreach ($priceMap as $entry) {
        if ($entry['k']['int'] == 0) {
            $oraclePriceInt = $entry['v']['int'];
            break;
        }
    }
    
    if ($oraclePriceInt === null) {
        throw new Exception("Price not found in oracle datum");
    }
    
    $oraclePriceUSD = $oraclePriceInt / 1000000;
    
} catch (Exception $e) {
    error_log("Failed to parse oracle datum: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Failed to parse oracle price: ' . $e->getMessage()]);
    exit;
}

// ============================================================================
// STEP 2: QUERY CURRENT SCRIPT UTXO
// ============================================================================

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';  // v86 address
$scriptUtxosFile = '/tmp/script-utxos-' . time() . '.json';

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
$scriptUtxoValue = $scriptUtxoData['value']['lovelace'] ?? 0;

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

// Extract points ledger (fields[1].list)
$pointsLedger = $currentDatum['fields'][1]['list'] ?? [];

// Extract admin PKH (fields[2].bytes)
$adminPkh = $currentDatum['fields'][2]['bytes'] ?? '';

if (empty($adminPkh)) {
    echo json_encode(['success' => false, 'error' => 'Invalid datum structure - missing admin PKH']);
    exit;
}

if (empty($existingPredictions)) {
    echo json_encode(['success' => false, 'error' => 'No predictions to process']);
    exit;
}

// ============================================================================
// STEP 4: SPLIT PREDICTIONS INTO MATURE AND IMMATURE (v83 PARTIAL PROCESSING)
// ============================================================================

// NEW:
$currentTimeMs = intval(microtime(true) * 1000); // milliseconds
$minWaitTime = 24 * 60 * 60 * 1000; // 24 hours in milliseconds

$maturePredictions = [];      // Process these
$immaturePredictions = [];    // Keep these in datum

foreach ($existingPredictions as $pred) {
    $predTimestamp = $pred['fields'][4]['int'];
    $ageMs = $currentTimeMs - $predTimestamp;
    
    if ($ageMs >= $minWaitTime) {
        $maturePredictions[] = $pred;
    } else {
        $immaturePredictions[] = $pred;
    }
}

// v83: We can process even if some predictions are immature
if (empty($maturePredictions)) {
    echo json_encode([
        'success' => false, 
        'error' => "No predictions are 24+ hours old yet. Please wait."
    ]);
    exit;
}

// CRITICAL FIX: Reverse immature predictions to match Aiken validator's prepend behavior
$immaturePredictions = array_reverse($immaturePredictions);

// ============================================================================
// STEP 5: AWARD GRADED POINTS BASED ON ACCURACY (v83 TIERED SYSTEM)
// ============================================================================

// NEW v86 5-tier:
$thresholdExact = 0;            // Exact match = 50000 points
$thresholdExcellent = 200;      // ±0.0002 ADA = 10000 points
$thresholdGreat = 1000;         // ±0.001 ADA = 1000 points
$thresholdGood = 10000;         // ±0.01 ADA = 100 points
$thresholdOkay = 100000;        // ±0.1 ADA = 50 points

$pointsExact = 50000;
$pointsExcellent = 10000;
$pointsGreat = 1000;
$pointsGood = 100;
$pointsOkay = 50;

$usersAwarded = [];

// Build updated points ledger
$updatedPointsLedger = $pointsLedger; // Start with existing ledger

foreach ($maturePredictions as $pred) {
    $userPkh = $pred['fields'][1]['bytes'];
    $usernameHex = $pred['fields'][2]['bytes'];
    $predPriceInt = $pred['fields'][3]['int'];
    
    // Calculate difference between prediction and oracle price
    $diff = abs($predPriceInt - $oraclePriceInt);
    
    // Calculate points using graded system (matching validator logic)
	   if ($diff == $thresholdExact) {
	    $pointsToAward = $pointsExact;
	} elseif ($diff <= $thresholdExcellent) {
	    $pointsToAward = $pointsExcellent;
	} elseif ($diff <= $thresholdGreat) {
	    $pointsToAward = $pointsGreat;
	} elseif ($diff <= $thresholdGood) {
	    $pointsToAward = $pointsGood;
	} elseif ($diff <= $thresholdOkay) {
	    $pointsToAward = $pointsOkay;
	} else {
	    $pointsToAward = 0;
	}
    
    $username = hex2bin($usernameHex);
    if ($pointsToAward > 0) {
        $usersAwarded[] = [
            'username' => $username,
            'points' => $pointsToAward,
            'accuracy' => $diff / 1000000  // Convert to USD for display
        ];
    }
    
    // Check if user already exists in points ledger
    $userFoundInLedger = false;
    foreach ($updatedPointsLedger as &$ledgerEntry) {
        if ($ledgerEntry['fields'][0]['bytes'] === $userPkh) {
            // User exists - add points
            $ledgerEntry['fields'][2]['int'] += $pointsToAward;
            $userFoundInLedger = true;
            break;
        }
    }
    unset($ledgerEntry);
    
    if (!$userFoundInLedger) {
        // New user - PREPEND to ledger (matching validator's [new_entry, ..ledger] behavior)
        array_unshift($updatedPointsLedger, [
            'constructor' => 0,
            'fields' => [
                ['bytes' => $userPkh],
                ['bytes' => $usernameHex],
                ['int' => $pointsToAward]
            ]
        ]);
    }
}

// ============================================================================
// STEP 5.5: MARK USERS WITH EXHAUSTED CODES BUT INSUFFICIENT POINTS
// ============================================================================

// After awarding points, check if any user should be marked for removal
// (exhausted code 2/2 but points < 200, so can never reach payout threshold)

foreach ($updatedPointsLedger as $entry) {
    $usernameHex = $entry['fields'][1]['bytes'];
    $username = hex2bin($usernameHex);
    $points = $entry['fields'][2]['int'];
    
    // Find user's code
    $userCode = null;
    if (isset($registrations[$username])) {
        $userCode = $registrations[$username]['code'];
    }
    
    if ($userCode) {
        $usedCount = $codeUsage[$userCode] ?? 0;
        
        // If code exhausted (8/8) AND insufficient points for payout
        if ($usedCount >= 8 && $points < 200) {
            // Mark for removal in leaderboard
            foreach ($leaderboard as &$ledgerEntry) {
                if ($ledgerEntry['username'] === $username) {
                    $ledgerEntry['pending_removal'] = true;
                    $ledgerEntry['removal_marked_at'] = time();
                    error_log("TX2: Marked $username for removal (exhausted 8/8, $points points - below payout threshold)");
                    break;
                }
            }
            unset($ledgerEntry);
        }
    }
}

// ============================================================================
// STEP 6: BUILD NEW DATUM WITH IMMATURE PREDICTIONS (v83 KEY CHANGE)
// ============================================================================

// v83 CRITICAL: Output datum predictions = immature list (not empty!)
$newDatum = [
    'constructor' => 0,
    'fields' => [
        ['list' => $immaturePredictions],  // v83: Keep immature predictions!
        ['list' => $updatedPointsLedger],
        ['bytes' => $adminPkh]
    ]
];

$datumFile = '/tmp/tx2-datum-' . time() . '.json';
if (!file_put_contents($datumFile, json_encode($newDatum, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to create datum file']);
    exit;
}

// ============================================================================
// ============================================================================
// STEP 7: BUILD AND EXECUTE TRANSACTION
// ============================================================================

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
    echo json_encode(['success' => false, 'error' => 'Insufficient UTxOs in admin wallet (need 2 with 5+ ADA each)']);
    exit;
}

// File paths
$plutusScript = '/home/russell/Oracle_Project_v86/plutus-binaries/oracle-prediction-v86.plutus';
$redeemerFile = '/home/russell/Oracle_Project_v86/datums/tx2-award-redeemer.json';
$adminSkey = '/home/russell/Oracle_Project_v86/wallets/payment.skey';
$adminPkhValue = '7ef6aab53e0146eed1071b38d12d2b6a76cd0c1ffb8844ee81900cad';

$rawTxFile = '/tmp/tx2-' . time() . '.raw';
$signedTxFile = '/tmp/tx2-' . time() . '.signed';

// Build transaction
$buildCmd = "cardano-cli conway transaction build " .
    "--tx-in $scriptUtxoKey " .
    "--tx-in-script-file $plutusScript " .
    "--tx-in-inline-datum-present " .
    "--tx-in-redeemer-file $redeemerFile " .
    "--tx-in $walletUtxo " .
    "--tx-in-collateral $collateralUtxo " .
    "--read-only-tx-in-reference $oracleUtxoKey " .
    "--tx-out \"$scriptAddress+$scriptUtxoValue\" " .
    "--tx-out-inline-datum-file $datumFile " .
    "--change-address $adminAddress " .
    "--invalid-before $currentSlot " .
    "--required-signer-hash $adminPkhValue " .
    "--mainnet " .
    "--out-file $rawTxFile 2>&1";

exec($buildCmd, $buildOutput, $buildReturnCode);

if ($buildReturnCode !== 0 || !file_exists($rawTxFile)) {
    error_log("TX BUILD FAILED: " . implode("\n", $buildOutput));
    echo json_encode([
        'success' => false, 
        'error' => 'Transaction build failed',
        'details' => implode("\n", $buildOutput)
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
    error_log("TX SUBMIT FAILED: " . implode("\n", $submitOutput));
    echo json_encode([
        'success' => false, 
        'error' => 'Transaction submission failed',
        'details' => implode("\n", $submitOutput)
    ]);
    exit;
}

// ============================================================================
// STEP 8: UPDATE OFF-CHAIN RECORDS (ONLY AFTER SUCCESSFUL TX SUBMISSION)
// ============================================================================

// Mark processed predictions as 'awarded' in oracle_predictions.json
foreach ($predictions as &$pred) {
    if ($pred['status'] === 'active') {
        // Check if this prediction was processed
        foreach ($maturePredictions as $maturePred) {
            $matUsernameHex = $maturePred['fields'][2]['bytes'];
            $matUsername = hex2bin($matUsernameHex);
            $matTimestamp = $maturePred['fields'][4]['int'];
            
            if ($pred['username'] === $matUsername && $pred['timestamp'] === $matTimestamp) {
                $pred['status'] = 'awarded';
                break;
            }
        }
    }
}
unset($pred);

file_put_contents($predictionsFile, json_encode($predictions, JSON_PRETTY_PRINT));

// Update leaderboard - process ALL mature predictions (even 0 points)
$currentTimestamp = time();

// First, update users who earned points
foreach ($usersAwarded as $awardInfo) {
    $username = $awardInfo['username'];
    $pointsAwarded = $awardInfo['points'];
    
    $userFound = false;
    foreach ($leaderboard as &$entry) {
        if ($entry['username'] === $username) {
            $entry['points'] = ($entry['points'] ?? 0) + $pointsAwarded;
            $entry['total_points_earned'] = ($entry['total_points_earned'] ?? ($entry['points'] - $pointsAwarded)) + $pointsAwarded;
            $entry['last_points_award'] = $currentTimestamp;
            $userFound = true;
            break;
        }
    }
    unset($entry);
    
    if (!$userFound) {
        // Find address from predictions
        $userAddress = '';
        foreach ($predictions as $p) {
            if ($p['username'] === $username) {
                $userAddress = $p['address'];
                break;
            }
        }
        
        $leaderboard[] = [
            'username' => $username,
            'address' => $userAddress,
            'points' => $pointsAwarded,
            'total_points_earned' => $pointsAwarded,
            'ada_earned' => 0,
            'last_points_award' => $currentTimestamp
        ];
    }
}

// CRITICAL FIX: Update last_points_award for users who scored 0 points
foreach ($maturePredictions as $pred) {
    $usernameHex = $pred['fields'][2]['bytes'];
    $username = hex2bin($usernameHex);
    
    // Check if this user was already processed (got points)
    $alreadyProcessed = false;
    foreach ($usersAwarded as $awardInfo) {
        if ($awardInfo['username'] === $username) {
            $alreadyProcessed = true;
            break;
        }
    }
    
    // If not already processed, they scored 0 points - still update timestamp
    if (!$alreadyProcessed) {
        $userFound = false;
        foreach ($leaderboard as &$entry) {
            if ($entry['username'] === $username) {
                $entry['last_points_award'] = $currentTimestamp;
                $userFound = true;
                error_log("TX2: Updated activity for $username (0 points scored)");
                break;
            }
        }
        unset($entry);
        
        // If user not in leaderboard yet, add them with 0 points
        if (!$userFound) {
            $userAddress = '';
            foreach ($predictions as $p) {
                if ($p['username'] === $username) {
                    $userAddress = $p['address'];
                    break;
                }
            }
            
            $leaderboard[] = [
                'username' => $username,
                'address' => $userAddress,
                'points' => 0,
                'total_points_earned' => 0,
                'ada_earned' => 0,
                'last_points_award' => $currentTimestamp
            ];
            error_log("TX2: Added $username to leaderboard with 0 points");
        }
    }
}

// Save updated leaderboard
file_put_contents($leaderboardFile, json_encode($leaderboard, JSON_PRETTY_PRINT));

// Extract TX hash
$txHashCmd = "cardano-cli conway transaction txid --tx-file $signedTxFile 2>&1";
exec($txHashCmd, $txHashOutput, $txHashReturnCode);

$txHashRaw = trim(implode('', $txHashOutput));

// Parse JSON if present (newer cardano-cli returns JSON)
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
// SUCCESS RESPONSE
// ============================================================================

echo json_encode([
    'success' => true,
    'tx_hash' => $txHash,
    'oracle_price' => $oraclePriceUSD,
    'processed_predictions' => count($maturePredictions),
    'immature_predictions' => count($immaturePredictions),
    'users_awarded' => $usersAwarded,
    'cardanoscan_url' => "https://cardanoscan.io/transaction/$txHash"
]);
?>
