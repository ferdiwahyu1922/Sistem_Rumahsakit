<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

function respond(bool $success, string $message = '', array $extra = []): void
{
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(false, 'Metode tidak diizinkan.');
}

$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];

try {
    $db = get_db_connection();
} catch (Throwable $e) {
    respond(false, 'Gagal koneksi ke database.');
}

try {
    switch ($action) {
        case 'register':
            register($db, $input);
            break;
        case 'login':
            login($db, $input);
            break;
        default:
            respond(false, 'Aksi tidak dikenal.');
    }
} catch (Throwable $e) {
    respond(false, 'Terjadi kesalahan server.');
}

function register(mysqli $db, array $data): void
{
    $nama = trim($data['name'] ?? '');
    $ttl = trim($data['birth'] ?? '');
    $gender = trim($data['gender'] ?? '');
    $nik = trim($data['nik'] ?? '');
    $noRekamMedis = trim((string)($data['mrn'] ?? ($data['no_rekam_medis'] ?? '')));
    $alamat = trim($data['address'] ?? '');
    $surat = trim(strtolower($data['request'] ?? ''));
    $suratCatatan = trim((string)($data['request_note'] ?? ($data['requestNote'] ?? '')));
    $suratCatatanLength = function_exists('mb_strlen') ? mb_strlen($suratCatatan, 'UTF-8') : strlen($suratCatatan);
    $email = trim(strtolower($data['email'] ?? ''));
    $telepon = trim($data['phone'] ?? '');
    $password = $data['password'] ?? '';

    if ($nama === '' || $ttl === '' || $gender === '' || $nik === '' || $alamat === '' || $surat === '' || $email === '' || $telepon === '' || $password === '') {
        respond(false, 'Lengkapi semua kolom.');
    }
    if (!in_array($gender, ['Laki-laki', 'Wanita'], true)) {
        respond(false, 'Jenis kelamin tidak valid.');
    }
    if (!preg_match('/^\d{16}$/', $nik)) {
        respond(false, 'NIK harus 16 digit.');
    }
    if ($noRekamMedis !== '' && (function_exists('mb_strlen') ? mb_strlen($noRekamMedis, 'UTF-8') : strlen($noRekamMedis)) > 20) {
        respond(false, 'No. RM maksimal 20 karakter.');
    }
    if ($noRekamMedis !== '' && !preg_match('/^[A-Za-z0-9\\s\\-\\/\\.]{1,20}$/', $noRekamMedis)) {
        respond(false, 'No. RM hanya boleh berisi huruf, angka, spasi, titik, garis miring, dan strip.');
    }
    if (!in_array($surat, ['resume medis', 'surat kematian', 'asuransi', 'jasa rahaja', 'lain lain'], true)) {
        respond(false, 'Jenis surat tidak valid.');
    }
    if ($surat === 'lain lain' && $suratCatatan === '') {
        respond(false, 'Catatan permintaan surat wajib diisi untuk opsi Lain-Lain.');
    }
    if ($surat === 'lain lain' && $suratCatatanLength > 300) {
        respond(false, 'Catatan permintaan surat maksimal 300 karakter.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(false, 'Email tidak valid.');
    }
    if (!preg_match('/^[0-9+\\s-]{8,20}$/', $telepon)) {
        respond(false, 'Nomor telepon tidak valid.');
    }
    if (strlen($password) < 6) {
        respond(false, 'Kata sandi minimal 6 karakter.');
    }

    try {
        ensure_pasien_table($db);
    } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
    }

    // Cek duplikasi email atau NIK
    if ($noRekamMedis !== '') {
        $stmt = $db->prepare('SELECT id FROM pasien WHERE email = ? OR nik = ? OR no_rekam_medis = ? LIMIT 1');
        $stmt->bind_param('sss', $email, $nik, $noRekamMedis);
    } else {
        $stmt = $db->prepare('SELECT id FROM pasien WHERE email = ? OR nik = ? LIMIT 1');
        $stmt->bind_param('ss', $email, $nik);
    }
    $stmt->execute();
    $stmt->store_result();
    if ($stmt->num_rows > 0) {
        $message = $noRekamMedis !== '' ? 'Email, NIK, atau No. RM sudah terdaftar.' : 'Email atau NIK sudah terdaftar.';
        respond(false, $message);
    }
    $stmt->close();

    try {
        $db->begin_transaction();
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $suratCatatan = $surat === 'lain lain' ? $suratCatatan : '';
        $noRekamMedisValue = $noRekamMedis !== '' ? $noRekamMedis : null;
        $stmt = $db->prepare('INSERT INTO pasien (nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, kata_sandi_hash, no_rekam_medis) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('sssssssssss', $nama, $ttl, $gender, $nik, $alamat, $surat, $suratCatatan, $email, $telepon, $hash, $noRekamMedisValue);
        $stmt->execute();
        $idBaru = (int)$stmt->insert_id;
        $stmt->close();

        $db->commit();

        try {
            ensure_notifikasi_pendaftaran_table($db);
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $notifStmt = $db->prepare('INSERT INTO notifikasi_pendaftaran (pasien_id, ip, agen_pengguna) VALUES (?, ?, ?)');
            $notifStmt->bind_param('iss', $idBaru, $ip, $ua);
            $notifStmt->execute();
            $notifStmt->close();
        } catch (Throwable $e) {
            // abaikan jika gagal notifikasi
        }

    } catch (Throwable $e) {
        try {
            $db->rollback();
        } catch (Throwable $e2) {
            // abaikan
        }
        respond(false, 'Terjadi kesalahan saat menyimpan data.');
    }

    $user = [
        'id' => $idBaru,
        'name' => $nama,
        'birth' => $ttl,
        'gender' => $gender,
        'nik' => $nik,
        'address' => $alamat,
        'request' => $surat,
        'requestLabel' => ucwords($surat),
        'requestNote' => $suratCatatan,
        'email' => $email,
        'phone' => $telepon
    ];

    respond(true, 'Pendaftaran berhasil.', ['user' => $user]);
}

function login(mysqli $db, array $data): void
{
    $email = trim(strtolower($data['email'] ?? ''));
    $password = $data['password'] ?? '';
    if ($email === '' || $password === '') {
        respond(false, 'Email dan kata sandi wajib diisi.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(false, 'Email tidak valid.');
    }

    try {
        ensure_pasien_table($db);
    } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
    }

    $stmt = $db->prepare('SELECT id, nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, kata_sandi_hash FROM pasien WHERE email = ? LIMIT 1');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();

    if (!$row || !password_verify($password, $row['kata_sandi_hash'])) {
        respond(false, 'Email atau kata sandi salah.');
    }

    $user = [/*  */
        'id' => (int)$row['id'],
        'name' => $row['nama'],
        'birth' => $row['tempat_tanggal_lahir'],
        'gender' => $row['jenis_kelamin'] ?? '',
        'nik' => $row['nik'],
        'address' => $row['alamat'],
        'request' => $row['surat_permintaan'],
        'requestLabel' => ucwords($row['surat_permintaan']),
        'requestNote' => $row['surat_permintaan_catatan'] ?? '',
        'email' => $row['email'],
        'phone' => $row['no_telepon'] ?? ''
    ];

    // Simpan sesi
    $_SESSION['user'] = $user;

    // Catat login
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $loginStmt = $db->prepare('INSERT INTO login (jenis_pengguna, pasien_id, admin_id, ip, agen_pengguna) VALUES (\'pasien\', ?, NULL, ?, ?)');
    $loginStmt->bind_param('iss', $user['id'], $ip, $userAgent);
    $loginStmt->execute();
    $loginStmt->close();

    respond(true, 'Login berhasil.', ['user' => $user]);
}
