<?php
session_start();
require_once 'db_helpers.php';

// mbstring polyfill for environments missing the extension
if (!function_exists('mb_strlen'))  { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr'))  { function mb_substr($s, $start, $length = null, $enc = null) { return $length === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$length); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }
if (!function_exists('mb_strpos'))  { function mb_strpos($h, $n, $o = 0, $e = null) { return strpos((string)$h, (string)$n, (int)$o); } }

// ============================================================
//  Complaints API – Enhanced (v2)
//  - Categories & priorities
//  - Input length validation + sanitisation
//  - Rate limiting (max pending / cooldown)
//  - Author self-actions (withdraw / edit)
//  - Stats endpoint for tab counters
//  - Fixed permission mismatch for "clear all"
//  - Stable JSON responses + consistent error messages
// ============================================================

// --- Constants ---------------------------------------------------
const CMP_MAX_REASON      = 150;
const CMP_MAX_ACCUSED     = 100;
const CMP_MAX_EXPLANATION = 5000;
const CMP_MAX_REPLY       = 2000;
const CMP_MAX_EVIDENCE    = 10;      // Max evidence links per complaint
const CMP_MAX_PENDING     = 3;       // Max active complaints per user
const CMP_COOLDOWN_SEC    = 60;      // Minimum seconds between complaint submissions
const CMP_EDIT_WINDOW_SEC = 15 * 60; // Time window to edit own complaint

const CMP_ALLOWED_CATEGORIES = [
    'rdm', 'vdm', 'dm', 'cheating', 'rule_break',
    'admin_abuse', 'bug', 'harassment', 'organization', 'gang', 'other'
];
const CMP_ALLOWED_PRIORITIES = ['low', 'medium', 'high'];

// --- Auth / action routing --------------------------------------
$action = $_POST['action'] ?? '';
$current_username = $_SESSION['username'] ?? null;
$current_actual_rank = (int)($_SESSION['admin_rank'] ?? 0);
$current_permission_level = get_permission_level($current_actual_rank);

$public_actions  = ['get_complaints', 'get_complaint_by_id', 'get_stats'];
$loggedIn_only   = ['create_complaint', 'add_reply', 'like_complaint',
                    'withdraw_complaint', 'edit_complaint', 'my_complaints'];

if (!in_array($action, $public_actions, true) && !$current_username) {
    send_json_response(false, 'غير مصرح لك بالدخول. يرجى تسجيل الدخول.');
}

function require_permission_level($r) {
    global $current_permission_level;
    if ($current_permission_level < $r) {
        send_json_response(false, 'رتبتك لا تسمح بهذا الإجراء.');
    }
}

// --- Utility helpers --------------------------------------------

/**
 * Safely trim + cap a string length.
 */
function cmp_clean_string($value, $maxLen) {
    $v = trim((string)$value);
    if ($maxLen > 0 && mb_strlen($v) > $maxLen) {
        $v = mb_substr($v, 0, $maxLen);
    }
    return $v;
}

function cmp_normalize_category($cat) {
    $cat = strtolower(trim((string)$cat));
    return in_array($cat, CMP_ALLOWED_CATEGORIES, true) ? $cat : 'other';
}

function cmp_normalize_priority($p) {
    $p = strtolower(trim((string)$p));
    return in_array($p, CMP_ALLOWED_PRIORITIES, true) ? $p : 'medium';
}

/**
 * Look up a user by username (case-insensitive). Returns null if not found.
 */
function cmp_find_user(array $users, $username) {
    $key = find_user_key($users, $username);
    return $key !== false ? $users[$key] : null;
}

/**
 * Build the author_details payload for a given username.
 */
function cmp_author_details(array $users, $username, $default_rank = 0) {
    $user = cmp_find_user($users, (string)$username);
    if ($user) {
        return [
            'username'   => $user['username'],
            'avatar'     => $user['profile_picture'] ?? 'uploads/avatars/default.png',
            'admin_rank' => (int)($user['admin_rank'] ?? 0)
        ];
    }
    return [
        'username'   => (string)$username,
        'avatar'     => 'uploads/avatars/default.png',
        'admin_rank' => (int)$default_rank
    ];
}

/**
 * Enrich a single complaint with author details + normalised defaults.
 */
function cmp_enrich(array $c, array $users) {
    $c['category']        = cmp_normalize_category($c['category']  ?? 'other');
    $c['priority']        = cmp_normalize_priority($c['priority'] ?? 'medium');
    $c['status']          = $c['status']   ?? 'pending';
    $c['is_locked']       = (bool)($c['is_locked'] ?? false);
    $c['is_public']       = (bool)($c['is_public'] ?? false);
    $c['allowed_repliers']= $c['allowed_repliers'] ?? [];
    $c['replies']         = $c['replies']  ?? [];
    $c['reactions']       = $c['reactions']?? [];
    $c['edited_at']       = $c['edited_at']?? null;

    $c['author_details'] = cmp_author_details($users, $c['complainant'], 0);

    if (!empty($c['replies'])) {
        $c['replies'] = array_map(function ($r) use ($users) {
            $r['author_details'] = cmp_author_details($users, $r['author'] ?? '', 1);
            return $r;
        }, $c['replies']);
    }
    return $c;
}

function get_full_complaint_data($complaint_id) {
    list($complaints, $h1) = get_data(COMPLAINTS_FILE);
    if ($h1) { flock($h1, LOCK_UN); fclose($h1); }
    $key = find_message_key_by_id($complaints, $complaint_id);
    if ($key === false) return null;

    list($users, $h2) = get_data(USERS_FILE);
    if ($h2) { flock($h2, LOCK_UN); fclose($h2); }

    return cmp_enrich($complaints[$key], $users ?: []);
}

// --- Action Router ----------------------------------------------
switch ($action) {
    // Public
    case 'get_complaints':       handle_get_complaints(); break;
    case 'get_complaint_by_id':  handle_get_complaint_by_id(); break;
    case 'get_stats':            handle_get_stats(); break;

    // Logged-in user
    case 'create_complaint':     handle_create_complaint($current_username); break;
    case 'add_reply':            handle_add_reply($current_username, $current_permission_level); break;
    case 'like_complaint':       handle_like_complaint($current_username); break;
    case 'withdraw_complaint':   handle_withdraw_complaint($current_username); break;
    case 'edit_complaint':       handle_edit_complaint($current_username); break;
    case 'my_complaints':        handle_my_complaints($current_username); break;

    // Admin
    case 'update_status':        require_permission_level(1); handle_update_status($current_username); break;
    case 'lock_complaint':       require_permission_level(1); handle_lock_complaint($current_username); break;
    case 'toggle_public':        require_permission_level(1); handle_toggle_public($current_username); break;
    case 'allow_user_reply':     require_permission_level(1); handle_allow_user_reply($current_username); break;
    case 'remove_allowed_user':  require_permission_level(1); handle_remove_allowed_user($current_username); break;
    case 'delete_complaint':     require_permission_level(3); handle_delete_complaint($current_username); break;
    case 'clear_complaints':     require_permission_level(4); handle_clear_complaints($current_username); break;

    default: send_json_response(false, 'إجراء غير صالح.');
}

// ============================================================
// Action handlers
// ============================================================

function handle_create_complaint($complainant) {
    $reason       = cmp_clean_string($_POST['reason']        ?? '', CMP_MAX_REASON);
    $accused      = cmp_clean_string($_POST['accused']       ?? '', CMP_MAX_ACCUSED);
    $explanation  = cmp_clean_string($_POST['explanation']   ?? '', CMP_MAX_EXPLANATION);
    $incident_date= cmp_clean_string($_POST['incident_date'] ?? '', 20);
    $evidence_str = cmp_clean_string($_POST['evidence_links']?? '', 2000);
    $category     = cmp_normalize_category($_POST['category'] ?? 'other');
    $priority     = cmp_normalize_priority($_POST['priority'] ?? 'medium');
    $rules_read   = filter_var($_POST['rules-read'] ?? false, FILTER_VALIDATE_BOOLEAN);

    // Validation
    if ($reason === '' || $accused === '' || $explanation === '' || $incident_date === '') {
        send_json_response(false, 'يرجى ملء جميع الحقول الإجبارية.');
    }
    if (!$rules_read) {
        send_json_response(false, 'يجب الإقرار بقراءة القوانين قبل تقديم الشكوى.');
    }
    if (mb_strlen($reason) < 4) {
        send_json_response(false, 'عنوان الشكوى قصير جداً (٤ أحرف على الأقل).');
    }
    if (mb_strlen($explanation) < 15) {
        send_json_response(false, 'الشرح قصير جداً، اكتب على الأقل 15 حرفاً.');
    }
    if (!preg_match('#^\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}$#', $incident_date)) {
        send_json_response(false, 'صيغة التاريخ غير صحيحة. استخدم YYYY/MM/DD.');
    }
    // Accept future date of incident? Disallow if > 24h in future.
    $ts = strtotime(str_replace('/', '-', $incident_date));
    if ($ts !== false && $ts - time() > 86400) {
        send_json_response(false, 'تاريخ الموقف في المستقبل، يرجى مراجعته.');
    }
    if (strcasecmp($complainant, $accused) === 0) {
        send_json_response(false, 'لا يمكنك تقديم شكوى ضد نفسك.');
    }
    // Basic username shape check (server names are latin + underscore + digits)
    if (!preg_match('/^[A-Za-z0-9_\-\. ]{2,}$/u', $accused)) {
        send_json_response(false, 'اسم المشتكى عليه غير صالح.');
    }

    // Evidence parsing
    $evidence_links = $evidence_str !== '' ? explode('|', $evidence_str) : [];
    if (count($evidence_links) > CMP_MAX_EVIDENCE) {
        send_json_response(false, 'تجاوزت الحد الأقصى لعدد الأدلة (' . CMP_MAX_EVIDENCE . ').');
    }
    $evidence_parts = []; $img = 1; $vid = 1;
    foreach ($evidence_links as $link) {
        $link = trim($link);
        if ($link === '') continue;
        if (!filter_var($link, FILTER_VALIDATE_URL)) continue;
        // Only accept http/https
        if (!preg_match('#^https?://#i', $link)) continue;
        $is_video = (bool)preg_match('/(youtube\.com|youtu\.be|streamable\.com|twitch\.tv|medal\.tv|vimeo\.com)/i', $link);
        $label = $is_video ? ('فيديو ' . $vid++) : ('صورة ' . $img++);
        $evidence_parts[] = $label . ': ' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
    }
    $combined_evidence = !empty($evidence_parts) ? implode(' | ', $evidence_parts) : 'لا يوجد دليل مقدم.';

    // Rate limiting
    list($complaints, $handle) = get_data(COMPLAINTS_FILE, true);
    if ($complaints === null) send_json_response(false, 'تعذر الوصول إلى قاعدة البيانات.');

    $userPending = 0; $lastTs = 0;
    foreach ($complaints as $c) {
        if (isset($c['complainant']) && strcasecmp($c['complainant'], $complainant) === 0) {
            $lastTs = max($lastTs, (int)($c['timestamp'] ?? 0));
            $st = $c['status'] ?? 'pending';
            if ($st === 'pending' || $st === 'on_hold') $userPending++;
        }
    }
    if ($userPending >= CMP_MAX_PENDING) {
        if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
        send_json_response(false, 'لديك بالفعل ' . CMP_MAX_PENDING . ' شكاوى قيد المراجعة، يرجى الانتظار حتى معالجتها.');
    }
    if ($lastTs && (time() - $lastTs) < CMP_COOLDOWN_SEC) {
        $wait = CMP_COOLDOWN_SEC - (time() - $lastTs);
        if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
        send_json_response(false, "يرجى الانتظار {$wait} ثانية قبل تقديم شكوى جديدة.");
    }

    $new_complaint = [
        'id'                  => uniqid('comp_', true),
        'title'               => htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'),
        'complainant'         => $complainant,
        'accused'             => htmlspecialchars($accused, ENT_QUOTES, 'UTF-8'),
        'explanation'         => htmlspecialchars($explanation, ENT_QUOTES, 'UTF-8'),
        'incident_date'       => htmlspecialchars($incident_date, ENT_QUOTES, 'UTF-8'),
        'category'            => $category,
        'priority'            => $priority,
        'evidence'            => $combined_evidence,
        'timestamp'           => time(),
        'edited_at'           => null,
        'status'              => 'pending',
        'is_locked'           => false,
        'reactions'           => [],
        'processed_by'        => null,
        'processed_timestamp' => null,
        'replies'             => [],
        'is_public'           => false,
        'allowed_repliers'    => []
    ];

    array_unshift($complaints, $new_complaint);
    save_data($handle, $complaints);

    log_admin_action($complainant, 'تقديم شكوى جديدة', $accused, "معرف: {$new_complaint['id']}, فئة: {$category}");

    send_json_response(true, 'تم تقديم شكواك بنجاح، ستتم مراجعتها قريباً.', [
        'complaint_id' => $new_complaint['id']
    ]);
}

function handle_get_complaints() {
    $status_filter = $_POST['status'] ?? 'pending';
    $category      = cmp_normalize_category($_POST['category'] ?? 'all');
    $search_raw    = cmp_clean_string($_POST['search'] ?? '', 120);
    $sort          = $_POST['sort'] ?? 'newest';

    if (!in_array($status_filter, ['pending', 'accepted', 'rejected', 'all'], true)) {
        $status_filter = 'pending';
    }
    // Only allow category filter when ALL or a valid category is supplied
    $apply_category = (isset($_POST['category']) && $_POST['category'] !== '' && $_POST['category'] !== 'all');

    list($complaints, $ch) = get_data(COMPLAINTS_FILE);
    if ($ch) { flock($ch, LOCK_UN); fclose($ch); }
    list($users, $uh) = get_data(USERS_FILE);
    if ($uh) { flock($uh, LOCK_UN); fclose($uh); }

    if ($complaints === null || $users === null) {
        send_json_response(false, 'خطأ في قراءة ملفات البيانات.');
    }

    $search = $search_raw !== '' ? mb_strtolower($search_raw) : '';

    $filtered = array_filter($complaints, function ($c) use ($status_filter, $apply_category, $category, $search) {
        $st = $c['status'] ?? 'pending';
        if ($status_filter === 'pending' && !in_array($st, ['pending', 'on_hold'], true)) return false;
        if ($status_filter !== 'pending' && $status_filter !== 'all' && $st !== $status_filter) return false;

        if ($apply_category) {
            $cc = cmp_normalize_category($c['category'] ?? 'other');
            if ($cc !== $category) return false;
        }
        if ($search !== '') {
            $haystack = mb_strtolower(
                ($c['title'] ?? '') . ' ' .
                ($c['complainant'] ?? '') . ' ' .
                ($c['accused'] ?? '') . ' ' .
                ($c['explanation'] ?? '')
            );
            if (mb_strpos($haystack, $search) === false) return false;
        }
        return true;
    });

    // Sort
    usort($filtered, function ($a, $b) use ($sort) {
        $aS = $a['status'] ?? 'pending';
        $bS = $b['status'] ?? 'pending';
        // on_hold always on top within pending-set
        if ($aS === 'on_hold' && $bS !== 'on_hold') return -1;
        if ($aS !== 'on_hold' && $bS === 'on_hold') return 1;
        if ($sort === 'oldest') {
            return ($a['timestamp'] ?? 0) <=> ($b['timestamp'] ?? 0);
        }
        if ($sort === 'most_liked') {
            $al = count($a['reactions'] ?? []);
            $bl = count($b['reactions'] ?? []);
            if ($al !== $bl) return $bl <=> $al;
        }
        if ($sort === 'most_replies') {
            $ar = count($a['replies'] ?? []);
            $br = count($b['replies'] ?? []);
            if ($ar !== $br) return $br <=> $ar;
        }
        // newest (default)
        return ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0);
    });

    $enriched = array_map(function ($c) use ($users) { return cmp_enrich($c, $users); }, $filtered);
    send_json_response(true, 'تم جلب الشكاوي', array_values($enriched));
}

