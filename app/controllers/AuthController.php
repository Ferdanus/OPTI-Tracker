<?php

/**
 * Controller untuk Autentikasi Login, Verifikasi OTP WhatsApp, Sesi Pengguna, dan Profil
 * 
 * CATATAN PENGEMBANGAN:
 * Halaman login dan verifikasi OTP WhatsApp saat ini disembunyikan / dibypass ($bypassLogin = true)
 * agar sistem dapat langsung diakses. Semua kode, file view (login.html, otp.html),
 * dan integrasi WhatsAppService tetap dipertahankan secara utuh dan siap diaktifkan kembali jika diperlukan.
 */
class AuthController extends Controller {

    /**
     * Flag untuk menyembunyikan / membypass halaman login dan OTP (false = mode produksi aman, wajib autentikasi/SSO)
     */
    protected static $bypassLogin = false;

    /**
     * Tampilkan form login / pemilihan role pengguna 1-klik
     * Route: GET /login
     */
    public function loginGet($f3) {
        if (self::$bypassLogin || $this->isLoggedIn()) {
            $f3->reroute($this->isKeuangan() ? '/pembayaran' : '/dashboard');
            return;
        }

        // Ambil daftar pengguna utama untuk selector 1-klik
        $users = $this->db->exec("
            SELECT u.id_user, u.login, u.nama_user, u.no_hp, u.bidang, u.id_struktural, u.si_opti,
                   COALESCE(u.si_opti, m.role) AS role_opti, 
                   m.jenis_layanan AS jenis_layanan_opti 
            FROM tb_arsipuser u 
            LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show' 
            WHERE u.status = 1 OR u.status = '1' OR u.status = 'aktif'
            ORDER BY 
                CASE 
                    WHEN u.si_opti = 'superadmin' OR m.role = 'superadmin' OR u.bidang = 'all' THEN 1
                    WHEN u.si_opti IN ('kepala_balai', 'ka_bb') OR m.role = 'kepala_balai' OR u.id_struktural = 3 THEN 2
                    WHEN u.si_opti IN ('ketua_tim_mitra', 'katim_mitra', 'ketua_tim_mitra_industri') OR m.role = 'ketua_tim_mitra' THEN 3
                    WHEN u.si_opti = 'admin_order' OR u.si_opti = 'tim_mitra_industri' OR m.role = 'admin_order' THEN 3
                    WHEN u.si_opti LIKE 'ketua_tim_%' OR u.si_opti LIKE 'katim_%' OR m.role = 'ketua_tim' THEN 4
                    WHEN u.si_opti IN ('ketua_tim_keuangan', 'katim_keuangan') OR m.role = 'ketua_tim_keuangan' THEN 5
                    WHEN u.si_opti = 'keuangan' THEN 7
                    WHEN u.si_opti = 'ppk' OR m.role = 'ppk' THEN 8
                    WHEN u.si_opti = 'humas' OR m.role = 'humas' THEN 9
                    WHEN u.si_opti LIKE 'tim_kerja%' OR m.role = 'tim_kerja' THEN 10
                    WHEN u.si_opti = 'admin_kontrak' OR m.role = 'admin_kontrak' THEN 11
                    ELSE 12
                END ASC,
                u.id_user ASC
        ");

        $f3->set('daftar_user_login', $users);
        $f3->set('page_title', 'Akses Pengguna');
        echo \Template::instance()->render('auth/login.html');
    }

    /**
     * Login 1-klik langsung berdasarkan ID User (tanpa OTP saat mode bypass aktif)
     * Route: GET /login/switch/@id & POST /login/switch
     */
    public function quickLogin($f3, $params) {
        if (!self::$bypassLogin && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak: Fitur ganti pengguna hanya tersedia pada mode demo atau oleh Superadmin.');
            $f3->reroute('/login');
            return;
        }

        $id = (int)($params['id'] ?? ($f3->get('POST.user_id') ?? 0));
        if ($id <= 0) {
            $f3->reroute('/dashboard');
            return;
        }

        $user = $this->db->exec(
            "SELECT u.*, m.role, m.jenis_layanan AS jenis_layanan_opti, m.is_active AS map_active
             FROM tb_arsipuser u
             LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show' AND (m.is_active = 1 OR m.is_active = '1')
             WHERE u.id_user = ? AND (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
             ORDER BY CASE WHEN m.role = 'kepala_balai' THEN 0 WHEN m.role LIKE 'ketua_tim%' THEN 1 WHEN m.role LIKE 'tim_kerja%' THEN 2 ELSE 3 END ASC",
            array(1 => $id)
        );

        if (empty($user)) {
            $this->setFlashError('Akun pengguna tidak ditemukan.');
            $f3->reroute('/dashboard');
            return;
        }

        $userData = $user[0];
        $resolved = \ArsipUser::resolveUserRoleAndLayanan($userData);
        $roleOpti = $resolved['role'];
        $jenisLayananOpti = $resolved['jenis_layanan_opti'] ?? ($userData['jenis_layanan'] ?? 'semua');

        // Regenerasi Session ID untuk mencegah session fixation
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }

        // Set sesi pengguna langsung
        $_SESSION['user_id']            = $userData['id_user'];
        $_SESSION['login']              = $userData['login'];
        $_SESSION['username']           = $userData['login'];
        $_SESSION['nama_lengkap']       = $userData['nama_user'];
        $_SESSION['nama_user']          = $userData['nama_user'];
        $_SESSION['role']               = $roleOpti;
        $_SESSION['jenis_layanan_opti'] = $jenisLayananOpti;
        $_SESSION['bidang']             = $userData['bidang'] ?? 'all';
        $_SESSION['foto_profil']        = $userData['foto_profil'] ?? null;
        $_SESSION['last_activity']      = time();

        $f3->set('SESSION.user_id', $userData['id_user']);
        $f3->set('SESSION.login', $userData['login']);
        $f3->set('SESSION.username', $userData['login']);
        $f3->set('SESSION.nama_lengkap', $userData['nama_user']);
        $f3->set('SESSION.nama_user', $userData['nama_user']);
        $f3->set('SESSION.role', $roleOpti);
        $f3->set('SESSION.jenis_layanan_opti', $jenisLayananOpti);
        $f3->set('SESSION.bidang', $userData['bidang'] ?? 'all');
        $f3->set('SESSION.foto_profil', $userData['foto_profil'] ?? null);

        // Load masking preference
        $fieldConfigModel = new OptiFieldConfig($this->db);
        $maskEnabled = $fieldConfigModel->isMaskClientNameEnabled();
        $_SESSION['mask_client_name'] = $maskEnabled;
        $f3->set('SESSION.mask_client_name', $maskEnabled);

        $this->setFlashSuccess("Berhasil beralih peran sebagai <strong>{$userData['nama_user']}</strong> (" . strtoupper(str_replace('_', ' ', $roleOpti)) . ").");
        $f3->reroute(in_array($roleOpti, ['keuangan', 'ketua_tim_keuangan'], true) ? '/pembayaran' : '/dashboard');
    }

    /**
     * Submit form login
     * Route: POST /login
     */
    public function loginPost($f3) {
        if (self::$bypassLogin) {
            $userId = (int)($f3->get('POST.user_id') ?? 0);
            if ($userId > 0) {
                return $this->quickLogin($f3, ['id' => $userId]);
            }
            $f3->reroute('/dashboard');
            return;
        }

        $login    = trim($f3->get('POST.login') ?? ($f3->get('POST.username') ?? ''));
        $password = $f3->get('POST.password') ?? '';

        if (empty($login) || empty($password)) {
            $this->setFlashError('Username/Login dan password wajib diisi.');
            $f3->reroute('/login');
            return;
        }

        $userModel = new ArsipUser($this->db);
        $authResult = $userModel->authenticate($login, $password);

        if (!$authResult['success']) {
            $this->setFlashError($authResult['message']);
            $f3->reroute('/login');
            return;
        }

        $userData = $authResult['user'];
        $userRow = $this->db->exec("SELECT no_hp FROM tb_arsipuser WHERE id_user = ?", array(1 => (int)$userData['id_user']));
        $noHp = trim($userRow[0]['no_hp'] ?? ($userData['no_hp'] ?? ''));

        if (empty($noHp)) {
            $this->setFlashError("Akun <strong>{$userData['nama_user']}</strong> belum memiliki nomor WhatsApp terdaftar pada sistem.");
            $f3->reroute('/login');
            return;
        }

        $otpResult = WhatsAppService::getOrCreateDailyOtp($this->db, (int)$userData['id_user'], $userData['nama_user'], $noHp, false);

        if (!$otpResult['success']) {
            $this->setFlashError($otpResult['message'] ?? 'Gagal mengirimkan kode OTP ke WhatsApp.');
            $f3->reroute('/login');
            return;
        }

        $pendingData = array(
            'user_id'          => (int)$userData['id_user'],
            'userData'         => $userData,
            'roleOpti'         => $userData['role'],
            'jenisLayananOpti' => $userData['jenis_layanan_opti'],
            'otp_code'         => $otpResult['otp'] ?? '',
            'no_hp'            => $otpResult['phone'] ?? $noHp,
            'masked_phone'     => $otpResult['masked_phone'] ?? WhatsAppService::maskPhoneNumber($noHp),
            'expires_at'       => $otpResult['expires_at'] ?? (time() + 86400),
            'attempts'         => 0
        );
        $_SESSION['otp_pending'] = $pendingData;
        $f3->set('SESSION.otp_pending', $pendingData);

        $this->setFlashSuccess($otpResult['message']);
        $f3->reroute('/login/otp?user_id=' . (int)$userData['id_user']);
    }

    /**
     * Halaman Input Verifikasi OTP WhatsApp
     * Route: GET /login/otp
     */
    public function otpGet($f3) {
        if (self::$bypassLogin || $this->isLoggedIn()) {
            $f3->reroute('/dashboard');
            return;
        }

        // Wajib berasal dari sesi otp_pending hasil verifikasi password (tidak boleh rekonstruksi dari GET.user_id)
        $pending = $_SESSION['otp_pending'] ?? ($f3->get('SESSION.otp_pending') ?? null);
        if (empty($pending) || empty($pending['user_id'])) {
            $this->setFlashError('Sesi verifikasi login telah berakhir. Silakan login kembali.');
            $f3->reroute('/login');
            return;
        }

        $f3->set('user_id', $pending['user_id']);
        $f3->set('nama_user', $pending['userData']['nama_user'] ?? 'Pengguna');
        $f3->set('masked_phone', $pending['masked_phone'] ?? '08******');
        $f3->set('page_title', 'Verifikasi OTP WhatsApp');
        echo \Template::instance()->render('auth/otp.html');
    }

    /**
     * Submit Verifikasi Kode OTP
     * Route: POST /login/otp/verify
     */
    public function otpVerify($f3) {
        if (self::$bypassLogin) {
            $f3->reroute('/dashboard');
            return;
        }

        // Wajib menggunakan sesi otp_pending hasil verifikasi password (cegah bypass via POST.user_id)
        $pending = $_SESSION['otp_pending'] ?? ($f3->get('SESSION.otp_pending') ?? null);
        $userId = (int)($pending['user_id'] ?? 0);
        $inputOtp = trim($f3->get('POST.otp_code') ?? ($f3->get('POST.otp') ?? ''));

        if (empty($pending) || $userId <= 0) {
            $this->setFlashError('Sesi verifikasi login telah berakhir. Silakan login kembali.');
            $f3->reroute('/login');
            return;
        }

        $verifyResult = WhatsAppService::verifyOtp($this->db, $userId, $inputOtp);
        if (!$verifyResult['valid']) {
            $this->setFlashError($verifyResult['message']);
            $f3->reroute('/login/otp');
            return;
        }

        $userData = $pending['userData'];
        $resolved = \ArsipUser::resolveUserRoleAndLayanan($userData);
        $roleOpti = $resolved['role'] ?? ($pending['roleOpti'] ?? 'user');
        $jenisLayananOpti = $resolved['jenis_layanan_opti'] ?? ($pending['jenisLayananOpti'] ?? 'semua');

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }

        $_SESSION['user_id']            = $userData['id_user'];
        $_SESSION['login']              = $userData['login'];
        $_SESSION['username']           = $userData['login'];
        $_SESSION['nama_lengkap']       = $userData['nama_user'];
        $_SESSION['nama_user']          = $userData['nama_user'];
        $_SESSION['role']               = $roleOpti;
        $_SESSION['jenis_layanan_opti'] = $jenisLayananOpti;
        $_SESSION['bidang']             = $userData['bidang'] ?? 'all';
        $_SESSION['foto_profil']        = $userData['foto_profil'] ?? null;
        $_SESSION['last_activity']      = time();

        $f3->set('SESSION.user_id', $userData['id_user']);
        $f3->set('SESSION.login', $userData['login']);
        $f3->set('SESSION.username', $userData['login']);
        $f3->set('SESSION.nama_lengkap', $userData['nama_user']);
        $f3->set('SESSION.nama_user', $userData['nama_user']);
        $f3->set('SESSION.role', $roleOpti);
        $f3->set('SESSION.jenis_layanan_opti', $jenisLayananOpti);
        $f3->set('SESSION.bidang', $userData['bidang'] ?? 'all');
        $f3->set('SESSION.foto_profil', $userData['foto_profil'] ?? null);

        unset($_SESSION['otp_pending']);
        $f3->clear('SESSION.otp_pending');

        $this->setFlashSuccess("Selamat datang kembali, <strong>{$userData['nama_user']}</strong>! Login berhasil diverifikasi.");
        $f3->reroute(in_array($roleOpti, ['keuangan', 'ketua_tim_keuangan'], true) ? '/pembayaran' : '/dashboard');
    }

