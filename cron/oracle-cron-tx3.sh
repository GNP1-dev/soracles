#!/bin/bash
# V86 TX3: Process Payouts - Days 1,4,7,...,28 at 6:25 UTC

export CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket
export PATH=/usr/local/bin:/usr/bin:/bin

LOG_FILE="/home/russell/Oracle_Project_v86/logs/tx3-cron.log"
touch /tmp/v86-tx3-fired.$(date -u +%Y%m%dT%H%M%SZ)
MAX_RETRIES=3
RETRY_DELAY=30

echo "================================" >> "$LOG_FILE"
echo "V86 TX3 Started at $(date)" >> "$LOG_FILE"

for attempt in $(seq 1 $MAX_RETRIES); do
    echo "Attempt $attempt of $MAX_RETRIES..." >> "$LOG_FILE"
    result=$(curl -s -X POST http://localhost/Oracle_Project/oracle-tx3-payout.php 2>&1)
    echo "Response: $result" >> "$LOG_FILE"
    if echo "$result" | grep -q '"success":true'; then
        echo "✅ V86 TX3 completed successfully at $(date)" >> "$LOG_FILE"
        exit 0
    fi
    if echo "$result" | grep -q "No users have.*points for payout\|No users eligible for payout\|No users in points ledger"; then
        echo "ℹ️ V86 TX3 skipped - no users eligible for payout at $(date)" >> "$LOG_FILE"
        exit 0
    fi
    if [ $attempt -lt $MAX_RETRIES ]; then
        echo "⚠️ V86 TX3 attempt $attempt failed, retrying in ${RETRY_DELAY}s..." >> "$LOG_FILE"
        sleep $RETRY_DELAY
    else
        echo "❌ V86 TX3 failed after $MAX_RETRIES attempts at $(date)" >> "$LOG_FILE"
        exit 1
    fi
done
