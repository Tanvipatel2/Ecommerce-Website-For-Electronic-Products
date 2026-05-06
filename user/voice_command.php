<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

$uid = (int)($_SESSION['uid'] ?? 0);
$cmd = strtolower(trim($_GET['cmd'] ?? ''));

function onlyDigits($s){ return preg_replace('/\D+/', '', (string)$s); }

// 1) "open cart"
if (preg_match('/\b(open|go)\b.*\bcart\b/', $cmd)) {
  header("Location: /demo_u1/sdp-electroshop/user/cart.php");
  exit;
}

// 2) "open wishlist"
if (preg_match('/\b(open|go)\b.*\b(wishlist|wish list)\b/', $cmd)) {
  header("Location: /demo_u1/sdp-electroshop/user/wishlist.php");
  exit;
}

// 3) "search iphone"
if (preg_match('/\bsearch\b\s+(.+)/', $cmd, $m)) {
  $q = trim($m[1]);
  header("Location: /demo_u1/sdp-electroshop/user/products.php?q=" . urlencode($q));
  exit;
}

// 4) "check order 14" or "order status 14"
if (preg_match('/\b(order|status)\b.*\b(\d+)\b/', $cmd, $m)) {
  $oid = (int)$m[2];
  // verify belongs to user
  $st = $conn->prepare("SELECT id FROM orders WHERE id=? AND user_id=? LIMIT 1");
  $st->bind_param("ii", $oid, $uid);
  $st->execute();
  $ok = $st->get_result()->fetch_assoc();
  if ($ok){
    header("Location: /demo_u1/sdp-electroshop/user/order_view.php?id=" . $oid);
  } else {
    header("Location: /demo_u1/sdp-electroshop/user/orders.php?err=" . urlencode("Order not found"));
  }
  exit;
}

// 5) "add product 12 quantity 2" OR "add 12 qty 2"
if (preg_match('/\badd\b.*\b(product)?\s*(\d+)\b.*\b(qty|quantity)\b\s*(\d+)/', $cmd, $m)) {
  $pid = (int)$m[2];
  $qty = (int)$m[4];
  if ($qty <= 0) $qty = 1;

  $st = $conn->prepare("SELECT id, stock_qty, status FROM products WHERE id=? LIMIT 1");
  $st->bind_param("i", $pid);
  $st->execute();
  $p = $st->get_result()->fetch_assoc();

  if ($p && $p['status'] === 'active') {
    $stock = (int)$p['stock_qty'];
    $current = (int)($_SESSION['cart'][$pid] ?? 0);
    $newQty = $current + $qty;
    if ($newQty > $stock) $newQty = $stock;
    if ($newQty <= 0) $newQty = 1;
    $_SESSION['cart'][$pid] = $newQty;
    header("Location: /demo_u1/sdp-electroshop/user/cart.php?msg=" . urlencode("Added to cart via voice"));
  } else {
    header("Location: /demo_u1/sdp-electroshop/user/products.php?err=" . urlencode("Product not available"));
  }
  exit;
}

// 6) "wishlist product 12" or "add to wishlist 12"
if (preg_match('/\b(wishlist|wish list)\b.*\b(\d+)\b/', $cmd, $m)) {
  $pid = (int)$m[2];
  $st = $conn->prepare("INSERT IGNORE INTO wishlists(user_id, product_id) VALUES(?,?)");
  $st->bind_param("ii", $uid, $pid);
  $st->execute();
  header("Location: /demo_u1/sdp-electroshop/user/wishlist.php?msg=" . urlencode("Added to wishlist via voice"));
  exit;
}

// fallback
header("Location: /demo_u1/sdp-electroshop/user/products.php?err=" . urlencode("Voice command not recognized: ".$cmd));
exit;
