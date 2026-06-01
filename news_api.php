<?php
session_start();
require_once 'db_helpers.php';

// Main request handler
$action = $_POST['action'] ?? $_GET['action'] ?? '';
switch ($action) {
    case 'get_posts':
        handle_get_posts();
        break;
    case 'create_post':
        handle_create_post();
        break;
    case 'like_post':
        handle_like_post();
        break;
    case 'delete_post':
        handle_delete_post();
        break;
    case 'pin_post':
        handle_pin_post();
        break;
    case 'get_unread_status':
        handle_get_unread_status();
        break;
    case 'add_comment':
        handle_add_comment();
        break;
    case 'get_comments':
        handle_get_comments();
        break;
    case 'delete_comment':
        handle_delete_comment();
        break;
    case 'edit_post':
        handle_edit_post();
        break;
    default:
        send_json_response(false, 'إجراء غير صالح.');
}

/**
 * Retrieves and sends all news posts.
 * This function enriches post data with author details.
 */
function handle_get_posts() {
    list($posts, $posts_handle) = get_data(NEWS_FILE);
    if ($posts_handle) {
        flock($posts_handle, LOCK_UN);
        fclose($posts_handle);
    }
    
    // Fetch user data to enrich posts with author details if missing.
    list($users, $users_handle) = get_data(USERS_FILE);
    if ($users_handle) {
        flock($users_handle, LOCK_UN);
        fclose($users_handle);
    }
    
    $users_lookup = [];
    if (is_array($users)) {
        foreach($users as $user) {
            $users_lookup[strtolower($user['username'])] = [
                'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
                'admin_rank' => $user['admin_rank'] ?? 0
            ];
        }
    }
    
    if (is_array($posts)) {
        foreach($posts as &$post) {
            if (!isset($post['author_details'])) {
                $author_data = $users_lookup[strtolower($post['author'])] ?? null;
                if ($author_data) {
                    $post['author_details'] = $author_data;
                } else {
                    $post['author_details'] = [
                        'avatar' => 'uploads/avatars/default.png',
                        'admin_rank' => 0
                    ];
                }
            }
        }
        unset($post);
    }
    
    // Sort posts: pinned posts first, then by newest timestamp.
    if (is_array($posts)) {
        usort($posts, function($a, $b) {
            $a_pinned = isset($a['pinned']) && $a['pinned'];
            $b_pinned = isset($b['pinned']) && $b['pinned'];

            if ($a_pinned !== $b_pinned) {
                return $a_pinned ? -1 : 1;
            }
            return ($b['timestamp'] ?? 0) - ($a['timestamp'] ?? 0);
        });
    }
    
    send_json_response(true, 'تم جلب الأخبار بنجاح.', $posts ?: []);
}

/**
 * --- UPDATED FUNCTION ---
 * Creates a new post.
 * Only users with an effective permission rank of 3 (Admin) or higher can create posts.
 */
