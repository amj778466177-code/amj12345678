<?php
require_once 'config.php';

if (!defined('UPLOAD_DIR')) {
    define('UPLOAD_DIR', __DIR__ . '/uploads/');
}
if (!defined('MAX_UPLOAD_SIZE')) {
    define('MAX_UPLOAD_SIZE', 5 * 1024 * 1024);
}

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

function getDerivedKeys(): array {
    $masterKey = defined('ENCRYPTION_MASTER_KEY') ? (string) ENCRYPTION_MASTER_KEY : '';
    $rawKey = hex2bin($masterKey);
    if ($rawKey === false || strlen($rawKey) < 16) {
        $rawKey = hash('sha256', $masterKey, true);
    }
    $encKey  = hash_hkdf('sha256', $rawKey, 32, 'cybermind-enc-key');
    $authKey = hash_hkdf('sha256', $rawKey, 32, 'cybermind-auth-key');
    return [$encKey, $authKey];
}

function encryptMessage(string $plainText): array {
    [$encKey, $authKey] = getDerivedKeys();
    $cipher = 'AES-256-CBC';
    $ivLen  = openssl_cipher_iv_length($cipher);
    $iv     = random_bytes($ivLen);

    $cipherText = openssl_encrypt($plainText, $cipher, $encKey, OPENSSL_RAW_DATA, $iv);
    if ($cipherText === false) {
        throw new RuntimeException('فشل تشفير الرسالة.');
    }

    $hmac = hash_hmac('sha256', $iv . $cipherText, $authKey, true);

    return [
        'encrypted_content' => base64_encode($cipherText),
        'iv'                => base64_encode($iv . $hmac)
    ];
}

function decryptMessage(string $encryptedBase64, string $ivAndHmacBase64): string {
    [$encKey, $authKey] = getDerivedKeys();
    $cipher = 'AES-256-CBC';
    $ivLen  = openssl_cipher_iv_length($cipher);

    $cipherText = base64_decode($encryptedBase64, true);
    $combined   = base64_decode($ivAndHmacBase64, true);

    if ($cipherText === false || $combined === false || strlen($combined) <= $ivLen) {
        return '[تعذر فك تشفير الرسالة: بيانات تالفة]';
    }

    $iv           = substr($combined, 0, $ivLen);
    $providedHmac = substr($combined, $ivLen);
    $expectedHmac = hash_hmac('sha256', $iv . $cipherText, $authKey, true);

    if (!hash_equals($expectedHmac, $providedHmac)) {
        return '[تنبيه أمني: فشل التحقق من سلامة الرسالة المشفرة]';
    }

    $decrypted = openssl_decrypt($cipherText, $cipher, $encKey, OPENSSL_RAW_DATA, $iv);
    if ($decrypted === false) {
        return '[تعذر فك تشفير الرسالة]';
    }

    return $decrypted;
}

function createChatSession(int $userId, string $modeKey, string $title = 'جلسة جديدة'): int {
    $pdo = getDB();
    $stmt = $pdo->prepare('INSERT INTO chat_sessions (user_id, title, mode_key) VALUES (:user_id, :title, :mode_key)');
    $stmt->execute([
        ':user_id'  => $userId,
        ':title'    => mb_substr($title, 0, 120),
        ':mode_key' => $modeKey
    ]);
    return (int) $pdo->lastInsertId();
}

function getOrCreateLatestSession(int $userId, string $modeKey): int {
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT id FROM chat_sessions WHERE user_id = :user_id ORDER BY updated_at DESC, id DESC LIMIT 1');
    $stmt->execute([':user_id' => $userId]);
    $row = $stmt->fetch();

    if ($row) {
        return (int) $row['id'];
    }
    return createChatSession($userId, $modeKey, 'جلسة جديدة');
}

