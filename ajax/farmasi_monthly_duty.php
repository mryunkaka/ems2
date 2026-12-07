<?php
date_default_timezone_set('Asia/Jakarta');
session_start();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/duty_hours_api.php';

$userId = (int) ($_SESSION['user_rh']['id'] ?? 0);
if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sesi login berakhir.']);
    exit;
}

// Lepaskan session lock sebelum menunggu API eksternal agar request lain dari
// tab yang sama tetap dapat diproses.
session_write_close();

try {
    $monthStart = new DateTimeImmutable('first day of this month');
    $monthEnd = new DateTimeImmutable('last day of this month');
    $report = ems_duty_hours_request(
        $pdo,
        'custom_range',
        $monthStart->format('Y-m-d'),
        $monthEnd->format('Y-m-d')
    );

    $label = '0j 0m';
    foreach ($report['rows'] as $row) {
        if ((int) ($row['registered_staff']['id'] ?? 0) === $userId) {
            $seconds = (int) ($row['total_seconds'] ?? 0);
            $label = (string) ($row['formatted_duty_time'] ?? (floor($seconds / 3600) . 'j ' . floor(($seconds % 3600) / 60) . 'm'));
            break;
        }
    }

    echo json_encode(['success' => true, 'label' => $label], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (function_exists('emsAppendLog')) {
        emsAppendLog('app_runtime.log', 'Gagal memuat jam duty farmasi untuk user ' . $userId . ': ' . $e->getMessage());
    }
    http_response_code(502);
    echo json_encode(['success' => false, 'message' => 'Data jam duty sementara tidak tersedia.'], JSON_UNESCAPED_UNICODE);
}
