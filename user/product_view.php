<?php
// user/product_view.php ✅ add partials/header.php + partials/footer.php + full screen (NO structure change)
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

/** ✅ Support both $conn and $db from db.php */
$conn = $conn ?? ($db ?? null);
if (!$conn) { die("DB connection not found. Check config/db.php"); }

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(404); echo "Not found"; exit; }

$msg=""; $err="";

$stmt = $conn->prepare("
  SELECT p.*, c.name AS category_name, u.name AS vendor_name
  FROM products p
  JOIN categories c ON c.id=p.category_id
  JOIN users u ON u.id=p.vendor_id
  WHERE p.id=? AND p.status='active'
  LIMIT 1
");
$stmt->bind_param("i", $id);
$stmt->execute();
$p = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$p) { http_response_code(404); echo "Not found"; exit; }

/** Add to cart */
if (isset($_POST['add_to_cart'])) {
  $qty = (int)($_POST['qty'] ?? 1);
  if ($qty <= 0) $qty = 1;

  $stock = (int)$p['stock_qty'];
  if ($stock <= 0) $err = "Out of stock.";
  else {
    $current = (int)($_SESSION['cart'][$id] ?? 0);
    $newQty = $current + $qty;
    if ($newQty > $stock) $newQty = $stock;
    $_SESSION['cart'][$id] = $newQty;
    $msg = "Added to cart.";
  }
}

/** Add to wishlist */
if (isset($_POST['add_to_wishlist'])) {
  $uid = (int)($_SESSION['uid'] ?? ($_SESSION['user_id'] ?? 0));
  if ($uid <= 0) $err = "Invalid wishlist request.";
  else {
    $chk = $conn->prepare("SELECT 1 FROM wishlists WHERE user_id=? AND product_id=? LIMIT 1");
    $chk->bind_param("ii", $uid, $id);
    $chk->execute();
    if ($chk->get_result()->num_rows > 0) $msg = "Already in wishlist.";
    else {
      $ins = $conn->prepare("INSERT INTO wishlists (user_id, product_id) VALUES (?, ?)");
      $ins->bind_param("ii", $uid, $id);
      $ins->execute();
      $ins->close();
      $msg = "Added to wishlist.";
    }
    $chk->close();
  }
}

/* ✅ header counters */
$cartCount = array_sum($_SESSION['cart']);
$wishlistCount = 0;
$uidForCounts = (int)($_SESSION['uid'] ?? ($_SESSION['user_id'] ?? 0));
if ($uidForCounts > 0) {
  $stW = $conn->prepare("SELECT COUNT(*) c FROM wishlists WHERE user_id=?");
  $stW->bind_param("i", $uidForCounts);
  $stW->execute();
  $wishlistCount = (int)($stW->get_result()->fetch_assoc()['c'] ?? 0);
  $stW->close();
}
$q = trim($_GET['q'] ?? ''); // safe for header search

/**
 * ✅ Better readable Description:
 * - convert lines into sections
 * - add spacing, bigger font, more padding, comfortable line-height
 */
$rawDesc = trim((string)($p['description'] ?? ''));
$specs = [];
$descLines = [];

if ($rawDesc !== '') {
  $lines = preg_split("/\R/u", $rawDesc);
  foreach ($lines as $ln) {
    $ln = trim($ln);
    if ($ln === '') continue;

    if (preg_match('/^([A-Za-z0-9 \-\(\)\/\.\+]{2,60})\s*:\s*(.+)$/u', $ln, $m)) {
      $k = trim($m[1]); $v = trim($m[2]);
      if ($k !== '' && $v !== '') { $specs[] = ['k'=>$k, 'v'=>$v]; continue; }
    }
    $descLines[] = $ln;
  }
}

$sections = [];
$current = "Overview";
$sections[$current] = ['title'=>$current,'items'=>[],'paras'=>[]];

function clean_heading($t){
  $t = trim($t);
  $t = preg_replace('/^[\-\*\•\–\—\➤\►\▪\●\◦\✅\⭐\🔥\📸\🔋\🛡️\🔒\⚡\📶\🎮\🎥\🖥️\📱\📌\👉\➡️\🔸\🔹]+\s*/u','',$t);
  return trim(rtrim($t, ":"));
}
function is_heading($t){
  $t2 = clean_heading($t);
  if ($t2 === '') return false;
  if (mb_substr(trim($t), -1) === ':') return true;
  $len = mb_strlen($t2);
  if ($len >= 5 && $len <= 55 && !preg_match('/[\.!?]$/u',$t2)) return true;
  return false;
}

