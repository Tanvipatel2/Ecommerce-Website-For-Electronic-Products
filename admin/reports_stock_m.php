<?php
// admin/reports_stock.php ✅ Stock Report (UI + PDF)
// ✅ Download PDF from SAME file (no page redirect) using hidden POST form + target=_blank
// ✅ Full width container, bigger logo, no back button
// ✅ Auto-detects common product stock columns and works even if some columns don't exist

require_once __DIR__ . "/../config/auth.php";
require_role('admin');
require_once __DIR__ . "/../config/db.php";

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn = $conn ?? ($db ?? null);
if (!$conn) { http_response_code(500); echo "DB connection not found. Check config/db.php"; exit; }

/** ✅ Logo */
$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";
$logoFs   = realpath(__DIR__ . "/../public/uploads/products/ElectroCart_logo.png");

/** ✅ Company (optional) */
$company = ["name"=>"ElectroCart","address"=>"","phone"=>"","email"=>"","gst"=>"","website"=>""];
try {
  $r = $conn->query("SELECT * FROM company LIMIT 1");
  if ($r && $r->num_rows > 0) {
    $row = $r->fetch_assoc();
    $company["name"]    = $row["name"] ?? $row["company_name"] ?? $company["name"];
    $company["address"] = $row["address"] ?? $row["company_address"] ?? $company["address"];
    $company["phone"]   = $row["phone"] ?? $row["mobile"] ?? $company["phone"];
    $company["email"]   = $row["email"] ?? $company["email"];
    $company["gst"]     = $row["gst"] ?? $row["gst_no"] ?? $company["gst"];
    $company["website"] = $row["website"] ?? $company["website"];
  }
} catch (Throwable $ex) {}

/** ✅ Detect a column from candidates */
function firstExistingColumn(mysqli $conn, string $table, array $candidates): ?string {
  $res = $conn->query("SHOW COLUMNS FROM `$table`");
  if (!$res) return null;
  $cols = [];
  while($r = $res->fetch_assoc()){
    $cols[strtolower($r['Field'])] = true;
  }
  foreach($candidates as $c){
    if (isset($cols[strtolower($c)])) return $c;
  }
  return null;
}

/** ✅ Detect if a table exists */
function tableExists(mysqli $conn, string $table): bool {
  try {
    $res = $conn->query("SHOW TABLES LIKE '". $conn->real_escape_string($table) ."'");
    return $res && $res->num_rows > 0;
  } catch (Throwable $e) { return false; }
}

/** ✅ Ensure products table exists */
if (!tableExists($conn, "products")) {
  http_response_code(500);
  echo "Table 'products' not found.";
  exit;
}

/** ✅ Column detection for products */
$idCol       = firstExistingColumn($conn, "products", ["id"]) ?: "id";
$nameCol     = firstExistingColumn($conn, "products", ["name","product_name","title"]) ?: "name";
$skuCol      = firstExistingColumn($conn, "products", ["sku","product_code","code","item_code"]);
$priceCol    = firstExistingColumn($conn, "products", ["price","sell_price","selling_price","mrp","unit_price"]);
$stockCol    = firstExistingColumn($conn, "products", ["stock","qty","quantity","stock_qty","in_stock","available_qty"]) ?: null;
$statusCol   = firstExistingColumn($conn, "products", ["status","product_status","is_active"]) ?: null;
$catIdCol    = firstExistingColumn($conn, "products", ["category_id","cat_id"]) ?: null;
$vendorIdCol = firstExistingColumn($conn, "products", ["vendor_id","seller_id","user_id"]) ?: null;

/** ✅ Optional joins (categories, users/vendors) */
$join = "";
$selectCat = "'' AS category_name";
$selectVendor = "'' AS vendor_name";

if ($catIdCol && tableExists($conn, "categories")) {
  $catNameCol = firstExistingColumn($conn, "categories", ["name","category_name"]) ?: "name";
  $join .= " LEFT JOIN categories c ON c.id = p.`$catIdCol` ";
  $selectCat = "COALESCE(c.`$catNameCol`,'') AS category_name";
}

