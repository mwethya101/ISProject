<?php
// admin_rooms.php — Manage Rooms (Admin)
require_once 'config.php';
require_role('admin');

$pdo    = db();
$errors = [];

// ── Handle POST: add / edit / toggle ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf($_POST['csrf_token'] ?? '')) {
    $action = $_POST['action'] ?? '';

    if ($action === 'add' || $action === 'edit') {
        $name       = trim($_POST['name']      ?? '');
        $block      = trim($_POST['block']     ?? '');
        $floor      = trim($_POST['floor']     ?? '');
        $room_type  =      $_POST['room_type'] ?? 'silent_study';
        $capacity   = (int)($_POST['capacity'] ?? 0);
        $facilities = trim($_POST['facilities'] ?? '');

        if (!$name)         $errors[] = 'Room name is required.';
        if ($capacity < 1)  $errors[] = 'Capacity must be at least 1.';

        if (empty($errors)) {
            if ($action === 'add') {
                $pdo->prepare(
                    'INSERT INTO rooms (name, block, floor, room_type, capacity, facilities)
                     VALUES (?,?,?,?,?,?)'
                )->execute([$name, $block, $floor, $room_type, $capacity, $facilities]);
                // Initialise occupancy row
                $new_id = $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO occupancy (room_id, current_count) VALUES (?,0)')
                    ->execute([$new_id]);
                redirect('admin_rooms.php', 'success', "Room \"{$name}\" added.");
            } else {
                $id = (int)$_POST['room_id'];
                $pdo->prepare(
                    'UPDATE rooms SET name=?,block=?,floor=?,room_type=?,capacity=?,facilities=? WHERE id=?'
                )->execute([$name, $block, $floor, $room_type, $capacity, $facilities, $id]);
                redirect('admin_rooms.php', 'success', "Room \"{$name}\" updated.");
            }
        }
    }

    if ($action === 'toggle') {
        $id = (int)$_POST['room_id'];
        $pdo->prepare('UPDATE rooms SET is_active = NOT is_active WHERE id = ?')->execute([$id]);
        redirect('admin_rooms.php', 'success', 'Room status updated.');
    }

    if ($action === 'set_occ') {
        $id    = (int)$_POST['room_id'];
        $count = (int)$_POST['occ_count'];
        $cap   = (int)$pdo->prepare('SELECT capacity FROM rooms WHERE id=?')->execute([$id]) ?:
                 $pdo->query('SELECT capacity FROM rooms WHERE id=' . $id)->fetchColumn();
        $count = max(0, min($count, $cap));
        $pdo->prepare('INSERT INTO occupancy (room_id, current_count) VALUES (?,?)
                       ON DUPLICATE KEY UPDATE current_count=?')
            ->execute([$id, $count, $count]);
        redirect('admin_rooms.php', 'success', 'Occupancy updated.');
    }
}

// ── Load all rooms ────────────────────────────────────────────
$rooms = $pdo->query(
    'SELECT r.*, COALESCE(o.current_count,0) AS current_count
       FROM rooms r LEFT JOIN occupancy o ON o.room_id = r.id
      ORDER BY r.is_active DESC, r.name'
)->fetchAll();

// Load single room for edit
$edit_room = null;
if (isset($_GET['edit'])) {
    $ed = $pdo->prepare('SELECT * FROM rooms WHERE id=?');
    $ed->execute([(int)$_GET['edit']]);
    $edit_room = $ed->fetch();
}

$type_opts = ['silent_study'=>'Silent study','group_study'=>'Group study',
              'computer_lab'=>'Computer lab','seminar'=>'Seminar'];

html_head('Manage Rooms');
?>
<style>
.modal-backdrop { display:none; position:fixed; inset:0; background:rgba(12,24,36,.8); z-index:200; align-items:center; justify-content:center; }
.modal-backdrop.open { display:flex; }
.modal-box { background:var(--navy3); border:1px solid var(--border); border-radius:var(--radius-xl); padding:28px; width:100%; max-width:440px; animation:fadeSlideIn .3s ease; }
</style>

<?php topbar('admin_rooms.php', true) ?>

