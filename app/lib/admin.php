<?php
declare(strict_types=1);

// ========== ERROR LOG ==========
function sanitize_payload_for_log($payload)
{
    if (!is_array($payload)) return $payload;
    $sensitive = ['password', 'oldPassword', 'newPassword', 'idToken', 'token'];
    $copy = [];
    foreach ($payload as $k => $v) {
        if (in_array($k, $sensitive, true)) $copy[$k] = '(hidden)';
        elseif (is_string($v) && strncmp($v, 'data:', 5) === 0) $copy[$k] = '(file ' . strlen($v) . ' bytes)';
        else $copy[$k] = $v;
    }
    return $copy;
}

function log_error(string $source, string $context, string $message, $payload): void
{
    try {
        $username = '';
        try {
            if (is_array($payload) && !empty($payload['token'])) {
                $s = verify_session($payload['token']);
                if ($s) $username = $s['username'];
            }
        } catch (Throwable $e) { /* ignore */ }
        $detail = '';
        try {
            $safe = sanitize_payload_for_log($payload);
            $detail = $safe ? mb_substr((string)json_encode($safe, JSON_UNESCAPED_UNICODE), 0, 500) : '';
        } catch (Throwable $e) { $detail = ''; }
        insert_row('error_log', [
            'timestamp' => now_str(), 'source' => $source, 'context' => $context,
            'message' => $message, 'username' => $username, 'detail' => $detail,
        ]);
    } catch (Throwable $e) {
        // never let a logging failure break the real API response
    }
}

function api_log_client_error(array $data)
{
    log_error('client', str($data['context'] ?? '') ?: '(unknown)', str($data['message'] ?? ''), $data);
    return ['success' => true];
}

function table_objects(string $table, array $headers, string $order = 'DESC', int $limit = 0, string $where = '', array $params = []): array
{
    $sql = 'SELECT * FROM ' . qi($table) . ($where ? ' WHERE ' . $where : '') . ' ORDER BY `id` ' . $order . ($limit ? ' LIMIT ' . $limit : '');
    $out = [];
    foreach (q($sql, $params)->fetchAll() as $row) $out[] = row_values($row, $headers);
    return $out;
}

function api_get_error_log(array $data)
{
    require_admin($data['token'] ?? '');
    return table_objects('error_log', ERROR_LOG_HEADERS, 'DESC', 200);
}

function api_get_login_history(array $data)
{
    require_admin($data['token'] ?? '');
    return table_objects('login_history', LOGIN_HISTORY_HEADERS, 'DESC', 300);
}

function api_get_full_history(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $allowed = [];
    foreach (get_assets_raw() as $a) {
        if (can_access_dorm($session, $a['dormitory']) && $a['inventoryId'] !== '') $allowed[$a['inventoryId']] = true;
    }
    $rows = [];
    foreach (q('SELECT * FROM `history` ORDER BY `id` DESC')->fetchAll() as $row) {
        $obj = row_values($row, HISTORY_HEADERS);
        if ($obj['inventoryId'] !== '' && empty($allowed[$obj['inventoryId']])) continue;
        $rows[] = $obj;
        if (count($rows) >= 300) break;
    }
    return $rows;
}

function log_history($inventoryId, $itemName, string $actionType, $prevStatus, $newStatus, $actionBy, $note, $quantity = ''): void
{
    insert_row('history', [
        'timestamp' => now_str(),
        'inventoryId' => str($inventoryId),
        'itemName' => str($itemName),
        'actionType' => $actionType,
        'previousStatus' => str($prevStatus),
        'newStatus' => str($newStatus),
        'actionBy' => str($actionBy),
        'actionNote' => str($note),
        'quantity' => $quantity ? str($quantity) : '',
    ]);
}

// ========== SETUP / SYSTEM SETTINGS ==========
function api_setup(array $data)
{
    require_admin($data['token'] ?? '');
    create_schema(db());
    return ['success' => true, 'message' => 'ตั้งค่าฐานข้อมูลสำเร็จ'];
}

function api_get_system_settings(array $data)
{
    return ['googleClientId' => setting_get('GOOGLE_CLIENT_ID'), 'dormitories' => DORMITORIES];
}

function api_save_system_settings(array $data)
{
    require_admin($data['token'] ?? '');
    if (array_key_exists('googleClientId', $data)) setting_set('GOOGLE_CLIENT_ID', trim(str($data['googleClientId'])));
    return ['success' => true, 'message' => 'บันทึกการตั้งค่าเรียบร้อย'];
}

