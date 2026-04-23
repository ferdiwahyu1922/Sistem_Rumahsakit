<?php
session_start();
require_once __DIR__ . '/db.php';

$statusMessage = '';
$statusType = '';

if (isset($_SESSION['flash_admin']) && is_array($_SESSION['flash_admin'])) {
    $flash = $_SESSION['flash_admin'];
    unset($_SESSION['flash_admin']);
    $statusMessage = (string)($flash['message'] ?? '');
    $statusType = (string)($flash['type'] ?? '');
}

try {
    $db = get_db_connection();
    try {
        ensure_pasien_table($db);
    } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
    }
} catch (Throwable $e) {
    $statusMessage = 'Tidak bisa terhubung ke database. Coba beberapa saat lagi.';
    $statusType = 'danger';
}

$adminSession = $_SESSION['admin'] ?? null;
if (!isset($_SESSION['csrf_admin']) || !is_string($_SESSION['csrf_admin']) || $_SESSION['csrf_admin'] === '') {
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(16));
}
$csrfAdmin = (string)$_SESSION['csrf_admin'];
$scriptVersion = (int)@filemtime(__DIR__ . '/Style/script.js');
if ($scriptVersion <= 0) {
    $scriptVersion = time();
}
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
    $styleVersion = time();
}
$excelEditUrl = 'https://excel.cloud.microsoft/open/onedrive/?docId=A294792BD24156FB%21s10759ce628d4415c91dae3e0e67f3f52&driveId=a294792bd24156fb';

function safe_initials(string $name): string
{
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if ($name === '') {
        return 'AD';
    }

    $parts = explode(' ', $name);
    $first = $parts[0] ?? '';
    $second = $parts[1] ?? ($parts[0] ?? '');

    $sub = function (string $value, int $start, int $length): string {
        if (function_exists('mb_substr')) {
            return (string)mb_substr($value, $start, $length, 'UTF-8');
        }
        return (string)substr($value, $start, $length);
    };

    $initials = $sub($first, 0, 1) . $sub($second, 0, 1);
    $initials = trim($initials) === '' ? 'AD' : $initials;

    if (function_exists('mb_strtoupper')) {
        return (string)mb_strtoupper($initials, 'UTF-8');
    }
    return strtoupper($initials);
}

function normalize_request_type(string $value): string
{
    return strtolower(trim($value));
}

function request_to_jenis(string $requestRaw): string
{
    $requestRaw = normalize_request_type($requestRaw);
    if ($requestRaw === 'surat kematian') {
        return 'death';
    }
    if ($requestRaw === 'asuransi') {
        return 'asuransi';
    }
    if ($requestRaw === 'jasa rahaja') {
        return 'jasa_rahaja';
    }
    return 'resume';
}

function jenis_label(string $jenis): string
{
    $jenis = normalize_request_type($jenis);
    if ($jenis === 'death') {
        return 'Surat Kematian';
    }
    if ($jenis === 'asuransi') {
        return 'Asuransi';
    }
    if ($jenis === 'jasa_rahaja') {
        return 'Jasa Rahaja';
    }
    return 'Resume Medis';
}

function request_label(string $requestRaw): string
{
    $requestRaw = normalize_request_type($requestRaw);
    if ($requestRaw === 'surat kematian') {
        return 'Surat Kematian';
    }
    if ($requestRaw === 'asuransi') {
        return 'Asuransi';
    }
    if ($requestRaw === 'jasa rahaja') {
        return 'Jasa Rahaja';
    }
    if ($requestRaw === 'lain lain') {
        return 'Lain-Lain';
    }
    return 'Resume Medis';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'login') {
        if (!isset($db)) {
            $statusMessage = 'Sistem belum siap untuk login.';
            $statusType = 'danger';
        } else {
            $email = trim(strtolower($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';

            if ($email === '' || $password === '') {
                $statusMessage = 'Email dan kata sandi wajib diisi.';
                $statusType = 'danger';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $statusMessage = 'Format email tidak valid.';
                $statusType = 'danger';
            } else {
                $stmt = $db->prepare('SELECT id, nama, email, kata_sandi_hash FROM admin WHERE email = ? LIMIT 1');
                $stmt->bind_param('s', $email);
                $stmt->execute();
                $result = $stmt->get_result();
                $adminRow = $result->fetch_assoc();
                $stmt->close();

                if (!$adminRow) {
                    $statusMessage = 'Email atau kata sandi tidak sesuai.';
                    $statusType = 'danger';
                } else {
                    $storedHash = (string)($adminRow['kata_sandi_hash'] ?? '');
                    $isValid = $storedHash !== '' && password_verify($password, $storedHash);

                    // Dukungan akun lama: jika password disimpan plaintext, izinkan sekali lalu upgrade ke hash.
                    $looksHashed = $storedHash !== '' && isset($storedHash[0]) && $storedHash[0] === '$';
                    if (!$isValid && !$looksHashed && $storedHash !== '' && hash_equals($storedHash, $password)) {
                        $isValid = true;
                        try {
                            $newHash = password_hash($password, PASSWORD_DEFAULT);
                            if ($newHash) {
                                $upgradeStmt = $db->prepare('UPDATE admin SET kata_sandi_hash = ? WHERE id = ?');
                                $upgradeStmt->bind_param('si', $newHash, $adminRow['id']);
                                $upgradeStmt->execute();
                                $upgradeStmt->close();
                            }
                        } catch (Throwable $e) {
                            // Abaikan gagal upgrade, tetap izinkan login.
                        }
                    }

                    if (!$isValid) {
                        $statusMessage = 'Email atau kata sandi tidak sesuai.';
                        $statusType = 'danger';
                    } else {
                    $_SESSION['admin'] = [
                        'id' => (int)$adminRow['id'],
                        'name' => $adminRow['nama'],
                        'email' => $adminRow['email']
                    ];
                    session_regenerate_id(true);
                    $adminSession = $_SESSION['admin'];

                    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
                    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                    $logStmt = $db->prepare("INSERT INTO login (jenis_pengguna, pasien_id, admin_id, ip, agen_pengguna) VALUES ('admin', NULL, ?, ?, ?)");
                    $logStmt->bind_param('iss', $adminSession['id'], $ip, $ua);
                    $logStmt->execute();
                    $logStmt->close();

                    $statusMessage = 'Login admin berhasil.';
                    $statusType = 'success';
                    }
                }
            }
        }
    }

    if ($action === 'logout') {
        unset($_SESSION['admin']);
        session_regenerate_id(true);
        $adminSession = null;
        $statusMessage = 'Anda telah logout.';
        $statusType = 'success';
    }

    if ($action === 'mark_print_read') {
        if (!$adminSession) {
            $statusMessage = 'Silakan login admin terlebih dahulu.';
            $statusType = 'danger';
        } elseif (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                try {
                    ensure_permintaan_cetak_table($db);
                    $db->query('UPDATE permintaan_cetak SET dibaca_pada = CURRENT_TIMESTAMP WHERE dibaca_pada IS NULL');
                    ensure_notifikasi_pendaftaran_table($db);
                    $db->query('UPDATE notifikasi_pendaftaran SET dibaca_pada = CURRENT_TIMESTAMP WHERE dibaca_pada IS NULL');
                    ensure_notifikasi_verifikasi_table($db);
                    $db->query('UPDATE notifikasi_verifikasi SET dibaca_pada = CURRENT_TIMESTAMP WHERE dibaca_pada IS NULL');
                    $statusMessage = 'Semua notifikasi ditandai sudah dibaca.';
                    $statusType = 'success';
                } catch (Throwable $e) {
                    $statusMessage = 'Gagal memperbarui notifikasi.';
                    $statusType = 'danger';
                }
            }
        }
    }

    if ($action === 'delete_notification') {
        if (!$adminSession) {
            $statusMessage = 'Silakan login admin terlebih dahulu.';
            $statusType = 'danger';
        } elseif (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                $notifType = (string)($_POST['notif_type'] ?? '');
                $notifId = (int)($_POST['notif_id'] ?? 0);
                if (!in_array($notifType, ['register', 'print', 'verify'], true) || $notifId <= 0) {
                    $statusMessage = 'Notifikasi tidak valid.';
                    $statusType = 'warning';
                } else {
                    try {
                        if ($notifType === 'register') {
                            ensure_notifikasi_pendaftaran_table($db);
                            $stmt = $db->prepare('DELETE FROM notifikasi_pendaftaran WHERE id = ?');
                        } elseif ($notifType === 'print') {
                            ensure_permintaan_cetak_table($db);
                            $stmt = $db->prepare('DELETE FROM permintaan_cetak WHERE id = ?');
                        } else {
                            ensure_notifikasi_verifikasi_table($db);
                            $stmt = $db->prepare('DELETE FROM notifikasi_verifikasi WHERE id = ?');
                        }
                        $stmt->bind_param('i', $notifId);
                        $stmt->execute();
                        $deleted = $stmt->affected_rows > 0;
                        $stmt->close();

                        if ($deleted) {
                            $_SESSION['flash_admin'] = [
                                'message' => 'Notifikasi berhasil dihapus.',
                                'type' => 'success'
                            ];
                            header('Location: admin.php');
                            exit;
                        }
                        $statusMessage = 'Notifikasi tidak ditemukan.';
                        $statusType = 'warning';
                    } catch (Throwable $e) {
                        $statusMessage = 'Gagal menghapus notifikasi.';
                        $statusType = 'danger';
                    }
                }
            }
        }
    }

    if ($action === 'reset_pasien_auto_increment') {
        if (!$adminSession) {
            $statusMessage = 'Silakan login admin terlebih dahulu.';
            $statusType = 'danger';
        } elseif (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                try {
                    $nextId = 1;
                    $maxResult = $db->query('SELECT COALESCE(MAX(id), 0) AS max_id FROM pasien');
                    if ($maxResult) {
                        $row = $maxResult->fetch_assoc();
                        $maxResult->close();
                        $nextId = max(1, (int)($row['max_id'] ?? 0) + 1);
                    }
                    $db->query('ALTER TABLE pasien AUTO_INCREMENT = ' . (int)$nextId);

                    $_SESSION['flash_admin'] = [
                        'message' => 'Auto increment pasien berhasil direset ke ' . $nextId . '.',
                        'type' => 'success'
                    ];
                    header('Location: admin.php');
                    exit;
                } catch (Throwable $e) {
                    $statusMessage = 'Gagal mereset auto increment pasien.';
                    $statusType = 'danger';
                }
            }
        }
    }

    if ($action === 'clear_print_requests') {
        if (!$adminSession) {
            $statusMessage = 'Silakan login admin terlebih dahulu.';
            $statusType = 'danger';
        } elseif (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                try {
                    ensure_permintaan_cetak_table($db);
                    $db->query('DELETE FROM permintaan_cetak');
                    ensure_notifikasi_pendaftaran_table($db);
                    $db->query('DELETE FROM notifikasi_pendaftaran');
                    ensure_notifikasi_verifikasi_table($db);
                    $db->query('DELETE FROM notifikasi_verifikasi');

                    $_SESSION['flash_admin'] = [
                        'message' => 'Notifikasi berhasil dibersihkan.',
                        'type' => 'success'
                    ];
                    header('Location: admin.php');
                    exit;
                } catch (Throwable $e) {
                    $statusMessage = 'Gagal membersihkan notifikasi.';
                    $statusType = 'danger';
                }
            }
        }
    }

    if ($action === 'delete_patient') {
        if (!$adminSession) {
            $statusMessage = 'Silakan login admin terlebih dahulu.';
            $statusType = 'danger';
        } elseif (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                $pasienId = (int)($_POST['pasien_id'] ?? 0);
                if ($pasienId <= 0) {
                    $statusMessage = 'ID pasien tidak valid.';
                    $statusType = 'danger';
                } else {
                    try {
                        $stmt = $db->prepare('DELETE FROM pasien WHERE id = ?');
                        $stmt->bind_param('i', $pasienId);
                        $stmt->execute();
                        $deleted = $stmt->affected_rows > 0;
                        $stmt->close();

                        if (!$deleted) {
                            $statusMessage = 'Data pasien tidak ditemukan atau sudah terhapus.';
                            $statusType = 'warning';
                        } else {
                            $_SESSION['flash_admin'] = [
                                'message' => 'Data pasien berhasil dihapus.',
                                'type' => 'success'
                            ];
                            header('Location: admin.php');
                            exit;
                        }
                    } catch (Throwable $e) {
                        $statusMessage = 'Gagal menghapus data pasien.';
                        $statusType = 'danger';
                    }
                }
            }
        }
    }
}

