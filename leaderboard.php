<?php

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/lesder-db.php';

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$students = [];
$databaseError = '';
$pageSize = 10;
$rawSearchTerm = $_GET['search'] ?? '';
$rawDepartmentFilter = $_GET['department'] ?? '';
$searchTerm = is_string($rawSearchTerm) ? trim($rawSearchTerm) : '';
$departmentFilter = is_string($rawDepartmentFilter) ? trim($rawDepartmentFilter) : '';
$rawPage = $_GET['page'] ?? '1';
$requestedPage = filter_var(
    is_scalar($rawPage) ? $rawPage : '1',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$page = $requestedPage === false ? 1 : $requestedPage;
$totalStudents = 0;
$totalPages = 1;
$offset = 0;
$departments = [];
$topThree = [];

try {
    /*
     * All-time leaderboard.
     * Ten points are awarded for each APPROVED answer on an APPROVED question.
     * Students with zero approved answers remain on the leaderboard.
     */
    $selectSql = "
        SELECT
            u.user_id AS id,
            u.full_name AS name,
            u.department,
            u.role,
            NULL AS year,
            u.profile_image,
            COALESCE(q.questions_asked, 0) AS questions_asked,
            COALESCE(a.answers_given, 0) AS answers_given,
            (COALESCE(a.answers_given, 0) * 10) AS total_points
    ";

    $fromSql = "
        FROM users u
        LEFT JOIN (
            SELECT
                user_id,
                COUNT(*) AS questions_asked
            FROM questions
            WHERE publication_status = 'APPROVED'
            GROUP BY user_id
        ) q ON q.user_id = u.user_id
        LEFT JOIN (
            SELECT
                a.user_id,
                COUNT(*) AS answers_given
            FROM answers a
            INNER JOIN questions q
                ON q.id = a.question_id
               AND q.publication_status = 'APPROVED'
            WHERE a.publication_status = 'APPROVED'
            GROUP BY a.user_id
        ) a ON a.user_id = u.user_id
    ";

    $baseWhereSql = "
        WHERE u.status = 'active'
          AND u.role IN ('student', 'faculty', 'alumni', 'fresher')
    ";

    $filterConditions = [];
    $filterParams = [];

    if ($searchTerm !== '') {
        $filterConditions[] = 'u.full_name LIKE :search';
        $filterParams['search'] = '%' . $searchTerm . '%';
    }

    if ($departmentFilter !== '') {
        $filterConditions[] = 'u.department = :department';
        $filterParams['department'] = $departmentFilter;
    }

    $filteredWhereSql = $baseWhereSql;
    if ($filterConditions !== []) {
        $filteredWhereSql .= ' AND ' . implode(' AND ', $filterConditions);
    }

    $countStmt = $conn->prepare("
        SELECT COUNT(*)
        FROM users u
        $filteredWhereSql
    ");
    $countStmt->execute($filterParams);
    $totalStudents = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalStudents / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;

    $departmentStmt = $conn->query("
        SELECT DISTINCT department
        FROM users
        WHERE status = 'active'
          AND role IN ('student', 'faculty', 'alumni', 'fresher')
          AND TRIM(department) <> ''
        ORDER BY department
    ");
    $departments = $departmentStmt->fetchAll(PDO::FETCH_COLUMN);

    $orderSql = "
        ORDER BY total_points DESC, u.full_name ASC, u.user_id ASC
    ";

    $topStmt = $conn->prepare("
        $selectSql
        $fromSql
        $baseWhereSql
        $orderSql
        LIMIT 3
    ");
    $topStmt->execute();
    $topThree = $topStmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $conn->prepare("
        $selectSql
        $fromSql
        $filteredWhereSql
        $orderSql
        LIMIT :limit OFFSET :offset
    ");
    foreach ($filterParams as $parameter => $value) {
        $stmt->bindValue(':' . $parameter, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $pageSize, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {
    error_log('Leaderboard Error: ' . $ex->getMessage());
    $databaseError = 'Unable to load leaderboard. Please try again later.';
}

$firstRecord = $totalStudents === 0 ? 0 : $offset + 1;
$lastRecord = min($offset + count($students), $totalStudents);
$paginationParams = [];
if ($searchTerm !== '') {
    $paginationParams['search'] = $searchTerm;
}
if ($departmentFilter !== '') {
    $paginationParams['department'] = $departmentFilter;
}

/* Numeric ranking instead of medal emojis */
function getRank(int $rank): string
{
    return (string)$rank;
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Leaderboard | AITAM Slack</title>

    <link rel="stylesheet" href="./assets/css/root.css">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: var(--font-family-base, Arial, sans-serif);
            background: var(--bg-app, #f5f7fb);
            color: var(--text-primary, #172033);
            transition: background 0.3s ease, color 0.3s ease;
        }

        .leaderboard-container {
            --lb-card: var(--bg-surface, #ffffff);
            --lb-text: var(--text-primary, #172033);
            --lb-muted: var(--text-secondary, #64748b);
            --lb-border: var(--border-color, #dce3ed);
            --lb-soft: var(--surface-secondary, #f1f5f9);
            --lb-heading: var(--color-navy-950, #102b50);

            width: 92%;
            max-width: 1200px;
            margin: 35px auto 55px;
            color: var(--lb-text);
        }

        html[data-theme="dark"] .leaderboard-container,
        body[data-theme="dark"] .leaderboard-container {
            --lb-card: #112544;
            --lb-text: #f5f7ff;
            --lb-muted: #c1cee0;
            --lb-border: #29476b;
            --lb-soft: #192f4e;
            --lb-heading: #ffffff;
        }

        .leaderboard-heading {
            text-align: center;
            margin-bottom: 30px;
        }

        .leaderboard-heading h1 {
            font-size: 32px;
            font-weight: 800;
            margin: 0 0 8px;
            color: var(--lb-heading);
        }

        .leaderboard-heading p {
            margin: 0;
            color: var(--lb-muted);
            font-size: 16px;
        }

        .database-error {
            margin-bottom: 22px;
            padding: 15px 18px;
            background: rgba(220, 38, 38, 0.12);
            border: 1px solid #dc3545;
            border-radius: 10px;
            color: var(--lb-text);
            font-size: 14px;
        }

        /* =====================================
           TOP THREE STUDENTS - LIGHT & DARK THEME
        ===================================== */

        .podium-container {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 22px;
            margin: 45px auto 35px;
            align-items: end;
            max-width: 1050px;
        }

        .podium-card {
            position: relative;
            min-height: 345px;
            padding: 45px 20px 25px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: var(--lb-card);
            color: var(--lb-text);
            border: 1px solid var(--lb-border);
            border-radius: 28px;
            text-align: center;
            box-shadow: 0 10px 25px rgba(20, 40, 70, 0.06);
            transition: all 0.3s ease;
        }

        .podium-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 30px rgba(20, 40, 70, 0.12);
        }

        /* First place - gold */
        .podium-card.first {
            min-height: 385px;
            background: #fffef3;
            color: #253047;
            border: 2px solid #ead36b;
            box-shadow: 0 12px 25px rgba(218, 184, 55, 0.18);
        }

        /* Second place - silver */
        .podium-card.second {
            background: #f3f6fa;
            color: #253047;
            border: 1px solid #b8c5d4;
        }

        /* Third place - bronze */
        .podium-card.third {
            background: #fbf3eb;
            color: #3f3025;
            border: 1px solid #d5a36d;
        }

        /* Dark theme podium backgrounds */
        html[data-theme="dark"] .podium-card,
        body[data-theme="dark"] .podium-card {
            background: #172e4d;
            color: #f1f5f9;
            border-color: #385574;
        }

        html[data-theme="dark"] .podium-card.first,
        body[data-theme="dark"] .podium-card.first {
            background: #44391c;
            color: #fff7d6;
            border-color: #d9b84f;
        }

        html[data-theme="dark"] .podium-card.second,
        body[data-theme="dark"] .podium-card.second {
            background: #263b52;
            color: #f1f5f9;
            border-color: #8296ad;
        }

        html[data-theme="dark"] .podium-card.third,
        body[data-theme="dark"] .podium-card.third {
            background: #423126;
            color: #fff1e2;
            border-color: #bd8c5e;
        }

        /* Numeric Rank */
        .podium-medal {
            position: absolute;
            top: -23px;
            left: 50%;
            transform: translateX(-50%);
            width: 48px;
            height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #8293a8;
            color: #ffffff;
            border: 4px solid var(--lb-card);
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.12);
            font-size: 19px;
            font-weight: 800;
        }

        .podium-card.first .podium-medal {
            width: 58px;
            height: 58px;
            top: -28px;
            background: #f1cd45;
            color: #765400;
            border-color: #fff7d2;
            font-size: 23px;
        }

        .podium-card.third .podium-medal {
            background: #c58b53;
        }

        /* Student Avatar */
        .podium-avatar {
            width: 68px;
            height: 68px;
            margin: 5px auto 13px;
            display: block;
            object-fit: cover;
            border-radius: 50%;
            border: 3px solid #e2e8f0;
        }

        .podium-card.first .podium-avatar {
            width: 76px;
            height: 76px;
            border-color: #e8cd61;
        }

        /* Position Label */
        .podium-position {
            margin: 0 0 10px !important;
            color: #737f91 !important;
            font-size: 11px !important;
            font-weight: 800;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        html[data-theme="dark"] .podium-position,
        body[data-theme="dark"] .podium-position {
            color: #c4d0df !important;
        }

        /* Student Name */
        .podium-card h3 {
            width: 100%;
            margin: 0 0 10px;
            overflow: hidden;
            color: inherit;
            font-size: 19px;
            font-weight: 800;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* Department Label */
        .podium-department {
            padding: 7px 14px;
            margin: 0 0 13px !important;
            border: 1px solid #dce3ed;
            border-radius: 20px;
            background: #f1f5f9;
            color: #334155 !important;
            font-size: 11px !important;
            font-weight: 600;
        }

        html[data-theme="dark"] .podium-department,
        body[data-theme="dark"] .podium-department {
            background: #263e5d;
            color: #e2eaf5 !important;
            border-color: #49617e;
        }

        /* Divider */
        .podium-divider {
            width: 72%;
            height: 1px;
            margin: 10px 0 17px;
            background: #dce3ed;
        }

        html[data-theme="dark"] .podium-divider,
        body[data-theme="dark"] .podium-divider {
            background: #526982;
        }

        /* Points */
        .points {
            color: var(--color-blue-600, #2563eb) !important;
            font-weight: 900;
            margin: 0 !important;
            font-size: 36px !important;
        }

        .podium-card.first .points {
            color: #bd870b !important;
            font-size: 42px !important;
        }

        html[data-theme="dark"] .points,
        body[data-theme="dark"] .points {
            color: #7db7ff !important;
        }

        html[data-theme="dark"] .podium-card.first .points,
        body[data-theme="dark"] .podium-card.first .points {
            color: #ffd966 !important;
        }

        /* Points Label */
        .podium-points-label {
            margin: 5px 0 0 !important;
            color: #737f91 !important;
            font-size: 10px !important;
            font-weight: 800;
            letter-spacing: 1px;
        }

        html[data-theme="dark"] .podium-points-label,
        body[data-theme="dark"] .podium-points-label {
            color: #c4d0df !important;
        }

        /* =====================================
           SEARCH & DEPARTMENT FILTER BAR
        ===================================== */

        .leaderboard-toolbar {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(190px, 240px) auto auto;
            gap: 12px;
            margin-bottom: 16px;
        }

        .leaderboard-toolbar input,
        .leaderboard-toolbar select {
            min-width: 0;
            padding: 12px 14px;
            color: var(--lb-text);
            background: var(--lb-card);
            border: 1px solid var(--lb-border);
            border-radius: 9px;
            font: inherit;
        }

        .leaderboard-toolbar input::placeholder {
            color: var(--lb-muted);
        }

        .leaderboard-clear {
            padding: 11px 16px;
            border: 1px solid var(--lb-border);
            border-radius: 9px;
            background: var(--lb-card);
            color: var(--lb-text);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .leaderboard-submit:hover,
        .leaderboard-clear:hover {
            border-color: var(--color-blue-500, #4988c4);
        }

        .leaderboard-submit {
            padding: 11px 16px;
            border: 1px solid var(--lb-border);
            border-radius: 9px;
            background: var(--lb-soft);
            color: var(--lb-text);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .leaderboard-clear[hidden] {
            display: none;
        }

        .leaderboard-result-count {
            margin: 0 0 14px;
            color: var(--lb-muted);
            font-size: 14px;
            font-weight: 600;
        }

        /* =====================================
           TABLE
        ===================================== */

        .table-wrapper {
            overflow-x: auto;
            background: var(--lb-card);
            border-radius: 12px;
            border: 1px solid var(--lb-border);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.04);
        }

        .leaderboard-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        .leaderboard-table th,
        .leaderboard-table td {
            padding: 16px;
            text-align: left;
            border-bottom: 1px solid var(--lb-border);
        }

        .leaderboard-table th {
            background: var(--color-navy-950, #0f2345);
            color: #ffffff;
            font-size: 14px;
        }

        .leaderboard-table td {
            font-size: 14px;
            color: var(--lb-text);
        }

        .leaderboard-table tr:last-child td {
            border-bottom: none;
        }

        .leaderboard-table tbody tr:hover {
            background: var(--lb-soft);
        }

        .leaderboard-table tbody tr[hidden] {
            display: none;
        }

        .student-info {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .student-info img {
            width: 42px;
            height: 42px;
            border-radius: 50%;
            object-fit: cover;
            border: 1px solid var(--lb-border);
            flex-shrink: 0;
        }

        .student-name {
            font-weight: 600;
        }

        .rank {
            font-size: 18px;
            font-weight: 700;
        }

        .achievement {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            background: var(--lb-soft);
            color: var(--lb-text);
            border: 1px solid var(--lb-border);
            font-size: 12px;
            font-weight: 600;
        }

        .empty-message {
            text-align: center;
            padding: 35px;
            color: var(--lb-muted);
        }

        .leaderboard-pagination {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin-top: 32px;
            padding: 16px 0 8px;
        }

        .leaderboard-pagination a,
        .leaderboard-pagination span {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 42px;
            height: 42px;
            padding: 0 12px;
            border: 1px solid transparent;
            border-radius: 10px;
            background: transparent;
            color: var(--lb-text);
            text-decoration: none;
            font-family: var(--font-family-base);
            font-size: 16px;
            font-weight: 500;
            transition: background 0.18s ease, color 0.18s ease, border-color 0.18s ease;
        }

        .leaderboard-pagination a:hover:not(.disabled-page):not(.current-page) {
            background: var(--lb-soft);
            color: var(--color-blue-800, #1c4d8d);
        }

        .leaderboard-pagination .current-page {
            background: rgba(73, 136, 196, 0.16);
            color: var(--color-blue-800, #1c4d8d);
            font-weight: 700;
        }

        .leaderboard-pagination a[aria-label] {
            color: var(--lb-muted);
        }

        .leaderboard-pagination .disabled-page {
            color: var(--lb-muted);
            opacity: 0.35;
            pointer-events: none;
        }

        html[data-theme="dark"] .leaderboard-pagination .current-page,
        body[data-theme="dark"] .leaderboard-pagination .current-page {
            background: rgba(189, 232, 245, 0.18);
            color: var(--color-cyan-100, #bde8f5);
        }

        /* RESPONSIVE */

        @media (max-width: 768px) {
            .leaderboard-toolbar {
                grid-template-columns: minmax(0, 1fr) minmax(160px, 1fr);
            }
        }

        @media (max-width: 700px) {
            .podium-container,
            .leaderboard-toolbar {
                grid-template-columns: 1fr;
            }

            .leaderboard-heading h1 {
                font-size: 25px;
            }

            .podium-container {
                gap: 30px;
                max-width: 420px;
            }

            .podium-card,
            .podium-card.first {
                min-height: 320px;
            }
        }

    </style>

</head>

<body>

<?php include __DIR__ . '/nav.php'; ?>

<main class="leaderboard-container">

    <div class="leaderboard-heading">
        <h1> Student Leaderboard</h1>
        <p>Recognizing students who actively participate in AITAM Slack.</p>
    </div>

    <?php if ($databaseError !== ''): ?>
        <div class="database-error" role="alert">
            <?= e($databaseError) ?>
        </div>
    <?php endif; ?>
    <!-- Top Three Students - Updated UI -->
    <?php if (!empty($topThree)): ?>

        <section class="podium-container">

            <?php
            $podiumOrder = [];

            if (isset($topThree[1])) {
                $podiumOrder[] = [2, $topThree[1]];
            }

            $podiumOrder[] = [1, $topThree[0]];

            if (isset($topThree[2])) {
                $podiumOrder[] = [3, $topThree[2]];
            }
            ?>

            <?php foreach ($podiumOrder as [$rank, $student]): ?>

                <div class="podium-card <?= $rank === 1 ? 'first' : ($rank === 2 ? 'second' : 'third') ?>">

                    <!-- Numeric Rank -->

                    <div class="podium-medal">
                        <?= e(getRank($rank)) ?>
                    </div>

                    <!-- Student Avatar -->

                    <img
                        class="podium-avatar"
                        src="<?= user_avatar_url($student['profile_image'] ?? null) ?>"
                        alt="<?= e((string)$student['name']) ?>"
                    >

                    <!-- Position -->

                    <p class="podium-position">
                        <?= $rank === 1 ? 'Champion' : ($rank === 2 ? 'Runner Up' : 'Third Place') ?>
                    </p>

                    <!-- Student Name -->

                    <h3 title="<?= e((string)$student['name']) ?>">
                        <?= e((string)$student['name']) ?>
                    </h3>

                    <!-- Department -->

                    <p class="podium-department">
                        <?= e((string)($student['department'] ?? 'N/A')) ?>
                    </p>

                    <div class="podium-divider"></div>

                    <!-- Points -->

                    <p class="points">
                        <?= e((string)$student['total_points']) ?>
                    </p>

                    <p class="podium-points-label">
                        POINTS
                    </p>

                </div>

            <?php endforeach; ?>

        </section>

    <?php endif; ?>


    <!-- Search & Department Filter -->

    <form class="leaderboard-toolbar" id="leaderboard-filters" method="get" action="leaderboard.php" role="search">

        <input
            type="search"
            id="leaderboard-search"
            name="search"
            value="<?= e($searchTerm) ?>"
            placeholder="Search member by name..."
            aria-label="Search member by name"
        >

        <select id="leaderboard-department" name="department" aria-label="Filter by department">

            <option value="">All Departments</option>

            <?php foreach ($departments as $dept): ?>

                <option value="<?= e($dept) ?>" <?= $departmentFilter === $dept ? 'selected' : '' ?>>
                    <?= e($dept) ?>
                </option>

            <?php endforeach; ?>

        </select>

        <button type="submit" class="leaderboard-submit">Search</button>

        <button
            type="button"
            class="leaderboard-clear"
            id="leaderboard-clear"
            <?= $searchTerm === '' && $departmentFilter === '' ? 'hidden' : '' ?>
        >Clear</button>

    </form>


    <p class="leaderboard-result-count" id="leaderboard-result-count">

        Showing <?= e((string)$firstRecord) ?>–<?= e((string)$lastRecord) ?> of <?= e((string)$totalStudents) ?>

        <?= $totalStudents === 1 ? 'member' : 'members' ?>

    </p>


    <!-- Dynamic Leaderboard Table -->

    <section class="table-wrapper">

        <table class="leaderboard-table">

            <thead>

                <tr>
                    <th>Rank</th>
                    <th>Student</th>
                    <th>Department</th>
                    <!-- <th>Year</th> -->
                    <th>Questions Asked</th>
                    <th>Answers Given</th>
                    <th>Points</th>
                    <th>Achievement</th>
                </tr>

            </thead>

            <tbody id="leaderboard-tbody">

                <?php if (!empty($students)): ?>

                    <?php foreach ($students as $index => $student): ?>

                        <?php
                        $rank = $offset + $index + 1;

                        if ($rank === 1) {
                            $achievement = 'Top Contributor';
                        } elseif ($rank === 2) {
                            $achievement = 'Excellent';
                        } elseif ($rank === 3) {
                            $achievement = 'Outstanding';
                        } else {
                            $achievement = 'Active Member';
                        }

                        $studentName = (string)($student['name'] ?? '');
                        $studentDept = (string)($student['department'] ?? '');
                        ?>

                        <tr
                            class="leaderboard-row"
                            data-name="<?= e(strtolower($studentName)) ?>"
                            data-department="<?= e(strtolower($studentDept)) ?>"
                        >

                            <td class="rank">
                                <?= e(getRank($rank)) ?>
                            </td>

                            <td>

                                <div class="student-info">

                                    <img
                                        src="<?= user_avatar_url($student['profile_image'] ?? null) ?>"
                                        alt="<?= e($studentName) ?>"
                                    >

                                    <span class="student-name">
                                        <?= e($studentName) ?>
                                    </span>

                                </div>

                            </td>

                            <td>
                                <?= e($studentDept !== '' ? $studentDept : 'N/A') ?>
                            </td>

                            <!-- <td><?= e((string)($student['year'] ?? 'N/A')) ?></td> -->

                            <td>
                                <?= e((string)$student['questions_asked']) ?>
                            </td>

                            <td>
                                <?= e((string)$student['answers_given']) ?>
                            </td>

                            <td>
                                <strong>
                                    <?= e((string)$student['total_points']) ?>
                                </strong>
                            </td>

                            <td>

                                <span class="achievement">
                                    <?= e($achievement) ?>
                                </span>

                            </td>

                        </tr>

                    <?php endforeach; ?>


                <?php else: ?>

                    <tr>

                        <td colspan="8" class="empty-message">
                            <?= $searchTerm !== '' || $departmentFilter !== ''
                                ? 'No matching members found. Try a different name or department.'
                                : 'No student records found.' ?>
                        </td>

                    </tr>

                <?php endif; ?>

            </tbody>

        </table>

    </section>

    <?php if ($totalStudents > 0): ?>
        <nav class="leaderboard-pagination" aria-label="Leaderboard pages">
            <?php if ($page > 1): ?>
                <?php $previousUrl = '?' . http_build_query($paginationParams + ['page' => $page - 1]); ?>
                <a href="<?= e($previousUrl) ?>" aria-label="Previous page">&lt;</a>
            <?php else: ?>
                <span class="disabled-page" aria-disabled="true" aria-label="Previous page">&lt;</span>
            <?php endif; ?>

            <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                <?php if ($pageNumber === $page): ?>
                    <span class="current-page" aria-current="page"><?= e((string)$pageNumber) ?></span>
                <?php else: ?>
                    <?php $pageUrl = '?' . http_build_query($paginationParams + ['page' => $pageNumber]); ?>
                    <a href="<?= e($pageUrl) ?>"><?= e((string)$pageNumber) ?></a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>
                <?php $nextUrl = '?' . http_build_query($paginationParams + ['page' => $page + 1]); ?>
                <a href="<?= e($nextUrl) ?>" aria-label="Next page">&gt;</a>
            <?php else: ?>
                <span class="disabled-page" aria-disabled="true" aria-label="Next page">&gt;</span>
            <?php endif; ?>
        </nav>
    <?php endif; ?>

</main>


<?php include __DIR__ . '/footer.php'; ?>


<script>

    const filterForm = document.getElementById('leaderboard-filters');

    const searchInput = document.getElementById('leaderboard-search');

    const deptSelect = document.getElementById('leaderboard-department');

    const clearBtn = document.getElementById('leaderboard-clear');

    deptSelect.addEventListener('change', () => filterForm.requestSubmit());

    clearBtn.addEventListener('click', () => {

        searchInput.value = '';

        deptSelect.value = '';

        filterForm.requestSubmit();

    });

</script>

</body>
</html>