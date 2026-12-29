<?php
/**
 * Блог: список записей и страница записи.
 *
 *   /blog/            — список
 *   /blog/<slug>      — запись
 *
 * Данные в той же базе, что и каталог: таблица posts.
 */

declare(strict_types=1);

require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/votes-lib.php';

if (isset($_COOKIE[session_name()])) {
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
}

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';
$uploadUrl = '/uploads/blog/';

// лёгкая копия обложки (webp), если она уже сделана
$blogWebp = static function (string $file, string $size = 'full'): string {
    $webp = preg_replace('/\.jpg$/i', '.webp', $file);
    $path = $size . '/' . $webp;
    return is_file(__DIR__ . '/uploads/blog/' . $path) ? $path : '';
};
$configFile = $base . '/data/config.php';

if (is_file($configFile)) {
    require_once $configFile;
}
$yandexReady = defined('YANDEX_CLIENT_ID') && YANDEX_CLIENT_ID !== ''
    && defined('YANDEX_CLIENT_SECRET') && YANDEX_CLIENT_SECRET !== '';
$loggedUser = isset($_SESSION['yandex']) && is_array($_SESSION['yandex']) ? $_SESSION['yandex'] : null;

function e($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

/**
 * Короткий заголовок для <title>: оставляем модель и суть, обрезаем по словам.
 * Полное название остаётся в H1 и хлебных крошках.
 */
function ivuSeoTitle(string $title, int $limit = 58): string
{
    $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
    if (mb_strlen($title, 'UTF-8') <= $limit) {
        return $title;
    }

    // «Модель — описание»: берём часть до тире, если она осмысленная
    foreach ([' — ', ' – ', ': '] as $separator) {
        $pos = mb_strpos($title, $separator, 0, 'UTF-8');
        if ($pos !== false && $pos >= 10 && $pos <= $limit) {
            return rtrim(mb_substr($title, 0, $pos, 'UTF-8'), ' ,.;:—–-');
        }
    }

    $cut = mb_substr($title, 0, $limit, 'UTF-8');
    $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
    if ($space !== false && $space > 25) {
        $cut = mb_substr($cut, 0, $space, 'UTF-8');
    }
    // не обрываем на предлоге или союзе
    $cut = preg_replace('/\s+(?:и|в|во|на|с|со|по|при|для|как|что|а|но|или|от|до|за|из|к)$/iu', '', $cut) ?? $cut;
    return rtrim($cut, ' ,.;:—–-');
}

/**
 * Тема записи по ключевым словам в заголовке и адресе.
 * Порядок важен: сначала узкие темы, «Техника» — всё остальное.
 */
function ivuPostTopic(array $post): string
{
    $hay = mb_strtolower((string) ($post['title'] ?? '') . ' ' . (string) ($post['slug'] ?? ''), 'UTF-8');

    // Порядок важен: узкие темы раньше общих.
    $rules = [
        'acc' => ['cuktech', 'ugreen', 'дропс', 'наушник', 'зарядн', 'клавиатур', 'мышь'],
        'security' => ['dr.web', 'drweb', 'антивирус', 'rudesktop', 'удалённ', 'удаленн', 'devline', 'видеонаблюден', 'безопасн'],
        'watch' => ['часы', 'браслет', 'band', 'watch'],
        'vac' => ['пылесос', 'dreame'],
        'tv' => ['телевизор', 'hisense', 'tcl', '98x11', '100ur8s', '116ux', '115qned'],
        'nb' => ['ноутбук', 'macbook', 'matebook', 'katana'],
        'nets' => ['netcraze', 'роутер', 'wi-fi', 'wifi', 'tp-link', 'коммутатор', 'sg3210', 'mesh'],
        'pc' => ['mac mini', 'моноблок', 'монитор', 'irbis', 'groovyaio', 'am273qp', 'mp273w'],
    ];

    foreach ($rules as $topic => $words) {
        foreach ($words as $word) {
            if (mb_strpos($hay, $word) !== false) {
                return $topic;
            }
        }
    }
    return 'acc';
}


/** Оглавление статьи: собирается из H2 тем же разбиением, что и formatBody. */
function ivuPostToc(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", trim($text));
    if ($text === '') {
        return '';
    }
    $blocks = preg_split('/\n{2,}/', $text) ?: [];
    $items = [];
    $n = 0;
    foreach ($blocks as $block) {
        $block = trim($block);
        if (strpos($block, '## ') !== 0) {
            continue;
        }
        $n++;
        $items[] = '<li><a href="#h2-' . $n . '">' . e(mb_substr($block, 3)) . '</a></li>';
    }
    if (count($items) < 3) {
        return '';
    }
    return '<nav class="post__toc" aria-label="Содержание статьи">'
        . '<p class="post__toc-title">Содержание</p>'
        . '<ol>' . implode('', $items) . '</ol>'
        . '</nav>';
}

/** Простейшая разметка: пустая строка — новый абзац, «## » — подзаголовок, «- » — пункт списка. */
function formatBody(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", trim($text));
    if ($text === '') {
        return '';
    }
    $blocks = preg_split('/\n{2,}/', $text) ?: [];
    $html = '';
    $figureCount = 0;
    $h2Count = 0;
    foreach ($blocks as $blockIndex => $block) {
        $block = trim($block);
        if ($block === '') {
            continue;
        }
        if (strpos($block, '### ') === 0) {
            $html .= '<h3>' . e(mb_substr($block, 4)) . '</h3>' . "\n";
            continue;
        }
        if (strpos($block, '## ') === 0) {
            $h2Count++;
            $html .= '<h2 id="h2-' . $h2Count . '">' . e(mb_substr($block, 3)) . '</h2>' . "\n";
            continue;
        }
        // фото: ![подпись](/uploads/blog/файл.jpg)
        if (preg_match('/^!\[([^\]]{1,200})\]\((\/uploads\/[^)\s]{1,300}|https?:\/\/[^)\s]{1,300})\)$/u', $block, $m)) {
            $alt = e($m[1]);
            // Обтекание текстом включаем, только если сразу после картинки идёт текст,
            // а не заголовок: иначе картинка «висит» одна в пустой строке.
            $nextBlock = trim((string) ($blocks[$blockIndex + 1] ?? ''));
            $nextIsText = $nextBlock !== '' && !preg_match('/^(#{2,3} |- |!\[)/u', $nextBlock);
            $sideClass = '';
            if ($nextIsText) {
                $sideClass = ($figureCount % 2 === 0) ? ' post__figure--left' : ' post__figure--right';
                $figureCount++;
            }
            $html .= '<figure class="post__figure' . $sideClass . '"><img src="' . e($m[2]) . '" alt="' . $alt . '" loading="lazy">'
                . ($alt !== '' ? '<figcaption>' . $alt . '</figcaption>' : '')
                . '</figure>' . "\n";
            continue;
        }
        if (strpos($block, '- ') === 0) {
            $items = preg_split('/\n/', $block) ?: [];
            $html .= '<ul>' . "\n";
            foreach ($items as $item) {
                $item = trim($item);
                if ($item === '') {
                    continue;
                }
                $html .= '  <li>' . bold(links(e(preg_replace('/^-\s*/', '', $item) ?? ''))) . '</li>' . "\n";
            }
            $html .= '</ul>' . "\n";
            continue;
        }
        $html .= '<p>' . bold(links(nl2br(e($block)))) . '</p>' . "\n";
    }
    return $html;
}


/** Превращает **текст** в жирный. */
function bold(string $html): string
{
    return preg_replace('/\*\*([^*\n]{1,200})\*\*/u', '<strong>$1</strong>', $html) ?? $html;
}

/** Превращает [текст](адрес) в ссылку. Адрес — только http(s) или путь от корня. */
function links(string $html): string
{
    return preg_replace_callback(
        '/\[([^\]]{1,120})\]\((https?:\/\/[^)\s]{1,300}|\/[^)\s]{0,300})\)/u',
        static function (array $match): string {
            $url = htmlspecialchars($match[2], ENT_QUOTES, 'UTF-8');
            return '<a href="' . $url . '">' . $match[1] . '</a>';
        },
        $html
    ) ?? $html;
}
$pdo = null;
$posts = [];
$post = null;
$postComments = [];

if (is_file($dbFile)) {
    try {
        $pdo = new PDO('sqlite:' . $dbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slug TEXT NOT NULL UNIQUE,
            title TEXT NOT NULL,
            excerpt TEXT DEFAULT "",
            body TEXT DEFAULT "",
            cover TEXT DEFAULT "",
            published INTEGER NOT NULL DEFAULT 0,
            created TEXT NOT NULL,
            updated TEXT DEFAULT "" )');
    } catch (Throwable $error) {
        $pdo = null;
    }
}

$slug = trim((string) ($_GET['slug'] ?? ''));

if ($slug !== '' && strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), 'blog.php') !== false) {
    header('Location: https://ivu.ru/blog/' . $slug, true, 301);
    exit;
}

