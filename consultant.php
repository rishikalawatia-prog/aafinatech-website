<?php
/**
 * Aafina Technologies — Consultant network application handler
 *
 * 1. Validates the application form on consultants.html
 * 2. Emails a notification to Aafina with the applicant's CV attached
 * 3. Saves the CV and a backup row (CSV) outside the public web folder
 */

const NOTIFY_TO  = 'admin@skilligen.com';
const MAIL_FROM  = 'Aafina Website <noreply@aafinatech.com>';
const MAX_CV     = 5 * 1024 * 1024;           // 5 MB
const MIN_SECONDS = 8;                          // a 4-step form takes longer than this

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function field(string $k, int $max = 200): string {
    $v = $_POST[$k] ?? '';
    if (is_array($v)) $v = implode(', ', array_map('strval', $v));
    $v = str_replace(["\r", "\0"], '', trim((string)$v));
    return mb_substr($v, 0, $max);
}
function one_line(string $v): string { return trim(preg_replace('/[\n\t]+/', ' ', $v)); }
function many(string $k): string {           // checkbox groups arrive as repeated names
    $vals = $_POST[$k] ?? [];
    if (!is_array($vals)) $vals = [$vals];
    $vals = array_slice(array_filter(array_map(fn($v) => one_line(mb_substr((string)$v, 0, 80)), $vals)), 0, 20);
    return implode(', ', $vals);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(405, ['ok' => false, 'error' => 'Method not allowed']);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host   = strtolower($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '') {
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST)) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
    if ($oh !== $host) respond(403, ['ok' => false, 'error' => 'Forbidden']);
}

// Spam checks
if (field('website') !== '') respond(200, ['ok' => true]);
$started = (int)field('started', 20);
if ($started > 0 && (time() - intdiv($started, 1000)) < MIN_SECONDS) respond(200, ['ok' => true]);

$d = [
    'Name'             => one_line(field('name', 120)),
    'Email'            => one_line(field('email', 200)),
    'Phone'            => one_line(field('phone', 40)),
    'LinkedIn'         => one_line(field('linkedin', 300)),
    'City'             => one_line(field('city', 80)),
    'Country'          => one_line(field('country', 80)),
    'Primary industry' => one_line(field('industry', 80)),
    'Experience'       => one_line(field('years', 40)),
    'Current role'     => one_line(field('role', 160)),
    'Languages'        => one_line(field('languages', 160)),
    'Expertise'        => many('expertise'),
    'Markets'          => many('markets'),
    'Availability'     => one_line(field('availability', 40)),
    'Engagement'       => many('engagement'),
    'Fee basis'        => one_line(field('fee', 60)),
    'Start'            => one_line(field('start', 40)),
    'Summary'          => field('bio', 1200),
    'Achievements'     => field('achievements', 1200),
    'Heard via'        => one_line(field('source', 60)),
];

$err = [];
foreach (['Name','Phone','City','Country','Primary industry','Experience','Current role','Summary'] as $k) if ($d[$k] === '') $err[] = $k;
if (!filter_var($d['Email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Email';
if (!preg_match('#^https?://#i', $d['LinkedIn'])) $err[] = 'LinkedIn';
if (field('consent', 5) !== 'yes') $err[] = 'Consent';

// CV upload
$cv = $_FILES['cv'] ?? null;
$cvOk = false; $cvExt = ''; $cvMime = '';
if ($cv && ($cv['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($cv['tmp_name'])) {
    $cvExt = strtolower(pathinfo($cv['name'], PATHINFO_EXTENSION));
    $allowed = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/octet-stream', 'application/x-ole-storage', 'application/CDFV2'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    ];
    $cvMime = function_exists('finfo_open') ? (string)finfo_file(finfo_open(FILEINFO_MIME_TYPE), $cv['tmp_name']) : 'application/octet-stream';
    $cvOk = isset($allowed[$cvExt]) && in_array($cvMime, $allowed[$cvExt], true) && $cv['size'] > 0 && $cv['size'] <= MAX_CV;
}
if (!$cvOk) $err[] = 'CV';
if ($err) respond(422, ['ok' => false, 'error' => 'Please complete the required fields.', 'fields' => $err]);

$when = gmdate('Y-m-d H:i:s') . ' UTC';
$safeName = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $d['Name']), '-') ?: 'applicant';
$cvFileName = 'CV-' . $safeName . '.' . $cvExt;
$cvData = file_get_contents($cv['tmp_name']);

// ---------- 1. Email with CV attached ----------
$subject = 'New consultant application: ' . $d['Name'] . ' (' . $d['Primary industry'] . ')';
$lines = ['A new consultant application was submitted on aafinatech.com.', 'The CV is attached.', ''];
foreach ($d as $k => $v) if ($v !== '') $lines[] = str_pad($k . ':', 18) . $v;
$lines[] = ''; $lines[] = 'Submitted: ' . $when;
$text = implode("\n", $lines);

$boundary = 'b' . bin2hex(random_bytes(12));
$headers = implode("\r\n", [
    'From: ' . MAIL_FROM,
    'Reply-To: ' . $d['Email'],
    'MIME-Version: 1.0',
    'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    'X-Mailer: Aafina-Website',
]);
$body  = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $text . "\r\n";
$body .= "--$boundary\r\nContent-Type: " . ($cvExt === 'pdf' ? 'application/pdf' : ($cvExt === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/msword'))
       . "; name=\"$cvFileName\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$cvFileName\"\r\n\r\n"
       . chunk_split(base64_encode($cvData)) . "--$boundary--\r\n";
$mailed = @mail(NOTIFY_TO, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-fnoreply@aafinatech.com');

// ---------- 2. Backup: CV + CSV row outside public_html ----------
$saved = false;
$dir = dirname(__DIR__) . '/aafina-enquiries';
$cvDir = $dir . '/consultant-cvs';
if ((is_dir($cvDir) || @mkdir($cvDir, 0750, true))) {
    $stored = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '-' . $cvFileName;
    @file_put_contents($cvDir . '/' . $stored, $cvData);
    $file = $dir . '/consultant-applications.csv';
    $isNew = !file_exists($file);
    if ($fh = @fopen($file, 'a')) {
        if (flock($fh, LOCK_EX)) {
            if ($isNew) fputcsv($fh, array_merge(['Submitted'], array_keys($d), ['CV file', 'Emailed']));
            $row = array_map(fn($v) => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, array_values($d));
            fputcsv($fh, array_merge([$when], $row, [$stored, $mailed ? 'yes' : 'no']));
            flock($fh, LOCK_UN);
            $saved = true;
        }
        fclose($fh);
    }
}

if (!$mailed && !$saved) respond(500, ['ok' => false, 'error' => 'We could not record your application.']);
respond(200, ['ok' => true]);
