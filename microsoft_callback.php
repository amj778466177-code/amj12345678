<?php
require_once 'functions.php';

// 1. التحقق من رمز الأمان State
if (!isset($_GET['state'], $_SESSION['ms_oauth_state']) || !hash_equals($_SESSION['ms_oauth_state'], $_GET['state'])) {
    die('خطأ في التحقق من حالة الأمان (Invalid Microsoft OAuth State).');
}
unset($_SESSION['ms_oauth_state']);

if (isset($_GET['error'])) {
    $desc = $_GET['error_description'] ?? $_GET['error'];
    die('فشل تسجيل الدخول عبر Microsoft: ' . htmlspecialchars($desc));
}

if (!isset($_GET['code'])) {
    die('لم يتم استلام رمز التفويض من Microsoft.');
}

// 2. استبدال authorization code بـ access_token
$tokenUrl = 'https://login.microsoftonline.com/' . MS_TENANT . '/oauth2/v2.0/token';
$postFields = [
    'client_id'     => MS_CLIENT_ID,
    'client_secret' => MS_CLIENT_SECRET,
    'code'          => $_GET['code'],
    'redirect_uri'  => MS_REDIRECT_URI,
    'grant_type'    => 'authorization_code',
    'scope'         => 'openid profile email User.Read'
];

$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query($postFields),
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_TIMEOUT        => 20
]);
$tokenResponse = curl_exec($ch);
curl_close($ch);

$tokenData = json_decode($tokenResponse, true);
if (empty($tokenData['access_token'])) {
    $err = $tokenData['error_description'] ?? 'فشل الحصول على رمز الوصول من Microsoft.';
    die('خطأ Token: ' . htmlspecialchars($err));
}

// 3. جلب بيانات المستخدم من Microsoft Graph API
$graphUrl = 'https://graph.microsoft.com/v1.0/me';
$ch = curl_init($graphUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $tokenData['access_token'],
        'Accept: application/json'
    ],
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_TIMEOUT        => 20
]);
$profileResponse = curl_exec($ch);
curl_close($ch);

$msUser = json_decode($profileResponse, true);
$msId   = $msUser['id'] ?? '';
$email  = $msUser['mail'] ?? ($msUser['userPrincipalName'] ?? '');
$name   = $msUser['displayName'] ?? 'مستخدم Microsoft';

if ($msId === '' || $email === '') {
    die('تعذر قراءة البريد الإلكتروني أو المعرّف من حساب Microsoft.');
}

// 4. حفظ المستخدم أو تحديث بياناته في قاعدة البيانات
$pdo = getDB();
$stmt = $pdo->prepare('SELECT id, name, email, avatar_url FROM users WHERE microsoft_sub = :ms_sub OR email = :email LIMIT 1');
$stmt->execute([
    ':ms_sub' => $msId,
    ':email'  => $email
]);
$existingUser = $stmt->fetch();

if ($existingUser) {
    $userId = (int) $existingUser['id'];
    $update = $pdo->prepare('UPDATE users SET microsoft_sub = :ms_sub, name = :name WHERE id = :id');
    $update->execute([
        ':ms_sub' => $msId,
        ':name'   => $name,
        ':id'     => $userId
    ]);
    $avatar = $existingUser['avatar_url'] ?? '';
} else {
    $insert = $pdo->prepare('INSERT INTO users (microsoft_sub, email, name, avatar_url) VALUES (:ms_sub, :email, :name, :avatar)');
    $insert->execute([
        ':ms_sub' => $msId,
        ':email'  => $email,
        ':name'   => $name,
        ':avatar' => null
    ]);
    $userId = (int) $pdo->lastInsertId();
    $avatar = '';
}

// 5. إنشاء جلسة الدخول وتحميل أو إنشاء جلسة محادثة مشفرة للمستخدم
session_regenerate_id(true);
$_SESSION['user'] = [
    'id'         => $userId,
    'name'       => $name,
    'email'      => $email,
    'avatar_url' => $avatar
];

$_SESSION['active_session_id'] = getOrCreateLatestSession($userId, $_SESSION['current_mode']);

header('Location: index.php');
exit;