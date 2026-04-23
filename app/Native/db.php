<?php   
date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$localDbConfig = __DIR__ . '/db_config.php';
if (is_file($localDbConfig)) {
    require_once $localDbConfig;
}

if (!defined('DB_HOST')) {
    $envHost = getenv('DB_HOST');
    define('DB_HOST', ($envHost !== false && $envHost !== '') ? $envHost : '127.0.0.1');
}
if (!defined('DB_USER')) {
    $envUser = getenv('DB_USERNAME');
    define('DB_USER', ($envUser !== false && $envUser !== '') ? $envUser : 'dev');
}
if (!defined('DB_PASS')) {
    $envPass = getenv('DB_PASSWORD');
    define('DB_PASS', ($envPass !== false && $envPass !== '') ? $envPass : 'dev123');
}
if (!defined('DB_NAME')) {
    $envName = getenv('DB_DATABASE');
    define('DB_NAME', ($envName !== false && $envName !== '') ? $envName : 'rekammedis');
}
if (!defined('DB_PORT')) {
    $envPort = getenv('DB_PORT');
    define('DB_PORT', ($envPort !== false && $envPort !== '') ? (int)$envPort : 3306);
}

if (!defined('APP_UPLOAD_DIR')) {
    define('APP_UPLOAD_DIR', __DIR__ . DIRECTORY_SEPARATOR . 'uploads');
}

if (!defined('APP_UPLOAD_URL')) {
    define('APP_UPLOAD_URL', 'uploads');
}

function get_db_connection(): mysqli
{
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    $conn->set_charset('utf8mb4');
    try {
        $conn->query("SET time_zone = '+07:00'");
    } catch (Throwable $e) {
        // abaikan jika server tidak mengizinkan set time_zone
    }
    return $conn;
}

function format_no_rekam_medis(int $pasienId): string
{
    return 'RM' . str_pad((string)$pasienId, 8, '0', STR_PAD_LEFT);
}

function ensure_pasien_table(mysqli $conn): void
{
    $result = $conn->query("SHOW COLUMNS FROM pasien LIKE 'surat_permintaan'");
    if (!$result) {
        return;
    }
    $row = $result->fetch_assoc();
    $result->close();
    if (!$row) {
        return;
    }
    $type = strtolower((string)($row['Type'] ?? ''));
    if (strpos($type, "'asuransi'") === false || strpos($type, "'jasa rahaja'") === false || strpos($type, "'lain lain'") === false) {
        $conn->query("ALTER TABLE pasien MODIFY surat_permintaan enum('resume medis','surat kematian','asuransi','jasa rahaja','lain lain') NOT NULL");
    }

    $noteResult = $conn->query("SHOW COLUMNS FROM pasien LIKE 'surat_permintaan_catatan'");
    if ($noteResult) {
        $noteRow = $noteResult->fetch_assoc();
        $noteResult->close();
        if (!$noteRow) {
            $conn->query("ALTER TABLE pasien ADD COLUMN surat_permintaan_catatan text NULL AFTER surat_permintaan");
        }
    }
}

