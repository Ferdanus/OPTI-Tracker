<?php

/**
 * Base Controller
 * Menyediakan render layout, manajemen sesi, proteksi CSRF, 
 * dan Guard Role / Permission yang terpisah rapi dari mekanisme autentikasi.
 * 
 * Sesuai Matriks Hak Akses SOP Layanan OPTI BBSPJIS:
 * - Admin/Petugas Order: Input & edit order baru, input pembayaran
 * - Ketua Tim OPTI: Lihat order timnya, buat & edit PO, susun tim & jadwal, atur field tim
 * - Approver (Kepala Balai/PPK/Ka.Bag TU): Verifikasi & validasi tiap tahap PO (approve)
 *   TODO: Konfirmasi ke user asli apakah approver juga boleh reject dengan catatan revisi (bukan cuma ya/tidak).
 * - Tim Kerja: Lihat order tugas, input laporan perkembangan & laporan akhir
 * - Admin Kontrak: Input & edit kontrak PKS
 * - Superadmin: Akses penuh
 */
class Controller {
    /** @var \Base */
    protected $f3;
    /** @var \OptiDatabase|\DB\SQL */
    protected $db;
    /** @var \DB\SQL */
    protected $dbSekretariat;

    /**
     * Matriks Hak Akses / Permission per Role (Logika Murni OPTI BBSPJIS Sesuai Arahan Mentor)
     */
    protected static $PERMISSION_MATRIX = array(
        'ketua_tim_mitra' => array(
            'surat_masuk:view', 'surat_masuk:klaim', 'surat_masuk:batal',
            'order:view', 'order:create', 'order:edit', 'order:form_pelayanan', 'order:respon_klien',
            'penawaran:view', 'penawaran:create', 'penawaran:edit', 'penawaran:cetak',
            'kontrak:view', 'kontrak:create', 'kontrak:edit',
            'klien:view', 'klien:create', 'klien:edit',
            'alert:manage'
        ),
        'tim_mitra_industri' => array(
            'surat_masuk:view', 'surat_masuk:klaim', 'surat_masuk:batal',
            'order:view', 'order:create', 'order:edit', 'order:form_pelayanan', 'order:respon_klien',
            'penawaran:view', 'penawaran:create', 'penawaran:edit', 'penawaran:cetak',
            'kontrak:view', 'kontrak:create', 'kontrak:edit',
            'klien:view', 'klien:create', 'klien:edit',
            'alert:manage'
        ),
        'admin_order' => array(
            'surat_masuk:view', 'surat_masuk:klaim', 'surat_masuk:batal',
            'order:view', 'order:create', 'order:edit', 'order:form_pelayanan', 'order:respon_klien',
            'penawaran:view', 'penawaran:create', 'penawaran:edit', 'penawaran:cetak',
            'kontrak:view', 'kontrak:create', 'kontrak:edit',
            'klien:view', 'klien:create', 'klien:edit',
            'alert:manage'
        ),
        'tim_mitra' => array(
            'surat_masuk:view', 'surat_masuk:klaim', 'surat_masuk:batal',
            'order:view', 'order:create', 'order:edit', 'order:form_pelayanan', 'order:respon_klien',
            'penawaran:view', 'penawaran:create', 'penawaran:edit', 'penawaran:cetak',
            'kontrak:view', 'kontrak:create', 'kontrak:edit',
            'klien:view', 'klien:create', 'klien:edit',
            'alert:manage'
        ),
        'ketua_tim' => array(
            'surat_masuk:view',
            'order:view', 'order:tinjau', 'order:assign_pic', 'order:proposal_review',
            'po:view', 'po:create', 'po:edit', 'po:rab', 'po:jadwal', 'po:evaluasi', 'po:sop',
            'penawaran:view',
            'klien:view',
            'alert:manage'
        ),
        'ketua_tim_keuangan' => array(
            'surat_masuk:view',
            'order:view',
            'penawaran:view',
            'pembayaran:view', 'pembayaran:create', 'pembayaran:edit',
            'po:view',
            'kontrak:view',
            'klien:view',
            'alert:manage'
        ),
        'keuangan' => array(
            'surat_masuk:view',
            'order:view',
            'penawaran:view',
            'pembayaran:view', 'pembayaran:create', 'pembayaran:edit',
            'po:view',
            'kontrak:view',
            'klien:view',
            'alert:manage'
        ),
        'humas' => array(
            'surat_masuk:view',
            'order:view',
            'penawaran:view',
            'po:view',
            'kontrak:view',
            'klien:view',
            'alert:manage'
        ),
        'kepala_balai' => array(
            'surat_masuk:view',
            'order:view',
            'penawaran:view',
            'pembayaran:view',
            'po:view',
            'kontrak:view',
            'klien:view'
        ),
        'ppk' => array(
            'surat_masuk:view',
            'order:view',
            'penawaran:view',
            'pembayaran:view',
            'po:view', 'po:evaluasi',
            'kontrak:view',
            'klien:view',
            'alert:manage'
        ),
        'user' => array(
            'surat_masuk:view',
            'order:view',
            'penawaran:view',
            'po:view',
            'kontrak:view',
            'klien:view'
        ),
        'tim_kerja' => array(
            'surat_masuk:view',
            'order:view', 'order:proposal', 'order:proposal_pic', 'order:proposal_upload', 'order:kalkulasi_biaya',
            'po:view', 'po:progress', 'po:laporan', 'po:sop',
            'alert:manage'
        ),
        'pjt_lingkungan' => array(
            'surat_masuk:view',
            'order:view', 'order:kalkulasi_biaya',
            'po:view',
            'alert:manage'
        ),
        'kepala_lab_lingkungan' => array(
            'surat_masuk:view',
            'order:view', 'order:tinjau',
            'po:view',
            'alert:manage'
        ),
        'admin_kontrak' => array(
            'surat_masuk:view',
            'order:view',
            'po:view', 'po:sop',
            'kontrak:view', 'kontrak:create', 'kontrak:edit',
            'klien:view',
            'alert:manage'
        ),
        'sekretaris' => array(
            'surat_masuk:view', 'surat_masuk:registrasi',
            'alert:manage'
        ),
        'superadmin' => array(
            '*' // Akses tanpa batas ke seluruh modul
        )
    );

    public function __construct() {
        $this->f3 = \Base::instance();
        $this->db = $this->f3->get('DB');
        $this->dbSekretariat = $this->f3->get('DB_SEKRETARIAT');
        // [BARU] tabel dan kolom ajuan perbaikan PO (dibuat otomatis sekali per sesi; dipakai PoRevisiPpkController dkk)
        if ($this->db && class_exists('PoAjuanPerbaikanController')) { \PoAjuanPerbaikanController::pastikanSkema($this->db); }
    }

