<?php
/**
 * cleanup_cache.php
 * 
 * سكريبت لتنظيف ملفات الـ cache القديمة
 * يجب تشغيله بشكل دوري (مثلاً عبر cron job)
 */

$cache_dir = __DIR__ . '/data/';
$cache_lifetime = 3600; // ساعة واحدة بالثواني

if (!is_dir($cache_dir)) {
    die("مجلد الـ cache غير موجود\n");
}

$files_deleted = 0;
$total_size_freed = 0;

// البحث عن ملفات cache
$cache_files = glob($cache_dir . 'cache_*.json');

foreach ($cache_files as $file) {
    $file_age = time() - filemtime($file);
    
    if ($file_age > $cache_lifetime) {
        $file_size = filesize($file);
        
        if (unlink($file)) {
            $files_deleted++;
            $total_size_freed += $file_size;
            echo "تم حذف: " . basename($file) . " (عمر الملف: " . round($file_age / 60) . " دقيقة)\n";
        }
    }
}

if ($files_deleted > 0) {
    echo "\n✅ تم حذف $files_deleted ملف cache\n";
    echo "💾 تم توفير " . round($total_size_freed / 1024, 2) . " كيلوبايت\n";
} else {
    echo "✅ لا توجد ملفات cache قديمة للحذف\n";
}

// تنظيف ملفات الجلسات القديمة أيضاً
$session_path = session_save_path();
if (!empty($session_path) && is_dir($session_path)) {
    $session_lifetime = 86400; // يوم واحد
    $session_files = glob($session_path . '/sess_*');
    $sessions_deleted = 0;
    
    foreach ($session_files as $file) {
        $file_age = time() - filemtime($file);
        
        if ($file_age > $session_lifetime) {
            if (unlink($file)) {
                $sessions_deleted++;
            }
        }
    }
    
    if ($sessions_deleted > 0) {
        echo "🗑️ تم حذف $sessions_deleted ملف جلسة قديمة\n";
    }
}

echo "\n✅ اكتمل التنظيف\n";
?>