function handle_create_post() {
    // Permission Check: Use the effective permission rank. Only Admin (level 3) or higher can post.
    if (!isset($_SESSION['username'], $_SESSION['admin_rank']) || get_permission_level((int)$_SESSION['admin_rank']) < 3) {
        send_json_response(false, 'فقط الإدارة مصرح لها بنشر الأخبار.');
        return;
    }

    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $is_urgent = isset($_POST['urgent']) && $_POST['urgent'] === '1';
    $should_pin = isset($_POST['pin']) && $_POST['pin'] === '1';
    $author_username = $_SESSION['username'];

    if (empty($title) || empty($content)) {
        send_json_response(false, 'يجب ملء العنوان والمحتوى.');
        return;
    }
    if (mb_strlen($title) > 100 || mb_strlen($content) > 5000) {
        send_json_response(false, 'العنوان أو المحتوى طويل جدًا.');
        return;
    }
    
    list($users, $users_handle) = get_data(USERS_FILE, true);
    if(!$users_handle) {
        send_json_response(false, 'فشل في الوصول لبيانات المستخدمين.');
        return;
    }

    $author_key = find_user_key($users, $author_username);
    if ($author_key === false) {
        save_data($users_handle, $users);
        send_json_response(false, 'لم يتم العثور على حسابك.');
        return;
    }
    $author_data = $users[$author_key];

    $new_post = [
        'id' => uniqid('news_', true),
        'author' => $author_username,
        'title' => htmlspecialchars($title),
        'content' => htmlspecialchars($content),
        'timestamp' => time(),
        'reactions' => [],
        'pinned' => $should_pin,
        'urgent' => $is_urgent,
        'comments' => [],
        'author_details' => [
            'avatar' => $author_data['profile_picture'] ?? 'uploads/avatars/default.png',
            'admin_rank' => $author_data['admin_rank'] ?? 0
        ]
    ];

    $notification_text = ($is_urgent ? "خبر عاجل: " : "خبر جديد بعنوان: ") . $title;
    if(is_array($users)) {
        foreach ($users as $key => $user) {
            if(isset($user['username']) && strcasecmp($user['username'], $author_username) !== 0) {
                 add_notification($users, $user['username'], $is_urgent ? 'urgent_news' : 'news', $notification_text, "news.html#post-{$new_post['id']}");
            }
        }
    }
    
    $users[$author_key]['message_count'] = ($users[$author_key]['message_count'] ?? 0) + 1;
    save_data($users_handle, $users);
    
    list($posts, $posts_handle) = get_data(NEWS_FILE, true);
    
    // If pinning, unpin all other posts first
    if ($should_pin) {
        foreach ($posts as &$post) {
            $post['pinned'] = false;
        }
        unset($post);
    }
    
    array_unshift($posts, $new_post); // Add to the beginning
    save_data($posts_handle, $posts);

    send_json_response(true, 'تم نشر الخبر بنجاح.');
}

function handle_like_post() {
    if (!isset($_SESSION["username"])) {
        send_json_response(false, "يرجى تسجيل الدخول أولاً.");
    }
    $liker_username = $_SESSION["username"];
    $post_id = $_POST["post_id"] ?? "";
    $reaction_type = $_POST["reaction_type"] ?? "heart"; // Default reaction type

    if (empty($post_id)) send_json_response(false, "معرف الخبر مطلوب.");

    list($posts, $handle) = get_data(NEWS_FILE, true);
    $post_key = find_message_key_by_id($posts, $post_id);

    if ($post_key === false) {
        save_data($handle, $posts);
        send_json_response(false, "لم يتم العثور على الخبر.");
    }

    $post = &$posts[$post_key];
    $author_username = $post["author"];

    if (strcasecmp($liker_username, $author_username) === 0) {
        save_data($handle, $posts);
        send_json_response(false, "لا يمكنك التفاعل مع منشورك.");
    }

    $post["reactions"] = $post["reactions"] ?? [];
    $current_reaction_index = -1;

    foreach ($post["reactions"] as $index => $reaction) {
        if (strcasecmp($reaction["username"], $liker_username) === 0) {
            $current_reaction_index = $index;
            break;
        }
    }

    $action_taken = "";

    if ($current_reaction_index !== -1) {
        if ($post["reactions"][$current_reaction_index]["type"] === $reaction_type) {
            array_splice($post["reactions"], $current_reaction_index, 1);
            $action_taken = "removed";
        } else {
            $post["reactions"][$current_reaction_index]["type"] = $reaction_type;
            $action_taken = "changed";
        }
    } else {
        $post["reactions"][] = ["username" => $liker_username, "type" => $reaction_type];
        $action_taken = "added";
    }
    
    save_data($handle, $posts);
    
    list($users, $users_handle) = get_data(USERS_FILE, true);
    if ($users_handle) {
        recalculate_total_likes($users, $author_username);

        if ($action_taken === "added") {
            $reaction_emoji = "";
            switch ($reaction_type) {
                case "laugh": $reaction_emoji = "😂"; break;
                case "clap": $reaction_emoji = "👏"; break;
                case "heart": $reaction_emoji = "❤️"; break;
                default: $reaction_emoji = "👍"; break;
            }
            $notification_text = "أبدى {$liker_username} إعجابه بخبرك: " . $post["title"] . " بـ {$reaction_emoji}";
            add_notification($users, $author_username, "reaction", $notification_text, "news.html#post-{$post_id}");
        }
        save_data($users_handle, $users);
    }

    $reactions_summary = [];
    foreach ($post["reactions"] as $reaction) {
        $type = $reaction["type"];
        $reactions_summary[$type] = ($reactions_summary[$type] ?? 0) + 1;
    }

    $likes_count = count($post["reactions"]);
    $i_liked = ($action_taken !== "removed");

    send_json_response(true, "تم تحديث التفاعل.", [
        "reactions" => $reactions_summary,
        "user_reaction" => ($action_taken === "removed" ? null : $reaction_type),
        "action" => $action_taken,
        "likes_count" => $likes_count,
        "i_liked" => $i_liked
    ]);
}

