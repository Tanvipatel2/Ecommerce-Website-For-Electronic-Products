<?php
session_start();
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

/**
 * AUTH GUARD (adjust to your auth system)
 * Common patterns:
 *  - $_SESSION['role'] === 'admin'
 *  - $_SESSION['admin_id'] exists
 */
if (!isset($_SESSION['user_id'])) { header("Location: ../auth/login.php"); exit; }
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  // If your auth.php has a helper like require_admin(), use it and remove this block.
  die("Access denied. Admin only.");
}

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

if (empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = bin2hex(function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16));
}

$success = "";
$errors = [];

$ALLOWED_STATUSES = ['pending','paid','shipped','delivered','cancelled'];

// ---------- Handle status update ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
  $csrf = $_POST['csrf_token'] ?? '';
  if (!hash_equals($_SESSION['csrf_token'], $csrf)) {
    $errors[] = "Security check failed. Refresh and try again.";
  } else {
    $order_id = (int)($_POST['order_id'] ?? 0);
    $new_status = trim($_POST['new_status'] ?? '');
    $note = trim($_POST['note'] ?? '');

    if ($order_id <= 0) $errors[] = "Invalid order.";
    if (!in_array($new_status, $ALLOWED_STATUSES, true)) $errors[] = "Invalid status.";

    if (empty($errors)) {
      // Get current status
      $q = $conn->prepare("SELECT id, status FROM orders WHERE id = ? LIMIT 1");
      $q->bind_param("i", $order_id);
      $q->execute();
      $r = $q->get_result();
      $row = $r->fetch_assoc();
      $q->close();

      if (!$row) {
        $errors[] = "Order not found.";
      } else {
        $old_status = $row['status'];

        if ($old_status === $new_status) {
          $success = "No change (already $new_status).";
        } else {
          $admin_id = (int)($_SESSION['user_id']); // change if you store admin_id separately

          $conn->begin_transaction();
          try {
            // Update orders.status (+ optional updated_at)
            // If you didn't add updated_at, MySQL will ignore unknown column—so we do a safe check.
            $has_updated_at = false;
            $chkCol = $conn->query("SHOW COLUMNS FROM orders LIKE 'updated_at'");
            if ($chkCol && $chkCol->num_rows > 0) $has_updated_at = true;

            if ($has_updated_at) {
              $u = $conn->prepare("UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ? LIMIT 1");
              $u->bind_param("si", $new_status, $order_id);
            } else {
              $u = $conn->prepare("UPDATE orders SET status = ? WHERE id = ? LIMIT 1");
              $u->bind_param("si", $new_status, $order_id);
            }
            $u->execute();
            $u->close();

            // Log it
            $lg = $conn->prepare("
              INSERT INTO order_status_logs (order_id, old_status, new_status, changed_by_admin_id, note, changed_at)
              VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $lg->bind_param("issis", $order_id, $old_status, $new_status, $admin_id, $note);
            $lg->execute();
            $lg->close();

            $conn->commit();
            $success = "Order #$order_id status updated: $old_status → $new_status";
          } catch (Exception $ex) {
            $conn->rollback();
            $errors[] = "Update failed: " . e($ex->getMessage());
          }
        }
      }
    }
  }
}

// ---------- Filters ----------
$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status'] ?? '');
if ($status_filter !== '' && !in_array($status_filter, $ALLOWED_STATUSES, true)) $status_filter = '';

$where = "1=1";
$params = [];
$types = "";

// Search by order_no OR user_id
if ($search !== '') {
  $where .= " AND (order_no LIKE ? OR user_id = ?)";
  $like = "%" . $search . "%";
  $uid = ctype_digit($search) ? (int)$search : -1;
  $params[] = $like;  $types .= "s";
  $params[] = $uid;   $types .= "i";
}

if ($status_filter !== '') {
  $where .= " AND status = ?";
  $params[] = $status_filter; $types .= "s";
}

$sql = "
  SELECT id, user_id, order_no, status, subtotal, shipping_fee, discount, total, created_at
  FROM orders
  WHERE $where
  ORDER BY id DESC
  LIMIT 50
";

