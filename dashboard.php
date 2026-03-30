<?php
// dashboard.php — The Silent Room
require_once 'config.php';
require_auth();

$u    = current_user();
$pdo  = db();

// ── Stat counters ────────────────────────────────────────────
$total_rooms = (int)$pdo->query('SELECT COUNT(*) FROM rooms WHERE is_active = 1')->fetchColumn();

$occ_row = $pdo->query(
    'SELECT
       SUM(CASE WHEN (o.current_count / r.capacity) < 0.9 THEN 1 ELSE 0 END) AS avail,
       SUM(CASE WHEN (o.current_count / r.capacity) >= 0.9 THEN 1 ELSE 0 END) AS occ
       FROM rooms r LEFT JOIN occupancy o ON o.room_id = r.id
       WHERE r.is_active = 1'
)->fetch();
$available = (int)($occ_row['avail'] ?? 0);
$occupied  = (int)($occ_row['occ']  ?? 0);

// User's bookings today + upcoming
$my_bookings = (int)$pdo->prepare(
    'SELECT COUNT(*) FROM bookings
      WHERE user_id = ? AND status IN ("confirmed","active")
        AND booking_date >= CURDATE()'
)->execute([$u['id']]) ? $pdo->query(
    'SELECT COUNT(*) FROM bookings
      WHERE user_id = ' . (int)$u['id'] . '
        AND status IN ("confirmed","active")
        AND booking_date >= CURDATE()'
)->fetchColumn() : 0;

// Simpler approach:
$stmt = $pdo->prepare(
    'SELECT COUNT(*) FROM bookings
      WHERE user_id = ? AND status IN ("confirmed","active") AND booking_date >= CURDATE()'
);
$stmt->execute([$u['id']]);
$my_bookings = (int)$stmt->fetchColumn();

// Total users online today (approximation: distinct users with bookings today)
$stmt2 = $pdo->query(
    'SELECT COUNT(DISTINCT user_id) FROM bookings
      WHERE booking_date = CURDATE() AND status IN ("confirmed","active","completed")'
);
$users_today = (int)$stmt2->fetchColumn();

// Room status for the mini-map
$rooms = $pdo->query(
    'SELECT r.id, r.name, r.capacity, COALESCE(o.current_count,0) AS cnt
       FROM rooms r LEFT JOIN occupancy o ON o.room_id = r.id
      WHERE r.is_active = 1 ORDER BY r.name'
)->fetchAll();

// Hourly occupancy trend (last 10 hours from now)
$trend = [];
for ($h = 7; $h <= 16; $h++) {
    $cnt = $pdo->prepare(
        'SELECT COUNT(*) FROM bookings
          WHERE booking_date = CURDATE()
            AND start_time <= ? AND end_time > ?
            AND status IN ("confirmed","active","completed")'
    );
    $ts = sprintf('%02d:00:00', $h);
    $cnt->execute([$ts, $ts]);
    $trend[$h] = (int)$cnt->fetchColumn();
}
$max_trend = max(array_values($trend)) ?: 1;

html_head('Dashboard');
?>

<?php topbar('dashboard.php') ?>

<main>
  <div class="container page-content">

    <?php flash_html() ?>

    <!-- Welcome -->
    <div class="animate-in" style="margin-bottom:28px">
      <div class="live-pill"><span class="dot dot-green"></span>Live occupancy active</div>
      <h2 style="font-size:26px;font-weight:700;letter-spacing:-.03em;margin-bottom:4px">
        Good <?= (date('G') < 12 ? 'morning' : (date('G') < 17 ? 'afternoon' : 'evening')) ?>,
        <?= e(explode(' ', $u['full_name'])[0]) ?> 👋
      </h2>
      <p class="page-subtitle">
        <?= date('l, j F Y') ?> &middot; Institute of Management &amp; Technology
      </p>
    </div>

    <!-- Stats -->
    <div class="grid-4 mb-24 animate-in animate-in-1">
      <div class="stat-card">
        <div class="stat-value"><?= $available ?></div>
        <div class="stat-label">Available rooms</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--danger)"><?= $occupied ?></div>
        <div class="stat-label">Occupied rooms</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--amber)"><?= $my_bookings ?></div>
        <div class="stat-label">Your bookings</div>
      </div>
      <div class="stat-card">
        <div class="stat-value"><?= $users_today ?></div>
        <div class="stat-label">Campus users today</div>
      </div>
    </div>

    <!-- Room map + Quick actions -->
    <div class="grid-2 mb-24 animate-in animate-in-2">

      <div class="card">
        <p class="section-label">Room status overview</p>
        <div class="room-map">
          <?php foreach ($rooms as $r):
            $pct    = $r['capacity'] > 0 ? ($r['cnt'] / $r['capacity']) * 100 : 0;
            $status = occ_status($r['cnt'], $r['capacity']);
            $pip_cls = match($status) { 'occupied' => 'occ', 'filling' => 'fill', default => 'avail' };
            $dot_cls = match($status) { 'occupied' => 'dot-red', 'filling' => 'dot-amber', default => 'dot-green' };
          ?>
            <div class="room-pip <?= $pip_cls ?>" title="<?= e($r['name']) ?>: <?= $r['cnt'] ?>/<?= $r['capacity'] ?>">
              <span class="dot <?= $dot_cls ?>"></span>
              <?= e($r['name']) ?>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="mt-16">
          <a href="availability.php" class="btn btn-outline btn-sm">View all rooms →</a>
        </div>
      </div>

      <div class="card">
        <p class="section-label">Quick actions</p>
        <div style="display:flex;flex-direction:column;gap:9px">
          <a href="availability.php" class="btn btn-primary" style="justify-content:space-between">
            Check room availability
            <svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M3 7h8M7 3l4 4-4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
          <a href="booking.php" class="btn btn-outline" style="justify-content:space-between">
            Book a room
            <svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M3 7h8M7 3l4 4-4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
          <a href="mybookings.php" class="btn btn-ghost" style="justify-content:space-between">
            View my bookings
            <svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M3 7h8M7 3l4 4-4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
          <a href="feedback.php" class="btn btn-ghost" style="justify-content:space-between">
            Submit feedback
            <svg width="14" height="14" viewBox="0 0 14 14" fill="none"><path d="M3 7h8M7 3l4 4-4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
        </div>
      </div>

    </div>

    <!-- Occupancy trend chart -->
    <div class="card animate-in animate-in-3">
      <div class="flex-between mb-16">
        <p class="section-label" style="margin:0">Today's occupancy trend</p>
        <span class="badge badge-teal">Live</span>
      </div>
      <div class="chart-container">
        <?php foreach ($trend as $hour => $count):
          $pct  = round(($count / $max_trend) * 100);
          $peak = ($count === max(array_values($trend)));
          $label = $hour < 12 ? $hour . 'am' : ($hour === 12 ? '12pm' : ($hour - 12) . 'pm');
        ?>
          <div class="chart-col">
            <div class="chart-bar <?= $peak ? 'peak' : '' ?>" style="height:<?= max($pct, 4) ?>%"></div>
            <span class="chart-label <?= $peak ? 'active' : '' ?>"><?= $label ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

  </div>
</main>
</body></html>
