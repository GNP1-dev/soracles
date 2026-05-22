<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

// Log errors to file instead of displaying
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-tx3-errors.log');

// Always log TX3 invocations to the admin-visible cron log (admin button + cron wrapper both)
$_tx3LogFile = '/home/russell/Oracle_Project_v86/logs/tx3-cron.log';
function tx3log($msg) {
    global $_tx3LogFile;
    @file_put_contents($_tx3LogFile, "[" . date('Y-m-d H:i:s') . " UTC] " . $msg . "\n", FILE_APPEND);
}
tx3log("================================");
tx3log("V86 TX3 invoked (admin button or cron)");
putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

// File paths
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
$usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';

// Check files exist
if (!file_exists($leaderboardFile)) {
    echo json_encode(['success' => false, 'error' => 'Leaderboard file not found']);
    exit;
}

// Load leaderboard and code usage
$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];
$codeUsage = json_decode(file_get_contents($usageFile), true) ?? [];

// ============================================================================
// STEP 1: QUERY CURRENT SCRIPT UTXO
// ============================================================================

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';  // v86 address
$scriptUtxosFile = '/tmp/script-utxos-tx3-' . time() . '.json';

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
$scriptUtxo = $scriptUtxos[$scriptUtxoKey];
$scriptValue = $scriptUtxo['value']['lovelace'];

// Extract datum
if (!isset($scriptUtxo['inlineDatum'])) {
    echo json_encode(['success' => false, 'error' => 'Script UTxO has no inline datum']);
    exit;
}

$datum = $scriptUtxo['inlineDatum'];
$existingPredictions = $datum['fields'][0]['list'] ?? [];
$pointsLedger = $datum['fields'][1]['list'] ?? [];
$adminPkh = $datum['fields'][2]['bytes'] ?? '';

if (empty($pointsLedger)) {
    echo json_encode(['success' => false, 'error' => 'No users in points ledger']);
    exit;
}

if (empty($pointsLedger)) {
    echo json_encode(['success' => false, 'error' => 'No users in points ledger']);
    exit;
}

// ============================================================================
// STEP 2: CALCULATE TIERED PAYOUTS (v83)
// ============================================================================

	// NEW v86 4-tier:
	$tier1Points = 50000;  // 50,000 points = 100 ADA
	$tier1Ada = 100000000;

	$tier2Points = 10000;  // 10,000 points = 20 ADA
	$tier2Ada = 20000000;

	$tier3Points = 1000;   // 1,000 points = 10 ADA
	$tier3Ada = 10000000;

	$tier4Points = 200;    // 200 points = 5 ADA
	$tier4Ada = 5000000;

// Function to calculate payout tier
function calculatePayout($points) {
    global $tier1Points, $tier1Ada, $tier2Points, $tier2Ada, $tier3Points, $tier3Ada, $tier4Points, $tier4Ada;
    
    if ($points >= $tier1Points) {
        return ['ada' => $tier1Ada, 'points_deducted' => $tier1Points, 'tier' => 1];
    } elseif ($points >= $tier2Points) {
        return ['ada' => $tier2Ada, 'points_deducted' => $tier2Points, 'tier' => 2];
    } elseif ($points >= $tier3Points) {
        return ['ada' => $tier3Ada, 'points_deducted' => $tier3Points, 'tier' => 3];
    } elseif ($points >= $tier4Points) {
        return ['ada' => $tier4Ada, 'points_deducted' => $tier4Points, 'tier' => 4];
    } else {
        return ['ada' => 0, 'points_deducted' => 0, 'tier' => 0];
    }
}

$usersToPayout = [];
$updatedPointsLedger = [];

