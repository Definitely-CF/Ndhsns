<?php
session_start();
require_once "db_helpers.php";

if (!function_exists('mb_strlen'))     { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr'))     { function mb_substr($s, $start, $length = null, $enc = null) { return $length === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$length); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }

// =====================================================================
//  Leadership Applications API — Openings model
//
//  Admins create "openings" (calls for applications).
//  Each opening has admin-defined questions.
//  Users apply to an opening by answering those questions.
//  Admins approve / reject with reason → notifications.
//
//  Data stored in data/applications.json:
//  {
//      "openings": [ {...}, ... ],
//      "submissions": [ {...}, ... ]
//  }
// =====================================================================

const APPS_TITLE_MAX   = 140;
const APPS_DESC_MAX    = 3000;
const APPS_ANSWER_MAX  = 4000;
const APPS_QUESTION_MAX = 300;
const APPS_NOTE_MAX    = 1500;
const APPS_LIST_MAX    = 300;

define('APPLICATIONS_FILE', 'data/applications.json');

/**
 * Admin = rank that can create/review openings.
 * Permission level >= 2 (ranks 4,7,12,13,14,15,16).
 */
function apps_is_admin($rank) {
    return get_permission_level((int)$rank) >= 2;
}

function apps_clean($v, $max) {
    $v = trim((string)$v);
    return ($max > 0 && mb_strlen($v) > $max) ? mb_substr($v, 0, $max) : $v;
}

function apps_load() {
    list($data, $h) = get_data(APPLICATIONS_FILE, false);
    if ($data === null) return ['openings' => [], 'submissions' => []];
    flock($h, LOCK_UN); fclose($h);
    if (!isset($data['openings']))    $data['openings']    = [];
    if (!isset($data['submissions'])) $data['submissions'] = [];
    return $data;
}

function apps_load_write() {
    list($data, $h) = get_data(APPLICATIONS_FILE, true);
    if ($data === null) return [['openings' => [], 'submissions' => []], null];
    if (!isset($data['openings']))    $data['openings']    = [];
    if (!isset($data['submissions'])) $data['submissions'] = [];
    return [$data, $h];
}

function apps_find_key(&$arr, $id) {
    foreach ($arr as $k => $v) if (($v['id'] ?? '') === $id) return $k;
    return false;
}

function apps_enrich_author(&$item) {
    list($users, $uh) = get_data(USERS_FILE, false);
    if ($users !== null) {
        flock($uh, LOCK_UN); fclose($uh);
        $key = find_user_key($users, $item['author'] ?? '');
        if ($key !== false) {
            $item['author_rank']   = (int)($users[$key]['admin_rank'] ?? 0);
            $item['author_avatar'] = $users[$key]['profile_picture'] ?? $users[$key]['avatar'] ?? 'uploads/avatars/default_new.jpeg';
            return;
        }
    }
    $item['author_rank']   = 0;
    $item['author_avatar'] = 'uploads/avatars/default_new.jpeg';
}

function apps_push_notification($target_username, $text, $link) {
    list($users, $h) = get_data(USERS_FILE, true);
    if ($users === null) return;
    add_notification($users, $target_username, 'application', $text, $link);
    save_data($h, $users);
}

// ---------- Session context ----------
$username  = $_SESSION['username'] ?? null;
$action    = $_POST['action'] ?? $_GET['action'] ?? '';
$user      = null;
$user_rank = 0;
if ($username) {
    list($users, $uh) = get_data(USERS_FILE, false);
    if ($users !== null) {
        flock($uh, LOCK_UN); fclose($uh);
        $uk = find_user_key($users, $username);
        if ($uk !== false) {
            $user = $users[$uk];
            $user_rank = (int)($user['admin_rank'] ?? 0);
        }
    }
}
$isAdmin = apps_is_admin($user_rank);

function apps_require_login() {
    global $username;
    if (!$username) send_json_response(false, 'يجب تسجيل الدخول أولاً');
}
function apps_require_admin() {
    global $isAdmin;
    if (!$isAdmin) send_json_response(false, 'ليس لديك صلاحية الإدارة');
}

// ---------- Action dispatch ----------
switch ($action) {

    // =======================================================
    //  LIST — returns openings + submissions visible to caller
    // =======================================================
    case 'list': {
        $db = apps_load();
        $openings = $db['openings'];
        $submissions = $db['submissions'];
        $statusF   = trim($_GET['status']   ?? $_POST['status']   ?? 'all');
        $openingF  = trim($_GET['opening']  ?? $_POST['opening']  ?? 'all');

        // Enrich openings
        foreach ($openings as &$o) {
            apps_enrich_author($o);
            $o['submission_count'] = 0;
            $o['pending_count']    = 0;
            foreach ($submissions as $s) {
                if (($s['opening_id'] ?? '') !== $o['id']) continue;
                $o['submission_count']++;
                if (($s['status'] ?? '') === 'pending') $o['pending_count']++;
            }
        }
        unset($o);

        // Sort: open first, then newest
        usort($openings, function($a, $b) {
            $ao = ($a['status'] ?? 'open') === 'open' ? 0 : 1;
            $bo = ($b['status'] ?? 'open') === 'open' ? 0 : 1;
            if ($ao !== $bo) return $ao - $bo;
            return ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0);
        });

        // Submissions
        $filteredSubs = [];
        foreach ($submissions as $s) {
            // Non-admins see only their own
            if (!$isAdmin) {
                if (!$username || strcasecmp($s['author'] ?? '', $username) !== 0) continue;
            }
            if ($statusF !== '' && $statusF !== 'all' && ($s['status'] ?? '') !== $statusF) continue;
            if ($openingF !== '' && $openingF !== 'all' && ($s['opening_id'] ?? '') !== $openingF) continue;
            apps_enrich_author($s);
            $filteredSubs[] = $s;
        }
        usort($filteredSubs, function($a, $b) {
            $rank = function($st) { return $st === 'pending' ? 0 : ($st === 'approved' ? 1 : 2); };
            $ra = $rank($a['status'] ?? '');
            $rb = $rank($b['status'] ?? '');
            if ($ra !== $rb) return $ra - $rb;
            return ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0);
        });
        if (count($filteredSubs) > APPS_LIST_MAX) $filteredSubs = array_slice($filteredSubs, 0, APPS_LIST_MAX);

        $totals = ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
        foreach ($filteredSubs as $s) {
            $totals['total']++;
            $st = $s['status'] ?? 'pending';
            if (isset($totals[$st])) $totals[$st]++;
        }

        send_json_response(true, 'OK', [
            'openings'     => $openings,
            'submissions'  => $filteredSubs,
            'is_admin'     => $isAdmin,
            'current_user' => $user ? [
                'username'        => $user['username'],
                'admin_rank'      => $user_rank,
                'profile_picture' => $user['profile_picture'] ?? $user['avatar'] ?? 'uploads/avatars/default_new.jpeg',
            ] : null,
            'totals' => $totals,
        ]);
        break;
    }

    // =======================================================
    //  CREATE OPENING — admin creates a call for applications
    // =======================================================
    case 'create_opening': {
        apps_require_login();
        apps_require_admin();

        $title = apps_clean($_POST['title'] ?? '', APPS_TITLE_MAX);
        $desc  = apps_clean($_POST['description'] ?? '', APPS_DESC_MAX);
        $icon  = apps_clean($_POST['icon'] ?? 'fa-user-tie', 60);
        $color = apps_clean($_POST['color'] ?? '#9c27b0', 20);
        // Questions arrive as JSON array of strings
        $questions_raw = $_POST['questions'] ?? '[]';
        $questions = json_decode($questions_raw, true);
        if (!is_array($questions)) $questions = [];
        $questions = array_values(array_filter(array_map(function($q) {
            return apps_clean((string)$q, APPS_QUESTION_MAX);
        }, $questions), function($q) { return $q !== ''; }));

        if ($title === '' || mb_strlen($title) < 3) send_json_response(false, 'العنوان قصير جداً');
        if (count($questions) < 1) send_json_response(false, 'يجب إضافة سؤال واحد على الأقل');

        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ في التخزين');

        $now = time();
        $opening = [
            'id'          => uniqid('open_', true),
            'title'       => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            'description' => $desc,
            'icon'        => $icon,
            'color'       => $color,
            'questions'   => $questions,
            'status'      => 'open',   // open | closed
            'author'      => $username,
            'created_at'  => $now,
            'updated_at'  => $now,
        ];
        array_unshift($db['openings'], $opening);
        if (save_data($h, $db)) {
            send_json_response(true, 'تم إنشاء فتحة التقديم بنجاح', ['opening_id' => $opening['id']]);
        }
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل في الحفظ');
        break;
    }

    // =======================================================
    //  UPDATE OPENING — edit title/description/questions/icon/color
    // =======================================================
    case 'update_opening': {
        apps_require_login();
        apps_require_admin();

        $id    = trim($_POST['id'] ?? '');
        $title = apps_clean($_POST['title'] ?? '', APPS_TITLE_MAX);
        $desc  = apps_clean($_POST['description'] ?? '', APPS_DESC_MAX);
        $icon  = apps_clean($_POST['icon'] ?? '', 60);
        $color = apps_clean($_POST['color'] ?? '', 20);
        $questions_raw = $_POST['questions'] ?? '';
        $questions = $questions_raw !== '' ? json_decode($questions_raw, true) : null;
        if ($questions !== null && is_array($questions)) {
            $questions = array_values(array_filter(array_map(function($q) {
                return apps_clean((string)$q, APPS_QUESTION_MAX);
            }, $questions), function($q) { return $q !== ''; }));
        }

        if ($id === '') send_json_response(false, 'معرف الفتحة مطلوب');

        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ في التخزين');

        $k = apps_find_key($db['openings'], $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'الفتحة غير موجودة'); }

        if ($title !== '')        $db['openings'][$k]['title']       = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        if ($desc !== '')         $db['openings'][$k]['description'] = $desc;
        if ($icon !== '')         $db['openings'][$k]['icon']        = $icon;
        if ($color !== '')        $db['openings'][$k]['color']       = $color;
        if ($questions !== null)  $db['openings'][$k]['questions']   = $questions;
        $db['openings'][$k]['updated_at'] = time();

        if (save_data($h, $db)) send_json_response(true, 'تم تحديث فتحة التقديم');
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل في الحفظ');
        break;
    }

    // =======================================================
    //  TOGGLE OPENING — open / closed
    // =======================================================
    case 'toggle_opening': {
        apps_require_login();
        apps_require_admin();
        $id = trim($_POST['id'] ?? '');
        if ($id === '') send_json_response(false, 'معرف مطلوب');
        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ');
        $k = apps_find_key($db['openings'], $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'غير موجود'); }
        $db['openings'][$k]['status'] = ($db['openings'][$k]['status'] === 'open') ? 'closed' : 'open';
        $db['openings'][$k]['updated_at'] = time();
        $label = $db['openings'][$k]['status'] === 'open' ? 'مفتوح' : 'مغلق';
        if (save_data($h, $db)) send_json_response(true, "تم تحديث الحالة إلى: $label");
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    // =======================================================
    //  DELETE OPENING — removes opening + all its submissions
    // =======================================================
    case 'delete_opening': {
        apps_require_login();
        apps_require_admin();
        $id = trim($_POST['id'] ?? '');
        if ($id === '') send_json_response(false, 'معرف مطلوب');
        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ');
        $k = apps_find_key($db['openings'], $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'غير موجود'); }
        array_splice($db['openings'], $k, 1);
        $db['submissions'] = array_values(array_filter($db['submissions'], function($s) use ($id) {
            return ($s['opening_id'] ?? '') !== $id;
        }));
        if (save_data($h, $db)) send_json_response(true, 'تم حذف فتحة التقديم وكل الطلبات المرتبطة بها');
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    // =======================================================
    //  SUBMIT — user applies to an opening
    // =======================================================
    case 'submit': {
        apps_require_login();
        $opening_id = trim($_POST['opening_id'] ?? '');
        // Answers as JSON: { "0": "answer text", "1": "answer text", ... }
        $answers_raw = $_POST['answers'] ?? '{}';
        $answers = json_decode($answers_raw, true);
        if (!is_array($answers)) $answers = [];

        if ($opening_id === '') send_json_response(false, 'معرف الفتحة مطلوب');

        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ في التخزين');

        $ok = apps_find_key($db['openings'], $opening_id);
        if ($ok === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'فتحة التقديم غير موجودة'); }
        $opening = $db['openings'][$ok];

        if (($opening['status'] ?? 'open') !== 'open') {
            flock($h, LOCK_UN); fclose($h);
            send_json_response(false, 'فتحة التقديم مغلقة حالياً');
        }

        // Validate answers — each question must have a non-empty answer
        $questions = $opening['questions'] ?? [];
        $cleaned_answers = [];
        foreach ($questions as $i => $q) {
            $a = apps_clean($answers[(string)$i] ?? $answers[$i] ?? '', APPS_ANSWER_MAX);
            if ($a === '' || mb_strlen($a) < 5) {
                flock($h, LOCK_UN); fclose($h);
                send_json_response(false, 'يرجى الإجابة على جميع الأسئلة (5 أحرف على الأقل)');
            }
            $cleaned_answers[] = $a;
        }

        // Check for duplicate pending submission
        foreach ($db['submissions'] as $existing) {
            if (strcasecmp($existing['author'] ?? '', $username) !== 0) continue;
            if (($existing['opening_id'] ?? '') !== $opening_id) continue;
            if (($existing['status'] ?? '') === 'pending') {
                flock($h, LOCK_UN); fclose($h);
                send_json_response(false, 'لديك طلب قيد المراجعة لهذه الفتحة');
            }
        }

        $now = time();
        $submission = [
            'id'           => uniqid('sub_', true),
            'opening_id'   => $opening_id,
            'opening_title'=> $opening['title'] ?? '',
            'author'       => $username,
            'answers'      => $cleaned_answers,
            'status'       => 'pending',
            'review_note'  => '',
            'reviewer'     => null,
            'reviewed_at'  => null,
            'created_at'   => $now,
            'updated_at'   => $now,
        ];

        array_unshift($db['submissions'], $submission);
        if (save_data($h, $db)) {
            send_json_response(true, 'تم إرسال طلبك بنجاح');
        }
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل في الحفظ');
        break;
    }

    // =======================================================
    //  APPROVE / REJECT — admin reviews a submission
    // =======================================================
    case 'approve':
    case 'reject': {
        apps_require_login();
        apps_require_admin();
        $id   = trim($_POST['id'] ?? '');
        $note = apps_clean($_POST['note'] ?? '', APPS_NOTE_MAX);
        if ($id === '') send_json_response(false, 'معرف الطلب مطلوب');

        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ');
        $k = apps_find_key($db['submissions'], $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'الطلب غير موجود'); }
        if (($db['submissions'][$k]['status'] ?? '') !== 'pending') {
            flock($h, LOCK_UN); fclose($h);
            send_json_response(false, 'تمت مراجعة هذا الطلب مسبقاً');
        }

        $newStatus = ($action === 'approve') ? 'approved' : 'rejected';
        $db['submissions'][$k]['status']      = $newStatus;
        $db['submissions'][$k]['review_note'] = $note;
        $db['submissions'][$k]['reviewer']    = $username;
        $db['submissions'][$k]['reviewed_at'] = time();
        $db['submissions'][$k]['updated_at']  = time();

        $target = $db['submissions'][$k]['author'] ?? '';
        $openTitle = $db['submissions'][$k]['opening_title'] ?? 'طلب';

        if (save_data($h, $db)) {
            // Push notification to the applicant
            if ($target !== '') {
                $label = $newStatus === 'approved' ? 'تم قبول' : 'تم رفض';
                $text  = "$label طلبك ($openTitle)";
                if ($note !== '') $text .= " — $note";
                apps_push_notification($target, $text, 'applications.html');
            }
            send_json_response(true, $newStatus === 'approved' ? 'تمت الموافقة على الطلب' : 'تم رفض الطلب');
        }
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل في الحفظ');
        break;
    }

    // =======================================================
    //  DELETE SUBMISSION — admin or owner (pending only for owner)
    // =======================================================
    case 'delete_submission': {
        apps_require_login();
        $id = trim($_POST['id'] ?? '');
        if ($id === '') send_json_response(false, 'معرف مطلوب');
        list($db, $h) = apps_load_write();
        if ($h === null) send_json_response(false, 'خطأ');
        $k = apps_find_key($db['submissions'], $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'غير موجود'); }
        $isOwner = strcasecmp($db['submissions'][$k]['author'] ?? '', $username) === 0;
        if (!$isAdmin && !$isOwner) {
            flock($h, LOCK_UN); fclose($h);
            send_json_response(false, 'ليس لديك صلاحية الحذف');
        }
        if ($isOwner && !$isAdmin && ($db['submissions'][$k]['status'] ?? '') !== 'pending') {
            flock($h, LOCK_UN); fclose($h);
            send_json_response(false, 'لا يمكن حذف طلب تم البت فيه');
        }
        array_splice($db['submissions'], $k, 1);
        if (save_data($h, $db)) send_json_response(true, 'تم حذف الطلب');
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    default:
        send_json_response(false, 'إجراء غير صالح');
}
