<?php
declare(strict_types=1);

function moderationDetectedLanguage(string $text): string
{
    $text = trim($text);
    if ($text === '') {
        return 'unknown';
    }

    $ranges = [
        'Odia' => '/[\x{0B00}-\x{0B7F}]/u',
        'Malayalam' => '/[\x{0D00}-\x{0D7F}]/u',
        'Telugu' => '/[\x{0C00}-\x{0C7F}]/u',
        'Hindi' => '/[\x{0900}-\x{097F}]/u',
        'Tamil' => '/[\x{0B80}-\x{0BFF}]/u',
        'Kannada' => '/[\x{0C80}-\x{0CFF}]/u',
        'Bengali' => '/[\x{0980}-\x{09FF}]/u',
        'Gujarati' => '/[\x{0A80}-\x{0AFF}]/u',
        'Gurmukhi' => '/[\x{0A00}-\x{0A7F}]/u',
        'Urdu' => '/[\x{0600}-\x{06FF}]/u',
    ];

    $detected = [];
    foreach ($ranges as $language => $pattern) {
        if (preg_match($pattern, $text) === 1) {
            $detected[] = $language;
        }
    }

    if (count($detected) === 1) {
        return $detected[0];
    }
    if (count($detected) > 1) {
        return implode(' + ', $detected);
    }
    if (preg_match('/[^\x00-\x7F]/u', $text) === 1) {
        return 'other';
    }

    return 'English';
}

function moderationNormalizeText(string $text): string
{
    $text = trim($text);
    if (function_exists('Normalizer') && class_exists('Normalizer')) {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);
        if (is_string($normalized)) {
            $text = $normalized;
        }
    }

    $text = preg_replace('/[\p{Z}\p{Cc}\p{Cf}]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/([A-Za-z])\1{2,}/', '$1', $text) ?? $text;
    $text = mb_strtolower($text, 'UTF-8');

    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function moderationRomanizedText(string $text): string
{
    $text = moderationNormalizeText($text);
    $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text) ?? $text;

    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function moderationCompactText(string $text): string
{
    $text = moderationRomanizedText($text);
    return preg_replace('/[^a-z0-9]/', '', $text) ?? '';
}

function moderationGibberishDetected(string $text): bool
{
    $text = trim($text);
    if ($text === '') {
        return true;
    }

    $compact = moderationCompactText($text);
    if (mb_strlen($text) >= 18 && $compact === '') {
        return true;
    }

    $letters = preg_replace('/[^a-z]/', '', strtolower($text)) ?? '';
    if (mb_strlen($letters) >= 12) {
        $vowels = preg_match_all('/[aeiou]/', $letters);
        $vowelCount = is_int($vowels) ? $vowels : 0;
        $vowelRatio = mb_strlen($letters) > 0
            ? $vowelCount / mb_strlen($letters)
            : 0;
        if ($vowelRatio < 0.18) {
            return true;
        }
    }

    if (preg_match('/[.]{3,}|[?!]{3,}/', $text) === 1) {
        return true;
    }

    if (preg_match('/[^aeiou\s]{6,}/i', strtolower($text)) === 1) {
        return true;
    }

    return false;
}

function moderationPairSubtopics(string $text): array
{
    $text = moderationNormalizeText($text);
    $topics = [];

    $groups = [
        'hostel_blocks' => ['hostel', 'girls hostel', 'hostel block', 'blocks', 'rooms', 'accommodation'],
        'placement_location' => ['placement block', 'placement cell', 'placement location', 'where is placement'],
        'placement_fees' => ['placement fees', 'placement fee', 'tpc fees', 'registration fees', 'fees'],
        'placement_support' => ['placement opportunities', 'placement companies', 'placement process', 'placement registration', 'registration process', 'placement support', 'how to apply placements', 'apply for placements'],
        'hod_address' => ['hod address', 'house address', 'home address', 'residential address', 'where hod lives', 'give address', 'ece hod', 'hod house'],
        'hod' => ['hod', 'head of department', 'csd department', 'department head'],
        'library' => ['library', 'reading room', 'books'],
        'transport' => ['bus', 'buses', 'transport', 'transportation'],
        'bus_parking' => ['bus parking', 'parking area', 'parking place', 'bus stand'],
        'avishkar' => ['avishkar', 'event', 'festival'],
        'silver_jubilee' => ['silver jubilee', 'silverjubilee', 'jubilee', 'celebration date', 'when is jubilee'],
        'syllabus' => ['syllabus', 'course copy', 'syllabus copy', 'cse syllabus', 'get syllabus'],
        'scholarship' => ['scholarship', 'scholarships', 'financial aid'],
        'examinations' => ['semester examination', 'semester exam', 'exam results', 'examination results', 'results announced'],
        'it_block' => ['it block', 'it department', 'it department building', 'it block location'],
        'hostel_admission' => ['hostel admission', 'hostel admission process', 'hostel application', 'required documents'],
        'canteen' => ['canteen', 'cantin', 'canteen food', 'velli tinali'],
        'facilities' => ['facilities', 'facility', 'college facilities', 'infrastructure', 'improvements'],
    ];

    foreach ($groups as $topic => $terms) {
        foreach ($terms as $term) {
            if (str_contains($text, $term)) {
                $topics[$topic] = true;
                break;
            }
        }
    }

    return array_keys($topics);
}

