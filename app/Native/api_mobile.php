<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gmail_mailer.php';

const TOKEN_TTL_DAYS = 30;

function respond(bool $success, string $message = '', array $extra = [], int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function read_input(): array
{
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : [];
    }
    return is_array($_POST) ? $_POST : [];
}

function get_auth_header(): string
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($headers as $key => $value) {
        if (strtolower((string)$key) === 'authorization') {
            return (string)$value;
        }
    }
    return (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
}

function get_bearer_token(): string
{
    $header = get_auth_header();
    if ($header !== '' && preg_match('/Bearer\\s+(\\S+)/i', $header, $matches)) {
        return $matches[1];
    }
    return '';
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

function issue_token(mysqli $db, string $userType, int $userId): array
{
    ensure_api_tokens_table($db);
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expiresAt = date('Y-m-d H:i:s', time() + (TOKEN_TTL_DAYS * 86400));
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

    $stmt = $db->prepare('INSERT INTO api_tokens (user_type, user_id, token_hash, expires_at, ip, agen_pengguna) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('sissss', $userType, $userId, $tokenHash, $expiresAt, $ip, $ua);
    $stmt->execute();
    $stmt->close();

    return ['token' => $token, 'expiresAt' => $expiresAt];
}

function require_auth(mysqli $db, string $requiredType = ''): array
{
    $token = get_bearer_token();
    if ($token === '') {
        $token = (string)($_GET['token'] ?? ($_POST['token'] ?? ''));
    }
    if ($token === '') {
        respond(false, 'Token tidak ditemukan.', [], 401);
    }

    ensure_api_tokens_table($db);
    $tokenHash = hash('sha256', $token);
    $stmt = $db->prepare('SELECT user_type, user_id, expires_at FROM api_tokens WHERE token_hash = ? LIMIT 1');
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        respond(false, 'Token tidak valid.', [], 401);
    }

    $expiresAt = (string)($row['expires_at'] ?? '');
    if ($expiresAt === '' || strtotime($expiresAt) <= time()) {
        $cleanup = $db->prepare('DELETE FROM api_tokens WHERE token_hash = ?');
        $cleanup->bind_param('s', $tokenHash);
        $cleanup->execute();
        $cleanup->close();
        respond(false, 'Token sudah kedaluwarsa.', [], 401);
    }

    $userType = (string)($row['user_type'] ?? '');
    $userId = (int)($row['user_id'] ?? 0);
    if ($requiredType !== '' && $userType !== $requiredType) {
        respond(false, 'Akses ditolak.', [], 403);
    }

    $update = $db->prepare('UPDATE api_tokens SET last_used_at = CURRENT_TIMESTAMP WHERE token_hash = ?');
    $update->bind_param('s', $tokenHash);
    $update->execute();
    $update->close();

    return [
        'type' => $userType,
        'id' => $userId
    ];
}

function load_pengajuan_surat(mysqli $db, int $pasienId, string $jenis): array
{
    if ($pasienId <= 0 || !in_array($jenis, ['resume', 'death', 'asuransi', 'jasa_rahaja'], true)) {
        return [];
    }
    try {
        ensure_pengajuan_surat_table($db);
    } catch (Throwable $e) {
        return [];
    }
    $stmt = $db->prepare('SELECT id, status, catatan, diminta_pada, diperbarui_pada, disetujui_pada FROM pengajuan_surat WHERE pasien_id = ? AND jenis = ? LIMIT 1');
    $stmt->bind_param('is', $pasienId, $jenis);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return is_array($row) ? $row : [];
}

function parse_ini_size(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    $unit = strtolower(substr($value, -1));
    $number = (float)$value;
    if (in_array($unit, ['g', 'm', 'k'], true)) {
        $number = (float)substr($value, 0, -1);
        if ($unit === 'g') {
            $number *= 1024 * 1024 * 1024;
        } elseif ($unit === 'm') {
            $number *= 1024 * 1024;
        } elseif ($unit === 'k') {
            $number *= 1024;
        }
    }
    return (int)round($number);
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

function effective_upload_limit(int $desired): int
{
    $uploadMax = parse_ini_size((string)ini_get('upload_max_filesize'));
    $postMax = parse_ini_size((string)ini_get('post_max_size'));
    $limit = $desired;
    if ($uploadMax > 0) {
        $limit = min($limit, $uploadMax);
    }
    if ($postMax > 0) {
        $limit = min($limit, $postMax);
    }
    return $limit;
}

function upload_error_message(int $code, string $limitLabel): string
{
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
        return 'Ukuran file terlalu besar. Maksimal ' . $limitLabel . '.';
    }
    if ($code === UPLOAD_ERR_NO_FILE) {
        return 'File belum dipilih.';
    }
    if ($code === UPLOAD_ERR_PARTIAL) {
        return 'Upload file belum selesai. Silakan ulangi.';
    }
    if ($code === UPLOAD_ERR_NO_TMP_DIR) {
        return 'Folder sementara tidak tersedia di server.';
    }
    if ($code === UPLOAD_ERR_CANT_WRITE) {
        return 'Server tidak bisa menulis file.';
    }
    if ($code === UPLOAD_ERR_EXTENSION) {
        return 'Upload dibatalkan oleh ekstensi server.';
    }
    return 'Gagal mengunggah file.';
}

function sanitize_filename(string $name): string
{
    $name = basename($name);
    $name = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $name);
    return $name !== '' ? $name : 'file';
}

function read_upload(array $file, array $allowedMime, int $maxSize, string $limitLabel): array
{
    $errorCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['error' => upload_error_message((int)$errorCode, $limitLabel)];
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        return ['error' => 'File kosong.'];
    }
    if ($size > $maxSize) {
        return ['error' => 'Ukuran file melebihi batas. Maksimal ' . $limitLabel . '.'];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['error' => 'File tidak valid.'];
    }

    $mime = '';
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmpName);
    } elseif (function_exists('mime_content_type')) {
        $mime = (string)mime_content_type($tmpName);
    }
    if ($mime === '') {
        return ['error' => 'Tidak bisa membaca tipe file.'];
    }
    if (!isset($allowedMime[$mime])) {
        return ['error' => 'Format file tidak didukung.'];
    }

    $originalName = sanitize_filename((string)($file['name'] ?? ''));
    $content = @file_get_contents($tmpName);
    if ($content === false) {
        return ['error' => 'Tidak bisa membaca file.'];
    }

    return [
        'content' => $content,
        'mime' => $mime,
        'filename' => $originalName,
        'size' => $size,
        'error' => ''
    ];
}

function patient_payload(array $row): array
{
    return [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['nama'] ?? ''),
        'birth' => (string)($row['tempat_tanggal_lahir'] ?? ''),
        'gender' => (string)($row['jenis_kelamin'] ?? ''),
        'nik' => (string)($row['nik'] ?? ''),
        'address' => (string)($row['alamat'] ?? ''),
        'request' => (string)($row['surat_permintaan'] ?? ''),
        'requestLabel' => request_label((string)($row['surat_permintaan'] ?? '')),
        'requestNote' => (string)($row['surat_permintaan_catatan'] ?? ''),
        'email' => (string)($row['email'] ?? ''),
        'phone' => (string)($row['no_telepon'] ?? ''),
        'mrn' => (string)($row['no_rekam_medis'] ?? '')
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    respond(true, '');
}

