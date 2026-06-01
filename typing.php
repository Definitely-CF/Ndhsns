<?php
/**
 * typing.php — مؤشر "يكتب الآن..." (خفيف جداً)
 *
 * يستقبل نبضة (ping) من المستخدم أثناء الكتابة ويخزّنها في data/typing.json.
 * تُعرض قائمة من يكتبون عبر get_updates.php / get_public_messages.php لتفادي
 * طلبات شبكة إضافية. تُحذف الإدخالات الأقدم من TYPING_TTL تلقائياً للحفاظ على
 * مساحة الهوست (الملف يبقى صغيراً جداً).
 */
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once 'db_helpers.php';

if (!isset($_SESSION['username'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$username = $_SESSION['username'];
$action = $_POST['action'] ?? 'set';

list($typing, $handle) = get_data(TYPING_FILE, true);
if (!$handle) {
    echo json_encode(['success' => false, 'message' => 'server']);
    exit;
}
if (!is_array($typing)) $typing = [];

$now = time();
$key = mb_strtolower($username);

if ($action === 'set') {
    $typing[$key] = ['u' => $username, 't' => $now];
} elseif ($action === 'stop') {
    unset($typing[$key]);
}

// تنظيف الإدخالات المنتهية (أقدم من TYPING_TTL) للحفاظ على صغر الملف
foreach ($typing as $k => $v) {
    if (!is_array($v) || ($now - (int)($v['t'] ?? 0)) > TYPING_TTL) {
        unset($typing[$k]);
    }
}

save_data($handle, $typing);
echo json_encode(['success' => true]);
?>
