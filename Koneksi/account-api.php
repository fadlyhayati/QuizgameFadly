<?php

function apiKirimRespons($status, $data)
{
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

function apiAmbilTeks($data, $kunci)
{
    $nilai = $data[$kunci] ?? '';
    return is_string($nilai) ? trim($nilai) : '';
}

function apiMulaiSesiCsrf()
{
    require_once __DIR__ . '/google-oauth-common.php';
    try {
        quizStartSession();
    } catch (Throwable $exception) {
        error_log('Sesi API akun tidak dapat dimulai: ' . $exception->getMessage());
        apiKirimRespons(500, array(
            'success' => false,
            'message' => 'Sesi keamanan tidak dapat dimulai. Muat ulang halaman.'
        ));
    }

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        try {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        } catch (Throwable $exception) {
            error_log('Token CSRF tidak dapat dibuat: ' . $exception->getMessage());
            apiKirimRespons(500, array(
                'success' => false,
                'message' => 'Sesi keamanan tidak dapat disiapkan. Coba lagi.'
            ));
        }
    }
}

function apiValidasiCsrf($data)
{
    $csrf = apiAmbilTeks($data, 'csrf_token');
    if (
        empty($_SESSION['csrf_token']) ||
        !is_string($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf)
    ) {
        apiKirimRespons(403, array(
            'success' => false,
            'message' => 'Token keamanan tidak valid. Muat ulang halaman.'
        ));
    }
}

function apiSiapkanDatabaseOtp()
{
    require_once __DIR__ . '/koneksi.php';
    require_once __DIR__ . '/akun.php';
    if (!siapkanTabelAkun($conn)) {
        error_log('Gagal menyiapkan database OTP: ' . mysqli_error($conn));
        apiKirimRespons(500, array(
            'success' => false,
            'message' => 'Database akun belum siap. Periksa konfigurasi database.'
        ));
    }

    return $conn;
}

function apiEmailSudahTerdaftar($conn, $email)
{
    $stmt = mysqli_prepare($conn, 'SELECT id FROM users WHERE email = ? LIMIT 1');
    if (!$stmt) {
        throw new mysqli_sql_exception(mysqli_error($conn));
    }
    mysqli_stmt_bind_param($stmt, 's', $email);
    if (!mysqli_stmt_execute($stmt)) {
        $error = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        throw new mysqli_sql_exception($error);
    }
    mysqli_stmt_store_result($stmt);
    $exists = mysqli_stmt_num_rows($stmt) > 0;
    mysqli_stmt_close($stmt);
    return $exists;
}

function apiAmbilJsonEksternal($url)
{
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array('Accept: application/json'),
            CURLOPT_USERAGENT => 'QuizGameRegistration/1.0'
        ));

        $isi = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($isi === false || $status < 200 || $status >= 300) {
            throw new RuntimeException("External API request failed (HTTP " . $status . "): " . $error);
        }
    } else {
        $konteks = stream_context_create(array(
            'http' => array(
                'method' => 'GET',
                'timeout' => 15,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\nUser-Agent: QuizGameRegistration/1.0\r\n"
            ),
            'ssl' => array(
                'verify_peer' => true,
                'verify_peer_name' => true
            )
        ));

        set_error_handler(function ($severity, $message) {
            throw new RuntimeException($message);
        });

        try {
            $isi = file_get_contents($url, false, $konteks);
        } finally {
            restore_error_handler();
        }

        $status = 0;
        if (isset($http_response_header) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $cocok)) {
            $status = (int) $cocok[1];
        }

        if ($isi === false || $status < 200 || $status >= 300) {
            throw new RuntimeException("External API request failed (HTTP " . $status . ").");
        }
    }

    $hasil = json_decode($isi, true);
    if (!is_array($hasil)) {
        throw new RuntimeException("External API returned invalid JSON.");
    }

    return $hasil;
}

