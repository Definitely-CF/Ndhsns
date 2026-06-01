<?php

if (!defined("TEST_ENVIRONMENT")) {
    session_start();
}

require_once 'db_helpers.php';

// التحقق من تسجيل دخول المستخدم
if (!isset($_SESSION['username'])) {
    send_json_response(false, 'غير مصرح لك، يرجى تسجيل الدخول.');
}

$current_username = $_SESSION['username'];
$current_rank = (int)($_SESSION['admin_rank'] ?? 0);
$action = $_POST['action'] ?? '';

/**
 * دالة متكررة ومحسّنة للبحث عن تعليق أو رد وتنفيذ إجراء عليه (تعديل أو حذف).
 *
 * @param array &$comments The array of comments to search in (by reference).
 * @param string $comment_id The ID of the comment to modify.
 * @param string $action 'edit' or 'delete'.
 * @param string $requesting_user The user performing the action.
 * @param int $requesting_rank The rank of the user.
 * @param string $profile_owner The owner of the profile wall.
 * @param array $options Additional data for the action (e.g., new_text for edit).
 * @return array A status array e.g., ['success' => bool, 'message' => string, 'author' => string|null].
 */
function modify_comment_recursive(&$comments, $comment_id, $action, $requesting_user, $requesting_rank, $profile_owner, $options = []) {
    // التأكد من أن المصفوفة قابلة للتكرار لتجنب الأخطاء
    if (!is_array($comments)) {
        return ['success' => false, 'message' => 'بيانات التعليقات غير صالحة.'];
    }

    foreach ($comments as $key => &$comment) {
        if (isset($comment['id']) && $comment['id'] === $comment_id) {
            // --- تم العثور على التعليق المطلوب ---
            
            // تحديد الصلاحيات
            $comment_author = $comment['author'] ?? null;
            $is_comment_author = $comment_author && (strcasecmp($requesting_user, $comment_author) === 0);
            $is_profile_owner = strcasecmp($requesting_user, $profile_owner) === 0;
            $is_admin = get_permission_level($requesting_rank) >= 2;

            // --- تنفيذ الإجراء بناءً على الصلاحيات ---
            if ($action === 'edit') {
                // فقط كاتب التعليق الأصلي يمكنه تعديله
                if (!$is_comment_author) {
                    return ['success' => false, 'message' => 'فقط كاتب التعليق يمكنه تعديله.'];
                }
                $new_text = $options['new_text'] ?? '';
                if (empty($new_text)) {
                    return ['success' => false, 'message' => 'لا يمكن أن يكون محتوى التعليق فارغًا.'];
                }
                
                $comment['text'] = htmlspecialchars($new_text, ENT_QUOTES, 'UTF-8');
                $comment['edited'] = time(); // إضافة طابع زمني للتعديل
                return ['success' => true, 'message' => 'تم تعديل التعليق بنجاح.'];
            }

            if ($action === 'delete') {
                // يمكن لصاحب الحائط، أو كاتب التعليق، أو المشرف الحذف
                if (!$is_comment_author && !$is_profile_owner && !$is_admin) {
                    return ['success' => false, 'message' => 'غير مصرح لك بحذف هذا التعليق.'];
                }
                
                $author_of_deleted = $comment_author; // حفظ اسم الكاتب قبل الحذف
                unset($comments[$key]);
                $comments = array_values($comments); // إعادة فهرسة المصفوفة لمنع تحولها إلى كائن JSON
                return ['success' => true, 'message' => 'تم حذف التعليق بنجاح.', 'author' => $author_of_deleted];
            }
        }

        // --- بحث متكرر داخل الردود ---
        if (!empty($comment['replies'])) {
            $result = modify_comment_recursive($comment['replies'], $comment_id, $action, $requesting_user, $requesting_rank, $profile_owner, $options);
            if ($result['success']) {
                return $result;
            }
        }
    }
    
    // تحسين: إزالة المرجع إلى آخر عنصر بعد انتهاء الحلقة لمنع الأخطاء الجانبية
    unset($comment);

    // إذا انتهت الحلقة، فهذا يعني أن التعليق لم يتم العثور عليه
    return ['success' => false, 'message' => 'لم يتم العثور على التعليق المطلوب.'];
}


