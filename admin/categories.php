<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$msg = "";
$err = "";

$q = trim($_GET['q'] ?? '');
$edit_id = (int)($_GET['edit'] ?? 0);

// Add category
if (isset($_POST['add_category'])) {
  $name = trim($_POST['name'] ?? '');
  if ($name === '') {
    $err = "Category name is required.";
  } else {
    $stmt = $conn->prepare("INSERT INTO categories(name,is_active) VALUES(?,1)");
    try {
      $stmt->bind_param("s", $name);
      $stmt->execute();
      $msg = "Category added successfully.";
    } catch (mysqli_sql_exception $ex) {
      if (str_contains($ex->getMessage(), "Duplicate")) $err = "Category already exists.";
      else $err = "DB Error: " . $ex->getMessage();
    }
  }
}

// Update category
if (isset($_POST['update_category'])) {
  $id = (int)($_POST['id'] ?? 0);
  $name = trim($_POST['name'] ?? '');
  $is_active = (int)($_POST['is_active'] ?? 1);

  if ($id <= 0 || $name === '') {
    $err = "Invalid update request.";
  } else {
    $stmt = $conn->prepare("UPDATE categories SET name=?, is_active=? WHERE id=?");
    try {
      $stmt->bind_param("sii", $name, $is_active, $id);
      $stmt->execute();
      $msg = "Category updated.";
      $edit_id = 0;
    } catch (mysqli_sql_exception $ex) {
      if (str_contains($ex->getMessage(), "Duplicate")) $err = "Another category with this name already exists.";
      else $err = "DB Error: " . $ex->getMessage();
    }
  }
}

// Toggle active
if (isset($_POST['toggle_active'])) {
  $id = (int)($_POST['id'] ?? 0);
  $new = (int)($_POST['new'] ?? 1);
  if ($id > 0) {
    $stmt = $conn->prepare("UPDATE categories SET is_active=? WHERE id=?");
    $stmt->bind_param("ii", $new, $id);
    $stmt->execute();
    $msg = "Status updated.";
  }
}

// Delete category (only if not used)
if (isset($_POST['delete_category'])) {
  $id = (int)($_POST['id'] ?? 0);
  if ($id > 0) {
    $chk = $conn->prepare("SELECT COUNT(*) c FROM products WHERE category_id=?");
    $chk->bind_param("i", $id);
    $chk->execute();
    $c = (int)$chk->get_result()->fetch_assoc()['c'];

    if ($c > 0) {
      $err = "Cannot delete: this category is used by $c product(s).";
    } else {
      $del = $conn->prepare("DELETE FROM categories WHERE id=?");
      $del->bind_param("i", $id);
      $del->execute();
      $msg = "Category deleted.";
    }
  }
}

// Stats
$stat_total  = (int)$conn->query("SELECT COUNT(*) c FROM categories")->fetch_assoc()['c'];
$stat_active = (int)$conn->query("SELECT COUNT(*) c FROM categories WHERE is_active=1")->fetch_assoc()['c'];

