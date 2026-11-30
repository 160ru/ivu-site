<?php
/**
 * Лента на главной: свои статьи из блога + пара внешних новостей.
 *
 * Адрес: /news-api.php
 * Свои статьи берутся из базы (posts), внешние — из data/news.json.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';
$newsFile = __DIR__ . '/data/news.json';

$own = [];
if (is_file($dbFile)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $rows = $pdo->query('SELECT slug, title, excerpt, cover, created FROM posts
            WHERE published = 1 ORDER BY created DESC, id DESC LIMIT 3')->fetchAll();
        foreach ($rows as $row) {
            $own[] = [
                'slug' => (string) $row['slug'],
                'title' => (string) $row['title'],
                'excerpt' => (string) $row['excerpt'],
                'cover' => $row['cover'] !== '' ? '/uploads/blog/' . $row['cover'] : '',
                'coverCard' => (static function (string $cover): string {
                    if ($cover === '') { return ''; }
                    $card = '/uploads/blog/card/' . preg_replace('/\.jpg$/i', '.webp', $cover);
                    return is_file(__DIR__ . $card) ? $card : '';
                })((string) $row['cover']),
                'date' => (string) $row['created'],
                'url' => '/blog/' . (string) $row['slug'],
            ];
        }
    } catch (Throwable $e) {
        // база недоступна — отдадим только внешние
    }
}

$external = [];
if (is_file($newsFile)) {
    $data = json_decode((string) file_get_contents($newsFile), true);
    if (is_array($data) && !empty($data['items']) && is_array($data['items'])) {
        foreach (array_slice($data['items'], 0, 2) as $item) {
            if (empty($item['title']) || empty($item['url'])) {
                continue;
            }
            $external[] = [
                'title' => (string) $item['title'],
                'url' => (string) $item['url'],
                'date' => (string) ($item['date'] ?? ''),
                'source' => (string) ($item['source'] ?? ''),
            ];
        }
    }
}

echo json_encode(['own' => $own, 'external' => $external], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
