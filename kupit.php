<?php
/**
 * Каталог новой техники /kupit/ и разделы /kupit/tv/ и т. д.
 *
 * Данные — та же база, что у каталога (таблица items).
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/votes-lib.php';
require_once __DIR__ . '/product-articles.php';

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';
$uploadUrl = '/uploads/products/';

function e($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function kupitMoney(int $value): string
{
    return $value > 0 ? number_format($value, 0, '', ' ') . ' ₽' : 'цена по запросу';
}

function kupitGroupOf(string $title): string
{
    static $rules = [
        'tv' => ['телевизор'],
        'nb' => ['ноутбук'],
        'vac' => ['пылесос'],
        'watch' => ['часы', 'браслет', 'band'],
        'net' => ['роутер', 'коммутатор', 'wi-fi', 'wifi', 'tp-link', 'netcraze', 'mesh'],
        'pc' => ['компьютер', 'mac mini', 'системный блок', 'моноблок', 'aio', 'монитор'],
    ];
    $hay = mb_strtolower($title, 'UTF-8');
    foreach ($rules as $key => $words) {
        foreach ($words as $word) {
            if (mb_strpos($hay, $word) !== false) {
                return $key;
            }
        }
    }
    return 'acc';
}

/** Название раздела в винительном падеже: «купить телевизоры». */
$groupTitles = [
    'tv' => ['label' => 'Телевизоры', 'accusative' => 'телевизоры', 'one' => 'телевизор'],
    'nb' => ['label' => 'Ноутбуки', 'accusative' => 'ноутбуки', 'one' => 'ноутбук'],
    'vac' => ['label' => 'Пылесосы', 'accusative' => 'пылесосы', 'one' => 'пылесос'],
    'watch' => ['label' => 'Часы', 'accusative' => 'часы и браслеты', 'one' => 'часы'],
    'net' => ['label' => 'Сеть', 'accusative' => 'сетевое оборудование', 'one' => 'роутер'],
    'pc' => ['label' => 'Компьютеры', 'accusative' => 'компьютеры', 'one' => 'компьютер'],
    'acc' => ['label' => 'Аксессуары', 'accusative' => 'аксессуары', 'one' => 'аксессуар'],
];

function kupitParam(string $key): string
{
    return is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
}

function kupitUrl(string $group, array $params = []): string
{
    $path = '/kupit/' . ($group === '' ? '' : $group . '/');
    return $path . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}

$path = explode('?', $_SERVER['REQUEST_URI'] ?? '/kupit/', 2)[0];
$group = preg_match('~^/kupit/([a-z]+)/?$~D', $path, $match)
    ? $match[1] : strtolower(kupitParam('group'));
$group = ['display' => 'pc', 'climate' => 'acc'][$group] ?? $group;
if (!isset($groupTitles[$group])) {
    $group = '';
}
if ($path !== kupitUrl($group) || isset($_GET['group'])) {
    // Сохраняем фильтры, поисковую фразу и метки из старых ссылок.
    $params = $_GET;
    unset($params['group']);
    header('Location: https://ivu.ru' . kupitUrl($group, $params), true, 301);
    exit;
}

$searchQuery = mb_substr(preg_replace('/\s+/u', ' ', kupitParam('q')) ?? '', 0, 80);
$needle = mb_strtolower($searchQuery, 'UTF-8');
$minPrice = max(0, (int) kupitParam('price_min'));
$maxPrice = max(0, (int) kupitParam('price_max'));
$stock = kupitParam('stock') === '1';
$sort = kupitParam('sort');
$sorts = ['new' => 'сначала новые', 'price_asc' => 'сначала дешевле', 'price_desc' => 'сначала дороже'];
if (!isset($sorts[$sort])) {
    $sort = 'new';
}
$filters = array_filter([
    'q' => $searchQuery, 'price_min' => $minPrice, 'price_max' => $maxPrice,
    'stock' => (int) $stock, 'sort' => $sort === 'new' ? '' : $sort,
], static fn($value): bool => $value !== '' && $value !== 0);

$items = [];
$byGroup = [];
$availableGroups = [];
$articles = [];
$comments = [];

