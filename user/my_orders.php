<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];
if ($uid <= 0) { header("Location: /demo_u1/sdp-electroshop/auth/login.php"); exit; }

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

$st = $conn->prepare("SELECT id, order_no, total, status, created_at, delivery_date FROM orders WHERE user_id=? ORDER BY id DESC");
$st->bind_param("i", $uid);
$st->execute();
$orders = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>My Orders • ElectroCart</title>
  <style>
    :root{--bg1:#0b1020;--bg2:#0a1638;--text:rgba(255,255,255,.92);--muted:rgba(255,255,255,.62);--line:rgba(255,255,255,.16);
      --accent:#7dd3fc;--accent2:#a78bfa;--r:22px;--shadow:0 20px 60px rgba(0,0,0,.45);}
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
      radial-gradient(900px 500px at 15% 20%, rgba(125,211,252,.22), transparent 60%),
      radial-gradient(800px 520px at 85% 25%, rgba(167,139,250,.18), transparent 60%),
      linear-gradient(180deg,var(--bg1),var(--bg2))}
    .wrap{max-width:980px;margin:0 auto;padding:22px 16px 40px}
    .card{border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.10), rgba(255,255,255,.06));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
    table{width:100%;border-collapse:separate;border-spacing:0 10px;margin-top:12px}
    td,th{padding:12px 12px;text-align:left}
    tr{background:rgba(0,0,0,.10);border:1px solid rgba(255,255,255,.12)}
    tr td:first-child, tr th:first-child{border-top-left-radius:14px;border-bottom-left-radius:14px}
    tr td:last-child, tr th:last-child{border-top-right-radius:14px;border-bottom-right-radius:14px}
    .muted{color:var(--muted)}
    .btn{cursor:pointer;border:0;padding:10px 12px;border-radius:14px;font-weight:900;
      background:linear-gradient(90deg,var(--accent),var(--accent2));color:#061322;text-decoration:none;display:inline-flex}
    .btn.ghost{background:rgba(0,0,0,.12);color:var(--text);border:1px solid rgba(255,255,255,.14)}
  </style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <h2 style="margin:0 0 6px">My Orders</h2>
    <div class="muted">Track your paid orders from here.</div>

    <table>
      <thead>
        <tr class="muted">
          <th>Order No</th><th>Total</th><th>Status</th><th>Delivery</th><th>Action</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($orders as $o): ?>
        <tr>
          <td><b><?= e($o['order_no']) ?></b><div class="muted" style="font-size:12px"><?= e($o['created_at']) ?></div></td>
          <td>₹ <?= e(number_format((float)$o['total'],2)) ?></td>
          <td><?= e($o['status']) ?></td>
          <td><?= e($o['delivery_date'] ?? '-') ?></td>
          <td>
            <?php if (($o['status'] ?? '') === 'paid'): ?>
              <a class="btn" href="/demo_u1/sdp-electroshop/user/order_track.php?order_id=<?= (int)$o['id'] ?>">Track</a>
            <?php else: ?>
              <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/payment_mock.php?order_id=<?= (int)$o['id'] ?>">Pay</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
</body>
</html>