foreach ($descLines as $ln) {
  $t = trim($ln);
  $isBullet = (bool)preg_match('/^(\-|\*|•|·|–|—|➤|►|▪|●|◦)\s+/u', $t) || (bool)preg_match('/^[\p{So}\p{Sk}]\s+/u', $t);

  if (!$isBullet && is_heading($t)) {
    $title = clean_heading($t);
    if ($title === '') $title = "Overview";
    $current = $title;
    if (!isset($sections[$current])) $sections[$current] = ['title'=>$current,'items'=>[],'paras'=>[]];
    continue;
  }

  $clean = preg_replace('/^(\-|\*|•|·|–|—|➤|►|▪|●|◦)\s+/u','',$t);
  $clean = trim($clean);

  if ($isBullet || mb_strlen($clean) <= 160) {
    if ($clean !== '') $sections[$current]['items'][] = $clean;
  } else {
    $sections[$current]['paras'][] = $t;
  }
}

$hasAny = false;
foreach ($sections as $s) { if (!empty($s['items']) || !empty($s['paras'])) { $hasAny=true; break; } }

/** ✅ safer product image url (prevents broken path) */
function product_img_url($raw){
  $raw = trim((string)$raw);
  if ($raw === '') return '';
  if (preg_match('~^https?://~i', $raw)) return $raw;
  if (strpos($raw, '/') === 0) return $raw;
  if (strpos($raw, 'public/uploads/products/') === 0) return "/demo_u1/sdp-electroshop/" . $raw;
  if (strpos($raw, 'uploads/products/') === 0) return "/demo_u1/sdp-electroshop/public/" . $raw;
  return "/demo_u1/sdp-electroshop/public/uploads/products/" . ltrim($raw, '/');
}
$imgUrl = product_img_url($p['image_path'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title><?= e($p['name']) ?> • SDP ElectroShop</title>

  <style>
    :root{
      --bg:#f5f7fb;
      --bg2:#eef2ff;
      --card:#ffffff;
      --text:#0f172a;
      --muted:#64748b;
      --line:#e5e7eb;
      --soft:#f1f5f9;

      --accent:#2563eb;
      --accent2:#06b6d4;

      --good:#16a34a;
      --bad:#e11d48;

      --r:18px;
      --shadow: 0 14px 40px rgba(2,6,23,.10);
    }

    *{box-sizing:border-box}
    body{
      margin:0; min-height:100vh;
      font-family: system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
      color:var(--text);
      background:
        radial-gradient(900px 500px at 15% 10%, rgba(37,99,235,.10), transparent 60%),
        radial-gradient(900px 500px at 85% 0%, rgba(6,182,212,.10), transparent 60%),
        linear-gradient(180deg, var(--bg), var(--bg2));
    }

    /* ✅ FULL SCREEN CONTAINER */
    .page{width:100%; padding: 16px 18px 40px;}
    .shell{width:100%; max-width:none; margin:0;}

    .crumbs{
      display:flex; gap:10px; flex-wrap:wrap; align-items:center;
      font-size:13px; color:var(--muted);
      margin: 10px 0 14px;
      padding: 0 6px;
    }
    .crumbs a{color:var(--muted); text-decoration:none}
    .crumbs a:hover{color:var(--accent); text-decoration:underline}

    .card{
      width:100%;
      background:var(--card);
      border:1px solid var(--line);
      border-radius: var(--r);
      box-shadow: var(--shadow);
      overflow:hidden;
    }

    .grid{
      display:grid;
      grid-template-columns: 1.15fr .85fr;
      gap: 0;
    }
    @media(max-width: 980px){ .grid{grid-template-columns:1fr} }

    .left{padding: 18px; border-right:1px solid var(--line)}
    @media(max-width: 980px){ .left{border-right:0; border-bottom:1px solid var(--line)} }
    .right{padding: 18px; background: linear-gradient(180deg, #ffffff, #fbfdff)}

    .imgBox{
      width:100%;
      border:1px solid var(--line);
      background: var(--soft);
      border-radius: 16px;
      overflow:hidden;
      display:flex;
      align-items:center;
      justify-content:center;
      padding: 12px;
      min-height: 420px;
    }
    .imgBox img{
      width:100%;
      max-width: 900px;
      height: 400px;
      object-fit: contain;
      display:block;
      image-rendering: -webkit-optimize-contrast;
      image-rendering: crisp-edges;
    }
    @media(max-width: 980px){
      .imgBox{min-height: 320px}
      .imgBox img{height: 300px; max-width: 100%}
    }

    .h1{margin:14px 0 0;font-size:24px;line-height:1.25;font-weight:1000}
    .meta{margin-top:6px;color:var(--muted);font-size:13.5px}

    .pillRow{display:flex; gap:10px; flex-wrap:wrap; margin-top:12px}
    .pill{
      border:1px solid var(--line);
      background: var(--soft);
      border-radius: 999px;
      padding: 8px 10px;
      font-size: 12.5px;
      color: var(--text);
    }

    .section{ margin-top: 18px; border-top:1px solid var(--line); padding-top: 14px; }
    .sectionTitle{ font-size: 16px; font-weight: 1000; margin: 0 0 14px; }

    .descGrid{
      width:100%;
      display:grid;
      grid-template-columns: 1.15fr .85fr;
      gap: 18px;
      align-items: start;
    }
    @media(max-width: 980px){ .descGrid{grid-template-columns:1fr} }

    .box{
      width:100%;
      border:1px solid var(--line);
      border-radius: 16px;
      background: #fff;
      padding: 18px;
      min-width: 0;
    }

    .secList{display:flex; flex-direction:column; gap:16px; width:100%}
    .secCard{
      border:1px solid var(--line);
      background:#fff;
      border-radius: 14px;
      overflow:hidden;
    }
    .secCardHead{
      padding: 12px 14px;
      background: linear-gradient(180deg, var(--soft), #ffffff);
      border-bottom:1px solid var(--line);
      font-weight: 1000;
      font-size: 14.5px;
      letter-spacing:.2px;
    }
    .secCardBody{ padding: 14px 16px; }

    .secItems{
      margin:0;
      padding-left: 18px;
      line-height: 1.85;
      font-size: 15px;
    }
    .secItems li{margin: 8px 0}

    .secPara{
      margin:0;
      line-height: 1.9;
      font-size: 15px;
      white-space:pre-line;
    }
    .secPara + .secPara{ margin-top: 10px; }

    .specTable{
      width:100%;
      border-collapse: separate;
      border-spacing: 0;
      border-radius: 12px;
      border:1px solid var(--line);
      overflow:hidden;
      table-layout: fixed;
    }
    .specTable td{
      padding: 12px 12px;
      border-bottom:1px solid var(--line);
      vertical-align: top;
      font-size: 14px;
      word-wrap: break-word;
      overflow-wrap: anywhere;
    }
    .specTable tr:last-child td{border-bottom:0}
    .specTable td:first-child{
      width: 42%;
      color: var(--muted);
      background: var(--soft);
      font-weight: 900;
    }

    .price{font-size:28px;font-weight:1000;margin-top:2px}
    .stock{margin-top:6px;font-size:13.5px;color:var(--muted)}
    .msg{
      margin-top:12px;border-radius: 14px;padding: 10px 12px;
      border:1px solid var(--line);background:#fff;font-size:13.5px
    }
    .msg.ok{border-color: rgba(22,163,74,.25); background: rgba(22,163,74,.06)}
    .msg.ok b{color: var(--good)}
    .msg.err{border-color: rgba(225,29,72,.25); background: rgba(225,29,72,.06)}
    .msg.err b{color: var(--bad)}

    .buyBox{
      border:1px solid var(--line);
      border-radius: 16px;
      background: #fff;
      padding: 14px;
      position: sticky;
      top: 12px;
    }
    @media(max-width: 980px){.buyBox{position:static}}

    .row{display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-top: 12px}
    .qty{
      display:flex; align-items:center;
      border:1px solid var(--line);
      border-radius: 14px;
      overflow:hidden;
      background: #fff;
    }
    .qty label{
      font-size: 13px;color: var(--muted);
      padding: 10px 10px;border-right:1px solid var(--line);
      background: var(--soft);white-space:nowrap;
    }
    .qty input{ width:120px;border:0;outline:0;padding: 10px 10px;font-size: 14px;background: transparent; }

    .btn{
      cursor:pointer;border:0;padding: 12px 14px;border-radius: 14px;
      font-weight: 900;letter-spacing: .2px;
      transition: transform .14s ease, filter .14s ease;
      text-decoration:none;display:inline-flex;align-items:center;justify-content:center;
      gap:10px;white-space:nowrap;
    }
    .btn.primary{background: linear-gradient(90deg, var(--accent), var(--accent2)); color:#fff}
    .btn.primary:hover{transform: translateY(-1px); filter: brightness(1.03)}
    .btn.ghost{background:#fff;color:var(--text);border:1px solid var(--line);font-weight:850}
    .btn.ghost:hover{transform: translateY(-1px); filter: brightness(1.02)}
  </style>
</head>
<body>

<?php require_once __DIR__ . "/../partials/header.php"; ?>

<div class="page">
  <div class="shell">

    <div class="crumbs">
      <a href="/demo_u1/sdp-electroshop/user/products.php">Shop</a>
      <span>›</span>
      <span><?= e($p['category_name']) ?></span>
      <span>›</span>
      <span><?= e($p['name']) ?></span>
    </div>

    <div class="card">
      <div class="grid">

        <!-- LEFT -->
        <div class="left">
          <div class="imgBox">
            <?php if ($imgUrl): ?>
              <img src="<?= e($imgUrl) ?>" alt="<?= e($p['name']) ?>">
            <?php else: ?>
              <div style="color:var(--muted);font-weight:900">No image</div>
            <?php endif; ?>
          </div>

          <h1 class="h1"><?= e($p['name']) ?></h1>
          <div class="meta"><?= e($p['brand']) ?> • <?= e($p['category_name']) ?> • Sold by <?= e($p['vendor_name']) ?></div>

          <div class="pillRow">
            <div class="pill">✅ Secure checkout</div>
            <div class="pill">🚚 Fast delivery</div>
            <div class="pill">↩ Easy returns</div>
          </div>

          <div class="section">
            <h3 class="sectionTitle">Product details</h3>

            <div class="descGrid">
              <!-- Description -->
              <div class="box">
                <?php if ($hasAny): ?>
                  <div class="secList">
                    <?php foreach ($sections as $sec): ?>
                      <?php if (empty($sec['items']) && empty($sec['paras'])) continue; ?>
                      <div class="secCard">
                        <div class="secCardHead"><?= e($sec['title']) ?></div>
                        <div class="secCardBody">
                          <?php if (!empty($sec['items'])): ?>
                            <ul class="secItems">
                              <?php foreach ($sec['items'] as $it): ?>
                                <li><?= e($it) ?></li>
                              <?php endforeach; ?>
                            </ul>
                          <?php endif; ?>

                          <?php if (!empty($sec['paras'])): ?>
                            <?php foreach ($sec['paras'] as $pp): ?>
                              <p class="secPara"><?= e($pp) ?></p>
                            <?php endforeach; ?>
                          <?php endif; ?>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php elseif ($rawDesc !== ''): ?>
                  <p class="secPara"><?= e($rawDesc) ?></p>
                <?php else: ?>
                  <p class="secPara" style="color:var(--muted)">No description added.</p>
                <?php endif; ?>
              </div>

              <!-- Specs -->
              <div class="box">
                <div style="font-weight:1000;margin-bottom:10px">Specifications</div>

                <?php if (!empty($specs)): ?>
                  <table class="specTable" aria-label="Product specifications">
                    <?php foreach ($specs as $sp): ?>
                      <tr>
                        <td><?= e($sp['k']) ?></td>
                        <td><?= e($sp['v']) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </table>
                <?php else: ?>
                  <p class="secPara" style="color:var(--muted)">
                    Add “Key: Value” lines in description (example: RAM: 12 GB) to auto-fill specs.
                  </p>
                <?php endif; ?>
              </div>
            </div>

          </div>
        </div>

        <!-- RIGHT -->
        <div class="right">
          <div class="buyBox">
            <div class="price">₹ <?= number_format((float)$p['price'], 2) ?></div>
            <div class="stock">Stock available: <b><?= (int)$p['stock_qty'] ?></b></div>

            <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
            <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

            <form method="post" class="row">
              <div class="qty">
                <label for="qty">Qty</label>
                <input id="qty" type="number" name="qty" min="1" max="<?= (int)$p['stock_qty'] ?>" value="1">
              </div>

              <button class="btn primary" type="submit" name="add_to_cart">Add to cart</button>
              <button class="btn ghost" type="submit" name="add_to_wishlist">❤ Wishlist</button>
              <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/cart.php">Go to cart</a>
            </form>
          </div>
        </div>

      </div>
    </div>

  </div>
</div>

<?php require_once __DIR__ . "/../partials/footer.php"; ?>

</body>
</html>