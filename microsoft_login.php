<?php
require_once 'config.php';

$state = bin2hex(random_bytes(16));
$_SESSION['ms_oauth_state'] = $state;

$params = [
    'client_id'     => MS_CLIENT_ID,
    'response_type' => 'code',
    'redirect_uri'  => MS_REDIRECT_URI,
    'response_mode' => 'query',
    'scope'         => 'openid profile email User.Read',
    'state'         => $state,
    'prompt'        => 'select_account'
];

$authUrl = 'https://login.microsoftonline.com/' . MS_TENANT . '/oauth2/v2.0/authorize?' . http_build_query($params);
header('Location: ' . $authUrl);
exit;