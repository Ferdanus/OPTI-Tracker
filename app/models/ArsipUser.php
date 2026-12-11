<?php

/**
 * Model ArsipUser
 * Berinteraksi dengan tabel master pusat balai 'tb_arsipuser', 'tb_struktural_tim',
 * dan tabel penghubung 'opti_user_map'
 */
class ArsipUser extends \DB\SQL\Mapper {

    /**
     * Peta id_struktural_tim dari tabel sil2020.tb_struktural_tim ke divisi layanan
     */
    const STRUKTURAL_KETUA_MAP = array(
        'kepala_balai' => 3,
        'selulosa'     => 170,
        'lingkungan'   => 190,
        'pengujian'    => 140,
        'kalibrasi'    => 150,
        'sertifikasi'  => 100,
        'pendampingan' => 210,
        'inspeksi'     => 160,
        'profisiensi'  => 160,
        'mitra'        => 240,
        'keuangan'     => 30,
        'ppk'          => 31
    );

    public function __construct(\DB\SQL $db) {
        parent::__construct($db, 'tb_arsipuser');
    }

    /**
     * Resolusi role & jenis layanan dari kombinasi id_struktural_tim, si_opti, dan opti_user_map
     */
    public static function resolveUserRoleAndLayanan(array $row): array {
        $idStruktural = (int)($row['id_struktural'] ?? 0);
        $idStrukturalTim = (int)($row['id_struktural_tim'] ?? 0);
        $rawRoleCsv = !empty($row['si_opti']) ? trim($row['si_opti']) : trim($row['role'] ?? '');
        $tokens = array_values(array_filter(array_map(function($t) {
            $t = strtolower(trim($t));
            if (strpos($t, 'tim_po_') === 0) {
                $t = 'pic_po_' . substr($t, 7);
            }
            return $t;
        }, explode(',', $rawRoleCsv))));
        $rawRole = $tokens[0] ?? '';
        $rawLayanan = trim($row['jenis_layanan'] ?? ($row['jenis_layanan_opti'] ?? ''));
        if ($rawLayanan === '') {
            $rawLayanan = 'semua';
        }

        $roleOpti = 'user';
        $jenisLayananOpti = $rawLayanan;

        // Prioritaskan superadmin
        if ($rawRole === 'superadmin') {
            return array('role' => 'superadmin', 'jenis_layanan_opti' => 'semua');
        }

        // Cek apakah menjabat Kepala Balai / Ketua Tim / Sub Tim berdasarkan id_struktural / id_struktural_tim di tb_arsipuser (2B)
        $strukturalToDivisi = array(
            3   => array('role' => 'kepala_balai', 'layanan' => 'semua'),
            170 => array('role' => 'ketua_tim', 'layanan' => 'selulosa'),
            180 => array('role' => 'tim_kerja', 'layanan' => 'selulosa'),
            190 => array('role' => 'ketua_tim', 'layanan' => 'lingkungan'),
            140 => array('role' => 'ketua_tim', 'layanan' => 'pengujian'),
            150 => array('role' => 'ketua_tim', 'layanan' => 'kalibrasi'),
            100 => array('role' => 'ketua_tim', 'layanan' => 'sertifikasi'),
            210 => array('role' => 'ketua_tim', 'layanan' => 'pendampingan'),
            160 => array('role' => 'ketua_tim', 'layanan' => 'inspeksi'),
            240 => array('role' => 'ketua_tim_mitra', 'layanan' => 'semua'),
            30  => array('role' => 'ketua_tim_keuangan', 'layanan' => 'semua'),
            31  => array('role' => 'ppk', 'layanan' => 'semua'),
        );
        $effectiveStruktural = isset($strukturalToDivisi[$idStrukturalTim])
            ? $idStrukturalTim
            : (isset($strukturalToDivisi[$idStruktural]) ? $idStruktural : 0);
        if ($effectiveStruktural > 0 && (empty($rawRole) || $rawRole === 'user' || $rawRole === 'kepala_balai' || $rawRole === 'ka_bb' || strpos($rawRole, 'ketua_tim') !== false || strpos($rawRole, 'katim') !== false || $rawRole === 'ppk' || $rawRole === 'tim_kerja')) {
            return array(
                'role'               => $strukturalToDivisi[$effectiveStruktural]['role'],
                'jenis_layanan_opti' => $strukturalToDivisi[$effectiveStruktural]['layanan']
            );
        }

        if (strpos($rawRole, 'tim_kerja_selulosa') !== false || $rawRole === 'pic_selulosa' || $rawRole === 'pic_po_selulosa' || $rawRole === 'pic_proposal_selulosa') {
            $roleOpti = 'tim_kerja';
            $jenisLayananOpti = 'selulosa';
        } elseif (strpos($rawRole, 'tim_kerja_lingkungan') !== false || $rawRole === 'pic_lingkungan' || $rawRole === 'pic_po_lingkungan' || $rawRole === 'pic_proposal_lingkungan') {
            $roleOpti = 'tim_kerja';
            $jenisLayananOpti = 'lingkungan';
        } elseif (preg_match('/^(?:pic_po|pic_proposal|tim_kerja)_([a-zA-Z0-9_]+)$/', $rawRole, $mPic)) {
            $roleOpti = 'tim_kerja';
            $jenisLayananOpti = strtolower($mPic[1]);
        } elseif (in_array($rawRole, array('pic_po', 'pic_proposal', 'tim_kerja'), true)) {
            $roleOpti = 'tim_kerja';
            $jenisLayananOpti = $rawLayanan !== '' ? $rawLayanan : 'semua';
        } elseif ($rawRole === 'pjt_lingkungan' || ($rawRole === 'pjt' && $rawLayanan === 'lingkungan')) {
            $roleOpti = 'pjt_lingkungan';
            $jenisLayananOpti = 'lingkungan';
        } elseif ($rawRole === 'kepala_lab_lingkungan' || $rawRole === 'kalab_lingkungan' || $rawRole === 'kepala_lab') {
            $roleOpti = 'kepala_lab_lingkungan';
            $jenisLayananOpti = 'lingkungan';
        } elseif (strpos($rawRole, 'ketua_tim_mitra') !== false || $rawRole === 'katim_mitra') {
            $roleOpti = 'ketua_tim_mitra';
            $jenisLayananOpti = 'semua';
        } elseif (strpos($rawRole, 'ketua_tim_keuangan') !== false || $rawRole === 'katim_keuangan') {
            $roleOpti = 'ketua_tim_keuangan';
            $jenisLayananOpti = 'semua';
        } elseif (preg_match('/^(?:ketua_tim|katim)_([a-zA-Z0-9_]+)$/', $rawRole, $mKatim)) {
            $roleOpti = 'ketua_tim';
            $jenisLayananOpti = strtolower($mKatim[1]);
        } elseif ($rawRole === 'ketua_tim') {
            $roleOpti = 'ketua_tim';
            $jenisLayananOpti = $rawLayanan !== '' ? $rawLayanan : 'semua';
        } elseif ($rawRole === 'tim_mitra_industri' || $rawRole === 'admin_order' || $rawRole === 'tim_mitra') {
            $roleOpti = 'tim_mitra_industri';
            $jenisLayananOpti = 'semua';
        } elseif ($rawRole === 'keuangan') {
            $roleOpti = 'keuangan';
            $jenisLayananOpti = 'semua';
        } elseif ($rawRole === 'humas') {
            $roleOpti = 'humas';
            $jenisLayananOpti = 'semua';
        } elseif ($rawRole === 'kepala_balai' || $rawRole === 'ka_bb' || $rawRole === 'kabb' || $rawRole === 'kepala_balai_besar') {
            $roleOpti = 'kepala_balai';
            $jenisLayananOpti = 'semua';
        } elseif ($rawRole === 'ppk') {
            $roleOpti = 'ppk';
            $jenisLayananOpti = 'semua';
        } elseif ($rawRole === 'user' || $rawRole === 'pegawai') {
            $roleOpti = 'user';
            $jenisLayananOpti = 'semua';
        } elseif (!empty($rawRole)) {
            $roleOpti = $rawRole;
            $jenisLayananOpti = $rawLayanan !== '' ? $rawLayanan : 'semua';
        }

        if (empty($rawRole) && $roleOpti === 'user') {
            if (!empty($row['bidang']) && in_array(strtolower($row['bidang']), array('all', 'admin'))) {
                $roleOpti = 'superadmin';
            }
        }

        return array(
            'role'               => $roleOpti,
            'jenis_layanan_opti' => $jenisLayananOpti
        );
    }

