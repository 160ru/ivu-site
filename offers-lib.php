<?php
/**
 * Предложения цены для барахолки.
 *
 * Таблица item_offers создаётся сама. Публично видно только лучшую сумму
 * и количество предложений — имена и контакты остаются в панели.
 */

declare(strict_types=1);

function ivuOffersDb(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $file = dirname(__DIR__) . '/data/catalog.db';
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $hasTable = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'item_offers'")->fetchColumn();
        if ($hasTable) {
            return $pdo;
        }
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS item_offers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            item_id INTEGER NOT NULL,
            amount INTEGER NOT NULL,
            name TEXT NOT NULL,
            contact TEXT NOT NULL,
            comment TEXT NOT NULL DEFAULT "",
            user_id TEXT NOT NULL DEFAULT "",
            created TEXT NOT NULL,
            ip_hash TEXT NOT NULL DEFAULT "",
            status TEXT NOT NULL DEFAULT "new"
        )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS item_offers_item ON item_offers (item_id, amount DESC)');
        } catch (Throwable $error) {
            // вторую таблицу создаёт параллельный запрос — это не повод падать
        }
    }
    return $pdo;
}

/**
 * Лучшее предложение и их количество для набора товаров.
 *
 * @param int[] $itemIds
 * @return array<int, array{max:int, count:int}>
 */
function ivuOffersFor(array $itemIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
    if ($ids === []) {
        return [];
    }

    $result = [];
    foreach ($ids as $id) {
        $result[$id] = ['max' => 0, 'count' => 0];
    }

    $pdo = ivuOffersDb();
    $in = implode(',', $ids);
    $rows = $pdo->query(
        "SELECT item_id, MAX(amount) AS max_amount, COUNT(*) AS n
         FROM item_offers WHERE item_id IN ($in) GROUP BY item_id"
    )->fetchAll();

    foreach ($rows as $row) {
        $id = (int) $row['item_id'];
        if (isset($result[$id])) {
            $result[$id] = ['max' => (int) $row['max_amount'], 'count' => (int) $row['n']];
        }
    }

    return $result;
}

/** Блок «предложить цену» с уже известной лучшей суммой. */
function ivuOfferBlock(int $itemId, int $price, array $stats, bool $sold): string
{
    if ($sold) {
        return '';
    }

    $h = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $max = (int) ($stats['max'] ?? 0);
    $count = (int) ($stats['count'] ?? 0);

    $summary = $max > 0
        ? '<p class="offer__best">Лучшее предложение: <strong>' . number_format($max, 0, '', ' ') . ' ₽</strong>'
            . ($count > 1 ? ' · предложений: ' . $count : '') . '</p>'
        : '<p class="offer__best offer__best--empty">Пока предложений нет — можно стать первым.</p>';

    $hint = 'Предложите разумную цену — постараемся прислушаться и снизить для вас.';

    return '<section class="offer" id="offer" data-offer-block data-item="' . $itemId . '" data-max="' . $max . '" data-count="' . $count . '">'
        . '<h2 class="offer__title">Предложить цену</h2>'
        . $summary
        . '<p class="offer__hint">' . $h($hint) . '</p>'
        . '<button class="btn btn--ghost" type="button" data-offer-open>Предложить цену</button>'
        . '<form class="offer__form" data-offer-form hidden>'
        . '<p class="offer__row"><label>Ваша цена, ₽<input type="number" name="amount" min="100" step="100" max="100000000" required inputmode="numeric" placeholder="например, ' . ($max > 0 ? $max + 500 : max(1000, (int) round($price * 0.8))) . '"></label></p>'
        . '<p class="offer__row"><label>Имя<input type="text" name="name" maxlength="60" required autocomplete="name"></label></p>'
        . '<p class="offer__row"><label>Телефон или почта<input type="text" name="contact" maxlength="120" required autocomplete="tel"></label></p>'
        . '<p class="offer__row"><label>Комментарий, необязательно<textarea name="comment" rows="2" maxlength="400"></textarea></label></p>'
        . '<p class="offer__hp" aria-hidden="true"><label>Не заполняйте<input type="text" name="hp" tabindex="-1" autocomplete="off"></label></p>'
        . '<div class="offer__actions"><button class="btn" type="submit">Отправить предложение</button>'
        . '<button class="btn btn--ghost" type="button" data-offer-close>Отмена</button></div>'
        . '<p class="offer__status" data-offer-status></p>'
        . '</form>'
        . '</section>';
}
