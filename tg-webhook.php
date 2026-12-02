<?php
/**
 * Приём сообщений Telegram-бота @ivu_orders_bot.
 *
 * Зачем: кнопка «Написать» на сайте ведёт в чат бота. Сообщения посетителей
 * пересылаются владельцу (TELEGRAM_CHAT_ID), посетитель получает автоответ.
 *
 * Подключение (один раз):
 *   https://api.telegram.org/bot<TOKEN>/setWebhook?url=https://ivu.ru/tg-webhook.php?secret=<SECRET>
 * где SECRET = hash_hmac('sha256', 'tg-webhook', ADMIN_PASSWORD_HASH).
 *
 * Защита: секрет в query, лимит сообщений на чат (5 в час), обрезка длины,
 * игнор сообщений от самого владельца и от ботов.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';

header('Content-Type: application/json; charset=utf-8');

$base = dirname(__DIR__);
$configFile = $base . '/data/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('{"ok":false}');
}
require $configFile;

$token = defined('TELEGRAM_TOKEN') ? (string) TELEGRAM_TOKEN : '';
$owner = defined('TELEGRAM_CHAT_ID') ? (string) TELEGRAM_CHAT_ID : '';
$secret = hash_hmac('sha256', 'tg-webhook', (string) (defined('ADMIN_PASSWORD_HASH') ? ADMIN_PASSWORD_HASH : 'ivu'));

if ($token === '' || $owner === '') {
    http_response_code(500);
    exit('{"ok":false}');
}

if (!hash_equals($secret, (string) ($_GET['secret'] ?? ''))) {
    http_response_code(403);
    exit('{"ok":false}');
}

$raw = (string) file_get_contents('php://input');
$update = json_decode($raw, true);
if (!is_array($update)) {
    http_response_code(400);
    exit('{"ok":false}');
}

/** Отправка сообщения через Bot API. */
function tgSend(string $token, string $chatId, string $text, ?int $replyTo = null): void
{
    $payload = [
        'chat_id' => $chatId,
        'text' => $text,
        'disable_web_page_preview' => true,
    ];
    if ($replyTo !== null) {
        $payload['reply_to_message_id'] = $replyTo;
        $payload['allow_sending_without_reply'] = true;
    }
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_TIMEOUT => 10,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

/**
 * Простое ограничение: не больше 5 сообщений с одного чата в час.
 * Хранение — в SQLite (таблица settings), чтобы не заводить файлы.
 */
function tgLimited(string $chatId): bool
{
    $path = dirname(__DIR__) . '/data/catalog.db';
    if (!is_file($path)) {
        return false;
    }
    try {
        $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $key = 'tgrl_' . substr(hash('sha256', $chatId), 0, 16);
        $now = time();
        $window = 3600;
        $limit = 5;
        $pdo->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT)');
        $row = $pdo->prepare('SELECT value FROM settings WHERE key = :k');
        $row->execute([':k' => $key]);
        $data = json_decode((string) $row->fetchColumn(), true);
        if (!is_array($data) || ($data['start'] ?? 0) < $now - $window) {
            $data = ['start' => $now, 'count' => 0];
        }
        $data['count'] = (int) ($data['count'] ?? 0) + 1;
        $pdo->prepare('INSERT INTO settings (key, value) VALUES (:k, :v)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute([':k' => $key, ':v' => json_encode($data)]);
        return $data['count'] > $limit;
    } catch (Throwable $error) {
        return false; // при сбое не блокируем живого человека
    }
}

$message = $update['message'] ?? $update['edited_message'] ?? null;
if (!is_array($message)) {
    exit('{"ok":true}');
}

$chatId = (string) ($message['chat']['id'] ?? '');
$text = trim((string) ($message['text'] ?? ''));
$from = $message['from'] ?? [];
$isBot = (bool) ($from['is_bot'] ?? false);
$username = (string) ($from['username'] ?? '');
$firstName = (string) ($from['first_name'] ?? '');

if ($chatId === '' || $text === '' || $isBot) {
    exit('{"ok":true}');
}

// Сообщения владельца не пересылаем сами себе.
if ($chatId === $owner) {
    exit('{"ok":true}');
}

if (tgLimited($chatId)) {
    tgSend($token, $chatId, 'Слишком много сообщений подряд. Позвоните, пожалуйста: +7 4932 353070 (Пн–Пт 11:00–18:00).');
    exit('{"ok":true}');
}

$text = mb_substr($text, 0, 3000);

if ($text === '/start' || $text === '/help') {
    tgSend($token, $chatId, "Здравствуйте! Это «Интер-техника-Плюс», Иваново.\n"
        . "Напишите, что нужно: компьютер, сервер, 1С, видеонаблюдение, телефония.\n"
        . "Ответим в рабочее время Пн–Пт 11:00–18:00. Телефон: +7 4932 353070.\n"
        . "Адрес: ул. Степанова, 24, литер А, пом. 1002.");
    exit('{"ok":true}');
}

$who = $firstName !== '' ? $firstName : 'Посетитель';
if ($username !== '') {
    $who .= ' (@' . $username . ')';
}

tgSend($token, $owner, "Сообщение с сайта (Telegram-бот):\n" . $who . ', chat ' . $chatId . "\n\n" . $text);
tgSend($token, $chatId, 'Спасибо! Сообщение получили. Ответим в рабочее время Пн–Пт 11:00–18:00. '
    . 'Если срочно — позвоните: +7 4932 353070.');

exit('{"ok":true}');
