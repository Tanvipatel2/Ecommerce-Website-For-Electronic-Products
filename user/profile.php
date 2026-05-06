<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = $conn ?? ($db ?? null);
if (!$conn) { die("DB connection not found. Check config/db.php"); }

// Basic user info from session (works with your existing auth)
$uid   = (int)($_SESSION['uid'] ?? ($_SESSION['user_id'] ?? 0));
if ($uid <= 0) { die("User not found in session."); }

$msg = "";
$err = "";

/* ------------------------ ✅ fetch user info from DB (name/email/mobile) ------------------------ */
$dbName = '';
$dbEmail = '';
$dbMobile = '';

try {
  $stU = $conn->prepare("SELECT name, email, mobile FROM users WHERE id=? LIMIT 1");
  $stU->bind_param("i", $uid);
  $stU->execute();
  $urow = $stU->get_result()->fetch_assoc();

  if ($urow) {
    $dbName   = (string)($urow['name'] ?? '');
    $dbEmail  = (string)($urow['email'] ?? '');
    $dbMobile = (string)($urow['mobile'] ?? '');
  }
} catch (Throwable $e) {
  // If mobile column missing or any DB issue
  $err = "Failed to load profile details: " . $e->getMessage();
}

/* ------------------------ ✅ update email/mobile (user can edit) ------------------------ */
$edit_name   = $dbName !== '' ? $dbName : (string)($_SESSION['name'] ?? 'User');
$edit_email  = $dbEmail !== '' ? $dbEmail : (string)($_SESSION['email'] ?? '');
$edit_mobile = $dbMobile !== '' ? $dbMobile : (string)($_SESSION['mobile'] ?? ($_SESSION['phone'] ?? ''));

if (isset($_POST['save_contact'])) {
  $edit_name   = trim($_POST['name'] ?? '');
  $edit_email  = trim($_POST['email'] ?? '');
  $edit_mobile = trim($_POST['mobile'] ?? '');

  if ($edit_name === '') {
    $err = "Full name is required.";
  } elseif ($edit_email === '') {
    $err = "Email is required.";
  } elseif (!filter_var($edit_email, FILTER_VALIDATE_EMAIL)) {
    $err = "Invalid email format.";
  } elseif ($edit_mobile === '') {
    $err = "Mobile number is required.";
  } elseif (!preg_match('/^[0-9]{8,15}$/', $edit_mobile)) {
    $err = "Mobile number must be 8 to 15 digits.";
  }

  if ($err === "") {
    try {
      // optional: ensure email is not used by other users
      $stChk = $conn->prepare("SELECT id FROM users WHERE email=? AND id<>? LIMIT 1");
      $stChk->bind_param("si", $edit_email, $uid);
      $stChk->execute();
      $exists = $stChk->get_result()->fetch_assoc();
      if ($exists) {
        $err = "This email is already registered. Please use another email.";
      } else {
        $stUp = $conn->prepare("UPDATE users SET name=?, email=?, mobile=? WHERE id=?");
        $stUp->bind_param("sssi", $edit_name, $edit_email, $edit_mobile, $uid);
        $stUp->execute();

        // update session so header/profile use latest values
        $_SESSION['name']  = $edit_name;
        $_SESSION['email'] = $edit_email;
        $_SESSION['mobile'] = $edit_mobile;
        $_SESSION['phone']  = $edit_mobile; // backward compatibility with old key

        header("Location: /demo_u1/sdp-electroshop/user/profile.php?contact_ok=1");
        exit;
      }
    } catch (Throwable $e) {
      $err = "Failed to update contact details: " . $e->getMessage();
    }
  }
}

if (!empty($_GET['contact_ok']) && $_GET['contact_ok'] == '1') {
  $msg = "Contact details updated successfully.";
}

/* ------------------------ ✅ final values for UI (prefer DB, fallback to session) ------------------------ */
$name  = $dbName  !== '' ? $dbName  : (string)($_SESSION['name'] ?? 'User');
$email = $dbEmail !== '' ? $dbEmail : (string)($_SESSION['email'] ?? 'Not set');
$phone = $dbMobile !== '' ? $dbMobile : (string)($_SESSION['mobile'] ?? ($_SESSION['phone'] ?? ''));

