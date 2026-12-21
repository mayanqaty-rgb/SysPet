<?php

header('Content-Type: application/json; charset=utf-8');

$csvFile = __DIR__ . '/../collector/data/senses.csv';

if (!file_exists($csvFile)) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'message' => 'Senses data file not found.'
    ]);
    exit;
}

$file = fopen($csvFile, 'r');

if ($file === false) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Could not open Senses data file.'
    ]);
    exit;
}

$header = fgetcsv($file);

$latestRow = null;
$moodHistory = [];
$previousMood = null;

while (($row = fgetcsv($file)) !== false) {

    if (count($row) < 20) {
        continue;
    }

    $latestRow = $row;

    $timestamp = $row[0] ?? '';
    $mood = trim($row[19] ?? '');

    if ($mood === '') {
        continue;
    }

    if ($mood !== $previousMood) {

        $moodHistory[] = [
            'timestamp' => $timestamp,
            'mood' => $mood
        ];

        $previousMood = $mood;
    }
}

fclose($file);

if ($latestRow === null) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'message' => 'No Senses readings available.'
    ]);
    exit;
}

$fields = [
    'timestamp',
    'hostname',
    'username',
    'cpu_usage_percent',
    'ram_total_kb',
    'ram_available_kb',
    'ram_used_percent',
    'disk_total_bytes',
    'disk_used_bytes',
    'disk_available_bytes',
    'disk_used_percent',
    'network_rx_bytes',
    'network_tx_bytes',
    'load_1min',
    'load_5min',
    'load_15min',
    'process_count',
    'high_cpu_processes',
    'uptime_seconds',
    'senses_mood',
    'swap_total_kb',
    'swap_used_kb',
    'swap_used_percent',
    'zombie_processes',
    'cpu_temperature_c',
    'active_network_interfaces'
];

$data = [];

foreach ($fields as $index => $field) {
    $data[$field] = $latestRow[$index] ?? null;
}

$data['mood_history'] = array_reverse(
    array_slice($moodHistory, -10)
);

// Live status of the other three parts, written by brain.sh, guard.sh and mood.sh.
$statusFile = __DIR__ . '/../state/status.json';
if (is_readable($statusFile)) {
    $status = json_decode(file_get_contents($statusFile), true);
    if (is_array($status)) {
        $data = array_merge($data, $status);
    }
}

// The mood changes the Face recorded, newest first.
$historyFile = __DIR__ . '/../state/mood-history.csv';
if (is_readable($historyFile)) {
    $changes = [];
    foreach (file($historyFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $parts = explode(',', $line, 2);
        if (count($parts) === 2) {
            $changes[] = ['timestamp' => $parts[0], 'mood' => $parts[1]];
        }
    }
    $data['mood_history'] = array_reverse(array_slice($changes, -10));
}
$data['success'] = true;

echo json_encode($data, JSON_PRETTY_PRINT);

?>
