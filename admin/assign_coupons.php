<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// admin/assign_coupons.php
session_start();

// ====== AUTH GUARD ======
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
  header("Location: ../auth/login.php");
  exit;
}

require_once __DIR__ . "/../config/db.php";// must provide $conn (mysqli)

// ====== CSRF ======
if (empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ====== HELPERS ======
function e($str) { return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8'); }

$errors = [];
$success = "";

// ====== LOAD ACTIVE COUPONS ======
$coupons = [];
$cq = $conn->prepare("SELECT id, code, discount_type, discount_value, is_active FROM coupons WHERE is_active = 1 ORDER BY id DESC");
$cq->execute();
$cr = $cq->get_result();
while ($row = $cr->fetch_assoc()) $coupons[] = $row;
$cq->close();

// ====== USER SEARCH ======
$search = trim($_GET['search'] ?? '');
$users = [];

if ($search !== '') {
  // Search by email contains OR exact id match
  $like = "%" . $search . "%";
  $uid = ctype_digit($search) ? (int)$search : -1;

  // Adjust table/columns if needed
  $uq = $conn->prepare("
    SELECT id, email, name
    FROM users
    WHERE email LIKE ? OR id = ?
    ORDER BY id DESC
    LIMIT 20
  ");
  $uq->bind_param("si", $like, $uid);
  $uq->execute();
  $ur = $uq->get_result();
  while ($row = $ur->fetch_assoc()) $users[] = $row;
  $uq->close();
}

// ====== HANDLE ASSIGNMENT SUBMIT ======
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assign') {
  // CSRF check
  $posted_token = $_POST['csrf_token'] ?? '';
  if (!hash_equals($_SESSION['csrf_token'], $posted_token)) {
    $errors[] = "Security check failed (CSRF). Please refresh and try again.";
  }

  $user_id  = (int)($_POST['user_id'] ?? 0);
  $coupon_id = (int)($_POST['coupon_id'] ?? 0);
  $expiry_mode = $_POST['expiry_mode'] ?? 'days';
  $expiry_days = (int)($_POST['expiry_days'] ?? 7);
  $expiry_date = trim($_POST['expiry_date'] ?? ''); // YYYY-MM-DD

  // Basic checks
  if ($user_id <= 0) $errors[] = "Please select a valid user.";
  if ($coupon_id <= 0) $errors[] = "Please select a valid coupon.";

  // Expiry validation
  $expires_at = null;

  if ($expiry_mode === 'days') {
    if ($expiry_days < 1 || $expiry_days > 365) {
      $errors[] = "Expiry days must be between 1 and 365.";
    } else {
      // expires_at end-of-day for friendlier UX
      $expires_at = date('Y-m-d 23:59:59', strtotime("+$expiry_days days"));
    }
  } elseif ($expiry_mode === 'date') {
    // Must be valid YYYY-MM-DD and in future
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry_date)) {
      $errors[] = "Please choose a valid expiry date.";
    } else {
      $ts = strtotime($expiry_date . " 23:59:59");
      if ($ts === false) {
        $errors[] = "Invalid expiry date.";
      } elseif ($ts <= time()) {
        $errors[] = "Expiry date must be in the future.";
      } else {
        // optional: cap 1 year out
        if ($ts > strtotime("+365 days")) $errors[] = "Expiry date is too far. Max 365 days from today.";
        $expires_at = date('Y-m-d H:i:s', $ts);
      }
    }
  } else {
    $errors[] = "Invalid expiry mode.";
  }

  // Deeper validation (user exists, coupon exists active, no duplicate active assignment)
  if (empty($errors)) {
    // user exists?
    $ucheck = $conn->prepare("SELECT id, email, name FROM users WHERE id = ? LIMIT 1");
    $ucheck->bind_param("i", $user_id);
    $ucheck->execute();
    $urow = $ucheck->get_result()->fetch_assoc();
    $ucheck->close();
    if (!$urow) $errors[] = "User not found.";

    // coupon exists and active?
    $ccheck = $conn->prepare("SELECT id, code, is_active FROM coupons WHERE id = ? LIMIT 1");
    $ccheck->bind_param("i", $coupon_id);
    $ccheck->execute();
    $crow = $ccheck->get_result()->fetch_assoc();
    $ccheck->close();
    if (!$crow) {
      $errors[] = "Coupon not found.";
    } elseif ((int)$crow['is_active'] !== 1) {
      $errors[] = "Coupon is not active.";
    }

    // prevent duplicate active assignment (unused + not expired)
    if (empty($errors)) {
      $dup = $conn->prepare("
        SELECT id
        FROM user_coupons
        WHERE user_id = ?
          AND coupon_id = ?
          AND used_at IS NULL
          AND expires_at > NOW()
        LIMIT 1
      ");
      $dup->bind_param("ii", $user_id, $coupon_id);
      $dup->execute();
      $dupRow = $dup->get_result()->fetch_assoc();
      $dup->close();

      if ($dupRow) {
        $errors[] = "This user already has this coupon assigned and it is still active (unused & not expired).";
      }
    }
  }

  // Insert assignment
  if (empty($errors)) {
    $conn->begin_transaction();
    try {
      // assigned_at default NOW() if you have default; otherwise set explicitly
      $ins = $conn->prepare("
        INSERT INTO user_coupons (user_id, coupon_id, assigned_at, expires_at)
        VALUES (?, ?, NOW(), ?)
      ");
      $ins->bind_param("iis", $user_id, $coupon_id, $expires_at);
      $ins->execute();
      $ins->close();

      $conn->commit();
      $success = "Coupon assigned successfully to " . e($urow['email']) . " (expires: " . e($expires_at) . ").";
    } catch (Exception $ex) {
      $conn->rollback();
      $errors[] = "Database error while assigning coupon. " . e($ex->getMessage());
    }
  }
}

// ====== RECENT ASSIGNMENTS LIST ======
$recent = [];
$rq = $conn->prepare("
  SELECT uc.id, uc.user_id, u.email, u.name,
         uc.coupon_id, c.code,
         uc.assigned_at, uc.expires_at, uc.used_at
  FROM user_coupons uc
  JOIN users u ON u.id = uc.user_id
  JOIN coupons c ON c.id = uc.coupon_id
  ORDER BY uc.id DESC
  LIMIT 15
");
$rq->execute();
$rr = $rq->get_result();
while ($row = $rr->fetch_assoc()) $recent[] = $row;
$rq->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Admin • Assign Coupons</title>
  <style>
    :root{
      --bg:#0b0f17;
      --card: rgba(255,255,255,.06);
      --card2: rgba(255,255,255,.085);
      --text:#eaf0ff;
      --muted: rgba(234,240,255,.68);
      --line: rgba(255,255,255,.12);
      --accent:#79a8ff;
      --good:#45f0b0;
      --bad:#ff6b6b;
      --warn:#ffd36b;
      --shadow: 0 16px 60px rgba(0,0,0,.45);
      --r: 22px;
    }
    *{box-sizing:border-box}
    body{
      margin:0;
      font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, Arial;
      background:
        radial-gradient(900px 500px at 20% -10%, rgba(121,168,255,.22), transparent 60%),
        radial-gradient(700px 450px at 90% 0%, rgba(69,240,176,.14), transparent 55%),
        radial-gradient(900px 700px at 30% 110%, rgba(255,211,107,.10), transparent 60%),
        var(--bg);
      color:var(--text);
      min-height:100vh;
    }
    .wrap{max-width:1100px; margin:0 auto; padding:28px 18px 70px;}
    .top{
      display:flex; align-items:center; justify-content:space-between; gap:16px;
      margin-bottom:18px;
    }
    .title{
      display:flex; flex-direction:column; gap:6px;
      animation: pop .55s ease both;
    }
    .title h1{margin:0; font-size:22px; letter-spacing:.2px;}
    .title p{margin:0; color:var(--muted); font-size:13px;}
    .chip{
      padding:10px 12px;
      border:1px solid var(--line);
      border-radius:999px;
      background: rgba(255,255,255,.05);
      color: var(--muted);
      font-size:12px;
      display:flex; align-items:center; gap:8px;
      box-shadow: 0 10px 30px rgba(0,0,0,.25);
      animation: floatIn .65s ease both;
    }
    .grid{
      display:grid;
      grid-template-columns: 1.1fr .9fr;
      gap:14px;
      margin-top:14px;
    }
    @media (max-width: 980px){
      .grid{grid-template-columns:1fr}
    }
    .card{
      background: linear-gradient(180deg, var(--card), rgba(255,255,255,.03));
      border:1px solid var(--line);
      border-radius: var(--r);
      box-shadow: var(--shadow);
      overflow:hidden;
      animation: rise .6s ease both;
    }
    .card .hd{
      padding:16px 16px 12px;
      display:flex; justify-content:space-between; align-items:flex-end; gap:10px;
      border-bottom: 1px solid rgba(255,255,255,.08);
      background: rgba(255,255,255,.03);
    }
    .card .hd strong{font-size:14px;}
    .card .hd span{font-size:12px; color:var(--muted);}
    .card .bd{padding:16px;}

    .row{display:grid; grid-template-columns: 1fr 1fr; gap:12px;}
    @media (max-width: 560px){ .row{grid-template-columns:1fr} }

    label{display:block; font-size:12px; color:var(--muted); margin-bottom:7px;}
    input, select{
      width:100%;
      padding:12px 12px;
      border-radius: 14px;
      border:1px solid rgba(255,255,255,.14);
      background: rgba(0,0,0,.22);
      color: var(--text);
      outline:none;
      transition: transform .18s ease, border-color .18s ease, background .18s ease;
    }
    input:focus, select:focus{
      border-color: rgba(121,168,255,.65);
      background: rgba(0,0,0,.30);
      transform: translateY(-1px);
    }
    .btn{
      border:0;
      border-radius: 16px;
      padding:12px 14px;
      cursor:pointer;
      color:#07111f;
      background: linear-gradient(135deg, rgba(121,168,255,1), rgba(69,240,176,1));
      font-weight:700;
      letter-spacing:.2px;
      box-shadow: 0 18px 50px rgba(121,168,255,.18);
      transition: transform .15s ease, filter .15s ease;
    }
    .btn:hover{transform: translateY(-1px); filter: brightness(1.03);}
    .btn:active{transform: translateY(0px) scale(.99);}

    .mini{
      border-radius: 12px;
      padding:10px 12px;
      border:1px solid rgba(255,255,255,.12);
      background: rgba(255,255,255,.04);
      color: var(--text);
      cursor:pointer;
      transition: transform .15s ease;
      font-weight:600;
    }
    .mini:hover{transform: translateY(-1px);}

    .msg{
      border-radius: 16px;
      padding:12px 14px;
      border:1px solid rgba(255,255,255,.14);
      background: rgba(255,255,255,.05);
      margin-bottom:14px;
      animation: pop .45s ease both;
    }
    .msg.good{border-color: rgba(69,240,176,.35); background: rgba(69,240,176,.09);}
    .msg.bad{border-color: rgba(255,107,107,.35); background: rgba(255,107,107,.09);}
    .msg ul{margin:8px 0 0 18px; color: var(--muted);}

    table{width:100%; border-collapse:collapse; overflow:hidden; border-radius: 14px;}
    th, td{padding:11px 10px; border-bottom: 1px solid rgba(255,255,255,.08); font-size:13px;}
    th{text-align:left; color: rgba(234,240,255,.82); font-weight:700; background: rgba(255,255,255,.03);}
    td{color: rgba(234,240,255,.78);}
    tr:hover td{background: rgba(255,255,255,.03);}
    .tag{
      display:inline-flex; align-items:center; gap:6px;
      font-size:12px; padding:6px 10px; border-radius:999px;
      border:1px solid rgba(255,255,255,.14);
      background: rgba(255,255,255,.04);
      color: rgba(234,240,255,.86);
    }
    .tag.good{border-color: rgba(69,240,176,.35); background: rgba(69,240,176,.10);}
    .tag.bad{border-color: rgba(255,107,107,.35); background: rgba(255,107,107,.10);}
    .tag.warn{border-color: rgba(255,211,107,.35); background: rgba(255,211,107,.10);}

    .userlist{
      display:flex; flex-direction:column; gap:10px;
      margin-top:12px;
    }
    .uitem{
      padding:12px 12px;
      border-radius: 16px;
      border:1px solid rgba(255,255,255,.12);
      background: rgba(255,255,255,.04);
      display:flex; justify-content:space-between; align-items:center; gap:10px;
      animation: rise .5s ease both;
    }
    .uitem strong{font-size:13px;}
    .uitem small{display:block; color:var(--muted); margin-top:3px;}
    .uitem form{margin:0}
    .fade{opacity:.85}

    .twoBtns{display:flex; gap:10px; flex-wrap:wrap; margin-top:10px;}
    .note{color:var(--muted); font-size:12px; margin-top:10px; line-height:1.45;}

    @keyframes rise{from{opacity:0; transform: translateY(10px);} to{opacity:1; transform: translateY(0);}}
    @keyframes pop{from{opacity:0; transform: scale(.98);} to{opacity:1; transform: scale(1);}}
    @keyframes floatIn{from{opacity:0; transform: translateY(-6px);} to{opacity:1; transform: translateY(0);}}
  </style>
</head>
<body>
  <div class="wrap">
    <div class="top">
      <div class="title">
        <h1>Assign Coupons</h1>
        <p>Phase G1 • Admin assigns coupons to users • clean + safe validation</p>
      </div>
      <div class="chip">
        <span class="tag">Role: Admin</span>
        <span class="fade">sdp-electroshop</span>
      </div>
    </div>

    <?php if (!empty($success)): ?>
      <div class="msg good"><strong>✅ Success:</strong> <?= $success ?></div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
      <div class="msg bad">
        <strong>❌ Fix these:</strong>
        <ul>
          <?php foreach ($errors as $er): ?>
            <li><?= e($er) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <div class="grid">
      <!-- LEFT: USER SEARCH -->
      <div class="card">
        <div class="hd">
          <div>
            <strong>1) Find user</strong><br/>
            <span>Search by email (abc@) or user id</span>
          </div>
          <span class="tag">Step 1</span>
        </div>
        <div class="bd">
          <form method="GET" action="">
            <label>User Search</label>
            <div class="row">
              <div>
                <input name="search" value="<?= e($search) ?>" placeholder="e.g. abc@gmail.com or 1" />
              </div>
              <div>
                <button class="mini" type="submit">Search</button>
              </div>
            </div>
            <div class="note">
              Tip: search “1” to quickly get user id=1. You told me user id=1 is <b>abc@gmail.com</b>.
            </div>
          </form>

          <?php if ($search !== ''): ?>
            <div class="userlist">
              <?php if (empty($users)): ?>
                <div class="uitem">
                  <div>
                    <strong>No users found</strong>
                    <small>Try a different keyword.</small>
                  </div>
                </div>
              <?php else: ?>
                <?php foreach ($users as $u): ?>
                  <div class="uitem">
                    <div>
                      <strong><?= e($u['email']) ?> <span class="fade">(#<?= (int)$u['id'] ?>)</span></strong>
                      <small><?= e($u['name'] ?? '—') ?></small>
                    </div>

                    <!-- Quick-fill selection (JS-less: submit to same page with selected_user) -->
                    <form method="GET" action="">
                      <input type="hidden" name="search" value="<?= e($search) ?>" />
                      <input type="hidden" name="selected_user" value="<?= (int)$u['id'] ?>" />
                      <button class="mini" type="submit">Select</button>
                    </form>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- RIGHT: ASSIGN FORM -->
      <div class="card">
        <div class="hd">
          <div>
            <strong>2) Assign coupon</strong><br/>
            <span>Pick coupon + set expiry</span>
          </div>
          <span class="tag">Step 2</span>
        </div>
        <div class="bd">
          <?php
            $selected_user = (int)($_GET['selected_user'] ?? 0);
            if ($selected_user <= 0 && !empty($users) && count($users) === 1) {
              $selected_user = (int)$users[0]['id'];
            }
          ?>
          <form method="POST" action="">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">

            <label>Selected User ID</label>
            <input name="user_id" value="<?= $selected_user > 0 ? $selected_user : '' ?>" placeholder="Select from left or type user id" />

            <div style="height:12px"></div>

            <label>Coupon</label>
            <select name="coupon_id" required>
              <option value="">-- choose active coupon --</option>
              <?php foreach ($coupons as $c): ?>
                <option value="<?= (int)$c['id'] ?>">
                  <?= e($c['code']) ?> • <?= e($c['discount_type']) ?> <?= e($c['discount_value']) ?>
                </option>
              <?php endforeach; ?>
            </select>

            <div style="height:12px"></div>

            <div class="row">
              <div>
                <label>Expiry mode</label>
                <select name="expiry_mode" id="expiry_mode" onchange="toggleExpiry()" >
                  <option value="days" selected>By days from now</option>
                  <option value="date">Pick a date</option>
                </select>
              </div>
              <div id="days_box">
                <label>Expiry (days)</label>
                <input type="number" name="expiry_days" min="1" max="365" value="7" />
              </div>
              <div id="date_box" style="display:none;">
                <label>Expiry date</label>
                <input type="date" name="expiry_date" />
              </div>
            </div>

            <div class="twoBtns">
              <button class="btn" type="submit">Assign Coupon</button>
            </div>

            <div class="note">
              Rules: cannot assign same coupon again if user already has an <b>active unused</b> assignment.
              Expiry must be in the future. Max 365 days.
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- RECENT ASSIGNMENTS -->
    <div style="height:14px"></div>
    <div class="card">
      <div class="hd">
        <div>
          <strong>Recent assignments</strong><br/>
          <span>Quick visibility to confirm inserts</span>
        </div>
        <span class="tag">Audit</span>
      </div>
      <div class="bd">
        <table>
          <thead>
            <tr>
              <th>ID</th>
              <th>User</th>
              <th>Coupon</th>
              <th>Assigned</th>
              <th>Expires</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($recent)): ?>
              <tr><td colspan="6">No assignments yet.</td></tr>
            <?php else: ?>
              <?php foreach ($recent as $r): 
                $status = "Active";
                $tagClass = "good";
                if (!empty($r['used_at'])) { $status = "Used"; $tagClass = "warn"; }
                else if (strtotime($r['expires_at']) <= time()) { $status = "Expired"; $tagClass = "bad"; }
              ?>
                <tr>
                  <td><?= (int)$r['id'] ?></td>
                  <td>
                    <?= e($r['email']) ?><br/>
                    <span class="fade">#<?= (int)$r['user_id'] ?> • <?= e($r['name'] ?? '—') ?></span>
                  </td>
                  <td><?= e($r['code']) ?> <span class="fade">(#<?= (int)$r['coupon_id'] ?>)</span></td>
                  <td><?= e($r['assigned_at']) ?></td>
                  <td><?= e($r['expires_at']) ?></td>
                  <td><span class="tag <?= $tagClass ?>"><?= e($status) ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </div>

<script>
  function toggleExpiry(){
    const mode = document.getElementById('expiry_mode').value;
    const daysBox = document.getElementById('days_box');
    const dateBox = document.getElementById('date_box');
    if(mode === 'date'){
      daysBox.style.display = 'none';
      dateBox.style.display = 'block';
    } else {
      dateBox.style.display = 'none';
      daysBox.style.display = 'block';
    }
  }
</script>
</body>
</html>
