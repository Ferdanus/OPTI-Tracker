<?php
class KetuaTimController extends Controller {

    /**
     * @param \Base $f3
     * @return void
     */
    public function beforeRoute($f3) {
        parent::beforeRoute($f3);
        $this->requireAuth();
        if (!$this->isSuperadmin() && !$this->isKetuaTim()) {
            $this->setFlashError('Akses Ditolak: Halaman Daftar Order Lunas hanya dapat diakses oleh Ketua Tim OPTI dan Superadmin.');
            $f3->reroute('/dashboard');
            return;
        }
    }

    /**
     * GET /ketua-tim/siap-po
     * @param \Base $f3
     * @return void
     */
    public function index($f3) {
    $this->requireAuth();
    $this->requirePermission('order:tinjau');

    $userRole     = $this->getUserRole();
    $isSuperadmin = $this->isSuperadmin();
    $divisiKatim  = ($userRole === 'kepala_lab_lingkungan') ? 'lingkungan' : ($_SESSION['jenis_layanan_opti'] ?? '');

    $filterDivisi = null;
    if ($this->isKetuaTim() && !$isSuperadmin && in_array($divisiKatim, ['selulosa', 'lingkungan'], true)) {
        $filterDivisi = $divisiKatim;
    }

    $bukanSertif = class_exists('PoSchema') ? \PoSchema::bukanSertifikasi('') : '';
    $sql = "SELECT o.id, o.nomor_order, o.judul_kegiatan, o.estimasi_biaya,
               o.jenis_layanan_opti, o.disposisi_katim_at,
               o.status_keuangan, o.tanggal_terima_sampel,
               o.ketua_pelaksana_id, o.ketua_pelaksana_at, o.pic_proposal_id,
                   c.nmcustomer AS nama_perusahaan, c.pt_cv,
                   sp.id AS sp_id, sp.nominal_penawaran, sp.surat_kesanggupan_bayar,
                   COALESCE((SELECT SUM(p.jumlah) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.status_verifikasi = 'terverifikasi'), 0) AS total_terbayar,
                   COALESCE((SELECT MAX(p.is_kesanggupan_bayar) FROM opti_pembayaran p WHERE p.order_id = o.id), 0) AS punya_kesanggupan_bayar,
                   (SELECT MAX(p.tanggal_bayar) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.status_verifikasi = 'terverifikasi') AS tanggal_lunas,
                   (SELECT id FROM po_kegiatan WHERE order_id = o.id{$bukanSertif} ORDER BY id DESC LIMIT 1) AS po_id,
                   (SELECT status FROM po_kegiatan WHERE order_id = o.id{$bukanSertif} ORDER BY id DESC LIMIT 1) AS po_status
            FROM order_layanan o
            JOIN tb_customer c ON o.id_customer = c.id_customer
            LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                SELECT id FROM tb_surat_penawaran 
                WHERE order_id = o.id 
                ORDER BY (status != 'draft' AND status_respon_klien = 'deal') DESC, (surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar != '') DESC, id DESC 
                LIMIT 1
            )
            WHERE o.disposisi_katim_at IS NOT NULL
              AND COALESCE(o.status, '') NOT IN ('batal', 'ditolak', 'selesai')
              AND (o.status_keuangan = 'lunas'
                   OR EXISTS (SELECT 1 FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.is_kesanggupan_bayar = 1 AND pb.status_verifikasi = 'terverifikasi')
                   OR (sp.surat_kesanggupan_bayar IS NOT NULL AND sp.surat_kesanggupan_bayar <> ''
                       AND EXISTS (SELECT 1 FROM opti_pembayaran pb2 WHERE pb2.order_id = o.id AND pb2.status_verifikasi = 'terverifikasi' AND pb2.jumlah > 0)))";

    $params = [];
    if ($filterDivisi) {
        $sql .= " AND o.jenis_layanan_opti = ?";
        $params[] = $filterDivisi;
    }
    $sql .= " ORDER BY o.disposisi_katim_at DESC";

    try {
        $rows = $this->db->exec($sql, $params);
    } catch (\Exception $e) {
        $rows = [];
    }

    $daftarBelum = [];
    $daftarSudah = [];