if ($pdo !== null) {
    if ($slug !== '') {
        $stmt = $pdo->prepare('SELECT * FROM posts WHERE slug = :slug AND published = 1');
        $stmt->execute([':slug' => $slug]);
        $post = $stmt->fetch() ?: null;

        if ($post !== null) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS post_comments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                text TEXT NOT NULL,
                contact TEXT DEFAULT "",
                created TEXT NOT NULL,
                approved INTEGER NOT NULL DEFAULT 0,
                ip_hash TEXT DEFAULT ""
            )');
            $stmt = $pdo->prepare('SELECT id, name, text, created, answer, parent_id, is_staff FROM post_comments
                WHERE post_id = :id AND approved = 1 ORDER BY created ASC LIMIT 200');
            $stmt->execute([':id' => $post['id']]);
            $postComments = $stmt->fetchAll();

              // группируем переписку по первому сообщению
              $pcById = [];
              foreach ($postComments as $pc) { $pcById[(int) $pc['id']] = $pc; }
              $pcRoot = [];
              foreach ($postComments as $pc) {
                  $cursor = $pc; $guard = 0;
                  while ((int) $cursor['parent_id'] > 0 && isset($pcById[(int) $cursor['parent_id']]) && $guard < 10) {
                      $cursor = $pcById[(int) $cursor['parent_id']]; $guard++;
                  }
                  $pcRoot[(int) $pc['id']] = [$cursor['created'], (int) $cursor['id']];
              }
              usort($postComments, static function ($a, $b) use ($pcRoot) {
                  $ra = $pcRoot[(int) $a['id']]; $rb = $pcRoot[(int) $b['id']];
                  if ($ra[0] !== $rb[0]) { return strcmp($ra[0], $rb[0]); }
                  if ($ra[1] !== $rb[1]) { return $ra[1] <=> $rb[1]; }
                  return strcmp((string) $a['created'], (string) $b['created']);
              });
        }
    } else {
        $posts = $pdo->query('SELECT id, slug, title, excerpt, cover, created FROM posts
            WHERE published = 1 ORDER BY created DESC LIMIT 50')->fetchAll();
    }
}

