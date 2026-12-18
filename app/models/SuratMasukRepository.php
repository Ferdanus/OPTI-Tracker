<?php

/**
 * Repository SuratMasukRepository
 * Mengelola interaksi dengan tabel eksternal surat_masuk (database sekretariat)
 * dan sinkronisasi ke tabel internal order_layanan (database Mini OPTI)
 */
class SuratMasukRepository {

    protected $dbMain;
    protected $dbSekretariat;
    protected $tableSekretariat;
    protected $dbMainName = 'silopti2026';
    protected $dbSekretariatName = 'sil2020';

    public function __construct(\DB\SQL $dbMain, ?\DB\SQL $dbSekretariat = null) {
        $this->dbMain = $dbMain;
        $this->dbSekretariat = $dbSekretariat ?: $dbMain;
        $f3 = \Base::instance();
        $this->tableSekretariat = $f3->get('db_sippisan_table') ?: ($f3->get('db_sekretariat_table') ?: 'tb_arsipsurat');

        try {
            $r1 = $this->dbMain->exec("SELECT DATABASE() as d");
            if (!empty($r1[0]['d'])) $this->dbMainName = $r1[0]['d'];
        } catch (\Exception $e) {}

        try {
            if ($this->dbSekretariat) {
                $r2 = $this->dbSekretariat->exec("SELECT DATABASE() as d");
                if (!empty($r2[0]['d'])) $this->dbSekretariatName = $r2[0]['d'];
            }
        } catch (\Exception $e) {}
    }

    /**
     * Cek apakah koneksi database eksternal aktif
     */
    public function isConnected(): bool {
        return $this->dbSekretariat !== null;
    }

    private function beginTransaction(): void {
        $this->dbSekretariat->begin();
        if ($this->dbMain !== $this->dbSekretariat) {
            $this->dbMain->begin();
        }
    }

    private function commitTransaction(): void {
        $this->dbSekretariat->commit();
        if ($this->dbMain !== $this->dbSekretariat) {
            $this->dbMain->commit();
        }
    }

    private function rollbackTransaction(): void {
        try {
            $this->dbSekretariat->rollback();
        } catch (\Exception $e) {}
        if ($this->dbMain !== $this->dbSekretariat) {
            try {
                $this->dbMain->rollback();
            } catch (\Exception $e) {}
        }
    }

    /**
     * Cek apakah menggunakan tabel tb_arsipsurat (standar SIL)
     */
    public function isArsipSurat(): bool {
        return strpos($this->tableSekretariat, 'tb_arsipsurat') !== false;
    }

    /**
     * Ambil daftar surat masuk OPTI yang belum diklaim
     * Urutan: tanggal_surat DESC, id DESC (Terbaru di atas)
     */
    /**
     * Ambil daftar surat masuk OPTI yang belum diklaim
     * Urutan: tanggal_surat DESC, id DESC (Terbaru di atas)
     */
    public function getDaftarSuratOpti(?string $filterTahun = null, ?string $filterBulan = null): array {
        if (!$this->isConnected()) {
            return array();
        }
    
        if ($this->isArsipSurat()) {
            $sql = "SELECT a.*, 
                           a.id_arsip AS id,
                           COALESCE(NULLIF(c.nmcustomer, ''), 'Belum Diketahui') AS pengirim,
                           c.pt_cv,
                           COALESCE(NULLIF(a.kontak_person, ''), NULLIF(c.contactperson_opti, ''), NULLIF(c.contactperson, ''), '-') AS pic_pengirim,
                           COALESCE(NULLIF(a.hp_kontakperson, ''), NULLIF(c.nohpcontactperson_opti, ''), NULLIF(c.notelpcustomer, ''), '-') AS no_telp_pengirim,
                           COALESCE(NULLIF(a.email_kontakperson, ''), NULLIF(c.emailcustomer, ''), '-') AS email_pengirim,
                           a.nama_berkas AS file_path,
                           a.nama_layanan_opti,
                           CASE 
                               WHEN a.nama_layanan_opti = 'lingkungan' THEN 'OPTI Lingkungan'
                               WHEN a.nama_layanan_opti = 'selulosa' THEN 'OPTI Selulosa'
                               ELSE 'Belum Ditentukan'
                           END AS nama_layanan_label
                    FROM `{$this->tableSekretariat}` a
                    LEFT JOIN `{$this->dbSekretariatName}`.tb_customer c ON a.id_customer = c.id_customer
                    WHERE a.id_layanan = 1
                      AND a.nama_layanan_opti IS NOT NULL
                      AND a.surat_permohonan = 'Y'
                      AND a.status_klaim = 'N'
                      AND COALESCE(a.status_disposisi_surat, '') != 'ditolak'";
    
            $params = array();
            $idx = 1;
            if (!empty($filterTahun) && $filterTahun !== 'all') {
                $sql .= " AND YEAR(a.tanggal_surat) = ?";
                $params[$idx++] = (int)$filterTahun;
            }
            if (!empty($filterBulan) && $filterBulan !== 'all') {
                $sql .= " AND MONTH(a.tanggal_surat) = ?";
                $params[$idx++] = (int)$filterBulan;
            }
            $sql .= " ORDER BY a.tanggal_surat DESC, a.id_arsip DESC";
    
            $rows = $this->dbSekretariat->exec($sql, $params);
            foreach ($rows as &$r) {
                $r['nama_pengirim_bersih'] = \Customer::formatNamaPerusahaan($r['pt_cv'] ?? '', $r['pengirim'] ?? '');
            }
            unset($r);
            return $rows;
        }
    
        $table = $this->tableSekretariat;
        $sql = "SELECT * FROM `{$table}` 
                WHERE `layanan` = 'opti' 
                  AND (`status_ambil` = 'belum' OR `status_ambil` = 0 OR `status_ambil` = '' OR `status_ambil` IS NULL)
                  AND (`status_tolak` = 0 OR `status_tolak` IS NULL)";
        
        $params = array();
        $idx = 1;
        if (!empty($filterTahun) && $filterTahun !== 'all') {
            $sql .= " AND YEAR(`tanggal_surat`) = ?";
            $params[$idx++] = (int)$filterTahun;
        }
        if (!empty($filterBulan) && $filterBulan !== 'all') {
            $sql .= " AND MONTH(`tanggal_surat`) = ?";
            $params[$idx++] = (int)$filterBulan;
        }
    
        $sql .= " ORDER BY `tanggal_surat` DESC, `id` DESC";
    
        return $this->dbSekretariat->exec($sql, $params);
    }

