<?php
/**
 * Regression test for SQLite WAL cursor finalization and transient lock retry
 * in api/db.php and api/bounty_system.php (used by api/login.php).
 *
 *   php api/test_login_wal_locks.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be run from the command line.\n");
}

$tmp_db = sys_get_temp_dir() . '/login_wal_locks_' . getmypid() . '.db';
foreach ([$tmp_db, $tmp_db . '-wal', $tmp_db . '-shm'] as $f) {
    @unlink($f);
}
putenv("DB_PATH=$tmp_db");
$_ENV['DB_PATH'] = $tmp_db;
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/bounty_system.php';

$passes = 0;
$fails = 0;
function check_cond(bool $cond, string $label): void
{
    global $passes, $fails;
    if ($cond) {
        $passes++;
    } else {
        $fails++;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

$db = get_db(true);
$db->exec("INSERT INTO users (username, email, account_id, language) VALUES ('tester', 't_wal@x', 777, 'en')");

// 1. Verify db_exec_write_tx commits normally after finalized SELECT cursors (plus WAL write from a second handle)
$stmt = $db->prepare("SELECT email, discord_id FROM users WHERE username = :u");
$stmt->bindValue(':u', 'tester', SQLITE3_TEXT);
$res = $stmt->execute();
$row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
db_finalize_stmt($res, $stmt);
check_cond($row !== false && $row['email'] === 't_wal@x', 'read before write tx returns row');

$db2 = new SQLite3($tmp_db);
$db2->enableExceptions(true);
$db2->busyTimeout(5000);
$db2->exec("INSERT INTO daily_logins (account_id, login_date) VALUES (777, '2026-12-18')");
$db2->close();

db_exec_write_tx($db, static function (SQLite3 $conn): void {
    $u = $conn->prepare("UPDATE users SET account_id = :aid WHERE username = :u");
    $u->bindValue(':aid', 777, SQLITE3_INTEGER);
    $u->bindValue(':u', 'tester', SQLITE3_TEXT);
    db_finalize_stmt($u->execute(), $u);

    $s = $conn->prepare("INSERT OR IGNORE INTO daily_logins (account_id, login_date) VALUES (777, '2026-12-19')");
    db_finalize_stmt($s->execute(), $s);
});
$cnt = (int) $db->querySingle("SELECT COUNT(*) FROM daily_logins WHERE account_id = 777");
check_cond($cnt === 2, 'write tx succeeds after concurrent WAL write without SQLITE_BUSY');

// 2. Verify db_exec_write_tx retries transient database-is-locked exceptions cleanly
$calls = 0;
$ret = db_exec_write_tx($db, static function (SQLite3 $conn) use (&$calls): string {
    $calls++;
    if ($calls < 3) {
        throw new Exception('Unable to execute statement: database is locked');
    }
    return 'ok';
}, 5, 5);
check_cond($ret === 'ok' && $calls === 3, 'db_exec_write_tx retries transient database-is-locked errors');

// 3. Verify non-lock exceptions fail immediately without retrying
$nonLockCalls = 0;
$caughtNonLock = false;
try {
    db_exec_write_tx($db, static function () use (&$nonLockCalls): void {
        $nonLockCalls++;
        throw new Exception('constraint failed');
    }, 5, 5);
} catch (Exception $e) {
    $caughtNonLock = ($e->getMessage() === 'constraint failed');
}
check_cond($caughtNonLock && $nonLockCalls === 1, 'non-lock exception propagates without retry');

// 4. Verify nested transaction is respected inline
$nestedOk = false;
db_exec_write_tx($db, static function (SQLite3 $conn) use (&$nestedOk): void {
    $nestedOk = db_exec_write_tx($conn, static function () { return true; });
});
check_cond($nestedOk === true, 'nested db_exec_write_tx runs inline inside active tx');

$db->close();
foreach ([$tmp_db, $tmp_db . '-wal', $tmp_db . '-shm'] as $f) {
    @unlink($f);
}

if ($fails > 0) {
    fwrite(STDERR, "FAILED: $fails failed, $passes passed\n");
    exit(1);
}
echo "ALL_TESTS_PASSED ($passes checks)\n";
