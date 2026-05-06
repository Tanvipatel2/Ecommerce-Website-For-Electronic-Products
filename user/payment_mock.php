<?php
// user/payment_mock.php
ob_start();

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();

$uid = 0;
if (isset($_SESSION['uid'])) {
  $uid = (int)$_SESSION['uid'];
} elseif (isset($_SESSION['user_id'])) {
  $uid = (int)$_SESSION['user_id'];
}

if ($uid <= 0) {
  header("Location: /demo_u1/sdp-electroshop/auth/login.php");
  exit;
}

if (!function_exists('e')) {
  function e($s){
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
  }
}

function onlyDigits($s){
  return preg_replace('/\D+/', '', (string)$s);
}

$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) {
  echo "Invalid order";
  exit;
}

$msg = "";
$err = "";

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* -------------------- fetch order -------------------- */
$st = $conn->prepare("SELECT * FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$order = $st->get_result()->fetch_assoc();
$st->close();

if (!$order) {
  echo "Order not found";
  exit;
}

/* -------------------- AJAX: generate COD OTP -------------------- */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'otp') {
  header('Content-Type: application/json; charset=utf-8');

  if (!$order || (int)$order['user_id'] !== $uid) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Unauthorized']);
    exit;
  }

  $otp = (string)random_int(1000, 9999);

  if (!isset($_SESSION['cod_otp'])) $_SESSION['cod_otp'] = [];
  if (!isset($_SESSION['cod_otp_time'])) $_SESSION['cod_otp_time'] = [];

  $_SESSION['cod_otp'][$order_id] = $otp;
  $_SESSION['cod_otp_time'][$order_id] = time();

  echo json_encode([
    'ok' => true,
    'otp' => $otp,
    'expires_in' => 300
  ]);
  exit;
}

/* -------------------- already paid -------------------- */
if (strtolower((string)($order['status'] ?? '')) === 'paid') {
  $msg = "Order already paid.";
}

/* -------------------- payment request -------------------- */
$isPayRequest = (
  ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
  && (int)($_POST['do_pay'] ?? 0) === 1
);

