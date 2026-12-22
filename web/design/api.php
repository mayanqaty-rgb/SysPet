<?php
/*
 * SysPet - design set, read-only API.
 * Lives in web/design/ so the nine pages can read live data without touching
 * the project's own web/api.php. It never includes the parent api.php and it
 * never writes anything: every file below is opened read-only.
 *
 *   GET api.php?action=live|alerts|guard|brain|report|achievements|settings
 *
 * When a source file is missing the action still answers, with the keys the
 * page needs set to null and the file listed under "missing".
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

/* web/design/api.php sits two levels below the project root. If the folder is
   ever moved, walk up until a folder with the project's parts is found. */
function resolve_root() {
    $dir = __DIR__;
    for ($i = 0; $i < 5; $i++) {
        if (is_dir($dir . '/collector') || is_dir($dir . '/state') || is_file($dir . '/start.sh')) {
            return $dir;
        }
        $parent = dirname($dir);
        if ($parent === $dir) { break; }
        $dir = $parent;
    }
    return dirname(__DIR__, 2);
}

$GLOBALS['ROOT'] = resolve_root();
$ROOT = $GLOBALS['ROOT'];

/* Where each source may live on this machine. The first readable candidate
   wins; when none is readable the first candidate is reported as the path the
   page should say is missing. Add a path here if a part writes somewhere new. */
$CANDIDATES = array(
    'senses'       => array('collector/data/senses.csv'),
    'alerts'       => array('collector/data/alerts.log'),
    'thresholds'   => array('collector/data/thresholds.env'),
    'mood_history' => array(
        'state/mood-history.csv',
        'collector/data/mood-history.csv',
        'collector/data/mood_history.csv',
        'collector/data/moods.csv',
        'collector/data/mood_history.log',
    ),
    'brain'        => array(
        'state/brain.txt',
        'collector/data/brain.txt',
        'collector/data/brain_status.txt',
        'brain/brain.txt',
    ),
    'guard'        => array(
        'state/guard.txt',
        'collector/data/guard_status.txt',
        'collector/data/guard.txt',
        'guard/guard_status.txt',
    ),
    'guard_log'    => array(
        'state/guard.log',
        'collector/data/guard.log',
        'collector/data/guard_events.log',
        'guard/guard.log',
        /* last resort: start.sh appends guard.sh's stdout here, one line per
           run, so it holds "all calm" and "ALERT: ..." lines without a timestamp */
        'state/guard-run.log',
    ),
    'guard_ports'  => array('guard/normal.txt'),
    'guard_hashes' => array('guard/hashes_baseline.txt'),
    'status'       => array(
        'state/status.json',
        'collector/data/status.json',
    ),
    'senses_before_mood' => array('collector/data/senses_before_mood.csv'),
);

$FILES = array();
$GLOBALS['SOURCE_PATHS'] = array();
foreach ($CANDIDATES as $key => $candidates) {
    $chosen = null;
    $found = false;
    foreach ($candidates as $relative) {
        $full = $ROOT . '/' . $relative;
        if (is_readable($full)) { $chosen = $full; $found = true; break; }
    }
    if ($chosen === null) { $chosen = $ROOT . '/' . $candidates[0]; }
    $FILES[$key] = $chosen;
    $GLOBALS['SOURCE_PATHS'][$key] = array(
        'path'  => substr($chosen, strlen($ROOT) + 1),
        'found' => $found,
    );
}

/* Column order written by collector/senses.sh (26 fields). */
$GLOBALS['FIELDS'] = array(
    'timestamp', 'hostname', 'username', 'cpu_usage_percent',
    'ram_total_kb', 'ram_available_kb', 'ram_used_percent',
    'disk_total_bytes', 'disk_used_bytes', 'disk_available_bytes', 'disk_used_percent',
    'network_rx_bytes', 'network_tx_bytes',
    'load_1min', 'load_5min', 'load_15min',
    'process_count', 'high_cpu_processes', 'uptime_seconds', 'senses_mood',
    'swap_total_kb', 'swap_used_kb', 'swap_used_percent',
    'zombie_processes', 'cpu_temperature_c', 'active_network_interfaces',
);

$GLOBALS['MOODS'] = array('happy', 'tired', 'hungry', 'feverish', 'scared', 'worried', 'sleeping');

/* ------------------------------------------------------------------ helpers */

/* What the pages should call each source, and whether it is really there. */
function sources() {
    return $GLOBALS['SOURCE_PATHS'];
}


function file_state($path) {
    $exists = file_exists($path);
    return array(
        'exists'   => $exists,
        'readable' => $exists && is_readable($path),
        'bytes'    => $exists ? (int) @filesize($path) : 0,
        'modified' => $exists ? date('Y-m-d H:i:s', (int) @filemtime($path)) : null,
    );
}

function all_file_states($files) {
    $out = array();
    foreach ($files as $key => $path) {
        $state = file_state($path);
        $state['name'] = $key;
        $out[$key] = $state;
    }
    return $out;
}

function missing_files($files) {
    $missing = array();
    foreach ($files as $key => $path) {
        if (!is_readable($path)) { $missing[] = $key; }
    }
    return $missing;
}

/* Last $n lines of a file, read from the end so a big csv stays cheap. */
function tail_lines($path, $n) {
    $n = max(1, (int) $n);
    if (!is_readable($path)) { return array(); }
    $fh = @fopen($path, 'rb');
    if (!$fh) { return array(); }
    fseek($fh, 0, SEEK_END);
    $size = (int) ftell($fh);
    $pos = $size;
    $buf = '';
    $lines = array();
    while ($pos > 0) {
        $read = min(8192, $pos);
        $pos -= $read;
        fseek($fh, $pos);
        $buf = (string) fread($fh, $read) . $buf;
        $lines = preg_split("/\r\n|\n|\r/", $buf);
        if (count($lines) > $n + 1) { break; }
    }
    fclose($fh);
    while (count($lines) > 0 && trim((string) end($lines)) === '') { array_pop($lines); }
    if (count($lines) > $n) { $lines = array_slice($lines, -$n); }
    return array_values($lines);
}

function num($value) {
    if (is_string($value)) { $value = trim($value); }
    if ($value === null || $value === '' || !is_numeric($value)) { return null; }
    return $value + 0;
}

/* Rows of senses.csv as arrays, newest last. The header row is dropped. */
function csv_rows($path, $n) {
    $lines = tail_lines($path, $n);
    $rows = array();
    foreach ($lines as $line) {
        if (trim($line) === '') { continue; }
        $row = str_getcsv($line);
        if (count($row) > 0 && trim((string) $row[0]) === 'timestamp') { continue; }
        $rows[] = $row;
    }
    return $rows;
}

function map_senses_row($row) {
    $fields = $GLOBALS['FIELDS'];
    $out = array();
    foreach ($fields as $i => $name) {
        $out[$name] = isset($row[$i]) ? trim((string) $row[$i]) : null;
    }
    foreach (array('cpu_usage_percent', 'ram_used_percent', 'disk_used_percent',
                   'swap_used_percent', 'load_1min', 'load_5min', 'load_15min',
                   'network_rx_bytes', 'network_tx_bytes', 'process_count',
                   'high_cpu_processes', 'zombie_processes') as $name) {
        $out[$name . '_num'] = num($out[$name]);
    }
    return $out;
}

/* KEY=VALUE file written by hand, e.g. collector/data/thresholds.env. */
function read_env_file($path) {
    $out = array();
    if (!is_readable($path)) { return $out; }
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!$lines) { return $out; }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') { continue; }
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) { continue; }
        $key = trim($parts[0]);
        if ($key === '') { continue; }
        $out[$key] = trim(trim($parts[1]), "\"'");
    }
    return $out;
}

/* The limits the senses, the brain and the face run on. Defaults mirror the
   fallbacks inside collector/senses.sh. */
