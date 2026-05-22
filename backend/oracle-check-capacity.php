<?php
header('Content-Type: application/json');

// File paths
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';

// Load data
$registrations = [];
$leaderboard = [];

if (file_exists($registrationsFile)) {
    $registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
}

if (file_exists($leaderboardFile)) {
    $leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];
}

// Count only users who are in BOTH registrations AND active leaderboard
// This excludes retired users who are only in registrations/history
$activeRegistrations = array_filter($registrations, function($data, $username) use ($leaderboard) {
    // Check if user is in active leaderboard (not retired)
    foreach ($leaderboard as $user) {
        if ($user['username'] === $username) {
            return true; // User is active
        }
    }
    return false; // User not in active leaderboard (retired)
}, ARRAY_FILTER_USE_BOTH);

$registeredUserCount = count($activeRegistrations);

// Also check on-chain datum for users with predictions
putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';  // v86 address
$scriptUtxosFile = '/tmp/capacity-check-' . time() . '.json';

$queryCmd = "cardano-cli conway query utxo --address $scriptAddress --mainnet --out-file $scriptUtxosFile 2>&1";
exec($queryCmd, $queryOutput, $queryReturnCode);

$datumUserCount = 0;

if ($queryReturnCode === 0 && file_exists($scriptUtxosFile)) {
    $scriptUtxos = json_decode(file_get_contents($scriptUtxosFile), true);
    
    if (!empty($scriptUtxos)) {
        // Get first UTxO and extract datum
        $scriptUtxoData = reset($scriptUtxos);
        
        if (isset($scriptUtxoData['inlineDatum'])) {
            $currentDatum = $scriptUtxoData['inlineDatum'];
            
            // Count active users in points ledger (fields[1].list)
            $pointsLedger = $currentDatum['fields'][1]['list'] ?? [];
            $datumUserCount = count($pointsLedger);
        }
    }
    
    // Clean up temp file
    @unlink($scriptUtxosFile);
}

// Take the maximum of registered users and datum users
$totalActiveUsers = max($registeredUserCount, $datumUserCount);

// Max capacity
$maxCapacity = 16; // (16 for production)

// Calculate available spots
$spotsAvailable = max(0, $maxCapacity - $totalActiveUsers);

// Determine status
$isFull = $totalActiveUsers >= $maxCapacity;

echo json_encode([
    'success' => true,
    'active_players' => $totalActiveUsers,
    'max_capacity' => $maxCapacity,
    'spots_available' => $spotsAvailable,
    'is_full' => $isFull,
    'registered_users' => $registeredUserCount,
    'datum_users' => $datumUserCount
]);
?>
