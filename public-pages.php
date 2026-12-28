<?php
/** Начальное содержимое главной и барахолки. JS дополняет его после загрузки API. */
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!in_array($path, ['/', '/index.html', '/used.html'], true)) {
    http_response_code(404);
    readfile(__DIR__ . '/404.html');
    exit;
}

require_once __DIR__ . '/logger.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');

function pageEscape(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pagePhoto(string $folder, string $file, string $attributes): string
{
    if ($file === '') return '';
    $base = '/uploads/' . $folder . '/';
    $file = basename($file);
    $small = preg_replace('/\.jpg$/i', '.webp', $file);
    $source = is_file(__DIR__ . $base . 'card/' . $small)
        ? '<source type="image/webp" srcset="' . $base . 'card/' . rawurlencode($small) . '">'
        : '';
    return '<picture>' . $source . '<img src="' . $base . rawurlencode($file)
        . '" alt="" loading="lazy" ' . $attributes . '></picture>';
}

function recentPosts(SQLite3 $db): string
{
    $posts = $db->query('SELECT slug, title, excerpt, cover FROM posts
        WHERE published = 1 ORDER BY created DESC, id DESC LIMIT 3');
    $html = '';
    while ($post = $posts->fetchArray(SQLITE3_ASSOC)) {
        $html .= '<li class="news-card"><a class="news-card__link" href="/blog/'
            . rawurlencode($post['slug']) . '">'
            . pagePhoto('blog', (string) $post['cover'], 'class="news-card__img" width="400" height="240"')
            . '<span class="news-card__title">' . pageEscape($post['title']) . '</span>'
            . '<span class="news-card__text">' . pageEscape($post['excerpt']) . '</span></a></li>';
    }
    return $html;
}

function usedItems(SQLite3 $db): string
{
    $items = $db->query("SELECT id, title, price, sold,
        (SELECT file FROM photos WHERE item_id = items.id ORDER BY ord, id LIMIT 1) AS photo
        FROM items WHERE category = 'used' ORDER BY sold, created DESC, id DESC");
    $html = '';
    while ($item = $items->fetchArray(SQLITE3_ASSOC)) {
        $url = '/tovar/' . (int) $item['id'];
        $title = pageEscape($item['title']);
        $price = $item['price'] > 0 ? number_format((int) $item['price'], 0, '', ' ') . ' ₽' : 'Цена по запросу';
        $html .= '<article class="product">';
        if ($item['photo']) {
            $html .= '<a class="product__media" href="' . $url . '" aria-label="' . $title . '">'
                . pagePhoto('products', $item['photo'], 'width="640" height="480"') . '</a>';
        }
        $html .= '<div class="product__body"><h2 class="product__title"><a href="' . $url . '">'
            . $title . '</a></h2><p class="product__price">'
            . ($item['sold'] ? 'Продано' : $price) . '</p></div></article>';
    }
    return $html === '' ? '<p class="catalog-empty">Пока нет лотов.</p>'
        : '<div class="catalog-grid" data-initial-catalog>' . $html . '</div>';
}

$used = $path === '/used.html';
$template = file_get_contents(__DIR__ . ($used ? '/used.html' : '/index.html'));
$marker = $used ? '<!-- used-items -->' : '<!-- recent-posts -->';
try {
    $db = new SQLite3(dirname(__DIR__) . '/data/catalog.db', SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(500);
    $content = $used ? usedItems($db) : recentPosts($db);
    $db->close();
} catch (Throwable $e) {
    error_log('public-pages: ' . $e->getMessage());
    $content = $used ? '<p class="catalog-empty">Уточните наличие по телефону <a href="tel:+74932353070">+7 4932 353070</a>.</p>' : '';
}
echo str_replace($marker, $content, $template);