function limits($files) {
    $defaults = array(
        'CPU_THRESHOLD'         => 50,
        'RAM_THRESHOLD'         => 80,
        'DISK_THRESHOLD'        => 85,
        'SWAP_THRESHOLD'        => 80,
        'ZOMBIE_THRESHOLD'      => 3,
        'TEMPERATURE_THRESHOLD' => 80,
        'LOAD_THRESHOLD'        => 1.5,
        'HYSTERESIS_SAMPLES'    => 3,
        'HYSTERESIS_MARGIN'     => 5,
    );
    $env = read_env_file($files['thresholds']);
    $out = array();
    $found = 0;
    foreach ($defaults as $key => $fallback) {
        if (array_key_exists($key, $env) && is_numeric($env[$key])) {
            $out[$key] = $env[$key] + 0;
            $found++;
        } else {
            $out[$key] = $fallback;
        }
    }
    $out['source'] = ($found > 0) ? 'collector/data/thresholds.env' : 'defaults from collector/senses.sh';
    return $out;
}

/* state/brain.txt is four KEY=VALUE lines. */
function read_brain($path) {
    $out = array('STATUS' => null, 'PRED_CPU' => null, 'REASON' => null, 'UPDATED' => null);
    if (!is_readable($path)) { return $out; }
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!$lines) { return $out; }
    foreach ($lines as $line) {
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) { continue; }
        $key = trim($parts[0]);
        if (array_key_exists($key, $out)) { $out[$key] = trim($parts[1]); }
    }
    return $out;
}

function read_status_json($path) {
    if (!is_readable($path)) { return array(); }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') { return array(); }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : array();
}

function read_guard_state($path) {
    if (!is_readable($path)) { return null; }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) { return null; }
    $value = strtoupper(trim((string) $lines[0]));
    return $value === '' ? null : $value;
}

/* Mood changes recorded by web/mood.sh: "Y-m-d H:i:s,Mood". */
function read_mood_history($path, $limit) {
    $lines = tail_lines($path, $limit);
    $out = array();
    foreach ($lines as $line) {
        $parts = explode(',', $line, 2);
        if (count($parts) !== 2) { continue; }
        $mood = trim($parts[1]);
        if ($mood === '') { continue; }
        $out[] = array('timestamp' => trim($parts[0]), 'mood' => $mood);
    }
    return $out;
}

/* collector/data/alerts.log holds one json object per line. */
function read_alerts($path, $limit) {
    $lines = tail_lines($path, $limit);
    $out = array();
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') { continue; }
        $item = json_decode($line, true);
        if (!is_array($item)) {
            $out[] = array('timestamp' => null, 'metric' => null, 'value' => null,
                           'threshold' => null, 'status' => null, 'raw' => $line);
            continue;
        }
        $item['timestamp'] = isset($item['timestamp']) ? (string) $item['timestamp'] : null;
        $item['metric']    = isset($item['metric']) ? strtoupper(trim((string) $item['metric'])) : null;
        $item['value']     = isset($item['value']) ? trim((string) $item['value']) : null;
        $item['threshold'] = isset($item['threshold']) ? trim((string) $item['threshold']) : null;
        $item['status']    = isset($item['status']) ? strtoupper(trim((string) $item['status'])) : null;
        $out[] = $item;
    }
    return $out;
}

function metric_color($metric, $status) {
    if ($status === 'RECOVERY') { return 'var(--ok)'; }
    $map = array(
        'CPU'               => 'var(--tired)',
        'RAM'               => 'var(--worried)',
        'DISK'              => 'var(--hungry)',
        'SWAP'              => 'var(--sleeping)',
        'ZOMBIE_PROCESSES'  => 'var(--feverish)',
        'CPU_TEMPERATURE'   => 'var(--feverish)',
    );
    return isset($map[$metric]) ? $map[$metric] : 'var(--worried)';
}

function alert_label($metric) {
    if ($metric === 'ZOMBIE_PROCESSES') { return 'Zombie processes'; }
    if ($metric === 'CPU_TEMPERATURE') { return 'CPU temperature'; }
    if ($metric === 'CPU') { return 'CPU'; }
    if ($metric === 'RAM') { return 'RAM'; }
    if ($metric === 'DISK') { return 'Disk'; }
    if ($metric === 'SWAP') { return 'Swap'; }
    return $metric === null ? 'Reading' : $metric;
}

function mood_face($mood) {
    if ($mood === null) { return null; }
    $key = strtolower(trim($mood));
    if (!in_array($key, $GLOBALS['MOODS'], true)) { return null; }
    return 'assets/fatosa-' . $key . '.webp';
}

function mood_color($mood) {
    if ($mood === null) { return null; }
    $key = strtolower(trim($mood));
    if (!in_array($key, $GLOBALS['MOODS'], true)) { return null; }
    return 'var(--' . $key . ')';
}

function seconds_between($from, $to) {
    if ($from === null || $to === null) { return null; }
    $a = strtotime($from);
    $b = strtotime($to);
    if ($a === false || $b === false) { return null; }
    return $b - $a;
}

function human_age($seconds) {
    if ($seconds === null) { return null; }
    $seconds = (int) $seconds;
    if ($seconds < 0) { $seconds = 0; }
    if ($seconds < 60) { return $seconds . 's ago'; }
    if ($seconds < 3600) { return (int) floor($seconds / 60) . ' min ago'; }
    if ($seconds < 86400) { return (int) floor($seconds / 3600) . ' h ago'; }
    return (int) floor($seconds / 86400) . ' days ago';
}

function clock_of($timestamp) {
    if ($timestamp === null) { return null; }
    $ts = strtotime($timestamp);
    return $ts === false ? null : date('H:i', $ts);
}

/* Walk a big csv once, handing each mapped row to $fn. Capped so a runaway
   file cannot hang the page. */
function stream_senses($path, $fn, $cap) {
    if (!is_readable($path)) { return 0; }
    $fh = @fopen($path, 'rb');
    if (!$fh) { return 0; }
    $count = 0;
    while (($line = fgets($fh)) !== false) {
        if ($count >= $cap) { break; }
        $line = rtrim($line, "\r\n");
        if ($line === '') { continue; }
        $row = str_getcsv($line);
        if (count($row) < 20) { continue; }
        if (trim((string) $row[0]) === 'timestamp') { continue; }
        $count++;
        $fn($row);
    }
    fclose($fh);
    return $count;
}

/* --------------------------------------------------- what the csv can tell us */

/* brain/brain.sh's rule, worked out here from senses.csv when state/brain.txt
   has not been written on this machine. Trend over the last 60 readings, a
   rise under 10 points counts as flat, project 30 minutes ahead. */
function derive_brain($files, $limits, $rows) {
    $cpu = array();
    $stamps = array();
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $value = num($row[3]);
        if ($value === null) { continue; }
        $cpu[] = $value;
        $stamps[] = trim((string) $row[0]);
    }
    $cpu = array_slice($cpu, -60);
    $stamps = array_slice($stamps, -60);
    $count = count($cpu);
    $limit = $limits['CPU_THRESHOLD'];

    if ($count < 3) {
        return array('status' => null, 'pred' => null, 'readings' => $count,
                     'reason' => 'Only ' . $count . ' reading(s) so far; the brain needs 3 to predict.',
                     'updated' => $count > 0 ? $stamps[$count - 1] : null);
    }

    $half = (int) floor($count / 2);
    if ($half < 1) { $half = 1; }
    $sumFirst = 0;
    for ($i = 0; $i < $half; $i++) { $sumFirst += $cpu[$i]; }
    $sumLast = 0;
    for ($i = $count - $half; $i < $count; $i++) { $sumLast += $cpu[$i]; }
    $rise = ($sumLast / $half) - ($sumFirst / $half);
    if ($rise < 10) { $rise = 0; }
    $slope = $rise / $half;
    $steps = (int) floor(1800 / 5);
    $pred = $cpu[$count - 1] + $slope * $steps;
    if ($pred < 0) { $pred = 0; }
    if ($pred > 100) { $pred = 100; }

    $now = $cpu[$count - 1];
    if ($pred >= $limit) {
        return array(
            'status'  => 'worried',
            'pred'    => round($pred, 1),
            'readings'=> $count,
            'reason'  => 'CPU is ' . $now . '% now; on the trend of the last ' . $count
                       . ' readings it ends up over the ' . $limit . '% limit in 30 minutes.',
            'updated' => $stamps[$count - 1],
        );
    }
    return array(
        'status'  => 'happy',
        'pred'    => round($pred, 1),
        'readings'=> $count,
        'reason'  => 'CPU is ' . $now . '% now; on the trend of the last ' . $count
                   . ' readings it stays at ' . round($pred) . '% in 30 minutes, under the ' . $limit . '% limit.',
        'updated' => $stamps[$count - 1],
    );
}

