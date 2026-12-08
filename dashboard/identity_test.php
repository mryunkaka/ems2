<?php
session_start();

/* ===============================
   CONFIG
   =============================== */
require_once __DIR__ . '/../config/ocr_config.php';
define('UPLOAD_DIR', __DIR__ . '/../storage/identity/');
define('MAX_WIDTH', 1200);
define('TARGET_FILE_SIZE', 300 * 1024); // Target 300KB
define('MIN_QUALITY', 70); // Kualitas minimum

/* ===============================
   DB & AUTH
   =============================== */
require_once __DIR__ . '/../auth/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/api_controls.php';
require_once __DIR__ . '/../helpers/ocr_key_manager.php';
$ocrKeyManager = ems_ocr_key_manager($pdo);
$ocrKeyManager->importConfiguredKeyOnce(EMS_OCR_API_KEY);
$ocrApiEnabled = ems_external_api_is_enabled('ocr', $pdo);

/* ===============================
   FUNGSI KOMPRESI
   =============================== */
function compressImage($image, $targetPath, $targetSize, $minQuality = 70)
{
    $quality = 90;
    $step = 5;

    while ($quality >= $minQuality) {
        imagejpeg($image, $targetPath, $quality);
        $fileSize = filesize($targetPath);

        if ($fileSize <= $targetSize) {
            return ['success' => true, 'quality' => $quality, 'size' => $fileSize];
        }

        $quality -= $step;
    }

    return ['success' => false, 'quality' => $minQuality, 'size' => filesize($targetPath)];
}

/* ===============================
   FUNGSI CEK DATA SAMA
   =============================== */
function isDataSame($master, $newData)
{
    return (
        $master['first_name'] === $newData['first_name'] &&
        $master['last_name'] === $newData['last_name'] &&
        $master['dob'] === $newData['dob'] &&
        $master['sex'] === $newData['sex'] &&
        $master['nationality'] === $newData['nationality']
    );
}

/* ===============================
   FUNGSI GET NEXT VERSION
   =============================== */
function getNextVersion($citizenId, $pdo)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as total 
        FROM identity_versions 
        WHERE citizen_id = ?
    ");
    $stmt->execute([$citizenId]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return ($result['total'] ?? 0) + 1;
}

