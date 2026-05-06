<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

/* =========================
   SESSION CONFIGURATION
========================= */

$timeout_duration = 3600;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (isset($_SESSION['LAST_ACTIVITY']) &&
    (time() - $_SESSION['LAST_ACTIVITY']) > $timeout_duration) {

    session_unset();
    session_destroy();
    header("Location: /demo_u1/sdp-electroshop/auth/login.php?err=Session expired. Please login again.");
    exit;
}

$_SESSION['LAST_ACTIVITY'] = time();


/* =========================
   VARIABLES
========================= */

$err = "";
$ok  = "";

$identity = "";

if (!empty($_GET['err'])) {
  $err = trim((string)$_GET['err']);
}

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";


/* =========================
   REDIRECT BASED ON ROLE
========================= */

function redirect_after_login(string $role): void {
  $role = strtolower(trim($role ?: 'user'));

  if ($role === 'admin') {
    header("Location: /demo_u1/sdp-electroshop/admin/dashboard.php");
    exit;
  }
  if ($role === 'vendor') {
    header("Location: /demo_u1/sdp-electroshop/vendor/dashboard.php");
    exit;
  }
  header("Location: /demo_u1/sdp-electroshop/user/dashbord.php");
  exit;
}


/* =========================
   FIND USER
========================= */

function find_user_by_identity(mysqli $conn, string $identity): ?array {

  mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

  $identity = trim($identity);
  if ($identity === '') return null;

  $isEmail = filter_var($identity, FILTER_VALIDATE_EMAIL);

  if ($isEmail) {

    $stmt = $conn->prepare("SELECT id,role,name,email,mobile,password_hash FROM users WHERE email=? LIMIT 1");
    $stmt->bind_param("s",$identity);

  } else {

    $stmt = $conn->prepare("SELECT id,role,name,email,mobile,password_hash FROM users WHERE mobile=? LIMIT 1");
    $stmt->bind_param("s",$identity);
  }

  $stmt->execute();
  $res = $stmt->get_result();

  return $res->fetch_assoc() ?: null;
}


/* =========================
   LOGIN LOGIC
========================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $identity = trim($_POST['identity'] ?? '');
  $pass = $_POST['password'] ?? '';

  if ($identity === '') {

    $err = "Email or Mobile is required.";

  } elseif ($pass === '') {

    $err = "Password is required.";

  } else {

    $user = find_user_by_identity($conn,$identity);

    if (!$user) {

      $err = "Account not found.";

    } elseif (!password_verify($pass,$user['password_hash'])) {

      $err = "Invalid password.";

    } else {

      session_regenerate_id(true);

      $_SESSION['uid'] = (int)$user['id'];
      $_SESSION['user_id'] = (int)$user['id'];
      $_SESSION['role'] = strtolower($user['role'] ?? 'user');
      $_SESSION['name'] = $user['name'];
      $_SESSION['LAST_ACTIVITY'] = time();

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
<title>ElectroCart • Login</title>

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

.wrap{
  width:100%;
  max-width:540px;
}

.card{
  background:var(--card);
  padding:26px;
  border-radius:var(--r);
  box-shadow:var(--shadow);
}

h1{
  margin:0;
  font-size:22px
}

.sub{
  color:var(--muted);
  font-size:13px;
  margin:6px 0
}

form{
  margin-top:14px;
  display:grid;
  gap:12px
}

label{
  font-size:13px;
  color:var(--muted)
}

.field{
  border:1px solid var(--line);
  border-radius:14px;
}

input{
  width:100%;
  padding:12px;
  border:0;
  outline:0;
}

.error{
  color:red;
  font-size:14px;
  margin-top:8px;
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

.actions{
  text-align:right;
  font-size:13px
}

.bottom{
  text-align:center;
  font-size:13px;
  margin-top:8px
}

</style>

</head>

<body>

<a class="pageLogo" href="/demo_u1/sdp-electroshop/">
  <img src="<?= e($logoPath) ?>">
</a>

<div class="wrap">
<div class="card">

<h1>Welcome back</h1>
<div class="sub">Login to continue shopping</div>

<?php if($err): ?>
<div class="error"><?=e($err)?></div>
<?php endif; ?>

<form method="post">

<label>Email or Mobile</label>

<div class="field">
<input name="identity" value="<?=e($identity)?>" required>
</div>


<label>Password</label>

<div class="field">
<input type="password" name="password" required>
</div>


<div class="actions">
<a href="/demo_u1/sdp-electroshop/auth/forgot_password.php">Forgot password?</a>
</div>

<button class="btn">Login</button>

<a class="btnGoogle" href="/demo_u1/sdp-electroshop/auth/google_start.php">
<img src="https://www.gstatic.com/firebasejs/ui/2.0.0/images/auth/google.svg" width="18">
Continue with Google
</a>

<div class="bottom">
New here? <a href="/demo_u1/sdp-electroshop/auth/register.php">Create account</a>
</div>

</form>

</div>
</div>

</body>
</html>