<?php
session_start();
require_once 'db_helpers.php';

if (!isset($_SESSION['username'])) {
    send_json_response(false, 'غير مصرح لك.');
}

$message_id = $_POST['message_id'] ?? null;
if (empty($message_id)) {
    send_json_response(false, 'بيانات غير صالحة.');
}

// Get message data
list($messages, $msg_handle) = get_data(MESSAGES_FILE);
if (!$msg_handle) {
    send_json_response(false, 'خطأ في الخادم.');
}
flock($msg_handle, LOCK_UN); fclose($msg_handle); // Release lock immediately after reading

$reactions_data = [];
foreach ($messages as $msg) {
    if (isset($msg['id']) && $msg['id'] === $message_id) {
        $reactions_data = $msg['reactions'] ?? [];
        break;
    }
}

if (empty($reactions_data)) {
    send_json_response(true, 'لا توجد تفاعلات.', []);
}

// Get user data for avatars
list($users, $users_handle) = get_data(USERS_FILE);
if (!$users_handle) {
    send_json_response(false, 'خطأ في الخادم.');
}
flock($users_handle, LOCK_UN); fclose($users_handle);

$likers_data = [];
foreach ($reactions_data as $reaction) {
    $username = $reaction['username'];
    $type = $reaction['type'];
    $user_key = find_user_key($users, $username);
    if ($user_key !== false) {
        $likers_data[] = [
            'username' => $users[$user_key]['username'],
            'avatar' => $users[$user_key]['profile_picture'] ?? 'uploads/avatars/default.png',
            'reaction_type' => $type
        ];
    }
}

send_json_response(true, 'تم جلب التفاعلات بنجاح.', $likers_data);

?>
