<?php
declare(strict_types=1);

const EDITABLE_FIELDS = [
    'purchaseDate', 'itemName', 'category', 'quantity', 'unit', 'price',
    'sourceOfMoney', 'location', 'buyerName', 'installer', 'note', 'description', 'dormitory',
];
const NUMERIC_FIELDS = ['quantity', 'price'];
const FILE_FIELDS = [
    'image' => 'img1_', 'image2' => 'img2_', 'receipt' => 'rcpt1_',
    'receipt2' => 'rcpt2_', 'receipt3' => 'rcpt3_', 'receipt4' => 'rcpt4_',
];
const SHORT_TEXT_FIELDS = ['unit', 'sourceOfMoney', 'location', 'buyerName', 'installer'];

// ========== IDs / QR ==========
function get_category_code(string $category): string
{
    $codes = ['electrical' => 'ELC', 'furniture' => 'FUR', 'it' => 'IT', 'cleaning' => 'CLN', 'sports' => 'SPT', 'kitchen' => 'KIT'];
    return $codes[$category] ?? 'OTH';
}

function inventory_prefix(string $category): string
{
    return 'RDF_voco_' . get_category_code($category) . '_' . date('Y') . '_';
}

function max_sequence_for_prefix(string $prefix, array $ids): int
{
    $max = 0;
    foreach ($ids as $id) {
        $id = (string)$id;
        if (strpos($id, $prefix) === 0) {
            $n = parse_whole_quantity(substr($id, strlen($prefix)), -1);
            if ($n > $max) $max = $n;
        }
    }
    return $max;
}

function all_inventory_ids_with_prefix(string $prefix): array
{
    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
    return q('SELECT `inventoryId` FROM `assets` WHERE `inventoryId` LIKE ?', [$like])->fetchAll(PDO::FETCH_COLUMN);
}

function generate_inventory_id(string $category, array $alsoUsed = []): string
{
    $prefix = inventory_prefix($category);
    $max = max_sequence_for_prefix($prefix, array_merge(all_inventory_ids_with_prefix($prefix), $alsoUsed));
    return $prefix . str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
}

function inventory_id_exists(string $inventoryId): bool
{
    if ($inventoryId === '') return false;
    return (bool)q('SELECT 1 FROM `assets` WHERE `inventoryId` = ? LIMIT 1', [$inventoryId])->fetch();
}

function generate_qr_code_url(string $inventoryId): string
{
    $viewUrl = app_url() . '?action=viewItem&id=' . rawurlencode($inventoryId);
    return 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . rawurlencode($viewUrl);
}

function regenerate_all_qr_codes(): int
{
    $updated = 0;
    foreach (q("SELECT `id`, `inventoryId` FROM `assets` WHERE `inventoryId` <> ''")->fetchAll() as $row) {
        update_row('assets', (int)$row['id'], ['qrcode' => generate_qr_code_url($row['inventoryId'])]);
        $updated++;
    }
    return $updated;
}

function api_regenerate_all_qr_codes(array $data)
{
    require_admin($data['token'] ?? '');
    $n = regenerate_all_qr_codes();
    if ($n === 0) return ['success' => true, 'message' => 'ไม่มีข้อมูลให้อัปเดต', 'updated' => 0];
    return ['success' => true, 'message' => 'อัปเดต QR code ใหม่ทั้งหมดแล้ว', 'updated' => $n];
}