function handle_get_complaint_by_id() {
    $complaint_id = $_POST['complaint_id'] ?? '';
    if (empty($complaint_id)) send_json_response(false, 'معرف الشكوى مفقود.');
    $complaint = get_full_complaint_data($complaint_id);
    if ($complaint) send_json_response(true, 'تم جلب الشكوى', $complaint);
    else send_json_response(false, 'لم يتم العثور على الشكوى.');
}

function handle_get_stats() {
    list($complaints, $ch) = get_data(COMPLAINTS_FILE);
    if ($ch) { flock($ch, LOCK_UN); fclose($ch); }
    $complaints = $complaints ?: [];

    $stats = ['pending' => 0, 'accepted' => 0, 'rejected' => 0, 'on_hold' => 0, 'total' => 0];
    $categories = [];
    foreach ($complaints as $c) {
        $st = $c['status'] ?? 'pending';
        if ($st === 'on_hold') { $stats['on_hold']++; $stats['pending']++; }
        elseif (isset($stats[$st])) { $stats[$st]++; }
        else { $stats['pending']++; }
        $stats['total']++;
        $cat = cmp_normalize_category($c['category'] ?? 'other');
        $categories[$cat] = ($categories[$cat] ?? 0) + 1;
    }
    send_json_response(true, 'stats', ['status' => $stats, 'categories' => $categories]);
}