function getUserSessions(int $userId): array {
    $pdo = getDB();
    $stmt = $pdo->prepare('
        SELECT s.id, s.title, s.mode_key, s.created_at, s.updated_at, COUNT(m.id) AS msg_count
        FROM chat_sessions s
        LEFT JOIN chat_messages m ON m.session_id = s.id AND m.user_id = s.user_id
        WHERE s.user_id = :user_id
        GROUP BY s.id
        ORDER BY s.updated_at DESC, s.id DESC
    ');
    $stmt->execute([':user_id' => $userId]);
    return $stmt->fetchAll();
}

function getUserSessionById(int $sessionId, int $userId): ?array {
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM chat_sessions WHERE id = :id AND user_id = :user_id LIMIT 1');
    $stmt->execute([
        ':id'      => $sessionId,
        ':user_id' => $userId
    ]);
    $session = $stmt->fetch();
    return $session ?: null;
}

function saveEncryptedMessage(int $sessionId, int $userId, string $role, string $plainText, array $attachment = []): void {
    $pdo = getDB();
    $encrypted = encryptMessage($plainText);

    $attName = !empty($attachment['name']) ? encryptMessage((string) $attachment['name'])['encrypted_content'] : null;
    $attMime = !empty($attachment['mime']) ? (string) $attachment['mime'] : null;

    $metaPayload = null;
    if (!empty($attachment['has_file'])) {
        $metaJson = json_encode([
            'kind'        => $attachment['kind'] ?? 'document',
            'stored_path' => $attachment['stored_path'] ?? null,
            'snippet'     => $attachment['extracted_text'] ?? null
        ], JSON_UNESCAPED_UNICODE);
        $metaPayload = encryptMessage($metaJson ?: '{}')['encrypted_content'];
    }

    $stmt = $pdo->prepare('
        INSERT INTO chat_messages
            (session_id, user_id, role, encrypted_content, iv, attachment_name, attachment_mime, attachment_data)
        VALUES
            (:session_id, :user_id, :role, :encrypted_content, :iv, :att_name, :att_mime, :att_data)
    ');
    $stmt->execute([
        ':session_id'        => $sessionId,
        ':user_id'           => $userId,
        ':role'              => $role,
        ':encrypted_content' => $encrypted['encrypted_content'],
        ':iv'                => $encrypted['iv'],
        ':att_name'          => $attName,
        ':att_mime'          => $attMime,
        ':att_data'          => $metaPayload
    ]);

    if ($role === 'user') {
        $check = $pdo->prepare('SELECT title FROM chat_sessions WHERE id = :id AND user_id = :user_id LIMIT 1');
        $check->execute([':id' => $sessionId, ':user_id' => $userId]);
        $sRow = $check->fetch();
        if ($sRow && $sRow['title'] === 'جلسة جديدة') {
            $baseTitle  = trim($plainText) !== '' ? trim($plainText) : ('مرفق: ' . ($attachment['name'] ?? 'ملف'));
            $shortTitle = mb_substr(preg_replace('/\s+/', ' ', $baseTitle), 0, 50);
            $updTitle   = $pdo->prepare('UPDATE chat_sessions SET title = :title WHERE id = :id AND user_id = :user_id');
            $updTitle->execute([':title' => $shortTitle ?: 'جلسة جديدة', ':id' => $sessionId, ':user_id' => $userId]);
        }
    }

    $touch = $pdo->prepare('UPDATE chat_sessions SET updated_at = CURRENT_TIMESTAMP WHERE id = :id AND user_id = :user_id');
    $touch->execute([':id' => $sessionId, ':user_id' => $userId]);
}

function saveEncryptedMessageWithAttachment(
    int $sessionId,
    int $userId,
    string $role,
    string $plainText,
    array $attachment = []
): void {
    saveEncryptedMessage($sessionId, $userId, $role, $plainText, $attachment);
}

function getDecryptedSessionMessages(int $sessionId, int $userId): array {
    $pdo = getDB();
    $stmt = $pdo->prepare('
        SELECT id, role, encrypted_content, iv, attachment_name, attachment_mime, attachment_data, created_at
        FROM chat_messages
        WHERE session_id = :session_id AND user_id = :user_id
        ORDER BY id ASC
    ');
    $stmt->execute([
        ':session_id' => $sessionId,
        ':user_id'    => $userId
    ]);

    $messages = [];
    while ($row = $stmt->fetch()) {
        $attachment = null;
        if (!empty($row['attachment_name'])) {
            $attName = decryptMessage($row['attachment_name'], $row['iv']);
            $meta = [];
            if (!empty($row['attachment_data'])) {
                $decodedMeta = json_decode(decryptMessage($row['attachment_data'], $row['iv']), true);
                if (is_array($decodedMeta)) {
                    $meta = $decodedMeta;
                }
            }
            $attachment = [
                'name'        => $attName,
                'mime'        => $row['attachment_mime'] ?? '',
                'kind'        => $meta['kind'] ?? 'document',
                'stored_path' => $meta['stored_path'] ?? null
            ];
        }

        $messages[] = [
            'id'         => (int) $row['id'],
            'role'       => $row['role'],
            'text'       => decryptMessage($row['encrypted_content'], $row['iv']),
            'attachment' => $attachment,
            'created_at' => $row['created_at']
        ];
    }
    return $messages;
}

function getDecryptedSessionMessagesV2(int $sessionId, int $userId): array {
    return getDecryptedSessionMessages($sessionId, $userId);
}

function deleteUserSession(int $sessionId, int $userId): void {
    $pdo = getDB();
    $stmt = $pdo->prepare('DELETE FROM chat_sessions WHERE id = :id AND user_id = :user_id');
    $stmt->execute([
        ':id'      => $sessionId,
        ':user_id' => $userId
    ]);
}

function geminiHttpRequest(string $url, ?array $payload = null): array {
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'إضافة cURL غير مفعلة في PHP.'];
    }

    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 15,
    ];

    if ($payload !== null) {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    curl_setopt_array($ch, $options);
    $rawResponse = curl_exec($ch);
    $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError   = curl_error($ch);
    curl_close($ch);

    if ($rawResponse === false || $curlError !== '') {
        return ['ok' => false, 'error' => 'فشل الاتصال بخوادم Google: ' . $curlError];
    }

    $decoded = json_decode($rawResponse, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'استجابة غير صالحة من الخادم (HTTP ' . $httpCode . ').'];
    }

    if ($httpCode < 200 || $httpCode >= 300 || isset($decoded['error'])) {
        return [
            'ok'        => false,
            'http_code' => $httpCode,
            'error'     => $decoded['error']['message'] ?? ('خطأ HTTP رقم ' . $httpCode)
        ];
    }

    return ['ok' => true, 'http_code' => $httpCode, 'data' => $decoded];
}

