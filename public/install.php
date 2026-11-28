<?php
// ตัวติดตั้งระบบครุภัณฑ์ RDF บน hosting (PHP + MySQL/phpMyAdmin)
// ขั้นตอน: 1 ตรวจเซิร์ฟเวอร์ → 2 ฐานข้อมูล → 3 นำเข้าข้อมูลจาก Google Sheets (หรือเริ่มใหม่)
//          → 4 ย้ายไฟล์รูป/ใบเสร็จจาก Google Drive → 5 เสร็จสิ้น (ล็อกตัวติดตั้ง)
// ติดตั้งซ้ำ: ลบไฟล์ config/installed.lock ผ่าน Plesk File Manager แล้วเปิดหน้านี้ใหม่
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/lib/importer.php';

session_name('rdf_install');
session_start();
@set_time_limit(600);

const DEFAULT_APPS_SCRIPT_URL = 'https://script.google.com/macros/s/AKfycbyA3zaw2rJjKLA5LYo8voXp_LmYZjJTfWPggsQU54IfDvo2t1U7rojMOfw_o7zZ4j-v/exec';

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) throw new ApiError('หมดเวลาแบบฟอร์ม กรุณาลองใหม่');
}

function to_bytes(string $v): int
{
    $v = trim($v);
    $n = (int)$v;
    switch (strtolower(substr($v, -1))) {
        case 'g': return $n * 1024 * 1024 * 1024;
        case 'm': return $n * 1024 * 1024;
        case 'k': return $n * 1024;
    }
    return $n;
}

function requirement_checks(): array
{
    $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $checks = [
        ['PHP 8.0 ขึ้นไป', version_compare(PHP_VERSION, '8.0.0', '>='), PHP_VERSION, true],
        ['ส่วนขยาย pdo_mysql', extension_loaded('pdo_mysql'), '', true],
        ['ส่วนขยาย mbstring', extension_loaded('mbstring'), '', true],
        ['ส่วนขยาย curl', extension_loaded('curl'), '', true],
        ['ส่วนขยาย fileinfo', extension_loaded('fileinfo'), '', true],
        ['เขียนโฟลเดอร์ config/ ได้', is_dir(APP_ROOT . '/config') ? is_writable(APP_ROOT . '/config') : is_writable(APP_ROOT), APP_ROOT . '/config', true],
        ['เขียนโฟลเดอร์ storage/ ได้', is_dir(APP_ROOT . '/storage') ? is_writable(APP_ROOT . '/storage') : is_writable(APP_ROOT), APP_ROOT . '/storage', true],
        ['post_max_size ≥ 80M (อัปโหลดรูป/ใบเสร็จหลายไฟล์)', to_bytes((string)ini_get('post_max_size')) >= 80 * 1024 * 1024, (string)ini_get('post_max_size'), false],
        ['memory_limit ≥ 256M', ini_get('memory_limit') === '-1' || to_bytes((string)ini_get('memory_limit')) >= 256 * 1024 * 1024, (string)ini_get('memory_limit'), false],
        ['Document root = โฟลเดอร์ public (โค้ด/ค่าตั้งไม่หลุดออกเว็บ)', $docRoot !== false && $docRoot === realpath(__DIR__), (string)($_SERVER['DOCUMENT_ROOT'] ?? ''), false],
        ['ใช้ HTTPS', (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https', '', false],
    ];
    return $checks;
}

function default_app_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/';
}

function write_config(array $cfg): void
{
    if (!is_dir(APP_ROOT . '/config')) mkdir(APP_ROOT . '/config', 0750, true);
    @file_put_contents(APP_ROOT . '/config/.htaccess', "Require all denied\n");
    $php = "<?php\n// สร้างโดย install.php เมื่อ " . now_str() . " — ห้าม commit ไฟล์นี้ขึ้น Git\nreturn " . var_export($cfg, true) . ";\n";
    if (file_put_contents(CONFIG_FILE, $php, LOCK_EX) === false) throw new ApiError('เขียนไฟล์ config/config.php ไม่ได้ ตรวจสิทธิ์โฟลเดอร์');
    @chmod(CONFIG_FILE, 0640);
    if (function_exists('opcache_invalidate')) @opcache_invalidate(CONFIG_FILE, true);
    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0775, true);
    @file_put_contents(APP_ROOT . '/storage/.htaccess', "Require all denied\n");
}

