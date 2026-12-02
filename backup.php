<?php
/**
 * Резервные копии каталога.
 *
 * Копируются база, настройки; по понедельникам — ещё и фотографии.
 * Старое чистится само: и база с настройками, и архивы фото хранятся столько,
 * сколько указано в IVU_BACKUP_KEEP_DAYS (по умолчанию 14 дней).
 *
 * Запуск:
 *   - автоматически, не чаще раза в сутки, при первом заходе на сайт или в панель;
 *   - вручную из панели кнопкой «Сделать копию»;
 *   - из консоли: php ~/ivu.ru/public_html/backup.php
 */

declare(strict_types=1);

/** Сколько дней хранить резервные копии (база, настройки, архивы фото). */
const IVU_BACKUP_KEEP_DAYS = 14;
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

function ivuBackupDatabase(string $sourcePath, string $targetPath): void
{
    $temporaryPath = tempnam(dirname($targetPath), '.catalog-');
    if ($temporaryPath === false) {
        throw new RuntimeException('Не удалось создать временный файл базы');
    }

    try {
        if (!chmod($temporaryPath, 0600)) {
            throw new RuntimeException('Не удалось установить права копии базы');
        }
        $source = new SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
        $target = new SQLite3($temporaryPath, SQLITE3_OPEN_READWRITE);
        $source->busyTimeout(5000);
        try {
            if (!$source->backup($target) || $target->querySingle('PRAGMA quick_check') !== 'ok') {
                throw new RuntimeException('Снимок SQLite не прошёл проверку');
            }
        } finally {
            $target->close();
            $source->close();
        }

        if (!rename($temporaryPath, $targetPath)) {
            throw new RuntimeException('Не удалось сохранить снимок SQLite');
        }
    } finally {
        if (is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
    }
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
    try {
        ivuBackupDatabase($db, $dir . "/catalog-$stamp.db");
    } catch (Throwable $error) {
        error_log('SQLite backup: ' . $error->getMessage());
        fclose($lock);
        return ['files' => [], 'error' => 'Не удалось создать проверенную копию SQLite'];
    }
    $files[] = "catalog-$stamp.db";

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
        if (filemtime($f) < time() - IVU_BACKUP_KEEP_DAYS * 86400) {
            @unlink($f);
        }
    }
    foreach (glob($dir . '/config-*.php') ?: [] as $f) {
        if (filemtime($f) < time() - IVU_BACKUP_KEEP_DAYS * 86400) {
            @unlink($f);
        }
    }
    foreach (glob($dir . '/photos-*.tar.gz') ?: [] as $f) {
        if (filemtime($f) < time() - IVU_BACKUP_KEEP_DAYS * 86400) {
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

// запуск из консоли: php backup.php [--photos]
// Фото добавляются по понедельникам автоматически или принудительно с ключом --photos.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $withPhotos = in_array('--photos', $argv ?? [], true);
    $result = ivuBackupRun($withPhotos);
    if ($result['error'] !== '') {
        fwrite(STDERR, 'ошибка: ' . $result['error'] . "\n");
        exit(1);
    }
    echo 'готово: ' . implode(', ', $result['files']) . "\n";
}
