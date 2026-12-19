<?php
declare(strict_types=1);

require_once __DIR__ . '/knowledge_base.php';

function collegeKnowledgeSourceDefinitions(): array
{
    $sources = [];
    $knowledgeDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'knowledge';

    foreach (collegeKnowledgeBaseFiles() as $category => $filename) {
        $path = $knowledgeDirectory . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path) || !is_readable($path)) {
            error_log('AITAM source list unavailable: ' . $filename);
            continue;
        }

        $content = file_get_contents($path);
        if (!is_string($content)) {
            error_log('Unable to read AITAM source list: ' . $filename);
            continue;
        }

        preg_match_all('~https://[^\s<>"\']+~i', $content, $matches);
        foreach ($matches[0] ?? [] as $sourceUrl) {
            $sourceUrl = rtrim($sourceUrl, '.,);]');
            $parts = parse_url($sourceUrl);
            $host = strtolower((string)($parts['host'] ?? ''));

            if (
                ($parts['scheme'] ?? '') !== 'https' ||
                $host !== 'adityatekkali.edu.in' &&
                    !str_ends_with($host, '.adityatekkali.edu.in') ||
                isset($parts['user']) ||
                isset($parts['pass']) ||
                isset($parts['port'])
            ) {
                continue;
            }
            if ($host === 'www.adityatekkali.edu.in') {
                $sourceUrl = preg_replace(
                    '~^https://www\.adityatekkali\.edu\.in~i',
                    'https://adityatekkali.edu.in',
                    $sourceUrl
                ) ?? $sourceUrl;
            }

            $key = $category . ':' . $sourceUrl;
            $sources[$key] = [
                'category' => $category,
                'url' => $sourceUrl,
            ];
        }
    }

    return array_values($sources);
}

function collegeKnowledgeBaseOfficialUrls(string $category): array
{
    $categoryCode = collegeKnowledgeBaseCategory($category);
    if ($categoryCode === null) {
        return [];
    }

    $filename = collegeKnowledgeBaseFiles()[$categoryCode] ?? null;
    if (!is_string($filename)) {
        return [];
    }

    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'knowledge' .
        DIRECTORY_SEPARATOR . $filename;
    $content = is_readable($path) ? file_get_contents($path) : false;
    if (!is_string($content)) {
        return [];
    }

    preg_match_all('~https://[^\s<>"\']+~i', $content, $matches);
    $urls = [];
    foreach ($matches[0] ?? [] as $url) {
        $url = rtrim($url, '.,);]');
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        if (
            ($parts['scheme'] ?? '') === 'https' &&
            (
                $host === 'adityatekkali.edu.in' ||
                str_ends_with($host, '.adityatekkali.edu.in')
            ) &&
            !isset($parts['user']) &&
            !isset($parts['pass']) &&
            !isset($parts['port'])
        ) {
            $urls[] = $url;
        }
    }

    return array_values(array_unique($urls));
}

function collegeKnowledgeTextChunks(string $text, int $maximumLength = 1400): array
{
    $text = preg_replace('/[ \t]+/u', ' ', trim($text)) ?? trim($text);
    $paragraphs = preg_split('/\R{2,}/u', $text) ?: [];
    $chunks = [];
    $current = '';

    foreach ($paragraphs as $paragraph) {
        $paragraph = trim(preg_replace('/\s+/u', ' ', $paragraph) ?? $paragraph);
        if ($paragraph === '') {
            continue;
        }

        $paragraphLength = function_exists('mb_strlen')
            ? mb_strlen($paragraph, 'UTF-8')
            : strlen($paragraph);

        if ($paragraphLength > $maximumLength) {
            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }
            if (function_exists('mb_str_split')) {
                $parts = mb_str_split($paragraph, $maximumLength, 'UTF-8');
            } else {
                $parts = str_split($paragraph, $maximumLength);
            }
            foreach ($parts as $part) {
                $chunks[] = trim($part);
            }
            continue;
        }

        $currentLength = function_exists('mb_strlen')
            ? mb_strlen($current, 'UTF-8')
            : strlen($current);
        if ($current !== '' && $currentLength + $paragraphLength + 1 > $maximumLength) {
            $chunks[] = $current;
            $current = '';
        }
        $current = $current === '' ? $paragraph : $current . "\n" . $paragraph;
    }

    if ($current !== '') {
        $chunks[] = $current;
    }

    return $chunks;
}

