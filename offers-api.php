<?php
/**
 * Предложения цены для барахолки.
 *
 * GET  offers-api.php?item=14        — лучшая сумма и количество предложений
 * POST offers-api.php {"item":14,"amount":15000,"name":"Иван","contact":"...","comment":"..."}
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/offers-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = dirname(__DIR__);
$configFile = $base . '/data/config.php';

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
if (is_file($configFile)) {
    require_once $configFile;
}

function out(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ipHash(): string
{
    return substr(hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '') . '|ivu-offers'), 0, 16);
}

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    $itemId = (int) ($_GET['item'] ?? 0);
    if ($itemId <= 0) {
        out(['ok' => false, 'error' => 'Не указан товар'], 400);
    }
    $stats = ivuOffersFor([$itemId])[$itemId] ?? ['max' => 0, 'count' => 0];
    out(['ok' => true, 'max' => $stats['max'], 'count' => $stats['count']]);
}

if ($method === 'POST') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $source = $origin !== '' ? $origin : $referer;
    if ($source !== '') {
        $host = (string) parse_url($source, PHP_URL_HOST);
        if ($host !== 'ivu.ru' && $host !== 'www.ivu.ru') {
            out(['ok' => false, 'error' => 'Запрос с чужого сайта'], 403);
        }
    }

    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        out(['ok' => false, 'error' => 'Некорректный запрос'], 400);
    }

    // ловушка для ботов: заполненное скрытое поле
    if (trim((string) ($data['hp'] ?? '')) !== '') {
        out(['ok' => true, 'max' => 0, 'count' => 0]);
    }

    $itemId = (int) ($data['item'] ?? 0);
    $amount = (int) ($data['amount'] ?? 0);
    $name = trim((string) ($data['name'] ?? ''));
    $contact = trim((string) ($data['contact'] ?? ''));
    $comment = trim((string) ($data['comment'] ?? ''));

    if ($itemId <= 0 || $amount <= 0 || $name === '' || $contact === '') {
        out(['ok' => false, 'error' => 'Заполните цену, имя и контакт'], 400);
    }
    if (mb_strlen($name, 'UTF-8') > 60 || mb_strlen($contact, 'UTF-8') > 120 || mb_strlen($comment, 'UTF-8') > 400) {
        out(['ok' => false, 'error' => 'Слишком длинный текст'], 400);
    }
    if ($amount > 100000000) {
        out(['ok' => false, 'error' => 'Слишком большая сумма'], 400);
    }

    $pdo = ivuOffersDb();
    $itemStmt = $pdo->prepare('SELECT id, title, category, sold FROM items WHERE id = :id');
    $itemStmt->execute([':id' => $itemId]);
    $item = $itemStmt->fetch();
    if (!$item || $item['category'] !== 'used') {
        out(['ok' => false, 'error' => 'Предложения принимаем только по барахолке'], 404);
    }
    if ((int) $item['sold'] === 1) {
        out(['ok' => false, 'error' => 'Этот товар уже продан'], 409);
    }

    $ip = ipHash();
    // не больше 5 предложений в час с одного адреса
    $limit = $pdo->prepare('SELECT COUNT(*) FROM item_offers WHERE ip_hash = :ip AND created > :since');
    $limit->execute([':ip' => $ip, ':since' => date('c', time() - 3600)]);
    if ((int) $limit->fetchColumn() >= 5) {
        out(['ok' => false, 'error' => 'Слишком много предложений за час, попробуйте позже.'], 429);
    }

    $user = isset($_SESSION['yandex']) && is_array($_SESSION['yandex']) ? $_SESSION['yandex'] : null;
    $userId = $user ? (string) ($user['id'] ?? $user['email'] ?? '') : '';

    $pdo->prepare('INSERT INTO item_offers (item_id, amount, name, contact, comment, user_id, created, ip_hash)
        VALUES (:item, :amount, :name, :contact, :comment, :user, :created, :ip)')
        ->execute([
            ':item' => $itemId,
            ':amount' => $amount,
            ':name' => $name,
            ':contact' => $contact,
            ':comment' => $comment,
            ':user' => $userId,
            ':created' => date('c'),
            ':ip' => $ip,
        ]);

    $stats = ivuOffersFor([$itemId])[$itemId] ?? ['max' => 0, 'count' => 0];
    out(['ok' => true, 'max' => $stats['max'], 'count' => $stats['count']]);
}

out(['ok' => false, 'error' => 'Метод не поддерживается'], 405);
