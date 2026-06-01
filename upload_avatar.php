<?php
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();
rate_limit('upload_avatar', 8, 60);

// Check login
if (!isset($_SESSION['username'])) {
    send_json_response(false, 'يجب تسجيل الدخول لتغيير صورتك.');
}
$username = $_SESSION['username'];

// Check file existence
if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
    send_json_response(false, 'لم يتم رفع ملف أو حدث خطأ.');
}

$file = $_FILES['avatar'];

// --- File Validation ---
// Size check
if ($file['size'] > 5 * 1024 * 1024) { // 5 MB
    send_json_response(false, 'حجم الملف كبير جداً. (الحد الأقصى 5 ميجابايت)');
}

// MIME Type check
$allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);

if (!in_array($mimeType, $allowedTypes)) {
    send_json_response(false, 'نوع الملف غير مسموح به. (فقط jpeg, png, gif, webp)');
}

// --- Image Processing & Saving ---
$uploadDir = 'uploads/avatars/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if(!in_array($fileExtension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])){
    $fileExtension = 'png'; // Default extension
}
$newFileName = strtolower($username) . '_avatar_' . time() . '.' . $fileExtension;
$newFilePath = $uploadDir . $newFileName;

if (!move_uploaded_file($file['tmp_name'], $newFilePath)) {
    send_json_response(false, 'فشل حفظ الملف المرفوع.');
}

// --- Update User Data ---
list($users, $handle) = get_data(USERS_FILE, true);
$userKey = find_user_key($users, $username);

if ($userKey !== false) {
    // Delete old avatar if it exists and is not the default
    $oldAvatar = $users[$userKey]['profile_picture'] ?? 'uploads/avatars/default.png';
    $defaultAvatars = ['uploads/avatars/default.png', 'uploads/avatars/default.jpg', 'uploads/avatars/default_new.jpeg', 'uploads/avatars/default_new.webp'];
    if (!in_array($oldAvatar, $defaultAvatars) && file_exists($oldAvatar)) {
        @unlink($oldAvatar);
    }

    $users[$userKey]['profile_picture'] = $newFilePath;
    
    save_data($handle, $users);
    send_json_response(true, 'تم تحديث الصورة بنجاح!', ['new_url' => $newFilePath]);
} else {
    flock($handle, LOCK_UN); fclose($handle);
    @unlink($newFilePath); // Clean up
    send_json_response(false, 'لم يتم العثور على المستخدم.');
}
?>
