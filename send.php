<?php
/**
 * Save Life Talent — contact form handler.
 *
 * GET  send.php?token=1  -> {"t":..., "s":...}  (signed timestamp for the human check)
 * POST send.php           -> {"ok":true} or {"ok":false,"error":"..."}
 *
 * Emails each submission (with the resume attached) and saves a private copy on the server.
 * Settings: copy send-config.sample.php to send-config.php and edit it. Defaults work without it.
 */
declare(strict_types=1);

$cfg = [
    'to'         => 'info@savelifetalent.com',          // inbox that receives submissions
    'from'       => 'no-reply@savelifetalent.com',          // must be an address on your own domain
    'from_name'  => 'Save Life Talent website',
    'thanks_url' => 'https://savelifetalent.com/thank-you.html',          // used only when the browser has JavaScript off
    'max_mb'     => 10,                        // largest resume accepted
    'per_10min'  => 6,                         // submissions allowed per visitor per 10 minutes
    // Cloudflare Turnstile secret key (set it in send-config.php). Empty = Turnstile check off.
    'turnstile_secret' => '',
    'turnstile_verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    // Leave host empty to send through the server's own mail. Fill in to send through your mailbox.
    'smtp' => ['host' => '', 'port' => 587, 'secure' => 'tls', 'user' => '', 'pass' => ''],
];
if (is_file(__DIR__ . '/send-config.php')) {
    $over = include __DIR__ . '/send-config.php';
    if (is_array($over)) $cfg = array_replace_recursive($cfg, $over);
}

/* ---------- private storage + secret (created on first run, never in Git) ---------- */
function slt_data(): array {
    static $d = null;
    if ($d !== null) return $d;
    $file = __DIR__ . '/slt-data.php';
    if (is_file($file)) { $d = include $file; if (is_array($d)) return $d; }
    $d = ['secret' => bin2hex(random_bytes(32)), 'dir' => 'submissions-' . bin2hex(random_bytes(8))];
    if (@file_put_contents($file, "<?php return " . var_export($d, true) . ";\n", LOCK_EX) === false) {
        // Folder not writable: run without saved copies, with a per-install secret.
        $d = ['secret' => hash('sha256', __FILE__ . php_uname() . (string) @filemtime(__FILE__)), 'dir' => ''];
    }
    return $d;
}
function slt_store_dir(): string {
    $name = slt_data()['dir'];
    if ($name === '') return '';
    $dir = __DIR__ . '/' . $name;
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return '';
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        @file_put_contents($dir . '/index.html', '');
    }
    return $dir;
}

function reply(int $code, array $body, array $cfg): void {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    if (!$ajax && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!empty($body['ok'])) { header('Location: ' . $cfg['thanks_url'], true, 303); exit; }
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        echo '<p>' . htmlspecialchars($body['error'] ?? 'Something went wrong.') . '</p><p><a href="javascript:history.back()">Go back</a></p>';
        exit;
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body);
    exit;
}

/* ---------- human-check token ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['token'])) {
        $t = (string) time();
        reply(200, ['t' => $t, 's' => hash_hmac('sha256', $t, slt_data()['secret'])], $cfg);
    }
    reply(405, ['ok' => false, 'error' => 'Use the form on the contact page.'], $cfg);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, ['ok' => false, 'error' => 'Method not allowed.'], $cfg);

$p = static fn(string $k): string => trim(str_replace(["\r", "\0"], '', (string) ($_POST[$k] ?? '')));

// Bots: hidden field filled, box not ticked, token missing/forged, or form sent too fast.
if ($p('_honey') !== '') reply(200, ['ok' => true], $cfg); // pretend success, send nothing
if ($p('human') !== 'yes') reply(400, ['ok' => false, 'error' => 'Please tick “I’m not a robot” before sending.'], $cfg);
$t = $p('t'); $s = $p('s');
if (!ctype_digit($t) || !hash_equals(hash_hmac('sha256', $t, slt_data()['secret']), $s)) {
    reply(400, ['ok' => false, 'error' => 'This page has expired. Refresh the page and try again.'], $cfg);
}
$age = time() - (int) $t;
if ($age < 3) reply(400, ['ok' => false, 'error' => 'That was very fast. Please wait a moment and send again.'], $cfg);
if ($age > 6 * 3600) reply(400, ['ok' => false, 'error' => 'This page has expired. Refresh the page and try again.'], $cfg);

/* ---------- Cloudflare Turnstile (real bot check) ---------- */
if ($cfg['turnstile_secret'] !== '') {
    $cf = $p('cf-turnstile-response');
    if ($cf === '') reply(400, ['ok' => false, 'error' => 'Please complete the “Verify you are human” check.'], $cfg);
    $post = http_build_query(['secret' => $cfg['turnstile_secret'], 'response' => $cf, 'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '']);
    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($cfg['turnstile_verify_url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $raw = curl_exec($ch);
        curl_close($ch);
    } else {
        $raw = @file_get_contents($cfg['turnstile_verify_url'], false, stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $post, 'timeout' => 10]]));
    }
    $ans = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($ans)) {
        if (empty($ans['success'])) reply(400, ['ok' => false, 'error' => 'The human check didn’t pass. Please try it again.'], $cfg);
    } else {
        // Cloudflare unreachable from this server: fall back to the other checks, and note it.
        $sd = slt_store_dir();
        if ($sd !== '') @file_put_contents($sd . '/mail-errors.log', date('c') . " Turnstile verify unreachable\n", FILE_APPEND | LOCK_EX);
    }
}

