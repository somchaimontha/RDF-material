<?php
declare(strict_types=1);

const SESSION_TTL_SEC = 5 * 60 * 60;
const RATE_LIMIT_MAX_ATTEMPTS = 8;
const RATE_LIMIT_FAIL_WINDOW_SEC = 600;
const RATE_LIMIT_LOCKOUT_SEC = 600;

// ----- passwords -----
// Accounts imported from Google Sheets carry the old unsalted
// "sha256:<hex>" hashes; they still verify, and are upgraded to
// password_hash() (bcrypt) the next time that person logs in.
function hash_password(string $password): string
{
    return password_hash($password, PASSWORD_DEFAULT);
}

function verify_password(string $input, string $stored): bool
{
    if ($input === '' || $stored === '') return false;
    if (strncmp($stored, 'sha256:', 7) === 0) {
        return hash_equals($stored, 'sha256:' . hash('sha256', $input));
    }
    return password_verify($input, $stored);
}

function password_needs_upgrade(string $stored): bool
{
    return strncmp($stored, 'sha256:', 7) === 0 || password_needs_rehash($stored, PASSWORD_DEFAULT);
}

// ----- sessions -----
function create_session(string $username, string $role, string $displayName, array $allowedDorms, string $defaultDorm): string
{
    $token = uuid4();
    $payload = json_encode([
        'username' => $username,
        'role' => $role,
        'displayName' => $displayName,
        'allowedDorms' => $allowedDorms,
        'defaultDorm' => $defaultDorm !== '' ? $defaultDorm : ($allowedDorms[0] ?? DORMITORIES[0]),
    ], JSON_UNESCAPED_UNICODE);
    q('INSERT INTO `sessions` (`token`, `payload`, `expires_at`) VALUES (?, ?, ?)', [$token, $payload, time() + SESSION_TTL_SEC]);
    if (random_int(1, 50) === 1) q('DELETE FROM `sessions` WHERE `expires_at` < ?', [time()]);
    return $token;
}

function verify_session($token): ?array
{
    $token = str($token);
    if ($token === '') return null;
    $row = q('SELECT `payload` FROM `sessions` WHERE `token` = ? AND `expires_at` > ?', [$token, time()])->fetch();
    if (!$row) return null;
    $s = json_decode($row['payload'], true);
    return is_array($s) ? $s : null;
}

function destroy_session($token): void
{
    $token = str($token);
    if ($token !== '') q('DELETE FROM `sessions` WHERE `token` = ?', [$token]);
}

function require_auth($token): array
{
    $session = verify_session($token);
    if (!$session) throw new ApiError('กรุณาเข้าสู่ระบบใหม่');
    if (empty($session['allowedDorms']) || empty($session['defaultDorm'])) {
        $staff = find_staff_by_username($session['username']);
        if ($staff) {
            $access = get_staff_access($staff);
            $session['allowedDorms'] = $access['allowedDorms'];
            $session['defaultDorm'] = $access['defaultDorm'];
        }
    }
    return $session;
}

function require_admin($token): array
{
    $session = require_auth($token);
    if (($session['role'] ?? '') !== 'admin') throw new ApiError('ต้องเป็นผู้ดูแลระบบเท่านั้นถึงจะทำรายการนี้ได้');
    return $session;
}

// ----- dormitory access -----
function parse_allowed_dorms($value, $role): array
{
    if ($role === 'admin') return DORMITORIES;
    if (is_array($value)) $value = implode(',', $value);
    if (trim(str($value)) === '*') return DORMITORIES;
    $out = [];
    foreach (explode(',', str($value)) as $d) {
        $d = trim($d);
        if (in_array($d, DORMITORIES, true) && !in_array($d, $out, true)) $out[] = $d;
    }
    return $out ?: DORMITORIES;
}

function get_staff_access(array $staff): array
{
    $allowed = parse_allowed_dorms($staff['allowedDorms'] ?? '', $staff['role'] ?? '');
    $default = trim(str($staff['defaultDorm'] ?? ''));
    if (!in_array($default, $allowed, true)) $default = $allowed[0] ?? DORMITORIES[0];
    return ['allowedDorms' => $allowed, 'defaultDorm' => $default];
}

function make_session_payload(array $staff): array
{
    $access = get_staff_access($staff);
    return [
        'username' => $staff['username'],
        'role' => $staff['role'],
        'displayName' => $staff['displayName'],
        'allowedDorms' => $access['allowedDorms'],
        'defaultDorm' => $access['defaultDorm'],
    ];
}

