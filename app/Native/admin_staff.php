<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['admin'])) {
    header('Location: admin.php');
    exit;
}

$adminSession = $_SESSION['admin'] ?? null;

if (!isset($_SESSION['csrf_admin']) || !is_string($_SESSION['csrf_admin']) || $_SESSION['csrf_admin'] === '') {
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(16));
}
$csrfAdmin = (string)$_SESSION['csrf_admin'];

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
} catch (Throwable $e) {
    $db = null;
    $statusMessage = 'Tidak bisa terhubung ke database.';
    $statusType = 'danger';
}
$styleVersion = (int)@filemtime(__DIR__ . '/Style/styles.css');
if ($styleVersion <= 0) {
    $styleVersion = time();
}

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_admin') {
        if (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                $adminName = trim((string)($_POST['admin_name'] ?? ''));
                $adminEmail = trim(strtolower((string)($_POST['admin_email'] ?? '')));
                $adminPassword = (string)($_POST['admin_password'] ?? '');
                $adminPassword2 = (string)($_POST['admin_password2'] ?? '');

                if ($adminName === '' || $adminEmail === '' || $adminPassword === '' || $adminPassword2 === '') {
                    $statusMessage = 'Lengkapi semua kolom akun petugas.';
                    $statusType = 'danger';
                } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                    $statusMessage = 'Email petugas tidak valid.';
                    $statusType = 'danger';
                } elseif (strlen($adminPassword) < 6) {
                    $statusMessage = 'Kata sandi petugas minimal 6 karakter.';
                    $statusType = 'danger';
                } elseif ($adminPassword !== $adminPassword2) {
                    $statusMessage = 'Ulangi kata sandi petugas harus sama.';
                    $statusType = 'danger';
                } else {
                    try {
                        $stmt = $db->prepare('SELECT id FROM admin WHERE email = ? LIMIT 1');
                        $stmt->bind_param('s', $adminEmail);
                        $stmt->execute();
                        $stmt->store_result();
                        if ($stmt->num_rows > 0) {
                            $statusMessage = 'Email petugas sudah terdaftar.';
                            $statusType = 'danger';
                        } else {
                            $hash = password_hash($adminPassword, PASSWORD_DEFAULT);
                            $insert = $db->prepare('INSERT INTO admin (nama, email, kata_sandi_hash) VALUES (?, ?, ?)');
                            $insert->bind_param('sss', $adminName, $adminEmail, $hash);
                            $insert->execute();
                            $insert->close();

                            $_SESSION['flash_admin'] = [
                                'message' => 'Akun petugas berhasil dibuat.',
                                'type' => 'success'
                            ];
                            header('Location: admin_staff.php');
                            exit;
                        }
                        $stmt->close();
                    } catch (Throwable $e) {
                        $statusMessage = 'Gagal membuat akun petugas.';
                        $statusType = 'danger';
                    }
                }
            }
        }
    }

    if ($action === 'reset_admin_password') {
        if (!isset($db)) {
            $statusMessage = 'Tidak bisa terhubung ke database.';
            $statusType = 'danger';
        } else {
            $token = $_POST['csrf_admin'] ?? '';
            if (!is_string($token) || $token === '' || !hash_equals($csrfAdmin, $token)) {
                $statusMessage = 'Permintaan tidak valid.';
                $statusType = 'danger';
            } else {
                $resetEmail = trim(strtolower((string)($_POST['reset_email'] ?? '')));
                $resetPassword = (string)($_POST['reset_password'] ?? '');
                $resetPassword2 = (string)($_POST['reset_password2'] ?? '');

                if ($resetEmail === '' || $resetPassword === '' || $resetPassword2 === '') {
                    $statusMessage = 'Lengkapi semua kolom reset kata sandi.';
                    $statusType = 'danger';
                } elseif (!filter_var($resetEmail, FILTER_VALIDATE_EMAIL)) {
                    $statusMessage = 'Email petugas tidak valid.';
                    $statusType = 'danger';
                } elseif (strlen($resetPassword) < 6) {
                    $statusMessage = 'Kata sandi baru minimal 6 karakter.';
                    $statusType = 'danger';
                } elseif ($resetPassword !== $resetPassword2) {
                    $statusMessage = 'Ulangi kata sandi baru harus sama.';
                    $statusType = 'danger';
                } else {
                    try {
                        $stmt = $db->prepare('SELECT id FROM admin WHERE email = ? LIMIT 1');
                        $stmt->bind_param('s', $resetEmail);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        $row = $result->fetch_assoc();
                        $stmt->close();

                        if (!$row) {
                            $statusMessage = 'Email petugas tidak ditemukan.';
                            $statusType = 'danger';
                        } else {
                            $hash = password_hash($resetPassword, PASSWORD_DEFAULT);
                            $update = $db->prepare('UPDATE admin SET kata_sandi_hash = ? WHERE id = ?');
                            $update->bind_param('si', $hash, $row['id']);
                            $update->execute();
                            $update->close();

                            $_SESSION['flash_admin'] = [
                                'message' => 'Kata sandi petugas berhasil diperbarui.',
                                'type' => 'success'
                            ];
                            header('Location: admin_staff.php');
                            exit;
                        }
                    } catch (Throwable $e) {
                        $statusMessage = 'Gagal memperbarui kata sandi petugas.';
                        $statusType = 'danger';
                    }
                }
            }
        }
    }
}

