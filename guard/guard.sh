#!/bin/bash
cd ~/syspet/guard
LOG=~/syspet/data/alerts.log
FOUND=0

# CHECK 1: new listening ports
ss -tuln | awk 'NR>1 {print $1":"$5}' | sort -u > now.txt
NEW=$(diff normal.txt now.txt | grep '^>' | sed 's/^> //')
if [ -n "$NEW" ]; then
  echo "$(date '+%Y-%m-%d %H:%M:%S')|GUARD|new listening port: $NEW" >> $LOG
  echo "ALERT: new port $NEW"
  FOUND=1
fi

# CHECK 2: failed logins in the last 10 minutes
FAILS=$(journalctl --no-pager --since "10 min ago" | grep -ciE "authentication failure|Failed password")
if [ "$FAILS" -ge 3 ]; then
  echo "$(date '+%Y-%m-%d %H:%M:%S')|GUARD|$FAILS failed logins in 10 minutes" >> $LOG
  echo "ALERT: $FAILS failed logins"
  FOUND=1
fi

# CHECK 3: unknown process using a lot of CPU
CPU_LIMIT=50
SAFE="ps|awk|grep|sort|head|Xorg|VBoxClient|wrapper-2.0|systemd|bash"
BAD=$(ps -eo pcpu,comm --sort=-pcpu --no-headers | head -5 | awk -v lim="$CPU_LIMIT" -v safe="^($SAFE)$" '$1>=lim && $2 !~ safe {print $2" "$1"%"}')
if [ -n "$BAD" ]; then
  echo "$(date '+%Y-%m-%d %H:%M:%S')|GUARD|unknown process using high CPU: $BAD" >> $LOG
  echo "ALERT: unknown process $BAD"
  FOUND=1
fi

# CHECK 4: changed files
CHANGED=$(sha256sum -c hashes_baseline.txt 2>/dev/null | grep FAILED | cut -d: -f1)
if [ -n "$CHANGED" ]; then
  echo "$(date '+%Y-%m-%d %H:%M:%S')|GUARD|file changed: $CHANGED" >> $LOG
  echo "ALERT: file changed $CHANGED"
  FOUND=1
fi
if [ "$FOUND" -eq 1 ]; then echo SCARED > ~/syspet/data/guard_status.txt
else echo CALM > ~/syspet/data/guard_status.txt
fi

if [ "$FOUND" -eq 0 ]; then  echo "all calm"
fi
