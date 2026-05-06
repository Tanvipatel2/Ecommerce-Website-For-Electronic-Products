<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (session_status() === PHP_SESSION_NONE) session_start();

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8'); }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/** ✅ Support both $conn and $db from db.php */
$conn = $conn ?? ($db ?? null);
if (!$conn) { die("DB connection not found. Check config/db.php"); }

/* ---------------- image url (your image_path column) ---------------- */
function product_image_url(array $p): string {
  $img = trim((string)($p['image_path'] ?? ''));
  if ($img === '') return "/demo_u1/sdp-electroshop/public/uploads/products/no-image.png";

  if (preg_match('~^https?://~i', $img)) return $img;
  if (strpos($img, "/demo_u1/sdp-electroshop/") === 0) return $img;

  if ($img[0] === '/') return "demo_u1/sdp-electroshop" . $img;
  if (strpos($img, "public/") === 0) return "/demo_u1/sdp-electroshop/" . $img;
  return "/demo_u1
  /demo_u/sdp-electroshop/public/" . ltrim($img, "/");
}

/* ---------------- normalize / compare ---------------- */
function normalize_val($v): string {
  $v = strip_tags((string)$v);
  $v = html_entity_decode($v, ENT_QUOTES, 'UTF-8');
  $v = trim($v);
  if ($v === '') return '—';
  $v = preg_replace('/\s+/', ' ', $v);
  return $v;
}

/** ✅ Only treat as "different" when 2+ real values exist */
function is_row_different_real(array $vals): bool {
  $norm = array_map(fn($x)=> normalize_val($x), $vals);
  $real = array_values(array_filter($norm, fn($x)=>$x !== '—'));
  if (count($real) < 2) return false;
  return count(array_unique($real)) > 1;
}

/** ✅ Show row only if at least 2 products have real values */
function has_two_values(array $vals): bool {
  $norm = array_map(fn($x)=> normalize_val($x), $vals);
  $real = array_filter($norm, fn($x)=>$x !== '—');
  return count($real) >= 2;
}

function money_inr($v){
  if (!is_numeric($v)) return "—";
  return "₹" . number_format((float)$v, 0);
}

/** ✅ Render cell (black text) + missing never looks like a block */
function render_cell(string $val, bool $diff): string {
  $val = normalize_val($val);
  $cls = $diff ? 'diffCell' : 'plainCell';
  if ($val === '—') return '<div class="'.$cls.'"><span class="na">—</span></div>';
  return '<div class="'.$cls.'">'.e($val).'</div>';
}

/* =========================================================
   ✅ Better: extract Camera / Display / Rating separately
   + Overview short (3-4 lines only)
========================================================= */
function split_sentences(string $text): array {
  $text = preg_replace('/\s+/', ' ', trim($text));
  if ($text === '') return [];
  // Split on . ! ? while keeping readable chunks
  $parts = preg_split('/(?<=[\.\!\?])\s+/u', $text);
  $parts = array_values(array_filter(array_map('trim', $parts), fn($s)=>$s !== ''));
  return $parts;
}

function summarize_short(string $text, int $maxChars = 300): string {
  $text = preg_replace('/\s+/', ' ', trim($text));
  if ($text === '') return '—';
  if (mb_strlen($text) <= $maxChars) return $text;
  return rtrim(mb_substr($text, 0, $maxChars)) . "…";
}

