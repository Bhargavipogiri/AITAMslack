<?php

function synchronizeUserPoints(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare(
        "UPDATE users
         SET points = (
             SELECT COUNT(*) * 10
             FROM answers a
             INNER JOIN questions q
                 ON q.id = a.question_id
                AND q.publication_status = 'APPROVED'
             WHERE a.user_id = users.user_id
               AND a.publication_status = 'APPROVED'
         )
         WHERE users.user_id = :user_id"
    );
    $stmt->execute([':user_id' => $userId]);
}
