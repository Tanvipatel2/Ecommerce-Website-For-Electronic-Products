
<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

function current_user_id(): int {
  if (isset($_SESSION['uid'])) return (int)$_SESSION['uid'];
  if (isset($_SESSION['user_id'])) return (int)$_SESSION['user_id'];
  return 0;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$uid  = current_user_id();
$q    = trim($_GET['q'] ?? '');
$cat  = (int)($_GET['cat'] ?? 0);
$min  = ($_GET['min'] ?? '') !== '' ? (float)$_GET['min'] : null;
$max  = ($_GET['max'] ?? '') !== '' ? (float)$_GET['max'] : null;

/**
 * ✅ IMPORTANT CHANGE:
 * Default sort is RANDOM so products don't appear category-wise/grouped.
 * If user explicitly selects sorting (price/name), we respect it.
 */
$sort = $_GET['sort'] ?? 'rand';

$msg = "";
$err = "";

/* ---------- Helpers ---------- */
function inr($n): string {
  $n = (float)$n;
  $s = number_format($n, 2, '.', ',');
  return preg_replace('/\.00$/', '', $s);
}
function clamp($v, $a, $b){ return max($a, min($b, $v)); }
function stars_text($rating): string {
  $rating = clamp((float)$rating, 0, 5);
  $full = (int)floor($rating);
  $half = (($rating - $full) >= 0.5) ? 1 : 0;
  $empty = 5 - $full - $half;

  $out = str_repeat("★", $full);
  if ($half) $out .= "★";
  $out .= str_repeat("☆", $empty);
  return $out;
}
function next_delivery_label(): string {
  $ts = strtotime("next monday");
  return date("D, M j", $ts);
}

/* ---------- AJAX wishlist toggle ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === 'wishlist_toggle') {
  header('Content-Type: application/json; charset=utf-8');

  $pid = (int)($_POST['product_id'] ?? 0);
  if ($uid <= 0 || $pid <= 0) {
    echo json_encode(['ok'=>false,'error'=>'Invalid request']);
    exit;
  }

  $chk = $conn->prepare("SELECT 1 FROM wishlists WHERE user_id=? AND product_id=? LIMIT 1");
  $chk->bind_param("ii", $uid, $pid);
  $chk->execute();
  $exists = ($chk->get_result()->num_rows > 0);
  $chk->close();

  if ($exists) {
    $del = $conn->prepare("DELETE FROM wishlists WHERE user_id=? AND product_id=?");
    $del->bind_param("ii", $uid, $pid);
    $del->execute();
    $del->close();
    $state = "removed";
  } else {
    $ins = $conn->prepare("INSERT INTO wishlists (user_id, product_id) VALUES (?, ?)");
    $ins->bind_param("ii", $uid, $pid);
    $ins->execute();
    $ins->close();
    $state = "added";
  }

  $stW = $conn->prepare("SELECT COUNT(*) c FROM wishlists WHERE user_id=?");
  $stW->bind_param("i", $uid);
  $stW->execute();
  $wishlistCount = (int)($stW->get_result()->fetch_assoc()['c'] ?? 0);
  $stW->close();

  echo json_encode(['ok'=>true,'state'=>$state,'wishlistCount'=>$wishlistCount]);
  exit;
}

/* ---------- Add to cart ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_to_cart'])) {
  $pid = (int)($_POST['product_id'] ?? 0);
  $qty = (int)($_POST['qty'] ?? 1);

  if ($pid <= 0 || $qty <= 0) {
    $err = "Invalid add to cart request.";
  } else {
    // ✅ IMPORTANT FIX: only allow add if category is active
    $st = $conn->prepare("
      SELECT p.id, p.stock_qty, p.status, p.approval_status, c.is_active AS cat_active
      FROM products p
      JOIN categories c ON c.id = p.category_id
      WHERE p.id=? LIMIT 1
    ");
    $st->bind_param("i", $pid);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();
    $st->close();

    if (
      !$p ||
      $p['status'] !== 'active' ||
      ($p['approval_status'] ?? '') !== 'approved' ||
      (int)($p['cat_active'] ?? 0) !== 1
    ) {
      $err = "Product not available.";
    } else {
      $stock   = (int)$p['stock_qty'];
      $current = (int)($_SESSION['cart'][$pid] ?? 0);
      $newQty  = $current + $qty;
      if ($newQty > $stock) $newQty = $stock;
      if ($newQty <= 0) $newQty = 1;

      $_SESSION['cart'][$pid] = $newQty;
      $msg = "Added to cart.";
    }
  }
}

/* ---------- Categories ---------- */
$allCats = [];
$catsRes = $conn->query("SELECT id, name FROM categories WHERE is_active=1 ORDER BY name ASC");
while($c = $catsRes->fetch_assoc()){
  $allCats[] = $c;
}
$catsRes->free();

function find_cat_id(array $cats, array $keywords): int {
  foreach ($cats as $c) {
    $name = mb_strtolower(trim($c['name'] ?? ''));
    $ok = true;
    foreach ($keywords as $kw) {
      $kw = mb_strtolower($kw);
      if ($kw !== '' && mb_strpos($name, $kw) === false) { $ok = false; break; }
    }
    if ($ok) return (int)$c['id'];
  }
  return 0;
}

$shopCats = [
  "Mobile"               => find_cat_id($allCats, ["mobile"]) ?: find_cat_id($allCats, ["mobiles"]) ?: find_cat_id($allCats, ["phone"]),
  "Computers & Monitors" => find_cat_id($allCats, ["computer"]) ?: find_cat_id($allCats, ["laptop"]) ?: find_cat_id($allCats, ["monitor"]),
  "Wearables"            => find_cat_id($allCats, ["wearable"]) ?: find_cat_id($allCats, ["watch"]),
  "Accessories"          => find_cat_id($allCats, ["accessor"]) ?: find_cat_id($allCats, ["headphone"]) ?: find_cat_id($allCats, ["charger"]),
  "Support"              => 0,
];

/* ---------- New Arrivals ---------- */
$newArrivals = [];
$stN = $conn->prepare("
  SELECT p.id, p.name, p.price, p.image_path
  FROM products p
  JOIN categories c ON c.id = p.category_id
  WHERE p.status='active'
    AND p.stock_qty > 0
    AND p.approval_status='approved'
    AND c.is_active=1
  ORDER BY p.id DESC
  LIMIT 4
");
$stN->execute();
$rsN = $stN->get_result();
while($r = $rsN->fetch_assoc()){
  $newArrivals[] = $r;
}
$stN->close();

/* ---------- Product query filters ---------- */
$where  = " WHERE p.status='active' AND p.stock_qty > 0 AND p.approval_status='approved' AND c.is_active=1 ";
$params = [];
$types  = "";

if ($q !== "") {
  $where .= " AND (p.name LIKE ? OR p.brand LIKE ?) ";
  $like = "%".$q."%";
  $params[] = $like; $params[] = $like;
  $types .= "ss";
}
if ($cat > 0) {
  $where .= " AND p.category_id=? ";
  $params[] = $cat;
  $types .= "i";
}
if ($min !== null) {
  $where .= " AND p.price >= ? ";
  $params[] = $min;
  $types .= "d";
}
if ($max !== null) {
  $where .= " AND p.price <= ? ";
  $params[] = $max;
  $types .= "d";
}

/**
 * ✅ IMPORTANT CHANGE:
 * default (and "new") now RANDOM to avoid category grouping.
 * user-selected sorts still work.
 */
$order = " ORDER BY RAND() ";
if ($sort === 'price_asc')  $order = " ORDER BY p.price ASC ";
if ($sort === 'price_desc') $order = " ORDER BY p.price DESC ";
if ($sort === 'name')       $order = " ORDER BY p.name ASC ";
if ($sort === 'rand' || $sort === 'random' || $sort === 'new') $order = " ORDER BY RAND() ";

$sql = "
  SELECT p.*, c.name AS category_name, u.name AS vendor_name
  FROM products p
  JOIN categories c ON c.id=p.category_id
  JOIN users u ON u.id=p.vendor_id
  $where
  $order
  LIMIT 60
";
$stmt = $conn->prepare($sql);
if (!empty($params)) $stmt->bind_param($types, ...$params);
$stmt->execute();
$rows = $stmt->get_result();

$cartCount = array_sum($_SESSION['cart']);

/* ---------- Wishlist count + ids ---------- */
$wishlistCount = 0;
$wishSet = [];
if ($uid > 0) {
  $stW = $conn->prepare("SELECT COUNT(*) c FROM wishlists WHERE user_id=?");
  $stW->bind_param("i", $uid);
  $stW->execute();
  $wishlistCount = (int)($stW->get_result()->fetch_assoc()['c'] ?? 0);
  $stW->close();

  $stIds = $conn->prepare("SELECT product_id FROM wishlists WHERE user_id=?");
  $stIds->bind_param("i", $uid);
  $stIds->execute();
  $rs = $stIds->get_result();
  while($r = $rs->fetch_assoc()){
    $wishSet[(int)$r['product_id']] = true;
  }
  $stIds->close();
}

$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>ElectroCart • Products</title>

  <style>
    :root{
      --bg:#f6f8fc;
      --text:#0b1220;
      --muted:rgba(11,18,32,.64);
      --line:rgba(11,18,32,.12);
      --shadow:0 18px 50px rgba(15,23,42,.12);
      --accent:#2563eb;
      --accent2:#7c3aed;
      --good:#16a34a;
      --bad:#ef4444;
      --r:20px;

      --heroBg:#ffffff;
      --amazonYellow:#ffd814;
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;color:var(--text);
      font-family: ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,Arial;
      background:
        radial-gradient(900px 500px at 10% 15%, rgba(37,99,235,.12), transparent 60%),
        radial-gradient(800px 520px at 90% 25%, rgba(124,58,237,.10), transparent 60%),
        linear-gradient(180deg, var(--bg), #ffffff);
      overflow-x:hidden;
    }

    .wrap{max-width:none;width:100%;margin:0;padding:18px 16px 24px}

    .mainContainer{
      margin-top:14px;
      border:1px solid var(--line);
      border-radius:var(--r);
      background:rgba(255,255,255,.85);
      box-shadow:var(--shadow);
      padding:16px;
    }

    .muted{color:var(--muted)}
    .msg{
      margin-top:10px;border-radius:14px;padding:10px 12px;
      border:1px solid var(--line);background:rgba(255,255,255,.70);
      font-size:13.5px;
    }
    .msg.ok{border-color:rgba(22,163,74,.25)} .msg.ok b{color:var(--good)}
    .msg.err{border-color:rgba(239,68,68,.25)} .msg.err b{color:var(--bad)}

    .btn{
      cursor:pointer;border:0;padding:12px 14px;border-radius:16px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));color:#fff;
      text-decoration:none;display:inline-flex;align-items:center;gap:10px;justify-content:center;
      white-space:nowrap;
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.02)}
    .btn.ghost{
      background:rgba(255,255,255,.85);
      color:var(--text);
      border:1px solid var(--line);
      font-weight:900;
    }
    .btn.small{padding:10px 12px;border-radius:14px;font-weight:1000;font-size:12px}

    /* New Arrivals (unchanged) */
    .newArrWrap{margin-top:14px;border:0;background:transparent;box-shadow:none;overflow:visible;}
    .newArrTop{display:flex;align-items:center;justify-content:flex-start;gap:12px;flex-wrap:wrap;padding:0 0 10px 0;border:0;background:transparent;}
    .newArrTitle{font-weight:1000;letter-spacing:.2px;display:flex;align-items:center;gap:10px;color:rgba(11,18,32,.92);}
    .newArrBadge{
      font-size:12px;font-weight:1000;padding:6px 10px;border-radius:999px;
      border:1px solid rgba(11,18,32,.18);background:rgba(255,255,255,.9);color:rgba(0, 0, 0, 0.95);
    }
    .hero{position:relative;width:min(980px, 100%);height:340px;margin:0 auto;border-radius:22px;background:var(--heroBg);overflow:hidden;border:1px solid rgba(11,18,32,.12);box-shadow:none;}
    @media(max-width:800px){ .hero{height:420px} }
    .slides{position:absolute;inset:0;}
    .slide{position:absolute;inset:0;display:grid;grid-template-columns: 1.15fr 0.95fr;gap:10px;align-items:center;padding:22px;opacity:0;transform:translateX(18px);transition:opacity .55s ease, transform .55s ease;pointer-events:none;}
    @media(max-width:800px){ .slide{grid-template-columns:1fr; padding:18px} }
    .slide.active{opacity:1;transform:translateX(0);pointer-events:auto;}
    .heroLeft h3{margin:0 0 8px;font-size:38px;line-height:1.05;letter-spacing:-.5px;font-weight:1000;color:rgba(0,0,0,.95);}
    .heroPrice{margin:6px 0 10px;font-weight:1000;font-size:16px;color:rgba(0,0,0,.88);}
    .heroSub{font-size:12.8px;color:rgba(0,0,0,.72);line-height:1.55;max-width:520px;}
    .heroBtns{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
    .heroRight{display:flex;justify-content:center;align-items:center;}
    .heroImg{width:min(420px, 100%);height:240px;border-radius:20px;border:0 !important;background:transparent !important;box-shadow:none !important;display:flex;align-items:center;justify-content:center;overflow:visible;}
    .heroImg img{width:min(420px, 100%);height:240px;object-fit:contain;padding:0 !important;display:block;background:transparent !important;border-radius:0;filter:none;}
    .heroNav{position:absolute;right:14px;bottom:14px;display:flex;gap:10px;align-items:center;z-index:5;}
    .heroBtn{width:36px;height:36px;border-radius:999px;border:1px solid rgba(11,18,32,.18);background:rgba(255,255,255,.95);cursor:pointer;display:inline-flex;align-items:center;justify-content:center;transition:transform .15s ease, filter .15s ease;}
    .heroBtn:hover{transform:translateY(-1px);filter:brightness(1.02)}
    .heroBtn svg{width:18px;height:18px;stroke:rgba(11,18,32,.85);fill:none;stroke-width:2}
    .dots{position:absolute;left:14px;bottom:16px;display:flex;gap:8px;z-index:5;}
    .dot{width:8px;height:8px;border-radius:999px;background:rgba(11,18,32,.20);border:1px solid rgba(11,18,32,.28);cursor:pointer;transition:transform .15s ease, background .15s ease;}
    .dot.active{background:rgba(11,18,32,.85);transform:scale(1.2)}

    /* Products */
    .card{margin-top:14px;border:1px solid var(--line);border-radius:var(--r);background:rgba(255,255,255,.92);padding:16px;}
    .products{display:grid;grid-template-columns:repeat(3, minmax(0, 1fr));gap:14px;margin-top:12px;}
    @media(max-width:1100px){.products{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:640px){.products{grid-template-columns:1fr}}

    .p{
      border:1px solid rgba(0,0,0,.08);
      border-radius:18px;
      overflow:hidden;
      background:#fff;
      transition:transform .18s ease, border .18s ease, filter .18s ease;
      position:relative;
      box-shadow:0 2px 10px rgba(0,0,0,.06);
      min-height:400px;
      display:flex;
      flex-direction:column;
    }
    .p:hover{transform:translateY(-2px);border-color:rgba(0,0,0,.14);filter:brightness(1.01)}

    .pHead{position:relative;height:220px;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:14px 14px 0 14px;}
    .pHead img{width:100%;height:200px;object-fit:contain;object-position:center;display:block;padding:0;background:#fff;}

    .p .wishTop{position:absolute;top:12px;right:12px;left:auto !important;z-index:50;pointer-events:auto;}
    .p .wishBtn{
      width:46px;height:46px;border-radius:999px;
      border:1px solid rgba(0,0,0,.18);
      background:rgba(255,255,255,.98);
      display:inline-flex;align-items:center;justify-content:center;
      cursor:pointer;
      box-shadow:0 8px 18px rgba(0,0,0,.18);
      transition:transform .15s ease, filter .15s ease, border-color .15s ease;
    }
    .p .wishBtn:hover{transform:translateY(-1px);filter:brightness(1.02)}
    .p .wishBtn svg{width:22px;height:22px;stroke:rgba(11,18,32,.85);fill:none;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round;pointer-events:none;}
    .p .wishBtn.active{border-color:rgba(239,68,68,.45);background:rgba(239,68,68,.08);}
    .p .wishBtn.active svg{stroke:rgba(239,68,68,1);fill:rgba(239,68,68,1);}

    .pBody{
      padding:12px 14px 16px 14px;
      position:relative;z-index:2;
      display:flex;flex-direction:column;flex:1;
      gap:12px;
    }

    .pName{
      font-weight:850;
      font-size:14px;
      line-height:1.25;
      color:#111;
      display:-webkit-box;
      -webkit-line-clamp:2;
      -webkit-box-orient:vertical;
      overflow:hidden;
      min-height:38px;
    }

    .priceRow{
      display:flex;
      align-items:flex-end;
      gap:6px;
      margin-bottom:10px;
      padding-bottom:2px;
    }
    .ccy{font-size:12px;color:#111;font-weight:900}
    .priceBig{font-size:24px;font-weight:950;color:#111;line-height:1}

    .pFoot{margin-top:6px;}

    .cartRow{
      margin-top:auto;
      display:grid;
      grid-template-columns: 112px 1fr;
      gap:14px;
      align-items:center;
    }
    .qtyCounter{
      display:flex;align-items:center;justify-content:space-between;gap:8px;
      border:1px solid rgba(0,0,0,.14);
      border-radius:999px;
      padding:6px;
      background:#fff;
      box-shadow:0 1px 6px rgba(0,0,0,.06);
    }
    .qtyBtn{
      width:32px;height:32px;border-radius:999px;
      border:1px solid rgba(0,0,0,.14);
      background:#fff;
      cursor:pointer;
      font-weight:1000;
      line-height:1;
      display:flex;align-items:center;justify-content:center;
      user-select:none;
    }
    .qtyBtn:hover{filter:brightness(.98)}
    .qtyVal{min-width:28px;text-align:center;font-weight:950;color:#111;font-size:14px}
    .qtyInput{display:none !important;}

    .addCartBtn{
      width:100%;
      border:0;
      border-radius:999px;
      padding:10px 12px;
      background:var(--amazonYellow);
      color:#111;
      font-weight:900;
      cursor:pointer;
    }
    .addCartBtn:hover{filter:brightness(.98)}

    /* ✅ clickable overlay (FIXED) */
    .cardLink{
      position:absolute;inset:0;
      z-index:1;
      text-decoration:none;color:inherit;
    }

    /* ✅ Make the image/name/price area "click-through" so link works */
    .pHead, .pBody{
      pointer-events:none;
    }

    /* ✅ But keep real controls clickable */
    .p .wishTop,
    .p form,
    .p button,
    .p input,
    .qtyCounter{
      pointer-events:auto;
      position:relative;
      z-index:2;
    }
  </style>
</head>
<body>

<div class="wrap">

  <?php require_once __DIR__ . "/../partials/header.php"; ?>

  <div class="mainContainer">

    <?php if (!empty($newArrivals)): ?>
      <div class="newArrWrap" id="newArrWrap" aria-label="New Arrivals">
        <div class="newArrTop">
          <div class="newArrTitle">
            <span class="newArrBadge">New Arrival</span>
          </div>
        </div>

        <div class="hero" id="hero">
          <div class="slides" id="slides">
            <?php foreach($newArrivals as $idx => $na): ?>
              <?php
                $naId = (int)$na['id'];
                $naName = (string)($na['name'] ?? '');
                $naPrice = (float)($na['price'] ?? 0);
                $img = $logoPath;

if (!empty($na['image_path'])) {
    $img = "/demo_u1/sdp-electroshop/" . ltrim($na['image_path'], '/');
}
              ?>
              <div class="slide <?= $idx===0 ? 'active' : '' ?>" data-idx="<?= (int)$idx ?>">
                <div class="heroLeft">
                  <h3><?= e($naName) ?></h3>
                  <div class="heroPrice">Starting at <b>INR <?= number_format($naPrice, 2) ?></b></div>
                  <div class="heroSub">Newly added by vendor. Tap <b>Buy</b> to view full details and purchase.</div>
                  <div class="heroBtns">
                    <a class="btn small" href="/demo_u1/sdp-electroshop/user/product_view.php?id=<?= $naId ?>">Buy</a>
                  </div>
                </div>
                <div class="heroRight">
                  <div class="heroImg">
                    <img src="<?= e($img) ?>" alt="<?= e($naName) ?>">
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>

          <div class="dots" id="heroDots" aria-label="Slide dots">
            <?php foreach($newArrivals as $idx => $na): ?>
              <button class="dot <?= $idx===0 ? 'active' : '' ?>" type="button" data-go="<?= (int)$idx ?>" aria-label="Go to slide <?= (int)($idx+1) ?>"></button>
            <?php endforeach; ?>
          </div>

          <div class="heroNav" aria-label="Slide navigation">
            <button class="heroBtn" type="button" id="heroPrev" aria-label="Previous">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
            </button>
            <button class="heroBtn" type="button" id="heroNext" aria-label="Next">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
            </button>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

    <div class="card">
      <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <div>
          <h2 style="margin:0 0 6px">Products</h2>
          <div class="muted">Tap a product to open details. Add to cart instantly.</div>
        </div>
        <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/cart.php">Go to Cart</a>
      </div>

      <div class="products">
        <?php
          $i=0;
          while($p = $rows->fetch_assoc()):
            $i++;
            $pid = (int)$p['id'];
            $isWished = isset($wishSet[$pid]);

           $name = (string)($p['name'] ?? '');
$price = (float)($p['price'] ?? 0);

$imgSrc = $logoPath;

if (!empty($p['image_path'])) {
    $imgSrc = "/demo_u1/sdp-electroshop/" . ltrim($p['image_path'], '/');
}
            $initialQty = (int)($_SESSION['cart'][$pid] ?? 1);
            if ($initialQty <= 0) $initialQty = 1;
        ?>
          <div class="p">
            <a class="cardLink" href="/demo_u1/sdp-electroshop/user/product_view.php?id=<?= $pid ?>" aria-label="View <?= e($name) ?>"></a>

            <div class="wishTop">
              <button
                class="wishBtn <?= $isWished ? 'active' : '' ?>"
                type="button"
                data-product-id="<?= $pid ?>"
                title="Add to wishlist"
                aria-label="Add to wishlist">
                <svg viewBox="0 0 24 24" aria-hidden="true">
                  <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 1 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"></path>
                </svg>
              </button>
            </div>

            <div class="pHead">
              <img src="<?= e($imgSrc) ?>" alt="<?= e($name) ?>">
            </div>

            <div class="pBody">
              <div class="pName"><?= e($name) ?></div>

              <div class="priceRow">
                <span class="ccy">INR</span>
                <span class="priceBig"><?= e(inr($price)) ?></span>
              </div>

              <div class="pFoot">
                <form method="post" style="display:block;margin:0">
                  <input type="hidden" name="product_id" value="<?= $pid ?>">

                  <div class="cartRow">
                    <div class="qtyCounter" data-min="1" data-max="99">
                      <button class="qtyBtn" type="button" data-action="dec" aria-label="Decrease quantity">−</button>
                      <div class="qtyVal" aria-live="polite"><?= (int)$initialQty ?></div>
                      <button class="qtyBtn" type="button" data-action="inc" aria-label="Increase quantity">+</button>
                    </div>

                    <input class="qtyInput" type="hidden" name="qty" value="<?= (int)$initialQty ?>">
                    <button class="addCartBtn" type="submit" name="add_to_cart">Add to cart</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
        <?php endwhile; ?>

        <?php if ($i === 0): ?>
          <div class="muted" style="padding:14px">No products found.</div>
        <?php endif; ?>
      </div>
    </div>

  </div><!-- /mainContainer -->

  <?php require_once __DIR__ . "/../partials/footer.php"; ?>

<script>
  // ✅ New Arrivals auto scroll
  (function(){
    function init(){
      const hero = document.getElementById('hero');
      const slides = document.querySelectorAll('#slides .slide');
      const dots = document.querySelectorAll('#heroDots .dot');
      const prev = document.getElementById('heroPrev');
      const next = document.getElementById('heroNext');
      if (!hero || !slides.length) return;

      let idx = 0;
      let timer = null;
      let paused = false;
      const delay = 3000;

      function setActive(i){
        idx = (i + slides.length) % slides.length;
        slides.forEach((s, n) => s.classList.toggle('active', n === idx));
        dots.forEach((d, n) => d.classList.toggle('active', n === idx));
      }

      function stop(){
        if (timer) clearTimeout(timer);
        timer = null;
      }

      function loop(){
        stop();
        timer = setTimeout(() => {
          if (!paused && slides.length > 1) setActive(idx + 1);
          loop();
        }, delay);
      }

      function start(){
        paused = false;
        loop();
      }

      if (prev) prev.addEventListener('click', () => { setActive(idx - 1); start(); });
      if (next) next.addEventListener('click', () => { setActive(idx + 1); start(); });

      dots.forEach(d => {
        d.addEventListener('click', () => {
          const go = parseInt(d.getAttribute('data-go') || "0", 10);
          setActive(go);
          start();
        });
      });

      hero.addEventListener('mouseenter', () => { paused = true; });
      hero.addEventListener('mouseleave', () => { paused = false; });

      document.addEventListener('visibilitychange', () => {
        if (!document.hidden) start();
      });

      start();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  })();

  // Wishlist toggle + update count
  (function(){
    const countEl = document.getElementById('wishlistCount');
    const buttons = document.querySelectorAll('.wishBtn[data-product-id]');
    if (!buttons.length) return;

    buttons.forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.preventDefault();
        e.stopPropagation();

        const pid = btn.getAttribute('data-product-id');
        if (!pid) return;

        btn.disabled = true;

        try{
          const formData = new FormData();
          formData.append('ajax', 'wishlist_toggle');
          formData.append('product_id', pid);

          const r = await fetch(window.location.href, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
          });
          const j = await r.json();

          if (!j || !j.ok) {
            alert(j && j.error ? j.error : 'Wishlist error');
            return;
          }

          if (j.state === 'added') btn.classList.add('active');
          if (j.state === 'removed') btn.classList.remove('active');

          if (countEl && typeof j.wishlistCount !== 'undefined') {
            countEl.textContent = j.wishlistCount;
          }
        }catch(err){
          console.error(err);
          alert('Wishlist error. Please try again.');
        }finally{
          btn.disabled = false;
        }
      });
    });
  })();

  // Quantity counter behavior
  (function(){
    const cards = document.querySelectorAll('.p');
    if (!cards.length) return;

    function clamp(n, a, b){ return Math.max(a, Math.min(b, n)); }

    cards.forEach(card => {
      const counter = card.querySelector('.qtyCounter');
      const valEl = card.querySelector('.qtyVal');
      const input = card.querySelector('input.qtyInput[name="qty"]');

      if (!counter || !valEl || !input) return;

      const min = parseInt(counter.getAttribute('data-min') || "1", 10);
      const max = parseInt(counter.getAttribute('data-max') || "99", 10);

      function setVal(n){
        n = clamp(n, min, max);
        valEl.textContent = String(n);
        input.value = String(n);
      }

      counter.addEventListener('click', (e) => {
        const btn = e.target.closest('button[data-action]');
        if (!btn) return;

        e.preventDefault();
        e.stopPropagation();

        const cur = parseInt(input.value || valEl.textContent || "1", 10) || 1;
        const act = btn.getAttribute('data-action');

        if (act === 'dec') setVal(cur - 1);
        if (act === 'inc') setVal(cur + 1);
      });

      counter.addEventListener('mousedown', (e) => { e.stopPropagation(); });
      counter.addEventListener('touchstart', (e) => { e.stopPropagation(); }, {passive:true});
    });
  })();
</script>

</body>
</html>