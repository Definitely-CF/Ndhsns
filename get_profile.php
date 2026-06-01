<?php
session_start();
require_once __DIR__ . 
'/db_helpers.php';

$action = $_POST["action"] ?? 'get_full_profile';
$targetUsername = $_POST["username"] ?? '';
$visitorUsername = $_SESSION["username"] ?? null;
$visitorRank = (int)($_SESSION["admin_rank"] ?? 0);
$visitorPermissionLevel = get_permission_level($visitorRank);

if ($action === 'get_users_info') {
    list($users, $handle) = get_data(USERS_FILE);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }

    $users_info = [];
    foreach ($users as $user) {
        $users_info[] = [
            'username' => $user['username'],
            'profile_picture' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
            'privacy_settings' => $user['privacy_settings'] ?? []
        ];
    }
    send_json_response(true, 'تم جلب معلومات المستخدمين.', ['users' => $users_info]);
}

if (empty($targetUsername)) {
    send_json_response(false, 'اسم المستخدم مطلوب.');
}

list($users, $handle) = get_data(USERS_FILE);
if ($handle) { flock($handle, LOCK_UN); fclose($handle); }

$userKey = find_user_key($users, $targetUsername);

if ($userKey === false) {
    send_json_response(false, 'المستخدم غير موجود.');
}

$userData = $users[$userKey];
unset($userData['password_hash']);

// --- Action Handler ---
switch ($action) {
    case 'get_summary':
        $summary_data = [
            'username' => $userData['username'],
            'profile_picture' => $userData['profile_picture'] ?? 'uploads/avatars/default.png',
            'profile_cover' => $userData['profile_cover'] ?? 'uploads/covers/default.png',
            'message_count' => $userData['message_count'] ?? 0,
            'likes_received' => $userData['likes_received'] ?? 0,
            'last_activity' => $userData['last_activity'] ?? 0,
            'admin_rank' => $userData['admin_rank'] ?? 0,
            'privacy_settings' => $userData['privacy_settings'] ?? []
        ];
        send_json_response(true, 'تم جلب الملخص.', $summary_data);
        break;

    case 'get_full_profile':
    default:
        $isOwner = $visitorUsername && strcasecmp($visitorUsername, $targetUsername) === 0;
        
        // Define which ranks can bypass profile lock
        // Owner (level 6), Programmer (level 5), Upper Admin (level 4), General Admin (level 3)
        // Assistant General Admin (level 2), Gangs Officer (level 2), Organizations Officer (level 2)
        // Leaders (FBI, LSPD, Forum Admin, Official Admin Team, Server Admin, Technical Support Team) are level 1
        // Members are level 0
        $canBypassLock = $visitorPermissionLevel >= 2; // Only ranks with permission level 2 or higher can bypass

        // --- Privacy Check ---
        $isProfileLocked = $userData['privacy_settings']['profile_locked'] ?? false;
        if ($isProfileLocked && !$isOwner && !$canBypassLock) {
            send_json_response(false, 'هذا الملف الشخصي مقفل.', ['profile_locked' => true]);
            // IMPORTANT: Ensure the script exits here to prevent further processing
            exit; 
        }

        // Add a flag if an admin is viewing a locked profile
        if($isProfileLocked && $canBypassLock){
            $userData['viewing_as_admin'] = true;
        }
        
        // --- Record Visit ---
        if ($visitorUsername && !$isOwner) {
            list($visitors, $visitors_handle) = get_data(VISITORS_FILE, true);
            if($visitors_handle){
                if (!isset($visitors[$targetUsername])) $visitors[$targetUsername] = [];
                // Remove previous visit by same user to bring them to top
                $visitors[$targetUsername] = array_filter($visitors[$targetUsername], fn($v) => strcasecmp($v['username'], $visitorUsername) !== 0);
                array_unshift($visitors[$targetUsername], ['username' => $visitorUsername, 'timestamp' => time()]);
                // Keep only last 30 visitors
                $visitors[$targetUsername] = array_slice($visitors[$targetUsername], 0, 30);
                save_data($visitors_handle, $visitors);
            }
        }
        
        // --- Sort comments (newest first) ---
        if (isset($userData['profile_comments']) && is_array($userData['profile_comments'])) {
            usort($userData['profile_comments'], fn($a, $b) => ($b['timestamp'] ?? 0) - ($a['timestamp'] ?? 0));
        }

        // --- Add active effect information ---
        $activeEffect = get_user_active_effect($userData);
        if ($activeEffect) {
            $userData['active_effect'] = $activeEffect;
        }

        send_json_response(true, 'تم جلب البيانات بنجاح.', $userData);
        break;
}
?>

