# AI Log

SysPet is a course project built by four people. This file records how the work
was divided, where AI tools were used, and where they were not, so the work can
be judged honestly.

[FILL: which tool or tools you actually used, and for what. If you used none,
say that in one line and delete the table below. Do not leave this file as a
guess: the discussion is where it gets checked.]

## Short version

The design, the four parts and the decisions were the team's. An AI assistant
was used as a coding assistant: explaining error messages, suggesting fixes,
and drafting the parts named below. Every change was applied by hand on the
machine, run, and checked on the page before it was committed.

## Who built what

| Part | Folder | Owner |
| --- | --- | --- |
| The Senses | `collector/` | [FILL: name] |
| The Brain | `brain/` | [FILL: name] |
| The Face | `web/` | [FILL: name] |
| The Guard Dog | `guard/` | [FILL: name] |

## Where AI was used

| When | What was asked | What was kept | What was changed |
| --- | --- | --- | --- |
| [FILL: date] | Why the Brain printed nothing | [FILL] | [FILL] |
| [FILL: date] | [FILL: the question] | [FILL] | [FILL] |
| Fix week | A review of the whole repository before the discussion | The list of broken paths: the Brain read a file nothing wrote, the Guard Dog compared against an empty port list and against `/etc` hashes from another machine, and three of the seven moods could never appear on the page | The fixes were written one at a time, applied on the machine, and checked with `bash health.sh` and the page |
| Fix week | `start.sh`, `stop.sh`, `health.sh` and `web/mood.sh` | The structure: one process per part, one file per hand-over, one mood rule in one place | [FILL: what you rewrote or dropped] |
| Fix week | The first drafts of `README.md`, `DESIGN.md` and the evidence files | The structure and the wording | [FILL: what you corrected so it matches what your code really does] |

## Per component

### collector/ - the Senses
[FILL: who wrote it, what AI helped with, if anything.]

### brain/ - the Brain
[FILL: same.]

### web/ - the Face
[FILL: same.]

### guard/ - the Guard Dog
[FILL: same.]

## What AI did not do

[FILL: for example: the mood rules, the thresholds, the choice of the extra
metric, the design of the page, the writing of the evidence, the commits. Name
what is true for your team.]

No code was committed without being run on the machine first, and every member
can explain the part they own, line by line.