function collegeKnowledgeSearchTerms(string $text): array
{
    $normalizedText = function_exists('mb_strtolower')
        ? mb_strtolower($text, 'UTF-8')
        : strtolower($text);
    preg_match_all('/[\p{L}\p{N}]{3,}/u', $normalizedText, $matches);
    $stopWords = [
        'the', 'and', 'for', 'with', 'from', 'that', 'this', 'what', 'who',
        'how', 'are', 'was', 'were', 'have', 'has', 'does', 'did', 'can',
        'could', 'would', 'should', 'about', 'tell', 'please', 'AITAM',
        'department', 'departments', 'college', 'institute', 'official',
        'information', 'campus',
    ];
    $stopWords = array_map(
        static fn(string $word): string => function_exists('mb_strtolower')
            ? mb_strtolower($word, 'UTF-8')
            : strtolower($word),
        $stopWords
    );
    $terms = array_values(array_unique(array_filter(
        $matches[0] ?? [],
        static fn(string $term): bool => !in_array($term, $stopWords, true)
    )));

    return array_slice($terms, 0, 40);
}

function retrieveCollegeKnowledgeFileEvidence(
    string $category,
    string $query,
    int $limit = 5
): array {
    $categoryCode = collegeKnowledgeBaseCategory($category);
    if ($categoryCode === null) {
        return ['ok' => false, 'api_status' => 'invalid_category', 'evidence' => []];
    }

    $knowledgeBase = loadCollegeKnowledgeBase();
    $content = collegeKnowledgeBaseText($knowledgeBase, $categoryCode);
    if ($content === null) {
        return [
            'ok' => false,
            'api_status' => $knowledgeBase['api_status'] ?? 'knowledge_base_unavailable',
            'evidence' => [],
        ];
    }

    $terms = collegeKnowledgeSearchTerms($query);
    if ($terms === []) {
        return ['ok' => true, 'api_status' => 'ok', 'evidence' => []];
    }

    $chunks = collegeKnowledgeTextChunks($content, 1200);
    $ranked = [];
    foreach ($chunks as $index => $chunk) {
        $normalizedChunk = function_exists('mb_strtolower')
            ? mb_strtolower($chunk, 'UTF-8')
            : strtolower($chunk);
        $score = 0.0;
        foreach ($terms as $term) {
            $frequency = substr_count($normalizedChunk, $term);
            if ($frequency > 0) {
                $score += min($frequency, 3) * (1 + log(1 + strlen($term)));
            }
        }

        if ($score < 1) {
            continue;
        }

        $ranked[] = [
            'source_url' => '',
            'page_title' => strtoupper(str_replace('_', ' ', $categoryCode)),
            'source_type' => 'knowledge_file',
            'retrieved_at' => null,
            'last_modified' => null,
            'chunk_text' => $chunk,
            'score' => $score,
            'chunk_index' => $index,
        ];
    }

    usort(
        $ranked,
        static function (array $left, array $right): int {
            $scoreComparison = $right['score'] <=> $left['score'];
            return $scoreComparison !== 0
                ? $scoreComparison
                : $left['chunk_index'] <=> $right['chunk_index'];
        }
    );

    return [
        'ok' => true,
        'api_status' => 'ok',
        'evidence' => array_slice($ranked, 0, max(1, min($limit, 10))),
    ];
}

