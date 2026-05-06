
<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
  session_start();
}

$cfg = require __DIR__ . '/../config/google_oauth.php';

/* CSRF state */
$state = bin2hex(random_bytes(16));
$_SESSION['google_oauth_state'] = $state;

$client = new Google\Client();
$client->setClientId($cfg['client_id']);
$client->setClientSecret($cfg['client_secret']);
$client->setRedirectUri($cfg['redirect_uri']);

$client->addScope('openid');
$client->addScope('email');
$client->addScope('profile');

$client->setState($state);
$client->setPrompt('select_account');

header('Location: ' . $client->createAuthUrl());
exit;
