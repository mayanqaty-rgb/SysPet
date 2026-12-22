# AI Log

SysPet is a course project built by two people. This file records how the work
was divided, where AI tools were used, and where they were not, so the work can
be judged honestly.

## Short version

The idea, the four parts, the mood list, the thresholds and the design of the
page are the team's. An AI assistant was used as a coding assistant: reading the
repository, explaining error messages, and drafting the fixes listed below.
Every change was applied on the machine, run, and checked with `bash health.sh`
and the page before it was committed.

## Who built what

| Part | Folder | Owner |
| --- | --- | --- |
| The Senses | `collector/` | Mayan |
| The Brain | `brain/` | Yassin |
| The Face | `web/` | Mayan |
| The Guard Dog | `guard/` | Yassin |
## Where AI was used

| When | What was asked | What was kept | What was changed |
| --- | --- | --- | --- |
| Fix week | A full review of the repository before the discussion | The four parts, the folder layout, the mood list, the thresholds | The Brain read a file nothing wrote; the Guard Dog compared against an empty port list; three of the seven moods could never appear. Each fix was applied one at a time and checked with `bash health.sh`. |
| Fix week | `start.sh`, `stop.sh` and `health.sh` | One process per part, one file per hand-over | The three scripts were drafted, applied, and run from a clean start. |
| Fix week | One mood rule in one place | The seven moods and the order they win in | `web/mood.sh` was written so the rule lives in one file instead of being repeated in the page. |
| Fix week | The evidence files | The structure and the wording | `README.md`, `DESIGN.md`, `bug-stories.md` and `decisions.md` were drafted, then corrected so they match what the code really does. |
| 21 Dec 2026 | A live test of the Brain in the demo rehearsal | The prediction idea: a CPU trend over 5 minutes, projected 30 minutes ahead | The Brain said `happy` and "under the 50% limit" while the predicted CPU was already over it. The condition became `pred >= limit` and the sentence was corrected. |
## Per component

### collector/ - the Senses
Mayan's part. AI help: the collector's first line was fixed so it runs under
`bash` on any machine. Everything it reads (`/proc/stat`, memory, disk, load,
processes) is the team's choice.

### brain/ - the Brain
Yassin's part. AI help: the trend and prediction logic was drafted, and the
over-the-limit condition was corrected on 21 Dec 2026 as described above. The
threshold and the 30-minute horizon are the team's.

### web/ - the Face
Mayan's part. AI help: the page and `api.php` were patched to read the live
state files, and the single mood rule was written. The design of the one page
(`web/index.html`: the four panels, the seven mood buttons and the seven mood
descriptions) is the team's.

### guard/ - the Guard Dog
Yassin's part. AI help: the four checks were drafted, and the baseline was fixed
so it records the machine it actually runs on. The choice of checks is the
team's.
## What AI did not do

The idea, the division of the four parts, the seven moods, the thresholds, the
choice of metrics, the design of the page and the commits are the team's. No
code was committed without being run on the machine first, and every member can
explain the part they own, line by line.
