<?php
// partials/header.php  ✅ Products.php exact header + ✅ Compare + ✅ Search suggestion image fix

if (session_status() === PHP_SESSION_NONE) session_start();

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

/** ✅ Logo path */
$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";

/**
 * ✅ AJAX: Search Suggestions (type → dropdown list)
 * Call: /sdp-electroshop/partials/header.php?ajax_suggest=1&term=sam
 */
if (isset($_GET['ajax_suggest']) && (int)$_GET['ajax_suggest'] === 1) {
  header('Content-Type: application/json; charset=utf-8');

  $term = trim((string)($_GET['term'] ?? ''));
  if (mb_strlen($term) < 1) {
    echo json_encode(['ok' => true, 'items' => []], JSON_UNESCAPED_SLASHES);
    exit;
  }

  // ✅ Ensure DB connection exists
  if (!isset($conn)) {
    try { require_once __DIR__ . "/../config/db.php"; } catch (Throwable $e) {}
  }
  if (!isset($conn)) {
    echo json_encode(['ok' => false, 'items' => []], JSON_UNESCAPED_SLASHES);
    exit;
  }

  // ✅ helper: check table exists
  $tableExists = function($table) use ($conn){
    try{
      $st = $conn->prepare("SELECT COUNT(*) c
                            FROM INFORMATION_SCHEMA.TABLES
                            WHERE TABLE_SCHEMA = DATABASE()
                              AND TABLE_NAME = ?");
      $st->bind_param("s", $table);
      $st->execute();
      $st->bind_result($c);
      $st->fetch();
      $st->close();
      return ((int)$c) > 0;
    } catch (Throwable $e) {
      return false;
    }
  };

  // ✅ helper: check column exists
  $colExists = function($table, $col) use ($conn){
    try{
      $st = $conn->prepare("SELECT COUNT(*) c
                            FROM INFORMATION_SCHEMA.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE()
                              AND TABLE_NAME = ?
                              AND COLUMN_NAME = ?");
      $st->bind_param("ss", $table, $col);
      $st->execute();
      $st->bind_result($c);
      $st->fetch();
      $st->close();
      return ((int)$c) > 0;
    } catch (Throwable $e) {
      return false;
    }
  };

  // ✅ your real upload folder
  $UPLOAD_BASE = "/demo_u1/sdp-electroshop/public/uploads/products/";

  // ✅ normalize MANY possible formats to correct URL
  $normalizeImg = function($img) use ($UPLOAD_BASE, $logoPath){
    $img = (string)$img;
    $img = trim($img);

    if ($img === '') return $logoPath;

    // convert windows slashes to web slashes
    $img = str_replace("\\", "/", $img);

    // if stored as JSON array/object
    if ($img !== '' && ($img[0] === '[' || $img[0] === '{')) {
      $decoded = json_decode($img, true);
      if (is_array($decoded)) {
        $first = '';
        $iterator = new RecursiveIteratorIterator(new RecursiveArrayIterator($decoded));
        foreach ($iterator as $v) {
          if (is_string($v) && trim($v) !== '') {
            $first = trim($v);
            break;
          }
        }
        if ($first !== '') $img = $first;
      }
    }

    // if stored as "a.jpg,b.jpg" or "a.jpg|b.jpg"
    if (strpos($img, ',') !== false) {
      $parts = array_map('trim', explode(',', $img));
      if (!empty($parts[0])) $img = $parts[0];
    } elseif (strpos($img, '|') !== false) {
      $parts = array_map('trim', explode('|', $img));
      if (!empty($parts[0])) $img = $parts[0];
    }

    $img = trim($img);
    if ($img === '') return $logoPath;

    // allow full URL
    if (preg_match('~^https?://~i', $img)) return $img;

    // already absolute web path
    if (strpos($img, '/') === 0) return $img;

    // if full disk path or contains uploads/products
    if (stripos($img, 'uploads/products/') !== false) {
      $pos = stripos($img, 'uploads/products/');
      $img = substr($img, $pos + strlen('uploads/products/'));
      $img = trim($img, "/");
      if ($img === '') return $logoPath;
      return $UPLOAD_BASE . basename($img);
    }

    // default: take filename only
    $file = basename($img);
    if ($file === '' || $file === '.' || $file === '..') return $logoPath;

    return $UPLOAD_BASE . $file;
  };

  // ✅ fetch image from products table columns
  $getProductImageFromProductsTable = function($productId) use ($conn, $colExists, $normalizeImg) {
    $possibleCols = [
      'main_image','image','image1','image2','image3',
      'thumbnail','thumb','photo','picture','img','image_url','images'
    ];

    $realCols = [];
    foreach ($possibleCols as $c) {
      if ($colExists('products', $c)) $realCols[] = $c;
    }

    if (empty($realCols)) return '';

    $parts = [];
    foreach ($realCols as $c) {
      $parts[] = "NULLIF(`$c`, '')";
    }

    $sql = "SELECT COALESCE(" . implode(", ", $parts) . ") AS img
            FROM products
            WHERE id = ?
            LIMIT 1";

    try{
      $st = $conn->prepare($sql);
      $st->bind_param("i", $productId);
      $st->execute();
      $st->bind_result($img);
      $st->fetch();
      $st->close();

      $img = trim((string)$img);
      if ($img !== '') return $normalizeImg($img);
    } catch (Throwable $e) {}

    return '';
  };

  // ✅ fetch image from product_images table if exists
  $getProductImageFromGalleryTable = function($productId) use ($conn, $tableExists, $colExists, $normalizeImg) {
    if (!$tableExists('product_images')) return '';

    $productIdCol = '';
    foreach (['product_id', 'pid'] as $c) {
      if ($colExists('product_images', $c)) {
        $productIdCol = $c;
        break;
      }
    }
    if ($productIdCol === '') return '';

    $imgCol = '';
    foreach (['image','image_path','image_url','photo','img','file_name','filename','path'] as $c) {
      if ($colExists('product_images', $c)) {
        $imgCol = $c;
        break;
      }
    }
    if ($imgCol === '') return '';

    $orderParts = [];
    foreach (['is_primary','is_cover','sort_order','id'] as $c) {
      if ($colExists('product_images', $c)) $orderParts[] = "`$c` ASC";
    }
    $orderSql = !empty($orderParts) ? implode(', ', $orderParts) : "1";

    $sql = "SELECT `$imgCol` AS img
            FROM product_images
            WHERE `$productIdCol` = ?
              AND NULLIF(`$imgCol`, '') IS NOT NULL
            ORDER BY $orderSql
            LIMIT 1";

    try{
      $st = $conn->prepare($sql);
      $st->bind_param("i", $productId);
      $st->execute();
      $st->bind_result($img);
      $st->fetch();
      $st->close();

      $img = trim((string)$img);
      if ($img !== '') return $normalizeImg($img);
    } catch (Throwable $e) {}

    return '';
  };

  // ✅ price column
  $priceCol = $colExists('products','price')
    ? 'price'
    : ($colExists('products','sale_price')
        ? 'sale_price'
        : ($colExists('products','product_price') ? 'product_price' : null));

  $priceExpr = $priceCol ? "p.`$priceCol` AS price" : "NULL AS price";

  // ✅ status / active filters
  $filters = [];

  if ($colExists('products','is_active')) {
    $filters[] = "p.is_active = 1";
  }

  if ($colExists('products','approval_status') && $colExists('products','status')) {
    $filters[] = "((p.approval_status='approved') OR (p.status='active') OR (p.status='approved'))";
  } elseif ($colExists('products','approval_status')) {
    $filters[] = "p.approval_status='approved'";
  } elseif ($colExists('products','status')) {
    $filters[] = "(p.status='approved' OR p.status='active')";
  }

  if ($colExists('products','is_approved')) {
    $filters[] = "p.is_approved = 1";
  }

  $whereExtra = $filters ? (" AND " . implode(" AND ", $filters)) : "";

  $like  = $term . "%";
  $like2 = "% " . $term . "%";
  $like3 = "%" . $term . "%";

  try {
    $sql = "SELECT p.id, p.name, $priceExpr
            FROM products p
            WHERE (p.name LIKE ? OR p.name LIKE ? OR p.name LIKE ?)
            $whereExtra
            ORDER BY
              CASE
                WHEN p.name LIKE ? THEN 0
                WHEN p.name LIKE ? THEN 1
                ELSE 2
              END,
              p.name ASC
            LIMIT 8";

    $st = $conn->prepare($sql);
    $st->bind_param("sssss", $like, $like2, $like3, $like, $like2);
    $st->execute();
    $st->bind_result($rid, $rname, $rprice);

    $items = [];
    while ($st->fetch()) {
      $pid = (int)$rid;
      $img = '';

      // 1) try products table image
      $img = $getProductImageFromProductsTable($pid);

      // 2) if still empty, try product_images table
      if ($img === '') {
        $img = $getProductImageFromGalleryTable($pid);
      }

      // 3) fallback logo
      if ($img === '') {
        $img = $logoPath;
      }

      $items[] = [
        'id'    => $pid,
        'name'  => (string)$rname,
        'price' => is_null($rprice) ? null : (float)$rprice,
        'img'   => $img,
      ];
    }
    $st->close();

    echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_SLASHES);
    exit;
  } catch (Throwable $e) {
    echo json_encode(['ok' => false, 'items' => []], JSON_UNESCAPED_SLASHES);
    exit;
  }
}

/** ✅ Support both session keys (uid OR user_id) */
$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];