$store = slt_store_dir();
// Rate limit per visitor.
if ($store !== '') {
    $ipKey = substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . slt_data()['secret']), 0, 16);
    $rl = $store . '/.rate-' . $ipKey;
    $hits = array_filter(is_file($rl) ? array_map('intval', file($rl)) : [], static fn($x) => $x > time() - 600);
    if (count($hits) >= (int) $cfg['per_10min']) {
        reply(429, ['ok' => false, 'error' => 'Too many submissions. Please wait a few minutes, or call us.'], $cfg);
    }
    $hits[] = time();
    @file_put_contents($rl, implode("\n", $hits), LOCK_EX);
}

/* ---------- fields ---------- */
$type = $p('form_type') === 'facility' ? 'facility' : 'clinician';
$fields = $type === 'facility'
    ? ['facility_name' => 'Facility name', 'your_name' => 'Name', 'email' => 'Work email', 'phone' => 'Phone',
       'role_needed' => 'Role needed', 'staffing_type' => 'Staffing type', 'details' => 'Shifts, unit and start date']
    : ['full_name' => 'Full name', 'email' => 'Email', 'phone' => 'Phone', 'discipline' => 'Discipline',
       'specialty' => 'Specialty or role', 'states_licensed' => 'State(s) licensed', 'preferred_work' => 'Preferred work'];
$required = $type === 'facility' ? ['facility_name', 'your_name', 'email', 'details'] : ['full_name', 'email', 'phone'];

$data = [];
foreach ($fields as $k => $label) {
    $v = $p($k);
    if ($k !== 'details') $v = trim(preg_replace('/\s+/u', ' ', $v)); // one-line fields: no line breaks
    $data[$k] = mb_substr($v, 0, $k === 'details' ? 4000 : 300);
}
foreach ($required as $k) {
    if ($data[$k] === '') reply(400, ['ok' => false, 'error' => 'Please fill in “' . $fields[$k] . '”.'], $cfg);
}
if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) reply(400, ['ok' => false, 'error' => 'Please enter a valid email address.'], $cfg);

/* ---------- resume ---------- */
$resume = null;
if ($type === 'clinician' && isset($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $f = $_FILES['attachment'];
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > $cfg['max_mb'] * 1048576) {
        reply(400, ['ok' => false, 'error' => 'The resume is too large. Please keep it under ' . $cfg['max_mb'] . ' MB.'], $cfg);
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) reply(400, ['ok' => false, 'error' => 'The resume did not upload. Please try again.'], $cfg);
    $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
    $okMime = ['pdf' => ['application/pdf'], 'doc' => ['application/msword', 'application/octet-stream', 'application/vnd.ms-office', 'application/CDFV2'],
               'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream']];
    $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $f['tmp_name']) : '';
    if (!isset($okMime[$ext]) || ($mime !== '' && !in_array($mime, $okMime[$ext], true))) {
        reply(400, ['ok' => false, 'error' => 'Please upload your resume as a PDF or Word file.'], $cfg);
    }
    $nameBase = preg_replace('/[^A-Za-z0-9]+/', '-', $data['full_name']) ?: 'resume';
    $resume = ['tmp' => $f['tmp_name'], 'name' => trim($nameBase, '-') . '-resume.' . $ext];
}

