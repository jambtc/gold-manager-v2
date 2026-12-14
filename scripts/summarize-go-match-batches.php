#!/usr/bin/env php
<?php

declare(strict_types=1);

$path = $argv[1] ?? dirname(__DIR__) . '/.gm-calibration/go-match-calibration.jsonl';
if (!is_file($path)) {
    fwrite(STDERR, "Calibration history not found: {$path}\n");
    exit(1);
}

$groups = [];
$handle = fopen($path, 'rb');
if ($handle === false) {
    fwrite(STDERR, "Cannot open calibration history: {$path}\n");
    exit(1);
}

while (($line = fgets($handle)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    try {
        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fwrite(STDERR, "Skipping invalid JSONL row: {$exception->getMessage()}\n");
        continue;
    }
    if (!is_array($row) || !isset($row['config']['matches'])) {
        continue;
    }

    $config = $row['config'];
    unset($config['matches'], $config['seed']);
    ksort($config);
    $key = json_encode($config, JSON_THROW_ON_ERROR);
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'config' => $config,
            'runs' => 0,
            'matches' => 0,
            'goals' => 0,
            'home_wins' => 0,
            'draws' => 0,
            'away_wins' => 0,
            'nil_nil' => 0,
            'six_plus' => 0,
            'margin_five_plus' => 0,
            'max_goals' => 0,
            'lanes' => ['l' => 0, 'c' => 0, 'r' => 0],
        ];
    }

    $group =& $groups[$key];
    $group['runs']++;
    $group['matches'] += (int) $row['config']['matches'];
    $group['goals'] += (int) ($row['total_goals'] ?? 0);
    $group['home_wins'] += (int) ($row['home_wins'] ?? 0);
    $group['draws'] += (int) ($row['draws'] ?? 0);
    $group['away_wins'] += (int) ($row['away_wins'] ?? 0);
    $group['nil_nil'] += (int) ($row['nil_nil'] ?? 0);
    $group['six_plus'] += (int) ($row['six_plus'] ?? 0);
    $group['margin_five_plus'] += (int) ($row['margin_five_plus'] ?? 0);
    $group['max_goals'] = max($group['max_goals'], (int) ($row['max_goals'] ?? 0));
    foreach (['l', 'c', 'r'] as $lane) {
        $group['lanes'][$lane] += (int) ($row['lane_selections'][$lane] ?? 0);
    }
    unset($group);
}
fclose($handle);

if ($groups === []) {
    fwrite(STDERR, "No valid calibration records found.\n");
    exit(1);
}

foreach ($groups as $group) {
    $matches = max(1, (int) $group['matches']);
    $lanes = max(1, array_sum($group['lanes']));
    $config = $group['config'];
    printf(
        "threshold %.3f | strength %.1f/%.1f | effort %d/%d | runs %d | matches %d\n",
        (float) ($config['threshold'] ?? 0),
        (float) ($config['home_strength'] ?? 0),
        (float) ($config['away_strength'] ?? 0),
        (int) ($config['home_effort'] ?? 0),
        (int) ($config['away_effort'] ?? 0),
        (int) $group['runs'],
        $matches
    );
    printf(
        "  avg %.3f | 0-0 %.1f%% | draw %.1f%% | 6+ %.1f%% | margin 5+ %.1f%% | max %d\n",
        $group['goals'] / $matches,
        $group['nil_nil'] * 100 / $matches,
        $group['draws'] * 100 / $matches,
        $group['six_plus'] * 100 / $matches,
        $group['margin_five_plus'] * 100 / $matches,
        (int) $group['max_goals']
    );
    printf(
        "  H/D/A %.1f/%.1f/%.1f%% | lanes L/C/R %.1f/%.1f/%.1f%%\n",
        $group['home_wins'] * 100 / $matches,
        $group['draws'] * 100 / $matches,
        $group['away_wins'] * 100 / $matches,
        $group['lanes']['l'] * 100 / $lanes,
        $group['lanes']['c'] * 100 / $lanes,
        $group['lanes']['r'] * 100 / $lanes
    );
}