    /**
     * Helper render view dengan layout utama
     */
    public function render($viewFile, $pageTitle = 'SILOPTI', $activeMenu = '') {
        $this->f3->set('content', $viewFile);
        $this->f3->set('page_title', $pageTitle);
        $this->f3->set('active_menu', $activeMenu);

        $role = $this->getUserRole();
        $layanan = $this->getUserLayanan();
        $userId = $this->getUserId();

        // Inject flag hak akses granular ke view untuk conditional UI rendering
        $this->f3->set('user_id', $userId);
        $this->f3->set('user_role', $role);
        $this->f3->set('user_layanan', $layanan);

        $this->f3->set('is_superadmin', $role === 'superadmin');
        $isTimMitra = ($role === 'tim_mitra_industri' || $role === 'admin_order' || $role === 'tim_mitra' || $role === 'ketua_tim_mitra');
        $this->f3->set('is_tim_mitra_industri', $isTimMitra);
        $this->f3->set('is_tim_mitra', $isTimMitra);
        $this->f3->set('is_admin_order', $isTimMitra);
        $this->f3->set('is_ketua_tim_mitra', $role === 'ketua_tim_mitra');
        $this->f3->set('is_ketua_mitra', $role === 'ketua_tim_mitra');
        // Ketua Tim Sertifikasi (role 'ketua_tim' + layanan 'sertifikasi') memakai menu layanan Sertifikasi, bukan menu Ketua Tim OPTI
        $this->f3->set('is_ketua_tim', $role === 'ketua_tim' && !$this->isKetuaSertifikasi());
        // Ketua Tim layanan non-OPTI (Pengujian, Sertifikasi, Kalibrasi, Pendampingan, Uji Profisiensi, Inspeksi): sidebar tanpa Daftar Order, Daftar Proposal, dan PKS
        $this->f3->set('is_ketua_non_opti', $this->isKetuaNonOpti());
        $this->f3->set('is_ketua_selulosa', $role === 'ketua_tim' && $layanan === 'selulosa');
        $this->f3->set('is_ketua_lingkungan', $role === 'ketua_tim' && $layanan === 'lingkungan');
        $isKeuangan = ($role === 'keuangan' || $role === 'ketua_tim_keuangan');
        $this->f3->set('is_keuangan', $isKeuangan);
        $this->f3->set('is_ketua_tim_keuangan', $role === 'ketua_tim_keuangan');
        $this->f3->set('is_humas', $role === 'humas');
        $this->f3->set('is_kepala_balai', $role === 'kepala_balai');
        $this->f3->set('is_ppk', $role === 'ppk');
        $this->f3->set('is_tim_kerja', $role === 'tim_kerja');
        $this->f3->set('is_pjt_lingkungan', $this->isPjtLingkungan());
        $this->f3->set('is_kepala_lab_lingkungan', $this->isKepalaLabLingkungan());
        // Role layanan (bukan analis OPTI): Tim Kerja Pengujian -> menu Dashboard, Daftar PO & Review PO khusus Pengujian
        $this->f3->set('is_tim_pengujian', $role === 'tim_kerja_pengujian');
        // Role layanan Sertifikasi (Tim Kerja & Ketua Tim Sertifikasi) -> menu Daftar PO (terkunci Sertifikasi) & Review PO
        $this->f3->set('is_tim_sertifikasi', $this->isTimSertifikasi());
        $this->f3->set('is_ketua_sertifikasi', $this->isKetuaSertifikasi());
        $this->f3->set('is_role_sertifikasi', $this->isRoleSertifikasi());
        // Role layanan Pendampingan Teknis (PO Pendampingan Teknis) -> menu Daftar PO terkunci ke layanan Pendampingan Teknis
        $this->f3->set('is_tim_pendampingan', $this->isTimPendampingan());
        // Role layanan Kalibrasi (Tim PO Kalibrasi) -> menu Daftar PO terkunci ke layanan Kalibrasi (tanpa Daftar Proposal)
        $this->f3->set('is_tim_kalibrasi', $this->isTimKalibrasi());
        $this->f3->set('is_tim_profisiensi', $this->isTimProfisiensi());
        $this->f3->set('is_tim_inspeksi', $this->isTimInspeksi());
        $this->f3->set('divisi_tim_kerja', $this->getDivisiTimKerja());
        $bolehDaftarOrder = $this->bolehDaftarOrder();
        $this->f3->set('boleh_daftar_order', $bolehDaftarOrder);
        $this->f3->set('is_admin_kontrak', $role === 'admin_kontrak');
        $this->f3->set('is_sekretaris', $role === 'sekretaris');
        $this->f3->set('is_user_readonly', $role === 'user' || $role === 'pegawai');
        $this->f3->set('is_pejabat', $role === 'ppk');

        $this->f3->set('can_manage_order', $this->hasPermission('order:create') || $this->hasPermission('order:edit'));
        $this->f3->set('can_manage_surat_masuk', $this->hasPermission('surat_masuk:klaim') || $this->hasPermission('surat_masuk:registrasi'));
        $this->f3->set('can_manage_penawaran', $this->hasPermission('penawaran:create') || $this->hasPermission('penawaran:edit'));
        $this->f3->set('can_manage_pembayaran', $this->hasPermission('pembayaran:create') || $this->hasPermission('pembayaran:edit'));
        $this->f3->set('can_manage_po', $this->hasPermission('po:create') || $this->hasPermission('po:edit'));
        $this->f3->set('can_approve_po', $this->hasPermission('po:approve'));
        $this->f3->set('can_manage_kontrak', $this->hasPermission('kontrak:create') || $this->hasPermission('kontrak:edit'));
        $this->f3->set('can_manage_config', $role === 'superadmin');

        // Load status izin edit data yang telah dikirim / disposisi
        $fieldConfigModel = new OptiFieldConfig($this->db);
        $allowEditSubmitted = $fieldConfigModel->isAllowEditSubmittedData();
        $this->f3->set('allow_edit_submitted_data', $allowEditSubmitted);
        $this->f3->set('allow_edit_submitted', $allowEditSubmitted);

        // Hitung notifikasi Daftar Order yang perlu dikerjakan oleh user:
        // Menggunakan OrderLayanan::countUserTasks sebagai single source of truth yang sinkron 100% dengan
        // indikator "Tugas Saya" dan badge di setiap tab Daftar Order.
        $notifOrderCount = 0;
        $notifPoHumas = 0;
        $humasSertAda = false;
        try {
            if (!$bolehDaftarOrder) {
                $notifOrderCount = 0;
            } elseif ($role === 'superadmin') {
                // Superadmin mengawasi seluruh order aktif yang sedang berjalan maupun order masuk
                $sqlOrderSuper = "SELECT COUNT(DISTINCT o.id) as c FROM order_layanan o
                                  LEFT JOIN po p ON o.id = p.order_id
                                  LEFT JOIN tb_surat_penawaran sp ON sp.id = (SELECT id FROM tb_surat_penawaran WHERE order_id = o.id ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1)
                                  LEFT JOIN opti_bast b ON b.id = (SELECT id FROM opti_bast WHERE order_id = o.id ORDER BY id DESC LIMIT 1)
                                  WHERE o.status != 'ditolak' AND (o.status_tinjauan != 'tidak_layak' OR o.status_tinjauan IS NULL)
                                    AND (sp.status_respon_klien NOT IN ('ditolak', 'batal') OR sp.status_respon_klien IS NULL)
                                    AND (o.status != 'selesai' AND (o.status_pelaksanaan IS NULL OR o.status_pelaksanaan != 'laporan_selesai'))
                                    AND (b.id IS NULL OR b.status_bast NOT IN ('disetujui', 'selesai', 'terbit'))";
                $resOrderSuper = $this->db->exec($sqlOrderSuper);
                $notifOrderCount = (int)($resOrderSuper[0]['c'] ?? 0);
            } else {
                $orderModel = new \OrderLayanan($this->db);
                $taskCounts = $orderModel->countUserTasks($role, $userId, $layanan);
                $notifOrderCount = (int)($taskCounts['total'] ?? 0);
            }

            if ($role === 'humas') {
                // Daftar PO Humas tidak lagi tampil untuk PO OPTI (Humas membaca PO lewat menu PKS, tombol Lihat PO). Menunya hanya muncul
                // bila ada PO Sertifikasi. PO Sertifikasi baru sampai ke Humas setelah divalidasi Tim Mitra (alur sama dengan OPTI).
                // Badge = angka tab "Perlu Tindakan" di Daftar PO Humas: PO Sertifikasi (sudah divalidasi Tim Mitra) yang belum diverifikasi Humas
                // + PO OPTI (sudah diverifikasi Tim Mitra) yang belum dibuka Humas sejak masuk.
                $resHumas = $this->db->exec(
                    "SELECT COUNT(*) AS c FROM po_kegiatan p
                      WHERE p.status IN ('terkirim','disetujui_mitra','disetujui') AND p.status_review = 'disetujui'
                        AND (
                              (p.layanan = '" . \PoSchema::SERTIFIKASI . "' AND p.tervalidasi_mitra_at IS NOT NULL AND p.verifikasi_humas_at IS NULL)
                           OR (p.tervalidasi_mitra_at IS NOT NULL" . \PoSchema::bukanSertifikasi('p') . "
                               AND (p.humas_dibaca_at IS NULL OR p.humas_dibaca_at < p.tervalidasi_mitra_at))
                        )"
                );
                $notifPoHumas = (int)($resHumas[0]['c'] ?? 0);
                $resAdaSert = $this->db->exec("SELECT 1 AS c FROM po_kegiatan p WHERE p.status_review = 'disetujui' AND p.layanan = '" . \PoSchema::SERTIFIKASI . "' LIMIT 1");
                $humasSertAda = !empty($resAdaSert);
            }
        } catch (\Exception $eOrder) {
            $notifOrderCount = 0;
        }
        $this->f3->set('jumlah_notif_order', $notifOrderCount);
        $this->f3->set('jumlah_notif_katim', $notifOrderCount);
        // Badge menu Daftar PO (Humas) = PO yang menunggu verifikasi; badge menu Kontrak = kontrak yang menunggu dibuat
        $this->f3->set('jumlah_notif_po_humas', $notifPoHumas);
        $this->f3->set('humas_po_sert_ada', $humasSertAda);
        $this->f3->set('jumlah_notif_kontrak', ($role === 'humas' || $role === 'admin_kontrak' || $role === 'superadmin') ? $this->hitungKontrakMenunggu() : 0);
        // Badge menu BAST (Humas) = BAST yang sudah dikirim Ketua Tim dan menunggu nomor
        $this->f3->set('jumlah_notif_bast_humas', ($role === 'humas' || $role === 'admin_kontrak' || $role === 'superadmin') ? \OptiBast::hitungMenungguHumas($this->db) : 0);
        // Badge menu PKS Tim Mitra = PKS dari Humas yang belum dibuka dan belum ada PKS bertanda tangan
        $this->f3->set('jumlah_notif_pks_mitra', $isTimMitra ? \PksMitraController::hitungBelumDibuka($this->db) : 0);

        // Hitung notifikasi Surat Penawaran:
        // Menampilkan surat penawaran aktif (draft / negosiasi / terkirim menunggu respon) yang ada di daftar surat penawaran
        // - Untuk Ketua Tim Mitra & Superadmin: Seluruh surat penawaran aktif
        // - Untuk Petugas Tim Mitra: Surat penawaran aktif yang dibuat oleh user bersangkutan
        $notifPenawaranCount = 0;
        if ($isTimMitra || $role === 'superadmin') {
            try {
                if ($role === 'ketua_tim_mitra' || $role === 'superadmin') {
                    $sqlAktifSp = "SELECT COUNT(DISTINCT sp.id) as c FROM tb_surat_penawaran sp
                                   LEFT JOIN order_layanan o ON o.id = sp.order_id
                                   WHERE (
                                           sp.status = 'draft'
                                           OR (
                                               (sp.status_respon_klien IN ('draft', 'terkirim', 'menunggu', 'nego') OR sp.status_respon_klien IS NULL OR sp.status_respon_klien = '')
                                               AND (sp.status_respon_klien NOT IN ('deal', 'batal', 'tolak') OR sp.status_respon_klien IS NULL)
                                           )
                                         )
                                     AND sp.status NOT IN ('batal', 'nonaktif', 'deal', 'disetujui')
                                     AND (o.status IS NULL OR o.status NOT IN ('batal', 'ditolak', 'selesai', 'penawaran_deal', 'disetujui'))";
                    $resAktifSp = $this->db->exec($sqlAktifSp);
                    $notifPenawaranCount = (int)($resAktifSp[0]['c'] ?? 0);
                } else {
                    $sqlAktifSp = "SELECT COUNT(DISTINCT sp.id) as c FROM tb_surat_penawaran sp
                                   LEFT JOIN order_layanan o ON o.id = sp.order_id
                                   WHERE (
                                           sp.status = 'draft'
                                           OR (
                                               (sp.status_respon_klien IN ('draft', 'terkirim', 'menunggu', 'nego') OR sp.status_respon_klien IS NULL OR sp.status_respon_klien = '')
                                               AND (sp.status_respon_klien NOT IN ('deal', 'batal', 'tolak') OR sp.status_respon_klien IS NULL)
                                           )
                                         )
                                     AND sp.status NOT IN ('batal', 'nonaktif', 'deal', 'disetujui')
                                     AND (o.status IS NULL OR o.status NOT IN ('batal', 'ditolak', 'selesai', 'penawaran_deal', 'disetujui'))
                                     AND sp.dibuat_oleh = ?";
                    $resAktifSp = $this->db->exec($sqlAktifSp, [1 => (int)$userId]);
                    $notifPenawaranCount = (int)($resAktifSp[0]['c'] ?? 0);
                }
            } catch (\Exception $ePenawaran) {
                $notifPenawaranCount = 0;
            }
        }
        $this->f3->set('jumlah_notif_penawaran', $notifPenawaranCount);

        // Hitung notifikasi Surat Masuk untuk Tim Mitra, Sekretaris & Superadmin
        $notifSuratCount = 0;
        if ($isTimMitra || $role === 'sekretaris' || $role === 'superadmin') {
            try {
                $repoSurat = new \SuratMasukRepository($this->db, $this->dbSekretariat);
                $notifSuratCount = $repoSurat->countSuratOptiBelumKlaim();
            } catch (\Exception $eSurat) {
                $notifSuratCount = 0;
            }
        }
        $this->f3->set('jumlah_notif_surat', $notifSuratCount);

        // Hitung notifikasi Daftar Proposal (Tahap 4 OPTI Selulosa & OPTI Lingkungan — terpadu)
        $notifProposalCount = 0;
        $notifTarifCount = 0;
        try {
            $baseTahap4Where = "(o.status_tinjauan = 'layak' OR o.id IN (SELECT order_id FROM opti_tinjauan_kelayakan WHERE is_draft = 0 AND keputusan = 'dapat_dilaksanakan'))
                                AND o.status NOT IN ('batal', 'ditolak', 'selesai', 'draft_disimpan', 'permintaan_masuk', 'draft', 'penawaran_deal', 'disetujui')
                                AND COALESCE(o.status_proposal_biaya, '') NOT IN ('siap_penawaran', 'disetujui')
                                AND NOT EXISTS (SELECT 1 FROM opti_proposal_riset pr WHERE pr.order_id = o.id AND pr.status_proposal IN ('disetujui', 'disetujui_ketua', 'disetujui_pimpinan'))
                                AND NOT EXISTS (SELECT 1 FROM tb_surat_penawaran sp WHERE sp.order_id = o.id AND sp.status != 'draft' AND sp.status_respon_klien = 'deal')";
            $belumDiajukanWhere = "AND COALESCE(o.status_proposal_biaya, '') <> 'menunggu_approval'
                                    AND NOT EXISTS (SELECT 1 FROM opti_proposal_riset pr2 WHERE pr2.order_id = o.id AND pr2.status_proposal = 'diajukan')";
            if ($role === 'tim_kerja' || $role === 'pjt_lingkungan') {
                $resProp = $this->db->exec(
                    "SELECT COUNT(*) as c
                     FROM order_layanan o
                     WHERE (o.pic_proposal_id = ? OR o.pic_proposal_cadangan_id = ?)
                       AND {$baseTahap4Where}
                       {$belumDiajukanWhere}
                       AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan')",
                    array(1 => (int)$userId, 2 => (int)$userId)
                );
                $notifProposalCount = (int)($resProp[0]['c'] ?? 0);
            } elseif ($role === 'ketua_tim' || $role === 'kepala_lab_lingkungan') {
                $divisiScope = [];
                if ($layanan === 'selulosa' || $layanan === 'semua' || $layanan === '') {
                    $divisiScope[] = "'selulosa'";
                }
                if ($layanan === 'lingkungan' || $layanan === 'semua' || $layanan === '' || $role === 'kepala_lab_lingkungan') {
                    $divisiScope[] = "'lingkungan'";
                }
                if (!empty($divisiScope)) {
                    $inDivisi = implode(', ', $divisiScope);
                    $resProp = $this->db->exec(
                        "SELECT COUNT(*) as c FROM order_layanan o
                         WHERE o.jenis_layanan_opti IN ({$inDivisi}) AND {$baseTahap4Where}
                           AND (o.status_proposal_biaya = 'menunggu_approval'
                                OR EXISTS (SELECT 1 FROM opti_proposal_riset pr2 WHERE pr2.order_id = o.id AND pr2.status_proposal = 'diajukan')
                                OR (o.pic_proposal_id IS NULL AND o.pic_proposal_cadangan_id IS NULL)
                                OR ((o.pic_proposal_id = ? OR o.pic_proposal_cadangan_id = ?) {$belumDiajukanWhere}))",
                        array(1 => (int)$userId, 2 => (int)$userId)
                    );
                    $notifProposalCount = (int)($resProp[0]['c'] ?? 0);
                }
            } elseif ($role === 'superadmin') {
                $resProp = $this->db->exec(
                    "SELECT COUNT(*) as c FROM order_layanan o
                     WHERE o.jenis_layanan_opti IN ('selulosa', 'lingkungan') AND {$baseTahap4Where}"
                );
                $notifProposalCount = (int)($resProp[0]['c'] ?? 0);
            }
        } catch (\Exception $eProp) {
            $notifProposalCount = 0;
            $notifTarifCount = 0;
        }
        $this->f3->set('jumlah_notif_proposal', $notifProposalCount);
        $this->f3->set('jumlah_notif_tarif_parameter', $notifTarifCount);

        $notifPo = array('lingkungan' => 0, 'selulosa' => 0);
try {
    if (in_array($role, array('tim_kerja', 'ketua_tim', 'superadmin'))) {
        $sqlPo = "SELECT o.jenis_layanan_opti AS divisi, COUNT(*) AS c
                  FROM order_layanan o
                  WHERE o.ketua_pelaksana_id IS NOT NULL
                    AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa', 'pengujian')
                    AND NOT EXISTS (SELECT 1 FROM po_kegiatan p WHERE p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . ")
                    AND " . $this->sqlSyaratPoMasuk('o') . "
                    AND o.status NOT IN ('batal', 'ditolak', 'selesai')";
        $paramsPo = array();

        if ($role === 'tim_kerja') {
            $sqlPo .= " AND o.ketua_pelaksana_id = ?";
            $paramsPo[1] = (int)$userId;
        } elseif ($role === 'ketua_tim' && in_array($layanan, array('selulosa', 'lingkungan'))) {
            $sqlPo .= " AND o.jenis_layanan_opti = ?";
            $paramsPo[1] = $layanan;
        }

        $sqlPo .= " GROUP BY o.jenis_layanan_opti";

        if ($role === 'ketua_tim') {
            // Ketua Tim tidak menyusun PO, jadi badge Daftar PO = jumlah PO di tab "Perlu Tindakan" divisinya (menunggu review / keputusan / review revisi Ketua Tim),
            // bukan order yang belum dibuatkan PO (itu pekerjaan Ketua Pelaksana).
            // PO bertanda tangan sekarang opsional (tab Menunggu Tanda Tangan kosong), jadi PO yang sudah disetujui tetapi belum ada berkas TTD tidak ikut dihitung.
            $sqlPo = "SELECT o.jenis_layanan_opti AS divisi, COUNT(DISTINCT p.id) AS c
                      FROM po_kegiatan p
                      JOIN order_layanan o ON o.id = p.order_id
                      WHERE o.ketua_pelaksana_id IS NOT NULL
                        AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa')
                        AND ((p.status = 'terkirim' AND p.validasi_keuangan_at IS NULL AND COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi'))
                             OR (COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'katim_review')))"
                   . \PoSchema::bukanSertifikasi('p');
            $paramsPo = array();
            if (in_array($layanan, array('selulosa', 'lingkungan'))) {
                $sqlPo .= " AND o.jenis_layanan_opti = ?";
                $paramsPo[1] = $layanan;
            }
            $sqlPo .= " GROUP BY o.jenis_layanan_opti";
        }

        foreach ($this->db->exec($sqlPo, $paramsPo) as $r) {
            $notifPo[strtolower($r['divisi'])] = (int)$r['c'];
        }

        // Ketua Tim yang ditunjuk jadi PIC (Ketua Pelaksana) sebuah order: PO Masuk (order miliknya yang belum ada PO) dan draft PO buatannya ikut dihitung,
        // sama dengan isi tab Perlu Tindakan di halaman Petunjuk Operasional (sebelumnya badge sidebar hanya menghitung PO yang menunggu review, jadi PO Masuk tidak muncul)
        if ($role === 'ketua_tim' && (int)$userId > 0) {
            $sqlPicMasuk = "SELECT o.jenis_layanan_opti AS divisi, COUNT(*) AS c
                            FROM order_layanan o
                            WHERE o.ketua_pelaksana_id = ?
                              AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa')
                              AND NOT EXISTS (SELECT 1 FROM po_kegiatan p WHERE p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . ")
                              AND " . $this->sqlSyaratPoMasuk('o') . "
                              AND o.status NOT IN ('batal', 'ditolak', 'selesai')
                            GROUP BY o.jenis_layanan_opti";
            $sqlPicDraf = "SELECT o.jenis_layanan_opti AS divisi, COUNT(DISTINCT p.id) AS c
                           FROM po_kegiatan p
                           JOIN order_layanan o ON o.id = p.order_id
                           WHERE o.ketua_pelaksana_id = ?
                             AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa')
                             AND p.status = 'draft'"
                        . \PoSchema::bukanSertifikasi('p') . " GROUP BY o.jenis_layanan_opti";
            foreach (array($sqlPicMasuk, $sqlPicDraf) as $sqlPic) {
                foreach ($this->db->exec($sqlPic, array(1 => (int)$userId)) as $r) {
                    $kDiv = strtolower($r['divisi']);
                    $notifPo[$kDiv] = (isset($notifPo[$kDiv]) ? (int)$notifPo[$kDiv] : 0) + (int)$r['c'];
                }
            }
        }

        // Ketua Pelaksana (tim_kerja): badge Daftar PO = angka tombol "Perlu Tindakan" = PO Masuk (dihitung di atas) + Revisi miliknya (Menunggu Tanda Tangan sudah tidak dihitung: PO TTD opsional)
        if ($role === 'tim_kerja') {
            $sqlPerlu = "SELECT o.jenis_layanan_opti AS divisi, COUNT(DISTINCT p.id) AS c
                         FROM po_kegiatan p
                         JOIN order_layanan o ON o.id = p.order_id
                         WHERE o.ketua_pelaksana_id IS NOT NULL
                           AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa')
                           AND (
                                (o.ketua_pelaksana_id = ? AND (p.status IN ('draft', 'terkirim', 'disetujui_mitra', 'disetujui') OR p.validasi_keuangan_at IS NOT NULL)
                                 AND (COALESCE(p.status_review, '') = 'perlu_revisi' OR (COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') = 'ketupel_kerja')))
                                OR (o.ketua_pelaksana_id = ? AND p.status = 'draft')
                           )"
                      . \PoSchema::bukanSertifikasi('p') . " GROUP BY o.jenis_layanan_opti";
            // PIC Cadangan: PO yang revisi PPK BLU-nya dipegang dirinya (ditunjuk Ketua Tim yang jadi PIC order) ikut dihitung di badge Daftar PO
            try {
                foreach ($this->db->exec(
                    "SELECT o.jenis_layanan_opti AS divisi, COUNT(DISTINCT p.id) AS c FROM po_kegiatan p JOIN order_layanan o ON o.id = p.order_id
                      WHERE p.pic_cadangan_id = ? AND COALESCE(p.ppk_status, '') = 'ketupel_kerja' AND COALESCE(p.status_review, '') = 'disetujui' AND p.validasi_keuangan_at IS NULL
                        AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa')" . \PoSchema::bukanSertifikasi('p') . " GROUP BY o.jenis_layanan_opti",
                    array(1 => (int)$userId)
                ) as $rCad) {
                    $kDivCad = strtolower($rCad['divisi']);
                    $notifPo[$kDivCad] = (isset($notifPo[$kDivCad]) ? (int)$notifPo[$kDivCad] : 0) + (int)$rCad['c'];
                }
            } catch (\Throwable $eCad) { /* kolom pic_cadangan_id belum ada: tidak ada PIC Cadangan */ }
            foreach ($this->db->exec($sqlPerlu, array(1 => (int)$userId, 2 => (int)$userId)) as $r) {
                $kDiv = strtolower($r['divisi']);
                $notifPo[$kDiv] = (isset($notifPo[$kDiv]) ? (int)$notifPo[$kDiv] : 0) + (int)$r['c'];
            }
        }

        // PO yang masih draft ikut dihitung di badge Daftar PO (sebelumnya hilang dari badge begitu PO draft dibuat). Superadmin: semua draft; Ketua Pelaksana sudah dihitung di atas
        if ($role === 'superadmin') {
            $sqlDraf = "SELECT o.jenis_layanan_opti AS divisi, COUNT(DISTINCT p.id) AS c
                        FROM po_kegiatan p
                        JOIN order_layanan o ON o.id = p.order_id
                        WHERE o.ketua_pelaksana_id IS NOT NULL
                          AND o.jenis_layanan_opti IN ('lingkungan', 'selulosa')
                          AND p.status = 'draft'"
                     . \PoSchema::bukanSertifikasi('p') . " GROUP BY o.jenis_layanan_opti";
            foreach ($this->db->exec($sqlDraf) as $r) {
                $kDiv = strtolower($r['divisi']);
                $notifPo[$kDiv] = (isset($notifPo[$kDiv]) ? (int)$notifPo[$kDiv] : 0) + (int)$r['c'];
            }
        }
    }
} catch (\Exception $ePo) {
    $notifPo = array('lingkungan' => 0, 'selulosa' => 0);
}
// Ketua Tim Pengujian hanya memegang PO Pengujian (Daftar PO-nya terkunci ke Pengujian): PO OPTI (Lingkungan / Selulosa) tidak ikut dihitung di badge-nya
if ($role === 'ketua_tim' && in_array(strtolower(trim((string) $layanan)), array('pengujian', 'kalibrasi', 'pendampingan', 'pendampingan_teknis'), true)) { $notifPo = array('lingkungan' => 0, 'selulosa' => 0); }
// Ketua Tim OPTI Lingkungan juga Ketua Tim PO Konsultansi selama digabung: PO Konsultansi yang menunggu review / keputusannya ikut dihitung (sama dengan tab Perlu Tindakan)
try {
    if ($role === 'ketua_tim' && strtolower(trim((string) $layanan)) === 'lingkungan' && !\KonsultansiMode::berdiriSendiri()) {
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKo = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarKonsultansi::kondisiPerlu('katim'));
        $notifPo['lingkungan'] += (int) ($rKo[0]['c'] ?? 0);
    }
} catch (\Throwable $eKo) { /* badge pelengkap: abaikan */ }
// PIC PO / Tim Kerja yang menyusun PO Konsultansi (digabung): draf buatannya + PO yang diminta revisi ikut dihitung, sama dengan isi tab Perlu Tindakan Konsultansi
try {
    if (in_array($role, array('tim_kerja', 'pic_po'), true) && (int) $userId > 0 && !\KonsultansiMode::berdiriSendiri() && \petunjuk_operasional\PoKonsultansiController::penyusunLingkungan($role, $layanan)) {
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKt = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan = 'konsultansi' AND ((p.status = 'draft' AND COALESCE(p.created_by, 0) IN (0, " . (int) $userId . ")) OR (" . \petunjuk_operasional\PoDaftarKonsultansi::kondisiPerlu('tim', (int) $userId) . "))");
        $kDivKt = (strtolower(trim((string) $layanan)) === 'selulosa') ? 'selulosa' : 'lingkungan';
        $notifPo[$kDivKt] += (int) ($rKt[0]['c'] ?? 0);
    }
} catch (\Throwable $eKt) { /* badge pelengkap: abaikan */ }
$this->f3->set('jumlah_notif_po_lingkungan', $notifPo['lingkungan']);
$this->f3->set('jumlah_notif_po_selulosa', $notifPo['selulosa']);
// [BARU] Badge Daftar PO Ketua Tim Pengujian = PO Pengujian yang menunggu reviewnya + revisi PPK BLU yang menunggu keputusannya / dikerjakannya sendiri (sama dengan isi tab "Perlu Tindakan" di Daftar PO)
$notifPoPengujian = 0;
try {
    if ($role === 'ketua_tim_pengujian' || ($role === 'ketua_tim' && strtolower(trim((string) $layanan)) === 'pengujian')) {
        $rPg = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan = 'pengujian' AND p.status IN ('terkirim', 'disetujui_mitra') AND p.validasi_keuangan_at IS NULL AND (COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')
                OR (p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND p.ppk_status = 'minta')
                OR (p.status_review = 'perlu_revisi' AND p.minta_dari = 'ppk' AND p.ppk_status = 'katim_kerja'))");
        $notifPoPengujian = (int) ($rPg[0]['c'] ?? 0);
    } elseif ($role === 'ketua_tim' && strtolower(trim((string) $layanan)) === 'kalibrasi') {
        // Ketua Tim Kalibrasi: badge Daftar PO = PO Kalibrasi yang menunggu review / keputusannya (sama dengan isi tab Perlu Tindakan di Daftar PO)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKl = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarKalibrasi::kondisiPerlu('katim'));
        $notifPoPengujian = (int) ($rKl[0]['c'] ?? 0);
    } elseif ($this->isTimMitra()) {
        // Tim Mitra: badge Daftar PO Pengujian = PO Pengujian yang sudah disetujui Ketua Tim dan menunggu verifikasi Tim Mitra (isi tab Perlu Tindakan-nya)
        $rPg = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan = 'pengujian' AND p.status = 'terkirim' AND p.validasi_keuangan_at IS NULL AND COALESCE(p.status_review, '') = 'disetujui' AND p.tervalidasi_mitra_at IS NULL");
        $notifPoPengujian = (int) ($rPg[0]['c'] ?? 0);
    } elseif ($this->isTimMitra()) {
        // Tim Mitra: badge "Daftar PO Pengujian" = PO Pengujian yang sudah disetujui Ketua Tim dan menunggu verifikasi Tim Mitra (sama dengan isi tab Perlu Tindakan di Daftar PO Pengujian)
        $rPg = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan = 'pengujian' AND p.status = 'terkirim' AND p.validasi_keuangan_at IS NULL AND COALESCE(p.status_review, '') = 'disetujui' AND p.tervalidasi_mitra_at IS NULL");
        $notifPoPengujian = (int) ($rPg[0]['c'] ?? 0);
    } elseif ($role === 'tim_kerja_kalibrasi') {
        // Tim Kerja Kalibrasi: badge Daftar PO = angka tombol Perlu Tindakan di Daftar PO (PO Kalibrasi yang diminta direvisi), sama dengan Tim Kerja Pengujian
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKt = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarKalibrasi::kondisiPerlu('tim', (int) ($this->getUserId() ?? 0)));
        $notifPoPengujian = (int) ($rKt[0]['c'] ?? 0);
    } elseif ($role === 'ketua_tim' && in_array(strtolower(trim((string) $layanan)), array('pendampingan', 'pendampingan_teknis'), true)) {
        // Ketua Tim Pendampingan: badge Daftar PO = PO Pendampingan yang menunggu review / keputusannya (sama dengan isi tab Perlu Tindakan di Daftar PO)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKp = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarPendampingan::kondisiPerlu('katim'));
        $notifPoPengujian = (int) ($rKp[0]['c'] ?? 0);
    } elseif ($role === 'tim_kerja_pendampingan') {
        // Tim PO Pendampingan: badge Daftar PO = PO Pendampingan buatannya yang diminta direvisi (sama dengan tab Perlu Tindakan)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rTp = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarPendampingan::kondisiPerlu('tim', (int) ($this->getUserId() ?? 0)));
        $notifPoPengujian = (int) ($rTp[0]['c'] ?? 0);
    } elseif ($role === 'ketua_tim_profisiensi' || ($role === 'ketua_tim' && in_array(strtolower(trim((string) $layanan)), array('profisiensi', 'uji_profesiensi', 'profesiensi'), true))) {
        // Ketua Tim Uji Profisiensi: badge Daftar PO = PO Uji Profisiensi yang menunggu review / keputusannya (sama dengan isi tab Perlu Tindakan di Daftar PO)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKu = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarProfisiensi::kondisiPerlu('katim'));
        $notifPoPengujian = (int) ($rKu[0]['c'] ?? 0);
    } elseif ($role === 'tim_kerja_profisiensi') {
        // Tim PO Uji Profisiensi: badge Daftar PO = PO Uji Profisiensi buatannya yang diminta direvisi (sama dengan tab Perlu Tindakan)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rTu = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarProfisiensi::kondisiPerlu('tim', (int) ($this->getUserId() ?? 0)));
        $notifPoPengujian = (int) ($rTu[0]['c'] ?? 0);
    } elseif (\KonsultansiMode::berdiriSendiri() && ($role === 'ketua_tim_konsultansi' || $role === 'katim_konsultansi' || ($role === 'ketua_tim' && strtolower(trim((string) $layanan)) === 'konsultansi'))) {
        // Ketua Tim Konsultansi (mode berdiri sendiri): badge Daftar PO = PO Konsultansi yang menunggu review / keputusannya (isi tab Perlu Tindakan)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKq = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarKonsultansi::kondisiPerlu('katim'));
        $notifPoPengujian = (int) ($rKq[0]['c'] ?? 0);
    } elseif ($role === 'ketua_tim_inspeksi' || ($role === 'ketua_tim' && strtolower(trim((string) $layanan)) === 'inspeksi')) {
        // Ketua Tim Inspeksi: badge Daftar PO = PO Inspeksi yang menunggu review / keputusannya (sama dengan isi tab Perlu Tindakan di Daftar PO)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKi = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarInspeksi::kondisiPerlu('katim'));
        $notifPoPengujian = (int) ($rKi[0]['c'] ?? 0);
    } elseif ($role === 'tim_kerja_inspeksi') {
        // Tim PO Inspeksi: badge Daftar PO = PO Inspeksi buatannya yang diminta direvisi (sama dengan tab Perlu Tindakan)
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rTi = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarInspeksi::kondisiPerlu('tim', (int) ($this->getUserId() ?? 0)));
        $notifPoPengujian = (int) ($rTi[0]['c'] ?? 0);
    } elseif ($role === 'ketua_tim' && strtolower(trim((string) $layanan)) === 'sertifikasi') {
        // Ketua Tim Sertifikasi: badge Daftar PO = angka tab Perlu Tindakan (PO menunggu review Ketua Tim + revisi PPK BLU yang menunggu keputusannya / dikerjakannya sendiri); sama dengan Pengujian
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rKs = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarSertifikasi::kondisiPerlu('katim'));
        $notifPoPengujian = (int) ($rKs[0]['c'] ?? 0);
    } elseif (in_array($role, array('tim_kerja_sertifikasi', 'tk_sertifikasi'), true)) {
        // Tim Kerja Sertifikasi (PIC PO): badge Daftar PO = angka PO Sertifikasi yang diminta direvisi DAN dibuat akun ini sendiri (revisi buatan rekan tidak ikut dihitung)
        $uidSt = (int) ($this->getUserId() ?? 0);
        \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
        $rSt = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarSertifikasi::kondisiPerlu('tim', $uidSt));
        $notifPoPengujian = (int) ($rSt[0]['c'] ?? 0);
    } elseif ($role === 'tim_kerja_pengujian') {
        // Tim Kerja Pengujian: badge Daftar PO = angka tombol "Perlu Tindakan" di Daftar PO (PO yang diminta direvisi Ketua Tim / Tim Mitra / PPK BLU / Kepala Balai)
        $rPg = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan = 'pengujian' AND p.validasi_keuangan_at IS NULL AND p.status IN ('terkirim', 'disetujui_mitra') AND COALESCE(p.status_review, '') = 'perlu_revisi'");
        $notifPoPengujian = (int) ($rPg[0]['c'] ?? 0);
    }
    // Ketua Tim yang memegang LEBIH DARI SATU layanan (dibaca dari data pengguna, lihat PoPeranKatim): badge = jumlah yang menunggu keputusannya di semua layanan itu
    if ($role === 'ketua_tim' || strpos((string) $role, 'ketua_tim_') === 0) {
        $dipegang = \petunjuk_operasional\PoPeranKatim::layananDipegang($this->db, $role, $layanan, (int) ($this->getUserId() ?? 0));
        if (count($dipegang) > 1) {
            $notifPoPengujian = 0;
            foreach ($dipegang as $slugKt) { $notifPoPengujian += \petunjuk_operasional\PoPeranKatim::hitungPerlu($this->db, $slugKt); }
        }
    }
} catch (\Throwable $ePg) {
    $notifPoPengujian = 0;
}
$this->f3->set('jumlah_notif_po_pengujian', $notifPoPengujian);

        // Hitung notifikasi antrean Pembayaran untuk Tim Keuangan, Ka Tim OPTI & Superadmin ("bebas semua oleh tim keuangan")
        $notifKeuanganCount = 0;
        if ($isKeuangan || $role === 'ketua_tim' || $role === 'superadmin') {
            try {
                $whereDivPay = ($role === 'ketua_tim' && in_array($layanan, array('selulosa', 'lingkungan'))) ? "o.jenis_layanan_opti = '{$layanan}' AND" : "";
                // Sama dengan tab "Baru Masuk" di halaman Pembayaran: hanya order yang SUDAH didisposisikan ke Keuangan
                // (status_keuangan 'menunggu_pembayaran') dan belum ada satu pun transaksi pembayaran. Yang sudah berjalan/lunas tidak dihitung.
                $sqlKeuangan = "SELECT COUNT(DISTINCT o.id) as c FROM order_layanan o
                                WHERE {$whereDivPay} o.status_keuangan = 'menunggu_pembayaran'
                                  AND o.id NOT IN (SELECT DISTINCT order_id FROM opti_pembayaran)
                                  AND (o.status IS NULL OR o.status NOT IN ('batal', 'ditolak'))
                                  AND (o.status_rancop IS NULL OR o.status_rancop != 'batal')";
                $resKeuangan = $this->db->exec($sqlKeuangan);
                $notifKeuanganCount = (int)($resKeuangan[0]['c'] ?? 0);
            } catch (\Exception $eKeuangan) {
                $notifKeuanganCount = 0;
            }
        }
        $this->f3->set('jumlah_notif_keuangan', $notifKeuanganCount);

        // Hitung total notifikasi Berkas Layanan yang sesuai hak akses menu yang ditampilkan ke user
        $notifBerkasCount = 0;
        if ($role === 'superadmin') {
            $notifBerkasCount = $notifPenawaranCount + $notifKeuanganCount + $notifProposalCount;
        } else {
            if ($isKeuangan) {
                $notifBerkasCount += $notifKeuanganCount;
            }
            if ($isTimMitra) {
                $notifBerkasCount += $notifPenawaranCount;
            }
            if ($role === 'tim_kerja' || ($role === 'ketua_tim' && !$this->isKetuaSertifikasi())) {
                $notifBerkasCount += $notifProposalCount;
            }
        }
        $this->f3->set('jumlah_notif_berkas', $notifBerkasCount);

        // [BARU] Badge "Penunjukan Pelaksana" (Ka Tim OPTI & Superadmin) -- order yang udah
        // didisposisi + pembayaran sudah masuk (termin 1 / lunas) + sampel diterima, tapi Ketua Pelaksana belum ditunjuk.
        $notifPenunjukanPelaksana = 0;
        if ($role === 'ketua_tim' || $role === 'kepala_lab_lingkungan' || $role === 'superadmin') {
            try {
                $divPenunjukan = ($role === 'kepala_lab_lingkungan') ? 'lingkungan' : $layanan;
                $whereDivPenunjukan = ($role !== 'superadmin' && in_array($divPenunjukan, array('selulosa', 'lingkungan'), true)) ? "o.jenis_layanan_opti = '{$divPenunjukan}' AND" : "";
                $sqlPenunjukan = "SELECT COUNT(*) as c FROM order_layanan o
                                  WHERE {$whereDivPenunjukan} o.disposisi_katim_at IS NOT NULL
                                    AND (o.status_keuangan = 'lunas'
                                         OR EXISTS (SELECT 1 FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.is_kesanggupan_bayar = 1 AND pb.status_verifikasi = 'terverifikasi')
                                         OR (EXISTS (SELECT 1 FROM tb_surat_penawaran skx WHERE skx.order_id = o.id AND skx.surat_kesanggupan_bayar IS NOT NULL AND skx.surat_kesanggupan_bayar <> '')
                                             AND EXISTS (SELECT 1 FROM opti_pembayaran pb2 WHERE pb2.order_id = o.id AND pb2.status_verifikasi = 'terverifikasi' AND pb2.jumlah > 0)))
                                    AND o.ketua_pelaksana_id IS NULL
                                    AND COALESCE(o.status, '') NOT IN ('batal', 'ditolak', 'selesai')";
                $resPenunjukan = $this->db->exec($sqlPenunjukan);
                $notifPenunjukanPelaksana = (int)($resPenunjukan[0]['c'] ?? 0);
            } catch (\Exception $ePenunjukan) {
                $notifPenunjukanPelaksana = 0;
            }
        }
        $this->f3->set('jumlah_notif_penunjukan_pelaksana', $notifPenunjukanPelaksana);

        // [BARU] Badge "Validasi PO" (Tim Mitra & Superadmin) -- PO berstatus 'terkirim'
        // yang SUDAH diverifikasi Humas dan belum divalidasi Tim Mitra.
        $notifValidasiPo = 0;
        if ($isTimMitra || $role === 'superadmin') {
            try {
                // PO Pengujian tidak lewat Humas (Ketua Tim -> Tim Mitra -> PPK BLU): langsung dihitung begitu disetujui Ketua Tim
                $bkSert = \PoSchema::bukanSertifikasi('');
                $atauPengujian = ($bkSert !== '') ? " OR layanan = 'pengujian'" : '';
                $resValidasi = $this->db->exec("SELECT COUNT(*) as c FROM po_kegiatan WHERE status = 'terkirim' AND status_review = 'disetujui' AND (verifikasi_humas_at IS NOT NULL" . $atauPengujian . ")" . $bkSert);
                $notifValidasiPo = (int)($resValidasi[0]['c'] ?? 0);
                // PO Sertifikasi: alur sama dengan Pengujian (Ketua Tim -> Tim Mitra), tanpa Humas: langsung dihitung begitu disetujui Ketua Tim
                try {
                    \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
                    $resValSert = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE " . \petunjuk_operasional\PoDaftarSertifikasi::kondisiPerlu('mitra'));
                    $notifValidasiPo += (int) ($resValSert[0]['c'] ?? 0);
                } catch (\Throwable $eVs) { /* badge Sertifikasi dilewati */ }
                // PO Pendampingan Teknis: alur sama (Ketua Tim -> Tim Mitra), tanpa Humas
                try {
                    $resValPn = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan = 'pendampingan_teknis' AND p.status = 'terkirim' AND p.validasi_keuangan_at IS NULL AND COALESCE(p.status_review, '') = 'disetujui' AND p.tervalidasi_mitra_at IS NULL");
                    $notifValidasiPo += (int) ($resValPn[0]['c'] ?? 0);
                } catch (\Throwable $ePn) { /* badge Pendampingan dilewati */ }
                // PO Kalibrasi, Uji Profisiensi, Inspeksi, Konsultansi: alur sama (Ketua Tim -> Tim Mitra). Sebelumnya tidak dihitung di sini, jadi badge hanya tampil di halaman Daftar PO Tim Mitra (dihitung ulang oleh halamannya) dan hilang di menu lain.
                try {
                    $resValLain = $this->db->exec("SELECT COUNT(*) AS c FROM po_kegiatan p WHERE p.layanan IN ('kalibrasi', 'uji_profesiensi', 'inspeksi', 'konsultansi') AND p.status = 'terkirim' AND p.validasi_keuangan_at IS NULL AND COALESCE(p.status_review, '') = 'disetujui' AND p.tervalidasi_mitra_at IS NULL");
                    $notifValidasiPo += (int) ($resValLain[0]['c'] ?? 0);
                } catch (\Throwable $eLn) { /* badge Kalibrasi / Profisiensi / Inspeksi dilewati */ }
            } catch (\Exception $eValidasi) {
                $notifValidasiPo = 0;
            }
        }
        $this->f3->set('jumlah_notif_validasi_po', $notifValidasiPo);

        // [FIX] Badge "Daftar Review PO" -- sebelumnya nunjuk ke variabel yang gak pernah
        // diisi (selalu kosong). Hitungannya beda tergantung sisi: Keuangan/Superadmin liat
        // PO tervalidasi Tim Mitra yang belum final disetujui; Tim Kerja liat PO revisi
        // miliknya sendiri yang perlu ditindaklanjuti.
        $notifDaftarPo = 0;
        try {
            if ($role === 'ketua_tim' || $role === 'tim_kerja' || $role === 'superadmin') {
                // Sama dengan jumlah titik biru (belum dibaca) di halaman Daftar Review PO: PO baru, revisi PO, dan revisi PPK BLU
                $notifDaftarPo = (int) \PoReviewController::hitungBelumDibaca($this->db, $role, $userId, $layanan);
            } elseif ($isKeuangan) {
                $resDaftarPo = $this->db->exec(
                    "SELECT COUNT(*) as c FROM po_kegiatan p
                     WHERE p.tervalidasi_mitra_at IS NOT NULL AND p.tervalidasi_mitra_by IS NOT NULL
                       AND (p.status_review IS NULL OR p.status_review <> 'disetujui')"
                );
                $notifDaftarPo = (int)($resDaftarPo[0]['c'] ?? 0);
            }
        } catch (\Exception $eDaftarPo) {
            $notifDaftarPo = 0;
        }
        $this->f3->set('jumlah_notif_daftar_po', $notifDaftarPo);

        // Notifikasi "order sertifikasi sudah lunas tapi belum dibuatkan PO" (Superadmin) -- disinkronkan paling sering tiap 60 detik
        try {
            if ($role === 'superadmin' && (time() - (int)($_SESSION['po_notif_sinkron_at'] ?? 0)) > 60) {
                $_SESSION['po_notif_sinkron_at'] = time();
                (new \petunjuk_operasional\PoIndexController())->sinkronNotifOrderBelumPo();
            }
        } catch (\Throwable $ePoNotif) {
            error_log('[Notif PO] ' . $ePoNotif->getMessage());
        }

        // Notifikasi Terintegrasi (Notification Service) untuk Bell Dropdown & Floating Bubble (hanya menampilkan pesan yang belum dibaca)
        try {
            $userNotifList = \NotificationService::getUserNotifications($this->db, (int)$userId, $role, $layanan, 30, '', true);    // lonceng notifikasi khusus hanya menampilkan pesan yang BELUM dibaca
            $unreadNotifCount = \NotificationService::getUnreadCount($this->db, (int)$userId, $role, $layanan);
        } catch (\Exception $eNotifSys) {
            $userNotifList = [];
            $unreadNotifCount = 0;
        }
        $this->f3->set('list_notifikasi_user', $userNotifList);
        $this->f3->set('unread_notif_count', $unreadNotifCount);

        $this->f3->set('jumlah_notif_revisi_ppk', \PoRevisiPpkController::hitungAksi(
            $this->db, (string) $this->getUserRole(), (int) $this->getUserId(), (string) $this->f3->get('SESSION.jenis_layanan_opti')
        ));

        // Daftar Pengguna Aktif untuk Fitur Pop-Up "Ganti User" (Disinkronkan dengan Data Pengguna)
        $switchUsers = array();
        try {
            $strukturalRoleMap = array(
                3   => 'kepala_balai',
                170 => 'ketua_tim_selulosa',
                180 => 'tim_kerja_selulosa',
                190 => 'ketua_tim_lingkungan',
                140 => 'ketua_tim_pengujian',
                150 => 'ketua_tim_kalibrasi',
                100 => 'ketua_tim_sertifikasi',
                210 => 'ketua_tim_pendampingan',
                160 => 'ketua_tim_inspeksi',
                240 => 'ketua_tim_mitra',
                30  => 'ketua_tim_keuangan',
                31  => 'ppk'
            );

            $nonOptiRoles = array(
                'kepala_balai', 'ppk', 'humas',
                'ketua_tim_pengujian', 'ketua_tim_kalibrasi', 'ketua_tim_sertifikasi',
                'ketua_tim_pendampingan', 'ketua_tim_inspeksi', 'ketua_tim_profisiensi',
                'pic_po_pengujian', 'pic_po_kalibrasi', 'pic_po_sertifikasi',
                'pic_po_pendampingan', 'pic_po_inspeksi', 'pic_po_profisiensi'
            );

            // Ambil seluruh pemetaan role aktif dari opti_user_map
            $allMapRows = $this->db->exec(
                "SELECT id_user, role, jenis_layanan, akses_opti, akses_po
                 FROM opti_user_map
                 WHERE status_tampil = 'show' AND (is_active = 1 OR is_active = '1')
                 ORDER BY id ASC"
            );
            $userMultiRolesMap = array();
            if (!empty($allMapRows)) {
                foreach ($allMapRows as $mr) {
                    $uId = (int)$mr['id_user'];
                    $userMultiRolesMap[$uId][] = $mr;
                }
            }

            $switchUsersRaw = $this->db->exec(
                "SELECT u.id_user AS id, 
                        u.nama_user AS nama_lengkap, 
                        u.si_opti,
                        u.login, 
                        u.bidang, 
                        u.nama_avatar,
                        u.id_struktural,
                        u.id_struktural_tim
                 FROM tb_arsipuser u
                 WHERE (
                     (u.si_opti IS NOT NULL AND u.si_opti != '' AND u.si_opti != 'user')
                     OR u.id_struktural = 3
                     OR u.id_struktural_tim IN (3, 170, 180, 190, 140, 150, 100, 210, 160, 240, 30, 31)
                     OR u.id_user IN (SELECT id_user FROM opti_user_map WHERE status_tampil = 'show' AND (is_active = 1 OR is_active = '1'))
                 )
                 AND (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                 GROUP BY u.id_user
                 ORDER BY u.nama_user ASC"
            );

            if (!empty($switchUsersRaw)) {
                foreach ($switchUsersRaw as $u) {
                    $uid = (int)$u['id'];
                    $rawRole = trim($u['si_opti'] ?? '');
                    $idStruktural = (int)($u['id_struktural_tim'] ?? 0);
                    $idStrukturalJab = (int)($u['id_struktural'] ?? 0);
                    if (!isset($strukturalRoleMap[$idStruktural]) && isset($strukturalRoleMap[$idStrukturalJab])) {
                        $idStruktural = $idStrukturalJab;
                    }

                    $userRoleKeys = array();

                    // 1. Dari si_opti (mendukung multi-role comma-separated) jika bukan 'user' atau kosong
                    if (!empty($rawRole) && $rawRole !== 'user') {
                        foreach (explode(',', $rawRole) as $rk) {
                            $rk = trim($rk);
                            if ($rk !== '' && $rk !== 'user') {
                                $normRole = class_exists('\PenggunaController') ? \PenggunaController::normalizeRoleKey($rk) : $rk;
                                $userRoleKeys[] = $normRole;
                            }
                        }
                    } elseif (isset($strukturalRoleMap[$idStruktural])) {
                        // 2. Dari jabatan struktural sekretariat
                        $userRoleKeys[] = $strukturalRoleMap[$idStruktural];
                    }

                    // 3. Gabungkan dengan role aktif di opti_user_map
                    if (!empty($userMultiRolesMap[$uid])) {
                        foreach ($userMultiRolesMap[$uid] as $mr) {
                            $rKey = class_exists('\PenggunaController') 
                                ? \PenggunaController::mapEntryToRoleKey($mr['role'] ?? '', $mr['jenis_layanan'] ?? '') 
                                : trim($mr['role'] ?? '');
                            if ($rKey !== '' && !in_array($rKey, $userRoleKeys, true)) {
                                $userRoleKeys[] = $rKey;
                            }
                        }
                    }

                    // 4. Fallback jika masih kosong
                    if (empty($userRoleKeys)) {
                        if (isset($strukturalRoleMap[$idStruktural])) {
                            $userRoleKeys[] = $strukturalRoleMap[$idStruktural];
                        } else {
                            $userRoleKeys[] = 'user';
                        }
                    }

                    // Resolusi badge, label, dan modul per role
                    $rolesList = array();
                    $labelsArr = array();
                    $userAksesOpti = 0;
                    $userAksesPo = 0;
                    $divisiTitle = '';
                    $divisiKey = 'lainnya';

                    foreach ($userRoleKeys as $rk) {
                        $roleMeta = class_exists('\PenggunaController') 
                            ? \PenggunaController::resolveRoleMeta($uid, $rk) 
                            : array('label' => ucwords(str_replace('_', ' ', $rk)), 'badge_class' => 'role-badge role-badge-default', 'icon' => 'bi-person', 'category' => 'manajemen');
                        
                        $labelOpti = $roleMeta['label'] ?? ucwords(str_replace('_', ' ', $rk));
                        $labelPo = $roleMeta['label'] ?? ucwords(str_replace('_', ' ', $rk));

                        if ($rk === 'pic_po_selulosa') {
                            $labelOpti = 'Tim Kerja Selulosa';
                            $labelPo = 'PO Selulosa';
                        } elseif ($rk === 'pic_po_lingkungan') {
                            $labelOpti = 'Tim Kerja Lingkungan';
                            $labelPo = 'PO Lingkungan';
                        }

                        $modul = 'keduanya';
                        if (strpos($rk, 'pic_po_') === 0 || $rk === 'ppk' || $rk === 'kepala_balai' || $rk === 'humas') {
                            $modul = 'po';
                        } elseif (strpos($rk, 'tim_kerja_') === 0) {
                            $modul = 'opti';
                        }

                        $rolesList[] = array(
                            'key' => $rk,
                            'label' => $roleMeta['label'] ?? ucwords(str_replace('_', ' ', $rk)),
                            'label_opti' => $labelOpti,
                            'label_po' => $labelPo,
                            'badge_class' => $roleMeta['badge_class'] ?? 'role-badge role-badge-default',
                            'modul' => $modul,
                            'icon' => $roleMeta['icon'] ?? 'bi-person',
                            'category' => $roleMeta['category'] ?? 'manajemen'
                        );
                        $labelsArr[] = $roleMeta['label'] ?? ucwords(str_replace('_', ' ', $rk));

                        if (in_array($rk, $nonOptiRoles, true)) {
                            $userAksesPo = 1;
                        } else {
                            $ro = isset($roleMeta['akses_opti']) ? (int)$roleMeta['akses_opti'] : 1;
                            $rp = isset($roleMeta['akses_po']) ? (int)$roleMeta['akses_po'] : 1;
                            if ($ro === 1) $userAksesOpti = 1;
                            if ($rp === 1) $userAksesPo = 1;
                        }

                        // Deteksi Divisi Layanan
                        if ($divisiKey === 'lainnya') {
                            if ($rk === 'superadmin') {
                                $divisiKey = 'superadmin';
                                $divisiTitle = 'Super Administrator';
                            } elseif (strpos($rk, 'selulosa') !== false) {
                                $divisiKey = 'selulosa';
                                $divisiTitle = 'OPTI Selulosa';
                            } elseif (strpos($rk, 'lingkungan') !== false) {
                                $divisiKey = 'lingkungan';
                                $divisiTitle = 'OPTI Lingkungan';
                            } elseif (strpos($rk, 'mitra') !== false) {
                                $divisiKey = 'mitra';
                                $divisiTitle = 'Mitra Industri';
                            } elseif (strpos($rk, 'keuangan') !== false) {
                                $divisiKey = 'keuangan';
                                $divisiTitle = 'Keuangan';
                            } elseif (strpos($rk, 'pengujian') !== false) {
                                $divisiKey = 'pengujian';
                                $divisiTitle = 'Pengujian';
                            } elseif (strpos($rk, 'kalibrasi') !== false) {
                                $divisiKey = 'kalibrasi';
                                $divisiTitle = 'Kalibrasi';
                            } elseif (strpos($rk, 'sertifikasi') !== false) {
                                $divisiKey = 'sertifikasi';
                                $divisiTitle = 'Sertifikasi';
                            } elseif (strpos($rk, 'pendampingan') !== false) {
                                $divisiKey = 'pendampingan';
                                $divisiTitle = 'Pendampingan Teknis';
                            } elseif (strpos($rk, 'inspeksi') !== false) {
                                $divisiKey = 'inspeksi';
                                $divisiTitle = 'Inspeksi';
                            } elseif (strpos($rk, 'profisiensi') !== false) {
                                $divisiKey = 'profisiensi';
                                $divisiTitle = 'Uji Profisiensi';
                            } elseif ($rk === 'kepala_balai') {
                                $divisiKey = 'kepala_balai';
                                $divisiTitle = 'Kepala Balai Besar (Ka BB)';
                            } elseif (strpos($rk, 'ppk') !== false) {
                                $divisiKey = 'ppk';
                                $divisiTitle = 'Pejabat Pembuat Komitmen (PPK)';
                            }
                        }
                    }

                    $primaryRoleKey = $userRoleKeys[0];
                    $primaryMeta = $rolesList[0];

                    $u['role_sistem'] = $primaryRoleKey;
                    $u['roles_list'] = $rolesList;
                    $u['role_label'] = implode(', ', array_unique($labelsArr));
                    $u['role_badge_class'] = $primaryMeta['badge_class'];
                    $u['role_icon'] = $primaryMeta['icon'];
                    $u['role_category'] = $primaryMeta['category'] ?? 'manajemen';
                    $u['divisi_key'] = $divisiKey;
                    $u['divisi_title'] = $divisiTitle ?: 'Layanan Umum';
                    $u['akses_opti'] = $userAksesOpti;
                    $u['akses_po'] = $userAksesPo;

                    // Bersihkan bidang dari string 'NULL'
                    $cleanBidang = trim((string)($u['bidang'] ?? ''));
                    $u['bidang'] = (strtoupper($cleanBidang) === 'NULL' || $cleanBidang === '') ? '' : $cleanBidang;

                    $initials = '';
                    $words = explode(' ', trim($u['nama_lengkap'] ?? 'User'));
                    foreach ($words as $w) {
                        if (!empty($w)) {
                            $initials .= strtoupper($w[0]);
                        }
                    }
                    $u['initials'] = substr($initials, 0, 2) ?: 'U';
                    $u['is_current'] = ((int)$u['id'] === (int)$userId);
                    $switchUsers[] = $u;
                }

                // Urutkan hierarki persis seperti Data Pengguna:
                // Superadmin -> OPTI Selulosa -> OPTI Lingkungan -> Mitra Industri -> Keuangan -> Pengujian -> Kalibrasi -> Sertifikasi -> Pendampingan -> PPK
                $divRankMap = array(
                    'superadmin' => 1,
                    'kepala_balai' => 2,
                    'selulosa' => 3,
                    'lingkungan' => 4,
                    'mitra' => 5,
                    'keuangan' => 6,
                    'pengujian' => 7,
                    'kalibrasi' => 8,
                    'sertifikasi' => 9,
                    'pendampingan' => 10,
                    'inspeksi' => 11,
                    'profisiensi' => 12,
                    'ppk' => 13,
                    'lainnya' => 99
                );

                usort($switchUsers, function($a, $b) use ($divRankMap) {
                    $rA = $divRankMap[$a['divisi_key']] ?? 99;
                    $rB = $divRankMap[$b['divisi_key']] ?? 99;
                    if ($rA !== $rB) {
                        return $rA <=> $rB;
                    }
                    // Di dalam divisi: Ketua Tim / Pimpinan didahulukan
                    $isLeadA = (strpos($a['role_sistem'], 'ketua_tim') === 0 || $a['role_sistem'] === 'superadmin') ? 0 : 1;
                    $isLeadB = (strpos($b['role_sistem'], 'ketua_tim') === 0 || $b['role_sistem'] === 'superadmin') ? 0 : 1;
                    if ($isLeadA !== $isLeadB) {
                        return $isLeadA <=> $isLeadB;
                    }
                    return strcasecmp($a['nama_lengkap'], $b['nama_lengkap']);
                });
            }
        } catch (\Exception $eSwitch) {
            $switchUsers = array();
        }
        $this->f3->set('switch_users_list', $switchUsers);

        echo \Template::instance()->render('layout.html');
    }

    /**
     * Ambil role user dari session
     */
    /**
     * Jumlah order yang PKS-nya menunggu dibuat Humas: PO sudah diverifikasi (di-ACC) Tim Mitra,
     * PKS belum ditandai selesai, belum ada BAST dan order belum selesai. Humas bisa membuat PKS sejak Tim Mitra ACC (tidak menunggu PPK BLU / tanda tangan PO).
     * Dipakai badge sidebar Daftar Order dan Kontrak. Kolom belum ada / query gagal = 0.
     */
    protected function hitungKontrakMenunggu(): int {
        static $cache = null;
        if ($cache !== null) { return $cache; }
        $cache = 0;
        try {
            $res = $this->db->exec(
                "SELECT COUNT(DISTINCT o.id) AS c
                   FROM order_layanan o
                  WHERE LOWER(COALESCE(o.jenis_layanan_opti, '')) IN ('selulosa', 'lingkungan')
                    AND (o.status IS NULL OR o.status NOT IN ('selesai', 'batal', 'ditolak'))
                    AND NOT EXISTS (SELECT 1 FROM opti_bast b WHERE b.order_id = o.id)
                    AND NOT EXISTS (SELECT 1 FROM pks_kontrak k WHERE k.order_id = o.id AND k.status = 'selesai')
                    AND NOT EXISTS (SELECT 1 FROM po_kegiatan pk WHERE pk.order_id = o.id AND pk.kontrak_dibuat_at IS NOT NULL" . \PoSchema::bukanSertifikasi('pk') . ")
                    AND (
                        EXISTS (SELECT 1 FROM tb_surat_penawaran sp WHERE sp.order_id = o.id AND COALESCE(sp.status, '') <> 'draft' AND sp.status_respon_klien = 'deal')
                        OR o.status_penawaran = 'deal'
                    )"
            );
            $cache = (int) ($res[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $cache = 0;
        }
        return $cache;
    }

    public function getUserRole(): string {
        $r = $_SESSION['role'] ?? 'guest';
        // Tim PO Pendampingan Teknis (si_opti pic_po_pendampingan): sesinya bisa tercatat 'tim_kerja' / 'pic_po' dengan layanan 'pendampingan',
        // atau 'pic_po_pendampingan'. Semuanya disatukan jadi satu role 'tim_kerja_pendampingan' supaya tidak tercampur dengan Tim Kerja OPTI.
        if ($r === 'pic_po_pendampingan' || $r === 'tim_po_pendampingan'
            || (($r === 'tim_kerja' || $r === 'pic_po') && strtolower((string) ($_SESSION['jenis_layanan_opti'] ?? '')) === 'pendampingan')) {
            return 'tim_kerja_pendampingan';
        }
        // Tim PO Kalibrasi (si_opti pic_po_kalibrasi): sesinya tercatat 'tim_kerja' / 'pic_po' dengan layanan 'kalibrasi' (atau 'pic_po_kalibrasi').
        // Disatukan jadi role 'tim_kerja_kalibrasi' supaya tidak tercampur dengan Tim Kerja OPTI (yang punya menu Daftar Proposal).
        if ($r === 'pic_po_kalibrasi' || $r === 'tim_po_kalibrasi'
            || (($r === 'tim_kerja' || $r === 'pic_po') && strtolower((string) ($_SESSION['jenis_layanan_opti'] ?? '')) === 'kalibrasi')) {
            return 'tim_kerja_kalibrasi';
        }
        // Tim PO Uji Profisiensi (si_opti pic_po_profisiensi): sesinya tercatat 'tim_kerja' / 'pic_po' dengan layanan 'profisiensi' (atau 'pic_po_profisiensi').
        // Disatukan jadi role 'tim_kerja_profisiensi' supaya tidak tercampur dengan Tim Kerja OPTI.
        if ($r === 'pic_po_profisiensi' || $r === 'tim_po_profisiensi'
            || (($r === 'tim_kerja' || $r === 'pic_po') && strtolower((string) ($_SESSION['jenis_layanan_opti'] ?? '')) === 'profisiensi')) {
            return 'tim_kerja_profisiensi';
        }
        // Tim PO Pengujian (si_opti pic_po_pengujian): sesinya tercatat 'tim_kerja' / 'pic_po' dengan layanan 'pengujian' (atau 'pic_po_pengujian').
        // Disatukan jadi role 'tim_kerja_pengujian' supaya memakai menu Daftar PO Pengujian (bukan menu Tim Kerja OPTI: Daftar Order & Daftar Proposal).
        if ($r === 'pic_po_pengujian' || $r === 'tim_po_pengujian'
            || (($r === 'tim_kerja' || $r === 'pic_po') && strtolower((string) ($_SESSION['jenis_layanan_opti'] ?? '')) === 'pengujian')) {
            return 'tim_kerja_pengujian';
        }
        // Tim PO Inspeksi (si_opti pic_po_inspeksi): sesinya tercatat 'tim_kerja' / 'pic_po' dengan layanan 'inspeksi' (atau 'pic_po_inspeksi').
        // Disatukan jadi role 'tim_kerja_inspeksi' supaya tidak tercampur dengan Tim Kerja OPTI.
        if ($r === 'pic_po_inspeksi' || $r === 'tim_po_inspeksi'
            || (($r === 'tim_kerja' || $r === 'pic_po') && strtolower((string) ($_SESSION['jenis_layanan_opti'] ?? '')) === 'inspeksi')) {
            return 'tim_kerja_inspeksi';
        }
        // Tim PO Sertifikasi (si_opti pic_po_sertifikasi): sesinya tercatat 'tim_kerja' / 'pic_po' dengan layanan 'sertifikasi' (atau 'pic_po_sertifikasi').
        // Disatukan jadi role 'tim_kerja_sertifikasi' supaya memakai menu Daftar PO Sertifikasi (bukan menu Tim Kerja OPTI), sama seperti Ketua Tim Sertifikasi.
        if ($r === 'pic_po_sertifikasi' || $r === 'tim_po_sertifikasi'
            || (($r === 'tim_kerja' || $r === 'pic_po') && strtolower((string) ($_SESSION['jenis_layanan_opti'] ?? '')) === 'sertifikasi')) {
            return 'tim_kerja_sertifikasi';
        }
        return $r;
    }

    /**
     * Ambil jenis layanan user dari session (selulosa / lingkungan / semua)
     */
    public function getUserLayanan(): string {
        return $_SESSION['jenis_layanan_opti'] ?? 'semua';
    }

    /**
     * Ambil divisi Ketua Tim aktif ('selulosa' / 'lingkungan' / dst., atau '' jika semua).
     */
    public function getDivisiKetuaTim(): string {
        if ($this->isSuperadmin()) {
            return '';
        }
        $layanan = strtolower(trim((string) $this->getUserLayanan()));
        if ($layanan !== '' && $layanan !== 'semua') {
            return $layanan;
        }
        return $this->getDivisiTimKerja();
    }
    public function getDivisiTimKerja(): string {
        if ($this->isSuperadmin()) {
            return '';
        }
        $uid = (int) $this->getUserId();
        if (!empty($_SESSION['divisi_tim_kerja']) && (int) ($_SESSION['divisi_tim_kerja_uid'] ?? 0) === $uid) {
            return $_SESSION['divisi_tim_kerja'];
        }
        $divisi = '';
        // Coba database sekretariat dulu, lalu database aplikasi (tabel opti_user_map bisa ada di salah satunya / skemanya beda).
        $kandidatDb = array();
        if ($this->dbSekretariat) { $kandidatDb[] = $this->dbSekretariat; }
        if ($this->db && $this->db !== $this->dbSekretariat) { $kandidatDb[] = $this->db; }
        foreach ($kandidatDb as $targetDb) {
            try {
                $r = $targetDb->exec(
                    "SELECT u.si_opti, m.jenis_layanan
                     FROM tb_arsipuser u
                     LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show' AND m.is_active = 1
                     WHERE u.id_user = ?
                     ORDER BY m.id DESC LIMIT 1",
                    [1 => $uid]
                );
                if (!empty($r)) {
                    $siOpti = strtolower(trim((string) $r[0]['si_opti']));
                    $mapLayanan = strtolower(trim((string) ($r[0]['jenis_layanan'] ?? '')));
                    if ($siOpti === 'tim_kerja_selulosa' || strpos($siOpti, '_selulosa') !== false || $mapLayanan === 'selulosa') {
                        $divisi = 'selulosa';
                    } elseif ($siOpti === 'tim_kerja_lingkungan' || strpos($siOpti, '_lingkungan') !== false || $mapLayanan === 'lingkungan') {
                        $divisi = 'lingkungan';
                    }
                }
            } catch (\Exception $e) {
                continue;
            }
            if ($divisi !== '') { break; }
        }
        // Hasil kosong (mis. query gagal sesaat) tidak disimpan di session, supaya menu Daftar PO tidak ikut hilang sampai logout.
        if ($divisi !== '') {
            $_SESSION['divisi_tim_kerja'] = $divisi;
            $_SESSION['divisi_tim_kerja_uid'] = $uid; // <-- kunci cache-nya ke id user, biar gak nyangkut pas ganti user
        }
        return $divisi;
    }

    /**
     * Cek apakah user memiliki permission tertentu
     */
    public function hasPermission(string $permission): bool {
        $role = $this->getUserRole();
        if ($role === 'superadmin') {
            return true;
        }
        // Daftar Order & Detail Order (read-only) dapat diakses seluruh user yang login (OPTI, PO, maupun tanpa role)
        if ($permission === 'order:view' && !empty($_SESSION['user_id'])) {
            return true;
        }

        $allowed = self::$PERMISSION_MATRIX[$role] ?? array();
        return in_array('*', $allowed) || in_array($permission, $allowed);
    }

    /**
     * Cek apakah role aktif adalah superadmin
     */
    public function isSuperadmin(): bool {
        return $this->getUserRole() === 'superadmin';
    }

    /**
     * Cek apakah role aktif adalah Tim Mitra (tim_mitra_industri / admin_order / tim_mitra / ketua_tim_mitra)
     */
    public function isTimMitra(): bool {
        $r = $this->getUserRole();
        return $r === 'tim_mitra_industri' || $r === 'admin_order' || $r === 'tim_mitra' || $r === 'ketua_tim_mitra';
    }

    /**
     * Cek apakah role aktif adalah Ketua Tim Mitra
     */
    public function isKetuaTimMitra(): bool {
        return $this->getUserRole() === 'ketua_tim_mitra';
    }

    public function isAdminOrder(): bool {
        return $this->isTimMitra();
    }

    /**
     * Cek apakah role aktif adalah Ketua Tim
     */
    public function isKetuaTim(): bool {
        return in_array($this->getUserRole(), ['ketua_tim', 'kepala_lab_lingkungan'], true);
    }

    /** Tim Kerja Sertifikasi (si_opti: tim_kerja_sertifikasi / tk_sertifikasi). */
    public function isTimSertifikasi(): bool {
        return in_array($this->getUserRole(), array('tim_kerja_sertifikasi', 'tk_sertifikasi'), true);
    }

    /** Tim PO Pendampingan Teknis (si_opti: pic_po_pendampingan -> role 'tim_kerja_pendampingan', lihat getUserRole()). */
    public function isTimPendampingan(): bool {
        return $this->getUserRole() === 'tim_kerja_pendampingan';
    }

    /**
     * Daftar Order hanya untuk OPTI. Untuk sementara disembunyikan dari layanan Kalibrasi & Pendampingan Teknis
     * (Tim PO dan Ketua Tim-nya). Layanan lain belum diubah.
     */
    public function isKetuaNonOpti(): bool {
        $role = $this->getUserRole();
        if (in_array($role, ['ketua_tim_pengujian', 'ketua_tim_kalibrasi', 'ketua_tim_sertifikasi', 'ketua_tim_pendampingan', 'ketua_tim_profisiensi', 'ketua_tim_inspeksi'], true)) { return true; }
        if ($role !== 'ketua_tim') { return false; }
        $lay = strtolower(trim((string) $this->getUserLayanan()));
        return !in_array($lay, ['', 'semua', 'selulosa', 'lingkungan'], true);
    }

    public function bolehDaftarOrder(): bool {
        if ($this->isTimKalibrasi() || $this->isTimPendampingan() || $this->isTimProfisiensi() || $this->isTimInspeksi() || $this->getUserRole() === 'tim_kerja_pengujian') {
            return false;
        }
        if ($this->getUserRole() === 'ketua_tim') {
            $lay = strtolower(trim((string) $this->getUserLayanan()));
            if ($lay === 'kalibrasi' || strpos($lay, 'pendampingan') === 0) {
                return false;
            }
        }
        return true;
    }

    /** Tim PO Kalibrasi (si_opti: pic_po_kalibrasi -> role 'tim_kerja_kalibrasi', lihat getUserRole()). */
    public function isTimKalibrasi(): bool {
        return $this->getUserRole() === 'tim_kerja_kalibrasi';
    }

    /** Tim PO Uji Profisiensi (si_opti: pic_po_profisiensi -> role 'tim_kerja_profisiensi', lihat getUserRole()). */
    public function isTimProfisiensi(): bool {
        return $this->getUserRole() === 'tim_kerja_profisiensi';
    }

    /** Tim PO Inspeksi (si_opti: pic_po_inspeksi -> role 'tim_kerja_inspeksi', lihat getUserRole()). */
    public function isTimInspeksi(): bool {
        return $this->getUserRole() === 'tim_kerja_inspeksi';
    }

    /** Ketua Tim Sertifikasi (si_opti: ketua_tim_sertifikasi / katim_sertifikasi -> sesi role 'ketua_tim', layanan 'sertifikasi'). */
    public function isKetuaSertifikasi(): bool {
        return $this->getUserRole() === 'ketua_tim' && strtolower($this->getUserLayanan()) === 'sertifikasi';
    }

    /** Salah satu role layanan Sertifikasi (Tim Kerja atau Ketua Tim). */
    public function isRoleSertifikasi(): bool {
        return $this->isTimSertifikasi() || $this->isKetuaSertifikasi();
    }

    /**
     * Cek apakah role aktif adalah Keuangan (Kasir / Pembayaran)
     */
    public function isKepalaBalai(): bool {
        return $this->getUserRole() === 'kepala_balai';
    }

    public function isKeuangan(): bool {
        $r = $this->getUserRole();
        return $r === 'keuangan' || $r === 'ketua_tim_keuangan';
    }

    /**
     * Cek apakah role aktif adalah Ketua Tim Keuangan
     */
    public function isKetuaTimKeuangan(): bool {
        return $this->getUserRole() === 'ketua_tim_keuangan';
    }

    /**
     * Cek apakah role aktif adalah Pengguna Umum / Pegawai Balai (Read-Only)
     */
    public function isUserReadOnly(): bool {
        $r = $this->getUserRole();
        return $r === 'user' || $r === 'pegawai';
    }

    public function isPejabat(): bool {
        return false;
    }

    /**
     * Cek apakah role aktif adalah PJT Lingkungan (Penanggung Jawab Teknis)
     */
    public function isPjtLingkungan(): bool {
        $r = $this->getUserRole();
        return $r === 'pjt_lingkungan' || ($r === 'pjt' && strtolower($this->getUserLayanan()) === 'lingkungan');
    }

    /**
     * Cek apakah role aktif adalah Kepala Lab Lingkungan (tidak ikut review PO; review PO Lingkungan = Ketua Tim)
     */
    public function isKepalaLabLingkungan(): bool {
        $r = $this->getUserRole();
        return $r === 'kepala_lab_lingkungan' || ($r === 'kepala_lab' && strtolower($this->getUserLayanan()) === 'lingkungan');
    }

    /**
     * Cek apakah user aktif adalah PJT yang berwenang untuk order tertentu
     */
    public function isPjtForOrder(array $order): bool {
        $layananOrder = strtolower(trim((string)($order['jenis_layanan_opti'] ?? '')));
        return $this->isPjtLingkungan() && $layananOrder === 'lingkungan';
    }

    /**
     * Cek apakah role aktif adalah Tim Kerja (Analis / Peneliti)
     */
    public function isTimKerja(): bool {
        return $this->getUserRole() === 'tim_kerja';
    }

    /**
     * Cek apakah pengguna berwenang mengedit data yang sudah dikirim / didisposisi
     * Kebijakan Audit BPK/Itjen (Unlock Per-Order):
     * Kunci edit diatur per-order (order_layanan.is_unlocked_edit = 1) oleh Super Admin.
     * Super Admin bertugas membuka/menutup gembok akses pada order yang bersangkutan,
     * sedangkan perbaikan data tetap dilakukan oleh user/role yang berwenang (PIC proposal, Ketua Tim, dll).
     * Jika gembok order dibuka (unlocked), role yang berwenang boleh mengedit data.
     * Jika gembok terkunci, pengeditan dibatasi demi integritas audit.
     *
     * @param bool $isDataSubmitted True jika data sudah bukan draf / sudah dikirim / didisposisi
     * @param int $orderId ID Order layanan (opsional, jika 0 akan mencoba mendeteksi dari context)
     * @return bool
     */
    public function canEditSubmittedData(bool $isDataSubmitted = false, int $orderId = 0): bool {
        if ($this->isSuperadmin()) {
            return true;
        }
        if (!$isDataSubmitted) {
            return true; // Data masih draft / baru -> boleh diedit oleh pembuat / tim berwenang
        }

        // Resolusi orderId hanya dari route /order/{id} atau query order_id eksplisit
        if ($orderId <= 0) {
            $path = (string)($this->f3->get('PATH') ?? '');
            $paramId = $this->f3->get('PARAMS.id');
            if (!empty($paramId) && is_numeric($paramId) && preg_match('#^/order/\d+#', $path)) {
                $orderId = (int)$paramId;
            } else {
                $queryOrderId = $this->f3->get('GET.order_id') ?: $this->f3->get('POST.order_id');
                if (!empty($queryOrderId) && is_numeric($queryOrderId)) {
                    $orderId = (int)$queryOrderId;
                }
            }
        }

        // Cek status unlock per-order pada tabel order_layanan
        if ($orderId > 0) {
            $orderModel = new OrderLayanan($this->db);
            return $orderModel->isOrderUnlocked($orderId);
        }

        // Fail-closed jika orderId tidak terdeteksi untuk data yang sudah terkunci/submitted
        return false;
    }

    /**
     * Cek apakah user adalah Ketua Tim yang membawahi divisi/layanan OPTI pada order terkait (atau Superadmin)
     */
    public function isKetuaTimForOrder(array $order): bool {
        if ($this->isSuperadmin()) {
            return true;
        }
        if (!$this->isKetuaTim()) {
            return false;
        }
        $layananOrder = strtolower(trim((string)($order['jenis_layanan_opti'] ?? '')));
        $userLayanan = strtolower(trim((string)$this->getUserLayanan()));
        if ($this->isKepalaLabLingkungan()) {
            $efektifLayanan = 'lingkungan';
        } elseif (in_array($userLayanan, ['selulosa', 'lingkungan', 'sertifikasi'], true)) {
            $efektifLayanan = $userLayanan;
        } else {
            $userDivisi = strtolower(trim((string)$this->getDivisiTimKerja()));
            $efektifLayanan = ($userDivisi !== '') ? $userDivisi : $userLayanan;
        }
        if ($efektifLayanan === 'semua' || $efektifLayanan === '') {
            return true;
        }
        return ($layananOrder !== '' && $efektifLayanan === $layananOrder);
    }

    /**
     * Cek apakah order sudah berstatus DEAL (penawaran disetujui klien) atau SELESAI
     */
    public function isOrderDealOrSelesai(array $order, ?array $penawaran = null): bool {
        $statusOrder = strtolower(trim((string)($order['status'] ?? '')));
        if ($statusOrder === 'selesai') {
            return true;
        }
        if (strtolower(trim((string)($order['status_penawaran'] ?? ''))) === 'deal') {
            return true;
        }
        if (!empty($penawaran) && strtolower(trim((string)($penawaran['status'] ?? ''))) !== 'draft' && strtolower(trim((string)($penawaran['status_respon_klien'] ?? ''))) === 'deal') {
            return true;
        }
        $orderId = (int)($order['id'] ?? 0);
        if ($orderId > 0) {
            try {
                $spDeal = $this->db->exec(
                    "SELECT id FROM tb_surat_penawaran WHERE order_id = ? AND status != 'draft' AND status_respon_klien = 'deal' LIMIT 1",
                    [1 => $orderId]
                );
                if (!empty($spDeal)) {
                    return true;
                }
            } catch (\Throwable $e) {}
        }
        return false;
    }

    /**
     * Cek terpusat apakah order berada pada status terminal ditolak / batal.
     * Digunakan seluruh controller agar order ditolak/batal tidak pernah bisa diproses ulang.
     */
    public function isOrderTerminated(array $order): bool {
        $st = strtolower(trim((string)($order['status'] ?? '')));
        return in_array($st, ['ditolak', 'batal'], true);
    }

    /**
     * Guard terpusat untuk memblokir proses pada order berstatus ditolak / batal.
     * Mengembalikan true jika terblokir (sudah merespons/reroute), false jika aman dilanjutkan.
     */
    protected function blockIfOrderTerminated(array $order, $f3, string $redirectUrl = '/order', bool $isJson = false, bool $allowSuperadminUnlock = false): bool {
        if (!$this->isOrderTerminated($order)) {
            return false;
        }
        $orderId = (int)($order['id'] ?? 0);
        if ($allowSuperadminUnlock && $orderId > 0 && $this->canEditSubmittedData(true, $orderId)) {
            return false;
        }
        $msg = 'Akses Ditolak: Order ini berstatus Ditolak / Batal sehingga tidak dapat diproses lagi.';
        if ($isJson) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'success' => false, 'message' => $msg, 'pesan' => $msg]);
            exit;
        }
        $this->setFlashError($msg);
        $f3->reroute($redirectUrl);
        return true;
    }

