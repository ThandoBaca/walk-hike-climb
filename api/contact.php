<?php
// api/contact.php - Walk Hike Climb Secure Inquiry Handler
declare(strict_types=1);

// Configuration (Demo mode active; switch $TEST_MODE to false and update $RECIPIENT_EMAIL for live launch)
$TEST_MODE = true;
$RECIPIENT_EMAIL = 'thandob83@gmail.com';
$SITE_NAME = 'Walk Hike Climb (SRT)';
$RATE_LIMIT_FILE = __DIR__ . '/../logs/rate_limit.json';
$LOGS_DIR = __DIR__ . '/../test_emails';
$MAX_BODY_BYTES = 16384; // 16 KB max request payload

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit;
}

// 0. Enforce Request Body Size Cap
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > $MAX_BODY_BYTES) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => 'Payload too large.']);
    exit;
}

$rawInput = file_get_contents('php://input', false, null, 0, $MAX_BODY_BYTES + 1);
if ($rawInput !== false && strlen($rawInput) > $MAX_BODY_BYTES) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => 'Payload too large.']);
    exit;
}

$decoded = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
$input = is_array($decoded) ? $decoded : $_POST;

// 1. Anti-Spam Honeypot Check
if (!empty($input['_hp_company'])) {
    // Bot caught by honeypot; respond success silently without processing
    echo json_encode(['success' => true, 'message' => 'Inquiry received.']);
    exit;
}

// Helper: ensure directory exists with Apache .htaccess deny rule
function ensureProtectedDir(string $dir): void {
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
}

// 2. IP Rate Limiting (Max 5 submissions per 10 mins, with file locking & expired IP pruning)
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
ensureProtectedDir(dirname($RATE_LIMIT_FILE));

$currentTime = time();
$fp = fopen($RATE_LIMIT_FILE, 'c+');
if ($fp !== false && flock($fp, LOCK_EX)) {
    $contents = stream_get_contents($fp);
    $rateData = ($contents !== false && $contents !== '') ? (json_decode($contents, true) ?: []) : [];

    // Prune expired timestamps across all IPs so file never grows unbounded
    $cleanedData = [];
    foreach ($rateData as $ip => $timestamps) {
        if (!is_array($timestamps)) continue;
        $valid = array_values(array_filter($timestamps, fn($t) => is_int($t) && ($currentTime - $t) < 600));
        if (!empty($valid)) {
            $cleanedData[$ip] = $valid;
        }
    }

    $ipHistory = $cleanedData[$clientIp] ?? [];
    if (count($ipHistory) >= 5) {
        flock($fp, LOCK_UN);
        fclose($fp);
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Too many requests. Please wait a few minutes before trying again.']);
        exit;
    }

    $ipHistory[] = $currentTime;
    $cleanedData[$clientIp] = $ipHistory;

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($cleanedData));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

// 3. Strict Plain-Text Input Sanitization & Validation (No HTML entity corruption in plain-text emails)
function cleanSingleLine(mixed $val, int $maxLen = 150): string {
    $s = strip_tags((string)($val ?? ''));
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    return mb_substr(trim($s), 0, $maxLen);
}

function cleanMultiLine(mixed $val, int $maxLen = 3000): string {
    $s = strip_tags((string)($val ?? ''));
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $maxLen);
}

$name = cleanSingleLine($input['name'] ?? '', 120);
$rawEmail = trim((string)($input['email'] ?? ''));
$email = filter_var($rawEmail, FILTER_VALIDATE_EMAIL);
$phone = mb_substr(trim(preg_replace('/[^0-9+\s\-()]/', '', (string)($input['phone'] ?? '')) ?? ''), 0, 30);
$country = cleanSingleLine($input['country'] ?? '', 80);
$package = cleanSingleLine($input['package'] ?? 'General Inquiry', 150) ?: 'General Inquiry';
$groupSize = cleanSingleLine($input['groupSize'] ?? '', 80) ?: 'Not specified';
$date = mb_substr(trim(preg_replace('/[^0-9\-]/', '', (string)($input['date'] ?? '')) ?? ''), 0, 20);
$message = cleanMultiLine($input['message'] ?? '', 3000);

// Header Injection Defense
if (preg_match("/[\r\n]/", $name) || preg_match("/[\r\n]/", $rawEmail) || preg_match("/[\r\n]/", $package)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid header characters.']);
    exit;
}

if ($name === '' || mb_strlen($name) < 2) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please provide a valid name (at least 2 characters).']);
    exit;
}

if ($email === false) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please provide a valid email address.']);
    exit;
}

// 4. Build Structured Email Content
$subject = "New Inquiry: [{$package}] from {$name}";
$emailBody = "Walk Hike Climb - Website Inquiry\n" .
             "===================================\n" .
             "Timestamp:  " . date('Y-m-d H:i:s') . "\n" .
             "Name:       {$name}\n" .
             "Email:      {$email}\n" .
             "Phone:      " . ($phone ?: 'Not provided') . "\n" .
             "Country:    " . ($country ?: 'Not specified') . "\n" .
             "Package:    {$package}\n" .
             "Group Size: {$groupSize}\n" .
             "Date:       " . ($date ?: 'Flexible') . "\n\n" .
             "Notes / Message:\n" .
             ($message !== '' ? $message : 'None') . "\n";

// 5. Delivery Mode: Local Mock File Logger vs Production Afrihost SMTP
if ($TEST_MODE) {
    ensureProtectedDir($LOGS_DIR);
    $filename = $LOGS_DIR . '/inquiry_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.txt';
    file_put_contents($filename, $emailBody);
    echo json_encode([
        'success' => true,
        'mode' => 'test_mock',
        'message' => 'Inquiry successfully logged locally in test mode.'
    ]);
    exit;
}

// Production Afrihost SMTP / Mail delivery (No PHP version header leak)
$headers = [
    'From' => 'inquiries@walkhikeclimb.co.za',
    'Reply-To' => $email,
    'Content-Type' => 'text/plain; charset=UTF-8'
];
$sent = mail($RECIPIENT_EMAIL, $subject, $emailBody, $headers);

if ($sent) {
    echo json_encode(['success' => true, 'message' => 'Thank you! Your inquiry has been received and we will respond within 24 hours.']);
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to send email right now. Please message via WhatsApp.']);
}
