<?php
declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';

require_manager();
$pdo = db();

$flash = null;
$flashType = 'success';

function post_action(): string {
    return is_string($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
}

function valid_date(string $s): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $s);
    return $dt instanceof DateTime && $dt->format('Y-m-d') === $s;
}

// Handle manager actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = post_action();

    try {
        if ($action === 'update_reservation_status') {
            $id = (string)($_POST['reservation_id'] ?? '');
            $newStatus = (string)($_POST['new_status'] ?? '');
            $note = trim((string)($_POST['manager_note'] ?? ''));

            $allowed = ['confirmed', 'checked_in', 'checked_out', 'cancelled'];
            if (!ctype_digit($id) || !in_array($newStatus, $allowed, true)) {
                throw new RuntimeException('Invalid request.');
            }

            $stmt = $pdo->prepare("UPDATE reservations SET status = :s, manager_note = :n WHERE id = :id");
            $stmt->execute([
                ':s' => $newStatus,
                ':n' => ($note === '' ? null : $note),
                ':id' => (int)$id,
            ]);
            $flash = 'Reservation updated.';
        } elseif ($action === 'add_room_type') {
            $name = trim((string)($_POST['name'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $price = (string)($_POST['price_per_night'] ?? '0');

            if ($name === '') throw new RuntimeException('Room type name is required.');
            if (!is_numeric($price) || (float)$price < 0) throw new RuntimeException('Invalid price.');

            $stmt = $pdo->prepare("INSERT INTO room_types (name, description, price_per_night) VALUES (:n,:d,:p)");
            $stmt->execute([
                ':n' => $name,
                ':d' => ($desc === '' ? null : $desc),
                ':p' => (float)$price,
            ]);
            $flash = 'Room type added.';
        } elseif ($action === 'update_room_type') {
            $id = (string)($_POST['room_type_id'] ?? '');
            $name = trim((string)($_POST['name'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $price = (string)($_POST['price_per_night'] ?? '0');

            if (!ctype_digit($id)) throw new RuntimeException('Invalid room type.');
            if ($name === '') throw new RuntimeException('Room type name is required.');
            if (!is_numeric($price) || (float)$price < 0) throw new RuntimeException('Invalid price.');

            $stmt = $pdo->prepare("UPDATE room_types SET name=:n, description=:d, price_per_night=:p WHERE id=:id");
            $stmt->execute([
                ':n' => $name,
                ':d' => ($desc === '' ? null : $desc),
                ':p' => (float)$price,
                ':id' => (int)$id,
            ]);
            $flash = 'Room type updated.';
        } elseif ($action === 'delete_room_type') {
            $id = (string)($_POST['room_type_id'] ?? '');
            if (!ctype_digit($id)) throw new RuntimeException('Invalid room type.');

            // prevent delete if rooms exist
            $cnt = (int)$pdo->prepare("SELECT COUNT(*) FROM rooms WHERE room_type_id = :id")
                ->execute([':id' => (int)$id]) ?: 0;
            $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM rooms WHERE room_type_id = :id");
            $stmtCnt->execute([':id' => (int)$id]);
            $roomCount = (int)$stmtCnt->fetchColumn();
            if ($roomCount > 0) throw new RuntimeException('Cannot delete: rooms exist for this type.');

            $del = $pdo->prepare("DELETE FROM room_types WHERE id = :id");
            $del->execute([':id' => (int)$id]);
            $flash = 'Room type deleted.';
        } elseif ($action === 'add_room') {
            $roomNumber = trim((string)($_POST['room_number'] ?? ''));
            $roomTypeId = (string)($_POST['room_type_id'] ?? '');
            $active = isset($_POST['is_active']) ? 1 : 0;

            if ($roomNumber === '') throw new RuntimeException('Room number is required.');
            if (!ctype_digit($roomTypeId)) throw new RuntimeException('Invalid room type.');

            $stmt = $pdo->prepare("INSERT INTO rooms (room_number, room_type_id, is_active) VALUES (:rn,:rt,:a)");
            $stmt->execute([
                ':rn' => $roomNumber,
                ':rt' => (int)$roomTypeId,
                ':a' => $active,
            ]);
            $flash = 'Room added.';
        } elseif ($action === 'toggle_room_active') {
            $roomId = (string)($_POST['room_id'] ?? '');
            $newActive = (string)($_POST['new_active'] ?? '');
            if (!ctype_digit($roomId) || !in_array($newActive, ['0','1'], true)) {
                throw new RuntimeException('Invalid room request.');
            }
            $stmt = $pdo->prepare("UPDATE rooms SET is_active = :a WHERE id = :id");
            $stmt->execute([
                ':a' => (int)$newActive,
                ':id' => (int)$roomId,
            ]);
            $flash = 'Room updated.';
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        $flash = $e->getMessage();
        $flashType = 'danger';
    }
}

// Report: occupancy for a date (default today)
$reportDate = $_GET['date'] ?? '';
if (!is_string($reportDate)) $reportDate = '';
if ($reportDate === '') $reportDate = (new DateTime('now'))->format('Y-m-d');
if (!valid_date($reportDate)) $reportDate = (new DateTime('now'))->format('Y-m-d');

// Total active rooms
$totalActiveRooms = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE is_active = 1")->fetchColumn();

// Occupied rooms on reportDate (confirmed or checked_in where reportDate in [check_in, check_out))
$stmtOcc = $pdo->prepare(
    "SELECT COUNT(DISTINCT r.id)
     FROM rooms r
     INNER JOIN reservations res ON res.room_id = r.id
     WHERE r.is_active = 1
       AND res.status IN ('confirmed','checked_in')
       AND (:d >= res.check_in AND :d < res.check_out)"
);
$stmtOcc->execute([':d' => $reportDate]);
$occupiedRooms = (int)$stmtOcc->fetchColumn();

$availableToday = max(0, $totalActiveRooms - $occupiedRooms);

// Load reservations list
$filterStatus = $_GET['status'] ?? '';
if (!is_string($filterStatus)) $filterStatus = '';
$validStatuses = ['','pending','confirmed','checked_in','checked_out','cancelled'];
if (!in_array($filterStatus, $validStatuses, true)) $filterStatus = '';

$where = '';
$params = [];
if ($filterStatus !== '') {
    $where = "WHERE res.status = :st";
    $params[':st'] = $filterStatus;
}

$stmtRes = $pdo->prepare(
    "SELECT res.*, r.room_number, rt.name AS room_type
     FROM reservations res
     INNER JOIN rooms r ON r.id = res.room_id
     INNER JOIN room_types rt ON rt.id = r.room_type_id
     {$where}
     ORDER BY
       CASE res.status
         WHEN 'pending' THEN 1
         WHEN 'confirmed' THEN 2
         WHEN 'checked_in' THEN 3
         WHEN 'checked_out' THEN 4
         WHEN 'cancelled' THEN 5
         ELSE 99
       END,
       res.check_in ASC, res.id DESC
     LIMIT 200"
);
$stmtRes->execute($params);
$reservations = $stmtRes->fetchAll();

// Room types & rooms
$roomTypes = $pdo->query("SELECT * FROM room_types ORDER BY name ASC")->fetchAll();
$rooms = $pdo->query(
    "SELECT r.*, rt.name AS room_type
     FROM rooms r
     INNER JOIN room_types rt ON rt.id = r.room_type_id
     ORDER BY rt.name ASC, r.room_number ASC"
)->fetchAll();

$managerName = is_string($_SESSION['manager_name'] ?? null) ? (string)$_SESSION['manager_name'] : 'Manager';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manager Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
  <div class="container">
    <a class="navbar-brand fw-semibold" href="admin_dashboard.php">Manager Panel</a>
    <div class="ms-auto d-flex align-items-center gap-2">
      <span class="text-white-50 small">Signed in as <span class="text-white"><?= h($managerName) ?></span></span>
      <a class="btn btn-outline-light btn-sm" href="admin_logout.php">Logout</a>
    </div>
  </div>
</nav>

<div class="container py-4">
  <?php if ($flash): ?>
    <div class="alert alert-<?= h($flashType) ?>"><?= h($flash) ?></div>
  <?php endif; ?>

  <div class="row g-4">
    <div class="col-lg-4">
      <div class="card shadow-sm">
        <div class="card-body">
          <h5 class="card-title mb-3">Quick Report</h5>
          <form method="get" class="row g-2 mb-3">
            <div class="col-7">
              <input type="date" class="form-control" name="date" value="<?= h($reportDate) ?>">
            </div>
            <div class="col-5 d-grid">
              <button class="btn btn-secondary">View</button>
            </div>
          </form>

          <div class="d-flex justify-content-between border rounded p-3 bg-body">
            <div>
              <div class="text-muted small">Occupied</div>
              <div class="fs-3 fw-semibold"><?= (int)$occupiedRooms ?></div>
            </div>
            <div class="text-end">
              <div class="text-muted small">Available</div>
              <div class="fs-3 fw-semibold"><?= (int)$availableToday ?></div>
            </div>
          </div>
          <div class="text-muted small mt-2">
            Total active rooms: <span class="fw-semibold"><?= (int)$totalActiveRooms ?></span>
          </div>
        </div>
      </div>

      <div class="card shadow-sm mt-4">
        <div class="card-body">
          <h5 class="card-title mb-3">Add Room</h5>
          <form method="post" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_room">
            <div class="col-6">
              <label class="form-label small">Room number</label>
              <input class="form-control" name="room_number" placeholder="e.g. 305" required>
            </div>
            <div class="col-6">
              <label class="form-label small">Type</label>
              <select class="form-select" name="room_type_id" required>
                <?php foreach ($roomTypes as $rt): ?>
                  <option value="<?= (int)$rt['id'] ?>"><?= h($rt['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12 form-check ms-2">
              <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
              <label class="form-check-label small" for="is_active">Active</label>
            </div>
            <div class="col-12 d-grid">
              <button class="btn btn-primary">Add room</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-8">
      <div class="card shadow-sm">
        <div class="card-body">
          <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between mb-2">
            <h5 class="card-title mb-0">Reservations</h5>
            <form method="get" class="d-flex gap-2 align-items-center">
              <select name="status" class="form-select form-select-sm" style="width: 180px;">
                <option value="" <?= $filterStatus===''?'selected':'' ?>>All statuses</option>
                <?php foreach (['pending','confirmed','checked_in','checked_out','cancelled'] as $st): ?>
                  <option value="<?= h($st) ?>" <?= $filterStatus===$st?'selected':'' ?>><?= h(ucwords(str_replace('_',' ', $st))) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="btn btn-outline-secondary btn-sm">Filter</button>
            </form>
          </div>

          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>Guest</th>
                  <th>Room</th>
                  <th>Dates</th>
                  <th>Status</th>
                  <th style="width: 280px;">Actions</th>
                </tr>
              </thead>
              <tbody>
              <?php if (!$reservations): ?>
                <tr><td colspan="6" class="text-muted">No reservations found.</td></tr>
              <?php endif; ?>
              <?php foreach ($reservations as $res): ?>
                <?php
                  $status = (string)$res['status'];
                  $badge = match ($status) {
                    'pending' => 'warning',
                    'confirmed' => 'primary',
                    'checked_in' => 'success',
                    'checked_out' => 'secondary',
                    'cancelled' => 'danger',
                    default => 'light'
                  };
                ?>
                <tr>
                  <td class="text-muted">#<?= (int)$res['id'] ?></td>
                  <td>
                    <div class="fw-semibold"><?= h((string)$res['guest_name']) ?></div>
                    <div class="text-muted small"><?= h((string)$res['guest_email']) ?></div>
                  </td>
                  <td>
                    <div class="fw-semibold"><?= h((string)$res['room_number']) ?></div>
                    <div class="text-muted small"><?= h((string)$res['room_type']) ?></div>
                  </td>
                  <td>
                    <div class="small"><?= h((string)$res['check_in']) ?> → <?= h((string)$res['check_out']) ?></div>
                  </td>
                  <td><span class="badge text-bg-<?= h($badge) ?>"><?= h($status) ?></span></td>
                  <td>
                    <form method="post" class="d-flex flex-wrap gap-2 align-items-center">
                      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                      <input type="hidden" name="action" value="update_reservation_status">
                      <input type="hidden" name="reservation_id" value="<?= (int)$res['id'] ?>">
                      <input type="text" name="manager_note" class="form-control form-control-sm" placeholder="Note" value="<?= h((string)($res['manager_note'] ?? '')) ?>" style="max-width: 140px;">
                      <select name="new_status" class="form-select form-select-sm" style="max-width: 140px;">
                        <?php
                          $opts = ['confirmed'=>'Confirm','checked_in'=>'Check-in','checked_out'=>'Check-out','cancelled'=>'Cancel'];
                          foreach ($opts as $val=>$label):
                        ?>
                          <option value="<?= h($val) ?>"><?= h($label) ?></option>
                        <?php endforeach; ?>
                      </select>
                      <button class="btn btn-sm btn-outline-primary">Apply</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="text-muted small">Showing up to 200 latest reservations.</div>
        </div>
      </div>

      <div class="card shadow-sm mt-4">
        <div class="card-body">
          <h5 class="card-title mb-3">Room Types</h5>

          <div class="table-responsive">
            <table class="table align-middle">
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Description</th>
                  <th class="text-end">Price/night</th>
                  <th style="width: 180px;"></th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($roomTypes as $rt): ?>
                <tr>
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="update_room_type">
                    <input type="hidden" name="room_type_id" value="<?= (int)$rt['id'] ?>">
                    <td><input class="form-control" name="name" value="<?= h((string)$rt['name']) ?>" required></td>
                    <td><input class="form-control" name="description" value="<?= h((string)($rt['description'] ?? '')) ?>"></td>
                    <td><input class="form-control text-end" name="price_per_night" value="<?= h((string)$rt['price_per_night']) ?>" required></td>
                    <td class="text-end">
                      <button class="btn btn-sm btn-outline-primary">Save</button>
                    </td>
                  </form>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <div class="border rounded p-3 bg-body mt-2">
            <div class="fw-semibold mb-2">Add new room type</div>
            <form method="post" class="row g-2">
              <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="add_room_type">
              <div class="col-md-3">
                <input class="form-control" name="name" placeholder="Type name" required>
              </div>
              <div class="col-md-6">
                <input class="form-control" name="description" placeholder="Description">
              </div>
              <div class="col-md-2">
                <input class="form-control text-end" name="price_per_night" placeholder="Price" required>
              </div>
              <div class="col-md-1 d-grid">
                <button class="btn btn-success">Add</button>
              </div>
            </form>
          </div>

          <div class="text-muted small mt-2">
            To delete a type, remove all rooms of that type first.
          </div>
        </div>
      </div>

      <div class="card shadow-sm mt-4">
        <div class="card-body">
          <h5 class="card-title mb-3">Rooms</h5>
          <div class="table-responsive">
            <table class="table align-middle">
              <thead>
                <tr>
                  <th>Room</th>
                  <th>Type</th>
                  <th>Active</th>
                  <th style="width: 140px;"></th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($rooms as $room): ?>
                <tr>
                  <td class="fw-semibold"><?= h((string)$room['room_number']) ?></td>
                  <td><?= h((string)$room['room_type']) ?></td>
                  <td>
                    <?php if ((int)$room['is_active'] === 1): ?>
                      <span class="badge text-bg-success">Yes</span>
                    <?php else: ?>
                      <span class="badge text-bg-secondary">No</span>
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                    <form method="post">
                      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                      <input type="hidden" name="action" value="toggle_room_active">
                      <input type="hidden" name="room_id" value="<?= (int)$room['id'] ?>">
                      <input type="hidden" name="new_active" value="<?= ((int)$room['is_active'] === 1) ? '0' : '1' ?>">
                      <button class="btn btn-sm btn-outline-secondary">
                        <?= ((int)$room['is_active'] === 1) ? 'Deactivate' : 'Activate' ?>
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