    /**
     * Hitung jumlah surat masuk OPTI yang belum diklaim secara cepat (COUNT query)
     */
    public function countSuratOptiBelumKlaim(?string $filterTahun = null, ?string $filterBulan = null): int {
        if (!$this->isConnected()) {
            return 0;
        }

        if ($this->isArsipSurat()) {
            $sql = "SELECT COUNT(*) as c FROM `{$this->tableSekretariat}` a
                    LEFT JOIN `{$this->dbSekretariatName}`.tb_customer c ON a.id_customer = c.id_customer
                    WHERE a.id_layanan = 1
                      AND a.nama_layanan_opti IS NOT NULL
                      AND a.surat_permohonan = 'Y'
                      AND a.status_klaim = 'N'
                      AND COALESCE(a.status_disposisi_surat, '') != 'ditolak'";

            $params = array();
            $idx = 1;
            if (!empty($filterTahun) && $filterTahun !== 'all') {
                $sql .= " AND YEAR(a.tanggal_surat) = ?";
                $params[$idx++] = (int)$filterTahun;
            }
            if (!empty($filterBulan) && $filterBulan !== 'all') {
                $sql .= " AND MONTH(a.tanggal_surat) = ?";
                $params[$idx++] = (int)$filterBulan;
            }

            $res = $this->dbSekretariat->exec($sql, $params);
            return (int)($res[0]['c'] ?? 0);
        }

        $table = $this->tableSekretariat;
        $sql = "SELECT COUNT(*) as c FROM `{$table}` 
                WHERE `layanan` = 'opti' 
                  AND (`status_ambil` = 'belum' OR `status_ambil` = 0 OR `status_ambil` = '' OR `status_ambil` IS NULL)
                  AND (`status_tolak` = 0 OR `status_tolak` IS NULL)";
        
        $params = array();
        $idx = 1;
        if (!empty($filterTahun) && $filterTahun !== 'all') {
            $sql .= " AND YEAR(`tanggal_surat`) = ?";
            $params[$idx++] = (int)$filterTahun;
        }
        if (!empty($filterBulan) && $filterBulan !== 'all') {
            $sql .= " AND MONTH(`tanggal_surat`) = ?";
            $params[$idx++] = (int)$filterBulan;
        }

        $res = $this->dbSekretariat->exec($sql, $params);
        return (int)($res[0]['c'] ?? 0);
    }

    /**
     * Ambil daftar permintaan masuk (yang sudah diklaim oleh tim mitra tapi belum diproses lebih lanjut)
     */
    public function getDaftarPermintaanMasuk(?int $userId = null, ?string $filterTahun = null, ?string $filterBulan = null): array {
        $sql = "SELECT o.*, 
                       c.nmcustomer, 
                       c.pt_cv, 
                       c.alamatcustomer, 
                       COALESCE(NULLIF(c.contactperson_opti, ''), NULLIF(c.contactperson, ''), c.nama_pribadi, '-') AS pic,
                       COALESCE(NULLIF(c.nohpcontactperson_opti, ''), NULLIF(c.nohpcontactperson, ''), c.notelpcustomer, '-') AS telepon,
                       COALESCE(NULLIF(c.emailcustomer, ''), c.emailcustomer_sertifikasi, '-') AS email,
                       u.nama_user as nama_pengklaim
                FROM `order_layanan` o
                LEFT JOIN `tb_customer` c ON o.id_customer = c.id_customer
                LEFT JOIN `tb_arsipuser` u ON o.diklaim_oleh = u.id_user
                WHERE o.status IN ('permintaan_masuk', 'draft_disimpan')";

        $params = array();
        $idx = 1;
        if ($userId !== null) {
            $sql .= " AND o.diklaim_oleh = ?";
            $params[$idx++] = $userId;
        }

        if (!empty($filterTahun) && $filterTahun !== 'all') {
            $sql .= " AND YEAR(COALESCE(o.tanggal_klaim, o.tanggal_masuk, o.created_at)) = ?";
            $params[$idx++] = (int)$filterTahun;
        }
        if (!empty($filterBulan) && $filterBulan !== 'all') {
            $sql .= " AND MONTH(COALESCE(o.tanggal_klaim, o.tanggal_masuk, o.created_at)) = ?";
            $params[$idx++] = (int)$filterBulan;
        }

        $sql .= " ORDER BY o.tanggal_klaim DESC, o.id DESC";

        $rows = $this->dbMain->exec($sql, $params);
        foreach ($rows as &$r) {
            $r['nama_pengirim_bersih'] = \Customer::formatNamaPerusahaan($r['pt_cv'] ?? '', $r['nmcustomer'] ?? '');
        }
        unset($r);
        return $rows;
    }

