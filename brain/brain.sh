#!/bin/bash
# SysPet - the Brain.
# Reads the last 30 minutes of Senses readings, works out the CPU trend over the
# last 5 minutes, and predicts the CPU load 30 minutes from now.
# Writes state/brain.txt, which the Face reads to decide Worried.

ROOT="$(cd "$(dirname "$(realpath "$0")")/.." && pwd)"
CSV="$ROOT/collector/data/senses.csv"
STATE="$ROOT/state"
OUT="$STATE/brain.txt"
INTERVAL="${INTERVAL:-5}"
LIMIT=50

if [ -f "$ROOT/collector/data/thresholds.env" ]; then
    . "$ROOT/collector/data/thresholds.env"
fi
if [ -n "$CPU_THRESHOLD" ]; then
    LIMIT="$CPU_THRESHOLD"
fi

mkdir -p "$STATE"
NOW="$(date '+%Y-%m-%d %H:%M:%S')"

if [ ! -s "$CSV" ]; then
    printf 'STATUS=happy\nPRED_CPU=0\nREASON=No Senses readings yet.\nUPDATED=%s\n' "$NOW" > "$OUT"
    exit 0
fi

# How many readings fit in 30 minutes, and how many to use for the trend.
STEPS=$(( 1800 / INTERVAL ))
TREND=60
if [ "$TREND" -gt "$STEPS" ]; then TREND="$STEPS"; fi
if [ "$TREND" -lt 4 ]; then TREND=4; fi

awk -F, -v trend="$TREND" -v steps="$STEPS" -v limit="$LIMIT" -v now="$NOW" '
NR == 1 { n = 0 }
NR > 1 && NF >= 20 && $4 ~ /^[0-9.]+$/ { n++; cpu[n] = $4 + 0 }
END {
    if (n < 3) {
        print "STATUS=happy"
        print "PRED_CPU=0"
        print "REASON=Only " n + 0 " readings so far, need 3 to predict."
        print "UPDATED=" now
        exit
    }
    first = n - trend + 1
    if (first < 1) first = 1
    count = n - first + 1
    half = int(count / 2)
    if (half < 1) half = 1
    for (i = first; i < first + half; i++) { a1 += cpu[i]; c1++ }
    for (i = n - half + 1; i <= n; i++) { a2 += cpu[i]; c2++ }
    rise = a2 / c2 - a1 / c1
    if (rise < 10) rise = 0          # smaller than that is noise, not a trend
    slope = rise / half
    pred = cpu[n] + slope * steps
    if (pred < 0) pred = 0
    if (pred > 100) pred = 100
    if (pred >= limit && slope > 0) {
        print "STATUS=worried"
        printf "PRED_CPU=%.1f\n", pred
        printf "REASON=CPU is %s%% now and rising; on the trend of the last %d readings it passes the %s%% limit within 30 minutes.\n", cpu[n], count, limit
    } else {
        print "STATUS=happy"
        printf "PRED_CPU=%.1f\n", pred
        printf "REASON=CPU is %s%% now; on the trend of the last %d readings it stays at %.0f%% in 30 minutes, under the %s%% limit.\n", cpu[n], count, pred, limit
    }
    print "UPDATED=" now
}' "$CSV" > "$OUT"
