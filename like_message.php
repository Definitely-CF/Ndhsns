<?php
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();
rate_limit('like', 40, 30);

if (!isset($_SESSION['username'])) {
    send_json_response(false, 'غير مصرح لك، يرجى تسجيل الدخول أولاً.');
}
$liker_username = $_SESSION['username'];

$message_id = $_POST['message_id'] ?? null;
$reaction_type = $_POST['reaction_type'] ?? 'heart'; // Default to 'heart' if not specified

if (empty($message_id)) {
    send_json_response(false, 'بيانات الطلب غير صالحة أو ناقصة.');
}

list($messages, $msg_handle) = get_data(MESSAGES_FILE, true);
if (!$msg_handle) {
    send_json_response(false, 'حدث خطأ في الخادم أثناء الوصول للرسائل.');
}

$message_key = find_message_key_by_id($messages, $message_id);

if ($message_key === false || $message_key === null) {
    save_data($msg_handle, $messages);
    send_json_response(false, 'لم يتم العثور على الرسالة المطلوبة.');
}

$message = &$messages[$message_key];
$author_username = $message['username'];

if (strcasecmp($liker_username, $author_username) === 0) {
    save_data($msg_handle, $messages);
    send_json_response(false, 'لا يمكنك التفاعل مع رسائلك الخاصة.');
}

$message['reactions'] = $message['reactions'] ?? [];
$current_reaction_index = -1;

// Check if the user has already reacted to this message
foreach ($message['reactions'] as $index => $reaction) {
    if (strcasecmp($reaction['username'], $liker_username) === 0) {
        $current_reaction_index = $index;
        break;
    }
}

$action_taken = ''; // 'added', 'removed', 'changed'

if ($current_reaction_index !== -1) {
    // User has already reacted
    if ($message['reactions'][$current_reaction_index]['type'] === $reaction_type) {
        // Same reaction type, so remove it (toggle off)
        array_splice($message['reactions'], $current_reaction_index, 1);
        $action_taken = 'removed';
    } else {
        // Different reaction type, so change it
        $message['reactions'][$current_reaction_index]['type'] = $reaction_type;
        $action_taken = 'changed';
    }
} else {
    // User has not reacted yet, add new reaction
    $message['reactions'][] = ['username' => $liker_username, 'type' => $reaction_type];
    $action_taken = 'added';
}

save_data($msg_handle, $messages);

list($users, $users_handle) = get_data(USERS_FILE, true);
if ($users_handle) {
    recalculate_total_likes($users, $author_username);
    
    if ($action_taken === 'added') {
        $reaction_emoji = '';
        switch ($reaction_type) {
            case 'laugh': $reaction_emoji = '😂'; break;
            case 'clap': $reaction_emoji = '👏'; break;
            case 'heart': $reaction_emoji = '❤️'; break;
            default: $reaction_emoji = '👍'; break;
        }
        add_notification(
            $users,
            $author_username,
            'reaction',
            "أبدى {$liker_username} إعجابه برسالتك بـ {$reaction_emoji}",
            "index.html?highlight_message={$message_id}"
        );
    }
    
    save_data($users_handle, $users);
}

$reactions_summary = [];
foreach ($message['reactions'] as $reaction) {
    $type = $reaction['type'];
    $reactions_summary[$type] = ($reactions_summary[$type] ?? 0) + 1;
}

send_json_response(true, 'تم تحديث التفاعل بنجاح.', [
    'reactions' => $reactions_summary,
    'user_reaction' => ($action_taken === 'removed' ? null : $reaction_type),
    'action' => $action_taken
]);
?>
