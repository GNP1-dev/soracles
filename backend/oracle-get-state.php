<?php
header('Content-Type: application/json');

// ============================================================================
// CACHE SYSTEM: Reduce node load by caching results for 15 seconds
// ============================================================================
$cacheFile = '/var/www/html/Oracle_Project/cache-oracle-state-v86.json';
$cacheMaxAge = 120; // seconds

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheMaxAge) {
    // Return cached data
    echo file_get_contents($cacheFile);
    exit;
}
// If cache miss or expired, continue to query node...
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';
$leaderboardFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json';
$predictionsFile = '/home/russell/Oracle_Project_v86/codes/oracle_predictions.json';

// Initialize files if they don't exist
if (!file_exists($registrationsFile)) {
    file_put_contents($registrationsFile, json_encode(new stdClass()));
}
if (!file_exists($leaderboardFile)) {
    file_put_contents($leaderboardFile, json_encode([]));
}
if (!file_exists($predictionsFile)) {
    file_put_contents($predictionsFile, json_encode([]));
}

/**
 * Get current script balance
 * Returns total lovelace at script address in ADA
 */
function getScriptBalance() {
    putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');
    
    $scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';
    $tmpFile = '/tmp/script-balance-query-' . time() . '.json';
    
    $cmd = "cardano-cli conway query utxo --address {$scriptAddress} --mainnet --out-file {$tmpFile} 2>&1";
    exec($cmd, $output, $returnCode);
    
    if ($returnCode !== 0 || !file_exists($tmpFile)) {
        error_log("Failed to query script balance: " . implode("\n", $output));
        return 0;
    }
    
    $utxos = json_decode(file_get_contents($tmpFile), true);
    unlink($tmpFile);
    
    if (empty($utxos)) {
        return 0;
    }
    
    $totalLovelace = 0;
    foreach ($utxos as $utxo) {
        if (isset($utxo['value']['lovelace'])) {
            $totalLovelace += $utxo['value']['lovelace'];
        }
    }
    
    return round($totalLovelace / 1000000, 2); // Return as ADA with 2 decimals
}

/**
 * Get current ADA/USD price from Charli3 Oracle
 * Returns array with price and timestamp
 */
function getOraclePrice() {
    // Set environment variable for cardano-cli
    putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');
    
    // Charli3 Oracle details
    $oracleAddress = 'addr1wyvxns52tsgz8ggvrh4np5gjyfk0g5fshqq2ytvu9t7pe8qp3adw6';
    $policyId = '08c56c0fa73748a23c3bc1d9e6a60a4187416fc4ff8fe3475506990e';
    $tokenName = '4f7261636c6546656564'; // OracleFeed
    
    // Query oracle address for UTxOs
    $tmpFile = '/tmp/oracle-price-query-' . time() . '.json';
    $cmd = "cardano-cli conway query utxo --address {$oracleAddress} --mainnet --out-file {$tmpFile} 2>&1";
    exec($cmd, $output, $returnCode);
    
    if ($returnCode !== 0 || !file_exists($tmpFile)) {
        error_log("Failed to query oracle UTxOs: " . implode("\n", $output));
        return ['price' => 0.67, 'timestamp' => null]; // Fallback
    }
    
    $utxos = json_decode(file_get_contents($tmpFile), true);
    unlink($tmpFile); // Cleanup
    
    if (empty($utxos)) {
        error_log("No UTxOs found at oracle address");
        return ['price' => 0.67, 'timestamp' => null];
    }
    
    // Find the UTxO with OracleFeed token
    $oracleUtxo = null;
    foreach ($utxos as $utxoKey => $utxoData) {
        if (isset($utxoData['value'][$policyId][$tokenName]) && 
            $utxoData['value'][$policyId][$tokenName] == 1) {
            $oracleUtxo = $utxoData;
            break;
        }
    }
    
    if (!$oracleUtxo) {
        error_log("OracleFeed token not found in oracle UTxOs");
        return ['price' => 0.67, 'timestamp' => null];
    }
    
    // Extract inline datum
    if (!isset($oracleUtxo['inlineDatum'])) {
        error_log("No inline datum found in oracle UTxO");
        return ['price' => 0.67, 'timestamp' => null];
    }
    
    $datum = $oracleUtxo['inlineDatum'];
    
    // Parse OracleFeed datum structure:
    // Constructor 0 [
    //   Constructor 2 [
    //     Map [(0, price), (1, timestamp), (2, expiry)]
    //   ]
    // ]
    
    try {
        // The datum is Constructor 0 with fields array
        if ($datum['constructor'] !== 0) {
            throw new Exception("Unexpected datum constructor");
        }
        
        // Get the first field (Constructor 2)
        $priceData = $datum['fields'][0];
        if ($priceData['constructor'] !== 2) {
            throw new Exception("Unexpected price data constructor");
        }
        
        // Get the map from the first field of Constructor 2
        $priceMap = $priceData['fields'][0]['map'];
        
        // Extract both price (key = 0) and timestamp (key = 1)
        $priceInDecimals = null;
        $oracleTimestamp = null;
        
        foreach ($priceMap as $entry) {
            if ($entry['k']['int'] == 0) {
                $priceInDecimals = $entry['v']['int'];
            } elseif ($entry['k']['int'] == 1) {
                $oracleTimestamp = $entry['v']['int'];
            }
        }
        
        if ($priceInDecimals === null) {
            throw new Exception("Price not found in datum map");
        }
        
        // Convert from 6 decimals to USD format
        // e.g., 664000 -> 0.664
        $priceUSD = $priceInDecimals / 1000000;
        
        // Convert timestamp from milliseconds to seconds (Unix timestamp)
        $timestampSeconds = $oracleTimestamp ? intval($oracleTimestamp / 1000) : null;
        
        // Return full 6-decimal precision (no rounding)
        return [
            'price' => $priceUSD,
            'timestamp' => $timestampSeconds
        ];
        
    } catch (Exception $e) {
        error_log("Failed to parse oracle datum: " . $e->getMessage());
        return ['price' => 0.67, 'timestamp' => null]; // Fallback
    }
}

