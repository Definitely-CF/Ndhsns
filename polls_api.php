<?php
/**
 * polls_api.php — نظام الأسئلة والاستطلاعات
 * Havana Roleplay - Polls System
 */

ob_start();

if (session_status() == PHP_SESSION_NONE) {
    session_set_cookie_params(2592000);
    session_start();
}

require_once __DIR__ . '/db_helpers.php';

// ملف تخزين الاستطلاعات
define('POLLS_FILE', 'data/polls.json');

// إنشاء ملف الاستطلاعات إذا لم يكن موجوداً
if (!file_exists(POLLS_FILE)) {
    file_put_contents(POLLS_FILE, json_encode([], JSON_UNESCAPED_UNICODE));
}

// التحقق من تسجيل الدخول
function get_logged_in_username() {
    if (isset($_SESSION['username'])) {
        return $_SESSION['username'];
    }
    return null;
}

function get_logged_in_rank() {
    return (int)($_SESSION['admin_rank'] ?? 0);
}

// معالجة الطلب
$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch ($action) {
    case 'get_polls':        handle_get_polls();       break;
    case 'get_active_poll':  handle_get_active_poll(); break;
    case 'create_poll':      handle_create_poll();     break;
    case 'vote_poll':        handle_vote_poll();       break;
    case 'close_poll':       handle_close_poll();      break;
    case 'delete_poll':      handle_delete_poll();     break;
    default:
        send_json_response(false, 'إجراء غير صالح.');
}

// ===================================================
//  جلب جميع الاستطلاعات النشطة
// ===================================================
function handle_get_polls() {
    $username = get_logged_in_username();

    list($polls, $handle) = get_data(POLLS_FILE, false);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
    if (!is_array($polls)) $polls = [];

    // تصفية الاستطلاعات النشطة فقط
    $active = array_filter($polls, fn($p) => $p['active'] ?? false);
    $active = array_values($active);

    // ترتيب: الأحدث أولاً
    usort($active, fn($a, $b) => ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0));

    // إضافة معلومات تصويت المستخدم الحالي
    if ($username) {
        foreach ($active as &$poll) {
            $poll['user_voted'] = null;
            foreach ($poll['votes'] ?? [] as $vote) {
                if (strcasecmp($vote['username'], $username) === 0) {
                    $poll['user_voted'] = $vote['option_id'];
                    break;
                }
            }
            // حساب إجمالي الأصوات لكل خيار
            $votes_by_opt = [];
            foreach ($poll['votes'] ?? [] as $vote) {
                $votes_by_opt[$vote['option_id']] = ($votes_by_opt[$vote['option_id']] ?? 0) + 1;
            }
            foreach ($poll['options'] as &$opt) {
                $opt['votes'] = $votes_by_opt[$opt['id']] ?? 0;
            }
            unset($opt);
            $poll['total_votes'] = count($poll['votes'] ?? []);
            // لا نرسل بيانات التصويت الخام للعميل
            unset($poll['votes']);
        }
        unset($poll);
    }

    send_json_response(true, 'تم جلب الاستطلاعات بنجاح.', $active);
}

// ===================================================
//  جلب الاستطلاع النشط الأول (للبانر)
// ===================================================
function handle_get_active_poll() {
    $username = get_logged_in_username();

    list($polls, $handle) = get_data(POLLS_FILE, false);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
    if (!is_array($polls)) $polls = [];

    $active = array_filter($polls, fn($p) => $p['active'] ?? false);
    if (empty($active)) {
        send_json_response(false, 'لا توجد استطلاعات نشطة.');
        return;
    }

    usort($active, fn($a, $b) => ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0));
    $poll = reset($active);

    // تحقق هل صوّت المستخدم؟
    $poll['user_voted'] = null;
    if ($username) {
        foreach ($poll['votes'] ?? [] as $vote) {
            if (strcasecmp($vote['username'], $username) === 0) {
                $poll['user_voted'] = $vote['option_id'];
                break;
            }
        }
    }
    $poll['total_votes'] = count($poll['votes'] ?? []);
    unset($poll['votes']);

    send_json_response(true, 'تم جلب الاستطلاع النشط.', $poll);
}