if ($isPayRequest && strtolower((string)($order['status'] ?? '')) !== 'paid') {

  $method = strtolower(trim((string)($_POST['method'] ?? 'card')));
  $allowed = ['card', 'upi', 'paypal', 'cod'];
  if (!in_array($method, $allowed, true)) {
    $method = 'card';
  }

  /* ---------- method validations ---------- */
  if ($method === 'card') {
    $card_no   = onlyDigits($_POST['card_no'] ?? '');
    $card_name = trim((string)($_POST['card_name'] ?? ''));
    $card_exp  = trim((string)($_POST['card_exp'] ?? ''));
    $card_cvv  = onlyDigits($_POST['card_cvv'] ?? '');

    if (strlen($card_no) < 12 || strlen($card_no) > 19) {
      $err = "Invalid card number.";
    } elseif ($card_name === '') {
      $err = "Cardholder name required.";
    } elseif (!preg_match('/^(0[1-9]|1[0-2])\/\d{2}$/', $card_exp)) {
      $err = "Expiry must be MM/YY.";
    } elseif (strlen($card_cvv) < 3 || strlen($card_cvv) > 4) {
      $err = "Invalid CVV.";
    }
  }

  if ($method === 'upi') {
    $upi_vpa = strtolower(trim((string)($_POST['upi_vpa'] ?? '')));
    if ($upi_vpa === '' || !preg_match('/^[a-z0-9.\-_]{2,}@[a-z0-9.\-_]{2,}$/', $upi_vpa)) {
      $err = "Enter a valid UPI ID (example: name@bank).";
    }
  }

  if ($method === 'paypal') {
    $paypal_email = strtolower(trim((string)($_POST['paypal_email'] ?? '')));
    if ($paypal_email === '' || !filter_var($paypal_email, FILTER_VALIDATE_EMAIL)) {
      $err = "Enter a valid PayPal email.";
    }
  }

  if ($method === 'cod') {
    $otp = onlyDigits($_POST['cod_otp'] ?? '');
    $expected = $_SESSION['cod_otp'][$order_id] ?? '';
    $sentAt = (int)($_SESSION['cod_otp_time'][$order_id] ?? 0);

    if ($expected === '' || $sentAt <= 0) {
      $err = "Please generate OTP first (Send OTP).";
    } elseif ((time() - $sentAt) > 300) {
      $err = "OTP expired. Please resend OTP.";
    } elseif ($otp === '' || strlen($otp) !== 4) {
      $err = "Enter 4-digit OTP to confirm COD.";
    } elseif (!hash_equals((string)$expected, (string)$otp)) {
      $err = "Invalid OTP. Please try again.";
    }
  }

  /* ---------- success flow ---------- */
  if ($err === "") {
    $amount = (float)($order['total'] ?? 0);
    $gateway_ref = "GATE-" . strtoupper(bin2hex(random_bytes(4))) . "-" . time();

    $conn->begin_transaction();

    try {
      $it = $conn->prepare("SELECT product_id, qty FROM order_items WHERE order_id=?");
      $it->bind_param("i", $order_id);
      $it->execute();
      $items = $it->get_result()->fetch_all(MYSQLI_ASSOC);
      $it->close();

      if (empty($items)) {
        throw new Exception("Order has no items.");
      }

      foreach ($items as $row) {
        $pid = (int)$row['product_id'];
        $qty = (int)$row['qty'];

        $ps = $conn->prepare("SELECT stock_qty, status FROM products WHERE id=? FOR UPDATE");
        $ps->bind_param("i", $pid);
        $ps->execute();
        $p = $ps->get_result()->fetch_assoc();
        $ps->close();

        if (!$p || strtolower((string)$p['status']) !== 'active') {
          throw new Exception("A product is no longer available.");
        }

        if ($qty > (int)$p['stock_qty']) {
          throw new Exception("Stock changed. Please re-order.");
        }
      }

      foreach ($items as $row) {
        $pid = (int)$row['product_id'];
        $qty = (int)$row['qty'];

        $up = $conn->prepare("UPDATE products SET stock_qty = stock_qty - ? WHERE id=?");
        $up->bind_param("ii", $qty, $pid);
        $up->execute();
        $up->close();
      }

      $paymentStatus = 'SUCCESS';
      $orderStatus = 'paid';

      if ($method === 'cod') {
        $paymentStatus = 'PENDING';
        $orderStatus = 'pending';
      }

      $pay = $conn->prepare("
        INSERT INTO payments (order_id, method, amount, gateway_ref, status, created_at)
        VALUES (?, ?, ?, ?, ?, NOW())
      ");
      $pay->bind_param("isdss", $order_id, $method, $amount, $gateway_ref, $paymentStatus);
      $pay->execute();
      $pay->close();

      $upO = $conn->prepare("UPDATE orders SET status=? WHERE id=? AND user_id=?");
      $upO->bind_param("sii", $orderStatus, $order_id, $uid);
      $upO->execute();
      $upO->close();

      $conn->query("
        CREATE TABLE IF NOT EXISTS order_delivery_events (
          id INT AUTO_INCREMENT PRIMARY KEY,
          order_id INT NOT NULL,
          status VARCHAR(30) NOT NULL,
          note VARCHAR(255) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          INDEX(order_id)
        )
      ");

      $chk = $conn->prepare("SELECT id FROM order_delivery_events WHERE order_id=? AND status='processing' LIMIT 1");
      $chk->bind_param("i", $order_id);
      $chk->execute();
      $exists = $chk->get_result()->fetch_assoc();
      $chk->close();

      if (!$exists) {
        $ev = $conn->prepare("INSERT INTO order_delivery_events (order_id, status, note) VALUES (?, ?, ?)");
        $status0 = 'processing';
        $note0 = 'Order confirmed. Preparing your items.';
        $ev->bind_param("iss", $order_id, $status0, $note0);
        $ev->execute();
        $ev->close();
      }

      $conn->commit();

      if ($method === 'cod') {
        unset($_SESSION['cod_otp'][$order_id], $_SESSION['cod_otp_time'][$order_id]);
      }

      $_SESSION['cart'] = [];

      header("Location: /demo_u1/sdp-electroshop/user/order_confirm.php?order_id=" . $order_id);
      exit;

    } catch (Throwable $e) {
      $conn->rollback();
      $err = "Payment failed: " . $e->getMessage();
    }
  }
}

$amountFmt = number_format((float)($order['total'] ?? 0), 2);

/* variables for partials/header.php */
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];
$wishlistCount = 0;
$q = trim((string)($_GET['q'] ?? ''));

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Secure Payment • ElectroCart</title>
  <style>
    :root{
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
      --fieldBg:rgba(255,255,255,.74);
      --fieldBg2:rgba(255,255,255,.88);
      --fieldBorder:rgba(15,23,42,.12);
    }

    *{box-sizing:border-box}

    body{
      margin:0;
      min-height:100vh;
      color:var(--text);
      font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;
      background:
        radial-gradient(900px 520px at 15% 18%, rgba(56,189,248,.20), transparent 60%),
        radial-gradient(800px 560px at 85% 22%, rgba(139,92,246,.16), transparent 60%),
        linear-gradient(180deg,var(--bg1),var(--bg2));
    }

    .wrap{
      width:100%;
      max-width:none;
      margin:0;
      padding:22px 16px 40px;
    }

    @media(min-width:1200px){
      .wrap{
        padding-left:28px;
        padding-right:28px;
      }
      .grid{gap:18px}
    }

    .top{
      display:flex;
      justify-content:space-between;
      align-items:center;
      gap:12px;
      flex-wrap:wrap;
      padding:14px 14px;
      border:1px solid var(--line);
      border-radius:var(--r);
      background:rgba(255,255,255,.82);
      backdrop-filter:blur(14px);
      box-shadow:var(--shadow);
      transform:translateY(10px);
      opacity:0;
      animation:rise .6s ease forwards;
    }

    .brand{
      display:flex;
      gap:12px;
      align-items:center;
    }

    .logo{
      width:44px;
      height:44px;
      border-radius:14px;
      background:radial-gradient(circle at 30% 30%, rgba(56,189,248,.85), rgba(139,92,246,.38));
      box-shadow:0 12px 30px rgba(2,6,23,.10);
    }

    .grid{
      display:grid;
      grid-template-columns:1fr .9fr;
      gap:16px;
      margin-top:16px;
    }

    @media(max-width:980px){
      .grid{grid-template-columns:1fr}
    }

    .card{
      border:1px solid var(--line);
      border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
      box-shadow:var(--shadow);
      backdrop-filter:blur(14px);
      padding:16px;
      transform:translateY(10px);
      opacity:0;
      animation:rise .6s .06s ease forwards;
    }

    .muted{color:var(--muted)}

    .msg{
      margin-top:10px;
      border-radius:16px;
      padding:12px 12px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.72);
      font-size:13.5px;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .msg.ok{border-color:rgba(22,163,74,.25)}
    .msg.ok b{color:var(--good)}
    .msg.err{border-color:rgba(225,29,72,.25)}
    .msg.err b{color:var(--bad)}

    .pill{
      display:flex;
      justify-content:space-between;
      gap:10px;
      padding:12px;
      border:1px solid rgba(15,23,42,.10);
      border-radius:18px;
      background:rgba(255,255,255,.72);
      margin-top:10px;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
      flex-wrap:wrap;
    }

    .tabs{
      display:flex;
      gap:10px;
      flex-wrap:wrap;
      margin-top:12px;
    }

    .tab{
      cursor:pointer;
      user-select:none;
      display:flex;
      gap:10px;
      align-items:center;
      padding:10px 12px;
      border-radius:999px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.72);
      opacity:.96;
      transition:transform .15s ease, opacity .15s ease, border .15s ease, background .15s ease;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .tab:hover{
      transform:translateY(-1px);
      opacity:1;
      background:rgba(255,255,255,.90);
    }

    .tab.active{
      border-color:rgba(56,189,248,.45);
      background:rgba(56,189,248,.14);
    }

    .dot{
      width:10px;
      height:10px;
      border-radius:99px;
      background:rgba(15,23,42,.25);
    }

    .tab.active .dot{
      background:linear-gradient(90deg,var(--accent),var(--accent2));
    }

    form{
      display:grid;
      gap:10px;
      margin-top:12px;
    }

    .row{
      display:grid;
      grid-template-columns:1fr 1fr;
      gap:12px;
    }

    @media(max-width:640px){
      .row{grid-template-columns:1fr}
    }

    .field{
      border-radius:16px;
      border:1px solid var(--fieldBorder);
      background:var(--fieldBg);
      overflow:hidden;
      transition:border .2s ease, transform .2s ease, box-shadow .2s ease, background .2s ease;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .field:focus-within{
      border-color:rgba(56,189,248,.55);
      background:var(--fieldBg2);
      transform:translateY(-1px);
      box-shadow:0 0 0 5px rgba(56,189,248,.14), 0 10px 24px rgba(2,6,23,.10);
    }

    input,select{
      width:100%;
      border:0;
      outline:0;
      background:transparent;
      color:var(--text);
      padding:14px 14px;
      font-size:14.5px;
    }

    input::placeholder{
      color:rgba(15,23,42,.38);
    }

    .hint{
      font-size:12.5px;
      color:var(--muted);
      margin-top:-4px;
    }

    .btn{
      cursor:pointer;
      border:0;
      padding:12px 14px;
      border-radius:18px;
      font-weight:1000;
      letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#fff;
      text-decoration:none;
      display:inline-flex;
      align-items:center;
      justify-content:center;
      gap:10px;
      box-shadow:0 10px 24px rgba(2,6,23,.10);
    }

    .btn:hover{
      transform:translateY(-2px);
      filter:brightness(1.02);
    }

    .btn.ghost{
      background:rgba(255,255,255,.74);
      color:var(--text);
      border:1px solid rgba(15,23,42,.12);
      font-weight:900;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .payBox{display:none}
    .payBox.active{
      display:block;
      animation:fadeIn .25s ease;
    }

    .badge{
      display:inline-flex;
      align-items:center;
      gap:8px;
      padding:8px 10px;
      border-radius:999px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.72);
      font-weight:900;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .qr{
      width:100%;
      border-radius:18px;
      border:1px solid rgba(15,23,42,.10);
      background:#ffffff;
      padding:20px;
      display:grid;
      place-items:center;
      min-height:260px;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .qrWrap{
      display:flex;
      flex-direction:column;
      align-items:center;
      gap:12px;
      width:100%;
    }

    .qrTitle{
      color:var(--muted);
      font-size:14px;
      text-align:center;
    }

    .qrCode{
      width:190px;
      height:190px;
      background:#fff;
      border:8px solid #111827;
      border-radius:10px;
      display:grid;
      grid-template-columns:repeat(19, 1fr);
      grid-template-rows:repeat(19, 1fr);
      gap:0;
      padding:8px;
      box-shadow:0 8px 25px rgba(0,0,0,.12);
    }

    .qrCell{
      background:#fff;
    }

    .qrCell.b{
      background:#111827;
    }

    .finder{
      position:relative;
      background:#111827 !important;
    }

    .finder::before{
      content:"";
      position:absolute;
      inset:3px;
      background:#fff;
    }

    .finder::after{
      content:"";
      position:absolute;
      inset:7px;
      background:#111827;
    }

    .overlay{
      position:fixed;
      inset:0;
      background:rgba(2,6,23,.45);
      backdrop-filter:blur(10px);
      display:none;
      align-items:center;
      justify-content:center;
      z-index:50;
    }

    .overlay.show{display:flex}

    .modal{
      width:min(560px,92vw);
      border-radius:24px;
      border:1px solid rgba(15,23,42,.12);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.80));
      box-shadow:0 30px 90px rgba(2,6,23,.22);
      padding:16px;
    }

    .bar{
      height:10px;
      border-radius:999px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.72);
      overflow:hidden;
      margin-top:10px;
    }

    .bar > div{
      height:100%;
      width:0%;
      border-radius:999px;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
    }

    .steps{
      margin-top:10px;
      display:grid;
      gap:8px;
    }

    .step{
      display:flex;
      gap:10px;
      align-items:center;
      padding:10px 12px;
      border-radius:16px;
      border:1px solid rgba(15,23,42,.10);
      background:rgba(255,255,255,.72);
      opacity:.95;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    .step.done{
      border-color:rgba(22,163,74,.25);
      opacity:1;
    }

    .step .sDot{
      width:10px;
      height:10px;
      border-radius:99px;
      background:rgba(15,23,42,.25);
    }

    .step.done .sDot{
      background:rgba(22,163,74,.95);
    }

    @keyframes rise{
      to{transform:translateY(0);opacity:1}
    }

    @keyframes fadeIn{
      from{opacity:0;transform:translateY(6px)}
      to{opacity:1;transform:translateY(0)}
    }
  </style>
</head>
<body>

<?php require_once __DIR__ . "/../partials/header.php"; ?>

<div class="wrap">
  <div class="top">
    <div class="brand">
      <div class="logo"></div>
      <div>
        <b>ElectroCart • Secure Payment</b><br>
        <small class="muted">TLS Encrypted • 3D Secure Simulation</small>
      </div>
    </div>
    <div class="badge">Payable: ₹ <?= e($amountFmt) ?></div>
  </div>

  <div class="grid">
    <div class="card">
      <h2 style="margin:0 0 6px">Choose payment method</h2>
      <div class="muted">Looks real, but it’s a mock gateway. No money moves.</div>

      <?php if ($msg): ?>
        <div class="msg ok"><b>Info:</b> <?= e($msg) ?></div>
      <?php endif; ?>

      <?php if ($err): ?>
        <div class="msg err"><b>Error:</b> <?= e($err) ?></div>
      <?php endif; ?>

      <div class="pill"><span class="muted">Order No</span><b><?= e($order['order_no'] ?? '-') ?></b></div>
      <div class="pill"><span class="muted">Delivery date</span><b><?= e($order['delivery_date'] ?? '-') ?></b></div>

      <div class="tabs" id="tabs">
        <div class="tab active" data-tab="card"><span class="dot"></span> Card</div>
        <div class="tab" data-tab="upi"><span class="dot"></span> UPI</div>
        <div class="tab" data-tab="paypal"><span class="dot"></span> PayPal</div>
        <div class="tab" data-tab="cod"><span class="dot"></span> COD</div>
      </div>

      <form method="post" id="payForm" action="/demo_u1/sdp-electroshop/user/payment_mock.php?order_id=<?= (int)$order_id ?>" autocomplete="off" novalidate>
        <input type="hidden" name="method" id="method" value="card">
        <input type="hidden" name="do_pay" id="do_pay" value="0">

        <!-- CARD -->
        <div class="payBox active" id="box-card">
          <div class="row">
            <div>
              <label class="muted">Card number</label>
              <div class="field">
                <input name="card_no" id="card_no" inputmode="numeric" placeholder="1234 5678 9012 3456" maxlength="23">
              </div>
              <div class="hint">We never store full card numbers (mock).</div>
            </div>

            <div>
              <label class="muted">Cardholder name</label>
              <div class="field">
                <input name="card_name" id="card_name" placeholder="Name on card">
              </div>
              <div class="hint">Matches your bank record (simulated).</div>
            </div>
          </div>

          <div class="row">
            <div>
              <label class="muted">Expiry (MM/YY)</label>
              <div class="field">
                <input name="card_exp" id="card_exp" inputmode="numeric" placeholder="08/28" maxlength="5">
              </div>
              <div class="hint">Format: MM/YY</div>
            </div>

            <div>
              <label class="muted">CVV</label>
              <div class="field">
                <input name="card_cvv" id="card_cvv" inputmode="numeric" placeholder="***" maxlength="4">
              </div>
              <div class="hint">3 or 4 digits</div>
            </div>
          </div>
        </div>

        <!-- UPI -->
        <div class="payBox" id="box-upi">
          <div class="qr">
            <div class="qrWrap">
              <div class="qrTitle">Scan to pay (mock QR)</div>

              <div class="qrCode" aria-label="Mock UPI QR">
                <?php
                $qrPattern = [
                  "1111111001001011111",
                  "1000001010010010001",
                  "1011101011111010111",
                  "1011101000100010111",
                  "1011101011101010111",
                  "1000001000000010001",
                  "1111111010101011111",
                  "0000000011011000000",
                  "1010111100101110101",
                  "0101100011110001010",
                  "1110011010011010011",
                  "0011000101100101100",
                  "1101011110001110101",
                  "0000000010110000000",
                  "1111111011011011111",
                  "1000001001110010001",
                  "1011101010011010111",
                  "1000001000100010001",
                  "1111111011101011111"
                ];

                for ($r = 0; $r < count($qrPattern); $r++) {
                  $line = $qrPattern[$r];
                  for ($c = 0; $c < strlen($line); $c++) {
                    $class = ($line[$c] === '1') ? 'qrCell b' : 'qrCell';

                    $isFinderTopLeft =
                      $r >= 0 && $r <= 6 && $c >= 0 && $c <= 6;

                    $isFinderTopRight =
                      $r >= 0 && $r <= 6 && $c >= 12 && $c <= 18;

                    $isFinderBottomLeft =
                      $r >= 12 && $r <= 18 && $c >= 0 && $c <= 6;

                    if ($isFinderTopLeft || $isFinderTopRight || $isFinderBottomLeft) {
                      $edgeR = ($r % 12 === 0 || $r % 12 === 6 || ($r >= 12 && ($r - 12 === 0 || $r - 12 === 6)));
                      echo '<div class="' . $class . '"></div>';
                    } else {
                      echo '<div class="' . $class . '"></div>';
                    }
                  }
                }
                ?>
              </div>

              <div class="hint">This QR is decorative. You still “pay” by submitting.</div>
            </div>
          </div>

          <div style="margin-top:10px">
            <label class="muted">UPI ID</label>
            <div class="field">
              <input name="upi_vpa" id="upi_vpa" placeholder="name@bank">
            </div>
            <div class="hint">Example: dhruvi@okhdfcbank</div>
          </div>
        </div>

        <!-- PAYPAL -->
        <div class="payBox" id="box-paypal">
          <div>
            <label class="muted">PayPal email</label>
            <div class="field">
              <input name="paypal_email" id="paypal_email" placeholder="you@example.com">
            </div>
            <div class="hint">We simulate a PayPal redirect screen.</div>
          </div>

          <div class="pill" style="margin-top:10px">
            <span class="muted">Protection</span>
            <b>Buyer Protection (mock)</b>
          </div>
        </div>

        <!-- COD -->
        <div class="payBox" id="box-cod">
          <div class="pill">
            <span class="muted">COD verification</span>
            <b>OTP required (mock)</b>
          </div>

          <div style="margin-top:10px">
            <label class="muted">Enter OTP</label>
            <div class="field">
              <input name="cod_otp" id="cod_otp" inputmode="numeric" placeholder="4-digit OTP" maxlength="4">
            </div>
            <div class="hint" id="otpHint">Tap “Send OTP” to generate OTP (random every time).</div>
          </div>

          <button class="btn ghost" type="button" id="sendOtp">Send OTP (mock)</button>
        </div>

        <button class="btn" type="submit" name="pay_now" id="payBtn" style="margin-top:10px">
          Pay by Card • Pay ₹ <?= e($amountFmt) ?> (Mock)
        </button>
      </form>
    </div>

    <div class="card">
      <h2 style="margin:0 0 6px">Payment summary</h2>
      <div class="muted">Your details are validated locally. No external gateway is called.</div>

      <div class="pill"><span class="muted">Merchant</span><b>ElectroCart Pvt Ltd</b></div>
      <div class="pill"><span class="muted">Order</span><b><?= e($order['order_no'] ?? '-') ?></b></div>
      <div class="pill"><span class="muted">Amount</span><b>₹ <?= e($amountFmt) ?></b></div>
      <div class="pill"><span class="muted">Security</span><b>Tokenized (simulated)</b></div>

      <div class="msg ok" style="margin-top:12px">
        <b>Tip:</b> This looks realistic because you validate fields + show a processing flow.
      </div>
    </div>
  </div>
</div>

<!-- Processing overlay -->
<div class="overlay" id="overlay" aria-hidden="true">
  <div class="modal">
    <div style="display:flex;justify-content:space-between;gap:10px;align-items:center">
      <div>
        <b>Processing payment</b><br>
        <small class="muted">Please don’t refresh… (simulation)</small>
      </div>
      <div class="badge">₹ <?= e($amountFmt) ?></div>
    </div>

    <div class="bar"><div id="barFill"></div></div>

    <div class="steps">
      <div class="step" data-i="0"><span class="sDot"></span><span>Encrypting payment details</span></div>
      <div class="step" data-i="1"><span class="sDot"></span><span>Contacting bank / UPI server</span></div>
      <div class="step" data-i="2"><span class="sDot"></span><span>3D Secure verification</span></div>
      <div class="step" data-i="3"><span class="sDot"></span><span>Finalizing transaction</span></div>
    </div>

    <div class="muted" style="margin-top:10px;font-size:12.5px">
      This is a mock gateway UI. On completion, the form submits and updates your database.
    </div>
  </div>
</div>

<!-- COD OTP popup -->
<div class="overlay" id="codOverlay" aria-hidden="true">
  <div class="modal">
    <div style="display:flex;justify-content:space-between;gap:10px;align-items:center">
      <div>
        <b>COD OTP Verification</b><br>
        <small class="muted">OTP sent to your phone (mock)</small>
      </div>
      <button class="btn ghost" type="button" id="closeCod" style="padding:10px 12px;border-radius:14px">Close</button>
    </div>

    <div class="pill" style="margin-top:12px">
      <span class="muted">Your OTP (mock)</span>
      <b id="otpShow">••••</b>
    </div>

    <div style="margin-top:10px">
      <label class="muted">Enter OTP to confirm COD</label>
      <div class="field">
        <input id="otpModalInput" inputmode="numeric" placeholder="4-digit OTP" maxlength="4">
      </div>
      <div class="hint">OTP expires in 5 minutes.</div>
    </div>

    <div style="display:flex;gap:10px;margin-top:12px">
      <button class="btn ghost" type="button" id="regenOtp" style="flex:1">Resend OTP</button>
      <button class="btn" type="button" id="useOtp" style="flex:1">Use OTP</button>
    </div>
  </div>
</div>

<?php require_once __DIR__ . "/../partials/footer.php"; ?>

<script>
  const tabs = document.querySelectorAll('.tab');
  const methodInput = document.getElementById('method');
  const payBtn = document.getElementById('payBtn');

  const boxCard = document.getElementById('box-card');
  const boxUpi = document.getElementById('box-upi');
  const boxPaypal = document.getElementById('box-paypal');
  const boxCod = document.getElementById('box-cod');

  const boxes = {
    card: boxCard,
    upi: boxUpi,
    paypal: boxPaypal,
    cod: boxCod
  };

  function toggleInputs(box, enabled) {
    if (!box) return;
    const fields = box.querySelectorAll('input, select, textarea, button');
    fields.forEach(el => {
      if (el.id === 'sendOtp') {
        el.disabled = !enabled;
      } else if (el.type !== 'hidden') {
        el.disabled = !enabled;
      }
    });
  }

  function updatePayButton(tabName) {
    let label = 'Pay by Card';
    if (tabName === 'upi') label = 'Pay by UPI';
    if (tabName === 'paypal') label = 'Pay with PayPal';
    if (tabName === 'cod') label = 'Confirm COD';
    payBtn.textContent = `${label} • Pay ₹ <?= e($amountFmt) ?> (Mock)`;
  }

  function setActive(tabName) {
    tabs.forEach(tab => {
      tab.classList.toggle('active', tab.dataset.tab === tabName);
    });

    Object.keys(boxes).forEach(key => {
      const active = key === tabName;
      boxes[key].classList.toggle('active', active);
      toggleInputs(boxes[key], active);
    });

    methodInput.value = tabName;
    updatePayButton(tabName);
  }

  tabs.forEach(tab => {
    tab.addEventListener('click', function () {
      setActive(this.dataset.tab);
    });
  });

  setActive('card');

  const cardNo = document.getElementById('card_no');
  if (cardNo) {
    cardNo.addEventListener('input', function () {
      let v = this.value.replace(/\D/g, '').slice(0, 19);
      this.value = v.replace(/(.{4})/g, '$1 ').trim();
    });
  }

  const cardExp = document.getElementById('card_exp');
  if (cardExp) {
    cardExp.addEventListener('input', function () {
      let v = this.value.replace(/\D/g, '').slice(0, 4);
      if (v.length >= 3) {
        v = v.slice(0, 2) + '/' + v.slice(2);
      }
      this.value = v;
    });
  }

  const codOverlay = document.getElementById('codOverlay');
  const otpShow = document.getElementById('otpShow');
  const otpModalInput = document.getElementById('otpModalInput');
  const closeCod = document.getElementById('closeCod');
  const regenOtp = document.getElementById('regenOtp');
  const useOtp = document.getElementById('useOtp');
  const sendOtp = document.getElementById('sendOtp');
  const otpField = document.getElementById('cod_otp');
  const otpHint = document.getElementById('otpHint');

  async function fetchOtp() {
    const res = await fetch('/demo_u1/sdp-electroshop/user/payment_mock.php?order_id=<?= (int)$order_id ?>&ajax=otp', {
      credentials: 'same-origin'
    });

    const data = await res.json();
    if (!data || !data.ok) {
      throw new Error((data && data.msg) ? data.msg : 'OTP generation failed');
    }
    return data.otp;
  }

  async function openCodOtp(forceNew = true) {
    try {
      codOverlay.classList.add('show');
      otpShow.textContent = '••••';
      otpModalInput.value = '';

      if (forceNew) {
        const otp = await fetchOtp();
        otpShow.textContent = otp;
        if (otpHint) {
          otpHint.textContent = 'OTP generated. Please enter OTP to confirm COD.';
        }
      }

      setTimeout(() => otpModalInput.focus(), 80);
    } catch (err) {
      if (otpHint) {
        otpHint.textContent = 'Could not generate OTP. Please try again.';
      }
    }
  }

  if (sendOtp) {
    sendOtp.addEventListener('click', () => openCodOtp(true));
  }

  if (closeCod) {
    closeCod.addEventListener('click', () => {
      codOverlay.classList.remove('show');
    });
  }

  if (regenOtp) {
    regenOtp.addEventListener('click', () => openCodOtp(true));
  }

  if (useOtp) {
    useOtp.addEventListener('click', () => {
      if (otpField) {
        otpField.value = (otpModalInput.value || '').replace(/\D/g, '').slice(0, 4);
        otpField.focus();
      }
      codOverlay.classList.remove('show');
    });
  }

  const form = document.getElementById('payForm');
  const overlay = document.getElementById('overlay');
  const barFill = document.getElementById('barFill');
  const steps = Array.from(document.querySelectorAll('.step'));

  form.addEventListener('submit', function (e) {
    e.preventDefault();

    document.getElementById('do_pay').value = '1';

    overlay.classList.add('show');
    barFill.style.width = '0%';
    steps.forEach(step => step.classList.remove('done'));

    const timings = [700, 900, 900, 800];
    const total = timings.reduce((a, b) => a + b, 0);
    let elapsed = 0;
    let i = 0;

    function markStep(index) {
      steps[index].classList.add('done');
      const pct = Math.min(100, Math.round((elapsed / total) * 100));
      barFill.style.width = pct + '%';
    }

    function run() {
      if (i >= steps.length) {
        barFill.style.width = '100%';
        setTimeout(() => form.submit(), 450);
        return;
      }

      setTimeout(() => {
        elapsed += timings[i];
        markStep(i);
        i++;
        run();
      }, timings[i]);
    }

    run();
  });
</script>

</body>
</html>