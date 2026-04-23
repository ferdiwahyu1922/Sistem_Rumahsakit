<?php
session_start();
require_once __DIR__ . '/db.php';

$isAdmin = isset($_SESSION['admin']);
$userSession = $_SESSION['user'] ?? null;
$user = null;
$mrnRaw = '';
$pasienId = 0;
$statusMessage = '';
$statusType = 'info';
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
  $styleVersion = time();
}

if (isset($_SESSION['flash_user']) && is_array($_SESSION['flash_user'])) {
  $flash = $_SESSION['flash_user'];
  unset($_SESSION['flash_user']);
  $statusMessage = (string)($flash['message'] ?? '');
  $statusType = (string)($flash['type'] ?? 'info');
}

if (!isset($_SESSION['csrf_pengajuan_surat']) || !is_string($_SESSION['csrf_pengajuan_surat']) || $_SESSION['csrf_pengajuan_surat'] === '') {
  $_SESSION['csrf_pengajuan_surat'] = bin2hex(random_bytes(16));
}
$csrfPengajuanSurat = (string)$_SESSION['csrf_pengajuan_surat'];

if ($isAdmin && isset($_GET['pasien_id'])) {
  $pasienId = (int)($_GET['pasien_id'] ?? 0);
  if ($pasienId > 0) {
	    try {
	      $db = get_db_connection();
      try {
        ensure_pasien_table($db);
      } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
      }
	      $stmt = $db->prepare('SELECT id, no_rekam_medis, nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email FROM pasien WHERE id = ? LIMIT 1');
	      $stmt->bind_param('i', $pasienId);
	      $stmt->execute();
      $row = $stmt->get_result()->fetch_assoc();
      $stmt->close();
      if ($row) {
        $mrnRaw = (string)($row['no_rekam_medis'] ?? '');
		        $user = [
	          'id' => (int)$row['id'],
	          'name' => $row['nama'],
	          'birth' => $row['tempat_tanggal_lahir'],
	          'gender' => $row['jenis_kelamin'] ?? '',
	          'nik' => $row['nik'],
	          'address' => $row['alamat'],
	          'request' => $row['surat_permintaan'],
          'request_note' => $row['surat_permintaan_catatan'] ?? '',
          'email' => $row['email']
        ];
      }
    } catch (Throwable $e) {
      // gagal ambil data pasien
      $user = null;
    }
  }
} elseif (is_array($userSession)) {
  $user = $userSession;
}

$isAdminView = $isAdmin && $pasienId > 0;

if (!is_array($user)) {
  if ($isAdmin && isset($_GET['pasien_id'])) {
    http_response_code(404);
    ?>
    <!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Data Pasien Tidak Ditemukan</title>
      <link rel="icon" href="asset/LOGO.png" type="image/png">
      <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
      <link href="Style/styles.css?v=<?= $styleVersion ?>" rel="stylesheet">
    </head>
    <body class="bg-light app-shell">
      <div class="container auth-container py-5">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <h1 class="h5 fw-bold mb-2">Data pasien tidak ditemukan</h1>
            <p class="text-muted mb-4">Periksa kembali ID pasien atau pastikan data masih ada di database.</p>
            <a class="btn btn-primary" href="admin.php">Kembali ke Admin</a>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
  }
  header('Location: index.php');
  exit;
}

function to_uppercase(string $value): string
{
  $value = (string)$value;
  if (function_exists('mb_strtoupper')) {
    return (string)mb_strtoupper($value, 'UTF-8');
  }
  return strtoupper($value);
}

function h(string $value): string
{
  return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function inline_css(string $path): void
{
  if (!is_file($path)) {
    return;
  }
  $css = file_get_contents($path);
  if ($css === false || $css === '') {
    return;
  }
  echo "<style>\n" . $css . "\n</style>\n";
}

function absolute_url(string $path): string
{
  $path = trim($path);
  if ($path === '') {
    return '';
  }
  if (preg_match('~^https?://~i', $path)) {
    return $path;
  }

  $host = (string)($_SERVER['HTTP_HOST'] ?? '');
  $host = preg_replace('/[^A-Za-z0-9\\-\\.:\\[\\]]/', '', $host);
  if ($host === '') {
    $host = 'localhost';
  }

  $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
  $scheme = $isHttps ? 'https' : 'http';

  $basePath = (string)dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''));
  $basePath = rtrim($basePath, '/\\');
  if ($basePath === '.' || $basePath === DIRECTORY_SEPARATOR) {
    $basePath = '';
  }
  if ($basePath !== '' && !preg_match('/%[0-9A-Fa-f]{2}/', $basePath)) {
    $parts = explode('/', $basePath);
    $basePath = implode('/', array_map('rawurlencode', $parts));
  }

  if ($path[0] !== '/') {
    $path = '/' . $path;
  }

  return $scheme . '://' . $host . ($basePath !== '' ? $basePath : '') . $path;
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

function load_form_surat(mysqli $db, int $pasienId, string $jenis): array
{
  if ($pasienId <= 0 || !in_array($jenis, ['resume', 'death', 'asuransi', 'jasa_rahaja'], true)) {
    return [];
  }

  $stmt = $db->prepare('SELECT data FROM form_surat WHERE pasien_id = ? AND jenis = ? LIMIT 1');
  $stmt->bind_param('is', $pasienId, $jenis);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  $raw = (string)($row['data'] ?? '');
  if ($raw === '') {
    return [];
  }

  $decoded = json_decode($raw, true);
  return is_array($decoded) ? $decoded : [];
}

function render_underline(string $value, bool $boldWhenFilled = true): void
{
  $value = trim($value);
  $filled = $value !== '';
  $class = 'rm-underline' . (($filled && $boldWhenFilled) ? ' filled' : '');
  echo '<span class="' . $class . '">';
  echo $filled ? h($value) : '&nbsp;';
  echo '</span>';
}

function render_lines(string $value, string $classes): void
{
  $value = trim($value);
  echo '<div class="' . h($classes) . '">';
  echo $value !== '' ? nl2br(h($value)) : '&nbsp;';
  echo '</div>';
}

$namaRaw = (string)($user['name'] ?? 'Pasien');
$namaUpper = to_uppercase($namaRaw);
$ttlRaw = (string)($user['birth'] ?? '');
$nikRaw = (string)($user['nik'] ?? '0000000000000000');
$requestRaw = (string)($user['request'] ?? 'resume medis');
$requestUpper = to_uppercase($requestRaw);

