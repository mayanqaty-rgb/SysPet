# Demo script

Six minutes, in order.

## 1. Start everything
./start.sh

Say: this starts the four parts without Docker.

## 2. Prove they are all up
bash health.sh

Say: every part is running and the chain works from the Senses to the page.

## 3. The page
http://127.0.0.1:8080

Say: the numbers are real, from this machine.

## 4. The Senses are real
top -bn1 | head -3; df -h / | tail -1

Say: compare any number on the page with a normal Linux command.
## 5. The Brain predicts
for i in 1 2; do timeout 75 yes > /dev/null & done

Wait 40 seconds, then:
bash health.sh

Say: the CPU went over the limit, the Brain read the trend and switched to
Worried, and the mood followed on its own.

## 6. The Guard Dog
python3 -m http.server 9999 &

Wait 15 seconds, then:
head -1 state/guard.txt

Say: a listening port that was not in the baseline, so the Guard Dog raised
SCARED and the mood became Scared.

Clean up:
pkill -f "http.server 9999"

## If the TA asks

- Why Hungry: the disk is 91%, over the 90% threshold.
- Brain vs mood: the Brain predicts the CPU 30 minutes ahead from the last five
  minutes; the mood combines the Guard Dog, the Brain, sleep, temperature, disk
  and CPU, in that order.
- How CPU is measured: /proc/stat, the difference between two readings.
- No temperature: the VM has no sensor, so a count of high-CPU processes stands
  in for Feverish.
- File changes: a checksum per watched file, compared with the baseline.

Important: run ./start.sh right before the demo, because it takes a fresh
baseline. Any file changed after that keeps the Guard Dog at SCARED.