// --- معالجات الإجراءات الرئيسية ---

switch ($action) {
    case 'edit_comment':
        handle_edit_comment($current_username, $current_rank);
        break;
    case 'delete_comment':
        handle_delete_comment($current_username, $current_rank);
        break;
    case 'update_bio': 
        handle_update_bio($current_username); 
        break;
    case 'change_password': 
        handle_change_password($current_username); 
        break;
    case 'update_privacy': 
        handle_update_privacy($current_username); 
        break;
    case 'request_name_change': 
        handle_request_name_change($current_username); 
        break;
    case 'remove_image': 
        handle_remove_image($current_username); 
        break;
    case 'delete_my_account': 
        handle_delete_my_account($current_username); 
        break;
    default:
        send_json_response(false, 'إجراء غير معروف.');
}


function handle_edit_comment($requesting_user, $requesting_rank) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الخادم: لا يمكن قفل ملف المستخدمين.');
    }

    $comment_id = $_POST['comment_id'] ?? '';
    $new_text = trim($_POST['new_text'] ?? '');
    $profile_owner = $_POST['profile_owner'] ?? '';

    if (empty($comment_id) || $new_text === '' || empty($profile_owner)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'بيانات غير كاملة (معرف التعليق، النص الجديد، أو صاحب الحائط مفقود).');
    }
    if (mb_strlen($new_text, 'UTF-8') > 300) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'التعليق طويل جدًا (300 حرف كحد أقصى).');
    }

    $owner_key = find_user_key($users, $profile_owner);
    if ($owner_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'صاحب الملف الشخصي غير موجود.');
    }

    // تحسين: التأكد من أن حاوية التعليقات موجودة كـ مصفوفة قبل محاولة تعديلها
    if (!isset($users[$owner_key]['profile_comments']) || !is_array($users[$owner_key]['profile_comments'])) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لم يتم العثور على التعليق المطلوب.');
        return;
    }

    $result = modify_comment_recursive(
        $users[$owner_key]['profile_comments'],
        $comment_id,
        'edit',
        $requesting_user,
        $requesting_rank,
        $profile_owner,
        ['new_text' => $new_text]
    );

    // سيتم حفظ الملف سواء نجحت العملية أم لا، لضمان تحرير القفل
    // إذا نجحت، سيتم حفظ البيانات المحدثة. إذا فشلت، سيتم حفظ البيانات الأصلية.
    save_data($handle, $users); 
    
    send_json_response($result['success'], $result['message']);
}


function handle_delete_comment($requesting_user, $requesting_rank) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الخادم: لا يمكن قفل ملف المستخدمين.');
    }

    $profile_owner = $_POST['profile_owner'] ?? '';
    $comment_id = $_POST['comment_id'] ?? '';
    $reason = trim($_POST['reason'] ?? 'بدون سبب.');

    if (empty($profile_owner) || empty($comment_id)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'بيانات غير كاملة (معرف التعليق أو صاحب الحائط مفقود).');
    }
    
    $owner_key = find_user_key($users, $profile_owner);
    if ($owner_key === false) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'صاحب الملف الشخصي غير موجود.');
    }

    // تحسين: التأكد من أن حاوية التعليقات موجودة كـ مصفوفة قبل محاولة الحذف منها
    if (!isset($users[$owner_key]['profile_comments']) || !is_array($users[$owner_key]['profile_comments'])) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'لم يتم العثور على التعليق المطلوب.');
        return;
    }

    $result = modify_comment_recursive(
        $users[$owner_key]['profile_comments'],
        $comment_id,
        'delete',
        $requesting_user,
        $requesting_rank,
        $profile_owner
    );

    if ($result['success']) {
        $comment_author = $result['author'] ?? null;
        $is_admin_deleting_others_comment = (get_permission_level($requesting_rank) >= 2) && $comment_author && (strcasecmp($requesting_user, $comment_author) !== 0);

        if ($is_admin_deleting_others_comment) {
            $notification_text = "قام المشرف {$requesting_user} بحذف تعليقك على حائط {$profile_owner}. السبب: {$reason}";
            add_notification($users, $comment_author, 'admin_action', $notification_text, "profile.html?user={$profile_owner}");
            log_admin_action($requesting_user, 'حذف تعليق من حائط', $comment_author, "حائط: {$profile_owner}, السبب: {$reason}");
        }
    }
    
    save_data($handle, $users);

    send_json_response($result['success'], $result['message']);
}