    /**
     * Guard wajib permission, redirect dengan flash error jika tidak memiliki izin
     */
    public function requirePermission(string $permission, string $redirectUrl = '/order'): void {
        if (!$this->hasPermission($permission)) {
            $this->setFlashError('Akses ditolak: Anda tidak memiliki izin untuk melakukan tindakan ini.');
            $this->f3->reroute($redirectUrl);
            exit;
        }
    }

    /**
     * Ambil user ID dari session
     */
    public function getUserId(): ?int {
        return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    }

    /**
     * Cek apakah user sedang login
     */
    public function isLoggedIn(): bool {
        return !empty($_SESSION['user_id']);
    }

    /**
     * Sinkronisasi otomatis sesi dari SIP PISAN (MYAPPSESSION) jika sudah login di sistem utama
     */
    protected function hydrateSessionFromSippisan(): bool {
        if (!empty($_SESSION['user_id'])) {
            return true;
        }
        $sippisanId = !empty($_SESSION['id_user']) ? (int)$_SESSION['id_user'] : 0;
        $sippisanLogin = trim((string)($_SESSION['login'] ?? ($_SESSION['username'] ?? '')));
        if ($sippisanId <= 0 && $sippisanLogin === '') {
            return false;
        }
        try {
            \ArsipUser::syncStrukturalKetuaTim($this->db);
            $sql = "SELECT u.id_user, u.login, u.nama_user, u.bidang, u.id_struktural, u.si_opti,
                           m.role AS map_role, m.jenis_layanan AS map_layanan
                    FROM sil2020.tb_arsipuser u
                    LEFT JOIN opti_user_map m ON m.id_user = u.id_user AND m.status_tampil = 'show' AND (m.is_active = 1 OR m.is_active = '1')
                    WHERE " . ($sippisanId > 0 ? "u.id_user = ?" : "u.login = ?") . "
                      AND (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    LIMIT 1";
            $rows = $this->db->exec($sql, [1 => ($sippisanId > 0 ? $sippisanId : $sippisanLogin)]);
            if (empty($rows)) {
                return false;
            }
            $u = $rows[0];
            $siOptiRaw = trim((string)($u['si_opti'] ?? ''));
            $isSuperByBidang = strtolower(trim((string)($u['bidang'] ?? ''))) === 'all';

            // Hormati tb_arsipuser.si_opti sebagai gerbang utama: bila dikosongkan / 'user', turun jadi user biasa
            if (!$isSuperByBidang && ($siOptiRaw === '' || strtolower($siOptiRaw) === 'user')) {
                $role = 'user';
                $layanan = 'semua';
            } else {
                $role = trim((string)($u['map_role'] ?: ($siOptiRaw ?: 'user')));
                $layanan = trim((string)($u['map_layanan'] ?: 'semua'));
            }

            $_SESSION['user_id']            = (int)$u['id_user'];
            $_SESSION['login']              = $u['login'];
            $_SESSION['username']           = $u['login'];
            $_SESSION['nama_lengkap']       = $u['nama_user'];
            $_SESSION['nama_user']          = $u['nama_user'];
            $_SESSION['role']               = $role;
            $_SESSION['jenis_layanan_opti'] = $layanan;
            $_SESSION['bidang']             = $u['bidang'] ?? '';
            $_SESSION['last_activity']      = time();
            if (!isset($_SESSION['mask_client_name'])) {
                $_SESSION['mask_client_name'] = false;
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Validasi real-time terhadap sil2020.tb_arsipuser:
     * - Jika status = 0 (dinonaktifkan mentor), segera akhiri sesi dan blokir akses.
     * - Jika si_opti dikosongkan / 'user' langsung di database (bukan superadmin),
     *   turunkan role sesi menjadi 'user' agar konsisten dengan tb_arsipuser.
     */
    protected function verifyActiveArsipUser(): bool {
        // Sesi Administrator Maintenance sementara: langsung dicabut seketika jika saklar di config.ini dimatikan
        if (!empty($_SESSION['is_maintenance_admin'])) {
            $maintOn = (int)($this->f3->get('maintenance_admin_enabled') ?? 0) === 1
                && trim((string)($this->f3->get('maintenance_admin_user') ?? '')) !== ''
                && trim((string)($this->f3->get('maintenance_admin_pass_hash') ?? '')) !== '';
            if (!$maintOn) {
                unset(
                    $_SESSION['user_id'],
                    $_SESSION['role'],
                    $_SESSION['jenis_layanan_opti'],
                    $_SESSION['nama_lengkap'],
                    $_SESSION['nama_user'],
                    $_SESSION['is_maintenance_admin']
                );
                return false;
            }
            return true;
        }

        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        try {
            // Sinkronkan rotasi jabatan struktural Ketua Tim / PPK secara berkala (maks 1x per 60 detik per sesi)
            $nowTs = time();
            if (($nowTs - (int)($_SESSION['last_struktural_sync'] ?? 0)) >= 60) {
                \ArsipUser::syncStrukturalKetuaTim($this->db);
                $_SESSION['last_struktural_sync'] = $nowTs;
            }
            $rows = $this->db->exec(
                "SELECT status, si_opti, bidang FROM sil2020.tb_arsipuser WHERE id_user = ? LIMIT 1",
                [1 => $uid]
            );
            if (empty($rows)) {
                return false;
            }
            $u = $rows[0];
            $st = strtolower(trim((string)($u['status'] ?? '0')));
            $isActive = ($st === '1' || $st === 'aktif');
            if (!$isActive) {
                unset(
                    $_SESSION['user_id'],
                    $_SESSION['role'],
                    $_SESSION['jenis_layanan_opti'],
                    $_SESSION['nama_lengkap'],
                    $_SESSION['nama_user']
                );
                return false;
            }

            $siOptiRaw = trim((string)($u['si_opti'] ?? ''));
            $isSuperByBidang = strtolower(trim((string)($u['bidang'] ?? ''))) === 'all';
            if (!$isSuperByBidang && ($siOptiRaw === '' || strtolower($siOptiRaw) === 'user')) {
                $_SESSION['role'] = 'user';
                $_SESSION['jenis_layanan_opti'] = 'semua';
            }
            return true;
        } catch (\Throwable $e) {
            // Jika query gagal sementara, jangan paksa logout
            return true;
        }
    }

    /**
     * Wajibkan autentikasi login:
     * - Prioritas 1: Sesi SILOPTI aktif atau sesi SSO dari SIP PISAN (MYAPPSESSION) + validasi status tb_arsipuser
     * - Prioritas 2: Auto-login lokal HANYA jika dev_auto_login=1 di config.ini DAN diakses dari localhost
     * - Produksi: Redirect ke sso_login_url (SIP PISAN) bila belum login / status = 0
     */
    public function requireAuth(): void {
        if ($this->isLoggedIn() || $this->hydrateSessionFromSippisan()) {
            if ($this->verifyActiveArsipUser()) {
                return;
            }
        }

        $devAutoLogin = (int)($this->f3->get('dev_auto_login') ?? 0) === 1;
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
            $_SESSION['mask_client_name']   = false;
            return;
        }

        $ssoUrl = trim((string)($this->f3->get('sso_login_url') ?? ''));
        if ($ssoUrl !== '') {
            header('Location: ' . $ssoUrl);
            exit;
        }
        $this->f3->reroute('/login');
        exit;
    }

    /**
     * Alias requireLogin untuk kompatibilitas
     */
    public function requireLogin(): void {
        $this->requireAuth();
    }

    /**
     * Set notifikasi flash sukses
     */
    public function setFlashSuccess($message) {
        $_SESSION['flash_success'] = $message;
    }

    /**
     * Set notifikasi flash error
     */
    public function setFlashError($message) {
        $_SESSION['flash_error'] = $message;
    }

    /**
     * Set notifikasi flash warning / peringatan
     */
    public function setFlashWarning($message) {
        $_SESSION['flash_warning'] = $message;
    }

    /**
     * Set notifikasi flash info
     */
    public function setFlashInfo($message) {
        $_SESSION['flash_info'] = $message;
    }

    /**
     * Interceptor global beforeroute
     */
    public function beforeroute($f3) {
        $path = $f3->get('PATH');

        // Pastikan CSRF token tersedia dalam sesi
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
        }
        $f3->set('csrf_token', $_SESSION['csrf_token']);

        // Sinkronisasi sesi dari SSO SIP PISAN; auto-login default Superadmin HANYA di localhost saat dev_auto_login=1
        if (empty($_SESSION['user_id']) && !$this->hydrateSessionFromSippisan()) {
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
                $_SESSION['mask_client_name']   = false;
            }
        }

        // Perbarui Hive F3 dengan session aktif
        $f3->set('SESSION.user_id', $_SESSION['user_id'] ?? null);
        $f3->set('SESSION.login', $_SESSION['login'] ?? '');
        $f3->set('SESSION.username', $_SESSION['username'] ?? 'fajriasa');
        $f3->set('SESSION.nama_lengkap', $_SESSION['nama_lengkap'] ?? 'Fajriasa Erdanus');
        $f3->set('SESSION.nama_user', $_SESSION['nama_user'] ?? 'Fajriasa Erdanus');
        $f3->set('SESSION.role', $_SESSION['role'] ?? 'superadmin');
        $f3->set('SESSION.jenis_layanan_opti', $_SESSION['jenis_layanan_opti'] ?? 'semua');
        $f3->set('SESSION.bidang', $_SESSION['bidang'] ?? 'all');
        $f3->set('SESSION.mask_client_name', $_SESSION['mask_client_name'] ?? false);

        // Jika rute adalah login/otp, langsung arahkan ke halaman utama sesuai role
        if (in_array($path, ['/login', '/login/otp', '/login/otp/verify', '/login/otp/resend'])) {
            $f3->reroute($this->isKeuangan() ? '/pembayaran' : '/dashboard');
            return;
        }

        $_SESSION['last_activity'] = time();

        // Proteksi CSRF Global untuk Semua Request POST
        if ($f3->get('VERB') === 'POST' && !in_array($path, ['/login', '/login/otp/verify', '/login/otp/resend'], true)) {
            $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            $postToken   = $f3->get('POST.csrf_token');
            $submittedToken = !empty($postToken) ? (string)$postToken : (string)$headerToken;
            $sessionToken   = (string)($_SESSION['csrf_token'] ?? '');

            if ($sessionToken === '' || $submittedToken === '' || !hash_equals($sessionToken, $submittedToken)) {
                $isJsonOrAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
                    || strpos(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
                    || strpos(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false
                    || $headerToken !== '';

                if ($isJsonOrAjax) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'ok'      => false,
                        'success' => false,
                        'pesan'   => 'Token keamanan (CSRF) tidak valid atau sesi kedaluwarsa. Silakan muat ulang halaman.',
                        'error'   => 'CSRF token tidak valid.'
                    ]);
                    exit;
                }

                $_SESSION['flash_error'] = 'Token keamanan (CSRF) tidak valid atau sesi form telah kedaluwarsa. Silakan muat ulang halaman dan coba lagi.';
                $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
                $refHost = strtolower((string)(parse_url($referer, PHP_URL_HOST) ?? ''));
                $curHost = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
                $refScheme = strtolower((string)(parse_url($referer, PHP_URL_SCHEME) ?? ''));
                if ($referer !== '' && $refHost !== '' && $curHost !== '' && $refHost === $curHost && in_array($refScheme, ['http', 'https'], true)) {
                    header('Location: ' . $referer);
                } else {
                    $f3->reroute('/dashboard');
                }
                exit;
            }
        }
    }