if (is_file($dbFile)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $order = match ($sort) {
            'price_asc' => 'price <= 0, price ASC, ',
            'price_desc' => 'price DESC, ',
            default => '',
        };
        $rows = $pdo->query("SELECT id, title, price, condition, shown_date, teaser, sold, search_text, avito
            FROM items WHERE category = 'new' ORDER BY sold ASC, {$order}created DESC, id DESC")->fetchAll();

        $photos = [];
        $ids = array_map('intval', array_column($rows, 'id'));
        if ($ids !== []) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $ps = $pdo->prepare("SELECT item_id, file FROM photos WHERE item_id IN ($placeholders) ORDER BY item_id, ord, id");
            $ps->execute($ids);
            foreach ($ps as $photo) {
                $photos[(int) $photo['item_id']][0] ??= $photo['file'];
            }
        }

        foreach ($rows as $row) {
            $key = kupitGroupOf((string) $row['title']);
            $availableGroups[$key] = true;
            $price = (int) $row['price'];
            if (($stock && ($row['sold'] || mb_strtolower(trim((string) $row['shown_date'])) !== 'в наличии'))
                || ($minPrice && $price < $minPrice) || ($maxPrice && ($price <= 0 || $price > $maxPrice))
                || ($needle !== '' && !str_contains(mb_strtolower($row['title'] . ' ' . $row['teaser'] . ' ' . $row['search_text']), $needle))) {
                continue;
            }
            $byGroup[$key] = ($byGroup[$key] ?? 0) + 1;
            $row['group'] = $key;
            $row['photo'] = $photos[(int) $row['id']][0] ?? '';
            $items[] = $row;
        }
        if ($ids) {
            $articles = productArticles($pdo, $ids);
            $counts = $pdo->prepare("SELECT item_id, SUM(approved = 1) AS published, SUM(approved = 0) AS pending
                FROM comments WHERE item_id IN ($placeholders) GROUP BY item_id");
            $counts->execute($ids);
            foreach ($counts as $row) {
                $comments[$row['item_id']] = $row;
            }
        }
    } catch (Throwable $error) {
        error_log('Каталог: ' . $error->getMessage());
        http_response_code(503);
        $items = [];
    }
}

$totalAll = count($items);
$shown = $group === '' ? $items : array_values(array_filter($items, static fn(array $row): bool => $row['group'] === $group));
$count = count($shown);

$cardVotes = ivuVotesFor('item', array_map('intval', array_column($shown, 'id')));

$plural = static function (int $n, string $one, string $few, string $many): string {
    $n10 = $n % 10;
    $n100 = $n % 100;
    if ($n10 === 1 && $n100 !== 11) {
        return $one;
    }
    if ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) {
        return $few;
    }
    return $many;
};

$modelsWord = $plural($count, 'модель', 'модели', 'моделей');

if ($group === '') {
    $pageTitle = 'Купить технику в Иваново — ' . $count . ' ' . $modelsWord . ($stock ? ' в наличии' : ' в наличии и под заказ');
    $h1 = 'Купить технику в Иваново';
    $pageDescription = 'Каталог техники в Иваново: ' . $count . ' ' . $modelsWord
        . '. Цена в Иваново, доставка по Ивановской области, самовывоз на ул. Степанова, 24. Тел. +7 4932 353070.';
} else {
    $info = $groupTitles[$group];
    $pageTitle = 'Купить ' . $info['accusative'] . ' в Иваново — ' . $count . ' ' . $modelsWord;
    $h1 = 'Купить ' . $info['accusative'] . ' в Иваново';
    $pageDescription = $info['label'] . ' в Иваново: ' . $count . ' ' . $modelsWord
        . ', цена и наличие. Доставка по Ивановской области, самовывоз на ул. Степанова, 24. Тел. +7 4932 353070.';
}

$canonical = 'https://ivu.ru' . kupitUrl($group);

$ogImage = 'https://ivu.ru/assets/og.png';
foreach ($shown as $firstRow) {
    if (!empty($firstRow['photo'])) {
        $ogImage = 'https://ivu.ru' . $uploadUrl . $firstRow['photo'];
        break;
    }
}

$listItems = [];
$position = 0;
foreach ($shown as $listRow) {
    $position++;
    $listItems[] = [
        '@type' => 'ListItem',
        'position' => $position,
        'url' => 'https://ivu.ru/tovar/' . (int) $listRow['id'],
        'name' => (string) $listRow['title'],
    ];
}

