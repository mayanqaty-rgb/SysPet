#!/bin/bash
# SysPet - health check. Shows whether each part is running and whether the
# parts are talking to each other, end to end.
ROOT="$(cd "$(dirname "$(realpath "$0")")" && pwd)"
STATE="$ROOT/state"
CSV="$ROOT/collector/data/senses.csv"
PORT="${PORT:-8080}"
FAILED=0
ok()   { echo "  [ OK ] $1"; }
bad()  { echo "  [FAIL] $1"; FAILED=1; }
alive() {
    [ -f "$STATE/pids/$1.pid" ] && kill -0 "$(cat "$STATE/pids/$1.pid")" 2>/dev/null
}

echo "SysPet health check - $(date '+%Y-%m-%d %H:%M:%S')"
echo "1. Senses (collector)"
if [ -s "$CSV" ]; then
    ROWS=$(( $(wc -l < "$CSV") - 1 ))
    LAST="$(tail -n 1 "$CSV" | cut -d, -f1)"
    AGE=$(( $(date +%s) - $(date -d "$LAST" +%s) ))
    if [ "$AGE" -le 30 ]; then
        ok "$ROWS readings, newest is ${AGE}s old, last mood: $(tail -n 1 "$CSV" | awk -F, '{print $20}')"
    else
        bad "newest reading is ${AGE}s old - the Senses are not writing"
    fi
else
    bad "collector/data/senses.csv is missing or empty"
fi
alive senses && ok "senses process is running" || bad "senses process is not running"

echo "2. Brain"
if [ -s "$STATE/brain.txt" ]; then
    ok "$(grep -m1 '^STATUS=' "$STATE/brain.txt") predicted CPU $(grep -m1 '^PRED_CPU=' "$STATE/brain.txt" | cut -d= -f2)%"
    ok "$(grep -m1 '^REASON=' "$STATE/brain.txt" | cut -d= -f2-)"
else
    bad "state/brain.txt is missing - the Brain never ran"
fi
alive brain && ok "brain process is running" || bad "brain process is not running"

echo "3. Guard Dog"
if [ -s "$STATE/guard.txt" ]; then
    ok "guard status: $(head -n 1 "$STATE/guard.txt")"
    ok "watched ports: $(wc -l < "$ROOT/guard/normal.txt") | watched files: $(wc -l < "$ROOT/guard/hashes_baseline.txt")"
else
    bad "state/guard.txt is missing - run guard/guard.sh --baseline"
fi
alive guard && ok "guard process is running" || bad "guard process is not running"

echo "4. Face (mood rule)"
if [ -s "$STATE/status.json" ]; then
    ok "current mood: $(grep -o '"current_mood":"[^"]*"' "$STATE/status.json" | cut -d'"' -f4)"
else
    bad "state/status.json is missing - web/mood.sh never ran"
fi
alive mood && ok "mood process is running" || bad "mood process is not running"

echo "5. Web page and api.php"
if alive php; then ok "php server is running on port $PORT"; else bad "php server is not running"; fi
API="$(curl -s --max-time 5 "http://127.0.0.1:$PORT/api.php")"
if printf '%s' "$API" | grep -q '"success": *true'; then
    ok "api.php answers"
    echo "     senses_mood : $(printf '%s' "$API" | grep -o '"senses_mood": *"[^"]*"' | cut -d'"' -f4)"
    echo "     brain_status: $(printf '%s' "$API" | grep -o '"brain_status": *"[^"]*"' | cut -d'"' -f4)"
    echo "     guard_status: $(printf '%s' "$API" | grep -o '"guard_status": *"[^"]*"' | cut -d'"' -f4)"
    echo "     current_mood: $(printf '%s' "$API" | grep -o '"current_mood": *"[^"]*"' | cut -d'"' -f4)"
else
    bad "api.php did not answer with success:true"
fi

echo
if [ "$FAILED" -eq 0 ]; then
    echo "RESULT: every part is up and the mood chain is working."
else
    echo "RESULT: something above is failing. Read the log in state/ for that part."
fi