$view = $_GET['view'] ?? '';
$view = in_array($view, ['letter', 'resume', 'death'], true) ? $view : '';
if ($view === '') {
  $view = 'letter';
}

$expectedFormView = request_to_jenis($requestRaw);
$suratCssVersion = (int)@filemtime(__DIR__ . '/Style/surat.css');
if ($suratCssVersion <= 0) {
  $suratCssVersion = time();
}
$ringkasanCssVersion = (int)@filemtime(__DIR__ . '/Style/ringkasan.css');
if ($ringkasanCssVersion <= 0) {
  $ringkasanCssVersion = time();
}
$scriptVersion = (int)@filemtime(__DIR__ . '/Style/script.js');
if ($scriptVersion <= 0) {
  $scriptVersion = time();
}

if (!$isAdminView && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string)($_POST['action'] ?? '');
  if ($action === 'ajukan_surat') {
    $token = (string)($_POST['csrf_pengajuan_surat'] ?? '');
    if ($token === '' || !hash_equals($csrfPengajuanSurat, $token)) {
      $_SESSION['flash_user'] = [
        'message' => 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.',
        'type' => 'danger'
      ];
      header('Location: surat.php');
      exit;
    }

    $pasienIdForRequest = (int)($user['id'] ?? 0);
    if ($pasienIdForRequest <= 0) {
      $_SESSION['flash_user'] = [
        'message' => 'Data akun tidak valid. Silakan login ulang.',
        'type' => 'danger'
      ];
      header('Location: index.php?step=login');
      exit;
    }

    $selectedRequest = normalize_request_type((string)($_POST['surat'] ?? ($user['request'] ?? '')));
    $selectedNote = trim((string)($_POST['surat_catatan'] ?? ''));
    $selectedNoteLength = function_exists('mb_strlen') ? mb_strlen($selectedNote, 'UTF-8') : strlen($selectedNote);
    if (!in_array($selectedRequest, ['resume medis', 'surat kematian', 'asuransi', 'jasa rahaja', 'lain lain'], true)) {
      $_SESSION['flash_user'] = [
        'message' => 'Jenis surat tidak valid.',
        'type' => 'danger'
      ];
      header('Location: surat.php');
      exit;
    }
    if ($selectedRequest === 'lain lain' && $selectedNote === '') {
      $_SESSION['flash_user'] = [
        'message' => 'Catatan permintaan surat wajib diisi untuk opsi Lain-Lain.',
        'type' => 'danger'
      ];
      header('Location: surat.php');
      exit;
    }
    if ($selectedRequest === 'lain lain' && $selectedNoteLength > 300) {
      $_SESSION['flash_user'] = [
        'message' => 'Catatan permintaan surat maksimal 300 karakter.',
        'type' => 'danger'
      ];
      header('Location: surat.php');
      exit;
    }

    try {
      $dbReq = get_db_connection();
      try {
        ensure_pasien_table($dbReq);
      } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
      }

      $noteToSave = $selectedRequest === 'lain lain' ? $selectedNote : '';
      $stmt = $dbReq->prepare('UPDATE pasien SET surat_permintaan = ?, surat_permintaan_catatan = ? WHERE id = ?');
      $stmt->bind_param('ssi', $selectedRequest, $noteToSave, $pasienIdForRequest);
      $stmt->execute();
      $stmt->close();

      if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        $_SESSION['user']['request'] = $selectedRequest;
        $_SESSION['user']['requestNote'] = $noteToSave;
        $_SESSION['user']['requestLabel'] = ucwords($selectedRequest);
        $_SESSION['user']['request_note'] = $noteToSave;
      }

      $jenis = request_to_jenis($selectedRequest);
      $existing = load_pengajuan_surat($dbReq, $pasienIdForRequest, $jenis);

      ensure_pengajuan_surat_table($dbReq);
      $ip = $_SERVER['REMOTE_ADDR'] ?? null;
      $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

      if (!$existing) {
        $stmt = $dbReq->prepare('INSERT INTO pengajuan_surat (pasien_id, jenis, status, ip, agen_pengguna) VALUES (?, ?, \'diajukan\', ?, ?)');
        $stmt->bind_param('isss', $pasienIdForRequest, $jenis, $ip, $ua);
        $stmt->execute();
        $stmt->close();
      } else {
        $stmt = $dbReq->prepare("UPDATE pengajuan_surat SET status = 'diajukan', catatan = NULL, disetujui_pada = NULL, admin_id = NULL, diminta_pada = CURRENT_TIMESTAMP, ip = ?, agen_pengguna = ? WHERE pasien_id = ? AND jenis = ?");
        $stmt->bind_param('ssis', $ip, $ua, $pasienIdForRequest, $jenis);
        $stmt->execute();
        $stmt->close();
      }

      try {
        ensure_notifikasi_verifikasi_table($dbReq);
        $notifStmt = $dbReq->prepare('INSERT INTO notifikasi_verifikasi (pasien_id, jenis, request_raw, request_note, ip, agen_pengguna) VALUES (?, ?, ?, ?, ?, ?)');
        $notifStmt->bind_param('isssss', $pasienIdForRequest, $jenis, $selectedRequest, $noteToSave, $ip, $ua);
        $notifStmt->execute();
        $notifStmt->close();
      } catch (Throwable $e) {
        // abaikan jika gagal menyimpan notifikasi
      }

      $_SESSION['flash_user'] = [
        'message' => 'Pengajuan verifikasi berhasil dikirim. Petugas akan segera memproses.',
        'type' => 'success'
      ];
    } catch (Throwable $e) {
      $_SESSION['flash_user'] = [
        'message' => 'Gagal mengirim pengajuan. Coba beberapa saat lagi.',
        'type' => 'danger'
      ];
    }

    header('Location: surat.php');
    exit;
  }
}