// ===================================================
//  إنشاء استطلاع جديد (للمشرفين فقط)
// ===================================================
function handle_create_poll() {
    $username = get_logged_in_username();
    if (!$username) {
        send_json_response(false, 'يجب تسجيل الدخول أولاً.');
    }

    $rank = get_logged_in_rank();
    $perm = get_permission_level($rank);
    if ($perm < 1) {
        send_json_response(false, 'لا تملك صلاحية إنشاء الاستطلاعات.');
    }

    $question = trim($_POST['question'] ?? '');
    $options_raw = $_POST['options'] ?? '[]';

    if (empty($question)) {
        send_json_response(false, 'يرجى كتابة السؤال.');
    }
    if (mb_strlen($question) > 300) {
        send_json_response(false, 'السؤال طويل جداً (الحد الأقصى 300 حرف).');
    }

    $options_arr = json_decode($options_raw, true);
    if (!is_array($options_arr) || count($options_arr) < 2) {
        send_json_response(false, 'يجب إضافة خيارين على الأقل.');
    }
    if (count($options_arr) > 6) {
        send_json_response(false, 'الحد الأقصى 6 خيارات.');
    }

    $options = [];
    foreach ($options_arr as $i => $text) {
        $text = trim($text);
        if (!empty($text)) {
            $options[] = [
                'id'    => $i,
                'text'  => mb_substr($text, 0, 150),
                'votes' => 0,
            ];
        }
    }

    if (count($options) < 2) {
        send_json_response(false, 'يجب أن تكون الخيارات غير فارغة (خيارين على الأقل).');
    }

    list($polls, $handle) = get_data(POLLS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول إلى قاعدة البيانات.');
    }
    if (!is_array($polls)) $polls = [];

    $new_poll = [
        'id'         => 'poll_' . uniqid(),
        'question'   => $question,
        'options'    => $options,
        'votes'      => [],          // [['username'=>..., 'option_id'=>...]]
        'created_by' => $username,
        'created_at' => time(),
        'active'     => true,
    ];

    $polls[] = $new_poll;
    save_data($handle, $polls);

    // إعداد الرد للعميل
    $new_poll['total_votes']  = 0;
    $new_poll['user_voted']   = null;
    unset($new_poll['votes']);

    send_json_response(true, 'تم إنشاء الاستطلاع بنجاح.', $new_poll);
}

