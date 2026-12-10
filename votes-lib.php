<?php
/**
 * Голоса «полезно / не полезно» для статей и карточек товаров.
 *
 * Таблица votes создаётся сама при первом обращении.
 * Один голос на пользователя и объект: повторное нажатие меняет мнение.
 */

declare(strict_types=1);

function ivuVotesDb(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $file = dirname(__DIR__) . '/data/catalog.db';
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS votes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_type TEXT NOT NULL,
            entity_id INTEGER NOT NULL,
            user_id TEXT NOT NULL,
            user_name TEXT NOT NULL DEFAULT "",
            user_email TEXT NOT NULL DEFAULT "",
            value INTEGER NOT NULL,
            created TEXT NOT NULL,
            updated TEXT NOT NULL,
            ip_hash TEXT NOT NULL DEFAULT ""
        )');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS votes_entity_user ON votes (entity_type, entity_id, user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS votes_entity ON votes (entity_type, entity_id)');
    }
    return $pdo;
}

/** Стабильный идентификатор пользователя: Яндекс ID, иначе почта, иначе логин. */
function ivuVotesUserId(?array $user): string
{
    if (!$user) {
        return '';
    }
    foreach (['id', 'email', 'login'] as $key) {
        $value = trim((string) ($user[$key] ?? ''));
        if ($value !== '') {
            return mb_strtolower($value, 'UTF-8');
        }
    }
    return '';
}

/**
 * Счётчики для набора объектов.
 *
 * @param string $type post|item
 * @param int[]  $ids
 * @return array<int, array{likes:int, dislikes:int, my:int}>
 */
function ivuVotesFor(string $type, array $ids, string $userId = ''): array
{
    $type = $type === 'item' ? 'item' : 'post';
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if ($ids === []) {
        return [];
    }

    $result = [];
    foreach ($ids as $id) {
        $result[$id] = ['likes' => 0, 'dislikes' => 0, 'my' => 0];
    }

    $pdo = ivuVotesDb();
    $in = implode(',', $ids);
    $rows = $pdo->query(
        'SELECT entity_id, value, COUNT(*) AS n FROM votes
         WHERE entity_type = ' . $pdo->quote($type) . " AND entity_id IN ($in)
         GROUP BY entity_id, value"
    )->fetchAll();

    foreach ($rows as $row) {
        $id = (int) $row['entity_id'];
        if (!isset($result[$id])) {
            continue;
        }
        if ((int) $row['value'] > 0) {
            $result[$id]['likes'] = (int) $row['n'];
        } else {
            $result[$id]['dislikes'] = (int) $row['n'];
        }
    }

    if ($userId !== '') {
        $mine = $pdo->prepare(
            'SELECT entity_id, value FROM votes
             WHERE entity_type = :t AND user_id = :u AND entity_id IN (' . $in . ')'
        );
        $mine->execute([':t' => $type, ':u' => $userId]);
        foreach ($mine as $row) {
            $id = (int) $row['entity_id'];
            if (isset($result[$id])) {
                $result[$id]['my'] = (int) $row['value'];
            }
        }
    }

    return $result;
}

/** HTML-блок голосования с готовыми счётчиками (работает и без JS). */
function ivuVoteBlock(string $type, int $id, string $question, array $counts, ?array $user): string
{
    $type = $type === 'item' ? 'item' : 'post';
    $likes = (int) ($counts['likes'] ?? 0);
    $dislikes = (int) ($counts['dislikes'] ?? 0);
    $my = (int) ($counts['my'] ?? 0);
    $auth = ivuVotesUserId($user) !== '' ? '1' : '0';
    $h = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

    if ($auth !== '1') {
        $hint = 'Оценить можно после входа через Яндекс ID.';
    } elseif ($my === 1) {
        $hint = 'Спасибо, отметили. Передумаете — нажмите ещё раз.';
    } elseif ($my === -1) {
        $hint = 'Спасибо за оценку. Передумаете — нажмите ещё раз.';
    } else {
        $hint = 'Один клик — и голос сохранится в вашем профиле.';
    }

    $likeLabel = $type === 'item' ? 'Нравится' : 'Полезно';
    $dislikeLabel = $type === 'item' ? 'Не нравится' : 'Не полезно';

    return '<section class="vote" id="vote" data-vote-block data-type="' . $type . '" data-id="' . $id . '"'
        . ' data-auth="' . $auth . '" data-likes="' . $likes . '" data-dislikes="' . $dislikes . '" data-my="' . $my . '">'
        . '<p class="vote__question">' . $h($question) . '</p>'
        . '<div class="vote__buttons">'
        . '<button class="vote__btn' . ($my === 1 ? ' vote__btn--on' : '') . '" type="button" data-vote-btn="1" aria-pressed="' . ($my === 1 ? 'true' : 'false') . '">'
        . '<span class="vote__icon" aria-hidden="true">👍</span><span class="vote__label">' . $h($likeLabel) . '</span>'
        . '<span class="vote__count" data-vote-count="1">' . $likes . '</span></button>'
        . '<button class="vote__btn' . ($my === -1 ? ' vote__btn--on' : '') . '" type="button" data-vote-btn="-1" aria-pressed="' . ($my === -1 ? 'true' : 'false') . '">'
        . '<span class="vote__icon" aria-hidden="true">👎</span><span class="vote__label">' . $h($dislikeLabel) . '</span>'
        . '<span class="vote__count" data-vote-count="-1">' . $dislikes . '</span></button>'
        . '</div>'
        . '<p class="vote__hint" data-vote-hint>' . $h($hint) . '</p>'
        . '</section>';
}

/** Компактный счётчик для шапки статьи или карточки товара. */
function ivuVoteChip(string $type, int $id, array $counts): string
{
    $likes = (int) ($counts['likes'] ?? 0);
    $dislikes = (int) ($counts['dislikes'] ?? 0);
    $total = $likes + $dislikes;

    if ($total === 0) {
        return '<a class="vote-chip vote-chip--empty" href="#vote">Оценить</a>';
    }

    return '<a class="vote-chip" href="#vote" aria-label="Оценки: полезно ' . $likes . ', не полезно ' . $dislikes . '">'
        . '<span class="vote-chip__up">👍 ' . $likes . '</span>'
        . '<span class="vote-chip__down">👎 ' . $dislikes . '</span>'
        . '</a>';
}
