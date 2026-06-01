<?php
ob_start();
// Ensure session is started only once and at the very beginning
if (!defined("TEST_ENVIRONMENT") && session_status() == PHP_SESSION_NONE) {
    // Set session cookie parameters for longer lifetime
    // 2592000 seconds = 30 days
    session_set_cookie_params(2592000); 
    session_start();
}

require_once __DIR__ . 
'/db_helpers.php';
require_once __DIR__ . '/security.php';

send_security_headers();
enforce_same_origin();

// Define a constant for our remember me cookie
define('REMEMBER_ME_COOKIE_NAME', 'havana_chat_remember_token');

// Determine action, defaulting to 'check_session' for GET or empty POST requests.
$action = $_POST['action'] ?? '';
if (empty($action) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = 'check_session';
}

switch ($action) {
    case 'register': handle_register(); break;
    case 'login': handle_login(); break;
    case 'logout': handle_logout(); break;
    case 'check_session': handle_check_session(); break;
    default:
        if (empty($action)) {
             handle_check_session(); // Fallback for safety
        } else {
             send_json_response(false, 'إجراء غير صالح.');
        }
}

/**
 * Logs a user in by validating the remember-me cookie.
 * @return bool True on successful login, false otherwise.
 */
function login_via_cookie() {
    if (isset($_SESSION['username']) || !isset($_COOKIE[REMEMBER_ME_COOKIE_NAME])) {
        return false;
    }

    $cookie_parts = explode(':', $_COOKIE[REMEMBER_ME_COOKIE_NAME], 2);
    $selector = $cookie_parts[0] ?? null;
    $validator = $cookie_parts[1] ?? null;

    if (!$selector || !$validator) {
        // Invalid cookie format, clear it
        setcookie(REMEMBER_ME_COOKIE_NAME, '', time() - 3600, '/');
        return false;
    }

    list($users, $handle) = get_data(USERS_FILE, true); // Exclusive lock needed to update token/activity
    if (!$handle) return false;

    $found_user_key = null;
    foreach ($users as $key => $user) {
        if (isset($user['auth_token_selector']) && hash_equals($user['auth_token_selector'], $selector)) {
            $found_user_key = $key;
            break;
        }
    }

    if ($found_user_key === null) {
        save_data($handle, $users); // Release lock
        setcookie(REMEMBER_ME_COOKIE_NAME, '', time() - 3600, '/'); // Clear potentially compromised cookie
        return false;
    }

    $user_data = $users[$found_user_key];

    // Final validation: check expiration and validator hash
    if (isset($user_data['auth_token_expires']) && $user_data['auth_token_expires'] > time() &&
        isset($user_data['auth_token_validator_hash']) && hash_equals($user_data['auth_token_validator_hash'], hash('sha256', $validator)))
    {
        // --- Login successful ---
        session_regenerate_id(true); // Regenerate session ID for security
        $_SESSION['username'] = $user_data['username'];
        $_SESSION['admin_rank'] = $user_data['admin_rank'] ?? 0;

        // --- Refresh the token for better security (theft prevention) ---
        $new_validator = bin2hex(random_bytes(32));
        $users[$found_user_key]['auth_token_validator_hash'] = hash('sha256', $new_validator);
        $new_expires = time() + (86400 * 30); // 30 days from now
        $users[$found_user_key]['auth_token_expires'] = $new_expires;
        $users[$found_user_key]['last_activity'] = time();

        $new_cookie_value = $selector . ':' . $new_validator;
        setcookie(REMEMBER_ME_COOKIE_NAME, $new_cookie_value, [
            'expires' => $new_expires,
            'path' => '/',
            'secure' => true, // IMPORTANT: Set to true if you use HTTPS
            'httponly' => true,
            'samesite' => 'Lax'
        ]);

        save_data($handle, $users);
        return true; // Login was successful
    }

    // If validation fails, clear the token from DB and the cookie from browser
    unset($users[$found_user_key]['auth_token_selector']);
    unset($users[$found_user_key]['auth_token_validator_hash']);
    unset($users[$found_user_key]['auth_token_expires']);
    save_data($handle, $users);
    setcookie(REMEMBER_ME_COOKIE_NAME, '', time() - 3600, '/');

    return false; // Login failed
}