/** ✅ cart count from session */
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];
$cartCount = array_sum($_SESSION['cart']);

/** ✅ current search query (for header search input) */
$q = trim((string)($_GET['q'] ?? ($q ?? '')));

/** ✅ Build Shop dropdown categories like products.php (safe if $conn not available) */
$shopCats = [
  "Mobile"               => 0,
  "Computers & Monitors" => 0,
  "Wearables"            => 0,
  "Accessories"          => 0,
  "Support"              => 0,
];

$wishlistCount = (int)($wishlistCount ?? 0);

if (isset($conn) && $uid > 0) {
  try {
    $stW = $conn->prepare("SELECT COUNT(*) c FROM wishlists WHERE user_id=?");
    $stW->bind_param("i", $uid);
    $stW->execute();
    $stW->bind_result($c);
    $stW->fetch();
    $wishlistCount = (int)$c;
    $stW->close();
  } catch (Throwable $e) {}
}

if (isset($conn)) {
  try {
    $allCats = [];
    $catsRes = $conn->query("SELECT id, name FROM categories WHERE is_active=1 ORDER BY name ASC");
    while($c = $catsRes->fetch_assoc()){ $allCats[] = $c; }
    $catsRes->free();

    if (!function_exists('find_cat_id')) {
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
    }

    $shopCats = [
      "Mobile"               => find_cat_id($allCats, ["mobile"]) ?: find_cat_id($allCats, ["mobiles"]) ?: find_cat_id($allCats, ["phone"]),
      "Computers & Monitors" => find_cat_id($allCats, ["computer"]) ?: find_cat_id($allCats, ["laptop"]) ?: find_cat_id($allCats, ["monitor"]),
      "Wearables"            => find_cat_id($allCats, ["wearable"]) ?: find_cat_id($allCats, ["watch"]),
      "Accessories"          => find_cat_id($allCats, ["accessor"]) ?: find_cat_id($allCats, ["headphone"]) ?: find_cat_id($allCats, ["charger"]),
      "Support"              => 0,
    ];
  } catch (Throwable $e) {}
}
?>

