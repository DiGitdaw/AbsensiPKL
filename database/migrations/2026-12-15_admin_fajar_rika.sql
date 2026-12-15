-- Tambah 2 akun admin: Pak Fajar dan Bu Rika.
-- Password sementara (WAJIB diganti setelah login pertama):
--   fajar : Fajar#2026
--   rika  : Rika#2026
-- Password disimpan sebagai hash bcrypt, bukan teks biasa.
-- Aman dijalankan ulang: username unik, jadi baris tidak dobel.

INSERT INTO `admin` (`username`, `email`, `password`, `nama_lengkap`, `no_hp`, `foto_profil`)
VALUES
    ('fajar', NULL, '$2y$10$/rgBsTgYZiDfqlo8xQS2ReMfSVympb8.v0DEeCyB0Y49PDj133LcC', 'Pak Fajar', NULL, 'assets/default/photo-profile.png'),
    ('rika',  NULL, '$2y$10$c6Rdk1iMUrjiQc71lV3wtuNO5NHrQq18hQHu7AcYAaeGX4jpbw3/.', 'Bu Rika', NULL, 'assets/default/photo-profile.png')
ON DUPLICATE KEY UPDATE
    `nama_lengkap` = VALUES(`nama_lengkap`);