// ========== STAFF ACCOUNTS ==========
function role_or($value, string $fallback): string
{
    return in_array($value, ['admin', 'manager', 'staff'], true) ? $value : $fallback;
}

function api_create_staff_account(array $data)
{
    require_admin($data['token'] ?? '');
    $username = trim(str($data['username'] ?? ''));
    $password = str($data['password'] ?? '');
    $displayName = trim(str($data['displayName'] ?? ''));
    $email = trim(str($data['email'] ?? ''));
    $role = role_or($data['role'] ?? '', 'staff');
    $allowed = $role === 'admin' ? DORMITORIES : parse_allowed_dorms($data['allowedDorms'] ?? '', $role);
    $default = assert_valid_dormitory(str($data['defaultDorm'] ?? '') ?: ($allowed[0] ?? DORMITORIES[0]), false);
    if (!in_array($default, $allowed, true)) $default = $allowed[0] ?? DORMITORIES[0];

    if ($username === '' || $displayName === '') throw new ApiError('กรุณากรอกชื่อผู้ใช้และชื่อที่แสดง');
    assert_max_length($username, 'ชื่อผู้ใช้', 100);
    assert_max_length($displayName, 'ชื่อที่แสดง', 200);
    assert_max_length($email, 'อีเมล', 200);
    if ($email !== '' && !is_valid_email($email)) throw new ApiError('รูปแบบอีเมลไม่ถูกต้อง');
    if (find_staff_by_username($username)) throw new ApiError('มีชื่อผู้ใช้นี้อยู่แล้ว');
    if ($email !== '' && find_staff_by_email($email)) throw new ApiError('มีบัญชีอื่นผูกอีเมลนี้ไว้แล้ว');
    $err = validate_password_policy($password);
    if ($err) throw new ApiError($err);

    insert_row('staff', [
        'username' => $username, 'password' => hash_password($password), 'displayName' => $displayName,
        'email' => $email, 'role' => $role, 'status' => 'active', 'createdAt' => now_str(),
        'allowedDorms' => $role === 'admin' ? '*' : implode(',', $allowed), 'defaultDorm' => $default,
    ]);
    return ['success' => true, 'message' => 'สร้างบัญชีเรียบร้อย'];
}

function api_set_staff_access(array $data)
{
    require_admin($data['token'] ?? '');
    $staff = find_staff_by_username($data['username'] ?? '');
    if (!$staff) throw new ApiError('ไม่พบบัญชีนี้');
    $role = role_or($data['role'] ?? '', $staff['role']);
    $allowed = $role === 'admin' ? DORMITORIES : parse_allowed_dorms($data['allowedDorms'] ?? '', $role);
    $default = assert_valid_dormitory(str($data['defaultDorm'] ?? '') ?: ($allowed[0] ?? DORMITORIES[0]), false);
    if (!in_array($default, $allowed, true)) $default = $allowed[0] ?? DORMITORIES[0];
    update_row('staff', $staff['_id'], [
        'role' => $role, 'allowedDorms' => $role === 'admin' ? '*' : implode(',', $allowed), 'defaultDorm' => $default,
    ]);
    return ['success' => true, 'message' => 'อัปเดตสิทธิ์ผู้ใช้เรียบร้อย'];
}

function api_list_staff_accounts(array $data)
{
    require_admin($data['token'] ?? '');
    $list = [];
    foreach (q("SELECT * FROM `staff` WHERE `username` <> '' ORDER BY `id`")->fetchAll() as $row) {
        $obj = row_values($row, STAFF_HEADERS);
        unset($obj['password']);
        $list[] = $obj;
    }
    return $list;
}

function api_set_staff_status(array $data)
{
    $session = require_admin($data['token'] ?? '');
    $staff = find_staff_by_username($data['username'] ?? '');
    if (!$staff) throw new ApiError('ไม่พบบัญชีนี้');
    $newStatus = ($data['status'] ?? '') === 'active' ? 'active' : 'disabled';
    if (mb_strtolower($staff['username']) === mb_strtolower($session['username']) && $newStatus !== 'active') {
        throw new ApiError('ไม่สามารถปิดใช้งานบัญชีของตัวเองได้');
    }
    update_row('staff', $staff['_id'], ['status' => $newStatus]);
    return ['success' => true, 'message' => 'อัปเดตสถานะบัญชีเรียบร้อย'];
}

