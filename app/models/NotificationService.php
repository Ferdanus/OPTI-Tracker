<?php

class NotificationService
{
    /**
     * Kirim notifikasi baru
     *
     * @param \DB\SQL $db
     * @param array $data [order_id, po_id, target_role, target_user_id, target_layanan, judul, pesan, tipe, icon, link_url, created_by, created_by_name]
     * @return int ID notifikasi yang dibuat
     */
        /**
     * Format label nomor order yang aman dan konsisten (mencegah bug Order # kosong)
     */
    public static function formatOrderLabel($order, $orderId = null): string
    {
        if (is_object($order)) {
            $noOrder = !empty($order->nomor_order) ? trim((string)$order->nomor_order) : '';
            $noReq = !empty($order->nomor_permintaan) ? trim((string)$order->nomor_permintaan) : '';
        } elseif (is_array($order)) {
            $noOrder = !empty($order['nomor_order']) ? trim((string)$order['nomor_order']) : '';
            $noReq = !empty($order['nomor_permintaan']) ? trim((string)$order['nomor_permintaan']) : '';
        } else {
            $noOrder = '';
            $noReq = '';
        }

        if (!empty($noOrder)) {
            return '#' . ltrim($noOrder, '#');
        }
        if (!empty($noReq)) {
            return $noReq;
        }
        $id = $orderId ?: (is_object($order) ? ($order->id ?? 0) : ($order['id'] ?? 0));
        return $id ? "REQ-{$id}" : 'order';
    }

