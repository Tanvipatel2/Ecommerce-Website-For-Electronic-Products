<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

$err = "";
$ok  = "";

$errors = [
  "name"=>"",
  "email"=>"",
  "mobile"=>"",
  "password"=>"",
  "confirm_password"=>""
];

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $name   = trim($_POST['name'] ?? '');
  $email  = trim($_POST['email'] ?? '');
  $mobile = trim($_POST['mobile'] ?? '');
  $pass   = $_POST['password'] ?? '';
  $cpass  = $_POST['confirm_password'] ?? '';

  // Full Name validation
  if ($name === "") {
    $errors["name"] = "Full Name is required.";
  } elseif (strlen($name) < 3) {
    $errors["name"] = "Full Name must be at least 3 characters.";
  } elseif (!preg_match('/^[A-Za-z ]+$/', $name)) {
    $errors["name"] = "Full Name can contain only letters and spaces.";
  }

  // Email OR Mobile required
  if ($email === "" && $mobile === "") {
    $err = "Email OR Mobile number is required.";
  }

  // Email validation
  if ($email !== "") {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $errors["email"] = "Please enter a valid email address.";
    }
  }

  // Mobile validation
  if ($mobile !== "") {
    if (!preg_match('/^[0-9]{10}$/', $mobile)) {
      $errors["mobile"] = "Mobile number must be exactly 10 digits.";
    }
  }

  // Password validation
  if ($pass === "") {
    $errors["password"] = "Password is required.";
  } elseif (strlen($pass) < 8) {
    $errors["password"] = "Password must be at least 8 characters long.";
  } elseif (!preg_match('/[A-Z]/', $pass)) {
    $errors["password"] = "Password must contain at least 1 uppercase letter.";
  } elseif (!preg_match('/[a-z]/', $pass)) {
    $errors["password"] = "Password must contain at least 1 lowercase letter.";
  } elseif (!preg_match('/[0-9]/', $pass)) {
    $errors["password"] = "Password must contain at least 1 number.";
  } elseif (!preg_match('/[\W_]/', $pass)) {
    $errors["password"] = "Password must contain at least 1 special character.";
  }

  // Confirm Password validation
  if ($cpass === "") {
    $errors["confirm_password"] = "Confirm Password is required.";
  } elseif ($pass !== $cpass) {
    $errors["confirm_password"] = "Passwords do not match.";
  }

  $hasError = false;
  foreach ($errors as $e1) {
    if ($e1 != "") $hasError = true;
  }

  if (!$hasError && $err === "") {

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $hash = password_hash($pass, PASSWORD_DEFAULT);

    try {

      $sql = "INSERT INTO users(role,name,email,mobile,password_hash)
              VALUES('user',?,?,?,?)";

      $stmt = $conn->prepare($sql);
      $stmt->bind_param("ssss", $name, $email, $mobile, $hash);
      $stmt->execute();

      $ok = "Account created successfully. You can login now.";

    } catch (mysqli_sql_exception $ex) {

      $msg = $ex->getMessage();

      if (stripos($msg, 'email') !== false && stripos($msg, 'Duplicate') !== false) {
        $errors["email"] = "Email already registered.";
      } elseif (stripos($msg, 'mobile') !== false && stripos($msg, 'Duplicate') !== false) {
        $errors["mobile"] = "Mobile number already registered.";
      } else {
        $err = "Error: " . $msg;
      }

    }
  }
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ElectroCart • Register</title>

<style>
:root{
  --bg:#f6f7fb;
  --card:#ffffff;
  --text:#111827;
  --muted:#6b7280;
  --line:#e5e7eb;
  --accent:#2563eb;
  --accent2:#06b6d4;
  --good:#16a34a;
  --bad:#dc2626;
  --badbg:#fef2f2;
  --r:18px;
  --shadow:0 18px 40px rgba(17,24,39,.10);
}

*{box-sizing:border-box}

body{
  margin:0;
  min-height:100vh;
  font-family:system-ui;
  background:
  radial-gradient(900px 500px at 10% 15%, rgba(37,99,235,.12), transparent 60%),
  radial-gradient(900px 500px at 90% 10%, rgba(6,182,212,.10), transparent 60%),
  var(--bg);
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
}

.page{
  min-height:100vh;
  display:flex;
  align-items:center;
  justify-content:center;
  padding:88px 14px 24px;
}

.wrap{width:100%;max-width:540px}

.card{
  background:var(--card);
  border:1px solid var(--line);
  border-radius:var(--r);
  box-shadow:var(--shadow);
  padding:22px;
}

h1{margin:0;font-size:20px}
.sub{margin:6px 0;color:var(--muted);font-size:13px}

form{display:grid;gap:12px;margin-top:14px}
label{font-size:13px;color:var(--muted)}

.field{
  border:1px solid var(--line);
  border-radius:14px;
  display:flex;
  align-items:center;
  position:relative;
  background:#fff;
  transition:.2s ease;
}

.field:focus-within{
  border-color:var(--accent);
  box-shadow:0 0 0 3px rgba(37,99,235,.10);
}

.field.invalid{
  border-color:var(--bad);
  background:var(--badbg);
  box-shadow:0 0 0 3px rgba(220,38,38,.08);
}

input{
  width:100%;
  border:0;
  outline:0;
  padding:12px;
  font-size:14.5px;
  background:transparent;
}

.error{
  color:var(--bad);
  font-size:12px;
  margin-top:6px;
  font-weight:500;
}

.field.hasToggle input{padding-right:44px}

.pwToggle{
  position:absolute;
  right:10px;
  top:50%;
  transform:translateY(-50%);
  width:34px;
  height:34px;
  border:0;
  background:transparent;
  cursor:pointer;
  display:flex;
  align-items:center;
  justify-content:center;
}