/* ===============================
   PREFLIGHT OCR API
   =============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ocr_preflight') {
    header('Content-Type: application/json; charset=utf-8');

    if (!$ocrApiEnabled) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'message' => 'Integrasi OCR sedang dinonaktifkan administrator.']);
        exit;
    }

    $cache = $_SESSION['identity_ocr_preflight'] ?? null;
    if (is_array($cache) && !empty($cache['ok']) && (int)($cache['checked_at'] ?? 0) > time() - 60) {
        echo json_encode([
            'ok' => (bool)($cache['ok'] ?? false),
            'message' => (string)($cache['message'] ?? 'Status OCR belum diketahui.'),
            'cached' => true,
        ]);
        exit;
    }

    // Gambar PNG sintetis 1x1; preflight tidak mengirim foto/data identitas.
    $probe = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5ioAAAAASUVORK5CYII=';
    $probeResult = $ocrKeyManager->withKeyFailover(static function (string $apiKey) use ($probe): array {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => EMS_OCR_API_ENDPOINT,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'base64Image' => $probe,
                'language' => 'eng',
                'OCREngine' => '2',
                'isOverlayRequired' => 'false',
            ],
            CURLOPT_HTTPHEADER => ['apikey: ' . $apiKey],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_OPTIONS => defined('CURLSSLOPT_NATIVE_CA') ? CURLSSLOPT_NATIVE_CA : 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        return [
            'success' => $curlError === '' && $httpCode === 200 && is_array($decoded) && empty($decoded['IsErroredOnProcessing']) && empty($decoded['ErrorMessage']) && empty($decoded['ErrorDetails']),
            'http_code' => $httpCode,
            'curl_error' => $curlError,
            'body' => is_string($body) ? $body : '',
        ];
    });
    $ok = !empty($probeResult['success']);
    $message = $ok
        ? 'Layanan OCR siap digunakan.'
        : ((string)($probeResult['curl_error'] ?? '') !== '' || (int)($probeResult['http_code'] ?? 0) === 0
            ? 'Layanan OCR tidak dapat dihubungi. Periksa koneksi server lalu coba lagi.'
            : 'Layanan OCR menolak permintaan atau sedang bermasalah. Foto belum dapat diproses.');

    $_SESSION['identity_ocr_preflight'] = [
        'checked_at' => time(),
        'ok' => $ok,
        'message' => $message,
    ];
    http_response_code($ok ? 200 : 503);
    echo json_encode(['ok' => $ok, 'message' => $message, 'cached' => false]);
    exit;
}

/* ===============================
   RESPONSE AJAX OCR
   =============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ocr_ajax') {

    header('Content-Type: application/json');

    if (!$ocrApiEnabled) {
        http_response_code(503);
        echo json_encode(['error' => 'Integrasi OCR sedang dinonaktifkan administrator.']);
        exit;
    }

    if (empty($_FILES['image']['tmp_name'])) {
        echo json_encode(['error' => 'File tidak ditemukan']);
        exit;
    }

    $tmp = $_FILES['image']['tmp_name'];

    if (emsUploadedFileExceedsLimit($_FILES['image'])) {
        echo json_encode([
            'error' => 'Ukuran gambar maksimal ' . emsUploadLimitLabel()
        ]);
        exit;
    }

    if (!is_uploaded_file($tmp)) {
        echo json_encode([
            'error' => 'Temporary upload file tidak valid (kamera HP diblok hosting)'
        ]);
        exit;
    }

    $mime = mime_content_type($tmp);
    $allowed = ['image/jpeg', 'image/png'];

    if (!in_array($mime, $allowed, true)) {
        echo json_encode([
            'error' => 'Format gambar tidak didukung (hanya JPG/PNG)'
        ]);
        exit;
    }

    /* ===============================
       COMPRESS IMAGE
       =============================== */
    $src = imagecreatefromstring(file_get_contents($_FILES['image']['tmp_name']));
    if (!$src) {
        echo json_encode(['error' => 'Gambar tidak valid']);
        exit;
    }

    $w = imagesx($src);
    $h = imagesy($src);

    if ($w > MAX_WIDTH) {
        $ratio = MAX_WIDTH / $w;
        $nw = MAX_WIDTH;
        $nh = (int)($h * $ratio);
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
    } else {
        $dst = $src;
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0777, true);
    }

    $tmpFile = UPLOAD_DIR . 'tmp_' . uniqid() . '.jpg';

    imageinterlace($dst, true);
    $compress = compressImage($dst, $tmpFile, TARGET_FILE_SIZE, MIN_QUALITY);

    imagedestroy($dst);

    /* ===============================
       OCR API CALL
       =============================== */
    $ocrResult = $ocrKeyManager->withKeyFailover(static function (string $apiKey) use ($tmpFile): array {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => EMS_OCR_API_ENDPOINT,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['apikey: ' . $apiKey],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_OPTIONS => defined('CURLSSLOPT_NATIVE_CA') ? CURLSSLOPT_NATIVE_CA : 0,
            CURLOPT_POSTFIELDS => [
                'language' => 'eng',
                'OCREngine' => '2',
                'scale' => 'true',
                'isTable' => 'true',
                'detectOrientation' => 'true',
                'isOverlayRequired' => 'false',
                'file' => new CURLFile($tmpFile),
            ],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 45,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        return [
            'success' => $curlError === '' && $httpCode === 200 && is_array($decoded) && isset($decoded['ParsedResults'])
                && empty($decoded['IsErroredOnProcessing']) && empty($decoded['ErrorMessage']) && empty($decoded['ErrorDetails'])
                && empty($decoded['ParsedResults'][0]['ErrorMessage']),
            'http_code' => $httpCode,
            'curl_error' => $curlError,
            'body' => is_string($body) ? $body : '',
        ];
    });

    $httpCode = (int)($ocrResult['http_code'] ?? 0);
    $json = json_decode((string)($ocrResult['body'] ?? ''), true);

    if (empty($ocrResult['success']) || !is_array($json) || !isset($json['ParsedResults'])) {
        @unlink($tmpFile);
        echo json_encode([
            'error' => (string)($ocrResult['curl_error'] ?? '') !== ''
                ? 'Koneksi ke layanan OCR gagal. Periksa jaringan atau sertifikat SSL server.'
                : 'OCR.Space menolak permintaan atau batas penggunaan API tercapai.',
            'retry_category' => $ocrResult['failure_category'] ?? null,
        ]);
        exit;
    }

    $parsed = $json['ParsedResults'][0] ?? [];

    if (isset($parsed['ErrorMessage']) && $parsed['ErrorMessage']) {
        @unlink($tmpFile);
        echo json_encode([
            'error' => $parsed['ErrorMessage'],
            'debug' => $json
        ]);
        exit;
    }

    $text = trim($parsed['ParsedText'] ?? '');

    if ($text === '') {
        @unlink($tmpFile);
        echo json_encode(['error' => 'OCR tidak menghasilkan teks']);
        exit;
    }

    if ($text === '' && !empty($parsed['TextOverlay']['Lines'])) {
        $lines = [];
        foreach ($parsed['TextOverlay']['Lines'] as $line) {
            $lineText = [];
            foreach ($line['Words'] as $word) {
                $lineText[] = $word['WordText'];
            }
            $lines[] = implode(' ', $lineText);
        }
        $text = implode("\n", $lines);
    }

    if ($text === '') {
        @unlink($tmpFile);
        echo json_encode([
            'error' => 'OCR tidak menghasilkan teks',
            'debug' => $json
        ]);
        exit;
    }

    /* ===============================
       PARSING
       =============================== */
    function extractField($text, $patterns)
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                return trim($m[1]);
            }
        }
        return '';
    }

    $textUpper = strtoupper($text);

    $data = [
        'first_name' => extractField($textUpper, [
            '/FIRST\s*NAME[:\s]+([A-Z]+)/i',
            '/FIRSTNAME[:\s]+([A-Z]+)/i',
            '/FIRST[:\s]+([A-Z]+)/i'
        ]),
        'last_name' => extractField($textUpper, [
            '/LAST\s*NAME[:\s]+([A-Z]+)/i',
            '/LASTNAME[:\s]+([A-Z]+)/i',
            '/LAST[:\s]+([A-Z]+)/i',
            '/SURNAME[:\s]+([A-Z]+)/i'
        ]),
        'dob' => extractField($text, [
            '/DOB[:\s]+([\d\-\/]+)/i',
            '/DATE\s*OF\s*BIRTH[:\s]+([\d\-\/]+)/i',
            '/BIRTH[:\s]+([\d\-\/]+)/i',
            '/(\d{4}-\d{2}-\d{2})/',
            '/(\d{2}[-\/]\d{2}[-\/]\d{4})/',
        ]),
        'sex' => extractField($textUpper, [
            '/SEX[:\s]+([MF])/i',
            '/GENDER[:\s]+([MF])/i',
            '/\b(MALE|FEMALE)\b/i'
        ]),
        'nationality' => extractField($textUpper, [
            '/NATIONALITY[:\s]+([A-Z]+)/i',
            '/CITIZEN[:\s]+([A-Z]+)/i'
        ]),
        'citizen_id' => extractField($text, [
            '/CITIZEN\s*ID[:\s]+([A-Z0-9]+)/i',
            '/ID[:\s]+([A-Z0-9]{8,18})/i',
            '/\b([A-Z]{1,3}\d{5,}[A-Z0-9]*)\b/',
            '/\b([Y]\d[A-Z0-9]{6,})\b/',
        ])
    ];

    if ($data['sex']) {
        $data['sex'] = strtoupper(substr($data['sex'], 0, 1));
        if ($data['sex'] !== 'M' && $data['sex'] !== 'F') {
            $data['sex'] = '';
        }
    }

    if ($data['dob'] && strpos($data['dob'], '/') !== false) {
        $parts = explode('/', $data['dob']);
        if (count($parts) === 3) {
            $data['dob'] = $parts[2] . '-' . $parts[1] . '-' . $parts[0];
        }
    }

    // ===============================
    // HANYA RETURN DATA, TIDAK SAVE
    // ===============================
    $data['compressed_size'] = round(filesize($tmpFile) / 1024, 2) . ' KB';
    @unlink($tmpFile);

    echo json_encode($data);
    exit;
}
/* ===============================
   SAVE BASE64 IMAGE (MANUAL INPUT)
   =============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_base64') {

    header('Content-Type: application/json');

    if (empty($_FILES['image']['tmp_name'])) {
        echo json_encode(['error' => 'File tidak ditemukan']);
        exit;
    }

    $tmp = $_FILES['image']['tmp_name'];

    if (!is_uploaded_file($tmp)) {
        echo json_encode(['error' => 'Upload file tidak valid']);
        exit;
    }

    $mime = mime_content_type($tmp);
    $allowed = ['image/jpeg', 'image/png'];

    if (!in_array($mime, $allowed, true)) {
        echo json_encode(['error' => 'Format gambar tidak didukung (hanya JPG/PNG)']);
        exit;
    }

    // Compress image
    $src = imagecreatefromstring(file_get_contents($tmp));
    if (!$src) {
        echo json_encode(['error' => 'Gambar tidak valid']);
        exit;
    }

    $w = imagesx($src);
    $h = imagesy($src);

    if ($w > MAX_WIDTH) {
        $ratio = MAX_WIDTH / $w;
        $nw = MAX_WIDTH;
        $nh = (int)($h * $ratio);
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
    } else {
        $dst = $src;
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0777, true);
    }

    $tmpFile = UPLOAD_DIR . 'tmp_manual_' . uniqid() . '.jpg';

    imageinterlace($dst, true);
    $compress = compressImage($dst, $tmpFile, TARGET_FILE_SIZE, MIN_QUALITY);

    imagedestroy($dst);

    echo json_encode([
        'success' => true,
        'temp_file' => $tmpFile,
        'compressed_size' => round(filesize($tmpFile) / 1024, 2) . ' KB'
    ]);
    exit;
}
/* ===============================
   SAVE DATA SETELAH KONFIRMASI
   =============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_identity') {

    header('Content-Type: application/json');

    // Ambil data dari POST
    $data = [
        'citizen_id' => trim($_POST['citizen_id'] ?? ''),
        'first_name' => trim($_POST['first_name'] ?? ''),
        'last_name' => trim($_POST['last_name'] ?? ''),
        'dob' => trim($_POST['dob'] ?? ''),
        'sex' => trim($_POST['sex'] ?? ''),
        'nationality' => trim($_POST['nationality'] ?? ''),
        'change_reason' => trim($_POST['change_reason'] ?? '')
    ];

    if (empty($data['citizen_id'])) {
        echo json_encode(['error' => 'Citizen ID tidak boleh kosong']);
        exit;
    }

    if (empty($_FILES['image']['tmp_name']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
        echo json_encode(['error' => 'Foto KTP belum tersedia, silakan upload atau scan ulang']);
        exit;
    }

    $mime = mime_content_type($_FILES['image']['tmp_name']);
    $allowed = ['image/jpeg', 'image/png'];

    if (!in_array($mime, $allowed, true)) {
        echo json_encode(['error' => 'Format gambar tidak didukung (hanya JPG/PNG)']);
        exit;
    }

    $src = imagecreatefromstring(file_get_contents($_FILES['image']['tmp_name']));
    if (!$src) {
        echo json_encode(['error' => 'Gambar KTP tidak valid']);
        exit;
    }

    $w = imagesx($src);
    $h = imagesy($src);

    if ($w > MAX_WIDTH) {
        $ratio = MAX_WIDTH / $w;
        $nw = MAX_WIDTH;
        $nh = (int)($h * $ratio);
        $dst = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
    } else {
        $dst = $src;
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0777, true);
    }

    $tempFileForSave = UPLOAD_DIR . 'save_' . uniqid('', true) . '.jpg';
    imageinterlace($dst, true);
    compressImage($dst, $tempFileForSave, TARGET_FILE_SIZE, MIN_QUALITY);
    imagedestroy($dst);

    if (!file_exists($tempFileForSave)) {
        echo json_encode(['error' => 'Gagal memproses gambar KTP, silakan coba lagi']);
        exit;
    }

    $pdo->beginTransaction();

    try {
        // ===============================
        // 1. Cek identity_master
        // ===============================
        $stmt = $pdo->prepare("
            SELECT id, citizen_id, first_name, last_name, dob, sex, 
                   nationality, image_path, active_version_id 
            FROM identity_master 
            WHERE citizen_id = ?
        ");
        $stmt->execute([$data['citizen_id']]);
        $master = $stmt->fetch(PDO::FETCH_ASSOC);

        // ===============================
        // 2. CEK APAKAH DATA SAMA
        // ===============================
        $dataSame = false;
        $existingImagePath = null;

        if ($master && isDataSame($master, $data)) {
            $dataSame = true;
            $existingImagePath = $master['image_path'];
        }

        // ===============================
        // 3. TENTUKAN FILE PATH
        // ===============================
        $citizenFolder = UPLOAD_DIR . $data['citizen_id'] . '/';

        if (!is_dir($citizenFolder)) {
            mkdir($citizenFolder, 0777, true);
        }

        if ($dataSame) {
            // Data sama, gunakan foto yang sudah ada
            $finalRelativePath = $existingImagePath;
            $finalPath = __DIR__ . '/../' . $existingImagePath;

            // Hapus file temporary
            @unlink($tempFileForSave);

            $identityId = $master['id'];
            $versionId = $master['active_version_id'];
        } else {
            // Data berbeda, buat versi baru
            $versionNumber = getNextVersion($data['citizen_id'], $pdo);
            $versionFilename = 'v' . $versionNumber . '.jpg';
            $finalPath = $citizenFolder . $versionFilename;
            $finalRelativePath = 'storage/identity/' . $data['citizen_id'] . '/' . $versionFilename;

            // Copy dan hapus temp
            copy($tempFileForSave, $finalPath);
            @unlink($tempFileForSave);

            // ===============================
            // 4. INSERT/UPDATE identity_master
            // ===============================
            if ($master) {
                $identityId = $master['id'];
                $stmt = $pdo->prepare("
                    UPDATE identity_master
                    SET first_name = ?,
                        last_name = ?,
                        dob = ?,
                        sex = ?,
                        nationality = ?,
                        image_path = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    $data['first_name'],
                    $data['last_name'],
                    $data['dob'],
                    $data['sex'],
                    $data['nationality'],
                    $finalRelativePath,
                    $identityId
                ]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO identity_master 
                    (citizen_id, first_name, last_name, dob, sex, nationality, image_path)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $data['citizen_id'],
                    $data['first_name'],
                    $data['last_name'],
                    $data['dob'],
                    $data['sex'],
                    $data['nationality'],
                    $finalRelativePath
                ]);
                $identityId = $pdo->lastInsertId();
            }

            // ===============================
            // 5. INSERT identity_versions
            // ===============================
            $userId = $_SESSION['user_id'] ?? null;

            // Gunakan change_reason dari input user
            if (empty($data['change_reason'])) {
                $changeReason = $master ? 'Data updated via OCR (v' . $versionNumber . ')' : 'Initial OCR scan (v1)';
            } else {
                $changeReason = $data['change_reason'];
            }

            $stmt = $pdo->prepare("
                INSERT INTO identity_versions
                (identity_id, citizen_id, first_name, last_name, dob, sex, nationality, image_path, change_reason, changed_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $identityId,
                $data['citizen_id'],
                $data['first_name'],
                $data['last_name'],
                $data['dob'],
                $data['sex'],
                $data['nationality'],
                $finalRelativePath,
                $changeReason,
                $userId
            ]);

            $versionId = $pdo->lastInsertId();

            // ===============================
            // 6. Update active_version_id
            // ===============================
            $stmt = $pdo->prepare("
                UPDATE identity_master
                SET active_version_id = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$versionId, $identityId]);
        }

        $pdo->commit();

        // ===============================
        // 7. Response
        // ===============================
        echo json_encode([
            'success' => true,
            'message' => $dataSame ? 'Data sama dengan sebelumnya' : 'Data berhasil disimpan',
            'image_path' => $finalRelativePath,
            'data_same' => $dataSame,
            'new_version' => !$dataSame,
            'identity_id' => $identityId,
            'version_id' => $versionId
        ]);
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        @unlink($tempFileForSave);
        echo json_encode([
            'error' => 'Gagal menyimpan identitas',
            'detail' => $e->getMessage()
        ]);
        exit;
    }
}
/* ===============================
   CHECK IDENTITY EXISTENCE
   =============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_identity') {

    header('Content-Type: application/json');

    $citizenId = trim($_POST['citizen_id'] ?? '');
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');

    if (empty($citizenId)) {
        echo json_encode(['error' => 'Citizen ID tidak boleh kosong']);
        exit;
    }

    try {
        // Cek di database
        $stmt = $pdo->prepare("
            SELECT id, citizen_id, first_name, last_name, dob, sex, 
                   nationality, image_path, active_version_id 
            FROM identity_master 
            WHERE citizen_id = ?
        ");
        $stmt->execute([$citizenId]);
        $master = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$master) {
            // Data tidak ada di database, perlu save
            echo json_encode([
                'exists' => false,
                'message' => 'Data baru, silakan simpan'
            ]);
            exit;
        }

        // Data ada, cek apakah nama sama
        $nameChanged = (
            $master['first_name'] !== $firstName ||
            $master['last_name'] !== $lastName
        );

        if ($nameChanged) {
            // Nama berubah, perlu konfirmasi
            echo json_encode([
                'exists' => true,
                'name_changed' => true,
                'message' => 'Citizen ID sama tetapi nama berbeda',
                'old_data' => [
                    'first_name' => $master['first_name'],
                    'last_name' => $master['last_name'],
                    'dob' => $master['dob'],
                    'sex' => $master['sex'],
                    'nationality' => $master['nationality']
                ],
                'new_data' => [
                    'first_name' => $firstName,
                    'last_name' => $lastName
                ]
            ]);
            exit;
        }

        // Data sama persis, auto close
        echo json_encode([
            'exists' => true,
            'name_changed' => false,
            'auto_close' => true,
            'message' => 'Data sudah ada dan sama persis',
            'identity_id' => $master['id'],
            'data' => $master
        ]);
        exit;
    } catch (Exception $e) {
        echo json_encode([
            'error' => 'Gagal mengecek database',
            'detail' => $e->getMessage()
        ]);
        exit;
    }
}

/* ===============================
   DELETE TEMP FILE (AUTO CLEAN)
   =============================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_temp') {

    header('Content-Type: application/json');

    $tempFile = trim($_POST['temp_file'] ?? '');

    if (!$tempFile) {
        echo json_encode(['error' => 'Temp file kosong']);
        exit;
    }

    // SECURITY: pastikan hanya folder identity
    $realBase = realpath(UPLOAD_DIR);
    $realFile = realpath($tempFile);

    if ($realFile && strpos($realFile, $realBase) === 0 && file_exists($realFile)) {
        unlink($realFile);
        echo json_encode(['success' => true, 'message' => 'Temp file dihapus']);
    } else {
        echo json_encode(['error' => 'File tidak valid atau sudah terhapus']);
    }
    exit;
}

?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Identity OCR Scanner</title>
    <style>
        /* ===== SMOOTH SCROLL ===== */
        html {
            scroll-behavior: smooth;
        }

        /* ===== RESET & BASE ===== */
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            -webkit-overflow-scrolling: touch;
        }

        html,
        body {
            overflow-x: hidden;
            width: 100%;
            height: 100%;
        }

        /* ===== BODY - SCROLLABLE CONTAINER ===== */
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            background: linear-gradient(135deg, #0c4a6e 0%, #075985 50%, #0369a1 100%);
            min-height: 100vh;
            padding: 20px 16px;
            color: #0f172a;
            margin: 0;
            overflow-y: auto;
            overflow-x: hidden;
        }

        /* ===== CONTAINER ===== */
        .ocr-container {
            width: 100%;
            max-width: 580px;
            background: #ffffff;
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3), 0 0 0 1px rgba(255, 255, 255, 0.1);
            margin: 0 auto 20px auto;
            /* Penting: margin bottom untuk spacing */
            position: relative;
        }

        /* ===== HEADER ===== */
        .ocr-header {
            text-align: center;
            margin-bottom: 24px;
        }

        .ocr-icon {
            width: 64px;
            height: 64px;
            background: linear-gradient(135deg, #0ea5e9, #06b6d4);
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 32px;
            margin-bottom: 12px;
            box-shadow: 0 10px 30px rgba(14, 165, 233, 0.35);
        }

        .ocr-title {
            font-size: 22px;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 6px;
            letter-spacing: -0.5px;
        }

        .ocr-subtitle {
            font-size: 14px;
            color: #64748b;
            font-weight: 400;
        }

        /* ===== UPLOAD AREA ===== */
        .upload-area {
            position: relative;
            background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
            border: 2px solid #0ea5e9;
            border-radius: 12px;
            padding: 0;
            overflow: hidden;
            cursor: pointer;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            margin-bottom: 20px;
            display: block;
        }

        .upload-area:hover {
            transform: translateY(-1px);
            box-shadow: 0 8px 20px rgba(14, 165, 233, 0.2);
            border-color: #0284c7;
        }

        .upload-area.active {
            background: linear-gradient(135deg, #dbeafe 0%, #bfdbfe 100%);
            border-color: #0284c7;
        }

        .upload-area.preflight-disabled {
            opacity: .55;
            cursor: not-allowed;
            filter: grayscale(.2);
        }

        .ocr-preflight-status {
            margin: 0 0 12px;
            padding: 10px 14px;
            border: 1px solid #bfdbfe;
            border-radius: 10px;
            background: #eff6ff;
            color: #1d4ed8;
            font-size: 13px;
        }

        .ocr-preflight-status[data-state="ready"] {
            border-color: #86efac;
            background: #f0fdf4;
            color: #15803d;
        }

        .ocr-preflight-status[data-state="error"] {
            border-color: #fca5a5;
            background: #fef2f2;
            color: #b91c1c;
        }

        .upload-content {
            padding: 24px 20px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
        }

        .upload-icon-wrapper {
            display: none;
        }

        .upload-icon {
            font-size: 40px;
            margin-bottom: 6px;
        }

        .upload-text-wrapper {
            text-align: center;
        }

        .upload-text {
            font-size: 15px;
            font-weight: 600;
            color: #0369a1;
            margin-bottom: 4px;
            display: block;
        }

        .upload-hint {
            font-size: 12px;
            color: #0284c7;
            font-weight: 500;
        }

        .upload-button {
            margin-top: 4px;
            padding: 10px 20px;
            background: linear-gradient(135deg, #0ea5e9, #06b6d4);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 3px 10px rgba(14, 165, 233, 0.25);
        }

        .upload-button:hover {
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(14, 165, 233, 0.35);
        }

        #img {
            position: absolute;
            width: 0;
            height: 0;
            opacity: 0;
            pointer-events: none;
        }

        /* ===== LOADING ===== */
        .loading-area {
            display: none;
            background: linear-gradient(135deg, #fef3c7, #fde68a);
            border-left: 4px solid #f59e0b;
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 20px;
        }

        .loading-area.show {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .loading-spinner {
            width: 22px;
            height: 22px;
            border: 3px solid #f59e0b;
            border-top-color: transparent;
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
            flex-shrink: 0;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        .loading-text {
            font-size: 14px;
            font-weight: 600;
            color: #92400e;
        }

        /* ===== ERROR ALERT ===== */
        .error-area {
            display: none;
            background: linear-gradient(135deg, #fee2e2, #fecaca);
            border-left: 4px solid #ef4444;
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 20px;
        }

        .error-area.show {
            display: block;
        }

        .error-title {
            font-size: 14px;
            font-weight: 700;
            color: #991b1b;
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .error-message {
            font-size: 13px;
            color: #dc2626;
            line-height: 1.6;
        }

        /* ===== SUCCESS INFO ===== */
        .info-area {
            display: none;
            background: linear-gradient(135deg, #d1fae5, #a7f3d0);
            border-left: 4px solid #10b981;
            border-radius: 10px;
            padding: 14px 16px;
            margin-bottom: 20px;
        }

        .info-area.show {
            display: block;
        }

        .info-title {
            font-size: 14px;
            font-weight: 700;
            color: #065f46;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .info-item {
            font-size: 13px;
            color: #047857;
            line-height: 1.6;
        }

        /* ===== PREVIEW IMAGE ===== */
        .preview-area {
            display: none;
            margin-bottom: 20px;
            text-align: center;
        }

        .preview-area.show {
            display: block;
        }

        .preview-label {
            font-size: 12px;
            font-weight: 600;
            color: #64748b;
            margin-bottom: 10px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        #preview {
            max-width: 100%;
            max-height: 280px;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.15);
            border: 3px solid #e2e8f0;
            cursor: zoom-in;
        }

        .preview-hint {
            margin-top: 8px;
            font-size: 12px;
            color: #64748b;
        }

        .image-lightbox {
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.88);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 24px;
            z-index: 999999;
        }

        .image-lightbox.active {
            display: flex;
        }

        .lightbox-image {
            max-width: min(96vw, 1200px);
            max-height: 88vh;
            object-fit: contain;
            border-radius: 14px;
            box-shadow: 0 20px 70px rgba(0, 0, 0, 0.45);
        }

        .lightbox-close {
            position: absolute;
            top: 20px;
            right: 20px;
            width: 44px;
            height: 44px;
            border: none;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.14);
            color: #fff;
            font-size: 28px;
            line-height: 1;
            cursor: pointer;
        }

        /* ===== FORM FIELDS ===== */
        .form-group {
            margin-bottom: 16px;
        }

        .form-label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 6px;
        }

        .form-input {
            width: 100%;
            padding: 12px 14px;
            font-size: 14px;
            font-weight: 500;
            color: #0f172a;
            background: #f8fafc;
            border: 2px solid #e2e8f0;
            border-radius: 10px;
            transition: all 0.2s ease;
        }

        .form-input:focus {
            outline: none;
            border-color: #0ea5e9;
            background: #ffffff;
            box-shadow: 0 0 0 3px rgba(14, 165, 233, 0.1);
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            margin-bottom: 16px;
        }

        /* ===== SAVE BUTTON ===== */
        .save-button {
            width: 100%;
            padding: 14px;
            background: linear-gradient(135deg, #10b981, #059669);
            color: #ffffff;
            border: none;
            border-radius: 10px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(16, 185, 129, 0.3);
            margin-top: 20px;
        }

        .save-button:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(16, 185, 129, 0.4);
            background: linear-gradient(135deg, #059669, #047857);
        }

        .save-button:active {
            transform: translateY(0);
        }

        .save-button:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        /* ===== RESET BUTTON ===== */
        .reset-button {
            width: 100%;
            padding: 12px;
            background: linear-gradient(135deg, #64748b, #475569);
            color: #ffffff;
            border: none;
            border-radius: 10px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 3px 12px rgba(100, 116, 139, 0.3);
            margin-top: 10px;
        }

        .reset-button:hover {
            transform: translateY(-1px);
            background: linear-gradient(135deg, #475569, #334155);
        }

        /* ===== CUSTOM REASON GROUP ===== */
        #customReasonGroup {
            margin-top: -6px;
        }

        /* ===== HIGHLIGHT CHANGED FIELDS ===== */
        .form-input.changed {
            border-color: #ef4444 !important;
            background: #fef2f2 !important;
        }

        .form-input.changed:focus {
            border-color: #dc2626 !important;
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.1) !important;
        }

        /* ===== RESPONSIVE ===== */
        @media (max-width: 640px) {
            body {
                padding: 16px;
                align-items: flex-start;
            }

            .ocr-container {
                padding: 20px;
                margin: 10px auto;
                border-radius: 14px;
            }

            .ocr-icon {
                width: 56px;
                height: 56px;
                font-size: 28px;
            }

            .ocr-title {
                font-size: 20px;
            }

            .ocr-subtitle {
                font-size: 13px;
            }

            .upload-content {
                padding: 20px 16px;
                gap: 8px;
            }

            .upload-icon {
                font-size: 36px;
            }

            .upload-text {
                font-size: 14px;
            }

            .upload-button {
                padding: 9px 18px;
                font-size: 12px;
            }

            .form-row {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            #preview {
                max-height: 240px;
            }
        }

        @media (max-width: 480px) {
            body {
                padding: 12px;
            }

            .ocr-container {
                padding: 18px;
                margin: 8px auto;
            }

            .ocr-icon {
                width: 52px;
                height: 52px;
                font-size: 26px;
                margin-bottom: 10px;
            }

            .ocr-title {
                font-size: 18px;
            }

            .ocr-subtitle {
                font-size: 12px;
            }

            .upload-content {
                padding: 18px 14px;
            }

            .upload-icon {
                font-size: 32px;
            }

            .upload-text {
                font-size: 13px;
            }

            .upload-hint {
                font-size: 11px;
            }

            .upload-button {
                padding: 8px 16px;
                font-size: 12px;
            }

            .form-input {
                padding: 11px 12px;
                font-size: 13px;
            }

            .form-label {
                font-size: 12px;
            }

            .save-button {
                padding: 13px;
                font-size: 14px;
            }

            .reset-button {
                padding: 11px;
                font-size: 13px;
            }

            #preview {
                max-height: 220px;
            }
        }

        /* ===== EXTRA SMALL MOBILE ===== */
        @media (max-width: 360px) {
            body {
                padding: 10px;
            }

            .ocr-container {
                padding: 16px;
                margin: 6px auto;
            }

            .ocr-header {
                margin-bottom: 20px;
            }
        }

        /* ===== RESPONSIVE IFRAME MODE ===== */
        @media (max-height: 800px) {
            .ocr-container {
                padding: 16px;
                margin: 8px auto;
            }

            .ocr-header {
                margin-bottom: 16px;
            }

            .ocr-icon {
                width: 48px;
                height: 48px;
                font-size: 24px;
                margin-bottom: 8px;
            }

            .ocr-title {
                font-size: 18px;
            }

            #preview {
                max-height: 180px;
            }

            .form-group {
                margin-bottom: 12px;
                /* Kurangi spacing */
            }

            .form-row {
                gap: 12px;
                margin-bottom: 12px;
            }
        }

        @media (max-height: 600px) {
            body {
                padding: 12px 10px;
            }

            .ocr-container {
                padding: 14px;
            }

            #preview {
                max-height: 140px;
            }

            .upload-content {
                padding: 16px 14px;
            }

            .form-input {
                padding: 10px 12px;
            }
        }

        @media (max-width: 640px) {
            #identityModal>div {
                margin: 0;
                border-radius: 0;
                max-height: 100vh;
            }

            #identityModal>div>iframe {
                height: calc(100vh - 60px);
            }
        }
    </style>
