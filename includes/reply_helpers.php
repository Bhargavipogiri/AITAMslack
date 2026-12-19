<?php
declare(strict_types=1);

function softDeleteReply(PDO $pdo, int $replyId): bool
{
    $replyIds = [$replyId];
    $visited = [$replyId => true];
    $queue = [$replyId];
    $childrenStatement = $pdo->prepare(
        'SELECT id
         FROM answer_replies
         WHERE parent_id = :parent_id
           AND answer_id = (
               SELECT answer_id
               FROM answer_replies
               WHERE id = :reply_id
               LIMIT 1
           )'
    );

    while ($queue !== []) {
        $parentId = array_shift($queue);
        $childrenStatement->execute([
            ':parent_id' => $parentId,
            ':reply_id' => $replyId,
        ]);

        foreach ($childrenStatement->fetchAll(PDO::FETCH_COLUMN) as $childId) {
            $childId = (int)$childId;
            if ($childId > 0 && !isset($visited[$childId])) {
                $visited[$childId] = true;
                $replyIds[] = $childId;
                $queue[] = $childId;
            }
        }
    }

    $placeholders = [];
    $parameters = [];
    foreach ($replyIds as $index => $id) {
        $placeholder = ':reply_id_' . $index;
        $placeholders[] = $placeholder;
        $parameters[$placeholder] = $id;
    }

    $statement = $pdo->prepare(
        'UPDATE answer_replies
         SET deleted_at = COALESCE(deleted_at, NOW()),
             publication_status = \'REJECTED\',
             updated_at = NOW()
         WHERE id IN (' . implode(', ', $placeholders) . ')
           AND deleted_at IS NULL'
    );
    $statement->execute($parameters);

    return $statement->rowCount() > 0;
}