/* ------------------------------------------------------
   ✅ Realistic description parsing:
   - Rating (separate)
   - Camera (separate)
   - Display/Screen (separate)
   - Processor/Chip (separate)
   - Battery/Charging (separate)
   - Spec key:value (as before)
   - Highlights bullets (as before)
   - Overview short (3-4 lines only) + does NOT contain camera/display/rating
------------------------------------------------------ */
function description_to_rows(?string $html): array {
  $html = (string)$html;
  if (trim($html) === '') return [];

  // preserve bullets and breaks
  $t = str_ireplace(
    ["</li>", "<li>", "<br>", "<br/>", "<br />", "</p>", "</div>"],
    ["\n", "\n• ", "\n", "\n", "\n", "\n", "\n"],
    $html
  );

  $t = strip_tags($t);
  $t = html_entity_decode($t, ENT_QUOTES, 'UTF-8');
  $t = str_replace(["\r\n","\r"], "\n", $t);
  $t = preg_replace("/\n{2,}/", "\n", $t);
  $t = trim($t);
  if ($t === '') return [];

  $lines = array_filter(array_map('trim', explode("\n", $t)), fn($x)=>$x !== '');

  $rows = [];
  $spec = [];        // key:value pairs
  $bullets = [];     // bullets
  $paras = [];       // normal lines
  $rating = "";      // rating line if present

  foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '') continue;

    // ⭐ Rating (handle "Rating: 4.9/5" or stars)
    if ($rating === '' && preg_match('/rating\s*[:\-]\s*(.+)$/i', $line, $m)) {
      $rating = trim($m[1]);
      continue;
    }

    // bullet
    if (preg_match('/^[\-\*\•\✓]/u', $line)) {
      $clean = preg_replace('/^[\-\*\•\✓\→\›\»\·]+\s*/u', '', $line);
      $clean = trim($clean);
      if ($clean !== '') $bullets[] = $clean;
      continue;
    }

    // key:value
    if (preg_match('/^([A-Za-z][A-Za-z0-9 \/\(\)\&\+\.\,\-]{1,60})\s*[:\-]\s*(.+)$/u', $line, $m)) {
      $k = trim($m[1]);
      $v = trim($m[2]);
      if ($k !== '' && $v !== '' && mb_strlen($k) <= 45) {
        $spec[$k] = $v;
        continue;
      }
    }

    // normal paragraph line
    $paras[] = $line;
  }

  // Build spec rows
  if (!empty($spec)) {
    foreach ($spec as $k => $v) {
      $keyNorm = mb_strtolower("spec_" . $k);
      $keyNorm = preg_replace('/[^a-z0-9]+/i', '_', $keyNorm);
      $keyNorm = trim($keyNorm, "_");
      $rows[$keyNorm] = ['label' => "Product Specifications / " . $k, 'value' => $v];
    }
  }

  // Merge paragraphs and extract key feature sentences
  $fullText = trim(preg_replace('/\s+/', ' ', implode(" ", $paras)));

  // Extract rating also from stars text if not found
  if ($rating === '' && preg_match('/\(\s*([0-9]\.?[0-9]?)\s*\/\s*5\s*\)/i', $fullText, $m)) {
    $rating = $m[1] . "/5";
  }

  $sentences = split_sentences($fullText);

  $cameraSent = [];
  $displaySent = [];
  $chipSent = [];
  $batterySent = [];
  $keepSent = [];

  foreach ($sentences as $s) {
    $ls = mb_strtolower($s);

    // Camera
    if (preg_match('/camera|mp\b|megapixel|ultra[- ]wide|telephoto|zoom|night mode|portrait|sensor|ois|video/i', $s)) {
      $cameraSent[] = $s;
      continue;
    }

    // Display / Screen
    if (preg_match('/display|screen|inch|oled|amoled|retina|hz\b|promotion|resolution|nits|brightness/i', $s)) {
      $displaySent[] = $s;
      continue;
    }

    // Chip / Processor / Performance
    if (preg_match('/chip|processor|bionic|snapdragon|dimensity|exynos|performance|gpu|cpu/i', $s)) {
      $chipSent[] = $s;
      continue;
    }

    // Battery / Charging
    if (preg_match('/battery|mah\b|charging|fast charging|magsafe|wireless/i', $s)) {
      $batterySent[] = $s;
      continue;
    }

    // Keep for Overview
    $keepSent[] = $s;
  }

  // ✅ Put extracted rows first (you asked camera, screen, rating separated)
  if ($rating !== '') {
    $rows['rating'] = ['label' => 'Rating', 'value' => $rating];
  }

  if (!empty($cameraSent)) {
    $rows['camera_feature'] = [
      'label' => 'Camera',
      'value' => summarize_short(implode(" ", $cameraSent), 280)
    ];
  }

  if (!empty($displaySent)) {
    $rows['display_feature'] = [
      'label' => 'Display / Screen',
      'value' => summarize_short(implode(" ", $displaySent), 280)
    ];
  }

  if (!empty($chipSent)) {
    $rows['chip_feature'] = [
      'label' => 'Processor / Performance',
      'value' => summarize_short(implode(" ", $chipSent), 260)
    ];
  }

  if (!empty($batterySent)) {
    $rows['battery_feature'] = [
      'label' => 'Battery / Charging',
      'value' => summarize_short(implode(" ", $batterySent), 260)
    ];
  }

  // Highlights
  if (!empty($bullets)) {
    $rows['highlights'] = [
      'label' => 'Highlights',
      'value' => "• " . implode("\n• ", array_slice($bullets, 0, 10))
    ];
  }

  // ✅ Overview must be short (3–4 lines): keep only leftover sentences and cut length
  $overviewText = trim(implode(" ", $keepSent));
  if ($overviewText === '') {
    // fallback: if everything got extracted, take first 2 sentences from fullText
    $fallback = array_slice($sentences, 0, 2);
    $overviewText = trim(implode(" ", $fallback));
  }
  $rows['overview'] = ['label' => 'Overview', 'value' => summarize_short($overviewText, 280)];

  return $rows;
}

