<?php
date_default_timezone_set('Asia/Jakarta');
session_start();

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../auth/csrf.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../assets/design/ui/icon.php';

ems_require_division_access(['Disciplinary Committee'], '/dashboard/index.php');
if (!ems_current_user_can_manage_disciplinary_medical_reductions()) {
    $_SESSION['flash_errors'][] = 'Pengaturan nilai sanksi hanya dapat diakses Manager Disciplinary Committee.';
    header('Location: /dashboard/index.php');
    exit;
}

$pageTitle = 'Nilai Otomatis Rekam Medis';
$messages = $_SESSION['flash_messages'] ?? [];
$errors = $_SESSION['flash_errors'] ?? [];
unset($_SESSION['flash_messages'], $_SESSION['flash_errors']);
$options = ems_disciplinary_point_reduction_options($pdo);
$settings = [];
$auditRows = [];

try {
    $stmt = $pdo->query("SELECT s.reduction_type, s.reduction_points, s.updated_at,
            COALESCE(u.full_name, IF(s.updated_by IS NULL, 'Nilai awal sistem', 'Akun dihapus')) AS updated_by_name
        FROM disciplinary_medical_reduction_settings s
        LEFT JOIN user_rh u ON u.id = s.updated_by");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $settings[(string) $row['reduction_type']] = $row;
    }

    $auditStmt = $pdo->query("SELECT a.reduction_type, a.old_points, a.new_points, a.changed_at,
            COALESCE(u.full_name, 'Akun dihapus') AS changed_by_name
        FROM disciplinary_medical_reduction_settings_audit a
        LEFT JOIN user_rh u ON u.id = a.changed_by
        ORDER BY a.changed_at DESC, a.id DESC
        LIMIT 100");
    $auditRows = $auditStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $error) {
    $errors[] = 'Gagal memuat pengaturan. Pastikan migrasi 109 sudah diterapkan.';
}

include __DIR__ . '/../partials/header.php';
include __DIR__ . '/../partials/sidebar.php';
?>
<section class="content">
    <div class="page page-shell-md">
        <div class="page-header mb-4">
            <div>
                <h1 class="page-title"><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></h1>
                <p class="page-subtitle">Atur pengurangan poin otomatis dari peran pada rekam medis. Setiap perubahan tercatat beserta nama pengubah.</p>
            </div>
        </div>

        <?php foreach ($messages as $message): ?><div class="alert alert-success mb-3"><?= htmlspecialchars((string) $message, ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>
        <?php foreach ($errors as $error): ?><div class="alert alert-error mb-3"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>

        <div class="card mb-4">
            <div class="card-header">Nilai Pengurangan Aktif</div>
            <div class="card-body">
                <?php if (count($settings) !== count($options)): ?>
                    <div class="alert alert-warning mb-3">Data pengaturan belum lengkap. Periksa migrasi 109 sebelum menyimpan.</div>
                <?php endif; ?>
                <form method="POST" action="disciplinary_medical_reduction_settings_action.php" class="form">
                    <?= csrfField() ?>
                    <div class="table-wrapper">
                        <table class="table-custom">
                            <thead><tr><th>Kegiatan / Peran</th><th>Pengurangan</th><th>Terakhir diubah</th></tr></thead>
                            <tbody>
                                <?php foreach ($options as $type => $option): $row = $settings[$type] ?? []; ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars((string) $option['label'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                        <td>
                                            <label class="sr-only" for="points_<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">Pengurangan <?= htmlspecialchars((string) $option['label'], ENT_QUOTES, 'UTF-8') ?></label>
                                            <div class="flex items-center gap-2">
                                                <span aria-hidden="true">−</span>
                                                <input class="form-input" style="max-width:120px" type="number" min="0" max="100" step="1"
                                                    id="points_<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>"
                                                    name="points[<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>]"
                                                    value="<?= (int) ($row['reduction_points'] ?? $option['points']) ?>" required>
                                                <span>poin</span>
                                            </div>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars((string) ($row['updated_by_name'] ?? 'Nilai awal sistem'), ENT_QUOTES, 'UTF-8') ?>
                                            <?php if (!empty($row['updated_at'])): ?><div class="meta-text-xs"><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string) $row['updated_at'])), ENT_QUOTES, 'UTF-8') ?> WIB</div><?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="modal-actions justify-end mt-4">
                        <button type="submit" class="btn-primary" <?= count($settings) !== count($options) ? 'disabled' : '' ?>><?= ems_icon('check', 'h-4 w-4') ?> Simpan Nilai</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header">Riwayat Perubahan Nilai</div>
            <div class="table-wrapper">
                <table class="table-custom">
                    <thead><tr><th>Waktu</th><th>Kegiatan / Peran</th><th>Perubahan</th><th>Diubah oleh</th></tr></thead>
                    <tbody>
                        <?php foreach ($auditRows as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string) $row['changed_at'])), ENT_QUOTES, 'UTF-8') ?> WIB</td>
                                <td><?= htmlspecialchars(ems_disciplinary_point_reduction_label((string) $row['reduction_type']), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>−<?= (int) $row['old_points'] ?> → −<?= (int) $row['new_points'] ?> poin</td>
                                <td><?= htmlspecialchars((string) $row['changed_by_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($auditRows === []): ?><div class="muted-placeholder p-4">Belum ada perubahan nilai.</div><?php endif; ?>
            </div>
        </div>
    </div>
</section>
<?php include __DIR__ . '/../partials/footer.php'; ?>
