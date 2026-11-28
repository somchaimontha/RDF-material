<?php
// Used only by public/install.php: pulls every sheet from the old Apps Script
// backend (fn=exportAll) and loads it into MySQL, then optionally copies the
// Drive-hosted images/receipts onto this server.
declare(strict_types=1);

function appsscript_call(string $url, string $fn, array $payload, int $timeout = 120): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['fn' => $fn, 'payload' => $payload], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: text/plain;charset=utf-8'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true, // Apps Script answers via a 302 to googleusercontent.com (fetched as GET)
        CURLOPT_TIMEOUT => $timeout,
    ]);
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $body = curl_exec($ch);
        $json = is_string($body) ? json_decode($body, true) : null;
        if (is_array($json)) break;
        usleep(500000 * $attempt);
    }
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_array($json ?? null)) throw new ApiError('เชื่อมต่อ Apps Script ไม่สำเร็จ' . ($err ? ' (' . $err . ')' : '') . ' — ตรวจ URL และลองใหม่');
    if (empty($json['success'])) throw new ApiError('Apps Script: ' . ($json['message'] ?? 'ไม่ทราบสาเหตุ'));
    return is_array($json['data'] ?? null) ? $json['data'] : [];
}

function fetch_export_from_appsscript(string $url, string $username, string $password): array
{
    $session = appsscript_call($url, 'login', ['username' => $username, 'password' => $password], 60);
    if (($session['role'] ?? '') !== 'admin') throw new ApiError('ต้องใช้บัญชีผู้ดูแลระบบ (admin) ในการดึงข้อมูล');
    try {
        $export = appsscript_call($url, 'exportAll', ['token' => $session['token']], 300);
    } catch (ApiError $e) {
        if (strpos($e->getMessage(), 'exportAll') !== false) {
            throw new ApiError('Apps Script ยังไม่มีคำสั่ง exportAll — deploy code.gs เวอร์ชันล่าสุดก่อน แล้วลองใหม่');
        }
        throw $e;
    } finally {
        try { appsscript_call($url, 'logout', ['token' => $session['token']], 30); } catch (Throwable $e) { /* ignore */ }
    }
    if (empty($export['sheets']) || empty($export['sheetNames'])) throw new ApiError('ข้อมูลจาก Apps Script ไม่ครบ');
    return $export;
}

function data_row_count(): int
{
    $n = 0;
    foreach (DATA_TABLES as [$table]) $n += (int)q('SELECT COUNT(*) AS c FROM ' . qi($table))->fetch()['c'];
    return $n;
}

