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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$username = $input['username'] ?? '';

if (empty($username)) {
    echo json_encode(['success' => false, 'error' => 'Username required']);
    exit;
}

// Load files
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$validCodesFile = '/home/russell/Oracle_Project_v86/codes/oracle_valid_codes.json';
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';

if (!file_exists($registrationsFile)) {
    echo json_encode(['success' => false, 'error' => 'Registrations file not found']);
    exit;
}

$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
$validCodes = json_decode(file_get_contents($validCodesFile), true) ?? [];
$leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];

// Find user
if (!isset($registrations[$username])) {
    echo json_encode(['success' => false, 'error' => 'User not found']);
    exit;
}

$userReg = $registrations[$username];
$userCode = $userReg['code'] ?? 'Unknown';

// Find tag from valid codes
$tag = null;
foreach ($validCodes as $codeItem) {
    if ($codeItem['code'] === $userCode) {
        $tag = $codeItem['tag'] ?? null;
        break;
    }
}

// Find points from leaderboard
$points = 0;
$adaEarned = 0;
foreach ($leaderboard as $entry) {
    if ($entry['username'] === $username) {
        $points = $entry['points'] ?? 0;
        $adaEarned = $entry['ada_earned'] ?? 0;
        break;
    }
}

echo json_encode([
    'success' => true,
    'username' => $username,
    'address' => $userReg['address'],
    'code' => $userCode,
    'tag' => $tag,
    'points' => $points,
    'ada_earned' => $adaEarned,
    'registered_at' => $userReg['registered_at'] ?? null
]);
?>