$schema = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'CollectionPage',
            'name' => $pageTitle,
            'description' => $pageDescription,
            'url' => $canonical,
            'inLanguage' => 'ru-RU',
            'isPartOf' => ['@type' => 'WebSite', 'name' => 'Интер-техника-Плюс', 'url' => 'https://ivu.ru/'],
        ],
        [
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => 'https://ivu.ru/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Купить технику в Иваново', 'item' => 'https://ivu.ru/kupit/'],
                ...($group === '' ? [] : [
                    ['@type' => 'ListItem', 'position' => 3, 'name' => $groupTitles[$group]['label'], 'item' => $canonical],
                ]),
            ],
        ],
        [
            '@type' => 'ItemList',
            'numberOfItems' => count($listItems),
            'itemListElement' => $listItems,
        ],
    ],
];
$faqItems = [
    [
        'q' => 'Доставляете ли в другие города Ивановской области?',
        'a' => 'Да. По Иванову товары в наличии обычно привозим в день заказа или на следующий рабочий день. '
            . 'Доставка товаров под заказ занимает 3–5 дней. В Шую, Кинешму, Тейково, Фурманов '
            . 'и другие города области привозим сами, срок и стоимость уточняем по телефону.',
    ],
    [
        'q' => 'Можно ли купить по безналу с НДС?',
        'a' => 'Да, для юридических лиц оформляем счёт и договор, прилагаем закрывающие документы, НДС 22 %. '
            . 'Отдельные позиции продаются без НДС — уточните у менеджера по телефону +7 4932 353070.',
    ],
    [
        'q' => 'Есть ли гарантия на технику?',
        'a' => 'На новую технику действует гарантия производителя, документы прилагаем. '
            . 'Б/у товар проверяем при получении и даём гарантию магазина 14 дней.',
    ],
    [
        'q' => 'Что значит «под заказ»?',
        'a' => 'Это позиции со склада партнёра: привозим за 3–5 дней, предоплата не нужна — '
            . 'оплата при получении. Наличие подтверждаем по телефону перед заказом.',
    ],
];

$schema['@graph'][] = [
    '@type' => 'FAQPage',
    'mainEntity' => array_map(static fn(array $item): array => [
        '@type' => 'Question',
        'name' => $item['q'],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
    ], $faqItems),
];

?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<meta name="description" content="<?= e($pageDescription) ?>">
<link rel="canonical" href="<?= e($canonical) ?>">
<?php if ($filters): ?><meta name="robots" content="noindex,follow"><?php endif; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="Интер-техника-Плюс">
<meta property="og:title" content="<?= e($pageTitle) ?>">
<meta property="og:description" content="<?= e($pageDescription) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:locale" content="ru_RU">
<meta name="twitter:card" content="summary_large_image">
<script type="application/ld+json"><?= json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<meta name="theme-color" content="#3060a0">
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png" sizes="180x180">
<link rel="stylesheet" href="/assets/style.css?v=2026121504">
<link rel="stylesheet" href="/assets/kupit.css?v=2027010101">
<script src="/metrika.php" defer></script>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="/" aria-label="Интер-техника-Плюс — на главную">
      <picture><source srcset="/assets/logo.webp?v=20261309" type="image/webp"><img class="brand-logo" src="/assets/logo.png?v=20261309" alt="Интер-техника-Плюс" width="112" height="44"></picture>
      <span class="brand-name">Интер-Техника<span class="brand-plus">+</span></span>
    </a>
    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="nav">
      <span class="nav-toggle-bars" aria-hidden="true"></span>
      <span class="visually-hidden">Меню</span>
    </button>
    <nav class="nav" id="nav" aria-label="Основная навигация">
      <a href="/#services">Услуги</a>
      <a href="/kupit/" aria-current="page">Техника</a>
      <a href="/used.html">Барахолка</a>
      <a href="/blog/">Блог</a>
      <a href="/#contacts">Контакты</a>
      <a class="btn btn--sm" href="tel:+74932353070">+7 4932 353070</a>
    </nav>
  </div>
</header>

