<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];

$msg = trim((string)($_GET['msg'] ?? ''));
$err = trim((string)($_GET['err'] ?? ''));

if (isset($_POST['remove_wish'])) {
  $pid = (int)($_POST['product_id'] ?? 0);
  if ($uid > 0 && $pid > 0) {
    $st = $conn->prepare("DELETE FROM wishlists WHERE user_id=? AND product_id=?");
    $st->bind_param("ii", $uid, $pid);
    $st->execute();
  }
  header("Location: /demo_u1/sdp-electroshop/user/wishlist.php?msg=" . urlencode("Removed from wishlist"));
  exit;
}

if (isset($_POST['move_to_cart'])) {
  $pid = (int)($_POST['product_id'] ?? 0);
  $qty = 1;

  if ($uid > 0 && $pid > 0) {
    $st = $conn->prepare("SELECT id, stock_qty, status FROM products WHERE id=? LIMIT 1");
    $st->bind_param("i", $pid);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();

    if ($p && ($p['status'] ?? '') === 'active') {
      $stock = (int)($p['stock_qty'] ?? 0);
      $current = (int)($_SESSION['cart'][$pid] ?? 0);
      $newQty = $current + $qty;
      if ($stock > 0 && $newQty > $stock) $newQty = $stock;
      $_SESSION['cart'][$pid] = max(1, $newQty);

      $rm = $conn->prepare("DELETE FROM wishlists WHERE user_id=? AND product_id=?");
      $rm->bind_param("ii", $uid, $pid);
      $rm->execute();

      header("Location: /demo_u1/sdp-electroshop/user/cart.php?msg=" . urlencode("Moved to cart"));
      exit;
    } else {
      $err = "Product not available.";
    }
  } else {
    $err = "User not found.";
  }
}

$sql = "
  SELECT p.*, c.name AS category_name
  FROM wishlists w
  JOIN products p ON p.id=w.product_id
  JOIN categories c ON c.id=p.category_id
  WHERE w.user_id=?
  ORDER BY w.created_at DESC
";

$st = $conn->prepare($sql);
$st->bind_param("i", $uid);
$st->execute();
$rows = $st->get_result();

$cntSt = $conn->prepare("SELECT COUNT(*) c FROM wishlists WHERE user_id=?");
$cntSt->bind_param("i", $uid);
$cntSt->execute();
$wishlistCount = (int)($cntSt->get_result()->fetch_assoc()['c'] ?? 0);

$cartCount = isset($_SESSION['cart']) ? (int)array_sum($_SESSION['cart']) : 0;
?>

<!doctype html>
<html>
<head>

<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Wishlist • ElectroCart</title>

<style>

:root{
--pageBg1:#f6f8ff;
--pageBg2:#eef2ff;
--pageText:rgba(15,23,42,.92);
--pageMuted:rgba(15,23,42,.62);
--pageLine:rgba(15,23,42,.12);
--pageShadow:0 18px 50px rgba(2,6,23,.10);

--accent:#38bdf8;
--accent2:#8b5cf6;

--good:#16a34a;
--bad:#e11d48;

--r:22px;
}

*{box-sizing:border-box}

html, body{height:100%}

body{
margin:0;
min-height:100vh;
color:var(--pageText);
font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;

background:
radial-gradient(900px 520px at 15% 18%, rgba(56,189,248,.20), transparent 60%),
radial-gradient(800px 560px at 85% 22%, rgba(139,92,246,.16), transparent 60%),
linear-gradient(180deg,var(--pageBg1),var(--pageBg2));

display:flex;
flex-direction:column;
}

.wrap{
width:100%;
max-width:none;
margin:0;
padding:14px 16px 40px;
flex:1;
}

.card{
margin-top:14px;
border:1px solid var(--pageLine);
border-radius:var(--r);
background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
box-shadow:var(--pageShadow);
backdrop-filter:blur(14px);
padding:16px;
}

