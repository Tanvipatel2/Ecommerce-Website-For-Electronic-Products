<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];
if ($uid <= 0) { header("Location: /demo_u1/sdp-electroshop/auth/login.php"); exit; }

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) { echo "Invalid order"; exit; }

$st = $conn->prepare("SELECT * FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$order = $st->get_result()->fetch_assoc();
$st->close();

if (!$order) { echo "Order not found"; exit; }

$dlv = $conn->prepare("SELECT status, updated_at FROM order_delivery WHERE order_id=? LIMIT 1");
$dlv->bind_param("i", $order_id);
$dlv->execute();
$delivery = $dlv->get_result()->fetch_assoc();
$dlv->close();

$ev = $conn->prepare("SELECT status, note, created_at FROM order_delivery_events WHERE order_id=? ORDER BY id DESC");
$ev->bind_param("i", $order_id);
$ev->execute();
$events = $ev->get_result()->fetch_all(MYSQLI_ASSOC);
$ev->close();

$current = $delivery['status'] ?? 'processing';

function labelStatus($s){
  $map = [
    'processing' => 'Processing',
    'packed' => 'Packed',
    'shipped' => 'Shipped',
    'out_for_delivery' => 'Out for delivery',
    'delivered' => 'Delivered',
    'cancelled' => 'Cancelled'
  ];
  return $map[$s] ?? ucfirst(str_replace('_',' ',$s));
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Track Order • ElectroCart</title>
  <style>
    :root{--bg1:#0b1020;--bg2:#0a1638;--text:rgba(255,255,255,.92);--muted:rgba(255,255,255,.62);--line:rgba(255,255,255,.16);
      --accent:#7dd3fc;--accent2:#a78bfa;--good:#34d399;--r:22px;--shadow:0 20px 60px rgba(0,0,0,.45);}
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
      radial-gradient(900px 500px at 15% 20%, rgba(125,211,252,.22), transparent 60%),
      radial-gradient(800px 520px at 85% 25%, rgba(167,139,250,.18), transparent 60%),
      linear-gradient(180deg,var(--bg1),var(--bg2))}
    .wrap{max-width:980px;margin:0 auto;padding:22px 16px 40px}
    .card{border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.10), rgba(255,255,255,.06));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
    .muted{color:var(--muted)}
    .pill{display:flex;justify-content:space-between;gap:10px;padding:12px;border:1px solid rgba(255,255,255,.12);
      border-radius:18px;background:rgba(0,0,0,.10);margin-top:10px}
    .timeline{margin-top:14px;display:grid;gap:10px}
    .event{padding:12px;border-radius:16px;border:1px solid rgba(255,255,255,.12);background:rgba(0,0,0,.10)}
    .event b{display:block}
    .btn{cursor:pointer;border:0;padding:12px 14px;border-radius:18px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#061322;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:10px}
    .btn.ghost{background:rgba(0,0,0,.12);color:var(--text);border:1px solid rgba(255,255,255,.14);font-weight:900}
    .row{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
  </style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <h2 style="margin:0 0 6px">Track your order</h2>
    <div class="muted">Live delivery status updates (from your database).</div>

    <div class="pill"><span class="muted">Order No</span><b><?= e($order['order_no']) ?></b></div>
    <div class="pill"><span class="muted">Current status</span><b><?= e(labelStatus($current)) ?></b></div>
    <div class="pill"><span class="muted">Expected delivery</span><b><?= e($order['delivery_date'] ?? '-') ?></b></div>

    <div class="timeline">
      <?php if (!$events): ?>
        <div class="event">
          <b>Processing</b>
          <div class="muted">Order confirmed. Preparing your items.</div>
        </div>
      <?php else: ?>
        <?php foreach ($events as $x): ?>
          <div class="event">
            <b><?= e(labelStatus($x['status'])) ?></b>
            <div class="muted"><?= e($x['note'] ?? '') ?></div>
            <div class="muted" style="margin-top:6px;font-size:12.5px"><?= e($x['created_at']) ?></div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="row">
      <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/my_orders.php">Back to My Orders</a>
      <a class="btn" href="/demo_u1/sdp-electroshop/user/products.php">Shop More</a>
    </div>
  </div>
</div>
</body>
</html>
