<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['admin'])) {
    http_response_code(403);
    echo 'Akses ditolak.';
    exit;
}

$pasienId = (int)($_GET['pasien_id'] ?? 0);
$doc = (string)($_GET['doc'] ?? '');
$doc = in_array($doc, ['pernyataan', 'ktp', 'kk', 'ktp_pengurus'], true) ? $doc : '';

if ($pasienId <= 0 || $doc === '') {
    http_response_code(400);
    echo 'Permintaan tidak valid.';
    exit;
}

try {
    $db = get_db_connection();
    ensure_pernyataan_berkas_table($db);
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Tidak bisa terhubung ke database.';
    exit;
}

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
    http_response_code(404);
    echo 'File tidak ditemukan.';
    exit;
}

$mime = (string)($row['file_mime'] ?? 'application/octet-stream');
$filename = (string)($row['file_name'] ?? ($doc . '.bin'));
$size = (int)($row['file_size'] ?? 0);
$download = ($_GET['download'] ?? '') === '1';
$disposition = $download ? 'attachment' : 'inline';

header('Content-Type: ' . $mime);
if ($size > 0) {
    header('Content-Length: ' . $size);
}
header('Content-Disposition: ' . $disposition . '; filename="' . addslashes($filename) . '"');
echo $blob;
