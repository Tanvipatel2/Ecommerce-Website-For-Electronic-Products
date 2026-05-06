<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

$uid = (int)($_SESSION['uid'] ?? ($_SESSION['user_id'] ?? 0));
$order_item_id = (int)($_GET['order_item_id'] ?? ($_POST['order_item_id'] ?? 0));
$err = "";
$msg = "";

if ($order_item_id <= 0) {
  header("Location: /demo_u1/sdp-electroshop/user/orders.php?err=Invalid+item");
  exit;
}

function delivered_date_for_order_row(array $o): DateTime {
  if (!empty($o['delivery_date'])) return new DateTime($o['delivery_date']);
  $c = !empty($o['created_at']) ? new DateTime($o['created_at']) : new DateTime();
  return (clone $c)->modify('+4 days');
}
function within_7_days(DateTime $delivered): bool {
  $last = (clone $delivered)->modify('+7 days');
  $now = new DateTime('now');
  return $now <= $last;
}

// Load item + order (ownership check)
$st = $conn->prepare("
  SELECT oi.id AS order_item_id, oi.order_id, p.name AS product_name,
         o.user_id, o.status, o.created_at, o.delivery_date, o.order_no
  FROM order_items oi
  JOIN orders o ON o.id = oi.order_id
  JOIN products p ON p.id = oi.product_id
  WHERE oi.id=? LIMIT 1
");
$st->bind_param("i", $order_item_id);
$st->execute();
$row = $st->get_result()->fetch_assoc();
$st->close();

if (!$row || (int)$row['user_id'] !== $uid) {
  header("Location: /demo_u1/sdp-electroshop/user/orders.php?err=Item+not+found");
  exit;
}

$ost = strtolower((string)$row['status']);
$deliveredDate = delivered_date_for_order_row($row);
$eligible = ($ost === 'delivered') && within_7_days($deliveredDate);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $reason = trim((string)($_POST['reason'] ?? ''));
  if ($reason === '') $err = "Reason is required.";
  elseif (!$eligible) $err = "Return not eligible (only within 7 days after delivery).";
  else {
    // already requested?
    $chk = $conn->prepare("SELECT id FROM return_requests WHERE order_item_id=? LIMIT 1");
    $chk->bind_param("i", $order_item_id);
    $chk->execute();
    $ex = $chk->get_result()->fetch_assoc();
    $chk->close();

    if ($ex) {
      $err = "Return request already submitted for this item.";
    } else {
      // insert request
      $ins = $conn->prepare("
        INSERT INTO return_requests (user_id, order_id, order_item_id, reason, status)
        VALUES (?, ?, ?, ?, 'pending')
      ");
      $oid = (int)$row['order_id'];
      $ins->bind_param("iiis", $uid, $oid, $order_item_id, $reason);
      $ins->execute();
      $ins->close();

      header("Location: /demo_u1/sdp-electroshop/user/orders.php?msg=Return+request+submitted");
      exit;
    }
  }
}

$deadline = (clone $deliveredDate)->modify('+7 days');
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Return Request</title>
  <style>
    body{font-family:system-ui;margin:0;background:#f6f8fc;color:#0f172a}
    .wrap{max-width:720px;margin:0 auto;padding:18px}
    .card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:14px}
    .msg{margin:10px 0;padding:10px;border-radius:12px;border:1px solid #e5e7eb;background:#fff}
    .err{border-color:rgba(239,68,68,.25)} .err b{color:#ef4444}
    .ok{border-color:rgba(34,197,94,.25)} .ok b{color:#16a34a}
    textarea{width:100%;min-height:120px;padding:10px;border-radius:12px;border:1px solid #e5e7eb}
    .btn{cursor:pointer;border:0;border-radius:12px;padding:10px 12px;font-weight:900;background:#2563eb;color:#fff}
    .btn2{display:inline-block;margin-top:10px;text-decoration:none;font-weight:900}
    .hint{color:rgba(15,23,42,.65);font-size:13px;line-height:1.5;margin-top:8px}
  </style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <h2 style="margin:0 0 8px">Return Request</h2>
    <div class="hint">
      Order: <b><?= e($row['order_no'] ?? '') ?></b><br>
      Product: <b><?= e($row['product_name'] ?? '') ?></b><br>
      Delivered: <b><?= e($deliveredDate->format('Y-m-d')) ?></b> • Return till: <b><?= e($deadline->format('Y-m-d')) ?></b>
    </div>

    <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>
    <?php if (!$eligible): ?>
      <div class="msg err"><b>Not eligible:</b> Return is allowed only within 7 days after delivery.</div>
      <a class="btn2" href="/demo_u1/sdp-electroshop/user/orders.php">← Back to Orders</a>
    <?php else: ?>
      <form method="post" style="margin-top:12px;display:grid;gap:10px">
        <input type="hidden" name="order_item_id" value="<?= (int)$order_item_id ?>">
        <textarea name="reason" required placeholder="Reason for return (required)"></textarea>
        <button class="btn" type="submit">Submit Return Request</button>
      </form>
      <a class="btn2" href="/demo_u1/sdp-electroshop/user/orders.php">← Back to Orders</a>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
