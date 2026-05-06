<?php
// vendor/product_edit.php
// ✅ MODE 1 (no id): product list + search + low highlight + delete + bulk stock update
// ✅ MODE 2 (id): edit form + update + optional image upload

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

if (!function_exists('e')) { function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); } }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** ✅ vendor id */
$vendor_id = 0;
if (isset($_SESSION['uid'])) $vendor_id = (int)$_SESSION['uid'];
elseif (isset($_SESSION['vendor_id'])) $vendor_id = (int)$_SESSION['vendor_id'];
if ($vendor_id <= 0) { echo "Invalid vendor session"; exit; }

/** ✅ CSRF token */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (empty($_SESSION['csrf_vendor'])) $_SESSION['csrf_vendor'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf_vendor'];

function product_img_src(string $path): string {
  $path = trim($path);
  if ($path === "") return "";
  if ($path[0] === '/') return $path;
  return "/demo_u1/sdp-electroshop/" . $path;
}

$lowThreshold = 5;

$id = (int)($_GET['id'] ?? 0);
$q  = trim((string)($_GET['q'] ?? ''));
$bulkOpen = (int)($_GET['bulk'] ?? 0);

/** =========================
 * ✅ HANDLE POST ACTIONS (LIST PAGE)
 * ========================= */
$listMsg = "";
$listErr = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $id <= 0) {
  $token = (string)($_POST['csrf'] ?? '');
  if (!hash_equals($csrf, $token)) {
    $listErr = "Security token mismatch. Refresh and try again.";
  } else {
    $action = (string)($_POST['action'] ?? '');

    /** ✅ Delete product (try hard delete, fallback to soft delete) */
    if ($action === 'delete') {
      $pid = (int)($_POST['product_id'] ?? 0);
      if ($pid <= 0) {
        $listErr = "Invalid product.";
      } else {
        try{
          $conn->begin_transaction();

          // try hard delete
          $del = $conn->prepare("DELETE FROM products WHERE id=? AND vendor_id=? LIMIT 1");
          $del->bind_param("ii", $pid, $vendor_id);
          $del->execute();
          $affected = $del->affected_rows;
          $del->close();

          if ($affected <= 0) {
            $conn->rollback();
            $listErr = "Product not found or not yours.";
          } else {
            $conn->commit();
            $listMsg = "Product deleted successfully.";
          }
        } catch (Throwable $e) {
          // fallback (soft delete) if DB has FK constraints
          try{
            $conn->rollback();
          }catch(Throwable $x){}

          try{
            $up = $conn->prepare("UPDATE products SET status='inactive' WHERE id=? AND vendor_id=? LIMIT 1");
            $up->bind_param("ii", $pid, $vendor_id);
            $up->execute();
            $ok = $up->affected_rows;
            $up->close();
            if ($ok > 0) $listMsg = "Product removed (set to inactive).";
            else $listErr = "Could not delete this product.";
          } catch (Throwable $e2) {
            $listErr = "Could not delete product (DB restriction).";
          }
        }
      }
    }

    /** ✅ Bulk stock update */
    if ($action === 'bulk_stock' && $listErr === "") {
      $ids = $_POST['ids'] ?? [];
      if (!is_array($ids) || empty($ids)) {
        $listErr = "Please select at least 1 product for bulk update.";
      } else {
        $mode = (string)($_POST['bulk_mode'] ?? 'set'); // set | add
        $value = (int)($_POST['bulk_value'] ?? 0);

        if ($mode === 'set' && $value < 0) $listErr = "Stock cannot be negative.";
        if ($mode === 'add' && $value === 0) $listErr = "Enter a non-zero value for add/subtract.";

        if ($listErr === "") {
          $idsClean = [];
          foreach ($ids as $x) {
            $pid = (int)$x;
            if ($pid > 0) $idsClean[] = $pid;
          }
          if (empty($idsClean)) $listErr = "Invalid selection.";
        }

        if ($listErr === "") {
          $st = $conn->prepare("UPDATE products SET stock_qty=? WHERE id=? AND vendor_id=? LIMIT 1");
          $stAdd = $conn->prepare("UPDATE products SET stock_qty=GREATEST(0, stock_qty + ?) WHERE id=? AND vendor_id=? LIMIT 1");

          $updated = 0;
          foreach ($idsClean as $pid) {
            if ($mode === 'set') {
              $st->bind_param("iii", $value, $pid, $vendor_id);
              $st->execute();
              $updated += (int)$st->affected_rows;
            } else {
              $stAdd->bind_param("iii", $value, $pid, $vendor_id);
              $stAdd->execute();
              $updated += (int)$stAdd->affected_rows;
            }
          }
          $st->close();
          $stAdd->close();

          $listMsg = "Bulk stock update applied to {$updated} product(s).";
        }
      }
    }
  }
}

