<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '/tmp/oracle-query-errors.log');

putenv('CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket');

$scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';
$tmpFile = '/tmp/script-utxos-' . time() . '.json';

$cmd = "cardano-cli conway query utxo --address $scriptAddress --mainnet --out-file $tmpFile 2>&1";
exec($cmd, $output, $returnCode);

if ($returnCode !== 0 || !file_exists($tmpFile)) {
    error_log("Failed to query script UTxOs: " . implode("\n", $output));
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

echo json_encode([
    'success' => true,
    'utxos' => $utxos,
    'address' => $scriptAddress,
    'timestamp' => time()
]);
?>
