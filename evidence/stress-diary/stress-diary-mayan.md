# Stress diary - Mayan Ismail

- Machine: `kali` (Kali Linux virtual machine, user `mayo`)
- Date: 22 December 2026
- SysPet commit: 1451933
- Three experiments, each run on my own machine. The hostname `kali` is visible
  in the terminal screenshots.

## Experiment 1 - heavy CPU load

**What I did.** Ran six CPU-bound PHP loops in the background so the processor
stayed busy:

```
for i in $(seq 6); do php -r 'while(true){}' > /dev/null 2>&1 & done
```

**What I expected.** The pet should become Tired, because CPU goes to 100% and
the CPU threshold is 50%.

**What happened.** The pet became **Tired** with the reason "CPU is 100.00%,
over the 50% limit." Screenshot: `stress-1-tired.jpg`.

**What I learned.** The first attempt showed Worried instead of Tired, because
the Face checked the Brain's prediction before the live numbers, and the Brain
still said "worried" while the CPU was already at 100%. A prediction only means
something while the metric is still below its limit, so we changed the mood rule
so Worried wins only while the CPU is under its limit, and re-ran the
experiment. The experiment found a real bug.

## Experiment 2 - disk almost full

**What I did.** Nothing extra was needed: the root filesystem of this VM sits at
91% and the disk threshold is 90%.

**What I expected.** The pet should become Hungry.

**What happened.** The pet became **Hungry** with the reason "Disk is 91% full,
over the 90% limit." Screenshot: `stress-2-hungry.jpg`.

**What I learned.** Because this disk is permanently over its limit, Hungry
masked every other mood. For experiment 1 we raised `DISK_THRESHOLD` to 95 for
the duration of the test and set it back to 90 afterwards. This is a property of
the test machine, not a bug.

## Experiment 3 - idle machine (the pet never slept)

**What I did.** Stopped all the load from experiment 1 and left the machine
completely alone for four minutes: no browser, no terminal commands, nothing.

**What I expected.** The pet should go to sleep, because the rule is that the
last 40 readings are all under 15% CPU and span at least three minutes.

**What happened.** The pet stayed **Hungry**, and the CPU reading settled at
19.74%. See the terminal reading in this section..

**What I learned.** This virtual machine never idles below about 19% CPU, so the
15% sleep threshold is below this machine's own baseline and the pet can never
fall asleep on it. We also found that the sleep window used to be 18 readings,
and at one reading every five seconds that is only 90 seconds, so the
three-minute condition could never be met at all; we widened the window to 40
readings. Both are real findings from this experiment.

## Summary

| Experiment | Load | Mood |
| --- | --- | --- |
| 1 | six CPU loops, CPU 100% | Tired |
| 2 | disk 91% full | Hungry |
| 3 | idle four minutes, CPU 19.7% | Hungry (never slept) |

Three bugs surfaced while running these tests: the mood rule let the Brain's
prediction hide the real metric, the sleep window was shorter than the time it
had to prove, and the Guard Dog treated our own stress processes as a security
event until the baseline was re-saved after each code change. All three are
recorded in `evidence/bug-stories.md`.
