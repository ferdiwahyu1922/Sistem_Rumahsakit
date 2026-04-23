<?php
// Koneksi database MySQL (sesuaikan kredensial XAMPP Anda)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!defined('APP_DRIVE_FOLDER_URL')) {
    define('APP_DRIVE_FOLDER_URL', 'https://drive.google.com/drive/folders/1EDXVDzem1QxouuD9elaz5FwHhmahQbJv');
}

if (!defined('APP_DRIVE_FOLDER_RESUME_URL')) {
    define('APP_DRIVE_FOLDER_RESUME_URL', 'https://drive.google.com/drive/folders/1eQSCrmsBZofpAiIKjutnNlN8zKpb195-');
}

if (!defined('APP_DRIVE_FOLDER_DEATH_URL')) {
    define('APP_DRIVE_FOLDER_DEATH_URL', 'https://drive.google.com/drive/folders/1mGRIVvnrZlzdRFflaYOJgrf9clHlEvfi');
}

function drive_folder_url(string $jenis): string
{
    $jenis = strtolower(trim($jenis));
    $url = '';
    if ($jenis === 'death' && defined('APP_DRIVE_FOLDER_DEATH_URL')) {
        $url = (string)APP_DRIVE_FOLDER_DEATH_URL;
    } elseif ($jenis === 'resume' && defined('APP_DRIVE_FOLDER_RESUME_URL')) {
        $url = (string)APP_DRIVE_FOLDER_RESUME_URL;
    }

    if ($url === '' && defined('APP_DRIVE_FOLDER_URL')) {
        $url = (string)APP_DRIVE_FOLDER_URL;
    }

    $url = trim($url);
    if ($url !== '' && !preg_match('~^https?://~i', $url)) {
        $url = '';
    }
    return $url;
}

function get_db_connection(): mysqli
{
    $host = 'sql305.infinityfree.com';
    $user = 'if0_40734001';
    $pass = 'rekammedis2025';
    $db   = 'if0_40734001_rekammedis'; // ganti XXX sesuai nama database yang bener di panel
    $port = 3306;

    $conn = new mysqli($host, $user, $pass, $db, $port);
    $conn->set_charset('utf8mb4');
    return $conn;
}

function format_no_rekam_medis(int $pasienId): string
{
    return 'RM' . str_pad((string)$pasienId, 8, '0', STR_PAD_LEFT); 
}

function ensure_permintaan_cetak_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS permintaan_cetak (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  jenis enum('resume','death') NOT NULL,
  diminta_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dibaca_pada timestamp NULL DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  agen_pengguna text DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_permintaan_cetak_pasien (pasien_id),
  KEY idx_permintaan_cetak_dibaca (dibaca_pada),
  CONSTRAINT fk_permintaan_cetak_pasien FOREIGN KEY (pasien_id) REFERENCES pasien (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;
    $conn->query($sql);
}

function ensure_notifikasi_pendaftaran_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS notifikasi_pendaftaran (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  diminta_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dibaca_pada timestamp NULL DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  agen_pengguna text DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_notifikasi_pendaftaran_pasien (pasien_id),
  KEY idx_notifikasi_pendaftaran_dibaca (dibaca_pada),
  CONSTRAINT fk_notifikasi_pendaftaran_pasien FOREIGN KEY (pasien_id) REFERENCES pasien (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;
    $conn->query($sql);
}

function ensure_pengajuan_surat_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS pengajuan_surat (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  jenis enum('resume','death') NOT NULL,
  status enum('diajukan','diproses','siap_cetak','ditolak') NOT NULL DEFAULT 'diajukan',
  catatan text DEFAULT NULL,
  diminta_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  diperbarui_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  disetujui_pada timestamp NULL DEFAULT NULL,
  admin_id int(10) UNSIGNED DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  agen_pengguna text DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_pengajuan_pasien_jenis (pasien_id, jenis),
  KEY idx_pengajuan_status (status),
  KEY idx_pengajuan_diminta_pada (diminta_pada),
  KEY idx_pengajuan_pasien (pasien_id),
  KEY idx_pengajuan_admin (admin_id),
  CONSTRAINT fk_pengajuan_pasien FOREIGN KEY (pasien_id) REFERENCES pasien (id) ON DELETE CASCADE,
  CONSTRAINT fk_pengajuan_admin FOREIGN KEY (admin_id) REFERENCES admin (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;
    $conn->query($sql);
}
