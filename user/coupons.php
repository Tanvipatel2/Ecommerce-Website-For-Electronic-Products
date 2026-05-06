<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

$uid = (int)$_SESSION['uid'];

$q = $conn->prepare("
  SELECT 
    uc.*, 
    c.code, c.discount_type, c.discount_value
  FROM user_coupons uc
  JOIN coupons c ON c.id = uc.coupon_id
  WHERE uc.user_id = ?
  ORDER BY uc.assigned_at DESC
");
$q->bind_param("i", $uid);
$q->execute();
$rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);

function couponStatus($r){
  if ($r['used_at']) return ['USED','used'];
  if ($r['expires_at'] && strtotime($r['expires_at']) < time()) return ['EXPIRED','expired'];
  return ['ACTIVE','active'];
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>My Coupons • ElectroCart</title>
<style>
:root{--bg1:#0b1020;--bg2:#0a1638;--text:rgba(255,255,255,.92);--muted:rgba(255,255,255,.62);
--line:rgba(255,255,255,.16);--accent:#7dd3fc;--accent2:#a78bfa;
--good:#34d399;--bad:#fb7185;--warn:#fbbf24;--r:22px;--shadow:0 20px 60px rgba(0,0,0,.45)}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
radial-gradient(900px 500px at 15% 20%, rgba(125,211,252,.22), transparent 60%),
radial-gradient(800px 520px at 85% 25%, rgba(167,139,250,.18), transparent 60%),
linear-gradient(180deg,var(--bg1),var(--bg2))}
.wrap{max-width:1100px;margin:0 auto;padding:22px 16px 40px}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
padding:14px;border:1px solid var(--line);border-radius:var(--r);
background:rgba(255,255,255,.08);backdrop-filter:blur(14px);box-shadow:var(--shadow)}
.card{margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
background:linear-gradient(180deg, rgba(255,255,255,.10), rgba(255,255,255,.06));
box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px}
.coupon{border:1px dashed rgba(255,255,255,.3);border-radius:18px;padding:16px}
.code{font-size:20px;font-weight:1000;letter-spacing:.8px}
.tag{display:inline-block;padding:6px 10px;border-radius:999px;font-size:12px;font-weight:900}
.active{background:rgba(52,211,153,.18)}
.used{background:rgba(251,113,133,.18)}
.expired{background:rgba(251,191,36,.18)}
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <b>My Coupons</b>
    <a href="/demo_u1/sdp-electroshop/user/products.php" style="color:white">Back to shop</a>
  </div>

  <div class="card">
    <?php if (!$rows): ?>
      <div class="muted">No coupons assigned yet.</div>
    <?php else: ?>
      <div class="grid">
        <?php foreach($rows as $r): ?>
          <?php [$label,$cls] = couponStatus($r); ?>
          <div class="coupon">
            <div class="code"><?= e($r['code']) ?></div>
            <div class="muted">
              <?= $r['discount_type']==='percent'
                ? e($r['discount_value'])."% OFF"
                : "₹ ".e($r['discount_value'])." OFF" ?>
            </div>
            <div class="muted">Expires: <?= e($r['expires_at'] ?? '—') ?></div>
            <span class="tag <?= $cls ?>"><?= $label ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
