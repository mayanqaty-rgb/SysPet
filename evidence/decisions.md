# Decisions

For each main decision: the options, the one we picked, and why.

## A. No Docker

**Options.** Docker Compose with one container per part, four plain processes
started by a script, or one big script that does everything in a loop.

**Choice.** Four plain processes, started by `start.sh` and stopped by
`stop.sh`.

**Why.** Each part is a small bash script reading files the other parts
write, so a container layer buys nothing here, and running the same scripts by
hand in the discussion is easier to explain than a compose file.

**What it costs.** We lose the isolation Docker gives. Every part runs as a
normal user, and the Guard Dog's checks cover what is left.

## B. One CSV log, one row every 5 seconds

**Options.** A pipe-separated line, CSV with a header row, JSON lines, or a
database.

**Choice.** CSV with a header row, 26 columns, one row every 5 seconds.

**Why.** The TA will ask us to point at a number in the log. A header row that
names every column makes that possible; a pipe-separated line hides the meaning
of each column in our heads. JSON lines would suit the Brain, but every field is
a plain number, so the braces and quotes buy nothing. A database would need a
service to install and explain, for a log of a few thousand lines.

## C. One thresholds file

**Options.** A number typed into each script, a number typed into the page, or
one file that everything reads.

**Choice.** One file, `collector/data/thresholds.env`, read by the Senses, the
Brain and the Face.

**Why.** In the first version the numbers were typed in more than one place and
drifted apart: the Senses called the CPU busy at one number and the Brain
predicted against another, so the page and the prediction could disagree about
the same machine with no way to explain it. Now there is one place to change a
number, and the demo can show it: change the disk number, restart, and the pet
is Hungry.

## D. Feverish before Tired

**Options.** Check the moods in the order of the brief's table, check them in
the order they were written, or check the serious ones first.

**Choice.** Scared, Worried, Sleeping, Feverish, Hungry, Tired, Happy.

**Why.** The first version checked Tired first. Making a machine look feverish
means starting busy processes, which also pushes the CPU over its threshold, so
the Tired branch matched first and the Feverish branch was unreachable exactly
when it should have shown. Putting the serious signal first makes the mood
honest.

## E. The mood is decided on the server, not in the browser

**Options.** Decide the mood in JavaScript from the JSON, decide it in the
Senses script, or decide it in one small script on the server.

**Choice.** `web/mood.sh` decides it, `api.php` passes it on, the page displays
it.

**Why.** We already had the mood chain in two places with two different answers,
and a third copy in the browser. One script means one answer, and
`bash health.sh` shows the same mood the page shows. It also lets the Sleeping
rule read the CSV history instead of the page's memory, so reloading the page no
longer resets the three minutes.

## F. The Brain uses a trend, not a fixed rule

**Options.** A fixed rule ("CPU is over the line, so it will stay over"), a
straight line fitted to every reading, or a rise computed from the averages of
two halves of the last five minutes.

**Choice.** The average of the second half minus the average of the first half,
projected 30 minutes ahead, with anything under a 10 point rise treated as
noise.

**Why.** A fixed rule is not a prediction, it reports the present. A line fitted
to every 5 second reading is far too jumpy: one busy second tilts the whole
prediction. Averaging each half smooths that out while still rising when the
machine really is getting busier. Testing it showed the two guards can fight:
with the predicted CPU already over 50 and no rise in the trend, the noise guard
set the slope to 0, so the old `pred >= limit && slope > 0` test printed `happy`
with "under the 50% limit". The condition became `pred >= limit` (commit
`7c6545f`, 21 Dec 2026).

## G. The Guard Dog compares against a baseline

**Options.** Absolute rules only ("three failed logins is bad"), a baseline
taken on this machine, or both.

**Choice.** A baseline for ports and for file checksums, and absolute numbers
for failed logins and CPU.

**Why.** A port list with no baseline flags every port, and the pet is Scared
forever, which teaches everyone to ignore it. A baseline taken after start-up
flags only what changed since, which is the signal we want. Failed logins and
CPU have a natural number that does not depend on the machine, so they do not
need a baseline.
