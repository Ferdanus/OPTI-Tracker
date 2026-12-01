<?php

/**
 * Dashboard OPTI - Ringkasan status order & keuangan per divisi (Selulosa & Lingkungan)
 * Terintegrasi penuh dengan Daftar Order, Disposisi Masuk, dan Modul Keuangan Balai BBSPJIS.
 */
class DashboardOptiController extends Controller {

    /**
     * Route: GET /dashboard
     */
    public function index($f3) {
        $this->requireAuth();

        $selulosa   = $this->hitungStatistikDivisi('selulosa');
        $lingkungan = $this->hitungStatistikDivisi('lingkungan');

        // Hitung permohonan yang belum didisposisi ke divisi (masih belum_ditentukan)
        $belumDitentukan = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total 
             FROM order_layanan o 
             WHERE o.jenis_layanan_opti NOT IN ('selulosa', 'lingkungan') 
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal', 'selesai')",
            []
        );

        $f3->set('stat_selulosa', $selulosa);
        $f3->set('stat_lingkungan', $lingkungan);
        $f3->set('stat_total', [
            'aktif'            => $selulosa['aktif'] + $lingkungan['aktif'] + $belumDitentukan,
            'diterima'         => $selulosa['diterima'] + $lingkungan['diterima'],
            'pending'          => $selulosa['pending'] + $lingkungan['pending'] + $belumDitentukan,
            'ditolak'          => $selulosa['ditolak'] + $lingkungan['ditolak'],
            'berjalan'         => $selulosa['berjalan'] + $lingkungan['berjalan'],
            'selesai'          => $selulosa['selesai'] + $lingkungan['selesai'],
            'uang_diterima'    => $selulosa['uang_diterima'] + $lingkungan['uang_diterima'],
            'belum_ditentukan' => $belumDitentukan,
        ]);

        $totalUangKas = (float) ($selulosa['uang_diterima'] + $lingkungan['uang_diterima']);
        $f3->set('pct_selulosa', $totalUangKas > 0 ? round(($selulosa['uang_diterima'] / $totalUangKas) * 100, 1) : 0);
        $f3->set('pct_lingkungan', $totalUangKas > 0 ? round(($lingkungan['uang_diterima'] / $totalUangKas) * 100, 1) : 0);

        // Muat 6 order layanan aktif terbaru untuk transparansi tracker di dashboard
        $orderModel = new OrderLayanan($this->db);
        $semuaAktif = $orderModel->allWithRelasi('', '', '', '', 'aktif');
        $daftarOrderTerbaru = array_slice($semuaAktif, 0, 6);
        $f3->set('daftar_order_terbaru', $daftarOrderTerbaru);

        // Format tanggal hari ini dalam bahasa Indonesia
        $hariArr  = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $bulanArr = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $timeNow  = time();
        $hariIni  = $hariArr[(int)date('w', $timeNow)] . ', ' . date('j', $timeNow) . ' ' . $bulanArr[(int)date('n', $timeNow)] . ' ' . date('Y', $timeNow);
        $f3->set('tanggal_hari_ini', $hariIni);

        // Pengaturan masker nama klien
        $fieldConfigModel = new OptiFieldConfig($this->db);
        $maskEnabled = $fieldConfigModel->isMaskClientNameEnabled();
        $f3->set('mask_client_name', $maskEnabled);

