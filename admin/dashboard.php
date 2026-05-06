<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

if (session_status() === PHP_SESSION_NONE) session_start();
require_role('admin');

/* Safe escape helper */
if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

/**
 * Demo P&L data (realistic looking).
 * Later you can replace this with DB queries.
 */
$months = ["Aug","Sep","Oct","Nov","Dec","Jan","Feb"];
$income = [120000, 138000, 151000, 167500, 190000, 210000, 175000];
$expense = [82000, 91000, 98000, 105000, 118000, 132000, 121000];

$profit = [];
for ($i=0; $i<count($months); $i++){
  $profit[] = $income[$i] - $expense[$i];
}

$totalIncome  = array_sum($income);
$totalExpense = array_sum($expense);
$totalProfit  = $totalIncome - $totalExpense;

$profitMargin = $totalIncome > 0 ? round(($totalProfit / $totalIncome) * 100, 1) : 0.0;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Admin Dashboard • ElectroCart</title>

  <!-- Chart.js CDN -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>

  <style>
    :root{
      --bg:#f6f8fc;
      --card:#ffffff;
      --text:#0f172a;
      --muted:#64748b;
      --line:#e5e7eb;
      --primary:#2563eb;
      --primary2:#7c3aed;
      --green:#16a34a;
      --red:#dc2626;
      --radius:18px;
      --shadow: 0 10px 30px rgba(2, 6, 23, .08);
    }
    *{box-sizing:border-box}
    body{
      margin:0;
      min-height:100vh;
      background: radial-gradient(900px 450px at 15% 10%, rgba(37,99,235,.10), transparent 55%),
                  radial-gradient(800px 460px at 85% 20%, rgba(124,58,237,.10), transparent 55%),
                  var(--bg);
      color:var(--text);
      font-family: system-ui, -apple-system, Segoe UI, Roboto, Ubuntu, Cantarell, "Helvetica Neue", Arial, sans-serif;
    }

    /* Full-width layout */
    .page{
      min-height:100vh;
      display:flex;
      flex-direction:column;
    }

    /* Top bar */
    .topbar{
      position:sticky;
      top:0;
      z-index:5;
      background: rgba(246,248,252,.85);
      backdrop-filter: blur(10px);
      border-bottom:1px solid var(--line);
    }
    .topbar-inner{
      width:100%;
      padding:14px 18px;
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:14px;
    }
    .brand{
      display:flex;
      flex-direction:column;
      line-height:1.1;
    }
    .brand b{font-size:16px; letter-spacing:.2px}
    .brand span{font-size:12px;color:var(--muted)}
    .right{
      display:flex;
      align-items:center;
      gap:12px;
      flex-wrap:wrap;
    }
    .pill{
      padding:8px 10px;
      border:1px solid var(--line);
      border-radius:999px;
      background:#fff;
      color:var(--muted);
      font-size:13px;
    }
    .logout{
      text-decoration:none;
      font-weight:700;
      padding:10px 12px;
      border-radius:12px;
      border:1px solid var(--line);
      background:#fff;
      color:var(--text);
      transition:.15s ease;
    }
    .logout:hover{transform:translateY(-1px); box-shadow:var(--shadow)}

    /* Main grid */
    .content{
      width:100%;
      padding:18px;
      display:grid;
      grid-template-columns: 290px 1fr;
      gap:16px;
      flex:1;
    }

    /* Sidebar */
    .side{
      background:var(--card);
      border:1px solid var(--line);
      border-radius:var(--radius);
      box-shadow:var(--shadow);
      padding:14px;
      height:fit-content;
      position:sticky;
      top:74px;
    }
    .side h3{margin:4px 0 10px;font-size:14px;color:var(--muted);font-weight:800;text-transform:uppercase;letter-spacing:.7px}

    .navbtn{
      width:100%;
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:10px;
      padding:12px 12px;
      border-radius:14px;
      border:1px solid var(--line);
      background:#fff;
      text-decoration:none;
      color:var(--text);
      font-weight:800;
      margin-bottom:10px;
      transition:.12s ease;
      cursor:pointer;

      /* remove default button styles (so Reports looks EXACT like others) */
      appearance:none;
      -webkit-appearance:none;
      outline:none;
      font: inherit;

      /* ✅ ONLY CHANGE: force bold AFTER "font: inherit" */
      font-weight:900;
    }

    /* ✅ ONLY CHANGE: force all text inside buttons bold */
    .navbtn span{ font-weight:900; }

    .navbtn:hover{transform:translateY(-1px); box-shadow:var(--shadow)}
    .navbtn:active{transform:translateY(0)}

    .tag{
      font-size:12px;
      font-weight:800;
      padding:6px 9px;
      border-radius:999px;
      background:linear-gradient(90deg, rgba(37,99,235,.12), rgba(124,58,237,.12));
      color:#1e293b;
      border:1px solid rgba(37,99,235,.18);
      display:inline-flex;
      align-items:center;
      gap:6px;
    }

    .tag-menu::after{
      content:"▾";
      font-weight:1000;
      color:var(--muted);
      line-height:1;
      transform: translateY(-1px);
    }
    .navbtn[aria-expanded="true"] .tag-menu::after{
      content:"▴";
    }

    .submenu{
      margin:-6px 0 10px;
      border:1px solid rgba(37,99,235,.18);
      border-radius:14px;
      background: linear-gradient(180deg, rgba(37,99,235,.06), rgba(124,58,237,.04));
      box-shadow: 0 12px 30px rgba(2,6,23,.06);
      padding:10px;
      display:none;
      position:relative;
    }
    .submenu.open{display:block}
    .submenu:before{
      content:"";
      position:absolute;
      top:-6px; left:18px;
      width:12px; height:12px;
      transform: rotate(45deg);
      background: rgba(255,255,255,.95);
      border-left:1px solid rgba(37,99,235,.18);
      border-top:1px solid rgba(37,99,235,.18);
    }

    .subitem{
      width:100%;
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:10px;
      padding:10px 10px;
      border-radius:12px;
      border:1px solid rgba(15,23,42,.08);
      background: rgba(255,255,255,.92);
      text-decoration:none;
      color:var(--text);
      font-weight:900;
      margin-bottom:10px;
      transition:.12s ease;
    }
    .subitem:hover{
      transform:translateY(-1px);
      box-shadow: 0 10px 22px rgba(2,6,23,.08);
      border-color: rgba(37,99,235,.20);
    }
    .subitem:last-child{margin-bottom:0}
    .subleft{
      display:flex;
      align-items:center;
      gap:10px;
      min-width:0;
    }
    .dot{
      width:10px;height:10px;border-radius:999px;
      background: linear-gradient(90deg, var(--primary), var(--primary2));
      box-shadow: 0 6px 14px rgba(37,99,235,.25);
      flex:0 0 auto;
    }
    .subtext{
      display:flex;
      flex-direction:column;
      gap:2px;
      min-width:0;
    }
    .subtext span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .hint{
      font-size:11px;
      font-weight:800;
      color:var(--muted);
    }

    .main{
      display:flex;
      flex-direction:column;
      gap:16px;
      min-width:0;
    }
    .grid-cards{
      display:grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap:14px;
    }
    .card{
      background:var(--card);
      border:1px solid var(--line);
      border-radius:var(--radius);
      box-shadow:var(--shadow);
      padding:14px;
      min-width:0;
    }
    .card h2{
      margin:0 0 6px;
      font-size:14px;
      color:var(--muted);
      font-weight:900;
      letter-spacing:.2px;
    }
    .big{
      font-size:22px;
      font-weight:1000;
      margin:0;
    }
    .sub{
      margin-top:6px;
      font-size:12px;
      color:var(--muted);
    }
    .delta{
      display:inline-flex;
      align-items:center;
      gap:8px;
      font-size:12px;
      font-weight:900;
      margin-top:8px;
      padding:7px 10px;
      border-radius:999px;
      border:1px solid var(--line);
      background:#fff;
      width:fit-content;
    }
    .delta.good{color:var(--green)}
    .delta.bad{color:var(--red)}

    .charts{
      display:grid;
      grid-template-columns: 1.2fr .8fr;
      gap:14px;
    }
    .chartwrap{height:320px;}

    .section-title{
      display:flex;
      align-items:flex-end;
      justify-content:space-between;
      gap:10px;
      margin-bottom:10px;
    }
    .section-title h1{
      margin:0;
      font-size:18px;
      letter-spacing:.2px;
    }
    .section-title p{
      margin:0;
      color:var(--muted);
      font-size:13px;
    }

    @media (max-width: 980px){
      .content{grid-template-columns: 1fr}
      .side{position:relative; top:auto}
      .grid-cards{grid-template-columns: repeat(2, minmax(0, 1fr))}
      .charts{grid-template-columns: 1fr}
      .chartwrap{height:300px}
    }
    @media (max-width: 520px){
      .grid-cards{grid-template-columns: 1fr}
    }
  </style>
