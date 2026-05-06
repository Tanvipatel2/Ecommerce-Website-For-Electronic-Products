<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

$uid = (int)$_SESSION['uid'];

$msg=""; $err="";

if (isset($_POST['request_return'])) {
  $order_id = (int)($_POST['order_id'] ?? 0);
  $reason = trim($_POST['reason'] ?? '');

  if ($order_id <= 0) $err = "Invalid order selection.";
  elseif ($reason === '' || strlen($reason) < 8) $err = "Reason must be at least 8 characters.";
  else {
    // Verify order belongs to user + is eligible
    $st = $conn->prepare("SELECT id,status FROM orders WHERE id=? AND user_id=? LIMIT 1");
    $st->bind_param("ii", $order_id, $uid);
    $st->execute();
    $o = $st->get_result()->fetch_assoc();

    if (!$o) $err = "Order not found.";
    else {
      $os = strtolower((string)$o['status']);
      // allow returns if delivered OR paid (because delivery flow may not exist yet)
      if (!in_array($os, ['delivered','paid'], true)) {
        $err = "Return allowed only for Delivered/Paid orders (your status is $os).";
      } else {
        // prevent duplicates
        $chk = $conn->prepare("SELECT id FROM returns WHERE order_id=? AND user_id=? LIMIT 1");
        $chk->bind_param("ii", $order_id, $uid);
        $chk->execute();
        $exists = $chk->get_result()->fetch_assoc();

        if ($exists) $err = "Return request already exists for this order.";
        else {
          $ins = $conn->prepare("INSERT INTO returns(order_id,user_id,reason,status,created_at) VALUES(?,?,?,'requested',NOW())");
          $ins->bind_param("iis", $order_id, $uid, $reason);
          $ins->execute();
          $msg = "Return requested successfully.";
        }
      }
    }
  }
}

// Orders eligible for return (paid/delivered)
$ord = $conn->prepare("SELECT id,order_no,status,total,created_at FROM orders WHERE user_id=? AND status IN ('paid','delivered') ORDER BY id DESC");
$ord->bind_param("i", $uid);
$ord->execute();
$eligibleOrders = $ord->get_result()->fetch_all(MYSQLI_ASSOC);

