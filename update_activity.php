<?php // update_activity.php

session_start();
require_once 'db_helpers.php';

if (!isset($_SESSION['username'])) {
    exit; // No need to send response, just end silently
}

$username = $_SESSION['username'];
list($users, $handle) = get_data(USERS_FILE);

if (!$handle) exit;

$userKey = find_user_key($users, $username);
if ($userKey !== false) {
    $users[$userKey]['last_activity'] = time();
    save_data($handle, $users);
} else {
    flock($handle, LOCK_UN);
    fclose($handle);
}

// Send a success response for debugging if needed, but not required
// header('Content-Type: application/json');
// echo json_encode(['success' => true]);
?>