        $this->render('dashboard/index.html', 'Dashboard Optimalisasi Pemanfaatan Teknologi Industri BBSPJIS', 'dashboard');
    }

    /**
     * Hitung metrik operasional terpadu untuk satu divisi
     */
    protected function hitungStatistikDivisi($divisi) {
        return [
            'aktif'         => $this->countAktif($divisi),
            'diterima'      => $this->countDiterima($divisi),
            'pending'       => $this->countPending($divisi),
            'ditolak'       => $this->countDitolak($divisi),
            'berjalan'      => $this->countBerjalan($divisi),
            'selesai'       => $this->countSelesai($divisi),
            'uang_diterima' => $this->sumUangDiterima($divisi),
        ];
    }

    /** Order Aktif (Sinkron dengan Tab Order Aktif di /order) */
    protected function countAktif($divisi) {
        $sql = "SELECT COUNT(DISTINCT o.id) AS total
                FROM order_layanan o
                LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                    SELECT id FROM tb_surat_penawaran
                    WHERE order_id = o.id
                    ORDER BY (status != 'draft' AND status_respon_klien = 'deal') DESC, id DESC LIMIT 1
                )
                WHERE o.jenis_layanan_opti = ?
                  AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal', 'selesai')
                  AND (o.status_tinjauan != 'tidak_layak' OR o.status_tinjauan IS NULL)
                  AND NOT (sp.id IS NOT NULL AND sp.status != 'draft' AND sp.status_respon_klien IN ('ditolak', 'batal'))";
        return $this->safeCount($sql, [1 => $divisi]);
    }

    /** Pending: Menunggu Kaji Kelayakan Ka. Tim atau Menunggu Approval Proposal (Sinkron dengan /disposisi-masuk) */
    protected function countPending($divisi) {
        $sql = "SELECT COUNT(DISTINCT o.id) AS total
                FROM order_layanan o
                WHERE o.jenis_layanan_opti = ?
                  AND o.status != 'ditolak'
                  AND (
                      (o.id NOT IN (SELECT order_id FROM opti_tinjauan_kelayakan WHERE is_draft = 0 AND keputusan IN ('dapat_dilaksanakan', 'tidak_dapat_dilaksanakan')))
                      OR o.status_proposal_biaya = 'menunggu_approval'
                  )";
        return $this->safeCount($sql, [1 => $divisi]);
    }

    /** Diterima: Ka. Tim memutuskan "dapat_dilaksanakan" dan order aktif */
    protected function countDiterima($divisi) {
        $sql = "SELECT COUNT(DISTINCT o.id) AS total
                FROM order_layanan o
                INNER JOIN opti_tinjauan_kelayakan t ON t.order_id = o.id
                WHERE o.jenis_layanan_opti = ?
                  AND t.is_draft = 0
                  AND t.keputusan = 'dapat_dilaksanakan'
                  AND o.status NOT IN ('ditolak', 'batal', 'draft_disimpan', 'permintaan_masuk', 'draft')";
        return $this->safeCount($sql, [1 => $divisi]);
    }

    /** Ditolak: Keputusan tinjauan tidak layak, order berstatus ditolak/batal, atau penawaran ditolak/batal klien */
    protected function countDitolak($divisi) {
        $sql = "SELECT COUNT(DISTINCT o.id) AS total
                FROM order_layanan o
                LEFT JOIN opti_tinjauan_kelayakan t ON t.order_id = o.id
                LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                    SELECT id FROM tb_surat_penawaran
                    WHERE order_id = o.id
                    ORDER BY (status != 'draft' AND status_respon_klien = 'deal') DESC, id DESC LIMIT 1
                )
                WHERE o.jenis_layanan_opti = ?
                  AND (
                      (t.is_draft = 0 AND t.keputusan = 'tidak_dapat_dilaksanakan')
                      OR o.status IN ('ditolak', 'batal')
                      OR o.status_tinjauan = 'tidak_layak'
                      OR (sp.id IS NOT NULL AND sp.status != 'draft' AND sp.status_respon_klien IN ('ditolak', 'batal'))
                  )";
        return $this->safeCount($sql, [1 => $divisi]);
    }

    /** Sedang Berjalan: Sudah disetujui kelayakannya, belum selesai/ditolak */
    protected function countBerjalan($divisi) {
        $sql = "SELECT COUNT(DISTINCT o.id) AS total
                FROM order_layanan o
                INNER JOIN opti_tinjauan_kelayakan t ON t.order_id = o.id
                WHERE o.jenis_layanan_opti = ?
                  AND t.is_draft = 0
                  AND t.keputusan = 'dapat_dilaksanakan'
                  AND o.status NOT IN ('selesai', 'ditolak', 'batal', 'draft_disimpan', 'permintaan_masuk', 'draft')
                  AND (o.status_pelaksanaan IS NULL OR o.status_pelaksanaan != 'laporan_selesai')";
        return $this->safeCount($sql, [1 => $divisi]);
    }

    /** Selesai: Pekerjaan lab tuntas dan/atau BAST telah diselesaikan */
    protected function countSelesai($divisi) {
        $sql = "SELECT COUNT(DISTINCT o.id) AS total
                FROM order_layanan o
                LEFT JOIN opti_bast b ON o.id = b.order_id
                WHERE o.jenis_layanan_opti = ?
                  AND (o.status = 'selesai' OR o.status_pelaksanaan = 'laporan_selesai' OR b.status_bast = 'selesai')";
        return $this->safeCount($sql, [1 => $divisi]);
    }

    /**
     * Total uang yang sudah diverifikasi masuk ke kas negara/balai per divisi.
     * Menggunakan tabel opti_pembayaran (kolom jumlah & status_verifikasi = 'terverifikasi').
     */
    protected function sumUangDiterima($divisi) {
        $sql = "SELECT COALESCE(SUM(pay.jumlah), 0) AS total
                FROM opti_pembayaran pay
                INNER JOIN order_layanan o ON o.id = pay.order_id
                WHERE o.jenis_layanan_opti = ?
                  AND pay.status_verifikasi = 'terverifikasi'
                  AND COALESCE(pay.is_kesanggupan_bayar, 0) = 0
                  AND COALESCE(o.status, '') NOT IN ('batal', 'ditolak')";
        try {
            $rows = $this->db->exec($sql, [1 => $divisi]);
            return (float) ($rows[0]['total'] ?? 0);
        } catch (\Exception $e) {
            return 0;
        }
    }

    protected function safeCount($sql, $params) {
        try {
            $rows = $this->db->exec($sql, $params);
            return (int) ($rows[0]['total'] ?? 0);
        } catch (\Exception $e) {
            return 0;
        }
    }
}