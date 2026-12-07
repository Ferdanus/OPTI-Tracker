<?php

/**
 * Model StageAudit
 * Mengelola audit waktu dan petugas untuk setiap tahapan siklus Order Layanan (Tahap 1 - 8)
 * Aturan: FIRST TIME ONLY (Waktu pertama kali dikirim dan pertama kali dibaca tidak berubah walau data diedit ulang)
 */
class StageAudit {

    public static function getStageNames(): array {
        return [
            1 => 'Surat Masuk & Profil Pelanggan',
            2 => 'Formulir Permintaan Pelayanan Jasa (F.PJT-08-01/02)',
            3 => 'Kaji Kelayakan Teknis Layanan',
            4 => 'Proposal Teknis',
            5 => 'Surat Penawaran Biaya Resmi',
            6 => 'Kontrak Perjanjian Kerja Sama (PKS)',
            7 => 'Konfirmasi Pembayaran & Verifikasi Keuangan',
            8 => 'Aktivasi Titik Awal & Jadwal SPM',
            9 => 'Petunjuk Operasional (PO)',
            10 => 'Laporan Akhir',
            11 => 'Berita Acara Serah Terima (BAST)'
        ];
    }

    /**
     * Pastikan tabel opti_stage_audit tersedia di database
     */
    public static function ensureTable(\DB\SQL $db): void {
        static $checked = false;
        if ($checked) return;
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS opti_stage_audit (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                tahap TINYINT NOT NULL,
                nama_tahap VARCHAR(100) NOT NULL,
                waktu_kirim DATETIME NULL,
                pengirim_id INT NULL,
                pengirim_nama VARCHAR(150) NULL,
                pengirim_role VARCHAR(50) NULL,
                waktu_dibaca DATETIME NULL,
                dibaca_id INT NULL,
                dibaca_nama VARCHAR(150) NULL,
                dibaca_role VARCHAR(50) NULL,
                waktu_disetujui DATETIME NULL,
                disetujui_id INT NULL,
                disetujui_nama VARCHAR(150) NULL,
                disetujui_role VARCHAR(50) NULL,
                keterangan VARCHAR(255) NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uk_order_tahap (order_id, tahap),
                KEY idx_order_id (order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

            // Pastikan kolom waktu_disetujui ada jika tabel dibuat dari versi sebelumnya
            $cols = $db->exec("SHOW COLUMNS FROM opti_stage_audit LIKE 'waktu_disetujui'");
            if (empty($cols)) {
                $db->exec("ALTER TABLE opti_stage_audit 
                    ADD COLUMN waktu_disetujui DATETIME NULL AFTER dibaca_role,
                    ADD COLUMN disetujui_id INT NULL AFTER waktu_disetujui,
                    ADD COLUMN disetujui_nama VARCHAR(150) NULL AFTER disetujui_id,
                    ADD COLUMN disetujui_role VARCHAR(50) NULL AFTER disetujui_nama");
            }
            $checked = true;
        } catch (\Exception $e) {}
    }

    /**
     * Catat Waktu dan Pengirim saat tahapan diproses / dikirim
     * Prinsip: FIRST TIME ONLY. Jika waktu_kirim sudah ada, tidak akan ditimpa saat user edit data.
     */
    public static function recordKirim(\DB\SQL $db, int $orderId, int $tahap, string $namaTahap = '', ?int $userId = null, string $userNama = '', string $userRole = '', ?string $waktuKirim = null, string $keterangan = ''): bool {
        if ($orderId <= 0 || $tahap <= 0) return false;
        self::ensureTable($db);

        $stageNames = self::getStageNames();
        if (empty($namaTahap)) {
            $namaTahap = $stageNames[$tahap] ?? ('Tahap ' . $tahap);
        }

        $now = $waktuKirim ?: date('Y-m-d H:i:s');

        try {
            $existing = $db->exec(
                "SELECT id, waktu_kirim, waktu_dibaca FROM opti_stage_audit WHERE order_id = ? AND tahap = ?",
                [1 => $orderId, 2 => $tahap]
            );

            if (!empty($existing)) {
                // FIRST TIME ONLY: Jangan overwrite jika sudah ada waktu kirim valid
                // (Kecuali jika sebelumnya hanya berisi tanggal dummy 00:00:00 dan sekarang tersedia timestamp jam lengkap)
                $curWaktu = $existing[0]['waktu_kirim'] ?? '';
                $curDibaca = $existing[0]['waktu_dibaca'] ?? '';
                $isMidnight = (strpos($curWaktu, '00:00:00') !== false);
                $newHasTime = (strpos($now, '00:00:00') === false);

                if (empty($curWaktu) || ($isMidnight && $newHasTime)) {
                    // Logika Konsistensi Waktu: Jika user memproses sebelum ada status dibaca,
                    // atau waktu dibaca lebih baru dari waktu kirim, sinkronkan waktu dibaca = waktu kirim
                    $shouldSyncDibaca = empty($curDibaca) || (!empty($curDibaca) && strtotime($curDibaca) > strtotime($now));
                    
                    if ($shouldSyncDibaca) {
                        $db->exec(
                            "UPDATE opti_stage_audit SET waktu_kirim = ?, pengirim_id = ?, pengirim_nama = ?, pengirim_role = ?, keterangan = ?, waktu_dibaca = ?, dibaca_id = ?, dibaca_nama = ?, dibaca_role = ? WHERE id = ?",
                            [
                                1 => $now,
                                2 => $userId ?: null,
                                3 => $userNama,
                                4 => $userRole,
                                5 => $keterangan,
                                6 => $now,
                                7 => $userId ?: null,
                                8 => $userNama,
                                9 => $userRole,
                                10 => (int)$existing[0]['id']
                            ]
                        );
                    } else {
                        $db->exec(
                            "UPDATE opti_stage_audit SET waktu_kirim = ?, pengirim_id = ?, pengirim_nama = ?, pengirim_role = ?, keterangan = ? WHERE id = ?",
                            [
                                1 => $now,
                                2 => $userId ?: null,
                                3 => $userNama,
                                4 => $userRole,
                                5 => $keterangan,
                                6 => (int)$existing[0]['id']
                            ]
                        );
                    }
                }
            } else {
                // Saat insert kirim baru: Otomatis user yang memproses sudah membaca tahapan ini
                $db->exec(
                    "INSERT INTO opti_stage_audit (order_id, tahap, nama_tahap, waktu_kirim, pengirim_id, pengirim_nama, pengirim_role, keterangan, waktu_dibaca, dibaca_id, dibaca_nama, dibaca_role, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        1 => $orderId,
                        2 => $tahap,
                        3 => $namaTahap,
                        4 => $now,
                        5 => $userId ?: null,
                        6 => $userNama,
                        7 => $userRole,
                        8 => $keterangan,
                        9 => $now,
                        10 => $userId ?: null,
                        11 => $userNama,
                        12 => $userRole,
                        13 => $now
                    ]
                );
            }
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Catat Waktu dan Petugas saat tahapan dibuka / dibaca pertama kali
     * Prinsip: FIRST TIME ONLY. Jika waktu_dibaca sudah ada, tidak akan ditimpa.
     */
    public static function recordDibaca(\DB\SQL $db, int $orderId, int $tahap, ?int $userId = null, string $userNama = '', string $userRole = '', ?string $waktuDibaca = null): bool {
        if ($orderId <= 0 || $tahap <= 0) return false;
        self::ensureTable($db);

        $now = $waktuDibaca ?: date('Y-m-d H:i:s');

        try {
            $existing = $db->exec(
                "SELECT id, waktu_dibaca FROM opti_stage_audit WHERE order_id = ? AND tahap = ?",
                [1 => $orderId, 2 => $tahap]
            );

            if (!empty($existing)) {
                // FIRST TIME ONLY: Jangan overwrite jika sudah ada waktu dibaca
                if (empty($existing[0]['waktu_dibaca'])) {
                    $db->exec(
                        "UPDATE opti_stage_audit SET waktu_dibaca = ?, dibaca_id = ?, dibaca_nama = ?, dibaca_role = ? WHERE id = ?",
                        [
                            1 => $now,
                            2 => $userId ?: null,
                            3 => $userNama,
                            4 => $userRole,
                            5 => (int)$existing[0]['id']
                        ]
                    );
                }
            } else {
                $stageNames = self::getStageNames();
                $namaTahap = $stageNames[$tahap] ?? ('Tahap ' . $tahap);
                $db->exec(
                    "INSERT INTO opti_stage_audit (order_id, tahap, nama_tahap, waktu_dibaca, dibaca_id, dibaca_nama, dibaca_role, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        1 => $orderId,
                        2 => $tahap,
                        3 => $namaTahap,
                        4 => $now,
                        5 => $userId ?: null,
                        6 => $userNama,
                        7 => $userRole,
                        8 => $now
                    ]
                );
            }
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Catat Waktu dan Petugas saat tahapan disetujui / diperiksa (terutama Tahap 4 oleh Ketua Tim)
     * Prinsip: FIRST TIME ONLY.
     */
    public static function recordDisetujui(\DB\SQL $db, int $orderId, int $tahap, ?int $userId = null, string $userNama = '', string $userRole = '', ?string $waktuDisetujui = null): bool {
        if ($orderId <= 0 || $tahap <= 0) return false;
        self::ensureTable($db);

        $now = $waktuDisetujui ?: date('Y-m-d H:i:s');

        try {
            $existing = $db->exec(
                "SELECT id, waktu_disetujui FROM opti_stage_audit WHERE order_id = ? AND tahap = ?",
                [1 => $orderId, 2 => $tahap]
            );

            if (!empty($existing)) {
                if (empty($existing[0]['waktu_disetujui'])) {
                    $db->exec(
                        "UPDATE opti_stage_audit SET waktu_disetujui = ?, disetujui_id = ?, disetujui_nama = ?, disetujui_role = ? WHERE id = ?",
                        [
                            1 => $now,
                            2 => $userId ?: null,
                            3 => $userNama,
                            4 => $userRole,
                            5 => (int)$existing[0]['id']
                        ]
                    );
                }
            } else {
                $stageNames = self::getStageNames();
                $namaTahap = $stageNames[$tahap] ?? ('Tahap ' . $tahap);
                $db->exec(
                    "INSERT INTO opti_stage_audit (order_id, tahap, nama_tahap, waktu_disetujui, disetujui_id, disetujui_nama, disetujui_role, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        1 => $orderId,
                        2 => $tahap,
                        3 => $namaTahap,
                        4 => $now,
                        5 => $userId ?: null,
                        6 => $userNama,
                        7 => $userRole,
                        8 => $now
                    ]
                );
            }
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Ambil seluruh data audit waktu per tahapan untuk order tertentu
     * Dilengkapi auto-backfill cerdas untuk order lama/data eksisting yang belum masuk tabel audit
     */
    public static function getAuditByOrder(\DB\SQL $db, int $orderId, array $order = [], array $extra = []): array {
        $result = [];
        for ($i = 1; $i <= 9; $i++) {
            $result[$i] = [
                'tahap'          => $i,
                'nama_tahap'     => self::getStageNames()[$i] ?? ('Tahap ' . $i),
                'waktu_kirim'    => null,
                'pengirim_nama'  => null,
                'pengirim_role'  => null,
                'waktu_dibaca'   => null,
                'dibaca_nama'    => null,
                'dibaca_role'    => null,
                'waktu_disetujui'=> null,
                'disetujui_nama' => null,
                'disetujui_role' => null,
                'keterangan'     => null
            ];
        }

        if ($orderId <= 0) return $result;
        self::ensureTable($db);

        try {
            $rows = $db->exec(
                "SELECT * FROM opti_stage_audit WHERE order_id = ? ORDER BY tahap ASC",
                [1 => $orderId]
            );

            foreach ($rows as $row) {
                $t = (int)$row['tahap'];
                if (isset($result[$t])) {
                    $result[$t] = array_merge($result[$t], $row);
                }
            }

            // AUTO-BACKFILL UNTUK DATA EKSISTING (Agar order lama tetap memiliki jejak waktu kirim)
            if (!empty($order)) {
                // Tahap 1: Surat Masuk Resmi
                if (empty($result[1]['waktu_kirim']) || strpos($result[1]['waktu_kirim'], '00:00:00') !== false) {
                    $tglKirim1 = !empty($order['tanggal_klaim']) 
                        ? $order['tanggal_klaim'] 
                        : (!empty($order['created_at']) 
                            ? $order['created_at'] 
                            : date('Y-m-d H:i:s'));
                    $pengirim1 = !empty($order['nama_pengklaim']) ? $order['nama_pengklaim'] : 'Tim Mitra';

                    self::recordKirim($db, $orderId, 1, self::getStageNames()[1], (int)($order['diklaim_oleh'] ?? 0), $pengirim1, 'Tim Mitra', $tglKirim1, 'Registrasi & Klaim Permohonan Masuk');
                    $result[1]['waktu_kirim']   = $tglKirim1;
                    $result[1]['pengirim_nama'] = $pengirim1;
                    $result[1]['pengirim_role'] = 'Tim Mitra';
                }

                // Tahap 2: Formulir Permintaan Pelayanan Jasa
                $isTahap2Submitted = !in_array($order['status'] ?? '', ['permintaan_masuk', 'draft_disimpan', 'draft']);
                if ($isTahap2Submitted) {
                    $divisi = ($order['jenis_layanan_opti'] ?? '') === 'lingkungan' ? 'Ka. Tim Lingkungan' : 'Ka. Tim Selulosa';
                    if (empty($result[2]['waktu_kirim'])) {
                        $tglKirim2 = !empty($extra['penawaran']['created_at']) ? $extra['penawaran']['created_at'] : $order['created_at'];
                        $pengirim2 = !empty($extra['penawaran']['pembuat_nama']) ? $extra['penawaran']['pembuat_nama'] : ($order['nama_pengklaim'] ?: 'Tim Mitra');

                        self::recordKirim($db, $orderId, 2, self::getStageNames()[2], (int)($extra['penawaran']['dibuat_oleh'] ?? ($order['diklaim_oleh'] ?? 0)), $pengirim2, 'Tim Mitra', $tglKirim2, 'Diteruskan ke ' . $divisi);
                        $result[2]['waktu_kirim']   = $tglKirim2;
                        $result[2]['pengirim_nama'] = $pengirim2;
                        $result[2]['pengirim_role'] = 'Tim Mitra';
                    }
                }

                // Tahap 3: Kaji Kelayakan Teknis
                if (empty($result[3]['waktu_kirim']) && !empty($extra['tinjauan']) && empty($extra['tinjauan']['is_draft'])) {
                    $tglKirim3 = !empty($extra['tinjauan']['created_at']) ? $extra['tinjauan']['created_at'] : (!empty($extra['tinjauan']['tanggal_tinjauan']) ? ($extra['tinjauan']['tanggal_tinjauan'] . ' ' . date('H:i:s')) : $order['created_at']);
                    $pengirim3 = !empty($extra['tinjauan']['peninjau_nama']) ? $extra['tinjauan']['peninjau_nama'] : 'Ketua Tim OPTI';

                    self::recordKirim($db, $orderId, 3, self::getStageNames()[3], (int)($extra['tinjauan']['ditinjau_oleh'] ?? 0), $pengirim3, 'Ketua Tim OPTI', $tglKirim3, 'Kaji Kelayakan Ditetapkan');
                    $result[3]['waktu_kirim']   = $tglKirim3;
                    $result[3]['pengirim_nama'] = $pengirim3;
                    $result[3]['pengirim_role'] = 'Ketua Tim OPTI';
                }

                // Tahap 4: Proposal Teknis / Parameter Tarif (Hanya jika Kaji Kelayakan Tahap 3 sudah disetujui & data proposal/kalkulasi ada & bukan draft)
                $tinjauanLayak = (!empty($extra['tinjauan']) && empty($extra['tinjauan']['is_draft']) && ($extra['tinjauan']['keputusan'] ?? '') === 'dapat_dilaksanakan') || (($order['status_tinjauan'] ?? '') === 'layak');
                $hasDataTahap4 = !empty($extra['proposal']['diajukan_at']) || !empty($extra['penawaran']) || in_array($order['status_proposal_biaya'] ?? '', ['menunggu_approval', 'siap_penawaran', 'disetujui']);

                if ($tinjauanLayak && $hasDataTahap4) {
                    $tglKirim4 = !empty($extra['proposal']['diajukan_at']) ? $extra['proposal']['diajukan_at'] : (!empty($extra['proposal']['created_at']) ? $extra['proposal']['created_at'] : (!empty($order['updated_at']) ? $order['updated_at'] : $order['created_at']));
                    
                    // Prioritas pengirim: PIC proposal -> user pengisi dari log aktivitas -> pengklaim order -> fallback dinamis
                    $pengirim4 = !empty($extra['proposal']['pic_nama']) ? $extra['proposal']['pic_nama'] : ($order['pic_proposal_nama'] ?? '');
                    $pengirimRole4 = 'PIC Teknis';
                    $pengirimId4   = (int)($extra['proposal']['pic_penyusun_id'] ?? ($order['pic_proposal_id'] ?? 0));

                    if (empty($pengirim4)) {
                        $logUser = $db->exec(
                            "SELECT user_id, user_nama, user_role FROM opti_activity_log 
                             WHERE order_id = ? AND modul IN ('kalkulasi_lingkungan', 'proposal') AND aksi IN ('simpan_kalkulasi', 'ajukan_kalkulasi', 'simpan_proposal', 'ajukan_ke_ketua', 'melihat_tahap_4')
                             ORDER BY id DESC LIMIT 1",
                            [1 => $orderId]
                        );
                        if (!empty($logUser) && !empty($logUser[0]['user_nama'])) {
                            $pengirim4 = $logUser[0]['user_nama'];
                            $pengirimId4 = (int)$logUser[0]['user_id'];
                            $pengirimRole4 = !empty($logUser[0]['user_role']) ? ucfirst($logUser[0]['user_role']) : 'Petugas';
                        } elseif (!empty($order['nama_pengklaim'])) {
                            $pengirim4 = $order['nama_pengklaim'];
                            $pengirimId4 = (int)($order['diklaim_oleh'] ?? 0);
                            $pengirimRole4 = 'Tim Mitra';
                        } else {
                            $pengirim4 = 'Petugas Layanan';
                            $pengirimRole4 = 'Petugas';
                        }
                    }

                    $tglAcc4   = !empty($extra['proposal']['disetujui_ketua_at']) ? $extra['proposal']['disetujui_ketua_at'] : null;

                    if (empty($result[4]['waktu_kirim']) || $result[4]['pengirim_nama'] === 'PIC Teknis') {
                        $existingAudit4 = $db->exec("SELECT id FROM opti_stage_audit WHERE order_id = ? AND tahap = 4", [1 => $orderId]);
                        if (!empty($existingAudit4)) {
                            $db->exec("UPDATE opti_stage_audit SET pengirim_id = ?, pengirim_nama = ?, pengirim_role = ? WHERE id = ?", [
                                1 => $pengirimId4 ?: null,
                                2 => $pengirim4,
                                3 => $pengirimRole4,
                                4 => (int)$existingAudit4[0]['id']
                            ]);
                        } else {
                            self::recordKirim($db, $orderId, 4, self::getStageNames()[4], $pengirimId4, $pengirim4, $pengirimRole4, $tglKirim4, 'Proposal / Tarif Disusun');
                        }
                        $result[4]['waktu_kirim']   = $tglKirim4;
                        $result[4]['pengirim_nama'] = $pengirim4;
                        $result[4]['pengirim_role'] = $pengirimRole4;
                    }

                    if ($tglAcc4 && empty($result[4]['waktu_disetujui'])) {
                        self::recordDisetujui($db, $orderId, 4, null, 'Ketua Tim OPTI', 'Ketua Tim', $tglAcc4);
                        $result[4]['waktu_disetujui'] = $tglAcc4;
                        $result[4]['disetujui_nama']  = 'Ketua Tim OPTI';
                        $result[4]['disetujui_role']  = 'Ketua Tim';
                    }
                }

                // Tahap 5: Surat Penawaran Biaya
                if ((empty($result[5]['waktu_kirim']) || strpos($result[5]['waktu_kirim'], '00:00:00') !== false) && !empty($extra['penawaran']) && !empty($extra['penawaran']['nomor_surat'])) {
                    $tglKirim5 = !empty($extra['penawaran']['created_at']) ? $extra['penawaran']['created_at'] : (!empty($extra['penawaran']['tanggal_surat']) ? ($extra['penawaran']['tanggal_surat'] . ' ' . date('H:i:s')) : date('Y-m-d H:i:s'));
                    $pengirim5 = !empty($extra['penawaran']['pembuat_nama']) ? $extra['penawaran']['pembuat_nama'] : 'Tim Mitra';

                    self::recordKirim($db, $orderId, 5, self::getStageNames()[5], (int)($extra['penawaran']['dibuat_oleh'] ?? 0), $pengirim5, 'Tim Mitra', $tglKirim5, 'Surat Penawaran Resmi Terbit');
                    $result[5]['waktu_kirim']   = $tglKirim5;
                    $result[5]['pengirim_nama'] = $pengirim5;
                    $result[5]['pengirim_role'] = 'Tim Mitra';
                }

                $isPenawaranDeal = (!empty($extra['penawaran']) && ($extra['penawaran']['status'] ?? '') !== 'draft' && ($extra['penawaran']['status_respon_klien'] ?? '') === 'deal') || (($order['status_penawaran'] ?? '') === 'deal') || (($order['status'] ?? '') === 'penawaran_deal');
                if (empty($result[5]['waktu_disetujui']) && $isPenawaranDeal) {
                    $tglDeal5 = !empty($extra['penawaran']['disetujui_klien_at']) ? $extra['penawaran']['disetujui_klien_at'] : (!empty($extra['penawaran']['updated_at']) ? $extra['penawaran']['updated_at'] : (!empty($result[5]['waktu_kirim']) ? $result[5]['waktu_kirim'] : date('Y-m-d H:i:s')));
                    self::recordDisetujui($db, $orderId, 5, null, 'Pelanggan / Klien', 'Pelanggan', $tglDeal5);
                    $result[5]['waktu_disetujui'] = $tglDeal5;
                    $result[5]['disetujui_nama']  = 'Pelanggan / Klien';
                    $result[5]['disetujui_role']  = 'Pelanggan';
                }

                // Tahap 6: Pembayaran
                if (empty($result[6]['waktu_kirim']) && (!empty($extra['riwayat_bayar']) || ($order['status_keuangan'] ?? '') === 'lunas')) {
                    $firstBayar = !empty($extra['riwayat_bayar']) ? $extra['riwayat_bayar'][0] : [];
                    $tglKirim6  = !empty($firstBayar['created_at']) ? $firstBayar['created_at'] : (!empty($firstBayar['tanggal_pembayaran']) ? ($firstBayar['tanggal_pembayaran'] . ' ' . date('H:i:s')) : $order['created_at']);
                    $pengirim6  = !empty($firstBayar['verifikator_nama']) ? $firstBayar['verifikator_nama'] : 'Bagian Keuangan';

                    self::recordKirim($db, $orderId, 6, self::getStageNames()[6], (int)($firstBayar['dikonfirmasi_oleh'] ?? 0), $pengirim6, 'Keuangan', $tglKirim6, 'Pembayaran Diverifikasi Lunas');
                    $result[6]['waktu_kirim']   = $tglKirim6;
                    $result[6]['pengirim_nama'] = $pengirim6;
                    $result[6]['pengirim_role'] = 'Keuangan';
                }

                // Tahap 7: Aktivasi SPM (Titik Awal Pengerjaan)
                if ((empty($result[7]['waktu_kirim']) || strpos($result[7]['waktu_kirim'], '00:00:00') !== false) && (!empty($order['tanggal_spm_mulai']) || !empty($order['tanggal_terima_sampel']))) {
                    $tglKirim7 = null;
                    $pengirim7 = 'Ketua Tim OPTI';

                    // 1. Ambil waktu riil dari log aktivitas terima_sampel
                    $logSpm = $db->exec("SELECT created_at, user_nama FROM opti_activity_log WHERE order_id = ? AND modul = 'sampel' AND aksi = 'terima_sampel' ORDER BY id DESC LIMIT 1", [$orderId]);
                    if (!empty($logSpm[0]['created_at'])) {
                        $tglKirim7 = $logSpm[0]['created_at'];
                        if (!empty($logSpm[0]['user_nama'])) $pengirim7 = $logSpm[0]['user_nama'];
                    }

                    // 2. Ambil dari updated_at / created_at tabel opti_stage_audit
                    if (empty($tglKirim7)) {
                        $audRow7 = $db->exec("SELECT created_at, updated_at FROM opti_stage_audit WHERE order_id = ? AND tahap = 7", [$orderId]);
                        if (!empty($audRow7[0]['updated_at']) && strpos($audRow7[0]['updated_at'], '00:00:00') === false) {
                            $tglKirim7 = $audRow7[0]['updated_at'];
                        } elseif (!empty($audRow7[0]['created_at']) && strpos($audRow7[0]['created_at'], '00:00:00') === false) {
                            $tglKirim7 = $audRow7[0]['created_at'];
                        }
                    }

                    // 3. Fallback: jika belum ada jam, jangan sampai mundur dari waktu disposisi pembayaran
                    if (empty($tglKirim7)) {
                        $rawDate = $order['tanggal_spm_mulai'] ?: $order['tanggal_terima_sampel'];
                        $waktuDisp7 = $result[6]['waktu_kirim'] ?? null;
                        if (!empty($waktuDisp7) && substr($waktuDisp7, 0, 10) === substr($rawDate, 0, 10)) {
                            $tglKirim7 = date('Y-m-d H:i:s', strtotime($waktuDisp7) + 900);
                        } else {
                            $tglKirim7 = substr($rawDate, 0, 10) . ' 10:00:00';
                        }
                    }

                    self::recordKirim($db, $orderId, 7, self::getStageNames()[7], null, $pengirim7, 'Ketua Tim OPTI', $tglKirim7, 'Aktivasi Titik Awal SPM');
                    $result[7]['waktu_kirim']   = $tglKirim7;
                    $result[7]['pengirim_nama'] = $pengirim7;
                    $result[7]['pengirim_role'] = 'Ketua Tim OPTI';
                }

                // Tahap 8: Petunjuk Operasional (PO)
                if (empty($result[8]['waktu_kirim']) && !empty($order['po_id'])) {
                    $tglKirim8 = !empty($order['tanggal_po']) ? $order['tanggal_po'] : (!empty($order['updated_at']) ? $order['updated_at'] : date('Y-m-d H:i:s'));
                    $pengirim8 = 'Ketua Tim OPTI';

                    self::recordKirim($db, $orderId, 8, self::getStageNames()[8], null, $pengirim8, 'Ketua Tim', $tglKirim8, 'PO Resmi Diterbitkan');
                    $result[8]['waktu_kirim']   = $tglKirim8;
                    $result[8]['pengirim_nama'] = $pengirim8;
                    $result[8]['pengirim_role'] = 'Ketua Tim';
                }

                // Tahap 9: BAST
                if (empty($result[9]['waktu_kirim']) && !empty($extra['bast'])) {
                    $tglKirim9 = !empty($extra['bast']['created_at']) ? $extra['bast']['created_at'] : (!empty($extra['bast']['tanggal_bast']) ? ($extra['bast']['tanggal_bast'] . ' ' . date('H:i:s')) : date('Y-m-d H:i:s'));
                    $pengirim9 = !empty($extra['bast']['closed_by_nama']) ? $extra['bast']['closed_by_nama'] : 'Tim Mitra';

                    self::recordKirim($db, $orderId, 9, self::getStageNames()[9], null, $pengirim9, 'Tim Mitra', $tglKirim9, 'BAST Diterbitkan & Selesai');
                    $result[9]['waktu_kirim']   = $tglKirim9;
                    $result[9]['pengirim_nama'] = $pengirim9;
                    $result[9]['pengirim_role'] = 'Tim Mitra';
                }
            }
        } catch (\Exception $e) {}

        return $result;
    }

    /**
     * Dapatkan waktu saat tahapan/tugas didisposisikan atau diterima ke antrean user terkait
     * (Sebagai titik awal lama pengerjaan sebelum dikerjakan/diproses oleh user tersebut)
     */
    public static function getWaktuDisposisiTahap(int $tahap, array $auditStages, array $order, ?array $suratMasuk = null, array $extra = []): ?string {
        switch ($tahap) {
            case 1:
                // Tahap 1: Surat Masuk diterima ke antrean sistem (Titik awal / Disposisi permohonan)
                $rawTgl = !empty($suratMasuk['tanggal_surat']) 
                    ? $suratMasuk['tanggal_surat'] 
                    : (!empty($order['tanggal_masuk']) ? $order['tanggal_masuk'] : null);

                if (!empty($rawTgl)) {
                    // Jika berformat tanggal murni (YYYY-MM-DD) atau berakhiran 00:00:00
                    if (strlen($rawTgl) === 10 || strpos($rawTgl, '00:00:00') !== false) {
                        $dateOnly = substr($rawTgl, 0, 10);
                        $waktuProsesRef = !empty($order['tanggal_klaim']) ? $order['tanggal_klaim'] : ($order['created_at'] ?? null);

                        // Standar awal jam kerja / operasional layanan: 08:00:00 WIB
                        $jamDefault = ' 08:00:00';

                        // Jika klaim dilakukan pada hari yang sama dan sebelum jam 08:00:00,
                        // gunakan waktu sebelum klaim agar urutan kronologis tetap valid
                        if (!empty($waktuProsesRef) && substr($waktuProsesRef, 0, 10) === $dateOnly) {
                            $tsProses = strtotime($waktuProsesRef);
                            $tsDefault = strtotime($dateOnly . $jamDefault);
                            if ($tsProses <= $tsDefault) {
                                return date('Y-m-d H:i:s', max(strtotime($dateOnly . ' 07:00:00'), $tsProses - 900));
                            }
                        }
                        return $dateOnly . $jamDefault;
                    }
                    return $rawTgl;
                }
                return $order['created_at'] ?? ($auditStages[1]['waktu_kirim'] ?? null);

            case 2:
                // Tahap 2: Formulir Pelayanan diterima oleh Tim Mitra (saat klaim surat atau order dibuat)
                if (!empty($order['tanggal_klaim'])) {
                    return $order['tanggal_klaim'];
                }
                if (!empty($order['created_at'])) {
                    return $order['created_at'];
                }
                return $auditStages[1]['waktu_kirim'] ?? null;

            case 3:
                // Tahap 3: Kaji Kelayakan didisposisikan ke Ketua Tim (saat Tahap 2 Form Pelayanan selesai)
                // Catatan: order_layanan.disposisi_katim_at adalah disposisi dari Keuangan (Tahap 6), BUKAN Tahap 2->3.
                if (!empty($auditStages[2]['waktu_kirim'])) {
                    return $auditStages[2]['waktu_kirim'];
                }
                if (!empty($auditStages[3]['waktu_dibaca'])) {
                    return $auditStages[3]['waktu_dibaca'];
                }
                return null;

            case 4:
                // Tahap 4: Parameter Tarif / Proposal didisposisikan ke PIC / Ketua Tim (saat Tahap 3 Kaji Kelayakan disetujui)
                if (!empty($auditStages[3]['waktu_kirim'])) {
                    return $auditStages[3]['waktu_kirim'];
                }
                return null;

            case 5:
                // Tahap 5: Surat Penawaran didisposisikan ke Tim Mitra (saat Tahap 4 Tarif / Proposal disetujui/siap)
                if (!empty($auditStages[4]['waktu_disetujui'])) {
                    return $auditStages[4]['waktu_disetujui'];
                }
                if (!empty($auditStages[4]['waktu_kirim'])) {
                    return $auditStages[4]['waktu_kirim'];
                }
                return null;

            case 6:
                // Tahap 6: Kontrak PKS didisposisikan ke Sub Tim Humas setelah Penawaran DEAL (paralel dengan Pembayaran)
                if (!empty($auditStages[5]['waktu_disetujui'])) {
                    return $auditStages[5]['waktu_disetujui'];
                }
                if (!empty($order['penawaran_deal_at'])) {
                    return $order['penawaran_deal_at'];
                }
                return null;

            case 7:
                // Tahap 7: Pembayaran didisposisikan ke Tim Keuangan (saat penawaran deal dengan klien)
                if (!empty($auditStages[5]['waktu_disetujui'])) {
                    return $auditStages[5]['waktu_disetujui'];
                }
                if (!empty($order['penawaran_deal_at'])) {
                    return $order['penawaran_deal_at'];
                }
                return null;

            case 8:
                // Tahap 8: Aktivasi SPM & Sampel didisposisikan ke OPTI (saat pembayaran diverifikasi lunas/SKB)
                if (!empty($auditStages[6]['waktu_kirim'])) {
                    return $auditStages[6]['waktu_kirim'];
                }
                if (!empty($order['tanggal_bayar'])) {
                    return $order['tanggal_bayar'];
                }
                return null;

            case 9:
                // Tahap 9: Petunjuk Operasional (PO) didisposisikan ke Ketua Pelaksana (saat titik awal SPM diaktifkan)
                if (!empty($auditStages[7]['waktu_kirim'])) {
                    return $auditStages[7]['waktu_kirim'];
                }
                if (!empty($order['tanggal_spm_mulai'])) {
                    return $order['tanggal_spm_mulai'];
                }
                if (!empty($order['ketua_pelaksana_at'])) {
                    return $order['ketua_pelaksana_at'];
                }
                return null;

            case 10:
                // Tahap 10: Laporan Akhir dimulai setelah PO Kegiatan aktif / ditandatangani
                if (!empty($extra['po_kegiatan']['po_ttd_at'])) {
                    return $extra['po_kegiatan']['po_ttd_at'];
                }
                if (!empty($order['po_ttd_at'])) {
                    return $order['po_ttd_at'];
                }
                if (!empty($extra['po_kegiatan']['validasi_keuangan_at'])) {
                    return $extra['po_kegiatan']['validasi_keuangan_at'];
                }
                if (!empty($auditStages[8]['waktu_kirim'])) {
                    return $auditStages[8]['waktu_kirim'];
                }
                if (!empty($order['tanggal_po'])) {
                    return $order['tanggal_po'];
                }
                return null;

            case 11:
                // Tahap 11: BAST didisposisikan setelah Laporan Akhir selesai & PKS tersedia
                if (!empty($order['laporan_akhir_selesai_at'])) {
                    return $order['laporan_akhir_selesai_at'];
                }
                if (!empty($order['kontrak_dibuat_at'])) {
                    return $order['kontrak_dibuat_at'];
                }
                if (!empty($auditStages[9]['waktu_kirim'])) {
                    return $auditStages[9]['waktu_kirim'];
                }
                return null;

            default:
                return null;
        }
    }

    /**
     * Hitung durasi selisih antara waktu dibaca/disposisi dan waktu diproses/dikirim
     * Menghasilkan format: "2 jam 15 menit 30 detik", "45 menit 12 detik", "1 hari 3 jam", dsb.
     */
    public static function formatDurasiPengerjaan(?string $waktuMulai, ?string $waktuSelesai): ?string {
        if (empty($waktuMulai) || empty($waktuSelesai)) return null;
        
        $tsStart = strtotime($waktuMulai);
        $tsEnd   = strtotime($waktuSelesai);
        
        if ($tsStart === false || $tsEnd === false || $tsEnd < $tsStart) return null;
        
        $diff = $tsEnd - $tsStart;
        if ($diff < 1) return '< 1 menit';
        
        $days    = floor($diff / 86400);
        $hours   = floor(($diff % 86400) / 3600);
        $minutes = floor(($diff % 3600) / 60);
        $seconds = $diff % 60;
        
        $parts = [];
        if ($days > 0) $parts[] = $days . ' hari';
        if ($hours > 0) $parts[] = $hours . ' jam';
        if ($minutes > 0) $parts[] = $minutes . ' menit';
        if ($seconds > 0 && $days == 0 && $hours == 0) $parts[] = $seconds . ' detik'; // tampilkan detik jika kurang dari 1 jam
        
        return !empty($parts) ? implode(' ', $parts) : '< 1 menit';
    }

    /**
     * Dapatkan nomor tahapan (1 - 9) berdasarkan data aktivitas / log
     */
    public static function getTahapFromActivity(array $act): int {
        $modul = strtolower(trim((string)($act['modul'] ?? '')));
        $aksi  = strtolower(trim((string)($act['aksi'] ?? '')));
        $desc  = strtolower((string)($act['deskripsi'] ?? ''));

        if ($modul === 'surat_masuk') return 1;
        if ($modul === 'form_pelayanan') return 2;
        if ($modul === 'tinjauan' || $modul === 'kaji_kelayakan') return 3;
        if ($modul === 'proposal' || $modul === 'kalkulasi' || $modul === 'kalkulasi_lingkungan' || strpos($modul, 'kalkulasi') !== false) return 4;
        if ($modul === 'penawaran') return 5;
        if ($modul === 'pembayaran' || $modul === 'keuangan') return 6;
        if ($modul === 'spm' || $modul === 'sampel') return 7;
        if ($modul === 'po' || $modul === 'po_kegiatan') return 8;
        if ($modul === 'kontrak' || $modul === 'pks') return 9;
        if ($modul === 'bast') return 10;

        // Berdasarkan aksi
        if (strpos($aksi, 'tahap_1') !== false || in_array($aksi, ['input_manual', 'klaim_surat', 'tambah_order', 'batal_klaim'])) return 1;
        if (strpos($aksi, 'tahap_2') !== false || in_array($aksi, ['simpan_form_pelayanan', 'disposisi_layanan'])) return 2;
        if (strpos($aksi, 'tahap_3') !== false || in_array($aksi, ['simpan_tinjauan', 'tinjauan_kelayakan', 'draf_tinjauan', 'tolak_tinjauan'])) return 3;
        if (strpos($aksi, 'tahap_4') !== false || in_array($aksi, ['simpan_proposal', 'ajukan_approval', 'ajukan_ke_ketua', 'ajukan_kalkulasi', 'approve_proposal', 'setujui_proposal', 'simpan_kalkulasi', 'simpan_draft_kalkulasi', 'revisi_proposal'])) return 4;
        if (strpos($aksi, 'tahap_5') !== false || in_array($aksi, ['buat_penawaran', 'kirim_penawaran', 'simpan_draft_penawaran', 'respon_penawaran', 'deal_penawaran', 'nego_penawaran', 'batal_penawaran', 'disposisi_keuangan'])) return 5;
        if (strpos($aksi, 'tahap_6') !== false || in_array($aksi, ['verifikasi_pembayaran', 'upload_kesanggupan_bayar', 'hapus_pembayaran'])) return 6;
        if (strpos($aksi, 'tahap_7') !== false || in_array($aksi, ['terima_sampel', 'aktivasi_spm', 'simpan_draft_spm'])) return 7;
        if (strpos($aksi, 'tahap_8') !== false || in_array($aksi, ['terbitkan_po', 'verifikasi_sop', 'kirim_petunjuk', 'tunjuk_ketupel', 'kirim_revisi', 'review_setuju', 'verif_humas', 'verif_mitra', 'verif_ppk'])) return 8;
        if (strpos($aksi, 'tahap_9') !== false || strpos($aksi, 'kontrak') !== false || strpos($aksi, 'pks') !== false) return 9;
        if (strpos($aksi, 'tahap_10') !== false || in_array($aksi, ['terbitkan_bast', 'perbarui_bast', 'tutup_order', 'upload_laporan'])) return 10;

        // Berdasarkan kata kunci di deskripsi
        if (strpos($desc, 'bast') !== false || strpos($desc, 'closing order') !== false || strpos($desc, 'selesaikan order') !== false) return 10;
        if (strpos($desc, 'kontrak') !== false || strpos($desc, 'pks') !== false || strpos($desc, 'perjanjian kerja sama') !== false) return 9;
        if (strpos($desc, 'petunjuk operasional') !== false || strpos($desc, 'po #') !== false || strpos($desc, 'ketua pelaksana') !== false || strpos($desc, 'sop') !== false) return 8;
        if (strpos($desc, 'sampel') !== false || strpos($desc, 'spm') !== false) return 7;
        if (strpos($desc, 'pembayaran') !== false || strpos($desc, 'keuangan') !== false || strpos($desc, 'kesanggupan bayar') !== false) return 6;
        if (strpos($desc, 'penawaran') !== false) return 5;
        if (strpos($desc, 'proposal') !== false || strpos($desc, 'tarif') !== false || strpos($desc, 'parameter') !== false || strpos($desc, 'rab') !== false || strpos($desc, 'kalkulasi') !== false) return 4;
        if (strpos($desc, 'kaji kelayakan') !== false || strpos($desc, 'tinjauan') !== false) return 3;
        if (strpos($desc, 'formulir pelayanan') !== false || strpos($desc, 'disposisi layanan') !== false) return 2;
        if (strpos($desc, 'surat') !== false || strpos($desc, 'klaim') !== false || strpos($desc, 'permohonan') !== false) return 1;

        return 1;
    }

    /**
     * Susun data rekapitulasi khusus alur tahapan riwayat (Tahap 1 - 9) beserta tonggak proses
     */
    public static function getAlurTahapanRiwayat(array $order, array $auditStages, ?array $suratMasuk = null, array $stepper = [], array $extra = [], array $activityLogs = []): array {
        $isLingkungan = ($order['jenis_layanan_opti'] ?? '') === 'lingkungan';

        $stageNames = [
            1 => 'Surat Masuk & Profil Pemohon',
            2 => 'Formulir Permintaan Pelayanan Jasa',
            3 => 'Kaji Kelayakan Teknis',
            4 => 'Proposal Teknis',
            5 => 'Surat Penawaran Biaya Resmi',
            6 => 'Kontrak Perjanjian Kerja Sama (PKS)',
            7 => 'Konfirmasi Pembayaran & Verifikasi Keuangan',
            8 => 'Aktivasi Titik Awal & Jadwal SPM',
            9 => 'Petunjuk Operasional (PO Kegiatan)',
            10 => 'Laporan Akhir',
            11 => 'Berita Acara Serah Terima (BAST)'
        ];

        // Tentukan penanggung jawab tahapan berdasarkan nama divisi layanan / unit kerja sesuai sistem data pengguna
        $divisiMitra = 'Tim Mitra';
        $divisiOpti = $isLingkungan ? 'OPTI Lingkungan' : 'OPTI Selulosa';
        $divisiKeuangan = 'Keuangan';
        $divisiPengujian = 'Pengujian';
        $divisiHumas = 'Sub Tim Humas';

        $stagePic = [
            1 => $divisiMitra,
            2 => $divisiMitra,
            3 => $divisiOpti,
            4 => $divisiOpti,
            5 => $divisiMitra,
            6 => $divisiHumas,
            7 => $divisiKeuangan,
            8 => $divisiOpti,
            9 => $divisiOpti,
            10 => $divisiOpti,
            11 => $divisiMitra
        ];

        // Pemetaan urutan tampilan (1..11) ke index internal $stepper & $auditStages
        $stepperMap = [
            1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5,
            6 => 10, // Kontrak PKS
            7 => 6,  // Pembayaran
            8 => 7,  // Aktivasi SPM
            9 => 8,  // PO Kegiatan
            10 => 11, // Laporan Akhir
            11 => 9  // BAST
        ];

        $now = date('Y-m-d H:i:s');
        $alur = [];

        for ($s = 1; $s <= 11; $s++) {
            $stepIdx = $stepperMap[$s] ?? $s;
            $state = $stepper[$stepIdx]['state'] ?? 'waiting';

            // Waktu disposisi hanya valid jika tahap tersebut sudah dimulai (tidak waiting)
            $waktuDisposisi = ($state !== 'waiting') ? self::getWaktuDisposisiTahap($s, $auditStages, $order, $suratMasuk, $extra) : null;

            // Waktu selesai diproses (hanya diisi jika tahap sudah selesai / ditolak; saat sedang berjalan tetap null)
            $waktuProses = null;
            if ($state === 'done' || $state === 'rejected') {
                if ($s === 1) {
                    $waktuProses = !empty($order['tanggal_klaim']) 
                        ? $order['tanggal_klaim'] 
                        : (!empty($order['created_at']) 
                            ? $order['created_at'] 
                            : ($auditStages[1]['waktu_kirim'] ?? null));
                } elseif ($s === 2) {
                    $waktuProses = $auditStages[2]['waktu_kirim'] ?? null;
                } elseif ($s === 3) {
                    $waktuProses = $auditStages[3]['waktu_kirim'] ?? null;
                } elseif ($s === 4) {
                    $waktuProses = !empty($auditStages[4]['waktu_disetujui']) ? $auditStages[4]['waktu_disetujui'] : ($auditStages[4]['waktu_kirim'] ?? null);
                } elseif ($s === 5) {
                    $waktuProses = !empty($auditStages[5]['waktu_disetujui']) ? $auditStages[5]['waktu_disetujui'] : ($auditStages[5]['waktu_kirim'] ?? null);
                } elseif ($s === 6) {
                    // Tahap 6: Kontrak PKS
                    $waktuProses = !empty($extra['kontrak_panel']['selesai_at'])
                        ? $extra['kontrak_panel']['selesai_at']
                        : (!empty($extra['po_kegiatan']['kontrak_dibuat_at']) ? $extra['po_kegiatan']['kontrak_dibuat_at'] : (!empty($order['kontrak_dibuat_at']) ? $order['kontrak_dibuat_at'] : null));
                } elseif ($s === 7) {
                    // Tahap 7: Pembayaran (audit stage 6)
                    $waktuProses = $auditStages[6]['waktu_kirim'] ?? null;
                } elseif ($s === 8) {
                    // Tahap 8: Aktivasi SPM (audit stage 7)
                    $waktuProses = $auditStages[7]['waktu_kirim'] ?? null;
                    if (empty($waktuProses) || strpos($waktuProses, '00:00:00') !== false || (!empty($waktuDisposisi) && strtotime($waktuProses) < strtotime($waktuDisposisi))) {
                        if (!empty($auditStages[7]['updated_at']) && strpos($auditStages[7]['updated_at'], '00:00:00') === false) {
                            $waktuProses = $auditStages[7]['updated_at'];
                        } elseif (!empty($auditStages[7]['created_at']) && strpos($auditStages[7]['created_at'], '00:00:00') === false) {
                            $waktuProses = $auditStages[7]['created_at'];
                        }
                    }
                } elseif ($s === 9) {
                    // Tahap 9: PO Kegiatan (audit stage 8)
                    $waktuProses = $auditStages[8]['waktu_kirim'] ?? null;
                } elseif ($s === 10) {
                    // Tahap 10: Laporan Akhir
                    $waktuProses = !empty($order['laporan_akhir_selesai_at']) ? $order['laporan_akhir_selesai_at'] : (!empty($order['laporan_akhir_at']) ? $order['laporan_akhir_at'] : null);
                } elseif ($s === 11) {
                    // Tahap 11: BAST (audit stage 9)
                    $waktuProses = !empty($extra['bast']['created_at']) ? $extra['bast']['created_at'] : (!empty($extra['bast']['tanggal_bast']) ? ($extra['bast']['tanggal_bast'] . ' ' . date('H:i:s')) : ($auditStages[9]['waktu_kirim'] ?? null));
                }
            }

            // Tentukan durasi pengerjaan
            $durasiPengerjaan = null;
            $durasiBerjalan = null;

            if ($state === 'done') {
                $durasiPengerjaan = self::formatDurasiPengerjaan($waktuDisposisi, $waktuProses);
                if (empty($durasiPengerjaan)) {
                    $durasiPengerjaan = '< 1 menit';
                }
            } elseif ($state === 'current' && !empty($waktuDisposisi)) {
                $durasiBerjalan = self::formatDurasiPengerjaan($waktuDisposisi, $now);
            }

            // Petugas yang memproses (Selalu prioritaskan personil internal sistem)
            $petugasProses = null;
            if ($s === 1) {
                $petugasProses = !empty($order['nama_pengklaim']) ? $order['nama_pengklaim'] : $divisiMitra;
            } elseif ($s === 5) {
                $petugasProses = !empty($auditStages[5]['pengirim_nama']) ? $auditStages[5]['pengirim_nama'] : $divisiMitra;
            } elseif ($s === 6) {
                $petugasProses = !empty($extra['po_kegiatan']['kontrak_dibuat_oleh_nama']) ? $extra['po_kegiatan']['kontrak_dibuat_oleh_nama'] : $divisiHumas;
            } elseif ($s === 7) {
                $petugasProses = !empty($auditStages[6]['pengirim_nama']) ? $auditStages[6]['pengirim_nama'] : $divisiKeuangan;
            } elseif ($s === 8) {
                $petugasProses = !empty($auditStages[7]['pengirim_nama']) ? $auditStages[7]['pengirim_nama'] : $divisiOpti;
            } elseif ($s === 9) {
                $petugasProses = !empty($auditStages[8]['pengirim_nama']) ? $auditStages[8]['pengirim_nama'] : $divisiOpti;
            } elseif ($s === 10) {
                $petugasProses = !empty($order['laporan_akhir_selesai_oleh']) ? $order['laporan_akhir_selesai_oleh'] : (!empty($order['laporan_akhir_oleh']) ? $order['laporan_akhir_oleh'] : $divisiOpti);
            } elseif ($s === 11) {
                $petugasProses = !empty($auditStages[9]['pengirim_nama']) ? $auditStages[9]['pengirim_nama'] : $divisiMitra;
            } else {
                $petugasProses = !empty($auditStages[$s]['disetujui_nama']) 
                    ? $auditStages[$s]['disetujui_nama'] 
                    : (!empty($auditStages[$s]['pengirim_nama']) ? $auditStages[$s]['pengirim_nama'] : null);
            }

            // Jika petugas masih kosong atau merujuk ke pelanggan/klien, gunakan divisi penanggung jawab internal
            if (empty($petugasProses) || in_array(strtolower($petugasProses), ['pelanggan', 'pelanggan / klien', 'pemohon', 'instansi pemohon']) || (!empty($order['nama_perusahaan']) && strtolower($petugasProses) === strtolower($order['nama_perusahaan']))) {
                $petugasProses = $stagePic[$s] ?? $divisiMitra;
            }

            // Bangun tonggak alur tahapan proses (Workflow Milestones)
            $milestones = self::buildStageMilestones($s, $order, $auditStages, $state, $waktuDisposisi, $waktuProses, $durasiPengerjaan, $stagePic[$s], $isLingkungan, $extra, $activityLogs);

            $alur[$s] = [
                'tahap'              => $s,
                'nama'               => $stageNames[$s],
                'penanggung_jawab'   => $stagePic[$s],
                'status'             => $state,
                'waktu_disposisi'    => $waktuDisposisi,
                'waktu_proses'       => $waktuProses,
                'durasi_pengerjaan'  => $durasiPengerjaan,
                'durasi_berjalan'    => $durasiBerjalan,
                'petugas_proses'     => $petugasProses,
                'tonggak_alur'       => $milestones,
                'total_tonggak'      => count($milestones)
            ];
        }

        return $alur;
    }

    /**
     * Alias backward compatibility
     */
    public static function getAlurTahapanData(array $order, array $auditStages, array $activityLogs = [], ?array $suratMasuk = null, array $stepper = [], array $extra = []): array {
        return self::getAlurTahapanRiwayat($order, $auditStages, $suratMasuk, $stepper, $extra, $activityLogs);
    }

    /**
     * Cari nama user asli dari opti_activity_log berdasarkan daftar aksi (prioritas aksi terbaru).
     */
    private static function resolveActorFromLogs(array $activityLogs, array $aksiList): ?string {
        if (empty($activityLogs) || empty($aksiList)) return null;
        $targets = array_map('strtolower', $aksiList);
        foreach ($activityLogs as $log) {
            $aksi = strtolower(trim((string)($log['aksi'] ?? '')));
            if (in_array($aksi, $targets, true)) {
                $nama = trim((string)($log['user_nama'] ?? ''));
                if ($nama !== '' && strtolower($nama) !== 'sistem') {
                    return $nama;
                }
            }
        }
        return null;
    }

    /**
     * Rancang tonggak alur / proses resmi untuk setiap tahapan (Workflow Milestones)
     */
    public static function buildStageMilestones(int $tahap, array $order, array $auditStages, string $state, ?string $waktuDisposisi, ?string $waktuProses, ?string $durasiPengerjaan, string $picDefault, bool $isLingkungan, array $extra = [], array $activityLogs = []): array {
        $milestones = [];
        $isDone = ($state === 'done');
        $isCurrent = ($state === 'current');
        $isStarted = ($isDone || $isCurrent);
        $statusDisposisi = $isStarted ? 'done' : 'waiting';
        $waktuDisposisiVal = $isStarted ? $waktuDisposisi : null;

        switch ($tahap) {
            case 1:
                $tglSurat = !empty($waktuDisposisi) ? $waktuDisposisi : (!empty($extra['surat_masuk']['tanggal_surat']) ? $extra['surat_masuk']['tanggal_surat'] : ($order['tanggal_masuk'] ?: null));
                $pengirim = !empty($extra['surat_masuk']['pengirim']) ? $extra['surat_masuk']['pengirim'] : ($order['nama_perusahaan'] ?: 'Instansi Pemohon');
                $klaimOleh = !empty($order['nama_pengklaim'])
                    ? $order['nama_pengklaim']
                    : (!empty($auditStages[1]['pengirim_nama']) && $auditStages[1]['pengirim_nama'] !== $pengirim
                        ? $auditStages[1]['pengirim_nama']
                        : (self::resolveActorFromLogs($activityLogs, ['klaim_surat']) ?: 'Tim Mitra'));
                $waktuSelesaiTahap1 = $waktuProses ?: (!empty($order['tanggal_klaim']) ? $order['tanggal_klaim'] : ($order['created_at'] ?? null));

                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Surat Permohonan Diterima',
                    'deskripsi'  => 'Surat permohonan layanan dari ' . $pengirim . ' diterima oleh Tim Mitra dan tercatat di sistem.',
                    'pelaku'     => $klaimOleh,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $tglSurat,
                    'status'     => 'done'
                ];
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Surat Diklaim Menjadi Order',
                    'deskripsi'  => 'Surat permohonan sudah diperiksa dan didaftarkan sebagai order layanan aktif.',
                    'pelaku'     => $klaimOleh,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $waktuSelesaiTahap1,
                    'status'     => 'done'
                ];
                break;

            case 2:
                $pelakuT2 = $isStarted
                    ? ($auditStages[2]['pengirim_nama']
                        ?: self::resolveActorFromLogs($activityLogs, ['disposisi_layanan', 'simpan_draft', 'melihat_tahap_2'])
                        ?: (!empty($auditStages[2]['dibaca_nama']) ? $auditStages[2]['dibaca_nama'] : null)
                        ?: (!empty($order['nama_pengklaim']) ? $order['nama_pengklaim'] : 'Tim Mitra'))
                    : 'Tim Mitra';
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Order Masuk ke Tim Mitra',
                    'deskripsi'  => 'Order diterima Tim Mitra untuk dilengkapi data formulir permintaan layanannya.',
                    'pelaku'     => $pelakuT2,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Formulir Selesai & Dikirim ke Ketua Tim',
                    'deskripsi'  => 'Formulir permintaan layanan sudah diisi lengkap dan diteruskan ke Ketua Tim ' . ($isLingkungan ? 'Lingkungan.' : 'Selulosa.'),
                    'pelaku'     => $auditStages[2]['pengirim_nama'] ?: (self::resolveActorFromLogs($activityLogs, ['disposisi_layanan']) ?: $pelakuT2),
                    'role'       => 'Tim Mitra',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 3:
                $fallbackKatim = $isLingkungan ? 'Ketua Tim OPTI Lingkungan' : 'Ketua Tim OPTI Selulosa';
                $pelakuT3 = $isStarted
                    ? ($auditStages[3]['pengirim_nama']
                        ?: self::resolveActorFromLogs($activityLogs, ['simpan_tinjauan', 'draf_tinjauan'])
                        ?: $fallbackKatim)
                    : $fallbackKatim;
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Permohonan Diterima Ketua Tim',
                    'deskripsi'  => 'Data order diterima Ketua Tim untuk diperiksa kesiapan teknis laboratorium.',
                    'pelaku'     => $pelakuT3,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Pengecekan Kesiapan 4 Pilar',
                    'deskripsi'  => 'Memeriksa ketersediaan personil, peralatan, bahan uji, dan metode yang diperlukan.',
                    'pelaku'     => $pelakuT3,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $statusKelayakan = !empty($order['status_tinjauan']) ? ($order['status_tinjauan'] === 'layak' ? 'Dapat Dilaksanakan (Layak)' : 'Tidak Dapat Dilaksanakan') : 'Dapat Dilaksanakan (Layak)';
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Keputusan Kelayakan Ditetapkan',
                    'deskripsi'  => 'Hasil kaji kelayakan sudah diputuskan: ' . $statusKelayakan . '.',
                    'pelaku'     => $pelakuT3,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 4:
                $fallbackKatimT4 = $isLingkungan ? 'Ketua Tim OPTI Lingkungan' : 'Ketua Tim OPTI Selulosa';
                $pelakuPenyusunT4 = $auditStages[4]['pengirim_nama']
                    ?: self::resolveActorFromLogs($activityLogs, ['ajukan_kalkulasi', 'ajukan_ke_ketua', 'simpan_draft_kalkulasi', 'simpan_draft'])
                    ?: (!empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : $picDefault);
                $pelakuApprovalT4 = $auditStages[4]['disetujui_nama']
                    ?: self::resolveActorFromLogs($activityLogs, ['setujui_kalkulasi', 'setujui_proposal'])
                    ?: ($auditStages[4]['pengirim_nama'] ?: $fallbackKatimT4);
                $pelakuTunjukPicT4 = self::resolveActorFromLogs($activityLogs, ['tunjuk_pic_proposal', 'set_pic_proposal', 'tunjuk_pic'])
                    ?: ($auditStages[4]['disetujui_nama'] ?: ($auditStages[3]['pengirim_nama'] ?: $fallbackKatimT4));

                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Order Masuk ke Tim Teknis',
                    'deskripsi'  => 'Setelah dinyatakan layak, order diteruskan ke tim teknis untuk penyusunan rincian pekerjaan dan biaya.',
                    'pelaku'     => $isStarted ? $pelakuPenyusunT4 : $picDefault,
                    'role'       => 'Tim Teknis',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $hasPic = $isStarted && !empty($order['pic_proposal_nama']);
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => $isLingkungan ? 'Penunjukan PIC Pengujian' : 'Penunjukan PIC Proposal',
                    'deskripsi'  => $hasPic ? ('Penanggung jawab penyusunan ditugaskan kepada ' . $order['pic_proposal_nama'] . '.') : 'Dikerjakan langsung oleh Ketua Tim OPTI.',
                    'pelaku'     => $isStarted ? $pelakuTunjukPicT4 : $fallbackKatimT4,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => ($isDone || $hasPic) ? (!empty($order['pic_proposal_at']) ? $order['pic_proposal_at'] : (!empty($auditStages[4]['waktu_dibaca']) ? $auditStages[4]['waktu_dibaca'] : null)) : null,
                    'status'     => ($isDone || $hasPic || (!empty($auditStages[4]['waktu_kirim']) && $isStarted)) ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => $isLingkungan ? 'Penyusunan Parameter & Tarif Uji' : 'Penyusunan Proposal & Estimasi Biaya',
                    'deskripsi'  => $isLingkungan ? 'Menentukan parameter uji, metode standar, serta menghitung estimasi biaya pengujian.' : 'Menyusun dokumen proposal teknis, jadwal pengerjaan, dan estimasi biaya.',
                    'pelaku'     => $isStarted ? $pelakuPenyusunT4 : $picDefault,
                    'role'       => 'Penyusun Teknis',
                    'waktu'      => ($isDone || (!empty($auditStages[4]['waktu_kirim']) && $isStarted)) ? $auditStages[4]['waktu_kirim'] : null,
                    'status'     => (!empty($auditStages[4]['waktu_kirim']) && $isStarted) || $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $milestones[] = [
                    'urutan'     => 4,
                    'judul'      => 'Persetujuan Ketua Tim',
                    'deskripsi'  => 'Rincian biaya dan dokumen teknis sudah disetujui Ketua Tim, siap dibuatkan surat penawaran.',
                    'pelaku'     => $isStarted ? $pelakuApprovalT4 : $fallbackKatimT4,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $isDone ? ($auditStages[4]['waktu_disetujui'] ?: $waktuProses) : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 5:
                $pelakuT5 = $isStarted
                    ? ($auditStages[5]['pengirim_nama']
                        ?: self::resolveActorFromLogs($activityLogs, ['terbitkan_penawaran', 'simpan_draft_penawaran', 'deal_penawaran', 'nego_penawaran', 'klaim_surat_keluar'])
                        ?: 'Tim Mitra')
                    : 'Tim Mitra';
                $pelakuDispKeu = $isStarted
                    ? (self::resolveActorFromLogs($activityLogs, ['disposisi keuangan', 'disposisi_keuangan'])
                        ?: ($auditStages[5]['disetujui_nama'] ?: $pelakuT5))
                    : 'Tim Mitra';
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Siap Dibuatkan Surat Penawaran',
                    'deskripsi'  => 'Rincian biaya yang sudah disetujui diterima Tim Mitra untuk dibuatkan surat penawaran.',
                    'pelaku'     => $pelakuT5,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $nomorSp = !empty($order['nomor_penawaran']) ? (' (No. ' . $order['nomor_penawaran'] . ')') : '';
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Surat Penawaran Dikirim ke Pelanggan',
                    'deskripsi'  => 'Surat penawaran biaya' . $nomorSp . ' sudah diterbitkan dan disampaikan kepada pelanggan.',
                    'pelaku'     => $pelakuT5,
                    'role'       => 'Tim Mitra',
                    'waktu'      => ($isDone || (!empty($auditStages[5]['waktu_kirim']) && $isStarted)) ? $auditStages[5]['waktu_kirim'] : null,
                    'status'     => (!empty($auditStages[5]['waktu_kirim']) && $isStarted) || $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $isDeal = $isStarted && ((!empty($order['status_penawaran']) && $order['status_penawaran'] === 'deal') || !empty($auditStages[5]['waktu_disetujui']) || $isDone);
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Persetujuan Penawaran (DEAL) Dicatat',
                    'deskripsi'  => 'Tim Mitra mencatat status DEAL dan mengunggah bukti persetujuan penawaran dari pelanggan.',
                    'pelaku'     => $pelakuDispKeu ?: $pelakuT5,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $isDeal ? ($auditStages[5]['waktu_disetujui'] ?: (!empty($order['penawaran_deal_at']) ? $order['penawaran_deal_at'] : null)) : null,
                    'status'     => $isDeal ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $milestones[] = [
                    'urutan'     => 4,
                    'judul'      => 'Diteruskan ke Bagian Keuangan',
                    'deskripsi'  => 'Order yang sudah disetujui pelanggan diteruskan ke Tim Keuangan untuk proses pembayaran.',
                    'pelaku'     => $pelakuDispKeu,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $isDone ? ($auditStages[5]['waktu_disetujui'] ?: $waktuProses) : null,
                    'status'     => $isDone ? 'done' : ($isCurrent && $isDeal ? 'current' : 'waiting')
                ];
                break;

            case 6:
                // Tahap 6: Kontrak PKS (paralel setelah Penawaran DEAL)
                $pelakuHumasT6 = !empty($extra['po_kegiatan']['kontrak_dibuat_oleh_nama']) ? $extra['po_kegiatan']['kontrak_dibuat_oleh_nama'] : 'Sub Tim Humas';
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Order Masuk ke Sub Tim Humas',
                    'deskripsi'  => 'Setelah Surat Penawaran berstatus DEAL, Sub Tim Humas menerima disposisi untuk menyusun dokumen kontrak (PKS).',
                    'pelaku'     => $isStarted ? $pelakuHumasT6 : 'Sub Tim Humas',
                    'role'       => 'Sub Tim Humas',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Penyusunan Draf Kontrak (PKS)',
                    'deskripsi'  => 'Menyusun isi perjanjian kerja sama serta hak dan kewajiban antara BBSPJIS dan pelanggan.',
                    'pelaku'     => $isStarted ? $pelakuHumasT6 : 'Sub Tim Humas',
                    'role'       => 'Sub Tim Humas',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $nomorKontrak = !empty($extra['kontrak_panel']['nomor']) ? (' (No. ' . $extra['kontrak_panel']['nomor'] . ')') : (!empty($extra['po_kegiatan']['kontrak_nomor']) ? (' (No. ' . $extra['po_kegiatan']['kontrak_nomor'] . ')') : (!empty($order['kontrak_nomor']) ? (' (No. ' . $order['kontrak_nomor'] . ')') : ''));
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Kontrak PKS Resmi Diterbitkan',
                    'deskripsi'  => 'Dokumen kontrak kerja sama' . $nomorKontrak . ' sudah selesai dibuat dan disahkan oleh para pihak.',
                    'pelaku'     => $pelakuHumasT6,
                    'role'       => 'Sub Tim Humas',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 7:
                // Tahap 7: Konfirmasi Pembayaran & Verifikasi Keuangan
                $pelakuT7Keu = $isStarted
                    ? ($auditStages[6]['pengirim_nama']
                        ?: self::resolveActorFromLogs($activityLogs, ['verifikasi_pembayaran', 'disposisi_katim'])
                        ?: 'Tim Keuangan')
                    : 'Tim Keuangan';
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Order Masuk ke Bagian Keuangan',
                    'deskripsi'  => 'Order diterima Tim Keuangan untuk menunggu dan memverifikasi pembayaran pelanggan.',
                    'pelaku'     => $pelakuT7Keu,
                    'role'       => 'Tim Keuangan',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $hasBayar = $isStarted && (!empty($order['tanggal_bayar']) || !empty($extra['riwayat_bayar']) || $isDone);
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Bukti Bayar / Kesanggupan Diinput',
                    'deskripsi'  => 'Tim Keuangan menginput bukti pembayaran atau surat kesanggupan bayar dari pelanggan ke sistem.',
                    'pelaku'     => $pelakuT7Keu,
                    'role'       => 'Tim Keuangan',
                    'waktu'      => $hasBayar ? (!empty($order['tanggal_bayar']) ? $order['tanggal_bayar'] : (!empty($extra['riwayat_bayar'][0]['tanggal_pembayaran']) ? $extra['riwayat_bayar'][0]['tanggal_pembayaran'] : null)) : null,
                    'status'     => $hasBayar ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Pembayaran Diverifikasi',
                    'deskripsi'  => 'Pembayaran sudah dicek dan dinyatakan sah, order siap dilanjutkan ke aktivasi SPM.',
                    'pelaku'     => $pelakuT7Keu,
                    'role'       => 'Tim Keuangan',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 8:
                // Tahap 8: Aktivasi Titik Awal & Jadwal SPM (PIC catat sampel -> Ketua Tim aktifkan setelah 3 prasyarat terpenuhi)
                $pelakuAktivasi = !empty($auditStages[7]['pengirim_nama'])
                    ? $auditStages[7]['pengirim_nama']
                    : (self::resolveActorFromLogs($activityLogs, ['terima_sampel']) ?: 'Ketua Tim OPTI');
                $roleAktivasi = !empty($auditStages[7]['pengirim_role']) ? $auditStages[7]['pengirim_role'] : 'Ketua Tim OPTI';
                $pelakuCatatSampel = $isStarted
                    ? (self::resolveActorFromLogs($activityLogs, ['draft_spm', 'terima_sampel'])
                        ?: (!empty($order['ketua_pelaksana_nama']) ? $order['ketua_pelaksana_nama'] : 'PIC / Tim Teknis'))
                    : 'PIC / Tim Teknis';

                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Order Masuk ke Tahap Aktivasi SPM',
                    'deskripsi'  => 'Pembayaran telah diverifikasi. Menunggu pencatatan data sampel dan pemenuhan 3 prasyarat aktivasi SPM.',
                    'pelaku'     => $pelakuAktivasi,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $hasSampel = $isStarted && (!empty($order['tanggal_terima_sampel']) || !empty($order['tanggal_spm_draft']) || !empty($order['catatan_trigger_spm']) || !empty($order['file_bukti_sampel']) || $isDone);
                $waktuSampelVal = null;
                if ($hasSampel && !empty($order['tanggal_terima_sampel'])) {
                    $rawSampel = $order['tanggal_terima_sampel'];
                    if (strlen($rawSampel) === 10 || strpos($rawSampel, '00:00:00') !== false) {
                        $dtSampel = substr($rawSampel, 0, 10);
                        $waktuSampelVal = (!empty($waktuDisposisiVal) && substr($waktuDisposisiVal, 0, 10) === $dtSampel) ? $waktuDisposisiVal : ($dtSampel . ' 09:00:00');
                    } else {
                        $waktuSampelVal = $rawSampel;
                    }
                } elseif ($hasSampel && !empty($order['tanggal_spm_draft'])) {
                    $waktuSampelVal = $order['tanggal_spm_draft'] . ' 09:00:00';
                } elseif ($hasSampel) {
                    $waktuSampelVal = $waktuDisposisiVal;
                }

                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Pencatatan Data Penerimaan Sampel',
                    'deskripsi'  => 'PIC / Tim Teknis mencatat tanggal, catatan, dan bukti fisik penerimaan sampel.',
                    'pelaku'     => $pelakuCatatSampel,
                    'role'       => 'PIC / Tim Teknis',
                    'waktu'      => $waktuSampelVal,
                    'status'     => $hasSampel ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $spmTarget = !empty($order['target_spm_selesai']) ? (' (Target selesai: ' . date('d M Y', strtotime($order['target_spm_selesai'])) . ')') : '';
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Aktivasi Resmi Jadwal SPM',
                    'deskripsi'  => 'Setelah 3 prasyarat (Pembayaran, Data Sampel, Status PKS) terpenuhi, Ketua Tim OPTI mengaktifkan jadwal SPM' . $spmTarget . '.',
                    'pelaku'     => $pelakuAktivasi,
                    'role'       => $roleAktivasi,
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 9:
                // Tahap 9: Petunjuk Operasional (PO Kegiatan)
                $pelakuTunjukKetupel = $isStarted
                    ? (self::resolveActorFromLogs($activityLogs, ['tunjuk_ketupel', 'simpan_pelaksana'])
                        ?: ($auditStages[7]['pengirim_nama'] ?: ($auditStages[3]['pengirim_nama'] ?: 'Ketua Tim OPTI')))
                    : 'Ketua Tim OPTI';
                $pelakuT9Po = $isStarted
                    ? ($auditStages[8]['pengirim_nama'] ?: $pelakuTunjukKetupel)
                    : 'Ketua Tim OPTI';
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Siap Masuk ke Tahap Pelaksanaan (PO)',
                    'deskripsi'  => 'Jadwal pengerjaan (SPM) sudah aktif. Tim menyusun Petunjuk Operasional (PO Kegiatan).',
                    'pelaku'     => $pelakuT9Po,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $hasKetupel = $isStarted && (!empty($order['ketua_pelaksana_nama']) || $isDone);
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Penunjukan Ketua Pelaksana',
                    'deskripsi'  => $hasKetupel ? ('Ketua Pelaksana ditugaskan kepada ' . $order['ketua_pelaksana_nama'] . ' untuk menyusun dan menjalankan PO Kegiatan.') : 'Menunggu penunjukan Ketua Pelaksana yang bertanggung jawab menyusun PO Kegiatan.',
                    'pelaku'     => $pelakuTunjukKetupel,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $hasKetupel ? (!empty($order['ketua_pelaksana_at']) ? $order['ketua_pelaksana_at'] : null) : null,
                    'status'     => $hasKetupel ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $nomorPo = !empty($order['nomor_po']) ? (' (No. ' . $order['nomor_po'] . ')') : '';
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Penerbitan PO Kegiatan',
                    'deskripsi'  => 'Petunjuk Operasional' . $nomorPo . ' diterbitkan dan disetujui PPK BLU sebagai panduan pelaksanaan pekerjaan.',
                    'pelaku'     => $auditStages[8]['pengirim_nama'] ?: $pelakuTunjukKetupel,
                    'role'       => 'Ketua Tim OPTI',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;

            case 10:
                // Tahap 10: Laporan Akhir
                $pelakuLap = $isStarted
                    ? (!empty($order['laporan_akhir_selesai_oleh']) ? $order['laporan_akhir_selesai_oleh'] : (!empty($order['laporan_akhir_oleh']) ? $order['laporan_akhir_oleh'] : (!empty($order['ketua_pelaksana_nama']) ? $order['ketua_pelaksana_nama'] : $picDefault)))
                    : $picDefault;
                $hasLapUpload = $isStarted && (!empty($order['laporan_akhir_file']) || !empty($extra['laporan_akhir']['ada']) || $isDone);
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Pelaksanaan Pekerjaan & Penyusunan Laporan',
                    'deskripsi'  => 'PO Kegiatan sudah aktif. Tim pelaksana menjalankan pekerjaan teknis dan menyusun Laporan Akhir.',
                    'pelaku'     => $pelakuLap,
                    'role'       => 'Tim Pelaksana',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Unggah & Penyelesaian Laporan Akhir',
                    'deskripsi'  => 'Berkas Laporan Akhir hasil pekerjaan diunggah dan ditandai selesai oleh tim pelaksana.',
                    'pelaku'     => $pelakuLap,
                    'role'       => 'Tim Pelaksana',
                    'waktu'      => $hasLapUpload ? (!empty($order['laporan_akhir_selesai_at']) ? $order['laporan_akhir_selesai_at'] : (!empty($order['laporan_akhir_at']) ? $order['laporan_akhir_at'] : $waktuProses)) : null,
                    'status'     => $isDone ? 'done' : ($hasLapUpload ? 'done' : ($isCurrent ? 'current' : 'waiting'))
                ];
                break;

            case 11:
                // Tahap 11: Berita Acara Serah Terima (BAST)
                $pelakuLapT11 = $isStarted
                    ? (!empty($order['ketua_pelaksana_nama']) ? $order['ketua_pelaksana_nama'] : 'Tim Pelaksana Teknis')
                    : 'Tim Pelaksana Teknis';
                $pelakuBastT11 = $auditStages[9]['pengirim_nama'] ?: 'Tim Mitra';
                $milestones[] = [
                    'urutan'     => 1,
                    'judul'      => 'Pekerjaan & Laporan Selesai',
                    'deskripsi'  => 'Seluruh kegiatan pengujian/layanan telah selesai dilakukan dan Laporan Akhir siap diserahterimakan.',
                    'pelaku'     => $pelakuLapT11,
                    'role'       => 'Tim Pelaksana',
                    'waktu'      => $waktuDisposisiVal,
                    'status'     => $statusDisposisi
                ];
                $nomorBast = !empty($order['nomor_bast']) ? (' (No. ' . $order['nomor_bast'] . ')') : '';
                $milestones[] = [
                    'urutan'     => 2,
                    'judul'      => 'Penerbitan BAST & Serah Terima',
                    'deskripsi'  => 'Berita Acara Serah Terima' . $nomorBast . ' sudah dibuat dan hasil pekerjaan diserahkan ke pelanggan.',
                    'pelaku'     => $pelakuBastT11,
                    'role'       => 'Tim Mitra',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                $milestones[] = [
                    'urutan'     => 3,
                    'judul'      => 'Order Selesai & Ditutup',
                    'deskripsi'  => 'Semua proses teknis dan administrasi telah tuntas, order dinyatakan selesai.',
                    'pelaku'     => $isDone ? $pelakuBastT11 : 'Tim Mitra',
                    'role'       => 'Tim Mitra',
                    'waktu'      => $isDone ? $waktuProses : null,
                    'status'     => $isDone ? 'done' : ($isCurrent ? 'current' : 'waiting')
                ];
                break;
        }
        return $milestones;
    }

}
