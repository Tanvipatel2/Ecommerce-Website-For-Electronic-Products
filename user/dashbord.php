<?php
// user/dashbord.php (FULL UPDATED)
// ✅ LIGHT THEME VERSION (NO structure change)
// ✅ Same PHP logic, same layout/sections, ONLY colors/background adjusted to light UI

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (!empty($_SESSION['uid']) && empty($_SESSION['role'])) $_SESSION['role'] = 'user';
require_role('user');

if (!function_exists('e')) {
  function e($s) { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$uid  = (int)($_SESSION['uid'] ?? 0);
$name = (string)($_SESSION['name'] ?? 'User');
$now  = new DateTime();

function dt_safe($s) {
  try { return new DateTime($s); }
  catch (Exception $e) { return new DateTime(); }
}

function niceDiscount($type, $value) {
  $type  = strtolower((string)$type);
  $value = (float)$value;

  if ($type === 'percent') {
    return rtrim(rtrim(number_format($value, 2), '0'), '.') . "% OFF";
  }
  return "₹ " . number_format($value, 2) . " OFF";
}

function badgeClass($s) {
  $s = strtolower((string)$s);
  if ($s === 'paid' || $s === 'delivered') return 'paid';
  if ($s === 'pending') return 'pending';
  if ($s === 'cancelled') return 'bad';
  return 'other';
}

// ----------------------------
// Handle Apply/Remove coupon (one at a time)
// ----------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';

  if ($action === 'apply_coupon') {
    $code = trim((string)($_POST['code'] ?? ''));
    if ($code !== '') $_SESSION['applied_coupon_code'] = $code;

    header("Location: /demo_u1/sdp-electroshop/user/dashbord.php");
    exit;
  }

  if ($action === 'remove_coupon') {
    unset($_SESSION['applied_coupon_code']);

    header("Location: /demo_u1/sdp-electroshop/user/dashbord.php");
    exit;
  }
}

$appliedCode = (string)($_SESSION['applied_coupon_code'] ?? '');

// ----------------------------
// Fetch user details
// ----------------------------
$u = $conn->prepare("SELECT * FROM users WHERE id=? LIMIT 1");
$u->bind_param("i", $uid);
$u->execute();
$user = $u->get_result()->fetch_assoc() ?: [];
$u->close();

$email  = $user['email'] ?? ($_SESSION['email'] ?? '');
$mobile = $user['mobile'] ?? ($user['phone'] ?? '');
$joined = $user['created_at'] ?? '';
$role   = $user['role'] ?? ($_SESSION['role'] ?? 'user');

// joined age (kept for your existing logic)
$joinedDT = $joined ? dt_safe($joined) : null;
$daysSinceJoin = null;

if ($joinedDT) {
  $diff = $joinedDT->diff($now);
  $daysSinceJoin = (int)$diff->format('%a');
}

// ----------------------------
// KPI: orders, cart items
// ----------------------------
$oc = $conn->prepare("SELECT COUNT(*) AS c FROM orders WHERE user_id=?");
$oc->bind_param("i", $uid);
$oc->execute();
$orderCount = (int)($oc->get_result()->fetch_assoc()['c'] ?? 0);
$oc->close();

$cartCount = 0;
if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

if (is_array($_SESSION['cart'])) {
  foreach ($_SESSION['cart'] as $it) {
    if (is_array($it) && isset($it['qty'])) $cartCount += (int)$it['qty'];
    else $cartCount += (int)$it;
  }
}

// ----------------------------
// Recent orders (last 3)
// ----------------------------
$ro = $conn->prepare("
  SELECT id, order_no, status, total, created_at
  FROM orders
  WHERE user_id=?
  ORDER BY id DESC
  LIMIT 3
");
$ro->bind_param("i", $uid);
$ro->execute();
$recentOrders = $ro->get_result()->fetch_all(MYSQLI_ASSOC);
$ro->close();

// ----------------------------
// ✅ SPECIAL first-login coupon (3 days) + 2 more coupons (all codes different)
// ----------------------------
$SPECIAL_CODE  = "FIRST3DAY";
$SPECIAL_TITLE = "First login gift";

$hc = $conn->prepare("SELECT COUNT(*) AS c FROM user_coupons WHERE user_id=?");
$hc->bind_param("i", $uid);
$hc->execute();
$hasAny = (int)($hc->get_result()->fetch_assoc()['c'] ?? 0);
$hc->close();

if ($hasAny === 0) {

  // (A) Ensure special coupon exists
  $specialId = 0;

  $chk = $conn->prepare("SELECT id FROM coupons WHERE code=? ORDER BY id DESC LIMIT 1");
  $chk->bind_param("s", $SPECIAL_CODE);
  $chk->execute();
  $specialId = (int)($chk->get_result()->fetch_assoc()['id'] ?? 0);
  $chk->close();

  if ($specialId === 0) {
    $discountType  = "percent";
    $discountValue = 15;
    $minTotal      = 0;
    $firstOnly     = 1;
    $maxUses       = 1;
    $baseDays      = 3; // ✅ 3 days
    $extIf         = 0;
    $extDays       = 0;
    $isActive      = 1;

    $insC = $conn->prepare("
      INSERT INTO coupons
        (code, discount_type, discount_value, min_order_total, first_order_only, max_uses_per_user,
         base_valid_days, extend_if_login_within_days, extend_days, is_active, created_at)
      VALUES
        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    $insC->bind_param(
      "ssddiiiiii",
      $SPECIAL_CODE,
      $discountType,
      $discountValue,
      $minTotal,
      $firstOnly,
      $maxUses,
      $baseDays,
      $extIf,
      $extDays,
      $isActive
    );

    $insC->execute();
    $specialId = (int)$conn->insert_id;
    $insC->close();

    if ($specialId === 0) {
      $chk2 = $conn->prepare("SELECT id FROM coupons WHERE code=? ORDER BY id DESC LIMIT 1");
      $chk2->bind_param("s", $SPECIAL_CODE);
      $chk2->execute();
      $specialId = (int)($chk2->get_result()->fetch_assoc()['id'] ?? 0);
      $chk2->close();
    }
  }

  // (B) Assign special coupon expires = NOW + 3 days
  if ($specialId > 0) {
    $exp = (clone $now)->modify("+3 days")->format("Y-m-d H:i:s");

    $insS = $conn->prepare("
      INSERT IGNORE INTO user_coupons (user_id, coupon_id, expires_at)
      VALUES (?,?,?)
    ");
    $insS->bind_param("iis", $uid, $specialId, $exp);
    $insS->execute();
    $insS->close();
  }

  // (C) Pick 2 more active coupons with DIFFERENT codes (exclude special)
  $pick = $conn->prepare("
    SELECT
      MIN(c.id) AS id,
      c.code,
      MAX(c.base_valid_days) AS base_valid_days,
      MAX(c.extend_if_login_within_days) AS extend_if_login_within_days,
      MAX(c.extend_days) AS extend_days,
      MAX(c.created_at) AS created_at
    FROM coupons c
    WHERE c.is_active=1 AND c.code <> ?
    GROUP BY c.code
    ORDER BY id DESC
    LIMIT 2
  ");

  $pick->bind_param("s", $SPECIAL_CODE);
  $pick->execute();
  $toAssign = $pick->get_result()->fetch_all(MYSQLI_ASSOC);
  $pick->close();

  foreach ($toAssign as $c) {
    $baseDays = (int)($c['base_valid_days'] ?? 5);
    $extIf    = (int)($c['extend_if_login_within_days'] ?? 0);
    $extDays  = (int)($c['extend_days'] ?? 0);

    $start = !empty($c['created_at']) ? dt_safe($c['created_at']) : new DateTime();
    $validDays = $baseDays;

    if ($extIf > 0 && $daysSinceJoin !== null && $daysSinceJoin <= $extIf) {
      $validDays += max(0, $extDays);
    }

    $exp = (clone $start)->modify("+{$validDays} days")->format("Y-m-d H:i:s");

    $ins = $conn->prepare("
      INSERT IGNORE INTO user_coupons (user_id, coupon_id, expires_at)
      VALUES (?,?,?)
    ");
    $cid = (int)($c['id'] ?? 0);
    $ins->bind_param("iis", $uid, $cid, $exp);
    $ins->execute();
    $ins->close();
  }
}

// ----------------------------
// Fetch assigned coupons for this user
// ----------------------------
$q = $conn->prepare("
  SELECT
    uc.id AS uc_id,
    uc.expires_at,
    uc.used_at,
    c.code,
    c.discount_type,
    c.discount_value,
    c.min_order_total,
    c.first_order_only,
    c.max_uses_per_user
  FROM user_coupons uc
  JOIN coupons c ON c.id = uc.coupon_id
  WHERE uc.user_id=?
  ORDER BY uc.id DESC
");
$q->bind_param("i", $uid);
$q->execute();
$assigned = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$q->close();

// ✅ De-duplicate by code for display
$seen = [];
$assignedUnique = [];

foreach ($assigned as $row) {
  $code = (string)($row['code'] ?? '');
  if ($code === '') continue;
  if (isset($seen[$code])) continue;

  $seen[$code] = true;
  $assignedUnique[] = $row;
}

// ✅ Move SPECIAL coupon to FIRST position always
$specialRow = null;
$others = [];

foreach ($assignedUnique as $row) {
  if (($row['code'] ?? '') === $SPECIAL_CODE) $specialRow = $row;
  else $others[] = $row;
}
$assignedUnique = $specialRow ? array_merge([$specialRow], $others) : $others;

// coupon count: available only
$couponCount = 0;
foreach ($assignedUnique as $a) {
  $exp = !empty($a['expires_at']) ? dt_safe($a['expires_at']) : null;
  $isExpired = $exp ? ($now > $exp) : false;
  $isUsed = !empty($a['used_at']);
  if (!$isExpired && !$isUsed) $couponCount++;
}

// ✅ Popup data (special coupon only if available & not used/expired)
$popupSpecial = null;
if (!empty($assignedUnique) && (($assignedUnique[0]['code'] ?? '') === $SPECIAL_CODE)) {
  $c0 = $assignedUnique[0];
  $exp0 = !empty($c0['expires_at']) ? dt_safe($c0['expires_at']) : null;
  $isExpired0 = $exp0 ? ($now > $exp0) : false;
  $isUsed0 = !empty($c0['used_at']);

  if (!$isExpired0 && !$isUsed0) $popupSpecial = $c0;
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>User Dashboard • ElectroCart</title>

  <style>
    :root{
      /* ✅ LIGHT THEME TOKENS */
      --bg:#f6f8ff;
      --bg2:#eef2ff;

      --text:rgba(15,23,42,.92);      /* slate-900 */
      --muted:rgba(15,23,42,.62);

      --line:rgba(15,23,42,.12);

      --accent:#38bdf8;               /* sky-400 */
      --accent2:#8b5cf6;              /* violet-500 */

      --good:#16a34a;                 /* green-600 */
      --warn:#d97706;                 /* amber-600 */
      --bad:#e11d48;                  /* rose-600 */

      --r:22px;
      --shadow:0 18px 50px rgba(2,6,23,.10);
      --shadow2:0 10px 30px rgba(2,6,23,.08);
    }

    *{box-sizing:border-box}

    body{
      margin:0;min-height:100vh;color:var(--text);
      font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;
      background:
        radial-gradient(900px 520px at 15% 18%, rgba(56,189,248,.22), transparent 60%),
        radial-gradient(800px 560px at 85% 20%, rgba(139,92,246,.18), transparent 60%),
        linear-gradient(180deg,var(--bg),var(--bg2));
    }

    /* ✅ FULL SCREEN CONTAINER (no structure change, only CSS) */
    .wrap{
      max-width:none;        /* remove fixed max width */
      width:100%;
      min-height:100vh;      /* take full screen height */
      margin:0;
      padding:22px 24px 44px; /* slight bigger padding for full-width layout */
    }
    @media(max-width:700px){
      .wrap{padding:16px 14px 34px;}
    }

    .nav{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.82);
      backdrop-filter:blur(14px);
      box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .55s ease forwards;
    }

    .brand{display:flex;gap:10px;align-items:center;font-weight:1000;letter-spacing:.3px}

    .spark{
      width:34px;height:34px;border-radius:14px;display:grid;place-items:center;
      border:1px solid rgba(56,189,248,.35);
      background:rgba(56,189,248,.16);
    }

    .navRight{display:flex;gap:10px;align-items:center;flex-wrap:wrap}

    .navRight a{
      color:rgba(15,23,42,.90);
      text-decoration:none;
      opacity:.95;
      padding:10px 12px;border:1px solid rgba(15,23,42,.10);
      border-radius:999px;
      background:rgba(255,255,255,.70);
      transition:transform .15s ease, opacity .15s ease, background .15s ease;
      white-space:nowrap;
      box-shadow:var(--shadow2);
    }

    .navRight a:hover{opacity:1;transform:translateY(-1px);background:rgba(255,255,255,.92)}

    .hello{
      color:var(--muted);padding:10px 12px;border:1px dashed rgba(15,23,42,.18);
      border-radius:999px;white-space:nowrap;background:rgba(255,255,255,.60)
    }

    /* ✅ FIX: dashboard card full width under nav */
    .section{margin-top:16px}

    .card{
      border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
      padding:16px;
      box-shadow:var(--shadow);
      backdrop-filter:blur(14px);
      transform:translateY(10px);opacity:0;animation:rise .55s .06s ease forwards;
      width:100%;
    }

    .card + .card{margin-top:16px}

    .titleRow{
      display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; align-items:flex-start;
    }
    .titleRow h2{margin:0 0 6px}
    .muted{color:var(--muted)}

    .pill{
      display:inline-flex;align-items:center;gap:8px;
      padding:8px 10px;border-radius:999px;
      border:1px solid rgba(56,189,248,.35);
      background:rgba(56,189,248,.12);
      font-weight:1000;font-size:12px;letter-spacing:.2px;
      white-space:nowrap;
      color:rgba(15,23,42,.92);
    }

    .kpi{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-top:14px}
    @media(max-width:700px){.kpi{grid-template-columns:1fr}}

    .box{
      border:1px solid rgba(15,23,42,.10);border-radius:18px;padding:14px;
      background:rgba(255,255,255,.72);
      position:relative;overflow:hidden;
      box-shadow:var(--shadow2);
    }

    .box:before{
      content:"";position:absolute;inset:-80px -60px auto auto;width:160px;height:160px;border-radius:50%;
      background: radial-gradient(circle, rgba(56,189,248,.18), transparent 60%);
      filter: blur(10px);
    }

    .box span{display:block;color:var(--muted);font-size:13px}
    .box b{display:block;font-size:22px;letter-spacing:.2px;margin-top:4px;color:rgba(15,23,42,.92)}

    .btnRow{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}

    .btn{
      display:inline-flex;gap:10px;align-items:center;
      padding:12px 14px;border-radius:18px;border:1px solid rgba(15,23,42,.10);
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;font-weight:1000;text-decoration:none;
      transition:transform .15s ease, filter .15s ease; cursor:pointer;
      white-space:nowrap;
      box-shadow:var(--shadow2);
    }

    .btn:hover{transform:translateY(-2px);filter:brightness(1.02)}

    .btn.ghost{
      background:rgba(255,255,255,.74);
      color:rgba(15,23,42,.92);
      border:1px solid rgba(15,23,42,.12);
      font-weight:900;
    }

    .list{margin-top:12px;border:1px solid rgba(15,23,42,.10);border-radius:18px;overflow:hidden;box-shadow:var(--shadow2)}

    .row{
      display:flex;justify-content:space-between;gap:10px;align-items:center;
      padding:12px;border-bottom:1px solid rgba(15,23,42,.08);
      background:rgba(255,255,255,.78);
    }
    .row:last-child{border-bottom:0}

    .row .l{min-width:0}
    .row .l b{display:block}
    .row .l small{color:var(--muted)}
    .row small{word-break:break-word}

    .tag{
      padding:7px 10px;border-radius:999px;border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.70);
      font-weight:1000;font-size:12px;text-transform:uppercase;letter-spacing:.2px;
      white-space:nowrap;
      color:rgba(15,23,42,.92);
    }

    .tag.paid{border-color:rgba(22,163,74,.25);background:rgba(22,163,74,.10)}
    .tag.pending{border-color:rgba(217,119,6,.25);background:rgba(217,119,6,.10)}
    .tag.bad{border-color:rgba(225,29,72,.25);background:rgba(225,29,72,.10)}
    .tag.other{border-color:rgba(56,189,248,.25);background:rgba(56,189,248,.10)}

    .profileGrid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
    @media(max-width:700px){.profileGrid{grid-template-columns:1fr}}

    .info{
      padding:10px 12px;border-radius:16px;border:1px solid rgba(15,23,42,.10);
      background:rgba(255,255,255,.72); min-width:0;
      box-shadow:var(--shadow2);
    }
    .info small{display:block;color:var(--muted);font-size:12px}
    .info b{display:block;margin-top:4px;font-size:13.5px;word-break:break-word;color:rgba(15,23,42,.92)}

    /* Coupons horizontal */
    .couponRail{
      margin-top:12px; display:flex; gap:12px; overflow:auto;
      padding:4px 2px 10px; scroll-snap-type:x mandatory;
    }

    .couponRail::-webkit-scrollbar{height:10px}
    .couponRail::-webkit-scrollbar-thumb{background:rgba(15,23,42,.16);border-radius:999px}
    .couponRail::-webkit-scrollbar-track{background:rgba(15,23,42,.06);border-radius:999px}

    .coupon{
      min-width: 320px; max-width: 320px; flex: 0 0 auto; scroll-snap-align:start;
      border:1px solid rgba(15,23,42,.10);border-radius:18px;
      background:rgba(255,255,255,.80);
      padding:12px; position:relative;overflow:hidden;
      box-shadow:var(--shadow2);
    }

    .coupon:before{
      content:"";position:absolute;inset:-40px -70px auto auto;width:220px;height:220px;border-radius:50%;
      background: radial-gradient(circle, rgba(139,92,246,.16), transparent 60%);
      filter: blur(12px);
    }

    .code{
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
      padding:8px 10px;border-radius:14px;border:1px dashed rgba(15,23,42,.20);
      background:rgba(2,6,23,.04);
      color:rgba(15,23,42,.92);
      font-weight:900;letter-spacing:.6px; display:inline-block;
      max-width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
    }

    .copyBtn{
      cursor:pointer;border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.78);
      color:rgba(15,23,42,.92);
      padding:10px 12px;border-radius:14px;font-weight:1000;
      transition:transform .15s ease, background .15s ease;
      white-space:nowrap;
      box-shadow:var(--shadow2);
    }

    .copyBtn:hover{transform:translateY(-1px);background:rgba(255,255,255,.94)}

    .couponMeta{margin-top:8px;color:var(--muted);font-size:13px;line-height:1.5}
    .couponMeta b{color:rgba(15,23,42,.92)}
    .couponActions{margin-top:10px;display:flex;gap:10px;flex-wrap:wrap}

    .disabled{opacity:.55;pointer-events:none;filter:grayscale(.2)}

    .coupon.special{
      border-color: rgba(217,119,6,.45);
      background: linear-gradient(180deg, rgba(255,247,237,.95), rgba(255,255,255,.80));
      box-shadow: 0 0 0 1px rgba(217,119,6,.12), var(--shadow);
    }

    .coupon.special:after{
      content:"";
      position:absolute;inset:-2px;
      border-radius:18px;
      border:2px solid rgba(217,119,6,.16);
      pointer-events:none;
      animation: glow 1.25s ease-in-out infinite;
    }

    .ribbon{
      position:absolute;top:10px;right:10px;
      padding:7px 10px;border-radius:999px;
      font-weight:1000;font-size:12px;letter-spacing:.2px;
      background: rgba(217,119,6,.12);
      border: 1px solid rgba(217,119,6,.22);
      color: rgba(15,23,42,.92);
      display:flex;align-items:center;gap:8px;
      animation: pop .7s ease both;
      z-index:2;
      white-space:nowrap;
    }

    .countdown{
      margin-top:8px;
      display:inline-flex;gap:8px;align-items:center;
      padding:8px 10px;border-radius:14px;
      border:1px solid rgba(217,119,6,.22);
      background: rgba(217,119,6,.10);
      font-weight:900;font-size:12.5px;
      color: rgba(15,23,42,.92);
      white-space:nowrap;
    }

    @keyframes glow{0%,100%{transform:scale(1); opacity:.60}50%{transform:scale(1.01); opacity:1}}
    @keyframes pop{from{transform:translateY(-6px) scale(.98); opacity:0}to{transform:translateY(0) scale(1); opacity:1}}

    .modalBackdrop{
      position:fixed;inset:0;
      background:rgba(2,6,23,.45);
      display:none;
      align-items:center;
      justify-content:center;
      padding:18px;
      z-index:9999;
    }
    .modalBackdrop.show{display:flex}

    .modal{
      width:min(520px, 100%);
      border-radius:22px;
      border:1px solid rgba(15,23,42,.12);
      background:linear-gradient(180deg, rgba(255,255,255,.95), rgba(255,255,255,.82));
      box-shadow:0 30px 90px rgba(2,6,23,.20);
      backdrop-filter:blur(14px);
      transform:translateY(10px) scale(.98);
      opacity:0;
      animation: modalIn .28s ease forwards;
      position:relative;
      overflow:hidden;
    }

    .modal:before{
      content:"";
      position:absolute;inset:-90px -120px auto auto;width:260px;height:260px;border-radius:50%;
      background: radial-gradient(circle, rgba(217,119,6,.18), transparent 60%);
      filter: blur(12px);
    }

    @keyframes modalIn{to{transform:translateY(0) scale(1); opacity:1}}

    .modalHead{
      padding:14px 14px 0;
      display:flex;justify-content:space-between;align-items:flex-start;gap:10px;
    }

    .modalTitle{display:flex;flex-direction:column;gap:3px;min-width:0}
    .modalTitle b{font-size:16px;letter-spacing:.2px;color:rgba(15,23,42,.92)}
    .modalTitle small{color:var(--muted)}

    .xbtn{
      width:40px;height:40px;border-radius:14px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.85);
      color:rgba(15,23,42,.92);
      cursor:pointer;
      display:grid;place-items:center;
      transition:transform .15s ease;
      z-index:2;
      flex:0 0 auto;
      box-shadow:var(--shadow2);
    }
    .xbtn:hover{transform:scale(1.03)}

    .modalBody{padding:12px 14px 14px}

    .modalCard{
      border:1px solid rgba(217,119,6,.22);
      background:linear-gradient(180deg, rgba(255,247,237,.92), rgba(255,255,255,.82));
      border-radius:18px;
      padding:12px;
      position:relative;
      overflow:hidden;
      box-shadow:var(--shadow2);
    }

    .modalCard:after{
      content:"";
      position:absolute;inset:-2px;
      border-radius:18px;
      border:2px solid rgba(217,119,6,.14);
      pointer-events:none;
      animation: glow 1.25s ease-in-out infinite;
    }

    .modalActions{margin-top:12px;display:flex;gap:10px;flex-wrap:wrap}

    .toast{
      position:fixed;right:16px;bottom:16px;
      background:rgba(255,255,255,.92);
      border:1px solid rgba(15,23,42,.12);
      color:rgba(15,23,42,.92);
      padding:12px 14px;border-radius:16px;
      box-shadow:0 18px 60px rgba(2,6,23,.14);
      transform:translateY(14px);opacity:0;pointer-events:none;
      transition:.25s ease;
      z-index:10000;
    }
    .toast.show{opacity:1;transform:translateY(0)}

    @keyframes rise{to{transform:translateY(0);opacity:1}}
  </style>
</head>

<body>
  <div class="wrap">
    <div class="nav">
      <div class="brand">
        <div class="spark" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none">
            <path d="M13 2L3 14h7l-1 8 12-14h-7l-1-6Z" stroke="rgba(15,23,42,.92)" stroke-width="2" stroke-linejoin="round"/>
          </svg>
        </div>
        <div> User</div>
      </div>

      <div class="navRight">
        <span class="hello">Hi, <?= e($name) ?></span>
        <a href="/demo_u1/sdp-electroshop/user/products.php">Products</a>
        <a href="/demo_u1/sdp-electroshop/user/cart.php">Cart</a>
        <a href="/demo_u1/sdp-electroshop/user/orders.php">Orders</a>
        <a href="/demo_u1/sdp-electroshop/user/profile.php">Profile</a>
        <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
      </div>
    </div>

    <!-- ✅ FIXED: proper full-width dashboard card -->
    <div class="section">
      <div class="card">
        <div class="titleRow">
          <div>
            <h2>Your dashboard</h2>
            <div class="muted">Account summary + recent orders + coupons.</div>
          </div>
          <span class="pill">Role: <?= e($role) ?></span>
        </div>

        <div class="kpi">
          <div class="box"><span>Orders</span><b><?= (int)$orderCount ?></b></div>
          <div class="box"><span>Cart items</span><b><?= (int)$cartCount ?></b></div>
          <div class="box"><span>Available coupons</span><b><?= (int)$couponCount ?></b></div>
        </div>

        <div class="btnRow">
          <a class="btn" href="/demo_u1/sdp-electroshop/user/products.php">Browse products</a>
          <a class="btn" href="/demo_u1/sdp-electroshop/user/orders.php">My orders</a>
          <a class="btn ghost" href="/demo_u1/sdp-electroshop/user/profile.php">Profile</a>
        </div>

        <div style="margin-top:16px">
          <h3 style="margin:0 0 8px">Recent orders</h3>
          <div class="muted" style="margin:0 0 12px">Last 3 orders.</div>

          <div class="list">
            <?php if (empty($recentOrders)): ?>
              <div class="row">
                <div class="l">
                  <b>No orders yet</b>
                  <small>Start shopping to see orders here.</small>
                </div>
                <a class="btn" href="/demo_u1/sdp-electroshop/user/products.php" style="padding:10px 12px;border-radius:14px">Shop</a>
              </div>
            <?php else: ?>
              <?php foreach ($recentOrders as $r): ?>
                <div class="row">
                  <div class="l">
                    <b><?= e($r['order_no'] ?? '') ?></b>
                    <small>
                      <?= e($r['created_at'] ?? '') ?> • Total: ₹ <?= number_format((float)($r['total'] ?? 0), 2) ?>
                    </small>
                  </div>

                  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;justify-content:flex-end">
                    <span class="tag <?= e(badgeClass($r['status'] ?? '')) ?>"><?= e($r['status'] ?? '') ?></span>
                    <a class="btn ghost" style="padding:10px 12px;border-radius:14px" href="/demo_u1/sdp-electroshop/user/order_view.php?order_id=<?= (int)$r['id'] ?>">View</a>
                    <a class="btn" style="padding:10px 12px;border-radius:14px" href="/demo_u1/sdp-electroshop/user/order_track.php?order_id=<?= (int)$r['id'] ?>">Track</a>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <!-- Profile + Coupons -->
    <div class="section">
      <div class="card">
        <h3 style="margin:0 0 6px">Your profile</h3>
        <div class="muted" style="margin:0">Minimal details (from users table).</div>

        <div class="profileGrid">
          <div class="info"><small>Name</small><b><?= e($user['name'] ?? $name) ?></b></div>
          <div class="info"><small>Email</small><b><?= e($email ?: '-') ?></b></div>
          <div class="info"><small>Mobile</small><b><?= e($mobile ?: '-') ?></b></div>
          <div class="info"><small>Joined</small><b><?= e($joined ?: '-') ?></b></div>
        </div>

        <div style="margin-top:16px">
          <h3 style="margin:0 0 6px">Coupon vault</h3>
          <div class="muted" style="margin:0">
            You can apply only <b>one coupon</b> at a time. Used coupons cannot be reused.
          </div>

          <?php if ($appliedCode !== ''): ?>
            <div style="margin-top:10px;padding:10px 12px;border-radius:16px;border:1px solid rgba(15,23,42,.12);background:rgba(255,255,255,.72);box-shadow:var(--shadow2);">
              <div class="muted" style="font-size:12px">Currently applied</div>
              <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;">
                <b style="font-size:14px;letter-spacing:.3px;"><?= e($appliedCode) ?></b>
                <form method="post" style="margin:0">
                  <input type="hidden" name="action" value="remove_coupon">
                  <button class="btn ghost" type="submit" style="padding:10px 12px;border-radius:14px">Remove</button>
                </form>
              </div>
            </div>
          <?php endif; ?>

          <div class="couponRail" id="couponRail">
            <?php if (empty($assignedUnique)): ?>
              <div class="coupon">
                <b>No coupons assigned</b>
                <div class="couponMeta">Add active coupons in table <b>coupons</b> and refresh dashboard.</div>
              </div>
            <?php else: ?>
              <?php foreach ($assignedUnique as $idx => $c): ?>
                <?php
                  $code = (string)($c['code'] ?? '');
                  $exp = !empty($c['expires_at']) ? dt_safe($c['expires_at']) : null;
                  $isExpired = $exp ? ($now > $exp) : false;
                  $isUsed = !empty($c['used_at']);

                  $label = niceDiscount($c['discount_type'] ?? '', $c['discount_value'] ?? 0);
                  $minTotal = (float)($c['min_order_total'] ?? 0);
                  $firstOnly = (int)($c['first_order_only'] ?? 0);

                  $cond = [];
                  if ($minTotal > 0) $cond[] = "Min order ₹ " . number_format($minTotal, 2);
                  if ($firstOnly === 1) $cond[] = "First order only";
                  if (empty($cond)) $cond[] = "No special condition";

                  $state = $isUsed ? "USED" : ($isExpired ? "EXPIRED" : "AVAILABLE");
                  $stateTag = $isUsed ? "bad" : ($isExpired ? "pending" : "paid");

                  $applyDisabled = $isUsed || $isExpired || ($appliedCode !== '' && $appliedCode !== $code);
                  $isSpecial = ($code === $SPECIAL_CODE);

                  $remainSeconds = null;
                  if ($isSpecial && $exp) $remainSeconds = max(0, $exp->getTimestamp() - $now->getTimestamp());
                ?>

                <div
                  class="coupon <?= $isSpecial ? 'special' : '' ?>"
                  <?= $isSpecial && !$isExpired && !$isUsed ? 'data-special="1"' : '' ?>
                  <?= $isSpecial && $remainSeconds !== null ? 'data-remain="'.$remainSeconds.'"' : '' ?>
                >
                  <?php if ($isSpecial): ?>
                    <div class="ribbon" title="<?= e($SPECIAL_TITLE) ?>">🎁 FIRST LOGIN • 3 DAYS</div>
                  <?php endif; ?>

                  <div class="code" id="code<?= (int)$idx ?>"><?= e($code) ?></div>

                  <div class="couponMeta">
                    <b><?= e($label) ?></b><br/>
                    <span class="tag <?= e($stateTag) ?>"><?= e($state) ?></span>
                    <?php if ($exp): ?> • Expires: <b><?= e($exp->format("d M Y")) ?></b><?php endif; ?>
                    <br/>
                    Condition: <b><?= e(implode(" • ", $cond)) ?></b>
                  </div>

                  <?php if ($isSpecial && !$isExpired && !$isUsed && $remainSeconds !== null): ?>
                    <div class="countdown">⏳ Offer ends in <span data-countdown>--:--:--</span></div>
                  <?php endif; ?>

                  <div class="couponActions">
                    <button class="copyBtn" type="button" data-copy="code<?= (int)$idx ?>">Copy</button>

                    <?php if (!$applyDisabled): ?>
                      <form method="post" style="margin:0">
                        <input type="hidden" name="action" value="apply_coupon">
                        <input type="hidden" name="code" value="<?= e($code) ?>">
                        <button class="btn" type="submit" style="padding:10px 12px;border-radius:14px">Apply</button>
                      </form>
                    <?php else: ?>
                      <button class="btn ghost disabled" type="button" style="padding:10px 12px;border-radius:14px">
                        <?= ($appliedCode !== '' && $appliedCode !== $code) ? "Only 1 coupon" : "Not available" ?>
                      </button>
                    <?php endif; ?>
                  </div>

                  <div class="muted" style="margin-top:8px;font-size:12.5px;line-height:1.5">
                    ✅ Coupon is marked as <b>USED</b> only when order is placed (you will mark it in checkout).
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>

          <div class="muted" style="margin-top:10px;font-size:12.5px;line-height:1.5">
           
          </div>
        </div>
      </div>
    </div>
  </div>

  <?php if ($popupSpecial): ?>
    <?php
      $pExp = !empty($popupSpecial['expires_at']) ? dt_safe($popupSpecial['expires_at']) : null;
      $pRemain = $pExp ? max(0, $pExp->getTimestamp() - $now->getTimestamp()) : 0;

      $pLabel = niceDiscount($popupSpecial['discount_type'] ?? '', $popupSpecial['discount_value'] ?? 0);
      $pMinTotal = (float)($popupSpecial['min_order_total'] ?? 0);
      $pFirstOnly = (int)($popupSpecial['first_order_only'] ?? 0);

      $pCond = [];
      if ($pMinTotal > 0) $pCond[] = "Min order ₹ " . number_format($pMinTotal, 2);
      if ($pFirstOnly === 1) $pCond[] = "First order only";
      if (empty($pCond)) $pCond[] = "No special condition";

      $pApplyDisabled = ($appliedCode !== '' && $appliedCode !== $SPECIAL_CODE);
    ?>

    <div class="modalBackdrop" id="specialModal" data-remain="<?= (int)$pRemain ?>">
      <div class="modal" role="dialog" aria-modal="true" aria-label="First login coupon">
        <div class="modalHead">
          <div class="modalTitle">
            <b>🎁 <?= e($SPECIAL_TITLE) ?></b>
            <small>Limited time offer (3 days only)</small>
          </div>
          <button class="xbtn" id="closeModal" type="button" aria-label="Close">✕</button>
        </div>

        <div class="modalBody">
          <div class="modalCard">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap">
              <div class="code" id="popupCode"><?= e($SPECIAL_CODE) ?></div>
              <button class="copyBtn" type="button" data-copy="popupCode">Copy</button>
            </div>

            <div class="couponMeta" style="margin-top:10px">
              <b><?= e($pLabel) ?></b><br/>
              <?php if ($pExp): ?>Expires: <b><?= e($pExp->format("d M Y")) ?></b><br/><?php endif; ?>
              Condition: <b><?= e(implode(" • ", $pCond)) ?></b>
            </div>

            <div class="countdown" style="margin-top:10px">
              ⏳ Offer ends in <span data-popup-countdown>--:--:--</span>
            </div>

            <div class="modalActions">
              <?php if (!$pApplyDisabled): ?>
                <form method="post" style="margin:0">
                  <input type="hidden" name="action" value="apply_coupon">
                  <input type="hidden" name="code" value="<?= e($SPECIAL_CODE) ?>">
                  <button class="btn" type="submit" style="padding:10px 12px;border-radius:14px">Apply now</button>
                </form>
              <?php else: ?>
                <button class="btn ghost disabled" type="button" style="padding:10px 12px;border-radius:14px">
                  Only 1 coupon at a time
                </button>
              <?php endif; ?>

              <button class="btn ghost" type="button" id="laterBtn" style="padding:10px 12px;border-radius:14px">Later</button>
            </div>
          </div>

          <div class="muted" style="margin-top:10px;font-size:12.5px;line-height:1.5">
            ✅ Use this coupon on your first order. Hurry up before it expires!
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <div class="toast" id="toast">Copied ✅</div>

  <script>
    (function(){
      const toast = document.getElementById('toast');

      function showToast(msg){
        toast.textContent = msg || "Copied ✅";
        toast.classList.add('show');
        setTimeout(() => toast.classList.remove('show'), 1600);
      }

      async function copyText(txt){
        try{
          await navigator.clipboard.writeText(txt);
          return true;
        }catch(e){
          const ta = document.createElement('textarea');
          ta.value = txt;
          document.body.appendChild(ta);
          ta.select();
          document.execCommand('copy');
          document.body.removeChild(ta);
          return true;
        }
      }

      document.querySelectorAll('[data-copy]').forEach(btn => {
        btn.addEventListener('click', async () => {
          const id = btn.getAttribute('data-copy');
          const el = document.getElementById(id);
          const txt = (el ? el.textContent : '').trim();
          if(!txt) return;
          await copyText(txt);
          showToast("Coupon copied ✅");
        });
      });

      function fmt(sec){
        sec = Math.max(0, sec|0);
        const h = String(Math.floor(sec/3600)).padStart(2,'0');
        const m = String(Math.floor((sec%3600)/60)).padStart(2,'0');
        const s = String(sec%60).padStart(2,'0');
        return `${h}:${m}:${s}`;
      }

      document.querySelectorAll('.coupon[data-special="1"][data-remain]').forEach(card => {
        let remain = parseInt(card.getAttribute('data-remain') || '0', 10);
        const out = card.querySelector('[data-countdown]');
        if(!out) return;

        out.textContent = fmt(remain);

        const t = setInterval(() => {
          remain--;
          if(remain <= 0){
            out.textContent = "00:00:00";
            clearInterval(t);
          }else{
            out.textContent = fmt(remain);
          }
        }, 1000);
      });

      const modal = document.getElementById('specialModal');
      if(modal){
        const uid = <?= (int)$uid ?>;
        const key = "special_coupon_popup_seen_uid_" + uid;

        if(!localStorage.getItem(key)){
          modal.classList.add('show');
          localStorage.setItem(key, "1");
        }

        const closeBtn = document.getElementById('closeModal');
        const laterBtn = document.getElementById('laterBtn');

        function closeModal(){ modal.classList.remove('show'); }

        closeBtn && closeBtn.addEventListener('click', closeModal);
        laterBtn && laterBtn.addEventListener('click', closeModal);

        modal.addEventListener('click', (e) => {
          if(e.target === modal) closeModal();
        });

        let remain = parseInt(modal.getAttribute('data-remain') || '0', 10);
        const out = modal.querySelector('[data-popup-countdown]');

        if(out){
          out.textContent = fmt(remain);

          const t = setInterval(() => {
            remain--;
            if(remain <= 0){
              out.textContent = "00:00:00";
              clearInterval(t);
              showToast("First login coupon expired");
            }else{
              out.textContent = fmt(remain);
            }
          }, 1000);
        }
      }
    })();
  </script>
  
</body>
</html>