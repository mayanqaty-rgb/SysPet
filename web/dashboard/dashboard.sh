#!/bin/bash

# ==========================================
# SysPet - Dashboard
# Mood Display and Component Integration
# ==========================================

SCRIPT_DIR="$(dirname "$(realpath "$0")")"
CSV_FILE="$SCRIPT_DIR/../../collector/data/senses.csv"

source "$SCRIPT_DIR/moods.sh"

echo "======================================"
echo "          SysPet Dashboard"
echo "======================================"

if [ ! -f "$CSV_FILE" ]; then
    echo "Error: Senses data file not found."
    exit 1
fi

# Read the latest Senses mood
SENSES_MOOD=$(tail -n 1 "$CSV_FILE" | awk -F',' '{print $20}')

# Default component inputs
GUARD_DOG_ALERT="false"
BRAIN_WARNING="false"
LOW_ACTIVITY="false"

# Sleeping detection

# Sleeping detection - 3 minutes of continuous low activity

LOW_ACTIVITY="false"

tail -n 37 "$CSV_FILE" | awk -F',' '
BEGIN {
    low = 1
    count = 0
}

NF == 20 && $1 ~ /^[0-9]{4}-/ {
    current = mktime(gensub(/-/, " ", "g", $1) " " gensub(/:/, " ", "g", $2))

    cpu = $4
    rx = $12
    tx = $13

    if (cpu >= 5 || rx >= 102400 || tx >= 102400)
        low = 0

    if (count > 0 && current - previous > 10)
        low = 0

    if (count == 0)
        first = current

    previous = current
    count++
}

END {
    if (count == 37 && low == 1 && previous - first >= 180)
        exit 0
    else
        exit 1
}
'

if [ $? -eq 0 ]; then
    LOW_ACTIVITY="true"
fi

# Select the dashboard mood
if [ "$GUARD_DOG_ALERT" = "true" ]; then
    CURRENT_MOOD="Scared"

elif [ "$BRAIN_WARNING" = "true" ]; then
    CURRENT_MOOD="Worried"

elif [ "$LOW_ACTIVITY" = "true" ]; then
    CURRENT_MOOD="Sleeping"

elif [[ "$SENSES_MOOD" =~ ^(Tired|Hungry|Feverish)$ ]]; then
    CURRENT_MOOD="$SENSES_MOOD"

else
    CURRENT_MOOD="Happy"
fi

echo "Current Mood: $CURRENT_MOOD"
echo "Description: $(get_mood_description "$CURRENT_MOOD")"
echo "======================================"
