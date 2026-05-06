<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * ✅ Assumed tables for analytics:
 * orders(id,status,created_at)
 * order_items(order_id,product_id,qty,price)
 * products(id,vendor_id,name,stock_qty,status,approval_status)
 */

$vendor_id = (int)($_SESSION['uid'] ?? ($_SESSION['vendor_id'] ?? 0));
$lowThreshold = 5;
$stockCol = "stock_qty";

// ✅ analytics range
$range = $_GET['range'] ?? '30';
$range = in_array($range, ['7','30','90','all'], true) ? $range : '30';

$whereRange = "";
if ($range !== 'all') {
  $whereRange = " AND o.created_at >= (NOW() - INTERVAL " . (int)$range . " DAY) ";
}

// ✅ realistic "paid revenue" statuses
$paidStatuses = ["paid","delivered","completed"];
$inPaid = "'" . implode("','", array_map('addslashes', $paidStatuses)) . "'";

$lowCount = 0;
$pendingCount = 0;
$stockRows = [];
$lowList = [];

// ✅ analytics metrics
$vendorRevenue = 0.0;
$vendorOrdersCount = 0;
$vendorItemsSold = 0;
$revLabels = [];
$revValues = [];
$topProducts = [];

function fetch_one_int(mysqli_stmt $st): int {
  $st->execute();
  $st->bind_result($c);
  $st->fetch();
  $st->close();
  return (int)($c ?? 0);
}

function fetch_assoc_all(mysqli_stmt $st, array $cols): array {
  $rows = [];
  $st->execute();

  $bind = [];
  foreach ($cols as $k) $bind[$k] = null;

  $refs = [];
  foreach ($cols as $k) $refs[] = &$bind[$k];
  $st->bind_result(...$refs);

  while ($st->fetch()) {
    $r = [];
    foreach ($cols as $k) $r[$k] = $bind[$k];
    $rows[] = $r;
  }
  $st->close();
  return $rows;
}

