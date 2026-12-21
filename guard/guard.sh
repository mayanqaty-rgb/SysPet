#!/bin/bash
# SysPet - the Guard Dog.
# Four checks: new listening ports, failed logins, a high-CPU process, and file
# integrity. Writes state/guard.txt (CALM or SCARED) and state/guard.log.
# Run "guard.sh --baseline" once to record what normal looks like on this machine.

ROOT="$(cd "$(dirname "$(realpath "$0")")/.." && pwd)"
STATE="$ROOT/state"
mkdir -p "$STATE"
cd "$ROOT" || exit 1

PORTS="$ROOT/guard/normal.txt"
HASHES="$ROOT/guard/hashes_baseline.txt"
LOG="$STATE/guard.log"
STATUS="$STATE/guard.txt"
FOUND=0
NOW="$(date '+%Y-%m-%d %H:%M:%S')"
WATCH="web/index.html web/api.php web/mood.sh collector/senses.sh brain/brain.sh guard/guard.sh"

alert() {
    echo "$NOW|GUARD|$1" >> "$LOG"
    echo "ALERT: $1"
    FOUND=1
}

if [ "$1" = "--baseline" ]; then
    ss -tuln | awk 'NR>1 {print $1":"$5}' | sort -u > "$PORTS"
    sha256sum $WATCH > "$HASHES"
    echo "CALM" > "$STATUS"
    echo "baseline saved: $(wc -l < "$PORTS") ports and $(wc -l < "$HASHES") files"
    exit 0
fi

# 1. A port that is listening now and was not listening at the baseline.
if [ -s "$PORTS" ]; then
    ss -tuln | awk 'NR>1 {print $1":"$5}' | sort -u > "$STATE/ports.now"
    NEW=$(diff "$PORTS" "$STATE/ports.now" | grep '^>' | sed 's/^> //' | tr '\n' ' ')
    if [ -n "$NEW" ]; then alert "new listening port: $NEW"; fi
fi

# 2. Failed logins in the last ten minutes. Needs sudo for the system journal,
#    so it is skipped, not faked, when sudo is not available.
FAILS=$(sudo -n journalctl --no-pager --since "10 min ago" 2>/dev/null | grep -ciE "Failed password|authentication failure")
if [ -z "$FAILS" ]; then FAILS=0; fi
if [ "$FAILS" -ge 3 ]; then alert "$FAILS failed logins in the last 10 minutes"; fi

# 3. A process at 90% CPU or more that is not a normal system or demo tool.
SAFE="bash|ps|awk|grep|sort|head|tail|ss|diff|sha256sum|php|Xorg|VBoxClient|systemd|kworker|stress|yes|dd|sleep"
BAD=$(ps -eo pcpu,comm --sort=-pcpu --no-headers | head -8 | awk -v lim=90 -v safe="^($SAFE)$" '$1 >= lim && $2 !~ safe {print $2" "$1"%"}')
if [ -n "$BAD" ]; then alert "unknown process using high CPU: $BAD"; fi

# 4. A watched file that no longer matches its checksum.
if [ -s "$HASHES" ]; then
    CHANGED=$(sha256sum -c "$HASHES" 2>/dev/null | grep -i 'FAILED' | cut -d: -f1 | tr '\n' ' ')
    if [ -n "$CHANGED" ]; then alert "file changed: $CHANGED"; fi
fi

if [ "$FOUND" -eq 1 ]; then
    echo "SCARED" > "$STATUS"
else
    echo "CALM" > "$STATUS"
    echo "all calm"
fi
