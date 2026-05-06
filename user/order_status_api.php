<?php
session_start();
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

header('Content-Type: application/json');

// ✅ Support both session keys
$user_id = 0;
if (isset($_SESSION['uid'])) $user_id = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $user_id = (int)$_SESSION['user_id'];

if ($user_id <= 0) {
  http_response_code(401);
  echo json_encode(["ok"=>false, "error"=>"not_logged_in"]);
  exit;
}

$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) {
  http_response_code(400);
  echo json_encode(["ok"=>false, "error"=>"invalid_order"]);
  exit;
}

$q = $conn->prepare("SELECT id, status, order_no FROM orders WHERE id=? AND user_id=? LIMIT 1");
$q->bind_param("ii", $order_id, $user_id);
$q->execute();
$r = $q->get_result();
$order = $r->fetch_assoc();
$q->close();

if (!$order) {
  http_response_code(404);
  echo json_encode(["ok"=>false, "error"=>"not_found"]);
  exit;
}

echo json_encode([
  "ok" => true,
  "order_id" => (int)$order['id'],
  "order_no" => $order['order_no'],
  "status" => $order['status']
]);
