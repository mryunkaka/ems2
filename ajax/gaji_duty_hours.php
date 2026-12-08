<?php
date_default_timezone_set('Asia/Jakarta');
session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../auth/position_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/date_range.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/duty_hours_api.php';

ems_require_not_trainee_json('Gaji');
$user = $_SESSION['user_rh'] ?? [];
$userRole = strtolower(trim((string)($user['role'] ?? '')));
$unit = ems_effective_unit($pdo, $user);
$canViewAllUnits = ems_user_can_view_all_units($pdo, $user);
$isMedical = ems_normalize_division($user['division'] ?? '') === 'Medis'
    && ems_is_medical_position($user['position'] ?? '');
if (!$canViewAllUnits && $unit === 'alta' && $isMedical) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
    exit;
}

$hasUnitCode = ems_column_exists($pdo, 'salary', 'unit_code');
$params = [];
$sql = 'SELECT DISTINCT medic_user_id FROM salary WHERE medic_user_id IS NOT NULL';
if ($userRole === 'staff') {
    $sql .= ' AND medic_user_id = :user_id';
    $params[':user_id'] = (int)($user['id'] ?? 0);
    if ($hasUnitCode) {
        $sql .= ' AND unit_code = :unit_code';
        $params[':unit_code'] = $unit;
    }
} else {
    $sql .= ' AND period_end BETWEEN :start AND :end';
    $params[':start'] = $rangeStart;
    $params[':end'] = $rangeEnd;
    if ($hasUnitCode) {
        $sql .= ' AND unit_code = :unit_code';
        $params[':unit_code'] = $unit;
    }
}
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$allowedIds = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
session_write_close();

try {
    $report = ems_duty_hours_request(
        $pdo,
        'custom_range',
        (new DateTimeImmutable($rangeStart))->format('Y-m-d'),
        (new DateTimeImmutable($rangeEnd))->format('Y-m-d')
    );
    $totals = [];
    foreach ($report['rows'] as $row) {
        $id = (int)($row['registered_staff']['id'] ?? 0);
        if ($id <= 0 || !isset($allowedIds[$id])) continue;
        $totals[$id] = ($totals[$id] ?? 0) + (int)($row['total_seconds'] ?? 0);
    }
    $formatted = [];
    foreach (array_keys($allowedIds) as $id) {
        $seconds = (int)($totals[$id] ?? 0);
        $formatted[$id] = sprintf('%d jam %02d menit', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
    echo json_encode(['success' => true, 'duty_hours' => $formatted], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (function_exists('emsAppendLog')) emsAppendLog('app_runtime.log', 'Gagal memuat jam duty AJAX gaji: ' . $e->getMessage());
    http_response_code(502);
    echo json_encode(['success' => false, 'message' => 'Jam duty sementara tidak tersedia.'], JSON_UNESCAPED_UNICODE);
}
