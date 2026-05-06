<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

if (session_status() === PHP_SESSION_NONE) session_start();
require_role('user');

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** ✅ Support both session keys (uid OR user_id) */
$uid = 0;
if (isset($_SESSION['uid'])) $uid = (int)$_SESSION['uid'];
elseif (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];

if ($uid <= 0) {
  echo "Session expired. Please login again.";
  exit;
}

$paidMsg = isset($_GET['paid']) ? "Payment successful. Order confirmed." : "";
$flashOk = "";
$flashErr = "";

/** ✅ Return eligibility within 7 days after delivery_date */
function return_eligible(?string $deliveryDate): bool {
  if (!$deliveryDate || $deliveryDate === '0000-00-00' || $deliveryDate === '0000-00-00 00:00:00') return false;
  try {
    $today = new DateTime("now");
    $deliv = new DateTime($deliveryDate);
    $diffDays = (int)$deliv->diff($today)->format('%r%a');
    return ($diffDays >= 0 && $diffDays <= 7);
  } catch (Throwable $e) {
    return false;
  }
}

/**
 * ✅ Return progress calculator (4-day process after approval)
 * pending  => just submitted/review
 * approved => 4-day timeline starts from decided_at (fallback requested_at)
 * rejected => stopped
 */
function return_progress(array $o): array {
  $rStatus = strtolower((string)($o['return_status'] ?? ''));
  $requestedAt = (string)($o['return_requested_at'] ?? '');
  $decidedAt   = (string)($o['return_decided_at'] ?? '');

  $start = null;
  if ($rStatus === 'approved') {
    $start = $decidedAt ?: $requestedAt;
  }

  $day = 0;
  if ($start) {
    try {
      $now = new DateTime("now");
      $st  = new DateTime($start);
      $d   = (int)$st->diff($now)->format('%r%a');
      if ($d < 0) $d = 0;
      if ($d > 4) $d = 4;
      $day = $d;
    } catch (Throwable $e) { $day = 0; }
  }

  $complete = ($rStatus === 'approved' && $day >= 4);
  return [$rStatus, $day, $complete];
}

/**
 * ✅ Handle Return Request submission (from popup)
 * Rules:
 * - Only if delivered_date exists
 * - Only within 7 days after delivery_date
 * - Only once per order (if pending/approved already exists)
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'return_request') {
  $orderId = (int)($_POST['order_id'] ?? 0);
  $reason  = trim((string)($_POST['reason'] ?? ''));
  $agree   = (int)($_POST['agree'] ?? 0);

  try {
    if ($orderId <= 0) throw new Exception("Invalid order.");
    if ($agree !== 1) throw new Exception("Please accept the return policy to continue.");
    if ($reason === "" || mb_strlen($reason) < 6) throw new Exception("Please enter a valid reason (min 6 characters).");

    // ✅ verify ownership + get delivery_date + status
    $st = $conn->prepare("SELECT id, status, delivery_date FROM orders WHERE id=? AND user_id=? LIMIT 1");
    $st->bind_param("ii", $orderId, $uid);
    $st->execute();
    $ord = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$ord) throw new Exception("Order not found.");

    $deliveryDate = $ord['delivery_date'] ?? null;
    if (!$deliveryDate || $deliveryDate === '0000-00-00' || $deliveryDate === '0000-00-00 00:00:00') {
      throw new Exception("Return is available only after the order is delivered.");
    }

    // ✅ within 7 days after delivery
    $today = new DateTime("now");
    $deliv = new DateTime($deliveryDate);
    $diffDays = (int)$deliv->diff($today)->format('%r%a');

    if ($diffDays < 0) throw new Exception("Return can be requested only after delivery.");
    if ($diffDays > 7) throw new Exception("Return window closed. You can return only within 7 days after delivery.");

    // ✅ block if already requested (pending/approved)
    $ck = $conn->prepare("SELECT id, status FROM return_requests WHERE user_id=? AND order_id=? ORDER BY id DESC LIMIT 1");
    $ck->bind_param("ii", $uid, $orderId);
    $ck->execute();
    $existing = $ck->get_result()->fetch_assoc();
    $ck->close();

    if ($existing && in_array(strtolower((string)$existing['status']), ['pending','approved'], true)) {
      throw new Exception("A return request is already " . strtolower($existing['status']) . " for this order.");
    }

    // ✅ pick first order_item_id (so admin JOIN works)
    $it = $conn->prepare("SELECT id FROM order_items WHERE order_id=? ORDER BY id ASC LIMIT 1");
    $it->bind_param("i", $orderId);
    $it->execute();
    $item = $it->get_result()->fetch_assoc();
    $it->close();

    if (!$item) throw new Exception("No order items found for this order.");

    $orderItemId = (int)$item['id'];

    // ✅ insert request
    $ins = $conn->prepare("
      INSERT INTO return_requests (user_id, order_id, order_item_id, reason, status, requested_at)
      VALUES (?, ?, ?, ?, 'pending', NOW())
    ");
    $ins->bind_param("iiis", $uid, $orderId, $orderItemId, $reason);
    $ins->execute();
    $ins->close();

    $flashOk = "Return request submitted. Our team will review it within 24-48 hours.";
  } catch (Throwable $ex) {
    $flashErr = $ex->getMessage();
  }
}

/**
 * ✅ Orders list
 * ✅ Also fetch latest return request info per order
 * ✅ Added: requested_at for tracking + completion logic
 */
