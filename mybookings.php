<?php
// mybookings.php — The Silent Room
require_once 'config.php';
require_auth();

$pdo = db();
$u   = current_user();

// ── Actions (check-in / cancel) ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf($_POST['csrf_token'] ?? '')) {
    $action     = $_POST['action']     ?? '';
    $booking_id = (int)($_POST['booking_id'] ?? 0);

    // Verify booking belongs to this user
    $bk = $pdo->prepare('SELECT * FROM bookings WHERE id = ? AND user_id = ?');
    $bk->execute([$booking_id, $u['id']]);
    $bk = $bk->fetch();

    if ($bk) {
        if ($action === 'checkin' && $bk['status'] === 'confirmed') {
            $pdo->prepare('UPDATE bookings SET status="active", checked_in_at=NOW() WHERE id=?')
                ->execute([$booking_id]);
            // Increment occupancy
            $pdo->prepare('UPDATE occupancy SET current_count = current_count + 1 WHERE room_id = ?')
                ->execute([$bk['room_id']]);
            redirect('mybookings.php', 'success', 'Checked in successfully!');

        } elseif ($action === 'checkout' && $bk['status'] === 'active') {
            $pdo->prepare('UPDATE bookings SET status="completed", checked_out_at=NOW() WHERE id=?')
                ->execute([$booking_id]);
            $pdo->prepare('UPDATE occupancy SET current_count = GREATEST(current_count - 1, 0) WHERE room_id = ?')
                ->execute([$bk['room_id']]);
            redirect('mybookings.php', 'success', 'Checked out. Thanks for using the Silent Room!');

        } elseif ($action === 'cancel' && in_array($bk['status'], ['confirmed','active'])) {
            $pdo->prepare('UPDATE bookings SET status="cancelled" WHERE id=?')
                ->execute([$booking_id]);
            if ($bk['status'] === 'active') {
                $pdo->prepare('UPDATE occupancy SET current_count = GREATEST(current_count - 1, 0) WHERE room_id = ?')
                    ->execute([$bk['room_id']]);
            }
            $pdo->prepare('INSERT INTO notifications (user_id, type, message) VALUES (?,?,?)')
                ->execute([$u['id'], 'booking_cancelled', "Booking {$bk['reference']} has been cancelled."]);
            redirect('mybookings.php', 'success', 'Booking cancelled.');
        }
    }
    redirect('mybookings.php', 'warning', 'Action could not be performed.');
}

// ── Load bookings ─────────────────────────────────────────────
$filter = $_GET['filter'] ?? 'all';

$sql = 'SELECT b.*, r.name AS room_name, r.block, r.floor, r.room_type
          FROM bookings b JOIN rooms r ON r.id = b.room_id
         WHERE b.user_id = ?';
$params = [$u['id']];

if ($filter === 'active')    { $sql .= ' AND b.status IN ("confirmed","active") AND b.booking_date = CURDATE()'; }
elseif ($filter === 'upcoming') { $sql .= ' AND b.status = "confirmed" AND b.booking_date > CURDATE()'; }
elseif ($filter === 'completed') { $sql .= ' AND b.status IN ("completed","cancelled","no_show")'; }

$sql .= ' ORDER BY b.booking_date DESC, b.start_time DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll();

// Stats
$s = $pdo->prepare(
    'SELECT
       COUNT(CASE WHEN status IN ("confirmed","active") AND booking_date >= CURDATE() THEN 1 END) AS active_cnt,
       COUNT(CASE WHEN status = "confirmed" AND booking_date > CURDATE() THEN 1 END)              AS upcoming_cnt,
       COUNT(CASE WHEN MONTH(booking_date) = MONTH(CURDATE()) AND YEAR(booking_date) = YEAR(CURDATE()) THEN 1 END) AS month_cnt,
       COALESCE(SUM(CASE WHEN status = "completed"
                    THEN TIME_TO_SEC(TIMEDIFF(end_time, start_time)) / 3600 END), 0) AS hours_total
     FROM bookings WHERE user_id = ?'
);
$s->execute([$u['id']]);
$stats = $s->fetch();

$purpose_labels = [
    'independent_study' => 'Independent study',
    'online_class'      => 'Online class',
    'research'          => 'Research',
    'group_project'     => 'Group project',
    'exam_prep'         => 'Exam prep',
    'other'             => 'Other',
];

html_head('My Bookings');
?>
<style>
  .tab-pills { display:flex; gap:6px; margin-bottom:20px; }
  .tab-pill {
    padding:6px 14px; border-radius:20px; font-size:12px; font-weight:500;
    cursor:pointer; border:1px solid var(--border); background:transparent;
    color:var(--text-secondary); font-family:var(--font-body); transition:all .18s; text-decoration:none;
  }
  .tab-pill.active { background:var(--teal-glow); color:var(--teal); border-color:rgba(0,201,167,.3); }
  .tab-pill:hover:not(.active) { color:var(--text-primary); background:var(--surface-hover); }
  .actions-cell { display:flex; gap:6px; }
