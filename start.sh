#!/bin/bash
# SysPet - start all four parts and the web page. No Docker.
ROOT="$(cd "$(dirname "$(realpath "$0")")" && pwd)"
cd "$ROOT" || exit 1
STATE="$ROOT/state"
PORT="${PORT:-8080}"
mkdir -p "$STATE/pids" "$ROOT/collector/data"

if ! command -v php >/dev/null 2>&1; then
    echo "php is not installed. Run: sudo apt install -y php-cli"
    exit 1
fi

bash "$ROOT/stop.sh" >/dev/null 2>&1

# 1. The Senses, one reading every 5 seconds.
nohup bash "$ROOT/collector/senses.sh" 5 > "$STATE/senses.log" 2>&1 &
echo $! > "$STATE/pids/senses.pid"

# 2. The Brain, every 10 seconds.
( while true; do bash "$ROOT/brain/brain.sh" > "$STATE/brain-run.log" 2>&1; sleep 10; done ) &
echo $! > "$STATE/pids/brain.pid"

# 3. The Face's mood rule, every 5 seconds.
( while true; do bash "$ROOT/web/mood.sh" > "$STATE/mood-run.log" 2>&1; sleep 5; done ) &
echo $! > "$STATE/pids/mood.pid"

# 4. The web page and api.php.
nohup php -S "127.0.0.1:$PORT" -t "$ROOT/web" > "$STATE/php.log" 2>&1 &
echo $! > "$STATE/pids/php.pid"

# 5. The Guard Dog. The baseline is taken last, so the port this script opens
#    (the web server) counts as normal and does not raise a false alarm.
sleep 2
bash "$ROOT/guard/guard.sh" --baseline > "$STATE/guard-baseline.log" 2>&1
( while true; do bash "$ROOT/guard/guard.sh" >> "$STATE/guard-run.log" 2>&1; sleep 10; done ) &
echo $! > "$STATE/pids/guard.pid"

sleep 1
echo "SysPet is running."
echo "Open:  http://127.0.0.1:$PORT"
echo "Check: bash health.sh"
