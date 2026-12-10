<?php
/**
 * Голосование за статьи и карточки товаров.
 *
 * GET  votes-api.php?type=post&ids=37,38        — счётчики (и мой голос, если вошёл)
 * POST votes-api.php  {"type":"post","id":37,"value":1}
 *      value: 1 — полезно, -1 — не полезно, 0 — снять голос
 *
 * Голосовать может только пользователь, вошедший через Яндекс ID.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/votes-lib.php';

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

function clientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
}

function ipHash(): string
{
    return substr(hash('sha256', clientIp() . '|ivu-votes'), 0, 16);
}

$user = isset($_SESSION['yandex']) && is_array($_SESSION['yandex']) ? $_SESSION['yandex'] : null;
$userId = ivuVotesUserId($user);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ---------- GET: счётчики ----------
if ($method === 'GET') {
    $type = (string) ($_GET['type'] ?? 'post');
    $type = $type === 'item' ? 'item' : 'post';

    $rawIds = (string) ($_GET['ids'] ?? '');
    if ($rawIds === '') {
        $rawIds = (string) ($_GET['id'] ?? '');
    }
    $ids = array_map('intval', preg_split('/[,\s]+/', $rawIds) ?: []);
    $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        out(['ok' => true, 'items' => new stdClass()]);
    }
    if (count($ids) > 60) {
        $ids = array_slice($ids, 0, 60);
    }

    $counts = ivuVotesFor($type, $ids, $userId);
    $items = [];
    foreach ($counts as $id => $row) {
        $items[(string) $id] = $row;
    }
    out(['ok' => true, 'type' => $type, 'items' => (object) $items]);
}

// ---------- POST: поставить, изменить или снять голос ----------
if ($method === 'POST') {
    if ($userId === '') {
        out(['ok' => false, 'error' => 'Чтобы голосовать, войдите через Яндекс ID.'], 401);
    }

    // Запрос должен идти со своего сайта: JSON + проверка источника отсекают чужой JS.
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

    $type = (string) ($data['type'] ?? 'post');
    $type = $type === 'item' ? 'item' : 'post';
    $entityId = (int) ($data['id'] ?? 0);
    $value = (int) ($data['value'] ?? 0);

    if ($entityId <= 0 || !in_array($value, [1, -1, 0], true)) {
        out(['ok' => false, 'error' => 'Некорректные данные'], 400);
    }

    $pdo = ivuVotesDb();

    // Существование объекта: голосуем только за реальные статьи и товары.
    $table = $type === 'item' ? 'items' : 'posts';
    $exists = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE id = :id');
    $exists->execute([':id' => $entityId]);
    if ((int) $exists->fetchColumn() === 0) {
        out(['ok' => false, 'error' => 'Объект не найден'], 404);
    }

    $ipHash = ipHash();

    // Лимиты: один аккаунт — до 20 голосов в час, один IP — до 60.
    $limit = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE user_id = :u AND updated > :since');
    $limit->execute([':u' => $userId, ':since' => date('c', time() - 3600)]);
    if ((int) $limit->fetchColumn() >= 20) {
        out(['ok' => false, 'error' => 'Слишком много голосов за час, попробуйте позже.'], 429);
    }
    $ipLimit = $pdo->prepare('SELECT COUNT(*) FROM votes WHERE ip_hash = :ip AND updated > :since');
    $ipLimit->execute([':ip' => $ipHash, ':since' => date('c', time() - 3600)]);
    if ((int) $ipLimit->fetchColumn() >= 60) {
        out(['ok' => false, 'error' => 'Слишком много голосов с этого адреса.'], 429);
    }

    $name = mb_substr(trim((string) ($user['name'] ?? '')), 0, 80, 'UTF-8');
    $email = mb_substr(trim((string) ($user['email'] ?? '')), 0, 120, 'UTF-8');

    if ($value === 0) {
        $pdo->prepare('DELETE FROM votes WHERE entity_type = :t AND entity_id = :id AND user_id = :u')
            ->execute([':t' => $type, ':id' => $entityId, ':u' => $userId]);
    } else {
        $pdo->prepare(
            'INSERT INTO votes (entity_type, entity_id, user_id, user_name, user_email, value, created, updated, ip_hash)
             VALUES (:t, :id, :u, :name, :email, :value, :now, :now, :ip)
             ON CONFLICT (entity_type, entity_id, user_id)
             DO UPDATE SET value = excluded.value, updated = excluded.updated, ip_hash = excluded.ip_hash,
                           user_name = excluded.user_name, user_email = excluded.user_email'
        )->execute([
            ':t' => $type,
            ':id' => $entityId,
            ':u' => $userId,
            ':name' => $name,
            ':email' => $email,
            ':value' => $value,
            ':now' => date('c'),
            ':ip' => $ipHash,
        ]);
    }

    $counts = ivuVotesFor($type, [$entityId], $userId)[$entityId] ?? ['likes' => 0, 'dislikes' => 0, 'my' => 0];
    out(['ok' => true, 'counts' => $counts]);
}

out(['ok' => false, 'error' => 'Метод не поддерживается'], 405);