$action = $_GET['action'] ?? '';
$input = read_input();

try {
    $db = get_db_connection();
} catch (Throwable $e) {
    respond(false, 'Gagal koneksi ke database.', [], 500);
}

try {
    switch ($action) {
        case 'register': {
            $nama = trim((string)($input['name'] ?? ''));
            $ttl = trim((string)($input['birth'] ?? ''));
            $gender = trim((string)($input['gender'] ?? ''));
            $nik = trim((string)($input['nik'] ?? ''));
            $noRekamMedis = trim((string)($input['mrn'] ?? ($input['no_rekam_medis'] ?? '')));
            $alamat = trim((string)($input['address'] ?? ''));
            $surat = trim(strtolower((string)($input['request'] ?? '')));
            $suratCatatan = trim((string)($input['request_note'] ?? ($input['requestNote'] ?? '')));
            $suratCatatanLength = function_exists('mb_strlen') ? mb_strlen($suratCatatan, 'UTF-8') : strlen($suratCatatan);
            $email = trim(strtolower((string)($input['email'] ?? '')));
            $telepon = trim((string)($input['phone'] ?? ''));
            $password = (string)($input['password'] ?? '');
            $hasProfileFields = ($nama !== '' || $ttl !== '' || $gender !== '' || $alamat !== '' || $telepon !== '');

            if ($nik === '' || $email === '' || $password === '') {
                respond(false, 'Lengkapi semua kolom.', [], 422);
            }
            if (!preg_match('/^\\d{16}$/', $nik)) {
                respond(false, 'NIK harus 16 digit.', [], 422);
            }
            if ($noRekamMedis !== '' && (function_exists('mb_strlen') ? mb_strlen($noRekamMedis, 'UTF-8') : strlen($noRekamMedis)) > 20) {
                respond(false, 'No. RM maksimal 20 karakter.', [], 422);
            }
            if ($noRekamMedis !== '' && !preg_match('/^[A-Za-z0-9\\s\\-\\/\\.]{1,20}$/', $noRekamMedis)) {
                respond(false, 'No. RM hanya boleh berisi huruf, angka, spasi, titik, garis miring, dan strip.', [], 422);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                respond(false, 'Email tidak valid.', [], 422);
            }
            if (strlen($password) < 6) {
                respond(false, 'Kata sandi minimal 6 karakter.', [], 422);
            }

            if ($hasProfileFields) {
                if ($nama === '' || $ttl === '' || $gender === '' || $alamat === '' || $surat === '' || $telepon === '') {
                    respond(false, 'Lengkapi semua kolom.', [], 422);
                }
                if (!in_array($gender, ['Laki-laki', 'Wanita'], true)) {
                    respond(false, 'Jenis kelamin tidak valid.', [], 422);
                }
                if (!in_array($surat, ['resume medis', 'surat kematian', 'asuransi', 'jasa rahaja', 'lain lain'], true)) {
                    respond(false, 'Jenis surat tidak valid.', [], 422);
                }
                if ($surat === 'lain lain' && $suratCatatan === '') {
                    respond(false, 'Catatan permintaan surat wajib diisi untuk opsi Lain-Lain.', [], 422);
                }
                if ($surat === 'lain lain' && $suratCatatanLength > 300) {
                    respond(false, 'Catatan permintaan surat maksimal 300 karakter.', [], 422);
                }
                if (!preg_match('/^[0-9+\\s-]{8,20}$/', $telepon)) {
                    respond(false, 'Nomor telepon tidak valid.', [], 422);
                }
            } else {
                if ($telepon !== '' && !preg_match('/^[0-9+\\s-]{8,20}$/', $telepon)) {
                    respond(false, 'Nomor telepon tidak valid.', [], 422);
                }
                if ($surat !== '' && !in_array($surat, ['resume medis', 'surat kematian', 'asuransi', 'jasa rahaja', 'lain lain'], true)) {
                    respond(false, 'Jenis surat tidak valid.', [], 422);
                }
                if ($surat === 'lain lain' && $suratCatatan === '') {
                    respond(false, 'Catatan permintaan surat wajib diisi untuk opsi Lain-Lain.', [], 422);
                }
                if ($surat === 'lain lain' && $suratCatatanLength > 300) {
                    respond(false, 'Catatan permintaan surat maksimal 300 karakter.', [], 422);
                }
                if ($surat === '') {
                    $surat = 'resume medis';
                }
            }

            try {
                ensure_pasien_table($db);
            } catch (Throwable $e) {
                // abaikan
            }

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
                respond(false, $message, [], 409);
            }
            $stmt->close();

            try {
                $db->begin_transaction();
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $suratCatatan = $surat === 'lain lain' ? $suratCatatan : '';
                $namaToSave = $nama !== '' ? $nama : 'Pasien';
                $ttlToSave = $ttl;
                $genderToSave = $gender !== '' ? $gender : null;
                $alamatToSave = $alamat;
                $teleponToSave = $telepon;
                $noRekamMedisValue = $noRekamMedis !== '' ? $noRekamMedis : null;
                $stmt = $db->prepare('INSERT INTO pasien (nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, kata_sandi_hash, no_rekam_medis) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('sssssssssss', $namaToSave, $ttlToSave, $genderToSave, $nik, $alamatToSave, $surat, $suratCatatan, $email, $teleponToSave, $hash, $noRekamMedisValue);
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
                    // abaikan
                }
            } catch (Throwable $e) {
                try {
                    $db->rollback();
                } catch (Throwable $e2) {
                    // abaikan
                }
                respond(false, 'Terjadi kesalahan saat menyimpan data.', [], 500);
            }

            $user = [
                'id' => $idBaru,
                'name' => $namaToSave,
                'birth' => $ttlToSave,
                'gender' => $genderToSave ?? '',
                'nik' => $nik,
                'address' => $alamatToSave,
                'request' => $surat,
                'requestLabel' => request_label($surat),
                'requestNote' => $suratCatatan,
                'email' => $email,
                'phone' => $teleponToSave,
                'mrn' => $noRekamMedis
            ];

            $tokenData = issue_token($db, 'pasien', $idBaru);
            respond(true, 'Pendaftaran berhasil.', [
                'user' => $user,
                'token' => $tokenData['token'],
                'expiresAt' => $tokenData['expiresAt']
            ]);
            break;
        }
        case 'login': {
            $email = trim(strtolower((string)($input['email'] ?? '')));
            $password = (string)($input['password'] ?? '');
            if ($email === '' || $password === '') {
                respond(false, 'Email dan kata sandi wajib diisi.', [], 422);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                respond(false, 'Email tidak valid.', [], 422);
            }

            try {
                ensure_pasien_table($db);
            } catch (Throwable $e) {
                // abaikan
            }

            $stmt = $db->prepare('SELECT id, nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, kata_sandi_hash, no_rekam_medis FROM pasien WHERE email = ? LIMIT 1');
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row || !password_verify($password, (string)($row['kata_sandi_hash'] ?? ''))) {
                respond(false, 'Email atau kata sandi salah.', [], 401);
            }

            $user = patient_payload($row);

            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $loginStmt = $db->prepare('INSERT INTO login (jenis_pengguna, pasien_id, admin_id, ip, agen_pengguna) VALUES (\'pasien\', ?, NULL, ?, ?)');
            $loginStmt->bind_param('iss', $user['id'], $ip, $userAgent);
            $loginStmt->execute();
            $loginStmt->close();

            $tokenData = issue_token($db, 'pasien', $user['id']);
            respond(true, 'Login berhasil.', [
                'user' => $user,
                'token' => $tokenData['token'],
                'expiresAt' => $tokenData['expiresAt']
            ]);
            break;
        }
        case 'me': {
            $auth = require_auth($db);
            if ($auth['type'] === 'pasien') {
                $stmt = $db->prepare('SELECT id, nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, no_rekam_medis FROM pasien WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $auth['id']);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$row) {
                    respond(false, 'Data pasien tidak ditemukan.', [], 404);
                }
                respond(true, '', ['user' => patient_payload($row), 'role' => 'pasien']);
            }

            if ($auth['type'] === 'admin') {
                $stmt = $db->prepare('SELECT id, nama, email FROM admin WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $auth['id']);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$row) {
                    respond(false, 'Data admin tidak ditemukan.', [], 404);
                }
                respond(true, '', [
                    'role' => 'admin',
                    'admin' => [
                        'id' => (int)($row['id'] ?? 0),
                        'name' => (string)($row['nama'] ?? ''),
                        'email' => (string)($row['email'] ?? '')
                    ]
                ]);
            }

            respond(false, 'Jenis pengguna tidak valid.', [], 403);
            break;
        }
        case 'logout': {
            $token = get_bearer_token();
            if ($token === '') {
                respond(false, 'Token tidak ditemukan.', [], 401);
            }
            ensure_api_tokens_table($db);
            $tokenHash = hash('sha256', $token);
            $stmt = $db->prepare('DELETE FROM api_tokens WHERE token_hash = ?');
            $stmt->bind_param('s', $tokenHash);
            $stmt->execute();
            $stmt->close();
            respond(true, 'Logout berhasil.');
            break;
        }
        case 'patient_overview': {
            $auth = require_auth($db, 'pasien');
            $stmt = $db->prepare('SELECT id, nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, no_rekam_medis FROM pasien WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $auth['id']);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                respond(false, 'Data pasien tidak ditemukan.', [], 404);
            }

            $requestRaw = (string)($row['surat_permintaan'] ?? '');
            $jenis = request_to_jenis($requestRaw);
            $pengajuan = load_pengajuan_surat($db, (int)$row['id'], $jenis);

            $berkas = [
                'pernyataan' => 0,
                'ktp' => 0,
                'kk' => 0,
                'ktp_pengurus' => 0
            ];
            try {
                ensure_pernyataan_berkas_table($db);
                $stmt = $db->prepare('SELECT pernyataan_blob IS NOT NULL AS pernyataan, ktp_blob IS NOT NULL AS ktp, kk_blob IS NOT NULL AS kk, ktp_pengurus_blob IS NOT NULL AS ktp_pengurus FROM pernyataan_berkas WHERE pasien_id = ? LIMIT 1');
                $stmt->bind_param('i', $auth['id']);
                $stmt->execute();
                $berkasRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (is_array($berkasRow)) {
                    $berkas = [
                        'pernyataan' => (int)($berkasRow['pernyataan'] ?? 0),
                        'ktp' => (int)($berkasRow['ktp'] ?? 0),
                        'kk' => (int)($berkasRow['kk'] ?? 0),
                        'ktp_pengurus' => (int)($berkasRow['ktp_pengurus'] ?? 0)
                    ];
                }
            } catch (Throwable $e) {
                // abaikan
            }

            respond(true, '', [
                'user' => patient_payload($row),
                'pengajuan' => [
                    'jenis' => $jenis,
                    'status' => (string)($pengajuan['status'] ?? ''),
                    'catatan' => (string)($pengajuan['catatan'] ?? ''),
                    'dimintaPada' => (string)($pengajuan['diminta_pada'] ?? ''),
                    'diperbaruiPada' => (string)($pengajuan['diperbarui_pada'] ?? ''),
                    'disetujuiPada' => (string)($pengajuan['disetujui_pada'] ?? '')
                ],
                'berkas' => $berkas
            ]);
            break;
        }
        case 'patient_update_request': {
            $auth = require_auth($db, 'pasien');
            $selectedRequest = normalize_request_type((string)($input['request'] ?? ''));
            $selectedNote = trim((string)($input['request_note'] ?? ($input['requestNote'] ?? '')));
            $selectedNoteLength = function_exists('mb_strlen') ? mb_strlen($selectedNote, 'UTF-8') : strlen($selectedNote);
            if (!in_array($selectedRequest, ['resume medis', 'surat kematian', 'asuransi', 'jasa rahaja', 'lain lain'], true)) {
                respond(false, 'Jenis surat tidak valid.', [], 422);
            }
            if ($selectedRequest === 'lain lain' && $selectedNote === '') {
                respond(false, 'Catatan permintaan surat wajib diisi untuk opsi Lain-Lain.', [], 422);
            }
            if ($selectedRequest === 'lain lain' && $selectedNoteLength > 300) {
                respond(false, 'Catatan permintaan surat maksimal 300 karakter.', [], 422);
            }

            $noteToSave = $selectedRequest === 'lain lain' ? $selectedNote : '';
            $stmt = $db->prepare('UPDATE pasien SET surat_permintaan = ?, surat_permintaan_catatan = ? WHERE id = ?');
            $stmt->bind_param('ssi', $selectedRequest, $noteToSave, $auth['id']);
            $stmt->execute();
            $stmt->close();

            $jenis = request_to_jenis($selectedRequest);
            $existing = load_pengajuan_surat($db, $auth['id'], $jenis);

            ensure_pengajuan_surat_table($db);
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

            if (!$existing) {
                $stmt = $db->prepare('INSERT INTO pengajuan_surat (pasien_id, jenis, status, ip, agen_pengguna) VALUES (?, ?, \'diajukan\', ?, ?)');
                $stmt->bind_param('isss', $auth['id'], $jenis, $ip, $ua);
                $stmt->execute();
                $stmt->close();
            } else {
                $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'diajukan', catatan = NULL, disetujui_pada = NULL, admin_id = NULL, diminta_pada = CURRENT_TIMESTAMP, ip = ?, agen_pengguna = ? WHERE pasien_id = ? AND jenis = ?");
                $stmt->bind_param('ssis', $ip, $ua, $auth['id'], $jenis);
                $stmt->execute();
                $stmt->close();
            }

            try {
                ensure_notifikasi_verifikasi_table($db);
                $notifStmt = $db->prepare('INSERT INTO notifikasi_verifikasi (pasien_id, jenis, request_raw, request_note, ip, agen_pengguna) VALUES (?, ?, ?, ?, ?, ?)');
                $notifStmt->bind_param('isssss', $auth['id'], $jenis, $selectedRequest, $noteToSave, $ip, $ua);
                $notifStmt->execute();
                $notifStmt->close();
            } catch (Throwable $e) {
                // abaikan
            }

            respond(true, 'Pengajuan verifikasi berhasil dikirim.', [
                'request' => $selectedRequest,
                'requestNote' => $noteToSave,
                'jenis' => $jenis
            ]);
            break;
        }
        case 'patient_upload_berkas': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                respond(false, 'Metode tidak diizinkan.', [], 405);
            }
            $auth = require_auth($db, 'pasien');

            $maxSizeRaw = 3 * 1024 * 1024;
            $maxSize = effective_upload_limit($maxSizeRaw);
            $allowedMime = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp'
            ];
            $maxSizeLabel = format_bytes($maxSize);

            $dbLimit = 0;
            try {
                $result = $db->query("SHOW VARIABLES LIKE 'max_allowed_packet'");
                if ($result) {
                    $row = $result->fetch_assoc();
                    $dbLimit = (int)($row['Value'] ?? 0);
                    $result->close();
                }
            } catch (Throwable $e) {
                $dbLimit = 0;
            }

            if ($dbLimit > 0) {
                $maxSize = min($maxSize, max(0, $dbLimit - 16384));
                $maxSizeLabel = format_bytes($maxSize);
            }

            $files = [];
            $fields = [
                'statement_photo' => 'pernyataan',
                'ktp_photo' => 'ktp',
                'kk_photo' => 'kk',
                'ktp_pengurus_photo' => 'ktp_pengurus'
            ];

            foreach ($fields as $field => $label) {
                $file = $_FILES[$field] ?? [];
                $read = read_upload($file, $allowedMime, $maxSize, $maxSizeLabel);
                if (($read['error'] ?? '') !== '') {
                    respond(false, (string)$read['error'], [], 422);
                }
                $files[$label] = $read;
            }

            try {
                ensure_pernyataan_berkas_table($db);
                $db->begin_transaction();

                $stmt = $db->prepare(
                    'INSERT INTO pernyataan_berkas (pasien_id, pernyataan_path, ktp_path, kk_path, ktp_pengurus_path)
                     VALUES (?, "", "", "", "")
                     ON DUPLICATE KEY UPDATE diperbarui_pada = CURRENT_TIMESTAMP'
                );
                $stmt->bind_param('i', $auth['id']);
                $stmt->execute();
                $stmt->close();

                $updates = [
                    'pernyataan' => 'pernyataan',
                    'ktp' => 'ktp',
                    'kk' => 'kk',
                    'ktp_pengurus' => 'ktp_pengurus'
                ];

                foreach ($updates as $label => $prefix) {
                    $payload = $files[$label] ?? null;
                    if (!is_array($payload)) {
                        continue;
                    }
                    $stmt = $db->prepare(
                        "UPDATE pernyataan_berkas
                         SET {$prefix}_blob = ?, {$prefix}_mime = ?, {$prefix}_filename = ?, {$prefix}_size = ?,
                             diperbarui_pada = CURRENT_TIMESTAMP
                         WHERE pasien_id = ?"
                    );
                    $blob = null;
                    $mime = (string)($payload['mime'] ?? '');
                    $filename = (string)($payload['filename'] ?? '');
                    $size = (int)($payload['size'] ?? 0);
                    $stmt->bind_param('bssii', $blob, $mime, $filename, $size, $auth['id']);
                    $stmt->send_long_data(0, $payload['content']);
                    $stmt->execute();
                    $stmt->close();
                }

                $db->commit();
            } catch (Throwable $e) {
                try {
                    $db->rollback();
                } catch (Throwable $e2) {
                    // abaikan
                }
                respond(false, 'Tidak bisa menyimpan data berkas.', [], 500);
            }

            respond(true, 'Berkas berhasil diunggah.');
            break;
        }
        case 'patient_request_print': {
            $auth = require_auth($db, 'pasien');
            $jenis = strtolower(trim((string)($input['jenis'] ?? '')));
            $jenis = in_array($jenis, ['resume', 'death', 'asuransi', 'jasa_rahaja'], true) ? $jenis : '';

            $stmt = $db->prepare('SELECT surat_permintaan FROM pasien WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $auth['id']);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                respond(false, 'Data pasien tidak ditemukan.', [], 404);
            }

            $requestRaw = (string)($row['surat_permintaan'] ?? '');
            $expectedJenis = request_to_jenis($requestRaw);
            if ($jenis === '') {
                $jenis = $expectedJenis;
            } elseif ($jenis !== $expectedJenis) {
                respond(false, 'Jenis surat tidak sesuai dengan pengajuan akun Anda.', [], 422);
            }

            try {
                ensure_pengajuan_surat_table($db);
                $stmt = $db->prepare('SELECT status, catatan FROM pengajuan_surat WHERE pasien_id = ? AND jenis = ? LIMIT 1');
                $stmt->bind_param('is', $auth['id'], $jenis);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $status = (string)($row['status'] ?? '');
                $catatan = trim((string)($row['catatan'] ?? ''));

                if ($status !== 'siap_cetak') {
                    $message = 'Surat belum bisa dicetak. Silakan ajukan verifikasi ke petugas.';
                    if ($status === 'diajukan') {
                        $message = 'Pengajuan Anda sedang menunggu verifikasi petugas. Silakan cek kembali nanti.';
                    } elseif ($status === 'diproses') {
                        $message = 'Pengajuan Anda sedang diproses petugas. Silakan cek kembali nanti.';
                    } elseif ($status === 'ditolak') {
                        $message = $catatan !== '' ? ('Pengajuan ditolak: ' . $catatan) : 'Pengajuan ditolak. Silakan hubungi petugas.';
                    }
                    respond(false, $message, [], 409);
                }
            } catch (Throwable $e) {
                respond(false, 'Tidak bisa memeriksa status pengajuan. Silakan coba lagi.', [], 500);
            }

            try {
                ensure_permintaan_cetak_table($db);
                $ip = $_SERVER['REMOTE_ADDR'] ?? null;
                $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                $stmt = $db->prepare('INSERT INTO permintaan_cetak (pasien_id, jenis, ip, agen_pengguna) VALUES (?, ?, ?, ?)');
                $stmt->bind_param('isss', $auth['id'], $jenis, $ip, $ua);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $e) {
                respond(false, 'Tidak bisa memproses permintaan cetak. Silakan coba beberapa saat lagi.', [], 500);
            }

            respond(true, 'Permintaan cetak berhasil dikirim.', ['jenis' => $jenis]);
            break;
        }
        case 'admin_login': {
            $email = trim(strtolower((string)($input['email'] ?? '')));
            $password = (string)($input['password'] ?? '');

            if ($email === '' || $password === '') {
                respond(false, 'Email dan kata sandi wajib diisi.', [], 422);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                respond(false, 'Format email tidak valid.', [], 422);
            }

            $stmt = $db->prepare('SELECT id, nama, email, kata_sandi_hash FROM admin WHERE email = ? LIMIT 1');
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $adminRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$adminRow) {
                respond(false, 'Email atau kata sandi tidak sesuai.', [], 401);
            }

            $storedHash = (string)($adminRow['kata_sandi_hash'] ?? '');
            $isValid = $storedHash !== '' && password_verify($password, $storedHash);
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
                    // abaikan
                }
            }

            if (!$isValid) {
                respond(false, 'Email atau kata sandi tidak sesuai.', [], 401);
            }

            $admin = [
                'id' => (int)($adminRow['id'] ?? 0),
                'name' => (string)($adminRow['nama'] ?? ''),
                'email' => (string)($adminRow['email'] ?? '')
            ];

            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $logStmt = $db->prepare("INSERT INTO login (jenis_pengguna, pasien_id, admin_id, ip, agen_pengguna) VALUES ('admin', NULL, ?, ?, ?)");
            $logStmt->bind_param('iss', $admin['id'], $ip, $ua);
            $logStmt->execute();
            $logStmt->close();

            $tokenData = issue_token($db, 'admin', $admin['id']);
            respond(true, 'Login admin berhasil.', [
                'admin' => $admin,
                'token' => $tokenData['token'],
                'expiresAt' => $tokenData['expiresAt']
            ]);
            break;
        }
        case 'admin_dashboard': {
            require_auth($db, 'admin');
            try {
                ensure_pasien_table($db);
                ensure_pengajuan_surat_table($db);
            } catch (Throwable $e) {
                // abaikan
            }

            $patients = [];
            $resumeCount = 0;
            $deathCount = 0;
            $asuransiCount = 0;
            $jasaRahajaCount = 0;
            $lainLainCount = 0;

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

                $formattedCreated = (string)($row['dibuat_pada'] ?? '');
                try {
                    $created = new DateTimeImmutable($row['dibuat_pada'] ?? '');
                    $formattedCreated = $created->format('d/m/Y H:i');
                } catch (Throwable $e) {
                    // abaikan
                }

                $patients[] = [
                    'id' => (int)($row['id'] ?? 0),
                    'mrn' => (string)($row['no_rekam_medis'] ?? ''),
                    'name' => (string)($row['nama'] ?? ''),
                    'birth' => (string)($row['tempat_tanggal_lahir'] ?? ''),
                    'nik' => (string)($row['nik'] ?? ''),
                    'address' => (string)($row['alamat'] ?? ''),
                    'requestRaw' => (string)($row['surat_permintaan'] ?? ''),
                    'requestLabel' => request_label((string)($row['surat_permintaan'] ?? '')),
                    'requestNote' => (string)($row['surat_permintaan_catatan'] ?? ''),
                    'email' => (string)($row['email'] ?? ''),
                    'createdAt' => $formattedCreated
                ];
            }
            $patientQuery->close();

            $pengajuanStatusMap = [];
            try {
                $statusQuery = $db->query('SELECT pasien_id, jenis, status FROM pengajuan_surat');
                while ($row = $statusQuery->fetch_assoc()) {
                    $key = (int)($row['pasien_id'] ?? 0) . '|' . (string)($row['jenis'] ?? '');
                    $pengajuanStatusMap[$key] = (string)($row['status'] ?? '');
                }
                $statusQuery->close();
            } catch (Throwable $e) {
                $pengajuanStatusMap = [];
            }

            $berkasMap = [];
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

            foreach ($patients as $i => $patient) {
                $jenis = request_to_jenis((string)($patient['requestRaw'] ?? ''));
                $key = (int)($patient['id'] ?? 0) . '|' . $jenis;
                $patients[$i]['pengajuanStatus'] = (string)($pengajuanStatusMap[$key] ?? '');
                $patients[$i]['berkas'] = $berkasMap[(int)($patient['id'] ?? 0)] ?? null;
            }

            $patientTotal = count($patients);
            $latestRegistered = $patients[0]['createdAt'] ?? '-';
            $metrics = [
                ['key' => 'resume', 'label' => 'Resume', 'count' => $resumeCount],
                ['key' => 'kematian', 'label' => 'Kematian', 'count' => $deathCount],
                ['key' => 'asuransi', 'label' => 'Asuransi', 'count' => $asuransiCount],
                ['key' => 'jasa_rahaja', 'label' => 'Jasa Rahaja', 'count' => $jasaRahajaCount],
                ['key' => 'lain_lain', 'label' => 'Lain-Lain', 'count' => $lainLainCount]
            ];

            respond(true, '', [
                'patientTotal' => $patientTotal,
                'latestRegistered' => $latestRegistered,
                'metrics' => $metrics,
                'patients' => $patients
            ]);
            break;
        }
        case 'admin_notifications': {
            require_auth($db, 'admin');
            ensure_permintaan_cetak_table($db);
            ensure_notifikasi_pendaftaran_table($db);
            ensure_notifikasi_verifikasi_table($db);

            $printCountQuery = $db->query('SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id FROM permintaan_cetak WHERE dibaca_pada IS NULL');
            $printCountRow = $printCountQuery->fetch_assoc();
            $printCountQuery->close();

            $printUnreadCount = (int)($printCountRow['total'] ?? 0);
            $printLatestUnreadId = (int)($printCountRow['max_id'] ?? 0);

            $printLatest = null;
            if ($printUnreadCount > 0) {
                $stmt = $db->prepare('SELECT pc.id, pc.pasien_id, pc.jenis, pc.diminta_pada, p.no_rekam_medis, p.nama FROM permintaan_cetak pc JOIN pasien p ON p.id = pc.pasien_id WHERE pc.dibaca_pada IS NULL ORDER BY pc.id DESC LIMIT 1');
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($row) {
                    $formattedRequestedAt = (string)($row['diminta_pada'] ?? '');
                    try {
                        $requestedAt = new DateTimeImmutable($row['diminta_pada'] ?? '');
                        $formattedRequestedAt = $requestedAt->format('d/m/Y H:i');
                    } catch (Throwable $e) {
                        // abaikan
                    }

                    $printLatest = [
                        'id' => (int)($row['id'] ?? 0),
                        'pasienId' => (int)($row['pasien_id'] ?? 0),
                        'jenis' => (string)($row['jenis'] ?? ''),
                        'mrn' => (string)($row['no_rekam_medis'] ?? ''),
                        'name' => (string)($row['nama'] ?? ''),
                        'requestedAt' => $formattedRequestedAt
                    ];
                }
            }

            $registerCountQuery = $db->query('SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id FROM notifikasi_pendaftaran WHERE dibaca_pada IS NULL');
            $registerCountRow = $registerCountQuery->fetch_assoc();
            $registerCountQuery->close();

            $registerUnreadCount = (int)($registerCountRow['total'] ?? 0);
            $registerLatestUnreadId = (int)($registerCountRow['max_id'] ?? 0);

            $registerLatest = null;
            if ($registerUnreadCount > 0) {
                $stmt = $db->prepare('SELECT np.id, np.pasien_id, np.diminta_pada, p.no_rekam_medis, p.nama, p.surat_permintaan FROM notifikasi_pendaftaran np JOIN pasien p ON p.id = np.pasien_id WHERE np.dibaca_pada IS NULL ORDER BY np.id DESC LIMIT 1');
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($row) {
                    $formattedRequestedAt = (string)($row['diminta_pada'] ?? '');
                    try {
                        $requestedAt = new DateTimeImmutable($row['diminta_pada'] ?? '');
                        $formattedRequestedAt = $requestedAt->format('d/m/Y H:i');
                    } catch (Throwable $e) {
                        // abaikan
                    }

                    $registerLatest = [
                        'id' => (int)($row['id'] ?? 0),
                        'pasienId' => (int)($row['pasien_id'] ?? 0),
                        'requestRaw' => (string)($row['surat_permintaan'] ?? ''),
                        'mrn' => (string)($row['no_rekam_medis'] ?? ''),
                        'name' => (string)($row['nama'] ?? ''),
                        'requestedAt' => $formattedRequestedAt
                    ];
                }
            }

            $verifyCountQuery = $db->query('SELECT COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id FROM notifikasi_verifikasi WHERE dibaca_pada IS NULL');
            $verifyCountRow = $verifyCountQuery->fetch_assoc();
            $verifyCountQuery->close();

            $verifyUnreadCount = (int)($verifyCountRow['total'] ?? 0);
            $verifyLatestUnreadId = (int)($verifyCountRow['max_id'] ?? 0);

            $verifyLatest = null;
            if ($verifyUnreadCount > 0) {
                $stmt = $db->prepare('SELECT nv.id, nv.pasien_id, nv.diminta_pada, p.no_rekam_medis, p.nama, COALESCE(nv.request_raw, p.surat_permintaan) AS request_raw FROM notifikasi_verifikasi nv JOIN pasien p ON p.id = nv.pasien_id WHERE nv.dibaca_pada IS NULL ORDER BY nv.id DESC LIMIT 1');
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($row) {
                    $formattedRequestedAt = (string)($row['diminta_pada'] ?? '');
                    try {
                        $requestedAt = new DateTimeImmutable($row['diminta_pada'] ?? '');
                        $formattedRequestedAt = $requestedAt->format('d/m/Y H:i');
                    } catch (Throwable $e) {
                        // abaikan
                    }

                    $verifyLatest = [
                        'id' => (int)($row['id'] ?? 0),
                        'pasienId' => (int)($row['pasien_id'] ?? 0),
                        'requestRaw' => (string)($row['request_raw'] ?? ''),
                        'mrn' => (string)($row['no_rekam_medis'] ?? ''),
                        'name' => (string)($row['nama'] ?? ''),
                        'requestedAt' => $formattedRequestedAt
                    ];
                }
            }

            $notifications = [];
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
                    // abaikan
                }

                $notifications[] = [
                    'type' => (string)($row['notif_type'] ?? ''),
                    'id' => (int)($row['notif_id'] ?? 0),
                    'pasienId' => (int)($row['pasien_id'] ?? 0),
                    'mrn' => (string)($row['mrn'] ?? ''),
                    'name' => (string)($row['name'] ?? ''),
                    'requestRaw' => (string)($row['request_raw'] ?? ''),
                    'printJenis' => (string)($row['print_jenis'] ?? ''),
                    'requestedAt' => $formattedRequestedAt,
                    'isNew' => ($row['read_at'] ?? null) === null
                ];
            }
            $notifQuery->close();

            respond(true, '', [
                'unreadCount' => $printUnreadCount + $registerUnreadCount + $verifyUnreadCount,
                'print' => [
                    'unreadCount' => $printUnreadCount,
                    'latestUnreadId' => $printLatestUnreadId,
                    'latest' => $printLatest
                ],
                'register' => [
                    'unreadCount' => $registerUnreadCount,
                    'latestUnreadId' => $registerLatestUnreadId,
                    'latest' => $registerLatest
                ],
                'verify' => [
                    'unreadCount' => $verifyUnreadCount,
                    'latestUnreadId' => $verifyLatestUnreadId,
                    'latest' => $verifyLatest
                ],
                'notifications' => $notifications
            ]);
            break;
        }
        case 'admin_mark_notifications_read': {
            require_auth($db, 'admin');
            try {
                ensure_permintaan_cetak_table($db);
                $db->query('UPDATE permintaan_cetak SET dibaca_pada = CURRENT_TIMESTAMP WHERE dibaca_pada IS NULL');
                ensure_notifikasi_pendaftaran_table($db);
                $db->query('UPDATE notifikasi_pendaftaran SET dibaca_pada = CURRENT_TIMESTAMP WHERE dibaca_pada IS NULL');
                ensure_notifikasi_verifikasi_table($db);
                $db->query('UPDATE notifikasi_verifikasi SET dibaca_pada = CURRENT_TIMESTAMP WHERE dibaca_pada IS NULL');
            } catch (Throwable $e) {
                respond(false, 'Gagal memperbarui notifikasi.', [], 500);
            }
            respond(true, 'Semua notifikasi ditandai sudah dibaca.');
            break;
        }
        case 'admin_clear_notifications': {
            require_auth($db, 'admin');
            try {
                ensure_permintaan_cetak_table($db);
                $db->query('DELETE FROM permintaan_cetak');
                ensure_notifikasi_pendaftaran_table($db);
                $db->query('DELETE FROM notifikasi_pendaftaran');
                ensure_notifikasi_verifikasi_table($db);
                $db->query('DELETE FROM notifikasi_verifikasi');
            } catch (Throwable $e) {
                respond(false, 'Gagal membersihkan notifikasi.', [], 500);
            }
            respond(true, 'Notifikasi berhasil dibersihkan.');
            break;
        }
        case 'admin_patient_detail': {
            $auth = require_auth($db, 'admin');
            $pasienId = (int)($_GET['pasien_id'] ?? ($input['pasien_id'] ?? 0));
            if ($pasienId <= 0) {
                respond(false, 'ID pasien tidak valid.', [], 422);
            }

            $stmt = $db->prepare('SELECT id, no_rekam_medis, nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, dibuat_pada, diperbarui_pada FROM pasien WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $pasienId);
            $stmt->execute();
            $patient = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$patient) {
                respond(false, 'Data pasien tidak ditemukan.', [], 404);
            }

            $requestRaw = (string)($patient['surat_permintaan'] ?? '');
            $jenis = request_to_jenis($requestRaw);
            $pengajuan = load_pengajuan_surat($db, $pasienId, $jenis);
            $pengajuanStatus = (string)($pengajuan['status'] ?? '');

            if ($pengajuanStatus === 'diajukan') {
                try {
                    $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'diproses', admin_id = NULLIF(?, 0) WHERE pasien_id = ? AND jenis = ? AND status = 'diajukan'");
                    $stmt->bind_param('iis', $auth['id'], $pasienId, $jenis);
                    $stmt->execute();
                    $stmt->close();
                    $pengajuanStatus = 'diproses';
                    $pengajuan['status'] = $pengajuanStatus;
                } catch (Throwable $e) {
                    // abaikan
                }
            }

            respond(true, '', [
                'patient' => patient_payload($patient),
                'pengajuan' => [
                    'jenis' => $jenis,
                    'status' => $pengajuanStatus,
                    'catatan' => (string)($pengajuan['catatan'] ?? ''),
                    'dimintaPada' => (string)($pengajuan['diminta_pada'] ?? ''),
                    'diperbaruiPada' => (string)($pengajuan['diperbarui_pada'] ?? ''),
                    'disetujuiPada' => (string)($pengajuan['disetujui_pada'] ?? '')
                ]
            ]);
            break;
        }
        case 'admin_berkas_meta': {
            require_auth($db, 'admin');
            $pasienId = (int)($_GET['pasien_id'] ?? ($input['pasien_id'] ?? 0));
            if ($pasienId <= 0) {
                respond(false, 'ID pasien tidak valid.', [], 422);
            }

            ensure_pernyataan_berkas_table($db);
            $stmt = $db->prepare(
                'SELECT
                    pernyataan_blob IS NOT NULL AS pernyataan,
                    pernyataan_filename, pernyataan_mime, pernyataan_size,
                    ktp_blob IS NOT NULL AS ktp,
                    ktp_filename, ktp_mime, ktp_size,
                    kk_blob IS NOT NULL AS kk,
                    kk_filename, kk_mime, kk_size,
                    ktp_pengurus_blob IS NOT NULL AS ktp_pengurus,
                    ktp_pengurus_filename, ktp_pengurus_mime, ktp_pengurus_size
                 FROM pernyataan_berkas
                 WHERE pasien_id = ? LIMIT 1'
            );
            $stmt->bind_param('i', $pasienId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                respond(true, '', ['documents' => []]);
            }

            $documents = [
                'pernyataan' => [
                    'available' => (int)($row['pernyataan'] ?? 0) > 0,
                    'filename' => (string)($row['pernyataan_filename'] ?? ''),
                    'mime' => (string)($row['pernyataan_mime'] ?? ''),
                    'size' => (int)($row['pernyataan_size'] ?? 0)
                ],
                'ktp' => [
                    'available' => (int)($row['ktp'] ?? 0) > 0,
                    'filename' => (string)($row['ktp_filename'] ?? ''),
                    'mime' => (string)($row['ktp_mime'] ?? ''),
                    'size' => (int)($row['ktp_size'] ?? 0)
                ],
                'kk' => [
                    'available' => (int)($row['kk'] ?? 0) > 0,
                    'filename' => (string)($row['kk_filename'] ?? ''),
                    'mime' => (string)($row['kk_mime'] ?? ''),
                    'size' => (int)($row['kk_size'] ?? 0)
                ],
                'ktp_pengurus' => [
                    'available' => (int)($row['ktp_pengurus'] ?? 0) > 0,
                    'filename' => (string)($row['ktp_pengurus_filename'] ?? ''),
                    'mime' => (string)($row['ktp_pengurus_mime'] ?? ''),
                    'size' => (int)($row['ktp_pengurus_size'] ?? 0)
                ]
            ];

            respond(true, '', ['documents' => $documents]);
            break;
        }
        case 'admin_berkas_file': {
            require_auth($db, 'admin');
            $pasienId = (int)($_GET['pasien_id'] ?? 0);
            $doc = (string)($_GET['doc'] ?? '');
            $doc = in_array($doc, ['pernyataan', 'ktp', 'kk', 'ktp_pengurus'], true) ? $doc : '';
            if ($pasienId <= 0 || $doc === '') {
                respond(false, 'Permintaan tidak valid.', [], 400);
            }

            ensure_pernyataan_berkas_table($db);
            $columns = [
                'pernyataan' => [
                    'blob' => 'pernyataan_blob',
                    'mime' => 'pernyataan_mime',
                    'filename' => 'pernyataan_filename',
                    'size' => 'pernyataan_size'
                ],
                'ktp' => [
                    'blob' => 'ktp_blob',
                    'mime' => 'ktp_mime',
                    'filename' => 'ktp_filename',
                    'size' => 'ktp_size'
                ],
                'kk' => [
                    'blob' => 'kk_blob',
                    'mime' => 'kk_mime',
                    'filename' => 'kk_filename',
                    'size' => 'kk_size'
                ],
                'ktp_pengurus' => [
                    'blob' => 'ktp_pengurus_blob',
                    'mime' => 'ktp_pengurus_mime',
                    'filename' => 'ktp_pengurus_filename',
                    'size' => 'ktp_pengurus_size'
                ]
            ];
            $col = $columns[$doc];
            $stmt = $db->prepare(
                "SELECT {$col['blob']} AS file_blob, {$col['mime']} AS file_mime, {$col['filename']} AS file_name, {$col['size']} AS file_size
                 FROM pernyataan_berkas WHERE pasien_id = ? LIMIT 1"
            );
            $stmt->bind_param('i', $pasienId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $blob = $row['file_blob'] ?? null;
            if ($blob === null) {
                respond(false, 'File tidak ditemukan.', [], 404);
            }

            $mime = (string)($row['file_mime'] ?? 'application/octet-stream');
            $filename = (string)($row['file_name'] ?? ($doc . '.bin'));
            $size = (int)($row['file_size'] ?? 0);
            $download = (($_GET['download'] ?? '') === '1');
            $disposition = $download ? 'attachment' : 'inline';

            header('Content-Type: ' . $mime);
            if ($size > 0) {
                header('Content-Length: ' . $size);
            }
            header('Content-Disposition: ' . $disposition . '; filename="' . addslashes($filename) . '"');
            echo $blob;
            exit;
        }
        case 'admin_approve': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                respond(false, 'Metode tidak diizinkan.', [], 405);
            }
            $auth = require_auth($db, 'admin');
            $pasienId = (int)($_POST['pasien_id'] ?? 0);
            if ($pasienId <= 0) {
                respond(false, 'ID pasien tidak valid.', [], 422);
            }
            $jenis = strtolower(trim((string)($_POST['jenis'] ?? '')));
            $jenis = in_array($jenis, ['resume', 'death', 'asuransi', 'jasa_rahaja'], true) ? $jenis : '';

            $stmt = $db->prepare('SELECT id, no_rekam_medis, nama, email, surat_permintaan, surat_permintaan_catatan FROM pasien WHERE id = ? LIMIT 1');
            $stmt->bind_param('i', $pasienId);
            $stmt->execute();
            $patient = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$patient) {
                respond(false, 'Data pasien tidak ditemukan.', [], 404);
            }

            if ($jenis === '') {
                $jenis = request_to_jenis((string)($patient['surat_permintaan'] ?? ''));
            }

            $pengajuan = load_pengajuan_surat($db, $pasienId, $jenis);
            if (!$pengajuan) {
                respond(false, 'Belum ada pengajuan surat yang bisa diverifikasi.', [], 409);
            }

            $upload = $_FILES['surat_pdf'] ?? null;
            if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                respond(false, 'Upload surat PDF wajib diisi untuk mengirim email.', [], 422);
            }

            $baseUploadMax = 5 * 1024 * 1024;
            $uploadMaxFromIni = parse_ini_size((string)ini_get('upload_max_filesize'));
            $postMaxFromIni = parse_ini_size((string)ini_get('post_max_size'));
            $limits = [];
            if ($uploadMaxFromIni > 0) {
                $limits[] = $uploadMaxFromIni;
            }
            if ($postMaxFromIni > 0) {
                $limits[] = $postMaxFromIni;
            }
            $effectiveUploadMax = $limits ? min($baseUploadMax, min($limits)) : $baseUploadMax;
            $uploadMaxLabel = format_bytes($effectiveUploadMax);

            $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_OK);
            if ($uploadError !== UPLOAD_ERR_OK) {
                respond(false, 'Upload surat PDF gagal. Pastikan file valid dan ukuran <= ' . $uploadMaxLabel . '.', [], 422);
            }

            $fileSize = (int)($upload['size'] ?? 0);
            if ($fileSize <= 0 || $fileSize > $effectiveUploadMax) {
                respond(false, 'Ukuran surat PDF maksimal ' . $uploadMaxLabel . '.', [], 422);
            }

            $tmpPath = (string)($upload['tmp_name'] ?? '');
            $mime = '';
            if ($tmpPath !== '' && function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo) {
                    $mime = (string)finfo_file($finfo, $tmpPath);
                    finfo_close($finfo);
                }
            }
            if ($mime !== '' && $mime !== 'application/pdf') {
                respond(false, 'File harus berupa PDF.', [], 422);
            }

            $fileContent = @file_get_contents($tmpPath);
            if ($fileContent === false || $fileContent === '') {
                respond(false, 'Tidak bisa membaca file PDF.', [], 500);
            }

            try {
                $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'siap_cetak', catatan = NULL, disetujui_pada = CURRENT_TIMESTAMP, admin_id = NULLIF(?, 0) WHERE pasien_id = ? AND jenis = ?");
                $stmt->bind_param('iis', $auth['id'], $pasienId, $jenis);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $e) {
                respond(false, 'Gagal menyetujui pengajuan.', [], 500);
            }

            try {
                ensure_notifikasi_pendaftaran_table($db);
                $stmt = $db->prepare('UPDATE notifikasi_pendaftaran SET dibaca_pada = CURRENT_TIMESTAMP WHERE pasien_id = ? AND dibaca_pada IS NULL');
                $stmt->bind_param('i', $pasienId);
                $stmt->execute();
                $stmt->close();
                ensure_permintaan_cetak_table($db);
                $stmt = $db->prepare('UPDATE permintaan_cetak SET dibaca_pada = CURRENT_TIMESTAMP WHERE pasien_id = ? AND dibaca_pada IS NULL');
                $stmt->bind_param('i', $pasienId);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $e) {
                // abaikan
            }

            $emailResult = ['success' => false, 'message' => 'Pengirim email belum tersedia.'];
            if (function_exists('send_surat_verification_email')) {
                $emailResult = send_surat_verification_email([
                    'id' => $pasienId,
                    'name' => $patient['nama'] ?? '',
                    'email' => $patient['email'] ?? '',
                    'mrn' => $patient['no_rekam_medis'] ?? '',
                    'request_raw' => $patient['surat_permintaan'] ?? '',
                    'request_note' => $patient['surat_permintaan_catatan'] ?? ''
                ], $jenis, [
                    'filename' => (string)($upload['name'] ?? 'surat.pdf'),
                    'mime' => $mime !== '' ? $mime : 'application/pdf',
                    'content' => $fileContent
                ]);
            }

            $message = 'Pengajuan disetujui.';
            if (!empty($emailResult['success'])) {
                $message .= ' Surat sudah dikirim ke email pasien.';
            } else {
                $detail = (string)($emailResult['message'] ?? '');
                $message .= $detail !== '' ? (' Email belum terkirim: ' . $detail) : ' Email belum terkirim.';
            }

            respond(true, $message, [
                'emailSent' => !empty($emailResult['success']),
                'emailMessage' => (string)($emailResult['message'] ?? '')
            ]);
            break;
        }
        case 'admin_reject': {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                respond(false, 'Metode tidak diizinkan.', [], 405);
            }
            $auth = require_auth($db, 'admin');
            $pasienId = (int)($_POST['pasien_id'] ?? 0);
            if ($pasienId <= 0) {
                respond(false, 'ID pasien tidak valid.', [], 422);
            }
            $catatan = trim((string)($_POST['catatan'] ?? ''));
            if ($catatan === '') {
                respond(false, 'Catatan wajib diisi untuk menolak pengajuan.', [], 422);
            }

            $jenis = strtolower(trim((string)($_POST['jenis'] ?? '')));
            $jenis = in_array($jenis, ['resume', 'death', 'asuransi', 'jasa_rahaja'], true) ? $jenis : '';
            if ($jenis === '') {
                $stmt = $db->prepare('SELECT surat_permintaan FROM pasien WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $pasienId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $jenis = request_to_jenis((string)($row['surat_permintaan'] ?? ''));
            }

            try {
                $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'ditolak', catatan = ?, disetujui_pada = NULL, admin_id = NULLIF(?, 0) WHERE pasien_id = ? AND jenis = ?");
                $stmt->bind_param('siis', $catatan, $auth['id'], $pasienId, $jenis);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $e) {
                respond(false, 'Gagal menolak pengajuan.', [], 500);
            }

            try {
                ensure_notifikasi_pendaftaran_table($db);
                $stmt = $db->prepare('UPDATE notifikasi_pendaftaran SET dibaca_pada = CURRENT_TIMESTAMP WHERE pasien_id = ? AND dibaca_pada IS NULL');
                $stmt->bind_param('i', $pasienId);
                $stmt->execute();
                $stmt->close();
                ensure_permintaan_cetak_table($db);
                $stmt = $db->prepare('UPDATE permintaan_cetak SET dibaca_pada = CURRENT_TIMESTAMP WHERE pasien_id = ? AND dibaca_pada IS NULL');
                $stmt->bind_param('i', $pasienId);
                $stmt->execute();
                $stmt->close();
            } catch (Throwable $e) {
                // abaikan
            }

            respond(true, 'Pengajuan ditolak.');
            break;
        }
        case 'admin_delete_patient': {
            require_auth($db, 'admin');
            $pasienId = (int)($input['pasien_id'] ?? 0);
            if ($pasienId <= 0) {
                respond(false, 'ID pasien tidak valid.', [], 422);
            }
            try {
                $stmt = $db->prepare('DELETE FROM pasien WHERE id = ?');
                $stmt->bind_param('i', $pasienId);
                $stmt->execute();
                $deleted = $stmt->affected_rows > 0;
                $stmt->close();
                if (!$deleted) {
                    respond(false, 'Data pasien tidak ditemukan atau sudah terhapus.', [], 404);
                }
            } catch (Throwable $e) {
                respond(false, 'Gagal menghapus data pasien.', [], 500);
            }
            respond(true, 'Data pasien berhasil dihapus.');
            break;
        }
        default:
            respond(false, 'Aksi tidak dikenal.', [], 404);
    }
} catch (Throwable $e) {
    respond(false, 'Terjadi kesalahan server.', [], 500);
}
