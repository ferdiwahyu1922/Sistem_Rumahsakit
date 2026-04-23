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

function request_label(string $requestRaw): string
{
    $requestRaw = normalize_request_type($requestRaw);
    if ($requestRaw === 'surat kematian') {
        return 'Surat Kematian';
    }
    if ($requestRaw === 'asuransi') {
        return 'Asuransi';
    }
    if ($requestRaw === 'jasa rahaja') {
        return 'Jasa Rahaja';
    }
    if ($requestRaw === 'lain lain') {
        return 'Lain-Lain';
    }
    return 'Resume Medis';
}

try {
    try {
        ensure_pasien_table($db);
        ensure_pengajuan_surat_table($db);
    } catch (Throwable $e) {
        // abaikan jika gagal sinkron skema
    }

    $patients = [];
    $resumeCount = 0;
    $deathCount = 0;
    $asuransiCount = 0;
    $jasaRahajaCount = 0;
    $lainLainCount = 0;

    $patientQuery = $db->query('SELECT id, no_rekam_medis, nama, tempat_tanggal_lahir, nik, alamat, surat_permintaan, surat_permintaan_catatan, email, dibuat_pada FROM pasien ORDER BY dibuat_pada DESC');
    while ($row = $patientQuery->fetch_assoc()) {
        $requestRaw = strtolower(trim((string)($row['surat_permintaan'] ?? '')));
        if ($requestRaw === 'resume medis') {
            $resumeCount++;
        } elseif ($requestRaw === 'surat kematian') {
            $deathCount++;
        } elseif ($requestRaw === 'asuransi') {
            $asuransiCount++;
        } elseif ($requestRaw === 'jasa rahaja') {
            $jasaRahajaCount++;
        } elseif ($requestRaw === 'lain lain') {
            $lainLainCount++;
        }

        $formattedCreated = (string)($row['dibuat_pada'] ?? '');
        try {
            $created = new DateTimeImmutable($row['dibuat_pada'] ?? '');
            $formattedCreated = $created->format('d/m/Y H:i');
        } catch (Throwable $e) {
            // gunakan nilai asli ketika gagal format
        }

        $patients[] = [
            'id' => (int)($row['id'] ?? 0),
            'submissionNumber' => (int)($row['id'] ?? 0),
            'mrn' => (string)($row['no_rekam_medis'] ?? ''),
            'name' => (string)($row['nama'] ?? ''),
            'birth' => (string)($row['tempat_tanggal_lahir'] ?? ''),
            'nik' => (string)($row['nik'] ?? ''),
            'address' => (string)($row['alamat'] ?? ''),
            'requestRaw' => (string)($row['surat_permintaan'] ?? ''),
            'requestLabel' => request_label((string)($row['surat_permintaan'] ?? '')),
            'requestNote' => (string)($row['surat_permintaan_catatan'] ?? ''),
            'email' => (string)($row['email'] ?? ''),
            'createdAt' => $formattedCreated
        ];
    }
    $patientQuery->close();

    $pengajuanStatusMap = [];
    try {
        $statusQuery = $db->query('SELECT pasien_id, jenis, status FROM pengajuan_surat');
        while ($row = $statusQuery->fetch_assoc()) {
            $key = (int)($row['pasien_id'] ?? 0) . '|' . (string)($row['jenis'] ?? '');
            $pengajuanStatusMap[$key] = (string)($row['status'] ?? '');
        }
        $statusQuery->close();
    } catch (Throwable $e) {
        $pengajuanStatusMap = [];
    }

    $berkasMap = [];
    try {
        ensure_pernyataan_berkas_table($db);
        $berkasQuery = $db->query("
            SELECT pasien_id,
                   pernyataan_blob IS NOT NULL AS pernyataan,
                   ktp_blob IS NOT NULL AS ktp,
                   kk_blob IS NOT NULL AS kk,
                   ktp_pengurus_blob IS NOT NULL AS ktp_pengurus
            FROM pernyataan_berkas
        ");
        while ($row = $berkasQuery->fetch_assoc()) {
            $berkasMap[(int)($row['pasien_id'] ?? 0)] = [
                'pernyataan' => (int)($row['pernyataan'] ?? 0),
                'ktp' => (int)($row['ktp'] ?? 0),
                'kk' => (int)($row['kk'] ?? 0),
                'ktp_pengurus' => (int)($row['ktp_pengurus'] ?? 0)
            ];
        }
        $berkasQuery->close();
    } catch (Throwable $e) {
        $berkasMap = [];
    }

    foreach ($patients as $i => $patient) {
        $requestRaw = strtolower(trim((string)($patient['requestRaw'] ?? '')));
        $badgeClass = $requestRaw === 'surat kematian' ? 'text-bg-danger' : 'text-bg-primary';
        $requestNote = trim((string)($patient['requestNote'] ?? ''));
        $showRequestNote = $requestRaw === 'lain lain' && $requestNote !== '';

        $jenis = request_to_jenis((string)($patient['requestRaw'] ?? ''));
        $key = (int)($patient['id'] ?? 0) . '|' . $jenis;
        $pengajuanStatus = (string)($pengajuanStatusMap[$key] ?? '');

        $pengajuanLabel = 'Belum diajukan';
        $pengajuanBadgeClass = 'text-bg-secondary';
        if ($pengajuanStatus === 'diajukan') {
            $pengajuanLabel = 'Menunggu';
            $pengajuanBadgeClass = 'text-bg-warning';
        } elseif ($pengajuanStatus === 'diproses') {
            $pengajuanLabel = 'Diproses';
            $pengajuanBadgeClass = 'text-bg-info';
        } elseif ($pengajuanStatus === 'siap_cetak') {
            $pengajuanLabel = 'Siap cetak';
            $pengajuanBadgeClass = 'text-bg-success';
        } elseif ($pengajuanStatus === 'ditolak') {
            $pengajuanLabel = 'Ditolak';
            $pengajuanBadgeClass = 'text-bg-danger';
        }

        $berkas = $berkasMap[(int)($patient['id'] ?? 0)] ?? null;
        $berkasCount = 0;
        if (is_array($berkas)) {
            foreach ($berkas as $uploaded) {
                $berkasCount += (int)$uploaded > 0 ? 1 : 0;
            }
        }
        $berkasLabel = 'Berkas: Belum ada';
        $berkasBadgeClass = 'text-bg-secondary';
        if ($berkasCount > 0 && $berkasCount < 4) {
            $berkasLabel = 'Berkas: Sebagian';
            $berkasBadgeClass = 'text-bg-warning';
        } elseif ($berkasCount === 4) {
            $berkasLabel = 'Berkas: Lengkap';
            $berkasBadgeClass = 'text-bg-success';
        }

        $patients[$i]['requestBadgeClass'] = $badgeClass;
        $patients[$i]['showRequestNote'] = $showRequestNote;
        $patients[$i]['requestNote'] = $requestNote;
        $patients[$i]['pengajuanLabel'] = $pengajuanLabel;
        $patients[$i]['pengajuanBadgeClass'] = $pengajuanBadgeClass;
        $patients[$i]['berkasLabel'] = $berkasLabel;
        $patients[$i]['berkasBadgeClass'] = $berkasBadgeClass;
    }

    $patientTotal = count($patients);
    $latestRegistered = $patients[0]['createdAt'] ?? '-';
    $metrics = [
        ['key' => 'resume', 'label' => 'Resume', 'count' => $resumeCount, 'tone' => 'tone-info'],
        ['key' => 'kematian', 'label' => 'Kematian', 'count' => $deathCount, 'tone' => 'tone-warning'],
        ['key' => 'asuransi', 'label' => 'Asuransi', 'count' => $asuransiCount, 'tone' => 'tone-primary'],
        ['key' => 'jasa_rahaja', 'label' => 'Jasa Rahaja', 'count' => $jasaRahajaCount, 'tone' => 'tone-info'],
        ['key' => 'lain_lain', 'label' => 'Lain-Lain', 'count' => $lainLainCount, 'tone' => 'tone-warning']
    ];

    respond(true, '', [
        'patientTotal' => $patientTotal,
        'latestRegistered' => $latestRegistered,
        'metrics' => $metrics,
        'patients' => $patients
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    respond(false, 'Terjadi kesalahan server.');
}
