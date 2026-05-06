<?php
// admin/vendors.php  ✅ Vendors + Recent Vendor Added Items (date/time + vendor details)
// ✅ NO get_result() (works without mysqlnd)
// ✅ Auto-detect vendors table OR users(role=vendor)
// ✅ Auto-detect products vendor link: products.vendor_id OR products.user_id

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('admin');

if (session_status() !== PHP_SESSION_ACTIVE) session_start();

/* ✅ show errors (admin only) */
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

/* ---------- helpers: table/column exists (NO prepare, NO get_result) ---------- */
function table_exists(mysqli $conn, string $table): bool {
  $t = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '$t'");
  return ($res && $res->num_rows > 0);
}
function column_exists(mysqli $conn, string $table, string $col): bool {
  if (!table_exists($conn, $table)) return false;
  $c = $conn->real_escape_string($col);
  $res = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$c'");
  return ($res && $res->num_rows > 0);
}

/* ---------- helpers: fetch prepared stmt rows WITHOUT get_result ---------- */
function stmt_fetch_all_assoc(mysqli_stmt $stmt): array {
  $meta = $stmt->result_metadata();
  if (!$meta) return [];

  $row = [];
  $bind = [];
  while ($field = $meta->fetch_field()) {
    $row[$field->name] = null;
    $bind[] = &$row[$field->name];
  }
  call_user_func_array([$stmt, 'bind_result'], $bind);

  $out = [];
  while ($stmt->fetch()) {
    $copy = [];
    foreach ($row as $k => $v) $copy[$k] = $v;
    $out[] = $copy;
  }
  return $out;
}

function stmt_fetch_one_int(mysqli_stmt $stmt): int {
  $val = 0;
  $stmt->bind_result($val);
  $stmt->fetch();
  return (int)$val;
}

/* ---------- CSRF ---------- */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];

/* ---------- Detect vendor source ---------- */
$useVendorsTable = table_exists($conn, "vendors");
$vendorTable = $useVendorsTable ? "vendors" : "users";

/* Vendor columns (dynamic) */
$vendorHasStatus = column_exists($conn, $vendorTable, "status");
$vendorHasActive = column_exists($conn, $vendorTable, "is_active");
$vendorStatusExpr = $vendorHasStatus ? "status" : ($vendorHasActive ? "IF(is_active=1,'active','inactive')" : "'active'");

/* ---------- Filters ---------- */
$q = trim($_GET['q'] ?? '');
$status = trim($_GET['status'] ?? 'all'); // all|active|inactive|pending
$status = in_array($status, ['all','active','inactive','pending'], true) ? $status : 'all';

$msg = "";
$err = "";

