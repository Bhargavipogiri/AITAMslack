
<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();

require_once __DIR__ . '/includes/db.php';

// Generate CSRF token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Escape output
function e($value) {
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

$message = $_SESSION["flash_message"] ?? "";
$messageType = $_SESSION["flash_message_type"] ?? "success";
unset($_SESSION["flash_message"], $_SESSION["flash_message_type"]);

// Handle confirmed user status updates
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $submittedToken = $_POST["csrf_token"] ?? null;

    if (
        !is_string($submittedToken) ||
        !is_string($_SESSION["csrf_token"] ?? null) ||
        !hash_equals($_SESSION["csrf_token"], $submittedToken)
    ) {
        http_response_code(400);
        die("Invalid request.");
    }

    $userIdInput = $_POST["user_id"] ?? null;
    $userId = is_string($userIdInput)
        ? filter_var($userIdInput, FILTER_VALIDATE_INT, [
            "options" => ["min_range" => 1]
        ])
        : false;
    $action = $_POST["action"] ?? "";

    if ($userId === false || !is_string($action)) {
        $_SESSION["flash_message"] = "Invalid user or action.";
        $_SESSION["flash_message_type"] = "danger";
    } elseif ($action === "restrict" || $action === "unrestrict") {
        try {
            if ($action === "restrict") {
                $identityStmt = $pdo->prepare("
                    SELECT users.email, admin_users.email AS admin_email
                    FROM users
                    CROSS JOIN admin_users
                    WHERE users.user_id = :user_id
                      AND admin_users.id = :admin_id
                    LIMIT 1
                ");
                $identityStmt->execute([
                    ":user_id" => $userId,
                    ":admin_id" => (int)($_SESSION["admin_id"] ?? 0)
                ]);
                $identity = $identityStmt->fetch(PDO::FETCH_ASSOC);

                if (!$identity) {
                    $_SESSION["flash_message"] = "Unable to find the selected account.";
                    $_SESSION["flash_message_type"] = "danger";
                } elseif (
                    is_string($identity["email"] ?? null) &&
                    is_string($identity["admin_email"] ?? null) &&
                    strcasecmp(trim($identity["email"]), trim($identity["admin_email"])) === 0
                ) {
                    $_SESSION["flash_message"] = "You cannot restrict your own account.";
                    $_SESSION["flash_message_type"] = "danger";
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET status = 'blocked'
                        WHERE user_id = :user_id AND status = 'active'
                    ");
                    $stmt->execute([":user_id" => $userId]);

                    $_SESSION["flash_message"] = $stmt->rowCount() === 1
                        ? "User account restricted successfully."
                        : "The account was not changed. It may already be restricted.";
                    $_SESSION["flash_message_type"] = $stmt->rowCount() === 1
                        ? "success"
                        : "danger";
                }
            } else {
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET status = 'active'
                    WHERE user_id = :user_id AND status = 'blocked'
                ");
                $stmt->execute([":user_id" => $userId]);

                $_SESSION["flash_message"] = $stmt->rowCount() === 1
                    ? "User account unblocked successfully."
                    : "The account was not changed. It may already be active.";
                $_SESSION["flash_message_type"] = $stmt->rowCount() === 1
                    ? "success"
                    : "danger";
            }
        } catch (PDOException $e) {
            error_log("User status update failed: " . $e->getMessage());
            $_SESSION["flash_message"] = "Unable to update the account status. Please try again.";
            $_SESSION["flash_message_type"] = "danger";
        }
    } else {
        $_SESSION["flash_message"] = "Invalid account action.";
        $_SESSION["flash_message_type"] = "danger";
    }

    header("Location: users.php");
    exit;
}

// Search and filters
$search = trim($_GET["search"] ?? "");
$role = $_GET["role"] ?? "";
$status = $_GET["status"] ?? "";

$page = filter_input(INPUT_GET, "page", FILTER_VALIDATE_INT);
$page = ($page && $page > 0) ? $page : 1;

$allowedPageSizes = [10, 25, 50, 100];
$requestedPageSize = filter_var(
    $_GET["per_page"] ?? null,
    FILTER_VALIDATE_INT
);
$perPage = in_array($requestedPageSize, $allowedPageSizes, true)
    ? $requestedPageSize
    : 10;

// Get available roles
$roles = $pdo->query("
    SELECT DISTINCT role
    FROM users
    WHERE role IS NOT NULL AND role != ''
    ORDER BY role
")->fetchAll(PDO::FETCH_COLUMN);

// Build search query
$countSql = "SELECT COUNT(*) FROM users WHERE 1=1";
$sql = "SELECT * FROM users WHERE 1=1";

$params = [];

if ($search !== "") {

    $sql .= " AND (full_name LIKE ? OR email LIKE ?)";
    $countSql .= " AND (full_name LIKE ? OR email LIKE ?)";

    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($role !== "" && in_array($role, $roles, true)) {

    $sql .= " AND role = ?";
    $countSql .= " AND role = ?";

    $params[] = $role;
}

if (in_array($status, ["active", "blocked"], true)) {

    $sql .= " AND status = ?";
    $countSql .= " AND status = ?";

    $params[] = $status;
}

// Get filtered user count
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);

$totalFilteredUsers = (int)$countStmt->fetchColumn();

$totalPages = max(1, (int)ceil($totalFilteredUsers / $perPage));
$page = min($page, $totalPages);

// Get users
$offset = ($page - 1) * $perPage;

$sql .= " ORDER BY user_id DESC";
$sql .= " LIMIT $perPage OFFSET $offset";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Dashboard statistics
$totalUsers = $pdo->query("
    SELECT COUNT(*) FROM users
")->fetchColumn();

$activeUsers = $pdo->query("
    SELECT COUNT(*) FROM users
    WHERE status = 'active'
")->fetchColumn();

$blockedUsers = $pdo->query("
    SELECT COUNT(*) FROM users
    WHERE status = 'blocked'
")->fetchColumn();

$totalPoints = $pdo->query("
    SELECT COALESCE(SUM(points), 0)
    FROM users
")->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>User Management | AITAM Slack</title>

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <!-- Project CSS -->
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/users.css">

    <style>
        .admin-pagination {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 14px 18px;
            margin: 0 0 18px;
            border: 1px solid #e5e7eb;
            border-radius: 0 0 10px 10px;
            background: #fff;
            box-shadow: 0 4px 12px rgba(15, 23, 42, .06);
        }
        .admin-pagination-left,
        .admin-page-controls,
        .admin-pagination-size {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .admin-pagination-left {
            flex-wrap: wrap;
            color: #475569;
            font-size: .9rem;
        }
        .admin-pagination-size {
            margin: 0;
            font-weight: 600;
            white-space: nowrap;
        }
        .admin-pagination-size select {
            min-width: 72px;
            padding: 6px 28px 6px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background-color: #fff;
            color: #1e293b;
        }
        .admin-pagination-summary {
            white-space: nowrap;
        }
        .admin-page-controls {
            justify-content: flex-end;
            gap: 7px;
        }
        .admin-pagination-link {
            display: inline-flex;
            min-width: 40px;
            min-height: 36px;
            align-items: center;
            justify-content: center;
            padding: 6px 12px;
            border: 1px solid #dbe2ea;
            border-radius: 6px;
            background: #fff;
            color: #334155;
            font-size: .9rem;
            font-weight: 600;
            text-decoration: none;
        }
        .admin-pagination-link:hover {
            border-color: #94a3b8;
            color: #0f172a;
        }
        .admin-pagination-link.is-current {
            border-color: #2563eb;
            background: #2563eb;
            color: #fff;
        }
        .admin-pagination-link.is-disabled {
            background: #f8fafc;
            color: #94a3b8;
            cursor: not-allowed;
            opacity: .7;
        }
        @media (max-width: 575.98px) {
            .admin-pagination {
                align-items: stretch;
                padding: 12px;
            }
            .admin-pagination-left {
                align-items: flex-start;
                flex-direction: column;
                gap: 8px;
            }
            .admin-pagination-summary {
                white-space: normal;
            }
            .admin-page-controls {
                justify-content: space-between;
            }
        }

        #userModal .modal-content,
        #restrictionModal .modal-content {
            overflow: hidden;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            background: #fff;
            box-shadow: var(--shadow-lg);
        }

        #userModal .modal-header,
        #restrictionModal .modal-header {
            padding: 22px 24px 16px;
            border-bottom: 1px solid var(--border-default);
        }

        #userModal .modal-title,
        #restrictionModal .modal-title {
            color: var(--text-primary);
            font-size: 19px;
            font-weight: 700;
        }

        #userModal .modal-body,
        #restrictionModal .modal-body {
            padding: 20px 24px 24px;
            color: var(--text-secondary);
        }

        .user-detail-row {
            display: flex;
            justify-content: space-between;
            gap: 18px;
            padding: 11px 0;
            border-bottom: 1px solid var(--border-default);
        }

        .user-detail-row:first-child {
            padding-top: 0;
        }

        .user-detail-row:last-child {
            padding-bottom: 0;
            border-bottom: 0;
        }

        .user-detail-row strong {
            color: var(--text-primary);
            font-weight: 650;
        }

        .user-detail-row span {
            text-align: right;
            overflow-wrap: anywhere;
        }

        #restrictionModal .restriction-warning {
            margin: 18px 0 0;
        }

        #restrictionModal .modal-footer {
            padding: 16px 24px 22px;
            border-top: 0;
        }

        @media (max-width: 575.98px) {
            #userModal .modal-header,
            #restrictionModal .modal-header {
                padding: 18px 18px 14px;
            }

            #userModal .modal-body,
            #restrictionModal .modal-body {
                padding: 18px;
            }

            #restrictionModal .modal-footer {
                padding: 12px 18px 18px;
            }
        }
    </style>

