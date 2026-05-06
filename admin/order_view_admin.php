<?php
session_start();
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

if (!isset($_SESSION['user_id'])) { header("Location: ../auth/login.php"); exit; }
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') die("Access denied.");

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$order_id = (int)($_GET['id'] ?? 0);
if ($order_id <= 0) die("Invalid order id.");

$q = $conn->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1");
$q->bind_param("i", $order_id);
$q->execute();
$r = $q->get_result();
$order = $r->fetch_assoc();
$q->close();

if (!$order) die("Order not found.");

// logs
$logs = [];
$lq = $conn->prepare("
  SELECT id, old_status, new_status, note, changed_by_admin_id, changed_at
  FROM order_status_logs
  WHERE order_id = ?
  ORDER BY id DESC
  LIMIT 50
");
$lq->bind_param("i", $order_id);
$lq->execute();
$lr = $lq->get_result();
while($row = $lr->fetch_assoc()) $logs[] = $row;
$lq->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0"/>
<title>Admin • Order View</title>
<style>
  :root{--bg:#0b0f17;--card:rgba(255,255,255,.06);--line:rgba(255,255,255,.12);--text:#eaf0ff;--muted:rgba(234,240,255,.68);--a:#79a8ff;--shadow:0 16px 60px rgba(0,0,0,.45);--r:20px;}
  *{box-sizing:border-box}
  body{margin:0;font-family:ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,Arial;background:radial-gradient(900px 500px at 20% -10%, rgba(121,168,255,.22), transparent 60%),var(--bg);color:var(--text);min-height:100vh;}
  .wrap{max-width:1000px;margin:0 auto;padding:26px 16px 70px;}
  .card{background:linear-gradient(180deg,var(--card),rgba(255,255,255,.03));border:1px solid var(--line);border-radius:var(--r);box-shadow:var(--shadow);overflow:hidden;margin-bottom:14px;animation:rise .55s ease both;}
  .hd{padding:14px 14px 10px;border-bottom:1px solid rgba(255,255,255,.08);background:rgba(255,255,255,.03);display:flex;justify-content:space-between;align-items:flex-end;gap:10px;}
  .bd{padding:14px;}
  .link{color:var(--a);text-decoration:none;font-weight:900}
  .link:hover{text-decoration:underline}
  .mono{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace}
  .row{display:flex;justify-content:space-between;gap:10px;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.07);}
  .row:last-child{border-bottom:0}
  .k{color:var(--muted);font-size:13px}
  .v{font-weight:900}
  .log{padding:12px;border:1px solid rgba(255,255,255,.12);border-radius:16px;background:rgba(255,255,255,.04);margin-bottom:10px;}
  @keyframes rise{from{opacity:0;transform:translateY(10px);}to{opacity:1;transform:translateY(0);}}
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <div class="hd">
      <div>
        <strong>Order</strong> <span class="mono"><?= e($order['order_no']) ?></span>
        <div style="color:var(--muted); font-size:13px; margin-top:6px;">Order ID: <?= (int)$order['id'] ?> • User ID: <?= (int)$order['user_id'] ?></div>
      </div>
      <a class="link" href="orders_manage.php">← Back to Orders</a>
    </div>
    <div class="bd">
      <div class="row"><div class="k">Status</div><div class="v"><?= e($order['status']) ?></div></div>
      <div class="row"><div class="k">Subtotal</div><div class="v">₹<?= number_format((float)$order['subtotal'],2) ?></div></div>
      <div class="row"><div class="k">Shipping</div><div class="v">₹<?= number_format((float)$order['shipping_fee'],2) ?></div></div>
      <div class="row"><div class="k">Discount</div><div class="v">- ₹<?= number_format((float)$order['discount'],2) ?></div></div>
      <div class="row"><div class="k">Total</div><div class="v">₹<?= number_format((float)$order['total'],2) ?></div></div>
      <div class="row"><div class="k">Created</div><div class="v"><?= e($order['created_at']) ?></div></div>
      <div class="row"><div class="k">Shipping Address</div><div class="v" style="max-width:650px; text-align:right; color:var(--muted);"><?= nl2br(e($order['shipping_address'])) ?></div></div>
    </div>
  </div>

  <div class="card">
    <div class="hd">
      <strong>Status Timeline</strong>
      <span style="color:var(--muted); font-size:12px;">Latest 50</span>
    </div>
    <div class="bd">
      <?php if (!$logs): ?>
        <div style="color:var(--muted);">No status changes logged yet.</div>
      <?php endif; ?>

      <?php foreach($logs as $lg): ?>
        <div class="log">
          <div class="mono" style="font-weight:900;">
            <?= e($lg['old_status']) ?> → <?= e($lg['new_status']) ?>
          </div>
          <div style="color:var(--muted); font-size:13px; margin-top:6px;">
            By Admin ID: <?= (int)$lg['changed_by_admin_id'] ?> • <?= e($lg['changed_at']) ?>
          </div>
          <?php if (!empty($lg['note'])): ?>
            <div style="margin-top:8px; color:rgba(234,240,255,.85);"><?= e($lg['note']) ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

</div>
</body>
</html>