if (!$isAdminView && in_array($view, ['resume', 'death'], true)) {
  if ($view !== $expectedFormView) {
    $_SESSION['flash_user'] = [
      'message' => 'Jenis surat tidak sesuai dengan pengajuan akun Anda.',
      'type' => 'warning'
    ];
    header('Location: surat.php');
    exit;
  }

  $pasienIdForGate = (int)($user['id'] ?? 0);
  $pengajuan = [];
  try {
    $dbGate = get_db_connection();
    $pengajuan = load_pengajuan_surat($dbGate, $pasienIdForGate, $expectedFormView);
  } catch (Throwable $e) {
    $pengajuan = [];
  }

  $pengajuanStatus = (string)($pengajuan['status'] ?? '');
  if ($pengajuanStatus !== 'siap_cetak') {
    $message = 'Surat belum bisa dicetak. Silakan ajukan verifikasi ke petugas.';
    $type = 'warning';
    if ($pengajuanStatus === 'diajukan') {
      $message = 'Pengajuan Anda sedang menunggu verifikasi petugas. Silakan cek kembali nanti.';
    } elseif ($pengajuanStatus === 'diproses') {
      $message = 'Pengajuan Anda sedang diproses petugas. Silakan cek kembali nanti.';
    } elseif ($pengajuanStatus === 'ditolak') {
      $type = 'danger';
      $catatan = trim((string)($pengajuan['catatan'] ?? ''));
      $message = $catatan !== '' ? ('Pengajuan ditolak: ' . $catatan) : 'Pengajuan ditolak. Silakan hubungi petugas.';
    }

    $_SESSION['flash_user'] = [
      'message' => $message,
      'type' => $type
    ];
    header('Location: surat.php');
    exit;
  }

}