</head>

<body>

<?php include "includes/sidebar.php"; ?>

<div class="main-content">

    <?php include "includes/topbar.php"; ?>

    <main class="page-content users-page">

        <!-- Page Heading -->
        <div class="page-heading">
            <h2>User Management</h2>
            <p>Manage all registered users</p>
        </div>

        <?php if ($message !== ""): ?>
            <div class="alert alert-<?= in_array($messageType, ["success", "danger"], true) ? e($messageType) : "success" ?> alert-dismissible fade show" role="alert">
                <?= e($message) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Summary Cards -->
        <div class="user-stats">

            <div class="stat-card">
                <i class="bi bi-people"></i>

                <div>
                    <p>Total Users</p>
                    <h3><?= e($totalUsers) ?></h3>
                </div>
            </div>

            <div class="stat-card">
                <i class="bi bi-person-check"></i>

                <div>
                    <p>Active Users</p>
                    <h3><?= e($activeUsers) ?></h3>
                </div>
            </div>

            <div class="stat-card">
                <i class="bi bi-person-x"></i>

                <div>
                    <p>Blocked Users</p>
                    <h3><?= e($blockedUsers) ?></h3>
                </div>
            </div>

            <div class="stat-card">
                <i class="bi bi-star"></i>

                <div>
                    <p>Total Points</p>
                    <h3><?= e($totalPoints) ?></h3>
                </div>
            </div>

        </div>

        <!-- Registered Users -->
        <section class="users-panel">

            <h4>Registered Users</h4>

            <!-- Search and Filters -->
            <form method="GET" class="filter-bar">
                <input type="hidden" name="per_page" value="<?= e($perPage) ?>">

                <input
                    type="search"
                    name="search"
                    placeholder="Search users..."
                    value="<?= e($search) ?>"
                >

                <select name="role">

                    <option value="">All Roles</option>

                    <?php foreach ($roles as $availableRole): ?>

                        <option
                            value="<?= e($availableRole) ?>"
                            <?= $role === $availableRole ? "selected" : "" ?>
                        >
                            <?= e(ucfirst($availableRole)) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <select name="status">

                    <option value="">All Status</option>

                    <option value="active"
                        <?= $status === "active" ? "selected" : "" ?>>
                        Active
                    </option>

                    <option value="blocked"
                        <?= $status === "blocked" ? "selected" : "" ?>>
                        Blocked
                    </option>

                </select>

                <button type="submit">Search</button>

                <a href="users.php">Reset</a>

            </form>

            <!-- Users Table -->
            <div class="table-responsive">

                <table class="table users-table">

                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Department</th>
                            <th>Points</th>
                            <th>Status</th>
                            <th>Created At</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (count($users) > 0): ?>

                        <?php foreach ($users as $user): ?>

                            <tr>

                                <td>
                                    <?= e($user["user_id"]) ?>
                                </td>

                                <td>
                                    <?= e($user["full_name"]) ?>
                                </td>

                                <td>
                                    <?= e($user["email"]) ?>
                                </td>

                                <td>
                                    <?= e(ucfirst($user["role"])) ?>
                                </td>

                                <td>
                                    <?= e($user["department"]) ?>
                                </td>

                                <td>
                                    <?= e($user["points"]) ?>
                                </td>

                                <td>
                                    <span class="status <?= $user["status"] === "active" ? "active" : "blocked" ?>">
                                        <?= e(ucfirst($user["status"])) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= !empty($user["created_at"])
                                        ? e(date("d M Y", strtotime($user["created_at"])))
                                        : "N/A" ?>
                                </td>

                                <td>

                                    <div class="action-buttons">

                                        <!-- View User -->
                                        <button
                                            type="button"
                                            class="view-btn"
                                            aria-label="View user details"
                                            data-name="<?= e($user["full_name"]) ?>"
                                            data-email="<?= e($user["email"]) ?>"
                                            data-role="<?= e($user["role"]) ?>"
                                            data-department="<?= e($user["department"]) ?>"
                                            data-phone="<?= e(isset($user["phone"]) && trim((string)$user["phone"]) !== "" ? $user["phone"] : "Not available") ?>"
                                        >
                                            <i class="bi bi-eye"></i>
                                        </button>

                                        <!-- Block / Unblock User -->
                                        <button
                                            type="button"
                                            class="block-btn status-action-btn"
                                            title="<?= $user["status"] === "active" ? "Restrict User" : "Unblock User" ?>"
                                            aria-label="<?= $user["status"] === "active" ? "Restrict User" : "Unblock User" ?>"
                                            data-user-id="<?= e($user["user_id"]) ?>"
                                            data-name="<?= e($user["full_name"]) ?>"
                                            data-email="<?= e($user["email"]) ?>"
                                            data-status="<?= e($user["status"]) ?>"
                                        >
                                            <i class="bi bi-person-slash"></i>
                                        </button>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="9" class="text-center">
                                No users found.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <div class="admin-pagination">
                <div class="admin-pagination-left">
                    <form method="GET" class="admin-pagination-size">
                        <input type="hidden" name="search" value="<?= e($search) ?>">
                        <input type="hidden" name="role" value="<?= e($role) ?>">
                        <input type="hidden" name="status" value="<?= e($status) ?>">
                        <label for="usersPerPage">Rows per page:</label>
                        <select id="usersPerPage" name="per_page" onchange="this.form.submit()">
                            <?php foreach ($allowedPageSizes as $pageSize): ?>
                                <option value="<?= e($pageSize) ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>><?= e($pageSize) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <span class="admin-pagination-summary">
                        Showing <?= $totalFilteredUsers > 0 ? e($offset + 1) : 0 ?>
                        to <?= e(min($offset + $perPage, $totalFilteredUsers)) ?>
                        of <?= e($totalFilteredUsers) ?> entries
                    </span>
                </div>
                <nav class="admin-page-controls" aria-label="User table pagination">
                    <?php if ($page > 1): ?>
                        <a class="admin-pagination-link" href="?<?= e(http_build_query(['search' => $search, 'role' => $role, 'status' => $status, 'per_page' => $perPage, 'page' => $page - 1])) ?>">Previous</a>
                    <?php else: ?>
                        <span class="admin-pagination-link is-disabled" aria-disabled="true">Previous</span>
                    <?php endif; ?>
                    <span class="admin-pagination-link is-current" aria-current="page"><?= e($page) ?> / <?= e($totalPages) ?></span>
                    <?php if ($page < $totalPages): ?>
                        <a class="admin-pagination-link" href="?<?= e(http_build_query(['search' => $search, 'role' => $role, 'status' => $status, 'per_page' => $perPage, 'page' => $page + 1])) ?>">Next</a>
                    <?php else: ?>
                        <span class="admin-pagination-link is-disabled" aria-disabled="true">Next</span>
                    <?php endif; ?>
                </nav>
            </div>

        </section>

    </main>

