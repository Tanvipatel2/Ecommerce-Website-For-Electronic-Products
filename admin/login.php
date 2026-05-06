<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php"; // ✅ now uses EC_ADMINSESS automatically

$err = "";
$ok  = "";

$identity = "";
$pass = "";

if (!empty($_GET['err'])) {
  $err = trim((string)$_GET['err']);
}

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";

function redirect_after_login(string $role): void {
  $role = strtolower(trim($role ?: 'admin'));
  header("Location: /demo_u1/sdp-electroshop/admin/dashboard.php");
  exit;
}

function find_user_by_identity_and_role(mysqli $conn, string $identity, string $roleWanted): ?array {
  mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
  $identity = trim($identity);
  if ($identity === '') return null;

  $roleWanted = strtolower(trim($roleWanted));
  $isEmail = filter_var($identity, FILTER_VALIDATE_EMAIL);

  if ($isEmail) {
    $stmt = $conn->prepare("SELECT id,role,name,email,mobile,password_hash FROM users WHERE email=? AND role=? LIMIT 1");
    $stmt->bind_param("ss", $identity, $roleWanted);
  } else {
    $stmt = $conn->prepare("SELECT id,role,name,email,mobile,password_hash FROM users WHERE mobile=? AND role=? LIMIT 1");
    $stmt->bind_param("ss", $identity, $roleWanted);
  }

  $stmt->execute();
  $res = $stmt->get_result();
  return $res->fetch_assoc() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $identity = trim($_POST['identity'] ?? '');
  $pass = $_POST['password'] ?? '';

  if ($identity === '') {
    $err = "Email or Mobile is required.";
  } elseif ($pass === '') {
    $err = "Password is required.";
  } else {

    $user = find_user_by_identity_and_role($conn, $identity, 'admin');

    if (!$user) {
      $err = "Admin account not found.";
    } elseif (!password_verify($pass, $user['password_hash'])) {
      $err = "Invalid password.";
    } else {

      $_SESSION['uid'] = (int)$user['id'];
      $_SESSION['user_id'] = (int)$user['id'];
      $_SESSION['role'] = 'admin';
      $_SESSION['name'] = $user['name'];

      redirect_after_login($_SESSION['role']);
    }
  }
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ElectroCart • Admin Login</title>

<style>
:root{
  --bg:#f6f7fb;
  --card:#ffffff;
  --text:#111827;
  --muted:#6b7280;
  --line:#e5e7eb;
  --accent:#2563eb;
  --accent2:#06b6d4;
  --r:18px;
  --shadow:0 18px 40px rgba(17,24,39,.10);
}
*{box-sizing:border-box}
body{
  margin:0;
  min-height:100vh;
  display:flex;
  justify-content:center;
  align-items:center;
  font-family:system-ui;
  background:var(--bg);
}

.pageLogo{
  position:fixed;
  top:-130px;
  left:16px;
  z-index:10;
}
.pageLogo img{
  width:450px;
  max-width:45vw;
  height:auto;
}

.wrap{width:100%;max-width:540px;}
.card{
  background:var(--card);
  padding:26px;
  border-radius:var(--r);
  box-shadow:var(--shadow);
}

h1{margin:0;font-size:22px}
.sub{color:var(--muted);font-size:13px;margin:6px 0}

form{margin-top:14px;display:grid;gap:12px}

label{font-size:13px;color:var(--muted)}

.field{
  border:1px solid var(--line);
  border-radius:14px;
  position:relative;
}

input{
  width:100%;
  padding:12px;
  border:0;
  outline:0;
}

.eyeBtn{
  position:absolute;
  right:10px;
  top:50%;
  transform:translateY(-50%);
  cursor:pointer;
}

.eyeBtn svg{
  width:22px;
  height:22px;
  stroke:#6b7280;
}

.btn{
  background:linear-gradient(90deg,var(--accent),var(--accent2));
  color:#fff;
  border:0;
  padding:12px;
  border-radius:14px;
  font-weight:700;
}

.btnGoogle{
  background:#fff;
  border:1px solid var(--line);
  padding:12px;
  border-radius:14px;
  text-decoration:none;
  color:#000;
  display:flex;
  justify-content:center;
  align-items:center;
  gap:8px;
}

.actions{text-align:right;font-size:13px}
.bottom{text-align:center;font-size:13px;margin-top:8px}
</style>
</head>

<body>

<a class="pageLogo" href="/demo_u1/sdp-electroshop/">
  <img src="<?= e($logoPath) ?>">
</a>

<div class="wrap">
<div class="card">

<h1>Welcome back</h1>
<div class="sub">Login to continue (Admin Panel)</div>

<?php if($err): ?><div style="color:red"><?=e($err)?></div><?php endif; ?>

<form method="post">

<label>Email or Mobile</label>
<div class="field">
<input name="identity" value="<?=e($identity)?>" required>
</div>

<label>Password</label>
<div class="field">

<input id="password" type="password" name="password" value="<?=e($pass)?>" required>

<div class="eyeBtn" onclick="togglePassword()">

<!-- eye -->
<svg id="eyeOpen" fill="none" viewBox="0 0 24 24" stroke-width="2">
<path stroke-linecap="round" stroke-linejoin="round"
d="M1.5 12s4.5-7.5 10.5-7.5S22.5 12 22.5 12s-4.5 7.5-10.5 7.5S1.5 12 1.5 12z"/>
<circle cx="12" cy="12" r="3"/>
</svg>

<!-- eye slash -->
<svg id="eyeClosed" fill="none" viewBox="0 0 24 24" stroke-width="2" style="display:none">
<path stroke-linecap="round" stroke-linejoin="round"
d="M3 3l18 18M10.5 10.5a3 3 0 004.2 4.2M9.9 5.2A9.8 9.8 0 0112 4.5C18 4.5 22.5 12 22.5 12a21.7 21.7 0 01-5.1 5.9M6.5 6.5C3.8 8.4 1.5 12 1.5 12s4.5 7.5 10.5 7.5c1.5 0 2.9-.3 4.2-.8"/>
</svg>

</div>
</div>

<div class="actions">
<a href="/demo_u1/sdp-electroshop/auth/forgot_password.php">Forgot password?</a>
</div>

<button class="btn">Login</button>

<a class="btnGoogle" href="/demo_u1/sdp-electroshop/auth/google_start.php">
<img src="https://www.gstatic.com/firebasejs/ui/2.0.0/images/auth/google.svg" width="18">
Continue with Google
</a>

<div class="bottom"></div>

</form>

</div>
</div>

<script>
function togglePassword(){
  const p = document.getElementById("password");
  const open = document.getElementById("eyeOpen");
  const closed = document.getElementById("eyeClosed");

  if(p.type === "password"){
    p.type = "text";
    open.style.display="none";
    closed.style.display="block";
  }else{
    p.type = "password";
    open.style.display="block";
    closed.style.display="none";
  }
}
</script>

</body>
</html>