/* ------------------------ address storage (auto table) ------------------------ */
$conn->query("
  CREATE TABLE IF NOT EXISTS user_addresses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    house_no VARCHAR(120) DEFAULT '',
    street VARCHAR(180) DEFAULT '',
    landmark VARCHAR(180) DEFAULT '',
    city VARCHAR(120) DEFAULT '',
    state VARCHAR(120) DEFAULT '',
    pincode VARCHAR(20) DEFAULT '',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(user_id),
    INDEX(is_default)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

/* ------------------------ ✅ remove default address ------------------------ */
if (isset($_POST['remove_default_address'])) {
  try {
    $stDel = $conn->prepare("DELETE FROM user_addresses WHERE user_id=? AND is_default=1");
    $stDel->bind_param("i", $uid);
    $stDel->execute();

    // clear session address fields too (because your UI uses session)
    $_SESSION['address'] = '';
    $_SESSION['city'] = '';
    $_SESSION['state'] = '';
    $_SESSION['pincode'] = '';

    header("Location: /demo_u1/sdp-electroshop/user/profile.php?removed=1");
    exit;
  } catch (Throwable $e) {
    $err = "Failed to remove default address: " . $e->getMessage();
  }
}

if (!empty($_GET['removed']) && $_GET['removed'] == '1') {
  $msg = "Default address removed successfully.";
}

// Load default address
$defaultAddress = null;
$hasDefault = false;

$stDef = $conn->prepare("SELECT * FROM user_addresses WHERE user_id=? AND is_default=1 ORDER BY id DESC LIMIT 1");
$stDef->bind_param("i", $uid);
$stDef->execute();
$defaultAddress = $stDef->get_result()->fetch_assoc() ?: null;
$hasDefault = (bool)$defaultAddress;

// For display (keep your old session fields too)
$address_line = $hasDefault ? trim(($defaultAddress['house_no'] ?? '') . ", " . ($defaultAddress['street'] ?? '')) : ($_SESSION['address'] ?? '');
$city    = $hasDefault ? (string)($defaultAddress['city'] ?? '') : ($_SESSION['city'] ?? '');
$state   = $hasDefault ? (string)($defaultAddress['state'] ?? '') : ($_SESSION['state'] ?? '');
$pincode = $hasDefault ? (string)($defaultAddress['pincode'] ?? '') : ($_SESSION['pincode'] ?? '');
$landmark= $hasDefault ? (string)($defaultAddress['landmark'] ?? '') : "";

// Edit form values
$edit_house    = $hasDefault ? (string)($defaultAddress['house_no'] ?? '') : '';
$edit_street   = $hasDefault ? (string)($defaultAddress['street'] ?? '') : '';
$edit_landmark = $hasDefault ? (string)($defaultAddress['landmark'] ?? '') : '';
$edit_city     = $hasDefault ? (string)($defaultAddress['city'] ?? '') : '';
$edit_state    = $hasDefault ? (string)($defaultAddress['state'] ?? '') : '';
$edit_pincode  = $hasDefault ? (string)($defaultAddress['pincode'] ?? '') : '';

if (isset($_POST['save_address'])) {
  $edit_house    = trim($_POST['house_no'] ?? '');
  $edit_street   = trim($_POST['street'] ?? '');
  $edit_landmark = trim($_POST['landmark'] ?? '');
  $edit_city     = trim($_POST['city'] ?? '');
  $edit_state    = trim($_POST['state'] ?? '');
  $edit_pincode  = trim($_POST['pincode'] ?? '');

  if ($edit_house === '' || $edit_street === '' || $edit_city === '' || $edit_state === '' || $edit_pincode === '') {
    $err = "Please fill all required fields (House/Flat, Street, City, State, Pincode).";
  } elseif (!preg_match('/^[0-9]{4,10}$/', $edit_pincode)) {
    $err = "Please enter a valid pincode.";
  }

  if ($err === "") {
    $conn->begin_transaction();
    try {
      // set old defaults to 0
      $st0 = $conn->prepare("UPDATE user_addresses SET is_default=0 WHERE user_id=?");
      $st0->bind_param("i", $uid);
      $st0->execute();

      // insert new default address (simple + realistic)
      $st1 = $conn->prepare("
        INSERT INTO user_addresses(user_id,house_no,street,landmark,city,state,pincode,is_default)
        VALUES(?,?,?,?,?,?,?,1)
      ");
      $st1->bind_param("issssss", $uid, $edit_house, $edit_street, $edit_landmark, $edit_city, $edit_state, $edit_pincode);
      $st1->execute();

      $conn->commit();
      $msg = "Default address updated successfully.";

      // update session too (your UI uses session)
      $_SESSION['address'] = trim($edit_house . ", " . $edit_street);
      $_SESSION['city'] = $edit_city;
      $_SESSION['state'] = $edit_state;
      $_SESSION['pincode'] = $edit_pincode;

      header("Location: /demo_u1/sdp-electroshop/user/profile.php?ok=1");
      exit;

    } catch (Throwable $e) {
      $conn->rollback();
      $err = "Failed to save address: " . $e->getMessage();
    }
  }
}

if (!empty($_GET['ok']) && $_GET['ok'] == '1') {
  $msg = "Default address updated successfully.";
}

// Re-load after changes (for showing new values without issues)
$stDef2 = $conn->prepare("SELECT * FROM user_addresses WHERE user_id=? AND is_default=1 ORDER BY id DESC LIMIT 1");
$stDef2->bind_param("i", $uid);
$stDef2->execute();
$defaultAddress = $stDef2->get_result()->fetch_assoc() ?: null;
$hasDefault = (bool)$defaultAddress;

$address_line = $hasDefault ? trim(($defaultAddress['house_no'] ?? '') . ", " . ($defaultAddress['street'] ?? '')) : ($_SESSION['address'] ?? '');
$city    = $hasDefault ? (string)($defaultAddress['city'] ?? '') : ($_SESSION['city'] ?? '');
$state   = $hasDefault ? (string)($defaultAddress['state'] ?? '') : ($_SESSION['state'] ?? '');
$pincode = $hasDefault ? (string)($defaultAddress['pincode'] ?? '') : ($_SESSION['pincode'] ?? '');
$landmark= $hasDefault ? (string)($defaultAddress['landmark'] ?? '') : "";

?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>My Profile</title>
  <style>
    /* ✅ LIGHT THEME ONLY (structure unchanged) */
    :root{
      --bg1:#f4f7fb;--bg2:#ffffff;
      --text:#1f2937;--muted:#6b7280;
      --line:rgba(31,41,55,.12);
      --accent:#60a5fa;--accent2:#6366f1;
      --r:22px;--shadow:0 12px 30px rgba(0,0,0,.06);
    }
    *{box-sizing:border-box}

    /* ✅ footer bottom layout */
    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background: linear-gradient(180deg,var(--bg1),var(--bg2));
      display:flex;flex-direction:column;
    }

    /* ✅ FULL SCREEN CONTAINER */
    .wrap{
      flex:1;
      max-width:100%;
      width:100%;
      margin:0 auto;
      padding:18px 16px 26px;
    }

    .grid{display:grid;grid-template-columns:1.4fr .9fr;gap:16px;margin-top:16px}
    @media(max-width:900px){.grid{grid-template-columns:1fr}}
    .card{
      border:1px solid var(--line);border-radius:var(--r);
      background:#ffffff;box-shadow:var(--shadow);
      padding:16px;transform:translateY(10px);opacity:0;animation:rise .6s ease forwards
    }
    .card:nth-child(2){animation-delay:.06s}
    .card:nth-child(3){animation-delay:.12s}
    .muted{color:var(--muted)}

    .btn{
      display:inline-flex;gap:10px;align-items:center;padding:12px 14px;border-radius:18px;border:0;
      background:linear-gradient(90deg,var(--accent),var(--accent2));color:#ffffff;font-weight:800;text-decoration:none;cursor:pointer
    }
    .btn2{
      display:inline-flex;gap:10px;align-items:center;padding:12px 14px;border-radius:18px;
      border:1px solid var(--line);background:#f8fafc;color:var(--text);font-weight:800;text-decoration:none;cursor:pointer
    }
    .btn:hover{filter:brightness(1.04)}
    .btn2:hover{border-color:rgba(96,165,250,.55)}

    /* ✅ action buttons */
    .btnPrimary{
      display:inline-flex;gap:10px;align-items:center;
      padding:12px 16px;border-radius:999px;border:0;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#fff;font-weight:1000;text-decoration:none;cursor:pointer;
      box-shadow:0 10px 24px rgba(99,102,241,.18);
    }
    .btnPrimary:hover{filter:brightness(1.04)}
    .btnGhost{
      display:inline-flex;gap:10px;align-items:center;
      padding:12px 16px;border-radius:999px;
      border:1px solid rgba(96,165,250,.45);
      background:rgba(96,165,250,.10);
      color:#1f2937;font-weight:1000;text-decoration:none;cursor:pointer;
    }
    .btnGhost:hover{background:rgba(96,165,250,.14)}
    .btnDanger{
      display:inline-flex;gap:10px;align-items:center;
      padding:12px 16px;border-radius:999px;
      border:1px solid rgba(225,29,72,.35);
      background:rgba(225,29,72,.10);
      color:#9f1239;font-weight:1000;text-decoration:none;cursor:pointer;
    }
    .btnDanger:hover{background:rgba(225,29,72,.14)}
    .btnGhost:active,.btnPrimary:active,.btnDanger:active{transform:translateY(1px)}
    .btnGhost svg,.btnPrimary svg,.btnDanger svg{width:18px;height:18px}

    .row{display:grid;grid-template-columns:160px 1fr;gap:12px;padding:10px 0;border-bottom:1px solid rgba(31,41,55,.10)}
    .row:last-child{border-bottom:none}
    .badge{
      display:inline-flex;gap:8px;align-items:center;padding:8px 10px;border-radius:999px;
      border:1px solid var(--line);background:#f8fafc;color:var(--text);font-weight:800
    }
    .avatar{
      width:56px;height:56px;border-radius:18px;border:1px solid rgba(31,41,55,.14);
      background:linear-gradient(135deg, rgba(96,165,250,.25), rgba(99,102,241,.22));
      display:flex;align-items:center;justify-content:center;font-weight:900;color:#1f2937
    }
    .kpi{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-top:12px}
    @media(max-width:560px){.kpi{grid-template-columns:1fr}}
    .box{border:1px solid var(--line);border-radius:18px;padding:14px;background:#f8fafc}
    .box b{display:block;font-size:18px}
    @keyframes rise{to{transform:translateY(0);opacity:1}}

    .field{
      border:1px solid var(--line);border-radius:16px;background:#f8fafc;
      overflow:hidden
    }
    input{width:100%;border:0;outline:0;background:transparent;color:var(--text);padding:12px 12px;font-size:14.5px}
    .addrGrid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    @media(max-width:560px){.addrGrid{grid-template-columns:1fr}}
    .notice{
      margin-top:12px;border:1px solid rgba(99,102,241,.22);
      background:rgba(99,102,241,.08);
      padding:10px 12px;border-radius:16px
    }
    .notice.bad{
      border-color:rgba(225,29,72,.22);
      background:rgba(225,29,72,.07);
    }
  </style>
</head>

<body class="lightPage">
  <div class="wrap">

    <?php require_once __DIR__ . "/../partials/header.php"; ?>

    <div class="grid">
      <!-- LEFT: Profile overview + details -->
      <div class="card">
        <div style="display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap">
          <div style="display:flex;gap:12px;align-items:center">
            <div class="avatar"><?= e(strtoupper(substr((string)$name, 0, 1))) ?></div>
            <div>
              <h2 style="margin:0 0 4px"><?= e($name) ?></h2>
              <div class="muted" style="margin:0">Customer ID: #<?= (int)$uid ?></div>
              <div style="margin-top:8px;display:flex;gap:10px;flex-wrap:wrap">
                <span class="badge">Verified account</span>
                <span class="badge">User</span>
              </div>
            </div>
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap">
            <a class="btn2" href="/demo_u1/sdp-electroshop/user/dashbord.php">Back to dashboard</a>
            <a class="btn" href="/demo_u1/sdp-electroshop/user/orders.php">My orders</a>
          </div>
        </div>

        <?php if($msg): ?>
          <div class="notice"><?= e($msg) ?></div>
        <?php endif; ?>
        <?php if($err): ?>
          <div class="notice bad"><?= e($err) ?></div>
        <?php endif; ?>

        <div class="kpi">
          <div class="box"><span class="muted">Total orders</span><b>0</b></div>
          <div class="box"><span class="muted">Wishlist</span><b>0</b></div>
          <div class="box"><span class="muted">Saved addresses</span><b><?= $hasDefault ? '1' : '0' ?></b></div>
        </div>

        <h3 style="margin:18px 0 8px">Personal information</h3>

        <div class="row">
          <div class="muted">Full name</div>
          <div><?= e($name) ?></div>
        </div>
        <div class="row">
          <div class="muted">Email</div>
          <div><?= $email ? e($email) : '<span class="muted">Not added</span>' ?></div>
        </div>
        <div class="row">
          <div class="muted">Phone</div>
          <div><?= $phone ? e($phone) : '<span class="muted">Not added</span>' ?></div>
        </div>

        <!-- ✅ Edit contact option (same structure style as address edit) -->
        <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
          <button class="btnGhost" type="button" id="btnEditContact" aria-label="Edit contact details">
            <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 20h9"></path>
              <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"></path>
            </svg>
            Edit Profile
          </button>
        </div>

        <div id="editContactBox" style="display:none;margin-top:14px;border-top:1px solid rgba(31,41,55,.12);padding-top:14px">
          <h3 style="margin:0 0 10px">Update contact details</h3>

          <form method="post" style="display:grid;gap:10px">
            <div class="addrGrid">
              <div class="field"><input name="name" value="<?= e($edit_name) ?>" placeholder="Full Name *"></div>
              <div class="field"><input type="email" name="email" value="<?= e($edit_email) ?>" placeholder="Email *"></div>
              <div class="field"><input type="tel" name="mobile" value="<?= e($edit_mobile) ?>" placeholder="Mobile No *"></div>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap">
              <button class="btn" type="submit" name="save_contact">Save contact</button>
              <button class="btn2" type="button" id="btnCancelContact">Cancel</button>
            </div>
            <div class="muted" style="font-size:12.5px">* required fields</div>
          </form>
        </div>

        <h3 style="margin:18px 0 8px">Default delivery address</h3>

        <div class="row">
          <div class="muted">Address</div>
          <div><?= $address_line ? e($address_line) : '<span class="muted">Default delivery address is currently not available</span>' ?></div>
        </div>
        <div class="row">
          <div class="muted">Landmark</div>
          <div><?= $landmark ? e($landmark) : '<span class="muted">Not added</span>' ?></div>
        </div>
        <div class="row">
          <div class="muted">City</div>
          <div><?= $city ? e($city) : '<span class="muted">Not added</span>' ?></div>
        </div>
        <div class="row">
          <div class="muted">State</div>
          <div><?= $state ? e($state) : '<span class="muted">Not added</span>' ?></div>
        </div>
        <div class="row">
          <div class="muted">Pincode</div>
          <div><?= $pincode ? e($pincode) : '<span class="muted">Not added</span>' ?></div>
        </div>

        <!-- ✅ Edit address option + ✅ Remove default address -->
        <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
          <button class="btnGhost" type="button" id="btnEditAddr" aria-label="Edit delivery address">
            <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 20h9"></path>
              <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"></path>
            </svg>
            Edit address
          </button>

          <form method="post" style="margin:0">
            <button class="btnDanger" type="submit" name="remove_default_address"
              <?= $hasDefault ? '' : 'disabled' ?>
              onclick="return <?= $hasDefault ? 'confirm(\'Remove default address?\')' : 'false' ?>;">
              <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 6h18"></path>
                <path d="M8 6V4h8v2"></path>
                <path d="M19 6l-1 14H6L5 6"></path>
                <path d="M10 11v6"></path>
                <path d="M14 11v6"></path>
              </svg>
              Remove address
            </button>
          </form>
        </div>

        <!-- ✅ Hidden edit form (same page, realistic) -->
        <div id="editAddrBox" style="display:none;margin-top:14px;border-top:1px solid rgba(31,41,55,.12);padding-top:14px">
          <h3 style="margin:0 0 10px">Update default address</h3>
          <form method="post" style="display:grid;gap:10px">
            <div class="addrGrid">
              <div class="field"><input name="house_no" value="<?= e($edit_house) ?>" placeholder="House / Flat No *"></div>
              <div class="field"><input name="street" value="<?= e($edit_street) ?>" placeholder="Street / Area *"></div>
              <div class="field"><input name="landmark" value="<?= e($edit_landmark) ?>" placeholder="Landmark (optional)"></div>
              <div class="field"><input name="city" value="<?= e($edit_city) ?>" placeholder="City *"></div>
              <div class="field"><input name="state" value="<?= e($edit_state) ?>" placeholder="State *"></div>
              <div class="field"><input name="pincode" value="<?= e($edit_pincode) ?>" placeholder="Pincode *"></div>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
              <button class="btn" type="submit" name="save_address">Save as default</button>
              <button class="btn2" type="button" id="btnCancelAddr">Cancel</button>
            </div>
            <div class="muted" style="font-size:12.5px">* required fields</div>
          </form>
        </div>

      </div>

      <!-- RIGHT: Quick actions like ecommerce profile sidebar -->
      <div class="card">
        <h3 style="margin:0 0 6px">Account</h3>
        <p class="muted" style="margin:0 0 14px">Manage your shopping, orders and account settings.</p>

        <div style="display:flex;flex-direction:column;gap:10px">
          <a class="btn2" href="/demo_u1/sdp-electroshop/user/orders.php">📦 Orders</a>
          <a class="btn2" href="/demo_u1/sdp-electroshop/user/products.php">🛒 Continue shopping</a>
          <a class="btn2" href="/demo_u1/sdp-electroshop/user/cart.php">🧺 Cart</a>
          <a class="btn2" href="/demo_u1/sdp-electroshop/user/dashbord.php">🏠 Dashboard</a>
        </div>

        <div style="margin-top:14px;border-top:1px solid rgba(31,41,55,.12);padding-top:14px">
          <h3 style="margin:0 0 6px">Security</h3>
          <p class="muted" style="margin:0 0 12px">Keep your account safe.</p>
          <a class="btn2" href="/demo_u1/sdp-electroshop/auth/logout.php">🚪 Logout</a>
        </div>
      </div>
    </div>
  </div>

<script>
(function(){
  const btnEdit = document.getElementById('btnEditAddr');
  const box = document.getElementById('editAddrBox');
  const btnCancel = document.getElementById('btnCancelAddr');

  if(btnEdit && box){
    btnEdit.addEventListener('click', ()=>{ box.style.display = (box.style.display === 'none' ? 'block' : 'none'); });
  }
  if(btnCancel && box){
    btnCancel.addEventListener('click', ()=>{ box.style.display = 'none'; });
  }

  // ✅ contact edit toggle
  const btnContact = document.getElementById('btnEditContact');
  const boxContact = document.getElementById('editContactBox');
  const btnCancelContact = document.getElementById('btnCancelContact');

  if(btnContact && boxContact){
    btnContact.addEventListener('click', ()=>{ boxContact.style.display = (boxContact.style.display === 'none' ? 'block' : 'none'); });
  }
  if(btnCancelContact && boxContact){
    btnCancelContact.addEventListener('click', ()=>{ boxContact.style.display = 'none'; });
  }
})();
</script>

<?php require_once __DIR__ . "/../partials/footer.php"; ?>
</body>
</html>