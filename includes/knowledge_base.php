<?php
declare(strict_types=1);

function collegeKnowledgeBaseFiles(): array
{
    return [
        'ADMISSIONS' => 'admissions.txt',
        'ACADEMICS' => 'academics.txt',
        'PLACEMENTS' => 'placements.txt',
        'CAMPUS_LIFE' => 'campuslife.txt',
    ];
}

function collegeKnowledgeBaseCategory(string $category): ?string
{
    $normalized = strtoupper(str_replace([' ', '-'], '_', trim($category)));
    if ($normalized === 'CAMPUSLIFE') {
        $normalized = 'CAMPUS_LIFE';
    }

    return array_key_exists($normalized, collegeKnowledgeBaseFiles())
        ? $normalized
        : null;
}

function loadCollegeKnowledgeBase(): array
{
    static $result = null;
    if (is_array($result)) {
        return $result;
    }

    $knowledgeDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'knowledge';
    $knowledge = [];

    foreach (collegeKnowledgeBaseFiles() as $category => $filename) {
        $path = $knowledgeDirectory . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path) || !is_readable($path)) {
            error_log('AITAM knowledge base unavailable: ' . $filename);
            return $result = [
                'ok' => false,
                'api_status' => 'knowledge_base_unavailable',
            ];
        }

        $content = file_get_contents($path);
        if (!is_string($content) || trim($content) === '') {
            error_log('AITAM knowledge base is empty or unreadable: ' . $filename);
            return $result = [
                'ok' => false,
                'api_status' => 'knowledge_base_unavailable',
            ];
        }

        $knowledge[$category] = $content;
    }

    return $result = [
        'ok' => true,
        'knowledge' => $knowledge,
    ];
}

function collegeKnowledgeBaseText(array $knowledgeBase, string $category): ?string
{
    $categoryCode = collegeKnowledgeBaseCategory($category);
    if ($categoryCode === null) {
        return null;
    }

    $content = $knowledgeBase['knowledge'][$categoryCode] ?? null;
    return is_string($content) && trim($content) !== '' ? $content : null;
}
