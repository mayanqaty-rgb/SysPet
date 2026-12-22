# SysPet

SysPet watches a Linux machine and shows how the machine is doing as the mood
of a virtual pet. Four small parts collect, predict, protect and display. It
runs directly on the machine: no Docker, no database, no build step.

Written for the operating systems course project.

## 1. Team and part ownership

| Part | Folder | Owner |
| --- | --- | --- |
| The Senses (collect and log) | `collector/` | Mayan |
| The Brain (predict) | `brain/` | Yassin |
| The Face (web page and api) | `web/` | Mayan |
| The Guard Dog (protect) | `guard/` | Yassin |

The pet has no name in the code; the page calls it "your SysPet character".

## 2. The four parts

### Senses, `collector/senses.sh`

Reads `/proc/stat`, `/proc/meminfo`, `/proc/loadavg`, `/proc/net/dev`, `df`,
`ps` and the thermal zones, then appends one line per reading to
`collector/data/senses.csv`. Default period is 5 seconds; the first argument
changes it (`bash collector/senses.sh 2`).

It also raises threshold alerts. A metric must stay over its threshold for 3
readings before an alert is written to `collector/data/alerts.log`, and must
fall 5 points below the threshold before the alert clears. Without that, the
alerts flapped on every small wobble.

### Brain, `brain/brain.sh`

Reads the newest readings from the same CSV, compares the average CPU of the
first half of the last 5 minutes with the average of the second half, and
projects that trend 30 minutes ahead. It writes `state/brain.txt`:

    STATUS=happy | worried
    PRED_CPU=73.4
    REASON=CPU is 41% now and rising; ...
    UPDATED=2026-12-21 18:40:02

A rise of less than 10 points between the two halves is treated as noise, so a
flat machine is never called worried. `worried` means the projected CPU passes
the CPU threshold within 30 minutes.

### Face, `web/`

`web/index.html` is the page, `web/api.php` is the JSON it polls every 5
seconds, and `web/mood.sh` is the mood rule that turns the three other parts
into one mood. `api.php` reads the newest Senses row, then adds the live status
from `state/status.json` (written by `mood.sh`) and the mood history.

### Guard Dog, `guard/guard.sh`

Four checks, each from a different source:

1. A listening port that was not listening when the baseline was taken (`ss`).
2. Three or more failed logins in the last 10 minutes (`journalctl`; skipped
   when sudo is not available instead of guessing).
3. A process at 90% CPU or more that is not a normal system or demo tool (`ps`).
4. A watched source file that no longer matches its checksum (`sha256sum`).

Any hit writes `SCARED` to `state/guard.txt`, which the Face reads. Run
`bash guard/guard.sh --baseline` once, after everything else is up, to record
what normal looks like on this machine. Edit a watched file and the pet goes
Scared on purpose, which is the easiest way to show the Guard Dog working.

## 3. The seven moods

| Mood | When it shows | Decided by |
| --- | --- | --- |
| Happy | nothing below is true | default |
| Tired | CPU >= `CPU_THRESHOLD`, or load average >= `LOAD_THRESHOLD` | Senses numbers |
| Hungry | disk used >= `DISK_THRESHOLD` | Senses numbers |
| Feverish | temperature >= `TEMPERATURE_THRESHOLD`, or zombies >= `ZOMBIE_THRESHOLD`, or no sensor and 3 processes each at 50% CPU or more | Senses numbers |
| Scared | the Guard Dog found a security event | Guard Dog |
| Worried | the Brain projects CPU over the limit within 30 minutes | Brain |
| Sleeping | the last 18 readings are all under 15% CPU and span 3 minutes | Face |

Priority, when more than one is true: Scared, then Worried, then Sleeping, then
Feverish, then Hungry, then Tired, then Happy. Feverish sits above Hungry and
Tired on purpose: a hot or zombie machine is the more serious signal, and a busy
CPU would otherwise hide it.

The page has a button for each mood so any mood can be shown by hand during the
discussion, and a "Return to Live Mood" button to go back to the real one.

## 4. Thresholds

Every number lives in `collector/data/thresholds.env`, and the Senses, the Brain
and the Face all read that one file. Change a number there, restart SysPet, and
all three follow.

    CPU_THRESHOLD=50
    RAM_THRESHOLD=80
    DISK_THRESHOLD=90
    SWAP_THRESHOLD=80
    ZOMBIE_THRESHOLD=3
    TEMPERATURE_THRESHOLD=80
    HYSTERESIS_SAMPLES=3
    HYSTERESIS_MARGIN=5

