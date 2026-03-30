<?php
// booking.php — The Silent Room
require_once 'config.php';
require_auth();

$pdo  = db();
$u    = current_user();
$errors = [];

// ── Load selected room ────────────────────────────────────────
$room_id = (int)($_GET['room_id'] ?? $_POST['room_id'] ?? 0);
if (!$room_id) redirect('availability.php', 'warning', 'Please select a room first.');

$room = $pdo->prepare(
    'SELECT r.*, COALESCE(o.current_count,0) AS current_count
       FROM rooms r LEFT JOIN occupancy o ON o.room_id = r.id
      WHERE r.id = ? AND r.is_active = 1'
);
$room->execute([$room_id]);
$room = $room->fetch();
if (!$room) redirect('availability.php', 'warning', 'Room not found.');

$status = occ_status($room['current_count'], $room['capacity']);

// Pre-fill from GET
$sel_date = $_GET['date'] ?? $_POST['booking_date'] ?? date('Y-m-d');
$sel_time = $_GET['time'] ?? '';

// ── Existing bookings for the timeline ───────────────────────
$taken_slots = $pdo->prepare(
    'SELECT start_time, end_time FROM bookings
      WHERE room_id = ? AND booking_date = ? AND status IN ("confirmed","active")'
);
$taken_slots->execute([$room_id, $sel_date]);
$booked_ranges = $taken_slots->fetchAll();

$hours = range(7, 17);

function slot_taken(int $h, array $ranges): bool {
    $t = sprintf('%02d:00:00', $h);
    $t2 = sprintf('%02d:00:00', $h + 1);
    foreach ($ranges as $r) {
        if ($r['start_time'] < $t2 && $r['end_time'] > $t) return true;
    }
    return false;
}

// ── Handle POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission.';
    } else {
        $book_date  = trim($_POST['booking_date'] ?? '');
        $start_time = trim($_POST['start_time']   ?? '');
        $end_time   = trim($_POST['end_time']      ?? '');
        $purpose    = trim($_POST['purpose']       ?? 'independent_study');
        $notes      = trim($_POST['notes']         ?? '');

        if (!$book_date || !$start_time || !$end_time) {
            $errors[] = 'Please fill in all required fields.';
        } elseif ($start_time >= $end_time) {
            $errors[] = 'End time must be after start time.';
        } elseif ($book_date < date('Y-m-d')) {
            $errors[] = 'Cannot book a room in the past.';
        } else {
            // Check for overlap
            $overlap = $pdo->prepare(
                'SELECT id FROM bookings
                  WHERE room_id = ? AND booking_date = ?
                    AND start_time < ? AND end_time > ?
                    AND status IN ("confirmed","active")'
            );
            $overlap->execute([$room_id, $book_date, $end_time . ':00', $start_time . ':00']);
            if ($overlap->fetch()) {
                $errors[] = 'This time slot is already booked. Please choose a different time.';
            } else {
                // Insert booking
                do {
                    $ref = generate_ref();
                    $dup = $pdo->prepare('SELECT id FROM bookings WHERE reference = ?');
                    $dup->execute([$ref]);
                } while ($dup->fetch());

                $ins = $pdo->prepare(
                    'INSERT INTO bookings
                       (reference, user_id, room_id, booking_date, start_time, end_time, purpose, notes, status)
                     VALUES (?,?,?,?,?,?,?,?,"confirmed")'
                );
                $ins->execute([$ref, $u['id'], $room_id, $book_date,
                               $start_time . ':00', $end_time . ':00', $purpose, $notes]);

                // Notification
                $pdo->prepare(
                    'INSERT INTO notifications (user_id, type, message) VALUES (?,?,?)'
                )->execute([$u['id'], 'booking_confirmed',
                    "Your booking for {$room['name']} on {$book_date} ({$start_time}–{$end_time}) is confirmed. Ref: {$ref}"]);

                redirect('mybookings.php', 'success', "Booking confirmed! Reference: {$ref}");
            }
        }
    }
}

$type_lbl = ['silent_study'=>'Silent study','group_study'=>'Group study',
             'computer_lab'=>'Computer lab','seminar'=>'Seminar'][$room['room_type']] ?? $room['room_type'];
$tags = array_filter(array_map('trim', explode(',', $room['facilities'] ?? '')));

html_head('Book a Room');
?>

<?php topbar('booking.php') ?>

