<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/product-markup.php';

function check(bool $valid, string $reason): void
{
    if (!$valid) throw new RuntimeException($reason);
}

foreach ([
    'Автомобильное магнитное зарядное устройство UGREEN W758 MagFlow, 25 Вт, Qi2.2' => 'UGREEN W758 MagFlow, 25 Вт',
    'Караоке-система EVOBOX Classic с двумя микрофонами, 20 000 песен, 4K' => 'EVOBOX Classic с двумя микрофонами',
    'Компьютер Apple Mac mini M5 Pro, 64 ГБ, SSD 512 ГБ' => 'Mac mini M5 Pro, 64 ГБ, SSD 512 ГБ',
    'iPad Pro 11″ (2021, M1) 256 ГБ Wi-Fi + Magic Keyboard' => 'iPad Pro 11″ (2021, M1) 256 ГБ Wi-Fi + Magic Keyboard',
    'Беспроводной пылесос Dreame Z40 AquaCycle Pro VRV63F' => 'Беспроводной пылесос Dreame Z40 AquaCycle Pro VRV63F',
] as $source => $expected) {
    check(ivuProductPageName($source) === $expected, $source);
}

$url = 'https://ivu.ru/tovar/1';
$item = [
    'id' => 1, 'title' => 'Шлейф iMac 21, 2012–2015', 'category' => 'used',
    'description' => '', 'condition' => 'Новое', 'price' => 500, 'sold' => 0,
];
$cable = ivuProductMarkup($item, ['a.jpg', 'b.jpg'], $url, 'InStock');
check(!isset($cable['brand']) && count($cable['image']) === 2, 'Совместимость и фотографии');
check($cable['offers']['itemCondition'] === 'https://schema.org/NewCondition', 'Состояние важнее раздела');
check($cable['offers']['seller']['@id'] === $cable['offers']['availableAtOrFrom']['@id'], 'Место выдачи');

$item['title'] = 'Коммутатор TP-Link TL-SG3210XHP-M2, 8×2,5G PoE+, 240 Вт';
$item['description'] = 'EAN-13: 4006381333931';
$switch = ivuProductDetails($item);
check($switch['gtin'] === '4006381333931' && !isset($switch['properties']['Процессор']), 'EAN и M2');
check(!ivuValidGtin('4006381333932') && !ivuValidGtin('00000000'), 'Ошибочные коды');
$item['description'] = 'Телефон 4006381333931';
check(!isset(ivuProductDetails($item)['gtin']), 'Номер без метки не является штрихкодом');

$item['condition'] = 'Б/у';
$item['sold'] = 1;
$sold = ivuProductMarkup($item, [], $url, 'SoldOut')['offers'];
check($sold['itemCondition'] === 'https://schema.org/UsedCondition', 'Б/у');
check($sold['availability'] === 'https://schema.org/SoldOut' && !isset($sold['availableDeliveryMethod']), 'Продано');
$item['price'] = 0;
check(!isset(ivuProductMarkup($item, [], $url, null)['offers']), 'Цена не указана');
echo "OK\n";
