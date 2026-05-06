<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
  session_start();
}

$cfg = require __DIR__ . '/../config/google_oauth.php';

/* 1) Cancelled */
if (!empty($_GET['error'])) {
  header("Location: /demo_u1/sdp-electroshop/auth/login.php?err=Google login cancelled");
  exit;
}

/* 2) CSRF check */
if (
  empty($_GET['state']) ||
  empty($_SESSION['google_oauth_state']) ||
  !hash_equals($_SESSION['google_oauth_state'], $_GET['state'])
) {
  header("Location: /demo_u1/sdp-electroshop/auth/login.php?err=Invalid Google state");
  exit;
}
unset($_SESSION['google_oauth_state']);

/* 3) Code check */
$code = $_GET['code'] ?? '';
if ($code === '') {
  header("Location: /demo_u1/sdp-electroshop/auth/login.php?err=Missing auth code");
  exit;
}

/* 4) Token */
$client = new Google\Client();
$client->setClientId($cfg['client_id']);
$client->setClientSecret($cfg['client_secret']);
$client->setRedirectUri($cfg['redirect_uri']);

$token = $client->fetchAccessTokenWithAuthCode($code);
if (isset($token['error'])) {
  header("Location: /demo_u1/sdp-electroshop/auth/login.php?err=Google token error");
  exit;
}

$client->setAccessToken($token);

/* 5) Verify ID token */
$payload = $client->verifyIdToken();
if (!$payload) {
  header("Location: /demo_u1/sdp-electroshop/auth/login.php?err=Token verification failed");
  exit;
}

$googleId = $payload['sub'];
$email    = $payload['email'];
$name     = $payload['name'] ?? 'User';

/* 6) DB user handling */
$conn->begin_transaction();

$stmt = $conn->prepare("SELECT id, role, name FROM users WHERE google_id=? LIMIT 1");
$stmt->bind_param("s", $googleId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
  $stmt = $conn->prepare("SELECT id, role, name FROM users WHERE email=? LIMIT 1");
  $stmt->bind_param("s", $email);
  $stmt->execute();
  $user = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  if ($user) {
    $upd = $conn->prepare("UPDATE users SET google_id=?, auth_provider='google' WHERE id=?");
    $upd->bind_param("si", $googleId, $user['id']);
    $upd->execute();
    $upd->close();
  } else {
    $role = 'user';
    $null = null;

    $ins = $conn->prepare(
      "INSERT INTO users (role,name,email,password_hash,google_id,auth_provider)
       VALUES (?,?,?,?,?, 'google')"
    );
    $ins->bind_param("sssss", $role, $name, $email, $null, $googleId);
    $ins->execute();
    $user = [
      'id'   => $ins->insert_id,
      'role' => $role,
      'name' => $name
    ];
    $ins->close();
  }
}

$conn->commit();

/* 7) Session */
$_SESSION['uid']  = (int)$user['id'];
$_SESSION['role'] = $user['role'];
$_SESSION['name'] = $user['name'];

/* 8) Redirect */
header("Location: /demo_u1/sdp-electroshop/user/dashbord.php");
exit;
