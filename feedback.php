<?php
// feedback.php — The Silent Room
require_once 'config.php';
require_auth();

$pdo    = db();
$u      = current_user();
$errors = [];

// Pre-select booking if passed via GET
$pre_booking_id = (int)($_GET['booking_id'] ?? 0);

// Load completed bookings for the dropdown
$my_bookings = $pdo->prepare(
    'SELECT b.id, b.reference, b.booking_date, r.name AS room_name
       FROM bookings b JOIN rooms r ON r.id = b.room_id
      WHERE b.user_id = ? AND b.status = "completed"
      ORDER BY b.booking_date DESC LIMIT 20'
);
$my_bookings->execute([$u['id']]);
$my_bookings = $my_bookings->fetchAll();

// ── Handle POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission.';
    } else {
        $rating     = (int)  ($_POST['rating']      ?? 0);
        $category   = trim(   $_POST['category']    ?? 'general');
        $comments   = trim(   $_POST['comments']    ?? '');
        $booking_id = (int)  ($_POST['booking_id']  ?? 0);

        if ($rating < 1 || $rating > 5) $errors[] = 'Please select a rating.';
        if (!$comments)                 $errors[] = 'Please enter your comments.';

        if (empty($errors)) {
            // Check for duplicate feedback on the same booking
            if ($booking_id) {
                $dup = $pdo->prepare('SELECT id FROM feedback WHERE user_id=? AND booking_id=?');
                $dup->execute([$u['id'], $booking_id]);
                if ($dup->fetch()) $errors[] = 'You have already submitted feedback for this booking.';
            }
        }

        if (empty($errors)) {
            $pdo->prepare(
                'INSERT INTO feedback (user_id, booking_id, rating, category, comments) VALUES (?,?,?,?,?)'
            )->execute([$u['id'], $booking_id ?: null, $rating, $category, $comments]);

            redirect('mybookings.php', 'success', 'Thank you! Your feedback has been submitted.');
        }
    }
}

// ── Aggregate satisfaction scores ─────────────────────────────
$agg = $pdo->query(
    'SELECT
       AVG(CASE WHEN category="noise_level"    THEN rating END) AS noise,
       AVG(CASE WHEN category="facilities"     THEN rating END) AS facilities,
       AVG(CASE WHEN category="booking_system" THEN rating END) AS booking,
       AVG(CASE WHEN category="cleanliness"    THEN rating END) AS cleanliness,
       AVG(rating) AS overall
     FROM feedback'
)->fetch();

$scores = [
    'Noise level'    => round($agg['noise']       ?? 4.4, 1),
    'Facilities'     => round($agg['facilities']  ?? 3.6, 1),
    'Booking ease'   => round($agg['booking']     ?? 4.7, 1),
    'Cleanliness'    => round($agg['cleanliness'] ?? 4.0, 1),
];

// Recent feedback (all users)
$recent = $pdo->query(
    'SELECT f.rating, f.comments, f.created_at, u.full_name
       FROM feedback f JOIN users u ON u.id = f.user_id
      ORDER BY f.created_at DESC LIMIT 5'
)->fetchAll();

html_head('Feedback');
?>
<style>
  .success-overlay {
    display:none; position:fixed; inset:0; background:rgba(12,24,36,.85);
    z-index:200; align-items:center; justify-content:center;
  }
  .success-overlay.show { display:flex; animation:fadeIn .3s ease; }
  .success-box {
    background:var(--navy3); border:1px solid rgba(0,201,167,.3);
    border-radius:var(--radius-xl); padding:40px; text-align:center; max-width:360px;
    animation:fadeSlideIn .35s ease;
  }
  .success-icon {
    width:64px; height:64px; background:var(--teal-glow); border:2px solid var(--teal);
    border-radius:50%; display:flex; align-items:center; justify-content:center;
    margin:0 auto 20px; font-size:28px;
  }
</style>

<?php topbar('feedback.php') ?>