function api_fix_duplicate_inventory_ids(array $data)
{
    require_admin($data['token'] ?? '');
    $renamed = with_lock('rdf_assets', function () {
        $rows = q("SELECT `id`, `inventoryId`, `category`, `itemName` FROM `assets` WHERE `inventoryId` <> '' ORDER BY `id`")->fetchAll();
        $counts = [];
        foreach ($rows as $r) $counts[$r['inventoryId']] = ($counts[$r['inventoryId']] ?? 0) + 1;
        $used = array_map('strval', array_keys($counts));
        $seen = [];
        $renamed = [];
        foreach ($rows as $r) {
            $id = $r['inventoryId'];
            if ($counts[$id] <= 1) continue;
            if (empty($seen[$id])) { $seen[$id] = true; continue; }
            $newId = generate_inventory_id((string)($r['category'] ?: 'others'), $used);
            $used[] = $newId;
            update_row('assets', (int)$r['id'], ['inventoryId' => $newId, 'qrcode' => generate_qr_code_url($newId)]);
            log_history($newId, $r['itemName'], 'เปลี่ยนรหัสอัตโนมัติ (รหัสเดิมซ้ำ)', $id, $newId, 'ระบบ',
                'รหัสเดิม "' . $id . '" ซ้ำกับรายการอื่น จึงสร้างรหัสใหม่ให้อัตโนมัติ');
            $renamed[] = ['oldId' => $id, 'newId' => $newId, 'itemName' => (string)$r['itemName']];
        }
        return $renamed;
    });

    if ($renamed) {
        $body = implode("\n", array_map(function ($r) { return '- "' . $r['itemName'] . '": ' . $r['oldId'] . ' -> ' . $r['newId']; }, $renamed));
        send_mail(admin_emails(), '[ระบบครุภัณฑ์ RDF] พบและแก้ไขรหัสซ้ำ ' . count($renamed) . ' รายการ',
            "ระบบตรวจพบรหัสครุภัณฑ์ซ้ำกันและสร้างรหัสใหม่ให้อัตโนมัติ (ต้องพิมพ์ป้าย QR ใหม่ให้รายการเหล่านี้):\n\n" . $body);
    }
    return [
        'success' => true,
        'message' => $renamed ? ('แก้ไขรหัสซ้ำ ' . count($renamed) . ' รายการ (ดูรายละเอียดในอีเมล)') : 'ไม่พบรหัสซ้ำ',
        'renamed' => $renamed,
    ];
}

// ========== FILE UPLOADS (replaces Google Drive) ==========
// Files live in storage/uploads (outside the web root) and are served by
// public/api/file.php. Returns '' on any failure, like code.gs did.
function upload_file($base64Data, string $filename): string
{
    $base64Data = str($base64Data);
    if ($base64Data === '') return '';
    try {
        if (!preg_match('/^data:([^;]+);base64,(.+)$/s', $base64Data, $m)) return '';
        $extMap = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp', 'application/pdf' => '.pdf'];
        $contentType = $m[1];
        if (!isset($extMap[$contentType])) return '';
        if (floor(strlen($m[2]) * 3 / 4) > 10 * 1024 * 1024) return '';
        $bytes = base64_decode($m[2], true);
        if ($bytes === false) return '';
        // Trust the bytes, not the client's claimed type.
        $real = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset($extMap[$real])) return '';
        return store_upload($bytes, preg_replace('/\.[^.]*$/', '', $filename) . '_' . bin2hex(random_bytes(4)) . $extMap[$real]);
    } catch (Throwable $e) {
        return '';
    }
}

function store_upload(string $bytes, string $name): string
{
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0775, true);
    if (file_put_contents(UPLOAD_DIR . '/' . $name, $bytes) === false) return '';
    return app_url() . 'api/file.php?f=' . rawurlencode($name);
}

// ========== READ ==========
function asset_from_row(array $row): array
{
    $obj = row_values($row, ASSET_HEADERS);
    $total = parse_whole_quantity($obj['quantity'], 1) ?: 1;
    $ledger = read_borrow_ledger($obj);
    $borrowed = sum_borrowed_quantity($ledger);
    $obj['borrowedQuantity'] = (string)min($borrowed, $total);
    $obj['availableQuantity'] = (string)max($total - $borrowed, 0);
    $obj['borrowLoans'] = $ledger;
    $obj['_rowIndex'] = (int)$row['id'];
    return $obj;
}

// Newest first, soft-deleted rows skipped — same as getAssetsRaw().
function get_assets_raw(): array
{
    $out = [];
    foreach (q("SELECT * FROM `assets` WHERE COALESCE(`isDeleted`, '') = '' ORDER BY `id` DESC")->fetchAll() as $row) {
        $out[] = asset_from_row($row);
    }
    return $out;
}