<main>
  <div class="container page-content">
    <?php flash_html() ?>

    <div class="page-header animate-in">
      <div>
        <h2 class="page-title">Manage Rooms</h2>
        <p class="page-subtitle">Add, edit or deactivate study rooms</p>
      </div>
      <button class="btn btn-primary" style="background:var(--amber);color:#1a0a00"
              onclick="document.getElementById('addModal').classList.add('open')">
        + Add room
      </button>
    </div>

    <?php foreach ($errors as $e): ?>
      <div class="alert alert-danger" style="margin-bottom:12px">
        <span class="alert-icon">!</span><span><?= e($e) ?></span>
      </div>
    <?php endforeach; ?>

    <div class="card animate-in animate-in-1">
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Room name</th><th>Block / Floor</th><th>Type</th>
              <th>Capacity</th><th>Current occ.</th><th>Status</th><th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rooms as $r):
              $pct    = $r['capacity'] > 0 ? round(($r['current_count'] / $r['capacity']) * 100) : 0;
              $occ_st = occ_status($r['current_count'], $r['capacity']);
              $bar_c  = match($occ_st) { 'occupied'=>'occ-fill-danger','filling'=>'occ-fill-amber', default=>'occ-fill-teal' };
            ?>
            <tr style="<?= !$r['is_active'] ? 'opacity:.45' : '' ?>">
              <td><strong><?= e($r['name']) ?></strong></td>
              <td style="color:var(--text-secondary)"><?= e($r['block'] ?? '—') ?> / <?= e($r['floor'] ?? '—') ?></td>
              <td style="color:var(--text-secondary)"><?= e($type_opts[$r['room_type']] ?? $r['room_type']) ?></td>
              <td><?= $r['capacity'] ?></td>
              <td>
                <div style="display:flex;align-items:center;gap:7px">
                  <div class="occ-wrap" style="width:60px"><div class="occ-fill <?= $bar_c ?>" style="width:<?= $pct ?>%"></div></div>
                  <span style="font-size:11px"><?= $r['current_count'] ?>/<?= $r['capacity'] ?></span>
                </div>
              </td>
              <td>
                <?php if ($r['is_active']): ?>
                  <span class="badge badge-teal">Active</span>
                <?php else: ?>
                  <span class="badge badge-neutral">Inactive</span>
                <?php endif; ?>
              </td>
              <td>
                <div style="display:flex;gap:5px">
                  <a href="admin_rooms.php?edit=<?= $r['id'] ?>" class="btn btn-ghost btn-sm">Edit</a>
                  <form method="POST" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="room_id" value="<?= $r['id'] ?>">
                    <input type="hidden" name="action" value="toggle">
                    <button type="submit" class="btn btn-ghost btn-sm">
                      <?= $r['is_active'] ? 'Deactivate' : 'Activate' ?>
                    </button>
                  </form>
                  <button class="btn btn-outline btn-sm"
                          onclick="openOccModal(<?= $r['id'] ?>, '<?= e($r['name']) ?>', <?= $r['current_count'] ?>, <?= $r['capacity'] ?>)">
                    Set occ.
                  </button>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</main>

<!-- ADD ROOM MODAL -->
<div class="modal-backdrop" id="addModal">
  <div class="modal-box">
    <h3 style="margin-bottom:18px">Add new room</h3>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add">
      <div class="form-row">
        <div class="form-group"><label>Room name *</label><input name="name" class="input" required placeholder="e.g. Room G1"></div>
        <div class="form-group"><label>Block</label><input name="block" class="input" placeholder="e.g. Block 3"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Floor</label><input name="floor" class="input" placeholder="e.g. Floor 2"></div>
        <div class="form-group">
          <label>Type</label>
          <select name="room_type" class="select">
            <?php foreach ($type_opts as $v => $l): ?><option value="<?= $v ?>"><?= $l ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-group"><label>Capacity *</label><input name="capacity" type="number" class="input" min="1" value="30" required></div>
      <div class="form-group"><label>Facilities (comma-separated)</label><input name="facilities" class="input" placeholder="Wi-Fi, Projector, Air con"></div>
      <div style="display:flex;gap:8px;margin-top:4px">
        <button type="submit" class="btn btn-primary" style="flex:1;background:var(--amber);color:#1a0a00">Add room</button>
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('addModal').classList.remove('open')">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- EDIT ROOM MODAL (if ?edit= in URL) -->
<?php if ($edit_room): ?>
<div class="modal-backdrop open" id="editModal">
  <div class="modal-box">
    <h3 style="margin-bottom:18px">Edit room</h3>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit">
      <input type="hidden" name="room_id" value="<?= $edit_room['id'] ?>">
      <div class="form-row">
        <div class="form-group"><label>Room name *</label><input name="name" class="input" value="<?= e($edit_room['name']) ?>" required></div>
        <div class="form-group"><label>Block</label><input name="block" class="input" value="<?= e($edit_room['block'] ?? '') ?>"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label>Floor</label><input name="floor" class="input" value="<?= e($edit_room['floor'] ?? '') ?>"></div>
        <div class="form-group">
          <label>Type</label>
          <select name="room_type" class="select">
            <?php foreach ($type_opts as $v => $l): ?>
              <option value="<?= $v ?>" <?= $edit_room['room_type'] === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-group"><label>Capacity *</label><input name="capacity" type="number" class="input" min="1" value="<?= $edit_room['capacity'] ?>" required></div>
      <div class="form-group"><label>Facilities</label><input name="facilities" class="input" value="<?= e($edit_room['facilities'] ?? '') ?>"></div>
      <div style="display:flex;gap:8px;margin-top:4px">
        <button type="submit" class="btn btn-primary" style="flex:1;background:var(--amber);color:#1a0a00">Save changes</button>
        <a href="admin_rooms.php" class="btn btn-ghost">Cancel</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- SET OCCUPANCY MODAL -->
<div class="modal-backdrop" id="occModal">
  <div class="modal-box">
    <h3 style="margin-bottom:6px">Update occupancy</h3>
    <p style="font-size:13px;color:var(--text-secondary);margin-bottom:18px" id="occRoomName"></p>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="set_occ">
      <input type="hidden" name="room_id" id="occRoomId">
      <div class="form-group">
        <label>Current occupancy count</label>
        <input name="occ_count" id="occCount" type="number" class="input" min="0">
        <p style="font-size:11px;color:var(--text-secondary);margin-top:4px" id="occCapNote"></p>
      </div>
      <div style="display:flex;gap:8px">
        <button type="submit" class="btn btn-primary" style="flex:1;background:var(--amber);color:#1a0a00">Update</button>
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('occModal').classList.remove('open')">Cancel</button>
      </div>
    </form>
  </div>
</div>

<script>
function openOccModal(id, name, curr, cap) {
  document.getElementById('occRoomId').value   = id;
  document.getElementById('occRoomName').textContent = name;
  document.getElementById('occCount').value    = curr;
  document.getElementById('occCount').max      = cap;
  document.getElementById('occCapNote').textContent = 'Capacity: ' + cap;
  document.getElementById('occModal').classList.add('open');
}
</script>
</body></html>