<main class="container catalog-page">
  <header class="page-head">
    <p class="eyebrow">Каталог</p>
    <h1 class="section-title"><?= e($h1) ?></h1>
    <p class="section-lead">
      Самовывоз на <a href="#kupit">ул. Степанова, 24</a> или доставка по Иванову и области. Дату согласуем по телефону.
      Под заказ — привезём за 3–5 дней без предоплаты. Для организаций подготовим счёт, договор и закрывающие документы.
    </p>
  </header>

  <form class="catalog-filters" action="<?= e(kupitUrl($group)) ?>" method="get" role="search">
    <div class="catalog-filters__row">
      <label class="catalog-filters__search">
        <span>Поиск</span>
        <input type="search" id="catalog-search" name="q" value="<?= e($searchQuery) ?>" maxlength="80" placeholder="Название или описание">
      </label>
      <button type="button" class="catalog-filters__toggle btn btn--ghost" id="catalog-filters-toggle"
        aria-controls="catalog-filter-options" aria-expanded="<?= $minPrice || $maxPrice || $stock || $sort !== 'new' ? 'true' : 'false' ?>" hidden>Фильтры</button>
      <div class="catalog-filters__options" id="catalog-filter-options">
        <div class="catalog-filters__field">
          <span>Цена, ₽</span>
          <span class="catalog-filters__price">
            <input type="number" name="price_min" min="0" placeholder="от" value="<?= $minPrice ?: '' ?>" aria-label="Цена от">
            <span class="catalog-filters__dash" aria-hidden="true">—</span>
            <input type="number" name="price_max" min="0" placeholder="до" value="<?= $maxPrice ?: '' ?>" aria-label="Цена до">
          </span>
        </div>
        <label class="catalog-filters__field">
          <span>Сортировка</span>
          <select name="sort">
            <?php foreach ($sorts as $key => $label): ?>
              <option value="<?= e($key) ?>"<?= $key === $sort ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="stock-filter"><input type="checkbox" name="stock" value="1"<?= $stock ? ' checked' : '' ?>> В наличии</label>
        <button type="submit" class="btn btn--sm">Найти</button>
        <a href="/kupit/" class="catalog-filters__reset">Сбросить</a>
      </div>
    </div>
  </form>

  <div id="catalog" data-category="new" data-server-catalog>
  <nav class="catalog-topics" aria-label="Разделы каталога">
    <a class="catalog-topic<?= $group === '' ? ' catalog-topic--active' : '' ?>" href="<?= e(kupitUrl('', $filters)) ?>">Все<span class="catalog-topic__count"><?= $totalAll ?></span></a>
    <?php foreach ($groupTitles as $key => $info): ?>
      <?php if (isset($availableGroups[$key])): ?>
        <a class="catalog-topic<?= $group === $key ? ' catalog-topic--active' : '' ?>" href="<?= e(kupitUrl($key, $filters)) ?>"><?= e($info['label']) ?><span class="catalog-topic__count"><?= $byGroup[$key] ?? 0 ?></span></a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <h2 class="section-title" aria-live="polite">Ассортимент — <?= $count ?> <?= $modelsWord ?></h2>

  <?php if (!$shown): ?>
    <p class="catalog-empty"><?= $filters ? 'По заданным условиям ничего не нашлось.' : 'В этом разделе пока пусто.' ?> <a href="/kupit/">Все товары</a>.</p>
  <?php else: ?>
    <div class="catalog-grid">
      <?php foreach ($shown as $row): ?>
        <?php
          $id = (int) $row['id'];
          $published = (int) ($comments[$id]['published'] ?? 0);
          $pending = (int) ($comments[$id]['pending'] ?? 0);
          $sold = (int) $row['sold'] === 1;
          $shownDate = mb_strtolower(trim((string) $row['shown_date']), 'UTF-8');
          $onOrder = mb_strpos($shownDate, 'заказ') !== false;
          $inStock = $shownDate === 'в наличии';
          $availability = $sold ? 'Продано' : ($onOrder ? 'Под заказ' : ($inStock ? 'В наличии' : 'Наличие уточняйте'));
          $photo = (string) $row['photo'];
          $cardPhoto = $photo !== '' ? 'card/' . preg_replace('/\.jpg$/i', '.webp', $photo) : '';
        ?>
        <article class="product">
          <a class="product__media<?= $photo === '' ? ' product__media--empty' : '' ?>" href="/tovar/<?= (int) $row['id'] ?>" aria-label="<?= e($row['title']) ?>">
            <?php if ($photo !== ''): ?>
              <picture>
                <?php if ($cardPhoto !== '' && is_file(__DIR__ . $uploadUrl . $cardPhoto)): ?>
                  <source srcset="<?= e($uploadUrl . $cardPhoto) ?>" type="image/webp">
                <?php endif; ?>
                <img src="<?= e($uploadUrl . $photo) ?>" alt="<?= e($row['title']) ?>" loading="lazy" width="640" height="480">
              </picture>
            <?php else: ?>
              <span class="product__nophoto">без фото</span>
            <?php endif; ?>
          </a>
          <div class="product__body">
            <p class="product__meta">
              <span class="product__badge<?= $sold ? ' product__badge--sold' : ($onOrder ? ' product__badge--order' : '') ?>"><?= e($availability) ?></span>
              <?php if (!$sold && $onOrder): ?>
                <span class="product__badge">Доставка 3–5 дней</span>
              <?php endif; ?>
              <?php if ($row['condition'] && !preg_match('/^нов/iu', $row['condition'])): ?>
                <span class="product__badge"><?= e($row['condition']) ?></span>
              <?php endif; ?>
            </p>
            <h3 class="product__title"><a href="/tovar/<?= (int) $row['id'] ?>"><?= e($row['title']) ?></a></h3>
            <p class="product__price"><?= e(kupitMoney((int) $row['price'])) ?></p>
            <?php $rowVotes = $cardVotes[(int) $row['id']] ?? ['likes' => 0, 'dislikes' => 0]; ?>
            <?php if ((int) $rowVotes['likes'] + (int) $rowVotes['dislikes'] > 0): ?>
              <p class="product__votes"><?= ivuVoteChip($rowVotes, '/tovar/' . (int) $row['id'] . '#vote') ?></p>
            <?php endif; ?>
            <?php if (trim((string) $row['teaser']) !== ''): ?>
              <p class="product__desc"><?= e($row['teaser']) ?></p>
            <?php endif; ?>
            <?php if (!empty($articles[$id])): ?>
              <div class="product__article">
                <?php foreach ($articles[$id] as $article): ?>
                  <a class="link-arrow product__article-extra" href="<?= e($article['url']) ?>"><?= e($article['title']) ?> →</a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <div class="product__footer">
              <?php if (!$sold): ?>
                <a class="btn btn--sm product__order" href="/tovar/<?= $id ?>" data-order="<?= e($row['title']) ?>"
                  data-order-price="<?= (int) $row['price'] ?>" data-order-kind="availability">Уточнить наличие</a>
              <?php endif; ?>
              <a class="link-question" href="/tovar/<?= $id ?>#comment-form" data-questions="<?= $id ?>">Вопросы<?= $published ? ' (' . $published . ')' : '' ?><?php if ($pending): ?><span class="link-question__badge" title="На модерации — <?= $pending ?>"><?= $pending ?></span><?php endif; ?></a>
            </div>
            <?php if (preg_match('~^https?://~i', (string) $row['avito'])): ?>
              <a class="link-arrow product__avito" href="<?= e($row['avito']) ?>" target="_blank" rel="noopener">Смотреть на Авито →</a>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  </div>

  <p class="catalog-note">
    Нужна помощь с выбором? Позвоните <a href="tel:+74932353070">+7 4932 353070</a> (Пн–Пт 11:00–18:00) <span data-hours-exception hidden></span>
    или напишите в <a href="https://vk.me/ivu37" target="_blank" rel="noopener nofollow">ВКонтакте</a>.
    <a href="#kupit">Самовывоз и доставка по Ивановской области</a>.
  </p>
  <section class="faq" aria-labelledby="faq-title">
    <h2 class="section-title" id="faq-title">Частые вопросы</h2>
    <dl class="faq-list">
      <?php foreach ($faqItems as $faq): ?>
        <div class="faq-item">
          <dt><?= e($faq['q']) ?></dt>
          <dd><?= e($faq['a']) ?></dd>
        </div>
      <?php endforeach; ?>
    </dl>
  </section>
  <section class="section" id="kupit" aria-labelledby="kupit-title">
    <div class="contacts">
      <div class="contacts-info">
        <h2 class="section-title" id="kupit-title">Как нас найти</h2>
        <p class="section-lead">
          Работаем оптом и в розницу. Перед поездкой позвоните, чтобы мы подтвердили наличие нужной модели.
        </p>

        <dl class="contact-list">
          <div>
            <dt>Адрес</dt>
            <dd>153000, г. Иваново, ул. Степанова, 24, литер А, пом. 1002<br>
              <span class="muted">вход с левой стороны здания, 1 этаж</span>
            </dd>
          </div>
          <div>
            <dt>Телефон</dt>
            <dd><span class="phone-group"><a href="tel:+74932353070">+7 4932 353070</a></span></dd>
          </div>
          <div>
            <dt>Режим работы</dt>
            <dd class="sch">
              <span class="sch__days">Пн–Пт</span>
              <span class="sch__time">11:00–18:00</span>
              <span class="sch__off">Сб, Вс — выходные</span>
              <span class="sch__off" data-hours-exception hidden></span>
            </dd>
          </div>
          <div>
            <dt>Доставка</dt>
            <dd>Товары в наличии обычно доставляем по Иванову в день заказа или на следующий рабочий день.<br>
              Товары под заказ привозим за 3–5 дней.<br>
              <span class="muted">по Ивановской области — привозим сами, срок и стоимость уточним</span>
            </dd>
          </div>
          <div>
            <dt>Оплата</dt>
            <dd>Наличные, карта<br>
              <span class="muted">для юрлиц — счёт, договор и закрывающие документы, НДС 22 %</span>
            </dd>
          </div>
        </dl>

        <p class="assortment">
          <strong>Что есть в наличии и под заказ:</strong>
          <a href="/kupit/tv/">телевизоры</a>,
          <a href="/kupit/nb/">ноутбуки</a>,
          <a href="/kupit/vac/">пылесосы</a>,
          <a href="/kupit/watch/">часы и браслеты</a>,
          <a href="/kupit/net/">сетевое оборудование</a>,
          <a href="/kupit/pc/">компьютеры и мониторы</a>,
          <a href="/kupit/acc/">аксессуары</a>.
        </p>
      </div>

      <div class="contacts-map">
        <!-- Карта Яндекса (JS API). Координаты дома: 56.99736, 40.97433 -->
        <div class="map-embed" id="map" role="application" aria-label="Карта: Иваново, улица Степанова, 24">
          <noscript>
            <a class="map-link" href="https://yandex.ru/maps/?text=Иваново%2C%20улица%20Степанова%2C%2024">Открыть карту</a>
          </noscript>
        </div>
        <div class="map-actions">
          <a class="btn btn--sm" href="https://yandex.ru/maps/?rtext=~56.99736%2C40.97433&amp;rtt=auto" target="_blank" rel="noopener">Построить маршрут</a>
          <a class="btn btn--sm btn--ghost" href="https://yandex.ru/maps/org/1043257440/" target="_blank" rel="noopener">Открыть в Яндекс.Картах</a>
        </div>
      </div>
    </div>
  </section>