function api_get_assets(array $data)
{
    $session = require_auth($data['token'] ?? '');
    return array_values(array_filter(get_assets_raw(), function ($a) use ($session) { return can_access_dorm($session, $a['dormitory']); }));
}

// Public — scanning a QR code shows basic info with no login.
function api_get_asset_by_id(array $data)
{
    $id = str($data['id'] ?? '');
    $row = q("SELECT * FROM `assets` WHERE `inventoryId` = ? AND COALESCE(`isDeleted`, '') = '' ORDER BY `id` DESC LIMIT 1", [$id])->fetch();
    if (!$row) throw new ApiError('ไม่พบข้อมูลครุภัณฑ์รหัสนี้');
    $asset = asset_from_row($row);

    $canSeePrivate = false;
    if (!empty($data['token'])) {
        try {
            $canSeePrivate = can_access_dorm(require_auth($data['token']), $asset['dormitory']);
        } catch (Throwable $e) {
            $canSeePrivate = false;
        }
    }

    if ($canSeePrivate) {
        $logs = [];
        foreach (q('SELECT * FROM `history` WHERE `inventoryId` = ? ORDER BY `id` DESC', [$id])->fetchAll() as $l) {
            $logs[] = ['timestamp' => (string)$l['timestamp'], 'actionType' => (string)$l['actionType'], 'newStatus' => (string)$l['newStatus'],
                'actionBy' => (string)$l['actionBy'], 'note' => (string)$l['actionNote']];
        }
        $asset['historyLogs'] = $logs;
        $asset['canEdit'] = true;
        return $asset;
    }

    $public = [];
    foreach (['inventoryId', 'itemName', 'category', 'quantity', 'borrowedQuantity', 'availableQuantity', 'unit', 'status', 'dormitory',
        'location', 'image', 'qrcode', 'currentBorrower', 'borrowDate', 'dueDate', 'description'] as $k) {
        $public[$k] = $asset[$k];
    }
    $public['historyLogs'] = [];
    $public['canEdit'] = false;
    return $public;
}

// Every mutating call carries a rowIndex (now the row id) + inventoryId; both must match.
function load_asset_row($rowIndex, $inventoryId): array
{
    $id = filter_var($rowIndex, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) throw new ApiError('ตำแหน่งข้อมูลไม่ถูกต้อง โปรดรีเฟรชแล้วลองใหม่');
    $row = q('SELECT * FROM `assets` WHERE `id` = ?', [$id])->fetch();
    if (!$row) throw new ApiError('ตำแหน่งข้อมูลไม่ถูกต้อง โปรดรีเฟรชแล้วลองใหม่');
    if ((string)$row['inventoryId'] !== str($inventoryId)) throw new ApiError('รหัสข้อมูลไม่ตรงกัน โปรดรีเฟรช');
    return ['id' => (int)$id] + row_values($row, ASSET_HEADERS);
}

// ========== CREATE ==========
function assert_asset_text_limits(array $d): void
{
    assert_max_length($d['itemName'] ?? null, 'ชื่อรายการ', 300);
    assert_max_length($d['note'] ?? null, 'หมายเหตุ', 1000);
    assert_max_length($d['description'] ?? null, 'คำอธิบาย/รายละเอียด', 1000);
    foreach (SHORT_TEXT_FIELDS as $f) assert_max_length($d[$f] ?? null, $f, 300);
}