function existing_config(): array
{
    return is_file(CONFIG_FILE) ? (require CONFIG_FILE) : [];
}

// The wizard only continues in the browser session that proved it knows the DB password.
function authed(): bool
{
    return !empty($_SESSION['db_ok']) && is_file(CONFIG_FILE);
}

$locked = is_file(INSTALL_LOCK);
$error = '';
$notice = '';
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

// ----- JSON endpoint: Drive batch copy (called by the page's JS loop) -----
if ($action === 'drive_batch') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if ($locked || !authed()) throw new ApiError('ไม่มีสิทธิ์');
        check_csrf();
        echo json_encode(['ok' => true] + migrate_drive_batch(5), JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (!$locked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        check_csrf();
        if ($action === 'db') {
            $cfg = [
                'db' => [
                    'host' => trim((string)$_POST['db_host']) ?: 'localhost',
                    'port' => (int)($_POST['db_port'] ?: 3306),
                    'name' => trim((string)$_POST['db_name']),
                    'user' => trim((string)$_POST['db_user']),
                    'pass' => (string)$_POST['db_pass'],
                ],
                'app_url' => rtrim(trim((string)$_POST['app_url']), '/') . '/',
                'mail_from' => trim((string)$_POST['mail_from']),
            ];
            if ($cfg['db']['name'] === '' || $cfg['db']['user'] === '') throw new ApiError('กรอกชื่อฐานข้อมูลและผู้ใช้ฐานข้อมูล');
            if (!preg_match('~^https?://~', $cfg['app_url'])) throw new ApiError('URL ของเว็บต้องขึ้นต้นด้วย https://');
            if ($cfg['mail_from'] !== '' && !is_valid_email($cfg['mail_from'])) throw new ApiError('อีเมลผู้ส่งไม่ถูกต้อง');
            try {
                $pdo = db_connect($cfg['db']);
            } catch (PDOException $e) {
                throw new ApiError('เชื่อมต่อฐานข้อมูลไม่สำเร็จ: ' . $e->getMessage());
            }
            // An existing config can only be taken over by someone who knows
            // its DB password (stops a stranger re-pointing a half-finished
            // install at their own database). To switch databases, delete
            // config/config.php in Plesk → Files first.
            $old = existing_config();
            if ($old && !hash_equals((string)($old['db']['pass'] ?? ''), $cfg['db']['pass'])) {
                throw new ApiError('มีไฟล์ config อยู่แล้ว — กรอกรหัสผ่านฐานข้อมูลเดิมให้ถูกต้อง (ถ้าต้องการเปลี่ยนฐานข้อมูล ให้ลบ config/config.php ก่อน)');
            }
            create_schema($pdo);
            write_config($cfg);
            $_SESSION['db_ok'] = true;
            header('Location: install.php?step=3');
            exit;
        }
        if (!authed()) throw new ApiError('กรุณาเริ่มจากขั้นตอนฐานข้อมูลใหม่');

        if ($action === 'import') {
            if (data_row_count() > 0 && empty($_POST['confirm_wipe'])) {
                throw new ApiError('ฐานข้อมูลนี้มีข้อมูลอยู่แล้ว — ติ๊ก "ลบข้อมูลเดิมแล้วนำเข้าใหม่" เพื่อยืนยัน');
            }
            $export = fetch_export_from_appsscript(trim((string)$_POST['gas_url']), trim((string)$_POST['gas_user']), (string)$_POST['gas_pass']);
            $_SESSION['import_counts'] = import_export($export);
            $_SESSION['import_at'] = $export['exportedAt'] ?? '';
            setting_set('DRIVE_FAILED', '[]');
            header('Location: install.php?step=4');
            exit;
        }
        if ($action === 'fresh') {
            if (data_row_count() > 0) throw new ApiError('ฐานข้อมูลนี้มีข้อมูลอยู่แล้ว ใช้ "นำเข้า" หรือเลือกฐานข้อมูลว่าง');
            create_initial_admin(trim((string)$_POST['admin_user']), (string)$_POST['admin_pass'], trim((string)$_POST['admin_name']));
            unset($_SESSION['import_counts']);
            header('Location: install.php?step=5');
            exit;
        }
        if ($action === 'finish') {
            file_put_contents(INSTALL_LOCK, 'installed ' . now_str() . "\n");
            session_destroy();
            header('Location: install.php?step=done');
            exit;
        }
    } catch (Throwable $e) {
        $error = $e instanceof ApiError || $e instanceof PDOException ? $e->getMessage() : ('เกิดข้อผิดพลาด: ' . $e->getMessage());
    }
}

