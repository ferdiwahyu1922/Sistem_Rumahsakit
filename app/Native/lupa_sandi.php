<?php
session_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gmail_mailer.php';

$statusMessage = '';
$statusType = 'info';

if (!isset($_SESSION['csrf_reset']) || !is_string($_SESSION['csrf_reset']) || $_SESSION['csrf_reset'] === '') {
    $_SESSION['csrf_reset'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['csrf_reset'];
$scriptVersion = (int)@filemtime(__DIR__ . '/Style/script.js');
if ($scriptVersion <= 0) {
    $scriptVersion = time();
}
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
    $styleVersion = time();
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$token = trim((string)($_GET['token'] ?? ''));
$hasToken = $token !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf'] ?? '');
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        $statusMessage = 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.';
        $statusType = 'danger';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'request') {
            $email = trim(strtolower((string)($_POST['email'] ?? '')));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $statusMessage = 'Masukkan email yang valid.';
                $statusType = 'warning';
            } else {
                try {
                    $db = get_db_connection();
                    ensure_password_reset_table($db);
                    $stmt = $db->prepare('SELECT id, nama, email FROM pasien WHERE email = ? LIMIT 1');
                    $stmt->bind_param('s', $email);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    if ($row) {
                        $pasienId = (int)($row['id'] ?? 0);
                        $cleanup = $db->prepare('DELETE FROM password_reset_tokens WHERE pasien_id = ?');
                        $cleanup->bind_param('i', $pasienId);
                        $cleanup->execute();
                        $cleanup->close();

                        $tokenRaw = bin2hex(random_bytes(32));
                        $tokenHash = hash('sha256', $tokenRaw);
                        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
                        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

                        $insert = $db->prepare('INSERT INTO password_reset_tokens (pasien_id, token_hash, expires_at, ip, agen_pengguna) VALUES (?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 60 MINUTE), ?, ?)');
                        $insert->bind_param('isss', $pasienId, $tokenHash, $ip, $ua);
                        $insert->execute();
                        $insert->close();

                        $send = send_password_reset_email([
                            'id' => $pasienId,
                            'name' => $row['nama'] ?? '',
                            'email' => $row['email'] ?? ''
                        ], $tokenRaw, 60);

                        if (!empty($send['success'])) {
                            $statusMessage = 'Tautan reset kata sandi sudah dikirim. Silakan cek email Anda (termasuk Spam/Promosi).';
                            $statusType = 'success';
                        } else {
                            $detail = trim((string)($send['message'] ?? ''));
                            $statusMessage = $detail !== '' ? ('Gagal mengirim email reset: ' . $detail) : 'Gagal mengirim email reset.';
                            $statusType = 'danger';
                        }
                    } else {
                        $statusMessage = 'Jika email terdaftar, tautan reset akan dikirim.';
                        $statusType = 'success';
                    }
                } catch (Throwable $e) {
                    $statusMessage = 'Tidak bisa memproses permintaan reset. Coba beberapa saat lagi.';
                    $statusType = 'danger';
                }
            }
        } elseif ($action === 'reset') {
            $token = trim((string)($_POST['token'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $password2 = (string)($_POST['password2'] ?? '');
            $hasToken = $token !== '';

            if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
                $statusMessage = 'Tautan reset tidak valid atau sudah kadaluarsa.';
                $statusType = 'danger';
            } elseif (strlen($password) < 6) {
                $statusMessage = 'Kata sandi minimal 6 karakter.';
                $statusType = 'warning';
            } elseif ($password !== $password2) {
                $statusMessage = 'Ulangi kata sandi harus sama.';
                $statusType = 'warning';
            } else {
                try {
                    $db = get_db_connection();
                    ensure_password_reset_table($db);
                    $tokenHash = hash('sha256', $token);
                    $stmt = $db->prepare('SELECT id, pasien_id FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP LIMIT 1');
                    $stmt->bind_param('s', $tokenHash);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    if (!$row) {
                        $statusMessage = 'Tautan reset tidak valid atau sudah kadaluarsa.';
                        $statusType = 'danger';
                    } else {
                        $pasienId = (int)($row['pasien_id'] ?? 0);
                        $tokenId = (int)($row['id'] ?? 0);
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $db->begin_transaction();
                        $update = $db->prepare('UPDATE pasien SET kata_sandi_hash = ? WHERE id = ?');
                        $update->bind_param('si', $hash, $pasienId);
                        $update->execute();
                        $update->close();
                        $mark = $db->prepare('UPDATE password_reset_tokens SET used_at = CURRENT_TIMESTAMP WHERE id = ?');
                        $mark->bind_param('i', $tokenId);
                        $mark->execute();
                        $mark->close();
                        $db->commit();

                        $statusMessage = 'Kata sandi berhasil diubah. Silakan login kembali.';
                        $statusType = 'success';
                        $hasToken = false;
                        $token = '';
                    }
                } catch (Throwable $e) {
                    if (isset($db) && $db instanceof mysqli) {
                        try {
                            $db->rollback();
                        } catch (Throwable $e2) {
                            // abaikan
                        }
                    }
                    $statusMessage = 'Gagal menyimpan kata sandi baru. Coba lagi.';
                    $statusType = 'danger';
                }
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
  <title>Lupa Kata Sandi</title>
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
      <div class="col-lg-6">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <span class="badge bg-primary bg-gradient mb-3 text-uppercase hero-welcome">Lupa Kata Sandi</span>
            <h1 class="h4 fw-bold mb-2">Reset Kata Sandi</h1>
            <p class="text-muted mb-4">Masukkan email yang terdaftar untuk menerima tautan reset kata sandi.</p>

            <?php if ($statusMessage): ?>
              <div class="alert alert-<?= h($statusType ?: 'info') ?>"><?= h($statusMessage) ?></div>
            <?php endif; ?>

            <?php if ($hasToken): ?>
              <form method="post" class="needs-validation">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="reset">
                <input type="hidden" name="token" value="<?= h($token) ?>">
                <div class="mb-3">
                  <label for="newPass" class="form-label">Kata Sandi Baru</label>
                  <input type="password" class="form-control" id="newPass" name="password" minlength="6" required>
                </div>
                <div class="mb-3">
                  <label for="newPass2" class="form-label">Ulangi Kata Sandi</label>
                  <input type="password" class="form-control" id="newPass2" name="password2" minlength="6" required>
                </div>
                <div class="d-flex justify-content-end gap-2">
                  <button class="btn btn-primary" type="submit">Simpan Kata Sandi</button>
                </div>
              </form>
            <?php else: ?>
              <form method="post" class="needs-validation">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="request">
                <div class="mb-3">
                  <label for="resetEmail" class="form-label">Email</label>
                  <input type="email" class="form-control" id="resetEmail" name="email" placeholder="nama@gmail.com" required>
                </div>
                <div class="d-flex justify-content-end gap-2">
                  <button class="btn btn-primary" type="submit">Kirim Tautan Reset</button>
                </div>
              </form>
            <?php endif; ?>

            <div class="text-center mt-4">
              <a class="small text-muted text-decoration-none" href="index.php?step=login">Kembali ke Login</a>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <script src="Style/script.js?v=<?= $scriptVersion ?>"></script>
</body>
</html>
