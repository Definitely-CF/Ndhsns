<?php
/**
 * router.php — موجّه طلبات لخادم PHP المدمج (php -S ... router.php).
 *
 * خادم PHP المدمج لا يقرأ .htaccess، لذا نفرض هنا نفس الحماية التي يوفّرها
 * .htaccess/nginx على الإنتاج: منع الوصول المباشر إلى ملفات البيانات الحساسة
 * (data/) والملفات المخفية وملفات الواجهة الخلفية البحتة. هذا يجعل أي عرض/نشر
 * عبر خادم PHP المدمج آمناً تماماً كالإنتاج.
 *
 * ملاحظة: لا يؤثر هذا الملف على Apache/nginx؛ هو فقط للخادم المدمج.
 */

$uri  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$path = '/' . ltrim(rawurldecode($uri), '/');

/** ردّ 403 موحّد. */
function deny_request() {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    exit;
}

// 1) منع كل ما هو داخل مجلد البيانات الحساسة نهائياً.
if (preg_match('#^/data(/|$)#i', $path)) {
    deny_request();
}

// 2) منع الملفات والمجلدات المخفية (.git, .htaccess, .env ...).
if (preg_match('#/\.[^/]+#', $path)) {
    deny_request();
}

// 3) منع الوصول المباشر إلى ملفات الواجهة الخلفية البحتة (تُستدعى عبر require فقط).
$backend_only = ['/db_helpers.php', '/security.php', '/router.php'];
if (in_array(strtolower($path), $backend_only, true)) {
    deny_request();
}

// 4) منع امتدادات حسّاسة في الجذر (سجلّات/نسخ احتياطية) مع استثناء الملفات العامة.
$public_files = ['/version.json', '/robots.txt'];
if (!in_array(strtolower($path), $public_files, true)
    && preg_match('#\.(log|txt|bak|old|tmp|sql|ini|sh)$#i', $path)) {
    deny_request();
}

// 5) صفحة 404 مخصّصة للملفات غير الموجودة (الطلبات الثابتة فقط، لا تمسّ PHP).
$full = __DIR__ . $path;
if ($path !== '/' && !is_dir($full) && !file_exists($full) && !preg_match('#\.php$#i', $path)) {
    http_response_code(404);
    $page = __DIR__ . '/404.html';
    if (is_file($page)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($page);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
    }
    exit;
}

// خلاف ذلك: دع الخادم المدمج يخدم الملف كما هو.
return false;
