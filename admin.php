<?php
// admin.php — The Silent Room (Admin Dashboard)
require_once 'config.php';
require_role('admin');

$pdo = db();

// ── Room occupancy summary ────────────────────────────────────
$rooms = $pdo->query(
    'SELECT r.id, r.name, r.block, r.floor, r.room_type, r.capacity,
            COALESCE(o.current_count,0) AS current_count
       FROM rooms r LEFT JOIN occupancy o ON o.room_id = r.id
      WHERE r.is_active = 1 ORDER BY r.name'
)->fetchAll();

$total_rooms = count($rooms);
$available   = 0; $occupied = 0;
foreach ($rooms as $r) {
    $s = occ_status($r['current_count'], $r['capacity']);
    if ($s === 'occupied') $occupied++; else $available++;
}

$today_util_row = $pdo->query(
    'SELECT COUNT(*) AS cnt FROM bookings
      WHERE booking_date = CURDATE() AND status IN ("confirmed","active","completed")'
)->fetch();
$total_slots = $total_rooms * 10; // 10 hour slots per room
$util_pct = $total_slots > 0 ? round(($today_util_row['cnt'] / $total_slots) * 100) : 0;

// ── Weekly stats ──────────────────────────────────────────────
$week_start = date('Y-m-d', strtotime('monday this week'));
$week_end   = date('Y-m-d', strtotime('sunday this week'));

$week = $pdo->prepare(
    'SELECT
       COUNT(*)  AS total,
       SUM(CASE WHEN status IN ("active","completed") THEN 1 ELSE 0 END) AS checkins,
       SUM(CASE WHEN status = "no_show"              THEN 1 ELSE 0 END) AS noshows,
       COUNT(DISTINCT user_id)                                            AS unique_users
     FROM bookings
     WHERE booking_date BETWEEN ? AND ?'
);
$week->execute([$week_start, $week_end]);
$week = $week->fetch();

$user_count = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn();

// ── Alerts ────────────────────────────────────────────────────
$alerts = [];
foreach ($rooms as $r) {
    $pct = $r['capacity'] > 0 ? ($r['current_count'] / $r['capacity']) * 100 : 0;
    if ($pct >= 90) {
        $alerts[] = ['danger', "{$r['name']} is at " . round($pct) . "% capacity — consider restricting new bookings."];
    }
}
$underused = array_filter($rooms, fn($r) => $r['current_count'] <= 1);
foreach ($underused as $r) {
    $alerts[] = ['warning', "{$r['name']} is underutilised (occupancy: {$r['current_count']}). Consider promoting availability."];
}

// Weekly report ready?
$report_exists = $pdo->prepare('SELECT id FROM reports WHERE week_start = ? LIMIT 1');
$report_exists->execute([$week_start]);
if ($report_exists->fetch()) {
    $alerts[] = ['success', 'Weekly utilisation report is ready for download.'];
}

// Auto-cancelled no-shows today
$noshows_today = (int)$pdo->query(
    'SELECT COUNT(*) FROM bookings
      WHERE booking_date = CURDATE() AND status = "no_show"'
)->fetchColumn();
if ($noshows_today > 0) {
    $alerts[] = ['success', "{$noshows_today} no-show bookings auto-cancelled today, freeing space for active users."];
}

// ── Handle quick actions ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf($_POST['csrf_token'] ?? '')) {
    if ($_POST['action'] === 'generate_report') {
        // Upsert weekly report
        $rd = json_encode(['rooms' => $rooms, 'week' => $week]);
        $pdo->prepare(
            'INSERT INTO reports (report_type, week_start, week_end, total_bookings, total_checkins, total_noshows, avg_utilisation, report_data)
             VALUES ("weekly",?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               total_bookings=VALUES(total_bookings), total_checkins=VALUES(total_checkins),
               total_noshows=VALUES(total_noshows),   avg_utilisation=VALUES(avg_utilisation),
               report_data=VALUES(report_data),        generated_at=NOW()'
        )->execute([$week_start, $week_end, $week['total'], $week['checkins'],
                    $week['noshows'], $util_pct, $rd]);
        redirect('admin.php', 'success', 'Weekly report generated successfully.');
    }
}

$type_lbl = ['silent_study'=>'Silent study','group_study'=>'Group study',
             'computer_lab'=>'Computer lab','seminar'=>'Seminar'];

html_head('Admin Dashboard');
?>

<?php topbar('admin.php', true) ?>

