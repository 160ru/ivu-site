<?php
/**
 * Резервные копии каталога.
 *
 * Копируются база, настройки; по понедельникам — ещё и фотографии.
 * Старое чистится само: база и настройки хранятся 30 дней, архивы фото — 60.
 *
 * Запуск:
 *   - автоматически, не чаще раза в сутки, при первом заходе на сайт или в панель;
 *   - вручную из панели кнопкой «Сделать копию»;
 *   - из консоли: php ~/ivu.ru/public_html/backup.php
 */

declare(strict_types=1);
// Прямой заход браузером — служебный скрипт, отдаём 404.
// Из других файлов его подключают через require, там проверка не срабатывает.
if (PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__
) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>Страница не найдена</title></head>'
        . '<body><h1>Страница не найдена</h1><p><a href="/">На главную</a></p></body></html>';
    exit;
}

function ivuBackupPaths(): array
{
    $base = dirname(__DIR__);           // ~/ivu.ru
    return [
        'data' => $base . '/data',
        'backup' => $base . '/data/backup',
        'uploads' => __DIR__ . '/uploads',
    ];
}

/** Сколько секунд прошло с прошлой копии; null — копий не было. */
function ivuBackupAge(): ?int
{
    $stamp = ivuBackupPaths()['backup'] . '/.last-run';
    if (!is_file($stamp)) {
        return null;
    }
    return time() - (int) filemtime($stamp);
}

/**
 * Делает копию. Возвращает список созданных файлов (пустой — если нечего копировать).
 *
 * @return array{files: string[], error: string}
 */
function ivuBackupRun(bool $withPhotos = false): array
{
    $paths = ivuBackupPaths();
    $dir = $paths['backup'];

    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        return ['files' => [], 'error' => 'Не удалось создать папку для копий'];
    }

    // одновременно две копии не делаем
    $lock = @fopen($dir . '/.lock', 'c');
    if ($lock === false) {
        return ['files' => [], 'error' => 'Не удалось поставить блокировку'];
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return ['files' => [], 'error' => 'Копия уже делается, подождите'];
    }

    $stamp = date('Y-m-d');
    $files = [];

    $db = $paths['data'] . '/catalog.db';
    if (is_file($db) && @copy($db, $dir . "/catalog-$stamp.db")) {
        $files[] = "catalog-$stamp.db";
    }

    $config = $paths['data'] . '/config.php';
    if (is_file($config) && @copy($config, $dir . "/config-$stamp.php")) {
        @chmod($dir . "/config-$stamp.php", 0600);
        $files[] = "config-$stamp.php";
    }

    // фото — по понедельникам или по прямой просьбе.
    // Из веб-запроса архив собираем в фоне, чтобы не задерживать посетителя.
    $isMonday = (int) date('N') === 1;
    if (($withPhotos || $isMonday) && is_dir($paths['uploads'])) {
        $tar = $dir . "/photos-$stamp.tar.gz";
        $cmd = 'tar czf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($paths['uploads']) . ' . 2>/dev/null';
        if (PHP_SAPI === 'cli') {
            $out = [];
            $code = 1;
            @exec($cmd, $out, $code);
            if ($code === 0 && is_file($tar)) {
                $files[] = "photos-$stamp.tar.gz";
            }
        } else {
            @exec('nohup ' . $cmd . ' > /dev/null 2>&1 &');
        }
    }

    // чистка старого
    foreach (glob($dir . '/catalog-*.db') ?: [] as $f) {
        if (filemtime($f) < time() - 30 * 86400) {
            @unlink($f);
        }
    }
    foreach (glob($dir . '/config-*.php') ?: [] as $f) {
        if (filemtime($f) < time() - 30 * 86400) {
            @unlink($f);
        }
    }
    foreach (glob($dir . '/photos-*.tar.gz') ?: [] as $f) {
        if (filemtime($f) < time() - 60 * 86400) {
            @unlink($f);
        }
    }

    @file_put_contents($dir . '/.last-run', date('c'));

    flock($lock, LOCK_UN);
    fclose($lock);

    return ['files' => $files, 'error' => ''];
}

/** Копия не чаще раза в сутки — вызывается при заходах на сайт. */
function ivuBackupMaybe(): void
{
    $age = ivuBackupAge();
    if ($age !== null && $age < 86400) {
        return;
    }
    // не тормозим страницу: ошибки глушим, время ограничено проверкой файлов
    @ivuBackupRun(false);
}

// запуск из консоли: php backup.php
if (PHP_SAPI === 'cli') {
    $result = ivuBackupRun(true);
    echo $result['error'] !== '' ? 'ошибка: ' . $result['error'] . "\n" : 'готово: ' . implode(', ', $result['files']) . "\n";
}
