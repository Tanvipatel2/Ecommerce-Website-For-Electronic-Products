<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

$vendor_id = (int)($_SESSION['uid'] ?? 0);
$msg=""; $err="";

$allowedStatus = ['paid','packed','shipped','delivered'];

if(isset($_POST['set_status'])){
  $order_id = (int)($_POST['order_id'] ?? 0);
  $status = $_POST['status'] ?? 'paid';
  if(!in_array($status,$allowedStatus,true)) $status='paid';

  // Vendor can update only if that order has at least one item of this vendor
  $chk = $conn->prepare("SELECT 1 FROM order_items WHERE order_id=? AND vendor_id=? LIMIT 1");
  $chk->bind_param("ii",$order_id,$vendor_id);
  $chk->execute();
  $ok = $chk->get_result()->fetch_row();

  if(!$ok){ $err="Not allowed."; }
  else{
    $up = $conn->prepare("UPDATE orders SET status=? WHERE id=?");
    $up->bind_param("si",$status,$order_id);
    $up->execute();
    $msg="Order status updated to ".$status;
  }
}

// Load vendor-visible orders (orders containing vendor items)
$st = $conn->prepare("
  SELECT o.*
  FROM orders o
  WHERE EXISTS (
    SELECT 1 FROM order_items oi
    WHERE oi.order_id = o.id AND oi.vendor_id = ?
  )
  ORDER BY o.created_at DESC
");
$st->bind_param("i",$vendor_id);
$st->execute();
$orders = $st->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Vendor • Orders</title>
<style>
/* ✅ LIGHT THEME (same structure, only colors/styles changed) */
:root{
  --bg1:#f6f8ff;
  --bg2:#eef3ff;
  --text:rgba(12,20,40,.92);
  --muted:rgba(12,20,40,.62);
  --line:rgba(20,40,90,.14);
  --accent:#2563eb;
  --accent2:#7c3aed;
  --good:#22c55e;
  --bad:#ef4444;
  --warn:#f59e0b;
  --r:22px;
  --shadow:0 20px 60px rgba(10,20,40,.18);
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
.msg{margin-top:10px;border-radius:16px;padding:12px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.72);font-size:13.5px}
.grid{display:grid;gap:12px;margin-top:12px}
.o{border:1px solid rgba(20,40,90,.14);border-radius:18px;padding:14px;background:rgba(255,255,255,.72)}
.row{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center}
.badge{font-size:12px;font-weight:1000;padding:6px 10px;border-radius:999px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.72)}
select{border:1px solid rgba(20,40,90,.18);background:rgba(255,255,255,.92);color:var(--text);padding:10px 12px;border-radius:14px;outline:0}
option{background:#ffffff;color:rgba(12,20,40,.92)}
.btn{cursor:pointer;border:0;padding:10px 12px;border-radius:14px;font-weight:900;
  background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));color:#fff}
.btn:hover{filter:brightness(1.03)}
.tbl{margin-top:10px;border:1px solid rgba(20,40,90,.14);border-radius:14px;overflow:hidden;background:rgba(255,255,255,.82)}
table{width:100%;border-collapse:collapse}
th,td{padding:10px 10px;border-bottom:1px solid rgba(20,40,90,.10);text-align:left;font-size:13.5px}
th{font-size:12px;text-transform:uppercase;letter-spacing:.3px;color:rgba(12,20,40,.70);background:rgba(37,99,235,.06)}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div><b>ElectroCart • Vendor</b><div class="muted">Orders</div></div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/vendor/products.php">Products</a>
      <a href="/demo_u1/sdp-electroshop/vendor/stock.php">Stock</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <div class="muted">Only orders that contain your items are shown.</div>
    <?php if($msg): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
    <?php if($err): ?><div class="msg"><?= e($err) ?></div><?php endif; ?>

    <?php if(!$orders): ?>
      <div class="muted" style="margin-top:12px">No orders yet.</div>
    <?php else: ?>
      <div class="grid">
        <?php foreach($orders as $o): ?>
          <?php
          // Load vendor items in this order
          $it = $conn->prepare("
            SELECT oi.qty, oi.price, p.name
            FROM order_items oi
            JOIN products p ON p.id = oi.product_id
            WHERE oi.order_id=? AND oi.vendor_id=?
          ");
          $oid=(int)$o['id'];
          $it->bind_param("ii",$oid,$vendor_id);
          $it->execute();
          $items = $it->get_result()->fetch_all(MYSQLI_ASSOC);

          $vendor_total = 0.0;
          foreach($items as $r){ $vendor_total += ((float)$r['price'] * (int)$r['qty']); }
          ?>
          <div class="o">
            <div class="row">
              <div>
                <div style="font-weight:1000"><?= e($o['order_no']) ?></div>
                <div class="muted">Placed: <?= e($o['created_at']) ?> • Delivery: <?= e($o['delivery_date'] ?? '—') ?></div>
              </div>
              <div class="row" style="gap:8px">
                <span class="badge">Order status: <?= e($o['status']) ?></span>
                <span class="badge">Your total: ₹ <?= number_format($vendor_total,2) ?></span>
              </div>
            </div>

            <div class="tbl">
              <table>
                <thead><tr><th>Item</th><th>Qty</th><th>Price</th><th>Line</th></tr></thead>
                <tbody>
                  <?php foreach($items as $r): ?>
                    <tr>
                      <td style="font-weight:900"><?= e($r['name']) ?></td>
                      <td><?= (int)$r['qty'] ?></td>
                      <td>₹ <?= number_format((float)$r['price'],2) ?></td>
                      <td style="font-weight:1000">₹ <?= number_format((float)$r['price']*(int)$r['qty'],2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <form method="post" class="row" style="margin-top:10px">
              <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
              <div class="row" style="gap:8px">
                <select name="status">
                  <option value="paid" <?= ($o['status']==='paid'?'selected':'') ?>>paid</option>
                  <option value="packed" <?= ($o['status']==='packed'?'selected':'') ?>>packed</option>
                  <option value="shipped" <?= ($o['status']==='shipped'?'selected':'') ?>>shipped</option>
                  <option value="delivered" <?= ($o['status']==='delivered'?'selected':'') ?>>delivered</option>
                </select>
                <button class="btn" name="set_status">Update status</button>
              </div>
              <div class="muted">Tip: don’t mark delivered before shipped.</div>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
