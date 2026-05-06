<?php
require_once __DIR__ . "/../config/auth.php";
$_SESSION = [];
if (ini_get("session.use_cookies")) {
  $p = session_get_cookie_params();
  setcookie(session_name(), '', time()-42000, $p["path"], $p["domain"], $p["secure"], $p["httponly"]);
}
session_destroy();
header("Location: /demo_u1/sdp-electroshop/auth/login.php");
exit;