function handle_my_complaints($username) {
    list($complaints, $ch) = get_data(COMPLAINTS_FILE);
    if ($ch) { flock($ch, LOCK_UN); fclose($ch); }
    list($users, $uh) = get_data(USERS_FILE);
    if ($uh) { flock($uh, LOCK_UN); fclose($uh); }
    $mine = array_filter($complaints ?: [], function ($c) use ($username) {
        return isset($c['complainant']) && strcasecmp($c['complainant'], $username) === 0;
    });
    usort($mine, fn($a, $b) => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
    $out = array_map(fn($c) => cmp_enrich($c, $users ?: []), $mine);
    send_json_response(true, 'my complaints', array_values($out));
}

function handle_like_complaint($liker) {
    $complaint_id = $_POST['complaint_id'] ?? '';
    $reaction = $_POST['reaction_type'] ?? 'heart';
    $allowed = ['heart', 'laugh', 'clap', 'like'];
    if (!in_array($reaction, $allowed, true)) $reaction = 'heart';
    if (empty($complaint_id)) send_json_response(false, 'معرف الشكوى غير صالح.');

    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $complaint_id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $c = &$complaints[$key];
    if (strcasecmp($liker, $c['complainant']) === 0) {
        save_data($h, $complaints);
        send_json_response(false, 'لا يمكنك التفاعل مع شكواك.');
    }
    $c['reactions'] = $c['reactions'] ?? [];
    $idx = -1;
    foreach ($c['reactions'] as $i => $r) {
        if (strcasecmp($r['username'] ?? '', $liker) === 0) { $idx = $i; break; }
    }
    $act = 'added';
    if ($idx !== -1) {
        if (($c['reactions'][$idx]['type'] ?? '') === $reaction) {
            array_splice($c['reactions'], $idx, 1);
            $act = 'removed';
        } else {
            $c['reactions'][$idx]['type'] = $reaction;
            $act = 'changed';
        }
    } else {
        $c['reactions'][] = ['username' => $liker, 'type' => $reaction];
    }
    save_data($h, $complaints);

    // Notification on first "add"
    list($users, $uh) = get_data(USERS_FILE, true);
    if ($uh) {
        if (function_exists('recalculate_total_likes')) {
            recalculate_total_likes($users, $c['complainant']);
        }
        if ($act === 'added') {
            $emo = ['laugh' => '😂', 'clap' => '👏', 'heart' => '❤️', 'like' => '👍'][$reaction] ?? '👍';
            add_notification($users, $c['complainant'], 'reaction',
                "أبدى {$liker} إعجابه بشكواك: " . $c['title'] . " بـ {$emo}",
                "complaints.html?id={$complaint_id}");
        }
        save_data($uh, $users);
    }

    $summary = [];
    foreach ($c['reactions'] as $r) {
        $t = $r['type'] ?? 'heart';
        $summary[$t] = ($summary[$t] ?? 0) + 1;
    }
    send_json_response(true, 'تم تحديث التفاعل.', [
        'reactions'     => $summary,
        'user_reaction' => $act === 'removed' ? null : $reaction,
        'action'        => $act,
        'total'         => array_sum($summary)
    ]);
}

function handle_add_reply($user, $perm_level) {
    $complaint_id = $_POST['complaint_id'] ?? '';
    $content = cmp_clean_string($_POST['reply_content'] ?? '', CMP_MAX_REPLY);
    if ($complaint_id === '' || $content === '') send_json_response(false, 'الرد أو معرف الشكوى فارغ.');
    if (mb_strlen($content) < 2)                 send_json_response(false, 'الرد قصير جداً.');

    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $complaint_id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }

    $c = &$complaints[$key];
    $is_admin = $perm_level >= 1;
    $is_owner = strcasecmp($c['complainant'] ?? '', $user) === 0;
    $is_public = $c['is_public'] ?? false;
    $is_allowed = isset($c['allowed_repliers']) && in_array($user, $c['allowed_repliers'], true);

    if (!$is_admin && !$is_owner && !$is_public && !$is_allowed) {
        save_data($h, $complaints);
        send_json_response(false, 'لست مخولاً بالرد على هذه الشكوى.');
    }
    if (($c['is_locked'] ?? false) && !$is_admin) {
        save_data($h, $complaints);
        send_json_response(false, 'هذه الشكوى مغلقة ولا يمكن إضافة ردود جديدة.');
    }

    $reply = [
        'id'        => uniqid('reply_', true),
        'author'    => $user,
        'content'   => htmlspecialchars($content, ENT_QUOTES, 'UTF-8'),
        'timestamp' => time()
    ];
    $c['replies'][] = $reply;
    save_data($h, $complaints);

    // Notify owner & admin-replier about other participants
    list($users, $uh) = get_data(USERS_FILE, true);
    if ($uh) {
        $link = "complaints.html?id={$complaint_id}";
        if (!$is_owner) {
            add_notification($users, $c['complainant'], 'complaint_reply',
                "قام {$user} بالرد على شكواك '{$c['title']}'", $link);
        }
        save_data($uh, $users);
    }

    send_json_response(true, 'تم إضافة الرد بنجاح.', ['complaint' => get_full_complaint_data($complaint_id)]);
}