</div>

<!-- View User Modal -->
<div class="modal fade" id="userModal" tabindex="-1" aria-labelledby="userModalTitle" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-header">

                <h5 class="modal-title" id="userModalTitle">User Details</h5>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close">
                </button>

            </div>

            <div class="modal-body">

                <div class="user-detail-row">
                    <strong>Name</strong>
                    <span id="modalName"></span>
                </div>
                <div class="user-detail-row">
                    <strong>Email</strong>
                    <span id="modalEmail"></span>
                </div>
                <div class="user-detail-row">
                    <strong>Role</strong>
                    <span id="modalRole"></span>
                </div>
                <div class="user-detail-row">
                    <strong>Department</strong>
                    <span id="modalDepartment"></span>
                </div>
                <div class="user-detail-row">
                    <strong>Phone</strong>
                    <span id="modalPhone">Not available</span>
                </div>

            </div>

        </div>

    </div>

</div>

<!-- Restrict / Unblock Confirmation Modal -->
<div class="modal fade" id="restrictionModal" tabindex="-1" aria-labelledby="restrictionModalTitle" aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content">

            <form method="POST" id="restrictionForm">

                <div class="modal-header">
                    <h5 class="modal-title" id="restrictionModalTitle">Restrict User</h5>
                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Close">
                    </button>
                </div>

                <div class="modal-body">
                    <p class="mb-1"><strong id="restrictionName"></strong></p>
                    <p class="mb-0" id="restrictionEmail"></p>
                    <p class="restriction-warning" id="restrictionMessage">
                        Are you sure you want to restrict this user's account? The user will no longer be able to access their account.
                    </p>
                </div>

                <div class="modal-footer">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["csrf_token"]) ?>"
                    >
                    <input type="hidden" name="user_id" id="restrictionUserId">
                    <input type="hidden" name="action" id="restrictionAction" value="restrict">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                        Cancel
                    </button>
                    <button type="submit" class="btn btn-danger" id="restrictionSubmit">
                        Restricted
                    </button>
                </div>

            </form>

        </div>

    </div>

