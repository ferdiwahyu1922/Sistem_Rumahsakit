  -- phpMyAdmin SQL Dump
  -- version 5.2.1
  -- https://www.phpmyadmin.net/
  --
  -- Host: 127.0.0.1
  -- Waktu pembuatan: 14 Des 2025 pada 17.53
  -- Versi server: 10.4.32-MariaDB
  -- Versi PHP: 8.2.12

  SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
  START TRANSACTION;
  SET time_zone = "+00:00";


  /*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
  /*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
  /*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
  /*!40101 SET NAMES utf8mb4 */;

  --
  -- Database: `rekammedis`
  --

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `admin`
  --

  CREATE TABLE `admin` (
    `id` int(10) UNSIGNED NOT NULL,
    `nama` varchar(150) NOT NULL,
    `email` varchar(150) NOT NULL,
    `kata_sandi_hash` varchar(255) NOT NULL,
    `dibuat_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `diperbarui_pada` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `login`
  --

  CREATE TABLE `login` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `jenis_pengguna` enum('pasien','admin') NOT NULL,
    `pasien_id` int(10) UNSIGNED DEFAULT NULL,
    `admin_id` int(10) UNSIGNED DEFAULT NULL,
    `masuk_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `ip` varchar(45) DEFAULT NULL,
    `agen_pengguna` text DEFAULT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `pasien`
  --

  CREATE TABLE `pasien` (
    `id` int(10) UNSIGNED NOT NULL,
    `no_rekam_medis` varchar(20) DEFAULT NULL,
    `nama` varchar(150) NOT NULL,
    `tempat_tanggal_lahir` varchar(120) NOT NULL,
    `jenis_kelamin` enum('Laki-laki','Wanita') DEFAULT NULL,
    `nik` char(16) NOT NULL,
    `alamat` text NOT NULL,
    `surat_permintaan` enum('resume medis','surat kematian','asuransi','jasa rahaja','lain lain') NOT NULL,
    `surat_permintaan_catatan` text DEFAULT NULL,
    `email` varchar(150) NOT NULL,
    `no_telepon` varchar(30) NOT NULL,
    `kata_sandi_hash` varchar(255) NOT NULL,
    `dibuat_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `diperbarui_pada` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `form_surat`
  --

  CREATE TABLE `form_surat` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `jenis` enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
    `data` longtext NOT NULL,
    `dibuat_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `diperbarui_pada` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `permintaan_cetak`
  --

  CREATE TABLE `permintaan_cetak` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `jenis` enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
    `request_raw` varchar(50) DEFAULT NULL,
    `request_note` text DEFAULT NULL,
    `diminta_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `dibaca_pada` timestamp NULL DEFAULT NULL,
    `ip` varchar(45) DEFAULT NULL,
    `agen_pengguna` text DEFAULT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `notifikasi_pendaftaran`
  --

  CREATE TABLE `notifikasi_pendaftaran` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `diminta_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `dibaca_pada` timestamp NULL DEFAULT NULL,
    `ip` varchar(45) DEFAULT NULL,
    `agen_pengguna` text DEFAULT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `notifikasi_verifikasi`
  --

  CREATE TABLE `notifikasi_verifikasi` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `jenis` enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
    `diminta_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `dibaca_pada` timestamp NULL DEFAULT NULL,
    `ip` varchar(45) DEFAULT NULL,
    `agen_pengguna` text DEFAULT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `pernyataan_berkas`
  --

  CREATE TABLE `pernyataan_berkas` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `pernyataan_path` varchar(255) NOT NULL DEFAULT '',
    `ktp_path` varchar(255) NOT NULL DEFAULT '',
    `kk_path` varchar(255) NOT NULL DEFAULT '',
    `ktp_pengurus_path` varchar(255) NOT NULL DEFAULT '',
    `pernyataan_blob` longblob DEFAULT NULL,
    `pernyataan_mime` varchar(60) DEFAULT NULL,
    `pernyataan_filename` varchar(160) DEFAULT NULL,
    `pernyataan_size` int(10) UNSIGNED DEFAULT NULL,
    `ktp_blob` longblob DEFAULT NULL,
    `ktp_mime` varchar(60) DEFAULT NULL,
    `ktp_filename` varchar(160) DEFAULT NULL,
    `ktp_size` int(10) UNSIGNED DEFAULT NULL,
    `kk_blob` longblob DEFAULT NULL,
    `kk_mime` varchar(60) DEFAULT NULL,
    `kk_filename` varchar(160) DEFAULT NULL,
    `kk_size` int(10) UNSIGNED DEFAULT NULL,
    `ktp_pengurus_blob` longblob DEFAULT NULL,
    `ktp_pengurus_mime` varchar(60) DEFAULT NULL,
    `ktp_pengurus_filename` varchar(160) DEFAULT NULL,
    `ktp_pengurus_size` int(10) UNSIGNED DEFAULT NULL,
    `dibuat_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `diperbarui_pada` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `pengajuan_surat`
  --

  CREATE TABLE `pengajuan_surat` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `jenis` enum('resume','death','asuransi','jasa_rahaja') NOT NULL,
    `status` enum('diajukan','diproses','siap_cetak','ditolak') NOT NULL DEFAULT 'diajukan',
    `catatan` text DEFAULT NULL,
    `diminta_pada` timestamp NOT NULL DEFAULT current_timestamp(),
    `diperbarui_pada` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `disetujui_pada` timestamp NULL DEFAULT NULL,
    `admin_id` int(10) UNSIGNED DEFAULT NULL,
    `ip` varchar(45) DEFAULT NULL,
    `agen_pengguna` text DEFAULT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  -- --------------------------------------------------------

  --
  -- Struktur dari tabel `password_reset_tokens`
  --

  CREATE TABLE `password_reset_tokens` (
    `id` bigint(20) UNSIGNED NOT NULL,
    `pasien_id` int(10) UNSIGNED NOT NULL,
    `token_hash` char(64) NOT NULL,
    `expires_at` timestamp NOT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    `used_at` timestamp NULL DEFAULT NULL,
    `ip` varchar(45) DEFAULT NULL,
    `agen_pengguna` text DEFAULT NULL
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

  --
  -- Indexes for dumped tables
  --

  --
  -- Indeks untuk tabel `admin`
  --
  ALTER TABLE `admin`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `email` (`email`);

  --
  -- Indeks untuk tabel `login`
  --
  ALTER TABLE `login`
    ADD PRIMARY KEY (`id`),
    ADD KEY `fk_login_pasien` (`pasien_id`),
    ADD KEY `fk_login_admin` (`admin_id`);

  --
  -- Indeks untuk tabel `pasien`
  --
  ALTER TABLE `pasien`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `no_rekam_medis` (`no_rekam_medis`),
    ADD UNIQUE KEY `nik` (`nik`),
    ADD UNIQUE KEY `email` (`email`);

  --
  -- Indeks untuk tabel `form_surat`
  --
  ALTER TABLE `form_surat`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `uniq_pasien_jenis` (`pasien_id`,`jenis`),
    ADD KEY `idx_form_surat_pasien` (`pasien_id`);

  --
  -- Indeks untuk tabel `permintaan_cetak`
  --
  ALTER TABLE `permintaan_cetak`
    ADD PRIMARY KEY (`id`),
    ADD KEY `idx_permintaan_cetak_pasien` (`pasien_id`),
    ADD KEY `idx_permintaan_cetak_dibaca` (`dibaca_pada`);

  --
  -- Indeks untuk tabel `notifikasi_pendaftaran`
  --
  ALTER TABLE `notifikasi_pendaftaran`
    ADD PRIMARY KEY (`id`),
    ADD KEY `idx_notifikasi_pendaftaran_pasien` (`pasien_id`),
    ADD KEY `idx_notifikasi_pendaftaran_dibaca` (`dibaca_pada`);

  --
  -- Indeks untuk tabel `notifikasi_verifikasi`
  --
  ALTER TABLE `notifikasi_verifikasi`
    ADD PRIMARY KEY (`id`),
    ADD KEY `idx_notifikasi_verifikasi_pasien` (`pasien_id`),
    ADD KEY `idx_notifikasi_verifikasi_dibaca` (`dibaca_pada`);

  --
  -- Indeks untuk tabel `pernyataan_berkas`
  --
  ALTER TABLE `pernyataan_berkas`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `uniq_pernyataan_pasien` (`pasien_id`),
    ADD KEY `idx_pernyataan_pasien` (`pasien_id`);

  --
  -- Indeks untuk tabel `pengajuan_surat`
  --
  ALTER TABLE `pengajuan_surat`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `uniq_pengajuan_pasien_jenis` (`pasien_id`,`jenis`),
    ADD KEY `idx_pengajuan_status` (`status`),
    ADD KEY `idx_pengajuan_diminta_pada` (`diminta_pada`),
    ADD KEY `idx_pengajuan_pasien` (`pasien_id`),
    ADD KEY `idx_pengajuan_admin` (`admin_id`);

  --
  -- Indeks untuk tabel `password_reset_tokens`
  --
  ALTER TABLE `password_reset_tokens`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `uniq_token_hash` (`token_hash`),
    ADD KEY `idx_reset_pasien` (`pasien_id`),
    ADD KEY `idx_reset_expires` (`expires_at`);

  --
  -- AUTO_INCREMENT untuk tabel yang dibuang
  --

  --
  -- AUTO_INCREMENT untuk tabel `admin`
  --
  ALTER TABLE `admin`
    MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `login`
  --
  ALTER TABLE `login`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

  --
  -- AUTO_INCREMENT untuk tabel `pasien`
  --
  ALTER TABLE `pasien`
    MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

  --
  -- AUTO_INCREMENT untuk tabel `form_surat`
  --
  ALTER TABLE `form_surat`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `permintaan_cetak`
  --
  ALTER TABLE `permintaan_cetak`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `notifikasi_pendaftaran`
  --
  ALTER TABLE `notifikasi_pendaftaran`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `notifikasi_verifikasi`
  --
  ALTER TABLE `notifikasi_verifikasi`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `pernyataan_berkas`
  --
  ALTER TABLE `pernyataan_berkas`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `pengajuan_surat`
  --
  ALTER TABLE `pengajuan_surat`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- AUTO_INCREMENT untuk tabel `password_reset_tokens`
  --
  ALTER TABLE `password_reset_tokens`
    MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

  --
  -- Ketidakleluasaan untuk tabel pelimpahan (Dumped Tables)
  --

  --
  -- Ketidakleluasaan untuk tabel `login`
  --
  ALTER TABLE `login`
    ADD CONSTRAINT `fk_login_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin` (`id`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_login_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;

  --
  -- Ketidakleluasaan untuk tabel `form_surat`
  --
  ALTER TABLE `form_surat`
    ADD CONSTRAINT `fk_form_surat_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;

  --
  -- Ketidakleluasaan untuk tabel `permintaan_cetak`
  --
  ALTER TABLE `permintaan_cetak`
    ADD CONSTRAINT `fk_permintaan_cetak_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;

  --
  -- Ketidakleluasaan untuk tabel `notifikasi_pendaftaran`
  --
  ALTER TABLE `notifikasi_pendaftaran`
    ADD CONSTRAINT `fk_notifikasi_pendaftaran_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;

  --
  -- Ketidakleluasaan untuk tabel `notifikasi_verifikasi`
  --
  ALTER TABLE `notifikasi_verifikasi`
    ADD CONSTRAINT `fk_notifikasi_verifikasi_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;

  --
  -- Ketidakleluasaan untuk tabel `pernyataan_berkas`
  --
  ALTER TABLE `pernyataan_berkas`
    ADD CONSTRAINT `fk_pernyataan_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;

  --
  -- Ketidakleluasaan untuk tabel `pengajuan_surat`
  --
  ALTER TABLE `pengajuan_surat`
    ADD CONSTRAINT `fk_pengajuan_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE,
    ADD CONSTRAINT `fk_pengajuan_admin` FOREIGN KEY (`admin_id`) REFERENCES `admin` (`id`) ON DELETE SET NULL;

  --
  -- Ketidakleluasaan untuk tabel `password_reset_tokens`
  --
  ALTER TABLE `password_reset_tokens`
    ADD CONSTRAINT `fk_reset_pasien` FOREIGN KEY (`pasien_id`) REFERENCES `pasien` (`id`) ON DELETE CASCADE;
  COMMIT;

  /*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
  /*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
  /*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
