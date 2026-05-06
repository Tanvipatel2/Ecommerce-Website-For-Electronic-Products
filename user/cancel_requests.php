
<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** ✅ unified user id resolver */
function current_user_id(): int {
  if (isset($_SESSION['uid'])) return (int)$_SESSION['uid'];
  if (isset($_SESSION['user_id'])) return (int)$_SESSION['user_id'];
  return 0;
}

$uid = current_user_id();
$err = "";
$msg = "";

/**
 * Supports:
 * - cancel by order_id (recommended)
 * - OR cancel by order_item_id (optional): derives order_id from order_items
 */
$order_id = (int)($_GET['order_id'] ?? $_POST['order_id'] ?? 0);
$order_item_id = (int)($_GET['order_item_id'] ?? $_POST['order_item_id'] ?? 0);

if ($uid <= 0) {
  $err = "Invalid user session.";
}

if ($err === "" && $order_id <= 0 && $order_item_id <= 0) {
  $err = "Invalid cancel request.";
}

/* If only order_item_id is provided, derive order_id */
if ($err === "" && $order_id <= 0 && $order_item_id > 0) {
  $st = $conn->prepare("
    SELECT oi.order_id, o.user_id, o.status
    FROM order_items oi
    JOIN orders o ON o.id = oi.order_id
    WHERE oi.id = ?
    LIMIT 1
  ");
  $st->bind_param("i", $order_item_id);
  $st->execute();
  $row = $st->get_result()->fetch_assoc();
  $st->close();

  if (!$row) {
    $err = "Order item not found.";
  } elseif ((int)$row['user_id'] !== $uid) {
    $err = "This order does not belong to you.";
  } else {
    $order_id = (int)$row['order_id'];
  }
}

/* Fetch order + verify ownership + status */
$order = null;
if ($err === "" && $order_id > 0) {
  $st = $conn->prepare("SELECT id, user_id, status, order_no FROM orders WHERE id=? LIMIT 1");
  $st->bind_param("i", $order_id);
  $st->execute();
  $order = $st->get_result()->fetch_assoc();
  $st->close();

  if (!$order) {
    $err = "Order not found.";
  } elseif ((int)$order['user_id'] !== $uid) {
    $err = "This order does not belong to you.";
  } else {
    $stt = strtolower(trim((string)($order['status'] ?? '')));
    if ($stt === 'delivered') {
      $err = "You cannot cancel after delivery.";
    } elseif ($stt === 'cancelled') {
      $err = "Order is already cancelled.";
    }
  }
}

/* Perform cancel */
if ($err === "" && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $up = $conn->prepare("UPDATE orders SET status='cancelled' WHERE id=? AND user_id=? LIMIT 1");
  $up->bind_param("ii", $order_id, $uid);
  $up->execute();
  $affected = $up->affected_rows;
  $up->close();

  if ($affected <= 0) {
    $err = "Unable to cancel this order.";
  } else {
    // Redirect back to orders.php (so it shows the updated status)
    $orderNo = $order['order_no'] ?? ('#' . $order_id);
    header("Location: /demo_u1/sdp-electroshop/user/orders.php?msg=" . urlencode("Order {$orderNo} cancelled successfully."));
    exit;
  }
}

/* If error, go back with err (optional) */
if ($err !== "" && $_SERVER['REQUEST_METHOD'] !== 'POST') {
  // Show a small confirm page below (same structure style)
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Cancel Order</title>
  <style>
    :root{
      --bg:#f6f8fc;--panel:#ffffff;--text:#0b1220;--muted:rgba(11,18,32,.64);
      --line:rgba(11,18,32,.12);--shadow:0 18px 50px rgba(15,23,42,.12);
      --accent:#2563eb;--accent2:#7c3aed;--r:18px;
      --good:#16a34a;--bad:#ef4444;
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;font-family:system-ui;background:var(--bg);color:var(--text);
      display:flex;align-items:center;justify-content:center;padding:18px;
    }
    .card{
      width:100%;max-width:680px;
      background:var(--panel);border:1px solid var(--line);border-radius:var(--r);
      box-shadow:var(--shadow);padding:16px;
    }
    .muted{color:var(--muted)}
    .msg{
      margin-top:10px;border-radius:14px;padding:10px 12px;border:1px solid var(--line);
      background:rgba(255,255,255,.75);font-size:13.5px;
    }
    .msg.ok{border-color:rgba(22,163,74,.25)} .msg.ok b{color:var(--good)}
    .msg.err{border-color:rgba(239,68,68,.25)} .msg.err b{color:var(--bad)}
    .row{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
    .btn{
      cursor:pointer;border:0;padding:12px 14px;border-radius:16px;font-weight:1000;letter-spacing:.2px;
      background:linear-gradient(90deg,var(--accent),var(--accent2));color:#fff;
      display:inline-flex;align-items:center;justify-content:center;text-decoration:none;
    }
    .btn.ghost{background:#fff;color:var(--text);border:1px solid var(--line);font-weight:900}
    form{margin:0}
  </style>
</head>
<body>
  <div class="card">
    <h2 style="margin:0 0 6px">Cancel Order</h2>
    <div class="muted">Confirm cancellation (only allowed before delivery).</div>

    <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

    <?php if (!$err && $order): ?>
      <div class="msg">
        <b>Order:</b> <?= e($order['order_no'] ?? ('#'.$order_id)) ?><br>
        <span class="muted">Current Status: <?= e($order['status'] ?? '') ?></span>
      </div>

      <div class="row">
        <form method="post">
          <input type="hidden" name="order_id" value="<?= (int)$order_id ?>">
          <button class="btn" type="submit">Yes, Cancel Order</button>
        </form>
        <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/orders.php">No, Go Back</a>
      </div>
    <?php else: ?>
      <div class="row">
        <a class="btn" href="/demo_u1/sdp-electroshop/user/orders.php">Back to Orders</a>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
