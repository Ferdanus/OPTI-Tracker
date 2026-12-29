<?php
namespace petunjuk_operasional;

/**
 * PoIndexController -- halaman DAFTAR Petunjuk Operasional (PO) untuk layanan SELAIN OPTI.
 *
 * Sengaja terpisah dari daftar PO OPTI (/po-kegiatan -> PoKegiatanController):
 *   - URL     : GET /petunjuk-operasional[?layanan=sertifikasi&tab=draft|terkirim]
 *   - View    : app/views/petunjuk_operasional/index.html
 *   - Data    : po_kegiatan dengan kolom layanan BUKAN 'opti-*' (sekarang baru 'sertifikasi')
 *   - Tab     : Draft & Terkirim saja (alur validasi Tim Mitra/Keuangan belum ada untuk layanan ini)
 *   - Filter  : Layanan, Bulan, Tahun, "Tampilkan Semua Data", pencarian realtime (pola sama dengan PO OPTI)
 *   - Notif   : banner di atas daftar bila masih ada order sertifikasi (status Order & lunas) yang
 *               belum dibuatkan PO.
 *
 * AKSES: sementara HANYA Superadmin (filter layanan bebas dipilih). Penambahan role layanan sedang
 * disiapkan (COMING SOON): role Sertifikasi nantinya otomatis terkunci ke layanan 'sertifikasi' dan
 * tidak bisa mengubah filter -- tempatnya sudah disiapkan di layananTerkunci() & izinAkses().
 *
 * Mewarisi PoSertifikasiController hanya untuk memakai query order sertifikasi yang sama
 * (queryOrderLayak) -- supaya hitungan notif persis sama dengan isi modal pilih order.
 *
 * Kompatibel PHP 7.2.
 */
class PoIndexController extends PoSertifikasiController {

    /** Rentang bulan dari Daftar PO gabungan: null = filter satu bulan; [awal, akhir] = 'YYYY-MM-DD' (akhir eksklusif). */
    public $rentangPeriode = null;

    /** Filter tanda tangan Daftar PO gabungan (hanya tab PO Aktif / PO Selesai): '' = semua, 'ada' = PO bertanda tangan sudah diunggah, 'belum' = belum. Diisi PoKegiatanController; bawaan kosong. */
    public $filterTtd = '';

    /** (Hanya untuk angka tab; baris daftar disaring di PoKegiatanController.) Potongan SQL untuk $filterTtd (alias tabel po_kegiatan = p). Kosong bila filter tidak dipakai. */
    protected function sqlFilterTtd() {
        if ($this->filterTtd === 'ada') { return " AND COALESCE(p.po_ttd_file, '') <> ''"; }
        if ($this->filterTtd === 'belum') { return " AND COALESCE(p.po_ttd_file, '') = ''"; }
        return '';
    }

    /** Potongan SQL filter periode untuk satu kolom tanggal: satu bulan (bawaan) atau rentang bulan (bila $rentangPeriode terisi). */
    protected function sqlPeriode($kol, $bulan, $tahun) {
        if (is_array($this->rentangPeriode) && count($this->rentangPeriode) === 2) {
            return "{$kol} IS NOT NULL AND {$kol} >= '" . $this->rentangPeriode[0] . "' AND {$kol} < '" . $this->rentangPeriode[1] . "'";
        }
        return "{$kol} IS NOT NULL AND MONTH({$kol}) = " . (int) $bulan . " AND YEAR({$kol}) = " . (int) $tahun;
    }

    /** slug => label. Slug sama dengan yang dipakai kartu jenis PO di /po-kegiatan/pilih. */
    protected function daftarLayanan() {
        return [
            'sertifikasi'         => 'Sertifikasi',
            'pengujian'           => 'Pengujian',
            'kalibrasi'           => 'Kalibrasi',
            'pendampingan_teknis' => 'Pendampingan Teknis',
            'konsultansi'         => 'Konsultansi',
            'inspeksi'            => 'Inspeksi',
            'uji_profesiensi'     => 'Uji Profisiensi',
        ];
    }

    /**
     * Layanan yang dikunci untuk pengguna saat ini (null = bebas memilih).
     * COMING SOON: begitu role layanan ditambahkan, role Sertifikasi mengembalikan 'sertifikasi' di sini
     * dan izinAkses() meloloskannya -- filter di halaman otomatis terkunci & tidak bisa diubah.
     */
    protected function layananTerkunci() {
        // Tim Kerja Pengujian otomatis terkunci ke layanan 'pengujian' (filter layanan tidak bisa diubah)
        if ($this->getUserRole() === 'tim_kerja_pengujian') {
            return 'pengujian';
        }
        // Tim Kerja & Ketua Tim Sertifikasi otomatis terkunci ke layanan 'sertifikasi'
        if ($this->isRoleSertifikasi()) {
            return 'sertifikasi';
        }
        // Tim PO Pendampingan Teknis otomatis terkunci ke layanan 'pendampingan_teknis'
        if ($this->isTimPendampingan()) {
            return 'pendampingan_teknis';
        }
        // Tim PO Kalibrasi otomatis terkunci ke layanan 'kalibrasi'
        if ($this->isTimKalibrasi()) {
            return 'kalibrasi';
        }
        // Tim PO Uji Profisiensi otomatis terkunci ke layanan 'uji_profesiensi'
        if ($this->isTimProfisiensi()) {
            return 'uji_profesiensi';
        }
        // Tim PO Inspeksi otomatis terkunci ke layanan 'inspeksi'
        if ($this->isTimInspeksi()) {
            return 'inspeksi';
        }
        return null;
    }

    /** Superadmin (semua layanan), Tim Kerja Pengujian (Pengujian), Tim Kerja & Ketua Tim Sertifikasi (Sertifikasi), Tim PO Pendampingan Teknis (Pendampingan Teknis). */
    protected function izinAkses() {
        return $this->isSuperadmin() || $this->getUserRole() === 'tim_kerja_pengujian' || $this->isRoleSertifikasi() || $this->isTimPendampingan() || $this->isTimKalibrasi() || $this->isTimProfisiensi() || $this->isTimInspeksi();
    }

    protected function intBetween($v, $min, $max, $default) {
        $n = (int) $v;
        return ($n >= $min && $n <= $max) ? $n : $default;
    }

    public function index($f3) {
        $this->requireAuth();
        if (!$this->izinAkses()) {
            $this->setFlashError('Halaman Daftar PO layanan ini sementara hanya bisa diakses Superadmin (role layanan akan segera hadir).');
            $f3->reroute('/dashboard');
            return;
        }
        // Satu halaman Daftar PO untuk semua layanan: dialihkan ke /po-kegiatan (filter Divisi = layanan), jadi tampilannya sama dengan PO OPTI.
        // Tautan notifikasi "buat PO" (?buat=1) langsung membuka pemilihan order di halaman Tambah PO.
        $layananAlih = strtolower(trim((string) $f3->get('GET.layanan')));
        $terkunciAlih = $this->layananTerkunci();
        if ($terkunciAlih !== null) { $layananAlih = $terkunciAlih; }
        if (!isset($this->daftarLayanan()[$layananAlih])) { $layananAlih = ''; }
        if ((string) $f3->get('GET.buat') === '1') {
            $f3->reroute('/po-kegiatan/pilih?jenis=' . ($layananAlih !== '' ? $layananAlih : 'sertifikasi'));
            return;
        }
        $tabAlih = strtolower(trim((string) $f3->get('GET.tab')));
        $paramAlih = [];
        if ($layananAlih !== '') { $paramAlih[] = 'divisi=' . rawurlencode($layananAlih); }
        if ($tabAlih === 'draft') { $paramAlih[] = 'tab=draft'; } elseif ($tabAlih === 'terkirim') { $paramAlih[] = 'tab=berjalan'; }
        foreach (['q', 'bulan', 'tahun', 'semua'] as $kAlih) {
            $vAlih = (string) $f3->get('GET.' . $kAlih);
            if ($vAlih !== '') { $paramAlih[] = $kAlih . '=' . rawurlencode($vAlih); }
        }
        $f3->reroute('/po-kegiatan' . ($paramAlih ? '?' . implode('&', $paramAlih) : ''));
        return;
        $this->kendalaSkema();
        // kolom id_arsip_surat (order PO Pengujian) dipakai query daftar di bawah -- pastikan sudah ada
        try { \PoPengujian::pastikan($this->db); } catch (\Throwable $e) { error_log('[PO Index] ' . $e->getMessage()); }
        // kolom tanggal_dikirim (waktu PO dikirim, otomatis); dipakai tampilan "Dikirim pada" & filter bulan PO terkirim
        $adaTglKirim = false;
        try { $adaTglKirim = \PoSchema::pastikanTanggalDikirim($this->db); } catch (\Throwable $e) { error_log('[PO Index] ' . $e->getMessage()); }

        // kolom daftar_order (PO Pengujian dengan banyak order); dipakai hanya bila ada
        $adaDaftarOrder = false;
        try {
            $kol = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'daftar_order'");
            $adaDaftarOrder = !empty($kol);
        } catch (\Throwable $e) { error_log('[PO Index] ' . $e->getMessage()); }

        $semuaLayanan = $this->daftarLayanan();
        $terkunci = $this->layananTerkunci();
        $layanan = $terkunci !== null ? $terkunci : strtolower(trim((string) $f3->get('GET.layanan')));
        if ($layanan !== '' && !isset($semuaLayanan[$layanan])) {
            $layanan = '';
        }

        $tab = strtolower(trim((string) $f3->get('GET.tab')));
        if (!in_array($tab, ['semua', 'draft', 'terkirim'], true)) {   // 'semua' = Draft + Terkirim
            $tab = 'draft';
        }

        // Sama dengan PO OPTI: tab Draft -> default tampilkan semua; tab Terkirim -> default bulan berjalan
        $semuaGet = $f3->get('GET.semua');
        $tampilkanSemua = ($semuaGet === null || $semuaGet === '') ? in_array($tab, ['semua', 'draft'], true) : ($semuaGet === '1');
        $bulan = $this->intBetween($f3->get('GET.bulan'), 1, 12, (int) date('n'));
        $tahun = $this->intBetween($f3->get('GET.tahun'), 2000, 2100, (int) date('Y'));

        $q = trim((string) $f3->get('GET.q'));
        $q = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);

