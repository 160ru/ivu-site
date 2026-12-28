<?php
/**
 * Публичный API каталога: отдаёт товары JSON-ом.
 *
 * GET catalog-api.php?cat=new|used&page=1&per=24&q=поиск&stock=1
 *
 * Данные лежат в SQLite рядом с сайтом, вне public_html:
 *   /home/<логин>/<домен>/data/catalog.db
 * Фотографии — в public_html/uploads/products/
 */

declare(strict_types=1);

require_once __DIR__ . '/product-articles.php';
require_once __DIR__ . '/votes-lib.php';
require_once __DIR__ . '/offers-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = dirname(__DIR__);
$dbFile = $base . '/data/catalog.db';

if (!is_file($dbFile)) {
    echo json_encode(['total' => 0, 'items' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$cat = isset($_GET['cat']) && $_GET['cat'] === 'used' ? 'used' : 'new';
$per = isset($_GET['per']) ? (int) $_GET['per'] : 24;
$per = max(1, min(60, $per));
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
$q = mb_substr($q, 0, 80);
$priceMin = isset($_GET['price_min']) ? max(0, (int) $_GET['price_min']) : 0;
$priceMax = isset($_GET['price_max']) ? max(0, (int) $_GET['price_max']) : 0;
$stock = isset($_GET['stock']) && $_GET['stock'] === '1';
$sort = (string) ($_GET['sort'] ?? 'new');

try {
    $pdo = new PDO('sqlite:' . $dbFile, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $where = 'category = :cat';
    $params = [':cat' => $cat];

    if ($q !== '') {
        // ищем по заранее приведённому к нижнему регистру тексту:
        // SQLite не умеет сравнивать кириллицу без учёта регистра
        $where .= ' AND search_text LIKE :q';
        $params[':q'] = '%' . mb_strtolower($q, 'UTF-8') . '%';
    }
    if ($priceMin > 0) {
        $where .= ' AND price >= :pmin';
        $params[':pmin'] = $priceMin;
    }
    if ($priceMax > 0) {
        $where .= ' AND price > 0 AND price <= :pmax';
        $params[':pmax'] = $priceMax;
    }
    if ($stock) {
        $where .= ' AND sold = 0';
    }

    $order = 'sold ASC, created DESC';
    if ($sort === 'price_asc') {
        $order = 'sold ASC, CASE WHEN price > 0 THEN price ELSE 999999999 END ASC, created DESC';
    } elseif ($sort === 'price_desc') {
        $order = 'sold ASC, price DESC, created DESC';
    }

    // Разделы по типу товара: определяем по названию, считаем в PHP —
    // SQLite не умеет регистронезависимый поиск по кириллице.
    $groupLabels = [
        'tv' => 'Телевизоры',
        'nb' => 'Ноутбуки',
        'vac' => 'Пылесосы',
        'watch' => 'Часы',
        'net' => 'Сеть',
        'pc' => 'Компьютеры',
        'acc' => 'Аксессуары',
    ];
    $groupRules = [
        'tv' => ['телевизор'],
        'nb' => ['ноутбук'],
        'vac' => ['пылесос'],
        'watch' => ['часы', 'браслет', 'band'],
        'net' => ['роутер', 'коммутатор', 'wi-fi', 'wifi', 'tp-link', 'netcraze', 'mesh'],
        'pc' => ['компьютер', 'mac mini', 'системный блок', 'моноблок', 'aio', 'монитор'],
    ];
    $groupOf = static function (string $title) use ($groupRules): string {
        $hay = mb_strtolower($title, 'UTF-8');
        foreach ($groupRules as $key => $words) {
            foreach ($words as $word) {
                if (mb_strpos($hay, $word) !== false) {
                    return $key;
                }
            }
        }
        return 'acc';
    };

    $allStmt = $pdo->prepare('SELECT id, title, price, condition, shown_date, description, teaser, avito, sold
            FROM items WHERE ' . $where . '
            ORDER BY ' . $order);
    $allStmt->execute($params);
    $allRows = $allStmt->fetchAll();
    if ($stock) {
        // SQLite lower() не приводит кириллицу к нижнему регистру.
        // Фильтруем до подсчёта разделов и разбиения на страницы.
        $allRows = array_filter($allRows, static fn(array $row): bool =>
            mb_strtolower(trim((string) $row['shown_date']), 'UTF-8') === 'в наличии'
        );
    }

    $byGroup = [];
    foreach ($allRows as $row) {
        $key = $groupOf((string) $row['title']);
        $byGroup[$key] = ($byGroup[$key] ?? 0) + 1;
    }
    $groups = [];
    foreach ($groupLabels as $key => $label) {
        if (!empty($byGroup[$key])) {
            $groups[] = ['key' => $key, 'label' => $label, 'count' => $byGroup[$key]];
        }
    }

    $group = mb_strtolower(trim((string) ($_GET['group'] ?? '')), 'UTF-8');
    if (!isset($groupLabels[$group]) || (!$stock && empty($byGroup[$group]))) {
        $group = '';
    }
    if ($group !== '') {
        $allRows = array_values(array_filter(
            $allRows,
            static fn(array $row): bool => $groupOf((string) $row['title']) === $group
        ));
    }

    $total = count($allRows);
    $rows = array_slice($allRows, ($page - 1) * $per, $per);

    $photosByItem = [];
    $commentCounts = [];
    $votesByItem = [];
    $offersByItem = [];
    $articlesByItem = productArticles($pdo, array_map('intval', array_column($rows, 'id')));
    if ($rows !== []) {
        $ids = array_column($rows, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $photoStmt = $pdo->prepare(
            "SELECT item_id, file FROM photos WHERE item_id IN ($placeholders) ORDER BY item_id, ord, id"
        );
        $photoStmt->execute($ids);
        foreach ($photoStmt as $photo) {
            $photosByItem[$photo['item_id']][] = $photo['file'];
        }

        $commentStmt = $pdo->prepare(
            "SELECT item_id, SUM(approved = 1) AS published, SUM(approved = 0) AS pending
            FROM comments WHERE item_id IN ($placeholders) GROUP BY item_id"
        );
        $commentStmt->execute($ids);
        $votesByItem = ivuVotesFor('item', array_map('intval', $ids));
        $offersByItem = ivuOffersFor(array_map('intval', $ids));
        foreach ($commentStmt as $counts) {
            $commentCounts[$counts['item_id']] = $counts;
        }
    }

    $items = [];
    foreach ($rows as $row) {
        $items[] = [
            'id' => (int) $row['id'],
            'title' => $row['title'],
            'price' => (int) $row['price'],
            'condition' => $row['condition'],
            'date' => $row['shown_date'],
            'desc' => trim((string) ($row['teaser'] ?? '')) !== '' ? (string) $row['teaser'] : (static function (string $text): string {
                $text = trim((string) preg_replace('/\s+/u', ' ', $text));
                if (mb_strlen($text) <= 105) {
                    return $text;
                }
                $cut = mb_substr($text, 0, 105);
                // сначала пробуем закончить на предложении
                $dot = mb_strrpos($cut, '. ');
                if ($dot !== false && $dot > 50) {
                    return mb_substr($cut, 0, $dot + 1);
                }
                $space = mb_strrpos($cut, ' ');
                if ($space !== false && $space > 80) {
                    $cut = mb_substr($cut, 0, $space);
                }
                return rtrim($cut, ' ,.;:—–-') . '…';
            })($row['description']),
            'avito' => $row['avito'],
            'sold' => (bool) $row['sold'],
            'photos' => $photosByItem[$row['id']] ?? [],
            'articles' => $articlesByItem[$row['id']] ?? [],
            'comments' => (int) ($commentCounts[$row['id']]['published'] ?? 0),
            'pending_comments' => (int) ($commentCounts[$row['id']]['pending'] ?? 0),
            'likes' => (int) ($votesByItem[$row['id']]['likes'] ?? 0),
            'dislikes' => (int) ($votesByItem[$row['id']]['dislikes'] ?? 0),
            'best_offer' => (int) ($offersByItem[$row['id']]['max'] ?? 0),
            'offers_count' => (int) ($offersByItem[$row['id']]['count'] ?? 0),
        ];
    }

    echo json_encode([
        'total' => $total,
        'page' => $page,
        'per' => $per,
        'pages' => (int) ceil($total / max(1, $per)),
        'group' => $group,
        'groups' => $groups,
        'items' => $items,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'catalog unavailable'], JSON_UNESCAPED_UNICODE);
}
