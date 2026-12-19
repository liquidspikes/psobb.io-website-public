<?php
/**
 * --------------------------------------------------------------------------
 * PSOBB Account Authentication Endpoint
 * --------------------------------------------------------------------------
 * This endpoint processes standard web-based credential logins. Since the system
 * does not traditionally store passwords in a separate web database, it authenticates
 * directly against the live game server's (NewServ) internal state.
 *
 * It validates credentials, initiates secure PHP sessions, pulls linked Discord IDs 
 * from the web DB, and handles automatic login streak updates.
 */
require_once 'config.php';

// Clear any buffered output ahead of JSON generation to prevent header corruption
if (ob_get_length()) ob_clean();

// Secure session configuration: Prevent JavaScript from hijacking the PHPSESSID cookie
start_secure_session();
header('Content-Type: application/json');

// Parse incoming raw JSON body (e.g. from the dashboard's fetch() call)
$input = json_decode(file_get_contents('php://input'), true);
$username = strtolower($input['username'] ?? '');
$password = $input['password'] ?? '';

// Fast fail on malformed requests
if (!$username || !$password) {
    http_response_code(400);
    echo json_encode(["error" => "Missing username or password"]);
    exit;
}

try {
    require_once 'db.php';
    require_once 'bounty_system.php';
    $db = get_db();
    
    // ----------------------------------------------------------------------
    // Game Server Verification
    // ----------------------------------------------------------------------
    // We request the full account registry actively loaded by NewServ. 
    // This removes the need for database syncing; if they exist in-game, they exist here.
    $url = $NEWSERV_API_URL . "/y/accounts";
    $data = @file_get_contents($url);

    if ($data === FALSE) {
        throw new Exception("Server offline (API unreachable)");
    }

    $accounts = json_decode($data, true);
    $user_account = null;

    // Search through the nested license registry to find a matching Blue Burst (BB) credential set
    if (is_array($accounts)) {
        foreach ($accounts as $account) {
            if (isset($account['BBLicenses']) && is_array($account['BBLicenses'])) {
                foreach ($account['BBLicenses'] as $license) {
                    if ((strtolower($license['UserName'] ?? '')) === $username && ($license['Password'] ?? '') === $password) {
                        $user_account = $account;
                        $user_account['username'] = $username; 
                        break 2; // Break out of both loops immediately upon match
                    }
                }
            }
        }
    }

    if ($user_account) {
        // ----------------------------------------------------------------------
        // Session Initialization
        // ----------------------------------------------------------------------
        // Check Admin Flags. The lowest bit (0x07) in NewServ dictates basic GM/Admin roles.
        $flags = $user_account['Flags'] ?? 0;
        $isAdmin = ($flags & 0x07) !== 0; 
        
        // Populate the secure server-side session
        $_SESSION['user'] = [
            'username' => $username,
            'account_id' => $user_account['AccountID'],
            'is_admin' => $isAdmin
        ];

        // ----------------------------------------------------------------------
        // Response Sanitization
        // ----------------------------------------------------------------------
        // NEVER leak passwords back to the client, even their own. We strip them 
        // from the game server's payload before forwarding it to the web dashboard.
        if (isset($user_account['BBLicenses'])) {
            foreach ($user_account['BBLicenses'] as &$license) unset($license['Password']);
        }
        if (isset($user_account['GCLicenses'])) {
            foreach ($user_account['GCLicenses'] as &$license) unset($license['Password']);
        }

        $user_account['isAdmin'] = $isAdmin;
        
        // ----------------------------------------------------------------------
        // Supplementary Web Data
        // ----------------------------------------------------------------------
        // Fetch external integrations (like Discord OAuth limits) from the local SQLite DB
        // and immediately finalize read cursors before acquiring any WAL write lock.
        $stmt = $db->prepare("SELECT email, discord_id, language, receive_system_mail, receive_discord_streak_msg FROM users WHERE username = :username");
        $stmt->bindValue(':username', $username, SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
        db_finalize_stmt($res, $stmt);
        
        $discord_id = $row ? $row['discord_id'] : null;
        $receive_system_mail = $row && isset($row['receive_system_mail']) ? (int)$row['receive_system_mail'] : 1;
        $receive_discord_streak_msg = $row && isset($row['receive_discord_streak_msg']) ? (int)$row['receive_discord_streak_msg'] : 1;

        $legacyPlaceholder = $username . '_legacy@' . get_server_address();
        $dbEmail = ($row === false) ? $legacyPlaceholder : ($row['email'] ?? $legacyPlaceholder);

        $isLegacyEmail = empty($dbEmail) || (bool)preg_match('/_legacy@/i', $dbEmail);
        $cleanEmail = $isLegacyEmail ? '' : $dbEmail;
        $legacyEmail = $isLegacyEmail ? $dbEmail : '';

        // Check for pending unconfirmed email request before opening the write transaction
        $pendStmt = $db->prepare("SELECT new_email FROM email_confirmations WHERE account_id = :aid AND confirmed_at IS NULL AND expires_at > :now ORDER BY id DESC LIMIT 1");
        $pendStmt->bindValue(':aid', $user_account['AccountID'], SQLITE3_INTEGER);
        $pendStmt->bindValue(':now', time(), SQLITE3_INTEGER);
        $pendRes = $pendStmt->execute();
        $pendRow = $pendRes ? $pendRes->fetchArray(SQLITE3_ASSOC) : null;
        db_finalize_stmt($pendRes, $pendStmt);
        $pendingEmail = $pendRow ? trim($pendRow['new_email'] ?? '') : '';
        $isPendingEmail = !empty($pendingEmail);

        // Batch the user sync and daily login record in one short BEGIN IMMEDIATE transaction with retry.
        db_exec_write_tx($db, static function (SQLite3 $conn) use ($row, $username, $legacyPlaceholder, $user_account): void {
            if ($row === false) {
                $ins = $conn->prepare("INSERT OR IGNORE INTO users (username, email, account_id, receive_system_mail, receive_discord_streak_msg) VALUES (:u, :e, :aid, 1, 1)");
                $ins->bindValue(':u', $username, SQLITE3_TEXT);
                $ins->bindValue(':e', $legacyPlaceholder, SQLITE3_TEXT);
                $ins->bindValue(':aid', $user_account['AccountID'], SQLITE3_INTEGER);
                $insRes = $ins->execute();
                db_finalize_stmt($insRes, $ins);
            } else {
                $upd = $conn->prepare("UPDATE users SET account_id = :aid WHERE username = :username");
                $upd->bindValue(':aid', $user_account['AccountID'], SQLITE3_INTEGER);
                $upd->bindValue(':username', $username, SQLITE3_TEXT);
                $updRes = $upd->execute();
                db_finalize_stmt($updRes, $upd);
            }

            $streakStmt = $conn->prepare("INSERT OR IGNORE INTO daily_logins (account_id, login_date) VALUES (:aid, :date)");
            $streakStmt->bindValue(':aid', $user_account['AccountID'], SQLITE3_INTEGER);
            $streakStmt->bindValue(':date', date('Y-m-d'), SQLITE3_TEXT);
            $streakRes = $streakStmt->execute();
            db_finalize_stmt($streakRes, $streakStmt);
        });

        $user_account['email'] = $cleanEmail;
        $user_account['legacy_email'] = $legacyEmail;
        $user_account['is_legacy_email'] = $isLegacyEmail;
        $user_account['has_email'] = !$isLegacyEmail;
        $user_account['pending_email'] = $pendingEmail;
        $user_account['is_pending_email'] = $isPendingEmail;
        $user_account['discord_id'] = $discord_id;
        $user_account['receive_system_mail'] = $receive_system_mail;
        $user_account['receive_discord_streak_msg'] = $receive_discord_streak_msg;

        $_SESSION['user']['email'] = $cleanEmail;
        $_SESSION['user']['legacy_email'] = $legacyEmail;
        $_SESSION['user']['is_legacy_email'] = $isLegacyEmail;
        $_SESSION['user']['has_email'] = !$isLegacyEmail;
        $_SESSION['user']['pending_email'] = $pendingEmail;
        $_SESSION['user']['is_pending_email'] = $isPendingEmail;
        $_SESSION['user']['receive_system_mail'] = $receive_system_mail;
        $_SESSION['user']['receive_discord_streak_msg'] = $receive_discord_streak_msg;
        
        $lang = $row && $row['language'] ? $row['language'] : 'en';
        setcookie('psobb_lang', $lang, time() + 31536000, '/');

        // Grant any missing starter bounties for the current daily/weekly periods across all account characters.
        if (bounty_rework_enabled()) {
            $loginUserHint = !empty($username)
                ? $username
                : (strtolower(trim((string) ($user_account['BBLicenses'][0]['UserName'] ?? ''))) ?: null);
            bounty_ensure_account_login_starters($db, (int) $user_account['AccountID'], $loginUserHint);
        }

        // Calculate total account playtime across all 4 character files
        $playersDir = get_newserv_players_dir();
        
        $total_play_time = 0;
        $usernames = [$username];
        if (empty($username) && isset($user_account['BBLicenses']) && is_array($user_account['BBLicenses']) && count($user_account['BBLicenses']) > 0) {
            $usernames[] = strtolower(trim($user_account['BBLicenses'][0]['UserName'] ?? ''));
        }
        
        foreach ($usernames as $u) {
            $u = strtolower(trim($u));
            if (empty($u)) continue;
            
            for ($slot = 0; $slot < 20; $slot++) {
                $charFilename = "player_{$u}_{$slot}.psochar";
                $charPath = $playersDir . $charFilename;
                if (!file_exists($charPath)) {
                    if (is_dir($playersDir)) {
                        $files = scandir($playersDir);
                        foreach ($files as $f) {
                            if (strcasecmp($f, $charFilename) === 0) {
                                $charPath = $playersDir . $f;
                                break;
                            }
                        }
                    }
                }
                if (file_exists($charPath)) {
                    $charData = @file_get_contents($charPath);
                    if ($charData !== false && strlen($charData) >= (8 + 0x04E8 + 4)) {
                        $playTime = unpack('V', substr($charData, 8 + 0x04E8, 4))[1];
                        $total_play_time += $playTime;
                    }
                }
            }
        }
        
        $user_account['total_play_time_hours'] = round($total_play_time / 3600, 1);

        // Transmit sanitized account blob back to the frontend
        echo json_encode($user_account);
    } else {
        // Fallback for failed authentication
        http_response_code(401);
        echo json_encode([
            "error" => "Invalid credentials"
        ]);
    }
} catch (Exception $e) {
    http_response_code(500);
    // Generic system error trap (e.g. DB locks or unhandled API crashes)
    echo json_encode(["error" => "System error: " . $e->getMessage()]);
    exit;
}
?>
