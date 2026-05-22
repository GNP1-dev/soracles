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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';
    
    if (empty($action)) {
        echo json_encode(['success' => false, 'error' => 'Invalid action']);
        exit();
    }
    
    // Define file paths
    $validCodesFile = '/home/russell/Oracle_Project_v86/codes/oracle_valid_codes.json';
    $usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';
    
    // Initialize files if they don't exist
    if (!file_exists($validCodesFile)) {
        file_put_contents($validCodesFile, json_encode([]));
    }
    if (!file_exists($usageFile)) {
        file_put_contents($usageFile, json_encode(new stdClass()));
    }
    
    switch ($action) {
        case 'list':
            handleListCodes($validCodesFile, $usageFile);
            break;
            
        case 'add':
            handleAddCode($input['code'] ?? '', $validCodesFile);
            break;
            
        case 'delete':
            handleDeleteCode($input['code'] ?? '', $validCodesFile, $usageFile);
            break;
            
        default:
            echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
} else {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST method required']);
}

function handleListCodes($validCodesFile, $usageFile) {
    try {
        $validCodes = json_decode(file_get_contents($validCodesFile), true) ?? [];
        $usage = json_decode(file_get_contents($usageFile), true) ?? [];
        
        // Load registrations to match usernames and registration dates
        $registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
        $registrations = [];
        if (file_exists($registrationsFile)) {
            $registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
        }
        
        // Create a code-to-user lookup
        $codeToUser = [];
        foreach ($registrations as $username => $data) {
            if (isset($data['code'])) {
                $codeToUser[$data['code']] = [
                    'username' => $username,
                    'registered_at' => $data['registered_at'] ?? null
                ];
            }
        }
        
        $codes = array_map(function($item) use ($usage, $codeToUser) {
            $code = $item['code'];
            $tag = $item['tag'] ?? null;
            $usedCount = $usage[$code] ?? 0;
            $createdAt = $item['created_at'] ?? null;
            
            $username = null;
            $registeredAt = null;
            if (isset($codeToUser[$code])) {
                $username = $codeToUser[$code]['username'];
                $registeredAt = $codeToUser[$code]['registered_at'];
            }
            
            return [
                'code' => $code,
                'tag' => $tag,
                'username' => $username,
                'created_at' => $createdAt,
                'registered_at' => $registeredAt,
                'used' => $usedCount,
                'remaining' => 8 - $usedCount,
                'active' => (8 - $usedCount) > 0
            ];
        }, $validCodes);
        
        $total = count($codes);
        $active = count(array_filter($codes, function($c) { return $c['active']; }));
        $exhausted = $total - $active;
        
        echo json_encode([
            'success' => true,
            'codes' => $codes,
            'stats' => [
                'total' => $total,
                'active' => $active,
                'exhausted' => $exhausted
            ]
        ]);
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

function handleAddCode($code, $validCodesFile) {
    try {
        global $input;
        $tag = $input['tag'] ?? '';
        
        // Auto-generate code if not provided
        if (empty($code)) {
            $code = 'oracle' . bin2hex(random_bytes(4));
        }
        
        // Validate code format
        if (!preg_match('/^[a-zA-Z0-9]+$/', $code)) {
            echo json_encode(['success' => false, 'error' => 'Code can only contain letters and numbers']);
            return;
        }
        
        $validCodes = json_decode(file_get_contents($validCodesFile), true) ?? [];
        
        // Check if code already exists
        foreach ($validCodes as $item) {
            if ($item['code'] === $code) {
                echo json_encode(['success' => false, 'error' => 'Code already exists']);
                return;
            }
        }
        
        // Add new code with optional tag and creation timestamp
        $newCode = [
            'code' => $code,
            'created_at' => time()
        ];
        
        if (!empty($tag)) {
            $newCode['tag'] = $tag;
        }
        
        $validCodes[] = $newCode;
        
        file_put_contents($validCodesFile, json_encode($validCodes, JSON_PRETTY_PRINT));
        
        $tagInfo = !empty($tag) ? " (Tagged: $tag)" : "";
        echo json_encode(['success' => true, 'code' => $code, 'message' => "Code $code created (8 predictions)$tagInfo"]);
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

function handleDeleteCode($code, $validCodesFile, $usageFile) {
    try {
        if (empty($code)) {
            echo json_encode(['success' => false, 'error' => 'Code cannot be empty']);
            return;
        }
        
        $validCodes = json_decode(file_get_contents($validCodesFile), true) ?? [];
        $filteredCodes = array_filter($validCodes, function($item) use ($code) {
            return $item['code'] !== $code;
        });
        
        file_put_contents($validCodesFile, json_encode(array_values($filteredCodes), JSON_PRETTY_PRINT));
        
        // Remove from usage tracking
        $usage = json_decode(file_get_contents($usageFile), true) ?? [];
        unset($usage[$code]);
        file_put_contents($usageFile, json_encode($usage, JSON_PRETTY_PRINT));
        
        echo json_encode(['success' => true, 'message' => 'Code deleted']);
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}
?>