function handle_register() {
    // حماية من إنشاء حسابات جماعية: حد لكل IP
    rate_limit('register', 5, 600, 'ip:' . client_ip());

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // Validation
    if (empty($username) || empty($password)) {
        send_json_response(false, 'يرجى ملء جميع الحقول.');
    }
    if (mb_strlen($username) < 3 || mb_strlen($username) > 30) {
        send_json_response(false, 'يجب أن يكون الاسم بين 3 و 30 حرفًا.');
    }
    // صيغة الاسم الإلزامية: كلمتان إنجليزيتان، كل كلمة تبدأ بحرف كبير يتبعه حروف صغيرة،
    // بينهما شرطة سفلية واحدة فقط (مثال صحيح: Mister_Muhammed). تُفرض في الخادم ولا يمكن تجاوزها.
    if (!preg_match('/^[A-Z][a-z]+_[A-Z][a-z]+$/', $username)) {
        send_json_response(false, 'صيغة الاسم غير صحيحة. يجب أن يكون مثل: Mister_Muhammed (كلمتان إنجليزيتان، كل كلمة تبدأ بحرف كبير، وبينهما شرطة سفلية _ ).');
    }
    if (mb_strlen($password) < 6) {
        send_json_response(false, 'كلمة المرور يجب أن تكون 6 أحرف على الأقل.');
    }

    list($users, $handle) = get_data(USERS_FILE, true);

    if (find_user_key($users, $username) !== false) {
        save_data($handle, $users); // Release lock before exiting
        send_json_response(false, 'هذا الاسم مستخدم بالفعل.');
    }

    $newUser = [
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'join_date' => date('c'),
        'last_activity' => time(),
        'is_active' => false,
        'activation_status' => 'pending',
        'admin_rank' => 0,
        'profile_picture' => 'uploads/avatars/default_new.jpeg',
        'profile_cover' => 'uploads/covers/default.png',
        'bio' => '',
        'message_count' => 0,
        'likes_received' => 0,
        'profile_comments' => [],
        'name_change_info' => [
            'last_changed_timestamp' => 0,
            'request_id' => null
        ],
        'privacy_settings' => [
            'show_online_status' => true,
            'show_profile_visitors' => true,
            'profile_locked' => false,
            'comments_locked' => false,
        ],
        'permissions' => [
            'muted' => ['is_muted' => false],
            'banned' => ['is_banned' => false]
        ],
        'notifications' => [],
        // ** NEW ** Initialize fields for remember me token
        'auth_token_selector' => null,
        'auth_token_validator_hash' => null,
        'auth_token_expires' => null,
    ];

    $users[] = $newUser;
    save_data($handle, $users);

    // إعداد الجلسة للمستخدم الجديد
    session_regenerate_id(true);
    $_SESSION['username'] = $newUser['username'];
    $_SESSION['admin_rank'] = $newUser['admin_rank'];

    // إرجاع بيانات المستخدم بدون كلمة المرور
    unset($newUser['password_hash']);
    send_json_response(true, 'تم إنشاء حسابك بنجاح! يرجى انتظار موافقة الإدارة لتفعيله.', $newUser);
}

