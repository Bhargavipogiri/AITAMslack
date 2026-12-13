
<?php
require_once __DIR__ . '/config/db.php';

date_default_timezone_set('Asia/Kolkata');

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Get event ID from URL
$eventId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$eventId || $eventId <= 0) {
    http_response_code(404);
    exit('Invalid event ID.');
}

// Fetch selected event from database
$query = $pdo->prepare("
    SELECT *
    FROM events
    WHERE event_id = :event_id
    LIMIT 1
");

$query->execute(['event_id' => $eventId]);

$event = $query->fetch(PDO::FETCH_ASSOC);

if (!$event) {
    http_response_code(404);
    exit('Event not found.');
}

// Format event information
$start = strtotime($event['start_datetime']);
$end = strtotime($event['end_datetime']);

$date = date('F j, Y', $start);
$startTime = date('g:i A', $start);
$endTime = date('g:i A', $end);

$image = trim((string)($event['event_image'] ?? ''));
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e($event['event_title']) ?> | College Connect</title>

    <link rel="stylesheet" href="assets/css/event-details.css">

    <script src="https://unpkg.com/lucide@latest"></script>
</head>

<body>

<?php include 'nav.php'; ?>

<main class="event-details-page">

    <div class="details-container">

        <!-- BACK BUTTON -->
        <a href="events.php#upcoming" class="back-button">
            <i data-lucide="arrow-left"></i>
            Back to Events
        </a>

        <!-- EVENT CATEGORY -->
        <span class="details-category">
            <i data-lucide="calendar-days"></i>
            <?= e($event['category']) ?>
        </span>

        <!-- EVENT DETAILS LAYOUT -->
<div class="event-details-layout">

    <!-- LEFT SIDE: EVENT POSTER -->
    <div class="details-image">
        <?php if ($image !== ''): ?>
            <img
                src="<?= e($image) ?>"
                alt="<?= e($event['event_title']) ?>"
            >
        <?php else: ?>
            <div class="no-event-image">
                <i data-lucide="calendar-days"></i>
                <p>Event Poster</p>
            </div>
        <?php endif; ?>
    </div>

    <!-- RIGHT SIDE: EVENT INFORMATION -->
    <div class="details-content">

        <h1><?= e($event['event_title']) ?></h1>

        <section class="details-information">

            <h2>Event Information</h2>

            <div class="details-meta">

                <div class="detail-item">
                    <i data-lucide="calendar-days"></i>
                    <div>
                        <span>Date</span>
                        <p><?= e($date) ?></p>
                    </div>
                </div>

                <div class="detail-item">
                    <i data-lucide="clock"></i>
                    <div>
                        <span>Time</span>
                        <p><?= e($startTime) ?> - <?= e($endTime) ?></p>
                    </div>
                </div>

                <div class="detail-item">
                    <i data-lucide="map-pin"></i>
                    <div>
                        <span>Venue</span>
                        <p><?= e($event['venue']) ?></p>
                    </div>
                </div>

                <div class="detail-item">
                    <i data-lucide="tag"></i>
                    <div>
                        <span>Category</span>
                        <p><?= e($event['category']) ?></p>
                    </div>
                </div>

            </div>

        </section>

        <section class="details-description">
            <h2>About This Event</h2>
            <p><?= nl2br(e($event['event_description'])) ?></p>
        </section>

    </div>

</div>


</main>

<?php include 'footer.php'; ?>

<script>
    lucide.createIcons();
</script>

</body>
</html>