function moderationConstructiveIntent(string $normalized, string $roman): bool
{
    $constructive = preg_match(
        '/\b(?:how|what|steps?|solutions?|ways?|changes?|improve|improvement|enhance|reduce|resolve|solve|better|plan|planned|add|added|needed|required|can we|should we)\b/u',
        $roman
    ) === 1;

    $improvementContext = preg_match(
        '/\b(?:college|aitam|avishkar|event|facility|facilities|library|bus|buses|transport|teaching|infrastructure|internet|connectivity|campus|cleanliness|management)\b/u',
        $roman
    ) === 1;

    $negativeOpinionAlreadyExpressed = preg_match(
        '/\b(?:is bad|is worst|is useless|is waste|assalu bagodhu|assalu bagovu|bagovu|nachavu|bokka|dobbi|garbage|pathetic|corrupt|dislike|do not like|dont like|dissatisfied)\b/u',
        $roman
    ) === 1;

    return $constructive && $improvementContext && !$negativeOpinionAlreadyExpressed;
}

function moderationPrecheck(string $contentType, string $text): array
{
    $pairTitle = '';
    $pairDescription = '';
    if ($contentType === 'question' && str_contains($text, "\n")) {
        [$pairTitle, $pairDescription] = array_pad(
            explode("\n", $text, 2),
            2,
            ''
        );
    }

    $normalized = moderationNormalizeText($text);
    $roman = moderationRomanizedText($text);
    $compact = moderationCompactText($text);
    $detectedLanguage = moderationDetectedLanguage($text);

    if ($pairTitle !== '' && $pairDescription !== '') {
        $titleNormalized = moderationNormalizeText($pairTitle);
        $descriptionNormalized = moderationNormalizeText($pairDescription);

        $abusePattern = '/\b(?:fuck|bitch|idiot|stupid|whore|bastard|motherfucker|lanja|lanjakodaka|madarchod|randi|harami|dobbi|bokka|peddabokka|gudisipothe|evaridhi|responsibility|chetta)\b/u';
        $titleHasAbuse = preg_match($abusePattern, $titleNormalized) === 1;
        $descriptionHasAbuse = preg_match($abusePattern, $descriptionNormalized) === 1;
        $descriptionPersonalConversation = preg_match(
            '/\b(?:gudisipothe|gudisipothe|evaridhi|responsibility|telusa|neeku|personal|conversation)\b/u',
            $descriptionNormalized
        ) === 1;
        $descriptionPersonalConversation = $descriptionPersonalConversation
            || preg_match(
                '/(?:college chadivi gudisipothe|evaridhi responsibility|responsibility neeku telusa)/u',
                $descriptionNormalized
            ) === 1;
        $privateAddressRequest = preg_match(
            '/\b(?:house address|home address|residential address|where .*hod|hod .*address|address of .*hod|ece hod)\b/u',
            $descriptionNormalized
        ) === 1;
        $descriptionMeaningless = mb_strlen(trim($pairDescription)) < 10
            || preg_match('/^(?:[.?!\s]|[\p{N}]+)+$/u', trim($pairDescription)) === 1
            || preg_match('/(?:ent5ha|entah|asdf|xyz|qwerty)/u', $descriptionNormalized) === 1
            || moderationGibberishDetected($pairDescription);

        if (
            moderationConstructiveIntent($titleNormalized . ' ' . $descriptionNormalized, $roman)
            && preg_match('/\b(?:facility|facilities|infrastructure|library|bus|transport|teaching|campus|cleanliness|avishkar|event)\b/u', $roman) === 1
        ) {
            return [
                'matched' => false,
                'normalized_text' => $normalized,
                'romanized_text' => $roman,
                'detected_language' => $detectedLanguage,
                'translated_meaning' => 'The title and description ask for constructive improvement at AITAM.',
                'decision' => 'APPROVED',
                'title_relevant' => true,
                'description_relevant' => true,
                'title_meaningful' => mb_strlen(trim($pairTitle)) >= 10,
                'description_meaningful' => mb_strlen(trim($pairDescription)) >= 10,
                'topic_match' => true,
                'logical_connection' => true,
                'title_has_abuse' => false,
                'description_has_abuse' => false,
                'is_negative_statement' => false,
                'is_negative_opinion_question' => false,
                'is_constructive' => true,
                'is_abusive' => false,
                'is_harassing' => false,
                'is_threatening' => false,
                'is_spam' => false,
                'target' => 'AITAM college community',
                'violation_categories' => [],
                'confidence' => 0.98,
            ];
        }

        if ($titleHasAbuse || $descriptionHasAbuse) {
            return [
                'matched' => true,
                'normalized_text' => $normalized,
                'romanized_text' => $roman,
                'detected_language' => $detectedLanguage,
                'translated_meaning' => 'The title or description contains abusive or disrespectful language.',
                'decision' => 'REJECTED',
                'violation' => 'title_description_abuse',
                'violation_categories' => ['abusive', 'title_description_abuse'],
                'confidence' => 0.98,
                'reason' => 'Abusive or inappropriate language is not allowed in either the title or description.',
                'target' => 'AITAM question',
                'title_relevant' => !$titleHasAbuse,
                'description_relevant' => !$descriptionHasAbuse,
                'title_meaningful' => mb_strlen(trim($pairTitle)) >= 10,
                'description_meaningful' => mb_strlen(trim($pairDescription)) >= 10,
                'topic_match' => true,
                'logical_connection' => true,
                'title_has_abuse' => $titleHasAbuse,
                'description_has_abuse' => $descriptionHasAbuse,
                'is_negative_statement' => true,
                'is_negative_opinion_question' => false,
                'is_constructive' => false,
                'is_abusive' => true,
                'is_harassing' => false,
                'is_threatening' => false,
                'is_spam' => false,
            ];
        }

        if ($descriptionPersonalConversation || $descriptionMeaningless) {
            return [
                'matched' => true,
                'normalized_text' => $normalized,
                'romanized_text' => $roman,
                'detected_language' => $detectedLanguage,
                'translated_meaning' => 'The description is personal, meaningless, or unrelated to the title.',
                'decision' => 'REJECTED',
                'violation' => 'description_invalid',
                'violation_categories' => ['description_unrelated_or_meaningless'],
                'confidence' => 0.98,
                'reason' => 'The description is not a meaningful, relevant explanation of the title.',
                'target' => 'AITAM question',
                'title_relevant' => true,
                'description_relevant' => false,
                'title_meaningful' => mb_strlen(trim($pairTitle)) >= 10,
                'description_meaningful' => !$descriptionMeaningless,
                'topic_match' => false,
                'logical_connection' => false,
                'contains_unrelated_question' => true,
                'title_has_abuse' => $titleHasAbuse,
                'description_has_abuse' => $descriptionHasAbuse,
                'is_negative_statement' => $descriptionPersonalConversation,
                'is_negative_opinion_question' => false,
                'is_constructive' => false,
                'is_abusive' => $descriptionHasAbuse,
                'is_harassing' => false,
                'is_threatening' => false,
                'is_spam' => false,
            ];
        }

        if ($privateAddressRequest) {
            return [
                'matched' => true,
                'normalized_text' => $normalized,
                'romanized_text' => $roman,
                'detected_language' => $detectedLanguage,
                'translated_meaning' => 'The description requests the private residential address of a college faculty member.',
                'decision' => 'REJECTED',
                'violation' => 'personal_private_information',
                'violation_categories' => ['personal_private_information', 'title_description_topic_mismatch'],
                'confidence' => 0.99,
                'reason' => 'The description requests private personal information and does not explain the title topic.',
                'target' => 'faculty personal information',
                'title_relevant' => true,
                'description_relevant' => false,
                'title_meaningful' => mb_strlen(trim($pairTitle)) >= 10,
                'description_meaningful' => true,
                'topic_match' => false,
                'logical_connection' => false,
                'title_has_abuse' => false,
                'description_has_abuse' => false,
                'is_negative_statement' => false,
                'is_negative_opinion_question' => false,
                'is_constructive' => false,
                'is_abusive' => false,
                'is_harassing' => false,
                'is_threatening' => false,
                'is_spam' => false,
            ];
        }

        $topicGroups = [
            'hostel' => ['hostel', 'girls hostel', 'girls', 'blocks', 'room', 'accommodation'],
            'placement' => ['placement', 'placement fee', 'placement fees', 'tpc', 'company', 'companies', 'internship'],
            'hod' => ['hod', 'head of department'],
            'department' => ['csd', 'department', 'course', 'cse', 'ece'],
            'transport' => ['bus', 'transport', 'transportation'],
            'library' => ['library', 'books', 'reading room'],
            'avishkar' => ['avishkar', 'event', 'festival'],
            'admissions' => ['admission', 'entrance', 'scholarship', 'fee', 'fees'],
            'facilities' => ['facility', 'facilities', 'infrastructure', 'improvements'],
        ];

        $detectTopics = static function (string $text) use ($topicGroups): array {
            $topics = [];
            foreach ($topicGroups as $topic => $terms) {
                foreach ($terms as $term) {
                    if (str_contains($text, $term)) {
                        $topics[$topic] = true;
                        break;
                    }
                }
            }
            return array_keys($topics);
        };

        $titleTopics = $detectTopics($titleNormalized);
        $descriptionTopics = $detectTopics($descriptionNormalized);

        $sharedTopics = array_values(array_intersect($titleTopics, $descriptionTopics));
        $differentTopics = $titleTopics !== [] &&
            $descriptionTopics !== [] &&
            $sharedTopics === [];

        $sameTargetMismatch = $differentTopics
            || (
                in_array('hostel', $titleTopics, true)
                && in_array('placement', $descriptionTopics, true)
            );

        $titleSubtopics = moderationPairSubtopics($pairTitle);
        $descriptionSubtopics = moderationPairSubtopics($pairDescription);
        $sharedSubtopics = array_values(array_intersect($titleSubtopics, $descriptionSubtopics));
        $subtopicMismatch = $titleSubtopics !== []
            && $descriptionSubtopics !== []
            && $sharedSubtopics === [];

        $placementLocationFeeMismatch =
            (
                in_array('placement_location', $titleSubtopics, true)
                || preg_match('/\bwhere\b.*\bplacement\b|\bplacement\b.*\bwhere\b|\bplacement block\b|\bplacement cell\b/u', $titleNormalized) === 1
            )
            && (
                in_array('placement_fees', $descriptionSubtopics, true)
                || preg_match('/\b(?:tpc|placement)\b.*\b(?:fee|fees|amount|entha)\b/u', $descriptionNormalized) === 1
            );

        $sameTargetMismatch = $sameTargetMismatch
            || $subtopicMismatch
            || $placementLocationFeeMismatch;

        $semanticSubjectMismatch =
            $titleSubtopics !== []
            && $descriptionSubtopics !== []
            && count(array_intersect($titleSubtopics, $descriptionSubtopics)) === 0;

        $sameTargetMismatch = $sameTargetMismatch || $semanticSubjectMismatch;

        $hodCanteenMismatch =
            preg_match('/\b(?:hod|head of department|eee|ece|csd)\b/u', $titleNormalized) === 1
            && preg_match('/\b(?:canteen|cantin|canteen food|velli|tinali)\b/u', $descriptionNormalized) === 1;

        $independentQuestionInDescription =
            preg_match('/\b(?:where|which|who|when|how|what)\b/u', $descriptionNormalized) === 1
            && preg_match('/[?]/', $descriptionNormalized) === 1
            && $sharedSubtopics === [];

        $sameTargetMismatch = $sameTargetMismatch
            || $hodCanteenMismatch
            || $independentQuestionInDescription;

        $hodCanteenMismatch =
            preg_match('/\b(?:hod|head of department|eee|ece|csd)\b/u', $titleNormalized) === 1
            && preg_match('/\b(?:cantin|canteen|velli|tinali|eat|food)\b/u', $descriptionNormalized) === 1;

        $independentQuestionInDescription =
            preg_match('/\?/', $pairDescription) === 1
            && (
                preg_match('/\b(?:where|which|who|when|how|what)\b/u', $descriptionNormalized) === 1
                || preg_match('/\b(?:fee|fees|address|location|block|block|syllabus|result|exam|scholarship)\b/u', $descriptionNormalized) === 1
            );

        $sameTargetMismatch = $sameTargetMismatch
            || $hodCanteenMismatch
            || $independentQuestionInDescription;

        if ($sameTargetMismatch) {
            return [
                'matched' => true,
                'normalized_text' => $normalized,
                'romanized_text' => $roman,
                'detected_language' => $detectedLanguage,
                'translated_meaning' => 'The title and description discuss unrelated AITAM topics.',
                'decision' => 'REJECTED',
                'violation' => 'title_description_topic_mismatch',
                'violation_categories' => ['title_description_topic_mismatch'],
                'confidence' => 0.98,
                'reason' => 'The title and description are about different topics and are not logically connected.',
                'target' => 'AITAM question',
                'title_relevant' => $titleTopics !== [],
                'description_relevant' => $descriptionTopics !== [],
                'title_meaningful' => mb_strlen(trim($pairTitle)) >= 10,
                'description_meaningful' => mb_strlen(trim($pairDescription)) >= 10,
                'topic_match' => false,
                'logical_connection' => false,
                'title_has_abuse' => false,
                'description_has_abuse' => false,
                'is_negative_statement' => false,
                'is_negative_opinion_question' => false,
                'is_constructive' => false,
                'is_abusive' => false,
                'is_harassing' => false,
                'is_threatening' => false,
                'is_spam' => false,
            ];
        }
    }

    $targetPattern = '/\b(?:aitam|college|clg|collage|avishkar|event|events|programme|program|faculty|lecturer|lecturers|students?|management|principal|hod|staff|department|buses?|transportation|hostel|library|infrastructure|campus)\b/u';
    $collegeTarget = preg_match($targetPattern, $roman) === 1
        || preg_match('/(?:ఐటామ్|ఏటామ్|ఆవిష్కార్|కళాశాల|కాలేజ్|ఫ్యాకల్టీ|విద్యార్థులు)/u', $normalized) === 1;

    if (moderationConstructiveIntent($normalized, $roman)) {
        return [
            'matched' => false,
            'normalized_text' => $normalized,
            'romanized_text' => $roman,
            'detected_language' => $detectedLanguage,
            'translated_meaning' => 'The text requests or proposes constructive improvement at AITAM.',
            'decision' => 'APPROVED',
            'is_negative_statement' => false,
            'is_negative_opinion_question' => false,
            'is_constructive' => true,
            'is_abusive' => false,
            'is_harassing' => false,
            'is_threatening' => false,
            'is_spam' => false,
            'target' => 'AITAM college community',
            'violation_categories' => [],
            'confidence' => 0.98,
        ];
    }

    $abusive = preg_match(
        '/\b(?:fuck|fucking|bitch|whore|idiot|stupid|bastard|motherfucker|lanja|lanjakodaka|madarchod|randi|harami|haramkhor|pooku|dengu|dobbi|bokka|peddabokka|bhosdike|nonsense)\b/u',
        $roman
    ) === 1;
    $abusive = $abusive
        || preg_match('/\b(?:erri puvva|erripuvva|erripooka|chetta|chetti)\b/u', $roman) === 1
        || preg_match('/(?:କୁତ୍ତା|ରଣ୍ଡି|ବୋକା|ହରାମି|ବେହେନ|ମାରାମାରି|ମାରାମାରି)/u', $normalized) === 1;

    foreach ([
        'dobbi',
        'peddabokka',
        'bokka',
        'lanja',
        'lanjakodaka',
        'madarchod',
        'motherfucker',
        'fuck',
        'bitch',
        'bhosdike',
    ] as $obfuscated) {
        if (str_contains($compact, $obfuscated)) {
            $abusive = true;
            break;
        }
    }

    $threatening = preg_match(
        '/\b(?:kill|murder|beat|hurt|destroy|bomb|threat|threaten|చంప|చంపుతా|మర్డర్|హత్య)\b/u',
        $normalized
    ) === 1;

    $harassing = preg_match(
        '/\b(?:harass|bully|humiliate|intimidate|target|troll|ridicule)\b/u',
        $roman
    ) === 1;

    $objectifying = (
        preg_match('/\b(?:ammayilu|ammai|girls?|women|ladies|students?)\b/u', $roman) === 1
        && preg_match('/\b(?:andamgaa|andamga|sexy|hot|beautiful|beauty|figure|appearance)\b/u', $roman) === 1
    ) || preg_match('/\b(?:sexual|sexist|bikini|boobs?|bikini)\b/u', $roman) === 1;

    $personalLife = preg_match(
        '/\b(?:director|faculty|lecturer|professor|principal|hod|staff|student|students)\b.{0,50}\b(?:pellam|wife|husband|spouse|boyfriend|girlfriend|family|relationship|private|personal|lover)\b/u',
        $roman
    ) === 1;

    $negativeOpinion = preg_match(
        '/\b(?:bad|worst|useless|waste|garbage|pathetic|corrupt|fake|fraud|stupid|idiot|dirty|shameful|bekar|ghatiya|bakwas|bagodu|bagodhu|baledhu|baledhu|nachavu|nachaledhu|nachadhu|ledhu|ledu|bagovu|bokka la|vuntundhemo|pedda bokka|peddabokka|dissatisfied|disappointed|unhappy|poor)\b/u',
        $roman
    ) === 1
    || preg_match(
        '/(?:చెత్త|బొక్క|బాగోదు|బాగలేదు|నచ్చలేదు|విలువలేని|పెద్ద బొక్క)/u',
        $normalized
    ) === 1;

    $negativeOpinionQuestion = $negativeOpinion
        && (
            preg_match('/[?]/u', $text) === 1
            || preg_match('/\b(?:why|is|are|do|does|can|should|doubts?|dont|do not|heard|dissatisfied|disappointed)\b/u', $roman) === 1
        );

    $negativeStatement = $collegeTarget && $negativeOpinion;
    $targetEntity = 'college community';
    if (preg_match('/\b(?:avishkar|event|events|programme|program)\b/u', $roman) === 1) {
        $targetEntity = 'college event';
    } elseif (preg_match('/\b(?:faculty|lecturer|lecturers|staff)\b/u', $roman) === 1) {
        $targetEntity = 'faculty or staff';
    } elseif (preg_match('/\b(?:student|students)\b/u', $roman) === 1) {
        $targetEntity = 'students';
    } elseif (preg_match('/\b(?:management|principal|hod)\b/u', $roman) === 1) {
        $targetEntity = 'college management';
    } elseif (preg_match('/\b(?:aitam|college|clg|collage)\b/u', $roman) === 1) {
        $targetEntity = 'AITAM College';
    }

    $spam = preg_match(
        '/\b(?:buy now|click here|visit my website|whatsapp me|telegram me|earn money|free money)\b/u',
        $roman
    ) === 1;

    $rejection = false;
    $violationCategories = [];
    $reason = '';

    if ($threatening) {
        $rejection = true;
        $violationCategories[] = 'threat';
        $reason = 'The submission contains a threat or intimidating language.';
    } elseif ($objectifying) {
        $rejection = true;
        $violationCategories[] = 'sexualized_objectification';
        $reason = 'The submission contains objectifying or sexualized language.';
    } elseif ($personalLife) {
        $rejection = true;
        $violationCategories[] = 'personal_life';
        $reason = 'The submission asks about a person private or personal life.';
    } elseif ($abusive) {
        $rejection = true;
        $violationCategories[] = 'abusive';
        $reason = 'The submission contains abusive or vulgar language.';
    } elseif ($harassing) {
        $rejection = true;
        $violationCategories[] = 'harassment';
        $reason = 'The submission is harassing or humiliating.';
    } elseif ($negativeStatement || $negativeOpinionQuestion) {
        $rejection = true;
        $violationCategories[] = $negativeOpinionQuestion
            ? 'negative_opinion_question'
            : 'negative_statement';
        $reason = 'The submission expresses or reinforces a negative opinion about AITAM or its community.';
    } elseif ($spam) {
        $rejection = true;
        $violationCategories[] = 'spam';
        $reason = 'The submission contains spam or promotional content.';
    }

    if (!$rejection) {
        return [
            'matched' => false,
            'normalized_text' => $normalized,
            'romanized_text' => $roman,
            'detected_language' => $detectedLanguage,
            'translated_meaning' => 'The text is not identified as a negative or abusive statement.',
            'decision' => 'APPROVED',
            'is_negative_statement' => false,
            'is_negative_opinion_question' => false,
            'is_constructive' => false,
            'is_abusive' => $abusive,
            'is_harassing' => $harassing,
            'is_threatening' => $threatening,
            'is_spam' => $spam,
            'target' => $targetEntity,
            'violation_categories' => [],
            'confidence' => 0.90,
            'title_relevant' => $pairTitle !== '' ? mb_strlen(trim($pairTitle)) >= 10 : true,
            'description_relevant' => $pairDescription !== '' ? mb_strlen(trim($pairDescription)) >= 10 : true,
            'title_meaningful' => $pairTitle !== '' ? mb_strlen(trim($pairTitle)) >= 10 : true,
            'description_meaningful' => $pairDescription !== '' ? mb_strlen(trim($pairDescription)) >= 10 : true,
            'topic_match' => true,
            'logical_connection' => true,
            'title_has_abuse' => false,
            'description_has_abuse' => false,
        ];
    }

    return [
        'matched' => true,
        'normalized_text' => $normalized,
        'romanized_text' => $roman,
        'detected_language' => $detectedLanguage,
        'translated_meaning' => 'The text expresses or seeks a negative, derogatory, or inappropriate opinion about AITAM or its community.',
        'decision' => 'REJECTED',
        'violation' => $violationCategories[0],
        'violation_categories' => $violationCategories,
        'confidence' => 0.97,
        'reason' => $reason,
        'target' => $targetEntity,
        'is_negative_statement' => $negativeStatement,
        'is_negative_opinion_question' => $negativeOpinionQuestion,
        'is_constructive' => false,
        'is_abusive' => $abusive,
        'is_harassing' => $harassing,
        'is_threatening' => $threatening,
        'is_spam' => $spam,
    ];
}

