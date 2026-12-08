<?php
date_default_timezone_set('Asia/Jakarta');
session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/date_range.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/duty_hours_api.php';

$user = $_SESSION['user_rh'] ?? [];
if (ems_is_staff_role($user['role'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
    exit;
}

$ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['medic_ids'] ?? ''))), static fn(int $id): bool => $id > 0)));
$ids = array_slice($ids, 0, 100);
if ($ids === []) {
    echo json_encode(['success' => true, 'duty_hours' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$unit = ems_effective_unit($pdo, $user);
$hasUnitCode = ems_column_exists($pdo, 'sales', 'unit_code');
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$sql = "SELECT DISTINCT medic_user_id FROM sales WHERE medic_user_id IN ({$placeholders}) AND created_at BETWEEN ? AND ?";
$params = array_merge($ids, [$rangeStart, $rangeEnd]);
if ($hasUnitCode) {
    $sql .= $unit === 'roxwood'
        ? " AND (unit_code = ? OR unit_code IS NULL)"
        : " AND unit_code = ?";
    $params[] = $unit;
}
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$allowedIds = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
$ids = array_values(array_intersect($ids, array_keys($allowedIds)));
session_write_close();

if ($ids === []) {
    echo json_encode(['success' => true, 'duty_hours' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $report = ems_duty_hours_request(
        $pdo,
        'custom_range',
        (new DateTimeImmutable($rangeStart))->format('Y-m-d'),
        (new DateTimeImmutable($rangeEnd))->format('Y-m-d')
    );
    $totals = [];
    foreach ($report['rows'] ?? [] as $row) {
        $medicId = (int)($row['registered_staff']['id'] ?? 0);
        if ($medicId <= 0 || !isset($allowedIds[$medicId])) continue;
        $totals[$medicId] = ($totals[$medicId] ?? 0) + (int)($row['total_seconds'] ?? 0);
    }

    $formatted = [];
    foreach ($ids as $medicId) {
        $seconds = (int)($totals[$medicId] ?? 0);
        $formatted[$medicId] = sprintf('%d jam %02d menit', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
    echo json_encode(['success' => true, 'duty_hours' => $formatted], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (function_exists('emsAppendLog')) emsAppendLog('app_runtime.log', 'Gagal memuat jam duty AJAX audit farmasi: ' . $e->getMessage());
    http_response_code(502);
    echo json_encode(['success' => false, 'message' => 'Jam duty sementara tidak tersedia.'], JSON_UNESCAPED_UNICODE);
}
