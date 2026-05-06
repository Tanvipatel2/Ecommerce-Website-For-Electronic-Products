<?php
// user/order_track.php  ✅ Fully animated, realistic 4-day tracking timeline (like popular e-commerce sites)
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$uid = (int)($_SESSION['uid'] ?? $_SESSION['user_id'] ?? 0);
$order_id = (int)($_GET['order_id'] ?? 0);
if ($order_id <= 0) { echo "Invalid order"; exit; }

// ✅ Order
$st = $conn->prepare("SELECT * FROM orders WHERE id=? AND user_id=? LIMIT 1");
$st->bind_param("ii", $order_id, $uid);
$st->execute();
$o = $st->get_result()->fetch_assoc();
$st->close();
if (!$o) { echo "Order not found"; exit; }

// ✅ Delivery events (optional real events)
$events = [];
$ev = $conn->prepare("SELECT status, note, created_at FROM order_delivery_events WHERE order_id=? ORDER BY id ASC");
$ev->bind_param("i", $order_id);
$ev->execute();
$events = $ev->get_result()->fetch_all(MYSQLI_ASSOC);
$ev->close();

// ✅ Product preview
$items = [];
$itemErr = "";
$qi = $conn->prepare("
  SELECT 
    oi.id AS order_item_id,
    oi.product_id,
    oi.qty,
    oi.price,
    p.name AS pname,
    p.brand AS pbrand,
    p.image_path AS pimage
  FROM order_items oi
  JOIN products p ON p.id = oi.product_id
  WHERE oi.order_id=?
  ORDER BY oi.id ASC
");
if ($qi) {
  $qi->bind_param("i", $order_id);
  $qi->execute();
  $items = $qi->get_result()->fetch_all(MYSQLI_ASSOC);
  $qi->close();
} else {
  $itemErr = "Items preview not available.";
}

// --------------------------------------------
// Helpers
// --------------------------------------------
function dt_safe($s){
  try { return new DateTime($s); } catch(Exception $e){ return new DateTime(); }
}
function fmtDateTime($d){
  if(!$d) return '';
  return $d->format("d M Y, h:i A");
}
function fmtDate($d){
  if(!$d) return '';
  return $d->format("d M Y");
}
function pick($arr, $keys, $fallback=''){
  foreach($keys as $k){
    if(isset($arr[$k]) && trim((string)$arr[$k]) !== '') return (string)$arr[$k];
  }
  return $fallback;
}
function product_img_url($raw){
  $raw = trim((string)$raw);
  if ($raw === '') return '';
  if (preg_match('~^https?://~i', $raw)) return $raw;
  if (strpos($raw, '/') === 0) return $raw;
  if (strpos($raw, 'public/uploads/products/') === 0) return "/demo_u1/sdp-electroshop/" . $raw;
  if (strpos($raw, 'uploads/products/') === 0) return "/demo_u1/sdp-electroshop/public/" . $raw;
  return "/demo_u1/sdp-electroshop/public/uploads/products/" . ltrim($raw, '/');
}

// base dates
$created = !empty($o['created_at']) ? dt_safe($o['created_at']) : new DateTime();
$eta     = (clone $created)->modify("+4 days");
$now     = new DateTime();

// courier + tracking
$courierName = pick($o, ['courier_name','shipping_provider','courier','carrier'], 'ElectroCart Logistics');
$trackingNo  = pick($o, ['tracking_no','tracking_number','awb','waybill','consignment_no'], '');
$trackingUrl = pick($o, ['tracking_url','tracking_link'], '');

if ($trackingNo === '') {
  $seed = preg_replace('/[^A-Z0-9]/i', '', (string)($o['order_no'] ?? 'ORD'));
  $seed = strtoupper(substr($seed, -8));
  $trackingNo = "EC" . str_pad((string)$order_id, 6, "0", STR_PAD_LEFT) . $seed;
}

// --------------------------------------------
// ✅ Cancel logic (ONLY before packed)
// --------------------------------------------
$cancelRow = null;
$cancelStatus = '';
try {
  $cs = $conn->prepare("SELECT id,status,reason,requested_at,admin_note FROM cancel_requests WHERE order_id=? AND user_id=? LIMIT 1");
  $cs->bind_param("ii", $order_id, $uid);
  $cs->execute();
  $cancelRow = $cs->get_result()->fetch_assoc();
  $cs->close();
  $cancelStatus = $cancelRow ? strtolower((string)($cancelRow['status'] ?? '')) : '';
} catch(Throwable $ex) { /* ignore if table missing */ }

$ost = strtolower(trim((string)($o['status'] ?? '')));
$canCancel = in_array($ost, ['pending','paid'], true) && $ost !== 'cancelled';

// --------------------------------------------
// Timeline (events if exist, else auto flow)
// 4-day realistic flow
// --------------------------------------------
$flow = [
  ["key"=>"processing","title"=>"Order Confirmed","note"=>"We’ve received your order and started processing it.","icon"=>"receipt","when"=>(clone $created)->modify("+0 hours")],
  ["key"=>"packed","title"=>"Packed","note"=>"Items are packed and ready to leave our warehouse.","icon"=>"box","when"=>(clone $created)->modify("+1 day")],
  ["key"=>"shipped","title"=>"Shipped","note"=>"Handed over to courier partner for transit.","icon"=>"truck","when"=>(clone $created)->modify("+2 days")],
  ["key"=>"out_for_delivery","title"=>"Out for Delivery","note"=>"Courier is on the way to your address.","icon"=>"pin","when"=>(clone $created)->modify("+3 days")],
  ["key"=>"delivered","title"=>"Delivered","note"=>"Package delivered successfully.","icon"=>"check","when"=>(clone $created)->modify("+4 days")],
];

$statusMap = [
  "processing"=>"processing",
  "order confirmed"=>"processing",
  "confirmed"=>"processing",
  "packed"=>"packed",
  "shipped"=>"shipped",
  "in transit"=>"shipped",
  "out_for_delivery"=>"out_for_delivery",
  "out for delivery"=>"out_for_delivery",
  "delivered"=>"delivered",
];

$timeline = [];
if (!empty($events)) {
  foreach($events as $x){
    $k = strtolower(trim((string)($x['status'] ?? '')));
    $k = $statusMap[$k] ?? $k;

    $found = null;
    foreach($flow as $f){ if($f['key']===$k){ $found=$f; break; } }

    $timeline[] = [
      "key"=>$k,
      "title"=>$found ? $found["title"] : ucfirst(str_replace("_"," ",$k)),
      "note"=>($x["note"] ?? '') !== '' ? $x["note"] : ($found["note"] ?? ''),
      "icon"=>$found["icon"] ?? "dot",
      "when"=>!empty($x["created_at"]) ? dt_safe($x["created_at"]) : null,
      "is_event"=>true,
    ];
  }

  // Fill remaining steps with schedule
  $have = [];
  foreach($timeline as $t){ $have[$t["key"]] = true; }
  foreach($flow as $f){
    if (!isset($have[$f["key"]])) {
      $timeline[] = ["key"=>$f["key"],"title"=>$f["title"],"note"=>$f["note"],"icon"=>$f["icon"],"when"=>$f["when"],"is_event"=>false];
    }
  }

  usort($timeline, function($a,$b) use ($flow){
    $pos = [];
    foreach($flow as $i=>$f){ $pos[$f["key"]] = $i; }
    return ($pos[$a["key"]] ?? 999) <=> ($pos[$b["key"]] ?? 999);
  });
} else {
  foreach($flow as $f){ $timeline[] = $f + ["is_event"=>false]; }
}

$activeIndex = 0;
for($i=0;$i<count($timeline);$i++){
  $w = $timeline[$i]["when"];
  if($w instanceof DateTime && $now >= $w) $activeIndex = $i;
}
$stepsCount = count($timeline);
$progress = ($stepsCount <= 1) ? 0 : ($activeIndex / ($stepsCount - 1)) * 100;
$truckPos = max(3, min(97, $progress));

$niceStatus = strtoupper((string)($o['status'] ?? ''));
$total = (float)($o['total'] ?? 0);

// ✅ Show messages from redirect
$cancelOk  = trim((string)($_GET['msg'] ?? ''));
$cancelErr = trim((string)($_GET['err'] ?? ''));

// next step + countdown
$nextIndex = min($activeIndex + 1, $stepsCount - 1);
$nextWhen  = $timeline[$nextIndex]["when"] ?? null;
$nextTitle = $timeline[$nextIndex]["title"] ?? '';
$createdTs = $created->getTimestamp();
$etaTs     = $eta->getTimestamp();
$nowTs     = $now->getTimestamp();
$nextTs    = ($nextWhen instanceof DateTime) ? $nextWhen->getTimestamp() : $etaTs;

// delivered?
$isDelivered = ($activeIndex >= $stepsCount - 1) || (strtolower((string)$o['status']) === 'delivered');
$isCancelled = (strtolower((string)$o['status']) === 'cancelled') || (strtolower((string)$o['status']) === 'canceled');
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Track Order • ElectroCart</title>
<style>
/* ✅ LIGHT BACKGROUND ONLY (structure unchanged) */
:root{
  --bg0:#f4f7fb; --bg1:#ffffff;
  --card: #ffffff;
  --line: #dfe6f1;
  --text: #1f2937;
  --muted: #6b7280;

  --a1:#60a5fa; --a2:#6366f1;
  --ok:#16a34a; --bad:#dc2626; --warn:#f59e0b;
  --r:24px;
}
*{box-sizing:border-box}
body{
  margin:0;min-height:100vh;
  font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;
  color:var(--text);
  background: linear-gradient(180deg, var(--bg0), var(--bg1));
}
.wrap{max-width:1180px;margin:0 auto;padding:26px 16px 42px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px}
.crumbs{font-size:13px;color:var(--muted)}
.crumbs a{color:var(--muted);text-decoration:none}
.crumbs a:hover{color:var(--text)}
.pill{
  border:1px solid var(--line);
  background:#f1f5f9;
  padding:8px 12px;border-radius:999px;
  font-weight:900;font-size:12px;letter-spacing:.3px;white-space:nowrap;
  color:var(--text);
}
.pill.ok{border-color:#bbf7d0;background:#dcfce7}
.pill.bad{border-color:#fecaca;background:#fee2e2}
.hero{
  border:1px solid var(--line);
  border-radius:var(--r);
  background:#ffffff;
  box-shadow: 0 12px 30px rgba(0,0,0,.06);
  overflow:hidden;
}
.heroTop{padding:16px;display:flex;gap:14px;justify-content:space-between;align-items:flex-start}
.title{display:flex;gap:12px;align-items:flex-start}
.badgeIcon{
  width:46px;height:46px;border-radius:16px;
  display:grid;place-items:center;
  border:1px solid rgba(99,102,241,.25);
  background: rgba(99,102,241,.10);
  animation: pop .6s ease-out both;
}
@keyframes pop{from{transform:scale(.85);opacity:.6}to{transform:scale(1);opacity:1}}
.hero h1{margin:0;font-size:22px;letter-spacing:.2px}
.hero p{margin:6px 0 0;color:var(--muted);line-height:1.5}
.meta{display:flex;flex-wrap:wrap;gap:10px;margin-top:10px;color:var(--muted);font-size:13px}
.meta code{
  border:1px solid var(--line);
  background:#f8fafc;
  padding:2px 6px;border-radius:10px;color:var(--text)
}
.heroBottom{padding:14px 16px 16px;border-top:1px solid var(--line);background:#f8fafc}
.barWrap{
  height:10px;border-radius:999px;background:#e5e7eb;
  border:1px solid #d1d5db;
  overflow:hidden;position:relative
}
.bar{
  height:100%; width:0%;
  background: linear-gradient(90deg, var(--a1), var(--a2));
  border-radius:999px;
  animation: loadbar 1.2s ease-out forwards
}
@keyframes loadbar{from{width:0%}to{width:var(--p)}}
.barGlow{
  position:absolute; inset:-40px -40px -40px -40px;
  background: radial-gradient(circle at 30% 50%, rgba(96,165,250,.18), transparent 55%);
  filter: blur(18px);
  pointer-events:none;
  animation: glowMove 2.6s ease-in-out infinite alternate
}
@keyframes glowMove{from{transform:translateX(-8px);opacity:.7}to{transform:translateX(10px);opacity:1}}
.smallHint{margin-top:10px;color:var(--muted);font-size:13px}
.grid{display:grid;grid-template-columns: 1.45fr .85fr;gap:16px;margin-top:16px}
@media (max-width: 1000px){.grid{grid-template-columns:1fr}}
.card{border:1px solid var(--line);border-radius:var(--r);background: var(--card);box-shadow: 0 10px 30px rgba(0,0,0,.05);overflow:hidden}
.cardHead{padding:14px 14px;border-bottom:1px solid var(--line);background:#f8fafc;display:flex;align-items:center;justify-content:space-between;gap:10px}
.cardHead b{font-size:14px;letter-spacing:.2px}
.cardBody{padding:14px}
.btns{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
.btn{display:inline-flex;align-items:center;gap:10px;text-decoration:none;font-weight:1000;padding:12px 14px;border-radius:16px;border:1px solid var(--line)}
.btnPrimary{color:#ffffff;background: linear-gradient(90deg, var(--a1), var(--a2));border:0}
.btnPrimary:hover{filter:brightness(1.02)}
.btnGhost{background:#f8fafc;color: var(--text);border:1px solid var(--line)}
.btnGhost:hover{background:#f1f5f9}
.msg{margin-top:12px;border:1px solid var(--line);background:#f8fafc;padding:10px 12px;border-radius:16px;font-size:13px;color:var(--text)}
.msg.ok{border-color:#bbf7d0;background:#dcfce7}
.msg.err{border-color:#fecaca;background:#fee2e2}
.msg.warn{border-color:#fde68a;background:#fffbeb}
.inp{width:100%;padding:10px 12px;border-radius:14px;border:1px solid var(--line);background:#ffffff;color:var(--text)}
.btnDanger{background:#fee2e2;border-color:#fecaca;color:#7f1d1d}
.btnDanger:hover{filter:brightness(1.02)}

/* ------------------------------------
   ✅ Realistic animated tracker UI (same layout)
------------------------------------ */
.trackerWrap{
  margin-top:14px;
  border:1px solid var(--line);
  background:#ffffff;
  border-radius:20px;
  padding:14px;
  overflow:hidden;
}
.route{
  position:relative;
  height:86px;
  border-radius:18px;
  border:1px solid var(--line);
  background: linear-gradient(180deg, #f8fafc, #ffffff);
  overflow:hidden;
}
.route:before{
  content:"";
  position:absolute; left:18px; right:18px; top:50%;
  height:10px; transform:translateY(-50%);
  border-radius:999px;
  background:#e5e7eb;
  border:1px solid #d1d5db;
}
.route .doneLine{
  position:absolute; left:18px; top:50%;
  height:10px; transform:translateY(-50%);
  width:0%;
  border-radius:999px;
  background: linear-gradient(90deg, var(--a1), var(--a2));
  filter:saturate(1.1);
  box-shadow: 0 10px 30px rgba(96,165,250,.18);
}
.route .spark{
  position:absolute; inset:-60px -60px -60px -60px;
  background: radial-gradient(circle at 30% 50%, rgba(96,165,250,.18), transparent 55%);
  filter: blur(18px);
  pointer-events:none;
  animation: sparkMove 3.2s ease-in-out infinite alternate;
}
@keyframes sparkMove{from{transform:translateX(-10px)}to{transform:translateX(14px)}}

.pinRow{
  position:absolute; left:18px; right:18px; top:50%;
  transform:translateY(-50%);
  display:flex; justify-content:space-between; align-items:center;
  pointer-events:none;
}
.pin{
  width:14px;height:14px;border-radius:50%;
  border:2px solid #cbd5e1;
  background:#ffffff;
  box-shadow: 0 0 0 0 rgba(96,165,250,0);
}
.pin.done{
  border-color: rgba(96,165,250,.85);
  background: rgba(96,165,250,.16);
}
.pin.current{
  border-color: rgba(99,102,241,.85);
  background: rgba(99,102,241,.16);
  animation: pulse 1.3s ease-in-out infinite;
}
@keyframes pulse{
  0%{box-shadow:0 0 0 0 rgba(99,102,241,.30)}
  70%{box-shadow:0 0 0 12px rgba(99,102,241,0)}
  100%{box-shadow:0 0 0 0 rgba(99,102,241,0)}
}

.truck{
  position:absolute;
  left: calc(var(--truck, 0%) * 1);
  top: 50%;
  transform: translate(-50%, -60%);
  width: 44px; height: 44px;
  display:grid; place-items:center;
  border-radius:16px;
  border:1px solid var(--line);
  background:#ffffff;
  box-shadow: 0 18px 40px rgba(0,0,0,.10);
  transition: left 1.2s cubic-bezier(.2,.9,.2,1);
}
.truck:after{
  content:"";
  position:absolute; left:-70px; right:0; top:50%;
  height:2px; transform:translateY(-50%);
  background: linear-gradient(90deg, rgba(96,165,250,0), rgba(96,165,250,.25), rgba(99,102,241,0));
  opacity:.7;
}
.wheels{
  position:absolute; bottom:-6px; left:50%;
  transform: translateX(-50%);
  display:flex; gap:12px;
}
.wheel{
  width:10px;height:10px;border-radius:50%;
  background:#111827;
  opacity:.25;
  animation: spin 0.9s linear infinite;
}
@keyframes spin{to{transform:rotate(360deg)}}

.nextBox{
  margin-top:12px;
  display:flex; gap:10px; flex-wrap:wrap; align-items:center; justify-content:space-between;
}
.kpi{
  display:flex; gap:10px; flex-wrap:wrap;
}
.kpi .chip{
  border:1px solid var(--line);
  background:#f8fafc;
  padding:10px 12px;
  border-radius:16px;
  font-size:13px;
  color:var(--text);
}
.kpi .chip b{color:var(--text)}
.kpi .chip small{color:var(--muted);display:block;margin-top:4px;font-size:12px}
.countdown{
  border:1px solid var(--line);
  background:#f8fafc;
  padding:10px 12px;
  border-radius:16px;
  font-size:13px;
  color:var(--text);
}
.countdown b{color:var(--text)}
.countdown .t{font-variant-numeric: tabular-nums; letter-spacing:.2px}

/* Stepper */
.stepper{margin-top:14px; display:grid; gap:10px}
.step{
  position:relative;
  display:grid; grid-template-columns: 44px 1fr;
  gap:12px;
  padding:12px;
  border-radius:18px;
  border:1px solid var(--line);
  background:#ffffff;
  overflow:hidden;
  transform: translateY(4px);
  opacity:0;
  animation: stepIn .55s ease-out forwards;
}
.step:nth-child(1){animation-delay:.06s}
.step:nth-child(2){animation-delay:.12s}
.step:nth-child(3){animation-delay:.18s}
.step:nth-child(4){animation-delay:.24s}
.step:nth-child(5){animation-delay:.30s}
@keyframes stepIn{to{transform:translateY(0);opacity:1}}

.sicon{
  width:44px;height:44px;border-radius:16px;
  display:grid;place-items:center;
  border:1px solid var(--line);
  background:#f8fafc;
}
.step.done .sicon{
  border-color:#bbf7d0;
  background:#dcfce7;
}
.step.current .sicon{
  border-color:#c7d2fe;
  background:#eef2ff;
  box-shadow: 0 0 0 0 rgba(99,102,241,0);
  animation: glowPulse 1.6s ease-in-out infinite;
}
@keyframes glowPulse{
  0%{box-shadow:0 0 0 0 rgba(99,102,241,.20)}
  70%{box-shadow:0 0 0 14px rgba(99,102,241,0)}
  100%{box-shadow:0 0 0 0 rgba(99,102,241,0)}
}
.step .stitle{display:flex;align-items:center;justify-content:space-between;gap:10px}
.step .stitle b{font-size:14px;letter-spacing:.2px}
.step .stitle .tag{
  font-size:12px;font-weight:900;
  padding:6px 10px;border-radius:999px;
  border:1px solid var(--line);
  background:#f1f5f9;
  color:var(--text);
  white-space:nowrap;
}
.step.done .stitle .tag{border-color:#bbf7d0;background:#dcfce7}
.step.current .stitle .tag{border-color:#c7d2fe;background:#eef2ff}
.step .snote{margin-top:6px;color:var(--muted);font-size:13px;line-height:1.45}
.step .smeta{margin-top:8px;color:var(--muted);font-size:12px}
.step .shine{
  content:"";
  position:absolute; inset:-60px -60px -60px -60px;
  background: radial-gradient(circle at 20% 30%, rgba(96,165,250,.18), transparent 55%);
  filter: blur(18px);
  opacity:0;
  pointer-events:none;
  transition: opacity .2s ease;
}
.step.current .shine{opacity:.9}
.step.upcoming{opacity:.92}
.step.upcoming .sicon{opacity:.75}
.step.upcoming .stitle b{opacity:.92}

/* Product list */
.pList{margin-top:12px; display:grid; gap:10px}
.pItem{
  display:grid; grid-template-columns: 56px 1fr;
  gap:12px;
  padding:10px;
  border-radius:18px;
  border:1px solid var(--line);
  background:#ffffff;
}
.pImg{
  width:56px;height:56px;border-radius:14px; overflow:hidden;
  border:1px solid var(--line);
  background:#f8fafc;
}
.pImg img{width:100%;height:100%;object-fit:cover;display:block}
.pName{font-weight:900;font-size:13px;color:var(--text)}
.pMeta{margin-top:4px;color:var(--muted);font-size:12px;line-height:1.4}
.sep{height:1px;background:var(--line);margin:12px 0}

/* Confetti (kept same) */
.confetti{position:fixed; inset:0; pointer-events:none; display:none;}
.confetti.show{display:block}
.confetti span{
  position:absolute;
  width:8px;height:12px;border-radius:2px;
  background: rgba(96,165,250,.85);
  opacity:.85;
  animation: fall 2.4s linear infinite;
}
.confetti span:nth-child(2n){background: rgba(99,102,241,.85)}
.confetti span:nth-child(3n){background: rgba(22,163,74,.85)}
@keyframes fall{
  from{transform:translateY(-12vh) rotate(0deg); opacity:0}
  10%{opacity:.95}
  to{transform:translateY(110vh) rotate(360deg); opacity:0}
}
</style>
</head>
<body>

<div class="confetti" id="confetti">
  <?php for($i=0;$i<22;$i++): ?>
    <span style="left:<?= (int)rand(0,100) ?>%; top:<?= (int)rand(-40,0) ?>%; animation-delay:<?= (int)rand(0,1200) ?>ms; animation-duration:<?= (int)rand(1800,3000) ?>ms;"></span>
  <?php endfor; ?>
</div>

<div class="wrap">
  <div class="topbar">
    <div class="crumbs">
      <a href="/demo_u1/sdp-electroshop/user/dashbord.php">Dashboard</a> <span>›</span>
      <a href="/demo_u1/sdp-electroshop/user/orders.php">My Orders</a> <span>›</span>
      <span>Tracking</span>
    </div>

    <?php if ($isCancelled): ?>
      <span class="pill bad">STATUS: CANCELLED</span>
    <?php elseif ($isDelivered): ?>
      <span class="pill ok">STATUS: DELIVERED</span>
    <?php else: ?>
      <span class="pill">STATUS: <?= e($niceStatus) ?></span>
    <?php endif; ?>
  </div>

  <div class="hero">
    <div class="heroTop">
      <div class="title">
        <div class="badgeIcon" aria-hidden="true">
          <svg width="24" height="24" viewBox="0 0 24 24" fill="none">
            <path d="M4 7h12v10H4V7Z" stroke="rgba(96,165,250,.95)" stroke-width="2.2" stroke-linejoin="round"/>
            <path d="M16 10h3l1 2v5h-4v-7Z" stroke="rgba(99,102,241,.95)" stroke-width="2.2" stroke-linejoin="round"/>
            <path d="M7.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" stroke="rgba(17,24,39,.60)" stroke-width="2"/>
            <path d="M17.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" stroke="rgba(17,24,39,.60)" stroke-width="2"/>
          </svg>
        </div>
        <div>
          <h1>Order Tracking</h1>
          <p>
            Realistic 4-day delivery flow: Confirmed → Packed → Shipped → Out for Delivery → Delivered.
          </p>
          <div class="meta">
            Order No: <code><?= e($o['order_no'] ?? '') ?></code>
            • Placed: <code><?= e(fmtDateTime($created)) ?></code>
            • ETA: <code><?= e(fmtDate($eta)) ?></code>
          </div>
        </div>
      </div>

      <span class="pill">Progress: <?= (int)round($progress) ?>%</span>
    </div>

    <div class="heroBottom">
      <div class="barWrap" style="--p: <?= (float)$progress ?>%;">
        <div class="bar"></div>
        <div class="barGlow"></div>
      </div>
      <div class="smallHint">
        <?php if ($isCancelled): ?>
          This order is cancelled.
        <?php elseif (empty($events)): ?>
          Auto-tracking is shown based on your order date (4-day timeline).
        <?php else: ?>
          Live events are shown (remaining steps follow the 4-day schedule).
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="grid">
    <!-- LEFT -->
    <div class="card">
      <div class="cardHead">
        <b>Tracking details</b>
        <span class="pill">Courier: <?= e($courierName) ?></span>
      </div>

      <div class="cardBody">

        <!-- ✅ Cancel section -->
        <div class="card" style="margin-bottom:14px;">
          <div class="cardHead">
            <b>Cancel order</b>
            <span class="pill">Only before packed</span>
          </div>
          <div class="cardBody">
            <?php if ($cancelOk): ?><div class="msg ok"><b>Done:</b> <?= e($cancelOk) ?></div><?php endif; ?>
            <?php if ($cancelErr): ?><div class="msg err"><b>Error:</b> <?= e($cancelErr) ?></div><?php endif; ?>

            <?php if ($cancelRow): ?>
              <?php $cs = strtolower((string)($cancelRow['status'] ?? 'pending')); ?>
              <div class="msg warn">
                <b>Cancel request:</b> <?= strtoupper(e($cs)) ?>
                <?php if (!empty($cancelRow['requested_at'])): ?>
                  • Requested: <?= e($cancelRow['requested_at']) ?>
                <?php endif; ?>
              </div>
              <?php if (!empty($cancelRow['admin_note'])): ?>
                <div class="msg"><?= e($cancelRow['admin_note']) ?></div>
              <?php endif; ?>
            <?php elseif (!$canCancel || $isCancelled || $isDelivered): ?>
              <div class="msg warn">
                Cancellation is not available now (already packed/shipped/delivered or cancelled).
              </div>
            <?php else: ?>
              <form method="post" action="/demo_u1/sdp-electroshop/user/cancel_request.php" style="display:grid;gap:10px;margin:0;">
                <input type="hidden" name="order_id" value="<?= (int)$order_id ?>">
                <input class="inp" name="reason" required placeholder="Reason to cancel (required)">
                <button class="btn btnDanger" type="submit">Cancel Order</button>
              </form>
              <div class="smallHint" style="margin-top:10px;">
                Admin will approve/reject your request. If approved, status becomes <b>CANCELLED</b>.
              </div>
            <?php endif; ?>
          </div>
        </div>

        <!-- ✅ Realistic animated route -->
        <div class="trackerWrap">
          <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin-bottom:10px;">
            <div class="pill" style="font-size:12px;">
              Tracking No: <b><?= e($trackingNo) ?></b>
            </div>
            <?php if ($trackingUrl): ?>
              <a class="btn btnGhost" style="padding:10px 12px;border-radius:14px" target="_blank" rel="noopener" href="<?= e($trackingUrl) ?>">Open carrier site</a>
            <?php endif; ?>
          </div>

          <div class="route" id="route" style="--truck: <?= (float)$truckPos ?>%;">
            <div class="doneLine" id="doneLine" style="width: <?= (float)$progress ?>%;"></div>
            <div class="spark"></div>

            <div class="pinRow" aria-hidden="true">
              <?php for($i=0;$i<$stepsCount;$i++):
                $cls = ($i < $activeIndex) ? 'done' : (($i === $activeIndex) ? 'current' : '');
              ?>
                <div class="pin <?= e($cls) ?>"></div>
              <?php endfor; ?>
            </div>

            <div class="truck" title="Courier is moving" aria-hidden="true">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                <path d="M3 7h12v10H3V7Z" stroke="rgba(17,24,39,.85)" stroke-width="2"/>
                <path d="M15 10h3l2 2v5h-5v-7Z" stroke="rgba(17,24,39,.85)" stroke-width="2" stroke-linejoin="round"/>
                <path d="M7.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" stroke="rgba(17,24,39,.85)" stroke-width="2"/>
                <path d="M17.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" stroke="rgba(17,24,39,.85)" stroke-width="2"/>
              </svg>
              <div class="wheels"><div class="wheel"></div><div class="wheel"></div></div>
            </div>
          </div>

          <div class="nextBox">
            <div class="kpi">
              <div class="chip">
                <b id="nowText">Now</b>
                <small id="nowTime"></small>
              </div>
              <div class="chip">
                <b><?= e($isDelivered ? "Delivered" : "Next: " . $nextTitle) ?></b>
                <small><?= e($isDelivered ? "Thanks for shopping with us." : ("Expected by " . (($nextWhen instanceof DateTime) ? fmtDateTime($nextWhen) : fmtDateTime($eta)))) ?></small>
              </div>
              <div class="chip">
                <b>ETA</b>
                <small><?= e(fmtDateTime($eta)) ?></small>
              </div>
            </div>

            <div class="countdown">
              <div><b><?= e($isDelivered ? "Delivered" : "Next update in") ?>:</b></div>
              <div class="t" id="countdown">--:--:--</div>
            </div>
          </div>

          <div class="sep"></div>

          <!-- ✅ Stepper timeline -->
          <div class="stepper">
            <?php foreach($timeline as $i=>$t):
              $state = ($i < $activeIndex) ? 'done' : (($i === $activeIndex) ? 'current' : 'upcoming');
              $tag = ($state === 'done') ? 'Done' : (($state === 'current') ? 'In progress' : 'Upcoming');
              $whenTxt = ($t['when'] instanceof DateTime) ? fmtDateTime($t['when']) : '';
              $isEvent = !empty($t['is_event']);
            ?>
              <div class="step <?= e($state) ?>">
                <div class="shine"></div>
                <div class="sicon" aria-hidden="true">
                  <?php if ($t['icon'] === 'receipt'): ?>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                      <path d="M6 3h12v18l-2-1-2 1-2-1-2 1-2-1-2 1V3Z" stroke="rgba(17,24,39,.85)" stroke-width="2" stroke-linejoin="round"/>
                      <path d="M9 7h6M9 11h6M9 15h5" stroke="rgba(17,24,39,.55)" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                  <?php elseif ($t['icon'] === 'box'): ?>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                      <path d="M21 8.5 12 3 3 8.5 12 14l9-5.5Z" stroke="rgba(17,24,39,.85)" stroke-width="2" stroke-linejoin="round"/>
                      <path d="M3 8.5V16l9 5 9-5V8.5" stroke="rgba(17,24,39,.75)" stroke-width="2" stroke-linejoin="round"/>
                      <path d="M12 14v7" stroke="rgba(17,24,39,.55)" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                  <?php elseif ($t['icon'] === 'truck'): ?>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                      <path d="M3 7h12v10H3V7Z" stroke="rgba(17,24,39,.85)" stroke-width="2"/>
                      <path d="M15 10h3l2 2v5h-5v-7Z" stroke="rgba(17,24,39,.85)" stroke-width="2" stroke-linejoin="round"/>
                      <path d="M7.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" stroke="rgba(17,24,39,.85)" stroke-width="2"/>
                      <path d="M17.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" stroke="rgba(17,24,39,.85)" stroke-width="2"/>
                    </svg>
                  <?php elseif ($t['icon'] === 'pin'): ?>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                      <path d="M12 21s7-4.5 7-11a7 7 0 1 0-14 0c0 6.5 7 11 7 11Z" stroke="rgba(17,24,39,.85)" stroke-width="2.2" stroke-linejoin="round"/>
                      <path d="M12 10.5a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z" stroke="rgba(17,24,39,.55)" stroke-width="2.2"/>
                    </svg>
                  <?php else: ?>
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
                      <path d="M20 6 9 17l-5-5" stroke="rgba(17,24,39,.85)" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                  <?php endif; ?>
                </div>

                <div>
                  <div class="stitle">
                    <b><?= e($t['title']) ?></b>
                    <span class="tag"><?= e($tag) ?><?= $isEvent ? " • Live" : "" ?></span>
                  </div>
                  <div class="snote"><?= e($t['note'] ?? '') ?></div>
                  <div class="smeta">
                    <?= $whenTxt ? ("Expected/Time: <b>" . e($whenTxt) . "</b>") : "" ?>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

      </div>
    </div>

    <!-- RIGHT -->
    <div class="card">
      <div class="cardHead">
        <b>Order summary</b>
        <span class="pill">Order ID: <?= (int)$order_id ?></span>
      </div>
      <div class="cardBody">
        <div style="display:grid;gap:10px">
          <div class="pill">Order No: <?= e($o['order_no'] ?? '') ?></div>
          <div class="pill">Status: <?= e(strtoupper((string)($o['status'] ?? ''))) ?></div>
          <div class="pill">Total: ₹ <?= number_format($total, 2) ?></div>
        </div>

        <div class="sep"></div>

        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
          <div class="pill" style="font-size:12px;">Courier: <b><?= e($courierName) ?></b></div>
          <div class="pill" style="font-size:12px;">ETA: <b><?= e(fmtDate($eta)) ?></b></div>
        </div>

        <?php if ($itemErr): ?>
          <div class="msg warn"><?= e($itemErr) ?></div>
        <?php elseif (!empty($items)): ?>
          <div class="pList">
            <?php foreach($items as $it):
              $img = product_img_url($it['pimage'] ?? '');
            ?>
              <div class="pItem">
                <div class="pImg">
                  <?php if ($img): ?>
                    <img src="<?= e($img) ?>" alt="<?= e($it['pname'] ?? 'Product') ?>">
                  <?php else: ?>
                    <div style="width:100%;height:100%;display:grid;place-items:center;color:var(--muted);font-weight:900;font-size:11px">No image</div>
                  <?php endif; ?>
                </div>
                <div>
                  <div class="pName"><?= e($it['pname'] ?? '') ?></div>
                  <div class="pMeta">
                    Brand: <?= e($it['pbrand'] ?? '-') ?><br>
                    Qty: <b><?= (int)($it['qty'] ?? 1) ?></b> • Price: ₹ <?= number_format((float)($it['price'] ?? 0), 2) ?>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="msg warn">No items found.</div>
        <?php endif; ?>

        <div class="btns">
          <a class="btn btnPrimary" href="/demo_u1/sdp-electroshop/user/orders.php">Back to Orders</a>
          <a class="btn btnGhost" href="/demo_u1/sdp-electroshop/user/dashbord.php">Dashboard</a>
        </div>

        <div style="margin-top:12px;color:var(--muted);font-size:13px;line-height:1.55;">
          If delivery is delayed beyond <b><?= e(fmtDate($eta)) ?></b>, contact support and share Order No:
          <b><?= e($o['order_no'] ?? '') ?></b>.
        </div>
      </div>
    </div>
  </div>
</div>

<script>
(() => {
  // Server times (seconds)
  const createdTs = <?= (int)$createdTs ?> * 1000;
  const etaTs     = <?= (int)$etaTs ?> * 1000;
  const nextTs    = <?= (int)$nextTs ?> * 1000;
  const isDelivered = <?= $isDelivered ? 'true' : 'false' ?>;
  const isCancelled = <?= $isCancelled ? 'true' : 'false' ?>;

  // Live clock
  const nowTimeEl = document.getElementById('nowTime');
  const nowTextEl = document.getElementById('nowText');

  function pad(n){ return String(n).padStart(2,'0'); }
  function fmtClock(ms){
    const d = new Date(ms);
    return d.toLocaleString(undefined, { day:'2-digit', month:'short', year:'numeric', hour:'2-digit', minute:'2-digit' });
  }

  // Countdown
  const cd = document.getElementById('countdown');
  function tick(){
    const now = Date.now();
    if (nowTimeEl) nowTimeEl.textContent = fmtClock(now);

    if (isCancelled) {
      if (cd) cd.textContent = "—";
      return;
    }

    if (isDelivered) {
      if (cd) cd.textContent = "00:00:00";
      return;
    }

    const target = Math.max(now, nextTs);
    let diff = target - now;
    if (diff < 0) diff = 0;

    const h = Math.floor(diff / 3600000);
    const m = Math.floor((diff % 3600000) / 60000);
    const s = Math.floor((diff % 60000) / 1000);

    if (cd) cd.textContent = `${pad(h)}:${pad(m)}:${pad(s)}`;
  }
  tick();
  setInterval(tick, 1000);

  // Route animation refine: gently "bounce" truck if not delivered
  const route = document.getElementById('route');
  if (route && !isDelivered && !isCancelled) {
    let t = 0;
    setInterval(() => {
      t += 1;
      const base = parseFloat(getComputedStyle(route).getPropertyValue('--truck')) || 0;
      const wobble = Math.sin(t/6) * 0.35;
      route.style.setProperty('--truck', (base + wobble) + '%');
    }, 220);
  }

  // Confetti on delivered
  const confetti = document.getElementById('confetti');
  if (confetti && isDelivered && !isCancelled) {
    confetti.classList.add('show');
    setTimeout(() => confetti.classList.remove('show'), 4500);
  }
})();
</script>

</body>
</html>
