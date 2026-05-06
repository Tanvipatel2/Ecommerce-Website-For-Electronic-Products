<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

$msg=""; $err="";

// Update return status
if (isset($_POST['update_status'])) {
  $rid = (int)($_POST['return_id'] ?? 0);
  $status = $_POST['status'] ?? '';

  $allowed = ['requested','approved','rejected','pickup','refunded'];
  if ($rid <= 0 || !in_array($status, $allowed, true)) {
    $err = "Invalid action.";
  } else {
    $up = $conn->prepare("UPDATE returns SET status=? WHERE id=?");
    $up->bind_param("si", $status, $rid);
    $up->execute();
    $msg = "Return status updated.";
  }
}

// Fetch all returns
$q = $conn->query("
  SELECT 
    r.*, 
    o.order_no, o.total, o.status AS order_status,
    u.email
  FROM returns r
  JOIN orders o ON o.id = r.order_id
  JOIN users u ON u.id = r.user_id
  ORDER BY r.id DESC
");
$rows = $q->fetch_all(MYSQLI_ASSOC);

function badge($s){
  $s = strtolower($s);
  if ($s==='requested') return ['REQUESTED','pending'];
  if ($s==='approved') return ['APPROVED','ok'];
  if ($s==='rejected') return ['REJECTED','bad'];
  if ($s==='pickup') return ['PICKUP','other'];
  if ($s==='refunded') return ['REFUNDED','ok'];
  return [strtoupper($s),'other'];
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Admin • Returns</title>
<style>
:root{--bg1:#0b1020;--bg2:#0a1638;--text:rgba(255,255,255,.92);--muted:rgba(255,255,255,.62);
--line:rgba(255,255,255,.16);--accent:#7dd3fc;--accent2:#a78bfa;
--good:#34d399;--bad:#fb7185;--warn:#fbbf24;--r:22px;--shadow:0 20px 60px rgba(0,0,0,.45)}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
radial-gradient(900px 500px at 15% 20%, rgba(125,211,252,.22), transparent 60%),
radial-gradient(800px 520px at 85% 25%, rgba(167,139,250,.18), transparent 60%),
linear-gradient(180deg,var(--bg1),var(--bg2))}
.wrap{max-width:1200px;margin:0 auto;padding:22px 16px 40px}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
padding:14px;border:1px solid var(--line);border-radius:var(--r);
background:rgba(255,255,255,.08);backdrop-filter:blur(14px);box-shadow:var(--shadow)}
.nav a{text-decoration:none;color:var(--text);opacity:.88;padding:10px 12px;border:1px solid rgba(255,255,255,.12);
border-radius:999px;background:rgba(0,0,0,.10)}
.card{margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
background:linear-gradient(180deg, rgba(255,255,255,.10), rgba(255,255,255,.06));
box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
.msg{margin-top:10px;border-radius:16px;padding:12px;border:1px solid rgba(255,255,255,.14)}
.msg.ok{border-color:rgba(52,211,153,.35)}
.msg.err{border-color:rgba(251,113,133,.35)}
.tableWrap{margin-top:12px;border:1px solid rgba(255,255,255,.12);border-radius:18px;overflow:hidden}
table{width:100%;border-collapse:collapse}
th,td{padding:12px;border-bottom:1px solid rgba(255,255,255,.08);font-size:14px}
th{text-transform:uppercase;font-size:12px}
.tag{padding:6px 10px;border-radius:999px;font-weight:900;font-size:12px}
.tag.ok{background:rgba(52,211,153,.15)}
.tag.bad{background:rgba(251,113,133,.15)}
.tag.pending{background:rgba(251,191,36,.15)}
.tag.other{background:rgba(125,211,252,.15)}
select{background:rgba(0,0,0,.2);color:white;border:1px solid rgba(255,255,255,.2);border-radius:12px;padding:6px}
button{padding:8px 12px;border-radius:14px;border:0;font-weight:900;cursor:pointer;
background:linear-gradient(90deg,var(--accent),var(--accent2));color:#061322}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div><b>Admin • Returns</b></div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/admin/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <h2>Return Requests</h2>

    <?php if ($msg): ?><div class="msg ok"><?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>

    <div class="tableWrap">
      <table>
        <thead>
          <tr>
            <th>Order</th>
            <th>User</th>
            <th>Reason</th>
            <th>Status</th>
            <th>Change</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($rows as $r): ?>
            <?php [$lbl,$cls] = badge($r['status']); ?>
            <tr>
              <td><?= e($r['order_no']) ?><br><small>₹ <?= number_format($r['total'],2) ?></small></td>
              <td><?= e($r['email']) ?></td>
              <td><?= e($r['reason']) ?></td>
              <td><span class="tag <?= $cls ?>"><?= $lbl ?></span></td>
              <td>
                <form method="post">
                  <input type="hidden" name="return_id" value="<?= (int)$r['id'] ?>">
                  <select name="status">
                    <option value="requested">Requested</option>
                    <option value="approved">Approved</option>
                    <option value="pickup">Pickup</option>
                    <option value="refunded">Refunded</option>
                    <option value="rejected">Rejected</option>
                  </select>
                  <button name="update_status">Update</button>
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