// Return history
$rh = $conn->prepare("
  SELECT r.*, o.order_no, o.total, o.status AS order_status
  FROM returns r
  JOIN orders o ON o.id=r.order_id
  WHERE r.user_id=?
  ORDER BY r.id DESC
");
$rh->bind_param("i", $uid);
$rh->execute();
$returns = $rh->get_result()->fetch_all(MYSQLI_ASSOC);

function badge($s){
  $s = strtolower($s);
  if ($s==='requested') return ['REQUESTED','pending'];
  if ($s==='approved') return ['APPROVED','ok'];
  if ($s==='rejected') return ['REJECTED','bad'];
  if ($s==='picked') return ['PICKED','other'];
  if ($s==='refunded') return ['REFUNDED','ok'];
  return [strtoupper($s),'other'];
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Returns • ElectroCart</title>
  <style>
    :root{--bg1:#0b1020;--bg2:#0a1638;--text:rgba(255,255,255,.92);--muted:rgba(255,255,255,.62);--line:rgba(255,255,255,.16);
      --accent:#7dd3fc;--accent2:#a78bfa;--good:#34d399;--bad:#fb7185;--warn:#fbbf24;--r:22px;--shadow:0 20px 60px rgba(0,0,0,.45);
      --fieldBg: rgba(0,0,0,.18);--fieldBg2: rgba(0,0,0,.28);--fieldBorder: rgba(255,255,255,.14)}
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;color:var(--text);font-family:system-ui;background:
      radial-gradient(900px 500px at 15% 20%, rgba(125,211,252,.22), transparent 60%),
      radial-gradient(800px 520px at 85% 25%, rgba(167,139,250,.18), transparent 60%),
      linear-gradient(180deg,var(--bg1),var(--bg2))}
    .wrap{max-width:1100px;margin:0 auto;padding:22px 16px 40px}
    .topbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.08);backdrop-filter:blur(14px);box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards;}
    .nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
    .nav a{text-decoration:none;color:var(--text);opacity:.88;padding:10px 12px;border:1px solid rgba(255,255,255,.12);
      border-radius:999px;background:rgba(0,0,0,.10);transition:transform .15s ease, opacity .15s ease;}
    .nav a:hover{opacity:1;transform:translateY(-1px)}
    .pill{display:inline-flex;align-items:center;gap:10px;padding:10px 12px;border-radius:999px;border:1px solid rgba(125,211,252,.35);
      background:rgba(125,211,252,.10);font-weight:1000}
    .grid{display:grid;grid-template-columns: 1fr 1fr;gap:16px;margin-top:16px}
    @media(max-width:980px){.grid{grid-template-columns:1fr}}
    .card{border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.10), rgba(255,255,255,.06));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px;
      transform:translateY(10px);opacity:0;animation:rise .6s .06s ease forwards;}
    .muted{color:var(--muted)}
    .msg{margin-top:10px;border-radius:16px;padding:12px 12px;border:1px solid rgba(255,255,255,.14);background:rgba(255,255,255,.06);font-size:13.5px}
    .msg.ok{border-color:rgba(52,211,153,.35)} .msg.ok b{color:var(--good)}
    .msg.err{border-color:rgba(251,113,133,.35)} .msg.err b{color:var(--bad)}
    .field{border-radius:16px;border:1px solid var(--fieldBorder);background:var(--fieldBg);overflow:hidden;
      transition:border .2s ease, transform .2s ease, box-shadow .2s ease, background .2s ease;}
    .field:focus-within{border-color: rgba(125,211,252,.55);background: var(--fieldBg2);transform: translateY(-1px);box-shadow:0 0 0 5px rgba(125,211,252,.12)}
    select,textarea{width:100%;border:0;outline:0;background:transparent;color:var(--text);padding:14px 14px;font-size:14.5px}
    option{background:#0b1020;color:rgba(255,255,255,.92)}
    textarea{min-height:100px;resize:vertical}
    .btn{cursor:pointer;border:0;padding:12px 14px;border-radius:18px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;background:linear-gradient(90deg,var(--accent),var(--accent2));color:#061322;
      text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:10px}
    .btn:hover{transform:translateY(-2px);filter:brightness(1.06)}
    .btn.ghost{background:rgba(0,0,0,.12);color:var(--text);border:1px solid rgba(255,255,255,.14);font-weight:900}
    .list{display:grid;gap:10px;margin-top:12px}
    .item{border:1px solid rgba(255,255,255,.12);border-radius:18px;background:rgba(0,0,0,.10);padding:14px;
      display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center}
    .tag{display:inline-flex;align-items:center;gap:8px;padding:8px 10px;border-radius:999px;border:1px solid rgba(255,255,255,.12);
      background:rgba(0,0,0,.10);font-weight:1000}
    .tag.ok{border-color:rgba(52,211,153,.35);background:rgba(52,211,153,.10)}
    .tag.bad{border-color:rgba(251,113,133,.35);background:rgba(251,113,133,.10)}
    .tag.pending{border-color:rgba(251,191,36,.35);background:rgba(251,191,36,.10)}
    .tag.other{border-color:rgba(125,211,252,.25);background:rgba(125,211,252,.08)}
    @keyframes rise{to{transform:translateY(0);opacity:1}}
  </style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div style="font-weight:1100;letter-spacing:.2px">ElectroCart • Returns</div>
    <div class="nav">
      <a href="/demo_u1/sdp-electroshop/user/orders.php">Orders</a>
      <a class="pill" href="/demo_u1/sdp-electroshop/user/returns.php">Returns</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="grid">
    <div class="card">
      <h2 style="margin:0 0 6px">Request a return</h2>
      <div class="muted">Allowed for Paid/Delivered orders. No duplicates.</div>

      <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

      <?php if (empty($eligibleOrders)): ?>
        <div class="muted" style="margin-top:12px">No eligible orders found (Paid/Delivered).</div>
        <a class="btn" style="margin-top:12px" href="/demo_u1/sdp-electroshop/user/orders.php">Go to Orders</a>
      <?php else: ?>
        <form method="post" style="display:grid;gap:10px;margin-top:12px">
          <div>
            <label class="muted">Select order</label>
            <div class="field">
              <select name="order_id" required>
                <option value="">Choose your order</option>
                <?php foreach($eligibleOrders as $o): ?>
                  <option value="<?= (int)$o['id'] ?>">
                    <?= e($o['order_no']) ?> • <?= strtoupper(e($o['status'])) ?> • ₹ <?= number_format((float)$o['total'],2) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div>
            <label class="muted">Reason</label>
            <div class="field">
              <textarea name="reason" placeholder="Example: Product not working / wrong item / damaged packaging..." required></textarea>
            </div>
          </div>

          <button class="btn" type="submit" name="request_return">Submit Return Request</button>
        </form>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2 style="margin:0 0 6px">My return requests</h2>
      <div class="muted">Track approvals, pickups, and refunds.</div>

      <?php if (empty($returns)): ?>
        <div class="muted" style="margin-top:12px">No return requests yet.</div>
      <?php else: ?>
        <div class="list">
          <?php foreach($returns as $r): ?>
            <?php [$lbl,$cls] = badge($r['status']); ?>
            <div class="item">
              <div>
                <div style="font-weight:1100"><?= e($r['order_no']) ?></div>
                <div class="muted" style="font-size:12.5px;margin-top:4px">
                  Requested: <?= e($r['created_at']) ?> • Order total: ₹ <?= number_format((float)$r['total'],2) ?>
                </div>
                <div class="muted" style="font-size:12.5px;margin-top:6px">
                  Reason: <?= e($r['reason']) ?>
                </div>
              </div>
              <div class="tag <?= e($cls) ?>"><?= e($lbl) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