/* web/mood.sh's rule, in its own order, worked out from senses.csv when
   state/status.json has not been written on this machine. */
function derive_mood($rows, $limits, $guardState, $brainStatus) {
    $readings = array();
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $readings[] = array(
            't'     => trim((string) $row[0]),
            'cpu'   => num($row[3]),
            'disk'  => num($row[10]),
            'load'  => num($row[13]),
            'high'  => num($row[17]),
            'zomb'  => num($row[23]),
            'temp'  => num($row[24]),
        );
    }
    $last = count($readings) > 0 ? $readings[count($readings) - 1] : null;
    if ($last === null) {
        return array('mood' => null, 'reason' => 'No Senses readings yet.');
    }

    if ($guardState === 'SCARED') {
        return array('mood' => 'Scared', 'reason' => 'The Guard Dog saw a security event.');
    }
    if ($brainStatus === 'worried') {
        return array('mood' => 'Worried', 'reason' => 'The brain predicts trouble in the next 30 minutes.');
    }

    /* Sleeping: the last 18 readings all under 15% cpu, spanning 3 minutes. */
    $tail = array_slice($readings, -18);
    if (count($tail) >= 18) {
        $max = 0;
        foreach ($tail as $item) { if ($item['cpu'] !== null && $item['cpu'] > $max) { $max = $item['cpu']; } }
        $span = seconds_between($tail[0]['t'], $tail[count($tail) - 1]['t']);
        if ($max < 15 && $span !== null && $span >= 180) {
            return array('mood' => 'Sleeping', 'reason' => 'CPU stayed under 15% for the last three minutes.');
        }
    }

    if ($last['temp'] !== null && $last['temp'] >= $limits['TEMPERATURE_THRESHOLD']) {
        return array('mood' => 'Feverish', 'reason' => 'CPU temperature is ' . $last['temp'] . ' C, over '
            . $limits['TEMPERATURE_THRESHOLD'] . ' C.');
    }
    if ($last['zomb'] !== null && $last['zomb'] >= $limits['ZOMBIE_THRESHOLD']) {
        return array('mood' => 'Feverish', 'reason' => 'There are ' . $last['zomb'] . ' zombie processes, over '
            . $limits['ZOMBIE_THRESHOLD'] . '.');
    }
    if ($last['high'] !== null && $last['high'] >= 3) {
        return array('mood' => 'Feverish', 'reason' => 'No temperature sensor here, and ' . $last['high']
            . ' processes are each using 10% CPU or more.');
    }
    if ($last['disk'] !== null && $last['disk'] >= $limits['DISK_THRESHOLD']) {
        return array('mood' => 'Hungry', 'reason' => 'Disk is ' . $last['disk'] . '% full, over the '
            . $limits['DISK_THRESHOLD'] . '% limit.');
    }
    if ($last['cpu'] !== null && $last['cpu'] >= $limits['CPU_THRESHOLD']) {
        return array('mood' => 'Tired', 'reason' => 'CPU is ' . $last['cpu'] . '%, over the '
            . $limits['CPU_THRESHOLD'] . '% limit.');
    }
    if ($last['load'] !== null && $last['load'] >= $limits['LOAD_THRESHOLD']) {
        return array('mood' => 'Tired', 'reason' => 'Load average is ' . $last['load'] . ', over the '
            . $limits['LOAD_THRESHOLD'] . ' limit.');
    }
    return array('mood' => 'Happy', 'reason' => 'Every metric is below its warning level.');
}

/* One row's mood, in web/mood.sh's order: a security event, the prediction,
   sleep, then the live numbers. */
function mood_for_row($r, $limits, $guardState, $brainWorried, $sleeping) {
    if ($guardState === 'SCARED') { return 'Scared'; }
    if ($brainWorried) { return 'Worried'; }
    if ($sleeping) { return 'Sleeping'; }
    if ($r['temp'] !== null && $r['temp'] >= $limits['TEMPERATURE_THRESHOLD']) { return 'Feverish'; }
    if ($r['zomb'] !== null && $r['zomb'] >= $limits['ZOMBIE_THRESHOLD']) { return 'Feverish'; }
    if ($r['high'] !== null && $r['high'] >= 3) { return 'Feverish'; }
    if ($r['disk'] !== null && $r['disk'] >= $limits['DISK_THRESHOLD']) { return 'Hungry'; }
    if ($r['cpu'] !== null && $r['cpu'] >= $limits['CPU_THRESHOLD']) { return 'Tired'; }
    if ($r['load'] !== null && $r['load'] >= $limits['LOAD_THRESHOLD']) { return 'Tired'; }
    return 'Happy';
}

/* Replay senses.csv through that rule and return the mood changes it implies,
   with their timestamps. A new mood is only recorded once it has held for
   HYSTERESIS_SAMPLES readings, so one noisy sample cannot start a new mood. */
function replay_moods($rows, $limits, $guardState, $samples) {
    $readings = array();
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $readings[] = array(
            't'    => trim((string) $row[0]),
            'cpu'  => num($row[3]),
            'disk' => num($row[10]),
            'load' => num($row[13]),
            'high' => num($row[17]),
            'zomb' => num($row[23]),
            'temp' => num($row[24]),
        );
    }
    $count = count($readings);
    if ($count === 0) { return array(); }

    $samples = max(1, (int) $samples);
    $window = array();
    $candidate = null;
    $streak = 0;
    $recorded = null;
    $out = array();

    for ($i = 0; $i < $count; $i++) {
        $row = $readings[$i];
        $window[] = $row['cpu'];
        if (count($window) > 60) { array_shift($window); }

        /* The brain's rule, on the window that ends at this reading. */
        $brainWorried = false;
        $size = count($window);
        if ($size >= 3) {
            $half = (int) floor($size / 2);
            if ($half < 1) { $half = 1; }
            $first = 0;
            for ($j = 0; $j < $half; $j++) { $first += $window[$j]; }
            $last = 0;
            for ($j = $size - $half; $j < $size; $j++) { $last += $window[$j]; }
            $rise = ($last / $half) - ($first / $half);
            if ($rise < 10) { $rise = 0; }
            $projected = $window[$size - 1] + ($rise / $half) * 360;
            if ($projected >= $limits['CPU_THRESHOLD']) { $brainWorried = true; }
        }

        /* Sleeping: the last 18 readings under 15% cpu, spanning 3 minutes. */
        $sleeping = false;
        if ($i >= 17) {
            $highest = 0;
            $complete = true;
            for ($j = $i - 17; $j <= $i; $j++) {
                $value = $readings[$j]['cpu'];
                if ($value === null) { $complete = false; break; }
                if ($value > $highest) { $highest = $value; }
            }
            if ($complete && $highest < 15) {
                $span = seconds_between($readings[$i - 17]['t'], $row['t']);
                if ($span !== null && $span >= 180) { $sleeping = true; }
            }
        }

        $mood = mood_for_row($row, $limits, $guardState, $brainWorried, $sleeping);

        if ($mood === $candidate) { $streak++; } else { $candidate = $mood; $streak = 1; }

        if ($recorded === null) {
            $out[] = array('timestamp' => $row['t'], 'mood' => $mood);
            $recorded = $mood;
        } elseif ($mood !== $recorded && $streak >= $samples) {
            $out[] = array('timestamp' => $row['t'], 'mood' => $mood);
            $recorded = $mood;
        }
    }
    return $out;
}

/* --------------------------------------------------------------- the actions */