function handle_update_status($admin) {
    $complaint_id = $_POST['complaint_id'] ?? '';
    $new_status = $_POST['status'] ?? '';
    if (empty($complaint_id) || !in_array($new_status, ['accepted', 'rejected', 'on_hold'], true)) {
        send_json_response(false, 'بيانات غير كافية أو حالة غير صالحة.');
    }
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $complaint_id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }

    $complaints[$key]['status']              = $new_status;
    $complaints[$key]['processed_by']        = $admin;
    $complaints[$key]['processed_timestamp'] = time();
    if ($new_status !== 'on_hold') $complaints[$key]['is_locked'] = true;
    save_data($h, $complaints);

    list($users, $uh) = get_data(USERS_FILE, true);
    if ($uh) {
        $map = ['accepted' => 'قبول', 'rejected' => 'رفض', 'on_hold' => 'وضعها في الحسبان'];
        add_notification($users, $complaints[$key]['complainant'], 'complaint_status',
            "تم {$map[$new_status]} شكواك '{$complaints[$key]['title']}' بواسطة {$admin}",
            "complaints.html?id={$complaint_id}");
        save_data($uh, $users);
    }
    log_admin_action($admin, "تغيير حالة شكوى إلى {$new_status}", $complaints[$key]['complainant'], "معرف: {$complaint_id}");
    send_json_response(true, 'تم تحديث حالة الشكوى.', ['complaint' => get_full_complaint_data($complaint_id)]);
}

