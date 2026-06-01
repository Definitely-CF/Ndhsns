<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');

require_once 'security.php';
require_once 'db_helpers.php';
send_security_headers();

// تعريف ملف الرسائل الخاصة
define("PRIVATE_MESSAGES_FILE", "data/private_messages.json");

// التأكد من وجود ملف الرسائل الخاصة
if (!file_exists(PRIVATE_MESSAGES_FILE)) {
    file_put_contents(PRIVATE_MESSAGES_FILE, json_encode([]));
}

/**
 * إضافة ملف الرسائل الخاصة إلى قائمة الملفات المطلوب تهيئتها
 */
function initialize_private_messages_file() {
    if (!file_exists(PRIVATE_MESSAGES_FILE)) {
        file_put_contents(PRIVATE_MESSAGES_FILE, json_encode([]));
    }
}

/**
 * إرسال رسالة خاصة جديدة
 */
function send_private_message($sender_username, $receiver_username, $message_text) {
    // التحقق من صحة البيانات
    if (empty($sender_username) || empty($receiver_username) || empty($message_text)) {
        return ['success' => false, 'message' => 'جميع الحقول مطلوبة'];
    }
    
    // التحقق من أن المرسل لا يرسل لنفسه
    if (strcasecmp($sender_username, $receiver_username) === 0) {
        return ['success' => false, 'message' => 'لا يمكنك إرسال رسالة لنفسك'];
    }

    // حدّ طول الرسالة (حماية المساحة)
    if (mb_strlen($message_text, 'UTF-8') > 2000) {
        return ['success' => false, 'message' => 'الرسالة طويلة جداً (2000 حرف كحد أقصى).'];
    }
    
    // التحقق من وجود المستخدمين وإعدادات الخصوصية
    list($users, $users_handle) = get_data(USERS_FILE);
    if (!$users_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات المستخدمين'];
    }
    
    $sender_key = find_user_key($users, $sender_username);
    $receiver_key = find_user_key($users, $receiver_username);
    
    if ($sender_key === false || $receiver_key === false) {
        flock($users_handle, LOCK_UN);
        fclose($users_handle);
        return ['success' => false, 'message' => 'أحد المستخدمين غير موجود'];
    }
    
    // التحقق من إعدادات الخصوصية للمستقبل
    $receiver_privacy = $users[$receiver_key]['privacy_settings'] ?? [];
    if (isset($receiver_privacy['block_private_messages']) && $receiver_privacy['block_private_messages'] === true) {
        flock($users_handle, LOCK_UN);
        fclose($users_handle);
        return ['success' => false, 'message' => 'هذا المستخدم قام بمنع الرسائل الخاصة'];
    }
    
    flock($users_handle, LOCK_UN);
    fclose($users_handle);
    
    // إضافة الرسالة
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE, true);
    if (!$pm_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات الرسائل'];
    }
    
    $new_message = [
        'id' => uniqid('pm_', true),
        'sender' => $sender_username,
        'receiver' => $receiver_username,
        'message' => htmlspecialchars($message_text, ENT_QUOTES, 'UTF-8'),
        'timestamp' => time(),
        'read' => false,
        'deleted_by_sender' => false,
        'deleted_by_receiver' => false
    ];
    
    $private_messages[] = $new_message;
    
    if (save_data($pm_handle, $private_messages)) {
        // إضافة إشعار للمستقبل
        list($users, $users_handle) = get_data(USERS_FILE, true);
        if ($users_handle) {
            add_notification($users, $receiver_username, 'private_message', 
                "رسالة خاصة جديدة من {$sender_username}", 
                "private_messages.html?user=" . urlencode($sender_username));
            save_data($users_handle, $users);
        }
        
        return ['success' => true, 'message' => 'تم إرسال الرسالة بنجاح', 'data' => $new_message];
    } else {
        return ['success' => false, 'message' => 'فشل في إرسال الرسالة'];
    }
}

/**
 * الحصول على المحادثات الخاصة للمستخدم
 */