function public_fields($mapped) {
    $out = array();
    foreach ($GLOBALS['FIELDS'] as $field) { $out[$field] = $mapped[$field]; }
    return $out;
}

/* The last few readings, for the table on the Dashboard. */
function recent_readings($rows, $n) {
    $out = array();
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $out[] = array(
            't'       => trim((string) $row[0]),
            'cpu'     => num($row[3]),
            'ram'     => num($row[6]),
            'disk'    => num($row[10]),
            'load1'   => num($row[13]),
            'zombies' => num($row[23]),
        );
    }
    return array_slice($out, -$n);
}

/* live: the same keys web/api.php already returns, so the pages are a drop-in. */
function action_live($files, $limits) {
    $rows = csv_rows($files['senses'], 600);
    $latest = null;
    $previousMood = null;
    $csvHistory = array();

    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $latest = $row;
        $mood = trim((string) $row[19]);
        if ($mood === '') { continue; }
        if ($mood !== $previousMood) {
            $csvHistory[] = array('timestamp' => trim((string) $row[0]), 'mood' => $mood);
            $previousMood = $mood;
        }
    }

    $status = read_status_json($files['status']);
    $guardState = read_guard_state($files['guard']);
    $derivedBrain = derive_brain($files, $limits, $rows);
    $derivedMood = derive_mood($rows, $limits, $guardState, $derivedBrain['status']);

    /* The mood changes: the face's own record when there is one, otherwise
       senses.csv replayed through the same rule. */
    $history = read_mood_history($files['mood_history'], 40);
    $historyDerived = false;
    if (count($history) === 0) {
        $history = replay_moods($rows, $limits, $guardState, $limits['HYSTERESIS_SAMPLES']);
        $historyDerived = true;
    }
    if (count($history) === 0) { $history = $csvHistory; }
    $history = array_slice($history, -10);

    $out = array('action' => 'live', 'ok' => true);

    if ($latest === null) {
        $out['success'] = false;
        $out['message'] = 'No Senses readings available yet. Start the collector with: bash start.sh';
        $out['mood_history'] = array();
        $out['missing'] = missing_files($files);
        $out['meta'] = array(
            'mood'        => isset($status['current_mood']) ? $status['current_mood'] : null,
            'limits'      => $limits,
            'missing'     => missing_files($files),
            'sources'     => sources(),
            'files'       => all_file_states($files),
            'server_time' => date('Y-m-d H:i:s'),
        );
        return $out;
    }

    $mapped = map_senses_row($latest);
    $data = public_fields($mapped);
    $data['mood_history'] = array_reverse($history);

    foreach ($status as $key => $value) {
        if (is_scalar($value)) { $data[$key] = $value; }
    }

    $data['success'] = true;

    /* state/status.json and state/brain.txt are the written answer. When this
       machine does not have them, the same rules are worked out from the csv. */
    $mood = (isset($data['current_mood']) && $data['current_mood'] !== '') ? $data['current_mood'] : null;
    $moodDerived = false;
    if ($mood === null) {
        $mood = $derivedMood['mood'];
        $data['mood_reason'] = $derivedMood['reason'];
        $data['current_mood'] = $mood;
        $data['mood_derived'] = true;
        $moodDerived = true;
    }
    $brainDerived = false;
    if (!isset($data['brain_status']) || $data['brain_status'] === '') {
        $data['brain_status'] = $derivedBrain['status'];
        $data['brain_pred_cpu'] = $derivedBrain['pred'];
        $data['brain_reason'] = $derivedBrain['reason'];
        $data['brain_updated'] = $derivedBrain['updated'];
        $data['brain_derived'] = true;
        $brainDerived = true;
    }
    $rowAge = seconds_between($data['timestamp'], date('Y-m-d H:i:s'));

    $data['meta'] = array(
        'mood'               => $mood,
        'mood_face'          => mood_face($mood),
        'mood_color'         => mood_color($mood),
        'mood_derived'       => $moodDerived,
        'mood_history_derived' => $historyDerived,
        'mood_source'        => $historyDerived
            ? 'collector/data/senses.csv, replayed through the mood rule'
            : sources()['mood_history']['path'],
        'brain_derived'      => $brainDerived,
        'brain_updated'      => isset($data['brain_updated']) ? $data['brain_updated'] : null,
        'guard_state'        => $guardState,
        'limits'             => $limits,
        'missing'            => missing_files($files),
        'sources'            => sources(),
        'files'              => all_file_states($files),
        'senses_age_seconds' => $rowAge,
        'senses_age'         => human_age($rowAge),
        'rows_scanned'       => count($rows),
        'readings'           => recent_readings($rows, 15),
        'server_time'        => date('Y-m-d H:i:s'),
    );
    $data['missing'] = $data['meta']['missing'];

    return $data;
}

/* alerts: the last N records of collector/data/alerts.log, newest first. */
function action_alerts($files, $limits, $count) {
    $entries = read_alerts($files['alerts'], $count);
    $margin = $limits['HYSTERESIS_MARGIN'];
    $out = array();

    foreach ($entries as $entry) {
        $entry['label'] = alert_label($entry['metric']);
        $entry['color'] = metric_color($entry['metric'], $entry['status']);
        $entry['clock'] = clock_of($entry['timestamp']);
        if ($entry['status'] === 'WARNING') {
            $recovery = is_numeric($entry['threshold']) ? (num($entry['threshold']) - $margin) : null;
            if ($recovery !== null && $recovery <= 0) { $recovery = null; }
            $entry['title']   = $entry['metric'] . ' above its threshold';
            $entry['message'] = $entry['value'] . ' over ' . $entry['threshold']
                . ($recovery !== null ? ' · recovery at ' . $recovery : '');
        } elseif ($entry['status'] === 'RECOVERY') {
            $entry['title']   = $entry['metric'] . ' recovered';
            $entry['message'] = $entry['value'] . ', back under ' . $entry['threshold'];
        } else {
            $entry['title']   = 'Unreadable alert line';
            $entry['message'] = isset($entry['raw']) ? $entry['raw'] : '';
        }
        $out[] = $entry;
    }

    return array(
        'action'  => 'alerts',
        'ok'      => true,
        'count'   => count($out),
        'entries' => array_reverse($out),
        'missing' => missing_files($files),
        'sources' => sources(),
        'files'   => all_file_states($files),
        'server_time' => date('Y-m-d H:i:s'),
    );
}

function parse_baseline_hashes($path) {
    $out = array();
    foreach (tail_lines($path, 500) as $line) {
        $line = trim($line);
        if ($line === '') { continue; }
        $parts = preg_split('/\s+/', $line, 2);
        if (count($parts) !== 2) { continue; }
        $path = ltrim($parts[1], '*');
        $path = trim($path);
        if ($path === '') { continue; }
        $out[] = array('hash' => $parts[0], 'path' => $path);
    }
    return $out;
}

function parse_guard_log($path, $limit) {
    $out = array();
    foreach (tail_lines($path, $limit) as $line) {
        $line = trim($line);
        if ($line === '') { continue; }
        $parts = explode('|', $line, 3);
        if (count($parts) === 3) {
            $message = trim($parts[2]);
            $out[] = array(
                'timestamp' => trim($parts[0]),
                'tag'       => trim($parts[1]),
                'message'   => $message,
                'hit'       => (strtolower($message) !== 'all calm'),
                'raw'       => $line,
            );
        } else {
            /* state/guard-run.log holds what guard.sh printed: one "all calm"
               line per calm run, "ALERT: <text>" per hit, no timestamp. */
            $hit = true;
            $message = $line;
            if (stripos($line, 'ALERT:') === 0) {
                $message = trim(substr($line, 6));
            } elseif (strtolower($line) === 'all calm' || stripos($line, 'baseline saved') === 0) {
                $hit = false;
            }
            $out[] = array('timestamp' => null, 'tag' => null, 'message' => $message,
                           'hit' => $hit, 'raw' => $line);
        }
    }
    return $out;
}