/** =========================
 * ✅ MODE 1: LIST PAGE
 * ========================= */
if ($id <= 0) {

  $whereQ = "";
  $like = "";
  if ($q !== "") {
    $whereQ = " AND (name LIKE ? OR brand LIKE ?)";
    $like = "%" . $q . "%";
  }

  if ($whereQ) {
    $st = $conn->prepare("
      SELECT id, name, brand, price, stock_qty, status, image_path, approval_status
      FROM products
      WHERE vendor_id=?
      $whereQ
      ORDER BY id DESC
      LIMIT 300
    ");
    $st->bind_param("iss", $vendor_id, $like, $like);
  } else {
    $st = $conn->prepare("
      SELECT id, name, brand, price, stock_qty, status, image_path, approval_status
      FROM products
      WHERE vendor_id=?
      ORDER BY id DESC
      LIMIT 300
    ");
    $st->bind_param("i", $vendor_id);
  }
  $st->execute();
  $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
  $st->close();

  $lowCountList = 0;
  foreach ($rows as $r) if ((int)($r['stock_qty'] ?? 0) <= $lowThreshold) $lowCountList++;

  ?>
  <!doctype html>
  <html>
  <head>
    <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
    <title>Vendor • Product Edit</title>
    <style>
      :root{
        --bg1:#f6f8ff;--bg2:#eef3ff;
        --text:rgba(12,20,40,.92);
        --muted:rgba(12,20,40,.62);
        --line:rgba(20,40,90,.14);
        --accent:#2563eb;--accent2:#7c3aed;
        --warn:#f59e0b;--good:#22c55e;--bad:#ef4444;
        --r:22px;--shadow:0 20px 60px rgba(10,20,40,.18);
      }
      *{box-sizing:border-box}
      body{
        margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
        background:
          radial-gradient(900px 500px at 15% 20%, rgba(37,99,235,.14), transparent 60%),
          radial-gradient(800px 520px at 85% 25%, rgba(124,58,237,.12), transparent 60%),
          linear-gradient(180deg,var(--bg1),var(--bg2));
      }
      .wrap{max-width:1150px;margin:0 auto;padding:22px 16px 40px}
      .topbar{
        display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
        padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
        background:rgba(255,255,255,.78);backdrop-filter:blur(14px);box-shadow:var(--shadow);
      }
      .brand{display:flex;gap:12px;align-items:center}
      .logo{width:44px;height:44px;border-radius:14px;background:radial-gradient(circle at 30% 30%, rgba(37,99,235,.95), rgba(124,58,237,.45));}
      .navlinks{display:flex;gap:10px;flex-wrap:wrap}
      .navlinks a{
        text-decoration:none;color:var(--text);opacity:.9;
        padding:10px 12px;border:1px solid rgba(20,40,90,.14);
        border-radius:999px;background:rgba(255,255,255,.70);
      }
      .navlinks a:hover{opacity:1}
      .card{
        margin-top:16px;border:1px solid var(--line);border-radius:var(--r);
        background:linear-gradient(180deg, rgba(255,255,255,.85), rgba(255,255,255,.70));
        box-shadow:var(--shadow);backdrop-filter:blur(14px);
        padding:16px;
      }
      .muted{color:var(--muted)}
      .msg{
        margin-top:12px;border-radius:16px;padding:12px 12px;
        border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.72);font-size:13.5px
      }
      .msg.ok{border-color:rgba(34,197,94,.30)}
      .msg.err{border-color:rgba(239,68,68,.30)}
      .msg.ok b{color:var(--good)}
      .msg.err b{color:var(--bad)}

      .toolbar{
        margin-top:12px;
        display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between;
        border:1px solid rgba(20,40,90,.14);
        background:rgba(255,255,255,.72);
        padding:12px;border-radius:18px;
      }
      .searchBox{
        display:flex;gap:10px;align-items:center;flex-wrap:wrap;
      }
      .inp{
        border:1px solid rgba(20,40,90,.16);
        background:rgba(255,255,255,.85);
        border-radius:14px;padding:10px 12px;
        min-width:260px;
        outline:none;
        font-weight:700;
      }
      .btn{
        display:inline-flex;align-items:center;justify-content:center;
        padding:10px 12px;border-radius:14px;font-weight:900;
        background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));
        color:#fff;text-decoration:none;border:0;cursor:pointer;
      }
      .btn.ghost{
        background:rgba(255,255,255,.75);
        color:rgba(12,20,40,.92);
        border:1px solid rgba(20,40,90,.14);
      }
      .btn.danger{
        background:rgba(239,68,68,.12);
        color:rgba(239,68,68,.92);
        border:1px solid rgba(239,68,68,.25);
      }
      .grid{
        margin-top:12px;
        display:grid;
        grid-template-columns:repeat(3,1fr);
        gap:12px;
      }
      @media(max-width:980px){.grid{grid-template-columns:repeat(2,1fr)}}
      @media(max-width:640px){.grid{grid-template-columns:1fr}}
      .item{
        border:1px solid rgba(20,40,90,.14);
        border-radius:18px;
        background:rgba(255,255,255,.72);
        padding:12px;
        display:flex;gap:12px;
        align-items:flex-start;
        transition:transform .12s ease, box-shadow .12s ease, border-color .12s ease;
      }
      .item:hover{transform:translateY(-1px);box-shadow:0 12px 30px rgba(10,20,40,.10)}
      .item.low{
        border-color:rgba(245,158,11,.45);
        box-shadow:0 0 0 5px rgba(245,158,11,.10);
      }
      .thumb{
        width:72px;height:72px;border-radius:18px;object-fit:cover;
        border:1px solid rgba(20,40,90,.14);
        background:rgba(255,255,255,.70);
        flex:0 0 auto;
      }
      .title{font-weight:900;margin:0}
      .meta{font-size:13px;color:var(--muted);margin-top:4px;line-height:1.45}
      .badge{
        display:inline-flex;align-items:center;gap:6px;
        font-size:12px;font-weight:900;
        padding:6px 10px;border-radius:999px;
        border:1px solid rgba(20,40,90,.14);
        background:rgba(255,255,255,.80);
        color:rgba(12,20,40,.75);
      }
      .badge.low{border-color:rgba(245,158,11,.35);background:rgba(245,158,11,.14)}
      .actions{margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;align-items:center}

      /* bulk box */
      .bulkBox{
        margin-top:12px;
        border:1px solid rgba(20,40,90,.14);
        background:rgba(255,255,255,.72);
        padding:12px;border-radius:18px;
        display:none;
      }
      .bulkBox.show{display:block}
      .bulkRow{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
      .sel{
        border:1px solid rgba(20,40,90,.16);
        background:rgba(255,255,255,.85);
        border-radius:14px;padding:10px 12px;
        outline:none;font-weight:800;
      }
      .small{font-size:13px}
      .check{
        width:18px;height:18px;
        accent-color: #2563eb;
      }
    </style>
  </head>
  <body>
  <div class="wrap">
    <div class="topbar">
      <div class="brand">
        <div class="logo"></div>
        <div>
          <b>ElectroCart • Vendor</b><br>
          <small class="muted">Manage products (Search • Low stock • Delete • Bulk stock)</small>
        </div>
      </div>
      <div class="navlinks">
        <a href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
        <a href="/demo_u1/sdp-electroshop/vendor/products.php">Products</a>
        <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
      </div>
    </div>

    <div class="card">
      <h2 style="margin:0 0 6px">Product edit</h2>
      <div class="muted">
        Low stock threshold: <b><?= (int)$lowThreshold ?></b> •
        Low stock items in this list: <b><?= (int)$lowCountList ?></b>
      </div>

      <?php if ($listMsg): ?><div class="msg ok"><b>Done:</b> <?= e($listMsg) ?></div><?php endif; ?>
      <?php if ($listErr): ?><div class="msg err"><b>Error:</b> <?= e($listErr) ?></div><?php endif; ?>

      <!-- ✅ Search + Bulk toggle -->
      <div class="toolbar">
        <form class="searchBox" method="get" action="/demo_u1/sdp-electroshop/vendor/product_edit.php">
          <input class="inp" type="text" name="q" value="<?= e($q) ?>" placeholder="Search by product name or brand...">
          <button class="btn" type="submit">Search</button>
          <a class="btn ghost" href="/demo_u1/sdp-electroshop/vendor/product_edit.php">Clear</a>
        </form>

        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
          <button class="btn ghost" type="button" onclick="toggleBulk()">Bulk stock update</button>
          <button class="btn ghost" type="button" onclick="selectLow()">Select low stock</button>
          <button class="btn ghost" type="button" onclick="selectAll(true)">Select all</button>
          <button class="btn ghost" type="button" onclick="selectAll(false)">Unselect</button>
        </div>
      </div>

      <!-- ✅ Bulk stock panel -->
      <form method="post" id="bulkForm">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="bulk_stock">
        <div class="bulkBox <?= ($bulkOpen ? 'show' : '') ?>" id="bulkBox">
          <div class="bulkRow">
            <span class="badge">Bulk update</span>
            <select class="sel" name="bulk_mode">
              <option value="set">Set stock to</option>
              <option value="add">Add/Subtract (use negative)</option>
            </select>
            <input class="inp" style="min-width:180px" type="number" name="bulk_value" value="0" step="1">
            <button class="btn" type="submit" onclick="return confirmBulk()">Apply to selected</button>
            <span class="muted small">Tip: Choose products using checkboxes below.</span>
          </div>
        </div>

        <?php if (empty($rows)): ?>
          <div class="muted" style="margin-top:12px">No products found.</div>
        <?php else: ?>
          <div class="grid">
            <?php foreach($rows as $r): ?>
              <?php
                $stock = (int)($r['stock_qty'] ?? 0);
                $isLow = ($stock <= $lowThreshold);
              ?>
              <div class="item <?= $isLow ? 'low' : '' ?>">
                <div style="padding-top:2px">
                  <input class="check" type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>">
                </div>

                <?php $src = product_img_src((string)($r['image_path'] ?? '')); ?>
                <?php if ($src !== ""): ?>
                  <img class="thumb" src="<?= e($src) ?>" alt="">
                <?php else: ?>
                  <div class="thumb" style="display:flex;align-items:center;justify-content:center;color:rgba(12,20,40,.45);font-weight:900">IMG</div>
                <?php endif; ?>

                <div style="flex:1">
                  <p class="title"><?= e($r['name'] ?? 'Product') ?></p>
                  <div class="meta">
                    Brand: <?= e($r['brand'] ?? '-') ?><br>
                    Price: ₹<?= e((string)($r['price'] ?? '0')) ?><br>
                    Stock: <b><?= $stock ?></b>
                    <?php if ($isLow): ?>
                      <span class="badge low">LOW</span>
                    <?php endif; ?>
                    <br>
                    Status: <span class="badge"><?= e($r['status'] ?? '') ?></span>
                    <?php if (!empty($r['approval_status'])): ?>
                      <span class="badge"><?= e($r['approval_status']) ?></span>
                    <?php endif; ?>
                  </div>

                  <div class="actions">
                    <a class="btn" href="/demo_u1/sdp-electroshop/vendor/product_edit.php?id=<?= (int)$r['id'] ?>">Edit</a>

                    <!-- ✅ Delete (POST) -->
                    <button class="btn danger" type="button" onclick="deleteProduct(<?= (int)$r['id'] ?>,'<?= e(addslashes((string)($r['name'] ?? 'Product'))) ?>')">
                      Delete
                    </button>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </form>

      <!-- hidden delete form -->
      <form method="post" id="delForm" style="display:none">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="product_id" id="delId" value="">
      </form>
    </div>
  </div>

  <script>
    function toggleBulk(){
      const box = document.getElementById('bulkBox');
      box.classList.toggle('show');
      if (box.classList.contains('show')) {
        history.replaceState(null, "", "/demo_u1/sdp-electroshop/vendor/product_edit.php?bulk=1<?= $q!=='' ? '&q=<?= e(urlencode($q)) ?>' : '' ?>");
      } else {
        history.replaceState(null, "", "/demo_u1/sdp-electroshop/vendor/product_edit.php<?= $q!=='' ? '?q=<?= e(urlencode($q)) ?>' : '' ?>");
      }
    }

    function selectAll(on){
      document.querySelectorAll('input[type="checkbox"][name="ids[]"]').forEach(cb => cb.checked = !!on);
    }

    function selectLow(){
      document.querySelectorAll('.item.low input[type="checkbox"][name="ids[]"]').forEach(cb => cb.checked = true);
    }

    function confirmBulk(){
      const any = Array.from(document.querySelectorAll('input[name="ids[]"]')).some(x => x.checked);
      if (!any) { alert("Select at least 1 product first."); return false; }
      return confirm("Apply bulk stock update to selected products?");
    }

    function deleteProduct(id, name){
      if (!confirm("Delete product: " + name + " ?\n\nThis action cannot be undone.")) return;
      document.getElementById('delId').value = id;
      document.getElementById('delForm').submit();
    }
  </script>
  </body>
  </html>
  <?php
  exit;
}