function api_add_asset(array $data)
{
    $session = require_auth($data['token'] ?? '');
    assert_valid_category($data['category'] ?? null);
    $dormitory = resolve_dormitory_for_write($data, $session);
    $quantity = assert_valid_number($data['quantity'] ?? '', 'จำนวน', 0);
    $price = assert_valid_number($data['price'] ?? '', 'ราคา', 0);
    assert_asset_text_limits($data);
    $status = str($data['status'] ?? '') ?: 'ใช้งานได้';
    assert_valid_status($status);

    $t = (string)round(microtime(true) * 1000);
    $files = [];
    foreach (FILE_FIELDS as $field => $prefix) {
        $files[$field] = !empty($data[$field]) ? upload_file($data[$field], $prefix . $t) : '';
    }

    $inventoryId = with_lock('rdf_assets', function () use ($data, $quantity, $price, $status, $files, $dormitory) {
        $inventoryId = trim(str($data['inventoryId'] ?? '')) ?: generate_inventory_id($data['category']);
        if (inventory_id_exists($inventoryId)) throw new ApiError('มีรหัสครุภัณฑ์นี้อยู่แล้ว');
        insert_row('assets', [
            'timestamp' => now_str(),
            'purchaseDate' => str($data['purchaseDate'] ?? ''),
            'inventoryId' => $inventoryId,
            'itemName' => str($data['itemName'] ?? ''),
            'category' => $data['category'],
            'quantity' => num_str($quantity),
            'unit' => str($data['unit'] ?? ''),
            'price' => num_str($price),
            'sourceOfMoney' => str($data['sourceOfMoney'] ?? ''),
            'location' => str($data['location'] ?? ''),
            'buyerName' => str($data['buyerName'] ?? ''),
            'installer' => str($data['installer'] ?? ''),
            'status' => $status,
            'note' => str($data['note'] ?? ''),
            'qrcode' => generate_qr_code_url($inventoryId),
            'currentBorrower' => '', 'borrowDate' => '', 'dueDate' => '', 'isDeleted' => '',
            'description' => str($data['description'] ?? ''),
            'borrowedQuantity' => '', 'borrowLedger' => '',
            'dormitory' => $dormitory,
        ] + $files);
        return $inventoryId;
    });
    log_history($inventoryId, $data['itemName'] ?? '', 'เพิ่มครุภัณฑ์ใหม่', '', $status, $session['displayName'], 'สร้างเข้าระบบ');
    return ['success' => true, 'message' => 'บันทึกข้อมูลเรียบร้อย', 'inventoryId' => $inventoryId];
}

