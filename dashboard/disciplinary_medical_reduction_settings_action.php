<?php
date_default_timezone_set('Asia/Jakarta');
session_start();

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../auth/csrf.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helpers.php';

ems_require_division_access(['Disciplinary Committee'], '/dashboard/index.php');
if (!ems_current_user_can_manage_disciplinary_medical_reductions()) {
    $_SESSION['flash_errors'][] = 'Hanya Manager Disciplinary Committee yang dapat mengubah nilai ini.';
    header('Location: /dashboard/index.php');
    exit;
}

const EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL = '/dashboard/disciplinary_medical_reduction_settings.php';
$user = $_SESSION['user_rh'] ?? [];
$userId = (int) ($user['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['flash_errors'][] = 'Metode permintaan tidak valid.';
    header('Location: ' . EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL);
    exit;
}

if ($userId <= 0 || !validateCsrfToken($_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_errors'][] = 'Sesi atau token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    header('Location: ' . EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL);
    exit;
}

$defaults = ems_disciplinary_point_reduction_options();
$submitted = $_POST['points'] ?? null;
$values = [];
if (!is_array($submitted) || count($submitted) !== count($defaults)) {
    $_SESSION['flash_errors'][] = 'Daftar nilai tidak lengkap atau tidak valid.';
    header('Location: ' . EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL);
    exit;
}

foreach ($defaults as $type => $option) {
    $rawValue = $submitted[$type] ?? null;
    if (!is_scalar($rawValue) || filter_var($rawValue, FILTER_VALIDATE_INT) === false) {
        $_SESSION['flash_errors'][] = 'Semua nilai harus berupa bilangan bulat.';
        header('Location: ' . EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL);
        exit;
    }
    $points = (int) $rawValue;
    if ($points < 0 || $points > 100) {
        $_SESSION['flash_errors'][] = 'Nilai pengurangan harus berada di antara 0 dan 100 poin.';
        header('Location: ' . EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL);
        exit;
    }
    $values[$type] = $points;
}

try {
    $pdo->beginTransaction();
    $select = $pdo->prepare('SELECT reduction_points FROM disciplinary_medical_reduction_settings WHERE reduction_type = ? FOR UPDATE');
    $update = $pdo->prepare('UPDATE disciplinary_medical_reduction_settings SET reduction_points = ?, updated_by = ?, updated_at = NOW() WHERE reduction_type = ?');
    $audit = $pdo->prepare('INSERT INTO disciplinary_medical_reduction_settings_audit (reduction_type, old_points, new_points, changed_by) VALUES (?, ?, ?, ?)');
    $changed = 0;

    foreach ($values as $type => $newPoints) {
        $select->execute([$type]);
        $oldPoints = $select->fetchColumn();
        if ($oldPoints === false) {
            throw new RuntimeException('Pengaturan untuk ' . $type . ' belum tersedia. Pastikan migrasi 109 diterapkan.');
        }
        $oldPoints = (int) $oldPoints;
        if ($oldPoints === $newPoints) {
            continue;
        }

        $audit->execute([$type, $oldPoints, $newPoints, $userId]);
        $update->execute([$newPoints, $userId, $type]);
        $changed++;
    }

    $pdo->commit();
    $_SESSION['flash_messages'][] = $changed > 0
        ? 'Nilai berhasil disimpan. ' . $changed . ' perubahan tercatat atas nama ' . trim((string) ($user['full_name'] ?? $user['name'] ?? 'Manager')) . '.'
        : 'Tidak ada perubahan nilai.';
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Failed to save disciplinary medical reduction settings: ' . $error->getMessage());
    $_SESSION['flash_errors'][] = 'Nilai gagal disimpan. Periksa migrasi database atau hubungi administrator.';
}

header('Location: ' . EMS_DISCIPLINARY_REDUCTION_SETTINGS_URL);
exit;