/* ------------------------------------------------------------ guard checks
   guard.sh prints its four checks to stdout and persists only CALM or SCARED
   in guard.txt, so the four results are run here directly, read-only, against
   the same sources the script uses. The only thing this writes is the 5 second
   cache below, so a 5 second page refresh does not fork four processes a tick. */

function shell_available() {
    if (!function_exists('shell_exec')) { return false; }
    $disabled = strtolower((string) ini_get('disable_functions'));
    if (trim($disabled) === '') { return true; }
    $list = array_map('trim', explode(',', $disabled));
    return !in_array('shell_exec', $list, true);
}

function run_cmd($command) {
    $output = @shell_exec($command);
    return $output === null ? '' : (string) $output;
}

function guard_cache_file() { return __DIR__ . '/.guard-cache.json'; }

function guard_checks_cached($files) {
    $path = guard_cache_file();
    $root = $GLOBALS['ROOT'];
    if (is_readable($path)) {
        $raw = @file_get_contents($path);
        if ($raw !== false) {
            $cached = json_decode($raw, true);
            if (is_array($cached) && isset($cached['at'], $cached['root'], $cached['checks'])
                && $cached['root'] === $root
                && (time() - (int) $cached['at']) < 5
                && is_array($cached['checks']) && count($cached['checks']) === 4) {
                return $cached['checks'];
            }
        }
    }
    $checks = run_guard_checks($files);
    $payload = json_encode(array('at' => time(), 'root' => $root, 'checks' => $checks));
    if ($payload !== false) { @file_put_contents($path, $payload, LOCK_EX); }
    return $checks;
}

/* state is pass | fail | skipped; status is what the page's pills already use. */
function guard_check($key, $title, $command, $state, $detail) {
    return array(
        'key'     => $key,
        'title'   => $title,
        'command' => $command,
        'state'   => $state,
        'status'  => $state === 'pass' ? 'clear' : ($state === 'fail' ? 'hit' : 'unknown'),
        'detail'  => $detail,
        'message' => $detail,
        'at'      => date('H:i:s'),
    );
}

function run_guard_checks($files) {
    $root = $GLOBALS['ROOT'];
    $checks = array();
    $shell = shell_available();

    /* 1. a port listening now that was not listening at the baseline */
    if (!is_readable($files['guard_ports'])) {
        $checks[] = guard_check('ports', 'New listening port', 'ss -tuln', 'skipped',
            'no baseline yet - run: bash guard/guard.sh --baseline');
    } elseif (!$shell) {
        $checks[] = guard_check('ports', 'New listening port', 'ss -tuln', 'skipped',
            'shell_exec is disabled for PHP, so ss cannot be run');
    } else {
        $baseline = array();
        foreach (tail_lines($files['guard_ports'], 500) as $line) {
            $line = trim($line);
            if ($line !== '') { $baseline[] = $line; }
        }
        $now = array();
        $raw = run_cmd('ss -tuln 2>/dev/null | awk \'NR>1 {print $1":"$5}\' | sort -u');
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line !== '') { $now[] = $line; }
        }
        if (count($now) === 0) {
            $checks[] = guard_check('ports', 'New listening port', 'ss -tuln', 'skipped',
                'ss returned nothing - not installed, or no permission to list sockets');
        } else {
            $new = array_values(array_diff($now, $baseline));
            $checks[] = count($new) > 0
                ? guard_check('ports', 'New listening port', 'ss -tuln', 'fail',
                    'new listening port: ' . implode(' ', $new))
                : guard_check('ports', 'New listening port', 'ss -tuln', 'pass',
                    'no new ports - ' . count($now) . ' listening, same as the baseline');
        }
    }

    /* 2. failed logins in the last ten minutes, alert at three. Needs sudo for
       the system journal, so it is reported as skipped rather than zero. */
    if (!$shell) {
        $checks[] = guard_check('logins', 'Failed logins', 'journalctl', 'skipped',
            'shell_exec is disabled for PHP, so journalctl cannot be run');
    } else {
        $sudo = trim(run_cmd('sudo -n true >/dev/null 2>&1 && echo yes'));
        if ($sudo !== 'yes') {
            $checks[] = guard_check('logins', 'Failed logins', 'journalctl', 'skipped',
                'needs sudo - skipped, not counted as zero');
        } else {
            $count = trim(run_cmd('sudo -n journalctl --no-pager --since "10 min ago" 2>/dev/null'
                . ' | grep -ciE "Failed password|authentication failure"'));
            $count = $count === '' ? 0 : (int) $count;
            $checks[] = $count >= 3
                ? guard_check('logins', 'Failed logins', 'journalctl', 'fail',
                    $count . ' failed logins in the last 10 minutes')
                : guard_check('logins', 'Failed logins', 'journalctl', 'pass',
                    $count . ' failed logins in the last 10 minutes, alert at 3');
        }
    }

    /* 3. a process at 90% CPU or more that is not a known tool */
    if (!$shell) {
        $checks[] = guard_check('cpu', 'High-CPU process', 'ps -eo pcpu,comm', 'skipped',
            'shell_exec is disabled for PHP, so ps cannot be run');
    } else {
        $safe = 'bash|ps|awk|grep|sort|head|tail|ss|diff|sha256sum|php|Xorg|VBoxClient'
              . '|systemd|kworker|stress|yes|dd|sleep';
        $cmd = 'ps -eo pcpu,comm --sort=-pcpu --no-headers 2>/dev/null | head -8 | awk -v lim=90 -v safe='
             . escapeshellarg('^(' . $safe . ')$')
             . ' \'$1 >= lim && $2 !~ safe {print $2" "$1"%"}\'';
        $bad = trim(run_cmd($cmd));
        $top = trim(run_cmd('ps -eo pcpu,comm --sort=-pcpu --no-headers 2>/dev/null | head -1'));
        /* a reaped child or a kernel thread is not a useful "top process" */
        if ($top !== '' && (strpos($top, '<defunct>') !== false || strpos($top, '[') === 0)) { $top = ''; }
        $checks[] = $bad !== ''
            ? guard_check('cpu', 'High-CPU process', 'ps -eo pcpu,comm', 'fail',
                'high CPU: ' . $bad)
            : guard_check('cpu', 'High-CPU process', 'ps -eo pcpu,comm', 'pass',
                'no process above 90% CPU' . ($top !== '' ? ' - top is ' . $top : ''));
    }

    /* 4. a watched file that no longer matches guard/hashes_baseline.txt */
    if (!is_readable($files['guard_hashes'])) {
        $checks[] = guard_check('files', 'File integrity', 'sha256sum -c', 'skipped',
            'no baseline yet - run: bash guard/guard.sh --baseline');
    } elseif (!$shell) {
        $checks[] = guard_check('files', 'File integrity', 'sha256sum -c', 'skipped',
            'shell_exec is disabled for PHP, so sha256sum cannot be run');
    } else {
        $cmd = 'cd ' . escapeshellarg($root) . ' && sha256sum -c '
             . escapeshellarg($files['guard_hashes'])
             . ' 2>/dev/null | grep -i FAILED | cut -d: -f1';
        $failed = array();
        foreach (explode("\n", run_cmd($cmd)) as $line) {
            $line = trim($line);
            if ($line !== '') { $failed[] = $line; }
        }
        $watched = count(parse_baseline_hashes($files['guard_hashes']));
        $checks[] = count($failed) > 0
            ? guard_check('files', 'File integrity', 'sha256sum -c', 'fail',
                'changed: ' . implode(' ', $failed))
            : guard_check('files', 'File integrity', 'sha256sum -c', 'pass',
                $watched . ' watched file' . ($watched === 1 ? '' : 's') . ' unchanged');
    }

    return $checks;
}

