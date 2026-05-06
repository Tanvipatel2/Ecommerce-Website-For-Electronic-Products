<?php
// user/order_confirm.php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

// ✅ Support both session keys
$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];

$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) { echo "Invalid order"; exit; }

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ✅ order
$st = $conn->prepare("SELECT id, user_id, order_no, status, total, created_at FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$o = $st->get_result()->fetch_assoc();
$st->close();
if (!$o) { echo "Order not found"; exit; }

// ✅ latest payment
$payMethod = '';
$payStatus = '';
$pp = $conn->prepare("SELECT method, status, created_at FROM payments WHERE order_id=? ORDER BY id DESC LIMIT 1");
$pp->bind_param("i", $order_id);
$pp->execute();
$p = $pp->get_result()->fetch_assoc();
$pp->close();

if ($p) {
  $payMethod = strtolower(trim((string)$p['method']));
  $payStatus = strtolower(trim((string)$p['status']));
}

// ✅ delivery status check (to auto-mark COD as PAID when delivered)
$conn->query("CREATE TABLE IF NOT EXISTS order_delivery_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  status VARCHAR(30) NOT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX(order_id)
)");

$delivered = false;
$ds = $conn->prepare("SELECT status FROM order_delivery_events WHERE order_id=? ORDER BY id DESC LIMIT 1");
$ds->bind_param("i", $order_id);
$ds->execute();
$d = $ds->get_result()->fetch_assoc();
$ds->close();

if ($d) {
  $lastDelivery = strtolower(trim((string)$d['status']));
  if ($lastDelivery === 'delivered' || $lastDelivery === 'completed') {
    $delivered = true;
  }
}

// ✅ If COD + delivered, mark PAID automatically (realistic)
$statusNow = strtolower((string)$o['status']);
$isCOD  = ($payMethod === 'cod');

if ($isCOD && $delivered && $statusNow !== 'paid') {
  $conn->begin_transaction();
  try {
    // Update order
    $uu = $conn->prepare("UPDATE orders SET status='paid' WHERE id=? AND user_id=?");
    $uu->bind_param("ii", $order_id, $uid);
    $uu->execute();
    $uu->close();

    // Update last payment row (COD) to success
    $upPay = $conn->prepare("UPDATE payments SET status='SUCCESS' WHERE order_id=? ORDER BY id DESC LIMIT 1");
    $upPay->bind_param("i", $order_id);
    $upPay->execute();
    $upPay->close();

    $conn->commit();

    // Refresh order + payment view variables
    $st2 = $conn->prepare("SELECT id, user_id, order_no, status, total, created_at FROM orders WHERE id=? AND user_id=? LIMIT 1");
    $st2->bind_param("ii", $order_id, $uid);
    $st2->execute();
    $o = $st2->get_result()->fetch_assoc();
    $st2->close();

    $pp2 = $conn->prepare("SELECT method, status, created_at FROM payments WHERE order_id=? ORDER BY id DESC LIMIT 1");
    $pp2->bind_param("i", $order_id);
    $pp2->execute();
    $p = $pp2->get_result()->fetch_assoc();
    $pp2->close();

    if ($p) {
      $payMethod = strtolower(trim((string)$p['method']));
      $payStatus = strtolower(trim((string)$p['status']));
    }
  } catch (Throwable $e) {
    $conn->rollback();
  }
}

// flags
$status = strtolower((string)$o['status']);
$isCOD  = ($payMethod === 'cod');
$isPaid = ($status === 'paid' || $payStatus === 'paid' || $payStatus === 'success');

// ✅ realistic headline + subline
$headline = $isPaid ? "Payment successful" : ($isCOD ? "Order placed (Cash on Delivery)" : "Order confirmed");
$subline  = $isPaid
  ? "Thanks! Your payment is verified and your order is now being processed."
  : ($isCOD
      ? "Your order is confirmed. Payment will be marked as PAID after delivery is completed."
      : "Your order is confirmed and is now being processed.");

$badgeText  = $isPaid ? "PAID" : ($isCOD ? "PENDING" : strtoupper($payStatus ?: "PENDING"));
$badgeClass = $isPaid ? "bPaid" : ($isCOD ? "bPending" : "bPending");
$niceMethod = $isCOD ? "Cash on Delivery" : strtoupper($payMethod ?: "Online");

/* ✅ NEW: used by header.php if present */
$wishlistCount = 0;
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Order Confirmed</title>

<style>
:root{
  --bg0:#f4f7fb;
  --bg1:#ffffff;

  --card:#ffffff;
  --line:#dfe6f1;

  --text:#1f2937;
  --muted:#6b7280;

  --good:#16a34a;
  --warn:#f59e0b;
  --info:#2563eb;

  --a1:#60a5fa;
  --a2:#6366f1;

  --r:22px;
}

*{box-sizing:border-box}

body{
  margin:0;
  min-height:100vh;
  font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;
  color:var(--text);
  background:linear-gradient(180deg,var(--bg0),var(--bg1));
}

/* ✅ FULL SCREEN CONTAINER (no max-width) */
.wrap{
  width:100%;
  max-width:none;
  margin:0;
  padding:28px 16px 40px;
}

/* ✅ IMPORTANT:
   Removed local .topbar styles because partials/header.php already defines .topbar.
   This avoids CSS conflicts (structure below remains same).
*/

.crumbs{font-size:13px;color:var(--muted)}
.crumbs a{text-decoration:none;color:var(--muted)}
.crumbs a:hover{color:var(--text)}

/* Hero */
.hero{
  border:1px solid var(--line);
  border-radius:var(--r);
  background:#fff;
  padding:18px;
  display:flex;
  gap:16px;
  box-shadow:0 12px 30px rgba(0,0,0,.06)
}

.icon{
  width:44px;height:44px;border-radius:14px;
  background:#dcfce7;
  display:grid;place-items:center;
}

.hero h1{margin:0;font-size:22px}
.hero p{margin:6px 0 0;color:var(--muted)}

/* Grid */
.grid{
  display:grid;
  grid-template-columns:1.2fr .8fr;
  gap:16px;margin-top:16px
}
@media(max-width:920px){
  .grid{grid-template-columns:1fr}
}

.card{
  border:1px solid var(--line);
  border-radius:var(--r);
  background:#fff;
  box-shadow:0 10px 30px rgba(0,0,0,.05)
}

.cardHead{
  padding:14px;
  border-bottom:1px solid var(--line);
  display:flex;justify-content:space-between
}
.cardBody{padding:14px}

/* Badge */
.badge{
  font-size:12px;font-weight:800;
  padding:6px 10px;border-radius:999px;
  background:#f1f5f9;border:1px solid var(--line)
}
.bPaid{background:#dcfce7;color:#166534}
.bCod{background:#dbeafe;color:#1e3a8a}
.bPending{background:#fef3c7;color:#92400e}

/* Rows */
.rows{display:grid;gap:10px;margin-top:8px}
.row{
  display:flex;justify-content:space-between;
  padding:10px 12px;
  border:1px solid var(--line);
  border-radius:14px;
  background:#f9fafb
}
.row span{color:var(--muted)}
.row b{font-weight:800}

/* Total */
.total{
  margin-top:10px;
  display:flex;justify-content:space-between;
  padding:12px;border-radius:14px;
  background:#eef2ff;border:1px solid #c7d2fe
}
.total .amt{font-size:18px;font-weight:900}

/* Steps */
.steps{display:grid;gap:10px;margin-top:8px}
.step{
  display:flex;gap:10px;
  padding:12px;border-radius:14px;
  border:1px solid var(--line);
  background:#f9fafb
}
.dot{
  width:12px;height:12px;border-radius:50%;
  background:#cbd5f5;margin-top:4px
}
.done .dot{background:#22c55e}
.live .dot{background:#3b82f6}

.step b{font-size:13px}
.step p{margin:4px 0 0;color:var(--muted);font-size:13px}

/* Buttons */
.actions{display:flex;gap:10px;margin-top:14px}
.btn{
  padding:12px 14px;border-radius:14px;
  text-decoration:none;font-weight:800;
  color:#fff;
  background:linear-gradient(90deg,var(--a1),var(--a2))
}
.btnGhost{
  padding:12px 14px;border-radius:14px;
  text-decoration:none;font-weight:800;
  border:1px solid var(--line);
  color:var(--text);
  background:#f9fafb
}

.help{
  margin-top:12px;
  padding:12px;border-radius:14px;
  background:#f9fafb;border:1px dashed var(--line);
  color:var(--muted);font-size:13px
}
</style>
</head>

<body>

<!-- ✅ ADDED: shared header -->
<?php require_once __DIR__ . "/../partials/header.php"; ?>

<div class="wrap">

<div class="topbar">
  <div class="crumbs">
    <a href="/demo_u1/sdp-electroshop/user/dashboard.php">Dashboard</a> ›
    <a href="/demo_u1/sdp-electroshop/user/orders.php">My Orders</a> ›
    Order Confirm
  </div>
  <span class="badge <?= e($badgeClass) ?>"><?= e($badgeText) ?></span>
</div>

<div class="hero">
  <div class="icon">✔</div>
  <div>
    <h1><?= e($headline) ?></h1>
    <p><?= e($subline) ?></p>
    Order No: <b><?= e($o['order_no']) ?></b>
  </div>
</div>

<div class="grid">

<!-- LEFT -->
<div class="card">
  <div class="cardHead"><b>Order Summary</b></div>
  <div class="cardBody">

    <div class="rows">
      <div class="row"><span>Status</span><b><?= e(strtoupper((string)$o['status'])) ?></b></div>
      <div class="row"><span>Payment Method</span><b><?= e($niceMethod) ?></b></div>
      <div class="row"><span>Payment Status</span><b><?= $isPaid ? "PAID" : ($isCOD ? "PENDING (Pay after delivery)" : "PENDING") ?></b></div>
    </div>

    <div class="total">
      <span>Total Amount</span>
      <span class="amt">₹ <?= number_format((float)$o['total'],2) ?></span>
    </div>

    <div class="actions">
      <a class="btn" href="/demo_u1/sdp-electroshop/user/order_track.php?order_id=<?= $order_id ?>">Track Order</a>
      <a class="btnGhost" href="/demo_u1/sdp-electroshop/user/orders.php">My Orders</a>
    </div>

    <div class="help">
      If you face any issue, contact support with your Order No.
    </div>

  </div>
</div>

<!-- RIGHT -->
<div class="card">
  <div class="cardHead"><b>What happens next</b></div>
  <div class="cardBody">

    <div class="steps">
      <div class="step done"><div class="dot"></div><div><b>Order Received</b></div></div>
      <div class="step <?= $isCOD ? "done" : ($isPaid ? "done" : "live") ?>"><div class="dot"></div><div><b>COD Confirmed / Payment Initiated</b></div></div>
      <div class="step live"><div class="dot"></div><div><b>Processing & Packing</b></div></div>
      <div class="step"><div class="dot"></div><div><b>Shipped</b></div></div>
      <div class="step"><div class="dot"></div><div><b>Delivered</b></div></div>
    </div>

  </div>
</div>

</div>
</div>
  <?php require_once __DIR__ . "/../partials/footer.php"; ?>

</body>
</html>