foreach ($pointsLedger as $entry) {
    $userPkh = $entry['fields'][0]['bytes'];
    $usernameHex = $entry['fields'][1]['bytes'];
    $currentPoints = $entry['fields'][2]['int'];
    
    // Calculate their payout tier
    $payout = calculatePayout($currentPoints);
    
    if ($payout['ada'] > 0) {
        // User qualifies for payout
        $username = hex2bin($usernameHex);
        
        // Look up user's address from leaderboard
        $userAddress = null;
        foreach ($leaderboard as $ledgerEntry) {
            if ($ledgerEntry['username'] === $username) {
                $userAddress = $ledgerEntry['address'];
                break;
            }
        }
        
        if (!$userAddress) {
            error_log("User $username not found in leaderboard - skipping payout");
            // Keep their points, don't reset
            $updatedPointsLedger[] = $entry;
            continue;
        }
        
        $usersToPayout[] = [
            'pkh' => $userPkh,
            'username' => $username,
            'address' => $userAddress,
            'points_before' => $currentPoints,
            'points_deducted' => $payout['points_deducted'],
            'points_after' => $currentPoints - $payout['points_deducted'],
            'ada' => $payout['ada'],
            'tier' => $payout['tier']
        ];
        
        // Deduct points (user keeps remainder)
        $remainingPoints = $currentPoints - $payout['points_deducted'];
        $updatedPointsLedger[] = [
            'constructor' => 0,
            'fields' => [
                ['bytes' => $userPkh],
                ['bytes' => $usernameHex],
                ['int' => $remainingPoints]
            ]
        ];
    } else {
        // User doesn't qualify - keep their points unchanged
        $updatedPointsLedger[] = $entry;
    }
}

if (empty($usersToPayout)) {
    tx3log("ℹ️ TX3 skipped — no users have 200+ points for payout");
    echo json_encode(['success' => false, 'error' => 'No users have 200+ points for payout']);
    exit;
}

// ============================================================================
// STEP 2.5: MARK USERS FOR REMOVAL IF CODE EXHAUSTED
// ============================================================================

$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];

foreach ($usersToPayout as $user) {
    $username = $user['username'];
    
    // Find user's code
    $userCode = null;
    if (isset($registrations[$username])) {
        $userCode = $registrations[$username]['code'];
    }
    
    if ($userCode) {
        // Check code usage
        $usedCount = $codeUsage[$userCode] ?? 0;
        
        // If code is exhausted (8/8 predictions used), mark for removal
        if ($usedCount >= 8) {
            // Find user in leaderboard and mark them
            foreach ($leaderboard as &$ledgerEntry) {
                if ($ledgerEntry['username'] === $username) {
                    $ledgerEntry['pending_removal'] = true;
                    $ledgerEntry['removal_marked_at'] = time();
                    error_log("TX3: Marked $username for removal (code exhausted: 2/2)");
                    break;
                }
            }
            unset($ledgerEntry);
        }
    }
}

// Save updated leaderboard with removal marks
// ============================================================================
// STEP 3: BUILD OUTPUT DATUM
// ============================================================================

$outputDatum = [
    'constructor' => 0,
    'fields' => [
        ['list' => $existingPredictions], // Predictions unchanged (v83: may have immature predictions)
        ['list' => $updatedPointsLedger], // Points deducted based on tier
        ['bytes' => $adminPkh]
    ]
];

