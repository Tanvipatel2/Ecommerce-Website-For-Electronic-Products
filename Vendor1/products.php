<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

$vendor_id = (int)($_SESSION['uid'] ?? 0);
$msg=""; $err="";

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Deactivate product (soft delete)
if (isset($_POST['deactivate'])) {
  $pid = (int)($_POST['product_id'] ?? 0);
  if ($pid > 0) {
    $st = $conn->prepare("UPDATE products SET status='inactive' WHERE id=? AND vendor_id=?");
    $st->bind_param("ii", $pid, $vendor_id);
    $st->execute();
    $msg = "Product deactivated.";
  }
}

// Fetch products
$st = $conn->prepare("SELECT p.*, c.name AS category_name
  FROM products p
  LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.vendor_id=?
  ORDER BY p.id DESC");
$st->bind_param("i", $vendor_id);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

$active = 0; $inactive=0; $low=0;
foreach($rows as $r){
  if (($r['status'] ?? '') === 'active') $active++; else $inactive++;
  if ((int)$r['stock_qty'] <= 5) $low++;
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Vendor • Products</title>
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
.wrap{max-width:1200px;margin:0 auto;padding:22px 16px 40px}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
  padding:14px;border:1px solid var(--line);border-radius:var(--r);
  background:var(--card);backdrop-filter:blur(14px);box-shadow:var(--shadow)}
.nav{display:flex;gap:10px;flex-wrap:wrap}
.nav a{color:var(--text);text-decoration:none;opacity:.9;padding:10px 12px;border:1px solid rgba(20,40,90,.14);
  border-radius:999px;background:var(--chip);transition:transform .15s ease, opacity .15s ease}
.nav a:hover{opacity:1;transform:translateY(-1px)}
.card{margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
  background:linear-gradient(180deg, rgba(255,255,255,.82), rgba(255,255,255,.70));
  box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
.p{border:1px solid rgba(20,40,90,.14);border-radius:18px;padding:14px;background:rgba(255,255,255,.72);transition:transform .15s ease}
.p:hover{transform:translateY(-2px)}
.thumb{width:100%;height:170px;border-radius:16px;object-fit:cover;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.70)}
.row{display:flex;justify-content:space-between;gap:10px;align-items:center;margin-top:10px}
.badge{font-size:12px;font-weight:900;padding:6px 10px;border-radius:999px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.80)}
.bA{background:rgba(34,197,94,.14)} .bI{background:rgba(239,68,68,.14)} .bL{background:rgba(245,158,11,.16)}
.btn{cursor:pointer;border:0;padding:10px 12px;border-radius:14px;font-weight:900;
  background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));color:#fff;text-decoration:none;display:inline-flex;justify-content:center}
.btn:hover{filter:brightness(1.03)}
.btn.ghost{background:rgba(255,255,255,.70);color:var(--text);border:1px solid rgba(20,40,90,.14)}
.btn.danger{background:rgba(239,68,68,.12);color:var(--text);border:1px solid rgba(239,68,68,.28)}
.msg{margin-top:10px;border-radius:16px;padding:12px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.72);font-size:13.5px}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div><b>ElectroCart • Vendor</b><div class="muted">Products</div></div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/vendor/product_add.php">+ Add Product</a>
      <a href="/demo_u1/sdp-electroshop/vendor/orders.php">Orders</a>
      <a href="/demo_u1/sdp-electroshop/vendor/stock.php">Stock</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <div class="row">
      <div class="muted">Active: <b><?= $active ?></b> • Inactive: <b><?= $inactive ?></b> • Low stock (≤5): <b><?= $low ?></b></div>
      <a class="btn" href="/demo_u1/sdp-electroshop/vendor/product_add.php">Add product</a>
    </div>
    <?php if($msg): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
    <?php if($err): ?><div class="msg"><?= e($err) ?></div><?php endif; ?>

    <?php if(!$rows): ?>
      <div class="muted" style="margin-top:12px">No products yet. Add your first product.</div>
    <?php else: ?>
      <div class="grid" style="margin-top:12px">
        <?php foreach($rows as $r): ?>
          <div class="p">
            <?php if(!empty($r['image_path'])): ?>
              <img class="thumb" src="/demo_u1/sdp-electroshop/<?= e($r['image_path']) ?>" alt="">
            <?php else: ?>
              <div class="thumb"></div>
            <?php endif; ?>

            <div style="margin-top:10px;font-weight:1000"><?= e($r['name']) ?></div>
            <div class="muted"><?= e($r['brand']) ?> • <?= e($r['category_name'] ?? '—') ?></div>

            <div class="row">
              <div>
                <div style="font-weight:1000">₹ <?= number_format((float)$r['price'],2) ?></div>
                <div class="muted">Stock: <?= (int)$r['stock_qty'] ?></div>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end">
                <?php if(($r['status'] ?? '') === 'active'): ?>
                  <span class="badge bA">ACTIVE</span>
                <?php else: ?>
                  <span class="badge bI">INACTIVE</span>
                <?php endif; ?>
                <?php if((int)$r['stock_qty'] <= 5): ?>
                  <span class="badge bL">LOW</span>
                <?php endif; ?>
              </div>
            </div>

            <div class="row">
              <a class="btn ghost" href="/demo_u1/sdp-electroshop/vendor/product_edit.php?id=<?= (int)$r['id'] ?>">Edit</a>
              <?php if(($r['status'] ?? '') === 'active'): ?>
                <form method="post" style="margin:0">
                  <input type="hidden" name="product_id" value="<?= (int)$r['id'] ?>">
                  <button class="btn danger" name="deactivate" onclick="return confirm('Deactivate this product?')">Deactivate</button>
                </form>
              <?php else: ?>
                <span class="muted">Hidden from users</span>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
