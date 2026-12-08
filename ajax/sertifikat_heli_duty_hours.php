<?php
date_default_timezone_set('Asia/Jakarta');
session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/duty_hours_api.php';

ems_require_division_access(['General Affair']);
require_not_on_cuti('/dashboard/pengajuan_cuti_resign.php');

$stmt = $pdo->query("SELECT id, citizen_id, sertifikat_heli_valid_from, sertifikat_heli_valid_until
    FROM user_rh
    WHERE TRIM(COALESCE(sertifikat_heli, '')) <> ''
      AND NOT (COALESCE(is_active, 0) = 0 AND (resigned_at IS NOT NULL OR TRIM(COALESCE(resign_reason, '')) <> ''))");
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);
$ranges = [];
foreach ($users as $user) {
    $from = (string)($user['sertifikat_heli_valid_from'] ?? '');
    $until = (string)($user['sertifikat_heli_valid_until'] ?? '');
    if (!ems_duty_hours_date($from) || !ems_duty_hours_date($until) || $from > $until) continue;
    $ranges[$from . '|' . $until] = [$from, $until];
}
session_write_close();

if ($ranges === []) {
    echo json_encode(['success' => true, 'duty_hours' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    if (!ems_external_api_is_enabled('medical_center', $pdo)) {
        throw new RuntimeException('Integrasi Medical Center dinonaktifkan.');
    }
    $homepage = ems_duty_hours_check_homepage();
    if (empty($homepage['available'])) {
        throw new RuntimeException('Medical Center tidak tersedia.');
    }

    $hoursByPeriod = [];
    foreach ($ranges as $periodKey => [$from, $until]) {
        $report = ems_duty_hours_request($pdo, 'custom_range', $from, $until);
        $hoursByPeriod[$periodKey] = [];
        foreach ($report['rows'] ?? [] as $row) {
            $citizenId = strtoupper(trim((string)($row['registered_staff']['citizen_id'] ?? '')));
            if ($citizenId !== '') {
                $hoursByPeriod[$periodKey][$citizenId] = (int)($row['total_seconds'] ?? 0);
            }
        }
    }

    $result = [];
    foreach ($users as $user) {
        $from = (string)($user['sertifikat_heli_valid_from'] ?? '');
        $until = (string)($user['sertifikat_heli_valid_until'] ?? '');
        if (!ems_duty_hours_date($from) || !ems_duty_hours_date($until) || $from > $until) continue;
        $periodKey = $from . '|' . $until;
        $citizenId = strtoupper(trim((string)($user['citizen_id'] ?? '')));
        if ($citizenId !== '' && isset($hoursByPeriod[$periodKey][$citizenId])) {
            $result[(int)$user['id']] = $hoursByPeriod[$periodKey][$citizenId];
        }
    }
    echo json_encode(['success' => true, 'duty_hours' => $result], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (function_exists('emsAppendLog')) emsAppendLog('app_runtime.log', 'Gagal memuat jam duty AJAX sertifikat heli: ' . $e->getMessage());
    http_response_code(502);
    echo json_encode(['success' => false, 'message' => 'Jam duty sementara tidak tersedia.'], JSON_UNESCAPED_UNICODE);
}
