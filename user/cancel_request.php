<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$uid = (int)($_SESSION['uid'] ?? ($_SESSION['user_id'] ?? 0));
$order_id = (int)($_POST['order_id'] ?? 0);
$reason = trim((string)($_POST['reason'] ?? ''));

if ($order_id <= 0) {
  header("Location: /demo_u1/sdp-electroshop/user/orders.php?err=Invalid+order");
  exit;
}
if ($reason === '') {
  header("Location: /demo_u1/sdp-electroshop/user/order_track.php?order_id=$order_id&err=Reason+is+required");
  exit;
}

// verify order belongs to user and is cancellable (before packed)
$st = $conn->prepare("SELECT id,status FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$o = $st->get_result()->fetch_assoc();
$st->close();

if (!$o) {
  header("Location: /demo_u1/sdp-electroshop/user/orders.php?err=Order+not+found");
  exit;
}

$ost = strtolower((string)$o['status']);
if (!in_array($ost, ['pending','paid'], true)) {
  header("Location: /demo_u1/sdp-electroshop/user/order_track.php?order_id=$order_id&err=Cancel+not+allowed+now");
  exit;
}
if ($ost === 'cancelled') {
  header("Location:/demo_u1/sdp-electroshop/user/order_track.php?order_id=$order_id&err=Already+cancelled");
  exit;
}

// prevent duplicate
$chk = $conn->prepare("SELECT id FROM cancel_requests WHERE order_id=? LIMIT 1");
$chk->bind_param("i", $order_id);
$chk->execute();
$exists = $chk->get_result()->fetch_assoc();
$chk->close();
if ($exists) {
  header("Location: /demo_u1/sdp-electroshop/user/order_track.php?order_id=$order_id&err=Cancel+request+already+submitted");
  exit;
}

// insert
$ins = $conn->prepare("INSERT INTO cancel_requests (user_id, order_id, reason, status) VALUES (?, ?, ?, 'pending')");
$ins->bind_param("iis", $uid, $order_id, $reason);
$ins->execute();
$ins->close();

header("Location: /demo_u1/sdp-electroshop/user/order_track.php?order_id=$order_id&msg=Cancel+request+submitted");
exit;
