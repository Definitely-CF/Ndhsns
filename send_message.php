<?php
/**
 * send_message_optimized.php
 * 
 * نسخة محسنة من send_message.php مع تحسينات الأداء:
 * - تحسين معالجة الصور
 * - تحسين التحقق من الصلاحيات
 * - تحسين حفظ الرسائل
 * - إضافة ضغط الصور
 */
require_once 'security.php';
secure_session_start();
send_security_headers();
enforce_same_origin();

// التحقق من تسجيل الدخول
if (!isset($_SESSION['username'])) {
    send_json_response(false, 'غير مصرح لك.');
    exit;
}

// منع الإغراق (DoS/Spam) على مستوى الخادم — لا يمكن تجاوزه بتعديل الواجهة
rate_limit('send_burst', 3, 3);   // أقصى 3 رسائل خلال 3 ثوانٍ (يمنع النقر المتكرر/السكربتات)
rate_limit('send', 15, 30);       // أقصى 15 رسالة خلال 30 ثانية

$current_username = $_SESSION['username'];
$messageText = trim($_POST['message'] ?? '');
$hasImage = isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK;

// التحقق من وجود محتوى
if (empty($messageText) && !$hasImage) {
    send_json_response(false, 'لا يمكن إرسال رسالة فارغة.');
    exit;
}

// ملاحظة: لا نستخدم cache للتحقق من الصلاحيات لأن الصلاحيات (كتم/تفعيل) قد
// تتغير في أي لحظة من قبل الإدارة، واستخدام نسخة مخبأة قد يسمح لمستخدم مكتوم
// بالنشر لفترة قصيرة بعد الكتم. لذلك نقرأ البيانات الحيّة دائماً.
list($users, $users_handle) = get_data(USERS_FILE, true);
if (!$users_handle) {
    send_json_response(false, 'خطأ في الخادم، لا يمكن التحقق من صلاحياتك.');
    exit;
}

$currentUserKey = find_user_key($users, $current_username);
if ($currentUserKey === false) {
    save_data($users_handle, $users);
    send_json_response(false, 'المستخدم غير موجود.');
    exit;
}

$user_data = $users[$currentUserKey];
$users[$currentUserKey]['last_activity'] = time();

$now = time();

// التحقق من الصلاحيات
if (!($user_data['is_active'] ?? false)) {
    if (isset($users_handle)) save_data($users_handle, $users);
    send_json_response(false, 'حسابك غير مفعل.');
    exit;
}

$mutedInfo = $user_data['permissions']['muted'] ?? ['is_muted' => false];
if ($mutedInfo['is_muted'] && (($mutedInfo['muted_until'] ?? 0) === 0 || $mutedInfo['muted_until'] > $now)) {
    if (isset($users_handle)) save_data($users_handle, $users);
    send_json_response(false, 'أنت مكتوم ولا يمكنك إرسال رسائل.');
    exit;
}

if (mb_strlen($messageText, 'UTF-8') > 500) {
    if (isset($users_handle)) save_data($users_handle, $users);
    send_json_response(false, 'الرسالة طويلة جداً (500 حرف كحد أقصى).');
    exit;
}

// تحسين: معالجة الصور بكفاءة أكبر
$imageUrl = null;
if ($hasImage) {
    $image = $_FILES['image'];
    
    // التحقق من الحجم
    if ($image['size'] > 5 * 1024 * 1024) {
        if (isset($users_handle)) save_data($users_handle, $users);
        send_json_response(false, 'حجم الصورة كبير جداً، الحد الأقصى 5 ميجابايت.');
        exit;
    }
    
    // التحقق من نوع الملف (باستخدام mime الحقيقي وليس الاسم)
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp'
    ];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $image['tmp_name']);
    finfo_close($finfo);

    if (!isset($allowedMimes[$mimeType])) {
        if (isset($users_handle)) save_data($users_handle, $users);
        send_json_response(false, 'نوع الملف غير مدعوم. يرجى رفع صورة (JPG, PNG, GIF, WEBP).');
        exit;
    }

    $uploadDir = 'uploads/images/';
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0775, true)) {
            if (isset($users_handle)) save_data($users_handle, $users);
            send_json_response(false, 'فشل إنشاء مجلد الرفع على الخادم.');
            exit;
        }
    }
    
    // إنشاء اسم ملف فريد مع الامتداد الصحيح المستنتج من الـ MIME فقط
    $fileExtension = $allowedMimes[$mimeType];
    $fileName = uniqid('img_', true) . '.' . $fileExtension;
    $targetPath = $uploadDir . $fileName;

    // تحسين: ضغط الصورة قبل الحفظ
    if (move_uploaded_file($image['tmp_name'], $targetPath)) {
        // ضغط الصورة إذا كانت كبيرة
        if ($image['size'] > 1024 * 1024) { // أكبر من 1 ميجابايت
            compressImage($targetPath, $targetPath, 85);
        }
        $imageUrl = $targetPath;
    } else {
        if (isset($users_handle)) save_data($users_handle, $users);
        send_json_response(false, 'حدث خطأ أثناء رفع الصورة.');
        exit;
    }
}

