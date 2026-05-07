<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';

start_session();
$pdo = db();

$errors = [];
$success = null;

function is_valid_date(string $s): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $s);
    return $dt instanceof DateTime && $dt->format('Y-m-d') === $s;
}

$checkIn = $_GET['check_in'] ?? '';
$checkOut = $_GET['check_out'] ?? '';
$roomTypeId = $_GET['room_type_id'] ?? '';

if (!is_string($checkIn)) $checkIn = '';
if (!is_string($checkOut)) $checkOut = '';
if (!is_string($roomTypeId)) $roomTypeId = '';

// Handle reservation creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'book') {
    require_csrf();

    $roomId = (string)($_POST['room_id'] ?? '');
    $guestName = trim((string)($_POST['guest_name'] ?? ''));
    $guestEmail = trim((string)($_POST['guest_email'] ?? ''));
    $ci = (string)($_POST['check_in'] ?? '');
    $co = (string)($_POST['check_out'] ?? '');

    if ($guestName === '') $errors[] = 'Guest name is required.';
    if ($guestEmail === '' || !filter_var($guestEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';
    if (!ctype_digit($roomId)) $errors[] = 'Invalid room selected.';
    if (!is_valid_date($ci) || !is_valid_date($co)) $errors[] = 'Invalid dates.';
    if (!$errors) {
        if ($ci >= $co) $errors[] = 'Check-out must be after check-in.';
    }

    if (!$errors) {
        // Ensure the room is still available for the requested range.
        $stmt = $pdo->prepare(
            "SELECT r.id
             FROM rooms r
             WHERE r.id = :room_id AND r.is_active = 1
             AND NOT EXISTS (
                SELECT 1
                FROM reservations res
                WHERE res.room_id = r.id
                  AND res.status IN ('pending','confirmed','checked_in')
                  AND (:check_in < res.check_out AND :check_out > res.check_in)
             )"
        );
        $stmt->execute([
            ':room_id' => (int)$roomId,
            ':check_in' => $ci,
            ':check_out' => $co,
        ]);
        $ok = $stmt->fetchColumn();
        if (!$ok) {
            $errors[] = 'Sorry, that room is no longer available for the selected dates.';
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO reservations (room_id, guest_name, guest_email, check_in, check_out, status)
                 VALUES (:room_id, :guest_name, :guest_email, :check_in, :check_out, 'pending')"
            );
            $ins->execute([
                ':room_id' => (int)$roomId,
                ':guest_name' => $guestName,
                ':guest_email' => $guestEmail,
                ':check_in' => $ci,
                ':check_out' => $co,
            ]);
            $success = 'Reservation created! Status: pending (waiting for manager confirmation).';
            // Keep the search parameters visible after booking.
            $checkIn = $ci;
            $checkOut = $co;
        }
    }
}

// Load room types for filter
$roomTypes = $pdo->query("SELECT id, name, price_per_night FROM room_types ORDER BY name ASC")->fetchAll();