/* guard: state, the four checks, the watched files, and the recent log. */
function action_guard($files, $limits) {
    $root = $GLOBALS['ROOT'];
    $state = read_guard_state($files['guard']);
    $entries = parse_guard_log($files['guard_log'], 400);

    /* The newest run is everything after the last "all calm" line, because
       guard.sh writes "all calm" only when nothing fired. */
    $run = array();
    $sawCalm = false;
    for ($i = count($entries) - 1; $i >= 0; $i--) {
        if (!$entries[$i]['hit']) { $sawCalm = true; break; }
        $run[] = $entries[$i];
    }
    $run = array_reverse($run);
    $logKnown = count($entries) > 0;

    $checks = guard_checks_cached($files);

    $watched = array();
    $baseline = parse_baseline_hashes($files['guard_hashes']);
    foreach ($baseline as $item) {
        $full = $root . '/' . $item['path'];
        if (!file_exists($full)) {
            $watched[] = array('path' => $item['path'], 'status' => 'missing');
            continue;
        }
        $current = @hash_file('sha256', $full);
        $watched[] = array(
            'path'   => $item['path'],
            'status' => ($current === $item['hash']) ? 'unchanged' : 'changed',
        );
    }

    $hits = array();
    foreach ($entries as $entry) {
        if ($entry['hit']) { $hits[] = $entry; }
    }
    $hitsNewest = array_reverse($hits);
    $lastHit = count($hitsNewest) > 0 ? $hitsNewest[0] : null;
    $lastHitAge = $lastHit !== null ? seconds_between($lastHit['timestamp'], date('Y-m-d H:i:s')) : null;

    $recent = array_slice($hitsNewest, 0, 6);
    if (count($recent) === 0) {
        $calm = array();
        foreach (array_reverse($entries) as $entry) {
            $calm[] = $entry;
            if (count($calm) >= 3) { break; }
        }
        $recent = $calm;
    }

    $portsBaseline = 0;
    if (is_readable($files['guard_ports'])) {
        $lines = @file($files['guard_ports'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $portsBaseline = $lines ? count($lines) : 0;
    }

    return array(
        'action'          => 'guard',
        'ok'              => true,
        'state'           => $state,
        'state_known'     => $state !== null,
        'updated'         => file_state($files['guard'])['modified'],
        'checks'          => $checks,
        'watched'         => $watched,
        'watched_known'   => count($baseline) > 0,
        'log'             => $recent,
        'log_known'       => $logKnown,
        'log_lines'       => count($entries),
        'hit_count'       => count($hits),
        'current_hits'    => count($run),
        'current_run'     => $run,
        'last_event'      => $lastHit,
        'last_event_age'  => human_age($lastHitAge),
        'baseline'        => array(
            'hashes_saved' => count($baseline) > 0,
            'files'        => count($baseline),
            'ports'        => $portsBaseline,
        ),
        'missing'         => missing_files($files),
        'sources'         => sources(),
        'files'           => all_file_states($files),
        'server_time'     => date('Y-m-d H:i:s'),
    );
}

/* brain: state/brain.txt plus the trend the prediction is built from. */
function action_brain($files, $limits) {
    $brain = read_brain($files['brain']);
    $rows = csv_rows($files['senses'], 200);

    $series = array();
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $cpu = num($row[3]);
        if ($cpu === null) { continue; }
        $series[] = array('t' => trim((string) $row[0]), 'cpu' => $cpu);
    }
    $series = array_slice($series, -60);
    $count = count($series);

    $firstHalf = null;
    $secondHalf = null;
    $rise = null;
    $overNoise = null;

    if ($count >= 2) {
        $half = (int) floor($count / 2);
        if ($half < 1) { $half = 1; }
        $sumFirst = 0;
        for ($i = 0; $i < $half; $i++) { $sumFirst += $series[$i]['cpu']; }
        $sumSecond = 0;
        for ($i = $count - $half; $i < $count; $i++) { $sumSecond += $series[$i]['cpu']; }
        $firstHalf = round($sumFirst / $half, 1);
        $secondHalf = round($sumSecond / $half, 1);
        $rise = round($secondHalf - $firstHalf, 1);
        $overNoise = ($rise >= 10);
    }

    $steps = (int) floor(1800 / 5);
    $lastCpu = $count > 0 ? $series[$count - 1]['cpu'] : null;
    $derivedPred = null;
    if ($lastCpu !== null && $rise !== null) {
        $effective = $overNoise ? $rise : 0;
        $derivedPred = round($lastCpu + ($effective / max(1, (int) floor($count / 2))) * $steps, 1);
        $derivedPred = max(0, min(100, $derivedPred));
    }

    /* brain.txt when it exists, otherwise the same rule applied to the csv. */
    $derived = derive_brain($files, $limits, $rows);
    $known = $brain['STATUS'] !== null;
    $status = $known ? $brain['STATUS'] : $derived['status'];
    $predicted = $known ? num($brain['PRED_CPU']) : $derived['pred'];
    $reason = $known ? $brain['REASON'] : $derived['reason'];
    $updated = $known ? $brain['UPDATED'] : $derived['updated'];

    return array(
        'action'          => 'brain',
        'ok'              => true,
        'status'          => $status,
        'pred_cpu'        => $predicted,
        'reason'          => $reason,
        'updated'         => $updated,
        'known'           => $status !== null,
        'derived'         => !$known,
        'source'          => $known ? sources()['brain']['path'] : 'collector/data/senses.csv',
        'limit'           => $limits['CPU_THRESHOLD'],
        'horizon_minutes' => 30,
        'window_readings' => 60,
        'noise_floor'     => 10,
        'steps'           => $steps,
        'cpu_now'         => $lastCpu,
        'trend'           => array(
            'readings'    => $count,
            'series'      => $series,
            'first_half'  => $firstHalf,
            'second_half' => $secondHalf,
            'rise'        => $rise,
            'over_noise'  => $overNoise,
            'derived_pred'=> $derivedPred,
            'span'        => ($count > 1 ? seconds_between($series[0]['t'], $series[$count - 1]['t']) : null),
        ),
        'missing'         => missing_files($files),
        'sources'         => sources(),
        'files'           => all_file_states($files),
        'server_time'     => date('Y-m-d H:i:s'),
    );
}

/* report: the last hour, worked out from the csv itself. */
function action_report($files, $limits, $minutes) {
    $minutes = max(1, min(1440, (int) $minutes));
    $rows = csv_rows($files['senses'], 8000);

    $anchor = null;
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $stamp = trim((string) $row[0]);
        if ($stamp !== '') { $anchor = $stamp; }
    }

    $out = array('action' => 'report', 'ok' => true, 'period' => array('minutes' => $minutes));

    if ($anchor === null) {
        $out['known'] = false;
        $out['message'] = 'No Senses readings yet, so there is nothing to report.';
        $out['missing'] = missing_files($files);
        $out['files'] = all_file_states($files);
        return $out;
    }

    $anchorTs = strtotime($anchor);
    $fromTs = $anchorTs - ($minutes * 60);
    $from = date('Y-m-d H:i:s', $fromTs);

    $periodRows = array();
    $cpuSum = 0; $cpuPeak = null; $ramSum = 0; $ramPeak = null;
    $readings = 0; $first = null;
    $diskLast = null; $swapLast = null; $zombiePeak = null; $tempLast = null;
    $rx = 0; $tx = 0; $interfaces = null; $lastRx = null; $lastTx = null;

    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $stamp = trim((string) $row[0]);
        $ts = strtotime($stamp);
        if ($ts === false || $ts < $fromTs) { continue; }

        $readings++;
        if ($first === null) { $first = $stamp; }
        $periodRows[] = $row;

        $cpu = num($row[3]);
        if ($cpu !== null) { $cpuSum += $cpu; if ($cpuPeak === null || $cpu > $cpuPeak) { $cpuPeak = $cpu; } }
        $ram = num($row[6]);
        if ($ram !== null) { $ramSum += $ram; if ($ramPeak === null || $ram > $ramPeak) { $ramPeak = $ram; } }
        $disk = num($row[10]); if ($disk !== null) { $diskLast = $disk; }
        $swap = num($row[22]); if ($swap !== null) { $swapLast = $swap; }
        $zombies = num($row[23]); if ($zombies !== null && ($zombiePeak === null || $zombies > $zombiePeak)) { $zombiePeak = $zombies; }
        $temp = num($row[24]); if ($temp !== null) { $tempLast = $temp; }
        $rowRx = num($row[11]); if ($rowRx !== null) { $rx += $rowRx; $lastRx = $rowRx; }
        $rowTx = num($row[12]); if ($rowTx !== null) { $tx += $rowTx; $lastTx = $rowTx; }
        $iface = num($row[25]); if ($iface !== null) { $interfaces = $iface; }
    }

    $expected = (int) round($minutes * 60 / 5);
    $coverage = $expected > 0 ? round(100 * $readings / $expected) : null;
    $coverageLabel = 'no data';
    if ($coverage !== null) {
        if ($coverage >= 95) { $coverageLabel = 'full coverage'; }
        elseif ($coverage >= 60) { $coverageLabel = $coverage . '% coverage'; }
        else { $coverageLabel = 'patchy · ' . $coverage . '%'; }
    }

    /* Alerts inside the period, and the last word on each metric. */
    $alertEntries = read_alerts($files['alerts'], 800);
    $warnings = array();
    $recoveries = array();
    $byMetric = array();
    foreach ($alertEntries as $entry) {
        $ts = $entry['timestamp'] !== null ? strtotime($entry['timestamp']) : false;
        if ($ts === false || $ts < $fromTs) { continue; }
        $entry['clock'] = clock_of($entry['timestamp']);
        if ($entry['status'] === 'WARNING') { $warnings[] = $entry; }
        if ($entry['status'] === 'RECOVERY') { $recoveries[] = $entry; }
        if ($entry['metric'] !== null) { $byMetric[$entry['metric']] = $entry; }
    }

    /* Mood changes in the period: the face's own record when there is one,
       otherwise the mood the collector wrote into senses.csv. */
    $moods = array();
    $moodsDerived = false;
    foreach (read_mood_history($files['mood_history'], 400) as $change) {
        $ts = strtotime($change['timestamp']);
        if ($ts === false || $ts < $fromTs) { continue; }
        $change['clock'] = clock_of($change['timestamp']);
        $moods[] = $change;
    }
    if (count($moods) === 0) {
        $moodsDerived = true;
        $moods = replay_moods($periodRows, $limits, read_guard_state($files['guard']),
                              $limits['HYSTERESIS_SAMPLES']);
        foreach ($moods as $index => $change) {
            $moods[$index]['clock'] = clock_of($change['timestamp']);
        }
    }

    /* Totals and the worst weekday, from the whole file. */
    $totalRows = 0;
    $totalFirst = null;
    $totalLast = null;
    $daySum = array();
    $dayCount = array();
    stream_senses($files['senses'], function ($row) use (&$totalRows, &$totalFirst, &$totalLast, &$daySum, &$dayCount) {
        $totalRows++;
        $stamp = trim((string) $row[0]);
        if ($totalFirst === null) { $totalFirst = $stamp; }
        $totalLast = $stamp;
        $cpu = num($row[3]);
        $ts = strtotime($stamp);
        if ($cpu === null || $ts === false) { return; }
        $day = date('l', $ts);
        if (!isset($daySum[$day])) { $daySum[$day] = 0; $dayCount[$day] = 0; }
        $daySum[$day] += $cpu;
        $dayCount[$day]++;
    }, 500000);

    $worstDay = null;
    foreach ($daySum as $day => $sum) {
        if ($dayCount[$day] < 10) { continue; }
        $avg = $sum / $dayCount[$day];
        if ($worstDay === null || $avg > $worstDay['cpu_avg']) {
            $worstDay = array('weekday' => $day, 'cpu_avg' => round($avg, 1), 'readings' => $dayCount[$day]);
        }
    }

    $daysSpanned = null;
    if ($totalFirst !== null && $totalLast !== null) {
        $span = seconds_between($totalFirst, $totalLast);
        $daysSpanned = $span !== null ? round($span / 86400, 1) : null;
    }

    $out['known'] = $readings > 0;
    $out['from'] = $from;
    $out['to'] = $anchor;
    $out['period'] = array(
        'minutes'        => $minutes,
        'from'           => $from,
        'to'             => $anchor,
        'from_clock'     => clock_of($from),
        'to_clock'       => clock_of($anchor),
        'readings'       => $readings,
        'expected'       => $expected,
        'coverage_pct'   => $coverage,
        'coverage_label' => $coverageLabel,
    );
    $out['cpu'] = array(
        'avg'  => $readings > 0 ? round($cpuSum / $readings, 1) : null,
        'peak' => $cpuPeak,
        'limit'=> $limits['CPU_THRESHOLD'],
    );
    $out['ram'] = array(
        'avg'  => $readings > 0 ? round($ramSum / $readings, 1) : null,
        'peak' => $ramPeak,
        'limit'=> $limits['RAM_THRESHOLD'],
    );
    $out['disk'] = array('last' => $diskLast, 'limit' => $limits['DISK_THRESHOLD']);
    $out['swap'] = array('last' => $swapLast, 'limit' => $limits['SWAP_THRESHOLD']);
    $out['zombies'] = array('peak' => $zombiePeak, 'limit' => $limits['ZOMBIE_THRESHOLD']);
    $out['temperature'] = array('last' => $tempLast, 'limit' => $limits['TEMPERATURE_THRESHOLD']);
    $out['alerts'] = array(
        'warnings'   => $warnings,
        'recoveries' => $recoveries,
        'count'      => count($warnings),
        'by_metric'  => $byMetric,
    );
    /* A small series for the two chart lines on the Reports page. */
    $series = array();
    foreach ($rows as $row) {
        if (count($row) < 20) { continue; }
        $ts = strtotime(trim((string) $row[0]));
        if ($ts === false || $ts < $fromTs) { continue; }
        $series[] = array('t' => trim((string) $row[0]), 'cpu' => num($row[3]), 'ram' => num($row[6]));
    }
    $step = count($series) > 120 ? (int) ceil(count($series) / 120) : 1;
    $sampled = array();
    for ($i = 0; $i < count($series); $i += $step) { $sampled[] = $series[$i]; }
    if (count($series) > 0 && end($sampled) !== end($series)) { $sampled[] = $series[count($series) - 1]; }

    $out['series'] = $sampled;
    $out['moods'] = array_reverse($moods);
    $out['moods_derived'] = $moodsDerived;
    $out['mood_source'] = $moodsDerived
        ? 'collector/data/senses.csv, replayed through the mood rule'
        : sources()['mood_history']['path'];
    $out['network'] = array(
        'rx_bytes'      => $rx,
        'tx_bytes'      => $tx,
        'rate_down_bps' => $lastRx !== null ? round($lastRx / 5) : null,
        'rate_up_bps'   => $lastTx !== null ? round($lastTx / 5) : null,
        'interfaces'    => $interfaces,
    );
    $out['totals'] = array(
        'rows'        => $totalRows,
        'first'       => $totalFirst,
        'last'        => $totalLast,
        'days'        => $daysSpanned,
    );
    $out['worst_day'] = $worstDay;
    $out['missing'] = missing_files($files);
    $out['sources'] = sources();
    $out['files'] = all_file_states($files);
    $out['server_time'] = date('Y-m-d H:i:s');

    return $out;
}