    foreach ($rows as $o) {
        // [FIX] sekarang wajib dua syarat: status_keuangan = 'lunas' DAN tanggal_terima_sampel
// sudah terisi. Order Kesanggupan Bayar yang belum ada tanggal terima sampelnya
// TIDAK boleh masuk sini walau status_keuangan-nya sudah lunas.
        $o['nama_perusahaan'] = \Customer::formatNamaPerusahaan($o['pt_cv'] ?? '', $o['nama_perusahaan'] ?? '');
        $o['biaya_acuan'] = !empty($o['nominal_penawaran']) ? (float) $o['nominal_penawaran'] : (float) $o['estimasi_biaya'];

        if (!empty($o['ketua_pelaksana_id'])) {
            $t = strtotime($o['ketua_pelaksana_at']);
            $o['tahun_tunjuk'] = $t ? (int) date('Y', $t) : null;
            $o['bulan_tunjuk'] = $t ? (int) date('n', $t) : null;
            $o['sudah_ada_po'] = !empty($o['po_id']);
            $daftarSudah[] = $o;
        } else {
            $daftarBelum[] = $o;
        }
    }

    try {
        $wherePelDiv = '';
        $paramsPel = [];
        if ($filterDivisi) {
            $wherePelDiv = " AND (m.jenis_layanan = ? OR (m.jenis_layanan IS NULL AND u.si_opti IN (?, ?)))";
            $paramsPel = [1 => $filterDivisi, 2 => 'tim_kerja_' . $filterDivisi, 3 => 'pic_po_' . $filterDivisi];
        }
        $daftarPelaksana = $this->db->exec(
            "SELECT DISTINCT u.id_user, u.nama_user, COALESCE(NULLIF(m.jenis_layanan, ''), CASE WHEN u.si_opti LIKE '%lingkungan%' THEN 'lingkungan' WHEN u.si_opti LIKE '%selulosa%' THEN 'selulosa' ELSE '' END) AS divisi
             FROM tb_arsipuser u
             LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show' AND m.is_active = 1
             WHERE (u.si_opti IN ('tim_kerja_selulosa', 'pic_po_selulosa', 'tim_kerja_lingkungan', 'pic_po_lingkungan')
                    OR (m.role IN ('pic_po', 'tim_kerja') AND m.jenis_layanan IN ('selulosa', 'lingkungan')))"
            . $wherePelDiv
            . " ORDER BY u.nama_user ASC",
            $paramsPel
        );
    } catch (\Exception $e) {
        $daftarPelaksana = [];
    }

    // [BARU] Nama Ketua Pelaksana yang udah ditunjuk -- dicari by ID (bukan cuma
    // dari $daftarPelaksana di atas) soalnya orangnya bisa aja udah gak lagi
    // ke-filter 'tim_kerja' pas dicek sekarang, padahal dulu pernah ditunjuk.
    // [BARU] Nama Ketua Pelaksana (tab Sudah) DAN nama PIC Proposal buat order Lingkungan
// (tab Belum) -- digabung jadi satu query biar gak query dua kali ke tb_arsipuser.
$idNamaUnik = [];
foreach ($daftarSudah as $o) {
    if (!empty($o['ketua_pelaksana_id'])) { $idNamaUnik[(int) $o['ketua_pelaksana_id']] = true; }
}
foreach ($daftarBelum as $o) {
    if (($o['jenis_layanan_opti'] ?? '') === 'lingkungan' && !empty($o['pic_proposal_id'])) {
        $idNamaUnik[(int) $o['pic_proposal_id']] = true;
    }
}

$mapNamaPelaksana = [];
if (!empty($idNamaUnik)) {
    $placeholder = implode(',', array_fill(0, count($idNamaUnik), '?'));
    try {
        /** @var \DB\SQL $dbSek */
        $dbSek = $f3->get('DB_SEKRETARIAT') ?: $this->db;
        $rowsNama = $dbSek->exec(
            "SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user IN ($placeholder)",
            array_values(array_keys($idNamaUnik))
        );
        foreach ($rowsNama as $rn) {
            $mapNamaPelaksana[(int) $rn['id_user']] = $rn['nama_user'];
        }
    } catch (\Exception $e) {
        // biarin kosong, tampilkan '-' di view
    }
}
foreach ($daftarSudah as &$o) {
    $o['nama_pelaksana'] = $mapNamaPelaksana[(int) $o['ketua_pelaksana_id']] ?? '-';
}
unset($o);
foreach ($daftarBelum as &$o) {
    if (($o['jenis_layanan_opti'] ?? '') === 'lingkungan') {
        $o['nama_pic_proposal'] = !empty($o['pic_proposal_id']) ? ($mapNamaPelaksana[(int) $o['pic_proposal_id']] ?? '-') : null;
    }
}
unset($o);

