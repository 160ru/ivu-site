<?php
/** Общие для карточки и YML свойства. Используем только сведения из самого товара. */
declare(strict_types=1);

/** В заголовке сохраняем модель целиком. Уточнения отбираем по смыслу, не по длине строки. */
function ivuProductPageName(string $title): string
{
    $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    // Делим только по запятым вне скобок, не затрагивая десятичные дроби.
    $parts = preg_split('/\([^()]*\)(*SKIP)(*F)|,\s+/u', $title);
    $name = array_shift($parts);
    $name = preg_replace('/^Автомобильное магнитное зарядное устройство (?=UGREEN )/u', '', $name);
    $name = preg_replace('/^Караоке-система (?=EVOBOX )/u', '', $name);
    $name = preg_replace('/^(?:Компьютер|Ноутбук) Apple (?=Mac)/u', '', $name);
    foreach ($parts as $part) {
        if (preg_match('/^(?:\d+ (?:ГБ|ТБ|Вт)|SSD \d+ (?:ГБ|ТБ)|YNDX-[\w-]+|\d{4}–\d{4})$/u', $part)) {
            $name .= ', ' . $part;
        }
    }
    return $name;
}

function ivuValidGtin(string $code): bool
{
    $n = strlen($code);
    if (!in_array($n, [8, 12, 13, 14], true) || !ctype_digit($code) || trim($code, '0') === '') {
        return false;
    }
    $sum = 0;
    for ($i = $n - 1; $i >= 0; --$i) {
        $sum += (int) $code[$i] * (($n - $i) % 2 ? 1 : 3);
    }
    return $sum % 10 === 0;
}

function ivuProductDetails(array $item): array
{
    $title = trim((string) $item['title']);
    $description = (string) $item['description'];
    $details = [];
    $properties = [];
    $head = preg_split('/,\s+/u', $title, 2)[0];
    // Марка совместимого устройства не является маркой аксессуара.
    if (preg_match('/^Шлейф\s+(iMac[^,]+,\s*\d{4}–\d{4})$/u', $title, $m)) {
        $properties['Совместимость'] = $m[1];
    } elseif (preg_match('/^iPad Pro\b/u', $title) && str_contains($description, 'Apple M1')) {
        $details['brand'] = 'Apple';
        $details['model'] = explode(' + ', $title, 2)[0];
    } elseif (preg_match('/^Караоке-система (EVOBOX Classic)\b/u', $title, $m)
        && str_contains($description, 'Studio Evolution')) {
        $details['brand'] = 'Studio Evolution';
        $details['model'] = $m[1];
    } elseif (preg_match('/^(?:(Телевизор|Компьютер|Ноутбук|Моноблок|Монитор|Клавиатура|Мышь|Роутер|Коммутатор|'
        . 'Смарт-часы|Робот-пылесос|Беспроводной пылесос|Автомобильное магнитное зарядное устройство|'
        . 'Игровая консоль|МФУ лазерное|Умная колонка|Наушники)\s+)?'
        . '(Netcraze|Tion|Hisense|CUKTECH|Huawei|IRBIS|Acer|MSI|A4Tech|Яндекс|UGREEN|Dreame|TCL|LG|TP-Link|Apple|Sony|HP)'
        . '\s+(.+)$/iu', $head, $m)) {
        if ($m[1] !== '') $properties['Тип товара'] = $m[1];
        $details['brand'] = $m[2];
        $details['model'] = preg_replace('/\s+\(\d+ Вт\)$/u', '', $m[3]);
    }
    if (preg_match('/\b(?:артикул производителя|MPN)[:\s]+([A-Z0-9][A-Z0-9.\/-]*[A-Z0-9])/iu', $description, $m)) {
        $details['mpn'] = $m[1];
    } elseif (str_contains($head, 'MSI Modern AM273QP AI 1UM')
        && str_contains($description, '1UM-094XRU (артикул 9S6-AF0112-293)')) {
        $details['mpn'] = '9S6-AF0112-293';
        $details['model'] = 'Modern AM273QP AI 1UM-094XRU';
    } elseif (str_contains($head, 'HP Color Laser MFP 179fnw (4ZB97A)')) {
        $details['mpn'] = '4ZB97A';
    }
    if (preg_match('/\b(?:GTIN(?:-?(?:8|12|13|14))?|EAN(?:-?(?:8|13))?|штрих-?код)[:\s]+([0-9]+)\b/iu', $description, $m)
        && ivuValidGtin($m[1])) {
        $details['gtin'] = $m[1];
    }
    // Характеристики берём из заголовка, чтобы не спутать параметры разных моделей в описании.
    foreach ([
        'Диагональ' => '/(?<![\d,])\d+(?:,\d+)?″/u',
        'Частота обновления' => '/\d+ Гц/u',
        'Процессор' => '/\b(?:Core )?(?:i[3579]-\d+\w*|Ultra \d \d+\w*)\b/u',
        'Видеокарта' => '/RTX \d{4}/u',
        'SSD' => '/SSD (\d+ [ГТ]Б)/u',
        'Стандарт Wi-Fi' => '/Wi-Fi [567](?: [A-Z]{2}\d+)?/u',
        'Класс защиты' => '/\bIP\d\d\b/u',
        'Код модели' => '/\b(?:NC-\d{4}|NAP-\d{3}|YNDX-\d{5}|VZV77B|VRV63F)\b/u',
        'Цвет' => '/,\s*(белый|белая|белые|чёрный|чёрная|чёрные)$/iu',
        'Разрешение' => '/\b(4K|Full HD|WQHD|QHD)\b/u',
    ] as $label => $pattern) {
        if (preg_match($pattern, $title, $m)) {
            $properties[$label] = $m[1] ?? $m[0];
        }
    }
    if (($details['brand'] ?? '') === 'Apple' && preg_match('/\bM[1-9](?: Pro)?\b/u', $title, $m)) {
        $properties['Процессор'] = $m[0];
    }
    if (preg_match('/\b\d+ Вт\b/u', $title, $m)) {
        $properties[str_contains($title, 'PoE+') ? 'Бюджет PoE' : 'Мощность'] = $m[0];
    }
    if (preg_match('/^(?:Компьютер|Ноутбук|Моноблок) .*?, (\d+ ГБ), SSD /u', $title, $m)) {
        $properties['Оперативная память'] = $m[1];
    }
    $details['properties'] = $properties;
    return $details;
}