/* =========================================================
   ✅ AJAX SEARCH (same file)
   ========================================================= */
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search') {
  header('Content-Type: application/json; charset=utf-8');

  $q = trim((string)($_GET['q'] ?? ''));
  if ($q === '' || mb_strlen($q) < 1) {
    echo json_encode([]);
    exit;
  }

  $like = "%" . $q . "%";

  $sql = "SELECT id, name, price, image_path
          FROM products
          WHERE name LIKE ?
          ORDER BY name ASC
          LIMIT 12";

  $st = $conn->prepare($sql);
  $st->bind_param("s", $like);
  $st->execute();
  $res = $st->get_result();

  $out = [];
  while ($r = $res->fetch_assoc()) {
    $out[] = [
      "id" => (int)$r["id"],
      "name" => (string)$r["name"],
      "price" => (string)$r["price"],
      "image" => product_image_url($r),
    ];
  }
  echo json_encode($out, JSON_UNESCAPED_UNICODE);
  exit;
}

/* ---------------- Page Params ---------------- */
$mode = (int)($_GET['mode'] ?? 2);
if ($mode !== 3) $mode = 2;

$p1 = (int)($_GET['p1'] ?? 0);
$p2 = (int)($_GET['p2'] ?? 0);
$p3 = (int)($_GET['p3'] ?? 0);

$diffOnly = (int)($_GET['diff'] ?? 0) === 1;
$err = "";

/* ---------------- Fetch Products ---------------- */
function fetch_product(mysqli $conn, int $id): ?array {
  if ($id <= 0) return null;
  $st = $conn->prepare("SELECT * FROM products WHERE id=? LIMIT 1");
  $st->bind_param("i", $id);
  $st->execute();
  $row = $st->get_result()->fetch_assoc();
  $st->close();
  return $row ?: null;
}

$A = $p1 ? fetch_product($conn, $p1) : null;
$B = $p2 ? fetch_product($conn, $p2) : null;
$C = ($mode===3 && $p3) ? fetch_product($conn, $p3) : null;

$selected = array_filter([$p1, $p2, ($mode===3 ? $p3 : 0)], fn($x)=> (int)$x>0);
if (count($selected) !== count(array_unique($selected))) {
  $err = "Please select different products (no duplicates).";
}

$cols = [];
if ($A) $cols[] = $A;
if ($B) $cols[] = $B;
if ($mode===3 && $C) $cols[] = $C;

if (!$err && (isset($_GET['p1']) || isset($_GET['p2']) || isset($_GET['p3']))) {
  if (count($cols) < 2) $err = "Select at least 2 products and click Compare.";
}

$prefill1 = $A['name'] ?? '';
$prefill2 = $B['name'] ?? '';
$prefill3 = $C['name'] ?? '';

