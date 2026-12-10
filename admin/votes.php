<?php
/**
 * Голоса за статьи и товары: кто и что поставил.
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

$hasVotes = (bool) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'votes'")->fetchColumn();

$totals = ['likes' => 0, 'dislikes' => 0, 'users' => 0];
$recent = [];
$top = [];
if ($hasVotes) {
    $totals['likes'] = (int) $pdo->query('SELECT COUNT(*) FROM votes WHERE value = 1')->fetchColumn();
    $totals['dislikes'] = (int) $pdo->query('SELECT COUNT(*) FROM votes WHERE value = -1')->fetchColumn();
    $totals['users'] = (int) $pdo->query('SELECT COUNT(DISTINCT user_id) FROM votes')->fetchColumn();

    $recent = $pdo->query(
        "SELECT v.*,
                CASE v.entity_type
                  WHEN 'post' THEN (SELECT title FROM posts WHERE id = v.entity_id)
                  ELSE (SELECT title FROM items WHERE id = v.entity_id)
                END AS entity_title,
                CASE v.entity_type
                  WHEN 'post' THEN '/blog/' || (SELECT slug FROM posts WHERE id = v.entity_id)
                  ELSE '/tovar/' || v.entity_id
                END AS entity_url
         FROM votes v
         ORDER BY v.updated DESC
         LIMIT 200"
    )->fetchAll();

    $top = $pdo->query(
        "SELECT entity_type, entity_id,
                SUM(CASE WHEN value = 1 THEN 1 ELSE 0 END) AS likes,
                SUM(CASE WHEN value = -1 THEN 1 ELSE 0 END) AS dislikes,
                CASE entity_type
                  WHEN 'post' THEN (SELECT title FROM posts WHERE id = entity_id)
                  ELSE (SELECT title FROM items WHERE id = entity_id)
                END AS entity_title
         FROM votes
         GROUP BY entity_type, entity_id
         ORDER BY likes DESC, dislikes ASC
         LIMIT 40"
    )->fetchAll();
}

$e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$fmt = static fn(string $date): string => $date !== '' ? date('d.m.Y H:i', strtotime($date)) : '—';
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Голоса — панель</title>
<style>
  body { margin: 0; padding: 24px; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1a2233; background: #f4f6fa; }
  h1 { font-size: 22px; margin: 0 0 6px; }
  h2 { font-size: 17px; margin: 28px 0 10px; }
  p.lead { margin: 0 0 18px; color: #56637a; }
  .cards { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 8px; }
  .card { background: #fff; border-radius: 12px; padding: 14px 18px; box-shadow: 0 1px 2px rgba(16,24,40,.06); min-width: 130px; }
  .card b { display: block; font-size: 22px; }
  .card span { color: #56637a; font-size: 13px; }
  table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 2px rgba(16,24,40,.06); }
  th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #eef1f6; vertical-align: top; }
  th { background: #f8fafc; font-size: 13px; color: #56637a; font-weight: 600; }
  tr:last-child td { border-bottom: 0; }
  .up { color: #1d7a43; font-weight: 600; }
  .down { color: #b42318; font-weight: 600; }
  a { color: #2f6fd0; }
  .back { display: inline-block; margin-bottom: 16px; font-size: 14px; }
  .empty { background: #fff; padding: 20px; border-radius: 12px; color: #56637a; }
</style>
</head>
<body>
<a class="back" href="/admin/">← В панель</a>
<h1>Голоса за статьи и товары</h1>
<p class="lead">Видно, кто и что поставил. Голоса принимаются только от вошедших через Яндекс ID.</p>

<div class="cards">
  <div class="card"><b class="up"><?= (int) $totals['likes'] ?></b><span>полезно</span></div>
  <div class="card"><b class="down"><?= (int) $totals['dislikes'] ?></b><span>не полезно</span></div>
  <div class="card"><b><?= (int) $totals['users'] ?></b><span>проголосовавших</span></div>
</div>

<?php if (!$hasVotes): ?>
  <p class="empty">Голосов пока нет: таблица появится после первого голоса.</p>
<?php else: ?>
  <h2>Последние голоса</h2>
  <?php if (!$recent): ?>
    <p class="empty">Пока пусто.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr><th>Когда</th><th>Кто</th><th>Почта</th><th>Что</th><th>Голос</th></tr>
      </thead>
      <tbody>
      <?php foreach ($recent as $vote): ?>
        <tr>
          <td><?= $e($fmt((string) $vote['updated'])) ?></td>
          <td><?= $e($vote['user_name'] !== '' ? $vote['user_name'] : $vote['user_id']) ?></td>
          <td><?= $e($vote['user_email']) ?></td>
          <td>
            <?php if (!empty($vote['entity_url'])): ?>
              <a href="<?= $e($vote['entity_url']) ?>" target="_blank" rel="noopener"><?= $e($vote['entity_title'] ?? ('#' . $vote['entity_id'])) ?></a>
            <?php else: ?>
              <?= $e($vote['entity_type']) ?> #<?= (int) $vote['entity_id'] ?>
            <?php endif; ?>
          </td>
          <td class="<?= (int) $vote['value'] > 0 ? 'up' : 'down' ?>"><?= (int) $vote['value'] > 0 ? 'полезно' : 'не полезно' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <h2>Сводка по объектам</h2>
  <?php if (!$top): ?>
    <p class="empty">Пока пусто.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr><th>Объект</th><th>Полезно</th><th>Не полезно</th></tr>
      </thead>
      <tbody>
      <?php foreach ($top as $row): ?>
        <tr>
          <td>
            <?php if (!empty($row['entity_title'])): ?>
              <?= $e($row['entity_title']) ?>
            <?php else: ?>
              <?= $e($row['entity_type']) ?> #<?= (int) $row['entity_id'] ?>
            <?php endif; ?>
          </td>
          <td class="up"><?= (int) $row['likes'] ?></td>
          <td class="down"><?= (int) $row['dislikes'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
<?php endif; ?>
</body>
</html>
