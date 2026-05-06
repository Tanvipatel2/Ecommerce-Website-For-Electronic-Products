<?php
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/auth.php";
require_role('user');

if (!isset($_SESSION['cart'])) $_SESSION['cart'] = [];

if (!function_exists('e')) {
  function e($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$msg = "";
$err = "";

/* -------- REMOVE ITEM (clean + reliable) -------- */
if (isset($_POST['remove_one'])) {
  $pid = (int)($_POST['remove_one'] ?? 0); // button carries product id
  if ($pid > 0 && isset($_SESSION['cart'][$pid])) {
    unset($_SESSION['cart'][$pid]);
    $msg = "Item removed.";
  } else {
    $err = "Could not remove item (not found in cart).";
  }
}

/* -------- UPDATE CART -------- */
if (isset($_POST['update_cart'])) {
  foreach (($_POST['qty'] ?? []) as $pid => $qty) {
    $pid = (int)$pid;
    $qty = (int)$qty;
    if ($pid <= 0) continue;

    if ($qty <= 0) unset($_SESSION['cart'][$pid]);
    else $_SESSION['cart'][$pid] = $qty;
  }
  $msg = $msg ?: "Cart updated.";
}

/* -------- FETCH CART PRODUCTS -------- */
$ids = array_keys($_SESSION['cart']);
$items = [];
$subtotal = 0.0;

if (!empty($ids)) {
  $placeholders = implode(",", array_fill(0, count($ids), "?"));
  $types = str_repeat("i", count($ids));

  $stmt = $conn->prepare("SELECT id,name,brand,price,stock_qty,image_path,status FROM products WHERE id IN ($placeholders)");
  $stmt->bind_param($types, ...$ids);
  $stmt->execute();
  $res = $stmt->get_result();

  while($p = $res->fetch_assoc()){
    $pid = (int)$p['id'];
    $qty = (int)($_SESSION['cart'][$pid] ?? 0);

    if ($p['status'] !== 'active') { unset($_SESSION['cart'][$pid]); continue; }

    $stock = (int)$p['stock_qty'];
    if ($stock <= 0) { unset($_SESSION['cart'][$pid]); continue; }

    if ($qty > $stock) { $qty = $stock; $_SESSION['cart'][$pid] = $qty; }
    if ($qty <= 0) { unset($_SESSION['cart'][$pid]); continue; }

    $line = $qty * (float)$p['price'];
    $subtotal += $line;
    $items[] = [$p, $qty, $line];
  }
}

$cartCount = array_sum($_SESSION['cart']);
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8"/><meta name="viewport" content="width=device-width,initial-scale=1"/>
  <title>ElectroCart • Cart</title>
  <style>
    :root{
      /* ✅ LIGHT THEME TOKENS (structure unchanged) */
      --bg1:#f6f8ff;
      --bg2:#eef2ff;

      --text:rgba(15,23,42,.92);
      --muted:rgba(15,23,42,.62);

      --line:rgba(15,23,42,.12);

      --accent:#38bdf8;
      --accent2:#8b5cf6;

      --good:#16a34a;
      --bad:#e11d48;

      --r:22px;
      --shadow:0 18px 50px rgba(2,6,23,.10);

      --fieldBg: rgba(255,255,255,.78);
      --fieldBorder: rgba(15,23,42,.12);
    }

    *{box-sizing:border-box}

    body{
  margin:0;
  min-height:100vh;
  display:flex;
  flex-direction:column;
  font-family:system-ui;
  color:var(--text);

  background:
    radial-gradient(900px 520px at 15% 18%, rgba(56,189,248,.20), transparent 60%),
    radial-gradient(800px 560px at 85% 22%, rgba(139,92,246,.16), transparent 60%),
    linear-gradient(180deg,var(--bg1),var(--bg2));
}


  .wrap{
  width:100%;
  max-width:1200px;
  margin:30px auto;
  padding:0 20px;
  flex:1;
  position:relative;
  z-index:1;
}



    .topbar{
      display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;
      padding:14px 14px;border:1px solid var(--line);border-radius:var(--r);
      background:rgba(255,255,255,.82);
      backdrop-filter:blur(14px);
      box-shadow:var(--shadow);
      transform:translateY(10px);opacity:0;animation:rise .6s ease forwards;
    }

    .nav{display:flex;gap:10px;flex-wrap:wrap;align-items:center}

    .nav a{
      text-decoration:none;color:var(--text);opacity:.95;
      padding:10px 12px;border:1px solid rgba(15,23,42,.10);
      border-radius:999px;background:rgba(255,255,255,.74);
      transition:transform .15s ease, opacity .15s ease, background .15s ease;
      box-shadow:0 10px 30px rgba(2,6,23,.08);
    }

    .nav a:hover{opacity:1;transform:translateY(-1px);background:rgba(255,255,255,.92)}

    .pill{
      display:inline-flex;align-items:center;gap:10px;
      padding:10px 12px;border-radius:999px;
      border:1px solid rgba(56,189,248,.35);
      background:rgba(56,189,248,.12);
      font-weight:900;
    }

  .card{
  padding:40px 60px;
  border-radius:var(--r);
  border:1px solid var(--line);
  background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
  box-shadow:var(--shadow);
  backdrop-filter:blur(14px);
  position:relative;
  z-index:1;
}


      border:1px solid var(--line);border-radius:var(--r);
      background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(255,255,255,.78));
      box-shadow:var(--shadow);backdrop-filter:blur(14px);padding:16px;
      transform:translateY(10px);opacity:0;animation:rise .6s .06s ease forwards;
    }

    .muted{color:var(--muted)}

    .msg{
      margin-top:10px;border-radius:16px;padding:12px 12px;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(255,255,255,.70);
      font-size:13.5px;
      box-shadow:0 10px 30px rgba(2,6,23,.06);
    }
    .msg.ok{border-color:rgba(22,163,74,.25)} .msg.ok b{color:var(--good)}
    .msg.err{border-color:rgba(225,29,72,.25)} .msg.err b{color:var(--bad)}

    .tableWrap{
      margin-top:12px;border:1px solid rgba(15,23,42,.10);
      border-radius:18px;overflow:hidden;
      box-shadow:0 10px 30px rgba(2,6,23,.06);
    }

    table{width:100%;border-collapse:collapse}

    th,td{
      padding:12px 12px;border-bottom:1px solid rgba(15,23,42,.08);
      text-align:left;font-size:14px;vertical-align:middle;
    }

    th{
      color:rgba(15,23,42,.72);
      font-size:12.5px;letter-spacing:.3px;text-transform:uppercase;
      background:rgba(2,6,23,.04);
    }

    tr:hover td{background:rgba(2,6,23,.02)}

    .thumb{
      width:44px;height:44px;border-radius:14px;object-fit:cover;
      border:1px solid rgba(15,23,42,.12);
      background:rgba(2,6,23,.04);
    }

    .field{
      border-radius:16px;border:1px solid var(--fieldBorder);
      background:var(--fieldBg);
      overflow:hidden;display:inline-block;
      box-shadow:0 8px 20px rgba(2,6,23,.06);
    }

    input{
      width:88px;border:0;outline:0;background:transparent;color:var(--text);
      padding:12px 12px;font-size:14px;
    }

    .btn{
      cursor:pointer;border:0;padding:12px 14px;border-radius:18px;
      font-weight:900;letter-spacing:.2px;
      transition:transform .15s ease, filter .15s ease;
      background:linear-gradient(90deg,var(--accent),var(--accent2));
      color:#ffffff;text-decoration:none;
      display:inline-flex;align-items:center;gap:10px;justify-content:center;
      box-shadow:0 10px 30px rgba(2,6,23,.10);
    }

    .btn:hover{transform:translateY(-2px);filter:brightness(1.02)}

    .btn.ghost{
      background:rgba(255,255,255,.74);
      color:var(--text);
      border:1px solid rgba(15,23,42,.12);
      font-weight:800;
    }

    .btn.danger{
      background:rgba(225,29,72,.10);
      color:rgba(15,23,42,.92);
      border:1px solid rgba(225,29,72,.22);
    }

    .right{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-top:12px}

    @keyframes rise{to{transform:translateY(0);opacity:1}}
    header,
