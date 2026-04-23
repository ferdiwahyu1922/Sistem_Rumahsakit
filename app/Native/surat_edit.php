<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gmail_mailer.php';

if (!isset($_SESSION['admin'])) {
    header('Location: admin.php');
    exit;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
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
        return 'Surat Keterangan Kematian';
    }
    if ($jenis === 'asuransi') {
        return 'Asuransi';
    }
    if ($jenis === 'jasa_rahaja') {
        return 'Jasa Rahaja';
    }
    return 'Resume Medis';
}

function parse_ini_size(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    $last = strtolower($value[strlen($value) - 1]);
    $number = (float)$value;
    switch ($last) {
        case 'g':
            $number *= 1024;
        case 'm':
            $number *= 1024;
        case 'k':
            $number *= 1024;
            break;
        default:
            break;
    }
    return (int)round($number);
}

function format_mb(int $bytes): string
{
    if ($bytes <= 0) {
        return '0';
    }
    return number_format($bytes / 1048576, 1, ',', '.');
}

function simplify_email_error(string $detail): string
{
    $detail = trim($detail);
    if ($detail === '') {
        return '';
    }
    $lower = strtolower($detail);
    if (strpos($detail, '534-5.7.9') !== false || strpos($lower, 'webloginrequired') !== false) {
        return 'Gmail menolak login. Silakan login ke Gmail di browser lalu buat App Password baru.';
    }
    if (strpos($lower, 'authentication') !== false || strpos($lower, 'auth') !== false) {
        return 'Autentikasi SMTP gagal. Periksa App Password Gmail.';
    }
    if (strpos($lower, 'connect') !== false || strpos($lower, 'connection') !== false) {
        return 'Tidak bisa terhubung ke SMTP Gmail. Periksa koneksi internet.';
    }
    $detail = preg_replace('/\\s+/', ' ', $detail);
    if (strlen($detail) > 140) {
        $detail = substr($detail, 0, 137) . '...';
    }
    return $detail;
}

$statusMessage = '';
$statusType = 'info';
$scriptVersion = (int)@filemtime(__DIR__ . '/Style/script.js');
if ($scriptVersion <= 0) {
    $scriptVersion = time();
}
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
    $styleVersion = time();
}

