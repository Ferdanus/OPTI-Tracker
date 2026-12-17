<?php

/**
 * PembayaranController (mandiri, tidak bergantung tabel `po`)
 *
 * [DIUBAH] index(): filter search/divisi/status/tahun sekarang dibangun
 * SEKALI (whereParts/params) dan dipakai ULANG di kedua query (tabel rekap
 * per-order & tabel histori transaksi mentah) -- sebelumnya filter cuma
 * kepakai di tabel rekap, tabel histori selalu nampilin semua transaksi.
 *
 * [DIUBAH] status_keuangan = 'lunas' secara default DISEMBUNYIKAN dari
 * daftar (biar fokus ke yang masih perlu ditagih), TAPI kalau filter
 * Status Pembayaran dipilih manual ke 'lunas', order itu ikut muncul lagi.
 */
class PembayaranOptiController extends Controller {

    protected $allowedExt  = ['pdf', 'jpg', 'jpeg', 'png'];
    protected $allowedMime = ['application/pdf', 'image/jpeg', 'image/png'];
    protected $maxSize     = 5242880; // 5MB

    /**
     * @param \Base $f3
     * @return void
     */
    public function beforeRoute($f3) {
        parent::beforeRoute($f3);
        $this->requireAuth();
        $pattern = (string)($f3->get('PATTERN') ?? '');
        if ($pattern === '/pembayaran/bukti/@id') {
            return;
        }
        if (!$this->isSuperadmin() && !$this->isKeuangan()) {
            $this->setFlashError('Akses Ditolak: Modul Pembayaran hanya dapat diakses oleh Tim Keuangan dan Superadmin.');
            $f3->reroute('/dashboard');
            return;
        }
    }

    protected function ensureSchema(): void {
        static $done = false;
        if ($done) return;
        // Kolom tanggal pengesahan per transaksi (dipakai Edit Pembayaran di tab Sedang Berjalan & Selesai)
        try {
            $colSah = $this->db->exec("SHOW COLUMNS FROM opti_pembayaran LIKE 'tanggal_pengesahan'");
            if (empty($colSah)) {
                $this->db->exec("ALTER TABLE opti_pembayaran ADD COLUMN tanggal_pengesahan DATE NULL AFTER tanggal_bayar");
            }
        } catch (\Exception $e) {}
        try {
            $colsSp = $this->db->exec("SHOW COLUMNS FROM tb_surat_penawaran LIKE 'surat_kesanggupan_bayar'");
            if (empty($colsSp)) {
                $this->db->exec("ALTER TABLE tb_surat_penawaran ADD COLUMN surat_kesanggupan_bayar VARCHAR(255) NULL AFTER status_respon_klien");
            }
            $colsPay = $this->db->exec("SHOW COLUMNS FROM opti_pembayaran LIKE 'is_kesanggupan_bayar'");
            if (empty($colsPay)) {
                $this->db->exec("ALTER TABLE opti_pembayaran ADD COLUMN is_kesanggupan_bayar TINYINT(1) NOT NULL DEFAULT 0 AFTER status_verifikasi");
            }
            $done = true;
        } catch (\Exception $e) {}
    }

    /**
     * GET /pembayaran
     * @param \Base $f3
     * @return void
     */
    public function index($f3) {
        $this->requirePermission('pembayaran:view', '/dashboard');
        $this->ensureSchema();
        $userRole    = $this->getUserRole();
        $isKetuaTim  = ($userRole === 'ketua_tim');
        $divisiKatim = $_SESSION['jenis_layanan_opti'] ?? '';

        // ---- Tab 1: Baru Masuk (Order yang sudah Deal / Siap Bayar tapi belum ada transaksi pembayaran) ----
        // Hanya order yang SUDAH didisposisikan ke Keuangan (tombol Disposisi ke Keuangan di Tahap 5).
        // DEAL saja belum cukup: penanda disposisi = status_keuangan 'menunggu_pembayaran'.
        $sqlBaru = "SELECT o.id, o.nomor_permintaan, o.nomor_order, o.judul_kegiatan, o.estimasi_biaya, o.tanggal_masuk, o.created_at,
                           o.jenis_layanan_opti, o.status_keuangan, o.status_penawaran, o.status_rancop,
                           c.nmcustomer AS nama_perusahaan, c.pt_cv,
                           sp.id AS sp_id, sp.surat_kesanggupan_bayar, sp.nominal_penawaran
                    FROM order_layanan o
                    JOIN tb_customer c ON o.id_customer = c.id_customer
                    LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                        SELECT id FROM tb_surat_penawaran 
                        WHERE order_id = o.id 
                        ORDER BY (status_respon_klien = 'deal') DESC, (surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar != '') DESC, id DESC 
                        LIMIT 1
                    )
                    WHERE (
                        o.status_keuangan = 'menunggu_pembayaran'
                    )
                    AND o.id NOT IN (SELECT DISTINCT order_id FROM opti_pembayaran)
                    AND (o.status_keuangan IS NULL OR o.status_keuangan != 'lunas')
                    AND (o.status IS NULL OR o.status NOT IN ('batal', 'ditolak'))
                    AND (o.status_rancop IS NULL OR o.status_rancop != 'batal')
                    ORDER BY o.id DESC";
        $daftarBaru = $this->safeQuery($sqlBaru);
        foreach ($daftarBaru as &$o) {
            $o['nama_perusahaan'] = \Customer::formatNamaPerusahaan($o['pt_cv'] ?? '', $o['nama_perusahaan'] ?? '');
            $o['biaya_acuan'] = !empty($o['nominal_penawaran']) ? (float)$o['nominal_penawaran'] : (float)$o['estimasi_biaya'];
            $t = !empty($o['tanggal_masuk']) ? strtotime($o['tanggal_masuk']) : (!empty($o['created_at']) ? strtotime($o['created_at']) : null);
            $o['tahun_masuk'] = $t ? (int) date('Y', $t) : null;
            $o['bulan_masuk'] = $t ? (int) date('n', $t) : null;
        }
        unset($o);