<main>
  <div class="container page-content">

    <a href="availability.php" class="back-btn animate-in">
      <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
        <path d="M9 3L5 7l4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
      Back to availability
    </a>

    <div class="page-header animate-in">
      <div>
        <h2 class="page-title">Book <?= e($room['name']) ?></h2>
        <p class="page-subtitle">
          <?= e($room['floor'] ?? '') ?> &nbsp;&middot;&nbsp;
          Capacity <?= $room['capacity'] ?> &nbsp;&middot;&nbsp;
          <?= e($type_lbl) ?>
        </p>
      </div>
      <?= occ_badge($status) ?>
    </div>

    <?php foreach ($errors as $err): ?>
      <div class="alert alert-danger" style="margin-bottom:12px">
        <span class="alert-icon">!</span><span><?= e($err) ?></span>
      </div>
    <?php endforeach; ?>

    <div class="grid-2 animate-in animate-in-1">

      <!-- LEFT: Form -->
      <div>
        <div class="card mb-16">
          <p class="section-label">Booking details</p>
          <form method="POST" action="booking.php?room_id=<?= $room_id ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="room_id" value="<?= $room_id ?>">

            <div class="form-group">
              <label for="b-date">Date</label>
              <input id="b-date" name="booking_date" type="date" class="input"
                     value="<?= e($_POST['booking_date'] ?? $sel_date) ?>"
                     min="<?= date('Y-m-d') ?>" required
                     onchange="this.form.submit()">
            </div>
            <div class="form-row">
              <div class="form-group">
                <label for="b-start">Start time</label>
                <select id="b-start" name="start_time" class="select" required>
                  <?php for ($h = 7; $h <= 16; $h++):
                    $v = sprintf('%02d:00', $h);
                  ?>
                    <option value="<?= $v ?>" <?= ($_POST['start_time'] ?? '11:00') === $v ? 'selected' : '' ?>>
                      <?= $v ?>
                    </option>
                  <?php endfor; ?>
                </select>
              </div>
              <div class="form-group">
                <label for="b-end">End time</label>
                <select id="b-end" name="end_time" class="select" required>
                  <?php for ($h = 8; $h <= 17; $h++):
                    $v = sprintf('%02d:00', $h);
                  ?>
                    <option value="<?= $v ?>" <?= ($_POST['end_time'] ?? '14:00') === $v ? 'selected' : '' ?>>
                      <?= $v ?>
                    </option>
                  <?php endfor; ?>
                </select>
              </div>
            </div>
            <div class="form-group">
              <label for="b-purpose">Purpose</label>
              <select id="b-purpose" name="purpose" class="select">
                <?php foreach ([
                  'independent_study' => 'Independent study',
                  'online_class'      => 'Online class / lecture',
                  'research'          => 'Research',
                  'group_project'     => 'Group project',
                  'exam_prep'         => 'Exam preparation',
                  'other'             => 'Other',
                ] as $val => $lbl): ?>
                  <option value="<?= $val ?>" <?= ($_POST['purpose'] ?? '') === $val ? 'selected' : '' ?>>
                    <?= $lbl ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label for="b-notes">Notes (optional)</label>
              <textarea id="b-notes" name="notes" class="textarea" rows="2"
                        placeholder="e.g. projector access, wheelchair access…"><?= e($_POST['notes'] ?? '') ?></textarea>
            </div>
            <div class="alert alert-success mb-16">
              <span class="alert-icon">✓</span>
              <span>This room is available. A confirmation will be emailed to you.</span>
            </div>
            <button type="submit" class="btn btn-primary btn-full btn-lg">
              Confirm booking →
            </button>
          </form>
          <a href="availability.php" class="btn btn-ghost btn-full mt-8">Cancel</a>
        </div>
      </div>

      <!-- RIGHT: Timeline + summary + facilities -->
      <div>
        <div class="card mb-16">
          <p class="section-label">Availability today &mdash; <?= e(date('j M Y', strtotime($sel_date))) ?></p>
          <div style="display:flex;font-size:9px;color:var(--text-muted);margin-bottom:4px">
            <?php foreach ($hours as $h): ?>
              <div style="flex:1;text-align:center"><?= $h ?></div>
            <?php endforeach; ?>
          </div>
          <div class="time-slots">
            <?php foreach ($hours as $h):
              $taken = slot_taken($h, $booked_ranges);
              $cls   = $taken ? 'taken' : 'free';
            ?>
              <div class="time-slot <?= $cls ?>"><?= $h ?></div>
            <?php endforeach; ?>
          </div>
          <div style="display:flex;gap:16px;margin-top:10px;font-size:11px">
            <div style="display:flex;align-items:center;gap:5px;color:var(--text-secondary)">
              <div style="width:10px;height:10px;background:rgba(0,201,167,0.12);border-radius:2px;border:1px solid rgba(0,201,167,.3)"></div>Free
            </div>
            <div style="display:flex;align-items:center;gap:5px;color:var(--text-secondary)">
              <div style="width:10px;height:10px;background:rgba(239,68,68,0.12);border-radius:2px;border:1px solid rgba(239,68,68,.3)"></div>Booked
            </div>
          </div>
        </div>

        <div class="card mb-16">
          <p class="section-label">Booking summary</p>
          <?php
            $sum = [
              'Room'               => $room['name'] . ' (' . $room['block'] . ')',
              'Floor'              => $room['floor'] ?? '—',
              'Date'               => date('l, j F Y', strtotime($sel_date)),
              'Current occupancy'  => $room['current_count'] . ' / ' . $room['capacity'] . ' people',
            ];
          ?>
          <?php foreach ($sum as $k => $v): ?>
            <div style="display:flex;justify-content:space-between;font-size:13px;padding:8px 0;border-bottom:1px solid var(--border)">
              <span style="color:var(--text-secondary)"><?= e($k) ?></span>
              <span style="font-weight:500"><?= e($v) ?></span>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if (!empty($tags)): ?>
        <div class="card">
          <p class="section-label">Room facilities</p>
          <div class="facility-tags">
            <?php foreach ($tags as $tag): ?>
              <span class="facility-tag"><?= e($tag) ?></span>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>

    </div>
  </div>
</main>
</body></html>
