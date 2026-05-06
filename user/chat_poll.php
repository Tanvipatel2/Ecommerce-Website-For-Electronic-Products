<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

header('Content-Type: application/json');

// get logged-in user id (support both session keys)
$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];

if ($uid <= 0) {
  echo json_encode(["ok"=>false,"err"=>"not_logged_in"]);
  exit;
}

$after_id = (int)($_GET['after_id'] ?? 0);

$st = $conn->prepare("
  SELECT id, role, message, created_at
  FROM chat_messages
  WHERE user_id=? AND id>?
  ORDER BY id ASC
  LIMIT 50
");
$st->bind_param("ii", $uid, $after_id);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

echo json_encode(["ok"=>true, "messages"=>$rows]);
