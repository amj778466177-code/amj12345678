<?php
require_once 'functions.php';

if (!isset($_GET['state'], $_SESSION['oauth_state']) || !hash_equals($_SESSION['oauth_state'], $_GET['state'])) {
    die('خطأ في التحقق من حالة الأمان (Invalid OAuth State).');
}
unset($_SESSION['oauth_state']);

if (isset($_GET['error'])) {
    die('تم إلغاء تسجيل الدخول أو رفض الصلاحية: ' . htmlspecialchars($_GET['error']));
}

if (!isset($_GET['code'])) {
    die('لم يتم استلام رمز التفويض من Google.');
}

// 1. استبدال authorization code بـ access_token
$tokenUrl = 'https://oauth2.googleapis.com/token';
$postFields = [
    'code'          => $_GET['code'],
    'client_id'     => GOOGLE_CLIENT_ID,
    'client_secret' => GOOGLE_CLIENT_SECRET,
    'redirect_uri'  => GOOGLE_REDIRECT_URI,
    'grant_type'    => 'authorization_code'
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
    die('فشل الحصول على رمز الوصول من Google.');
}

// 2. جلب بيانات حساب المستخدم من Google UserInfo API
$userInfoUrl = 'https://www.googleapis.com/oauth2/v3/userinfo';
$ch = curl_init($userInfoUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $tokenData['access_token']],
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_TIMEOUT        => 20
]);
$userInfoResponse = curl_exec($ch);
curl_close($ch);

$googleUser = json_decode($userInfoResponse, true);
if (empty($googleUser['sub']) || empty($googleUser['email'])) {
    die('تعذر قراءة بيانات الحساب من Google.');
}

// 3. حفظ أو تحديث المستخدم في جدول users
$pdo = getDB();
$stmt = $pdo->prepare('SELECT id, name, email, avatar_url FROM users WHERE google_sub = :sub OR email = :email LIMIT 1');
$stmt->execute([
    ':sub'   => $googleUser['sub'],
    ':email' => $googleUser['email']
]);
$existingUser = $stmt->fetch();

if ($existingUser) {
    $userId = (int) $existingUser['id'];
    $update = $pdo->prepare('UPDATE users SET google_sub = :sub, name = :name, avatar_url = :avatar WHERE id = :id');
    $update->execute([
        ':sub'    => $googleUser['sub'],
        ':name'   => $googleUser['name'] ?? $existingUser['name'],
        ':avatar' => $googleUser['picture'] ?? $existingUser['avatar_url'],
        ':id'     => $userId
    ]);
} else {
    $insert = $pdo->prepare('INSERT INTO users (google_sub, email, name, avatar_url) VALUES (:sub, :email, :name, :avatar)');
    $insert->execute([
        ':sub'    => $googleUser['sub'],
        ':email'  => $googleUser['email'],
        ':name'   => $googleUser['name'] ?? 'مستخدم Google',
        ':avatar' => $googleUser['picture'] ?? null
    ]);
    $userId = (int) $pdo->lastInsertId();
}

// 4. تعيين جلسة المستخدم وتسجيل الدخول
session_regenerate_id(true);
$_SESSION['user'] = [
    'id'         => $userId,
    'name'       => $googleUser['name'] ?? 'مستخدم Google',
    'email'      => $googleUser['email'],
    'avatar_url' => $googleUser['picture'] ?? ''
];

// إنشاء جلسة محادثة افتراضية إذا لم يملك المستخدم أي جلسة
$activeSessionId = getOrCreateLatestSession($userId, $_SESSION['current_mode']);
$_SESSION['active_session_id'] = $activeSessionId;

header('Location: index.php');
exit;