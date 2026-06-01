<?php

require_once __DIR__ . '/security.php';
if (!defined("TEST_ENVIRONMENT")) {
    secure_session_start();
}
send_security_headers();
enforce_same_origin();

// Using the new helper file
require_once __DIR__ . 
'/db_helpers.php';

// --- Auth & Permission Check ---
if (!isset($_SESSION['username'], $_SESSION['admin_rank'])) {
    send_json_response(false, 'غير مصرح لك بالدخول.');
}

// حد معدّل لإجراءات لوحة التحكم (دفاع إضافي رغم فحص الصلاحيات)
rate_limit('admin_action', 40, 30);

$admin_username = $_SESSION['username'];
$admin_rank = (int)$_SESSION['admin_rank'];
$admin_permission_level = get_permission_level($admin_rank);

if ($admin_permission_level < 1) {
    send_json_response(false, 'رتبتك لا تسمح بالدخول إلى لوحة التحكم.');
}


function require_permission_level($required_level) { 
    global $admin_permission_level; 
    if ($admin_permission_level < $required_level) {
        send_json_response(false, 'رتبتك لا تسمح بهذا الإجراء.');
    }
}

// --- Main Request Handler ---
$action = $_POST['action'] ?? '';
switch ($action) {
    case 'get_all_users': handle_get_all_users(); break;
    case 'punish': require_permission_level(2); handle_punishment($admin_username, $admin_permission_level); break;
    case 'send_user_message': handle_send_user_message($admin_username, $admin_permission_level); break;
    case 'get_pending_requests': handle_get_pending_requests(); break;
    case 'process_activation': handle_process_activation($admin_username); break;
    case 'get_name_change_requests': handle_get_name_change_requests(); break;
    case 'process_name_change': handle_process_name_change($admin_username); break;
    case 'update_rank': require_permission_level(2); handle_update_rank($admin_username, $admin_permission_level); break;
    case 'manage_user_effect': require_permission_level(2); handle_manage_user_effect($admin_username); break;
    case 'delete_all_messages': require_permission_level(6); handle_delete_all_messages($admin_username); break;
    case 'delete_user': require_permission_level(6); handle_delete_user($admin_username, $admin_permission_level); break;
    case 'admin_rename_user': require_permission_level(2); handle_admin_rename_user($admin_username, $admin_permission_level); break;
    default: send_json_response(false, 'إجراء غير صالح.');
}

// --- Action Functions ---

function handle_get_all_users() {
    list($users, $handle) = get_data(USERS_FILE);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
    
    foreach ($users as &$user) {
        unset($user['password_hash']);
    }
    
    send_json_response(true, 'تم جلب المستخدمين.', ['users' => array_values($users ?: [])]);
}

function handle_get_pending_requests() {
    list($users, $handle) = get_data(USERS_FILE);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }

    $pending_users = array_filter($users ?: [], function($user) {
        return ($user['activation_status'] ?? 'pending') === 'pending';
    });
    
    send_json_response(true, 'تم جلب طلبات التفعيل.', ['requests' => array_values($pending_users)]);
}

function handle_process_activation($admin_username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $username = $_POST['username'] ?? '';
    $decision = $_POST['decision'] ?? ''; 

    if (empty($username) || !in_array($decision, ['approve', 'reject'])) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'بيانات غير كافية.');
    }

    $user_key = find_user_key($users, $username);

    if ($user_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لم يتم العثور على المستخدم.');
    }

    if ($decision === 'approve') {
        $users[$user_key]['is_active'] = true;
        $users[$user_key]['activation_status'] = 'approved';
        log_admin_action($admin_username, 'قبول تفعيل عضو', $username);
        add_notification($users, $username, 'admin_action', "تم تفعيل حسابك من قبل الإدارة.", "profile.html?user={$username}");
        $message = "تم تفعيل حساب {$username} بنجاح.";
    } else { 
        unset($users[$user_key]);
        log_admin_action($admin_username, 'رفض وحذف عضو', $username);
        $message = "تم رفض وحذف حساب {$username}.";
    }
    
    save_data($handle, array_values($users));
    send_json_response(true, $message);
}

