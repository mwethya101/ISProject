<?php
// login.php — The Silent Room
require_once 'config.php';

// Already logged in → redirect
if (!empty($_SESSION['user_id'])) {
    $role = $_SESSION['user_role'] ?? 'student';
    redirect($role === 'admin' ? 'admin.php' : 'dashboard.php');
}

$error = '';

// ── Handle POST login ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request. Please try again.';
    } else {
        $email    = trim($_POST['email']    ?? '');
        $password =      $_POST['password'] ?? '';
        $role_sel =      $_POST['role']     ?? 'student';

        if (!$email || !$password) {
            $error = 'Please enter your email and password.';
        } else {
            $stmt = db()->prepare(
                'SELECT id, full_name, email, password_hash, role, is_active
                   FROM users
                  WHERE email = ? AND role = ?
                  LIMIT 1'
            );
            $stmt->execute([$email, $role_sel]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                $error = 'Incorrect email or password.';
            } elseif (!$user['is_active']) {
                $error = 'Your account has been deactivated. Contact the administrator.';
            } else {
                // Regenerate session to prevent fixation
                session_regenerate_id(true);
                $_SESSION['user_id']    = $user['id'];
                $_SESSION['user_name']  = $user['full_name'];
                $_SESSION['user_email'] = $user['email'];
                $_SESSION['user_role']  = $user['role'];

                $dest = ($user['role'] === 'admin') ? 'admin.php' : 'dashboard.php';
                redirect($dest, 'success', 'Welcome back, ' . explode(' ', $user['full_name'])[0] . '!');
            }
        }
    }
}

// ── Fetch live room stats for the login page strip ─────────────
$stats = ['total' => 0, 'available' => 0, 'occupied' => 0];
try {
    $row = db()->query(
        'SELECT COUNT(*) AS total,
                SUM(CASE WHEN (o.current_count / r.capacity) < 0.9 THEN 1 ELSE 0 END) AS avail
           FROM rooms r
      LEFT JOIN occupancy o ON o.room_id = r.id
          WHERE r.is_active = 1'
    )->fetch();
    $stats['total']     = (int)($row['total'] ?? 0);
    $stats['available'] = (int)($row['avail'] ?? 0);
    $stats['occupied']  = $stats['total'] - $stats['available'];
} catch (PDOException $e) {
    // Non-fatal — just show zeros
}

html_head('Sign In');
?>
<style>
  body { display:flex; align-items:center; justify-content:center; min-height:100vh; padding:24px; }
  body::after {
    content:''; position:fixed; top:-200px; left:50%; transform:translateX(-50%);
    width:600px; height:600px;
    background:radial-gradient(ellipse, rgba(0,201,167,0.08) 0%, transparent 70%);
    pointer-events:none; z-index:0;
  }
  .login-wrapper { width:100%; max-width:420px; position:relative; z-index:1; animation:fadeSlideIn .45s ease; }
  .login-card {
    background:rgba(255,255,255,.04); border:1px solid rgba(255,255,255,.09);
    border-radius:20px; padding:36px; box-shadow:0 24px 80px rgba(0,0,0,.5);
  }
  .login-top { text-align:center; margin-bottom:28px; }
  .login-icon {
    width:56px; height:56px; background:var(--teal-soft);
    border:1px solid rgba(0,201,167,.3); border-radius:16px;
    display:flex; align-items:center; justify-content:center; margin:0 auto 14px;
  }
  .role-tabs {
    display:flex; background:rgba(255,255,255,.04); border:1px solid var(--border);
    border-radius:var(--radius); padding:3px; margin-bottom:20px; gap:3px;
  }
  .role-tab {
    flex:1; padding:7px; border:none; background:transparent; border-radius:7px;
    font-size:12px; font-weight:500; font-family:var(--font-body);
    color:var(--text-secondary); cursor:pointer; transition:all .18s;
  }
  .role-tab.active { background:var(--teal-glow); color:var(--teal); border:1px solid rgba(0,201,167,.25); }
  .stat-strip { display:flex; gap:2px; margin-top:20px; }
  .stat-strip-item {
    flex:1; background:rgba(255,255,255,.03); border:1px solid var(--border);
    border-radius:var(--radius-sm); padding:10px 8px; text-align:center;
  }
  .stat-strip-val { font-family:var(--font-display); font-size:18px; font-weight:700; color:var(--teal); }
  .stat-strip-lbl { font-size:10px; color:var(--text-muted); margin-top:2px; }