$patients = [];
$resumeCount = 0;
$deathCount = 0;
$asuransiCount = 0;
$jasaRahajaCount = 0;
$lainLainCount = 0;
if ($adminSession && isset($db)) {
    $patientQuery = $db->query('SELECT id, no_rekam_medis, nama, tempat_tanggal_lahir, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, dibuat_pada FROM pasien ORDER BY dibuat_pada DESC');
    while ($row = $patientQuery->fetch_assoc()) {
        $requestRaw = strtolower(trim((string)($row['surat_permintaan'] ?? '')));
        if ($requestRaw === 'resume medis') {
            $resumeCount++;
        } elseif ($requestRaw === 'surat kematian') {
            $deathCount++;
        } elseif ($requestRaw === 'asuransi') {
            $asuransiCount++;
        } elseif ($requestRaw === 'jasa rahaja') {
            $jasaRahajaCount++;
        } elseif ($requestRaw === 'lain lain') {
            $lainLainCount++;
        }

        $formattedCreated = $row['dibuat_pada'];
        try {
            $created = new DateTimeImmutable($row['dibuat_pada'] ?? '');
            $formattedCreated = $created->format('d/m/Y H:i');
        } catch (Throwable $e) {
            // gunakan nilai asli ketika gagal format
        }

        $patients[] = [
            'id' => (int)$row['id'],
            'submission_number' => (int)$row['id'],
            'mrn' => $row['no_rekam_medis'],
            'name' => $row['nama'],
            'birth' => $row['tempat_tanggal_lahir'],
            'nik' => $row['nik'],
            'address' => $row['alamat'],
            'request_raw' => $row['surat_permintaan'],
            'request' => request_label((string)($row['surat_permintaan'] ?? '')),
            'request_note' => (string)($row['surat_permintaan_catatan'] ?? ''),
            'email' => $row['email'],
            'created_at' => $formattedCreated
        ];
    }
    $patientQuery->close();
}