.pwToggle svg{
  width:20px;
  height:20px;
  stroke:#6b7280;
}

.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}

@media (max-width:560px){
  .row{grid-template-columns:1fr}
}

.hint{font-size:12px;color:var(--muted)}

.btn{
  cursor:pointer;
  border:0;
  border-radius:14px;
  padding:12px;
  font-weight:700;
  color:#fff;
  background:linear-gradient(90deg,var(--accent),var(--accent2));
}

.msg{
  padding:10px;
  border-radius:12px;
  background:#f9fafb;
  font-size:13px;
}
.msg.ok{
  color:var(--good);
  background:#f0fdf4;
  border:1px solid #bbf7d0;
}
.msg.err{
  color:var(--bad);
  background:#fef2f2;
  border:1px solid #fecaca;
}

.bottom{font-size:13px;color:var(--muted)}
.bottom a{color:var(--accent);text-decoration:none}
</style>
</head>

<body>

<a class="pageLogo" href="/demo_u1/sdp-electroshop/">
  <img src="<?= e($logoPath) ?>">
</a>

<div class="page">
  <div class="wrap">
    <div class="card">

      <h1>Create your account</h1>
      <div class="sub">Register to shop electronics</div>

      <?php if ($ok): ?><div class="msg ok"><?=e($ok)?></div><?php endif;?>
      <?php if ($err): ?><div class="msg err"><?=e($err)?></div><?php endif;?>

      <form method="post" novalidate>

        <div>
          <label>Full Name</label>
          <div class="field <?= $errors['name'] ? 'invalid' : '' ?>">
            <input name="name" value="<?=e($_POST['name']??'')?>" placeholder="Enter your full name">
          </div>
          <?php if($errors["name"]):?><div class="error"><?=e($errors["name"])?></div><?php endif;?>
        </div>

        <div class="row">

          <div>
            <label>Email</label>
            <div class="field <?= $errors['email'] ? 'invalid' : '' ?>">
              <input type="email" name="email" value="<?=e($_POST['email']??'')?>" placeholder="Enter your email">
            </div>
            <?php if($errors["email"]):?><div class="error"><?=e($errors["email"])?></div><?php endif;?>
          </div>

          <div>
            <label>Mobile No</label>
            <div class="field <?= $errors['mobile'] ? 'invalid' : '' ?>">
              <input type="tel" name="mobile" maxlength="10" value="<?=e($_POST['mobile']??'')?>" placeholder="Enter 10-digit mobile">
            </div>
            <?php if($errors["mobile"]):?><div class="error"><?=e($errors["mobile"])?></div><?php endif;?>
          </div>

        </div>

        <div class="hint">Email OR Mobile is required (at least one must be filled).</div>

        <div class="row">

          <div>
            <label>Password</label>
            <div class="field hasToggle <?= $errors['password'] ? 'invalid' : '' ?>">

              <input type="password" id="password" name="password" placeholder="Enter password">

              <button class="pwToggle" type="button" onclick="togglePassword('password','eye1','eyeoff1')">

                <svg id="eye1" fill="none" viewBox="0 0 24 24" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round"
                  d="M1.5 12s4.5-7.5 10.5-7.5S22.5 12 22.5 12s-4.5 7.5-10.5 7.5S1.5 12 1.5 12z"/>
                  <circle cx="12" cy="12" r="3"/>
                </svg>

                <svg id="eyeoff1" style="display:none" fill="none" viewBox="0 0 24 24" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round"
                  d="M3 3l18 18M10.5 10.5a3 3 0 004.2 4.2"/>
                </svg>

              </button>

            </div>
            <?php if($errors["password"]):?><div class="error"><?=e($errors["password"])?></div><?php endif;?>
          </div>

          <div>
            <label>Confirm Password</label>
            <div class="field hasToggle <?= $errors['confirm_password'] ? 'invalid' : '' ?>">

              <input type="password" id="cpassword" name="confirm_password" placeholder="Confirm password">

              <button class="pwToggle" type="button" onclick="togglePassword('cpassword','eye2','eyeoff2')">

                <svg id="eye2" fill="none" viewBox="0 0 24 24" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round"
                  d="M1.5 12s4.5-7.5 10.5-7.5S22.5 12 22.5 12s-4.5 7.5-10.5 7.5S1.5 12 1.5 12z"/>
                  <circle cx="12" cy="12" r="3"/>
                </svg>

                <svg id="eyeoff2" style="display:none" fill="none" viewBox="0 0 24 24" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round"
                  d="M3 3l18 18M10.5 10.5a3 3 0 004.2 4.2"/>
                </svg>

              </button>

            </div>
            <?php if($errors["confirm_password"]):?><div class="error"><?=e($errors["confirm_password"])?></div><?php endif;?>
          </div>

        </div>

        <div class="hint">
          Password must be at least 8 characters and include uppercase, lowercase, number and special character.
        </div>

        <button class="btn" type="submit">Create Account</button>

        <div class="bottom">
          Already registered? <a href="/demo_u1/sdp-electroshop/auth/login.php">Login</a>
        </div>

      </form>

    </div>
  </div>
</div>

<script>
function togglePassword(id,eye,eyeoff){
  const input=document.getElementById(id)
  const e=document.getElementById(eye)
  const eo=document.getElementById(eyeoff)

  if(input.type==="password"){
    input.type="text"
    e.style.display="none"
    eo.style.display="block"
  }else{
    input.type="password"
    e.style.display="block"
    eo.style.display="none"
  }
}
</script>

</body>
</html>