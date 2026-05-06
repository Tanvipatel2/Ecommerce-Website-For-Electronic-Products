<?php
// admin/reports_returns.php ✅ Return Request Report (UI + PDF)
// ✅ Download PDF from SAME file (no page redirect) using hidden POST form + target=_blank
// ✅ Shows Email + City/Address
// ✅ Full width container, bigger logo, no back button
// ✅ Includes Return Reason + refund (only if completed) + Order ID + Product (if exists)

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

/** ✅ Date filters */
$today = date('Y-m-d');
$from  = trim((string)($_REQUEST['from'] ?? ''));
$to    = trim((string)($_REQUEST['to'] ?? ''));
if ($from === '') $from = date('Y-m-01');
if ($to === '')   $to   = $today;
if ($from > $to) { $tmp=$from; $from=$to; $to=$tmp; }

/** ✅ Helpers */
function tableExists(mysqli $conn, string $table): bool {
  try {
    $res = $conn->query("SHOW TABLES LIKE '". $conn->real_escape_string($table) ."'");
    return $res && $res->num_rows > 0;
  } catch (Throwable $e) { return false; }
}

function firstExistingTable(mysqli $conn, array $tables): ?string {
  foreach ($tables as $t) if (tableExists($conn, $t)) return $t;
  return null;
}

function firstExistingColumn(mysqli $conn, string $table, array $candidates): ?string {
  try {
    $res = $conn->query("SHOW COLUMNS FROM `$table`");
    if (!$res) return null;
    $cols = [];
    while($r = $res->fetch_assoc()){
      $cols[strtolower($r['Field'])] = true;
    }
    foreach($candidates as $c){
      if (isset($cols[strtolower($c)])) return $c;
    }
  } catch (Throwable $e) {}
  return null;
}

function colExists(mysqli $conn, string $table, string $col): bool {
  try {
    $res = $conn->query("SHOW COLUMNS FROM `$table` LIKE '".$conn->real_escape_string($col)."'");
    return $res && $res->num_rows > 0;
  } catch (Throwable $e) { return false; }
}

/** ✅ Completed statuses (you can add more words here) */
function isReturnCompleted($status): bool {
  $s = strtolower(trim((string)$status));
  if ($s === '') return false;
  $completed = ["approved","completed","refunded","closed","done","success","delivered","processed"];
  if (in_array($s, $completed, true)) return true;
  // also treat "refund completed" / "refund_done" etc
  if (strpos($s, "refund") !== false && (strpos($s, "complete") !== false || strpos($s,"done") !== false || strpos($s,"success") !== false)) return true;
  return false;
}

/** ✅ Pick Return table */
$returnTable = firstExistingTable($conn, [
  "return_requests",
  "returns",
  "order_returns",
  "product_returns",
  "return_request"
]);

/** ✅ Address source auto-detect (common tables) */
$addrJoin = "";
$addrSelect = "'' AS customer_address, '' AS customer_city";

$addrTables = ["user_addresses","addresses","user_address","address"];
$addrFound = null;

foreach ($addrTables as $t) {
  if (!tableExists($conn, $t)) continue;

  $u = firstExistingColumn($conn, $t, ["user_id","uid","customer_id"]);
  $a = firstExistingColumn($conn, $t, ["address","full_address","address_line","line1","addr"]);
  $c = firstExistingColumn($conn, $t, ["city","town"]);
  $d = firstExistingColumn($conn, $t, ["is_default","default_address","is_primary","primary_address"]);

  if ($u) { $addrFound = ["table"=>$t,"u"=>$u,"a"=>$a,"c"=>$c,"d"=>$d]; break; }
}

if ($addrFound) {
  $t = $addrFound["table"];
  $u = $addrFound["u"];
  $a = $addrFound["a"];
  $c = $addrFound["c"];
  $d = $addrFound["d"];

  if ($d) {
    $addrJoin = "
      LEFT JOIN (
        SELECT x.*
        FROM `$t` x
        INNER JOIN (
          SELECT `$u` AS uid, MAX(CASE WHEN `$d`=1 THEN 999999 ELSE id END) AS pick_id
          FROM `$t`
          GROUP BY `$u`
        ) p ON p.uid = x.`$u`
        WHERE (x.`$d`=1) OR (x.id = p.pick_id)
      ) ad ON ad.`$u` = rr.`user_id`
    ";
  } else {
    $addrJoin = "
      LEFT JOIN (
        SELECT x.*
        FROM `$t` x
        INNER JOIN (
          SELECT `$u` AS uid, MAX(id) AS mid
          FROM `$t`
          GROUP BY `$u`
        ) p ON p.uid = x.`$u` AND p.mid = x.id
      ) ad ON ad.`$u` = rr.`user_id`
    ";
  }

  $addrSelect = "
    ".($a ? "COALESCE(ad.`$a`,'') AS customer_address" : "'' AS customer_address").",
    ".($c ? "COALESCE(ad.`$c`,'') AS customer_city" : "'' AS customer_city")."
  ";
}