</style>

<div class="login-wrapper">
  <div class="login-card">

    <div class="login-top">
      <div class="login-icon">
        <svg viewBox="0 0 26 26" width="26" fill="none">
          <rect x="2" y="2" width="22" height="22" rx="6" stroke="#00C9A7" stroke-width="1.5"/>
          <path d="M8 13h10M13 8v10" stroke="#00C9A7" stroke-width="1.5" stroke-linecap="round"/>
        </svg>
      </div>
      <h2 style="font-size:22px;letter-spacing:-.03em;margin-bottom:4px">The Silent Room</h2>
      <p style="font-size:13px;color:var(--text-secondary)">Strathmore University &middot; IMT</p>
    </div>

    <div class="live-pill" style="margin:0 auto 18px;display:table">
      <span class="dot dot-green"></span>
      <?= e($stats['available']) ?> rooms available right now
    </div>

    <?php if ($error): ?>
      <div class="alert alert-danger" style="margin-bottom:16px">
        <span class="alert-icon">!</span><span><?= e($error) ?></span>
      </div>
    <?php endif; ?>

    <form method="POST" action="login.php" novalidate>
      <?= csrf_field() ?>

      <!-- Role tabs -->
      <div class="role-tabs" id="roleTabs">
        <?php foreach (['student' => 'Student', 'lecturer' => 'Lecturer', 'admin' => 'Admin'] as $val => $lbl): ?>
          <button type="button"
                  class="role-tab <?= ($val === ($_POST['role'] ?? 'student')) ? 'active' : '' ?>"
                  onclick="setRole('<?= $val ?>',this)">
            <?= e($lbl) ?>
          </button>
        <?php endforeach; ?>
      </div>
      <input type="hidden" name="role" id="roleInput"
             value="<?= e($_POST['role'] ?? 'student') ?>">

      <div class="form-group">
        <label for="email">University Email</label>
        <input id="email" name="email" type="email" class="input"
               placeholder="you@strathmore.edu"
               value="<?= e($_POST['email'] ?? '') ?>" required autocomplete="email">
      </div>

      <div class="form-group">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" class="input"
               placeholder="••••••••" required autocomplete="current-password">
      </div>

      <button type="submit" class="btn btn-primary btn-full btn-lg">
        Sign in
        <svg width="16" height="16" viewBox="0 0 16 16" fill="none">
          <path d="M3 8h10M9 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </button>
    </form>

    <p style="text-align:center;margin-top:12px;font-size:12px;color:var(--text-secondary)">
      Forgot your password? <a href="reset.php" style="color:var(--teal)">Reset here</a>
    </p>

    <!-- Live stats strip -->
    <div class="stat-strip">
      <div class="stat-strip-item">
        <div class="stat-strip-val"><?= e($stats['total']) ?></div>
        <div class="stat-strip-lbl">Total rooms</div>
      </div>
      <div class="stat-strip-item">
        <div class="stat-strip-val" style="color:var(--teal)"><?= e($stats['available']) ?></div>
        <div class="stat-strip-lbl">Available</div>
      </div>
      <div class="stat-strip-item">
        <div class="stat-strip-val" style="color:var(--danger)"><?= e($stats['occupied']) ?></div>
        <div class="stat-strip-lbl">Occupied</div>
      </div>
    </div>
  </div>

  <p style="text-align:center;margin-top:20px;font-size:11px;color:var(--text-muted)">
    The Silent Room System &middot; Strathmore IMT &middot; &copy; <?= date('Y') ?>
  </p>
</div>

<script>
  function setRole(val, el) {
    document.getElementById('roleInput').value = val;
    document.querySelectorAll('.role-tab').forEach(t => t.classList.remove('active'));
    el.classList.add('active');
    const map = { student: 'you@strathmore.edu', lecturer: 'lecturer@strathmore.edu', admin: 'admin@strathmore.edu' };
    document.getElementById('email').placeholder = map[val];
  }
</script>
</body></html>