// Fetch categories (search)
if ($q !== '') {
  $like = "%".$q."%";
  $stmt = $conn->prepare("SELECT c.*,
    (SELECT COUNT(*) FROM products p WHERE p.category_id=c.id) AS product_count
    FROM categories c
    WHERE c.name LIKE ?
    ORDER BY c.id DESC");
  $stmt->bind_param("s", $like);
  $stmt->execute();
  $rows = $stmt->get_result();
} else {
  $rows = $conn->query("SELECT c.*,
    (SELECT COUNT(*) FROM products p WHERE p.category_id=c.id) AS product_count
    FROM categories c
    ORDER BY c.id DESC");
}

// Edit data
$edit = null;
if ($edit_id > 0) {
  $st = $conn->prepare("SELECT * FROM categories WHERE id=? LIMIT 1");
  $st->bind_param("i", $edit_id);
  $st->execute();
  $edit = $st->get_result()->fetch_assoc();
  if (!$edit) $edit_id = 0;
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Admin • Categories</title>
  <style>
    :root{
      --bg:#f6f8fc;
      --card:#ffffff;
      --text:#0f172a;
      --muted:#64748b;
      --line:#e5e7eb;

      --primary:#2563eb;
      --primary2:#7c3aed;

      --ok:#16a34a;
      --bad:#dc2626;
      --warn:#b45309;

      --r:18px;
      --shadow:0 10px 28px rgba(2,6,23,.08);
    }
    *{box-sizing:border-box}
    body{
      margin:0; min-height:100vh;
      font-family: system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
      color:var(--text);
      background:
        radial-gradient(900px 450px at 15% 10%, rgba(37,99,235,.10), transparent 55%),
        radial-gradient(800px 460px at 85% 20%, rgba(124,58,237,.10), transparent 55%),
        var(--bg);
    }

    /* FULL SPACE */
    .wrap{
      width:100%;
      padding:18px;
    }

    /* Topbar */
    .topbar{
      display:flex; align-items:center; justify-content:space-between;
      gap:12px; flex-wrap:wrap;
      background:rgba(255,255,255,.75);
      border:1px solid var(--line);
      border-radius:var(--r);
      padding:14px 14px;
      backdrop-filter: blur(10px);
      box-shadow: var(--shadow);
      position:sticky; top:12px; z-index:10;
    }
    .brand{
      display:flex; align-items:center; gap:12px;
    }
    .logo{
      width:44px; height:44px; border-radius:14px;
      background: linear-gradient(135deg, rgba(37,99,235,.9), rgba(124,58,237,.65));
      box-shadow: 0 14px 30px rgba(37,99,235,.18);
    }
    .brand b{display:block; font-size:16px; letter-spacing:.2px}
    .brand small{color:var(--muted)}
    .navlinks{
      display:flex; gap:10px; flex-wrap:wrap;
    }
    .navlinks a{
      text-decoration:none;
      color:var(--text);
      font-weight:800;
      font-size:13px;
      padding:10px 12px;
      border-radius:999px;
      border:1px solid var(--line);
      background:#fff;
      transition:.15s ease;
    }
    .navlinks a:hover{transform:translateY(-1px); box-shadow:var(--shadow)}
    .navlinks a.active{
      border-color: rgba(37,99,235,.35);
      background: linear-gradient(90deg, rgba(37,99,235,.10), rgba(124,58,237,.10));
    }

    /* Layout */
    .grid{
      display:grid;
      grid-template-columns: 420px 1fr;
      gap:16px;
      margin-top:16px;
      align-items:start;
    }
    @media(max-width:1050px){
      .grid{grid-template-columns:1fr}
    }

    .card{
      background:rgba(255,255,255,.85);
      border:1px solid var(--line);
      border-radius:var(--r);
      box-shadow:var(--shadow);
      padding:16px;
      backdrop-filter: blur(10px);
    }
    h2{margin:0 0 6px;font-size:18px}
    .muted{color:var(--muted); font-size:13px}

    .kpi{
      display:grid;
      grid-template-columns: repeat(3, minmax(0,1fr));
      gap:10px;
      margin-top:12px;
    }
    @media(max-width:520px){.kpi{grid-template-columns:1fr}}

    .box{
      border:1px solid var(--line);
      border-radius:14px;
      padding:12px;
      background:#fff;
    }
    .box span{color:var(--muted);font-size:12px;font-weight:800}
    .box b{display:block;font-size:20px;margin-top:4px}

    form{display:grid; gap:10px; margin-top:12px}
    label{font-size:12px;color:var(--muted);font-weight:800}
    .field{
      border:1px solid var(--line);
      background:#fff;
      border-radius:14px;
      overflow:hidden;
      transition:.15s ease;
    }
    .field:focus-within{
      border-color: rgba(37,99,235,.35);
      box-shadow: 0 0 0 5px rgba(37,99,235,.10);
      transform: translateY(-1px);
    }
    input, select{
      width:100%;
      border:0;
      outline:0;
      background:transparent;
      padding:13px 14px;
      font-size:14px;
      color:var(--text);
    }

    .btnrow{display:flex; gap:10px; flex-wrap:wrap; margin-top:6px}
    .btn{
      cursor:pointer;
      border:0;
      padding:11px 14px;
      border-radius:14px;
      font-weight:900;
      letter-spacing:.2px;
      transition:.15s ease;
      text-decoration:none;
      display:inline-flex;
      align-items:center;
      justify-content:center;
      gap:8px;
    }
    .btn.primary{
      background: linear-gradient(90deg, var(--primary), var(--primary2));
      color:#fff;
      box-shadow: 0 12px 22px rgba(37,99,235,.18);
    }
    .btn.primary:hover{transform:translateY(-2px); filter:brightness(1.03)}
    .btn.ghost{
      background:#fff;
      color:var(--text);
      border:1px solid var(--line);
      font-weight:800;
    }
    .btn.ghost:hover{transform:translateY(-1px); box-shadow:var(--shadow)}
    .btn.warn{
      background: rgba(180,83,9,.10);
      border:1px solid rgba(180,83,9,.25);
      color: var(--warn);
      font-weight:900;
    }
    .btn.danger{
      background: rgba(220,38,38,.10);
      border:1px solid rgba(220,38,38,.25);
      color: var(--bad);
      font-weight:900;
    }

    .msg{
      margin-top:12px;
      border-radius:14px;
      padding:12px;
      border:1px solid var(--line);
      background:#fff;
      font-size:13.5px;
    }
    .msg.ok{border-color: rgba(22,163,74,.25)}
    .msg.err{border-color: rgba(220,38,38,.25)}
    .msg.ok b{color:var(--ok)}
    .msg.err b{color:var(--bad)}

    .searchRow{
      display:flex;
      gap:10px;
      flex-wrap:wrap;
      align-items:center;
      justify-content:space-between;
      margin-bottom:10px;
    }
    .searchRow form{
      margin:0;
      display:flex;
      gap:10px;
      flex-wrap:wrap;
      align-items:center;
    }

    .tableWrap{
      margin-top:12px;
      border:1px solid var(--line);
      border-radius:14px;
      overflow:auto;
      background:#fff;
    }
    table{width:100%; border-collapse:collapse; min-width:720px}
    th, td{
      padding:12px 12px;
      border-bottom:1px solid var(--line);
      text-align:left;
      font-size:14px;
    }
    th{
      font-size:12px;
      letter-spacing:.4px;
      text-transform:uppercase;
      color:var(--muted);
      background: rgba(15,23,42,.03);
    }
    tr:hover td{background: rgba(15,23,42,.02)}

    .chip{
      display:inline-flex;
      align-items:center;
      gap:8px;
      padding:8px 10px;
      border-radius:999px;
      font-size:12.5px;
      border:1px solid var(--line);
      background:#fff;
      font-weight:800;
      color:var(--muted);
    }
    .dot{width:8px;height:8px;border-radius:50%}
    .dot.on{background:var(--ok); box-shadow:0 0 10px rgba(22,163,74,.25)}
    .dot.off{background:var(--bad); box-shadow:0 0 10px rgba(220,38,38,.25)}

    .actions{display:flex; gap:8px; flex-wrap:wrap}
  </style>
</head>
<body>
<div class="wrap">

  <div class="topbar">
    <div class="brand">
      <div class="logo"></div>
      <div>
        <b>ElectroCart • Admin</b>
        <small>Categories</small>
      </div>
    </div>

    <div class="navlinks">
      <a href="/demo_u1/sdp-electroshop/admin/dashboard.php">Dashboard</a>
      <a class="active" href="/demo_u1/sdp-electroshop/admin/categories.php">Categories</a>
      <a href="/demo_u1/sdp-electroshop/admin/vendors.php">Vendors</a>
      <a href="/demo_u1/sdp-electroshop/admin/coupons.php">Coupons</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="grid">

    <!-- LEFT: Add/Edit -->
    <div class="card">
      <h2><?= $edit_id ? "Edit Category" : "Add Category" ?></h2>
      <div class="muted">Create clean categories like “Mobiles”, “Laptops”, “Headphones”.</div>

      <div class="kpi">
        <div class="box"><span>Total</span><b><?= (int)$stat_total ?></b></div>
        <div class="box"><span>Active</span><b><?= (int)$stat_active ?></b></div>
        <div class="box"><span>Inactive</span><b><?= (int)($stat_total - $stat_active) ?></b></div>
      </div>

      <?php if ($msg): ?>
        <div class="msg ok"><b>Done:</b> <?= e($msg) ?></div>
      <?php endif; ?>
      <?php if ($err): ?>
        <div class="msg err"><b>Error:</b> <?= e($err) ?></div>
      <?php endif; ?>

      <?php if ($edit_id && $edit): ?>
        <form method="post">
          <input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"/>

          <div>
            <label>Category Name</label>
            <div class="field">
              <input name="name" value="<?= e($edit['name']) ?>" required placeholder="e.g. Mobiles"/>
            </div>
          </div>

          <div>
            <label>Status</label>
            <div class="field">
              <select name="is_active">
                <option value="1" <?= ((int)$edit['is_active']===1?'selected':'') ?>>Active</option>
                <option value="0" <?= ((int)$edit['is_active']===0?'selected':'') ?>>Inactive</option>
              </select>
            </div>
          </div>

          <div class="btnrow">
            <button class="btn primary" type="submit" name="update_category">Update</button>
            <a class="btn ghost" href="/demo_u1/sdp-electroshop/admin/categories.php">Cancel</a>
          </div>
        </form>
      <?php else: ?>
        <form method="post">
          <div>
            <label>Category Name</label>
            <div class="field">
              <input name="name" required placeholder="e.g. Mobiles"/>
            </div>
          </div>

          <div class="btnrow">
            <button class="btn primary" type="submit" name="add_category">Add Category</button>
          </div>
        </form>
      <?php endif; ?>
    </div>

    <!-- RIGHT: List -->
    <div class="card">
      <div class="searchRow">
        <div>
          <h2 style="margin:0">Category List</h2>
          <div class="muted">Search, activate/deactivate, edit, delete (safe).</div>
        </div>

        <form method="get">
          <div class="field" style="min-width:260px">
            <input name="q" value="<?= e($q) ?>" placeholder="Search category..."/>
          </div>
          <button class="btn ghost" type="submit">Search</button>
          <a class="btn ghost" href="/demo_u1/sdp-electroshop/admin/categories.php">Reset</a>
        </form>
      </div>

      <div class="tableWrap">
        <table>
          <thead>
            <tr>
              <th style="width:80px">ID</th>
              <th>Name</th>
              <th style="width:160px">Status</th>
              <th style="width:120px">Products</th>
              <th style="width:340px">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php
              $hasRows = false;
              while ($c = $rows->fetch_assoc()):
                $hasRows = true;
            ?>
              <tr>
                <td><?= (int)$c['id'] ?></td>
                <td style="font-weight:900"><?= e($c['name']) ?></td>
                <td>
                  <?php if ((int)$c['is_active'] === 1): ?>
                    <span class="chip"><span class="dot on"></span> Active</span>
                  <?php else: ?>
                    <span class="chip"><span class="dot off"></span> Inactive</span>
                  <?php endif; ?>
                </td>
                <td><?= (int)$c['product_count'] ?></td>
                <td>
                  <div class="actions">
                    <a class="btn ghost" href="/demo_u1/sdp-electroshop/admin/categories.php?edit=<?= (int)$c['id'] ?>">Edit</a>

                    <form method="post" style="display:inline">
                      <input type="hidden" name="id" value="<?= (int)$c['id'] ?>"/>
                      <input type="hidden" name="new" value="<?= ((int)$c['is_active']===1?0:1) ?>"/>
                      <button class="btn warn" type="submit" name="toggle_active">
                        <?= ((int)$c['is_active']===1 ? "Deactivate" : "Activate") ?>
                      </button>
                    </form>

                    <form method="post" style="display:inline"
                          onsubmit="return confirm('Delete category? Only allowed if no products use it.');">
                      <input type="hidden" name="id" value="<?= (int)$c['id'] ?>"/>
                      <button class="btn danger" type="submit" name="delete_category">Delete</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endwhile; ?>

            <?php if (!$hasRows): ?>
              <tr>
                <td colspan="5" class="muted">No categories found.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

    </div>
  </div>

</div>
</body>
</html>