The numbers come from readings on the machine SysPet was built on (hostname
`kali`; the rows are in `collector/data/senses.csv`). The disk sits at 85% after
the install, so the disk number is 90 and not 85; the CPU idles between 3.5% and
7%, so 50 means the machine is actually working; RAM sits near 37% and swap at
0, so 80 leaves room before the pet complains.

## 5. Files the system writes

| File | Written by | What it holds |
| --- | --- | --- |
| `collector/data/senses.csv` | Senses | one row per reading, 26 columns |
| `collector/data/alerts.log` | Senses | one JSON line per threshold alert |
| `state/brain.txt` | Brain | the latest prediction |
| `state/guard.txt` | Guard Dog | `CALM` or `SCARED` |
| `state/guard.log` | Guard Dog | one line per security event |
| `state/status.json` | Face | the current mood and why |
| `state/mood-history.csv` | Face | one line per mood change |

`state/` is runtime output. It is not committed.

## 6. Running it

Needs `bash`, `awk`, `php-cli`, `curl`, `ss` and `sha256sum`. On Ubuntu or Kali:

    sudo apt install -y php-cli

Start everything:

    cd ~/SysPet
    bash start.sh

Open <http://127.0.0.1:8080>. Check that the parts are talking:

    bash health.sh

Stop everything:

    bash stop.sh

The web page needs the PHP built-in server, which `start.sh` starts with `web/`
as its document root. `api.php` finds the data by walking up from its own
folder, so it must be served from `web/` and not from the repository root.

If port 8080 is busy, use another one: `PORT=9000 bash start.sh`.

## 7. Showing it in the discussion

Run these in order, one at a time, and give the page a few seconds between
them. `bash health.sh` prints the mood chain each time, so you can show the
number that caused the mood.

1. Happy: start SysPet, open the page, show CPU, RAM, disk and the network
   counters moving.
2. Tired: `yes > /dev/null &` then wait about 15 seconds. Stop it with
   `kill %1`.
3. Feverish: `for i in 1 2 3; do yes > /dev/null & done` then wait about 15
   seconds. Three busy processes, no temperature sensor on a VM, so the pet
   shows Feverish. Stop them with `kill %1 %2 %3`.
4. Hungry: open `collector/data/thresholds.env`, set `DISK_THRESHOLD=2`, then
   `bash stop.sh && bash start.sh`. The disk is over 2%, so the pet is Hungry.
   Put the number back to 90 and restart.
5. Scared: start a listener, `nc -l -p 4444`. Within 10 seconds the Guard Dog
   sees a new port. Stop it with Ctrl+C and the pet calms down.
6. Worried: run `yes > /dev/null &` and leave it about 60 seconds so the CPU
   trend rises, then check `state/brain.txt`. Stop it with `kill %1`.
7. Sleeping: leave the machine alone for three minutes, without touching the
   page, and the pet falls asleep.

## 8. When something looks wrong

- **The page says Connection Lost.** The PHP server is not running. Look at
  `state/php.log` and run `bash health.sh`.
- **Every reading is old.** The Senses are not running. `state/senses.log`
  shows why.
- **The pet is stuck on Scared.** Run `bash guard/guard.sh --baseline` while
  the machine is in its normal state. `state/guard.log` says which check fired.
- **The pet is stuck on Hungry.** Your disk is above `DISK_THRESHOLD`. Change
  the number, do not change the code.
- **You edited a watched file and now it is Scared.** Expected. Run the
  baseline again.
- **The mood emoji show as empty boxes.** The VM has no emoji font. Run
  `sudo apt install -y fonts-noto-color-emoji`, then reload the page.
- **The page shows yesterday's reading.** The CSV still holds the old rows from
  the last run. Start the Senses and it catches up in 5 seconds.

## 9. Evidence

`evidence/` holds the written record: `bug-stories.md`, `decisions.md`, the
stress diaries in `stress-diary/`, and the screenshots those files refer to.
`AI_LOG.md` records where AI tools helped and where they did not. `DESIGN.md`
holds the mood rules, the log format and the thresholds in one place.

## 10. Layout

    SysPet/
      start.sh, stop.sh, health.sh    run and check the whole system
      collector/senses.sh             the Senses
      collector/data/                 senses.csv, thresholds.env, alerts.log
      brain/brain.sh                  the Brain
      guard/guard.sh                  the Guard Dog
      guard/normal.txt                port baseline
      guard/hashes_baseline.txt       file baseline
      web/index.html                  the page
      web/api.php                     the JSON the page polls
      web/mood.sh                     the mood rule
      state/                          runtime output (not committed)
      evidence/                       bug stories, decisions, diaries, screenshots