$datumFile = '/tmp/tx3-output-' . time() . '.json';
if (!file_put_contents($datumFile, json_encode($outputDatum, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to create datum file']);
    exit;
}

// ============================================================================
// STEP 4: BUILD METADATA FILE
// ============================================================================

$payoutSummary = [];
foreach ($usersToPayout as $user) {
    $adaAmount = $user['ada'] / 1000000;
    $payoutSummary[] = "{$user['username']}: {$adaAmount} ADA (Tier {$user['tier']})";
}

$metadata = [
    '674' => [
        'msg' => array_merge(
            ['TX3: Tiered Payout (v83)'],
            $payoutSummary
        )
    ]
];

$metadataFile = '/tmp/tx3-metadata-' . time() . '.json';
if (!file_put_contents($metadataFile, json_encode($metadata, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to create metadata file']);
    exit;
}

// ============================================================================
// STEP 5: QUERY WALLET UTXOS FOR FEES
// ============================================================================

$walletAddress = 'addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal';
$walletUtxosFile = '/tmp/wallet-utxos-tx3-' . time() . '.json';

$walletQueryCmd = "cardano-cli conway query utxo --address $walletAddress --mainnet --out-file $walletUtxosFile 2>&1";
exec($walletQueryCmd, $walletQueryOutput, $walletQueryReturnCode);

if ($walletQueryReturnCode !== 0 || !file_exists($walletUtxosFile)) {
    echo json_encode(['success' => false, 'error' => 'Failed to query wallet']);
    exit;
}

$walletUtxos = json_decode(file_get_contents($walletUtxosFile), true);
if (empty($walletUtxos)) {
    echo json_encode(['success' => false, 'error' => 'No UTxOs in wallet for fees']);
    exit;
}

// Calculate total needed: payout amount + estimated fees (2 ADA buffer)
$totalPayoutLovelace = 0;
foreach ($usersToPayout as $user) {
    $totalPayoutLovelace += $user['ada'];
}
$minRequired = $totalPayoutLovelace + 2000000; // payout + 2 ADA buffer for fees

// Find suitable UTxO with enough ADA for payout + fees
$feeUtxo = null;
foreach ($walletUtxos as $utxoKey => $utxo) {
    $lovelace = $utxo['value']['lovelace'] ?? 0;
    if ($lovelace >= $minRequired) {
        $feeUtxo = $utxoKey;
        break;
    }
}

if (!$feeUtxo) {
    $requiredAda = $minRequired / 1000000;
    echo json_encode(['success' => false, 'error' => "No UTxO with enough ADA. Need {$requiredAda} ADA (payout + fees)"]);
    exit;
}

// Find collateral UTxO
$collateralUtxo = null;
foreach ($walletUtxos as $utxoKey => $utxo) {
    if ($utxoKey !== $feeUtxo && isset($utxo['value']['lovelace']) && $utxo['value']['lovelace'] >= 5000000) {
        $collateralUtxo = $utxoKey;
        break;
    }
}

if (!$collateralUtxo) {
    echo json_encode(['success' => false, 'error' => 'No suitable collateral UTxO']);
    exit;
}

// ============================================================================
// STEP 6: BUILD TRANSACTION
// ============================================================================

$currentSlot = intval(shell_exec("cardano-cli conway query tip --mainnet | jq -r '.slot'"));

// Total payout already calculated above

// Calculate remaining script value
$remainingScriptValue = $scriptValue; // No ADA leaving script (admin pays from wallet)

// Build transaction with payout outputs
$buildCmd = "cardano-cli conway transaction build";
$buildCmd .= " --tx-in $scriptUtxoKey";
$buildCmd .= " --tx-in-script-file /home/russell/Oracle_Project_v86/plutus-binaries/oracle-prediction-v86.plutus";
$buildCmd .= " --tx-in-inline-datum-present";
$buildCmd .= " --tx-in-redeemer-file /home/russell/Oracle_Project_v86/datums/tx3-payout-v4.json";
$buildCmd .= " --tx-in $feeUtxo";
$buildCmd .= " --tx-in-collateral $collateralUtxo";

// Add payout output for each qualifying user
foreach ($usersToPayout as $user) {
    $buildCmd .= " --tx-out \"{$user['address']}+{$user['ada']}\"";
}

// Script continues at same address with updated datum
$buildCmd .= " --tx-out \"$scriptAddress+$remainingScriptValue\"";
$buildCmd .= " --tx-out-inline-datum-file $datumFile";
$buildCmd .= " --change-address $walletAddress";
$buildCmd .= " --invalid-before $currentSlot";
$buildCmd .= " --required-signer-hash 7ef6aab53e0146eed1071b38d12d2b6a76cd0c1ffb8844ee81900cad";
$buildCmd .= " --metadata-json-file $metadataFile";
$buildCmd .= " --mainnet";
$buildCmd .= " --out-file /tmp/tx3.raw 2>&1";

exec($buildCmd, $buildOutput, $buildReturnCode);

if ($buildReturnCode !== 0 || !file_exists('/tmp/tx3.raw')) {
    error_log("TX BUILD FAILED: " . implode("\n", $buildOutput));
    echo json_encode([
        'success' => false,
        'error' => 'Transaction build failed',
        'details' => implode("\n", $buildOutput)
    ]);
    exit;
}

// ============================================================================
// STEP 7: SIGN TRANSACTION
// ============================================================================

$signCmd = "cardano-cli conway transaction sign";
$signCmd .= " --tx-body-file /tmp/tx3.raw";
$signCmd .= " --signing-key-file /home/russell/Oracle_Project_v86/wallets/payment.skey";
$signCmd .= " --mainnet";
$signCmd .= " --out-file /tmp/tx3.signed 2>&1";

exec($signCmd, $signOutput, $signReturnCode);

if ($signReturnCode !== 0 || !file_exists('/tmp/tx3.signed')) {
    error_log("TX SIGN FAILED: " . implode("\n", $signOutput));
    echo json_encode(['success' => false, 'error' => 'Transaction signing failed']);
    exit;
}

// ============================================================================
// STEP 8: SUBMIT TRANSACTION
// ============================================================================

$submitCmd = "cardano-cli conway transaction submit --mainnet --tx-file /tmp/tx3.signed 2>&1";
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

// Extract TX hash
$txHashOutput = trim(shell_exec("cardano-cli conway transaction txid --tx-file /tmp/tx3.signed"));
$txHashJson = json_decode($txHashOutput, true);
$txHash = $txHashJson['txhash'] ?? $txHashOutput;

if (empty($txHash)) {
    error_log("Failed to extract TX hash");
    $txHash = 'unknown';
}

// ============================================================================
// STEP 9: UPDATE LEADERBOARD (ONLY AFTER SUCCESSFUL TX SUBMISSION)
// ============================================================================

// Now safe to mark users for removal and update points (TX succeeded)
$currentTimestamp = time();
foreach ($usersToPayout as $user) {
    $username = $user['username'];
    $adaEarned = $user['ada'] / 1000000;
    
    $userFound = false;
    foreach ($leaderboard as &$entry) {
        if ($entry['username'] === $username) {
            $entry['points'] = $user['points_after'];
            $entry['ada_earned'] = ($entry['ada_earned'] ?? 0) + $adaEarned;
            $entry['recent_payout'] = $adaEarned;
            $entry['last_payout'] = date('Y-m-d H:i:s');
            $entry['last_payout_timestamp'] = $currentTimestamp;
            
            // Check if user's code is exhausted AND points below payout threshold
            // Only mark for removal if they can't earn any more ADA
            if (isset($registrations[$username])) {
                $userCode = $registrations[$username]['code'];
                $usedCount = $codeUsage[$userCode] ?? 0;
                
                // Mark for removal only if: code exhausted (8/8) AND points < 200 (can't get more payouts)
                if ($usedCount >= 8 && $user['points_after'] < 200) {
                    $entry['pending_removal'] = true;
                    $entry['removal_marked_at'] = time();
                    error_log("TX3: Marked $username for removal (code exhausted: 8/8, points: {$user['points_after']} < 200)");
                }
            }
            
            $userFound = true;
            break;
        }
    }
    unset($entry);
    
    if (!$userFound) {
        error_log("User $username not found in leaderboard for update");
    }
}

file_put_contents($leaderboardFile, json_encode($leaderboard, JSON_PRETTY_PRINT));

// ============================================================================
// SUCCESS RESPONSE
// ============================================================================

$payoutDetails = [];
foreach ($usersToPayout as $user) {
    $payoutDetails[] = [
        'username' => $user['username'],
        'points_before' => $user['points_before'],
        'points_deducted' => $user['points_deducted'],
        'points_after' => $user['points_after'],
        'ada_paid' => $user['ada'] / 1000000
    ];
}

tx3log("✅ TX3 SUCCESS — " . count($usersToPayout) . " user(s) paid, TX hash: " . $txHash);
foreach ($payoutDetails as $pd) {
    tx3log("   → {$pd['username']}: {$pd['ada_paid']} ADA (points {$pd['points_before']}→{$pd['points_after']})");
}
echo json_encode([
    'success' => true,
    'message' => count($usersToPayout) . ' user(s) paid out',
    'payout_details' => $payoutDetails,
    'tx_hash' => $txHash,
    'cardanoscan_url' => "https://cardanoscan.io/transaction/$txHash"
]);
?>
