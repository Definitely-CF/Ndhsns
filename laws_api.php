<?php
session_start();
require_once "db_helpers.php";

if (!function_exists('mb_strlen'))     { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr'))     { function mb_substr($s, $start, $length = null, $enc = null) { return $length === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$length); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }
if (!function_exists('mb_stripos'))    { function mb_stripos($h, $n, $o = 0, $e = null) { $h=strtolower((string)$h); $n=strtolower((string)$n); $r=strpos($h,$n,(int)$o); return $r === false ? false : $r; } }

// =====================================================================
//  Server Laws API
//
//  Data file: data/laws.json
//  Each law:
//  {
//    id, number, title, body, category, severity,
//    created_at, updated_at, author
//  }
//
//  Categories (free-form, admin chooses): general / police / gangs / chat / server / rp / etc.
//  Severity: low | medium | high
//
//  Public actions:  list
//  Admin actions:   create, update, delete, reorder
// =====================================================================

const LAW_TITLE_MAX    = 200;
const LAW_BODY_MAX     = 8000;
const LAW_NUMBER_MAX   = 20;
const LAW_CATEGORY_MAX = 60;
const LAWS_FILE        = 'data/laws.json';
const LAW_ALLOWED_SEVERITY = ['low', 'medium', 'high'];

// ---------- Session context ----------
$username  = $_SESSION["username"] ?? null;
$action    = $_POST["action"] ?? $_GET["action"] ?? "";
$user      = null;
$user_rank = 0;

if ($username) {
    list($users, $users_handle) = get_data(USERS_FILE, false);
    if ($users !== null) {
        flock($users_handle, LOCK_UN);
        fclose($users_handle);
        $user_key = find_user_key($users, $username);
        if ($user_key !== false) {
            $user = $users[$user_key];
            $user_rank = (int)($user["admin_rank"] ?? 0);
        }
    }
}

$is_admin = get_permission_level($user_rank) >= 2;

// ---------- Helpers ----------
function laws_clean($value, $maxLen) {
    $v = trim((string)$value);
    if ($maxLen > 0 && mb_strlen($v) > $maxLen) {
        $v = mb_substr($v, 0, $maxLen);
    }
    return $v;
}

function laws_load_writable() {
    if (!file_exists(LAWS_FILE)) {
        $dir = dirname(LAWS_FILE);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        @file_put_contents(LAWS_FILE, json_encode([], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
    $h = @fopen(LAWS_FILE, 'c+');
    if (!$h) return [null, null];
    @flock($h, LOCK_EX);
    rewind($h);
    $raw = stream_get_contents($h);
    $data = $raw ? json_decode($raw, true) : [];
    if (!is_array($data)) $data = [];
    return [$data, $h];
}

function laws_load_readonly() {
    if (!file_exists(LAWS_FILE)) return [];
    $raw = @file_get_contents(LAWS_FILE);
    $data = $raw ? json_decode($raw, true) : [];
    return is_array($data) ? $data : [];
}

function laws_save($data, $handle) {
    if (!$handle) return false;
    rewind($handle);
    ftruncate($handle, 0);
    $ok = fwrite($handle, json_encode(array_values($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
    fflush($handle);
    @flock($handle, LOCK_UN);
    @fclose($handle);
    return $ok;
}

function require_admin($is_admin) {
    if (!$is_admin) {
        send_json_response(false, "هذه العملية مخصصة للإدارة فقط");
    }
}

// ---------- Routes ----------
switch ($action) {
    case "list": {
        $laws = laws_load_readonly();
        // Sort by sort_order ASC, then created_at ASC for stable ordering.
        usort($laws, function($a, $b) {
            $sa = isset($a['sort_order']) ? (int)$a['sort_order'] : 0;
            $sb = isset($b['sort_order']) ? (int)$b['sort_order'] : 0;
            if ($sa !== $sb) return $sa <=> $sb;
            return ((int)($a['created_at'] ?? 0)) <=> ((int)($b['created_at'] ?? 0));
        });
        send_json_response(true, "تم جلب القوانين", [
            "laws"      => $laws,
            "is_admin"  => $is_admin,
            "total"     => count($laws),
        ]);
        break;
    }

    case "create": {
        require_admin($is_admin);
        if (!$username) send_json_response(false, "يجب تسجيل الدخول");

        $title    = laws_clean($_POST["title"]    ?? '', LAW_TITLE_MAX);
        $body     = laws_clean($_POST["body"]     ?? '', LAW_BODY_MAX);
        $number   = laws_clean($_POST["number"]   ?? '', LAW_NUMBER_MAX);
        $category = laws_clean($_POST["category"] ?? 'عام', LAW_CATEGORY_MAX);
        $severity = trim((string)($_POST["severity"] ?? 'medium'));
        if (!in_array($severity, LAW_ALLOWED_SEVERITY, true)) $severity = 'medium';

        if ($title === '' || $body === '') {
            send_json_response(false, "العنوان والمحتوى مطلوبان");
        }

        list($laws, $handle) = laws_load_writable();
        if ($handle === null) send_json_response(false, "تعذّر فتح ملف القوانين");

        $now = time();
        $newLaw = [
            'id'         => 'law_' . bin2hex(random_bytes(6)),
            'number'     => $number,
            'title'      => $title,
            'body'       => $body,
            'category'   => $category,
            'severity'   => $severity,
            'sort_order' => count($laws),
            'created_at' => $now,
            'updated_at' => $now,
            'author'     => $username,
        ];
        $laws[] = $newLaw;
        laws_save($laws, $handle);
        send_json_response(true, "تمت إضافة القانون", ["law" => $newLaw]);
        break;
    }

    case "update": {
        require_admin($is_admin);
        if (!$username) send_json_response(false, "يجب تسجيل الدخول");

        $id = trim((string)($_POST["id"] ?? ''));
        if ($id === '') send_json_response(false, "معرف القانون مطلوب");

        $title    = laws_clean($_POST["title"]    ?? '', LAW_TITLE_MAX);
        $body     = laws_clean($_POST["body"]     ?? '', LAW_BODY_MAX);
        $number   = laws_clean($_POST["number"]   ?? '', LAW_NUMBER_MAX);
        $category = laws_clean($_POST["category"] ?? 'عام', LAW_CATEGORY_MAX);
        $severity = trim((string)($_POST["severity"] ?? 'medium'));
        if (!in_array($severity, LAW_ALLOWED_SEVERITY, true)) $severity = 'medium';

        if ($title === '' || $body === '') {
            send_json_response(false, "العنوان والمحتوى مطلوبان");
        }

        list($laws, $handle) = laws_load_writable();
        if ($handle === null) send_json_response(false, "تعذّر فتح ملف القوانين");

        $found = false;
        foreach ($laws as &$law) {
            if (($law['id'] ?? '') === $id) {
                $law['title']      = $title;
                $law['body']       = $body;
                $law['number']     = $number;
                $law['category']   = $category;
                $law['severity']   = $severity;
                $law['updated_at'] = time();
                $found = true;
                break;
            }
        }
        unset($law);

        if (!$found) {
            @flock($handle, LOCK_UN); @fclose($handle);
            send_json_response(false, "لم يتم العثور على القانون");
        }

        laws_save($laws, $handle);
        send_json_response(true, "تم حفظ التعديلات");
        break;
    }

    case "delete": {
        require_admin($is_admin);
        if (!$username) send_json_response(false, "يجب تسجيل الدخول");

        $id = trim((string)($_POST["id"] ?? ''));
        if ($id === '') send_json_response(false, "معرف القانون مطلوب");

        list($laws, $handle) = laws_load_writable();
        if ($handle === null) send_json_response(false, "تعذّر فتح ملف القوانين");

        $newLaws = array_values(array_filter($laws, function($l) use ($id) {
            return ($l['id'] ?? '') !== $id;
        }));

        if (count($newLaws) === count($laws)) {
            @flock($handle, LOCK_UN); @fclose($handle);
            send_json_response(false, "لم يتم العثور على القانون");
        }

        laws_save($newLaws, $handle);
        send_json_response(true, "تم حذف القانون");
        break;
    }

    case "reorder": {
        require_admin($is_admin);
        if (!$username) send_json_response(false, "يجب تسجيل الدخول");

        $orderRaw = $_POST["order"] ?? '';
        $order = is_array($orderRaw) ? $orderRaw : json_decode((string)$orderRaw, true);
        if (!is_array($order)) send_json_response(false, "ترتيب غير صالح");

        list($laws, $handle) = laws_load_writable();
        if ($handle === null) send_json_response(false, "تعذّر فتح ملف القوانين");

        $rank = [];
        foreach ($order as $i => $id) {
            if (is_string($id) && $id !== '') $rank[$id] = $i;
        }

        foreach ($laws as &$law) {
            $lid = $law['id'] ?? '';
            if (isset($rank[$lid])) {
                $law['sort_order'] = $rank[$lid];
            }
        }
        unset($law);

        laws_save($laws, $handle);
        send_json_response(true, "تم حفظ الترتيب");
        break;
    }

    default:
        send_json_response(false, "إجراء غير صالح");
}
