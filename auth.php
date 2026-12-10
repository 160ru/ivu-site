<?php
/**
 * Вход через Яндекс ID.
 *
 * ?action=me        — кто вошёл (JSON)
 * ?action=start     — отправляет на страницу Яндекса (item — возврат к вопросу о товаре)
 * ?action=callback  — принимает код, получает профиль
 * ?action=logout    — выйти
 *
 * Работает, только если в data/config.php заданы YANDEX_CLIENT_ID
 * и YANDEX_CLIENT_SECRET. Пока их нет — ?action=me отвечает
 * {"configured":false}, и форма вопросов работает по-старому.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = dirname(__DIR__);
$configFile = $base . '/data/config.php';

if (is_file($configFile)) {
    require $configFile;
}

$clientId = defined('YANDEX_CLIENT_ID') ? (string) YANDEX_CLIENT_ID : '';
$clientSecret = defined('YANDEX_CLIENT_SECRET') ? (string) YANDEX_CLIENT_SECRET : '';
$configured = $clientId !== '' && $clientSecret !== '';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'ivu.ru';
$redirectUri = $scheme . '://' . $host . '/auth.php?action=callback';

$action = $_GET['action'] ?? 'me';

function jsonOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function sessionUser(): ?array
{
    return isset($_SESSION['yandex']) && is_array($_SESSION['yandex']) ? $_SESSION['yandex'] : null;
}

if ($action === 'me') {
    $user = sessionUser();
    jsonOut([
        'configured' => $configured,
        'authorized' => $user !== null,
        'user' => $user,
        'redirect' => $redirectUri,
        'client_id' => $clientId,
        'suggest_redirect' => 'https://ivu.ru/auth-suggest.php',
        'suggest_ready' => defined('YANDEX_SUGGEST') ? (bool) YANDEX_SUGGEST : false,
    ]);
}

// Мгновенный вход: виджет Яндекса присылает OAuth-токен, по нему получаем профиль.
if ($action === 'suggest') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        jsonOut(['error' => 'метод не поддерживается'], 405);
    }
    $rawPayload = (string) file_get_contents('php://input');
    $payloadData = json_decode($rawPayload, true);
    $tokenValue = is_array($payloadData) ? trim((string) ($payloadData['token'] ?? '')) : '';
    if ($tokenValue === '') {
        jsonOut(['error' => 'Нет токена'], 400);
    }

    $suggestProfile = fetchProfile($tokenValue);
    if ($suggestProfile === null) {
        jsonOut(['error' => 'Не удалось получить профиль'], 502);
    }

    $suggestLogin = mb_strtolower(trim((string) ($suggestProfile['login'] ?? '')));
    $suggestEmail = mb_strtolower(trim((string) ($suggestProfile['default_email'] ?? '')));
    $suggestName = 'Пользователь Яндекса';
    foreach ([$suggestProfile['display_name'] ?? '', $suggestProfile['real_name'] ?? '', $suggestLogin] as $candidate) {
        $candidate = trim(strip_tags((string) $candidate));
        if (mb_strlen($candidate) >= 2) {
            $suggestName = $candidate;
            break;
        }
    }

    if (($_SESSION['auth_via'] ?? '') === 'yandex') {
        unset($_SESSION['auth'], $_SESSION['auth_via']);
    }
    session_regenerate_id(true);
    $_SESSION['yandex'] = [
        'id' => (string) ($suggestProfile['id'] ?? ''),
        'login' => $suggestLogin,
        'name' => $suggestName,
        'email' => $suggestEmail,
    ];

    jsonOut(['ok' => true, 'user' => $_SESSION['yandex']]);
}

if ($action === 'logout') {
    unset($_SESSION['yandex']);
    $back = $_SERVER['HTTP_REFERER'] ?? '/used.html';
    header('Location: ' . $back);
    exit;
}

if (!$configured) {
    jsonOut(['error' => 'Вход через Яндекс не настроен'], 400);
}

if ($action === 'start') {
    $item = null;
    if (isset($_GET['item'])) {
        $item = filter_var($_GET['item'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($item === false) {
            jsonOut(['error' => 'Некорректный номер товара'], 400);
        }
    }
    $state = bin2hex(random_bytes(12));
    $_SESSION['yandex_state'] = $state;
    $_SESSION['yandex_question_item'] = $item;

    // Куда вернуть после входа: на ту же страницу сайта или в панель.
    $return = '/';
    if (!empty($_GET['admin'])) {
        $return = '/admin/';
    } elseif (isset($_GET['return'])) {
        $candidate = (string) $_GET['return'];
        if ($candidate !== '' && $candidate[0] === '/' && strpos($candidate, '//') !== 0) {
            $return = $candidate;
        }
    }
    $_SESSION['yandex_return'] = $return;

    $url = 'https://oauth.yandex.ru/authorize?' . http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'state' => $state,
        'scope' => 'login:email login:info',
    ]);
    header('Location: ' . $url);
    exit;
}

if ($action === 'callback') {
    $state = $_GET['state'] ?? '';
    $code = $_GET['code'] ?? '';

    // Яндекс может вернуть отказ — показываем понятную страницу, а не JSON.
    if (isset($_GET['error'])) {
        unset($_SESSION['yandex_state'], $_SESSION['yandex_question_item'], $_SESSION['yandex_return']);
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="ru"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Вход отменён</title></head><body style="font:16px system-ui;max-width:560px;margin:80px auto;padding:0 20px;color:#0d1b2a">'
            . '<h1 style="font-size:22px">Вход отменён</h1>'
            . '<p>Яндекс не разрешил вход. Вопрос можно задать и без авторизации — '
            . 'только он пройдёт проверку перед публикацией.</p>'
            . '<p><a href="/">Вернуться на сайт</a> · <a href="/admin/">Панель по паролю</a></p>'
            . '</body></html>';
        exit;
    }

    if (empty($_SESSION['yandex_state']) || !hash_equals($_SESSION['yandex_state'], (string) $state)) {
        jsonOut(['error' => 'Сессия входа устарела — попробуйте снова'], 400);
    }
    $item = $_SESSION['yandex_question_item'] ?? null;
    $returnTo = (string) ($_SESSION['yandex_return'] ?? '/');
    unset($_SESSION['yandex_state'], $_SESSION['yandex_question_item'], $_SESSION['yandex_return']);
    if ($code === '') {
        jsonOut(['error' => 'Яндекс не передал код авторизации'], 400);
    }

    $token = exchangeCode($code, $clientId, $clientSecret);
    if ($token === null) {
        jsonOut(['error' => 'Не удалось получить доступ у Яндекса'], 502);
    }

    $profile = fetchProfile($token);
    if ($profile === null) {
        jsonOut(['error' => 'Не удалось получить профиль'], 502);
    }

    $login = mb_strtolower(trim((string) ($profile['login'] ?? '')));
    $email = mb_strtolower(trim((string) ($profile['default_email'] ?? '')));

    // Доступ в панель проверяет сама панель по списку YANDEX_ALLOW.
    // Обычный вход на сайт открыт всем: он нужен, чтобы задавать вопросы.

    $name = 'Пользователь Яндекса';
    foreach ([$profile['display_name'] ?? '', $profile['real_name'] ?? '', $login] as $candidate) {
        $candidate = trim(strip_tags((string) $candidate));
        if (mb_strlen($candidate) >= 2) {
            $name = $candidate;
            break;
        }
    }

    if (($_SESSION['auth_via'] ?? '') === 'yandex') {
        unset($_SESSION['auth'], $_SESSION['auth_via']);
    }
    session_regenerate_id(true);
    $_SESSION['yandex'] = [
        'id' => (string) ($profile['id'] ?? ''),
        'login' => $login,
        'name' => $name,
        'email' => $email,
    ];
    header('Location: ' . ($item === null ? $returnTo : '/tovar/' . $item . '#comment-form'));
    exit;
}

jsonOut(['error' => 'Неизвестное действие'], 404);

function exchangeCode(string $code, string $clientId, string $clientSecret): ?string
{
    $ch = curl_init('https://oauth.yandex.ru/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($status !== 200 || !is_string($response)) {
        return null;
    }
    $data = json_decode($response, true);
    return isset($data['access_token']) ? (string) $data['access_token'] : null;
}

function fetchProfile(string $token): ?array
{
    $ch = curl_init('https://login.yandex.ru/info?format=json');
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . $token],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($status !== 200 || !is_string($response)) {
        return null;
    }
    $data = json_decode($response, true);
    return is_array($data) ? $data : null;
}
