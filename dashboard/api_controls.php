<?php
date_default_timezone_set('Asia/Jakarta');
session_start();

require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/api_controls.php';
require_once __DIR__ . '/../auth/csrf.php';
require_once __DIR__ . '/../actions/ai_guard.php';
require_once __DIR__ . '/../assets/design/ui/icon.php';

ems_require_programmer_roxwood_access();
ems_api_controls_ensure_table($pdo);
$catalog = ems_api_control_catalog();
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken(csrfRequestToken())) {
        http_response_code(419);
        $error = 'Sesi keamanan kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } else {
        $key = trim((string)($_POST['control_key'] ?? ''));
        $enabled = (int)($_POST['is_enabled'] ?? -1);
        if (!isset($catalog[$key]) || !in_array($enabled, [0, 1], true)) {
            http_response_code(400);
            $error = 'Pilihan kontrol API tidak valid.';
        } else {
            $stmt = $pdo->prepare('UPDATE system_api_controls SET is_enabled = ?, updated_by = ? WHERE control_key = ?');
            $stmt->execute([$enabled, (int)($_SESSION['user_rh']['id'] ?? 0), $key]);
            $message = $catalog[$key]['label'] . ($enabled ? ' diaktifkan.' : ' dinonaktifkan.');
        }
    }
}

$settings = ems_api_controls_get($pdo);
$pageTitle = 'Kontrol API';
include __DIR__ . '/../partials/header.php';
include __DIR__ . '/../partials/sidebar.php';
?>

<section class="content">
    <div class="page page-shell-md">
        <h1 class="page-title">Kontrol API Eksternal</h1>
        <p class="page-subtitle">Atur koneksi keluar ke layanan pihak ketiga. Endpoint internal EMS tetap aktif.</p>

        <?php if ($message !== ''): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

        <div class="grid gap-4">
            <?php foreach ($catalog as $key => $item): ?>
                <?php
                    $configuredEnabled = (int)$settings[$key]['is_enabled'] === 1;
                    $masterEnabled = (int)$settings['all_external_apis']['is_enabled'] === 1;
                    $enabled = $key === 'all_external_apis' ? $configuredEnabled : ($masterEnabled && $configuredEnabled);
                    $masterPaused = $key !== 'all_external_apis' && !$masterEnabled && $configuredEnabled;
                ?>
                <article class="card card-section">
                    <div class="card-body flex flex-wrap items-center justify-between gap-4">
                        <div class="min-w-0 flex-1">
                            <h2 class="text-lg font-bold"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="page-subtitle mt-1"><?= htmlspecialchars($item['description'], ENT_QUOTES, 'UTF-8') ?></p>
                            <p class="mt-2 text-sm font-semibold <?= $enabled ? 'text-emerald-700' : 'text-rose-700' ?>">
                                <?= $enabled ? 'Aktif' : ($masterPaused ? 'Nonaktif — sakelar utama mati' : 'Nonaktif') ?>
                                <?php if (!empty($settings[$key]['updated_at'])): ?>
                                    <span class="font-normal text-slate-500">· diubah <?= htmlspecialchars((string)$settings[$key]['updated_at'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <form method="POST" class="shrink-0">
                            <?= csrfField() ?>
                            <input type="hidden" name="control_key" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="is_enabled" value="<?= $configuredEnabled ? '0' : '1' ?>">
                            <button type="submit" class="btn <?= $enabled ? 'btn-secondary' : 'btn-primary' ?>">
                                <?= $configuredEnabled ? 'Nonaktifkan' : 'Aktifkan' ?>
                            </button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <p class="page-subtitle mt-5">Perubahan berlaku segera untuk request baru. Request eksternal yang sedang berjalan tidak dibatalkan.</p>
    </div>
</section>

<?php include __DIR__ . '/../partials/footer.php'; ?>
