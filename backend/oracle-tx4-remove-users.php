<?php
// TX4: Only allow requests from localhost (cron or admin panel on same server)
if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' && $_SERVER['REMOTE_ADDR'] !== '::1') {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized - localhost only']);
    exit();
}

header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-tx4-errors.log');

// Always log TX4 invocations to the admin-visible cron log
$_tx4LogFile = '/home/russell/Oracle_Project_v86/logs/tx4-cron.log';
function tx4log($msg) {
    global $_tx4LogFile;
    @file_put_contents($_tx4LogFile, "[" . date('Y-m-d H:i:s') . " UTC] " . $msg . "\n", FILE_APPEND);
}
tx4log("================================");
tx4log("V86 TX4 invoked (admin button or cron)");

putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

// ============================================================================
// STEP 1: FIND USERS TO REMOVE (EXHAUSTED CODES)
// ============================================================================

$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';
$predictionsFile = '/home/russell/Oracle_Project_v86/codes/oracle_predictions.json';

$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];
$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
$codeUsage = json_decode(file_get_contents($usageFile), true) ?? [];
$predictions = json_decode(file_get_contents($predictionsFile), true) ?? [];

// Find users who should be removed based on TWO criteria:
// CRITERIA 1: Exhausted users
//   - Code 2/2 used AND
//   - Points < 200 AND
//   - No active predictions
// CRITERIA 2: Inactive users (testing: 1 hour, production: 24-48 hours)
//   - No prediction within 1 hour of registering OR
//   - More than 1 hour since last prediction
$usersToRemove = [];
$currentTime = time();
$inactiveThreshold = 24 * 60 * 60; // 24 hours for production

foreach ($leaderboard as $user) {
    $username = $user['username'];
    
    // Skip if user not registered
    if (!isset($registrations[$username])) {
        continue;
    }
    
    $userCode = $registrations[$username]['code'];
    $registeredAt = $registrations[$username]['registered_at'] ?? 0;
    $usedCount = $codeUsage[$userCode] ?? 0;
    $userPoints = $user['points'] ?? 0;
    $removalReason = '';
    $shouldRemove = false;
    
    // CRITERIA 1: Check if exhausted (code 8/8 AND points < 200)
    if ($usedCount >= 8 && $userPoints < 200) {
        // SAFETY CHECK: Don't remove if user has active predictions waiting to mature
        $hasActivePrediction = false;
        foreach ($predictions as $pred) {
            if ($pred['username'] === $username && $pred['status'] === 'active') {
                $hasActivePrediction = true;
                error_log("TX4: Skipping $username - has active prediction waiting to mature");
                break;
            }
        }
        
        if (!$hasActivePrediction) {
            $shouldRemove = true;
            $removalReason = 'code exhausted and insufficient points for payout';
        }
    }
    
 // CRITERIA 2: Check if inactive
    if (!$shouldRemove) {
        // Get user's predictions
        $userPredictions = array_filter($predictions, function($pred) use ($username) {
            return $pred['username'] === $username;
        });
        
        // Find most recent activity time from multiple sources
        $lastActivityTime = $registeredAt; // Start with registration time
        
        // Check last prediction time
        if (!empty($userPredictions)) {
            foreach ($userPredictions as $pred) {
                $predTime = intval($pred['timestamp'] / 1000); // Convert ms to seconds
                if ($predTime > $lastActivityTime) {
                    $lastActivityTime = $predTime;
                }
            }
        }
        
        // Check last points award time (NEW)
        if (isset($user['last_points_award']) && $user['last_points_award'] > $lastActivityTime) {
            $lastActivityTime = $user['last_points_award'];
        }
        
        // Check last payout time (NEW)
        if (isset($user['last_payout_timestamp']) && $user['last_payout_timestamp'] > $lastActivityTime) {
            $lastActivityTime = $user['last_payout_timestamp'];
        }
        
        // Now check if inactive based on most recent activity
        $timeSinceLastActivity = $currentTime - $lastActivityTime;
        if ($timeSinceLastActivity > $inactiveThreshold) {
            // SAFETY CHECK: Don't remove if user has active predictions waiting to mature
            $hasActivePrediction = false;
            foreach ($predictions as $pred) {
                if ($pred['username'] === $username && $pred['status'] === 'active') {
                    $hasActivePrediction = true;
                    error_log("TX4: Skipping $username - has active prediction waiting to mature (inactive check)");
                    break;
                }
            }
            
            if (!$hasActivePrediction) {
                $shouldRemove = true;
                $removalReason = 'inactive - no activity for ' . ($inactiveThreshold / 3600) . ' hour(s)';
                error_log("TX4: Removing $username - last activity " . ($timeSinceLastActivity / 3600) . " hours ago");
            }
        }
    }
    
    // Add to removal list if criteria met
    if ($shouldRemove) {
        $usersToRemove[] = [
            'username' => $username,
            'points' => $userPoints,
            'reason' => $removalReason
        ];
    }
}

if (empty($usersToRemove)) {
    echo json_encode([
        'success' => false,
        'error' => 'No users eligible for removal',
        'message' => 'All users either have active codes or enough points for payout.',
        'logged' => tx4log("ℹ️ TX4 skipped — no users to remove")
    ]);
    exit;
}

