<?php
/**
 * PoHumasController -- Daftar PO untuk Humas.
 *
 * Humas HANYA melihat & memverifikasi PO (bahan acuan pembuatan Kontrak). PO yang sudah dikirim
 * (status terkirim / disetujui_mitra / disetujui) otomatis masuk ke halaman ini, barengan dengan alur
 * Tim Mitra -- verifikasi Humas TIDAK mengubah status PO dan tidak mempengaruhi alur Tim Mitra / Keuangan.
 *
 * Halaman punya 3 tab (data dikirim ke view sebagai JSON; filter bulan/tahun/baca dikerjakan di sisi browser):
 *   - "Daftar PO Baru"      -> PO terkirim yang belum diverifikasi Humas (verifikasi_humas_at IS NULL). Filter: baca, bulan, tahun.
 *   - "Sudah Diverifikasi"  -> PO yang sudah diverifikasi (default bulan berjalan, filter bulan/tahun).
 *   - "PO Selesai"          -> PO yang sudah divalidasi PPK BLU (validasi_keuangan_at terisi; default bulan berjalan). Filter: baca, bulan, tahun.
 *
 * Tiap PO punya "Map Kendali" (form F.PJT-12-03/1) yang tanggalnya otomatis dari database:
 * Nomor & judul kegiatan di Map Kendali diambil dari PO; "Disiapkan Oleh" = Tim Kerja OPTI Lingkungan/Selulosa sesuai layanan.
 *   - PROPOSAL                 : opti_proposal_riset.disetujui_ketua_at (proposal terbaru order itu; jam tidak ditampilkan)
 *   - PETUNJUK OPERASIONAL
 *       Adm KS & Humas         : po_kegiatan.verifikasi_humas_at (tanggal PO diverifikasi Humas; kosong sebelum diverifikasi)
 *       Tim Mitra Industri     : po_kegiatan.tervalidasi_mitra_at
 *       PPK BLU                : po_kegiatan.validasi_keuangan_at
 *       Ka. BBSPJIS            : kosong
 *   - KONTRAK & DISTRIBUSI     : kosong
 *
 * Kolom baru di po_kegiatan (dibuat otomatis kalau belum ada, self-healing): verifikasi_humas_at,
 * verifikasi_humas_by, catatan_humas, humas_dibaca_at (penanda "sudah dibaca Humas": baris tebal + titik biru).
 * PO Sertifikasi yang sudah disetujui Ketua Tim Sertifikasi ikut tampil di daftar yang sama (layanan = 'sertifikasi'); dokumennya dibuka lewat
 * preview PO Sertifikasi, bukan preview PO OPTI.
 *
 *   GET  /po-humas                      daftar (2 tab)
 *   POST /po-humas/@id/baca             catat waktu PO pertama kali dibuka Humas
 *   POST /po-humas/@id/verifikasi       verifikasi PO (+ catatan opsional)
 *   GET  /po-humas/@id/berkas           JSON panel samping: nilai kontrak, surat kesanggupan bayar, bukti pembayaran per termin, riwayat sistem (tab Alur)
 *
 * AKSES: Superadmin dan role 'humas' (Sub Tim Humas) -- lihat izinAkses() dan menu sidebar (layout.html).
 * Kompatibel PHP 7.2.
 */
class PoHumasController extends Controller {

    /** Status PO yang sudah dikirim ke Mitra (dan ke Humas). */
    const STATUS_TERKIRIM = "('terkirim','disetujui_mitra','disetujui')";

    /** Superadmin, role 'humas' (Sub Tim Humas), dan 'admin_kontrak'. */
    protected function izinAkses() {
        return $this->isSuperadmin() || in_array($this->getUserRole(), ['humas', 'admin_kontrak'], true);
    }

    protected function izinkan($json = false) {
        $this->requireAuth();
        if ($this->izinAkses()) {
            // kolom po_kegiatan.layanan dipakai membedakan PO OPTI dan PO Sertifikasi (aman dipanggil berulang)
            try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
            return;
        }
        if ($json) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses ke halaman ini.'], 403); }
        $this->setFlashError('Halaman Daftar PO Humas hanya bisa diakses Sub Tim Humas dan Superadmin.');
        $this->f3->reroute('/dashboard');
        exit;
    }

    
    /* ============================================================
     * HALAMAN
     * ============================================================ */