</head>
<body>
<div class="page">

  <div class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <b>ElectroCart • Admin</b>
        <span>Dashboard & Reports</span>
      </div>
      <div class="right">
        <span class="pill">Signed in: <b style="color:var(--text)"><?= e($_SESSION['name'] ?? 'Admin') ?></b></span>
        <a class="logout" href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
      </div>
    </div>
  </div>

  <div class="content">
    <aside class="side">
      <h3>Admin control</h3>

      <a class="navbtn" href="/demo_u1/sdp-electroshop/admin/categories.php">
        <span>Categories</span><span class="tag">Manage</span>
      </a>
      <a class="navbtn" href="/demo_u1/sdp-electroshop/admin/vendors.php">
        <span>Vendors</span><span class="tag">Manage</span>
      </a>

      <a class="navbtn" href="/demo_u1/sdp-electroshop/admin/product_requests.php">
        <span>Product Requests</span><span class="tag">Approve</span>
      </a>

      <a class="navbtn" href="/demo_u1/sdp-electroshop/admin/return_requests.php">
        <span>Return Requests</span><span class="tag">Review</span>
      </a>

      <a class="navbtn" href="/demo_u1/sdp-electroshop/admin/cancel_requests.php">
        <span>Cancel Requests</span><span class="tag">Review</span>
      </a>

      <a class="navbtn" href="/demo_u1/sdp-electroshop/admin/company.php">
        <span>Company</span><span class="tag">Settings</span>
      </a>

      <button class="navbtn" type="button" id="reportsBtn" aria-expanded="false" aria-controls="reportsMenu">
        <span>Reports</span><span class="tag tag-menu">Menu</span>
      </button>

      <div class="submenu" id="reportsMenu">
        <a class="subitem" href="/demo_u1/sdp-electroshop/admin/reports_orders.php">
          <div class="subleft">
            <span class="dot"></span>
            <div class="subtext">
              <span>Order Report</span>
              <span class="hint">Sales + customer orders</span>
            </div>
          </div>
          <span class="tag">PDF</span>
        </a>

        <!-- ✅ FIX: redirect Stock Report to reports_stock_m.php -->
        <a class="subitem" href="/demo_u1/sdp-electroshop/admin/reports_stock_m.php">
          <div class="subleft">
            <span class="dot"></span>
            <div class="subtext">
              <span>Stock Report</span>
              <span class="hint">Inventory & low stock</span>
            </div>
          </div>
          <span class="tag">PDF</span>
        </a>

        <a class="subitem" href="/demo_u1/sdp-electroshop/admin/reports_returns.php">
          <div class="subleft">
            <span class="dot"></span>
            <div class="subtext">
              <span>Return Report</span>
              <span class="hint">Return requests & status</span>
            </div>
          </div>
          <span class="tag">PDF</span>
        </a>

        <a class="subitem" href="/demo_u1/sdp-electroshop/admin/reports_cancels.php">
          <div class="subleft">
            <span class="dot"></span>
            <div class="subtext">
              <span>Cancel Report</span>
              <span class="hint">Cancel requests & status</span>
            </div>
          </div>
          <span class="tag">PDF</span>
        </a>
      </div>

      <div style="margin-top:14px;border-top:1px dashed var(--line);padding-top:12px">
        <div style="font-size:13px;color:var(--muted);font-weight:800">Quick note</div>
        <div style="font-size:12px;color:var(--muted);margin-top:6px;line-height:1.4">
          Profit/Loss charts below are demo data. Replace the PHP arrays with DB totals for real reporting.
        </div>
      </div>
    </aside>

    <main class="main">
      <div class="section-title">
        <div>
          <h1>Profit & Loss Overview</h1>
          <p>Income, expenses and profit trend (last 7 months)</p>
        </div>
        <p style="text-align:right">
          <span style="display:inline-block;padding:8px 10px;border:1px solid var(--line);border-radius:12px;background:#fff">
            Updated: <?= date("d M Y, h:i A") ?>
          </span>
        </p>
      </div>

      <div class="grid-cards">
        <div class="card">
          <h2>Total Income</h2>
          <p class="big">₹<?= number_format($totalIncome) ?></p>
          <div class="sub">Sales + other revenue</div>
        </div>
        <div class="card">
          <h2>Total Expense</h2>
          <p class="big">₹<?= number_format($totalExpense) ?></p>
          <div class="sub">Operations + procurement</div>
        </div>
        <div class="card">
          <h2>Total Profit</h2>
          <p class="big">₹<?= number_format($totalProfit) ?></p>
          <div class="delta <?= $totalProfit >= 0 ? 'good':'bad' ?>">
            <?= $totalProfit >= 0 ? "▲ Profit" : "▼ Loss" ?>
          </div>
        </div>
        <div class="card">
          <h2>Profit Margin</h2>
          <p class="big"><?= $profitMargin ?>%</p>
          <div class="sub">Profit / Income</div>
        </div>
      </div>

      <div class="charts">
        <div class="card">
          <h2 style="margin:0 0 10px">Monthly Profit Trend</h2>
          <div class="chartwrap">
            <canvas id="profitLine"></canvas>
          </div>
          <div class="sub">Shows profit after expenses month-by-month.</div>
        </div>

        <div class="card">
          <h2 style="margin:0 0 10px">Income vs Expense</h2>
          <div class="chartwrap">
            <canvas id="incomeExpenseBar"></canvas>
          </div>
          <div class="sub">Compare revenue and costs for each month.</div>
        </div>
      </div>

      <div class="card">
        <h2 style="margin:0 0 10px">Summary Table</h2>
        <div style="overflow:auto;border:1px solid var(--line);border-radius:14px">
          <table style="width:100%;border-collapse:collapse;min-width:640px;background:#fff">
            <thead>
              <tr style="background:rgba(15,23,42,.03)">
                <th style="text-align:left;padding:12px;border-bottom:1px solid var(--line)">Month</th>
                <th style="text-align:right;padding:12px;border-bottom:1px solid var(--line)">Income</th>
                <th style="text-align:right;padding:12px;border-bottom:1px solid var(--line)">Expense</th>
                <th style="text-align:right;padding:12px;border-bottom:1px solid var(--line)">Profit</th>
              </tr>
            </thead>
            <tbody>
              <?php for($i=0;$i<count($months);$i++): ?>
              <tr>
                <td style="padding:12px;border-bottom:1px solid var(--line);color:var(--text);font-weight:800"><?= e($months[$i]) ?></td>
                <td style="padding:12px;border-bottom:1px solid var(--line);text-align:right">₹<?= number_format($income[$i]) ?></td>
                <td style="padding:12px;border-bottom:1px solid var(--line);text-align:right">₹<?= number_format($expense[$i]) ?></td>
                <?php $p = $profit[$i]; ?>
                <td style="padding:12px;border-bottom:1px solid var(--line);text-align:right;font-weight:900;color:<?= $p>=0 ? 'var(--green)' : 'var(--red)' ?>">
                  ₹<?= number_format($p) ?>
                </td>
              </tr>
              <?php endfor; ?>
            </tbody>
          </table>
        </div>
      </div>

    </main>
  </div>