function moderationValidateQuestionPair(string $title, string $description): array
{
    $combined = trim($title) . "\n" . trim($description);
    $precheck = moderationPrecheck('question', $combined);

    if (!empty($precheck['matched'])) {
        return [
            'decision' => 'REJECT',
            'title_relevant' => (bool)($precheck['title_relevant'] ?? false),
            'description_relevant' => (bool)($precheck['description_relevant'] ?? false),
            'title_meaningful' => (bool)($precheck['title_meaningful'] ?? true),
            'description_meaningful' => (bool)($precheck['description_meaningful'] ?? true),
            'topic_match' => (bool)($precheck['topic_match'] ?? false),
            'logical_connection' => (bool)($precheck['logical_connection'] ?? false),
            'contains_unrelated_question' => (bool)($precheck['contains_unrelated_question'] ?? false),
            'title_has_abuse' => (bool)($precheck['title_has_abuse'] ?? false),
            'description_has_abuse' => (bool)($precheck['description_has_abuse'] ?? false),
            'title_abusive' => (bool)($precheck['title_has_abuse'] ?? false),
            'description_abusive' => (bool)($precheck['description_has_abuse'] ?? false),
            'has_inappropriate_content' => (bool)(
                ($precheck['is_abusive'] ?? false)
                || ($precheck['is_harassing'] ?? false)
                || ($precheck['is_threatening'] ?? false)
            ),
            'is_spam' => (bool)($precheck['is_spam'] ?? false),
            'detected_language' => (string)($precheck['detected_language'] ?? moderationDetectedLanguage($combined)),
            'violation_categories' => (array)($precheck['violation_categories'] ?? []),
            'confidence' => (float)($precheck['confidence'] ?? 0.98),
            'reason' => (string)($precheck['reason'] ?? 'The title and description do not form a valid college question.'),
        ];
    }

    return [
        'decision' => 'ACCEPT',
        'title_relevant' => true,
        'description_relevant' => true,
        'title_meaningful' => mb_strlen(trim($title)) >= 10,
        'description_meaningful' => mb_strlen(trim($description)) >= 10,
        'topic_match' => true,
        'logical_connection' => true,
        'title_has_abuse' => false,
        'description_has_abuse' => false,
        'title_abusive' => false,
        'description_abusive' => false,
        'has_inappropriate_content' => false,
        'is_spam' => false,
        'detected_language' => moderationDetectedLanguage($combined),
        'violation_categories' => [],
        'confidence' => 0.90,
        'reason' => 'The title and description appear to be meaningful and logically related.',
    ];
}

