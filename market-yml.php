<?php
/**
 * YML-фид для Яндекс.Бизнеса и Яндекс.Маркета.
 *
 * Адрес: /market-yml.php
 * Данные берутся из того же каталога, что и сайт: товары, фото, цены.
 * Непроданные позиции попадают в фид, проданные — нет.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/product-markup.php';

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=900');

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';

function x(string $value): string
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

$items = $pdo->query('SELECT id, category, title, price, condition, shown_date, description, sold
                      FROM items ORDER BY id')->fetchAll();

$photos = [];
foreach ($pdo->query('SELECT item_id, file FROM photos ORDER BY item_id, ord, id') as $row) {
    $photos[$row['item_id']][] = (string) $row['file'];
}

$now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('c');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<!DOCTYPE yml_catalog SYSTEM "shops.dtd">' . "\n";
echo '<yml_catalog date="' . x($now) . '">' . "\n";
echo "  <shop>\n";
echo "    <name>Интер-техника-Плюс</name>\n";
echo "    <company>ООО «Интер-техника-Плюс»</company>\n";
echo "    <url>https://ivu.ru</url>\n";
echo "    <platform>ivu.ru</platform>\n";
echo "    <currencies>\n      <currency id=\"RUR\" rate=\"1\"/>\n    </currencies>\n";
echo "    <categories>\n";
echo "      <category id=\"1\">Новая интересная техника</category>\n";
echo "      <category id=\"2\">Барахолка</category>\n";
echo "    </categories>\n";
echo "    <offers>\n";

foreach ($items as $item) {
    if ((int) $item['sold'] === 1) {
        continue;
    }
    $price = (int) $item['price'];
    if ($price <= 0) {
        continue;
    }

    $id = (int) $item['id'];
    $catId = $item['category'] === 'used' ? '2' : '1';
    $photosList = $photos[$id] ?? [];
    $availabilityNote = trim((string) $item['shown_date']);
    $available = mb_strtolower($availabilityNote, 'UTF-8') === 'в наличии' ? 'true' : 'false';

    echo '      <offer id="' . $id . '" available="' . $available . '">' . "\n";
    echo '        <url>https://ivu.ru/tovar/' . $id . '</url>' . "\n";
    echo '        <price>' . $price . '</price>' . "\n";
    echo "        <currencyId>RUR</currencyId>\n";
    echo '        <categoryId>' . $catId . '</categoryId>' . "\n";
    foreach (array_slice($photosList, 0, 10) as $file) {
        echo '        <picture>https://ivu.ru/uploads/products/' . x($file) . '</picture>' . "\n";
    }
    echo '        <name>' . x((string) $item['title']) . '</name>' . "\n";
    $details = ivuProductDetails($item);
    if (isset($details['brand'])) {
        echo '        <vendor>' . x($details['brand']) . '</vendor>' . "\n";
    }
    if (isset($details['mpn'])) {
        echo '        <vendorCode>' . x($details['mpn']) . '</vendorCode>' . "\n";
    }
    if (trim((string) $item['description']) !== '') {
        echo '        <description><![CDATA[' . str_replace(']]>', ']]&gt;', (string) $item['description']) . ']]></description>' . "\n";
    }
    if (isset($details['gtin'])) {
        echo '        <barcode>' . x($details['gtin']) . '</barcode>' . "\n";
    }
    if (isset($details['model'])) {
        echo '        <param name="Модель">' . x($details['model']) . '</param>' . "\n";
    }
    foreach ($details['properties'] as $label => $value) {
        echo '        <param name="' . x($label) . '">' . x($value) . '</param>' . "\n";
    }
    $state = trim((string) $item['condition']);
    if ($state !== '') {
        echo '        <param name="Состояние">' . x($state) . '</param>' . "\n";
    }
    if ($availabilityNote !== '') {
        echo '        <sales_notes>' . x($availabilityNote) . '</sales_notes>' . "\n";
    }
    echo "      </offer>\n";
}

echo "    </offers>\n";
echo "  </shop>\n";
echo "</yml_catalog>\n";