/* achievements: nine badges, each from a file that already exists. */
function action_achievements($files, $limits) {
    $root = $GLOBALS['ROOT'];

    /* Moods the face recorded, and the last time the brain said worried. */
    $moodsSeen = array();
    $worriedAt = null;
    $historySource = sources()['mood_history']['path'];
    $changes = read_mood_history($files['mood_history'], 5000);
    if (count($changes) === 0) {
        $changes = replay_moods(csv_rows($files['senses'], 20000), $limits,
                                read_guard_state($files['guard']), $limits['HYSTERESIS_SAMPLES']);
        $historySource = 'collector/data/senses.csv, replayed through the mood rule';
    }
    foreach ($changes as $change) {
        $key = strtolower($change['mood']);
        $moodsSeen[$key] = true;
        if ($key === 'worried') { $worriedAt = $change['timestamp']; }
    }

    /* One pass over the csv: row count, span, and whether the cpu ever passed
       the limit after the brain said worried. */
    $rowCount = 0;
    $firstTs = null;
    $lastTs = null;
    $calledIt = false;
    $cpuLimit = $limits['CPU_THRESHOLD'];

    stream_senses($files['senses'], function ($row) use (&$rowCount, &$firstTs, &$lastTs, &$calledIt, &$worriedAt, $cpuLimit) {
        $rowCount++;
        $stamp = trim((string) $row[0]);
        if ($firstTs === null) { $firstTs = $stamp; }
        $lastTs = $stamp;
        if ($worriedAt !== null && $calledIt === false) {
            $ts = strtotime($stamp);
            $warn = strtotime($worriedAt);
            if ($ts !== false && $warn !== false && $ts >= $warn) {
                $cpu = num($row[3]);
                if ($cpu !== null && $cpu >= $cpuLimit) { $calledIt = true; }
            }
        }
    }, 500000);

    /* The guard log: one "all calm" line per clean run. */
    $calmLines = 0;
    $guardHits = 0;
    $guardFirst = null;
    $guardLast = null;
    $hitsInLastDay = 0;
    if (is_readable($files['guard_log'])) {
        $fh = @fopen($files['guard_log'], 'rb');
        if ($fh) {
            $now = time();
            while (($line = fgets($fh)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') { continue; }
                $parts = explode('|', $line, 3);
                if (count($parts) !== 3) { continue; }
                $stamp = trim($parts[0]);
                if ($guardFirst === null) { $guardFirst = $stamp; }
                $guardLast = $stamp;
                $message = strtolower(trim($parts[2]));
                if ($message === 'all calm') {
                    $calmLines++;
                } else {
                    $guardHits++;
                    $ts = strtotime($stamp);
                    if ($ts !== false && $ts >= $now - 86400) { $hitsInLastDay++; }
                }
            }
            fclose($fh);
        }
    }

    $guardSpan = ($guardFirst !== null && $guardLast !== null) ? seconds_between($guardFirst, $guardLast) : null;
    $cleanSweep = ($guardSpan !== null && $guardSpan >= 86400 && $hitsInLastDay === 0);

    $baseline = parse_baseline_hashes($files['guard_hashes']);
    $baselineSaved = count($baseline) > 0;

    $seenCount = 0;
    foreach ($GLOBALS['MOODS'] as $mood) {
        if (isset($moodsSeen[$mood])) { $seenCount++; }
    }

    $badges = array(
        array('key' => 'first-reading', 'title' => 'First reading',
              'unlocked' => $rowCount >= 1,
              'evidence' => $rowCount . ' reading' . ($rowCount === 1 ? '' : 's') . ' in senses.csv'),
        array('key' => 'seven-faces', 'title' => 'Seven faces',
              'unlocked' => $seenCount >= 7,
              'evidence' => $seenCount . ' of 7 moods in ' . $historySource),
        array('key' => 'baseline-saved', 'title' => 'Baseline saved',
              'unlocked' => $baselineSaved,
              'evidence' => $baselineSaved
                  ? count($baseline) . ' files hashed in guard/hashes_baseline.txt'
                  : 'guard/hashes_baseline.txt is missing or empty'),
        array('key' => 'clean-sweep', 'title' => 'Clean sweep',
              'unlocked' => $cleanSweep,
              'evidence' => $guardSpan === null
                  ? 'state/guard.log has no timed lines yet'
                  : 'guard.log covers ' . round($guardSpan / 3600, 1) . ' h, '
                    . $hitsInLastDay . ' event(s) in the last 24 h'),
        array('key' => 'watcher', 'title' => 'Watcher',
              'unlocked' => $calmLines >= 100,
              'evidence' => $calmLines . ' of 100 clean guard runs'),
        array('key' => 'called-it', 'title' => 'Called it',
              'unlocked' => $calledIt,
              'evidence' => $calledIt
                  ? 'the brain said worried, then the cpu passed ' . $cpuLimit . '%'
                  : ($worriedAt === null
                      ? 'the brain has not said worried yet'
                      : 'worried at ' . $worriedAt . ', the cpu has not passed ' . $cpuLimit . '% since')),
        array('key' => 'night-shift', 'title' => 'Night shift',
              'unlocked' => isset($moodsSeen['sleeping']),
              'evidence' => isset($moodsSeen['sleeping'])
                  ? 'the face recorded Sleeping'
                  : 'the face has not recorded Sleeping yet'),
        array('key' => 'thousand-rows', 'title' => 'Thousand rows',
              'unlocked' => $rowCount >= 1000,
              'evidence' => $rowCount . ' of 1000 readings'),
        array('key' => 'syspet-expert', 'title' => 'SysPet expert',
              'unlocked' => false,
              'evidence' => 'every other badge unlocked'),
    );

    $unlocked = 0;
    foreach ($badges as $index => $badge) {
        if ($badge['unlocked'] && $badge['key'] !== 'syspet-expert') { $unlocked++; }
    }
    $badges[8]['unlocked'] = ($unlocked === 8);
    if ($badges[8]['unlocked']) { $unlocked = 9; }

    return array(
        'action'   => 'achievements',
        'ok'       => true,
        'count'    => $unlocked,
        'total'    => 9,
        'badges'   => $badges,
        'counts'   => array(
            'rows'    => $rowCount,
            'moods'   => $seenCount,
            'mood_source' => $historySource,
            'guard_calm_runs' => $calmLines,
            'guard_hits' => $guardHits,
            'guard_span_hours' => $guardSpan !== null ? round($guardSpan / 3600, 1) : null,
        ),
        'missing'  => missing_files($files),
        'sources'  => sources(),
        'files'    => all_file_states($files),
        'server_time' => date('Y-m-d H:i:s'),
    );
}

/* settings: thresholds.env, read only, with the fallbacks spelled out. */
function action_settings($files, $limits) {
    $env = read_env_file($files['thresholds']);
    $present = array();
    foreach ($env as $key => $value) { $present[$key] = $value; }

    $sample = read_alerts($files['alerts'], 2);

    return array(
        'action'     => 'settings',
        'ok'         => true,
        'thresholds' => $limits,
        'env_found'  => count($present) > 0,
        'env_keys'   => $present,
        'hysteresis' => array(
            'samples' => $limits['HYSTERESIS_SAMPLES'],
            'margin'  => $limits['HYSTERESIS_MARGIN'],
        ),
        'runtime'    => array(
            'senses_seconds' => 5,
            'brain_seconds'  => 10,
            'guard_seconds'  => 10,
            'page_seconds'   => 5,
        ),
        'alerts_sample' => $sample,
        'sources'    => sources(),
        'missing'    => missing_files($files),
        'files'      => all_file_states($files),
        'server_time'=> date('Y-m-d H:i:s'),
    );
}

/* -------------------------------------------------------------------- router */

$action = isset($_GET['action']) ? strtolower(trim((string) $_GET['action'])) : 'live';
$limits = limits($FILES);

try {
    switch ($action) {
        case 'live':
            $response = action_live($FILES, $limits);
            break;
        case 'alerts':
            $count = isset($_GET['count']) ? (int) $_GET['count'] : 12;
            $response = action_alerts($FILES, $limits, max(1, min(200, $count)));
            break;
        case 'guard':
            $response = action_guard($FILES, $limits);
            break;
        case 'brain':
            $response = action_brain($FILES, $limits);
            break;
        case 'report':
            $minutes = isset($_GET['minutes']) ? (int) $_GET['minutes'] : 60;
            $response = action_report($FILES, $limits, $minutes);
            break;
        case 'achievements':
            $response = action_achievements($FILES, $limits);
            break;
        case 'settings':
            $response = action_settings($FILES, $limits);
            break;
        default:
            http_response_code(400);
            $response = array(
                'ok'      => false,
                'action'  => $action,
                'message' => 'Unknown action. Use live, alerts, guard, brain, report, achievements or settings.',
            );
    }
} catch (Throwable $error) {
    http_response_code(500);
    $response = array(
        'ok'      => false,
        'action'  => $action,
        'message' => 'The api could not read the project files: ' . $error->getMessage(),
    );
}

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