/* ---------------- Rows (no layout changes) ---------------- */
$directRows = [
  "Brand" => [
    'label'=>"Brand",
    'A'=>$A['brand'] ?? '—',
    'B'=>$B['brand'] ?? '—',
    'C'=>($mode===3 ? ($C['brand'] ?? '—') : null),
  ],
  "Price" => [
    'label'=>"Price",
    'A'=> money_inr($A['price'] ?? null),
    'B'=> money_inr($B['price'] ?? null),
    'C'=>($mode===3 ? money_inr($C['price'] ?? null) : null),
  ],
  "Stock" => [
    'label'=>"Stock Qty",
    'A'=>$A['stock_qty'] ?? '—',
    'B'=>$B['stock_qty'] ?? '—',
    'C'=>($mode===3 ? ($C['stock_qty'] ?? '—') : null),
  ],
];

$descRowsA = $A ? description_to_rows($A['description'] ?? '') : [];
$descRowsB = $B ? description_to_rows($B['description'] ?? '') : [];
$descRowsC = ($mode===3 && $C) ? description_to_rows($C['description'] ?? '') : [];

/** ✅ Only compare COMMON keys */
$commonKeys = array_intersect(array_keys($descRowsA), array_keys($descRowsB));
if ($mode===3 && $C) {
  $commonKeys = array_intersect($commonKeys, array_keys($descRowsC));
}
$commonKeys = array_values($commonKeys);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Compare Products</title>

  <style>
    :root{
      --bg:#f6f8fb; --card:#fff; --line:rgba(15,23,42,.12);
      --text:#000; --muted:rgba(0,0,0,.60);
      --r:18px; --shadow:0 18px 60px rgba(2,6,23,.10);
      --blue:rgba(37,99,235,1);
      --diffBg: rgba(37,99,235,.06);
      --diffBorder: rgba(37,99,235,.18);
    }
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;display:flex;flex-direction:column;
      font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial;background:var(--bg);color:var(--text);}
    .pageMain{flex:1}
    .wrap{max-width:1200px;margin:18px auto;padding:0 14px;width:100%}
    .card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);box-shadow:var(--shadow)}
    .head{padding:14px 14px}
    .head h1{margin:0;font-size:18px}
    .head p{margin:6px 0 0;color:var(--muted);font-size:13px}
    .row{display:flex;gap:12px;flex-wrap:wrap;padding:14px}
    .pillBtn{border:1px solid var(--line);background:#fff;border-radius:999px;padding:10px 12px;font-weight:900;cursor:pointer;}
    .pillBtn.active{background:rgba(37,99,235,.10);border-color:rgba(37,99,235,.35)}
    .grid{display:grid;gap:12px;grid-template-columns:1fr 1fr;align-items:start;width:100%}
    .grid.three{grid-template-columns:1fr 1fr 1fr}
    @media(max-width:920px){ .grid,.grid.three{grid-template-columns:1fr} }
    .pickCard{padding:12px;border:1px solid var(--line);border-radius:16px;background:#fff}
    .pickCard label{font-size:12px;font-weight:1000;color:var(--muted);display:block;margin-bottom:6px}
    .pickRow{display:flex;gap:10px;align-items:center;position:relative}
    .pickRow input{width:100%;padding:12px 12px;border-radius:12px;border:1px solid var(--line);outline:none;font-weight:800;color:#000;}
    .hiddenId{display:none}
    .hint{font-size:12px;color:var(--muted);margin-top:8px}
    .btnPrimary{border:0;border-radius:14px;padding:12px 14px;font-weight:1000;cursor:pointer;background:var(--blue);color:#fff;}
    .msg{margin:0 14px 14px;border:1px solid rgba(239,68,68,.25);background:rgba(239,68,68,.06);
      border-radius:14px;padding:10px 12px;font-size:13px;color:rgba(127,29,29,.95);font-weight:800;}
    .toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:0 14px 14px;}
    .toggle{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px solid var(--line);border-radius:999px;background:#fff;font-weight:900;font-size:13px;cursor:pointer;color:#000;}
    .toggle input{width:18px;height:18px}

    .tableWrap{overflow:auto;border-top:1px solid var(--line)}
    table{width:100%;border-collapse:separate;border-spacing:0}
    thead th{position:sticky;top:0;background:#fff;z-index:5;border-bottom:1px solid var(--line);}
    th,td{border-bottom:1px solid var(--line);padding:12px;vertical-align:top;text-align:left;min-width:260px;color:#000;}
    th.featureCol, td.featureCol{min-width:240px;width:240px;position:sticky;left:0;z-index:4;background:#fff;border-right:1px solid var(--line);}
    .prodHead{display:flex;gap:12px;align-items:center}
    .prodImg{width:72px;height:72px;border-radius:16px;border:1px solid var(--line);background:#fff;object-fit:contain;}
    .prodName{font-weight:1100;color:#000;}
    .prodMeta{font-size:12px;color:var(--muted);margin-top:4px}

    .diffCell{background: var(--diffBg);border:1px solid var(--diffBorder);border-radius:14px;padding:10px 12px;white-space:pre-wrap;line-height:1.55;font-weight:800;color:#000;}
    .plainCell{white-space:pre-wrap;line-height:1.55;font-weight:800;color:#000;}

    .na{color:var(--muted);font-weight:900;}

    .sectionRow td{background:rgba(2,6,23,.03);font-weight:1000;color:#000;border-bottom:1px solid var(--line);}

    .suggestBox{position:absolute;left:0;right:0;top:52px;background:#fff;border:1px solid var(--line);
      border-radius:14px;box-shadow:var(--shadow);padding:8px;display:none;z-index:50;}
    .sItem{display:flex;align-items:center;gap:10px;padding:10px;border-radius:12px;cursor:pointer;}
    .sItem:hover{background:rgba(37,99,235,.07)}
    .sThumb{width:34px;height:34px;border-radius:10px;border:1px solid var(--line);background:#fff;object-fit:contain;}
    .sName{font-weight:1000;font-size:13px;color:#000;}
    .sMeta{font-size:12px;color:var(--muted)}
  </style>
</head>

<body>
<?php include __DIR__ . "/../partials/header.php"; ?>

<div class="pageMain">
  <div class="wrap">
    <div class="card">
      <div class="head">
        <h1>Compare Products</h1>
        <p>Select 2 (or 3) products and click <b>Compare</b>.</p>
      </div>

      <div class="row" style="padding-top:0">
        <button class="pillBtn <?= $mode===2?'active':'' ?>" type="button" id="mode2">Compare 2</button>
        <button class="pillBtn <?= $mode===3?'active':'' ?>" type="button" id="mode3">Compare 3</button>
      </div>

      <form method="get" class="row" style="padding-top:0" id="cmpForm">
        <input type="hidden" name="mode" id="modeField" value="<?= (int)$mode ?>">
        <input type="hidden" name="diff" id="diffField" value="<?= $diffOnly ? 1 : 0 ?>">

        <div class="grid <?= $mode===3?'three':'' ?>">

          <div class="pickCard">
            <label>Product 1</label>
            <div class="pickRow">
              <input type="text" class="pickInput" data-idx="1" placeholder="Type product name" value="<?= e($prefill1) ?>">
              <input type="hidden" class="hiddenId" name="p1" id="pid1" value="<?= (int)$p1 ?>">
              <div class="suggestBox" id="sbox1"></div>
            </div>
            <div class="hint">Type and click a suggestion.</div>
          </div>

          <div class="pickCard">
            <label>Product 2</label>
            <div class="pickRow">
              <input type="text" class="pickInput" data-idx="2" placeholder="Type product name" value="<?= e($prefill2) ?>">
              <input type="hidden" class="hiddenId" name="p2" id="pid2" value="<?= (int)$p2 ?>">
              <div class="suggestBox" id="sbox2"></div>
            </div>
            <div class="hint">Type and click a suggestion.</div>
          </div>

          <div class="pickCard" id="pick3" style="<?= $mode===3?'':'display:none' ?>">
            <label>Product 3</label>
            <div class="pickRow">
              <input type="text" class="pickInput" data-idx="3" placeholder="Type product name" value="<?= e($prefill3) ?>">
              <input type="hidden" class="hiddenId" name="p3" id="pid3" value="<?= (int)$p3 ?>">
              <div class="suggestBox" id="sbox3"></div>
            </div>
            <div class="hint">Type and click a suggestion.</div>
          </div>

        </div>

        <div style="width:100%;display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap">
          <button class="btnPrimary" type="submit">Compare</button>
        </div>
      </form>

      <div class="toolbar">
        <label class="toggle">
          <input type="checkbox" id="diffOnly" <?= $diffOnly ? 'checked' : '' ?>>
          Show differences only
        </label>
      </div>

      <?php if ($err): ?>
        <div class="msg"><?= e($err) ?></div>
      <?php endif; ?>

      <?php if (!$err && count($cols) >= 2): ?>
        <div class="tableWrap">
          <table>
            <thead>
              <tr>
                <th class="featureCol">Feature</th>
                <?php foreach ($cols as $p): ?>
                  <th>
                    <div class="prodHead">
                      <img class="prodImg" src="<?= e(product_image_url($p)) ?>" alt="">
                      <div>
                        <div class="prodName"><?= e($p['name'] ?? 'Product') ?></div>
                        <div class="prodMeta">
                          <?= e(money_inr($p['price'] ?? '')) ?>
                          <span class="muted">• ID <?= (int)($p['id'] ?? 0) ?></span>
                        </div>
                      </div>
                    </div>
                  </th>
                <?php endforeach; ?>
              </tr>
            </thead>

            <tbody>
              <tr class="sectionRow">
                <td class="featureCol" colspan="<?= 1 + count($cols) ?>">Key specs (from table columns)</td>
              </tr>

              <?php foreach ($directRows as $row): ?>
                <?php
                  $vA = normalize_val($row['A']);
                  $vB = normalize_val($row['B']);
                  $vC = ($mode===3 ? normalize_val((string)$row['C']) : null);

                  $vals = [$vA, $vB];
                  if ($mode===3) $vals[] = (string)$vC;

                  if (!has_two_values($vals)) continue;

                  $diff = is_row_different_real($vals);
                  if ($diffOnly && !$diff) continue;
                ?>
                <tr>
                  <td class="featureCol"><b><?= e($row['label']) ?></b></td>
                  <td><?= render_cell($vA, $diff) ?></td>
                  <td><?= render_cell($vB, $diff) ?></td>
                  <?php if ($mode===3): ?>
                    <td><?= render_cell((string)$vC, $diff) ?></td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>

              <tr class="sectionRow">
                <td class="featureCol" colspan="<?= 1 + count($cols) ?>">Description comparison (Common items only)</td>
              </tr>

              <?php
                $shown = 0;

                foreach ($commonKeys as $k):
                  $label = $descRowsA[$k]['label'] ?? 'Feature';

                  $vA = $A ? normalize_val($descRowsA[$k]['value'] ?? '—') : '—';
                  $vB = $B ? normalize_val($descRowsB[$k]['value'] ?? '—') : '—';
                  $vC = ($mode===3 && $C) ? normalize_val($descRowsC[$k]['value'] ?? '—') : null;

                  $vals = [$vA, $vB];
                  if ($mode===3) $vals[] = (string)$vC;

                  if (!has_two_values($vals)) continue;

                  $diff = is_row_different_real($vals);
                  if ($diffOnly && !$diff) continue;
                  $shown++;
              ?>
                <tr>
                  <td class="featureCol"><b><?= e($label) ?></b></td>
                  <td><?= render_cell($vA, $diff) ?></td>
                  <td><?= render_cell($vB, $diff) ?></td>
                  <?php if ($mode===3): ?>
                    <td><?= render_cell((string)$vC, $diff) ?></td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>

              <?php if ($shown === 0): ?>
                <tr>
                  <td class="featureCol"><b>Note</b></td>
                  <td colspan="<?= count($cols) ?>" style="color:rgba(0,0,0,.7);font-weight:900">
                    No common comparable items found in description.
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <div style="padding:14px;color:rgba(0,0,0,.7);font-weight:900">
          Select at least <b>2 products</b> and click <b>Compare</b>.
        </div>
      <?php endif; ?>

    </div>
  </div>
</div>

<script>
  // ✅ Mode switch (2/3)
  (function(){
    const m2 = document.getElementById('mode2');
    const m3 = document.getElementById('mode3');
    const modeField = document.getElementById('modeField');
    const pick3 = document.getElementById('pick3');
    const pid3 = document.getElementById('pid3');

    function setMode(m){
      modeField.value = m;
      if (m === 3) {
        pick3.style.display = '';
        m3.classList.add('active'); m2.classList.remove('active');
      } else {
        pick3.style.display = 'none';
        m2.classList.add('active'); m3.classList.remove('active');
        if (pid3) pid3.value = 0;
      }
    }
    m2.addEventListener('click', ()=>setMode(2));
    m3.addEventListener('click', ()=>setMode(3));
  })();

  // ✅ diff toggle
  (function(){
    const chk = document.getElementById('diffOnly');
    const diffField = document.getElementById('diffField');
    const form = document.getElementById('cmpForm');
    chk.addEventListener('change', ()=>{
      diffField.value = chk.checked ? "1" : "0";
      form.submit();
    });
  })();

  // ✅ autocomplete (same file ajax)
  (function(){
    const inputs = document.querySelectorAll('.pickInput');

    async function search(q){
      const res = await fetch(`compare.php?ajax=search&q=${encodeURIComponent(q)}`);
      return await res.json();
    }

    function closeAll(){
      [1,2,3].forEach(i=>{
        const box = document.getElementById('sbox'+i);
        if (box) box.style.display = 'none';
      });
    }

    function renderBox(idx, list){
      const box = document.getElementById('sbox'+idx);
      if (!box) return;

      box.innerHTML = '';
      if (!list || !list.length){
        box.style.display = 'none';
        return;
      }

      list.slice(0,8).forEach(item=>{
        const div = document.createElement('div');
        div.className = 'sItem';
        div.innerHTML = `
          <img class="sThumb" src="${item.image || ''}" alt="">
          <div style="min-width:0">
            <div class="sName">${item.name}</div>
            <div class="sMeta">₹${item.price || ''} • ID ${item.id}</div>
          </div>
        `;
        div.addEventListener('click', ()=>{
          document.getElementById('pid'+idx).value = item.id;
          const inp = document.querySelector('.pickInput[data-idx="'+idx+'"]');
          inp.value = item.name;
          box.style.display = 'none';
        });
        box.appendChild(div);
      });

      box.style.display = 'block';
    }

    inputs.forEach(inp=>{
      let t = null;
      inp.addEventListener('input', ()=>{
        const idx = inp.getAttribute('data-idx');
        const q = (inp.value || '').trim();
        document.getElementById('pid'+idx).value = 0;

        if (t) clearTimeout(t);
        if (q.length < 1) { closeAll(); return; }

        t = setTimeout(async ()=>{
          try{
            const list = await search(q);
            renderBox(idx, list);
          }catch(e){
            closeAll();
          }
        }, 180);
      });

      inp.addEventListener('focus', ()=>{
        const idx = inp.getAttribute('data-idx');
        const q = (inp.value || '').trim();
        if (q.length < 1) return;
        search(q).then(list=>renderBox(idx, list)).catch(()=>{});
      });
    });

    document.addEventListener('click', (e)=>{
      let inside = false;
      inputs.forEach(inp=>{
        const idx = inp.getAttribute('data-idx');
        const box = document.getElementById('sbox'+idx);
        if (inp.contains(e.target) || (box && box.contains(e.target))) inside = true;
      });
      if (!inside) closeAll();
    });
  })();
</script>

<?php include __DIR__ . "/../partials/footer.php"; ?>
</body>
</html>
