<?php
// config/auth.php

// ✅ Helps OAuth redirects on localhost (session cookie available for all paths)
ini_set('session.cookie_path', '/');
ini_set('session.cookie_samesite', 'Lax');     // good for localhost OAuth
ini_set('session.cookie_secure', '0');         // keep 0 on http://localhost (set 1 only on https)

// ✅ Start session once
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

// ✅ Safe escape helper
if (!function_exists('e')) {
  function e($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
  }
}

/** ✅ Ensure session is active */
function ensure_session(): void {
  if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
  }
}

/** ✅ Require user to be logged in */
function require_login(): void {
  ensure_session();

  if (empty($_SESSION['uid'])) {
    header("Location: /demo_u1/sdp-electroshop/auth/login.php");
    exit;
  }
}

/** ✅ Require a specific role (case-insensitive + trimmed) */
function require_role(string $role): void {
  ensure_session();

  if (empty($_SESSION['uid']) || empty($_SESSION['role'])) {
    header("Location: /demo_u1/sdp-electroshop/auth/login.php");
    exit;
  }

  $need = strtolower(trim($role));
  $have = strtolower(trim((string)($_SESSION['role'] ?? '')));

  if ($have !== $need) {
    header("Location: /demo_u1/sdp-electroshop/auth/login.php");
    exit;
  }
}

/** ✅ Redirect based on role (user -> /user/dashbord.php) */
function redirect_by_role(): void {
  ensure_session();

  if (empty($_SESSION['uid'])) {
    header("Location: /demo_u1/sdp-electroshop/auth/login.php");
    exit;
  }

  $role = strtolower(trim((string)($_SESSION['role'] ?? 'user')));

  if ($role === 'admin') {
    header("Location: /demo_u1/sdp-electroshop/admin/dashboard.php");
    exit;
  }

  if ($role === 'vendor') {
    header("Location: /demo_u1/sdp-electroshop/vendor/dashboard.php");
    exit;
  }

  // ✅ user dashboard
  header("Location: /demo_u1/sdp-electroshop/user/dashbord.php");
  exit;
}
