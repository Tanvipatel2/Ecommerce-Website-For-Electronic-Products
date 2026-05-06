<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$uid = (int)($_SESSION['uid'] ?? 0);

$methodFilter = $_GET['method'] ?? 'all';
$allowed = ['all','card','upi','paypal','cod'];
if (!in_array($methodFilter, $allowed, true)) $methodFilter = 'all';

$sql = "
  SELECT 
    p.id AS pay_id, p.order_id, p.method, p.amount, p.gateway_ref, p.status AS pay_status, p.created_at AS paid_at,
    o.order_no, o.total AS order_total, o.status AS order_status
  FROM payments p
  JOIN orders o ON o.id = p.order_id
  WHERE o.user_id = ?
";
if ($methodFilter !== 'all') $sql .= " AND p.method = ? ";
$sql .= " ORDER BY p.id DESC";

if ($methodFilter !== 'all') {
  $st = $conn->prepare($sql);
  $st->bind_param("is", $uid, $methodFilter);
} else {
  $st = $conn->prepare($sql);
  $st->bind_param("i", $uid);
}
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Payment History • ElectroCart</title>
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
      --warn:#f59e0b;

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

    .wrap{max-width:1100px;margin:0 auto;padding:22px 16px 40px}

    .topbar{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.82);
      backdrop-filter:blur(14px);
      box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards;
    }

    .nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center}

    .nav a{
      text-decoration:none;color:var(--text);opacity:.95;
      padding:10px 12px;border:1px solid rgba(15,23,42,.10);
      border-radius:999px;background:rgba(255,255,255,.74);
      transition:transform .15s ease, opacity .15s ease, background .15s ease;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }
    .nav a:hover{opacity:1;transform:translateY(-1px);background:rgba(255,255,255,.92)}

    .pill{
      display:inline-flex;align-items:center;gap:10px;padding:10px 12px;border-radius:999px;
      border:1px solid rgba(56,189,248,.35);
      background:rgba(56,189,248,.12);
      font-weight:1000;
    }

    .card{
      margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px;
      transform:translateY(10px);opacity:0;animation:rise .6s .06s ease forwards;
    }

    .muted{color:var(--muted)}

    .row{display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-top:10px}

    .field{
      border-radius:16px;border:1px solid var(--fieldBorder);
      background:var(--fieldBg);overflow:hidden;min-width:220px;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    select{
      width:100%;
      border:0;outline:0;background:transparent;color:var(--text);
      padding:12px 12px;font-size:14.5px;
      appearance:none;-webkit-appearance:none
    }

    option{background:#ffffff;color:rgba(15,23,42,.92)}

    .selectWrap{position:relative}
    .selectWrap:after{
      content:"";
      position:absolute;right:14px;top:50%;
      width:10px;height:10px;
      border-right:2px solid rgba(15,23,42,.55);
      border-bottom:2px solid rgba(15,23,42,.55);
      transform:translateY(-60%) rotate(45deg);
      pointer-events:none;opacity:.9
    }
    .selectWrap select{padding-right:42px}

    .tableWrap{
      margin-top:12px;border:1px solid rgba(15,23,42,.10);
      border-radius:18px;overflow:hidden;
      background:rgba(255,255,255,.70);
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    table{width:100%;border-collapse:collapse}

    th,td{
      padding:12px 12px;
      border-bottom:1px solid rgba(15,23,42,.08);
      text-align:left;font-size:14px;vertical-align:middle
    }

    th{
      color:rgba(15,23,42,.75);
      font-size:12.5px;letter-spacing:.3px;text-transform:uppercase;
      background:rgba(2,6,23,.03)
    }

    tr:hover td{background:rgba(2,6,23,.02)}

    .tag{
      display:inline-flex;align-items:center;gap:8px;
      padding:8px 10px;border-radius:999px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.70);
      font-weight:1000
    }
    .tag.ok{border-color:rgba(22,163,74,.25);background:rgba(22,163,74,.10)}
    .tag.bad{border-color:rgba(225,29,72,.25);background:rgba(225,29,72,.10)}

    .btn{
      cursor:pointer;border:0;padding:10px 12px;border-radius:16px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;
      text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:10px;
      box-shadow:0 10px 24px rgba(2,6,23,.10);
      white-space:nowrap;
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.02)}

    .btn.ghost{
      background:rgba(255,255,255,.74);
      color:var(--text);
      border:1px solid rgba(15,23,42,.12);
      font-weight:900;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }

    @keyframes rise{to{transform:translateY(0);opacity:1}}
  </style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div style="font-weight:1100;letter-spacing:.2px">ElectroCart • Payments</div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/user/products.php">Products</a>
      <a href="/demo_u1/sdp-electroshop/user/orders.php">Orders</a>
      <a class="pill" href="/demo_u1/sdp-electroshop/user/payment_history.php">Payments</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <h2 style="margin:0 0 6px">Payment history</h2>
    <div class="muted">Filter payments by method and download invoices for paid orders.</div>

    <div class="row">
      <div class="selectWrap field">
        <select id="method">
          <option value="all" <?= $methodFilter==='all'?'selected':'' ?>>All methods</option>
          <option value="card" <?= $methodFilter==='card'?'selected':'' ?>>Card</option>
          <option value="upi" <?= $methodFilter==='upi'?'selected':'' ?>>UPI</option>
          <option value="paypal" <?= $methodFilter==='paypal'?'selected':'' ?>>PayPal</option>
          <option value="cod" <?= $methodFilter==='cod'?'selected':'' ?>>COD</option>
        </select>
      </div>
      <a class="btn ghost" href="/sdp-electroshop/user/orders.php">Back to orders</a>
    </div>

    <?php if (empty($rows)): ?>
      <div class="muted" style="margin-top:12px">No payments found.</div>
    <?php else: ?>
      <div class="tableWrap">
        <table>
          <thead>
            <tr>
              <th>Order</th>
              <th>Method</th>
              <th>Amount</th>
              <th>Gateway Ref</th>
              <th>Status</th>
              <th>Date</th>
              <th>Invoice</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($rows as $r): ?>
              <?php $ok = (strtoupper((string)$r['pay_status']) === 'SUCCESS'); ?>
              <tr>
                <td style="font-weight:1100">
                  <a class="btn ghost" style="padding:8px 10px;border-radius:14px" href="/demo_u1/sdp-electroshop/user/order_view.php?order_id=<?= (int)$r['order_id'] ?>">
                    <?= e($r['order_no']) ?>
                  </a>
                </td>
                <td><?= strtoupper(e($r['method'])) ?></td>
                <td style="font-weight:1100">₹ <?= number_format((float)$r['amount'], 2) ?></td>
                <td class="muted" style="font-size:12.5px"><?= e($r['gateway_ref']) ?></td>
                <td><span class="tag <?= $ok ? 'ok' : 'bad' ?>"><?= e($r['pay_status']) ?></span></td>
                <td class="muted" style="font-size:12.5px"><?= e($r['paid_at']) ?></td>
                <td>
                  <?php if (($r['order_status'] ?? '') === 'paid'): ?>
                    <a class="btn" style="padding:8px 10px;border-radius:14px" href="/demo_u1/sdp-electroshop/user/invoice.php?order_id=<?= (int)$r['order_id'] ?>">Invoice</a>
                  <?php else: ?>
                    <span class="muted">—</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<script>
  const sel = document.getElementById('method');
  sel.addEventListener('change', () => {
    const v = sel.value;
    const url = new URL(window.location.href);
    url.searchParams.set('method', v);
    window.location.href = url.toString();
  });
</script>
</body>
</html>