function apiWilayah()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header("Allow: GET");
        apiKirimRespons(405, array(
            "success" => false,
            "message" => "Endpoint wilayah hanya menerima metode GET."
        ));
    }

    $tipe = isset($_GET['type']) && is_string($_GET['type']) ? $_GET['type'] : '';
    $kode = isset($_GET['code']) && is_string($_GET['code']) ? $_GET['code'] : '';
    $urlApiWilayah = "https://wilayah.id/api";

    if ($tipe === 'countries') {
        $url = "https://countriesnow.space/api/v0.1/countries/positions";
    } elseif ($tipe === 'provinces') {
        $url = $urlApiWilayah . "/provinces.json";
    } elseif ($tipe === 'regencies' && preg_match('/^\d{2}$/', $kode)) {
        $url = $urlApiWilayah . "/regencies/" . $kode . ".json";
    } elseif ($tipe === 'districts' && preg_match('/^\d{2}\.\d{2}$/', $kode)) {
        $url = $urlApiWilayah . "/districts/" . $kode . ".json";
    } elseif ($tipe === 'villages' && preg_match('/^\d{2}\.\d{2}\.\d{2}$/', $kode)) {
        $url = $urlApiWilayah . "/villages/" . $kode . ".json";
    } else {
        apiKirimRespons(400, array(
            "success" => false,
            "message" => "Jenis atau kode wilayah tidak valid."
        ));
    }

    try {
        $hasil = apiAmbilJsonEksternal($url);

        if ($tipe === 'countries') {
            if (!empty($hasil['error']) || !isset($hasil['data']) || !is_array($hasil['data'])) {
                throw new RuntimeException("The country API returned invalid data.");
            }

            $negara = array();
            foreach ($hasil['data'] as $item) {
                if (isset($item['name']) && is_string($item['name']) && trim($item['name']) !== '') {
                    $negara[] = array("name" => trim($item['name']));
                }
            }

            apiKirimRespons(200, array("data" => $negara));
        }

        if (!isset($hasil['data']) || !is_array($hasil['data'])) {
            throw new RuntimeException("The region API returned invalid data.");
        }

        apiKirimRespons(200, $hasil);
    } catch (RuntimeException $exception) {
        error_log("API wilayah gagal: " . $exception->getMessage());
        apiKirimRespons(502, array(
            "success" => false,
            "message" => "Server tidak dapat mengambil data dari API wilayah. Pastikan koneksi internet dan konfigurasi SSL PHP XAMPP aktif."
        ));
    }
}

