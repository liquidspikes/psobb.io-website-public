<?php
/**
 * CLI self-test for Groundhog Day Freeze vs. Thaw community event trackers (FREEZE_ENEMIES & FIRE_HITS).
 *
 *   php api/test_groundhog_events.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

$tmp_db = sys_get_temp_dir() . '/groundhog_events_test_' . getmypid() . '.db';
@unlink($tmp_db);
putenv("DB_PATH=$tmp_db");
$_ENV['DB_PATH'] = $tmp_db;
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

define('CRON_COMMUNITY_LIB_ONLY', true);
require_once __DIR__ . '/cron_community.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);

$fails = 0;
$passes = 0;
function check_eq($actual, $expected, string $label): void
{
    global $fails, $passes;
    if ($actual === $expected) {
        $passes++;
    } else {
        $fails++;
        fwrite(STDERR, "FAIL [$label]: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n");
    }
}

$db = get_db(true);

// 1. Unit checks on delta & multiplier helpers
check_eq(community_counter_delta(10, null), 0, 'first sight yields zero delta');
check_eq(community_counter_delta(15, 10), 5, 'normal positive delta');
check_eq(community_counter_delta(10, 10), 0, 'unchanged counter yields zero');
check_eq(community_counter_delta(4, 15), 4, 'reconnect reset yields new reading');
check_eq(community_counter_delta(null, 5), 0, 'missing current reading yields zero');

check_eq(community_status_event_points(3, 'Normal'), 3, 'Normal 1x');
check_eq(community_status_event_points(3, 'Hard'), 6, 'Hard 2x');
check_eq(community_status_event_points(3, 'Very Hard'), 9, 'Very Hard 3x');
check_eq(community_status_event_points(3, 'Ultimate'), 12, 'Ultimate 4x');

// 2. End-to-end cron_community_process_clients test:
//    - First sight baseline (no points)
//    - Ultimate 4x co-op room shared participant points + account deduplication
//    - Separate solo Normal 1x contribution + reconnect reset on FREEZE_ENEMIES & FIRE_HITS
$db->exec("INSERT INTO community_events (id, title, description, goal_type, goal_target, target_amount, current_progress, reward_item_string, status) VALUES
    (101, 'Deep Freeze', 'Freeze enemies', 'FREEZE_ENEMIES', 'ALL_ENEMIES', 1000, 0, 'Photon Drop', 'active'),
    (102, 'Big Thaw', 'Hit enemies with fire', 'FIRE_HITS', 'ALL_ENEMIES', 1000, 0, 'Photon Drop', 'active')");

$active_events = [
    ['id' => 101, 'title' => 'Deep Freeze', 'goal_type' => 'FREEZE_ENEMIES', 'goal_target' => 'ALL_ENEMIES', 'target_amount' => 1000, 'current_progress' => 0],
    ['id' => 102, 'title' => 'Big Thaw', 'goal_type' => 'FIRE_HITS', 'goal_target' => 'ALL_ENEMIES', 'target_amount' => 1000, 'current_progress' => 0],
];

$lobbies = [
    ['ID' => 10, 'IsGame' => true, 'Episode' => 'Episode 1', 'Difficulty' => 'Ultimate'],
    ['ID' => 20, 'IsGame' => true, 'Episode' => 'Episode 2', 'Difficulty' => 'Normal'],
];

// Tick 1: first sight with pre-existing connection counts must not count
$clients_t1 = [
    ['Account' => ['AccountID' => 1], 'Name' => 'Frosty', 'EXP' => 1000, 'LobbyID' => 10, 'EnemyFreezeCount' => 5, 'EnemyFireHitCount' => 2],
    ['Account' => ['AccountID' => 2], 'Name' => 'Pyro',   'EXP' => 2000, 'LobbyID' => 10, 'EnemyFreezeCount' => 1, 'EnemyFireHitCount' => 7],
    ['Account' => ['AccountID' => 1], 'Name' => 'AltBox', 'EXP' => 3000, 'LobbyID' => 10, 'EnemyFreezeCount' => 0, 'EnemyFireHitCount' => 0],
];

$db->exec('BEGIN');
$player_states = cron_community_process_clients($db, $clients_t1, $lobbies, $active_events, []);
$db->exec('COMMIT');

check_eq($active_events[0]['current_progress'], 0, 't1 global freeze remains 0');
check_eq($active_events[1]['current_progress'], 0, 't1 global fire remains 0');

// Tick 2: Frosty +3 freezes (12 Ult pts), Pyro +2 freezes (8 Ult pts) and +4 fire hits (16 Ult pts),
// AltBox same AccountID=1 in Lobby 10 +1 fire hit (4 Ult pts).
// Global progress should be sum of own deltas: freeze = 12 + 8 = 20, fire = 16 + 4 = 20.
// Account 1 participant credit should get room totals ONCE (not twice for AltBox): freeze = 20, fire = 20.
// Account 2 participant credit should also get room totals: freeze = 20, fire = 20.
$clients_t2 = [
    ['Account' => ['AccountID' => 1], 'Name' => 'Frosty', 'EXP' => 1100, 'LobbyID' => 10, 'EnemyFreezeCount' => 8, 'EnemyFireHitCount' => 2],
    ['Account' => ['AccountID' => 2], 'Name' => 'Pyro',   'EXP' => 2100, 'LobbyID' => 10, 'EnemyFreezeCount' => 3, 'EnemyFireHitCount' => 11],
    ['Account' => ['AccountID' => 1], 'Name' => 'AltBox', 'EXP' => 3100, 'LobbyID' => 10, 'EnemyFreezeCount' => 0, 'EnemyFireHitCount' => 1],
];

$db->exec('BEGIN');
$player_states = cron_community_process_clients($db, $clients_t2, $lobbies, $active_events, $player_states);
$db->exec('COMMIT');

check_eq($active_events[0]['current_progress'], 20, 't2 global freeze Ult 4x');
check_eq($active_events[1]['current_progress'], 20, 't2 global fire Ult 4x');

$acc1_freeze = (int)$db->querySingle("SELECT contribution_count FROM community_event_participants WHERE event_id = 101 AND account_id = 1");
$acc2_freeze = (int)$db->querySingle("SELECT contribution_count FROM community_event_participants WHERE event_id = 101 AND account_id = 2");
$acc1_fire   = (int)$db->querySingle("SELECT contribution_count FROM community_event_participants WHERE event_id = 102 AND account_id = 1");
$acc2_fire   = (int)$db->querySingle("SELECT contribution_count FROM community_event_participants WHERE event_id = 102 AND account_id = 2");
check_eq($acc1_freeze, 20, 't2 acc1 deduped room freeze points');
check_eq($acc2_freeze, 20, 't2 acc2 room freeze points');
check_eq($acc1_fire, 20, 't2 acc1 deduped room fire points');
check_eq($acc2_fire, 20, 't2 acc2 room fire points');

// Tick 3: Pyro reconnects into Normal lobby 20 with counter reset (EnemyFreezeCount 3 -> 2, EnemyFireHitCount 11 -> 3)
$clients_t3 = [
    ['Account' => ['AccountID' => 2], 'Name' => 'Pyro', 'EXP' => 2200, 'LobbyID' => 20, 'EnemyFreezeCount' => 2, 'EnemyFireHitCount' => 3],
];

$db->exec('BEGIN');
$player_states = cron_community_process_clients($db, $clients_t3, $lobbies, $active_events, $player_states);
$db->exec('COMMIT');

check_eq($active_events[0]['current_progress'], 22, 't3 reconnect reset freeze Normal 1x');
check_eq($active_events[1]['current_progress'], 23, 't3 reconnect reset fire Normal 1x');

$db->close();
@unlink($tmp_db);

if ($fails > 0) {
    fwrite(STDERR, "FAILED: $fails failed, $passes passed\n");
    exit(1);
}
echo "ALL_TESTS_PASSED ($passes checks)\n";
