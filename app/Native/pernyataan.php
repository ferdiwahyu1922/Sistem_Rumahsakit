<?php
session_start();
require_once __DIR__ . '/db.php';

$user = $_SESSION['user'] ?? null;
if (!is_array($user) || !isset($user['id'])) {
    header('Location: index.php?step=login');
    exit;
}

if (empty($_SESSION['captcha_verified'])) {
    header('Location: index.php?step=captcha');
    exit;
}

$statusMessage = '';
$statusType = 'info';
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
    $styleVersion = time();
}

try {
    $db = get_db_connection();
} catch (Throwable $e) {
    $db = null;
    $statusMessage = 'Tidak bisa terhubung ke database.';
    $statusType = 'danger';
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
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

$maxSizeRaw = 3 * 1024 * 1024;
$maxSize = effective_upload_limit($maxSizeRaw);
$allowedMime = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp'
];
$maxSizeLabel = format_bytes($maxSize);

$dbLimit = 0;
if ($db instanceof mysqli) {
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
}

if ($dbLimit > 0) {
    $maxSize = min($maxSize, max(0, $dbLimit - 16384));
    $maxSizeLabel = format_bytes($maxSize);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($db === null) {
        $statusMessage = 'Tidak bisa menyimpan berkas. Database tidak tersedia.';
        $statusType = 'danger';
    } elseif (!filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN)) {
        $statusMessage = 'Upload file dinonaktifkan di server.';
        $statusType = 'danger';
    } else {
        $pasienId = (int)$user['id'];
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
                $statusMessage = (string)$read['error'];
                $statusType = 'danger';
                break;
            }
            $files[$label] = $read;
        }

        if ($statusMessage === '') {
            try {
                ensure_pernyataan_berkas_table($db);
                $db->begin_transaction();

                $stmt = $db->prepare(
                    'INSERT INTO pernyataan_berkas (pasien_id, pernyataan_path, ktp_path, kk_path, ktp_pengurus_path)
                     VALUES (?, "", "", "", "")
                     ON DUPLICATE KEY UPDATE diperbarui_pada = CURRENT_TIMESTAMP'
                );
                $stmt->bind_param('i', $pasienId);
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
                    $stmt->bind_param('bssii', $blob, $mime, $filename, $size, $pasienId);
                    $stmt->send_long_data(0, $payload['content']);
                    $stmt->execute();
                    $stmt->close();
                }

                $db->commit();

                $_SESSION['pernyataan_accepted'] = true;
                unset($_SESSION['captcha_verified']);
                unset($_SESSION['new_registration_id']);
                $next = $_SESSION['post_captcha_redirect'] ?? '';
                unset($_SESSION['post_captcha_redirect']);
                $next = is_string($next) ? trim($next) : '';
                if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && strpos($next, "\n") === false && strpos($next, "\r") === false) {
                    header('Location: ' . $next);
                } else {
                    header('Location: surat.php');
                }
                exit;
            } catch (Throwable $e) {
                try {
                    $db->rollback();
                } catch (Throwable $e2) {
                    // abaikan
                }
                $statusMessage = 'Tidak bisa menyimpan data berkas.';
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
  <title>Surat Pernyataan - Upload Berkas</title>
  <link rel="icon" href="asset/LOGO.png" type="image/png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="Style/styles.css?v=<?= $styleVersion ?>" rel="stylesheet">
</head>
<body class="bg-light app-shell">
  <div class="container auth-container min-vh-100 d-flex align-items-center py-5">
    <div class="row w-100 g-4 justify-content-center">
      <div class="col-lg-5">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body hero-panel">
            <span class="badge bg-primary bg-gradient mb-3 text-uppercase hero-welcome">Surat Pernyataan</span>
            <h1 class="h4 fw-bold hero-title">Berkas Pernyataan</h1>
            <p class="mt-2 mb-2 hero-desc">
              Lengkapi berkas persyaratan yang kami minta untuk persyaratan pelepasan informasi.
            </p>
            <p class="mb-3 hero-desc">
              Formulir persyaratan surat pernyataan dapat diunduh di bawah ini.
            </p>
            <div class="d-flex flex-wrap gap-2">
              <button class="btn btn-primary" type="button" onclick="printPernyataan()">Unduh Surat Pernyataan</button>
            </div>
            <div class="form-text mt-2">
              Form ini harap diisi dan ditandatangani di atas materai Rp 10.000, lalu unggah pada kolom yang kami minta.
            </div>
          </div>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
              <h2 class="h5 fw-semibold mb-0">Upload Berkas</h2>
              <span class="badge text-bg-secondary">Langkah 4/4</span>
            </div>

            <?php if ($statusMessage): ?>
              <div class="alert alert-<?= h($statusType ?: 'info') ?>"><?= h($statusMessage) ?></div>
            <?php endif; ?>

            <form method="post" class="needs-validation" enctype="multipart/form-data">
              <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int)$maxSize ?>">
              <div class="mb-3">
                <label for="statementPhoto" class="form-label">Upload Foto Surat Pernyataan</label>
                <input type="file" class="form-control" id="statementPhoto" name="statement_photo" accept="image/jpeg,image/png,image/webp" required>
              </div>
              <div class="mb-3">
                <label for="ktpPhoto" class="form-label">Upload Foto KTP</label>
                <input type="file" class="form-control" id="ktpPhoto" name="ktp_photo" accept="image/jpeg,image/png,image/webp" required>
              </div>
              <div class="mb-3">
                <label for="kkPhoto" class="form-label">Upload Foto KK</label>
                <input type="file" class="form-control" id="kkPhoto" name="kk_photo" accept="image/jpeg,image/png,image/webp" required>
              </div>
              <div class="mb-3">
                <label for="ktpPengurusPhoto" class="form-label">Upload Foto KTP Pengurus/Keluarga</label>
                <input type="file" class="form-control" id="ktpPengurusPhoto" name="ktp_pengurus_photo" accept="image/jpeg,image/png,image/webp" required>
              </div>
              <div class="form-text mb-3">Format file: JPG/PNG/WEBP. Maksimal <?= h($maxSizeLabel) ?> per file.</div>
              <div class="d-flex justify-content-between align-items-center gap-2 stacked-actions">
                <a class="btn btn-link px-0" href="index.php?step=captcha">Kembali ke captcha</a>
                <div class="d-flex gap-2 button-group">
                  <button class="btn btn-light" type="reset">Reset</button>
                  <button class="btn btn-success" type="submit">Kirim &amp; Lanjut</button>
                </div>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
  <script>
    function printPernyataan() {
      var pdfUrl = 'asset/pernyataan.pdf';
      var win = window.open(pdfUrl, '_blank');
      if (!win) {
        window.location.href = pdfUrl;
        return;
      }
      var printed = false;
      var triggerPrint = function () {
        if (printed) {
          return;
        }
        printed = true;
        try {
          win.focus();
          win.print();
        } catch (e) {
        }
      };
      win.addEventListener('load', triggerPrint);
      setTimeout(triggerPrint, 1200);
    }
  </script>
  <script src="Style/script.js"></script>
</body>
</html>
