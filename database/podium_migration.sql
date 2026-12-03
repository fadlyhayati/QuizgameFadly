-- Idempotent MySQL/MariaDB migration. Runtime setup also applies these changes.
ALTER TABLE users
    MODIFY role ENUM('admin', 'pembuat_soal', 'dosen', 'user') NOT NULL DEFAULT 'user';

DELIMITER //
DROP PROCEDURE IF EXISTS podium_add_column_if_missing//
DROP PROCEDURE IF EXISTS podium_add_index_if_missing//
CREATE PROCEDURE podium_add_column_if_missing(
    IN p_table VARCHAR(64),
    IN p_column VARCHAR(64),
    IN p_definition VARCHAR(255)
)
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
    ) THEN
        SET @podium_sql = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
        PREPARE podium_stmt FROM @podium_sql;
        EXECUTE podium_stmt;
        DEALLOCATE PREPARE podium_stmt;
    END IF;
END//

CREATE PROCEDURE podium_add_index_if_missing(
    IN p_table VARCHAR(64),
    IN p_index VARCHAR(64),
    IN p_definition VARCHAR(255)
)
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND INDEX_NAME = p_index
    ) THEN
        SET @podium_sql = CONCAT('ALTER TABLE `', p_table, '` ADD ', p_definition);
        PREPARE podium_stmt FROM @podium_sql;
        EXECUTE podium_stmt;
        DEALLOCATE PREPARE podium_stmt;
    END IF;
END//
DELIMITER ;

CALL podium_add_column_if_missing('posisi_pemain', 'angkat_tangan', 'TINYINT(1) NOT NULL DEFAULT 0');
CALL podium_add_column_if_missing('posisi_pemain', 'angkat_tangan_at', 'DATETIME NULL');
CALL podium_add_index_if_missing('posisi_pemain', 'idx_posisi_pemain_updated_at', 'KEY idx_posisi_pemain_updated_at (updated_at)');
ALTER TABLE posisi_pemain MODIFY sesi_id BIGINT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS kelas_podium (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ruang_key VARCHAR(40) NOT NULL,
    presenter_user_id BIGINT UNSIGNED NULL,
    presenter_nama VARCHAR(150) NULL,
    is_presenting TINYINT(1) NOT NULL DEFAULT 0,
    presenting_started_at DATETIME NULL,
    materi_judul VARCHAR(200) NULL,
    materi_tipe ENUM('none','pdf','images') NOT NULL DEFAULT 'none',
    materi_files_json LONGTEXT NULL,
    current_slide INT NOT NULL DEFAULT 1,
    total_slides INT NOT NULL DEFAULT 0,
    camera_active TINYINT(1) NOT NULL DEFAULT 0,
    camera_updated_at BIGINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_kelas_podium_ruang (ruang_key),
    KEY idx_kelas_podium_presenting (is_presenting),
    CONSTRAINT fk_kelas_podium_presenter FOREIGN KEY (presenter_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kelas_pertanyaan (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ruang_key VARCHAR(40) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    nama_pengirim VARCHAR(150) NOT NULL,
    pertanyaan TEXT NOT NULL,
    jawaban TEXT NULL,
    dijawab_oleh VARCHAR(150) NULL,
    status ENUM('menunggu','terjawab') NOT NULL DEFAULT 'menunggu',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_kelas_pertanyaan_ruang_status (ruang_key, status, created_at),
    KEY idx_kelas_pertanyaan_ruang_created (ruang_key, created_at),
    KEY idx_kelas_pertanyaan_created (created_at),
    CONSTRAINT fk_kelas_pertanyaan_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CALL podium_add_index_if_missing('kelas_pertanyaan', 'idx_kelas_pertanyaan_ruang_created', 'KEY idx_kelas_pertanyaan_ruang_created (ruang_key, created_at)');
DROP PROCEDURE podium_add_column_if_missing;
DROP PROCEDURE podium_add_index_if_missing;

INSERT IGNORE INTO kelas_podium (ruang_key)
VALUES ('ruang_kelas'), ('lab_komputer'), ('aula_kampus'), ('lab_sains');

INSERT IGNORE INTO users
    (nama_lengkap, email, password_hash, role, asal_daerah, email_verified)
VALUES
    ('Dosen Pengajar', 'dosen@kuis.local',
     '$2y$10$1UYU0czQ3/H5Bpq5MtVGsekTZySrHpgDu5ygIVg/UNkQUPpcaQP9u',
     'dosen', 'Indonesia', 1);
