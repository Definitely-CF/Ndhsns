<?php
// Define file paths as constants
define("USERS_FILE", "data/users.json");
define("MESSAGES_FILE", "data/messages.json");
define("NEWS_FILE", "data/news.json");
define("COMPLAINTS_FILE", "data/complaints.json");
define("NAME_CHANGE_REQUESTS_FILE", "data/name_change_requests.json");
define("ADMIN_LOG_FILE", "data/admin_log.txt");
define("VISITORS_FILE", "data/visitors.json");
define("USER_EFFECTS_FILE", "data/user_effects.json");
define("ORGANIZATION_PAGES_FILE", "data/organization_pages.json");
define("TYPING_FILE", "data/typing.json");
// مدة بقاء حالة "يكتب" بالثواني (تنتهي تلقائياً بعدها)
define("TYPING_TTL", 6);
// مدة بقاء صور الدردشة قبل حذفها نهائياً (5 دقائق)
define("CHAT_IMAGE_TTL", 300);

/**
 * يعيد قائمة بأسماء المستخدمين الذين يكتبون حالياً (خلال آخر TYPING_TTL ثانية)
 * مع استثناء مستخدم محدد. قراءة فقط (قفل مشترك) لتفادي التعارض.
 * @param string|null $exclude_username اسم يُستثنى من القائمة (المستخدم الحالي)
 * @return array قائمة بأسماء العرض
 */
function get_typing_users($exclude_username = null) {
    if (!file_exists(TYPING_FILE)) return [];
    list($typing, $handle) = get_data(TYPING_FILE);
    if ($handle) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    if (!is_array($typing)) return [];

    $now = time();
    $exclude = $exclude_username !== null ? mb_strtolower($exclude_username) : null;
    $result = [];
    foreach ($typing as $k => $v) {
        if (!is_array($v)) continue;
        if (($now - (int)($v['t'] ?? 0)) > TYPING_TTL) continue;
        if ($exclude !== null && $k === $exclude) continue;
        $name = $v['u'] ?? $k;
        if ($name !== '') $result[] = $name;
    }
    return $result;
}

/**
 * حذف صور الدردشة المنتهية (الأقدم من CHAT_IMAGE_TTL) نهائياً:
 * - تُحذف الصورة من قرص الخادم (توفير مساحة الهوست المجاني).
 * - تُمسح الصورة من الرسالة، وإن كانت الرسالة صورة فقط (بلا نص) تُحذف الرسالة كلياً.
 * مزوّدة بكبح (throttle) عبر ملف علامة لئلا تُنفَّذ في كل طلب.
 *
 * @param bool $force تجاهل الكبح وتنفيذ التنظيف فوراً
 * @return array ['removed' => معرّفات رسائل حُذفت كلياً, 'cleared' => معرّفات أُزيلت صورتها فقط]
 */
