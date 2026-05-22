<?php
session_start();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';
    
    if ($action === 'check') {
        // Check if already logged in
        if (isset($_SESSION['oracle_admin_logged_in']) && $_SESSION['oracle_admin_logged_in'] === true) {
            echo json_encode(['success' => true, 'loggedIn' => true]);
        } else {
            echo json_encode(['success' => true, 'loggedIn' => false]);
        }
        exit();
    }
    
    if ($action === 'login') {
        $password = $input['password'] ?? '';
        
        // Load admin password from config
        $config = json_decode(file_get_contents('/home/russell/giveaway-config.json'), true);
        $adminPassword = $config['admin_password'] ?? '';
        
        if ($password === $adminPassword) {
            $_SESSION['oracle_admin_logged_in'] = true;
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid password']);
        }
        exit();
    }
    
    if ($action === 'logout') {
        $_SESSION['oracle_admin_logged_in'] = false;
        session_destroy();
        echo json_encode(['success' => true]);
        exit();
    }
    
    echo json_encode(['success' => false, 'error' => 'Invalid action']);
} else {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
}
?>