/* ---------- POST actions (activate/deactivate/approve) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $csrf = $_POST['csrf'] ?? '';
  if (!hash_equals($CSRF, $csrf)) {
    $err = "Invalid session token. Refresh and try again.";
  } else {
    $vid = (int)($_POST['vendor_id'] ?? 0);
    $action = $_POST['action'] ?? '';

    if ($vid <= 0) {
      $err = "Invalid vendor.";
    } else {
      try {
        if ($useVendorsTable) {
          if (!$vendorHasStatus && !$vendorHasActive) {
            throw new Exception("vendors table must have status OR is_active column.");
          }

          if ($action === 'approve' || $action === 'activate') {
            if ($vendorHasStatus) {
              $st = $conn->prepare("UPDATE vendors SET status='active' WHERE id=?");
              $st->bind_param("i", $vid);
              $st->execute(); $st->close();
            } else {
              $one = 1;
              $st = $conn->prepare("UPDATE vendors SET is_active=? WHERE id=?");
              $st->bind_param("ii", $one, $vid);
              $st->execute(); $st->close();
            }
            $msg = "Vendor activated/approved.";
          } elseif ($action === 'deactivate') {
            if ($vendorHasStatus) {
              $st = $conn->prepare("UPDATE vendors SET status='inactive' WHERE id=?");
              $st->bind_param("i", $vid);
              $st->execute(); $st->close();
            } else {
              $zero = 0;
              $st = $conn->prepare("UPDATE vendors SET is_active=? WHERE id=?");
              $st->bind_param("ii", $zero, $vid);
              $st->execute(); $st->close();
            }
            $msg = "Vendor deactivated.";
          } else {
            $err = "Unknown action.";
          }
        } else {
          // users table vendors
          if (!column_exists($conn, "users", "role")) {
            throw new Exception("users table must have a 'role' column for vendors.");
          }
          if (!$vendorHasStatus && !$vendorHasActive) {
            throw new Exception("users table must have status OR is_active column.");
          }

          if ($action === 'approve' || $action === 'activate') {
            if ($vendorHasStatus) {
              $st = $conn->prepare("UPDATE users SET status='active' WHERE id=? AND role='vendor'");
              $st->bind_param("i", $vid);
              $st->execute(); $st->close();
            } else {
              $one = 1;
              $st = $conn->prepare("UPDATE users SET is_active=? WHERE id=? AND role='vendor'");
              $st->bind_param("ii", $one, $vid);
              $st->execute(); $st->close();
            }
            $msg = "Vendor activated/approved.";
          } elseif ($action === 'deactivate') {
            if ($vendorHasStatus) {
              $st = $conn->prepare("UPDATE users SET status='inactive' WHERE id=? AND role='vendor'");
              $st->bind_param("i", $vid);
              $st->execute(); $st->close();
            } else {
              $zero = 0;
              $st = $conn->prepare("UPDATE users SET is_active=? WHERE id=? AND role='vendor'");
              $st->bind_param("ii", $zero, $vid);
              $st->execute(); $st->close();
            }
            $msg = "Vendor deactivated.";
          } else {
            $err = "Unknown action.";
          }
        }
      } catch (Throwable $t) {
        $err = $t->getMessage();
      }
    }
  }
}

/* ---------- Fetch vendors list + stats ---------- */
$vendors = [];
$stats = ['total'=>0,'active'=>0,'inactive'=>0,'pending'=>0];

/* ---------- Fetch recent vendor items ---------- */
$recentItems = [];
$itemsInfo = [
  'enabled' => false,
  'reason'  => '',
  'link_col'=> null,   // vendor_id or user_id
];

