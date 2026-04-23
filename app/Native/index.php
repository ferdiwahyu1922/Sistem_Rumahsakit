<?php
session_start();
require_once __DIR__ . '/db.php';

$step = $_GET['step'] ?? 'register';
$step = in_array($step, ['register', 'login', 'captcha'], true) ? $step : 'register';
if ($step === 'captcha' && !isset($_SESSION['user'])) {
    $step = 'login';
}
$statusMessage = '';
$statusType = '';
$scriptVersion = (int)@filemtime(__DIR__ . '/Style/script.js');
if ($scriptVersion <= 0) {
    $scriptVersion = time();
}
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
    $styleVersion = time();
}

// Simpan nilai lama agar form tidak kosong setelah gagal
$old = [
    'nama' => '',
    'ttl' => '',
    'gender' => '',
    'nik' => '',
    'no_rekam_medis' => '',
    'alamat' => '',
    'surat' => '',
    'surat_catatan' => '',
    'email' => '',
    'telepon' => ''
];

try {
    $db = get_db_connection();
} catch (Throwable $e) {
    $statusMessage = 'Tidak bisa terhubung ke database.';
    $statusType = 'danger';
}

function generateCaptcha(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 6; $i++) {
        $code .= $chars[random_int(0, strlen($chars) - 1)];
    }
    $_SESSION['captcha_code'] = $code;
    return $code;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($db)) {
    $action = $_POST['action'] ?? '';

    if ($action === 'register') {
        $nama = trim($_POST['nama'] ?? '');
        $ttl = trim($_POST['ttl'] ?? '');
        $gender = trim($_POST['gender'] ?? '');
        $nik = trim($_POST['nik'] ?? '');
        $noRekamMedis = trim($_POST['no_rekam_medis'] ?? '');
        $alamat = trim($_POST['alamat'] ?? '');
        $surat = trim(strtolower($_POST['surat'] ?? ''));
        $suratCatatan = trim($_POST['surat_catatan'] ?? '');
        $suratCatatanLength = function_exists('mb_strlen') ? mb_strlen($suratCatatan, 'UTF-8') : strlen($suratCatatan);
        $email = trim(strtolower($_POST['email'] ?? ''));
        $telepon = trim($_POST['telepon'] ?? '');
        $password = $_POST['password'] ?? '';
        $password2 = $_POST['password2'] ?? '';

        $old = [
            'nama' => $nama,
            'ttl' => $ttl,
            'gender' => $gender,
            'nik' => $nik,
            'no_rekam_medis' => $noRekamMedis,
            'alamat' => $alamat,
            'surat' => $surat,
            'surat_catatan' => $suratCatatan,
            'email' => $email,
            'telepon' => $telepon
        ];

        if ($nama === '' || $ttl === '' || $gender === '' || $nik === '' || $alamat === '' || $surat === '' || $email === '' || $telepon === '' || $password === '' || $password2 === '') {
            $statusMessage = 'Lengkapi semua kolom.';
            $statusType = 'danger';
        } elseif (!in_array($gender, ['Laki-laki', 'Wanita'], true)) {
            $statusMessage = 'Jenis kelamin tidak valid.';
            $statusType = 'danger';
        } elseif (!preg_match('/^\d{16}$/', $nik)) {
            $statusMessage = 'NIK harus 16 digit.';
            $statusType = 'danger';
        } elseif ($noRekamMedis !== '' && (function_exists('mb_strlen') ? mb_strlen($noRekamMedis, 'UTF-8') : strlen($noRekamMedis)) > 20) {
            $statusMessage = 'No. RM maksimal 20 karakter.';
            $statusType = 'danger';
        } elseif ($noRekamMedis !== '' && !preg_match('/^[A-Za-z0-9\\s\\-\\/\\.]{1,20}$/', $noRekamMedis)) {
            $statusMessage = 'No. RM hanya boleh berisi huruf, angka, spasi, titik, garis miring, dan strip.';
            $statusType = 'danger';
        } elseif (!in_array($surat, ['resume medis', 'surat kematian', 'asuransi', 'jasa rahaja', 'lain lain'], true)) {
            $statusMessage = 'Jenis surat tidak valid.';
            $statusType = 'danger';
        } elseif ($surat === 'lain lain' && $suratCatatan === '') {
            $statusMessage = 'Catatan permintaan surat wajib diisi untuk opsi Lain-Lain.';
            $statusType = 'danger';
        } elseif ($surat === 'lain lain' && $suratCatatanLength > 300) {
            $statusMessage = 'Catatan permintaan surat maksimal 300 karakter.';
            $statusType = 'danger';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $statusMessage = 'Email tidak valid.';
            $statusType = 'danger';
        } elseif (!preg_match('/^[0-9+\\s-]{8,20}$/', $telepon)) {
            $statusMessage = 'Nomor telepon tidak valid.';
            $statusType = 'danger';
        } elseif (strlen($password) < 6) {
            $statusMessage = 'Kata sandi minimal 6 karakter.';
            $statusType = 'danger';
        } elseif ($password !== $password2) {
            $statusMessage = 'Ulangi kata sandi harus sama.';
            $statusType = 'danger';
        } else {
            try {
                ensure_pasien_table($db);
            } catch (Throwable $e) {
                // abaikan jika gagal sinkron skema
            }
            // cek duplikasi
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
                $statusMessage = $noRekamMedis !== '' ? 'Email, NIK, atau No. RM sudah terdaftar.' : 'Email atau NIK sudah terdaftar.';
                $statusType = 'danger';
            } else {
	                $insertSuccess = false;
	                try {
                    $db->begin_transaction();
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $suratCatatan = $surat === 'lain lain' ? $suratCatatan : '';
                    $noRekamMedisValue = $noRekamMedis !== '' ? $noRekamMedis : null;
                    $stmtInsert = $db->prepare('INSERT INTO pasien (nama, tempat_tanggal_lahir, jenis_kelamin, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, no_telepon, kata_sandi_hash, no_rekam_medis) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmtInsert->bind_param('sssssssssss', $nama, $ttl, $gender, $nik, $alamat, $surat, $suratCatatan, $email, $telepon, $hash, $noRekamMedisValue);
                    $stmtInsert->execute();
                    $newId = (int)$stmtInsert->insert_id;
                    $stmtInsert->close();

                    $db->commit();
                    $insertSuccess = true;

                    try {
                        ensure_notifikasi_pendaftaran_table($db);
                        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
                        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                        $notifStmt = $db->prepare('INSERT INTO notifikasi_pendaftaran (pasien_id, ip, agen_pengguna) VALUES (?, ?, ?)');
                        $notifStmt->bind_param('iss', $newId, $ip, $ua);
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
                    $statusMessage = 'Terjadi kesalahan saat menyimpan data.';
                    $statusType = 'danger';
                    $step = 'register';
                }
	                if ($insertSuccess) {
                        $_SESSION['new_registration_id'] = $newId;
	                    $statusMessage = 'Pendaftaran berhasil. Silakan login.';
	                    $statusType = 'success';
	                    $step = 'login';
	                    $old = ['nama' => '', 'ttl' => '', 'gender' => '', 'nik' => '', 'no_rekam_medis' => '', 'alamat' => '', 'surat' => '', 'surat_catatan' => '', 'email' => $email, 'telepon' => ''];
	                }
	            }
	            $stmt->close();
        }
    }

    if ($action === 'login') {
        $email = trim(strtolower($_POST['login_email'] ?? ''));
        $password = $_POST['login_password'] ?? '';

        if ($email === '' || $password === '') {
            $statusMessage = 'Email dan kata sandi wajib diisi.';
            $statusType = 'danger';
            $step = 'login';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $statusMessage = 'Email tidak valid.';
            $statusType = 'danger';
            $step = 'login';
        } else {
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
                $statusMessage = 'Email atau kata sandi salah.';
                $statusType = 'danger';
                $step = 'login';
	            } else {
	                $_SESSION['user'] = [
	                    'id' => (int)$row['id'],
	                    'name' => $row['nama'],
	                    'birth' => $row['tempat_tanggal_lahir'],
	                    'gender' => $row['jenis_kelamin'] ?? '',
	                    'nik' => $row['nik'],
	                    'address' => $row['alamat'],
	                    'request' => $row['surat_permintaan'],
                        'requestNote' => $row['surat_permintaan_catatan'] ?? '',
                    'requestLabel' => ucwords($row['surat_permintaan']),
                    'email' => $row['email'],
                    'phone' => $row['no_telepon'] ?? ''
                ];
                unset($_SESSION['captcha_verified'], $_SESSION['pernyataan_accepted']);
                // catat login
                $ip = $_SERVER['REMOTE_ADDR'] ?? null;
                $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                $logStmt = $db->prepare("INSERT INTO login (jenis_pengguna, pasien_id, admin_id, ip, agen_pengguna) VALUES ('pasien', ?, NULL, ?, ?)");
                $logStmt->bind_param('iss', $_SESSION['user']['id'], $ip, $ua);
                $logStmt->execute();
                $logStmt->close();

                generateCaptcha();
                $statusMessage = 'Login berhasil. Silakan verifikasi captcha.';
                $statusType = 'success';
	                $step = 'captcha';
	            }
	        }
	    }

    if ($action === 'captcha') {
        $input = strtoupper(trim($_POST['captcha_input'] ?? ''));
        $expected = $_SESSION['captcha_code'] ?? '';
        if ($input === '' || $expected === '') {
            $statusMessage = 'Captcha belum diisi.';
            $statusType = 'danger';
            $step = 'captcha';
        } elseif ($input !== $expected) {
            $statusMessage = 'Captcha salah.';
            $statusType = 'danger';
            $step = 'captcha';
            generateCaptcha();
        } else {
            $_SESSION['captcha_verified'] = true;
            generateCaptcha();
            $userId = (int)($_SESSION['user']['id'] ?? 0);
            $newRegistrationId = (int)($_SESSION['new_registration_id'] ?? 0);
            if ($userId > 0 && $newRegistrationId === $userId) {
                header('Location: pernyataan.php');
                exit;
            }

            $next = $_SESSION['post_captcha_redirect'] ?? '';
            unset($_SESSION['post_captcha_redirect'], $_SESSION['new_registration_id']);
            $next = is_string($next) ? trim($next) : '';
            if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && strpos($next, "\n") === false && strpos($next, "\r") === false) {
                header('Location: ' . $next);
            } else {
                header('Location: surat.php');
            }
            exit;
        }
    }
}