// ============================================================================
// STEP 2: QUERY CURRENT SCRIPT UTXO
// ============================================================================

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';  // v86
$scriptUtxosFile = '/tmp/tx4-script-utxos-' . time() . '.json';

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

$scriptUtxoKey = array_keys($scriptUtxos)[0];
$scriptUtxoData = $scriptUtxos[$scriptUtxoKey];
$scriptUtxoValue = $scriptUtxoData['value']['lovelace'] ?? 0;

// ============================================================================
// STEP 3: EXTRACT CURRENT DATUM
// ============================================================================

if (!isset($scriptUtxoData['inlineDatum'])) {
    echo json_encode(['success' => false, 'error' => 'No inline datum found']);
    exit;
}

$currentDatum = $scriptUtxoData['inlineDatum'];
$existingPredictions = $currentDatum['fields'][0]['list'] ?? [];
$pointsLedger = $currentDatum['fields'][1]['list'] ?? [];
$adminPkh = $currentDatum['fields'][2]['bytes'] ?? '';

if (empty($adminPkh)) {
    echo json_encode(['success' => false, 'error' => 'Invalid datum structure']);
    exit;
}

// ============================================================================
// STEP 4: BUILD REDEEMER WITH USERNAMES TO REMOVE
// ============================================================================

// Convert usernames to hex for redeemer
$usernameListHex = [];
foreach ($usersToRemove as $userInfo) {
    $usernameListHex[] = ['bytes' => bin2hex($userInfo['username'])];
}

$redeemer = [
    'constructor' => 3,  // v84: RemoveExhaustedUsers is Constructor 3
    'fields' => [
        ['list' => $usernameListHex]
    ]
];

$redeemerFile = '/tmp/tx4-redeemer-' . time() . '.json';
file_put_contents($redeemerFile, json_encode($redeemer, JSON_PRETTY_PRINT));

// ============================================================================
// STEP 5: BUILD OUTPUT DATUM (VALIDATOR WILL VERIFY REMOVALS)
// ============================================================================

// Filter out users to remove from points ledger
$updatedLedger = array_values(array_filter($pointsLedger, function($entry) use ($usersToRemove) {
    $usernameHex = $entry['fields'][1]['bytes'];
    $username = hex2bin($usernameHex);
    
    foreach ($usersToRemove as $userInfo) {
        if ($userInfo['username'] === $username) {
            return false; // Remove this user
        }
    }
    return true; // Keep this user
}));

$newDatum = [
    'constructor' => 0,
    'fields' => [
        ['list' => $existingPredictions],  // Predictions unchanged
        ['list' => $updatedLedger],        // Users removed
        ['bytes' => $adminPkh]
    ]
];

$datumFile = '/tmp/tx4-datum-' . time() . '.json';
file_put_contents($datumFile, json_encode($newDatum, JSON_PRETTY_PRINT));

// ============================================================================
// STEP 6: BUILD AND EXECUTE TRANSACTION
// ============================================================================

// Get current slot
$slotCmd = "cardano-cli conway query tip --mainnet 2>&1";
exec($slotCmd, $slotOutput, $slotReturnCode);
$tipData = json_decode(implode('', $slotOutput), true);
$currentSlot = $tipData['slot'] ?? 0;

// Query admin wallet
$adminAddress = 'addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal';
$walletUtxosFile = '/tmp/tx4-wallet-' . time() . '.json';

$walletQueryCmd = "cardano-cli conway query utxo --address $adminAddress --mainnet --out-file $walletUtxosFile 2>&1";
exec($walletQueryCmd, $walletQueryOutput, $walletQueryReturnCode);

if ($walletQueryReturnCode !== 0 || !file_exists($walletUtxosFile)) {
    echo json_encode(['success' => false, 'error' => 'Failed to query wallet']);
    exit;
}

$walletUtxos = json_decode(file_get_contents($walletUtxosFile), true);

// Get UTxOs for fees and collateral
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
$adminSkey = '/home/russell/Oracle_Project_v86/wallets/payment.skey';
$adminPkhValue = '7ef6aab53e0146eed1071b38d12d2b6a76cd0c1ffb8844ee81900cad';

$rawTxFile = '/tmp/tx4-' . time() . '.raw';
$signedTxFile = '/tmp/tx4-' . time() . '.signed';

// Build transaction
$buildCmd = "cardano-cli conway transaction build " .
    "--tx-in $scriptUtxoKey " .
    "--tx-in-script-file $plutusScript " .
    "--tx-in-inline-datum-present " .
    "--tx-in-redeemer-file $redeemerFile " .
    "--tx-in $walletUtxo " .
    "--tx-in-collateral $collateralUtxo " .
    "--tx-out \"$scriptAddress+$scriptUtxoValue\" " .
    "--tx-out-inline-datum-file $datumFile " .
    "--change-address $adminAddress " .
    "--invalid-before $currentSlot " .
    "--required-signer-hash $adminPkhValue " .
    "--mainnet " .
    "--out-file $rawTxFile 2>&1";

