<?php
/**
 * Community Event reward helpers: drop/Photon Drop scaling and themed seasonal loot pools.
 */

/**
 * Returns the number of rare/event drops awarded for a player's contribution points.
 */
function community_event_drop_count(int $contribution): int
{
    return min(10, 1 + (int) floor(max(0, $contribution) / 50));
}

/**
 * Returns the Photon Drop currency payout for a player's contribution points.
 */
function community_event_photon_drop_reward(int $contribution, bool $is_top_3): int
{
    if ($is_top_3) {
        return 40;
    }
    return min(20, 1 + (int) floor(max(0, $contribution) / 25));
}

/**
 * Returns true if the event reward_item_string selects the Winter Solstice themed pool.
 */
function community_event_is_winter_pool(string $raw_reward): bool
{
    return stripos($raw_reward, 'Winter Solstice') !== false
        || stripos($raw_reward, 'WINTER_SOLSTICE_LOOT') !== false;
}

/**
 * Weighted Winter / Ice / Freeze & Holiday Gift loot pool (canonical BB item names).
 *
 * @return array<string, int>
 */
function community_event_winter_solstice_pool(): array
{
    return [
        // Winter / Ice / Freeze Gear
        'Ice Staff:Dagon' => 10,
        'Mace of Adaman' => 10,
        'Frozen Shooter' => 7,
        'Barta Merge' => 8,
        'Gibarta Merge' => 8,
        'Rabarta Merge' => 8,
        'Amplifier of Barta' => 8,
        'Amplifier of Gibarta' => 8,
        'Amplifier of Rabarta' => 8,
        'Cure/Freeze' => 9,
        'Freeze Barrier' => 8,

        // Gift / Novelty Weapons & Combos
        'Crazy Tune' => 8,
        "Akiko's Wok" => 8,
        "Wok of Akiko's Shop" => 7,
        'Toy Hammer' => 8,
        'Parts of Egg Blaster' => 6,
        'Harisen Battle Fan' => 8,
        "Marina's Bag" => 7,
        'Rabbit Wand' => 7,
        'Flower Cane' => 7,
        'Broom' => 7,
        'Samba Maracas' => 7,
        'Christmas Present' => 9,
    ];
}

/**
 * Rolls 1-2 area attributes (15-50% in 5% steps) and optional Hit% (45% chance, 15-40% in 5% steps)
 * while leaving byte 4 = 0x00 so rare weapons preserve their innate specials.
 */
function community_event_roll_winter_weapon_hex(string $base_hex): string
{
    if (!function_exists('build_pso_weapon')) {
        require_once __DIR__ . '/reward_tables.php';
    }

    $attr_steps = [15, 20, 25, 30, 35, 40, 45, 50];
    $hit_steps = [15, 20, 25, 30, 35, 40];

    $areas = ['native', 'abeast', 'machine', 'dark'];
    shuffle($areas);
    $num_areas = mt_rand(1, 2);

    $rolled = ['native' => 0, 'abeast' => 0, 'machine' => 0, 'dark' => 0];
    for ($i = 0; $i < $num_areas; $i++) {
        $rolled[$areas[$i]] = $attr_steps[array_rand($attr_steps)];
    }

    $hit = (mt_rand(1, 100) <= 45) ? $hit_steps[array_rand($hit_steps)] : 0;

    return build_pso_weapon(
        $base_hex,
        '',
        false,
        $rolled['native'],
        $rolled['abeast'],
        $rolled['machine'],
        $rolled['dark'],
        $hit
    );
}

/**
 * Draws $num_drops weighted items from the Winter Solstice loot pool (sampling without
 * replacement while items remain in the current cycle for variety).
 *
 * @return string[]
 */
function community_event_roll_winter_drops(int $num_drops): array
{
    if ($num_drops <= 0) {
        return [];
    }

    if (!function_exists('get_bb_item_name_maps')) {
        require_once __DIR__ . '/functions.php';
    }
    if (!function_exists('get_weighted_random') || !function_exists('build_pso_weapon')) {
        require_once __DIR__ . '/reward_tables.php';
    }

    $bbMaps = get_bb_item_name_maps();
    $full_pool = community_event_winter_solstice_pool();
    $remaining_pool = $full_pool;
    $drops = [];

    for ($i = 0; $i < $num_drops; $i++) {
        if (empty($remaining_pool)) {
            $remaining_pool = $full_pool;
        }
        $item_name = get_weighted_random($remaining_pool);
        unset($remaining_pool[$item_name]);

        $hex = $bbMaps['name_to_hex'][strtolower($item_name)] ?? '';
        if ($hex !== '' && substr($hex, 0, 2) === '00') {
            $drops[] = community_event_roll_winter_weapon_hex($hex);
        } else {
            $drops[] = $item_name;
        }
    }

    return $drops;
}