// Темы блога: фильтр по ?topic=<key>
$topicTitles = [
    'tv' => 'Телевизоры',
    'nb' => 'Ноутбуки',
    'vac' => 'Пылесосы',
    'watch' => 'Часы',
    'nets' => 'Сеть',
    'pc' => 'Компьютеры',
    'security' => 'Безопасность',
    'acc' => 'Аксессуары',
];
$topicCounts = [];
if ($posts) {
    $topicCounts['all'] = count($posts);
    foreach ($posts as $entry) {
        $topicKey = ivuPostTopic($entry);
        $topicCounts[$topicKey] = ($topicCounts[$topicKey] ?? 0) + 1;
    }
}
$activeTopic = mb_strtolower(trim((string) ($_GET['topic'] ?? '')), 'UTF-8');
if ($activeTopic === '' || !isset($topicTitles[$activeTopic])) {
    $activeTopic = '';
}
if ($activeTopic !== '' && $posts) {
    $posts = array_values(array_filter($posts, static fn(array $entry): bool => ivuPostTopic($entry) === $activeTopic));
}

$notFound = ($slug !== '' && $post === null);

/** Товары, на которые ссылается статья: блок «Купить в Иваново». */
$buyItems = [];
if ($post !== null && $pdo !== null) {
    preg_match_all('~/tovar/([1-9][0-9]*)~', (string) $post['body'], $buyMatches);
    $buyIds = array_values(array_unique(array_map('intval', $buyMatches[1])));
    if ($buyIds !== []) {
        $buyPlaceholders = implode(', ', array_fill(0, count($buyIds), '?'));
        $buyStmt = $pdo->prepare("SELECT id, title, price, shown_date, sold FROM items WHERE id IN ($buyPlaceholders) ORDER BY id");
        $buyStmt->execute($buyIds);
        $buyItems = $buyStmt->fetchAll();
    }
}

