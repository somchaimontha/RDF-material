<?php
// Shared bootstrap for the PHP backend (replaces the Apps Script code.gs).
// Layout on the host (Plesk Git deploys the whole repo into httpdocs/, and
// the domain's document root is httpdocs/public):
//   app/      PHP code (never web-reachable)
//   config/   config.php + installed.lock, written by public/install.php (gitignored)
//   storage/  uploaded files (gitignored)
//   public/   index.html, api/, install.php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('CONFIG_FILE', APP_ROOT . '/config/config.php');
define('INSTALL_LOCK', APP_ROOT . '/config/installed.lock');
define('UPLOAD_DIR', APP_ROOT . '/storage/uploads');

date_default_timezone_set('Asia/Bangkok');
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/admin.php';
require_once __DIR__ . '/lib/assets.php';
require_once __DIR__ . '/lib/mail.php';

function app_config(): array
{
    static $config = null;
    if ($config === null) {
        if (!is_file(CONFIG_FILE)) {
            throw new ApiError('ระบบยังไม่ได้ติดตั้ง — เปิด /install.php ก่อน');
        }
        $config = require CONFIG_FILE;
    }
    return $config;
}

function app_url(): string
{
    return rtrim((string)(app_config()['app_url'] ?? ''), '/') . '/';
}