    /**
     * Ambil daftar riwayat surat yang sudah selesai diklaim dan telah maju ke tahapan lanjutan
     */
    public function getDaftarRiwayatSurat(?string $filterTahun = null, ?string $filterBulan = null): array {
        $sql = "SELECT o.*, 
                       c.nmcustomer, 
                       c.pt_cv, 
                       c.alamatcustomer, 
                       COALESCE(NULLIF(c.contactperson_opti, ''), NULLIF(c.contactperson, ''), c.nama_pribadi, '-') AS pic,
                       COALESCE(NULLIF(c.nohpcontactperson_opti, ''), NULLIF(c.nohpcontactperson, ''), c.notelpcustomer, '-') AS telepon,
                       COALESCE(NULLIF(c.emailcustomer, ''), c.emailcustomer_sertifikasi, '-') AS email,
                       u.nama_user as nama_pengklaim,
                       p.nomor_po,
                       p.id as po_id
                FROM `order_layanan` o
                LEFT JOIN `tb_customer` c ON o.id_customer = c.id_customer
                LEFT JOIN `tb_arsipuser` u ON o.diklaim_oleh = u.id_user
                LEFT JOIN `po` p ON o.id = p.order_id
                WHERE o.id_surat_masuk IS NOT NULL AND o.status NOT IN ('permintaan_masuk', 'draft_disimpan', 'ditolak')";

        $params = array();
        $idx = 1;
        if (!empty($filterTahun) && $filterTahun !== 'all') {
            $sql .= " AND YEAR(COALESCE(o.tanggal_klaim, o.tanggal_masuk, o.created_at)) = ?";
            $params[$idx++] = (int)$filterTahun;
        }
        if (!empty($filterBulan) && $filterBulan !== 'all') {
            $sql .= " AND MONTH(COALESCE(o.tanggal_klaim, o.tanggal_masuk, o.created_at)) = ?";
            $params[$idx++] = (int)$filterBulan;
        }

        $sql .= " ORDER BY o.tanggal_klaim DESC, o.id DESC";

        $rows = $this->dbMain->exec($sql, $params);
        foreach ($rows as &$r) {
            $r['nama_pengirim_bersih'] = \Customer::formatNamaPerusahaan($r['pt_cv'] ?? '', $r['nmcustomer'] ?? '');
        }
        unset($r);
        return $rows;
    }

