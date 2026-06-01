<?php
session_start();
require_once 'db_helpers.php';

define("FORUM_DATA_FILE", "data/forum_structure.json");

// Ensure forum data file exists
if (!file_exists(FORUM_DATA_FILE)) {
    file_put_contents(FORUM_DATA_FILE, json_encode(["categories" => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

$current_username = $_SESSION['username'] ?? null;
$current_actual_rank = (int)($_SESSION['admin_rank'] ?? 0);
$current_permission_level = get_permission_level($current_actual_rank);

// Read JSON input
$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? '';

// Public actions that don't require admin
$public_actions = ['get_forum_structure'];

// Check admin permission for non-public actions
if (!in_array($action, $public_actions)) {
    if (!$current_username) {
        send_json_response(false, 'يجب تسجيل الدخول.');
    }
    // Only Owner (rank 4), Programmer (rank 7), and Forum Admin (rank 8) can manage
    $allowed_ranks = [4, 7, 8, 14, 13];
    if (!in_array($current_actual_rank, $allowed_ranks) && $current_permission_level < 3) {
        send_json_response(false, 'ليس لديك صلاحية لإدارة المنتدى.');
    }
}

switch ($action) {
    case 'get_forum_structure':
        handle_get_forum_structure();
        break;
    case 'create_category':
        handle_create_category($input, $current_username);
        break;
    case 'update_category':
        handle_update_category($input, $current_username);
        break;
    case 'delete_category':
        handle_delete_category($input, $current_username);
        break;
    case 'reorder_categories':
        handle_reorder_categories($input, $current_username);
        break;
    case 'create_room':
        handle_create_room($input, $current_username);
        break;
    case 'update_room':
        handle_update_room($input, $current_username);
        break;
    case 'delete_room':
        handle_delete_room($input, $current_username);
        break;
    case 'reorder_rooms':
        handle_reorder_rooms($input, $current_username);
        break;
    case 'move_category':
        handle_move_category($input, $current_username);
        break;
    case 'move_room':
        handle_move_room($input, $current_username);
        break;
    default:
        send_json_response(false, 'إجراء غير صالح.');
}

function handle_get_forum_structure() {
    list($data, $handle) = get_data(FORUM_DATA_FILE);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
    
    if ($data === null) {
        send_json_response(false, 'خطأ في قراءة بيانات المنتدى.');
    }
    
    $categories = $data['categories'] ?? [];
    // Sort by order
    usort($categories, function($a, $b) {
        return ($a['order'] ?? 0) - ($b['order'] ?? 0);
    });
    
    // Sort rooms within each category
    foreach ($categories as &$cat) {
        if (!empty($cat['rooms'])) {
            usort($cat['rooms'], function($a, $b) {
                return ($a['order'] ?? 0) - ($b['order'] ?? 0);
            });
        }
    }
    
    send_json_response(true, 'تم جلب هيكل المنتدى.', ['categories' => $categories]);
}

function handle_create_category($input, $admin) {
    $title = trim($input['title'] ?? '');
    $description = trim($input['description'] ?? '');
    $icon = trim($input['icon'] ?? 'fa-folder');
    $color = trim($input['color'] ?? '#005674');
    
    if (empty($title)) {
        send_json_response(false, 'عنوان الفئة مطلوب.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $categories = $data['categories'] ?? [];
    $maxOrder = 0;
    foreach ($categories as $cat) {
        if (($cat['order'] ?? 0) > $maxOrder) $maxOrder = $cat['order'];
    }
    
    $new_category = [
        'id' => uniqid('cat_', true),
        'title' => htmlspecialchars($title),
        'description' => htmlspecialchars($description),
        'icon' => htmlspecialchars($icon),
        'color' => htmlspecialchars($color),
        'order' => $maxOrder + 1,
        'rooms' => [],
        'created_by' => $admin,
        'created_at' => time(),
        'visible' => true
    ];
    
    $categories[] = $new_category;
    $data['categories'] = $categories;
    save_data($handle, $data);
    
    log_admin_action($admin, "إنشاء فئة منتدى: {$title}");
    send_json_response(true, 'تم إنشاء الفئة بنجاح.', ['category' => $new_category]);
}

function handle_update_category($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    $title = trim($input['title'] ?? '');
    $description = trim($input['description'] ?? '');
    $icon = trim($input['icon'] ?? '');
    $color = trim($input['color'] ?? '');
    
    if (empty($category_id) || empty($title)) {
        send_json_response(false, 'بيانات غير كافية.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $found = false;
    foreach ($data['categories'] as &$cat) {
        if ($cat['id'] === $category_id) {
            $cat['title'] = htmlspecialchars($title);
            $cat['description'] = htmlspecialchars($description);
            if (!empty($icon)) $cat['icon'] = htmlspecialchars($icon);
            if (!empty($color)) $cat['color'] = htmlspecialchars($color);
            $cat['updated_by'] = $admin;
            $cat['updated_at'] = time();
            $found = true;
            break;
        }
    }
    
    if (!$found) {
        save_data($handle, $data);
        send_json_response(false, 'الفئة غير موجودة.');
    }
    
    save_data($handle, $data);
    log_admin_action($admin, "تعديل فئة منتدى: {$title}");
    send_json_response(true, 'تم تعديل الفئة بنجاح.');
}

function handle_delete_category($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    
    if (empty($category_id)) {
        send_json_response(false, 'معرف الفئة مطلوب.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $title = '';
    $data['categories'] = array_values(array_filter($data['categories'], function($cat) use ($category_id, &$title) {
        if ($cat['id'] === $category_id) {
            $title = $cat['title'];
            return false;
        }
        return true;
    }));
    
    save_data($handle, $data);
    log_admin_action($admin, "حذف فئة منتدى: {$title}");
    send_json_response(true, 'تم حذف الفئة بنجاح.');
}

function handle_move_category($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    $direction = $input['direction'] ?? ''; // 'up' or 'down'
    
    if (empty($category_id) || !in_array($direction, ['up', 'down'])) {
        send_json_response(false, 'بيانات غير صحيحة.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $categories = &$data['categories'];
    usort($categories, function($a, $b) {
        return ($a['order'] ?? 0) - ($b['order'] ?? 0);
    });
    
    $index = -1;
    foreach ($categories as $i => $cat) {
        if ($cat['id'] === $category_id) {
            $index = $i;
            break;
        }
    }
    
    if ($index === -1) {
        save_data($handle, $data);
        send_json_response(false, 'الفئة غير موجودة.');
    }
    
    $swapIndex = $direction === 'up' ? $index - 1 : $index + 1;
    
    if ($swapIndex < 0 || $swapIndex >= count($categories)) {
        save_data($handle, $data);
        send_json_response(false, 'لا يمكن التحريك في هذا الاتجاه.');
    }
    
    // Swap orders
    $tempOrder = $categories[$index]['order'];
    $categories[$index]['order'] = $categories[$swapIndex]['order'];
    $categories[$swapIndex]['order'] = $tempOrder;
    
    // Also swap positions in array
    $temp = $categories[$index];
    $categories[$index] = $categories[$swapIndex];
    $categories[$swapIndex] = $temp;
    
    $data['categories'] = $categories;
    save_data($handle, $data);
    send_json_response(true, 'تم تحريك الفئة بنجاح.');
}

function handle_reorder_categories($input, $admin) {
    $order = $input['order'] ?? []; // Array of category IDs in new order
    
    if (empty($order) || !is_array($order)) {
        send_json_response(false, 'بيانات الترتيب غير صحيحة.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    foreach ($data['categories'] as &$cat) {
        $pos = array_search($cat['id'], $order);
        if ($pos !== false) {
            $cat['order'] = $pos + 1;
        }
    }
    
    save_data($handle, $data);
    log_admin_action($admin, "إعادة ترتيب فئات المنتدى");
    send_json_response(true, 'تم إعادة الترتيب بنجاح.');
}

function handle_create_room($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    $title = trim($input['title'] ?? '');
    $description = trim($input['description'] ?? '');
    $icon = trim($input['icon'] ?? 'fa-comments');
    $link = trim($input['link'] ?? '');
    $color = trim($input['color'] ?? '#4080FF');
    
    if (empty($category_id) || empty($title)) {
        send_json_response(false, 'عنوان الغرفة والفئة مطلوبان.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $found = false;
    foreach ($data['categories'] as &$cat) {
        if ($cat['id'] === $category_id) {
            $maxOrder = 0;
            foreach ($cat['rooms'] as $room) {
                if (($room['order'] ?? 0) > $maxOrder) $maxOrder = $room['order'];
            }
            
            $new_room = [
                'id' => uniqid('room_', true),
                'title' => htmlspecialchars($title),
                'description' => htmlspecialchars($description),
                'icon' => htmlspecialchars($icon),
                'link' => htmlspecialchars($link),
                'color' => htmlspecialchars($color),
                'order' => $maxOrder + 1,
                'created_by' => $admin,
                'created_at' => time(),
                'visible' => true
            ];
            
            $cat['rooms'][] = $new_room;
            $found = true;
            break;
        }
    }
    
    if (!$found) {
        save_data($handle, $data);
        send_json_response(false, 'الفئة غير موجودة.');
    }
    
    save_data($handle, $data);
    log_admin_action($admin, "إنشاء غرفة منتدى: {$title}");
    send_json_response(true, 'تم إنشاء الغرفة بنجاح.');
}

function handle_update_room($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    $room_id = $input['room_id'] ?? '';
    $title = trim($input['title'] ?? '');
    $description = trim($input['description'] ?? '');
    $icon = trim($input['icon'] ?? '');
    $link = trim($input['link'] ?? '');
    $color = trim($input['color'] ?? '');
    
    if (empty($category_id) || empty($room_id) || empty($title)) {
        send_json_response(false, 'بيانات غير كافية.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $found = false;
    foreach ($data['categories'] as &$cat) {
        if ($cat['id'] === $category_id) {
            foreach ($cat['rooms'] as &$room) {
                if ($room['id'] === $room_id) {
                    $room['title'] = htmlspecialchars($title);
                    $room['description'] = htmlspecialchars($description);
                    if (!empty($icon)) $room['icon'] = htmlspecialchars($icon);
                    if (!empty($link)) $room['link'] = htmlspecialchars($link);
                    if (!empty($color)) $room['color'] = htmlspecialchars($color);
                    $room['updated_by'] = $admin;
                    $room['updated_at'] = time();
                    $found = true;
                    break 2;
                }
            }
        }
    }
    
    if (!$found) {
        save_data($handle, $data);
        send_json_response(false, 'الغرفة غير موجودة.');
    }
    
    save_data($handle, $data);
    log_admin_action($admin, "تعديل غرفة منتدى: {$title}");
    send_json_response(true, 'تم تعديل الغرفة بنجاح.');
}

function handle_delete_room($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    $room_id = $input['room_id'] ?? '';
    
    if (empty($category_id) || empty($room_id)) {
        send_json_response(false, 'بيانات غير كافية.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    $title = '';
    foreach ($data['categories'] as &$cat) {
        if ($cat['id'] === $category_id) {
            $cat['rooms'] = array_values(array_filter($cat['rooms'], function($room) use ($room_id, &$title) {
                if ($room['id'] === $room_id) {
                    $title = $room['title'];
                    return false;
                }
                return true;
            }));
            break;
        }
    }
    
    save_data($handle, $data);
    log_admin_action($admin, "حذف غرفة منتدى: {$title}");
    send_json_response(true, 'تم حذف الغرفة بنجاح.');
}

function handle_move_room($input, $admin) {
    $category_id = $input['category_id'] ?? '';
    $room_id = $input['room_id'] ?? '';
    $direction = $input['direction'] ?? ''; // 'up' or 'down'
    
    if (empty($category_id) || empty($room_id) || !in_array($direction, ['up', 'down'])) {
        send_json_response(false, 'بيانات غير صحيحة.');
    }
    
    list($data, $handle) = get_data(FORUM_DATA_FILE, true);
    if (!$handle) {
        send_json_response(false, 'خطأ في الوصول للبيانات.');
    }
    
    foreach ($data['categories'] as &$cat) {
        if ($cat['id'] === $category_id) {
            $rooms = &$cat['rooms'];
            usort($rooms, function($a, $b) {
                return ($a['order'] ?? 0) - ($b['order'] ?? 0);
            });
            
            $index = -1;
            foreach ($rooms as $i => $room) {
                if ($room['id'] === $room_id) {
                    $index = $i;
                    break;
                }
            }
            
            if ($index === -1) {
                save_data($handle, $data);
                send_json_response(false, 'الغرفة غير موجودة.');
            }
            
            $swapIndex = $direction === 'up' ? $index - 1 : $index + 1;
            
            if ($swapIndex < 0 || $swapIndex >= count($rooms)) {
                save_data($handle, $data);
                send_json_response(false, 'لا يمكن التحريك في هذا الاتجاه.');
            }
            
            // Swap orders
            $tempOrder = $rooms[$index]['order'];
            $rooms[$index]['order'] = $rooms[$swapIndex]['order'];
            $rooms[$swapIndex]['order'] = $tempOrder;
            
            // Also swap positions
            $temp = $rooms[$index];
            $rooms[$index] = $rooms[$swapIndex];
            $rooms[$swapIndex] = $temp;
            
            $cat['rooms'] = $rooms;
            break;
        }
    }
    
    save_data($handle, $data);
    send_json_response(true, 'تم تحريك الغرفة بنجاح.');
}
?>
