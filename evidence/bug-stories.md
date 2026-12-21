# Bug stories

Three things that went wrong while building SysPet: what happened, what we
thought was happening, what was really happening, and the fix.

[FILL: these three drafts come from the code as it was committed. Confirm that
each one really happened to you, keep the ones that did, and add the screenshot
each one needs in `evidence/`. Do not claim a screenshot you do not have: a
story without one is still worth a mark, a fake one is worse than none.]

## 1. Three moods could never appear

**What happened.** The page had a button for each of the seven moods, but the
pet only ever showed Happy, Tired, Hungry or Feverish. Scared, Worried and
Sleeping only showed if you clicked their button by hand.

**The error.** Nothing in the project connected the Guard Dog's verdict or the
Brain's prediction to the page. The Guard Dog wrote its result to
`~/syspet/data/guard_status.txt`, a folder that did not exist, and the Brain
wrote to `~/syspet/data/prediction.txt`, which also did not exist. The page read
the Senses CSV and mapped every mood that was not Tired, Hungry or Feverish to
Happy.

**What we thought.** We thought the Guard Dog and the Brain were broken, so we
kept re-running them and reading their output in the terminal, where they looked
fine.

**What it really was.** They were working and writing nowhere. A second file,
`web/dashboard/dashboard.sh`, had the full mood chain written out, but nothing
ran it, and its two inputs were hard-coded to `false`, so it would have said
Happy as well.

**The fix.** Each part now writes one small file in `state/`, `web/mood.sh`
reads all three and picks the mood, and `api.php` sends the mood and the reason
to the page. `bash health.sh` prints the whole chain.

**Screenshot.** [FILL: file name, for example `1-three-moods-missing.png`]

## 2. The Brain never had anything to read

**What happened.** `state/brain.txt` stayed empty, or the Brain printed a
prediction that made no sense.

**The error.** `brain/brain.sh` read `~/syspet/data/history.csv`. Nothing in the
project writes that path: the Senses write `collector/data/senses.csv`. Even
with the right file, the script read the second column, which is the hostname,
as the CPU percentage.

**What we thought.** We thought the prediction code was wrong, so we rewrote the
awk three times.

**What it really was.** Two path mistakes and one column mistake, all in the
first four lines of the script. The file it wanted was never created, and the
column it read holds a word, not a number.

**The fix.** The Brain reads the CSV the Senses actually write, takes the CPU
column, ignores a trend smaller than 10 points as noise, and writes
`state/brain.txt`.

**Screenshot.** [FILL: file name]

## 3. The pet went Scared the first time we started the Guard Dog

**What happened.** On a clean machine, with nothing suspicious running, the pet
went Scared as soon as the Guard Dog ran, and stayed Scared.

**The error.** `guard/normal.txt`, the list of ports that count as normal, was
an empty file, so every listening port looked new. The file checksums in
`guard/hashes_baseline.txt` were for `/etc/hosts` and `/etc/passwd` on a
different machine, so the checksum check failed every time too.

**What we thought.** We thought something really was listening on the machine,
and we spent a while reading `ss` output.

**What it really was.** A baseline that was never taken. The check was working
exactly as written: it had nothing to compare against.

**The fix.** `bash guard/guard.sh --baseline` records the ports and the
checksums of the watched source files. `start.sh` takes the baseline after the
web server is up, so its own port counts as normal, and a changed source file
still raises Scared on purpose.

**Screenshot.** [FILL: file name]