try {
    $registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];
    $leaderboard = json_decode(file_get_contents($leaderboardFile), true) ?? [];
    // Load code usage and registrations to calculate predictions remaining
$usageFile = '/home/russell/Oracle_Project_v86/codes/oracle_code_usage.json';
$registrationsFile = '/home/russell/Oracle_Project_v86/codes/oracle_registrations.json';

$codeUsage = json_decode(file_get_contents($usageFile), true) ?? [];
$registrations = json_decode(file_get_contents($registrationsFile), true) ?? [];

// Add predictions_remaining to each leaderboard entry
foreach ($leaderboard as &$entry) {
    $username = $entry['username'];
    
    // Find user's code
    $userCode = null;
    if (isset($registrations[$username])) {
        $userCode = $registrations[$username]['code'];
    }
    
    // Calculate predictions remaining (max 2 for testing)
    $maxPredictions = 8; // Change to 3 or 5 in production
    $usedPredictions = 0;
    
    if ($userCode) {
        $usedPredictions = $codeUsage[$userCode] ?? 0;
    }
    
    $entry['predictions_remaining'] = max(0, $maxPredictions - $usedPredictions);
    $entry['predictions_used'] = $usedPredictions;
    $entry['max_predictions'] = $maxPredictions;
}
unset($entry);
    
    $predictions = json_decode(file_get_contents($predictionsFile), true) ?? [];
    
    // Convert registrations object to array format
    $registrationsList = [];
    foreach ($registrations as $username => $data) {
        $registrationsList[] = [
            'username' => $username,
            'address' => $data['address'] ?? ''
        ];
    }
    
    // Get live oracle price and timestamp
    $oracleData = getOraclePrice();
    
    // Get script balance
    $scriptBalance = getScriptBalance();
    
    // Load retired players history
    $historyFile = '/home/russell/Oracle_Project_v86/codes/oracle_leaderboard_history.json';
    $history = [];
    if (file_exists($historyFile)) {
        $history = json_decode(file_get_contents($historyFile), true) ?? [];
    }
    
   $responseData = json_encode([
        'success' => true,
        'registrations' => $registrationsList,
        'leaderboard' => $leaderboard,
        'history' => $history,
        'predictions' => $predictions,
        'oracle_price' => $oracleData['price'],
        'oracle_timestamp' => $oracleData['timestamp'],
        'script_balance' => $scriptBalance,
        'query_timestamp' => time()
    ]);
// Save to cache for future requests
   $cacheResult = file_put_contents($cacheFile, $responseData);
    error_log("Cache write result: " . ($cacheResult !== false ? "SUCCESS ($cacheResult bytes)" : "FAILED"));
    
    // Return to client
    echo $responseData;    
    
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
?>
