<?php
require_once 'functions.php';


$errorMessage = null;
$user = $_SESSION['user'] ?? null;
$isLoggedIn = is_array($user) && !empty($user['id']);
$userId = $isLoggedIn ? (int) $user['id'] : 0;

if ($isLoggedIn) {
    // 1. إنشاء جلسة جديدة في قاعدة البيانات
    if (isset($_GET['action']) && $_GET['action'] === 'new_session') {
        $newId = createChatSession($userId, $_SESSION['current_mode'], 'جلسة جديدة');
        $_SESSION['active_session_id'] = $newId;
        header('Location: index.php?session_id=' . $newId);
        exit;
    }

    // 2. حذف جلسة محددة للمستخدم
    if (isset($_GET['delete_session'])) {
        $delId = (int) $_GET['delete_session'];
        deleteUserSession($delId, $userId);
        if ((int) ($_SESSION['active_session_id'] ?? 0) === $delId) {
            unset($_SESSION['active_session_id']);
        }
        header('Location: index.php');
        exit;
    }

    // 3. تحديد الجلسة النشطة الحالية
    if (isset($_GET['session_id'])) {
        $reqSession = getUserSessionById((int) $_GET['session_id'], $userId);
        if ($reqSession) {
            $_SESSION['active_session_id'] = (int) $reqSession['id'];
            if (array_key_exists($reqSession['mode_key'], $MODES)) {
                $_SESSION['current_mode'] = $reqSession['mode_key'];
            }
        }
    }

    if (empty($_SESSION['active_session_id']) || !getUserSessionById((int) $_SESSION['active_session_id'], $userId)) {
        $_SESSION['active_session_id'] = getOrCreateLatestSession($userId, $_SESSION['current_mode']);
    }

    $activeSessionId = (int) $_SESSION['active_session_id'];

    // 4. تبديل وضع التخصص وتحديث الجلسة
    if (isset($_GET['mode']) && array_key_exists($_GET['mode'], $MODES)) {
        $_SESSION['current_mode'] = $_GET['mode'];
        $pdo = getDB();
        $upd = $pdo->prepare('UPDATE chat_sessions SET mode_key = :mode WHERE id = :id AND user_id = :uid');
        $upd->execute([':mode' => $_SESSION['current_mode'], ':id' => $activeSessionId, ':uid' => $userId]);
        header('Location: index.php?session_id=' . $activeSessionId);
        exit;
    }

    // جلب الرسائل المفكوكة التشفير للجلسة الحالية
    $currentMessages = getDecryptedSessionMessages($activeSessionId, $userId);

    // 5. معالجة إرسال رسالة جديدة وحفظها مشفرة في قاعدة البيانات
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    unset($_SESSION['gemini_candidata_models']);
    $prompt = trim((string) ($_POST['prompt'] ?? ''));
    $hasFileInput = isset($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $attachment = $hasFileInput ? processUploadedAttachment($_FILES['attachment']) : ['has_file' => false];

    if (!empty($attachment['error'])) {
        $errorMessage = $attachment['error'];
    } elseif ($prompt === '' && empty($attachment['has_file'])) {
        $errorMessage = 'اكتب سؤالاً أو اختر ملفاً/صورة قبل الإرسال.';
    } else {
        $result = askGeminiWithAttachment($prompt, $_SESSION['current_mode'], $currentMessages, $attachment);

        if (!empty($result['success']) && !empty($result['message'])) {
            $storedUserText = $prompt !== '' ? $prompt : ('تحليل المرفق: ' . ($attachment['name'] ?? 'ملف'));
            saveEncryptedMessageWithAttachment($activeSessionId, $userId, 'user', $storedUserText, $attachment);
            saveEncryptedMessageWithAttachment($activeSessionId, $userId, 'model', $result['message'], []);
            header('Location: index.php?session_id=' . $activeSessionId);
            exit;
        } else {
            $errorMessage = $result['message'] ?? 'لم يتم استلام رد من النموذج.';
        }
    }
}

    $userSessions = getUserSessions($userId);
    $currentMessages = getDecryptedSessionMessages($activeSessionId, $userId);
} else {
    $userSessions = [];
    $currentMessages = [];
    $activeSessionId = 0;
}