function getCandidateModels(): array {
    if (!empty($_SESSION['gemini_candidate_models']) && is_array($_SESSION['gemini_candidate_models'])) {
        return $_SESSION['gemini_candidate_models'];
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode(GEMINI_API_KEY);
    $res = geminiHttpRequest($url, null);
    if (!$res['ok']) {
        return ['__error__' => $res['error']];
    }

    $flashModels = [];
    $otherModels = [];

    foreach ($res['data']['models'] ?? [] as $m) {
        $cleanName = preg_replace('#^models/#', '', (string) ($m['name'] ?? ''));
        $methods   = $m['supportedGenerationMethods'] ?? [];
        if ($cleanName !== '' && in_array('generateContent', $methods, true)) {
            if (stripos($cleanName, 'flash') !== false) {
                $flashModels[] = $cleanName;
            } else {
                $otherModels[] = $cleanName;
            }
        }
    }

    $candidates = array_values(array_unique(array_merge($flashModels, $otherModels)));
    if (!empty($candidates)) {
        $_SESSION['gemini_candidate_models'] = $candidates;
    }
    return $candidates;
}

function askGemini(string $userMessage, string $modeKey, array $history, array $attachment = []): array {
    global $MODES;

    $apiKey = defined('GEMINI_API_KEY') ? trim((string) GEMINI_API_KEY) : '';
    if ($apiKey === '' || $apiKey === 'YOUR_GEMINI_API_KEY_HERE' || $apiKey === 'ضع_مفتاح_GEMINI_API_الجديد_هنا') {
        return ['success' => false, 'message' => 'لم تقم بإدخال مفتاح GEMINI_API_KEY الصحيح في config.php.'];
    }

    $candidates = getCandidateModels();
    if (isset($candidates['__error__'])) {
        return ['success' => false, 'message' => 'خطأ في قائمة النماذج: ' . $candidates['__error__']];
    }
    if (empty($candidates)) {
        return ['success' => false, 'message' => 'لا توجد نماذج تدعم generateContent لهذا المفتاح.'];
    }

    $systemPrompt = $MODES[$modeKey]['prompt'] ?? $MODES['general']['prompt'];
    $contents = [];

    foreach (array_slice($history, -12) as $item) {
        if (!isset($item['role'], $item['text'])) {
            continue;
        }
        $contents[] = [
            'role'  => $item['role'] === 'user' ? 'user' : 'model',
            'parts' => [['text' => (string) $item['text']]]
        ];
    }

    $currentParts = [];

    if (!empty($attachment['has_file'])) {
        if (!empty($attachment['base64_inline']) && !empty($attachment['mime'])) {
            $currentParts[] = [
                'inlineData' => [
                    'mimeType' => $attachment['mime'],
                    'data'     => $attachment['base64_inline']
                ]
            ];
        } elseif (!empty($attachment['extracted_text'])) {
            $docBlock = "المستند المرفق (" . ($attachment['name'] ?? 'document') . "):\n```\n" . $attachment['extracted_text'] . "\n```";
            $currentParts[] = ['text' => $docBlock];
        }
    }

    $promptText = trim($userMessage) !== ''
        ? $userMessage
        : 'حلل المرفق المرفوع واشرح محتواه أو ساعدني في المطلوب منه بدقة.';

    $currentParts[] = ['text' => $promptText];

    $contents[] = [
        'role'  => 'user',
        'parts' => $currentParts
    ];

    $payload = [
        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
        'contents'          => $contents,
        'generationConfig'  => ['temperature' => 0.7, 'maxOutputTokens' => 2048]
    ];

    $lastError = 'تعذر الحصول على رد.';
    foreach ($candidates as $index => $model) {
        $modelSlug = preg_replace('#^models/#', '', (string) $model);
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelSlug) . ':generateContent?key=' . urlencode($apiKey);
        $res = geminiHttpRequest($url, $payload);

        if ($res['ok']) {
            $replyText = $res['data']['candidates'][0]['content']['parts'][0]['text'] ?? null;
            if (is_string($replyText) && trim($replyText) !== '') {
                unset($candidates[$index]);
                array_unshift($candidates, $modelSlug);
                $_SESSION['gemini_candidate_models'] = array_values($candidates);
                return ['success' => true, 'message' => $replyText];
            }
            $lastError = 'رد فارغ من النموذج ' . $modelSlug;
        } else {
            $lastError = '[' . $modelSlug . '] ' . $res['error'];
            if (($res['http_code'] ?? 0) === 400 && stripos($res['error'], 'API key') !== false) {
                unset($_SESSION['gemini_candidate_models']);
                break;
            }
        }
    }

    unset($_SESSION['gemini_candidate_models']);
    return ['success' => false, 'message' => $lastError];
}