.header,
.topbar{
  position:relative;
  z-index:9999;
  .dropdown,
.dropdown-menu,
.shop-dropdown{
  position:absolute;
  z-index:10000;
}

}

  </style>
</head>
<body>
  <?php require_once __DIR__ . "/../partials/header.php"; ?>
<div class="wrap">
  <div class="card">
    <h2 style="margin:0 0 6px">Your cart</h2>
    <div class="muted">Update quantities or remove items.</div>

    <?php if ($msg): ?><div class="msg ok"><b>Done:</b> <?= e($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="msg err"><b>Error:</b> <?= e($err) ?></div><?php endif; ?>

    <?php if (empty($items)): ?>
      <div class="muted" style="margin-top:12px">Cart is empty. Go add products.</div>
      <div class="right">
        <a class="btn" href="/demo_u1/sdp-electroshop/user/products.php">Browse products</a>
      </div>
    <?php else: ?>
      <form method="post">
        <div class="tableWrap">
          <table>
            <thead>
              <tr>
                <th>Item</th>
                <th>Price</th>
                <th>Qty</th>
                <th>Line</th>
                <th>Remove</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($items as [$p,$qty,$line]): ?>
                <tr>
                  <td style="font-weight:900">
                    <?php if (!empty($p['image_path'])): ?>
                      <img class="thumb" src="/demo_u1/sdp-electroshop/<?= e($p['image_path']) ?>" alt="">
                    <?php else: ?>
                      <span class="thumb"></span>
                    <?php endif; ?>
                    <span style="margin-left:10px"><?= e($p['name']) ?></span>
                    <div class="muted" style="font-weight:500;font-size:12.5px;margin-left:54px"><?= e($p['brand']) ?></div>
                  </td>

                  <td>₹ <?= number_format((float)$p['price'], 2) ?></td>

                  <td>
                    <div class="field">
                      <input type="number" min="0" max="<?= (int)$p['stock_qty'] ?>" name="qty[<?= (int)$p['id'] ?>]" value="<?= (int)$qty ?>">
                    </div>
                  </td>

                  <td style="font-weight:1000">₹ <?= number_format((float)$line, 2) ?></td>

                  <td>
                    <!-- IMPORTANT: button carries product id directly -->
                    <button class="btn danger" type="submit" name="remove_one" value="<?= (int)$p['id'] ?>">
                      Remove
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="right">
          <div class="muted" style="align-self:center">
            Subtotal: <b style="color:var(--text)">₹ <?= number_format((float)$subtotal, 2) ?></b>
          </div>
          <button class="btn ghost" type="submit" name="update_cart">Update cart</button>
          <a class="btn" href="/demo_u1/sdp-electroshop/user/checkout.php">Checkout</a>
        </div>
      </form>
    <?php endif; ?>
  </div>
</div>



<?php require_once __DIR__ . "/../partials/footer.php"; ?>

</body>
</html>