function handle_punishment($admin_username, $admin_permission_level) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $target_username = $_POST['username'] ?? '';
    $type = $_POST['type'] ?? ''; 
    $duration_hours = (int)($_POST['duration'] ?? 0);
    $reason = trim($_POST['reason'] ?? 'بدون سبب');

    if (empty($target_username) || empty($type) || empty($reason)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'بيانات الإجراء غير كاملة.');
    }

    $target_key = find_user_key($users, $target_username);

    if ($target_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم المستهدف غير موجود.');
    }
    
    $target_permission_level = get_permission_level($users[$target_key]['admin_rank'] ?? 0);
    if ($target_permission_level >= $admin_permission_level) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك معاقبة مشرف برتبة مساوية أو أعلى.');
    }

    $until = ($duration_hours > 0) ? time() + ($duration_hours * 3600) : 0;
    $duration_text = $duration_hours > 0 ? "لمدة {$duration_hours} ساعة" : "بشكل دائم";
    $notification_text = '';

    switch ($type) {
        case 'mute':
            $users[$target_key]['permissions']['muted'] = ['is_muted' => true, 'muted_by' => $admin_username, 'muted_at' => time(), 'muted_until' => $until, 'reason' => $reason];
            log_admin_action($admin_username, 'كتم عضو', $target_username, "$duration_text, السبب: $reason");
            $notification_text = "تم كتمك {$duration_text}. السبب: {$reason}";
            break;
        case 'ban':
            $users[$target_key]['permissions']['banned'] = ['is_banned' => true, 'banned_by' => $admin_username, 'banned_at' => time(), 'banned_until' => $until, 'reason' => $reason];
            log_admin_action($admin_username, 'حظر عضو', $target_username, "$duration_text, السبب: $reason");
            $notification_text = "تم حظرك {$duration_text}. السبب: {$reason}";
            break;
        case 'unmute':
            $users[$target_key]['permissions']['muted'] = ['is_muted' => false];
            log_admin_action($admin_username, 'فك كتم عضو', $target_username);
            $notification_text = "تم فك الكتم عنك.";
            break;
        case 'unban':
            $users[$target_key]['permissions']['banned'] = ['is_banned' => false];
            log_admin_action($admin_username, 'فك حظر عضو', $target_username);
            $notification_text = "تم فك الحظر عنك.";
            break;
        default:
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'نوع العقوبة غير صالح.');
    }
    
    add_notification($users, $target_username, 'punishment', $notification_text, 'profile.html?user='.$target_username);
    
    save_data($handle, $users);
    send_json_response(true, 'تم تطبيق الإجراء بنجاح.');
}

function handle_send_user_message($admin_username, $admin_permission_level) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $target_username = $_POST['username'] ?? '';
    $message = trim($_POST['message'] ?? '');

    if (empty($target_username) || empty($message)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'اسم المستخدم ونص الرسالة مطلوبان.');
    }

    $target_key = find_user_key($users, $target_username);

    if ($target_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم المستهدف غير موجود.');
    }

    $target_permission_level = get_permission_level($users[$target_key]['admin_rank'] ?? 0);
    // Admins can only message users with lower permission levels, unless they are owner or programmer
    if ($admin_permission_level < 5 && $target_permission_level >= $admin_permission_level) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك مراسلة مشرف برتبة مساوية أو أعلى.');
    }
    
    $users[$target_key]['admin_message'] = [
        'text'      => htmlspecialchars($message),
        'read'      => false,
        'sent_by'   => $admin_username,
        'timestamp' => time()
    ];
    
    add_notification($users, $target_username, 'admin_message', "لديك رسالة جديدة من الإدارة.", "#");

    log_admin_action($admin_username, 'إرسال رسالة خاصة', $target_username);
    save_data($handle, $users);
    send_json_response(true, "تم إرسال الرسالة إلى {$target_username} بنجاح.");
}

