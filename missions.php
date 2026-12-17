<?php
/**
 * PSOBB Website: Bounty Board & Community Missions
 * 
 * Renders the active Hunter's Guild personal bounties and the server-wide 
 * community events. Interacts with `redeem_bounty.php` and `abandon_bounty.php`
 * securely using CSRF-protected AJAX calls.
 */
require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/api/functions.php';
start_secure_session();

// Global page variables mapped before headers
$page_title = __('Hunters Guild - Bounty Board');
$current_page = 'missions';
include 'includes/header.php';
require_once 'api/db.php';
require_once __DIR__ . '/api/bounty_system.php';

$db = get_db();
$bounty_rework = bounty_rework_enabled();

/**
 * Bounty System Rework: tier badge, kind label and expiry line for a bounty card.
 */
function bounty_card_tags(array $b)
{
    if (empty($b['cadence'])) {
        if (!empty($b['expires_at']) && in_array($b['status'] ?? 'in_progress', ['queued', 'in_progress', 'rerolling'], true)) {
            return '<div class="bounty-tags" style="margin:4px 0 8px;"><span style="font-size:0.75rem; color:#ffaa00;">'
                . htmlspecialchars(__(bounty_expiry_text($b['expires_at']))) . '</span></div>';
        }
        return '';
    }
    $colors = ['common' => '#c8c8c8', 'uncommon' => '#1eff64', 'rare' => '#4da6ff', 'ultra' => '#c77dff', 'mythic' => '#ffcc33'];
    $col = $colors[$b['tier']] ?? '#c8c8c8';
    $html = '<span class="bounty-tier" style="display:inline-block; font-size:0.72rem; font-weight:bold; text-transform:uppercase; letter-spacing:0.05em; padding:2px 8px; border-radius:4px; border:1px solid ' . $col . '; color:' . $col . '; margin-right:6px;">'
        . htmlspecialchars(__(bounty_tier_label($b['tier']))) . '</span>'
        . '<span style="font-size:0.75rem; color:rgba(255,255,255,0.65); margin-right:6px;">' . htmlspecialchars(__(bounty_kind_label($b['pool'], $b['cadence']))) . '</span>';
    if (!empty($b['expires_at']) && in_array($b['status'] ?? 'in_progress', ['queued', 'in_progress', 'rerolling'], true)) {
        $html .= '<span style="font-size:0.75rem; color:#ffaa00;">' . htmlspecialchars(__(bounty_expiry_text($b['expires_at']))) . '</span>';
    } elseif (($b['pool'] ?? '') === 'contract' && in_array($b['status'] ?? 'in_progress', ['queued', 'in_progress'], true)) {
        $html .= '<span style="font-size:0.75rem; color:#ffcc33;">' . htmlspecialchars(__('Never expires')) . '</span>';
    }
    return '<div class="bounty-tags" style="margin:4px 0 8px;">' . $html . '</div>';
}

/**
 * Reward cell: before the claim, a rework bounty shows its item bases only (point 19).
 */
function bounty_card_reward(array $b)
{
    if (trim((string) ($b['reward_item_string'] ?? '')) === '') {
        // Waiting bounties: the reward comes from the area the objective sends the hunter to
        return '<span style="color:rgba(255,255,255,0.6);">' . __('Chosen when it starts, from the area it sends you to') . '</span>';
    }
    $html = renderRewardString($b['reward_item_string']);
    if (!empty($b['reward_spec']) && bounty_reward_has_hidden_stats(json_decode($b['reward_spec'], true))) {
        $html .= '<div style="font-size:0.72rem; color:rgba(255,255,255,0.5); margin-top:3px;">' . __('Attributes, hit, slots and bonuses are rolled when you claim.') . '</div>';
    }
    return $html;
}

