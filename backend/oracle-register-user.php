<?php
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$code = $input['code'] ?? '';
$username = $input['username'] ?? '';
$address = $input['address'] ?? '';

// Validate inputs
if (empty($code) || empty($username) || empty($address)) {
    echo json_encode(['success' => false, 'error' => 'All fields required']);
    exit;
}

// Validate address format
if (!preg_match('/^addr1[a-z0-9]{53,}$/', $address)) {
    echo json_encode(['success' => false, 'error' => 'Invalid Cardano address format']);
    exit;
}

// ============================================================================
// BLACKLIST CHECK: Prevent reuse of retired codes, addresses, usernames
// ============================================================================

$historyFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard_history.json';
$retiredUsers = [];

if (file_exists($historyFile)) {
    $retiredUsers = json_decode(file_get_contents($historyFile), true) ?? [];
    
    // Build blacklist of retired codes, addresses, and usernames
    $blacklistedCodes = [];
    $blacklistedAddresses = [];
    $blacklistedUsernames = [];
    
    foreach ($retiredUsers as $retiredUser) {
        $blacklistedAddresses[] = $retiredUser['address'];
        $blacklistedUsernames[] = $retiredUser['username'];
    }
    
   // Get retired codes directly from history (code is now saved there)
    foreach ($retiredUsers as $retiredUser) {
        if (isset($retiredUser['code'])) {
            $blacklistedCodes[] = $retiredUser['code'];
        }
    }
    
    // Check if code is blacklisted
    if (in_array($code, $blacklistedCodes)) {
        echo json_encode([
            'success' => false, 
            'error' => 'This code has been retired and cannot be reused. Please contact admin for a new code.'
        ]);
        exit;
    }
    
    // Check if address is blacklisted
    if (in_array($address, $blacklistedAddresses)) {
        echo json_encode([
            'success' => false, 
            'error' => 'This wallet address was previously retired and cannot be reused. Please use a different address.'
        ]);
        exit;
    }
    
    // Check if username is blacklisted
    if (in_array($username, $blacklistedUsernames)) {
        echo json_encode([
            'success' => false, 
            'error' => 'This username was previously retired and cannot be reused. Please select a different username.'
        ]);
        exit;
    }
}

// Validate code first
$validCodesFile = '/home/russell/Oracle_Project_v86/codes/oracle_valid_codes.json';
$usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';

if (!file_exists($validCodesFile) || !file_exists($usageFile)) {
    echo json_encode(['success' => false, 'error' => 'System error']);
    exit;
}

// Master code check
if ($code !== '3471') {
    $validCodes = json_decode(file_get_contents($validCodesFile), true) ?? [];
    $usage = json_decode(file_get_contents($usageFile), true) ?? [];
    
    // Check if code exists
    $codeFound = false;
    foreach ($validCodes as $item) {
        if ($item['code'] === $code) {
            $codeFound = true;
            break;
        }
    }
    
    if (!$codeFound) {
        echo json_encode(['success' => false, 'error' => 'Invalid code']);
        exit;
    }
    
    // Check usage (changed to 2 max) - but allow exhausted users to still view game
    // They just can't make new predictions (handled in game page)
    $usedCount = $usage[$code] ?? 0;
    // Removed block - exhausted users can still access to view leaderboard and status
}

// Load registrations
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
if (!file_exists($registrationsFile)) {
    file_put_contents($registrationsFile, json_encode(new stdClass()));
}

// Server-side disclaimer acceptance check (belt-and-braces; frontend also enforces)
if (empty($input['disclaimer_accepted']) || $input['disclaimer_accepted'] !== true) {
    echo json_encode(['success' => false, 'error' => 'You must accept the terms to register.']);
    exit;
}

$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];

// After loading registrations, check if this code is already registered
foreach ($registrations as $existingUsername => $data) {
    if ($data['code'] === $code) {
        // User already registered with this code, redirect to game
        echo json_encode([
            'success' => true,
            'existing_user' => true,
            'username' => $existingUsername,
            'address' => $data['address'],
            'message' => 'Welcome back!'
        ]);
        exit;
    }
}

// ============================================================================
// CAPACITY CHECK: Maximum 8 active users
// ============================================================================

// Count only users who are in BOTH registrations AND active leaderboard
// This excludes retired users who are only in registrations/history
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];

// Count only users who are in BOTH registrations AND active leaderboard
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
// (registrations can be ahead if users haven't predicted yet)
$totalActiveUsers = max($registeredUserCount, $datumUserCount);

// Check if capacity reached (max 8 users)
if ($totalActiveUsers >= 16) {
    echo json_encode([
        'success' => false, 
        'error' => 'Game at capacity - please try again tomorrow',
        'message' => 'Maximum 16 active users. Please try again later when a slot opens.',
        'registered_users' => $registeredUserCount,
        'datum_users' => $datumUserCount
    ]);
    exit;
}

// Check if username already taken
if (isset($registrations[$username])) {
    echo json_encode(['success' => false, 'error' => 'Username already taken']);
    exit;
}

// Check if address is already registered to a different user
foreach ($registrations as $existingUsername => $data) {
    if ($data['address'] === $address && $existingUsername !== $username) {
        echo json_encode([
            'success' => false, 
            'error' => 'This address is already registered to username: ' . $existingUsername
        ]);
        exit;
    }
}

// Register user
$registrations[$username] = [
    'address' => $address,
    'code' => $code,
    'registered_at' => time(),
    'disclaimer_accepted' => true,
    'disclaimer_accepted_at' => $input['disclaimer_accepted_at'] ?? gmdate('c'),
    'disclaimer_version' => $input['disclaimer_version'] ?? 'v1.0'
];

// Save registrations
if (!file_put_contents($registrationsFile, json_encode($registrations, JSON_PRETTY_PRINT))) {
    echo json_encode(['success' => false, 'error' => 'Failed to save registration']);
    exit;
}

// Initialize user in leaderboard
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
if (!file_exists($leaderboardFile)) {
    file_put_contents($leaderboardFile, json_encode([]));
}

$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];

// Add user to leaderboard if not exists
$userExists = false;
foreach ($leaderboard as $entry) {
    if ($entry['username'] === $username) {
        $userExists = true;
        break;
    }
}

if (!$userExists) {
    $leaderboard[] = [
        'username' => $username,
        'address' => $address,
        'points' => 0,
        'ada_earned' => 0,
        'last_payout' => null
    ];
    file_put_contents($leaderboardFile, json_encode($leaderboard, JSON_PRETTY_PRINT));
}

echo json_encode([
    'success' => true,
    'message' => 'Registration successful',
    'username' => $username
]);
?>
