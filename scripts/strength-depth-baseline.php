<?php

declare(strict_types=1);

use app\components\PitchZoneHelper;

require dirname(__DIR__) . '/components/PitchZoneHelper.php';

// SIP-0269 step 4, leg B ("rose realistiche"): an export mode, added alongside the existing
// step-1 baseline report rather than as a separate script — same DB connection, same
// fixture/formation-slot query pattern, only the per-slot SELECT grows (player skills/form/
// freshness/condition/foot, needed to rebuild a real strengthV2Slot in the Go calibration
// harness; the step-1 report only ever needed zone/player_id to count occupants).
//
// Usage: php scripts/strength-depth-baseline.php --export-rosters=PATH NAME=FIXTURE_ID:SIDE [...]
//   NAME is the key the Go harness's -home-roster/-away-roster will look up; SIDE is home|away.
$exportPath = null;
$exportArgs = [];
if (isset($argv[1]) && str_starts_with($argv[1], '--export-rosters=')) {
    $exportPath = substr($argv[1], strlen('--export-rosters='));
    $exportArgs = array_slice($argv, 2);
    if ($exportPath === '' || $exportArgs === []) {
        fwrite(STDERR, "Usage: php scripts/strength-depth-baseline.php --export-rosters=PATH NAME=FIXTURE_ID:SIDE [...]\n");
        exit(2);
    }
    $exportRequests = [];
    foreach ($exportArgs as $arg) {
        if (!preg_match('/^([A-Za-z0-9_-]+)=(\d+):(home|away)$/', $arg, $m)) {
            fwrite(STDERR, "Invalid export argument {$arg}; want NAME=FIXTURE_ID:SIDE\n");
            exit(2);
        }
        $exportRequests[] = ['name' => $m[1], 'fixture_id' => (int) $m[2], 'side' => $m[3]];
    }
}

$ids = $exportPath !== null
    ? array_values(array_unique(array_map(static fn(array $r): int => $r['fixture_id'], $exportRequests)))
    : array_slice($argv, 1);
if ($exportPath === null && ($ids === [] || array_filter($ids, static fn(string $id): bool => !ctype_digit($id) || (int) $id < 1) !== [])) {
    fwrite(STDERR, "Usage: php scripts/strength-depth-baseline.php FIXTURE_ID [FIXTURE_ID ...]\n");
    exit(2);
}
if ($exportPath === null) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
}

$host = getenv('DB_HOST');
$name = getenv('DB_NAME');
$user = getenv('DB_USER');
$password = getenv('DB_PASSWORD');
if (!$host || !$name || !$user || $password === false) {
    fwrite(STDERR, "DB_HOST, DB_NAME, DB_USER and DB_PASSWORD are required.\n");
    exit(2);
}