// إنشاء الرسالة
$newMessage = [
    'id'         => uniqid('msg_', true),
    'username'   => $current_username,
    'text'       => !empty($messageText) ? htmlspecialchars($messageText, ENT_QUOTES, 'UTF-8') : null,
    'image_url'  => $imageUrl,
    'timestamp'  => $now,
    'reactions'  => [],
    'avatar'     => $user_data['profile_picture'] ?? 'uploads/avatars/default.png',
    'admin_rank' => $user_data['admin_rank'] ?? 0
];

// دعم الردود على الرسائل
$replyToId = trim($_POST['reply_to_id'] ?? '');
if (!empty($replyToId)) {
    // قراءة الرسائل مؤقتًا للبحث عن الأصل
    list($existingMsgs, $existingMsgsHandle) = get_data(MESSAGES_FILE);
    if ($existingMsgsHandle) {
        flock($existingMsgsHandle, LOCK_UN);
        fclose($existingMsgsHandle);
    }
    if (is_array($existingMsgs)) {
        foreach ($existingMsgs as $existingMsg) {
            if (isset($existingMsg['id']) && $existingMsg['id'] === $replyToId) {
                $newMessage['reply_to_id'] = $replyToId;
                $newMessage['reply_sender'] = $existingMsg['username'] ?? '';
                $replyOriginalText = $existingMsg['text'] ?? '';
                // النص مُرمّز مسبقاً (htmlspecialchars) — قصّه فقط
                $newMessage['reply_text'] = mb_substr($replyOriginalText, 0, 200, 'UTF-8');
                break;
            }
        }
    }
}

// معالجة الإشارات (مستخدمو $users الذين تم تحميلهم مسبقاً)
if (!empty($messageText)) {
    preg_match_all('/@([a-zA-Z0-9_]+)/', $messageText, $matches);
    if (!empty($matches[1])) {
        $mentioned_users = array_unique($matches[1]);

        foreach ($mentioned_users as $mentioned_username) {
            if (strcasecmp($mentioned_username, $current_username) !== 0) {
                add_notification(
                    $users,
                    $mentioned_username,
                    'mention',
                    "أشار إليك {$current_username} في رسالة.",
                    "index.html?highlight_message={$newMessage['id']}"
                );
            }
        }
    }
}

// حفظ الرسالة
list($messages, $messages_handle) = get_data(MESSAGES_FILE, true);
if (!$messages_handle) {
    if (isset($users_handle)) save_data($users_handle, $users);
    send_json_response(false, 'خطأ في الخادم، فشل حفظ الرسالة.');
    exit;
}

$messages[] = $newMessage;

// تحسين: الحفاظ على عدد محدود من الرسائل لتحسين الأداء
$max_messages = 200;
if (count($messages) > $max_messages) {
    $messages = array_slice($messages, -$max_messages);
}

save_data($messages_handle, $messages);

// تحديث إحصائيات المستخدم
if (isset($users) && isset($currentUserKey)) {
    $users[$currentUserKey]['message_count'] = ($users[$currentUserKey]['message_count'] ?? 0) + 1;
    $users[$currentUserKey]['last_activity'] = $now;
    save_data($users_handle, $users);
} else if (isset($users_handle)) {
    save_data($users_handle, $users);
}

send_json_response(true, 'تم الإرسال.', ['message' => $newMessage]);

/**
 * دالة ضغط الصور
 */
function compressImage($source, $destination, $quality) {
    $info = getimagesize($source);
    
    // التأكد من توفر مكتبة GD
    if (!function_exists('imagecreatefromjpeg')) {
        return false;
    }

    $mime = $info['mime'] ?? '';
    $image = null;
    switch ($mime) {
        case 'image/jpeg':
            $image = @imagecreatefromjpeg($source);
            break;
        case 'image/gif':
            $image = @imagecreatefromgif($source);
            break;
        case 'image/png':
            $image = @imagecreatefrompng($source);
            break;
        case 'image/webp':
            if (function_exists('imagecreatefromwebp')) {
                $image = @imagecreatefromwebp($source);
            }
            break;
        default:
            return false;
    }

    if (!$image) return false;

    switch ($mime) {
        case 'image/jpeg':
            imagejpeg($image, $destination, $quality);
            break;
        case 'image/gif':
            imagegif($image, $destination);
            break;
        case 'image/png':
            // png quality: 0 (no compression) to 9 (max compression)
            $pngLevel = max(0, min(9, (int)(9 - ($quality / 11))));
            imagepng($image, $destination, $pngLevel);
            break;
        case 'image/webp':
            if (function_exists('imagewebp')) {
                imagewebp($image, $destination, $quality);
            }
            break;
    }

    imagedestroy($image);
    return true;
}
?>
