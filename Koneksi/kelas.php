<?php

ini_set('display_errors', '0');
ob_start();
session_start();

function kelasJson($status, $data)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

function kelasAllowedRoom($room)
{
    return in_array($room, array('ruang_kelas', 'lab_komputer', 'aula_kampus', 'lab_sains'), true);
}

function kelasTeacher($role)
{
    return in_array($role, array('dosen', 'pembuat_soal', 'admin'), true);
}

function kelasRequireCsrf()
{
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $token)) {
        kelasJson(403, array('success' => false, 'message' => 'Token keamanan tidak valid.'));
    }
}

$userId = isset($_SESSION['akun_id']) ? (int) $_SESSION['akun_id'] : 0;
$role = isset($_SESSION['role']) ? (string) $_SESSION['role'] : '';
$sessionName = isset($_SESSION['nama_panggilan']) && $_SESSION['nama_panggilan'] !== ''
    ? (string) $_SESSION['nama_panggilan']
    : (isset($_SESSION['nama_lengkap']) ? (string) $_SESSION['nama_lengkap'] : 'Peserta');
if ($userId <= 0) {
    kelasJson(403, array('success' => false, 'message' => 'Sesi pengguna tidak valid.'));
}

$action = isset($_GET['aksi']) && is_string($_GET['aksi']) ? $_GET['aksi'] :
    (isset($_POST['aksi']) && is_string($_POST['aksi']) ? $_POST['aksi'] : '');
$room = isset($_GET['ruang']) && is_string($_GET['ruang']) ? $_GET['ruang'] :
    (isset($_POST['ruang']) && is_string($_POST['ruang']) ? $_POST['ruang'] : '');
if (!kelasAllowedRoom($room)) {
    kelasJson(422, array('success' => false, 'message' => 'Ruangan tidak valid.'));
}
if ($action === 'status' || $action === 'file_materi' || $action === 'kamera_frame') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        kelasJson(405, array('success' => false, 'message' => 'Metode tidak diizinkan.'));
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    kelasJson(405, array('success' => false, 'message' => 'Metode tidak diizinkan.'));
} else {
    kelasRequireCsrf();
}

session_write_close();
require_once __DIR__ . '/koneksi.php';

$roomBoundsByKey = array(
    'ruang_kelas' => array(620, 300, 1620, 1150),
    'lab_komputer' => array(1800, 300, 2800, 1150),
    'aula_kampus' => array(620, 1420, 1620, 2470),
    'lab_sains' => array(1800, 1420, 2800, 2470)
);
$roomBounds = $roomBoundsByKey[$room];

function kelasFetchPodium($conn, $room)
{
    $stmt = mysqli_prepare(
        $conn,
        "SELECT p.presenter_user_id, p.presenter_nama, p.is_presenting, p.presenting_started_at,
                p.materi_judul, p.materi_tipe, p.materi_files_json, p.current_slide,
                p.total_slides, p.camera_active, p.camera_updated_at
         FROM kelas_podium p WHERE p.ruang_key = ? LIMIT 1"
    );
    if (!$stmt) {
        throw new mysqli_sql_exception(mysqli_error($conn));
    }
    mysqli_stmt_bind_param($stmt, 's', $room);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result(
        $stmt,
        $presenterId,
        $presenterName,
        $isPresenting,
        $presentingStarted,
        $title,
        $type,
        $filesJson,
        $currentSlide,
        $totalSlides,
        $cameraActive,
        $cameraUpdated
    );
    $found = mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);
    if (!$found) {
        throw new RuntimeException('Status podium tidak tersedia.');
    }
    $files = json_decode((string) $filesJson, true);
    if (!is_array($files)) {
        $files = array();
    }
    return array(
        'presenter_user_id' => $presenterId === null ? null : (int) $presenterId,
        'presenter_nama' => $presenterName,
        'is_presenting' => (bool) $isPresenting,
        'presenting_started_at' => $presentingStarted,
        'materi_judul' => $title,
        'materi_tipe' => $type,
        'files' => $files,
        'current_slide' => (int) $currentSlide,
        'total_slides' => (int) $totalSlides,
        'camera_active' => (bool) $cameraActive,
        'camera_updated_at' => (int) $cameraUpdated
    );
}

