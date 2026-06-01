<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Helper function to safely load JSON data
function loadJsonData($filename) {
    if (!file_exists($filename)) {
        return [];
    }
    $content = file_get_contents($filename);
    $data = json_decode($content, true);
    return $data ?: [];
}

// Helper function to search in text
function searchInText($text, $query) {
    return mb_stripos($text, $query, 0, 'UTF-8') !== false;
}

// Helper function to highlight search terms
function highlightSearchTerm($text, $query) {
    if (empty($query)) return $text;
    
    $pattern = '/(' . preg_quote($query, '/') . ')/ui';
    return preg_replace($pattern, '<mark>$1</mark>', $text);
}

// Helper function to truncate text with context around search term
function getContextSnippet($text, $query, $maxLength = 200) {
    if (empty($query)) {
        return mb_substr($text, 0, $maxLength, 'UTF-8') . (mb_strlen($text, 'UTF-8') > $maxLength ? '...' : '');
    }
    
    $pos = mb_stripos($text, $query, 0, 'UTF-8');
    if ($pos === false) {
        return mb_substr($text, 0, $maxLength, 'UTF-8') . (mb_strlen($text, 'UTF-8') > $maxLength ? '...' : '');
    }
    
    $start = max(0, $pos - 50);
    $snippet = mb_substr($text, $start, $maxLength, 'UTF-8');
    
    if ($start > 0) $snippet = '...' . $snippet;
    if (mb_strlen($text, 'UTF-8') > $start + $maxLength) $snippet .= '...';
    
    return highlightSearchTerm($snippet, $query);
}