function handle_get_name_change_requests() {
    list($requests, $handle) = get_data(NAME_CHANGE_REQUESTS_FILE);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }

    $pending_requests = array_filter($requests ?: [], fn($req) => ($req['status'] ?? 'pending') === 'pending');
    
    send_json_response(true, 'تم جلب الطلبات.', ['requests' => array_values($pending_requests)]);
}

function handle_process_name_change($admin_username) {
    list($requests, $req_handle) = get_data(NAME_CHANGE_REQUESTS_FILE, true);
    if (!$req_handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف طلبات تغيير الاسم.'); }

    $request_id = $_POST['request_id'] ?? '';
    $decision = $_POST['decision'] ?? '';
    $reason = trim($_POST['reason'] ?? 'غير مطابق للشروط.');

    if (empty($request_id) || !in_array($decision, ['approve', 'reject'])) {
        flock($req_handle, LOCK_UN); fclose($req_handle);
        send_json_response(false, 'بيانات غير كافية.');
    }

    $req_key = array_search($request_id, array_column($requests ?: [], 'id'));
    
    if ($req_key === false) {
        flock($req_handle, LOCK_UN); fclose($req_handle);
        send_json_response(false, 'لم يتم العثور على الطلب.');
    }

    $request = &$requests[$req_key];
    $username_to_change = $request['username'];

    if ($decision === 'approve') {
        list($users, $user_handle) = get_data(USERS_FILE, true);
        if (!$user_handle) { 
            flock($req_handle, LOCK_UN); fclose($req_handle);
            send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); 
        }
        $user_key = find_user_key($users, $request['username']);
        if ($user_key === false) {
            flock($req_handle, LOCK_UN); fclose($req_handle);
            flock($user_handle, LOCK_UN); fclose($user_handle);
            send_json_response(false, 'لم يتم العثور على المستخدم الأصلي للطلب.');
        }

        if (find_user_key($users, $request['new_name']) !== false) {
            $request['status'] = 'rejected';
            $request['reason'] = 'الاسم أصبح محجوزاً.';
            $users[$user_key]['name_change_info']['request_id'] = null;
            $notification_text = "تم رفض طلب تغيير اسمك تلقائياً لأن الاسم '{$request['new_name']}' أصبح محجوزاً.";
            $message = 'فشل تغيير الاسم، لقد أصبح محجوزاً.';
        } else {
            $old_username = $users[$user_key]['username'];
            $users[$user_key]['username'] = $request['new_name'];
            $users[$user_key]['name_change_info']['last_changed_timestamp'] = time();
            $users[$user_key]['name_change_info']['request_id'] = null;
            
            $request['status'] = 'approved';
            $request['processed_by'] = $admin_username;
            
            log_admin_action($admin_username, 'قبول تغيير اسم', $old_username, "الاسم الجديد: " . $request['new_name']);
            $notification_text = "تمت الموافقة على طلبك. اسمك الجديد هو: " . $request['new_name'];
            $message = "تمت الموافقة على تغيير اسم {$old_username} إلى {$request['new_name']}.";
        }
        save_data($user_handle, $users);
    } else { 
        $request['status'] = 'rejected';
        $request['reason'] = $reason;
        $request['processed_by'] = $admin_username;
        
        list($users, $user_handle) = get_data(USERS_FILE, true);
        if (!$user_handle) { 
            flock($req_handle, LOCK_UN); fclose($req_handle);
            send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); 
        }
        $user_key = find_user_key($users, $request['username']);
        if ($user_key !== false) {
            $users[$user_key]['name_change_info']['request_id'] = null;
        }
        save_data($user_handle, $users);
    }
    
    list($users_for_notif, $handle_notif) = get_data(USERS_FILE, true);
    if (!$handle_notif) { 
        flock($req_handle, LOCK_UN); fclose($req_handle);
        send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين للإشعارات.'); 
    }
    add_notification($users_for_notif, $username_to_change, 'admin_action', $notification_text, 'settings.html');
    save_data($handle_notif, $users_for_notif);

    save_data($req_handle, $requests);
    send_json_response(true, $message);
}