// ===================================================
//  التصويت على خيار
// ===================================================
function handle_vote_poll() {
    $username = get_logged_in_username();
    if (!$username) {
        send_json_response(false, 'يجب تسجيل الدخول أولاً.');
    }

    $poll_id   = trim($_POST['poll_id']   ?? '');
    $option_id = trim($_POST['option_id'] ?? '');

    if (empty($poll_id) || $option_id === '') {
        send_json_response(false, 'بيانات التصويت غير مكتملة.');
    }

    list($polls, $handle) = get_data(POLLS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول إلى قاعدة البيانات.');
    }
    if (!is_array($polls)) $polls = [];

    // البحث عن الاستطلاع
    $poll_key = null;
    foreach ($polls as $k => $p) {
        if ($p['id'] === $poll_id) { $poll_key = $k; break; }
    }

    if ($poll_key === null) {
        save_data($handle, $polls);
        send_json_response(false, 'الاستطلاع غير موجود.');
    }

    $poll = &$polls[$poll_key];

    if (!($poll['active'] ?? false)) {
        save_data($handle, $polls);
        send_json_response(false, 'هذا الاستطلاع منتهٍ.');
    }

    // التحقق من عدم التصويت مسبقاً
    foreach ($poll['votes'] ?? [] as $vote) {
        if (strcasecmp($vote['username'], $username) === 0) {
            save_data($handle, $polls);
            send_json_response(false, 'لقد صوّت مسبقاً في هذا الاستطلاع.');
        }
    }

    // التحقق من صحة الخيار
    $opt_id_int = (int)$option_id;
    $valid_opt = false;
    foreach ($poll['options'] as $opt) {
        if ((int)$opt['id'] === $opt_id_int) { $valid_opt = true; break; }
    }
    if (!$valid_opt) {
        save_data($handle, $polls);
        send_json_response(false, 'الخيار المحدد غير صالح.');
    }

    // تسجيل التصويت
    $poll['votes'][] = [
        'username'  => $username,
        'option_id' => $opt_id_int,
        'voted_at'  => time(),
    ];

    // حساب نتائج محدثة لكل خيار
    $votes_by_opt = [];
    foreach ($poll['votes'] as $vote) {
        $votes_by_opt[$vote['option_id']] = ($votes_by_opt[$vote['option_id']] ?? 0) + 1;
    }
    foreach ($poll['options'] as &$opt) {
        $opt['votes'] = $votes_by_opt[$opt['id']] ?? 0;
    }
    unset($opt);

    $total_votes = count($poll['votes']);
    save_data($handle, $polls);

    // إعداد الرد
    $result_poll = $poll;
    $result_poll['total_votes'] = $total_votes;
    $result_poll['user_voted']  = $opt_id_int;
    unset($result_poll['votes']);

    send_json_response(true, 'تم تسجيل تصويتك بنجاح.', $result_poll);
}

// ===================================================
//  إنهاء / إغلاق استطلاع (للمشرفين)
// ===================================================
function handle_close_poll() {
    $username = get_logged_in_username();
    if (!$username) {
        send_json_response(false, 'يجب تسجيل الدخول أولاً.');
    }

    $rank = get_logged_in_rank();
    $perm = get_permission_level($rank);
    if ($perm < 1) {
        send_json_response(false, 'لا تملك صلاحية إنهاء الاستطلاعات.');
    }

    $poll_id = trim($_POST['poll_id'] ?? '');
    if (empty($poll_id)) {
        send_json_response(false, 'معرّف الاستطلاع غير صالح.');
    }

    list($polls, $handle) = get_data(POLLS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول إلى قاعدة البيانات.');
    }
    if (!is_array($polls)) $polls = [];

    $found = false;
    foreach ($polls as &$poll) {
        if ($poll['id'] === $poll_id) {
            $poll['active']    = false;
            $poll['closed_at'] = time();
            $poll['closed_by'] = $username;
            $found = true;
            break;
        }
    }
    unset($poll);

    save_data($handle, $polls);

    if ($found) {
        send_json_response(true, 'تم إنهاء الاستطلاع بنجاح.');
    } else {
        send_json_response(false, 'الاستطلاع غير موجود.');
    }
}

// ===================================================
//  حذف استطلاع نهائياً (للمالك فقط)
// ===================================================
function handle_delete_poll() {
    $username = get_logged_in_username();
    if (!$username) {
        send_json_response(false, 'يجب تسجيل الدخول أولاً.');
    }

    $rank = get_logged_in_rank();
    $perm = get_permission_level($rank);
    if ($perm < 4) {
        send_json_response(false, 'لا تملك صلاحية حذف الاستطلاعات.');
    }

    $poll_id = trim($_POST['poll_id'] ?? '');
    if (empty($poll_id)) {
        send_json_response(false, 'معرّف الاستطلاع غير صالح.');
    }

    list($polls, $handle) = get_data(POLLS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول إلى قاعدة البيانات.');
    }
    if (!is_array($polls)) $polls = [];

    $initial_count = count($polls);
    $polls = array_values(array_filter($polls, fn($p) => $p['id'] !== $poll_id));

    save_data($handle, $polls);

    if (count($polls) < $initial_count) {
        send_json_response(true, 'تم حذف الاستطلاع نهائياً.');
    } else {
        send_json_response(false, 'الاستطلاع غير موجود.');
    }
}

ob_end_flush();
?>