$stmt = $conn->prepare($sql);
if (!$stmt) die("SQL error: " . e($conn->error));

if (!empty($params)) {
  $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$res = $stmt->get_result();

$orders = [];
while ($o = $res->fetch_assoc()) $orders[] = $o;
$stmt->close();

function badgeClass($s){
  switch ($s) {
    case 'paid': return 'b-good';
    case 'shipped': return 'b-blue';
    case 'delivered': return 'b-good';
    case 'cancelled': return 'b-bad';
    default: return 'b-warn';
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<title>Admin • Orders Manager</title>
<style>
  :root{
    --bg:#0b0f17;
    --card: rgba(255,255,255,.06);
    --line: rgba(255,255,255,.12);
    --text:#eaf0ff;
    --muted: rgba(234,240,255,.68);
    --a:#79a8ff;
    --good:#45f0b0;
    --bad:#ff6b6b;
    --warn:#ffd36b;
    --shadow: 0 16px 60px rgba(0,0,0,.45);
    --r: 20px;
  }
  *{box-sizing:border-box}
  body{
    margin:0;
    font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, Arial;
    background:
      radial-gradient(900px 500px at 20% -10%, rgba(121,168,255,.22), transparent 60%),
      radial-gradient(700px 450px at 90% 0%, rgba(69,240,176,.14), transparent 55%),
      var(--bg);
    color:var(--text);
    min-height:100vh;
  }
  .wrap{max-width:1150px; margin:0 auto; padding:26px 16px 70px;}
  .top{display:flex; justify-content:space-between; align-items:flex-end; gap:14px; margin-bottom:14px;}
  h1{margin:0; font-size:22px;}
  .sub{margin:6px 0 0; color:var(--muted); font-size:13px;}
  .card{
    background: linear-gradient(180deg, var(--card), rgba(255,255,255,.03));
    border:1px solid var(--line);
    border-radius: var(--r);
    box-shadow: var(--shadow);
    overflow:hidden;
    animation: rise .55s ease both;
  }
  .hd{padding:14px 14px 10px; border-bottom:1px solid rgba(255,255,255,.08); background: rgba(255,255,255,.03);}
  .bd{padding:14px;}
  .row{display:flex; gap:10px; flex-wrap:wrap; align-items:center;}
  input, select{
    padding:10px 12px; border-radius:14px;
    border:1px solid rgba(255,255,255,.14);
    background: rgba(0,0,0,.22);
    color: var(--text);
    outline:none;
  }
  input{min-width:260px}
  .btn{
    border:0; border-radius:14px;
    padding:10px 12px;
    cursor:pointer;
    color:#07111f;
    background: linear-gradient(135deg, rgba(121,168,255,1), rgba(69,240,176,1));
    font-weight:900;
    transition: transform .15s ease, filter .15s ease;
  }
  .btn:hover{transform: translateY(-1px); filter: brightness(1.03);}
  .ghost{
    border:1px solid rgba(255,255,255,.14);
    background: rgba(255,255,255,.04);
    color: var(--text);
    font-weight:800;
  }
  table{width:100%; border-collapse:collapse;}
  th, td{padding:12px 10px; border-bottom:1px solid rgba(255,255,255,.07); font-size:13px; vertical-align:top;}
  th{color:rgba(234,240,255,.85); text-align:left; font-size:12px; letter-spacing:.6px; text-transform:uppercase;}
  .mono{font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;}
  .badge{
    display:inline-flex; align-items:center; gap:6px;
    padding:6px 10px; border-radius:999px;
    border:1px solid rgba(255,255,255,.14);
    background: rgba(255,255,255,.04);
    font-size:12px; font-weight:800;
  }
  .b-good{border-color: rgba(69,240,176,.35); background: rgba(69,240,176,.10);}
  .b-bad{border-color: rgba(255,107,107,.35); background: rgba(255,107,107,.10);}
  .b-warn{border-color: rgba(255,211,107,.35); background: rgba(255,211,107,.10);}
  .b-blue{border-color: rgba(121,168,255,.45); background: rgba(121,168,255,.10);}
  .msg{border-radius:16px; padding:12px 14px; border:1px solid rgba(255,255,255,.14); background: rgba(255,255,255,.05); margin-bottom:14px; animation: pop .45s ease both;}
  .msg.good{border-color: rgba(69,240,176,.35); background: rgba(69,240,176,.09);}
  .msg.bad{border-color: rgba(255,107,107,.35); background: rgba(255,107,107,.09);}
  .msg ul{margin:8px 0 0 18px; color: var(--muted);}
  .note{width:220px}
  .link{color: var(--a); text-decoration:none; font-weight:900}
  .link:hover{text-decoration:underline}
  @keyframes rise{from{opacity:0; transform: translateY(10px);} to{opacity:1; transform: translateY(0);}}
  @keyframes pop{from{opacity:0; transform: scale(.98);} to{opacity:1; transform: scale(1);}}
</style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div>
      <h1>Orders Manager</h1>
      <p class="sub">H3 • Update order statuses + keep history logs (admin-only)</p>
    </div>
    <a class="link" href="dashboard.php">← Admin Dashboard</a>
  </div>

  <?php if ($success): ?>
    <div class="msg good"><strong>✅</strong> <?= e($success) ?></div>
  <?php endif; ?>

  <?php if ($errors): ?>
    <div class="msg bad">
      <strong>❌</strong> Fix these:
      <ul><?php foreach($errors as $er) echo "<li>".e($er)."</li>"; ?></ul>
    </div>
  <?php endif; ?>

  <div class="card" style="margin-bottom:14px;">
    <div class="hd"><strong>Search & Filters</strong></div>
    <div class="bd">
      <form method="GET" class="row">
        <input name="search" value="<?= e($search) ?>" placeholder="Search Order No or User ID">
        <select name="status">
          <option value="">All statuses</option>
          <?php foreach($ALLOWED_STATUSES as $st): ?>
            <option value="<?= e($st) ?>" <?= $status_filter===$st?'selected':'' ?>><?= e(ucfirst($st)) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn" type="submit">Apply</button>
        <a class="btn ghost" href="orders_manage.php" style="text-decoration:none; display:inline-flex; align-items:center;">Reset</a>
      </form>
    </div>
  </div>

  <div class="card">
    <div class="hd"><strong>Latest Orders</strong> <span style="color:var(--muted); font-size:12px;">(max 50)</span></div>
    <div class="bd" style="padding:0;">
      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Order No</th>
            <th>User</th>
            <th>Status</th>
            <th>Totals</th>
            <th>Created</th>
            <th>Update</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$orders): ?>
            <tr><td colspan="7" style="padding:16px; color:var(--muted);">No orders found.</td></tr>
          <?php endif; ?>

          <?php foreach($orders as $o): ?>
            <tr>
              <td class="mono"><?= (int)$o['id'] ?></td>
              <td>
                <a class="link mono" href="order_view_admin.php?id=<?= (int)$o['id'] ?>">
                  <?= e($o['order_no']) ?>
                </a>
              </td>
              <td class="mono">UID: <?= (int)$o['user_id'] ?></td>
              <td><span class="badge <?= badgeClass($o['status']) ?>"><?= e($o['status']) ?></span></td>
              <td>
                <div style="color:var(--muted); font-size:12px;">Sub ₹<?= number_format((float)$o['subtotal'],2) ?> • Ship ₹<?= number_format((float)$o['shipping_fee'],2) ?></div>
                <div style="font-weight:900;">Total ₹<?= number_format((float)$o['total'],2) ?> <span style="color:var(--muted); font-weight:700;">(−₹<?= number_format((float)$o['discount'],2) ?>)</span></div>
              </td>
              <td style="color:var(--muted);"><?= e($o['created_at']) ?></td>
              <td>
                <form method="POST" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                  <input type="hidden" name="action" value="update_status">
                  <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                  <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                  <select name="new_status">
                    <?php foreach($ALLOWED_STATUSES as $st): ?>
                      <option value="<?= e($st) ?>" <?= $o['status']===$st?'selected':'' ?>><?= e(ucfirst($st)) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <input class="note" name="note" placeholder="note (optional)">
                  <button class="btn" type="submit">Update</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>

        </tbody>
      </table>
    </div>
  </div>

</div>
</body>
</html>
