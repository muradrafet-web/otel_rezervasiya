<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';

start_session();
$pdo = db();

if (is_manager_logged_in()) {
    header('Location: admin_dashboard.php');
    exit;
}

$error = null;

// If the SQL seed wasn't imported or password hash differs, ensure a default manager exists on first run.
function ensure_default_manager(PDO $pdo): void {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($count > 0) return;

    $hash = password_hash('admin123', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (:n,:e,:p,'manager')");
    $stmt->execute([
        ':n' => 'Hotel Manager',
        ':e' => 'admin@hotel.test',
        ':p' => $hash,
    ]);
}

ensure_default_manager($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $error = 'Email and password are required.';
    } else {
        $stmt = $pdo->prepare("SELECT id, password_hash, role, full_name FROM users WHERE email = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if (!$user || ($user['role'] ?? '') !== 'manager' || !password_verify($password, (string)$user['password_hash'])) {
            $error = 'Invalid credentials.';
        } else {
            $_SESSION['manager_user_id'] = (int)$user['id'];
            $_SESSION['manager_name'] = (string)($user['full_name'] ?? 'Manager');
            header('Location: admin_dashboard.php');
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manager Login</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand fw-semibold" href="index.php">Hotel Booking</a>
  </div>
</nav>

<div class="container py-5" style="max-width: 520px;">
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <h4 class="mb-2">Manager Login</h4>
      <p class="text-muted mb-4">Sign in to manage reservations and reports.</p>

      <?php if ($error): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
      <?php endif; ?>

      <form method="post" class="vstack gap-3">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div>
          <label class="form-label">Email</label>
          <input class="form-control" type="email" name="email" value="<?= h((string)($_POST['email'] ?? 'admin@hotel.test')) ?>" required>
        </div>
        <div>
          <label class="form-label">Password</label>
          <input class="form-control" type="password" name="password" required>
        </div>
        <div class="d-grid">
          <button class="btn btn-primary">Sign in</button>
        </div>
      </form>

      <hr class="my-4">
      <div class="small text-muted">
        Default (first run): <span class="fw-semibold">admin@hotel.test</span> / <span class="fw-semibold">admin123</span>
      </div>
    </div>
  </div>

  <div class="mt-3">
    <a class="btn btn-outline-secondary btn-sm" href="index.php">Back to booking</a>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

