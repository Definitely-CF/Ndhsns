<?php
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();
rate_limit('upload_cover', 8, 60);

if (!isset($_SESSION['username'])) {
    send_json_response(false, 'يجب تسجيل الدخول لتغيير صورتك.');
}
$username = $_SESSION['username'];

if (!isset($_FILES['cover']) || $_FILES['cover']['error'] !== UPLOAD_ERR_OK) {
    send_json_response(false, 'لم يتم رفع ملف أو حدث خطأ.');
}

$file = $_FILES['cover'];

// Validation
if ($file['size'] > 5 * 1024 * 1024) { // 5 MB
    send_json_response(false, 'حجم الملف كبير جداً (الحد الأقصى 5 ميجابايت).');
}

$allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);

if (!in_array($mimeType, $allowedTypes)) {
    send_json_response(false, 'نوع الملف غير مسموح به (jpeg, png, gif, webp فقط).');
}

// Processing
$uploadDir = 'uploads/covers/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if(!in_array($fileExtension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])){
    $fileExtension = 'png'; // Default extension
}
$newFileName = strtolower($username) . '_cover_' . time() . '.' . $fileExtension;
$newFilePath = $uploadDir . $newFileName;

if (!move_uploaded_file($file['tmp_name'], $newFilePath)) {
    send_json_response(false, 'فشل حفظ الملف المرفوع.');
}

// Update user data
list($users, $handle) = get_data(USERS_FILE, true);
$userKey = find_user_key($users, $username);

if ($userKey !== false) {
    // Delete old cover if it exists and is not the default
    $oldCover = $users[$userKey]['profile_cover'] ?? 'uploads/covers/default.png';
    $defaultCovers = ['uploads/covers/default.png', 'uploads/covers/default.jpg', 'uploads/covers/default_new.jpeg', 'uploads/covers/default_new.webp'];
    if (!in_array($oldCover, $defaultCovers) && file_exists($oldCover)) {
        @unlink($oldCover);
    }

    $users[$userKey]['profile_cover'] = $newFilePath;
    
    save_data($handle, $users);
    send_json_response(true, 'تم تحديث صورة الغلاف بنجاح!', ['new_url' => $newFilePath]);
} else {
    flock($handle, LOCK_UN); fclose($handle);
    @unlink($newFilePath); // Clean up uploaded file
    send_json_response(false, 'لم يتم العثور على المستخدم.');
}
?>
