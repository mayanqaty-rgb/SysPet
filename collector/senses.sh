
#!/bin/bash

# ==========================================================
# SysPet - Advanced Senses Component
# Native Kali Linux System Monitor
# No Docker Required
# ==========================================================

# -------------------- BASIC SETTINGS ----------------------

INTERVAL=${1:-5}

SCRIPT_DIR="$(dirname "$(realpath "$0")")"
DATA_DIR="$SCRIPT_DIR/data"

CSV_FILE="$DATA_DIR/senses.csv"
ALERT_FILE="$DATA_DIR/alerts.log"
CONFIG_FILE="$DATA_DIR/thresholds.env"

mkdir -p "$DATA_DIR"

# -------------------- DEFAULT THRESHOLDS ------------------

CPU_THRESHOLD=50
RAM_THRESHOLD=80
DISK_THRESHOLD=85
SWAP_THRESHOLD=80
ZOMBIE_THRESHOLD=3

HYSTERESIS_SAMPLES=3
HYSTERESIS_MARGIN=5

TEMPERATURE_THRESHOLD=80

# Load optional user configuration.
# Only source this file if you trust its contents.
if [ -f "$CONFIG_FILE" ]; then
    source "$CONFIG_FILE"
fi

# -------------------- CSV MANAGEMENT ----------------------

CSV_HEADER="timestamp,hostname,username,cpu_usage_percent,ram_total_kb,ram_available_kb,ram_used_percent,disk_total_bytes,disk_used_bytes,disk_available_bytes,disk_used_percent,network_rx_bytes,network_tx_bytes,load_1min,load_5min,load_15min,process_count,high_cpu_processes,uptime_seconds,senses_mood,swap_total_kb,swap_used_kb,swap_used_percent,zombie_processes,cpu_temperature_c,active_network_interfaces"

if [ ! -f "$CSV_FILE" ]; then
    echo "$CSV_HEADER" > "$CSV_FILE"
else
    # Preserve existing data and original 20 columns.
    # Extend the old header when upgrading an existing CSV.
    if ! head -n 1 "$CSV_FILE" | grep -q "swap_total_kb"; then
        sed -i '1s/$/,swap_total_kb,swap_used_kb,swap_used_percent,zombie_processes,cpu_temperature_c,active_network_interfaces/' "$CSV_FILE"
    fi
fi

# -------------------- ALERT STATE -------------------------

declare -A HIGH_COUNT
declare -A HIGH_STATE

# -------------------- CPU COLLECTION ----------------------

read_cpu() {
    awk '/^cpu / {
        idle = $5 + $6
        total = $2 + $3 + $4 + $5 + $6 + $7 + $8 + $9
        print total, idle
    }' /proc/stat
}

# -------------------- NETWORK COLLECTION -----------------

# Automatically collect traffic from every non-loopback
# network interface instead of relying on one fixed name.

read_network() {
    awk '
    NR > 2 {
        line=$0
        sub(/^[[:space:]]+/, "", line)

        split(line, parts, ":")
        interface=parts[1]

        if (interface != "lo") {
            data=parts[2]
            sub(/^[[:space:]]+/, "", data)

            split(data, values, /[[:space:]]+/)

            rx += values[1]
            tx += values[9]
            interfaces++
        }
    }
    END {
        print rx+0, tx+0, interfaces+0
    }' /proc/net/dev
}

# -------------------- TEMPERATURE COLLECTION --------------

read_temperature() {
    local maximum=0
    local found=0
    local file
    local raw
    local temp

    for file in /sys/class/thermal/thermal_zone*/temp; do
        [ -r "$file" ] || continue

        raw=$(cat "$file" 2>/dev/null)

        [[ "$raw" =~ ^[0-9]+$ ]] || continue

        temp=$(awk -v value="$raw" 'BEGIN {
            if (value > 1000) printf "%.2f", value/1000
            else printf "%.2f", value
        }')

        if awk -v t="$temp" 'BEGIN {exit !(t > 0 && t < 200)}'; then
            if [ "$found" -eq 0 ] || \
                awk -v a="$temp" -v b="$maximum" 'BEGIN {exit !(a>b)}'
            then
                maximum="$temp"
            fi
            found=1
        fi
    done

    if [ "$found" -eq 1 ]; then
        echo "$maximum"
    else
        echo "N/A"
    fi
}

# -------------------- ALERT SYSTEM ------------------------

write_alert() {
    local metric="$1"
    local value="$2"
    local threshold="$3"
    local status="$4"

    local timestamp
    timestamp=$(date '+%Y-%m-%d %H:%M:%S')

    # JSON-formatted alert record.
    printf '{"timestamp":"%s","metric":"%s","value":"%s","threshold":"%s","status":"%s"}\n' \
        "$timestamp" "$metric" "$value" "$threshold" "$status" \
        >> "$ALERT_FILE"

    # Optional desktop notification.
    if command -v notify-send >/dev/null 2>&1; then
        if [ "$status" = "WARNING" ]; then
            notify-send "SysPet Alert" "$metric is above its warning threshold: $value"
        else
            notify-send "SysPet Recovery" "$metric has returned to a safer level."
        fi
    fi
}