if ($vendorIdCol && tableExists($conn, "users")) {
  $userNameCol = firstExistingColumn($conn, "users", ["name","full_name","username"]) ?: "name";
  $join .= " LEFT JOIN users u ON u.id = p.`$vendorIdCol` ";
  $selectVendor = "COALESCE(u.`$userNameCol`,'') AS vendor_name";
}

/** ✅ Stock filters */
$q = trim((string)($_REQUEST['q'] ?? ''));
$stockFilter = (string)($_REQUEST['stock'] ?? 'all'); // all | low | out
$minStock = (int)($_REQUEST['min_stock'] ?? 5);
if ($minStock < 0) $minStock = 0;

/** ✅ Build WHERE */
$where = " WHERE 1=1 ";
$params = [];
$types = "";

if ($q !== "") {
  $where .= " AND (p.`$nameCol` LIKE ? ";
  $params[] = "%{$q}%";
  $types .= "s";

  if ($skuCol) {
    $where .= " OR p.`$skuCol` LIKE ? ";
    $params[] = "%{$q}%";
    $types .= "s";
  }
  $where .= " ) ";
}

if ($stockCol) {
  if ($stockFilter === "out") {
    $where .= " AND COALESCE(p.`$stockCol`,0) <= 0 ";
  } elseif ($stockFilter === "low") {
    $where .= " AND COALESCE(p.`$stockCol`,0) > 0 AND COALESCE(p.`$stockCol`,0) <= ? ";
    $params[] = $minStock;
    $types .= "i";
  }
}

/** ✅ Fetch products */
$items = [];
$totals = [
  "count" => 0,
  "total_stock" => 0,
  "out_of_stock" => 0,
  "low_stock" => 0
];
$schemaError = "";

try {
  $selectSku    = $skuCol ? "COALESCE(p.`$skuCol`,'') AS sku" : "'' AS sku";
  $selectPrice  = $priceCol ? "COALESCE(p.`$priceCol`,0) AS price" : "0 AS price";
  $selectStock  = $stockCol ? "COALESCE(p.`$stockCol`,0) AS stock_qty" : "0 AS stock_qty";
  $selectStatus = $statusCol ? "COALESCE(p.`$statusCol`,'') AS status" : "'' AS status";

  $sql = "
    SELECT
      p.`$idCol`   AS id,
      COALESCE(p.`$nameCol`,'') AS product_name,
      $selectSku,
      $selectCat,
      $selectVendor,
      $selectStatus,
      $selectPrice,
      $selectStock
    FROM products p
    $join
    $where
    ORDER BY p.`$idCol` DESC
  ";

  $st = $conn->prepare($sql);
  if ($types !== "") {
    $st->bind_param($types, ...$params);
  }
  $st->execute();
  $res = $st->get_result();

  while($r = $res->fetch_assoc()){
    $items[] = $r;
    $totals["count"]++;

    $qty = (int)($r["stock_qty"] ?? 0);
    $totals["total_stock"] += $qty;
    if ($stockCol) {
      if ($qty <= 0) $totals["out_of_stock"]++;
      else if ($qty > 0 && $qty <= $minStock) $totals["low_stock"]++;
    }
  }
  $st->close();

  if (!$stockCol) $schemaError = "Stock column not found in products table (stock/qty/quantity). Showing Stock as 0 for all products.";
} catch (Throwable $ex) {
  $schemaError = $ex->getMessage();
}