function handle_delete_post() {
    if (!isset($_SESSION['username'], $_SESSION['admin_rank'])) {
        send_json_response(false, 'غير مصرح لك.');
    }
    $deleter_username = $_SESSION['username'];
    $deleter_permission_rank = get_permission_level((int)$_SESSION['admin_rank']);
    $post_id = $_POST['post_id'] ?? '';

    if (empty($post_id)) send_json_response(false, 'معرف الخبر مطلوب.');

    list($posts, $handle) = get_data(NEWS_FILE, true);
    $post_key = find_message_key_by_id($posts, $post_id);

    if ($post_key === false) {
        save_data($handle, $posts);
        send_json_response(false, 'لم يتم العثور على الخبر.');
    }
    
    $post_author = $posts[$post_key]['author'];
    // Allow author to delete their own post, or Admins (level 3+) to delete any post.
    if ($deleter_permission_rank < 3 && strcasecmp($deleter_username, $post_author) !== 0) {
        save_data($handle, $posts);
        send_json_response(false, 'لا تملك صلاحية حذف هذا الخبر.');
    }

    array_splice($posts, $post_key, 1);
    $posts = array_values($posts);
    save_data($handle, $posts);
    
    list($users, $users_handle) = get_data(USERS_FILE, true);
    if($users_handle) {
        recalculate_total_likes($users, $post_author);
        save_data($users_handle, $users);
    }

    send_json_response(true, 'تم حذف الخبر بنجاح.');
}

function handle_pin_post() {
    if (!isset($_SESSION['username'], $_SESSION['admin_rank'])) {
        send_json_response(false, 'غير مصرح لك.');
        return;
    }

    $permission_level = get_permission_level((int)$_SESSION['admin_rank']);
    if ($permission_level < 3) {
        send_json_response(false, 'فقط الإدارة مصرح لها بتثبيت الأخبار.');
        return;
    }

    $post_id = $_POST['post_id'] ?? '';
    if (empty($post_id)) {
        send_json_response(false, 'معرف الخبر مطلوب.');
        return;
    }

    list($posts, $handle) = get_data(NEWS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'فشل في الوصول لملف الأخبار.');
        return;
    }

    $post_key_to_pin = find_message_key_by_id($posts, $post_id);
    if ($post_key_to_pin === false) {
        save_data($handle, $posts);
        send_json_response(false, 'لم يتم العثور على الخبر.');
        return;
    }

    $is_currently_pinned = isset($posts[$post_key_to_pin]['pinned']) && $posts[$post_key_to_pin]['pinned'] === true;

    // Unpin all other posts first
    foreach ($posts as &$p) {
        $p['pinned'] = false;
    }
    unset($p); 

    // Toggle the selected post
    if (!$is_currently_pinned) {
        $posts[$post_key_to_pin]['pinned'] = true;
    }

    save_data($handle, $posts);
    send_json_response(true, 'تم تحديث حالة التثبيت بنجاح.');
}

