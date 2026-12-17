<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/reward_tables.php';
require_once __DIR__ . '/community_rewards.php';

$failures = 0;
function assert_true($cond, string $label): void
{
    global $failures;
    if (!$cond) {
        $failures++;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

// 1. Drop count scaling
assert_true(community_event_drop_count(0) === 1, 'drop_count(0) === 1');
assert_true(community_event_drop_count(49) === 1, 'drop_count(49) === 1');
assert_true(community_event_drop_count(50) === 2, 'drop_count(50) === 2');
assert_true(community_event_drop_count(450) === 10, 'drop_count(450) === 10');
assert_true(community_event_drop_count(999) === 10, 'drop_count(999) === 10');

// 2. Photon Drop scaling
assert_true(community_event_photon_drop_reward(0, false) === 1, 'pd(0, false) === 1');
assert_true(community_event_photon_drop_reward(24, false) === 1, 'pd(24, false) === 1');
assert_true(community_event_photon_drop_reward(25, false) === 2, 'pd(25, false) === 2');
assert_true(community_event_photon_drop_reward(100, false) === 5, 'pd(100, false) === 5');
assert_true(community_event_photon_drop_reward(475, false) === 20, 'pd(475, false) === 20');
assert_true(community_event_photon_drop_reward(999, false) === 20, 'pd(999, false) === 20');
assert_true(community_event_photon_drop_reward(0, true) === 40, 'pd(0, true) === 40');
assert_true(community_event_photon_drop_reward(500, true) === 40, 'pd(500, true) === 40');

// 3. Pool matcher + every pool item resolves in BB item map
assert_true(community_event_is_winter_pool('Winter Solstice Loot Pool'), 'matches Winter Solstice Loot Pool');
assert_true(community_event_is_winter_pool('WINTER_SOLSTICE_LOOT'), 'matches WINTER_SOLSTICE_LOOT');
assert_true(!community_event_is_winter_pool('3x Random Rare Drops'), 'does not match 3x Random Rare Drops');

$bbMaps = get_bb_item_name_maps();
$pool = community_event_winter_solstice_pool();
assert_true(count($pool) === 23, 'winter pool has 23 items');
foreach ($pool as $name => $weight) {
    $hex = $bbMaps['name_to_hex'][strtolower($name)] ?? null;
    assert_true(is_string($hex) && strlen($hex) === 6 && ctype_xdigit($hex), "pool item resolves: $name");
    assert_true($weight > 0, "pool item weight > 0: $name");
}

// 4. Verify rolling 10 Winter drops returns 10 distinct entries with valid weapon payloads
$seen_weapon_bases = [];
for ($trial = 0; $trial < 20; $trial++) {
    $drops = community_event_roll_winter_drops(10);
    assert_true(count($drops) === 10, "trial $trial returns 10 drops");

    $distinct_keys = [];
    foreach ($drops as $entry) {
        if (ctype_xdigit($entry) && strlen($entry) === 32) {
            assert_true($entry === strtoupper($entry), "weapon payload uppercase: $entry");
            assert_true(substr($entry, 0, 2) === '00', "weapon payload starts with 00: $entry");
            assert_true(substr($entry, 8, 2) === '00', "weapon byte 4 stays 00: $entry");

            $base6 = substr($entry, 0, 6);
            $seen_weapon_bases[$base6] = true;
            $distinct_keys[$base6] = true;

            $area_attrs = 0;
            $hit_attrs = 0;
            for ($slot = 6; $slot <= 10; $slot += 2) {
                $attr_id = hexdec(substr($entry, $slot * 2, 2));
                $attr_val = hexdec(substr($entry, ($slot + 1) * 2, 2));
                if ($attr_id === 0) {
                    assert_true($attr_val === 0, "empty attr slot has 0 val: $entry");
                } elseif ($attr_id >= 1 && $attr_id <= 4) {
                    $area_attrs++;
                    assert_true($attr_val >= 15 && $attr_val <= 50 && ($attr_val % 5 === 0), "area attr in 15..50 step 5: $entry");
                } elseif ($attr_id === 5) {
                    $hit_attrs++;
                    assert_true($attr_val >= 15 && $attr_val <= 40 && ($attr_val % 5 === 0), "hit attr in 15..40 step 5: $entry");
                } else {
                    assert_true(false, "unexpected attr_id $attr_id in $entry");
                }
            }
            assert_true($area_attrs >= 1 && $area_attrs <= 2, "1-2 area attrs present: $entry");
            assert_true($hit_attrs <= 1, "at most 1 hit attr: $entry");
        } else {
            $hex = $bbMaps['name_to_hex'][strtolower($entry)] ?? null;
            assert_true(is_string($hex) && strlen($hex) === 6 && substr($hex, 0, 2) !== '00', "non-weapon item valid: $entry");
            $distinct_keys[$entry] = true;
        }
    }
    assert_true(count($distinct_keys) === 10, "trial $trial drops are distinct");
}
assert_true(count($seen_weapon_bases) >= 5, 'rolling sampled multiple distinct weapons');

// 5. Verify Top-3 choices and Photon Drop resolve in BB map
foreach (['Snow Queen', 'Parts of Egg Blaster', 'Christmas Present', 'Heart of Angel', 'Heart of Devil', 'Photon Drop'] as $bonus) {
    $hex = $bbMaps['name_to_hex'][strtolower($bonus)] ?? null;
    assert_true(is_string($hex) && strlen($hex) === 6 && ctype_xdigit($hex), "bonus/currency resolves: $bonus");
}

if ($failures > 0) {
    fwrite(STDERR, "TOTAL FAILURES: $failures\n");
    exit(1);
}

echo "ALL_TESTS_PASSED\n";
