<?php

require_once __DIR__ . '/google-oauth-common.php';

function configurationMailerOtp()
{
    $configuration = array(
        'api_key' => googleAuthEnvironmentValue('BREVO_API_KEY'),
        'from_email' => googleAuthEnvironmentValue('MAIL_FROM_EMAIL'),
        'from_name' => googleAuthEnvironmentValue('MAIL_FROM_NAME')
    );

    if ($configuration['from_name'] === '') {
        $configuration['from_name'] = 'QuizGame Kampus';
    }

    if (
        $configuration['api_key'] === '' ||
        $configuration['from_email'] === '' ||
        !filter_var($configuration['from_email'], FILTER_VALIDATE_EMAIL)
    ) {
        return array(
            'success' => false,
            'message' => 'Layanan pengiriman kode verifikasi email belum dikonfigurasi di server.'
        );
    }

    return array('success' => true, 'configuration' => $configuration);
}

function kirimEmailOtpRegistrasi($email, $otp)
{
    $configurationResult = configurationMailerOtp();
    if (!$configurationResult['success']) {
        return $configurationResult;
    }

    if (!function_exists('curl_init')) {
        error_log('Pengiriman OTP gagal: ekstensi cURL PHP tidak aktif.');
        return array(
            'success' => false,
            'message' => 'Layanan email sedang tidak tersedia. Silakan coba lagi nanti.'
        );
    }

    $configuration = $configurationResult['configuration'];
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="id"><body style="margin:0;padding:24px;background:#f3f2fa;font-family:Arial,sans-serif;color:#20233a">'
        . '<div style="max-width:520px;margin:0 auto;padding:28px;background:#fff;border-radius:14px">'
        . '<h1 style="margin:0 0 12px;font-size:22px;color:#292344">Verifikasi email QuizGame</h1>'
        . '<p style="margin:0 0 18px;line-height:1.6">Gunakan kode berikut untuk menyelesaikan pendaftaran Anda:</p>'
        . '<div style="margin:0 0 18px;padding:16px;text-align:center;border-radius:10px;background:#f0edff;color:#4b3b93;font-size:36px;font-weight:700;letter-spacing:9px">'
        . $safeOtp . '</div>'
        . '<p style="margin:0 0 12px;line-height:1.6">Kode ini berlaku selama <strong>10 menit</strong>.</p>'
        . '<p style="margin:0;color:#626477;font-size:13px;line-height:1.6">Jangan bagikan kode ini kepada siapa pun. Jika Anda tidak merasa mendaftar, abaikan email ini.</p>'
        . '</div></body></html>';

    $payload = array(
        'sender' => array(
            'name' => $configuration['from_name'],
            'email' => $configuration['from_email']
        ),
        'to' => array(array('email' => $email)),
        'subject' => 'Kode verifikasi email QuizGame',
        'htmlContent' => $html,
        'textContent' => "Kode verifikasi QuizGame Anda: " . $otp . "\nKode berlaku 10 menit. Jangan bagikan kode ini kepada siapa pun."
    );

    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    if ($curl === false) {
        error_log('Pengiriman OTP gagal: permintaan cURL tidak dapat dimulai.');
        return array(
            'success' => false,
            'message' => 'Email verifikasi belum dapat dikirim. Silakan coba lagi nanti.'
        );
    }

    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => array(
            'Accept: application/json',
            'Content-Type: application/json',
            'api-key: ' . $configuration['api_key']
        ),
        CURLOPT_USERAGENT => 'QuizGameRegistration/1.0'
    ));

    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if ($response === false || $status < 200 || $status >= 300) {
        error_log('Pengiriman OTP Brevo gagal (HTTP ' . $status . '): ' . $error);
        return array(
            'success' => false,
            'message' => 'Email verifikasi belum dapat dikirim. Periksa alamat email atau coba lagi nanti.'
        );
    }

    return array('success' => true);
}