        // ---- Tab 2 & 3: Sedang Berjalan & Lunas ----
        $sqlPunyaPembayaran = "SELECT o.id, o.nomor_permintaan, o.nomor_order, o.judul_kegiatan, o.estimasi_biaya, o.created_at, o.tanggal_masuk,
                                      o.jenis_layanan_opti, o.disposisi_katim_at, o.status_keuangan,
                                      c.nmcustomer AS nama_perusahaan, c.pt_cv,
                                      sp.id AS sp_id, sp.surat_kesanggupan_bayar, sp.nominal_penawaran,
                                      COALESCE((SELECT SUM(p.jumlah) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.status_verifikasi = 'terverifikasi'), 0) AS total_terbayar,
                                      COALESCE((SELECT COUNT(p.id) FROM opti_pembayaran p WHERE p.order_id = o.id AND (p.is_kesanggupan_bayar = 0 OR p.is_kesanggupan_bayar IS NULL)), 0) AS jumlah_termin,
                                      COALESCE((SELECT MAX(p.is_kesanggupan_bayar) FROM opti_pembayaran p WHERE p.order_id = o.id), 0) AS punya_kesanggupan_bayar,
                                      (SELECT MAX(p.tanggal_bayar) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.status_verifikasi = 'terverifikasi') AS tanggal_bayar_terakhir
                               FROM order_layanan o
                               JOIN tb_customer c ON o.id_customer = c.id_customer
                               LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                                   SELECT id FROM tb_surat_penawaran 
                                   WHERE order_id = o.id 
                                   ORDER BY (status_respon_klien = 'deal') DESC, (surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar != '') DESC, id DESC 
                                   LIMIT 1
                               )
                               WHERE o.id IN (SELECT DISTINCT order_id FROM opti_pembayaran)
                                  OR o.status_keuangan IN ('lunas', 'sebagian', 'terbayar_sebagian')
                               ORDER BY o.id DESC";
        $rowsPembayaran = $this->safeQuery($sqlPunyaPembayaran);

        $daftarBerjalan = [];
        $daftarLunas = [];

        foreach ($rowsPembayaran as $o) {
            $o['nama_perusahaan'] = \Customer::formatNamaPerusahaan($o['pt_cv'] ?? '', $o['nama_perusahaan'] ?? '');
            $biayaAcuan = !empty($o['nominal_penawaran']) ? (float) $o['nominal_penawaran'] : (float) $o['estimasi_biaya'];
            $terbayar   = (float) $o['total_terbayar'];

            if (($biayaAcuan > 0 && $terbayar >= $biayaAcuan) || ($o['status_keuangan'] ?? '') === 'lunas') {
                $tglLunas = !empty($o['tanggal_bayar_terakhir']) ? $o['tanggal_bayar_terakhir'] : (!empty($o['tanggal_masuk']) ? $o['tanggal_masuk'] : date('Y-m-d'));
                $t = strtotime($tglLunas);
                $o['biaya_acuan']   = $biayaAcuan;
                $o['tanggal_lunas'] = $tglLunas;
                $o['tahun_lunas']   = $t ? (int) date('Y', $t) : null;
                $o['bulan_lunas']   = $t ? (int) date('n', $t) : null;
                $daftarLunas[] = $o;
            } else {
                $o['biaya_acuan']  = $biayaAcuan;
                $o['sisa_tagihan'] = max(0, $biayaAcuan - $terbayar);
                $o['persen_bayar'] = $biayaAcuan > 0 ? min(100, round(($terbayar / $biayaAcuan) * 100, 1)) : 0;
                $daftarBerjalan[] = $o;
            }
        }

        usort($daftarLunas, function ($a, $b) { return strtotime($b['tanggal_lunas'] ?? '') <=> strtotime($a['tanggal_lunas'] ?? ''); });
        usort($daftarBerjalan, function ($a, $b) { return strtotime($b['created_at'] ?? '') <=> strtotime($a['created_at'] ?? ''); });

        // ---- Tab 4: Histori Transaksi ----
        $sqlHistori = "SELECT p.*, o.nomor_order, o.nomor_permintaan, o.judul_kegiatan, o.tanggal_masuk AS tanggal_masuk_order, o.jenis_layanan_opti,
                              c.nmcustomer AS nama_perusahaan, c.pt_cv, u_ver.nama_user AS verifikator_nama
                       FROM opti_pembayaran p
                       JOIN order_layanan o ON p.order_id = o.id
                       JOIN tb_customer c ON o.id_customer = c.id_customer
                       LEFT JOIN tb_arsipuser u_ver ON p.verifikator_id = u_ver.id_user
                       ORDER BY p.tanggal_bayar DESC, p.id DESC";
        $daftarHistori = $this->safeQuery($sqlHistori);
        foreach ($daftarHistori as &$h) {
            $h['nama_perusahaan'] = \Customer::formatNamaPerusahaan($h['pt_cv'] ?? '', $h['nama_perusahaan'] ?? '');
            $t = strtotime($h['tanggal_bayar']);
            $h['tahun_bayar'] = $t ? (int) date('Y', $t) : null;
            $h['bulan_bayar'] = $t ? (int) date('n', $t) : null;
            // Tanggal pengesahan kosong = otomatis sama dengan tanggal bayar
            $h['tanggal_pengesahan_tampil'] = !empty($h['tanggal_pengesahan'])
                ? substr((string) $h['tanggal_pengesahan'], 0, 10)
                : substr((string) ($h['tanggal_bayar'] ?? ''), 0, 10);
        }
        unset($h);

        // ---- Tab 5: Order Selesai = status order sudah selesai DAN pembayaran sudah lunas ----
        // Order yang sudah diklaim selesai Ketua Tim tapi belum lunas belum dianggap selesai: tetap di Perlu Tindakan / Sedang Berjalan.
        $sqlSelesai = "SELECT o.id, o.nomor_permintaan, o.nomor_order, o.judul_kegiatan, o.estimasi_biaya, o.created_at, o.tanggal_masuk,
                              o.jenis_layanan_opti, o.status_keuangan,
                              c.nmcustomer AS nama_perusahaan, c.pt_cv,
                              sp.id AS sp_id, sp.surat_kesanggupan_bayar, sp.nominal_penawaran,
                              COALESCE((SELECT SUM(p.jumlah) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.status_verifikasi = 'terverifikasi'), 0) AS total_terbayar,
                              COALESCE((SELECT COUNT(p.id) FROM opti_pembayaran p WHERE p.order_id = o.id AND (p.is_kesanggupan_bayar = 0 OR p.is_kesanggupan_bayar IS NULL)), 0) AS jumlah_termin,
                              (SELECT MAX(p.tanggal_bayar) FROM opti_pembayaran p WHERE p.order_id = o.id AND p.status_verifikasi = 'terverifikasi') AS tanggal_bayar_terakhir
                       FROM order_layanan o
                       JOIN tb_customer c ON o.id_customer = c.id_customer
                       LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                           SELECT id FROM tb_surat_penawaran
                           WHERE order_id = o.id
                           ORDER BY (status_respon_klien = 'deal') DESC, (surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar != '') DESC, id DESC
                           LIMIT 1
                       )
                       WHERE o.status = 'selesai'
                         AND ((o.status_keuangan IS NOT NULL AND o.status_keuangan != '')
                              OR o.id IN (SELECT DISTINCT order_id FROM opti_pembayaran))
                       ORDER BY o.id DESC";
        $daftarSelesai = [];
        foreach ($this->safeQuery($sqlSelesai) as $o) {
            $o['nama_perusahaan'] = \Customer::formatNamaPerusahaan($o['pt_cv'] ?? '', $o['nama_perusahaan'] ?? '');
            $biayaAcuan = !empty($o['nominal_penawaran']) ? (float) $o['nominal_penawaran'] : (float) $o['estimasi_biaya'];
            $terbayar   = (float) $o['total_terbayar'];
            if (($biayaAcuan > 0 && $terbayar >= $biayaAcuan) || ($o['status_keuangan'] ?? '') === 'lunas') {
                $o['status_bayar'] = 'lunas';
            } elseif ($terbayar > 0 || (int) $o['jumlah_termin'] > 0) {
                $o['status_bayar'] = 'berjalan';
            } else {
                $o['status_bayar'] = 'belum';
            }
            $o['biaya_acuan']  = $biayaAcuan;
            $o['sisa_tagihan'] = $o['status_bayar'] === 'lunas' ? 0 : max(0, $biayaAcuan - $terbayar);
            $o['persen_bayar'] = $biayaAcuan > 0 ? min(100, round(($terbayar / $biayaAcuan) * 100, 1)) : 0;
            $t = !empty($o['tanggal_masuk']) ? strtotime($o['tanggal_masuk']) : (!empty($o['created_at']) ? strtotime($o['created_at']) : null);
            $o['tahun_masuk'] = $t ? (int) date('Y', $t) : null;
            $o['bulan_masuk'] = $t ? (int) date('n', $t) : null;
            if ($o['status_bayar'] === 'lunas') {
                $o['tanggal_lunas'] = !empty($o['tanggal_bayar_terakhir']) ? $o['tanggal_bayar_terakhir'] : (!empty($o['tanggal_masuk']) ? $o['tanggal_masuk'] : date('Y-m-d'));
                $daftarSelesai[] = $o;
            }
        }
        // Order yang sudah selesai dan lunas pindah ke tab Order Selesai, jadi tidak ditampilkan lagi di tab Lunas.
        $idSelesai = array_flip(array_map(function ($x) { return (int) $x['id']; }, $daftarSelesai));
        $daftarLunas = array_values(array_filter($daftarLunas, function ($x) use ($idSelesai) {
            return !isset($idSelesai[(int) $x['id']]);
        }));

        // [Ketua Tim] filter data sesuai divisinya jika diset (selulosa / lingkungan)
        if ($isKetuaTim && in_array($divisiKatim, ['selulosa', 'lingkungan'], true)) {
            $daftarBaru = array_values(array_filter($daftarBaru, function ($o) use ($divisiKatim) {
                return ($o['jenis_layanan_opti'] ?? '') === $divisiKatim;
            }));

            $daftarBerjalan = array_values(array_filter($daftarBerjalan, function ($o) use ($divisiKatim) {
                return ($o['jenis_layanan_opti'] ?? '') === $divisiKatim;
            }));

            $daftarLunas = array_values(array_filter($daftarLunas, function ($o) use ($divisiKatim) {
                return ($o['jenis_layanan_opti'] ?? '') === $divisiKatim;
            }));

            $daftarHistori = array_values(array_filter($daftarHistori, function ($h) use ($divisiKatim) {
                return ($h['jenis_layanan_opti'] ?? '') === $divisiKatim;
            }));

            $daftarSelesai = array_values(array_filter($daftarSelesai, function ($o) use ($divisiKatim) {
                return ($o['jenis_layanan_opti'] ?? '') === $divisiKatim;
            }));
        }

        // Info tambahan supaya tampilan baris sama dengan Daftar Order: saluran permohonan, berkas bukti permohonan, dan durasi hari kerja.
        // Diambil dari model order yang sama dengan Daftar Order; kalau gagal, daftar tetap tampil tanpa info tambahan.
        try {
            $idTampil = [];
            foreach ([$daftarBaru, $daftarBerjalan, $daftarLunas, $daftarSelesai] as $kelompok) {
                foreach ($kelompok as $x) { $idTampil[] = (int) $x['id']; }
            }
            foreach ($daftarHistori as $x) { $idTampil[] = (int) $x['order_id']; }
            $infoOrder = [];
            if ($idTampil) {
                $modelOrder = new \OrderLayanan($this->db);
                foreach ($modelOrder->allWithRelasi('', '', '', 'all', 'semua', 'all', array_values(array_unique($idTampil))) as $ro) {
                    $infoOrder[(int) $ro['id']] = [
                        'nomor_order'          => $ro['nomor_order'] ?? null,
                        'media_permohonan'     => $ro['media_permohonan'] ?? '',
                        'file_bukti_permohonan'=> $ro['file_bukti_permohonan'] ?? '',
                        'durasi_ditentukan'    => !empty($ro['durasi_ditentukan']),
                        'durasi_tampil'        => (string) ($ro['durasi_tampil'] ?? ''),
                        'durasi_badge_class'   => (string) ($ro['durasi_badge_class'] ?? ''),
                        'durasi_tooltip'       => (string) ($ro['durasi_tooltip'] ?? ''),
                    ];
                }
            }
            $gabungInfo = function (array $daftar, string $kunci = 'id') use ($infoOrder) {
                foreach ($daftar as &$x) {
                    $inf = $infoOrder[(int) ($x[$kunci] ?? 0)] ?? [];
                    if (empty($inf['nomor_order'])) { unset($inf['nomor_order']); }
                    $x = array_merge($x, $inf);
                }
                unset($x);
                return $daftar;
            };
            $daftarBaru     = $gabungInfo($daftarBaru);
            $daftarBerjalan = $gabungInfo($daftarBerjalan);
            $daftarLunas    = $gabungInfo($daftarLunas);
            $daftarSelesai  = $gabungInfo($daftarSelesai);
            $daftarHistori  = $gabungInfo($daftarHistori, 'order_id');
        } catch (\Throwable $e) {
            // abaikan: tampilan cukup memakai data dasar
        }

        $tahunSekarang = (int) date('Y');
        $daftarTahun = [];
        for ($i = 0; $i < 5; $i++) { $daftarTahun[] = $tahunSekarang - $i; }

        $f3->set('daftar_baru_json', json_encode($daftarBaru, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $f3->set('daftar_berjalan_json', json_encode($daftarBerjalan, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $f3->set('daftar_lunas_json', json_encode($daftarLunas, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $f3->set('daftar_histori_json', json_encode($daftarHistori, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $f3->set('daftar_selesai_json', json_encode($daftarSelesai, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $f3->set('daftar_tahun', $daftarTahun);
        $f3->set('bulan_sekarang', (int) date('n'));
        $f3->set('tahun_sekarang', $tahunSekarang);
        $this->render('keuangan/pembayaran/index.html', 'Rekapitulasi Keuangan & Pembayaran', 'pembayaran');
    }

    /**
     * GET /pembayaran/tambah
     * GET /pembayaran/tambah?order_id=X
     * @param \Base $f3
     * @return void
     */
    public function tambah($f3) {
        $this->requirePermission('pembayaran:create', '/pembayaran');
        $this->ensureSchema();
        $orderId = (int)($f3->get('GET.order_id') ?? 0);

        // Isian form yang tersimpan saat simpan() gagal (mis. file bukti kegedean) -- dipakai buat ngisi ulang form
        $old = ['order_id' => 0, 'termin_ke' => '', 'tanggal_bayar' => '', 'tanggal_pengesahan' => '', 'jumlah' => 0, 'keterangan' => ''];
        if (!empty($_SESSION['pembayaran_old']) && is_array($_SESSION['pembayaran_old'])) {
            if ($orderId > 0 && (int)($_SESSION['pembayaran_old']['order_id'] ?? 0) === $orderId) {
                $old = array_merge($old, $_SESSION['pembayaran_old']);
            }
            unset($_SESSION['pembayaran_old']);
        }
        $f3->set('old', $old);
        // Datang dari halaman detail order (?dari=order): sesudah simpan / batal, balik ke detail order, bukan ke daftar Pembayaran
        $f3->set('dari', ($f3->get('GET.dari') === 'order' && $orderId > 0) ? 'order' : '');
        $f3->set('dari_id', $orderId > 0 ? $orderId : 0);

        if ($orderId <= 0) {
            $f3->set('order', null);
            $this->render('keuangan/pembayaran/form.html', 'Catat Pembayaran', 'pembayaran');
            return;
        }

        $rows = $this->safeQuery(
            "SELECT o.id, o.nomor_permintaan, o.nomor_order, o.judul_kegiatan, o.estimasi_biaya, o.jenis_layanan_opti, o.disposisi_katim_at,
                    c.nmcustomer AS nama_perusahaan, c.pt_cv,
                    sp.id AS sp_id, sp.nominal_penawaran, sp.surat_kesanggupan_bayar,
                    COALESCE((SELECT SUM(jumlah) FROM opti_pembayaran WHERE order_id = o.id AND status_verifikasi = 'terverifikasi'), 0) AS terbayar,
                    COALESCE((SELECT COUNT(id) FROM opti_pembayaran WHERE order_id = o.id AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL)), 0) AS jumlah_termin_sebelumnya,
                    COALESCE((SELECT COUNT(id) FROM opti_pembayaran WHERE order_id = o.id), 0) AS jumlah_baris_total
             FROM order_layanan o
             JOIN tb_customer c ON o.id_customer = c.id_customer
             LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                 SELECT id FROM tb_surat_penawaran 
                 WHERE order_id = o.id 
                 ORDER BY (status_respon_klien = 'deal') DESC, (surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar != '') DESC, id DESC 
                 LIMIT 1
             )
             WHERE o.id = ?
             LIMIT 1",
            [$orderId]
        );

    if (empty($rows)) {
        $f3->set('order', null);
        $this->render('keuangan/pembayaran/form.html', 'Catat Pembayaran', 'pembayaran');
        return;
    }

    $order = $rows[0];
    $order['nama_perusahaan']   = \Customer::formatNamaPerusahaan($order['pt_cv'] ?? '', $order['nama_perusahaan'] ?? '');
    $biayaAcuan = !empty($order['nominal_penawaran']) ? (float)$order['nominal_penawaran'] : (float)$order['estimasi_biaya'];
    $order['biaya_acuan']       = $biayaAcuan;
    $order['sisa_tagihan']      = max(0, $biayaAcuan - (float)$order['terbayar']);
    $order['termin_berikutnya']    = (int)$order['jumlah_termin_sebelumnya'] + 1;
$order['sudah_ada_pembayaran'] = ((int)$order['jumlah_baris_total']) > 0;

    // Audit Tahap 6: Halaman pencatatan pembayaran dibuka/dibaca oleh Bagian Keuangan (First Time Only)
    $userId = (int)$this->getUserId();
    if ($userId > 0 && $orderId > 0) {
        $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['user']['nama'] ?? 'Bagian Keuangan');
        \StageAudit::recordDibaca($this->db, $orderId, 6, $userId, $userNama, 'Bagian Keuangan');
        try {
            $hasLogged = $this->db->exec(
                "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND aksi = 'melihat_tahap_6' LIMIT 1",
                [1 => $orderId, 2 => $userId]
            );
            if (empty($hasLogged)) {
                $this->logActivity($orderId, 'pembayaran', 'melihat_tahap_6', 'Melihat invoice & bukti pembayaran');
            }
        } catch (\Exception $e) {}
    }

    $f3->set('order', $order);

    $this->render('keuangan/pembayaran/form.html', 'Catat Pembayaran', 'pembayaran');
}

    /**
     * POST /pembayaran/simpan
     * @param \Base $f3
     * @return void
     */
    public function simpan($f3) {
        $this->requirePermission('pembayaran:create', '/pembayaran');
        $this->ensureSchema();
        if (!$this->isKeuangan() && !$this->isSuperadmin()) {
            $postTmp = $f3->get('POST');
            $oidTmp  = (int)($postTmp['order_id'] ?? 0);
            $backUrl = (($postTmp['dari'] ?? '') === 'order' && $oidTmp > 0) ? ('/order/' . $oidTmp) : '/pembayaran';
            $this->setFlashError('Akses ditolak: transaksi pembayaran hanya dapat dikelola oleh Tim Keuangan.');
            $f3->reroute($backUrl);
            return;
        }

        $post = $f3->get('POST');

        // File lebih besar dari post_max_size server: PHP membuang seluruh isi POST (order_id ikut hilang).
        // Balikkan user ke form order yang sama (diambil dari halaman asal) dengan pesan yang jelas, bukan "order tidak valid".
        if (empty($post) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $refQuery = [];
            parse_str((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_QUERY), $refQuery);
            $refOrderId = (int)($refQuery['order_id'] ?? 0);
            $refDari = (($refQuery['dari'] ?? '') === 'order') ? '&dari=order' : '';
            $this->setFlashError('Ukuran bukti bayar maksimal 5MB. File yang dipilih terlalu besar, silakan pilih file yang lebih kecil.');
            $f3->reroute($refOrderId > 0 ? '/pembayaran/tambah?order_id=' . $refOrderId . $refDari : '/pembayaran/tambah');
            return;
        }

$orderId       = (int)($post['order_id'] ?? 0);
$isKesanggupan = !empty($post['is_kesanggupan_bayar']); // [BARU] dari toggle Skip Pembayaran

// Balik ke mana sesudah simpan: detail order kalau form dibuka dari sana, selain itu daftar Pembayaran
$dariOrder = (($post['dari'] ?? '') === 'order' && $orderId > 0);
$kembali   = $dariOrder ? ('/order/' . $orderId) : '/pembayaran';
$qDari     = $dariOrder ? '&dari=order' : '';

if ($orderId <= 0) {
    $this->setFlashError('Order layanan tidak valid.');
    $f3->reroute('/pembayaran/tambah');
    return;
}

$_ordModelCheck = new OrderLayanan($this->db);
$_ordCheck = $_ordModelCheck->getDetail($orderId);
if (!$_ordCheck) {
    $this->setFlashError('Order layanan tidak ditemukan.');
    $f3->reroute($kembali);
    return;
}
$_statusOrdCheck = strtolower(trim((string)($_ordCheck['status'] ?? '')));
$_statusKeuCheck = strtolower(trim((string)($_ordCheck['status_keuangan'] ?? '')));
if (in_array($_statusOrdCheck, ['batal', 'ditolak'], true)) {
    $this->setFlashError('Akses Ditolak: Order berstatus batal/ditolak dan tidak dapat menerima pembayaran.');
    $f3->reroute($kembali);
    return;
}
if (!$this->isOrderDealOrSelesai($_ordCheck) || !in_array($_statusKeuCheck, ['menunggu_pembayaran', 'terbayar_sebagian', 'sebagian', 'lunas'], true)) {
    $this->setFlashError('Tahap 6 belum terbuka: Penawaran harus berstatus DEAL dan sudah didisposisikan ke Tim Keuangan terlebih dahulu.');
    $f3->reroute($kembali);
    return;
}
// Kunci hanya berdasarkan status pembayaran (lunas). Order yang statusnya sudah selesai tapi pembayarannya belum lunas (mis. Surat Kesanggupan Bayar) tetap bisa dicatat pembayarannya.
if ($_statusKeuCheck === 'lunas' && !$this->canEditSubmittedData(true, $orderId)) {
    $this->setFlashError('Pembayaran dikunci karena order sudah lunas. Hubungi Superadmin untuk membuka izin edit.');
    $f3->reroute($kembali);
    return;
}

// ===== JALUR SKIP (Surat Kesanggupan Bayar) =====
if ($isKesanggupan) {
    $keterangan = trim($post['keterangan'] ?? '');
    $isDisposisi = !empty($post['disposisi_langsung']) && $post['disposisi_langsung'] == '1';
    $statusVerif = $isDisposisi ? 'terverifikasi' : 'menunggu';

    try {
        $existingKb = $this->db->exec("SELECT id FROM opti_pembayaran WHERE order_id = ? AND is_kesanggupan_bayar = 1 ORDER BY id DESC LIMIT 1", [$orderId]);
        if (!empty($existingKb)) {
            $payId = (int)$existingKb[0]['id'];
            $this->db->exec(
                "UPDATE opti_pembayaran SET keterangan = ?, status_verifikasi = ?, verifikator_id = ?, tanggal_bayar = ? WHERE id = ?",
                [1 => ($keterangan ?: 'Dicatat via Surat Kesanggupan Bayar.'), 2 => $statusVerif, 3 => $this->getUserId() ?? null, 4 => date('Y-m-d'), 5 => $payId]
            );
        } else {
            $pembayaran = new OptiPembayaran($this->db);
            $pembayaran->order_id             = $orderId;
            $pembayaran->po_id                = null;
            $pembayaran->termin_ke            = 0;
            $pembayaran->tanggal_bayar        = date('Y-m-d');
            $pembayaran->jumlah               = 0;
            $pembayaran->metode_pembayaran    = null;
            $pembayaran->nomor_transaksi_ntpn = null;
            $pembayaran->keterangan           = $keterangan ?: 'Dicatat via Surat Kesanggupan Bayar.';
            $pembayaran->bukti_bayar          = null;
            $pembayaran->status_verifikasi    = $statusVerif;
            $pembayaran->is_kesanggupan_bayar = 1;
            $pembayaran->verifikator_id       = $this->getUserId() ?? null;
            $pembayaran->created_at           = date('Y-m-d H:i:s');
            $pembayaran->save();
        }

        $orderModel = new OrderLayanan($this->db);
        $orderModel->terbitkanNomorOrder($orderId);

        if ($isDisposisi) {
            $this->logActivity($orderId, 'pembayaran', 'verifikasi_pembayaran', "Pencatatan Surat Kesanggupan Bayar (Diverifikasi & Disposisi ke Ketua Tim)");
            $this->db->exec("UPDATE order_layanan SET status_keuangan = IF(status_keuangan = 'lunas', 'lunas', 'terbayar_sebagian') WHERE id = ?", [$orderId]);
            $this->disposisiKatimOtomatis($orderId);

            // Kabari Humas (Bu Yani) via Notifikasi & WA bahwa SKB sudah diverifikasi dan siap dibuatkan PKS
            try {
                if (class_exists('NotificationService')) {
                    $ordSkb = $orderModel->getDetail($orderId);
                    $ordLblSkb = !empty($ordSkb['nomor_order']) ? ('#' . $ordSkb['nomor_order']) : ('#' . ($ordSkb['nomor_permintaan'] ?? $orderId));
                    $ptSkb = !empty($ordSkb['nama_perusahaan']) ? $ordSkb['nama_perusahaan'] : '-';
                    $actorSkb = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Tim Keuangan');
                    \NotificationService::send($this->db, [
                        'order_id'        => $orderId,
                        'target_role'     => 'humas',
                        'target_layanan'  => 'semua',
                        'judul'           => 'Surat Kesanggupan Bayar Diverifikasi — PKS Siap Dibuat',
                        'pesan'           => "Surat Kesanggupan Bayar untuk order {$ordLblSkb} ({$ptSkb}) telah diverifikasi oleh {$actorSkb}. Dokumen Kontrak PKS siap disusun.",
                        'tipe'            => 'primary',
                        'icon'            => 'bi-file-earmark-check-fill',
                        'link_url'        => "/order/{$orderId}#pane-stage-10",
                        'created_by'      => $this->getUserId() ?? null,
                        'created_by_name' => $actorSkb
                    ]);
                }
            } catch (\Throwable $eSkbHumas) {}

            // Kirim konfirmasi penerimaan Surat Kesanggupan Bayar ke WhatsApp pelanggan
            try {
                if (class_exists('WhatsAppService')) {
                    \WhatsAppService::sendPembayaranToClient($this->db, (int)$orderId, 0.0, 'kesanggupan', 0, date('Y-m-d'));
                }
            } catch (\Throwable $eSkbWaClient) {}

            // Order dicatat sebagai Kesanggupan Bayar & diteruskan ke Ketua Tim (tanpa spam notif ke Tim Mitra).
            \NotificationService::kabariHumasPembayaran($this->db, $orderId, 0, 0.0, null, true, $this->getUserId(), $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Bagian Keuangan'));   // Humas tetap diberi tahu
            $this->setFlashSuccess('Order dicatat sebagai Kesanggupan Bayar & diteruskan ke Ketua Tim. Order masuk ke tab "Sedang Berjalan".');
        } else {
            $this->logActivity($orderId, 'pembayaran', 'simpan_draf_kesanggupan', "Simpan Draf Surat Kesanggupan Bayar");
            $this->setFlashSuccess('Draf Surat Kesanggupan Bayar berhasil disimpan. Pembayaran belum didisposisikan ke Ketua Tim (order tetap di Tahap Pembayaran).');
        }

        $f3->reroute($kembali);
    } catch (\Exception $e) {
        $this->setFlashError('Gagal mencatat: ' . $e->getMessage());
        $f3->reroute('/pembayaran/tambah?order_id=' . $orderId . $qDari);
    }
    return;
}

// ===== JALUR NORMAL (pembayaran beneran) =====
$terminKe     = (int)($post['termin_ke'] ?? 1);
$tanggalBayar = $post['tanggal_bayar'] ?? date('Y-m-d');
$tglSahRaw    = trim((string)($post['tanggal_pengesahan'] ?? ''));
$tanggalPengesahan = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglSahRaw) ? $tglSahRaw : '';   // opsional
// Dikosongkan = tetap kosong: ditandai "belum diisi" dan tampil ikut tanggal bayar (diisi lewat Edit Pembayaran)
$tanggalPengesahanSimpan = $tanggalPengesahan;
$jumlah       = (float)($post['jumlah'] ?? 0);
$metode       = trim($post['metode_pembayaran'] ?? 'transfer_bank');
$noTransaksi  = trim($post['nomor_transaksi_ntpn'] ?? '');
$keterangan   = trim($post['keterangan'] ?? '');

// Simpan isian dulu: kalau ada validasi di bawah yang gagal (nominal, file kegedean, dll),
// form dibuka lagi dengan isian yang sama, nggak kosong lagi.
$_SESSION['pembayaran_old'] = [
    'order_id'      => $orderId,
    'termin_ke'     => $terminKe,
    'tanggal_bayar' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$tanggalBayar) ? $tanggalBayar : '',
    'jumlah'        => (int)round($jumlah),
    'keterangan'    => $keterangan,
    'tanggal_pengesahan' => $tanggalPengesahan,
];

if ($jumlah <= 0) {
    $this->setFlashError('Masukkan nominal pembayaran valid.');
    $f3->reroute('/pembayaran/tambah?order_id=' . $orderId . $qDari);
    return;
}

        // [BARU] cek nominal terhadap sisa tagihan order SEBELUM pembayaran ini disimpan,
        // supaya kalau kelewat (misal salah pilih order / salah ketik nominal) tetap
        // kesimpan (fleksibel buat kasus wajar) tapi user diberi tahu jelas di pesan sukses,
        // bukan cuma diam-diam bikin order jadi "lunas" lalu hilang dari daftar rekap.
        $sisaSebelumBayar = $this->getSisaTagihan($orderId);

// [DIUBAH] overpayment sekarang diblok sebelum kesimpen, bukan warning setelahnya
if ($sisaSebelumBayar !== null && $jumlah > $sisaSebelumBayar) {
    $selisih = $jumlah - $sisaSebelumBayar;
    $this->setFlashError(
        'Nominal yang dimasukkan (Rp ' . number_format($jumlah, 0, ',', '.') . ') melebihi sisa tagihan order ini sebesar '
        . 'Rp ' . number_format($sisaSebelumBayar, 0, ',', '.') . ' (selisih Rp ' . number_format($selisih, 0, ',', '.') . '). '
        . 'Mohon periksa kembali nominal yang dimasukkan, kemungkinan terdapat kesalahan penulisan angka.'
    );
    $f3->reroute('/pembayaran/tambah?order_id=' . $orderId . $qDari);
    return;
}

        try {
            $buktiBayarFile = $this->validateAndStoreBuktiBayar($f3->get('FILES.bukti_bayar'));
        } catch (\Exception $e) {
            $this->setFlashError($e->getMessage());
            $f3->reroute('/pembayaran/tambah?order_id=' . $orderId . $qDari);
            return;
        }

        try {
            $pembayaran = new OptiPembayaran($this->db);
            $pembayaran->order_id             = $orderId;
            $pembayaran->po_id                = null;
            $pembayaran->termin_ke            = $terminKe;
            $pembayaran->tanggal_bayar        = $tanggalBayar;
            $pembayaran->jumlah               = $jumlah;
            $pembayaran->metode_pembayaran    = $metode ?: 'transfer_bank';
            $pembayaran->nomor_transaksi_ntpn = $noTransaksi ?: null;
            $pembayaran->keterangan           = $keterangan ?: null;
            $pembayaran->bukti_bayar          = $buktiBayarFile;
            $pembayaran->status_verifikasi    = 'terverifikasi';
            $pembayaran->verifikator_id       = $this->getUserId() ?? null;
            $pembayaran->created_at           = date('Y-m-d H:i:s');
            $pembayaran->save();
            if ($tanggalPengesahanSimpan !== '') {
                $idBaru = (int)$this->db->exec("SELECT LAST_INSERT_ID() AS id")[0]['id'];
                $this->db->exec("UPDATE opti_pembayaran SET tanggal_pengesahan = ? WHERE id = ?", array(1 => $tanggalPengesahanSimpan, 2 => $idBaru));
            }
            unset($_SESSION['pembayaran_old']);   // tersimpan -- isian lama gak perlu dipakai lagi

            // [PENTING] ini yang nge-update order_layanan.status_keuangan otomatis
            $statusBaru = $this->recalcStatusKeuangan($orderId);

            $this->logActivity($orderId, 'pembayaran', 'verifikasi_pembayaran', "Verifikasi pembayaran Termin #{$terminKe} Rp " . number_format($jumlah, 0, ',', '.') . " (" . strtoupper(str_replace('_', ' ', $metode)) . ") - " . ucfirst((string)$statusBaru));

            // Humas selalu diberi tahu tiap pembayaran dicatat (termin berapa pun, termasuk lunas)
            \NotificationService::kabariHumasPembayaran($this->db, $orderId, (int)$terminKe, (float)$jumlah, ($statusBaru === 'lunas'), false, $this->getUserId(), $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Bagian Keuangan'));

            // Cek apakah order memiliki Surat Kesanggupan Bayar (SKB)
            $skbSpRows = $this->safeQuery("SELECT COUNT(*) AS c FROM tb_surat_penawaran WHERE order_id = ? AND surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar <> ''", [$orderId]);
            $punyaFileSkb = !empty($skbSpRows) && (int)($skbSpRows[0]['c'] ?? 0) > 0;
            $bolehLanjutKatim = ($statusBaru === 'lunas') || ($punyaFileSkb && $jumlah > 0);

            // Kirim notifikasi ke Ketua Tim OPTI (jika lunas / Termin+SKB) dan info ke Ketua Tim Mitra
            try {
                $rowsO = $this->safeQuery("SELECT o.nomor_order, o.nomor_permintaan, o.jenis_layanan_opti, c.nmcustomer AS nama_perusahaan FROM order_layanan o JOIN tb_customer c ON o.id_customer = c.id_customer WHERE o.id = ?", [$orderId]);
                $oInfo = !empty($rowsO) ? $rowsO[0] : [];
                $layananOpti = $oInfo['jenis_layanan_opti'] ?? 'semua';
                $nomorOrderStr = \NotificationService::formatOrderLabel($oInfo, $orderId);
                $namaPt = !empty($oInfo['nama_perusahaan']) ? $oInfo['nama_perusahaan'] : 'Klien';
                $actorPaySimp = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Bagian Keuangan');

                if ($bolehLanjutKatim) {
                    \NotificationService::send($this->db, [
                        'order_id'        => $orderId,
                        'target_role'     => 'ketua_tim',
                        'target_layanan'  => $layananOpti,
                        'judul'           => ($statusBaru === 'lunas') ? 'Pembayaran Lunas' : 'Pembayaran Termin & SKB Dikonfirmasi',
                        'pesan'           => ($statusBaru === 'lunas')
                            ? "Order {$nomorOrderStr} ({$namaPt}) sudah lunas. Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8)."
                            : "Pembayaran Termin #{$terminKe} & SKB order {$nomorOrderStr} ({$namaPt}) dikonfirmasi. Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8).",
                        'tipe'            => 'success',
                        'icon'            => 'bi-cash-coin',
                        'link_url'        => "/order/{$orderId}",
                        'created_by'      => $this->getUserId() ?? null,
                        'created_by_name' => $actorPaySimp
                    ]);
                }

                // Kabari Ketua Tim Mitra untuk setiap pencatatan pembayaran (lunas / termin+SKB / termin sebagian)
                \NotificationService::send($this->db, [
                    'order_id'        => $orderId,
                    'target_role'     => 'ketua_tim_mitra',
                    'target_layanan'  => 'semua',
                    'judul'           => ($statusBaru === 'lunas') ? 'Pembayaran Order Lunas' : "Pembayaran Termin #{$terminKe} Tercatat",
                    'pesan'           => ($statusBaru === 'lunas')
                        ? "Pembayaran order {$nomorOrderStr} ({$namaPt}) telah dinyatakan LUNAS oleh Bagian Keuangan."
                        : "Pembayaran Termin #{$terminKe} sebesar Rp " . number_format($jumlah, 0, ',', '.') . " untuk order {$nomorOrderStr} ({$namaPt}) telah dicatat.",
                    'tipe'            => ($statusBaru === 'lunas') ? 'success' : 'info',
                    'icon'            => 'bi-cash-coin',
                    'link_url'        => "/order/{$orderId}#pane-stage-6",
                    'created_by'      => $this->getUserId() ?? null,
                    'created_by_name' => $actorPaySimp
                ]);

                // Kabari Humas (Bu Yani) via Notifikasi & WhatsApp
                $tglPayAcuan = $tanggalPengesahanSimpan !== '' ? $tanggalPengesahanSimpan : $tanggalBayar;
                $tglPayFmt = ($tglPayAcuan && strtotime($tglPayAcuan)) ? date('d/m/Y', strtotime($tglPayAcuan)) : date('d/m/Y');
                \NotificationService::send($this->db, [
                    'order_id'        => $orderId,
                    'target_role'     => 'humas',
                    'target_layanan'  => 'semua',
                    'judul'           => ($statusBaru === 'lunas') ? 'Pembayaran Order Lunas' : "Pembayaran Termin #{$terminKe} Tercatat",
                    'pesan'           => ($statusBaru === 'lunas')
                        ? "Pembayaran order {$nomorOrderStr} ({$namaPt}) telah dinyatakan LUNAS pada tanggal {$tglPayFmt}."
                        : "Pembayaran Termin #{$terminKe} sebesar Rp " . number_format($jumlah, 0, ',', '.') . " untuk order {$nomorOrderStr} ({$namaPt}) tercatat pada tanggal {$tglPayFmt}.",
                    'tipe'            => ($statusBaru === 'lunas') ? 'success' : 'info',
                    'icon'            => 'bi-cash-coin',
                    'link_url'        => "/order/{$orderId}#pane-stage-6",
                    'created_by'      => $this->getUserId() ?? null,
                    'created_by_name' => $actorPaySimp
                ]);

                // Kirim konfirmasi penerimaan pembayaran ke WhatsApp pelanggan
                if (class_exists('WhatsAppService')) {
                    \WhatsAppService::sendPembayaranToClient($this->db, (int)$orderId, (float)$jumlah, (string)$statusBaru, (int)$terminKe, $tglPayAcuan);
                }
            } catch (\Exception $eNotif) {}

if ($bolehLanjutKatim) {
    // Otomatis diteruskan ke Ketua Tim saat lunas atau termin + SKB (tanpa notif ganda karena notif sudah dikirim di atas)
    $this->disposisiKatimOtomatis($orderId, false);
    $pesanSukses = ($statusBaru === 'lunas')
        ? 'Pembayaran tercatat. Order dinyatakan LUNAS & diteruskan ke Ketua Tim.'
        : 'Pembayaran termin & Surat Kesanggupan Bayar tercatat. Order diteruskan ke Ketua Tim.';
} else {
    $pesanSukses = 'Pembayaran termin tercatat.';
}

$this->setFlashSuccess($pesanSukses);

            $f3->reroute($kembali);
        } catch (\Exception $e) {
            $this->setFlashError('Gagal mencatat pembayaran: ' . $e->getMessage());
            $f3->reroute('/pembayaran/tambah' . ($orderId > 0 ? '?order_id=' . $orderId . $qDari : ''));
        }
    }

    /**
     * POST /pembayaran/@id/hapus
     * @param \Base $f3
     * @param array $params
     * @return void
     */
    public function hapus($f3, $params) {
        $this->requirePermission('pembayaran:edit', '/pembayaran');
        if (!$this->isKeuangan() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses ditolak: transaksi pembayaran hanya dapat dihapus oleh Tim Keuangan.');
            $f3->reroute('/pembayaran');
            return;
        }

        $id = (int)($params['id'] ?? 0);
        $pembayaran = new OptiPembayaran($this->db);
        $pembayaran->load(['id = ?', $id]);

        if (!$pembayaran->dry()) {
            $orderId = (int)$pembayaran->order_id;
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail($orderId);
            $statusOrder = strtolower(trim((string)($order['status'] ?? '')));
            $statusKeuangan = strtolower(trim((string)($order['status_keuangan'] ?? '')));
            if (($statusOrder === 'selesai' || $statusKeuangan === 'lunas' || $orderModel->isTahapSpmReached($orderId)) && !$this->canEditSubmittedData(true, $orderId)) {
                $this->setFlashError('Transaksi pembayaran dikunci karena order sudah lunas, memasuki tahap SPM, atau selesai. Hubungi Superadmin untuk membuka izin edit.');
                $f3->reroute('/pembayaran');
                return;
            }
            $pembayaran->erase();
            $statusSesudah = $this->recalcStatusKeuangan($orderId);
            if ($statusSesudah === 'menunggu_pembayaran') {
                $this->db->exec("UPDATE order_layanan SET disposisi_katim_at = NULL, disposisi_katim_oleh = NULL WHERE id = ?", [1 => $orderId]);
            }
            $this->logActivity($orderId, 'pembayaran', 'hapus_pembayaran', "Menghapus transaksi pembayaran ID #{$id}");
            $this->setFlashSuccess('Transaksi pembayaran berhasil dihapus.');
        } else {
            $this->setFlashError('Transaksi tidak ditemukan.');
        }

        $f3->reroute('/pembayaran');
    }

    /**
     * GET /pembayaran/bukti/@id
     * @param \Base $f3
     * @param array $params
     * @return void
     */
    public function unduhBukti($f3, $params) {
        $this->requireAuth();

        $row = $this->safeQuery('SELECT bukti_bayar FROM opti_pembayaran WHERE id = ?', [(int)$params['id']]);
        if (empty($row) || empty($row[0]['bukti_bayar'])) { $f3->error(404); return; }

        $rawPath = $row[0]['bukti_bayar'];
        $appRoot = str_replace('\\', '/', dirname(__DIR__, 2));
        $root = rtrim(str_replace('\\', '/', $this->f3->get('ROOT') ?: $appRoot), '/\\');

        $candidates = [
            $appRoot . '/' . ltrim($rawPath, '/\\'),
            $appRoot . '/storage/pembayaran/' . basename($rawPath),
            $appRoot . '/uploads/bukti_bayar/' . basename($rawPath),
            $root . '/' . ltrim($rawPath, '/\\'),
            $root . '/storage/pembayaran/' . basename($rawPath),
            $root . '/uploads/bukti_bayar/' . basename($rawPath),
            $rawPath,
        ];

        $path = null;
        foreach ($candidates as $candidate) {
            if (!empty($candidate) && is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }

        if (!$path) {
            $f3->error(404);
            return;
        }

        $fileName = basename($path);
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $mimeMap = [
            'pdf'  => 'application/pdf',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp'
        ];

        header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
        header('Content-Disposition: inline; filename="' . $fileName . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    /**
     * Hitung ulang status_keuangan order berdasarkan total pembayaran
     * (status_verifikasi='terverifikasi') vs nilai acuan (nominal_penawaran
     * yang deal, fallback estimasi_biaya).
     * @param int $orderId
     * @return string|null
     */
    protected function recalcStatusKeuangan($orderId) {
        $totalRows = $this->safeQuery(
            "SELECT COALESCE(SUM(jumlah), 0) AS total,
                    SUM(CASE WHEN is_kesanggupan_bayar = 1 AND status_verifikasi = 'terverifikasi' THEN 1 ELSE 0 END) AS jml_skb
             FROM opti_pembayaran
             WHERE order_id = ? AND status_verifikasi = 'terverifikasi'",
            [$orderId]
        );
        $totalBayar = (float)($totalRows[0]['total'] ?? 0);
        $punyaSkb   = ((int)($totalRows[0]['jml_skb'] ?? 0) > 0);

        $acuanRows = $this->safeQuery(
            "SELECT o.estimasi_biaya, sp.nominal_penawaran
             FROM order_layanan o
             LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                 SELECT id FROM tb_surat_penawaran 
                 WHERE order_id = o.id 
                 ORDER BY (status_respon_klien = 'deal') DESC, id DESC 
                 LIMIT 1
             )
             WHERE o.id = ? LIMIT 1",
            [$orderId]
        );
        if (empty($acuanRows)) return null;

        $biayaAcuan = !empty($acuanRows[0]['nominal_penawaran'])
            ? (float)$acuanRows[0]['nominal_penawaran']
            : (float)$acuanRows[0]['estimasi_biaya'];

        if ($biayaAcuan > 0) {
            if ($totalBayar >= $biayaAcuan) {
                $statusBaru = 'lunas';
            } elseif ($totalBayar > 0 || $punyaSkb) {
                $statusBaru = 'terbayar_sebagian';
            } else {
                $statusBaru = 'menunggu_pembayaran';
            }
        } else {
            $statusBaru = ($totalBayar > 0) ? 'lunas' : ($punyaSkb ? 'terbayar_sebagian' : 'menunggu_pembayaran');
        }

        $order = new OrderLayanan($this->db);
        $order->load(['id = ?', $orderId]);
        if (!$order->dry()) {
            $order->status_keuangan = $statusBaru;
            if (empty($order->nomor_order)) {
                $order->nomor_order = $order->generateNomorOrder();
            }
            $order->save();
        }

        return $statusBaru;
    }

    /**
     * [BARU] Hitung sisa tagihan sebuah order SAAT INI (sebelum pembayaran baru
     * yang sedang diproses ikut dihitung), pakai acuan yang sama persis dengan
     * recalcStatusKeuangan()/index() -- nominal_penawaran yang deal, fallback
     * estimasi_biaya. Dipakai buat deteksi input nominal yang kebablasan.
     * @param int $orderId
     * @return float
     */
    protected function getSisaTagihan($orderId) {
        $rows = $this->safeQuery(
            "SELECT o.estimasi_biaya, sp.nominal_penawaran,
                    COALESCE((SELECT SUM(jumlah) FROM opti_pembayaran WHERE order_id = o.id AND status_verifikasi = 'terverifikasi'), 0) AS total_terbayar
             FROM order_layanan o
             LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                 SELECT id FROM tb_surat_penawaran 
                 WHERE order_id = o.id 
                 ORDER BY (status_respon_klien = 'deal') DESC, id DESC 
                 LIMIT 1
             )
             WHERE o.id = ? LIMIT 1",
            [$orderId]
        );
        if (empty($rows)) return null;

        $biayaAcuan = !empty($rows[0]['nominal_penawaran'])
            ? (float)$rows[0]['nominal_penawaran']
            : (float)$rows[0]['estimasi_biaya'];
        $totalTerbayar = (float)$rows[0]['total_terbayar'];

        return max(0, $biayaAcuan - $totalTerbayar);
    }

    /**
     * @param array|null $file
     * @return string|null
     */
    protected function validateAndStoreBuktiBayar($file) {
        if (!$file || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            throw new \Exception('Bukti pembayaran atau invoice wajib diunggah.');
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new \Exception('Ukuran bukti bayar maksimal 5MB. File yang dipilih terlalu besar, silakan pilih file yang lebih kecil.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new \Exception('Terjadi kesalahan saat mengunggah bukti bayar.');
        }
        if ($file['size'] <= 0 || $file['size'] > $this->maxSize) {
            throw new \Exception('Ukuran bukti bayar maksimal 5MB. File yang dipilih terlalu besar, silakan pilih file yang lebih kecil.');
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowedExt, true)) {
            throw new \Exception('Bukti bayar harus berformat PDF, JPG, atau PNG.');
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            throw new \Exception('Upload bukti bayar tidak valid.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, $this->allowedMime, true)) {
            throw new \Exception('Isi file bukti bayar tidak sesuai format PDF/JPG/PNG yang diizinkan.');
        }

        $destDir = dirname(__DIR__, 2) . '/storage/pembayaran/';
        if (!is_dir($destDir)) mkdir($destDir, 0755, true);

        $safeName = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $destDir . $safeName)) {
            throw new \Exception('Gagal menyimpan file bukti bayar ke server.');
        }

        return $safeName;
    }

    protected function isMaskClientNameEnabled() {
        try {
            if (class_exists('OptiFieldConfig')) {
                $fieldConfigModel = new OptiFieldConfig($this->db);
                return $fieldConfigModel->isMaskClientNameEnabled();
            }
        } catch (\Exception $e) {
            // diamkan, default ke false
        }
        return false;
    }

    /**
     * @param string $sql
     * @param array $params
     * @return array
     */
    protected function safeQuery($sql, $params = []) {
        try {
            return $this->db->exec($sql, $params);
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * [BARU] Order dengan Surat Kesanggupan Bayar (SKB): dicatat otomatis saat order didisposisikan ke Keuangan,
     * sehingga langsung masuk tab "Sedang Berjalan" (bukan "Perlu Tindakan") dan Keuangan tidak perlu klik Catat Bayar.
     * Hasilnya sama seperti Keuangan mencatat SKB dengan "Disposisi langsung" (diteruskan ke Ketua Tim, Humas dan klien diberi tahu).
     * Return true bila dicatat otomatis; false bila tidak ada file SKB / order sudah punya transaksi pembayaran / gagal,
     * dan pemanggil memakai alur biasa (masuk Perlu Tindakan).
     */
    public function catatKesanggupanOtomatis(int $orderId): bool {
        if ($orderId <= 0) return false;
        try {
            $this->ensureSchema();

            // SKB dibaca dari surat penawaran yang sama dengan yang ditampilkan di daftar Pembayaran
            $skb = $this->safeQuery(
                "SELECT sp.surat_kesanggupan_bayar FROM tb_surat_penawaran sp
                 WHERE sp.id = (
                     SELECT id FROM tb_surat_penawaran
                     WHERE order_id = ?
                     ORDER BY (status_respon_klien = 'deal') DESC, (surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar != '') DESC, id DESC
                     LIMIT 1
                 )",
                [1 => $orderId]
            );
            if (empty($skb) || trim((string)($skb[0]['surat_kesanggupan_bayar'] ?? '')) === '') return false;

            // Sudah ada transaksi (mis. dicatat Keuangan lebih dulu): jangan dobel
            $ada = $this->safeQuery("SELECT COUNT(*) AS c FROM opti_pembayaran WHERE order_id = ?", [1 => $orderId]);
            if (!empty($ada) && (int)($ada[0]['c'] ?? 0) > 0) return false;

            $pembayaran = new OptiPembayaran($this->db);
            $pembayaran->order_id             = $orderId;
            $pembayaran->po_id                = null;
            $pembayaran->termin_ke            = 0;
            $pembayaran->tanggal_bayar        = date('Y-m-d');
            $pembayaran->jumlah               = 0;
            $pembayaran->metode_pembayaran    = null;
            $pembayaran->nomor_transaksi_ntpn = null;
            $pembayaran->keterangan           = 'Dicatat otomatis saat disposisi ke Keuangan (Surat Kesanggupan Bayar sudah terlampir).';
            $pembayaran->bukti_bayar          = null;
            $pembayaran->status_verifikasi    = 'terverifikasi';
            $pembayaran->is_kesanggupan_bayar = 1;
            $pembayaran->verifikator_id       = null;
            $pembayaran->created_at           = date('Y-m-d H:i:s');
            $pembayaran->save();
        } catch (\Throwable $e) {
            return false;
        }

        // Baris SKB sudah tersimpan: order pasti masuk Sedang Berjalan, langkah di bawah bersifat pelengkap
        try {
            $this->db->exec("UPDATE order_layanan SET status_keuangan = IF(status_keuangan = 'lunas', 'lunas', 'terbayar_sebagian') WHERE id = ?", [1 => $orderId]);
            $this->logActivity($orderId, 'pembayaran', 'catat_kesanggupan_otomatis', "Surat Kesanggupan Bayar dicatat otomatis saat disposisi ke Keuangan (langsung Sedang Berjalan)");
            $this->disposisiKatimOtomatis($orderId);
        } catch (\Throwable $e) {}

        try {
            \NotificationService::kabariHumasPembayaran($this->db, $orderId, 0, 0.0, null, true, $this->getUserId(), 'Sistem');
        } catch (\Throwable $e) {}

        try {
            if (class_exists('WhatsAppService')) {
                \WhatsAppService::sendPembayaranToClient($this->db, (int)$orderId, 0.0, 'kesanggupan', 0, date('Y-m-d'));
            }
        } catch (\Throwable $e) {}

        return true;
    }

    /** Disposisi ke Ketua Tim otomatis, hanya kalau belum pernah didisposisikan sebelumnya. */
    protected function disposisiKatimOtomatis(int $orderId, bool $sendNotif = true): void {
        $rowD = $this->safeQuery('SELECT disposisi_katim_at FROM order_layanan WHERE id = ? LIMIT 1', [$orderId]);
        if (!empty($rowD) && empty($rowD[0]['disposisi_katim_at'])) {
            $this->lakukanDisposisiKatim($orderId, $this->getUserId(), $sendNotif);
        }
    }

    protected function lakukanDisposisiKatim(int $orderId, ?int $userId, bool $sendNotif = true): void {
        $rows = $this->safeQuery(
            "SELECT o.nomor_order, o.jenis_layanan_opti, c.nmcustomer AS nama_perusahaan
             FROM order_layanan o
             JOIN tb_customer c ON o.id_customer = c.id_customer
             WHERE o.id = ?",
            [$orderId]
        );
        if (empty($rows)) return;
        $order = $rows[0];
    
        $this->db->exec(
            "UPDATE order_layanan SET disposisi_katim_at = NOW(), disposisi_katim_oleh = ? WHERE id = ?",
            [1 => $userId, 2 => $orderId]
        );

        $this->logActivity($orderId, 'pembayaran', 'disposisi_katim', "Disposisi pembayaran ke Ka. Tim OPTI");

        if ($sendNotif) {
            try {
                $ordLblDispK = \NotificationService::formatOrderLabel($order, $orderId);
                $ptDispK = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                $actorDispK = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Bagian Keuangan');

                \NotificationService::send($this->db, [
                    'order_id'        => $orderId,
                    'target_role'     => 'ketua_tim',
                    'target_layanan'  => $order['jenis_layanan_opti'] ?? 'semua',
                    'judul'           => 'Order Siap Tahap SPM / PO',
                    'pesan'           => "Pembayaran {$ordLblDispK} ({$ptDispK}) didisposisikan ke Anda. Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8).",
                    'tipe'            => 'success',
                    'icon'            => 'bi-cash-coin',
                    'link_url'        => "/order/{$orderId}",
                    'created_by'      => $userId,
                    'created_by_name' => $actorDispK,
                ]);
            } catch (\Exception $eNotif) {}
        }

        // Hanya kirim notif tambahan "siap ditunjuk pelaksana" jika pemanggil memang meminta notifikasi ($sendNotif = true)
        if ($sendNotif && class_exists('KetuaTimController')) {
            \KetuaTimController::notifikasiJikaSiapPenunjukan($this->db, $orderId, $userId);
        }
    }
    /**
     * Muat satu transaksi pembayaran (bukan Surat Kesanggupan Bayar) beserta order-nya, untuk halaman edit.
     * @param int $id
     * @return array|null ['bayar' => baris, 'order' => order + angka tagihan, 'kunci' => bool (lunas: hanya tanggal pengesahan yang bisa diubah), 'final' => 'lunas' atau kosong, 'lunas' => bool, 'termin_lain' => int[]]
     */
    protected function muatPembayaranEdit(int $id): ?array {
        $rows = $this->safeQuery("SELECT * FROM opti_pembayaran WHERE id = ? LIMIT 1", [$id]);
        if (empty($rows) || !empty($rows[0]['is_kesanggupan_bayar'])) {
            return null;
        }
        $bayar = $rows[0];
        $orderId = (int)$bayar['order_id'];

        $rowsO = $this->safeQuery(
            "SELECT o.id, o.nomor_permintaan, o.nomor_order, o.judul_kegiatan, o.estimasi_biaya, o.jenis_layanan_opti, o.status, o.status_keuangan,
                    c.nmcustomer AS nama_perusahaan, c.pt_cv, sp.nominal_penawaran,
                    COALESCE((SELECT SUM(jumlah) FROM opti_pembayaran WHERE order_id = o.id AND status_verifikasi = 'terverifikasi'), 0) AS terbayar
             FROM order_layanan o
             JOIN tb_customer c ON o.id_customer = c.id_customer
             LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                 SELECT id FROM tb_surat_penawaran
                 WHERE order_id = o.id
                 ORDER BY (status_respon_klien = 'deal') DESC, id DESC
                 LIMIT 1
             )
             WHERE o.id = ?
             LIMIT 1",
            [$orderId]
        );
        if (empty($rowsO)) {
            return null;
        }
        $order = $rowsO[0];
        $order['nama_perusahaan'] = \Customer::formatNamaPerusahaan($order['pt_cv'] ?? '', $order['nama_perusahaan'] ?? '');
        $acuan = !empty($order['nominal_penawaran']) ? (float)$order['nominal_penawaran'] : (float)$order['estimasi_biaya'];
        $order['biaya_acuan']  = $acuan;
        $order['sisa_tagihan'] = max(0, $acuan - (float)$order['terbayar']);

        // Kunci HANYA berdasarkan status pembayaran: kalau sudah lunas, cuma tanggal pengesahan yang bisa diubah (Superadmin / yang diberi izin tetap bisa, dengan konfirmasi).
        // Status order (selesai, SPM, PO, sampel, dll) tidak ikut dihitung; selama pembayaran belum lunas, semua kolom bisa diubah.
        $statusOrder = strtolower(trim((string)($order['status'] ?? '')));
        $statusKeu   = strtolower(trim((string)($order['status_keuangan'] ?? '')));
        $final = '';
        if ($statusKeu === 'lunas') { $final = 'lunas'; }

        $kunci = ($final !== '') && !$this->canEditSubmittedData(true, $orderId);

        // Termin lain di order yang sama (untuk peringatan termin ganda)
        $terminLain = [];
        $rowsT = $this->safeQuery(
            "SELECT termin_ke FROM opti_pembayaran WHERE order_id = ? AND id <> ? AND (is_kesanggupan_bayar IS NULL OR is_kesanggupan_bayar = 0)",
            [$orderId, $id]
        );
        foreach ((array)$rowsT as $rt) { $terminLain[] = (int)$rt['termin_ke']; }

        return ['bayar' => $bayar, 'order' => $order, 'kunci' => $kunci, 'final' => $final, 'lunas' => ($statusKeu === 'lunas'), 'termin_lain' => $terminLain];
    }

    /** Tab asal di halaman Pembayaran (supaya setelah simpan kembali ke tab yang sama). */
    protected function tabKembali($nilai): string {
        $nilai = (string)$nilai;
        return in_array($nilai, ['berjalan', 'lunas', 'histori', 'selesai'], true) ? $nilai : '';
    }

    /** Tanggal format YYYY-MM-DD yang masuk akal. */
    protected function tanggalValid($s): bool {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$s, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 2000 && (int)$m[1] <= 2100;
    }

    /**
     * GET /pembayaran/@id/edit
     * Halaman edit satu termin pembayaran, tampilannya sama dengan form "Catat Pembayaran".
     * @param \Base $f3
     * @param array $params
     * @return void
     */
    public function edit($f3, $params) {
        $this->requirePermission('pembayaran:edit', '/pembayaran');
        $this->ensureSchema();
        $id  = (int)($params['id'] ?? 0);
        $tab = $this->tabKembali($f3->get('GET.tab'));

        $data = $this->muatPembayaranEdit($id);
        if (!$data) {
            $this->setFlashError('Transaksi pembayaran tidak ditemukan atau tidak bisa diedit.');
            $f3->reroute('/pembayaran' . ($tab !== '' ? '?tab=' . $tab : ''));
            return;
        }
        $bayar = $data['bayar'];
        $order = $data['order'];
        if (in_array(strtolower(trim((string)($order['status'] ?? ''))), ['batal', 'ditolak'], true)) {
            $this->setFlashError('Order berstatus batal/ditolak, pembayarannya tidak dapat diubah.');
            $f3->reroute('/pembayaran' . ($tab !== '' ? '?tab=' . $tab : ''));
            return;
        }

        $old = [
            'termin_ke'          => (int)$bayar['termin_ke'],
            'tanggal_bayar'      => substr((string)$bayar['tanggal_bayar'], 0, 10),
            'tanggal_pengesahan' => !empty($bayar['tanggal_pengesahan']) ? substr((string)$bayar['tanggal_pengesahan'], 0, 10) : '',
            'jumlah'             => (int)round((float)$bayar['jumlah']),
            'keterangan'         => (string)($bayar['keterangan'] ?? ''),
        ];
        if (!empty($_SESSION['pembayaran_edit_old']) && is_array($_SESSION['pembayaran_edit_old'])) {
            if ((int)($_SESSION['pembayaran_edit_old']['id'] ?? 0) === $id) {
                $old = array_merge($old, array_intersect_key($_SESSION['pembayaran_edit_old'], $old));
            }
            unset($_SESSION['pembayaran_edit_old']);
        }

        // Batas nominal: sisa tagihan + nominal transaksi ini sendiri (kalau sudah terverifikasi, nominalnya sudah ikut terhitung)
        $maks = (float)$order['sisa_tagihan'] + (($bayar['status_verifikasi'] ?? '') === 'terverifikasi' ? (float)$bayar['jumlah'] : 0);

        $f3->set('bayar', $bayar);
        $f3->set('order', $order);
        $f3->set('old', $old);
        $f3->set('kunci', $data['kunci']);
        $f3->set('final_label', $data['final']);
        $f3->set('order_lunas', $data['lunas']);
        $f3->set('terverifikasi', ($bayar['status_verifikasi'] ?? '') === 'terverifikasi');
        $f3->set('termin_lain', $data['termin_lain']);
        $f3->set('maks_nominal', $maks);
        $f3->set('tab', $tab);
        $this->render('keuangan/pembayaran/edit.html', 'Edit Pembayaran', 'pembayaran');
    }

    /**
     * POST /pembayaran/@id/update
     * Simpan perubahan satu termin pembayaran. Order lunas (terkunci): hanya tanggal pengesahan yang diproses.
     * @param \Base $f3
     * @param array $params
     * @return void
     */
    public function update($f3, $params) {
        $this->requirePermission('pembayaran:edit', '/pembayaran');
        $this->ensureSchema();
        $id   = (int)($params['id'] ?? 0);
        $post = $f3->get('POST');
        $tab  = $this->tabKembali($post['tab'] ?? '');
        $kembali = '/pembayaran' . ($tab !== '' ? '?tab=' . $tab : '');
        $urlEdit = '/pembayaran/' . $id . '/edit' . ($tab !== '' ? '?tab=' . $tab : '');

        // File lebih besar dari post_max_size: seluruh isi POST dibuang PHP
        if (empty($post) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->setFlashError('Ukuran bukti bayar maksimal 5MB. File yang dipilih terlalu besar, silakan pilih file yang lebih kecil.');
            $f3->reroute($urlEdit);
            return;
        }

        $data = $this->muatPembayaranEdit($id);
        if (!$data) {
            $this->setFlashError('Transaksi pembayaran tidak ditemukan atau tidak bisa diedit.');
            $f3->reroute($kembali);
            return;
        }
        $bayar   = $data['bayar'];
        $order   = $data['order'];
        $orderId = (int)$bayar['order_id'];
        if (in_array(strtolower(trim((string)($order['status'] ?? ''))), ['batal', 'ditolak'], true)) {
            $this->setFlashError('Order berstatus batal/ditolak, pembayarannya tidak dapat diubah.');
            $f3->reroute($kembali);
            return;
        }

        $sahLama   = !empty($bayar['tanggal_pengesahan']) ? substr((string)$bayar['tanggal_pengesahan'], 0, 10) : '';
        $tglSahRaw = trim((string)($post['tanggal_pengesahan'] ?? ''));
        $bayarLama = substr((string)$bayar['tanggal_bayar'], 0, 10);

        // Isian disimpan dulu: kalau ada validasi yang gagal, halaman edit dibuka lagi dengan isian yang sama
        $_SESSION['pembayaran_edit_old'] = [
            'id'                 => $id,
            'termin_ke'          => (int)($post['termin_ke'] ?? $bayar['termin_ke']),
            'tanggal_bayar'      => trim((string)($post['tanggal_bayar'] ?? $bayarLama)),
            'tanggal_pengesahan' => $tglSahRaw,
            'jumlah'             => (int)round((float)($post['jumlah'] ?? 0)),
            'keterangan'         => trim((string)($post['keterangan'] ?? '')),
        ];

        if ($tglSahRaw !== '' && !$this->tanggalValid($tglSahRaw)) {
            $this->setFlashError('Tanggal pengesahan tidak valid.');
            $f3->reroute($urlEdit);
            return;
        }
        $tglSah = ($tglSahRaw !== '') ? $tglSahRaw : null;

        // ----- Order terkunci (pembayaran lunas): hanya tanggal pengesahan -----
        if ($data['kunci']) {
            if ($tglSahRaw !== $sahLama) {
                $this->db->exec("UPDATE opti_pembayaran SET tanggal_pengesahan = ? WHERE id = ?", array(1 => $tglSah, 2 => $id));
                $this->logActivity($orderId, 'pembayaran', 'ubah_tanggal_pengesahan',
                    'Mengubah tanggal pengesahan pembayaran Termin #' . (int)$bayar['termin_ke'] . ($tglSah === null ? ': dikosongkan (belum diisi)' : ' menjadi ' . date('d/m/Y', strtotime($tglSah))));
                $this->setFlashSuccess('Tanggal pengesahan tersimpan. Data pembayaran lainnya terkunci karena pembayaran sudah lunas.');
            } else {
                $this->setFlashInfo('Tidak ada perubahan yang disimpan.');
            }
            unset($_SESSION['pembayaran_edit_old']);
            $f3->reroute($kembali);
            return;
        }

        // ----- Edit penuh (order masih berjalan) -----
        $terminKe     = (int)($post['termin_ke'] ?? 0);
        $tanggalBayar = trim((string)($post['tanggal_bayar'] ?? ''));
        $jumlah       = (float)($post['jumlah'] ?? 0);
        $keterangan   = trim((string)($post['keterangan'] ?? ''));

        if ($terminKe < 1 || $terminKe > 6) {
            $this->setFlashError('Termin tidak valid.');
            $f3->reroute($urlEdit);
            return;
        }
        if (!$this->tanggalValid($tanggalBayar)) {
            $this->setFlashError('Tanggal bayar tidak valid.');
            $f3->reroute($urlEdit);
            return;
        }
        if ($jumlah <= 0) {
            $this->setFlashError('Masukkan nominal pembayaran valid.');
            $f3->reroute($urlEdit);
            return;
        }
        $maks = (float)$order['sisa_tagihan'] + (($bayar['status_verifikasi'] ?? '') === 'terverifikasi' ? (float)$bayar['jumlah'] : 0);
        if ($jumlah > $maks + 0.5) {
            $this->setFlashError(
                'Nominal yang dimasukkan (Rp ' . number_format($jumlah, 0, ',', '.') . ') melebihi batas untuk transaksi ini sebesar Rp '
                . number_format($maks, 0, ',', '.') . '. Mohon periksa kembali nominalnya.'
            );
            $f3->reroute($urlEdit);
            return;
        }

        // Perubahan inti pada order yang pembayarannya sudah lunas wajib lewat konfirmasi di halaman edit
        $perubahanInti = ((int)$bayar['termin_ke'] !== $terminKe) || ($bayarLama !== $tanggalBayar) || (abs((float)$bayar['jumlah'] - $jumlah) > 0.001);
        if ($data['final'] !== '' && $perubahanInti && (string)($post['konfirmasi'] ?? '') !== '1') {
            $this->setFlashError('Order ini sudah ' . $data['final'] . '. Perubahan termin, tanggal bayar, atau nominal perlu dikonfirmasi dulu.');
            $f3->reroute($urlEdit);
            return;
        }

        // Bukti bayar baru bersifat opsional: kalau tidak diunggah, file lama dipakai terus
        $file = $f3->get('FILES.bukti_bayar');
        $adaFile = $file && isset($file['error']) && !is_array($file['error']) && $file['error'] !== UPLOAD_ERR_NO_FILE;
        $buktiBaru = null;
        if ($adaFile) {
            try {
                $buktiBaru = $this->validateAndStoreBuktiBayar($file);
            } catch (\Exception $e) {
                $this->setFlashError($e->getMessage());
                $f3->reroute($urlEdit);
                return;
            }
        }

        // Catat apa yang berubah (untuk log), sekaligus tahu ada perubahan atau tidak
        $ubah = [];
        $fmt = function ($n) { return 'Rp ' . number_format((float)$n, 0, ',', '.'); };
        if ((int)$bayar['termin_ke'] !== $terminKe) { $ubah[] = 'termin ' . (int)$bayar['termin_ke'] . ' menjadi ' . $terminKe; }
        if ($bayarLama !== $tanggalBayar) { $ubah[] = 'tanggal bayar ' . date('d/m/Y', strtotime($bayarLama)) . ' menjadi ' . date('d/m/Y', strtotime($tanggalBayar)); }
        if ($tglSahRaw !== $sahLama) { $ubah[] = 'tanggal pengesahan ' . ($tglSah === null ? 'dikosongkan' : 'menjadi ' . date('d/m/Y', strtotime($tglSah))); }
        if (abs((float)$bayar['jumlah'] - $jumlah) > 0.001) { $ubah[] = 'nominal ' . $fmt($bayar['jumlah']) . ' menjadi ' . $fmt($jumlah); }
        if (trim((string)($bayar['keterangan'] ?? '')) !== $keterangan) { $ubah[] = 'keterangan'; }
        if ($buktiBaru !== null) { $ubah[] = 'bukti bayar diganti'; }
        if (empty($ubah)) {
            unset($_SESSION['pembayaran_edit_old']);
            $this->setFlashInfo('Tidak ada perubahan yang disimpan.');
            $f3->reroute($kembali);
            return;
        }

        try {
            $set = ['termin_ke = ?', 'jumlah = ?', 'keterangan = ?'];
            $val = [$terminKe, $jumlah, ($keterangan !== '' ? $keterangan : null)];
            if ($bayarLama !== $tanggalBayar) { $set[] = 'tanggal_bayar = ?'; $val[] = $tanggalBayar; }
            if ($tglSahRaw !== $sahLama) { $set[] = 'tanggal_pengesahan = ?'; $val[] = $tglSah; }
            if ($buktiBaru !== null) { $set[] = 'bukti_bayar = ?'; $val[] = $buktiBaru; }
            $val[] = $id;
            $bind = [];
            foreach ($val as $i => $v) { $bind[$i + 1] = $v; }
            $this->db->exec("UPDATE opti_pembayaran SET " . implode(', ', $set) . " WHERE id = ?", $bind);

            $statusSebelum  = strtolower(trim((string)($order['status_keuangan'] ?? '')));
            $statusSesudah  = $this->recalcStatusKeuangan($orderId);
            $this->logActivity($orderId, 'pembayaran', 'ubah_pembayaran', 'Mengubah pembayaran Termin #' . $terminKe . ': ' . implode('; ', $ubah) . ($data['final'] !== '' ? ' (order sudah ' . $data['final'] . ')' : ''));
            unset($_SESSION['pembayaran_edit_old']);

            if ($statusSesudah === 'lunas' && $statusSebelum !== 'lunas') {
                $this->lanjutKeKetuaTimSetelahLunas($orderId);
                $this->setFlashSuccess('Perubahan tersimpan. Order dinyatakan LUNAS & diteruskan ke Ketua Tim.');
            } elseif ($statusSebelum === 'lunas' && $statusSesudah !== 'lunas') {
                $this->setFlashWarning('Perubahan tersimpan. Order ini tidak lagi berstatus lunas karena sisa tagihan sekarang Rp ' . number_format((float)$this->getSisaTagihan($orderId), 0, ',', '.') . '.');
            } else {
                $this->setFlashSuccess('Perubahan pembayaran tersimpan.');
            }
            $f3->reroute($kembali);
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyimpan perubahan: ' . $e->getMessage());
            $f3->reroute($urlEdit);
        }
    }

    /** Order baru menjadi lunas lewat edit nominal: perlakuannya sama dengan pembayaran yang melunasi (notifikasi + disposisi Ketua Tim). */
    protected function lanjutKeKetuaTimSetelahLunas(int $orderId): void {
        \NotificationService::kabariHumasPembayaran($this->db, $orderId, 0, 0.0, true, false, $this->getUserId(), $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Bagian Keuangan'));   // Humas ikut diberi tahu order jadi lunas
        try {
            $rowsO = $this->safeQuery("SELECT o.nomor_order, o.nomor_permintaan, o.jenis_layanan_opti, c.nmcustomer AS nama_perusahaan FROM order_layanan o JOIN tb_customer c ON o.id_customer = c.id_customer WHERE o.id = ?", [$orderId]);
            $oInfo = !empty($rowsO) ? $rowsO[0] : [];
            $nomorOrderStr = \NotificationService::formatOrderLabel($oInfo, $orderId);
            $namaPt = !empty($oInfo['nama_perusahaan']) ? $oInfo['nama_perusahaan'] : 'Klien';
            $actor = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Bagian Keuangan');
            \NotificationService::send($this->db, [
                'order_id'        => $orderId,
                'target_role'     => 'ketua_tim',
                'target_layanan'  => $oInfo['jenis_layanan_opti'] ?? 'semua',
                'judul'           => 'Pembayaran Lunas',
                'pesan'           => "Order {$nomorOrderStr} ({$namaPt}) sudah lunas. Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8).",
                'tipe'            => 'success',
                'icon'            => 'bi-cash-coin',
                'link_url'        => "/order/{$orderId}",
                'created_by'      => $this->getUserId() ?? null,
                'created_by_name' => $actor
            ]);
        } catch (\Exception $e) {}
        $this->disposisiKatimOtomatis($orderId, false);
        if (class_exists('KetuaTimController')) {
            \KetuaTimController::notifikasiJikaSiapPenunjukan($this->db, $orderId, $this->getUserId());
        }
    }

    /**
     * POST /pembayaran/@id/disposisi-katim
     * @param \Base $f3
     * @param array $params
     * @return void
     */
    public function disposisiKatim($f3, $params) {
        $this->requirePermission('pembayaran:edit', '/dashboard');
        header('Content-Type: application/json');
        if (!$this->isKeuangan() && !$this->isSuperadmin()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Akses ditolak: hanya Tim Keuangan atau Superadmin.']);
            return;
        }
        $orderId = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($orderId);
        if (!$order) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Order tidak ditemukan.']);
            return;
        }
        $statusOrd = strtolower(trim((string)($order['status'] ?? '')));
        if (in_array($statusOrd, ['selesai', 'batal', 'ditolak'], true) && !$this->canEditSubmittedData(true, $orderId)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Order sudah selesai/batal dan terkunci.']);
            return;
        }
        if (!$this->isOrderDealOrSelesai($order)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Penawaran order belum berstatus DEAL.']);
            return;
        }
        $skbRows = $this->safeQuery(
            "SELECT COUNT(*) AS cnt FROM opti_pembayaran WHERE order_id = ? AND is_kesanggupan_bayar = 1 AND status_verifikasi = 'terverifikasi'",
            [$orderId]
        );
        $punyaSkb = ((int)($skbRows[0]['cnt'] ?? 0) > 0);
        if (($order['status_keuangan'] ?? '') !== 'lunas' && !$punyaSkb) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Pembayaran harus berstatus LUNAS atau memiliki Surat Kesanggupan Bayar terverifikasi sebelum didisposisikan ke Ketua Tim.']);
            return;
        }
        if (!empty($order['disposisi_katim_at']) && !$this->canEditSubmittedData(true, $orderId)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Order sudah didisposisikan ke Ketua Tim sebelumnya.']);
            return;
        }
        $this->lakukanDisposisiKatim($orderId, $this->getUserId());
        echo json_encode(['success' => true]);
    }
}