function apiDaftarAkun()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header("Allow: POST");
        apiKirimRespons(405, array(
            "success" => false,
            "message" => "Endpoint pendaftaran hanya menerima metode POST."
        ));
    }

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        apiKirimRespons(400, array(
            "success" => false,
            "message" => "Format data tidak valid."
        ));
    }

    apiMulaiSesiCsrf();
    apiValidasiCsrf($data);
    $conn = apiSiapkanDatabaseOtp();

    $namaLengkap = apiAmbilTeks($data, 'nama_lengkap');
    $email = strtolower(apiAmbilTeks($data, 'email'));
    $jenisKelamin = apiAmbilTeks($data, 'jenis_kelamin');
    $negara = apiAmbilTeks($data, 'negara');
    $password = is_string($data['password'] ?? null) ? $data['password'] : '';
    $konfirmasiPassword = is_string($data['konfirmasi_password'] ?? null) ? $data['konfirmasi_password'] : '';
    $provinsi = apiAmbilTeks($data, 'provinsi');
    $kabupatenKota = apiAmbilTeks($data, 'kabupaten_kota');
    $kecamatan = apiAmbilTeks($data, 'kecamatan');
    $kelurahanDesa = apiAmbilTeks($data, 'kelurahan_desa');
    $asalDaerah = $kabupatenKota !== '' ? $kabupatenKota : ($provinsi !== '' ? $provinsi : $negara);

    if (
        $namaLengkap === '' || $email === '' || $jenisKelamin === '' || $password === '' ||
        $konfirmasiPassword === '' || $negara === '' || $provinsi === '' ||
        $kabupatenKota === '' || $kecamatan === '' || $kelurahanDesa === ''
    ) {
        apiKirimRespons(422, array(
            "success" => false,
            "message" => "Semua kolom wajib diisi."
        ));
    }

    if (!in_array($jenisKelamin, array('Laki-laki', 'Perempuan'), true)) {
        apiKirimRespons(422, array(
            "success" => false,
            "message" => "Pilih jenis kelamin yang valid."
        ));
    }

    $batasPanjang = array(
        "Nama lengkap" => array($namaLengkap, 120),
        "Email" => array($email, 191),
        "Negara" => array($negara, 100),
        "Provinsi" => array($provinsi, 100),
        "Kabupaten / Kota" => array($kabupatenKota, 100),
        "Kecamatan" => array($kecamatan, 100),
        "Kelurahan / Desa" => array($kelurahanDesa, 100),
        "Asal Daerah" => array($asalDaerah, 150)
    );

    foreach ($batasPanjang as $label => $nilaiDanBatas) {
        $panjang = function_exists('mb_strlen')
            ? mb_strlen($nilaiDanBatas[0], 'UTF-8')
            : strlen($nilaiDanBatas[0]);

        if ($panjang > $nilaiDanBatas[1]) {
            apiKirimRespons(422, array(
                "success" => false,
                "message" => $label . " terlalu panjang."
            ));
        }
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiKirimRespons(422, array(
            "success" => false,
            "message" => "Format email tidak valid."
        ));
    }

    if (strlen($password) < 8 || strlen($password) > 72) {
        apiKirimRespons(422, array(
            "success" => false,
            "message" => "Password harus memiliki minimal 8 dan maksimal 72 byte."
        ));
    }

    if ($password !== $konfirmasiPassword) {
        apiKirimRespons(422, array(
            "success" => false,
            "message" => "Konfirmasi password tidak sama."
        ));
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        error_log("Gagal membuat hash password akun.");
        apiKirimRespons(500, array(
            "success" => false,
            "message" => "Akun belum dapat dibuat. Silakan coba lagi."
        ));
    }

    try {
        require_once __DIR__ . '/mailer.php';
        $mailerConfiguration = configurationMailerOtp();
        if (!$mailerConfiguration['success']) {
            apiKirimRespons(503, array(
                'success' => false,
                'message' => $mailerConfiguration['message']
            ));
        }

        if (apiEmailSudahTerdaftar($conn, $email)) {
            apiKirimRespons(409, array(
                'success' => false,
                'message' => 'Email tersebut sudah terdaftar.'
            ));
        }

        $otp = (string) random_int(100000, 999999);
        $otpHash = password_hash($otp, PASSWORD_DEFAULT);
        if ($otpHash === false) {
            throw new RuntimeException('Hash OTP tidak dapat dibuat.');
        }

        $payloadJson = json_encode(array(
            'nama_lengkap' => $namaLengkap,
            'jenis_kelamin' => $jenisKelamin,
            'negara' => $negara,
            'password_hash' => $passwordHash,
            'asal_daerah' => $asalDaerah,
            'provinsi' => $provinsi,
            'kabupaten_kota' => $kabupatenKota,
            'kecamatan' => $kecamatan,
            'kelurahan_desa' => $kelurahanDesa
        ), JSON_UNESCAPED_UNICODE);
        if ($payloadJson === false) {
            throw new RuntimeException('Data pendaftaran tidak dapat disiapkan.');
        }

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO email_otp_registrasi
                (email, otp_hash, payload_json, expires_at, attempts, last_sent_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), 0, NOW())
             ON DUPLICATE KEY UPDATE
                otp_hash = VALUES(otp_hash),
                payload_json = VALUES(payload_json),
                expires_at = VALUES(expires_at),
                attempts = 0,
                last_sent_at = NOW()"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'sss', $email, $otpHash, $payloadJson);
        if (!mysqli_stmt_execute($stmt)) {
            $error = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            throw new mysqli_sql_exception($error);
        }
        mysqli_stmt_close($stmt);

        $hasilKirim = kirimEmailOtpRegistrasi($email, $otp);
        if (!$hasilKirim['success']) {
            apiKirimRespons(502, array(
                'success' => false,
                'message' => $hasilKirim['message']
            ));
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('Gagal menyimpan OTP pendaftaran: ' . $exception->getMessage());
        apiKirimRespons(500, array(
            'success' => false,
            'message' => 'Kode verifikasi belum dapat disiapkan. Silakan coba lagi.'
        ));
    } catch (Throwable $exception) {
        error_log('Pendaftaran OTP gagal: ' . $exception->getMessage());
        apiKirimRespons(500, array(
            'success' => false,
            'message' => 'Pendaftaran belum dapat diproses. Silakan coba lagi.'
        ));
    }

    apiKirimRespons(200, array(
        'success' => true,
        'requires_otp' => true,
        'email' => $email,
        'resend_cooldown' => 60,
        'message' => 'Kode verifikasi 6 digit telah dikirim ke email Anda.'
    ));
}

