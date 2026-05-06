<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

if (session_status() === PHP_SESSION_NONE) session_start();
require_role('user');

/** ✅ Support both session keys */
$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];

$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) { echo "Invalid order"; exit; }
if ($uid <= 0) { echo "Session expired. Please login again."; exit; }

// ✅ Safe escape helper
if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

// Fetch order (ownership check)
$st = $conn->prepare("SELECT * FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$order = $st->get_result()->fetch_assoc();
$st->close();
if (!$order) { echo "Order not found"; exit; }

// Fetch items + product details
$it = $conn->prepare("
  SELECT 
    oi.product_id, oi.vendor_id, oi.price, oi.qty,
    p.name, p.brand, p.image_path,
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
$it->close();

if (empty($items)) { echo "No items found for this order"; exit; }

$subtotal = (float)$order['subtotal'];
$shipping = (float)$order['shipping_fee'];
$discount = (float)$order['discount'];
$total = (float)$order['total'];
$status = (string)$order['status'];

function statusBadge($s){
  $s = strtolower((string)$s);
  if ($s === 'paid') return ['PAID','paid'];
  if ($s === 'pending') return ['PENDING','pending'];
  if ($s === 'packed') return ['PACKED','other'];
  if ($s === 'shipped') return ['SHIPPED','other'];
  if ($s === 'delivered') return ['DELIVERED','delivered'];
  if ($s === 'cancelled') return ['CANCELLED','bad'];
  return [strtoupper($s),'other'];
}
[$statusLabel, $statusClass] = statusBadge($status);

/** ✅ Fetch latest return request for this order */
$return = null;
try {
  $rr = $conn->prepare("
    SELECT id, status, reason, admin_note, requested_at, decided_at
    FROM return_requests
    WHERE user_id=? AND order_id=?
    ORDER BY id DESC
    LIMIT 1
  ");
  $rr->bind_param("ii", $uid, $order_id);
  $rr->execute();
  $return = $rr->get_result()->fetch_assoc();
  $rr->close();
} catch (Throwable $e) {
  $return = null;
}

/**
 * ✅ Build realistic 4-day return timeline (only if approved)
 * Day0: Approved + pickup scheduled
 * Day1: Pickup in progress
 * Day2: Picked up + received at hub
 * Day3: Quality check + refund initiated
 * Day4: Return completed
 */
function build_return_timeline(?array $return): array {
  if (!$return) return ['status'=>'', 'day'=>0, 'complete'=>false, 'steps'=>[]];

  $status = strtolower((string)($return['status'] ?? ''));
  $requestedAt = (string)($return['requested_at'] ?? '');
  $decidedAt   = (string)($return['decided_at'] ?? '');

  // base steps
  $steps = [
    ['title'=>'Return requested', 'desc'=>'We received your return request.', 'done'=>true],
    ['title'=>'Under review', 'desc'=>'Our team is verifying eligibility.', 'done'=>($status !== 'pending')],
    ['title'=>'Approved', 'desc'=>'Return approved and pickup is scheduled.', 'done'=>($status === 'approved')],
    ['title'=>'Pickup', 'desc'=>'Pickup arranged and product collected.', 'done'=>false],
    ['title'=>'Quality check', 'desc'=>'Item inspection at warehouse.', 'done'=>false],
    ['title'=>'Refund / replacement', 'desc'=>'Refund processed or replacement shipped.', 'done'=>false],
    ['title'=>'Completed', 'desc'=>'Return process finished (4 days).', 'done'=>false],
  ];

  if ($status === 'rejected') {
    // stop here
    $steps[1]['done'] = true;
    $steps[2]['done'] = false;
    return ['status'=>'rejected', 'day'=>0, 'complete'=>false, 'steps'=>$steps];
  }

  if ($status !== 'approved') {
    // pending: only first step done; second not done yet
    $steps[1]['done'] = false;
    return ['status'=>'pending', 'day'=>0, 'complete'=>false, 'steps'=>$steps];
  }

  // approved => calculate day since approval (fallback requested_at)
  $start = $decidedAt ?: $requestedAt;
  $day = 0;
  try {
    $now = new DateTime("now");
    $st  = new DateTime($start);
    $d   = (int)$st->diff($now)->format('%r%a');
    if ($d < 0) $d = 0;
    if ($d > 4) $d = 4;
    $day = $d;
  } catch (Throwable $e) { $day = 0; }

  // mark dynamic stages
  // Day0 => Approved done, Pickup scheduled started
  $steps[3]['done'] = ($day >= 1);
  $steps[4]['done'] = ($day >= 2);
  $steps[5]['done'] = ($day >= 3);
  $steps[6]['done'] = ($day >= 4);

  return ['status'=>'approved', 'day'=>$day, 'complete'=>($day>=4), 'steps'=>$steps];
}

$rt = build_return_timeline($return);
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Order Details • ElectroCart</title>
  <style>
    :root{
      --bg1:#f4f7fb;--bg2:#ffffff;
      --text:#1f2937;--muted:#6b7280;
      --line:rgba(31,41,55,.12);
      --accent:#60a5fa;--accent2:#6366f1;
      --good:#22c55e;--bad:#fb7185;--warn:#f59e0b;
      --r:22px;--shadow:0 12px 30px rgba(0,0,0,.06);
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;color:var(--text);
      font-family:system-ui;
      background: linear-gradient(180deg,var(--bg1),var(--bg2));
    }
    .wrap{max-width:1200px;margin:0 auto;padding:22px 16px 40px}
    .topbar{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:#ffffff;box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards;
    }
    .nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
    .nav a{
      text-decoration:none;color:var(--text);opacity:.9;padding:10px 12px;
      border:1px solid var(--line);border-radius:999px;background:#f8fafc;
      transition:transform .15s ease, opacity .15s ease;
    }
    .nav a:hover{opacity:1;transform:translateY(-1px)}
    .pill{
      display:inline-flex;align-items:center;gap:10px;padding:10px 12px;border-radius:999px;
      border:1px solid rgba(96,165,250,.40);
      background:rgba(96,165,250,.12);
      font-weight:1000;
    }
    .grid{display:grid;grid-template-columns: 1.2fr .8fr;gap:16px;margin-top:16px}
    @media(max-width:980px){.grid{grid-template-columns:1fr}}
    .card{
      border:1px solid var(--line);border-radius:var(--r);
      background:#ffffff;box-shadow:var(--shadow);padding:16px;
      transform:translateY(10px);opacity:0;animation:rise .6s .06s ease forwards;
    }
    .muted{color:var(--muted)}
    .tag{
      display:inline-flex;align-items:center;gap:8px;padding:8px 10px;border-radius:999px;
      border:1px solid var(--line);background:#f8fafc;font-weight:1000;
      color:rgba(31,41,55,.85);
    }
    .tag.paid{border-color:rgba(34,197,94,.35);background:rgba(34,197,94,.10)}
    .tag.pending{border-color:rgba(245,158,11,.35);background:rgba(245,158,11,.10)}
    .tag.delivered{border-color:rgba(34,197,94,.35);background:rgba(34,197,94,.10)}
    .tag.bad{border-color:rgba(251,113,133,.35);background:rgba(251,113,133,.10)}
    .tag.other{border-color:rgba(96,165,250,.25);background:rgba(96,165,250,.08)}
    .tableWrap{margin-top:12px;border:1px solid var(--line);border-radius:18px;overflow:hidden}
    table{width:100%;border-collapse:collapse}
    th,td{
      padding:12px 12px;border-bottom:1px solid rgba(31,41,55,.08);
      text-align:left;font-size:14px;vertical-align:middle
    }
    th{
      color:rgba(31,41,55,.78);font-size:12.5px;letter-spacing:.3px;text-transform:uppercase;
      background:#f8fafc
    }
    tr:hover td{background:rgba(31,41,55,.03)}
    .thumb{
      width:44px;height:44px;border-radius:14px;object-fit:cover;
      border:1px solid rgba(31,41,55,.14);background:#f3f4f6;display:inline-block;
    }
    .btn{
      cursor:pointer;border:0;padding:10px 12px;border-radius:16px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:10px
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.04)}
    .btn.ghost{
      background:#ffffff;color:var(--text);
      border:1px solid var(--line);font-weight:900
    }
    .sum{display:grid;gap:10px;margin-top:12px}
    .sumRow{
      display:flex;justify-content:space-between;gap:10px;padding:10px 12px;
      border:1px solid var(--line);border-radius:16px;background:#f8fafc
    }

    /* ✅ Return tracking (added inside same card structure) */
    .trackBox{
      margin-top:14px;
      border:1px solid var(--line);
      border-radius:18px;
      background:#f8fafc;
      padding:12px;
    }
    .trackHead{
      display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;
    }
    .pillSmall{
      display:inline-flex;align-items:center;gap:8px;
      padding:7px 10px;border-radius:999px;
      border:1px solid rgba(96,165,250,.25);
      background:rgba(96,165,250,.10);
      font-weight:1000;
      font-size:12px;
    }
    .pillSmall.good{border-color:rgba(34,197,94,.35);background:rgba(34,197,94,.10)}
    .pillSmall.warn{border-color:rgba(245,158,11,.35);background:rgba(245,158,11,.10)}
    .pillSmall.bad{border-color:rgba(251,113,133,.35);background:rgba(251,113,133,.10)}
    .steps{margin-top:10px;display:grid;gap:10px}
    .step{
      display:flex;gap:10px;align-items:flex-start;
      padding:10px 10px;
      border:1px solid rgba(31,41,55,.10);
      border-radius:16px;
      background:#ffffff;
    }
    .dot{
      width:12px;height:12px;border-radius:999px;
      background:rgba(107,114,128,.35);
      margin-top:4px;
    }
    .step.done .dot{background:rgba(34,197,94,.85)}
    .step .ttl{font-weight:1100}
    .bar{
      margin-top:10px;height:10px;border-radius:999px;
      background:rgba(31,41,55,.10);
      overflow:hidden;
      border:1px solid rgba(31,41,55,.10);
    }
    .fill{
      height:100%;
      width:0%;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      animation: grow .8s ease forwards;
    }
    @keyframes grow { to { width: var(--w); } }

    @keyframes rise{to{transform:translateY(0);opacity:1}}
  </style>
</head>

<body class="lightPage">
<div class="wrap">
  <div class="topbar">
    <div style="font-weight:1100;letter-spacing:.2px">ElectroCart • Order Details</div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/user/products.php">Products</a>
      <a href="/demo_u1/sdp-electroshop/user/cart.php">Cart</a>
      <a class="pill" href="/demo_u1/sdp-electroshop/user/orders.php">Orders</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="grid">
    <div class="card">
      <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center">
        <div>
          <h2 style="margin:0 0 6px"><?= e($order['order_no']) ?></h2>
          <div class="muted">Placed: <?= e($order['created_at']) ?></div>
        </div>
        <div class="tag <?= e($statusClass) ?>"><?= e($statusLabel) ?></div>
      </div>

      <div class="tableWrap">
        <table>
          <thead>
            <tr>
              <th>Item</th>
              <th>Qty</th>
              <th>Price</th>
              <th>Line</th>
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
                <td style="font-weight:1000">
                  <?php if (!empty($r['image_path'])): ?>
                    <img class="thumb" src="/demo_u1/sdp-electroshop/<?= e($r['image_path']) ?>" alt="">
                  <?php else: ?>
                    <span class="thumb"></span>
                  <?php endif; ?>
                  <span style="margin-left:10px"><?= e($r['name']) ?></span>
                  <div class="muted" style="font-weight:500;font-size:12.5px;margin-left:54px">
                    <?= e($r['brand']) ?> • <?= e($r['category_name']) ?>
                  </div>
                </td>
                <td><?= $qty ?></td>
                <td>₹ <?= number_format($price, 2) ?></td>
                <td style="font-weight:1100">₹ <?= number_format($line, 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px">
        <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/orders.php">Back</a>

        <?php if ($status === 'pending'): ?>
          <a class="btn" href="/demo_u1/sdp-electroshop/user/payment_mock.php?order_id=<?= (int)$order_id ?>">Pay now</a>
        <?php endif; ?>

        <?php if ($status === 'paid'): ?>
          <a class="btn" href="/demo_u1/sdp-electroshop/user/invoice.php?order_id=<?= (int)$order_id ?>">Download invoice</a>
        <?php endif; ?>

        <a class="btn" href="/demo_u1/sdp-electroshop/user/order_track.php?order_id=<?= (int)$order_id ?>">Order tracking</a>
      </div>
    </div>

    <div class="card">
      <h2 style="margin:0 0 6px">Delivery</h2>
      <div class="muted">Delivery date + shipping address.</div>

      <div class="sum">
        <div class="sumRow"><span class="muted">Delivery date</span><b><?= e($order['delivery_date'] ?? '-') ?></b></div>
        <div class="sumRow"><span class="muted">Shipping address</span><b style="text-align:right;max-width:62%"><?= nl2br(e($order['shipping_address'] ?? '-')) ?></b></div>

        <div class="sumRow"><span class="muted">Subtotal</span><b>₹ <?= number_format($subtotal,2) ?></b></div>
        <div class="sumRow"><span class="muted">Shipping fee</span><b>₹ <?= number_format($shipping,2) ?></b></div>
        <div class="sumRow"><span class="muted">Discount</span><b>₹ <?= number_format($discount,2) ?></b></div>
        <div class="sumRow"><span class="muted">Total</span><b>₹ <?= number_format($total,2) ?></b></div>
      </div>

      <!-- ✅ Return tracking shown here (only for this order) -->
      <?php if (!empty($return)): ?>
        <?php
          $rs = strtolower((string)($rt['status'] ?? ''));
          $day = (int)($rt['day'] ?? 0);
          $complete = !empty($rt['complete']);
          $pct = ($rs === 'approved') ? (int)round(($day / 4) * 100) : ($rs === 'pending' ? 25 : 10);

          $pillCls = ($rs === 'approved' ? 'good' : ($rs === 'pending' ? 'warn' : 'bad'));
          $pillTxt = ($rs === 'approved' ? ($complete ? "RETURN COMPLETED" : "RETURN IN PROGRESS") : ($rs === 'pending' ? "RETURN UNDER REVIEW" : "RETURN REJECTED"));
        ?>
        <div class="trackBox">
          <div class="trackHead">
            <div style="font-weight:1100">Return tracking</div>
            <span class="pillSmall <?= e($pillCls) ?>"><?= e($pillTxt) ?></span>
          </div>

          <div class="muted" style="margin-top:6px;font-size:12.5px">
            Requested: <?= e($return['requested_at'] ?? '-') ?>
            <?php if (!empty($return['decided_at'])): ?> • Decision: <?= e($return['decided_at']) ?><?php endif; ?>
            <?php if ($rs === 'approved'): ?> • Day <?= (int)$day ?> / 4<?php endif; ?>
          </div>

          <div class="bar">
            <div class="fill" style="--w: <?= (int)$pct ?>%"></div>
          </div>

          <div class="steps">
            <?php foreach (($rt['steps'] ?? []) as $s): ?>
              <div class="step <?= !empty($s['done']) ? 'done' : '' ?>">
                <span class="dot"></span>
                <div>
                  <div class="ttl"><?= e($s['title']) ?></div>
                  <div class="muted" style="font-size:12.5px;margin-top:2px"><?= e($s['desc']) ?></div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>

          <?php if ($rs === 'rejected' && !empty($return['admin_note'])): ?>
            <div class="muted" style="margin-top:10px;font-size:12.5px">
              Admin note: <b><?= e($return['admin_note']) ?></b>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="muted" style="margin-top:12px;font-size:12.5px">
        Next: payment history + invoice + returns.
      </div>
    </div>
  </div>
</div>
</body>
</html>
