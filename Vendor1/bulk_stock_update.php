<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('vendor');

if (session_status() === PHP_SESSION_NONE) session_start();

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$vendor_id = (int)($_SESSION['uid'] ?? ($_SESSION['vendor_id'] ?? 0));
$minStock = 5;

// ✅ base folder where images are publicly accessible
$uploadsBase = "/demo_u1/sdp-electroshop/public/uploads/products/";

$msg = "";
$err = "";

/* ---------- helpers ---------- */
function table_has_column(mysqli $conn, string $table, string $col): bool {
  $t = $conn->real_escape_string($table);
  $c = $conn->real_escape_string($col);
  $res = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
  return ($res && $res->num_rows > 0);
}

function product_image_url(?string $val, string $uploadsBase): string {
  $val = trim((string)$val);
  if ($val === '') return "";

  // multiple images: a.jpg,b.jpg or a.jpg|b.jpg -> first
  $val = preg_split('/[,\|]/', $val)[0] ?? $val;
  $val = trim((string)$val);
  if ($val === '') return "";

  $val = str_replace('\\', '/', $val);

  if (preg_match('~^https?://~i', $val)) return $val;
  if (strpos($val, '/') === 0) return $val;

  if (stripos($val, 'demo_u1/sdp-electroshop/') === 0) return '/' . ltrim($val, '/');

  if (stripos($val, 'public/uploads/') === 0 || stripos($val, 'uploads/') === 0 || stripos($val, 'public/') === 0) {
    return "/demo_u1/sdp-electroshop/" . ltrim($val, '/');
  }

  return rtrim($uploadsBase, '/') . '/' . ltrim($val, '/');
}

/* ---------- detect image column ---------- */
$imageCol = "";
if (table_has_column($conn, "products", "image")) $imageCol = "image";
elseif (table_has_column($conn, "products", "image_path")) $imageCol = "image_path";
elseif (table_has_column($conn, "products", "img")) $imageCol = "img";
elseif (table_has_column($conn, "products", "photo")) $imageCol = "photo";
elseif (table_has_column($conn, "products", "thumbnail")) $imageCol = "thumbnail";
elseif (table_has_column($conn, "products", "main_image")) $imageCol = "main_image";
elseif (table_has_column($conn, "products", "product_image")) $imageCol = "product_image";

