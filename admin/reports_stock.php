<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

$res = $conn->query("
  SELECT p.id,p.name,p.brand,p.stock_qty,p.status,p.price,
         u.email AS vendor_email,
         c.name AS category_name
  FROM products p
  JOIN users u ON u.id=p.vendor_id
  JOIN categories c ON c.id=p.category_id
  ORDER BY p.stock_qty ASC, p.id DESC
");
$rows = $res->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Admin • Stock Report</title>
<style>
:root{--bg1:#0b1020;--bg2:#0a1638;--text:rgba(255,255,255,.92);--muted:rgba(255,255,255,.62);--line:rgba(255,255,255,.16);
--accent:#7dd3fc;--accent2:#a78bfa;--good:#34d399;--bad:#fb7185;--warn:#fbbf24;--r:22px;--shadow:0 20px 60px rgba(0,0,0,.45)}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
radial-gradient(900px 500px at 15% 20%, rgba(125,211,252,.22), transparent 60%),
radial-gradient(800px 520px at 85% 25%, rgba(167,139,250,.18), transparent 60%),
linear-gradient(180deg,var(--bg1),var(--bg2))}
.wrap{max-width:1200px;margin:0 auto;padding:22px 16px 40px}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
padding:14px;border:1px solid var(--line);border-radius:var(--r);background:rgba(255,255,255,.08);
backdrop-filter:blur(14px);box-shadow:var(--shadow)}
.nav a{text-decoration:none;color:var(--text);opacity:.88;padding:10px 12px;border:1px solid rgba(255,255,255,.12);
border-radius:999px;background:rgba(0,0,0,.10)}
.card{margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
background:linear-gradient(180deg, rgba(255,255,255,.10), rgba(255,255,255,.06));
box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
.muted{color:var(--muted)}
.tableWrap{margin-top:12px;border:1px solid rgba(255,255,255,.12);border-radius:18px;overflow:hidden}
table{width:100%;border-collapse:collapse}
th,td{padding:12px;border-bottom:1px solid rgba(255,255,255,.08);font-size:14px}
th{text-transform:uppercase;font-size:12px;letter-spacing:.3px}
.tag{padding:6px 10px;border-radius:999px;font-weight:900;font-size:12px;border:1px solid rgba(255,255,255,.12);background:rgba(0,0,0,.10)}
.tag.ok{border-color:rgba(52,211,153,.35);background:rgba(52,211,153,.10)}
.tag.bad{border-color:rgba(251,113,133,.35);background:rgba(251,113,133,.10)}
.tag.warn{border-color:rgba(251,191,36,.35);background:rgba(251,191,36,.10)}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div><b>Admin • Stock Report</b></div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/admin/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/admin/reports_orders.php">Orders Report</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <h2 style="margin:0">Stock</h2>
    <div class="muted">Sorted by lowest stock first. Low stock is flagged.</div>

    <div class="tableWrap">
      <table>
        <thead>
          <tr><th>Product</th><th>Category</th><th>Vendor</th><th>Price</th><th>Stock</th><th>Status</th></tr>
        </thead>
        <tbody>
        <?php foreach($rows as $p): ?>
          <?php
            $stock = (int)$p['stock_qty'];
            $scls = ($stock<=0) ? 'bad' : (($stock<=5) ? 'warn' : 'ok');
            $st = strtolower($p['status']);
            $pst = ($st==='active') ? 'ok' : 'bad';
          ?>
          <tr>
            <td style="font-weight:1000"><?= e($p['name']) ?><div class="muted" style="font-size:12px"><?= e($p['brand']) ?></div></td>
            <td><?= e($p['category_name']) ?></td>
            <td class="muted"><?= e($p['vendor_email']) ?></td>
            <td>₹ <?= number_format((float)$p['price'],2) ?></td>
            <td><span class="tag <?= $scls ?>"><?= $stock ?></span></td>
            <td><span class="tag <?= $pst ?>"><?= e(strtoupper($p['status'])) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
