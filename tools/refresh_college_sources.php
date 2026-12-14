<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/knowledge_retrieval.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP cURL is required to refresh official college sources.\n");
    exit(1);
}

function fetchOfficialCollegeSource(string $url): array
{
    $handle = curl_init($url);
    if ($handle === false) {
        return ['ok' => false, 'error_code' => 'initialization_failed'];
    }

    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_MAXFILESIZE => 4 * 1024 * 1024,
        CURLOPT_FILETIME => true,
        CURLOPT_USERAGENT => 'AITAM-SLACK official-source indexer',
    ]);

    $body = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $contentType = strtolower((string)curl_getinfo($handle, CURLINFO_CONTENT_TYPE));
    $lastModified = curl_getinfo($handle, CURLINFO_FILETIME);
    $curlError = curl_errno($handle);
    curl_close($handle);

    if (!is_string($body)) {
        return [
            'ok' => false,
            'error_code' => $curlError === CURLE_OPERATION_TIMEDOUT
                ? 'request_timeout'
                : 'network_error',
        ];
    }
    if ($status < 200 || $status >= 300) {
        return ['ok' => false, 'error_code' => 'http_' . $status];
    }
    if (str_contains($contentType, 'pdf')) {
        $extractor = getenv('PDFTOTEXT_PATH');
        if (
            !is_string($extractor) ||
            trim($extractor) === '' ||
            !is_file($extractor) ||
            !is_executable($extractor) ||
            !function_exists('proc_open')
        ) {
            return ['ok' => false, 'error_code' => 'pdf_extractor_unavailable'];
        }

        $pdfPath = tempnam(sys_get_temp_dir(), 'aitam-source-');
        if (!is_string($pdfPath)) {
            return ['ok' => false, 'error_code' => 'pdf_temporary_file_failed'];
        }
        $textPath = tempnam(sys_get_temp_dir(), 'aitam-text-');
        if (!is_string($textPath)) {
            unlink($pdfPath);
            return ['ok' => false, 'error_code' => 'pdf_temporary_file_failed'];
        }

        try {
            if (file_put_contents($pdfPath, $body) === false) {
                return ['ok' => false, 'error_code' => 'pdf_temporary_file_failed'];
            }

            $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = proc_open(
                [
                    $extractor,
                    '-layout',
                    '-nopgbrk',
                    $pdfPath,
                    $textPath,
                ],
                [
                    0 => ['file', $nullDevice, 'r'],
                    1 => ['file', $nullDevice, 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                return ['ok' => false, 'error_code' => 'pdf_extraction_failed'];
            }

            $errorOutput = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $processStatus = proc_close($process);
            $textSize = filesize($textPath);
            if (
                $processStatus !== 0 ||
                !is_int($textSize) ||
                $textSize < 1 ||
                $textSize > 1024 * 1024
            ) {
                error_log(
                    'PDF extraction failed for an official source: ' .
                    substr((string)$errorOutput, 0, 300)
                );
                return ['ok' => false, 'error_code' => 'pdf_extraction_failed'];
            }

            $text = file_get_contents($textPath);
            if (!is_string($text) || trim($text) === '') {
                return ['ok' => false, 'error_code' => 'pdf_has_no_extractable_text'];
            }

            return [
                'ok' => true,
                'title' => basename((string)parse_url($url, PHP_URL_PATH)),
                'text' => trim($text),
                'links' => [],
                'last_modified' => is_int($lastModified) &&
                    $lastModified >= 946684800 &&
                    $lastModified <= time()
                    ? gmdate('c', $lastModified)
                    : null,
            ];
        } finally {
            if (is_file($pdfPath)) {
                unlink($pdfPath);
            }
            if (is_file($textPath)) {
                unlink($textPath);
            }
        }
    }
    if (!str_contains($contentType, 'text/html') && !str_contains($contentType, 'application/xhtml')) {
        return ['ok' => false, 'error_code' => 'unsupported_content_type'];
    }

    if (!class_exists(DOMDocument::class)) {
        return ['ok' => false, 'error_code' => 'html_parser_unavailable'];
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML(
        '<?xml encoding="UTF-8">' . $body,
        LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
    );
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$loaded) {
        return ['ok' => false, 'error_code' => 'html_parse_failed'];
    }

    $xpath = new DOMXPath($document);
    $links = [];
    foreach ($xpath->query('//a[@href]') as $link) {
        $links[] = [
            'href' => (string)$link->getAttribute('href'),
            'text' => trim(preg_replace('/\s+/u', ' ', $link->textContent) ?? ''),
            'in_table' => $xpath->query('ancestor::table', $link)->length > 0,
        ];
    }
    foreach ($xpath->query(
        '//script|//style|//noscript|//svg|//nav|//header|//footer|//aside|//form|//*[@role="navigation"]'
    ) as $node) {
        $node->parentNode?->removeChild($node);
    }

    $title = trim((string)$xpath->evaluate('string(//title)'));
    $heading = trim((string)$xpath->evaluate('string((//h1)[1])'));
    if ($heading !== '') {
        $title = $heading;
    }
    $blocks = [];
    foreach ($xpath->query(
        '//h1|//h2|//h3|//h4|//p|//li|//tr'
    ) as $node) {
        $block = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
        if ($block !== '') {
            $blocks[] = $block;
        }
    }
    $bodyText = trim(implode("\n\n", array_values(array_unique($blocks))));
    if ($bodyText === '') {
        $bodyText = trim(preg_replace('/\s+/u', ' ', $document->textContent) ?? '');
    }
    if ($bodyText === '') {
        return ['ok' => false, 'error_code' => 'empty_page'];
    }

    return [
        'ok' => true,
        'title' => function_exists('mb_substr')
            ? mb_substr($title, 0, 255, 'UTF-8')
            : substr($title, 0, 255),
        'text' => $bodyText,
        'links' => $links,
        'last_modified' => is_int($lastModified) &&
            $lastModified >= 946684800 &&
            $lastModified <= time()
            ? gmdate('c', $lastModified)
            : null,
    ];
}

function collegeSourceCategoryFromUrl(string $url): ?string
{
    $path = strtolower((string)parse_url($url, PHP_URL_PATH));
    if (
        preg_match(
            '~/(?:departments|programs|academiccalendars|faculty|(?:civil|eee|ece|mech|cse|it|csm|csd|managementstudies|computerapplications|bsh|csc)faculty|(?:civil|eee|ece|mech|cse|it|csm|csd|managementstudies|computerapplications|bsh|csc))\.php$~',
            $path
        ) === 1 ||
        preg_match('~/(?:about|directormessage|principalmessage|boardofdirectors)\.php$~', $path) === 1
    ) {
        return 'Academics';
    }
    if (preg_match('~/(?:admissions|collegefee)\.php$~', $path) === 1) {
        return 'Admissions';
    }
    if (preg_match('~/(?:placements|placementdetails|itplacements|industrytraining)\.php$~', $path) === 1) {
        return 'Placements';
    }
    if (preg_match('~/(?:library|hostels|transport|campus-safety-measures|games)\.php$~', $path) === 1) {
        return 'Campus Life';
    }

    return null;
}

function collegeSourceCategoryForUrl(string $url, string $fallback): string
{
    $fixedCategory = collegeSourceCategoryFromUrl($url);
    if ($fixedCategory !== null) {
        return $fixedCategory;
    }

    return collegeKnowledgeBaseCategory($fallback) === 'CAMPUS_LIFE'
        ? 'Campus Life'
        : ucfirst(strtolower($fallback));
}

function markDuplicateCollegeSourceEntries(
    PDO $pdo,
    string $sourceKey,
    string $category,
    string $sourceUrl
): void {
    $duplicateStatement = $pdo->prepare(
        'UPDATE college_source_documents
         SET status = \'UNAVAILABLE\', error_code = \'duplicate_index_entry\'
         WHERE category = :category
           AND source_url = :source_url
           AND source_key <> :source_key'
    );
    $duplicateStatement->execute([
        ':category' => $category,
        ':source_url' => $sourceUrl,
        ':source_key' => $sourceKey,
    ]);

    $wwwUrl = preg_replace(
        '~^https://adityatekkali\.edu\.in~i',
        'https://www.adityatekkali.edu.in',
        $sourceUrl
    );
    if (is_string($wwwUrl) && $wwwUrl !== $sourceUrl) {
        $mirrorStatement = $pdo->prepare(
            'UPDATE college_source_documents
             SET status = \'UNAVAILABLE\', error_code = \'canonical_url_used\'
             WHERE category = :category
               AND source_url = :www_url
               AND status = \'AVAILABLE\''
        );
        $mirrorStatement->execute([
            ':category' => $category,
            ':www_url' => $wwwUrl,
        ]);
    }
}

$sources = collegeKnowledgeSourceDefinitions();
if ($sources === []) {
    fwrite(STDERR, "No permitted official source URLs were found in knowledge files.\n");
    exit(1);
}

$upsert = $pdo->prepare(
    'INSERT INTO college_source_documents
        (source_key, category, source_url, page_title, source_type, status,
         retrieved_at, last_modified, error_code)
     VALUES
        (:source_key, :category, :source_url, :page_title, :source_type, :status,
         :retrieved_at, :last_modified, :error_code)
     ON CONFLICT(source_key) DO UPDATE
     SET page_title = excluded.page_title,
         source_type = excluded.source_type,
         status = excluded.status,
         retrieved_at = excluded.retrieved_at,
         last_modified = excluded.last_modified,
         error_code = excluded.error_code'
);
$findId = $pdo->prepare(
    'SELECT id FROM college_source_documents WHERE source_key = :source_key'
);
$deleteChunks = $pdo->prepare(
    'DELETE FROM college_source_chunks WHERE document_id = :document_id'
);
$insertChunk = $pdo->prepare(
    'INSERT INTO college_source_chunks (document_id, chunk_number, chunk_text)
     VALUES (:document_id, :chunk_number, :chunk_text)'
);
$available = 0;
$unavailable = 0;

$processed = [];
$queued = [];
foreach ($sources as $source) {
    $queued[hash('sha256', $source['category'] . "\n" . $source['url'])] = true;
}
for ($sourceIndex = 0; $sourceIndex < count($sources); $sourceIndex++) {
    $source = $sources[$sourceIndex];
    $url = $source['url'];
    $fixedCategory = collegeSourceCategoryFromUrl($url);
    $categoryIsUrlSpecific = $fixedCategory !== null;
    $category = $fixedCategory ??
        collegeSourceCategoryForUrl($url, $source['category']);
    $categoryCode = collegeKnowledgeBaseCategory($category);
    if ($categoryCode === null) {
        fwrite(STDERR, "Skipped source with invalid category: {$url}\n");
        $unavailable++;
        continue;
    }
    $source['category'] = $categoryCode;
    $sourceKey = hash('sha256', $category . "\n" . $url);
    if (isset($processed[$sourceKey])) {
        continue;
    }
    $processed[$sourceKey] = true;

    $retrieved = fetchOfficialCollegeSource($url);
    $sourceType = strtolower((string)parse_url($url, PHP_URL_PATH));
    $sourceType = str_ends_with($sourceType, '.pdf') ? 'PDF' : 'HTML';

    if (empty($retrieved['ok'])) {
        if ($categoryIsUrlSpecific) {
            $reassign = $pdo->prepare(
                'UPDATE college_source_documents
                 SET status = \'UNAVAILABLE\', error_code = \'category_reassigned\'
                 WHERE REPLACE(
                    source_url,
                    \'https://www.adityatekkali.edu.in\',
                    \'https://adityatekkali.edu.in\'
                 ) = :source_url
                   AND category <> :category'
            );
            $reassign->execute([
                ':source_url' => $url,
                ':category' => $category,
            ]);
        }
        $upsert->execute([
            ':source_key' => $sourceKey,
            ':category' => $category,
            ':source_url' => $url,
            ':page_title' => '',
            ':source_type' => $sourceType,
            ':status' => 'UNAVAILABLE',
            ':retrieved_at' => gmdate('Y-m-d H:i:s'),
            ':last_modified' => null,
            ':error_code' => $retrieved['error_code'] ?? 'fetch_failed',
        ]);
        $findId->execute([':source_key' => $sourceKey]);
        $deleteChunks->execute([':document_id' => (int)$findId->fetchColumn()]);
        markDuplicateCollegeSourceEntries(
            $pdo,
            $sourceKey,
            $category,
            $url
        );
        $unavailable++;
        fwrite(STDOUT, "UNAVAILABLE {$url}: " . ($retrieved['error_code'] ?? 'fetch_failed') . PHP_EOL);
        continue;
    }

    if ($categoryIsUrlSpecific) {
        $reassign = $pdo->prepare(
            'UPDATE college_source_documents
             SET status = \'UNAVAILABLE\', error_code = \'category_reassigned\'
             WHERE REPLACE(
                source_url,
                \'https://www.adityatekkali.edu.in\',
                \'https://adityatekkali.edu.in\'
             ) = :source_url
               AND category <> :category'
        );
        $reassign->execute([
            ':source_url' => $url,
            ':category' => $category,
        ]);
    }

    $sourcePath = strtolower((string)parse_url($url, PHP_URL_PATH));
    $isDepartmentIndex = str_ends_with($sourcePath, '/departments.php');
    $isHomePage = $sourcePath === '' || $sourcePath === '/' ||
        str_ends_with($sourcePath, '/index.php');
    $isDepartmentPage = !$isDepartmentIndex &&
        preg_match('~/(?:civil|eee|ece|mech|cse|it|csm|csd|managementstudies|computerapplications|bsh|csc)\.php$~', $sourcePath) === 1;

    if ($isDepartmentIndex || $isHomePage || $isDepartmentPage) {
        $base = parse_url($url);
        foreach ($retrieved['links'] ?? [] as $link) {
            $href = (string)($link['href'] ?? '');
            $linkText = strtolower((string)($link['text'] ?? ''));
            if (
                $isDepartmentIndex &&
                (
                    empty($link['in_table']) ||
                    !str_ends_with(strtolower((string)parse_url($href, PHP_URL_PATH)), '.php')
                )
            ) {
                continue;
            }
            if (
                $isDepartmentPage &&
                !preg_match('/faculty/', $linkText)
            ) {
                continue;
            }
            if ($isHomePage) {
                if (preg_match('/admission/', $linkText)) {
                    $source['category'] = 'ADMISSIONS';
                } elseif (preg_match('/placement|training/', $linkText)) {
                    $source['category'] = 'PLACEMENTS';
                } elseif (preg_match('/campus|hostel|library|facility|sport|student activity/', $linkText)) {
                    $source['category'] = 'CAMPUS_LIFE';
                } elseif (preg_match('/about|director|principal|dean|faculty|academic|department/', $linkText)) {
                    $source['category'] = 'ACADEMICS';
                } else {
                    continue;
                }
            }

            $candidate = parse_url($href);
            if ($candidate === false || $href === '' || $href[0] === '#') {
                continue;
            }

            if (!isset($candidate['host'])) {
                $candidatePath = (string)($candidate['path'] ?? '');
                if ($candidatePath === '' || !str_ends_with(strtolower($candidatePath), '.php')) {
                    continue;
                }
                $candidate['scheme'] = 'https';
                $candidate['host'] = (string)($base['host'] ?? '');
                $basePath = str_replace(
                    '\\',
                    '/',
                    (string)($base['path'] ?? '/')
                );
                $baseDirectory = rtrim(
                    str_replace('\\', '/', dirname($basePath)),
                    '/'
                );
                if ($baseDirectory === '.' || $baseDirectory === '\\') {
                    $baseDirectory = '';
                }
                $candidate['path'] = str_starts_with($candidatePath, '/')
                    ? $candidatePath
                    : $baseDirectory . '/' . $candidatePath;
                $candidate['path'] = preg_replace('~/+~', '/', $candidate['path']);
                if ($candidate['path'] === '') {
                    $candidate['path'] = '/';
                }
            }

            $candidateHost = strtolower((string)($candidate['host'] ?? ''));
            if (
                ($candidate['scheme'] ?? '') !== 'https' ||
                ($candidateHost !== 'adityatekkali.edu.in' &&
                    !str_ends_with($candidateHost, '.adityatekkali.edu.in')) ||
                !str_ends_with(strtolower((string)($candidate['path'] ?? '')), '.php') ||
                isset($candidate['user']) ||
                isset($candidate['pass']) ||
                isset($candidate['port'])
            ) {
                continue;
            }
            if ($candidateHost === 'www.adityatekkali.edu.in') {
                $candidateHost = 'adityatekkali.edu.in';
            }

            $departmentUrl = 'https://' . $candidateHost .
                (string)$candidate['path'];
            $departmentKey = hash('sha256', $source['category'] . "\n" . $departmentUrl);
            if (!isset($queued[$departmentKey])) {
                $sources[] = [
                    'category' => $source['category'],
                    'url' => $departmentUrl,
                ];
                $queued[$departmentKey] = true;
            }
        }
    }

    $pdo->beginTransaction();
    try {
        $upsert->execute([
            ':source_key' => $sourceKey,
            ':category' => $category,
            ':source_url' => $url,
            ':page_title' => $retrieved['title'],
            ':source_type' => $sourceType,
            ':status' => 'AVAILABLE',
            ':retrieved_at' => gmdate('Y-m-d H:i:s'),
            ':last_modified' => $retrieved['last_modified'],
            ':error_code' => null,
        ]);
        $findId->execute([':source_key' => $sourceKey]);
        $documentId = (int)$findId->fetchColumn();
        $deleteChunks->execute([':document_id' => $documentId]);
        foreach (collegeKnowledgeTextChunks($retrieved['text']) as $index => $chunk) {
            $insertChunk->execute([
                ':document_id' => $documentId,
                ':chunk_number' => $index,
                ':chunk_text' => $chunk,
            ]);
        }
        $pdo->commit();
        markDuplicateCollegeSourceEntries(
            $pdo,
            $sourceKey,
            $category,
            $url
        );
        $available++;
        fwrite(STDOUT, "INDEXED {$url}" . PHP_EOL);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "FAILED {$url}: {$exception->getMessage()}" . PHP_EOL);
        $unavailable++;
    }
}

fwrite(STDOUT, "Refresh finished: {$available} available, {$unavailable} unavailable.\n");
exit($unavailable === 0 ? 0 : 2);
