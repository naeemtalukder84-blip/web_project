<?php
require __DIR__ . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

function respond($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) respond(['error' => 'Please log in first.'], 401);

$method = $_SERVER['REQUEST_METHOD'];
$pdo = db();

try {
    if ($method === 'GET') {
        $rows = $pdo->query("SELECT i.*, (i.user_id IS NULL OR i.user_id = " . (int)$user['id'] . ") AS can_manage
                             FROM items i
                             ORDER BY (status='Claimed') ASC, created_at DESC, id DESC")->fetchAll();
        foreach ($rows as &$r) { $r['can_manage'] = (bool)$r['can_manage']; }
        respond($rows);
    }

    // All write operations need a valid CSRF token
    if (!csrf_check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        respond(['error' => 'Invalid security token. Reload the page.'], 403);
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $input['action'] ?? '';

    if ($method === 'POST' && $action === 'create') {
        $d = [];
        foreach (['report_type', 'title', 'category', 'location', 'reporter_name', 'contact_info'] as $f) {
            $d[$f] = trim((string)($input[$f] ?? ''));
            if ($d[$f] === '') respond(['error' => "Field '$f' is required."], 422);
        }
        $d['description'] = trim((string)($input['description'] ?? ''));
        if (!in_array($d['report_type'], ['Lost', 'Found'], true)) respond(['error' => 'Invalid report type.'], 422);
        if (!in_array($d['category'], CATEGORIES, true)) respond(['error' => 'Invalid category.'], 422);
        if (mb_strlen($d['title']) > 150 || mb_strlen($d['location']) > 150 || mb_strlen($d['reporter_name']) > 100
            || mb_strlen($d['contact_info']) > 100 || mb_strlen($d['description']) > 2000) {
            respond(['error' => 'One of the fields is too long.'], 422);
        }
        $pdo->prepare('INSERT INTO items (user_id,report_type,title,category,location,description,reporter_name,contact_info)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$user['id'], $d['report_type'], $d['title'], $d['category'], $d['location'],
                       $d['description'], $d['reporter_name'], $d['contact_info']]);
        respond(['id' => (int)$pdo->lastInsertId()], 201);
    }

    if ($method === 'POST' && in_array($action, ['claim', 'delete'], true)) {
        $id = (int)($input['id'] ?? 0);
        $st = $pdo->prepare('SELECT user_id FROM items WHERE id=?');
        $st->execute([$id]);
        $item = $st->fetch();
        if (!$item) respond(['error' => 'Item not found.'], 404);
        if ($item['user_id'] !== null && (int)$item['user_id'] !== (int)$user['id']) {
            respond(['error' => 'You can only change your own reports.'], 403);
        }
        if ($action === 'claim') {
            $pdo->prepare("UPDATE items SET status='Claimed' WHERE id=?")->execute([$id]);
        } else {
            $pdo->prepare('DELETE FROM items WHERE id=?')->execute([$id]);
        }
        respond(['ok' => true]);
    }

    respond(['error' => 'Unknown request.'], 400);
} catch (Throwable $ex) {
    respond(['error' => 'Server error. Please try again.'], 500);
}