/** ✅ Fetch Return Requests */
$rows = [];
$totals = ["count"=>0,"amount"=>0.0]; // amount = completed refunds only
$schemaError = "";

try {
  if (!$returnTable) {
    throw new Exception("Return requests table not found. Create one: return_requests / returns / order_returns.");
  }

  // detect common columns in return table
  $idCol     = firstExistingColumn($conn, $returnTable, ["id","return_id","request_id"]) ?: "id";
  $userCol   = firstExistingColumn($conn, $returnTable, ["user_id","uid","customer_id"]);
  $orderCol  = firstExistingColumn($conn, $returnTable, ["order_id","oid"]);
  $prodCol   = firstExistingColumn($conn, $returnTable, ["product_id","pid"]);
  $qtyCol    = firstExistingColumn($conn, $returnTable, ["qty","quantity"]);
  $reasonCol = firstExistingColumn($conn, $returnTable, ["reason","return_reason","message","remarks","comment","description"]);
  $statCol   = firstExistingColumn($conn, $returnTable, ["status","return_status","state"]);
  $dateCol   = firstExistingColumn($conn, $returnTable, ["created_at","requested_at","created","date","added_on","created_on"]) ?: "created_at";
  $amtCol    = firstExistingColumn($conn, $returnTable, ["refund_amount","amount","refund","return_amount","refund_amt","payable_refund"]);

  // extra detail columns (optional)
  $remarksCol     = firstExistingColumn($conn, $returnTable, ["remarks","note","customer_note","message"]);
  $adminNoteCol   = firstExistingColumn($conn, $returnTable, ["admin_note","admin_remarks","staff_note"]);
  $refundMethodCol= firstExistingColumn($conn, $returnTable, ["refund_method","refund_mode","payment_mode"]);
  $refundTxnCol   = firstExistingColumn($conn, $returnTable, ["refund_txn","refund_txn_id","txn_id","transaction_id","refund_reference"]);
  $processedAtCol = firstExistingColumn($conn, $returnTable, ["processed_at","approved_at","completed_at","updated_at"]);
  $pickupDateCol  = firstExistingColumn($conn, $returnTable, ["pickup_date","pickup_on","pickup_at"]);
  $pickupStatusCol= firstExistingColumn($conn, $returnTable, ["pickup_status","pickup_state"]);

  if (!$userCol) $userCol = "user_id";

  // join optional orders
  $ordersTotalCol  = tableExists($conn, "orders") ? (firstExistingColumn($conn, "orders", ["total_amount","grand_total","total","amount","final_total","net_total","payable_amount","order_total","subtotal"])) : null;
  $ordersDateCol   = tableExists($conn, "orders") ? (firstExistingColumn($conn, "orders", ["created_at","created","order_date","date","created_on","added_on"]) ?: "created_at") : "created_at";
  $ordersStatusCol = tableExists($conn, "orders") ? (firstExistingColumn($conn, "orders", ["status","order_status","payment_status"]) ?: "status") : "status";

  $joinOrders = "";
  $selOrders  = "'' AS order_status, 0 AS order_total, '' AS order_date";
  if ($orderCol && tableExists($conn, "orders")) {
    $joinOrders = "LEFT JOIN orders o ON o.id = rr.`$orderCol`";
    $selOrders  = "
      COALESCE(o.`$ordersStatusCol`,'') AS order_status,
      ".($ordersTotalCol ? "COALESCE(o.`$ordersTotalCol`,0) AS order_total" : "0 AS order_total").",
      COALESCE(o.`$ordersDateCol`,'') AS order_date
    ";
  }

  // join optional products
  $joinProd = "";
  $selProd  = "'' AS product_name, '' AS product_image";
  if ($prodCol && tableExists($conn, "products")) {
    $pName = firstExistingColumn($conn, "products", ["name","product_name","title"]) ?: "name";
    $pImg  = firstExistingColumn($conn, "products", ["image","image1","photo","thumbnail","product_image","img","main_image"]);
    $joinProd = "LEFT JOIN products p ON p.id = rr.`$prodCol`";
    $selProd  = "
      COALESCE(p.`$pName`,'') AS product_name,
      ".($pImg ? "COALESCE(p.`$pImg`,'') AS product_image" : "'' AS product_image")."
    ";
  }

  // return select
  $selReturn = "
    rr.`$idCol` AS return_id,
    rr.`$userCol` AS user_id,
    ".($orderCol ? "rr.`$orderCol` AS order_id" : "0 AS order_id").",
    ".($statCol ? "COALESCE(rr.`$statCol`,'') AS return_status" : "'' AS return_status").",
    ".($reasonCol ? "COALESCE(rr.`$reasonCol`,'') AS return_reason" : "'' AS return_reason").",
    COALESCE(rr.`$dateCol`,'') AS created_at,
    ".($qtyCol ? "COALESCE(rr.`$qtyCol`,0) AS qty" : "0 AS qty").",
    ".($amtCol ? "COALESCE(rr.`$amtCol`,0) AS refund_amount" : "0 AS refund_amount").",
    ".($remarksCol ? "COALESCE(rr.`$remarksCol`,'') AS remarks" : "'' AS remarks").",
    ".($adminNoteCol ? "COALESCE(rr.`$adminNoteCol`,'') AS admin_note" : "'' AS admin_note").",
    ".($refundMethodCol ? "COALESCE(rr.`$refundMethodCol`,'') AS refund_method" : "'' AS refund_method").",
    ".($refundTxnCol ? "COALESCE(rr.`$refundTxnCol`,'') AS refund_txn" : "'' AS refund_txn").",
    ".($processedAtCol ? "COALESCE(rr.`$processedAtCol`,'') AS processed_at" : "'' AS processed_at").",
    ".($pickupDateCol ? "COALESCE(rr.`$pickupDateCol`,'') AS pickup_date" : "'' AS pickup_date").",
    ".($pickupStatusCol ? "COALESCE(rr.`$pickupStatusCol`,'') AS pickup_status" : "'' AS pickup_status")."
  ";

  $sql = "
    SELECT
      $selReturn,
      COALESCE(u.name,'')  AS customer_name,
      COALESCE(u.email,'') AS customer_email,
      COALESCE(u.mobile,'') AS customer_mobile,
      $addrSelect,
      $selOrders,
      $selProd
    FROM `$returnTable` rr
    LEFT JOIN users u ON u.id = rr.`$userCol`
    $joinOrders
    $joinProd
    $addrJoin
    WHERE DATE(rr.`$dateCol`) BETWEEN ? AND ?
    ORDER BY rr.`$idCol` DESC
  ";

  $st = $conn->prepare($sql);
  $st->bind_param("ss", $from, $to);
  $st->execute();
  $res = $st->get_result();

  while($r = $res->fetch_assoc()){
    $rows[] = $r;
    $totals["count"]++;

    // ✅ Only sum refund when completed
    if (isReturnCompleted($r["return_status"] ?? "")) {
      $totals["amount"] += (float)($r["refund_amount"] ?? 0);
    }
  }
  $st->close();

  if (!$reasonCol) $schemaError .= "Return reason column not found in `$returnTable`. Add: reason / return_reason / remarks. ";
  if (!$amtCol)    $schemaError .= "Refund amount column not found in `$returnTable`. Add: refund_amount. Refund will show '-' until added. ";
} catch (Throwable $ex) {
  $schemaError = $ex->getMessage();
}