$adminInitials = $adminSession ? safe_initials((string)($adminSession['name'] ?? '')) : 'AD';
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Kelola Akun Petugas - Admin</title>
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
              <div class="admin-brand-title">Kelola Akun Petugas</div>
              <div class="admin-brand-sub text-muted">Buat akun baru atau reset kata sandi petugas.</div>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2 admin-topbar-actions">
            <div class="admin-user-actions">
              <div class="admin-user-pill admin-user-pill--accent" title="<?= htmlspecialchars((string)$adminSession['email'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="admin-user-avatar"><?= htmlspecialchars($adminInitials, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="admin-user-info">
                  <div class="small fw-semibold admin-user-name"><?= htmlspecialchars((string)($adminSession['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                  <div class="small text-muted admin-user-email"><?= htmlspecialchars((string)($adminSession['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                </div>
              </div>
              <a class="btn btn-outline-secondary btn-sm admin-topbar-link" href="admin.php">Kembali ke Admin</a>
              <a class="btn btn-outline-primary btn-sm admin-topbar-link" href="index.php">Halaman Pasien</a>
              <form method="post" class="m-0" action="admin.php">
                <input type="hidden" name="action" value="logout">
                <button class="btn btn-outline-danger btn-sm" type="submit">Logout</button>
              </form>
            </div>
          </div>
        </div>
      </div>
    </div>

    <?php if ($statusMessage): ?>
      <div class="alert alert-<?= htmlspecialchars($statusType ?: 'info', ENT_QUOTES, 'UTF-8') ?>">
        <?= htmlspecialchars($statusMessage, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <div class="row g-4">
      <div class="col-12 col-lg-6">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <h3 class="h6 fw-bold mb-3">Buat Akun Petugas</h3>
            <form method="post" class="needs-validation">
              <input type="hidden" name="action" value="create_admin">
              <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
              <div class="mb-3">
                <label for="newAdminName" class="form-label">Nama Petugas</label>
                <input type="text" class="form-control" id="newAdminName" name="admin_name" placeholder="Nama lengkap petugas" required>
              </div>
              <div class="mb-3">
                <label for="newAdminEmail" class="form-label">Email Petugas</label>
                <input type="email" class="form-control" id="newAdminEmail" name="admin_email" placeholder="petugas@rumahsakit.com" required>
              </div>
              <div class="mb-3">
                <label for="newAdminPassword" class="form-label">Kata Sandi</label>
                <input type="password" class="form-control" id="newAdminPassword" name="admin_password" minlength="6" placeholder="Minimal 6 karakter" required>
              </div>
              <div class="mb-3">
                <label for="newAdminPassword2" class="form-label">Ulangi Kata Sandi</label>
                <input type="password" class="form-control" id="newAdminPassword2" name="admin_password2" minlength="6" placeholder="Ulangi kata sandi" required>
              </div>
              <div class="d-flex justify-content-end">
                <button class="btn btn-primary" type="submit">Buat Akun</button>
              </div>
            </form>
          </div>
        </div>
      </div>
      <div class="col-12 col-lg-6">
        <div class="card glass-card shadow-sm border-0">
          <div class="card-body">
            <h3 class="h6 fw-bold mb-3">Ganti Kata Sandi Petugas</h3>
            <form method="post" class="needs-validation">
              <input type="hidden" name="action" value="reset_admin_password">
              <input type="hidden" name="csrf_admin" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES, 'UTF-8') ?>">
              <div class="mb-3">
                <label for="resetAdminEmail" class="form-label">Email Petugas</label>
                <input type="email" class="form-control" id="resetAdminEmail" name="reset_email" placeholder="petugas@rumahsakit.com" required>
              </div>
              <div class="mb-3">
                <label for="resetAdminPassword" class="form-label">Kata Sandi Baru</label>
                <input type="password" class="form-control" id="resetAdminPassword" name="reset_password" minlength="6" placeholder="Minimal 6 karakter" required>
              </div>
              <div class="mb-3">
                <label for="resetAdminPassword2" class="form-label">Ulangi Kata Sandi Baru</label>
                <input type="password" class="form-control" id="resetAdminPassword2" name="reset_password2" minlength="6" placeholder="Ulangi kata sandi baru" required>
              </div>
              <div class="d-flex justify-content-end">
                <button class="btn btn-outline-primary" type="submit">Perbarui Kata Sandi</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</body>
</html>
