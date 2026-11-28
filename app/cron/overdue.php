<?php
// Daily overdue-return e-mail (replaces the Apps Script time-driven trigger).
// Plesk → Scheduled Tasks → Run a PHP script →
//   script: httpdocs/app/cron/overdue.php   schedule: daily 08:00
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../bootstrap.php';

try {
    $result = check_overdue_and_notify();
    echo now_str() . ' ' . $result['message'] . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, now_str() . ' ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