function ensure_permintaan_cetak_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS permintaan_cetak (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  jenis enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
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

    $result = $conn->query("SHOW COLUMNS FROM permintaan_cetak LIKE 'jenis'");
    if ($result) {
        $row = $result->fetch_assoc();
        $result->close();
        $type = strtolower((string)($row['Type'] ?? ''));
        if (strpos($type, "'asuransi'") === false || strpos($type, "'jasa_rahaja'") === false) {
            $conn->query("ALTER TABLE permintaan_cetak MODIFY jenis enum('resume','death','asuransi','jasa_rahaja') NOT NULL");
        }
    }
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

function ensure_notifikasi_verifikasi_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS notifikasi_verifikasi (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  jenis enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
  request_raw varchar(50) DEFAULT NULL,
  request_note text DEFAULT NULL,
  diminta_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dibaca_pada timestamp NULL DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  agen_pengguna text DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_notifikasi_verifikasi_pasien (pasien_id),
  KEY idx_notifikasi_verifikasi_dibaca (dibaca_pada),
  CONSTRAINT fk_notifikasi_verifikasi_pasien FOREIGN KEY (pasien_id) REFERENCES pasien (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;
    $conn->query($sql);

    $result = $conn->query("SHOW COLUMNS FROM notifikasi_verifikasi LIKE 'jenis'");
    if ($result) {
        $row = $result->fetch_assoc();
        $result->close();
        $type = strtolower((string)($row['Type'] ?? ''));
        if (strpos($type, "'asuransi'") === false || strpos($type, "'jasa_rahaja'") === false) {
            $conn->query("ALTER TABLE notifikasi_verifikasi MODIFY jenis enum('resume','death','asuransi','jasa_rahaja') NOT NULL");
        }
    }

    $rawResult = $conn->query("SHOW COLUMNS FROM notifikasi_verifikasi LIKE 'request_raw'");
    if ($rawResult) {
        $rawRow = $rawResult->fetch_assoc();
        $rawResult->close();
        if (!$rawRow) {
            $conn->query("ALTER TABLE notifikasi_verifikasi ADD COLUMN request_raw varchar(50) DEFAULT NULL AFTER jenis");
        }
    }

    $noteResult = $conn->query("SHOW COLUMNS FROM notifikasi_verifikasi LIKE 'request_note'");
    if ($noteResult) {
        $noteRow = $noteResult->fetch_assoc();
        $noteResult->close();
        if (!$noteRow) {
            $conn->query("ALTER TABLE notifikasi_verifikasi ADD COLUMN request_note text DEFAULT NULL AFTER request_raw");
        }
    }
}

function ensure_pengajuan_surat_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS pengajuan_surat (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  jenis enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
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

    $result = $conn->query("SHOW COLUMNS FROM pengajuan_surat LIKE 'jenis'");
    if ($result) {
        $row = $result->fetch_assoc();
        $result->close();
        $type = strtolower((string)($row['Type'] ?? ''));
        if (strpos($type, "'asuransi'") === false || strpos($type, "'jasa_rahaja'") === false) {
            $conn->query("ALTER TABLE pengajuan_surat MODIFY jenis enum('resume','death','asuransi','jasa_rahaja') NOT NULL");
        }
    }
}

function ensure_password_reset_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  token_hash char(64) NOT NULL,
  expires_at timestamp NOT NULL,
  created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at timestamp NULL DEFAULT NULL,
  ip varchar(45) DEFAULT NULL,
  agen_pengguna text DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_token_hash (token_hash),
  KEY idx_reset_pasien (pasien_id),
  KEY idx_reset_expires (expires_at),
  CONSTRAINT fk_reset_pasien FOREIGN KEY (pasien_id) REFERENCES pasien (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;
    $conn->query($sql);
}

function ensure_pernyataan_berkas_table(mysqli $conn): void
{
    $sql = <<<SQL
CREATE TABLE IF NOT EXISTS pernyataan_berkas (
  id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  pasien_id int(10) UNSIGNED NOT NULL,
  pernyataan_path varchar(255) NOT NULL DEFAULT '',
  ktp_path varchar(255) NOT NULL DEFAULT '',
  kk_path varchar(255) NOT NULL DEFAULT '',
  ktp_pengurus_path varchar(255) NOT NULL DEFAULT '',
  pernyataan_blob LONGBLOB NULL,
  pernyataan_mime varchar(60) NULL,
  pernyataan_filename varchar(160) NULL,
  pernyataan_size int(10) UNSIGNED NULL,
  ktp_blob LONGBLOB NULL,
  ktp_mime varchar(60) NULL,
  ktp_filename varchar(160) NULL,
  ktp_size int(10) UNSIGNED NULL,
  kk_blob LONGBLOB NULL,
  kk_mime varchar(60) NULL,
  kk_filename varchar(160) NULL,
  kk_size int(10) UNSIGNED NULL,
  ktp_pengurus_blob LONGBLOB NULL,
  ktp_pengurus_mime varchar(60) NULL,
  ktp_pengurus_filename varchar(160) NULL,
  ktp_pengurus_size int(10) UNSIGNED NULL,
  dibuat_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  diperbarui_pada timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_pernyataan_pasien (pasien_id),
  KEY idx_pernyataan_pasien (pasien_id),
  CONSTRAINT fk_pernyataan_pasien FOREIGN KEY (pasien_id) REFERENCES pasien (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;
    $conn->query($sql);

    $columns = [];
    $result = $conn->query("SHOW COLUMNS FROM pernyataan_berkas");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $columns[$row['Field']] = true;
        }
        $result->close();
    }

    $adds = [];
    if (!isset($columns['pernyataan_blob'])) {
        $adds[] = 'ADD COLUMN pernyataan_blob LONGBLOB NULL';
        $adds[] = 'ADD COLUMN pernyataan_mime varchar(60) NULL';
        $adds[] = 'ADD COLUMN pernyataan_filename varchar(160) NULL';
        $adds[] = 'ADD COLUMN pernyataan_size int(10) UNSIGNED NULL';
    }
    if (!isset($columns['ktp_blob'])) {
        $adds[] = 'ADD COLUMN ktp_blob LONGBLOB NULL';
        $adds[] = 'ADD COLUMN ktp_mime varchar(60) NULL';
        $adds[] = 'ADD COLUMN ktp_filename varchar(160) NULL';
        $adds[] = 'ADD COLUMN ktp_size int(10) UNSIGNED NULL';
    }
    if (!isset($columns['kk_blob'])) {
        $adds[] = 'ADD COLUMN kk_blob LONGBLOB NULL';
        $adds[] = 'ADD COLUMN kk_mime varchar(60) NULL';
        $adds[] = 'ADD COLUMN kk_filename varchar(160) NULL';
        $adds[] = 'ADD COLUMN kk_size int(10) UNSIGNED NULL';
    }
    if (!isset($columns['ktp_pengurus_blob'])) {
        $adds[] = 'ADD COLUMN ktp_pengurus_blob LONGBLOB NULL';
        $adds[] = 'ADD COLUMN ktp_pengurus_mime varchar(60) NULL';
        $adds[] = 'ADD COLUMN ktp_pengurus_filename varchar(160) NULL';
        $adds[] = 'ADD COLUMN ktp_pengurus_size int(10) UNSIGNED NULL';
    }

    if ($adds) {
        $conn->query('ALTER TABLE pernyataan_berkas ' . implode(', ', $adds));
    }
}
