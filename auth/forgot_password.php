<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";

$err = "";
$ok  = "";
$devResetLink = "";

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$logoPath = "/demo_u1/sdp-electroshop/public/uploads/products/ElectroCart_logo.png";

function find_user_id_by_identity(mysqli $conn, string $identity): int {
  mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

  $identity = trim($identity);
  if ($identity === '') return 0;

  $isEmail = filter_var($identity, FILTER_VALIDATE_EMAIL);

  try {
    if ($isEmail) {
      $sql = "SELECT id FROM users WHERE email=? LIMIT 1";
      $stmt = $conn->prepare($sql);
      $stmt->bind_param("s", $identity);
    } else {
      $sql = "SELECT id FROM users WHERE mobile=? LIMIT 1";
      $stmt = $conn->prepare($sql);
      $stmt->bind_param("s", $identity);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    return $row ? (int)$row['id'] : 0;

  } catch (mysqli_sql_exception $ex) {
    // fallback if mobile column doesn't exist
    if (stripos($ex->getMessage(), 'Unknown column') !== false && stripos($ex->getMessage(), 'mobile') !== false) {
      if (!$isEmail) return 0;
      $sql2 = "SELECT id FROM users WHERE email=? LIMIT 1";
      $stmt2 = $conn->prepare($sql2);
      $stmt2->bind_param("s", $identity);
      $stmt2->execute();
      $res2 = $stmt2->get_result();
      $row2 = $res2->fetch_assoc();
      return $row2 ? (int)$row2['id'] : 0;
    }
    throw $ex;
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $identity = trim($_POST['identity'] ?? '');

  if ($identity === "") {
    $err = "Email or Mobile is required.";
  } else {
    $isEmail  = filter_var($identity, FILTER_VALIDATE_EMAIL);
    $isMobile = preg_match('/^[0-9]{8,15}$/', $identity);

    if (!$isEmail && !$isMobile) {
      $err = "Enter a valid Email OR Mobile (8 to 15 digits).";
    } else {
      try {
        $uid = find_user_id_by_identity($conn, $identity);

        if (!$uid) {
          $err = "No account found with this Email/Mobile.";
        } else {
          // ✅ create token + store hash (security)
          $token = bin2hex(random_bytes(32)); // 64 chars
          $tokenHash = hash('sha256', $token);

          // expire in 30 minutes
          $expiresAt = (new DateTime('+30 minutes'))->format('Y-m-d H:i:s');

          // optional: delete old tokens for this user
          $del = $conn->prepare("DELETE FROM password_resets WHERE user_id=?");
          $del->bind_param("i", $uid);
          $del->execute();

          $ins = $conn->prepare("INSERT INTO password_resets(user_id, token_hash, expires_at) VALUES(?,?,?)");
          $ins->bind_param("iss", $uid, $tokenHash, $expiresAt);
          $ins->execute();

          $ok = "Reset link generated. Please check your email (demo mode shows link below).";

          // ✅ demo link (on localhost show it)
          $devResetLink = "/demo_u1/sdp-electroshop/auth/reset_password.php?token=" . urlencode($token);
        }
      } catch (Throwable $t) {
        $err = "Error: " . $t->getMessage();
      }
    }
  }
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>ElectroCart • Forgot Password</title>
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
    .logoBox{
      width:86px;height:86px;border-radius:18px;background:#fff;border:1px solid var(--line);
      display:flex;align-items:center;justify-content:center;overflow:hidden;flex:0 0 auto;
    }
    .logoBox img{width:100%;height:100%;object-fit:contain;padding:0;display:block}
    h1{margin:0;font-size:20px;line-height:1.1}
    .sub{margin:4px 0 0;color:var(--muted);font-size:13px}
    form{display:grid; gap:12px; margin-top:10px}
    label{font-size:13px;color:var(--muted);display:block;margin-bottom:6px}
    .field{border:1px solid var(--line);border-radius:14px;background:#fff;overflow:hidden;transition:.15s}
    .field:focus-within{border-color:rgba(37,99,235,.55);box-shadow:0 0 0 4px rgba(37,99,235,.14)}
    input{width:100%;border:0;outline:0;padding:12px 12px;font-size:14.5px;background:transparent;color:var(--text)}
    .btn{
      cursor:pointer;border:0;border-radius:14px;padding:12px 14px;font-weight:700;color:#fff;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      transition:transform .12s ease,filter .12s ease;
    }
    .btn:hover{transform:translateY(-1px);filter:brightness(1.02)}
    .msg{border-radius:14px;padding:10px 12px;border:1px solid var(--line);background:#f9fafb;font-size:13.5px;margin-bottom:10px}
    .msg.ok{border-color:rgba(22,163,74,.30)} .msg.err{border-color:rgba(220,38,38,.30)}
    .msg.ok b{color:var(--good)} .msg.err b{color:var(--bad)}
    .hint{font-size:12.5px;color:var(--muted);margin-top:-6px}
    .bottom{margin-top:10px;font-size:13px;color:var(--muted)}
    a{color:var(--accent);text-decoration:none} a:hover{text-decoration:underline}
    .devlink{
      margin-top:8px;
      padding:10px 12px;
      border:1px dashed rgba(37,99,235,.35);
      border-radius:14px;
      background:#ffffff;
      font-size:13px;
      color:var(--muted);
      word-break:break-all;
    }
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
          <h1>Forgot your password?</h1>
          <div class="sub">Enter your email or mobile to reset it</div>
        </div>
      </div>

      <?php if ($ok): ?><div class="msg ok"><b>Success:</b> <?= e($ok) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

      <form method="post" autocomplete="off">
        <div>
          <label>Email or Mobile</label>
          <div class="field">
            <input name="identity" required value="<?= e($_POST['identity'] ?? '') ?>"
                   placeholder="you@example.com or 9876543210">
          </div>
        </div>

        <div class="hint">Mobile must be 8 to 15 digits. Email must be valid format.</div>

        <button class="btn" type="submit">Generate Reset Link</button>

        <div class="bottom">
          <span>Back to <a href="/demo_u1/sdp-electroshop/auth/login.php">Login</a></span>
        </div>
      </form>

      <?php if ($devResetLink): ?>
        <div class="devlink">
          <b>Demo Reset Link (localhost):</b><br>
          <a href="<?= e($devResetLink) ?>"><?= e($devResetLink) ?></a>
        </div>
      <?php endif; ?>

    </div>
  </div>
</body>
</html>