/** fetch vendor products (low stock first) */
$rows = [];
if ($vendor_id > 0) {
  $selectImg = $imageCol ? ", $imageCol AS image" : ", '' AS image";
  $q = $conn->prepare("
    SELECT id, name, stock_qty $selectImg
    FROM products
    WHERE vendor_id = ?
      AND status='active'
      AND approval_status='approved'
    ORDER BY (stock_qty <= ?) DESC, stock_qty ASC, id DESC
  ");
  $q->bind_param("ii", $vendor_id, $minStock);
  $q->execute();

  $q->bind_result($id, $name, $stock, $image);
  while ($q->fetch()) {
    $rows[] = [
      'id' => (int)$id,
      'name' => (string)$name,
      'stock_qty' => (int)$stock,
      'image' => (string)$image,
    ];
  }
  $q->close();
}

/** handle submit: realistic INCREASE stock */
if (isset($_POST['bulk_update']) && $vendor_id > 0) {
  $adds = $_POST['add'] ?? [];

  if (!is_array($adds) || empty($adds)) {
    $err = "No stock values submitted.";
  } else {
    $conn->begin_transaction();
    try {
      $get = $conn->prepare("
        SELECT stock_qty
        FROM products
        WHERE id = ?
          AND vendor_id = ?
          AND status='active'
          AND approval_status='approved'
        LIMIT 1
      ");

      $up = $conn->prepare("
        UPDATE products
        SET stock_qty = ?
        WHERE id = ?
          AND vendor_id = ?
          AND status='active'
          AND approval_status='approved'
      ");

      foreach ($adds as $pid => $val) {
        $pid = (int)$pid;
        $val = trim((string)$val);
        if ($pid <= 0) continue;
        if ($val === '') continue;

        if (!preg_match('/^-?\d+$/', $val)) continue;
        $delta = (int)$val;
        if ($delta < 0) continue;

        $get->bind_param("ii", $pid, $vendor_id);
        $get->execute();
        $get->bind_result($cur);
        if (!$get->fetch()) {
          $get->free_result();
          continue;
        }
        $get->free_result();

        $cur = (int)$cur;
        $new = $cur + $delta;
        if ($new < $minStock) $new = $minStock;

        $up->bind_param("iii", $new, $pid, $vendor_id);
        $up->execute();
      }

      $get->close();
      $up->close();
      $conn->commit();

      $msg = "✅ Stock updated successfully!";

      // reload after save
      $rows = [];
      $selectImg = $imageCol ? ", $imageCol AS image" : ", '' AS image";
      $q = $conn->prepare("
        SELECT id, name, stock_qty $selectImg
        FROM products
        WHERE vendor_id = ?
          AND status='active'
          AND approval_status='approved'
        ORDER BY (stock_qty <= ?) DESC, stock_qty ASC, id DESC
      ");
      $q->bind_param("ii", $vendor_id, $minStock);
      $q->execute();
      $q->bind_result($id, $name, $stock, $image);
      while ($q->fetch()) {
        $rows[] = [
          'id' => (int)$id,
          'name' => (string)$name,
          'stock_qty' => (int)$stock,
          'image' => (string)$image,
        ];
      }
      $q->close();

    } catch (Throwable $t) {
      $conn->rollback();
      $err = "Update failed: " . $t->getMessage();
    }
  }
}

$lowCount = 0;
foreach ($rows as $r) if ((int)$r['stock_qty'] <= $minStock) $lowCount++;
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>Bulk Stock Update</title>
  <style>
    :root{
      --bg1:#f4f7ff; --bg2:#eef3ff;
      --text:rgba(12,20,40,.92); --muted:rgba(12,20,40,.62);
      --line:rgba(20,40,90,.14);
      --a:#2563eb; --b:#7c3aed;
      --warn:#f59e0b; --ok:#22c55e; --bad:#ef4444;
      --r:22px;
    }
    *{box-sizing:border-box}
    body{
      margin:0;min-height:100vh;color:var(--text);font-family:system-ui;
      background:
        radial-gradient(1000px 580px at 12% 22%, rgba(37,99,235,.16), transparent 60%),
        radial-gradient(980px 560px at 88% 25%, rgba(124,58,237,.14), transparent 62%),
        linear-gradient(180deg,var(--bg1),var(--bg2));
      overflow-x:hidden;
    }
    .wrap{max-width:none;width:100%;padding:24px 16px 90px}
    @media(min-width:1200px){ .wrap{padding:26px 28px 100px} }

    .nav{
      display:flex;justify-content:space-between;align-items:center;gap:12px;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.70);backdrop-filter:blur(14px);
      box-shadow:0 18px 60px rgba(0,0,0,.06);
      transform:translateY(-6px);opacity:0;animation:drop .6s ease forwards;
      position:sticky;top:10px;z-index:20;
    }
    @keyframes drop{to{transform:translateY(0);opacity:1}}

    .navLeft{display:flex;align-items:center;gap:10px}
    .brand{display:flex;align-items:center;gap:10px;font-weight:1000;letter-spacing:.3px}
    .spark{
      width:38px;height:38px;border-radius:14px;
      background:linear-gradient(135deg, rgba(37,99,235,.95), rgba(124,58,237,.95));
      box-shadow:0 14px 40px rgba(37,99,235,.25);
      position:relative;overflow:hidden;
    }
    .spark:after{
      content:""; position:absolute; inset:-40%;
      background:linear-gradient(90deg, transparent, rgba(255,255,255,.35), transparent);
      transform:rotate(25deg);
      animation:shine 2.2s linear infinite;
    }
    @keyframes shine{to{transform:translateX(120%) rotate(25deg)}}

    .navRight{display:flex;gap:10px;align-items:center;flex-wrap:wrap;justify-content:flex-end}
    .chip{
      display:inline-flex;align-items:center;gap:8px;
      padding:9px 12px;border-radius:999px;border:1px solid var(--line);
      background:rgba(255,255,255,.78);color:var(--muted);font-weight:900;font-size:13px;
    }
    .dot{width:10px;height:10px;border-radius:50%}
    .dot.warn{background:var(--warn)}
    .dot.ok{background:var(--ok)}

    .btn2{
      padding:10px 12px;border-radius:14px;border:1px solid rgba(0,0,0,.12);
      background:#fff;font-weight:1000;color:rgba(12,20,40,.9);
      cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:8px;
      transition:transform .15s ease, box-shadow .15s ease;
    }
    .btn2:hover{transform:translateY(-1px);box-shadow:0 14px 40px rgba(0,0,0,.08)}
    .btn2.primary{
      border:none;color:#fff;
      background:linear-gradient(90deg, rgba(37,99,235,.95), rgba(124,58,237,.95));
      box-shadow:0 18px 60px rgba(37,99,235,.22);
    }

    .hero{
      margin-top:14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.65);backdrop-filter:blur(14px);
      padding:16px;box-shadow:0 20px 70px rgba(0,0,0,.06);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards .08s;
    }
    @keyframes rise{to{transform:translateY(0);opacity:1}}
    .muted{color:var(--muted)}
    .heroTop{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-end}
    .hero h1{margin:0;font-size:20px}
    .sub{margin:6px 0 0;font-weight:800}

    .tools{
      margin-top:12px;
      display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between
    }
    .toolsLeft{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
    input[type="text"], input[type="number"]{
      padding:11px 12px;border-radius:16px;border:1px solid rgba(20,40,90,.14);
      background:rgba(255,255,255,.90);outline:none;
      min-width:240px;font-weight:800;
      transition:box-shadow .15s ease, transform .15s ease;
    }
    input[type="number"]{min-width:140px;width:160px}
    input:focus{box-shadow:0 0 0 5px rgba(37,99,235,.10);border-color:rgba(37,99,235,.35);transform:translateY(-1px)}

    .grid{
      margin-top:14px;
      display:grid;
      grid-template-columns:repeat(4,1fr);
      gap:12px;
    }
    @media(max-width:1200px){.grid{grid-template-columns:repeat(3,1fr)}}
    @media(max-width:900px){.grid{grid-template-columns:repeat(2,1fr)}}
    @media(max-width:520px){.grid{grid-template-columns:1fr}}

    .cardP{
      border:1px solid rgba(20,40,90,.14);
      border-radius:22px;
      background:rgba(255,255,255,.88);
      overflow:hidden;
      position:relative;
      transform:translateY(10px);
      opacity:0;
      animation:pop .55s ease forwards;
      transition:transform .18s ease, box-shadow .18s ease;
    }
    @keyframes pop{to{transform:translateY(0);opacity:1}}
    .cardP:hover{transform:translateY(-2px);box-shadow:0 18px 60px rgba(0,0,0,.10)}

    /* ✅ CLEAR image area: larger + no scaling + no blur */
    .imgWrap{
      height:190px;
      background:linear-gradient(120deg, rgba(37,99,235,.08), rgba(124,58,237,.07));
      display:flex;align-items:center;justify-content:center;
      position:relative;
      overflow:hidden;
      padding:10px;
    }
    .imgWrap img{
      width:100%;
      height:100%;
      object-fit:contain;
      object-position:center;
      display:block;
      background:#fff;
      border-radius:16px;
      padding:0;                 /* ✅ remove padding that caused softness */
      transform:none;            /* ✅ remove scaling */
      filter:none;               /* ✅ no filters */
      image-rendering:auto;
      -webkit-font-smoothing:antialiased;
      box-shadow:0 10px 26px rgba(0,0,0,.08);
    }

    .bodyP{padding:12px}
    .nameP{font-weight:1000;line-height:1.2}
    .rowP{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:10px}
    .badge{
      display:inline-flex;align-items:center;gap:8px;
      padding:8px 10px;border-radius:999px;border:1px solid rgba(20,40,90,.14);
      background:rgba(255,255,255,.85);
      font-weight:1000;font-size:13px;color:rgba(12,20,40,.78)
    }
    .badge.low{border-color:rgba(245,158,11,.35);background:rgba(245,158,11,.14)}
    .pulseLow{
      position:absolute; inset:10px auto auto 10px;
      padding:8px 10px;border-radius:999px;
      background:rgba(245,158,11,.18);
      border:1px solid rgba(245,158,11,.30);
      font-weight:1000;font-size:12.5px;
      animation:glow 1.3s ease-in-out infinite;
      backdrop-filter:blur(10px);
      z-index:2;
    }
    @keyframes glow{
      0%,100%{transform:translateY(0);box-shadow:none}
      50%{transform:translateY(-1px);box-shadow:0 16px 40px rgba(245,158,11,.18)}
    }

    .addBox{display:flex;align-items:center;gap:8px;margin-top:10px}
    .addBox label{font-weight:1000;color:rgba(12,20,40,.75);font-size:13px}
    .addBox input{
      min-width:0;width:120px;
      padding:10px 10px;border-radius:14px;
      border:1px solid rgba(20,40,90,.14);
      background:rgba(255,255,255,.92);
      font-weight:1000;
    }

    .saveBar{
      position:fixed;left:0;right:0;bottom:0;z-index:30;
      padding:12px 16px;
      background:rgba(255,255,255,.72);
      border-top:1px solid rgba(20,40,90,.14);
      backdrop-filter:blur(14px);
      box-shadow:0 -18px 70px rgba(0,0,0,.08);
      display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;
    }
    .saveBar .hint{font-size:13px;font-weight:900;color:var(--muted)}

    /* ✅ FULLSCREEN CRACKER BACKGROUND (only on success) */
    .cracker{
      position:fixed; inset:0;
      display:none;
      z-index:9998;
      pointer-events:none;
      overflow:hidden;
    }
    .cracker.on{display:block;}
    .cracker:before, .cracker:after{
      content:"";
      position:absolute; inset:-20%;
      background:
        radial-gradient(circle at 10% 20%, rgba(245,158,11,.95) 0 4px, transparent 5px),
        radial-gradient(circle at 25% 35%, rgba(37,99,235,.95) 0 4px, transparent 5px),
        radial-gradient(circle at 45% 25%, rgba(124,58,237,.90) 0 4px, transparent 5px),
        radial-gradient(circle at 60% 40%, rgba(34,197,94,.90) 0 4px, transparent 5px),
        radial-gradient(circle at 80% 28%, rgba(239,68,68,.85) 0 4px, transparent 5px),
        radial-gradient(circle at 90% 50%, rgba(245,158,11,.85) 0 4px, transparent 5px),
        radial-gradient(circle at 15% 70%, rgba(37,99,235,.80) 0 4px, transparent 5px),
        radial-gradient(circle at 55% 75%, rgba(124,58,237,.75) 0 4px, transparent 5px),
        radial-gradient(circle at 78% 72%, rgba(34,197,94,.75) 0 4px, transparent 5px);
      opacity:.65;
      animation:crackerMove 1.8s linear infinite;
      filter:drop-shadow(0 14px 30px rgba(0,0,0,.10));
    }
    .cracker:after{
      opacity:.35;
      transform:rotate(8deg);
      animation-duration:2.5s;
    }
    @keyframes crackerMove{
      0%{transform:translateY(-18px)}
      100%{transform:translateY(28px)}
    }

    /* popup */
    .popBack{
      position:fixed;inset:0;display:none;align-items:center;justify-content:center;
      background:rgba(2,6,23,.46);z-index:9999;padding:16px;
    }
    .pop{
      width:min(520px,100%);
      border-radius:22px;
      background:#fff;
      border:1px solid rgba(0,0,0,.10);
      box-shadow:0 30px 90px rgba(0,0,0,.26);
      overflow:hidden;
      transform:scale(.95);
      opacity:0;
      animation:popIn .28s ease forwards;
      position:relative;
    }
    @keyframes popIn{to{transform:scale(1);opacity:1}}
    .popHead{
      padding:14px 16px;
      background:linear-gradient(90deg, rgba(37,99,235,.14), rgba(124,58,237,.12));
      border-bottom:1px solid rgba(0,0,0,.08);
      display:flex;justify-content:space-between;align-items:center;gap:10px;
    }
    .popHead b{font-weight:1100}
    .popBody{
      padding:16px;
      color:rgba(12,20,40,.84);
      font-weight:900;
    }
    .popActions{
      padding:14px 16px;
      display:flex;gap:10px;justify-content:flex-end;
      border-top:1px solid rgba(0,0,0,.08);
    }
  </style>
</head>
<body>
  <div class="wrap">

    <div class="nav">
      <div class="navLeft">
        <div class="spark"></div>
        <div class="brand">ElectroCart • Bulk Stock</div>
      </div>

      <div class="navRight">
        <span class="chip"><span class="dot warn"></span> Low: <?= (int)$lowCount ?></span>
        <span class="chip"><span class="dot ok"></span> Min final: <?= (int)$minStock ?></span>
        <span class="chip"><?= e($_SESSION['name'] ?? '') ?></span>
        <a class="btn2" href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
        <button class="btn2 primary" type="button" onclick="submitBulk()">Save Bulk Stock</button>
      </div>
    </div>

    <div class="hero">
      <div class="heroTop">
        <div>
          <h1>Bulk Stock Update (Realistic)</h1>
          <div class="sub muted">Enter quantity to <b>ADD</b> in stock (it increases stock). Low-stock products appear first.</div>
        </div>
        <div class="muted" style="font-weight:900">
          Tip: Leave blank to skip. Negative not allowed.
        </div>
      </div>

      <div class="tools">
        <div class="toolsLeft">
          <input type="text" id="search" placeholder="Search product name..." oninput="filterCards()" />
          <input type="number" id="setAll" min="0" value="5" />
          <button class="btn2" type="button" onclick="applyVisibleAdd()">Set visible ADD</button>
         
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
          <button class="btn2" type="button" onclick="clearAllAdds()">Clear all</button>
          <button class="btn2 primary" type="button" onclick="submitBulk()">Save Bulk Stock</button>
        </div>
      </div>

      <?php if ($err): ?>
        <div style="margin-top:12px;padding:12px;border-radius:18px;border:1px solid rgba(239,68,68,.25);background:rgba(239,68,68,.08);font-weight:900">
          ❌ <?= e($err) ?>
        </div>
      <?php endif; ?>

      <?php if (empty($rows)): ?>
        <div style="margin-top:12px;padding:12px;border-radius:18px;border:1px solid rgba(20,40,90,.14);background:rgba(255,255,255,.75);font-weight:900" class="muted">
          No active approved products found.
        </div>
      <?php endif; ?>
    </div>

    <form id="bulkForm" method="post">
      <input type="hidden" name="bulk_update" value="1" />

      <div class="grid" id="grid">
        <?php foreach ($rows as $i => $r): ?>
          <?php
            $isLow = ((int)$r['stock_qty'] <= $minStock);
            $imgUrl = product_image_url($r['image'] ?? '', $uploadsBase);

            $fallbackSvg = "data:image/svg+xml;charset=UTF-8," . rawurlencode(
              '<svg xmlns="http://www.w3.org/2000/svg" width="900" height="600">
                <defs>
                  <linearGradient id="g" x1="0" x2="1">
                    <stop offset="0" stop-color="#dbeafe"/>
                    <stop offset="1" stop-color="#ede9fe"/>
                  </linearGradient>
                </defs>
                <rect width="100%" height="100%" fill="url(#g)"/>
                <text x="50%" y="50%" dominant-baseline="middle" text-anchor="middle"
                      font-family="Arial" font-size="34" fill="#1f2937" font-weight="700">No Image</text>
              </svg>'
            );
            if ($imgUrl === '') $imgUrl = $fallbackSvg;
          ?>
          <div class="cardP"
               style="animation-delay: <?= (float)min(0.35, $i * 0.02) ?>s"
               data-name="<?= e(mb_strtolower($r['name'] ?? '')) ?>"
               data-low="<?= $isLow ? '1' : '0' ?>">
            <?php if ($isLow): ?>
              <div class="pulseLow">⚠ Low Stock</div>
            <?php endif; ?>

            <div class="imgWrap">
              <img
                src="<?= e($imgUrl) ?>"
                alt="<?= e($r['name'] ?? 'Product') ?>"
                loading="lazy"
                decoding="async"
                onerror="this.onerror=null;this.src='<?= e($fallbackSvg) ?>';"
              />
            </div>

            <div class="bodyP">
              <div class="nameP"><?= e($r['name'] ?? 'Product') ?></div>

              <div class="rowP">
                <span class="badge <?= $isLow ? 'low' : '' ?>">
                  Current: <?= (int)$r['stock_qty'] ?>
                </span>
                <span class="badge">
                  ID: <?= (int)$r['id'] ?>
                </span>
              </div>

              <div class="addBox">
                <label>ADD</label>
                <input
                  type="number"
                  name="add[<?= (int)$r['id'] ?>]"
                  min="0"
                  placeholder="0"
                  inputmode="numeric"
                  oninput="markChanged(this)"
                />
                <span class="muted" style="font-weight:900;font-size:12.5px">
                  Final ≥ <?= (int)$minStock ?>
                </span>
              </div>

              <div class="muted" style="margin-top:10px;font-weight:900;font-size:12.5px">
                After saving, stock will increase realistically.
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </form>

  </div>

  <div class="saveBar">
    <div class="hint">
      ✅ Bulk Update = Adds stock. Min final stock = <?= (int)$minStock ?>. Leave blank to skip.
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn2" type="button" onclick="window.scrollTo({top:0,behavior:'smooth'})">Top</button>
      <a class="btn2" href="/demo_u1/sdp-electroshop/vendor/dashboard.php">Dashboard</a>
      <button class="btn2 primary" type="button" onclick="submitBulk()">Save Bulk Stock</button>
    </div>
  </div>

  <!-- ✅ fullscreen cracker -->
  <div class="cracker" id="cracker"></div>

  <div class="popBack" id="popBack">
    <div class="pop" id="popBox">
      <div class="popHead">
        <b id="popTitle">Status</b>
        <button class="btn2" type="button" onclick="closePop()">✕</button>
      </div>
      <div class="popBody" id="popBody"></div>
      <div class="popActions">
        <button class="btn2" type="button" onclick="closePop()">Close</button>
        <button class="btn2 primary" type="button" onclick="window.location.href='/demo_u1/sdp-electroshop/vendor/dashboard.php'">Go Dashboard</button>
      </div>
    </div>
  </div>

  <script>
    const MIN_STOCK = <?= (int)$minStock ?>;

    function submitBulk(){
      let bad = 0;
      document.querySelectorAll('input[name^="add["]').forEach(inp=>{
        const v = (inp.value || '').trim();
        if (v === '') return;
        const n = parseInt(v, 10);
        if (isNaN(n) || n < 0) bad++;
      });
      if (bad > 0) {
        showPop("❌ Invalid Input", "Please enter only 0 or positive numbers.", false);
        return;
      }
      document.getElementById('bulkForm').submit();
    }

    function filterCards(){
      const q = (document.getElementById('search').value || '').toLowerCase().trim();
      document.querySelectorAll('#grid .cardP').forEach(c=>{
        const name = c.getAttribute('data-name') || '';
        c.style.display = (q === '' || name.includes(q)) ? '' : 'none';
      });
    }

    function applyVisibleAdd(){
      const v = parseInt(document.getElementById('setAll').value || "0", 10);
      const val = isNaN(v) ? 0 : Math.max(v, 0);
      document.querySelectorAll('#grid .cardP').forEach(c=>{
        if (c.style.display === 'none') return;
        const inp = c.querySelector('input[name^="add["]');
        if (inp) { inp.value = val; markChanged(inp); }
      });
      showPop("✅ Done", "Visible products updated.", true);
      setTimeout(closePop, 800);
    }

    function clearAllAdds(){
      document.querySelectorAll('input[name^="add["]').forEach(inp=>{
        inp.value = '';
        inp.style.boxShadow = '';
      });
      showPop("✅ Done", "All ADD values cleared.", true);
      setTimeout(closePop, 700);
    }

    function fixLowToMin(){
      document.querySelectorAll('#grid .cardP').forEach(c=>{
        if (c.getAttribute('data-low') !== '1') return;
        if (c.style.display === 'none') return;

        const badge = c.querySelector('.badge');
        const m = badge ? (badge.textContent || '').match(/Current:\s*(\d+)/i) : null;
        const cur = m ? parseInt(m[1], 10) : 0;

        const need = Math.max(0, MIN_STOCK - cur);
        const inp = c.querySelector('input[name^="add["]');
        if (inp) { inp.value = need; markChanged(inp); }
      });
      showPop("✅ Done", "Low stock prepared to reach minimum.", true);
      setTimeout(closePop, 900);
    }

    function markChanged(inp){
      inp.style.boxShadow = "0 0 0 5px rgba(37,99,235,.10)";
    }

    function showCracker(on){
      const el = document.getElementById('cracker');
      if (!el) return;
      el.classList.toggle('on', !!on);
      if (on) {
        // auto stop after 2.2 sec
        setTimeout(()=>{ el.classList.remove('on'); }, 2200);
      }
    }

    function showPop(title, body, isSuccess){
      document.getElementById('popTitle').textContent = title;
      document.getElementById('popBody').textContent = body;
      document.getElementById('popBack').style.display = 'flex';

      // ✅ fullscreen cracker on success
      if (isSuccess) showCracker(true);
    }

    function closePop(){
      document.getElementById('popBack').style.display = 'none';
    }

    (function(){
      const msg = <?= json_encode((string)$msg, JSON_UNESCAPED_UNICODE) ?>;
      const err = <?= json_encode((string)$err, JSON_UNESCAPED_UNICODE) ?>;
      if (msg) showPop("✅ Saved", msg, true);
      if (err) showPop("❌ Error", err, false);
    })();
  </script>
</body>
</html>