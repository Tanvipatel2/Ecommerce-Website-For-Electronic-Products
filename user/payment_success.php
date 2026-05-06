<?php
session_start();
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

if (!isset($_SESSION['user_id'])) {
  header("Location: ../auth/login.php");
  exit;
}

$user_id = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  header("Location: orders.php");
  exit;
}

$order_id = (int)($_POST['order_id'] ?? 0);
$method  = trim($_POST['method'] ?? 'mock');
$txn_ref = trim($_POST['txn_ref'] ?? ('MOCK-' . time()));

if ($order_id <= 0) {
  die("Invalid order.");
}

// 1) Verify order belongs to this user
$q = $conn->prepare("SELECT id, status, total FROM orders WHERE id=? AND user_id=? LIMIT 1");
$q->bind_param("ii", $order_id, $user_id);
$q->execute();
$r = $q->get_result();
$order = $r->fetch_assoc();
$q->close();

if (!$order) {
  die("Order not found.");
}

// 2) Idempotent payment: if already paid/shipped/etc don't re-update
$current = $order['status'];
$alreadyPaidLike = in_array($current, ['paid','packed','shipped','delivered'], true);

$conn->begin_transaction();
try {
  if (!$alreadyPaidLike) {
    // Mark order as paid
    $u = $conn->prepare("UPDATE orders SET status='paid' WHERE id=? AND user_id=? LIMIT 1");
    $u->bind_param("ii", $order_id, $user_id);
    $u->execute();
    $u->close();
  }

  // OPTIONAL: if you have payments table, record it (safe even if table missing? no.)
  // If you already have payments table and want logging, uncomment:
  /*
  $amount = (float)$order['total'];
  $p = $conn->prepare("INSERT INTO payments (user_id, order_id, method, txn_ref, amount, status, created_at) VALUES (?, ?, ?, ?, ?, 'success', NOW())");
  $p->bind_param("iissd", $user_id, $order_id, $method, $txn_ref, $amount);
  $p->execute();
  $p->close();
  */

  $conn->commit();

  // 3) Go to confirmation page
  header("Location: order_confirm.php?order_id=" . $order_id);
  exit;

} catch (Exception $ex) {
  $conn->rollback();
  die("Payment processing failed: " . e($ex->getMessage()));
}
