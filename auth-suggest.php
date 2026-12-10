<?php
/**
 * Вспомогательная страница для мгновенной авторизации Яндекс ID.
 * Открывается на несколько миллисекунд в iframe, принимает OAuth-токен
 * и передаёт его на основную страницу сайта.
 *
 * Адрес этой страницы должен быть указан в Redirect URI приложения
 * на oauth.yandex.ru: https://ivu.ru/auth-suggest.php
 */

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<script src="https://yastatic.net/s3/passport-sdk/autofill/v1/sdk-suggest-token-with-polyfills-latest.js"></script>
</head>
<body>
<script>
  YaSendSuggestToken('https://ivu.ru', { flag: true });
</script>
</body>
</html>