exec($buildCmd, $buildOutput, $buildReturnCode);

if ($buildReturnCode !== 0 || !file_exists($rawTxFile)) {
    error_log("TX4 BUILD FAILED: " . implode("\n", $buildOutput));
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
    error_log("TX4 SIGN FAILED: " . implode("\n", $signOutput));
    echo json_encode(['success' => false, 'error' => 'Transaction signing failed']);
    exit;
}

// Submit transaction
$submitCmd = "cardano-cli conway transaction submit --mainnet --tx-file $signedTxFile 2>&1";
exec($submitCmd, $submitOutput, $submitReturnCode);

if ($submitReturnCode !== 0) {
    error_log("TX4 SUBMIT FAILED: " . implode("\n", $submitOutput));
    echo json_encode([
        'success' => false,
        'error' => 'Transaction submission failed',
        'details' => implode("\n", $submitOutput)
    ]);
    exit;
}

// Extract TX hash
$txHashCmd = "cardano-cli conway transaction txid --tx-file $signedTxFile 2>&1";
exec($txHashCmd, $txHashOutput, $txHashReturnCode);
$txHashRaw = trim(implode('', $txHashOutput));
$txHashJson = json_decode($txHashRaw, true);
$txHash = $txHashJson['txhash'] ?? $txHashRaw;

// ============================================================================
// STEP 7: ARCHIVE USERS TO HISTORY, THEN REMOVE FROM ACTIVE
// ============================================================================

// Archive users to history file before removing
$historyFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard_history.json';
$history = [];

if (file_exists($historyFile)) {
    $history = json_decode(file_get_contents($historyFile), true) ?? [];
}

// Add removed users to history with "retired" status
foreach ($usersToRemove as $userInfo) {
    $username = $userInfo['username'];
    
    // Find user's full data in leaderboard
    foreach ($leaderboard as $entry) {
        if ($entry['username'] === $username) {
            // Create history record
            $historyRecord = $entry;
            $historyRecord['status'] = 'retired';
            $historyRecord['retired_at'] = time();
            $historyRecord['retired_reason'] = $userInfo['reason'];
            $historyRecord['final_points'] = $userInfo['points'];
            $historyRecord['total_points_earned'] = $entry['total_points_earned'] ?? $userInfo['points'];
            $historyRecord['ada_earned'] = $entry['ada_earned'] ?? 0;
            
            // Add predictions count AND CODE to history
            if (isset($registrations[$username])) {
                $userCode = $registrations[$username]['code'];
                $historyRecord['code'] = $userCode;  // SAVE CODE IN HISTORY
                $usedPredictions = $codeUsage[$userCode] ?? 0;
                $historyRecord['predictions_used'] = $usedPredictions;
                $historyRecord['max_predictions'] = 8; // Current max for testing
            } else {
                $historyRecord['code'] = 'unknown';  // Fallback if not found
                $historyRecord['predictions_used'] = 0;
                $historyRecord['max_predictions'] = 8;
            }
            
            // Add to history (or update if already exists)
            $found = false;
            foreach ($history as &$histEntry) {
                if ($histEntry['username'] === $username) {
                    // Update existing history record
                    $histEntry = $historyRecord;
                    $found = true;
                    break;
                }
            }
            unset($histEntry);
            
            if (!$found) {
                // Add new history record
                $history[] = $historyRecord;
            }
            
            error_log("TX4: Archived $username to history (reason: {$userInfo['reason']})");
            break;
        }
    }
}

// Save updated history
file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT));

// Now remove users from active leaderboard
$updatedLeaderboard = array_values(array_filter($leaderboard, function($entry) use ($usersToRemove) {
    foreach ($usersToRemove as $userInfo) {
        if ($entry['username'] === $userInfo['username']) {
            return false; // Remove from leaderboard
        }
    }
    return true;
}));

file_put_contents($leaderboardFile, json_encode($updatedLeaderboard, JSON_PRETTY_PRINT));

// Remove INACTIVE users from registrations (so they can't log back in)
// But KEEP exhausted users in registrations (so they can view their history)
foreach ($usersToRemove as $userInfo) {
    $username = $userInfo['username'];
    
    // Only remove from registrations if the reason is "inactive"
    if (strpos($userInfo['reason'], 'inactive') !== false) {
        if (isset($registrations[$username])) {
            unset($registrations[$username]);
            error_log("TX4: Removed $username from registrations (inactive user)");
        }
    }
    // If reason is "exhausted", keep them in registrations for history access
}

file_put_contents($registrationsFile, json_encode($registrations, JSON_PRETTY_PRINT));

// ============================================================================
// SUCCESS RESPONSE
// ============================================================================

echo json_encode([
    'success' => true,
    'message' => count($usersToRemove) . ' user(s) removed from points ledger',
    'logged' => tx4log("✅ TX4 SUCCESS — " . count($usersToRemove) . " user(s) removed"),
    'users_removed' => $usersToRemove,
    'tx_hash' => $txHash,
    'cardanoscan_url' => "https://cardanoscan.io/transaction/$txHash"
]);
?>
