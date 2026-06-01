<?php
session_start();
require_once "db_helpers.php";

// mbstring polyfill for portability
if (!function_exists('mb_strlen'))  { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr'))  { function mb_substr($s, $start, $length = null, $enc = null) { return $length === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$length); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }
if (!function_exists('mb_stripos'))  { function mb_stripos($h, $n, $o = 0, $e = null) { return stripos((string)$h, (string)$n, (int)$o); } }

// ============================================================
//  Organization Pages API – Enhanced (v2)
//  - Centralized organizations registry
//  - Strict validation (lengths + whitelisted categories)
//  - Consolidated list endpoint (orgs + stats + last message)
//  - Search / pagination for pages
//  - Rate-limiting on messages
//  - Safe view increments without long-held write locks
// ============================================================

const ORG_MAX_TITLE         = 120;
const ORG_MAX_CONTENT       = 20000;
const ORG_MAX_MESSAGE       = 2000;
const ORG_MSG_COOLDOWN_SEC  = 10;  // seconds between message submissions per user
const ORG_LIST_MAX          = 50;  // max pages returned per list query

// News-feed (multi-post) limits used by add/update_news_item
const ORG_NEWS_TITLE_MAX    = 140;
const ORG_NEWS_CONTENT_MAX  = 8000;

// Whitelisted categories (Arabic labels kept for backward compatibility)
const ORG_ALLOWED_CATEGORIES = ['معلومات', 'أخبار', 'إعلان', 'مهم'];
const ORG_ALLOWED_STATUSES   = ['active', 'development', 'maintenance', 'disabled'];
define('ORGANIZATION_STATUS_FILE', 'data/organization_status.json');

/**
 * Read admin-controlled status overrides (active / development / maintenance / disabled).
 */
function org_status_overrides() {
    static $cache = null;
    if ($cache !== null) return $cache;
    $file = ORGANIZATION_STATUS_FILE;
    if (!file_exists($file)) { $cache = []; return $cache; }
    $raw = @file_get_contents($file);
    $data = $raw ? json_decode($raw, true) : [];
    $cache = is_array($data) ? $data : [];
    return $cache;
}

function org_status_write(array $overrides) {
    $dir = dirname(ORGANIZATION_STATUS_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return @file_put_contents(ORGANIZATION_STATUS_FILE, json_encode($overrides, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}

/**
 * Central registry of organizations.
 * Any page in the system that mentions an organization should reference
 * this single source of truth so names, leaders, icons, etc. stay in sync.
 */
function cmp_organizations_registry() {
    $overrides = org_status_overrides();
    $base = [
        // ---- Government / security organizations ----
        'fbi'  => [
            'name'     => 'مكتب التحقيقات الفيدرالي',
            'nameEn'   => 'Federal Bureau of Investigation',
            'subtitle' => 'إدارة حكومية',
            'icon'     => 'fa-shield-halved',
            'leader'   => 6,
            'category' => 'security',
            'status'   => 'active',
            'description' => 'الجهة الفيدرالية المسؤولة عن التحقيقات الجنائية الكبرى ومكافحة الجريمة المنظمة.',
        ],
        'lspd' => [
            'name'     => 'إدارة شرطة لوس سانتوس',
            'nameEn'   => 'Los Santos Police Department',
            'subtitle' => 'إدارة حكومية',
            'icon'     => 'fa-shield',
            'leader'   => 5,
            'category' => 'security',
            'status'   => 'active',
            'description' => 'القوة الشرطية الرئيسية لحفظ الأمن والنظام في مدينة لوس سانتوس.',
        ],
        'sfpd' => [
            'name'     => 'قسم شرطة سان فييرو',
            'nameEn'   => 'San Fierro Police Department',
            'subtitle' => 'إدارة حكومية',
            'icon'     => 'fa-car-side',
            'leader'   => null,
            'category' => 'security',
            'status'   => 'development',
            'description' => 'الجهة الشرطية المختصة بمدينة سان فييرو والمناطق الشمالية.',
        ],
        'lvpd' => [
            'name'     => 'قسم شرطة لاس فينتوراس',
            'nameEn'   => 'Las Venturas Police Department',
            'subtitle' => 'إدارة حكومية',
            'icon'     => 'fa-dice',
            'leader'   => null,
            'category' => 'security',
            'status'   => 'development',
            'description' => 'الجهة الشرطية لمدينة لاس فينتوراس ومناطق الصحراء.',
        ],

        // ---- Admin section (separate category, only admins can post here) ----
        'gangs' => [
            'name'     => 'إدارة العصابات',
            'nameEn'   => 'Gangs Administration',
            'subtitle' => 'خاصة بالإدارة',
            'icon'     => 'fa-user-shield',
            'leader'   => 15,
            'category' => 'admin_gangs',
            'status'   => 'active',
            'description' => 'مساحة مخصّصة للإدارة العامة لنشر القوانين والتعليمات الخاصة بالعصابات.',
        ],
        'orgs' => [
            'name'     => 'إدارة المنظمات',
            'nameEn'   => 'Organizations Administration',
            'subtitle' => 'خاصة بالإدارة',
            'icon'     => 'fa-user-shield',
            'leader'   => 16,
            'category' => 'admin_organizations',
            'status'   => 'active',
            'description' => 'مساحة مخصّصة للإدارة العامة لنشر القوانين والتعليمات الخاصة بالمنظمات.',
        ],

        // ---- Gang families (street gangs / criminal organizations) ----
        // Each gang has its own dedicated leader rank (17–21). The supervisor
        // rank (15 = مسؤول العصابات) and admins (level >= 2) can manage all gangs.
        'ballas' => [
            'name'     => 'Ballas',
            'nameEn'   => 'West Side Ballas',
            'subtitle' => 'إدارة العصابات',
            'icon'     => 'fa-skull',
            'leader'   => 18,
            'category' => 'gangs',
            'status'   => 'active',
            'description' => 'عصابة شوارع تسيطر على المناطق الغربية، خصومها التاريخيون عائلات شارع جروف.',
        ],
        'grove' => [
            'name'     => 'Grove Street',
            'nameEn'   => 'Grove Street Families',
            'subtitle' => 'إدارة العصابات',
            'icon'     => 'fa-tree',
            'leader'   => 20,
            'category' => 'gangs',
            'status'   => 'active',
            'description' => 'عائلات حي جنوب لوس سانتوس، شعارهم الأخضر وتاريخ طويل في الشارع.',
        ],
        'vagos' => [
            'name'     => 'Vagos',
            'nameEn'   => 'Los Santos Vagos',
            'subtitle' => 'إدارة العصابات',
            'icon'     => 'fa-skull-crossbones',
            'leader'   => 17,
            'category' => 'gangs',
            'status'   => 'active',
            'description' => 'عصابة شوارع لاتينية كبرى تسيطر على شرق المدينة وأحياء إيست لوس سانتوس.',
        ],
        'aztecas' => [
            'name'     => 'Varrios Los Aztecas',
            'nameEn'   => 'Varrios Los Aztecas',
            'subtitle' => 'إدارة العصابات',
            'icon'     => 'fa-feather',
            'leader'   => 21,
            'category' => 'gangs',
            'status'   => 'active',
            'description' => 'عصابة شارع لاتينية ذات طابع تقليدي، تشتهر بعلاقتها مع عائلات جروف.',
        ],
        'rifa' => [
            'name'     => 'Rifa',
            'nameEn'   => 'Sur 13 Rifa',
            'subtitle' => 'إدارة العصابات',
            'icon'     => 'fa-spray-can',
            'leader'   => 19,
            'category' => 'gangs',
            'status'   => 'active',
            'description' => 'عصابة لاتينية شرسة منتشرة في الأحياء الجنوبية، تشتهر بنشاطها في تهريب المخدرات والسطو.',
        ],
    ];

    foreach ($base as $id => &$meta) {
        if (isset($overrides[$id]['status']) && in_array($overrides[$id]['status'], ORG_ALLOWED_STATUSES, true)) {
            $meta['status'] = $overrides[$id]['status'];
        }
    }
    unset($meta);
    return $base;
}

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

// ---------- Helpers ----------
function org_exists($org_id) {
    return array_key_exists($org_id, cmp_organizations_registry());
}

function org_clean_string($value, $maxLen) {
    $v = trim((string)$value);
    if ($maxLen > 0 && mb_strlen($v) > $maxLen) {
        $v = mb_substr($v, 0, $maxLen);
    }
    return $v;
}

function org_normalize_category($cat) {
    $cat = trim((string)$cat);
    return in_array($cat, ORG_ALLOWED_CATEGORIES, true) ? $cat : 'معلومات';
}

function can_manage_organization($user_rank, $organization_id) {
    $registry = cmp_organizations_registry();
    if (isset($registry[$organization_id]['leader'])
        && $registry[$organization_id]['leader'] !== null
        && (int)$registry[$organization_id]['leader'] === (int)$user_rank) {
        return true;
    }
    // Admins (permission level >= 2) can manage every organization
    return get_permission_level($user_rank) >= 2;
}

function org_get_user_info($target_username) {
    static $cache = [];
    $key = strtolower((string)$target_username);
    if (isset($cache[$key])) return $cache[$key];
    list($users, $users_handle) = get_data(USERS_FILE, false);
    if ($users === null) { $cache[$key] = null; return null; }
    flock($users_handle, LOCK_UN);
    fclose($users_handle);
    $user_key = find_user_key($users, $target_username);
    $cache[$key] = ($user_key === false) ? null : $users[$user_key];
    return $cache[$key];
}

function org_enrich_page_author(array &$page) {
    if (!isset($page['author_rank']) || !isset($page['author_avatar'])) {
        $info = org_get_user_info($page['author'] ?? '');
        $page['author_rank']   = $info ? (int)($info['admin_rank'] ?? 0) : 0;
        $page['author_avatar'] = $info ? ($info['profile_picture'] ?? $info['avatar'] ?? 'uploads/avatars/default_new.jpeg') : 'uploads/avatars/default_new.jpeg';
    }
}

function org_sort_pages(array $pages) {
    usort($pages, function($a, $b) {
        if (!empty($a['pinned']) && empty($b['pinned'])) return -1;
        if (empty($a['pinned']) && !empty($b['pinned'])) return 1;
        return ($b['updated_at'] ?? $b['created_at'] ?? 0) - ($a['updated_at'] ?? $a['created_at'] ?? 0);
    });
    return $pages;
}

function org_load_pages_readonly() {
    list($pages, $handle) = get_data(ORGANIZATION_PAGES_FILE, false);
    if ($pages === null) return [];
    flock($handle, LOCK_UN);
    fclose($handle);
    return $pages;
}

function org_require_login() {
    global $username;
    if (!$username) send_json_response(false, "يجب تسجيل الدخول أولاً");
}

/**
 * Sort news_items: pinned first, then newest.
 */
function org_sort_news_items(array $items) {
    usort($items, function($a, $b) {
        $ap = !empty($a['pinned']);
        $bp = !empty($b['pinned']);
        if ($ap !== $bp) return $ap ? -1 : 1;
        return ($b['created_at'] ?? 0) - ($a['created_at'] ?? 0);
    });
    return $items;
}

/**
 * Enrich an array of news items with up-to-date author rank/avatar
 * (in case the leader's rank/avatar changed since posting).
 */
function org_enrich_news_items(array &$items) {
    foreach ($items as &$item) {
        if (!isset($item['author_rank']) || !isset($item['author_avatar'])) {
            $info = org_get_user_info($item['author'] ?? '');
            $item['author_rank']   = $info ? (int)($info['admin_rank'] ?? 0) : 0;
            $item['author_avatar'] = $info ? ($info['profile_picture'] ?? $info['avatar'] ?? 'uploads/avatars/default_new.jpeg') : 'uploads/avatars/default_new.jpeg';
        }
        if (!isset($item['reactions']) || !is_array($item['reactions'])) {
            $item['reactions'] = [];
        }
        if (!isset($item['views'])) $item['views'] = 0;
    }
    unset($item);
}

/**
 * Find a news item by id inside a page; returns the array key or null.
 */
function org_find_news_item_key(array $items, $news_id) {
    foreach ($items as $k => $it) {
        if (($it['id'] ?? '') === $news_id) return $k;
    }
    return null;
}

// ---------- Action dispatch ----------
switch ($action) {

    // ==============================================
    //  Listing and stats
    // ==============================================
    case "get_organizations": {
        $registry   = cmp_organizations_registry();
        $all_pages  = org_load_pages_readonly();
        $categoryFilter    = trim($_GET['category'] ?? $_POST['category'] ?? '');
        // Allow comma-separated categories (e.g. "gangs,admin_gangs")
        $categoryFilterArr = array_values(array_filter(array_map('trim', explode(',', $categoryFilter))));
        $searchQ    = mb_strtolower(trim((string)($_GET['search'] ?? $_POST['search'] ?? '')));

        $organizations = [];
        $totalPages = 0;
        $totalMessages = 0;

        foreach ($registry as $id => $meta) {
            if ($categoryFilter !== '' && $categoryFilter !== 'all') {
                if (!in_array($meta['category'], $categoryFilterArr, true)) continue;
            }
            if ($searchQ !== ''
                && mb_stripos($meta['name'], $searchQ) === false
                && mb_stripos($meta['nameEn'], $searchQ) === false) continue;

            $pages_of_org = array_values(array_filter($all_pages, function($p) use ($id) {
                return ($p['organization_id'] ?? '') === $id;
            }));
            $pages_of_org = org_sort_pages($pages_of_org);

            $msg_count = 0;
            foreach ($pages_of_org as $p) $msg_count += count($p['messages'] ?? []);

            $last_page = $pages_of_org[0] ?? null;
            $last_message = null;
            if ($last_page) {
                org_enrich_page_author($last_page);
                $last_message = [
                    'page_id'      => $last_page['id'],
                    'title'        => $last_page['title'],
                    'author'       => $last_page['author'],
                    'author_rank'  => $last_page['author_rank'],
                    'author_avatar'=> $last_page['author_avatar'],
                    'time'         => $last_page['updated_at'] ?? $last_page['created_at'] ?? 0,
                    'pinned'       => !empty($last_page['pinned']),
                    'category'     => $last_page['category'] ?? 'معلومات',
                ];
            }

            $organizations[] = [
                'id'          => $id,
                'name'        => $meta['name'],
                'nameEn'      => $meta['nameEn'],
                'subtitle'    => $meta['subtitle'] ?? (
                    $meta['category'] === 'gangs' ? 'إدارة العصابات'
                    : ($meta['category'] === 'admin_gangs' || $meta['category'] === 'admin_organizations' ? 'خاصة بالإدارة'
                    : 'إدارة حكومية')
                ),
                'icon'        => $meta['icon'],
                'status'      => $meta['status'],
                'category'    => $meta['category'],
                'description' => $meta['description'],
                'stats'       => [
                    'topics'   => count($pages_of_org),
                    'messages' => $msg_count,
                ],
                'last_message' => $last_message,
                'can_manage'   => $username ? can_manage_organization($user_rank, $id) : false,
            ];

            $totalPages    += count($pages_of_org);
            $totalMessages += $msg_count;
        }

        $is_admin = $username ? (get_permission_level($user_rank) >= 2) : false;

        send_json_response(true, "organizations", [
            'organizations' => $organizations,
            'totals' => [
                'organizations' => count($organizations),
                'pages'         => $totalPages,
                'messages'      => $totalMessages,
            ],
            'is_admin'    => $is_admin,
            'current_user'=> $username,
        ]);
        break;
    }

    case "set_organization_status": {
        org_require_login();
        if (get_permission_level($user_rank) < 2) {
            send_json_response(false, "ليس لديك صلاحية إدارة حالة المنظمات");
        }
        $organization_id = trim((string)($_POST["organization_id"] ?? ''));
        $status          = trim((string)($_POST["status"] ?? ''));
        if ($organization_id === '') send_json_response(false, "معرف المنظمة مطلوب");
        if (!in_array($status, ORG_ALLOWED_STATUSES, true)) {
            send_json_response(false, "قيمة الحالة غير صالحة (active / development / maintenance / disabled)");
        }
        // Whitelist all known organizations (security + government + gang families).
        $registry_base = array_keys(cmp_organizations_registry());
        if (!in_array($organization_id, $registry_base, true)) {
            send_json_response(false, "المنظمة غير موجودة");
        }
        $overrides = org_status_overrides();
        $overrides[$organization_id] = [
            'status'     => $status,
            'updated_by' => $username,
            'updated_at' => time(),
        ];
        if (!org_status_write($overrides)) {
            send_json_response(false, "تعذّر حفظ الحالة، تحقق من صلاحيات مجلد data");
        }
        send_json_response(true, "تم تحديث حالة المنظمة", [
            'organization_id' => $organization_id,
            'status'          => $status,
        ]);
        break;
    }

    case "get_stats": {
        $registry = cmp_organizations_registry();
        $all_pages = org_load_pages_readonly();
        $by_org = [];
        foreach ($registry as $id => $_) {
            $by_org[$id] = ['topics' => 0, 'messages' => 0];
        }
        foreach ($all_pages as $p) {
            $id = $p['organization_id'] ?? '';
            if (!isset($by_org[$id])) continue;
            $by_org[$id]['topics']   += 1;
            $by_org[$id]['messages'] += count($p['messages'] ?? []);
        }
        send_json_response(true, "stats", ['by_org' => $by_org]);
        break;
    }

    // ==============================================
    //  Page CRUD
    // ==============================================
    case "create_page": {
        org_require_login();

        $organization_id = trim((string)($_POST["organization_id"] ?? ""));
        $title_raw       = org_clean_string($_POST["title"] ?? '', ORG_MAX_TITLE);
        $content_raw     = org_clean_string($_POST["content"] ?? '', ORG_MAX_CONTENT);
        $category        = org_normalize_category($_POST["category"] ?? 'معلومات');
        $pinned          = isset($_POST["pinned"]) && ($_POST["pinned"] === "true" || $_POST["pinned"] === "1" || $_POST["pinned"] === true);

        if ($organization_id === '' || $title_raw === '' || $content_raw === '') {
            send_json_response(false, "يرجى ملء جميع الحقول المطلوبة");
        }
        if (!org_exists($organization_id)) {
            send_json_response(false, "المنظمة غير موجودة");
        }
        if (mb_strlen($title_raw) < 3) {
            send_json_response(false, "العنوان قصير جداً (الحد الأدنى 3 أحرف)");
        }
        if (mb_strlen($content_raw) < 10) {
            send_json_response(false, "المحتوى قصير جداً (الحد الأدنى 10 أحرف)");
        }
        if (!can_manage_organization($user_rank, $organization_id)) {
            send_json_response(false, "ليس لديك صلاحية إدارة هذه المنظمة");
        }

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $new_page = [
            "id"              => uniqid("page_", true),
            "organization_id" => $organization_id,
            "title"           => htmlspecialchars($title_raw, ENT_QUOTES, 'UTF-8'),
            "content"         => $content_raw,
            "category"        => $category,
            "author"          => $username,
            "author_rank"     => $user_rank,
            "author_avatar"   => $user["profile_picture"] ?? $user["avatar"] ?? "uploads/avatars/default_new.jpeg",
            "created_at"      => time(),
            "updated_at"      => time(),
            "pinned"          => $pinned,
            "views"           => 0,
            "messages"        => []
        ];

        array_unshift($pages, $new_page);

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم إنشاء الصفحة بنجاح", ["page_id" => $new_page["id"]]);
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حفظ الصفحة");
        break;
    }

    case "update_page": {
        org_require_login();

        $page_id      = trim((string)($_POST["page_id"] ?? ''));
        $title_raw    = org_clean_string($_POST["title"] ?? '', ORG_MAX_TITLE);
        $content_raw  = org_clean_string($_POST["content"] ?? '', ORG_MAX_CONTENT);
        $category     = org_normalize_category($_POST["category"] ?? 'معلومات');
        $pinned       = isset($_POST["pinned"]) && ($_POST["pinned"] === "true" || $_POST["pinned"] === "1" || $_POST["pinned"] === true);

        if ($page_id === '' || $title_raw === '' || $content_raw === '') {
            send_json_response(false, "يرجى ملء جميع الحقول المطلوبة");
        }
        if (mb_strlen($title_raw) < 3) send_json_response(false, "العنوان قصير جداً");
        if (mb_strlen($content_raw) < 10) send_json_response(false, "المحتوى قصير جداً");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }

        $page = $pages[$page_key];
        if (!can_manage_organization($user_rank, $page["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية تعديل هذه الصفحة");
        }

        $pages[$page_key]["title"]      = htmlspecialchars($title_raw, ENT_QUOTES, 'UTF-8');
        $pages[$page_key]["content"]    = $content_raw;
        $pages[$page_key]["category"]   = $category;
        $pages[$page_key]["pinned"]     = $pinned;
        $pages[$page_key]["updated_at"] = time();

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم تحديث الصفحة بنجاح");
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حفظ التعديلات");
        break;
    }

    case "delete_page": {
        org_require_login();
        $page_id = trim((string)($_POST["page_id"] ?? ''));
        if ($page_id === '') send_json_response(false, "معرف الصفحة مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        $page = $pages[$page_key];
        if (!can_manage_organization($user_rank, $page["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية حذف هذه الصفحة");
        }

        array_splice($pages, $page_key, 1);
        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم حذف الصفحة بنجاح");
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حذف الصفحة");
        break;
    }

    // ==============================================
    //  Pages listing with search / pagination
    // ==============================================
    case "get_pages": {
        $organization_id = trim((string)($_GET["organization_id"] ?? $_POST["organization_id"] ?? ""));
        if ($organization_id === '') send_json_response(false, "معرف المنظمة مطلوب");
        if (!org_exists($organization_id)) send_json_response(false, "المنظمة غير موجودة");

        $search    = mb_strtolower(trim((string)($_GET['search'] ?? $_POST['search'] ?? '')));
        $category  = trim((string)($_GET['category'] ?? $_POST['category'] ?? ''));
        $sort      = strtolower(trim((string)($_GET['sort'] ?? 'newest')));
        $limit     = min(ORG_LIST_MAX, max(1, (int)($_GET['limit'] ?? ORG_LIST_MAX)));

        $all_pages = org_load_pages_readonly();
        $filtered = [];
        foreach ($all_pages as $p) {
            if (($p['organization_id'] ?? '') !== $organization_id) continue;
            if ($category !== '' && $category !== 'all' && ($p['category'] ?? '') !== $category) continue;
            if ($search !== '') {
                $hay = mb_strtolower(($p['title'] ?? '') . ' ' . ($p['author'] ?? '') . ' ' . ($p['content'] ?? ''));
                if (mb_stripos($hay, $search) === false) continue;
            }
            org_enrich_page_author($p);
            $p['message_count'] = count($p['messages'] ?? []);
            // Keep payload lean: strip messages list from listing
            unset($p['messages']);
            $filtered[] = $p;
        }

        // Sorting
        switch ($sort) {
            case 'oldest':
                usort($filtered, function($a,$b){
                    if (!empty($a['pinned']) && empty($b['pinned'])) return -1;
                    if (empty($a['pinned']) && !empty($b['pinned'])) return 1;
                    return ($a['created_at'] ?? 0) - ($b['created_at'] ?? 0);
                });
                break;
            case 'most_viewed':
                usort($filtered, function($a,$b){
                    if (!empty($a['pinned']) && empty($b['pinned'])) return -1;
                    if (empty($a['pinned']) && !empty($b['pinned'])) return 1;
                    return ($b['views'] ?? 0) - ($a['views'] ?? 0);
                });
                break;
            case 'most_commented':
                usort($filtered, function($a,$b){
                    if (!empty($a['pinned']) && empty($b['pinned'])) return -1;
                    if (empty($a['pinned']) && !empty($b['pinned'])) return 1;
                    return ($b['message_count'] ?? 0) - ($a['message_count'] ?? 0);
                });
                break;
            case 'newest':
            default:
                $filtered = org_sort_pages($filtered);
        }

        if (count($filtered) > $limit) {
            $filtered = array_slice($filtered, 0, $limit);
        }

        $registry = cmp_organizations_registry();
        $org_meta = $registry[$organization_id] ?? null;
        $can_manage = $username ? can_manage_organization($user_rank, $organization_id) : false;

        send_json_response(true, "تم جلب الصفحات بنجاح", [
            "pages"      => $filtered,
            "can_manage" => $can_manage,
            "organization" => $org_meta ? array_merge(['id' => $organization_id], $org_meta) : null,
            "total"      => count($filtered),
        ]);
        break;
    }

    case "get_page": {
        $page_id = trim((string)($_GET["page_id"] ?? $_POST["page_id"] ?? ''));
        if ($page_id === '') send_json_response(false, "معرف الصفحة مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }

        // Increment view count (only when not an author edit cycle)
        if (!($username && strcasecmp($pages[$page_key]['author'] ?? '', $username) === 0)) {
            $pages[$page_key]["views"] = (int)($pages[$page_key]["views"] ?? 0) + 1;
        }
        save_data($pages_handle, $pages);

        $page = $pages[$page_key];
        org_enrich_page_author($page);

        // Enrich message authors
        if (!empty($page["messages"]) && is_array($page["messages"])) {
            foreach ($page["messages"] as &$msg) {
                $info = org_get_user_info($msg["author"] ?? '');
                $msg["author_rank"]   = $info ? (int)($info["admin_rank"] ?? 0) : 0;
                $msg["author_avatar"] = $info ? ($info["profile_picture"] ?? $info["avatar"] ?? "uploads/avatars/default_new.jpeg") : "uploads/avatars/default_new.jpeg";
            }
            unset($msg);
        }

        // News-feed items (multi-post) — only relevant for "أخبار" pages but harmless on others.
        if (!isset($page['news_items']) || !is_array($page['news_items'])) {
            $page['news_items'] = [];
        }
        if (!empty($page['news_items'])) {
            org_enrich_news_items($page['news_items']);
            $page['news_items'] = org_sort_news_items($page['news_items']);
        }

        $can_manage = $username ? can_manage_organization($user_rank, $page["organization_id"]) : false;
        $registry   = cmp_organizations_registry();
        $org_meta   = $registry[$page['organization_id']] ?? null;

        send_json_response(true, "تم جلب الصفحة بنجاح", [
            "page"       => $page,
            "can_manage" => $can_manage,
            "organization" => $org_meta ? array_merge(['id' => $page['organization_id']], $org_meta) : null,
        ]);
        break;
    }

    case "toggle_pin": {
        org_require_login();
        $page_id = trim((string)($_POST["page_id"] ?? ''));
        if ($page_id === '') send_json_response(false, "معرف الصفحة مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        $page = $pages[$page_key];
        if (!can_manage_organization($user_rank, $page["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية تثبيت هذه الصفحة");
        }

        $pages[$page_key]["pinned"]     = empty($pages[$page_key]["pinned"]);
        $pages[$page_key]["updated_at"] = time();

        if (save_data($pages_handle, $pages)) {
            $msg = $pages[$page_key]["pinned"] ? "تم تثبيت الصفحة" : "تم إلغاء تثبيت الصفحة";
            send_json_response(true, $msg, ["pinned" => $pages[$page_key]["pinned"]]);
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في تحديث حالة التثبيت");
        break;
    }

    // ==============================================
    //  Messages on pages
    // ==============================================
    case "add_message": {
        org_require_login();
        $page_id = trim((string)($_POST["page_id"] ?? ''));
        $content = org_clean_string($_POST["content"] ?? '', ORG_MAX_MESSAGE);

        if ($page_id === '' || $content === '') send_json_response(false, "يرجى كتابة محتوى الرسالة");
        if (mb_strlen($content) < 2) send_json_response(false, "الرسالة قصيرة جداً");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        if (!isset($pages[$page_key]["messages"]) || !is_array($pages[$page_key]["messages"])) {
            $pages[$page_key]["messages"] = [];
        }

        // Rate-limiting: last message from same user must be older than cooldown
        $now = time();
        foreach (array_reverse($pages[$page_key]["messages"]) as $m) {
            if (strcasecmp($m["author"] ?? '', $username) === 0) {
                if ($now - (int)($m["created_at"] ?? 0) < ORG_MSG_COOLDOWN_SEC) {
                    flock($pages_handle, LOCK_UN); fclose($pages_handle);
                    send_json_response(false, "يرجى الانتظار قليلاً قبل إرسال رسالة جديدة.");
                }
                break;
            }
        }

        $new_message = [
            "id"            => uniqid("msg_", true),
            "author"        => $username,
            "author_rank"   => $user_rank,
            "author_avatar" => $user["profile_picture"] ?? $user["avatar"] ?? "uploads/avatars/default_new.jpeg",
            "content"       => $content,
            "created_at"    => $now,
            "updated_at"    => $now,
        ];
        $pages[$page_key]["messages"][] = $new_message;
        $pages[$page_key]["updated_at"] = $now;

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم إضافة الرسالة بنجاح", ["message_id" => $new_message["id"]]);
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حفظ الرسالة");
        break;
    }

    case "update_message": {
        org_require_login();
        $page_id    = trim((string)($_POST["page_id"] ?? ''));
        $message_id = trim((string)($_POST["message_id"] ?? ''));
        $content    = org_clean_string($_POST["content"] ?? '', ORG_MAX_MESSAGE);

        if ($page_id === '' || $message_id === '' || $content === '') {
            send_json_response(false, "يرجى ملء جميع الحقول المطلوبة");
        }
        if (mb_strlen($content) < 2) send_json_response(false, "الرسالة قصيرة جداً");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        $messages = $pages[$page_key]["messages"] ?? [];
        $msg_key = null;
        foreach ($messages as $k => $m) if (($m["id"] ?? '') === $message_id) { $msg_key = $k; break; }
        if ($msg_key === null) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الرسالة غير موجودة");
        }
        $msg = $messages[$msg_key];
        if (strcasecmp($msg["author"] ?? '', $username) !== 0
            && !can_manage_organization($user_rank, $pages[$page_key]["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية تعديل هذه الرسالة");
        }

        $pages[$page_key]["messages"][$msg_key]["content"]    = $content;
        $pages[$page_key]["messages"][$msg_key]["updated_at"] = time();

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم تعديل الرسالة بنجاح");
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حفظ التعديلات");
        break;
    }

    case "delete_message": {
        org_require_login();
        $page_id    = trim((string)($_POST["page_id"] ?? ''));
        $message_id = trim((string)($_POST["message_id"] ?? ''));
        if ($page_id === '' || $message_id === '') send_json_response(false, "معرف الرسالة مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        $messages = $pages[$page_key]["messages"] ?? [];
        $msg_key = null;
        foreach ($messages as $k => $m) if (($m["id"] ?? '') === $message_id) { $msg_key = $k; break; }
        if ($msg_key === null) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الرسالة غير موجودة");
        }
        $msg = $messages[$msg_key];
        if (strcasecmp($msg["author"] ?? '', $username) !== 0
            && !can_manage_organization($user_rank, $pages[$page_key]["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية حذف هذه الرسالة");
        }
        array_splice($pages[$page_key]["messages"], $msg_key, 1);

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم حذف الرسالة بنجاح");
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حذف الرسالة");
        break;
    }

    // ==============================================
    //  News-feed items (multi-post inside an أخبار page)
    //  Each "page" with category = "أخبار" can hold many
    //  news_items, posted/edited/pinned by the org leader.
    // ==============================================
    case "add_news_item": {
        org_require_login();
        $page_id     = trim((string)($_POST["page_id"] ?? ''));
        $title_raw   = org_clean_string($_POST["title"]   ?? '', ORG_NEWS_TITLE_MAX);
        $content_raw = org_clean_string($_POST["content"] ?? '', ORG_NEWS_CONTENT_MAX);
        $is_urgent   = isset($_POST["urgent"]) && ($_POST["urgent"] === "1" || $_POST["urgent"] === "true" || $_POST["urgent"] === true);
        $is_pinned   = isset($_POST["pinned"]) && ($_POST["pinned"] === "1" || $_POST["pinned"] === "true" || $_POST["pinned"] === true);

        if ($page_id === '' || $title_raw === '' || $content_raw === '') {
            send_json_response(false, "يرجى ملء العنوان والمحتوى");
        }
        if (mb_strlen($title_raw) < 3)    send_json_response(false, "العنوان قصير جداً");
        if (mb_strlen($content_raw) < 5)  send_json_response(false, "المحتوى قصير جداً");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        if (!can_manage_organization($user_rank, $pages[$page_key]["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية نشر الأخبار في هذه المنظمة");
        }

        if (!isset($pages[$page_key]['news_items']) || !is_array($pages[$page_key]['news_items'])) {
            $pages[$page_key]['news_items'] = [];
        }

        $now = time();
        $new_item = [
            "id"            => uniqid("ni_", true),
            "author"        => $username,
            "author_rank"   => $user_rank,
            "author_avatar" => $user["profile_picture"] ?? $user["avatar"] ?? "uploads/avatars/default_new.jpeg",
            "title"         => htmlspecialchars($title_raw, ENT_QUOTES, 'UTF-8'),
            "content"       => $content_raw,
            "urgent"        => (bool)$is_urgent,
            "pinned"        => (bool)$is_pinned,
            "reactions"     => [],
            "views"         => 0,
            "created_at"    => $now,
            "updated_at"    => $now,
        ];

        // Newest first; sorting on read keeps pinned at top.
        array_unshift($pages[$page_key]['news_items'], $new_item);
        $pages[$page_key]["updated_at"] = $now;

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم نشر الخبر بنجاح", ["news_item_id" => $new_item["id"]]);
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حفظ الخبر");
        break;
    }

    case "update_news_item": {
        org_require_login();
        $page_id     = trim((string)($_POST["page_id"]      ?? ''));
        $news_id     = trim((string)($_POST["news_item_id"] ?? ''));
        $title_raw   = org_clean_string($_POST["title"]   ?? '', ORG_NEWS_TITLE_MAX);
        $content_raw = org_clean_string($_POST["content"] ?? '', ORG_NEWS_CONTENT_MAX);
        $is_urgent   = isset($_POST["urgent"]) && ($_POST["urgent"] === "1" || $_POST["urgent"] === "true" || $_POST["urgent"] === true);

        if ($page_id === '' || $news_id === '' || $title_raw === '' || $content_raw === '') {
            send_json_response(false, "يرجى ملء العنوان والمحتوى");
        }
        if (mb_strlen($title_raw) < 3)   send_json_response(false, "العنوان قصير جداً");
        if (mb_strlen($content_raw) < 5) send_json_response(false, "المحتوى قصير جداً");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }

        $items = $pages[$page_key]['news_items'] ?? [];
        $idx   = org_find_news_item_key($items, $news_id);
        if ($idx === null) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الخبر غير موجود");
        }
        $item = $items[$idx];
        if (strcasecmp($item["author"] ?? '', $username) !== 0
            && !can_manage_organization($user_rank, $pages[$page_key]["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية تعديل هذا الخبر");
        }

        $pages[$page_key]['news_items'][$idx]["title"]      = htmlspecialchars($title_raw, ENT_QUOTES, 'UTF-8');
        $pages[$page_key]['news_items'][$idx]["content"]    = $content_raw;
        $pages[$page_key]['news_items'][$idx]["urgent"]     = (bool)$is_urgent;
        $pages[$page_key]['news_items'][$idx]["updated_at"] = time();

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم تعديل الخبر بنجاح");
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حفظ التعديلات");
        break;
    }

    case "delete_news_item": {
        org_require_login();
        $page_id = trim((string)($_POST["page_id"]      ?? ''));
        $news_id = trim((string)($_POST["news_item_id"] ?? ''));
        if ($page_id === '' || $news_id === '') send_json_response(false, "معرف الخبر مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        $items = $pages[$page_key]['news_items'] ?? [];
        $idx   = org_find_news_item_key($items, $news_id);
        if ($idx === null) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الخبر غير موجود");
        }
        $item = $items[$idx];
        if (strcasecmp($item["author"] ?? '', $username) !== 0
            && !can_manage_organization($user_rank, $pages[$page_key]["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية حذف هذا الخبر");
        }
        array_splice($pages[$page_key]['news_items'], $idx, 1);

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, "تم حذف الخبر بنجاح");
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في حذف الخبر");
        break;
    }

    case "pin_news_item": {
        org_require_login();
        $page_id = trim((string)($_POST["page_id"]      ?? ''));
        $news_id = trim((string)($_POST["news_item_id"] ?? ''));
        if ($page_id === '' || $news_id === '') send_json_response(false, "معرف الخبر مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        if (!can_manage_organization($user_rank, $pages[$page_key]["organization_id"])) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "ليس لديك صلاحية تثبيت الأخبار");
        }

        $items = $pages[$page_key]['news_items'] ?? [];
        $idx   = org_find_news_item_key($items, $news_id);
        if ($idx === null) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الخبر غير موجود");
        }

        $pages[$page_key]['news_items'][$idx]['pinned']     = empty($pages[$page_key]['news_items'][$idx]['pinned']);
        $pages[$page_key]['news_items'][$idx]['updated_at'] = time();

        if (save_data($pages_handle, $pages)) {
            $msg = $pages[$page_key]['news_items'][$idx]['pinned'] ? "تم تثبيت الخبر" : "تم إلغاء تثبيت الخبر";
            send_json_response(true, $msg, ["pinned" => $pages[$page_key]['news_items'][$idx]['pinned']]);
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في تحديث حالة التثبيت");
        break;
    }

    case "like_news_item": {
        org_require_login();
        $page_id = trim((string)($_POST["page_id"]      ?? ''));
        $news_id = trim((string)($_POST["news_item_id"] ?? ''));
        if ($page_id === '' || $news_id === '') send_json_response(false, "معرف الخبر مطلوب");

        list($pages, $pages_handle) = get_data(ORGANIZATION_PAGES_FILE, true);
        if ($pages === null) send_json_response(false, "خطأ في قراءة بيانات الصفحات");

        $page_key = find_message_key_by_id($pages, $page_id);
        if ($page_key === false) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الصفحة غير موجودة");
        }
        $items = $pages[$page_key]['news_items'] ?? [];
        $idx   = org_find_news_item_key($items, $news_id);
        if ($idx === null) {
            flock($pages_handle, LOCK_UN); fclose($pages_handle);
            send_json_response(false, "الخبر غير موجود");
        }

        if (!isset($pages[$page_key]['news_items'][$idx]['reactions']) || !is_array($pages[$page_key]['news_items'][$idx]['reactions'])) {
            $pages[$page_key]['news_items'][$idx]['reactions'] = [];
        }
        $reactions = $pages[$page_key]['news_items'][$idx]['reactions'];

        $i_liked  = false;
        $found    = -1;
        foreach ($reactions as $k => $r) {
            if (strcasecmp($r['username'] ?? '', $username) === 0) { $found = $k; break; }
        }
        if ($found >= 0) {
            array_splice($reactions, $found, 1);
            $i_liked = false;
        } else {
            $reactions[] = ["username" => $username, "type" => "like", "created_at" => time()];
            $i_liked = true;
        }
        $pages[$page_key]['news_items'][$idx]['reactions'] = $reactions;

        if (save_data($pages_handle, $pages)) {
            send_json_response(true, $i_liked ? "أعجبك" : "تم إلغاء الإعجاب", [
                "i_liked"     => $i_liked,
                "likes_count" => count($reactions),
            ]);
        }
        flock($pages_handle, LOCK_UN); fclose($pages_handle);
        send_json_response(false, "فشل في تحديث الإعجاب");
        break;
    }

    default:
        send_json_response(false, "إجراء غير صالح");
}