function can_access_dorm(?array $session, $dormitory): bool
{
    if (!$session) return false;
    if (($session['role'] ?? '') === 'admin') return true;
    $dorm = trim(str($dormitory));
    if ($dorm === '') return true; // existing rows are unassigned until migrated
    return in_array($dorm, parse_allowed_dorms($session['allowedDorms'] ?? '', $session['role'] ?? ''), true);
}

function require_dorm_access(array $session, $dormitory): void
{
    if (!can_access_dorm($session, $dormitory)) throw new ApiError('ไม่มีสิทธิ์จัดการข้อมูลของหอพักนี้');
}

function resolve_dormitory_for_write(array $data, array $session, $currentDormitory = ''): string
{
    $requested = array_key_exists('dormitory', $data) ? trim(str($data['dormitory'])) : trim(str($currentDormitory));
    if ($requested === '') {
        $requested = trim(str($session['defaultDorm'] ?? ''));
        if ($requested === '') $requested = parse_allowed_dorms($session['allowedDorms'] ?? '', $session['role'] ?? '')[0] ?? DORMITORIES[0];
    }
    $requested = assert_valid_dormitory($requested, false);
    require_dorm_access($session, $requested);
    return $requested;
}

// ----- rate limiting -----
function is_rate_limited(string $key): int
{
    $until = (int)(cache_get('lock_' . $key) ?? 0);
    return $until > time() ? $until : 0;
}

function record_failed_attempt(string $key): void
{
    $attempts = (int)(cache_get('fail_' . $key) ?? 0) + 1;
    if ($attempts >= RATE_LIMIT_MAX_ATTEMPTS) {
        cache_put('lock_' . $key, (string)(time() + RATE_LIMIT_LOCKOUT_SEC), RATE_LIMIT_LOCKOUT_SEC);
        cache_remove('fail_' . $key);
    } else {
        cache_put('fail_' . $key, (string)$attempts, RATE_LIMIT_FAIL_WINDOW_SEC);
    }
}

function clear_failed_attempts(string $key): void
{
    cache_remove('fail_' . $key);
    cache_remove('lock_' . $key);
}

// ----- staff lookup -----
function find_staff_by_username($username): ?array
{
    $username = str($username);
    if ($username === '') return null;
    $row = q('SELECT * FROM `staff` WHERE LOWER(`username`) = LOWER(?) ORDER BY `id` LIMIT 1', [$username])->fetch();
    return $row ? row_values($row, STAFF_HEADERS) + ['_id' => (int)$row['id']] : null;
}

function find_staff_by_email($email): ?array
{
    $email = str($email);
    if ($email === '') return null;
    $row = q("SELECT * FROM `staff` WHERE `email` <> '' AND LOWER(`email`) = LOWER(?) ORDER BY `id` LIMIT 1", [$email])->fetch();
    return $row ? row_values($row, STAFF_HEADERS) + ['_id' => (int)$row['id']] : null;
}

function log_login($username, $displayName, $role, string $result, $detail): void
{
    try {
        insert_row('login_history', [
            'timestamp' => now_str(),
            'username' => str($username),
            'displayName' => str($displayName),
            'role' => str($role),
            'result' => $result === 'success' ? 'success' : 'failed',
            'detail' => str($detail),
        ]);
    } catch (Throwable $e) { /* never let logging break login */ }
}

// ----- API: login / logout / profile -----
function api_login(array $data)
{
    $username = trim(str($data['username'] ?? ''));
    $password = str($data['password'] ?? '');
    if ($username === '' || $password === '') throw new ApiError('กรุณากรอกชื่อผู้ใช้และรหัสผ่าน');

    $key = 'login_' . mb_strtolower($username);
    $lockedUntil = is_rate_limited($key);
    if ($lockedUntil) {
        $waitMin = (int)ceil(($lockedUntil - time()) / 60);
        throw new ApiError('เข้าสู่ระบบผิดหลายครั้งเกินไป ระบบล็อกชั่วคราว ลองใหม่ในอีก ~' . $waitMin . ' นาที');
    }

    $staff = find_staff_by_username($username);
    if (!$staff || $staff['status'] !== 'active' || !verify_password($password, $staff['password'])) {
        record_failed_attempt($key);
        log_login($username, '', '', 'failed', 'รหัสผ่านไม่ถูกต้องหรือบัญชีไม่ใช้งาน');
        throw new ApiError('ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง');
    }
    clear_failed_attempts($key);
    if (password_needs_upgrade($staff['password'])) {
        update_row('staff', $staff['_id'], ['password' => hash_password($password)]);
    }

    log_login($staff['username'], $staff['displayName'], $staff['role'], 'success', 'เข้าสู่ระบบสำเร็จ');
    $payload = make_session_payload($staff);
    $payload['token'] = create_session($staff['username'], $staff['role'], $staff['displayName'], $payload['allowedDorms'], $payload['defaultDorm']);
    return $payload;
}