</head>

<body>
    <div class="ocr-container">
        <!-- Header -->
        <div class="ocr-header">
            <div class="ocr-icon">ID</div>
            <h1 class="ocr-title">Pemindai OCR Identitas</h1>
            <p class="ocr-subtitle">Pindai dokumen identitas secara otomatis</p>
        </div>

        <div class="ocr-preflight-status" id="ocrPreflightStatus" role="status" aria-live="polite" data-state="checking">
            Memeriksa koneksi layanan OCR...
        </div>

        <!-- Upload Area -->
        <label for="img" class="upload-area" id="uploadArea">
            <div class="upload-content">
                <div class="upload-icon-wrapper">
                    <div class="upload-icon">+</div>
                </div>
                <div class="upload-text-wrapper">
                    <span class="upload-text">Klik untuk memotret atau unggah</span>
                    <div class="upload-hint">Format JPG atau PNG, maksimal 1 MB</div>
                </div>
                <button type="button" class="upload-button">Pilih File / Ambil Foto</button>
            </div>
            <input
                type="file"
                id="img"
                accept="image/jpeg,image/png"
                capture="environment">

        </label>

        <!-- Loading -->
        <div class="loading-area" id="loading">
            <div class="loading-spinner"></div>
            <span class="loading-text">Memindai dokumen identitas...</span>
        </div>

        <!-- Error -->
        <div class="error-area" id="error">
            <div class="error-title">
                <span>Gagal</span>
                <span>Pemindaian Gagal</span>
            </div>
            <div class="error-message" id="errorMessage"></div>
        </div>

        <!-- Success Info -->
        <div class="info-area" id="info">
            <div class="info-title">
                <span>Berhasil</span>
                <span>Pemindaian Berhasil</span>
            </div>
            <div class="info-item" id="infoMessage"></div>
        </div>

        <!-- Preview -->
        <div class="preview-area" id="previewArea">
            <div class="preview-label">Gambar Hasil Pindai</div>
            <img id="preview" alt="Preview">
            <div class="preview-hint">Klik gambar untuk memperbesar</div>
        </div>

        <!-- Form Results -->
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">First Name</label>
                <input type="text" name="first_name" class="form-input" readonly>
            </div>
            <div class="form-group">
                <label class="form-label">Last Name</label>
                <input type="text" name="last_name" class="form-input" readonly>
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Date of Birth</label>
                <input type="text" name="dob" class="form-input" readonly>
            </div>
            <div class="form-group">
                <label class="form-label">Sex</label>
                <input type="text" name="sex" class="form-input" readonly>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label">Nationality</label>
            <input type="text" name="nationality" class="form-input" readonly>
        </div>

        <div class="form-group">
            <label class="form-label">Citizen ID</label>
            <input type="text" name="citizen_id" class="form-input" readonly>
        </div>

        <div class="form-group">
            <label class="form-label">Alasan</label>
            <select name="change_reason" class="form-input" id="changeReason">
                <option value="Daftar Baru" selected>Daftar Baru</option>
                <option value="Oplas">Oplas</option>
                <option value="Karena Keinginan Sendiri">Karena Keinginan Sendiri</option>
                <option value="Lainnya">Lainnya</option>
                <option value="custom">Custom (Isi Manual)</option>
            </select>
        </div>

        <div class="form-group" id="customReasonGroup" style="display: none;">
            <label class="form-label">Alasan Custom</label>
            <input type="text" name="custom_reason" class="form-input" id="customReasonInput" placeholder="Tulis alasan Anda...">
        </div>

        <!-- Tombol Simpan -->
        <button type="button" id="saveBtn" class="save-button" style="display: none;">
            Simpan Data
        </button>

        <!-- Tombol Reset (Tambahan) -->
        <button type="button" id="resetBtn" class="reset-button" style="display: none;">
            Pindai Ulang
        </button>
    </div>

    <div id="imageLightbox" class="image-lightbox">
        <button type="button" class="lightbox-close" onclick="closePreviewLightbox()">&times;</button>
        <img id="lightboxPreviewImage" class="lightbox-image" src="" alt="Preview KTP">
    </div>

    <script>
        // ========================================
        // LOCALSTORAGE FUNCTIONS
        // ========================================
        const STORAGE_KEY = 'ocr_temp_data';

        function saveToLocalStorage(imageData, ocrData = null) {
            try {
                const data = {
                    image: imageData,
                    ocr: ocrData,
                    timestamp: Date.now()
                };
                localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
            } catch (e) {
                console.error('Failed to save to localStorage:', e);
            }
        }

        function loadFromLocalStorage() {
            try {
                const raw = localStorage.getItem(STORAGE_KEY);
                if (!raw) return null;

                const data = JSON.parse(raw);
                // Hapus data jika lebih dari 1 jam
                if (Date.now() - data.timestamp > 3600000) {
                    localStorage.removeItem(STORAGE_KEY);
                    return null;
                }
                return data;
            } catch (e) {
                console.error('Failed to load from localStorage:', e);
                return null;
            }
        }

        function clearLocalStorage() {
            try {
                localStorage.removeItem(STORAGE_KEY);
            } catch (e) {
                console.error('Failed to clear localStorage:', e);
            }
        }

        const uploadArea = document.getElementById('uploadArea');
        const imgInput = document.getElementById('img');
        const ocrPreflightStatus = document.getElementById('ocrPreflightStatus');
        let ocrPreflightReady = false;
        const loading = document.getElementById('loading');
        const error = document.getElementById('error');
        const errorMessage = document.getElementById('errorMessage');
        const info = document.getElementById('info');
        const infoMessage = document.getElementById('infoMessage');
        const previewArea = document.getElementById('previewArea');
        const preview = document.getElementById('preview');
        const saveBtn = document.getElementById('saveBtn');
        const changeReason = document.getElementById('changeReason');
        const customReasonGroup = document.getElementById('customReasonGroup');
        const customReasonInput = document.getElementById('customReasonInput');
        const resetBtn = document.getElementById('resetBtn');
        const lightbox = document.getElementById('imageLightbox');
        const lightboxPreviewImage = document.getElementById('lightboxPreviewImage');

        function openPreviewLightbox(src) {
            if (!src || !lightbox || !lightboxPreviewImage) return;
            lightboxPreviewImage.src = src;
            lightbox.classList.add('active');
        }

        async function checkOCRAvailability() {
            uploadArea.classList.add('preflight-disabled');
            imgInput.disabled = true;
            document.querySelector('.upload-button').disabled = true;
            try {
                const response = await fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: new URLSearchParams({ action: 'ocr_preflight' })
                });
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'Layanan OCR belum tersedia.');

                ocrPreflightReady = true;
                ocrPreflightStatus.dataset.state = 'ready';
                ocrPreflightStatus.textContent = result.message;
                uploadArea.classList.remove('preflight-disabled');
                imgInput.disabled = false;
                document.querySelector('.upload-button').disabled = false;
            } catch (err) {
                ocrPreflightReady = false;
                ocrPreflightStatus.dataset.state = 'error';
                ocrPreflightStatus.textContent = (err.message || 'Pemeriksaan OCR gagal.') + ' Coba muat ulang halaman untuk memeriksa kembali.';
            }
        }

        checkOCRAvailability();

        function closePreviewLightbox() {
            if (!lightbox || !lightboxPreviewImage) return;
            lightbox.classList.remove('active');
            lightboxPreviewImage.src = '';
        }

        preview.addEventListener('click', function() {
            if (preview.src) {
                openPreviewLightbox(preview.src);
            }
        });

        if (lightbox) {
            lightbox.addEventListener('click', function(e) {
                if (e.target === lightbox) {
                    closePreviewLightbox();
                }
            });
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closePreviewLightbox();
            }
        });

        // Drag & Drop
        uploadArea.addEventListener('dragover', (e) => {
            e.preventDefault();
            uploadArea.classList.add('active');
        });

        uploadArea.addEventListener('dragleave', () => {
            uploadArea.classList.remove('active');
        });

        uploadArea.addEventListener('drop', (e) => {
            e.preventDefault();
            uploadArea.classList.remove('active');
            if (e.dataTransfer.files.length) {
                imgInput.files = e.dataTransfer.files;
                handleUpload();
            }
        });

        // File Input Change
        imgInput.addEventListener('change', handleUpload);

        document.querySelector('.upload-button').addEventListener('click', (e) => {
            e.preventDefault();
            imgInput.click();
        });

        // Toggle custom reason input
        changeReason.addEventListener('change', function() {
            if (this.value === 'custom') {
                customReasonGroup.style.display = 'block';
                customReasonInput.required = true;
            } else {
                customReasonGroup.style.display = 'none';
                customReasonInput.required = false;
                customReasonInput.value = '';
            }
        });

        function handleUpload() {
            if (!ocrPreflightReady) {
                imgInput.value = '';
                return;
            }
            if (!imgInput.files.length) return;

            // SIMPAN FOTO KE LOCALSTORAGE
            const file = imgInput.files[0];
            const reader = new FileReader();

            reader.onload = function(e) {
                const imageData = e.target.result;
                saveToLocalStorage(imageData);

                // Show preview immediately
                preview.src = imageData;
                previewArea.classList.add('show');

                // Lanjut OCR
                performOCR(file);
            };

            reader.readAsDataURL(file);
        }

        function showOCRError(errorMsg) {
            error.classList.add('show');
            errorMessage.innerHTML = `
        <strong>OCR gagal:</strong><br>
        ${errorMsg}<br><br>
        <button onclick="retryOCR()" style="
            padding: 8px 16px;
            background: #ef4444;
            color: white;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
            margin-right: 8px;
        ">Pindai Ulang (Foto Sama)</button>
        <button onclick="fillManually()" style="
            padding: 8px 16px;
            background: #3b82f6;
            color: white;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
        ">Isi Manual</button>
    `;

            // Show reset button
            resetBtn.style.display = 'block';
        }

        function retryOCR() {
            const stored = loadFromLocalStorage();
            if (!stored || !stored.image) {
                alert('Foto tidak ditemukan, silakan upload ulang');
                return;
            }

            // Convert base64 to blob
            fetch(stored.image)
                .then(res => res.blob())
                .then(blob => {
                    const file = new File([blob], 'retry.jpg', {
                        type: 'image/jpeg'
                    });
                    performOCR(file);
                })
                .catch(err => {
                    alert('Gagal memuat foto: ' + err.message);
                });
        }

        function fillManually() {
            const stored = loadFromLocalStorage();

            if (stored && stored.image) {
                preview.src = stored.image;
                previewArea.classList.add('show');

                document.querySelectorAll('.form-input').forEach(input => {
                    if (input.name !== 'change_reason' && input.name !== 'custom_reason') {
                        input.removeAttribute('readonly');
                        input.style.background = '#fff7ed';
                        input.style.borderColor = '#f59e0b';
                    }
                });

                error.classList.remove('show');
                info.classList.add('show');
                infoMessage.innerHTML = `
                    Silakan isi data secara manual berdasarkan foto KTP<br>
                    Klik foto untuk memperbesar jika tidak jelas
                `;

                saveBtn.style.display = 'block';
                resetBtn.style.display = 'block';
                changeReason.value = 'Daftar Baru';
            } else {
                alert('Foto tidak ditemukan di localStorage');
            }
        }

        function performOCR(file) {
            const fd = new FormData();
            fd.append('action', 'ocr_ajax');
            fd.append('image', file);

            // Reset UI
            loading.classList.add('show');
            error.classList.remove('show');
            info.classList.remove('show');
            saveBtn.style.display = 'none';
            resetBtn.style.display = 'none';

            fetch('', {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json())
                .then(d => {
                    loading.classList.remove('show');

                    if (d.error) {
                        // SIMPAN HASIL OCR ERROR KE LOCALSTORAGE
                        const stored = loadFromLocalStorage();
                        if (stored) {
                            saveToLocalStorage(stored.image, d);
                        }

                        showOCRError(d.error);
                        return;
                    }

                    // Fill form fields
                    document.querySelector('[name="first_name"]').value = d.first_name || '';
                    document.querySelector('[name="last_name"]').value = d.last_name || '';
                    document.querySelector('[name="dob"]').value = d.dob || '';
                    document.querySelector('[name="sex"]').value = d.sex || '';
                    document.querySelector('[name="nationality"]').value = d.nationality || '';
                    document.querySelector('[name="citizen_id"]').value = d.citizen_id || '';

                    // SIMPAN HASIL OCR KE LOCALSTORAGE
                    const stored = loadFromLocalStorage();
                    if (stored) {
                        saveToLocalStorage(stored.image, d);
                    }

                    // ========================================
                    // AUTO-CHECK DATABASE
                    // ========================================
                    if (d.citizen_id && d.first_name && d.last_name) {
                        checkIdentityInDatabase(d);
                    } else {
                        // Data tidak lengkap, tampilkan form
                        showEditForm('Data OCR tidak lengkap, silakan lengkapi dan simpan');
                    }
                })
                .catch(err => {
                    loading.classList.remove('show');

                    // SIMPAN ERROR KE LOCALSTORAGE
                    const stored = loadFromLocalStorage();
                    if (stored) {
                        saveToLocalStorage(stored.image, {
                            error: err.message
                        });
                    }

                    showOCRError('Network error: ' + err.message);
                });
        }

        // ========================================
        // FUNGSI CHECK DATABASE
        // ========================================
        function checkIdentityInDatabase(ocrData) {
            loading.classList.add('show');

            const fd = new FormData();
            fd.append('action', 'check_identity');
            fd.append('citizen_id', ocrData.citizen_id);
            fd.append('first_name', ocrData.first_name);
            fd.append('last_name', ocrData.last_name);

            fetch('', {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json())
                .then(d => {
                    loading.classList.remove('show');

                    if (d.error) {
                        showEditForm('Error: ' + d.error);
                        return;
                    }

                    if (d.auto_close) {
                        // ========================================
                        // CASE 1: DATA SAMA PERSIS - AUTO CLOSE
                        // ========================================
                        info.classList.add('show');
                        infoMessage.innerHTML = `${d.message}<br>ID Identitas: ${d.identity_id}<br>Data sudah ada, tidak perlu upload ulang`;

                        // Make inputs readonly
                        document.querySelectorAll('.form-input').forEach(input => {
                            input.setAttribute('readonly', true);
                        });

                        // Send to parent and close after 2 seconds
                        if (window.parent) {
                            window.parent.postMessage({
                                identity_id: d.identity_id,
                                first_name: d.data.first_name,
                                last_name: d.data.last_name,
                                citizen_id: d.data.citizen_id,
                                auto_closed: true
                            }, '*');
                        }

                        alert('Data sudah ada dan identik!\nIdentity ID: ' + d.identity_id);

                        setTimeout(() => {
                            if (window.parent && window.parent !== window) {
                                window.parent.postMessage({
                                    action: 'close_modal'
                                }, '*');
                            }
                        }, 1500);

                    } else if (d.name_changed) {
                        // ========================================
                        // CASE 2: NAMA BERUBAH - TAMPILKAN WARNING
                        // ========================================
                        error.classList.add('show');
                        errorMessage.innerHTML = `
                    <strong>${d.message}</strong><br><br>
                    <strong>Data Lama:</strong><br>
                    Nama: ${d.old_data.first_name} ${d.old_data.last_name}<br>
                    DOB: ${d.old_data.dob || '-'}<br>
                    Sex: ${d.old_data.sex || '-'}<br>
                    Nationality: ${d.old_data.nationality || '-'}<br><br>
                    <strong>Data Baru:</strong><br>
                    Nama: ${d.new_data.first_name} ${d.new_data.last_name}<br><br>
                    <strong style="color: #b91c1c;">Mohon koreksi data dan berikan alasan perubahan!</strong>
                `;

                        // Highlight nama yang berubah
                        document.querySelector('[name="first_name"]').style.borderColor = '#ef4444';
                        document.querySelector('[name="first_name"]').style.background = '#fef2f2';
                        document.querySelector('[name="last_name"]').style.borderColor = '#ef4444';
                        document.querySelector('[name="last_name"]').style.background = '#fef2f2';

                        showEditForm('Nama berubah, mohon verifikasi!');

                        // Set default reason ke "Lainnya"
                        changeReason.value = 'Lainnya';

                    } else {
                        // ========================================
                        // CASE 3: DATA BARU - TAMPILKAN FORM
                        // ========================================
                        showEditForm('Data baru, silakan koreksi jika perlu lalu simpan');
                    }
                })
                .catch(err => {
                    loading.classList.remove('show');
                    showEditForm('Error checking database: ' + err.message);
                });
        }

        // ========================================
        // FUNGSI SHOW EDIT FORM
        // ========================================
        function showEditForm(message) {
            info.classList.add('show');
            infoMessage.innerHTML = `Status kompresi: ${document.querySelector('[name="citizen_id"]').value ? 'Siap' : 'Belum ada'}<br>Perhatian: ${message}`;

            // Show buttons
            saveBtn.style.display = 'block';
            resetBtn.style.display = 'block';

            // Make inputs editable
            document.querySelectorAll('.form-input').forEach(input => {
                if (input.name !== 'change_reason' && input.name !== 'custom_reason') {
                    input.removeAttribute('readonly');
                }
            });
        }

        // Handle Save Button Click
        saveBtn.addEventListener('click', async function() {
            // Validasi field wajib
            const citizenId = document.querySelector('[name="citizen_id"]').value.trim();
            const firstName = document.querySelector('[name="first_name"]').value.trim();
            const lastName = document.querySelector('[name="last_name"]').value.trim();

            if (!citizenId) {
                alert('Citizen ID tidak boleh kosong');
                document.querySelector('[name="citizen_id"]').focus();
                return;
            }

            if (!firstName) {
                alert('First Name tidak boleh kosong');
                document.querySelector('[name="first_name"]').focus();
                return;
            }

            if (!lastName) {
                alert('Last Name tidak boleh kosong');
                document.querySelector('[name="last_name"]').focus();
                return;
            }

            const stored = loadFromLocalStorage();
            if (!stored || !stored.image) {
                alert('Foto KTP belum tersedia, silakan upload atau scan ulang');
                return;
            }

            // Ambil alasan
            let reason = changeReason.value;
            if (reason === 'custom') {
                reason = customReasonInput.value.trim();
                if (!reason) {
                    alert('Alasan custom tidak boleh kosong');
                    customReasonInput.focus();
                    return;
                }
            }

            if (!confirm('Silakan periksa kembali data karena sistem scan otomatis kadang keliru. Lanjut simpan data?')) {
                return;
            }

            // Disable button
            saveBtn.disabled = true;
            saveBtn.textContent = 'Menyimpan...';

            try {
                const imageResponse = await fetch(stored.image);
                const imageBlob = await imageResponse.blob();

                const fd = new FormData();
                fd.append('action', 'save_identity');
                fd.append('citizen_id', document.querySelector('[name="citizen_id"]').value);
                fd.append('first_name', document.querySelector('[name="first_name"]').value);
                fd.append('last_name', document.querySelector('[name="last_name"]').value);
                fd.append('dob', document.querySelector('[name="dob"]').value);
                fd.append('sex', document.querySelector('[name="sex"]').value);
                fd.append('nationality', document.querySelector('[name="nationality"]').value);
                fd.append('change_reason', reason);
                fd.append('image', imageBlob, 'identity-scan.jpg');

                const response = await fetch('', {
                    method: 'POST',
                    body: fd
                });
                const d = await response.json();

                if (d.error) {
                    alert(d.error);
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Simpan Data';
                    return;
                }

                info.classList.add('show');
                infoMessage.innerHTML = `${d.message}<br>ID Identitas: ${d.identity_id}<br>ID Versi: ${d.version_id}`;

                if (d.image_path) {
                    const imagePath = d.image_path.startsWith('/') ? d.image_path : '/' + d.image_path;
                    preview.src = imagePath + '?t=' + Date.now();
                }

                if (window.parent) {
                    window.parent.postMessage({
                        identity_id: d.identity_id,
                        first_name: document.querySelector('[name="first_name"]').value,
                        last_name: document.querySelector('[name="last_name"]').value,
                        citizen_id: document.querySelector('[name="citizen_id"]').value
                    }, '*');
                }

                alert('Data berhasil disimpan!');
                clearLocalStorage();

                saveBtn.style.display = 'none';
                saveBtn.disabled = false;
                saveBtn.textContent = 'Simpan Data';

                document.querySelectorAll('.form-input').forEach(input => {
                    if (input.name !== 'change_reason' && input.name !== 'custom_reason') {
                        input.setAttribute('readonly', true);
                    }
                });
            } catch (err) {
                alert('Error: ' + err.message);
                saveBtn.disabled = false;
                saveBtn.textContent = 'Simpan Data';
            }
        });

        // Tampilkan reset button bersamaan dengan save button
        // Di dalam handleUpload() setelah saveBtn.style.display = 'block';
        resetBtn.style.display = 'block';

        // Handler untuk reset
        resetBtn.addEventListener('click', function() {
            if (confirm('Yakin ingin scan ulang? Data yang belum disimpan akan hilang.')) {
                clearLocalStorage();
                location.reload();
            }
        });

        // Reset highlight when user starts editing
        document.querySelectorAll('[name="first_name"], [name="last_name"]').forEach(input => {
            input.addEventListener('input', function() {
                this.style.borderColor = '';
                this.style.background = '';
            });
        });

        // ========================================
        // RESTORE DATA ON PAGE LOAD
        // ========================================
        window.addEventListener('DOMContentLoaded', function() {
            const stored = loadFromLocalStorage();

            if (stored && stored.image) {
                // Restore preview
                preview.src = stored.image;
                previewArea.classList.add('show');

                // Jika ada data OCR
                if (stored.ocr) {
                    if (stored.ocr.error) {
                        // Ada error sebelumnya
                        showOCRError(stored.ocr.error);
                    } else {
                        // Ada data OCR valid
                        document.querySelector('[name="first_name"]').value = stored.ocr.first_name || '';
                        document.querySelector('[name="last_name"]').value = stored.ocr.last_name || '';
                        document.querySelector('[name="dob"]').value = stored.ocr.dob || '';
                        document.querySelector('[name="sex"]').value = stored.ocr.sex || '';
                        document.querySelector('[name="nationality"]').value = stored.ocr.nationality || '';
                        document.querySelector('[name="citizen_id"]').value = stored.ocr.citizen_id || '';

                        showEditForm('Data dipulihkan dari sesi sebelumnya');
                    }
                }
            }
        });
    </script>
</body>

</html>