// --- باقي الدوال تبقى كما هي (بدون تغيير) ---

function handle_update_bio($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $bio = trim($_POST['bio'] ?? '');
    if (mb_strlen($bio, 'UTF-8') > 100) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'النبذة التعريفية طويلة جدًا (100 حرف كحد أقصى).');
    }

    $user_key = find_user_key($users, $username);

    if ($user_key !== false) {
        $users[$user_key]['bio'] = htmlspecialchars($bio, ENT_QUOTES, 'UTF-8');
        if (save_data($handle, $users)) {
            send_json_response(true, 'تم تحديث النبذة بنجاح.');
        } else {
            send_json_response(false, 'فشل حفظ البيانات.');
        }
    } else {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم غير موجود.');
    }
}

function handle_change_password($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';

    if (empty($current_password) || empty($new_password)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'يرجى ملء جميع الحقول.');
    }
    if (mb_strlen($new_password) < 6) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'كلمة المرور الجديدة يجب أن تكون 6 أحرف على الأقل.');
    }

    $user_key = find_user_key($users, $username);

    if ($user_key !== false) {
        if (password_verify($current_password, $users[$user_key]['password_hash'])) {
            $users[$user_key]['password_hash'] = password_hash($new_password, PASSWORD_DEFAULT);
            if (save_data($handle, $users)) {
                send_json_response(true, 'تم تغيير كلمة المرور بنجاح.');
            } else {
                send_json_response(false, 'فشل حفظ كلمة المرور الجديدة.');
            }
        } else {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'كلمة المرور الحالية غير صحيحة.');
        }
    } else {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم غير موجود.');
    }
}

function handle_update_privacy($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $setting = $_POST['setting'] ?? '';
    $value = $_POST['value'] ?? '';
    $allowed_settings = ['show_online_status', 'show_profile_visitors', 'profile_locked', 'comments_locked', 'show_online_users', 'block_private_messages'];

    if (empty($setting) || !in_array($setting, $allowed_settings)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'إعداد خصوصية غير صالح.');
    }
    $bool_value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;

    $user_key = find_user_key($users, $username);

    if ($user_key !== false) {
        if (!isset($users[$user_key]['privacy_settings'])) {
            $users[$user_key]['privacy_settings'] = [];
        }
        $users[$user_key]['privacy_settings'][$setting] = $bool_value;
        if (save_data($handle, $users)) {
            send_json_response(true, 'تم تحديث إعدادات الخصوصية.');
        } else {
            send_json_response(false, 'فشل حفظ الإعدادات.');
        }
    } else {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم غير موجود.');
    }
}