    /**
     * Kirim Ulang Kode OTP ke WhatsApp
     * Route: GET /login/otp/resend & POST /login/otp/resend
     */
    public function otpResend($f3) {
        if (self::$bypassLogin) {
            $f3->reroute('/dashboard');
            return;
        }

        // Hanya izinkan resend OTP untuk user_id yang sedang berada di sesi otp_pending
        $pending = $_SESSION['otp_pending'] ?? ($f3->get('SESSION.otp_pending') ?? null);
        $userId = (int)($pending['user_id'] ?? 0);

        if (empty($pending) || $userId <= 0) {
            $this->setFlashError('Sesi verifikasi login telah berakhir. Silakan login kembali.');
            $f3->reroute('/login');
            return;
        }

        $userModel = new ArsipUser($this->db);
        $userData = $userModel->getProfil($userId);
        $noHp = $userData['no_hp'] ?? '';
        $namaUser = $userData['nama_user'] ?? 'Pengguna';

        $otpResult = WhatsAppService::getOrCreateDailyOtp($this->db, $userId, $namaUser, $noHp, true);

        if (!$otpResult['success']) {
            $this->setFlashError($otpResult['message'] ?? 'Gagal mengirim ulang OTP ke WhatsApp.');
            $f3->reroute('/login/otp');
            return;
        }

        $this->setFlashSuccess("Kode OTP baru telah berhasil dikirimkan ke WhatsApp ({$otpResult['masked_phone']}).");
        $f3->reroute('/login/otp');
    }