function handle_lock_complaint($admin) {
    $id = $_POST['complaint_id'] ?? '';
    if ($id === '') send_json_response(false, 'معرف الشكوى مفقود.');
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $complaints[$key]['is_locked'] = !($complaints[$key]['is_locked'] ?? false);
    save_data($h, $complaints);
    log_admin_action($admin, ($complaints[$key]['is_locked'] ? 'قفل' : 'فتح') . ' شكوى',
        $complaints[$key]['complainant'], "معرف: {$id}");
    send_json_response(true, 'تم تحديث حالة القفل.', ['complaint' => get_full_complaint_data($id)]);
}

function handle_toggle_public($admin) {
    $id = $_POST['complaint_id'] ?? '';
    if ($id === '') send_json_response(false, 'معرف الشكوى مفقود.');
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $complaints[$key]['is_public'] = !($complaints[$key]['is_public'] ?? false);
    save_data($h, $complaints);
    log_admin_action($admin,
        $complaints[$key]['is_public'] ? 'فتح الردود للجميع' : 'إغلاق الردود للجميع',
        $complaints[$key]['complainant'], "معرف: {$id}");
    send_json_response(true, 'تم تحديث صلاحية الرد للجميع.', ['complaint' => get_full_complaint_data($id)]);
}

function handle_allow_user_reply($admin) {
    $id = $_POST['complaint_id'] ?? '';
    $user = trim($_POST['username'] ?? '');
    if ($id === '' || $user === '') send_json_response(false, 'بيانات غير كافية.');

    // Validate user exists
    list($users, $uh) = get_data(USERS_FILE);
    if ($uh) { flock($uh, LOCK_UN); fclose($uh); }
    if (find_user_key($users ?: [], $user) === false) {
        send_json_response(false, 'المستخدم غير موجود في قاعدة البيانات.');
    }

    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $complaints[$key]['allowed_repliers'] = $complaints[$key]['allowed_repliers'] ?? [];
    $already = false;
    foreach ($complaints[$key]['allowed_repliers'] as $u) {
        if (strcasecmp($u, $user) === 0) { $already = true; break; }
    }
    if (!$already) $complaints[$key]['allowed_repliers'][] = $user;
    save_data($h, $complaints);
    log_admin_action($admin, "السماح بالرد لـ {$user}", $complaints[$key]['complainant'], "معرف: {$id}");
    send_json_response(true, "تم السماح لـ {$user} بالرد.", ['complaint' => get_full_complaint_data($id)]);
}