/** ✅ PDF MODE */
$wantPdf = (int)($_POST['download'] ?? 0) === 1;
if ($wantPdf) {

  $logoImg = '';
  if ($logoFs && file_exists($logoFs)) {
    $b64 = base64_encode(file_get_contents($logoFs));
    $logoImg = '<img src="data:image/png;base64,'.$b64.'" style="width:120px;height:120px;object-fit:contain;border:1px solid #e5e7eb;border-radius:16px;padding:8px;background:#fff" />';
  } else {
    $logoImg = '<img src="'.e($logoPath).'" style="width:120px;height:120px;object-fit:contain;border:1px solid #e5e7eb;border-radius:16px;padding:8px;background:#fff" />';
  }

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
    .small{font-size:11px}
  </style></head><body>';

  $html .= '<div class="box">
    <div class="head">
      <div class="left">
        '.$logoImg.'
        <div>
          <div class="title">'.e($company["name"]).' — Return Request Report</div>
          <div class="muted">Report Period: <b>'.e($from).' → '.e($to).'</b></div>
        </div>
      </div>
      <div style="text-align:right" class="muted">
        <div><b>Generated:</b> '.date('d M Y, h:i A').'</div>
        <div><b>Total Requests:</b> '.(int)$totals["count"].'</div>
        <div><b>Total Refund (Completed):</b> ₹'.number_format($totals["amount"],2).'</div>
      </div>
    </div>';

  if ($schemaError) $html .= '<div class="warn"><b>Note:</b> '.e($schemaError).'</div>';

  $html .= '<div class="hr"></div><table><thead><tr>
    <th>Return ID</th>
    <th>Order ID</th>
    <th>User</th>
    <th>Email</th>
    <th>City / Address</th>
    <th>Product</th>
    <th>Reason / Details</th>
    <th>Status</th>
    <th class="r">Refund (₹)</th>
  </tr></thead><tbody>';

  if (!$rows) {
    $html .= '<tr><td colspan="9">No return requests found for selected period.</td></tr>';
  } else {
    foreach($rows as $r){
      $city   = trim((string)($r["customer_city"] ?? ''));
      $addr   = trim((string)($r["customer_address"] ?? ''));
      $prod   = trim((string)($r["product_name"] ?? ''));
      $reason = trim((string)($r["return_reason"] ?? ''));
      $status = (string)($r["return_status"] ?? "");
      $done   = isReturnCompleted($status);

      $refund = $done ? number_format((float)($r["refund_amount"] ?? 0), 2) : "-";

      // extra details
      $details = [];
      if (!empty($r["remarks"]))       $details[] = "Remarks: ".$r["remarks"];
      if (!empty($r["admin_note"]))    $details[] = "Admin: ".$r["admin_note"];
      if (!empty($r["pickup_date"]))   $details[] = "Pickup: ".$r["pickup_date"];
      if (!empty($r["pickup_status"])) $details[] = "Pickup Status: ".$r["pickup_status"];
      if ($done && !empty($r["refund_method"])) $details[] = "Refund Method: ".$r["refund_method"];
      if ($done && !empty($r["refund_txn"]))    $details[] = "Refund Ref: ".$r["refund_txn"];
      if (!empty($r["processed_at"]))  $details[] = "Processed: ".$r["processed_at"];

      $detailHtml = $details ? '<div class="muted small">'.e(implode(" • ", $details)).'</div>' : '';

      $html .= '<tr>
        <td><b>#'.(int)$r["return_id"].'</b><div class="muted small">'.e($r["created_at"] ?? "").'</div></td>
        <td>'.(int)($r["order_id"] ?? 0).'<div class="muted small">'.e($r["order_status"] ?? "").'</div></td>
        <td>'.e($r["customer_name"] ?: "Customer").'<div class="muted small">'.e($r["customer_mobile"] ?? "").'</div></td>
        <td>'.e($r["customer_email"] ?? "").'</td>
        <td><b>'.e($city).'</b><div class="muted small">'.e($addr).'</div></td>
        <td>'.e($prod).'<div class="muted small">Qty: '.(int)($r["qty"] ?? 0).'</div></td>
        <td>'.e($reason).$detailHtml.'</td>
        <td>'.e($status).'</td>
        <td class="r"><b>'.$refund.'</b></td>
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

  $fileName = "return_request_report_{$from}_to_{$to}.pdf";
  $dompdf->stream($fileName, ["Attachment" => true]);
  exit;
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Return Request Report • Admin</title>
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
    input{width:100%;padding:10px;border:1px solid var(--line);border-radius:12px;outline:none;font-weight:800;background:#fff;}
    table{width:100%;border-collapse:collapse;margin-top:10px;min-width:1250px}
    th,td{border-bottom:1px solid var(--line);padding:10px;text-align:left;vertical-align:top}
    th{background:rgba(15,23,42,.03);font-weight:1000;white-space:nowrap}
    .right{text-align:right}
    .muted{color:var(--muted);font-weight:800}
    .danger{border:1px solid #fecaca;background:#fff1f2;color:#991b1b;padding:12px;border-radius:14px;font-weight:900;margin-top:10px;}
    .scroll{overflow:auto;border:1px solid var(--line);border-radius:14px;margin-top:12px}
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
        <b><?= e($company["name"]) ?> • Return Request Report</b>
        <div>Legal-style internal report • Generated: <?= date("d M Y, h:i A") ?></div>
      </div>
    </div>

    <div class="actions">
      <form method="post" target="_blank" style="margin:0">
        <input type="hidden" name="from" value="<?= e($from) ?>">
        <input type="hidden" name="to" value="<?= e($to) ?>">
        <input type="hidden" name="download" value="1">
        <button class="btn primary" type="submit">Download PDF</button>
      </form>
    </div>
  </div>

  <div class="card">
    <form method="get" class="grid">
      <div>
        <label>From Date</label>
        <input type="date" name="from" value="<?= e($from) ?>">
      </div>
      <div>
        <label>To Date</label>
        <input type="date" name="to" value="<?= e($to) ?>">
      </div>
      <div style="grid-column:1/-1;display:flex;gap:10px;flex-wrap:wrap;margin-top:6px">
        <button class="btn" type="submit">View Report</button>
        <a class="btn" href="?from=<?= e(date('Y-m-01')) ?>&to=<?= e(date('Y-m-d')) ?>">This Month</a>
      </div>
    </form>
  </div>

  <div class="card">
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-end">
      <div>
        <div class="muted">Report Period</div>
        <div style="font-weight:1000;font-size:16px"><?= e($from) ?> → <?= e($to) ?></div>
      </div>
      <div style="text-align:right">
        <div class="muted">Total Requests</div>
        <div style="font-weight:1000;font-size:16px"><?= (int)$totals["count"] ?></div>
      </div>
      <div style="text-align:right">
        <div class="muted">Total Refund (Completed)</div>
        <div style="font-weight:1000;font-size:16px">₹<?= number_format($totals["amount"], 2) ?></div>
      </div>
    </div>

    <?php if ($schemaError): ?>
      <div class="danger"><?= e($schemaError) ?></div>
    <?php endif; ?>

    <div class="scroll">
      <table>
        <thead>
          <tr>
            <th>Return ID</th>
            <th>Order ID</th>
            <th>User</th>
            <th>Email</th>
            <th>City / Address</th>
            <th>Product</th>
            <th>Reason / Details</th>
            <th>Status</th>
            <th class="right">Refund (₹)</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="9">No return requests found for selected period.</td></tr>
          <?php else: ?>
            <?php foreach($rows as $r): ?>
              <?php
                $city   = trim((string)($r["customer_city"] ?? ""));
                $addr   = trim((string)($r["customer_address"] ?? ""));
                $prod   = trim((string)($r["product_name"] ?? ""));
                $reason = trim((string)($r["return_reason"] ?? ""));
                $status = (string)($r["return_status"] ?? "");
                $done   = isReturnCompleted($status);

                $refundDisplay = $done ? number_format((float)($r["refund_amount"] ?? 0), 2) : "-";

                $details = [];
                if (!empty($r["remarks"]))       $details[] = "Remarks: ".$r["remarks"];
                if (!empty($r["admin_note"]))    $details[] = "Admin: ".$r["admin_note"];
                if (!empty($r["pickup_date"]))   $details[] = "Pickup: ".$r["pickup_date"];
                if (!empty($r["pickup_status"])) $details[] = "Pickup Status: ".$r["pickup_status"];
                if ($done && !empty($r["refund_method"])) $details[] = "Refund Method: ".$r["refund_method"];
                if ($done && !empty($r["refund_txn"]))    $details[] = "Refund Ref: ".$r["refund_txn"];
                if (!empty($r["processed_at"]))  $details[] = "Processed: ".$r["processed_at"];
              ?>
              <tr>
                <td style="font-weight:1000">
                  #<?= (int)$r["return_id"] ?>
                  <div class="muted" style="font-size:12px"><?= e($r["created_at"] ?? "") ?></div>
                </td>
                <td>
                  <?= (int)($r["order_id"] ?? 0) ?>
                  <div class="muted" style="font-size:12px"><?= e($r["order_status"] ?? "") ?></div>
                </td>
                <td>
                  <div style="font-weight:1000"><?= e($r["customer_name"] ?: "Customer") ?></div>
                  <div class="muted" style="font-size:12px"><?= e($r["customer_mobile"] ?? "") ?></div>
                </td>
                <td><?= e($r["customer_email"] ?? "") ?></td>
                <td>
                  <div style="font-weight:1000"><?= e($city) ?></div>
                  <div class="muted" style="font-size:12px;max-width:520px;word-break:break-word"><?= e($addr) ?></div>
                </td>
                <td>
                  <div style="font-weight:1000"><?= e($prod) ?></div>
                  <div class="muted" style="font-size:12px">Qty: <?= (int)($r["qty"] ?? 0) ?></div>
                </td>
                <td>
                  <div style="font-weight:900;max-width:520px;word-break:break-word"><?= e($reason) ?></div>
                  <?php if ($details): ?>
                    <div class="muted" style="font-size:12px;max-width:720px;word-break:break-word">
                      <?= e(implode(" • ", $details)) ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td><?= e($status) ?></td>
                <td class="right" style="font-weight:1000"><?= e($refundDisplay) ?></td>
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