.msg{
margin-top:10px;
border-radius:16px;
padding:12px 12px;
border:1px solid rgba(15,23,42,.12);
background:rgba(255,255,255,.70);
font-size:13.5px;
box-shadow:0 10px 30px rgba(2,6,23,.06);
}

.msg.ok{border-color:rgba(22,163,74,.25)}
.msg.err{border-color:rgba(225,29,72,.25)}

.grid{
display:grid;
grid-template-columns:repeat(3,minmax(0,1fr));
gap:14px;
margin-top:12px
}

@media(max-width:980px){
.grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}

@media(max-width:640px){
.grid{grid-template-columns:1fr}
}

.p{
border:1px solid rgba(15,23,42,.10);
border-radius:24px;
overflow:hidden;
background:rgba(255,255,255,.80);
box-shadow:0 10px 30px rgba(2,6,23,.06);
}

.pHead{
height:180px;
background:rgba(2,6,23,.03);

display:flex;
align-items:center;
justify-content:center;
padding:10px;
}

.pHead img{

width:100%;
height:100%;

object-fit:contain;   /* ✅ FULL IMAGE VISIBLE */
object-position:center;

}

.pBody{padding:14px}

.pName{font-weight:1000}

.sub{
color:var(--pageMuted);
font-size:12.5px;
margin-top:6px
}

.row{
display:flex;
justify-content:space-between;
gap:10px;
align-items:center;
margin-top:12px;
flex-wrap:wrap
}

.btn{
cursor:pointer;
border:0;
padding:10px 12px;
border-radius:16px;
font-weight:1000;

background:linear-gradient(90deg,var(--accent),var(--accent2));
color:#ffffff;

text-decoration:none;

box-shadow:0 10px 24px rgba(2,6,23,.10);

transition:transform .15s ease, filter .15s ease;

display:inline-flex;
align-items:center;
justify-content:center;

white-space:nowrap;
}

.btn:hover{
transform:translateY(-1px);
filter:brightness(1.02)
}

.btn.ghost{
background:rgba(255,255,255,.74);
color:var(--pageText);
border:1px solid rgba(15,23,42,.12);
box-shadow:0 10px 24px rgba(2,6,23,.06);
}

form{margin:0}

</style>
</head>

<body class="lightPage">

<?php require_once __DIR__ . "/../partials/header.php"; ?>

<div class="wrap">

<div class="card">

<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-end">

<div>
<h2 style="margin:0 0 6px">Wishlist</h2>
<div class="sub">Saved items you want to buy later.</div>
</div>

<div class="sub">
Total: <b><?= (int)$wishlistCount ?></b>
</div>

</div>

<?php if ($msg): ?>
<div class="msg ok"><?= e($msg) ?></div>
<?php endif; ?>

<?php if ($err): ?>
<div class="msg err"><?= e($err) ?></div>
<?php endif; ?>

<div class="grid">

<?php $i=0; while($p = $rows->fetch_assoc()): $i++; ?>

<div class="p">

<div class="pHead">

<?php if (!empty($p['image_path'])): ?>

<img src="/demo_u1/sdp-electroshop/<?= e($p['image_path']) ?>" alt="">

<?php endif; ?>

</div>

<div class="pBody">

<div class="pName"><?= e($p['name']) ?></div>

<div class="sub">
<?= e($p['category_name']) ?> • ₹ <?= number_format((float)$p['price'],2) ?>
</div>

<div class="row">

<a class="btn ghost" href="/demo_u1/sdp-electroshop/user/product_view.php?id=<?= (int)$p['id'] ?>">View</a>

<form method="post">
<input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
<button class="btn" name="move_to_cart" type="submit">Move to Cart</button>
</form>

<form method="post">
<input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
<button class="btn ghost" name="remove_wish" type="submit">Remove</button>
</form>

</div>

</div>

</div>

<?php endwhile; ?>

<?php if ($i===0): ?>
<div class="sub" style="padding:14px">No items in wishlist yet.</div>
<?php endif; ?>

</div>
</div>
</div>

<?php require_once __DIR__ . "/../partials/footer.php"; ?>

</body>
</html>