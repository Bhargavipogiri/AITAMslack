
<?php

require_once __DIR__ . '/platform-settings.php';

$currentPage = basename($_SERVER['PHP_SELF'] ?? '');

/* =====================================
   MAIN MENU
===================================== */

$mainMenu = [

    [
        'title' => 'Dashboard',
        'icon' => 'bi-grid',
        'link' => '/AITAMslack/admin/dashboard.php'
    ],

    [
        'title' => 'User Management',
        'icon' => 'bi-people',
        'link' => '/AITAMslack/admin/users.php'
    ],

    [
        'title' => 'Question Management',
        'icon' => 'bi-chat',
        'link' => '/AITAMslack/admin/questions.php'
    ],

    [
        'title' => 'Answer Management',
        'icon' => 'bi-chat-left-text',
        'link' => '/AITAMslack/admin/answers.php'
    ],

    [
        'title' => 'Reports Management',
        'icon' => 'bi-flag',
        'link' => '/AITAMslack/admin/reports.php'
    ],

    [
<<<<<<< HEAD
    'title' => 'Reports Management',
    'icon' => 'bi-flag',
    'link' => '/AITAMslack/admin/reports.php',
=======
<<<<<<< HEAD
=======
        'title' => 'Reports Management',
        'icon' => 'bi-flag',
        'link' => '/AITAMslack/admin/reports.php'
    ],
    [
>>>>>>> c6b1dfa2c9c2ce43f2ebd6c708cc3b1d260ab4cd
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
        'title' => 'Verified College Facts',
        'icon' => 'bi-journal-check',
        'link' => '/AITAMslack/admin/verified-facts.php'
    ],

    [
        'title' => 'Moderation History',
        'icon' => 'bi-shield-check',
        'link' => '/AITAMslack/admin/moderation-history.php'
    ],

    [
        'title' => 'Reported Questions',
        'icon' => 'bi-flag',
        'link' => '/AITAMslack/admin/reported-questions.php'
    ],

    [
        'title' => 'Reported Answers',
        'icon' => 'bi-flag-fill',
        'link' => '/AITAMslack/admin/reported-answers.php'
    ],

    [
        'title' => 'Announcements Management',
        'icon' => 'bi-megaphone',
        'link' => '/AITAMslack/admin/announcements.php'
    ],

    [
        'title' => 'Event Management',
        'icon' => 'bi-calendar-event',
        'link' => '/AITAMslack/admin/events.php'
    ]

];

/* =====================================
   ACCOUNT MENU
===================================== */

$accountMenu = [

    [
        'title' => 'Settings',
        'icon' => 'bi-gear',
        'link' => '/AITAMslack/admin/settings.php'
    ],

    [
        'title' => 'My Profile',
        'icon' => 'bi-person-circle',
        'link' => '/AITAMslack/admin/my_profile.php'
    ]

];

?>

<aside class="sidebar" id="sidebar">

    <!-- BRANDING -->

    <div class="sidebar-brand">

        <div class="brand-icon">

            <img
                src="https://adityatekkali.edu.in/ahlaad2k26/aitamsinglelogo.png"
                alt="AITAM College Logo"
            >

        </div>

        <div class="brand-text">

            <h5>
                <?= htmlspecialchars(
                    $platformSettings['platform_name'] ?? 'AITAM Slack',
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>
            </h5>

            <span>Administration Panel</span>

        </div>

    </div>

    <div class="sidebar-divider"></div>

    <!-- MAIN MENU -->

    <div class="menu-section">

        <p class="menu-heading">MAIN MENU</p>

        <ul class="sidebar-menu">

            <?php foreach ($mainMenu as $item): ?>

                <li>

                    <a
                        href="<?= htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8') ?>"
                        class="menu-link <?= basename($item['link']) === $currentPage ? 'active' : '' ?>"
                        <?= basename($item['link']) === $currentPage ? 'aria-current="page"' : '' ?>
                    >

                        <i class="bi <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>

                        <span class="menu-text">
                            <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                        </span>

                    </a>

                </li>

            <?php endforeach; ?>

        </ul>

    </div>

    <div class="sidebar-divider"></div>

    <!-- ACCOUNT MENU -->

    <div class="menu-section">

        <p class="menu-heading">ACCOUNT</p>

        <ul class="sidebar-menu">

            <?php foreach ($accountMenu as $item): ?>

                <li>

                    <a
                        href="<?= htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8') ?>"
                        class="menu-link <?= basename($item['link']) === $currentPage ? 'active' : '' ?>"
                        <?= basename($item['link']) === $currentPage ? 'aria-current="page"' : '' ?>
                    >

                        <i class="bi <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?>"></i>

                        <span class="menu-text">
                            <?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>
                        </span>

                    </a>

                </li>

            <?php endforeach; ?>

        </ul>

    </div>

    <!-- LOGOUT -->

    <div class="sidebar-logout">

        <a
            href="/AITAMslack/auth/logout.php"
            class="logout-link"
        >

            <i class="bi bi-box-arrow-right"></i>

            <span class="menu-text">Logout</span>

        </a>

    </div>

</aside>