<style>
  :root{
    --dark:#A1B2A8;
    --darkLine:rgba(11,18,32,.14);
    --darkText:rgba(11,18,32,.92);
    --darkMuted:rgba(11,18,32,.70);
    --r:20px;
    --shadow:0 18px 50px rgba(15,23,42,.18);
  }

  .topbar{
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding:10px 10px 10px 0;
    height:78px;
    border:1px solid var(--darkLine);
    border-radius:var(--r);
    background:var(--dark);
    box-shadow:var(--shadow);
    gap:14px;
  }

  .brand{
    display:flex;
    align-items:center;
    height:100%;
    min-width:160px;
  }

  .brandLogo{
    display:flex;
    align-items:center;
    height:100%;
    text-decoration:none;
  }

  .brandLogo img{
    height:800px;
    width:auto;
    object-fit:contain;
    max-width:300px;
    display:block;
  }

  .nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center}

  .searchWrap{position:relative;display:inline-flex;align-items:center}

  .iconBtn{
    width:40px;height:40px;border-radius:999px;
    border:1px solid rgba(11,18,32,.18);
    background:rgba(255,255,255,.28);
    cursor:pointer;
    display:inline-flex;align-items:center;justify-content:center;
    transition:transform .15s ease, filter .15s ease;
  }
  .iconBtn:hover{transform:translateY(-1px);filter:brightness(1.02)}
  .iconBtn svg{width:20px;height:20px;stroke:rgba(11,18,32,.85);fill:none;stroke-width:2}

  #headSearchBtn{margin-right:10px;}

  .headSearch{
    width:0;opacity:0;pointer-events:none;margin-left:8px;
    transition:width .22s ease, opacity .22s ease;
  }
  .headSearch.open{width:260px;opacity:1;pointer-events:auto;}
  .headSearch .field{
    border-radius:999px;border:1px solid rgba(11,18,32,.18);
    background:rgba(255,255,255,.85);overflow:hidden;
  }
  .headSearch input{padding:10px 12px;font-size:14px;}

  @media(max-width:520px){
    .headSearch.open{width:200px}
    .topbar{height:auto; padding:10px 12px}
    .brand{min-width:120px}
    .brandLogo img{height:38px; max-width:150px}
  }

  #headSearchForm input{
    border:0 !important;outline:0 !important;box-shadow:none !important;
    background:transparent !important;-webkit-appearance:none;appearance:none;
  }

  .nav a, .navBtn{
    text-decoration:none;color:var(--darkText);
    padding:9px 11px;
    border:1px solid rgba(11,18,32,.18);
    border-radius:999px;background:rgba(255,255,255,.28);
    transition:transform .15s ease, filter .15s ease;
    font-weight:900;font-size:13px;
    cursor:pointer;
    display:inline-flex;align-items:center;gap:8px;
  }
  .nav a:hover, .navBtn:hover{transform:translateY(-1px);filter:brightness(1.02)}

  .pill{
    display:inline-flex;align-items:center;gap:8px;
    padding:9px 11px;
    border-radius:999px;
    border:1px solid rgba(11,18,32,.18);
    background:rgba(255,255,255,.30);
    font-weight:1000;
  }
  .count{
    min-width:22px;height:22px;border-radius:999px;
    display:inline-flex;align-items:center;justify-content:center;
    font-size:12px;font-weight:1000;
    background:rgba(255,255,255,.35);
    border:1px solid rgba(11,18,32,.18);
    color:var(--darkText);
  }

  .navDrop{position:relative}
  .navMenu{
    position:absolute;top:46px;left:0;z-index:50;
    min-width:260px;
    border:1px solid rgba(11,18,32,.12);
    border-radius:16px;
    background:rgba(255,255,255,.98);
    box-shadow: var(--shadow);
    padding:8px;
    display:none;
  }
  .navMenu a{
    display:block;padding:10px 12px;border-radius:12px;
    color:rgba(11,18,32,.88);text-decoration:none;font-weight:900;border:0;
    background:transparent;
  }
  .navMenu a:hover{background:rgba(37,99,235,.08); color:rgba(37,99,235,1)}
  .navDrop.show .navMenu{display:block}

  .suggestBox{
    position:absolute;
    top:52px;
    left:48px;
    z-index:999;
    width:340px;
    max-height:360px;
    overflow:auto;
    border:1px solid rgba(11,18,32,.14);
    border-radius:16px;
    background:rgba(255,255,255,.98);
    box-shadow:0 25px 70px rgba(15,23,42,.22);
    padding:8px;
    display:none;
  }
  .suggestBox.show{display:block}
  .sItem{
    display:flex;gap:10px;align-items:center;
    padding:10px 10px;
    border-radius:14px;
    text-decoration:none;
    color:rgba(11,18,32,.92);
  }
  .sItem:hover{background:rgba(37,99,235,.08)}
  .sImg{
    width:38px;height:38px;border-radius:10px;
    background:rgba(11,18,32,.06);
    border:1px solid rgba(11,18,32,.10);
    overflow:hidden;
    display:flex;align-items:center;justify-content:center;
    flex:0 0 38px;
  }
  .sImg img{width:100%;height:100%;object-fit:cover;display:block}
  .sTxt{min-width:0}
  .sName{
    font-weight:1000;
    font-size:13px;
    line-height:1.15;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
    max-width:250px;
  }
  .sMeta{
    margin-top:4px;
    font-size:12px;
    color:rgba(11,18,32,.65);
    display:flex;gap:10px;align-items:center;
  }
  .sTag{
    font-size:11px;
    padding:2px 8px;
    border-radius:999px;
    border:1px solid rgba(11,18,32,.14);
    background:rgba(255,255,255,.7);
    color:rgba(11,18,32,.72);
    font-weight:900;
  }
