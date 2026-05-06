<?php
// admin/company.php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

/* Safe escape helper */
if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

/* Show errors while developing (remove later if you want) */
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* CSRF */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];

/* Create table if not exists */
$conn->query("
  CREATE TABLE IF NOT EXISTS company_settings (
    id INT PRIMARY KEY,
    company_name VARCHAR(150) NOT NULL DEFAULT 'ElectroCart',
    legal_name VARCHAR(200) DEFAULT NULL,
    support_email VARCHAR(150) DEFAULT NULL,
    phone VARCHAR(40) DEFAULT NULL,
    website VARCHAR(200) DEFAULT NULL,
    address TEXT DEFAULT NULL,
    gst_no VARCHAR(60) DEFAULT NULL,
    upi_id VARCHAR(120) DEFAULT NULL,
    bank_name VARCHAR(120) DEFAULT NULL,
    bank_account VARCHAR(80) DEFAULT NULL,
    bank_ifsc VARCHAR(30) DEFAULT NULL,
    invoice_footer TEXT DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

/* Ensure single row exists (id=1) */
$check = $conn->query("SELECT id FROM company_settings WHERE id=1");
if ($check->num_rows === 0) {
  $conn->query("INSERT INTO company_settings (id, company_name) VALUES (1, 'ElectroCart')");
}

$msg = "";
$err = "";

/* Save changes */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $csrf = $_POST['csrf'] ?? '';
  if (!hash_equals($CSRF, $csrf)) {
    $err = "Invalid session token. Refresh and try again.";
  } else {
    $company_name  = trim($_POST['company_name'] ?? 'ElectroCart');
    $legal_name    = trim($_POST['legal_name'] ?? '');
    $support_email = trim($_POST['support_email'] ?? '');
    $phone         = trim($_POST['phone'] ?? '');
    $website       = trim($_POST['website'] ?? '');
    $address       = trim($_POST['address'] ?? '');
    $gst_no        = trim($_POST['gst_no'] ?? '');
    $upi_id        = trim($_POST['upi_id'] ?? '');
    $bank_name     = trim($_POST['bank_name'] ?? '');
    $bank_account  = trim($_POST['bank_account'] ?? '');
    $bank_ifsc     = trim($_POST['bank_ifsc'] ?? '');
    $invoice_footer= trim($_POST['invoice_footer'] ?? '');

    if ($company_name === '') $company_name = 'ElectroCart';

    if ($support_email !== '' && !filter_var($support_email, FILTER_VALIDATE_EMAIL)) {
      $err = "Support email is not valid.";
    } else {
      $st = $conn->prepare("
        UPDATE company_settings SET
          company_name=?,
          legal_name=?,
          support_email=?,
          phone=?,
          website=?,
          address=?,
          gst_no=?,
          upi_id=?,
          bank_name=?,
          bank_account=?,
          bank_ifsc=?,
          invoice_footer=?,
          updated_at=NOW()
        WHERE id=1
      ");
      $st->bind_param(
        "ssssssssssss",
        $company_name,
        $legal_name,
        $support_email,
        $phone,
        $website,
        $address,
        $gst_no,
        $upi_id,
        $bank_name,
        $bank_account,
        $bank_ifsc,
        $invoice_footer
      );
      $st->execute();
      $st->close();

      $msg = "Company settings saved successfully.";
    }
  }
}

/* Fetch current values */
$res = $conn->query("SELECT * FROM company_settings WHERE id=1 LIMIT 1");
$C = $res->fetch_assoc() ?: [];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Company Settings • Admin</title>

  <style>
    :root{
      --bg:#f6f8fc;
      --card:#ffffff;
      --text:#0f172a;
      --muted:#64748b;
      --line:#e5e7eb;
      --primary:#2563eb;
      --primary2:#7c3aed;
      --green:#16a34a;
      --red:#dc2626;
      --radius:18px;
      --shadow: 0 10px 30px rgba(2, 6, 23, .08);
    }
    *{box-sizing:border-box}
    body{
      margin:0;
      min-height:100vh;
      background: radial-gradient(900px 450px at 15% 10%, rgba(37,99,235,.10), transparent 55%),
                  radial-gradient(800px 460px at 85% 20%, rgba(124,58,237,.10), transparent 55%),
                  var(--bg);
      color:var(--text);
      font-family: system-ui, -apple-system, Segoe UI, Roboto, Ubuntu, Cantarell, "Helvetica Neue", Arial, sans-serif;
    }
    .topbar{
      position:sticky;
      top:0;
      z-index:5;
      background: rgba(246,248,252,.85);
      backdrop-filter: blur(10px);
      border-bottom:1px solid var(--line);
    }
    .topbar-inner{
      width:100%;
      padding:14px 18px;
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:14px;
    }
    .brand{display:flex;flex-direction:column;line-height:1.1}
    .brand b{font-size:16px; letter-spacing:.2px}
    .brand span{font-size:12px;color:var(--muted)}
    .right{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
    .btn{
      text-decoration:none;
      font-weight:900;
      padding:10px 12px;
      border-radius:12px;
      border:1px solid var(--line);
      background:#fff;
      color:var(--text);
      transition:.15s ease;
    }
    .btn:hover{transform:translateY(-1px); box-shadow:var(--shadow)}
    .wrap{max-width:1100px;margin:0 auto;padding:18px}
    .notice{
      margin:0 0 14px;
      padding:12px 14px;
      border-radius:14px;
      border:1px solid var(--line);
      background:#fff;
      box-shadow:var(--shadow);
      font-weight:900;
    }
    .ok{color:var(--green)}
    .bad{color:var(--red)}
    .grid{
      display:grid;
      grid-template-columns: 1fr 1fr;
      gap:14px;
    }
    .card{
      background:var(--card);
      border:1px solid var(--line);
      border-radius:var(--radius);
      box-shadow:var(--shadow);
      padding:14px;
    }
    .card h2{
      margin:0 0 10px;
      font-size:14px;
      color:var(--muted);
      font-weight:1000;
      text-transform:uppercase;
      letter-spacing:.6px;
    }
    label{
      display:block;
      font-size:12px;
      font-weight:1000;
      color:var(--muted);
      margin:10px 0 6px;
      text-transform:uppercase;
      letter-spacing:.6px;
    }
    input,textarea{
      width:100%;
      border:1px solid var(--line);
      border-radius:12px;
      padding:10px 12px;
      background:#fff;
      font-weight:800;
      outline:none;
      color:var(--text);
    }
    textarea{min-height:90px; resize:vertical}
    .savebar{
      display:flex;
      gap:10px;
      justify-content:flex-end;
      align-items:center;
      margin-top:12px;
    }
    .save{
      cursor:pointer;
      font-weight:1000;
      padding:10px 14px;
      border-radius:12px;
      border:1px solid rgba(37,99,235,.25);
      background:linear-gradient(90deg, rgba(37,99,235,.14), rgba(124,58,237,.12));
      color:var(--text);
      transition:.15s ease;
    }
    .save:hover{transform:translateY(-1px); box-shadow:var(--shadow)}
    .pill{
      padding:8px 10px;
      border:1px solid var(--line);
      border-radius:999px;
      background:#fff;
      color:var(--muted);
      font-size:13px;
      font-weight:800;
    }
    @media (max-width: 900px){
      .grid{grid-template-columns: 1fr}
    }
  </style>
</head>
<body>

  <div class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <b>ElectroCart • Company</b>
        <span>Update store & invoice details</span>
      </div>
      <div class="right">
        <span class="pill">Updated: <b style="color:var(--text)"><?= e($C['updated_at'] ?? '-') ?></b></span>
        <a class="btn" href="/demo_u1/sdp-electroshop/admin/dashboard.php">← Dashboard</a>
        <a class="btn" href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
      </div>
    </div>
  </div>

  <div class="wrap">
    <?php if ($msg): ?><div class="notice ok">✅ <?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="notice bad">❌ <?= e($err) ?></div><?php endif; ?>

    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($CSRF) ?>"/>

      <div class="grid">
        <div class="card">
          <h2>Basic Details</h2>

          <label>Company Name (display)</label>
          <input name="company_name" value="<?= e($C['company_name'] ?? '') ?>" placeholder="ElectroCart"/>

          <label>Legal Name (optional)</label>
          <input name="legal_name" value="<?= e($C['legal_name'] ?? '') ?>" placeholder="ElectroCart Pvt Ltd"/>

          <label>Support Email</label>
          <input name="support_email" value="<?= e($C['support_email'] ?? '') ?>" placeholder="support@yourstore.com"/>

          <label>Phone</label>
          <input name="phone" value="<?= e($C['phone'] ?? '') ?>" placeholder="+91 9XXXXXXXXX"/>

          <label>Website</label>
          <input name="website" value="<?= e($C['website'] ?? '') ?>" placeholder="https://yourstore.com"/>

          <label>Address</label>
          <textarea name="address" placeholder="Full address..."><?= e($C['address'] ?? '') ?></textarea>
        </div>

        <div class="card">
          <h2>Billing / Payment</h2>

          <label>GST Number</label>
          <input name="gst_no" value="<?= e($C['gst_no'] ?? '') ?>" placeholder="22AAAAA0000A1Z5"/>

          <label>UPI ID</label>
          <input name="upi_id" value="<?= e($C['upi_id'] ?? '') ?>" placeholder="yourupi@bank"/>

          <label>Bank Name</label>
          <input name="bank_name" value="<?= e($C['bank_name'] ?? '') ?>" placeholder="HDFC Bank"/>

          <label>Bank Account No.</label>
          <input name="bank_account" value="<?= e($C['bank_account'] ?? '') ?>" placeholder="1234567890"/>

          <label>IFSC</label>
          <input name="bank_ifsc" value="<?= e($C['bank_ifsc'] ?? '') ?>" placeholder="HDFC0001234"/>

          <label>Invoice Footer Note</label>
          <textarea name="invoice_footer" placeholder="Example: Thank you for shopping with us. Returns accepted within 7 days.">
<?= e($C['invoice_footer'] ?? '') ?></textarea>

          <div class="savebar">
            <button class="save" type="submit">Save Settings</button>
          </div>
        </div>
      </div>

    </form>
  </div>
</body>
</html>