    /**
     * Catat Jejak Audit / Activity Log untuk Seluruh Modul OPTI
     */
    protected function logActivity($arg1 = 0, $arg2 = '', $arg3 = '', $arg4 = '') {
        $userRole = $this->getUserRole() ?? 'user';
        // Superadmin dikecualikan dari tracking aktivitas/log akses agar pengecekan teknis tidak mengotori riwayat alur order
        if (strtolower(trim((string)$userRole)) === 'superadmin') {
            return;
        }
        $userId = (int)$this->getUserId();
        $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'User');
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $orderId = 0;
        $modul = 'order';
        $aksi = 'proses';
        $deskripsi = '';

        if (is_numeric($arg1) && (int)$arg1 > 0) {
            // Pattern 1: ($orderId, $modul, $aksi, $deskripsi)
            $orderId = (int)$arg1;
            $modul = (string)$arg2;
            $aksi = (string)$arg3;
            $deskripsi = (string)$arg4;
        } elseif (is_numeric($arg2) && (int)$arg2 > 0) {
            // Pattern 2: ($modul, $orderId, $aksi, $deskripsi)
            $orderId = (int)$arg2;
            $modul = (string)$arg1;
            $aksi = (string)$arg3;
            $deskripsi = (string)$arg4;
        } elseif (is_numeric($arg3) && (int)$arg3 > 0) {
            // Pattern 3: ($aksi, $modul, $orderId, $deskripsi)
            $orderId = (int)$arg3;
            $aksi = (string)$arg1;
            $modul = (string)$arg2;
            $deskripsi = (string)$arg4;
        } else {
            $orderId = is_numeric($arg1) ? (int)$arg1 : (is_numeric($arg2) ? (int)$arg2 : 0);
            $modul = (string)$arg2;
            $aksi = (string)$arg3;
            $deskripsi = (string)$arg4;
        }

