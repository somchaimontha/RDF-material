<?php
// JSON API dispatcher — same contract as the old Apps Script doGet/doPost:
//   GET  api/?fn=name&param=...         (reads)
//   POST api/  body {"fn":..., "payload":{...}} (writes; any content type)
// Response: {"success":true,"data":...} or {"success":false,"message":...}
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

const API_FUNCTIONS = [
    'getAssets' => 'api_get_assets',
    'getAssetById' => 'api_get_asset_by_id',
    'getSystemSettings' => 'api_get_system_settings',
    'login' => 'api_login',
    'loginWithGoogle' => 'api_login_with_google',
    'logout' => 'api_logout',
    'changePassword' => 'api_change_password',
    'getOwnProfile' => 'api_get_own_profile',
    'updateOwnProfile' => 'api_update_own_profile',
    'addAsset' => 'api_add_asset',
    'updateAsset' => 'api_update_asset',
    'updateAssetStatus' => 'api_update_asset_status',
    'deleteAsset' => 'api_delete_asset',
    'borrowAsset' => 'api_borrow_asset',
    'returnAsset' => 'api_return_asset',
    'setup' => 'api_setup',
    'regenerateAllQrCodes' => 'api_regenerate_all_qr_codes',
    'fixDuplicateInventoryIds' => 'api_fix_duplicate_inventory_ids',
    'createStaffAccount' => 'api_create_staff_account',
    'listStaffAccounts' => 'api_list_staff_accounts',
    'setStaffStatus' => 'api_set_staff_status',
    'setStaffAccess' => 'api_set_staff_access',
    'getFundingSources' => 'api_get_funding_sources',
    'addFundingSource' => 'api_add_funding_source',
    'setFundingSourceStatus' => 'api_set_funding_source_status',
    'getLocationOptions' => 'api_get_location_options',
    'addLocationOption' => 'api_add_location_option',
    'setLocationOptionStatus' => 'api_set_location_option_status',
    'saveSystemSettings' => 'api_save_system_settings',
    'logClientError' => 'api_log_client_error',
    'getErrorLog' => 'api_get_error_log',
    'getFullHistory' => 'api_get_full_history',
    'getLoginHistory' => 'api_get_login_history',
    'addBulkAssets' => 'api_add_bulk_assets',
    'checkOverdueAndNotify' => 'api_check_overdue_and_notify',
];

function handle_api_request(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $fnName = null;
    $payload = [];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($body)) {
            $fnName = isset($body['fn']) ? (string)$body['fn'] : null;
            $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        }
    } else {
        $fnName = isset($_GET['fn']) ? (string)$_GET['fn'] : null;
        $payload = $_GET;
    }

    try {
        if ($fnName === null || !isset(API_FUNCTIONS[$fnName])) {
            throw new ApiError('ไม่พบคำสั่งนี้: ' . ($fnName ?? 'undefined'));
        }
        $output = ['success' => true, 'data' => call_user_func(API_FUNCTIONS[$fnName], $payload)];
    } catch (ApiError $e) {
        $output = ['success' => false, 'message' => $e->getMessage()];
        if (is_file(CONFIG_FILE)) log_error('server', $fnName ?? '(unknown)', $e->getMessage(), $payload);
    } catch (Throwable $e) {
        // Unexpected (DB down, bug): log the real cause, show a generic message.
        error_log('[rdf-api] ' . $fnName . ': ' . $e);
        $output = ['success' => false, 'message' => 'เกิดข้อผิดพลาดในเซิร์ฟเวอร์ ลองใหม่อีกครั้ง'];
        if (is_file(CONFIG_FILE)) log_error('server', $fnName ?? '(unknown)', get_class($e) . ': ' . $e->getMessage(), $payload);
    }
    echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