    /** GET /po-humas */
    public function index($f3) {
        $this->izinkan();
        $skemaOk = $this->pastikanKolom();

        $baru = [];
        $selesai = [];
        $errorMessage = $skemaOk ? null : 'Kolom verifikasi Humas belum bisa dibuat otomatis di tabel po_kegiatan (izin ALTER database kurang). Jalankan: ALTER TABLE po_kegiatan ADD COLUMN verifikasi_humas_at DATETIME NULL, ADD COLUMN verifikasi_humas_by INT UNSIGNED NULL, ADD COLUMN catatan_humas TEXT NULL;';

        if ($skemaOk) {
            try {
                $rows = $this->db->exec(
                    "SELECT p.id, p.order_id, p.nomor_po, p.status, p.created_at, p.updated_at,
                            p.tervalidasi_mitra_at, p.validasi_keuangan_at, 
                            " . $this->kolomPpk() . ",
                            " . $this->kolomBacaHilir() . "
                            " . $this->kolomKontrak() . "
                            p.verifikasi_humas_at, p.catatan_humas, " . $this->kolomCatatanMitra() . " AS catatan_tim_mitra,
                            p.humas_dibaca_at, p.disposisi_humas_at,
                            p.created_at AS dibuat_at, p.dikirim_at AS kirim_at, p.reviewed_at AS katim_baca_at, p.disetujui_at,
                            o.ketua_pelaksana_id, o.nomor_order, " . $this->kolomJudul() . " AS judul_po, o.jenis_layanan_opti,
                            c.nmcustomer, c.pt_cv,
                            " . $this->kolomProposal() . " AS tgl_proposal
                     FROM po_kegiatan p
                     JOIN order_layanan o ON o.id = p.order_id
                     JOIN tb_customer c ON c.id_customer = o.id_customer
                     WHERE p.status IN " . self::STATUS_TERKIRIM . " AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NOT NULL" . \PoSchema::bukanSertifikasi('p') . "
                     ORDER BY p.updated_at DESC, p.id DESC"
                );
            } catch (\Exception $e) {
                $rows = [];
                $errorMessage = 'Gagal memuat daftar: ' . $e->getMessage();
            }

            $katim = $this->katimPerDivisi();
            $ids = array_values($katim);
            foreach ($rows as $r) { $ids[] = $r['ketua_pelaksana_id']; }
            $peta = $this->petaNamaUser($ids);

            foreach ($rows as $r) {
                $div = (string) ($r['jenis_layanan_opti'] ?? '');
                $idp = (int) ($r['ketua_pelaksana_id'] ?? 0);
                $idk = isset($katim[$div]) ? (int) $katim[$div] : 0;
                $r['nama_pembuat'] = isset($peta[$idp]) ? $peta[$idp] : '';
                $r['nama_katim']   = isset($peta[$idk]) ? $peta[$idk] : '';
                $item = $this->petakan($r);
                if ($item['diverifikasi']) { $selesai[] = $item; } else { $baru[] = $item; }
            }
            // PO Sertifikasi yang sudah disetujui Ketua Tim Sertifikasi: digabung ke daftar yang sama
            $barisSert = $this->barisSertifikasi();
            foreach ($barisSert as $r) {
                $item = $this->petakan($r);
                if ($item['diverifikasi']) { $selesai[] = $item; } else { $baru[] = $item; }
            }
            // Humas tidak lagi memakai halaman ini untuk PO OPTI (dibaca lewat menu PKS). Tanpa PO Sertifikasi, buka langsung ke daftar PKS.
            // Mode embed (panel Lihat PO di detail order) tetap memakai halaman ini.
            if ((string) $f3->get('GET.embed') === '' && (string) $this->getUserRole() === 'humas' && empty($barisSert)) {
                $f3->reroute('/pks');
                return;
            }
            // yang sudah diverifikasi: terbaru di atas berdasarkan waktu verifikasi
            usort($selesai, function ($a, $b) { return strcmp((string) $b['tgl_verifikasi'], (string) $a['tgl_verifikasi']); });
        }

        $f3->set('daftar_baru_json', json_encode($baru, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('daftar_selesai_json', json_encode($selesai, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('bulan_ini', (int) date('n'));
        $f3->set('tahun_ini', (int) date('Y'));
        $f3->set('error_message', $errorMessage);
        $tabAwal = (string) $f3->get('GET.tab');   // tautan notifikasi "PO menunggu dibuatkan kontrak" -> /po-humas?tab=kontrak
        $f3->set('tab_awal', in_array($tabAwal, ['kontrak'], true) ? $tabAwal : '');
        $this->render('humas/daftar_po.html', 'Daftar PO Humas', 'po_humas');
    }

    /**
     * GET /po-humas/arsip -- Arsip PO untuk Humas (hanya lihat): PO yang sudah lolos Tim Mitra (berjalan di PPK BLU / Kepala Balai) sampai yang sudah disetujui, dengan tombol Berkas PO dan Berkas PO Ditandatangani.
     * Isi: PO OPTI (Selulosa / Lingkungan) + PO layanan (Pengujian, Kalibrasi, Pendampingan Teknis, Konsultansi, Inspeksi, Uji Profisiensi).
     * PO Sertifikasi tidak ikut (datanya di database lain, dan punya halaman Daftar PO sendiri). Semua data dikirim ke halaman, penyaringan di browser.
     * Tidak ada tindakan di halaman ini: hanya melihat dan mengunduh.
     */
    public function arsip($f3) {
        $this->izinkan();
        $items = [];
        $errorMessage = null;
        $base = (string) $f3->get('BASE');
        try { \PoPengujian::pastikan($this->db); } catch (\Throwable $e) {}

        $adaFile = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE 'po_ttd_file'");
        $kolomTtd = !empty($adaFile) ? 'p.po_ttd_file' : "'' AS po_ttd_file";
        foreach (['po_ttd_at', 'po_ttd_oleh_nama'] as $k) {
            $ada = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE '" . $k . "'");
            $kolomTtd .= ', ' . (!empty($ada) ? 'p.' . $k : 'NULL') . ' AS ' . $k;
        }
        $bukanSert = \PoSchema::bukanSertifikasi('p');
        $hanyaOpti = ($bukanSert === '') ? '' : " AND (p.layanan IS NULL OR p.layanan LIKE 'opti-%')";   // PO layanan (Pengujian dst.) diambil terpisah di bawah

        // Status PO (hanya ditampilkan di tab Semua). Istilahnya sama dengan kolom Status Alur di Daftar PO.
        $statusPo = function (array $r) {
            $w = function ($v) { return !empty($v) && strpos((string) $v, '0000-00-00') !== 0; };
            if (!empty($r['po_aktif'])) {
                if (!empty($r['order_selesai'])) { return ['Order Selesai', 'Order telah selesai', 'slate']; }
                if ($w($r['kontrak_dibuat_at'] ?? '')) { return ['PO Aktif', 'PKS telah dibuat', 'emerald']; }
                if (trim((string) ($r['po_ttd_file'] ?? '')) !== '' || $w($r['po_ttd_at'] ?? '')) { return ['PO Aktif', 'PO sudah ditandatangani', 'emerald']; }
                return ['PO Aktif', 'Menunggu PKS', 'emerald'];
            }
            $ps = (string) ($r['ppk_status'] ?? '');
            $mk = ((string) ($r['minta_dari'] ?? '') === 'kabalai');
            $ket = function ($pemegang) { return 'Pemegang: ' . $pemegang; };
            $sr = (string) ($r['status_review'] ?? '');
            // tahap awal: PO baru dikirim PIC PO, masih di Ketua Tim (belum disetujui)
            if (!empty($r['umum'])) {   // layanan bertab status umum (Kalibrasi, Pendampingan, Uji Profisiensi, Inspeksi): tidak ada review Ketua Tim
                if ((string) ($r['po_status'] ?? '') === 'disetujui_mitra') { return ['Verifikasi PPK BLU', $ket('PPK BLU'), 'blue']; }
                return ['Sedang berjalan', 'PO sudah dikirim', 'blue'];
            }
            if ($sr === 'perlu_revisi') { return ['Perlu revisi PO', $ket('Ketua Pelaksana'), 'rose']; }
            if ($sr === 'direvisi') { return ['Revisi menunggu review', $ket('Ketua Tim'), 'amber']; }
            if ($sr !== 'disetujui') { return ['Review Ketua Tim', $ket('Ketua Tim'), 'amber']; }
            if (!empty($r['ajuan_id'])) {
                if ($ps === 'minta') { return ['PPK BLU meminta revisi ajuan perbaikan', $ket('Ketua Tim'), 'rose']; }
                if ($ps === 'katim_kerja') { return ['Ajuan perbaikan dikerjakan', $ket('Ketua Tim'), 'rose']; }
                if ($ps === 'ketupel_kerja') { return ['Ajuan perbaikan dikerjakan', $ket('Ketua Pelaksana'), 'rose']; }
                if ($ps === 'katim_review') { return ['Review hasil revisi ajuan perbaikan', $ket('Ketua Tim'), 'rose']; }
                return ['Ajuan menunggu keputusan PPK BLU', $ket('PPK BLU'), 'blue'];
            }
            if ($ps === 'minta') { return [$mk ? 'Kepala Balai meminta revisi' : 'PPK BLU meminta revisi', $ket('Ketua Tim'), 'rose']; }
            if ($ps === 'katim_kerja') { return [$mk ? 'Revisi Kepala Balai dikerjakan' : 'Revisi PPK BLU dikerjakan', $ket('Ketua Tim'), 'rose']; }
            if ($ps === 'ketupel_kerja') { return [$mk ? 'Revisi Kepala Balai dikerjakan' : 'Revisi PPK BLU dikerjakan', $ket('Ketua Pelaksana'), 'rose']; }
            if ($ps === 'katim_review') { return [$mk ? 'Review hasil revisi Kepala Balai' : 'Review hasil revisi PPK BLU', $ket('Ketua Tim'), 'rose']; }
            if ($ps === 'kabalai') { return ['Verifikasi Kepala Balai', $ket('Kepala Balai'), 'blue']; }
            if ($w($r['verif_mitra_at'] ?? '')) { return ['Verifikasi PPK BLU', $ket('PPK BLU'), 'blue']; }
            return ['Verifikasi Tim Mitra', $ket('Tim Mitra'), 'blue'];
        };

        // satu baris arsip; tgl_acuan = tanggal PO disetujui PPK BLU (cadangan: tanggal PO / tanggal dibuat)
        $susun = function (array $r, $label, $mitra, $order, $urlPo, $urlPoDl) use ($base, $statusPo) {
            $tgl = (string) $r['tgl_acuan'];
            $ts = $tgl !== '' ? strtotime($tgl) : false;
            $adaTtd = trim((string) ($r['po_ttd_file'] ?? '')) !== '';
            $tsTtd = !empty($r['po_ttd_at']) ? strtotime((string) $r['po_ttd_at']) : false;
            $sp = $statusPo($r);
            return [
                'id'        => (int) $r['id'],
                'nomor'     => (string) $r['nomor_po'],
                'order'     => (string) $order,
                'mitra'     => (string) $mitra,
                'judul'     => (string) $r['judul_po'],
                'layanan'   => (string) $label,
                'tgl'       => $ts ? date('Y-m-d', $ts) : '',
                'tgl_fmt'   => $ts ? date('d/m/Y', $ts) : '-',
                'tab'       => empty($r['po_aktif']) ? 'berjalan' : (!empty($r['order_selesai']) ? 'order' : 'po'),   // berjalan = belum beres di PPK BLU / Kepala Balai (atau sedang direvisi); po = sudah disetujui; order = sudah disetujui dan ordernya selesai (PO layanan lain tidak punya Laporan Akhir, jadi tidak masuk 'order')
                'status'    => $sp[0],
                'ket'       => $sp[1],
                'kelas'     => $sp[2],
                'slide'     => false,   // true = "Lihat PO" membuka slide kanan Daftar PO (khusus PO OPTI)
                'ttd'       => $adaTtd,
                'ttd_fmt'   => ($adaTtd && $tsTtd) ? date('d/m/Y', $tsTtd) : '',
                'url_po'    => (string) $urlPo,
                'url_po_dl' => (string) $urlPoDl,
                'url_ttd'   => $adaTtd ? $base . '/po-humas/' . (int) $r['id'] . '/po-ttd' : '',
                'url_ttd_dl'=> $adaTtd ? $base . '/po-humas/' . (int) $r['id'] . '/po-ttd?unduh=1' : '',
            ];
        };

        // 1) PO OPTI (Selulosa / Lingkungan). Aturan tab sama dengan Daftar PO: Sedang Berjalan = belum disetujui PPK BLU (atau sedang direvisi / diajukan perbaikan),
        //    PO Selesai = sudah disetujui PPK BLU, PO Order Selesai = sudah disetujui dan order sudah diselesaikan Ketua Tim (Laporan Akhir selesai) atau ditutup lewat BAST.
        $kolomPo = [];
        foreach ($this->safeExec("SHOW COLUMNS FROM po_kegiatan") as $rk) { $kolomPo[strtolower((string) $rk['Field'])] = true; }
        $kondRevisi = "(COALESCE(p.status_review, '') = 'perlu_revisi'"
            . (isset($kolomPo['ppk_status']) ? " OR COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'ketupel_kerja', 'katim_review')" : "")
            . (isset($kolomPo['ajuan_id']) ? " OR p.ajuan_id IS NOT NULL" : "") . ")";
        $kondDisetujui = "(p.validasi_keuangan_at IS NOT NULL OR p.status = 'disetujui')";
        // kolom pembantu status PO (kolom opsional dicek dulu supaya query tidak gagal di database yang belum punya kolomnya)
        $kolStatus = "p.tervalidasi_mitra_at AS verif_mitra_at, " . (isset($kolomPo['ppk_status']) ? 'p.ppk_status' : 'NULL') . " AS ppk_status, "
            . (isset($kolomPo['ajuan_id']) ? 'p.ajuan_id' : 'NULL') . " AS ajuan_id, " . (isset($kolomPo['minta_dari']) ? 'p.minta_dari' : 'NULL') . " AS minta_dari, "
            . (isset($kolomPo['kontrak_dibuat_at']) ? 'p.kontrak_dibuat_at' : 'NULL') . " AS kontrak_dibuat_at, ";
        $kolDikirim = isset($kolomPo['dikirim_at']) ? 'p.dikirim_at' : 'NULL';   // tanggal PO dikirim PIC PO (dipakai untuk PO yang belum disetujui)
        $adaLaporanAkhir = !empty($this->safeExec("SHOW COLUMNS FROM order_layanan LIKE 'laporan_akhir_selesai_at'"));
        $kondSelesai = $adaLaporanAkhir ? "(o.laporan_akhir_selesai_at IS NOT NULL OR COALESCE(o.status, '') = 'selesai')" : "(COALESCE(o.status, '') = 'selesai')";
        try {
            $rows = $this->db->exec(
                "SELECT p.id, p.nomor_po, COALESCE(p.validasi_keuangan_at, " . $kolDikirim . ", p.created_at) AS tgl_acuan, p.status AS po_status, p.status_review,
                        (CASE WHEN " . $kondDisetujui . " AND NOT " . $kondRevisi . " THEN 1 ELSE 0 END) AS po_aktif,
                        (CASE WHEN " . $kondSelesai . " THEN 1 ELSE 0 END) AS order_selesai, " . $kolStatus . $kolomTtd . ",
                        o.nomor_order, " . $this->kolomJudul() . " AS judul_po, o.jenis_layanan_opti, c.nmcustomer, c.pt_cv
                 FROM po_kegiatan p
                 JOIN order_layanan o ON o.id = p.order_id
                 JOIN tb_customer c ON c.id_customer = o.id_customer
                 WHERE p.status IN " . self::STATUS_TERKIRIM . $bukanSert . $hanyaOpti . "
                 ORDER BY COALESCE(p.validasi_keuangan_at, " . $kolDikirim . ", p.created_at) DESC, p.id DESC"
            );
        } catch (\Exception $e) {
            $rows = [];
            $errorMessage = 'Gagal memuat arsip PO: ' . $e->getMessage();
        }
        foreach ($rows as $r) {
            $div = trim((string) ($r['jenis_layanan_opti'] ?? ''));
            $it = $susun($r, $div !== '' ? ucfirst(strtolower($div)) : 'OPTI', $this->formatMitra($r['nmcustomer'], $r['pt_cv']), $r['nomor_order'],
                $base . '/po-kegiatan/' . (int) $r['id'] . '/cetak', $base . '/po-kegiatan/' . (int) $r['id'] . '/unduh');
            $it['slide'] = ((string) ($r['status_review'] ?? '') === 'disetujui');   // slide kanan Daftar PO hanya memuat PO yang sudah disetujui Ketua Tim; sebelum itu pakai dialog pratinjau PDF
            $items[] = $it;
        }

        // 2) PO layanan lain di po_kegiatan (Pengujian, Kalibrasi, Pendampingan Teknis, Konsultansi, Inspeksi, Uji Profisiensi). Disetujui = sudah diverifikasi PPK BLU. Yang belum disetujui masuk Sedang Berjalan sejak PO dikirim PIC PO (draf tidak ikut).
        $labelLayanan = ['pengujian' => 'Pengujian', 'kalibrasi' => 'Kalibrasi', 'pendampingan_teknis' => 'Pendampingan Teknis', 'konsultansi' => 'Konsultansi', 'inspeksi' => 'Inspeksi', 'uji_profesiensi' => 'Uji Profisiensi'];
        $segUrl = ['pengujian' => 'pengujian', 'kalibrasi' => 'kalibrasi', 'pendampingan_teknis' => 'pendampingan', 'uji_profesiensi' => 'uji-profisiensi', 'inspeksi' => 'inspeksi'];
        try {
            $rowsL = $this->db->exec(
                "SELECT p.id, p.layanan, p.nomor_po, p.nama_perusahaan, p.judul_kegiatan AS judul_po,
                        COALESCE(p.validasi_keuangan_at, p.tanggal_po, p.created_at) AS tgl_acuan, p.status AS po_status, p.status_review,
                        (CASE WHEN p.layanan = '" . \PoPengujian::LAYANAN . "' THEN 0 ELSE 1 END) AS umum,
                        (CASE WHEN p.validasi_keuangan_at IS NOT NULL OR p.status = 'disetujui' THEN 1 ELSE 0 END) AS po_aktif, " . (isset($kolomPo['ppk_status']) ? 'p.ppk_status' : 'NULL') . " AS ppk_status, p.tervalidasi_mitra_at AS verif_mitra_at, " . $kolomTtd . ",
                        s.nomor_surat, c.nmcustomer, c.pt_cv
                 FROM po_kegiatan p
                 LEFT JOIN tb_arsipsurat s ON p.layanan = 'pengujian' AND s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = s.id_customer
                 WHERE p.layanan IS NOT NULL AND p.layanan NOT LIKE 'opti-%' AND p.layanan <> '" . \PoSchema::SERTIFIKASI . "'
                   AND (p.validasi_keuangan_at IS NOT NULL OR p.status IN ('terkirim', 'disetujui_mitra', 'disetujui'))
                 ORDER BY COALESCE(p.validasi_keuangan_at, p.tanggal_po, p.created_at) DESC, p.id DESC"
            );
        } catch (\Throwable $e) {
            error_log('[Arsip PO Humas] gagal membaca PO layanan: ' . $e->getMessage());
            $rowsL = [];
            $errorMessage = ($errorMessage ? $errorMessage . ' ' : '') . 'Gagal memuat PO layanan (Pengujian, Kalibrasi, dst.): ' . $e->getMessage();
        }
        foreach ($rowsL as $r) {
            $slug = (string) $r['layanan'];
            $mitra = (trim((string) ($r['nmcustomer'] ?? '')) !== '' || trim((string) ($r['pt_cv'] ?? '')) !== '')
                ? $this->formatMitra($r['nmcustomer'], $r['pt_cv']) : trim((string) ($r['nama_perusahaan'] ?? ''));
            $label = isset($labelLayanan[$slug]) ? $labelLayanan[$slug] : ucfirst(str_replace('_', ' ', $slug));
            $urlPo = isset($segUrl[$slug]) ? $base . '/petunjuk-operasional/' . $segUrl[$slug] . '/' . (int) $r['id'] . '/lihat?embed=1' : '';
            $noSurat = trim((string) ($r['nomor_surat'] ?? ''));
            $it = $susun($r, $label, $mitra, $noSurat !== '' ? 'Surat ' . $noSurat : '', $urlPo, '');
            // data untuk slide kanan PO layanan (sama dengan slide di Daftar PO): alamat halaman lihat tanpa query, dan status efektif PO
            $it['kal'] = isset($segUrl[$slug]);
            $it['slug'] = $slug;
            $it['url_lihat'] = isset($segUrl[$slug]) ? $base . '/petunjuk-operasional/' . $segUrl[$slug] . '/' . (int) $r['id'] . '/lihat' : '';
            $it['status_po'] = !empty($r['po_aktif']) ? 'disetujui' : (in_array((string) ($r['po_status'] ?? ''), ['terkirim', 'disetujui_mitra'], true) ? (string) $r['po_status'] : 'terkirim');
            $items[] = $it;
        }

        usort($items, function ($a, $b) {
            $c = strcmp((string) $b['tgl'], (string) $a['tgl']);
            return $c !== 0 ? $c : ((int) $b['id'] - (int) $a['id']);
        });
        $f3->set('arsip_json', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('error_message', $errorMessage);
        $this->render('humas/arsip_po.html', 'Daftar PO', 'arsip_po_humas');
    }

    /** POST /po-humas/@id/verifikasi */
    public function verifikasi($f3, $params) {
        $this->izinkan(true);
        if (!$this->pastikanKolom()) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom verifikasi Humas belum tersedia di database.'], 500);
        }
        $id = (int) $params['id'];
        $rows = $this->safeExec(
            "SELECT p.id, p.status, p.status_review, p.verifikasi_humas_at, p.nomor_po, p.order_id FROM po_kegiatan p
             WHERE p.id = ? AND p.status IN " . self::STATUS_TERKIRIM . " AND p.status_review = 'disetujui'" . ($this->sertifikasi($id) ? '' : \PoSchema::bukanSertifikasi('p')) . " LIMIT 1",
            [1 => $id]
        );
        if (empty($rows)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan, belum dikirim, atau belum disetujui Ketua Tim.'], 404);
        }
        if (!$this->sertifikasi($id) && !empty($rows[0]['order_id'])) {
            $ordStatus = $this->safeExec("SELECT status FROM order_layanan WHERE id = ? LIMIT 1", [1 => (int) $rows[0]['order_id']]);
            if (!empty($ordStatus[0]) && strtolower(trim((string) $ordStatus[0]['status'])) === 'selesai' && !$this->canEditSubmittedData(true, (int) $rows[0]['order_id'])) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci.'], 422);
            }
        }
        if (!$this->sertifikasi($id)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Humas tidak lagi memverifikasi PO OPTI. PO langsung diteruskan ke Tim Mitra dan Humas hanya melihat.'], 422);
        }
        if (!empty($rows[0]['verifikasi_humas_at'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini sudah diverifikasi sebelumnya.'], 422);
        }

        $catatan = trim((string) $f3->get('POST.catatan'));
        $uid = (int) $this->getUserId();
        try {
            $this->db->exec(
                "UPDATE po_kegiatan SET verifikasi_humas_at = NOW(), verifikasi_humas_by = ?, catatan_humas = ?,
                        humas_dibaca_at = COALESCE(humas_dibaca_at, NOW())
                 WHERE id = ? AND verifikasi_humas_at IS NULL",
                [1 => $uid, 2 => ($catatan === '' ? null : $catatan), 3 => $id]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan verifikasi: ' . $e->getMessage()], 500);
        }
        if ($this->sertifikasi($id)) {
            // order PO Sertifikasi ada di database SISERTIFIKASI -- jangan ditulis ke riwayat / notifikasi order OPTI (nomor id bisa bentrok)
            try {
                $this->db->exec(
                    "INSERT INTO po_chat (po_id, pengirim_id, sisi, pesan, sistem, created_at) VALUES (?, ?, 'katim', ?, 1, NOW())",
                    [1 => $id, 2 => $uid, 3 => 'Humas memverifikasi PO.']
                );
            } catch (\Throwable $e) {}
        } else {
            \PoReviewController::catatRiwayatOrder($this->db, $id, $uid, 'Humas memverifikasi PO. Diteruskan ke Tim Mitra.', 'verif_humas');   // Riwayat Aktivitas detail order
            $this->kabariTimMitra($rows[0]);
        }
        $this->keluarkanJson(['ok' => true, 'waktu' => date('Y-m-d H:i:s'), 'tanggal' => date('Y-m-d')]);
    }

    /**
     * Setelah Humas memverifikasi, PO giliran Tim Mitra: kirim notifikasi lonceng ke Tim Mitra.
     * (Dulu dikirim saat PO baru dikirim; sekarang urutannya Ketua Tim -> Humas -> Tim Mitra -> PPK BLU.)
     */
    protected function kabariTimMitra(array $po) {
        try {
            $o = $this->safeExec("SELECT nomor_order, judul_kegiatan FROM order_layanan WHERE id = ? LIMIT 1", [1 => (int) $po['order_id']]);
            $o = !empty($o) ? $o[0] : [];
            \NotificationService::send($this->db, [
                'order_id'        => (int) $po['order_id'],
                'po_id'           => (int) $po['id'],
                'target_role'     => 'ketua_tim_mitra',
                'target_layanan'  => 'semua',
                'judul'           => 'Verifikasi PO Diperlukan',
                'pesan'           => 'PO #' . $po['nomor_po'] . ' (Order #' . (isset($o['nomor_order']) ? $o['nomor_order'] : '-')
                                   . ') sudah diverifikasi Humas. Silakan verifikasi.',

                'tipe'            => 'primary',
                'icon'            => 'bi-clipboard-check',
                'link_url'        => '/po-kegiatan/validasi-mitra',
                'created_by'      => $this->getUserId(),
                'created_by_name' => isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : 'Humas',
            ]);
        } catch (\Throwable $e) {
            // notifikasi bersifat pelengkap -- jangan gagalkan verifikasi
        }
    }

    /**
     * Berkas order untuk tab Berkas pada slide (Surat Masuk Permohonan, Proposal Riset / Teknis, Surat Penawaran Harga, Surat Kesanggupan Bayar).
     * Isi dan keterangannya disamakan dengan modal berkas di detail order (BerkasController). Alamat file memakai route yang hanya butuh
     * login / izin lihat surat (bukan /pembayaran/bukti yang khusus Keuangan). $skbUrl = alamat file Surat Kesanggupan Bayar milik halaman ini.
     */
    protected function dokumenOrder($orderId, $skbUrl = null) {
        $base = (string) $this->f3->get('BASE');
        $orderId = (int) $orderId;
        $baru = function ($kunci, $label, $ikon, $warna, $sub, $kosong = 'Belum Ada') {
            return ['kunci' => $kunci, 'label' => $label, 'ikon' => $ikon, 'warna' => $warna, 'sub' => $sub, 'ket' => '', 'ada' => false, 'url' => null,
                    'badge' => '', 'kosong' => $kosong, 'nomor' => '', 'tanggal' => '', 'pengirim' => '', 'nominal' => 0,
                    'status_respon' => '', 'status_proposal' => '', 'file_name' => '', 'perihal' => ''];
        };
        $hasil = [];
        $o = $this->safeExec("SELECT id_surat_masuk, jenis_layanan_opti FROM order_layanan WHERE id = ? LIMIT 1", [1 => $orderId]);
        $o = !empty($o) ? $o[0] : [];
        $divisi = strtolower((string) (isset($o['jenis_layanan_opti']) ? $o['jenis_layanan_opti'] : ''));

        // 1. Surat Masuk Permohonan
        $sm = $baru('surat_masuk', 'Surat Masuk Permohonan', 'bi-envelope-paper-fill', 'amber', 'Dokumen permohonan kerjasama layanan dari mitra industri', 'Tidak Ada');
        if (!empty($o['id_surat_masuk']) && $this->dbSekretariat) {
            try {
                $s = $this->dbSekretariat->exec(
                    "SELECT a.id_arsip, a.nomor_surat, a.tanggal_surat, a.perihal, a.nama_berkas, COALESCE(c.nmcustomer, 'Mitra Pemohon') AS pengirim, c.pt_cv
                     FROM tb_arsipsurat a LEFT JOIN tb_customer c ON a.id_customer = c.id_customer WHERE a.id_arsip = ? LIMIT 1",
                    [1 => (int) $o['id_surat_masuk']]
                );
                if (!empty($s)) {
                    $sm['ada'] = true;
                    $sm['url'] = $base . '/surat-masuk/' . (int) $s[0]['id_arsip'] . '/pdf';
                    $sm['nomor'] = (string) $s[0]['nomor_surat'];
                    $sm['tanggal'] = (string) $s[0]['tanggal_surat'];
                    $sm['perihal'] = (string) $s[0]['perihal'];
                    $sm['file_name'] = !empty($s[0]['nama_berkas']) ? basename((string) $s[0]['nama_berkas']) : '';
                    $sm['pengirim'] = class_exists('Customer') ? (string) \Customer::formatNamaPerusahaan(isset($s[0]['pt_cv']) ? $s[0]['pt_cv'] : '', $s[0]['pengirim']) : (string) $s[0]['pengirim'];
                }
            } catch (\Throwable $e) { /* data surat masuk bersifat pelengkap */ }
        }
        $sm['ket'] = $sm['ada'] ? 'Surat permohonan resmi dari mitra pemohon telah terdaftar di loket sekretariat.'
                                : 'Order diproses secara mandiri atau belum ditautkan dengan registrasi surat masuk loket balai.';
        $hasil[] = $sm;

        // 2. Proposal Riset / Teknis (hanya bila divisi selulosa atau order memang punya proposal)
        $pr = $this->safeExec("SELECT id, file_proposal, judul_proposal, status_proposal FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1", [1 => $orderId]);
        if ($divisi === 'selulosa' || !empty($pr)) {
            $pr = !empty($pr) ? $pr[0] : [];
            $p = $baru('proposal', 'Proposal Riset / Teknis', 'bi-journal-text', 'danger', 'Dokumen kajian metodologi, parameter analisis, dan perencanaan teknis');
            $stp = (string) (isset($pr['status_proposal']) ? $pr['status_proposal'] : '');
            if (!empty($pr['file_proposal'])) {
                $p['ada'] = true;
                $p['url'] = $base . '/proposal/' . (int) $pr['id'] . '/file';
                $p['file_name'] = basename((string) $pr['file_proposal']);
            }
            $p['status_proposal'] = $stp !== '' ? ucwords(str_replace('_', ' ', $stp)) : '';
            $p['perihal'] = (string) (isset($pr['judul_proposal']) ? $pr['judul_proposal'] : '');
            $p['ket'] = !empty($pr) ? 'Proposal kajian teknis & metodologi riset telah disusun (' . ($p['status_proposal'] !== '' ? $p['status_proposal'] : 'Draft') . ').'
                                    : 'Proposal riset/kajian teknis belum disusun oleh PIC Teknis.';
            if (!empty($pr) && !$p['ada']) { $p['kosong'] = 'Belum Ada File'; }
            $hasil[] = $p;
        }

        // 3. Surat Penawaran Harga
        $sp = $this->safeExec(
            "SELECT id, nomor_surat, tanggal_surat, nominal_penawaran, status_respon_klien, file_lampiran FROM tb_surat_penawaran
             WHERE order_id = ? ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1",
            [1 => $orderId]
        );
        $sp = !empty($sp) ? $sp[0] : [];
        $q = $baru('penawaran', 'Surat Penawaran Harga (SPH)', 'bi-file-earmark-text-fill', 'primary', 'Dokumen resmi penawaran tarif PNBP dan ruang lingkup pekerjaan', 'Belum Diterbitkan');
        $st = strtolower((string) (isset($sp['status_respon_klien']) ? $sp['status_respon_klien'] : ''));
        if (!empty($sp['file_lampiran'])) {
            $q['url'] = $base . '/penawaran/' . (int) $sp['id'] . '/lampiran';
            $q['file_name'] = basename((string) $sp['file_lampiran']);
        } elseif (!empty($sp['nomor_surat'])) {
            $q['url'] = $base . '/surat-penawaran/' . $orderId . '/pdf?id=' . (int) $sp['id'];
        }
        $q['ada'] = $q['url'] !== null;
        $q['nomor'] = (string) (isset($sp['nomor_surat']) ? $sp['nomor_surat'] : '');
        $q['tanggal'] = (string) (isset($sp['tanggal_surat']) ? $sp['tanggal_surat'] : '');
        $q['nominal'] = (float) (isset($sp['nominal_penawaran']) ? $sp['nominal_penawaran'] : 0);
        $q['status_respon'] = strtoupper($st);
        if ($st === 'deal') { $q['badge'] = 'Disepakati (DEAL)'; $q['ket'] = 'Surat penawaran harga telah disepakati oleh mitra (Status: DEAL).'; }
        elseif ($st === 'terkirim') { $q['badge'] = 'Terkirim / Negosiasi'; $q['ket'] = 'Surat penawaran harga telah dikirimkan ke mitra dan menunggu konfirmasi persetujuan.'; }
        elseif ($q['ada']) { $q['badge'] = 'Draft Penawaran'; $q['ket'] = 'Surat penawaran telah dirancang dan tersimpan dalam sistem.'; }
        else { $q['ket'] = 'Surat Penawaran Harga (SPH) belum diterbitkan oleh Tim Pemasaran.'; }
        $hasil[] = $q;

        // 3b. Surat Penawaran Bertanda Tangan (sama dengan modal berkas di detail order: file TTD yang ditautkan pada Tahap 5 Deal)
        $tt = $this->safeExec(
            "SELECT id, nomor_surat, tanggal_surat, file_penawaran_ttd FROM tb_surat_penawaran
             WHERE order_id = ? ORDER BY (COALESCE(file_penawaran_ttd, '') <> '') DESC, (status_respon_klien = 'deal') DESC, id DESC LIMIT 1",
            [1 => $orderId]
        );
        $tt = !empty($tt) ? $tt[0] : [];
        $qt = $baru('penawaran_ttd', 'Surat Penawaran Bertanda Tangan', 'bi-patch-check-fill', 'success', 'Arsip Surat Penawaran Resmi yang telah ditandatangani (Tahap 5 Deal)', 'Belum Ada');
        if (!empty($tt['file_penawaran_ttd'])) {
            $qt['ada'] = true;
            $qt['url'] = $base . '/surat-penawaran/' . (int) $tt['id'] . '/dokumen-deal/penawaran_ttd/preview';
            $qt['file_name'] = basename((string) $tt['file_penawaran_ttd']);
            $qt['nomor'] = (string) (isset($tt['nomor_surat']) ? $tt['nomor_surat'] : '');
            $qt['tanggal'] = (string) (isset($tt['tanggal_surat']) ? $tt['tanggal_surat'] : '');
            $qt['ket'] = 'Surat Penawaran Bertanda Tangan telah ditautkan dari arsip surat keluar.';
        } else {
            $qt['ket'] = 'Surat Penawaran Bertanda Tangan belum ditautkan pada Tahap 5 Deal.';
        }
        $hasil[] = $qt;

        // 4. Surat Kesanggupan Bayar
        $skb = $this->safeExec(
            "SELECT surat_kesanggupan_bayar FROM tb_surat_penawaran WHERE order_id = ? AND surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar <> '' ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1",
            [1 => $orderId]
        );
        $b = $baru('kesanggupan', 'Surat Kesanggupan Bayar (SKB)', 'bi-file-earmark-check-fill', 'indigo', 'Surat komitmen penjaminan pembayaran dari mitra sebelum pekerjaan dimulai', 'Tidak Ada');
        $b['ada'] = !empty($skb) && $skbUrl !== null;
        $b['url'] = $b['ada'] ? $skbUrl : null;
        $b['file_name'] = !empty($skb) ? basename((string) $skb[0]['surat_kesanggupan_bayar']) : '';
        $b['ket'] = $b['ada'] ? 'Surat pernyataan kesanggupan pembayaran dari mitra industri telah diunggah.'
                              : 'Mitra memilih skema pelunasan langsung/termin reguler tanpa penjaminan Surat Kesanggupan Bayar.';
        $hasil[] = $b;
        return $hasil;
    }

    /** GET /po-humas/@id/berkas -- isi sama dengan "Lihat file" di Daftar Review PO / Validasi PO Mitra. */
    public function berkas($f3, $params) {
        $this->izinkan(true);
        $id = (int) $params['id'];
        $sert = $this->sertifikasi($id);
        $po = $this->safeExec(
            "SELECT p.id, p.nomor_po, p.order_id, p.judul_kegiatan FROM po_kegiatan p
             WHERE p.id = ? AND p.status IN " . self::STATUS_TERKIRIM . ($sert ? '' : \PoSchema::bukanSertifikasi('p')) . " LIMIT 1",
            [1 => $id]
        );
        if (empty($po)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan atau belum dikirim.'], 404);
        }
        $po = $po[0];
        $orderId = (int) $po['order_id'];
        if ($sert) { $this->berkasSertifikasi($po); return; }

        $o = $this->safeExec("SELECT nomor_order, judul_kegiatan, estimasi_biaya FROM order_layanan WHERE id = ? LIMIT 1", [1 => $orderId]);
        $o = !empty($o) ? $o[0] : [];
        $sp = $this->safeExec(
            "SELECT surat_kesanggupan_bayar, nominal_penawaran FROM tb_surat_penawaran
             WHERE order_id = ? AND status_respon_klien = 'deal' ORDER BY id DESC LIMIT 1",
            [1 => $orderId]
        );
        $sp = !empty($sp) ? $sp[0] : [];
        $bayarRows = $this->safeExec(
            "SELECT id, termin_ke, jumlah, tanggal_bayar, status_verifikasi, bukti_bayar
             FROM opti_pembayaran WHERE order_id = ? AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL) ORDER BY termin_ke ASC",
            [1 => $orderId]
        );

        $nilai = !empty($sp['nominal_penawaran']) ? (float) $sp['nominal_penawaran'] : (float) (isset($o['estimasi_biaya']) ? $o['estimasi_biaya'] : 0);
        $totalTerbayar = 0;
        $termin = [];
        foreach ($bayarRows as $b) {
            if ($b['status_verifikasi'] === 'terverifikasi') { $totalTerbayar += (float) $b['jumlah']; }
            $termin[] = [
                'termin_ke'         => (int) $b['termin_ke'],
                'jumlah'            => (float) $b['jumlah'],
                'tanggal_bayar'     => $b['tanggal_bayar'],
                'status_verifikasi' => $b['status_verifikasi'],
                // lewat endpoint halaman ini (hak akses Humas), BUKAN /pembayaran/bukti yang khusus Keuangan dan Superadmin
                'url'               => !empty($b['bukti_bayar']) ? ($f3->get('BASE') . '/po-humas/' . $id . '/berkas/bukti/' . (int) $b['id']) : null,
            ];
        }
        $kesanggupanAda = !empty($sp['surat_kesanggupan_bayar']);

        // Riwayat untuk tab Alur: catatan otomatis sistem pada thread PO (disetujui, minta revisi, buka kembali, dst.)
        $riwayat = [];
        foreach ($this->safeExec("SELECT pesan, created_at FROM po_chat WHERE po_id = ? AND sistem = 1 ORDER BY id ASC", [1 => (int) $po['id']]) as $m) {
            $riwayat[] = ['pesan' => (string) $m['pesan'], 'waktu' => (string) $m['created_at']];
        }

        // Tanggal Map Kendali + data PO bertanda tangan (kolom yang belum ada di database lama membuat query ini kosong, bukan error)
        $mi = $this->safeExec(
            "SELECT p.verifikasi_humas_at, p.humas_dibaca_at, p.disposisi_humas_at, p.tervalidasi_mitra_at, p.validasi_keuangan_at, p.po_ttd_at, p.po_ttd_nama, p.po_ttd_oleh_nama,
                    o.jenis_layanan_opti, " . $this->kolomProposal() . " AS tgl_proposal
             FROM po_kegiatan p JOIN order_layanan o ON o.id = p.order_id WHERE p.id = ? LIMIT 1",
            [1 => (int) $po['id']]
        );
        $mi = !empty($mi) ? $mi[0] : [];

        $this->keluarkanJson([
            'ok'    => true,
            'po'    => ['id' => (int) $po['id'], 'nomor' => (string) $po['nomor_po']],
            'order' => [
                'nomor' => (string) (isset($o['nomor_order']) ? $o['nomor_order'] : ''),
                'judul' => (string) (isset($o['judul_kegiatan']) ? $o['judul_kegiatan'] : ''),
            ],
            'nilai'          => $nilai,
            'total_terbayar' => $totalTerbayar,
            'lunas'          => $nilai > 0 && $totalTerbayar >= $nilai,
            'kesanggupan'    => [
                'ada' => $kesanggupanAda,
                'url' => $kesanggupanAda ? ($f3->get('BASE') . '/penawaran/surat-kesanggupan/' . $orderId) : null,
            ],
            'termin'  => $termin,
            'dokumen' => $this->dokumenOrder($orderId, $kesanggupanAda ? ($f3->get('BASE') . '/penawaran/surat-kesanggupan/' . $orderId) : null),
            'riwayat' => $riwayat,
            // PKS, PKS bertanda tangan, Laporan Akhir dan BAST untuk tab Berkas di slide PKS (ditambahkan Kaa)
            'dokumen_akhir' => \BerkasAkhir::daftar($this->db, $orderId, (int) $po['id'], array('url_pks' => $f3->get('BASE') . '/pks/' . (int) $po['id'] . '/unduh', 'boleh_ttd' => true)),
            // bahan Map Kendali + PO bertanda tangan (dipakai tab Berkas di slide PKS)
            'judul'     => (string) (!empty($po['judul_kegiatan']) ? $po['judul_kegiatan'] : (isset($o['judul_kegiatan']) ? $o['judul_kegiatan'] : '')),
            'disiapkan' => !empty($mi['jenis_layanan_opti']) ? 'Tim Kerja OPTI ' . ucfirst(strtolower((string) $mi['jenis_layanan_opti'])) : 'Tim Kerja OPTI',
            'map'       => [
                'proposal' => self::tanggal((string) ($mi['tgl_proposal'] ?? '')),
                'humas'    => self::tanggal((string) $this->bacaSetelahMasuk($mi)),   // tanggal Humas pertama kali membuka PO
                'mitra'    => self::tanggal((string) ($mi['tervalidasi_mitra_at'] ?? '')),
                'keuangan' => self::tanggal((string) ($mi['validasi_keuangan_at'] ?? '')),
            ],
            'po_ttd'    => [
                'ada'  => trim((string) ($mi['po_ttd_at'] ?? '')) !== '',
                'at'   => self::tanggalJam((string) ($mi['po_ttd_at'] ?? '')),
                'oleh' => (string) ($mi['po_ttd_oleh_nama'] ?? ''),
                'nama' => (string) ($mi['po_ttd_nama'] ?? ''),
                'url'  => trim((string) ($mi['po_ttd_at'] ?? '')) !== '' ? ($f3->get('BASE') . '/po-humas/' . $id . '/po-ttd') : '',
            ],
        ]);
    }

    /** GET /po-humas/@id/berkas/bukti/@pid[?unduh=1] -- file bukti pembayaran satu termin (harus milik order PO ini). Hak akses: Humas dan Superadmin. */
    public function berkasBukti($f3, $params) {
        $this->izinkan(true);
        $po = $this->safeExec(
            "SELECT p.id, p.nomor_po, p.order_id FROM po_kegiatan p
             WHERE p.id = ? AND p.status IN " . self::STATUS_TERKIRIM . \PoSchema::bukanSertifikasi('p') . " LIMIT 1",
            [1 => (int) $params['id']]
        );
        if (empty($po)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan atau belum dikirim.'], 404);
        }
        $po = $po[0];
        $r = $this->safeExec(
            "SELECT bukti_bayar, termin_ke FROM opti_pembayaran
             WHERE id = ? AND order_id = ? AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL) LIMIT 1",
            [1 => (int) $params['pid'], 2 => (int) $po['order_id']]
        );
        $this->kirimBerkas(!empty($r) ? $r[0]['bukti_bayar'] : null, 'Bukti-Pembayaran-Termin-' . (!empty($r) ? (int) $r[0]['termin_ke'] : 0) . '-' . $po['nomor_po']);
    }

    /** Kirim berkas bukti bayar ke browser (sama dengan PoReviewController::kirimBerkas). */
    protected function kirimBerkas($relPath, $namaUnduh) {
        $relPath = ltrim((string) $relPath, "/\\");
        if ($relPath === '') { $this->f3->error(404, 'Berkas tidak tersedia.'); return; }
        $appRoot = str_replace('\\', '/', dirname(__DIR__, 2));
        $docRoot = rtrim(str_replace('\\', '/', (string) $this->f3->get('ROOT')), '/\\');
        $nama = basename($relPath);

        $kandidat = [
            $appRoot . '/' . $relPath,
            $appRoot . '/public/' . $relPath,
            $appRoot . '/storage/' . $relPath,
            $appRoot . '/storage/pembayaran/' . $nama,
            $appRoot . '/uploads/' . $nama,
            $appRoot . '/uploads/bukti_bayar/' . $nama,
            $docRoot . '/' . $relPath,
            $docRoot . '/storage/pembayaran/' . $nama,
            $docRoot . '/uploads/bukti_bayar/' . $nama,
            $relPath,
        ];
        $path = null;
        foreach ($kandidat as $k) {
            if ($k !== '' && is_file($k)) { $path = $k; break; }
        }
        if (!$path) { $this->f3->error(404, 'Berkas tidak ditemukan di server.'); return; }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        if (!isset($mime[$ext])) { $this->f3->error(404, 'Jenis berkas tidak didukung.'); return; }

        $unduh = (string) $this->f3->get('GET.unduh') === '1';
        $bersih = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $namaUnduh), '-') . '.' . $ext;
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: ' . $mime[$ext]);
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $bersih . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=300');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /* ============================================================
     * HELPER
     * ============================================================ */

    /** Sama persis dengan PembayaranOptiController::buatTokenBukti() -- kunci BUKTI_KEY yang sama. */
    protected function buatTokenBukti($id) {
        $secret = (string) $this->f3->get('BUKTI_KEY');
        if ($secret === '') { return (string) (int) $id; }
        $key = hash('sha256', $secret, true);
        $iv  = random_bytes(16);
        $enc = openssl_encrypt((string) (int) $id, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return rtrim(strtr(base64_encode($iv . $enc), '+/', '-_'), '=');
    }

    /** Apakah PO ini PO Sertifikasi (po_kegiatan.layanan = 'sertifikasi')? */
    protected function sertifikasi($poId) {
        $r = $this->safeExec("SELECT layanan FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => (int) $poId]);
        return !empty($r) && (string) $r[0]['layanan'] === \PoSchema::SERTIFIKASI;
    }

    /** Nama database SISERTIFIKASI (sama dengan PoSertifikasiController). */
    protected function namaDbSertifikasi() {
        $n = (string) $this->f3->get('db_sertifikasi_name');
        return preg_match('/^[A-Za-z0-9_]+$/', $n) ? $n : 'sisertifikasi2026';
    }

    /**
     * PO Sertifikasi yang sudah disetujui Ketua Tim Sertifikasi, dalam bentuk baris yang siap dipetakan petakan().
     * Kolom order/mitra dibaca dari database SISERTIFIKASI; bila tidak terbaca, daftar tetap tampil tanpa No. Order.
     */
    protected function barisSertifikasi() {
        $kolom = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE 'layanan'");
        if (empty($kolom)) { return []; }
        $db = $this->namaDbSertifikasi();
        // Alur PO Sertifikasi sama dengan PO OPTI: Ketua Tim -> Tim Mitra -> PPK BLU (-> Kepala Balai). Humas baru melihatnya setelah divalidasi Tim Mitra.
        $akhir = " WHERE p.layanan = ? AND p.status IN " . self::STATUS_TERKIRIM . " AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NOT NULL ORDER BY p.updated_at DESC, p.id DESC";
        $varian = [
            "SELECT p.*, a.nomor_order AS a_nomor_order, a.no_id_order AS a_no_id_order, c.nmcustomer AS c_nama, c.pt_cv AS c_ptcv
               FROM po_kegiatan p
               LEFT JOIN `{$db}`.`tb_arsip_sertifikasi` a ON a.id_arsip_sertifikasi = p.order_id
               LEFT JOIN tb_customer c ON c.id_customer = a.id_customer" . $akhir,
            "SELECT p.*, NULL AS a_nomor_order, NULL AS a_no_id_order, NULL AS c_nama, NULL AS c_ptcv FROM po_kegiatan p" . $akhir,
        ];
        $rows = [];
        foreach ($varian as $sql) {
            try { $rows = $this->db->exec($sql, [1 => \PoSchema::SERTIFIKASI]); break; }
            catch (\Throwable $e) { error_log('[PO Humas] gagal membaca PO Sertifikasi: ' . $e->getMessage()); $rows = []; }
        }
        if (empty($rows)) { return []; }

        $ids = [];
        foreach ($rows as $r) { $ids[] = (int) ($r['created_by'] ?? 0); $ids[] = (int) ($r['disetujui_by'] ?? 0); }
        $peta = $this->petaNamaUser($ids);

        $hasil = [];
        foreach ($rows as $r) {
            $order = trim((string) ($r['a_nomor_order'] ?? ''));
            if ($order === '') { $order = trim((string) ($r['a_no_id_order'] ?? '')); }
            $nama = (string) ($r['c_nama'] ?? '');
            $ptcv = (string) ($r['c_ptcv'] ?? '');
            if ($nama === '' && $ptcv === '') { $nama = trim((string) ($r['nama_perusahaan'] ?? '')); }
            $r['nomor_order']        = $order;
            $r['nmcustomer']         = $nama;
            $r['pt_cv']              = $ptcv;
            $r['judul_po']           = (string) ($r['judul_kegiatan'] ?? '');
            $r['jenis_layanan_opti'] = 'sertifikasi';
            $r['tgl_proposal']       = null;   // PO Sertifikasi tidak lewat proposal riset
            $r['nama_pembuat']       = isset($peta[(int) ($r['created_by'] ?? 0)]) ? $peta[(int) $r['created_by']] : '';
            $r['nama_katim']         = isset($peta[(int) ($r['disetujui_by'] ?? 0)]) ? $peta[(int) $r['disetujui_by']] : '';
            $r['dibuat_at']          = $r['created_at'] ?? '';
            $r['kirim_at']           = !empty($r['dikirim_at']) ? $r['dikirim_at'] : ($r['tanggal_dikirim'] ?? '');
            $r['katim_baca_at']      = $r['reviewed_at'] ?? '';
            $r['catatan_tim_mitra']  = $r['catatan_tim_mitra'] ?? '';
            $hasil[] = $r;
        }
        return $hasil;
    }

    /** Isi panel Berkas untuk PO Sertifikasi: ringkasan nilai kontrak + riwayat. Dokumen order OPTI (surat masuk, SPH, SKB, bukti bayar) tidak berlaku. */
    protected function berkasSertifikasi(array $po) {
        $nilai = 0.0;
        $terbayar = 0.0;
        $order = '';
        $kolom = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE 'layanan'");
        if (!empty($kolom)) {
            $a = $this->safeExec(
                "SELECT nomor_order, no_id_order, total_nilai_kontrak, total_bayar_kontrak FROM `" . $this->namaDbSertifikasi() . "`.`tb_arsip_sertifikasi` WHERE id_arsip_sertifikasi = ? LIMIT 1",
                [1 => (int) $po['order_id']]
            );
            if (!empty($a)) {
                $nilai = (float) $a[0]['total_nilai_kontrak'];
                $terbayar = (float) $a[0]['total_bayar_kontrak'];
                $order = trim((string) $a[0]['nomor_order']) !== '' ? (string) $a[0]['nomor_order'] : (string) $a[0]['no_id_order'];
            }
        }
        $riwayat = [];
        foreach ($this->safeExec("SELECT pesan, created_at FROM po_chat WHERE po_id = ? AND sistem = 1 ORDER BY id ASC", [1 => (int) $po['id']]) as $m) {
            $riwayat[] = ['pesan' => (string) $m['pesan'], 'waktu' => (string) $m['created_at']];
        }
        $this->keluarkanJson([
            'ok'    => true,
            'layanan' => 'sertifikasi',
            'po'    => ['id' => (int) $po['id'], 'nomor' => (string) $po['nomor_po']],
            'order' => ['nomor' => $order, 'judul' => (string) ($po['judul_kegiatan'] ?? '')],
            'nilai'          => $nilai,
            'total_terbayar' => $terbayar,
            'lunas'          => $nilai > 0 && $terbayar >= $nilai,
            'kesanggupan'    => ['ada' => false, 'url' => null],
            'termin'         => [],
            'dokumen'        => [],
            'riwayat'        => $riwayat,
        ]);
    }

    /** Baris DB -> item JSON (termasuk seluruh tanggal Map Kendali). */
    protected function petakan(array $r) {
        $divisi = strtolower((string) ($r['jenis_layanan_opti'] ?? ''));
        $verif = (string) ($r['verifikasi_humas_at'] ?? '');
        $verifAsli = $verif;   // dipakai untuk penanda "dibuka Tim Mitra" (urutan lama Humas -> Tim Mitra, khusus Sertifikasi)
        $r['_opti'] = ($divisi !== 'sertifikasi');
        // PO OPTI: Humas tidak memverifikasi lagi. PO baru masuk ke Humas setelah diverifikasi Tim Mitra, jadi waktu masuknya = waktu verifikasi Tim Mitra.
        if ($divisi !== 'sertifikasi') { $verif = (string) (($r['tervalidasi_mitra_at'] ?? '') ?: (($r['disposisi_humas_at'] ?? '') ?: ($r['disetujui_at'] ?? ''))); }
        $tglVerif = self::tanggalJam($verif);   // lengkap dengan jam (halaman menampilkan "Diverifikasi 2 Okt 10:45")
        $ts = $tglVerif !== '' ? strtotime($tglVerif) : false;
        return [
            'id'             => (int) $r['id'],
            'order_id'       => (int) ($r['order_id'] ?? 0),
            'nomor'          => (string) $r['nomor_po'],
            'order'          => (string) $r['nomor_order'],
            'mitra'          => $this->formatMitra($r['nmcustomer'], $r['pt_cv']),
            'judul'          => (string) $r['judul_po'],
            'divisi'         => $divisi,
            'layanan'        => $divisi === 'sertifikasi' ? 'sertifikasi' : 'opti',
            'url_lihat'      => $divisi === 'sertifikasi' ? ((string) $this->f3->get('BASE') . '/petunjuk-operasional/sertifikasi/' . (int) $r['id'] . '/lihat?embed=1') : '',
            'disiapkan'      => $divisi === 'sertifikasi' ? 'Tim Kerja Sertifikasi' : ($divisi !== '' ? 'Tim Kerja OPTI ' . ucfirst($divisi) : 'Tim Kerja OPTI'),
            // waktu PO masuk ke Humas: PO OPTI = saat diverifikasi Tim Mitra; Sertifikasi = saat disetujui Ketua Tim (disposisi_humas_at); cadangan: waktu terakhir PO diubah
            'dikirim'        => self::tanggalJam((string) (($divisi !== 'sertifikasi' && !empty($r['tervalidasi_mitra_at'])) ? $r['tervalidasi_mitra_at'] : (($r['disposisi_humas_at'] ?? '') ?: ($r['updated_at'] ?: $r['created_at'])))),
            // dibaca hanya dihitung kalau terjadi SETELAH PO masuk (disetujui) ke Humas. Kalau PO dibuka kembali lalu
            // disetujui ulang, disposisi_humas_at jadi lebih baru -> otomatis "belum dibaca" lagi, tanpa menyentuh alur review.
            'dibaca_at'      => $this->bacaSetelahMasuk($r),
            'diverifikasi'   => $verif !== '',
            'tgl_verifikasi' => $tglVerif,
            'bulan'          => $ts ? (int) date('n', $ts) : null,
            'tahun'          => $ts ? (int) date('Y', $ts) : null,
            'catatan'        => (string) ($r['catatan_humas'] ?? ''),
            // ---- bahan tab Alur dan header panel ----
            'pembuat'        => (string) ($r['nama_pembuat'] ?? ''),
            'katim'          => (string) ($r['nama_katim'] ?? ''),
            'dibuat_at'      => self::tanggalJam((string) ($r['dibuat_at'] ?? '')),
            'kirim_at'       => self::tanggalJam((string) ($r['kirim_at'] ?? '')),
            'katim_baca_at'  => self::tanggalJam((string) ($r['katim_baca_at'] ?? '')),
            'disetujui_at'   => self::tanggalJam((string) ($r['disetujui_at'] ?? '')),
            'mitra_valid_at' => self::tanggalJam((string) ($r['tervalidasi_mitra_at'] ?? '')),
            'ppk_valid_at'   => self::tanggalJam((string) ($r['validasi_keuangan_at'] ?? '')),
            // revisi PPK BLU: hanya untuk teks "Status PO saat ini" (Humas tidak terlibat di tahap ini)
            'ppk_status'     => (string) ($r['ppk_status'] ?? ''),
            'ronde_ppk'      => (int) ($r['ronde_ppk'] ?? 0),
            // sudah dibuka pemegang berikutnya? Tim Mitra: hanya dihitung bila dibuka SETELAH Humas memverifikasi. PPK BLU: penanda di-reset tiap perpindahan tahap.
            'mitra_baca_at'  => (trim((string) ($r['mitra_dibaca_at'] ?? '')) !== '' && $verifAsli !== '' && strcmp((string) $r['mitra_dibaca_at'], $verifAsli) >= 0) ? self::tanggalJam((string) $r['mitra_dibaca_at']) : '',
            'ppk_baca_at'    => trim((string) ($r['tervalidasi_mitra_at'] ?? '')) !== '' ? self::tanggalJam((string) ($r['ppk_dibaca_at'] ?? '')) : '',
            // catatan Tim Mitra baru tampil setelah Tim Mitra benar-benar memvalidasi PO
            'catatan_mitra'  => trim((string) ($r['tervalidasi_mitra_at'] ?? '')) !== '' ? trim((string) ($r['catatan_tim_mitra'] ?? '')) : '',
            // ---- PO bertanda tangan -> diteruskan ke Humas -> kontrak (tab Menunggu Kontrak) ----
            'ttd_at'         => self::tanggalJam((string) ($r['po_ttd_at'] ?? '')),
            'ttd_nama'       => (string) ($r['po_ttd_nama'] ?? ''),
            'ttd_oleh'       => (string) ($r['po_ttd_oleh_nama'] ?? ''),
            'kontrak_at'     => self::tanggalJam((string) ($r['kontrak_dibuat_at'] ?? '')),
            'kontrak_nomor'  => (string) ($r['kontrak_nomor'] ?? ''),
            'kontrak_oleh'   => (string) ($r['kontrak_dibuat_oleh_nama'] ?? ''),
            'url_ttd'        => trim((string) ($r['po_ttd_at'] ?? '')) !== '' ? ((string) $this->f3->get('BASE') . '/po-humas/' . (int) $r['id'] . '/po-ttd') : '',
            // Word kontrak (PKS) yang sudah selesai: dipakai kartu Kontrak di tab Berkas (Humas boleh membuka PKS)
            'kontrak_url'    => trim((string) ($r['kontrak_dibuat_at'] ?? '')) !== '' ? ((string) $this->f3->get('BASE') . '/pks/' . (int) $r['id'] . '/unduh') : '',
            // ---- Map Kendali (hanya tanggal, jam tidak dipakai) ----
            'map' => [
                'proposal' => self::tanggal((string) ($r['tgl_proposal'] ?? '')),
                // PO OPTI: Humas hanya melihat, jadi tanggalnya = pertama kali dibuka. PO Sertifikasi tetap tanggal verifikasi.
                'humas'    => $divisi === 'sertifikasi' ? self::tanggal((string) ($r['verifikasi_humas_at'] ?? '')) : self::tanggal((string) $this->bacaSetelahMasuk($r)),
                'mitra'    => self::tanggal((string) ($r['tervalidasi_mitra_at'] ?? '')),
                'keuangan' => self::tanggal((string) ($r['validasi_keuangan_at'] ?? '')),
            ],
        ];
    }

    /** Nama pegawai dari tb_arsipuser (database Sekretariat). Peta: id_user => nama_user. */
    protected function petaNamaUser(array $ids) {
        $bersih = [];
        foreach ($ids as $id) {
            $n = (int) $id;
            if ($n > 0) { $bersih[$n] = true; }
        }
        if (empty($bersih)) { return []; }
        $ids = array_keys($bersih);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = array_combine(range(1, count($ids)), $ids);
        $peta = [];
        try {
            $rows = $this->dbSekretariat->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user IN ({$ph})", $params);
            foreach ($rows as $r) { $peta[(int) $r['id_user']] = $r['nama_user']; }
        } catch (\Throwable $e) {
            // nama dikosongkan kalau database Sekretariat tidak terjangkau
        }
        return $peta;
    }

    /** Ketua Tim aktif per divisi (opti_user_map). */
    protected function katimPerDivisi() {
        try {
            return \ArsipUser::getKatimMap($this->db, ['selulosa', 'lingkungan']);
        } catch (\Throwable $e) {
            return ['selulosa' => 0, 'lingkungan' => 0];
        }
    }

    /** Nilai DATE/DATETIME -> 'Y-m-d' (jam dibuang), atau '' bila kosong/tidak valid. */
    protected static function tanggal($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d', strtotime($v)) : '';
    }

    /** Waktu baca Humas, atau null kalau belum dibaca / bacanya terjadi sebelum PO disetujui ulang. */
    protected function bacaSetelahMasuk(array $r) {
        $baca = self::tanggalJam((string) ($r['humas_dibaca_at'] ?? ''));
        if ($baca === '') { return null; }
        // PO OPTI masuk ke Humas saat diverifikasi Tim Mitra; PO Sertifikasi saat disetujui Ketua Tim
        $acuan = (!empty($r['_opti']) && trim((string) ($r['tervalidasi_mitra_at'] ?? '')) !== '') ? 'tervalidasi_mitra_at' : 'disposisi_humas_at';
        $masuk = self::tanggalJam((string) ($r[$acuan] ?? ''));
        if ($masuk !== '' && strtotime($baca) < strtotime($masuk)) { return null; }
        return $baca;
    }

    /** Nilai DATETIME -> 'Y-m-d H:i:s', atau '' bila kosong/tidak valid. */
    protected static function tanggalJam($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d H:i:s', strtotime($v)) : '';
    }

    /** Judul kegiatan diambil dari PO (po_kegiatan.judul_kegiatan); kalau kosong/kolom tidak ada, pakai judul order. */
    protected function kolomJudul() {
        $ada = false;
        try {
            $r = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'judul_kegiatan'");
            $ada = !empty($r);
        } catch (\Exception $e) {}
        return $ada ? "COALESCE(NULLIF(TRIM(p.judul_kegiatan), ''), o.judul_kegiatan)" : 'o.judul_kegiatan';
    }

    /** Kolom catatan Tim Mitra; NULL bila kolomnya belum ada (kolom dibuat otomatis oleh halaman Validasi Mitra). */
    protected function kolomCatatanMitra() {
        try {
            $r = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'catatan_tim_mitra'");
            if (!empty($r)) { return 'p.catatan_tim_mitra'; }
        } catch (\Exception $e) {}
        return 'NULL';
    }

    /** Subquery tanggal proposal disetujui Ketua (proposal terbaru per order); NULL bila kolomnya belum ada. */
    protected function kolomProposal() {
        try {
            $r = $this->db->exec("SHOW COLUMNS FROM opti_proposal_riset LIKE 'disetujui_ketua_at'");
            if (!empty($r)) {
                return "(SELECT pr.disetujui_ketua_at FROM opti_proposal_riset pr WHERE pr.order_id = o.id ORDER BY pr.id DESC LIMIT 1)";
            }
        } catch (\Exception $e) {}
        return 'NULL';
    }

    /**
     * Pastikan kolom yang dibutuhkan ada di po_kegiatan (self-healing, pola sama dengan PoReviewController).
     * Return false bila ada kolom yang gagal dibuat (mis. izin ALTER kurang).
     */
    protected function pastikanKolom() {
        static $hasil = null;
        if ($hasil !== null) { return $hasil; }
        $perlu = [
            'validasi_keuangan_at' => 'DATETIME NULL',
            'verifikasi_humas_at'  => 'DATETIME NULL',
            'verifikasi_humas_by'  => 'INT UNSIGNED NULL',
            'catatan_humas'        => 'TEXT NULL',
            'humas_dibaca_at'      => 'DATETIME NULL',
        ];
        try {
            $ada = [];
            foreach ($this->db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) { $ada[strtolower($c['Field'])] = true; }
            $tambah = [];
            foreach ($perlu as $nama => $tipe) {
                if (!isset($ada[$nama])) { $tambah[] = "ADD COLUMN `{$nama}` {$tipe}"; }
            }
            if ($tambah) { $this->db->exec('ALTER TABLE po_kegiatan ' . implode(', ', $tambah)); }
            $hasil = true;
            // Humas tidak memverifikasi PO OPTI lagi: PO yang sudah disetujui Ketua Tim dan masih menunggu verifikasi Humas dilepas ke Tim Mitra (sekali jalan, hanya baris yang masih kosong)
            try {
                $this->db->exec("UPDATE po_kegiatan p SET p.verifikasi_humas_at = COALESCE(p.disposisi_humas_at, p.disetujui_at, NOW())
                                  WHERE p.status_review = 'disetujui' AND p.verifikasi_humas_at IS NULL" . \PoSchema::bukanSertifikasi('p'));
            } catch (\Exception $e2) {
                error_log('[PO Humas] gagal melepas PO lama ke Tim Mitra: ' . $e2->getMessage());
            }
        } catch (\Exception $e) {
            error_log('[PO Humas] gagal menyiapkan kolom po_kegiatan: ' . $e->getMessage());
            $hasil = false;
        }
        return $hasil;
    }
        /** Potongan SELECT revisi PPK BLU. Kolom dari migration_po_revisi_ppk.sql; kalau belum ada diganti nilai kosong. */
        protected function kolomPpk() {
            $ada = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE 'ppk_status'");
            return !empty($ada) ? 'p.ppk_status, p.ronde_ppk' : "'' AS ppk_status, 0 AS ronde_ppk";
        }

    /** Potongan SELECT PO bertanda tangan + kontrak (kolom dibuat PoSchema::pastikan). Kolom yang belum ada diganti NULL. */
    protected function kolomKontrak() {
        $s = '';
        foreach (['po_ttd_at', 'po_ttd_nama', 'po_ttd_oleh_nama', 'kontrak_nomor', 'kontrak_dibuat_at', 'kontrak_dibuat_oleh_nama'] as $k) {
            $ada = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE '" . $k . "'");
            $s .= (!empty($ada) ? 'p.' . $k : 'NULL') . ' AS ' . $k . ', ';
        }
        return $s;
    }

    /** Penanda "sudah dibuka" Tim Mitra dan PPK BLU (untuk kolom Posisi PO di tab Sedang Berjalan). Kolom yang belum ada diganti NULL. */
    protected function kolomBacaHilir() {
        $s = '';
        foreach (['mitra_dibaca_at', 'ppk_dibaca_at'] as $k) {
            $ada = $this->safeExec("SHOW COLUMNS FROM po_kegiatan LIKE '" . $k . "'");
            $s .= (!empty($ada) ? 'p.' . $k : 'NULL') . ' AS ' . $k . ', ';
        }
        return $s;
    }

    protected function safeExec($sql, $params = []) {
        try { return $this->db->exec($sql, $params); } catch (\Exception $e) { return []; }
    }

    protected function formatMitra($nama, $ptCv) {
        $bersih = trim((string) preg_replace('/^((PT|CV|UD)\.?\s+)+/i', '', (string) $nama));
        $badan  = trim((string) $ptCv);
        return ($badan !== '') ? $badan . ' ' . $bersih : $bersih;
    }

    protected function keluarkanJson($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * POST /po-humas/@id/kontrak -- Humas menandai kontrak untuk PO ini sudah dibuat (nomor kontrak opsional).
     * Syarat: PO sudah aktif dan PO bertanda tangan sudah di-upload Ketua Tim. Efek: BAST (Tahap 11) di detail order bisa terbuka (setelah Laporan Akhir selesai),
     * Ketua Tim dan Ketua Pelaksana diberi tahu. Pembuatan kontraknya sendiri (modul Kontrak) disambungkan terpisah.
     */
    public function tandaiKontrak($f3, $params) {
        $this->izinkan(true);
        $id = (int) $params['id'];
        $rows = $this->safeExec(
            "SELECT p.id, p.order_id, p.nomor_po, p.po_ttd_file, p.kontrak_dibuat_at, p.validasi_keuangan_at FROM po_kegiatan p
             WHERE p.id = ?" . \PoSchema::bukanSertifikasi('p') . " LIMIT 1",
            [1 => $id]
        );
        if (empty($rows)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404);
        }
        $po = $rows[0];
        if (!empty($po['order_id'])) {
            $ordLock = $this->safeExec("SELECT status FROM order_layanan WHERE id = ? LIMIT 1", [1 => (int) $po['order_id']]);
            if (!empty($ordLock[0]) && strtolower(trim((string) $ordLock[0]['status'])) === 'selesai' && !$this->canEditSubmittedData(true, (int) $po['order_id'])) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci. Hubungi Superadmin untuk membuka izin edit.'], 422);
            }
        }
        if (empty($po['validasi_keuangan_at']) || empty($po['po_ttd_file'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO bertanda tangan belum di-upload Ketua Tim, jadi kontrak belum bisa ditandai.'], 422);
        }
        if (!empty($po['kontrak_dibuat_at'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kontrak untuk PO ini sudah ditandai dibuat sebelumnya.'], 422);
        }
        $nomor = trim((string) $f3->get('POST.nomor_kontrak'));
        if (function_exists('mb_substr')) { $nomor = mb_substr($nomor, 0, 150, 'UTF-8'); } else { $nomor = substr($nomor, 0, 150); }
        $uid = (int) $this->getUserId();
        $unama = isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : 'Humas';
        try {
            $this->db->exec(
                "UPDATE po_kegiatan SET kontrak_nomor = ?, kontrak_dibuat_at = NOW(), kontrak_dibuat_oleh_id = ?, kontrak_dibuat_oleh_nama = ?
                 WHERE id = ? AND kontrak_dibuat_at IS NULL",
                [1 => ($nomor === '' ? null : $nomor), 2 => $uid, 3 => $unama, 4 => $id]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan: ' . $e->getMessage()], 500);
        }
        $o = $this->safeExec("SELECT nomor_order, ketua_pelaksana_id, jenis_layanan_opti FROM order_layanan WHERE id = ? LIMIT 1", [1 => (int) $po['order_id']]);
        $o = !empty($o) ? $o[0] : [];
        try {
            \PoReviewController::catatRiwayatOrder($this->db, $id, $uid, 'Humas membuat kontrak' . ($nomor !== '' ? ' (' . $nomor . ')' : '') . '. BAST (Tahap 11) terbuka setelah Laporan Akhir selesai.', 'kontrak_humas');
            $katim = $this->katimPerDivisi();
            $div = (string) ($o['jenis_layanan_opti'] ?? '');
            $penerima = [isset($katim[$div]) ? (int) $katim[$div] : 0, (int) ($o['ketua_pelaksana_id'] ?? 0)];
            \PoReviewController::kabari(
                $this->db, $penerima, 'Kontrak Sudah Dibuat',
                'Humas sudah membuat kontrak untuk PO ' . $po['nomor_po'] . ' (Order #' . (isset($o['nomor_order']) ? $o['nomor_order'] : '-') . '). BAST (Tahap 11) terbuka setelah Laporan Akhir selesai.',
                '/order/' . (int) $po['order_id']
            );
        } catch (\Throwable $e) {
            // riwayat dan notifikasi bersifat pelengkap
        }
        $this->keluarkanJson(['ok' => true, 'waktu' => date('Y-m-d H:i:s'), 'nomor' => $nomor, 'oleh' => $unama]);
    }

    /** GET /po-humas/@id/po-ttd -- Humas membuka PO bertanda tangan (?unduh=1 untuk mengunduh). */
    public function lihatPoTtd($f3, $params) {
        $this->izinkan();
        $id = (int) $params['id'];
        $r = $this->safeExec("SELECT po_ttd_file, po_ttd_nama FROM po_kegiatan p WHERE p.id = ?" . \PoSchema::bukanSertifikasi('p') . " LIMIT 1", [1 => $id]);
        $nama = !empty($r) ? (string) $r[0]['po_ttd_file'] : '';
        $path = dirname(__DIR__, 2) . '/storage/po_ttd/' . $nama;
        if ($nama === '' || basename($nama) !== $nama || !is_file($path)) {
            $f3->error(404, 'File PO bertanda tangan tidak ditemukan.');
            return;
        }
        $ext = strtolower(pathinfo($nama, PATHINFO_EXTENSION));
        $tipe = ($ext === 'pdf') ? 'application/pdf' : (($ext === 'png') ? 'image/png' : 'image/jpeg');
        $tampil = str_replace('/', '-', trim((string) $r[0]['po_ttd_nama']) !== '' ? (string) $r[0]['po_ttd_nama'] : $nama);
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $tampil);
        $unduh = (string) $f3->get('GET.unduh') === '1';
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: ' . $tipe);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($tampil));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /** POST /po-humas/@id/baca -- Humas membuka PO: catat waktu baca (sekali saja, tidak ditimpa). */
    public function baca($f3, $params) {
        $this->izinkan(true);
        if (!$this->pastikanKolom()) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom penanda baca belum tersedia di database.'], 500);
        }
        $id = (int) $params['id'];
        try {
            $opti = !$this->sertifikasi($id);
            if ($opti) {
                // PO OPTI baru terbaca Humas setelah diverifikasi Tim Mitra
                $this->db->exec(
                    "UPDATE po_kegiatan SET humas_dibaca_at = NOW()
                     WHERE id = ? AND status_review = 'disetujui' AND tervalidasi_mitra_at IS NOT NULL
                       AND (humas_dibaca_at IS NULL OR humas_dibaca_at < tervalidasi_mitra_at)",
                    [1 => $id]
                );
            } else {
                $this->db->exec(
                    "UPDATE po_kegiatan SET humas_dibaca_at = NOW()
                     WHERE id = ? AND status_review = 'disetujui'
                       AND (humas_dibaca_at IS NULL OR (disposisi_humas_at IS NOT NULL AND humas_dibaca_at < disposisi_humas_at))",
                    [1 => $id]
                );
            }
            $r = $this->db->exec("SELECT humas_dibaca_at, disposisi_humas_at, tervalidasi_mitra_at FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => $id]);
            if (!empty($r[0])) { $r[0]['_opti'] = $opti; }
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mencatat waktu baca.'], 500);
        }
        $this->keluarkanJson(['ok' => true, 'waktu' => !empty($r[0]) ? $this->bacaSetelahMasuk($r[0]) : null]);
    }
}