<?php

/**
 * Service WhatsApp & Pengelolaan OTP Login
 * Mengirimkan kode verifikasi OTP ke nomor WhatsApp pengguna dari data no_hp tb_arsipuser.
 * Kode OTP berlaku selama 24 jam dan dapat digunakan berulang kali selama masa aktif tersebut
 * tanpa perlu bot mengirimkan kode baru setiap kali login.
 */
class WhatsAppService {

    /**
     * Normalisasi nomor telepon ke format internasional (628xxx)
     */
    public static function formatPhoneNumber(string $phone): string {
        $clean = preg_replace('/[^0-9]/', '', $phone);
        if (empty($clean)) {
            return '';
        }

        if (strpos($clean, '08') === 0) {
            $clean = '62' . substr($clean, 1);
        } elseif (strpos($clean, '8') === 0) {
            $clean = '62' . $clean;
        }

        return $clean;
    }

    /**
     * Masking nomor telepon: 2 angka utama dan 4 angka terakhir yang tidak tersensor (contoh: 08******6227)
     */
    public static function maskPhoneNumber(string $phone): string {
        $clean = preg_replace('/[^0-9]/', '', $phone);
        if (empty($clean)) {
            return '08******----';
        }

        // Normalisasi ke format 08xx
        if (strpos($clean, '62') === 0) {
            $clean = '0' . substr($clean, 2);
        } elseif (strpos($clean, '8') === 0) {
            $clean = '0' . $clean;
        }

        $len = strlen($clean);
        if ($len <= 6) {
            return substr($clean, 0, 2) . '****' . substr($clean, -2);
        }

        $first2 = substr($clean, 0, 2); // 2 angka utama (08)
        $last4  = substr($clean, -4);    // 4 angka terakhir
        $maskCount = max(4, $len - 6);
        $maskedMiddle = str_repeat('*', $maskCount);

        return $first2 . $maskedMiddle . $last4;
    }

    /**
     * Generate 6-digit random numeric OTP
     */
    public static function generateOtp(): string {
        return (string) random_int(100000, 999999);
    }

    /**
     * Ambil OTP aktif pengguna yang masih berlaku (dalam kurun waktu 24 jam)
     */
    public static function getActiveOtp(\DB\SQL $db, int $userId): ?array {
        $rows = $db->exec(
            "SELECT *, TIMESTAMPDIFF(SECOND, NOW(), expired_at) AS remaining_secs 
             FROM opti_login_otp 
             WHERE user_id = ? AND expired_at >= NOW() 
             ORDER BY id DESC LIMIT 1",
            array(1 => $userId)
        );
        return !empty($rows) ? $rows[0] : null;
    }

    /**
     * Mengambil OTP harian yang masih aktif atau mengirimkan OTP baru jika belum ada/kedaluwarsa.
     * Jika sudah ada kode OTP dalam 24 jam, sistem menggunakan kode tersebut tanpa mengirim ulang ke WhatsApp.
     */
    public static function getOrCreateDailyOtp(\DB\SQL $db, int $userId, string $namaUser, string $phone, bool $forceNew = false): array {
        $formattedPhone = self::formatPhoneNumber($phone);
        $maskedPhone = self::maskPhoneNumber($phone);

        if (empty($formattedPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp / HP tidak terdaftar pada profil akun arsip user.'
            ];
        }

        // Cek apakah ada OTP aktif yang masih berlaku jika tidak dipaksa buat baru
        if (!$forceNew) {
            $activeOtp = self::getActiveOtp($db, $userId);
            if (!empty($activeOtp)) {
                $remSecs = max(1, (int)$activeOtp['remaining_secs']);
                $expTime = strtotime($activeOtp['expired_at']);
                return [
                    'success'           => true,
                    'phone'             => $formattedPhone,
                    'masked_phone'      => $maskedPhone,
                    'otp'               => $activeOtp['otp_code'],
                    'is_new'            => false,
                    'expires_at'        => $expTime,
                    'remaining_seconds' => $remSecs,
                    'message'           => "Kode OTP Anda masih aktif selama 24 jam. Silakan periksa pesan WhatsApp yang telah diterima ({$maskedPhone})."
                ];
            }
        }

        // Generate OTP baru yang berlaku 24 jam
        $otp = self::generateOtp();
        $sendResult = self::sendOtp($db, $userId, $namaUser, $formattedPhone, $otp);

        $sendResult['is_new']            = true;
        $sendResult['expires_at']        = time() + 86400;
        $sendResult['remaining_seconds'] = 86400;
        return $sendResult;
    }

    /**
     * Mengirim kode OTP baru ke WhatsApp pengguna dan mencatat log (masa berlaku 24 jam)
     */
    public static function sendOtp(\DB\SQL $db, int $userId, string $namaUser, string $phone, string $otp): array {
        $formattedPhone = self::formatPhoneNumber($phone);
        $maskedPhone = self::maskPhoneNumber($phone);

        if (empty($formattedPhone)) {
            return [
                'success' => false,
                'message' => 'Nomor WhatsApp / HP tidak terdaftar pada profil akun arsip user.'
            ];
        }

        // Nonaktifkan OTP lama untuk user ini
        try {
            $db->exec(
                "UPDATE opti_login_otp SET expired_at = NOW(), is_used = 1 WHERE user_id = ? AND expired_at >= NOW()",
                array(1 => $userId)
            );

            // Simpan OTP baru dengan masa berlaku 1 hari (24 jam)
            $db->exec(
                "INSERT INTO opti_login_otp (user_id, no_hp, otp_code, expired_at, is_used, delivery_status, created_at)
                 VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 0, 'sent', NOW())",
                array(
                    1 => $userId,
                    2 => $formattedPhone,
                    3 => $otp
                )
            );
        } catch (\Exception $e) {
            // Abaikan error tabel jika terjadi kendala minor
        }

        // Format template pesan WhatsApp OTP: Clean & Simple (tanpa emoji)
        $message = "*SILOPTI - BBSPJIS*\n\n"
                 . "Yth. {$namaUser},\n\n"
                 . "Kode verifikasi (OTP) Anda adalah: *{$otp}*\n\n"
                 . "Catatan:\n"
                 . "- Kode ini berlaku selama 24 jam.\n"
                 . "- Bersifat rahasia, mohon tidak membagikan kode ini kepada siapapun.\n"
                 . "- Abaikan pesan ini jika Anda tidak merasa melakukan permintaan login.\n\n"
                 . "Terima kasih.";

        // Kirim via gateway resmi WANotif menggunakan fungsi SentWANotif
        $waResult = self::SentWANotif($formattedPhone, $message);
        $deliverySuccess = $waResult['success'];
        $deliveryResponse = "HTTP {$waResult['http_code']}: " . substr((string)$waResult['response'], 0, 255);

        // Update log status pengiriman ke database
        try {
            $db->exec(
                "UPDATE opti_login_otp SET delivery_status = ?, delivery_response = ? WHERE user_id = ? AND otp_code = ? ORDER BY id DESC LIMIT 1",
                array(
                    1 => $deliverySuccess ? 'delivered' : 'failed',
                    2 => $deliveryResponse,
                    3 => $userId,
                    4 => $otp
                )
            );
        } catch (\Exception $e) {}