try {
  // ---- Vendors list
  if ($useVendorsTable) {
    $selectCols = ["id"];
    foreach (["name","vendor_name","company_name","shop_name","email","phone","address","created_at","status","is_active"] as $c) {
      if (column_exists($conn, "vendors", $c)) $selectCols[] = $c;
    }
    $colsSql = implode(",", $selectCols);

    $where = " WHERE 1=1 ";
    $types = "";
    $params = [];

    if ($q !== '') {
      $like = "%".$q."%";
      $conds = [];
      foreach (["name","email","company_name","shop_name","vendor_name"] as $f) {
        if (in_array($f, $selectCols, true)) $conds[] = "$f LIKE ?";
      }
      if (empty($conds)) $conds[] = "CAST(id AS CHAR) LIKE ?";

      $where .= " AND (" . implode(" OR ", $conds) . ") ";
      foreach ($conds as $_) { $types .= "s"; $params[] = $like; }
    }

    if ($status !== 'all') {
      $where .= " AND ($vendorStatusExpr) = ? ";
      $types .= "s"; $params[] = $status;
    }

    $sql = "SELECT $colsSql, ($vendorStatusExpr) AS _vstatus FROM vendors $where ORDER BY id DESC";
    $st = $conn->prepare($sql);
    if ($types !== "") {
      $refs = [$types];
      foreach ($params as $k => $v) $refs[] = &$params[$k];
      call_user_func_array([$st, 'bind_param'], $refs);
    }
    $st->execute();
    $vendors = stmt_fetch_all_assoc($st);
    $st->close();

    $res = $conn->query("SELECT COUNT(*) c FROM vendors");
    $stats['total'] = (int)($res->fetch_assoc()['c'] ?? 0);

    if ($vendorHasStatus) {
      foreach (['active','inactive','pending'] as $s) {
        $st2 = $conn->prepare("SELECT COUNT(*) c FROM vendors WHERE status=?");
        $st2->bind_param("s", $s);
        $st2->execute();
        $stats[$s] = stmt_fetch_one_int($st2);
        $st2->close();
      }
    } elseif ($vendorHasActive) {
      $resA = $conn->query("SELECT 
        SUM(CASE WHEN is_active=1 THEN 1 ELSE 0 END) a,
        SUM(CASE WHEN is_active=0 THEN 1 ELSE 0 END) i
      FROM vendors");
      $row = $resA->fetch_assoc();
      $stats['active'] = (int)($row['a'] ?? 0);
      $stats['inactive'] = (int)($row['i'] ?? 0);
      $stats['pending'] = 0;
    }

  } else {
    // users vendors
    if (!column_exists($conn, "users", "role")) {
      throw new Exception("users table has no 'role' column.");
    }

    $where = " WHERE role='vendor' ";
    $types = "";
    $params = [];

    if ($q !== '') {
      $like = "%".$q."%";
      $where .= " AND (name LIKE ? OR email LIKE ? OR CAST(id AS CHAR) LIKE ?) ";
      $types = "sss";
      $params = [$like, $like, $like];
    }

    if ($status !== 'all') {
      $where .= " AND ($vendorStatusExpr) = ? ";
      $types .= "s"; $params[] = $status;
    }

    $sql = "SELECT id,name,email,created_at, ($vendorStatusExpr) AS _vstatus
            FROM users $where ORDER BY id DESC";
    $st = $conn->prepare($sql);
    if ($types !== "") {
      $refs = [$types];
      foreach ($params as $k => $v) $refs[] = &$params[$k];
      call_user_func_array([$st, 'bind_param'], $refs);
    }
    $st->execute();
    $vendors = stmt_fetch_all_assoc($st);
    $st->close();

    $res = $conn->query("SELECT COUNT(*) c FROM users WHERE role='vendor'");
    $stats['total'] = (int)($res->fetch_assoc()['c'] ?? 0);

    if ($vendorHasStatus) {
      foreach (['active','inactive','pending'] as $s) {
        $st2 = $conn->prepare("SELECT COUNT(*) c FROM users WHERE role='vendor' AND status=?");
        $st2->bind_param("s", $s);
        $st2->execute();
        $stats[$s] = stmt_fetch_one_int($st2);
        $st2->close();
      }
    } elseif ($vendorHasActive) {
      $resA = $conn->query("SELECT
        SUM(CASE WHEN is_active=1 THEN 1 ELSE 0 END) a,
        SUM(CASE WHEN is_active=0 THEN 1 ELSE 0 END) i
      FROM users WHERE role='vendor'");
      $row = $resA->fetch_assoc();
      $stats['active'] = (int)($row['a'] ?? 0);
      $stats['inactive'] = (int)($row['i'] ?? 0);
      $stats['pending'] = 0;
    }
  }

  // ---- Recent items added by vendors
  if (!table_exists($conn, "products")) {
    $itemsInfo['enabled'] = false;
    $itemsInfo['reason']  = "No products table found.";
  } else {
    // detect linkage column
    $linkCol = null;
    if (column_exists($conn, "products", "vendor_id")) $linkCol = "vendor_id";
    elseif (column_exists($conn, "products", "user_id")) $linkCol = "user_id";

    if (!$linkCol) {
      $itemsInfo['enabled'] = false;
      $itemsInfo['reason']  = "products table has no vendor_id or user_id column.";
    } else {
      $itemsInfo['enabled'] = true;
      $itemsInfo['link_col'] = $linkCol;

      $pCols = ["p.id AS product_id"];
      // product name
      if (column_exists($conn, "products", "name")) $pCols[] = "p.name AS product_name";
      elseif (column_exists($conn, "products", "title")) $pCols[] = "p.title AS product_name";
      else $pCols[] = "CONCAT('Product #', p.id) AS product_name";

      // price
      if (column_exists($conn, "products", "price")) $pCols[] = "p.price";
      elseif (column_exists($conn, "products", "mrp")) $pCols[] = "p.mrp AS price";
      else $pCols[] = "NULL AS price";

      // stock/qty
      if (column_exists($conn, "products", "stock")) $pCols[] = "p.stock";
      elseif (column_exists($conn, "products", "qty")) $pCols[] = "p.qty AS stock";
      else $pCols[] = "NULL AS stock";

      // product status
      if (column_exists($conn, "products", "status")) $pCols[] = "p.status AS product_status";
      elseif (column_exists($conn, "products", "is_approved")) $pCols[] = "IF(p.is_approved=1,'approved','pending') AS product_status";
      else $pCols[] = "'-' AS product_status";

      // created time
      if (column_exists($conn, "products", "created_at")) $pCols[] = "p.created_at";
      elseif (column_exists($conn, "products", "added_at")) $pCols[] = "p.added_at AS created_at";
      else $pCols[] = "NOW() AS created_at";

      // vendor columns
      if ($useVendorsTable) {
        $vName = "COALESCE(v.name, v.vendor_name, v.company_name, v.shop_name, CONCAT('Vendor #', v.id))";
        $vEmail = column_exists($conn, "vendors", "email") ? "v.email" : "''";
        $vPhone = column_exists($conn, "vendors", "phone") ? "v.phone" : "''";
        $vAddr  = column_exists($conn, "vendors", "address") ? "v.address" : "''";

        $sqlItems = "
          SELECT
            " . implode(",", $pCols) . ",
            v.id AS vendor_id,
            $vName AS vendor_name,
            $vEmail AS vendor_email,
            $vPhone AS vendor_phone,
            $vAddr  AS vendor_address,
            ($vendorStatusExpr) AS vendor_status
          FROM products p
          JOIN vendors v ON v.id = p.$linkCol
          ORDER BY created_at DESC
          LIMIT 30
        ";
      } else {
        $sqlItems = "
          SELECT
            " . implode(",", $pCols) . ",
            u.id AS vendor_id,
            COALESCE(u.name, CONCAT('Vendor #', u.id)) AS vendor_name,
            COALESCE(u.email,'') AS vendor_email,
            '' AS vendor_phone,
            '' AS vendor_address,
            ($vendorStatusExpr) AS vendor_status
          FROM products p
          JOIN users u ON u.id = p.$linkCol
          WHERE u.role='vendor'
          ORDER BY created_at DESC
          LIMIT 30
        ";
      }

      $stI = $conn->prepare($sqlItems);
      $stI->execute();
      $recentItems = stmt_fetch_all_assoc($stI);
      $stI->close();
    }
  }

} catch (Throwable $t) {
  $err = $err ?: $t->getMessage();
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Vendors • Admin</title>
  <style>
    :root{
      --bg:#f6f8fc; --card:#fff; --text:#0f172a; --muted:#64748b; --line:#e5e7eb;
      --green:#16a34a; --red:#dc2626; --amber:#d97706; --radius:18px;
      --shadow:0 10px 30px rgba(2, 6, 23, .08);
    }
    *{box-sizing:border-box}
    body{
      margin:0; min-height:100vh;
      background: radial-gradient(900px 450px at 15% 10%, rgba(37,99,235,.10), transparent 55%),
                  radial-gradient(800px 460px at 85% 20%, rgba(124,58,237,.10), transparent 55%),
                  var(--bg);
      color:var(--text);
      font-family: system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,"Helvetica Neue",Arial,sans-serif;
    }
    .topbar{position:sticky;top:0;z-index:5;background:rgba(246,248,252,.85);backdrop-filter:blur(10px);border-bottom:1px solid var(--line)}
    .topbar-inner{width:100%;padding:14px 18px;display:flex;align-items:center;justify-content:space-between;gap:14px}
    .brand{display:flex;flex-direction:column;line-height:1.1}
    .brand b{font-size:16px}
    .brand span{font-size:12px;color:var(--muted)}
    .right{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
    .btn{
      text-decoration:none;font-weight:900;padding:10px 12px;border-radius:12px;border:1px solid var(--line);
      background:#fff;color:var(--text);transition:.15s ease
    }
    .btn:hover{transform:translateY(-1px);box-shadow:var(--shadow)}
    .wrap{padding:18px;max-width:1300px;margin:0 auto}
    .cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:14px}
    .card{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);padding:14px}
    .card h2{margin:0 0 6px;font-size:13px;color:var(--muted);font-weight:900}
    .big{margin:0;font-size:22px;font-weight:1000}
    .muted{color:var(--muted);font-size:13px}
    .toolbar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin:12px 0}
    .filters{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
    input,select{border:1px solid var(--line);border-radius:12px;padding:10px 12px;background:#fff;font-weight:700;outline:none}
    .smallbtn{border:1px solid var(--line);background:#fff;border-radius:12px;padding:8px 10px;font-weight:900;cursor:pointer;transition:.12s ease}
    .smallbtn:hover{transform:translateY(-1px);box-shadow:var(--shadow)}
    table{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--line);border-radius:14px;overflow:hidden;box-shadow:var(--shadow)}
    th,td{padding:12px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
    th{background:rgba(15,23,42,.03);font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.6px}
    .status{display:inline-flex;align-items:center;gap:8px;padding:7px 10px;border-radius:999px;font-size:12px;font-weight:900;border:1px solid var(--line);background:#fff}
    .s-active{color:var(--green)} .s-inactive{color:var(--red)} .s-pending{color:var(--amber)}
    .notice{margin:12px 0;padding:12px 14px;border-radius:14px;border:1px solid var(--line);background:#fff;box-shadow:var(--shadow);font-weight:800}
    .ok{color:var(--green)} .bad{color:var(--red)}
    .section{margin-top:16px}
    .section h3{margin:0 0 10px;font-size:15px;letter-spacing:.2px}
    .mini{font-size:12px;color:var(--muted);font-weight:800;margin-top:6px;line-height:1.4}
    @media (max-width:980px){.cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media (max-width:520px){.cards{grid-template-columns:1fr}}
  </style>
</head>
<body>
  <div class="topbar">
    <div class="topbar-inner">
      <div class="brand">
        <b>ElectroCart • Vendors</b>
        <span>Vendors + Vendor Added Items</span>
      </div>
      <div class="right">
        <a class="btn" href="/demo_u1/sdp-electroshop/admin/dashboard.php">← Dashboard</a>
        <a class="btn" href="/demo_u1/sdp-electroshop/auth/logout.php">Logout</a>
      </div>
    </div>
  </div>

  <div class="wrap">
    <?php if ($msg): ?><div class="notice ok">✅ <?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="notice bad">❌ <?= e($err) ?></div><?php endif; ?>

    <div class="cards">
      <div class="card"><h2>Total Vendors</h2><p class="big"><?= (int)$stats['total'] ?></p><div class="muted">All vendors</div></div>
      <div class="card"><h2>Active</h2><p class="big"><?= (int)$stats['active'] ?></p><div class="muted">Currently selling</div></div>
      <div class="card"><h2>Inactive</h2><p class="big"><?= (int)$stats['inactive'] ?></p><div class="muted">Disabled</div></div>
      <div class="card"><h2>Pending</h2><p class="big"><?= (int)$stats['pending'] ?></p><div class="muted">Waiting approval</div></div>
    </div>

    <div class="toolbar">
      <form class="filters" method="get" action="">
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Search vendor name/email..." />
        <select name="status">
          <option value="all" <?= $status==='all'?'selected':'' ?>>All status</option>
          <option value="active" <?= $status==='active'?'selected':'' ?>>Active</option>
          <option value="inactive" <?= $status==='inactive'?'selected':'' ?>>Inactive</option>
          <option value="pending" <?= $status==='pending'?'selected':'' ?>>Pending</option>
        </select>
        <button class="smallbtn" type="submit">Filter</button>
        <a class="btn" href="/demo_u1/sdp-electroshop/admin/vendors.php">Reset</a>
      </form>

      <div class="muted">
        Source: <b style="color:var(--text)"><?= $useVendorsTable ? "vendors table" : "users (role=vendor)" ?></b>
      </div>
    </div>

    <!-- Vendors table -->
    <div class="section">
      <h3>Vendors</h3>
      <table>
        <thead>
          <tr>
            <th style="width:70px">ID</th>
            <th>Vendor Details</th>
            <th>Status</th>
            <th style="width:220px">Created</th>
            <th style="width:280px">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($vendors)): ?>
            <tr><td colspan="5" class="muted" style="padding:16px;font-weight:800">No vendors found.</td></tr>
          <?php else: ?>
            <?php foreach ($vendors as $v):
              $id = (int)($v['id'] ?? 0);
              $name = $v['name'] ?? ($v['vendor_name'] ?? ($v['company_name'] ?? ($v['shop_name'] ?? 'Vendor')));
              $email = $v['email'] ?? '';
              $phone = $v['phone'] ?? '';
              $addr  = $v['address'] ?? '';
              $created = $v['created_at'] ?? ($v['created'] ?? '');
              $vstatus = strtolower((string)($v['_vstatus'] ?? ($v['status'] ?? 'active')));
              if (!in_array($vstatus, ['active','inactive','pending'], true)) $vstatus = 'active';
              $statusClass = $vstatus === 'active' ? 's-active' : ($vstatus === 'inactive' ? 's-inactive' : 's-pending');
            ?>
            <tr>
              <td style="font-weight:1000"><?= $id ?></td>
              <td>
                <div style="font-weight:1000"><?= e($name) ?></div>
                <div class="mini">
                  <?php if ($email !== ''): ?>Email: <?= e($email) ?><br><?php endif; ?>
                  <?php if ($phone !== ''): ?>Phone: <?= e($phone) ?><br><?php endif; ?>
                  <?php if ($addr !== ''): ?>Address: <?= e($addr) ?><?php endif; ?>
                </div>
              </td>
              <td><span class="status <?= $statusClass ?>"><?= $vstatus === 'active' ? '● Active' : ($vstatus === 'inactive' ? '● Inactive' : '● Pending') ?></span></td>
              <td class="muted"><?= e($created ?: '-') ?></td>
              <td>
                <?php if ($vstatus === 'pending'): ?>
                  <form method="post" style="display:inline">
                    <input type="hidden" name="csrf" value="<?= e($CSRF) ?>">
                    <input type="hidden" name="vendor_id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="approve">
                    <button class="smallbtn" type="submit">Approve</button>
                  </form>
                  <form method="post" style="display:inline;margin-left:6px">
                    <input type="hidden" name="csrf" value="<?= e($CSRF) ?>">
                    <input type="hidden" name="vendor_id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="deactivate">
                    <button class="smallbtn" type="submit">Reject/Disable</button>
                  </form>
                <?php elseif ($vstatus === 'active'): ?>
                  <form method="post" style="display:inline">
                    <input type="hidden" name="csrf" value="<?= e($CSRF) ?>">
                    <input type="hidden" name="vendor_id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="deactivate">
                    <button class="smallbtn" type="submit">Deactivate</button>
                  </form>
                <?php else: ?>
                  <form method="post" style="display:inline">
                    <input type="hidden" name="csrf" value="<?= e($CSRF) ?>">
                    <input type="hidden" name="vendor_id" value="<?= $id ?>">
                    <input type="hidden" name="action" value="activate">
                    <button class="smallbtn" type="submit">Activate</button>
                  </form>
                <?php endif; ?>

                <a class="btn" style="padding:8px 10px;margin-left:6px" href="/demo_u1/sdp-electroshop/admin/reports_orders.php?vendor_id=<?= $id ?>">Orders</a>
              </td>
            </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- Recent vendor added products -->
    <div class="section">
      <h3>Recent Vendor Added Items</h3>
      <div class="mini">
        <?php if (!$itemsInfo['enabled']): ?>
          ⚠️ Items section not available: <?= e($itemsInfo['reason']) ?>
        <?php else: ?>
          Showing last 30 items. Vendor link used: <b style="color:var(--text)"><?= e($itemsInfo['link_col']) ?></b>
        <?php endif; ?>
      </div>

      <?php if ($itemsInfo['enabled']): ?>
        <div style="overflow:auto;margin-top:10px;border-radius:14px">
          <table>
            <thead>
              <tr>
                <th style="width:90px">Product ID</th>
                <th>Product</th>
                <th style="width:120px">Price</th>
                <th style="width:110px">Stock</th>
                <th style="width:140px">Product Status</th>
                <th style="width:220px">Added Date/Time</th>
                <th>Vendor Details</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($recentItems)): ?>
                <tr><td colspan="7" class="muted" style="padding:16px;font-weight:800">No vendor items found.</td></tr>
              <?php else: ?>
                <?php foreach ($recentItems as $it):
                  $pid = (int)($it['product_id'] ?? 0);
                  $pname = $it['product_name'] ?? 'Product';
                  $price = $it['price'];
                  $stock = $it['stock'];
                  $pstatus = $it['product_status'] ?? '-';
                  $createdAt = $it['created_at'] ?? '';

                  $vid = (int)($it['vendor_id'] ?? 0);
                  $vname = $it['vendor_name'] ?? ('Vendor #'.$vid);
                  $vemail = $it['vendor_email'] ?? '';
                  $vphone = $it['vendor_phone'] ?? '';
                  $vaddr  = $it['vendor_address'] ?? '';
                  $vs = strtolower((string)($it['vendor_status'] ?? 'active'));
                  if (!in_array($vs, ['active','inactive','pending'], true)) $vs = 'active';
                  $vsClass = $vs === 'active' ? 's-active' : ($vs === 'inactive' ? 's-inactive' : 's-pending');
                ?>
                <tr>
                  <td style="font-weight:1000"><?= $pid ?></td>
                  <td>
                    <div style="font-weight:1000"><?= e($pname) ?></div>
                  </td>
                  <td style="font-weight:900">
                    <?= ($price === null || $price === '') ? '-' : '₹'.number_format((float)$price) ?>
                  </td>
                  <td style="font-weight:900">
                    <?= ($stock === null || $stock === '') ? '-' : (int)$stock ?>
                  </td>
                  <td class="muted" style="font-weight:900"><?= e((string)$pstatus) ?></td>
                  <td class="muted" style="font-weight:900">
                    <?= e($createdAt) ?>
                  </td>
                  <td>
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px">
                      <div>
                        <div style="font-weight:1000"><?= e($vname) ?> (ID: <?= $vid ?>)</div>
                        <div class="mini">
                          <?php if ($vemail !== ''): ?>Email: <?= e($vemail) ?><br><?php endif; ?>
                          <?php if ($vphone !== ''): ?>Phone: <?= e($vphone) ?><br><?php endif; ?>
                          <?php if ($vaddr  !== ''): ?>Address: <?= e($vaddr) ?><?php endif; ?>
                        </div>
                      </div>
                      <span class="status <?= $vsClass ?>">
                        <?= $vs === 'active' ? '● Active' : ($vs === 'inactive' ? '● Inactive' : '● Pending') ?>
                      </span>
                    </div>
                  </td>
                </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

  </div>
</body>
</html>