function apiVerifikasiOtp()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiKirimRespons(405, array('success' => false, 'message' => 'Endpoint hanya menerima metode POST.'));
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        apiKirimRespons(400, array('success' => false, 'message' => 'Format data tidak valid.'));
    }
    apiMulaiSesiCsrf();
    apiValidasiCsrf($data);
    $conn = apiSiapkanDatabaseOtp();

    $email = strtolower(apiAmbilTeks($data, 'email'));
    $otp = apiAmbilTeks($data, 'otp');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\d{6}$/', $otp)) {
        apiKirimRespons(422, array('success' => false, 'message' => 'Masukkan email dan kode OTP 6 digit yang valid.'));
    }

    try {
        mysqli_begin_transaction($conn);
        $stmt = mysqli_prepare(
            $conn,
            'SELECT otp_hash, payload_json, expires_at, attempts, (expires_at > NOW())
             FROM email_otp_registrasi WHERE email = ? LIMIT 1 FOR UPDATE'
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $otpHash, $payloadJson, $expiresAt, $attempts, $otpMasihBerlaku);
        $found = mysqli_stmt_fetch($stmt);
        mysqli_stmt_close($stmt);

        if (!$found) {
            mysqli_rollback($conn);
            apiKirimRespons(404, array('success' => false, 'message' => 'Kode verifikasi tidak ditemukan. Daftar ulang untuk mengirim kode baru.'));
        }
        if ((int) $attempts >= 5) {
            mysqli_rollback($conn);
            apiKirimRespons(429, array('success' => false, 'message' => 'Batas percobaan kode tercapai. Kirim ulang kode untuk mencoba lagi.'));
        }
        if (!(bool) $otpMasihBerlaku) {
            mysqli_rollback($conn);
            apiKirimRespons(410, array('success' => false, 'message' => 'Kode verifikasi sudah kedaluwarsa. Kirim ulang kode untuk melanjutkan.'));
        }
        if (!password_verify($otp, $otpHash)) {
            $update = mysqli_prepare(
                $conn,
                'UPDATE email_otp_registrasi SET attempts = attempts + 1 WHERE email = ?'
            );
            if (!$update) {
                throw new mysqli_sql_exception(mysqli_error($conn));
            }
            mysqli_stmt_bind_param($update, 's', $email);
            if (!mysqli_stmt_execute($update)) {
                $error = mysqli_stmt_error($update);
                mysqli_stmt_close($update);
                throw new mysqli_sql_exception($error);
            }
            mysqli_stmt_close($update);
            mysqli_commit($conn);
            apiKirimRespons(422, array(
                'success' => false,
                'message' => 'Kode verifikasi salah. Sisa percobaan: ' . (4 - (int) $attempts) . '.'
            ));
        }

        $payload = json_decode($payloadJson, true);
        $kolomPayloadWajib = array(
            'nama_lengkap',
            'password_hash',
            'jenis_kelamin',
            'negara',
            'asal_daerah',
            'provinsi',
            'kabupaten_kota',
            'kecamatan',
            'kelurahan_desa'
        );
        $payloadValid = is_array($payload);
        foreach ($kolomPayloadWajib as $kolomPayload) {
            if (!is_array($payload) || !is_string($payload[$kolomPayload] ?? null)) {
                $payloadValid = false;
                break;
            }
        }
        if (!$payloadValid) {
            throw new RuntimeException('Payload OTP tersimpan tidak valid.');
        }

        $insert = mysqli_prepare(
            $conn,
            "INSERT INTO users
                (nama_lengkap, jenis_kelamin, email, negara, password_hash, role,
                 asal_daerah, provinsi, kabupaten_kota, kecamatan, kelurahan_desa,
                 auth_provider, email_verified)
             VALUES (?, ?, ?, ?, ?, 'user', ?, ?, ?, ?, ?, 'local', 1)"
        );
        if (!$insert) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param(
            $insert,
            'ssssssssss',
            $payload['nama_lengkap'],
            $payload['jenis_kelamin'],
            $email,
            $payload['negara'],
            $payload['password_hash'],
            $payload['asal_daerah'],
            $payload['provinsi'],
            $payload['kabupaten_kota'],
            $payload['kecamatan'],
            $payload['kelurahan_desa']
        );
        if (!mysqli_stmt_execute($insert)) {
            $errorCode = mysqli_stmt_errno($insert);
            $error = mysqli_stmt_error($insert);
            mysqli_stmt_close($insert);
            if ($errorCode === 1062) {
                mysqli_rollback($conn);
                apiKirimRespons(409, array('success' => false, 'message' => 'Email tersebut sudah terdaftar.'));
            }
            throw new mysqli_sql_exception($error, $errorCode);
        }
        $akunId = (int) mysqli_insert_id($conn);
        mysqli_stmt_close($insert);

        $delete = mysqli_prepare($conn, 'DELETE FROM email_otp_registrasi WHERE email = ?');
        if (!$delete) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($delete, 's', $email);
        if (!mysqli_stmt_execute($delete)) {
            $error = mysqli_stmt_error($delete);
            mysqli_stmt_close($delete);
            throw new mysqli_sql_exception($error);
        }
        mysqli_stmt_close($delete);

        if (!catatLogAktivitas($conn, $akunId, 'register_otp_verified', 'Berhasil memverifikasi email dan mendaftar.')) {
            throw new mysqli_sql_exception('Log verifikasi pendaftaran tidak dapat disimpan.');
        }
        mysqli_commit($conn);
    } catch (mysqli_sql_exception $exception) {
        if (isset($conn) && $conn instanceof mysqli) {
            mysqli_rollback($conn);
        }
        error_log('Verifikasi OTP gagal pada database: ' . $exception->getMessage());
        apiKirimRespons(500, array('success' => false, 'message' => 'Verifikasi belum dapat diselesaikan. Silakan coba lagi.'));
    } catch (Throwable $exception) {
        if (isset($conn) && $conn instanceof mysqli) {
            mysqli_rollback($conn);
        }
        error_log('Payload verifikasi OTP tidak dapat diproses: ' . $exception->getMessage());
        apiKirimRespons(500, array('success' => false, 'message' => 'Verifikasi belum dapat diselesaikan. Silakan coba lagi.'));
    }

    session_regenerate_id(true);
    $_SESSION['akun_id'] = $akunId;
    $_SESSION['nama_lengkap'] = $payload['nama_lengkap'];
    $_SESSION['email'] = $email;
    $_SESSION['role'] = 'user';

    apiKirimRespons(200, array(
        'success' => true,
        'message' => 'Verifikasi berhasil! Selamat datang.',
        'redirect' => 'Dashboard/Beranda.php'
    ));
}

