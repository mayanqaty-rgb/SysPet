#!/bin/bash
# SysPet - the Face's mood rule.
# Reads the newest Senses reading, the Brain's prediction and the Guard Dog's
# verdict, and picks one of the seven moods. Writes state/status.json for the
# web page and records every change in state/mood-history.csv.

ROOT="$(cd "$(dirname "$(realpath "$0")")/.." && pwd)"
CSV="$ROOT/collector/data/senses.csv"
STATE="$ROOT/state"
OUT="$STATE/status.json"
HIST="$STATE/mood-history.csv"
mkdir -p "$STATE"
NOW="$(date '+%Y-%m-%d %H:%M:%S')"

CPU_LIMIT=50
DISK_LIMIT=85
LOAD_LIMIT=1.5
TEMP_LIMIT=80
ZOMBIE_LIMIT=3
if [ -f "$ROOT/collector/data/thresholds.env" ]; then
    . "$ROOT/collector/data/thresholds.env"
    CPU_LIMIT="${CPU_THRESHOLD:-50}"
    DISK_LIMIT="${DISK_THRESHOLD:-85}"
    LOAD_LIMIT="${LOAD_THRESHOLD:-1.5}"
    TEMP_LIMIT="${TEMPERATURE_THRESHOLD:-80}"
    ZOMBIE_LIMIT="${ZOMBIE_THRESHOLD:-3}"
fi

# The newest reading: timestamp, CPU, disk %, load, high-CPU processes, zombies, temperature.
STAMP="$NOW"
CPU=0; DISK=0; LOAD=0; HIGHCPU=0; ZOMBIES=0; TEMP="N/A"; SENSES_MOOD="Normal"
if [ -s "$CSV" ]; then
    FIELDS="$(tail -n 1 "$CSV" | awk -F, 'NF >= 20 {print $1"|"$4"|"$11"|"$14"|"$18"|"$24"|"$25"|"$20}')"
    if [ -n "$FIELDS" ]; then
        IFS="|" read -r STAMP CPU DISK LOAD HIGHCPU ZOMBIES TEMP SENSES_MOOD <<< "$FIELDS"
    fi
fi

GUARD="$(head -n 1 "$STATE/guard.txt" 2>/dev/null)"
BRAIN_STATUS="$(grep -m1 '^STATUS=' "$STATE/brain.txt" 2>/dev/null | cut -d= -f2)"
BRAIN_PRED="$(grep -m1 '^PRED_CPU=' "$STATE/brain.txt" 2>/dev/null | cut -d= -f2)"
BRAIN_REASON="$(grep -m1 '^REASON=' "$STATE/brain.txt" 2>/dev/null | cut -d= -f2-)"

# Sleeping: the last 40 readings all under 15% CPU and spanning at least 3 minutes.
SLEEPING=no
if [ -s "$CSV" ]; then
    LAST18="$(tail -n 40 "$CSV")"
    ROWS="$(printf '%s\n' "$LAST18" | awk -F, 'NF>=20' | wc -l)"
    MAXCPU="$(printf '%s\n' "$LAST18" | awk -F, 'NF>=20 && $4+0>m {m=$4+0} END {printf "%.2f", m+0}')"
    T1="$(printf '%s\n' "$LAST18" | awk -F, 'NF>=20 {print $1; exit}')"
    T2="$(printf '%s\n' "$LAST18" | tail -n 1 | awk -F, '{print $1}')"
    S1="$(date -d "$T1" +%s 2>/dev/null)"
    S2="$(date -d "$T2" +%s 2>/dev/null)"
    if [ "$ROWS" -ge 40 ] && [ -n "$S1" ] && [ -n "$S2" ] && [ $((S2 - S1)) -ge 180 ] && [ $((S2 - S1)) -le 300 ] && [ $(( $(date +%s) - S2 )) -le 30 ] \
        && awk -v m="$MAXCPU" 'BEGIN {exit !(m < 15)}'; then
        SLEEPING=yes
    fi
fi

# One mood wins, in this order: a security event, the prediction, sleep, then the
# live numbers. Feverish comes before Hungry and Tired because a hot or zombie
# process is the more serious signal, and a busy CPU would otherwise hide it.
MOOD="Happy"
REASON="Every metric is below its warning level."

if [ "$GUARD" = "SCARED" ]; then
    MOOD="Scared"
    REASON="The Guard Dog saw a security event."
elif [ "$BRAIN_STATUS" = "worried" ]; then
    MOOD="Worried"
    REASON="$BRAIN_REASON"
elif [ "$SLEEPING" = "yes" ]; then
    MOOD="Sleeping"
    REASON="CPU stayed under 15% for the last three minutes."
elif awk -v t="$TEMP" -v l="$TEMP_LIMIT" 'BEGIN {exit !(t != "N/A" && t+0 >= l)}'; then
    MOOD="Feverish"
    REASON="CPU temperature is ${TEMP} C, over ${TEMP_LIMIT} C."
elif awk -v z="$ZOMBIES" -v l="$ZOMBIE_LIMIT" 'BEGIN {exit !(z+0 >= l)}'; then
    MOOD="Feverish"
    REASON="There are ${ZOMBIES} zombie processes, over ${ZOMBIE_LIMIT}."
elif awk -v h="$HIGHCPU" 'BEGIN {exit !(h+0 >= 3)}'; then
    MOOD="Feverish"
    REASON="No temperature sensor on this VM, and ${HIGHCPU} processes are each using 50% CPU or more."
elif awk -v d="$DISK" -v l="$DISK_LIMIT" 'BEGIN {exit !(d+0 >= l)}'; then
    MOOD="Hungry"
    REASON="Disk is ${DISK}% full, over the ${DISK_LIMIT}% limit."
elif awk -v c="$CPU" -v l="$CPU_LIMIT" 'BEGIN {exit !(c+0 >= l)}'; then
    MOOD="Tired"
    REASON="CPU is ${CPU}%, over the ${CPU_LIMIT}% limit."
elif awk -v v="$LOAD" -v l="$LOAD_LIMIT" 'BEGIN {exit !(v+0 >= l)}'; then
    MOOD="Tired"
    REASON="Load average is ${LOAD}, over the ${LOAD_LIMIT} limit."
fi

# Keep a history, one line per change.
LASTMOOD="$(tail -n 1 "$HIST" 2>/dev/null | cut -d, -f2)"
if [ "$MOOD" != "$LASTMOOD" ]; then
    echo "$NOW,$MOOD" >> "$HIST"
fi

REASON="$(printf '%s' "$REASON" | tr -d '\042\134' | tr '\n' ' ')"
printf '{"current_mood":"%s","mood_reason":"%s","senses_mood":"%s","senses_cpu":"%s","senses_disk":"%s","senses_time":"%s","brain_status":"%s","brain_pred_cpu":"%s","brain_reason":"%s","guard_status":"%s","updated":"%s"}\n' \
    "$MOOD" "$REASON" "$SENSES_MOOD" "$CPU" "$DISK" "$STAMP" "$BRAIN_STATUS" "$BRAIN_PRED" "$BRAIN_REASON" "$GUARD" "$NOW" > "$OUT"
# demo
# demo
