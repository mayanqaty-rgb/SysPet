# SysPet - Design Document

## 1. What SysPet is

SysPet turns a Linux machine's health into the mood of a virtual pet. The
machine is watched by four parts, each with one owner, and the page shows the
pet, the live numbers and the reason for the current mood.

The pet has no name. The page calls it "your SysPet character", and the browser
tab reads "SysPet | System Companion".

## 2. The four parts and the data path

    /proc, /sys, df, ps, ss
            |
            v
    Senses (collector/senses.sh)  -- one row every 5s -->  collector/data/senses.csv
            |                                                     |
            | threshold alerts                                    |
            v                                                     v
    collector/data/alerts.log                            Brain (brain/brain.sh)
                                                                  |
                                                                  v
                                                          state/brain.txt

    Guard Dog (guard/guard.sh) --> state/guard.txt        Face (web/mood.sh)
    ss, journalctl, ps, sha256sum                                 |
                                                                  v
                                                        state/status.json
                                                                  |
                                                                  v
                                          web/api.php --> web/index.html (browser)

Each part runs as its own process, started by `start.sh` and stopped by
`stop.sh`. They share the file system, not a network socket: every arrow above
is a file. That is what makes the whole thing explainable in the discussion,
and it is why any part can be restarted on its own without touching the others.

## 3. Log format

CSV with a header row, one row per reading, one reading every 5 seconds:

    timestamp, hostname, username, cpu_usage_percent, ram_total_kb,
    ram_available_kb, ram_used_percent, disk_total_bytes, disk_used_bytes,
    disk_available_bytes, disk_used_percent, network_rx_bytes,
    network_tx_bytes, load_1min, load_5min, load_15min, process_count,
    high_cpu_processes, uptime_seconds, senses_mood, swap_total_kb,
    swap_used_kb, swap_used_percent, zombie_processes, cpu_temperature_c,
    active_network_interfaces

26 columns. The header is written once, when the file is created. If an older
file with fewer columns is found, the Senses extend the header instead of
throwing the history away.

Network bytes are the difference between two readings, not a running total, so
one row shows the traffic in that 5 second window.

## 4. Thresholds

One file, `collector/data/thresholds.env`, read by the Senses, the Brain and the
Face:

| Setting | Value | Meaning |
| --- | --- | --- |
| `CPU_THRESHOLD` | 50 | CPU percentage that counts as busy |
| `RAM_THRESHOLD` | 80 | memory percentage that raises an alert |
| `DISK_THRESHOLD` | 90 | disk percentage that makes the pet Hungry |
| `SWAP_THRESHOLD` | 80 | swap percentage that raises an alert |
| `ZOMBIE_THRESHOLD` | 3 | zombie processes that make the pet Feverish |
| `TEMPERATURE_THRESHOLD` | 80 | CPU temperature in Celsius |
| `HYSTERESIS_SAMPLES` | 3 | readings over the line before an alert |
| `HYSTERESIS_MARGIN` | 5 | points below the line before it clears |

The numbers come from readings on the machine SysPet was built on (hostname
`kali`; the rows are in `collector/data/senses.csv`). Two of them are worth
saying out loud: the disk sits at 85% after the install, which is why the disk
number is 90 and not 85; and the CPU idles between 3.5% and 7%, so 50 means
"something is actually working". RAM sits near 37% and swap at 0, so 80 leaves
room before the pet complains.

Hysteresis is why a single noisy reading does not change the mood. A metric has
to stay over its threshold for three readings before the Senses alert, and has
to fall five points below it before the alert clears.

## 5. The seven moods

| Mood | Rule | Source |
| --- | --- | --- |
| Happy | nothing else is true | default |
| Tired | CPU >= 50%, or 1 minute load average >= 1.5 | Senses row |
| Hungry | disk used >= 90% | Senses row |
| Feverish | temperature >= 80 C, or zombies >= 3, or no sensor and 3 processes each at 10% CPU or more | Senses row |
| Scared | the Guard Dog found a security event | `state/guard.txt` |
| Worried | the Brain projects CPU over 50% within 30 minutes | `state/brain.txt` |
| Sleeping | the last 18 readings are all under 15% CPU and span 3 minutes | CSV history |

Order matters, and the rule checks them in this order: Scared, Worried,
Sleeping, Feverish, Hungry, Tired, Happy. First match wins.

Feverish is above Hungry and Tired because a hot machine or a zombie process is
the more serious signal, and a busy CPU would otherwise hide it: the three
processes that make a machine look feverish also push the CPU over its
threshold. Sleeping is above the CPU moods because a sleeping machine is quiet
by definition; the two can never be true at the same time.

Sleeping is measured on the server from the CSV history, not in the browser, so
reloading the page does not reset the three minutes.

## 6. The Brain's prediction

The Brain does not guess from a single reading. It takes the last 5 minutes of
CPU readings, splits them in half, averages each half, and divides the
difference by the number of readings in a half. That gives a rise per reading.
It multiplies by the number of readings in 30 minutes and adds the newest
reading.

Two guards keep it honest. A rise of less than 10 points between the two halves
is treated as noise and the slope becomes zero, because on a flat machine the
half-to-half difference is a fraction of a point and projecting that for 30
minutes invents a problem. And the result is clamped to 0..100.

The reason line printed with every prediction says the current CPU, the size of
the trend and the threshold, so the number can be explained, not just quoted.

## 7. The Guard Dog's four checks

| Check | Source | Why it is here |
| --- | --- | --- |
| New listening port | `ss -tuln` against a saved baseline | a service nobody started on purpose is the classic first sign |
| Failed logins | `journalctl` last 10 minutes, 3 or more | a brute force attempt looks like this |
| High CPU process | `ps` top 8, 90% or more, not on the safe list | a miner or a runaway process |
| File integrity | `sha256sum -c` against a saved baseline | a changed source file |

Every check reads a different source, so no single broken tool hides a real
event. The baseline is taken with `guard.sh --baseline`, after the rest of the
system is up, so the web server's own port counts as normal.

The failed-login check needs sudo for the system journal. Without it the check
is skipped and says so, instead of reporting zero and pretending it looked.

The high-CPU check keeps a safe list (shell tools, the display server, `php`,
and the stress tools used in the demo) so a CPU test shows Tired, not Scared.

## 8. The extra metric

Zombie process count, with CPU temperature when the machine has a sensor. A
virtual machine usually has no real temperature sensor, and a temperature mood
would then be reading a number that does not exist, so the count of zombie
processes carries the Feverish mood on a VM, and temperature takes over on real
hardware.

Swap usage is logged as well, as a fourth memory signal next to RAM.

## 9. Interface

One dark page, no framework, no build step: HTML, CSS and plain JavaScript
polling `api.php` every 5 seconds. The pet's expression, the current mood, the
reason for it, four live metric cards, the system information panel, the
connection panel showing each part's state, and the mood history.

Seven mood buttons let the pet be shown in any mood by hand during the
discussion, and a button returns it to the live mood.

## 10. Limitations

- The page polls; it does not push. A 5 second delay is fine for a mood.
- One machine per running copy. The CSV is not multi-host.
- The Guard Dog's port baseline is a snapshot. A port opened and closed between
  two checks is missed.
- The Brain predicts CPU only. RAM and disk have no prediction.
- `journalctl` access decides whether the failed-login check runs.