function ivuMoney(int $value): string
{
    return $value > 0 ? number_format($value, 0, '', ' ') . ' ₽' : 'цена по запросу';
}

if ($notFound) {
    http_response_code(404);
    $pageTitle = 'Запись не найдена — блог Интер-техника-Плюс';
    $pageDescription = 'Такой страницы нет.';
} elseif ($post !== null) {
    $plain = trim(preg_replace('/\s+/u', ' ', (string) $post['body']) ?? '');
    $seoBase = ivuSeoTitle((string) $post['title'], 58);
    $pageTitle = mb_strlen($seoBase, 'UTF-8') + 23 <= 70
        ? $seoBase . ' — Интер-техника-Плюс'
        : $seoBase;
    $pageDescription = (string) $post['excerpt'] !== ''
        ? mb_substr((string) $post['excerpt'], 0, 160)
        : mb_substr($plain, 0, 160);
} else {
    $pageTitle = 'Блог о технике — Интер-техника-Плюс, +7 4932 353070';
    $pageDescription = 'Заметки о технике, сетях, безопасности и локальном ИИ: что стоит учесть при выборе и где обычно переплачивают.';
    if ($activeTopic !== '') {
        $pageTitle = $topicTitles[$activeTopic] . ' — блог Интер-техника-Плюс';
        $pageDescription = 'Записи по теме «' . $topicTitles[$activeTopic]
            . '»: что стоит учесть при выборе и где обычно переплачивают.';
    }
}

$canonical = $post !== null
    ? 'https://ivu.ru/blog/' . $post['slug']
    : 'https://ivu.ru/blog/';
