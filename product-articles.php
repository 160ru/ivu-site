<?php

declare(strict_types=1);

/**
 * Group published articles by the product links in their text.
 *
 * @param list<int> $itemIds
 * @return array<int, list<array{title: string, excerpt: string, url: string}>>
 */
function productArticles(PDO $pdo, array $itemIds): array
{
    if ($itemIds === [] || !$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'posts'")->fetchColumn()) {
        return [];
    }

    $wanted = array_fill_keys($itemIds, true);
    $result = [];
    $posts = $pdo->query("SELECT slug, title, excerpt, body FROM posts
        WHERE published = 1 AND body LIKE '%/tovar/%'
        ORDER BY created DESC, id DESC");

    foreach ($posts as $post) {
        preg_match_all('~\]\((?:https?://(?:www\.)?ivu\.ru)?/tovar/([1-9][0-9]*)/?(?:[?#][^\s)]*)?\)~i', $post['body'], $links);
        foreach (array_unique($links[1]) as $linkedId) {
            $itemId = (int) $linkedId;
            if (isset($wanted[$itemId])) {
                $result[$itemId][] = [
                    'title' => $post['title'],
                    'excerpt' => trim((string) ($post['excerpt'] ?? '')),
                    'url' => '/blog/' . rawurlencode($post['slug']),
                ];
            }
        }
    }

    return $result;
}
