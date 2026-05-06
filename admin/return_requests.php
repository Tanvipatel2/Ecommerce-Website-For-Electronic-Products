<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);


require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$msg = "";
$err = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $id = (int)($_POST['id'] ?? 0);
  $action = $_POST['action'] ?? '';
  $note = trim((string)($_POST['admin_note'] ?? ''));

  if ($id <= 0) {
    $err = "Invalid request ID.";
  } elseif (!in_array($action, ['approve','reject'], true)) {
    $err = "Invalid action.";
  } else {

    $newStatus = $action === 'approve' ? 'approved' : 'rejected';

    $st = $conn->prepare("
      UPDATE return_requests
      SET status=?, decided_at=NOW(), admin_note=?
      WHERE id=? AND status='pending'
    ");

    $st->bind_param("ssi", $newStatus, $note, $id);
    $st->execute();

    if ($st->affected_rows > 0) {
        $st->close();
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    } else {
        $err = "Request already processed or not found.";
    }

    $st->close();
  }
}
 else {
    $err = "Invalid request.";
  }




// list newest first
$rows = [];
$q = $conn->query("
  SELECT rr.id, rr.status, rr.reason, rr.requested_at, rr.decided_at, rr.admin_note,
         rr.order_id, rr.order_item_id,
         o.order_no, o.status AS order_status,
         u.email,
         p.name AS product_name
  FROM return_requests rr
  JOIN orders o ON o.id = rr.order_id
  JOIN users u ON u.id = rr.user_id
  JOIN order_items oi ON oi.id = rr.order_item_id
  JOIN products p ON p.id = oi.product_id
  ORDER BY rr.id DESC
  LIMIT 200
");
$rows = $q->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Admin • Return Requests</title>
<style>
  body{font-family:system-ui;margin:0;background:#f6f8fc;color:#0f172a}
  .wrap{max-width:1200px;margin:0 auto;padding:18px}
  .card{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:14px}
  table{width:100%;border-collapse:collapse}
  th,td{padding:10px;border-bottom:1px solid #e5e7eb;text-align:left;font-size:13px;vertical-align:top}
  th{background:#f8fafc}
  .pill{display:inline-block;padding:6px 10px;border-radius:999px;border:1px solid #e5e7eb;font-weight:800;font-size:12px}
  .p-pending{background:rgba(245,158,11,.08);border-color:rgba(245,158,11,.25)}
  .p-approved{background:rgba(34,197,94,.10);border-color:rgba(34,197,94,.25)}
  .p-rejected{background:rgba(239,68,68,.08);border-color:rgba(239,68,68,.25)}
  .btn{cursor:pointer;border:0;border-radius:10px;padding:9px 10px;font-weight:900}
  .approve{background:#16a34a;color:#fff}
  .reject{background:#dc2626;color:#fff}
  input{width:100%;padding:9px;border-radius:10px;border:1px solid #e5e7eb}
  .msg{margin:10px 0;padding:10px;border-radius:12px;border:1px solid #e5e7eb;background:#fff}
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <h2 style="margin:0 0 10px">Return Requests</h2>
    <?php if($msg): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
    <?php if($err): ?><div class="msg"><?= e($err) ?></div><?php endif; ?>

    <div style="overflow:auto">
      <table>
        <thead>
          <tr>
            <th>ID</th><th>Order</th><th>User</th><th>Product</th>
            <th>Reason</th><th>Status</th><th>Admin Note</th><th>Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($rows as $r):
            $st = strtolower((string)$r['status']);
            $cls = $st==='approved'?'p-approved':($st==='rejected'?'p-rejected':'p-pending');
          ?>
          <tr>
            <td>#<?= (int)$r['id'] ?></td>
            <td><?= e($r['order_no']) ?><br><small>Order status: <?= e($r['order_status']) ?></small></td>
            <td><?= e($r['email']) ?></td>
            <td><?= e($r['product_name']) ?></td>
            <td><?= e($r['reason']) ?><br><small>Requested: <?= e($r['requested_at']) ?></small></td>
            <td><span class="pill <?= e($cls) ?>"><?= strtoupper(e($st)) ?></span></td>
            <td><?= e($r['admin_note'] ?? '') ?></td>
            <td>
              <?php if($st === 'pending'): ?>
                <form method="post" style="display:grid;gap:8px;min-width:220px">
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                  <input name="admin_note" placeholder="Admin note (optional)">
                  <button class="btn approve" name="action" value="approve">Approve</button>
                  <button class="btn reject" name="action" value="reject">Reject</button>
                </form>
              <?php else: ?>
                <small>Decided: <?= e($r['decided_at'] ?? '-') ?></small>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if(empty($rows)): ?>
            <tr><td colspan="8">No requests found.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