try {
    $db = new PDO(
        "mysql:host={$host};dbname={$name};charset=utf8mb4",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $db->exec('START TRANSACTION READ ONLY');

    $fixtureQuery = $db->prepare(<<<'SQL'
SELECT fx.id, fx.status, fx.home_score, fx.away_score, c.type AS competition_type,
       ht.name AS home_team, at.name AS away_team,
       ms.home_formation_id, ms.away_formation_id,
       ms.home_strength_profile, ms.away_strength_profile,
       ms.home_possession_ticks, ms.away_possession_ticks,
       hf.name AS home_module, af.name AS away_module,
       hf.is_snapshot AS home_is_snapshot, af.is_snapshot AS away_is_snapshot
FROM fixture fx
JOIN competition c ON c.id = fx.competition_id
JOIN team ht ON ht.id = fx.home_team_id
JOIN team at ON at.id = fx.away_team_id
JOIN match_state ms ON ms.fixture_id = fx.id
JOIN formation hf ON hf.id = ms.home_formation_id
JOIN formation af ON af.id = ms.away_formation_id
WHERE fx.id = ?
SQL);
    $slotQuery = $db->prepare(<<<'SQL'
SELECT zone, player_id FROM formation_slot
WHERE formation_id = ? AND player_id IS NOT NULL ORDER BY zone, player_id
SQL);
    $eventQuery = $db->prepare(<<<'SQL'
SELECT type, team_side, detail FROM match_event WHERE fixture_id = ? ORDER BY id
SQL);
    $rosterSlotQuery = $db->prepare(<<<'SQL'
SELECT fs.zone, p.position, p.foot, p.form, p.freshness, p.condition,
       p.skill_po, p.skill_df, p.skill_cn, p.skill_pa, p.skill_rg, p.skill_cr, p.skill_tc, p.skill_tr
FROM formation_slot fs
JOIN player p ON p.id = fs.player_id
WHERE fs.formation_id = ? AND fs.player_id IS NOT NULL ORDER BY fs.zone
SQL);

    if ($exportPath !== null) {
        $rosters = [];
        foreach ($exportRequests as $request) {
            $fixtureQuery->execute([$request['fixture_id']]);
            $row = $fixtureQuery->fetch();
            if (!$row) {
                throw new RuntimeException("Fixture {$request['fixture_id']} has no match state and formation snapshots.");
            }
            $formationId = (int) $row[$request['side'] . '_formation_id'];
            $rosterSlotQuery->execute([$formationId]);
            $slots = [];
            foreach ($rosterSlotQuery as $slotRow) {
                $zone = (int) $slotRow['zone'];
                if (!PitchZoneHelper::isOnPitch($zone)) {
                    continue;
                }
                $coords = PitchZoneHelper::coords($zone);
                $expectedRole = $coords['is_gk'] ? 'GK' : ($coords['row'] <= 4 ? 'DF' : ($coords['row'] >= 8 ? 'FW' : 'MF'));
                $slots[] = [
                    'player_role' => (string) $slotRow['position'],
                    'expected_role' => $expectedRole,
                    'lane' => strtoupper(PitchZoneHelper::laneCode($zone)),
                    'foot' => (string) ($slotRow['foot'] ?? ''),
                    'skills' => [
                        'po' => (float) $slotRow['skill_po'], 'df' => (float) $slotRow['skill_df'],
                        'cn' => (float) $slotRow['skill_cn'], 'pa' => (float) $slotRow['skill_pa'],
                        'rg' => (float) $slotRow['skill_rg'], 'cr' => (float) $slotRow['skill_cr'],
                        'tc' => (float) $slotRow['skill_tc'], 'tr' => (float) $slotRow['skill_tr'],
                    ],
                    'form' => (float) $slotRow['form'],
                    'freshness' => (float) $slotRow['freshness'],
                    'condition' => (float) $slotRow['condition'],
                ];
            }
            $rosters[$request['name']] = ['fixture_id' => $request['fixture_id'], 'slots' => $slots];
        }
        $db->commit();
        file_put_contents($exportPath, json_encode([
            'version' => '1.0.0',
            'rosters' => $rosters,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        fwrite(STDERR, 'Wrote ' . count($rosters) . " roster(s) to {$exportPath}\n");
        exit(0);
    }

    $fixtures = [];
    foreach ($ids as $id) {
        $fixtureQuery->execute([$id]);
        $row = $fixtureQuery->fetch();
        if (!$row) {
            throw new RuntimeException("Fixture {$id} has no match state and formation snapshots.");
        }

        $events = [];
        // SIP-0270 step 4: distinguish the three sources of lane information an event can carry,
        // instead of lumping them into one counter. `selected` is the only one SIP-0269 should
        // treat as a real tactical signal (`ambient` is cosmetic filler, see worker laneOrAmbient);
        // `legacy_side` is the pre-SIP-0270 PHP `detail.side` field (no selected/ambient concept of
        // its own - pickAttackSide() always rolls on real attack totals, so it is counted as a
        // tactical pick, just from a version of the contract that predates `attack_lane_source`).
        $laneBySource = [
            'selected' => ['l' => 0, 'c' => 0, 'r' => 0],
            'ambient' => ['l' => 0, 'c' => 0, 'r' => 0],
            'legacy_side' => ['l' => 0, 'c' => 0, 'r' => 0],
        ];
        $laneNone = 0;
        $ballPositionCount = 0;
        $detailBytesTotal = 0;
        $eventTotal = 0;
        $eventQuery->execute([$id]);
        foreach ($eventQuery as $event) {
            $type = (string) $event['type'];
            $events[$type] = ($events[$type] ?? 0) + 1;
            $eventTotal++;
            $rawDetail = (string) ($event['detail'] ?? '');
            $detailBytesTotal += strlen($rawDetail);
            $detail = json_decode($rawDetail, true);
            $lane = is_array($detail) ? strtolower((string) ($detail['attack_lane'] ?? '')) : '';
            $source = is_array($detail) ? (string) ($detail['attack_lane_source'] ?? '') : '';
            if ($lane !== '' && isset($laneBySource['selected'][$lane])) {
                $bucket = $source === 'ambient' ? 'ambient' : 'selected';
                $laneBySource[$bucket][$lane]++;
            } else {
                $legacySide = is_array($detail) ? strtoupper((string) ($detail['side'] ?? '')) : '';
                $legacyLane = ['L' => 'l', 'C' => 'c', 'R' => 'r'][$legacySide] ?? '';
                if ($legacyLane !== '') {
                    $laneBySource['legacy_side'][$legacyLane]++;
                } else {
                    $laneNone++;
                }
            }
            if (is_array($detail) && isset($detail['ball_position']) && is_numeric($detail['ball_position'])) {
                $ballPositionCount++;
            }
        }
        ksort($events);

        $sides = [];
        $possessionTotal = (int) $row['home_possession_ticks'] + (int) $row['away_possession_ticks'];
        foreach (['home', 'away'] as $side) {
            $profile = json_decode((string) $row[$side . '_strength_profile'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($profile) || !isset($profile['def'], $profile['mid'], $profile['att'], $profile['gk'])) {
                throw new RuntimeException("Fixture {$id} has no valid {$side} kickoff profile.");
            }
            $slotQuery->execute([(int) $row[$side . '_formation_id']]);
            $counts = ['GK' => 0, 'DF' => 0, 'MF' => 0, 'FW' => 0];
            $lanes = [];
            foreach (['DF', 'MF', 'FW'] as $role) {
                $lanes[$role] = ['l' => 0, 'c' => 0, 'r' => 0];
            }
            $playerIds = [];
            foreach ($slotQuery as $slot) {
                $zone = (int) $slot['zone'];
                if (!PitchZoneHelper::isOnPitch($zone)) {
                    continue;
                }
                $coords = PitchZoneHelper::coords($zone);
                $role = $coords['is_gk'] ? 'GK' : ($coords['row'] <= 4 ? 'DF' : ($coords['row'] >= 8 ? 'FW' : 'MF'));
                $counts[$role]++;
                if ($role !== 'GK') {
                    $lane = strtolower(PitchZoneHelper::laneCode($zone));
                    $lanes[$role][$lane]++;
                }
                $playerIds[] = (int) $slot['player_id'];
            }
            $ticks = (int) $row[$side . '_possession_ticks'];
            $sides[$side] = [
                'team' => (string) $row[$side . '_team'],
                'module' => (string) $row[$side . '_module'],
                'formation_id' => (int) $row[$side . '_formation_id'],
                'is_snapshot' => (bool) $row[$side . '_is_snapshot'],
                'slot_counts' => $counts,
                'lane_counts' => $lanes,
                'slot_total' => array_sum($counts),
                'unique_players' => count(array_unique($playerIds)),
                'profile_starters' => (int) ($profile['starters'] ?? 0),
                'profile_version' => (string) ($profile['version'] ?? ''),
                'quality_means' => [
                    'GK' => (float) $profile['gk'],
                    'DF' => (float) $profile['def']['overall'],
                    'MF' => (float) $profile['mid']['overall'],
                    'FW' => (float) $profile['att']['overall'],
                ],
                'lane_quality_means' => [
                    'DF' => laneValues($profile['def']),
                    'MF' => laneValues($profile['mid']),
                    'FW' => laneValues($profile['att']),
                ],
                'overall' => (float) ($profile['overall'] ?? 0),
                'possession_ticks' => $ticks,
                'possession_percent' => $possessionTotal > 0 ? round($ticks * 100 / $possessionTotal, 1) : null,
            ];
        }
        $personnelChanged = array_sum(array_intersect_key($events, array_flip(['substitution', 'red_card', 'injury']))) > 0;
        $selectedTotal = array_sum($laneBySource['selected']);
        $ambientTotal = array_sum($laneBySource['ambient']);
        $legacySideTotal = array_sum($laneBySource['legacy_side']);
        $fixtures[] = [
            'fixture_id' => $id,
            'competition_type' => (string) $row['competition_type'],
            'status' => (int) $row['status'],
            'score' => [(int) $row['home_score'], (int) $row['away_score']],
            'snapshot_xi_stable' => !$personnelChanged,
            'sides' => $sides,
            'events' => $events,
            'event_total' => $eventTotal,
            // SIP-0270 step 4: selected is the only bucket SIP-0269 duel/lane-frequency analysis
            // should use as a denominator; ambient and legacy_side are reported for visibility
            // but are not a tactical signal (ambient) or lack the selected/ambient distinction
            // entirely (legacy_side, pre-SIP-0270 PHP events).
            'lane_coverage' => [
                'selected' => $laneBySource['selected'],
                'selected_total' => $selectedTotal,
                'ambient' => $laneBySource['ambient'],
                'ambient_total' => $ambientTotal,
                'legacy_side' => $laneBySource['legacy_side'],
                'legacy_side_total' => $legacySideTotal,
                'none' => $laneNone,
                'percent_with_any_lane' => $eventTotal > 0
                    ? round(($selectedTotal + $ambientTotal + $legacySideTotal) * 100 / $eventTotal, 1)
                    : null,
            ],
            'ball_position_coverage' => [
                'with_value' => $ballPositionCount,
                'percent' => $eventTotal > 0 ? round($ballPositionCount * 100 / $eventTotal, 1) : null,
            ],
            'detail_json_bytes' => [
                'total' => $detailBytesTotal,
                'avg_per_event' => $eventTotal > 0 ? round($detailBytesTotal / $eventTotal, 1) : null,
            ],
        ];
    }
    $db->commit();

    echo json_encode([
        'contract_sha256' => hash_file('sha256', dirname(__DIR__) . '/resources/strength/strength-profile-v2.json'),
        'fixture_ids' => $ids,
        'fixtures' => $fixtures,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

/** @return array{l:float,c:float,r:float} */
function laneValues(array $profile): array
{
    return [
        'l' => (float) ($profile['l'] ?? 0),
        'c' => (float) ($profile['c'] ?? 0),
        'r' => (float) ($profile['r'] ?? 0),
    ];
}