$step = (string)($_GET['step'] ?? '1');
if ($locked && $step !== 'done') $step = 'locked';
if (in_array($step, ['3', '4', '5'], true) && !authed()) $step = '2';
$cfg = existing_config();
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>ติดตั้งระบบครุภัณฑ์ RDF</title>
<style>
  :root { --teal:#0f766e; --teal-bg:#f0fdfa; --ink:#1e2a28; --muted:#64748b; --line:#e2e8f0; --bad:#b91c1c; --warn:#b45309; }
  * { box-sizing: border-box; }
  body { margin:0; background:#f8fafc; color:var(--ink); font:15px/1.6 'Leelawadee UI', Tahoma, sans-serif; }
  .wrap { max-width:720px; margin:0 auto; padding:24px 16px 48px; }
  h1 { font-size:22px; margin:0 0 4px; } .sub { color:var(--muted); margin:0 0 20px; }
  .steps { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:20px; }
  .steps span { padding:4px 10px; border-radius:999px; background:#e2e8f0; font-size:13px; }
  .steps span.on { background:var(--teal); color:#fff; }
  .card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:20px; margin-bottom:16px; }
  h2 { font-size:17px; margin:0 0 12px; }
  label { display:block; font-weight:600; margin:12px 0 4px; font-size:14px; }
  input[type=text], input[type=password], input[type=number], input[type=url], input[type=email] { width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font:inherit; }
  .row { display:grid; grid-template-columns:2fr 1fr; gap:12px; }
  .hint { color:var(--muted); font-size:13px; margin:4px 0 0; }
  button, .btn { display:inline-block; margin-top:16px; padding:10px 18px; border:0; border-radius:8px; background:var(--teal); color:#fff; font:inherit; font-weight:600; cursor:pointer; text-decoration:none; }
  button.ghost { background:#e2e8f0; color:var(--ink); }
  button:disabled { opacity:.6; cursor:wait; }
  table { width:100%; border-collapse:collapse; font-size:14px; } td { padding:6px 4px; border-bottom:1px solid var(--line); vertical-align:top; }
  .ok { color:var(--teal); font-weight:700; } .bad { color:var(--bad); font-weight:700; } .warn { color:var(--warn); font-weight:700; }
  .alert { padding:12px 14px; border-radius:8px; margin-bottom:16px; }
  .alert.err { background:#fef2f2; color:var(--bad); border:1px solid #fecaca; }
  .alert.info { background:var(--teal-bg); border:1px solid #99f6e4; }
  code { background:#f1f5f9; padding:1px 5px; border-radius:4px; font-size:13px; }
  .bar { height:10px; background:#e2e8f0; border-radius:999px; overflow:hidden; margin-top:12px; } .bar > div { height:100%; width:0; background:var(--teal); transition:width .3s; }
  @media (max-width:520px) { .row { grid-template-columns:1fr; } }
</style>
</head>
<body>
<div class="wrap">
  <h1>ติดตั้งระบบครุภัณฑ์ RDF</h1>
  <p class="sub">ย้ายจาก Google Apps Script + Sheets มาเป็น PHP + MySQL (จัดการผ่าน phpMyAdmin)</p>

  <?php if (!in_array($step, ['locked', 'done'], true)): ?>
  <div class="steps">
    <?php foreach (['1' => 'ตรวจเซิร์ฟเวอร์', '2' => 'ฐานข้อมูล', '3' => 'นำเข้าข้อมูล', '4' => 'ย้ายไฟล์ Drive', '5' => 'เสร็จสิ้น'] as $n => $label): ?>
      <span class="<?= (string)$n === $step ? 'on' : '' ?>"><?= h($n . '. ' . $label) ?></span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>

<?php if ($step === 'locked'): ?>
  <div class="card">
    <h2>ติดตั้งเรียบร้อยแล้ว</h2>
    <p>ตัวติดตั้งถูกล็อกไว้เพื่อความปลอดภัย <a href="./">ไปที่หน้าระบบ</a></p>
    <p class="hint">ถ้าต้องการติดตั้ง/นำเข้าข้อมูลใหม่ ให้ลบไฟล์ <code>config/installed.lock</code> ผ่าน Plesk → Files แล้วเปิดหน้านี้อีกครั้ง</p>
  </div>

<?php elseif ($step === 'done'): ?>
  <div class="card">
    <h2>ติดตั้งเสร็จสมบูรณ์</h2>
    <p>ตัวติดตั้งถูกล็อกแล้ว ขั้นตอนที่เหลือใน Plesk:</p>
    <ol>
      <li><b>Scheduled Tasks</b> → Add Task → Run a PHP script → <code>httpdocs/app/cron/overdue.php</code> ทุกวัน 08:00 (แจ้งเตือนเกินกำหนดคืน)</li>
      <li><b>Mail</b> → สร้างกล่องอีเมลผู้ส่งตามที่ตั้งไว้ และเปิด DKIM</li>
      <li><b>Backup Manager</b> → ตั้งสำรองข้อมูลรายวัน (ฐานข้อมูล + ไฟล์)</li>
    </ol>
    <a class="btn" href="./">เปิดระบบ</a>
  </div>

<?php elseif ($step === '1'): ?>
  <div class="card">
    <h2>1. ตรวจความพร้อมของเซิร์ฟเวอร์</h2>
    <table>
      <?php $blocking = false; foreach (requirement_checks() as [$label, $pass, $detail, $required]): if (!$pass && $required) $blocking = true; ?>
        <tr>
          <td><?= h($label) ?><?php if ($detail !== ''): ?><div class="hint"><?= h($detail) ?></div><?php endif; ?></td>
          <td style="text-align:right; white-space:nowrap"><?= $pass ? '<span class="ok">ผ่าน</span>' : ($required ? '<span class="bad">ไม่ผ่าน</span>' : '<span class="warn">ควรแก้</span>') ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <p class="hint">"ควรแก้" ติดตั้งต่อได้ แต่ควรปรับใน Plesk: PHP Settings (post_max_size, memory_limit), Hosting Settings (Document root = <code>httpdocs/public</code>), SSL/TLS Certificates</p>
    <?php if ($blocking): ?>
      <p class="bad">แก้รายการที่ "ไม่ผ่าน" ก่อน แล้วรีเฟรชหน้านี้</p>
    <?php else: ?>
      <a class="btn" href="install.php?step=2">ถัดไป</a>
    <?php endif; ?>
  </div>

<?php elseif ($step === '2'): ?>
  <form class="card" method="post" action="install.php?step=2">
    <h2>2. ฐานข้อมูล MySQL</h2>
    <p class="hint">สร้างฐานข้อมูลใน Plesk → Databases → Add Database (ได้ชื่อฐานข้อมูล ผู้ใช้ และรหัสผ่าน) จากนั้นจัดการข้อมูลได้ผ่านปุ่ม phpMyAdmin ในหน้าเดียวกัน</p>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="db">
    <div class="row">
      <div><label>Host</label><input type="text" name="db_host" value="<?= h($cfg['db']['host'] ?? 'localhost') ?>" required></div>
      <div><label>Port</label><input type="number" name="db_port" value="<?= h($cfg['db']['port'] ?? 3306) ?>"></div>
    </div>
    <label>ชื่อฐานข้อมูล</label><input type="text" name="db_name" value="<?= h($cfg['db']['name'] ?? '') ?>" required>
    <label>ผู้ใช้ฐานข้อมูล</label><input type="text" name="db_user" value="<?= h($cfg['db']['user'] ?? '') ?>" required autocomplete="off">
    <label>รหัสผ่านฐานข้อมูล</label><input type="password" name="db_pass" autocomplete="new-password">
    <label>URL ของเว็บ</label><input type="url" name="app_url" value="<?= h($cfg['app_url'] ?? default_app_url()) ?>" required>
    <p class="hint">ใช้สร้างลิงก์ใน QR code และอีเมล เช่น <code>https://material.rdf.or.th/</code></p>
    <label>อีเมลผู้ส่ง (แจ้งเตือน)</label><input type="email" name="mail_from" value="<?= h($cfg['mail_from'] ?? '') ?>" placeholder="noreply@material.rdf.or.th">
    <button type="submit">ทดสอบการเชื่อมต่อและสร้างตาราง</button>
  </form>

<?php elseif ($step === '3'): $hasData = data_row_count() > 0; ?>
  <form class="card" method="post" action="install.php?step=3" onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').textContent='กำลังดึงข้อมูล... (อาจใช้เวลา 1–3 นาที)';">
    <h2>3. นำเข้าข้อมูลจาก Google Sheets</h2>
    <p class="hint">ตัวติดตั้งจะเข้าสู่ระบบ Apps Script ด้วยบัญชี admin แล้วดึงทุกชีต (ครุภัณฑ์ ประวัติ ผู้ใช้ แหล่งเงิน สถานที่ ประวัติเข้าสู่ระบบ ErrorLog) มาใส่ MySQL ข้อมูลใน Google Sheets ไม่ถูกแก้ไข ผู้ใช้ทุกคนใช้รหัสผ่านเดิมได้ และ QR code ถูกสร้างใหม่ให้ชี้เว็บนี้</p>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="import">
    <label>Apps Script Web App URL</label><input type="url" name="gas_url" value="<?= h(DEFAULT_APPS_SCRIPT_URL) ?>" required>
    <p class="hint">ต้อง deploy code.gs เวอร์ชันที่มีคำสั่ง <code>exportAll</code> ก่อน</p>
    <div class="row">
      <div><label>ชื่อผู้ใช้ admin (ระบบเดิม)</label><input type="text" name="gas_user" required autocomplete="off"></div>
      <div><label>รหัสผ่าน</label><input type="password" name="gas_pass" required autocomplete="off"></div>
    </div>
    <?php if ($hasData): ?>
      <label style="font-weight:400"><input type="checkbox" name="confirm_wipe" value="1"> ลบข้อมูลเดิมในฐานข้อมูลนี้แล้วนำเข้าใหม่ (ใช้ตอนนำเข้าซ้ำวันย้ายจริง)</label>
    <?php endif; ?>
    <button type="submit">ดึงข้อมูลและนำเข้า</button>
  </form>
  <?php if (!$hasData): ?>
  <form class="card" method="post" action="install.php?step=3">
    <h2>หรือ เริ่มระบบใหม่ (ไม่มีข้อมูลเดิม)</h2>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="fresh">
    <div class="row">
      <div><label>ชื่อผู้ใช้ admin</label><input type="text" name="admin_user" value="admin" required></div>
      <div><label>ชื่อที่แสดง</label><input type="text" name="admin_name" value="ผู้ดูแลระบบ"></div>
    </div>
    <label>รหัสผ่าน</label><input type="password" name="admin_pass" required autocomplete="new-password">
    <p class="hint">อย่างน้อย 10 ตัว มีตัวพิมพ์เล็ก ตัวพิมพ์ใหญ่ ตัวเลข และอักขระพิเศษ</p>
    <button type="submit" class="ghost">สร้างบัญชีและข้ามการนำเข้า</button>
  </form>
  <?php endif; ?>

<?php elseif ($step === '4'): $counts = $_SESSION['import_counts'] ?? null; $pending = count(pending_drive_urls()); ?>
  <?php if ($counts): ?>
  <div class="alert info">
    นำเข้าสำเร็จ (ข้อมูล ณ <?= h($_SESSION['import_at'] ?? '') ?>):
    ครุภัณฑ์ <?= (int)$counts['assets'] ?> · ประวัติ <?= (int)$counts['history'] ?> · ผู้ใช้ <?= (int)$counts['staff'] ?> ·
    แหล่งเงิน <?= (int)$counts['fundingSources'] ?> · สถานที่ <?= (int)$counts['locationOptions'] ?> ·
    ประวัติเข้าสู่ระบบ <?= (int)$counts['loginHistory'] ?> · ErrorLog <?= (int)$counts['errorLog'] ?> · สร้าง QR ใหม่ <?= (int)$counts['qrcodes'] ?>
  </div>
  <?php endif; ?>
  <div class="card">
    <h2>4. ย้ายรูปภาพ/ใบเสร็จจาก Google Drive</h2>
    <p>พบไฟล์บน Google Drive ที่ยังไม่ได้ย้าย <b id="pending"><?= $pending ?></b> ไฟล์</p>
    <p class="hint">คัดลอกไฟล์มาเก็บบนเซิร์ฟเวอร์นี้ (ทีละ 5 ไฟล์) แล้วเปลี่ยนลิงก์ในฐานข้อมูลให้อัตโนมัติ ถ้าข้าม ลิงก์ Drive เดิมยังใช้ได้ตามปกติ และกลับมาทำทีหลังได้ด้วยการติดตั้งซ้ำ</p>
    <div class="bar"><div id="bar"></div></div>
    <p id="status" class="hint"></p>
    <button type="button" id="go" <?= $pending ? '' : 'disabled' ?>>เริ่มย้ายไฟล์</button>
    <a class="btn" href="install.php?step=5" style="background:#e2e8f0;color:var(--ink)">ข้าม / ถัดไป</a>
  </div>
  <script>
    (function () {
      var total = <?= $pending ?>, copied = 0, failed = 0;
      var btn = document.getElementById('go');
      btn.addEventListener('click', function () { btn.disabled = true; run(); });
      function run() {
        var fd = new FormData();
        fd.append('action', 'drive_batch');
        fd.append('csrf', <?= json_encode(csrf()) ?>);
        fetch('install.php', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (res) {
          if (!res.ok) { document.getElementById('status').textContent = 'ผิดพลาด: ' + res.message; btn.disabled = false; return; }
          copied += res.copied; failed += res.failed;
          document.getElementById('pending').textContent = res.remaining;
          document.getElementById('bar').style.width = (total ? Math.round((total - res.remaining) / total * 100) : 100) + '%';
          document.getElementById('status').textContent = 'ย้ายแล้ว ' + copied + ' ไฟล์' + (failed ? ' · ดาวน์โหลดไม่ได้ ' + failed + ' ไฟล์ (คงลิงก์ Drive เดิมไว้)' : '');
          if (res.remaining > 0) run(); else document.getElementById('status').textContent += ' — เสร็จแล้ว';
        }).catch(function (e) { document.getElementById('status').textContent = 'เชื่อมต่อไม่สำเร็จ กดเริ่มอีกครั้งเพื่อทำต่อ'; btn.disabled = false; });
      }
    })();
  </script>

<?php elseif ($step === '5'): ?>
  <form class="card" method="post" action="install.php?step=5">
    <h2>5. เสร็จสิ้นการติดตั้ง</h2>
    <p>กดปุ่มด้านล่างเพื่อล็อกตัวติดตั้ง (ป้องกันคนอื่นเปิดหน้านี้) แล้วเข้าสู่ระบบด้วยบัญชีเดิมได้ทันที</p>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="finish">
    <button type="submit">ล็อกตัวติดตั้งและเปิดใช้งาน</button>
  </form>
<?php endif; ?>
</div>
</body>
</html>