function handle_remove_allowed_user($admin) {
    $id = $_POST['complaint_id'] ?? '';
    $user = trim($_POST['username'] ?? '');
    if ($id === '' || $user === '') send_json_response(false, 'بيانات غير كافية.');
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    if (isset($complaints[$key]['allowed_repliers'])) {
        $complaints[$key]['allowed_repliers'] = array_values(array_filter(
            $complaints[$key]['allowed_repliers'],
            fn($u) => strcasecmp($u, $user) !== 0
        ));
    }
    save_data($h, $complaints);
    log_admin_action($admin, "إزالة السماح بالرد من {$user}", $complaints[$key]['complainant'], "معرف: {$id}");
    send_json_response(true, "تم إزالة صلاحية الرد من {$user}.", ['complaint' => get_full_complaint_data($id)]);
}

function handle_delete_complaint($admin) {
    $id = $_POST['complaint_id'] ?? '';
    if ($id === '') send_json_response(false, 'معرف الشكوى مفقود.');
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $gone = $complaints[$key];
    array_splice($complaints, $key, 1);
    if (save_data($h, $complaints)) {
        log_admin_action($admin, 'حذف شكوى', $gone['complainant'], "معرف: {$id}, ضد: {$gone['accused']}");
        send_json_response(true, 'تم حذف الشكوى بنجاح.');
    }
    send_json_response(false, 'فشل حفظ البيانات بعد الحذف.');
}

