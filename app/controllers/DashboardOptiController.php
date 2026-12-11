<?php

/**
 * Dashboard OPTI — Executive Report Tahunan & Breakdown Layanan (Selulosa vs Lingkungan)
 * Terintegrasi dengan Daftar Order, Kinerja SLA/SPM, Keuangan, dan Eksplorasi Audit Pimpinan.
 */
class DashboardOptiController extends Controller {

    /**
     * Route: GET /dashboard
     */
    public function index($f3) {
        $this->requireAuth();

        $currentYear = (int)date('Y');
        $tahunParam = (int)($f3->get('GET.tahun') ?? 0);
        $tahunAktif = ($tahunParam >= 2020 && $tahunParam <= $currentYear + 2) ? $tahunParam : $currentYear;

        // Daftar tahun tersedia dari data order_layanan (selalu sertakan tahun berjalan & tahun sebelumnya)
        $daftarTahun = $this->getDaftarTahunTersedia($currentYear);
        if (!in_array($tahunAktif, $daftarTahun, true)) {
            $daftarTahun[] = $tahunAktif;
            rsort($daftarTahun);
        }

        // Statistik per divisi untuk tahun terpilih
        $selulosa   = $this->hitungStatistikDivisiTahun('selulosa', $tahunAktif);
        $lingkungan = $this->hitungStatistikDivisiTahun('lingkungan', $tahunAktif);

        // Permohonan yang belum ditentukan divisinya pada tahun terpilih
        $belumDitentukan = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total
             FROM order_layanan o
             WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND o.jenis_layanan_opti NOT IN ('selulosa', 'lingkungan')
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')",
            [1 => $tahunAktif]
        );