$pasienId = (int)($_GET['pasien_id'] ?? 0);
if ($pasienId <= 0) {
    http_response_code(400);
    ?>
    <!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Pasien Tidak Valid</title>
      <link rel="icon" href="asset/LOGO.png" type="image/png">
      <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
      <link href="Style/styles.css?v=<?= $styleVersion ?>" rel="stylesheet">
    </head>
    <body class="bg-light app-shell admin-page">
      <div class="container auth-container py-5">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <h1 class="h5 fw-bold mb-2">ID pasien tidak valid</h1>
            <p class="text-muted mb-4">Buka halaman ini melalui tombol Verifikasi dari panel admin.</p>
            <a class="btn btn-primary" href="admin.php">Kembali ke Admin</a>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

try {
    $db = get_db_connection();
    try {
        ensure_pasien_table($db);
    } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
    }
} catch (Throwable $e) {
    http_response_code(500);
    ?>
    <!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Gagal Terhubung</title>
      <link rel="icon" href="asset/LOGO.png" type="image/png">
      <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
      <link href="Style/styles.css?v=<?= $styleVersion ?>" rel="stylesheet">
    </head>
    <body class="bg-light app-shell admin-page">
      <div class="container auth-container py-5">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <h1 class="h5 fw-bold mb-2">Database tidak dapat diakses</h1>
            <p class="text-muted mb-4">Periksa koneksi database pada <code>db.php</code>, lalu coba lagi.</p>
            <a class="btn btn-primary" href="admin.php">Kembali ke Admin</a>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

$stmt = $db->prepare('SELECT id, no_rekam_medis, nama, tempat_tanggal_lahir, nik, surat_permintaan, surat_permintaan_catatan, email, dibuat_pada, diperbarui_pada FROM pasien WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $pasienId);
$stmt->execute();
$patientRow = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$patientRow) {
    http_response_code(404);
    ?>
    <!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Pasien Tidak Ditemukan</title>
      <link rel="icon" href="asset/LOGO.png" type="image/png">
      <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
      <link href="Style/styles.css?v=<?= $styleVersion ?>" rel="stylesheet">
    </head>
    <body class="bg-light app-shell admin-page">
      <div class="container auth-container py-5">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <h1 class="h5 fw-bold mb-2">Data pasien tidak ditemukan</h1>
            <p class="text-muted mb-4">Periksa kembali ID pasien atau pastikan data masih ada.</p>
            <a class="btn btn-primary" href="admin.php">Kembali ke Admin</a>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

$notifType = (string)($_GET['notif_type'] ?? '');
$notifType = in_array($notifType, ['register', 'print', 'verify'], true) ? $notifType : '';
$notifId = (int)($_GET['notif_id'] ?? 0);
if ($notifType !== '' && $notifId > 0) {
    try {
        if ($notifType === 'register') {
            ensure_notifikasi_pendaftaran_table($db);
            $stmt = $db->prepare('UPDATE notifikasi_pendaftaran SET dibaca_pada = CURRENT_TIMESTAMP WHERE id = ? AND pasien_id = ?');
        } elseif ($notifType === 'print') {
            ensure_permintaan_cetak_table($db);
            $stmt = $db->prepare('UPDATE permintaan_cetak SET dibaca_pada = CURRENT_TIMESTAMP WHERE id = ? AND pasien_id = ?');
        } else {
            ensure_notifikasi_verifikasi_table($db);
            $stmt = $db->prepare('UPDATE notifikasi_verifikasi SET dibaca_pada = CURRENT_TIMESTAMP WHERE id = ? AND pasien_id = ?');
        }
        $stmt->bind_param('ii', $notifId, $pasienId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // abaikan
    }
}

$notifRequestRaw = '';
$notifRequestNote = '';
$notifJenis = '';
if ($notifType === 'verify' && $notifId > 0) {
    try {
        ensure_notifikasi_verifikasi_table($db);
        $stmt = $db->prepare('SELECT jenis, request_raw, request_note FROM notifikasi_verifikasi WHERE id = ? AND pasien_id = ? LIMIT 1');
        $stmt->bind_param('ii', $notifId, $pasienId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $notifJenis = (string)($row['jenis'] ?? '');
            $notifRequestRaw = (string)($row['request_raw'] ?? '');
            $notifRequestNote = (string)($row['request_note'] ?? '');
        }
    } catch (Throwable $e) {
        // abaikan jika gagal mengambil detail notifikasi
    }
}

$requestRaw = $notifRequestRaw !== '' ? $notifRequestRaw : (string)($patientRow['surat_permintaan'] ?? '');
$jenis = $notifJenis !== '' ? $notifJenis : request_to_jenis($requestRaw);
$jenisLabel = jenis_label($jenis);
if (normalize_request_type($requestRaw) === 'lain lain') {
    $jenisLabel = 'Lain-Lain';
}
$requestNote = $notifRequestRaw !== '' ? trim($notifRequestNote) : trim((string)($patientRow['surat_permintaan_catatan'] ?? ''));
$showRequestNote = normalize_request_type($requestRaw) === 'lain lain' && $requestNote !== '';
$pageTitle = 'Verifikasi ' . $jenisLabel;
$adminId = (int)($_SESSION['admin']['id'] ?? 0);

if (!isset($_SESSION['csrf_surat_edit']) || !is_string($_SESSION['csrf_surat_edit']) || $_SESSION['csrf_surat_edit'] === '') {
    $_SESSION['csrf_surat_edit'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['csrf_surat_edit'];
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
$uploadMaxLabel = format_mb($effectiveUploadMax);

$pengajuan = null;
try {
    ensure_pengajuan_surat_table($db);
    $stmt = $db->prepare('SELECT status, catatan, diminta_pada, diperbarui_pada, disetujui_pada FROM pengajuan_surat WHERE pasien_id = ? AND jenis = ? LIMIT 1');
    $stmt->bind_param('is', $pasienId, $jenis);
    $stmt->execute();
    $pengajuan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $e) {
    $pengajuan = null;
}

$pengajuanStatus = (string)($pengajuan['status'] ?? '');
$pengajuanCatatan = trim((string)($pengajuan['catatan'] ?? ''));

if ($pengajuanStatus === 'diajukan') {
    try {
        $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'diproses', admin_id = NULLIF(?, 0) WHERE pasien_id = ? AND jenis = ? AND status = 'diajukan'");
        $stmt->bind_param('iis', $adminId, $pasienId, $jenis);
        $stmt->execute();
        $stmt->close();
        $pengajuanStatus = 'diproses';
    } catch (Throwable $e) {
        // abaikan
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        $statusMessage = 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.';
        $statusType = 'danger';
    } else {
        $postedPasienId = (int)($_POST['pasien_id'] ?? 0);
        if ($postedPasienId !== $pasienId) {
            $statusMessage = 'ID pasien tidak cocok.';
            $statusType = 'danger';
        } elseif ($pengajuanStatus === '') {
            $statusMessage = 'Belum ada pengajuan surat yang bisa diverifikasi.';
            $statusType = 'warning';
        } else {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'approve') {
                $upload = $_FILES['surat_pdf'] ?? null;
                if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    $statusMessage = 'Upload surat PDF wajib diisi untuk mengirim email.';
                    $statusType = 'warning';
                } else {
                    $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_OK);
                    if ($uploadError !== UPLOAD_ERR_OK) {
                        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                            $statusMessage = 'Ukuran surat PDF melebihi batas server (' . $uploadMaxLabel . ' MB).';
                        } elseif ($uploadError === UPLOAD_ERR_PARTIAL) {
                            $statusMessage = 'File hanya terunggah sebagian. Coba unggah ulang.';
                        } elseif ($uploadError === UPLOAD_ERR_NO_TMP_DIR) {
                            $statusMessage = 'Folder temporary tidak ditemukan.';
                        } elseif ($uploadError === UPLOAD_ERR_CANT_WRITE) {
                            $statusMessage = 'Gagal menulis file ke disk.';
                        } elseif ($uploadError === UPLOAD_ERR_EXTENSION) {
                            $statusMessage = 'Upload dihentikan oleh ekstensi PHP.';
                        } else {
                            $statusMessage = 'Upload surat PDF gagal. Coba unggah ulang.';
                        }
                        $statusType = 'danger';
                    } else {
                        $fileSize = (int)($upload['size'] ?? 0);
                        if ($fileSize <= 0 || $fileSize > $effectiveUploadMax) {
                            $statusMessage = 'Ukuran surat PDF maksimal ' . $uploadMaxLabel . ' MB.';
                            $statusType = 'warning';
                        } else {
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
                            $statusMessage = 'File harus berupa PDF.';
                            $statusType = 'warning';
                        } else {
                            $fileContent = @file_get_contents($tmpPath);
                            if ($fileContent === false || $fileContent === '') {
                                $statusMessage = 'Tidak bisa membaca file PDF.';
                                $statusType = 'danger';
                            } else {
                                try {
                                    $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'siap_cetak', catatan = NULL, disetujui_pada = CURRENT_TIMESTAMP, admin_id = NULLIF(?, 0) WHERE pasien_id = ? AND jenis = ?");
                                    $stmt->bind_param('iis', $adminId, $pasienId, $jenis);
                                    $stmt->execute();
                                    $stmt->close();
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
                                    $emailResult = ['success' => false, 'message' => ''];
                                    if (function_exists('send_surat_verification_email')) {
                                        $emailResult = send_surat_verification_email([
                                            'id' => $pasienId,
                                            'name' => $patientRow['nama'] ?? '',
                                            'email' => $patientRow['email'] ?? '',
                                            'mrn' => $patientRow['no_rekam_medis'] ?? '',
                                            'request_raw' => $requestRaw,
                                            'request_note' => $requestNote
                                        ], $jenis, [
                                            'filename' => (string)($upload['name'] ?? 'surat.pdf'),
                                            'mime' => $mime !== '' ? $mime : 'application/pdf',
                                            'content' => $fileContent
                                        ]);
                                    } else {
                                        $emailResult = ['success' => false, 'message' => 'Pengirim email belum tersedia.'];
                                    }

                                    $flashMessage = 'Pengajuan disetujui.';
                                    $flashType = 'success';
                                    if (!empty($emailResult['success'])) {
                                        $flashMessage .= ' Surat sudah dikirim ke email pasien.';
                                    } else {
                                        $flashType = 'warning';
                                        $detail = simplify_email_error((string)($emailResult['message'] ?? ''));
                                        $flashMessage .= $detail !== '' ? (' Email belum terkirim: ' . $detail) : ' Email belum terkirim.';
                                    }

                                    $_SESSION['flash_admin'] = [
                                        'message' => $flashMessage,
                                        'type' => $flashType
                                    ];
                                    header('Location: admin.php');
                                    exit;
                                } catch (Throwable $e) {
                                    $statusMessage = 'Gagal menyetujui pengajuan. Coba lagi.';
                                    $statusType = 'danger';
                                }
                            }
                        }
                        }
                    }
                }
            } elseif ($action === 'reject') {
                $catatan = trim((string)($_POST['catatan'] ?? ''));
                if ($catatan === '') {
                    $statusMessage = 'Catatan wajib diisi untuk menolak pengajuan.';
                    $statusType = 'warning';
                } else {
                    try {
                        $stmt = $db->prepare("UPDATE pengajuan_surat SET status = 'ditolak', catatan = ?, disetujui_pada = NULL, admin_id = NULLIF(?, 0) WHERE pasien_id = ? AND jenis = ?");
                        $stmt->bind_param('siis', $catatan, $adminId, $pasienId, $jenis);
                        $stmt->execute();
                        $stmt->close();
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
                        $_SESSION['flash_admin'] = [
                            'message' => 'Pengajuan ditolak.',
                            'type' => 'success'
                        ];
                        header('Location: admin.php');
                        exit;
                    } catch (Throwable $e) {
                        $statusMessage = 'Gagal menolak pengajuan. Coba lagi.';
                        $statusType = 'danger';
                    }
                }
            } else {
                $statusMessage = 'Aksi tidak valid.';
                $statusType = 'danger';
            }
        }
    }
}