function handle_get_unread_status() {
    $last_read = (int)($_POST['last_read_timestamp'] ?? 0);
    
    list($posts, $handle) = get_data(NEWS_FILE);
    if ($handle) { flock($handle, LOCK_UN); fclose($handle); }

    if (empty($posts)) {
        send_json_response(true, 'لا توجد أخبار.', ['has_new' => false]);
    }
    
    $latest_timestamp = 0;
    if(is_array($posts)){
        foreach($posts as $post) {
            if (($post['timestamp'] ?? 0) > $latest_timestamp) {
                $latest_timestamp = $post['timestamp'];
            }
        }
    }

    send_json_response(true, 'تم فحص الحالة.', ['has_new' => $latest_timestamp > $last_read]);
}

/**
 * Adds a new comment to a news post.
 * Only logged-in users can add comments.
 */
function handle_add_comment() {
    if (!isset($_SESSION['username'])) {
        send_json_response(false, 'يجب تسجيل الدخول أولاً.');
        return;
    }

    $post_id = $_POST['post_id'] ?? '';
    $comment_text = trim($_POST['comment'] ?? '');
    $username = $_SESSION['username'];

    if (empty($post_id) || empty($comment_text)) {
        send_json_response(false, 'معرف الخبر والتعليق مطلوبان.');
        return;
    }

    if (mb_strlen($comment_text) > 1000) {
        send_json_response(false, 'التعليق طويل جداً.');
        return;
    }

    list($posts, $posts_handle) = get_data(NEWS_FILE, true);
    if (!$posts_handle) {
        send_json_response(false, 'فشل في الوصول لملف الأخبار.');
        return;
    }

    $post_key = find_message_key_by_id($posts, $post_id);
    if ($post_key === false) {
        save_data($posts_handle, $posts);
        send_json_response(false, 'لم يتم العثور على الخبر.');
        return;
    }

    if (!isset($posts[$post_key]['comments'])) {
        $posts[$post_key]['comments'] = [];
    }

    $new_comment = [
        'id' => uniqid('comment_', true),
        'author' => $username,
        'text' => htmlspecialchars($comment_text),
        'timestamp' => time()
    ];

    $posts[$post_key]['comments'][] = $new_comment;
    save_data($posts_handle, $posts);

    send_json_response(true, 'تم إضافة التعليق بنجاح.', $new_comment);
}

/**
 * Retrieves all comments for a specific news post.
 */
function handle_get_comments() {
    $post_id = $_POST['post_id'] ?? $_GET['post_id'] ?? '';

    if (empty($post_id)) {
        send_json_response(false, 'معرف الخبر مطلوب.');
        return;
    }

    list($posts, $posts_handle) = get_data(NEWS_FILE);
    if ($posts_handle) {
        flock($posts_handle, LOCK_UN);
        fclose($posts_handle);
    }

    $post_key = find_message_key_by_id($posts, $post_id);
    if ($post_key === false) {
        send_json_response(false, 'لم يتم العثور على الخبر.');
        return;
    }

    $comments = $posts[$post_key]['comments'] ?? [];

    // Enrich each comment with the author's current rank and avatar so the UI
    // can display rank-colored names and avatars next to comments.
    if (!empty($comments)) {
        list($users, $users_handle) = get_data(USERS_FILE);
        if ($users_handle) { flock($users_handle, LOCK_UN); fclose($users_handle); }

        $users_lookup = [];
        if (is_array($users)) {
            foreach ($users as $user) {
                if (isset($user['username'])) {
                    $users_lookup[strtolower($user['username'])] = [
                        'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
                        'admin_rank' => $user['admin_rank'] ?? 0
                    ];
                }
            }
        }

        foreach ($comments as &$comment) {
            $author_key = strtolower($comment['author'] ?? '');
            if (isset($users_lookup[$author_key])) {
                $comment['author_rank']   = $users_lookup[$author_key]['admin_rank'];
                $comment['author_avatar'] = $users_lookup[$author_key]['avatar'];
            } else {
                $comment['author_rank']   = 0;
                $comment['author_avatar'] = 'uploads/avatars/default.png';
            }
        }
        unset($comment);
    }

    send_json_response(true, 'تم جلب التعليقات بنجاح.', $comments);
}