    /**
     * Proses klaim surat masuk menjadi order_layanan (dengan Transaction & Row Locking)
     * Tim Mitra memilih instansi pelanggan terdaftar dari tb_customer
     */
    public function klaimSurat(int $suratId, int $userId, ?int $selectedCustomerId = null, ?string $pilihanLayanan = null, string $mediaPermohonan = 'surat', array $extraKontak = []): int {
        if (!$this->isConnected()) {
            throw new \Exception("Koneksi database sekretariat tidak tersedia.");
        }
    
        $waktuSekarang = date('Y-m-d H:i:s');
    
        $this->beginTransaction();
    
        try {
            if ($this->isArsipSurat()) {
                $rows = $this->dbSekretariat->exec(
                    "SELECT a.*, a.id_arsip as id FROM `{$this->tableSekretariat}` a 
                     WHERE a.id_arsip = ?
                       AND a.id_layanan = 1
                       AND a.surat_permohonan = 'Y'
                       AND a.nama_layanan_opti IS NOT NULL
                       AND a.status_klaim = 'N'
                       AND COALESCE(a.status_disposisi_surat, '') != 'ditolak'
                     FOR UPDATE",
                    [1 => $suratId]
                );
    
                if (empty($rows)) {
                    throw new \Exception("Surat sudah diklaim, ditolak, atau tidak ditemukan.");
                }
    
                $surat = $rows[0];
    
                $idCustomer = $selectedCustomerId ? (int)$selectedCustomerId : (int)($surat['id_customer'] ?? 0);
                if ($idCustomer <= 0) {
                    throw new \Exception("Pilih instansi pelanggan terdaftar dari master tb_customer terlebih dahulu.");
                }
    
                $custRows = $this->dbMain->exec(
                    "SELECT id_customer, kodex_perusahaan, nmcustomer, pt_cv, alamatcustomer, contactperson, contactperson_opti, notelpcustomer, nohpcontactperson_opti, emailcustomer, id_layanan_optimalisasi
                     FROM `tb_customer` 
                     WHERE `id_customer` = ?",
                    [1 => $idCustomer]
                );
    
                if (empty($custRows)) {
                    throw new \Exception("Instansi pelanggan #{$idCustomer} tidak ditemukan dalam database master tb_customer.");
                }
    
                $customer = $custRows[0];
                if (empty($customer['kodex_perusahaan'])) {
                    throw new \Exception("Perusahaan {$customer['nmcustomer']} belum memiliki Kode Pelanggan (kodex_perusahaan). Hanya surat dari pelanggan resmi yang dapat diterima.");
                }
    
                if ((int)$customer['id_layanan_optimalisasi'] !== 1) {
                    throw new \Exception("Perusahaan {$customer['nmcustomer']} belum terdaftar untuk Layanan Optimalisasi Teknologi Industri (OPTI).");
                }
    
                $orderModel = new \OrderLayanan($this->dbMain);
                $nomorPermintaan = $orderModel->generateNomorPermintaan($surat['tanggal_surat'] ?: date('Y-m-d'));
                $nomorOrder = null;
    
                $jenisLayanan = (!empty($pilihanLayanan) && in_array($pilihanLayanan, ['selulosa', 'lingkungan'])) ? $pilihanLayanan : 'belum_ditentukan';
    
                $this->dbMain->exec(
                    "INSERT INTO `order_layanan` (
                        `id_customer`, `id_surat_masuk`, `nomor_permintaan`, `nomor_order`, `tanggal_masuk`, 
                        `judul_kegiatan`, `deskripsi`, `spm_layanan`, `jenis_layanan_opti`, `media_permohonan`,
                        `lokasi_pelaksanaan`, `jumlah_pekerjaan`, `estimasi_biaya`, 
                        `status`, `diklaim_oleh`, `tanggal_klaim`, `created_at`
                    ) VALUES (
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        'internal', '1 paket kegiatan', 0.00,
                        'permintaan_masuk', ?, ?, ?
                    )",
                    array(
                        1  => $idCustomer,
                        2  => $suratId,
                        3  => $nomorPermintaan,
                        4  => $nomorOrder,
                        5  => $surat['tanggal_surat'] ?: date('Y-m-d'),
                        6  => $surat['perihal'] ?: 'Permohonan Layanan OPTI',
                        7  => '',
                        8  => 'Lainnya',
                        9  => $jenisLayanan,
                        10 => $mediaPermohonan,
                        11 => $userId,
                        12 => $waktuSekarang,
                        13 => $waktuSekarang
                    )
                );
                $orderId = (int)($this->dbMain->exec("SELECT LAST_INSERT_ID() as id")[0]['id'] ?? 0);

                // Simpan nama perusahaan pengirim surat asli (sebelum id_customer di tb_arsipsurat diubah) + PIC klien editable ke order_layanan
                if ($orderId > 0) {
                    try {
                        $origSenderName = '';
                        $origCustId = (int)($surat['id_customer'] ?? 0);
                        if ($origCustId > 0) {
                            $rOrigC = $this->dbSekretariat->exec("SELECT pt_cv, nmcustomer FROM tb_customer WHERE id_customer = ? LIMIT 1", [1 => $origCustId]);
                            if (!empty($rOrigC[0]['nmcustomer'])) {
                                $origSenderName = class_exists('Customer')
                                    ? \Customer::formatNamaPerusahaan((string)($rOrigC[0]['pt_cv'] ?? ''), (string)$rOrigC[0]['nmcustomer'])
                                    : trim((string)($rOrigC[0]['pt_cv'] ?? '') . ' ' . (string)$rOrigC[0]['nmcustomer']);
                            }
                        }
                        if ($origSenderName === '' && !empty($surat['nama_pengirim'])) {
                            $origSenderName = trim((string)$surat['nama_pengirim']);
                        }
                        $picKlienSave = trim((string)($extraKontak['pic_klien'] ?? ''));
                        $telpPicSave  = trim((string)($extraKontak['telepon_pic_klien'] ?? ''));
                        $emailPicSave = trim((string)($extraKontak['email_pic_klien'] ?? ''));
                        if ($picKlienSave === '-') $picKlienSave = '';
                        if ($telpPicSave === '-') $telpPicSave = '';
                        if ($emailPicSave === '-') $emailPicSave = '';
                        $this->dbMain->exec(
                            "UPDATE order_layanan
                             SET pic_klien = NULLIF(?, ''),
                                 telepon_pic_klien = NULLIF(?, ''),
                                 email_pic_klien = NULLIF(?, ''),
                                 perusahaan_pengirim_surat = NULLIF(?, '')
                             WHERE id = ?",
                            [1 => $picKlienSave, 2 => $telpPicSave, 3 => $emailPicSave, 4 => $origSenderName, 5 => $orderId]
                        );
                    } catch (\Throwable $ePicSave) {}
                }
    
                // Surat penawaran diterbitkan pada Tahap 5 oleh Tim Mitra
    
                $this->dbSekretariat->exec(
                    "UPDATE `{$this->tableSekretariat}` 
                     SET `id_customer` = ?,
                         `id_pemasaran_order` = ?, 
                         `status_disposisi_surat` = 'diklaim', 
                         `status_klaim` = 'Y',
                         `sie_kerjasama_tanggal_baca` = ?, 
                         `sie_kerjasama_pc_tanggal_kirim` = ?,
                         `progres` = 'Permintaan'
                     WHERE `id_arsip` = ?",
                    [1 => $idCustomer, 2 => $orderId, 3 => $waktuSekarang, 4 => $waktuSekarang, 5 => $suratId]
                );
    
                $this->commitTransaction();
    
                return $orderId;
            }
    
            // ---- Jalur non-arsip-surat (sistem lama, layanan != OPTI) ----
            $table = $this->tableSekretariat;
            $rows = $this->dbSekretariat->exec(
                "SELECT * FROM `{$table}` WHERE `id` = ? AND `status_ambil` = 0 FOR UPDATE",
                array(1 => $suratId)
            );
    
            if (empty($rows)) {
                $this->rollbackTransaction();
                throw new \Exception("Surat sudah diklaim oleh pengguna lain atau tidak ditemukan.");
            }
    
            $surat = $rows[0];
    
            $updateSql = "UPDATE `{$table}` SET `status_ambil` = 1";
            $updateParams = array();
            $paramIndex = 1;
    
            $checkCols = $this->dbSekretariat->exec("SHOW COLUMNS FROM `{$table}` LIKE 'diambil_oleh'");
            if (!empty($checkCols)) {
                $updateSql .= ", `diambil_oleh` = ?, `tanggal_ambil` = ?";
                $updateParams[$paramIndex++] = $userId;
                $updateParams[$paramIndex++] = $waktuSekarang;
            }
            $updateSql .= " WHERE `id` = ?";
            $updateParams[$paramIndex] = $suratId;
    
            $this->dbSekretariat->exec($updateSql, $updateParams);
    
            $namaPengirim = trim($surat['pengirim'] ?? ($surat['nama_pengirim'] ?? ''));
            $ptCv         = trim($surat['pt_cv'] ?? '');
            $alamat       = trim($surat['alamat_pengirim'] ?? '');
            $pic          = trim($surat['pic_pengirim'] ?? ($surat['contact_person'] ?? ''));
            $telepon      = trim($surat['no_telp_pengirim'] ?? ($surat['telepon'] ?? ''));
            $email        = trim($surat['email_pengirim'] ?? ($surat['email'] ?? ''));
    
            if (empty($ptCv)) {
                if (preg_match('/^(PT\.?|PT|PERSEROAN TERBATAS)\s+/i', $namaPengirim)) {
                    $ptCv = 'PT';
                    $cleanName = preg_replace('/^(PT\.?|PT|PERSEROAN TERBATAS)\s+/i', '', $namaPengirim);
                } elseif (preg_match('/^(CV\.?|CV|COMMANDITAIRE VENNOOTSCHAP)\s+/i', $namaPengirim)) {
                    $ptCv = 'CV';
                    $cleanName = preg_replace('/^(CV\.?|CV|COMMANDITAIRE VENNOOTSCHAP)\s+/i', '', $namaPengirim);
                } elseif (preg_match('/^(UD\.?|UD)\s+/i', $namaPengirim)) {
                    $ptCv = 'UD';
                    $cleanName = preg_replace('/^(UD\.?|UD)\s+/i', '', $namaPengirim);
                } else {
                    $ptCv = 'PT';
                    $cleanName = $namaPengirim;
                }
            } else {
                $cleanName = preg_replace('/^(PT\.?|PT|CV\.?|CV|UD\.?|UD)\s+/i', '', $namaPengirim);
            }
            $cleanName = trim($cleanName);
    
            $custRows = $this->dbMain->exec(
                "SELECT id_customer, pt_cv, alamatcustomer, contactperson, contactperson_opti, notelpcustomer, nohpcontactperson_opti, emailcustomer 
                 FROM `tb_customer` 
                 WHERE LOWER(TRIM(nmcustomer)) = LOWER(?) 
                    OR LOWER(TRIM(nmcustomer)) = LOWER(?)
                    OR (LOWER(nmcustomer) LIKE LOWER(?) AND LENGTH(?) >= 4)
                 LIMIT 1",
                array(
                    1 => $namaPengirim, 
                    2 => $cleanName,
                    3 => '%' . $cleanName . '%',
                    4 => $cleanName
                )
            );
    
            if (!empty($custRows)) {
                $idCustomer = (int)$custRows[0]['id_customer'];
    
                $updateCustSql = "UPDATE `tb_customer` SET `id_layanan_optimalisasi` = 1";
                $updateCustParams = [];
                $pIdx = 1;
    
                if (!empty($ptCv)) {
                    $updateCustSql .= ", `pt_cv` = ?";
                    $updateCustParams[$pIdx++] = $ptCv;
                }
                if (!empty($alamat)) {
                    $updateCustSql .= ", `alamatcustomer` = ?";
                    $updateCustParams[$pIdx++] = $alamat;
                }
                if (!empty($pic)) {
                    $updateCustSql .= ", `contactperson_opti` = ?, `contactperson` = ?";
                    $updateCustParams[$pIdx++] = $pic;
                    $updateCustParams[$pIdx++] = $pic;
                }
                if (!empty($telepon)) {
                    $updateCustSql .= ", `nohpcontactperson_opti` = ?, `notelpcustomer` = ?";
                    $updateCustParams[$pIdx++] = $telepon;
                    $updateCustParams[$pIdx++] = $telepon;
                }
                if (!empty($email)) {
                    $updateCustSql .= ", `emailcustomer` = ?";
                    $updateCustParams[$pIdx++] = $email;
                }
                $updateCustSql .= " WHERE `id_customer` = ?";
                $updateCustParams[$pIdx] = $idCustomer;
    
                $this->dbMain->exec($updateCustSql, $updateCustParams);
            } else {
                $this->dbMain->exec(
                    "INSERT INTO `tb_customer` (
                        `nmcustomer`, `pt_cv`, `alamatcustomer`, 
                        `contactperson`, `contactperson_opti`, 
                        `notelpcustomer`, `nohpcontactperson_opti`, 
                        `emailcustomer`, `id_layanan_optimalisasi`, `showhide`, `tglinput`
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'show', ?)",
                    array(
                        1  => $cleanName ?: ($namaPengirim ?: 'Instansi / Perusahaan Pemohon'),
                        2  => $ptCv ?: 'PT',
                        3  => $alamat ?: '',
                        4  => $pic ?: '',
                        5  => $pic ?: '',
                        6  => $telepon ?: '',
                        7  => $telepon ?: '',
                        8  => $email ?: '',
                        9  => $waktuSekarang
                    )
                );
                $idCustomer = (int)($this->dbMain->exec("SELECT LAST_INSERT_ID() as id")[0]['id'] ?? 0);
            }
    
