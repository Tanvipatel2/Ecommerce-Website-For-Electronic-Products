<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$admin_id = (int)($_SESSION['uid'] ?? 0);
$msg = "";
$err = "";

/* ----- Approve / Reject actions ----- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $pid = (int)($_POST['product_id'] ?? 0);
  $action = $_POST['action'] ?? '';
  $note = trim($_POST['note'] ?? '');

  if ($pid <= 0 || !in_array($action, ['approve','reject'], true)) {
    $err = "Invalid request.";
  } else {
    $newStatus = ($action === 'approve') ? 'approved' : 'rejected';

    $st = $conn->prepare("
      UPDATE products
      SET approval_status=?,
          reviewed_by=?,
          reviewed_at=NOW(),
          review_note=?
      WHERE id=?
      LIMIT 1
    ");
    $st->bind_param("sisi", $newStatus, $admin_id, $note, $pid);
    $st->execute();

    if ($st->affected_rows > 0) {
      $msg = ($action === 'approve') ? "Product approved." : "Product rejected.";
    } else {
      $err = "No change. Product may not exist.";
    }
    $st->close();
  }
}

/* ----- Fetch pending products ----- */
$sql = "
  SELECT p.id, p.name, p.brand, p.price, p.stock_qty, p.image_path, p.created_at,
         c.name AS category_name,
         u.name AS vendor_name, u.email AS vendor_email
  FROM products p
  JOIN categories c ON c.id=p.category_id
  JOIN users u ON u.id=p.vendor_id
  WHERE p.approval_status='pending'
  ORDER BY p.id DESC
";
$res = $conn->query($sql);
$pending = $res->fetch_all(MYSQLI_ASSOC);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Admin • Product Requests</title>
  <style>
    :root{
      --bg:#f6f8fc;
      --card:#ffffff;
      --text:#0f172a;
      --muted:#64748b;
      --line:#e5e7eb;
      --primary:#2563eb;
      --green:#16a34a;
      --red:#dc2626;
      --radius:18px;
      --shadow: 0 10px 30px rgba(2, 6, 23, .08);
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;
      background: radial-gradient(900px 450px at 15% 10%, rgba(37,99,235,.10), transparent 55%),
                  radial-gradient(800px 460px at 85% 20%, rgba(124,58,237,.10), transparent 55%),
                  var(--bg);
      color:var(--text);
      font-family: system-ui, -apple-system, Segoe UI, Roboto, Ubuntu, Cantarell, "Helvetica Neue", Arial, sans-serif;
    }
    .wrap{max-width:1200px;margin:0 auto;padding:18px}
    .top{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 16px;border:1px solid var(--line);border-radius:var(--radius);
      background:rgba(255,255,255,.9);box-shadow:var(--shadow);
    }
    .btn{
      text-decoration:none;
      padding:10px 12px;border-radius:14px;
      border:1px solid var(--line);background:#fff;
      font-weight:900;color:var(--text);
      transition:.15s ease;
      display:inline-flex;align-items:center;gap:8px;
      cursor:pointer;
    }
    .btn:hover{transform:translateY(-1px); box-shadow:var(--shadow)}
    .card{
      margin-top:14px;
      background:var(--card);
      border:1px solid var(--line);
      border-radius:var(--radius);
      box-shadow:var(--shadow);
      padding:14px;
    }
    .msg{margin-top:10px;border-radius:14px;padding:10px 12px;border:1px solid var(--line);background:#fff;font-size:13.5px}
    .ok{border-color:rgba(22,163,74,.25)} .ok b{color:var(--green)}
    .bad{border-color:rgba(220,38,38,.25)} .bad b{color:var(--red)}
    table{width:100%;border-collapse:collapse;min-width:900px}
    th,td{padding:12px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
    th{color:var(--muted);font-size:12px;text-transform:uppercase;letter-spacing:.6px}
    .thumb{width:60px;height:60px;border-radius:14px;border:1px solid var(--line);object-fit:contain;background:#fff;padding:6px}
    .actions{display:flex;gap:8px;flex-wrap:wrap}
    .approve{border-color:rgba(22,163,74,.25)}
    .reject{border-color:rgba(220,38,38,.25)}
    .note{width:240px;max-width:100%;padding:10px 10px;border-radius:12px;border:1px solid var(--line);outline:0}
    .small{font-size:12px;color:var(--muted);margin-top:4px}
  </style>
</head>
<body>
<div class="wrap">
  <div class="top">
    <div>
      <b style="font-size:16px">Product Approval Requests</b><br>
      <span style="color:var(--muted);font-size:13px">Approve or reject vendor-submitted products.</span>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <a class="btn" href="/demo_u1/sdp-electroshop/admin/dashboard.php">← Dashboard</a>
      <a class="btn" href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="msg bad"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

  <div class="card">
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-end">
      <div>
        <b>Pending products</b>
        <div class="small">Only approved products will appear on user/products.php</div>
      </div>
      <div class="small"><b><?= count($pending) ?></b> pending</div>
    </div>

    <div style="overflow:auto;margin-top:10px;border:1px solid var(--line);border-radius:14px">
      <table>
        <thead>
          <tr>
            <th>Image</th>
            <th>Product</th>
            <th>Vendor</th>
            <th>Category</th>
            <th>Price</th>
            <th>Stock</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!count($pending)): ?>
          <tr><td colspan="7" style="color:var(--muted)">No pending products right now.</td></tr>
        <?php else: foreach($pending as $p): ?>
          <tr>
            <td>
              <?php if (!empty($p['image_path'])): ?>
                <img class="thumb" src="/demo_u1/sdp-electroshop/<?= e($p['image_path']) ?>" alt="">
              <?php else: ?>
                <img class="thumb" src="/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png" alt="">
              <?php endif; ?>
            </td>
            <td>
              <b><?= e($p['name']) ?></b><br>
              <span class="small"><?= e($p['brand']) ?></span><br>
              <span class="small">Submitted: <?= e($p['created_at'] ?? '') ?></span>
            </td>
            <td>
              <b><?= e($p['vendor_name']) ?></b><br>
              <span class="small"><?= e($p['vendor_email']) ?></span>
            </td>
            <td><?= e($p['category_name']) ?></td>
            <td>₹<?= number_format((float)$p['price'], 2) ?></td>
            <td><?= (int)$p['stock_qty'] ?></td>
            <td>
              <form method="post" class="actions">
                <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                <input class="note" name="note" placeholder="Optional note (reason, info needed)">
                <button class="btn approve" type="submit" name="action" value="approve">Approve</button>
                <button class="btn reject" type="submit" name="action" value="reject">Reject</button>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