function handle_update_rank($admin_username, $admin_permission_level) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $target_username = $_POST['username'] ?? '';
    $new_rank = (int)($_POST['rank'] ?? -1);

    if (empty($target_username) || $new_rank < 0) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'بيانات غير كافية.');
    }
    
    if (strcasecmp($target_username, $admin_username) === 0) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك تغيير رتبتك الخاصة.');
    }

    $target_key = find_user_key($users, $target_username);

    if ($target_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم المستهدف غير موجود.');
    }
    
    $target_permission_level = get_permission_level($users[$target_key]['admin_rank'] ?? 0);
    $new_rank_permission_level = get_permission_level($new_rank);

    // Owner (level 6) can change any rank. Programmers (level 5) can change any rank below them.
    // Other admins (level < 5) can only change ranks lower than their own, and cannot promote to their own level or higher.
    if ($admin_permission_level < 6) { // Not owner
        if ($target_permission_level >= $admin_permission_level) {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'لا يمكنك إدارة مستخدم برتبة مساوية أو أعلى منك.');
        }
        if ($new_rank_permission_level >= $admin_permission_level) {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'لا يمكنك منح رتبة بصلاحيات مساوية أو أعلى من صلاحياتك.');
        }
    }

    $users[$target_key]['admin_rank'] = $new_rank;
    
    $rank_name = get_rank_info($new_rank)['name'];
    log_admin_action($admin_username, 'تغيير رتبة عضو', $target_username, "الرتبة الجديدة: " . $rank_name);
    add_notification($users, $target_username, 'admin_action', "تم تغيير رتبتك إلى: " . $rank_name, 'profile.html?user='.$target_username);
    
    save_data($handle, $users);
    send_json_response(true, "تم تحديث رتبة {$target_username} بنجاح.");
}

function handle_delete_all_messages($admin_username) {
    list($messages, $handle) = get_data(MESSAGES_FILE, true);
    if ($handle) {
        save_data($handle, []);
        log_admin_action($admin_username, 'حذف جميع الرسائل العامة');
        send_json_response(true, 'تم حذف جميع الرسائل بنجاح.');
    } else {
        send_json_response(false, 'فشل في الوصول إلى ملف الرسائل.');
    }
}

function handle_delete_user($admin_username, $admin_permission_level) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $target_username = $_POST['username'] ?? '';

    if (empty($target_username)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'اسم المستخدم مطلوب.');
    }

    if (strcasecmp($target_username, $admin_username) === 0) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك حذف حسابك.');
    }

    $target_key = find_user_key($users, $target_username);

    if ($target_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم غير موجود.');
    }
    
    $target_permission_level = get_permission_level($users[$target_key]['admin_rank'] ?? 0);
    if ($target_permission_level >= $admin_permission_level) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك حذف مشرف برتبة مساوية أو أعلى.');
    }

    delete_user_data($users, $target_key); 
    
    save_data($handle, array_values($users));
    
    log_admin_action($admin_username, 'حذف عضو', $target_username);
    send_json_response(true, "تم حذف المستخدم {$target_username} وبياناته الأساسية بنجاح.");
}

