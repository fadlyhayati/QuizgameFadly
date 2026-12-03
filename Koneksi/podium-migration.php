<?php

function podiumEnsureColumn($conn, $table, $column, $definition)
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `" . $table . "` LIKE '" . $column . "'");
    if (!$result) {
        return false;
    }
    $exists = mysqli_num_rows($result) > 0;
    mysqli_free_result($result);
    if ($exists) {
        return true;
    }
    try {
        return mysqli_query($conn, "ALTER TABLE `" . $table . "` ADD COLUMN `" . $column . "` " . $definition) === true;
    } catch (mysqli_sql_exception $exception) {
        if ((int) $exception->getCode() === 1060) {
            return true;
        }
        throw $exception;
    }
}

function podiumEnsureIndex($conn, $table, $indexName, $definition)
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $indexName = preg_replace('/[^a-zA-Z0-9_]/', '', $indexName);
    $result = mysqli_query($conn, "SHOW INDEX FROM `" . $table . "` WHERE Key_name = '" . $indexName . "'");
    if (!$result) {
        return false;
    }
    $exists = mysqli_num_rows($result) > 0;
    mysqli_free_result($result);
    if ($exists) {
        return true;
    }
    try {
        return mysqli_query($conn, "ALTER TABLE `" . $table . "` ADD " . $definition) === true;
    } catch (mysqli_sql_exception $exception) {
        if ((int) $exception->getCode() === 1061) {
            return true;
        }
        throw $exception;
    }
}

function podiumEnsureSchema($conn)
{
    try {
        $roleColumn = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'role'");
        if (!$roleColumn) {
            return false;
        }
        $roleInfo = mysqli_fetch_assoc($roleColumn);
        mysqli_free_result($roleColumn);
        if (!$roleInfo || strpos($roleInfo['Type'], "'dosen'") === false) {
            if (!mysqli_query(
                $conn,
                "ALTER TABLE users MODIFY role ENUM('admin', 'pembuat_soal', 'dosen', 'user') NOT NULL DEFAULT 'user'"
            )) {
                return false;
            }
        }

        if (!podiumEnsureColumn($conn, 'posisi_pemain', 'angkat_tangan', 'TINYINT(1) NOT NULL DEFAULT 0') ||
            !podiumEnsureColumn($conn, 'posisi_pemain', 'angkat_tangan_at', 'DATETIME NULL') ||
            !podiumEnsureIndex($conn, 'posisi_pemain', 'idx_posisi_pemain_updated_at', 'KEY idx_posisi_pemain_updated_at (updated_at)')) {
            return false;
        }

        $result = mysqli_query($conn, "SHOW COLUMNS FROM posisi_pemain LIKE 'sesi_id'");
        if (!$result) {
            return false;
        }
        $sessionColumn = mysqli_fetch_assoc($result);
        mysqli_free_result($result);
        if ($sessionColumn && strtoupper($sessionColumn['Null']) !== 'YES') {
            if (!mysqli_query($conn, "ALTER TABLE posisi_pemain MODIFY sesi_id BIGINT UNSIGNED NULL")) {
                return false;
            }
        }

        $tables = array(
            "CREATE TABLE IF NOT EXISTS kelas_podium (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS kelas_pertanyaan (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        foreach ($tables as $sql) {
            if (!mysqli_query($conn, $sql)) {
                return false;
            }
        }
        if (!podiumEnsureIndex(
            $conn,
            'kelas_pertanyaan',
            'idx_kelas_pertanyaan_ruang_created',
            'KEY idx_kelas_pertanyaan_ruang_created (ruang_key, created_at)'
        )) {
            return false;
        }

        if (!mysqli_query(
            $conn,
            "INSERT IGNORE INTO kelas_podium (ruang_key)
             VALUES ('ruang_kelas'), ('lab_komputer'), ('aula_kampus'), ('lab_sains')"
        )) {
            return false;
        }

        $email = 'dosen@kuis.local';
        $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? LIMIT 1");
        if (!$stmt) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_store_result($stmt);
        $exists = mysqli_stmt_num_rows($stmt) > 0;
        mysqli_stmt_close($stmt);
        if (!$exists) {
            $hash = password_hash('dosen123', PASSWORD_DEFAULT);
            if ($hash === false) {
                return false;
            }
            $name = 'Dosen Pengajar';
            $role = 'dosen';
            $stmt = mysqli_prepare(
                $conn,
                "INSERT IGNORE INTO users (nama_lengkap, email, password_hash, role, asal_daerah, email_verified)
                 VALUES (?, ?, ?, ?, 'Indonesia', 1)"
            );
            if (!$stmt) {
                return false;
            }
            mysqli_stmt_bind_param($stmt, 'ssss', $name, $email, $hash, $role);
            $ok = mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            if (!$ok) {
                return false;
            }
        }
        return true;
    } catch (Throwable $exception) {
        error_log('Migrasi podium kelas gagal: ' . $exception->getMessage());
        return false;
    }
}