$notifications = [];
$notificationNewCount = 0;
$printRequestNewCount = 0;
$printRequestLatestUnreadId = 0;
$registerNotifNewCount = 0;
$registerNotifLatestUnreadId = 0;
$verifyNotifNewCount = 0;
$verifyNotifLatestUnreadId = 0;
if ($adminSession && isset($db)) {
    try {
        ensure_permintaan_cetak_table($db);
        ensure_notifikasi_pendaftaran_table($db);
        ensure_notifikasi_verifikasi_table($db);

        $countQuery = $db->query('SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id FROM permintaan_cetak WHERE dibaca_pada IS NULL');
        $countRow = $countQuery->fetch_assoc();
        $countQuery->close();
        $printRequestNewCount = (int)($countRow['total'] ?? 0);
        $printRequestLatestUnreadId = (int)($countRow['max_id'] ?? 0);

        $countRegQuery = $db->query('SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id FROM notifikasi_pendaftaran WHERE dibaca_pada IS NULL');
        $countRegRow = $countRegQuery->fetch_assoc();
        $countRegQuery->close();
        $registerNotifNewCount = (int)($countRegRow['total'] ?? 0);
        $registerNotifLatestUnreadId = (int)($countRegRow['max_id'] ?? 0);

        $countVerifyQuery = $db->query('SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id FROM notifikasi_verifikasi WHERE dibaca_pada IS NULL');
        $countVerifyRow = $countVerifyQuery->fetch_assoc();
        $countVerifyQuery->close();
        $verifyNotifNewCount = (int)($countVerifyRow['total'] ?? 0);
        $verifyNotifLatestUnreadId = (int)($countVerifyRow['max_id'] ?? 0);

        $notificationNewCount = $printRequestNewCount + $registerNotifNewCount + $verifyNotifNewCount;

        $notifQuery = $db->query("
            SELECT notif_type, notif_id, pasien_id, requested_at_raw, read_at, mrn, name, request_raw, print_jenis
            FROM (
              SELECT 'register' AS notif_type,
                     np.id AS notif_id,
                     np.pasien_id AS pasien_id,
                     np.diminta_pada AS requested_at_raw,
                     np.dibaca_pada AS read_at,
                     p.no_rekam_medis AS mrn,
                     p.nama AS name,
                     p.surat_permintaan AS request_raw,
                     NULL AS print_jenis
              FROM notifikasi_pendaftaran np
              JOIN pasien p ON p.id = np.pasien_id
              WHERE np.dibaca_pada IS NULL
              UNION ALL
              SELECT 'print' AS notif_type,
                     pc.id AS notif_id,
                     pc.pasien_id AS pasien_id,
                     pc.diminta_pada AS requested_at_raw,
                     pc.dibaca_pada AS read_at,
                     p.no_rekam_medis AS mrn,
                     p.nama AS name,
                     p.surat_permintaan AS request_raw,
                     pc.jenis AS print_jenis
              FROM permintaan_cetak pc
              JOIN pasien p ON p.id = pc.pasien_id
              WHERE pc.dibaca_pada IS NULL
              UNION ALL
              SELECT 'verify' AS notif_type,
                     nv.id AS notif_id,
                     nv.pasien_id AS pasien_id,
                     nv.diminta_pada AS requested_at_raw,
                     nv.dibaca_pada AS read_at,
                     p.no_rekam_medis AS mrn,
                     p.nama AS name,
                     COALESCE(nv.request_raw, p.surat_permintaan) AS request_raw,
                     NULL AS print_jenis
              FROM notifikasi_verifikasi nv
              JOIN pasien p ON p.id = nv.pasien_id
              WHERE nv.dibaca_pada IS NULL
            ) x
            ORDER BY requested_at_raw DESC
            LIMIT 10
        ");
        while ($row = $notifQuery->fetch_assoc()) {
            $formattedRequestedAt = (string)($row['requested_at_raw'] ?? '');
            try {
                $requestedAt = new DateTimeImmutable($row['requested_at_raw'] ?? '');
                $formattedRequestedAt = $requestedAt->format('d/m/Y H:i');
            } catch (Throwable $e) {
                // gunakan nilai asli ketika gagal format
            }

            $notifications[] = [
                'type' => (string)($row['notif_type'] ?? ''),
                'id' => (int)($row['notif_id'] ?? 0),
                'pasien_id' => (int)($row['pasien_id'] ?? 0),
                'mrn' => (string)($row['mrn'] ?? ''),
                'name' => (string)($row['name'] ?? ''),
                'request_raw' => (string)($row['request_raw'] ?? ''),
                'print_jenis' => (string)($row['print_jenis'] ?? ''),
                'requested_at' => $formattedRequestedAt,
                'is_new' => ($row['read_at'] ?? null) === null
            ];
        }
        $notifQuery->close();
    } catch (Throwable $e) {
        $notifications = [];
        $notificationNewCount = 0;
        $printRequestNewCount = 0;
        $printRequestLatestUnreadId = 0;
        $registerNotifNewCount = 0;
        $registerNotifLatestUnreadId = 0;
        $verifyNotifNewCount = 0;
        $verifyNotifLatestUnreadId = 0;
    }
}

$pendingApplications = [];
$pendingApplicationsCount = 0;
$pengajuanStatusMap = [];
$berkasMap = [];
if ($adminSession && isset($db)) {
    try {
        ensure_pengajuan_surat_table($db);

        $statusQuery = $db->query('SELECT pasien_id, jenis, status FROM pengajuan_surat');
        while ($row = $statusQuery->fetch_assoc()) {
            $key = (int)($row['pasien_id'] ?? 0) . '|' . (string)($row['jenis'] ?? '');
            $pengajuanStatusMap[$key] = (string)($row['status'] ?? '');
        }
        $statusQuery->close();

        try {
            ensure_pernyataan_berkas_table($db);
            $berkasQuery = $db->query("
                SELECT pasien_id,
                       pernyataan_blob IS NOT NULL AS pernyataan,
                       ktp_blob IS NOT NULL AS ktp,
                       kk_blob IS NOT NULL AS kk,
                       ktp_pengurus_blob IS NOT NULL AS ktp_pengurus
                FROM pernyataan_berkas
            ");
            while ($row = $berkasQuery->fetch_assoc()) {
                $berkasMap[(int)($row['pasien_id'] ?? 0)] = [
                    'pernyataan' => (int)($row['pernyataan'] ?? 0),
                    'ktp' => (int)($row['ktp'] ?? 0),
                    'kk' => (int)($row['kk'] ?? 0),
                    'ktp_pengurus' => (int)($row['ktp_pengurus'] ?? 0)
                ];
            }
            $berkasQuery->close();
        } catch (Throwable $e) {
            $berkasMap = [];
        }

        if ($patients) {
            foreach ($patients as $i => $patient) {
                $jenis = request_to_jenis((string)($patient['request_raw'] ?? ''));
                $key = (int)($patient['id'] ?? 0) . '|' . $jenis;
                $patients[$i]['pengajuan_status'] = (string)($pengajuanStatusMap[$key] ?? '');
                $patients[$i]['berkas'] = $berkasMap[(int)($patient['id'] ?? 0)] ?? null;
            }
        }

        $countPengajuanQuery = $db->query("SELECT COUNT(*) AS total FROM pengajuan_surat WHERE status IN ('diajukan','diproses')");
        $countPengajuanRow = $countPengajuanQuery->fetch_assoc();
        $countPengajuanQuery->close();
        $pendingApplicationsCount = (int)($countPengajuanRow['total'] ?? 0);

        $pendingQuery = $db->query("
            SELECT ps.pasien_id,
                   ps.jenis,
                   ps.status,
                   ps.diminta_pada,
                   p.no_rekam_medis AS mrn,
                   p.nama AS name
            FROM pengajuan_surat ps
            JOIN pasien p ON p.id = ps.pasien_id
            WHERE ps.status IN ('diajukan','diproses')
            ORDER BY ps.diminta_pada DESC
            LIMIT 10
        ");
        while ($row = $pendingQuery->fetch_assoc()) {
            $formattedRequestedAt = (string)($row['diminta_pada'] ?? '');
            try {
                $requestedAt = new DateTimeImmutable($row['diminta_pada'] ?? '');
                $formattedRequestedAt = $requestedAt->format('d/m/Y H:i');
            } catch (Throwable $e) {
                // gunakan nilai asli ketika gagal format
            }

            $pendingApplications[] = [
                'pasien_id' => (int)($row['pasien_id'] ?? 0),
                'jenis' => (string)($row['jenis'] ?? ''),
                'status' => (string)($row['status'] ?? ''),
                'mrn' => (string)($row['mrn'] ?? ''),
                'name' => (string)($row['name'] ?? ''),
                'requested_at' => $formattedRequestedAt
            ];
        }
        $pendingQuery->close();
    } catch (Throwable $e) {
        $pendingApplications = [];
        $pendingApplicationsCount = 0;
        $pengajuanStatusMap = [];
    }
}

$adminInitials = $adminSession ? safe_initials((string)($adminSession['name'] ?? '')) : 'AD';
$patientTotal = count($patients);
$latestRegistered = $patients[0]['created_at'] ?? '-';
$metricIcons = [
    'file' => '<svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M14 2v6h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>',
    'shield' => '<svg viewBox="0 0 24 24"><path d="M12 2l9 4.5v6c0 5-3.8 9.7-9 9.7S3 17.5 3 12.5v-6z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 12h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
    'shield_check' => '<svg viewBox="0 0 24 24"><path d="M12 2l7 3v6c0 4.5-3 8.5-7 9.7-4-1.2-7-5.2-7-9.7V5z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 12l2 2 4-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'pulse' => '<svg viewBox="0 0 24 24"><path d="M3 12h4l2-4 4 8 2-4h4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'dots' => '<svg viewBox="0 0 24 24"><circle cx="5" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="19" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="2"/></svg>'
];
$suratMetrics = [
    ['label' => 'Resume', 'count' => $resumeCount, 'tone' => 'tone-info', 'icon' => $metricIcons['file']],
    ['label' => 'Kematian', 'count' => $deathCount, 'tone' => 'tone-warning', 'icon' => $metricIcons['shield']],
    ['label' => 'Asuransi', 'count' => $asuransiCount, 'tone' => 'tone-primary', 'icon' => $metricIcons['shield_check']],
    ['label' => 'Jasa Rahaja', 'count' => $jasaRahajaCount, 'tone' => 'tone-info', 'icon' => $metricIcons['pulse']],
    ['label' => 'Lain-Lain', 'count' => $lainLainCount, 'tone' => 'tone-warning', 'icon' => $metricIcons['dots']]
];
$suratMetrics = array_values(array_filter($suratMetrics, static function (array $metric): bool {
    return (int)($metric['count'] ?? 0) > 0;
}));

?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Panel Admin - Rekam Medis</title>
  <link rel="icon" href="asset/LOGO.png" type="image/png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="Style/styles.css?v=<?= $styleVersion ?>" rel="stylesheet">
</head>
<body class="bg-light app-shell admin-page">
  <div class="container auth-container py-5">
    <div class="card glass-card shadow-sm border-0 admin-topbar mb-4">
      <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div class="d-flex align-items-center gap-3">
            <div class="admin-brand-mark" aria-hidden="true">
              <img src="asset/logo.png" alt="" onerror="this.onerror=null;this.src='asset/LOGO.png';">
            </div>
            <div>
              <div class="admin-brand-title">Panel Admin Rekam Medis</div>
              <div class="admin-brand-sub text-muted">Kelola data pasien yang melakukan pengajuan surat.</div>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2 admin-topbar-actions">
            <?php if ($adminSession): ?>
              <div class="admin-user-actions">
                <div class="admin-user-pill admin-user-pill--accent" title="<?= htmlspecialchars((string)$adminSession['email'], ENT_QUOTES, 'UTF-8') ?>">
                  <div class="admin-user-avatar"><?= htmlspecialchars($adminInitials, ENT_QUOTES, 'UTF-8') ?></div>
                  <div class="admin-user-info">
                    <div class="small fw-semibold admin-user-name"><?= htmlspecialchars((string)$adminSession['name'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted admin-user-email"><?= htmlspecialchars((string)$adminSession['email'], ENT_QUOTES, 'UTF-8') ?></div>
                  </div>
                </div>
                <a class="btn btn-outline-secondary btn-sm admin-topbar-link" href="admin_staff.php">Kelola Petugas</a>
                <a class="btn btn-outline-primary btn-sm admin-topbar-link" href="index.php">Halaman Pasien</a>
                <form method="post" class="m-0">
                  <input type="hidden" name="action" value="logout">
                  <button class="btn btn-outline-danger btn-sm" type="submit">Logout</button>
                </form>
              </div>
            <?php else: ?>
              <a class="btn btn-outline-primary btn-sm admin-topbar-link" href="index.php">Halaman Pasien</a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <?php if ($statusMessage): ?>
      <div class="alert alert-<?= htmlspecialchars($statusType ?: 'info', ENT_QUOTES, 'UTF-8') ?>">
        <?= htmlspecialchars($statusMessage, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <?php if (!$adminSession): ?>
      <div class="row justify-content-center">
        <div class="col-lg-6 col-xl-5">
          <div class="card glass-card shadow-sm border-0">
            <div class="card-body">
              <div class="d-flex align-items-start gap-3 mb-4">
                <div class="admin-login-badge" aria-hidden="true">
                  <svg viewBox="0 0 24 24">
                    <path d="M17 11V8a5 5 0 10-10 0v3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    <path d="M7 11h10a2 2 0 012 2v6a2 2 0 01-2 2H7a2 2 0 01-2-2v-6a2 2 0 012-2z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>
                  </svg>
                </div>
                <div>
                  <h2 class="h5 fw-bold mb-1">Login Admin</h2>
                  <p class="text-muted mb-0">Masuk untuk mengakses dashboard dan melihat data pasien.</p>
                </div>
              </div>
              <form method="post" class="needs-validation">
                <input type="hidden" name="action" value="login">
                <div class="mb-3">
                  <label for="adminEmail" class="form-label">Email Admin</label>
                  <input type="email" class="form-control" id="adminEmail" name="email" autocomplete="username" placeholder="admin@rumahsakit.com" required>
                </div>
                <div class="mb-3">
                  <label for="adminPassword" class="form-label">Kata Sandi</label>
                  <input type="password" class="form-control" id="adminPassword" name="password" autocomplete="current-password" minlength="6" placeholder="••••••••" required>
                </div>
                <div class="d-flex justify-content-between align-items-center">
                  <small class="text-muted">Gunakan kredensial admin yang terdaftar.</small>
                  <button class="btn btn-primary" type="submit">Masuk</button>
                </div>
              </form>
            </div>
          </div>
        </div>
      </div>
    <?php elseif (!$patients): ?>
      <div class="card glass-card shadow-sm border-0">
        <div class="card-body">
          <div class="d-flex align-items-start gap-3">
            <div class="admin-empty-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24">
                <path d="M21 15V6a2 2 0 00-2-2H9L7 2H3a2 2 0 00-2 2v11a2 2 0 002 2h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M16 19h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                <path d="M19 16v6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
              </svg>
            </div>
            <div>
              <h2 class="h5 fw-bold mb-1">Belum ada data pasien</h2>
              <p class="text-muted mb-0">Data pasien akan muncul setelah pasien melakukan pendaftaran.</p>
            </div>
          </div>
        </div>
      </div>
    <?php else: ?>
      <div class="row g-4">
        <div class="col-12">
          <div class="card glass-card shadow-sm border-0 admin-notif-card" id="adminNotifikasi">
            <div class="card-body">
              <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0">Notifikasi</h3>
                <div class="d-flex align-items-center gap-2">
                  <button class="btn btn-outline-secondary btn-sm" type="button" id="enableDesktopNotif"
                          data-print-last-id="<?= (int)$printRequestLatestUnreadId ?>"
                          data-register-last-id="<?= (int)$registerNotifLatestUnreadId ?>"
                          data-verify-last-id="<?= (int)$verifyNotifLatestUnreadId ?>">Aktifkan Notifikasi PC</button>
                  <?php if ($notificationNewCount > 0): ?>
                    <span id="printRequestBadge" class="badge admin-notif-badge admin-notif-badge--active"><?= number_format($notificationNewCount, 0, ',', '.') ?> baru</span>
                  <?php else: ?>
                    <span id="printRequestBadge" class="badge admin-notif-badge admin-notif-badge--idle">0 baru</span>
                  <?php endif; ?>
                </div>
              </div>

              <div class="small text-muted mb-3">
                Pendaftaran: <span id="notifRegisterCount"><?= number_format($registerNotifNewCount, 0, ',', '.') ?></span>
                •
                Cetak: <span id="notifPrintCount"><?= number_format($printRequestNewCount, 0, ',', '.') ?></span>
                •
                Verifikasi: <span id="notifVerifyCount"><?= number_format($verifyNotifNewCount, 0, ',', '.') ?></span>
              </div>

              <p class="text-muted small mb-0 <?= $notifications ? 'd-none' : '' ?>" id="notifEmpty">Belum ada notifikasi.</p>
              <div class="list-group list-group-flush admin-notif-list <?= $notifications ? '' : 'd-none' ?>" id="notifList">
                <?php foreach ($notifications as $notif): ?>
                  <?php
                      $rowClass = $notif['is_new'] ? 'fw-semibold' : '';
                      $isRegister = $notif['type'] === 'register';
                      $isVerify = $notif['type'] === 'verify';
                      $jenisLabel = 'Resume Medis';
                      if ($notif['type'] === 'print' && ($notif['print_jenis'] ?? '') !== '') {
                        $jenisLabel = jenis_label((string)($notif['print_jenis'] ?? ''));
                      } else {
                        $jenisLabel = request_label((string)($notif['request_raw'] ?? ''));
                      }
                      if ($isRegister) {
                        $meta = 'Pendaftaran baru (' . $jenisLabel . ')';
                      } elseif ($isVerify) {
                        $meta = 'Pengajuan verifikasi (' . $jenisLabel . ')';
                      } else {
                        $meta = 'Permintaan cetak (' . $jenisLabel . ')';
                      }
                      $notifType = in_array((string)$notif['type'], ['register', 'print', 'verify'], true) ? (string)$notif['type'] : '';
                    $notifId = (int)($notif['id'] ?? 0);
                    $berkasUrl = 'admin_berkas.php?pasien_id=' . (int)$notif['pasien_id'];
                      if ($notifType !== '' && $notifId > 0) {
                      $berkasUrl .= '&notif_type=' . rawurlencode($notifType) . '&notif_id=' . $notifId;
                    }
                    $deleteNotifFormId = 'deleteNotifForm' . $notifType . $notifId;
                    $confirmDeleteNotif = 'Hapus notifikasi ini?';
                    $confirmDeleteNotifJson = htmlspecialchars(json_encode($confirmDeleteNotif, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                  ?>
                  <div class="list-group-item admin-notif-item d-flex flex-wrap justify-content-between align-items-start gap-2">
                    <div class="me-auto">
                      <div class="<?= $rowClass ?>"><?= htmlspecialchars((string)$notif['name'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div class="small text-muted"><?= htmlspecialchars((string)$meta, ENT_QUOTES, 'UTF-8') ?> • <?= htmlspecialchars((string)$notif['requested_at'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="btn-group btn-group-sm admin-notif-actions" role="group" aria-label="Aksi notifikasi">
                      <a class="btn btn-outline-info" href="<?= htmlspecialchars($berkasUrl, ENT_QUOTES, 'UTF-8') ?>">Berkas</a>
                      <button class="btn btn-outline-danger" type="submit" form="<?= htmlspecialchars($deleteNotifFormId, ENT_QUOTES, 'UTF-8') ?>" onclick="return confirm(<?= $confirmDeleteNotifJson ?>);">Hapus</button>
                    </div>
                    <form id="<?= htmlspecialchars($deleteNotifFormId, ENT_QUOTES, 'UTF-8') ?>" method="post" class="d-none">
                      <input type="hidden" name="action" value="delete_notification">
                      <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="notif_type" value="<?= htmlspecialchars($notifType, ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="notif_id" value="<?= $notifId ?>">
                    </form>
                  </div>
                <?php endforeach; ?>
              </div>

              <div class="d-flex flex-wrap gap-2 mt-3">
                <form method="post" class="m-0 <?= $notificationNewCount > 0 ? '' : 'd-none' ?>" id="notifMarkReadForm">
                  <input type="hidden" name="action" value="mark_print_read">
                  <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
                  <button class="btn btn-outline-secondary btn-sm" type="submit">Tandai semua dibaca</button>
                </form>
                <?php
                  $confirmClearNotif = 'Bersihkan semua notifikasi (pendaftaran & cetak)? Riwayat notifikasi akan dihapus.';
                  $confirmClearNotifJson = htmlspecialchars(json_encode($confirmClearNotif, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                ?>
                <form method="post" class="m-0" onsubmit="return confirm(<?= $confirmClearNotifJson ?>);">
                  <input type="hidden" name="action" value="clear_print_requests">
                  <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
                  <button class="btn btn-outline-danger btn-sm" type="submit">Bersihkan Notifikasi</button>
                </form>
              </div>
            </div>
          </div>
        </div>

        <div class="col-12">
          <div class="card glass-card shadow-sm border-0 admin-dashboardbar">
            <div class="card-body admin-dashboardbar__body">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                  <span class="badge mb-2">Dashboard</span>
                  <h2 class="h5 fw-bold mb-1">Halo, <?= htmlspecialchars((string)$adminSession['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                  <p class="text-muted mb-0">Gunakan pencarian untuk menemukan pasien dengan cepat.</p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                  <a class="btn btn-light btn-sm" href="#patientTable">Data Pasien</a>
                  <a class="btn btn-outline-secondary btn-sm" href="#adminNotifikasi">Notifikasi</a>
                  <a class="btn btn-success btn-sm" href="<?= htmlspecialchars($excelEditUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Buka Tabel Excel</a>
                </div>
              </div>

              <div class="row g-2 mt-2">
                <div class="col-12">
                  <div class="admin-metric">
                    <div class="admin-metric-icon tone-primary" aria-hidden="true">
                      <svg viewBox="0 0 24 24">
                        <path d="M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        <circle cx="9" cy="7" r="4" fill="none" stroke="currentColor" stroke-width="2"/>
                        <path d="M22 21v-2a4 4 0 00-3-3.87" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        <path d="M16 3.13a4 4 0 010 7.75" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                      </svg>
                    </div>
                    <div>
                      <div class="admin-metric-label">Total Pasien</div>
                      <div class="admin-metric-value"><span id="patientTotalValue"><?= number_format($patientTotal, 0, ',', '.') ?></span></div>
                      <div class="admin-metric-sub text-muted">Terakhir daftar: <span id="latestRegistered"><?= htmlspecialchars((string)$latestRegistered, ENT_QUOTES, 'UTF-8') ?></span></div>
                    </div>
                  </div>
                </div>

                <?php $metricsHidden = $suratMetrics ? '' : 'd-none'; ?>
                <div class="col-12 <?= $metricsHidden ?>" id="suratMetricsWrapper">
                  <div class="admin-metric-grid" id="suratMetricsGrid">
                    <?php foreach ($suratMetrics as $metric): ?>
                      <div class="admin-metric compact">
                        <div class="admin-metric-icon <?= htmlspecialchars($metric['tone'], ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true">
                          <?= $metric['icon'] ?>
                        </div>
                        <div>
                          <div class="admin-metric-label"><?= htmlspecialchars($metric['label'], ENT_QUOTES, 'UTF-8') ?></div>
                          <div class="admin-metric-value"><?= number_format((int)$metric['count'], 0, ',', '.') ?></div>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-12">
          <div class="card glass-card shadow-sm border-0">
            <div class="card-body">
              <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
                <div>
                  <h2 class="h5 fw-bold mb-1">Data Pasien</h2>
                  <p class="text-muted mb-0 small">Ketik no. urut, no. RM, nama, NIK, email, atau alamat untuk mencari.</p>
                </div>

                <div class="admin-table-controls d-flex align-items-center gap-2">
                  <div class="admin-search input-group input-group-sm">
                    <span class="input-group-text">
                      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/>
                        <path d="M20 20l-3.5-3.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                      </svg>
                    </span>
                    <input id="patientSearch" type="search" class="form-control" placeholder="Cari pasien..." autocomplete="off">
                  </div>
                  <span class="admin-count-pill">
                    <span id="patientVisible"><?= number_format($patientTotal, 0, ',', '.') ?>/<?= number_format($patientTotal, 0, ',', '.') ?></span>
                  </span>
                  <?php
                    $confirmResetAuto = 'Reset auto increment nomor urut pasien? Nomor lama tetap, nomor baru lanjut dari terakhir.';
                    $confirmResetAutoJson = htmlspecialchars(json_encode($confirmResetAuto, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                  ?>
                  <form method="post" class="m-0" onsubmit="return confirm(<?= $confirmResetAutoJson ?>);">
                    <input type="hidden" name="action" value="reset_pasien_auto_increment">
                    <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
                    <button class="btn btn-outline-warning btn-sm" type="submit">Reset No. Urut</button>
                  </form>
                </div>
              </div>

              <div class="table-responsive admin-table admin-table--stack">
                <table id="patientTable" class="table table-hover table-sm align-middle mb-0">
                  <thead>
                        <tr>
                      <th class="text-nowrap d-none d-md-table-cell">#</th>
                      <th class="text-nowrap">No. Urut</th>
                      <th class="text-nowrap">No. RM</th>
                          <th>Nama</th>
                          <th class="text-nowrap d-none d-lg-table-cell">TTL</th>
                          <th class="text-nowrap d-none d-xl-table-cell">NIK</th>
                          <th class="d-none d-xl-table-cell">Alamat</th>
                          <th class="text-nowrap">Jenis Surat</th>
                          <th class="text-nowrap col-email">Email</th>
                          <th class="text-nowrap col-terdaftar">Terdaftar</th>
                          <th class="text-nowrap">Aksi</th>
                        </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($patients as $index => $patient): ?>
	                      <?php
	                        $requestRaw = (string)($patient['request_raw'] ?? '');
	                        $badgeClass = $requestRaw === 'surat kematian' ? 'text-bg-danger' : 'text-bg-primary';
	                        $requestNote = trim((string)($patient['request_note'] ?? ''));
	                        $showRequestNote = $requestRaw === 'lain lain' && $requestNote !== '';
	                        $pengajuanStatus = (string)($patient['pengajuan_status'] ?? '');
	                        $berkas = $patient['berkas'] ?? null;
	                        $berkasCount = 0;
	                        if (is_array($berkas)) {
	                          foreach ($berkas as $uploaded) {
	                            $berkasCount += (int)$uploaded > 0 ? 1 : 0;
	                          }
	                        }
	                        $berkasLabel = 'Berkas: Belum ada';
	                        $berkasBadgeClass = 'text-bg-secondary';
	                        if ($berkasCount > 0 && $berkasCount < 4) {
	                          $berkasLabel = 'Berkas: Sebagian';
	                          $berkasBadgeClass = 'text-bg-warning';
	                        } elseif ($berkasCount === 4) {
	                          $berkasLabel = 'Berkas: Lengkap';
	                          $berkasBadgeClass = 'text-bg-success';
	                        }
	                        $pengajuanLabel = 'Belum diajukan';
                        $pengajuanBadgeClass = 'text-bg-secondary';
                        if ($pengajuanStatus === 'diajukan') {
                          $pengajuanLabel = 'Menunggu';
                          $pengajuanBadgeClass = 'text-bg-warning';
                        } elseif ($pengajuanStatus === 'diproses') {
                          $pengajuanLabel = 'Diproses';
                          $pengajuanBadgeClass = 'text-bg-info';
                        } elseif ($pengajuanStatus === 'siap_cetak') {
                          $pengajuanLabel = 'Siap cetak';
                          $pengajuanBadgeClass = 'text-bg-success';
                        } elseif ($pengajuanStatus === 'ditolak') {
                          $pengajuanLabel = 'Ditolak';
                          $pengajuanBadgeClass = 'text-bg-danger';
                        }
                      ?>
                      <tr>
                        <td class="text-nowrap d-none d-md-table-cell" data-label="#"><?= $index + 1 ?></td>
                        <td class="text-nowrap font-monospace" data-label="No. Urut"><?= htmlspecialchars((string)($patient['submission_number'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-nowrap font-monospace" data-label="No. RM"><?= htmlspecialchars((string)($patient['mrn'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td data-label="Nama"><?= htmlspecialchars((string)$patient['name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-nowrap d-none d-lg-table-cell" data-label="TTL"><?= htmlspecialchars((string)$patient['birth'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-nowrap font-monospace d-none d-xl-table-cell" data-label="NIK"><?= htmlspecialchars((string)$patient['nik'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="d-none d-xl-table-cell" data-label="Alamat"><?= htmlspecialchars((string)$patient['address'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-nowrap" data-label="Jenis Surat">
                          <span class="badge <?= htmlspecialchars($badgeClass, ENT_QUOTES, 'UTF-8') ?> admin-badge"><?= htmlspecialchars((string)$patient['request'], ENT_QUOTES, 'UTF-8') ?></span>
                          <?php if ($showRequestNote): ?>
                            <div class="admin-request-note" title="<?= htmlspecialchars($requestNote, ENT_QUOTES, 'UTF-8') ?>">
                              <span class="admin-request-note__label">Catatan:</span>
                              <span class="admin-request-note__text"><?= htmlspecialchars($requestNote, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                          <?php endif; ?>
                          <div class="mt-1">
                            <span class="badge <?= htmlspecialchars($pengajuanBadgeClass, ENT_QUOTES, 'UTF-8') ?> admin-badge"><?= htmlspecialchars($pengajuanLabel, ENT_QUOTES, 'UTF-8') ?></span>
                          </div>
                          <div class="mt-1">
                            <span class="badge <?= htmlspecialchars($berkasBadgeClass, ENT_QUOTES, 'UTF-8') ?> admin-badge"><?= htmlspecialchars($berkasLabel, ENT_QUOTES, 'UTF-8') ?></span>
                          </div>
                        </td>
                        <td class="text-nowrap col-email" data-label="Email"><?= htmlspecialchars((string)$patient['email'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="text-nowrap col-terdaftar" data-label="Terdaftar"><?= htmlspecialchars((string)$patient['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
		                        <td class="admin-action-cell" data-label="Aksi">
                            <?php
                              $deleteFormId = 'deletePatientForm' . (int)$patient['id'];
                              $confirmDelete = 'Hapus pasien "' . (string)$patient['name'] . '"? Data terkait (login, form surat, permintaan cetak) juga akan terhapus.';
                              $confirmDeleteJson = htmlspecialchars(json_encode($confirmDelete, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                            ?>
		                          <div class="btn-group btn-group-sm" role="group" aria-label="Aksi surat">
		                            <a class="btn btn-outline-info" href="admin_berkas.php?pasien_id=<?= (int)$patient['id'] ?>" title="Lihat berkas pernyataan">Berkas</a>
		                              <button class="btn btn-outline-danger" type="submit" form="<?= htmlspecialchars($deleteFormId, ENT_QUOTES, 'UTF-8') ?>" onclick="return confirm(<?= $confirmDeleteJson ?>);" title="Hapus pasien">Hapus</button>
		                          </div>
                            <form id="<?= htmlspecialchars($deleteFormId, ENT_QUOTES, 'UTF-8') ?>" method="post" class="d-none">
                              <input type="hidden" name="action" value="delete_patient">
                              <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="pasien_id" value="<?= (int)$patient['id'] ?>">
                            </form>
	                        </td>
	                      </tr>
	                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>
    <?php endif; ?>

  </div>

  <?php if ($adminSession && $patients): ?>
    <script>
      (() => {
        const input = document.getElementById('patientSearch');
        const table = document.getElementById('patientTable');
        const counter = document.getElementById('patientVisible');
        if (!input || !table) return;

        const update = () => {
          const rows = Array.from(table.querySelectorAll('tbody tr'));
          const total = rows.length;
          const query = (input.value || '').trim().toLowerCase();
          let visible = 0;
          for (const row of rows) {
            const text = (row.textContent || '').toLowerCase();
            const show = query === '' || text.includes(query);
            row.style.display = show ? '' : 'none';
            if (show) visible += 1;
          }
          if (counter) counter.textContent = `${visible}/${total}`;
        };

        input.addEventListener('input', update);
        window.__adminUpdatePatientFilter = update;
        update();
      })();
    </script>
  <?php endif; ?>

  <?php if ($adminSession): ?>
    <script>
      (() => {
        const badge = document.getElementById('printRequestBadge');
        const enableBtn = document.getElementById('enableDesktopNotif');
        const notifList = document.getElementById('notifList');
        const notifEmpty = document.getElementById('notifEmpty');
        const notifRegisterCount = document.getElementById('notifRegisterCount');
        const notifPrintCount = document.getElementById('notifPrintCount');
        const notifVerifyCount = document.getElementById('notifVerifyCount');
        const notifMarkReadForm = document.getElementById('notifMarkReadForm');
        const patientTable = document.getElementById('patientTable');
        const patientTbody = patientTable ? patientTable.querySelector('tbody') : null;
        const patientTotalValue = document.getElementById('patientTotalValue');
        const latestRegisteredEl = document.getElementById('latestRegistered');
        const suratMetricsWrapper = document.getElementById('suratMetricsWrapper');
        const suratMetricsGrid = document.getElementById('suratMetricsGrid');
        const csrfAdmin = <?= json_encode($csrfAdmin, JSON_UNESCAPED_UNICODE) ?>;
        if (!badge || !enableBtn) return;

        let lastNotifiedPrintId = Number(enableBtn.dataset.printLastId || 0);
        let lastNotifiedRegisterId = Number(enableBtn.dataset.registerLastId || 0);
        let lastNotifiedVerifyId = Number(enableBtn.dataset.verifyLastId || 0);

        const setBadge = (count) => {
          const number = Number.isFinite(count) ? count : 0;
          badge.textContent = number > 0 ? `${number} baru` : '0 baru';
          badge.classList.toggle('admin-notif-badge--active', number > 0);
          badge.classList.toggle('admin-notif-badge--idle', number === 0);
        };

        const showToast = (message) => {
          let alertEl = document.getElementById('pcNotifAlert');
          if (!alertEl) {
            alertEl = document.createElement('div');
            alertEl.id = 'pcNotifAlert';
            alertEl.className = 'alert alert-info shadow position-fixed top-0 end-0 m-3';
            alertEl.style.zIndex = '1080';
            alertEl.style.maxWidth = '420px';
            alertEl.innerHTML = `
              <div class="d-flex gap-2 align-items-start">
                <div id="pcNotifAlertText" class="small"></div>
                <button type="button" class="btn-close ms-auto" aria-label="Close"></button>
              </div>
            `;
            document.body.appendChild(alertEl);
            const closeBtn = alertEl.querySelector('.btn-close');
            if (closeBtn) {
              closeBtn.addEventListener('click', () => alertEl.remove());
            }
          }

          const textEl = alertEl.querySelector('#pcNotifAlertText');
          if (textEl) textEl.textContent = message;

          clearTimeout(window.__pcNotifTimeout);
          window.__pcNotifTimeout = setTimeout(() => {
            const el = document.getElementById('pcNotifAlert');
            if (el) el.remove();
          }, 7000);
        };

        const formatNumber = (value) => {
          const num = Number.isFinite(value) ? value : 0;
          return num.toLocaleString('id-ID');
        };

        const metricIcons = {
          resume:
            '<svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M14 2v6h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>',
          kematian:
            '<svg viewBox="0 0 24 24"><path d="M12 2l9 4.5v6c0 5-3.8 9.7-9 9.7S3 17.5 3 12.5v-6z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 12h6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>',
          asuransi:
            '<svg viewBox="0 0 24 24"><path d="M12 2l7 3v6c0 4.5-3 8.5-7 9.7-4-1.2-7-5.2-7-9.7V5z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M9 12l2 2 4-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
          jasa_rahaja:
            '<svg viewBox="0 0 24 24"><path d="M3 12h4l2-4 4 8 2-4h4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
          lain_lain:
            '<svg viewBox="0 0 24 24"><circle cx="5" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="19" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="2"/></svg>'
        };

        const renderMetrics = (metrics) => {
          if (!suratMetricsWrapper || !suratMetricsGrid) return;
          const list = Array.isArray(metrics)
            ? metrics.filter((metric) => Number(metric && metric.count ? metric.count : 0) > 0)
            : [];
          suratMetricsGrid.innerHTML = '';
          if (list.length === 0) {
            suratMetricsWrapper.classList.add('d-none');
            return;
          }
          for (const metric of list) {
            const card = document.createElement('div');
            card.className = 'admin-metric compact';

            const icon = document.createElement('div');
            icon.className = `admin-metric-icon ${metric.tone || ''}`;
            icon.setAttribute('aria-hidden', 'true');
            icon.innerHTML = metricIcons[metric.key] || metricIcons.resume;

            const info = document.createElement('div');
            const label = document.createElement('div');
            label.className = 'admin-metric-label';
            label.textContent = metric.label || '-';

            const value = document.createElement('div');
            value.className = 'admin-metric-value';
            value.textContent = formatNumber(Number(metric.count || 0));

            info.appendChild(label);
            info.appendChild(value);
            card.appendChild(icon);
            card.appendChild(info);
            suratMetricsGrid.appendChild(card);
          }
          suratMetricsWrapper.classList.remove('d-none');
        };

        const jenisLabelFromRequest = (raw) => {
          const normalized = String(raw || '').trim().toLowerCase();
          if (normalized === 'surat kematian') return 'Surat Kematian';
          if (normalized === 'asuransi') return 'Asuransi';
          if (normalized === 'jasa rahaja') return 'Jasa Rahaja';
          if (normalized === 'lain lain') return 'Lain-Lain';
          return 'Resume Medis';
        };

        const jenisLabelFromJenis = (jenis) => {
          const normalized = String(jenis || '').trim().toLowerCase();
          if (normalized === 'death') return 'Surat Kematian';
          if (normalized === 'asuransi') return 'Asuransi';
          if (normalized === 'jasa_rahaja' || normalized === 'jasa rahaja') return 'Jasa Rahaja';
          return 'Resume Medis';
        };

        const createCell = (label, value, className) => {
          const td = document.createElement('td');
          if (label) td.dataset.label = label;
          if (className) td.className = className;
          const safeValue = value === null || value === undefined || value === '' ? '-' : String(value);
          td.textContent = safeValue;
          return td;
        };

        const createBadge = (className, text) => {
          const span = document.createElement('span');
          span.className = `badge ${className || 'text-bg-secondary'} admin-badge`;
          span.textContent = text || '-';
          return span;
        };

        const renderPatients = (patients) => {
          if (!patientTbody) return;
          const list = Array.isArray(patients) ? patients : [];
          patientTbody.innerHTML = '';

          for (let index = 0; index < list.length; index += 1) {
            const patient = list[index] || {};
            const tr = document.createElement('tr');

            const indexCell = createCell('#', String(index + 1), 'text-nowrap d-none d-md-table-cell');
            const submissionCell = createCell('No. Urut', patient.submissionNumber || '-', 'text-nowrap font-monospace');
            const mrnCell = createCell('No. RM', patient.mrn || '-', 'text-nowrap font-monospace');
            const nameCell = createCell('Nama', patient.name || '-');
            const birthCell = createCell('TTL', patient.birth || '-', 'text-nowrap d-none d-lg-table-cell');
            const nikCell = createCell('NIK', patient.nik || '-', 'text-nowrap font-monospace d-none d-xl-table-cell');
            const addressCell = createCell('Alamat', patient.address || '-', 'd-none d-xl-table-cell');

            const requestCell = document.createElement('td');
            requestCell.dataset.label = 'Jenis Surat';
            requestCell.className = 'text-nowrap';
            requestCell.appendChild(createBadge(patient.requestBadgeClass, patient.requestLabel));

            if (patient.showRequestNote && patient.requestNote) {
              const note = document.createElement('div');
              note.className = 'admin-request-note';
              note.title = patient.requestNote;
              const noteLabel = document.createElement('span');
              noteLabel.className = 'admin-request-note__label';
              noteLabel.textContent = 'Catatan:';
              const noteText = document.createElement('span');
              noteText.className = 'admin-request-note__text';
              noteText.textContent = patient.requestNote;
              note.appendChild(noteLabel);
              note.appendChild(noteText);
              requestCell.appendChild(note);
            }

            const pengajuanWrap = document.createElement('div');
            pengajuanWrap.className = 'mt-1';
            pengajuanWrap.appendChild(createBadge(patient.pengajuanBadgeClass, patient.pengajuanLabel));
            requestCell.appendChild(pengajuanWrap);

            const berkasWrap = document.createElement('div');
            berkasWrap.className = 'mt-1';
            berkasWrap.appendChild(createBadge(patient.berkasBadgeClass, patient.berkasLabel));
            requestCell.appendChild(berkasWrap);

            const emailCell = createCell('Email', patient.email || '-', 'text-nowrap col-email');
            const createdCell = createCell('Terdaftar', patient.createdAt || '-', 'text-nowrap col-terdaftar');

            const actionCell = document.createElement('td');
            actionCell.className = 'admin-action-cell';
            actionCell.dataset.label = 'Aksi';

            const btnGroup = document.createElement('div');
            btnGroup.className = 'btn-group btn-group-sm';
            btnGroup.setAttribute('role', 'group');
            btnGroup.setAttribute('aria-label', 'Aksi surat');

            const berkasBtn = document.createElement('a');
            berkasBtn.className = 'btn btn-outline-info';
            berkasBtn.href = `admin_berkas.php?pasien_id=${encodeURIComponent(patient.id || 0)}`;
            berkasBtn.title = 'Lihat berkas pernyataan';
            berkasBtn.textContent = 'Berkas';

            const deleteFormId = `deletePatientForm${patient.id || index}`;
            const deleteBtn = document.createElement('button');
            deleteBtn.className = 'btn btn-outline-danger';
            deleteBtn.type = 'submit';
            deleteBtn.setAttribute('form', deleteFormId);
            deleteBtn.title = 'Hapus pasien';
            deleteBtn.textContent = 'Hapus';

            const confirmText =
              `Hapus pasien "${patient.name || 'Pasien'}"? ` +
              'Data terkait (login, form surat, permintaan cetak) juga akan terhapus.';
            deleteBtn.addEventListener('click', (event) => {
              if (!window.confirm(confirmText)) {
                event.preventDefault();
              }
            });

            btnGroup.appendChild(berkasBtn);
            btnGroup.appendChild(deleteBtn);
            actionCell.appendChild(btnGroup);

            const deleteForm = document.createElement('form');
            deleteForm.id = deleteFormId;
            deleteForm.method = 'post';
            deleteForm.className = 'd-none';
            deleteForm.innerHTML = `
              <input type="hidden" name="action" value="delete_patient">
              <input type="hidden" name="csrf_admin" value="${csrfAdmin}">
              <input type="hidden" name="pasien_id" value="${patient.id || 0}">
            `;
            actionCell.appendChild(deleteForm);

            tr.appendChild(indexCell);
            tr.appendChild(submissionCell);
            tr.appendChild(mrnCell);
            tr.appendChild(nameCell);
            tr.appendChild(birthCell);
            tr.appendChild(nikCell);
            tr.appendChild(addressCell);
            tr.appendChild(requestCell);
            tr.appendChild(emailCell);
            tr.appendChild(createdCell);
            tr.appendChild(actionCell);

            patientTbody.appendChild(tr);
          }

          if (typeof window.__adminUpdatePatientFilter === 'function') {
            window.__adminUpdatePatientFilter();
          }
        };

        let patientPolling = false;
        const pollPatients = async () => {
          if (patientPolling || !patientTbody) return;
          patientPolling = true;
          try {
            const response = await fetch('admin_patients.php', { cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            if (!data || !data.success) return;

            if (patientTotalValue) {
              patientTotalValue.textContent = formatNumber(Number(data.patientTotal || 0));
            }
            if (latestRegisteredEl) {
              latestRegisteredEl.textContent = data.latestRegistered || '-';
            }
            renderMetrics(data.metrics || []);
            renderPatients(data.patients || []);
          } catch (e) {
            // abaikan
          } finally {
            patientPolling = false;
          }
        };

        const createNotifItem = (item) => {
          const wrapper = document.createElement('div');
          wrapper.className = 'list-group-item admin-notif-item d-flex flex-wrap justify-content-between align-items-start gap-2';

          const textWrap = document.createElement('div');
          textWrap.className = 'me-auto';

          const nameEl = document.createElement('div');
          if (item && item.isNew) {
            nameEl.classList.add('fw-semibold');
          }
          nameEl.textContent = item && item.name ? item.name : '-';

          const metaEl = document.createElement('div');
          metaEl.className = 'small text-muted';
          const isRegister = item && item.type === 'register';
          const isVerify = item && item.type === 'verify';
          const jenisLabel = (isRegister || isVerify)
            ? jenisLabelFromRequest(item ? item.requestRaw : '')
            : jenisLabelFromJenis(item ? item.printJenis : '');
          const meta = isRegister
            ? `Pendaftaran baru (${jenisLabel})`
            : (isVerify ? `Pengajuan verifikasi (${jenisLabel})` : `Permintaan cetak (${jenisLabel})`);
          const requestedAt = item && item.requestedAt ? item.requestedAt : '-';
          metaEl.textContent = `${meta} • ${requestedAt}`;

          textWrap.appendChild(nameEl);
          textWrap.appendChild(metaEl);

          const actions = document.createElement('div');
          actions.className = 'btn-group btn-group-sm admin-notif-actions';
          actions.setAttribute('role', 'group');
          actions.setAttribute('aria-label', 'Aksi notifikasi');

          const pasienId = item && item.pasienId ? item.pasienId : 0;
          let berkasUrl = `admin_berkas.php?pasien_id=${encodeURIComponent(pasienId)}`;
          if (item && item.type && item.id) {
            berkasUrl += `&notif_type=${encodeURIComponent(item.type)}&notif_id=${encodeURIComponent(item.id)}`;
          }

          const berkasBtn = document.createElement('a');
          berkasBtn.className = 'btn btn-outline-info';
          berkasBtn.href = berkasUrl;
          berkasBtn.textContent = 'Berkas';

          const deleteFormId = `deleteNotifForm${item && item.type ? item.type : 'notif'}${item && item.id ? item.id : 0}`;
          const deleteBtn = document.createElement('button');
          deleteBtn.className = 'btn btn-outline-danger';
          deleteBtn.type = 'submit';
          deleteBtn.setAttribute('form', deleteFormId);
          deleteBtn.textContent = 'Hapus';
          deleteBtn.addEventListener('click', (event) => {
            if (!window.confirm('Hapus notifikasi ini?')) {
              event.preventDefault();
            }
          });

          const deleteForm = document.createElement('form');
          deleteForm.id = deleteFormId;
          deleteForm.method = 'post';
          deleteForm.className = 'd-none';
          deleteForm.innerHTML = `
            <input type="hidden" name="action" value="delete_notification">
            <input type="hidden" name="csrf_admin" value="${csrfAdmin}">
            <input type="hidden" name="notif_type" value="${item && item.type ? item.type : ''}">
            <input type="hidden" name="notif_id" value="${item && item.id ? item.id : 0}">
          `;

          actions.appendChild(berkasBtn);
          actions.appendChild(deleteBtn);

          wrapper.appendChild(textWrap);
          wrapper.appendChild(actions);
          wrapper.appendChild(deleteForm);
          return wrapper;
        };

        const renderNotifList = (items) => {
          if (!notifList || !notifEmpty) return;
          const data = Array.isArray(items) ? items : [];
          notifList.innerHTML = '';
          if (data.length === 0) {
            notifList.classList.add('d-none');
            notifEmpty.classList.remove('d-none');
            return;
          }
          for (const item of data) {
            notifList.appendChild(createNotifItem(item));
          }
          notifEmpty.classList.add('d-none');
          notifList.classList.remove('d-none');
        };

        const updateNotifCounts = (registerCount, printCount, verifyCount) => {
          if (notifRegisterCount) {
            notifRegisterCount.textContent = formatNumber(registerCount);
          }
          if (notifPrintCount) {
            notifPrintCount.textContent = formatNumber(printCount);
          }
          if (notifVerifyCount) {
            notifVerifyCount.textContent = formatNumber(verifyCount);
          }
        };

        const toggleMarkRead = (totalCount) => {
          if (!notifMarkReadForm) return;
          const hasUnread = Number.isFinite(totalCount) && totalCount > 0;
          notifMarkReadForm.classList.toggle('d-none', !hasUnread);
        };

        const updateEnableButton = () => {
          if (!('Notification' in window)) {
            enableBtn.textContent = 'Notifikasi tidak didukung';
            enableBtn.disabled = true;
            return;
          }
          const perm = Notification.permission;
          if (perm === 'granted') {
            enableBtn.textContent = 'Notifikasi Aktif';
            enableBtn.disabled = true;
          } else if (perm === 'denied') {
            enableBtn.textContent = 'Notifikasi Ditolak';
            enableBtn.disabled = true;
          } else {
            enableBtn.textContent = 'Aktifkan Notifikasi PC';
            enableBtn.disabled = false;
          }
        };

        updateEnableButton();

        enableBtn.addEventListener('click', async () => {
          if (!('Notification' in window)) return;
          try {
            const perm = await Notification.requestPermission();
            updateEnableButton();
            if (perm === 'granted') {
              showToast('Notifikasi PC berhasil diaktifkan.');
            }
          } catch (e) {
            // abaikan
          }
        });

        let lastPatientPoll = 0;
        const poll = async () => {
          try {
            const response = await fetch('admin_notify.php', { cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            if (!data || !data.success) return;

            const unreadCount = Number(data.unreadCount || 0);
            setBadge(unreadCount);
            updateNotifCounts(
              Number(data.register && data.register.unreadCount ? data.register.unreadCount : 0),
              Number(data.print && data.print.unreadCount ? data.print.unreadCount : 0),
              Number(data.verify && data.verify.unreadCount ? data.verify.unreadCount : 0)
            );
            renderNotifList(data.notifications || []);
            toggleMarkRead(unreadCount);

            const latestRegister = (data.register && data.register.latest) ? data.register.latest : null;
            const latestRegisterId = latestRegister && latestRegister.id ? Number(latestRegister.id) : 0;
            if (latestRegisterId > lastNotifiedRegisterId) {
              const jenisLabel = jenisLabelFromRequest(latestRegister.requestRaw);
              const msg = `Pendaftaran baru: ${latestRegister.name || 'Pasien'} (${jenisLabel}).`;
              showToast(msg);

              if (('Notification' in window) && Notification.permission === 'granted') {
                try {
                  const n = new Notification('Pendaftaran Baru', { body: msg });
                  n.onclick = () => {
                    window.focus();
                  };
                } catch (e) {
                  // abaikan
                }
              }
              lastNotifiedRegisterId = latestRegisterId;
            }

            const latestVerify = (data.verify && data.verify.latest) ? data.verify.latest : null;
            const latestVerifyId = latestVerify && latestVerify.id ? Number(latestVerify.id) : 0;
            if (latestVerifyId > lastNotifiedVerifyId) {
              const jenisLabel = jenisLabelFromRequest(latestVerify.requestRaw);
              const msg = `Pengajuan verifikasi baru: ${latestVerify.name || 'Pasien'} (${jenisLabel}).`;
              showToast(msg);

              if (('Notification' in window) && Notification.permission === 'granted') {
                try {
                  const n = new Notification('Pengajuan Verifikasi Baru', { body: msg });
                  n.onclick = () => {
                    window.focus();
                  };
                } catch (e) {
                  // abaikan
                }
              }
              lastNotifiedVerifyId = latestVerifyId;
            }

            const latestPrint = (data.print && data.print.latest) ? data.print.latest : null;
            const latestPrintId = latestPrint && latestPrint.id ? Number(latestPrint.id) : 0;
            if (latestPrintId > lastNotifiedPrintId) {
              const jenisLabel = jenisLabelFromJenis(latestPrint.jenis);
              const msg = `Permintaan cetak baru: ${latestPrint.name || 'Pasien'} (${jenisLabel}).`;
              showToast(msg);

              if (('Notification' in window) && Notification.permission === 'granted') {
                try {
                  const n = new Notification('Permintaan Cetak Baru', { body: msg });
                  n.onclick = () => {
                    window.focus();
                  };
                } catch (e) {
                  // abaikan
                }
              }
              lastNotifiedPrintId = latestPrintId;
            }
            const now = Date.now();
            if (now - lastPatientPoll >= 5000) {
              lastPatientPoll = now;
              pollPatients();
            }
          } catch (e) {
            // abaikan
          }
        };

        setInterval(poll, 3000);
        pollPatients();
        poll();
      })();
    </script>
  <?php endif; ?>
  <script src="Style/script.js?v=<?= $scriptVersion ?>"></script>
</body>
</html>