try {
  $sql = "
    SELECT
      o.id,
      o.order_no,
      o.status,
      o.total,
      o.created_at,
      o.delivery_date,
      (
      SELECT p.name
      FROM order_items oi
      JOIN products p ON p.id = oi.product_id
      WHERE oi.order_id = o.id
      ORDER BY oi.id ASC
      LIMIT 1
    ) AS product_name,

    (
      SELECT p.image_path
      FROM order_items oi
      JOIN products p ON p.id = oi.product_id
      WHERE oi.order_id = o.id
      ORDER BY oi.id ASC
      LIMIT 1
    ) AS product_image,


      

      (
        SELECT rr.status
        FROM return_requests rr
        WHERE rr.user_id = o.user_id AND rr.order_id = o.id
        ORDER BY rr.id DESC
        LIMIT 1
      ) AS return_status,

      (
        SELECT rr.admin_note
        FROM return_requests rr
        WHERE rr.user_id = o.user_id AND rr.order_id = o.id
        ORDER BY rr.id DESC
        LIMIT 1
      ) AS return_admin_note,

      (
        SELECT rr.decided_at
        FROM return_requests rr
        WHERE rr.user_id = o.user_id AND rr.order_id = o.id
        ORDER BY rr.id DESC
        LIMIT 1
      ) AS return_decided_at,

      (
        SELECT rr.requested_at
        FROM return_requests rr
        WHERE rr.user_id = o.user_id AND rr.order_id = o.id
        ORDER BY rr.id DESC
        LIMIT 1
      ) AS return_requested_at

    FROM orders o
    LEFT JOIN (
      SELECT order_id, MIN(id) AS first_item_id
      FROM order_items
      GROUP BY order_id
    ) oi1 ON oi1.order_id = o.id
    WHERE o.user_id = ?
    ORDER BY o.id DESC
  ";

  $res = $conn->prepare($sql);
  $res->bind_param("i", $uid);
  $res->execute();
  $orders = $res->get_result()->fetch_all(MYSQLI_ASSOC);
  $res->close();
} catch (Throwable $ex) {
  $orders = [];
  $flashErr = $flashErr ?: ("Orders load error: " . $ex->getMessage());
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>My Orders • ElectroCart</title>
  <style>
    :root{
      --bg1:#f6f8ff;
      --bg2:#eef2ff;

      --text:rgba(15,23,42,.92);
      --muted:rgba(15,23,42,.62);

      --line:rgba(15,23,42,.12);

      --accent:#38bdf8;
      --accent2:#8b5cf6;

      --good:#16a34a;
      --bad:#e11d48;
      --warn:#f59e0b;

      --r:22px;
      --shadow:0 18px 50px rgba(2,6,23,.10);
    }

    *{box-sizing:border-box}

    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background:
        radial-gradient(900px 520px at 15% 18%, rgba(56,189,248,.20), transparent 60%),
        radial-gradient(800px 560px at 85% 22%, rgba(139,92,246,.16), transparent 60%),
        linear-gradient(180deg,var(--bg1),var(--bg2));
    }

   .wrap{
  width:100%;
  max-width:100%;
  margin-top:0px;   /* ← this creates space below header */
  padding:0px 0px;
}





    .topbar{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.82);
      backdrop-filter:blur(14px);
      box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards;
    }

    .nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center}

    .nav a{
      text-decoration:none;color:var(--text);opacity:.95;
      padding:10px 12px;border:1px solid rgba(15,23,42,.10);
      border-radius:999px;background:rgba(255,255,255,.74);
      transition:transform .15s ease, opacity .15s ease, background .15s ease;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }
    .nav a:hover{opacity:1;transform:translateY(-1px);background:rgba(255,255,255,.92)}

    .pill{
      display:inline-flex;align-items:center;gap:10px;padding:10px 12px;border-radius:999px;
      border:1px solid rgba(56,189,248,.35);
      background:rgba(56,189,248,.12);
      font-weight:1000;
    }

    .card{
  margin-top:16px;
  border-radius:22px;
  padding:22px;
  background:#ffffff;
  box-shadow:0 20px 50px rgba(0,0,0,.08);
}

    .muted{color:var(--muted)}

    .msg{
      margin-top:10px;border-radius:16px;padding:12px 12px;
      border:1px solid rgba(22,163,74,.25);
      background:rgba(22,163,74,.08);
      font-size:13.5px;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }
    .msg.err{
      border-color:rgba(225,29,72,.25);
      background:rgba(225,29,72,.08);
    }

    .grid{
  display:grid;
  gap:28px;
  .order + .order{
  margin-top:20px;
}


margin-top:12px}

   .order{
  border:1px solid rgba(15,23,42,.10);
  border-radius:18px;
  background:rgba(255,255,255,.74);
  padding:18px;

  display:flex;
  justify-content:space-between;
  align-items:center;
  gap:20px;
  flex-wrap:wrap;

  box-shadow:0 10px 24px rgba(2,6,23,.06);
}

    @media(max-width:880px){.order{grid-template-columns:1fr 1fr;}}
    @media(max-width:520px){.order{grid-template-columns:1fr;}}

    /* ✅ Blur after return completed */
    .order.return-done{
      filter: blur(1.6px);
      opacity:.55;
      pointer-events:none;
      user-select:none;
    }

    .tag{
      display:inline-flex;align-items:center;gap:8px;padding:8px 10px;border-radius:999px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.70);
      font-weight:900;
    }
    .tag.paid{border-color:rgba(22,163,74,.25);background:rgba(22,163,74,.10)}
    .tag.pending{border-color:rgba(245,158,11,.25);background:rgba(245,158,11,.12)}
    .tag.other{border-color:rgba(56,189,248,.25);background:rgba(56,189,248,.10)}

    .btn{
      cursor:pointer;border:0;padding:10px 12px;border-radius:16px;font-weight:1000;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:10px;
      box-shadow:0 10px 24px rgba(2,6,23,.10);
      white-space:nowrap;
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.02)}

    .btn.ghost{
      background:rgba(255,255,255,.74);
      color:var(--text);
      border:1px solid rgba(15,23,42,.12);
      font-weight:900;
      box-shadow:0 10px 24px rgba(2,6,23,.06);
    }
    .btn.danger{
      background:linear-gradient(90deg, rgba(225,29,72,.95), rgba(245,158,11,.95));
    }

    .ret-pill{
      display:inline-flex;align-items:center;gap:8px;
      padding:7px 10px;border-radius:999px;
      border:1px solid rgba(15,23,42,.12);
      background:#fff;
      font-weight:900;
      font-size:12px;
    }
    .ret-pill.pending{border-color:rgba(245,158,11,.25);background:rgba(245,158,11,.12)}
    .ret-pill.approved{border-color:rgba(22,163,74,.25);background:rgba(22,163,74,.10)}
    .ret-pill.rejected{border-color:rgba(225,29,72,.25);background:rgba(225,29,72,.08)}

    /* small progress line */
    .ret-mini{
      margin-top:6px;
      font-size:12px;
      color:rgba(15,23,42,.72);
    }
    /* ===== RETURN MODAL FIX ===== */