function handle_clear_complaints($admin) {
    $status = $_POST['status'] ?? '';
    if (!in_array($status, ['pending', 'accepted', 'rejected'], true)) {
        send_json_response(false, 'حالة الشكاوي المحددة للحذف غير صالحة.');
    }
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $keep = array_values(array_filter($complaints ?: [], function ($c) use ($status) {
        $st = $c['status'] ?? 'pending';
        if ($status === 'pending') return !in_array($st, ['pending', 'on_hold'], true);
        return $st !== $status;
    }));
    if (save_data($h, $keep)) {
        $label = ['pending' => 'الحالية وقيد الحسبان', 'accepted' => 'المقبولة', 'rejected' => 'المرفوضة'][$status];
        log_admin_action($admin, "حذف جميع الشكاوي ({$label})");
        send_json_response(true, "تم حذف جميع الشكاوي {$label} بنجاح.");
    }
    send_json_response(false, 'فشل حفظ البيانات بعد الحذف.');
}

// ---- Author self-actions ---------------------------------------

function handle_withdraw_complaint($user) {
    $id = $_POST['complaint_id'] ?? '';
    if ($id === '') send_json_response(false, 'معرف الشكوى مفقود.');
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $c = $complaints[$key];
    if (strcasecmp($c['complainant'] ?? '', $user) !== 0) {
        save_data($h, $complaints);
        send_json_response(false, 'لا يمكنك سحب شكوى ليست لك.');
    }
    if (($c['status'] ?? 'pending') !== 'pending') {
        save_data($h, $complaints);
        send_json_response(false, 'لا يمكن سحب الشكاوى التي تمت معالجتها.');
    }
    if (!empty($c['replies'])) {
        save_data($h, $complaints);
        send_json_response(false, 'لا يمكن سحب الشكوى بعد وجود ردود عليها.');
    }
    array_splice($complaints, $key, 1);
    save_data($h, $complaints);
    log_admin_action($user, 'سحب شكواه', $c['accused'] ?? '', "معرف: {$id}");
    send_json_response(true, 'تم سحب شكواك بنجاح.');
}