$ogImage = $post !== null && (string) $post['cover'] !== ''
    ? 'https://ivu.ru' . $uploadUrl . $post['cover']
    : 'https://ivu.ru/assets/og.png';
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
<meta name="theme-color" content="#3060a0">
<meta property="og:type" content="article">
<meta property="og:locale" content="ru_RU">
<meta property="og:site_name" content="Интер-техника-Плюс">
<meta property="og:title" content="<?= e($pageTitle) ?>">
<meta property="og:description" content="<?= e($pageDescription) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="alternate" type="application/rss+xml" title="Блог Интер-техника-Плюс" href="https://ivu.ru/blog/rss.xml">
<link rel="icon" href="/assets/favicon.ico" sizes="any">
<link rel="icon" href="/assets/favicon-32.png" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png" sizes="180x180">
<link rel="stylesheet" href="/assets/style.css?v=2026121504">
<?php
// Вопросы-ответы из раздела «Частые вопросы» — для разметки FAQPage.
$postFaq = [];
if ($post !== null) {
    $faqBody = (string) $post['body'];
    $faqStart = mb_strpos($faqBody, '## Частые вопросы', 0, 'UTF-8');
    if ($faqStart !== false) {
        $faqSlice = mb_substr($faqBody, $faqStart, 12000, 'UTF-8');
        $faqEnd = mb_strpos($faqSlice, "\n## ", 3, 'UTF-8');
        if ($faqEnd !== false) {
            $faqSlice = mb_substr($faqSlice, 0, $faqEnd, 'UTF-8');
        }
        if (preg_match_all('/^-\s+\*\*(.+?)\*\*\s+—\s+(.+)$/mu', $faqSlice, $faqMatches, PREG_SET_ORDER)) {
            foreach ($faqMatches as $faqMatch) {
                $postFaq[] = [
                    'q' => trim(str_replace('**', '', $faqMatch[1])),
                    'a' => trim(str_replace('**', '', $faqMatch[2])),
                ];
            }
        }
    }
}
?>
<?php if ($post !== null): ?>
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "BlogPosting",
  "headline": <?= json_encode($post['title'], JSON_UNESCAPED_UNICODE) ?>,
  "datePublished": <?= json_encode(date('c', strtotime((string) $post['created'])), JSON_UNESCAPED_UNICODE) ?>,
  "dateModified": <?= json_encode(date('c', strtotime((string) ($post['updated'] !== '' ? $post['updated'] : $post['created']))), JSON_UNESCAPED_UNICODE) ?>,
  "author": { "@type": "Organization", "name": "ООО «Интер-техника-Плюс»" },
  "publisher": { "@type": "Organization", "name": "ООО «Интер-техника-Плюс»", "logo": { "@type": "ImageObject", "url": "https://ivu.ru/assets/favicon-512.png" } },
  "mainEntityOfPage": <?= json_encode($canonical, JSON_UNESCAPED_UNICODE) ?>
  <?php if ((string) $post['cover'] !== ''): ?>, "image": <?= json_encode($ogImage, JSON_UNESCAPED_UNICODE) ?><?php endif; ?>
}
</script>
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "BreadcrumbList",
  "itemListElement": [
    { "@type": "ListItem", "position": 1, "name": "Главная", "item": "https://ivu.ru/" },
    { "@type": "ListItem", "position": 2, "name": "Блог", "item": "https://ivu.ru/blog/" },
    { "@type": "ListItem", "position": 3, "name": <?= json_encode($post['title'], JSON_UNESCAPED_UNICODE) ?> }
  ]
}
</script>
<?php if ($postFaq): ?>
<script type="application/ld+json"><?= json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'FAQPage',
    'mainEntity' => array_map(static fn(array $faq): array => [
        '@type' => 'Question',
        'name' => $faq['q'],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['a']],
    ], $postFaq),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<?php endif; ?>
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
      <a href="/blog/" aria-current="page">Блог</a>
      <a href="/index.html#contacts">Контакты</a>
      <a class="nav__legal" href="/requisites.html">Реквизиты</a>
      <a class="btn btn--sm" href="tel:+74932353070">+7 4932 353070</a>
    </nav>
  </div>
</header>

<main class="container blog">
<?php if ($notFound): ?>
  <article class="prose">
    <p class="eyebrow">Блог</p>
    <h1>Запись не найдена</h1>
    <p>Возможно, ссылка устарела. Все записи — в <a href="/blog/">списке блога</a>.</p>
  </article>