function api_login_with_google(array $data)
{
    $idToken = str($data['idToken'] ?? '');
    if ($idToken === '') throw new ApiError('ไม่พบ Google ID token');
    $clientId = setting_get('GOOGLE_CLIENT_ID');
    if ($clientId === '') throw new ApiError('ยังไม่ได้ตั้งค่า Google Client ID');

    $info = http_get_json('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken));
    if ($info === null) throw new ApiError('เชื่อมต่อ Google ไม่สำเร็จ ลองใหม่อีกครั้ง');
    if (!empty($info['error']) || empty($info['email'])) throw new ApiError('Google token ไม่ถูกต้องหรือหมดอายุ');
    // tokeninfo only proves the token is Google-issued; `aud` proves it was issued for THIS app.
    if (($info['aud'] ?? '') !== $clientId) throw new ApiError('Token นี้ไม่ได้ออกให้สำหรับแอปนี้');
    $verified = $info['email_verified'] ?? '';
    if ($verified !== 'true' && $verified !== true) throw new ApiError('อีเมลนี้ยังไม่ได้ยืนยันกับ Google');

    $staff = find_staff_by_email(mb_strtolower(trim((string)$info['email'])));
    if (!$staff || $staff['status'] !== 'active') {
        throw new ApiError('ไม่พบบัญชีที่ผูกกับอีเมลนี้ในระบบ กรุณาติดต่อผู้ดูแลระบบ หรือผูกอีเมลนี้ในหน้า "แก้ไขข้อมูลส่วนตัว" ก่อน');
    }
    log_login($staff['username'], $staff['displayName'], $staff['role'], 'success', 'เข้าสู่ระบบด้วย Google');
    $payload = make_session_payload($staff);
    $payload['token'] = create_session($staff['username'], $staff['role'], $staff['displayName'], $payload['allowedDorms'], $payload['defaultDorm']);
    return $payload;
}

function api_logout(array $data)
{
    destroy_session($data['token'] ?? '');
    return ['success' => true];
}

function api_get_own_profile(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $staff = find_staff_by_username($session['username']);
    if (!$staff) throw new ApiError('ไม่พบบัญชีผู้ใช้');
    $access = get_staff_access($staff);
    return [
        'username' => $staff['username'], 'displayName' => $staff['displayName'], 'email' => $staff['email'],
        'role' => $staff['role'], 'allowedDorms' => $access['allowedDorms'], 'defaultDorm' => $access['defaultDorm'],
    ];
}

function api_update_own_profile(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $staff = find_staff_by_username($session['username']);
    if (!$staff) throw new ApiError('ไม่พบบัญชีผู้ใช้');

    $displayName = trim(str($data['displayName'] ?? ''));
    $email = trim(str($data['email'] ?? ''));
    if ($displayName === '') throw new ApiError('กรุณากรอกชื่อที่แสดง');
    assert_max_length($displayName, 'ชื่อที่แสดง', 200);
    assert_max_length($email, 'อีเมล', 200);
    if ($email !== '' && !is_valid_email($email)) throw new ApiError('รูปแบบอีเมลไม่ถูกต้อง');
    if ($email !== '') {
        $existing = find_staff_by_email($email);
        if ($existing && mb_strtolower($existing['username']) !== mb_strtolower($staff['username'])) {
            throw new ApiError('มีบัญชีอื่นผูกอีเมลนี้ไว้แล้ว');
        }
    }
    update_row('staff', $staff['_id'], ['displayName' => $displayName, 'email' => $email]);

    $access = get_staff_access($staff);
    $token = create_session($staff['username'], $staff['role'], $displayName, $access['allowedDorms'], $access['defaultDorm']);
    return ['token' => $token, 'username' => $staff['username'], 'role' => $staff['role'], 'displayName' => $displayName,
        'allowedDorms' => $access['allowedDorms'], 'defaultDorm' => $access['defaultDorm']];
}

function api_change_password(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $old = str($data['oldPassword'] ?? '');
    $new = str($data['newPassword'] ?? '');
    $staff = find_staff_by_username($session['username']);
    if (!$staff || !verify_password($old, $staff['password'])) throw new ApiError('รหัสผ่านเดิมไม่ถูกต้อง');
    $err = validate_password_policy($new);
    if ($err) throw new ApiError($err);
    update_row('staff', $staff['_id'], ['password' => hash_password($new)]);
    return ['success' => true, 'message' => 'เปลี่ยนรหัสผ่านเรียบร้อย'];
}