$statusBadgeClass = 'text-bg-secondary';
$statusLabel = 'Belum diajukan';
if ($pengajuanStatus === 'diproses') {
    $statusBadgeClass = 'text-bg-info';
    $statusLabel = 'Diproses';
} elseif ($pengajuanStatus === 'siap_cetak') {
    $statusBadgeClass = 'text-bg-success';
    $statusLabel = 'Disetujui';
} elseif ($pengajuanStatus === 'ditolak') {
    $statusBadgeClass = 'text-bg-danger';
    $statusLabel = 'Ditolak';
} elseif ($pengajuanStatus === 'diajukan') {
    $statusBadgeClass = 'text-bg-warning';
    $statusLabel = 'Menunggu';
}

$updatedAt = (string)($patientRow['diperbarui_pada'] ?? $patientRow['dibuat_pada'] ?? '-');
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($pageTitle) ?> - Admin</title>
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
              <div class="admin-brand-title"><?= h($pageTitle) ?></div>
              <div class="admin-brand-sub text-muted">
                <?= h((string)($patientRow['nama'] ?? '')) ?>
                <span class="mx-1">•</span>
                No. Urut Pengajuan <span class="font-monospace"><?= h((string)($patientRow['id'] ?? '-')) ?></span>
                <span class="mx-1">•</span>
                <?= h((string)($patientRow['nik'] ?? '')) ?>
              </div>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <a class="btn btn-light btn-sm" href="admin.php">Kembali</a>
          </div>
        </div>
      </div>
    </div>

    <?php if ($statusMessage): ?>
      <div class="alert alert-<?= h($statusType ?: 'info') ?>"><?= h($statusMessage) ?></div>
    <?php endif; ?>

    <div class="card glass-card shadow-sm border-0 mb-4">
      <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div>
            <div class="fw-semibold"><?= h($jenisLabel) ?></div>
            <?php if ($showRequestNote): ?>
              <div class="admin-request-note mt-2" title="<?= h($requestNote) ?>">
                <span class="admin-request-note__label">Catatan:</span>
                <span class="admin-request-note__text"><?= h($requestNote) ?></span>
              </div>
            <?php endif; ?>
            <div class="small text-muted">Update pasien: <?= h($updatedAt) ?></div>
          </div>
          <span class="badge <?= h($statusBadgeClass) ?>"><?= h($statusLabel) ?></span>
        </div>

        <?php if ($pengajuanStatus === ''): ?>
          <div class="alert alert-warning mt-3 mb-0">Belum ada pengajuan surat untuk pasien ini.</div>
        <?php elseif ($pengajuanStatus === 'ditolak' && $pengajuanCatatan !== ''): ?>
          <div class="alert alert-danger mt-3 mb-0">Catatan penolakan: <?= h($pengajuanCatatan) ?></div>
        <?php elseif ($pengajuanStatus === 'siap_cetak'): ?>
          <div class="alert alert-success mt-3 mb-0">Pengajuan sudah disetujui. Surat sudah dikirim ke email pasien.</div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($pengajuanStatus !== ''): ?>
      <form method="post" class="card glass-card shadow-sm border-0 needs-validation" enctype="multipart/form-data">
        <div class="card-body">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="pasien_id" value="<?= (int)$pasienId ?>">

          <div class="mb-3">
            <label class="form-label" for="catatan">Catatan (wajib jika ditolak)</label>
            <textarea class="form-control" id="catatan" name="catatan" rows="3" placeholder="Isi alasan penolakan jika pengajuan ditolak." data-require-on="reject"><?= h($pengajuanCatatan) ?></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label" for="suratPdf">Upload Surat PDF (untuk dikirim ke email pasien)</label>
            <input type="file" class="form-control" id="suratPdf" name="surat_pdf" accept="application/pdf" data-require-on="approve">
            <div class="form-text">Format PDF, maksimal <?= h($uploadMaxLabel) ?> MB. Wajib diisi saat menyetujui.</div>
          </div>

          <div class="d-flex flex-wrap gap-2 justify-content-end">
            <button class="btn btn-outline-danger" type="submit" name="action" value="reject" onclick="return confirm('Tolak pengajuan ini?');">Tolak</button>
            <button class="btn btn-primary" type="submit" name="action" value="approve" onclick="return confirm('Setujui pengajuan ini?');">Setujui</button>
          </div>
        </div>
      </form>
    <?php endif; ?>
  </div>
  <script src="Style/script.js?v=<?= $scriptVersion ?>"></script>
</body>
</html>