if ($step === 'captcha' && empty($_SESSION['captcha_code'])) {
    generateCaptcha();
}
if ($step === 'captcha' && isset($_GET['refresh'])) {
    generateCaptcha();
}

$formTitleText = $step === 'register' ? 'Pendaftaran Akun Pasien' : ($step === 'login' ? 'Login Pasien' : 'Verifikasi Captcha');
$stepBadgeText = $step === 'register' ? 'Langkah 1/4' : ($step === 'login' ? 'Langkah 2/4' : 'Langkah 3/4');
$captchaCode = $_SESSION['captcha_code'] ?? '';
?>

<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Server Rumah Sakit - Alur Pendaftaran</title>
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
            <span class="badge bg-primary bg-gradient mb-3 text-uppercase hero-welcome">Selamat Datang di Instalasi Rekam Medis RSUD Ngudi Waluyo Wlingi</span>
            <h1 class="h3 fw-bold hero-title">Form Pelepasan Informasi</h1>
            <p class="mt-2 mb-0 hero-desc">Platform ini bertujuan untuk melakukan pendataan awal dan pembuatan form pelepasan informasi.</p>
          </div>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
              <h2 class="h5 fw-semibold mb-0"><?= htmlspecialchars($formTitleText) ?></h2>
              <span class="badge text-bg-secondary"><?= htmlspecialchars($stepBadgeText) ?></span>
            </div>

            <?php if ($statusMessage): ?>
              <div class="alert alert-<?= htmlspecialchars($statusType ?: 'info') ?>"><?= htmlspecialchars($statusMessage) ?></div>
            <?php endif; ?>

            <?php if ($step === 'register'): ?>
              <form method="post" class="needs-validation">
                <input type="hidden" name="action" value="register">
                <div class="mb-3">
                  <label for="regName" class="form-label">Nama Lengkap</label>
                  <input type="text" class="form-control" id="regName" name="nama" value="<?= htmlspecialchars($old['nama']) ?>" placeholder="Nama Lengkap" required>
                </div>
	                <div class="mb-3">
	                  <label for="regBirth" class="form-label">Tempat, Tanggal Lahir</label>
	                  <input type="text" class="form-control" id="regBirth" name="ttl" value="<?= htmlspecialchars($old['ttl']) ?>" placeholder="Contoh: Surabaya, 12-05-1990" required>
	                </div>
	                <div class="mb-3">
	                  <label for="regGender" class="form-label">Jenis Kelamin</label>
	                  <select class="form-select" id="regGender" name="gender" required>
	                    <option value="" disabled <?= ($old['gender'] ?? '') === '' ? 'selected' : '' ?>>Pilih jenis kelamin</option>
	                    <option value="Laki-laki" <?= ($old['gender'] ?? '') === 'Laki-laki' ? 'selected' : '' ?>>Laki-laki</option>
	                    <option value="Wanita" <?= in_array(($old['gender'] ?? ''), ['Wanita', 'Perempuan'], true) ? 'selected' : '' ?>>Wanita</option>
	                  </select>
	                </div>
	                <div class="mb-3">
	                  <label for="regNik" class="form-label">NIK</label>
	                  <input type="text" class="form-control" id="regNik" name="nik" value="<?= htmlspecialchars($old['nik']) ?>" pattern="\d{16}" maxlength="16" placeholder="16 digit NIK" required>
	                </div>
                <div class="mb-3">
                  <label for="regRm" class="form-label">No. Rekam Medis (Opsional)</label>
                  <input type="text" class="form-control" id="regRm" name="no_rekam_medis" value="<?= htmlspecialchars($old['no_rekam_medis']) ?>" maxlength="20" placeholder="Isi jika punya nomor Rekam Medis">
                  <div class="form-text">Boleh dikosongkan jika belum memiliki nomor Rekam Medis.</div>
                </div>
                <div class="mb-3">
                  <label for="regAddress" class="form-label">Alamat</label>
                  <textarea class="form-control" id="regAddress" name="alamat" rows="2" placeholder="Alamat lengkap sesuai KTP" required><?= htmlspecialchars($old['alamat']) ?></textarea>
                </div>
                <div class="mb-3">
                  <label for="regRequest" class="form-label">Surat Permintaan Pasien</label>
                  <select class="form-select" id="regRequest" name="surat" required>
                    <option value="" disabled <?= $old['surat'] === '' ? 'selected' : '' ?>>Pilih jenis surat</option>
                    <option value="resume medis" <?= $old['surat'] === 'resume medis' ? 'selected' : '' ?>>Resume Medis</option>
                    <option value="surat kematian" <?= $old['surat'] === 'surat kematian' ? 'selected' : '' ?>>Surat Kematian</option>
                    <option value="asuransi" <?= $old['surat'] === 'asuransi' ? 'selected' : '' ?>>Asuransi</option>
                    <option value="jasa rahaja" <?= $old['surat'] === 'jasa rahaja' ? 'selected' : '' ?>>Jasa Rahaja</option>
                    <option value="lain lain" <?= $old['surat'] === 'lain lain' ? 'selected' : '' ?>>Lain-Lain</option>
                  </select>
                </div>
                <div class="mb-3 <?= $old['surat'] === 'lain lain' ? '' : 'd-none' ?>" id="regRequestNoteGroup">
                  <label for="regRequestNote" class="form-label">Catatan Permintaan Surat (Lain-Lain)</label>
                  <textarea class="form-control" id="regRequestNote" name="surat_catatan" rows="3" maxlength="300" placeholder="Tulis permintaan surat khusus yang dibutuhkan..." <?= $old['surat'] === 'lain lain' ? 'required' : '' ?>><?= htmlspecialchars($old['surat_catatan']) ?></textarea>
                  <div class="form-text">Maksimal 300 karakter.</div>
                </div>
                <div class="mb-3">
                  <label for="regPhone" class="form-label">Nomor Telepon</label>
                  <input type="tel" class="form-control" id="regPhone" name="telepon" value="<?= htmlspecialchars($old['telepon']) ?>" placeholder="Contoh: 081234567890" pattern="[0-9+ -]{8,20}" maxlength="20" required>
                </div>
                <div class="mb-3">
                  <label for="regEmail" class="form-label">Email</label>
                  <input type="email" class="form-control" id="regEmail" name="email" value="<?= htmlspecialchars($old['email']) ?>" placeholder="pasien@gmail.com" required>
                  <div class="form-text">Di wajibkan menggunakan email aktif @gmail.com.</div>
                </div>
                <div class="row g-3">
                  <div class="col-md-6">
                    <label for="regPass" class="form-label">Kata Sandi</label>
                    <input type="password" class="form-control" id="regPass" name="password" placeholder="Minimal 6 karakter" minlength="6" required>
                  </div>
                  <div class="col-md-6">
                    <label for="regPass2" class="form-label">Ulangi Kata Sandi</label>
                    <input type="password" class="form-control" id="regPass2" name="password2" placeholder="Ulangi kata sandi" minlength="6" required>
                  </div>
                </div>
                <div class="d-flex justify-content-between align-items-center gap-2 mt-4 stacked-actions">
                  <a class="btn btn-outline-primary" href="?step=login">Sudah punya akun? Login</a>
                  <div class="d-flex gap-2 button-group">
                    <button class="btn btn-light" type="reset">Reset</button>
                    <button class="btn btn-primary" type="submit">Daftar &amp; Lanjut Login</button>
                  </div>
                </div>
              </form>
            <?php elseif ($step === 'login'): ?>
              <form method="post" class="needs-validation">
                <input type="hidden" name="action" value="login">
                <div class="mb-3">
                  <label for="loginEmail" class="form-label">Email</label>
                  <input type="email" class="form-control" id="loginEmail" name="login_email" value="<?= htmlspecialchars($old['email']) ?>" required>
                </div>
                <div class="mb-3">
                  <label for="loginPass" class="form-label">Kata Sandi</label>
                  <input type="password" class="form-control" id="loginPass" name="login_password" minlength="6" required>
                </div>
                <div class="d-flex justify-content-between align-items-center gap-2 stacked-actions">
                  <a class="btn btn-link px-0" href="?step=register">Kembali ke daftar</a>
                  <div class="d-flex gap-2 button-group">
                    <button class="btn btn-light" type="reset">Reset</button>
                    <button class="btn btn-primary" type="submit">Login &amp; Lihat Captcha</button>
                  </div>
                </div>
                <div class="text-center mt-3">
                  <a class="small text-muted text-decoration-none" href="lupa_sandi.php">Lupa kata sandi?</a>
                </div>
              </form>
            <?php elseif ($step === 'captcha'): ?>
              <form method="post" class="needs-validation">
                <input type="hidden" name="action" value="captcha">
                <div class="mb-3">
                  <label class="form-label">Captcha</label>
                  <div class="d-flex align-items-center gap-3">
                    <div class="bg-body-secondary border rounded px-4 py-2 fs-4 fw-bold"><?= htmlspecialchars($captchaCode) ?></div>
                    <a class="btn btn-outline-secondary btn-sm" href="?step=captcha&refresh=1">Refresh</a>
                  </div>
                  <div class="form-text">Masukkan kode sesuai tampilan untuk melanjutkan.</div>
                </div>
                <div class="mb-3">
                  <label for="captchaInput" class="form-label">Input Captcha</label>
                  <input type="text" class="form-control" id="captchaInput" name="captcha_input" placeholder="Tulis ulang kode di atas" required>
                  <div class="form-text">Input captcha sesuai kode di atas (menggunakan huruf besar).</div>
                </div>
                <div class="d-flex justify-content-between align-items-center gap-2 stacked-actions">
                  <a class="btn btn-link px-0" href="?step=login">Kembali ke login</a>
                  <div class="d-flex gap-2 button-group">
                    <button class="btn btn-light" type="reset">Reset</button>
                    <button class="btn btn-success" type="submit">Verifikasi</button>
                  </div>
                </div>
              </form>
            <?php endif; ?>
               <div class="text-center mt-4">
              <a class="admin-login-link" href="admin.php">Masuk sebagai admin</a>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <script src="Style/script.js?v=<?= $scriptVersion ?>"></script>
</body>
</html>