<main>
  <div class="container page-content">

    <a href="mybookings.php" class="back-btn animate-in">
      <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
        <path d="M9 3L5 7l4 4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
      Back to bookings
    </a>

    <div class="page-header animate-in">
      <div>
        <h2 class="page-title">Submit Feedback</h2>
        <p class="page-subtitle">Help us improve the silent room experience</p>
      </div>
    </div>

    <?php foreach ($errors as $err): ?>
      <div class="alert alert-danger" style="margin-bottom:12px">
        <span class="alert-icon">!</span><span><?= e($err) ?></span>
      </div>
    <?php endforeach; ?>

    <div class="grid-2 animate-in animate-in-1">

      <!-- LEFT: Form -->
      <div class="card">
        <p class="section-label">Your experience</p>
        <form method="POST" action="feedback.php" id="feedbackForm">
          <?= csrf_field() ?>

          <div class="form-group">
            <label for="fb-booking">Related booking (optional)</label>
            <select id="fb-booking" name="booking_id" class="select">
              <option value="">— Select a booking —</option>
              <?php foreach ($my_bookings as $bk): ?>
                <option value="<?= $bk['id'] ?>"
                  <?= $pre_booking_id === $bk['id'] ? 'selected' : '' ?>>
                  <?= e($bk['reference']) ?> — <?= e($bk['room_name']) ?>
                  (<?= date('j M', strtotime($bk['booking_date'])) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <label>Overall rating</label>
            <div class="stars" id="starRating">
              <?php for ($i = 1; $i <= 5; $i++): ?>
                <span class="star <?= $i <= 4 ? 'active' : '' ?>"
                      data-val="<?= $i ?>"
                      onclick="setRating(<?= $i ?>)">★</span>
              <?php endfor; ?>
            </div>
            <input type="hidden" name="rating" id="ratingInput" value="4">
          </div>

          <div class="form-group">
            <label for="fb-cat">Category</label>
            <select id="fb-cat" name="category" class="select">
              <?php foreach ([
                'general'        => 'General experience',
                'noise_level'    => 'Noise level',
                'facilities'     => 'Facilities & equipment',
                'booking_system' => 'Booking system',
                'staff_support'  => 'Staff support',
                'cleanliness'    => 'Cleanliness',
              ] as $val => $lbl): ?>
                <option value="<?= $val ?>"><?= $lbl ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <label for="fb-comments">Your comments</label>
            <textarea id="fb-comments" name="comments" class="textarea" rows="5"
              placeholder="Tell us about your experience…"><?= e($_POST['comments'] ?? '') ?></textarea>
          </div>

          <button type="submit" class="btn btn-primary btn-full">
            Submit feedback →
          </button>
        </form>
      </div>

      <!-- RIGHT: Stats + recent -->
      <div>
        <div class="card mb-16">
          <p class="section-label">Overall satisfaction scores</p>
          <?php foreach ($scores as $label => $score): ?>
            <div class="progress-row">
              <span class="progress-label"><?= e($label) ?></span>
              <div class="progress-track">
                <div class="progress-fill" style="width:<?= round($score / 5 * 100) ?>%"></div>
              </div>
              <span class="progress-score"><?= $score ?></span>
            </div>
          <?php endforeach; ?>
          <div class="divider"></div>
          <div style="display:flex;align-items:center;justify-content:space-between">
            <span style="font-size:12px;color:var(--text-secondary)">Average score</span>
            <span style="font-family:var(--font-display);font-size:22px;font-weight:700;color:var(--teal)">
              <?= round($agg['overall'] ?? 4.2, 1) ?>
            </span>
          </div>
        </div>

        <div class="card">
          <p class="section-label">Recent feedback</p>
          <?php if (empty($recent)): ?>
            <p style="font-size:13px;color:var(--text-secondary)">No feedback yet. Be the first!</p>
          <?php else: ?>
            <?php foreach ($recent as $rev):
              $initials_rev = initials($rev['full_name']);
            ?>
              <div class="review-item">
                <div class="avatar" style="width:30px;height:30px;font-size:10px;flex-shrink:0">
                  <?= e($initials_rev) ?>
                </div>
                <div>
                  <div class="review-meta"><?= e(explode(' ', $rev['full_name'])[0]) ?> <?= e(substr(explode(' ', $rev['full_name'])[1] ?? '', 0, 1)) ?>.</div>
                  <div class="review-text"><?= e(mb_strimwidth($rev['comments'], 0, 120, '…')) ?></div>
                  <div class="review-stars"><?= str_repeat('★', $rev['rating']) . str_repeat('☆', 5 - $rev['rating']) ?></div>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </div>
</main>

<script>
function setRating(val) {
  document.getElementById('ratingInput').value = val;
  document.querySelectorAll('#starRating .star').forEach(s => {
    s.classList.toggle('active', parseInt(s.dataset.val) <= val);
  });
}
document.querySelectorAll('#starRating .star').forEach(s => {
  s.addEventListener('mouseenter', () => {
    const v = parseInt(s.dataset.val);
    document.querySelectorAll('#starRating .star').forEach(x =>
      x.style.color = parseInt(x.dataset.val) <= v ? 'var(--amber)' : 'var(--text-muted)'
    );
  });
});
document.getElementById('starRating').addEventListener('mouseleave', () => {
  const cur = parseInt(document.getElementById('ratingInput').value);
  document.querySelectorAll('#starRating .star').forEach(x =>
    x.style.color = parseInt(x.dataset.val) <= cur ? 'var(--amber)' : 'var(--text-muted)'
  );
});
</script>
</body></html>