function cleanup_expired_chat_images($force = false) {
    $empty = ['removed' => [], 'cleared' => []];
    $marker = "data/.img_cleanup";
    // كبح: مرة كل 30 ثانية كحد أقصى ما لم يُطلب التنفيذ القسري
    if (!$force && file_exists($marker) && (time() - filemtime($marker)) < 30) {
        return $empty;
    }
    @touch($marker);

    if (!file_exists(MESSAGES_FILE)) return $empty;

    $now = time();
    $removed_ids = [];
    $cleared_ids = [];

    list($messages, $handle) = get_data(MESSAGES_FILE, true);
    if (!$handle) return $empty;
    if (!is_array($messages)) {
        save_data($handle, $messages ?: []);
        return $empty;
    }

    $changed = false;
    $kept = [];
    foreach ($messages as $msg) {
        $img = $msg['image_url'] ?? null;
        $ts = (int)($msg['timestamp'] ?? 0);
        if ($img && $ts > 0 && ($now - $ts) >= CHAT_IMAGE_TTL) {
            // حذف الملف من القرص بأمان (داخل مجلد uploads فقط)
            $path = ltrim(str_replace(['..', "\0"], '', $img), '/');
            if (strpos($path, 'uploads/') === 0 && is_file($path)) {
                @unlink($path);
            }
            $changed = true;
            $hasText = isset($msg['text']) && trim((string)$msg['text']) !== '';
            if ($hasText) {
                // إبقاء النص وإزالة الصورة فقط
                $msg['image_url'] = null;
                $msg['image_expired'] = true;
                $kept[] = $msg;
                if (isset($msg['id'])) $cleared_ids[] = $msg['id'];
            } else {
                // رسالة صورة فقط -> تُحذف بالكامل من الدردشة
                if (isset($msg['id'])) $removed_ids[] = $msg['id'];
                // لا نضيفها إلى $kept
            }
        } else {
            $kept[] = $msg;
        }
    }

    if ($changed) {
        save_data($handle, array_values($kept));
    } else {
        // فك القفل دون كتابة
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    return ['removed' => $removed_ids, 'cleared' => $cleared_ids];
}

/**
 * Ensures that the data directory and essential JSON files exist.
 */
function initialize_data_files() {
    if (!is_dir("data")) {
        mkdir("data", 0755, true);
    }
    if (!is_dir("uploads/avatars")) {
        mkdir("uploads/avatars", 0755, true);
    }
    if (!is_dir("uploads/covers")) {
        mkdir("uploads/covers", 0755, true);
    }
    if (!is_dir("uploads/effects")) {
        mkdir("uploads/effects", 0755, true);
    }
    $files_to_check = [
        USERS_FILE, 
        MESSAGES_FILE, 
        NEWS_FILE,
        COMPLAINTS_FILE,
        NAME_CHANGE_REQUESTS_FILE,
        VISITORS_FILE,
        USER_EFFECTS_FILE,
        ORGANIZATION_PAGES_FILE
    ];
    foreach ($files_to_check as $file) {
        if (!file_exists($file)) {
            file_put_contents($file, json_encode([]));
        }
    }
    // حماية دفاعية بالعمق: تُكتب تلقائياً حتى لو لم يُحترم .htaccess الجذري
    // أو نُشر المشروع دون مجلدات data/uploads (فهي مستثناة من git).
    ensure_protection_htaccess();
}

/**
 * يكتب ملفات .htaccess حماية داخل data/ و uploads/ تلقائياً:
 *  - data/: منع الوصول نهائياً (بيانات حساسة).
 *  - uploads/: منع تنفيذ أي سكربت (حماية من رفع شِل خبيث) مع السماح بالصور.
 * تُكتب مرة واحدة فقط (لا تُعاد الكتابة إن وُجدت) فلا تؤثر على الأداء.
 */
function ensure_protection_htaccess() {
    $data_ht = "data/.htaccess";
    if (is_dir("data") && !file_exists($data_ht)) {
        @file_put_contents($data_ht,
            "# حماية تلقائية: منع الوصول لكل ملفات البيانات الحساسة\n" .
            "Require all denied\n" .
            "<IfModule !mod_authz_core.c>\n" .
            "    Order allow,deny\n" .
            "    Deny from all\n" .
            "</IfModule>\n"
        );
    }
    $uploads_ht = "uploads/.htaccess";
    if (is_dir("uploads") && !file_exists($uploads_ht)) {
        @file_put_contents($uploads_ht,
            "# حماية تلقائية: منع تنفيذ السكربتات داخل مجلد الرفع\n" .
            "<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|pht|cgi|pl|py|sh)$\">\n" .
            "    Require all denied\n" .
            "    <IfModule !mod_authz_core.c>\n" .
            "        Order allow,deny\n" .
            "        Deny from all\n" .
            "    </IfModule>\n" .
            "</FilesMatch>\n" .
            "# تعطيل محرّك PHP (يعمل فقط مع mod_php؛ مُغلَّف لتفادي خطأ 500 على PHP-FPM)\n" .
            "<IfModule mod_php.c>\n" .
            "    php_admin_flag engine off\n" .
            "</IfModule>\n"
        );
    }
}
initialize_data_files();

/**
 * UPDATED: Central function to get ALL rank information (name, icon, style).
 * This is the single source of truth for rank appearance, now with glow effects.
 * @param int $rank_id The ID of the rank.
 * @return array Details of the rank.
 */
function get_rank_info($rank_id) {
    $rank_id = (int)$rank_id;
    $ranks = [
        // Owner Level (Strongest Glow)
        4 => ["name" => "مالك السيرفر", "icon" => "fa-crown", "style" => "color: #000; background-image: linear-gradient(135deg, #FFD700, #FFA500); border-color: #FFD700; text-shadow: 0 0 12px rgba(255, 215, 0, 0.9);"],
        7 => ["name" => "مبرمج السيرفر", "icon" => "fa-code", "style" => "color: #fff; background-image: linear-gradient(135deg, #00C9FF, #92FE9D); border-color: #00C9FF; text-shadow: 0 0 10px rgba(0, 201, 255, 0.8);"],
        
        // Admin Level (Strong Glow)
        14 => ["name" => "طاقم الإدارة العلوي", "icon" => "fa-user-tie", "style" => "color: #fff; background: #c80000; border-color: #ff4d4d; text-shadow: 0 0 8px rgba(255, 77, 77, 0.8);"],
        13 => ["name" => "مسؤول الإدارة العامة", "icon" => "fa-user-shield", "style" => "color: #fff; background: #a11515; border-color: #d13c3c; text-shadow: 0 0 7px rgba(209, 60, 60, 0.7);"],
        12 => ["name" => "مساعد الإدارة العامة", "icon" => "fa-user-cog", "style" => "color: #fff; background: #7a1c1c; border-color: #a84848; text-shadow: 0 0 6px rgba(168, 72, 72, 0.6);"],
        
        // Specialized Admins & Leaders (Moderate Glow)
        15 => ["name" => "مسؤول العصابات", "icon" => "fa-skull-crossbones", "style" => "color: #fff; background: #434343; border-color: #6e6e6e; text-shadow: 0 0 6px rgba(255, 255, 255, 0.4);"],
        16 => ["name" => "مسؤول المنظمات", "icon" => "fa-building-user", "style" => "color: #fff; background: #00529b; border-color: #0077cc; text-shadow: 0 0 6px rgba(0, 119, 204, 0.6);"],
        6 => ["name" => "قائد الـ FBI", "icon" => "fa-user-secret", "style" => "color: #fff; background-color: #b71c1c; border-color: #e57373; text-shadow: 0 0 5px rgba(229, 115, 115, 0.5);"],
        5 => ["name" => "قائد شرطة لوس سانتوس", "icon" => "fa-shield-alt", "style" => "color: #fff; background-color: #1565c0; border-color: #64b5f6; text-shadow: 0 0 5px rgba(100, 181, 246, 0.5);"],

        // Gang Leaders (each manages their own gang only)
        17 => ["name" => "قائد عصابة Vagos", "icon" => "fa-skull-crossbones", "style" => "color: #1a1100; background-image: linear-gradient(135deg, #FFD600, #FFAB00); border-color: #FFD600; text-shadow: 0 0 10px rgba(255, 214, 0, 0.85);"],
        18 => ["name" => "قائد عصابة Ballas", "icon" => "fa-skull-crossbones", "style" => "color: #fff; background-image: linear-gradient(135deg, #E91E63, #AD1457); border-color: #FF59B6; text-shadow: 0 0 10px rgba(255, 89, 182, 0.85);"],
        19 => ["name" => "قائد عصابة Rifa", "icon" => "fa-skull-crossbones", "style" => "color: #fff; background-image: linear-gradient(135deg, #1E88E5, #0D47A1); border-color: #42A5F5; text-shadow: 0 0 10px rgba(66, 165, 245, 0.85);"],
        20 => ["name" => "قائد عصابة Grove Street", "icon" => "fa-tree", "style" => "color: #052b09; background-image: linear-gradient(135deg, #00E676, #00C853); border-color: #00E676; text-shadow: 0 0 10px rgba(0, 230, 118, 0.85);"],
        21 => ["name" => "قائد عصابة Varrios Los Aztecas", "icon" => "fa-feather", "style" => "color: #fff; background-image: linear-gradient(135deg, #00BFFF, #0091EA); border-color: #00BFFF; text-shadow: 0 0 10px rgba(0, 191, 255, 0.95);"],

        // VIP — رتبة تكريمية بصلاحيات عضو (الأنيميشن في الواجهة)
        22 => ["name" => "VIP", "icon" => "fa-crown", "style" => "color: #2a0e00; background-image: linear-gradient(135deg, #FFEB3B, #FFC107 25%, #FF8F00 70%, #D84315); border-color: #FFB74D;", "extraClass" => "user-rank-badge-vip-flame"],

        // Team & Support Level (Subtle Glow)
        8 => ["name" => "إدارة المنتدى", "icon" => "fa-shield-alt", "style" => "color: #fff; background-image: linear-gradient(135deg, #f83600, #f9d423); border-color: #f83600; text-shadow: 0 0 8px rgba(248, 54, 0, 0.7);"],
        10 => ["name" => "فريق الإدارة الرسمي", "icon" => "fa-sitemap", "style" => "color: #e0e0e0; background: #3d2d0c; border-color: #8a6a29; text-shadow: 0 0 4px rgba(138, 106, 41, 0.6);"],
        11 => ["name" => "أدمن السيرفر", "icon" => "fa-shield-halved", "style" => "color: #e0e0e0; background: #3d2d0c; border-color: #8a6a29; text-shadow: 0 0 4px rgba(138, 106, 41, 0.6);"],
        9 => ["name" => "فريق الدعم الفني", "icon" => "fa-headset", "style" => "color: #fff; background: #00838f; border-color: #4fb3bf; text-shadow: 0 0 5px rgba(79, 179, 191, 0.5);"],
        
        // Default Member (No Glow)
        0 => ["name" => "عضو", "icon" => "fa-user", "style" => "color: #a0a0a0; background: rgba(138, 138, 138, 0.1); border-color: #555;"]
    ];
    return $ranks[$rank_id] ?? $ranks[0];
}


/**
 * Gets the effective permission level for each rank.
 * This function provides a consistent power level for each rank.
 * @param int $rank_id The user\`s actual rank ID.
 * @return int The permission level (0-6).
 */
function get_permission_level($rank_id) {
    $rank_id = (int)$rank_id;
    switch ($rank_id) {
        case 4: return 6; // Owner
        case 7: return 5; // Programmer
        case 14: return 4; // Upper Admin
        case 13: return 3; // General Admin Officer
        case 12: return 2; // Assistant General Admin Officer
        case 15: return 2; // Gangs Officer
        case 16: return 2; // Organizations Officer
        case 6: return 1; // FBI Leader
        case 5: return 1; // LSPD Leader
        case 17: return 1; // Vagos Leader
        case 18: return 1; // Ballas Leader
        case 19: return 1; // Rifa Leader
        case 20: return 1; // Grove Street Leader
        case 21: return 1; // Varrios Los Aztecas Leader
        case 8: return 1; // Forum Admin
        case 10: return 1; // Official Admin Team
        case 11: return 1; // Server Admin
        case 9: return 1; // Technical Support Team
        default: return 0; // Member
    }
}


/**
 * Retrieves data from a JSON file with file locking.
 */
function get_data($file, $writeLock = false) {
    // Ensure the data directory exists before trying to open the file
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $handle = fopen($file, "c+"); 
    if ($handle === false) return [null, null];

    $lockType = $writeLock ? LOCK_EX : LOCK_SH;
    if (flock($handle, $lockType)) {
        $filesize = filesize($file);
        $contents = ($filesize > 0) ? fread($handle, $filesize) : "";
        $data = json_decode($contents, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            // If JSON is invalid, return empty array and keep handle open for writing
            // This is crucial for test environment where files might be empty or malformed initially
            return [[], $handle]; 
        }
        return [$data ?: [], $handle];
    } else {
        // If lock fails, close handle and return null
        fclose($handle);
        return [null, null];
    }
}

/**
 * Saves data to a JSON file with file locking.
 */
function save_data($handle, $data) {
    if (!$handle || !is_resource($handle)) return false;
    // Ensure the file pointer is at the beginning before truncating and writing
    rewind($handle);
    ftruncate($handle, 0);
    $result = fwrite($handle, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $result !== false;
}

/**
 * Finds the key of a user in the users array (case-insensitive).
 */
function find_user_key($users, $username) {
    if (empty($users) || !is_array($users)) return false;
    foreach ($users as $key => $user) {
        if (isset($user["username"]) && strcasecmp($user["username"], $username) === 0) {
            return $key;
        }
    }
    return false;
}

/**
 * Finds the key of an item (message, post, complaint) in an array by its unique ID.
 */
function find_message_key_by_id($items, $itemId) {
    if (empty($items) || !is_array($items)) return false;
    foreach ($items as $key => $item) {
        if (isset($item["id"]) && $item["id"] === $itemId) {
            return $key;
        }
    }
    return false;
}

/**
 * Sends a consistent JSON response and terminates the script.
 * Allows overriding for testing purposes.
 */
if (!function_exists("send_json_response")) {
    function send_json_response($success, $message, $data = null) {
        // Only send headers and exit if not in test environment
        if (!defined("TEST_ENVIRONMENT") || !TEST_ENVIRONMENT) {
            header("Content-Type: application/json; charset=utf-8");
        }
        $response = ["success" => $success, "message" => $message];
        if ($data !== null) {
            $response["data"] = $data;
        }
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
        if (!defined("TEST_ENVIRONMENT") || !TEST_ENVIRONMENT) {
            exit;
        }
    }
}

/**
 * Adds a notification to a user\`s data array.
 */
function add_notification(&$users, $target_username, $type, $text, $link) {
    $user_key = find_user_key($users, $target_username);
    if ($user_key !== false) {
        if (!isset($users[$user_key]["notifications"])) {
            $users[$user_key]["notifications"] = [];
        }
        $new_notification = [
            "id"        => uniqid("notif_", true),
            "type"      => $type,
            "text"      => htmlspecialchars($text),
            "link"      => htmlspecialchars($link),
            "timestamp" => time(),
            "read"      => false
        ];
        array_unshift($users[$user_key]["notifications"], $new_notification);
        $users[$user_key]["notifications"] = array_slice($users[$user_key]["notifications"], 0, 30);
    }
}

/**
 * Logs an administrative action to a file.
 */
function log_admin_action($admin, $action, $target = null, $details = null) {
    $timestamp = date("Y-m-d H:i:s");
    $log_entry = "[$timestamp] Admin: $admin | Action: $action";
    if ($target) $log_entry .= " | Target: $target";
    if ($details) $log_entry .= " | Details: $details";
    file_put_contents(ADMIN_LOG_FILE, $log_entry . PHP_EOL, FILE_APPEND);
}

/**
 * Gets the client\`s IP address, considering proxies.
 */
function get_ip_address() {
    if (!empty($_SERVER["HTTP_CLIENT_IP"])) {
        return $_SERVER["HTTP_CLIENT_IP"];
    } elseif (!empty($_SERVER["HTTP_X_FORWARDED_FOR"])) {
        return $_SERVER["HTTP_X_FORWARDED_FOR"];
    } else {
        return $_SERVER["REMOTE_ADDR"];
    }
}

/**
 * Deletes a user\`s associated data (avatar, cover, etc.).
 */
function delete_user_data(&$users, $user_key) {
    if (!isset($users[$user_key])) return;
    $user = $users[$user_key];

    if (isset($user["profile_picture"]) && $user["profile_picture"] !== "uploads/avatars/default_new.jpeg" && file_exists($user["profile_picture"])) {
        @unlink($user["profile_picture"]);
    }
    if (isset($user["profile_cover"]) && $user["profile_cover"] !== "uploads/covers/default.png" && file_exists($user["profile_cover"])) {
        @unlink($user["profile_cover"]);
    }
    
    unset($users[$user_key]);
}

/**
 * Recalculates total likes from all sources for a user.
 */
function recalculate_total_likes(&$users, $target_username) {
    $user_key = find_user_key($users, $target_username);
    if ($user_key === false) return;

    $total_likes = 0;

    list($all_messages, $handle1) = get_data(MESSAGES_FILE);
    if ($handle1) {
        if (is_array($all_messages)) {
            foreach ($all_messages as $msg) {
                if (isset($msg["username"]) && strcasecmp($msg["username"], $target_username) === 0) {
                    // Count reactions where the reaction type is 'heart' for messages
                    foreach (($msg["reactions"] ?? []) as $reaction) {
                        if ($reaction["type"] === "heart") {
                            $total_likes++;
                        }
                    }
                }
            }
        }
        flock($handle1, LOCK_UN); fclose($handle1);
    }

    list($all_posts, $handle2) = get_data(NEWS_FILE);
    if ($handle2) {
        if (is_array($all_posts)) {
            foreach ($all_posts as $post) {
                if (isset($post["author"]) && strcasecmp($post["author"], $target_username) === 0) {
                    // Count reactions where the reaction type is 'heart' for news posts
                    foreach (($post["reactions"] ?? []) as $reaction) {
                        if ($reaction["type"] === "heart") {
                            $total_likes++;
                        }
                    }
                }
            }
        }
        flock($handle2, LOCK_UN); fclose($handle2);
    }

     list($all_complaints, $handle3) = get_data(COMPLAINTS_FILE);
     if ($handle3) {
        if (is_array($all_complaints)) {
            foreach ($all_complaints as $complaint) {
                if (isset($complaint["complainant"]) && strcasecmp($complaint["complainant"], $target_username) === 0) {
                    // Count reactions where the reaction type is 'heart' for complaints
                    foreach (($complaint["reactions"] ?? []) as $reaction) {
                        if ($reaction["type"] === "heart") {
                            $total_likes++;
                        }
                    }
                }
            }
        }
        flock($handle3, LOCK_UN); fclose($handle3);
    }

    $users[$user_key]["likes_received"] = $total_likes;
}

/**
 * Gets all available effects from the effects directory
 * @return array List of available effects
 */
function get_available_effects() {
    $effects_dir = "uploads/effects/";
    $effects = [];
    
    if (is_dir($effects_dir)) {
        $files = scandir($effects_dir);
        foreach ($files as $file) {
            if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'mp4') {
                $effect_id = pathinfo($file, PATHINFO_FILENAME);
                $effects[] = [
                    'id' => $effect_id,
                    'name' => ucfirst(str_replace('_', ' ', $effect_id)),
                    'file_path' => $effects_dir . $file,
                    'duration' => 3 // Default duration in seconds
                ];
            }
        }
    }
    
    return $effects;
}

/**
 * Assigns an effect to a user
 * @param array $users Users array (passed by reference)
 * @param string $username Target username
 * @param string $effect_id Effect ID to assign
 * @param int $duration Duration in seconds (0 for permanent)
 * @return bool Success status
 */
function assign_user_effect(&$users, $username, $effect_id, $duration = 0) {
    $user_key = find_user_key($users, $username);
    if ($user_key === false) {
        return false;
    }
    
    $available_effects = get_available_effects();
    $effect_exists = false;
    foreach ($available_effects as $effect) {
        if ($effect['id'] === $effect_id) {
            $effect_exists = true;
            break;
        }
    }
    
    if (!$effect_exists) {
        return false;
    }
    
    $expiry_time = ($duration > 0) ? time() + $duration : 0;
    
    $users[$user_key]['profile_effect'] = [
        'effect_id' => $effect_id,
        'assigned_at' => time(),
        'expires_at' => $expiry_time,
        'is_active' => true
    ];
    
    return true;
}

/**
 * Removes an effect from a user
 * @param array $users Users array (passed by reference)
 * @param string $username Target username
 * @return bool Success status
 */
function remove_user_effect(&$users, $username) {
    $user_key = find_user_key($users, $username);
    if ($user_key === false) {
        return false;
    }
    
    unset($users[$user_key]['profile_effect']);
    return true;
}

/**
 * Gets user's active effect (if any)
 * @param array $user User data
 * @return array|null Effect data or null if no active effect
 */
function get_user_active_effect($user) {
    if (!isset($user['profile_effect']) || !$user['profile_effect']['is_active']) {
        return null;
    }
    
    $effect = $user['profile_effect'];
    
    // Check if effect has expired
    if ($effect['expires_at'] > 0 && time() > $effect['expires_at']) {
        return null;
    }
    
    $available_effects = get_available_effects();
    foreach ($available_effects as $available_effect) {
        if ($available_effect['id'] === $effect['effect_id']) {
            return array_merge($effect, $available_effect);
        }
    }
    
    return null;
}

/**
 * Cleans up expired effects for all users
 * @param array $users Users array (passed by reference)
 * @return int Number of effects cleaned up
 */
function cleanup_expired_effects(&$users) {
    $cleaned_count = 0;
    
    foreach ($users as &$user) {
        if (isset($user['profile_effect']) && $user['profile_effect']['is_active']) {
            $effect = $user['profile_effect'];
            if ($effect['expires_at'] > 0 && time() > $effect['expires_at']) {
                unset($user['profile_effect']);
                $cleaned_count++;
            }
        }
    }
    
    return $cleaned_count;
}
?>