function get_user_conversations($username) {
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE);
    if (!$pm_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات الرسائل'];
    }
    
    flock($pm_handle, LOCK_UN);
    fclose($pm_handle);
    
    $conversations = [];
    $conversation_partners = [];
    
    foreach ($private_messages as $message) {
        $is_sender   = strcasecmp($message['sender']   ?? '', $username) === 0;
        $is_receiver = strcasecmp($message['receiver'] ?? '', $username) === 0;

        // تجاهل الرسائل المحذوفة
        if (($is_sender && !empty($message['deleted_by_sender'])) ||
            ($is_receiver && !empty($message['deleted_by_receiver']))) {
            continue;
        }

        // تحديد الطرف الآخر في المحادثة
        if ($is_sender) {
            $partner = $message['receiver'];
        } elseif ($is_receiver) {
            $partner = $message['sender'];
        } else {
            continue; // الرسالة لا تخص هذا المستخدم
        }

        // توحيد المفتاح حتى لا تنقسم المحادثة بسبب اختلاف حالة الأحرف
        $partner_key = mb_strtolower($partner);

        // إضافة أو تحديث المحادثة
        if (!isset($conversation_partners[$partner_key])) {
            $conversation_partners[$partner_key] = [
                'partner' => $partner,
                'last_message' => $message,
                'unread_count' => 0,
                'messages' => []
            ];
        }

        // تحديث آخر رسالة إذا كانت أحدث
        if ($message['timestamp'] > $conversation_partners[$partner_key]['last_message']['timestamp']) {
            $conversation_partners[$partner_key]['last_message'] = $message;
        }

        // عد الرسائل غير المقروءة
        if ($is_receiver && empty($message['read'])) {
            $conversation_partners[$partner_key]['unread_count']++;
        }

        $conversation_partners[$partner_key]['messages'][] = $message;
    }
    
    // ترتيب المحادثات حسب آخر رسالة
    uasort($conversation_partners, function($a, $b) {
        return $b['last_message']['timestamp'] - $a['last_message']['timestamp'];
    });
    
    return ['success' => true, 'data' => array_values($conversation_partners)];
}

/**
 * الحصول على رسائل محادثة محددة
 */
function get_conversation_messages($user1, $user2, $limit = 50, $offset = 0) {
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE);
    if (!$pm_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات الرسائل'];
    }
    
    flock($pm_handle, LOCK_UN);
    fclose($pm_handle);
    
    $conversation_messages = [];

    foreach ($private_messages as $message) {
        $s = $message['sender']   ?? '';
        $r = $message['receiver'] ?? '';
        $a = (strcasecmp($s, $user1) === 0 && strcasecmp($r, $user2) === 0);
        $b = (strcasecmp($s, $user2) === 0 && strcasecmp($r, $user1) === 0);

        if ($a || $b) {
            // تجاهل الرسائل المحذوفة من طرف $user1
            $u1_is_sender = strcasecmp($s, $user1) === 0;
            if (($u1_is_sender && !empty($message['deleted_by_sender'])) ||
                (!$u1_is_sender && !empty($message['deleted_by_receiver']))) {
                continue;
            }

            $conversation_messages[] = $message;
        }
    }
    
    // ترتيب الرسائل حسب الوقت
    usort($conversation_messages, function($a, $b) {
        return $a['timestamp'] - $b['timestamp'];
    });
    
    // تطبيق الحد والإزاحة
    $total_messages = count($conversation_messages);
    $conversation_messages = array_slice($conversation_messages, $offset, $limit);
    
    return [
        'success' => true, 
        'data' => $conversation_messages,
        'total' => $total_messages,
        'has_more' => ($offset + $limit) < $total_messages
    ];
}

/**
 * تمييز الرسائل كمقروءة
 */
function mark_messages_as_read($username, $partner_username) {
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE, true);
    if (!$pm_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات الرسائل'];
    }
    
    $updated = false;
    foreach ($private_messages as &$message) {
        if (strcasecmp($message['sender'] ?? '', $partner_username) === 0 &&
            strcasecmp($message['receiver'] ?? '', $username) === 0 &&
            empty($message['read'])) {
            $message['read'] = true;
            $message['read_at'] = time();
            $updated = true;
        }
    }
    unset($message);
    
    if ($updated) {
        save_data($pm_handle, $private_messages);
        return ['success' => true, 'message' => 'تم تمييز الرسائل كمقروءة'];
    } else {
        flock($pm_handle, LOCK_UN);
        fclose($pm_handle);
        return ['success' => true, 'message' => 'لا توجد رسائل جديدة'];
    }
}

/**
 * حذف رسالة
 */
function delete_message($message_id, $username) {
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE, true);
    if (!$pm_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات الرسائل'];
    }
    
    $found = false;
    foreach ($private_messages as &$message) {
        if (($message['id'] ?? '') === $message_id) {
            // التحقق من أن المستخدم له الحق في حذف الرسالة
            if (strcasecmp($message['sender'] ?? '', $username) === 0) {
                $message['deleted_by_sender'] = true;
                $found = true;
            } elseif (strcasecmp($message['receiver'] ?? '', $username) === 0) {
                $message['deleted_by_receiver'] = true;
                $found = true;
            }
            break;
        }
    }
    unset($message);
    
    if ($found) {
        save_data($pm_handle, $private_messages);
        return ['success' => true, 'message' => 'تم حذف الرسالة'];
    } else {
        flock($pm_handle, LOCK_UN);
        fclose($pm_handle);
        return ['success' => false, 'message' => 'الرسالة غير موجودة أو ليس لديك صلاحية حذفها'];
    }
}

