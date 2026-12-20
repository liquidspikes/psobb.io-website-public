<?php
/**
 * PSOBB API: Auto-Bank Pickups Toggle (Blue Burst)
 *
 * Reads and toggles Account::UserFlag::AUTO_BANK (0x00000002) via NewServ's
 * internal HTTP API while preserving all other user flags, enforcing CSRF and
 * per-session rate limiting, and verifying persistence via read-back.
 */

const AUTO_BANK_USER_FLAG = 0x00000002;
const AUTO_BANK_RATE_LIMIT_MAX = 10;
const AUTO_BANK_RATE_LIMIT_WINDOW_SEC = 60;

/**
 * Determine whether the AUTO_BANK bit (0x00000002) is set in a UserFlags bitmask.
 */
function auto_bank_is_enabled(int $userFlags): bool
{
    return ($userFlags & AUTO_BANK_USER_FLAG) !== 0;
}

/**
 * Compute updated UserFlags while flipping ONLY bit 0x00000002 and preserving all other bits.
 */
function auto_bank_compute_user_flags(int $currentFlags, bool $enabled): int
{
    if ($enabled) {
        return $currentFlags | AUTO_BANK_USER_FLAG;
    }
    return $currentFlags & ~AUTO_BANK_USER_FLAG;
}

/**
 * Format the NewServ update-account shell command with hexadecimal account ID and user-flags.
 */
function auto_bank_format_update_cmd(int $accountId, int $newFlags): string
{
    return sprintf('update-account %x user-flags=%x', $accountId, $newFlags);
}

/**
 * Sliding-window rate limit check over an array of epoch timestamps.
 *
 * @return array{allowed: bool, retry_after: int}
 */
function auto_bank_check_rate_limit(
    array &$timestamps,
    int $now,
    int $maxRequests = AUTO_BANK_RATE_LIMIT_MAX,
    int $windowSec = AUTO_BANK_RATE_LIMIT_WINDOW_SEC
): array {
    $cutoff = $now - $windowSec;
    $kept = [];
    foreach ($timestamps as $ts) {
        $tsInt = (int) $ts;
        if ($tsInt > $cutoff) {
            $kept[] = $tsInt;
        }
    }
    $timestamps = $kept;

    if (count($timestamps) >= $maxRequests) {
        $retryAfter = max(1, ($timestamps[0] + $windowSec) - $now);
        return ['allowed' => false, 'retry_after' => $retryAfter];
    }

    $timestamps[] = $now;
    return ['allowed' => true, 'retry_after' => 0];
}

/**
 * Fetch ONLY the numeric UserFlags bitmask for the signed-in account from NewServ.
 * Returns null if unreachable or malformed; raw account JSON is never exposed.
 */
function auto_bank_fetch_user_flags(int $accountId): ?int
{
    if ($accountId <= 0) {
        return null;
    }
    $account = newserv_http_get_json('/y/account/' . $accountId, 3.0);
    if (!is_array($account) || !isset($account['AccountID'])) {
        return null;
    }
    if ((int) $account['AccountID'] !== $accountId || !array_key_exists('UserFlags', $account)) {
        return null;
    }
    return (int) $account['UserFlags'];
}

if (!defined('AUTO_BANK_TEST_MODE')) {
    require_once __DIR__ . '/config.php';

    if (ob_get_length()) {
        ob_clean();
    }
    start_secure_session();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    if (empty($_SESSION['user']) || empty($_SESSION['user']['account_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Not logged in']);
        exit;
    }

    $accountId = (int) $_SESSION['user']['account_id'];
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        $currentFlags = auto_bank_fetch_user_flags($accountId);
        if ($currentFlags === null) {
            http_response_code(502);
            echo json_encode([
                'success' => false,
                'error'   => 'Unable to read Auto-Bank state from the game server.',
            ]);
            exit;
        }

        echo json_encode([
            'success'   => true,
            'auto_bank' => auto_bank_is_enabled($currentFlags),
        ]);
        exit;
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    verify_csrf_token($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '');

    if (!isset($_SESSION['auto_bank_rate_limit']) || !is_array($_SESSION['auto_bank_rate_limit'])) {
        $_SESSION['auto_bank_rate_limit'] = [];
    }
    $rate = auto_bank_check_rate_limit($_SESSION['auto_bank_rate_limit'], time());
    if (!$rate['allowed']) {
        header('Retry-After: ' . $rate['retry_after']);
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'error'   => 'Too many requests. Please wait a moment before toggling Auto-Bank again.',
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || !array_key_exists('auto_bank', $input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing auto_bank setting parameter.']);
        exit;
    }

    $rawVal = $input['auto_bank'];
    if (is_bool($rawVal)) {
        $enabled = $rawVal;
    } elseif ($rawVal === 0 || $rawVal === 1) {
        $enabled = ($rawVal === 1);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid auto_bank value; expected boolean or 0/1.']);
        exit;
    }

    $currentFlags = auto_bank_fetch_user_flags($accountId);
    if ($currentFlags === null) {
        http_response_code(502);
        echo json_encode([
            'success' => false,
            'error'   => 'Unable to read current account flags from the game server.',
        ]);
        exit;
    }

    $newFlags = auto_bank_compute_user_flags($currentFlags, $enabled);
    $execRaw = newserv_shell_exec(auto_bank_format_update_cmd($accountId, $newFlags));
    if ($execRaw === false) {
        http_response_code(502);
        echo json_encode([
            'success' => false,
            'error'   => 'Failed to send Auto-Bank update to the game server.',
        ]);
        exit;
    }

    $execJson = json_decode($execRaw, true);
    if (!is_array($execJson) || !isset($execJson['result'])) {
        http_response_code(502);
        echo json_encode([
            'success' => false,
            'error'   => 'Game server rejected the Auto-Bank update command.',
        ]);
        exit;
    }

    $verifiedFlags = auto_bank_fetch_user_flags($accountId);
    if ($verifiedFlags === null) {
        http_response_code(502);
        echo json_encode([
            'success' => false,
            'error'   => 'Unable to verify saved Auto-Bank state from the game server.',
        ]);
        exit;
    }

    $savedEnabled = auto_bank_is_enabled($verifiedFlags);
    if ($savedEnabled !== $enabled) {
        http_response_code(502);
        echo json_encode([
            'success'   => false,
            'auto_bank' => $savedEnabled,
            'error'     => 'Game server did not persist the Auto-Bank flag. Please try again.',
        ]);
        exit;
    }

    $_SESSION['user']['auto_bank'] = $savedEnabled;

    echo json_encode([
        'success'   => true,
        'auto_bank' => $savedEnabled,
        'message'   => $savedEnabled
            ? 'Auto-Bank enabled! Floor pickups at 29+ inventory items will route to your character bank.'
            : 'Auto-Bank disabled. Floor pickups will go to your inventory as normal.',
    ]);
}
