#!/bin/bash
cd ~/syspet/guard
ss -tuln | awk 'NR>1 {print $1":"$5}' | sort -u > now.txt
NEW=$(diff normal.txt now.txt | grep '^>' | sed 's/^> //')
if [ -n "$NEW" ]; then
  echo "$(date '+%Y-%m-%d %H:%M:%S')|GUARD|new listening port: $NEW" >> ~/syspet/data/alerts.log
  echo "ALERT: new port $NEW"
else
  echo "all calm"
fi