function api_add_bulk_assets(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) === 0) throw new ApiError('ไม่มีรายการที่จะนำเข้า');
    if (count($items) > 2000) throw new ApiError('นำเข้าได้ครั้งละไม่เกิน 2,000 รายการ');

    return with_lock('rdf_assets', function () use ($items, $session) {
        $existing = array_fill_keys(array_map('strval', q("SELECT `inventoryId` FROM `assets` WHERE `inventoryId` <> ''")->fetchAll(PDO::FETCH_COLUMN)), true);
        $clean = [];
        foreach (array_values($items) as $idx => $it) {
            $it = is_array($it) ? $it : [];
            $category = str($it['category'] ?? '') ?: 'others';
            assert_valid_category($category);
            $quantity = assert_valid_number($it['quantity'] ?? '', 'จำนวน', 0);
            $price = assert_valid_number($it['price'] ?? '', 'ราคา', 0);
            if (trim(str($it['itemName'] ?? '')) === '') throw new ApiError('มีรายการที่ไม่ได้กรอก "ชื่อรายการ" (แถวที่ ' . ($idx + 1) . ')');
            assert_asset_text_limits($it);
            $dormitory = resolve_dormitory_for_write($it, $session);
            $c = [
                'itemName' => trim(str($it['itemName'])), 'category' => $category, 'quantity' => num_str($quantity),
                'unit' => trim(str($it['unit'] ?? '')), 'price' => num_str($price),
                'sourceOfMoney' => trim(str($it['sourceOfMoney'] ?? '')), 'location' => trim(str($it['location'] ?? '')),
                'buyerName' => trim(str($it['buyerName'] ?? '')), 'installer' => trim(str($it['installer'] ?? '')),
                'purchaseDate' => trim(str($it['purchaseDate'] ?? '')), 'description' => trim(str($it['description'] ?? '')),
                'note' => trim(str($it['note'] ?? '')), 'inventoryId' => '', 'dormitory' => $dormitory,
            ];
            $eid = trim(str($it['inventoryId'] ?? ''));
            if ($eid !== '') {
                if (isset($existing[$eid])) throw new ApiError('รหัสครุภัณฑ์ "' . $eid . '" ซ้ำกับข้อมูลเดิม (แถวที่ ' . ($idx + 1) . ')');
                $existing[$eid] = true;
                $c['inventoryId'] = $eid;
            }
            $clean[] = $c;
        }
        foreach ($clean as &$c) {
            if ($c['inventoryId'] !== '') continue;
            $prefix = inventory_prefix($c['category']);
            $c['inventoryId'] = $prefix . str_pad((string)(max_sequence_for_prefix($prefix, array_keys($existing)) + 1), 3, '0', STR_PAD_LEFT);
            $existing[$c['inventoryId']] = true;
        }
        unset($c);

        $ts = now_str();
        db()->beginTransaction();
        try {
            foreach ($clean as $c) {
                insert_row('assets', $c + [
                    'timestamp' => $ts, 'status' => 'ใช้งานได้', 'qrcode' => generate_qr_code_url($c['inventoryId']),
                    'image' => '', 'image2' => '', 'receipt' => '', 'receipt2' => '', 'receipt3' => '', 'receipt4' => '',
                    'currentBorrower' => '', 'borrowDate' => '', 'dueDate' => '', 'isDeleted' => '',
                    'borrowedQuantity' => '', 'borrowLedger' => '',
                ]);
            }
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            throw $e;
        }
        log_history('', 'นำเข้าข้อมูลชุดใหญ่ ' . count($clean) . ' รายการ', 'นำเข้าข้อมูล', '', '', $session['username'], 'เพิ่มทีละชุดจาก Bulk import');
        return ['success' => true, 'message' => 'นำเข้า ' . count($clean) . ' รายการสำเร็จ', 'count' => count($clean),
            'firstIds' => array_slice(array_column($clean, 'inventoryId'), 0, 10)];
    });
}

// ========== UPDATE / DELETE ==========
function api_update_asset_status(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $newStatus = $data['newStatus'] ?? null;
    assert_valid_status($newStatus);
    assert_max_length($data['note'] ?? null, 'หมายเหตุ', 1000);
    $asset = load_asset_row($data['rowIndex'] ?? null, $data['inventoryId'] ?? '');
    require_dorm_access($session, $asset['dormitory']);

    $previous = $asset['status'];
    $changes = ['status' => $newStatus];
    if ($newStatus !== BORROWED_STATUS) $changes = borrow_state_values([], $newStatus);
    if (!empty($data['note'])) $changes['note'] = $asset['note'] . ' | ' . str($data['note']);
    update_row('assets', $asset['id'], $changes);

    log_history($data['inventoryId'], $data['itemName'] ?? '', 'เปลี่ยนสถานะ', $previous, $newStatus, $session['displayName'], $data['note'] ?? '');
    return ['success' => true, 'message' => 'อัปเดตสถานะเรียบร้อย'];
}