function ivuProductMarkup(array $item, array $photos, string $url, ?string $availability): array
{
    $d = ivuProductDetails($item);
    $product = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        '@id' => $url . '#product',
        'url' => $url,
        'sku' => (string) $item['id'],
        'name' => $item['title'],
        'description' => trim((string) $item['description']) ?: $item['title'],
    ];
    if ($photos) {
        $product['image'] = array_map(static fn(string $photo) =>
            'https://ivu.ru/uploads/products/' . rawurlencode($photo), $photos);
    }
    if (isset($d['brand'])) {
        $product['brand'] = ['@type' => 'Brand', 'name' => $d['brand']];
        $product['model'] = $d['model'];
    }
    if (isset($d['mpn'])) $product['mpn'] = $d['mpn'];
    if (isset($d['gtin'])) $product['gtin' . strlen($d['gtin'])] = $d['gtin'];
    foreach ($d['properties'] as $label => $value) {
        $product['additionalProperty'][] = ['@type' => 'PropertyValue', 'name' => $label, 'value' => $value];
    }
    $condition = match (mb_strtolower(trim((string) $item['condition']))) {
        'новое', 'новый', 'новая' => 'NewCondition',
        'б/у', 'б.у.', 'бывшее в употреблении' => 'UsedCondition',
        'восстановленное' => 'RefurbishedCondition',
        default => null,
    };
    if ($condition) $product['itemCondition'] = 'https://schema.org/' . $condition;
    if ((int) $item['price'] <= 0) return $product;

    $store = [
        '@type' => 'ComputerStore', '@id' => 'https://ivu.ru/#store',
        'name' => 'ООО «Интер-техника-Плюс»', 'url' => 'https://ivu.ru/',
        'telephone' => '+7 4932 353070',
        'address' => [
            '@type' => 'PostalAddress', 'addressCountry' => 'RU', 'addressLocality' => 'Иваново',
            'postalCode' => '153000', 'streetAddress' => 'ул. Степанова, 24',
        ],
    ];
    $offer = [
        '@type' => 'Offer', 'url' => $url, 'seller' => $store,
        'price' => (int) $item['price'], 'priceCurrency' => 'RUB',
    ];
    if ($condition) $offer['itemCondition'] = $product['itemCondition'];
    if ($availability !== null) $offer['availability'] = 'https://schema.org/' . $availability;
    if (!(int) $item['sold']) {
        $offer['availableAtOrFrom'] = ['@id' => $store['@id']];
        $offer['availableDeliveryMethod'] = ['https://schema.org/OnSitePickup', 'http://purl.org/goodrelations/v1#DeliveryModeOwnFleet'];
        $offer['areaServed'] = ['@type' => 'AdministrativeArea', 'name' => 'Ивановская область'];
    }
    $product['offers'] = $offer;
    return $product;
}
