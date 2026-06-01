<?php
session_start();
require_once "db_helpers.php";

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>🔍 فحص رتبتي ومنظمتي</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
            color: #fff;
        }
        .container {
            max-width: 900px;
            margin: 0 auto;
        }
        .card {
            background: rgba(255, 255, 255, 0.95);
            border-radius: 20px;
            padding: 30px;
            margin: 20px 0;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            color: #333;
        }
        .header {
            text-align: center;
            margin-bottom: 30px;
        }
        .header h1 {
            font-size: 2.5rem;
            color: #667eea;
            margin-bottom: 10px;
        }
        .status-box {
            padding: 20px;
            border-radius: 15px;
            margin: 15px 0;
            border-left: 5px solid;
        }
        .success {
            background: #d4edda;
            border-color: #28a745;
            color: #155724;
        }
        .error {
            background: #f8d7da;
            border-color: #dc3545;
            color: #721c24;
        }
        .warning {
            background: #fff3cd;
            border-color: #ffc107;
            color: #856404;
        }
        .info {
            background: #d1ecf1;
            border-color: #17a2b8;
            color: #0c5460;
        }
        .rank-display {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 30px;
            border-radius: 15px;
            text-align: center;
            margin: 20px 0;
        }
        .rank-display h2 {
            font-size: 3rem;
            margin: 10px 0;
        }
        .rank-display .rank-id {
            font-size: 5rem;
            font-weight: bold;
            text-shadow: 0 5px 15px rgba(0,0,0,0.3);
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin: 20px 0;
        }
        table th, table td {
            padding: 15px;
            text-align: right;
            border-bottom: 1px solid #ddd;
        }
        table th {
            background: #667eea;
            color: white;
            font-weight: 600;
        }
        table tr:hover {
            background: #f8f9fa;
        }
        .btn {
            display: inline-block;
            padding: 15px 30px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            text-decoration: none;
            border-radius: 10px;
            font-weight: 600;
            margin: 10px 5px;
            transition: transform 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 1rem;
        }
        .btn:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.4);
        }
        .btn-success {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
        }
        .highlight {
            background: #fff3cd;
            padding: 3px 8px;
            border-radius: 5px;
            font-weight: bold;
            color: #856404;
        }
        .icon {
            font-size: 3rem;
            margin: 20px 0;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="card">
            <div class="header">
                <h1>🔍 فحص رتبتي ومنظمتي</h1>
                <p>تحقق من رتبتك والمنظمة التي يمكنك إدارتها</p>
            </div>

<?php
// Check if logged in
if (!isset($_SESSION["username"])) {
    echo '<div class="status-box error">';
    echo '<div class="icon">❌</div>';
    echo '<h2>غير مسجل دخول</h2>';
    echo '<p>يجب تسجيل الدخول أولاً للتحقق من رتبتك</p>';
    echo '<a href="index.html" class="btn">تسجيل الدخول</a>';
    echo '</div>';
    echo '</div></div></body></html>';
    exit;
}

$username = $_SESSION["username"];

// Get user data
list($users, $users_handle) = get_data(USERS_FILE, false);
if ($users === null) {
    echo '<div class="status-box error"><h3>خطأ في قراءة بيانات المستخدمين</h3></div>';
    echo '</div></div></body></html>';
    exit;
}
flock($users_handle, LOCK_UN);
fclose($users_handle);

$user_key = find_user_key($users, $username);
if ($user_key === false) {
    echo '<div class="status-box error"><h3>المستخدم غير موجود</h3></div>';
    echo '</div></div></body></html>';
    exit;
}

$user = $users[$user_key];
$user_rank = (int)($user["admin_rank"] ?? 0);
$permission_level = get_permission_level($user_rank);
$rank_info = get_rank_info($user_rank);

// Success - logged in
echo '<div class="status-box success">';
echo '<h3>✅ مسجل دخول بنجاح</h3>';
echo '<p><strong>اسم المستخدم:</strong> ' . htmlspecialchars($username) . '</p>';
echo '</div>';

// Display rank
echo '<div class="rank-display">';
echo '<p style="font-size:1.2rem;opacity:0.9;">رتبتك الحالية</p>';
echo '<div class="rank-id">' . $user_rank . '</div>';
echo '<h2>' . $rank_info['name'] . '</h2>';
echo '<p style="font-size:1.1rem;margin-top:10px;">مستوى الصلاحيات: ' . $permission_level . '</p>';
echo '</div>';

// Organization mapping
$organization_leaders = [
    "fbi" => ["rank" => 6, "name" => "مكتب التحقيقات الفيدرالي", "name_en" => "FBI"],
    "lspd" => ["rank" => 5, "name" => "شرطة لوس سانتوس", "name_en" => "LSPD"],
    "gangs" => ["rank" => 15, "name" => "إدارة العصابات", "name_en" => "Gangs"],
    "orgs" => ["rank" => 16, "name" => "إدارة المنظمات", "name_en" => "Organizations"]
];

// Find user's organization
$user_org = null;
$user_org_id = null;
foreach ($organization_leaders as $org_id => $org_data) {
    if ($org_data['rank'] === $user_rank) {
        $user_org = $org_data;
        $user_org_id = $org_id;
        break;
    }
}

// Check if admin
$is_admin = $permission_level >= 2;

if ($is_admin) {
    echo '<div class="status-box success">';
    echo '<div class="icon">👑</div>';
    echo '<h2>أنت مدير!</h2>';
    echo '<p>يمكنك إدارة <strong>جميع المنظمات</strong> لأن مستوى صلاحياتك = ' . $permission_level . ' (>= 2)</p>';
    echo '</div>';
} elseif ($user_org) {
    echo '<div class="status-box success">';
    echo '<div class="icon">✅</div>';
    echo '<h2>منظمتك: ' . $user_org['name'] . '</h2>';
    echo '<p><strong>الاسم بالإنجليزية:</strong> ' . $user_org['name_en'] . '</p>';
    echo '<p><strong>معرف المنظمة:</strong> <span class="highlight">' . $user_org_id . '</span></p>';
    echo '<p style="margin-top:15px;font-size:1.1rem;">✅ يمكنك إدارة هذه المنظمة فقط</p>';
    echo '<a href="organization_view.html?org=' . $user_org_id . '" class="btn btn-success">فتح صفحة المنظمة</a>';
    echo '</div>';
} else {
    echo '<div class="status-box warning">';
    echo '<div class="icon">⚠️</div>';
    echo '<h2>لا توجد منظمة مرتبطة برتبتك</h2>';
    echo '<p>رتبتك الحالية (' . $user_rank . ') لا تتطابق مع أي منظمة في النظام.</p>';
    echo '<p>للحصول على صلاحيات إدارة منظمة، يجب أن تكون رتبتك واحدة من التالي:</p>';
    echo '<ul style="margin:10px 0;padding-right:20px;">';
    echo '<li>5 - قائد شرطة لوس سانتوس (LSPD)</li>';
    echo '<li>6 - قائد الـ FBI</li>';
    echo '<li>15 - مسؤول العصابات</li>';
    echo '<li>16 - مسؤول المنظمات</li>';
    echo '<li>أو أي رتبة إدارية (permission level >= 2)</li>';
    echo '</ul>';
    echo '</div>';
}

// Organizations table
echo '<h3 style="margin-top:30px;color:#667eea;">📊 جدول المنظمات والصلاحيات</h3>';
echo '<table>';
echo '<thead><tr>';
echo '<th>المنظمة</th>';
echo '<th>معرف المنظمة</th>';
echo '<th>الرتبة المطلوبة</th>';
echo '<th>حالة الصلاحية</th>';
echo '</tr></thead>';
echo '<tbody>';

foreach ($organization_leaders as $org_id => $org_data) {
    $can_manage = false;
    $reason = '';
    
    if ($is_admin) {
        $can_manage = true;
        $reason = 'مدير';
    } elseif ($org_data['rank'] === $user_rank) {
        $can_manage = true;
        $reason = 'قائد المنظمة';
    } else {
        $reason = 'لا توجد صلاحية';
    }
    
    $status_class = $can_manage ? 'success' : 'error';
    $status_icon = $can_manage ? '✅' : '❌';
    
    echo '<tr>';
    echo '<td><strong>' . $org_data['name'] . '</strong><br><small style="color:#666;">' . $org_data['name_en'] . '</small></td>';
    echo '<td><code style="background:#f8f9fa;padding:5px 10px;border-radius:5px;">' . $org_id . '</code></td>';
    echo '<td>' . $org_data['rank'] . '</td>';
    echo '<td>';
    echo '<div style="color:' . ($can_manage ? '#28a745' : '#dc3545') . ';font-weight:bold;">';
    echo $status_icon . ' ' . $reason;
    echo '</div>';
    if ($can_manage) {
        echo '<a href="organization_view.html?org=' . $org_id . '" style="color:#667eea;text-decoration:none;font-size:0.9rem;">فتح المنظمة →</a>';
    }
    echo '</td>';
    echo '</tr>';
}

echo '</tbody></table>';

// Instructions
echo '<div class="status-box info">';
echo '<h3>💡 كيفية الاستخدام</h3>';
if ($user_org) {
    echo '<ol style="padding-right:20px;line-height:1.8;">';
    echo '<li>اضغط على زر <strong>"فتح صفحة المنظمة"</strong> أعلاه</li>';
    echo '<li>ستظهر لك أزرار الإدارة في أعلى الصفحة</li>';
    echo '<li>اضغط <strong>"إنشاء صفحة جديدة"</strong> لإضافة محتوى</li>';
    echo '<li>يمكنك تعديل وحذف وتثبيت الصفحات</li>';
    echo '</ol>';
} elseif ($is_admin) {
    echo '<p>كمدير، يمكنك إدارة أي منظمة من الجدول أعلاه.</p>';
} else {
    echo '<p>للحصول على صلاحيات إدارة منظمة، اتصل بالإدارة لتغيير رتبتك.</p>';
}
echo '</div>';

// Debug info
echo '<div class="status-box" style="background:#f8f9fa;border-color:#6c757d;color:#495057;">';
echo '<h3>🔧 معلومات تقنية للمطورين</h3>';
echo '<pre style="background:#fff;padding:15px;border-radius:5px;overflow-x:auto;font-size:0.9rem;">';
echo "معرف الرتبة: " . $user_rank . "\n";
echo "اسم الرتبة: " . $rank_info['name'] . "\n";
echo "مستوى الصلاحيات: " . $permission_level . "\n";
echo "هل مدير: " . ($is_admin ? 'نعم' : 'لا') . "\n";
if ($user_org_id) {
    echo "معرف المنظمة: " . $user_org_id . "\n";
    echo "اسم المنظمة: " . $user_org['name'] . "\n";
}
echo "\nرابط API للاختبار:\n";
echo "organization_pages_api.php?action=get_pages&organization_id=" . ($user_org_id ?? 'lspd');
echo '</pre>';
echo '</div>';

echo '<div style="text-align:center;margin-top:30px;">';
echo '<a href="organizations.html" class="btn">← العودة للمنظمات</a>';
echo '<a href="debug_org_system.html" class="btn">أدوات التصحيح</a>';
echo '</div>';
?>

        </div>
    </div>
</body>
</html>
