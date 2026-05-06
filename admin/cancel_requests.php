<?php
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

  if ($id > 0 && in_array($action, ['approve','reject'], true)) {
    $newStatus = $action === 'approve' ? 'approved' : 'rejected';

    // update request
    $st = $conn->prepare("UPDATE cancel_requests SET status=?, decided_at=NOW(), admin_note=? WHERE id=?");
    $st->bind_param("ssi", $newStatus, $note, $id);
    $st->execute();
    $st->close();

    // if approved => cancel order
    if ($newStatus === 'approved') {
      $get = $conn->prepare("SELECT order_id FROM cancel_requests WHERE id=? LIMIT 1");
      $get->bind_param("i", $id);
      $get->execute();
      $r = $get->get_result()->fetch_assoc();
      $get->close();

      if ($r) {
        $oid = (int)$r['order_id'];
        $up = $conn->prepare("UPDATE orders SET status='cancelled' WHERE id=? AND status IN ('pending','paid')");
        $up->bind_param("i", $oid);
        $up->execute();
        $up->close();
      }
    }

    $msg = "Cancel request $newStatus.";
  }
}

// list newest first
$rows = [];
$q = $conn->query("
  SELECT cr.id, cr.status, cr.reason, cr.requested_at, cr.decided_at, cr.admin_note,
         cr.order_id, o.order_no, o.status AS order_status,
         u.email
  FROM cancel_requests cr
  JOIN orders o ON o.id = cr.order_id
  JOIN users u ON u.id = cr.user_id
  ORDER BY cr.id DESC
  LIMIT 200
");
$rows = $q->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Admin • Cancel Requests</title>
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
  .toplink{display:inline-block;margin:0 0 12px;text-decoration:none;font-weight:900;color:#2563eb}
</style>
</head>
<body>
<div class="wrap">
  <a class="toplink" href="/demo_u1/sdp-electroshop/admin/dashboard.php">← Back to Dashboard</a>

  <div class="card">
    <h2 style="margin:0 0 10px">Cancel Requests</h2>
    <?php if($msg): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
    <?php if($err): ?><div class="msg"><?= e($err) ?></div><?php endif; ?>

    <div style="overflow:auto">
      <table>
        <thead>
          <tr>
            <th>ID</th><th>Order</th><th>User</th>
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
            <tr><td colspan="7">No requests found.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