// -------------------------------------------------------------------------
// 0. Fetch Pending Redemptions
// Fetches completed missions that have not yet had their rewards disbursed in-game.
// -------------------------------------------------------------------------
$pending_redemptions = [];
$account_id = $_SESSION['user']['account_id'] ?? 0;
if ($account_id) {
    if ($bounty_rework) {
        bounty_ensure_account_login_starters($db, (int) $account_id, $_SESSION['user']['username'] ?? null);
    }
    $pr_res = $db->prepare("SELECT pm.id as pm_id, pm.character_name, pm.status, m.title, m.description, m.goal_type, m.goal_target, m.reward_item_string, m.tier, m.cadence, m.pool, m.reward_spec
                            FROM player_missions pm 
                            JOIN missions m ON pm.mission_id = m.id 
                            WHERE pm.account_id = :accId AND pm.status = 'ready_to_redeem' 
                            ORDER BY (m.goal_type = 'HARDCORE_MENTOR' OR m.goal_type = 'DIVERSE_PARTY_BOSS') DESC, pm.id DESC");
    $pr_res->bindValue(':accId', $account_id, SQLITE3_INTEGER);
    $pr_exec = $pr_res->execute();
    while ($row = $pr_exec->fetchArray(SQLITE3_ASSOC)) {
        $pending_redemptions[] = $row;
    }
}

// -------------------------------------------------------------------------
// 1. Fetch Global Top 10 Leaderboard
// Ranks players on the frontend based on the total aggregate of all completed bounties.
// -------------------------------------------------------------------------
$leaderboard = [];
$lb_res = $db->query("SELECT COALESCE(u.display_name, 'Hunter #' || u.account_id) as hunter_name, COUNT(pm.id) as completions 
                      FROM player_missions pm 
                      JOIN users u ON pm.account_id = u.account_id 
                      WHERE pm.status = 'completed' 
                      GROUP BY u.account_id 
                      ORDER BY completions DESC 
                      LIMIT 3");
while ($row = $lb_res->fetchArray(SQLITE3_ASSOC)) {
    $leaderboard[] = $row;
}

// -------------------------------------------------------------------------
// 2. Fetch Global Active Bounties Feed
// Populates the live feed of in-progress bounties dynamically generated by Gemini.
// -------------------------------------------------------------------------
$active_bounties = [];
$ab_query = "SELECT pm.id as pm_id, m.id as mission_id, pm.account_id as bounty_account_id, COALESCE(u.display_name, 'Hunter #' || u.account_id) as hunter_name, pm.character_name, m.title, m.description, m.goal_type, m.goal_target, m.reward_item_string,
                    pm.status, pm.expires_at, pm.progress, pm.rerolled, m.tier, m.cadence, m.pool, m.reward_spec, m.meta
             FROM player_missions pm 
             JOIN missions m ON pm.mission_id = m.id 
             JOIN users u ON pm.account_id = u.account_id 
             WHERE pm.status IN ('in_progress', 'rerolling') ";

// With the Bounty System Rework a hunter can hold up to 17 active bounties per character, so the
// feed shows all of your own and, of everyone else's, only the 30 newest that other players can
// help with: team bounties (mentoring, diverse party), Battle Mode, Challenge Mode and contracts (whose
// helpers each get a share).
$feed_others_limit = $bounty_rework ? 30 : -1;
if ($bounty_rework) {
    $ab_others = $ab_query . "AND (m.goal_type IN ('MENTOR_BOSS', 'HARDCORE_MENTOR', 'DIVERSE_PARTY_BOSS', 'BATTLE_WINS', 'CHALLENGE_STAGES', 'BATTLE_RULE_WINS', 'CHALLENGE_RUN')
                                   OR m.pool IN ('battle', 'challenge', 'contract')) ";
} else {
    $ab_others = $ab_query;
}
if ($account_id) {
    $own = $db->prepare($ab_query . "AND u.account_id = :accId ORDER BY pm.id DESC");
    $own->bindValue(':accId', $account_id, SQLITE3_INTEGER);
    $own_res = $own->execute();
    while ($row = $own_res->fetchArray(SQLITE3_ASSOC)) {
        $active_bounties[] = $row;
    }
    $ab_stmt = $db->prepare($ab_others . "AND u.account_id != :accId ORDER BY pm.id DESC LIMIT $feed_others_limit");
    $ab_stmt->bindValue(':accId', $account_id, SQLITE3_INTEGER);
    $ab_res = $ab_stmt->execute();
} else {
    $ab_res = $db->query($ab_others . "ORDER BY pm.id DESC LIMIT $feed_others_limit");
}
while ($row = $ab_res->fetchArray(SQLITE3_ASSOC)) {
    $active_bounties[] = $row;
}

// -------------------------------------------------------------------------
// 2b. Bounty System Rework: your slots, and bounties waiting for a free slot ("Up next")
// -------------------------------------------------------------------------
$bounty_board = [];
$bounty_account_board = [];
$up_next = [];
if ($account_id && $bounty_rework) {
    $bounty_board = bounty_board_summary($db, $account_id);
    $bounty_account_board = bounty_account_board_summary($db, $account_id);
    $un = $db->prepare("SELECT pm.id as pm_id, pm.character_name, pm.status, pm.expires_at, m.tier, m.cadence, m.pool, m.reward_item_string, m.reward_spec
                        FROM player_missions pm JOIN missions m ON pm.mission_id = m.id
                        WHERE pm.account_id = :accId AND pm.status = 'queued'
                        ORDER BY pm.character_name, pm.earned_at, pm.id");
    $un->bindValue(':accId', $account_id, SQLITE3_INTEGER);
    $un_res = $un->execute();
    while ($row = $un_res->fetchArray(SQLITE3_ASSOC)) {
        $up_next[] = $row;
    }
}
$reroll_types = bounty_config()['reroll_goal_types'];
$bounty_cfg = bounty_config();

// -------------------------------------------------------------------------
// 3. Fetch Community Events (Active and Claimable) & User Contributions
// -------------------------------------------------------------------------
$active_community_events = [];
$claimable_community_events = [];

/**
 * Cache of the currently logged-in player's contribution statistics.
 * Mapped as: array(event_id => contribution_count)
 * Used to render personalized progress bars and dynamic reward tiers.
 */
$user_contributions = [];

if ($account_id) {
    // Retrieve the point telemetry for the active player across all community campaigns
    $uc_res = $db->prepare("SELECT event_id, contribution_count FROM community_event_participants WHERE account_id = :accId");
    $uc_res->bindValue(':accId', $account_id, SQLITE3_INTEGER);
    $uc_exec = $uc_res->execute();
    if ($uc_exec) {
        while ($uc_row = $uc_exec->fetchArray(SQLITE3_ASSOC)) {
            $user_contributions[$uc_row['event_id']] = $uc_row['contribution_count'];
        }
    }
}

// Get active events
$ce_res = $db->query("SELECT id, title, description, goal_type, goal_target, target_amount, current_progress, reward_item_string, top_3_reward_item_string
                      FROM community_events 
                      WHERE status = 'active'
                      ORDER BY id DESC");
$top_contributors = [];
while ($row = $ce_res->fetchArray(SQLITE3_ASSOC)) {
    $active_community_events[] = $row;
    
    // Fetch Top 3
    $top_stmt = $db->prepare("SELECT COALESCE(u.display_name, 'Hunter #' || u.account_id) as hunter_name, cep.contribution_count FROM community_event_participants cep JOIN users u ON cep.account_id = u.account_id WHERE cep.event_id = :eid ORDER BY cep.contribution_count DESC LIMIT 3");
    $top_stmt->bindValue(':eid', $row['id'], SQLITE3_INTEGER);
    $top_exec = $top_stmt->execute();
    while ($t_row = $top_exec->fetchArray(SQLITE3_ASSOC)) {
        $top_contributors[$row['id']][] = $t_row;
    }
}

// Get claimable events for the current user
if ($account_id) {
    $cc_res = $db->prepare("SELECT ce.id as event_id, ce.title, ce.description, ce.reward_item_string, ce.top_3_reward_item_string, cep.contribution_count
                            FROM community_events ce
                            JOIN community_event_participants cep ON ce.id = cep.event_id
                            WHERE ce.status = 'completed' AND cep.account_id = :accId AND cep.reward_claimed = 0");
    $cc_res->bindValue(':accId', $account_id, SQLITE3_INTEGER);
    $cc_exec = $cc_res->execute();
    while ($row = $cc_exec->fetchArray(SQLITE3_ASSOC)) {
        $top3_stmt = $db->prepare("SELECT account_id FROM community_event_participants WHERE event_id = :eid ORDER BY contribution_count DESC LIMIT 3");
        $top3_stmt->bindValue(':eid', $row['event_id'], SQLITE3_INTEGER);
        $top3_res = $top3_stmt->execute();
        $is_top_3 = false;
        while ($t3 = $top3_res->fetchArray(SQLITE3_ASSOC)) {
            if ($t3['account_id'] == $account_id) {
                $is_top_3 = true;
                break;
            }
        }
        $row['is_top_3'] = $is_top_3;
        $claimable_community_events[] = $row;
    }
}

?>

<link rel="stylesheet" href="css/missions.css">

<main class="container missions-wide">
    <section class="missions-hero animate-fade-in">
        <h1><?= __('Hunters Guild Active Roster') ?></h1>
        <p><?= __('The official Pioneer 2 Bounty Board. Complete unique, specially curated quests to earn meseta, rare items, and global recognition.') ?></p>
    </section>

    <!-- Global AJAX Redemption Alert Box -->
    <div id="redeem-status" class="alert-box success" style="display: none; margin-bottom: 2rem;"></div>

    <!-- Active Server Events (Community Campaigns) -->
    <?php if (!empty($active_community_events)): ?>
        <div class="dashboard-section accent-orange">
            <div class="section-header delay-1">
                <h2>🔥 <?= __('Active Server Events') ?></h2>
            </div>
            
            <?php
                $has_winter_solstice_event = false;
                foreach ($active_community_events as $active_ce) {
                    $ce_rw = (string)($active_ce['reward_item_string'] ?? '');
                    if (stripos($ce_rw, 'Winter Solstice') !== false || stripos($ce_rw, 'WINTER_SOLSTICE_LOOT') !== false) {
                        $has_winter_solstice_event = true;
                        break;
                    }
                }
            ?>
            <!-- Widescreen Event Reward Scaling Tier Chart Banner -->
            <div class="reward-scaling-banner">
                <div class="reward-scaling-intro">
                    <h3>🎁 <?= __('Event Reward Scaling') ?></h3>
                    <p><?= __('Server-wide community events feature dynamic item and Photon Drop reward scaling based on your personal contribution points:') ?></p>
                </div>
                <div class="reward-scaling-grid-container">
                    <div class="reward-scaling-grid">
                        <div class="reward-scaling-item">
                            <span class="reward-scaling-item-title"><?= __('Base Reward') ?></span>
                            <span class="reward-scaling-item-desc"><?= __('1x Event Rare Drop + 1 Photon Drop') ?></span>
                        </div>
                        <div class="reward-scaling-item">
                            <span class="reward-scaling-item-title"><?= __('Drop Escalation') ?></span>
                            <span class="reward-scaling-item-desc"><?= __('+1 Rare Drop per 50 pts & +1 Photon Drop per 25 pts') ?></span>
                        </div>
                        <div class="reward-scaling-item">
                            <span class="reward-scaling-item-title"><?= __('Ultimate Cap') ?></span>
                            <span class="reward-scaling-item-desc"><?= __('Capped at 10x Rare Drops (450+ pts) + 20 Photon Drops (475+ pts)') ?></span>
                        </div>
                        <div class="reward-scaling-item">
                            <span class="reward-scaling-item-title"><?= __('Leaderboard Bonus') ?></span>
                            <span class="reward-scaling-item-desc"><?= __('The Top 3 leaderboard champions receive 40 Photon Drops + a Top 3 Bonus Pick!') ?></span>
                        </div>
                    </div>
                    <div class="reward-scaling-note">
                        <?php if ($has_winter_solstice_event): ?>
                            * <?= __('Note: Winter Solstice drops roll from the curated Winter, Ice/Freeze & Holiday Gift pool with rolled weapon attributes and Hit%!') ?>
                        <?php else: ?>
                            * <?= __('Note: Random Rare drops are dynamically drawn fit for your character class and level at the moment of claiming!') ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <?php foreach ($active_community_events as $ce): ?>
                <?php 
                $pct = ($ce['current_progress'] / max(1, $ce['target_amount'])) * 100;
                if ($pct > 100) $pct = 100;
                ?>
                <div class="pso-hud-card-wide">
                    <div class="pso-hud-card-wide-grid">
                        
                        <!-- Column 1: Event Details & Progress -->
                        <div class="pso-hud-card-wide-col">
                            <span class="bounty-player" style="color: #ffaa00; font-weight:bold; letter-spacing:1px; text-transform:uppercase; margin-bottom: 0.4rem; display: block;"><?= __('Community Event') ?></span>
                            <h3 class="bounty-title" style="margin-bottom: 0.5rem;"><?= htmlspecialchars(__($ce['title'])) ?></h3>
                            
                            <?php 
                                $raw_ce_desc = trim((string)($ce['description'] ?? ''));
                                if ($raw_ce_desc !== '') {
                                    $bolded_desc = htmlspecialchars(__($raw_ce_desc));
                                } elseif ($ce['goal_target'] === 'DIGITAL_BLASPHEMY') {
                                    $bolded_desc = htmlspecialchars(__("Corrupted Pioneer 1 control units and VR combat simulations are escalating across three fronts. Principal Tyrell's office and the Lab request Hunter strikes against Vol Opt in the Mines (+1 pt), Gol Dragon in the VR Spaceship (+2 pts), or Shambertin beneath the Subterranean Desert (+3 pts), with difficulty bonuses (+1 Hard, +2 VHard, +3 Ult), for 3 level-fit rare drops!"));
                                } else {
                                    $bolded_desc = '';
                                }
                                $bolded_desc = (string) preg_replace_callback(
                                    '/\b(Gol Dragon|Dark Falz|Olga Flow|Gal Gryphon|De Rol Le|Barba Ray|Vol Opt|Shambertin|Dragon|Pioneer 2|Al Rappy|Pal Rappy|Love Rappy|Saint Rappy|Egg Rappy|Hallo Rappy|Del Rappy|Rare Rappies)\b/i',
                                    static fn($m) => '<strong>' . $m[1] . '</strong>',
                                    $bolded_desc
                                );
                                $highlight_phrases = [
                                    '3 level-fit rare drops' => '<strong style="color: #ffaa00;">3 level-fit rare drops</strong>',
                                    '3 random rare drops' => '<strong style="color: #ffaa00;">3 random rare drops</strong>',
                                    'difficulty bonuses' => '<strong>difficulty bonuses</strong>',
                                    'cooperate server-wide' => '<strong style="color: #ffaa00;">cooperate server-wide</strong>',
                                ];
                                foreach ($highlight_phrases as $word => $replacement) {
                                    $bolded_desc = str_ireplace($word, $replacement, $bolded_desc);
                                }
                                $display_desc = $bolded_desc;
                            ?>
                            <p class="bounty-desc" style="margin-bottom: 1rem; line-height: 1.5; color: rgba(224, 240, 255, 0.85);"><?= $display_desc ?></p>
                            
                            <div style="margin-top: auto;">
                                <div style="display:flex; justify-content:space-between; margin-bottom:5px; font-size:0.8rem; color:rgba(255,255,255,0.6);">
                                    <span><?= number_format($ce['current_progress']) ?> / <?= number_format($ce['target_amount']) ?></span>
                                    <span style="color:#ffaa00; font-weight:bold;"><?= floor($pct) ?>%</span>
                                </div>
                                <div class="pso-progress-container">
                                    <div class="pso-progress-bar" style="width: <?= $pct ?>%; --progress-start: #ffaa00; --progress-end: #ffea00; --progress-glow: rgba(255,170,0,0.45);"></div>
                                </div>
                            </div>
                        </div>

                        <!-- Column 2: Objectives & Event Rewards -->
                        <div class="pso-hud-card-wide-col">
                            <span class="bounty-player" style="color: #ffaa00; font-weight:bold; letter-spacing:1px; text-transform:uppercase; margin-bottom: 0.5rem; display: block;"><?= __('Operations Directive') ?></span>
                            
                            <div class="bounty-meta" style="display: flex; flex-direction: column; gap: 0.75rem; padding: 0.85rem;">
                                <?php if ($ce['goal_target'] === 'DIGITAL_BLASPHEMY'): ?>
                                    <!-- Tailored Objective Breakdown for Digital Blasphemy -->
                                    <div class="hud-objective-breakdown">
                                        <div class="hud-breakdown-section">
                                            <span class="hud-breakdown-header"><?= __('Target Boss Points') ?></span>
                                            <div class="hud-breakdown-badges">
                                                <div class="hud-badge-pill border-orange">
                                                    <span class="hud-pill-name"><?= __('Vol Opt (Ep1)') ?></span>
                                                    <span class="hud-pill-val color-orange">+5 <?= __('Pts') ?></span>
                                                </div>
                                                <div class="hud-badge-pill border-orange">
                                                    <span class="hud-pill-name"><?= __('Gol Dragon (Ep2)') ?></span>
                                                    <span class="hud-pill-val color-orange">+10 <?= __('Pts') ?></span>
                                                </div>
                                                <div class="hud-badge-pill border-orange">
                                                    <span class="hud-pill-name"><?= __('Shambertin (Ep4)') ?></span>
                                                    <span class="hud-pill-val color-orange">+15 <?= __('Pts') ?></span>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="hud-breakdown-section">
                                            <span class="hud-breakdown-header"><?= __('Difficulty Modifiers') ?></span>
                                            <div class="hud-breakdown-badges">
                                                <div class="hud-badge-pill border-cyan">
                                                    <span class="hud-pill-name"><?= __('Hard') ?></span>
                                                    <span class="hud-pill-val color-cyan">+2</span>
                                                </div>
                                                <div class="hud-badge-pill border-cyan">
                                                    <span class="hud-pill-name"><?= __('VHard') ?></span>
                                                    <span class="hud-pill-val color-cyan">+5</span>
                                                </div>
                                                <div class="hud-badge-pill border-cyan">
                                                    <span class="hud-pill-name"><?= __('Ultimate') ?></span>
                                                    <span class="hud-pill-val color-cyan">+10</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php elseif ($ce['goal_target'] === 'RARE_RAPPIES'): ?>
                                    <!-- Tailored Objective Breakdown for Rare Rappy Hunt -->
                                    <div class="hud-objective-breakdown">
                                        <div class="hud-breakdown-section">
                                            <span class="hud-breakdown-header"><?= __('Target Rare Rappies') ?></span>
                                            <div class="hud-breakdown-badges">
                                                <div class="hud-badge-pill border-orange">
                                                    <span class="hud-pill-name"><?= __('Al / Pal Rappy (Ep1)') ?></span>
                                                    <span class="hud-pill-val color-orange">+10 <?= __('Pts') ?></span>
                                                </div>
                                                <div class="hud-badge-pill border-orange">
                                                    <span class="hud-pill-name"><?= __('Love / Seasonal Rappy (Ep2)') ?></span>
                                                    <span class="hud-pill-val color-orange">+10 <?= __('Pts') ?></span>
                                                </div>
                                                <div class="hud-badge-pill border-orange">
                                                    <span class="hud-pill-name"><?= __('Del Rappy (Ep4)') ?></span>
                                                    <span class="hud-pill-val color-orange">+10 <?= __('Pts') ?></span>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="hud-breakdown-section">
                                            <span class="hud-breakdown-header"><?= __('Difficulty Modifiers') ?></span>
                                            <div class="hud-breakdown-badges">
                                                <div class="hud-badge-pill border-cyan">
                                                    <span class="hud-pill-name"><?= __('Hard') ?></span>
                                                    <span class="hud-pill-val color-cyan">+2</span>
                                                </div>
                                                <div class="hud-badge-pill border-cyan">
                                                    <span class="hud-pill-name"><?= __('VHard') ?></span>
                                                    <span class="hud-pill-val color-cyan">+5</span>
                                                </div>
                                                <div class="hud-badge-pill border-cyan">
                                                    <span class="hud-pill-name"><?= __('Ultimate') ?></span>
                                                    <span class="hud-pill-val color-cyan">+10</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <!-- Standard Objective Display -->
                                    <div class="bounty-meta-row" style="flex-direction: column; align-items: flex-start; gap: 4px;">
                                        <span class="bounty-meta-label"><?= __('Directive') ?></span>
                                        <span class="bounty-meta-val" style="color: #ffffff; text-align: left; max-width: 100%; font-size: 0.9rem;"><?= getClearObjective($ce['goal_type'], $ce['goal_target'], $ce['title'], $ce['description']) ?></span>
                                    </div>
                                <?php endif; ?>

                                <!-- Event Rewards and Bonuses Chips -->
                                <div style="display: flex; flex-direction: column; gap: 0.5rem; border-top: 1px dashed rgba(255,255,255,0.08); padding-top: 0.6rem; margin-top: 0.25rem;">
                                    <div class="bounty-meta-row" style="align-items: center;">
                                        <span class="bounty-meta-label"><?= __('Community Reward') ?></span>
                                        <span class="bounty-meta-val bounty-reward" style="font-size: 0.95rem;"><?= renderRewardString($ce['reward_item_string']) ?></span>
                                    </div>
                                    
                                    <?php if (!empty($ce['top_3_reward_item_string'])): ?>
                                        <div class="bounty-meta-row" style="flex-direction: column; align-items: flex-start; gap: 6px;">
                                            <span class="bounty-meta-label" style="color:#00ffcc; font-weight: 500;"><?= __('Top 3 Bonus Choice') ?></span>
                                            <div style="display: flex; flex-wrap: wrap; gap: 6px; width: 100%;">
                                                <?php 
                                                    $bonuses = explode('|', $ce['top_3_reward_item_string']);
                                                    foreach ($bonuses as $bonus): 
                                                        $bonus = trim($bonus);
                                                ?>
                                                    <span class="hud-reward-chip"><?= htmlspecialchars($bonus) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Column 3: Telemetry & Leaderboard -->
                        <div class="pso-hud-card-wide-col">
                            <span class="bounty-player" style="color: #ffaa00; font-weight:bold; letter-spacing:1px; text-transform:uppercase; margin-bottom: 0.5rem; display: block;"><?= __('Telemetry Readings') ?></span>
                            
                            <?php if (!empty($top_contributors[$ce['id']])): ?>
                            <div class="event-mini-leaderboard" style="margin-top: 0; padding-top: 0; border-top: none; margin-bottom: 0.75rem;">
                                <h4 style="margin-bottom: 0.5rem; font-size: 0.78rem;"><?= __('Current Top 3 Hunters') ?></h4>
                                <ul>
                                    <?php foreach ($top_contributors[$ce['id']] as $idx => $tc): ?>
                                    <li class="rank-sub-<?= ($idx+1) ?>">
                                        <span class="player-name"><?= ($idx+1) ?>. <?= htmlspecialchars($tc['hunter_name']) ?></span>
                                        <span class="score-val"><?= number_format($tc['contribution_count']) ?></span>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <?php endif; ?>

                            <!-- Personalized Reward Status Board -->
                            <?php if ($account_id): ?>
                                <?php 
                                $user_contrib = $user_contributions[$ce['id']] ?? 0;
                                $is_top_3 = false;
                                if (!empty($top_contributors[$ce['id']])) {
                                    foreach ($top_contributors[$ce['id']] as $tc) {
                                        if (isset($_SESSION['user']['username']) && $tc['hunter_name'] === $_SESSION['user']['username']) {
                                            $is_top_3 = true;
                                            break;
                                        }
                                    }
                                }
                                
                                $num_rares = 1 + floor($user_contrib / 50);
                                if ($num_rares > 10) $num_rares = 10;
                                
                                if ($is_top_3) {
                                    $meseta_val = 100000;
                                } else {
                                    $meseta_val = 5000 + (floor($user_contrib / 50) * 5000);
                                    if ($meseta_val > 50000) $meseta_val = 50000;
                                }
                                
                                $next_tier = (floor($user_contrib / 50) + 1) * 50;
                                $sub_pct = (($user_contrib % 50) / 50) * 100;
                                if ($user_contrib >= 450) {
                                    $sub_pct = 100;
                                    $next_tier = 450;
                                }
                                ?>
                                <div class="contribution-box" style="margin-top: auto; padding: 0.75rem; font-size: 0.78rem;">
                                    <h4 style="margin-bottom: 0.6rem; font-size: 0.85rem;">
                                        <span>📊 <?= __('Your Status') ?></span>
                                        <span class="contribution-badge" style="padding: 1px 6px; font-size: 0.72rem;"><?= number_format($user_contrib) ?> <?= __('pts') ?></span>
                                    </h4>
                                    
                                    <div class="contribution-readout" style="font-size: 0.78rem; margin-bottom: 10px; line-height: 1.45;">
                                        <strong><?= __('Current Tier:') ?></strong> <span style="color:#00ffcc; font-weight:bold;"><?= $num_rares ?>x <?= __('Rare Drop') ?><?= $num_rares > 1 ? 's' : '' ?></span> + <span style="color:#ffaa00; font-weight:bold;"><?= number_format($meseta_val) ?> <?= __('Meseta') ?></span>
                                        <?php if ($is_top_3): ?>
                                            <span style="display:block; margin-top:2px; color:#ffd700; font-weight:bold;">🏆 <?= __('Leaderboard Champion prize!') ?></span>
                                        <?php endif; ?>
                                    </div>
                                    
                                    <?php if ($user_contrib < 450): ?>
                                        <div class="contribution-milestone-text" style="font-size: 0.72rem; margin-bottom: 0.3rem;">
                                            <span><?= __('Next Tier (+1 Drop):') ?></span>
                                            <strong><?= ($user_contrib % 50) ?> / 50</strong>
                                        </div>
                                        <div class="pso-progress-container" style="height: 6px;">
                                            <div class="pso-progress-bar" style="width: <?= $sub_pct ?>%; --progress-start: #00ffcc; --progress-end: #00ffff; --progress-glow: rgba(0, 255, 204, 0.45);"></div>
                                        </div>
                                    <?php else: ?>
                                        <div style="font-size: 0.72rem; color: #00ffcc; font-weight:bold; display: flex; align-items: center; gap: 4px;">
                                            🌟 <?= __('MAX TIER REACHED!') ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="missions-container">
        
        <!-- Left Column: Bounties -->
        <div>
            <!-- Consolidated Guild Claim Center (Ready to Claim) -->
            <?php if (!empty($pending_redemptions) || !empty($claimable_community_events)): ?>
                <div class="guild-claim-center dashboard-section delay-1">
                    <div class="guild-claim-center-header">
                        <h3>🎁 <?= __('Guild Claim Center') ?></h3>
                    </div>
                    
                    <!-- Pending Personal Redemptions -->
                    <?php if (!empty($pending_redemptions)): ?>
                        <?php foreach ($pending_redemptions as $r): ?>
                            <?php 
                                $is_team = ($r['goal_type'] === 'HARDCORE_MENTOR' || $r['goal_type'] === 'DIVERSE_PARTY_BOSS');
                                $voucher_class = $is_team ? 'accent-purple' : 'accent-green';
                                $voucher_tag = $is_team ? __('Team Mission Complete!') : __('Mission Complete!');
                                if (($r['pool'] ?? '') === 'contract') {
                                    $voucher_tag = __('Contract Complete!');
                                } elseif (($r['pool'] ?? '') === 'share') {
                                    $voucher_class = 'accent-purple';
                                    $voucher_tag = __('Contract Share!');
                                }
                            ?>
                            <div class="reward-voucher <?= $voucher_class ?>">
                                <div class="voucher-left">
                                    <span class="voucher-tag"><?= $voucher_tag ?></span>
                                    <?= bounty_card_tags($r) ?>
                                    <h4 class="voucher-title"><?= htmlspecialchars($r['title']) ?></h4>
                                    <p class="voucher-desc"><?= htmlspecialchars($r['description']) ?></p>
                                    <span style="font-size: 0.75rem; color: rgba(255,255,255,0.4); margin-top: 4px; display: inline-block;">
                                        <?= __('Character:') ?> <strong><?= htmlspecialchars(__(bounty_display_character_name($r['character_name'] ?? null, $r['pool'] ?? null))) ?></strong>
                                    </span>
                                </div>
                                <div class="voucher-right">
                                    <div class="voucher-reward-box">
                                        <span class="voucher-reward-label"><?= __('Reward') ?></span>
                                        <span class="voucher-reward-val"><?= bounty_card_reward($r) ?></span>
                                    </div>
                                    <button onclick="redeemBounty(<?= $r['pm_id'] ?>, this)" class="dl-btn voucher-action-btn"><?= __('Claim Reward') ?></button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                        
                    <!-- Claimable Community Events -->
                    <?php if (!empty($claimable_community_events)): ?>
                        <?php foreach ($claimable_community_events as $ce): ?>
                            <div class="reward-voucher accent-orange">
                                <div class="voucher-left">
                                    <span class="voucher-tag"><?= __('Server Event Completed!') ?></span>
                                    <h4 class="voucher-title"><?= htmlspecialchars(__($ce['title'])) ?></h4>
                                    <p class="voucher-desc"><?= htmlspecialchars(__($ce['description'])) ?></p>
                                    
                                    <?php 
                                        if ($ce['is_top_3'] && !empty($ce['top_3_reward_item_string'])) {
                                            $choices = array_map('trim', explode('|', $ce['top_3_reward_item_string']));
                                            if (count($choices) > 1): 
                                    ?>
                                                <div style="margin-top: 10px; max-width: 320px;">
                                                    <label style="font-size: 0.72rem; color: #00ffcc; text-transform: uppercase; font-weight: bold; display: block; margin-bottom: 4px;"><?= __('Top 3 Bonus Selection') ?></label>
                                                    <select id="ce_bonus_choice_<?= $ce['event_id'] ?>" style="width:100%; padding:6px; background:rgba(0,0,0,0.8); border:1px solid #00ffcc; color:#00ffcc; border-radius:4px; font-size:0.8rem;">
                                                        <option value="">-- <?= __('Select Your Bonus Reward') ?> --</option>
                                                        <?php foreach($choices as $c): ?>
                                                            <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            <?php else: ?>
                                                <div style="margin-top: 6px; font-size: 0.78rem; color:#00ffcc;">
                                                    <strong>🏆 <?= __('Top 3 Bonus:') ?></strong> <?= renderRewardString($ce['top_3_reward_item_string']) ?>
                                                </div>
                                    <?php 
                                            endif; 
                                        } 
                                    ?>
                                </div>
                                <div class="voucher-right">
                                    <div class="voucher-reward-box">
                                        <span class="voucher-reward-label"><?= __('Your Contribution') ?> / <?= __('Reward') ?></span>
                                        <span class="voucher-reward-val" style="margin-bottom: 2px; color: rgba(255,255,255,0.7); font-size: 0.75rem;"><?= number_format($ce['contribution_count']) ?> pts</span>
                                        <span class="voucher-reward-val"><?= renderRewardString($ce['reward_item_string']) ?></span>
                                    </div>
                                    <button onclick="redeemCommunityEvent(<?= $ce['event_id'] ?>, this)" class="dl-btn voucher-action-btn"><?= __('Claim Reward') ?></button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Interactive Scripting Block -->
            <script>
            async function redeemBounty(pmId, btnEl) {
                btnEl.disabled = true;
                btnEl.textContent = '<?= __('Preparing...') ?>';

                const overlay = document.getElementById('drop-animation-overlay');
                const box = document.getElementById('drop-item-box');
                const thankYouText = document.getElementById('thank-you-text');
                const countdownEl = document.getElementById('countdown-text');
                const statusEl = document.getElementById('redeem-status');
                statusEl.style.display = 'none';

                // Always use default red box for rare bounty rewards
                box.className = 'drop-item-box'; 

                thankYouText.style.animation = 'none';
                thankYouText.style.opacity = '0';

                const newBox = box.cloneNode(true);
                box.parentNode.replaceChild(newBox, box);

                overlay.style.display = 'flex';

                let count = 3;
                countdownEl.textContent = count;
                countdownEl.style.display = 'block';

                const countdownInterval = setInterval(async () => {
                    count--;
                    if (count > 0) {
                        countdownEl.textContent = count;
                        countdownEl.style.transform = 'scale(1.5)';
                        setTimeout(() => countdownEl.style.transform = 'scale(1)', 100);
                    } else if (count === 0) {
                        countdownEl.style.transform = 'scale(1.5)';
                        countdownEl.textContent = "<?= __('DROPPING!') ?>";
                        
                        try {
                            const response = await fetch('/api/redeem_bounty.php', {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: { 
                                    'Content-Type': 'application/json',
                                    'X-CSRF-Token': window.getCSRFToken()
                                },
                                body: JSON.stringify({ player_mission_id: pmId })
                            });
                            const data = await response.json();
                            if (response.ok && data.success) {
                                countdownEl.style.display = 'none';
                                thankYouText.textContent = "<?= __('BOUNTY CLAIMED!') ?>";
                                thankYouText.style.animation = 'textDrop 1.5s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards';

                                createFireworks();

                                setTimeout(() => {
                                    overlay.style.display = 'none';
                                    statusEl.textContent = data.message + (data.reward ? ' ' + data.reward : '');
                                    statusEl.style.display = 'block';
                                    statusEl.className = 'alert-box success';
                                    statusEl.style.color = '#1eff64';
                                    statusEl.style.borderColor = '#1eff64';
                                    btnEl.textContent = '<?= __('Claimed!') ?>';
                                    btnEl.style.background = 'rgba(255,255,255,0.1)';
                                    btnEl.style.borderColor = 'rgba(255,255,255,0.2)';
                                    btnEl.style.color = 'rgba(255,255,255,0.5)';
                                    setTimeout(() => { window.location.reload(); }, 2000);
                                }, 4000);
                            } else {
                                throw new Error(data.error || 'Failed to claim reward.');
                            }
                        } catch(e) {
                            clearInterval(countdownInterval);
                            overlay.style.display = 'none';
                            statusEl.textContent = '<?= __('Connection error: ') ?>' + e.message;
                            statusEl.style.display = 'block';
                            statusEl.className = 'alert-box';
                            statusEl.style.color = '#ff4444';
                            statusEl.style.borderColor = '#ff4444';
                            statusEl.style.background = 'rgba(255, 68, 68, 0.1)';
                            btnEl.disabled = false;
                            btnEl.textContent = '<?= __('Claim Reward') ?>';
                        }
                        clearInterval(countdownInterval);
                    }
                }, 1000);
            }

            async function redeemCommunityEvent(eventId, btnEl) {
                btnEl.disabled = true;
                btnEl.textContent = '<?= __('Preparing...') ?>';

                const overlay = document.getElementById('drop-animation-overlay');
                const box = document.getElementById('drop-item-box');
                const thankYouText = document.getElementById('thank-you-text');
                const countdownEl = document.getElementById('countdown-text');
                const statusEl = document.getElementById('redeem-status');
                statusEl.style.display = 'none';

                box.className = 'drop-item-box'; 

                thankYouText.style.animation = 'none';
                thankYouText.style.opacity = '0';

                const newBox = box.cloneNode(true);
                box.parentNode.replaceChild(newBox, box);
                overlay.style.display = 'flex';

                let count = 3;
                countdownEl.textContent = count;
                countdownEl.style.display = 'block';

                const countdownInterval = setInterval(async () => {
                    count--;
                    if (count > 0) {
                        countdownEl.textContent = count;
                        countdownEl.style.transform = 'scale(1.5)';
                        setTimeout(() => countdownEl.style.transform = 'scale(1)', 100);
                    } else if (count === 0) {
                        countdownEl.style.transform = 'scale(1.5)';
                        countdownEl.textContent = "<?= __('DROPPING!') ?>";
                        
                        try {
                            let payload = { event_id: eventId };
                            const bonusSelect = document.getElementById('ce_bonus_choice_' + eventId);
                            if (bonusSelect) {
                                if (!bonusSelect.value) {
                                    throw new Error('<?= __('Please select your Top 3 Bonus Reward first!') ?>');
                                }
                                payload.bonus_choice = bonusSelect.value;
                            }

                            const response = await fetch('/api/redeem_community.php', {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: { 
                                    'Content-Type': 'application/json',
                                    'X-CSRF-Token': window.getCSRFToken()
                                },
                                body: JSON.stringify(payload)
                            });
                            const data = await response.json();
                            if (response.ok && data.success) {
                                countdownEl.style.display = 'none';
                                thankYouText.textContent = "<?= __('REWARD CLAIMED!') ?>";
                                thankYouText.style.animation = 'textDrop 1.5s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards';

                                createFireworks();

                                setTimeout(() => {
                                    overlay.style.display = 'none';
                                    statusEl.textContent = data.message;
                                    statusEl.style.display = 'block';
                                    statusEl.className = 'alert-box success';
                                    statusEl.style.color = '#1eff64';
                                    btnEl.textContent = '<?= __('Claimed!') ?>';
                                    btnEl.style.background = 'rgba(255,255,255,0.1)';
                                    btnEl.style.color = 'rgba(255,255,255,0.5)';
                                    btnEl.style.borderColor = 'rgba(255,255,255,0.2)';
                                    setTimeout(() => { window.location.reload(); }, 2000);
                                }, 4000);
                            } else {
                                throw new Error(data.error || 'Failed to claim reward.');
                            }
                        } catch(e) {
                            clearInterval(countdownInterval);
                            overlay.style.display = 'none';
                            statusEl.textContent = '<?= __('Connection error: ') ?>' + e.message;
                            statusEl.style.display = 'block';
                            statusEl.className = 'alert-box';
                            statusEl.style.color = '#ff4444';
                            statusEl.style.background = 'rgba(255, 68, 68, 0.1)';
                            btnEl.disabled = false;
                            btnEl.textContent = '<?= __('Claim Community Reward') ?>';
                        }
                        clearInterval(countdownInterval);
                    }
                }, 1000);
            }

            async function rerollBounty(pmId, btnEl) {
                if (!confirm("<?= __('Reroll this bounty? It keeps its tier and reward and gets a new objective the next time this character is online. Each bounty can be rerolled once.') ?>")) return;
                btnEl.disabled = true;
                btnEl.textContent = '<?= __('Rerolling...') ?>';
                try {
                    const response = await fetch('/api/reroll_bounty.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': window.getCSRFToken()
                        },
                        body: JSON.stringify({ player_mission_id: pmId })
                    });
                    const data = await response.json();
                    if (response.ok && data.success) {
                        btnEl.textContent = '<?= __('Rerolling') ?>';
                        setTimeout(() => { window.location.reload(); }, 1000);
                    } else {
                        throw new Error(data.error || '<?= __('Failed to reroll bounty.') ?>');
                    }
                } catch(e) {
                    alert('<?= addslashes(__('Error: ')) ?>' + e.message);
                    btnEl.disabled = false;
                    btnEl.textContent = '<?= __('Reroll (free, once)') ?>';
                }
            }

            async function abandonBounty(pmId, btnEl) {
                if (!confirm("<?= __('Are you sure you want to abandon this quest? It will be removed from your active bounties completely.') ?>")) return;

                btnEl.disabled = true;
                btnEl.textContent = '<?= __('Abandoning...') ?>';

                try {
                    const response = await fetch('/api/abandon_bounty.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': window.getCSRFToken()
                        },
                        body: JSON.stringify({ player_mission_id: pmId })
                    });
                    const data = await response.json();
                    if (response.ok && data.success) {
                        btnEl.textContent = '<?= __('Abandoned') ?>';
                        btnEl.style.background = 'rgba(255,255,255,0.1)';
                        btnEl.style.color = '#fff';
                        btnEl.style.borderColor = '#aaa';
                        setTimeout(() => { window.location.reload(); }, 1000);
                    } else {
                        throw new Error(data.error || '<?= __('Failed to abandon quest.') ?>');
                    }
                } catch(e) {
                    alert('<?= addslashes(__('Error: ')) ?>' + e.message);
                    btnEl.disabled = false;
                    btnEl.textContent = '<?= __('Abandon Quest') ?>';
                }
            }
            </script>



            <!-- Active Personal Bounties -->
            <div class="dashboard-section accent-cyan">
                <div class="section-header delay-1">
                    <h2>⚔️ <?= __('Active Personal Bounties') ?></h2>
                </div>
                <?php if ($bounty_rework): ?>
                    <p style="font-size: 0.8rem; color: rgba(255,255,255,0.55); margin: -0.5rem 0 1rem;"><?= __('Your own bounties, plus other hunters\' bounties you can help with: team bounties, Battle Mode, Challenge Mode and contracts.') ?></p>
                <?php endif; ?>
                
                <?php
                    $battle_acc = bounty_pool_scope('battle') === 'account';
                    $chal_acc = bounty_pool_scope('challenge') === 'account';
                ?>
                <?php if (!empty($bounty_board) || (($battle_acc || $chal_acc) && !empty($bounty_account_board['has_any']))): ?>
                    <div class="pso-hud-card" style="margin-bottom: 1.25rem; padding: 1rem 1.25rem;">
                        <h3 style="margin: 0 0 0.6rem; font-size: 1rem; color: var(--pso-blue);"><?= __('Your Bounty Slots') ?></h3>
                        <?php if ($battle_acc || $chal_acc): ?>
                            <?php
                                $p = $bounty_cfg['pools'];
                                $acc_cells = [];
                                if ($battle_acc) {
                                    $bt = $bounty_account_board['battle'] ?? [0, 0, 0];
                                    $acc_cells[] = [__('Battle Mode'), __('%d/%d active', $bt[0], $p['battle']['daily']['active']) . (!empty($bt[2]) ? ' · ' . __('%d up next', $bt[2]) : ''), __('earned %d/%d today', $bt[1], $p['battle']['daily']['cap'])];
                                }
                                if ($chal_acc) {
                                    $ch = $bounty_account_board['challenge'] ?? [0, 0, 0];
                                    $acc_cells[] = [__('Challenge Mode'), __('%d/%d active', $ch[0], $p['challenge']['weekly']['active']) . (!empty($ch[2]) ? ' · ' . __('%d up next', $ch[2]) : ''), __('earned %d/%d this week', $ch[1], $p['challenge']['weekly']['cap'])];
                                }
                            ?>
                            <div style="margin-bottom: 0.75rem;">
                                <strong style="color: #00ffcc; font-size: 0.85rem;"><?= __('Account Wide') ?></strong>
                                <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px;">
                                    <?php foreach ($acc_cells as $cell): ?>
                                        <div style="flex: 1 1 110px; border: 1px solid rgba(0,255,204,0.22); border-radius: 6px; padding: 5px 8px; font-size: 0.74rem; line-height: 1.45;">
                                            <div style="color: var(--pso-blue); font-weight: bold;"><?= htmlspecialchars($cell[0]) ?></div>
                                            <div style="color: #fff;"><?= htmlspecialchars($cell[1]) ?></div>
                                            <div style="color: rgba(255,255,255,0.55);"><?= htmlspecialchars($cell[2]) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php foreach ($bounty_board as $char_name => $s): ?>
                            <?php
                                $p = $bounty_cfg['pools'];
                                // [label, active line, earned/held line]
                                $cells = [
                                    [__('Daily'), __('%d/%d active', $s['daily'][0], $p['standard']['daily']['active']) . ($s['daily'][1] ? ' · ' . __('%d up next', $s['daily'][1]) : ''), __('earned %d/%d today', $s['daily'][2], $p['standard']['daily']['free_cap'])],
                                    [__('Weekly'), __('%d/%d active', $s['weekly'][0], $p['standard']['weekly']['active']) . ($s['weekly'][1] ? ' · ' . __('%d up next', $s['weekly'][1]) : ''), __('earned %d/%d this week', $s['weekly'][2], $p['standard']['weekly']['free_cap'])],
                                    [__('Drops'), __('%d/%d active', $s['drop'][0], $p['drop']['active']), __('%d/%d held', $s['drop'][1], $p['drop']['held_max'])],
                                ];
                                if (!$battle_acc) {
                                    $cells[] = [__('Battle Mode'), __('%d/%d active', $s['battle'][0], $p['battle']['daily']['active']), __('earned %d/%d today', $s['battle'][1], $p['battle']['daily']['cap'])];
                                }
                                if (!$chal_acc) {
                                    $cells[] = [__('Challenge Mode'), __('%d/%d active', $s['challenge'][0], $p['challenge']['weekly']['active']), __('earned %d/%d this week', $s['challenge'][1], $p['challenge']['weekly']['cap'])];
                                }
                                $cells[] = [__('Contracts'), __('%d/%d held', $s['contract'][0], $p['contract']['held_max'] ?? 3), __('never expire')];
                            ?>
                            <div style="margin-bottom: 0.75rem;">
                                <strong style="color: #ffaa00; font-size: 0.85rem;"><?= htmlspecialchars($char_name) ?></strong>
                                <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px;">
                                    <?php foreach ($cells as $cell): ?>
                                        <div style="flex: 1 1 110px; border: 1px solid rgba(255,255,255,0.12); border-radius: 6px; padding: 5px 8px; font-size: 0.74rem; line-height: 1.45;">
                                            <div style="color: var(--pso-blue); font-weight: bold;"><?= htmlspecialchars($cell[0]) ?></div>
                                            <div style="color: #fff;"><?= htmlspecialchars($cell[1]) ?></div>
                                            <div style="color: rgba(255,255,255,0.55);"><?= htmlspecialchars($cell[2]) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!empty($up_next)): ?>
                            <h4 style="margin: 0.8rem 0 0.4rem; font-size: 0.9rem; color: rgba(255,255,255,0.85);"><?= __('Up next') ?></h4>
                            <p style="font-size: 0.75rem; color: rgba(255,255,255,0.5); margin: 0 0 0.5rem;"><?= __('These start by themselves, oldest first, as soon as a slot of their kind frees up. The objective, story and reward are set then.') ?></p>
                            <?php foreach ($up_next as $q): ?>
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; padding: 6px 0; border-top: 1px solid rgba(255,255,255,0.08);">
                                    <div style="font-size: 0.8rem;">
                                        <?= bounty_card_tags($q) ?>
                                        <span style="color: rgba(255,255,255,0.6);"><?= htmlspecialchars(__(bounty_display_character_name($q['character_name'] ?? null, $q['pool'] ?? null))) ?> · <?= __('Reward') ?>:</span> <?= bounty_card_reward($q) ?>
                                    </div>
                                    <button onclick="abandonBounty(<?= $q['pm_id'] ?>, this)" class="dl-btn danger-btn" style="font-size: 0.75rem; padding: 4px 10px; white-space: nowrap;"><?= __('Discard') ?></button>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (empty($active_bounties)): ?>
                    <div class="pso-hud-card" style="text-align: center; padding: 3rem;">
                        <h3 style="color: rgba(255,255,255,0.4);"><?= __('No active bounties at the moment. Check back soon!') ?></h3>
                    </div>
                <?php else: ?>
                    <div class="bounty-grid delay-2">
                        <?php foreach ($active_bounties as $b): ?>
                            <?php 
                                $is_mine = (isset($_SESSION['user']) && $b['bounty_account_id'] == $_SESSION['user']['account_id']); 
                                $is_contract = (($b['pool'] ?? '') === 'contract');
                                $is_team = ($b['goal_type'] === 'HARDCORE_MENTOR' || $b['goal_type'] === 'DIVERSE_PARTY_BOSS' || $is_contract);
                                
                                $card_class = 'pso-hud-card';
                                if ($is_team) {
                                    $card_class .= ' accent-purple';
                                } elseif ($is_mine) {
                                    $card_class .= ' accent-orange';
                                } else {
                                    $card_class .= ' accent-cyan';
                                }
                            ?>
                            <div class="<?= $card_class ?>">
                                <div class="bounty-header">
                                    <span class="bounty-player" <?= ($is_mine && !$is_team) ? 'style="color:#ffaa00; font-weight:bold;"' : '' ?>>
                                        <?= __('Hunter: ') ?><?= htmlspecialchars($b['hunter_name']) ?> 
                                        <span style="font-weight:normal; font-size:0.8em; opacity:0.6;">(<?= htmlspecialchars(__(bounty_display_character_name($b['character_name'] ?? null, $b['pool'] ?? null))) ?>)</span> 
                                        <?= $is_mine ? '(You)' : '' ?>
                                    </span>
                                    <?php if ($is_contract): ?>
                                        <span class="bounty-status" style="background: rgba(255, 204, 51, 0.12); color: #ffcc33; border: 1px solid rgba(255, 204, 51, 0.35);"><?= __('Contract') ?></span>
                                    <?php elseif ($is_team): ?>
                                        <span class="bounty-status" style="background: rgba(199, 125, 255, 0.12); color: #e0aaff; border: 1px solid rgba(199, 125, 255, 0.3);"><?= __('Team Bounty') ?></span>
                                    <?php else: ?>
                                        <span class="bounty-status"><?= __('Personal Bounty') ?></span>
                                    <?php endif; ?>
                                </div>
                                <?= bounty_card_tags($b) ?>
                                <?php if (($b['status'] ?? '') === 'rerolling'): ?>
                                    <h3 class="bounty-title" style="opacity: 0.6;"><?= __('Rerolling...') ?></h3>
                                    <p class="bounty-desc"><?= __('A new objective and story arrive the next time this character is online. The tier and reward stay the same.') ?></p>
                                <?php else: ?>
                                <h3 class="bounty-title"><?= htmlspecialchars($b['title']) ?></h3>
                                <p class="bounty-desc"><?= htmlspecialchars($b['description']) ?></p>
                                <?php endif; ?>
                                <div class="bounty-meta">
                                    <div class="bounty-meta-row">
                                        <span class="bounty-meta-label"><?= __('Directive') ?></span>
                                        <span class="bounty-meta-val" style="color: #ffffff;"><?= ($b['status'] ?? '') === 'rerolling' ? '—' : getClearObjective($b['goal_type'], $b['goal_target'], $b['title'], $b['description'], bounty_meta_min_difficulty($b['meta'] ?? null)) ?></span>
                                    </div>
                                    <?php $prog = in_array($b['goal_type'], BOUNTY_PROGRESS_GOALS, true) ? bounty_progress_text($b['goal_type'], $b['goal_target'], $b['progress'] ?? '') : ''; ?>
                                    <?php if ($prog !== ''): ?>
                                    <div class="bounty-meta-row">
                                        <span class="bounty-meta-label"><?= __('Progress') ?></span>
                                        <span class="bounty-meta-val" style="color: #1eff64;"><?= htmlspecialchars($prog) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <div class="bounty-meta-row">
                                        <span class="bounty-meta-label"><?= __('Reward') ?></span>
                                        <span class="bounty-meta-val bounty-reward"><?= bounty_card_reward($b) ?></span>
                                    </div>
                                </div>
                                <?php if ($is_mine): ?>
                                    <div style="margin-top: 1.25rem; display: flex; flex-direction: column; gap: 0.5rem; width: 100%;">
                                        <?php if ($is_team): ?>
                                            <a href="lfg.php?bounty_id=<?= $b['mission_id'] ?>" class="dl-btn" style="display: block; text-align: center; width: 100%; font-size: 0.95rem; font-weight: bold; padding: 10px; box-sizing: border-box; text-decoration: none; background: rgba(0, 255, 255, 0.15); border-color: #00ffff; color: #00ffff;"><i class="fas fa-bullhorn"></i> <?= __('Post to LFG') ?></a>
                                        <?php endif; ?>
                                        <?php if (!empty($b['cadence']) && ($b['status'] ?? '') === 'in_progress' && in_array($b['goal_type'], $reroll_types, true) && (int) $b['rerolled'] === 0): ?>
                                            <button onclick="rerollBounty(<?= $b['pm_id'] ?>, this)" class="dl-btn" style="width: 100%; font-size: 0.95rem; font-weight: bold; padding: 10px;"><?= __('Reroll (free, once)') ?></button>
                                        <?php endif; ?>
                                        <?php if (($b['status'] ?? '') === 'in_progress'): ?>
                                        <button onclick="abandonBounty(<?= $b['pm_id'] ?>, this)" class="dl-btn danger-btn" style="width: 100%; font-size: 0.95rem; font-weight: bold; padding: 10px;"><?= __('Abandon Quest') ?></button>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Right Column: Leaderboard -->
        <aside class="sidebar delay-3">
            <!-- Instructions Widget -->
            <div class="leaderboard-widget">
                <h3 style="border-bottom-color: var(--pso-blue); color: var(--pso-blue);"><?= __('How to Play') ?></h3>
                <p>
                    <?= __('The Game Master automatically generates specially curated bounties tailored specifically to your character\'s stats and classes.') ?>
                    <br><br>
                    <?php if ($bounty_rework): ?>
                        <?= __('Each character has 3 daily and 3 weekly bounty slots. Playing earns new bounties, up to 5 dailies a day and 10 weeklies a week; finishing one earns another. Bounties earned while your slots are full wait under Up next and start as soon as a slot frees.') ?>
                        <br><br>
                        <?= __('Bosses and rare enemies can drop extra bounties into 5 separate drop slots (10 held at most). Ultra Rare drops need a party of 2 or more; Mythic Rare drops only come when you play alone. Battle Mode earns up to 3 dailies and Challenge Mode up to 3 weeklies, shared per account.') ?>
                        <br><br>
                        <?= __('A quarter of Ultra Rare and Mythic Rare drops come as contracts: a full run of the episode they dropped in (with a mixed party, carrying newer hunters, or against the clock) or a hunt for a rare creature such as Kondrieu. You can hold 3 contracts; they never expire, and abandoning one is free. When you finish one, everyone else in your game gets a reward one tier lower, picked for them.') ?>
                        <br><br>
                        <?= __('Tiers run Common, Uncommon, Rare, Ultra Rare and Mythic Rare, and the higher the tier, the harder the job: Common dailies are errands, Uncommon ones a boss or a timed floor, Rare ones a boss under time or with a team, and Uncommon and Rare ones count only on the difficulty they name. Unfinished bounties expire at the daily or weekly reset; finished ones wait in the Claim Center. Team bounties can be rerolled once for free. Reward stats stay hidden until you claim.') ?>
                        <br><br>
                        <?= __('Rewards come from the drops of the area a bounty sends you to, at least 10 times as often as a kill would drop them for your Section ID. Weapons get at most two attributes, matched to that area\'s enemies, plus hit. Bounties may also pay Photon Drops, and Ultra Rare and Mythic Rare bounties may pay a Photon Sphere (never more than one).') ?>
                        <br><br>
                        <?= __('Challenge Mode bounties name a stage and a pace (S pace is the stage\'s share of the S-rank time). Ultra Rare ones span several stages and Mythic Rare ones are full runs, which pay some of the rarest drops in the game plus guaranteed Photon Spheres (2 for Episode 1, 1 for Episode 2). Battle Mode bounties name the rule set to win under (1–5 wins across Common to Mythic Rare). Both Battle Mode and Challenge Mode bounties are shared per account, ignore character level, always reward Photon Drops, and scale rewards with course/match length and rank pace (beating S-rank speed boosts claim stat rolls).') ?>
                    <?php else: ?>
                    <?= __('Missions are automatically assigned to your characters as you play! You can hold up to 3 active bounties per character at a time. Check back regularly or log into the game to receive your next assignment from the Hunter\'s Guild!') ?>
                    <?php endif; ?>
                </p>
            </div>



            <!-- Global Top Leaderboard -->
            <div class="leaderboard-widget">
                <h3><?= __('Top Hunters') ?></h3>
                <?php if (empty($leaderboard)): ?>
                    <p style="text-align:center; opacity:0.6; padding: 1rem;"><?= __('The leaderboard is waiting for its first legend.') ?></p>
                <?php else: ?>
                    <ul class="leaderboard-list">
                        <?php foreach ($leaderboard as $idx => $lb): ?>
                            <?php $rank = $idx + 1; ?>
                            <li class="rank-<?= $rank ?>">
                                <div class="rank-wrapper">
                                    <div class="rank-badge"><?= $rank ?></div>
                                    <span class="player-name"><?= htmlspecialchars($lb['hunter_name']) ?></span>
                                </div>
                                <span class="completion-count"><?= number_format($lb['completions']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <a href="/top_hunters.php" class="dl-btn" style="display:block; text-align:center; margin-top: 1rem; padding: 10px;"><?= __('View All Hunters') ?></a>
                <?php endif; ?>
            </div>
        </aside>

    </div>
</main>

<?php include 'includes/footer.php'; ?>

<!-- Drop Animation Overlay -->
<div id="drop-animation-overlay" class="drop-overlay" style="display: none;">
    <div id="countdown-text" class="countdown-text"></div>
    <div class="thank-you-text" id="thank-you-text"><?= __('BOUNTY CLAIMED!') ?></div>
    <div class="drop-item-box" id="drop-item-box">
        <div class="drop-box-core">
            <div class="face front"></div>
            <div class="face back"></div>
            <div class="face right"></div>
            <div class="face left"></div>
            <div class="face top"></div>
            <div class="face bottom"></div>
        </div>
        <div class="drop-box-glow"></div>
    </div>
</div>

<style>
/* Custom Drop Animation */
.drop-overlay {
    position: fixed;
    top: 0; left: 0; width: 100vw; height: 100vh;
    background: rgba(0, 0, 0, 0.9);
    z-index: 9999;
    display: flex;
    align-items: center;
    justify-content: center;
    perspective: 1000px;
}
.drop-item-box {
    position: relative;
    width: 60px;
    height: 60px;
    transform-style: preserve-3d;
    animation: dropIn 1s cubic-bezier(0.25, 1, 0.5, 1) forwards;
}
.thank-you-text {
    position: absolute;
    top: 20%;
    width: 100%;
    text-align: center;
    font-family: 'Share Tech Mono', 'Segoe UI', monospace;
    font-size: 4rem;
    color: #fff;
    text-shadow: 0 0 20px rgba(0, 255, 255, 1), 0 0 40px rgba(0, 255, 255, 0.8);
    z-index: 10000;
    opacity: 0;
    pointer-events: none;
}
.countdown-text {
    position: absolute;
    top: 40%;
    width: 100%;
    text-align: center;
    font-family: 'Share Tech Mono', 'Segoe UI', monospace;
    font-size: 8rem;
    color: #fff;
    text-shadow: 0 0 30px rgba(255, 255, 255, 1);
    z-index: 10001;
    transition: transform 0.2s ease;
    pointer-events: none;
}

.drop-box-core {
    width: 100%;
    height: 100%;
    position: relative;
    transform-style: preserve-3d;
    transform: rotateX(-30deg) rotateY(45deg);
    animation: spinBox 3s linear infinite;
}
.drop-box-core .face {
    position: absolute;
    width: 60px;
    height: 60px;
    background: rgba(255, 42, 42, 0.8);
    border: 2px solid #ffaaaa;
    box-shadow: inset 0 0 15px rgba(255,255,255,0.5);
    backface-visibility: inherit;
}
.drop-box-core .face.front  { transform: rotateY(  0deg) translateZ(30px); }
.drop-box-core .face.right  { transform: rotateY( 90deg) translateZ(30px); }
.drop-box-core .face.back   { transform: rotateY(180deg) translateZ(30px); }
.drop-box-core .face.left   { transform: rotateY(-90deg) translateZ(30px); }
.drop-box-core .face.top    { transform: rotateX( 90deg) translateZ(30px); }
.drop-box-core .face.bottom { transform: rotateX(-90deg) translateZ(30px); }
.drop-box-glow {
    position: absolute;
    top: 50%; left: 50%;
    width: 200px; height: 200px;
    background: radial-gradient(circle, rgba(255, 42, 42, 0.8) 0%, transparent 70%);
    transform: translate(-50%, -50%);
    opacity: 0;
    animation: glowBurst 1.5s 0.8s forwards;
}

@keyframes dropIn {
    0% { transform: translateY(-300px) scale(0.5); opacity: 0; }
    60% { transform: translateY(20px) scale(1.1); opacity: 1; }
    80% { transform: translateY(-10px) scale(0.95); }
    100% { transform: translateY(0) scale(1); opacity: 1; }
}
@keyframes textDrop {
    0% { transform: translateY(-100px) scale(0.8); opacity: 0; }
    100% { transform: translateY(0) scale(1); opacity: 1; }
}
@keyframes spinBox {
    from { transform: rotateX(-20deg) rotateY(0deg); }
    to { transform: rotateX(-20deg) rotateY(360deg); }
}
@keyframes glowBurst {
    0% { opacity: 0; transform: translate(-50%, -50%) scale(0.5); }
    50% { opacity: 1; transform: translate(-50%, -50%) scale(1.2); }
    100% { opacity: 0; transform: translate(-50%, -50%) scale(2); }
}
</style>