        // Pelanggan unik global (distinct id_customer lintas divisi pada tahun terpilih)
        $totalPelangganGlobal = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id_customer) AS total
             FROM order_layanan o
             WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan')
               AND o.id_customer > 0
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')",
            [1 => $tahunAktif]
        );

        // Daftar order terlambat (SLA/SPM) untuk drill-down modal & evaluasi SKP
        $daftarTerlambat = $this->getDaftarOrderTerlambat($tahunAktif);
        $terlambatSel = 0;
        $terlambatLing = 0;
        foreach ($daftarTerlambat as $rowLate) {
            if (($rowLate['jenis_layanan_opti'] ?? '') === 'selulosa') {
                $terlambatSel++;
            } elseif (($rowLate['jenis_layanan_opti'] ?? '') === 'lingkungan') {
                $terlambatLing++;
            }
        }
        $selulosa['terlambat'] = $terlambatSel;
        $lingkungan['terlambat'] = $terlambatLing;

        $totalOrderGlobal   = $selulosa['total_order'] + $lingkungan['total_order'];
        $totalSelesaiGlobal = $selulosa['selesai'] + $lingkungan['selesai'];
        $totalProsesGlobal  = $selulosa['berjalan'] + $lingkungan['berjalan'];
        $totalDitolakGlobal = $selulosa['ditolak'] + $lingkungan['ditolak'];
        $totalUangGlobal    = (float)($selulosa['uang_diterima'] + $lingkungan['uang_diterima']);
        $totalTerlambat     = count($daftarTerlambat);

        // Persentase SLA tepat waktu (global & per divisi dari order yang sudah punya deadline SPM)
        $totalBerSpmSel = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total
             FROM order_layanan o
             WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND o.jenis_layanan_opti = 'selulosa'
               AND o.tanggal_deadline_spm IS NOT NULL
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')",
            [1 => $tahunAktif]
        );
        $totalBerSpmLing = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total
             FROM order_layanan o
             WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND o.jenis_layanan_opti = 'lingkungan'
               AND o.tanggal_deadline_spm IS NOT NULL
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')",
            [1 => $tahunAktif]
        );
        $totalBerSpm = $totalBerSpmSel + $totalBerSpmLing;

        $selulosa['sla_pct'] = $totalBerSpmSel > 0
            ? round((max(0, $totalBerSpmSel - $terlambatSel) / $totalBerSpmSel) * 100, 1)
            : 100.0;
        $lingkungan['sla_pct'] = $totalBerSpmLing > 0
            ? round((max(0, $totalBerSpmLing - $terlambatLing) / $totalBerSpmLing) * 100, 1)
            : 100.0;
        $slaCompliancePct = $totalBerSpm > 0
            ? round((max(0, $totalBerSpm - $totalTerlambat) / $totalBerSpm) * 100, 1)
            : 100.0;

        // Persentase penyelesaian & dalam proses (dari order aktif + selesai, tidak termasuk ditolak/batal)
        $totalAktifOrder = $totalSelesaiGlobal + $totalProsesGlobal;
        $selesaiPct = $totalAktifOrder > 0
            ? round(($totalSelesaiGlobal / $totalAktifOrder) * 100, 1)
            : 0.0;
        $prosesPct = $totalAktifOrder > 0
            ? round(($totalProsesGlobal / $totalAktifOrder) * 100, 1)
            : 0.0;

        // Total nilai kontrak/estimasi & persentase realisasi kas masuk (padanan % BLU)
        $nilaiKontrakGlobal = $this->sumNilaiKontrakTahun($tahunAktif);
        $realisasiPct = $nilaiKontrakGlobal > 0
            ? min(100.0, round(($totalUangGlobal / $nilaiKontrakGlobal) * 100, 1))
            : ($totalUangGlobal > 0 ? 100.0 : 0.0);
        $sisaPiutangGlobal = max(0.0, $nilaiKontrakGlobal - $totalUangGlobal);

        $f3->set('tahun_aktif', $tahunAktif);
        $f3->set('daftar_tahun', $daftarTahun);
        $f3->set('stat_selulosa', $selulosa);
        $f3->set('stat_lingkungan', $lingkungan);
        $f3->set('stat_total', [
            'total_order'       => $totalOrderGlobal,
            'total_aktif_order' => $totalAktifOrder,
            'aktif'             => $totalProsesGlobal,
            'berjalan'          => $totalProsesGlobal,
            'proses_pct'        => $prosesPct,
            'selesai'           => $totalSelesaiGlobal,
            'selesai_pct'       => $selesaiPct,
            'ditolak'          => $totalDitolakGlobal,
            'terlambat'        => $totalTerlambat,
            'pelanggan'        => $totalPelangganGlobal,
            'uang_diterima'    => $totalUangGlobal,
            'nilai_kontrak'    => $nilaiKontrakGlobal,
            'realisasi_pct'    => $realisasiPct,
            'sisa_piutang'     => $sisaPiutangGlobal,
            'belum_ditentukan' => $belumDitentukan,
            'total_ber_spm'    => $totalBerSpm,
            'sla_pct'          => $slaCompliancePct,
        ]);

        $f3->set('pct_selulosa', $totalUangGlobal > 0 ? round(($selulosa['uang_diterima'] / $totalUangGlobal) * 100, 1) : 0);
        $f3->set('pct_lingkungan', $totalUangGlobal > 0 ? round(($lingkungan['uang_diterima'] / $totalUangGlobal) * 100, 1) : 0);

        // Grafik 1: Pergerakan Order Bulanan (Jan-Des) Selulosa vs Lingkungan untuk tahun terpilih
        $bulanan = $this->getTrenOrderBulanan($tahunAktif);
        $f3->set('chart_bulanan_json', json_encode($bulanan, JSON_UNESCAPED_UNICODE));

        // Grafik 2: Rekap / Perbandingan Tahunan (minimal 2 tahun: tahun-1 vs tahun, hingga 4 tahun terakhir)
        $tahunan = $this->getRekapTahunan($daftarTahun, $tahunAktif);
        $f3->set('chart_tahunan_json', json_encode($tahunan, JSON_UNESCAPED_UNICODE));

        // Grafik 3: Pie Chart Saluran / Media Permohonan untuk tahun terpilih
        $mediaDist = $this->getDistribusiMediaPermohonan($tahunAktif);
        $f3->set('chart_media_json', json_encode($mediaDist, JSON_UNESCAPED_UNICODE));
        $f3->set('media_dist_list', $mediaDist);

        // Data Drill-Down Keterlambatan (SKP)
        $f3->set('daftar_order_terlambat', $daftarTerlambat);

        // Data Drill-Down Status Pembayaran (Lunas vs Belum Lunas) untuk Modal Pendapatan
        $daftarPembayaran = $this->getDaftarPembayaranTahun($tahunAktif);
        $cntLunas = 0;
        $cntBelum = 0;
        foreach ($daftarPembayaran as $pRow) {
            if (!empty($pRow['is_lunas'])) {
                $cntLunas++;
            } else {
                $cntBelum++;
            }
        }
        $f3->set('daftar_pembayaran_tahun', $daftarPembayaran);
        $f3->set('pembayaran_count_lunas', $cntLunas);
        $f3->set('pembayaran_count_belum', $cntBelum);

        // Data Eksplorasi & Pencarian Order untuk tahun terpilih (lengkap untuk Pimpinan / Auditor)
        $daftarOrderTahun = $this->getDaftarOrderEksplorasi($tahunAktif);
        $f3->set('daftar_order_eksplorasi', $daftarOrderTahun);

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

        $this->render('dashboard/index.html', 'Executive Report & Dashboard OPTI BBSPJIS', 'dashboard');
    }

    /**
     * Ambil daftar tahun unik dari order_layanan (selalu memuat tahun berjalan & tahun sebelumnya)
     */
    protected function getDaftarTahunTersedia(int $currentYear): array {
        $years = [$currentYear, $currentYear - 1];
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT YEAR(COALESCE(tanggal_masuk, created_at)) AS thn
                 FROM order_layanan
                 WHERE COALESCE(tanggal_masuk, created_at) IS NOT NULL
                 ORDER BY thn DESC"
            );
            foreach ($rows as $r) {
                $y = (int)($r['thn'] ?? 0);
                if ($y >= 2020 && $y <= $currentYear + 2 && !in_array($y, $years, true)) {
                    $years[] = $y;
                }
            }
        } catch (\Exception $e) {}
        rsort($years);
        return $years;
    }

    /**
     * Hitung metrik tahunan terpadu untuk satu divisi (Selulosa / Lingkungan)
     */
    protected function hitungStatistikDivisiTahun(string $divisi, int $tahun): array {
        $totalOrder = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total
             FROM order_layanan o
             WHERE o.jenis_layanan_opti = ?
               AND YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?",
            [1 => $divisi, 2 => $tahun]
        );

        $selesai = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total
             FROM order_layanan o
             LEFT JOIN opti_bast b ON o.id = b.order_id
             WHERE o.jenis_layanan_opti = ?
               AND YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')
               AND (o.status = 'selesai' OR o.status_pelaksanaan = 'laporan_selesai' OR b.status_bast = 'selesai')",
            [1 => $divisi, 2 => $tahun]
        );

        $ditolak = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id) AS total
             FROM order_layanan o
             LEFT JOIN opti_tinjauan_kelayakan t ON t.order_id = o.id
             LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                 SELECT id FROM tb_surat_penawaran
                 WHERE order_id = o.id
                 ORDER BY (status != 'draft' AND status_respon_klien = 'deal') DESC, id DESC LIMIT 1
             )
             WHERE o.jenis_layanan_opti = ?
               AND YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND (
                   (t.is_draft = 0 AND t.keputusan = 'tidak_dapat_dilaksanakan')
                   OR o.status IN ('ditolak', 'batal')
                   OR o.status_tinjauan = 'tidak_layak'
                   OR (sp.id IS NOT NULL AND sp.status != 'draft' AND sp.status_respon_klien IN ('ditolak', 'batal'))
               )",
            [1 => $divisi, 2 => $tahun]
        );

        $berjalan = max(0, $totalOrder - $selesai - $ditolak);

        $pelanggan = $this->safeCount(
            "SELECT COUNT(DISTINCT o.id_customer) AS total
             FROM order_layanan o
             WHERE o.jenis_layanan_opti = ?
               AND YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
               AND o.id_customer > 0
               AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')",
            [1 => $divisi, 2 => $tahun]
        );

        $uangDiterima = $this->sumUangDiterimaTahun($divisi, $tahun);

        return [
            'total_order'   => $totalOrder,
            'berjalan'      => $berjalan,
            'aktif'         => $berjalan,
            'selesai'       => $selesai,
            'ditolak'       => $ditolak,
            'pelanggan'     => $pelanggan,
            'terlambat'     => 0,
            'uang_diterima' => $uangDiterima,
        ];
    }

    /**
     * Total pembayaran terverifikasi untuk order pada tahun & divisi tertentu
     */
    protected function sumUangDiterimaTahun(string $divisi, int $tahun): float {
        $sql = "SELECT COALESCE(SUM(pay.jumlah), 0) AS total
                FROM opti_pembayaran pay
                INNER JOIN order_layanan o ON o.id = pay.order_id
                WHERE o.jenis_layanan_opti = ?
                  AND YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
                  AND pay.status_verifikasi = 'terverifikasi'
                  AND COALESCE(pay.is_kesanggupan_bayar, 0) = 0
                  AND COALESCE(o.status, '') NOT IN ('batal', 'ditolak')";
        try {
            $rows = $this->db->exec($sql, [1 => $divisi, 2 => $tahun]);
            return (float)($rows[0]['total'] ?? 0);
        } catch (\Exception $e) {
            return 0.0;
        }
    }

    /**
     * Daftar detail Order Terlambat (SLA/SPM) berdasarkan tanggal sistem (untuk Drill-Down SKP)
     */
    protected function getDaftarOrderTerlambat(int $tahun): array {
        $sql = "SELECT o.id, o.nomor_order, o.nomor_permintaan, o.judul_kegiatan, o.jenis_layanan_opti,
                       o.tanggal_masuk, o.tanggal_spm_mulai, o.tanggal_deadline_spm,
                       o.laporan_akhir_selesai_at, o.status, o.status_pelaksanaan,
                       b.status_bast, b.updated_at AS bast_updated_at,
                       COALESCE(NULLIF(TRIM(CONCAT(COALESCE(c.pt_cv, ''), ' ', COALESCE(c.nmcustomer, ''))), ''), 'Pelanggan') AS nama_perusahaan,
                       CASE
                           WHEN (o.status = 'selesai' OR o.status_pelaksanaan = 'laporan_selesai' OR COALESCE(b.status_bast, '') = 'selesai')
                               THEN DATEDIFF(DATE(COALESCE(o.laporan_akhir_selesai_at, b.updated_at, CURDATE())), o.tanggal_deadline_spm)
                           ELSE DATEDIFF(CURDATE(), o.tanggal_deadline_spm)
                       END AS hari_terlambat,
                       CASE
                           WHEN (o.status = 'selesai' OR o.status_pelaksanaan = 'laporan_selesai' OR COALESCE(b.status_bast, '') = 'selesai')
                               THEN 'Selesai Terlambat'
                           ELSE 'Berjalan (Lewat Batas)'
                       END AS status_sla_label
                FROM order_layanan o
                LEFT JOIN sil2020.tb_customer c ON c.id_customer = o.id_customer
                LEFT JOIN opti_bast b ON b.order_id = o.id
                WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
                  AND o.tanggal_deadline_spm IS NOT NULL
                  AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')
                  AND (
                      (
                          (o.status = 'selesai' OR o.status_pelaksanaan = 'laporan_selesai' OR COALESCE(b.status_bast, '') = 'selesai')
                          AND DATE(COALESCE(o.laporan_akhir_selesai_at, b.updated_at, CURDATE())) > o.tanggal_deadline_spm
                      )
                      OR (
                          NOT (o.status = 'selesai' OR o.status_pelaksanaan = 'laporan_selesai' OR COALESCE(b.status_bast, '') = 'selesai')
                          AND CURDATE() > o.tanggal_deadline_spm
                      )
                  )
                ORDER BY hari_terlambat DESC, o.tanggal_deadline_spm ASC";
        try {
            return $this->db->exec($sql, [1 => $tahun]) ?: [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Grafik 1: Pergerakan Order Bulanan (Jan-Des) per divisi
     */
    protected function getTrenOrderBulanan(int $tahun): array {
        $labels = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $selData = array_fill(0, 12, 0);
        $lingData = array_fill(0, 12, 0);

        try {
            $rows = $this->db->exec(
                "SELECT MONTH(COALESCE(o.tanggal_masuk, o.created_at)) AS bln,
                        o.jenis_layanan_opti,
                        COUNT(DISTINCT o.id) AS total
                 FROM order_layanan o
                 WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
                   AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan')
                   AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')
                 GROUP BY bln, o.jenis_layanan_opti",
                [1 => $tahun]
            );
            foreach ($rows as $r) {
                $idx = (int)($r['bln'] ?? 0) - 1;
                if ($idx >= 0 && $idx < 12) {
                    if ($r['jenis_layanan_opti'] === 'selulosa') {
                        $selData[$idx] = (int)$r['total'];
                    } elseif ($r['jenis_layanan_opti'] === 'lingkungan') {
                        $lingData[$idx] = (int)$r['total'];
                    }
                }
            }
        } catch (\Exception $e) {}

        return [
            'labels'     => $labels,
            'selulosa'   => $selData,
            'lingkungan' => $lingData,
        ];
    }

    /**
     * Grafik 2: Rekap Perbandingan Tahunan (order & pendapatan per tahun)
     */
    protected function getRekapTahunan(array $daftarTahun, int $tahunAktif): array {
        $yearsAsc = array_values(array_unique(array_merge($daftarTahun, [$tahunAktif, $tahunAktif - 1])));
        sort($yearsAsc);
        if (count($yearsAsc) > 5) {
            $yearsAsc = array_slice($yearsAsc, -5);
        }

        $labels = [];
        $selOrder = [];
        $lingOrder = [];
        $totalRev = [];

        foreach ($yearsAsc as $yr) {
            $labels[] = (string)$yr;
            $selOrder[] = $this->safeCount(
                "SELECT COUNT(DISTINCT id) AS total FROM order_layanan
                 WHERE jenis_layanan_opti = 'selulosa'
                   AND YEAR(COALESCE(tanggal_masuk, created_at)) = ?
                   AND COALESCE(status, '') NOT IN ('ditolak', 'batal')",
                [1 => (int)$yr]
            );
            $lingOrder[] = $this->safeCount(
                "SELECT COUNT(DISTINCT id) AS total FROM order_layanan
                 WHERE jenis_layanan_opti = 'lingkungan'
                   AND YEAR(COALESCE(tanggal_masuk, created_at)) = ?
                   AND COALESCE(status, '') NOT IN ('ditolak', 'batal')",
                [1 => (int)$yr]
            );
            $revSel  = $this->sumUangDiterimaTahun('selulosa', (int)$yr);
            $revLing = $this->sumUangDiterimaTahun('lingkungan', (int)$yr);
            $totalRev[] = round(($revSel + $revLing) / 1000000, 2); // dalam Juta Rp
        }

        return [
            'labels'      => $labels,
            'selulosa'    => $selOrder,
            'lingkungan'  => $lingOrder,
            'pendapatan_juta' => $totalRev,
        ];
    }

    /**
     * Grafik 3: Distribusi Saluran / Media Permohonan untuk tahun terpilih
     */
    protected function getDistribusiMediaPermohonan(int $tahun): array {
        $labelMap = [
            'surat'           => 'Surat Resmi',
            'surat_resmi'     => 'Surat Resmi',
            'email'           => 'Email',
            'whatsapp'        => 'WhatsApp',
            'website'         => 'Website',
            'fax'             => 'Fax',
            'telepon'         => 'Telepon',
            'datang_langsung' => 'Datang Langsung',
        ];
        $colorMap = [
            'Surat Resmi'     => '#334155',
            'Email'           => '#2563eb',
            'WhatsApp'        => '#059669',
            'Website'         => '#7c3aed',
            'Fax'             => '#d97706',
            'Telepon'         => '#0891b2',
            'Datang Langsung' => '#db2777',
        ];

        $agg = [];
        try {
            $rows = $this->db->exec(
                "SELECT LOWER(TRIM(COALESCE(NULLIF(media_permohonan, ''), 'surat'))) AS media,
                        COUNT(DISTINCT id) AS total
                 FROM order_layanan
                 WHERE YEAR(COALESCE(tanggal_masuk, created_at)) = ?
                 GROUP BY media",
                [1 => $tahun]
            );
            foreach ($rows as $r) {
                $key = $r['media'] ?? 'surat';
                if (!isset($labelMap[$key])) {
                    continue;
                }
                $lbl = $labelMap[$key];
                $agg[$lbl] = ($agg[$lbl] ?? 0) + (int)$r['total'];
            }
        } catch (\Exception $e) {}

        arsort($agg);
        $totalAll = array_sum($agg);
        $result = [];
        foreach ($agg as $lbl => $cnt) {
            $result[] = [
                'label' => $lbl,
                'total' => $cnt,
                'pct'   => $totalAll > 0 ? round(($cnt / $totalAll) * 100, 1) : 0,
                'color' => $colorMap[$lbl] ?? '#64748b',
            ];
        }
        return $result;
    }

    /**
     * Data lengkap Order untuk tabel Eksplorasi & Pencarian Executive/Audit pada tahun terpilih
     */
    protected function getDaftarOrderEksplorasi(int $tahun): array {
        $sql = "SELECT o.id, o.nomor_order, o.nomor_permintaan, o.judul_kegiatan, o.jenis_layanan_opti,
                       o.media_permohonan, o.tanggal_masuk, o.tanggal_spm_mulai, o.tanggal_deadline_spm,
                       o.laporan_akhir_selesai_at, o.status, o.status_pelaksanaan, o.status_keuangan,
                       o.estimasi_biaya,
                       b.status_bast, b.updated_at AS bast_updated_at,
                       COALESCE(NULLIF(TRIM(CONCAT(COALESCE(c.pt_cv, ''), ' ', COALESCE(c.nmcustomer, ''))), ''), 'Pelanggan') AS nama_perusahaan,
                       COALESCE((
                           SELECT SUM(p.jumlah) FROM opti_pembayaran p
                           WHERE p.order_id = o.id
                             AND p.status_verifikasi = 'terverifikasi'
                             AND COALESCE(p.is_kesanggupan_bayar, 0) = 0
                       ), 0) AS total_terbayar
                FROM order_layanan o
                LEFT JOIN sil2020.tb_customer c ON c.id_customer = o.id_customer
                LEFT JOIN opti_bast b ON b.order_id = o.id
                WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
                ORDER BY o.tanggal_masuk DESC, o.id DESC";
        try {
            $rows = $this->db->exec($sql, [1 => $tahun]) ?: [];
            $today = date('Y-m-d');
            foreach ($rows as &$r) {
                $isSelesai = ($r['status'] === 'selesai' || $r['status_pelaksanaan'] === 'laporan_selesai' || ($r['status_bast'] ?? '') === 'selesai');
                $isDitolak = in_array($r['status'] ?? '', ['ditolak', 'batal'], true);
                $deadline = !empty($r['tanggal_deadline_spm']) ? substr((string)$r['tanggal_deadline_spm'], 0, 10) : '';
                $tglSelesai = !empty($r['laporan_akhir_selesai_at'])
                    ? substr((string)$r['laporan_akhir_selesai_at'], 0, 10)
                    : (!empty($r['bast_updated_at']) ? substr((string)$r['bast_updated_at'], 0, 10) : $today);

                $isTerlambat = false;
                $hariTelat = 0;
                if (!$isDitolak && $deadline !== '') {
                    $refDate = $isSelesai ? $tglSelesai : $today;
                    if ($refDate > $deadline) {
                        $isTerlambat = true;
                        $hariTelat = (int)floor((strtotime($refDate) - strtotime($deadline)) / 86400);
                    }
                }

                $r['is_selesai'] = $isSelesai;
                $r['is_ditolak'] = $isDitolak;
                $r['is_terlambat'] = $isTerlambat;
                $r['hari_terlambat'] = $hariTelat;
                $r['sla_key'] = $isDitolak ? 'ditolak' : ($isTerlambat ? 'terlambat' : ($isSelesai ? 'selesai' : 'tepat_waktu'));
                $mediaRaw = strtolower(trim((string)($r['media_permohonan'] ?: 'surat')));
                if ($mediaRaw === 'surat_resmi') $mediaRaw = 'surat';
                $r['media_key'] = $mediaRaw;
            }
            unset($r);
            return $rows;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Total nilai kontrak / penawaran (fallback estimasi biaya) untuk order aktif & selesai pada tahun terpilih
     */
    protected function sumNilaiKontrakTahun(int $tahun): float {
        $sql = "SELECT COALESCE(SUM(
                    COALESCE(NULLIF(sp.nominal_penawaran, 0), NULLIF(o.estimasi_biaya, 0), 0)
                ), 0) AS total
                FROM order_layanan o
                LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                    SELECT id FROM tb_surat_penawaran
                    WHERE order_id = o.id
                    ORDER BY (status != 'draft' AND status_respon_klien = 'deal') DESC, id DESC
                    LIMIT 1
                )
                WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
                  AND COALESCE(o.status, '') NOT IN ('batal', 'ditolak')";
        try {
            $rows = $this->db->exec($sql, [1 => $tahun]);
            return (float)($rows[0]['total'] ?? 0);
        } catch (\Exception $e) {
            return 0.0;
        }
    }

    /**
     * Daftar rincian pembayaran per order (Lunas vs Belum Lunas) pada tahun terpilih
     */
    protected function getDaftarPembayaranTahun(int $tahun): array {
        $sql = "SELECT o.id, o.nomor_order, o.nomor_permintaan, o.judul_kegiatan,
                       o.jenis_layanan_opti, o.tanggal_masuk, o.status_keuangan,
                       COALESCE(NULLIF(TRIM(CONCAT(COALESCE(c.pt_cv, ''), ' ', COALESCE(c.nmcustomer, ''))), ''), 'Pelanggan') AS nama_perusahaan,
                       COALESCE(NULLIF(sp.nominal_penawaran, 0), NULLIF(o.estimasi_biaya, 0), 0) AS nilai_kontrak,
                       COALESCE(pay_agg.total_bayar, 0) AS total_bayar
                FROM order_layanan o
                LEFT JOIN sil2020.tb_customer c ON c.id_customer = o.id_customer
                LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                    SELECT id FROM tb_surat_penawaran
                    WHERE order_id = o.id
                    ORDER BY (status != 'draft' AND status_respon_klien = 'deal') DESC, id DESC
                    LIMIT 1
                )
                LEFT JOIN (
                    SELECT order_id, SUM(jumlah) AS total_bayar
                    FROM opti_pembayaran
                    WHERE status_verifikasi = 'terverifikasi'
                      AND COALESCE(is_kesanggupan_bayar, 0) = 0
                    GROUP BY order_id
                ) pay_agg ON pay_agg.order_id = o.id
                WHERE YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = ?
                  AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan')
                  AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')
                ORDER BY o.tanggal_masuk DESC, o.id DESC";
        try {
            $rows = $this->db->exec($sql, [1 => $tahun]) ?: [];
            foreach ($rows as &$r) {
                $kontrak = (float)($r['nilai_kontrak'] ?? 0);
                $bayar   = (float)($r['total_bayar'] ?? 0);
                $sisa    = max(0.0, $kontrak - $bayar);
                $isLunas = (($r['status_keuangan'] ?? '') === 'lunas') || ($kontrak > 0 && $bayar >= $kontrak);
                if ($isLunas) {
                    $sisa = 0.0;
                }
                $r['nilai_kontrak'] = $kontrak;
                $r['total_bayar']   = $bayar;
                $r['sisa_bayar']    = $sisa;
                $r['is_lunas']      = $isLunas;
                $r['pay_state']     = $isLunas ? 'lunas' : ($bayar > 0 ? 'sebagian' : 'belum');
            }
            unset($r);
            // Urutkan yang belum lunas di atas agar langsung terlihat oleh pimpinan/keuangan
            usort($rows, function ($a, $b) {
                if ($a['is_lunas'] !== $b['is_lunas']) {
                    return $a['is_lunas'] ? 1 : -1;
                }
                if ($a['sisa_bayar'] !== $b['sisa_bayar']) {
                    return $b['sisa_bayar'] <=> $a['sisa_bayar'];
                }
                return strcmp((string)($b['tanggal_masuk'] ?? ''), (string)($a['tanggal_masuk'] ?? ''));
            });
            return $rows;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * AJAX Route: GET /dashboard/cek-perusahaan
     * Daftar & cek status order khusus Pelanggan OPTI (id_layanan_optimalisasi = 1 atau pernah order OPTI)
     * termasuk yang 0 order pada tahun & bulan tertentu.
     */
    public function cekPerusahaan($f3) {
        $this->requireAuth();
        $isExportCsv = (strtolower(trim((string)($f3->get('GET.export') ?? ''))) === 'csv');
        if (!$isExportCsv) {
            header('Content-Type: application/json; charset=utf-8');
        }

        $currentYear = (int)date('Y');
        $tahunParam  = (int)($f3->get('GET.tahun') ?? $currentYear);
        $tahun       = ($tahunParam >= 2020 && $tahunParam <= $currentYear + 2) ? $tahunParam : $currentYear;

        $bulanParam  = (int)($f3->get('GET.bulan') ?? 0);
        $bulan       = ($bulanParam >= 1 && $bulanParam <= 12) ? $bulanParam : 0;

        $q           = trim((string)($f3->get('GET.q') ?? ''));
        $status      = strtolower(trim((string)($f3->get('GET.status') ?? 'all')));
        if (!in_array($status, ['all', 'sudah', 'belum'], true)) {
            $status = 'all';
        }
        $divisi      = strtolower(trim((string)($f3->get('GET.divisi') ?? '')));
        if (!in_array($divisi, ['', 'selulosa', 'lingkungan'], true)) {
            $divisi = '';
        }

        $page    = max(1, (int)($f3->get('GET.page') ?? 1));
        $perPage = 10;
        $offset  = ($page - 1) * $perPage;

        $periodCond = "YEAR(COALESCE(o.tanggal_masuk, o.created_at)) = :tahun";
        $params = [':tahun' => $tahun];
        if ($bulan > 0) {
            $periodCond .= " AND MONTH(COALESCE(o.tanggal_masuk, o.created_at)) = :bulan";
            $params[':bulan'] = $bulan;
        }
        if ($divisi !== '') {
            $periodCond .= " AND o.jenis_layanan_opti = :divisi";
            $params[':divisi'] = $divisi;
        }

        $whereParts = [
            "TRIM(COALESCE(c.nmcustomer, '')) != ''",
            "(c.id_layanan_optimalisasi = 1 OR COALESCE(ord_p.total_order, 0) > 0 OR COALESCE(ord_all.total_all_time, 0) > 0)"
        ];
        if ($q !== '') {
            $whereParts[] = "(CONCAT(COALESCE(c.pt_cv, ''), ' ', COALESCE(c.nmcustomer, '')) LIKE :kw OR COALESCE(c.nmcustomer, '') LIKE :kw2)";
            $params[':kw']  = '%' . $q . '%';
            $params[':kw2'] = '%' . $q . '%';
        }
        if ($status === 'sudah') {
            $whereParts[] = "COALESCE(ord_p.total_order, 0) > 0";
        } elseif ($status === 'belum') {
            $whereParts[] = "COALESCE(ord_p.total_order, 0) = 0";
        } elseif ($divisi !== '') {
            // Jika filter divisi dipilih pada tab Semua, tampilkan yang memiliki order pada divisi tersebut
            $whereParts[] = "COALESCE(ord_p.total_order, 0) > 0";
        }
        $whereSql = implode(' AND ', $whereParts);

        $joinPeriod = "LEFT JOIN (
            SELECT o.id_customer,
                   COUNT(DISTINCT o.id) AS total_order,
                   COUNT(DISTINCT CASE WHEN o.jenis_layanan_opti = 'selulosa' THEN o.id END) AS order_selulosa,
                   COUNT(DISTINCT CASE WHEN o.jenis_layanan_opti = 'lingkungan' THEN o.id END) AS order_lingkungan,
                   COALESCE(SUM(CASE WHEN pay_agg.total_bayar IS NOT NULL THEN pay_agg.total_bayar ELSE 0 END), 0) AS total_bayar,
                   MAX(COALESCE(o.tanggal_masuk, o.created_at)) AS terakhir_periode
            FROM order_layanan o
            LEFT JOIN (
                SELECT order_id, SUM(jumlah) AS total_bayar
                FROM opti_pembayaran
                WHERE status_verifikasi = 'terverifikasi'
                  AND COALESCE(is_kesanggupan_bayar, 0) = 0
                GROUP BY order_id
            ) pay_agg ON pay_agg.order_id = o.id
            WHERE {$periodCond}
              AND o.id_customer > 0
              AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan')
              AND COALESCE(o.status, '') NOT IN ('ditolak', 'batal')
            GROUP BY o.id_customer
        ) ord_p ON ord_p.id_customer = c.id_customer";

        $joinAllTime = "LEFT JOIN (
            SELECT o2.id_customer,
                   COUNT(DISTINCT o2.id) AS total_all_time,
                   MAX(COALESCE(o2.tanggal_masuk, o2.created_at)) AS terakhir_semua
            FROM order_layanan o2
            WHERE o2.id_customer > 0
              AND o2.jenis_layanan_opti IN ('selulosa', 'lingkungan')
              AND COALESCE(o2.status, '') NOT IN ('ditolak', 'batal')
            GROUP BY o2.id_customer
        ) ord_all ON ord_all.id_customer = c.id_customer";

        try {
            $limitSql = '';
            if (!$isExportCsv) {
                $cntRows = $this->db->exec(
                    "SELECT COUNT(*) AS total
                     FROM sil2020.tb_customer c
                     {$joinPeriod}
                     {$joinAllTime}
                     WHERE {$whereSql}",
                    $params
                );
                $total = (int)($cntRows[0]['total'] ?? 0);
                $totalPages = max(1, (int)ceil($total / $perPage));
                if ($page > $totalPages) {
                    $page = $totalPages;
                    $offset = ($page - 1) * $perPage;
                }
                $limitSql = "LIMIT {$perPage} OFFSET {$offset}";
            }

            $rows = $this->db->exec(
                "SELECT c.id_customer,
                        CASE
                            WHEN UPPER(TRIM(COALESCE(c.nmcustomer, ''))) LIKE 'PT %'
                              OR UPPER(TRIM(COALESCE(c.nmcustomer, ''))) LIKE 'PT.%'
                              OR UPPER(TRIM(COALESCE(c.nmcustomer, ''))) LIKE 'CV %'
                              OR UPPER(TRIM(COALESCE(c.nmcustomer, ''))) LIKE 'CV.%'
                              OR TRIM(COALESCE(c.pt_cv, '')) = ''
                            THEN TRIM(COALESCE(c.nmcustomer, ''))
                            ELSE TRIM(CONCAT(c.pt_cv, ' ', COALESCE(c.nmcustomer, '')))
                        END AS nama_perusahaan,
                        COALESCE(ord_p.total_order, 0) AS total_order,
                        COALESCE(ord_p.order_selulosa, 0) AS order_selulosa,
                        COALESCE(ord_p.order_lingkungan, 0) AS order_lingkungan,
                        COALESCE(ord_p.total_bayar, 0) AS total_bayar,
                        ord_p.terakhir_periode,
                        COALESCE(ord_all.total_all_time, 0) AS total_all_time,
                        ord_all.terakhir_semua
                 FROM sil2020.tb_customer c
                 {$joinPeriod}
                 {$joinAllTime}
                 WHERE {$whereSql}
                 ORDER BY COALESCE(ord_p.total_order, 0) DESC,
                          COALESCE(ord_p.total_bayar, 0) DESC,
                          (ord_all.terakhir_semua IS NOT NULL) DESC,
                          ord_all.terakhir_semua DESC,
                          nama_perusahaan ASC
                 {$limitSql}",
                $params
            ) ?: [];

            if ($isExportCsv) {
                $suffix = '';
                if ($bulan > 0) $suffix .= '_Bln' . str_pad((string)$bulan, 2, '0', STR_PAD_LEFT);
                if ($divisi !== '') $suffix .= '_' . $divisi;
                if ($status !== 'all') $suffix .= '_' . $status;
                $filename = 'Pelanggan_OPTI_' . $tahun . $suffix . '.csv';

                while (ob_get_level()) { ob_end_clean(); }
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                echo "\xEF\xBB\xBF";
                $out = fopen('php://output', 'w');
                fputcsv($out, ['No', 'Nama Perusahaan / Instansi', 'Status Order', 'Total Order', 'Selulosa', 'Lingkungan', 'Terbayar (Rp)', 'Terakhir Order']);
                $no = 1;
                foreach ($rows as $r) {
                    $totOrd = (int)$r['total_order'];
                    $terakhir = !empty($r['terakhir_periode'])
                        ? '="' . date('d/m/Y', strtotime($r['terakhir_periode'])) . '"'
                        : (!empty($r['terakhir_semua']) ? date('d/m/Y', strtotime($r['terakhir_semua'])) . ' (tahun lain)' : 'Belum pernah order');
                    fputcsv($out, [
                        $no++,
                        (string)$r['nama_perusahaan'],
                        $totOrd > 0 ? 'Sudah Order' : 'Belum Order',
                        $totOrd,
                        (int)$r['order_selulosa'],
                        (int)$r['order_lingkungan'],
                        (int)round((float)$r['total_bayar']),
                        $terakhir,
                    ]);
                }
                fclose($out);
                exit;
            }

            $formatted = [];
            foreach ($rows as $r) {
                $terakhir = !empty($r['terakhir_semua']) ? date('d/m/Y', strtotime($r['terakhir_semua'])) : '';
                $formatted[] = [
                    'id_customer'      => (int)$r['id_customer'],
                    'nama_perusahaan'  => (string)$r['nama_perusahaan'],
                    'total_order'      => (int)$r['total_order'],
                    'order_selulosa'   => (int)$r['order_selulosa'],
                    'order_lingkungan' => (int)$r['order_lingkungan'],
                    'total_bayar'      => (float)$r['total_bayar'],
                    'total_all_time'   => (int)$r['total_all_time'],
                    'terakhir_semua'   => $terakhir,
                ];
            }

            echo json_encode([
                'ok'          => true,
                'tahun'       => $tahun,
                'bulan'       => $bulan,
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => $totalPages,
                'rows'        => $formatted,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            echo json_encode([
                'ok'    => false,
                'error' => 'Gagal memuat data perusahaan.',
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    protected function safeCount($sql, $params) {
        try {
            $rows = $this->db->exec($sql, $params);
            return (int)($rows[0]['total'] ?? 0);
        } catch (\Exception $e) {
            return 0;
        }
    }
}
