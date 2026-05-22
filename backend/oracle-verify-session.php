<?php
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['valid' => false, 'error' => 'POST method required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$code = $input['code'] ?? '';
$username = $input['username'] ?? '';
$address = $input['address'] ?? '';

if (empty($code) || empty($username) || empty($address)) {
    echo json_encode(['valid' => false, 'error' => 'Missing credentials']);
    exit;
}

// Load registrations
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';

if (!file_exists($registrationsFile)) {
    echo json_encode(['valid' => false, 'error' => 'No registrations found']);
    exit;
}

$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];

// Check if username exists and matches
if (!isset($registrations[$username])) {
    echo json_encode(['valid' => false, 'error' => 'User not registered']);
    exit;
}

$userData = $registrations[$username];

// Verify all credentials match
if ($userData['code'] !== $code || $userData['address'] !== $address) {
    echo json_encode(['valid' => false, 'error' => 'Invalid credentials']);
    exit;
}

// Valid session
echo json_encode([
    'valid' => true,
    'username' => $username
]);
?>
