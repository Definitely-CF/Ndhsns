<?php
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();
rate_limit('upload_image', 12, 60);

if (!isset($_SESSION['username'])) {
    send_json_response(false, 'يجب تسجيل الدخول لرفع الصور.');
}

if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    send_json_response(false, 'لم يتم رفع ملف أو حدث خطأ أثناء الرفع.');
}

$file = $_FILES['image'];

if ($file['size'] > 5 * 1024 * 1024) {
    send_json_response(false, 'حجم الصورة كبير جداً. الحد الأقصى 5 ميجابايت.');
}

$allowedTypes = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp'
];

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);

if (!isset($allowedTypes[$mimeType])) {
    send_json_response(false, 'نوع الصورة غير مسموح به.');
}

$uploadDir = 'uploads/messages/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$safeUsername = preg_replace('/[^a-zA-Z0-9_]/', '_', $_SESSION['username']);
$fileName = strtolower($safeUsername) . '_message_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedTypes[$mimeType];
$filePath = $uploadDir . $fileName;

if (!move_uploaded_file($file['tmp_name'], $filePath)) {
    send_json_response(false, 'فشل حفظ الصورة المرفوعة.');
}

send_json_response(true, 'تم رفع الصورة بنجاح.', ['filename' => $fileName, 'url' => $filePath]);
?>