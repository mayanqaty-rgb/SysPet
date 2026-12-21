#!/bin/bash
# SysPet - stop every part started by start.sh.
ROOT="$(cd "$(dirname "$(realpath "$0")")" && pwd)"
STATE="$ROOT/state"
for name in php mood brain guard senses; do
    file="$STATE/pids/$name.pid"
    [ -f "$file" ] || continue
    pid="$(cat "$file")"
    if kill -0 "$pid" 2>/dev/null; then
        pkill -P "$pid" 2>/dev/null
        kill "$pid" 2>/dev/null
        echo "stopped $name ($pid)"
    fi
    rm -f "$file"
done
echo "SysPet stopped."