.modal-backdrop{
  position:fixed;
  inset:0;
  background:rgba(0,0,0,.45);
  display:none;
  align-items:center;
  justify-content:center;
  z-index:9999;
}

.modal-backdrop.show{
  display:flex;
}

.modal{
  width:100%;
  max-width:520px;
  background:#fff;
  border-radius:18px;
  padding:20px;
  box-shadow:0 30px 80px rgba(0,0,0,.25);
  animation:pop .25s ease;
}

@keyframes pop{
  from{transform:scale(.9);opacity:0}
  to{transform:scale(1);opacity:1}
}

.modal-head{
  display:flex;
  justify-content:space-between;
  align-items:center;
  margin-bottom:14px;
}

.modal-body textarea{
  width:100%;
  min-height:80px;
  padding:8px;
  border-radius:8px;
  border:1px solid #ddd;
}

.policy{
  background:#f8fafc;
  padding:10px;
  border-radius:12px;
  font-size:13px;
}


    @keyframes rise{to{transform:translateY(0);opacity:1}}
  </style>
</head>
<body>
  <?php require_once __DIR__ . "/../partials/header.php"; ?>



 <div class="wrap">
  <div class="card">

    <h2 style="margin:0 0 6px">Order history</h2>
    <div class="muted">Track status, view items, download invoice, and request return.</div>

    <?php if ($paidMsg): ?><div class="msg"><b>Done:</b> <?= e($paidMsg) ?></div><?php endif; ?>
    <?php if ($flashOk): ?><div class="msg"><b>Success:</b> <?= e($flashOk) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="msg err"><b>Oops:</b> <?= e($flashErr) ?></div><?php endif; ?>

    <?php if (empty($orders)): ?>
      <div class="muted" style="margin-top:12px">No orders yet. Go buy something.</div>
      <div style="margin-top:12px">
        <a class="btn" href="/demo_u1/sdp-electroshop/user/products.php">Browse products</a>
      </div>
    <?php else: ?>
      <div class="grid">
        <?php foreach($orders as $o): ?>
          <?php
            $st = (string)($o['status'] ?? '');
            $tagClass = ($st==='paid') ? 'paid' : (($st==='pending') ? 'pending' : 'other');

            $eligible = return_eligible($o['delivery_date'] ?? null);

            [$rStatus, $rDay, $returnDone] = return_progress($o);
            $hasReturn = in_array($rStatus, ['pending','approved','rejected'], true);

            // do not show return button if already pending/approved
            $blockReturn = in_array($rStatus, ['pending','approved'], true);

            // only allow return on delivered-within-7-days orders
            $showReturnBtn = $eligible && !$blockReturn && !$returnDone;

            $retCls = $rStatus==='approved'?'approved':($rStatus==='rejected'?'rejected':'pending');
            $orderClass = $returnDone ? "return-done" : "";
          ?>
          <div class="order <?= e($orderClass) ?>">
            <div>
             <div style="display:flex;gap:14px;align-items:center">

  <?php if (!empty($o['product_image'])): ?>
    <img 
      src="/demo_u1/sdp-electroshop/<?= e($o['product_image']) ?>"
      style="width:60px;height:60px;object-fit:cover;border-radius:14px;border:1px solid rgba(15,23,42,.12)">
  <?php endif; ?>

  <div>
    <div style="font-weight:1100">
      <?= e($o['product_name'] ?? 'Product') ?>
    </div>

    <div class="muted" style="font-size:12.5px;margin-top:4px">
      Placed: <?= e($o['created_at'] ?? '') ?> • Delivery: <?= e($o['delivery_date'] ?? '-') ?>
    </div>
  </div>

