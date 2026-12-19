<?php
/**
 * Unit tests for Auto-Bank bitmask, shell-exec command formatting, and rate limiting.
 */

define('AUTO_BANK_TEST_MODE', true);
require_once __DIR__ . '/toggle_auto_bank.php';

$passed = 0;
$failed = 0;

function ab_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

// 1. Flag inspection
ab_assert(auto_bank_is_enabled(0x00000000) === false, 'flag 0x0 is disabled');
ab_assert(auto_bank_is_enabled(0x00000001) === false, 'flag 0x1 only is disabled');
ab_assert(auto_bank_is_enabled(0x00000002) === true, 'flag 0x2 is enabled');
ab_assert(auto_bank_is_enabled(0x00000003) === true, 'flag 0x3 is enabled');
ab_assert(auto_bank_is_enabled(0xFFFFFFFF) === true, 'flag 0xFFFFFFFF is enabled');

// 2. Bitmask preservation when toggling ONLY 0x00000002
ab_assert(auto_bank_compute_user_flags(0x00000000, true) === 0x00000002, '0x0 -> enable -> 0x2');
ab_assert(auto_bank_compute_user_flags(0x00000002, false) === 0x00000000, '0x2 -> disable -> 0x0');
ab_assert(auto_bank_compute_user_flags(0x00000001, true) === 0x00000003, '0x1 preserves bit 0 when enabling');
ab_assert(auto_bank_compute_user_flags(0x00000003, false) === 0x00000001, '0x3 preserves bit 0 when disabling');
ab_assert(auto_bank_compute_user_flags(0x12340001, true) === 0x12340003, 'upper bits + bit 0 preserved on enable');
ab_assert(auto_bank_compute_user_flags(0x12340003, false) === 0x12340001, 'upper bits + bit 0 preserved on disable');
ab_assert(auto_bank_compute_user_flags(0x00000002, true) === 0x00000002, 'enable is idempotent');
ab_assert(auto_bank_compute_user_flags(0x00000001, false) === 0x00000001, 'disable is idempotent');

// 3. update-account shell-exec command formatting (hex ID + hex user-flags)
ab_assert(
    auto_bank_format_update_cmd(0x1a2b, 0x3) === 'update-account 1a2b user-flags=3',
    'update-account formats hex id and user-flags=3'
);
ab_assert(
    auto_bank_format_update_cmd(0x1a2b, 0) === 'update-account 1a2b user-flags=0',
    'update-account formats hex id and user-flags=0'
);

// 4. Per-session sliding-window rate limiter (10 requests / 60s)
$bucket = [];
$t0 = 1700000000;
for ($i = 0; $i < 10; $i++) {
    $res = auto_bank_check_rate_limit($bucket, $t0 + $i);
    ab_assert($res['allowed'] === true && $res['retry_after'] === 0, "request #" . ($i + 1) . " allowed");
}
$blocked = auto_bank_check_rate_limit($bucket, $t0 + 20);
ab_assert($blocked['allowed'] === false && $blocked['retry_after'] === 40, '11th request within window blocked with retry_after=40');

$recovered = auto_bank_check_rate_limit($bucket, $t0 + 61);
ab_assert($recovered['allowed'] === true && $recovered['retry_after'] === 0, 'request after oldest timestamp expires is allowed');

echo "Auto-Bank tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