function api_update_asset(array $data)
{
    $session = require_auth($data['token'] ?? '');
    if (array_key_exists('category', $data)) assert_valid_category($data['category']);
    if (array_key_exists('quantity', $data)) assert_valid_number($data['quantity'], 'จำนวน', 0);
    if (array_key_exists('price', $data)) assert_valid_number($data['price'], 'ราคา', 0);
    assert_asset_text_limits($data);

    $asset = load_asset_row($data['rowIndex'] ?? null, $data['inventoryId'] ?? '');
    require_dorm_access($session, $asset['dormitory']);
    if (array_key_exists('dormitory', $data)) $data['dormitory'] = resolve_dormitory_for_write($data, $session, $asset['dormitory']);

    if (array_key_exists('quantity', $data)) {
        $borrowed = sum_borrowed_quantity(read_borrow_ledger($asset));
        if (parse_whole_quantity($data['quantity'], 0) < $borrowed) {
            throw new ApiError('จำนวนใหม่ต้องไม่น้อยกว่าจำนวนที่ถูกยืมอยู่ (' . $borrowed . ')');
        }
    }

    $changes = [];
    foreach (EDITABLE_FIELDS as $f) {
        if (array_key_exists($f, $data) && $data[$f] !== null) {
            $changes[$f] = in_array($f, NUMERIC_FIELDS, true) ? num_str(assert_valid_number($data[$f], $f)) : str($data[$f]);
        }
    }
    $t = (string)round(microtime(true) * 1000);
    foreach (FILE_FIELDS as $field => $prefix) {
        if (!empty($data[$field])) {
            $url = upload_file($data[$field], $prefix . $t);
            if ($url !== '') $changes[$field] = $url;
        }
    }
    update_row('assets', $asset['id'], $changes);

    log_history($data['inventoryId'], $data['itemName'] ?? '', 'แก้ไขข้อมูล', '', '', $session['displayName'], 'แก้ไขข้อมูลครุภัณฑ์');
    return ['success' => true, 'message' => 'แก้ไขข้อมูลเรียบร้อย'];
}

function api_delete_asset(array $data)
{
    $session = require_admin($data['token'] ?? '');
    $asset = load_asset_row($data['rowIndex'] ?? null, $data['inventoryId'] ?? '');
    update_row('assets', $asset['id'], ['isDeleted' => 'TRUE']);
    log_history($data['inventoryId'], $data['itemName'] ?? '', 'ลบรายการ (soft-delete)', '', '', $session['displayName'], $data['note'] ?? '');
    return ['success' => true, 'message' => 'ลบรายการเรียบร้อย'];
}

// ========== BORROW / RETURN ==========
function read_borrow_ledger(array $asset): array
{
    $ledger = [];
    if (!empty($asset['borrowLedger'])) {
        $parsed = json_decode((string)$asset['borrowLedger'], true);
        if (is_array($parsed) && array_is_list_compat($parsed)) $ledger = $parsed;
    }
    $out = [];
    foreach ($ledger as $e) {
        $e = is_array($e) ? $e : [];
        $entry = [
            'id' => str($e['id'] ?? ''),
            'borrowerName' => str($e['borrowerName'] ?? ''),
            'quantity' => parse_whole_quantity($e['quantity'] ?? 0, 0),
            'borrowDate' => str($e['borrowDate'] ?? ''),
            'dueDate' => str($e['dueDate'] ?? ''),
            'note' => str($e['note'] ?? ''),
        ];
        if ($entry['quantity'] > 0) $out[] = $entry;
    }
    if (!$out && ($asset['status'] ?? '') === BORROWED_STATUS) {
        $total = parse_whole_quantity($asset['quantity'] ?? '', 1) ?: 1;
        $borrowed = parse_whole_quantity($asset['borrowedQuantity'] ?? '', $total) ?: $total;
        $out[] = [
            'id' => 'legacy',
            'borrowerName' => str($asset['currentBorrower'] ?? '') ?: 'ไม่ระบุผู้ยืม',
            'quantity' => min($borrowed, $total),
            'borrowDate' => str($asset['borrowDate'] ?? ''),
            'dueDate' => str($asset['dueDate'] ?? ''),
            'note' => '',
        ];
    }
    return $out;
}

function array_is_list_compat(array $a): bool
{
    return $a === [] || array_keys($a) === range(0, count($a) - 1);
}

function sum_borrowed_quantity(array $ledger): int
{
    $sum = 0;
    foreach ($ledger as $e) $sum += parse_whole_quantity($e['quantity'] ?? 0, 0);
    return $sum;
}