function apiKirimUlangOtp()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiKirimRespons(405, array('success' => false, 'message' => 'Endpoint hanya menerima metode POST.'));
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        apiKirimRespons(400, array('success' => false, 'message' => 'Format data tidak valid.'));
    }
    apiMulaiSesiCsrf();
    apiValidasiCsrf($data);
    $conn = apiSiapkanDatabaseOtp();

    $email = strtolower(apiAmbilTeks($data, 'email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiKirimRespons(422, array('success' => false, 'message' => 'Alamat email tidak valid.'));
    }

    try {
        require_once __DIR__ . '/mailer.php';
        $mailerConfiguration = configurationMailerOtp();
        if (!$mailerConfiguration['success']) {
            apiKirimRespons(503, array('success' => false, 'message' => $mailerConfiguration['message']));
        }
        if (apiEmailSudahTerdaftar($conn, $email)) {
            apiKirimRespons(409, array('success' => false, 'message' => 'Email tersebut sudah terdaftar.'));
        }
        mysqli_begin_transaction($conn);
        $stmt = mysqli_prepare(
            $conn,
            'SELECT GREATEST(0, 60 - TIMESTAMPDIFF(SECOND, last_sent_at, NOW()))
             FROM email_otp_registrasi
             WHERE email = ? LIMIT 1 FOR UPDATE'
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $remaining);
        $found = mysqli_stmt_fetch($stmt);
        mysqli_stmt_close($stmt);
        if (!$found) {
            mysqli_rollback($conn);
            apiKirimRespons(404, array('success' => false, 'message' => 'Pendaftaran OTP tidak ditemukan. Silakan daftar kembali.'));
        }

        if ((int) $remaining > 0) {
            mysqli_rollback($conn);
            apiKirimRespons(429, array(
                'success' => false,
                'message' => 'Tunggu ' . (int) $remaining . ' detik sebelum meminta kode baru.',
                'resend_cooldown' => (int) $remaining
            ));
        }

        $otp = (string) random_int(100000, 999999);
        $otpHash = password_hash($otp, PASSWORD_DEFAULT);
        if ($otpHash === false) {
            throw new RuntimeException('Hash OTP tidak dapat dibuat.');
        }
        $update = mysqli_prepare(
            $conn,
            'UPDATE email_otp_registrasi
             SET otp_hash = ?, expires_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE),
                 attempts = 0, last_sent_at = NOW()
             WHERE email = ?'
        );
        if (!$update) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($update, 'ss', $otpHash, $email);
        if (!mysqli_stmt_execute($update)) {
            $error = mysqli_stmt_error($update);
            mysqli_stmt_close($update);
            throw new mysqli_sql_exception($error);
        }
        mysqli_stmt_close($update);
        mysqli_commit($conn);
    } catch (mysqli_sql_exception $exception) {
        if (isset($conn) && $conn instanceof mysqli) {
            mysqli_rollback($conn);
        }
        error_log('Gagal memperbarui OTP: ' . $exception->getMessage());
        apiKirimRespons(500, array('success' => false, 'message' => 'Kode baru belum dapat disiapkan. Silakan coba lagi.'));
    } catch (Throwable $exception) {
        if (isset($conn) && $conn instanceof mysqli) {
            mysqli_rollback($conn);
        }
        error_log('Pengiriman ulang OTP gagal: ' . $exception->getMessage());
        apiKirimRespons(500, array('success' => false, 'message' => 'Kode baru belum dapat disiapkan. Silakan coba lagi.'));
    }

    $hasilKirim = kirimEmailOtpRegistrasi($email, $otp);
    if (!$hasilKirim['success']) {
        apiKirimRespons(502, array('success' => false, 'message' => $hasilKirim['message']));
    }

    apiKirimRespons(200, array(
        'success' => true,
        'resend_cooldown' => 60,
        'message' => 'Kode verifikasi baru telah dikirim ke email Anda.'
    ));
}

