<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once 'db_helpers.php';

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'get_medals':
        getMedals();
        break;
    case 'get_user_medals':
        getUserMedals();
        break;
    case 'assign_medal':
        assignMedal();
        break;
    case 'remove_medal':
        removeMedal();
        break;
    case 'get_all_user_medals':
        getAllUserMedals();
        break;
    default:
        echo json_encode(['error' => 'Invalid action']);
        break;
}

function getMedals() {
    $medalsFile = 'data/medals.json';
    if (!file_exists($medalsFile)) {
        echo json_encode(['error' => 'Medals file not found']);
        return;
    }
    
    $medals = json_decode(file_get_contents($medalsFile), true);
    if ($medals === null) {
        echo json_encode(['error' => 'Invalid medals data']);
        return;
    }
    
    echo json_encode($medals);
}

function getUserMedals() {
    $username = $_GET['username'] ?? '';
    if (empty($username)) {
        echo json_encode(['error' => 'Username required']);
        return;
    }
    
    $userMedalsFile = 'data/user_medals.json';
    if (!file_exists($userMedalsFile)) {
        echo json_encode([]);
        return;
    }
    
    $userMedals = json_decode(file_get_contents($userMedalsFile), true);
    if ($userMedals === null) {
        echo json_encode([]);
        return;
    }
    
    $userMedalData = null;
    
    foreach ($userMedals as $userData) {
        if ($userData['username'] === $username) {
            $userMedalData = $userData;
            break;
        }
    }
    
    if ($userMedalData) {
        echo json_encode($userMedalData['medals']);
    } else {
        echo json_encode([]);
    }
}

function assignMedal() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['error' => 'POST method required']);
        return;
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    $username = $input['username'] ?? '';
    $medalId = $input['medal_id'] ?? '';
    
    if (empty($username) || empty($medalId)) {
        echo json_encode(['error' => 'Username and medal_id required']);
        return;
    }
    
    $userMedalsFile = 'data/user_medals.json';
    $userMedals = [];
    
    if (file_exists($userMedalsFile)) {
        $userMedals = json_decode(file_get_contents($userMedalsFile), true);
        if ($userMedals === null) {
            $userMedals = [];
        }
    }
    
    $userFound = false;
    
    for ($i = 0; $i < count($userMedals); $i++) {
        if ($userMedals[$i]['username'] === $username) {
            if (!in_array($medalId, $userMedals[$i]['medals'])) {
                $userMedals[$i]['medals'][] = $medalId;
            }
            $userFound = true;
            break;
        }
    }
    
    if (!$userFound) {
        $userMedals[] = [
            'username' => $username,
            'medals' => [$medalId]
        ];
    }
    
    if (file_put_contents($userMedalsFile, json_encode($userMedals, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true, 'message' => 'Medal assigned successfully']);
    } else {
        echo json_encode(['error' => 'Failed to save data']);
    }
}

function removeMedal() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['error' => 'POST method required']);
        return;
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    $username = $input['username'] ?? '';
    $medalId = $input['medal_id'] ?? '';
    
    if (empty($username) || empty($medalId)) {
        echo json_encode(['error' => 'Username and medal_id required']);
        return;
    }
    
    $userMedalsFile = 'data/user_medals.json';
    $userMedals = [];
    
    if (file_exists($userMedalsFile)) {
        $userMedals = json_decode(file_get_contents($userMedalsFile), true);
        if ($userMedals === null) {
            $userMedals = [];
        }
    }
    
    for ($i = 0; $i < count($userMedals); $i++) {
        if ($userMedals[$i]['username'] === $username) {
            $medalIndex = array_search($medalId, $userMedals[$i]['medals']);
            if ($medalIndex !== false) {
                array_splice($userMedals[$i]['medals'], $medalIndex, 1);
            }
            break;
        }
    }
    
    if (file_put_contents($userMedalsFile, json_encode($userMedals, JSON_PRETTY_PRINT))) {
        echo json_encode(['success' => true, 'message' => 'Medal removed successfully']);
    } else {
        echo json_encode(['error' => 'Failed to save data']);
    }
}

function getAllUserMedals() {
    $userMedalsFile = 'data/user_medals.json';
    if (!file_exists($userMedalsFile)) {
        echo json_encode([]);
        return;
    }
    
    $userMedals = json_decode(file_get_contents($userMedalsFile), true);
    if ($userMedals === null) {
        echo json_encode([]);
        return;
    }
    
    echo json_encode($userMedals);
}
?>