</div>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

<!-- Project JavaScript -->
<script src="../assets/js/admin.js"></script>
<script src="../assets/js/users.js"></script>
<script>
    document.addEventListener("DOMContentLoaded", function () {
        const modalElement = document.getElementById("restrictionModal");
        const form = document.getElementById("restrictionForm");
        const submitButton = document.getElementById("restrictionSubmit");
        const userIdInput = document.getElementById("restrictionUserId");
        const actionInput = document.getElementById("restrictionAction");
        const title = document.getElementById("restrictionModalTitle");
        const name = document.getElementById("restrictionName");
        const email = document.getElementById("restrictionEmail");
        const message = document.getElementById("restrictionMessage");

        document.querySelectorAll(".status-action-btn").forEach(function (button) {
            button.addEventListener("click", function () {
                const restricting = button.dataset.status === "active";

                userIdInput.value = button.dataset.userId || "";
                actionInput.value = restricting ? "restrict" : "unrestrict";
                title.textContent = restricting ? "Restrict User" : "Unblock User";
                name.textContent = button.dataset.name || "";
                email.textContent = button.dataset.email || "";
                message.textContent = restricting
                    ? "Are you sure you want to restrict this user's account? The user will no longer be able to access their account."
                    : "Are you sure you want to unblock this user's account?";
                submitButton.textContent = restricting ? "Restricted" : "Unblock";
                submitButton.classList.toggle("btn-danger", restricting);
                submitButton.classList.toggle("btn-primary", !restricting);
                submitButton.disabled = false;

                if (window.bootstrap && window.bootstrap.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
                }
            });
        });

        form.addEventListener("submit", function (event) {
            if (submitButton.disabled) {
                event.preventDefault();
                return;
            }

            submitButton.disabled = true;
            submitButton.textContent = "Processing...";
        });
    });
</script>

</body>
</html>
