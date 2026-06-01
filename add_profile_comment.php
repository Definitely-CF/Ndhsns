<?php
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();
rate_limit('comment', 12, 60);

// Check if user is logged in
if (!isset($_SESSION['username'])) {
    send_json_response(false, 'يجب تسجيل الدخول للتعليق.');
}

$author_username = $_SESSION['username'];
$profile_owner_username = $_POST['profile_owner'] ?? '';
$comment_text = trim($_POST['comment_text'] ?? '');
$parent_id = $_POST['parent_id'] ?? null;

// Validate input
if (empty($profile_owner_username) || empty($comment_text)) {
    send_json_response(false, 'البيانات غير كاملة.');
}
if (mb_strlen($comment_text, 'UTF-8') > 300) {
    send_json_response(false, 'التعليق طويل جدًا (300 حرف كحد أقصى).');
}

// Get user data
list($users, $handle) = get_data(USERS_FILE, true);

$author_key = find_user_key($users, $author_username);
$owner_key = find_user_key($users, $profile_owner_username);

// Check if profile owner exists
if ($owner_key === false || $author_key === false) {
    save_data($handle, $users); // Close file handle
    send_json_response(false, 'صاحب الملف الشخصي أو كاتب التعليق غير موجود.');
}

// Check if commenting is locked
if (($users[$owner_key]['privacy_settings']['comments_locked'] ?? false) && strcasecmp($author_username, $profile_owner_username) !== 0) {
    save_data($handle, $users);
    send_json_response(false, 'صاحب الحائط قام بقفل التعليقات.');
}

// Create new comment object
$new_comment = [
    'id' => uniqid('cmt_', true),
    'author' => $author_username,
    'author_avatar' => $users[$author_key]['profile_picture'] ?? 'uploads/avatars/default.png',
    'author_rank' => $users[$author_key]['admin_rank'] ?? 0,
    'text' => htmlspecialchars($comment_text, ENT_QUOTES, 'UTF-8'),
    'timestamp' => time(),
    'replies' => []
];

$notification_text = "قام {$author_username} بالتعليق على حائطك.";
$notification_link = "profile.html?user={$profile_owner_username}&highlight_comment={$new_comment['id']}";

// Find the parent comment/reply if parent_id is set
if ($parent_id) {
    $parent_found = false;
    // Recursive function to find and insert reply
    function insert_reply(&$comments_array, $p_id, $new_reply, &$found_flag) {
        foreach ($comments_array as &$comment) {
            if ($comment['id'] === $p_id) {
                if (!isset($comment['replies'])) {
                    $comment['replies'] = [];
                }
                array_unshift($comment['replies'], $new_reply);
                $found_flag = true;
                return true;
            }
            if (!empty($comment['replies'])) {
                if (insert_reply($comment['replies'], $p_id, $new_reply, $found_flag)) {
                    return true;
                }
            }
        }
        return false;
    }
    insert_reply($users[$owner_key]['profile_comments'], $parent_id, $new_comment, $parent_found);
    
    if(!$parent_found) {
        save_data($handle, $users);
        send_json_response(false, 'لم يتم العثور على التعليق الأصلي للرد عليه.');
    }
    $notification_text = "قام {$author_username} بالرد على تعليق في حائطك.";

} else {
    // It's a top-level comment
    if (!isset($users[$owner_key]['profile_comments']) || !is_array($users[$owner_key]['profile_comments'])) {
        $users[$owner_key]['profile_comments'] = [];
    }
    array_unshift($users[$owner_key]['profile_comments'], $new_comment);
}

// Keep only the last 50 top-level comments for performance
if (count($users[$owner_key]['profile_comments']) > 50) {
    $users[$owner_key]['profile_comments'] = array_slice($users[$owner_key]['profile_comments'], 0, 50);
}

// Add notification for the profile owner (if they are not the one commenting)
if (strcasecmp($author_username, $profile_owner_username) !== 0) {
    add_notification(
        $users,
        $profile_owner_username,
        'profile_comment',
        $notification_text,
        $notification_link
    );
}

// Save data and respond
save_data($handle, $users);
send_json_response(true, 'تم إضافة التعليق بنجاح.');

?>