function retrieveCollegeKnowledgeAllFilesEvidence(
    string $query,
    int $limit = 8
): array {
    $ranked = [];
    foreach (collegeKnowledgeBaseFiles() as $category => $filename) {
        $result = retrieveCollegeKnowledgeFileEvidence(
            $category,
            $query,
            max(2, min(4, $limit))
        );
        foreach (($result['evidence'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item['category_hint'] = $category;
            $ranked[] = $item;
        }
    }

    usort(
        $ranked,
        static function (array $left, array $right): int {
            $scoreComparison = (float)($right['score'] ?? 0) <=> (float)($left['score'] ?? 0);
            return $scoreComparison !== 0
                ? $scoreComparison
                : strcmp(
                    (string)($left['category_hint'] ?? ''),
                    (string)($right['category_hint'] ?? '')
                );
        }
    );

    return [
        'ok' => true,
        'api_status' => 'ok',
        'evidence' => array_slice($ranked, 0, max(1, min($limit, 12))),
    ];
}

function retrieveCollegeKnowledgeEvidence(
    PDO $pdo,
    string $category,
    string $query,
    int $limit = 5
): array {
    $fileResult = retrieveCollegeKnowledgeFileEvidence(
        $category,
        $query,
        min(3, max(1, $limit))
    );
    $fileEvidence = is_array($fileResult['evidence'] ?? null)
        ? $fileResult['evidence']
        : [];
    $categoryCode = collegeKnowledgeBaseCategory($category);
    if ($categoryCode === null) {
        return ['ok' => false, 'api_status' => 'invalid_category', 'evidence' => []];
    }

    $terms = collegeKnowledgeSearchTerms($query);
    if ($terms === []) {
        return ['ok' => true, 'api_status' => 'ok', 'evidence' => $fileEvidence];
    }

    $categoryValue = $categoryCode === 'CAMPUS_LIFE'
        ? 'Campus Life'
        : ucfirst(strtolower($categoryCode));

    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $ftsTerms = array_slice($terms, 0, 40);
            $ftsQuery = implode(' OR ', array_map(
                static fn(string $term): string =>
                    '"' . str_replace('"', '""', $term) . '"',
                $ftsTerms
            ));
            $usedFullTextIndex = false;
            if ($ftsQuery !== '') {
                try {
                    $statement = $pdo->prepare(
                        'SELECT
                            d.category,
                            d.source_url,
                            d.page_title,
                            d.source_type,
                            d.retrieved_at,
                            d.last_modified,
                            c.chunk_text,
                            1 AS fulltext_score
                         FROM college_source_chunks_fts f
                         INNER JOIN college_source_chunks c ON c.id = f.rowid
                         INNER JOIN college_source_documents d ON d.id = c.document_id
                         WHERE college_source_chunks_fts MATCH :fts_query
                           AND d.category = :category
                           AND d.status = \'AVAILABLE\'
                         LIMIT 200'
                    );
                    $statement->execute([
                        ':fts_query' => $ftsQuery,
                        ':category' => $categoryValue,
                    ]);
                    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                    $usedFullTextIndex = true;
                } catch (PDOException) {
                    $usedFullTextIndex = false;
                }
            }

            if (!$usedFullTextIndex) {
                $conditions = [];
                $scores = [];
                $parameters = [':category' => $categoryValue];

                foreach ($terms as $index => $term) {
                    $placeholder = ':search_' . $index;
                    $conditions[] = "instr(lower(c.chunk_text), lower({$placeholder})) > 0";
                    $scores[] = "CASE WHEN instr(lower(c.chunk_text), lower({$placeholder})) > 0
                        THEN 1 ELSE 0 END";
                    $parameters[$placeholder] = $term;
                }

                $statement = $pdo->prepare(
                    'SELECT
                        d.category,
                        d.source_url,
                        d.page_title,
                        d.source_type,
                        d.retrieved_at,
                        d.last_modified,
                        c.chunk_text,
                        (' . implode(' + ', $scores) . ') AS fulltext_score
                     FROM college_source_documents d
                     INNER JOIN college_source_chunks c
                        ON c.document_id = d.id
                     WHERE d.category = :category
                       AND d.status = \'AVAILABLE\'
                       AND (' . implode(' OR ', $conditions) . ')
                     ORDER BY fulltext_score DESC, d.retrieved_at DESC
                     LIMIT 200'
                );
                $statement->execute($parameters);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            }
        } else {
            $statement = $pdo->prepare(
                'SELECT
                    d.source_url,
                    d.page_title,
                    d.source_type,
                    d.retrieved_at,
                    d.last_modified,
                    c.chunk_text,
                    MATCH(c.chunk_text) AGAINST (:search_score IN BOOLEAN MODE)
                        AS fulltext_score
                 FROM college_source_documents d
                 INNER JOIN college_source_chunks c
                    ON c.document_id = d.id
                 WHERE d.category = :category
                   AND d.status = \'AVAILABLE\'
                   AND MATCH(c.chunk_text) AGAINST (:search_match IN BOOLEAN MODE)
                 ORDER BY fulltext_score DESC, d.retrieved_at DESC
                 LIMIT 200'
            );
            $statement->execute([
                ':search_score' => implode(' ', $terms),
                ':search_match' => implode(' ', $terms),
                ':category' => $categoryValue,
            ]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $exception) {
        error_log('AITAM source retrieval failed: ' . $exception->getMessage());
        $fallback = retrieveCollegeKnowledgeFileEvidence($category, $query, $limit);
        return [
            'ok' => !empty($fallback['ok']),
            'api_status' => !empty($fallback['ok']) ? 'ok' : 'source_index_unavailable',
            'evidence' => is_array($fallback['evidence'] ?? null)
                ? $fallback['evidence']
                : [],
        ];
    }

    $documentFrequency = array_fill_keys($terms, 0);
    foreach ($rows as $row) {
        $text = function_exists('mb_strtolower')
            ? mb_strtolower((string)($row['chunk_text'] ?? ''), 'UTF-8')
            : strtolower((string)($row['chunk_text'] ?? ''));
        foreach ($terms as $term) {
            if (str_contains($text, $term)) {
                $documentFrequency[$term]++;
            }
        }
    }

    $ranked = [];
    foreach ($rows as $row) {
        $text = (string)($row['chunk_text'] ?? '');
        $normalizedText = function_exists('mb_strtolower')
            ? mb_strtolower($text, 'UTF-8')
            : strtolower($text);
        $score = 0;
        foreach ($terms as $term) {
            $frequency = substr_count($normalizedText, $term);
            if ($frequency > 0) {
                $inverseFrequency = log(
                    (count($rows) + 1) / ($documentFrequency[$term] + 1)
                ) + 1;
                $score += $inverseFrequency * min($frequency, 3);
            }
        }
        $matchedTerms = 0;
        foreach ($terms as $term) {
            if (str_contains($normalizedText, $term)) {
                $matchedTerms++;
            }
        }
        if (count($terms) > 1 && $matchedTerms === count($terms)) {
            $score += 4;
        }
        if (
            preg_match('/\b(?:designation|name of the employee|institute head details)\b/i', $text)
        ) {
            $score += 6;
        }
        $title = function_exists('mb_strtolower')
            ? mb_strtolower((string)($row['page_title'] ?? ''), 'UTF-8')
            : strtolower((string)($row['page_title'] ?? ''));
        foreach ($terms as $term) {
            if (str_contains($title, $term)) {
                $score += 1.5;
            }
        }
        if ($score < 1) {
            continue;
        }

        $row['score'] = $score;
        $ranked[] = $row;
    }

    usort(
        $ranked,
        static function (array $left, array $right): int {
            $scoreComparison = $right['score'] <=> $left['score'];
            return $scoreComparison !== 0
                ? $scoreComparison
                : strcmp(
                    (string)$left['source_url'],
                    (string)$right['source_url']
                );
        }
    );

    $evidence = [];
    $seenChunks = [];
    $documentChunkCounts = [];
    foreach ($fileEvidence as $item) {
        $chunkKey = hash(
            'sha256',
            (string)($item['page_title'] ?? '') . "\n" .
                (string)($item['chunk_text'] ?? '')
        );
        $seenChunks[$chunkKey] = true;
        $evidence[] = $item;
        if (count($evidence) >= max(1, min($limit, 10))) {
            break;
        }
    }
    foreach ($ranked as $row) {
        if (count($evidence) >= max(1, min($limit, 10))) {
            break;
        }

        $parts = parse_url((string)$row['source_url']);
        $host = strtolower((string)($parts['host'] ?? ''));
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        $canonicalUrl = 'https://' . $host .
            (string)($parts['path'] ?? '/') .
            (isset($parts['query']) ? '?' . $parts['query'] : '');
        $chunkKey = hash(
            'sha256',
            $canonicalUrl . "\n" . (string)$row['chunk_text']
        );
        if (isset($seenChunks[$chunkKey])) {
            continue;
        }
        if (($documentChunkCounts[$canonicalUrl] ?? 0) >= 2) {
            continue;
        }
        $seenChunks[$chunkKey] = true;
        $documentChunkCounts[$canonicalUrl] =
            ($documentChunkCounts[$canonicalUrl] ?? 0) + 1;
        $evidence[] = $row;
    }

    return [
        'ok' => true,
        'api_status' => 'ok',
        'evidence' => $evidence,
    ];
}

function retrieveCollegeKnowledgeAllSourcesEvidence(
    PDO $pdo,
    string $query,
    int $limit = 12
): array {
    $categories = [
        'Admissions',
        'Academics',
        'Placements',
        'Campus Life',
    ];
    $ranked = [];
    $seen = [];
    foreach ($categories as $category) {
        $result = retrieveCollegeKnowledgeEvidence($pdo, $category, $query, 8);
        foreach (($result['evidence'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item['category_hint'] = $category;
            $key = hash(
                'sha256',
                (string)($item['source_url'] ?? '') . "\n" .
                    (string)($item['chunk_text'] ?? '')
            );
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $ranked[] = $item;
        }
    }

    usort(
        $ranked,
        static function (array $left, array $right): int {
            $scoreComparison = (float)($right['score'] ?? 0) <=>
                (float)($left['score'] ?? 0);
            return $scoreComparison !== 0
                ? $scoreComparison
                : strcmp(
                    (string)($left['source_url'] ?? ''),
                    (string)($right['source_url'] ?? '')
                );
        }
    );

    return [
        'ok' => true,
        'api_status' => 'ok',
        'evidence' => array_slice($ranked, 0, max(1, min($limit, 16))),
    ];
}

function collegeKnowledgeEvidencePrompt(array $evidence): string
{
    $formatted = [];
    foreach ($evidence as $item) {
        if (!is_array($item)) {
            continue;
        }

        $formatted[] = [
            'claim_text' => (string)($item['chunk_text'] ?? ''),
            'source_url' => (string)($item['source_url'] ?? ''),
            'page_title' => (string)($item['page_title'] ?? ''),
            'source_type' => (string)($item['source_type'] ?? ''),
            'retrieved_at' => (string)($item['retrieved_at'] ?? ''),
            'last_modified' => $item['last_modified'] ?? null,
        ];
    }

    return json_encode(
        $formatted,
        JSON_UNESCAPED_SLASHES |
            JSON_INVALID_UTF8_SUBSTITUTE |
            JSON_THROW_ON_ERROR
    );
}
