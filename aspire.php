<?php
/**
 * Aafina Technologies — ASPIRE Readiness Scorecard handler
 *
 * 1. Validates the scorecard lead form on aspire.html
 * 2. Emails the result to Aafina
 * 3. Saves a backup row (CSV) outside the public web folder
 */

const NOTIFY_TO   = 'admin@skilligen.com';
const MAIL_FROM   = 'Aafina Website <noreply@aafinatech.com>';
const MIN_SECONDS = 20;     // 15 questions take longer than this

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
    if (is_array($v)) $v = '';
    $v = str_replace(["\r", "\0"], '', trim((string)$v));
    return trim(preg_replace('/[\n\t]+/', ' ', mb_substr($v, 0, $max)));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(405, ['ok' => false, 'error' => 'Method not allowed']);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host   = strtolower($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '') {
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST)) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
    if ($oh !== $host) respond(403, ['ok' => false, 'error' => 'Forbidden']);
}

// Spam checks: honeypot and minimum completion time (silently accepted)
if (field('website') !== '') respond(200, ['ok' => true]);
$started = (int)field('started', 20);
if ($started > 0 && (time() - intdiv($started, 1000)) < MIN_SECONDS) respond(200, ['ok' => true]);

$score = field('score', 3);
$answers = field('answers', 60);
$d = [
    'Name'          => field('name', 120),
    'Company'       => field('company', 160),
    'Role'          => field('role', 120),
    'Email'         => field('email', 200),
    'Phone'         => field('phone', 40),
    'Industry'      => field('industry', 80),
    'Network size'  => field('network', 40),
    'Pilot interest'=> field('pilot', 5) === 'yes' ? 'Yes' : 'No',
    'Score'         => $score,
    'Band'          => field('band', 40),
    'Stages'        => field('stages', 200),
    'Answers (0-3)' => $answers,
];

$err = [];
foreach (['Name', 'Company', 'Phone'] as $k) if ($d[$k] === '') $err[] = $k;
if (!filter_var($d['Email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Email';
if (field('consent', 5) !== 'yes') $err[] = 'Consent';
if (!ctype_digit($score) || (int)$score > 100) $err[] = 'Score';
if (!preg_match('/^[0-3](,[0-3]){14}$/', $answers)) $err[] = 'Answers';
if ($err) respond(422, ['ok' => false, 'error' => 'Please complete the required fields.', 'fields' => $err]);

$when = gmdate('Y-m-d H:i:s') . ' UTC';

// ---------- 1. Email notification ----------
$subject = 'ASPIRE Scorecard: ' . $d['Company'] . ' scored ' . $d['Score'] . '/100' . ($d['Pilot interest'] === 'Yes' ? ' (pilot interest)' : '');
$lines = ['A new ASPIRE Readiness Scorecard was completed on aafinatech.com.', ''];
foreach ($d as $k => $v) if ($v !== '') $lines[] = str_pad($k . ':', 16) . $v;
$lines[] = ''; $lines[] = 'Submitted: ' . $when;
$lines[] = 'Next step: offer a free 30-minute discovery call.';
$headers = implode("\r\n", [
    'From: ' . MAIL_FROM,
    'Reply-To: ' . $d['Email'],
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: Aafina-Website',
]);
$mailed = @mail(NOTIFY_TO, '=?UTF-8?B?' . base64_encode($subject) . '?=', implode("\n", $lines), $headers, '-fnoreply@aafinatech.com');

// ---------- 2. Backup CSV outside public_html ----------
$saved = false;
$dir = dirname(__DIR__) . '/aafina-enquiries';
if (is_dir($dir) || @mkdir($dir, 0750, true)) {
    $file = $dir . '/aspire-scorecards.csv';
    $isNew = !file_exists($file);
    if ($fh = @fopen($file, 'a')) {
        if (flock($fh, LOCK_EX)) {
            if ($isNew) fputcsv($fh, array_merge(['Submitted'], array_keys($d), ['Emailed']));
            $row = array_map(fn($v) => preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, array_values($d));
            fputcsv($fh, array_merge([$when], $row, [$mailed ? 'yes' : 'no']));
            flock($fh, LOCK_UN);
            $saved = true;
        }
        fclose($fh);
    }
}

if (!$mailed && !$saved) respond(500, ['ok' => false, 'error' => 'We could not record your details.']);
respond(200, ['ok' => true]);
