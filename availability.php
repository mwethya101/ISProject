<?php
// availability.php — The Silent Room
require_once 'config.php';
require_auth();

$pdo = db();

// ── Filters from GET ──────────────────────────────────────────
$filter_date = $_GET['date']     ?? date('Y-m-d');
$filter_time = $_GET['time']     ?? '';
$filter_cap  = $_GET['capacity'] ?? '';
$filter_type = $_GET['type']     ?? '';

// Build query
$sql    = 'SELECT r.id, r.name, r.block, r.floor, r.room_type, r.capacity, r.facilities,
                  COALESCE(o.current_count, 0) AS current_count
             FROM rooms r
        LEFT JOIN occupancy o ON o.room_id = r.id
            WHERE r.is_active = 1';
$params = [];

if ($filter_cap) {
    [$cmin, $cmax] = match($filter_cap) {
        '1-10'  => [1,  10],
        '10-30' => [10, 30],
        '30+'   => [30, 9999],
        default => [0, 9999],
    };
    $sql .= ' AND r.capacity BETWEEN ? AND ?';
    $params[] = $cmin;
    $params[] = $cmax;
}
if ($filter_type) {
    $sql .= ' AND r.room_type = ?';
    $params[] = $filter_type;
}

// Exclude rooms already fully booked at the requested time
if ($filter_date && $filter_time) {
    [$t_start, $t_end] = array_map('trim', explode('–', $filter_time . '–')) + ['', ''];
    if ($t_start && $t_end) {
        $sql .= ' AND r.id NOT IN (
                    SELECT room_id FROM bookings
                     WHERE booking_date = ?
                       AND start_time  < ?
                       AND end_time    > ?
                       AND status IN ("confirmed","active")
                  )';
        $params[] = $filter_date;
        $params[] = $t_end   . ':00';
        $params[] = $t_start . ':00';
    }
}
$sql .= ' ORDER BY r.name';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rooms = $stmt->fetchAll();

// Count available/occupied for header badge
$avail_count = count(array_filter($rooms, fn($r) => occ_status($r['current_count'], $r['capacity']) !== 'occupied'));

html_head('Room Availability');
?>

<?php topbar('availability.php') ?>

<main>
  <div class="container page-content">
    <?php flash_html() ?>

    <!-- Header -->
    <div class="page-header animate-in">
      <div>
        <h2 class="page-title">Room Availability</h2>
        <p class="page-subtitle">Real-time occupancy &middot; IMT Building</p>
      </div>
      <span class="badge badge-teal"><span class="dot dot-green"></span><?= $avail_count ?> available</span>
    </div>

    <!-- Search form -->
    <div class="card mb-24 animate-in animate-in-1">
      <p class="section-label">Search &amp; filter rooms</p>
      <form method="GET" action="availability.php">
        <div class="form-row" style="flex-wrap:wrap">
          <div class="form-group">
            <label for="f-date">Date</label>
            <input id="f-date" name="date" type="date" class="input"
                   value="<?= e($filter_date) ?>">
          </div>
          <div class="form-group">
            <label for="f-time">Time slot</label>
            <select id="f-time" name="time" class="select">
              <option value="">Any time</option>
              <?php foreach (['08:00–09:00','09:00–10:00','10:00–11:00','11:00–12:00',
                              '12:00–13:00','13:00–14:00','14:00–15:00','15:00–16:00'] as $slot): ?>
                <option value="<?= e($slot) ?>" <?= $filter_time === $slot ? 'selected' : '' ?>>
                  <?= e($slot) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="f-cap">Capacity</label>
            <select id="f-cap" name="capacity" class="select">
              <option value="">Any</option>
              <option value="1-10"  <?= $filter_cap === '1-10'  ? 'selected' : '' ?>>1 – 10</option>
              <option value="10-30" <?= $filter_cap === '10-30' ? 'selected' : '' ?>>10 – 30</option>
              <option value="30+"   <?= $filter_cap === '30+'   ? 'selected' : '' ?>>30+</option>
            </select>
          </div>
          <div class="form-group">
            <label for="f-type">Room type</label>
            <select id="f-type" name="type" class="select">
              <option value="">All types</option>
              <?php foreach (['silent_study' => 'Silent study','group_study' => 'Group study',
                              'computer_lab' => 'Computer lab','seminar' => 'Seminar'] as $v => $l): ?>
                <option value="<?= $v ?>" <?= $filter_type === $v ? 'selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div style="display:flex;align-items:flex-end;margin-bottom:16px">
            <button type="submit" class="btn btn-primary">Search</button>
          </div>
        </div>
      </form>
    </div>

    <!-- Results -->
    <?php if (empty($rooms)): ?>
      <div class="alert alert-warning animate-in">
        <span class="alert-icon">⚑</span>
        <span>No rooms match your search. Try adjusting the filters.</span>
      </div>
    <?php else: ?>
    <div class="grid-2 animate-in animate-in-2">
      <?php foreach ($rooms as $r):
        $status   = occ_status($r['current_count'], $r['capacity']);
        $pct      = $r['capacity'] > 0 ? round(($r['current_count'] / $r['capacity']) * 100) : 0;
        $bar_cls  = match($status) { 'occupied' => 'occ-fill-danger', 'filling' => 'occ-fill-amber', default => 'occ-fill-teal' };
        $tags     = array_filter(array_map('trim', explode(',', $r['facilities'] ?? '')));
        $type_lbl = ['silent_study'=>'Silent study','group_study'=>'Group study',
                     'computer_lab'=>'Computer lab','seminar'=>'Seminar'][$r['room_type']] ?? $r['room_type'];
      ?>
        <div class="room-card <?= $status ?>">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px">
            <div>
              <div class="room-card-name"><?= e($r['name']) ?></div>
              <div class="room-card-meta">
                Capacity: <?= $r['capacity'] ?>
                &nbsp;&middot;&nbsp;<?= e($r['floor'] ?? '') ?>
                &nbsp;&middot;&nbsp;<?= e($type_lbl) ?>
              </div>
            </div>
            <?= occ_badge($status) ?>
          </div>
          <div class="divider"></div>
          <p style="font-size:12px;color:var(--text-secondary);margin-bottom:6px">Current occupancy</p>
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
            <div class="occ-wrap">
              <div class="occ-fill <?= $bar_cls ?>" style="width:<?= $pct ?>%"></div>
            </div>
            <span style="font-size:13px;font-weight:600;color:var(--<?= $status === 'occupied' ? 'danger' : ($status === 'filling' ? 'amber' : 'teal') ?>);min-width:50px;text-align:right">
              <?= $r['current_count'] ?> / <?= $r['capacity'] ?>
            </span>
          </div>

          <?php if (!empty($tags)): ?>
          <div class="facility-tags" style="margin-bottom:14px">
            <?php foreach (array_slice($tags, 0, 5) as $tag): ?>
              <span class="facility-tag"><?= e($tag) ?></span>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>

          <?php if ($status !== 'occupied'): ?>
            <a href="booking.php?room_id=<?= $r['id'] ?>&date=<?= urlencode($filter_date) ?>&time=<?= urlencode($filter_time) ?>"
               class="btn <?= $status === 'filling' ? 'btn-outline' : 'btn-primary' ?> btn-full">
              Book this room →
            </a>
          <?php else: ?>
            <button class="btn btn-ghost btn-full" disabled>Fully occupied</button>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

  </div>
</main>
</body></html>
