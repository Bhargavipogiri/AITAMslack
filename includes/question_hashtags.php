<?php
declare(strict_types=1);

function ensureQuestionHashtagsSchema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS question_hashtags (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            question_id INTEGER NOT NULL,
            hashtag TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (question_id, hashtag),
            FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_question_hashtags_hashtag
         ON question_hashtags(hashtag)'
    );
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_question_hashtags_question
         ON question_hashtags(question_id)'
    );
}

function normalizeQuestionHashtag(string $value): string
{
    $value = trim($value);
    $value = ltrim($value, '#');
    if (function_exists('mb_strtolower')) {
        $value = mb_strtolower($value, 'UTF-8');
    } else {
        $value = strtolower($value);
    }
    $value = preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
    if ($value === '') {
        return '';
    }
    if ($value === 'aitam') {
        return '#AITAM';
    }
    if (function_exists('mb_substr')) {
        $value = mb_substr($value, 0, 28, 'UTF-8');
    } else {
        $value = substr($value, 0, 28);
    }
    return '#' . (function_exists('mb_convert_case')
        ? mb_convert_case($value, MB_CASE_TITLE, 'UTF-8')
        : ucfirst($value));
}

function generateQuestionHashtags(string $title, string $description, string $category): array
{
    $tags = ['#AITAM'];
    $normalizedCategory = strtolower(trim($category));
    $text = strtolower(trim($title . ' ' . $description));

    $rules = [
        '#CollegeEvents' => ['event', 'events', 'festival', 'fest', 'program'],
        '#CampusLife' => ['campus', 'hostel', 'facility', 'facilities', 'student', 'club', 'activities'],
        '#StudentActivities' => ['event', 'events', 'festival', 'activities', 'club', 'extracurricular'],
        '#HostelFacilities' => ['hostel', 'accommodation', 'mess', 'boarding'],
        '#StudentFacilities' => ['facility', 'facilities', 'hostel', 'library', 'transport'],
        '#Placements' => ['placement', 'placements', 'campus placement', 'recruitment'],
        '#CareerOpportunities' => ['career', 'job', 'jobs', 'internship', 'opportunities'],
        '#CampusPlacements' => ['placement', 'placements', 'campus'],
        '#Admissions' => ['admission', 'entrance', 'application', 'seat', 'cutoff'],
        '#Academics' => ['faculty', 'course', 'courses', 'exam', 'semester', 'syllabus', 'department'],
        '#Faculty' => ['faculty', 'professor', 'teacher', 'lecturer'],
        '#Courses' => ['course', 'courses', 'curriculum', 'branch', 'department'],
        '#Principal' => ['principal'],
        '#Exams' => ['exam', 'examination', 'semester', 'hall ticket'],
    ];

    foreach ($rules as $tag => $keywords) {
        foreach ($keywords as $keyword) {
            if (str_contains($text, $keyword) || str_contains($normalizedCategory, strtolower($keyword))) {
                $tags[] = $tag;
                break;
            }
        }
    }

    $tags = array_values(array_unique(array_filter($tags)));
    return array_slice($tags, 0, 5);
}

function storeQuestionHashtags(PDO $pdo, int $questionId, array $hashtags): void
{
    ensureQuestionHashtagsSchema($pdo);
    $insert = $pdo->prepare(
        'INSERT OR IGNORE INTO question_hashtags (question_id, hashtag)
         VALUES (:question_id, :hashtag)'
    );
    foreach ($hashtags as $hashtag) {
        $normalized = normalizeQuestionHashtag((string)$hashtag);
        if ($normalized !== '') {
            $insert->execute([
                ':question_id' => $questionId,
                ':hashtag' => $normalized,
            ]);
        }
    }
}

function generateAndStoreQuestionHashtags(
    PDO $pdo,
    int $questionId,
    string $title,
    string $description,
    string $category
): array {
    $hashtags = generateQuestionHashtags($title, $description, $category);
    storeQuestionHashtags($pdo, $questionId, $hashtags);
    return $hashtags;
}

function ensureExistingQuestionHashtags(PDO $pdo): void
{
    ensureQuestionHashtagsSchema($pdo);
    $statement = $pdo->query(
        "SELECT q.id, q.question_title, q.question_description, q.category
         FROM questions q
         LEFT JOIN question_hashtags qh ON qh.question_id = q.id
         WHERE q.publication_status = 'APPROVED'
         GROUP BY q.id
         HAVING COUNT(qh.id) = 0
         LIMIT 500"
    );
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $question) {
        generateAndStoreQuestionHashtags(
            $pdo,
            (int)$question['id'],
            (string)$question['question_title'],
            (string)$question['question_description'],
            (string)$question['category']
        );
    }
}

function getQuestionHashtags(PDO $pdo, int $questionId): array
{
    ensureQuestionHashtagsSchema($pdo);
    $statement = $pdo->prepare(
        'SELECT hashtag
         FROM question_hashtags
         WHERE question_id = :question_id
         ORDER BY id'
    );
    $statement->execute([':question_id' => $questionId]);
    $hashtags = [];
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $hashtag) {
        $normalized = normalizeQuestionHashtag((string)$hashtag);
        if ($normalized !== '') {
            $hashtags[] = $normalized;
        }
    }
    return $hashtags;
}