if ($view === 'resume') {
	  $today = date('d/m/Y');
	  $mrnFilled = trim($mrnRaw) !== '';
	  $backTarget = $pasienId > 0 ? 'admin.php' : 'index.php';
	  $pasienSuffix = $pasienId > 0 ? ('?pasien_id=' . $pasienId) : '';
	  $editUrl = $isAdminView ? ('surat_edit.php?pasien_id=' . $pasienId) : '';
	  $pasienIdForForm = $pasienId > 0 ? $pasienId : (int)($user['id'] ?? 0);

  $formResume = [];
  try {
    $dbForm = isset($db) && $db instanceof mysqli ? $db : get_db_connection();
    $formResume = load_form_surat($dbForm, $pasienIdForForm, 'resume');
  } catch (Throwable $e) {
    $formResume = [];
  }

	  $formResume = array_merge([
	    'gender' => (string)($user['gender'] ?? ''),
	    'admission_date' => '',
	    'discharge_date' => '',
	    'length_of_stay' => '',
	    'ward' => '',
	    'admission_method' => '',
	    'dpjp' => '',
	    'doctor_team' => '',
	    'medical_history' => '',
	    'admission_reason' => '',
	    'physical_exam_mrs' => '',
	    'labs' => '',
	    'primary_diagnosis' => '',
	    'secondary_diagnosis' => '',
	    'procedures' => '',
	    'therapy' => '',
	    'consultation' => '',
	    'medications' => '',
	    'discharge_condition' => '',
	    'physical_exam_krs' => '',
	    'take_home_meds' => '',
	    'discharge_method' => '',
	    'cause_of_death' => '',
	    'followup_instructions' => '',
	    'followup_date' => '',
	    'followup_place' => '',
	    'diet_1' => '',
	    'diet_2' => '',
	    'activity_1' => '',
	    'activity_2' => '',
	    'patient_family_name' => '',
	    'dpjp_signature' => ''
	  ], is_array($formResume) ? $formResume : []);
  ?>
  <!doctype html>
  <html lang="id">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ringkasan Pulang Pasien</title>
    <link rel="icon" href="asset/LOGO.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="Style/surat.css?v=<?= $suratCssVersion ?>">
    <?php inline_css(__DIR__ . '/Style/surat.css'); ?>
    <link rel="stylesheet" href="Style/ringkasan.css?v=<?= $ringkasanCssVersion ?>">
    <?php inline_css(__DIR__ . '/Style/ringkasan.css'); ?>
  </head>
  <body class="rm-form">
	    <header class="topbar">
      <div class="brand">
        <div class="brand-mark logo">
          <img src="asset/lambang.webp" alt="Logo Kabupaten Blitar" onerror="this.parentElement.classList.add('placeholder');">
        </div>
        <div class="brand-text">
          <span class="brand-title">RSUD NGUDI WALUYO WLINGI</span>
          <small class="brand-sub">Ringkasan Pulang Pasien</small>
        </div>
      </div>
		      <div class="top-actions">
		        <button class="btn btn-secondary" type="button" onclick="window.location.href='surat.php<?= $pasienSuffix ?>'">Surat Elektronik</button>
		        <?php if ($editUrl !== ''): ?>
		          <button class="btn btn-secondary" type="button" onclick="window.location.href='<?= htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') ?>'">Verifikasi</button>
		        <?php endif; ?>
		        <button class="btn btn-primary" type="button" onclick="window.print()">Cetak</button>
		        <button class="btn back-btn" type="button" onclick="window.location.href='<?= htmlspecialchars($backTarget, ENT_QUOTES, 'UTF-8') ?>'">← Kembali</button>
		      </div>
	    </header>

    <main class="rm-preview">
      <section class="rm-page">
        <header class="rm-header">
          <div class="rm-logo">
            <img src="asset/lambang.webp" alt="Logo Kabupaten Blitar">
          </div>
          <div class="rm-header-center">
            <div class="rm-government">PEMERINTAH DAERAH KABUPATEN BLITAR</div>
            <div class="rm-hospital">RSUD "Ngudi Waluyo" Wlingi</div>
            <div class="rm-address">Jl. Dr. Soetomo No. 5 Wlingi - Kabupaten Blitar</div>
            <div class="rm-contact">Telp. (0342) 691006 Fax (0342) 691040</div>
	          </div>
	          <div class="rm-header-right">
	          </div>
	        </header>

        <div class="rm-title">RINGKASAN PULANG PASIEN</div>
        <div class="rm-subtitle">(DISCHARGE SUMMARY)</div>
        <div class="rm-divider"></div>

        <table class="rm-table">
          <tr>
            <td class="rm-label">Nomor MR</td>
            <td class="rm-colon">:</td>
            <td class="rm-field">
              <span class="rm-underline<?= $mrnFilled ? ' filled' : '' ?>">
                <?= $mrnFilled ? htmlspecialchars($mrnRaw, ENT_QUOTES, 'UTF-8') : '&nbsp;' ?>
              </span>
            </td>
	            <td class="rm-label">Jenis Kelamin</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formResume['gender'] ?? ''), false); ?></td>
	          </tr>
          <tr>
            <td class="rm-label">Nama</td>
            <td class="rm-colon">:</td>
            <td class="rm-field"><span class="rm-underline filled"><?= htmlspecialchars($namaUpper, ENT_QUOTES, 'UTF-8') ?></span></td>
            <td class="rm-label">Tgl Lahir</td>
            <td class="rm-colon">:</td>
            <td class="rm-field"><span class="rm-underline filled"><?= $ttlRaw !== '' ? htmlspecialchars($ttlRaw, ENT_QUOTES, 'UTF-8') : '&nbsp;' ?></span></td>
          </tr>
        </table>

        <table class="rm-table">
	          <tr>
	            <td class="rm-label">Tanggal Masuk</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formResume['admission_date'] ?? ''), false); ?></td>
	            <td class="rm-label">Tanggal Keluar</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formResume['discharge_date'] ?? ''), false); ?></td>
	            <td class="rm-label">Lama Dirawat</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formResume['length_of_stay'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label">Ruang Rawat</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formResume['ward'] ?? ''), false); ?></td>
	            <td class="rm-label">Cara Masuk</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field" colspan="4"><?php render_underline((string)($formResume['admission_method'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Dokter Penanggung Jawab (DPJP)</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field" colspan="7"><?php render_underline((string)($formResume['dpjp'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label">Rawat Tim Dokter</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field" colspan="7"><?php render_underline((string)($formResume['doctor_team'] ?? ''), false); ?></td>
	          </tr>
	        </table>

	        <table class="rm-table">
	          <tr>
	            <td class="rm-label wide">Riwayat Kesehatan</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['medical_history'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Alasan/Indikasi Dirawat</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['admission_reason'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Pemeriksaan Fisik (Saat MRS)</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['physical_exam_mrs'] ?? ''), 'rm-lines l4'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Laboratorium/Radiologi/<br>Penunjang Lain</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['labs'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Diagnosa Keluar Utama</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['primary_diagnosis'] ?? ''), 'rm-lines l2'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Diagnosa Keluar Sekunder</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['secondary_diagnosis'] ?? ''), 'rm-lines l2'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Tindakan/Operasi</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['procedures'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Prosedur Terapi</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['therapy'] ?? ''), 'rm-lines l2'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Konsultasi</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['consultation'] ?? ''), 'rm-lines l2'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Pengobatan Selama Dirawat</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['medications'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Kondisi Pasien Saat Pulang/<br><em>Status Present</em></td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['discharge_condition'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Pemeriksaan Fisik (Saat KRS)</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formResume['physical_exam_krs'] ?? ''), 'rm-lines l2'); ?></td>
	          </tr>
	        </table>
      </section>

      <section class="rm-page">
        <header class="rm-header">
          <div class="rm-logo">
            <img src="asset/lambang.webp" alt="Logo Kabupaten Blitar">
          </div>
          <div class="rm-header-center">
            <div class="rm-government">PEMERINTAH DAERAH KABUPATEN BLITAR</div>
            <div class="rm-hospital">RSUD "Ngudi Waluyo" Wlingi</div>
            <div class="rm-address">Ringkasan Pulang Pasien - Lanjutan</div>
	          </div>
	          <div class="rm-header-right">
	          </div>
	        </header>
        <div class="rm-divider thin"></div>

        <div class="rm-two-col">
          <div>
            <table class="rm-table rm-list-table">
	              <tr>
	                <td class="rm-label wide">Obat Yang Dibawa Pulang</td>
	                <td class="rm-colon">:</td>
	                <td class="rm-field"><?php render_lines((string)($formResume['take_home_meds'] ?? ''), 'rm-lines l3'); ?></td>
	              </tr>
	              <tr>
	                <td class="rm-label wide">Cara Keluar</td>
	                <td class="rm-colon">:</td>
	                <td class="rm-field"><?php render_underline((string)($formResume['discharge_method'] ?? ''), false); ?></td>
	              </tr>
	              <tr>
	                <td class="rm-label wide">Penyebab Kematian</td>
	                <td class="rm-colon">:</td>
	                <td class="rm-field"><?php render_underline((string)($formResume['cause_of_death'] ?? ''), false); ?></td>
	              </tr>
	              <tr>
	                <td class="rm-label wide">Instruksi Tindak Lanjut Pulang</td>
	                <td class="rm-colon">:</td>
	                <td class="rm-field"><?php render_lines((string)($formResume['followup_instructions'] ?? ''), 'rm-lines l4'); ?></td>
	              </tr>
            </table>
          </div>

          <div>
            <table class="rm-table rm-list-table">
	              <tr>
	                <td class="rm-label wide">Tanggal Kontrol</td>
	                <td class="rm-colon">:</td>
	                <td class="rm-field"><?php render_underline((string)($formResume['followup_date'] ?? ''), false); ?></td>
	              </tr>
	              <tr>
	                <td class="rm-label wide">Di</td>
	                <td class="rm-colon">:</td>
	                <td class="rm-field"><?php render_underline((string)($formResume['followup_place'] ?? ''), false); ?></td>
	              </tr>
              <tr>
                <td class="rm-label wide">Diet</td>
                <td class="rm-colon">:</td>
                <td class="rm-field">
                  <table class="rm-table rm-small">
	                    <tr>
	                      <td style="width: 18px;">1.</td>
	                      <td class="rm-colon">:</td>
	                      <td><?php render_underline((string)($formResume['diet_1'] ?? ''), false); ?></td>
	                    </tr>
	                    <tr>
	                      <td>2.</td>
	                      <td class="rm-colon">:</td>
	                      <td><?php render_underline((string)($formResume['diet_2'] ?? ''), false); ?></td>
	                    </tr>
                  </table>
                </td>
              </tr>
              <tr>
                <td class="rm-label wide">Aktivitas</td>
                <td class="rm-colon">:</td>
                <td class="rm-field">
                  <table class="rm-table rm-small">
	                    <tr>
	                      <td style="width: 18px;">1.</td>
	                      <td class="rm-colon">:</td>
	                      <td><?php render_underline((string)($formResume['activity_1'] ?? ''), false); ?></td>
	                    </tr>
	                    <tr>
	                      <td>2.</td>
	                      <td class="rm-colon">:</td>
	                      <td><?php render_underline((string)($formResume['activity_2'] ?? ''), false); ?></td>
	                    </tr>
                  </table>
                </td>
              </tr>
            </table>
          </div>
        </div>

	        <div class="rm-location">Wlingi, <?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?></div>
	        <?php $patientFamilyName = trim((string)($formResume['patient_family_name'] ?? '')); ?>
	        <div class="rm-signature">
	          <div class="rm-sign-block">
	            <div class="rm-sign-line"></div>
	            <div class="rm-sign-label">Nama Pasien/Keluarga</div>
	            <div class="rm-small"><?= $patientFamilyName !== '' ? h($patientFamilyName) : h($namaRaw) ?></div>
	          </div>
	          <div class="rm-sign-block">
	            <div class="rm-sign-line"></div>
	            <div class="rm-sign-label">Nama DPJP</div>
	            <div class="rm-small">
	              <?= h((string)(($formResume['dpjp_signature'] ?? '') !== '' ? $formResume['dpjp_signature'] : ($formResume['dpjp'] ?? ''))) ?>
	            </div>
	          </div>
	        </div>

        <div class="rm-copy-list">
          <span>1. Rekam Medis</span>
          <span>2. Tenaga Kesehatan</span>
          <span>3. Pasien/Keluarga</span>
          <span>4. Penjamin</span>
        </div>
      </section>
    </main>
    <?php if (($_GET['autoprint'] ?? '') === '1'): ?>
      <script>
        window.addEventListener('load', () => window.print());
      </script>
    <?php endif; ?>
  </body>
  </html>
  <?php
  exit;
}

$ttlPlace = '';
$ttlDate = '';
if ($ttlRaw !== '') {
  $parts = array_map('trim', explode(',', $ttlRaw, 2));
  $ttlPlace = $parts[0] ?? '';
  $ttlDate = $parts[1] ?? '';
}

if ($view === 'death') {
	  $today = date('d/m/Y');
	  $mrnFilled = trim($mrnRaw) !== '';
	  $backTarget = $pasienId > 0 ? 'admin.php' : 'index.php';
	  $pasienSuffix = $pasienId > 0 ? ('?pasien_id=' . $pasienId) : '';
	  $editUrl = $isAdminView ? ('surat_edit.php?pasien_id=' . $pasienId) : '';
	  $pasienIdForForm = $pasienId > 0 ? $pasienId : (int)($user['id'] ?? 0);

  $formDeath = [];
  try {
    $dbForm = isset($db) && $db instanceof mysqli ? $db : get_db_connection();
    $formDeath = load_form_surat($dbForm, $pasienIdForForm, 'death');
  } catch (Throwable $e) {
    $formDeath = [];
  }

	  $formDeath = array_merge([
	    'letter_number' => '',
	    'death_month_year' => '',
	    'gender' => (string)($user['gender'] ?? ''),
	    'birth_place' => $ttlPlace,
	    'birth_date' => $ttlDate,
    'address_ktp' => (string)($user['address'] ?? ''),
    'postal_code' => '',
    'residency_status' => '',
    'death_date' => '',
    'death_time' => '',
    'age_at_death' => '',
    'female_condition' => '',
    'length_of_stay' => '',
    'diagnosis_basis' => 'Rekam Medis',
    'care_plan_1' => '',
    'care_plan_2' => '',
    'care_plan_3' => '',
    'care_plan_4' => '',
    'family_receiver' => '',
    'doctor_explaining' => ''
  ], is_array($formDeath) ? $formDeath : []);
  ?>
  <!doctype html>
  <html lang="id">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Surat Keterangan Kematian</title>
    <link rel="icon" href="asset/LOGO.png" type="image/png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="Style/surat.css?v=<?= $suratCssVersion ?>">
    <?php inline_css(__DIR__ . '/Style/surat.css'); ?>
    <link rel="stylesheet" href="Style/ringkasan.css?v=<?= $ringkasanCssVersion ?>">
    <?php inline_css(__DIR__ . '/Style/ringkasan.css'); ?>
  </head>
  <body class="rm-form">
	    <header class="topbar">
      <div class="brand">
        <div class="brand-mark logo">
          <img src="asset/lambang.webp" alt="Logo Kabupaten Blitar" onerror="this.parentElement.classList.add('placeholder');">
        </div>
        <div class="brand-text">
          <span class="brand-title">RSUD NGUDI WALUYO WLINGI</span>
          <small class="brand-sub">Surat Keterangan Kematian</small>
        </div>
      </div>
		      <div class="top-actions">
		        <button class="btn btn-secondary" type="button" onclick="window.location.href='surat.php<?= $pasienSuffix ?>'">Surat Elektronik</button>
		        <?php if ($editUrl !== ''): ?>
		          <button class="btn btn-secondary" type="button" onclick="window.location.href='<?= htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') ?>'">Verifikasi</button>
		        <?php endif; ?>
		        <button class="btn btn-primary" type="button" onclick="window.print()">Cetak</button>
		        <button class="btn back-btn" type="button" onclick="window.location.href='<?= htmlspecialchars($backTarget, ENT_QUOTES, 'UTF-8') ?>'">← Kembali</button>
		      </div>
	    </header>

  <main class="rm-preview">
      <section class="rm-page">
        <header class="rm-header">
          <div class="rm-logo">
            <img src="asset/lambang.webp" alt="Logo Kabupaten Blitar">
          </div>
          <div class="rm-header-center" style="text-align:left;">
            <div class="rm-government">PEMERINTAH DAERAH KABUPATEN BLITAR</div>
            <div class="rm-hospital">RSUD "Ngudi Waluyo" Wlingi</div>
            <div class="rm-address">Jl. Dr. Soecipto No. 5 Wlingi - Kabupaten Blitar</div>
            <div class="rm-contact">Telp. (0342) 691006 Fax (0342) 691040</div>
	          </div>
	          <div class="rm-header-right">
	          </div>
	        </header>

        <div class="rm-title" style="margin-top: 10px;">SURAT KETERANGAN KEMATIAN</div>
        <div class="rm-divider thin"></div>

	        <table class="rm-table">
	          <tr>
	            <td class="rm-label wide">Nomor Surat</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['letter_number'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Bulan/Tahun Kematian</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['death_month_year'] ?? ''), false); ?></td>
	          </tr>
          <tr>
            <td class="rm-label wide">Nama RS</td>
            <td class="rm-colon">:</td>
            <td class="rm-field"><span class="rm-underline filled">RSUD NGUDI WALUYO WLINGI</span></td>
          </tr>
          <tr>
            <td class="rm-label wide">Nomor Rekam Medis</td>
            <td class="rm-colon">:</td>
            <td class="rm-field">
              <span class="rm-underline<?= $mrnFilled ? ' filled' : '' ?>">
                <?= $mrnFilled ? htmlspecialchars($mrnRaw, ENT_QUOTES, 'UTF-8') : '&nbsp;' ?>
              </span>
            </td>
          </tr>
        </table>

        <div class="rm-section-heading">Identitas Jenazah</div>
        <table class="rm-table">
          <tr>
            <td class="rm-label wide">Nama Lengkap</td>
            <td class="rm-colon">:</td>
            <td class="rm-field"><span class="rm-underline filled"><?= htmlspecialchars($namaUpper, ENT_QUOTES, 'UTF-8') ?></span></td>
          </tr>
          <tr>
            <td class="rm-label wide">NIK</td>
            <td class="rm-colon">:</td>
            <td class="rm-field"><span class="rm-underline filled"><?= htmlspecialchars($nikRaw, ENT_QUOTES, 'UTF-8') ?></span></td>
          </tr>
	          <tr>
	            <td class="rm-label wide">Jenis Kelamin</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['gender'] ?? ''), false); ?></td>
	          </tr>
	        </table>

	        <table class="rm-table">
	          <tr>
	            <td class="rm-label wide">Tempat Lahir</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['birth_place'] ?? ''), false); ?></td>
	            <td class="rm-label wide">Tanggal Lahir</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['birth_date'] ?? ''), false); ?></td>
	          </tr>
	        </table>

	        <table class="rm-table">
	          <tr>
	            <td class="rm-label wide">Alamat Sesuai KTP</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_lines((string)($formDeath['address_ktp'] ?? ''), 'rm-lines l3'); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Kode Pos</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['postal_code'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Status Kependudukan</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['residency_status'] ?? ''), false); ?></td>
	          </tr>
	        </table>

        <div class="rm-center-note">YANG BERSANGKUTAN DINYATAKAN TELAH MENINGGAL</div>

	        <table class="rm-table">
	          <tr>
	            <td class="rm-label wide">Waktu Meninggal</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['death_date'] ?? ''), false); ?></td>
	            <td class="rm-label wide">Pukul</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['death_time'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Umur Saat Meninggal</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field" colspan="4"><?php render_underline((string)($formDeath['age_at_death'] ?? ''), false); ?></td>
	          </tr>
	        </table>

	        <div class="rm-small" style="margin-top: 8px;">
	          Bila yang meninggal wanita umur 10-59 tahun, Almarhumah dalam keadaan :
	        </div>
	        <?php $femaleCondition = trim((string)($formDeath['female_condition'] ?? '')); ?>
		        <div class="rm-small" style="margin-top: 6px;">
		          - <span class="rm-underline<?= $femaleCondition !== '' ? ' filled' : '' ?>" style="display:inline-block; width: 80%;"><?= $femaleCondition !== '' ? h($femaleCondition) : '&nbsp;' ?></span>
		        </div>

        <div class="rm-spacer"></div>

	        <table class="rm-table">
	          <tr>
	            <td class="rm-label wide">Lama Dirawat</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['length_of_stay'] ?? ''), false); ?></td>
	          </tr>
	          <tr>
	            <td class="rm-label wide">Dasar Diagnosis</td>
	            <td class="rm-colon">:</td>
	            <td class="rm-field"><?php render_underline((string)($formDeath['diagnosis_basis'] ?? 'Rekam Medis'), true); ?></td>
	          </tr>
          <tr>
            <td class="rm-label wide">Rencana Pemulasaraan</td>
            <td class="rm-colon">:</td>
            <td class="rm-field">
              <table class="rm-table rm-small">
	                <tr>
	                  <td style="width: 18px;">1.</td>
	                  <td style="width: 140px;">Dikubur</td>
	                  <td class="rm-colon">:</td>
	                  <td><?php render_underline((string)($formDeath['care_plan_1'] ?? ''), false); ?></td>
	                </tr>
	                <tr>
	                  <td>2.</td>
	                  <td>Dikremasi</td>
	                  <td class="rm-colon">:</td>
	                  <td><?php render_underline((string)($formDeath['care_plan_2'] ?? ''), false); ?></td>
	                </tr>
	                <tr>
	                  <td>3.</td>
	                  <td>Transportasi ke luar kota</td>
	                  <td class="rm-colon">:</td>
	                  <td><?php render_underline((string)($formDeath['care_plan_3'] ?? ''), false); ?></td>
	                </tr>
	                <tr>
	                  <td>4.</td>
	                  <td>Transportasi ke luar negeri</td>
	                  <td class="rm-colon">:</td>
	                  <td><?php render_underline((string)($formDeath['care_plan_4'] ?? ''), false); ?></td>
	                </tr>
              </table>
            </td>
          </tr>
        </table>

	        <div class="rm-signature" style="margin-top: 26px;">
	          <div class="rm-sign-block">
	            <div class="rm-sign-line"></div>
	            <div class="rm-sign-label">Pihak keluarga yang menerima</div>
	            <div class="rm-small"><?= h((string)($formDeath['family_receiver'] ?? '')) ?></div>
	          </div>
	          <div class="rm-sign-block">
	            <div class="rm-sign-line"></div>
	            <div class="rm-sign-label">Dokter yang menerangkan</div>
	            <div class="rm-small"><?= h((string)($formDeath['doctor_explaining'] ?? '')) ?></div>
	          </div>
	        </div>

        <div class="rm-location">Wlingi, <?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?></div>
      </section>
    </main>
    <?php if (($_GET['autoprint'] ?? '') === '1'): ?>
      <script>
        window.addEventListener('load', () => window.print());
      </script>
    <?php endif; ?>
  </body>
  </html>
  <?php
  exit;
}

