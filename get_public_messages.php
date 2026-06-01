<?php
/**
 * get_public_messages.php - Public endpoint for guest viewing
 * 
 * Returns recent chat messages and online users without requiring authentication.
 * Used to allow guests to browse the chat before signing in.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');

require_once 'db_helpers.php';

$lastTimestamp = (int)($_POST['last_timestamp'] ?? 0);

// Load users data (read-only)
list($users, $users_handle) = get_data(USERS_FILE);
if ($users_handle) {
    flock($users_handle, LOCK_UN);
    fclose($users_handle);
}

// Build users lookup
$usersLookup = [];
$onlineUsers = [];
$time_now = time();

if (is_array($users)) {
    foreach ($users as $user) {
        $username_lower = strtolower($user['username']);
        $usersLookup[$username_lower] = [
            'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
            'admin_rank' => $user['admin_rank'] ?? 0
        ];
        
        // Check if user is online (active in last 60 seconds)
        $is_online_visible = $user['privacy_settings']['show_online_status'] ?? true;
        if (($user['is_active'] ?? false) && $is_online_visible && ($user['last_activity'] ?? 0) > ($time_now - 60)) {
            $onlineUsers[] = [
                'username' => $user['username'],
                'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
                'admin_rank' => $user['admin_rank'] ?? 0
            ];
        }
    }
}

// حذف صور الدردشة المنتهية (5 دقائق) لتوفير مساحة الهوست المجاني
cleanup_expired_chat_images();

// مؤشر "يكتب الآن..." (للزوار أيضاً)
$typing_users = get_typing_users();

// Load messages (read-only)
list($messages, $messages_handle) = get_data(MESSAGES_FILE);
if ($messages_handle) {
    flock($messages_handle, LOCK_UN);
    fclose($messages_handle);
}

$resultMessages = [];
if (is_array($messages)) {
    $messages_limit = $lastTimestamp > 0 ? 15 : 25;

    if ($lastTimestamp > 0) {
        $filtered = array_filter($messages, fn($m) => isset($m['timestamp']) && $m['timestamp'] > $lastTimestamp);
        // فرض الحدّ حتى لو ورد عدد كبير من الرسائل الجديدة دفعة واحدة
        $messages_to_process = array_slice(array_values($filtered), -$messages_limit);
    } else {
        $messages_to_process = array_slice($messages, -$messages_limit);
    }

    foreach ($messages_to_process as $message) {
        if (!isset($message['id']) || !isset($message['username']) || !isset($message['timestamp'])) {
            continue;
        }

        $msg_username_lower = strtolower($message['username']);
        $authorData = $usersLookup[$msg_username_lower] ?? null;

        $resultMessages[] = [
            'id'           => $message['id'],
            'username'     => $message['username'],
            'text'         => $message['text'] ?? '',
            'timestamp'    => $message['timestamp'],
            'reactions'    => $message['reactions'] ?? [],
            'avatar'       => $authorData['avatar'] ?? 'uploads/avatars/default.png',
            'admin_rank'   => $authorData['admin_rank'] ?? 0,
            'image_url'    => $message['image_url'] ?? null,
            'reply_to_id'  => $message['reply_to_id']  ?? null,
            'reply_sender' => $message['reply_sender'] ?? null,
            'reply_text'   => $message['reply_text']   ?? null,
            'edited'       => $message['edited']       ?? null
        ];
    }
}

echo json_encode([
    'success' => true,
    'data' => [
        'messages' => $resultMessages,
        'online_users' => $onlineUsers,
        'typing_users' => $typing_users
    ]
]);
?>