# -------------------- HYSTERESIS --------------------------

# A warning requires several consecutive high readings.
# Recovery requires the value to fall below the threshold
# minus the hysteresis margin.

check_threshold() {
    local name="$1"
    local value="$2"
    local threshold="$3"

    local recovery
    recovery=$(awk -v t="$threshold" -v m="$HYSTERESIS_MARGIN" \
        'BEGIN {print t-m}')

    if awk -v v="$value" -v t="$threshold" \
        'BEGIN {exit !(v >= t)}'
    then
        HIGH_COUNT[$name]=$(( ${HIGH_COUNT[$name]:-0} + 1 ))

        if [ "${HIGH_STATE[$name]:-0}" -eq 0 ] && \
            [ "${HIGH_COUNT[$name]}" -ge "$HYSTERESIS_SAMPLES" ]
        then
            HIGH_STATE[$name]=1
            write_alert "$name" "$value" "$threshold" "WARNING"
        fi

    elif awk -v v="$value" -v r="$recovery" \
        'BEGIN {exit !(v < r)}'
    then
        HIGH_COUNT[$name]=0

        if [ "${HIGH_STATE[$name]:-0}" -eq 1 ]; then
            HIGH_STATE[$name]=0
            write_alert "$name" "$value" "$threshold" "RECOVERY"
        fi
    else
        HIGH_COUNT[$name]=0
    fi
}

# -------------------- INITIAL READINGS --------------------

read -r PREV_TOTAL PREV_IDLE < <(read_cpu)
read -r PREV_RX PREV_TX PREV_INTERFACES < <(read_network)

echo "================================================"
echo "          SysPet Advanced Senses"
echo "================================================"
echo "Hostname: $(hostname)"
echo "Username: $(whoami)"
echo "Interval: $INTERVAL seconds"
echo "CSV: $CSV_FILE"
echo "Alerts: $ALERT_FILE"
echo "Configuration: $CONFIG_FILE"
echo "Press CTRL+C to stop."
echo "================================================"

# -------------------- MAIN MONITORING LOOP ----------------