$nama = htmlspecialchars($namaUpper, ENT_QUOTES, 'UTF-8');
$kkNumber = htmlspecialchars($nikRaw, ENT_QUOTES, 'UTF-8');
$requestNote = (string)($user['request_note'] ?? ($user['requestNote'] ?? ''));
$requestTypeRaw = strtolower(trim($requestRaw));
$requestTypeLabel = $requestUpper;
if ($requestTypeRaw === 'lain lain') {
  $requestTypeLabel = 'Lain-Lain';
  $noteClean = trim($requestNote);
  if ($noteClean !== '') {
    $requestTypeLabel .= ': ' . $noteClean;
  }
}
$requestType = htmlspecialchars($requestTypeLabel, ENT_QUOTES, 'UTF-8');

$backTarget = $pasienId > 0 ? 'admin.php' : 'index.php';
$formView = $expectedFormView;

$pengajuan = [];
$pengajuanStatus = '';
$pengajuanCatatan = '';
$canPrint = $isAdminView;

if (!$canPrint) {
  try {
    $dbStatus = get_db_connection();
    $pasienIdForStatus = (int)($user['id'] ?? 0);
    $pengajuan = load_pengajuan_surat($dbStatus, $pasienIdForStatus, $formView);
    $pengajuanStatus = (string)($pengajuan['status'] ?? '');
    $pengajuanCatatan = trim((string)($pengajuan['catatan'] ?? ''));
  } catch (Throwable $e) {
    $pengajuan = [];
    $pengajuanStatus = '';
  }

  $canPrint = $pengajuanStatus === 'siap_cetak';
}

