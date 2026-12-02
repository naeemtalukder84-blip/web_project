<?php
require __DIR__ . '/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

function respond($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Send the JSON reply now, then keep running (used so emailing many users does not make the page wait). */
function respond_then_continue(array $data, int $code = 200): void
{
    ignore_user_abort(true);
    @set_time_limit(0);
    session_write_close();
    $body = json_encode($data, JSON_UNESCAPED_UNICODE);
    http_response_code($code);
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
}

function field(array $src, string $name): string
{
    return trim((string)($src[$name] ?? ''));
}

function image_urls(array $names): array
{
    return array_map(fn($n) => UPLOAD_DIR_NAME . '/' . $n, $names);
}

$user = current_user();
if (!$user) respond(['error' => 'Please log in first.'], 401);

$method = $_SERVER['REQUEST_METHOD'];
$pdo = db();
$uid = (int)$user['id'];

try {
    /* ---------------- GET ---------------- */
    if ($method === 'GET') {
        // Owner: list the claims that matched one of my reports
        if (($_GET['action'] ?? '') === 'claims') {
            $itemId = (int)($_GET['item_id'] ?? 0);
            $st = $pdo->prepare('SELECT id,title,user_id FROM items WHERE id=?');
            $st->execute([$itemId]);
            $item = $st->fetch();
            if (!$item || (int)$item['user_id'] !== $uid) respond(['error' => 'Not allowed.'], 403);

            $st = $pdo->prepare("SELECT c.id,c.message,c.created_at,u.name,u.email
                                 FROM claims c JOIN users u ON u.id=c.claimant_id
                                 WHERE c.item_id=? AND c.status='Matched' ORDER BY c.id DESC");
            $st->execute([$itemId]);
            $claims = $st->fetchAll();
            foreach ($claims as &$c) {
                $im = $pdo->prepare('SELECT filename FROM images WHERE claim_id=? ORDER BY id');
                $im->execute([$c['id']]);
                $c['images'] = image_urls($im->fetchAll(PDO::FETCH_COLUMN));
            }
            respond(['item' => $item['title'], 'claims' => $claims]);
        }

        $st = $pdo->prepare("SELECT i.id,i.user_id,i.report_type,i.title,i.category,i.location,i.description,
                                    i.reporter_name,i.contact_info,i.status,i.created_at,
                                    (i.user_id = :me) AS is_owner,
                                    (i.user_id IS NULL OR i.user_id = :me2) AS can_manage,
                                    (SELECT COUNT(*) FROM claims c WHERE c.item_id=i.id AND c.status='Matched') AS match_count,
                                    (SELECT COUNT(*) FROM claims c WHERE c.item_id=i.id AND c.claimant_id=:me3) AS my_attempts,
                                    (SELECT COUNT(*) FROM claims c WHERE c.item_id=i.id AND c.claimant_id=:me4 AND c.status='Matched') AS my_matches
                             FROM items i
                             ORDER BY (i.status='Claimed') ASC, i.created_at DESC, i.id DESC");
        $st->execute(['me' => $uid, 'me2' => $uid, 'me3' => $uid, 'me4' => $uid]);
        $rows = $st->fetchAll();

        $imgs = [];
        foreach ($pdo->query('SELECT item_id,filename FROM images WHERE item_id IS NOT NULL ORDER BY id') as $im) {
            $imgs[$im['item_id']][] = $im['filename'];
        }
        foreach ($rows as &$r) {
            $r['can_manage'] = (bool)$r['can_manage'];
            $r['is_owner'] = (bool)$r['is_owner'];
            $r['match_count'] = $r['is_owner'] ? (int)$r['match_count'] : 0;   // only the owner sees this
            $r['attempts_left'] = max(0, MAX_CLAIM_ATTEMPTS - (int)$r['my_attempts']);
            $r['already_matched'] = (int)$r['my_matches'] > 0;
            $r['images'] = image_urls($imgs[$r['id']] ?? []);
            unset($r['user_id'], $r['my_attempts'], $r['my_matches']);
        }
        respond($rows);
    }

    /* ---------------- Writes ---------------- */
    if (!csrf_check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        respond(['error' => 'Invalid security token. Reload the page.'], 403);
    }

    // multipart/form-data (pictures) or JSON
    $input = !empty($_POST) || !empty($_FILES)
        ? $_POST
        : (json_decode(file_get_contents('php://input'), true) ?: []);
    $action = $input['action'] ?? '';

    /* ---------- create a report ---------- */
    if ($method === 'POST' && $action === 'create') {
        $d = [];
        foreach (['report_type', 'title', 'category', 'location', 'reporter_name', 'contact_info', 'description'] as $f) {
            $d[$f] = field($input, $f);
            if ($d[$f] === '') respond(['error' => "Field '$f' is required."], 422);
        }
        $d['secret_detail'] = field($input, 'secret_detail');
        if (!in_array($d['report_type'], ['Lost', 'Found'], true)) respond(['error' => 'Invalid report type.'], 422);
        if (!in_array($d['category'], CATEGORIES, true)) respond(['error' => 'Invalid category.'], 422);
        if (mb_strlen($d['title']) > 150 || mb_strlen($d['location']) > 150 || mb_strlen($d['reporter_name']) > 100
            || mb_strlen($d['contact_info']) > 100 || mb_strlen($d['description']) > 2000 || mb_strlen($d['secret_detail']) > 1000) {
            respond(['error' => 'One of the fields is too long.'], 422);
        }

        $files = save_uploaded_images('images', MAX_ITEM_IMAGES);   // throws on bad files

        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO items (user_id,report_type,title,category,location,description,secret_detail,reporter_name,contact_info)
                           VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$uid, $d['report_type'], $d['title'], $d['category'], $d['location'],
                           $d['description'], $d['secret_detail'] ?: null, $d['reporter_name'], $d['contact_info']]);
            $itemId = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO images (item_id, filename) VALUES (?,?)');
            foreach ($files as $fn) $ins->execute([$itemId, $fn]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            delete_image_files($files);
            throw $ex;
        }

        respond_then_continue(['id' => $itemId], 201);
        notify_new_post($d, $uid);          // emails everybody else (runs after the reply was sent)
        exit;
    }

    /* ---------- claim: "this is mine" / "I found this" ---------- */
    if ($method === 'POST' && $action === 'submit_claim') {
        $itemId = (int)($input['item_id'] ?? 0);
        $message = field($input, 'message');
        if (mb_strlen($message) < 10) respond(['error' => 'Please describe the item in at least 10 characters.'], 422);
        if (mb_strlen($message) > 500) respond(['error' => 'Description is too long (max 500 characters).'], 422);

        $st = $pdo->prepare('SELECT i.*, u.email AS owner_email, u.name AS owner_name
                             FROM items i LEFT JOIN users u ON u.id=i.user_id WHERE i.id=?');
        $st->execute([$itemId]);
        $item = $st->fetch();
        if (!$item) respond(['error' => 'Item not found.'], 404);
        if ($item['user_id'] !== null && (int)$item['user_id'] === $uid) respond(['error' => 'You cannot claim your own report.'], 403);
        if ($item['status'] !== 'Active') respond(['error' => 'This item is already resolved.'], 409);

        $st = $pdo->prepare("SELECT COUNT(*) AS total, SUM(status='Matched') AS matched FROM claims WHERE item_id=? AND claimant_id=?");
        $st->execute([$itemId, $uid]);
        $prev = $st->fetch();
        if ((int)$prev['matched'] > 0) respond(['error' => 'Your claim for this item already matched.'], 409);
        if ((int)$prev['total'] >= MAX_CLAIM_ATTEMPTS) respond(['error' => 'You have used all attempts for this item.'], 429);

        $files = save_uploaded_images('images', MAX_CLAIM_IMAGES);

        // Compare with the private detail if the poster gave one, otherwise with the public description
        $reference = trim((string)$item['secret_detail']) !== '' ? $item['secret_detail'] : $item['description'];
        $matched = description_matches((string)$reference, $message);

        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO claims (item_id,claimant_id,message,status) VALUES (?,?,?,?)')
                ->execute([$itemId, $uid, $message, $matched ? 'Matched' : 'Rejected']);
            $claimId = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO images (claim_id, filename) VALUES (?,?)');
            foreach ($files as $fn) $ins->execute([$claimId, $fn]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            delete_image_files($files);
            throw $ex;
        }

        if (!$matched) {
            $left = max(0, MAX_CLAIM_ATTEMPTS - ((int)$prev['total'] + 1));
            respond(['matched' => false, 'attempts_left' => $left,
                     'message' => 'Your description did not match this report. Add more specific details (colour, brand, marks, contents). Attempts left: ' . $left . '.']);
        }

        $isFound = $item['report_type'] === 'Found';
        $link = app_url() . '/index.php';
        $reply = [
            'matched' => true,
            'message' => 'Success! Your description matched. The person who posted this report has been notified by email.',
            'contact' => ['name' => $item['reporter_name'], 'info' => $item['contact_info'], 'email' => $item['owner_email']],
        ];
        respond_then_continue($reply);

        // Success email to whoever posted the report
        if ($item['owner_email']) {
            $what = $isFound ? 'claims this item is theirs' : 'says they have found your lost item';
            $text = "Hi {$item['owner_name']},\n\nGood news! The description matched on your {$item['report_type']} report \"{$item['title']}\".\n\n"
                  . "{$user['name']} $what.\nTheir email: {$user['email']}\nTheir description:\n$message\n\n"
                  . "Contact them to arrange the handover, then press \"Mark as Claimed\" in the portal.\n$link\n";
            $html = mail_layout('Description matched!', '<p>Hi ' . e($item['owner_name']) . ',</p>'
                  . '<p>Good news! The description matched on your <b>' . e($item['report_type']) . '</b> report <b>&ldquo;' . e($item['title']) . '&rdquo;</b>.</p>'
                  . '<p><b>' . e($user['name']) . '</b> ' . e($what) . '.<br>Email: <a href="mailto:' . e($user['email']) . '">' . e($user['email']) . '</a></p>'
                  . '<p style="background:#f3f4f6;padding:10px;border-radius:8px">' . nl2br(e($message)) . '</p>'
                  . ($files ? '<p style="color:#6b7280">They attached ' . count($files) . ' picture(s) &ndash; open the portal to view them.</p>' : '')
                  . '<p>Contact them to arrange the handover, then press <b>Mark as Claimed</b> in the portal.</p>'
                  . '<p><a href="' . e($link) . '" style="background:#4f46e5;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;display:inline-block">Open portal</a></p>');
            send_mail($item['owner_email'], 'Match found for your ' . strtolower($item['report_type']) . ' item: ' . $item['title'], $html, $text);
        }

        // Confirmation email to the claimant with the poster's contact details
        $text = "Hi {$user['name']},\n\nYour description for \"{$item['title']}\" matched.\nContact: {$item['reporter_name']} - {$item['contact_info']}"
              . ($item['owner_email'] ? " ({$item['owner_email']})" : '') . "\n";
        $html = mail_layout('Your claim matched', '<p>Hi ' . e($user['name']) . ',</p><p>Your description for <b>&ldquo;' . e($item['title'])
              . '&rdquo;</b> matched. The poster has been notified.</p><p>Contact: <b>' . e($item['reporter_name']) . '</b> &ndash; ' . e($item['contact_info'])
              . ($item['owner_email'] ? ' (' . e($item['owner_email']) . ')' : '') . '</p>');
        send_mail($user['email'], 'Your claim matched: ' . $item['title'], $html, $text);
        exit;
    }

    /* ---------- mark claimed / delete (owner only) ---------- */
    if ($method === 'POST' && in_array($action, ['claim', 'delete'], true)) {
        $id = (int)($input['id'] ?? 0);
        $st = $pdo->prepare('SELECT user_id FROM items WHERE id=?');
        $st->execute([$id]);
        $item = $st->fetch();
        if (!$item) respond(['error' => 'Item not found.'], 404);
        if ($item['user_id'] !== null && (int)$item['user_id'] !== $uid) {
            respond(['error' => 'You can only change your own reports.'], 403);
        }
        if ($action === 'claim') {
            $pdo->prepare("UPDATE items SET status='Claimed' WHERE id=?")->execute([$id]);
        } else {
            $st = $pdo->prepare('SELECT filename FROM images WHERE item_id=? OR claim_id IN (SELECT id FROM claims WHERE item_id=?)');
            $st->execute([$id, $id]);
            $names = $st->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('DELETE FROM items WHERE id=?')->execute([$id]);   // claims + image rows cascade
            delete_image_files($names);
        }
        respond(['ok' => true]);
    }

    respond(['error' => 'Unknown request.'], 400);
} catch (PDOException $ex) {
    respond(['error' => 'Server error. Please try again.'], 500);
} catch (RuntimeException $ex) {
    respond(['error' => $ex->getMessage()], 422);
} catch (Throwable $ex) {
    respond(['error' => 'Server error. Please try again.'], 500);
}
