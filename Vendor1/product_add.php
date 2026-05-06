<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }

$vendor_id = (int)$_SESSION['uid'];
$err = "";
$msg = "";

// Fetch active categories
$cats = $conn->query("SELECT id, name FROM categories WHERE is_active=1 ORDER BY name ASC");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $name = trim($_POST['name'] ?? '');
  $brand = trim($_POST['brand'] ?? '');
  $category_id = (int)($_POST['category_id'] ?? 0);
  $description = trim($_POST['description'] ?? '');
  $price = (float)($_POST['price'] ?? 0);
  $stock = (int)($_POST['stock_qty'] ?? 0);
  $status = (($_POST['status'] ?? 'active') === 'inactive') ? 'inactive' : 'active';

  if ($name === '' || $category_id <= 0 || $price <= 0) {
    $err = "Name, Category, Price are required (Price must be > 0).";
  } elseif ($stock < 0) {
    $err = "Stock cannot be negative.";
  } else {
    $image_path = null;

    if (!empty($_FILES['image']['name'])) {
      $allowed = ['image/jpeg','image/png','image/webp'];
      $type = $_FILES['image']['type'] ?? '';
      $size = (int)($_FILES['image']['size'] ?? 0);
      $tmp  = $_FILES['image']['tmp_name'] ?? '';

      if (!in_array($type, $allowed, true)) {
        $err = "Only JPG, PNG, WEBP images allowed.";
      } elseif ($size > 2 * 1024 * 1024) {
        $err = "Image too large. Max 2MB.";
      } elseif (!is_uploaded_file($tmp)) {
        $err = "Upload failed. Try again.";
      } else {
        $ext = ($type === 'image/png') ? 'png' : (($type === 'image/webp') ? 'webp' : 'jpg');
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '-', strtolower($name));
        $fname = "p{$vendor_id}-{$safe}-" . time() . "." . $ext;

        $destDir = __DIR__ . "/../public/uploads/products";
        if (!is_dir($destDir)) mkdir($destDir, 0777, true);

        $destPath = $destDir . "/" . $fname;

        if (!move_uploaded_file($tmp, $destPath)) {
          $err = "Could not save image. Check folder permissions.";
        } else {
          // keep same style you use in project
          $image_path = "public/uploads/products/" . $fname;
        }
      }
    }

    if ($err === "") {
      // ✅ vendor products always go to admin approval first
      $approval_status = "pending";

      $stmt = $conn->prepare("
        INSERT INTO products(vendor_id,category_id,name,brand,description,price,stock_qty,status,image_path,approval_status)
        VALUES(?,?,?,?,?,?,?,?,?,?)
      ");
      // i i s s s d i s s s
      $stmt->bind_param(
        "iisssdisss",
        $vendor_id, $category_id, $name, $brand, $description, $price, $stock, $status, $image_path, $approval_status
      );
      $stmt->execute();

      $msg = "Product submitted successfully. Waiting for admin approval.";
    }
  }
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Vendor • Add Product</title>
  <style>
    /* ✅ LIGHT BACKGROUND (NO structure change) */
    :root{
      --bg1:#f6f8ff;--bg2:#eef3ff;
      --text:rgba(12,20,40,.92);
      --muted:rgba(12,20,40,.62);
      --line:rgba(20,40,90,.14);
      --accent:#2563eb;--accent2:#7c3aed;
      --good:#22c55e;--bad:#ef4444;
      --r:22px;--shadow:0 20px 60px rgba(10,20,40,.18);

      /* form tones */
      --fieldBg: rgba(255,255,255,.75);
      --fieldBg2: rgba(255,255,255,.92);
      --fieldBorder: rgba(20,40,90,.16);
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background:
        radial-gradient(900px 500px at 15% 20%, rgba(37,99,235,.14), transparent 60%),
        radial-gradient(800px 520px at 85% 25%, rgba(124,58,237,.12), transparent 60%),
        linear-gradient(180deg,var(--bg1),var(--bg2));
    }
    .wrap{max-width:1100px;margin:0 auto;padding:22px 16px 40px}
    .topbar{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.78);backdrop-filter:blur(14px);box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards;
    }
    .brand{display:flex;gap:12px;align-items:center}
    .logo{
      width:44px;height:44px;border-radius:14px;
      background:radial-gradient(circle at 30% 30%, rgba(37,99,235,.95), rgba(124,58,237,.45));
      box-shadow:0 12px 30px rgba(37,99,235,.18)
    }
    .navlinks{display:flex;gap:10px;flex-wrap:wrap}
    .navlinks a{
      text-decoration:none;color:var(--text);opacity:.9;
      padding:10px 12px;border:1px solid rgba(20,40,90,.14);
      border-radius:999px;background:rgba(255,255,255,.70);
      transition:transform .15s ease, opacity .15s ease;
    }
    .navlinks a:hover{opacity:1;transform:translateY(-1px)}

    .card{
      margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.82), rgba(255,255,255,.70));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);
      padding:16px;transform:translateY(10px);opacity:0;animation:rise .6s .06s ease forwards;
    }
    .muted{color:var(--muted)}
    form{display:grid;gap:10px;margin-top:12px}
    .row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    @media(max-width:820px){.row{grid-template-columns:1fr}}

    .field{
      border-radius:16px;border:1px solid var(--fieldBorder);
      background:var(--fieldBg);
      overflow:hidden;
      transition:border .2s ease, transform .2s ease, box-shadow .2s ease, background .2s ease;
    }
    .field:focus-within{
      border-color: rgba(37,99,235,.45);
      background: var(--fieldBg2);
      transform: translateY(-1px);
      box-shadow: 0 0 0 5px rgba(37,99,235,.10);
    }

    input, textarea, select{
      width:100%;
      border:0; outline:0;
      background:transparent;
      color:var(--text);
      padding:14px 14px;
      font-size:14.5px;
      font-family:inherit;
    }
    textarea{min-height:110px;resize:vertical}

    select{
      -webkit-appearance:none;
      -moz-appearance:none;
      appearance:none;
      background-color:transparent;
      color:var(--text);
      cursor:pointer;
    }
    option{
      background:#ffffff;
      color:rgba(12,20,40,.92);
    }

    .selectWrap{position:relative}
    .selectWrap:after{
      content:"";
      position:absolute;
      right:14px;top:50%;
      width:10px;height:10px;
      border-right:2px solid rgba(12,20,40,.55);
      border-bottom:2px solid rgba(12,20,40,.55);
      transform: translateY(-60%) rotate(45deg);
      pointer-events:none;
      opacity:.9;
    }
    .selectWrap select{padding-right:42px}

    .btn{
      cursor:pointer;border:0;padding:12px 14px;border-radius:18px;font-weight:900;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));
      color:#fff;text-decoration:none;display:inline-flex;align-items:center;gap:10px;justify-content:center;
    }
    .btn:hover{transform:translateY(-2px);filter:brightness(1.06)}
    .btn.ghost{
      background:rgba(255,255,255,.70);color:var(--text);
      border:1px solid rgba(20,40,90,.14);font-weight:800;
    }
    .msg{
      margin-top:12px;border-radius:16px;padding:12px 12px;
      border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.72);font-size:13.5px
    }
    .msg.ok{border-color:rgba(34,197,94,.30)}
    .msg.err{border-color:rgba(239,68,68,.30)}
    .msg.ok b{color:var(--good)}
    .msg.err b{color:var(--bad)}
    .preview{display:flex;gap:12px;align-items:center;margin-top:10px}
    .thumb{
      width:76px;height:76px;border-radius:22px;object-fit:cover;
      border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.70)
    }
    @keyframes rise{to{transform:translateY(0);opacity:1}}
  </style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div class="brand">
      <div class="logo"></div>
      <div><b>ElectroCart • Vendor</b><br><small class="muted">Add Product</small></div>
    </div>
    <div class="navlinks">
      <a href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/vendor/products.php">Products</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <h2 style="margin:0 0 6px">Add a product</h2>
    <div class="muted">Select dropdowns are now fully readable.</div>

    <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

    <form method="post" enctype="multipart/form-data" autocomplete="off">
      <div class="row">
        <div>
          <label class="muted">Product Name *</label>
          <div class="field"><input name="name" required placeholder="e.g. Samsung Galaxy S24"></div>
        </div>
        <div>
          <label class="muted">Brand</label>
          <div class="field"><input name="brand" placeholder="e.g. Samsung"></div>
        </div>
      </div>

      <div class="row">
        <div>
          <label class="muted">Category *</label>
          <div class="field selectWrap">
            <select name="category_id" required>
              <option value="">Select category</option>
              <?php while($c = $cats->fetch_assoc()): ?>
                <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
              <?php endwhile; ?>
            </select>
          </div>
        </div>

        <div>
          <label class="muted">Status</label>
          <div class="field selectWrap">
            <select name="status">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
        </div>
      </div>

      <div class="row">
        <div>
          <label class="muted">Price (₹) *</label>
          <div class="field"><input name="price" required type="number" step="0.01" min="0.01" placeholder="e.g. 69999"></div>
        </div>
        <div>
          <label class="muted">Stock Qty *</label>
          <div class="field"><input name="stock_qty" required type="number" min="0" step="1" placeholder="e.g. 15"></div>
        </div>
      </div>

      <div>
        <label class="muted">Description</label>
        <div class="field"><textarea name="description" placeholder="Key features, warranty, specs..."></textarea></div>
      </div>

      <div>
        <label class="muted">Product Image (optional, max 2MB)</label>
        <div class="field"><input id="img" type="file" name="image" accept="image/png,image/jpeg,image/webp"></div>
        <div class="preview">
          <img id="prev" class="thumb" alt="">
          <div class="muted">Preview updates instantly.</div>
        </div>
      </div>

      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:8px">
        <button class="btn" type="submit">Save Product</button>
        <a class="btn ghost" href="/demo_u1/sdp-electroshop/vendor/products.php">Back</a>
      </div>
    </form>
  </div>
</div>

<script>
  const img = document.getElementById('img');
  const prev = document.getElementById('prev');
  prev.style.display = "none";

  img.addEventListener('change', () => {
    const f = img.files && img.files[0];
    if (!f) { prev.style.display="none"; return; }
    const url = URL.createObjectURL(f);
    prev.src = url;
    prev.style.display = "block";
  });
</script>
</body>
</html>
