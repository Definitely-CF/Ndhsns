<?php
session_start();
require_once "db_helpers.php";

if (!function_exists('mb_strlen'))     { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr'))     { function mb_substr($s, $start, $length = null, $enc = null) { return $length === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$length); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }

// =====================================================================
//  Elite Shop API
//
//  - Items registry (managed by admins) — data/shop_items.json
//  - Purchase requests (created by users) — data/shop_requests.json
//
//  Items schema:
//  { id, name, description, price, old_price, category, icon, tag,
//    status (active|hidden), created_at, updated_at, created_by }
//
//  Requests schema:
//  { id, item_id, item_name, price, author, contact, message,
//    status (pending|approved|rejected), review_note, reviewer,
//    reviewed_at, created_at }
// =====================================================================

const SHOP_NAME_MAX     = 120;
const SHOP_DESC_MAX     = 2000;
const SHOP_CONTACT_MAX  = 200;
const SHOP_MESSAGE_MAX  = 1000;
const SHOP_NOTE_MAX     = 1500;

define('SHOP_ITEMS_FILE',   'data/shop_items.json');
define('SHOP_REQUESTS_FILE','data/shop_requests.json');

function shop_is_admin($rank) {
    return get_permission_level((int)$rank) >= 2;
}

function shop_clean($v, $max) {
    $v = trim((string)$v);
    return ($max > 0 && mb_strlen($v) > $max) ? mb_substr($v, 0, $max) : $v;
}

function shop_load_items($writeLock = false) {
    list($d, $h) = get_data(SHOP_ITEMS_FILE, $writeLock);
    if (!is_array($d)) $d = [];
    if (!$writeLock && $h) { flock($h, LOCK_UN); fclose($h); $h = null; }
    return [$d, $h];
}
function shop_load_requests($writeLock = false) {
    list($d, $h) = get_data(SHOP_REQUESTS_FILE, $writeLock);
    if (!is_array($d)) $d = [];
    if (!$writeLock && $h) { flock($h, LOCK_UN); fclose($h); $h = null; }
    return [$d, $h];
}

function shop_find_key(&$arr, $id) {
    foreach ($arr as $k => $v) if (($v['id'] ?? '') === $id) return $k;
    return false;
}

function shop_enrich_author(&$item) {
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

function shop_push_notification($target_username, $text, $link) {
    list($users, $h) = get_data(USERS_FILE, true);
    if ($users === null) return;
    add_notification($users, $target_username, 'shop', $text, $link);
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
$isAdmin = shop_is_admin($user_rank);

function shop_require_login() {
    global $username;
    if (!$username) send_json_response(false, 'يجب تسجيل الدخول أولاً');
}
function shop_require_admin() {
    global $isAdmin;
    if (!$isAdmin) send_json_response(false, 'صلاحيات إدارية مطلوبة');
}

// ---------- Action dispatch ----------
switch ($action) {

    // =======================================================
    //  LIST_ITEMS — for shop.html (everyone)
    //  Admins see hidden ones too
    // =======================================================
    case 'list_items': {
        list($items, ) = shop_load_items(false);
        $out = [];
        foreach ($items as $it) {
            if (!$isAdmin && (($it['status'] ?? 'active') !== 'active')) continue;
            $out[] = $it;
        }
        // Newest first
        usort($out, function($a, $b) { return ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0); });
        send_json_response(true, 'OK', [
            'items'        => $out,
            'is_admin'     => $isAdmin,
            'current_user' => $user ? ['username' => $user['username'], 'admin_rank' => $user_rank] : null,
        ]);
        break;
    }

    // =======================================================
    //  CREATE_ITEM
    // =======================================================
    case 'create_item': {
        shop_require_login(); shop_require_admin();
        $name = shop_clean($_POST['name'] ?? '', SHOP_NAME_MAX);
        $desc = shop_clean($_POST['description'] ?? '', SHOP_DESC_MAX);
        $price = max(0, (int)($_POST['price'] ?? 0));
        $old_price = max(0, (int)($_POST['old_price'] ?? 0));
        $category = shop_clean($_POST['category'] ?? 'other', 40);
        $icon = shop_clean($_POST['icon'] ?? 'fa-cube', 60);
        $tag  = shop_clean($_POST['tag']  ?? '', 30);
        $status = in_array($_POST['status'] ?? 'active', ['active','hidden'], true) ? $_POST['status'] : 'active';

        if ($name === '' || mb_strlen($name) < 2) send_json_response(false, 'اسم المنتج قصير');
        if ($price <= 0) send_json_response(false, 'يرجى إدخال سعر صحيح');

        list($items, $h) = shop_load_items(true);
        if ($h === null) send_json_response(false, 'خطأ في التخزين');
        $now = time();
        $it = [
            'id'          => uniqid('itm_', true),
            'name'        => htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
            'description' => $desc,
            'price'       => $price,
            'old_price'   => $old_price ?: null,
            'category'    => $category,
            'icon'        => $icon,
            'tag'         => $tag,
            'status'      => $status,
            'created_at'  => $now,
            'updated_at'  => $now,
            'created_by'  => $username,
        ];
        array_unshift($items, $it);
        if (save_data($h, $items)) send_json_response(true, 'تمت إضافة المنتج', ['item_id' => $it['id']]);
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل الحفظ');
        break;
    }

    // =======================================================
    //  UPDATE_ITEM
    // =======================================================
    case 'update_item': {
        shop_require_login(); shop_require_admin();
        $id = trim($_POST['id'] ?? '');
        if ($id === '') send_json_response(false, 'معرف المنتج مطلوب');
        list($items, $h) = shop_load_items(true);
        if ($h === null) send_json_response(false, 'خطأ');
        $k = shop_find_key($items, $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'المنتج غير موجود'); }

        if (isset($_POST['name']))        $items[$k]['name']        = htmlspecialchars(shop_clean($_POST['name'], SHOP_NAME_MAX), ENT_QUOTES, 'UTF-8');
        if (isset($_POST['description'])) $items[$k]['description'] = shop_clean($_POST['description'], SHOP_DESC_MAX);
        if (isset($_POST['price']))       $items[$k]['price']       = max(0, (int)$_POST['price']);
        if (isset($_POST['old_price']))   $items[$k]['old_price']   = ((int)$_POST['old_price']) ?: null;
        if (isset($_POST['category']))    $items[$k]['category']    = shop_clean($_POST['category'], 40);
        if (isset($_POST['icon']))        $items[$k]['icon']        = shop_clean($_POST['icon'], 60);
        if (isset($_POST['tag']))         $items[$k]['tag']         = shop_clean($_POST['tag'], 30);
        if (isset($_POST['status']) && in_array($_POST['status'], ['active','hidden'], true)) $items[$k]['status'] = $_POST['status'];
        $items[$k]['updated_at'] = time();

        if (save_data($h, $items)) send_json_response(true, 'تم تحديث المنتج');
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    // =======================================================
    //  DELETE_ITEM
    // =======================================================
    case 'delete_item': {
        shop_require_login(); shop_require_admin();
        $id = trim($_POST['id'] ?? '');
        if ($id === '') send_json_response(false, 'معرف مطلوب');
        list($items, $h) = shop_load_items(true);
        if ($h === null) send_json_response(false, 'خطأ');
        $k = shop_find_key($items, $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'غير موجود'); }
        array_splice($items, $k, 1);
        if (save_data($h, $items)) send_json_response(true, 'تم الحذف');
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    // =======================================================
    //  CREATE_REQUEST — user requests to buy an item
    // =======================================================
    case 'create_request': {
        shop_require_login();
        $item_id = trim($_POST['item_id'] ?? '');
        $contact = shop_clean($_POST['contact'] ?? '', SHOP_CONTACT_MAX);
        $message = shop_clean($_POST['message'] ?? '', SHOP_MESSAGE_MAX);
        if ($item_id === '') send_json_response(false, 'معرف المنتج مطلوب');
        if (mb_strlen($contact) < 3) send_json_response(false, 'يرجى إدخال طريقة تواصل صحيحة');

        list($items, ) = shop_load_items(false);
        $ki = shop_find_key($items, $item_id);
        if ($ki === false) send_json_response(false, 'المنتج غير موجود');
        $it = $items[$ki];
        if (($it['status'] ?? 'active') !== 'active') send_json_response(false, 'هذا المنتج غير متاح حالياً');

        list($reqs, $h) = shop_load_requests(true);
        if ($h === null) send_json_response(false, 'خطأ في التخزين');

        // Block duplicate pending request from same user for same item
        foreach ($reqs as $r) {
            if (strcasecmp($r['author'] ?? '', $username) !== 0) continue;
            if (($r['item_id'] ?? '') !== $item_id) continue;
            if (($r['status'] ?? '') === 'pending') {
                flock($h, LOCK_UN); fclose($h);
                send_json_response(false, 'لديك طلب شراء سابق قيد المراجعة لهذا المنتج');
            }
        }

        $now = time();
        $req = [
            'id'          => uniqid('req_', true),
            'item_id'     => $item_id,
            'item_name'   => $it['name']  ?? '',
            'item_icon'   => $it['icon']  ?? 'fa-cube',
            'price'       => (int)($it['price'] ?? 0),
            'author'      => $username,
            'contact'     => $contact,
            'message'     => $message,
            'status'      => 'pending',
            'review_note' => '',
            'reviewer'    => null,
            'reviewed_at' => null,
            'created_at'  => $now,
        ];
        array_unshift($reqs, $req);
        if (save_data($h, $reqs)) send_json_response(true, 'تم إرسال طلب الشراء بنجاح. سيتم مراجعته من قبل الإدارة.', ['request_id' => $req['id']]);
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    // =======================================================
    //  LIST_REQUESTS — admins see all, users see their own
    // =======================================================
    case 'list_requests': {
        shop_require_login();
        list($reqs, ) = shop_load_requests(false);
        $statusF = trim($_GET['status'] ?? $_POST['status'] ?? 'all');
        $out = [];
        foreach ($reqs as $r) {
            if (!$isAdmin && strcasecmp($r['author'] ?? '', $username) !== 0) continue;
            if ($statusF !== '' && $statusF !== 'all' && ($r['status'] ?? '') !== $statusF) continue;
            shop_enrich_author($r);
            $out[] = $r;
        }
        usort($out, function($a, $b) {
            $rank = function($s) { return $s === 'pending' ? 0 : ($s === 'approved' ? 1 : 2); };
            $ra = $rank($a['status'] ?? '');
            $rb = $rank($b['status'] ?? '');
            if ($ra !== $rb) return $ra - $rb;
            return ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0);
        });

        $totals = ['total'=>0,'pending'=>0,'approved'=>0,'rejected'=>0];
        foreach ($out as $r) {
            $totals['total']++;
            $st = $r['status'] ?? 'pending';
            if (isset($totals[$st])) $totals[$st]++;
        }

        send_json_response(true, 'OK', [
            'requests'  => $out,
            'is_admin'  => $isAdmin,
            'totals'    => $totals,
        ]);
        break;
    }

    // =======================================================
    //  APPROVE / REJECT request
    // =======================================================
    case 'approve_request':
    case 'reject_request': {
        shop_require_login(); shop_require_admin();
        $id = trim($_POST['id'] ?? '');
        $note = shop_clean($_POST['note'] ?? '', SHOP_NOTE_MAX);
        if ($id === '') send_json_response(false, 'المعرف مطلوب');

        list($reqs, $h) = shop_load_requests(true);
        if ($h === null) send_json_response(false, 'خطأ');
        $k = shop_find_key($reqs, $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'غير موجود'); }
        if (($reqs[$k]['status'] ?? '') !== 'pending') {
            flock($h, LOCK_UN); fclose($h);
            send_json_response(false, 'تمت مراجعة هذا الطلب مسبقاً');
        }

        $newStatus = ($action === 'approve_request') ? 'approved' : 'rejected';
        $reqs[$k]['status']      = $newStatus;
        $reqs[$k]['review_note'] = $note;
        $reqs[$k]['reviewer']    = $username;
        $reqs[$k]['reviewed_at'] = time();

        $target   = $reqs[$k]['author']    ?? '';
        $itemName = $reqs[$k]['item_name'] ?? 'منتج';

        if (save_data($h, $reqs)) {
            if ($target !== '') {
                $msg = ($newStatus === 'approved')
                    ? "تمت الموافقة على شراءك ($itemName). سيتم التواصل معك قريباً."
                    : "تم رفض طلب شراء ($itemName)";
                if ($note !== '') $msg .= " — $note";
                shop_push_notification($target, $msg, 'shop.html');
            }
            send_json_response(true, $newStatus === 'approved' ? 'تمت الموافقة' : 'تم الرفض');
        }
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    // =======================================================
    //  DELETE_REQUEST — admins only
    // =======================================================
    case 'delete_request': {
        shop_require_login(); shop_require_admin();
        $id = trim($_POST['id'] ?? '');
        if ($id === '') send_json_response(false, 'المعرف مطلوب');
        list($reqs, $h) = shop_load_requests(true);
        if ($h === null) send_json_response(false, 'خطأ');
        $k = shop_find_key($reqs, $id);
        if ($k === false) { flock($h, LOCK_UN); fclose($h); send_json_response(false, 'غير موجود'); }
        array_splice($reqs, $k, 1);
        if (save_data($h, $reqs)) send_json_response(true, 'تم الحذف');
        flock($h, LOCK_UN); fclose($h);
        send_json_response(false, 'فشل');
        break;
    }

    default:
        send_json_response(false, 'إجراء غير صالح');
}
