<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-query-errors.log');

// ============================================================================
// CACHE: Return cached admin UTxOs if less than 30 seconds old
// ============================================================================
$cacheFile = '/var/www/html/Oracle_Project/cache-admin-utxos-v86.json';
$cacheMaxAge = 120; // seconds

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheMaxAge) {
    echo file_get_contents($cacheFile);
    exit;
}

// Cache miss - query the node
putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

$adminAddress = 'addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal';
$tmpFile = '/tmp/admin-utxos-' . time() . '.json';

$cmd = "cardano-cli conway query utxo --address $adminAddress --mainnet --out-file $tmpFile 2>&1";
exec($cmd, $output, $returnCode);

if ($returnCode !== 0 || !file_exists($tmpFile)) {
    error_log("Failed to query admin UTxOs: " . implode("\n", $output));
    echo json_encode([
        'success' => false,
        'error' => 'Failed to query blockchain: ' . implode(' ', $output)
    ]);
    exit;
}

$utxos = json_decode(file_get_contents($tmpFile), true);
unlink($tmpFile);

if ($utxos === null) {
    echo json_encode([
        'success' => false,
        'error' => 'Failed to parse UTxO data'
    ]);
    exit;
}

$responseData = json_encode([
    'success' => true,
    'utxos' => $utxos,
    'address' => $adminAddress,
    'timestamp' => time()
]);

// Save to cache
file_put_contents($cacheFile, $responseData);

// Return to client
echo $responseData;
?>
