<?php
require_once 'functions.php';

$pdo = getDB();

$demoSub    = 'local_demo_user_001';
$demoEmail  = 'student.demo@localhost.local';
$demoName   = 'طالب تجريبي (XAMPP)';
$demoAvatar = '';

$stmt = $pdo->prepare('SELECT id, name, email, avatar_url FROM users WHERE google_sub = :sub LIMIT 1');
$stmt->execute([':sub' => $demoSub]);
$user = $stmt->fetch();

if (!$user) {
    $ins = $pdo->prepare('INSERT INTO users (google_sub, email, name, avatar_url) VALUES (:sub, :email, :name, :avatar)');
    $ins->execute([
        ':sub'    => $demoSub,
        ':email'  => $demoEmail,
        ':name'   => $demoName,
        ':avatar' => $demoAvatar
    ]);
    $userId = (int) $pdo->lastInsertId();
} else {
    $userId = (int) $user['id'];
}

session_regenerate_id(true);
$_SESSION['user'] = [
    'id'         => $userId,
    'name'       => $demoName,
    'email'      => $demoEmail,
    'avatar_url' => $demoAvatar
];

$_SESSION['active_session_id'] = getOrCreateLatestSession($userId, $_SESSION['current_mode']);

header('Location: index.php');
exit;