function apiTokenCsrf()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        apiKirimRespons(405, array('success' => false, 'message' => 'Endpoint token hanya menerima metode GET.'));
    }
    apiMulaiSesiCsrf();
    apiKirimRespons(200, array('success' => true, 'csrf_token' => $_SESSION['csrf_token']));
}

function apiLengkapiProfilGoogle()
{
    require_once __DIR__ . '/google-oauth-common.php';
    try {
        quizStartSession();
    } catch (Throwable $exception) {
        error_log('Sesi pelengkapan profil tidak dapat dimulai: ' . $exception->getMessage());
        apiKirimRespons(500, array("success" => false, "message" => "Sesi tidak dapat dimulai. Muat ulang halaman."));
    }

    if (
        empty($_SESSION['akun_id']) ||
        ($_SESSION['role'] ?? '') !== 'user' ||
        empty($_SESSION['google_profile_incomplete'])
    ) {
        apiKirimRespons(403, array("success" => false, "message" => "Sesi pelengkapan profil tidak valid."));
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiKirimRespons(405, array("success" => false, "message" => "Endpoint hanya menerima metode POST."));
    }

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        apiKirimRespons(400, array("success" => false, "message" => "Format data tidak valid."));
    }

    $csrf = apiAmbilTeks($data, 'csrf_token');
    if (
        empty($_SESSION['csrf_token']) ||
        !is_string($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $csrf)
    ) {
        apiKirimRespons(403, array("success" => false, "message" => "Token keamanan tidak valid. Muat ulang halaman."));
    }

    $jenisKelamin = apiAmbilTeks($data, 'jenis_kelamin');
    $negara = apiAmbilTeks($data, 'negara');
    $provinsi = apiAmbilTeks($data, 'provinsi');
    $kabupatenKota = apiAmbilTeks($data, 'kabupaten_kota');
    $kecamatan = apiAmbilTeks($data, 'kecamatan');
    $kelurahanDesa = apiAmbilTeks($data, 'kelurahan_desa');
    $asalDaerah = $kabupatenKota !== '' ? $kabupatenKota : $provinsi;

    if (!in_array($jenisKelamin, array('Laki-laki', 'Perempuan'), true)) {
        apiKirimRespons(422, array("success" => false, "message" => "Pilih jenis kelamin yang valid."));
    }

    $batasPanjang = array(
        'Negara' => array($negara, 100),
        'Provinsi' => array($provinsi, 100),
        'Kabupaten / Kota' => array($kabupatenKota, 100),
        'Kecamatan' => array($kecamatan, 100),
        'Kelurahan / Desa' => array($kelurahanDesa, 100),
        'Asal Daerah' => array($asalDaerah, 150)
    );
    foreach ($batasPanjang as $label => $nilaiDanBatas) {
        $panjang = function_exists('mb_strlen')
            ? mb_strlen($nilaiDanBatas[0], 'UTF-8')
            : strlen($nilaiDanBatas[0]);
        if ($nilaiDanBatas[0] === '' || $panjang > $nilaiDanBatas[1]) {
            apiKirimRespons(422, array("success" => false, "message" => $label . " wajib diisi dan harus valid."));
        }
    }

    require_once __DIR__ . '/koneksi.php';
    require_once __DIR__ . '/akun.php';
    if (!siapkanTabelAkun($conn)) {
        error_log('Gagal menyiapkan tabel saat pelengkapan profil Google: ' . mysqli_error($conn));
        apiKirimRespons(500, array("success" => false, "message" => "Database profil belum siap."));
    }

    try {
        $stmt = mysqli_prepare(
            $conn,
            'UPDATE users
             SET jenis_kelamin = ?, negara = ?, provinsi = ?, kabupaten_kota = ?,
                 kecamatan = ?, kelurahan_desa = ?, asal_daerah = ?
             WHERE id = ? AND role = \'user\''
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        $userId = (int) $_SESSION['akun_id'];
        mysqli_stmt_bind_param(
            $stmt,
            'sssssssi',
            $jenisKelamin,
            $negara,
            $provinsi,
            $kabupatenKota,
            $kecamatan,
            $kelurahanDesa,
            $asalDaerah,
            $userId
        );
        if (!mysqli_stmt_execute($stmt)) {
            throw new mysqli_sql_exception(mysqli_stmt_error($stmt));
        }
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $exception) {
        error_log('Gagal menyimpan profil Google: ' . $exception->getMessage());
        apiKirimRespons(500, array("success" => false, "message" => "Profil belum dapat disimpan. Coba lagi."));
    }

    unset($_SESSION['google_profile_incomplete']);
    apiKirimRespons(200, array(
        "success" => true,
        "message" => "Profil berhasil dilengkapi.",
        "redirect" => "Beranda.php"
    ));
}

$aksi = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';

if ($aksi === 'wilayah') {
    apiWilayah();
}

if ($aksi === 'daftar') {
    apiDaftarAkun();
}

if ($aksi === 'token-csrf') {
    apiTokenCsrf();
}

if ($aksi === 'verifikasi-otp') {
    apiVerifikasiOtp();
}

if ($aksi === 'kirim-ulang-otp') {
    apiKirimUlangOtp();
}

if ($aksi === 'lengkapi-profil-google') {
    apiLengkapiProfilGoogle();
}

apiKirimRespons(404, array(
    "success" => false,
    "message" => "Aksi API tidak dikenal."
));

?>