while true; do

    sleep "$INTERVAL"

    # -------- CPU --------

    read -r CUR_TOTAL CUR_IDLE < <(read_cpu)

    TOTAL_DIFF=$((CUR_TOTAL - PREV_TOTAL))
    IDLE_DIFF=$((CUR_IDLE - PREV_IDLE))

    CPU_USAGE=$(awk -v t="$TOTAL_DIFF" -v i="$IDLE_DIFF" \
        'BEGIN {
            if (t > 0) printf "%.2f", 100*(t-i)/t
            else printf "0.00"
        }')

    PREV_TOTAL=$CUR_TOTAL
    PREV_IDLE=$CUR_IDLE

    # -------- RAM --------

    read -r RAM_TOTAL RAM_AVAILABLE < <(
        awk '
        /MemTotal:/ {total=$2}
        /MemAvailable:/ {available=$2}
        END {print total, available}
        ' /proc/meminfo
    )

    RAM_USED_PERCENT=$(awk -v t="$RAM_TOTAL" -v a="$RAM_AVAILABLE" \
        'BEGIN {
            if (t > 0) printf "%.2f", 100*(t-a)/t
            else printf "0.00"
        }')

    # -------- SWAP --------

    read -r SWAP_TOTAL SWAP_FREE < <(
        awk '
        /SwapTotal:/ {total=$2}
        /SwapFree:/ {free=$2}
        END {print total+0, free+0}
        ' /proc/meminfo
    )

    SWAP_USED=$((SWAP_TOTAL - SWAP_FREE))

    SWAP_USED_PERCENT=$(awk -v t="$SWAP_TOTAL" -v u="$SWAP_USED" \
        'BEGIN {
            if (t > 0) printf "%.2f", 100*u/t
            else printf "0.00"
        }')

    # -------- DISK --------

    read -r DISK_TOTAL DISK_USED DISK_AVAILABLE DISK_PERCENT < <(
        df -B1 / | awk 'NR==2 {
            gsub("%","",$5)
            print $2, $3, $4, $5
        }'
    )

    # -------- NETWORK --------

    read -r CUR_RX CUR_TX CUR_INTERFACES < <(read_network)

    NETWORK_RX=$((CUR_RX - PREV_RX))
    NETWORK_TX=$((CUR_TX - PREV_TX))

    # Prevent negative values if an interface resets.
    (( NETWORK_RX < 0 )) && NETWORK_RX=0
    (( NETWORK_TX < 0 )) && NETWORK_TX=0

    PREV_RX=$CUR_RX
    PREV_TX=$CUR_TX

    # -------- LOAD AVERAGE --------

    read LOAD_1 LOAD_5 LOAD_15 EXTRA < /proc/loadavg

    # -------- PROCESS METRICS --------

    PROCESS_COUNT=$(ps -e --no-headers | wc -l)

    HIGH_CPU_PROCESSES=$(ps -eo pcpu= |
        awk '$1 >= 10 {count++} END {print count+0}')

    ZOMBIE_COUNT=$(ps -eo stat= |
        awk '$1 ~ /^Z/ {count++} END {print count+0}')

    # -------- CPU TEMPERATURE --------

    CPU_TEMPERATURE=$(read_temperature)

    # -------- MOOD DETECTION --------

    SENSES_MOOD="Normal"

    # Tired: high CPU usage or system load.
    if (( $(awk -v cpu="$CPU_USAGE" -v system_load="$LOAD_1" \
        'BEGIN {print (cpu > 70 || system_load > 1.5) ? 1 : 0}') )); then

        SENSES_MOOD="Tired"

    # Hungry: less than 2 GB disk space available.
    elif (( DISK_AVAILABLE < 2147483648 )); then

        SENSES_MOOD="Hungry"

    # Feverish: actual temperature when available.
    elif [ "$CPU_TEMPERATURE" != "N/A" ] && \
        awk -v t="$CPU_TEMPERATURE" -v limit="$TEMPERATURE_THRESHOLD" \
        'BEGIN {exit !(t >= limit)}'
    then

        SENSES_MOOD="Feverish"

    # Fallback: high CPU process count when temperature
    # sensors are unavailable.
    elif [ "$CPU_TEMPERATURE" = "N/A" ] && \
        (( HIGH_CPU_PROCESSES >= 3 ))
    then

        SENSES_MOOD="Feverish"
    fi

    # -------- UPTIME AND IDENTITY --------

    UPTIME=$(awk '{print $1}' /proc/uptime)

    TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')
    HOST=$(hostname)
    USER=$(whoami)

    # -------- ALERT CHECKS --------

    check_threshold "CPU" "$CPU_USAGE" "$CPU_THRESHOLD"
    check_threshold "RAM" "$RAM_USED_PERCENT" "$RAM_THRESHOLD"
    check_threshold "DISK" "$DISK_PERCENT" "$DISK_THRESHOLD"
    check_threshold "SWAP" "$SWAP_USED_PERCENT" "$SWAP_THRESHOLD"
    check_threshold "ZOMBIE_PROCESSES" "$ZOMBIE_COUNT" "$ZOMBIE_THRESHOLD"

    if [ "$CPU_TEMPERATURE" != "N/A" ]; then
        check_threshold "CPU_TEMPERATURE" "$CPU_TEMPERATURE" "$TEMPERATURE_THRESHOLD"
    fi

    # -------- SAVE CSV DATA --------

    echo "$TIMESTAMP,$HOST,$USER,$CPU_USAGE,$RAM_TOTAL,$RAM_AVAILABLE,$RAM_USED_PERCENT,$DISK_TOTAL,$DISK_USED,$DISK_AVAILABLE,$DISK_PERCENT,$NETWORK_RX,$NETWORK_TX,$LOAD_1,$LOAD_5,$LOAD_15,$PROCESS_COUNT,$HIGH_CPU_PROCESSES,$UPTIME,$SENSES_MOOD,$SWAP_TOTAL,$SWAP_USED,$SWAP_USED_PERCENT,$ZOMBIE_COUNT,$CPU_TEMPERATURE,$CUR_INTERFACES" \
        >> "$CSV_FILE"

    # -------- DISPLAY METRICS --------

    echo "------------------------------------------------"
    echo "Time: $TIMESTAMP"
    echo "CPU Usage: $CPU_USAGE%"
    echo "RAM Usage: $RAM_USED_PERCENT%"
    echo "Disk Usage: $DISK_PERCENT%"
    echo "Disk Available: $DISK_AVAILABLE bytes"
    echo "Swap Usage: $SWAP_USED_PERCENT%"
    echo "Network Received: $NETWORK_RX bytes"
    echo "Network Sent: $NETWORK_TX bytes"
    echo "Active Network Interfaces: $CUR_INTERFACES"
    echo "Load Average: $LOAD_1 / $LOAD_5 / $LOAD_15"
    echo "Running Processes: $PROCESS_COUNT"
    echo "High-CPU Processes: $HIGH_CPU_PROCESSES"
    echo "Zombie Processes: $ZOMBIE_COUNT"
    echo "CPU Temperature: $CPU_TEMPERATURE"
    echo "Senses Mood: $SENSES_MOOD"
    echo "Data saved successfully."
done