try {
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? $_POST['action'] ?? '';
    $query = trim($input['query'] ?? $_POST['query'] ?? '');
    
    if ($action !== 'search' || empty($query)) {
        echo json_encode(['success' => false, 'message' => 'Invalid search query']);
        exit;
    }
    
    $results = [];
    
    // Search in users
    $users = loadJsonData('./data/users.json');
    foreach ($users as $user) {
        if (searchInText($user['username'], $query) || 
            searchInText($user['display_name'] ?? '', $query) ||
            searchInText($user['bio'] ?? '', $query)) {
            
            $results[] = [
                'type' => 'user',
                'title' => $user['display_name'] ?? $user['username'],
                'snippet' => getContextSnippet($user['bio'] ?? 'لا يوجد وصف', $query),
                'url' => 'profile.html?user=' . urlencode($user['username']),
                'icon' => 'fas fa-user',
                'category' => 'المستخدمين',
                'timestamp' => $user['last_activity'] ?? null,
                'extra_info' => [
                    'username' => $user['username'],
                    'rank' => $user['admin_rank'] ?? 0,
                    'online' => (time() - ($user['last_activity'] ?? 0)) < 300
                ]
            ];
        }
    }
    
    // Search in chat messages
    $messages = loadJsonData('./data/messages.json');
    foreach ($messages as $message) {
        if (searchInText($message['message'], $query) || 
            searchInText($message['sender'], $query)) {
            
            $results[] = [
                'type' => 'message',
                'title' => 'رسالة من ' . $message['sender'],
                'snippet' => getContextSnippet($message['message'], $query),
                'url' => 'index.html#message-' . $message['id'],
                'icon' => 'fas fa-comment',
                'category' => 'الرسائل',
                'timestamp' => $message['timestamp'],
                'extra_info' => [
                    'sender' => $message['sender'],
                    'likes' => count($message['likes'] ?? []),
                    'has_image' => !empty($message['image'])
                ]
            ];
        }
    }
    
    // Search in news
    $news = loadJsonData('./data/news.json');
    foreach ($news as $newsItem) {
        if (searchInText($newsItem['title'], $query) || 
            searchInText($newsItem['content'], $query) ||
            searchInText($newsItem['author'], $query)) {
            
            $results[] = [
                'type' => 'news',
                'title' => $newsItem['title'],
                'snippet' => getContextSnippet($newsItem['content'], $query),
                'url' => 'news.html#news-' . $newsItem['id'],
                'icon' => 'fas fa-newspaper',
                'category' => 'الأخبار',
                'timestamp' => $newsItem['timestamp'],
                'extra_info' => [
                    'author' => $newsItem['author'],
                    'pinned' => $newsItem['pinned'] ?? false
                ]
            ];
        }
    }
    
    // Search in complaints
    $complaints = loadJsonData('./data/complaints.json');
    foreach ($complaints as $complaint) {
        if (searchInText($complaint['title'], $query) || 
            searchInText($complaint['description'], $query) ||
            searchInText($complaint['complainant'], $query) ||
            searchInText($complaint['accused'], $query)) {
            
            $results[] = [
                'type' => 'complaint',
                'title' => $complaint['title'],
                'snippet' => getContextSnippet($complaint['description'], $query),
                'url' => 'complaints_viewer.html#complaint-' . $complaint['id'],
                'icon' => 'fas fa-flag',
                'category' => 'الشكاوي',
                'timestamp' => $complaint['timestamp'],
                'extra_info' => [
                    'complainant' => $complaint['complainant'],
                    'accused' => $complaint['accused'],
                    'status' => $complaint['status'] ?? 'pending'
                ]
            ];
        }
    }
    
    // Search in medals
    $medals = loadJsonData('./data/medals.json');
    foreach ($medals as $medal) {
        if (searchInText($medal['name'], $query) || 
            searchInText($medal['description'], $query)) {
            
            $results[] = [
                'type' => 'medal',
                'title' => $medal['name'],
                'snippet' => getContextSnippet($medal['description'], $query),
                'url' => 'profile.html?medal=' . $medal['id'],
                'icon' => 'fas fa-medal',
                'category' => 'الأوسمة',
                'timestamp' => null,
                'extra_info' => [
                    'rarity' => $medal['rarity'] ?? 'common',
                    'image' => $medal['image'] ?? null
                ]
            ];
        }
    }
    
    // Search in organizations (if file exists)
    if (file_exists('./data/organizations.json')) {
        $organizations = loadJsonData('./data/organizations.json');
        foreach ($organizations as $org) {
            if (searchInText($org['name'], $query) || 
                searchInText($org['description'] ?? '', $query) ||
                searchInText($org['leader'] ?? '', $query)) {
                
                $results[] = [
                    'type' => 'organization',
                    'title' => $org['name'],
                    'snippet' => getContextSnippet($org['description'] ?? 'لا يوجد وصف', $query),
                    'url' => 'organizations.html#org-' . $org['id'],
                    'icon' => 'fas fa-sitemap',
                    'category' => 'المنظمات',
                    'timestamp' => $org['created_at'] ?? null,
                    'extra_info' => [
                        'leader' => $org['leader'] ?? 'غير محدد',
                        'members_count' => count($org['members'] ?? []),
                        'type' => $org['type'] ?? 'civil'
                    ]
                ];
            }
        }
    }
    
    // Sort results by relevance and timestamp
    usort($results, function($a, $b) use ($query) {
        // Priority: exact title match > title contains > content contains
        $aScore = 0;
        $bScore = 0;
        
        if (mb_stripos($a['title'], $query, 0, 'UTF-8') !== false) $aScore += 10;
        if (mb_stripos($b['title'], $query, 0, 'UTF-8') !== false) $bScore += 10;
        
        if ($aScore !== $bScore) return $bScore - $aScore;
        
        // Secondary sort by timestamp (newer first)
        $aTime = $a['timestamp'] ?? 0;
        $bTime = $b['timestamp'] ?? 0;
        return $bTime - $aTime;
    });
    
    // Limit results to prevent overwhelming the user
    $results = array_slice($results, 0, 50);
    
    echo json_encode([
        'success' => true,
        'data' => [
            'results' => $results,
            'total_count' => count($results),
            'query' => $query,
            'categories' => array_unique(array_column($results, 'category'))
        ]
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Search error: ' . $e->getMessage()
    ]);
}
?>