/**
 * Deletes a comment from a news post.
 * Only the comment author or admins (level 3+) can delete comments.
 */
function handle_delete_comment() {
    if (!isset($_SESSION['username'], $_SESSION['admin_rank'])) {
        send_json_response(false, 'غير مصرح لك.');
        return;
    }

    $post_id = $_POST['post_id'] ?? '';
    $comment_id = $_POST['comment_id'] ?? '';
    $username = $_SESSION['username'];
    $permission_level = get_permission_level((int)$_SESSION['admin_rank']);

    if (empty($post_id) || empty($comment_id)) {
        send_json_response(false, 'معرفات مطلوبة.');
        return;
    }

    list($posts, $posts_handle) = get_data(NEWS_FILE, true);
    if (!$posts_handle) {
        send_json_response(false, 'فشل في الوصول لملف الأخبار.');
        return;
    }

    $post_key = find_message_key_by_id($posts, $post_id);
    if ($post_key === false) {
        save_data($posts_handle, $posts);
        send_json_response(false, 'لم يتم العثور على الخبر.');
        return;
    }

    $comments = &$posts[$post_key]['comments'];
    $comment_key = -1;

    foreach ($comments as $key => $comment) {
        if ($comment['id'] === $comment_id) {
            $comment_key = $key;
            break;
        }
    }

    if ($comment_key === -1) {
        save_data($posts_handle, $posts);
        send_json_response(false, 'لم يتم العثور على التعليق.');
        return;
    }

    // Allow author to delete their own comment, or Admins (level 3+) to delete any comment
    if ($permission_level < 3 && strcasecmp($username, $comments[$comment_key]['author']) !== 0) {
        save_data($posts_handle, $posts);
        send_json_response(false, 'لا تملك صلاحية حذف هذا التعليق.');
        return;
    }

    array_splice($comments, $comment_key, 1);
    save_data($posts_handle, $posts);

    send_json_response(true, 'تم حذف التعليق بنجاح.');
}

/**
 * Edits an existing post.
 * Only the original author or an admin (permission level >= 3) can edit.
 */
function handle_edit_post() {
    if (!isset($_SESSION['username'], $_SESSION['admin_rank'])) {
        send_json_response(false, 'غير مصرح لك.');
        return;
    }

    $editor_username = $_SESSION['username'];
    $editor_permission = get_permission_level((int)$_SESSION['admin_rank']);
    $post_id = $_POST['post_id'] ?? '';
    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');

    if (empty($post_id)) {
        send_json_response(false, 'معرف الخبر مطلوب.');
        return;
    }
    if (empty($title) || empty($content)) {
        send_json_response(false, 'يجب ملء العنوان والمحتوى.');
        return;
    }
    if (mb_strlen($title) > 100 || mb_strlen($content) > 5000) {
        send_json_response(false, 'العنوان أو المحتوى طويل جدًا.');
        return;
    }

    list($posts, $handle) = get_data(NEWS_FILE, true);
    if (!$handle) {
        send_json_response(false, 'فشل في الوصول لملف الأخبار.');
        return;
    }

    $post_key = find_message_key_by_id($posts, $post_id);
    if ($post_key === false) {
        save_data($handle, $posts);
        send_json_response(false, 'لم يتم العثور على الخبر.');
        return;
    }

    $post_author = $posts[$post_key]['author'] ?? '';
    if ($editor_permission < 3 && strcasecmp($editor_username, $post_author) !== 0) {
        save_data($handle, $posts);
        send_json_response(false, 'لا تملك صلاحية تعديل هذا الخبر.');
        return;
    }

    $posts[$post_key]['title']       = htmlspecialchars($title);
    $posts[$post_key]['content']     = htmlspecialchars($content);
    $posts[$post_key]['edited']      = true;
    $posts[$post_key]['edited_at']   = time();
    $posts[$post_key]['edited_by']   = $editor_username;

    save_data($handle, $posts);

    send_json_response(true, 'تم تعديل الخبر بنجاح.');
}
?>
