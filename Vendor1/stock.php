<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$vendor_id = (int)($_SESSION['uid'] ?? 0);
$msg=""; $err="";

if(isset($_POST['update_stock'])){
  $pid = (int)($_POST['product_id'] ?? 0);
  $qty = (int)($_POST['stock_qty'] ?? 0);
  if($pid<=0) $err="Invalid product.";
  elseif($qty<0) $err="Stock cannot be negative.";
  else{
    $up = $conn->prepare("UPDATE products SET stock_qty=? WHERE id=? AND vendor_id=?");
    $up->bind_param("iii",$qty,$pid,$vendor_id);
    $up->execute();
    $msg="Stock updated.";
  }
}

$st = $conn->prepare("SELECT id,name,stock_qty,status FROM products WHERE vendor_id=? ORDER BY stock_qty ASC, id DESC");
$st->bind_param("i",$vendor_id);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

// low stock threshold
$lowThreshold = 5;
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Vendor • Stock</title>
<style>
/* ✅ LIGHT THEME (same structure, only colors/styles changed) */
:root{
  --bg1:#f6f8ff;--bg2:#eef3ff;
  --text:rgba(12,20,40,.92);--muted:rgba(12,20,40,.62);
  --line:rgba(20,40,90,.14);
  --accent:#2563eb;--accent2:#7c3aed;
  --good:#22c55e;--bad:#ef4444;--warn:#f59e0b;
  --r:22px;--shadow:0 20px 60px rgba(10,20,40,.18);
  --card:rgba(255,255,255,.78);
  --chip:rgba(255,255,255,.70);
}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
  radial-gradient(900px 500px at 15% 20%, rgba(37,99,235,.14), transparent 60%),
  radial-gradient(800px 520px at 85% 25%, rgba(124,58,237,.12), transparent 60%),
  linear-gradient(180deg,var(--bg1),var(--bg2))
}
.wrap{max-width:1100px;margin:0 auto;padding:22px 16px 40px}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
  padding:14px;border:1px solid var(--line);border-radius:var(--r);
  background:var(--card);backdrop-filter:blur(14px);box-shadow:var(--shadow)}
.nav{display:flex;gap:10px;flex-wrap:wrap}
.nav a{color:var(--text);text-decoration:none;opacity:.9;padding:10px 12px;border:1px solid rgba(20,40,90,.14);
  border-radius:999px;background:var(--chip)}
.nav a:hover{opacity:1}
.card{margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
  background:linear-gradient(180deg, rgba(255,255,255,.82), rgba(255,255,255,.70));
  box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
.msg{margin-top:10px;border-radius:16px;padding:12px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.72);font-size:13.5px}
.tbl{margin-top:12px;border:1px solid rgba(20,40,90,.14);border-radius:14px;overflow:hidden;background:rgba(255,255,255,.82)}
table{width:100%;border-collapse:collapse}
th,td{padding:10px 10px;border-bottom:1px solid rgba(20,40,90,.10);text-align:left;font-size:13.5px}
th{font-size:12px;text-transform:uppercase;letter-spacing:.3px;color:rgba(12,20,40,.70);background:rgba(37,99,235,.06)}
.badge{font-size:12px;font-weight:1000;padding:6px 10px;border-radius:999px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.80)}
.low{background:rgba(245,158,11,.16)} .off{background:rgba(239,68,68,.14)}
input{width:90px;border:1px solid rgba(20,40,90,.18);background:rgba(255,255,255,.92);color:var(--text);padding:10px 12px;border-radius:12px;outline:0}
.btn{cursor:pointer;border:0;padding:10px 12px;border-radius:14px;font-weight:900;
  background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));color:#fff}
.btn:hover{filter:brightness(1.03)}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div><b>ElectroCart • Vendor</b><div class="muted">Stock</div></div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/vendor/products.php">Products</a>
      <a href="/demo_u1/sdp-electroshop/vendor/orders.php">Orders</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <div class="muted">Low stock warning at ≤ <?= (int)$lowThreshold ?>.</div>
    <?php if($msg): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
    <?php if($err): ?><div class="msg"><?= e($err) ?></div><?php endif; ?>

    <div class="tbl">
      <table>
        <thead><tr><th>Product</th><th>Status</th><th>Stock</th><th>Update</th></tr></thead>
        <tbody>
          <?php foreach($rows as $r): ?>
            <tr>
              <td style="font-weight:1000"><?= e($r['name']) ?></td>
              <td>
                <?php if(($r['status'] ?? '') === 'active'): ?>
                  <span class="badge">ACTIVE</span>
                <?php else: ?>
                  <span class="badge off">INACTIVE</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if((int)$r['stock_qty'] <= $lowThreshold): ?>
                  <span class="badge low">LOW: <?= (int)$r['stock_qty'] ?></span>
                <?php else: ?>
                  <span class="badge"><?= (int)$r['stock_qty'] ?></span>
                <?php endif; ?>
              </td>
              <td>
                <form method="post" style="display:flex;gap:8px;align-items:center;margin:0">
                  <input type="hidden" name="product_id" value="<?= (int)$r['id'] ?>">
                  <input type="number" min="0" name="stock_qty" value="<?= (int)$r['stock_qty'] ?>">
                  <button class="btn" name="update_stock">Save</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