function borrow_state_values(array $ledger, string $finalStatus): array
{
    $names = [];
    $borrowDates = [];
    $dueDates = [];
    foreach ($ledger as $e) {
        if ($e['borrowerName'] !== '' && !in_array($e['borrowerName'], $names, true)) $names[] = $e['borrowerName'];
        if ($e['borrowDate'] !== '') $borrowDates[] = $e['borrowDate'];
        if ($e['dueDate'] !== '') $dueDates[] = $e['dueDate'];
    }
    sort($borrowDates, SORT_STRING);
    sort($dueDates, SORT_STRING);
    $borrowed = sum_borrowed_quantity($ledger);
    return [
        'status' => $finalStatus,
        'currentBorrower' => implode(', ', $names),
        'borrowDate' => $borrowDates[0] ?? '',
        'dueDate' => $dueDates[0] ?? '',
        'borrowedQuantity' => $borrowed ? (string)$borrowed : '',
        'borrowLedger' => $ledger ? json_encode(array_values($ledger), JSON_UNESCAPED_UNICODE) : '',
    ];
}

function api_borrow_asset(array $data)
{
    $session = require_auth($data['token'] ?? '');
    assert_max_length($data['borrowerName'] ?? null, 'ชื่อผู้ยืม', 300);
    assert_max_length($data['note'] ?? null, 'หมายเหตุ', 1000);

    return with_lock('rdf_borrow', function () use ($data, $session) {
        $asset = load_asset_row($data['rowIndex'] ?? null, $data['inventoryId'] ?? '');
        require_dorm_access($session, $asset['dormitory']);
        $previous = $asset['status'];
        if (in_array($previous, ['จำหน่ายแล้ว', 'สูญหาย', 'ชำรุด', 'ส่งซ่อม'], true)) {
            throw new ApiError('ครุภัณฑ์นี้ไม่สามารถยืมได้ในสถานะปัจจุบัน (' . $previous . ')');
        }
        $total = parse_whole_quantity($asset['quantity'], 1) ?: 1;
        $ledger = read_borrow_ledger($asset);
        $available = max($total - sum_borrowed_quantity($ledger), 0);
        if ($available <= 0) throw new ApiError('ครุภัณฑ์นี้ถูกยืมครบจำนวนแล้ว');
        $req = parse_whole_quantity($data['borrowQuantity'] ?? '', 1);
        if ($req <= 0) throw new ApiError('จำนวนที่ยืมต้องมากกว่า 0');
        if ($req > $available) throw new ApiError('จำนวนที่ยืมมากกว่าจำนวนคงเหลือ (' . $available . ')');

        $ledger[] = [
            'id' => round(microtime(true) * 1000) . '_' . random_int(0, 99999),
            'borrowerName' => str($data['borrowerName'] ?? ''),
            'quantity' => $req,
            'borrowDate' => now_str('Y-m-d'),
            'dueDate' => str($data['dueDate'] ?? ''),
            'note' => str($data['note'] ?? ''),
        ];
        update_row('assets', $asset['id'], borrow_state_values($ledger, BORROWED_STATUS));

        $note = 'ผู้ยืม: ' . str($data['borrowerName'] ?? '') . ' | จำนวน: ' . $req . (!empty($data['note']) ? ' | ' . str($data['note']) : '');
        log_history($data['inventoryId'], $data['itemName'] ?? '', 'ยืม', $previous, BORROWED_STATUS, $session['displayName'], $note, $req);
        return ['success' => true, 'message' => 'บันทึกการยืม ' . $req . ' รายการเรียบร้อย'];
    });
}

