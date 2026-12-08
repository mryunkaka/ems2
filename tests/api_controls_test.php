<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/api_controls.php';

$pdo = new PDO('sqlite::memory:');
ems_api_controls_ensure_table($pdo);
if (!ems_external_api_is_enabled('medical_center', $pdo)) {
    throw new RuntimeException('External APIs should remain enabled by default.');
}

$pdo->exec("UPDATE system_api_controls SET is_enabled = 0 WHERE control_key = 'medical_center'");
$secondConnection = new PDO('sqlite::memory:');
ems_api_controls_ensure_table($secondConnection);
$secondConnection->exec("UPDATE system_api_controls SET is_enabled = 0 WHERE control_key = 'medical_center'");
if (ems_external_api_is_enabled('medical_center', $secondConnection)) {
    throw new RuntimeException('A disabled integration must be blocked.');
}
if (!ems_external_api_is_enabled('ai_providers', $secondConnection)) {
    throw new RuntimeException('Disabling one integration must not disable another.');
}

$secondConnection->exec("UPDATE system_api_controls SET is_enabled = 0 WHERE control_key = 'all_external_apis'");
$thirdConnection = new PDO('sqlite::memory:');
ems_api_controls_ensure_table($thirdConnection);
$thirdConnection->exec("UPDATE system_api_controls SET is_enabled = 0 WHERE control_key = 'all_external_apis'");
if (ems_external_api_is_enabled('ai_providers', $thirdConnection)) {
    throw new RuntimeException('The master switch must block every managed integration.');
}
if (ems_external_api_is_enabled('unknown_service', $thirdConnection)) {
    throw new RuntimeException('Unknown services must not be treated as enabled.');
}

echo "External API controls passed.\n";