if ($vendor_id > 0) {

  // ✅ pending approval count
  $p = $conn->prepare("
    SELECT COUNT(*) AS c
    FROM products
    WHERE vendor_id=?
      AND approval_status='pending'
  ");
  $p->bind_param("i", $vendor_id);
  $pendingCount = fetch_one_int($p);

  // ✅ low stock count
  $st = $conn->prepare("
    SELECT COUNT(*) AS c
    FROM products
    WHERE vendor_id=?
      AND status='active'
      AND approval_status='approved'
      AND $stockCol <= ?
  ");
  $st->bind_param("ii", $vendor_id, $lowThreshold);
  $lowCount = fetch_one_int($st);

  // ✅ chart rows
  $st2 = $conn->prepare("
    SELECT id, name, $stockCol AS stock
    FROM products
    WHERE vendor_id=?
      AND status='active'
      AND approval_status='approved'
    ORDER BY $stockCol ASC, id DESC
    LIMIT 12
  ");
  $st2->bind_param("i", $vendor_id);
  $stockRows = fetch_assoc_all($st2, ['id','name','stock']);

  // ✅ low stock quick list
  $st3 = $conn->prepare("
    SELECT id, name, $stockCol AS stock
    FROM products
    WHERE vendor_id=?
      AND status='active'
      AND approval_status='approved'
      AND $stockCol <= ?
    ORDER BY $stockCol ASC, id DESC
    LIMIT 5
  ");
  $st3->bind_param("ii", $vendor_id, $lowThreshold);
  $lowList = fetch_assoc_all($st3, ['id','name','stock']);

  // ===========================
  // ✅ (1) Revenue / Earnings analytics
  // ===========================
  $sumQ = "
    SELECT
      COALESCE(SUM(oi.qty * oi.price), 0) AS revenue,
      COALESCE(SUM(oi.qty), 0) AS items_sold,
      COALESCE(COUNT(DISTINCT o.id), 0) AS orders_count
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    JOIN products p ON p.id = oi.product_id
    WHERE p.vendor_id = ?
      $whereRange
      AND o.status IN ($inPaid)
  ";
  $stA = $conn->prepare($sumQ);
  $stA->bind_param("i", $vendor_id);
  $stA->execute();
  $stA->bind_result($rev, $itemsSold, $ordersCount);
  $stA->fetch();
  $stA->close();

  $vendorRevenue = (float)($rev ?? 0);
  $vendorItemsSold = (int)($itemsSold ?? 0);
  $vendorOrdersCount = (int)($ordersCount ?? 0);

  // ===========================
  // ✅ (2) Revenue trend chart for 7 / 30 / 90 / all
  // ===========================
  $trendWhere = "";
  $chartStartDate = date('Y-m-d');
  $chartEndDate   = date('Y-m-d');

  if ($range === '7') {
    $chartStartDate = date('Y-m-d', strtotime('-6 days'));
    $trendWhere = " AND o.created_at >= '" . $conn->real_escape_string($chartStartDate) . " 00:00:00' ";
  } elseif ($range === '30') {
    $chartStartDate = date('Y-m-d', strtotime('-29 days'));
    $trendWhere = " AND o.created_at >= '" . $conn->real_escape_string($chartStartDate) . " 00:00:00' ";
  } elseif ($range === '90') {
    $chartStartDate = date('Y-m-d', strtotime('-89 days'));
    $trendWhere = " AND o.created_at >= '" . $conn->real_escape_string($chartStartDate) . " 00:00:00' ";
  } else {
    // all time: first order date till today
    $firstQ = "
      SELECT MIN(DATE(o.created_at)) AS first_date
      FROM orders o
      JOIN order_items oi ON oi.order_id = o.id
      JOIN products p ON p.id = oi.product_id
      WHERE p.vendor_id = ?
        AND o.status IN ($inPaid)
    ";
    $stF = $conn->prepare($firstQ);
    $stF->bind_param("i", $vendor_id);
    $stF->execute();
    $stF->bind_result($firstDate);
    $stF->fetch();
    $stF->close();

    if (!empty($firstDate)) {
      $chartStartDate = $firstDate;
    } else {
      $chartStartDate = date('Y-m-d');
    }
  }

  $trendQ = "
    SELECT DATE(o.created_at) AS d,
           COALESCE(SUM(oi.qty * oi.price),0) AS revenue
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    JOIN products p ON p.id = oi.product_id
    WHERE p.vendor_id = ?
      AND o.status IN ($inPaid)
      $trendWhere
    GROUP BY DATE(o.created_at)
    ORDER BY d ASC
  ";
  $stT = $conn->prepare($trendQ);
  $stT->bind_param("i", $vendor_id);
  $stT->execute();
  $stT->bind_result($d, $dayRev);

  $trendRows = [];
  while ($stT->fetch()) {
    $trendRows[] = ['d' => $d, 'revenue' => (float)$dayRev];
  }
  $stT->close();

  $map = [];
  foreach ($trendRows as $tr) {
    $map[$tr['d']] = (float)$tr['revenue'];
  }

  $revLabels = [];
  $revValues = [];

  $startTs = strtotime($chartStartDate);
  $endTs   = strtotime($chartEndDate);

  if ($startTs !== false && $endTs !== false && $startTs <= $endTs) {
    for ($ts = $startTs; $ts <= $endTs; $ts += 86400) {
      $d2 = date('Y-m-d', $ts);
      $revLabels[] = $d2;
      $revValues[] = (float)($map[$d2] ?? 0);
    }
  }

  // ===========================
  // ✅ (3) Product performance report
  // ===========================
  $topQ = "
    SELECT
      p.id,
      p.name,
      COALESCE(SUM(oi.qty),0) AS sold_qty,
      COALESCE(SUM(oi.qty * oi.price),0) AS sold_revenue
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    JOIN products p ON p.id = oi.product_id
    WHERE p.vendor_id = ?
      $whereRange
      AND o.status IN ($inPaid)
    GROUP BY p.id, p.name
    ORDER BY sold_qty DESC, sold_revenue DESC
    LIMIT 8
  ";
  $stTop = $conn->prepare($topQ);
  $stTop->bind_param("i", $vendor_id);
  $stTop->execute();
  $stTop->bind_result($pid, $pname, $sq, $srev);

  $topProducts = [];
  while ($stTop->fetch()) {
    $topProducts[] = [
      'id' => (int)$pid,
      'name' => (string)$pname,
      'sold_qty' => (int)$sq,
      'sold_revenue' => (float)$srev
    ];
  }
  $stTop->close();
}

$chartLabels = [];
$chartValues = [];
foreach ($stockRows as $r) {
  $chartLabels[] = (string)($r['name'] ?? 'Product');
  $chartValues[] = (int)($r['stock'] ?? 0);
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Vendor Dashboard</title>
  <style>
    :root{
      --bg:#f6f8ff;--bg2:#eef3ff;--card:#ffffffcc;
      --text:rgba(12,20,40,.92);--muted:rgba(12,20,40,.62);
      --line:rgba(20,40,90,.14);
      --accent:#2563eb;--accent2:#7c3aed;
      --warn:#f59e0b;--r:22px
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background:
        radial-gradient(900px 500px at 15% 20%, rgba(37,99,235,.14), transparent 60%),
        radial-gradient(800px 520px at 85% 25%, rgba(124,58,237,.12), transparent 60%),
        linear-gradient(180deg,var(--bg),var(--bg2))
    }

    .wrap{max-width:none;width:100%;margin:0 auto;padding:26px 16px}

    .nav{
      display:flex;justify-content:space-between;align-items:center;padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:var(--card);backdrop-filter:blur(14px)
    }
    .nav a{color:var(--text);text-decoration:none;opacity:.85}
    .nav a:hover{opacity:1}

    .card{
      margin-top:16px;border:1px solid var(--line);border-radius:var(--r);background:var(--card);padding:16px;
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards
    }

    .btn{
      display:inline-flex;gap:10px;align-items:center;padding:12px 14px;border-radius:18px;border:1px solid rgba(20,40,90,.14);
      background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));
      color:#fff;font-weight:800;text-decoration:none
    }
    .btn:hover{filter:brightness(1.03)}
    .muted{color:var(--muted)}
    @keyframes rise{to{transform:translateY(0);opacity:1}}

    .badge{
      display:inline-flex;align-items:center;justify-content:center;
      min-width:22px;height:22px;padding:0 8px;border-radius:999px;
      font-size:12px;font-weight:900;
      background:rgba(245,158,11,.18);
      border:1px solid rgba(245,158,11,.35);
      color:rgba(12,20,40,.85)
    }
    .badge.blue{background:rgba(37,99,235,.14);border:1px solid rgba(37,99,235,.25);}

    .chartBox{
      margin-top:14px;padding:14px;border-radius:18px;border:1px solid var(--line);
      background:rgba(255,255,255,.75)
    }
    .chartTop{display:flex;justify-content:space-between;align-items:flex-end;gap:10px;flex-wrap:wrap}
    .pill{
      display:inline-flex;align-items:center;gap:8px;
      padding:8px 10px;border-radius:999px;border:1px solid var(--line);
      background:rgba(255,255,255,.75);color:var(--muted);font-weight:700;font-size:13px
    }
    .dot{width:10px;height:10px;border-radius:50%}
    .dot.warn{background:var(--warn)}
    .dot.ok{background:#22c55e}

    .lowList{
      margin-top:12px;
      border:1px solid rgba(20,40,90,.14);
      border-radius:16px;
      background:rgba(255,255,255,.75);
      padding:12px;
    }
    .lowItem{
      display:flex;justify-content:space-between;gap:10px;
      padding:10px 8px;border-bottom:1px solid rgba(20,40,90,.10);
      align-items:center;
    }
    .lowItem:last-child{border-bottom:0}
    .lowName{font-weight:900}
    .lowStock{
      font-weight:900;
      color:rgba(12,20,40,.85);
      background:rgba(245,158,11,.14);
      border:1px solid rgba(245,158,11,.25);
      padding:6px 10px;border-radius:999px;
      white-space:nowrap;
    }

    .statsGrid{
      margin-top:14px;
      display:grid;
      grid-template-columns:repeat(3,1fr);
      gap:12px;
    }
    @media(max-width:900px){.statsGrid{grid-template-columns:1fr}}
    .stat{
      border:1px solid rgba(20,40,90,.14);
      background:rgba(255,255,255,.78);
      border-radius:18px;
      padding:12px;
    }
    .stat .k{font-weight:900}
    .stat .v{font-size:20px;font-weight:900;margin-top:6px}
    .stat small{color:var(--muted)}
    .rangeLinks{display:flex;gap:8px;flex-wrap:wrap}
    .rangeLinks a{
      text-decoration:none;
      padding:8px 10px;border-radius:999px;
      border:1px solid rgba(20,40,90,.14);
      background:rgba(255,255,255,.75);
      color:rgba(12,20,40,.85);
      font-weight:800;font-size:13px;
      opacity:.95;
    }
    .rangeLinks a.active{
      border-color:rgba(37,99,235,.35);
      box-shadow:0 0 0 4px rgba(37,99,235,.10);
    }

    .tableBox{
      margin-top:12px;
      border:1px solid rgba(20,40,90,.14);
      border-radius:18px;
      background:rgba(255,255,255,.78);
      overflow:hidden;
    }
    table{width:100%;border-collapse:collapse}
    th,td{padding:10px 12px;border-bottom:1px solid rgba(20,40,90,.10);text-align:left;font-size:13.5px}
    th{font-weight:900;color:rgba(12,20,40,.75);background:rgba(255,255,255,.85)}
    tr:last-child td{border-bottom:0}

    .modalBack{
      position:fixed;inset:0;background:rgba(2,6,23,.45);
      display:none;align-items:center;justify-content:center;padding:18px;z-index:9999
    }
    .modal{
      width:min(520px, 100%);border-radius:20px;background:#fff;border:1px solid rgba(0,0,0,.08);
      box-shadow:0 30px 90px rgba(0,0,0,.25);overflow:hidden
    }
    .modalHead{
      padding:14px 16px;background:linear-gradient(90deg, rgba(245,158,11,.16), rgba(124,58,237,.10));
      border-bottom:1px solid rgba(0,0,0,.08);display:flex;justify-content:space-between;align-items:center;gap:10px
    }
    .modalHead b{color:rgba(12,20,40,.92)}
    .modalBody{padding:14px 16px;color:rgba(12,20,40,.8)}
    .modalActions{padding:14px 16px;display:flex;justify-content:flex-end;gap:10px;border-top:1px solid rgba(0,0,0,.08)}
    .btn2{
      padding:10px 12px;border-radius:14px;border:1px solid rgba(0,0,0,.12);
      background:#fff;font-weight:800;color:rgba(12,20,40,.9);cursor:pointer
    }
    .btn2.primary{
      border:none;color:#fff;background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95))
    }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="nav">
      <div style="font-weight:900;letter-spacing:.3px">ElectroCart • Vendor</div>
      <div style="display:flex;gap:12px;align-items:center">
        <span class="muted"><?= e($_SESSION['name'] ?? '') ?></span>
        <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
      </div>
    </div>

    <div class="card">
      <h2 style="margin:0 0 6px">Vendor panel</h2>

      <div style="display:flex;flex-wrap:wrap;gap:10px">
        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/products.php">My products</a>
        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/product_add.php">Add product</a>

        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/product_edit.php">
          Product edit
          <?php if ((int)$lowCount > 0): ?>
            <span class="badge"><?= (int)$lowCount ?></span>
          <?php endif; ?>
        </a>

        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/bulk_stock_update.php">Bulk stock update</a>

        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/orders.php">Orders</a>
        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/stock.php">Stock</a>

        <a class="btn" href="/demo_u1/sdp-electroshop/vendor/export_inventory.php">Export inventory (CSV)</a>

        <?php if ($pendingCount > 0): ?>
          <span class="btn" style="background:rgba(255,255,255,.75);color:rgba(12,20,40,.92);border:1px solid rgba(20,40,90,.14)">
            Pending approvals <span class="badge blue"><?= (int)$pendingCount ?></span>
          </span>
        <?php endif; ?>
      </div>

      <div class="chartBox">
        <div class="chartTop">
          <div>
            <div style="font-weight:900">Earnings & Performance</div>
            <div class="muted" style="font-size:13px;margin-top:2px">
              Revenue includes orders with status: <?= e(implode(", ", $paidStatuses)) ?>
            </div>
          </div>

          <div class="rangeLinks">
            <a href="?range=7" class="<?= $range === '7' ? 'active' : '' ?>">7 days</a>
            <a href="?range=30" class="<?= $range === '30' ? 'active' : '' ?>">30 days</a>
            <a href="?range=90" class="<?= $range === '90' ? 'active' : '' ?>">90 days</a>
            <a href="?range=all" class="<?= $range === 'all' ? 'active' : '' ?>">All time</a>
          </div>
        </div>

        <div class="statsGrid">
          <div class="stat">
            <div class="k">Total revenue (<?= e($range) ?>)</div>
            <div class="v">₹<?= number_format((float)$vendorRevenue, 2) ?></div>
            <small>Only your product items are counted.</small>
          </div>
          <div class="stat">
            <div class="k">Orders (<?= e($range) ?>)</div>
            <div class="v"><?= (int)$vendorOrdersCount ?></div>
            <small>Distinct orders containing your items.</small>
          </div>
          <div class="stat">
            <div class="k">Items sold (<?= e($range) ?>)</div>
            <div class="v"><?= (int)$vendorItemsSold ?></div>
            <small>Total quantity sold.</small>
          </div>
        </div>

        <div style="height:280px;margin-top:10px">
          <canvas id="revChart"></canvas>
        </div>

        <div class="tableBox">
          <table>
            <thead>
              <tr>
                <th style="width:55%">Top products</th>
                <th>Sold Qty</th>
                <th>Revenue</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($topProducts)): ?>
                <tr><td colspan="4" class="muted">No sales data found in selected range.</td></tr>
              <?php else: ?>
                <?php foreach($topProducts as $tp): ?>
                  <tr>
                    <td><b><?= e($tp['name'] ?? 'Product') ?></b></td>
                    <td><?= (int)($tp['sold_qty'] ?? 0) ?></td>
                    <td>₹<?= number_format((float)($tp['sold_revenue'] ?? 0), 2) ?></td>
                    <td>
                      <a class="btn2" href="/demo_u1/sdp-electroshop/vendor/product_edit.php?id=<?= (int)($tp['id'] ?? 0) ?>" style="text-decoration:none">
                        Edit
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="chartBox">
        <div class="chartTop">
          <div>
            <div style="font-weight:900">Stock tracking</div>
            <div class="muted" style="font-size:13px;margin-top:2px">
              Showing up to 12 products (lowest stock first). Low stock threshold: <?= (int)$lowThreshold ?>
            </div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end">
            <span class="pill"><span class="dot ok"></span> Normal</span>
            <span class="pill"><span class="dot warn"></span> Low (≤ <?= (int)$lowThreshold ?>)</span>
          </div>
        </div>

        <div style="height:280px;margin-top:10px">
          <canvas id="stockChart"></canvas>
        </div>

        <?php if (empty($stockRows)): ?>
          <div class="muted" style="margin-top:10px">No approved active products found for chart.</div>
        <?php endif; ?>

        <div class="lowList">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
            <div style="font-weight:900">Quick low-stock list</div>
            <a class="btn2 primary" href="/demo_u1/sdp-electroshop/vendor/bulk_stock_update.php" style="text-decoration:none">
              Restock via Bulk Update
            </a>
          </div>

          <?php if (empty($lowList)): ?>
            <div class="muted" style="margin-top:10px">No low-stock products right now ✅</div>
          <?php else: ?>
            <?php foreach($lowList as $x): ?>
              <div class="lowItem">
                <div class="lowName"><?= e($x['name'] ?? 'Product') ?></div>
                <div style="display:flex;gap:10px;align-items:center">
                  <span class="lowStock">Stock: <?= (int)($x['stock'] ?? 0) ?></span>
                  <a class="btn2" href="/demo_u1/sdp-electroshop/vendor/product_edit.php?id=<?= (int)($x['id'] ?? 0) ?>" style="text-decoration:none">Edit</a>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <div class="modalBack" id="lowModal">
    <div class="modal">
      <div class="modalHead">
        <b>⚠️ Low stock alert</b>
        <button class="btn2" type="button" onclick="closeLowModal()">✕</button>
      </div>
      <div class="modalBody">
        You have <b><?= (int)$lowCount ?></b> product(s) with stock ≤ <b><?= (int)$lowThreshold ?></b>.
        Please restock soon to avoid missing orders.
      </div>
      <div class="modalActions">
        <button class="btn2" type="button" onclick="closeLowModal()">Close</button>
        <a class="btn2 primary" href="/demo_u1/sdp-electroshop/vendor/bulk_stock_update.php" style="text-decoration:none;display:inline-flex;align-items:center">
          Bulk Restock Now
        </a>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
  <script>
    (function(){
      const lowCount = <?= (int)$lowCount ?>;
      if (lowCount > 0) {
        try{
          const key = "vendor_low_stock_seen";
          if (!sessionStorage.getItem(key)) {
            sessionStorage.setItem(key, "1");
            openLowModal();
          }
        }catch(e){
          openLowModal();
        }
      }
    })();

    function openLowModal(){ document.getElementById('lowModal').style.display = 'flex'; }
    function closeLowModal(){ document.getElementById('lowModal').style.display = 'none'; }

    // ✅ stock chart
    const labels = <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>;
    const values = <?= json_encode($chartValues, JSON_UNESCAPED_UNICODE) ?>;
    const lowThreshold = <?= (int)$lowThreshold ?>;

    const ctx = document.getElementById('stockChart');
    if (ctx && labels.length) {
      new Chart(ctx, {
        type: 'bar',
        data: {
          labels,
          datasets: [{
            label: 'Stock',
            data: values,
            borderWidth: 1,
            backgroundColor: values.map(v => (v <= lowThreshold) ? 'rgba(245,158,11,.55)' : 'rgba(37,99,235,.35)'),
            borderColor: values.map(v => (v <= lowThreshold) ? 'rgba(245,158,11,.95)' : 'rgba(37,99,235,.75)')
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false } },
          scales: {
            y: { beginAtZero: true, ticks: { precision: 0 } },
            x: { ticks: { maxRotation: 0, autoSkip: true } }
          }
        }
      });
    }

    // ✅ revenue chart
    const revLabels = <?= json_encode($revLabels, JSON_UNESCAPED_UNICODE) ?>;
    const revValues = <?= json_encode($revValues, JSON_UNESCAPED_UNICODE) ?>;

    const rctx = document.getElementById('revChart');
    if (rctx && revLabels.length) {
      new Chart(rctx, {
        type: 'line',
        data: {
          labels: revLabels,
          datasets: [{
            label: 'Revenue',
            data: revValues,
            tension: 0.35,
            borderWidth: 2,
            pointRadius: 2,
            fill: false,
            borderColor: 'rgba(37,99,235,.95)',
            backgroundColor: 'rgba(37,99,235,.25)'
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false }
          },
          scales: {
            y: {
              beginAtZero: true,
              ticks: {
                callback: function(value){
                  return '₹' + value;
                }
              }
            },
            x: {
              ticks: {
                maxRotation: 0,
                autoSkip: true,
                maxTicksLimit: 10
              }
            }
          }
        }
      });
    }
  </script>
</body>
</html>