/** =========================
 * ✅ MODE 2: EDIT FORM PAGE (your original edit with small improvements)
 * ========================= */
$msg=""; $err="";

/** categories array */
$catsArr = [];
$catsRes = $conn->query("SELECT id, name FROM categories WHERE is_active=1 ORDER BY name ASC");
while($row = $catsRes->fetch_assoc()){ $catsArr[] = $row; }

/** product must belong vendor */
$st = $conn->prepare("SELECT * FROM products WHERE id=? AND vendor_id=? LIMIT 1");
$st->bind_param("ii", $id, $vendor_id);
$st->execute();
$p = $st->get_result()->fetch_assoc();
$st->close();
if(!$p){ echo "Product not found"; exit; }

if($_SERVER['REQUEST_METHOD']==='POST'){
  $token = (string)($_POST['csrf'] ?? '');
  if (!hash_equals($csrf, $token)) {
    $err = "Security token mismatch. Refresh and try again.";
  } else {
    $name = trim((string)($_POST['name'] ?? ''));
    $brand = trim((string)($_POST['brand'] ?? ''));
    $category_id = (int)($_POST['category_id'] ?? 0);
    $description = trim((string)($_POST['description'] ?? ''));
    $price = (float)($_POST['price'] ?? 0);
    $stock = (int)($_POST['stock_qty'] ?? 0);
    $status = (($_POST['status'] ?? 'active') === 'inactive') ? 'inactive' : 'active';

    if($name==='' || $category_id<=0 || $price<=0){
      $err="Name, Category, Price are required (Price must be > 0).";
    } elseif($stock<0){
      $err="Stock cannot be negative.";
    }

    $image_path = (string)($p['image_path'] ?? '');

    if($err==="" && !empty($_FILES['image']['name'])){
      $allowed=['image/jpeg','image/png','image/webp'];
      $type=(string)($_FILES['image']['type'] ?? '');
      $size=(int)($_FILES['image']['size'] ?? 0);
      $tmp=(string)($_FILES['image']['tmp_name'] ?? '');
      $upErr=(int)($_FILES['image']['error'] ?? 0);

      if($upErr !== UPLOAD_ERR_OK) $err="Upload failed. Please try again.";
      elseif(!in_array($type,$allowed,true)) $err="Only JPG/PNG/WEBP allowed.";
      elseif($size > 2*1024*1024) $err="Max image size 2MB.";
      elseif(!is_uploaded_file($tmp)) $err="Upload failed.";
      else{
        $ext = ($type==='image/png')?'png':(($type==='image/webp')?'webp':'jpg');
        $safe = preg_replace('/[^a-zA-Z0-9_-]/','-', strtolower($name));
        $safe = trim(preg_replace('/-+/', '-', $safe), '-');
        if($safe==='') $safe='product';

        $fname = "p{$vendor_id}-{$safe}-".time().".".$ext;
        $destDir = __DIR__ . "/../public/uploads/products";
        if(!is_dir($destDir)) mkdir($destDir,0777,true);
        $destPath = $destDir . "/" . $fname;

        if(!move_uploaded_file($tmp,$destPath)) $err="Could not save image. Check folder permissions.";
        else $image_path = "public/uploads/products/".$fname;
      }
    }

    if($err===""){
      $up = $conn->prepare("UPDATE products
        SET category_id=?, name=?, brand=?, description=?, price=?, stock_qty=?, status=?, image_path=?
        WHERE id=? AND vendor_id=?");

      $up->bind_param(
        "isssdissii",
        $category_id,$name,$brand,$description,$price,$stock,$status,$image_path,$id,$vendor_id
      );
      $up->execute();
      $up->close();

      $msg="Product updated successfully.";

      $st = $conn->prepare("SELECT * FROM products WHERE id=? AND vendor_id=? LIMIT 1");
      $st->bind_param("ii", $id, $vendor_id);
      $st->execute();
      $p = $st->get_result()->fetch_assoc();
      $st->close();
    }
  }
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Vendor • Edit Product</title>
  <style>
    :root{
      --bg1:#f6f8ff;--bg2:#eef3ff;
      --text:rgba(12,20,40,.92);
      --muted:rgba(12,20,40,.62);
      --line:rgba(20,40,90,.14);
      --accent:#2563eb;--accent2:#7c3aed;
      --good:#22c55e;--bad:#ef4444;
      --r:22px;--shadow:0 20px 60px rgba(10,20,40,.18);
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
    select{appearance:none;background-color:transparent;color:var(--text);cursor:pointer}
    option{background:#ffffff;color:rgba(12,20,40,.92)}
    .selectWrap{position:relative}
    .selectWrap:after{
      content:"";
      position:absolute;right:14px;top:50%;
      width:10px;height:10px;
      border-right:2px solid rgba(12,20,40,.55);
      border-bottom:2px solid rgba(12,20,40,.55);
      transform: translateY(-60%) rotate(45deg);
      pointer-events:none;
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
    .preview{display:flex;gap:12px;align-items:center;margin-top:10px;flex-wrap:wrap}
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
      <div><b>ElectroCart • Vendor</b><br><small class="muted">Edit Product</small></div>
    </div>
    <div class="navlinks">
      <a href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
      <a href="/demo_u1/sdp-electroshop/vendor/product_edit.php">All Products</a>
      <a href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
    </div>
  </div>

  <div class="card">
    <h2 style="margin:0 0 6px">Edit product</h2>
    <div class="muted">Update details and save changes.</div>

    <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

    <form method="post" enctype="multipart/form-data" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

      <div class="row">
        <div>
          <label class="muted">Product Name *</label>
          <div class="field"><input name="name" required value="<?= e($p['name'] ?? '') ?>"></div>
        </div>
        <div>
          <label class="muted">Brand</label>
          <div class="field"><input name="brand" value="<?= e($p['brand'] ?? '') ?>"></div>
        </div>
      </div>

      <div class="row">
        <div>
          <label class="muted">Category *</label>
          <div class="field selectWrap">
            <select name="category_id" required>
              <option value="">Select category</option>
              <?php foreach($catsArr as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= ((int)($p['category_id'] ?? 0) === (int)$c['id'] ? 'selected' : '') ?>>
                  <?= e($c['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div>
          <label class="muted">Status</label>
          <div class="field selectWrap">
            <select name="status">
              <option value="active" <?= (($p['status'] ?? 'active') === 'active' ? 'selected' : '') ?>>Active</option>
              <option value="inactive" <?= (($p['status'] ?? '') === 'inactive' ? 'selected' : '') ?>>Inactive</option>
            </select>
          </div>
        </div>
      </div>

      <div class="row">
        <div>
          <label class="muted">Price (₹) *</label>
          <div class="field"><input name="price" required type="number" step="0.01" min="0.01" value="<?= e((string)($p['price'] ?? '')) ?>"></div>
        </div>
        <div>
          <label class="muted">Stock Qty *</label>
          <div class="field"><input name="stock_qty" required type="number" min="0" step="1" value="<?= (int)($p['stock_qty'] ?? 0) ?>"></div>
        </div>
      </div>

      <div>
        <label class="muted">Description</label>
        <div class="field"><textarea name="description"><?= e($p['description'] ?? '') ?></textarea></div>
      </div>

      <div>
        <label class="muted">Product Image (optional, max 2MB)</label>
        <div class="field"><input id="img" type="file" name="image" accept="image/png,image/jpeg,image/webp"></div>

        <div class="preview">
          <?php $src = product_img_src((string)($p['image_path'] ?? '')); ?>
          <?php if ($src !== ""): ?>
            <img id="currentImg" class="thumb" src="<?= e($src) ?>" alt="">
          <?php else: ?>
            <img id="currentImg" class="thumb" alt="" style="display:none">
          <?php endif; ?>
          <img id="prev" class="thumb" alt="" style="display:none">
          <div class="muted">Current image shown (or preview if you choose a new file).</div>
        </div>
      </div>

      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:8px">
        <button class="btn" type="submit">Update Product</button>
        <a class="btn ghost" href="/demo_u1/sdp-electroshop/vendor/product_edit.php">Back</a>
      </div>
    </form>
  </div>
</div>

<script>
  const img = document.getElementById('img');
  const prev = document.getElementById('prev');

  img && img.addEventListener('change', () => {
    const f = img.files && img.files[0];
    if (!f) { prev.style.display="none"; return; }
    const url = URL.createObjectURL(f);
    prev.src = url;
    prev.style.display = "block";
  });
</script>
</body>
</html>
