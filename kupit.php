<?php
/**
 * Страницы разделов каталога под поисковые запросы:
 *   /kupit.php          — купить технику в Иваново (все разделы)
 *   /kupit.php?group=tv — купить телевизоры в Иваново
 *
 * Данные — та же база, что у каталога (таблица items).
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/votes-lib.php';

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

$items = [];
$byGroup = [];
$totalAll = 0;

if (is_file($dbFile)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $rows = $pdo->query("SELECT id, title, price, condition, shown_date, teaser, sold
            FROM items WHERE category = 'new' ORDER BY sold ASC, created DESC")->fetchAll();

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
            $group = kupitGroupOf((string) $row['title']);
            $byGroup[$group] = ($byGroup[$group] ?? 0) + 1;
            $row['group'] = $group;
            $row['photo'] = $photos[(int) $row['id']][0] ?? '';
            $items[] = $row;
            $totalAll++;
        }
    } catch (Throwable $error) {
        $items = [];
    }
}

$group = mb_strtolower(trim((string) ($_GET['group'] ?? '')), 'UTF-8');

// старые адреса разделов, которые объединили
$legacyGroups = ['display' => 'pc', 'climate' => 'acc'];
if ($group !== '' && isset($legacyGroups[$group])) {
    header('Location: https://ivu.ru/kupit/' . $legacyGroups[$group] . '/', true, 301);
    exit;
}

// старые адреса вида kupit.php?group=tv → /kupit/tv/
$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
$isOldAddress = mb_strpos($requestUri, 'kupit.php') !== false;
if ($isOldAddress) {
    header('Location: https://ivu.ru/kupit/' . ($group !== '' ? $group . '/' : ''), true, 301);
    exit;
}

if ($group !== '' && (!isset($groupTitles[$group]) || empty($byGroup[$group]))) {
    header('Location: https://ivu.ru/kupit/', true, 301);
    exit;
}

$shown = $group === '' ? $items : array_values(array_filter($items, static fn(array $row): bool => $row['group'] === $group));

// Поиск по названию и короткому описанию: используется формой с главной
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$searchQuery = mb_substr(preg_replace('/\s+/u', ' ', $searchQuery) ?? '', 0, 60, 'UTF-8');
if ($searchQuery !== '') {
    $needle = mb_strtolower($searchQuery, 'UTF-8');
    $shown = array_values(array_filter($shown, static function (array $row) use ($needle): bool {
        $hay = mb_strtolower((string) $row['title'] . ' ' . (string) $row['teaser'], 'UTF-8');
        return mb_strpos($hay, $needle) !== false;
    }));
}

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
$modelsShort = $plural($count, 'модель', 'модели', 'моделей');

if ($group === '') {
    $pageTitle = 'Купить технику в Иваново — ' . $count . ' ' . $modelsWord . ' в наличии и под заказ';
    $h1 = 'Купить технику в Иваново';
    $pageDescription = 'Каталог техники в Иваново: ' . $count . ' ' . $modelsWord
        . '. Цена в Иваново, доставка по Ивановской области, самовывоз на ул. Степанова, 24. Тел. +7 4932 353070.';
} else {
    $info = $groupTitles[$group];
    $pageTitle = 'Купить ' . $info['accusative'] . ' в Иваново — ' . $count . ' ' . $modelsWord;
    $h1 = 'Купить ' . $info['accusative'] . ' в Иваново';
    $pageDescription = $info['label'] . ' в Иваново: ' . $count . ' ' . $modelsShort
        . ', цена и наличие. Доставка по Ивановской области, самовывоз на ул. Степанова, 24. Тел. +7 4932 353070.';
}

$canonical = $group !== '' ? 'https://ivu.ru/kupit/' . $group . '/' : 'https://ivu.ru/kupit/';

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
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Купить технику в Иваново', 'item' => 'https://ivu.ru/kupit.php'],
                $group !== ''
                    ? ['@type' => 'ListItem', 'position' => 3, 'name' => $groupTitles[$group]['label'], 'item' => $canonical]
                    : ['@type' => 'ListItem', 'position' => 3, 'name' => 'Все разделы', 'item' => $canonical],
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
        'a' => 'Да. По Иванову товары в наличии привозим в день заказа или на следующий. '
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
<meta property="og:type" content="website">
<meta property="og:site_name" content="Интер-техника-Плюс">
<meta property="og:title" content="<?= e($pageTitle) ?>">
<meta property="og:description" content="<?= e($pageDescription) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:locale" content="ru_RU">
<meta name="twitter:card" content="summary_large_image">
<script type="application/ld+json"><?= json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<meta name="theme-color" content="#3060a0">
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png" sizes="180x180">
<link rel="stylesheet" href="/assets/style.css?v=2026121504">
<script src="/metrika.php" defer></script>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="/index.html" aria-label="Интер-техника-Плюс — на главную">
      <picture><source srcset="/assets/logo.webp?v=20261309" type="image/webp"><img class="brand-logo" src="/assets/logo.png?v=20261309" alt="Интер-техника-Плюс" width="112" height="44"></picture>
      <span class="brand-name">Интер-Техника<span class="brand-plus">+</span></span>
    </a>
    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="nav">
      <span class="nav-toggle-bars" aria-hidden="true"></span>
      <span class="visually-hidden">Меню</span>
    </button>
    <nav class="nav" id="nav" aria-label="Основная навигация">
      <a href="/index.html#services">Услуги</a>
      <a href="/new.html">Техника</a>
      <a href="/used.html">Барахолка</a>
      <a href="/blog/">Блог</a>
      <a href="/index.html#contacts">Контакты</a>
      <a class="btn btn--sm" href="tel:+74932353070">+7 4932 353070</a>
    </nav>
  </div>
</header>

<main class="container catalog-page">
  <header class="page-head">
    <p class="eyebrow">Каталог</p>
    <h1 class="section-title"><?= e($h1) ?></h1>
    <p class="section-lead">
      Цена в Иваново и доставка по Ивановской области. Товары в наличии и под заказ,
      для юридических лиц — счёт, договор и закрывающие документы.
    </p>
  </header>

  <nav class="catalog-topics" aria-label="Разделы каталога">
    <a class="catalog-topic<?= $group === '' ? ' catalog-topic--active' : '' ?>" href="/kupit/">Все<span class="catalog-topic__count"><?= $totalAll ?></span></a>
    <?php foreach ($groupTitles as $key => $info): ?>
      <?php if (!empty($byGroup[$key])): ?>
        <a class="catalog-topic<?= $group === $key ? ' catalog-topic--active' : '' ?>" href="/kupit/<?= e($key) ?>/"><?= e($info['label']) ?><span class="catalog-topic__count"><?= (int) $byGroup[$key] ?></span></a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <h2 class="section-title">Ассортимент — <?= $count ?> <?= $modelsWord ?></h2>

  <?php if (!$shown): ?>
    <p class="catalog-empty">В этом разделе пока пусто. <a href="/kupit/">Все товары</a>.</p>
  <?php else: ?>
    <div class="catalog-grid">
      <?php foreach ($shown as $row): ?>
        <?php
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
            <div class="product__footer">
              <a class="btn btn--sm" href="/tovar/<?= (int) $row['id'] ?>">Купить в Иваново</a>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <p class="catalog-note">
    Нужна помощь с выбором? Позвоните <a href="tel:+74932353070">+7 4932 353070</a> (Пн–Пт 11:00–18:00) <span data-hours-exception hidden></span>
    или напишите в <a href="https://vk.me/ivu37" target="_blank" rel="noopener nofollow">ВКонтакте</a>.
    Самовывоз: Иваново, ул. Степанова, 24, 1 этаж. Доставка по Ивановской области.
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
      <a href="/index.html#services">Услуги</a>
      <a href="/new.html">Техника</a>
      <a href="/used.html">Барахолка</a>
      <a href="/blog/">Блог</a>
      <a href="/kupit.php">Купить в Иваново</a>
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
<script src="/assets/app.js?v=2026122901" defer></script>
<script src="/assets/hours.js?v=2026122902" defer></script>
<script src="https://yastatic.net/s3/passport-sdk/autofill/v1/sdk-suggest-with-polyfills-latest.js" defer></script>
<script src="/assets/auth-modal.js?v=2026121801" defer></script>
</body>
</html>