    public static function send(\DB\SQL $db, array $data): int
    {
        $orderId       = !empty($data['order_id']) ? (int)$data['order_id'] : null;
        $poId          = !empty($data['po_id']) ? (int)$data['po_id'] : null;
        $targetRole    = $data['target_role'] ?? 'all';
        $targetUserId  = !empty($data['target_user_id']) ? (int)$data['target_user_id'] : null;
        $targetLayanan = $data['target_layanan'] ?? 'semua';
        $judul         = $data['judul'] ?? 'Pemberitahuan Sistem';
        $pesan         = $data['pesan'] ?? '';
        $tipe          = $data['tipe'] ?? 'info';
        $icon          = $data['icon'] ?? 'bi-bell-fill';
        $linkUrl       = $data['link_url'] ?? '/order';
        $createdBy     = !empty($data['created_by']) ? (int)$data['created_by'] : ($_SESSION['user_id'] ?? null);
        $createdByName = $data['created_by_name'] ?? ($_SESSION['nama_lengkap'] ?? 'Sistem OPTI');
        // Safeguard: Perbaiki bug "Order #" tanpa nomor atau "PIC Terpilih"
        if (!empty($orderId)) {
            // Otomatis hapus tanda kurung pada nama PT / Perusahaan / Klien (misal "(PT Dumaco Chemicals)" -> "PT Dumaco Chemicals")
            $pesan = preg_replace('/\(\s*((?:PT\.?|CV\.?|UD\.?|PO\.?|Perum|Koperasi|BUMN|Instansi|Yayasan)\b[^)]+)\)/i', '$1', $pesan);
            $pesan = preg_replace('/\(\s*(Klien|Pelanggan)\s*\)/i', '$1', $pesan);
            try {
                $rCust = $db->exec("SELECT TRIM(CONCAT(COALESCE(c.pt_cv, ''), ' ', COALESCE(c.nmcustomer, ''))) AS nama_perusahaan FROM order_layanan o LEFT JOIN tb_customer c ON o.id_customer = c.id_customer WHERE o.id = ?", [1 => $orderId]);
                if (!empty($rCust[0]['nama_perusahaan'])) {
                    $np = trim((string)$rCust[0]['nama_perusahaan']);
                    if (!empty($np)) {
                        $pesan = str_replace('(' . $np . ')', $np, $pesan);
                    }
                }
            } catch (\Throwable $eCust) {}

            if (preg_match('/Order\s*#(?![a-zA-Z0-9])/i', $pesan)) {
                try {
                    $rowO = $db->exec("SELECT nomor_order, nomor_permintaan FROM order_layanan WHERE id = ?", [1 => $orderId]);
                    if (!empty($rowO)) {
                        $fallbackLabel = !empty($rowO[0]['nomor_order']) ? ('#' . ltrim($rowO[0]['nomor_order'], '#')) : (!empty($rowO[0]['nomor_permintaan']) ? $rowO[0]['nomor_permintaan'] : "REQ-{$orderId}");
                        $pesan = preg_replace('/Order\s*#(?![a-zA-Z0-9])/i', 'order ' . $fallbackLabel, $pesan);
                    }
                } catch (\Throwable $eSafe) {}
            }
            if (strpos($pesan, 'PIC Terpilih') !== false) {
                try {
                    $tUid = $targetUserId ?: (!empty($orderId) ? (int)$db->exec("SELECT pic_proposal_id FROM order_layanan WHERE id = ?", [1 => $orderId])[0]['pic_proposal_id'] : 0);
                    if ($tUid > 0) {
                        $rowU = $db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ?", [1 => $tUid]);
                        if (!empty($rowU[0]['nama_user'])) {
                            $pesan = str_replace('PIC Terpilih', $rowU[0]['nama_user'], $pesan);
                        }
                    }
                } catch (\Throwable $eSafeU) {}
            }
        }


        // Cegah notifikasi ganda: hanya gabungkan jika notifikasi identik BELUM dibaca oleh siapa pun
        // (jika sudah ada di opti_notifikasi_user_read, mis. ajuan ulang pasca revisi, tetap buat baris baru agar muncul lagi di lonceng)
        try {
            $dup = $db->exec(
                "SELECT n.id FROM `opti_notifikasi` n
                 WHERE COALESCE(n.`order_id`, 0) = ?
                   AND COALESCE(n.`po_id`, 0) = ?
                   AND n.`target_role` = ?
                   AND COALESCE(n.`target_user_id`, 0) = ?
                   AND n.`target_layanan` = ?
                   AND n.`judul` = ?
                   AND n.`pesan` = ?
                   AND n.`is_read` = 0
                   AND NOT EXISTS (SELECT 1 FROM `opti_notifikasi_user_read` nr WHERE nr.`notifikasi_id` = n.`id`)
                 ORDER BY n.`id` DESC LIMIT 1",
                [
                    1 => (int)($orderId ?? 0),
                    2 => (int)($poId ?? 0),
                    3 => $targetRole,
                    4 => (int)($targetUserId ?? 0),
                    5 => $targetLayanan,
                    6 => $judul,
                    7 => $pesan
                ]
            );
            if (!empty($dup[0]['id'])) {
                $existingId = (int)$dup[0]['id'];
                $db->exec("UPDATE `opti_notifikasi` SET `created_at` = NOW() WHERE `id` = ?", [1 => $existingId]);
                return $existingId;
            }
        } catch (\Throwable $eDup) {}

        $sql = "INSERT INTO `opti_notifikasi` 
                (`order_id`, `po_id`, `target_role`, `target_user_id`, `target_layanan`, `judul`, `pesan`, `tipe`, `icon`, `link_url`, `created_by`, `created_by_name`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";

        $db->exec($sql, [
            $orderId,
            $poId,
            $targetRole,
            $targetUserId,
            $targetLayanan,
            $judul,
            $pesan,
            $tipe,
            $icon,
            $linkUrl,
            $createdBy,
            $createdByName
        ]);

        $notifId = (int)$db->lastInsertId();

        // Pengiriman WA otomatis saat wa_auto_send_notif=1 di config.ini:
        // - Jika wa_test_redirect_phone terisi (uji coba): alihkan SEMUA WA hanya ke nomor uji coba.
        // - Jika wa_test_redirect_phone kosong (produksi): kirim langsung ke nomor HP asli pegawai di sil2020.tb_arsipuser.
        try {
            $f3 = class_exists('\Base') ? \Base::instance() : null;
            $autoSendWa = $f3 ? in_array(strtolower(trim((string)$f3->get('wa_auto_send_notif'))), ['1', 'true', 'on'], true) : false;
            $testPhone  = $f3 ? trim((string)$f3->get('wa_test_redirect_phone')) : '';

            if ($autoSendWa && empty($data['skip_wa']) && class_exists('WhatsAppService')) {
                $actorName = WhatsAppService::resolveActorName($db, $createdBy ? (int)$createdBy : null, (string)$createdByName);
                $orderRef  = WhatsAppService::resolveOrderRef($db, $orderId ? (int)$orderId : null);

                // Resolve penerima aktif terlebih dahulu (mengecualikan pelaku aksi sendiri agar tidak kirim WA ke diri sendiri)
                $recipients = [];
                $tUid = (int)($targetUserId ?? 0);
                $actorUid = (int)($createdBy ?? 0);
                if ($tUid > 0) {
                    if ($tUid !== $actorUid) {
                        $uRow = $db->exec(
                            "SELECT id_user, nama_user, no_hp FROM sil2020.tb_arsipuser WHERE id_user = ? AND COALESCE(status, 1) = 1 AND no_hp IS NOT NULL AND TRIM(no_hp) != '' LIMIT 1",
                            [1 => $tUid]
                        );
                        if (!empty($uRow)) {
                            $recipients[] = $uRow[0];
                        }
                    }
                } elseif ($targetRole !== '' && !in_array(strtolower((string)$targetRole), ['all', 'superadmin'], true)) {
                    $recipients = WhatsAppService::resolveRoleRecipients(
                        $db,
                        (string)$targetRole,
                        (string)$targetLayanan,
                        true,
                        10,
                        $actorUid
                    );
                }

                if (!empty($recipients)) {
                    if ($testPhone !== '') {
                        $rcpName = trim((string)($recipients[0]['nama_user'] ?? '')) ?: 'Bapak/Ibu';
                        $waMsg = WhatsAppService::buildSimpleWaMessage([
                            'judul'           => $judul,
                            'pesan'           => $pesan,
                            'tindakan'        => $data['tindakan'] ?? '',
                            'created_by_name' => $actorName,
                            'order_ref'       => $orderRef,
                            'link_url'        => $linkUrl,
                        ], $rcpName);
                        WhatsAppService::SentWANotif($testPhone, $waMsg);
                    } else {
                        $sentPhones = [];
                        foreach ($recipients as $rcp) {
                            $hpNorm = WhatsAppService::normalizePhone((string)($rcp['no_hp'] ?? ''));
                            if ($hpNorm === '' || isset($sentPhones[$hpNorm])) {
                                continue;
                            }
                            $sentPhones[$hpNorm] = true;
                            $rcpName = trim((string)($rcp['nama_user'] ?? '')) ?: 'Bapak/Ibu';
                            $waMsg = WhatsAppService::buildSimpleWaMessage([
                                'judul'           => $judul,
                                'pesan'           => $pesan,
                                'tindakan'        => $data['tindakan'] ?? '',
                                'created_by_name' => $actorName,
                                'order_ref'       => $orderRef,
                                'link_url'        => $linkUrl,
                            ], $rcpName);
                            WhatsAppService::SentWANotif($hpNorm, $waMsg);
                        }
                    }
                }
            }
        } catch (\Throwable $eWaAuto) {}

        // Hook persiapan notifikasi WA (hanya masuk antrean jika kirim_wa=true & wa_notif_enabled=1 di opti_config)
        if (!empty($data['kirim_wa'])) {
            try {
                if (class_exists('WhatsAppService')) {
                    WhatsAppService::enqueueNotification($db, array_merge($data, [
                        'notif_id' => $notifId,
                        'order_id' => $orderId,
                        'pesan'    => $pesan,
                    ]));
                }
            } catch (\Throwable $eWa) {}
        }

        return $notifId;
    }

    /**
     * Build WHERE clause condition and parameters for target user / role matching
     */
    protected static function buildTargetCondition(int $userId, string $role, string $layanan = 'semua'): array
    {
        if ($role === 'superadmin') {
            // Superadmin tidak menerima notifikasi operasional karena bukan pihak yang dituju dalam alur layanan
            return ['1=0', []];
        }

        $params = [];
        $conditions = [];

        // 1. Direct user target (e.g. PIC Proposal, specific assignee)
        if ($userId > 0) {
            $conditions[] = "n.target_user_id = ?";
            $params[] = $userId;
        }

        // 2. Role-based matching (only when target_user_id IS NULL or 0)
        $roleMatch = [];
        $layananNorm = strtolower(trim($layanan));
        $isKetuaTimMitra = ($role === 'ketua_tim_mitra') || ($role === 'ketua_tim' && $layananNorm === 'mitra');
        $isSubTimMitra = in_array($role, ['tim_mitra_industri', 'admin_order', 'tim_mitra', 'mitra'], true);
        $isKeuangan = in_array($role, ['ketua_tim_keuangan', 'keuangan'], true) || ($role === 'ketua_tim' && $layananNorm === 'keuangan');
        $isHumasKontrak = in_array($role, ['humas', 'admin_kontrak'], true);
        $isPjtLingkungan = ($role === 'pjt_lingkungan') || ($role === 'pjt' && $layananNorm === 'lingkungan');
        $isKepalaLabLingkungan = ($role === 'kepala_lab_lingkungan') || ($role === 'kepala_lab' && $layananNorm === 'lingkungan');

        if ($isKetuaTimMitra) {
            // Notifikasi role Tim Mitra hanya masuk ke Ketua Tim Mitra
            $roleMatch[] = "n.target_role IN ('ketua_tim_mitra', 'tim_mitra_industri', 'admin_order', 'tim_mitra', 'mitra', 'all')";
        } elseif ($isSubTimMitra) {
            // Sub tim kerja Mitra tidak menerima notifikasi role Mitra (hanya 'all' atau target_user_id langsung)
            $roleMatch[] = "n.target_role = 'all'";
        } elseif ($isKeuangan) {
            $roleMatch[] = "n.target_role IN ('ketua_tim_keuangan', 'keuangan', 'all')";
        } elseif ($isHumasKontrak) {
            $roleMatch[] = "n.target_role IN ('humas', 'admin_kontrak', 'all')";
        } elseif ($isPjtLingkungan) {
            $roleMatch[] = "n.target_role IN ('pjt_lingkungan', 'pjt', 'all')";
        } elseif ($isKepalaLabLingkungan) {
            $roleMatch[] = "(n.target_role IN ('kepala_lab_lingkungan', 'kepala_lab', 'all') OR (n.target_role = 'ketua_tim' AND (n.target_layanan = 'semua' OR n.target_layanan = 'lingkungan')))";
        } elseif ($role === 'ketua_tim') {
            $roleMatch[] = "n.target_role IN ('ketua_tim', 'all')";
        } elseif (in_array($role, ['tim_kerja', 'tim_kerja_selulosa', 'tim_kerja_lingkungan', 'tim_kerja_pengujian', 'tim_kerja_sertifikasi', 'tim_kerja_pendampingan'], true)) {
            $roleMatch[] = "(n.target_role IN ('tim_kerja', 'all') OR n.target_role = ?)";
            $params[] = $role;
        } else {
            $roleMatch[] = "(n.target_role = ? OR n.target_role = 'all')";
            $params[] = $role;
        }

        $roleSql = implode(' OR ', $roleMatch);

        // Filter layanan untuk SEMUA ketua_tim & tim_kerja yang memiliki divisi/layanan spesifik
        // (kecuali ketua_tim layanan mitra/keuangan yang sudah ditangani di atas)
        if (!$isKetuaTimMitra && !$isKeuangan
            && in_array($role, ['ketua_tim', 'tim_kerja', 'tim_kerja_selulosa', 'tim_kerja_lingkungan', 'tim_kerja_pengujian', 'tim_kerja_sertifikasi', 'tim_kerja_pendampingan'], true)
            && $layananNorm !== '' && $layananNorm !== 'semua'
        ) {
            if (in_array($layananNorm, ['selulosa', 'lingkungan'], true)) {
                $roleSql = "({$roleSql}) AND (n.target_layanan = 'semua' OR n.target_layanan = ? OR n.target_layanan = 'belum_ditentukan' OR n.target_layanan IS NULL OR n.target_layanan = '')";
            } else {
                $roleSql = "({$roleSql}) AND (n.target_layanan = 'semua' OR n.target_layanan = ?)";
            }
            $params[] = $layananNorm;
        }

        // Pada notifikasi berbasis role (bukan direct target_user_id), pelaku aksi sendiri tidak perlu menerima self-notification
        $notSelfSql = '';
        if ($userId > 0) {
            $notSelfSql = " AND (n.created_by IS NULL OR n.created_by != ?)";
            $params[] = $userId;
        }

        $conditions[] = "((n.target_user_id IS NULL OR n.target_user_id = 0) AND ({$roleSql}){$notSelfSql})";

        $fullCondition = "(" . implode(' OR ', $conditions) . ")";
        return [$fullCondition, $params];
    }

    /**
     * Ambil daftar notifikasi untuk user yang sedang login
     */
    public static function getUserNotifications(\DB\SQL $db, int $userId, string $role, string $layanan = 'semua', int $limit = 15, string $search = '', bool $unreadOnly = false): array
    {
        list($whereClause, $targetParams) = self::buildTargetCondition($userId, $role, $layanan);

        $params = [$userId];
        $params = array_merge($params, $targetParams);

        $unreadSql = '';
        if ($unreadOnly) {
            $unreadSql = " AND (nr.id IS NULL AND (n.target_user_id != {$userId} OR n.target_user_id IS NULL OR n.is_read = 0))";
        }

        $searchSql = '';
        if (!empty(trim($search))) {
            $searchSql = " AND (n.judul LIKE ? OR n.pesan LIKE ? OR n.created_by_name LIKE ?)";
            $keyword = '%' . trim($search) . '%';
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
        }

        $sql = "SELECT n.*, 
                       COALESCE(nr.read_at, n.read_at) AS user_read_at,
                       CASE 
                           WHEN nr.id IS NOT NULL THEN 1 
                           WHEN n.target_user_id = {$userId} AND n.is_read = 1 THEN 1 
                           ELSE 0 
                       END AS is_read
                FROM `opti_notifikasi` n
                LEFT JOIN `opti_notifikasi_user_read` nr ON nr.notifikasi_id = n.id AND nr.user_id = ?
                WHERE {$whereClause}{$unreadSql}{$searchSql} 
                ORDER BY n.created_at DESC, n.id DESC 
                LIMIT " . (int)$limit;

        $rows = $db->exec($sql, $params);
        foreach ($rows as &$r) {
            $r['time_ago'] = self::timeAgo($r['created_at']);
        }
        unset($r);

        return $rows;
    }

    /**
     * Hitung jumlah notifikasi belum dibaca (unread count)
     */
    public static function getUnreadCount(\DB\SQL $db, int $userId, string $role, string $layanan = 'semua'): int
    {
        list($whereClause, $targetParams) = self::buildTargetCondition($userId, $role, $layanan);
        $params = [$userId];
        $params = array_merge($params, $targetParams);

        $sql = "SELECT COUNT(*) as c 
                FROM `opti_notifikasi` n
                LEFT JOIN `opti_notifikasi_user_read` nr ON nr.notifikasi_id = n.id AND nr.user_id = ?
                WHERE {$whereClause} 
                  AND (nr.id IS NULL AND (n.target_user_id != {$userId} OR n.target_user_id IS NULL OR n.is_read = 0))";

        $res = $db->exec($sql, $params);
        return (int)($res[0]['c'] ?? 0);
    }

    /**
     * Tandai satu notifikasi sebagai sudah dibaca per user
     */
    public static function markAsRead(\DB\SQL $db, int $notifId, int $userId = 0): bool
    {
        if ($notifId <= 0) {
            return false;
        }
        if ($userId > 0) {
            $db->exec(
                "INSERT INTO `opti_notifikasi_user_read` (`notifikasi_id`, `user_id`, `read_at`)
                 VALUES (?, ?, NOW())
                 ON DUPLICATE KEY UPDATE read_at = read_at",
                [$notifId, $userId]
            );
            // Hanya ubah flag is_read global pada baris opti_notifikasi jika notifikasi memang ditujukan langsung ke user ini
            $db->exec(
                "UPDATE `opti_notifikasi` SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND target_user_id = ?",
                [$notifId, $userId]
            );
        } else {
            $db->exec("UPDATE `opti_notifikasi` SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ?", [$notifId]);
        }
        return true;
    }

    /**
     * Tandai seluruh notifikasi belum dibaca milik user saat ini yang terkait dengan suatu order sebagai sudah dibaca.
     * Dipanggil saat user membuka halaman detail order atau menyelesaikan aksi/tugas pada order tersebut.
     */
    public static function markOrderAsRead(\DB\SQL $db, int $orderId, int $userId, string $role, string $layanan = 'semua'): int
    {
        if ($orderId <= 0 || $userId <= 0) {
            return 0;
        }
        try {
            list($whereClause, $targetParams) = self::buildTargetCondition($userId, $role, $layanan);
            $params = [$userId];
            $params = array_merge($params, $targetParams);
            $params[] = $orderId;
            $params[] = '/order/' . $orderId;
            $params[] = '/order/' . $orderId . '#%';
            $params[] = '/order/' . $orderId . '?%';
            $params[] = '/order/' . $orderId . '/%';

            $sql = "SELECT n.id
                    FROM `opti_notifikasi` n
                    LEFT JOIN `opti_notifikasi_user_read` nr ON nr.notifikasi_id = n.id AND nr.user_id = ?
                    WHERE {$whereClause}
                      AND (nr.id IS NULL AND (n.target_user_id != {$userId} OR n.target_user_id IS NULL OR n.is_read = 0))
                      AND (n.order_id = ? OR n.link_url = ? OR n.link_url LIKE ? OR n.link_url LIKE ? OR n.link_url LIKE ?)";

            $rows = $db->exec($sql, $params);
            $count = 0;
            foreach ($rows as $row) {
                $nid = (int)($row['id'] ?? 0);
                if ($nid > 0) {
                    self::markAsRead($db, $nid, $userId);
                    $count++;
                }
            }
            return $count;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Tandai semua notifikasi untuk peran saat ini sebagai sudah dibaca
     */
    public static function markAllAsRead(\DB\SQL $db, int $userId, string $role, string $layanan = 'semua'): bool
    {
        $notifs = self::getUserNotifications($db, $userId, $role, $layanan, 500, '', true);
        foreach ($notifs as $n) {
            self::markAsRead($db, (int)$n['id'], $userId);
        }
        return true;
    }

    /**
     * Format waktu relatif Bahasa Indonesia
     */
    public static function timeAgo(string $datetime): string
    {
        $time = strtotime($datetime);
        $diff = time() - $time;

        if ($diff < 60) {
            return 'Baru saja';
        }
        $minutes = round($diff / 60);
        if ($minutes < 60) {
            return $minutes . ' menit lalu';
        }
        $hours = round($diff / 3600);
        if ($hours < 24) {
            return $hours . ' jam lalu';
        }
        $days = round($diff / 86400);
        if ($days < 7) {
            return $days . ' hari lalu';
        }
        return date('d M Y, H:i', $time);
    }

    /**
     * Pembayaran dicatat: Humas (dan Admin PKS) SELALU diberi tahu, termin berapa pun, termasuk lunas dan Surat Kesanggupan Bayar.
     * Terpisah dari notifikasi Ketua Tim (yang hanya terkirim saat lunas / Termin + SKB). Pelengkap: tidak pernah menggagalkan penyimpanan pembayaran.
     * $lunas: true = order lunas, false = belum lunas, null = tidak diketahui (teks netral).
     */
    public static function kabariHumasPembayaran(\DB\SQL $db, int $orderId, int $terminKe, float $jumlah, $lunas = null, bool $kesanggupan = false, $userId = null, string $actor = 'Bagian Keuangan'): void
    {
        try {
            if ($orderId <= 0) { return; }
            $r = $db->exec("SELECT o.nomor_order, o.nomor_permintaan, TRIM(CONCAT(COALESCE(c.pt_cv, ''), ' ', COALESCE(c.nmcustomer, ''))) AS nama_perusahaan FROM order_layanan o LEFT JOIN tb_customer c ON o.id_customer = c.id_customer WHERE o.id = ?", [1 => $orderId]);
            $o = !empty($r) ? $r[0] : [];
            $label = self::formatOrderLabel($o, $orderId);
            $pt = !empty($o['nama_perusahaan']) ? trim((string)$o['nama_perusahaan']) : 'Klien';
            $nominal = 'Rp ' . number_format($jumlah, 0, ',', '.');
            if ($kesanggupan) {
                $judul = 'Kesanggupan Bayar Dicatat';
                $pesan = "Order {$label} ({$pt}) dicatat dengan Surat Kesanggupan Bayar.";
                $tipe = 'info';
            } elseif ($lunas === true) {
                $judul = 'Pembayaran Lunas';
                $pesan = $terminKe > 0
                    ? "Order {$label} ({$pt}) sudah lunas. Pembayaran terakhir: Termin {$terminKe} {$nominal}."
                    : "Order {$label} ({$pt}) sudah lunas.";
                $tipe = 'success';
            } else {
                $judul = 'Pembayaran Termin ' . $terminKe . ' Dicatat';
                $pesan = "Order {$label} ({$pt}): Termin {$terminKe} {$nominal} sudah dicatat Keuangan" . ($lunas === false ? ', belum lunas.' : '.');
                $tipe = 'info';
            }
            self::send($db, [
                'order_id'        => $orderId,
                'target_role'     => 'humas',
                'target_layanan'  => 'semua',
                'judul'           => $judul,
                'pesan'           => $pesan,
                'tipe'            => $tipe,
                'icon'            => 'bi-cash-coin',
                'link_url'        => "/order/{$orderId}",
                'created_by'      => !empty($userId) ? (int)$userId : null,
                'created_by_name' => $actor
            ]);
        } catch (\Throwable $e) {
            error_log('[notif_humas_bayar] ' . $e->getMessage());
        }
    }
}
