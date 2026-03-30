<?php
// ============================================================
//  config.php — Database connection & shared helpers
//  The Silent Room System · Strathmore University
// ============================================================

// ── Database credentials ────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'silent_room');
define('DB_USER', 'root');          // change for production
define('DB_PASS', '');              // change for production
define('DB_CHARSET', 'utf8mb4');

// ── App settings ────────────────────────────────────────────
define('APP_NAME', 'The Silent Room');
define('APP_URL',  'http://localhost/silent-room');  // no trailing slash

// ── Session bootstrap ───────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── PDO connection (singleton) ──────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST
             . ';dbname=' . DB_NAME
             . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            http_response_code(500);
            die(json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]));
        }
    }
    return $pdo;
}

// ── Auth helpers ────────────────────────────────────────────

/** Require a logged-in session; redirect to login if not. */
function require_auth(string $redirect = 'login.php'): void {
    if (empty($_SESSION['user_id'])) {
        header('Location: ' . $redirect);
        exit;
    }
}

/** Require a specific role (admin); redirect on failure. */
function require_role(string $role, string $redirect = 'dashboard.php'): void {
    require_auth();
    if (($_SESSION['user_role'] ?? '') !== $role) {
        header('Location: ' . $redirect);
        exit;
    }
}

/** Return currently logged-in user array (from session cache). */
function current_user(): array {
    return [
        'id'        => $_SESSION['user_id']   ?? null,
        'full_name' => $_SESSION['user_name'] ?? '',
        'email'     => $_SESSION['user_email'] ?? '',
        'role'      => $_SESSION['user_role']  ?? '',
        'initials'  => initials($_SESSION['user_name'] ?? 'U'),
    ];
}

function initials(string $name): string {
    $words = explode(' ', trim($name));
    $out   = '';
    foreach (array_slice($words, 0, 2) as $w) {
        $out .= strtoupper($w[0] ?? '');
    }
    return $out ?: 'U';
}

// ── Flash messages ───────────────────────────────────────────

function set_flash(string $type, string $msg): void {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function get_flash(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

// ── Booking reference generator ──────────────────────────────
function generate_ref(): string {
    return 'BK-' . date('Y') . '-' . str_pad(random_int(1, 99999), 5, '0', STR_PAD_LEFT);
}

// ── Simple CSRF token ────────────────────────────────────────
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function verify_csrf(string $token): bool {
    return hash_equals($_SESSION['csrf'] ?? '', $token);
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

// ── Sanitise output ──────────────────────────────────────────
function e(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ── Redirect helper ──────────────────────────────────────────
function redirect(string $url, string $flash_type = '', string $flash_msg = ''): never {
    if ($flash_msg) set_flash($flash_type, $flash_msg);
    header('Location: ' . $url);
    exit;
}

// ── Occupancy colour helper ──────────────────────────────────
function occ_status(int $current, int $capacity): string {
    if ($capacity === 0) return 'unknown';
    $pct = ($current / $capacity) * 100;
    if ($pct >= 90) return 'occupied';
    if ($pct >= 65) return 'filling';
    return 'available';
}

function occ_badge(string $status): string {
    return match($status) {
        'occupied'  => '<span class="badge badge-red"><span class="dot dot-red"></span>Occupied</span>',
        'filling'   => '<span class="badge badge-amber"><span class="dot dot-amber"></span>Filling up</span>',
        default     => '<span class="badge badge-teal"><span class="dot dot-green"></span>Available</span>',
    };
}

// ── Shared HTML head ─────────────────────────────────────────
function html_head(string $title, bool $admin = false): void {
    $full = e($title) . ' — ' . APP_NAME;
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$full}</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body>
HTML;
}

// ── Shared topbar ────────────────────────────────────────────
function topbar(string $active = '', bool $admin = false): void {
    $u = current_user();
    $nav = $admin ? [
        'admin.php'        => 'Overview',
        'admin_rooms.php'  => 'Manage Rooms',
        'admin_bookings.php'=> 'All Bookings',
        'admin_reports.php'=> 'Reports',
        'admin_users.php'  => 'Users',
    ] : [
        'dashboard.php'    => 'Dashboard',
        'availability.php' => 'Availability',
        'mybookings.php'   => 'My Bookings',
        'feedback.php'     => 'Feedback',
    ];

    $dot = $admin
        ? '<span class="brand-dot" style="background:var(--amber);box-shadow:0 0 10px var(--amber)"></span>'
        : '<span class="brand-dot"></span>';

    $badge = $admin ? '<span class="badge badge-admin" style="font-size:10px;padding:2px 8px">Admin</span>' : '';

    echo '<header class="topbar"><a class="topbar-brand" href="dashboard.php">'
       . $dot . '<span class="brand-name">Silent Room</span>' . $badge
       . '</a><nav><ul class="topbar-nav">';

    foreach ($nav as $href => $label) {
        $cls = ($href === $active) ? ' class="active"' : '';
        echo '<li><a href="' . $href . '"' . $cls . '>' . e($label) . '</a></li>';
    }

    echo '<li><a href="logout.php">Sign out</a></li>';
    echo '</ul></nav>';
    echo '<div class="topbar-right">';
    echo '<div class="avatar' . ($admin ? ' avatar-amber' : '') . '">' . e($u['initials']) . '</div>';
    echo '<span style="font-size:13px;color:var(--text-secondary)">' . e(explode(' ', $u['full_name'])[0]) . '</span>';
    echo '</div></header>';
}

// ── Flash alert HTML ─────────────────────────────────────────
function flash_html(): void {
    $f = get_flash();
    if (!$f) return;
    $cls = match($f['type']) {
        'success' => 'alert-success',
        'warning' => 'alert-warning',
        default   => 'alert-danger',
    };
    $icon = match($f['type']) { 'success' => '✓', 'warning' => '⚑', default => '!' };
    echo '<div class="alert ' . $cls . '" style="margin:16px 0">'
       . '<span class="alert-icon">' . $icon . '</span>'
       . '<span>' . e($f['msg']) . '</span></div>';
}
