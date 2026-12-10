<?php
/**
 * Предложения цены по барахолке: кто, сколько и что написал.
 *
 * Доступ — только после входа в панель (/admin/), используется та же сессия.
 */

declare(strict_types=1);

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);

if (empty($_SESSION['auth'])) {
    header('Location: /admin/', true, 302);
    exit;
}

$base = dirname(__DIR__, 2);
$dbFile = $base . '/data/catalog.db';

$pdo = new PDO('sqlite:' . $dbFile, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$hasTable = (bool) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'item_offers'")->fetchColumn();

$offers = [];
$totals = ['count' => 0, 'max' => 0, 'items' => 0];
if ($hasTable) {
    $totals['count'] = (int) $pdo->query('SELECT COUNT(*) FROM item_offers')->fetchColumn();
    $totals['max'] = (int) $pdo->query('SELECT COALESCE(MAX(amount), 0) FROM item_offers')->fetchColumn();
    $totals['items'] = (int) $pdo->query('SELECT COUNT(DISTINCT item_id) FROM item_offers')->fetchColumn();

    $offers = $pdo->query(
        'SELECT o.*, i.title AS item_title, i.price AS item_price
         FROM item_offers o
         LEFT JOIN items i ON i.id = o.item_id
         ORDER BY o.created DESC
         LIMIT 300'
    )->fetchAll();
}

$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$money = static fn(int $value): string => number_format($value, 0, '', ' ') . ' ₽';
$fmt = static fn(string $date): string => $date !== '' ? date('d.m.Y H:i', strtotime($date)) : '—';
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Предложения цены — панель</title>
<style>
  body { margin: 0; padding: 24px; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1a2233; background: #f4f6fa; }
  h1 { font-size: 22px; margin: 0 0 6px; }
  p.lead { margin: 0 0 18px; color: #56637a; }
  .cards { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 8px; }
  .card { background: #fff; border-radius: 12px; padding: 14px 18px; box-shadow: 0 1px 2px rgba(16,24,40,.06); min-width: 130px; }
  .card b { display: block; font-size: 22px; }
  .card span { color: #56637a; font-size: 13px; }
  table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 2px rgba(16,24,40,.06); }
  th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #eef1f6; vertical-align: top; }
  th { background: #f8fafc; font-size: 13px; color: #56637a; font-weight: 600; }
  tr:last-child td { border-bottom: 0; }
  .amount { font-weight: 700; color: #8a6d3b; white-space: nowrap; }
  a { color: #2f6fd0; }
  .back { display: inline-block; margin-bottom: 16px; font-size: 14px; }
  .empty { background: #fff; padding: 20px; border-radius: 12px; color: #56637a; }
  .small { color: #56637a; font-size: 13px; }
</style>
</head>
<body>
<a class="back" href="/admin/">← В панель</a>
<h1>Предложения цены</h1>
<p class="lead">Барахолка: кто сколько предложил. На сайте видно только лучшую сумму и количество предложений.</p>

<div class="cards">
  <div class="card"><b><?= (int) $totals['count'] ?></b><span>предложений</span></div>
  <div class="card"><b><?= $e($money($totals['max'])) ?></b><span>лучшая сумма</span></div>
  <div class="card"><b><?= (int) $totals['items'] ?></b><span>товаров с предложениями</span></div>
</div>

<?php if (!$hasTable || !$offers): ?>
  <p class="empty">Предложений пока нет.</p>
<?php else: ?>
  <table>
    <thead>
      <tr><th>Когда</th><th>Товар</th><th>Цена</th><th>Предложение</th><th>Кто</th><th>Контакт</th><th>Комментарий</th></tr>
    </thead>
    <tbody>
    <?php foreach ($offers as $offer): ?>
      <tr>
        <td class="small"><?= $e($fmt((string) $offer['created'])) ?></td>
        <td>
          <a href="/tovar/<?= (int) $offer['item_id'] ?>" target="_blank" rel="noopener"><?= $e($offer['item_title'] ?? ('#' . $offer['item_id'])) ?></a>
        </td>
        <td class="small"><?= $e($money((int) $offer['item_price'])) ?></td>
        <td class="amount"><?= $e($money((int) $offer['amount'])) ?></td>
        <td><?= $e($offer['name']) ?></td>
        <td><?= $e($offer['contact']) ?></td>
        <td class="small"><?= $e($offer['comment']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</body>
</html>