function kelasCanPresent($conn, $room, $userId)
{
    $stmt = mysqli_prepare($conn, "SELECT presenter_user_id, is_presenting FROM kelas_podium WHERE ruang_key = ? LIMIT 1");
    if (!$stmt) {
        throw new mysqli_sql_exception(mysqli_error($conn));
    }
    mysqli_stmt_bind_param($stmt, 's', $room);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $presenterId, $active);
    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);
    return (int) $presenterId === $userId && (int) $active === 1;
}

function kelasMakeDirectory()
{
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'quizgame_kelas';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Direktori materi tidak dapat disiapkan.');
    }
    return $directory;
}

try {
    if ($action === 'file_materi') {
        $name = isset($_GET['file']) && is_string($_GET['file']) ? $_GET['file'] : '';
        if ($name === '' || basename($name) !== $name ||
            !preg_match('/^' . preg_quote($room, '/') . '_[a-f0-9]{32}\.(pdf|jpg|png|webp)$/', $name)) {
            http_response_code(404);
            exit();
        }
        $podium = kelasFetchPodium($conn, $room);
        $listed = false;
        foreach ($podium['files'] as $entry) {
            if (isset($entry['file']) && $entry['file'] === $name) {
                $listed = true;
                break;
            }
        }
        if (!$listed || !$podium['is_presenting']) {
            http_response_code(404);
            exit();
        }
        $path = kelasMakeDirectory() . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            http_response_code(404);
            exit();
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = $extension === 'pdf' ? 'application/pdf' :
            ($extension === 'png' ? 'image/png' : ($extension === 'webp' ? 'image/webp' : 'image/jpeg'));
        header('Content-Type: ' . $mime);
        header('Cache-Control: no-store');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="' . $name . '"');
        readfile($path);
        exit();
    }

    if ($action === 'kamera_frame') {
        $podium = kelasFetchPodium($conn, $room);
        if (!$podium['is_presenting'] || !$podium['camera_active']) {
            http_response_code(404);
            exit();
        }
        $path = kelasMakeDirectory() . DIRECTORY_SEPARATOR . 'cam_' . $room . '.jpg';
        if (!is_file($path)) {
            http_response_code(404);
            exit();
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: no-store');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit();
    }

    if ($action === 'status') {
        $podium = kelasFetchPodium($conn, $room);
        $b = $roomBounds;
        $stmt = mysqli_prepare(
            $conn,
            "SELECT pp.user_id, COALESCE(NULLIF(u.nama_panggilan, ''), u.nama_lengkap),
                    MIN(pp.angkat_tangan_at) AS raised_at
             FROM posisi_pemain pp JOIN users u ON u.id = pp.user_id
             WHERE pp.angkat_tangan = 1 AND pp.updated_at >= NOW() - INTERVAL 90 SECOND
               AND pp.pos_x BETWEEN ? AND ? AND pp.pos_y BETWEEN ? AND ?
             GROUP BY pp.user_id, u.nama_panggilan, u.nama_lengkap
             ORDER BY raised_at ASC LIMIT 50"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'iiii', $b[0], $b[2], $b[1], $b[3]);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $handId, $handName, $handAt);
        $hands = array();
        while (mysqli_stmt_fetch($stmt)) {
            $hands[] = array('user_id' => (int) $handId, 'name' => $handName, 'raised_at' => $handAt);
        }
        mysqli_stmt_close($stmt);

        $stmt = mysqli_prepare(
            $conn,
            "SELECT id, user_id, nama_pengirim, pertanyaan, jawaban, dijawab_oleh, status, created_at
             FROM kelas_pertanyaan WHERE ruang_key = ? ORDER BY created_at DESC, id DESC LIMIT 30"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 's', $room);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $questionId, $questionUser, $senderName, $question, $answer, $answeredBy, $questionStatus, $createdAt);
        $questions = array();
        while (mysqli_stmt_fetch($stmt)) {
            $questions[] = array(
                'id' => (int) $questionId,
                'user_id' => (int) $questionUser,
                'name' => $senderName,
                'question' => $question,
                'answer' => $answer,
                'answered_by' => $answeredBy,
                'status' => $questionStatus,
                'created_at' => $createdAt
            );
        }
        mysqli_stmt_close($stmt);
        kelasJson(200, array(
            'success' => true,
            'podium' => $podium,
            'hands' => $hands,
            'questions' => $questions,
            'current_user_id' => $userId,
            'is_teacher' => kelasTeacher($role)
        ));
    }

    if ($action === 'angkat_tangan') {
        $raised = isset($_POST['raised']) && $_POST['raised'] === '1' ? 1 : 0;
        $b = $roomBounds;
        $handMode = isset($_POST['mode']) && $_POST['mode'] === 'kelas' ? 'kelas' : 'kuis';
        $sessionId = filter_var($_POST['sesi_id'] ?? null, FILTER_VALIDATE_INT);
        $left = $b[0];
        $right = $b[2];
        $top = $b[1];
        $bottom = $b[3];
        if ($handMode === 'kelas') {
            $sql = "UPDATE posisi_pemain SET angkat_tangan = ?, angkat_tangan_at = " .
                ($raised ? "NOW()" : "NULL") . ", updated_at = NOW()
                 WHERE sesi_id IS NULL AND user_id = ?
                   AND (? = 0 OR (pos_x BETWEEN ? AND ? AND pos_y BETWEEN ? AND ?
                                  AND updated_at >= NOW() - INTERVAL 90 SECOND))";
        } else {
            if ($sessionId === false || $sessionId <= 0) {
                kelasJson(422, array('success' => false, 'message' => 'Sesi kuis tidak valid.'));
            }
            $sql = "UPDATE posisi_pemain SET angkat_tangan = ?, angkat_tangan_at = " .
                ($raised ? "NOW()" : "NULL") . ", updated_at = NOW()
                 WHERE sesi_id = ? AND user_id = ? AND pos_x BETWEEN ? AND ? AND pos_y BETWEEN ? AND ?
                   AND updated_at >= NOW() - INTERVAL 90 SECOND";
        }
        $stmt = mysqli_prepare($conn, $sql);
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        if ($handMode === 'kelas') {
            mysqli_stmt_bind_param($stmt, 'iiiiiii', $raised, $userId, $raised, $left, $right, $top, $bottom);
        } else {
            $sessionId = (int) $sessionId;
            mysqli_stmt_bind_param($stmt, 'iiiiiii', $raised, $sessionId, $userId, $left, $right, $top, $bottom);
        }
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true, 'raised' => (bool) $raised));
    }

    if ($action === 'turunkan_tangan') {
        if (!kelasTeacher($role) && $action !== 'tutup_ppt') {
            kelasJson(403, array('success' => false, 'message' => 'Akses pengajar diperlukan.'));
        }
        $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($targetId === false || $targetId <= 0) {
            kelasJson(422, array('success' => false, 'message' => 'Peserta tidak valid.'));
        }
        $b = $roomBounds;
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE posisi_pemain SET angkat_tangan = 0, angkat_tangan_at = NULL
             WHERE user_id = ? AND pos_x BETWEEN ? AND ? AND pos_y BETWEEN ? AND ?"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'iiiii', $targetId, $b[0], $b[2], $b[1], $b[3]);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true));
    }

    if ($action === 'kirim_pertanyaan') {
        $question = isset($_POST['pertanyaan']) && is_string($_POST['pertanyaan']) ? trim($_POST['pertanyaan']) : '';
        $question = function_exists('mb_substr') ? mb_substr($question, 0, 1000, 'UTF-8') : substr($question, 0, 1000);
        if ($question === '') {
            kelasJson(422, array('success' => false, 'message' => 'Pertanyaan tidak boleh kosong.'));
        }
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO kelas_pertanyaan (ruang_key, user_id, nama_pengirim, pertanyaan) VALUES (?, ?, ?, ?)"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'siss', $room, $userId, $sessionName, $question);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true));
    }

    if ($action === 'jawab_pertanyaan') {
        if (!kelasTeacher($role)) {
            kelasJson(403, array('success' => false, 'message' => 'Akses pengajar diperlukan.'));
        }
        $questionId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $answer = isset($_POST['jawaban']) && is_string($_POST['jawaban']) ? trim($_POST['jawaban']) : '';
        if ($questionId === false || $questionId <= 0 || $answer === '') {
            kelasJson(422, array('success' => false, 'message' => 'Jawaban atau pertanyaan tidak valid.'));
        }
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE kelas_pertanyaan SET jawaban = ?, dijawab_oleh = ?, status = 'terjawab', answered_at = NOW()
             WHERE id = ? AND ruang_key = ?"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'ssis', $answer, $sessionName, $questionId, $room);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true));
    }

    if (!kelasTeacher($role)) {
        kelasJson(403, array('success' => false, 'message' => 'Akses podium hanya untuk Dosen / Pengajar.'));
    }

    if ($action === 'mulai_podium') {
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE kelas_podium SET presenter_user_id = ?, presenter_nama = ?, is_presenting = 1,
                presenting_started_at = NOW(), current_slide = 1, total_slides = 0,
                materi_judul = NULL, materi_tipe = 'none', materi_files_json = NULL,
                camera_active = 0, camera_updated_at = 0
             WHERE ruang_key = ? AND is_presenting = 0"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'iss', $userId, $sessionName, $room);
        mysqli_stmt_execute($stmt);
        $updated = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($updated !== 1) {
            kelasJson(409, array('success' => false, 'message' => 'Podium sedang digunakan pengajar lain.'));
        }
        kelasJson(200, array('success' => true));
    }

    if ($action === 'upload_materi') {
        $current = kelasFetchPodium($conn, $room);
        if ($current['is_presenting'] && (int) $current['presenter_user_id'] !== $userId) {
            kelasJson(409, array('success' => false, 'message' => 'Podium sedang digunakan pengajar lain.'));
        }
        if (empty($_FILES['materi']) || !is_array($_FILES['materi']['name'])) {
            kelasJson(422, array('success' => false, 'message' => 'Pilih satu PDF atau gambar slide.'));
        }
        $files = $_FILES['materi'];
        $count = count($files['name']);
        if ($count < 1 || $count > 30) {
            kelasJson(422, array('success' => false, 'message' => 'Unggah satu PDF atau maksimal 30 gambar.'));
        }
        $totalBytes = array_sum(array_map('intval', $files['size']));
        if ($totalBytes > 90 * 1024 * 1024) {
            kelasJson(413, array('success' => false, 'message' => 'Ukuran gabungan slide gambar maksimal 90 MB.'));
        }
        $directory = kelasMakeDirectory();
        $stored = array();
        $type = null;
        $title = 'Materi Presentasi';
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        for ($i = 0; $i < $count; $i++) {
            if ((int) $files['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($files['tmp_name'][$i])) {
                kelasJson(422, array('success' => false, 'message' => 'Salah satu file tidak berhasil diunggah.'));
            }
            $size = (int) $files['size'][$i];
            $mime = $finfo->file($files['tmp_name'][$i]);
            $extension = strtolower(pathinfo((string) $files['name'][$i], PATHINFO_EXTENSION));
            if ($count === 1 && $mime === 'application/pdf' && $extension === 'pdf' && $size <= 15 * 1024 * 1024) {
                $type = 'pdf';
                $storedExtension = 'pdf';
            } elseif ($mime === 'image/jpeg' && in_array($extension, array('jpg', 'jpeg'), true)) {
                $type = $type === null || $type === 'images' ? 'images' : '';
                $storedExtension = 'jpg';
            } elseif ($mime === 'image/png' && $extension === 'png') {
                $type = $type === null || $type === 'images' ? 'images' : '';
                $storedExtension = 'png';
            } elseif ($mime === 'image/webp' && $extension === 'webp') {
                $type = $type === null || $type === 'images' ? 'images' : '';
                $storedExtension = 'webp';
            } else {
                kelasJson(422, array('success' => false, 'message' => 'Format materi harus PDF, JPG, PNG, atau WebP.'));
            }
            if ($type === '') {
                kelasJson(422, array('success' => false, 'message' => 'Jangan mencampur PDF dan gambar dalam satu unggahan.'));
            }
            if ($type === 'pdf' && $size > 15 * 1024 * 1024) {
                kelasJson(422, array('success' => false, 'message' => 'Ukuran PDF maksimal 15 MB.'));
            }
            $storedName = $room . '_' . bin2hex(random_bytes(16)) . '.' . $storedExtension;
            if (!move_uploaded_file($files['tmp_name'][$i], $directory . DIRECTORY_SEPARATOR . $storedName)) {
                throw new RuntimeException('File materi tidak dapat disimpan.');
            }
            $stored[] = array(
                'file' => $storedName,
                'url' => 'kelas.php?aksi=file_materi&ruang=' . rawurlencode($room) . '&file=' . rawurlencode($storedName)
            );
            if ($i === 0) {
                $original = pathinfo((string) $files['name'][$i], PATHINFO_FILENAME);
                $title = function_exists('mb_substr') ? mb_substr($original, 0, 200, 'UTF-8') : substr($original, 0, 200);
            }
        }
        $filesJson = json_encode($stored, JSON_UNESCAPED_SLASHES);
        $total = $type === 'pdf' ? 1 : count($stored);
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE kelas_podium SET
                presenting_started_at = IF(presenter_user_id = ? AND is_presenting = 1, presenting_started_at, NOW()),
                presenter_user_id = ?, presenter_nama = ?, is_presenting = 1,
                materi_judul = ?, materi_tipe = ?, materi_files_json = ?,
                current_slide = 1, total_slides = ?,
                camera_active = IF(presenter_user_id = ? AND is_presenting = 1 AND camera_active = 1, 1, 0),
                camera_updated_at = IF(presenter_user_id = ? AND is_presenting = 1 AND camera_active = 1, camera_updated_at, 0)
             WHERE ruang_key = ? AND (is_presenting = 0 OR presenter_user_id = ?)"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'iissssiiisi', $userId, $userId, $sessionName, $title, $type, $filesJson, $total, $userId, $userId, $room, $userId);
        mysqli_stmt_execute($stmt);
        $updated = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($updated < 1) {
            kelasJson(409, array('success' => false, 'message' => 'Podium sedang digunakan pengajar lain.'));
        }
        kelasJson(200, array('success' => true, 'message' => 'Materi siap dipresentasikan.'));
    }

    if ($action === 'ganti_slide') {
        if (!kelasCanPresent($conn, $room, $userId)) {
            kelasJson(403, array('success' => false, 'message' => 'Hanya dosen penyaji yang dapat mengganti slide.'));
        }
        $slide = filter_var($_POST['slide'] ?? null, FILTER_VALIDATE_INT);
        if ($slide === false || $slide < 1) {
            kelasJson(422, array('success' => false, 'message' => 'Nomor slide tidak valid.'));
        }
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE kelas_podium SET current_slide = LEAST(?, total_slides)
             WHERE ruang_key = ? AND presenter_user_id = ? AND is_presenting = 1"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'isi', $slide, $room, $userId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true));
    }

    if ($action === 'pdf_pages') {
        if (!kelasCanPresent($conn, $room, $userId)) {
            kelasJson(403, array('success' => false, 'message' => 'Hanya dosen penyaji yang dapat mengatur slide.'));
        }
        $total = filter_var($_POST['total'] ?? null, FILTER_VALIDATE_INT);
        if ($total === false || $total < 1 || $total > 1000) {
            kelasJson(422, array('success' => false, 'message' => 'Jumlah halaman PDF tidak valid.'));
        }
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE kelas_podium SET total_slides = ?, current_slide = LEAST(current_slide, ?)
             WHERE ruang_key = ? AND presenter_user_id = ? AND is_presenting = 1 AND materi_tipe = 'pdf'"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'iisi', $total, $total, $room, $userId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true));
    }

    if ($action === 'kamera_status') {
        if (!kelasCanPresent($conn, $room, $userId)) {
            kelasJson(403, array('success' => false, 'message' => 'Hanya dosen penyaji yang dapat mengatur kamera.'));
        }
        $active = isset($_POST['active']) && $_POST['active'] === '1' ? 1 : 0;
        $stmt = mysqli_prepare($conn, "UPDATE kelas_podium SET camera_active = ?, camera_updated_at = 0 WHERE ruang_key = ? AND presenter_user_id = ?");
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'isi', $active, $room, $userId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true, 'active' => (bool) $active));
    }

    if ($action === 'upload_kamera') {
        if (!kelasCanPresent($conn, $room, $userId)) {
            kelasJson(403, array('success' => false, 'message' => 'Hanya dosen penyaji yang dapat mengirim kamera.'));
        }
        if (empty($_FILES['frame']) || $_FILES['frame']['error'] !== UPLOAD_ERR_OK ||
            (int) $_FILES['frame']['size'] > 80 * 1024 || !is_uploaded_file($_FILES['frame']['tmp_name'])) {
            kelasJson(413, array('success' => false, 'message' => 'Frame kamera harus berupa JPEG maksimal 80 KB.'));
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if ($finfo->file($_FILES['frame']['tmp_name']) !== 'image/jpeg') {
            kelasJson(415, array('success' => false, 'message' => 'Frame kamera harus JPEG.'));
        }
        $destination = kelasMakeDirectory() . DIRECTORY_SEPARATOR . 'cam_' . $room . '.jpg';
        $temporary = $destination . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!move_uploaded_file($_FILES['frame']['tmp_name'], $temporary) || !rename($temporary, $destination)) {
            throw new RuntimeException('Frame kamera tidak dapat disimpan.');
        }
        $timestamp = (int) floor(microtime(true) * 1000);
        $stmt = mysqli_prepare($conn, "UPDATE kelas_podium SET camera_updated_at = ? WHERE ruang_key = ? AND presenter_user_id = ? AND is_presenting = 1");
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'isi', $timestamp, $room, $userId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        kelasJson(200, array('success' => true, 'timestamp' => $timestamp));
    }

    if ($action === 'tutup_ppt') {
        mysqli_begin_transaction($conn);
        $stmt = mysqli_prepare(
            $conn,
            "SELECT presenter_user_id, presenting_started_at, is_presenting
             FROM kelas_podium WHERE ruang_key = ? LIMIT 1 FOR UPDATE"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 's', $room);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $currentPresenterId, $startedAt, $isPresenting);
        $podiumFound = mysqli_stmt_fetch($stmt);
        mysqli_stmt_close($stmt);
        if (!$podiumFound || (int) $currentPresenterId !== $userId || (int) $isPresenting !== 1) {
            mysqli_rollback($conn);
            kelasJson(403, array(
                'success' => false,
                'message' => 'Hanya dosen yang menampilkan PPT ini yang dapat menutup presentasi.'
            ));
        }
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE sesi_kuis s
             JOIN posisi_pemain pp ON pp.sesi_id = s.id
             SET s.batas_waktu = DATE_ADD(s.batas_waktu, INTERVAL GREATEST(0, TIMESTAMPDIFF(SECOND, COALESCE(?, NOW()), NOW())) SECOND)
             WHERE s.status = 'berlangsung' AND s.batas_waktu IS NOT NULL
               AND pp.updated_at >= NOW() - INTERVAL 90 SECOND
               AND pp.pos_x BETWEEN ? AND ? AND pp.pos_y BETWEEN ? AND ?"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        $b = $roomBounds;
        mysqli_stmt_bind_param($stmt, 'siiii', $startedAt, $b[0], $b[2], $b[1], $b[3]);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE kelas_podium SET is_presenting = 0, camera_active = 0, camera_updated_at = 0,
                presenting_started_at = NULL WHERE ruang_key = ? AND presenter_user_id = ? AND is_presenting = 1"
        );
        if (!$stmt) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        mysqli_stmt_bind_param($stmt, 'si', $room, $userId);
        mysqli_stmt_execute($stmt);
        $closed = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($closed !== 1) {
            mysqli_rollback($conn);
            kelasJson(403, array(
                'success' => false,
                'message' => 'Hanya dosen yang menampilkan PPT ini yang dapat menutup presentasi.'
            ));
        }
        if (!mysqli_commit($conn)) {
            throw new mysqli_sql_exception(mysqli_error($conn));
        }
        kelasJson(200, array('success' => true));
    }

    kelasJson(404, array('success' => false, 'message' => 'Aksi podium tidak dikenal.'));
} catch (Throwable $exception) {
    error_log('Operasi podium kelas gagal: ' . $exception->getMessage());
    kelasJson(500, array('success' => false, 'message' => 'Permintaan podium belum dapat diproses.'));
}
