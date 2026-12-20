#!/bin/bash
HISTORY=${1:-$HOME/syspet/data/history.csv}
OUT=~/syspet/data/prediction.txt
INTERVAL=${INTERVAL:-10}
CPU_TIRED=70
STEPS=$((1800 / INTERVAL))

awk -F, -v steps="$STEPS" -v limit="$CPU_TIRED" '
NR==2 {first=$2}
NR>1  {last=$2; n++; sum+=$2}
END {
  avg = sum/n
  trend = (last-first)/(n-1)
  pred = last + trend*steps
  if (pred > 100) pred = 100
  if (pred < 0) pred = 0
  if (pred >= limit) {
    mood = "worried"
    reason = "CPU rising " trend " points per sample, predicted " pred "% in 30 min, above limit " limit "%"
  } else {
    mood = "happy"
    reason = "CPU stable, predicted " pred "% in 30 min"
  }
  print "STATUS=" mood
  print "PRED_CPU=" pred
  print "REASON=" reason
}' $HISTORY | tee $OUT
