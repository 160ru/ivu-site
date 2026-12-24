<?php
/**
 * YML-фид для импорта товаров в сообщество ВКонтакте.
 *
 * Адрес: /vk-yml.php
 * Документация ВК: https://vk.com/faq21697 («Как автоматизировать загрузку товаров»)
 *
 * Отличия от /market-yml.php (Яндекс.Маркет):
 *  - валюта RUB, а не RUR;
 *  - только товары раздела «Новая интересная техника»;
 *  - урезанный набор тегов: ВК игнорирует param/sales_notes и лишние картинки;
 *  - фотографии — оригиналы JPG (WebP ВК не принимает).
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=900');
// Журнал обращений: кто и когда забирал фид (ВК, браузер, проверка).
// Нужен, чтобы убедиться, что ВК действительно импортировал товары.
$logLine = date('c') . "\t" . ($_SERVER['REMOTE_ADDR'] ?? '-') . "\t"
    . substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? '-'), 0, 120) . "\n";
@file_put_contents(dirname(__DIR__) . '/data/vk-yml-hits.log', $logLine, FILE_APPEND);

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';

function vkX(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

if (!is_file($dbFile)) {
    http_response_code(500);
    echo '<?xml version="1.0" encoding="UTF-8"?><error>Нет базы каталога</error>';
    exit;
}

$pdo = new PDO('sqlite:' . $dbFile, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$items = $pdo->query('SELECT id, title, price, shown_date, description, teaser, sold
                      FROM items WHERE category = \'new\' ORDER BY id')->fetchAll();

$photos = [];
foreach ($pdo->query('SELECT item_id, file FROM photos ORDER BY item_id, ord, id') as $row) {
    $photos[(int) $row['item_id']][] = (string) $row['file'];
}

$now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<yml_catalog date="' . $now . '">' . "\n";
echo "  <shop>\n";
echo "    <name>Интер-техника-Плюс</name>\n";
echo "    <company>ООО «Интер-техника-Плюс»</company>\n";
echo "    <url>https://ivu.ru</url>\n";
echo "    <currencies>\n      <currency id=\"RUB\" rate=\"1\"/>\n    </currencies>\n";
echo "    <categories>\n      <category id=\"1\">Новая интересная техника</category>\n    </categories>\n";
echo "    <offers>\n";

foreach ($items as $item) {
    $price = (int) $item['price'];
    if ($price <= 0) {
        continue;
    }

    $id = (int) $item['id'];
    $sold = (int) $item['sold'] === 1;
    $inStock = mb_strtolower(trim((string) $item['shown_date']), 'UTF-8') === 'в наличии';
    $available = !$sold && $inStock ? 'true' : 'false';
    $description = trim((string) $item['description']);
    if ($description === '') {
        $description = trim((string) $item['teaser']);
    }
    $photoList = $photos[$id] ?? [];

    echo '      <offer id="' . $id . '" available="' . $available . '">' . "\n";
    echo '        <name>' . vkX((string) $item['title']) . '</name>' . "\n";
    echo '        <price>' . $price . '</price>' . "\n";
    echo "        <currencyId>RUB</currencyId>\n";
    echo "        <categoryId>1</categoryId>\n";
    echo '        <url>https://ivu.ru/tovar/' . $id . '</url>' . "\n";
    foreach (array_slice($photoList, 0, 1) as $file) {
        echo '        <picture>https://ivu.ru/uploads/products/' . vkX($file) . '</picture>' . "\n";
    }
    if ($description !== '') {
        echo '        <description><![CDATA[' . str_replace(']]>', ']]&gt;', $description) . ']]></description>' . "\n";
    }
    echo '        <vendor>Интер-техника-Плюс</vendor>' . "\n";
    echo '        <vendorCode>IVU-' . $id . '</vendorCode>' . "\n";
    echo "      </offer>\n";
}

echo "    </offers>\n";
echo "  </shop>\n";
echo "</yml_catalog>\n";
