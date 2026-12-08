<?php
declare(strict_types=1);

function ems_api_control_catalog(): array
{
    return [
        'all_external_apis' => ['label' => 'Semua API eksternal', 'description' => 'Sakelar utama untuk seluruh koneksi API keluar yang dikelola halaman ini.'],
        'medical_center' => ['label' => 'Medical Center', 'description' => 'Laporan jam duty dan sinkronisasi rekam medis Medical Center.'],
        'ai_providers' => ['label' => 'Provider AI', 'description' => 'Gemini, Groq, dan endpoint OpenAI-compatible untuk fitur AI.'],
        'ocr' => ['label' => 'OCR', 'description' => 'OCR.Space dan Tesseract.js untuk pemindaian kartu identitas.'],
        'google_sheets' => ['label' => 'Google Sheets', 'description' => 'Sinkronisasi CSV transaksi melalui Google Sheets.'],
        'firebase' => ['label' => 'Firebase realtime', 'description' => 'Chat, presence, dan sinkronisasi realtime berbasis Firebase.'],
    ];
}

function ems_api_controls_ensure_table(PDO $pdo): void
{
    static $ensured = [];
    $connectionId = spl_object_id($pdo);
    if (isset($ensured[$connectionId])) return;

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_api_controls (
            control_key VARCHAR(64) NOT NULL PRIMARY KEY,
            is_enabled INTEGER NOT NULL DEFAULT 1,
            updated_by INTEGER NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_api_controls (
            control_key VARCHAR(64) NOT NULL PRIMARY KEY,
            is_enabled TINYINT(1) NOT NULL DEFAULT 1,
            updated_by INT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    $insertSql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT OR IGNORE INTO system_api_controls (control_key, is_enabled) VALUES (?, 1)'
        : 'INSERT IGNORE INTO system_api_controls (control_key, is_enabled) VALUES (?, 1)';
    $insert = $pdo->prepare($insertSql);
    foreach (array_keys(ems_api_control_catalog()) as $key) $insert->execute([$key]);
    $ensured[$connectionId] = true;
}

function ems_api_controls_get(PDO $pdo): array
{
    ems_api_controls_ensure_table($pdo);
    $rows = $pdo->query('SELECT control_key, is_enabled, updated_by, updated_at FROM system_api_controls')->fetchAll(PDO::FETCH_ASSOC);
    $settings = [];
    foreach ($rows as $row) $settings[(string)$row['control_key']] = $row;
    foreach (array_keys(ems_api_control_catalog()) as $key) {
        $settings[$key] ??= ['control_key' => $key, 'is_enabled' => 1, 'updated_by' => null, 'updated_at' => null];
        $settings[$key]['is_enabled'] = (int)$settings[$key]['is_enabled'];
    }
    return $settings;
}

function ems_external_api_is_enabled(string $service, ?PDO $connection = null): bool
{
    $catalog = ems_api_control_catalog();
    if (!isset($catalog[$service]) || $service === 'all_external_apis') return false;
    if ($connection === null) {
        global $pdo;
        $connection = $pdo ?? null;
    }
    if (!$connection instanceof PDO) return true; // Fail open when called outside a web request with a database connection.

    static $cache = [];
    $connectionId = spl_object_id($connection);
    if (!isset($cache[$connectionId])) {
        try {
            $rows = $connection->query('SELECT control_key, is_enabled FROM system_api_controls')->fetchAll(PDO::FETCH_KEY_PAIR);
            $cache[$connectionId] = ['all_external_apis' => ['is_enabled' => (int)($rows['all_external_apis'] ?? 1)]];
            foreach (['medical_center', 'ai_providers', 'ocr', 'google_sheets', 'firebase'] as $key) {
                $cache[$connectionId][$key] = ['is_enabled' => (int)($rows[$key] ?? 1)];
            }
        } catch (Throwable) {
            return true;
        }
    }
    $settings = $cache[$connectionId];
    return !empty($settings['all_external_apis']['is_enabled'])
        && !empty($settings[$service]['is_enabled']);
}
