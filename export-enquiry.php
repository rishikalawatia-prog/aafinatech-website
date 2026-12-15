<?php
/**
 * Aafina Technologies — Global Trade enquiry handler
 * Buyer and supplier enquiries from exports.html:
 * emails Riishi and saves a backup row (CSV) outside the public web folder.
 */

const NOTIFY_TO   = 'riishi@skilligen.com';
const MAIL_FROM   = 'Aafina Website <noreply@aafinatech.com>';
const MIN_SECONDS = 5;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function field(string $k, int $max = 200, bool $multi = false): string {
    $v = $_POST[$k] ?? '';
    if (is_array($v)) $v = '';
    $v = str_replace(["\r", "\0"], '', trim((string)$v));
    $v = mb_substr($v, 0, $max);
    return $multi ? $v : trim(preg_replace('/[\n\t]+/', ' ', $v));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(405, ['ok' => false, 'error' => 'Method not allowed']);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host   = strtolower($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '') {
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST)) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
    if ($oh !== $host) respond(403, ['ok' => false, 'error' => 'Forbidden']);
}

// Spam checks (silently accepted)
if (field('website') !== '') respond(200, ['ok' => true]);
$started = (int)field('started', 20);
if ($started > 0 && (time() - intdiv($started, 1000)) < MIN_SECONDS) respond(200, ['ok' => true]);

$type = field('type', 10) === 'supplier' ? 'supplier' : 'buyer';
$d = [
    'Type'     => $type === 'buyer' ? 'Buyer enquiry' : 'Supplier registration',
    'Company'  => field('company', 160),
    'Name'     => field('name', 120),
    'Email'    => field('email', 200),
    'Phone'    => field('phone', 40),
    'Category' => field('category', 80),
    'Details'  => field('details', 2000, true),
];
if ($type === 'buyer') {
    $d += [
        'Country'      => field('country', 80),
        'Website'      => field('company_site', 200),
        'Quantity'     => field('quantity', 200),
        'Destination'  => field('destination', 120),
        'Terms'        => field('terms', 60),
        'Certificates' => field('certificates', 200),
    ];
} else {
    $d += [
        'City/State'   => field('city', 120),
        'GST'          => field('gst', 20),
        'Capacity'     => field('capacity', 120),
        'Certificates' => field('certificates', 200),
        'Exporting'    => field('exporting', 5),
        'Interest'     => field('interest', 80),
    ];
}

$err = [];
foreach (['Company', 'Name', 'Phone', 'Category', 'Details'] as $k) if ($d[$k] === '') $err[] = $k;
if ($type === 'buyer' && $d['Country'] === '') $err[] = 'Country';
if ($type === 'supplier' && $d['City/State'] === '') $err[] = 'City/State';
if (!filter_var($d['Email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Email';
if (field('consent', 5) !== 'yes') $err[] = 'Consent';
if ($err) respond(422, ['ok' => false, 'error' => 'Please complete the required fields.', 'fields' => $err]);

$when = gmdate('Y-m-d H:i:s') . ' UTC';

// 1. Email
$subject = ($type === 'buyer' ? 'Export buyer enquiry: ' : 'Supplier registration: ') . $d['Company'] . ' (' . $d['Category'] . ')';
$lines = ['A new Global Trade ' . ($type === 'buyer' ? 'buyer enquiry' : 'supplier registration') . ' came in on aafinatech.com.', ''];
foreach ($d as $k => $v) if ($v !== '') $lines[] = str_pad($k . ':', 14) . $v;
$lines[] = ''; $lines[] = 'Submitted: ' . $when;
$headers = implode("\r\n", [
    'From: ' . MAIL_FROM,
    'Reply-To: ' . $d['Email'],
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: Aafina-Website',
]);
$mailed = @mail(NOTIFY_TO, '=?UTF-8?B?' . base64_encode($subject) . '?=', implode("\n", $lines), $headers, '-fnoreply@aafinatech.com');

// 2. Backup CSV outside public_html
$saved = false;
$dir = dirname(__DIR__) . '/aafina-enquiries';
if (is_dir($dir) || @mkdir($dir, 0750, true)) {
    $file = $dir . '/export-' . $type . 's.csv';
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
if (!$mailed && !$saved) respond(500, ['ok' => false, 'error' => 'We could not record your enquiry.']);
respond(200, ['ok' => true]);
