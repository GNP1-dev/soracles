<?php
// Log reading function
function getLog($tx, $lines = 30) {
    if (!in_array($tx, ['tx2', 'tx3', 'tx4'])) {
        return '';
    }
    
    $logFile = "/home/russell/Oracle_Project_v86/logs/{$tx}-cron.log";
    
    if (!file_exists($logFile)) {
        return "Log file not found";
    }
    
    $output = shell_exec("tail -n $lines " . escapeshellarg($logFile));
    return $output ?: '';
}

// Handle AJAX requests for logs
if (isset($_GET['ajax']) && $_GET['ajax'] === 'getlog') {
    header('Content-Type: application/json');
    $tx = $_GET['tx'] ?? '';
    $lines = intval($_GET['lines'] ?? 30);
    
    echo json_encode([
        'success' => true,
        'log' => getLog($tx, $lines)
    ]);
    exit;
}

// Handle AJAX requests for datum size
if (isset($_GET['ajax']) && $_GET['ajax'] === 'datumsize') {
    header('Content-Type: application/json');
    
    $scriptAddress = 'addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu';
    $socketPath = '/opt/cardano/cnode/sockets/node.socket';
    
    // Create temp file for output
    $tempFile = '/tmp/datum-query-' . uniqid() . '.json';
    
    // Query UTxO at script address with JSON output to temp file
    $command = sprintf(
        "CARDANO_NODE_SOCKET_PATH=%s cardano-cli conway query utxo --address %s --mainnet --out-file %s 2>&1",
        escapeshellarg($socketPath),
        escapeshellarg($scriptAddress),
        escapeshellarg($tempFile)
    );
    exec($command, $execOutput, $returnCode);
    
    if ($returnCode !== 0) {
        @unlink($tempFile);
        echo json_encode(['success' => false, 'error' => 'cardano-cli query failed: ' . implode(' ', $execOutput)]);
        exit;
    }
    
    if (!file_exists($tempFile)) {
        echo json_encode(['success' => false, 'error' => 'Output file not created']);
        exit;
    }
    
    // Read the JSON file
    $jsonContent = file_get_contents($tempFile);
    @unlink($tempFile);
    
    if (empty($jsonContent)) {
        echo json_encode(['success' => false, 'error' => 'Empty output from cardano-cli']);
        exit;
    }
    
    // Parse JSON output
    $utxoData = json_decode($jsonContent, true);
    
    if (!$utxoData) {
        echo json_encode(['success' => false, 'error' => 'Invalid JSON output: ' . json_last_error_msg()]);
        exit;
    }
    
    // Find the datum inline data size
    $datumSize = 0;
    $datumHash = null;
    
    foreach ($utxoData as $utxoKey => $utxo) {
        if (isset($utxo['inlineDatum'])) {
            // Calculate size of the inline datum JSON
            $datumSize = strlen(json_encode($utxo['inlineDatum']));
            $datumHash = $utxoKey;
            break;
        }
    }
    
    if ($datumSize === 0) {
        echo json_encode(['success' => false, 'error' => 'No inline datum found at script address']);
        exit;
    }
    
    echo json_encode([
        'success' => true,
        'datum_size' => $datumSize,
        'datum_hash' => $datumHash
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Soracles Admin Panel</title>
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
            padding: 20px;
        }
        
        .container {
            max-width: 1200px;
            margin: 0 auto;
        }
        
        .header {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .header h1 {
            color: #FFD700;
            margin-bottom: 10px;
        }
        
        .panel {
            background: rgba(255,255,255,0.1);
            border-radius: 15px;
            padding: 30px;
            backdrop-filter: blur(10px);
            margin-bottom: 20px;
        }
        
        .panel h2 {
            color: #FFD700;
            margin-bottom: 20px;
            border-bottom: 2px solid rgba(255,215,0,0.3);
            padding-bottom: 10px;
        }
        
        .grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 20px;
        }
        
        .stat-box {
            background: rgba(0,0,0,0.3);
            padding: 15px;
            border-radius: 10px;
            text-align: center;
        }
        
        .stat-label {
            color: rgba(255,255,255,0.7);
            font-size: 0.9em;
            margin-bottom: 5px;
        }
        
        .stat-value {
            color: #2ed573;
            font-size: 1.8em;
            font-weight: bold;
        }
        
        .predictions-list {
            background: rgba(0,0,0,0.3);
            padding: 15px;
            border-radius: 10px;
            max-height: 300px;
            overflow-y: auto;
            margin-bottom: 20px;
        }
        
        .prediction-item {
            background: rgba(255,255,255,0.1);
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 10px;
            border-left: 4px solid #17c0eb;
        }
        
        .prediction-item:last-child {
            margin-bottom: 0;
        }
        
        .prediction-header {
            display: flex;
            justify-content: space-between;
            margin-bottom: 10px;
        }
        
        .username {
            font-size: 1.2em;
            font-weight: bold;
            color: #FFD700;
        }
        
        .prediction-price {
            font-size: 1.2em;
            color: #2ed573;
        }
        
        .prediction-details {
            font-size: 0.9em;
            color: rgba(255,255,255,0.8);
        }
        
        .btn {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            padding: 15px 30px;
            border-radius: 10px;
            font-size: 1.1em;
            cursor: pointer;
            font-weight: bold;
            width: 100%;
            transition: all 0.3s;
        }
        
        .btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 5px 20px rgba(0,0,0,0.3);
        }
        
        .btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        
        .btn-success {
            background: linear-gradient(135deg, #2ed573 0%, #17c0eb 100%);
        }
        
        .btn-danger {
            background: linear-gradient(135deg, #ff4757 0%, #ff6348 100%);
        }
        
        .btn-warning {
            background: linear-gradient(135deg, #ffc312 0%, #f79f1f 100%);
        }
        
        .status-message {
            padding: 15px;
            border-radius: 10px;
            margin-top: 15px;
            display: none;
        }
        
        .status-success {
            background: rgba(46, 213, 115, 0.2);
            border: 2px solid #2ed573;
            color: #2ed573;
        }
        
        .status-error {
            background: rgba(255, 71, 87, 0.2);
            border: 2px solid #ff4757;
            color: #ff4757;
        }
        
        .spinner {
            border: 4px solid rgba(255,255,255,0.3);
            border-top: 4px solid #FFD700;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            animation: spin 1s linear infinite;
            margin: 20px auto;
            display: none;
        }
        
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        
        .button-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }
        
        /* Terminal Tabs */
        .terminal-container {
            background: rgba(0,0,0,0.5);
            border-radius: 15px;
            overflow: hidden;
        }
        
        .terminal-tabs {
            display: flex;
            background: rgba(0,0,0,0.3);
            border-bottom: 2px solid rgba(255,215,0,0.3);
        }
        
        .terminal-tab {
            flex: 1;
            padding: 15px;
            text-align: center;
            cursor: pointer;
            color: rgba(255,255,255,0.6);
            font-weight: bold;
            transition: all 0.3s;
            border-right: 1px solid rgba(255,255,255,0.1);
        }
        
        .terminal-tab:last-child {
            border-right: none;
        }
        
        .terminal-tab:hover {
            background: rgba(255,255,255,0.05);
            color: rgba(255,255,255,0.9);
        }
        
        .terminal-tab.active {
            background: rgba(255,215,0,0.2);
            color: #FFD700;
            border-bottom: 3px solid #FFD700;
        }
        
        .terminal-content {
            display: none;
            padding: 20px;
            height: 400px;
            overflow-y: auto;
            font-family: 'Courier New', monospace;
            font-size: 0.9em;
            line-height: 1.5;
            color: #0f0;
            background: #000;
        }
        
        .terminal-content.active {
            display: block;
        }
        
        .terminal-content::-webkit-scrollbar {
            width: 10px;
        }
        
        .terminal-content::-webkit-scrollbar-track {
            background: rgba(255,255,255,0.1);
            border-radius: 5px;
        }
        
        .terminal-content::-webkit-scrollbar-thumb {
            background: rgba(255,215,0,0.5);
            border-radius: 5px;
        }
        
        .log-line {
            margin-bottom: 3px;
        }
        
        .log-line.success {
            color: #2ed573;
        }
        
        .log-line.error {
            color: #ff4757;
        }
        
        .log-line.warning {
            color: #ffc312;
        }
        
        .terminal-status-badge {
            display: inline-block;
            margin-left: 10px;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 0.8em;
            background: rgba(255,255,255,0.1);
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🔮 Soracles Admin Panel</h1>
            <p>Transaction Management & Monitoring</p>
        </div>
        
        <!-- Login Section -->
        <div id="loginSection" class="panel">
            <h2>Admin Login</h2>
            <div style="max-width: 400px; margin: 0 auto;">
                <input type="password" id="adminPassword" placeholder="Enter admin password" 
                       style="width: 100%; padding: 12px; border-radius: 8px; border: none; margin-bottom: 15px; box-sizing: border-box; color: #333;">
                <button class="btn" onclick="loginAdmin()" style="width: 100%;">Login</button>
                <div id="loginStatus" style="margin-top: 15px; text-align: center;"></div>
            </div>
        </div>
        
        <!-- Admin Content (hidden until logged in) -->
        <div id="adminContent" style="display: none;">
        
       <!-- Contract Status -->
        <div class="panel">
            <h2>📊 Contract Status</h2>
            <div class="grid-2">
                <div class="stat-box">
                    <div class="stat-label">Contract Balance</div>
                    <div class="stat-value" id="contractBalance">...</div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Oracle Price (ADA/USD)</div>
                    <div class="stat-value" id="oraclePrice">...</div>
                </div>
            </div>
            <div class="grid-2" style="margin-top: 20px;">
                <div class="stat-box">
                    <div class="stat-label">Datum Size</div>
                    <div class="stat-value" id="datumSize" style="font-size: 1.5em;">-</div>
                    <div style="color: rgba(255,255,255,0.6); font-size: 0.8em; margin-top: 5px;">
                        <span id="datumPercentage">-</span>
                    </div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Last Oracle Update</div>
                    <div id="oracleTimestamp" style="color: #17c0eb; font-size: 1.1em; margin-top: 5px;">...</div>
                </div>
            </div>
            <button class="btn" onclick="refreshDatumSize()" style="margin-top: 15px; background: linear-gradient(135deg, #17c0eb 0%, #1e90ff 100%);">
                🔍 Check Datum Size
            </button>
            <div class="spinner" id="datumSpinner"></div>
            <div class="status-message" id="datumStatus"></div>
        </div>
        
        <!-- Active Predictions & Transactions -->
        <div class="grid-2">
            <div class="panel">
                <h2>⏳ Active Predictions</h2>
                <div id="predictionsDisplay" class="predictions-list">
                    <p style="text-align: center; color: rgba(255,255,255,0.5);">Loading predictions...</p>
                </div>
                <button id="awardPointsBtn" class="btn btn-success" onclick="awardPoints()">
                    ✨ Award Points (TX2)
                </button>
                <div class="spinner" id="tx2Spinner"></div>
                <div class="status-message" id="tx2Status"></div>
            </div>
            
            <div class="panel">
                <h2>🏆 Leaderboard</h2>
                <div id="leaderboardDisplay" class="predictions-list">
                    <p style="text-align: center; color: rgba(255,255,255,0.5);">Loading leaderboard...</p>
                </div>
                <div class="button-grid">
                    <button id="processPayoutsBtn" class="btn btn-danger" onclick="processPayouts()">
                        💰 Payouts (TX3)
                    </button>
                    <button id="removeUsersBtn" class="btn btn-warning" onclick="removeExhaustedUsers()">
                        🗑️ Remove (TX4)
                    </button>
                </div>
                <div class="spinner" id="tx3Spinner"></div>
                <div class="status-message" id="tx3Status"></div>
                <div class="spinner" id="tx4Spinner"></div>
                <div class="status-message" id="tx4Status"></div>
            </div>
        </div>
        
        <!-- Admin Wallet Management -->
        <div class="panel">
            <h2>💰 Admin Wallet Management</h2>
            <div class="grid-2" style="margin-bottom: 15px;">
                <div class="stat-box">
                    <div class="stat-label">UTxO Count</div>
                    <div class="stat-value" id="adminUtxoCount">-</div>
                </div>
                <div class="stat-box">
                    <div class="stat-label">Total Balance</div>
                    <div class="stat-value" id="adminTotalBalance">-</div>
                </div>
            </div>
            <div id="adminUtxosContent" style="background: rgba(0,0,0,0.3); padding: 15px; border-radius: 10px; margin-bottom: 15px; max-height: 150px; overflow-y: auto;">
                <p style="text-align: center; color: rgba(255,255,255,0.5);">Loading...</p>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr 1fr; gap: 10px;">
                <button class="btn" onclick="refreshAdminUtxos()">🔄 Refresh</button>
                <button class="btn btn-warning" onclick="consolidateUtxos()">⚡ Consolidate</button>
                <button class="btn" style="background: linear-gradient(135deg, #ff6b6b 0%, #c92a2a 100%);" onclick="cleanupSmallUtxos()">🧹 Cleanup</button>
                <button class="btn" style="background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);" onclick="manualCleanup()">🧹 Force</button>
            </div>
            <div class="spinner" id="consolidateSpinner"></div>
            <div class="status-message" id="consolidateStatus"></div>
            <div class="spinner" id="cleanupSpinner"></div>
            <div class="status-message" id="cleanupStatus"></div>
            <div class="spinner" id="manualCleanupSpinner"></div>
            <div class="status-message" id="manualCleanupStatus"></div>
        </div>
        
        <!-- Terminal Logs with Tabs -->
        <div class="panel">
            <h2>📜 Transaction Logs</h2>
            <div class="terminal-container">
                <div class="terminal-tabs">
                    <div class="terminal-tab active" onclick="switchTab('tx2')">
                        TX2: Award Points
                        <span class="terminal-status-badge" id="tx2LogStatus">Idle</span>
                    </div>
                    <div class="terminal-tab" onclick="switchTab('tx3')">
                        TX3: Payouts
                        <span class="terminal-status-badge" id="tx3LogStatus">Idle</span>
                    </div>
                    <div class="terminal-tab" onclick="switchTab('tx4')">
                        TX4: Remove Users
                        <span class="terminal-status-badge" id="tx4LogStatus">Idle</span>
                    </div>
                </div>
                <div class="terminal-content active" id="tx2LogContent">
                    <div class="log-line">Waiting for log updates...</div>
                </div>
                <div class="terminal-content" id="tx3LogContent">
                    <div class="log-line">Waiting for log updates...</div>
                </div>
                <div class="terminal-content" id="tx4LogContent">
                    <div class="log-line">Waiting for log updates...</div>
                </div>
            </div>
        </div>
        
        </div> <!-- Close adminContent -->
    </div>
    
    <script>
        let logMonitoringActive = false;
        let currentTab = 'tx2';
        
        // Tab Switching
        function switchTab(tabName) {
            // Remove active class from all tabs and contents
            document.querySelectorAll('.terminal-tab').forEach(tab => tab.classList.remove('active'));
            document.querySelectorAll('.terminal-content').forEach(content => content.classList.remove('active'));
            
            // Add active class to clicked tab and corresponding content
            event.target.closest('.terminal-tab').classList.add('active');
            document.getElementById(tabName + 'LogContent').classList.add('active');
            
            currentTab = tabName;
        }
        
        // AUTH
        async function checkAuth() {
            try {
                const response = await fetch('oracle-admin-auth.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'check' })
                });
                const data = await response.json();
                
                if (data.success && data.loggedIn) {
                    document.getElementById('loginSection').style.display = 'none';
                    document.getElementById('adminContent').style.display = 'block';
                    return true;
                }
                return false;
            } catch (error) {
                console.error('Auth check failed:', error);
                return false;
            }
        }
        
        async function loginAdmin() {
            const password = document.getElementById('adminPassword').value;
            const statusDiv = document.getElementById('loginStatus');
            
            if (!password) {
                statusDiv.innerHTML = '<span style="color: #ff4757;">Please enter password</span>';
                return;
            }
            
            try {
                const response = await fetch('oracle-admin-auth.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'login', password: password })
                });
                const data = await response.json();
                
                if (data.success) {
                    document.getElementById('loginSection').style.display = 'none';
                    document.getElementById('adminContent').style.display = 'block';
                    loadPredictions();
                    loadLeaderboard();
                    loadContractBalance();
                    refreshAdminUtxos();
                    startLogMonitoring();
                } else {
                    statusDiv.innerHTML = '<span style="color: #ff4757;">Invalid password</span>';
                    document.getElementById('adminPassword').value = '';
                }
            } catch (error) {
                statusDiv.innerHTML = '<span style="color: #ff4757;">Login failed: ' + error.message + '</span>';
            }
        }
        
        // Enter key support
        setTimeout(() => {
            const passwordField = document.getElementById('adminPassword');
            if (passwordField) {
                passwordField.addEventListener('keypress', (e) => {
                    if (e.key === 'Enter') loginAdmin();
                });
            }
        }, 100);
        
        // LOG MONITORING
        function startLogMonitoring() {
            if (logMonitoringActive) return;
            logMonitoringActive = true;
            
            setInterval(() => {
                updateLogMonitor('tx2');
                updateLogMonitor('tx3');
                updateLogMonitor('tx4');
            }, 3000);
            
            updateLogMonitor('tx2');
            updateLogMonitor('tx3');
            updateLogMonitor('tx4');
        }
        
        async function updateLogMonitor(txType) {
            try {
                const response = await fetch(`oracle-admin.php?ajax=getlog&tx=${txType}&lines=30`);
                const data = await response.json();
                
                if (data.success && data.log) {
                    const contentDiv = document.getElementById(`${txType}LogContent`);
                    const statusSpan = document.getElementById(`${txType}LogStatus`);
                    
                    const lines = data.log.split('\n').filter(line => line.trim());
                    let html = '';
                    
                    lines.forEach(line => {
                        let className = '';
                        if (line.includes('✅') || line.includes('Success')) {
                            className = 'success';
                        } else if (line.includes('❌') || line.includes('Error') || line.includes('failed')) {
                            className = 'error';
                        } else if (line.includes('⚠️') || line.includes('Warning')) {
                            className = 'warning';
                        }
                        
                        const div = document.createElement('div');
                        div.textContent = line;
                        html += `<div class="log-line ${className}">${div.innerHTML}</div>`;
                    });
                    
                    contentDiv.innerHTML = html;
                    contentDiv.scrollTop = contentDiv.scrollHeight;
                    
                    // Update status badge
                    if (data.log.includes('✅')) {
                        statusSpan.textContent = 'Success';
                        statusSpan.style.background = 'rgba(46, 213, 115, 0.3)';
                    } else if (data.log.includes('❌')) {
                        statusSpan.textContent = 'Failed';
                        statusSpan.style.background = 'rgba(255, 71, 87, 0.3)';
                    } else if (data.log.includes('Started')) {
                        statusSpan.textContent = 'Running';
                        statusSpan.style.background = 'rgba(255, 195, 18, 0.3)';
                    } else {
                        statusSpan.textContent = 'Idle';
                        statusSpan.style.background = 'rgba(255, 255, 255, 0.1)';
                    }
                }
            } catch (error) {
                console.error(`Error updating ${txType} log:`, error);
            }
        }
        
        // INIT
        window.addEventListener('DOMContentLoaded', async () => {
            const isLoggedIn = await checkAuth();
            if (isLoggedIn) {
                loadPredictions();
                loadLeaderboard();
                loadContractBalance();
                refreshAdminUtxos();
                startLogMonitoring();
            }
        });
        
        // DATA LOADING
        async function loadPredictions() {
            try {
                const response = await fetch('oracle-get-state.php');
                const data = await response.json();
                
                if (data.success) {
                    const display = document.getElementById('predictionsDisplay');
                    
                    document.getElementById('oraclePrice').textContent = '$' + data.oracle_price;
                    if (data.oracle_timestamp) {
                        const oracleDate = new Date(data.oracle_timestamp * 1000);
                        document.getElementById('oracleTimestamp').textContent = 
                            'Oracle updated: ' + oracleDate.toLocaleString();
                    }
                    
                    const activePredictions = data.predictions?.filter(p => p.status === 'active') || [];
                    
                    if (activePredictions.length === 0) {
                        display.innerHTML = '<p style="text-align: center; color: rgba(255,255,255,0.5);">No active predictions</p>';
                        document.getElementById('awardPointsBtn').disabled = true;
                        return;
                    }
                    
                    const now = Date.now();
                    const readyPredictions = activePredictions.filter(p => {
                        const predTime = new Date(p.timestamp).getTime();
                        return (now - predTime) >= (24 * 60 * 60 * 1000);
                    });
                    
                    let html = '';
                    activePredictions.forEach(pred => {
                        const predTime = new Date(pred.timestamp).getTime();
                        const timeSince = Math.floor((now - predTime) / 60000);
                        const isReady = timeSince >= 1440;
                        const statusColor = isReady ? '#2ed573' : '#ffc312';
                        const statusText = isReady ? '✓ Ready' : `⏱ ${1440 - timeSince}m left`;
                        
                        html += `
                            <div class="prediction-item">
                                <div class="prediction-header">
                                    <span class="username">${pred.username}</span>
                                    <span class="prediction-price">$${(pred.price / 1000000).toFixed(6)}</span>
                                </div>
                                <div class="prediction-details">
                                    Submitted: ${new Date(predTime).toLocaleString()}<br>
                                    <span style="color: ${statusColor}; font-weight: bold;">${statusText}</span>
                                </div>
                            </div>
                        `;
                    });
                    
                    display.innerHTML = html;
                    document.getElementById('awardPointsBtn').disabled = readyPredictions.length === 0;
                }
            } catch (error) {
                console.error('Error loading predictions:', error);
            }
        }
        
        async function loadLeaderboard() {
            try {
                const response = await fetch('oracle-get-state.php');
                const data = await response.json();
                
                if (data.success) {
                    const display = document.getElementById('leaderboardDisplay');
                    
                    if (!data.leaderboard || data.leaderboard.length === 0) {
                        display.innerHTML = '<p style="text-align: center; color: rgba(255,255,255,0.5);">No users yet</p>';
                        document.getElementById('processPayoutsBtn').disabled = true;
                        return;
                    }
                    
                   function getPayoutTier(points) {
			    if (points >= 50000) return { ada: 100, tier: 'Tier 1' };
			    if (points >= 10000) return { ada: 20,  tier: 'Tier 2' };
			    if (points >= 1000)  return { ada: 10,  tier: 'Tier 3' };
			    if (points >= 200)   return { ada: 5,   tier: 'Tier 4' };
			    return { ada: 0, tier: null };
			}
                    
                    const usersWithPayouts = data.leaderboard.filter(u => u.points >= 200);
                    
                    let html = '';
                    data.leaderboard
                        .sort((a, b) => b.points - a.points)
                        .forEach((user, index) => {
                            const payout = getPayoutTier(user.points);
                            const canPayout = payout.ada > 0;
                            const borderColor = canPayout ? '#2ed573' : '#17c0eb';
                            const badge = index < 3 ? ['🥇', '🥈', '🥉'][index] : '';
                            
                            html += `
                                <div class="prediction-item" style="border-left-color: ${borderColor};">
                                    <div class="prediction-header">
                                        <span class="username">${badge} ${user.username}</span>
                                        <span class="prediction-price">${user.points} pts</span>
                                    </div>
                                    <div class="prediction-details">
                                        ${canPayout ? `<strong style="color: #2ed573;">✓ Eligible for ${payout.ada} ADA (${payout.tier})</strong>` : ''}
                                        ${user.ada_earned ? `<br>Total earned: ${user.ada_earned} ADA` : ''}
                                    </div>
                                </div>
                            `;
                        });
                    
                    display.innerHTML = html;
                    document.getElementById('processPayoutsBtn').disabled = usersWithPayouts.length === 0;
                }
            } catch (error) {
                console.error('Error loading leaderboard:', error);
            }
        }
        
        async function loadContractBalance() {
            try {
                const response = await fetch('oracle-get-state.php');
                const data = await response.json();
                
                if (data.success && data.script_balance !== undefined) {
                    document.getElementById('contractBalance').textContent = 
                        data.script_balance + ' ADA';
                }
            } catch (error) {
                console.error('Error loading contract balance:', error);
            }
        }
        
        // TRANSACTIONS (abbreviated - same as before)
        async function awardPoints() {
            const btn = document.getElementById('awardPointsBtn');
            const spinner = document.getElementById('tx2Spinner');
            const status = document.getElementById('tx2Status');
            
            btn.disabled = true;
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-tx2-award.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({})
                });
                
                const result = await response.json();
                
                spinner.style.display = 'none';
                status.style.display = 'block';
                
                if (result.success) {
                    status.className = 'status-message status-success';
                    status.innerHTML = `<strong>✅ TX2 Success!</strong><br>Points awarded`;
                    setTimeout(() => {
                        loadPredictions();
                        loadLeaderboard();
                        status.style.display = 'none';
                    }, 3000);
                } else {
                    status.className = 'status-message status-error';
                    status.innerHTML = `<strong>❌ Error:</strong> ${result.error}`;
                    btn.disabled = false;
                }
            } catch (error) {
                spinner.style.display = 'none';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `<strong>❌ Error:</strong> ${error.message}`;
                btn.disabled = false;
            }
        }
        
        async function processPayouts() {
            const btn = document.getElementById('processPayoutsBtn');
            const spinner = document.getElementById('tx3Spinner');
            const status = document.getElementById('tx3Status');
            
            btn.disabled = true;
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-tx3-payout.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({})
                });
                
                const result = await response.json();
                
                spinner.style.display = 'none';
                status.style.display = 'block';
                
                if (result.success) {
                    status.className = 'status-message status-success';
                    status.innerHTML = `<strong>✅ TX3 Success!</strong>`;
                    setTimeout(() => {
                        loadLeaderboard();
                        status.style.display = 'none';
                    }, 3000);
                } else {
                    status.className = 'status-message status-error';
                    status.innerHTML = `<strong>❌ Error:</strong> ${result.error}`;
                    btn.disabled = false;
                }
            } catch (error) {
                spinner.style.display = 'none';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `<strong>❌ Error:</strong> ${error.message}`;
                btn.disabled = false;
            }
        }
        
        async function removeExhaustedUsers() {
            const btn = document.getElementById('removeUsersBtn');
            const spinner = document.getElementById('tx4Spinner');
            const status = document.getElementById('tx4Status');
            
            btn.disabled = true;
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-tx4-remove-users.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({})
                });
                
                const result = await response.json();
                
                spinner.style.display = 'none';
                status.style.display = 'block';
                
                if (result.success) {
                    status.className = 'status-message status-success';
                    status.innerHTML = `<strong>✅ TX4 Success!</strong>`;
                    setTimeout(() => {
                        loadLeaderboard();
                        btn.disabled = false;
                        status.style.display = 'none';
                    }, 3000);
                } else {
                    status.className = 'status-message status-error';
                    status.innerHTML = `<strong>❌ Error:</strong> ${result.error}`;
                    btn.disabled = false;
                }
            } catch (error) {
                spinner.style.display = 'none';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `<strong>❌ Error:</strong> ${error.message}`;
                btn.disabled = false;
            }
        }
        
        // UTXO MANAGEMENT (abbreviated - same as before)
        async function refreshAdminUtxos() {
            const content = document.getElementById('adminUtxosContent');
            const countSpan = document.getElementById('adminUtxoCount');
            const balanceSpan = document.getElementById('adminTotalBalance');
            
            try {
                const response = await fetch('oracle-query-admin-utxos.php');
                const data = await response.json();
                
                if (data.success && data.utxos) {
                    const utxos = Object.entries(data.utxos);
                    let totalBalance = 0;
                    
                    if (utxos.length === 0) {
                        content.innerHTML = '<p style="text-align: center; color: #ff4757;">No UTxOs found!</p>';
                        countSpan.textContent = '0';
                        balanceSpan.textContent = '0 ADA';
                        return;
                    }
                    
                    let html = '<div style="display: grid; grid-template-columns: auto 1fr; gap: 8px; align-items: center;">';
                    utxos.forEach(([utxoKey, utxo], index) => {
                        const lovelace = utxo.value.lovelace;
                        const ada = (lovelace / 1000000).toFixed(2);
                        totalBalance += lovelace;
                        
                        const color = lovelace >= 5000000 ? '#2ed573' : 'rgba(255,255,255,0.5)';
                        const badge = lovelace >= 5000000 ? '✓' : '';
                        
                        html += `
                            <div style="color: rgba(255,255,255,0.7);">UTxO ${index + 1}:</div>
                            <div style="color: ${color}; font-weight: bold;">${badge} ${ada} ADA</div>
                        `;
                    });
                    html += '</div>';
                    
                    content.innerHTML = html;
                    countSpan.textContent = utxos.length;
                    balanceSpan.textContent = (totalBalance / 1000000).toFixed(2) + ' ADA';
                }
            } catch (error) {
                content.innerHTML = `<p style="text-align: center; color: #ff4757;">Error</p>`;
            }
        }
        
        async function consolidateUtxos() {
            if (!confirm('Consolidate all UTxOs into 2 equal-value UTxOs?')) return;
            
            const spinner = document.getElementById('consolidateSpinner');
            const status = document.getElementById('consolidateStatus');
            
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-consolidate-utxos.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({})
                });
                
                const result = await response.json();
                
                spinner.style.display = 'none';
                status.style.display = 'block';
                
                if (result.success) {
                    status.className = 'status-message status-success';
                    status.innerHTML = `<strong>✅ Success!</strong>`;
                    setTimeout(() => {
                        refreshAdminUtxos();
                        status.style.display = 'none';
                    }, 3000);
                } else {
                    status.className = 'status-message status-error';
                    status.innerHTML = `<strong>ℹ️ ${result.error}</strong>`;
                }
            } catch (error) {
                spinner.style.display = 'none';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `<strong>❌ Error:</strong> ${error.message}`;
            }
        }
        
        async function cleanupSmallUtxos() {
            if (!confirm('Absorb all small UTxOs (< 5 ADA)?')) return;
            
            const spinner = document.getElementById('cleanupSpinner');
            const status = document.getElementById('cleanupStatus');
            
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-cleanup-small-utxos.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({})
                });
                
                const result = await response.json();
                
                spinner.style.display = 'none';
                status.style.display = 'block';
                
                if (result.success) {
                    status.className = 'status-message status-success';
                    status.innerHTML = `<strong>✅ Cleaned up!</strong>`;
                    setTimeout(() => {
                        refreshAdminUtxos();
                        status.style.display = 'none';
                    }, 3000);
                } else {
                    status.className = 'status-message status-error';
                    status.innerHTML = `<strong>ℹ️ ${result.error}</strong>`;
                }
            } catch (error) {
                spinner.style.display = 'none';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `<strong>❌ Error:</strong> ${error.message}`;
            }
        }
        
        async function manualCleanup() {
            if (!confirm('Remove users marked for removal (>5 min ago)?')) return;
            
            const spinner = document.getElementById('manualCleanupSpinner');
            const status = document.getElementById('manualCleanupStatus');
            
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-manual-cleanup.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({})
                });
                
                const result = await response.json();
                
                spinner.style.display = 'none';
                status.style.display = 'block';
                
                if (result.success) {
                    status.className = 'status-message status-success';
                    status.innerHTML = `<strong>✅ Removed ${result.removed_count} user(s)</strong>`;
                    setTimeout(() => {
                        loadLeaderboard();
                        status.style.display = 'none';
                    }, 3000);
                } else {
                    status.className = 'status-message status-error';
                    status.innerHTML = `<strong>ℹ️ ${result.error}</strong>`;
                }
            } catch (error) {
                spinner.style.display = 'none';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `<strong>❌ Error:</strong> ${error.message}`;
            }
        }
        async function refreshDatumSize() {
            const sizeSpan = document.getElementById('datumSize');
            const percentSpan = document.getElementById('datumPercentage');
            const spinner = document.getElementById('datumSpinner');
            const status = document.getElementById('datumStatus');
            
            sizeSpan.textContent = '...';
            percentSpan.textContent = 'Checking...';
            spinner.style.display = 'block';
            status.style.display = 'none';
            
            try {
                const response = await fetch('oracle-admin.php?ajax=datumsize');
                const data = await response.json();
                
                spinner.style.display = 'none';
                
                if (data.success) {
                    const sizeBytes = data.datum_size;
                    const maxSize = 16384; // 16KB limit
                    const percentage = ((sizeBytes / maxSize) * 100).toFixed(1);
                    
                    sizeSpan.textContent = `${sizeBytes.toLocaleString()} bytes`;
                    
                    // Color code the percentage
                    let color = '#2ed573'; // Green
                    if (percentage > 80) color = '#ff4757'; // Red
                    else if (percentage > 60) color = '#ffc312'; // Yellow
                    
                    percentSpan.innerHTML = `<span style="color: ${color};">${percentage}% of 16KB limit</span>`;
                    
                    status.style.display = 'block';
                    status.className = 'status-message status-success';
                    status.innerHTML = `✅ Datum size checked successfully`;
                    setTimeout(() => status.style.display = 'none', 3000);
                } else {
                    sizeSpan.textContent = 'Error';
                    percentSpan.textContent = '';
                    status.style.display = 'block';
                    status.className = 'status-message status-error';
                    status.innerHTML = `❌ ${data.error}`;
                }
            } catch (error) {
                spinner.style.display = 'none';
                sizeSpan.textContent = 'Error';
                percentSpan.textContent = '';
                status.style.display = 'block';
                status.className = 'status-message status-error';
                status.innerHTML = `❌ Error: ${error.message}`;
            }
        }
        // Auto-refresh every 30 seconds
        setInterval(() => {
            loadPredictions();
            loadLeaderboard();
            loadContractBalance();
        }, 30000);
    </script>
</body>
</html>