</div>

              
              <?php if ($hasReturn): ?>
                <div style="margin-top:8px;display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                  <span class="ret-pill <?= e($retCls) ?>">RETURN: <?= strtoupper(e($rStatus)) ?></span>
                  <?php if ($rStatus === 'approved'): ?>
                    <?php if ($returnDone): ?>
                      <span class="muted" style="font-size:12px">Return completed (4 days process finished).</span>
                    <?php else: ?>
                      <span class="muted" style="font-size:12px">Return in progress: Day <?= (int)$rDay ?> / 4</span>
                    <?php endif; ?>
                  <?php elseif ($rStatus === 'rejected'): ?>
                    <span class="muted" style="font-size:12px">
                      Rejected<?= !empty($o['return_decided_at']) ? " on " . e($o['return_decided_at']) : "" ?>.
                      <?= !empty($o['return_admin_note']) ? " Note: " . e($o['return_admin_note']) : "" ?>
                    </span>
                  <?php else: ?>
                    <span class="muted" style="font-size:12px">We’re reviewing your request (usually 24–48 hours).</span>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>

            <div>
              <div class="muted" style="font-size:12px">Total</div>
              <div style="font-weight:1100">₹ <?= number_format((float)($o['total'] ?? 0), 2) ?></div>
            </div>

            <div>
              <div class="muted" style="font-size:12px">Status</div>
              <div class="tag <?= e($tagClass) ?>"><?= strtoupper(e($st)) ?></div>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end">
              <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/order_view.php?order_id=<?= (int)($o['id'] ?? 0) ?>">View</a>

              <?php if ($st === 'pending'): ?>
                <a class="btn" href="/demo_u1/sdp-electroshop/user/payment_mock.php?order_id=<?= (int)($o['id'] ?? 0) ?>">Pay</a>
              <?php endif; ?>

              <?php if ($st === 'paid'): ?>
                <a class="btn" href="/demo_u1/sdp-electroshop/user/invoice.php?order_id=<?= (int)($o['id'] ?? 0) ?>">Invoice</a>
              <?php endif; ?>

              <?php if ($showReturnBtn): ?>
                <button
                  class="btn danger"
                  type="button"
                  onclick="openReturnModal(<?= (int)($o['id'] ?? 0) ?>, '<?= e($o['order_no'] ?? '') ?>', '<?= e($o['delivery_date'] ?? '-') ?>')"
                >Return</button>
              <?php elseif (!$showReturnBtn && $eligible && $blockReturn && !$returnDone): ?>
                <button class="btn ghost" type="button" disabled style="opacity:.65;cursor:not-allowed">Return Requested</button>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="muted" style="margin-top:10px;font-size:12px">
        Note: After a return is completed (4 days after approval), that order becomes locked and blurred.
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- ✅ Return Modal (same as your code) -->
<div class="modal-backdrop" id="retBackdrop" aria-hidden="true">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="retTitle">
    <div class="modal-head">
      <div>
        <div id="retTitle" style="font-weight:1100">Return Request</div>
        <div class="muted" id="retSub" style="font-size:12.5px;margin-top:2px"></div>
      </div>
      <button class="closex" type="button" onclick="closeReturnModal()">✕</button>
    </div>

    <div class="modal-body">
      <div class="policy">
        <div style="font-weight:1000;margin-bottom:6px">Return policy (7 days after delivery)</div>
        <ul style="margin:0;padding-left:18px">
          <li>Return request must be placed within <b>7 days</b> from delivery date.</li>
          <li>Product must be unused, unbroken, and in original packaging.</li>
          <li>Include all accessories, manuals, and invoice.</li>
          <li>After approval, pickup is scheduled within 2–3 working days.</li>
          <li>Refund/Replacement is processed after quality check.</li>
        </ul>
      </div>

      <form method="post" style="margin-top:12px" onsubmit="return validateReturnForm();">
        <input type="hidden" name="action" value="return_request">
        <input type="hidden" name="order_id" id="retOrderId" value="0">

        <div class="field">
          <label for="retReason" style="font-weight:900">Reason (required)</label>
          <textarea id="retReason" name="reason" placeholder="Example: Product is damaged / not as described / wrong item delivered..."></textarea>
        </div>

        <label class="check">
          <input type="checkbox" name="agree" value="1" id="retAgree">
          <span>I confirm the product is in returnable condition and I agree to the return policy.</span>
        </label>

        <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:14px;flex-wrap:wrap">
          <button class="btn ghost" type="button" onclick="closeReturnModal()">Cancel</button>
          <button class="btn danger" type="submit">Submit Return Request</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php require_once __DIR__ . "/../partials/footer.php"; ?>