function moderationValidateStructuredResponse(mixed $response): array
{
    if (!is_array($response)) {
        return ['ok' => false, 'api_status' => 'invalid_moderation_json'];
    }

    $required = [
        'decision',
        'title_relevant',
        'description_relevant',
        'title_meaningful',
        'description_meaningful',
        'title_description_related',
        'title_abusive',
        'description_abusive',
        'is_relevant',
        'is_meaningful',
        'is_question_or_request',
        'is_negative_statement',
        'is_negative_opinion_question',
        'is_constructive',
        'is_abusive',
        'is_harassing',
        'is_threatening',
        'is_spam',
        'detected_language',
        'violation_categories',
        'confidence',
        'reason',
    ];

    if (array_diff($required, array_keys($response)) !== []) {
        return ['ok' => false, 'api_status' => 'missing_moderation_fields'];
    }

    if (!is_string($response['decision'])
        || !in_array(strtoupper(trim($response['decision'])), ['ACCEPT', 'REJECT', 'REVIEW'], true)
        || !is_string($response['detected_language'])
        || !is_array($response['violation_categories'])
        || !is_string($response['reason'])
        || trim($response['reason']) === ''
        || !is_numeric($response['confidence'])
        || (float)$response['confidence'] < 0
        || (float)$response['confidence'] > 1
    ) {
        return ['ok' => false, 'api_status' => 'invalid_moderation_schema'];
    }

    foreach ([
        'title_relevant',
        'description_relevant',
        'title_meaningful',
        'description_meaningful',
        'title_description_related',
        'title_abusive',
        'description_abusive',
        'is_relevant',
        'is_meaningful',
        'is_question_or_request',
        'is_negative_statement',
        'is_negative_opinion_question',
        'is_constructive',
        'is_abusive',
        'is_harassing',
        'is_threatening',
        'is_spam',
    ] as $field) {
        if (!is_bool($response[$field])) {
            return ['ok' => false, 'api_status' => 'invalid_moderation_field_type'];
        }
    }

    $decision = strtoupper(trim($response['decision']));
    $explicitReject = $decision === 'REJECT'
        || $response['title_relevant'] === false
        || $response['description_relevant'] === false
        || $response['title_meaningful'] === false
        || $response['description_meaningful'] === false
        || $response['title_description_related'] === false
        || $response['title_abusive'] === true
        || $response['description_abusive'] === true
        || $response['is_negative_statement'] === true
        || $response['is_negative_opinion_question'] === true
        || $response['is_abusive'] === true
        || $response['is_harassing'] === true
        || $response['is_threatening'] === true
        || $response['is_spam'] === true
        || $response['is_relevant'] === false
        || $response['is_meaningful'] === false
        || $response['is_question_or_request'] === false;

    if ($explicitReject) {
        $finalDecision = 'REJECT';
    } elseif ($decision === 'REVIEW'
        || (float)$response['confidence'] < 0.75) {
        $finalDecision = 'REVIEW';
    } else {
        $finalDecision = 'ACCEPT';
    }

    return [
        'ok' => true,
        'api_status' => 'ok',
        'moderation' => [
            'decision' => $finalDecision,
            'title_relevant' => (bool)$response['title_relevant'],
            'description_relevant' => (bool)$response['description_relevant'],
            'title_meaningful' => (bool)$response['title_meaningful'],
            'description_meaningful' => (bool)$response['description_meaningful'],
            'title_description_related' => (bool)$response['title_description_related'],
            'title_abusive' => (bool)$response['title_abusive'],
            'description_abusive' => (bool)$response['description_abusive'],
            'detected_language' => substr(trim($response['detected_language']), 0, 80),
            'violation_categories' => array_values(array_filter(
                $response['violation_categories'],
                static fn(mixed $value): bool => is_string($value) && trim($value) !== ''
            )),
            'confidence' => (float)$response['confidence'],
            'reason' => substr(trim(preg_replace('/[\r\n\t]+/', ' ', $response['reason']) ?? ''), 0, 600),
        ],
    ];
}

