<?php
session_start();
require_once 'db_helpers.php';

$profileOwnerUsername = $_POST['username'] ?? '';

if (!isset($_SESSION['username'])) {
    send_json_response(false, "يجب تسجيل الدخول لعرض الزوار.");
}

if (empty($profileOwnerUsername)) {
    send_json_response(false, "اسم المستخدم مطلوب.");
}

list($users, $users_handle) = get_data(USERS_FILE);
if ($users_handle) { flock($users_handle, LOCK_UN); fclose($users_handle); }

$ownerKey = find_user_key($users, $profileOwnerUsername);
if ($ownerKey === false) {
    send_json_response(false, "المستخدم غير موجود.");
}

$privacySettings = $users[$ownerKey]['privacy_settings'] ?? [];
$canViewVisitors = $privacySettings['show_profile_visitors'] ?? true;

// The owner can always see their own visitors
if (!$canViewVisitors && strcasecmp($_SESSION['username'], $profileOwnerUsername) !== 0) {
    send_json_response(false, "هذا المستخدم لا يسمح بعرض زوار ملفه الشخصي.");
}

list($visitors, $visitors_handle) = get_data(VISITORS_FILE);
if ($visitors_handle) { flock($visitors_handle, LOCK_UN); fclose($visitors_handle); }

$visitorList = $visitors[$profileOwnerUsername] ?? [];
$visitorData = [];

// Enrich visitor list with avatar
foreach ($visitorList as $visit) {
    $visitorKey = find_user_key($users, $visit['username']);
    if ($visitorKey !== false) {
        $visitorData[] = [
            'username' => $users[$visitorKey]['username'],
            'avatar' => $users[$visitorKey]['profile_picture'] ?? 'uploads/avatars/default.png'
        ];
    }
}

send_json_response(true, "تم جلب الزوار بنجاح.", $visitorData);
?>
