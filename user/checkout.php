<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];
$uid = (int)($_SESSION['uid'] ?? ($_SESSION['user_id'] ?? 0));

$msg = "";
$err = "";

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

function dayStr($days){ return date('Y-m-d', strtotime("+$days day")); }

$today = date('Y-m-d');
$minDate = $today;
$blockedUntil = dayStr(3);
$blockedHint  = "Fast delivery is not available for the next 2–3 days due to stock processing and dispatch scheduling. Please choose a later date.";

// Delivery date from form
$delivery_date = $_POST['delivery_date'] ?? $today;
if ($delivery_date < $today) $delivery_date = $today;

$coupon_code = strtoupper(trim($_POST['coupon_code'] ?? ''));
$discount = 0.0;

/* ------------------------ address storage (auto table) ------------------------ */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn = $conn ?? ($db ?? null);
if (!$conn) { die("DB connection not found. Check config/db.php"); }

// Create addresses table if not exists (safe)
$conn->query("
  CREATE TABLE IF NOT EXISTS user_addresses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    house_no VARCHAR(120) DEFAULT '',
    street VARCHAR(180) DEFAULT '',
    landmark VARCHAR(180) DEFAULT '',
    city VARCHAR(120) DEFAULT '',
    state VARCHAR(120) DEFAULT '',
    pincode VARCHAR(20) DEFAULT '',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(user_id),
    INDEX(is_default)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Load default address (if any)
$defaultAddress = null;
$hasDefault = false;
try {
  $stDef = $conn->prepare("SELECT * FROM user_addresses WHERE user_id=? AND is_default=1 ORDER BY id DESC LIMIT 1");
  $stDef->bind_param("i", $uid);
  $stDef->execute();
  $defaultAddress = $stDef->get_result()->fetch_assoc() ?: null;
  $hasDefault = (bool)$defaultAddress;
} catch (Throwable $e) {
  $defaultAddress = null;
  $hasDefault = false;
}

// Address fields (keep form values on refresh)
$addr_house    = trim($_POST['addr_house'] ?? '');
$addr_street   = trim($_POST['addr_street'] ?? '');
$addr_landmark = trim($_POST['addr_landmark'] ?? '');
$addr_city     = trim($_POST['addr_city'] ?? '');
$addr_state    = trim($_POST['addr_state'] ?? '');
$addr_pincode  = trim($_POST['addr_pincode'] ?? '');

// If user clicked "Use default address" (server-side fallback)
if (isset($_POST['use_default'])) {
  if (!$hasDefault) {
    $err = "No default address found. Please set default address in your profile first.";
  } else {
    $addr_house    = (string)($defaultAddress['house_no'] ?? '');
    $addr_street   = (string)($defaultAddress['street'] ?? '');
    $addr_landmark = (string)($defaultAddress['landmark'] ?? '');
    $addr_city     = (string)($defaultAddress['city'] ?? '');
    $addr_state    = (string)($defaultAddress['state'] ?? '');
    $addr_pincode  = (string)($defaultAddress['pincode'] ?? '');
    $msg = "Default address loaded.";
  }
}

/* ------------------------ cart build ------------------------ */
$cart = $_SESSION['cart'];
$ids = array_keys($cart);

$items = [];
$subtotal = 0.0;

if (!empty($ids)) {
  $placeholders = implode(",", array_fill(0, count($ids), "?"));
  $types = str_repeat("i", count($ids));

  $stmt = $conn->prepare("
    SELECT p.id,p.vendor_id,p.name,p.brand,p.price,p.stock_qty,p.status,p.image_path,
           c.name AS category_name
    FROM products p
    JOIN categories c ON c.id=p.category_id
    WHERE p.id IN ($placeholders)
  ");
  $stmt->bind_param($types, ...$ids);
  $stmt->execute();
  $res = $stmt->get_result();

  while($p = $res->fetch_assoc()){
    $pid = (int)$p['id'];

    if ($p['status'] !== 'active') { unset($_SESSION['cart'][$pid]); continue; }

    $qty = (int)($cart[$pid] ?? 0);
    $stock = (int)$p['stock_qty'];

    if ($qty <= 0) { unset($_SESSION['cart'][$pid]); continue; }
    if ($stock <= 0) { unset($_SESSION['cart'][$pid]); continue; }

    if ($qty > $stock) { $qty = $stock; $_SESSION['cart'][$pid] = $qty; }

    $line = $qty * (float)$p['price'];
    $subtotal += $line;

    $items[] = [$p, $qty, $line];
  }
}

if (empty($items)) {
  header("Location: /demo_u1/sdp-electroshop/user/cart.php");
  exit;
}

/* ------------------------ coupon ------------------------ */
if ($coupon_code !== "") {
  $st = $conn->prepare("SELECT * FROM coupons WHERE code=? AND is_active=1 LIMIT 1");
  $st->bind_param("s", $coupon_code);
  $st->execute();
  $cp = $st->get_result()->fetch_assoc();

  if (!$cp) {
    $err = "Invalid coupon code.";
  } else {
    $exp = $cp['expires_at'] ? strtotime($cp['expires_at']) : null;
    if ($exp && $exp < time()) {
      $err = "Coupon expired.";
    } else {
      $type = $cp['discount_type']; // percent / flat
      $val = (float)$cp['discount_value'];

      if ($type === 'percent') $discount = ($subtotal * $val) / 100.0;
      else $discount = $val;

      if ($discount < 0) $discount = 0;
      if ($discount > $subtotal) $discount = $subtotal;

      $msg = "Coupon applied successfully.";
    }
  }
}

$shipping_fee = 0.00;
$final = $subtotal + $shipping_fee - $discount;
if ($final < 0) $final = 0;

/* ------------------------ place order ------------------------ */
function make_shipping_string($house,$street,$landmark,$city,$state,$pincode): string {
  $parts = [];
  if ($house !== '') $parts[] = "House/Flat: $house";
  if ($street !== '') $parts[] = "Street: $street";
  if ($landmark !== '') $parts[] = "Landmark: $landmark";
  if ($city !== '') $parts[] = "City: $city";
  if ($state !== '') $parts[] = "State: $state";
  if ($pincode !== '') $parts[] = "Pincode: $pincode";
  $s = trim(implode(", ", $parts));
  return $s !== '' ? $s : "Address not provided";
}

/** ✅ IMPORTANT FIX:
    When JS calls form.submit(), button name place_order is NOT sent.
    So we also accept hidden do_place_order=1.
*/
$isPlacingOrder = isset($_POST['place_order']) || (($_POST['do_place_order'] ?? '') === '1');

if ($isPlacingOrder) {

  // Validate address (realistic)
  $addr_house    = trim($_POST['addr_house'] ?? '');
  $addr_street   = trim($_POST['addr_street'] ?? '');
  $addr_landmark = trim($_POST['addr_landmark'] ?? '');
  $addr_city     = trim($_POST['addr_city'] ?? '');
  $addr_state    = trim($_POST['addr_state'] ?? '');
  $addr_pincode  = trim($_POST['addr_pincode'] ?? '');

  if ($addr_house === '' || $addr_street === '' || $addr_city === '' || $addr_state === '' || $addr_pincode === '') {
    $err = "Please fill all required address fields (House/Flat, Street, City, State, Pincode).";
  } elseif (!preg_match('/^[0-9]{4,10}$/', $addr_pincode)) {
    $err = "Please enter a valid pincode.";
  }

  if ($err === "" && $delivery_date < $today) {
    $err = "Delivery date cannot be in the past. Please select today or a future date.";
  }

  if ($err === "" && $delivery_date < $blockedUntil) {
    $err = $blockedHint . " Earliest available delivery date: $blockedUntil.";
  }

  $save_default = (int)($_POST['save_default'] ?? 0);

  if ($err === "") {
    $conn->begin_transaction();
    try {
      if ($save_default === 1) {
        $st0 = $conn->prepare("UPDATE user_addresses SET is_default=0 WHERE user_id=?");
        $st0->bind_param("i", $uid);
        $st0->execute();

        $st1 = $conn->prepare("
          INSERT INTO user_addresses(user_id,house_no,street,landmark,city,state,pincode,is_default)
          VALUES(?,?,?,?,?,?,?,1)
        ");
        $st1->bind_param("issssss", $uid, $addr_house, $addr_street, $addr_landmark, $addr_city, $addr_state, $addr_pincode);
        $st1->execute();

        $_SESSION['address'] = trim($addr_house . ", " . $addr_street);
        $_SESSION['city'] = $addr_city;
        $_SESSION['state'] = $addr_state;
        $_SESSION['pincode'] = $addr_pincode;
      }

      $order_no = 'ORD-' . strtoupper(bin2hex(random_bytes(4))) . '-' . time();
      $status = 'pending';

      $shipping_address = make_shipping_string($addr_house,$addr_street,$addr_landmark,$addr_city,$addr_state,$addr_pincode);

      $ins = $conn->prepare("
        INSERT INTO orders(user_id,order_no,status,delivery_date,shipping_address,subtotal,shipping_fee,discount,total,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,NOW())
      ");
      $ins->bind_param(
        "issssdddd",
        $uid,
        $order_no,
        $status,
        $delivery_date,
        $shipping_address,
        $subtotal,
        $shipping_fee,
        $discount,
        $final
      );
      $ins->execute();
      $order_id = $conn->insert_id;

      $it = $conn->prepare("
        INSERT INTO order_items(order_id,product_id,vendor_id,price,qty)
        VALUES(?,?,?,?,?)
      ");

      foreach($items as [$p,$qty,$line]){
        $pid = (int)$p['id'];
        $vendor_id = (int)$p['vendor_id'];
        $price = (float)$p['price'];
        $qty = (int)$qty;

        $it->bind_param("iiidi", $order_id, $pid, $vendor_id, $price, $qty);
        $it->execute();
      }

      $conn->commit();

      // ✅ Redirect always happens now
      header("Location: /demo_u1/sdp-electroshop/user/payment_mock.php?order_id=".$order_id);
      exit;

    } catch (Throwable $e) {
      $conn->rollback();
      $err = "Order failed: " . $e->getMessage();
    }
  }
}

// These are used by popup modal
$popupType = $err ? "err" : ($msg ? "ok" : "");
$popupText = $err ?: $msg;

// Provide default address data to JS (for autofill)
$defaultForJs = $hasDefault ? [
  'house_no' => (string)($defaultAddress['house_no'] ?? ''),
  'street' => (string)($defaultAddress['street'] ?? ''),
  'landmark' => (string)($defaultAddress['landmark'] ?? ''),
  'city' => (string)($defaultAddress['city'] ?? ''),
  'state' => (string)($defaultAddress['state'] ?? ''),
  'pincode' => (string)($defaultAddress['pincode'] ?? ''),
] : null;

/* ✅ NEW: include shared header (no structure changes in your checkout layout) */
$wishlistCount = 0; // header uses this if present
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Checkout • ElectroCart</title>
  <style>
    :root{
      /* ✅ LIGHT THEME (structure unchanged) */
      --bg1:#f6f8ff;
      --bg2:#eef2ff;

      --text:rgba(15,23,42,.92);
      --muted:rgba(15,23,42,.62);
      --line:rgba(15,23,42,.12);

      --accent:#38bdf8;
      --accent2:#8b5cf6;

      --good:#16a34a;
      --bad:#e11d48;

      --r:22px;
      --shadow:0 18px 50px rgba(2,6,23,.10);

      --fieldBg: rgba(255,255,255,.74);
      --fieldBg2: rgba(255,255,255,.88);
      --fieldBorder: rgba(15,23,42,.12);
    }

    *{box-sizing:border-box}

    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background:
        radial-gradient(900px 520px at 15% 18%, rgba(56,189,248,.20), transparent 60%),
        radial-gradient(800px 560px at 85% 22%, rgba(139,92,246,.16), transparent 60%),
        linear-gradient(180deg,var(--bg1),var(--bg2));
    }

    /* ✅ FULL SCREEN CONTAINER (ONLY WIDTH CHANGE, STRUCTURE SAME) */
    .wrap{
      width:100%;
      max-width:100%;
      margin:0;
      padding:22px 24px 40px;
    }

    /* ✅ IMPORTANT:
       Removed local .topbar styles because header.php already defines .topbar.
       This avoids CSS conflicts (structure remains same).
    */

    .grid{display:grid;grid-template-columns: 1.1fr .9fr;gap:16px;margin-top:16px}
    @media(max-width:980px){.grid{grid-template-columns:1fr}}

    .card{
      border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px;
      transform:translateY(10px);opacity:0;animation:rise .6s .06s ease forwards;
    }

    .muted{color:var(--muted)}

    .tableWrap{
      margin-top:12px;border:1px solid rgba(15,23,42,.10);
      border-radius:18px;overflow:hidden;
      background:rgba(255,255,255,.70);
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    table{width:100%;border-collapse:collapse}

    th,td{padding:12px 12px;border-bottom:1px solid rgba(15,23,42,.08);text-align:left;font-size:14px}

    th{
      color:rgba(15,23,42,.75);
      font-size:12.5px;letter-spacing:.3px;text-transform:uppercase;
      background:rgba(2,6,23,.03);
    }

    .field{
      border-radius:16px;border:1px solid var(--fieldBorder);
      background:var(--fieldBg);overflow:hidden;
      transition:border .2s ease, transform .2s ease, box-shadow .2s ease, background .2s ease;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }
    .field:focus-within{
      border-color: rgba(56,189,248,.55);
      background: var(--fieldBg2);
      transform: translateY(-1px);
      box-shadow:0 0 0 5px rgba(56,189,248,.14), 0 10px 24px rgba(2,6,23,.10);
    }

    input,textarea{width:100%;border:0;outline:0;background:transparent;color:var(--text);padding:14px 14px;font-size:14.5px}
    textarea{min-height:90px;resize:vertical}

    .btn{
      cursor:pointer;border:0;padding:12px 14px;border-radius:18px;font-weight:900;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;
      box-shadow:0 10px 24px rgba(2,6,23,.10);
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.02)}

    .btn.ghost{
      background:rgba(255,255,255,.74);
      color:var(--text);
      border:1px solid rgba(15,23,42,.12);
      font-weight:800;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .summary{display:grid;gap:10px;margin-top:10px}

    .sumRow{
      display:flex;justify-content:space-between;gap:10px;
      padding:10px 12px;border:1px solid rgba(15,23,42,.10);
      border-radius:16px;background:rgba(255,255,255,.74);
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    @keyframes rise{to{transform:translateY(0);opacity:1}}

    /* POPUP MODAL */
    .modalBack{position:fixed;inset:0;background:rgba(2,6,23,.45);display:none;align-items:center;justify-content:center;padding:18px;z-index:9999}
    .modal{
      width:min(520px, 100%);
      border-radius:22px;
      border:1px solid rgba(15,23,42,.12);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.80));
      backdrop-filter:blur(16px);
      box-shadow:0 30px 90px rgba(2,6,23,.22);
      overflow:hidden;
      transform:translateY(6px);
      opacity:0;
      transition:.18s ease
    }

    .modalHead{display:flex;justify-content:space-between;align-items:center;padding:14px 14px;border-bottom:1px solid rgba(15,23,42,.10)}

    .tag{
      display:inline-flex;align-items:center;gap:10px;
      padding:8px 10px;border-radius:999px;font-weight:900;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.70)
    }
    .tag.ok{border-color:rgba(22,163,74,.25);background:rgba(22,163,74,.10)}
    .tag.err{border-color:rgba(225,29,72,.25);background:rgba(225,29,72,.10)}
    .tag.ask{border-color:rgba(139,92,246,.28);background:rgba(139,92,246,.10)}

    .modalBody{padding:14px}
    .modalBody p{margin:0;color:rgba(15,23,42,.92);line-height:1.45}

    .modalFoot{display:flex;gap:10px;justify-content:flex-end;padding:14px;border-top:1px solid rgba(15,23,42,.10);flex-wrap:wrap}

    .xbtn{
      cursor:pointer;border:0;background:rgba(255,255,255,.74);
      color:var(--text);
      border:1px solid rgba(15,23,42,.12);
      padding:10px 12px;border-radius:14px;font-weight:900;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .modalBack.show{display:flex}
    .modalBack.show .modal{transform:translateY(0);opacity:1}

    .addrGrid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    @media(max-width:560px){.addrGrid{grid-template-columns:1fr}}
  </style>
</head>
<body>

<!-- ✅ ADDED: shared header -->
<?php require_once __DIR__ . "/../partials/header.php"; ?>

<div class="wrap">

  <div class="grid">
    <div class="card">
      <h2 style="margin:0 0 6px">Order review</h2>
      <div class="muted">Confirm items before payment.</div>

      <div class="tableWrap">
        <table>
          <thead><tr><th>Item</th><th>Qty</th><th>Price</th><th>Line</th></tr></thead>
          <tbody>
          <?php foreach($items as [$p,$qty,$line]): ?>
            <tr>
              <td style="font-weight:900"><?= e($p['name']) ?><div class="muted" style="font-weight:500;font-size:12.5px"><?= e($p['brand']) ?> • <?= e($p['category_name']) ?></div></td>
              <td><?= (int)$qty ?></td>
              <td>₹ <?= number_format((float)$p['price'],2) ?></td>
              <td style="font-weight:1000">₹ <?= number_format((float)$line,2) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <h2 style="margin:0 0 6px">Delivery + Coupon</h2>
      <div class="muted">Delivery date: choose any date from today onwards.</div>

      <form method="post" id="checkoutForm" style="display:grid;gap:10px;margin-top:12px">
        <div>
          <label class="muted">Delivery date</label>
          <div class="field">
            <input
              type="date"
              id="deliveryDate"
              name="delivery_date"
              min="<?= e($minDate) ?>"
              value="<?= e($delivery_date) ?>"
              data-today="<?= e($today) ?>"
              data-blocked-until="<?= e($blockedUntil) ?>"
            >
          </div>
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap">
          <button class="btn ghost" type="button" id="btnUseDefault">Use default address</button>
          <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/profile.php" style="text-decoration:none">Manage address</a>
        </div>

        <div>
          <label class="muted">Shipping address details</label>
          <div class="addrGrid" style="margin-top:8px">
            <div class="field"><input id="addr_house" name="addr_house" value="<?= e($addr_house) ?>" placeholder="House / Flat No *"></div>
            <div class="field"><input id="addr_street" name="addr_street" value="<?= e($addr_street) ?>" placeholder="Street / Area *"></div>
            <div class="field"><input id="addr_landmark" name="addr_landmark" value="<?= e($addr_landmark) ?>" placeholder="Landmark (optional)"></div>
            <div class="field"><input id="addr_city" name="addr_city" value="<?= e($addr_city) ?>" placeholder="City *"></div>
            <div class="field"><input id="addr_state" name="addr_state" value="<?= e($addr_state) ?>" placeholder="State *"></div>
            <div class="field"><input id="addr_pincode" name="addr_pincode" value="<?= e($addr_pincode) ?>" placeholder="Pincode *"></div>
          </div>
          <div class="muted" style="font-size:12.5px;margin-top:6px">Fields marked * are required.</div>
        </div>

        <div>
          <label class="muted">Coupon code (optional)</label>
          <div class="field"><input name="coupon_code" value="<?= e($coupon_code) ?>" placeholder="e.g. SAVE10"></div>
        </div>

        <div class="summary">
          <div class="sumRow"><span class="muted">Subtotal</span><b>₹ <?= number_format($subtotal,2) ?></b></div>
          <div class="sumRow"><span class="muted">Shipping</span><b>₹ <?= number_format($shipping_fee,2) ?></b></div>
          <div class="sumRow"><span class="muted">Discount</span><b>₹ <?= number_format($discount,2) ?></b></div>
          <div class="sumRow"><span class="muted">Payable</span><b>₹ <?= number_format($final,2) ?></b></div>
        </div>

        <input type="hidden" name="save_default" id="save_default" value="0">
        <input type="hidden" name="do_place_order" id="do_place_order" value="0">

        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:6px">
          <button class="btn ghost" type="submit">Apply/Update</button>
          <button class="btn" type="submit" name="place_order" id="btnPlaceOrder">Place order & pay</button>
        </div>
      </form>
    </div>
  </div>
</div>

<div class="modalBack" id="modalBack" aria-hidden="true">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="modalHead">
      <div class="tag" id="modalTag"><span id="modalTitle">Message</span></div>
      <button class="xbtn" type="button" id="modalClose">✕</button>
    </div>
    <div class="modalBody">
      <p id="modalText"></p>
    </div>
    <div class="modalFoot" id="modalFoot">
      <button class="btn ghost" type="button" id="modalOk">OK</button>
    </div>
  </div>
</div>

<script>
(function(){
  const modalBack = document.getElementById('modalBack');
  const modalTag  = document.getElementById('modalTag');
  const modalText = document.getElementById('modalText');
  const modalTitle= document.getElementById('modalTitle');
  const closeBtn  = document.getElementById('modalClose');
  const okBtn     = document.getElementById('modalOk');
  const modalFoot = document.getElementById('modalFoot');

  function openModal(type, text, buttonsHtml){
    modalTag.classList.remove('ok','err','ask');
    modalTag.classList.add(type === 'ok' ? 'ok' : (type === 'ask' ? 'ask' : 'err'));
    modalTitle.textContent = (type === 'ok') ? 'Success' : (type === 'ask' ? 'Confirm' : 'Attention');
    modalText.textContent = text;

    modalFoot.innerHTML = buttonsHtml || '<button class="btn ghost" type="button" id="modalOk">OK</button>';
    const freshOk = document.getElementById('modalOk');
    if (freshOk) freshOk.addEventListener('click', closeModal);

    modalBack.classList.add('show');
    modalBack.setAttribute('aria-hidden','false');
  }

  function closeModal(){
    modalBack.classList.remove('show');
    modalBack.setAttribute('aria-hidden','true');
  }

  closeBtn.addEventListener('click', closeModal);
  okBtn.addEventListener('click', closeModal);
  modalBack.addEventListener('click', (e)=>{ if(e.target === modalBack) closeModal(); });
  document.addEventListener('keydown', (e)=>{ if(e.key === 'Escape') closeModal(); });

  const serverType = <?= json_encode($popupType) ?>;
  const serverText = <?= json_encode($popupText) ?>;
  if(serverType && serverText){
    openModal(serverType, serverText);
  }

  const deliveryInput = document.getElementById('deliveryDate');
  const form = document.getElementById('checkoutForm');

  deliveryInput.addEventListener('change', function(){
    const chosen = this.value;
    const blockedUntil = this.dataset.blockedUntil;

    if(chosen && chosen < this.dataset.today){
      openModal('err', 'Delivery date cannot be in the past. Please select today or a future date.');
      this.value = this.dataset.today;
      return;
    }

    if(chosen && chosen < blockedUntil){
      openModal('err', <?= json_encode($blockedHint) ?> + " Earliest available delivery date: " + blockedUntil + ".");
    }
  });

  const defaultAddr = <?= json_encode($defaultForJs) ?>;
  const hasDefault = <?= json_encode($hasDefault) ?>;

  function setVal(id, v){
    const el = document.getElementById(id);
    if(el) el.value = (v || '');
  }

  document.getElementById('btnUseDefault').addEventListener('click', function(){
    if(!hasDefault || !defaultAddr){
      openModal('err', 'No default address found. Please set default address in your profile first.');
      return;
    }
    setVal('addr_house', defaultAddr.house_no);
    setVal('addr_street', defaultAddr.street);
    setVal('addr_landmark', defaultAddr.landmark);
    setVal('addr_city', defaultAddr.city);
    setVal('addr_state', defaultAddr.state);
    setVal('addr_pincode', defaultAddr.pincode);
    openModal('ok', 'Default address filled automatically.');
  });

  const saveDefaultInput = document.getElementById('save_default');
  const doPlaceOrderInput = document.getElementById('do_place_order');

  function requiredFilled(){
    const h = (document.getElementById('addr_house').value || '').trim();
    const s = (document.getElementById('addr_street').value || '').trim();
    const c = (document.getElementById('addr_city').value || '').trim();
    const st= (document.getElementById('addr_state').value || '').trim();
    const p = (document.getElementById('addr_pincode').value || '').trim();
    return (h && s && c && st && p);
  }

  form.addEventListener('submit', function(e){
    const chosen = deliveryInput.value;
    const blockedUntil = deliveryInput.dataset.blockedUntil;
    const today = deliveryInput.dataset.today;

    const isPlaceOrder = (document.activeElement && document.activeElement.name === 'place_order');

    if(isPlaceOrder){
      if(chosen < today){
        e.preventDefault();
        openModal('err', 'Delivery date cannot be in the past. Please select today or a future date.');
        deliveryInput.value = today;
        return;
      }
      if(chosen < blockedUntil){
        e.preventDefault();
        openModal('err', <?= json_encode($blockedHint) ?> + " Earliest available delivery date: " + blockedUntil + ".");
        return;
      }

      doPlaceOrderInput.value = "1";

      if(!hasDefault){
        if(!requiredFilled()){
          e.preventDefault();
          openModal('err', 'Please fill all required address fields (House/Flat, Street, City, State, Pincode).');
          return;
        }

        e.preventDefault();
        openModal(
          'ask',
          'Do you want to save this address as your DEFAULT address for next orders?',
          `
            <button class="btn ghost" type="button" id="btnNo">No</button>
            <button class="btn" type="button" id="btnYes">Yes, save</button>
          `
        );

        document.getElementById('btnNo').addEventListener('click', function(){
          saveDefaultInput.value = "0";
          doPlaceOrderInput.value = "1";
          closeModal();
          form.submit();
        });

        document.getElementById('btnYes').addEventListener('click', function(){
          saveDefaultInput.value = "1";
          doPlaceOrderInput.value = "1";
          closeModal();
          form.submit();
        });
      } else {
        saveDefaultInput.value = "0";
        doPlaceOrderInput.value = "1";
      }
    } else {
      doPlaceOrderInput.value = "0";
    }
  });

})();
</script>
<?php require_once __DIR__ . "/../partials/footer.php"; ?>
</body>
</html>