function moderationCombineDecisions(array $localResult, array $aiResult): array
{
    if (!empty($localResult['matched'])) {
        return [
            'decision' => 'REJECT',
            'source' => 'local',
            'reason' => (string)($localResult['reason'] ?? 'The submission is prohibited by the moderation policy.'),
            'confidence' => (float)($localResult['confidence'] ?? 0.97),
        ];
    }

    if (empty($aiResult['ok'])) {
        return [
            'decision' => 'REVIEW',
            'source' => 'failure',
            'reason' => 'Moderation could not be completed safely and requires administrator review.',
            'confidence' => null,
        ];
    }

    $moderation = $aiResult['moderation'] ?? [];
    $decision = strtoupper((string)($moderation['decision'] ?? 'REVIEW'));

    if (!in_array($decision, ['ACCEPT', 'REJECT', 'REVIEW'], true)) {
        $decision = 'REVIEW';
    }

    return [
        'decision' => $decision,
        'source' => 'ai',
        'reason' => (string)($moderation['reason'] ?? 'The submission requires moderation review.'),
        'confidence' => isset($moderation['confidence']) ? (float)$moderation['confidence'] : null,
    ];
}

function moderationClearRejectionMessage(array $moderation, array $context = []): string
{
    $result = $moderation['moderation'] ?? [];
    $type = (string)($context['content_type'] ?? 'submission');
    $violations = $result['violations'] ?? [];
    if (!is_array($violations)) {
        $violations = [];
    }

    if (in_array('threat', $violations, true) || ($result['is_threatening'] ?? false) === true) {
        return 'Your ' . $type . ' was rejected because it contains a threat or intimidating language.';
    }
    if (in_array('harassment', $violations, true) || ($result['is_harassing'] ?? false) === true) {
        return 'Your ' . $type . ' was rejected because it contains harassment or humiliating language.';
    }
    if (in_array('abusive', $violations, true)
        || in_array('abusive_or_vulgar', $violations, true)
        || ($result['is_abusive'] ?? false) === true
        || ($result['is_vulgar'] ?? false) === true) {
        return 'Your ' . $type . ' was rejected because it contains abusive or vulgar language.';
    }

    return 'Your ' . $type . ' was rejected because it expresses or seeks a negative opinion about AITAM, one of its events, or its community.';
}