function handle_request_name_change($username) {
    $new_name = trim($_POST['new_name'] ?? '');
    $reason = trim($_POST['reason'] ?? 'لا يوجد سبب.');

    if (empty($new_name)) send_json_response(false, 'الاسم الجديد مطلوب.');
    if (mb_strlen($new_name) < 3 || mb_strlen($new_name) > 20) send_json_response(false, 'يجب أن يكون الاسم بين 3 و 20 حرفًا.');
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $new_name)) send_json_response(false, 'الاسم يمكن أن يحتوي على حروف إنجليزية وأرقام وشرطة سفلية فقط.');

    list($users, $users_handle) = get_data(USERS_FILE, true);
    if (!$users_handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    if (find_user_key($users, $new_name) !== false) {
        flock($users_handle, LOCK_UN); fclose($users_handle);
        send_json_response(false, 'هذا الاسم مستخدم بالفعل.');
    }
    
    $user_key = find_user_key($users, $username);
    if ($user_key === false) {
        flock($users_handle, LOCK_UN); fclose($users_handle);
        send_json_response(false, 'المستخدم الحالي غير موجود.');
    }
    
    $cooldown = 7 * 24 * 60 * 60;
    $last_changed = $users[$user_key]['name_change_info']['last_changed_timestamp'] ?? 0;
    if (time() - $last_changed < $cooldown) {
        flock($users_handle, LOCK_UN); fclose($users_handle);
        send_json_response(false, 'يجب أن تنتظر قبل طلب تغيير اسمك مرة أخرى.');
    }

    list($requests, $requests_handle) = get_data(NAME_CHANGE_REQUESTS_FILE, true);
    if (!$requests_handle) { 
        flock($users_handle, LOCK_UN); fclose($users_handle);
        send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف طلبات تغيير الاسم.'); 
    }

    foreach ($requests as $req) {
        if ($req['username'] === $username && $req['status'] === 'pending') {
            flock($users_handle, LOCK_UN); fclose($users_handle);
            flock($requests_handle, LOCK_UN); fclose($requests_handle);
            send_json_response(false, 'لديك طلب تغيير اسم معلق بالفعل.');
        }
    }
    
    $request_id = uniqid('nc_', true);
    $requests[] = [
        'id' => $request_id,
        'username' => $username,
        'new_name' => $new_name,
        'reason' => htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'),
        'status' => 'pending',
        'request_timestamp' => time()
    ];
    
    $users[$user_key]['name_change_info']['request_id'] = $request_id;

    save_data($requests_handle, $requests);
    save_data($users_handle, $users);
    send_json_response(true, 'تم إرسال طلبك. ستتم مراجعته من قبل الإدارة.');
}

function handle_remove_image($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $type = $_POST['type'] ?? '';
    if ($type !== 'avatar' && $type !== 'cover') {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'نوع صورة غير صالح.');
    }
    
    $user_key = find_user_key($users, $username);
    
    if ($user_key !== false) {
        $field = ($type === 'avatar') ? 'profile_picture' : 'profile_cover';
        $default_path = "uploads/{$type}s/default_new.jpeg";
        
        $current_image = $users[$user_key][$field] ?? $default_path;
        
        if ($current_image !== $default_path && file_exists($current_image)) {
            @unlink($current_image);
        }
        
        $users[$user_key][$field] = $default_path;
        save_data($handle, $users);
        send_json_response(true, 'تمت إزالة الصورة بنجاح.', ['default_url' => $default_path]);
    } else {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم غير موجود.');
    }
}

function handle_delete_my_account($username) {
    list($users, $handle) = get_data(USERS_FILE, true);
    if (!$handle) { send_json_response(false, 'خطأ في الخادم: لا يمكن الوصول لملف المستخدمين.'); }

    $password = $_POST['password'] ?? '';
    if (empty($password)) {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'كلمة المرور مطلوبة لتأكيد الحذف.');
    }
    
    $user_key = find_user_key($users, $username);
    
    if ($user_key !== false) {
        if (password_verify($password, $users[$user_key]['password_hash'])) {
            log_admin_action($username, 'حذف الحساب الشخصي', $username);
            delete_user_data($users, $user_key);
            $users = array_values($users);
            save_data($handle, $users);
            
            session_unset();
            session_destroy();
            
            send_json_response(true, 'تم حذف حسابك بنجاح.');
        } else {
            flock($handle, LOCK_UN); fclose($handle);
            send_json_response(false, 'كلمة المرور غير صحيحة.');
        }
    } else {
        flock($handle, LOCK_UN); fclose($handle);
        send_json_response(false, 'المستخدم غير موجود.');
    }
}
?>

