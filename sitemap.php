<?php
/**
 * sitemap.php — خريطة موقع ديناميكية تبني روابط مطلقة من مضيف الطلب الحالي،
 * فتعمل على أي نطاق دون تعديل يدوي. تشمل الصفحات العامة فقط.
 */
header('Content-Type: application/xml; charset=utf-8');

$https  = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$scheme = $https ? 'https' : 'http';
$host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$base   = $scheme . '://' . $host . '/';

// الصفحات العامة القابلة للفهرسة + أولوياتها التقريبية
$pages = [
    ['index.html', '1.0', 'hourly'],
    ['forum.html', '0.9', 'hourly'],
    ['news.html', '0.8', 'daily'],
    ['organizations.html', '0.7', 'daily'],
    ['gangs.html', '0.7', 'daily'],
    ['shop.html', '0.6', 'weekly'],
    ['laws.html', '0.5', 'monthly'],
    ['applications.html', '0.5', 'weekly'],
];

$today = date('Y-m-d');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($pages as [$loc, $priority, $freq]) {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars($base . $loc, ENT_XML1) . "</loc>\n";
    echo "    <lastmod>{$today}</lastmod>\n";
    echo "    <changefreq>{$freq}</changefreq>\n";
    echo "    <priority>{$priority}</priority>\n";
    echo "  </url>\n";
}
echo '</urlset>' . "\n";