function askGeminiWithAttachment(string $userMessage, string $modeKey, array $history, array $attachment = []): array {
    return askGemini($userMessage, $modeKey, $history, $attachment);
}

function formatReplyPHP(string $text): string {
    $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

    $safe = preg_replace_callback('/```([a-zA-Z0-9+#_-]*)\r?\n([\s\S]*?)```/', function ($matches) {
        $lang = !empty($matches[1]) ? strtoupper($matches[1]) : 'CODE';
        $code = trim($matches[2]);
        return '<div class="code-wrapper"><div class="code-header"><span>' . $lang . '</span><button type="button" class="copy-btn" onclick="copyCode(this)">نسخ الكود</button></div><pre><code>' . $code . '</code></pre></div>';
    }, $safe);

    $safe = preg_replace('/`([^`\r\n]+)`/', '<code class="inline-code">$1</code>', $safe);
    $safe = preg_replace('/\*\*(.*?)\*\*/s', '<strong>$1</strong>', $safe);

    $parts = preg_split('/(<div class="code-wrapper">[\s\S]*?<\/div>)/', $safe, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as &$part) {
        if (strpos($part, '<div class="code-wrapper">') !== 0) {
            $part = nl2br($part);
        }
    }

    return implode('', $parts);
}

function processUploadedAttachment(?array $file): array {
    global $ALLOWED_IMAGE_MIMES, $ALLOWED_DOC_EXTENSIONS;

    $allowedImageMimes = is_array($ALLOWED_IMAGE_MIMES ?? null) ? $ALLOWED_IMAGE_MIMES : [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif'
    ];

    $allowedDocExtensions = is_array($ALLOWED_DOC_EXTENSIONS ?? null) ? $ALLOWED_DOC_EXTENSIONS : [
        'txt', 'md', 'csv', 'json', 'xml', 'sql',
        'php', 'py', 'js', 'html', 'css', 'c', 'cpp', 'java', 'sh', 'log', 'pdf'
    ];

    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['has_file' => false];
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['has_file' => false, 'error' => 'فشل رفع الملف (رمز الخطأ: ' . (int) $file['error'] . ').'];
    }

    $maxBytes = defined('MAX_UPLOAD_SIZE') ? (int) MAX_UPLOAD_SIZE : (5 * 1024 * 1024);
    if (($file['size'] ?? 0) > $maxBytes) {
        return ['has_file' => false, 'error' => 'حجم الملف أكبر من 5 ميجابايت.'];
    }

    $tmpPath  = (string) ($file['tmp_name'] ?? '');
    $origName = basename((string) ($file['name'] ?? 'attachment'));
    $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

    $detectedMime = 'application/octet-stream';
    if ($tmpPath !== '' && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detectedMime = finfo_file($finfo, $tmpPath) ?: $detectedMime;
            finfo_close($finfo);
        }
    }

    if (array_key_exists($detectedMime, $allowedImageMimes)) {
        $rawBytes = @file_get_contents($tmpPath);
        if ($rawBytes === false) {
            return ['has_file' => false, 'error' => 'تعذر قراءة الصورة.'];
        }
        if (!is_dir(UPLOAD_DIR)) {
            @mkdir(UPLOAD_DIR, 0755, true);
        }
        $safeName = bin2hex(random_bytes(12)) . '.' . $allowedImageMimes[$detectedMime];
        @move_uploaded_file($tmpPath, UPLOAD_DIR . $safeName);

        return [
            'has_file'       => true,
            'kind'           => 'image',
            'name'           => $origName,
            'mime'           => $detectedMime,
            'stored_path'    => 'uploads/' . $safeName,
            'base64_inline'  => base64_encode($rawBytes),
            'extracted_text' => null
        ];
    }

    if (!in_array($ext, $allowedDocExtensions, true)) {
        return ['has_file' => false, 'error' => 'الامتداد .' . $ext . ' غير مسموح.'];
    }

    $rawBytes = @file_get_contents($tmpPath);
    if ($rawBytes === false) {
        return ['has_file' => false, 'error' => 'تعذر قراءة المستند.'];
    }

    if ($ext === 'pdf') {
        return [
            'has_file'       => true,
            'kind'           => 'pdf',
            'name'           => $origName,
            'mime'           => 'application/pdf',
            'stored_path'    => null,
            'base64_inline'  => base64_encode($rawBytes),
            'extracted_text' => null
        ];
    }

    $textContent = $rawBytes;
    if (function_exists('mb_convert_encoding')) {
        $candidates = ['UTF-8', 'CP1256', 'ISO-8859-6', 'ISO-8859-1'];
        $avail = function_exists('mb_list_encodings')
            ? array_values(array_intersect($candidates, mb_list_encodings()))
            : ['UTF-8', 'ISO-8859-1'];
        if (empty($avail)) {
            $avail = ['UTF-8'];
        }
        $from = function_exists('mb_detect_encoding')
            ? (mb_detect_encoding($rawBytes, $avail, true) ?: $avail[0])
            : $avail[0];
        $textContent = mb_convert_encoding($rawBytes, 'UTF-8', $from);
    }

    if (mb_strlen($textContent) > 30000) {
        $textContent = mb_substr($textContent, 0, 30000) . "\n... [تم اقتطاع باقي المستند]";
    }

    return [
        'has_file'       => true,
        'kind'           => 'document',
        'name'           => $origName,
        'mime'           => 'text/plain',
        'stored_path'    => null,
        'base64_inline'  => null,
        'extracted_text' => $textContent
    ];
}