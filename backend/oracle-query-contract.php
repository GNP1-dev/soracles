<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$contractAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';

// Query the contract UTxO
$command = "cardano-cli query utxo --address " . escapeshellarg($contractAddress) . " --mainnet --out-file /dev/stdout 2>&1";
$output = shell_exec($command);

// Try to decode as JSON
$utxoData = json_decode($output, true);

if ($utxoData === null) {
    // If JSON decode failed, return error with raw output
    echo json_encode([
        'success' => false,
        'error' => 'Failed to parse UTxO data',
        'raw_output' => $output
    ]);
    exit;
}

// Format the response
$formattedUtxos = [];
foreach ($utxoData as $utxoKey => $utxo) {
    $formattedUtxos[] = [
        'utxo_key' => $utxoKey,
        'tx_hash' => explode('#', $utxoKey)[0] ?? '',
        'index' => explode('#', $utxoKey)[1] ?? '',
        'lovelace' => $utxo['value']['lovelace'] ?? 0,
        'ada' => round(($utxo['value']['lovelace'] ?? 0) / 1000000, 6),
        'inline_datum' => $utxo['inlineDatum'] ?? null,
        'datum_hash' => $utxo['datumhash'] ?? null,
        'reference_script' => isset($utxo['referenceScript']) ? 'Yes' : 'No'
    ];
}

echo json_encode([
    'success' => true,
    'contract_address' => $contractAddress,
    'utxo_count' => count($formattedUtxos),
    'utxos' => $formattedUtxos,
    'timestamp' => time()
]);
?>