function handle_admin_rename_user($admin_username, $admin_permission_level) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $target_username = trim($_POST['username'] ?? '');
    $new_name        = trim($_POST['new_name'] ?? '');

    // --- Validate inputs ---
    if (empty($target_username) || empty($new_name)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'اسم المستخدم الحالي والاسم الجديد مطلوبان.');
    }

    // Name format: letters, digits, underscores, 3-30 chars
    if (!preg_match('/^[a-zA-Z0-9_\x{0600}-\x{06FF}]{3,30}$/u', $new_name)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'الاسم الجديد غير صالح. يجب أن يكون بين 3 و30 حرفاً ويحتوي على أحرف وأرقام وشرطات سفلية فقط.');
    }

    // Cannot rename yourself
    if (strcasecmp($target_username, $admin_username) === 0) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك تغيير اسمك الخاص من هنا.');
    }

    // Find target user
    $target_key = find_user_key($users, $target_username);
    if ($target_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم المستهدف غير موجود.');
    }

    // Permission check: cannot rename user with equal or higher rank
    $target_permission_level = get_permission_level($users[$target_key]['admin_rank'] ?? 0);
    if ($target_permission_level >= $admin_permission_level) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لا يمكنك تغيير اسم مشرف برتبة مساوية أو أعلى منك.');
    }

    // New name must not be taken by another user
    if (strcasecmp($new_name, $target_username) !== 0) {
        $existing_key = find_user_key($users, $new_name);
        if ($existing_key !== false) {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, "الاسم '{$new_name}' مأخوذ بالفعل. اختر اسماً آخر.");
        }
    }

    $old_username = $users[$target_key]['username'];

    // Apply the rename
    $users[$target_key]['username'] = $new_name;

    // Update name_change_info to record this admin change
    if (!isset($users[$target_key]['name_change_info'])) {
        $users[$target_key]['name_change_info'] = [];
    }
    $users[$target_key]['name_change_info']['last_changed_timestamp'] = time();
    $users[$target_key]['name_change_info']['last_changed_by_admin'] = $admin_username;

    // Log the action
    log_admin_action($admin_username, 'تغيير اسم مستخدم', $old_username, "الاسم الجديد: {$new_name}");

    // Notify the user
    add_notification($users, $new_name, 'admin_action',
        "تم تغيير اسمك من '{$old_username}' إلى '{$new_name}' بواسطة الإدارة.",
        "profile.html?user={$new_name}");

    save_data($handle, $users);
    send_json_response(true, "تم تغيير اسم {$old_username} إلى {$new_name} بنجاح.");
}

function handle_manage_user_effect($admin_username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $target_username = $_POST['username'] ?? '';
    $effect_id = $_POST['effect_id'] ?? '';
    $effect_duration = (int)($_POST['effect_duration'] ?? 24);

    if (empty($target_username)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'اسم المستخدم مطلوب.');
    }

    $target_key = find_user_key($users, $target_username);

    if ($target_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم المستهدف غير موجود.');
    }

    if (empty($effect_id)) {
        // Remove effect
        if (remove_user_effect($users, $target_username)) {
            log_admin_action($admin_username, 'إزالة إيفكت البروفايل', $target_username);
            add_notification($users, $target_username, 'admin_action', "تم إزالة الإيفكت من بروفايلك.", 'profile.html?user='.$target_username);
            save_data($handle, $users);
            send_json_response(true, "تم إزالة الإيفكت من بروفايل {$target_username} بنجاح.");
        } else {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'فشل في إزالة الإيفكت.');
        }
    } else {
        // Add/Update effect
        $duration_seconds = $effect_duration > 0 ? $effect_duration * 3600 : 0;
        if (assign_user_effect($users, $target_username, $effect_id, $duration_seconds)) {
            $duration_text = $effect_duration > 0 ? "لمدة {$effect_duration} ساعة" : "بشكل دائم";
            log_admin_action($admin_username, 'إضافة إيفكت البروفايل', $target_username, "الإيفكت: {$effect_id}, المدة: {$duration_text}");
            add_notification($users, $target_username, 'admin_action', "تم إضافة إيفكت جديد لبروفايلك {$duration_text}.", 'profile.html?user='.$target_username);
            save_data($handle, $users);
            send_json_response(true, "تم إضافة الإيفكت لبروفايل {$target_username} بنجاح.");
        } else {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'فشل في إضافة الإيفكت. تأكد من صحة معرف الإيفكت.');
        }
    }
}
?>