<?php elseif ($post !== null): ?>
  <nav class="breadcrumbs" aria-label="Хлебные крошки">
    <a href="/index.html">Главная</a>
    <span aria-hidden="true">/</span>
    <a href="/blog/">Блог</a>
    <span aria-hidden="true">/</span>
    <span><?= e($post['title']) ?></span>
  </nav>

  <article class="post">
    <?php $createdAt = (string) $post['created']; $updatedAt = (string) ($post['updated'] ?? ''); ?>
    <p class="post__date">
      <?= e(date('d.m.Y', strtotime($createdAt))) ?>
      <?php if ($updatedAt !== '' && strtotime($updatedAt) > strtotime($createdAt)): ?>
        <span class="post__updated">обновлено <?= e(date('d.m.Y', strtotime($updatedAt))) ?></span>
      <?php endif; ?>
    </p>
    <?php
      $headerVoteCounts = ivuVotesFor('post', [(int) $post['id']], ivuVotesUserId($loggedUser))[(int) $post['id']] ?? ['likes' => 0, 'dislikes' => 0, 'my' => 0];
    ?>
    <div class="post__meta-row">
      <h1 class="post__title"><?= e($post['title']) ?></h1>
      <?= ivuVoteChip($headerVoteCounts) ?>
    </div>

    <?php if ((string) $post['cover'] !== ''): ?>
      <?php $coverLite = $blogWebp((string) $post['cover']); ?>
              <picture>
                <?php if ($coverLite !== ''): ?><source srcset="<?= e($uploadUrl . $coverLite) ?>" type="image/webp"><?php endif; ?>
                <img class="post__cover" src="<?= e($uploadUrl . $post['cover']) ?>" alt="<?= e($post['title']) ?>" width="1200" height="630">
              </picture>
    <?php endif; ?>

    <?php $tocHtml = ivuPostToc((string) $post['body']); ?>
    <?php if ($tocHtml !== ''): ?><?= $tocHtml ?><?php endif; ?>

    <div class="post__body">
      <?= formatBody((string) $post['body']) ?>
    </div>

    <?php
      $votePostId = (int) $post['id'];
      $voteUserKey = ivuVotesUserId($loggedUser);
      $voteCounts = ivuVotesFor('post', [$votePostId], $voteUserKey)[$votePostId] ?? ['likes' => 0, 'dislikes' => 0, 'my' => 0];
      echo ivuVoteBlock('post', $votePostId, 'Полезна ли статья?', $voteCounts, $loggedUser);
    ?>

    <?php if ($buyItems): ?>
      <section class="post__buy">
        <h2 class="tovar__h2">Купить в Иваново</h2>
        <ul class="tovar__buy-list">
          <?php foreach ($buyItems as $buyItem): ?>
            <?php
              $buySold = (int) $buyItem['sold'] === 1;
              $buyDate = mb_strtolower(trim((string) $buyItem['shown_date']), 'UTF-8');
              $buyAvailability = $buySold ? 'продан' : ($buyDate !== '' ? $buyDate : 'наличие уточняйте');
            ?>
            <li>
              <a href="/tovar/<?= (int) $buyItem['id'] ?>">Купить <?= e($buyItem['title']) ?> в Иваново</a> —
              <?= e(ivuMoney((int) $buyItem['price'])) ?>, <?= e($buyAvailability) ?>.
            </li>
          <?php endforeach; ?>
        </ul>
        <p>
          Самовывоз: Иваново, ул. Степанова, 24, 1 этаж (вход с левой стороны здания).
          Доставка по Ивановской области — привозим сами.
          Телефон <a href="tel:+74932353070">+7 4932 353070</a>, Пн–Пт 11:00–18:00. <span data-hours-exception hidden></span>
        </p>
      </section>
    <?php endif; ?>

    <section class="tovar__comments" id="comments">
      <h2 class="tovar__h2">Комментарии</h2>

      <div id="post-comments">
        <?php if (!$postComments): ?>
          <div class="tovar__empty">
              <p>Пока комментариев нет. Будьте первым.</p>
              <p class="tovar__empty-action"><a class="btn btn--sm tovar__ask" href="#post-comment-form">Написать комментарий</a></p>
            </div>
        <?php else: ?>
          <?php foreach ($postComments as $comment): ?>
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
                  <span><?= e(date('d.m.Y', strtotime((string) $comment['created']))) ?></span>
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
        <p class="tovar__login-note">Вы вошли как <strong><?= e($loggedUser['name'] ?? '') ?></strong></p>
      <?php endif; ?>
      <form class="tovar__form" id="post-comment-form">
        <input type="text" name="hp" class="tovar__hp" tabindex="-1" autocomplete="off" aria-hidden="true">
        <input type="hidden" name="parent" value="0">
        <p class="tovar__reply-to" id="reply-to" hidden>
          Отвечаете на сообщение <strong id="reply-to-name"></strong>
          <button type="button" class="tovar__reply-cancel" id="reply-cancel">Отменить</button>
        </p>
        <?php if ($loggedUser === null): ?>
          <label class="tovar__label"><span>Ваше имя</span><input type="text" name="name" maxlength="60" required></label>
        <?php endif; ?>
          <label class="tovar__label">
          <span>Телефон или почта <em class="tovar__hint">не покажем на сайте — только для ответа</em></span>
          <input type="text" name="contact" maxlength="80" autocomplete="email">
        </label>
          <label class="tovar__label"><span>Комментарий</span><textarea name="text" maxlength="1500" required></textarea></label>
          <p><button class="btn" type="submit">Отправить</button></p>
          <p class="tovar__status" id="post-comment-status" role="status"></p>
        </form>
    </section>

    <script>
    (function () {
      var form = document.getElementById("post-comment-form");
      if (!form) return;
      var status = document.getElementById("post-comment-status");
          // клик по «Будьте первым» — фокус в поле имени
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
          type: "post",
          post: <?= (int) $post['id'] ?>,
          name: fieldValue(form, "name"),
          text: fieldValue(form, "text"),
          contact: fieldValue(form, "contact"),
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
            sentTitle.textContent = "Комментарий отправлен";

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

    <p class="post__back"><a class="link-arrow" href="/blog/">← Все записи</a></p>
  </article>

<?php else: ?>
  <header class="page-head">
    <p class="eyebrow">Блог</p>
    <h1 class="section-title blog__title">Заметки</h1>
    <p class="section-lead">
      О технике, сетях, безопасности и локальном ИИ — без пересказа новостей.
      Что стоит учесть при выборе и где обычно переплачивают.
    </p>
  </header>

  <nav class="blog-topics" aria-label="Темы блога">
    <a class="blog-topic<?= $activeTopic === '' ? ' blog-topic--active' : '' ?>" href="/blog/">Все<span class="blog-topic__count"><?= (int) ($topicCounts['all'] ?? 0) ?></span></a>
    <?php foreach ($topicTitles as $topicKey => $topicTitle): ?>
      <?php if (!empty($topicCounts[$topicKey])): ?>
        <a class="blog-topic<?= $activeTopic === $topicKey ? ' blog-topic--active' : '' ?>" href="/blog/?topic=<?= e($topicKey) ?>"><?= e($topicTitle) ?><span class="blog-topic__count"><?= (int) $topicCounts[$topicKey] ?></span></a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <?php if (!$posts): ?>
    <p class="catalog-empty">
      <?php if ($activeTopic !== ''): ?>
        В этой теме пока нет записей. <a href="/blog/">Показать все</a>.
      <?php else: ?>
        Пока пусто. Первая запись появится здесь.
      <?php endif; ?>
    </p>
  <?php else: ?>
    <?php
      $listVotes = ivuVotesFor('post', array_map(static fn(array $entry): int => (int) ($entry['id'] ?? 0), $posts), ivuVotesUserId($loggedUser));
    ?>
    <div class="posts">
      <?php foreach ($posts as $index => $entry): ?>
        <article class="post-card<?= $index === 0 ? ' post-card--wide' : '' ?>">
          <?php if ((string) $entry['cover'] !== ''): ?>
            <?php $cardCover = $blogWebp((string) $entry['cover'], 'card'); ?>
            <a class="post-card__media" href="/blog/<?= e($entry['slug']) ?>" aria-label="<?= e($entry['title']) ?>">
              <picture>
                <?php if ($cardCover !== ''): ?>
                  <source srcset="<?= e($uploadUrl . $cardCover) ?>" type="image/webp">
                <?php endif; ?>
                <img src="<?= e($uploadUrl . $entry['cover']) ?>" alt="" loading="lazy" width="640" height="360">
              </picture>
            </a>
          <?php endif; ?>
                    <p class="post-card__date">
            <?= e(date('d.m.Y', strtotime((string) $entry['created']))) ?>
            <?php
              $cardVotes = $listVotes[(int) ($entry['id'] ?? 0)] ?? ['likes' => 0, 'dislikes' => 0];
              if ((int) $cardVotes['likes'] + (int) $cardVotes['dislikes'] > 0 && (int) ($entry['id'] ?? 0) > 0) {
                  echo ivuVoteChip($cardVotes, '/blog/' . rawurlencode($entry['slug']) . '#vote');
              }
            ?>
          </p>
          <h3 class="post-card__title">
            <a href="/blog/<?= e($entry['slug']) ?>"><?= e($entry['title']) ?></a>
          </h3>
          <?php if ((string) $entry['excerpt'] !== ''): ?>
            <p class="post-card__excerpt"><?= e($entry['excerpt']) ?></p>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <section class="blog-buy" aria-labelledby="blog-buy-title">
    <h2 class="section-title" id="blog-buy-title">Купить технику в Иваново</h2>
    <p class="section-lead">
      Магазин в центре Иванова: технику можно посмотреть вживую или заказать с доставкой
      по Ивановской области. Цена в Иваново, наличие подтверждаем по телефону.
    </p>
    <ul class="tovar__buy-list">
      <li>Адрес: 153000, г. Иваново, ул. Степанова, 24, литер А, пом. 1002, 1 этаж (вход с левой стороны здания).</li>
      <li>Режим работы: Пн–Пт 11:00–18:00, Сб и Вс — выходные. <span data-hours-exception hidden></span></li>
      <li>Телефон: <a href="tel:+74932353070">+7 4932 353070</a>.</li>
      <li>Доставка по Иванову — в день заказа или на следующий день, по Ивановской области — привозим сами, срок и стоимость уточним.</li>
      <li>Оплата: наличные, карта; для юрлиц — счёт, договор и закрывающие документы, НДС 22 %.</li>
    </ul>
    <p>
      Ассортимент:
      <a href="/kupit/tv/">телевизоры</a>,
      <a href="/kupit/nb/">ноутбуки</a>,
      <a href="/kupit/vac/">пылесосы</a>,
      <a href="/kupit/watch/">часы</a>,
      <a href="/kupit/net/">сеть и Wi-Fi</a>,
      <a href="/kupit/pc/">компьютеры и мониторы</a>,
      <a href="/kupit/acc/">аксессуары</a>.
    </p>
    <p><a class="btn btn--sm" href="/new.html#kupit">Схема проезда и карта</a></p>
  </section>

  <p class="blog__rss"><a href="/blog/rss.xml">RSS-лента блога</a></p>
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
      <p data-hours-exception hidden></p>
    </div>
  </div>
</footer>
<script src="/assets/app.js?v=2026122901" defer></script>
<script src="/assets/hours.js?v=2026122902" defer></script>
<script src="/assets/order.js?v=20261318" defer></script>
<script src="/assets/auth-modal.js?v=2026121801" defer></script>
<script src="/assets/votes.js?v=2026121027" defer></script>
<script src="https://yastatic.net/s3/passport-sdk/autofill/v1/sdk-suggest-with-polyfills-latest.js" defer></script>
</body>
</html>
