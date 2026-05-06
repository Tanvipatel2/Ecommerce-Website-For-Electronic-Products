<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

$err = "";
$ok  = "";

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}
$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";

$token = trim($_GET['token'] ?? '');
if ($token === '') {
  $err = "Invalid or missing token.";
}

function get_reset_row(mysqli $conn, string $token): ?array {
  mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
  $tokenHash = hash('sha256', $token);

  $sql = "SELECT id, user_id, expires_at FROM password_resets WHERE token_hash=? LIMIT 1";
  $stmt = $conn->prepare($sql);
  $stmt->bind_param("s", $tokenHash);
  $stmt->execute();
  $res = $stmt->get_result();
  $row = $res->fetch_assoc();
  return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $token = trim($_POST['token'] ?? '');
  $pass  = $_POST['password'] ?? '';
  $cpass = $_POST['confirm_password'] ?? '';

  if ($token === '') {
    $err = "Invalid token.";
  } elseif (strlen($pass) < 6) {
    $err = "Password must be at least 6 characters.";
  } elseif ($pass !== $cpass) {
    $err = "Password and Confirm Password do not match.";
  } else {
    try {
      $row = get_reset_row($conn, $token);
      if (!$row) {
        $err = "Reset link is invalid or already used.";
      } else {
        $expires = strtotime($row['expires_at']);
        if ($expires < time()) {
          $err = "Reset link has expired. Please generate a new one.";
        } else {
          $uid = (int)$row['user_id'];
          $hash = password_hash($pass, PASSWORD_DEFAULT);

          $up = $conn->prepare("UPDATE users SET password_hash=? WHERE id=?");
          $up->bind_param("si", $hash, $uid);
          $up->execute();

          $del = $conn->prepare("DELETE FROM password_resets WHERE user_id=?");
          $del->bind_param("i", $uid);
          $del->execute();

          $ok = "Password updated successfully. You can login now.";
        }
      }
    } catch (Throwable $t) {
      $err = "Error: " . $t->getMessage();
    }
  }
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>ElectroCart • Reset Password</title>
  <style>
    :root{
      --bg:#f6f7fb; --card:#ffffff; --text:#111827; --muted:#6b7280; --line:#e5e7eb;
      --accent:#2563eb; --accent2:#06b6d4; --good:#16a34a; --bad:#dc2626;
      --r:18px; --shadow: 0 18px 40px rgba(17,24,39,.10);
    }
    *{box-sizing:border-box}
    body{
      margin:0; min-height:100vh; display:flex; justify-content:center; align-items:center;
      padding:24px 14px;
      font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, Arial;
      background:
        radial-gradient(900px 500px at 10% 15%, rgba(37,99,235,.12), transparent 60%),
        radial-gradient(900px 500px at 90% 10%, rgba(6,182,212,.10), transparent 60%),
        var(--bg);
      color:var(--text);
    }
    .wrap{width:100%; max-width:540px;}
    .card{background:var(--card); border:1px solid var(--line); border-radius:var(--r); box-shadow:var(--shadow); padding:22px;}
    .top{display:flex; align-items:center; gap:14px; margin-bottom:14px;}
    .logoBox{width:86px;height:86px;border-radius:18px;background:#fff;border:1px solid var(--line);display:flex;align-items:center;justify-content:center;overflow:hidden;flex:0 0 auto;}
    .logoBox img{width:100%;height:100%;object-fit:contain;padding:0;display:block}
    h1{margin:0;font-size:20px;line-height:1.1}
    .sub{margin:4px 0 0;color:var(--muted);font-size:13px}
    form{display:grid; gap:12px; margin-top:10px}
    label{font-size:13px;color:var(--muted);display:block;margin-bottom:6px}
    .field{border:1px solid var(--line);border-radius:14px;background:#fff;overflow:hidden;transition:.15s}
    .field:focus-within{border-color:rgba(37,99,235,.55);box-shadow:0 0 0 4px rgba(37,99,235,.14)}
    input{width:100%;border:0;outline:0;padding:12px 12px;font-size:14.5px;background:transparent;color:var(--text)}
    .row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    @media (max-width:560px){.row{grid-template-columns:1fr}}
    .btn{cursor:pointer;border:0;border-radius:14px;padding:12px 14px;font-weight:700;color:#fff;background:linear-gradient(90deg,var(--accent),var(--accent2));transition:transform .12s ease,filter .12s ease;}
    .btn:hover{transform:translateY(-1px);filter:brightness(1.02)}
    .msg{border-radius:14px;padding:10px 12px;border:1px solid var(--line);background:#f9fafb;font-size:13.5px;margin-bottom:10px}
    .msg.ok{border-color:rgba(22,163,74,.30)} .msg.err{border-color:rgba(220,38,38,.30)}
    .msg.ok b{color:var(--good)} .msg.err b{color:var(--bad)}
    .bottom{margin-top:10px;font-size:13px;color:var(--muted)}
    a{color:var(--accent);text-decoration:none} a:hover{text-decoration:underline}
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <div class="top">
        <div class="logoBox">
          <img src="<?= e($logoPath) ?>" alt="ElectroCart Logo" onerror="this.style.display='none'">
        </div>
        <div>
          <h1>Reset password</h1>
          <div class="sub">Create a new password</div>
        </div>
      </div>

      <?php if ($ok): ?><div class="msg ok"><b>Success:</b> <?= e($ok) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

      <?php if (!$ok): ?>
      <form method="post" autocomplete="off">
        <input type="hidden" name="token" value="<?= e($token) ?>">

        <div class="row">
          <div>
            <label>New Password</label>
            <div class="field">
              <input type="password" name="password" required placeholder="Min 6 characters">
            </div>
          </div>
          <div>
            <label>Confirm Password</label>
            <div class="field">
              <input type="password" name="confirm_password" required placeholder="Re-enter password">
            </div>
          </div>
        </div>

        <button class="btn" type="submit">Update Password</button>

        <div class="bottom">
          <span>Back to <a href="/demo_u1/sdp-electroshop/auth/login.php">Login</a></span>
        </div>
      </form>
      <?php endif; ?>

    </div>
  </div>
</body>
</html>