<script>
  const bd = document.getElementById('retBackdrop');
  const orderIdEl = document.getElementById('retOrderId');
  const subEl = document.getElementById('retSub');
  const reasonEl = document.getElementById('retReason');
  const agreeEl = document.getElementById('retAgree');

  function openReturnModal(orderId, orderNo, deliveryDate){
    orderIdEl.value = orderId;
    subEl.textContent = `Order: ${orderNo} • Delivered: ${deliveryDate} • Return window: 7 days`;
    reasonEl.value = "";
    agreeEl.checked = false;
    bd.classList.add('show');
    bd.setAttribute('aria-hidden', 'false');
    setTimeout(()=>reasonEl.focus(), 50);
  }

  function closeReturnModal(){
    bd.classList.remove('show');
    bd.setAttribute('aria-hidden', 'true');
  }

  function validateReturnForm(){
    const reason = (reasonEl.value || '').trim();
    if (reason.length < 6){
      alert("Please enter a valid reason (min 6 characters).");
      reasonEl.focus();
      return false;
    }
    if (!agreeEl.checked){
      alert("Please accept the return policy to continue.");
      return false;
    }
    return true;
  }

  bd.addEventListener('click', (e)=>{
    if (e.target === bd) closeReturnModal();
  });

  window.addEventListener('keydown', (e)=>{
    if (e.key === 'Escape' && bd.classList.contains('show')) closeReturnModal();
  });
</script>
</body>
</html>
