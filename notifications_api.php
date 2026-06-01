<?php
session_start();
require_once 'db_helpers.php';

if (!isset($_SESSION['username'])) {
    send_json_response(false, 'غير مصرح لك.');
}

$current_username = $_SESSION['username'];
$action = $_POST['action'] ?? '';

switch ($action) {
    case 'mark_all_read':
        handle_mark_all_as_read($current_username);
        break;
    
    case 'mark_one_read':
        $notification_id = $_POST['notification_id'] ?? null;
        if ($notification_id) {
            handle_mark_one_as_read($current_username, $notification_id);
        } else {
            send_json_response(false, 'معرف الإشعار مفقود.');
        }
        break;
    
    // NEW: Action to mark the admin message as read
    case 'mark_admin_message_read':
        handle_mark_admin_message_read($current_username);
        break;

    default:
        send_json_response(false, 'إجراء غير معروف.');
}

/**
 * Marks all unread notifications as read for a specific user.
 */
function handle_mark_all_as_read($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الخادم.');
    }

    $user_key = find_user_key($users, $username);
    if ($user_key !== false) {
        if (isset($users[$user_key]['notifications']) && is_array($users[$user_key]['notifications'])) {
            foreach ($users[$user_key]['notifications'] as &$notification) {
                $notification['read'] = true;
            }
        }
        save_data($handle, $users);
        send_json_response(true, 'تم تحديد كل الإشعارات كمقروءة.');
    } else {
        flock($handle, LOCK_UN);
        fclose($handle);
        send_json_response(false, 'لم يتم العثور على المستخدم.');
    }
}

/**
 * Marks a single notification as read.
 */
function handle_mark_one_as_read($username, $notification_id) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الخادم.');
    }

    $user_key = find_user_key($users, $username);
    $notification_found = false;

    if ($user_key !== false && isset($users[$user_key]['notifications'])) {
        foreach ($users[$user_key]['notifications'] as $index => &$notification) {
            if (isset($notification['id']) && $notification['id'] === $notification_id) {
                $notification['read'] = true;
                $notification_found = true;
                break; 
            }
        }
    }

    if ($notification_found) {
        save_data($handle, $users);
        send_json_response(true, 'تم تحديد الإشعار كمقروء.');
    } else {
        save_data($handle, $users); // Still need to close the file handle
        send_json_response(false, 'لم يتم العثور على الإشعار.');
    }
}

/**
 * NEW: Marks the admin message as read (by unsetting it).
 */
function handle_mark_admin_message_read($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الخادم.');
    }

    $user_key = find_user_key($users, $username);
    if ($user_key !== false) {
        // Check if the message exists and unset it
        if (isset($users[$user_key]['admin_message'])) {
            unset($users[$user_key]['admin_message']);
        }
        save_data($handle, $users);
        send_json_response(true, 'تم إغلاق الرسالة.');
    } else {
        flock($handle, LOCK_UN);
        fclose($handle);
        send_json_response(false, 'لم يتم العثور على المستخدم.');
    }
}
?>
