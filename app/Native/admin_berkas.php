<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gmail_mailer.php';

if (!isset($_SESSION['admin'])) {
    header('Location: admin.php');
    exit;
}

if (!isset($_SESSION['csrf_admin']) || !is_string($_SESSION['csrf_admin']) || $_SESSION['csrf_admin'] === '') {
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(16));
}
$csrfAdmin = (string)$_SESSION['csrf_admin'];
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
            <p class="text-muted mb-4">Kembali ke halaman admin untuk memilih pasien.</p>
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

$statusMessage = '';
$statusType = 'info';

try {
    $db = get_db_connection();
    ensure_pernyataan_berkas_table($db);
} catch (Throwable $e) {
    $db = null;
    $statusMessage = 'Tidak bisa terhubung ke database.';
    $statusType = 'danger';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

$patient = null;
$berkas = [];

if ($db !== null) {
    $stmt = $db->prepare('SELECT id, no_rekam_medis, nama, nik, email FROM pasien WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $pasienId);
    $stmt->execute();
    $patient = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$patient) {
        http_response_code(404);
        $statusMessage = 'Data pasien tidak ditemukan.';
        $statusType = 'danger';
    } else {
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
        $berkasRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $berkas = is_array($berkasRow) ? $berkasRow : [];
    }
}

$documents = [
    'pernyataan' => 'Surat Pernyataan',
    'ktp' => 'KTP',
    'kk' => 'KK',
    'ktp_pengurus' => 'KTP Pengurus/Keluarga'
];
$missingDocs = [];
if ($patient) {
    foreach ($documents as $key => $label) {
        $hasFile = !empty($berkas[$key]);
        if (!$hasFile) {
            $missingDocs[] = $label;
        }
    }
}
$hasIncomplete = $missingDocs !== [];
$verifyUrl = 'surat_edit.php?pasien_id=' . $pasienId;
if ($notifType !== '' && $notifId > 0) {
    $verifyUrl .= '&notif_type=' . rawurlencode($notifType) . '&notif_id=' . $notifId;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'notify_incomplete_berkas') {
        $token = $_POST['csrf_admin'] ?? '';
        if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
            $statusMessage = 'Permintaan tidak valid.';
            $statusType = 'danger';
        } elseif (!$patient) {
            $statusMessage = 'Data pasien tidak ditemukan.';
            $statusType = 'danger';
        } elseif (!$hasIncomplete) {
            $statusMessage = 'Berkas sudah lengkap. Tidak ada notifikasi yang dikirim.';
            $statusType = 'info';
        } else {
            $mailResult = send_incomplete_berkas_email([
                'name' => (string)($patient['nama'] ?? ''),
                'email' => (string)($patient['email'] ?? ''),
                'mrn' => (string)($patient['no_rekam_medis'] ?? '')
            ], $missingDocs);
            if (!empty($mailResult['success'])) {
                $statusMessage = 'Email notifikasi berkas kurang lengkap berhasil dikirim.';
                $statusType = 'success';
            } else {
                $statusMessage = (string)($mailResult['message'] ?? '') ?: 'Gagal mengirim email notifikasi.';
                $statusType = 'danger';
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Berkas Pernyataan</title>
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
              <div class="admin-brand-title">Berkas Pernyataan</div>
              <?php if ($patient): ?>
                <div class="admin-brand-sub text-muted">
                  <?= h((string)($patient['nama'] ?? '')) ?>
                  <span class="mx-1">•</span>
                  No. Urut Pengajuan <span class="font-monospace"><?= h((string)($patient['id'] ?? '-')) ?></span>
                  <span class="mx-1">•</span>
                  <?= h((string)($patient['nik'] ?? '')) ?>
                </div>
              <?php endif; ?>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <a class="btn btn-outline-primary btn-sm" href="admin.php">Kembali</a>
          </div>
        </div>
      </div>
    </div>

    <?php if ($statusMessage): ?>
      <div class="alert alert-<?= h($statusType ?: 'info') ?>"><?= h($statusMessage) ?></div>
    <?php endif; ?>

    <?php if ($patient): ?>
      <div class="row g-4">
        <div class="col-lg-4">
          <div class="card glass-card shadow-sm border-0">
            <div class="card-body">
              <h3 class="h6 fw-bold mb-3">Ringkasan Pasien</h3>
              <div class="mb-2"><strong>Nama:</strong> <?= h((string)($patient['nama'] ?? '-')) ?></div>
              <div class="mb-2"><strong>No. Urut Pengajuan:</strong> <?= h((string)($patient['id'] ?? '-')) ?></div>
              <div class="mb-2"><strong>NIK:</strong> <?= h((string)($patient['nik'] ?? '-')) ?></div>
              <div class="mb-0"><strong>Email:</strong> <?= h((string)($patient['email'] ?? '-')) ?></div>
              <?php
                $confirmNotify = 'Kirim email notifikasi berkas kurang lengkap?';
                if ($hasIncomplete) {
                    $confirmNotify .= ' Berkas kurang: ' . implode(', ', $missingDocs) . '.';
                }
                $confirmNotifyJson = h(json_encode($confirmNotify, JSON_UNESCAPED_UNICODE));
              ?>
              <?php
                $notifyBtnClass = $hasIncomplete ? 'btn-warning' : 'btn-outline-warning';
                $notifyTitle = $hasIncomplete ? 'Kirim email notifikasi berkas kurang lengkap.' : 'Berkas sudah lengkap.';
              ?>
              <div class="mt-3 d-grid gap-2">
                <a class="btn btn-primary w-100" href="<?= h($verifyUrl) ?>">Verifikasi</a>
                <form method="post" class="m-0" onsubmit="return confirm(<?= $confirmNotifyJson ?>);">
                  <input type="hidden" name="action" value="notify_incomplete_berkas">
                  <input type="hidden" name="csrf_admin" value="<?= h($csrfAdmin) ?>">
                  <button class="btn <?= h($notifyBtnClass) ?> w-100" type="submit" title="<?= h($notifyTitle) ?>">Berkas Kurang Lengkap</button>
                </form>
              </div>
            </div>
          </div>
        </div>
        <div class="col-lg-8">
          <div class="berkas-grid">
            <?php foreach ($documents as $key => $label): ?>
              <?php
                $hasFile = !empty($berkas[$key]);
                $filename = (string)($berkas[$key . '_filename'] ?? '');
                $mime = (string)($berkas[$key . '_mime'] ?? '');
                $size = (int)($berkas[$key . '_size'] ?? 0);
                $viewUrl = 'berkas_file.php?pasien_id=' . $pasienId . '&doc=' . $key;
                $downloadUrl = $viewUrl . '&download=1';
              ?>
              <div class="card glass-card shadow-sm border-0 berkas-card">
                <div class="card-body">
                  <div class="d-flex align-items-start justify-content-between gap-2 mb-3">
                    <div>
                      <div class="fw-semibold"><?= h($label) ?></div>
                      <div class="text-muted small">
                        <?= $hasFile ? h($filename) : 'Belum diunggah' ?>
                        <?php if ($hasFile && $size > 0): ?>
                          <span class="mx-1">•</span><?= h(format_bytes($size)) ?>
                        <?php endif; ?>
                      </div>
                    </div>
                    <span class="badge <?= $hasFile ? 'text-bg-success' : 'text-bg-secondary' ?> admin-badge">
                      <?= $hasFile ? 'Tersedia' : 'Belum' ?>
                    </span>
                  </div>
                  <?php if ($hasFile): ?>
                    <div class="berkas-preview">
                      <img src="<?= h($viewUrl) ?>" alt="<?= h($label) ?>" loading="lazy">
                    </div>
                    <div class="berkas-actions mt-3">
                      <a class="btn btn-outline-secondary btn-sm" href="<?= h($viewUrl) ?>" target="_blank" rel="noopener">Lihat</a>
                      <a class="btn btn-outline-primary btn-sm" href="<?= h($downloadUrl) ?>">Unduh</a>
                    </div>
                  <?php else: ?>
                    <div class="text-muted small">Tidak ada file untuk dokumen ini.</div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