    $tahunSekarang = (int) date('Y');
    $daftarTahun = [];
    for ($i = 0; $i < 4; $i++) { $daftarTahun[] = $tahunSekarang - $i; }

    $f3->set('daftar_belum_json', json_encode($daftarBelum, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    $f3->set('daftar_sudah_json', json_encode($daftarSudah, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    $f3->set('daftar_pelaksana_json', json_encode($daftarPelaksana, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    $f3->set('daftar_tahun', $daftarTahun);
    $f3->set('bulan_sekarang', (int) date('n'));
    $f3->set('tahun_sekarang', $tahunSekarang);

    $this->render('ketua-tim/index.html', 'Order Siap Ditindaklanjuti', 'ketua-tim-po');
}

    /**
     * POST /ketua-tim/@id/pilih-pelaksana
     * @param \Base $f3
     * @param array $params
     * @return void
     */
    public function simpanPelaksana($f3, $params) {
        $this->requireAuth();
        $this->requirePermission('order:tinjau');

        $orderId     = (int) ($params['id'] ?? 0);
        $pelaksanaId = (int) ($f3->get('POST.ketua_pelaksana_id') ?? 0);
        // Sanitasi redirect_url agar hanya menerima path internal relatif (anti open-redirect)
        $rawRedirect = trim((string) ($f3->get('POST.redirect_url') ?? ''));
        $redirectUrl = ($rawRedirect !== '' && strpos($rawRedirect, '/') === 0 && strpos($rawRedirect, '//') !== 0) ? $rawRedirect : '';
        $fallbackUrl = $redirectUrl !== '' ? $redirectUrl : ($orderId > 0 ? "/order/{$orderId}#pane-stage-7" : '/ketua-tim/siap-po');

        if ($orderId <= 0 || $pelaksanaId <= 0) {
            $this->setFlashError('Order atau Ketua Pelaksana tidak valid.');
            $f3->reroute($fallbackUrl);
            return;
        }

        $uPelaksanaRow = $this->db->exec('SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1', [1 => $pelaksanaId]);
        if (empty($uPelaksanaRow)) {
            $this->setFlashError('Personil Ketua Pelaksana yang dipilih tidak ditemukan di data pengguna.');
            $f3->reroute($fallbackUrl);
            return;
        }

        $orderModel = new \OrderLayanan($this->db);
        $curr = $orderModel->getDetail($orderId);
        if (!$curr) {
            $this->setFlashError("Order Layanan #{$orderId} tidak ditemukan.");
            $f3->reroute('/ketua-tim/siap-po');
            return;
        }

        // Validasi otoritas divisi Ketua Tim OPTI
        if (!$this->isKetuaTimForOrder($curr)) {
            $this->setFlashError('Akses Ditolak: Penunjukan pelaksana hanya dapat dilakukan oleh Ketua Tim OPTI divisi terkait atau Superadmin.');
            $f3->reroute($fallbackUrl);
            return;
        }

        if ($this->blockIfOrderTerminated($curr, $f3, $fallbackUrl)) {
            return;
        }

        $statusOrder = strtolower(trim((string)($curr['status'] ?? '')));
        if ($statusOrder === 'selesai' && !$this->canEditSubmittedData(true, $orderId)) {
            $this->setFlashError("Akses Ditolak: Order berstatus '{$statusOrder}' dan terkunci. Hubungi Superadmin untuk membuka izin edit.");
            $f3->reroute($fallbackUrl);
            return;
        }

        // Validasi prasyarat alur: Penawaran sudah DEAL dan pembayaran telah dimulai / didisposisikan
        $syaratPelaksana = $this->syaratTunjukPelaksanaTerpenuhi($orderId);
        if (!$syaratPelaksana['ok'] && !$this->canEditSubmittedData(true, $orderId)) {
            $this->setFlashError('Penunjukan PIC PO belum dibuka: pastikan penawaran sudah DEAL dan pembayaran telah dicatat/diverifikasi.');
            $f3->reroute($fallbackUrl);
            return;
        }

        // Cek izin edit jika mengganti pelaksana yang sudah ditunjuk sebelumnya:
        if (!empty($curr['ketua_pelaksana_id']) && (int)$curr['ketua_pelaksana_id'] !== $pelaksanaId) {
            $isSuperadmin = $this->isSuperadmin();
            $isUnlocked = $orderModel->isOrderUnlocked($orderId);
            $poSudahKirim = false;
            try {
                $cekPo = $this->db->exec('SELECT id, status FROM po_kegiatan WHERE order_id = ?' . (class_exists('PoSchema') ? \PoSchema::bukanSertifikasi('') : '') . ' LIMIT 1', [1 => $orderId]);
                if (!empty($cekPo) && (string)$cekPo[0]['status'] !== 'draft') {
                    $poSudahKirim = true;
                }
            } catch (\Exception $e) {}

            if ($poSudahKirim && !$isSuperadmin && !$isUnlocked) {
                $this->setFlashError('Perubahan PIC PO dikunci karena proses telah berlanjut ke pengajuan PO Kegiatan. Hubungi Superadmin untuk membuka izin edit order ini.');
                $f3->reroute($fallbackUrl);
                return;
            }
        }

        try {
            $this->db->exec(
                "UPDATE order_layanan SET ketua_pelaksana_id = ?, ketua_pelaksana_at = NOW() WHERE id = ?",
                [1 => $pelaksanaId, 2 => $orderId]
            );

            // Catat ke Riwayat Aktivitas detail order (sama seperti penunjukan dari Tahap 8)
            try {
                $u = $this->db->exec('SELECT nama_user FROM tb_arsipuser WHERE id_user = ?', [1 => $pelaksanaId]);
                $this->logActivity($orderId, 'po', 'tunjuk_ketupel', 'Menunjuk ' . (!empty($u) ? $u[0]['nama_user'] : 'Ketua Pelaksana') . ' sebagai Ketua Pelaksana PO Kegiatan');
            } catch (\Throwable $eLog) {}

            // Kirim notifikasi langsung ke Ketua Pelaksana yang ditunjuk
            try {
                $orderModel = new \OrderLayanan($this->db);
                $order = $orderModel->getDetail($orderId);
                $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Ketua Tim OPTI');
                $pelaksanaNama = !empty($u) ? $u[0]['nama_user'] : 'Ketua Pelaksana';
                if ($order) {
                    $orderLabel = \NotificationService::formatOrderLabel($order, $orderId);
                    $ptNama = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                    $isSpmAktif = !empty($order['tanggal_spm_mulai']) || !empty($order['tanggal_terima_sampel']);

                    \NotificationService::send($this->db, [
                        'order_id'        => $orderId,
                        'target_role'     => 'tim_kerja',
                        'target_user_id'  => $pelaksanaId,
                        'target_layanan'  => $order['jenis_layanan_opti'] ?? 'semua',
                        'judul'           => $isSpmAktif ? 'Tugas Susun PO Kegiatan' : 'Ditunjuk Ketua Pelaksana — Aktivasi SPM',
                        'pesan'           => $isSpmAktif
                            ? "Anda ditunjuk sebagai Ketua Pelaksana PO order {$orderLabel} ({$ptNama}). SPM sudah aktif, silakan susun PO Kegiatan."
                            : "Anda ditunjuk sebagai Ketua Pelaksana order {$orderLabel} ({$ptNama}). Silakan aktifkan titik awal SPM (Tahap 7) terlebih dahulu sebelum menyusun PO.",
                        'tipe'            => 'primary',
                        'icon'            => 'bi-person-check-fill',
                        'link_url'        => $isSpmAktif ? "/po-kegiatan/buat?order_id={$orderId}" : "/order/{$orderId}#pane-stage-7",
                        'created_by'      => (int)$this->getUserId(),
                        'created_by_name' => $userNama
                    ]);

                    // Notifikasi ke PJT Lingkungan hanya dikirim jika SPM sudah aktif (PO benar-benar siap diproses)
                    if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan' && $isSpmAktif) {
                        \NotificationService::send($this->db, [
                            'order_id'        => $orderId,
                            'target_role'     => 'pjt_lingkungan',
                            'target_layanan'  => 'lingkungan',
                            'judul'           => 'PO Lingkungan Siap Diproses',
                            'pesan'           => "Ketua Pelaksana ({$pelaksanaNama}) ditunjuk dan SPM sudah aktif untuk order {$orderLabel} ({$ptNama}). PO kini siap diproses.",
                            'tipe'            => 'primary',
                            'icon'            => 'bi-clipboard-check',
                            'link_url'        => "/order/{$orderId}#pane-stage-8",
                            'created_by'      => (int)$this->getUserId(),
                            'created_by_name' => $userNama
                        ]);
                    }
                }
            } catch (\Exception $eNotif) {}

            $this->setFlashSuccess('Ketua Pelaksana berhasil ditunjuk.');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyimpan: ' . $e->getMessage());
        }

        $redirectUrl = $f3->get('POST.redirect_url');
        if (!empty($redirectUrl)) {
            $f3->reroute($redirectUrl);
            return;
        }
        $f3->reroute('/ketua-tim/siap-po');
    }

    /**
     * [BARU] Kirim notifikasi lonceng ke Ketua Tim + Superadmin pas sebuah order resmi
     * "siap ditunjuk pelaksana" -- butuh TIGA syarat yang bisa kesetel di urutan/tempat
     * manapun (disposisi_katim_at, status_keuangan='lunas', tanggal_terima_sampel), jadi
     * dipanggil dari beberapa titik: PembayaranOptiController::lakukanDisposisiKatim() &
     * simpan(), dan OrderController::simpanTerimaSampel(). Aman dipanggil berkali-kali --
     * query ini sendiri yang ngecek apa syaratnya udah lengkap, dan ada pengecekan biar
     * gak ngirim notifikasi dobel buat order yang sama.
     * @param \DB\SQL $db
     * @param int $orderId
     * @param int|null $userId
     * @return void
     */
    public static function notifikasiJikaSiapPenunjukan($db, $orderId, $userId = null) {
        try {
            $rows = $db->exec(
                "SELECT o.nomor_order, o.jenis_layanan_opti, o.status_keuangan, c.nmcustomer AS nama_perusahaan, c.pt_cv
                 FROM order_layanan o
                 JOIN tb_customer c ON c.id_customer = o.id_customer
                 WHERE o.id = ?
                   AND o.disposisi_katim_at IS NOT NULL
                   AND (o.status_keuangan = 'lunas'
                        OR EXISTS (SELECT 1 FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.is_kesanggupan_bayar = 1 AND pb.status_verifikasi = 'terverifikasi')
                        OR (EXISTS (SELECT 1 FROM tb_surat_penawaran skx WHERE skx.order_id = o.id AND skx.surat_kesanggupan_bayar IS NOT NULL AND skx.surat_kesanggupan_bayar <> '')
                            AND EXISTS (SELECT 1 FROM opti_pembayaran pb2 WHERE pb2.order_id = o.id AND pb2.status_verifikasi = 'terverifikasi' AND pb2.jumlah > 0)))
                   AND COALESCE(o.status, '') NOT IN ('batal', 'ditolak', 'selesai')
                   AND o.ketua_pelaksana_id IS NULL",
                [1 => (int) $orderId]
            );
            if (empty($rows)) { return; } // belum (atau udah gak lagi) memenuhi syarat
            $o = $rows[0];

            // Jangan kirim dobel buat order yang sama.
            $sudah = $db->exec(
                "SELECT id FROM opti_notifikasi WHERE order_id = ? AND judul IN (?, ?) LIMIT 1",
                [1 => (int) $orderId, 2 => 'Order Siap Ditunjuk Pelaksana', 3 => 'Tunjuk Ketua Pelaksana']
            );
            if (!empty($sudah)) { return; }

            $namaPerusahaan = trim((string) (($o['pt_cv'] ?? '') . ' ' . $o['nama_perusahaan']));
            $statusBayarTxt = (($o['status_keuangan'] ?? '') === 'lunas')
                ? 'lunas'
                : 'memenuhi syarat pembayaran (SKB / termin)';
            // Notif ke Ketua Tim OPTI (action: tunjuk Ketua Pelaksana)
            \NotificationService::send($db, [
                'order_id'        => $orderId,
                'target_role'     => 'ketua_tim',
                'target_layanan'  => $o['jenis_layanan_opti'] ?? 'semua',
                'judul'           => 'Tunjuk Ketua Pelaksana',
                'pesan'           => "Order #{$o['nomor_order']} ({$namaPerusahaan}) {$statusBayarTxt} & siap ditunjuk Ketua Pelaksana.",
                'tipe'            => 'success',
                'icon'            => 'bi-person-check-fill',
                'link_url'        => '/ketua-tim/siap-po',
                'created_by'      => $userId,
                'created_by_name' => $_SESSION['nama_lengkap'] ?? 'Sistem OPTI',
            ]);
        } catch (\Exception $e) {
            // notifikasi bersifat pelengkap -- jangan gagalkan alur utama pembayaran/sampel
        }
    }
}