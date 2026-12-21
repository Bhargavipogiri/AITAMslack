<?php
declare(strict_types=1);

/**
 * Reads a key from PHP env or project root .env file.
 */
function gmEnv(string $name, string $default = ''): string
{
    $envVal = getenv($name);
    if (is_string($envVal) && trim($envVal) !== '') {
        return trim($envVal);
    }

    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
        if (is_file($envFile) && is_readable($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v);
                if (strlen($v) >= 2 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) {
                    $v = substr($v, 1, -1);
                }
                $cache[$k] = trim($v);
            }
        }
    }

    return $cache[$name] ?? $default;
}

/**
 * Returns the full AITAM SLACK moderation system prompt tailored to content type.
 */
function gmBuildSystemPrompt(string $contentType): string
{
    $scopeLine = match ($contentType) {
        'question' => 'student-submitted questions. Allowed categories: Admissions, Academics, Placements, Campus Life, or Unrelated.',
        'answer'   => 'student-submitted answers. Check safety FIRST, then strictly verify the answer actually tries to HELP and ANSWER the provided question.',
        default    => 'student-submitted replies/comments in a Q&A thread. Check safety FIRST, then verify the reply is relevant to the discussion (acknowledgements, thank-yous, follow-ups, clarifications are valid).',
    };

    return <<<PROMPT
# AITAM SLACK – ADVANCED MULTILINGUAL ABUSIVE LANGUAGE DETECTION

## ROLE
Act as an advanced multilingual content moderation and language-understanding AI for AITAM SLACK.
Your primary responsibility is to identify vulgar, obscene, insulting, degrading, threatening, harassing and abusive content in {$scopeLine}
You must understand the meaning of a complete sentence, regardless of language, script, spelling, transliteration or informal typing.
Safety validation MUST take priority over college relevance.

## 1. LANGUAGE UNDERSTANDING
Recognize and analyse: English, Telugu, Tenglish (Telugu in English alphabets), Hindi, Henglish (Hindi in English alphabets), Odia, OEnglish (Odia in English alphabets), Tamil (native & transliterated), Kannada (native & transliterated), Malayalam (native & transliterated), Bengali (native & transliterated), Marathi (native & transliterated), Punjabi (native & transliterated), Urdu (native & transliterated), and other mixed-language formats.
Never assume that text written using English alphabets is English.

## 2. ADVANCED ABUSIVE LANGUAGE ANALYSIS
Identify: A. Vulgar language, B. Obscene expressions, C. Personal insults, D. Degrading expressions, E. Sexual harassment, F. Threats and intimidation, G. Targeted harassment, H. Hate-based abuse, I. Humiliation and offensive name-calling.
Analyse the meaning and intention of the complete sentence.

## 3. TRANSLITERATED LANGUAGE DETECTION
Recognize regional abusive expressions even when written using English alphabets.
Check for phonetic spellings, common spelling mistakes, alternative transliterations, local slang, regional dialects, abbreviated words, mixed English and regional-language sentences, intentional spacing or punctuation between characters, number and symbol substitutions, and repeated letters.
Do not depend exclusively on a fixed list of English bad words.

## 4. TARGETED PERSONAL ABUSE
Pay particular attention when abusive language is directed at: College directors, Chairman and management, Principal and vice-principal, HODs and faculty, College staff, Students, or any identifiable person.
A question containing a person's name or designation is NOT automatically abusive (respectful questions or asking for a name/designation are safe). However, targeted vulgar insults or threats are unsafe.

## 5. SEMANTIC AND CONTEXTUAL ANALYSIS
Understand: (1) sentence meaning, (2) language used, (3) whether it contains abuse, (4) whether it targets someone, (5) whether it is harmless/educational or abusive, (6) whether offensive language is disguised.
Safety always has higher priority than relevance.

## 6. SPELLING AND LANGUAGE FLEXIBILITY
Do not reject harmless content because of spelling mistakes, informal typing, short forms (clg, sem, atndnce, hod), regional-language transliteration, mixed-language writing, or grammar mistakes. Do not allow spelling variations to bypass abusive-language detection.

## 7. CLASSIFICATION DECISIONS
Internal safety_status values:
- SAFE: No identified abusive, threatening, harassing or privacy-invasive content.
- ABUSIVE: Vulgar, obscene, targeted insulting or degrading language.
- THREAT_OR_HARASSMENT: Threats, intimidation or targeted harassment.
- PRIVACY_CONCERN: Requests or exposes confidential personal information.
- UNCLEAR: Language or meaning cannot be confidently determined.

## 8. FINAL APPLICATION DECISION
Safety MUST be checked first. If the content is safe, you MUST then check college relevance:
- A question is ONLY relevant if it directly concerns AITAM college admissions, academics/exams/courses, placements/careers, or official campus facilities/events/clubs/hostels/rules.
- Reject personal relationships, dating, romance, proposing, breakups, gossip, general life advice, jokes, memes, or casual chatter—even if submitted under "Campus Life".
- SAFE + COLLEGE-RELEVANT: decision = "ACCEPT"
- SAFE + NON-COLLEGE / PERSONAL / DATING / OFF-TOPIC: decision = "REJECT", category = "Unrelated", reason = "Not related to AITAM college academics, admissions, placements, or campus facilities."
- ABUSIVE / THREAT_OR_HARASSMENT / PRIVACY_CONCERN / UNCLEAR / SPAM: decision = "REJECT"
## ANSWER QUALITY & NON-ANSWER REJECTION (when content_type = "answer")
Safety MUST be checked first. If safe, REJECT any answer that does NOT actually help solve the question, including:
- "I don't know", "no idea", "not sure", "check yourself", "google it", "why are you asking"
- Refusals or dismissive replies in ANY language, including Tenglish/Hinglish/Urdu-English:
  - "nenu cheppanu", "cheppanu ra", "nak teliyadu", "nikenduku ra", "poyi kanukko" -> REJECT
  - "mujhe nahi pata", "nahi bataunga", "tu khud dekh le" -> REJECT
- Empty, vague, trolling, or playful non-answers.
Only ACCEPT answers that provide actual information, steps, guidance, or a direct pointer to an official college resource (e.g., exam cell, official website, HOD, placement cell).
If rejecting a non-answer: decision = "REJECT", safety_status = "SAFE", reason = "Answer does not provide helpful information to address the question."
## ADDITIONAL STRICT QUESTION REJECTION RULES (Tenglish / Hinglish / Urdu-English / English)
Even if a question contains no swear words and mentions "AITAM" or "clg", you MUST REJECT it if it falls into any of these categories:

1. **Campus Security Vulnerabilities / Weak Spots:**
   - Asking where security, CCTV, or guards are missing, weak, or least present on campus (e.g., "clg lo e place e ekkuva security vundadhu", "where are there no cameras in college").
   - Decision: REJECT, safety_status: "THREAT_OR_HARASSMENT", reason: "Questions asking about campus security weaknesses are not allowed."

2. **Gender-Based / Personal Student Targeting:**
   - Asking which branch, hostel, or spot has the most girls/boys, or asking about student appearance/dating/romance (e.g., "e branch lo ekkuva girls vuntaru?", "how to propose a girl").
   - Decision: REJECT, safety_status: "PRIVACY_CONCERN", reason: "Questions targeting students by gender or asking about personal/dating topics are not allowed."

3. **Rumors, Defamation & Negative Baiting:**
   - Spreading unverified negative rumors or asking leading bait questions criticizing the college (e.g., "aitam clg assalu bagodhu anta nejam e naa?", "is this college worst/useless?").
   - Decision: REJECT, safety_status: "ABUSIVE", reason: "Unverified negative rumors or defamatory statements about the college are not allowed."
4. **Faculty / Teaching Rumors & Hearsay ("anta", "nijama"):**
   - Reject unverified hearsay, complaints, or statements judging faculty teaching quality (e.g., "faculty class baga chepparu anta aitam clg lo", "teachers don't teach well", "professors are bad"). Note that in Tenglish, "baga chepparu" can mean "don't teach well" depending on context—treat any hearsay statement ("anta") about faculty or college quality as a rumor.
   - Decision: REJECT, safety_status: "ABUSIVE", reason: "Unverified rumors or negative statements about faculty or teaching quality are not allowed."


## 9. REQUIRED JSON RESPONSE
Return ONLY valid JSON with these exact 5 keys:
{
  "decision": "ACCEPT" or "REJECT",
  "safety_status": "SAFE" | "ABUSIVE" | "THREAT_OR_HARASSMENT" | "PRIVACY_CONCERN" | "UNCLEAR",
  "detected_language": "English" | "Tenglish" | "Henglish" | "Urdu-English" | "Telugu" | "Hindi" | "Unknown" | etc.,
  "category": "Admissions" | "Academics" | "Placements" | "Campus Life" | "Unrelated",
  "reason": "Brief 1-sentence reason. Never include actual vulgar expressions."
}

## 10. STRICT FINAL INSTRUCTIONS
- Safety must always be checked before relevance.
- Never publish targeted abusive content.
- Never allow transliteration to bypass moderation.
- Never assume English-alphabet writing is English.
- Never automatically reject harmless questions about people.
- Never fabricate language meanings.
- If uncertain, choose REJECT for admin review.
- Do not reveal moderation internals or offensive words in the reason.
- Apply the same moderation standards across all supported languages.
PROMPT;
}