            $orderModel = new \OrderLayanan($this->dbMain);
            $nomorPermintaan = $orderModel->generateNomorPermintaan($surat['tanggal_surat'] ?: date('Y-m-d'));
            $nomorOrder = null;
            $jenisLayanan = 'belum_ditentukan';
            $perihal = $surat['perihal'] ?? '';
    
            $this->dbMain->exec(
                "INSERT INTO `order_layanan` (
                    `id_customer`, `id_surat_masuk`, `nomor_permintaan`, `nomor_order`, `tanggal_masuk`, 
                    `judul_kegiatan`, `deskripsi`, `spm_layanan`, `jenis_layanan_opti`, `media_permohonan`,
                    `lokasi_pelaksanaan`, `jumlah_pekerjaan`, `estimasi_biaya`, 
                    `status`, `diklaim_oleh`, `tanggal_klaim`, `created_at`
                ) VALUES (
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    'internal', '1 paket kegiatan', 0.00,
                    'permintaan_masuk', ?, ?, ?
                )",
                array(
                    1  => $idCustomer,
                    2  => $suratId,
                    3  => $nomorPermintaan,
                    4  => $nomorOrder,
                    5  => $surat['tanggal_surat'] ?: date('Y-m-d'),
                    6  => $perihal ?: 'Permohonan Layanan OPTI',
                    7  => '',
                    8  => 'Lainnya',
                    9  => $jenisLayanan,
                    10 => $mediaPermohonan,
                    11 => $userId,
                    12 => $waktuSekarang,
                    13 => $waktuSekarang
                )
            );
            $orderId = (int)($this->dbMain->exec("SELECT LAST_INSERT_ID() as id")[0]['id'] ?? 0);
    
                // Surat penawaran diterbitkan pada Tahap 5 oleh Tim Mitra
    
            $this->commitTransaction();
    
            return $orderId;
    
        } catch (\Exception $e) {
            $this->rollbackTransaction();
            throw $e;
        }
    }

    /**
     * Batalkan klaim surat masuk (dengan State Guard)
     * Hanya diizinkan jika status order masih 'permintaan_masuk'
     */
    public function batalkanKlaim(int $orderId, int $userId, bool $isSuperadmin = false): bool {
        if (!$this->isConnected()) {
            throw new \Exception("Koneksi database sekretariat tidak tersedia.");
        }

        $table = $this->tableSekretariat;

        $this->beginTransaction();

        try {
            // 1. Cek State Guard pada order_layanan internal
            $orders = $this->dbMain->exec(
                "SELECT * FROM `order_layanan` WHERE `id` = ? FOR UPDATE",
                array(1 => $orderId)
            );

            if (empty($orders)) {
                throw new \Exception("Data order tidak ditemukan.");
            }

            $order = $orders[0];

            $idSuratMasuk = (int)($order['id_surat_masuk'] ?? 0);
            if ($idSuratMasuk <= 0) {
                throw new \Exception("Order ini bukan berasal dari klaim surat masuk sehingga tidak dapat dibatalkan lewat batal klaim.");
            }

            if (!$isSuperadmin && !empty($order['diklaim_oleh']) && (int)$order['diklaim_oleh'] !== $userId) {
                throw new \Exception("Akses Ditolak: Hanya petugas yang mengklaim surat ini atau Superadmin yang dapat membatalkan klaim.");
            }

            if (!in_array($order['status'] ?? '', ['permintaan_masuk', 'draft_disimpan'], true)) {
                throw new \Exception("Klaim surat tidak dapat dibatalkan karena order sudah diproses ke tahap lanjutan (Status: " . htmlspecialchars($order['status']) . ").");
            }

            if ($this->isArsipSurat()) {
                if ($idSuratMasuk > 0) {
                    $this->dbSekretariat->exec(
                        "UPDATE `{$this->tableSekretariat}` 
                         SET `id_pemasaran_order` = NULL, 
                             `status_disposisi_surat` = NULL,
                             `status_klaim` = 'N',
                             `progres` = 'Permintaan'
                         WHERE `id_arsip` = ?",
                        [1 => $idSuratMasuk]
                    );
                }
                $this->dbMain->exec("DELETE FROM `order_layanan` WHERE `id` = ?", [1 => $orderId]);
                $this->commitTransaction();
                return true;
            }

            // 2. Kembalikan status_ambil di database eksternal
            if ($idSuratMasuk > 0) {
                $updateSql = "UPDATE `{$table}` SET `status_ambil` = 0";
                $checkCols = $this->dbSekretariat->exec("SHOW COLUMNS FROM `{$table}` LIKE 'diambil_oleh'");
                if (!empty($checkCols)) {
                    $updateSql .= ", `diambil_oleh` = NULL, `tanggal_ambil` = NULL";
                }
                $updateSql .= " WHERE `id` = ?";

                $this->dbSekretariat->exec($updateSql, array(1 => $idSuratMasuk));
            }

            // 3. Hapus order draft 'permintaan_masuk' di Mini OPTI
            $this->dbMain->exec("DELETE FROM `order_layanan` WHERE `id` = ?", array(1 => $orderId));

            // 4. Commit transaksi
            $this->commitTransaction();

            return true;

        } catch (\Exception $e) {
            $this->rollbackTransaction();
            throw $e;
        }
    }

    /**
     * Ambil data 1 surat berdasarkan ID
     */
    public function getSuratById(int $id): ?array {
        if ($this->isArsipSurat()) {
            $sql = "SELECT a.*, 
                           a.id_arsip AS id,
                           COALESCE(c.nmcustomer, 'Instansi / Perusahaan') AS pengirim,
                           c.pt_cv,
                           COALESCE(c.alamatcustomer, '-') AS alamat_pengirim,
                           COALESCE(NULLIF(a.kontak_person, ''), NULLIF(c.contactperson, ''), NULLIF(c.contactperson_opti, ''), NULLIF(c.nama_pribadi, ''), '-') AS pic_pengirim,
                           COALESCE(NULLIF(a.hp_kontakperson, ''), NULLIF(c.nohpcontactperson, ''), NULLIF(c.nohpcontactperson_opti, ''), NULLIF(c.notelpcustomer, ''), '-') AS no_telp_pengirim,
                           COALESCE(NULLIF(a.email_kontakperson, ''), NULLIF(c.emailcustomer, ''), NULLIF(c.emailcustomer_sertifikasi, ''), '-') AS email_pengirim,
                           a.nama_berkas AS file_path,
                           a.nama_layanan,
                           CASE 
                               WHEN a.nama_layanan = 'OPTI_lingkungan' THEN 'OPTI Lingkungan'
                               WHEN a.nama_layanan = 'OPTI_Selulosa' THEN 'OPTI Selulosa'
                               ELSE 'OPTI'
                           END AS nama_layanan_label
                    FROM `{$this->tableSekretariat}` a
                    LEFT JOIN `{$this->dbSekretariatName}`.tb_customer c ON a.id_customer = c.id_customer
                    WHERE a.id_arsip = ?";
            if ($this->dbSekretariat) {
                $res = $this->dbSekretariat->exec($sql, [1 => $id]);
                if (!empty($res)) return $res[0];
            }
            $res = $this->dbMain->exec($sql, [1 => $id]);
            return !empty($res) ? $res[0] : null;
        }

        if ($this->dbSekretariat) {
            $res = $this->dbSekretariat->exec("SELECT * FROM `surat_masuk` WHERE id = ?", [$id]);
            if (!empty($res)) return $res[0];
        }
        $res = $this->dbMain->exec("SELECT * FROM `surat_masuk` WHERE id = ?", [$id]);
        return !empty($res) ? $res[0] : null;
    }

    /**
     * Ambil daftar surat masuk yang ditolak beserta alasan penolakannya
     */
    public function getDaftarSuratDitolak(?string $filterTahun = null, ?string $filterBulan = null): array {
        if (!$this->isConnected()) {
            return array();
        }

        if ($this->isArsipSurat()) {
            $sql = "SELECT a.*, 
                           a.id_arsip AS id,
                           COALESCE(c.nmcustomer, 'Instansi / Perusahaan') AS pengirim,
                           c.pt_cv,
                           COALESCE(c.alamatcustomer, '-') AS alamat_pengirim,
                           COALESCE(NULLIF(a.kontak_person, ''), c.contactperson, '-') AS pic_pengirim,
                           a.keterangan_proses AS alasan_tolak,
                           a.tanggal_update AS tanggal_tolak,
                           'Tim Mitra' AS nama_penolak
                    FROM `{$this->tableSekretariat}` a
                    LEFT JOIN `{$this->dbSekretariatName}`.tb_customer c ON a.id_customer = c.id_customer
                    WHERE a.status_disposisi_surat = 'ditolak'";

            $params = [];
            $idx = 1;
            if (!empty($filterTahun) && $filterTahun !== 'all') {
                $sql .= " AND YEAR(COALESCE(a.tanggal_update, a.tanggal_surat)) = ?";
                $params[$idx++] = (int)$filterTahun;
            }
            if (!empty($filterBulan) && $filterBulan !== 'all') {
                $sql .= " AND MONTH(COALESCE(a.tanggal_update, a.tanggal_surat)) = ?";
                $params[$idx++] = (int)$filterBulan;
            }
            $sql .= " ORDER BY a.tanggal_update DESC, a.id_arsip DESC";
            return $this->dbSekretariat->exec($sql, $params);
        }

        $table = $this->tableSekretariat;
        $sql = "SELECT s.*, 
                       s.alasan_tolak, 
                       s.tanggal_tolak, 
                       s.ditolak_oleh
                FROM `{$table}` s
                WHERE s.status_tolak = 1";
        
        $params = array();
        $idx = 1;
        if (!empty($filterTahun) && $filterTahun !== 'all') {
            $sql .= " AND YEAR(COALESCE(s.tanggal_tolak, s.tanggal_surat)) = ?";
            $params[$idx++] = (int)$filterTahun;
        }
        if (!empty($filterBulan) && $filterBulan !== 'all') {
            $sql .= " AND MONTH(COALESCE(s.tanggal_tolak, s.tanggal_surat)) = ?";
            $params[$idx++] = (int)$filterBulan;
        }

        $sql .= " ORDER BY s.tanggal_tolak DESC, s.id DESC";

        $rows = $this->dbSekretariat->exec($sql, $params);
        if (empty($rows)) {
            return array();
        }

        // Ambil pemetaan nama penolak dari database utama
        $users = $this->dbMain->exec("SELECT id_user, nama_user FROM `tb_arsipuser`");
        $userMap = [];
        foreach ($users as $u) {
            $userMap[$u['id_user']] = $u['nama_user'];
        }

        foreach ($rows as &$r) {
            $uid = (int)($r['ditolak_oleh'] ?? 0);
            $r['nama_penolak'] = $userMap[$uid] ?? 'Tim Mitra';
        }

        return $rows;
    }

    /**
     * Menolak permohonan surat masuk dan menyimpan alasan penolakan
     */
    public function tolakSurat(int $suratId, int $userId, string $alasan): bool {
        $waktuSekarang = date('Y-m-d H:i:s');
        $alasan = trim($alasan);

        // State guard: cegah penolakan surat jika order terkait sudah DEAL / masuk pembayaran / SPM / selesai
        $linkedOrders = $this->dbMain->exec(
            "SELECT id, status, status_penawaran, status_keuangan, tanggal_spm_mulai, tanggal_terima_sampel
             FROM `order_layanan` WHERE `id_surat_masuk` = ?",
            [1 => $suratId]
        );
        foreach ($linkedOrders as $row) {
            $statusOrd = strtolower(trim((string)($row['status'] ?? '')));
            if ($statusOrd === 'selesai') {
                throw new \Exception("Surat ini terhubung dengan Order #{$row['id']} yang sudah berstatus selesai dan tidak dapat ditolak.");
            }
            if (($row['status_penawaran'] ?? '') === 'deal'
                || in_array($row['status_keuangan'] ?? '', ['menunggu_pembayaran', 'terbayar_sebagian', 'lunas'], true)
                || !empty($row['tanggal_spm_mulai'])
                || !empty($row['tanggal_terima_sampel'])) {
                throw new \Exception("Surat ini terhubung dengan Order #{$row['id']} yang sudah memasuki tahap penawaran DEAL / pembayaran / pelaksanaan dan tidak dapat ditolak langsung.");
            }
        }

        if ($this->isArsipSurat()) {
            if ($this->isConnected()) {
                $this->dbSekretariat->exec(
                    "UPDATE `{$this->tableSekretariat}` 
                     SET `status_disposisi_surat` = 'ditolak', `keterangan_proses` = ?, `tanggal_update` = ?
                     WHERE `id_arsip` = ?",
                    [1 => $alasan, 2 => $waktuSekarang, 3 => $suratId]
                );
            }
            try {
                $this->dbMain->exec(
                    "UPDATE `order_layanan` 
                     SET `status` = 'ditolak', `alasan_tolak` = ?, `ditolak_oleh` = ?, `tanggal_tolak` = ?
                     WHERE `id_surat_masuk` = ?",
                    [1 => $alasan, 2 => $userId, 3 => $waktuSekarang, 4 => $suratId]
                );
            } catch (\Exception $e) {}
            return true;
        }

        // 1. Update di database sekretariat
        if ($this->isConnected()) {
            $table = $this->tableSekretariat;
            $this->dbSekretariat->exec(
                "UPDATE `{$table}` 
                 SET `status_tolak` = 1, `alasan_tolak` = ?, `ditolak_oleh` = ?, `tanggal_tolak` = ?
                 WHERE `id` = ?",
                array(1 => $alasan, 2 => $userId, 3 => $waktuSekarang, 4 => $suratId)
            );
        }

        // 2. Update di database lokal jika ada tabel surat_masuk
        try {
            $this->dbMain->exec(
                "UPDATE `surat_masuk` 
                 SET `status_tolak` = 1, `alasan_tolak` = ?, `ditolak_oleh` = ?, `tanggal_tolak` = ?
                 WHERE `id` = ?",
                array(1 => $alasan, 2 => $userId, 3 => $waktuSekarang, 4 => $suratId)
            );
        } catch (\Exception $e) {}

        // 3. Update juga jika ada order_layanan yang terikat dengan surat ini
        try {
            $this->dbMain->exec(
                "UPDATE `order_layanan` 
                 SET `status` = 'ditolak', `alasan_tolak` = ?, `ditolak_oleh` = ?, `tanggal_tolak` = ?
                 WHERE `id_surat_masuk` = ?",
                array(1 => $alasan, 2 => $userId, 3 => $waktuSekarang, 4 => $suratId)
            );
        } catch (\Exception $e) {}

        return true;
    }

    /**
     * Menolak order yang sudah diklaim
     */
    public function tolakOrder(int $orderId, int $userId, string $alasan): bool {
        $waktuSekarang = date('Y-m-d H:i:s');
        $alasan = trim($alasan);

        $order = $this->dbMain->exec(
            "SELECT id_surat_masuk, status, status_penawaran, status_keuangan, tanggal_spm_mulai, tanggal_terima_sampel
             FROM `order_layanan` WHERE id = ?",
            array(1 => $orderId)
        );
        if (empty($order)) {
            throw new \Exception("Order #{$orderId} tidak ditemukan.");
        }
        $row = $order[0];
        $statusOrd = strtolower(trim((string)($row['status'] ?? '')));
        if ($statusOrd === 'selesai') {
            throw new \Exception("Order sudah berstatus selesai dan tidak dapat ditolak.");
        }
        if (($row['status_penawaran'] ?? '') === 'deal'
            || in_array($row['status_keuangan'] ?? '', ['menunggu_pembayaran', 'terbayar_sebagian', 'lunas'], true)
            || !empty($row['tanggal_spm_mulai'])
            || !empty($row['tanggal_terima_sampel'])) {
            throw new \Exception("Order sudah memasuki tahap penawaran DEAL / pembayaran / pelaksanaan dan tidak dapat ditolak langsung.");
        }

        $idSuratMasuk = (int)$row['id_surat_masuk'];

        $this->dbMain->exec(
            "UPDATE `order_layanan` 
             SET `status` = 'ditolak', `alasan_tolak` = ?, `ditolak_oleh` = ?, `tanggal_tolak` = ?
             WHERE `id` = ?",
            array(1 => $alasan, 2 => $userId, 3 => $waktuSekarang, 4 => $orderId)
        );

        if ($idSuratMasuk > 0) {
            $this->tolakSurat($idSuratMasuk, $userId, $alasan);
        }

        return true;
    }
}