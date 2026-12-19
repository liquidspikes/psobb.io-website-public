<?php
require_once 'config.php';
// Helper to clean output
if (ob_get_length()) ob_clean();

// Start Session securely
start_secure_session();
header('Content-Type: application/json');

// Check if user is logged in
if (empty($_SESSION['user']) || empty($_SESSION['user']['account_id'])) {
    http_response_code(401);
    echo json_encode(["error" => "Not logged in"]);
    exit;
}

$targetAccountId = $_SESSION['user']['account_id'];

// Fetch all accounts from newserv
$url = $NEWSERV_API_URL . "/y/accounts";
$data = @file_get_contents($url);

if ($data === FALSE) {
    http_response_code(500);
    echo json_encode(["error" => "Server offline"]);
    exit;
}

$accounts = json_decode($data, true);
$foundAccount = null;

if (is_array($accounts)) {
    foreach ($accounts as $account) {
        // Check if this account matches the session account ID
        if (isset($account['AccountID']) && $account['AccountID'] == $targetAccountId) {
            $foundAccount = $account;
            break;
        }
    }
}

if ($foundAccount) {
    // Sanitize credentials from response
    if (isset($foundAccount['BBLicenses'])) {
        foreach ($foundAccount['BBLicenses'] as &$license) {
            unset($license['Password']);
        }
    }
    if (isset($foundAccount['GCLicenses'])) {
        foreach ($foundAccount['GCLicenses'] as &$license) {
            unset($license['Password']);
        }
    }
    
    // Check Admin Flags again to ensure freshness
    $flags = $foundAccount['Flags'] ?? $foundAccount['flags'] ?? 0;
    // 0xFF = Administrator, 0x7FFFFFFF = Root
    // Checking for any admin-like bits (KICK/BAN/SILENCE/MOD/ADMIN/ROOT)
    // Common masks: MODERATOR (0x07), ADMINISTRATOR (0xFF), ROOT (0x7FFFFFFF)
    $isAdmin = ($flags & 0x07) !== 0;     
    $foundAccount['isAdmin'] = $isAdmin;

    // Derive initial Auto-Bank boolean from Account::UserFlag::AUTO_BANK (0x00000002)
    $userFlags = (int)($foundAccount['UserFlags'] ?? 0);
    $foundAccount['auto_bank'] = (($userFlags & 0x00000002) !== 0);

    // Fetch external integrations (Discord OAuth & notification preferences) from local SQLite DB
    require_once 'db.php';
    $db = get_db();
    $username = strtolower(trim($foundAccount['username'] ?? $_SESSION['user']['username'] ?? ''));
    if (empty($username) && isset($foundAccount['BBLicenses']) && is_array($foundAccount['BBLicenses']) && count($foundAccount['BBLicenses']) > 0) {
        $username = strtolower(trim($foundAccount['BBLicenses'][0]['UserName'] ?? ''));
    }

    $stmt = $db->prepare("SELECT discord_id, receive_system_mail, receive_discord_streak_msg FROM users WHERE account_id = :aid OR username = :username LIMIT 1");
    $stmt->bindValue(':aid', (int)$targetAccountId, SQLITE3_INTEGER);
    $stmt->bindValue(':username', $username, SQLITE3_TEXT);
    $res = $stmt->execute();
    $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;

    $foundAccount['discord_id'] = $row ? $row['discord_id'] : null;
    $foundAccount['receive_system_mail'] = $row && isset($row['receive_system_mail']) ? (int)$row['receive_system_mail'] : 1;
    $foundAccount['receive_discord_streak_msg'] = $row && isset($row['receive_discord_streak_msg']) ? (int)$row['receive_discord_streak_msg'] : 1;

    // Calculate total account playtime and existing character slots across player files
    $playersDir = get_newserv_players_dir();
    
    $total_play_time = 0;
    $existing_slots = [];
    $usernames = [$username];
    if (empty($username) && isset($foundAccount['BBLicenses']) && is_array($foundAccount['BBLicenses']) && count($foundAccount['BBLicenses']) > 0) {
        $usernames[] = strtolower(trim($foundAccount['BBLicenses'][0]['UserName'] ?? ''));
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
                if (!in_array($slot, $existing_slots)) {
                    $existing_slots[] = $slot;
                }
                $charData = @file_get_contents($charPath);
                if ($charData !== false && strlen($charData) >= (8 + 0x04E8 + 4)) {
                    $playTime = unpack('V', substr($charData, 8 + 0x04E8, 4))[1];
                    $total_play_time += $playTime;
                }
            }
        }
    }
    
    $foundAccount['existing_slots'] = !empty($existing_slots) ? $existing_slots : [0];
    $foundAccount['total_play_time_hours'] = round($total_play_time / 3600, 1);

    echo json_encode($foundAccount);
} else {
    // Account ID from session not found in current server list
    http_response_code(404);
    echo json_encode(["error" => "Account not found"]);
}
?>
