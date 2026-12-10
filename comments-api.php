<?php
/**
 * Вопросы и комментарии к товарам.
 *
 * GET  comments-api.php?item=12          — опубликованные вопросы товара
 * POST comments-api.php (JSON)           — отправить вопрос на проверку
 *      { item, name, text, phone, email, hp }
 *
 * Новые вопросы сохраняются неподтверждёнными: их видно в панели /admin/,
 * на сайте они появляются после нажатия «Опубликовать».
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';
$configFile = $base . '/data/config.php';

// Чтение вопросов не требует сессии, почты и Телеграма — грузим их только при отправке.
$loggedUser = null;
$yandexReady = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    if (is_file($configFile)) {
        require_once $configFile;
    }
    require_once __DIR__ . '/mailer.php';
    require_once __DIR__ . '/notify.php';
    $yandexReady = defined('YANDEX_CLIENT_ID') && YANDEX_CLIENT_ID !== ''
        && defined('YANDEX_CLIENT_SECRET') && YANDEX_CLIENT_SECRET !== '';
    $loggedUser = isset($_SESSION['yandex']) && is_array($_SESSION['yandex']) ? $_SESSION['yandex'] : null;
}

function out(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function db(): PDO
{
    global $dbFile;
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            item_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            text TEXT NOT NULL,
            contact TEXT DEFAULT "",
            created TEXT NOT NULL,
            approved INTEGER NOT NULL DEFAULT 0,
            ip_hash TEXT DEFAULT ""
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS post_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            text TEXT NOT NULL,
            contact TEXT DEFAULT "",
            created TEXT NOT NULL,
            approved INTEGER NOT NULL DEFAULT 0,
            ip_hash TEXT DEFAULT ""
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT
        )');
    }
    return $pdo;
}

function clean(string $value, int $limit): string
{
    $value = trim(strip_tags($value));
    $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    return mb_substr($value, 0, $limit);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = db();

    // ---------- чтение ----------
    if ($method === 'GET') {
        $isPost = ($_GET['type'] ?? '') === 'post';

        if ($isPost) {
            $postId = (int) ($_GET['post'] ?? 0);
            if ($postId <= 0) {
                out(['error' => 'нет записи'], 400);
            }
            $stmt = $pdo->prepare('SELECT id, name, text, created, parent_id, is_staff FROM post_comments
                WHERE post_id = :id AND approved = 1 ORDER BY created ASC LIMIT 200');
            $stmt->execute([':id' => $postId]);
        } else {
            $item = (int) ($_GET['item'] ?? 0);
            if ($item <= 0) {
                out(['error' => 'нет товара'], 400);
            }
            $stmt = $pdo->prepare('SELECT id, name, text, created, parent_id, is_staff FROM comments
                WHERE item_id = :id AND approved = 1 ORDER BY created ASC LIMIT 100');
            $stmt->execute([':id' => $item]);
        }

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = [
                'name' => $row['name'],
                'text' => $row['text'],
                'date' => date('d.m.Y', strtotime($row['created'])),
            ];
        }

        out(['count' => count($items), 'items' => $items]);
    }

    if ($method !== 'POST') {
        out(['error' => 'метод не поддерживается'], 405);
    }

    // ---------- отправка ----------
    $raw = file_get_contents('php://input');
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }

    // ловушка для роботов: скрытое поле должно остаться пустым
    if (!empty($data['hp'])) {
        out(['ok' => true]);   // роботу отвечаем «успешно», чтобы не искал обход
    }

    $isPost = ($data['type'] ?? '') === 'post';
    $item = $isPost ? 0 : (int) ($data['item'] ?? 0);
    $postId = $isPost ? (int) ($data['post'] ?? 0) : 0;
    $name = clean((string) ($data['name'] ?? ''), 60);
    $text = clean((string) ($data['text'] ?? ''), 1500);
    // Поле contact используют блог и ранее открытые формы товаров.
    $contact = clean((string) ($data['contact'] ?? ''), 80);
    $contactLines = [];
    if (!$isPost) {
        $phone = clean((string) ($data['phone'] ?? ''), 40);
        $email = trim((string) ($data['email'] ?? ''));
        if ($phone !== '') {
            $contactLines[] = 'Телефон: ' . $phone;
        }
        if ($email !== '') {
            if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                out(['error' => 'Проверьте адрес электронной почты'], 400);
            }
            $contactLines[] = 'Почта: ' . $email;
        }
    }
    $contactDetails = implode("\n", $contactLines);
    $parentId = (int) ($data['parent'] ?? 0);

    // Писать можно без входа. Если вошёл через Яндекс — берём имя из профиля.
    if ($loggedUser !== null) {
        $name = clean((string) ($loggedUser['name'] ?? ''), 60);
        if (mb_strlen($name) < 2) {
            $name = 'Пользователь Яндекса';
        }
    }

    if ($isPost) {
        if ($postId <= 0) {
            out(['error' => 'Запись не найдена'], 400);
        }
        $exists = $pdo->prepare('SELECT 1 FROM posts WHERE id = :id AND published = 1');
        $exists->execute([':id' => $postId]);
    } else {
        if ($item <= 0) {
            out(['error' => 'Товар не найден'], 400);
        }
        $exists = $pdo->prepare('SELECT title FROM items WHERE id = :id');
        $exists->execute([':id' => $item]);
    }
    $target = $exists->fetchColumn();
    if ($target === false) {
        out(['error' => 'Не найдено'], 404);
    }

    if (mb_strlen($name) < 2) {
        out(['error' => 'Напишите, как к вам обращаться'], 400);
    }
    if (mb_strlen($text) < 10) {
        out(['error' => 'Сообщение слишком короткое — добавьте пару слов'], 400);
    }

    $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . 'ivu-catalog');
    $table = $isPost ? 'post_comments' : 'comments';
    $rate = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ip_hash = :ip AND created > :since');
    $rate->execute([':ip' => $ipHash, ':since' => date('c', time() - 3600)]);
    if ((int) $rate->fetchColumn() >= 5) {
        out(['error' => 'Слишком много сообщений подряд. Попробуйте через час.'], 429);
    }

    $autoApprove = $pdo->query("SELECT value FROM settings WHERE key = 'auto_approve'")->fetchColumn();
    // Вошедшим через Яндекс ID публикуем сразу: аккаунт подтверждает, что это живой человек.
    if ($loggedUser !== null) {
        $autoApprove = '1';
    }

    if ($isPost) {
        $stmt = $pdo->prepare('INSERT INTO post_comments (post_id, parent_id, name, text, contact, created, approved, ip_hash)
            VALUES (:post, :parent, :name, :text, :contact, :created, :approved, :ip)');
    } else {
        $stmt = $pdo->prepare('INSERT INTO comments (item_id, parent_id, name, text, contact, created, approved, ip_hash)
            VALUES (:item, :parent, :name, :text, :contact, :created, :approved, :ip)');
    }
      // отвечать можно только на сообщение из этого же товара или записи
      if ($parentId > 0) {
          $parentTable = $isPost ? 'post_comments' : 'comments';
          $parentCol = $isPost ? 'post_id' : 'item_id';
          $parentVal = $isPost ? $postId : $item;
          $check = $pdo->prepare('SELECT COUNT(*) FROM ' . $parentTable . ' WHERE id = :id AND ' . $parentCol . ' = :owner');
          $check->execute([':id' => $parentId, ':owner' => $parentVal]);
          if ((int) $check->fetchColumn() === 0) {
              $parentId = 0;
          }
      }

    $values = [
          ':parent' => $parentId,
        ':name' => $name,
        ':text' => $text,
        ':contact' => $contactDetails !== '' ? $contactDetails : $contact,
        ':created' => date('c'),
        ':approved' => $autoApprove === '1' ? 1 : 0,
        ':ip' => $ipHash,
    ];
    $stmt->execute($values + ($isPost ? [':post' => $postId] : [':item' => $item]));

    // письмо — чтобы не проверять панель вручную
    $notifyTo = defined('COMMENT_EMAIL') && COMMENT_EMAIL !== '' ? COMMENT_EMAIL : 'it@ivu.ru';
    $subject = ($isPost ? 'Новый комментарий к записи' : 'Новый вопрос на сайте')
        . ($autoApprove === '1' ? ' (опубликован)' : ' (ждёт проверки)');
    $reference = $isPost ? 'Запись №' . $postId : 'Товар №' . $item;
    if (!$isPost && trim((string) $target) !== '') {
        $reference .= ' — ' . trim((string) $target);
    }
    $mailContact = $contactDetails !== '' ? $contactDetails : 'Связь: ' . ($contact !== '' ? $contact : 'не указана');
    $body = $reference . "\n"
        . 'Имя: ' . $name . "\n"
        . $mailContact . "\n\n"
        . $text . "\n\n"
        . "Панель: https://ivu.ru/admin/\n";
    ivuMail($notifyTo, $subject, $body);

    $what = $isPost ? '💬 <b>Комментарий в блоге</b>' : '❓ <b>Вопрос к товару</b>';
    ivuTelegram($what . "\n"
        . 'Имя: ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "\n"
        . ($contact !== '' ? 'Связь: ' . htmlspecialchars($contact, ENT_QUOTES, 'UTF-8') . "\n" : '')
        . "\n" . htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));

    out(['ok' => true, 'moderated' => $autoApprove !== '1']);
} catch (Throwable $error) {
    out(['error' => 'Не удалось сохранить. Попробуйте позже.'], 500);
}