$activeModeKey  = $_SESSION['current_mode'];
$activeModeInfo = $MODES[$activeModeKey];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CyberMind AI | مساعد تقنية المعلومات والأمن السيبراني</title>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700;800&family=Fira+Code:wght@400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        :root {
            --bg-dark: #060913;
            --bg-panel: rgba(13, 19, 38, 0.88);
            --border-glass: rgba(0, 255, 136, 0.2);
            --neon-green: #00ff88;
            --neon-blue: #00d2ff;
            --text-main: #e2e8f0;
            --text-muted: #94a3b8;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Cairo', sans-serif;
            background-color: var(--bg-dark);
            background-image:
                radial-gradient(circle at 15% 20%, rgba(0, 255, 136, 0.2) 0%, transparent 40%),
                radial-gradient(circle at 85% 80%, rgba(0, 208, 255, 0.19) 0%, transparent 40%);
            color: var(--text-main);
            height: 100vh;
            display: flex;
            overflow: hidden;
        }

        .sidebar {
            width: 310px;
            background: var(--bg-panel);
            border-left: 1px solid var(--border-glass);
            padding: 20px 16px;
            display: flex;
            flex-direction: column;
            gap: 16px;
            overflow-y: auto;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding-bottom: 14px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        }

        .brand-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: linear-gradient(135deg, var(--neon-green), var(--neon-blue));
            display: flex;
            align-items: center;
            justify-content: center;
            color: #060913b7;
            font-size: 1.25rem;
        }

        .brand h1 {
            font-size: 1.2rem;
            font-weight: 800;
            background: linear-gradient(90deg, var(--neon-green), var(--neon-blue));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .user-card {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(0, 210, 255, 0.25);
            border-radius: 12px;
            padding: 10px 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .user-meta { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .user-avatar { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; border: 1px solid var(--neon-green); }
        .user-name { font-size: 0.85rem; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .user-email { font-size: 0.72rem; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

        .logout-link {
            color: #fca5a5;
            text-decoration: none;
            font-size: 0.8rem;
            padding: 5px 8px;
            border-radius: 8px;
            background: rgba(239, 68, 68, 0.14);
        }

        .google-btn {
            text-decoration: none;
            background:linear-gradient(135deg, #ff0000 0%, #0072ff 100%);
            color: #ffffff;
            font-weight: 700;
            padding: 11px 14px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            font-size: 0.9rem;
        }

        .new-chat-btn {
            text-decoration: none;
            background: rgba(0, 255, 136, 0.14);
            border: 1px solid var(--neon-green);
            color: var(--neon-green);
            padding: 10px;
            border-radius: 12px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-size: 0.9rem;
        }

        .section-label { font-size: 0.78rem; color: var(--text-muted); font-weight: 700; margin-bottom: 6px; }

        .sessions-list, .modes-list { display: flex; flex-direction: column; gap: 6px; }

        .session-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.06);
            border-radius: 10px;
            padding: 8px 10px;
            gap: 6px;
        }

        .session-item.active {
            border-color: var(--neon-green);
            background: rgba(0, 255, 136, 0.1);
        }

        .session-link {
            text-decoration: none;
            color: var(--text-main);
            font-size: 0.82rem;
            flex: 1;
            min-width: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .session-del {
            color: #94a3b8;
            text-decoration: none;
            font-size: 0.78rem;
            padding: 2px 6px;
        }

        .session-del:hover { color: #f87171; }

        .mode-link {
            text-decoration: none;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.06);
            color: var(--text-main);
            padding: 9px 12px;
            border-radius: 10px;
            font-size: 0.85rem;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .mode-link.active {
            background: rgba(0, 210, 255, 0.14);
            border-color: var(--neon-blue);
            color: #fff;
        }

        .main-chat { flex: 1; display: flex; flex-direction: column; }

        .chat-header {
            padding: 14px 24px;
            background: rgba(6, 9, 19, 0.88);
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .crypto-badge {
            font-size: 0.8rem;
            color: var(--neon-green);
            background: rgba(0, 255, 136, 0.1);
            border: 1px solid rgba(0, 255, 136, 0.25);
            padding: 5px 12px;
            border-radius: 50px;
        }

        .messages-container {
            flex: 1;
            overflow-y: auto;
            padding: 24px;
            display: flex;
            flex-direction: column;
            gap: 18px;
        }

        .auth-gate {
            margin: auto;
            text-align: center;
            max-width: 480px;
            background: var(--bg-panel);
            border: 1px solid var(--border-glass);
            padding: 32px 24px;
            border-radius: 50px;
        }

        .auth-gate h2 { margin-bottom: 10px; color: #fff; }
        .auth-gate p { color: var(--text-muted); margin-bottom: 20px; font-size: 0.92rem; }

        .message { display: flex; gap: 12px; max-width: 85%; }
        .message.user { align-self: flex-start; }
        .message.model { align-self: flex-end; flex-direction: row-reverse; }

        .avatar {
            width: 36px;
            height: 36px;
            border-radius: 50px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .message.user .avatar { background: rgba(0, 210, 255, 0.15); color: var(--neon-blue); border: 1px solid var(--neon-blue); }
        .message.model .avatar { background: rgba(0, 255, 136, 0.15); color: var(--neon-green); border: 1px solid var(--neon-green); }

        .bubble {
            background: var(--bg-panel);
            border: 1px solid rgba(255, 255, 255, 0.08);
            padding: 13px 17px;
            border-radius: 16px;
            line-height: 1.75;
            font-size: 0.94rem;
            overflow-x: auto;
        }

        .code-wrapper { background: #03050a; border: 1px solid rgba(0, 255, 136, 0.25); border-radius: 10px; margin: 10px 0; direction: ltr; text-align: left; }
        .code-header { background: rgba(255, 255, 255, 0.05); padding: 6px 12px; display: flex; justify-content: space-between; font-family: 'Fira Code', monospace; font-size: 0.75rem; color: var(--neon-blue); }
        .copy-btn { background: rgba(0, 255, 136, 0.15); color: var(--neon-green); border: 1px solid rgba(0, 255, 136, 0.3); padding: 2px 10px; border-radius: 5px; cursor: pointer; font-family: 'Cairo', sans-serif; }
        .code-wrapper pre { padding: 12px; font-family: 'Fira Code', monospace; font-size: 0.84rem; overflow-x: auto; }
        .inline-code { background: rgba(0, 210, 255, 0.12); color: var(--neon-blue); padding: 2px 6px; border-radius: 4px; font-family: 'Fira Code', monospace; direction: ltr; display: inline-block; }

        .error-alert { background: rgba(239, 68, 68, 0.15); border: 1px solid #ef4444; color: #fca5a5; padding: 12px 16px; border-radius: 12px; }

        .input-area { padding: 16px 24px; background: rgba(6, 9, 19, 0.5); border-top: 1px solid rgba(255, 255, 255, 0.06); }
        .input-box { display: flex; gap: 12px; background: var(--bg-panel); border: 1px solid var(--border-glass); border-radius: 50px; padding: 8px 14px; align-items: center; }
        .input-box textarea { flex: 1; background: transparent; border: none; color: #fff; font-family: 'Cairo', sans-serif; font-size: 0.94rem; resize: none; height: 42px; padding-top: 9px; outline: none; }
        .send-btn { background: linear-gradient(135deg, var(--neon-green), var(--neon-blue)); border: none; width: 42px; height: 42px; border-radius: 50px; color: #060913; font-size: 1.05rem; cursor: pointer; }
    
        .attach-btn {
    background: rgba(0, 210, 255, 0.14);
    border: 1px solid rgba(0, 210, 255, 0.35);
    color: var(--neon-blue);
    width: 42px;
    height: 42px;
    border-radius: 10px;
    font-size: 1rem;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: 0.2s;
}

.attach-btn:hover {
    background: rgba(0, 210, 255, 0.25);
}

.file-preview-bar {
    display: none;
    align-items: center;
    justify-content: space-between;
    background: rgba(0, 210, 255, 0.09);
    border: 1px solid rgba(0, 210, 255, 0.3);
    border-radius: 10px;
    padding: 8px 12px;
    margin-bottom: 10px;
    font-size: 0.85rem;
    color: #e2e8f0;
}

.file-preview-bar.active {
    display: flex;
}

.remove-file-btn {
    background: transparent;
    border: none;
    color: #f87171;
    cursor: pointer;
    font-size: 0.95rem;
}

.msg-attachment {
    margin-bottom: 10px;
    padding: 8px 12px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.05);
    border: 1px solid rgba(0, 210, 255, 0.25);
    font-size: 0.84rem;
}

.msg-attachment img {
    max-width: 280px;
    max-height: 220px;
    border-radius: 8px;
    display: block;
    margin-top: 6px;
}
    </style>
</head>
<body>

    <aside class="sidebar">
        <div class="brand">
            <div class="brand-icon"><i class="fa-solid fa-shield-halved"></i></div>
            <div>
                <h1>CyberMind AI</h1>
                <span style="font-size: 0.72rem; color: var(--text-muted);">Encrypted DB & Google Auth</span>
            </div>
        </div>

        <?php if ($isLoggedIn): ?>
            <div class="user-card">
                <div class="user-meta">
                    <?php if (!empty($user['avatar_url'])): ?>
                        <img src="<?= htmlspecialchars($user['avatar_url']) ?>" alt="Avatar" class="user-avatar">
                    <?php else: ?>
                        <div class="user-avatar" style="display:flex;align-items:center;justify-content:center;"><i class="fa-solid fa-user"></i></div>
                    <?php endif; ?>
                    <div style="min-width:0;">
                        <div class="user-name"><?= htmlspecialchars($user['name']) ?></div>
                        <div class="user-email"><?= htmlspecialchars($user['email']) ?></div>
                    </div>
                </div>
                <a href="logout.php" class="logout-link" title="تسجيل الخروج"><i class="fa-solid fa-right-from-bracket"></i></a>
            </div>

            <a href="index.php?action=new_session" class="new-chat-btn">
                <i class="fa-solid fa-plus"></i> جلسة جديدة
            </a>

            <div>
                <div class="section-label">جلساتي المحفوظة (<?= count($userSessions) ?>)</div>
                <div class="sessions-list">
                    <?php if (empty($userSessions)): ?>
                        <div style="font-size: 0.8rem; color: var(--text-muted);">لا توجد جلسات بعد.</div>
                    <?php else: ?>
                        <?php foreach ($userSessions as $s): ?>
                            <div class="session-item <?= (int) $s['id'] === $activeSessionId ? 'active' : '' ?>">
                                <a href="index.php?session_id=<?= (int) $s['id'] ?>" class="session-link" title="<?= htmlspecialchars($s['title']) ?>">
                                    <i class="fa-regular fa-message"></i> <?= htmlspecialchars($s['title']) ?>
                                </a>
                                <a href="index.php?delete_session=<?= (int) $s['id'] ?>" class="session-del" onclick="return confirm('حذف هذه الجلسة نهائياً؟');" title="حذف">
                                    <i class="fa-solid fa-trash"></i>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <div class="section-label">وضع التخصص للجلسة</div>
                <div class="modes-list">
                    <?php foreach ($MODES as $key => $mode): ?>
                        <a href="index.php?session_id=<?= $activeSessionId ?>&mode=<?= $key ?>" class="mode-link <?= $activeModeKey === $key ? 'active' : '' ?>">
                            <i class="fa-solid <?= $mode['icon'] ?>"></i>
                            <?= htmlspecialchars($mode['title']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php else: ?>
            <a href="google_login.php" class="google-btn">
                <i class="fa-brands fa-google"></i> تسجيل الدخول بحساب Google
            </a>
               <a href="microsoft_login.php" class="google-btn" style="background: #2f2f2f; color: #ffffff; border: 1px solid rgba(255,255,255,0.2); margin-top: 8px;">
    <i class="fa-brands fa-microsoft" style="color: #00a4ef;"></i> تسجيل الدخول بحساب Microsoft
</a>

        <?php endif; ?>
    </aside>

    <main class="main-chat">
        <header class="chat-header">
            <div style="font-weight: 700; color: var(--neon-blue);">
                <?= htmlspecialchars($activeModeInfo['title']) ?>
                <?php if ($isLoggedIn): ?>
                    <span style="font-size: 0.78rem; color: var(--text-muted);"> | جلسة #<?= $activeSessionId ?></span>
                <?php endif; ?>
            </div>
            <div class="crypto-badge">
                <i class="fa-solid fa-lock"></i> تشفير AES-256-CBC في قاعدة البيانات
            </div>
        </header>

        <div class="messages-container" id="messages">
            <?php if (!$isLoggedIn): ?>
                <div class="auth-gate">
                    <h2>سجّل الدخول باستخدام</h2>
                    <p>يتم ربط كل جلسة بحسابك على Google وتشفير جميع رسائلك في قاعدة بيانات MySQL وفك تشفيرها عند عرضها لك فقط.</p>
                    <a href="google_login.php" class="google-btn">
                        <i class="fa-brands fa-google"></i> المتابعة باستخدام حساب Google
                    </a>

                <a href="microsoft_login.php" class="google-btn" style="background: #2f2f2f; color: #ffffff; border: 1px solid rgba(255,255,255,0.2); margin-top: 8px;">
    <i class="fa-brands fa-microsoft" style="color: #00a4ef;"></i> تسجيل الدخول بحساب Microsoft
</a>

                    <a href="demo_login.php" class="new-chat-btn" style="margin-top: 10px;">
    <i class="fa-solid fa-flask"></i> دخول تجريبي سريع (بدون Google)
</a>
                </div>
            <?php else: ?>
                <?php if ($errorMessage): ?>
                    <div class="error-alert">
                        <i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($errorMessage) ?>
                    </div>
                <?php endif; ?>

                <?php if (empty($currentMessages)): ?>
                    <div style="margin: auto; text-align: center; color: var(--text-muted);">
                        <p>ابدأ بكتابة سؤالك في هذه الجلسة ليتم حفظه وتشفيره تلقائياً في قاعدة البيانات.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($currentMessages as $msg): ?>
                        <?php if (!empty($msg['attachment'])): ?>
    <div class="msg-attachment">
        <i class="fa-solid <?= $msg['attachment']['kind'] === 'image' ? 'fa-image' : 'fa-file-lines' ?>" style="color: var(--neon-blue);"></i>
        <strong><?= htmlspecialchars($msg['attachment']['name']) ?></strong>
        <?php if ($msg['attachment']['kind'] === 'image' && !empty($msg['attachment']['stored_path'])): ?>
            <img src="<?= htmlspecialchars($msg['attachment']['stored_path']) ?>" alt="<?= htmlspecialchars($msg['attachment']['name']) ?>">
        <?php endif; ?>
    </div>
<?php endif; ?>
                        <div class="message <?= $msg['role'] ?>">
                            <div class="avatar">
                                <i class="fa-solid <?= $msg['role'] === 'user' ? 'fa-user-astronaut' : 'fa-robot' ?>"></i>
                            </div>
                            <div class="bubble">
                                <?= $msg['role'] === 'model' ? formatReplyPHP($msg['text']) : nl2br(htmlspecialchars($msg['text'])) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>


        

        <?php if ($isLoggedIn): ?>
            <!--div class="input-area">
                <form method="POST" action="index.php?session_id=<?= $activeSessionId ?>" class="input-box" id="chatForm">
                    <textarea name="prompt" id="promptInput" placeholder="اكتب سؤالك هنا..." required></textarea>
                    <button type="submit" class="send-btn" id="submitBtn" title="إرسال">
                        <i class="fa-solid fa-paper-plane"></i>
                    </button>
                </form>
            </div-->


            <div class="input-area">
    <div class="file-preview-bar" id="filePreviewBar">
        <span id="filePreviewName"><i class="fa-solid fa-paperclip"></i> لم يتم اختيار ملف</span>
        <button type="button" class="remove-file-btn" onclick="clearAttachment()" title="إزالة المرفق">
            <i class="fa-solid fa-xmark"></i>
        </button>
    </div>

    <form method="POST" action="index.php?session_id=<?= $activeSessionId ?>" enctype="multipart/form-data" class="input-box" id="chatForm">
        <input type="file" name="attachment" id="attachmentInput" accept="image/*,.pdf,.txt,.md,.csv,.json,.xml,.sql,.php,.py,.js,.html,.css,.c,.cpp,.java,.sh,.log" style="display:none;" onchange="handleFileSelect(this)">
        <button type="button" class="attach-btn" onclick="document.getElementById('attachmentInput').click()" title="إرفاق صورة أو مستند">
            <i class="fa-solid fa-paperclip"></i>
        </button>
        <textarea name="prompt" id="promptInput" placeholder="اكتب سؤالك أو أرفق صورة / مستند للمساعدة..."></textarea>
        <button type="submit" class="send-btn" id="submitBtn" title="إرسال">
            <i class="fa-solid fa-paper-plane"></i>
        </button>
    </form>
</div>
        <?php endif; ?>
        
    </main>

    <script>
        const msgBox = document.getElementById('messages');
        if (msgBox) msgBox.scrollTop = msgBox.scrollHeight;

        const promptInput = document.getElementById('promptInput');
        if (promptInput) {
            promptInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                   const hasFile = document.getElementById('attachmentInput')?.files?.length > 0;
                       if (this.value.trim() !== '' || hasFile) {
                        document.getElementById('submitBtn').innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
                        document.getElementById('chatForm').submit();
                    }
                }
            });
        }

        function copyCode(btn) {
            const code = btn.closest('.code-wrapper').querySelector('code').innerText;
            navigator.clipboard.writeText(code);
            btn.textContent = 'تم النسخ!';
            setTimeout(() => btn.textContent = 'نسخ الكود', 2000);
        }

        function handleFileSelect(input) {
    const bar = document.getElementById('filePreviewBar');
    const nameEl = document.getElementById('filePreviewName');
    if (input.files && input.files.length > 0) {
        nameEl.innerHTML = '<i class="fa-solid fa-paperclip"></i> المرفق: <strong>' + input.files[0].name + '</strong>';
        bar.classList.add('active');
    } else {
        bar.classList.remove('active');
    }
}

function clearAttachment() {
    const input = document.getElementById('attachmentInput');
    if (input) input.value = '';
    document.getElementById('filePreviewBar').classList.remove('active');
}
    </script>
</body>
</html>