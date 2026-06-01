<?php
/**
 * get_updates.php - OPTIMIZED VERSION
 * 
 * نسخة محسنة مع تحسينات الأداء:
 * - تحسين آلية التحديثات
 * - تقليل عمليات I/O
 * - إضافة caching ذكي
 * - تحسين معالجة البيانات
 */
session_start();
require_once 'db_helpers.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['username'])) {
    send_json_response(false, 'Unauthorized');
    exit;
}

$current_username = $_SESSION['username'];
$lastTimestamp = (int)($_POST['last_timestamp'] ?? 0);
$lastOnlineCheck = (int)($_POST['last_online_check'] ?? 0);

// تحسين: استخدام cache للبيانات المتكررة
$cache_file = "data/cache_" . md5($current_username) . ".json";
$cache_lifetime = 30; // 30 ثانية

// محاولة قراءة البيانات من الـ cache
$cached_data = null;
if (file_exists($cache_file) && (time() - filemtime($cache_file)) < $cache_lifetime) {
    $cached_data = json_decode(file_get_contents($cache_file), true);
}

// تحميل بيانات المستخدمين مع قفل للقراءة فقط
list($users, $users_handle) = get_data(USERS_FILE, true);
if (!$users_handle) {
    send_json_response(false, 'خطأ في الخادم');
    exit;
}

// البحث عن المستخدم الحالي
$currentUserKey = find_user_key($users, $current_username);
if ($currentUserKey === false) {
    save_data($users_handle, $users);
    session_unset();
    session_destroy();
    send_json_response(false, 'User not found, session terminated.');
    exit;
}

$time_now = time();
$users[$currentUserKey]['last_activity'] = $time_now;
$currentUserData = $users[$currentUserKey];
unset($currentUserData['password_hash']);

// تحسين: معالجة المستخدمين المتصلين بكفاءة أكبر
$onlineUsers = [];
$usersLookup = [];
$online_changed = false;

// التحقق من تغيير حالة المستخدمين المتصلين
if ($cached_data && isset($cached_data['online_users_hash'])) {
    $current_online_hash = md5(serialize(array_map(function($user) use ($time_now) {
        return [
            'username' => $user['username'],
            'online' => ($user['is_active'] ?? false) && 
                       ($user['privacy_settings']['show_online_status'] ?? true) && 
                       ($user['last_activity'] ?? 0) > ($time_now - 60)
        ];
    }, $users)));
    
    $online_changed = $current_online_hash !== $cached_data['online_users_hash'];
} else {
    $online_changed = true;
}

if ($online_changed || !$cached_data) {
    foreach ($users as $user) {
        $username_lower = strtolower($user['username']);
        
        $usersLookup[$username_lower] = [
            'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
            'admin_rank' => $user['admin_rank'] ?? 0,
            'last_activity' => $user['last_activity'] ?? 0
        ];
        
        $is_online_visible = $user['privacy_settings']['show_online_status'] ?? true;
        if (($user['is_active'] ?? false) && $is_online_visible && ($user['last_activity'] ?? 0) > ($time_now - 60)) {
            $onlineUsers[] = [
                'username' => $user['username'], 
                'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
                'admin_rank' => $user['admin_rank'] ?? 0 
            ];
        }
    }
    
    // حفظ hash للمستخدمين المتصلين
    $online_users_hash = md5(serialize($onlineUsers));
} else {
    // استخدام البيانات المحفوظة
    $onlineUsers = $cached_data['online_users'] ?? [];
    $usersLookup = $cached_data['users_lookup'] ?? [];
    $online_users_hash = $cached_data['online_users_hash'];
}

// حذف صور الدردشة المنتهية (5 دقائق) قبل قراءة الرسائل لتوفير مساحة الهوست
$expired_images = cleanup_expired_chat_images();

// مؤشر "يكتب الآن..." — قائمة المستخدمين الذين يكتبون حالياً (باستثناء الحالي)
$typing_users = get_typing_users($current_username);

// تحسين: تحميل الرسائل بكفاءة أكبر
list($messages, $messages_handle) = get_data(MESSAGES_FILE);
if ($messages_handle) {
    flock($messages_handle, LOCK_UN);
    fclose($messages_handle);
}

$newMessages = [];
if (is_array($messages)) {
    // تحسين: تحديد عدد الرسائل المطلوبة بناءً على الطلب
    $messages_limit = $lastTimestamp > 0 ? 20 : 30; // رسائل أقل للتحديثات، أكثر للتحميل الأولي
    
    $messages_to_process = ($lastTimestamp > 0) 
        ? array_filter($messages, fn($m) => $m['timestamp'] > $lastTimestamp) 
        : array_slice($messages, -$messages_limit);
    
    foreach ($messages_to_process as $message) {
        // التحقق من صحة البيانات
        if (!isset($message['id']) || !isset($message['username']) || !isset($message['timestamp'])) {
            continue;
        }
        
        $msg_username_lower = strtolower($message['username']);
        $authorData = $usersLookup[$msg_username_lower] ?? null;
        
        $message['avatar'] = $authorData['avatar'] ?? 'uploads/avatars/default.png';
        $message['admin_rank'] = $authorData['admin_rank'] ?? 0;

        // التأكد من وجود حقل reactions
        if (!isset($message['reactions'])) {
            $message['reactions'] = [];
        }

        // تمرير حقول الرد (reply_to_id/reply_sender/reply_text) كما هي إن وُجدت
        // لا حاجة لعمل شيء إضافي، فهي جزء من المصفوفة $message

        $newMessages[] = $message;
    }
}

// تحسين: معالجة الإشعارات بكفاءة
$unread_notifications = [];
if (!empty($currentUserData['notifications']) && is_array($currentUserData['notifications'])) {
    // تحديد عدد الإشعارات المعروضة
    $notifications_limit = 10;
    $notifications_slice = array_slice($currentUserData['notifications'], 0, $notifications_limit);
    
    foreach ($notifications_slice as $notification) {
        if (!($notification['read'] ?? false)) {
            $unread_notifications[] = $notification;
        }
    }
}

// حفظ البيانات المحسنة في الـ cache
$cache_data = [
    'online_users' => $onlineUsers,
    'users_lookup' => $usersLookup,
    'online_users_hash' => $online_users_hash,
    'cached_at' => $time_now
];

// تحسين: كتابة cache بشكل غير متزامن
file_put_contents($cache_file, json_encode($cache_data), LOCK_EX);

// حفظ التغييرات على بيانات المستخدمين
save_data($users_handle, $users);

// تحسين: إرسال البيانات المطلوبة فقط
$response_data = [
    'messages' => $newMessages,
    'user_data' => $currentUserData, 
    'notifications' => $unread_notifications,
    'typing_users' => $typing_users
];

// إبلاغ الواجهة بالصور المنتهية (لإزالتها فوراً من الشات دون انتظار)
if (!empty($expired_images['removed']) || !empty($expired_images['cleared'])) {
    $response_data['expired_images'] = $expired_images;
}

// إضافة بيانات المستخدمين المتصلين فقط عند تغييرها أو عند الطلب الأولي
if ($online_changed || $lastOnlineCheck == 0 || ($time_now - $lastOnlineCheck) > 10) {
    $response_data['online_users'] = $onlineUsers;
    $response_data['users_lookup'] = $usersLookup;
    $response_data['online_check_time'] = $time_now;
}

send_json_response(true, 'Updates fetched successfully.', $response_data);
?>
