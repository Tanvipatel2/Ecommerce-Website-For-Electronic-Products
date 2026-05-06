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

$raw = file_get_contents("php://input");
$data = json_decode($raw, true);

$msg = trim((string)($data['message'] ?? ''));
if ($msg === '' || mb_strlen($msg) > 1000) {
  echo json_encode(["ok"=>false,"err"=>"invalid_message"]);
  exit;
}

function replyFor($m){
  $m = strtolower(trim($m));

  $has = function($words) use ($m){
    foreach($words as $w){
      if (strpos($m, $w) !== false) return true;
    }
    return false;
  };

  // CART
  if ($has(["add to cart","add item","cart","basket"])) {
    return "To add item in cart:\n1) Open Products\n2) Click Add button\n3) Go to Cart page\nIf it doesn’t add, tell me what error you see.";
  }

  // WISHLIST
  if ($has(["wishlist","wish list","favourite","favorite","heart"])) {
    return "To add to wishlist:\nClick ❤ icon on product card.\nTo view wishlist, open your Wishlist page (if you created it).";
  }

  // ORDER + TRACK
  if ($has(["order","my order","orders","track","tracking"])) {
    return "Track your order:\nMy Orders → Track Order.\nStatus flow: processing → packed → shipped → delivered.\nVendor updates these statuses.";
  }

  // PAYMENT + COD
  if ($has(["cod","cash on delivery","payment","upi","card","paypal"])) {
    return "Payment info:\n• Card/UPI/PayPal = paid\n• COD = order will be pending until delivered.\nIf COD shows paid, then your payment_mock.php is updating status='paid' for COD too.";
  }

  // COUPON
  if ($has(["coupon","coupons","discount","promo","code"])) {
    return "Coupon steps:\n1) Admin assigns coupon\n2) Enter code at checkout\n3) System validates expiry + usage\nIf coupon not applying, tell me code name.";
  }

  // DELIVERY
  if ($has(["deliver","delivery","shipped","packed","late"])) {
    return "Delivery tracking updates when vendor marks packed/shipped/delivered.\nOpen Track Order to see timeline events.";
  }

  // DEFAULT
  return "I can help with:\n1) Add to cart\n2) Payment/COD\n3) Track order\n4) Coupons\nReply with 1/2/3/4.";
}

$botReply = replyFor($msg);

$conn->begin_transaction();
try {
  // insert user msg
  $ins = $conn->prepare("INSERT INTO chat_messages(user_id, role, message) VALUES(?, 'user', ?)");
  $ins->bind_param("is", $uid, $msg);
  $ins->execute();
  $userMsgId = (int)$conn->insert_id;
  $ins->close();

  // insert bot msg
  $ins2 = $conn->prepare("INSERT INTO chat_messages(user_id, role, message) VALUES(?, 'bot', ?)");
  $ins2->bind_param("is", $uid, $botReply);
  $ins2->execute();
  $botMsgId = (int)$conn->insert_id;
  $ins2->close();

  $conn->commit();

  echo json_encode([
    "ok" => true,
    "user_id" => $uid,
    "user_msg_id" => $userMsgId,
    "bot_msg_id" => $botMsgId
  ]);
} catch (Throwable $e) {
  $conn->rollback();
  echo json_encode(["ok"=>false,"err"=>"db_error","detail"=>$e->getMessage()]);
}
