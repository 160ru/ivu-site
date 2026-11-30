<?php
/**
 * Логирование ошибок PHP в файл вне сайта.
 *
 * По умолчанию на этом хостинге ошибки никуда не пишутся: display_errors выключен,
 * error_log не задан. Из-за этого сбой в скрипте проходит незаметно — страница
 * просто отдаёт пустоту.
 *
 * Подключается первой строкой в каждом PHP-файле сайта.
 * Файл журнала: data/php-errors.log (вне public_html, из браузера недоступен).
 */

declare(strict_types=1);

if (defined('IVU_LOGGER_READY')) {
    return;
}
define('IVU_LOGGER_READY', true);

// logger.php лежит в public_html, значит site root — на уровень выше
$logFile = dirname(__DIR__) . '/data/php-errors.log';

error_reporting(E_ALL);
ini_set('display_errors', '0');   // посетитель не должен видеть тексты ошибок
ini_set('log_errors', '1');
ini_set('error_log', $logFile);

// если файла ещё нет — создаём с закрытыми правами
if (!is_file($logFile)) {
    @touch($logFile);
    @chmod($logFile, 0600);
}

// резервная копия: не чаще раза в сутки, тихо и без влияния на страницу
if (is_file(__DIR__ . '/backup.php')) {
    require_once __DIR__ . '/backup.php';
    if (function_exists('ivuBackupMaybe') && PHP_SAPI !== 'cli') {
        ivuBackupMaybe();
    }
}