/** ✅ PDF MODE: triggered by POST download=1 (so UI page stays) */
$wantPdf = (int)($_POST['download'] ?? 0) === 1;
if ($wantPdf) {

  $logoImg = '';
  if ($logoFs && file_exists($logoFs)) {
    $b64 = base64_encode(file_get_contents($logoFs));
    $logoImg = '<img src="data:image/png;base64,'.$b64.'" style="width:120px;height:120px;object-fit:contain;border:1px solid #e5e7eb;border-radius:16px;padding:8px;background:#fff" />';
  } else {
    $logoImg = '<img src="'.e($logoPath).'" style="width:120px;height:120px;object-fit:contain;border:1px solid #e5e7eb;border-radius:16px;padding:8px;background:#fff" />';
  }

  $periodLine = "Filters: ";
  $periodLine .= ($q !== "" ? "Search='".e($q)."', " : "");
  $periodLine .= "Stock='".e($stockFilter)."'";
  if ($stockFilter === "low") $periodLine .= " (<= ".(int)$minStock.")";

  $html = '<!doctype html><html><head><meta charset="utf-8">
  <style>
    body{font-family: DejaVu Sans, Arial, sans-serif; font-size:12px; color:#0f172a;}
    .box{border:1px solid #e5e7eb;border-radius:14px;padding:12px;}
    .head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;}
    .left{display:flex;gap:12px;align-items:center;}
    .title{font-size:16px;font-weight:900;margin:0;}
    .muted{color:#64748b;}
    .hr{height:1px;background:#e5e7eb;margin:10px 0;}
    table{width:100%;border-collapse:collapse;margin-top:10px;}
    th{background:#f8fafc;text-align:left;color:#475569;padding:10px;border-bottom:1px solid #e5e7eb;font-size:11px;}
    td{padding:10px;border-bottom:1px solid #e5e7eb;vertical-align:top;}
    .r{text-align:right;}
    .warn{border:1px solid #fca5a5;background:#fff1f2;padding:10px;border-radius:12px;margin-top:10px;}
    .pill{display:inline-block;padding:2px 8px;border-radius:999px;border:1px solid #e5e7eb;background:#fff;font-size:11px;font-weight:800;}
  </style></head><body>';

  $html .= '<div class="box">
    <div class="head">
      <div class="left">
        '.$logoImg.'
        <div>
          <div class="title">'.e($company["name"]).' — Stock Report</div>
          <div class="muted">'.$periodLine.'</div>
        </div>
      </div>
      <div style="text-align:right" class="muted">
        <div><b>Generated:</b> '.date('d M Y, h:i A').'</div>
        <div><b>Total Products:</b> '.(int)$totals["count"].'</div>
        <div><b>Total Stock Qty:</b> '.(int)$totals["total_stock"].'</div>
        <div><b>Out of Stock:</b> '.(int)$totals["out_of_stock"].'</div>
        <div><b>Low Stock:</b> '.(int)$totals["low_stock"].'</div>
      </div>
    </div>';

  if ($schemaError) $html .= '<div class="warn"><b>Note:</b> '.e($schemaError).'</div>';

  $html .= '<div class="hr"></div><table><thead><tr>
    <th>ID</th><th>Product</th><th>SKU</th><th>Category</th><th>Vendor</th><th>Status</th><th class="r">Price (₹)</th><th class="r">Stock</th>
  </tr></thead><tbody>';

  if (!$items) {
    $html .= '<tr><td colspan="8">No products found for selected filters.</td></tr>';
  } else {
    foreach($items as $p){
      $qty = (int)($p["stock_qty"] ?? 0);
      $badge = $qty <= 0 ? 'OUT' : ($qty <= $minStock ? 'LOW' : 'OK');
      $html .= '<tr>
        <td><b>#'.(int)$p["id"].'</b></td>
        <td><b>'.e($p["product_name"] ?: "Product").'</b><div class="muted" style="font-size:11px">'.'<span class="pill">'.$badge.'</span>'.'</div></td>
        <td>'.e($p["sku"] ?? "").'</td>
        <td>'.e($p["category_name"] ?? "").'</td>
        <td>'.e($p["vendor_name"] ?? "").'</td>
        <td>'.e($p["status"] ?? "").'</td>
        <td class="r"><b>'.number_format((float)($p["price"] ?? 0),2).'</b></td>
        <td class="r"><b>'.(int)$qty.'</b></td>
      </tr>';
    }
  }

  $html .= '</tbody></table></div></body></html>';

  $autoload1 = __DIR__ . "/../vendor/autoload.php";
  $autoload2 = __DIR__ . "/../../vendor/autoload.php";
  $autoload = file_exists($autoload1) ? $autoload1 : (file_exists($autoload2) ? $autoload2 : null);

  if (!$autoload) { http_response_code(500); echo "PDF library not found. Run: composer require dompdf/dompdf"; exit; }
  require_once $autoload;

  if (!class_exists("\\Dompdf\\Dompdf")) { http_response_code(500); echo "Dompdf not available. Run: composer require dompdf/dompdf"; exit; }

  $options = new \Dompdf\Options();
  $options->set('isRemoteEnabled', true);
  $options->set('defaultFont', 'DejaVu Sans');

  $dompdf = new \Dompdf\Dompdf($options);
  $dompdf->loadHtml($html, 'UTF-8');
  $dompdf->setPaper('A4', 'portrait');
  $dompdf->render();

  $fileName = "stock_report_".date('Y-m-d').".pdf";
  $dompdf->stream($fileName, ["Attachment" => true]);
  exit;
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Stock Report • Admin</title>
  <style>
    :root{
      --bg:#f6f8fc; --card:#ffffff; --text:#0f172a; --muted:#64748b;
      --line:#e5e7eb; --primary:#2563eb; --radius:18px; --shadow:0 10px 30px rgba(2,6,23,.08);
    }
    *{box-sizing:border-box}
    body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,Arial,sans-serif;}
    .wrap{width:100%;max-width:100%;padding:18px 22px;}
    .top{background:#fff;border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);padding:14px 16px;display:flex;justify-content:space-between;gap:10px;align-items:flex-start;}
    .brand{display:flex;gap:14px;align-items:center}
    .logo{width:78px;height:78px;border-radius:16px;border:1px solid var(--line);background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:8px;}
    .logo img{max-width:100%;max-height:100%;display:block;object-fit:contain}
    .title b{font-size:18px}
    .title div{color:var(--muted);font-size:13px;margin-top:2px;font-weight:800}
    .actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end}
    .btn{display:inline-flex;align-items:center;gap:8px;padding:10px 12px;border-radius:12px;border:1px solid var(--line);background:#fff;color:var(--text);text-decoration:none;font-weight:900;cursor:pointer;}
    .btn.primary{background:var(--primary);border-color:var(--primary);color:#fff}
    .card{margin-top:14px;background:var(--card);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);padding:14px;}
    .grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    @media(max-width:820px){.grid{grid-template-columns:1fr}}
    label{font-size:12px;color:var(--muted);font-weight:900;display:block;margin-bottom:6px}
    input, select{width:100%;padding:10px;border:1px solid var(--line);border-radius:12px;outline:none;font-weight:800;background:#fff;}
    table{width:100%;border-collapse:collapse;margin-top:10px;min-width:1200px}
    th,td{border-bottom:1px solid var(--line);padding:10px;text-align:left;vertical-align:top}
    th{background:rgba(15,23,42,.03);font-weight:1000;white-space:nowrap}
    .right{text-align:right}
    .muted{color:var(--muted);font-weight:800}
    .danger{border:1px solid #fecaca;background:#fff1f2;color:#991b1b;padding:12px;border-radius:14px;font-weight:900;margin-top:10px;}
    .scroll{overflow:auto;border:1px solid var(--line);border-radius:14px;margin-top:12px}
    .pill{display:inline-flex;align-items:center;gap:6px;padding:2px 10px;border-radius:999px;border:1px solid var(--line);background:#fff;font-size:12px;font-weight:1000;}
  </style>
</head>
<body>
<div class="wrap">

  <div class="top">
    <div class="brand">
      <div class="logo">
        <img src="<?= e($logoPath) ?>" alt="Logo" onerror="this.style.display='none'">
      </div>
      <div class="title">
        <b><?= e($company["name"]) ?> • Stock Report</b>
        <div>Legal-style internal report • Generated: <?= date("d M Y, h:i A") ?></div>
      </div>
    </div>

    <div class="actions">
      <!-- ✅ Download without redirect -->
      <form method="post" target="_blank" style="margin:0">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <input type="hidden" name="stock" value="<?= e($stockFilter) ?>">
        <input type="hidden" name="min_stock" value="<?= (int)$minStock ?>">
        <input type="hidden" name="download" value="1">
        <button class="btn primary" type="submit">Download PDF</button>
      </form>
    </div>
  </div>

  <div class="card">
    <form method="get" class="grid">
      <div>
        <label>Search (Product / SKU)</label>
        <input type="text" name="q" value="<?= e($q) ?>">
      </div>
      <div>
        <label>Stock Filter</label>
        <select name="stock">
          <option value="all" <?= $stockFilter==="all" ? "selected" : "" ?>>All</option>
          <option value="low" <?= $stockFilter==="low" ? "selected" : "" ?>>Low Stock</option>
          <option value="out" <?= $stockFilter==="out" ? "selected" : "" ?>>Out of Stock</option>
        </select>
      </div>
      <div>
        <label>Low Stock Threshold</label>
        <input type="number" name="min_stock" value="<?= (int)$minStock ?>" min="0">
      </div>
      <div style="grid-column:1/-1;display:flex;gap:10px;flex-wrap:wrap;margin-top:6px">
        <button class="btn" type="submit">View Report</button>
        <a class="btn" href="?stock=all&min_stock=<?= (int)$minStock ?>">Reset</a>
      </div>
    </form>
  </div>

  <div class="card">
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-end">
      <div>
        <div class="muted">Applied Filters</div>
        <div style="font-weight:1000;font-size:16px">
          <?= $q !== "" ? "Search: ".e($q)." • " : "" ?>
          Stock: <?= e($stockFilter) ?><?= $stockFilter==="low" ? " (<= ".(int)$minStock.")" : "" ?>
        </div>
      </div>
      <div style="text-align:right">
        <div class="muted">Total Products</div>
        <div style="font-weight:1000;font-size:16px"><?= (int)$totals["count"] ?></div>
      </div>
      <div style="text-align:right">
        <div class="muted">Total Stock Qty</div>
        <div style="font-weight:1000;font-size:16px"><?= (int)$totals["total_stock"] ?></div>
      </div>
      <div style="text-align:right">
        <div class="muted">Out of Stock</div>
        <div style="font-weight:1000;font-size:16px"><?= (int)$totals["out_of_stock"] ?></div>
      </div>
      <div style="text-align:right">
        <div class="muted">Low Stock</div>
        <div style="font-weight:1000;font-size:16px"><?= (int)$totals["low_stock"] ?></div>
      </div>
    </div>

    <?php if ($schemaError): ?>
      <div class="danger"><?= e($schemaError) ?></div>
    <?php endif; ?>

    <div class="scroll">
      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Product</th>
            <th>SKU</th>
            <th>Category</th>
            <th>Vendor</th>
            <th>Status</th>
            <th class="right">Price (₹)</th>
            <th class="right">Stock</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$items): ?>
            <tr><td colspan="8">No products found for selected filters.</td></tr>
          <?php else: ?>
            <?php foreach($items as $p): ?>
              <?php
                $qty = (int)($p["stock_qty"] ?? 0);
                $badge = $qty <= 0 ? "OUT" : ($qty <= $minStock ? "LOW" : "OK");
              ?>
              <tr>
                <td style="font-weight:1000">#<?= (int)$p["id"] ?></td>
                <td>
                  <div style="font-weight:1000"><?= e($p["product_name"] ?: "Product") ?></div>
                  <div class="muted" style="font-size:12px"><span class="pill"><?= e($badge) ?></span></div>
                </td>
                <td><?= e($p["sku"] ?? "") ?></td>
                <td><?= e($p["category_name"] ?? "") ?></td>
                <td><?= e($p["vendor_name"] ?? "") ?></td>
                <td><?= e($p["status"] ?? "") ?></td>
                <td class="right" style="font-weight:1000"><?= number_format((float)($p["price"] ?? 0), 2) ?></td>
                <td class="right" style="font-weight:1000"><?= (int)$qty ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div style="margin-top:12px" class="muted">
      This is a system-generated report for internal use. No signature is required.
    </div>
  </div>

</div>
</body>
</html>