function api_return_asset(array $data)
{
    $session = require_auth($data['token'] ?? '');
    $returnStatus = str($data['returnStatus'] ?? '') ?: 'ใช้งานได้';
    assert_valid_status($returnStatus);
    assert_max_length($data['note'] ?? null, 'หมายเหตุ', 1000);

    return with_lock('rdf_borrow', function () use ($data, $session, $returnStatus) {
        $asset = load_asset_row($data['rowIndex'] ?? null, $data['inventoryId'] ?? '');
        require_dorm_access($session, $asset['dormitory']);
        $previous = $asset['status'];
        if ($previous !== BORROWED_STATUS) throw new ApiError('ครุภัณฑ์นี้ไม่ได้อยู่ในสถานะถูกยืมอยู่');

        $ledger = read_borrow_ledger($asset);
        $borrowed = sum_borrowed_quantity($ledger);
        if ($borrowed <= 0) throw new ApiError('ไม่พบจำนวนที่กำลังถูกยืม');
        $qty = parse_whole_quantity($data['returnQuantity'] ?? '', $borrowed);
        if ($qty <= 0) throw new ApiError('จำนวนที่คืนต้องมากกว่า 0');
        if ($qty > $borrowed) throw new ApiError('จำนวนที่คืนมากกว่าจำนวนที่ถูกยืมอยู่ (' . $borrowed . ')');

        $remaining = $qty;
        $loanId = str($data['borrowLoanId'] ?? '');
        $next = [];
        foreach ($ledger as $e) {
            $apply = $loanId === '' || $loanId === 'all' || $e['id'] === $loanId;
            if (!$apply || $remaining <= 0) { $next[] = $e; continue; }
            $take = min($e['quantity'], $remaining);
            $e['quantity'] -= $take;
            $remaining -= $take;
            if ($e['quantity'] > 0) $next[] = $e;
        }
        if ($remaining > 0) throw new ApiError('จำนวนที่คืนมากกว่ารายการยืมที่เลือก');

        $final = $next ? BORROWED_STATUS : $returnStatus;
        update_row('assets', $asset['id'], borrow_state_values($next, $final));
        $note = 'จำนวน: ' . $qty . (!empty($data['note']) ? ' | ' . str($data['note']) : '');
        log_history($data['inventoryId'], $data['itemName'] ?? '', 'คืน', $previous, $final, $session['displayName'], $note, $qty);
        return ['success' => true, 'message' => 'บันทึกการคืน ' . $qty . ' รายการเรียบร้อย'];
    });
}

// ========== OVERDUE REMINDERS ==========
function admin_emails(): array
{
    return q("SELECT `email` FROM `staff` WHERE `status` = 'active' AND `role` = 'admin' AND `email` <> ''")->fetchAll(PDO::FETCH_COLUMN);
}

function check_overdue_and_notify(): array
{
    $today = now_str('Y-m-d');
    $overdue = array_values(array_filter(get_assets_raw(), function ($a) use ($today) {
        return $a['status'] === BORROWED_STATUS && $a['dueDate'] !== '' && strcmp($a['dueDate'], $today) < 0;
    }));
    if (!$overdue) return ['success' => true, 'message' => 'ไม่มีรายการเกินกำหนดคืนในขณะนี้', 'count' => 0];

    $recipients = admin_emails();
    if (!$recipients) {
        return ['success' => true, 'message' => 'พบ ' . count($overdue) . ' รายการเกินกำหนด แต่ไม่มีอีเมล admin ให้ส่งแจ้งเตือน (ผูกอีเมลที่ "แก้ไขข้อมูลส่วนตัว" ก่อน)', 'count' => count($overdue)];
    }
    $lines = array_map(function ($a) {
        return '- ' . $a['itemName'] . ' (' . $a['inventoryId'] . ') | ผู้ยืม: ' . ($a['currentBorrower'] ?: '-') . ' | กำหนดคืน: ' . $a['dueDate'];
    }, $overdue);
    $body = 'มีครุภัณฑ์เกินกำหนดคืน ' . count($overdue) . " รายการ:\n\n" . implode("\n", $lines) . "\n\nตรวจสอบเพิ่มเติมได้ที่: " . app_url();
    if (!send_mail($recipients, '[RDF Asset] แจ้งเตือนครุภัณฑ์เกินกำหนดคืน ' . count($overdue) . ' รายการ', $body)) {
        throw new ApiError('ส่งอีเมลไม่สำเร็จ ตรวจสอบการตั้งค่าอีเมลของเซิร์ฟเวอร์');
    }
    return ['success' => true, 'message' => 'ส่งอีเมลแจ้งเตือนแล้ว (' . count($overdue) . ' รายการ ถึง ' . count($recipients) . ' คน)', 'count' => count($overdue)];
}

function api_check_overdue_and_notify(array $data)
{
    require_admin($data['token'] ?? '');
    return check_overdue_and_notify();
}
