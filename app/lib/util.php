<?php
declare(strict_types=1);

// A user-facing error: its message is returned to the frontend as
// {success:false, message} exactly like `throw new Error(...)` in code.gs.
class ApiError extends RuntimeException {}

const ASSET_HEADERS = [
    'timestamp', 'purchaseDate', 'inventoryId', 'itemName', 'category', 'quantity',
    'unit', 'price', 'sourceOfMoney', 'location', 'buyerName', 'installer',
    'status', 'note', 'image', 'image2', 'receipt', 'receipt2', 'receipt3', 'receipt4', 'qrcode',
    'currentBorrower', 'borrowDate', 'dueDate', 'isDeleted',
    'description', 'borrowedQuantity', 'borrowLedger', 'dormitory',
];
const HISTORY_HEADERS = ['timestamp', 'inventoryId', 'itemName', 'actionType', 'previousStatus', 'newStatus', 'actionBy', 'actionNote', 'quantity'];
const STAFF_HEADERS = ['username', 'password', 'displayName', 'email', 'role', 'status', 'createdAt', 'allowedDorms', 'defaultDorm'];
const ERROR_LOG_HEADERS = ['timestamp', 'source', 'context', 'message', 'username', 'detail'];
const FUNDING_SOURCE_HEADERS = ['name', 'status', 'createdAt'];
const LOCATION_OPTION_HEADERS = ['name', 'dormitory', 'status', 'createdAt'];
const LOGIN_HISTORY_HEADERS = ['timestamp', 'username', 'displayName', 'role', 'result', 'detail'];

// sheet-name key => [table, headers]
const DATA_TABLES = [
    'assets' => ['assets', ASSET_HEADERS],
    'history' => ['history', HISTORY_HEADERS],
    'staff' => ['staff', STAFF_HEADERS],
    'errorLog' => ['error_log', ERROR_LOG_HEADERS],
    'fundingSources' => ['funding_sources', FUNDING_SOURCE_HEADERS],
    'locationOptions' => ['location_options', LOCATION_OPTION_HEADERS],
    'loginHistory' => ['login_history', LOGIN_HISTORY_HEADERS],
];

const BORROWED_STATUS = 'ถูกยืมอยู่';
const VALID_STATUSES = ['ใช้งานได้', 'ชำรุด', 'ส่งซ่อม', 'จำหน่ายแล้ว', 'สูญหาย', BORROWED_STATUS];
const VALID_CATEGORIES = ['electrical', 'furniture', 'it', 'cleaning', 'sports', 'kitchen', 'others'];
const DORMITORIES = ['Maesariang Boribhatsuksa', 'Maesariang Vocational'];

function now_str(string $format = 'Y-m-d H:i:s'): string
{
    return date($format);
}

// JS-style String(value) for payload values (null/undefined -> '').
function str($value): string
{
    if ($value === null) return '';
    if (is_bool($value)) return $value ? 'true' : 'false';
    if (is_array($value)) return implode(',', array_map('str', $value));
    return (string)$value;
}

// Number -> text the way JS's String(Number(x)) prints it (5, 1500, 12.5).
function num_str($n): string
{
    $f = (float)$n;
    if (floor($f) == $f && abs($f) < 1e15) return (string)(int)$f;
    return rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
}

// parseInt(value, 10) with code.gs's parseWholeQuantity fallback rules.
function parse_whole_quantity($value, int $fallback = 0): int
{
    $s = ltrim(str($value));
    if (!preg_match('/^[+-]?\d+/', $s, $m)) return $fallback;
    $n = (int)$m[0];
    return $n < 0 ? $fallback : $n;
}

function assert_max_length($value, string $label, int $max): void
{
    if ($value !== null && mb_strlen(str($value)) > $max) {
        throw new ApiError($label . 'ยาวเกินไป (ไม่เกิน ' . $max . ' ตัวอักษร)');
    }
}

function assert_valid_category($category): void
{
    if (!in_array($category, VALID_CATEGORIES, true)) throw new ApiError('หมวดหมู่ไม่ถูกต้อง');
}

function assert_valid_status($status): void
{
    if (!in_array($status, VALID_STATUSES, true)) throw new ApiError('สถานะไม่ถูกต้อง');
}

function assert_valid_number($value, string $label, ?float $min = null): float
{
    $s = trim(str($value));
    if ($s === '') $n = 0.0; // Number('') === 0 in JS
    elseif (!is_numeric($s)) throw new ApiError($label . 'ต้องเป็นตัวเลข');
    else $n = (float)$s;
    if (!is_finite($n)) throw new ApiError($label . 'ต้องเป็นตัวเลข');
    if ($min !== null && $n < $min) throw new ApiError($label . 'ต้องไม่น้อยกว่า ' . num_str($min));
    return $n;
}

function assert_valid_dormitory($dormitory, bool $allowBlank): string
{
    $value = trim(str($dormitory));
    if ($value === '' && $allowBlank) return '';
    if (!in_array($value, DORMITORIES, true)) throw new ApiError('หอพักไม่ถูกต้อง');
    return $value;
}

function is_valid_email(string $email): bool
{
    return (bool)preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $email);
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function generate_random_password(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < 12; $i++) $out .= $chars[random_int(0, strlen($chars) - 1)];
    return $out;
}

function validate_password_policy(string $password): ?string
{
    if (mb_strlen($password) < 10) return 'รหัสผ่านต้องมีอย่างน้อย 10 ตัวอักษร';
    if (!preg_match('/[a-z]/', $password)) return 'รหัสผ่านต้องมีตัวพิมพ์เล็ก (a–z) อย่างน้อย 1 ตัว';
    if (!preg_match('/[A-Z]/', $password)) return 'รหัสผ่านต้องมีตัวพิมพ์ใหญ่ (A–Z) อย่างน้อย 1 ตัว';
    if (!preg_match('/[0-9]/', $password)) return 'รหัสผ่านต้องมีตัวเลข (0–9) อย่างน้อย 1 ตัว';
    if (!preg_match('/[^A-Za-z0-9]/', $password)) return 'รหัสผ่านต้องมีอักขระพิเศษ (เช่น ! @ # $ %) อย่างน้อย 1 ตัว';
    return null;
}

function http_get_json(string $url, int $timeout = 15): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    if (!is_string($body)) return null;
    $json = json_decode($body, true);
    return is_array($json) ? $json : null;
}
