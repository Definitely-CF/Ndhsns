<?php
/**
 * security.php — طبقة حماية مركزية للخادم (Back-end).
 *
 * الفكرة الأساسية: كل حماية حقيقية يجب أن تُفرَض في الخادم وليس في الواجهة،
 * بحيث لو عدّل أي شخص أكواد الواجهة (DevTools) لا يستطيع تجاوز أي قيد.
 *
 * توفّر:
 *  - secure_session_start(): بدء جلسة بكوكيز آمنة (HttpOnly + SameSite=Lax + Secure عند HTTPS).
 *  - send_security_headers(): رؤوس أمان دفاعية حتى لو غاب .htaccess.
 *  - enforce_same_origin(): منع الطلبات عبر المواقع (CSRF) لطلبات POST.
 *  - rate_limit(): حد لمعدّل الطلبات لكل مستخدم/IP لمنع الإغراق (DoS/Spam).
 *
 * تخزين حدود المعدّل في ملفات صغيرة جداً داخل data/rl/ (تُنظَّف تلقائياً)،
 * فلا تستهلك مساحة تُذكر على الهوست المجاني.
 */

if (!defined('SECURITY_PHP_LOADED')) {
    define('SECURITY_PHP_LOADED', true);

    require_once __DIR__ . '/db_helpers.php';

    /** هل الاتصال عبر HTTPS؟ */
    function is_https() {
        if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') return true;
        if (($_SERVER['SERVER_PORT'] ?? '') == 443) return true;
        if (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
        return false;
    }

    /** بدء جلسة آمنة (مرة واحدة فقط). */
    function secure_session_start() {
        if (defined('TEST_ENVIRONMENT')) return;
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $secure = is_https();
        // إعدادات صلابة الجلسة
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        session_set_cookie_params([
            'lifetime' => 2592000, // 30 يوماً
            'path'     => '/',
            'httponly' => true,
            'secure'   => $secure,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    /** رؤوس أمان دفاعية (تُكمّل .htaccess). */
    function send_security_headers() {
        if (headers_sent()) return;
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-XSS-Protection: 1; mode=block');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    }

    /** عنوان IP للعميل (REMOTE_ADDR فقط — لا يُعتمد على رؤوس قابلة للتزوير). */
    function client_ip() {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /** مضيف الطلب الحالي (Host) بدون المنفذ. */
    function request_host() {
        $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
        // إزالة المنفذ إن وُجد (مع دعم IPv6 بين أقواس)
        if ($host !== '' && $host[0] !== '[') {
            $pos = strpos($host, ':');
            if ($pos !== false) $host = substr($host, 0, $pos);
        }
        return $host;
    }

    /**
     * منع الطلبات عبر المواقع (CSRF): لطلبات POST يجب أن يكون مصدر الطلب
     * (Origin/Referer) من نفس النطاق. إن كان المصدر موجوداً وغير مطابق -> رفض.
     * (إن غاب الترويسان معاً نسمح، فالمتصفحات الحقيقية ترسل أحدهما في طلبات الكتابة).
     */
    function enforce_same_origin() {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
        $host = request_host();
        if ($host === '') return;

        $candidates = [];
        if (!empty($_SERVER['HTTP_ORIGIN']))  $candidates[] = $_SERVER['HTTP_ORIGIN'];
        if (!empty($_SERVER['HTTP_REFERER'])) $candidates[] = $_SERVER['HTTP_REFERER'];
        if (empty($candidates)) return; // لا يمكن التحديد

        foreach ($candidates as $url) {
            $h = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
            if ($h !== '' && $h === $host) return; // مطابق -> مسموح
        }

        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'طلب مرفوض (مصدر غير موثوق).'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * حدّ معدّل الطلبات. يمنع الإغراق الذي قد يُعطّل الموقع أو يملأ مساحة الهوست.
     *
     * @param string      $bucket   اسم العملية (مثل 'send','login').
     * @param int         $max      أقصى عدد طلبات مسموح ضمن النافذة.
     * @param int         $window   طول النافذة بالثواني.
     * @param string|null $identity هوية مخصصة (افتراضياً: المستخدم أو IP).
     * @param bool        $send_json عند التجاوز: أرسل رد JSON 429 وأنهِ التنفيذ.
     * @return bool true إذا سُمح، false إذا تم التجاوز (عند $send_json=false).
     */
    function rate_limit($bucket, $max, $window, $identity = null, $send_json = true) {
        if ($identity === null) {
            $identity = isset($_SESSION['username']) ? 'u:' . mb_strtolower($_SESSION['username']) : 'ip:' . client_ip();
        }
        $dir = 'data/rl';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        // إن تعذّرت الكتابة، لا نمنع المستخدمين (نتعطّف بدل الكسر)
        if (!is_dir($dir) || !is_writable($dir)) return true;

        // تنظيف عشوائي خفيف للملفات القديمة (≈1% من الطلبات)
        if (mt_rand(1, 100) === 1) { rl_sweep($dir); }

        $file = $dir . '/' . sha1($bucket . '|' . $identity) . '.json';
        $now = time();
        $fp = @fopen($file, 'c+');
        if (!$fp) return true; // تعطّف
        @flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $data = json_decode($raw ?: '', true);
        if (!is_array($data) || !isset($data['w'], $data['c'])) {
            $data = ['w' => $now, 'c' => 0];
        }
        if ($now - (int)$data['w'] >= $window) {
            $data['w'] = $now;
            $data['c'] = 0;
        }
        $data['c']++;
        $allowed = $data['c'] <= $max;

        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data));
        @flock($fp, LOCK_UN);
        fclose($fp);

        if (!$allowed && $send_json) {
            $retry = max(1, $window - ($now - (int)$data['w']));
            http_response_code(429);
            header('Retry-After: ' . $retry);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => 'لقد أرسلت طلبات كثيرة بسرعة. يرجى الانتظار ' . $retry . ' ثانية ثم المحاولة.',
                'retry_after' => $retry,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        return $allowed;
    }

    /** حذف ملفات حدّ المعدّل الأقدم من يوم. */
    function rl_sweep($dir) {
        $cutoff = time() - 86400;
        foreach (@glob($dir . '/*.json') ?: [] as $f) {
            if (@filemtime($f) < $cutoff) { @unlink($f); }
        }
    }
}
