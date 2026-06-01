<?php
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();
rate_limit('msg_action', 25, 30);

// Check if the user is logged in.
if (!isset($_SESSION['username'])) {
    send_json_response(false, 'غير مصرح لك بالقيام بهذا الإجراء.');
    exit;
}

$current_username = $_SESSION['username'];
$action = $_POST['action'] ?? '';

// Route the request based on the action.
switch ($action) {
    case 'edit_message':
        handle_edit_message($current_username);
        break;
    case 'delete_message':
        handle_delete_message($current_username);
        break;
    default:
        send_json_response(false, 'إجراء غير معروف أو غير محدد.');
        break;
}

/**
 * Handles the logic for editing a message.
 * @param string $requesting_user The username of the user making the request.
 */
function handle_edit_message($requesting_user) {
    $message_id = $_POST['message_id'] ?? '';
    $new_text = trim($_POST['new_text'] ?? '');

    if (empty($message_id) || $new_text === '') {
        send_json_response(false, 'بيانات الطلب غير كاملة.');
        return;
    }
    if (mb_strlen($new_text, 'UTF-8') > 500) {
        send_json_response(false, 'الرسالة طويلة جدًا، الحد الأقصى 500 حرف.');
        return;
    }

    list($messages, $handle) = get_data(MESSAGES_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول إلى ملف الرسائل.');
        return;
    }

    $msg_key = find_message_key_by_id($messages, $message_id);

    if ($msg_key === false) {
        save_data($handle, $messages); 
        send_json_response(false, 'لم يتم العثور على الرسالة المطلوب تعديلها.');
        return;
    }

    if (strcasecmp($messages[$msg_key]['username'], $requesting_user) !== 0) {
        save_data($handle, $messages); 
        send_json_response(false, 'غير مصرح لك بتعديل هذه الرسالة.');
        return;
    }

    $messages[$msg_key]['text'] = htmlspecialchars($new_text, ENT_QUOTES, 'UTF-8');
    $messages[$msg_key]['edited'] = time(); 

    if (save_data($handle, $messages)) {
        send_json_response(true, 'تم تعديل الرسالة بنجاح.');
    } else {
        send_json_response(false, 'فشل حفظ التعديلات على الرسالة.');
    }
}

/**
 * Handles the logic for deleting a message.
 * UPDATED: Uses permission level for admin checks.
 * @param string $requesting_user The username of the user making the request.
 */
function handle_delete_message($requesting_user) {
    $message_id = $_POST['message_id'] ?? '';
    $reason = trim($_POST['reason'] ?? 'لم يتم تحديد سبب.');

    if (empty($message_id)) {
        send_json_response(false, 'معرّف الرسالة غير موجود.');
        return;
    }

    list($messages, $messages_handle) = get_data(MESSAGES_FILE, true);
    if (!$messages_handle) {
        send_json_response(false, 'خطأ في الاتصال: لا يمكن الوصول إلى ملف الرسائل.');
        return;
    }

    list($users, $users_handle) = get_data(USERS_FILE, true);
    if (!$users_handle) {
        save_data($messages_handle, $messages); 
        send_json_response(false, 'خطأ في الاتصال: لا يمكن الوصول إلى ملف المستخدمين.');
        return;
    }

    $msg_key = find_message_key_by_id($messages, $message_id);

    if ($msg_key === false) {
        save_data($messages_handle, $messages);
        save_data($users_handle, $users);
        send_json_response(false, 'لم يتم العثور على الرسالة المطلوب حذفها.');
        return;
    }

    // --- Authorization Check ---
    $original_author = $messages[$msg_key]['username'];
    $is_author = (strcasecmp($original_author, $requesting_user) === 0);
    
    $requester_key = find_user_key($users, $requesting_user);
    $requester_actual_rank = $requester_key !== false ? ($users[$requester_key]['admin_rank'] ?? 0) : 0;
    // FIXED: Correct function name from get_effective_permission_rank to get_permission_level
    $requester_permission_level = get_permission_level($requester_actual_rank);
    $is_admin = $requester_permission_level >= 3; // Admins level 3+ can delete messages

    if (!$is_author && !$is_admin) {
        save_data($messages_handle, $messages);
        save_data($users_handle, $users);
        send_json_response(false, 'غير مصرح لك بحذف هذه الرسالة.');
        return;
    }
    
    if ($is_admin && !$is_author) {
        $notification_text = "قام الإداري {$requesting_user} بحذف رسالتك. السبب: {$reason}";
        add_notification($users, $original_author, 'admin_delete', $notification_text, '#');
        log_admin_action($requesting_user, 'حذف رسالة عضو', $original_author, "السبب: {$reason}. معرف الرسالة: {$message_id}");
    }

    unset($messages[$msg_key]);
    $messages = array_values($messages);

    save_data($users_handle, $users);
    $messages_saved = save_data($messages_handle, $messages);

    if ($messages_saved) {
        send_json_response(true, 'تم حذف الرسالة بنجاح.');
    } else {
        send_json_response(false, 'فشل حذف الرسالة.');
    }
}
?>
