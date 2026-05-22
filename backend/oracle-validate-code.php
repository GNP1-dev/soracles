<?php
header('Content-Type: application/json');

// Rate limiting
$ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$rate_limit_file = '/tmp/oracle_rate_' . md5($ip) . '.json';

if (file_exists($rate_limit_file)) {
    $rate_data = json_decode(file_get_contents($rate_limit_file), true);
    if (time() - $rate_data['last_reset'] < 60) {
        if ($rate_data['attempts'] >= 10) {
            http_response_code(429);
            die(json_encode(['valid' => false, 'error' => 'Too many attempts. Wait 1 minute.']));
        }
    } else {
        $rate_data = ['attempts' => 0, 'last_reset' => time()];
    }
} else {
    $rate_data = ['attempts' => 0, 'last_reset' => time()];
}

$rate_data['attempts']++;
file_put_contents($rate_limit_file, json_encode($rate_data));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
   $input = json_decode(file_get_contents('php://input'), true);
    $code = $input['code'] ?? '';
    
    // ============================================================================
    // BLACKLIST CHECK: Prevent reuse of retired codes
    // ============================================================================
    $historyFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard_history.json';
    if (file_exists($historyFile)) {
        $retiredUsers = json_decode(file_get_contents($historyFile), true) ?? [];
        
        // Build blacklist of retired codes
        $blacklistedCodes = [];
        foreach ($retiredUsers as $retiredUser) {
            if (isset($retiredUser['code'])) {
                $blacklistedCodes[] = $retiredUser['code'];
            }
        }
        
        // Check if code is blacklisted
        if (in_array($code, $blacklistedCodes)) {
            echo json_encode([
                'valid' => false, 
                'error' => 'This code has been retired and cannot be reused. Please contact admin for a new code.'
            ]);
            exit;
        }
    }
    
    // Load codes
    $validCodesFile = '/home/russell/Oracle_Project_v86/codes/oracle_valid_codes.json';
    $usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';
    $registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
    
    if (!file_exists($validCodesFile) || !file_exists($usageFile)) {
        echo json_encode(['valid' => false, 'error' => 'System error']);
        exit;
    }
    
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
        echo json_encode(['valid' => false, 'error' => 'Invalid code']);
        exit;
    }
    
    // Check usage count
    $usedCount = $usage[$code] ?? 0;
    $remaining = 8 - $usedCount;
    
    // Check if this code is already registered to a user FIRST
    $existingUser = null;
    if (file_exists($registrationsFile)) {
        $registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
        
        foreach ($registrations as $username => $data) {
            if ($data['code'] === $code) {
                $existingUser = [
                    'username' => $username,
                    'address' => $data['address'],
                    'registered_at' => $data['registered_at'] ?? 0
                ];
                break;
            }
        }
    }
    
    // If this is an existing user, allow them in even if code is exhausted
    if ($existingUser) {
        // Code belongs to existing user - allow access even if exhausted
      echo json_encode([
	    'valid' => true,
	    'remaining' => $remaining,
	    'existing_user' => true,
	    'username' => $existingUser['username'],
	    'address' => $existingUser['address'],
	    'registered_at' => $existingUser['registered_at']  // ADD THIS
	]);
    } else {
        // New user - check if code has remaining uses
        if ($remaining <= 0) {
            echo json_encode(['valid' => false, 'error' => 'Code has been fully used (8/8 entries)']);
            exit;
        }
        
        // New user with valid code - proceed with registration
        echo json_encode([
            'valid' => true, 
            'remaining' => $remaining,
            'existing_user' => false
        ]);
    }
    
} else {
    http_response_code(405);
    echo json_encode(['valid' => false, 'error' => 'POST method required']);
}
?>
