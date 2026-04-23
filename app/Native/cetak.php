<?php
session_start();
require_once __DIR__ . '/db.php';

function request_to_jenis(string $requestRaw): string
{
    $requestRaw = strtolower(trim($requestRaw));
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

$user = $_SESSION['user'] ?? null;
if (!is_array($user) || !isset($user['id'])) {
    $next = $_SERVER['REQUEST_URI'] ?? '';
    if (is_string($next) && $next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && strpos($next, "\n") === false && strpos($next, "\r") === false) {
        $_SESSION['post_captcha_redirect'] = $next;
    }
    header('Location: index.php?step=login');
    exit;
}

$jenis = $_GET['jenis'] ?? '';
$jenis = is_string($jenis) ? strtolower(trim($jenis)) : '';
$jenis = in_array($jenis, ['resume', 'death', 'asuransi', 'jasa_rahaja'], true) ? $jenis : '';
$requestRaw = (string)($user['request'] ?? '');
$expectedJenis = request_to_jenis($requestRaw);
if ($jenis === '') {
    $jenis = $expectedJenis;
    } elseif ($jenis !== $expectedJenis) {
        $_SESSION['flash_user'] = [
            'message' => 'Jenis surat tidak sesuai dengan pengajuan akun Anda.',
            'type' => 'warning'
        ];
        header('Location: surat.php');
        exit;
    }

try {
    $db = get_db_connection();
    try {
        ensure_pengajuan_surat_table($db);
        $pasienId = (int)($user['id'] ?? 0);
        $status = '';
        $catatan = '';
        if ($pasienId > 0) {
            $stmt = $db->prepare('SELECT status, catatan FROM pengajuan_surat WHERE pasien_id = ? AND jenis = ? LIMIT 1');
            $stmt->bind_param('is', $pasienId, $jenis);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $status = (string)($row['status'] ?? '');
            $catatan = trim((string)($row['catatan'] ?? ''));
        }

        if ($status !== 'siap_cetak') {
            $message = 'Surat belum bisa dicetak. Silakan ajukan verifikasi ke petugas.';
            $type = 'warning';
            if ($status === 'diajukan') {
                $message = 'Pengajuan Anda sedang menunggu verifikasi petugas. Silakan cek kembali nanti.';
            } elseif ($status === 'diproses') {
                $message = 'Pengajuan Anda sedang diproses petugas. Silakan cek kembali nanti.';
            } elseif ($status === 'ditolak') {
                $type = 'danger';
                $message = $catatan !== '' ? ('Pengajuan ditolak: ' . $catatan) : 'Pengajuan ditolak. Silakan hubungi petugas.';
            }

            $_SESSION['flash_user'] = [
                'message' => $message,
                'type' => $type
            ];
            header('Location: surat.php');
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['flash_user'] = [
            'message' => 'Tidak bisa memeriksa status pengajuan. Silakan coba lagi.',
            'type' => 'danger'
        ];
        header('Location: surat.php');
        exit;
    }

    try {
        ensure_permintaan_cetak_table($db);
    } catch (Throwable $e) {
        // abaikan
    }

    $pasienId = (int)($user['id'] ?? 0);
    if ($pasienId > 0) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

        $stmt = $db->prepare('INSERT INTO permintaan_cetak (pasien_id, jenis, ip, agen_pengguna) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('isss', $pasienId, $jenis, $ip, $ua);
        $stmt->execute();
        $stmt->close();
    }
} catch (Throwable $e) {
    $_SESSION['flash_user'] = [
        'message' => 'Tidak bisa memproses permintaan cetak. Silakan coba beberapa saat lagi.',
        'type' => 'danger'
    ];
    header('Location: surat.php');
    exit;
}

$target = 'surat.php';
if ($jenis === 'death') {
    $target = 'surat.php?view=death&autoprint=1';
} elseif ($jenis === 'resume') {
    $target = 'surat.php?view=resume&autoprint=1';
}
header('Location: ' . $target);
exit;