/* ---------- save a private copy first, so nothing is lost if email fails ---------- */
$id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
$saved = false;
if ($store !== '') {
    $rec = ['id' => $id, 'type' => $type, 'received' => date('c'), 'fields' => $data];
    if ($resume) {
        // Random file name, so a saved resume can't be guessed even if the folder name is known.
        $kept = $store . '/' . $id . '-' . bin2hex(random_bytes(12)) . '.' . pathinfo($resume['name'], PATHINFO_EXTENSION);
        if (@copy($resume['tmp'], $kept)) { $rec['resume_file'] = basename($kept); $rec['resume_name'] = $resume['name']; }
    }
    // Saved as .php starting with exit, so the web server never shows its contents.
    $saved = @file_put_contents($store . '/' . $id . '.php', "<?php exit; ?>\n" . json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}

/* ---------- email ---------- */
require __DIR__ . '/lib/phpmailer/Exception.php';
require __DIR__ . '/lib/phpmailer/PHPMailer.php';
require __DIR__ . '/lib/phpmailer/SMTP.php';

$who = $type === 'facility' ? $data['facility_name'] : $data['full_name'];
$person = $type === 'facility' ? $data['your_name'] . ' (' . $data['facility_name'] . ')' : $data['full_name'];
$subject = ($type === 'facility' ? 'New staffing request: ' : 'New clinician application: ') . $who;
$rows = ''; $text = '';
foreach ($fields as $k => $label) {
    if ($data[$k] === '') continue;
    $rows .= '<tr><th align="left" valign="top" style="padding:6px 14px 6px 0;color:#4A5B70;font-weight:600">' . htmlspecialchars($label) . '</th><td style="padding:6px 0">' . nl2br(htmlspecialchars($data[$k])) . '</td></tr>';
    $text .= $label . ': ' . $data[$k] . "\n";
}
$head = $type === 'facility' ? 'New staffing request' : 'New clinician application';
$html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#0E1B2C"><h2 style="margin:0 0 12px">' . $head . '</h2>'
      . '<table cellpadding="0" cellspacing="0">' . $rows . '</table>'
      . ($resume ? '<p style="margin-top:14px">Resume attached.</p>' : '')
      . '<p style="margin-top:18px;color:#4A5B70;font-size:13px">Reply to this email to answer ' . htmlspecialchars($who) . ' directly. Reference ' . $id . '.</p></div>';

$mail = new PHPMailer\PHPMailer\PHPMailer(true);
try {
    $mail->CharSet = 'UTF-8';
    if (!empty($cfg['smtp']['host'])) {
        $mail->isSMTP();
        $mail->Host = $cfg['smtp']['host'];
        $mail->Port = (int) $cfg['smtp']['port'];
        $mail->SMTPAuth = $cfg['smtp']['user'] !== '';
        $mail->Username = $cfg['smtp']['user'];
        $mail->Password = $cfg['smtp']['pass'];
        $mail->SMTPSecure = $cfg['smtp']['secure'] === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Timeout = 20;
    } else {
        $mail->isMail();
    }
    $mail->setFrom($cfg['from'], $cfg['from_name']);
    $mail->addAddress($cfg['to']);
    $mail->addReplyTo($data['email'], $person);
    $mail->Subject = $subject;
    $mail->isHTML(true);
    $mail->Body = $html;
    $mail->AltBody = $head . "\n\n" . $text . ($resume ? "\nResume attached.\n" : '') . "\nReference " . $id . "\n";
    if ($resume) $mail->addAttachment($resume['tmp'], $resume['name']);
    $mail->send();
    reply(200, ['ok' => true, 'id' => $id], $cfg);
} catch (Throwable $e) {
    if ($store !== '') @file_put_contents($store . '/mail-errors.log', date('c') . ' ' . $id . ' ' . $mail->ErrorInfo . "\n", FILE_APPEND | LOCK_EX);
    if ($saved) reply(200, ['ok' => true, 'id' => $id, 'note' => 'saved'], $cfg); // kept on the server; staff can still see it
    reply(500, ['ok' => false, 'error' => 'We could not send that just now. Please try again, or call us.'], $cfg);
}