$buttonDisabled = false;
$initialButtonLabel = 'Verifikasi Petugas';
$repeatButtonLabel = 'Verifikasi Ulang';
$showInitialRequest = !$isAdminView && $pengajuanStatus === '';
$showRepeatRequest = !$isAdminView && $pengajuanStatus !== '';
$requestPanelTitle = $repeatButtonLabel;
$requestPanelSubtitle = 'Ajukan ulang jika ada perubahan data atau jenis surat.';
if ($pengajuanStatus === 'ditolak') {
  $requestPanelSubtitle = 'Ajukan ulang setelah memperbaiki data yang ditolak.';
} elseif ($pengajuanStatus === 'siap_cetak') {
  $requestPanelSubtitle = 'Ajukan ulang jika membutuhkan surat tambahan.';
} elseif (in_array($pengajuanStatus, ['diajukan', 'diproses'], true)) {
  $requestPanelSubtitle = 'Ajukan ulang jika ada perubahan data penting.';
}

$statusLabel = 'Belum diajukan';
$statusTone = 'tone-warning';
if ($canPrint) {
  $statusLabel = 'Verifikasi Selesai';
  $statusTone = 'tone-success';
} elseif ($pengajuanStatus === 'diajukan') {
  $statusLabel = 'Menunggu Verifikasi';
  $statusTone = 'tone-warning';
} elseif ($pengajuanStatus === 'diproses') {
  $statusLabel = 'Diproses Petugas';
  $statusTone = 'tone-info';
} elseif ($pengajuanStatus === 'ditolak') {
  $statusLabel = 'Ditolak';
  $statusTone = 'tone-danger';
}

	?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Surat Elektronik - Dokumen Kependudukan</title>
  <link rel="icon" href="asset/LOGO.png" type="image/png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="Style/surat.css?v=<?= $suratCssVersion ?>">
  <?php inline_css(__DIR__ . '/Style/surat.css'); ?>
