<?php
// get_user_messages.php
// هذا ملف جديد تم إنشاؤه لإصلاح وظيفة عرض رسائل المستخدم في user_messages.html
header('Content-Type: application/json; charset=utf-8');
require_once 'db_helpers.php';

// الحصول على اسم المستخدم من الرابط
$target_username = $_GET['user'] ?? '';

if (empty($target_username)) {
    send_json_response(false, 'اسم المستخدم غير محدد.');
}

// جلب الرسائل (قراءة فقط)
list($messages, $msg_handle) = get_data(MESSAGES_FILE);
if ($msg_handle) { 
    flock($msg_handle, LOCK_UN); 
    fclose($msg_handle); 
}

// جلب المستخدمين للعثور على الصورة الرمزية (قراءة فقط)
list($users, $user_handle) = get_data(USERS_FILE);
if ($user_handle) { 
    flock($user_handle, LOCK_UN); 
    fclose($user_handle); 
}

// التحقق من وجود المستخدم
$user_key = find_user_key($users, $target_username);
if ($user_key === false) {
    send_json_response(false, 'المستخدم غير موجود.');
}

// الحصول على الصورة الرمزية للمستخدم المستهدف
$user_avatar = $users[$user_key]['profile_picture'] ?? 'uploads/avatars/default.png';

$user_messages = [];
if (is_array($messages)) {
    // تصفية الرسائل للعثور على رسائل المستخدم المستهدف فقط
    foreach ($messages as $message) {
        if (isset($message['username']) && strcasecmp($message['username'], $target_username) === 0) {
            // إضافة الصورة الرمزية لكل رسالة لتسهيل العرض في الواجهة الأمامية
            $message['avatar'] = $user_avatar;
            $user_messages[] = $message;
        }
    }
}

// ترتيب الرسائل من الأحدث إلى الأقدم
usort($user_messages, fn($a, $b) => ($b['timestamp'] ?? 0) - ($a['timestamp'] ?? 0));

send_json_response(true, 'تم جلب الرسائل بنجاح.', $user_messages);

?>