</style>

<div class="topbar">
  <div class="brand">
    <a class="brandLogo" href="/demo_u1/sdp-electroshop/" aria-label="Home">
      <img src="<?= e($logoPath) ?>" alt="ElectroCart">
    </a>
  </div>

  <div class="nav">

    <div class="searchWrap" id="headSearchWrap">
      <button class="iconBtn" type="button" id="headSearchBtn" aria-label="Search">
        <svg viewBox="0 0 24 24" aria-hidden="true">
          <path d="M21 21l-4.3-4.3"></path>
          <circle cx="11" cy="11" r="7"></circle>
        </svg>
      </button>

      <form class="headSearch" id="headSearchForm" method="get" action="/demo_u1/sdp-electroshop/user/products.php" autocomplete="off">
        <div class="field">
          <input id="headQ" name="q" value="<?= e($q) ?>" placeholder="Search products..." aria-label="Search products">
        </div>
      </form>

      <div class="suggestBox" id="headSuggest" aria-live="polite"></div>
    </div>

    <div class="navDrop" id="shopDrop">
      <button class="navBtn" type="button" id="shopBtn">Shop ▾</button>
      <div class="navMenu" id="shopMenu">
        <?php foreach($shopCats as $label => $cid): ?>
          <?php if ($label === "Support"): ?>
            <a href="/demo_u1/sdp-electroshop/pages/contact.php">Support</a>
          <?php else: ?>
            <?php if ((int)$cid > 0): ?>
              <a href="/demo_u1/sdp-electroshop/user/products.php?cat=<?= (int)$cid ?>"><?= e($label) ?></a>
            <?php else: ?>
              <a href="/demo_u1/sdp-electroshop/user/products.php?q=<?= urlencode($label) ?>"><?= e($label) ?></a>
            <?php endif; ?>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    </div>

    <a href="/demo_u1/sdp-electroshop/user/compare.php" class="pill" title="Compare products">Compare</a>

    <a href="/demo_u1/sdp-electroshop/user/wishlist.php" class="pill">
      Wishlist <span class="count" id="wishlistCount"><?= (int)$wishlistCount ?></span>
    </a>

    <a href="/demo_u1/sdp-electroshop/user/cart.php" class="pill">
      Cart <span class="count"><?= (int)$cartCount ?></span>
    </a>

    <a href="/demo_u1/sdp-electroshop/user/orders.php">Orders</a>
    <a href="/demo_u1/sdp-electroshop/user/profile.php">Profile</a>
    <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
  </div>
