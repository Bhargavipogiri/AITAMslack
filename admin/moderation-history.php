<?php

require_once __DIR__ . '/includes/auth.php';
require_admin();

function moderation_history_escape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$searchInput = $_GET['search'] ?? '';
$search = is_string($searchInput) ? trim($searchInput) : '';
if (function_exists('mb_substr')) {
    $search = mb_substr($search, 0, 150, 'UTF-8');
} else {
    $search = substr($search, 0, 150);
}

$validDate = static function ($value): string {
    if (!is_string($value) || $value === '') {
        return '';
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();

    if (
        !$date ||
        ($dateErrors !== false &&
            ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
        $date->format('Y-m-d') !== $value
    ) {
        return '';
    }

    return $value;
};

$fromDate = $validDate($_GET['from'] ?? '');
$toDate = $validDate($_GET['to'] ?? '');
$filterError = '';

if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    $fromDate = '';
    $toDate = '';
    $filterError = 'The start date must not be after the end date.';
}

$requestedPage = filter_var(
    $_GET['page'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$page = $requestedPage !== false ? (int)$requestedPage : 1;
$perPage = 10;

$searchTextSql = static function (array $expressions): string {
    $terms = array_map(
        static function (string $expression): string {
            return "COALESCE(CONVERT(({$expression}) USING utf8mb4) COLLATE utf8mb4_unicode_ci, '')";
        },
        $expressions
    );

    return "CONCAT_WS(' ', " . implode(', ', $terms) . ') COLLATE utf8mb4_unicode_ci';
};

$moderationDescription = "
    CONCAT(
        CASE
            WHEN me.content_type = 'question' THEN
                CONCAT(
                    'Question #', me.content_id,
                    CASE
                        WHEN q.question_title IS NOT NULL AND q.question_title <> ''
                            THEN CONCAT(', \"', q.question_title, '\"')
                        ELSE ''
                    END,
                    CASE
                        WHEN question_author.full_name IS NOT NULL
                            THEN CONCAT(
                                ' by Student ',
                                question_author.full_name,
                                ' (User ID: ',
                                question_author.user_id,
                                ')'
                            )
                        ELSE ''
                    END,
                    ' was ',
                    CASE me.admin_decision
                        WHEN 'APPROVED' THEN 'approved'
                        ELSE 'rejected'
                    END,
                    ' by Admin.'
                )
            ELSE
                CONCAT(
                    'Answer #', me.content_id,
                    CASE
                        WHEN a.answer_text IS NOT NULL AND a.answer_text <> ''
                            THEN CONCAT(' (\"', LEFT(a.answer_text, 180), '\")')
                        ELSE ''
                    END,
                    CASE
                        WHEN answer_author.full_name IS NOT NULL
                            THEN CONCAT(
                                ' by Student ',
                                answer_author.full_name,
                                ' (User ID: ',
                                answer_author.user_id,
                                ')'
                            )
                        ELSE ''
                    END,
                    ' was ',
                    CASE me.admin_decision
                        WHEN 'APPROVED' THEN 'published'
                        ELSE 'hidden'
                    END,
                    ' by Admin.'
                )
        END
    )
";

$moderationSearchSql = $searchTextSql([
    $moderationDescription,
    'me.content_type',
    'me.admin_decision',
    'CAST(me.content_id AS CHAR)',
    'me.admin_reviewer_id',
    'q.question_title',
    'q.question_description',
    'a.answer_text',
    'question_author.full_name',
    'answer_author.full_name'
]);

$moderationHistorySql = "
    SELECT
        ({$moderationDescription}) COLLATE utf8mb4_unicode_ci AS description,
        me.created_at AS created_at,
        me.id AS source_id,
        1 AS source_order,
        'moderation_events' COLLATE utf8mb4_unicode_ci AS module,
        me.admin_decision COLLATE utf8mb4_unicode_ci AS action_type,
        me.content_id AS target_id,
        CAST(NULL AS CHAR) COLLATE utf8mb4_unicode_ci AS new_values,
        {$moderationSearchSql} AS search_text
    FROM moderation_events me
    LEFT JOIN questions q
        ON me.content_type = 'question'
       AND q.id = me.content_id
    LEFT JOIN users question_author
        ON question_author.user_id = q.user_id
    LEFT JOIN answers a
        ON me.content_type = 'answer'
       AND a.id = me.content_id
    LEFT JOIN users answer_author
        ON answer_author.user_id = a.user_id
    WHERE me.event_type = 'ADMIN'
      AND me.admin_decision IN ('APPROVED', 'REJECTED')
";

$activityDescription = "
    CASE
        WHEN logs.module = 'users' AND logs.target_id IS NOT NULL THEN
            CONCAT(
                'Student ',
                COALESCE(NULLIF(affected_user.full_name, ''), CONCAT('User #', logs.target_id)),
                ' (User ID: ',
                logs.target_id,
                ') was ',
                CASE LOWER(logs.action_type)
                    WHEN 'blocked' THEN 'blocked'
                    WHEN 'block' THEN 'blocked'
                    WHEN 'restricted' THEN 'blocked'
                    WHEN 'activated' THEN 'activated'
                    WHEN 'unblocked' THEN 'activated'
                    WHEN 'unrestrict' THEN 'activated'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module = 'events' AND event_record.event_id IS NOT NULL THEN
            CONCAT(
                'Event \"', event_record.event_title, '\" was ',
                CASE LOWER(logs.action_type)
                    WHEN 'created' THEN 'created'
                    WHEN 'added' THEN 'created'
                    WHEN 'updated' THEN 'updated'
                    WHEN 'edited' THEN 'updated'
                    WHEN 'deleted' THEN 'deleted'
                    WHEN 'removed' THEN 'deleted'
                    ELSE 'changed'
                END,
                ' by Admin.'
            )
        WHEN logs.module = 'reports' AND user_report.report_id IS NOT NULL THEN
            CONCAT(
                'Report #', user_report.report_id,
                CASE
                    WHEN user_report.subject IS NOT NULL AND user_report.subject <> ''
                        THEN CONCAT(' (\"', user_report.subject, '\")')
                    ELSE ''
                END,
                ' was ',
                CASE LOWER(logs.action_type)
                    WHEN 'resolved' THEN 'resolved'
                    WHEN 'dismissed' THEN 'dismissed'
                    WHEN 'reviewed' THEN 'reviewed'
                    WHEN 'under_review' THEN 'marked under review'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module = 'reported_answers' AND answer_report.id IS NOT NULL THEN
            CONCAT(
                'Report #', answer_report.id,
                ' about Answer #', reported_answer.id,
                CASE
                    WHEN reported_answer.answer_text IS NOT NULL
                         AND reported_answer.answer_text <> ''
                        THEN CONCAT(' (\"', LEFT(reported_answer.answer_text, 180), '\")')
                    ELSE ''
                END,
                ' was ',
                CASE LOWER(logs.action_type)
                    WHEN 'resolved' THEN 'resolved'
                    WHEN 'dismissed' THEN 'dismissed'
                    WHEN 'reviewed' THEN 'reviewed'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module IN ('questions', 'question') AND question_record.id IS NOT NULL THEN
            CONCAT(
                'Question #', question_record.id,
                CASE
                    WHEN question_record.question_title IS NOT NULL
                         AND question_record.question_title <> ''
                        THEN CONCAT(', \"', question_record.question_title, '\"')
                    ELSE ''
                END,
                ' was ',
                CASE LOWER(logs.action_type)
                    WHEN 'approve' THEN 'approved'
                    WHEN 'approved' THEN 'approved'
                    WHEN 'publish' THEN 'approved'
                    WHEN 'published' THEN 'approved'
                    WHEN 'reject' THEN 'rejected'
                    WHEN 'rejected' THEN 'rejected'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module IN ('answers', 'answer') AND answer_record.id IS NOT NULL THEN
            CONCAT(
                'Answer #', answer_record.id,
                CASE
                    WHEN answer_record.answer_text IS NOT NULL
                         AND answer_record.answer_text <> ''
                        THEN CONCAT(' (\"', LEFT(answer_record.answer_text, 180), '\")')
                    ELSE ''
                END,
                ' was ',
                CASE LOWER(logs.action_type)
                    WHEN 'approve' THEN 'published'
                    WHEN 'approved' THEN 'published'
                    WHEN 'publish' THEN 'published'
                    WHEN 'published' THEN 'published'
                    WHEN 'reject' THEN 'hidden'
                    WHEN 'rejected' THEN 'hidden'
                    WHEN 'hide' THEN 'hidden'
                    WHEN 'hidden' THEN 'hidden'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module = 'verified_facts' AND verified_fact.id IS NOT NULL THEN
            CONCAT(
                'Verified fact #', verified_fact.id,
                ' (', verified_fact.category, ')',
                CASE
                    WHEN verified_fact.fact_text IS NOT NULL
                         AND verified_fact.fact_text <> ''
                        THEN CONCAT(': \"', LEFT(verified_fact.fact_text, 160), '\"')
                    ELSE ''
                END,
                ' was ',
                CASE LOWER(logs.action_type)
                    WHEN 'created' THEN 'added'
                    WHEN 'added' THEN 'added'
                    WHEN 'retired' THEN 'retired'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module = 'replies' AND logs.target_id IS NOT NULL THEN
            CONCAT(
                'Reply #', logs.target_id, ' was ',
                CASE LOWER(logs.action_type)
                    WHEN 'approved' THEN 'approved'
                    WHEN 'hidden' THEN 'hidden'
                    WHEN 'deleted' THEN 'removed'
                    ELSE 'updated'
                END,
                ' by Admin.'
            )
        WHEN logs.module = 'platform_settings' THEN
            'Platform settings were updated by Admin.'
        WHEN logs.module = 'notification_preferences' THEN
            'Notification preferences were updated by Admin.'
        WHEN logs.target_id IS NOT NULL THEN
            CONCAT(logs.description, ' (', logs.module, ' #', logs.target_id, ')')
        ELSE logs.description
    END
";

$activitySearchSql = $searchTextSql([
    $activityDescription,
    'logs.description',
    'logs.module',
    'logs.action_type',
    'CAST(logs.target_id AS CHAR)',
    'logs.old_values',
    'logs.new_values',
    'affected_user.full_name',
    'question_record.question_title',
    'question_record.question_description',
    'answer_record.answer_text',
    'event_record.event_title',
    'event_record.event_description',
    'event_record.venue',
    'user_report.subject',
    'user_report.description',
    'answer_report.reason',
    'answer_report.report_description',
    'reported_answer.answer_text',
    'reported_question.question_title',
    'verified_fact.category',
    'verified_fact.fact_text'
]);

$activityHistorySql = "
    SELECT
        ({$activityDescription}) COLLATE utf8mb4_unicode_ci AS description,
        logs.created_at AS created_at,
        logs.id AS source_id,
        0 AS source_order,
        logs.module COLLATE utf8mb4_unicode_ci AS module,
        logs.action_type COLLATE utf8mb4_unicode_ci AS action_type,
        logs.target_id AS target_id,
        logs.new_values COLLATE utf8mb4_unicode_ci AS new_values,
        {$activitySearchSql} AS search_text
    FROM admin_activity_logs logs
    LEFT JOIN users affected_user
        ON logs.module = 'users'
       AND affected_user.user_id = logs.target_id
    LEFT JOIN questions question_record
        ON logs.module IN ('questions', 'question')
       AND question_record.id = logs.target_id
    LEFT JOIN answers answer_record
        ON logs.module IN ('answers', 'answer')
       AND answer_record.id = logs.target_id
    LEFT JOIN events event_record
        ON logs.module = 'events'
       AND event_record.event_id = logs.target_id
    LEFT JOIN user_reports user_report
        ON logs.module = 'reports'
       AND user_report.report_id = logs.target_id
    LEFT JOIN reported_answers answer_report
        ON logs.module = 'reported_answers'
       AND answer_report.id = logs.target_id
    LEFT JOIN answers reported_answer
        ON reported_answer.id = answer_report.answer_id
    LEFT JOIN questions reported_question
        ON reported_question.id = reported_answer.question_id
    LEFT JOIN verified_college_facts verified_fact
        ON logs.module = 'verified_facts'
       AND verified_fact.id = logs.target_id
";

$historySql = "
    SELECT
        activity.description,
        activity.created_at,
        activity.source_id,
        activity.source_order,
        activity.module,
        activity.action_type,
        activity.target_id,
        activity.new_values,
        activity.search_text
    FROM (
        SELECT
            logged_activity.description,
            logged_activity.created_at,
            logged_activity.source_id,
            logged_activity.source_order,
            logged_activity.module,
            logged_activity.action_type,
            logged_activity.target_id,
            logged_activity.new_values,
            logged_activity.search_text
        FROM ({$activityHistorySql}) logged_activity
        WHERE NOT EXISTS (
            SELECT 1
            FROM ({$moderationHistorySql}) moderation
            WHERE moderation.description = logged_activity.description
              AND moderation.created_at = logged_activity.created_at
        )

        UNION ALL

        SELECT
            moderation.description,
            moderation.created_at,
            moderation.source_id,
            moderation.source_order,
            moderation.module,
            moderation.action_type,
            moderation.target_id,
            moderation.new_values,
            moderation.search_text
        FROM ({$moderationHistorySql}) moderation
    ) activity
";

$filters = [];
$filterParams = [];

if ($search !== '') {
    $filters[] = 'history.search_text LIKE :search';
    $filterParams[':search'] = '%' . $search . '%';
}

if ($fromDate !== '') {
    $filters[] = 'history.created_at >= :from_date';
    $filterParams[':from_date'] = $fromDate . ' 00:00:00';
}

if ($toDate !== '') {
    $toDateExclusive = (new DateTimeImmutable($toDate))
        ->modify('+1 day')
        ->format('Y-m-d');
    $filters[] = 'history.created_at < :to_date';
    $filterParams[':to_date'] = $toDateExclusive . ' 00:00:00';
}

$whereSql = $filters === [] ? '' : ' WHERE ' . implode(' AND ', $filters);
$activities = [];
$totalActivities = 0;
$totalPages = 1;
$databaseError = false;

try {
    $countStatement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM ({$historySql}) history
         {$whereSql}"
    );
    $countStatement->execute($filterParams);
    $totalActivities = (int)$countStatement->fetchColumn();
    $totalPages = max(1, (int)ceil($totalActivities / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $activityStatement = $pdo->prepare(
        "SELECT
            history.description,
            history.created_at,
            history.module,
            history.new_values
         FROM ({$historySql}) history
         {$whereSql}
         ORDER BY history.created_at DESC, history.source_order DESC, history.source_id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($filterParams as $parameter => $value) {
        $activityStatement->bindValue($parameter, $value, PDO::PARAM_STR);
    }
    $activityStatement->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $activityStatement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $activityStatement->execute();
    $activities = $activityStatement->fetchAll(PDO::FETCH_ASSOC);

    foreach ($activities as &$activity) {
        if (
            in_array($activity['module'], ['platform_settings', 'notification_preferences'], true) &&
            is_string($activity['new_values'])
        ) {
            $changedValues = json_decode($activity['new_values'], true);
            if (is_array($changedValues) && $changedValues !== []) {
                $settingNames = implode(', ', array_map('strval', array_keys($changedValues)));
                $activity['description'] = $activity['module'] === 'platform_settings'
                    ? 'Platform settings (' . $settingNames . ') were updated by Admin.'
                    : 'Notification preferences (' . $settingNames . ') were updated by Admin.';
            }
        }
    }
    unset($activity);
} catch (PDOException $exception) {
    error_log('Moderation history query failed: ' . $exception->getMessage());
    $databaseError = true;
}

$offset = ($page - 1) * $perPage;
$rangeStart = max(1, $page - 2);
$rangeEnd = min($totalPages, $page + 2);

$pageUrl = static function (int $targetPage) use ($search, $fromDate, $toDate): string {
    $query = ['page' => $targetPage];
    if ($search !== '') {
        $query['search'] = $search;
    }
    if ($fromDate !== '') {
        $query['from'] = $fromDate;
    }
    if ($toDate !== '') {
        $query['to'] = $toDate;
    }

    return '?' . http_build_query($query);
};

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Moderation History | AITAM Slack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <style>
        .moderation-history-page {
            padding-bottom: 32px;
        }

        .moderation-history-page .page-heading {
            margin-bottom: 22px;
        }

        .moderation-history-page .page-heading h2 {
            color: var(--text-primary);
            font-size: 24px;
            font-weight: 700;
            margin-bottom: 6px;
        }

        .moderation-history-page .page-heading p {
            color: var(--text-muted);
            font-size: 14px;
            margin: 0;
        }

        .history-panel {
            background: var(--bg-surface);
            border: 1px solid var(--border-default);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-sm);
            overflow: hidden;
        }

        .history-filters {
            display: grid;
            grid-template-columns: minmax(200px, 2fr) repeat(2, minmax(150px, 1fr)) auto;
            align-items: end;
            gap: 12px;
            padding: 18px;
            border-bottom: 1px solid var(--border-default);
        }

        .history-filters label {
            display: block;
            color: var(--text-secondary);
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 6px;
        }

        .history-filters .form-control {
            min-height: 40px;
            background-color: var(--bg-surface);
            border-color: var(--border-strong);
            color: var(--text-primary);
        }

        .history-filters .form-control:focus {
            border-color: var(--color-blue-500);
            box-shadow: 0 0 0 3px var(--focus-ring);
        }

        .history-filters .btn-primary {
            min-height: 40px;
            background: var(--color-primary);
            border-color: var(--color-primary);
        }

        .history-filters .btn-outline-secondary {
            min-height: 40px;
            border-color: var(--border-strong);
            color: var(--text-secondary);
        }

        .history-table {
            margin: 0;
            color: var(--text-primary);
        }

        .history-table thead th {
            padding: 14px 18px;
            background: var(--bg-surface-muted);
            border-bottom: 1px solid var(--border-default);
            color: var(--text-secondary);
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .03em;
            text-transform: uppercase;
        }

        .history-table tbody td {
            padding: 16px 18px;
            background: var(--bg-surface);
            border-color: var(--border-default);
            color: var(--text-primary);
            vertical-align: middle;
        }

        .history-table tbody td:first-child {
            overflow-wrap: anywhere;
        }

        .history-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .history-time {
            color: var(--text-secondary);
            white-space: nowrap;
        }

        .history-empty {
            padding: 42px 18px !important;
            color: var(--text-muted) !important;
            text-align: center;
        }

        .moderation-history-page .admin-pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 14px 18px;
            border-top: 1px solid var(--border-default);
            color: var(--text-muted);
            font-size: 13px;
        }

        .moderation-history-page .admin-pagination-summary {
            color: var(--text-muted);
        }

        .moderation-history-page .admin-page-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            gap: 7px;
        }

        .moderation-history-page .admin-pagination-link {
            display: inline-flex;
            min-width: 38px;
            min-height: 36px;
            align-items: center;
            justify-content: center;
            padding: 6px 11px;
            border: 1px solid var(--border-strong);
            border-radius: var(--radius-sm);
            background: var(--bg-surface);
            color: var(--text-primary);
            text-decoration: none;
        }

        .moderation-history-page a.admin-pagination-link:hover {
            border-color: var(--color-blue-500);
            color: var(--color-primary);
        }

        .moderation-history-page .admin-pagination-link.is-current {
            border-color: var(--color-primary);
            background: var(--color-primary);
            color: var(--text-on-brand);
        }

        .moderation-history-page .admin-pagination-link.is-disabled,
        .moderation-history-page .admin-pagination-ellipsis {
            display: inline-flex;
            min-width: 38px;
            min-height: 36px;
            align-items: center;
            justify-content: center;
            padding: 6px 11px;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-sm);
            color: var(--text-muted);
        }

        .moderation-history-page .admin-pagination-link.is-disabled {
            cursor: not-allowed;
            opacity: .65;
        }

        @media (max-width: 900px) {
            .history-filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .history-search-field {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 575px) {
            .moderation-history-page .page-heading h2 {
                font-size: 21px;
            }

            .history-filters {
                grid-template-columns: 1fr;
                padding: 14px;
            }

            .history-search-field {
                grid-column: auto;
            }

            .history-table thead th,
            .history-table tbody td {
                padding: 12px;
            }

            .history-time {
                white-space: normal;
            }

            .moderation-history-page .admin-pagination {
                align-items: flex-start;
                flex-direction: column;
                padding: 13px;
            }

            .moderation-history-page .admin-page-controls {
                width: 100%;
                justify-content: flex-start;
            }
        }
    </style>
</head>
<body>
<?php include __DIR__ . '/includes/sidebar.php'; ?>
<div class="main-content">
    <?php include __DIR__ . '/includes/topbar.php'; ?>
    <main class="page-content moderation-history-page">
        <div class="page-heading">
            <h2>Moderation History</h2>
            <p>Review successful administrative changes across the platform.</p>
        </div>

        <?php if ($filterError !== ''): ?>
            <div class="alert alert-warning" role="alert">
                <?= moderation_history_escape($filterError) ?>
            </div>
        <?php endif; ?>

        <?php if ($databaseError): ?>
            <div class="alert alert-danger" role="alert">
                Unable to load moderation history right now. Please try again later.
            </div>
        <?php else: ?>
            <section class="history-panel" aria-label="Administrative activity history">
                <form id="history-filter-form" method="get" class="history-filters">
                    <input type="hidden" name="page" value="<?= moderation_history_escape($page) ?>">
                    <div class="history-search-field">
                        <label for="history-search">Search modification</label>
                        <input
                            id="history-search"
                            class="form-control"
                            type="search"
                            name="search"
                            maxlength="150"
                            placeholder="Search actions, names, titles, modules or IDs"
                            value="<?= moderation_history_escape($search) ?>"
                        >
                    </div>
                    <div>
                        <label for="history-from">From</label>
                        <input
                            id="history-from"
                            class="form-control"
                            type="date"
                            name="from"
                            value="<?= moderation_history_escape($fromDate) ?>"
                        >
                    </div>
                    <div>
                        <label for="history-to">To</label>
                        <input
                            id="history-to"
                            class="form-control"
                            type="date"
                            name="to"
                            value="<?= moderation_history_escape($toDate) ?>"
                        >
                    </div>
                    <a class="btn btn-outline-secondary" href="moderation-history.php">
                        Clear
                    </a>
                </form>

                <div class="table-responsive">
                    <table class="table history-table">
                        <thead>
                            <tr>
                                <th scope="col">Modification Performed</th>
                                <th scope="col">Date &amp; Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($activities === []): ?>
                                <tr>
                                    <td class="history-empty" colspan="2">
                                        No administrative history was found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($activities as $activity): ?>
                                    <?php
                                    $timestamp = (string)$activity['created_at'];
                                    $date = new DateTimeImmutable($timestamp);
                                    ?>
                                    <tr>
                                        <td><?= moderation_history_escape($activity['description']) ?></td>
                                        <td class="history-time">
                                            <time datetime="<?= moderation_history_escape($date->format('Y-m-d\TH:i:s')) ?>">
                                                <?= moderation_history_escape($date->format('d M Y, h:i A')) ?>
                                            </time>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="admin-pagination">
                    <span class="admin-pagination-summary">
                        Showing <?= moderation_history_escape($totalActivities > 0 ? $offset + 1 : 0) ?>
                        to <?= moderation_history_escape(min($offset + $perPage, $totalActivities)) ?>
                        of <?= moderation_history_escape($totalActivities) ?> entries
                    </span>
                    <nav class="admin-page-controls" aria-label="Moderation history pagination">
                        <?php if ($page > 1): ?>
                            <a class="admin-pagination-link" href="<?= moderation_history_escape($pageUrl($page - 1)) ?>">Previous</a>
                        <?php else: ?>
                            <span class="admin-pagination-link is-disabled" aria-disabled="true">Previous</span>
                        <?php endif; ?>

                        <?php if ($rangeStart > 1): ?>
                            <a class="admin-pagination-link" href="<?= moderation_history_escape($pageUrl(1)) ?>">1</a>
                            <?php if ($rangeStart > 2): ?>
                                <span class="admin-pagination-ellipsis" aria-hidden="true">...</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($pageNumber = $rangeStart; $pageNumber <= $rangeEnd; $pageNumber++): ?>
                            <?php if ($pageNumber === $page): ?>
                                <span class="admin-pagination-link is-current" aria-current="page">
                                    <?= moderation_history_escape($pageNumber) ?>
                                </span>
                            <?php else: ?>
                                <a class="admin-pagination-link" href="<?= moderation_history_escape($pageUrl($pageNumber)) ?>">
                                    <?= moderation_history_escape($pageNumber) ?>
                                </a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($rangeEnd < $totalPages): ?>
                            <?php if ($rangeEnd < $totalPages - 1): ?>
                                <span class="admin-pagination-ellipsis" aria-hidden="true">...</span>
                            <?php endif; ?>
                            <a class="admin-pagination-link" href="<?= moderation_history_escape($pageUrl($totalPages)) ?>">
                                <?= moderation_history_escape($totalPages) ?>
                            </a>
                        <?php endif; ?>

                        <?php if ($page < $totalPages): ?>
                            <a class="admin-pagination-link" href="<?= moderation_history_escape($pageUrl($page + 1)) ?>">Next</a>
                        <?php else: ?>
                            <span class="admin-pagination-link is-disabled" aria-disabled="true">Next</span>
                        <?php endif; ?>
                    </nav>
                </div>
            </section>
        <?php endif; ?>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
<script src="../assets/js/admin.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('history-filter-form');
    const searchInput = document.getElementById('history-search');
    const pageInput = form.querySelector('input[name="page"]');
    let searchTimer;

    function submitFirstPage() {
        pageInput.value = '1';
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    }

    searchInput.addEventListener('input', function () {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(submitFirstPage, 300);
    });

    form.querySelectorAll('input[type="date"]').forEach(function (dateInput) {
        dateInput.addEventListener('change', submitFirstPage);
    });
});
</script>
</body>
</html>