$availableRooms = [];
$didSearch = false;
if ($checkIn !== '' || $checkOut !== '' || $roomTypeId !== '') {
    $didSearch = true;
    if (!is_valid_date($checkIn) || !is_valid_date($checkOut)) {
        $errors[] = 'Please enter valid check-in and check-out dates.';
    } elseif ($checkIn >= $checkOut) {
        $errors[] = 'Check-out must be after check-in.';
    } else {
        $params = [
            ':check_in' => $checkIn,
            ':check_out' => $checkOut,
        ];
        $typeFilterSql = '';
        if ($roomTypeId !== '' && ctype_digit($roomTypeId)) {
            $typeFilterSql = ' AND rt.id = :room_type_id ';
            $params[':room_type_id'] = (int)$roomTypeId;
        }

        $sql =
            "SELECT r.id AS room_id, r.room_number, rt.id AS room_type_id, rt.name AS room_type, rt.price_per_night
             FROM rooms r
             INNER JOIN room_types rt ON rt.id = r.room_type_id
             WHERE r.is_active = 1
             {$typeFilterSql}
             AND NOT EXISTS (
                SELECT 1
                FROM reservations res
                WHERE res.room_id = r.id
                  AND res.status IN ('pending','confirmed','checked_in')
                  AND (:check_in < res.check_out AND :check_out > res.check_in)
             )
             ORDER BY rt.name ASC, r.room_number ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $availableRooms = $stmt->fetchAll();
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Hotel Booking</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<nav class="navbar navbar-expand-lg navbar-dark bg-primary">
  <div class="container">
    <a class="navbar-brand fw-semibold" href="index.php">Hotel Booking</a>
    <div class="ms-auto">
      <a class="btn btn-outline-light btn-sm" href="admin_login.php">Manager Login</a>
    </div>
  </div>
</nav>

<div class="container py-4">
  <div class="row g-4">
    <div class="col-lg-5">
      <div class="card shadow-sm">
        <div class="card-body">
          <h5 class="card-title mb-3">Check Availability</h5>

          <?php if ($success): ?>
            <div class="alert alert-success"><?= h($success) ?></div>
          <?php endif; ?>
          <?php if ($errors): ?>
            <div class="alert alert-danger">
              <div class="fw-semibold mb-1">Please fix:</div>
              <ul class="mb-0">
                <?php foreach ($errors as $e): ?>
                  <li><?= h($e) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php endif; ?>

          <form method="get" class="row g-3">
            <div class="col-6">
              <label class="form-label">Check-in</label>
              <input type="date" name="check_in" class="form-control" value="<?= h($checkIn) ?>" required>
            </div>
            <div class="col-6">
              <label class="form-label">Check-out</label>
              <input type="date" name="check_out" class="form-control" value="<?= h($checkOut) ?>" required>
            </div>
            <div class="col-12">
              <label class="form-label">Room type (optional)</label>
              <select name="room_type_id" class="form-select">
                <option value="">All types</option>
                <?php foreach ($roomTypes as $rt): ?>
                  <option value="<?= (int)$rt['id'] ?>" <?= ($roomTypeId !== '' && (int)$roomTypeId === (int)$rt['id']) ? 'selected' : '' ?>>
                    <?= h($rt['name']) ?> — $<?= h(number_format((float)$rt['price_per_night'], 2)) ?>/night
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12 d-grid">
              <button class="btn btn-primary">Search</button>
            </div>
          </form>
        </div>
      </div>

      <div class="text-muted small mt-3">
        Availability check uses date overlap logic: booking dates are treated as \([check\_in, check\_out)\).
      </div>
    </div>

    <div class="col-lg-7">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="d-flex align-items-center justify-content-between mb-2">
            <h5 class="card-title mb-0">Available Rooms</h5>
            <?php if ($didSearch && $checkIn && $checkOut): ?>
              <span class="badge text-bg-secondary"><?= h($checkIn) ?> → <?= h($checkOut) ?></span>
            <?php endif; ?>
          </div>

          <?php if (!$didSearch): ?>
            <div class="alert alert-info mb-0">Select your dates to see available rooms.</div>
          <?php elseif ($errors): ?>
            <div class="alert alert-warning mb-0">Fix the errors on the left and search again.</div>
          <?php elseif (!$availableRooms): ?>
            <div class="alert alert-warning mb-0">No rooms available for the selected dates.</div>
          <?php else: ?>
            <div class="table-responsive">
              <table class="table align-middle">
                <thead>
                  <tr>
                    <th>Room</th>
                    <th>Type</th>
                    <th class="text-end">Price/night</th>
                    <th style="width: 280px;">Book</th>
                  </tr>
                </thead>
                <tbody>
                <?php foreach ($availableRooms as $r): ?>
                  <tr>
                    <td class="fw-semibold"><?= h($r['room_number']) ?></td>
                    <td><?= h($r['room_type']) ?></td>
                    <td class="text-end">$<?= h(number_format((float)$r['price_per_night'], 2)) ?></td>
                    <td>
                      <form method="post" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="book">
                        <input type="hidden" name="room_id" value="<?= (int)$r['room_id'] ?>">
                        <input type="hidden" name="check_in" value="<?= h($checkIn) ?>">
                        <input type="hidden" name="check_out" value="<?= h($checkOut) ?>">
                        <div class="col-6">
                          <input class="form-control form-control-sm" name="guest_name" placeholder="Your name" required>
                        </div>
                        <div class="col-6">
                          <input class="form-control form-control-sm" name="guest_email" placeholder="Email" type="email" required>
                        </div>
                        <div class="col-12 d-grid">
                          <button class="btn btn-success btn-sm">Request reservation</button>
                        </div>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <div class="text-muted small">
              Reservations are created as <span class="fw-semibold">pending</span> and must be confirmed by a manager.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="mt-3 d-flex gap-2">
        <a class="btn btn-outline-secondary btn-sm" href="index.php">Reset</a>
        <a class="btn btn-outline-primary btn-sm" href="admin_login.php">Go to Manager Panel</a>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

