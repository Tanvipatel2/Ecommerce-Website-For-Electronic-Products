<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

$uid = (int)$_SESSION['uid'];
$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) { echo "Invalid order"; exit; }

/* ✅ Safe escape helper */
if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

// Order ownership check
$st = $conn->prepare("SELECT * FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$order = $st->get_result()->fetch_assoc();
if (!$order) { echo "Order not found"; exit; }

// Items
$it = $conn->prepare("
  SELECT 
    oi.product_id, oi.price, oi.qty,
    p.name, p.brand,
    c.name AS category_name
  FROM order_items oi
  JOIN products p ON p.id = oi.product_id
  JOIN categories c ON c.id = p.category_id
  WHERE oi.order_id=?
  ORDER BY oi.id ASC
");
$it->bind_param("i", $order_id);
$it->execute();
$items = $it->get_result()->fetch_all(MYSQLI_ASSOC);

$subtotal = (float)$order['subtotal'];
$shipping = (float)$order['shipping_fee'];
$discount = (float)$order['discount'];
$total = (float)$order['total'];
$status = strtolower((string)$order['status']);

$invoice_no = "INV-" . preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string)$order['order_no']));
$issue_date = date('Y-m-d');
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Invoice <?= e($invoice_no) ?></title>
  <style>
    /* ✅ LIGHT THEME ONLY (structure unchanged) */
    :root{
      --bg1:#f4f7fb;--bg2:#ffffff;
      --text:#1f2937;--muted:#6b7280;
      --line:rgba(31,41,55,.12);
      --accent:#60a5fa;--accent2:#6366f1;
      --r:22px;--shadow:0 12px 30px rgba(0,0,0,.06);
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background: linear-gradient(180deg,var(--bg1),var(--bg2));
    }
    .wrap{max-width:980px;margin:0 auto;padding:22px 16px 40px}
    .topbar{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:#ffffff;box-shadow:var(--shadow)
    }
    .btn{
      cursor:pointer;border:0;padding:10px 12px;border-radius:16px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:10px
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.04)}
    .btn.ghost{background:#ffffff;color:var(--text);border:1px solid var(--line)}
    .card{
      margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
      background:#ffffff;box-shadow:var(--shadow);padding:16px
    }
    .muted{color:var(--muted)}
    .inv{
      margin-top:12px;border-radius:20px;background:#ffffff;color:var(--text);
      padding:22px;border:1px solid rgba(31,41,55,.12)
    }
    .inv *{color:var(--text)}
    .head{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap}
    .brand{display:flex;gap:12px;align-items:center}
    .logo{width:44px;height:44px;border-radius:14px;background:radial-gradient(circle at 30% 30%, var(--accent), var(--accent2))}
    .title{font-size:22px;font-weight:1100;margin:0}
    .meta{display:grid;gap:6px;font-size:13px}
    .grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:14px}
    @media(max-width:700px){.grid{grid-template-columns:1fr}}
    .box{border:1px solid rgba(31,41,55,.12);border-radius:16px;padding:12px;background:#f8fafc}
    .box h4{margin:0 0 6px;font-size:12px;letter-spacing:.3px;text-transform:uppercase;color:rgba(31,41,55,.65)}
    .box p{margin:0;font-size:13px;line-height:1.4}
    table{width:100%;border-collapse:collapse;margin-top:14px}
    th,td{padding:10px 10px;border-bottom:1px solid rgba(31,41,55,.10);text-align:left;font-size:13px;vertical-align:top}
    th{font-size:11px;text-transform:uppercase;letter-spacing:.3px;color:rgba(31,41,55,.60);background:#f8fafc}
    .right{text-align:right}
    .totals{margin-top:12px;display:grid;gap:8px;max-width:360px;margin-left:auto}
    .trow{display:flex;justify-content:space-between;gap:10px;font-size:13px}
    .trow.total{font-weight:1100;font-size:15px;padding-top:8px;border-top:1px dashed rgba(31,41,55,.28)}
    .note{margin-top:14px;font-size:12px;color:rgba(31,41,55,.65)}
    .warn{
      margin-top:12px;border-radius:16px;padding:12px;
      border:1px solid rgba(251,113,133,.35);background:rgba(251,113,133,.10);
      color:rgba(159,18,57,.95)
    }

    /* PRINT */
    @media print{
      body{background:#fff}
      .topbar,.card .controls,.warn{display:none !important}
      .wrap{padding:0;margin:0;max-width:none}
      .card{border:0;box-shadow:none;background:transparent;padding:0;margin:0}
      .inv{border:0}
    }
  </style>
</head>

<!-- ✅ footer light override compatible -->
<body class="lightPage">
<div class="wrap">
  <div class="topbar">
    <div style="font-weight:1100;letter-spacing:.2px">ElectroCart • Invoice</div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/order_view.php?order_id=<?= (int)$order_id ?>">Back</a>
      <button class="btn" onclick="window.print()">Print / Save as PDF</button>
    </div>
  </div>

  <div class="card">
    <div class="controls muted">Tip: Click <b>Print / Save as PDF</b> → select “Save as PDF”.</div>

    <?php if ($status !== 'paid'): ?>
      <div class="warn">
        <b>Invoice not available:</b> This order is <b><?= e(strtoupper($status)) ?></b>. Invoice is generated only after payment.
      </div>
    <?php endif; ?>

    <div class="inv">
      <div class="head">
        <div class="brand">
          <div class="logo"></div>
          <div>
            <p class="title">ElectroCart Pvt Ltd</p>
            <div class="meta">
              <div><b>GSTIN:</b> MOCK-GST-123456</div>
              <div><b>Support:</b> support@electrocart.test</div>
              <div><b>Website:</b> localhost/demo_u1/sdp-electroshop</div>
            </div>
          </div>
        </div>

        <div class="meta" style="text-align:right">
          <div style="font-size:18px;font-weight:1100">INVOICE</div>
          <div><b>Invoice No:</b> <?= e($invoice_no) ?></div>
          <div><b>Order No:</b> <?= e($order['order_no']) ?></div>
          <div><b>Issued:</b> <?= e($issue_date) ?></div>
          <div><b>Order Date:</b> <?= e(substr((string)$order['created_at'],0,10)) ?></div>
          <div><b>Status:</b> <?= e(strtoupper((string)$order['status'])) ?></div>
        </div>
      </div>

      <div class="grid">
        <div class="box">
          <h4>Billed To</h4>
          <p><b>User ID:</b> <?= (int)$uid ?></p>
          <p><b>Shipping Address:</b><br><?= nl2br(e($order['shipping_address'] ?? '-')) ?></p>
          <p><b>Delivery Date:</b> <?= e($order['delivery_date'] ?? '-') ?></p>
        </div>

        <div class="box">
          <h4>Payment / Terms</h4>
          <p><b>Payment:</b> Mock Gateway</p>
          <p><b>Currency:</b> INR (₹)</p>
          <p><b>Returns:</b> Subject to store policy (mock)</p>
        </div>
      </div>

      <table>
        <thead>
          <tr>
            <th>Item</th>
            <th>Category</th>
            <th class="right">Qty</th>
            <th class="right">Unit Price</th>
            <th class="right">Line Total</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($items as $r): ?>
            <?php
              $qty = (int)$r['qty'];
              $price = (float)$r['price'];
              $line = $qty * $price;
            ?>
            <tr>
              <td>
                <b><?= e($r['name']) ?></b><br>
                <span style="color:rgba(31,41,55,.65);font-size:12px"><?= e($r['brand']) ?></span>
              </td>
              <td><?= e($r['category_name']) ?></td>
              <td class="right"><?= $qty ?></td>
              <td class="right">₹ <?= number_format($price, 2) ?></td>
              <td class="right"><b>₹ <?= number_format($line, 2) ?></b></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>

      <div class="totals">
        <div class="trow"><span>Subtotal</span><span>₹ <?= number_format($subtotal,2) ?></span></div>
        <div class="trow"><span>Shipping</span><span>₹ <?= number_format($shipping,2) ?></span></div>
        <div class="trow"><span>Discount</span><span>- ₹ <?= number_format($discount,2) ?></span></div>
        <div class="trow total"><span>Total</span><span>₹ <?= number_format($total,2) ?></span></div>
      </div>

      <div class="note">
        This invoice is generated by ElectroCart (mock ecommerce project). No real payment is processed.
      </div>
    </div>
  </div>
</div>
</body>
</html>