function handle_edit_complaint($user) {
    $id = $_POST['complaint_id'] ?? '';
    if ($id === '') send_json_response(false, 'معرف الشكوى مفقود.');
    list($complaints, $h) = get_data(COMPLAINTS_FILE, true);
    $key = find_message_key_by_id($complaints, $id);
    if ($key === false) { save_data($h, $complaints); send_json_response(false, 'لم يتم العثور على الشكوى.'); }
    $c = &$complaints[$key];
    if (strcasecmp($c['complainant'] ?? '', $user) !== 0) {
        save_data($h, $complaints);
        send_json_response(false, 'لا يمكنك تعديل شكوى ليست لك.');
    }
    if (($c['status'] ?? 'pending') !== 'pending' || !empty($c['replies'])) {
        save_data($h, $complaints);
        send_json_response(false, 'لا يمكن تعديل الشكوى الآن.');
    }
    if (time() - (int)($c['timestamp'] ?? 0) > CMP_EDIT_WINDOW_SEC) {
        save_data($h, $complaints);
        send_json_response(false, 'انتهت فترة السماح بتعديل الشكوى.');
    }

    $explanation = cmp_clean_string($_POST['explanation'] ?? '', CMP_MAX_EXPLANATION);
    if (mb_strlen($explanation) < 15) {
        save_data($h, $complaints);
        send_json_response(false, 'الشرح قصير جداً.');
    }
    if (isset($_POST['reason'])) {
        $reason = cmp_clean_string($_POST['reason'], CMP_MAX_REASON);
        if (mb_strlen($reason) >= 4) {
            $c['title'] = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
        }
    }
    if (isset($_POST['category'])) $c['category'] = cmp_normalize_category($_POST['category']);
    if (isset($_POST['priority'])) $c['priority'] = cmp_normalize_priority($_POST['priority']);
    $c['explanation'] = htmlspecialchars($explanation, ENT_QUOTES, 'UTF-8');
    $c['edited_at']   = time();
    save_data($h, $complaints);
    send_json_response(true, 'تم تعديل الشكوى بنجاح.', ['complaint' => get_full_complaint_data($id)]);
}