// ========== FUNDING SOURCES ==========
function api_get_funding_sources(array $data)
{
    require_auth($data['token'] ?? '');
    return table_objects('funding_sources', FUNDING_SOURCE_HEADERS, 'ASC', 0, "`name` <> ''");
}

function api_add_funding_source(array $data)
{
    require_admin($data['token'] ?? '');
    $name = trim(str($data['name'] ?? ''));
    if ($name === '') throw new ApiError('กรุณากรอกชื่อแหล่งเงิน');
    assert_max_length($name, 'แหล่งเงิน', 200);
    $row = q("SELECT `id` FROM `funding_sources` WHERE `name` <> '' AND LOWER(`name`) = LOWER(?) ORDER BY `id` LIMIT 1", [$name])->fetch();
    if ($row) {
        update_row('funding_sources', (int)$row['id'], ['status' => 'active']);
        return ['success' => true, 'message' => 'มีแหล่งเงินนี้อยู่แล้ว เปิดใช้งานให้แล้ว'];
    }
    insert_row('funding_sources', ['name' => $name, 'status' => 'active', 'createdAt' => now_str()]);
    return ['success' => true, 'message' => 'เพิ่มแหล่งเงินเรียบร้อย'];
}

function api_set_funding_source_status(array $data)
{
    require_admin($data['token'] ?? '');
    $name = trim(str($data['name'] ?? ''));
    $newStatus = ($data['status'] ?? '') === 'active' ? 'active' : 'disabled';
    $row = q("SELECT `id` FROM `funding_sources` WHERE `name` <> '' AND LOWER(`name`) = LOWER(?) ORDER BY `id` LIMIT 1", [$name])->fetch();
    if (!$row) throw new ApiError('ไม่พบแหล่งเงินนี้');
    update_row('funding_sources', (int)$row['id'], ['status' => $newStatus]);
    return ['success' => true, 'message' => 'อัปเดตสถานะแหล่งเงินเรียบร้อย'];
}

// ========== LOCATION OPTIONS ==========
function api_get_location_options(array $data)
{
    $session = require_auth($data['token'] ?? '');
    return array_values(array_filter(
        table_objects('location_options', LOCATION_OPTION_HEADERS, 'ASC', 0, "`name` <> ''"),
        function ($o) use ($session) { return can_access_dorm($session, $o['dormitory']); }
    ));
}

function find_location_option_id(string $name, string $dormitory): ?int
{
    $row = q("SELECT `id` FROM `location_options` WHERE `name` <> '' AND LOWER(`name`) = LOWER(?) AND COALESCE(`dormitory`, '') = ? ORDER BY `id` LIMIT 1", [$name, $dormitory])->fetch();
    return $row ? (int)$row['id'] : null;
}

function api_add_location_option(array $data)
{
    require_admin($data['token'] ?? '');
    $name = trim(str($data['name'] ?? ''));
    $dormitory = assert_valid_dormitory($data['dormitory'] ?? '', true);
    if ($name === '') throw new ApiError('กรุณากรอกชื่อสถานที่');
    assert_max_length($name, 'สถานที่', 200);
    $id = find_location_option_id($name, $dormitory);
    if ($id) {
        update_row('location_options', $id, ['status' => 'active']);
        return ['success' => true, 'message' => 'มีสถานที่นี้อยู่แล้ว เปิดใช้งานให้แล้ว'];
    }
    insert_row('location_options', ['name' => $name, 'dormitory' => $dormitory, 'status' => 'active', 'createdAt' => now_str()]);
    return ['success' => true, 'message' => 'เพิ่มสถานที่เรียบร้อย'];
}

function api_set_location_option_status(array $data)
{
    require_admin($data['token'] ?? '');
    $name = trim(str($data['name'] ?? ''));
    $dormitory = assert_valid_dormitory($data['dormitory'] ?? '', true);
    $newStatus = ($data['status'] ?? '') === 'active' ? 'active' : 'disabled';
    $id = find_location_option_id($name, $dormitory);
    if (!$id) throw new ApiError('ไม่พบสถานที่นี้');
    update_row('location_options', $id, ['status' => $newStatus]);
    return ['success' => true, 'message' => 'อัปเดตสถานที่เรียบร้อย'];
}