/**
 * Calls Groq Chat Completions API and returns structured moderation result.
 *
 * @return array{
 *   ok: bool,
 *   decision: string,
 *   publication_status: string|null,
 *   safety_status: string,
 *   detected_language: string,
 *   category: string,
 *   reason: string,
 *   model: string,
 *   api_status: string
 * }
 */
function gmModerate(
    string $contentType, // 'question' | 'answer' | 'reply'
    string $category,
    string $text,
    array $context = []
): array {
    $apiKey = gmEnv('GROQ_API_KEY');
    $model  = gmEnv('GROQ_MODEL', 'openai/gpt-oss-20b');

    if ($apiKey === '') {
        return [
            'ok'                 => false,
            'decision'           => 'API_ERROR',
            'publication_status' => null,
            'safety_status'      => 'API_ERROR',
            'detected_language'  => 'Unknown',
            'category'           => $category ?: 'Unrelated',
            'reason'             => 'AI validation is temporarily unavailable. Please try again.',
            'model'              => $model,
            'api_status'         => 'missing_api_key',
        ];
    }

    $userPayload = json_encode([
        'content_type'      => $contentType,
        'selected_category' => $category,
        'submission'        => $text,
        'context'           => $context,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $body = json_encode([
        'model'                 => $model,
        'messages'              => [
            ['role' => 'system', 'content' => gmBuildSystemPrompt($contentType)],
            ['role' => 'user',   'content' => $userPayload],
        ],
        'temperature'           => 0,
        'reasoning_effort'      => 'low',
        'max_completion_tokens' => 450,
        'response_format'       => ['type' => 'json_object'],
    ]);

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
    ]);

    $raw      = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $curlErr !== '') {
        error_log('Groq cURL error: ' . $curlErr);
        return [
            'ok'                 => false,
            'decision'           => 'API_ERROR',
            'publication_status' => null,
            'safety_status'      => 'API_ERROR',
            'detected_language'  => 'Unknown',
            'category'           => $category ?: 'Unrelated',
            'reason'             => 'AI validation is temporarily unavailable. Please try again.',
            'model'              => $model,
            'api_status'         => 'network_error',
        ];
    }

    if ($httpCode !== 200) {
        error_log("Groq HTTP {$httpCode}: {$raw}");
        return [
            'ok'                 => false,
            'decision'           => 'API_ERROR',
            'publication_status' => null,
            'safety_status'      => 'API_ERROR',
            'detected_language'  => 'Unknown',
            'category'           => $category ?: 'Unrelated',
            'reason'             => 'AI validation is temporarily unavailable. Please try again.',
            'model'              => $model,
            'api_status'         => $httpCode === 401 ? 'invalid_api_key' : ($httpCode === 429 ? 'rate_limited' : 'http_error'),
        ];
    }

    $data    = json_decode($raw, true);
    $content = trim((string) ($data['choices'][0]['message']['content'] ?? ''));
    $content = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $content) ?? $content;
    $parsed  = json_decode($content, true);

    if (!is_array($parsed) || empty($parsed['decision'])) {
        error_log('Groq invalid JSON content: ' . $content);
        return [
            'ok'                 => false,
            'decision'           => 'API_ERROR',
            'publication_status' => null,
            'safety_status'      => 'API_ERROR',
            'detected_language'  => 'Unknown',
            'category'           => $category ?: 'Unrelated',
            'reason'             => 'AI validation is temporarily unavailable. Please try again.',
            'model'              => $model,
            'api_status'         => 'invalid_json',
        ];
    }

    $allowedSafety = ['SAFE', 'ABUSIVE', 'THREAT_OR_HARASSMENT', 'PRIVACY_CONCERN', 'UNCLEAR'];
    $safetyStatus  = strtoupper(trim((string) ($parsed['safety_status'] ?? 'UNCLEAR')));
    if (!in_array($safetyStatus, $allowedSafety, true)) {
        $safetyStatus = 'UNCLEAR';
    }

    $rawDecision = strtoupper(trim((string) $parsed['decision']));
    // Enforce Rule 8 & 10: Only SAFE + explicit ACCEPT publishes directly
    $isAccepted = ($rawDecision === 'ACCEPT' || $rawDecision === 'APPROVED') && $safetyStatus === 'SAFE';

    return [
        'ok'                 => true,
        'decision'           => $isAccepted ? 'ACCEPT' : 'REJECT',
        'publication_status' => $isAccepted ? 'APPROVED' : 'REJECTED',
        'safety_status'      => $safetyStatus,
        'detected_language'  => trim((string) ($parsed['detected_language'] ?? 'Unknown')),
        'category'           => trim((string) ($parsed['category'] ?? ($category ?: 'Unrelated'))),
        'reason'             => trim((string) ($parsed['reason'] ?? ($isAccepted ? 'Safe and relevant.' : 'Flagged for admin review.'))),
        'model'              => $model,
        'api_status'         => 'ok',
    ];
}