// Replaces every data table with the export's contents. Columns are matched
// by header name, so sheets with reordered or extra columns still import.
function import_export(array $export): array
{
    $counts = [];
    $pdo = db();
    foreach (DATA_TABLES as $key => [$table, $headers]) {
        $pdo->exec('DELETE FROM ' . qi($table));
        $pdo->exec('ALTER TABLE ' . qi($table) . ' AUTO_INCREMENT = 1');
        $sheetName = $export['sheetNames'][$key] ?? '';
        $values = $export['sheets'][$sheetName] ?? [];
        $counts[$key] = 0;
        if (count($values) < 2) continue;

        $sheetHeaders = array_map('strval', $values[0]);
        $colIndex = [];
        foreach ($headers as $h) {
            $i = array_search($h, $sheetHeaders, true);
            if ($i !== false) $colIndex[$h] = $i;
        }
        $pdo->beginTransaction();
        try {
            for ($r = 1; $r < count($values); $r++) {
                $row = $values[$r];
                if (implode('', array_map('strval', $row)) === '') continue; // fully blank sheet row
                $rec = [];
                foreach ($headers as $h) $rec[$h] = isset($colIndex[$h]) ? (string)($row[$colIndex[$h]] ?? '') : '';
                if ($table === 'assets') {
                    // Sheets display formatting ("1,500", "฿1,500.00") -> plain numbers the frontend parses.
                    foreach (['quantity', 'price', 'borrowedQuantity'] as $f) {
                        $plain = preg_replace('/[,\s฿]|บาท/u', '', $rec[$f]);
                        if ($plain !== $rec[$f] && is_numeric($plain)) $rec[$f] = num_str($plain);
                    }
                }
                insert_row($table, $rec);
                $counts[$key]++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
    if (isset($export['settings']['GOOGLE_CLIENT_ID'])) setting_set('GOOGLE_CLIENT_ID', (string)$export['settings']['GOOGLE_CLIENT_ID']);
    $counts['qrcodes'] = regenerate_all_qr_codes();
    return $counts;
}

function create_initial_admin(string $username, string $password, string $displayName): void
{
    if (find_staff_by_username($username)) throw new ApiError('มีชื่อผู้ใช้นี้อยู่แล้ว');
    $err = validate_password_policy($password);
    if ($err) throw new ApiError($err);
    insert_row('staff', [
        'username' => $username, 'password' => hash_password($password), 'displayName' => $displayName ?: 'ผู้ดูแลระบบ',
        'email' => '', 'role' => 'admin', 'status' => 'active', 'createdAt' => now_str(), 'allowedDorms' => '*', 'defaultDorm' => DORMITORIES[0],
    ]);
}

// ----- Google Drive files -> storage/uploads -----
function drive_file_id(string $url): ?string
{
    if (strpos($url, 'google.com') === false && strpos($url, 'googleusercontent.com') === false) return null;
    if (preg_match('~/d/([A-Za-z0-9_-]{10,})~', $url, $m)) return $m[1];
    if (preg_match('~[?&]id=([A-Za-z0-9_-]{10,})~', $url, $m)) return $m[1];
    return null;
}

function pending_drive_urls(): array
{
    $urls = [];
    foreach (array_keys(FILE_FIELDS) as $col) {
        foreach (q('SELECT DISTINCT ' . qi($col) . ' AS u FROM `assets` WHERE ' . qi($col) . " LIKE '%google%'")->fetchAll(PDO::FETCH_COLUMN) as $u) {
            if (drive_file_id((string)$u)) $urls[(string)$u] = true;
        }
    }
    $failed = json_decode(setting_get('DRIVE_FAILED', '[]'), true) ?: [];
    return array_values(array_diff(array_keys($urls), $failed));
}

// Copies up to $limit Drive files; returns [copied, failed, remaining].
function migrate_drive_batch(int $limit = 5): array
{
    $failedList = json_decode(setting_get('DRIVE_FAILED', '[]'), true) ?: [];
    $copied = 0;
    $failed = 0;
    foreach (array_slice(pending_drive_urls(), 0, $limit) as $url) {
        $id = drive_file_id($url);
        $bytes = download_drive_file($id);
        $types = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp', 'image/gif' => '.gif', 'application/pdf' => '.pdf'];
        $mime = $bytes !== null ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : '';
        if ($bytes === null || !isset($types[$mime])) {
            $failedList[] = $url;
            $failed++;
            continue;
        }
        $newUrl = store_upload($bytes, 'drive_' . $id . $types[$mime]);
        if ($newUrl === '') {
            $failedList[] = $url;
            $failed++;
            continue;
        }
        foreach (array_keys(FILE_FIELDS) as $col) {
            q('UPDATE `assets` SET ' . qi($col) . ' = ? WHERE ' . qi($col) . ' = ?', [$newUrl, $url]);
        }
        $copied++;
    }
    setting_set('DRIVE_FAILED', json_encode(array_values(array_unique($failedList))));
    return ['copied' => $copied, 'failed' => $failed, 'remaining' => count(pending_drive_urls()), 'failedTotal' => count(array_unique($failedList))];
}

function download_drive_file(string $id): ?string
{
    $ch = curl_init('https://drive.google.com/uc?export=download&id=' . rawurlencode($id));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_MAXFILESIZE => 15 * 1024 * 1024,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return is_string($body) && $code === 200 && $body !== '' ? $body : null;
}