        // ---- WHERE dasar: PO non-OPTI ----
        // PO yang belum dikirim belum bernomor: tanggalnya = tanggal pembuatan; PO bernomor: tanggal PO (= tanggal kirim)
        $kolomTanggal = $adaTglKirim
            ? "CASE WHEN p.nomor_po IS NULL OR p.nomor_po = '' THEN DATE(p.created_at) ELSE COALESCE(DATE(p.tanggal_dikirim), p.tanggal_po, DATE(p.created_at)) END"
            : "CASE WHEN p.nomor_po IS NULL OR p.nomor_po = '' THEN DATE(p.created_at) ELSE COALESCE(p.tanggal_po, DATE(p.created_at)) END";
        $dasar = "p.layanan IS NOT NULL AND p.layanan NOT LIKE 'opti-%'";
        $dasarParams = [];
        if ($layanan !== '') {
            $dasar .= " AND p.layanan = ?";
            $dasarParams[] = $layanan;
        }

        if ($tab === 'semua') {
            $where = $dasar . " AND p.status IN ('draft', 'terkirim')";
            $params = $dasarParams;
        } else {
            $where = $dasar . " AND p.status = ?";
            $params = array_merge($dasarParams, [$tab]);
        }
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where .= " AND (p.nomor_po LIKE ? OR p.judul_kegiatan LIKE ? OR a.nomor_order LIKE ? OR a.no_id_order LIKE ? OR c.nmcustomer LIKE ? OR p.nama_perusahaan LIKE ? OR s.nomor_surat LIKE ?" . ($adaDaftarOrder ? " OR p.daftar_order LIKE ?" : '') . $this->sqlCariNoOrderPengujian($adaDaftarOrder) . ")";
            for ($k = 0; $k < ($adaDaftarOrder ? 8 : 7); $k++) { $params[] = $like; }
            $params[] = $like;   // No_order di tb_penerimaan_contoh (khusus PO Pengujian)
        }
        if (!$tampilkanSemua) {
            $where .= " AND {$kolomTanggal} IS NOT NULL AND MONTH({$kolomTanggal}) = ? AND YEAR({$kolomTanggal}) = ?";
            $params[] = $bulan;
            $params[] = $tahun;
        }

        $this->ensureDatabaseSertifikasi();
        $dbName = $this->namaDbSertifikasi();
        $from = "FROM po_kegiatan p
                 LEFT JOIN `{$dbName}`.`tb_arsip_sertifikasi` a ON p.layanan = '" . \PoSchema::SERTIFIKASI . "' AND a.id_arsip_sertifikasi = p.order_id
                 LEFT JOIN tb_arsipsurat s ON p.layanan = '" . \PoPengujian::LAYANAN . "' AND s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = COALESCE(a.id_customer, s.id_customer)";
        // Cadangan bila database SISERTIFIKASI tidak terbaca: daftar tetap tampil, tanpa No. Order & Mitra
        $fromTanpaOrder = "FROM po_kegiatan p
                 LEFT JOIN (SELECT NULL AS id_customer, NULL AS nomor_order, NULL AS no_id_order) a ON 1 = 0
                 LEFT JOIN tb_arsipsurat s ON p.layanan = '" . \PoPengujian::LAYANAN . "' AND s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = COALESCE(a.id_customer, s.id_customer)";

        $perHalaman = 10;
        $total = 0;
        $rows = [];
        $halaman = max(1, (int) $f3->get('GET.page'));
        $peringatan = '';
        foreach ([$from, $fromTanpaOrder] as $idx => $fromSql) {
            try {
                $res = $this->db->exec("SELECT COUNT(*) AS c {$fromSql} WHERE {$where}", $this->indeks($params));
                $total = (int) ($res[0]['c'] ?? 0);
                $totalHalaman = max(1, (int) ceil($total / $perHalaman));
                if ($halaman > $totalHalaman) { $halaman = $totalHalaman; }
                $offset = ($halaman - 1) * $perHalaman;
                $rows = $this->db->exec(
                    "SELECT p.id, p.layanan, p.nomor_po, p.tanggal_po, " . ($adaTglKirim ? 'p.tanggal_dikirim, ' : '') . "p.judul_kegiatan, p.status, p.order_id, p.created_at, p.updated_at, p.nama_perusahaan, p.jenis," . ($adaDaftarOrder ? ' p.daftar_order,' : '') . "
                            a.nomor_order, a.no_id_order, s.nomor_surat, c.nmcustomer, c.pt_cv
                     {$fromSql}
                     WHERE {$where}
                     ORDER BY COALESCE(p.updated_at, p.created_at) DESC, p.id DESC
                     LIMIT {$perHalaman} OFFSET {$offset}",
                    $this->indeks($params)
                );
                if ($idx === 1) {
                    $peringatan = 'Database ' . $dbName . ' tidak terbaca, kolom No. Order & Mitra dikosongkan.';
                }
                break;
            } catch (\Throwable $e) {
                error_log('[PO Index] gagal membaca daftar PO: ' . $e->getMessage());
                $total = 0; $rows = [];
            }
        }
        $totalHalaman = max(1, (int) ceil($total / $perHalaman));

        $daftar = $this->petakanBarisDaftar($rows, ($halaman - 1) * $perHalaman, $semuaLayanan, $f3);

        // ---- jumlah per tab (tidak ikut filter bulan/pencarian, tetap ikut filter layanan) ----
        $tabCounts = ['semua' => 0, 'draft' => 0, 'terkirim' => 0];
        $totalPo = 0; $totalDisetujui = 0; // untuk 4 kartu ringkasan di atas daftar
        try {
            $rc = $this->db->exec(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN p.status = 'draft' THEN 1 ELSE 0 END) AS draft,
                        SUM(CASE WHEN p.status = 'terkirim' THEN 1 ELSE 0 END) AS terkirim,
                        SUM(CASE WHEN p.status IN ('disetujui', 'disetujui_mitra') THEN 1 ELSE 0 END) AS disetujui
                 FROM po_kegiatan p WHERE {$dasar}",
                $this->indeks($dasarParams)
            );
            $tabCounts['draft'] = (int) ($rc[0]['draft'] ?? 0);
            $tabCounts['terkirim'] = (int) ($rc[0]['terkirim'] ?? 0);
            $tabCounts['semua'] = $tabCounts['draft'] + $tabCounts['terkirim'];
            $totalPo = (int) ($rc[0]['total'] ?? 0);
            $totalDisetujui = (int) ($rc[0]['disetujui'] ?? 0);
        } catch (\Throwable $e) {
            error_log('[PO Index] gagal menghitung tab: ' . $e->getMessage());
        }

        // ---- notif: order sertifikasi yang belum dibuatkan PO -> masuk ke Pusat Pemberitahuan (lonceng + bubble) ----
        // dijalankan sebelum render() supaya langsung muncul di bubble/lonceng halaman ini juga
        if (!$this->terlarangRoleLayananLain()) {
            $this->sinkronNotifOrderBelumPo(); // notifikasi order Sertifikasi bukan urusan role layanan lain
        }

        $daftarLayananView = [];
        foreach ($semuaLayanan as $slug => $label) {
            $daftarLayananView[] = ['slug' => $slug, 'label' => $label];
        }
        $tahunIni = (int) date('Y');
        $daftarTahun = range($tahunIni + 1, min(2024, $tahun));

        $f3->set('daftar_po', $daftar);
        $f3->set('tab_aktif', $tab);
        $f3->set('tab_counts', $tabCounts);
        $f3->set('total_po', $totalPo);
        $f3->set('total_perlu_tindakan', $tabCounts['draft']);
        $f3->set('total_berjalan', $tabCounts['terkirim']);
        $f3->set('total_disetujui', $totalDisetujui);
        $f3->set('layanan', $layanan);
        $f3->set('layanan_list', $daftarLayananView);
        $f3->set('bisa_pilih_layanan', $terkunci === null);
        $f3->set('bisa_buat_po', true); // tombol Tambah PO Baru: semua role layanan non-OPTI, termasuk Ketua Tim Sertifikasi (edit PO lama tetap tinjau saja, lihat url_edit)
        $f3->set('nama_layanan_tampilan', $layanan === '' ? 'Semua Layanan' : $semuaLayanan[$layanan]);
        $f3->set('bulan_filter', $bulan);
        $f3->set('tahun_filter', $tahun);
        $f3->set('daftar_tahun', $daftarTahun);
        $f3->set('tampilkan_semua', $tampilkanSemua);
        $f3->set('q', $q);
        $f3->set('q_url', rawurlencode($q));
        $f3->set('total_baris', $total);
        $f3->set('total_halaman', $totalHalaman);
        $f3->set('halaman_saat_ini', $halaman);
        $f3->set('peringatan_index', $peringatan);

        $this->render('petunjuk_operasional/index.html', 'Daftar PO Layanan', 'po_layanan');
    }

    /** Lama jadwal dari JSON jadwal PO: [label "N Bulan" / "N Hari", tooltip]. Kosong bila tanggal mulai / selesai belum diisi. */
    protected static function ringkasJadwal($raw) {
        $jd = json_decode((string) $raw, true);
        if (!is_array($jd)) { return ['', '']; }
        $blok = [$jd];
        if (isset($jd['extra']) && is_array($jd['extra'])) { foreach ($jd['extra'] as $ex) { if (is_array($ex)) { $blok[] = $ex; } } }
        $ok = function ($v) { $v = (string) $v; return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false; };
        $mulai = ''; $selesai = '';
        foreach ($blok as $b) {
            $m = isset($b['mulai']) ? (string) $b['mulai'] : ''; $s = isset($b['selesai']) ? (string) $b['selesai'] : '';
            if ($ok($m) && ($mulai === '' || $m < $mulai)) { $mulai = $m; }
            if ($ok($s) && ($selesai === '' || $s > $selesai)) { $selesai = $s; }
        }
        if ($mulai !== '' && $selesai !== '' && $selesai >= $mulai) {
            try {
                $a = new \DateTime($mulai); $z = new \DateTime($selesai); $z->modify('+1 day');
                $d = $a->diff($z);
                $bln = ($d->y * 12) + $d->m; $hr = (int) $d->d;
                $label = $bln > 0 ? ($bln . ' Bulan' . ($hr > 0 ? ' ' . $hr . ' Hari' : '')) : ($hr . ' Hari');
                return [$label, 'Jadwal pelaksanaan ' . date('d/m/Y', strtotime($mulai)) . ' s.d. ' . date('d/m/Y', strtotime($selesai)) . ' (' . (int) $d->days . ' hari)'];
            } catch (\Throwable $e) { return ['', '']; }
        }
        $bk = isset($jd['bulanKerja']) ? (float) $jd['bulanKerja'] : 0; $hh = isset($jd['hari']) ? (int) $jd['hari'] : 0;
        if ($bk > 0) { return [rtrim(rtrim(number_format($bk, 1, '.', ''), '0'), '.') . ' Bulan', 'Lama jadwal pelaksanaan']; }
        if ($hh > 0) { return [$hh . ' Hari', 'Lama jadwal pelaksanaan']; }
        return ['', ''];
    }

    /** Susun baris hasil query daftar PO layanan menjadi baris tampilan (dipakai index() dan ambilGabungan()). */
    protected function petakanBarisDaftar(array $rows, $noAwal, array $semuaLayanan, $f3) {
        $daftar = [];
        $no = (int) $noAwal;
        // Lama jadwal PO (po_kegiatan.jadwal: mulai/selesai) untuk lencana "N Bulan" di kolom No. & Tgl Order, sama seperti baris OPTI
        $jadwalRingkas = [];
        $idJd = [];
        foreach ($rows as $r) { $idJd[] = (int) $r['id']; }
        if ($idJd) {
            try {
                foreach ($this->db->exec('SELECT id, jadwal FROM po_kegiatan WHERE id IN (' . implode(',', $idJd) . ')') as $x) { $jadwalRingkas[(int) $x['id']] = self::ringkasJadwal(isset($x['jadwal']) ? $x['jadwal'] : ''); }
            } catch (\Throwable $e) { /* kolom jadwal belum ada: lencana lama jadwal dikosongkan */ }
        }
        // PO Kalibrasi & Pendampingan Teknis: nomor order disimpan di po_kegiatan.order_nomor (satu query untuk semua baris halaman ini)
        $nomorOrderKal = [];
        $idKal = [];
        foreach ($rows as $r) { if (in_array((string) $r['layanan'], ['kalibrasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true)) { $idKal[] = (int) $r['id']; } }
        if ($idKal) {
            try {
                $rk = $this->db->exec('SELECT id, order_nomor FROM po_kegiatan WHERE id IN (' . implode(',', $idKal) . ')');
                foreach ($rk as $x) { $nomorOrderKal[(int) $x['id']] = trim((string) $x['order_nomor']); }
            } catch (\Throwable $e) { /* kolom order_nomor belum ada (belum ada PO Kalibrasi tersimpan): dikosongkan */ }
        }
        // PO Pendampingan Teknis: Estimasi Biaya = Total Penerimaan di Rencana Anggaran Biaya (po_kegiatan.rab -> masuk[]), hitungan sama dengan form
        $totalPenPp = [];
        $idPp = [];
        foreach ($rows as $r) { if ((string) $r['layanan'] === 'pendampingan_teknis') { $idPp[] = (int) $r['id']; } }
        if ($idPp) {
            try {
                foreach ($this->db->exec('SELECT id, rab FROM po_kegiatan WHERE id IN (' . implode(',', $idPp) . ')') as $x) {
                    $rab = json_decode((string) ($x['rab'] ?? ''), true);
                    $tot = 0.0;
                    if (is_array($rab) && !empty($rab['masuk']) && is_array($rab['masuk'])) {
                        foreach ($rab['masuk'] as $m) {
                            if (!is_array($m)) { continue; }
                            $tarif = (float) ($m['tarif'] ?? 0);
                            if ($tarif > 0) { $tot += round(((float) ($m['qty'] ?? 0) ?: 1) * ((float) ($m['hari'] ?? 0) ?: 1) * $tarif); }
                            else { $tot += round((float) ($m['jumlah'] ?? 0)); }
                        }
                    }
                    $totalPenPp[(int) $x['id']] = $tot;
                }
            } catch (\Throwable $e) { /* kolom rab belum ada: Estimasi Biaya dikosongkan */ }
        }
        // PO Pendampingan Teknis: daftar order per PO (nomor + tanggal order). Satu PO bisa memuat banyak order (tabel penghubung po_pendampingan_order).
        $ordPp = [];
        if ($idPp) {
            $petaOrdPp = [];
            try {
                foreach ($this->db->exec('SELECT po_id, order_id, order_nomor FROM `po_pendampingan_order` WHERE po_id IN (' . implode(',', $idPp) . ') ORDER BY po_id ASC, urut ASC, id ASC') as $x) {
                    $petaOrdPp[(int) $x['po_id']][] = [(int) $x['order_id'], trim((string) $x['order_nomor'])];
                }
            } catch (\Throwable $e) { /* tabel penghubung belum ada: PO lama memakai po_kegiatan.order_id */ }
            foreach ($rows as $r) {
                $pidP = (int) $r['id'];
                if ((string) $r['layanan'] === 'pendampingan_teknis' && empty($petaOrdPp[$pidP]) && (int) ($r['order_id'] ?? 0) > 0) { $petaOrdPp[$pidP][] = [(int) $r['order_id'], trim((string) ($nomorOrderKal[$pidP] ?? ''))]; }
            }
            $tglOrdPp = [];
            foreach ($petaOrdPp as $pidP => $lstP) {
                foreach ($lstP as $oP) {
                    $oidP = $oP[0];
                    if (!array_key_exists($oidP, $tglOrdPp)) {
                        $tglOrdPp[$oidP] = ['no' => '', 'tgl' => '', 't' => 0.0, 'b' => 0.0];
                        try {
                            $dO = \PoPendampingan::satu($this->db, $oidP);
                            if ($dO) {
                                $tO = (string) (!empty($dO['tgl_simpan']) ? $dO['tgl_simpan'] : (isset($dO['tgl_mulai']) ? $dO['tgl_mulai'] : ''));
                                $tglOrdPp[$oidP] = ['no' => trim((string) ($dO['nomor'] ?? '')), 'tgl' => ($tO !== '' && strtotime($tO)) ? date('d/m/Y', strtotime($tO)) : '', 't' => (float) ($dO['total_bayar'] ?? 0), 'b' => (float) ($dO['terbayar'] ?? 0)];   // biaya & pembayaran order (total_bayar, total_bayar_terbayar)
                            }
                        } catch (\Throwable $e) { /* order tidak terbaca: tanggal dikosongkan */ }
                    }
                    $noP = $oP[1] !== '' ? $oP[1] : $tglOrdPp[$oidP]['no'];
                    $ordPp[$pidP][] = ['no' => $noP !== '' ? $noP : '(belum ada No. Order)', 'tgl' => $tglOrdPp[$oidP]['tgl'], 't' => $tglOrdPp[$oidP]['t'], 'b' => $tglOrdPp[$oidP]['b']];
                }
            }
        }
        // PO Uji Profisiensi: daftar order per PO (nomor, tanggal order, mitra). Satu PO bisa memuat banyak order (tabel penghubung po_uji_profisiensi_order).
        $ordUp = [];
        $idUp = [];
        foreach ($rows as $r) { if ((string) $r['layanan'] === 'uji_profesiensi') { $idUp[] = (int) $r['id']; } }
        if ($idUp) {
            $petaOrdUp = [];
            try {
                foreach ($this->db->exec('SELECT po_id, order_id, order_nomor FROM `po_uji_profisiensi_order` WHERE po_id IN (' . implode(',', $idUp) . ') ORDER BY po_id ASC, urut ASC, id ASC') as $x) {
                    $petaOrdUp[(int) $x['po_id']][] = [(int) $x['order_id'], trim((string) $x['order_nomor'])];
                }
            } catch (\Throwable $e) { /* tabel penghubung belum ada: PO lama memakai po_kegiatan.order_id */ }
            foreach ($rows as $r) {
                $pidU = (int) $r['id'];
                if ((string) $r['layanan'] === 'uji_profesiensi' && empty($petaOrdUp[$pidU]) && (int) ($r['order_id'] ?? 0) > 0) { $petaOrdUp[$pidU][] = [(int) $r['order_id'], trim((string) ($nomorOrderKal[$pidU] ?? ''))]; }
            }
            $cacheOrdUp = [];
            foreach ($petaOrdUp as $pidU => $lstU) {
                foreach ($lstU as $oU) {
                    $oidU = $oU[0];
                    if (!array_key_exists($oidU, $cacheOrdUp)) {
                        $cacheOrdUp[$oidU] = ['no' => '', 'tgl' => '', 'mitra' => '', 't' => 0.0, 'b' => 0.0];
                        try {
                            $dU = \PoUjiProfisiensi::satu($this->db, $oidU);
                            if ($dU) {
                                $tU = (string) (!empty($dU['tgl_order']) ? $dU['tgl_order'] : (!empty($dU['tgl_simpan']) ? $dU['tgl_simpan'] : ''));
                                $cacheOrdUp[$oidU] = ['no' => trim((string) ($dU['nomor'] ?? '')), 'tgl' => ($tU !== '' && strtotime($tU)) ? date('d/m/Y', strtotime($tU)) : '', 'mitra' => trim((string) ($dU['mitra'] ?? '')), 't' => (float) ($dU['total_bayar'] ?? 0), 'b' => (float) ($dU['terbayar'] ?? 0)];
                            }
                        } catch (\Throwable $e) { /* order tidak terbaca: tanggal / mitra dikosongkan */ }
                    }
                    $noU = $oU[1] !== '' ? $oU[1] : $cacheOrdUp[$oidU]['no'];
                    $ordUp[$pidU][] = ['no' => $noU !== '' ? $noU : '(belum ada No. Order)', 'tgl' => $cacheOrdUp[$oidU]['tgl'], 'mitra' => $cacheOrdUp[$oidU]['mitra'], 't' => $cacheOrdUp[$oidU]['t'], 'b' => $cacheOrdUp[$oidU]['b']];
                }
            }
        }
        // PO Pengujian: Estimasi Biaya = jumlah biaya struktural (biaya kerja sama) order di PO ini (database). Hanya bila order belum punya biaya: Total Pengeluaran di RAB (isi manual maupun Excel).
        $estPengujian = [];
        $petaBiayaPg = []; $petaBayarPg = []; $bayarPg = []; $adaBayarPg = false;   // PO Pengujian: biaya & pembayaran per order (tb_arsipsurat), pembayaran per PO
        $perPo = [];
        $idOrderPg = [];
        $orderPc = [];
        $daftarPc = [];   // PO Pengujian: daftar order (No_order + Tanggal_order) per PO, dipakai lencana "N order"
        $snapNoPg = [];
        $snapMitraPg = [];   // nama mitra per order (snapshot di po_kegiatan.daftar_order)
        $idPg = [];
        foreach ($rows as $r) { if ((string) $r['layanan'] === \PoPengujian::LAYANAN) { $idPg[] = (int) $r['id']; } }
        if ($idPg) {
            try {
                foreach ($this->db->exec('SELECT * FROM po_kegiatan WHERE id IN (' . implode(',', $idPg) . ')') as $x) {
                    $nilai = 0.0;
                    try {
                        $rabPg = json_decode((string) ($x['rab'] ?? ''), true);
                        if (is_array($rabPg) && !empty($rabPg['sumber']['total_pengeluaran'])) { $nilai = (float) $rabPg['sumber']['total_pengeluaran']; }   // RAB dari Excel
                        if ($nilai <= 0 && class_exists('PoPengujianDokumen') && is_array($rabPg)) {
                            $hPg = \PoPengujianDokumen::hitung(\PoPengujianDokumen::dariBaris($x));
                            $nilai = isset($hPg['total']) ? (float) $hPg['total'] : 0.0;   // RAB isi manual
                        }
                    } catch (\Throwable $e) { $nilai = 0.0; }
                    $idsO = [];
                    $dO = json_decode((string) ($x['daftar_order'] ?? ''), true);
                    if ($nilai > 0) { $estPengujian[(int) $x['id']] = $nilai; }
                    if (true) {   // id order PO ini: dipakai biaya struktural (bila belum ada RAB) dan No. & Tgl Order dari tb_penerimaan_contoh
                        if (is_array($dO) && !empty($dO['items']) && is_array($dO['items'])) { foreach ($dO['items'] as $itO) { if (is_array($itO) && (int) ($itO['id'] ?? 0) > 0) { $idsO[(int) $itO['id']] = true; $snapNoPg[(int) $x['id']][(int) $itO['id']] = trim((string) ($itO['nomor_surat'] ?? '')); $snapMitraPg[(int) $x['id']][(int) $itO['id']] = trim((string) ($itO['mitra'] ?? '')); } } }
                        if (!$idsO && (int) ($x['id_arsip_surat'] ?? 0) > 0) { $idsO[(int) $x['id_arsip_surat']] = true; }
                        if ($idsO) { $idOrderPg[(int) $x['id']] = array_keys($idsO); $perPo[(int) $x['id']] = array_keys($idsO); }   // biaya order di DB selalu dicek dulu; $nilai (RAB) cadangan
                    }
                }
                if ($perPo) {
                    $semuaId = [];
                    foreach ($perPo as $lst) { foreach ($lst as $iO) { $semuaId[$iO] = true; } }
                    $peta = [];
                    foreach ($this->db->exec('SELECT id_arsip, struktural_biaya_kerjasama AS biaya FROM tb_arsipsurat WHERE id_arsip IN (' . implode(',', array_map('intval', array_keys($semuaId))) . ')') as $bO) {
                        $v = \PoPengujian::angkaBiaya($bO['biaya']); if ($v !== null && $v > 0) { $peta[(int) $bO['id_arsip']] = $v; }
                    }
                    $petaBiayaPg = $peta;
                    // pembayaran order (struktural_bayar_kerjasama): dibaca terpisah dan hanya bila kolomnya ada, supaya biaya tetap tampil walau kolom ini belum ada
                    try {
                        $cxB = $this->db->exec("SHOW COLUMNS FROM tb_arsipsurat LIKE 'struktural_bayar_kerjasama'");
                        if (!empty($cxB)) {
                            foreach ($this->db->exec('SELECT id_arsip, struktural_bayar_kerjasama AS bayar FROM tb_arsipsurat WHERE id_arsip IN (' . implode(',', array_map('intval', array_keys($semuaId))) . ')') as $bB) {
                                $vb = \PoPengujian::angkaBiaya($bB['bayar']); $petaBayarPg[(int) $bB['id_arsip']] = ($vb !== null && $vb > 0) ? $vb : 0.0;
                            }
                            $adaBayarPg = true;
                        }
                    } catch (\Throwable $e) { $adaBayarPg = false; $petaBayarPg = []; }
                    foreach ($perPo as $pidO => $lst) {
                        $t = 0.0; foreach ($lst as $iO) { if (isset($peta[$iO])) { $t += $peta[$iO]; } }
                        if ($t > 0) {
                            $estPengujian[$pidO] = $t;
                            if ($adaBayarPg) { $bPo = 0.0; foreach ($lst as $iO) { if (isset($petaBayarPg[$iO])) { $bPo += $petaBayarPg[$iO]; } } $bayarPg[$pidO] = $bPo; }
                        }
                    }
                }
            } catch (\Throwable $e) { /* kolom belum ada: Estimasi Biaya dikosongkan */ }
            // PO Pengujian: No. & Tgl Order = No_order dan Tanggal_order di tb_penerimaan_contoh (baris terbaru per surat / id_arsip)
            try {
                $semuaA = [];
                foreach ($idOrderPg as $lstA) { foreach ($lstA as $iA) { $semuaA[$iA] = true; } }
                if ($semuaA) {
                    $pcTerbaru = [];
                    foreach ($this->db->exec('SELECT id_pc, id_arsip, No_order, Tanggal_order FROM tb_penerimaan_contoh WHERE id_arsip IN (' . implode(',', array_map('intval', array_keys($semuaA))) . ') ORDER BY id_pc ASC') as $pc) {
                        // baris terbaru yang terisi menang; kolom yang kosong di baris terbaru diambil dari baris sebelumnya
                        $kA = (int) $pc['id_arsip'];
                        if (!isset($pcTerbaru[$kA])) { $pcTerbaru[$kA] = ['No_order' => '', 'Tanggal_order' => '']; }
                        if (trim((string) ($pc['No_order'] ?? '')) !== '') { $pcTerbaru[$kA]['No_order'] = $pc['No_order']; }
                        $tPc = trim((string) ($pc['Tanggal_order'] ?? ''));
                        if ($tPc !== '' && strpos($tPc, '0000') !== 0) { $pcTerbaru[$kA]['Tanggal_order'] = $tPc; }
                    }
                    foreach ($idOrderPg as $pidA => $lstA) {
                        $noA = ''; $tglA = '';
                        if (count($lstA) === 1 && isset($pcTerbaru[$lstA[0]])) {
                            $pcA = $pcTerbaru[$lstA[0]];
                            $noA = trim((string) ($pcA['No_order'] ?? ''));
                            $tA = (string) ($pcA['Tanggal_order'] ?? '');
                            $tA = trim($tA);
                            if ($tA !== '' && strpos($tA, '0000') !== 0) {
                                if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})#', $tA, $mT)) { $tglA = sprintf('%02d/%02d/%04d', $mT[3], $mT[2], $mT[1]); }       // 2026-10-03 (+ jam)
                                elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})#', $tA, $mT)) { $tglA = sprintf('%02d/%02d/%04d', $mT[1], $mT[2], $mT[3]); }   // 03/10/2026
                                else { $tglA = $tA; }   // format lain (mis. teks bulan): tampil apa adanya
                            }
                        }
                        $orderPc[$pidA] = ['no' => $noA, 'tgl' => $tglA];
                    }
                    // daftar semua order per PO (untuk PO dengan 2 order atau lebih)
                    $fmtTglPc = function ($tA) {
                        $tA = trim((string) $tA);
                        if ($tA === '' || strpos($tA, '0000') === 0) { return ''; }
                        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})#', $tA, $mT)) { return sprintf('%02d/%02d/%04d', $mT[3], $mT[2], $mT[1]); }
                        if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})#', $tA, $mT)) { return sprintf('%02d/%02d/%04d', $mT[1], $mT[2], $mT[3]); }
                        return $tA;
                    };
                    // nama mitra order yang snapshot-nya kosong: dibaca dari tb_arsipsurat -> tb_customer (hanya untuk PO banyak order)
                    $mitraDbPg = [];
                    try {
                        $perluMitra = [];
                        foreach ($idOrderPg as $pidA => $lstA) { if (count($lstA) < 2) { continue; } foreach ($lstA as $iA) { if (empty($snapMitraPg[$pidA][$iA])) { $perluMitra[(int) $iA] = true; } } }
                        if ($perluMitra) {
                            foreach ($this->db->exec('SELECT s.id_arsip, c.nmcustomer, c.pt_cv FROM tb_arsipsurat s LEFT JOIN tb_customer c ON c.id_customer = s.id_customer WHERE s.id_arsip IN (' . implode(',', array_map('intval', array_keys($perluMitra))) . ')') as $mD) {
                                $mitraDbPg[(int) $mD['id_arsip']] = trim((string) \Customer::formatNamaPerusahaan($mD['pt_cv'] ?? '', $mD['nmcustomer'] ?? ''));
                            }
                        }
                    } catch (\Throwable $e) { $mitraDbPg = []; }
                    foreach ($idOrderPg as $pidA => $lstA) {
                        if (count($lstA) < 2) { continue; }
                        $lstOut = [];
                        foreach ($lstA as $iA) {
                            $pcA = isset($pcTerbaru[$iA]) ? $pcTerbaru[$iA] : ['No_order' => '', 'Tanggal_order' => ''];
                            $noL = trim((string) ($pcA['No_order'] ?? ''));
                            if ($noL === '' && !empty($snapNoPg[$pidA][$iA])) { $noL = $snapNoPg[$pidA][$iA]; }   // belum ada No_order: pakai nomor surat order
                            if ($noL === '') { $noL = '(belum ada No. Order)'; }
                            $lstOut[] = ['no' => $noL, 'tgl' => $fmtTglPc($pcA['Tanggal_order'] ?? ''), 'mitra' => (!empty($snapMitraPg[$pidA][$iA]) ? $snapMitraPg[$pidA][$iA] : (isset($mitraDbPg[$iA]) ? $mitraDbPg[$iA] : '')), 't' => isset($petaBiayaPg[$iA]) ? (float) $petaBiayaPg[$iA] : 0.0, 'b' => isset($petaBayarPg[$iA]) ? (float) $petaBayarPg[$iA] : 0.0];
                        }
                        $daftarPc[$pidA] = $lstOut;
                    }
                }
            } catch (\Throwable $e) { /* tb_penerimaan_contoh tidak terbaca: kolom No. & Tgl Order memakai nilai lama */ }
        }
        foreach ($rows as $r) {
            $slug = (string) $r['layanan'];
            $order = trim((string) ($r['nomor_order'] ?? ''));
            if ($order === '' && in_array($slug, ['kalibrasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true)) { $order = isset($nomorOrderKal[(int) $r['id']]) ? $nomorOrderKal[(int) $r['id']] : ''; }
            if ($order === '') { $order = trim((string) ($r['no_id_order'] ?? '')); }
            if ($order === '') { $order = trim((string) ($r['nomor_surat'] ?? '')); } // Pengujian: nomor surat permintaan (order dari tb_arsipsurat)
            $tglOrderPg = '';
            if ($slug === \PoPengujian::LAYANAN && isset($orderPc[(int) $r['id']])) {   // Pengujian: No_order + Tanggal_order dari tb_penerimaan_contoh (PO banyak order tetap "N order")
                if ($orderPc[(int) $r['id']]['no'] !== '') { $order = $orderPc[(int) $r['id']]['no']; }
                $tglOrderPg = $orderPc[(int) $r['id']]['tgl'];
            }
            // PO Pengujian untuk banyak order: kolom No. Order = jumlah order, Mitra = teks yang diisi di form PO
            $banyakOrder = 0;
            if (!empty($r['daftar_order'])) {
                $dOrder = json_decode((string) $r['daftar_order'], true);
                if (is_array($dOrder) && !empty($dOrder['items']) && is_array($dOrder['items']) && count($dOrder['items']) > 1) { $banyakOrder = count($dOrder['items']); }
            }
            if ($banyakOrder > 1) { $order = $banyakOrder . ' order'; }
            $listPgOrder = [];   // daftar order untuk lencana "N order" (Pengujian dan Pendampingan Teknis)
            if ($slug === \PoPengujian::LAYANAN && !empty($daftarPc[(int) $r['id']])) { $listPgOrder = $daftarPc[(int) $r['id']]; }
            if ($slug === 'pendampingan_teknis' && !empty($ordPp[(int) $r['id']])) {
                $listPgOrder = $ordPp[(int) $r['id']];
                if (count($listPgOrder) === 1) { $tglOrderPg = $listPgOrder[0]['tgl']; }   // satu order: nomor dari po_kegiatan, tanggal dari data order
            }
            if ($slug === 'uji_profesiensi' && !empty($ordUp[(int) $r['id']])) {
                $listPgOrder = $ordUp[(int) $r['id']];
                if (count($listPgOrder) === 1 && strpos((string) $listPgOrder[0]['no'], ',') !== false) {
                    // PO lama yang menyimpan nomor order sebagai satu teks gabungan: dipecah jadi order terpisah (tampil "N order" seperti PO banyak order lain)
                    $pecOrd = \PoUjiProfisiensi::pecahTeksOrder($listPgOrder[0]['no']);
                    if (count($pecOrd) > 1) { $listPgOrder = []; foreach ($pecOrd as $nnP) { $listPgOrder[] = ['no' => $nnP, 'tgl' => '', 'mitra' => '', 't' => 0.0, 'b' => 0.0]; } }
                }
                if (count($listPgOrder) === 1) { $tglOrderPg = $listPgOrder[0]['tgl']; }   // satu order: tanggal dari data order
            }
            // PO Pengujian dengan 2 order atau lebih: daftar order untuk lencana/popup (cocok dengan kata kunci pencarian ditandai)
            $orderList = [];
            $orderCocok = 0;
            $cocokSembunyi = 0;
            if (count($listPgOrder) > 1) {
                $kataCari = trim((string) $f3->get('GET.q'));
                foreach ($listPgOrder as $iL => $itL) {
                    $cocokL = ($kataCari !== '' && stripos($itL['no'], $kataCari) !== false);
                    if ($cocokL) { $orderCocok++; if ($iL > 0) { $cocokSembunyi++; } }
                    $entL = ['no' => $itL['no'], 'tgl' => $itL['tgl'], 'mitra' => (string) ($itL['mitra'] ?? ''), 'cocok' => $cocokL ? 1 : 0, 'urut' => $iL];
                    if (($slug === \PoPengujian::LAYANAN || $slug === 'pendampingan_teknis' || $slug === 'uji_profesiensi') && isset($itL['t'])) {   // PO Pengujian & Pendampingan Teknis: biaya + status bayar per order, digabung di popup / daftar No. & Tgl Order
                        $tL = (float) $itL['t']; $bL = (float) ($itL['b'] ?? 0); $sL = max(0.0, $tL - $bL);
                        $entL['ada_biaya'] = $tL > 0 ? 1 : 0; $entL['biaya'] = 'Rp ' . number_format($tL, 0, ',', '.');
                        $entL['ada_bayar'] = (($adaBayarPg || $slug === 'pendampingan_teknis' || $slug === 'uji_profesiensi') && $tL > 0) ? 1 : 0;
                        $entL['terbayar'] = 'Rp ' . number_format($bL, 0, ',', '.'); $entL['sisa'] = 'Rp ' . number_format($sL, 0, ',', '.');
                        $entL['lunas'] = ($tL > 0 && $bL >= $tL) ? 1 : 0; $entL['ada_terbayar'] = $bL > 0 ? 1 : 0; $entL['ada_sisa'] = ($tL > 0 && $sL > 0) ? 1 : 0;
                    }
                    $orderList[] = $entL;
                }
                // yang cocok naik ke atas; sisanya urutan asli
                usort($orderList, function ($a, $b) { return ($b['cocok'] <=> $a['cocok']) ?: ($a['urut'] <=> $b['urut']); });
            }
            // Uji Profisiensi: daftar mitra unik (satu per order) untuk kolom Klien; layanan lain kosong
            $mitraListUp = [];
            if ($slug === 'uji_profesiensi') {
                foreach ($listPgOrder as $itM) { $nmM = trim((string) ($itM['mitra'] ?? '')); if ($nmM !== '' && !in_array($nmM, $mitraListUp, true)) { $mitraListUp[] = $nmM; } }
                if (count($mitraListUp) < 2) {   // PO lama: nama perusahaan tersimpan sebagai satu teks gabungan -> dipecah per mitra
                    $pecMit = \PoUjiProfisiensi::pecahTeksMitra(isset($r['nama_perusahaan']) ? $r['nama_perusahaan'] : '');
                    if (count($pecMit) > 1) { $mitraListUp = $pecMit; }
                }
            }
            // Pengujian banyak order: nama perusahaan per order (maksimal 2 tampil, selebihnya "dll.") untuk kolom Judul Kegiatan & Klien
            $mitraPgList = []; $mitraPgDll = 0;
            if ($slug === \PoPengujian::LAYANAN && count($listPgOrder) > 1) {
                foreach ($listPgOrder as $itMp) { $nmMp = trim((string) ($itMp['mitra'] ?? '')); if ($nmMp !== '' && !in_array($nmMp, $mitraPgList, true)) { $mitraPgList[] = $nmMp; } }
                if (count($mitraPgList) > 2) { $mitraPgDll = 1; $mitraPgList = array_slice($mitraPgList, 0, 2); }
            }
            if ($slug === 'uji_profesiensi' && count($mitraListUp) > 1) {   // Uji Profisiensi: nama perusahaan langsung (maksimal 2, selebihnya "dll."), tanpa lencana "N mitra"
                $mitraPgList = array_slice($mitraListUp, 0, 2); $mitraPgDll = count($mitraListUp) > 2 ? 1 : 0;
            }
            $sudahBernomor = trim((string) ($r['nomor_po'] ?? '')) !== '';
            $sah = function ($v) { $v = (string) $v; return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? strtotime($v) : null; };
            $tKirim = $sudahBernomor ? $sah($r['tanggal_dikirim'] ?? '') : null;
            $labelTgl = '-'; $dibuatBeda = '';
            if ($tKirim) {
                // PO yang tanggal dikirimnya tercatat otomatis: tanggal_po = tanggal PO dibuat (diisi user di form).
                // Tampil "Dikirim pada ..."; bila bulan/tahun tanggal PO berbeda, tampil juga "Dibuat ..."
                $labelTgl = 'Dikirim pada ' . date('d/m/Y', $tKirim);
                $tPo = $sah($r['tanggal_po'] ?? '');
                if ($tPo && date('Y-m', $tPo) !== date('Y-m', $tKirim)) { $dibuatBeda = 'Dibuat ' . date('d/m/Y', $tPo); }
            } elseif ($sudahBernomor) {
                // PO terkirim versi lama / layanan lain: tanggal_po = tanggal kirim; bila draft-nya dibuat di bulan berbeda, tampil tanggal dibuatnya
                $tPo = $sah($r['tanggal_po'] ?? '');
                if ($tPo) {
                    $labelTgl = 'Dikirim pada ' . date('d/m/Y', $tPo);
                    $tCreated = $sah($r['created_at'] ?? '');
                    if ($tCreated && date('Y-m', $tCreated) !== date('Y-m', $tPo)) { $dibuatBeda = 'Dibuat ' . date('d/m/Y', $tCreated); }
                }
            } else {
                // draft: PO Sertifikasi memakai Tanggal PO yang diisi user; lainnya tanggal pembuatan
                $tD = ($slug === \PoSchema::SERTIFIKASI) ? $sah($r['tanggal_po'] ?? '') : null;
                $tD = $tD ?: $sah($r['created_at'] ?? '');
                if ($tD) { $labelTgl = 'Dibuat ' . date('d/m/Y', $tD); }
            }
            $nilaiK = (isset($r['total_nilai_kontrak']) && $r['total_nilai_kontrak'] !== null && $r['total_nilai_kontrak'] !== '') ? (float) $r['total_nilai_kontrak'] : null;
            if ($slug === 'pendampingan_teknis' && !empty($totalPenPp[(int) $r['id']])) { $nilaiK = (float) $totalPenPp[(int) $r['id']]; }
            if ($slug === \PoPengujian::LAYANAN && !empty($estPengujian[(int) $r['id']])) { $nilaiK = (float) $estPengujian[(int) $r['id']]; }
            // PO Uji Profisiensi: Estimasi Biaya = jumlah total_bayar semua order di PO (tb_ujiprofisiensi), Terbayar = jumlah total_bayar_terbayar, Sisa = selisihnya; rincian per order untuk popup
            $terbayarUp = null; $sisaUpFmt = ''; $rinciUp = [];
            if ($slug === 'uji_profesiensi' && !empty($ordUp[(int) $r['id']])) {
                $sT = 0.0; $sB = 0.0;
                foreach ($ordUp[(int) $r['id']] as $itU) {
                    $tU = (float) $itU['t']; $bU = (float) $itU['b']; $sT += $tU; $sB += $bU;
                    $sisaU = max(0.0, $tU - $bU);
                    $rinciUp[] = ['no' => (string) $itU['no'], 'mitra' => (string) ($itU['mitra'] ?? ''), 'total' => 'Rp ' . number_format($tU, 0, ',', '.'), 'terbayar' => 'Rp ' . number_format($bU, 0, ',', '.'),
                                  'sisa' => 'Rp ' . number_format($sisaU, 0, ',', '.'), 'ada_terbayar' => $bU > 0 ? 1 : 0, 'lunas' => ($tU > 0 && $bU >= $tU) ? 1 : 0, 'ada_sisa' => $sisaU > 0 ? 1 : 0];
                }
                if ($sT > 0 || $sB > 0) {
                    $nilaiK = $sT; $terbayarUp = $sB;
                    if ($sT - $sB > 0) { $sisaUpFmt = 'Rp ' . number_format($sT - $sB, 0, ',', '.'); }
                } else { $rinciUp = []; }
            }
            // PO Pengujian: Terbayar / Sisa untuk kolom Estimasi Biaya (hanya bila angkanya dari biaya order di database dan kolom pembayarannya ada)
            $terbayarPg = null; $sisaPgFmt = ''; $lunasPg = 0;
            if ($slug === \PoPengujian::LAYANAN && isset($bayarPg[(int) $r['id']]) && $nilaiK > 0) {
                $terbayarPg = (float) $bayarPg[(int) $r['id']];
                if ($nilaiK - $terbayarPg > 0) { $sisaPgFmt = 'Rp ' . number_format($nilaiK - $terbayarPg, 0, ',', '.'); }
                $lunasPg = ($terbayarPg >= $nilaiK) ? 1 : 0;
            }
            // PO Pendampingan Teknis: Estimasi Biaya = jumlah total_bayar order di database (tb_arsip_pelatihan); Total Penerimaan RAB (Excel / isi manual) hanya bila order belum punya biaya
            if ($slug === 'pendampingan_teknis' && !empty($ordPp[(int) $r['id']])) {
                $sTp = 0.0; $sBp = 0.0;
                foreach ($ordPp[(int) $r['id']] as $itP) { $sTp += (float) ($itP['t'] ?? 0); $sBp += (float) ($itP['b'] ?? 0); }
                if ($sTp > 0) {
                    $nilaiK = $sTp; $terbayarPg = $sBp;
                    if ($sTp - $sBp > 0) { $sisaPgFmt = 'Rp ' . number_format($sTp - $sBp, 0, ',', '.'); }
                    $lunasPg = ($sBp >= $sTp) ? 1 : 0;
                }
            }
            $daftar[] = [
                'no_urut'       => ++$no,
                'po_id'         => (int) $r['id'],
                'nomor_po'      => (string) ($r['nomor_po'] ?? ''),
                'tanggal_po'    => $labelTgl,
                'dibuat_beda'   => $dibuatBeda,
                'judul'         => (string) ($r['judul_kegiatan'] ?? ''),
                'status'        => (string) $r['status'],
                'layanan'       => $slug,
                'jenis'         => trim((string) ($r['jenis'] ?? '')),
                'jadwal_tampil' => isset($jadwalRingkas[(int) $r['id']]) ? $jadwalRingkas[(int) $r['id']][0] : '',
                'jadwal_tip'    => isset($jadwalRingkas[(int) $r['id']]) ? $jadwalRingkas[(int) $r['id']][1] : '',
                'layanan_label' => $semuaLayanan[$slug] ?? ucfirst(str_replace('_', ' ', $slug)),
                'nomor_order'   => $order,
                'tanggal_order' => $tglOrderPg,
                'order_list'    => $orderList,
                'order_jml'     => count($orderList),
                'order_cocok'   => $orderCocok,
                'mitra_list'    => $mitraListUp,
                'mitra_jml'     => count($mitraListUp),
                // ringkasan untuk judul panel (Uji Profisiensi banyak order / mitra): "nomor pertama (+N order lain)"; kosong = pakai teks asli
                'order_ringkas' => (count($orderList) > 1 && $listPgOrder) ? ((string) $listPgOrder[0]['no'] . ' (+' . (count($orderList) - 1) . ' order lain)') : '',
                'mitra_ringkas' => (count($mitraListUp) > 1) ? ($mitraListUp[0] . ' (+' . (count($mitraListUp) - 1) . ' mitra lain)') : '',
                'mitra_pertama' => $mitraListUp ? $mitraListUp[0] : '',
                'mitra_pg_list' => $mitraPgList,
                'mitra_pg_dll'  => $mitraPgDll,
                'order_pertama' => $orderList ? (string) ($listPgOrder[0]['no']) : '',
                'order_pertama_tgl' => $orderList ? (string) ($listPgOrder[0]['tgl']) : '',
                'order_cocok_sembunyi' => (count($orderList) > 1) ? $cocokSembunyi : 0,
                // nilai kontrak & total terbayar (hanya order Sertifikasi yang punya angkanya; lainnya null)
                'nilai_kontrak' => $nilaiK,
                'up_rinci'      => $rinciUp,
                'up_jml'        => count($rinciUp),
                'up_sisa_fmt'   => $sisaUpFmt,
                'up_lunas'      => ($terbayarUp !== null && $nilaiK > 0 && $terbayarUp >= $nilaiK) ? 1 : 0,
                'pg_sisa_fmt'   => $sisaPgFmt,
                'pg_lunas'      => $lunasPg,
                'terbayar'      => $terbayarUp !== null ? $terbayarUp : ($terbayarPg !== null ? $terbayarPg : ((isset($r['total_bayar_kontrak']) && $r['total_bayar_kontrak'] !== null && $r['total_bayar_kontrak'] !== '') ? (float) $r['total_bayar_kontrak'] : null)),
                // mitra dari order (tb_customer); PO tanpa order (Pengujian lama): nama perusahaan yang diisi di form PO
                'mitra'         => ($banyakOrder > 1 && trim((string) ($r['nama_perusahaan'] ?? '')) !== '') ? trim((string) $r['nama_perusahaan'])
                                    : (($r['nmcustomer'] ?? '') !== '' || ($r['pt_cv'] ?? '') !== ''
                                    ? \Customer::formatNamaPerusahaan($r['pt_cv'] ?? '', $r['nmcustomer'] ?? '') : trim((string) ($r['nama_perusahaan'] ?? ''))),
                // baru layanan sertifikasi & pengujian yang punya form simpan/edit; layanan lain menyusul
                'url_edit'      => (!$this->isKetuaSertifikasi() && in_array($slug, [\PoSchema::SERTIFIKASI, \PoPengujian::LAYANAN, 'kalibrasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true)) ? $f3->get('BASE') . '/petunjuk-operasional/' . ($slug === 'pendampingan_teknis' ? 'pendampingan' : ($slug === 'uji_profesiensi' ? 'uji-profisiensi' : $slug)) . '/' . (int) $r['id'] . '/edit' : '',
                'url_lihat'     => in_array($slug, [\PoSchema::SERTIFIKASI, \PoPengujian::LAYANAN, 'kalibrasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true) ? $f3->get('BASE') . '/petunjuk-operasional/' . ($slug === 'pendampingan_teknis' ? 'pendampingan' : ($slug === 'uji_profesiensi' ? 'uji-profisiensi' : $slug)) . '/' . (int) $r['id'] . '/lihat' : '',
            ];
        }
        return $daftar;
    }

    /**
     * Potongan SQL pencarian khusus PO Pengujian: cocokkan No_order di tb_penerimaan_contoh milik order-order PO itu
     * (order utama id_arsip_surat atau yang tercatat di daftar_order). Layanan lain tidak terpengaruh. Butuh 1 parameter LIKE.
     */
    protected function sqlCariNoOrderPengujian($adaDaftarOrder) {
        $cocokDaftar = $adaDaftarOrder
            ? " OR p.daftar_order LIKE CONCAT('%\"id\":', pc.id_arsip, ',%') OR p.daftar_order LIKE CONCAT('%\"id\":', pc.id_arsip, '}%') OR p.daftar_order LIKE CONCAT('%\"id\":\"', pc.id_arsip, '\"%')"
            : "";
        return " OR (p.layanan = '" . \PoPengujian::LAYANAN . "' AND EXISTS (SELECT 1 FROM tb_penerimaan_contoh pc WHERE pc.No_order LIKE ? AND (pc.id_arsip = p.id_arsip_surat" . $cocokDaftar . ")))";
    }

    /**
     * [BARU] Data PO layanan non-OPTI untuk Daftar PO gabungan Superadmin (/po-kegiatan: "Semua Divisi" atau satu layanan).
     * Kondisi dan filternya sama dengan index(). $limit = jumlah baris teratas yang diambil (digabung dengan PO OPTI oleh pemanggil).
     * Return ['total' => int, 'rows' => [], 'counts' => [draft, terkirim, disetujui_mitra, disetujui] (ikut filter pencarian & bulan),
     *         'counts_semua' => (sama, tanpa pencarian & bulan), 'peringatan' => string].
     * $semuaPerTab = [tab => bool]: apakah filter bulan dimatikan untuk tab itu (dipakai menghitung angka tiap tab); kosong = ikut $tampilkanSemua.
     * $tab = 'semua': gabungan semua status (tanpa draf bila $tanpaDraft); angkanya ada di counts['semua'].
     * Status efektif: PO yang sudah diverifikasi PPK BLU (validasi_keuangan_at terisi) dihitung 'disetujui'.
     */
    public function ambilGabungan($tab, $layanan, $q, $tampilkanSemua, $bulan, $tahun, $limit, $semuaPerTab = null, $tanpaDraft = false) {
        $nol = ['draft' => 0, 'terkirim' => 0, 'disetujui_mitra' => 0, 'disetujui' => 0];
        $hasil = ['total' => 0, 'rows' => [], 'counts' => $nol, 'counts_semua' => $nol, 'peringatan' => ''];
        $semuaPerTab = is_array($semuaPerTab) ? $semuaPerTab : [];
        $f3 = \Base::instance();
        try { $this->kendalaSkema(); } catch (\Throwable $e) { error_log('[PO Gabungan] ' . $e->getMessage()); }
        try { \PoPengujian::pastikan($this->db); } catch (\Throwable $e) { error_log('[PO Gabungan] ' . $e->getMessage()); }
        $adaTglKirim = false;
        try { $adaTglKirim = \PoSchema::pastikanTanggalDikirim($this->db); } catch (\Throwable $e) { error_log('[PO Gabungan] ' . $e->getMessage()); }
        $adaDaftarOrder = false;
        try { $kol = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'daftar_order'"); $adaDaftarOrder = !empty($kol); } catch (\Throwable $e) { error_log('[PO Gabungan] ' . $e->getMessage()); }

        $semuaLayanan = $this->daftarLayanan();
        if ($layanan !== '' && !isset($semuaLayanan[$layanan])) { $layanan = ''; }

        $kolomTanggal = $adaTglKirim
            ? "CASE WHEN p.nomor_po IS NULL OR p.nomor_po = '' THEN DATE(p.created_at) ELSE COALESCE(DATE(p.tanggal_dikirim), p.tanggal_po, DATE(p.created_at)) END"
            : "CASE WHEN p.nomor_po IS NULL OR p.nomor_po = '' THEN DATE(p.created_at) ELSE COALESCE(p.tanggal_po, DATE(p.created_at)) END";
        $dasar = "p.layanan IS NOT NULL AND p.layanan NOT LIKE 'opti-%'";
        $dasarParams = [];
        if ($layanan !== '') { $dasar .= " AND p.layanan = ?"; $dasarParams[] = $layanan; }
        if ((int) $this->batasiDrafPembuat > 0) { $dasar .= " AND (COALESCE(p.status, 'draft') NOT IN ('draft', '') OR COALESCE(p.created_by, 0) IN (0, " . (int) $this->batasiDrafPembuat . "))"; }
        // PO Sertifikasi ditangani PoDaftarSertifikasi (tab, posisi, dan aksi seperti PO OPTI)
        if ($this->lewatiSertifikasi) { $dasar .= " AND p.layanan <> '" . \PoSchema::SERTIFIKASI . "'"; }
        foreach ($this->lewatiLayanan as $lwt) { $dasar .= " AND p.layanan <> '" . preg_replace('/[^a-z_]/', '', (string) $lwt) . "'"; }   // layanan yang ditangani ambilPengujianUi() dkk

        $stEf = "(CASE WHEN p.validasi_keuangan_at IS NOT NULL OR p.status = 'disetujui' THEN 'disetujui' ELSE p.status END)";
        $daftarStatus = ['draft', 'terkirim', 'disetujui_mitra', 'disetujui'];
        $statusSemua = $tanpaDraft ? ['terkirim', 'disetujui_mitra', 'disetujui'] : $daftarStatus;
        $inSemua = "'" . implode("','", $statusSemua) . "'";

        // jumlah per status untuk kartu ringkasan (tidak ikut filter bulan/pencarian, tetap ikut filter layanan)
        try {
            $sel = [];
            foreach ($daftarStatus as $k) { $sel[] = "SUM(CASE WHEN {$stEf} = '{$k}' THEN 1 ELSE 0 END) AS {$k}"; }
            $rc = $this->db->exec("SELECT " . implode(', ', $sel) . " FROM po_kegiatan p WHERE {$dasar}", $this->indeks($dasarParams));
            foreach ($daftarStatus as $k) { $hasil['counts_semua'][$k] = (int) (isset($rc[0][$k]) ? $rc[0][$k] : 0); }
        } catch (\Throwable $e) {
            error_log('[PO Gabungan] gagal menghitung status: ' . $e->getMessage());
        }
        $hasil['counts'] = $hasil['counts_semua'];   // cadangan bila hitungan berfilter di bawah gagal

        // pencarian (berlaku untuk semua tab)
        $whereQ = $dasar;
        $paramsQ = $dasarParams;
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $whereQ .= " AND (p.nomor_po LIKE ? OR p.judul_kegiatan LIKE ? OR a.nomor_order LIKE ? OR a.no_id_order LIKE ? OR c.nmcustomer LIKE ? OR p.nama_perusahaan LIKE ? OR s.nomor_surat LIKE ?" . ($adaDaftarOrder ? " OR p.daftar_order LIKE ?" : "") . $this->sqlCariNoOrderPengujian($adaDaftarOrder) . ")";
            for ($k = 0; $k < ($adaDaftarOrder ? 8 : 7); $k++) { $paramsQ[] = $like; }
            $paramsQ[] = $like;   // No_order di tb_penerimaan_contoh (khusus PO Pengujian)
        }
        // angka tiap tab: pencarian + bulan/tahun (bila filter bulan berlaku untuk tab itu)
        $selF = [];
        foreach ($daftarStatus as $k) {
            $cond = "{$stEf} = '{$k}'";
            $semuaK = array_key_exists($k, $semuaPerTab) ? (bool) $semuaPerTab[$k] : (bool) $tampilkanSemua;
            if (!$semuaK) { $cond .= " AND " . $this->sqlPeriode($kolomTanggal, $bulan, $tahun); }
            $selF[] = "SUM(CASE WHEN ({$cond})" . $this->sqlFilterTtd() . " THEN 1 ELSE 0 END) AS {$k}";   // angka tab ikut filter tanda tangan PO
        }
        // tab "Semua": gabungan status dengan aturan bulan tiap status (sama dengan tab penyusunnya)
        $bagianSemua = [];
        foreach ($statusSemua as $k) {
            $cS = "{$stEf} = '{$k}'";
            $semuaK2 = array_key_exists($k, $semuaPerTab) ? (bool) $semuaPerTab[$k] : (bool) $tampilkanSemua;
            if (!$semuaK2) { $cS .= " AND " . $this->sqlPeriode($kolomTanggal, $bulan, $tahun); }
            $bagianSemua[] = "({$cS})";
        }
        $condSemua = '(' . implode(' OR ', $bagianSemua) . ')';
        $selF[] = "SUM(CASE WHEN {$condSemua}" . $this->sqlFilterTtd() . " THEN 1 ELSE 0 END) AS semua";

        if ($tab === 'semua') {
            $where = $whereQ . " AND {$condSemua}";
            $params = $paramsQ;
        } else {
            $where = $whereQ . " AND {$stEf} = ?";
            $params = array_merge($paramsQ, [$tab]);
            if (!$tampilkanSemua) {
                $where .= " AND " . $this->sqlPeriode($kolomTanggal, $bulan, $tahun);
            }
        }
        $tabValid = ($tab === 'semua') || in_array($tab, $daftarStatus, true);   // tab "PO Masuk" hanya untuk order OPTI

        $this->ensureDatabaseSertifikasi();
        $dbName = $this->namaDbSertifikasi();
        $from = "FROM po_kegiatan p
                 LEFT JOIN `{$dbName}`.`tb_arsip_sertifikasi` a ON p.layanan = '" . \PoSchema::SERTIFIKASI . "' AND a.id_arsip_sertifikasi = p.order_id
                 LEFT JOIN tb_arsipsurat s ON p.layanan = '" . \PoPengujian::LAYANAN . "' AND s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = COALESCE(a.id_customer, s.id_customer)";
        $fromTanpaOrder = "FROM po_kegiatan p
                 LEFT JOIN (SELECT NULL AS id_customer, NULL AS nomor_order, NULL AS no_id_order, NULL AS total_nilai_kontrak, NULL AS total_bayar_kontrak) a ON 1 = 0
                 LEFT JOIN tb_arsipsurat s ON p.layanan = '" . \PoPengujian::LAYANAN . "' AND s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = COALESCE(a.id_customer, s.id_customer)";

        foreach ([$from, $fromTanpaOrder] as $idx => $fromSql) {
            try {
                $rf = $this->db->exec("SELECT " . implode(', ', $selF) . " {$fromSql} WHERE {$whereQ}", $this->indeks($paramsQ));
                foreach ($daftarStatus as $k) { $hasil['counts'][$k] = (int) (isset($rf[0][$k]) ? $rf[0][$k] : 0); }
                $hasil['counts']['semua'] = (int) (isset($rf[0]['semua']) ? $rf[0]['semua'] : 0);
                if ($tabValid) {
                    $res = $this->db->exec("SELECT COUNT(*) AS c {$fromSql} WHERE {$where}", $this->indeks($params));
                    $total = (int) (isset($res[0]['c']) ? $res[0]['c'] : 0);
                    $rows = $this->db->exec(
                        "SELECT p.id, p.layanan, p.nomor_po, p.tanggal_po, " . ($adaTglKirim ? 'p.tanggal_dikirim, ' : '') . "p.judul_kegiatan, p.status, p.order_id, p.created_at, p.updated_at, p.nama_perusahaan, p.jenis," . ($adaDaftarOrder ? ' p.daftar_order,' : '') . "
                                a.nomor_order, a.no_id_order, a.total_nilai_kontrak, a.total_bayar_kontrak, s.nomor_surat, c.nmcustomer, c.pt_cv,
                                {$stEf} AS status_efektif,
                                COALESCE(p.updated_at, p.created_at) AS sort_ts
                         {$fromSql}
                         WHERE {$where}
                         ORDER BY COALESCE(p.updated_at, p.created_at) DESC, p.id DESC
                         LIMIT " . max(1, (int) $limit),
                        $this->indeks($params)
                    );
                    $hasil['total'] = $total;
                    $peta = $this->petakanBarisDaftar($rows, 0, $semuaLayanan, $f3);
                    foreach ($peta as $i => $b) {
                        $b['sort_ts'] = (string) $rows[$i]['sort_ts'];
                        $b['status'] = (string) $rows[$i]['status_efektif'];
                        $hasil['rows'][] = $b;
                    }
                }
                if ($idx === 1) { $hasil['peringatan'] = 'Database ' . $dbName . ' tidak terbaca, kolom No. Order & Mitra PO Sertifikasi dikosongkan.'; }
                break;
            } catch (\Throwable $e) {
                error_log('[PO Gabungan] gagal membaca daftar PO layanan: ' . $e->getMessage());
                $hasil['total'] = 0; $hasil['rows'] = [];
            }
        }
        return $hasil;
    }

    /**
     * [BARU] true = ambilGabungan() melewati PO Sertifikasi. PO Sertifikasi ditangani PoDaftarSertifikasi, yang memakai
     * aturan tab, kolom Posisi PO, dan tombol Review yang sama dengan PO OPTI (alur: Tim Kerja -> Ketua Tim -> Humas -> Tim Mitra -> PPK BLU).
     */
    public $lewatiSertifikasi = false;

    /**
     * [BARU] Layanan yang dilewati ambilGabungan() karena ditangani PoDaftarPengujian (alur review ala PO OPTI).
     */
    public $lewatiLayanan = [];

    /** > 0 = draf hanya terlihat oleh pembuatnya (id user ini); PO lama tanpa pembuat tercatat (created_by 0) tetap terlihat. 0 = tidak dibatasi. */
    public $batasiDrafPembuat = 0;

    /** Tautan notifikasi "order belum dibuatkan PO" (sekaligus penanda baris notifikasinya di opti_notifikasi). */
    const NOTIF_LINK = '/petunjuk-operasional?layanan=sertifikasi&buat=1';

    /**
     * Sinkronkan notifikasi "N order sertifikasi sudah masuk (kontrak terbayar penuh) dan belum dibuatkan PO"
     * ke opti_notifikasi (muncul sebagai bubble + lonceng, sama seperti pemberitahuan lain).
     * Satu baris notifikasi saja (dikenali dari NOTIF_LINK + target_role superadmin):
     *   - belum ada & N > 0       -> dibuat
     *   - N bertambah             -> pesan diperbarui, jadi belum dibaca & naik ke atas lagi
     *   - N berkurang             -> pesan diperbarui saja (status baca tetap)
     *   - N = 0                   -> ditandai sudah dibaca
     * Aman dipanggil dari mana saja (tidak melempar error). Dipanggil di Daftar PO dan tiap render halaman Superadmin.
     * Akses PO layanan sementara hanya Superadmin; saat role Sertifikasi hadir, tinggal tambah target_role-nya di sini.
     */
    public function sinkronNotifOrderBelumPo() {
        $_SESSION['po_notif_sinkron_at'] = time();
        try {
            $this->kendalaSkema(); // pastikan po_kegiatan siap, supaya order yang sudah punya PO tidak ikut terhitung
            $jumlah = count($this->queryOrderLayak(0, true, true));
            $ada = $this->db->exec(
                "SELECT id, pesan, is_read FROM `opti_notifikasi` WHERE link_url = ? AND target_role = 'superadmin' ORDER BY id DESC LIMIT 1",
                [1 => self::NOTIF_LINK]
            );
            $pesan = $jumlah . ' order sertifikasi sudah masuk (kontrak terbayar penuh) dan belum dibuatkan PO.';
            if (empty($ada)) {
                if ($jumlah > 0) {
                    \NotificationService::send($this->db, [
                        'target_role'    => 'superadmin',
                        'target_layanan' => 'semua',
                        'judul'          => 'Order Sertifikasi Belum Dibuatkan PO',
                        'pesan'          => $pesan,
                        'tipe'           => 'warning',
                        'icon'           => 'bi-file-earmark-plus',
                        'link_url'       => self::NOTIF_LINK,
                        'created_by_name'=> 'Sistem OPTI',
                    ]);
                }
                return;
            }
            $baris = $ada[0];
            $lama = preg_match('/^(\d+)\s/', (string) $baris['pesan'], $m) ? (int) $m[1] : 0;
            if ($jumlah === 0) {
                // semua order sudah punya PO: tandai dibaca & reset hitungan (supaya order berikutnya memunculkan lagi)
                if ((int) $baris['is_read'] === 0 || $lama !== 0) {
                    $this->db->exec("UPDATE `opti_notifikasi` SET pesan = ?, is_read = 1 WHERE id = ?", [1 => $pesan, 2 => (int) $baris['id']]);
                }
            } elseif ($jumlah > $lama) {
                $this->db->exec(
                    "UPDATE `opti_notifikasi` SET pesan = ?, is_read = 0, created_at = NOW() WHERE id = ?",
                    [1 => $pesan, 2 => (int) $baris['id']]
                );
            } elseif ($jumlah < $lama) {
                $this->db->exec("UPDATE `opti_notifikasi` SET pesan = ? WHERE id = ?", [1 => $pesan, 2 => (int) $baris['id']]);
            }
        } catch (\Throwable $e) {
            error_log('[PO Index] gagal sinkron notifikasi order belum PO: ' . $e->getMessage());
        }
    }

    /** [a, b, c] -> [1 => a, 2 => b, 3 => c] (format parameter F3 SQL). */
    protected function indeks(array $arr) {
        $out = [];
        $i = 1;
        foreach ($arr as $v) { $out[$i++] = $v; }
        return $out;
    }

    /**
     * GET /petunjuk-operasional/@layanan/@id/alur -- data tab "Alur" di slide Lihat PO (Daftar PO) untuk layanan SELAIN OPTI
     * (sertifikasi, pengujian, kalibrasi). Hanya membaca. Sertifikasi memakai data review yang sama dengan slide Review;
     * layanan lain belum punya alur review, jadi hanya status draft / terkirim dan waktunya.
     */
    public function alur($f3, $params) {
        $this->requireAuth();
        $slug = (string) ($params['layanan'] ?? '');
        $id = (int) ($params['id'] ?? 0);
        $peta = ['inspeksi' => 'inspeksi', 'konsultansi' => 'konsultansi', \PoSchema::SERTIFIKASI => \PoSchema::SERTIFIKASI, \PoPengujian::LAYANAN => \PoPengujian::LAYANAN, 'kalibrasi' => 'kalibrasi', 'pendampingan' => 'pendampingan_teknis', 'uji-profisiensi' => 'uji_profesiensi'];
        if ($id <= 0 || !isset($peta[$slug])) { $this->json(['ok' => false, 'pesan' => 'Alur PO tidak ditemukan.'], 404); return; }
        if ($slug === \PoSchema::SERTIFIKASI && $this->terlarangRoleLayananLain()) { $this->json(['ok' => false, 'pesan' => 'Tidak berhak melihat alur PO ini.'], 403); return; }
        try {
            $this->kendalaSkema();
            $p = null;
            if ($slug === \PoSchema::SERTIFIKASI) {
                $rs = $this->dataReview($id);
                if ($rs) { $p = $rs[0]; }
            }
            if ($p === null) {
                $sah = function ($v) { $v = trim((string) $v); return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d H:i:s', strtotime($v)) : ''; };
                $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? AND layanan = ? LIMIT 1', [1 => $id, 2 => $peta[$slug]]);
                if (!$r) { $this->json(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); return; }
                $r = $r[0];
                $draft = ((string) ($r['status'] ?? '') === 'draft' || (string) ($r['status'] ?? '') === '');
                $p = [
                    'id' => $id, 'layanan' => $slug, 'keadaan' => $draft ? 'draft' : 'terkirim', 'ronde' => 0,
                    'dibuat_at' => $sah($r['created_at'] ?? ''),
                    'dikirim' => $draft ? '' : $sah(!empty($r['dikirim_at']) ? $r['dikirim_at'] : ($r['tanggal_dikirim'] ?? '')),
                    'minta_at' => '', 'revisi_at' => '', 'disetujui_at' => '', 'humas_ver_at' => '', 'mitra_valid_at' => '', 'ppk_valid_at' => '',
                    'catatan' => '', 'riwayat' => [],
                ];
            }
            $this->json(['ok' => true, 'layanan' => $slug, 'p' => $p]);
        } catch (\Throwable $e) {
            error_log('[PO alur] ' . $e->getMessage());
            $this->json(['ok' => false, 'pesan' => 'Alur PO belum bisa dimuat.'], 500);
        }
    }
}