<main>
  <div class="container page-content">

    <?php flash_html() ?>

    <!-- Header -->
    <div class="page-header animate-in">
      <div>
        <h2 class="page-title">Admin Dashboard</h2>
        <p class="page-subtitle">Institute of Management &amp; Technology &nbsp;&middot;&nbsp; Week of <?= date('j M', strtotime($week_start)) ?></p>
      </div>
      <div class="page-actions">
        <form method="POST" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="generate_report">
          <button type="submit" class="btn btn-ghost">Export report</button>
        </form>
        <a href="admin_rooms.php" class="btn btn-primary" style="background:var(--amber);color:#1a0a00">
          Manage rooms
        </a>
      </div>
    </div>

    <!-- Top stats -->
    <div class="grid-4 mb-24 animate-in animate-in-1">
      <div class="stat-card">
        <div class="stat-value" style="color:var(--text-primary)"><?= $total_rooms ?></div>
        <div class="stat-label">Total rooms</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--teal)"><?= $available ?></div>
        <div class="stat-label">Available now</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--danger)"><?= $occupied ?></div>
        <div class="stat-label">Occupied now</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--amber)"><?= $util_pct ?>%</div>
        <div class="stat-label">Today's utilisation</div>
      </div>
    </div>

    <!-- Second row -->
    <div class="grid-4 mb-24 animate-in animate-in-1">
      <div class="stat-card">
        <div class="stat-value"><?= (int)$week['total'] ?></div>
        <div class="stat-label">Bookings this week</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--teal)">
          <?= $week['total'] > 0 ? round(($week['checkins'] / $week['total']) * 100) : 0 ?>%
        </div>
        <div class="stat-label">Check-in rate</div>
      </div>
      <div class="stat-card">
        <div class="stat-value" style="color:var(--danger)"><?= (int)$week['noshows'] ?></div>
        <div class="stat-label">No-shows this week</div>
      </div>
      <div class="stat-card">
        <div class="stat-value"><?= $user_count ?></div>
        <div class="stat-label">Registered users</div>
      </div>
    </div>

    <!-- Occupancy table + Quick actions -->
    <div class="grid-2 mb-24 animate-in animate-in-2">

      <div class="card">
        <p class="section-label">Room occupancy summary</p>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr><th>Room</th><th>Cap.</th><th>Now</th><th>Utilisation</th><th>Status</th></tr>
            </thead>
            <tbody>
              <?php foreach ($rooms as $r):
                $pct    = $r['capacity'] > 0 ? round(($r['current_count'] / $r['capacity']) * 100) : 0;
                $status = occ_status($r['current_count'], $r['capacity']);
                $bar_c  = match($status) { 'occupied' => 'occ-fill-danger', 'filling' => 'occ-fill-amber', default => 'occ-fill-teal' };
                $txt_c  = match($status) { 'occupied' => 'var(--danger)', 'filling' => 'var(--amber)', default => 'var(--teal)' };
              ?>
                <tr>
                  <td><strong><?= e($r['name']) ?></strong></td>
                  <td style="color:var(--text-secondary)"><?= $r['capacity'] ?></td>
                  <td style="color:<?= $txt_c ?>"><?= $r['current_count'] ?></td>
                  <td>
                    <div style="display:flex;align-items:center;gap:7px">
                      <div class="occ-wrap" style="width:70px">
                        <div class="occ-fill <?= $bar_c ?>" style="width:<?= $pct ?>%"></div>
                      </div>
                      <span style="font-size:11px;color:<?= $txt_c ?>"><?= $pct ?>%</span>
                    </div>
                  </td>
                  <td><?= occ_badge($status) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <p class="section-label">Admin actions</p>
        <div style="display:flex;flex-direction:column;gap:8px">
          <a href="admin_rooms.php" class="btn btn-primary" style="background:var(--amber);color:#1a0a00;justify-content:space-between">
            Manage rooms →
          </a>
          <a href="admin_bookings.php" class="btn btn-outline" style="border-color:var(--amber);color:var(--amber);justify-content:space-between">
            View all bookings →
          </a>
          <form method="POST" style="display:contents">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="generate_report">
            <button type="submit" class="btn btn-ghost" style="justify-content:space-between">
              Generate weekly report →
            </button>
          </form>
          <a href="admin_users.php" class="btn btn-ghost" style="justify-content:space-between">
            User management →
          </a>
          <a href="admin_feedback.php" class="btn btn-ghost" style="justify-content:space-between">
            Review feedback →
          </a>
        </div>
      </div>

    </div>

    <!-- Chart + Alerts -->
    <div class="grid-2 animate-in animate-in-3">

      <div class="card">
        <p class="section-label">Utilisation by room</p>
        <div class="chart-container" style="height:110px">
          <?php
            $max_occ = max(array_column($rooms, 'current_count')) ?: 1;
            foreach ($rooms as $r):
              $pct_bar = round(($r['current_count'] / max($r['capacity'], 1)) * 100);
              $h_px    = max(round(($r['current_count'] / $max_occ) * 100), 4);
              $status  = occ_status($r['current_count'], $r['capacity']);
              $bar_cls = match($status) { 'occupied' => 'danger-bar', 'filling' => 'amber-bar', default => '' };
          ?>
            <div class="chart-col">
              <div class="chart-bar <?= $bar_cls ?>" style="height:<?= $h_px ?>%"
                   title="<?= e($r['name']) ?>: <?= $r['current_count'] ?>/<?= $r['capacity'] ?>"></div>
              <span class="chart-label" style="font-size:9px;white-space:nowrap;overflow:hidden;max-width:50px;text-overflow:ellipsis">
                <?= e($r['name']) ?>
              </span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card">
        <p class="section-label">System alerts</p>
        <div style="display:flex;flex-direction:column;gap:8px">
          <?php if (empty($alerts)): ?>
            <div class="alert alert-success">
              <span class="alert-icon">✓</span>
              <span>All systems operating normally. No alerts at this time.</span>
            </div>
          <?php else: ?>
            <?php foreach ($alerts as [$type, $msg]): ?>
              <div class="alert alert-<?= $type ?>">
                <span class="alert-icon"><?= match($type) { 'success'=>'✓', 'warning'=>'⚑', default=>'!' } ?></span>
                <span><?= e($msg) ?></span>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

    </div>

  </div>
</main>
</body></html>
