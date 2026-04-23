<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

function respond(bool $success, string $message = '', array $extra = []): void
{
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['admin'])) {
    http_response_code(401);
    respond(false, 'Unauthorized');
}

try {
    $db = get_db_connection();
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'Gagal koneksi ke database.');
}

try {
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
                // gunakan nilai asli ketika gagal format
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
                // gunakan nilai asli ketika gagal format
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
                // gunakan nilai asli ketika gagal format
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
                 COALESCE(nv.request_raw, p.surat_permintaan) AS request_raw,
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
                 p.surat_permintaan AS request_raw,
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
            // gunakan nilai asli ketika gagal format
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
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'Terjadi kesalahan server.');
}
