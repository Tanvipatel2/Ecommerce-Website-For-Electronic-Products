<?php
// vendor/export_inventory.php  ✅ Export vendor inventory as CSV
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$vendor_id = 0;
if (isset($_SESSION['uid'])) $vendor_id = (int)$_SESSION['uid'];
elseif (isset($_SESSION['vendor_id'])) $vendor_id = (int)$_SESSION['vendor_id'];

if ($vendor_id <= 0) { http_response_code(403); exit("Invalid vendor session"); }

$st = $conn->prepare("
  SELECT id, name, brand, price, stock_qty, status, approval_status, created_at
  FROM products
  WHERE vendor_id=?
  ORDER BY id DESC
");
$st->bind_param("i", $vendor_id);
$st->execute();
$res = $st->get_result();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=vendor_inventory.csv');

$out = fopen('php://output', 'w');
fputcsv($out, ['Product ID','Name','Brand','Price','Stock Qty','Status','Approval','Created At']);


while($r = $res->fetch_assoc()){
  fputcsv($out, [
    $r['id'] ?? '',
    $r['name'] ?? '',
    $r['brand'] ?? '',
    $r['price'] ?? '',
    $r['stock_qty'] ?? '',
    $r['status'] ?? '',
    $r['approval_status'] ?? '',
    $r['created_at'] ?? '',
  ]);
}
fclose($out);
$st->close();
exit;