/**
 * حذف محادثة كاملة (من طرف المستخدم فقط)
 */
function delete_conversation($username, $partner) {
    if (empty($username) || empty($partner)) {
        return ['success' => false, 'message' => 'بيانات غير صحيحة'];
    }
    
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE, true);
    if (!$pm_handle) {
        return ['success' => false, 'message' => 'خطأ في الوصول لبيانات الرسائل'];
    }
    
    $deleted_count = 0;
    foreach ($private_messages as &$message) {
        $s = $message['sender']   ?? '';
        $r = $message['receiver'] ?? '';
        $is_conversation = (strcasecmp($s, $username) === 0 && strcasecmp($r, $partner) === 0) ||
                           (strcasecmp($r, $username) === 0 && strcasecmp($s, $partner) === 0);

        if ($is_conversation) {
            if (strcasecmp($s, $username) === 0) {
                $message['deleted_by_sender'] = true;
            } elseif (strcasecmp($r, $username) === 0) {
                $message['deleted_by_receiver'] = true;
            }
            $deleted_count++;
        }
    }
    unset($message);
    
    if ($deleted_count > 0) {
        save_data($pm_handle, $private_messages);
        return ['success' => true, 'message' => "تم حذف {$deleted_count} رسالة"];
    } else {
        flock($pm_handle, LOCK_UN);
        fclose($pm_handle);
        return ['success' => false, 'message' => 'لا توجد رسائل لحذفها'];
    }
}

/**
 * الحصول على عدد الرسائل غير المقروءة
 */
function get_unread_count($username) {
    list($private_messages, $pm_handle) = get_data(PRIVATE_MESSAGES_FILE);
    if (!$pm_handle) {
        return 0;
    }
    
    flock($pm_handle, LOCK_UN);
    fclose($pm_handle);
    
    $unread_count = 0;
    foreach ($private_messages as $message) {
        if (strcasecmp($message['receiver'] ?? '', $username) === 0 &&
            empty($message['read']) &&
            empty($message['deleted_by_receiver'])) {
            $unread_count++;
        }
    }
    
    return $unread_count;
}

// معالجة الطلبات
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';
    
    // التحقق من تسجيل الدخول
    secure_session_start();
    enforce_same_origin();
    if (!isset($_SESSION['username'])) {
        send_json_response(false, 'يجب تسجيل الدخول أولاً');
        exit;
    }
    
    $current_user = $_SESSION['username'];
    
    switch ($action) {
        case 'send_message':
            rate_limit('pm_send', 20, 30); // منع إغراق الرسائل الخاصة
            $receiver = $input['receiver'] ?? '';
            $message = $input['message'] ?? '';
            $result = send_private_message($current_user, $receiver, $message);
            send_json_response($result['success'], $result['message'], $result['data'] ?? null);
            break;
            
        case 'get_conversations':
            $result = get_user_conversations($current_user);
            send_json_response($result['success'], $result['message'] ?? '', $result['data'] ?? null);
            break;
            
        case 'get_messages':
            $partner = $input['partner'] ?? '';
            $limit = $input['limit'] ?? 50;
            $offset = $input['offset'] ?? 0;
            $result = get_conversation_messages($current_user, $partner, $limit, $offset);
            send_json_response($result['success'], $result['message'] ?? '', $result['data'] ?? null);
            break;
            
        case 'mark_read':
            $partner = $input['partner'] ?? '';
            $result = mark_messages_as_read($current_user, $partner);
            send_json_response($result['success'], $result['message']);
            break;
            
        case 'delete_message':
            $message_id = $input['message_id'] ?? '';
            $result = delete_message($message_id, $current_user);
            send_json_response($result['success'], $result['message']);
            break;
            
        case 'delete_conversation':
            $partner = $input['partner'] ?? '';
            $result = delete_conversation($current_user, $partner);
            send_json_response($result['success'], $result['message']);
            break;
            
        case 'get_unread_count':
            $count = get_unread_count($current_user);
            send_json_response(true, 'تم الحصول على العدد', ['unread_count' => $count]);
            break;
            
        default:
            send_json_response(false, 'إجراء غير صحيح');
    }
} else {
    send_json_response(false, 'طريقة الطلب غير صحيحة');
}
?>