        return [
            'success'      => true,
            'phone'        => $formattedPhone,
            'masked_phone' => $maskedPhone,
            'otp'          => $otp,
            'message'      => "Kode OTP verifikasi 24 jam telah dikirimkan ke WhatsApp ({$maskedPhone})."
        ];
    }

    /**
     * Kirim notifikasi WhatsApp via gateway terkonfigurasi:
     * - 'gowa'    : go-whatsapp-web-multidevice (lokal / uji coba)
     * - 'wanotif' : gateway resmi WANotif (api.wanotif.id, default)
     */
    public static function SentWANotif(string $noHP, string $pesanWA, ?string $apikey = null, ?string $url = null): array {
        $f3 = class_exists('\Base') ? \Base::instance() : null;

        // Pengaman Uji Coba: jika wa_test_redirect_phone diisi di config.ini,
        // PAKSA semua pengiriman WA hanya ke nomor tersebut (tidak pernah ke nomor lain).
        $redirectRaw = trim((string)($f3 ? $f3->get('wa_test_redirect_phone') : ''));
        if ($redirectRaw !== '') {
            $redirectPhone = self::normalizePhone($redirectRaw) ?: preg_replace('/[^0-9]/', '', $redirectRaw);
            if ($redirectPhone !== '') {
                $noHP = $redirectPhone;
            }
        }

        $provider = strtolower(trim((string)($f3 ? $f3->get('wa_provider') : 'wanotif')));

        if ($provider === 'gowa') {
            return self::sendViaGowa($noHP, $pesanWA, $url);
        }

        $apikey = $apikey ?: ($f3 ? $f3->get('wa_api_key') : null) ?: '0nCcu32vvhazLEMjKIAasaLSeLMJ3tDZ';
        $url    = $url ?: ($f3 ? $f3->get('wa_gateway_url') : null) ?: 'https://api.wanotif.id/v1/send';

        $phone = preg_replace('/[^0-9]/', '', $noHP);
        $message = $pesanWA;

        $postData = http_build_query([
            'Apikey'  => $apikey,
            'Phone'   => $phone,
            'Message' => $message,
        ], '', '&', PHP_QUERY_RFC3986);

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_HEADER, 0);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($curl, CURLOPT_HTTPHEADER, [
            'Content-Type: application/x-www-form-urlencoded; charset=UTF-8'
        ]);

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        $isSuccess = ($httpCode >= 200 && $httpCode < 300) && empty($curlError);

        return [
            'success'   => $isSuccess,
            'http_code' => $httpCode,
            'response'  => $response ?: $curlError,
            'phone'     => $phone
        ];
    }

    /**
     * Kirim pesan teks via go-whatsapp-web-multidevice (GOWA) REST API
     * Endpoint default: POST http://localhost:3000/send/message
     */
    protected static function sendViaGowa(string $noHP, string $pesanWA, ?string $url = null): array {
        $f3 = class_exists('\Base') ? \Base::instance() : null;
        $endpoint = trim((string)($url ?: ($f3 ? $f3->get('wa_gowa_url') : '') ?: 'http://localhost:3000/send/message'));
        $user     = trim((string)($f3 ? $f3->get('wa_gowa_user') : ''));
        $pass     = trim((string)($f3 ? $f3->get('wa_gowa_pass') : ''));
        $deviceId = trim((string)($f3 ? $f3->get('wa_gowa_device_id') : ''));

        $phone = self::normalizePhone($noHP);
        if ($phone === '') {
            $phone = preg_replace('/[^0-9]/', '', $noHP);
        }

        $payload = json_encode([
            'phone'   => $phone,
            'message' => $pesanWA,
        ], JSON_UNESCAPED_UNICODE);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($deviceId !== '') {
            $headers[] = 'X-Device-Id: ' . $deviceId;
        }

        $isLocal = (stripos($endpoint, 'http://localhost') === 0 || stripos($endpoint, 'http://127.0.0.1') === 0);

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $endpoint);
        curl_setopt($curl, CURLOPT_HEADER, 0);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, $isLocal ? 0 : 2);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, !$isLocal);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $isLocal ? 3 : 10);
        curl_setopt($curl, CURLOPT_TIMEOUT, $isLocal ? 8 : 30);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        if ($user !== '' || $pass !== '') {
            curl_setopt($curl, CURLOPT_USERPWD, $user . ':' . $pass);
        }

        $response  = curl_exec($curl);
        $httpCode  = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        $isSuccess = ($httpCode >= 200 && $httpCode < 300) && empty($curlError);

        return [
            'success'   => $isSuccess,
            'http_code' => $httpCode,
            'response'  => $response ?: $curlError,
            'phone'     => $phone
        ];
    }

    /**
     * Verifikasi kode OTP (berlaku 24 jam dan dapat dipakai berulang kali tanpa di-expire-kan seketika)
     */
    public static function verifyOtp(\DB\SQL $db, int $userId, string $inputOtp): array {
        $inputOtp = trim($inputOtp);
        if (empty($inputOtp)) {
            return ['valid' => false, 'message' => 'Kode OTP wajib diisi.'];
        }

        $rows = $db->exec(
            "SELECT * FROM opti_login_otp 
             WHERE user_id = ? AND otp_code = ? AND expired_at >= NOW() 
             ORDER BY id DESC LIMIT 1",
            array(1 => $userId, 2 => $inputOtp)
        );

        if (empty($rows)) {
            return ['valid' => false, 'message' => 'Kode OTP salah atau sudah kedaluwarsa.'];
        }

        return ['valid' => true, 'message' => 'Verifikasi OTP berhasil.'];
    }

    /**
     * Pastikan tabel antrean notifikasi WhatsApp (opti_wa_queue) tersedia.
     */
    public static function ensureWaQueueTable(\DB\SQL $db): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS `opti_wa_queue` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id` INT NULL,
                `notif_id` INT NULL,
                `target_user_id` INT NULL,
                `target_nama` VARCHAR(150) NULL,
                `no_hp` VARCHAR(32) NOT NULL,
                `pesan` TEXT NOT NULL,
                `dedupe_key` VARCHAR(160) NULL,
                `status` ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `last_error` VARCHAR(255) NULL,
                `scheduled_at` DATETIME NOT NULL,
                `sent_at` DATETIME NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_wa_queue_status_sched` (`status`, `scheduled_at`),
                KEY `idx_wa_queue_dedupe` (`dedupe_key`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) {}
    }

    /**
     * Cek apakah fitur notifikasi WA aktif di konfigurasi (default: nonaktif sampai siap diaktifkan).
     */
    public static function isWaNotifEnabled(\DB\SQL $db): bool {
        try {
            $rows = $db->exec("SELECT config_value FROM opti_config WHERE config_key = 'wa_notif_enabled' LIMIT 1");
            if (!empty($rows) && in_array(strtolower(trim((string)$rows[0]['config_value'])), ['1', 'true', 'on', 'aktif'], true)) {
                return true;
            }
        } catch (\Throwable $e) {}
        return false;
    }

    /**
     * Normalisasi nomor HP ke format 628xxx (kosong jika tidak valid).
     */
    public static function normalizePhone(string $rawPhone): string {
        $digits = preg_replace('/[^0-9]/', '', $rawPhone);
        if ($digits === '' || strlen($digits) < 9) {
            return '';
        }
        if (strpos($digits, '0') === 0) {
            $digits = '62' . substr($digits, 1);
        } elseif (strpos($digits, '8') === 0) {
            $digits = '62' . $digits;
        }
        return (strlen($digits) >= 10 && strlen($digits) <= 15) ? $digits : '';
    }

    /**
     * Ambil nama asli penerima dari tb_arsipuser (tanpa menampilkan nama role).
     */
    public static function resolveRecipientName(\DB\SQL $db, int $targetUserId = 0, string $targetRole = '', string $targetLayanan = ''): string {
        try {
            if ($targetUserId > 0) {
                $rows = $db->exec(
                    "SELECT nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1",
                    [1 => $targetUserId]
                );
                if (!empty($rows[0]['nama_user'])) {
                    return trim((string)$rows[0]['nama_user']);
                }
            }

            $role = strtolower(trim($targetRole));
            $layanan = strtolower(trim($targetLayanan));
            if ($role === '' || $role === 'all') {
                return '';
            }

            $roleRows = self::resolveRoleRecipients($db, $role, $layanan, false, 1);
            if (!empty($roleRows[0]['nama_user'])) {
                return trim((string)$roleRows[0]['nama_user']);
            }
        } catch (\Throwable $e) {}
        return '';
    }

    /**
     * Resolusi daftar penerima berdasarkan role + layanan dengan membaca:
     * 1) opti_user_map (mapping resmi SILOPTI),
     * 2) tb_arsipuser.id_struktural_tim / id_struktural,
     * 3) tb_arsipuser.si_opti (fallback legacy).
     * Khusus Mitra selalu diarahkan hanya ke ketua_tim_mitra.
     */
    public static function resolveRoleRecipients(\DB\SQL $db, string $targetRole, string $targetLayanan = 'semua', bool $requirePhone = false, int $limit = 2, int $excludeUserId = 0): array {
        $role = strtolower(trim($targetRole));
        $layanan = strtolower(trim($targetLayanan));
        if ($role === '' || in_array($role, ['all', 'superadmin'], true)) {
            return [];
        }

        // Normalisasi alias role (Mitra selalu hanya ketua_tim_mitra)
        $mapRoles = [$role];
        $siTokens = [$role];
        $strukturalTimIds = [];
        $strukturalIds = [];

        if (in_array($role, ['ketua_tim_mitra', 'tim_mitra_industri', 'admin_order', 'tim_mitra', 'mitra'], true)) {
            $mapRoles = ['ketua_tim_mitra'];
            $siTokens = ['ketua_tim_mitra'];
            $strukturalTimIds = [240];
        } elseif (in_array($role, ['keuangan', 'ketua_tim_keuangan'], true)) {
            $mapRoles = ['ketua_tim_keuangan', 'keuangan'];
            $siTokens = ['ketua_tim_keuangan', 'keuangan'];
            $strukturalTimIds = [30];
        } elseif (in_array($role, ['humas', 'admin_kontrak'], true)) {
            $mapRoles = ['humas', 'admin_kontrak'];
            $siTokens = ['humas', 'admin_kontrak'];
        } elseif (in_array($role, ['ppk', 'ppk_blu'], true)) {
            $mapRoles = ['ppk'];
            $siTokens = ['ppk'];
            $strukturalTimIds = [31];
        } elseif ($role === 'kepala_balai') {
            $mapRoles = ['kepala_balai'];
            $siTokens = ['kepala_balai'];
            $strukturalIds = [3];
        } elseif ($role === 'ketua_tim' && in_array($layanan, ['selulosa', 'lingkungan', 'pengujian', 'kalibrasi', 'sertifikasi', 'pendampingan', 'inspeksi', 'profisiensi'], true)) {
            $siTokens = ['ketua_tim_' . $layanan];
            $mapRoles = ['ketua_tim'];
            if ($layanan === 'lingkungan') {
                $mapRoles[] = 'kepala_lab_lingkungan';
            }
        }

        $phoneSql = $requirePhone ? " AND u.no_hp IS NOT NULL AND u.no_hp != '' " : "";
        $exclSql = $excludeUserId > 0 ? " AND u.id_user != " . (int)$excludeUserId . " " : "";
        $found = [];
        $seenIds = [];

        $addRows = function ($rows) use (&$found, &$seenIds, $limit) {
            foreach ((array)$rows as $r) {
                $uid = (int)($r['id_user'] ?? 0);
                if ($uid <= 0 || isset($seenIds[$uid])) continue;
                $seenIds[$uid] = true;
                $found[] = $r;
                if (count($found) >= $limit) return true;
            }
            return false;
        };

        // 1. Cek opti_user_map (sumber paling akurat)
        try {
            $ph = implode(',', array_fill(0, count($mapRoles), '?'));
            $params = [];
            $idx = 1;
            foreach ($mapRoles as $mr) { $params[$idx++] = $mr; }
            $laySql = '';
            if ($role === 'ketua_tim' && $layanan !== '' && $layanan !== 'semua') {
                $laySql = " AND LOWER(COALESCE(m.jenis_layanan_opti, '')) = ? ";
                $params[$idx++] = $layanan;
            }
            $rowsMap = $db->exec(
                "SELECT u.id_user, u.nama_user, u.no_hp
                 FROM opti_user_map m
                 JOIN tb_arsipuser u ON u.id_user = m.id_user
                 WHERE LOWER(m.role) IN ({$ph}) AND COALESCE(u.status, 1) = 1{$laySql}{$phoneSql}{$exclSql}
                 ORDER BY u.id_user ASC LIMIT {$limit}",
                $params
            );
            if ($addRows($rowsMap)) return $found;
        } catch (\Throwable $e) {}

        // 2. Cek id_struktural_tim / id_struktural pada tb_arsipuser
        if (!empty($strukturalTimIds)) {
            try {
                $inStr = implode(',', array_map('intval', $strukturalTimIds));
                $rowsSt = $db->exec(
                    "SELECT u.id_user, u.nama_user, u.no_hp
                     FROM tb_arsipuser u
                     WHERE u.id_struktural_tim IN ({$inStr}){$phoneSql}{$exclSql}
                     ORDER BY u.id_user ASC LIMIT {$limit}"
                );
                if ($addRows($rowsSt)) return $found;
            } catch (\Throwable $e) {}
        }
        if (!empty($strukturalIds)) {
            try {
                $inStr = implode(',', array_map('intval', $strukturalIds));
                $rowsSt2 = $db->exec(
                    "SELECT u.id_user, u.nama_user, u.no_hp
                     FROM tb_arsipuser u
                     WHERE u.id_struktural IN ({$inStr}){$phoneSql}{$exclSql}
                     ORDER BY u.id_user ASC LIMIT {$limit}"
                );
                if ($addRows($rowsSt2)) return $found;
            } catch (\Throwable $e) {}
        }

        // 3. Fallback: tb_arsipuser.si_opti
        try {
            $conds = [];
            $params = [];
            $idx = 1;
            foreach ($siTokens as $tk) {
                $conds[] = "FIND_IN_SET(?, REPLACE(REPLACE(COALESCE(u.si_opti, ''), ', ', ','), ' ,', ',')) > 0";
                $params[$idx++] = $tk;
            }
            if (!empty($conds)) {
                $rowsSi = $db->exec(
                    "SELECT u.id_user, u.nama_user, u.no_hp
                     FROM tb_arsipuser u
                     WHERE (" . implode(' OR ', $conds) . "){$phoneSql}{$exclSql}
                     ORDER BY u.id_user ASC LIMIT {$limit}",
                    $params
                );
                $addRows($rowsSi);
            }
        } catch (\Throwable $e) {}

        return $found;
    }

    /**
     * Ambil nama asli pengirim/pelaku aksi agar penerima WA tahu siapa yang mengirim/menunjuk.
     */
    public static function resolveActorName(\DB\SQL $db, ?int $createdBy = null, string $fallbackName = ''): string {
        $fallback = trim($fallbackName);
        if (!empty($createdBy) && (int)$createdBy > 0) {
            try {
                $rows = $db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1", [1 => (int)$createdBy]);
                if (!empty($rows[0]['nama_user'])) {
                    return trim((string)$rows[0]['nama_user']);
                }
            } catch (\Throwable $e) {}
        }
        if ($fallback !== '' && !in_array(strtolower($fallback), ['sistem', 'sistem opti', 'petugas'], true)) {
            return $fallback;
        }
        return '';
    }

    /**
     * Ambil ringkasan label order + nama klien untuk konteks pesan WA (misal: REQ-202610-0006 (PT Safilindo Permata)).
     */
    public static function resolveOrderRef(\DB\SQL $db, ?int $orderId = null): string {
        if (empty($orderId) || (int)$orderId <= 0) {
            return '';
        }
        try {
            $rows = $db->exec(
                "SELECT o.nomor_order, o.nomor_permintaan, c.pt_cv, c.nmcustomer
                 FROM order_layanan o
                 LEFT JOIN tb_customer c ON c.id_customer = o.id_customer
                 WHERE o.id = ? LIMIT 1",
                [1 => (int)$orderId]
            );
            if (!empty($rows[0])) {
                $r = $rows[0];
                $no = !empty($r['nomor_order']) ? ('#' . trim((string)$r['nomor_order'])) : trim((string)($r['nomor_permintaan'] ?? ('#' . $orderId)));
                $pt = '';
                if (!empty($r['nmcustomer'])) {
                    $pt = class_exists('Customer')
                        ? \Customer::formatNamaPerusahaan((string)($r['pt_cv'] ?? ''), (string)$r['nmcustomer'])
                        : trim((string)($r['pt_cv'] ?? '') . ' ' . (string)$r['nmcustomer']);
                }
                return $pt !== '' ? "{$no} ({$pt})" : $no;
            }
        } catch (\Throwable $e) {}
        return '';
    }

    /**
     * Bangun pesan WA yang jelas konteksnya (siapa pengirim/penunjuk, tugas penerima, order, dan tindakan).
     */
    public static function buildSimpleWaMessage(array $data, string $recipientName = ''): string {
        if (!empty($data['wa_pesan'])) {
            return trim((string)$data['wa_pesan']);
        }

        $nama     = trim($recipientName);
        $sapaan   = $nama !== '' ? "Halo *{$nama}*," : "Halo,";
        $judul    = trim((string)($data['judul'] ?? 'Info SILOPTI'));
        $pesan    = trim(preg_replace('/\s+/', ' ', strip_tags((string)($data['pesan'] ?? ''))));
        $pengirim = trim((string)($data['created_by_name'] ?? ''));
        $orderRef = trim((string)($data['order_ref'] ?? ''));
        $tindakan = trim((string)($data['tindakan'] ?? ''));

        $olehStr  = $pengirim !== '' ? " oleh *{$pengirim}*" : '';
        $dariStr  = $pengirim !== '' ? "*{$pengirim}*" : 'Tim SILOPTI';
        $ordTxt   = $orderRef !== '' ? "*{$orderRef}*" : 'order ini';

        // Ekstrak detail tambahan dari pesan asli jika ada (misal catatan revisi / alasan / target)
        $catatanTambahan = '';
        if (preg_match('/perlu direvisi\s*[:\(]\s*([^\)]+)\)?/i', $pesan, $mCat)) {
            $catatanTambahan = trim($mCat[1], " .)");
        } elseif (preg_match('/tidak layak\s*\(([^\)]+)\)/i', $pesan, $mAls)) {
            $catatanTambahan = trim($mAls[1], " .)");
        }
        $targetSpm = '';
        if (preg_match('/Target(?:\s+selesai)?:\s*([^\)]+)\)/i', $pesan, $mTgt)) {
            $targetSpm = trim($mTgt[1]);
        }

        // Susun kalimat pembuka (konteks) + tindakan yang jelas & natural untuk semua tahap
        $jLow    = strtolower($judul);
        $konteks = '';

        if (strpos($jLow, 'tugas susun proposal') !== false) {
            if (strpos($jLow, 'cadangan') !== false || strpos($jLow, 'wakil pic') !== false || strpos($jLow, 'sekretaris') !== false) {
                $konteks  = "Anda ditunjuk{$olehStr} sebagai Wakil PIC / Sekretaris penyusun proposal teknis untuk order {$ordTxt}.";
                $tindakan = $tindakan ?: 'Anda dapat memantau dan membantu penyusunan proposal bila diperlukan.';
            } else {
                $konteks  = "Anda ditunjuk{$olehStr} sebagai penyusun proposal teknis untuk order {$ordTxt}.";
                $tindakan = $tindakan ?: 'Silakan mulai menyusun dan mengajukan proposal teknis untuk order ini.';
            }
        } elseif (strpos($jLow, 'tugas kalkulasi tarif') !== false) {
            if (strpos($jLow, 'cadangan') !== false || strpos($jLow, 'wakil pic') !== false || strpos($jLow, 'sekretaris') !== false) {
                $konteks  = "Anda ditunjuk{$olehStr} sebagai Wakil PIC / Sekretaris penyusun kalkulasi tarif & parameter untuk order {$ordTxt}.";
                $tindakan = $tindakan ?: 'Anda dapat memantau dan membantu penyusunan tarif bila diperlukan.';
            } else {
                $konteks  = "Anda ditunjuk{$olehStr} sebagai penyusun kalkulasi tarif & parameter untuk order {$ordTxt}.";
                $tindakan = $tindakan ?: 'Silakan mulai menyusun dan mengajukan kalkulasi tarif serta parameter ujinya.';
            }
        } elseif (strpos($jLow, 'kaji kelayakan') !== false) {
            $konteks  = "{$dariStr} baru saja meneruskan permohonan layanan untuk order {$ordTxt} ke divisi Anda.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk meninjau kelayakan permohonan ini dan menunjuk PIC yang akan mengerjakannya.';
        } elseif (strpos($jLow, 'review proposal') !== false) {
            $konteks  = "{$dariStr} telah mengajukan proposal teknis untuk order {$ordTxt} dan membutuhkan persetujuan Anda.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memeriksa dokumen ini, lalu setujui atau berikan catatan revisi jika diperlukan.';
        } elseif (strpos($jLow, 'review tarif') !== false) {
            $konteks  = "{$dariStr} telah mengajukan kalkulasi tarif & parameter untuk order {$ordTxt} dan membutuhkan persetujuan Anda.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memeriksa rincian biaya & parameter ini, lalu setujui atau berikan catatan revisi.';
        } elseif (strpos($jLow, 'revisi po masuk') !== false) {
            $konteks  = "{$dariStr} telah mengirimkan hasil revisi PO untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memeriksa kembali hasil revisi PO ini.';
        } elseif (strpos($jLow, 'revisi') !== false) {
            $ketCat   = $catatanTambahan !== '' ? " dengan catatan: \"{$catatanTambahan}\"" : '';
            $konteks  = "{$dariStr} meminta revisi untuk order {$ordTxt}{$ketCat}.";
            $tindakan = $tindakan ?: 'Mohon perbaiki sesuai catatan yang diberikan, lalu ajukan kembali.';
        } elseif (strpos($jLow, 'siap buat penawaran') !== false) {
            $konteks  = "Proposal/tarif untuk order {$ordTxt} telah disetujui{$olehStr}.";
            $tindakan = $tindakan ?: 'Silakan susun dan kirimkan surat penawaran ke klien.';
        } elseif (strpos($jLow, 'tagihan baru') !== false) {
            $konteks  = "{$dariStr} menginformasikan bahwa penawaran untuk order {$ordTxt} sudah DEAL.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memproses penagihan dan mengonfirmasi pembayaran setelah diterima.';
        } elseif (strpos($jLow, 'penawaran deal') !== false) {
            $konteks  = "Penawaran untuk order {$ordTxt} telah DEAL{$olehStr} dan masuk tahap Kontrak PKS & Pembayaran.";
            $tindakan = $tindakan ?: 'Anda dapat memantau progres kontrak dan pembayaran pada halaman detail order.';
        } elseif (strpos($jLow, 'pks baru siap dibuat') !== false || strpos($jLow, 'pks siap dibuat') !== false) {
            $konteks  = "Penawaran untuk order {$ordTxt} sudah DEAL{$olehStr} dan siap dibuatkan dokumen Kontrak PKS.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk menyiapkan dokumen Kontrak PKS bagi klien.';
        } elseif (strpos($jLow, 'pembayaran order lunas') !== false) {
            $tglBayarTxt = preg_match('/pada tanggal\s+([0-9\/\-]+)/i', $pesan, $mTglPay) ? (' pada tanggal ' . trim($mTglPay[1])) : '';
            $konteks  = "{$dariStr} telah mengonfirmasi bahwa pembayaran untuk order {$ordTxt} sudah LUNAS{$tglBayarTxt}.";
            $tindakan = $tindakan ?: 'Progres pembayaran dapat dipantau pada halaman detail order.';
        } elseif (strpos($jLow, 'pembayaran termin') !== false && strpos($jLow, 'tercatat') !== false) {
            $tglBayarTxt = preg_match('/pada tanggal\s+([0-9\/\-]+)/i', $pesan, $mTglPay) ? (' pada tanggal ' . trim($mTglPay[1])) : '';
            $konteks  = "{$dariStr} telah mencatat pembayaran termin untuk order {$ordTxt}{$tglBayarTxt}.";
            $tindakan = $tindakan ?: 'Rincian pembayaran dapat dipantau pada halaman detail order.';
        } elseif (strpos($jLow, 'skb order terkonfirmasi') !== false) {
            $konteks  = "Surat Kesanggupan Bayar (SKB) untuk order {$ordTxt} telah terkonfirmasi{$olehStr} dan diteruskan ke Ketua Tim OPTI.";
            $tindakan = $tindakan ?: 'Progres tindak lanjut dapat dipantau pada halaman detail order.';
        } elseif (strpos($jLow, 'ditunjuk ketua pelaksana') !== false && strpos($jLow, 'spm') !== false) {
            $konteks  = "Anda ditunjuk{$olehStr} sebagai Ketua Pelaksana untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Mohon aktifkan titik awal SPM (Tahap 8) terlebih dahulu sebelum mulai menyusun PO Kegiatan.';
        } elseif (strpos($jLow, 'pembayaran lunas') !== false || strpos($jLow, 'pembayaran termin') !== false || strpos($jLow, 'tunjuk ketua pelaksana') !== false || strpos($jLow, 'order siap tahap spm') !== false) {
            $konteks  = "{$dariStr} telah mengonfirmasi pembayaran untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk menunjuk Ketua Pelaksana terlebih dahulu, lalu aktifkan titik awal SPM (Tahap 8).';
        } elseif (strpos($jLow, 'data sampel tercatat') !== false) {
            $konteks  = "{$dariStr} telah mencatat data sampel untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memverifikasi data sampel dan mengaktifkan titik awal SPM (Tahap 8).';
        } elseif (strpos($jLow, 'pembayaran & sampel siap') !== false) {
            $konteks  = "Pembayaran dan data sampel untuk order {$ordTxt} sudah siap, namun masih menunggu dokumen PKS selesai.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk segera menyelesaikan dokumen PKS agar SPM dapat diaktifkan.';
        } elseif (strpos($jLow, 'tugas susun po') !== false) {
            $konteks  = "Anda ditunjuk{$olehStr} sebagai Ketua Pelaksana untuk order {$ordTxt} dan SPM sudah aktif.";
            $tindakan = $tindakan ?: 'Silakan mulai menyusun dan mengajukan PO Kegiatan.';
        } elseif (strpos($jLow, 'po lingkungan siap') !== false) {
            $ketTgt   = $targetSpm !== '' ? " (target selesai: {$targetSpm})" : '';
            $konteks  = "{$dariStr} telah mengaktifkan SPM untuk order {$ordTxt}{$ketTgt}.";
            $tindakan = $tindakan ?: 'Silakan lanjutkan proses penyusunan atau verifikasi PO Lingkungan.';
        } elseif (strpos($jLow, 'spm order aktif') !== false) {
            $ketTgt   = $targetSpm !== '' ? " dengan target selesai {$targetSpm}" : '';
            $konteks  = "SPM untuk order {$ordTxt} telah resmi diaktifkan{$olehStr}{$ketTgt}.";
            $tindakan = $tindakan ?: 'Pelaksanaan layanan telah dimulai dan dapat dipantau pada halaman detail order.';
        } elseif (strpos($jLow, 'spm aktif') !== false) {
            $ketTgt   = $targetSpm !== '' ? " dengan target selesai {$targetSpm}" : '';
            $konteks  = "{$dariStr} telah mengaktifkan titik awal SPM untuk order {$ordTxt}{$ketTgt}.";
            $tindakan = $tindakan ?: ((strpos($jLow, 'susun po') !== false)
                ? 'Silakan mulai menyusun dan mengajukan PO Kegiatan.'
                : 'Anda sudah dapat memantau penyusunan PO oleh Ketua Pelaksana.');
        } elseif (strpos($jLow, 'po baru menunggu review') !== false) {
            $konteks  = "{$dariStr} telah mengirimkan PO Kegiatan baru untuk order {$ordTxt} dan menunggu review Anda.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memeriksa dan menyetujui dokumen PO tersebut.';
        } elseif (strpos($jLow, 'po menunggu verifikasi') !== false || strpos($jLow, 'verifikasi po') !== false) {
            $konteks  = "{$dariStr} meneruskan dokumen PO untuk order {$ordTxt} agar dapat Anda verifikasi.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memeriksa dan memverifikasi dokumen PO ini.';
        } elseif (strpos($jLow, 'po diverifikasi ppk') !== false) {
            $konteks  = "PO Kegiatan untuk order {$ordTxt} telah diverifikasi PPK BLU{$olehStr} dan resmi Aktif.";
            $tindakan = $tindakan ?: 'Pelaksanaan kegiatan dapat berjalan dan Tahap 10 (Laporan Akhir) kini terbuka.';
        } elseif (strpos($jLow, 'po disetujui') !== false) {
            $konteks  = "PO Kegiatan untuk order {$ordTxt} telah disetujui{$olehStr} dan diteruskan untuk verifikasi Tim Mitra.";
            $tindakan = $tindakan ?: 'Anda dapat memantau progres verifikasi PO pada halaman daftar PO.';
        } elseif (strpos($jLow, 'po dibuka kembali') !== false) {
            $konteks  = "PO Kegiatan untuk order {$ordTxt} dibuka kembali{$olehStr} agar dapat diperbarui.";
            $tindakan = $tindakan ?: 'Silakan periksa dan perbarui dokumen PO sesuai kebutuhan.';
        } elseif (strpos($jLow, 'po bertanda tangan') !== false) {
            $konteks  = "Dokumen PO bertanda tangan untuk order {$ordTxt} telah diunggah{$olehStr} dan resmi aktif.";
            $tindakan = $tindakan ?: 'Pelaksanaan kegiatan dapat berjalan dan tahap Laporan Akhir kini terbuka.';
        } elseif (strpos($jLow, 'po aktif') !== false) {
            $konteks  = "PO untuk order {$ordTxt} telah resmi aktif{$olehStr}.";
            $tindakan = $tindakan ?: 'Pengujian sudah bisa dimulai sesuai jadwal dan rincian pada PO.';
        } elseif (strpos($jLow, 'order ditolak') !== false) {
            $ketAls   = $catatanTambahan !== '' ? " ({$catatanTambahan})" : '';
            $konteks  = "{$dariStr} menyatakan permohonan order {$ordTxt} tidak dapat dilaksanakan{$ketAls}.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk menyampaikan informasi penolakan ini kepada klien.';
        } elseif (strpos($jLow, 'surat masuk baru') !== false) {
            $pesanRingkas = trim((string)preg_replace('/\s*Silakan\s+tinjau\s*&\s*klaim\.?/i', '', $pesan));
            $konteks  = "{$dariStr} baru saja mencatat surat masuk baru: {$pesanRingkas}";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk meninjau dan mengklaim surat masuk ini.';
        } elseif (strpos($jLow, 'buat kontrak pks') !== false) {
            $konteks  = "{$dariStr} meneruskan order {$ordTxt} untuk pembuatan dokumen kontrak PKS.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk menyiapkan dokumen kontrak PKS bagi klien.';
        } elseif (strpos($jLow, 'upload pks') !== false) {
            $konteks  = "{$dariStr} telah menyiapkan dokumen PKS untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memintakan tanda tangan klien pada PKS, lalu unggah kembali.';
        } elseif (strpos($jLow, 'pks bertanda tangan') !== false) {
            $konteks  = "{$dariStr} telah mengunggah PKS bertanda tangan klien untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Dokumen sudah tersedia, silakan lanjutkan ke tahap berikutnya.';
        } elseif (strpos($jLow, 'laporan akhir bertanda tangan') !== false) {
            $konteks  = "{$dariStr} telah mengunggah berkas Laporan Akhir bertanda tangan untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Dokumen sudah tersimpan dan dapat dilihat pada halaman detail order.';
        } elseif (strpos($jLow, 'laporan akhir diunggah') !== false) {
            $konteks  = "{$dariStr} telah mengunggah berkas Laporan Akhir untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk meninjau berkas Laporan Akhir tersebut.';
        } elseif (strpos($jLow, 'laporan akhir selesai') !== false) {
            if (strpos($jLow, 'menunggu pks') !== false || stripos($pesan, 'segera selesaikan PKS') !== false) {
                $konteks  = "Laporan Akhir untuk order {$ordTxt} sudah selesai{$olehStr}, namun BAST masih menunggu penyelesaian PKS.";
                $tindakan = $tindakan ?: (stripos($pesan, 'segera selesaikan PKS') !== false
                    ? 'Mohon bantuannya untuk segera menyelesaikan dokumen PKS agar BAST dapat diterbitkan.'
                    : 'BAST akan terbuka otomatis segera setelah PKS selesai.');
            } else {
                $konteks  = "Laporan Akhir untuk order {$ordTxt} telah diselesaikan{$olehStr}.";
                $tindakan = $tindakan ?: 'Progres penyelesaian dan draf BAST dapat dipantau pada halaman detail order.';
            }
        } elseif (strpos($jLow, 'bast siap dilengkapi') !== false) {
            $konteks  = "Draf BAST untuk order {$ordTxt} sudah disiapkan otomatis dari PKS.";
            $tindakan = $tindakan ?: 'Mohon lengkapi jabatan dan NIP Pihak Kedua pada draf BAST, lalu kirim ke Humas.';
        } elseif (strpos($jLow, 'bast masuk ke humas') !== false || strpos($jLow, 'bast menunggu nomor') !== false) {
            $konteks  = "{$dariStr} telah mengirimkan dokumen BAST untuk order {$ordTxt} ke Humas.";
            $tindakan = $tindakan ?: 'Mohon bantuannya untuk memeriksa dan memproses dokumen BAST tersebut di menu BAST.';
        } elseif (strpos($jLow, 'bast bertanda tangan') !== false) {
            $konteks  = "{$dariStr} telah mengunggah dokumen BAST bertanda tangan untuk order {$ordTxt}.";
            $tindakan = $tindakan ?: 'Dokumen sudah tersimpan dan siap untuk tahap penutupan (closing) order.';
        } elseif (strpos($jLow, 'bast resmi') !== false) {
            $konteks  = "BAST untuk order {$ordTxt} telah resmi diterbitkan{$olehStr}.";
            $tindakan = $tindakan ?: 'Dokumen sudah siap diarsipkan atau diserahkan ke klien.';
        } elseif (strpos($jLow, 'order selesai') !== false) {
            $konteks  = "Order {$ordTxt} telah resmi ditutup dan diselesaikan{$olehStr}.";
            $tindakan = $tindakan ?: 'Seluruh rangkaian layanan sudah tuntas dan diarsipkan. Terima kasih atas kerja samanya.';
        } else {
            // Fallback umum: tetap sertakan siapa pengirimnya agar penerima tidak bingung
            if ($pesan !== '' && preg_match('/^(.*?)\.\s+((?:Silakan|Segera|Lengkapi|Isi|Mohon|Harap)\s+.+)$/iu', $pesan, $m)) {
                $konteks  = ($pengirim !== '' ? "{$dariStr} menginformasikan: " : '') . rtrim(trim($m[1]), '.') . '.';
                $tindakan = $tindakan ?: trim($m[2]);
            } else {
                $konteks = ($pengirim !== '' ? "{$dariStr} menginformasikan: " : '') . $pesan;
            }
        }

        if (mb_strlen($konteks) > 260) {
            $konteks = mb_substr($konteks, 0, 257) . '...';
        }

        $f3 = class_exists('\Base') ? \Base::instance() : null;
        $portalUrl = trim((string)($f3 ? $f3->get('wa_portal_url') : ''));
        if ($portalUrl === '') {
            $portalUrl = 'https://sippisan-bbs.kemenperin.go.id/login';
        }

        $bodyLines = [];
        if ($konteks !== '') {
            $bodyLines[] = $konteks;
        }
        if ($tindakan !== '') {
            $bodyLines[] = $tindakan;
        }

        $parts = [$sapaan];
        if (!empty($bodyLines)) {
            $parts[] = implode("\n", $bodyLines);
        }
        $parts[] = "Silahkan login SIP PISAN dan akses halaman OPTI:\n{$portalUrl}";
        return implode("\n\n", $parts);
    }

    /**
     * Masukkan notifikasi ke antrean WA dengan proteksi anti-broadcast, deduplikasi, & jitter delay.
     */
    public static function enqueueNotification(\DB\SQL $db, array $data): bool {
        if (empty($data['force_queue']) && !self::isWaNotifEnabled($db)) {
            return false;
        }

        self::ensureWaQueueTable($db);

        $orderId       = !empty($data['order_id']) ? (int)$data['order_id'] : null;
        $notifId       = !empty($data['notif_id']) ? (int)$data['notif_id'] : null;
        $targetUserId  = !empty($data['target_user_id']) ? (int)$data['target_user_id'] : 0;
        $targetRole    = strtolower(trim((string)($data['target_role'] ?? '')));
        $targetLayanan = strtolower(trim((string)($data['target_layanan'] ?? '')));

        // Proteksi anti-ban: dilarang keras broadcast ke 'all'
        if ($targetUserId <= 0 && ($targetRole === '' || $targetRole === 'all')) {
            return false;
        }

        // Resolve maksimal 1-2 penerima spesifik (tidak pernah broadcast massal)
        $recipients = [];
        try {
            if ($targetUserId > 0) {
                $rows = $db->exec(
                    "SELECT id_user, nama_user, no_hp FROM tb_arsipuser WHERE id_user = ? AND no_hp IS NOT NULL AND no_hp != '' LIMIT 1",
                    [1 => $targetUserId]
                );
                if (!empty($rows)) $recipients = $rows;
            } else {
                $createdByExcl = !empty($data['created_by']) ? (int)$data['created_by'] : 0;
                $recipients = self::resolveRoleRecipients($db, $targetRole, $targetLayanan, true, 2, $createdByExcl);
            }
        } catch (\Throwable $e) {
            return false;
        }

        if (empty($recipients)) {
            return false;
        }

        // Ambil waktu jadwal terakhir agar antrean terjeda acak 4-9 detik (anti-burst)
        $baseTs = time();
        try {
            $lastRow = $db->exec("SELECT MAX(scheduled_at) AS max_sched FROM opti_wa_queue WHERE status = 'pending'");
            if (!empty($lastRow[0]['max_sched'])) {
                $maxTs = strtotime($lastRow[0]['max_sched']);
                if ($maxTs && $maxTs > $baseTs) {
                    $baseTs = $maxTs;
                }
            }
        } catch (\Throwable $e) {}

        $enqueuedAny = false;
        foreach ($recipients as $rcp) {
            $phone = self::normalizePhone((string)($rcp['no_hp'] ?? ''));
            if ($phone === '') continue;

            $uid = (int)($rcp['id_user'] ?? 0);
            $dedupeKey = !empty($data['dedupe_key'])
                ? substr((string)$data['dedupe_key'] . '_u' . $uid, 0, 160)
                : sprintf('wa_o%d_%s_u%d', (int)$orderId, $targetRole ?: 'direct', $uid);

            // Cooldown 10 menit untuk order + event + user yang sama
            try {
                $dup = $db->exec(
                    "SELECT id FROM opti_wa_queue
                     WHERE dedupe_key = ? AND status IN ('pending', 'sent') AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
                     LIMIT 1",
                    [1 => $dedupeKey]
                );
                if (!empty($dup)) continue;
            } catch (\Throwable $e) {}

            $baseTs += rand(4, 9);
            $schedAt = date('Y-m-d H:i:s', $baseTs);
            $pesanWa = self::buildSimpleWaMessage($data, (string)($rcp['nama_user'] ?? ''));

            try {
                $db->exec(
                    "INSERT INTO opti_wa_queue (order_id, notif_id, target_user_id, target_nama, no_hp, pesan, dedupe_key, status, scheduled_at, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, NOW())",
                    [
                        1 => $orderId,
                        2 => $notifId,
                        3 => $uid ?: null,
                        4 => $rcp['nama_user'] ?? null,
                        5 => $phone,
                        6 => $pesanWa,
                        7 => $dedupeKey,
                        8 => $schedAt
                    ]
                );
                $enqueuedAny = true;
            } catch (\Throwable $e) {}
        }

        return $enqueuedAny;
    }

    /**
     * Proses antrean WA secara bertahap dengan batas maksimal per jam (rate limit anti-ban).
     */
    public static function processWaQueue(\DB\SQL $db, int $limit = 10, int $maxPerHour = 30): array {
        self::ensureWaQueueTable($db);
        if (!self::isWaNotifEnabled($db)) {
            return ['enabled' => false, 'processed' => 0, 'sent' => 0, 'failed' => 0];
        }

        $sentLastHour = 0;
        try {
            $cnt = $db->exec("SELECT COUNT(*) AS c FROM opti_wa_queue WHERE status = 'sent' AND sent_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
            $sentLastHour = (int)($cnt[0]['c'] ?? 0);
        } catch (\Throwable $e) {}

        $remainingQuota = max(0, $maxPerHour - $sentLastHour);
        if ($remainingQuota <= 0) {
            return ['enabled' => true, 'processed' => 0, 'sent' => 0, 'failed' => 0, 'rate_limited' => true];
        }

        $batchLimit = min(max(1, $limit), $remainingQuota);
        $rows = $db->exec(
            "SELECT id, no_hp, pesan, attempts FROM opti_wa_queue
             WHERE status = 'pending' AND scheduled_at <= NOW() AND attempts < 2
             ORDER BY scheduled_at ASC, id ASC
             LIMIT {$batchLimit}"
        ) ?: [];

        $sent = 0;
        $failed = 0;
        foreach ($rows as $idx => $row) {
            if ($idx > 0) {
                usleep(rand(2000000, 4000000)); // jeda 2-4 detik antar request ke gateway
            }
            $res = self::SentWANotif((string)$row['no_hp'], (string)$row['pesan']);
            $attempts = (int)$row['attempts'] + 1;
            if (!empty($res['success'])) {
                $db->exec("UPDATE opti_wa_queue SET status = 'sent', attempts = ?, sent_at = NOW(), last_error = NULL WHERE id = ?", [1 => $attempts, 2 => (int)$row['id']]);
                $sent++;
            } else {
                $newStatus = ($attempts >= 2) ? 'failed' : 'pending';
                $errMsg = substr((string)($res['response'] ?? 'Gateway error'), 0, 250);
                $db->exec(
                    "UPDATE opti_wa_queue SET status = ?, attempts = ?, last_error = ?, scheduled_at = DATE_ADD(NOW(), INTERVAL 3 MINUTE) WHERE id = ?",
                    [1 => $newStatus, 2 => $attempts, 3 => $errMsg, 4 => (int)$row['id']]
                );
                $failed++;
            }
        }

        return ['enabled' => true, 'processed' => count($rows), 'sent' => $sent, 'failed' => $failed];
    }

    /**
     * Kirim link PDF Surat Penawaran bertanda tangan langsung ke WhatsApp PIC Klien.
     * Selama wa_test_redirect_phone terisi di config.ini, SentWANotif() otomatis
     * mengalihkan pengiriman hanya ke nomor uji coba tersebut.
     */
    public static function sendSuratPenawaranToClient(\DB\SQL $db, int $orderId, string $namaFile, ?string $noSurat = null): array {
        $baseFile = basename(trim($namaFile));
        if ($orderId <= 0 || $baseFile === '') {
            return ['success' => false, 'skipped' => true, 'reason' => 'Data order atau nama file tidak valid.'];
        }

        $rows = $db->exec(
            "SELECT o.id, o.nomor_order, o.nomor_permintaan, o.jenis_layanan_opti, o.pic_klien, o.telepon_pic_klien,
                    c.nmcustomer, c.pt_cv, c.contactperson_opti, c.contactperson, c.nama_pribadi,
                    c.nohpcontactperson_opti, c.nohpcontactperson, c.notelpcustomer
             FROM silopti2026.order_layanan o
             LEFT JOIN sil2020.tb_customer c ON o.id_customer = c.id_customer
             WHERE o.id = ?
             LIMIT 1",
            [1 => $orderId]
        );
        if (empty($rows)) {
            return ['success' => false, 'skipped' => true, 'reason' => 'Data order tidak ditemukan.'];
        }

        $row = $rows[0];
        $f3 = class_exists('\Base') ? \Base::instance() : null;
        $redirectRaw = trim((string)($f3 ? $f3->get('wa_test_redirect_phone') : ''));

        $namaCp = trim((string)($row['pic_klien'] ?? ''));
        if ($namaCp === '' || $namaCp === '-') {
            $namaCp = trim((string)($row['contactperson_opti'] ?? ''));
        }
        if ($namaCp === '' || $namaCp === '-') {
            $namaCp = trim((string)($row['contactperson'] ?? ''));
        }
        if ($namaCp === '' || $namaCp === '-') {
            $namaCp = trim((string)($row['nama_pribadi'] ?? ''));
        }
        if ($namaCp === '' || $namaCp === '-') {
            $namaCp = 'Pimpinan';
        }

        $nm = trim((string)($row['nmcustomer'] ?? ''));
        $ptCv = trim((string)($row['pt_cv'] ?? ''));
        if ($ptCv !== '' && $nm !== '' && stripos($nm, $ptCv) !== 0) {
            $namaCustomer = $ptCv . ' ' . $nm;
        } else {
            $namaCustomer = $nm !== '' ? $nm : '-';
        }

        $layananKey = strtolower(trim((string)($row['jenis_layanan_opti'] ?? '')));
        if ($layananKey === 'selulosa') {
            $jenisLayanan = 'Optimalisasi Pemanfaatan Teknologi Industri Selulosa (OPTI Selulosa)';
        } elseif ($layananKey === 'lingkungan') {
            $jenisLayanan = 'Optimalisasi Pemanfaatan Teknologi Industri Lingkungan (OPTI Lingkungan)';
        } else {
            $jenisLayanan = 'Optimalisasi Pemanfaatan Teknologi Industri (OPTI)';
        }

        $noHpCandidates = [
            $row['telepon_pic_klien'] ?? '',
            $row['nohpcontactperson_opti'] ?? '',
            $row['nohpcontactperson'] ?? '',
            $row['notelpcustomer'] ?? '',
        ];
        $originalPhone = '';
        foreach ($noHpCandidates as $cand) {
            $norm = self::normalizePhone((string)$cand);
            if ($norm !== '') {
                $originalPhone = $norm;
                break;
            }
        }

        if ($originalPhone === '' && $redirectRaw === '') {
            return ['success' => false, 'skipped' => true, 'reason' => 'Nomor HP/WhatsApp PIC Klien belum tersedia.'];
        }

        $targetPhone = $originalPhone !== '' ? $originalPhone : $redirectRaw;

        $publicBase = rtrim(trim((string)($f3 ? $f3->get('app_public_url') : '')), '/');
        if ($publicBase === '') {
            $publicBase = 'https://sippisan-bbs.kemenperin.go.id/silopti';
        }
        $linkPenawaran = $publicBase . '/view/surat-penawaran/' . rawurlencode($baseFile);

        $message = "Yth. Bapak/Ibu {$namaCp},\n" .
            "Perusahaan : {$namaCustomer}\n" .
            "Jenis Layanan : {$jenisLayanan}\n\n" .
            "Dengan hormat,\n" .
            "Menindaklanjuti permohonan layanan yang telah Bapak/Ibu sampaikan, bersama pesan ini kami kirimkan Surat Penawaran Layanan BBSPJIS secara otomatis melalui sistem.\n\n" .
            "{$linkPenawaran}\n\n" .
            "Persetujuan surat penawaran dapat disampaikan melalui Email atau WhatsApp Layanan.\n\n" .
            "Atas perhatian dan kerja samanya kami ucapkan terima kasih.\n" .
            "-----------------------------\n\n" .
            "Hormat kami,\n" .
            "Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa\n" .
            "Email: bbs@kemenperin.go.id\n" .
            "WhatsApp Layanan: +6281386866808\n\n" .
            "(Pesan ini dikirim otomatis dari sistem. Nomor pengirim tidak dapat menerima balasan.)";

        $sendRes = self::SentWANotif($targetPhone, $message);
        $sendRes['original_phone'] = $originalPhone;
        $sendRes['redirected'] = ($redirectRaw !== '');
        $sendRes['link'] = $linkPenawaran;
        $sendRes['recipient_name'] = $namaCp;
        return $sendRes;
    }

    /**
     * Kirim konfirmasi penerimaan & verifikasi pembayaran ke WhatsApp pelanggan.
     * Layout pesan seragam dengan sendSuratPenawaranToClient() (format resmi BBSPJIS).
     */
    public static function sendPembayaranToClient(\DB\SQL $db, int $orderId, float $jumlahBayar, string $statusBayar = 'lunas', int $terminKe = 1, ?string $tanggalBayar = null): array {
        if ($orderId <= 0) {
            return ['success' => false, 'skipped' => true, 'reason' => 'ID order tidak valid.'];
        }

        $rows = $db->exec(
            "SELECT o.id, o.nomor_order, o.nomor_permintaan, o.jenis_layanan_opti, o.pic_klien, o.telepon_pic_klien,
                    c.nmcustomer, c.pt_cv, c.contactperson_opti, c.contactperson, c.nama_pribadi,
                    c.nohpcontactperson_opti, c.nohpcontactperson, c.notelpcustomer
             FROM silopti2026.order_layanan o
             LEFT JOIN sil2020.tb_customer c ON o.id_customer = c.id_customer
             WHERE o.id = ?
             LIMIT 1",
            [1 => $orderId]
        );
        if (empty($rows)) {
            return ['success' => false, 'skipped' => true, 'reason' => 'Data order tidak ditemukan.'];
        }

        $row = $rows[0];
        $f3 = class_exists('\Base') ? \Base::instance() : null;
        $redirectRaw = trim((string)($f3 ? $f3->get('wa_test_redirect_phone') : ''));

        $namaCp = trim((string)($row['pic_klien'] ?? ''));
        if ($namaCp === '' || $namaCp === '-') { $namaCp = trim((string)($row['contactperson_opti'] ?? '')); }
        if ($namaCp === '' || $namaCp === '-') { $namaCp = trim((string)($row['contactperson'] ?? '')); }
        if ($namaCp === '' || $namaCp === '-') { $namaCp = trim((string)($row['nama_pribadi'] ?? '')); }
        if ($namaCp === '' || $namaCp === '-') { $namaCp = 'Pimpinan'; }

        $nm = trim((string)($row['nmcustomer'] ?? ''));
        $ptCv = trim((string)($row['pt_cv'] ?? ''));
        $namaCustomer = ($ptCv !== '' && $nm !== '' && stripos($nm, $ptCv) !== 0) ? ($ptCv . ' ' . $nm) : ($nm !== '' ? $nm : '-');

        $layananKey = strtolower(trim((string)($row['jenis_layanan_opti'] ?? '')));
        $jenisLayanan = $layananKey === 'lingkungan' ? 'OPTI Lingkungan' : ($layananKey === 'selulosa' ? 'OPTI Selulosa' : 'Layanan OPTI');

        $noHpCandidates = [
            $row['telepon_pic_klien'] ?? '',
            $row['nohpcontactperson_opti'] ?? '',
            $row['nohpcontactperson'] ?? '',
            $row['notelpcustomer'] ?? '',
        ];
        $originalPhone = '';
        foreach ($noHpCandidates as $cand) {
            $norm = self::normalizePhone((string)$cand);
            if ($norm !== '') {
                $originalPhone = $norm;
                break;
            }
        }
        if ($originalPhone === '' && $redirectRaw === '') {
            return ['success' => false, 'skipped' => true, 'reason' => 'Nomor HP/WhatsApp PIC Klien belum tersedia.'];
        }

        $targetPhone = $originalPhone !== '' ? $originalPhone : $redirectRaw;
        $nomorOrder  = trim((string)($row['nomor_order'] ?? ''));
        if ($nomorOrder === '') {
            $nomorOrder = trim((string)($row['nomor_permintaan'] ?? ''));
        }
        if ($nomorOrder === '') {
            $nomorOrder = 'ORD-' . $orderId;
        }
        $jumlahFmt   = number_format($jumlahBayar, 0, ',', '.');
        $tglFmt      = ($tanggalBayar && strtotime($tanggalBayar)) ? date('d/m/Y', strtotime($tanggalBayar)) : date('d/m/Y');
        $statusNorm  = strtolower(trim($statusBayar));
        $isSkb       = ($statusNorm === 'kesanggupan' || $statusNorm === 'skb');
        $isLunas     = ($statusNorm === 'lunas');

        if ($isSkb) {
            $kalimatUtama = "Kami informasikan bahwa Surat Kesanggupan Bayar untuk layanan BBSPJIS pada Order #{$nomorOrder} pada tanggal {$tglFmt} telah kami terima dan verifikasi secara otomatis melalui sistem.";
            $lanjutanTeks = 'Pelaksanaan layanan akan segera kami proses sesuai jadwal yang telah disepakati. Informasi pelunasan dapat disampaikan melalui Email atau WhatsApp Layanan.';
        } else {
            $statusTeks   = $isLunas ? 'Pembayaran Lunas' : ('Pembayaran Termin #' . max(1, $terminKe));
            $kalimatUtama = "Kami informasikan bahwa bukti pembayaran layanan BBSPJIS untuk Order #{$nomorOrder} sebesar Rp {$jumlahFmt} ({$statusTeks}) pada tanggal {$tglFmt} telah kami terima dan verifikasi secara otomatis melalui sistem.";
            $lanjutanTeks = $isLunas
                ? 'Pelaksanaan layanan akan segera kami proses sesuai jadwal yang telah disepakati.'
                : 'Terima kasih atas pembayaran termin yang telah dilakukan. Informasi pelunasan dapat disampaikan melalui Email atau WhatsApp Layanan.';
        }

        $message = "Yth. Bapak/Ibu {$namaCp},\n" .
            "Perusahaan : {$namaCustomer}\n" .
            "Jenis Layanan : {$jenisLayanan}\n\n" .
            "Dengan hormat,\n" .
            "{$kalimatUtama}\n\n" .
            "{$lanjutanTeks}\n\n" .
            "Atas perhatian dan kerja samanya kami ucapkan terima kasih.\n" .
            "-----------------------------\n\n" .
            "Hormat kami,\n" .
            "Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa\n" .
            "Email: bbs@kemenperin.go.id\n" .
            "WhatsApp Layanan: +6281386866808\n\n" .
            "(Pesan ini dikirim otomatis dari sistem. Nomor pengirim tidak dapat menerima balasan.)";

        $sendRes = self::SentWANotif($targetPhone, $message);
        $sendRes['original_phone'] = $originalPhone;
        $sendRes['redirected'] = ($redirectRaw !== '');
        $sendRes['recipient_name'] = $namaCp;
        return $sendRes;
    }
}

if (!function_exists('SentWANotif')) {
    /**
     * Global wrapper fungsi SentWANotif sesuai arahan mentor
     */
    function SentWANotif($noHP, $pesanWA) {
        return WhatsAppService::SentWANotif((string)$noHP, (string)$pesanWA);
    }
}