</div>

<script>
  (function(){
    const btn  = document.getElementById('reportsBtn');
    const menu = document.getElementById('reportsMenu');
    if(!btn || !menu) return;

    function setOpen(open){
      menu.classList.toggle('open', open);
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    btn.addEventListener('click', function(){
      setOpen(!menu.classList.contains('open'));
    });

    document.addEventListener('click', function(e){
      if(menu.classList.contains('open')){
        const inside = menu.contains(e.target) || btn.contains(e.target);
        if(!inside) setOpen(false);
      }
    });

    document.addEventListener('keydown', function(e){
      if(e.key === 'Escape') setOpen(false);
    });
  })();

  const months  = <?= json_encode($months) ?>;
  const income  = <?= json_encode($income) ?>;
  const expense = <?= json_encode($expense) ?>;
  const profit  = <?= json_encode($profit) ?>;

  new Chart(document.getElementById('profitLine'), {
    type: 'line',
    data: { labels: months, datasets: [{ label: 'Profit', data: profit, tension: 0.35, fill: true }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: true } },
      scales: { y: { ticks: { callback: (v) => '₹' + v.toLocaleString() } } } }
  });

  new Chart(document.getElementById('incomeExpenseBar'), {
    type: 'bar',
    data: { labels: months, datasets: [{ label: 'Income', data: income }, { label: 'Expense', data: expense }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: true } },
      scales: { y: { ticks: { callback: (v) => '₹' + v.toLocaleString() } } } }
  });
</script>
</body>
</html>