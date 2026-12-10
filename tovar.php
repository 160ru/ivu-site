<?php
/**
 * Страница товара: /tovar/123
 *
 * Отдаётся сервером целиком — чтобы поисковик видел название, цену, описание
 * и микроразметку товара, а не пустой каркас.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/product-articles.php';
require_once __DIR__ . '/votes-lib.php';
require_once __DIR__ . '/offers-lib.php';

if (isset($_COOKIE[session_name()])) {
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
}

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';
$configFile = $base . '/data/config.php';
$uploadUrl = '/uploads/products/';

// лёгкая копия фото, если она уже сделана (webp), иначе обычный jpg
$webpOf = static function (string $file, string $sub = 'full'): string {
    $webp = preg_replace('/\.jpg$/i', '.webp', $file);
    return is_file(__DIR__ . '/uploads/products/' . $sub . '/' . $webp) ? $sub . '/' . $webp : '';
};

if (is_file($configFile)) {
    require_once $configFile;
}
$yandexReady = defined('YANDEX_CLIENT_ID') && YANDEX_CLIENT_ID !== ''
    && defined('YANDEX_CLIENT_SECRET') && YANDEX_CLIENT_SECRET !== '';
$loggedUser = isset($_SESSION['yandex']) && is_array($_SESSION['yandex']) ? $_SESSION['yandex'] : null;

$id = (int) ($_GET['id'] ?? 0);

// прямой вызов tovar.php?id=1 — на человеческий адрес, чтобы не было дублей
if (strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), 'tovar.php') !== false && $id > 0) {
    header('Location: https://ivu.ru/tovar/' . $id, true, 301);
    exit;
}

function e($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function money(int $value): string
{
    return $value > 0 ? number_format($value, 0, '', ' ') . ' ₽' : 'цена по запросу';
}

$item = null;
$photos = [];
$comments = [];
$articles = [];

if ($id > 0 && is_file($dbFile)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS comments (id INTEGER PRIMARY KEY AUTOINCREMENT,
            item_id INTEGER NOT NULL, name TEXT NOT NULL, text TEXT NOT NULL, contact TEXT DEFAULT "",
            created TEXT NOT NULL, approved INTEGER NOT NULL DEFAULT 0, ip_hash TEXT DEFAULT "")');

        $stmt = $pdo->prepare('SELECT * FROM items WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch() ?: null;

        if ($item) {
            $articles = productArticles($pdo, [$id])[$id] ?? [];
            $stmt = $pdo->prepare('SELECT file FROM photos WHERE item_id = :id ORDER BY ord ASC, id ASC');
            $stmt->execute([':id' => $id]);
            $photos = array_map(static function ($p) { return $p['file']; }, $stmt->fetchAll());
// похожие товары: та же категория, кроме текущего
$related = [];
if ($item !== null) {
    $stmt = $pdo->prepare('SELECT id, title, price, shown_date FROM items
        WHERE category = :cat AND id <> :id AND sold = 0
        ORDER BY id DESC LIMIT 3');
    $stmt->execute([':cat' => $item['category'], ':id' => $id]);
    $related = $stmt->fetchAll();
    foreach ($related as &$rel) {
        $pst = $pdo->prepare('SELECT file FROM photos WHERE item_id = :id ORDER BY ord ASC, id ASC LIMIT 1');
        $pst->execute([':id' => $rel['id']]);
        $rel['photo'] = (string) $pst->fetchColumn();
    }
    unset($rel);
}

            $stmt = $pdo->prepare('SELECT id, name, text, created, answer, parent_id, is_staff FROM comments
                WHERE item_id = :id AND approved = 1 ORDER BY created ASC LIMIT 100');
            $stmt->execute([':id' => $id]);

              // собираем переписку: сообщения группируются по первому вопросу
              $byId = [];
              foreach ($comments as $c) { $byId[(int) $c['id']] = $c; }
              $rootOf = [];
              foreach ($comments as $c) {
                  $cursor = $c; $guard = 0;
                  while ((int) $cursor['parent_id'] > 0 && isset($byId[(int) $cursor['parent_id']]) && $guard < 10) {
                      $cursor = $byId[(int) $cursor['parent_id']]; $guard++;
                  }
                  $rootOf[(int) $c['id']] = [$cursor['created'], (int) $cursor['id']];
              }
              usort($comments, static function ($a, $b) use ($rootOf) {
                  $ra = $rootOf[(int) $a['id']]; $rb = $rootOf[(int) $b['id']];
                  if ($ra[0] !== $rb[0]) { return strcmp($ra[0], $rb[0]); }
                  if ($ra[1] !== $rb[1]) { return $ra[1] <=> $rb[1]; }
                  return strcmp((string) $a['created'], (string) $b['created']);
              });
            $comments = $stmt->fetchAll();
        }
    } catch (Throwable $error) {
        $item = null;
    }
}

if ($item === null) {
    http_response_code(404);
    $pageTitle = 'Товар не найден — Интер-техника-Плюс';
    $pageDescription = 'Такой страницы нет.';
    $notFound = true;
} else {
    $notFound = false;
    // Короткое имя для <title>: до первой запятой, чтобы не растягивать заголовок
    $shortName = trim((string) preg_replace('/\s+/u', ' ', (string) $item['title']) ?? '');
    $comma = mb_strpos($shortName, ',', 0, 'UTF-8');
    if ($comma !== false && $comma >= 12) {
        $shortName = mb_substr($shortName, 0, $comma, 'UTF-8');
    }
    if (mb_strlen($shortName, 'UTF-8') > 48) {
        $shortName = mb_substr($shortName, 0, 48, 'UTF-8');
        $spaceAt = mb_strrpos($shortName, ' ', 0, 'UTF-8');
        if ($spaceAt !== false && $spaceAt > 20) {
            $shortName = mb_substr($shortName, 0, $spaceAt, 'UTF-8');
        }
        $shortName = rtrim($shortName, ' ,.;:—–-');
    }
    $pageTitle = 'Купить ' . $shortName . ' в Иваново — ' . money((int) $item['price']);
    $plainDesc = trim(preg_replace('/\s+/u', ' ', (string) $item['description']) ?? '');
    $shownForDesc = mb_strtolower(trim((string) ($item['shown_date'] ?? '')), 'UTF-8');
    $availForDesc = (int) ($item['sold'] ?? 0) === 1
        ? 'продан'
        : ($shownForDesc !== '' ? $shownForDesc : 'наличие уточняйте');
    $pageDescription = 'Купить ' . $item['title'] . ' в Иваново: '
        . money((int) $item['price']) . ', ' . $availForDesc . '. '
        . 'Самовывоз: ул. Степанова, 24 или доставка по городу, тел. +7 4932 353070.';
    if (mb_strlen($pageDescription) > 200) {
        $pageDescription = mb_substr($pageDescription, 0, 197) . '…';
    }
}

$canonical = 'https://ivu.ru/tovar/' . $id;
$ogImage = $photos ? 'https://ivu.ru' . $uploadUrl . $photos[0] : 'https://ivu.ru/assets/og.png';
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<meta name="description" content="<?= e($pageDescription) ?>">
<link rel="canonical" href="<?= e($canonical) ?>">
<?php if ($notFound): ?><meta name="robots" content="noindex, follow"><?php endif; ?>
<meta property="og:type" content="product">
<meta property="og:title" content="<?= e($pageTitle) ?>">
<meta property="og:description" content="<?= e($pageDescription) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta name="theme-color" content="#3060a0">
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png" sizes="180x180">
<link rel="stylesheet" href="/assets/style.css?v=2026121031">
<?php if (!$notFound): ?>
<?php
    $productSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => (string) $item['title'],
        'description' => $pageDescription,
    ];
    if ($photos) {
        $productSchema['image'] = 'https://ivu.ru' . $uploadUrl . $photos[0];
    }
    if ((int) $item['price'] > 0) {
        $productSchema['offers'] = [
            '@type' => 'Offer',
            'price' => (int) $item['price'],
            'priceCurrency' => 'RUB',
            'availability' => (int) $item['sold'] === 1 ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock',
            'seller' => ['@type' => 'Organization', 'name' => 'ООО «Интер-техника-Плюс»'],
        ];
    }
?>
<script type="application/ld+json"><?= json_encode($productSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<?php endif; ?>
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
      <a class="nav__legal" href="/requisites.html">Реквизиты</a>
      <a class="btn btn--sm" href="tel:+74932353070">+7 4932 353070</a>
    </nav>
  </div>
</header>

<main class="container tovar">
<?php if ($notFound): ?>
  <article class="prose" style="padding-block:56px">
    <p class="eyebrow">Ошибка 404</p>
    <h1>Товар не найден</h1>
    <p>Возможно, он уже продан или ссылка устарела. Посмотрите витрины:</p>
    <p class="req-actions">
      <a class="btn" href="/used.html">Барахолка</a>
      <a class="btn btn--ghost" href="/new.html">Новая интересная техника</a>
    </p>
  </article>
<?php else: ?>
  <?php
    $sold = (int) $item['sold'] === 1;
    $shownDate = trim((string) $item['shown_date']);
    $onOrder = mb_stripos($shownDate, 'заказ') !== false;
    $inStock = mb_strtolower($shownDate, 'UTF-8') === 'в наличии';
    $availability = $sold ? 'Продано' : ($onOrder ? 'Под заказ' : ($inStock ? 'В наличии' : 'Наличие уточняйте'));
  ?>
  <nav class="breadcrumbs" aria-label="Хлебные крошки">
    <a class="tovar__crumb-desktop" href="/">Главная</a>
    <span class="tovar__crumb-desktop" aria-hidden="true">/</span>
    <a class="tovar__crumb-back" href="<?= $item['category'] === 'used' ? '/used.html' : '/kupit/' ?>">
      <?= $item['category'] === 'used' ? 'Барахолка' : 'Новая интересная техника' ?>
    </a>
    <span class="tovar__crumb-desktop" aria-hidden="true">/</span>
    <span class="tovar__crumb-desktop" aria-current="page"><?= e($item['title']) ?></span>
  </nav>

  <div class="tovar__layout">
    <div class="tovar__media">
      <?php if ($photos): ?>
        <?php $mainLite = $webpOf($photos[0]); ?>
          <img class="tovar__main" id="tovar-main"
            src="<?= e($uploadUrl . ($mainLite !== '' ? $mainLite : $photos[0])) ?>"
            <?php if ($mainLite !== ''): ?>data-fallback="<?= e($uploadUrl . $photos[0]) ?>" onerror="this.onerror=null;this.src=this.dataset.fallback;"<?php endif; ?>
            alt="<?= e($item['title']) ?>" width="800" height="600">
        <?php if (count($photos) > 1): ?>
          <div class="tovar__thumbs">
            <?php foreach ($photos as $index => $photo): ?>
              <?php $thumbLite = $webpOf($photo); $thumbCard = $webpOf($photo, 'card'); ?>
                <button type="button" class="tovar__thumb<?= $index === 0 ? ' is-active' : '' ?>" data-src="<?= e($uploadUrl . ($thumbLite !== '' ? $thumbLite : $photo)) ?>">
                  <img src="<?= e($uploadUrl . ($thumbCard !== '' ? $thumbCard : $photo)) ?>" alt="" loading="lazy">
                </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div class="tovar__nophoto">Без фотографии</div>
      <?php endif; ?>
    </div>

    <div class="tovar__info">
      <h1 class="tovar__title"><?= e($item['title']) ?></h1>
      <div class="tovar__purchase">
        <p class="tovar__price"><?= e(money((int) $item['price'])) ?></p>
        <p class="tovar__meta">
          <span class="product__badge<?= $sold ? ' product__badge--sold' : ($onOrder ? ' product__badge--order' : '') ?>"><?= e($availability) ?></span>
          <?php if ($item['condition'] !== ''): ?><span><?= e($item['condition']) ?></span><?php endif; ?>
          <?php if (!$onOrder && !$inStock && $shownDate !== ''): ?><span><?= e($shownDate) ?></span><?php endif; ?>
        </p>
        <?php
          $cardVoteCounts = ivuVotesFor('item', [$id], ivuVotesUserId($loggedUser))[$id] ?? ['likes' => 0, 'dislikes' => 0, 'my' => 0];
        ?>
        <p class="tovar__votes"><?= ivuVoteChip('item', $id, $cardVoteCounts) ?></p>
        <?php if (!$sold): ?>
          <p class="tovar__pickup"><strong>Самовывоз:</strong> Иваново, ул. Степанова, 24, 1 этаж</p>
          <div class="tovar__actions">
            <button class="btn" type="button" data-order="<?= e($item['title']) ?>" data-order-price="<?= (int) $item['price'] ?>" data-order-kind="availability">Уточнить наличие</button>
            <a class="btn btn--ghost" href="tel:+74932353070">Позвонить</a>
            <a class="btn btn--ghost" href="https://vk.me/ivu37" target="_blank" rel="noopener nofollow">Написать</a>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($item['description'] !== ''): ?>
        <div class="tovar__desc"><?= nl2br(e($item['description'])) ?></div>

      <?php
        $ps5Guide = null;
        foreach ($articles as $guideArticle) {
            if (mb_stripos((string) $guideArticle['title'], 'PS5') !== false) {
                $ps5Guide = $guideArticle;
                break;
            }
        }
      ?>
      <?php if ($ps5Guide !== null): ?>
        <aside class="tovar__guide">
          <p class="tovar__guide-title">Апгрейд до PS5 — всё в одном месте</p>
          <p>Диски PS4, перенос сохранений, выбор телевизора, аккаунты и оплата собраны в одном разборе:
            <a href="<?= e($ps5Guide['url']) ?>"><?= e($ps5Guide['title']) ?></a>.
          </p>
        </aside>
      <?php endif; ?>

      <?php
        $voteUserKey = ivuVotesUserId($loggedUser);
        $voteCounts = ivuVotesFor('item', [$id], $voteUserKey)[$id] ?? ['likes' => 0, 'dislikes' => 0, 'my' => 0];
        echo ivuVoteBlock('item', $id, 'Понравился товар?', $voteCounts, $loggedUser);
      ?>

      <?php if (($item['category'] ?? '') === 'used'): ?>
        <?php
          $offerStats = ivuOffersFor([$id])[$id] ?? ['max' => 0, 'count' => 0];
          echo ivuOfferBlock($id, (int) $item['price'], $offerStats, (int) $item['sold'] === 1);
        ?>
      <?php endif; ?>
      <?php endif; ?>

      <section class="tovar__buy">
        <h2 class="tovar__h2">Купить <?= e($item['title']) ?> в Иваново — цена и доставка</h2>
        <p>
          Цена в Иваново — <strong><?= e(money((int) $item['price'])) ?></strong>, <?= e(mb_strtolower($availability)) ?>.
          Забрать можно в офисе: Иваново, ул. Степанова, 24, 1 этаж (вход с левой стороны здания).
          Доставка по Ивановской области — привозим сами, срок и стоимость уточним по телефону.
        </p>
        <ul class="tovar__buy-list">
          <li>Наличие и цену уточним по телефону: <a href="tel:+74932353070">+7 4932 353070</a>, Пн–Пт 11:00–18:00.</li>
          <li>Самовывоз в Иванове или доставка по Ивановской области.</li>
          <?php if (($item['category'] ?? '') === 'used'): ?>
            <li>Б/у товар: проверка при получении, гарантия магазина 14 дней.</li>
          <?php else: ?>
            <li>Гарантия производителя, документы прилагаем.</li>
          <?php endif; ?>
          <?php if (empty($item['no_vat'])): ?>
            <li>Юридическим лицам — счёт, договор и закрывающие документы, НДС 22 %.</li>
          <?php endif; ?>
        </ul>
      </section>

      <?php if ($articles): ?>
        <?php foreach ($articles as $article): ?>
          <p><a class="link-arrow" href="<?= e($article['url']) ?>"><?= e($article['title']) ?> →</a></p>
        <?php endforeach; ?>
      <?php else: ?>
        <p><a class="link-arrow" href="/blog/">Полезные статьи о технике и обслуживании →</a></p>
      <?php endif; ?>

      <?php if ((string) $item['avito'] !== ''): ?>
        <p><a class="link-arrow" href="<?= e($item['avito']) ?>" target="_blank" rel="noopener">Смотреть на Авито →</a></p>
      <?php endif; ?>

      <dl class="tovar__terms">
          <?php if (!$inStock): ?>
            <div><dt>Доставка</dt><dd>По Иванову — 3–5 дней, привозим сами</dd></div>
          <?php else: ?>
            <div><dt>Доставка</dt><dd>По Иванову — в день заказа или на следующий</dd></div>
          <?php endif; ?>
          <?php if (($item['category'] ?? '') === 'used'): ?>
            <div><dt>Гарантия</dt><dd>Б/у товар: проверка при получении, гарантия магазина 14 дней</dd></div>
          <?php else: ?>
            <div><dt>Гарантия</dt><dd>Гарантия производителя, документы прилагаем</dd></div>
          <?php endif; ?>
          <?php if (empty($item['no_vat'])): ?>
            <div><dt>Оплата</dt><dd>Для юрлиц счёт и договор, закрывающие документы, НДС 22%</dd></div>
          <?php endif; ?>
        </dl>
    </div>
  </div>

  <section class="tovar__comments" id="comments">
    <h2 class="tovar__h2">Вопросы по товару</h2>

    <div id="comment-list">
      <?php if (!$comments): ?>
        <div class="tovar__empty">
            <p>Пока вопросов нет. Задайте первый — ответим. Перед публикацией вопрос проверяем вручную.</p>
            <p class="tovar__empty-action"><a class="btn btn--sm tovar__ask" href="#comment-form">Задать вопрос</a></p>
          </div>
      <?php else: ?>
        <?php foreach ($comments as $comment): ?>
            <?php
              $isStaff = (int) ($comment['is_staff'] ?? 0) === 1;
              $isReply = (int) ($comment['parent_id'] ?? 0) > 0;
            ?>
            <div class="tovar__comment<?= $isStaff ? ' tovar__comment--staff' : '' ?><?= $isReply ? ' tovar__comment--reply' : '' ?>">
              <p class="tovar__comment-head">
                <span class="tovar__comment-author">
                  <strong><?= e($isStaff ? 'Интер-техника-Плюс' : $comment['name']) ?></strong>
                  <?php if ($isStaff): ?><span class="tovar__mark">магазин</span><?php endif; ?>
                </span>
                <span><?= e(date('d.m.Y', strtotime($comment['created']))) ?></span>
              </p>
              <p class="tovar__comment-text"><?= nl2br(e($comment['text'])) ?></p>
              <?php if (!$isStaff): ?>
                <button class="tovar__reply" type="button"
                  data-id="<?= (int) $comment['id'] ?>"
                  data-name="<?= e($comment['name']) ?>">Ответить</button>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <?php if ($loggedUser !== null): ?>
      <p class="tovar__login-note">Вы вошли как <strong><?= e($loggedUser['name'] ?? '') ?></strong> — вопрос опубликуется сразу.</p>
    <?php elseif ($yandexReady): ?>
      <p class="tovar__login-note">
        <button class="tovar__login-btn" type="button" data-login-open data-login-item="<?= (int) $id ?>">Войти через Яндекс</button>
        <span class="tovar__login-hint">после входа вопрос появится сразу, без проверки</span>
      </p>
    <?php endif; ?>
    <form class="tovar__form" id="comment-form">
      <input type="text" name="hp" class="tovar__hp" tabindex="-1" autocomplete="off">
      <input type="hidden" name="parent" value="0">
      <p class="tovar__reply-to" id="reply-to" hidden>
        Отвечаете на сообщение <strong id="reply-to-name"></strong>
        <button type="button" class="tovar__reply-cancel" id="reply-cancel">Отменить</button>
      </p>
      <?php if ($loggedUser === null): ?>
        <label class="tovar__label"><span>Ваше имя</span><input type="text" name="name" maxlength="60" required></label>
      <?php endif; ?>
      <label class="tovar__label">
        <span>Телефон <em class="tovar__hint">необязательно</em></span>
        <input type="tel" name="phone" maxlength="40" autocomplete="tel">
      </label>
      <label class="tovar__label">
        <span>Почта <em class="tovar__hint">необязательно</em></span>
        <input type="email" name="email" maxlength="254" autocomplete="email" value="<?= e($loggedUser['email'] ?? '') ?>">
      </label>
      <p class="tovar__hint">Контакты нужны сотрудникам магазина для ответа.</p>
      <label class="tovar__label"><span>Вопрос</span><textarea name="text" maxlength="1500" required></textarea></label>
      <p><button class="btn" type="submit">Отправить вопрос</button></p>
      <p class="tovar__status" id="comment-status" role="status"></p>
      </form>
  </section>
    <?php if ($related): ?>
      <section class="tovar__related">
        <h2 class="tovar__h2">Ещё из этой категории</h2>
        <ul class="related-list">
          <?php foreach ($related as $rel): ?>
            <li class="related-item">
              <a class="related-item__link" href="/tovar/<?= (int) $rel['id'] ?>">
                <?php if ($rel['photo'] !== ''): ?>
                  <?php $relCard = $webpOf((string) $rel['photo'], 'card'); ?>
                  <picture>
                    <?php if ($relCard !== ''): ?><source srcset="<?= e($uploadUrl . $relCard) ?>" type="image/webp"><?php endif; ?>
                    <img class="related-item__img" src="<?= e($uploadUrl . $rel['photo']) ?>" alt="" width="240" height="180" loading="lazy">
                  </picture>
                <?php else: ?>
                  <span class="related-item__img related-item__img--empty"></span>
                <?php endif; ?>
                <span class="related-item__title"><?= e($rel['title']) ?></span>
                <span class="related-item__price"><?= e(money((int) $rel['price'])) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

  <script>
  (function () {
    var main = document.getElementById("tovar-main");
    document.querySelectorAll(".tovar__thumb").forEach(function (button) {
      button.addEventListener("click", function () {
        if (!main) return;
        main.src = button.getAttribute("data-src");
        document.querySelectorAll(".tovar__thumb").forEach(function (b) { b.classList.remove("is-active"); });
        button.classList.add("is-active");
      });
    });

    var form = document.getElementById("comment-form");
    if (!form) return;
    var status = document.getElementById("comment-status");

        // клик по «Задайте первый» — прокрутка к форме и фокус в поле
    var askLink = document.querySelector(".tovar__ask");
    if (askLink) {
      askLink.addEventListener("click", function () {
        var target = form.querySelector('input[name="name"]') || form.querySelector('textarea[name="text"]');
        if (target) {
          window.setTimeout(function () { target.focus({ preventScroll: true }); }, 250);
        }
      });
    }

    function fieldValue(formEl, name) {
      var el = formEl.elements[name];
      return el ? String(el.value || "").trim() : "";
    }


      // ответ на конкретное сообщение
      var replyBox = document.getElementById("reply-to");
      var replyName = document.getElementById("reply-to-name");
      var replyCancel = document.getElementById("reply-cancel");
      document.querySelectorAll(".tovar__reply").forEach(function (button) {
        button.addEventListener("click", function () {
          form.elements["parent"].value = button.getAttribute("data-id");
          if (replyName) replyName.textContent = button.getAttribute("data-name");
          if (replyBox) replyBox.hidden = false;
          form.scrollIntoView({ block: "center", behavior: "smooth" });
          form.elements["text"].focus({ preventScroll: true });
        });
      });
      if (replyCancel) {
        replyCancel.addEventListener("click", function () {
          form.elements["parent"].value = "0";
          if (replyBox) replyBox.hidden = true;
        });
      }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var data = {
        item: <?= (int) $id ?>,
        name: fieldValue(form, "name"),
        text: fieldValue(form, "text"),
        phone: fieldValue(form, "phone"),
        email: fieldValue(form, "email"),
        hp: fieldValue(form, "hp"),
        parent: fieldValue(form, "parent"),
      };
      status.textContent = "Отправляем…";
      status.className = "tovar__status";
      fetch("/comments-api.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(data)
      })
        .then(function (r) { return r.json(); })
        .then(function (result) {
          if (result.error) throw new Error(result.error);
          var box = document.createElement("div");
            box.className = "tovar__sent";

            var sentTitle = document.createElement("p");
            sentTitle.className = "tovar__sent-title";
            sentTitle.textContent = "Вопрос отправлен";

            var sentText = document.createElement("p");
            sentText.appendChild(document.createTextNode("Опубликуем после проверки — обычно в течение рабочего дня. Нужно быстрее? Позвоните: "));

            var sentPhone = document.createElement("a");
            sentPhone.href = "tel:+74932353070";
            sentPhone.textContent = "+7 4932 353070";
            sentText.appendChild(sentPhone);
            sentText.appendChild(document.createTextNode("."));

            box.appendChild(sentTitle);
            box.appendChild(sentText);
            form.replaceWith(box);
        })
        .catch(function (error) {
          status.textContent = error.message || "Не удалось отправить.";
          status.className = "tovar__status tovar__status--err";
        });
    });
  })();
  </script>
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "BreadcrumbList",
  "itemListElement": [
    { "@type": "ListItem", "position": 1, "name": "Главная", "item": "https://ivu.ru/" },
    { "@type": "ListItem", "position": 2, "name": <?= json_encode($item['category'] === 'used' ? 'Барахолка' : 'Новая интересная техника', JSON_UNESCAPED_UNICODE) ?>, "item": "https://ivu.ru/<?= $item['category'] === 'used' ? 'used.html' : 'kupit/' ?>" },
    { "@type": "ListItem", "position": 3, "name": <?= json_encode($item['title'], JSON_UNESCAPED_UNICODE) ?> }
  ]
}
</script>
<?php endif; ?>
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
      <a href="/requisites.html">Реквизиты</a>
      <a href="/privacy.html">Политика конфиденциальности</a>
    </nav>

    <div class="footer-contact">
      <p class="footer-h">Контакты</p>
      <span class="phone-group">
        <a href="tel:+74932353070">+7 4932 353070</a>
      </span>
      <p>Иваново, ул. Степанова, 24<br>вход с левой стороны, 1 этаж</p>
      <p>Пн–Пт 11:00–18:00</p>
    </div>
  </div>
</footer>
<script src="/assets/app.js?v=20261310" defer></script>
<script src="/assets/hours.js?v=20261320" defer></script>
<script src="/assets/order.js?v=20261318" defer></script>
<script src="/assets/auth-modal.js?v=2026121024" defer></script>
<script src="/assets/votes.js?v=2026121027" defer></script>
<script src="/assets/offers.js?v=2026121030" defer></script>
<script src="https://yastatic.net/s3/passport-sdk/autofill/v1/sdk-suggest-with-polyfills-latest.js" defer></script>
</body>
</html>