</style>

<?php topbar('mybookings.php') ?>

<main>
  <div class="container page-content">
    <?php flash_html() ?>

    <div class="page-header animate-in">
      <div>
        <h2 class="page-title">My Bookings</h2>
        <p class="page-subtitle">Manage your room reservations</p>
      </div>
      <div class="page-actions">
        <a href="booking.php" class="btn btn-primary">
          <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
            <path d="M7 2v10M2 7h10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
          </svg>
          New booking
        </a>
      </div>
    </div>

    <!-- Stats -->
    <div class="grid-4 mb-24 animate-in animate-in-1">
      <div class="stat-card">
        <div class="stat-value"><?= (int)$stats['active_cnt'] ?></div>
        <div class="stat-label">Active bookings</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--amber)"><?= (int)$stats['upcoming_cnt'] ?></div>
        <div class="stat-label">Upcoming</div>
      </div>
      <div class="stat-card">
        <div class="stat-value"><?= (int)$stats['month_cnt'] ?></div>
        <div class="stat-label">Total this month</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--teal)"><?= round($stats['hours_total'], 1) ?>h</div>
        <div class="stat-label">Study hours logged</div>
      </div>
    </div>

    <!-- Filter tabs -->
    <div class="tab-pills animate-in animate-in-2">
      <?php foreach (['all' => 'All', 'active' => 'Active', 'upcoming' => 'Upcoming', 'completed' => 'Completed'] as $k => $l): ?>
        <a href="?filter=<?= $k ?>" class="tab-pill <?= $filter === $k ? 'active' : '' ?>"><?= $l ?></a>
      <?php endforeach; ?>
    </div>

    <!-- Table -->
    <div class="card animate-in animate-in-3">
      <?php if (empty($bookings)): ?>
        <p style="text-align:center;padding:32px;color:var(--text-secondary)">
          No bookings found. <a href="availability.php" style="color:var(--teal)">Book a room →</a>
        </p>
      <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Reference</th>
              <th>Room</th>
              <th>Date</th>
              <th>Time</th>
              <th>Purpose</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($bookings as $b):
              $badge = match($b['status']) {
                'active'    => '<span class="badge badge-teal"><span class="dot dot-green"></span>Active</span>',
                'confirmed' => '<span class="badge badge-amber"><span class="dot dot-amber"></span>Confirmed</span>',
                'completed' => '<span class="badge badge-neutral">Completed</span>',
                'cancelled' => '<span class="badge badge-red">Cancelled</span>',
                'no_show'   => '<span class="badge badge-red">No-show</span>',
                default     => '<span class="badge badge-neutral">' . e($b['status']) . '</span>',
              };
              $is_today = ($b['booking_date'] === date('Y-m-d'));
            ?>
            <tr>
              <td style="font-size:11px;color:var(--text-secondary)"><?= e($b['reference']) ?></td>
              <td>
                <div style="font-weight:500;font-size:13px"><?= e($b['room_name']) ?></div>
                <div style="font-size:11px;color:var(--text-secondary)"><?= e($b['floor'] ?? '') ?></div>
              </td>
              <td style="color:var(--text-secondary)"><?= date('D j M', strtotime($b['booking_date'])) ?></td>
              <td style="color:var(--text-secondary)">
                <?= substr($b['start_time'],0,5) ?> – <?= substr($b['end_time'],0,5) ?>
              </td>
              <td style="color:var(--text-secondary)"><?= e($purpose_labels[$b['purpose']] ?? $b['purpose']) ?></td>
              <td><?= $badge ?></td>
              <td>
                <form method="POST" style="display:inline" onsubmit="return confirm('Are you sure?')">
                  <?= csrf_field() ?>
                  <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                  <div class="actions-cell">
                    <?php if ($b['status'] === 'confirmed' && $is_today): ?>
                      <button name="action" value="checkin" class="btn btn-ghost btn-sm">Check in</button>
                    <?php elseif ($b['status'] === 'active'): ?>
                      <button name="action" value="checkout" class="btn btn-ghost btn-sm">Check out</button>
                    <?php elseif ($b['status'] === 'completed'): ?>
                      <a href="feedback.php?booking_id=<?= $b['id'] ?>" class="btn btn-ghost btn-sm">Review</a>
                    <?php endif; ?>
                    <?php if (in_array($b['status'], ['confirmed','active'])): ?>
                      <button name="action" value="cancel" class="btn btn-danger btn-sm">Cancel</button>
                    <?php endif; ?>
                  </div>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

  </div>
</main>
</body></html>