    /**
     * Autentikasi user terhadap tabel pusat tb_arsipuser dan ambil role OPTI dari opti_user_map
     */
    public function authenticate(string $login, string $password): array {
        $user = $this->db->exec(
            "SELECT u.*, m.role, m.jenis_layanan, m.role AS role_opti, m.jenis_layanan AS jenis_layanan_opti, m.akses_opti, m.akses_po, m.is_active AS map_active
             FROM tb_arsipuser u
             LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show'
             WHERE u.login = ? AND (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
             ORDER BY m.is_active DESC, m.id DESC LIMIT 1",
            array(1 => $login)
        );

        if (empty($user)) {
            return array('success' => false, 'message' => 'Username atau login tidak ditemukan atau akun dinonaktifkan.');
        }

        $row = $user[0];

        // Verifikasi password (dukung format bcrypt/argon2 DAN hash MD5 legacy server pusat balai)
        $passwordMatched = false;
        if (!empty($row['password'])) {
            if (password_verify($password, $row['password'])) {
                $passwordMatched = true;
            } elseif (strtolower(md5($password)) === strtolower($row['password'])) {
                $passwordMatched = true;
            } elseif ($row['password'] === $password) {
                $passwordMatched = true;
            }
        }

        if (!$passwordMatched) {
            return array('success' => false, 'message' => 'Password yang Anda masukkan salah.');
        }

        $resolved = self::resolveUserRoleAndLayanan($row);

        return array(
            'success' => true,
            'user' => array(
                'id_user'            => (int)$row['id_user'],
                'login'              => $row['login'],
                'nama_user'          => $row['nama_user'],
                'bidang'             => $row['bidang'] ?? '',
                'no_hp'              => $row['no_hp'] ?? '',
                'foto_profil'        => $row['nama_avatar'] ?? null,
                'role'               => $resolved['role'],
                'jenis_layanan_opti' => $resolved['jenis_layanan_opti']
            )
        );
    }

    /**
     * Ambil data lengkap profil user
     */
    public function getProfil(int $idUser) {
        $user = $this->db->exec(
            "SELECT u.*, m.role, m.jenis_layanan, m.role AS role_opti, m.jenis_layanan AS jenis_layanan_opti, m.akses_opti, m.akses_po
             FROM tb_arsipuser u
             LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show'
             WHERE u.id_user = ?
             ORDER BY m.is_active DESC, m.id DESC LIMIT 1",
            array(1 => $idUser)
        );
        return $user[0] ?? null;
    }

    /**
     * Update profil kontak pengguna di tb_arsipuser
     */
    public function updateProfil(int $idUser, array $data): bool {
        $namaUser = trim($data['nama_user'] ?? '');
        $noHp     = trim($data['no_hp'] ?? '');
        $avatar   = $data['nama_avatar'] ?? ($data['foto_profil'] ?? null);

        if ($avatar) {
            $this->db->exec(
                "UPDATE tb_arsipuser SET nama_user = ?, no_hp = ?, nama_avatar = ? WHERE id_user = ?",
                array(1 => $namaUser, 2 => $noHp, 3 => $avatar, 4 => $idUser)
            );
        } else {
            $this->db->exec(
                "UPDATE tb_arsipuser SET nama_user = ?, no_hp = ? WHERE id_user = ?",
                array(1 => $namaUser, 2 => $noHp, 3 => $idUser)
            );
        }
        return true;
    }

    /**
     * Ambil data Ketua Tim aktif untuk jenis layanan tertentu secara dinamis:
     * 1. Prioritas utama: tb_arsipuser.id_struktural_tim sesuai tb_struktural_tim (2B)
     * 2. Fallback: opti_user_map (status_tampil = 'show' & is_active = 1)
     */
    public function getKetuaTim(string $jenisLayanan): ?array {
        $layananKey = strtolower(trim($jenisLayanan));
        $idStrukturalTim = self::STRUKTURAL_KETUA_MAP[$layananKey] ?? 0;

        if ($idStrukturalTim > 0) {
            try {
                $resStruktural = $this->db->exec(
                    "SELECT u.id_user, u.nama_user, u.login, u.no_hp, u.bidang, u.id_struktural_tim
                     FROM tb_arsipuser u
                     WHERE u.id_struktural_tim = ?
                       AND (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                     ORDER BY u.id_user ASC LIMIT 1",
                    array(1 => $idStrukturalTim)
                );
                if (!empty($resStruktural)) {
                    return $resStruktural[0];
                }
            } catch (\Throwable $e) {}
        }

        $res = $this->db->exec(
            "SELECT u.id_user, u.nama_user, u.login, u.no_hp, u.bidang, u.id_struktural_tim
             FROM tb_arsipuser u
             JOIN opti_user_map m ON u.id_user = m.id_user
             WHERE m.role = 'ketua_tim' AND m.jenis_layanan = ?
               AND m.is_active = 1 AND m.status_tampil = 'show'
             ORDER BY m.id DESC LIMIT 1",
            array(1 => $layananKey)
        );
        return $res[0] ?? null;
    }

    /**
     * Ambil peta id_user Ketua Tim aktif untuk semua divisi ('selulosa' => id_user, 'lingkungan' => id_user, dst.)
     */
    public static function getKatimMap(\DB\SQL $db, array $divisiList = array('selulosa', 'lingkungan')): array {
        $peta = array();
        foreach ($divisiList as $d) {
            $peta[$d] = 0;
        }
        $model = new self($db);
        foreach ($divisiList as $d) {
            $kt = $model->getKetuaTim($d);
            if (!empty($kt['id_user'])) {
                $peta[$d] = (int)$kt['id_user'];
            }
        }
        return $peta;
    }

    /**
     * Tetapkan / Ganti Ketua Tim di opti_user_map secara dinamis (Soft-hide pejabat lama, TIDAK mengubah id_struktural_tim pusat)
     */
    public function setKetuaTim(string $jenisLayanan, int $idUser): bool {
        $layananKey = strtolower(trim($jenisLayanan));

        // Soft-hide role ketua tim sebelumnya untuk divisi ini di opti_user_map (jangan hard-delete)
        $this->db->exec(
            "UPDATE opti_user_map
             SET is_active = 0, status_tampil = 'hide'
             WHERE role = 'ketua_tim' AND jenis_layanan = ?
               AND id_user != ?",
            array(1 => $layananKey, 2 => $idUser)
        );

        $aksesOpti = in_array($layananKey, array('selulosa', 'lingkungan', 'semua'), true) ? 1 : 0;

        // Cek apakah kombinasi (id_user, jenis_layanan, role='ketua_tim') sudah ada
        $existing = $this->db->exec(
            "SELECT id FROM opti_user_map WHERE id_user = ? AND jenis_layanan = ? AND role = 'ketua_tim' LIMIT 1",
            array(1 => $idUser, 2 => $layananKey)
        );

        if (!empty($existing)) {
            $this->db->exec(
                "UPDATE opti_user_map
                 SET role = 'ketua_tim', jenis_layanan = ?,
                     akses_opti = ?, akses_po = 1,
                     is_active = 1, status_tampil = 'show'
                 WHERE id = ?",
                array(1 => $layananKey, 2 => $aksesOpti, 3 => (int)$existing[0]['id'])
            );
        } else {
            $this->db->exec(
                "INSERT INTO opti_user_map (id_user, jenis_layanan, role, akses_opti, akses_po, is_active, status_tampil, created_at)
                 VALUES (?, ?, 'ketua_tim', ?, 1, 1, 'show', NOW())",
                array(1 => $idUser, 2 => $layananKey, 3 => $aksesOpti)
            );
        }
        return true;
    }

    /**
     * Sinkronisasi otomatis jabatan struktural Ketua Tim & PPK dari sil2020.tb_arsipuser.id_struktural_tim
     * ke sil2020.tb_arsipuser.si_opti dan silopti2026.opti_user_map.
     * - Pejabat baru dengan id_struktural_tim aktif otomatis mendapat role strukturalnya.
     * - Pejabat lama yang dicabut id_struktural_tim-nya otomatis dilepas role strukturalnya
     *   (jika tidak punya role lain, si_opti otomatis menjadi NULL -> user biasa).
     */
    public static function syncStrukturalKetuaTim(\DB\SQL $db): array {
        static $syncedInRequest = false;
        static $cachedDuplicates = array();
        if ($syncedInRequest) {
            return $cachedDuplicates;
        }
        $syncedInRequest = true;

        $map = array(
            30  => array('label' => 'Ketua Tim Keuangan',     'token' => 'ketua_tim_keuangan',     'map_role' => 'ketua_tim_keuangan', 'layanan' => 'keuangan',     'akses_opti' => 1, 'akses_po' => 1),
            31  => array('label' => 'PPK BLU',                'token' => 'ppk',                    'map_role' => 'ppk',                'layanan' => 'semua',        'akses_opti' => 0, 'akses_po' => 1),
            100 => array('label' => 'Ketua Tim Sertifikasi',  'token' => 'ketua_tim_sertifikasi',  'map_role' => 'ketua_tim',          'layanan' => 'sertifikasi',  'akses_opti' => 0, 'akses_po' => 1),
            140 => array('label' => 'Ketua Tim Pengujian',    'token' => 'ketua_tim_pengujian',    'map_role' => 'ketua_tim',          'layanan' => 'pengujian',    'akses_opti' => 0, 'akses_po' => 1),
            150 => array('label' => 'Ketua Tim Kalibrasi',    'token' => 'ketua_tim_kalibrasi',    'map_role' => 'ketua_tim',          'layanan' => 'kalibrasi',    'akses_opti' => 0, 'akses_po' => 1),
            170 => array('label' => 'Ketua Tim Selulosa',     'token' => 'ketua_tim_selulosa',     'map_role' => 'ketua_tim',          'layanan' => 'selulosa',     'akses_opti' => 1, 'akses_po' => 1),
            190 => array('label' => 'Ketua Tim Lingkungan',   'token' => 'ketua_tim_lingkungan',   'map_role' => 'ketua_tim',          'layanan' => 'lingkungan',   'akses_opti' => 1, 'akses_po' => 1),
            210 => array('label' => 'Ketua Tim Pendampingan', 'token' => 'ketua_tim_pendampingan', 'map_role' => 'ketua_tim',          'layanan' => 'pendampingan', 'akses_opti' => 0, 'akses_po' => 1),
            240 => array('label' => 'Ketua Tim Mitra',        'token' => 'ketua_tim_mitra',        'map_role' => 'ketua_tim_mitra',    'layanan' => 'mitra',        'akses_opti' => 1, 'akses_po' => 1),
        );

        try {
            $idList = implode(',', array_keys($map));
            // 1. Ambil seluruh pejabat aktif yang memegang salah satu id_struktural_tim di atas
            $holders = $db->exec(
                "SELECT id_user, nama_user, id_struktural_tim, si_opti
                 FROM sil2020.tb_arsipuser
                 WHERE id_struktural_tim IN ({$idList})
                   AND (status = 1 OR status = '1' OR status = 'aktif')"
            ) ?: array();

            $holdersByStr = array();
            foreach ($holders as $h) {
                $strId = (int)$h['id_struktural_tim'];
                $holdersByStr[$strId][(int)$h['id_user']] = $h;
            }

            foreach ($map as $strId => $cfg) {
                $token      = $cfg['token'];
                $mapRole    = $cfg['map_role'];
                $layanan    = $cfg['layanan'];
                $aksesOpti  = (int)$cfg['akses_opti'];
                $aksesPo    = (int)$cfg['akses_po'];
                $strHolders = $holdersByStr[$strId] ?? array();
                $activeIds  = array_keys($strHolders);

                // Deteksi jika lebih dari 1 pegawai aktif memegang id_struktural_tim yang sama
                if (count($strHolders) > 1) {
                    $names = array();
                    foreach ($strHolders as $hRow) {
                        $names[] = trim((string)($hRow['nama_user'] ?? ('User #' . $hRow['id_user']))) . ' (#' . (int)$hRow['id_user'] . ')';
                    }
                    $cachedDuplicates[] = array(
                        'id_struktural_tim' => $strId,
                        'label'             => $cfg['label'],
                        'count'             => count($strHolders),
                        'names_text'        => implode(', ', $names),
                    );
                }

                // A. Pastikan setiap pemegang id_struktural_tim aktif memiliki token di si_opti & baris aktif di opti_user_map
                foreach (($holdersByStr[$strId] ?? array()) as $uid => $hRow) {
                    $existingTokens = array_values(array_filter(array_map('trim', explode(',', (string)($hRow['si_opti'] ?? ''))), function ($t) {
                        return $t !== '' && strtolower($t) !== 'user';
                    }));
                    $lowerTokens = array_map('strtolower', $existingTokens);
                    if (!in_array(strtolower($token), $lowerTokens, true)) {
                        $existingTokens[] = $token;
                        $newCsv = implode(', ', $existingTokens);
                        $db->exec("UPDATE sil2020.tb_arsipuser SET si_opti = ? WHERE id_user = ?", array(1 => $newCsv, 2 => $uid));
                    }

                    $chkMap = $db->exec(
                        "SELECT id, is_active, status_tampil FROM opti_user_map WHERE id_user = ? AND role = ? AND jenis_layanan = ? LIMIT 1",
                        array(1 => $uid, 2 => $mapRole, 3 => $layanan)
                    );
                    if (empty($chkMap)) {
                        $db->exec(
                            "INSERT INTO opti_user_map (id_user, jenis_layanan, role, akses_opti, akses_po, is_active, status_tampil, created_at)
                             VALUES (?, ?, ?, ?, ?, 1, 'show', NOW())",
                            array(1 => $uid, 2 => $layanan, 3 => $mapRole, 4 => $aksesOpti, 5 => $aksesPo)
                        );
                    } elseif ((int)$chkMap[0]['is_active'] !== 1 || ($chkMap[0]['status_tampil'] ?? '') !== 'show') {
                        $db->exec(
                            "UPDATE opti_user_map SET akses_opti = ?, akses_po = ?, is_active = 1, status_tampil = 'show' WHERE id = ?",
                            array(1 => $aksesOpti, 2 => $aksesPo, 3 => (int)$chkMap[0]['id'])
                        );
                    }
                }

                // B. Cabut otomatis role struktural ini dari pejabat lama yang sudah tidak lagi memegang id_struktural_tim = $strId
                $staleUsers = $db->exec(
                    "SELECT id_user, si_opti
                     FROM sil2020.tb_arsipuser
                     WHERE FIND_IN_SET(?, REPLACE(REPLACE(COALESCE(si_opti, ''), ', ', ','), ' ,', ',')) > 0
                       AND (COALESCE(id_struktural_tim, 0) != ? OR NOT (status = 1 OR status = '1' OR status = 'aktif'))",
                    array(1 => $token, 2 => $strId)
                ) ?: array();

                foreach ($staleUsers as $su) {
                    $suId = (int)$su['id_user'];
                    $remTokens = array_values(array_filter(array_map('trim', explode(',', (string)($su['si_opti'] ?? ''))), function ($t) use ($token) {
                        return $t !== '' && strtolower($t) !== 'user' && strtolower($t) !== strtolower($token);
                    }));
                    $newVal = empty($remTokens) ? null : implode(', ', $remTokens);
                    $db->exec("UPDATE sil2020.tb_arsipuser SET si_opti = ? WHERE id_user = ?", array(1 => $newVal, 2 => $suId));
                }

                // Bersihkan juga baris opti_user_map untuk role struktural ini yang tidak lagi menjadi pemegang aktif
                if (empty($activeIds)) {
                    $db->exec(
                        "DELETE FROM opti_user_map WHERE role = ? AND jenis_layanan = ?",
                        array(1 => $mapRole, 2 => $layanan)
                    );
                } else {
                    $inPlace = implode(',', array_map('intval', $activeIds));
                    $db->exec(
                        "DELETE FROM opti_user_map WHERE role = ? AND jenis_layanan = ? AND id_user NOT IN ({$inPlace})",
                        array(1 => $mapRole, 2 => $layanan)
                    );
                }
            }
        } catch (\Throwable $e) {
            // Jangan gagalkan request jika DB sedang read-only
        }
        return $cachedDuplicates;
    }

    /**
     * Ambil seluruh daftar personil internal aktif dari master tb_arsipuser untuk dropdown pilihan pejabat
     */
    public function getAllInternalUsers(): array {
        return $this->db->exec(
            "SELECT id_user, login, nama_user, bidang, no_hp, id_struktural_tim
             FROM tb_arsipuser 
             WHERE (status = 1 OR status = '1' OR status = 'aktif') AND nama_user IS NOT NULL AND nama_user != '' AND nama_user != '--Pilih--'
             ORDER BY nama_user ASC"
        );
    }
}
