<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) { echo "Invalid order"; exit; }

$msg=""; $err="";

$st = $conn->prepare("SELECT id, order_no, user_id, status, total FROM orders WHERE id=? LIMIT 1");
$st->bind_param("i", $order_id);
$st->execute();
$order = $st->get_result()->fetch_assoc();
$st->close();

if (!$order) { echo "Order not found"; exit; }

$allowed = ['processing','packed','shipped','out_for_delivery','delivered','cancelled'];

if (isset($_POST['save_status'])) {
  $status = $_POST['status'] ?? 'processing';
  $note = trim($_POST['note'] ?? '');

  if (!in_array($status, $allowed, true)) $status = 'processing';

  $conn->begin_transaction();
  try {
    $mk = $conn->prepare("INSERT IGNORE INTO order_delivery(order_id, status) VALUES(?, 'processing')");
    $mk->bind_param("i", $order_id);
    $mk->execute();
    $mk->close();

    $up = $conn->prepare("UPDATE order_delivery SET status=? WHERE order_id=?");
    $up->bind_param("si", $status, $order_id);
    $up->execute();
    $up->close();

    $ev = $conn->prepare("INSERT INTO order_delivery_events(order_id,status,note) VALUES(?,?,?)");
    $ev->bind_param("iss", $order_id, $status, $note);
    $ev->execute();
    $ev->close();

    $conn->commit();
    $msg = "Delivery status updated.";
  } catch (Throwable $e) {
    $conn->rollback();
    $err = "Update failed: " . $e->getMessage();
  }
}

$dlv = $conn->prepare("SELECT status, updated_at FROM order_delivery WHERE order_id=? LIMIT 1");
$dlv->bind_param("i", $order_id);
$dlv->execute();
$delivery = $dlv->get_result()->fetch_assoc();
$dlv->close();
$current = $delivery['status'] ?? 'processing';
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Update Delivery • Admin</title>
  <style>
    body{font-family:system-ui;background:#0b1020;color:#fff;margin:0;padding:22px}
    .card{max-width:760px;margin:0 auto;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.14);
      border-radius:18px;padding:16px}
    .row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    @media(max-width:700px){.row{grid-template-columns:1fr}}
    select,input,textarea{width:100%;padding:12px;border-radius:12px;border:1px solid rgba(255,255,255,.14);background:rgba(0,0,0,.2);color:#fff}
    .btn{padding:12px 14px;border:0;border-radius:14px;background:#7dd3fc;font-weight:900;cursor:pointer}
    .msg{margin-top:10px;padding:10px;border-radius:12px;border:1px solid rgba(255,255,255,.14)}
    .ok{border-color:rgba(52,211,153,.35)} .err{border-color:rgba(251,113,133,.35)}
    a{color:#7dd3fc}
  </style>
</head>
<body>
  <div class="card">
    <h2 style="margin:0 0 6px">Update Delivery Status</h2>
    <div style="opacity:.75">Order: <b><?= e($order['order_no']) ?></b> • Total: ₹ <?= e(number_format((float)$order['total'],2)) ?></div>

    <?php if ($msg): ?><div class="msg ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>

    <div class="msg" style="opacity:.85">Current: <b><?= e($current) ?></b></div>

    <form method="post" style="margin-top:12px">
      <div class="row">
        <div>
          <label>Status</label>
          <select name="status">
            <?php foreach (['processing','packed','shipped','out_for_delivery','delivered','cancelled'] as $s): ?>
              <option value="<?= e($s) ?>" <?= $s===$current?'selected':'' ?>><?= e($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label>Note (optional)</label>
          <input name="note" placeholder="Example: Shipped via BlueDart">
        </div>
      </div>

      <button class="btn" name="save_status" style="margin-top:12px">Save</button>
    </form>

    <div style="margin-top:14px">
      <a href="/demo_u1/sdp-electroshop/user/order_track.php?order_id=<?= (int)$order_id ?>" target="_blank">Open user tracking page</a>
    </div>
  </div>
</body>
</html>