</div>

<script>
  (function(){
    const btn = document.getElementById('headSearchBtn');
    const form = document.getElementById('headSearchForm');
    const input = document.getElementById('headQ');
    if(!btn || !form || !input) return;

    function open(){
      form.classList.add('open');
      setTimeout(()=>{ try{ input.focus(); }catch(e){} }, 50);
    }
    function close(){ form.classList.remove('open'); }

    btn.addEventListener('click', (e)=>{
      e.preventDefault(); e.stopPropagation();
      if (form.classList.contains('open')) close(); else open();
    });

    input.addEventListener('keydown', (e)=>{
      if (e.key === 'Escape') { close(); btn.focus(); }
    });

    document.addEventListener('click', (e)=>{
      if (!form.classList.contains('open')) return;
      const wrap = document.getElementById('headSearchWrap');
      if (wrap && !wrap.contains(e.target)) close();
    });
  })();

  (function(){
    const drop = document.getElementById('shopDrop');
    const btn  = document.getElementById('shopBtn');
    if(!drop || !btn) return;

    btn.addEventListener('click', (e)=>{
      e.preventDefault();
      drop.classList.toggle('show');
    });
    document.addEventListener('click', (e)=>{
      if (!drop.contains(e.target)) drop.classList.remove('show');
    });
  })();

  (function(){
    const input = document.getElementById('headQ');
    const box   = document.getElementById('headSuggest');
    const wrap  = document.getElementById('headSearchWrap');
    const form  = document.getElementById('headSearchForm');
    if(!input || !box || !wrap || !form) return;

    const ENDPOINT = "/demo_u1/sdp-electroshop/partials/header.php?ajax_suggest=1";
    const FALLBACK_IMG = "<?= e($logoPath) ?>";

    let tmr = null;
    let last = "";

    function money(v){
      try{
        const n = Number(v);
        if (!Number.isFinite(n)) return "";
        return "₹" + n.toLocaleString("en-IN", {maximumFractionDigits:2});
      }catch(e){
        return "";
      }
    }

    function hide(){
      box.classList.remove('show');
      box.innerHTML = "";
    }

    function show(){
      box.classList.add('show');
    }

    function esc(str){
      return String(str || "")
        .replace(/&/g,"&amp;")
        .replace(/</g,"&lt;")
        .replace(/>/g,"&gt;")
        .replace(/"/g,"&quot;")
        .replace(/'/g,"&#039;");
    }

    function render(items){
      if(!Array.isArray(items) || items.length === 0){
        hide();
        return;
      }

      let html = "";
      for(const it of items){
        const name = String(it.name || "");
        const id = Number(it.id || 0);
        const img = String(it.img || FALLBACK_IMG);
        const price = it.price;

        const link = `/demo_u1/sdp-electroshop/user/products.php?q=${encodeURIComponent(name)}`;

        html += `
          <a class="sItem" href="${link}">
            <span class="sImg">
              <img src="${esc(img)}" alt="${esc(name)}"
                   onerror="this.onerror=null;this.src='${esc(FALLBACK_IMG)}';">
            </span>
            <span class="sTxt">
              <div class="sName">${esc(name)}</div>
              <div class="sMeta">
                <span>${esc(money(price))}</span>
                <span class="sTag">ID ${id}</span>
              </div>
            </span>
          </a>
        `;
      }

      box.innerHTML = html;
      show();
    }

    async function fetchSuggest(q){
      try{
        const res = await fetch(ENDPOINT + "&term=" + encodeURIComponent(q), {
          credentials: "same-origin"
        });

        const data = await res.json();
        if(!data || !data.ok){
          hide();
          return;
        }

        render(data.items || []);
      }catch(e){
        hide();
      }
    }

    function onType(){
      const q = (input.value || "").trim();
      if(q.length < 1){
        hide();
        return;
      }
      if(q === last) return;
      last = q;

      clearTimeout(tmr);
      tmr = setTimeout(()=> fetchSuggest(q), 120);
    }

    input.addEventListener("input", onType);

    input.addEventListener("focus", ()=>{
      const q = (input.value || "").trim();
      if(q.length >= 1) onType();
    });

    input.addEventListener("keydown", (e)=>{
      if (e.key === "Escape") hide();
      if (e.key === "Enter") hide();
    });

    document.addEventListener("click", (e)=>{
      if(!wrap.contains(e.target)) hide();
    });
  })();
</script>