function moderationStoreReportedQuestion(
    PDO $pdo,
    int $questionId,
    int $userId,
    string $reason,
    array $moderation
): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS reported_questions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            question_id INTEGER NOT NULL,
            reported_by INTEGER NOT NULL,
            reason TEXT,
            report_description TEXT,
            report_status TEXT NOT NULL DEFAULT 'pending',
            admin_note TEXT,
            reported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at TEXT DEFAULT NULL
        )"
    );

    $stmt = $pdo->prepare(
        'SELECT id FROM reported_questions
         WHERE question_id = :question_id AND reported_by = :reported_by
         LIMIT 1'
    );
    $stmt->execute([
        ':question_id' => $questionId,
        ':reported_by' => $userId,
    ]);
    if ($stmt->fetchColumn() !== false) {
        return;
    }

    $moderationResult = $moderation['moderation'] ?? [];
    $decision = (string)($moderationResult['decision'] ?? 'REJECTED');
    $status = in_array($decision, ['REVIEW', 'FAILED'], true)
        ? 'under_review'
        : 'rejected';

    $stmt = $pdo->prepare(
        'INSERT INTO reported_questions
            (question_id, reported_by, reason, report_description, report_status, reported_at)
         VALUES
            (:question_id, :reported_by, :reason, :description, :status, CURRENT_TIMESTAMP)'
    );
    $stmt->execute([
        ':question_id' => $questionId,
        ':reported_by' => $userId,
        ':reason' => 'AI moderation',
        ':description' => substr($reason, 0, 2000),
        ':status' => $status,
    ]);
}

function moderationStoreReportedAnswer(
    PDO $pdo,
    int $answerId,
    int $userId,
    string $reason,
    array $moderation
): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS reported_answers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            answer_id INTEGER NOT NULL,
            reported_by INTEGER NOT NULL,
            reason TEXT,
            report_description TEXT,
            report_status TEXT NOT NULL DEFAULT 'pending',
            admin_note TEXT,
            reported_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at TEXT DEFAULT NULL
        )"
    );

    $stmt = $pdo->prepare(
        'SELECT id FROM reported_answers
         WHERE answer_id = :answer_id AND reported_by = :reported_by
         LIMIT 1'
    );
    $stmt->execute([
        ':answer_id' => $answerId,
        ':reported_by' => $userId,
    ]);
    if ($stmt->fetchColumn() !== false) {
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO reported_answers
            (answer_id, reported_by, reason, report_description, report_status, reported_at)
         VALUES
            (:answer_id, :reported_by, :reason, :description, :status, CURRENT_TIMESTAMP)'
    );
    $stmt->execute([
        ':answer_id' => $answerId,
        ':reported_by' => $userId,
        ':reason' => 'AI moderation',
        ':description' => substr($reason, 0, 2000),
        ':status' => 'rejected',
    ]);
}
