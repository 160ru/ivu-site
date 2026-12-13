<?php
declare(strict_types=1);

/** Опубликованные вопросы товара с ответами сразу после родительского сообщения. */
function productComments(PDO $pdo, int $itemId): array
{
    $stmt = $pdo->prepare('SELECT id, name, text, created, parent_id, is_staff FROM comments
        WHERE item_id = :id AND approved = 1 ORDER BY created ASC, id ASC LIMIT 100');
    $stmt->execute([':id' => $itemId]);
    $comments = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');

    $roots = [];
    $replies = [];
    foreach ($comments as $id => $comment) {
        $parentId = (int) $comment['parent_id'];
        if ($parentId !== $id && isset($comments[$parentId])) {
            $replies[$parentId][] = $id;
        } else {
            $roots[] = $id;
        }
    }

    $ordered = [];
    $append = static function (int $id) use (&$append, &$ordered, $comments, $replies): void {
        if (isset($ordered[$id])) {
            return;
        }
        $ordered[$id] = $comments[$id];
        foreach ($replies[$id] ?? [] as $replyId) {
            $append($replyId);
        }
    };

    foreach ($roots as $id) {
        $append($id);
    }
    // Сохраняем сообщения из старых данных, даже если их ссылки образуют цикл.
    foreach (array_keys($comments) as $id) {
        $append($id);
    }

    return array_values($ordered);
}