</head>
<body class="surat-page">
  <header class="topbar">
    <div class="brand">
      <div class="brand-mark logo">
        <img src="asset/LOGO.png" alt="Logo Kabupaten Blitar" onerror="this.parentElement.classList.add('placeholder');">
      </div>
      <div class="brand-text">
        <span class="brand-title">RSUD NGUDI WALUYO WLINGI</span>
        <small class="brand-sub">Surat Elektronik Rekam Medis</small>
      </div>
    </div>
	    <div class="top-actions">
	      <button class="btn back-btn" type="button" onclick="window.location.href='<?= htmlspecialchars($backTarget, ENT_QUOTES, 'UTF-8') ?>'">← Kembali</button>
	    </div>
	  </header>

  <main class="letter">
    <header class="letter__header">
      <div class="header-content">
        <h1 class="eyebrow">RSUD NGUDI WALUYO WLINGI</h1>
        <p class="lede">Melalui surat elektronik telah resmi diterbitkan serta di tanda tangani secara elektronik oleh petugas berwenang di RSUD NGUDI WALUYO WLINGI</p>
        <div class="meta-row">
          <span class="meta-pill">Ditandatangani elektronik</span>
          <span class="meta-pill <?= htmlspecialchars($statusTone, ENT_QUOTES, 'UTF-8') ?>">Status: <?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </div>
    </header>

    <section class="letter__body">
      <?php if ($statusMessage): ?>
        <div class="alert alert-<?= htmlspecialchars($statusType ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($statusMessage, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <?php if (!$isAdminView && !$canPrint): ?>
        <div class="alert alert-info">
          <?= in_array($pengajuanStatus, ['diajukan', 'diproses'], true)
            ? 'Tunggu 5 menit, petugas sedang memproses data. Tunggu pesan email masuk.'
            : 'Ajukan verifikasi agar petugas dapat memproses data Anda.' ?>
        </div>
        <?php if ($pengajuanStatus === 'ditolak' && $pengajuanCatatan !== ''): ?>
          <div class="alert alert-danger">Catatan petugas: <?= htmlspecialchars($pengajuanCatatan, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
      <?php endif; ?>

      <div class="info-grid">
        <div class="info-block">
          <div class="info-line">
            <div class="info-label">No. KK</div>
            <div class="info-value" id="kkNumber"><?= $kkNumber ?></div>
          </div>
          <div class="info-line">
            <div class="info-label">Nama Keluarga</div>
            <div class="info-value" id="headName"><?= $nama ?></div>
          </div>
          <div class="info-line">
            <div class="info-label">Jenis Surat Diminta</div>
            <div class="info-value" id="requestType"><?= $requestType ?></div>
          </div>
        </div>
	        <div class="info-block slim">
	          <div class="highlight-card">
	            <p class="lead">
	              <?= $canPrint
	                ? 'Verifikasi selesai. Surat sudah dikirim ke email Anda.'
	                : 'Tunggu 5 menit, petugas sedang memproses data. Tunggu pesan email masuk.' ?>
	            </p>
	            <div class="small text-muted text-center">
	              <?= $canPrint
	                ? 'Jika belum menerima email, silakan periksa folder Spam/Promosi.'
	                : 'Status akan diperbarui setelah petugas memverifikasi data.' ?>
	            </div>
            <?php if (!$isAdminView): ?>
              <?php if ($showInitialRequest): ?>
                <form method="post" class="request-form needs-validation">
                  <input type="hidden" name="action" value="ajukan_surat">
                  <input type="hidden" name="csrf_pengajuan_surat" value="<?= htmlspecialchars($csrfPengajuanSurat, ENT_QUOTES, 'UTF-8') ?>">
                  <div class="request-fields">
                    <label class="request-label" for="requestSelect">Jenis Surat</label>
                    <select class="request-control" id="requestSelect" name="surat" required>
                      <option value="resume medis" <?= $requestTypeRaw === 'resume medis' ? 'selected' : '' ?>>Resume Medis</option>
                      <option value="surat kematian" <?= $requestTypeRaw === 'surat kematian' ? 'selected' : '' ?>>Surat Kematian</option>
                      <option value="asuransi" <?= $requestTypeRaw === 'asuransi' ? 'selected' : '' ?>>Asuransi</option>
                      <option value="jasa rahaja" <?= $requestTypeRaw === 'jasa rahaja' ? 'selected' : '' ?>>Jasa Rahaja</option>
                      <option value="lain lain" <?= $requestTypeRaw === 'lain lain' ? 'selected' : '' ?>>Lain-Lain</option>
                    </select>
                    <div class="request-note <?= $requestTypeRaw === 'lain lain' ? '' : 'd-none' ?>" id="requestNoteGroup">
                      <label class="request-label" for="requestNote">Catatan Permintaan (Lain-Lain)</label>
                      <textarea class="request-control" id="requestNote" name="surat_catatan" rows="3" maxlength="300" <?= $requestTypeRaw === 'lain lain' ? 'required' : '' ?>><?= htmlspecialchars($requestNote, ENT_QUOTES, 'UTF-8') ?></textarea>
                      <div class="request-help">Maksimal 300 karakter.</div>
                    </div>
                  </div>
                  <div class="qr-actions">
                    <button class="btn btn-primary" type="submit" <?= $buttonDisabled ? 'disabled' : '' ?>>
                      <?= htmlspecialchars($initialButtonLabel, ENT_QUOTES, 'UTF-8') ?>
                    </button>
                  </div>
                </form>
              <?php endif; ?>
              <p class="hint">
                <?= $canPrint ? 'Verifikasi selesai. Surat sudah dikirim ke email Anda.' : 'Ajukan verifikasi, lalu tunggu petugas memproses data dan pesan email masuk.' ?>
              </p>
              <div class="qr-actions gmail-actions">
                <a class="btn btn-gmail" href="https://mail.google.com/mail/u/0/#inbox" target="_blank" rel="noopener">Buka Gmail</a>
              </div>
            <?php endif; ?>
	          </div>
	        </div>
      </div>

      <?php if ($showRepeatRequest): ?>
        <div class="request-panel">
          <div class="request-panel__header">
            <div>
              <div class="request-panel__title"><?= h($requestPanelTitle) ?></div>
              <div class="request-panel__sub"><?= h($requestPanelSubtitle) ?></div>
            </div>
          </div>
          <form method="post" class="request-form request-form--panel needs-validation">
            <input type="hidden" name="action" value="ajukan_surat">
            <input type="hidden" name="csrf_pengajuan_surat" value="<?= htmlspecialchars($csrfPengajuanSurat, ENT_QUOTES, 'UTF-8') ?>">
            <div class="request-fields">
              <label class="request-label" for="requestSelect">Jenis Surat</label>
              <select class="request-control" id="requestSelect" name="surat" required>
                <option value="resume medis" <?= $requestTypeRaw === 'resume medis' ? 'selected' : '' ?>>Resume Medis</option>
                <option value="surat kematian" <?= $requestTypeRaw === 'surat kematian' ? 'selected' : '' ?>>Surat Kematian</option>
                <option value="asuransi" <?= $requestTypeRaw === 'asuransi' ? 'selected' : '' ?>>Asuransi</option>
                <option value="jasa rahaja" <?= $requestTypeRaw === 'jasa rahaja' ? 'selected' : '' ?>>Jasa Rahaja</option>
                <option value="lain lain" <?= $requestTypeRaw === 'lain lain' ? 'selected' : '' ?>>Lain-Lain</option>
              </select>
              <div class="request-note <?= $requestTypeRaw === 'lain lain' ? '' : 'd-none' ?>" id="requestNoteGroup">
                <label class="request-label" for="requestNote">Catatan Permintaan (Lain-Lain)</label>
                <textarea class="request-control" id="requestNote" name="surat_catatan" rows="3" maxlength="300" <?= $requestTypeRaw === 'lain lain' ? 'required' : '' ?>><?= htmlspecialchars($requestNote, ENT_QUOTES, 'UTF-8') ?></textarea>
                <div class="request-help">Maksimal 300 karakter.</div>
              </div>
            </div>
            <div class="request-actions">
              <button class="btn btn-primary" type="submit" <?= $buttonDisabled ? 'disabled' : '' ?>>
                <?= htmlspecialchars($repeatButtonLabel, ENT_QUOTES, 'UTF-8') ?>
              </button>
            </div>
          </form>
        </div>
      <?php endif; ?>

      <div class="alert alert-warning">
        Informasi ini bersifat pribadi dan rahasia. Jangan bagikan isi surat elektronik ini kepada pihak yang tidak berwenang.
      </div>
    </section>

    <footer class="footer">
      <div>
        <strong>RSUD NGUDI WALUYO WLINGI</strong>
      </div>
    </footer>
  </main>
  <?php if (!$isAdminView): ?>
    <script>
      (() => {
        const select = document.getElementById('requestSelect');
        const noteGroup = document.getElementById('requestNoteGroup');
        const noteInput = document.getElementById('requestNote');
        const requestTypeEl = document.getElementById('requestType');
        if (!select || !requestTypeEl) return;

        const labels = {
          'resume medis': 'Resume Medis',
          'surat kematian': 'Surat Kematian',
          'asuransi': 'Asuransi',
          'jasa rahaja': 'Jasa Rahaja',
          'lain lain': 'Lain-Lain'
        };

        const update = () => {
          const value = String(select.value || '').trim().toLowerCase();
          const showNote = value === 'lain lain';
          if (noteGroup) {
            noteGroup.classList.toggle('d-none', !showNote);
          }
          if (noteInput) {
            noteInput.required = showNote;
            if (!showNote) {
              noteInput.value = '';
            }
          }
          let label = labels[value] || 'Resume Medis';
          if (showNote && noteInput) {
            const note = noteInput.value.trim();
            if (note !== '') {
              label = `${label}: ${note}`;
            }
          }
          requestTypeEl.textContent = label;
        };

        select.addEventListener('change', update);
        if (noteInput) {
          noteInput.addEventListener('input', update);
        }
        update();
      })();
    </script>
    <script src="Style/script.js?v=<?= $scriptVersion ?>"></script>
  <?php endif; ?>
</body>
</html>
