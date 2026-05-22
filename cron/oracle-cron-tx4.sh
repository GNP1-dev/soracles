#!/bin/bash
# V86 TX4: Remove Exhausted Users - Days 1,4,7,...,28 at 6:35 UTC

export CARDANO_NODE_SOCKET_PATH=/opt/cardano/cnode/sockets/node.socket
export PATH=/usr/local/bin:/usr/bin:/bin

LOG_FILE="/home/russell/Oracle_Project_v86/logs/tx4-cron.log"
touch /tmp/v86-tx4-fired.$(date -u +%Y%m%dT%H%M%SZ)
MAX_RETRIES=3
RETRY_DELAY=30

echo "================================" >> "$LOG_FILE"
echo "V86 TX4 Started at $(date)" >> "$LOG_FILE"

for attempt in $(seq 1 $MAX_RETRIES); do
    echo "Attempt $attempt of $MAX_RETRIES..." >> "$LOG_FILE"
    result=$(curl -s -X POST http://localhost/Oracle_Project/oracle-tx4-remove-users.php 2>&1)
    echo "Response: $result" >> "$LOG_FILE"
    if echo "$result" | grep -q '"success":true'; then
        echo "✅ V86 TX4 completed successfully at $(date)" >> "$LOG_FILE"
        exit 0
    fi
    if echo "$result" | grep -q "No users eligible for removal"; then
        echo "ℹ️ V86 TX4 skipped - no users eligible for removal at $(date)" >> "$LOG_FILE"
        exit 0
    fi
    if [ $attempt -lt $MAX_RETRIES ]; then
        echo "⚠️ V86 TX4 attempt $attempt failed, retrying in ${RETRY_DELAY}s..." >> "$LOG_FILE"
        sleep $RETRY_DELAY
    else
        echo "❌ V86 TX4 failed after $MAX_RETRIES attempts at $(date)" >> "$LOG_FILE"
        exit 1
    fi
done