        try {
            $db = $this->db ?? \Base::instance()->get('DB');
            if ($db) {
                $db->exec(
                    "INSERT INTO opti_activity_log (order_id, modul, aksi, deskripsi, user_id, user_nama, user_role, ip_address, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                    [
                        1 => $orderId,
                        2 => (string)$modul,
                        3 => (string)$aksi,
                        4 => (string)$deskripsi,
                        5 => $userId,
                        6 => $userNama,
                        7 => $userRole,
                        8 => $ip
                    ]
                );
            }
        } catch (\Exception $e) {}
    }

    /**
     * URL tombol Lihat Pratinjau pada kartu Kontrak (PKS) di detail PO. Selalu ada kalau PKS sudah dibuat, supaya semua peran bisa
     * membuka pratinjaunya (halaman PKS ?lihat=1 boleh dibuka semua user yang login). Tautan unduh Word (/unduh) hanya dipakai untuk
     * peran yang memang boleh mengunduh (Superadmin, Humas, Admin PKS, Tim Mitra); peran lain mendapat tautan lihat saja.
     */
    protected function urlPksKartu($poId) {
        $base = (string) \Base::instance()->get('BASE');
        $boleh = $this->isSuperadmin() || $this->isTimMitra() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true);
        return $base . '/pks/' . (int) $poId . ($boleh ? '/unduh' : '/form?lihat=1');
    }

    /**
     * Potongan SQL (alias order_layanan = $o): order yang SUDAH BOLEH disusun PO-nya, dipakai untuk daftar "PO Masuk" & badge sidebar.
     * Sama dengan syaratPoTerpenuhi(): penawaran DEAL + pembayaran sudah mulai (termin 1 / sebagian / lunas / Surat Kesanggupan Bayar)
     * + SPM (Tahap 7) SUDAH DIAKTIFKAN. Simpan draf SPM belum mengisi tanggal_spm_mulai / tanggal_terima_sampel, jadi tidak lolos.
     */
    protected function sqlSyaratPoMasuk($o = 'o') {
        return "(EXISTS (SELECT 1 FROM tb_surat_penawaran spd WHERE spd.order_id = {$o}.id AND COALESCE(spd.status, '') <> 'draft' AND spd.status_respon_klien = 'deal')"
            . " AND ({$o}.tanggal_spm_mulai IS NOT NULL OR {$o}.tanggal_terima_sampel IS NOT NULL)"
            . " AND ({$o}.status_keuangan = 'lunas'"
            . " OR EXISTS (SELECT 1 FROM opti_pembayaran pbx WHERE pbx.order_id = {$o}.id AND pbx.is_kesanggupan_bayar = 1 AND pbx.status_verifikasi = 'terverifikasi')"
            . " OR (EXISTS (SELECT 1 FROM tb_surat_penawaran skx WHERE skx.order_id = {$o}.id AND skx.surat_kesanggupan_bayar IS NOT NULL AND skx.surat_kesanggupan_bayar <> '')"
            . "     AND EXISTS (SELECT 1 FROM opti_pembayaran pb2 WHERE pb2.order_id = {$o}.id AND pb2.status_verifikasi = 'terverifikasi' AND pb2.jumlah > 0))))";
    }

    /**
     * Syarat penerbitan PO Kegiatan sebuah order: pembayaran WAJIB LUNAS (atau Surat Kesanggupan Bayar terverifikasi Keuangan / file SKB + termin terverifikasi)
     * DAN titik awal pengerjaan / SPM sudah aktif.
     * @return array ['ok' => bool, 'bayar' => bool, 'lunas' => bool, 'spm' => bool, 'deal' => bool, 'pesan' => string]
     */
    protected function syaratPoTerpenuhi($orderId) {
        $orderId = (int) $orderId;
        try {
            $r = $this->db->exec(
                "SELECT o.status_keuangan, o.estimasi_biaya, o.tanggal_spm_mulai, o.tanggal_terima_sampel, o.status AS status_order,
                        (SELECT COUNT(*) FROM tb_surat_penawaran dl WHERE dl.order_id = o.id AND COALESCE(dl.status, '') <> 'draft' AND dl.status_respon_klien = 'deal') AS jumlah_deal,
                        COALESCE(sp.nominal_penawaran, 0) AS nominal_penawaran,
                        COALESCE(sp.surat_kesanggupan_bayar, '') AS surat_kesanggupan_bayar,
                        (SELECT COALESCE(SUM(jumlah), 0) FROM opti_pembayaran p WHERE p.order_id = o.id AND (p.is_kesanggupan_bayar = 0 OR p.is_kesanggupan_bayar IS NULL) AND p.status_verifikasi = 'terverifikasi') AS total_terbayar,
                        (SELECT COUNT(*) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.is_kesanggupan_bayar = 1 AND p.status_verifikasi = 'terverifikasi') AS jumlah_kb
                 FROM order_layanan o
                 LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                     SELECT id FROM tb_surat_penawaran
                     WHERE order_id = o.id AND COALESCE(status, '') <> 'draft'
                     ORDER BY (status_respon_klien = 'deal') DESC, id DESC
                     LIMIT 1
                 )
                 WHERE o.id = ? LIMIT 1",
                [1 => $orderId]
            );
        } catch (\Exception $e) {
            // gagal baca data: tolak (fail-closed), jangan meloloskan PO yang syaratnya tidak bisa diperiksa
            return ['ok' => false, 'bayar' => false, 'lunas' => false, 'spm' => false, 'deal' => false, 'pesan' => 'Data order tidak bisa diperiksa sekarang. Coba lagi beberapa saat.'];
        }
        if (empty($r)) { return ['ok' => false, 'bayar' => false, 'lunas' => false, 'spm' => false, 'deal' => false, 'pesan' => 'Order tidak ditemukan.']; }

        $biayaAcuan = (float)($r[0]['nominal_penawaran'] ?: $r[0]['estimasi_biaya']);
        $totalTerbayar = (float)($r[0]['total_terbayar'] ?? 0);
        $jumlahKb = (int)($r[0]['jumlah_kb'] ?? 0);
        $punyaFileSkb = !empty(trim((string)($r[0]['surat_kesanggupan_bayar'] ?? '')));
        $punyaSkb = ($jumlahKb > 0) || ($punyaFileSkb && $totalTerbayar > 0);
        $statusKeu = (string)($r[0]['status_keuangan'] ?? '');

        $lunas = ($statusKeu === 'lunas')
            || ($biayaAcuan > 0 && $totalTerbayar >= $biayaAcuan)
            || $punyaSkb;

        // Auto-heal: jika pembayaran sudah mencapai biaya acuan tapi status_keuangan belum 'lunas', sinkronkan ke DB
        if ($lunas && $statusKeu !== 'lunas' && ($biayaAcuan > 0 && $totalTerbayar >= $biayaAcuan)) {
            try {
                $this->db->exec("UPDATE order_layanan SET status_keuangan = 'lunas' WHERE id = ?", [1 => $orderId]);
            } catch (\Exception $e) {}
        }

        // PO dapat dibuka jika pembayaran sudah Lunas, ada pembayaran Termin/Sebagian terverifikasi (> 0), atau Surat Kesanggupan Bayar terverifikasi Keuangan
        $adaTermin = ($statusKeu === 'terbayar_sebagian') || ($totalTerbayar > 0);
        $bayar = $lunas || $adaTermin;
        $spm   = !empty($r[0]['tanggal_spm_mulai']) || !empty($r[0]['tanggal_terima_sampel']);
        // Surat Penawaran wajib sudah DEAL (disetujui klien). Tanpa itu PO tidak boleh dibuat, dikirim, atau disetujui.
        $deal  = ((int) ($r[0]['jumlah_deal'] ?? 0)) > 0;
        $aktif = !in_array(strtolower(trim((string) ($r[0]['status_order'] ?? ''))), ['batal', 'ditolak'], true);
        if (!$deal) { $pesan = 'Surat Penawaran order ini belum berstatus DEAL (disetujui klien).'; }
        elseif (!$aktif) { $pesan = 'Order ini sudah dibatalkan atau ditolak.'; }
        elseif (!$bayar && !$spm) { $pesan = 'Pembayaran belum tercatat (minimal Termin 1 / Lunas / SKB terverifikasi) dan SPM belum diaktifkan.'; }
        elseif (!$bayar) { $pesan = 'Pembayaran order ini belum tercatat (minimal Termin 1 / Lunas / SKB terverifikasi Keuangan).'; }
        elseif (!$spm) { $pesan = 'SPM (Tahap 8) belum diaktifkan.'; }
        else { $pesan = ''; }
        return ['ok' => ($deal && $aktif && $bayar && $spm), 'bayar' => $bayar, 'lunas' => $lunas, 'spm' => $spm, 'deal' => $deal, 'pesan' => $pesan];
    }

    /**
     * Syarat penunjukan PIC PO / Ketua Pelaksana & Aktivasi SPM (Tahap 8):
     * Penawaran harus sudah DEAL (bukan draft) dan pembayaran sudah terverifikasi Keuangan
     * (Lunas, Termin/Sebagian, atau Surat Kesanggupan Bayar terverifikasi).
     */
    protected function syaratTunjukPelaksanaTerpenuhi(int $orderId): array {
        $orderId = (int)$orderId;
        if ($orderId <= 0) {
            return ['ok' => false, 'deal' => false, 'bayar_mulai' => false];
        }
        try {
            $r = $this->db->exec(
                "SELECT o.status_penawaran, o.status_keuangan, o.estimasi_biaya,
                        sp.status AS sp_status, sp.status_respon_klien, COALESCE(sp.nominal_penawaran, 0) AS nominal_penawaran,
                        COALESCE(sp.surat_kesanggupan_bayar, '') AS surat_kesanggupan_bayar,
                        (SELECT COALESCE(SUM(p.jumlah), 0) FROM opti_pembayaran p WHERE p.order_id = o.id AND (p.is_kesanggupan_bayar = 0 OR p.is_kesanggupan_bayar IS NULL) AND p.status_verifikasi = 'terverifikasi') AS total_terbayar,
                        (SELECT COUNT(*) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.is_kesanggupan_bayar = 1 AND p.status_verifikasi = 'terverifikasi') AS jml_skb
                 FROM order_layanan o
                 LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                     SELECT id FROM tb_surat_penawaran
                     WHERE order_id = o.id AND COALESCE(status, '') <> 'draft'
                     ORDER BY (status_respon_klien = 'deal') DESC, id DESC
                     LIMIT 1
                 )
                 WHERE o.id = ? LIMIT 1",
                [1 => $orderId]
            );
        } catch (\Throwable $e) {
            return ['ok' => false, 'deal' => false, 'bayar_mulai' => false];
        }
        if (empty($r)) {
            return ['ok' => false, 'deal' => false, 'bayar_mulai' => false];
        }
        $row = $r[0];
        $spNotDraft = (($row['sp_status'] ?? '') !== 'draft');
        $deal = (($row['status_penawaran'] ?? '') === 'deal') || ($spNotDraft && ($row['status_respon_klien'] ?? '') === 'deal');
        $biayaAcuan = (float)(!empty($row['nominal_penawaran']) ? $row['nominal_penawaran'] : ($row['estimasi_biaya'] ?? 0));
        $totalTerbayar = (float)($row['total_terbayar'] ?? 0);
        $bayarTuntas = (($row['status_keuangan'] ?? '') === 'lunas')
            || (($row['status_keuangan'] ?? '') === 'terbayar_sebagian')
            || ($totalTerbayar > 0)
            || ((int)($row['jml_skb'] ?? 0) > 0)
            || ($biayaAcuan > 0 && $totalTerbayar >= $biayaAcuan);
        return ['ok' => ($deal && $bayarTuntas), 'deal' => $deal, 'bayar_mulai' => $bayarTuntas, 'bayar_tuntas' => $bayarTuntas];
    }
    public function getMasterPenandatanganData()
    {
        $penandatanganList = [];
        $jabatanList = [];
        try {
            $dbSekre = $this->dbSekretariat ?: $this->db;
            $rows = $dbSekre->exec(
                "SELECT id_penandatangan, jabatan, nama, nip, showhide
                 FROM mst_penandatangan_lhu
                 WHERE showhide = 'show'
                   AND (LOWER(nama) LIKE '%dodiet%' OR LOWER(nama) LIKE '%joko%')
                 ORDER BY (LOWER(nama) LIKE '%dodiet%') DESC, id_penandatangan DESC"
            );
            $seenKey = [];
            $seenJab = [];
            foreach ($rows as $r) {
                $rawJab = str_ireplace(['<br>', '<br/>', '<br />', '&nbsp;'], ' ', $r['jabatan'] ?? '');
                $cleanJab = strip_tags($rawJab);
                $cleanJab = preg_replace('/\s+/', ' ', $cleanJab);
                $cleanJab = trim($cleanJab, " \t\n\r\0\x0B,");

                // Hapus "a.n. Kepala" jika diikuti jabatan definitif (misal: a.n Kepala Kepala Bagian... -> Kepala Bagian...)
                $cleanJab = preg_replace('/^a\.?n\.?\s+Kepala[,\s]+(Kepala|Ketua|Plt|Plh|Sekretaris|Bendahara)/i', '$1', $cleanJab);
                // Hapus prefix a.n. / an. / a.n / an
                $cleanJab = preg_replace('/^(a\.?n\.?|an\.)\s*/i', '', $cleanJab);
                // Hapus prefix Plh. / Plh / p.l.h. / p.l.h / plh
                $cleanJab = preg_replace('/^(p\.?l\.?h\.?|plh\.)\s*/i', '', $cleanJab);
                // Hapus prefix Plt. / Plt / p.l.t. / p.l.t / plt / a.n.t / ant
                $cleanJab = preg_replace('/^(p\.?l\.?t\.?|plt\.|a\.?n\.?t\.?|ant\.)\s*/i', '', $cleanJab);
                // Rapihkan spasi dan trailing koma
                $cleanJab = trim(preg_replace('/\s+/', ' ', $cleanJab), " \t\n\r\0\x0B,");

                $cleanNm = trim($r['nama'] ?? '');

                if (!empty($cleanJab) && !isset($seenJab[$cleanJab])) {
                    $seenJab[$cleanJab] = true;
                    $jabatanList[] = $cleanJab;
                }

                $key = strtolower($cleanNm . '|' . $cleanJab);
                if (!isset($seenKey[$key]) && !empty($cleanNm)) {
                    $seenKey[$key] = true;

                    // Klasifikasi kategori & ikon badge agar tampilan dropdown rapi dan terstruktur
                    $kategori = 'Pejabat & Unit Kerja';
                    $badgeClass = 'bg-secondary-subtle text-secondary border border-secondary-subtle';
                    $icon = 'bi-person-badge';

                    if (stripos($cleanJab, 'Ketua Tim') !== false) {
                        $kategori = 'Ketua Tim Kerja';
                        $badgeClass = 'bg-info-subtle text-info-emphasis border border-info-subtle';
                        $icon = 'bi-people';
                    } elseif (stripos($cleanJab, 'Kepala') !== false || stripos($cleanJab, 'Plh.') !== false || stripos($cleanJab, 'a.n') !== false) {
                        if (stripos($cleanJab, 'Bidang') !== false || stripos($cleanJab, 'Seksi') !== false) {
                            $kategori = 'Pejabat Bidang & Teknis';
                            $badgeClass = 'bg-warning-subtle text-warning-emphasis border border-warning-subtle';
                            $icon = 'bi-briefcase';
                        } else {
                            $kategori = 'Pimpinan Balai & Manajemen';
                            $badgeClass = 'bg-primary-subtle text-primary border border-primary-subtle';
                            $icon = 'bi-award';
                        }
                    }

                    $penandatanganList[] = [
                        'id'         => $r['id_penandatangan'],
                        'nama'       => $cleanNm,
                        'jabatan'    => $cleanJab,
                        'kategori'   => $kategori,
                        'badgeClass' => $badgeClass,
                        'icon'       => $icon,
                        'nip'        => trim($r['nip'] ?? '')
                    ];
                }
            }
        } catch (\Exception $e) {
            $penandatanganList = [
                ['id' => 21, 'nama' => 'Dodiet Prasetyo', 'jabatan' => 'Kepala', 'kategori' => 'Pimpinan Balai & Manajemen', 'badgeClass' => 'bg-primary-subtle text-primary border border-primary-subtle', 'icon' => 'bi-award', 'nip' => ''],
                ['id' => 18, 'nama' => 'Joko Pratomo', 'jabatan' => 'Kepala Bagian Tata Usaha', 'kategori' => 'Pimpinan Balai & Manajemen', 'badgeClass' => 'bg-primary-subtle text-primary border border-primary-subtle', 'icon' => 'bi-award', 'nip' => ''],
            ];
            $jabatanList = ['Kepala', 'Kepala Bagian Tata Usaha'];
        }

        return [$penandatanganList, $jabatanList];
    }
}