function handle_login() {
    // حماية من تخمين كلمات المرور (Brute-force): حد لكل IP
    rate_limit('login', 8, 60, 'ip:' . client_ip());

    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';
    $remember_me = $_POST['remember_me'] ?? '0';

    if (empty($username) || empty($password)) {
        send_json_response(false, 'يرجى ملء جميع الحقول.');
    }

    list($users, $handle) = get_data(USERS_FILE, true);
    $user_key = find_user_key($users, $username);

    if ($user_key === false || !password_verify($password, $users[$user_key]['password_hash'])) {
        save_data($handle, $users); // Release lock
        send_json_response(false, 'اسم المستخدم أو كلمة المرور غير صحيحة.');
    }

    $user_data = $users[$user_key];
    
    $banned_info = $user_data['permissions']['banned'] ?? null;
    if ($banned_info && $banned_info['is_banned']) {
        $now = time();
        if ($banned_info['banned_until'] == 0 || $banned_info['banned_until'] > $now) {
             save_data($handle, $users);
             send_json_response(false, 'هذا الحساب محظور.');
        }
    }

    session_regenerate_id(true);
    $_SESSION['username'] = $user_data['username'];
    $_SESSION['admin_rank'] = $user_data['admin_rank'] ?? 0;

    // --- NEW: Remember Me Logic ---
    if ($remember_me === '1') {
        $selector = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));
        $hashed_validator = hash('sha256', $validator);
        $expires = time() + (86400 * 30); // 30 days

        $users[$user_key]['auth_token_selector'] = $selector;
        $users[$user_key]['auth_token_validator_hash'] = $hashed_validator;
        $users[$user_key]['auth_token_expires'] = $expires;

        $cookie_value = $selector . ':' . $validator;
        setcookie(REMEMBER_ME_COOKIE_NAME, $cookie_value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => true, // Set to true if you use HTTPS
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        // If user unchecks "remember me", clear any existing token
        unset($users[$user_key]['auth_token_selector']);
        unset($users[$user_key]['auth_token_validator_hash']);
        unset($users[$user_key]['auth_token_expires']);
    }

    $users[$user_key]['last_activity'] = time();
    save_data($handle, $users);

    unset($user_data['password_hash']);
    send_json_response(true, 'تم تسجيل الدخول بنجاح.', $user_data);
}

function handle_logout() {
    // Clear token from DB if user is logged in
    if (isset($_SESSION['username'])) {
        list($users, $handle) = get_data(USERS_FILE, true);
        if ($handle) {
            $user_key = find_user_key($users, $_SESSION['username']);
            if ($user_key !== false) {
                unset($users[$user_key]['auth_token_selector']);
                unset($users[$user_key]['auth_token_validator_hash']);
                unset($users[$user_key]['auth_token_expires']);
            }
            save_data($handle, $users);
        }
    }

    // Clear the remember me cookie from browser
    if (isset($_COOKIE[REMEMBER_ME_COOKIE_NAME])) {
        unset($_COOKIE[REMEMBER_ME_COOKIE_NAME]);
        setcookie(REMEMBER_ME_COOKIE_NAME, '', time() - 3600, '/');
    }

    // Destroy the session
    session_unset();
    session_destroy();
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    send_json_response(true, 'تم تسجيل الخروج.');
}

function handle_check_session() {
    // If there is no active PHP session, try to log in via cookie
    if (!isset($_SESSION['username'])) {
        if (!login_via_cookie()) {
            // If cookie login also fails, then there's no valid session.
            send_json_response(false, 'لا توجد جلسة.');
            return;
        }
        // If login_via_cookie() was successful, a session is now set, so we can continue.
    }

    // At this point, a session is guaranteed to exist (either old or from cookie)
    list($users, $handle) = get_data(USERS_FILE, false); // Use shared (read) lock

    if ($handle === null) {
        handle_logout(); // Failsafe
        return;
    }

    $user_key = find_user_key($users, $_SESSION['username']);

    if ($user_key !== false) {
        $user_data = $users[$user_key];

        $banned_info = $user_data['permissions']['banned'] ?? null;
        if ($banned_info && $banned_info['is_banned']) {
            $now = time();
            if ($banned_info['banned_until'] == 0 || $banned_info['banned_until'] > $now) {
                 flock($handle, LOCK_UN);
                 fclose($handle);
                 handle_logout(); // Log out banned user
                 return;
            }
        }
        
        // No need to update last_activity here, get_updates.php handles that.
        flock($handle, LOCK_UN);
        fclose($handle);

        unset($user_data['password_hash']);
        send_json_response(true, 'الجلسة صالحة.', $user_data);

    } else {
        // User in session but not in DB, force logout.
        flock($handle, LOCK_UN);
        fclose($handle);
        handle_logout();
    }
}

ob_end_flush();
?>