</main>

<footer class="site-footer">
  <div class="container footer-grid">
    <div>
      <p class="footer-h">Интер-Техника+</p>
      <p>ООО «Интер-техника-Плюс»<br>ИНН 3702008221</p>
      <p>© 1999–<span id="year">2026</span>. Компьютеры, сервис и 1С<br>в Иванове с 1999 года.</p>
    </div>

    <nav class="footer-links" aria-label="Разделы сайта">
      <p class="footer-h">Разделы</p>
      <a href="/#services">Услуги</a>
      <a href="/kupit/" aria-current="page">Техника</a>
      <a href="/used.html">Барахолка</a>
      <a href="/blog/">Блог</a>
      <a href="/requisites.html">Реквизиты</a>
    </nav>

    <div class="footer-contact">
      <p class="footer-h">Контакты</p>
      <span class="phone-group">
        <a href="tel:+74932353070">+7 4932 353070</a>
      </span>
      <p>Иваново, ул. Степанова, 24<br>вход с левой стороны, 1 этаж</p>
      <p>Пн–Пт 11:00–18:00</p>
      <p data-hours-exception hidden></p>
    </div>
  </div>
</footer>
<script src="/assets/catalog.js?v=2027010101" defer></script>
<script src="/assets/order.js?v=20261318" defer></script>
<script src="/assets/map.js?v=20261309" defer></script>
<script src="/assets/app.js?v=2026122901" defer></script>
<script src="/assets/hours.js?v=2026122902" defer></script>
<script src="https://yastatic.net/s3/passport-sdk/autofill/v1/sdk-suggest-with-polyfills-latest.js" defer></script>
<script src="/assets/auth-modal.js?v=2026121801" defer></script>
</body>
</html>