    /**
     * Logout: di produksi hapus sesi & kembali ke login SIP PISAN;
     * di localhost (dev_auto_login=1) reset sesi ke Super Admin (ID 1 - HK Administrator / empunyadmin).
     * Route: POST /logout atau GET /logout
     */
    public function logout($f3) {
        $devAutoLogin = (int)($f3->get('dev_auto_login') ?? 0) === 1;
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '')));
        $hostNoPort = preg_replace('/:\d+$/', '', $host);
        $isLocalHost = in_array($hostNoPort, ['localhost', '127.0.0.1', '::1'], true);

        if ($devAutoLogin && $isLocalHost) {
            $_SESSION['user_id']            = 1;
            $_SESSION['login']              = 'empunyadmin';
            $_SESSION['username']           = 'empunyadmin';
            $_SESSION['nama_lengkap']       = 'HK Administrator';
            $_SESSION['nama_user']          = 'HK Administrator';
            $_SESSION['role']               = 'superadmin';
            $_SESSION['jenis_layanan_opti'] = 'semua';
            $_SESSION['bidang']             = 'all';
            $_SESSION['last_activity']      = time();
            $this->setFlashSuccess('Sesi akun telah direset ke Super Admin (HK Administrator).');
            $f3->reroute('/dashboard');
            return;
        }

        $_SESSION = array();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $ssoUrl = trim((string)($f3->get('sso_login_url') ?? ''));
        if ($ssoUrl !== '') {
            header('Location: ' . $ssoUrl);
            exit;
        }
        $f3->reroute('/login');
    }

    /**
     * Cek apakah fitur Login Admin Maintenance sementara aktif di config.ini
     * (Hanya aktif bila maintenance_admin_enabled=1, user & pass_hash terisi di config.ini server)
     */
    protected function getMaintenanceAdminConfig($f3): ?array {
        $enabled = (int)($f3->get('maintenance_admin_enabled') ?? 0) === 1;
        $user    = trim((string)($f3->get('maintenance_admin_user') ?? ''));
        $hash    = trim((string)($f3->get('maintenance_admin_pass_hash') ?? ''));
        $name    = trim((string)($f3->get('maintenance_admin_name') ?? ''));
        if (!$enabled || $user === '' || $hash === '') {
            return null;
        }
        return [
            'user' => $user,
            'hash' => $hash,
            'name' => $name !== '' ? $name : 'Administrator Maintenance',
        ];
    }

    /**
     * Halaman Login Admin Maintenance Sementara (berbasis config.ini, nol hardcode)
     * Route: GET /admin-access
     */
    public function adminAccessGet($f3) {
        $cfg = $this->getMaintenanceAdminConfig($f3);
        if ($cfg === null) {
            $f3->error(404);
            return;
        }
        if ($this->isLoggedIn() && $this->isSuperadmin()) {
            $f3->reroute('/dashboard');
            return;
        }
        $f3->set('page_title', 'Akses Administrator');
        $f3->set('flash_error', $_SESSION['flash_error'] ?? null);
        unset($_SESSION['flash_error']);
        echo \Template::instance()->render('auth/admin_access.html');
    }

    /**
     * Proses Login Admin Maintenance Sementara (wajib CSRF + bcrypt password_verify + rate-limit)
     * Route: POST /admin-access
     */
    public function adminAccessPost($f3) {
        $cfg = $this->getMaintenanceAdminConfig($f3);
        if ($cfg === null) {
            $f3->error(404);
            return;
        }

        $csrfPost = (string)($f3->get('POST.csrf_token') ?? '');
        $csrfSess = (string)($_SESSION['csrf_token'] ?? '');
        if ($csrfSess === '' || !hash_equals($csrfSess, $csrfPost)) {
            $this->setFlashError('Sesi form tidak valid. Silakan muat ulang halaman dan coba lagi.');
            $f3->reroute('/admin-access');
            return;
        }

        // Rate-limit sederhana per sesi: maks 5 kali gagal -> jeda 5 menit
        $lockUntil = (int)($_SESSION['maint_lock_until'] ?? 0);
        if ($lockUntil > time()) {
            $sisaMenit = (int)ceil(($lockUntil - time()) / 60);
            $this->setFlashError("Terlalu banyak percobaan gagal. Coba lagi dalam {$sisaMenit} menit.");
            $f3->reroute('/admin-access');
            return;
        }

        $inputUser = trim((string)($f3->get('POST.username') ?? ''));
        $inputPass = (string)($f3->get('POST.password') ?? '');

        $userOk = ($inputUser !== '') && hash_equals($cfg['user'], $inputUser);
        $passOk = ($inputPass !== '') && password_verify($inputPass, $cfg['hash']);

        if (!$userOk || !$passOk) {
            $fails = (int)($_SESSION['maint_fail_count'] ?? 0) + 1;
            $_SESSION['maint_fail_count'] = $fails;
            if ($fails >= 5) {
                $_SESSION['maint_lock_until'] = time() + 300;
                $_SESSION['maint_fail_count'] = 0;
            }
            $this->setFlashError('Username atau password tidak sesuai.');
            $f3->reroute('/admin-access');
            return;
        }

        unset($_SESSION['maint_fail_count'], $_SESSION['maint_lock_until']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }

        $_SESSION['user_id']              = 1;
        $_SESSION['login']                = $cfg['user'];
        $_SESSION['username']             = $cfg['user'];
        $_SESSION['nama_lengkap']         = $cfg['name'];
        $_SESSION['nama_user']            = $cfg['name'];
        $_SESSION['role']                 = 'superadmin';
        $_SESSION['jenis_layanan_opti']   = 'semua';
        $_SESSION['bidang']               = 'all';
        $_SESSION['last_activity']        = time();
        $_SESSION['mask_client_name']     = false;
        $_SESSION['is_maintenance_admin'] = true;

        $this->setFlashSuccess('Berhasil masuk sebagai Administrator Maintenance (' . $cfg['name'] . ').');
        $f3->reroute('/dashboard');
    }

    /**
     * Halaman profil pengguna & pengaturan alert pribadi
     * Route: GET /profil
     */
    public function profileGet($f3) {
        $this->requireAuth();
        $idUser = (int)($f3->get('SESSION.user_id') ?? ($_SESSION['user_id'] ?? 0));

        $userModel = new ArsipUser($this->db);
        $profil = $userModel->getProfil($idUser);

        $alertModel = new OptiUserAlertConfig($this->db);
        $userAlerts = $alertModel->getByUserId($idUser);

        $f3->set('profil', $profil);
        $f3->set('user_alerts', $userAlerts);
        $f3->set('alert_types', OptiUserAlertConfig::$ALERT_TYPES);

        $this->render('auth/profil.html', 'Profil Pengguna & Pengaturan Alert', 'profil');
    }

    /**
     * Proses update data profil pengguna
     * Route: POST /profil/simpan
     */
    public function profilePost($f3) {
        $this->requireAuth();
        $idUser = (int)($f3->get('SESSION.user_id') ?? ($_SESSION['user_id'] ?? 0));
        $post = $f3->get('POST');

        $namaUser = trim($post['nama_user'] ?? '');
        $noHp     = trim($post['no_hp'] ?? '');

        if (empty($namaUser)) {
            $this->setFlashError('Nama pengguna wajib diisi.');
            $f3->reroute('/profil');
            return;
        }

        try {
            $userModel = new ArsipUser($this->db);
            $userModel->updateProfil($idUser, array(
                'nama_user' => $namaUser,
                'no_hp'     => $noHp
            ));

            $_SESSION['nama_lengkap'] = $namaUser;
            $_SESSION['nama_user']    = $namaUser;
            $f3->set('SESSION.nama_lengkap', $namaUser);
            $f3->set('SESSION.nama_user', $namaUser);

            // Hanya perbarui preferensi alert jika input alert memang dikirim dari form (jangan menimpa preferensi user dengan hardcode)
            if (isset($post['alert_settings_submitted']) || isset($post['alert_enabled']) || isset($post['alert_days'])) {
                $alertModel = new OptiUserAlertConfig($this->db);
                $enabledMap = is_array($post['alert_enabled'] ?? null) ? $post['alert_enabled'] : [];
                $daysMap    = is_array($post['alert_days'] ?? null) ? $post['alert_days'] : [];
                foreach (OptiUserAlertConfig::$ALERT_TYPES as $alertKey => $label) {
                    $isOn = !empty($enabledMap[$alertKey]);
                    $days = isset($daysMap[$alertKey]) ? max(1, min(30, (int)$daysMap[$alertKey])) : 3;
                    $alertModel->saveUserAlert($idUser, $alertKey, $isOn, $days);
                }
            }

            $this->setFlashSuccess('Data profil berhasil diperbarui.');
            $f3->reroute('/profil');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal memperbarui profil: ' . $e->getMessage());
            $f3->reroute('/profil');
        }
    }
}
