<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');

require_once 'db_helpers.php';

// Get messages and users data
list($messages, $messages_handle) = get_data(MESSAGES_FILE);
if ($messages_handle) {
    flock($messages_handle, LOCK_UN);
    fclose($messages_handle);
}

list($users, $users_handle) = get_data(USERS_FILE);
if ($users_handle) {
    flock($users_handle, LOCK_UN);
    fclose($users_handle);
}

// Create a lookup table for users for better performance
$usersLookup = [];
if (is_array($users)) {
    foreach ($users as $user) {
        // Store user data with a lowercase username key for case-insensitive matching
        $usersLookup[strtolower($user['username'])] = [
            'avatar' => $user['profile_picture'] ?? 'uploads/avatars/default.png',
            'admin_rank' => $user['admin_rank'] ?? 0
        ];
    }
}

// Combine message data with user data
$combinedMessages = [];
if (is_array($messages)) {
    foreach ($messages as $message) {
        $usernameLower = strtolower($message['username']);
        $userAvatar = $usersLookup[$usernameLower]['avatar'] ?? 'uploads/avatars/default.png';
        $adminRank = $usersLookup[$usernameLower]['admin_rank'] ?? 0;
        
        $combinedMessages[] = [
            'id'        => $message['id'] ?? uniqid('msg_', true),
            'username'  => $message['username'],
            'text'      => $message['text'],
            'timestamp' => $message['timestamp'],
            'reactions' => $message['reactions'] ?? [],
            'likes'     => $message['likes'] ?? [], // للتوافق مع النظام القديم
            'avatar'    => $userAvatar,
            'admin_rank' => $adminRank,
            'image_url' => $message['image_url'] ?? null
        ];
    }
}

echo json_encode($combinedMessages);
?>
