<?php
/**
 * PoRevisiPpkController
 *
 * Tahap PPK BLU pada alur PO, termasuk revisi dari PPK BLU.
 *
 * Urutan lengkap: Ketua Pelaksana buat PO -> Ketua Tim review/setujui (PoReviewController) -> Humas verifikasi
 *   -> Tim Mitra validasi -> PPK BLU (controller ini).
 *
 * PPK BLU mengecek PO dan RAB, lalu:
 *   - Validasi                                          -> selesai, PO terkunci
 *   - Minta revisi (catatan per bagian, tahap = 'ppk')  -> ke Ketua Tim
 * Ketua Tim memutuskan:
 *   - Kerjakan sendiri  -> mengedit PO, menandai catatan, mengirim LANGSUNG ke PPK BLU
 *   - Disposisi         -> Ketua Pelaksana mengedit PO, menandai catatan, mengirim ke Ketua Tim;
 *                          Ketua Tim menyetujui lalu mengirim ke PPK BLU, atau meminta perbaikan lagi (wajib alasan)
 *                          Saat meminta perbaikan lagi, Ketua Tim menulis catatan per bagian (asal = 'katim', dengan nomor putaran)
 *                          seperti PPK BLU; catatan PPK BLU lama tidak dibuka ulang.
 * Berulang sampai PPK BLU memvalidasi. Tidak ada batas putaran (ronde_ppk dihitung).
 * Humas dan Tim Mitra tidak ikut di tahap ini. Mereka hanya melihat "Status PO saat ini".
 *
 * Status disimpan di po_kegiatan.ppk_status (NULL = di meja PPK BLU). status_review tetap 'disetujui'.
 *   state turunan: ppk_cek | ppk_minta | katim_kerja | ketupel_kerja | katim_review | selesai
 *
 * Halaman dan API (dua view: revisi_ppk.html untuk 'katim' | 'pembuat', validasi_ppk.html untuk 'ppk'):
 *   Ketua Tim / Ketua Pelaksana  GET /po-revisi-ppk ...      PPK BLU  GET /po-ppk ...   (lihat routes_po_revisi_ppk.php)
 *
 * Hook yang dipanggil controller lain (static):
 *   izinEdit()         PoKegiatanController::edit() dan update()  -> siapa boleh mengedit PO pada status sekarang
 *   sedangDirevisi()   PoKegiatanController::bind()               -> status PO jangan direset ke draft saat revisi
 *   catatPerubahan()   PoKegiatanController::update()             -> jejak "Perubahan sejak revisi diminta"
 *   hitungAksi()       Controller::render()                       -> angka badge menu
 *
 * Kompatibel PHP 7.2. Butuh: migration_po_revisi_ppk.sql (dan migration PoReviewController yang sudah ada).
 */
class PoRevisiPpkController extends Controller {

    /** Role yang dianggap PPK BLU (selain Superadmin). SESUAIKAN dengan role di sistem. */
    const ROLE_PPK = ['ppk_blu', 'ppk', 'pejabat'];

    const DIVISI_VALID  = ['selulosa', 'lingkungan'];
    const CATATAN_MAKS  = 500;
    const CATATAN_BATAS = 100;
    const ALASAN_MAKS   = 300;
    const LIMIT_DAFTAR  = 500;

    protected static $kolomCache = [];

    /* ============================================================
     * TAHAP KEPALA BALAI (sesudah PPK BLU)
     *
     * Berlaku hanya kalau PenggunaController::verifikasiKabalaiBerlaku() = true (ada akun Kepala Balai aktif + saklar "Verifikasi PO" nyala).
     * Kalau tidak berlaku, alur tetap seperti semula: PPK BLU memverifikasi -> PO Aktif.
     * Kalau berlaku: PPK BLU memverifikasi -> ppk_status = 'kabalai' (state turunan 'kabalai_cek', PO BELUM Aktif; validasi_keuangan_at tetap kosong)
     *   Kepala Balai: Verifikasi          -> PO Aktif (validasi_keuangan_at / _by diisi, _by = PPK BLU yang memverifikasi supaya TTD PPK tetap benar)
     *                 Kembalikan ke PPK   -> ppk_status NULL (kembali di meja PPK BLU, alasan wajib tersimpan di kabalai_alasan)
     *                 Minta revisi        -> ppk_status 'minta' (catatan per bagian ke Ketua Tim, minta_dari = 'kabalai'); hasil revisi (setelah disetujui Ketua Tim) langsung kembali ke Kepala Balai, tanpa lewat PPK BLU
     * ============================================================ */

    const KOLOM_KABALAI = [
        'ppk_validasi_at'     => 'DATETIME NULL',
        'ppk_validasi_by'     => 'INT(11) NULL',
        'kabalai_validasi_at' => 'DATETIME NULL',
        'kabalai_validasi_by' => 'INT(11) NULL',
        'kabalai_alasan'      => 'TEXT NULL',
        'kabalai_alasan_at'   => 'DATETIME NULL',
        'minta_dari'          => 'VARCHAR(12) NULL',
    ];

    /** Buat kolom tahap Kepala Balai di po_kegiatan kalau belum ada (aman dipanggil berulang). true = semua kolom ada. */
    public static function siapkanKolomKabalai($db) {
        static $beres = null;
        if ($beres !== null) { return $beres; }
        $ada = [];
        try {
            $ph = implode(',', array_fill(0, count(self::KOLOM_KABALAI), '?'));
            $rows = $db->exec(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'po_kegiatan' AND COLUMN_NAME IN (" . $ph . ")",
                array_combine(range(1, count(self::KOLOM_KABALAI)), array_keys(self::KOLOM_KABALAI))
            );
            foreach ($rows as $r) { $ada[strtolower((string) $r['COLUMN_NAME'])] = true; }
        } catch (\Throwable $e) {
            $beres = false;
            return false;
        }
        $beres = true;
        foreach (self::KOLOM_KABALAI as $k => $def) {
            if (isset($ada[$k])) { self::$kolomCache[$k] = true; continue; }
            try {
                $db->exec('ALTER TABLE po_kegiatan ADD COLUMN `' . $k . '` ' . $def);
                self::$kolomCache[$k] = true;
            } catch (\Throwable $e) {
                error_log('[PO Kepala Balai] gagal membuat kolom ' . $k . ': ' . $e->getMessage());
                self::$kolomCache[$k] = false;
                $beres = false;
            }
        }
        return $beres;
    }

    /** id_user Kepala Balai aktif (opti_user_map). Kosong = notifikasi dilewati. */
    public static function idKabalai($db) {
        $hasil = [];
        try {
            $rows = $db->exec("SELECT id_user FROM opti_user_map WHERE role = 'kepala_balai' AND is_active = 1 AND status_tampil = 'show'");
            foreach ($rows as $r) { $hasil[] = (int) $r['id_user']; }
        } catch (\Exception $e) {
            // tanpa daftar Kepala Balai, notifikasi dilewati
        }
        return $hasil;
    }

    /** true kalau tahap Kepala Balai sedang berlaku (akun Kepala Balai aktif + saklar nyala). */
    public static function kabalaiBerlaku($db) {
        try {
            return class_exists('PenggunaController') && \PenggunaController::verifikasiKabalaiBerlaku($db);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Saklar Verifikasi PO dimatikan (atau akun Kepala Balai tidak aktif lagi) saat PO masih menunggu Kepala Balai:
     * PO itu langsung Aktif, sama seperti alur tanpa Kepala Balai. TTD PPK BLU tetap milik PPK BLU yang meneruskan.
     * Dipanggil murah di tiap halaman (lewat hitungAksi) dan saat saklar dimatikan; tidak berbuat apa-apa bila tidak ada PO yang tertahan.
     * Mengembalikan jumlah PO yang diaktifkan.
     */
    public static function aktifkanTertahanKabalai($db) {
        $n = 0;
        try {
            $rows = $db->exec(
                "SELECT p.id, p.nomor_po, p.order_id, p.ppk_validasi_by, o.jenis_layanan_opti, o.ketua_pelaksana_id
                   FROM po_kegiatan p LEFT JOIN order_layanan o ON o.id = p.order_id
                  WHERE p.status_review = 'disetujui' AND p.ppk_status = 'kabalai' AND p.validasi_keuangan_at IS NULL LIMIT 50"
            );
        } catch (\Throwable $e) { return 0; }
        if (empty($rows)) { return 0; }
        if (self::kabalaiBerlaku($db)) { return 0; }   // tahap Kepala Balai masih berlaku: biarkan menunggu
        $daftarPpk = self::idPpk($db);
        foreach ($rows as $po) {
            $ppkBy = (int) $po['ppk_validasi_by'];
            if ($ppkBy <= 0) { $ppkBy = !empty($daftarPpk) ? (int) $daftarPpk[0] : 0; }
            $set = "validasi_keuangan_at = NOW(), ppk_status = NULL, ppk_status_at = NOW(), ppk_dibaca_at = NULL, kabalai_alasan = NULL, kabalai_alasan_at = NULL, minta_dari = NULL";
            $prm = []; $i = 1;   // F3: parameter posisi dimulai dari 1
            if (self::adaKolom($db, 'validasi_keuangan_by') && $ppkBy > 0) { $set .= ', validasi_keuangan_by = ?'; $prm[$i++] = $ppkBy; }
            $prm[$i++] = (int) $po['id'];
            try {
                $diubah = $db->exec(
                    "UPDATE po_kegiatan SET " . $set . " WHERE id = ? AND status_review = 'disetujui' AND ppk_status = 'kabalai' AND validasi_keuangan_at IS NULL",
                    $prm
                );
            } catch (\Throwable $e) { continue; }
            if ((int) $diubah < 1) { continue; }
            $n++;
            try { if (class_exists('PoTtdSnapshot')) { \PoTtdSnapshot::bekukan($db, (int) $po['id'], 'ppk'); } } catch (\Throwable $eSnap) { error_log('[PoTtdSnapshot] ' . $eSnap->getMessage()); }
            try { \PoReviewController::catatPesanSistem($db, (int) $po['id'], $ppkBy, 'katim', 'Verifikasi Kepala Balai dinonaktifkan, jadi PO otomatis Aktif.'); } catch (\Throwable $e) {}
            try {
                $tujuan = self::idKatim($db, (string) $po['jenis_layanan_opti']);
                $tujuan[] = (int) $po['ketua_pelaksana_id'];
                $tujuan = array_merge($tujuan, $daftarPpk);
                \PoReviewController::kabari($db, $tujuan, 'PO kini Aktif', 'PO ' . $po['nomor_po'] . ' kini Aktif karena verifikasi Kepala Balai dinonaktifkan, menunggu TTD. Ketua Tim: cetak PO, tanda tangani, lalu upload PO bertanda tangan di Tahap 8.', !empty($po['order_id']) ? '/order/' . (int) $po['order_id'] : '/po-kegiatan');
            } catch (\Throwable $e) {}
        }
        return $n;
    }

    /** Revisi yang sedang berjalan diminta oleh Kepala Balai (bukan PPK BLU)? */
    protected function pemintaKabalai(array $po) {
        return isset($po['minta_dari']) && (string) $po['minta_dari'] === 'kabalai';
    }

    /** Penerima kabar balasan dari sisi Ketua Tim / Ketua Pelaksana: pihak yang meminta revisi (PPK BLU atau Kepala Balai). */
    /**
     * Revisi permintaan Kepala Balai: Ketua Tim memilih tujuan kirim. 'ppk' = lewat PPK BLU dulu (PPK BLU memverifikasi, lalu PO diteruskan ke Kepala Balai),
     * 'kabalai' (atau kosong) = langsung ke Kepala Balai. Di luar revisi Kepala Balai, field ini diabaikan.
     */
    protected function tujuanLewatPpk() {
        return (string) \Base::instance()->get('POST.tujuan') === 'ppk';
    }

    /** Hasil revisi yang diminta Kepala Balai kembali langsung ke Kepala Balai (bukan PPK BLU), selama tahap Kepala Balai masih berlaku. */
    protected function kembaliKeKabalai(array $po) {
        return $this->pemintaKabalai($po) && self::kabalaiBerlaku($this->db);
    }

    protected function idPeminta(array $po) {
        return $this->pemintaKabalai($po) ? self::idKabalai($this->db) : self::idPpk($this->db);
    }

    protected function urlPeminta(array $po) {
        return ($this->pemintaKabalai($po) ? '/po-kabalai' : '/po-ppk') . '?buka=' . (int) $po['id'];
    }

    /* ============================================================
     * HALAMAN
     * ============================================================ */

    /** GET /po-revisi-ppk -- Ketua Tim (dan Superadmin) + Ketua Pelaksana */
    public function indexRevisi($f3) {
        $this->requireAuth();
        $mode = $this->modeRevisi();
        if ($mode === null) {
            $f3->error(403, 'Halaman ini hanya untuk Ketua Tim dan Ketua Pelaksana.');
            return;
        }
        // Revisi PPK BLU dibuka dari Daftar Review PO (menu Revisi PPK BLU sudah dihapus), jadi menu yang aktif tetap Daftar Review PO
        $this->tampilkan($f3, $mode, 'Daftar Review PO', 'daftar_po');
    }

    /** GET /po-ppk -- PPK BLU (dan Superadmin) */
    public function indexPpk($f3) {
        $this->requireAuth();
        if (!$this->izinPpk()) {
            $f3->error(403, 'Halaman ini hanya untuk PPK BLU.');
            return;
        }
        $this->tampilkan($f3, 'ppk', 'Daftar PO', 'po_ppk');
    }

    protected function tampilkan($f3, $mode, $judul, $menu) {
        $errorMessage = null;
        $daftar = [];
        // Dibuka dari Daftar Review PO (?buka=ID&dari=daftar): daftar penuh tidak terlihat (panel menutup kembali ke Daftar Review PO),
        // jadi cukup muat PO itu saja, dan rincian + dokumen PO-nya ditanam langsung di halaman supaya panel langsung tampil tanpa "Memuat...".
        $buka = (int) $f3->get('GET.buka');
        // PPK BLU membuka slide baca-saja dari detail order (?lihat=1): rincian, dokumen, dan berkas ditanam juga, supaya slide terbuka tanpa "Memuat..."
        $langsung = ($mode !== 'ppk' && $buka > 0 && ((string) $f3->get('GET.dari') === 'daftar' || (string) $f3->get('GET.embed') === '1'))
            || ($mode === 'ppk' && $buka > 0 && (string) $f3->get('GET.lihat') === '1');
        try {
            $daftar = $this->daftarItems($mode, (int) $this->getUserId(), $langsung ? $buka : 0);
        } catch (\Exception $e) {
            $errorMessage = 'Gagal memuat daftar PO: ' . $e->getMessage() . ' (sudah menjalankan migration_po_revisi_ppk.sql?)';
        }
        $boot = null;
        if ($langsung && $errorMessage === null && !empty($daftar)) {
            // pra=1 (slide dimuat lebih dulu, tersembunyi, dari detail order): jangan tandai "dibaca" dulu; ditandai saat slide benar-benar ditampilkan
            $boot = ($mode === 'ppk') ? $this->bahanBukaPpk($buka) : $this->bahanBuka($buka, (string) $f3->get('GET.pra') !== '1');
        }
        $f3->set('boot_json', json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null');
        $f3->set('daftar_po_json', json_encode($daftar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('mode', $mode);
        $f3->set('prefix_api', $mode === 'ppk' ? '/po-ppk' : '/po-revisi-ppk');
        $f3->set('kabalai_berlaku', self::kabalaiBerlaku($this->db) ? 1 : 0);   // PPK BLU: setelah memverifikasi, PO diteruskan ke Kepala Balai
        $f3->set('error_message', $errorMessage);
        // Dua halaman, dua file view: PPK BLU memakai validasi_ppk.html, Ketua Tim dan Ketua Pelaksana memakai revisi_ppk.html
        $this->render($mode === 'ppk' ? 'katim_kerja/po-kegiatan/validasi_ppk.html' : 'katim_kerja/po-kegiatan/revisi_ppk.html', $judul, $menu);
    }

    /**
     * Bahan panel yang ditanam di halaman: rincian + catatan (sama dengan GET .../@id/detail) dan dokumen PO (sama dengan GET /po-kegiatan/@id/preview).
     * Null kalau dokumen PO gagal dibuat; halaman lalu mengambilnya lewat AJAX seperti biasa. Hanya dipanggil setelah PO terbukti ada di daftar pengguna.
     */
    protected function bahanBuka($id, $tandai = true) {
        list($po, $sisi) = $this->aksesRevisi($id);
        if ($tandai && !$this->isSuperadmin()) { $this->tandaiDibaca($po, $sisi); }
        $detail = $this->paketDetail((int) $po['id'], $sisi);
        $html = $this->htmlPratinjau((int) $po['id']);
        if ($html === null) { return null; }
        try { $berkas = $this->bangunBerkasPpk($po, '/po-revisi-ppk'); } catch (\Throwable $e) { $berkas = null; }
        return ['id' => (int) $po['id'], 'detail' => $detail, 'preview' => $html, 'berkas' => $berkas];
    }

    /** Dokumen PO dalam bentuk HTML, dari aksi yang sama dengan modal pratinjau PO. */
    protected function htmlPratinjau($id) {
        $awal = ob_get_level();
        try {
            $ctl = new \PoKegiatanController();
            ob_start();
            $ctl->previewFragment($this->f3, ['id' => $id]);
            $html = ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $awal) { ob_end_clean(); }
            return null;
        }
        // previewFragment mengisi variabel 'po' dan 'order' di hive; bersihkan supaya tidak tercampur dengan view halaman ini
        $this->f3->clear('po');
        $this->f3->clear('order');
        $kode = http_response_code();
        if ($kode && $kode !== 200) { http_response_code(200); return null; }
        return (string) $html;
    }

    /** GET /po-revisi-ppk/data */
    public function dataRevisi($f3) {
        $this->requireAuth();
        $mode = $this->modeRevisi();
        if ($mode === null) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Tidak ada akses.'], 403); }
        $this->keluarkanDaftar($mode);
    }

    /** GET /po-ppk/data */
    public function dataPpk($f3) {
        $this->requireAuth();
        if (!$this->izinPpk()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Tidak ada akses.'], 403); }
        $this->keluarkanDaftar('ppk');
    }

    protected function keluarkanDaftar($mode) {
        try {
            $daftar = $this->daftarItems($mode, (int) $this->getUserId(), 0);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal memuat daftar PO.'], 500);
        }
        $this->keluarkanJson(['ok' => true, 'daftar' => $daftar]);
    }

    /** GET /po-revisi-ppk/@id/detail */
    public function detailRevisi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        if (!$this->isSuperadmin()) { $this->tandaiDibaca($po, $sisi); }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /** GET /po-revisi-ppk/@id/berkas -- tab Berkas pada slide Revisi PPK BLU (Ketua Tim / Ketua Pelaksana), isi sama dengan tab Berkas PPK BLU */
    public function berkasRevisi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $this->keluarkanJson($this->bangunBerkasPpk($po, '/po-revisi-ppk'));
    }

    /** GET /po-revisi-ppk/@id/berkas-bukti/@pid[?unduh=1] -- file bukti pembayaran satu termin (harus milik order PO ini) */
    public function berkasBuktiRevisi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $r = $this->safeExec(
            "SELECT bukti_bayar, termin_ke FROM opti_pembayaran
             WHERE id = ? AND order_id = ? AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL) LIMIT 1",
            [1 => (int) $params['pid'], 2 => (int) $po['order_id']]
        );
        $this->kirimBerkas(!empty($r) ? $r[0]['bukti_bayar'] : null, 'Bukti-Pembayaran-Termin-' . (!empty($r) ? (int) $r[0]['termin_ke'] : 0) . '-' . $po['nomor_po']);
    }

    /** GET /po-ppk/@id/berkas -- tab Berkas pada slide PPK BLU (isi sama dengan tab Berkas Tim Mitra dan Humas) */
    public function berkasPpk($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        $this->keluarkanJson($this->bangunBerkasPpk($po));
    }

    /** GET /po-ppk/@id/po-ttd[?unduh=1] -- PO bertanda tangan untuk tab PO TTD di slide PPK BLU */
    public function lihatPoTtdPpk($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        \PoSchema::kirimPoTtd($f3, $this->db, (int) $po['id']);
    }

    /** GET /po-ppk/@id/berkas-bukti/@pid[?unduh=1] -- file bukti pembayaran satu termin (harus milik order PO ini) */
    public function berkasBuktiPpk($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        $r = $this->safeExec(
            "SELECT bukti_bayar, termin_ke FROM opti_pembayaran
             WHERE id = ? AND order_id = ? AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL) LIMIT 1",
            [1 => (int) $params['pid'], 2 => (int) $po['order_id']]
        );
        $this->kirimBerkas(!empty($r) ? $r[0]['bukti_bayar'] : null, 'Bukti-Pembayaran-Termin-' . (!empty($r) ? (int) $r[0]['termin_ke'] : 0) . '-' . $po['nomor_po']);
    }
    /** Simpan salinan dokumen PO sebagai pembanding PPK BLU: dasar sorotan "yang berubah" di slide review PPK BLU. Pelengkap, tidak boleh menggagalkan aksi. */
    protected function simpanBaselinePpk($poId) {
        try {
            $k = new \PoKegiatanController();
            \PoReviewController::simpanBaseline($this->db, (int) $poId, 'ppk', $k->htmlDokumenPo((int) $poId), true);
        } catch (\Throwable $e) { error_log('[po_baseline] pembanding PPK BLU gagal disimpan: ' . $e->getMessage()); }
    }

    /** GET /po-ppk/@id/baseline -- salinan dokumen PO saat PPK BLU terakhir bertindak ('' bila belum ada) */
    public function baselinePpk($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        $html = '';
        try {
            $r = $this->db->exec("SELECT isi FROM po_baseline WHERE po_id = ? AND sisi = 'ppk' LIMIT 1", [1 => (int) $po['id']]);
            if (!empty($r)) { $html = (string) $r[0]['isi']; }
        } catch (\Throwable $e) { $html = ''; }
        // Ajuan perbaikan yang dimulai sebelum pembanding disimpan otomatis: susun pembanding dari potret isi PO saat ajuan dibuat
        if ($html === '' && !empty($po['ajuan_id'])) { $html = $this->baselineDariAjuan($po); }
        $this->keluarkanJson(['ok' => true, 'html' => $html]);
    }

    /** GET /po-revisi-ppk/@id/baseline -- pembanding sorotan perubahan untuk Ketua Tim / Ketua Pelaksana: isi PO saat PPK BLU terakhir bertindak ('' bila belum ada) */
    public function baselineRevisi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $html = '';
        try {
            $r = $this->db->exec("SELECT isi FROM po_baseline WHERE po_id = ? AND sisi = 'ppk' LIMIT 1", [1 => (int) $po['id']]);
            if (!empty($r)) { $html = (string) $r[0]['isi']; }
        } catch (\Throwable $e) { $html = ''; }
        if ($html === '' && !empty($po['ajuan_id'])) { $html = $this->baselineDariAjuan($po); }
        $this->keluarkanJson(['ok' => true, 'html' => $html]);
    }

    /**
     * Pembanding dari potret ajuan (po_ajuan_perbaikan.snapshot): isi teks PO sebelum diubah. Tabel RAB Excel lama diambil dari berkas "<token>.asli.xlsx"
     * HANYA bila berkas itu dibuat sesudah ajuan dimulai (berarti isinya = Excel sebelum pengaju mengubahnya). Kalau tidak yakin, tabel RAB tidak diikutkan
     * (lebih baik tidak menyorot daripada menyorot yang salah).
     */
    protected function baselineDariAjuan(array $po) {
        try {
            $r = $this->db->exec("SELECT snapshot, created_at FROM po_ajuan_perbaikan WHERE id = ? AND status = 'berjalan' LIMIT 1", [1 => (int) $po['ajuan_id']]);
            if (empty($r)) { return ''; }
            $snap = json_decode((string) $r[0]['snapshot'], true);
            $isi = (is_array($snap) && isset($snap['isi']) && is_array($snap['isi'])) ? $snap['isi'] : null;
            if (!$isi) { return ''; }
            $rabLama = null;
            $rab = isset($isi['rab']) ? json_decode((string) $isi['rab'], true) : null;
            $sx = (is_array($rab) && isset($rab['sumber']) && is_array($rab['sumber']) && ($rab['sumber']['tipe'] ?? '') === 'excel') ? $rab['sumber'] : null;
            if ($sx) {
                $jalur = \PoKegiatanController::rabExcelJalur($sx['token'] ?? '');
                $asli = $jalur !== '' ? preg_replace('/\.xlsx$/', '.asli.xlsx', $jalur) : '';
                $mulai = strtotime((string) $r[0]['created_at']);
                $cad = \PoAjuanPerbaikanController::jalurCadanganRab($isi['rab'], (int) $po['ajuan_id']);   // cadangan saat ajuan dimulai (paling pasti)
                $sumber = ($cad !== '' && is_file($cad)) ? $cad : (($asli !== '' && is_file($asli) && $mulai && @filemtime($asli) >= $mulai - 60) ? $asli : '');
                if ($sumber !== '') {
                    $h = \RabExcel::htmlDokumen($sumber, is_array($sx['sheets'] ?? null) ? $sx['sheets'] : [], (string) ($sx['nama'] ?? ''));
                    if ($h !== '') { $rabLama = $h; }
                }
            }
            $k = new \PoKegiatanController();
            $html = $k->htmlDokumenPoDariSnapshot((int) $po['id'], $isi, $rabLama);
            return $html;
        } catch (\Throwable $e) { return ''; }
    }

    /** GET /po-ppk/@id/detail */
    public function detailPpk($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        if (!$this->isSuperadmin() && !self::poAwal($po)) { $this->tandaiDibaca($po, 'ppk'); }   // PO awal hanya dilihat: bukan "dibuka PPK BLU" pada tahap verifikasi
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /* ============================================================
     * AKSI KETUA TIM
     * ============================================================ */

    /** POST /po-revisi-ppk/@id/kerjakan -- Ketua Tim mengerjakan sendiri */
    public function kerjakan($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat memutuskan.');
        $this->wajibState($po, ['ppk_minta'], 'PO ini tidak sedang menunggu keputusan Ketua Tim.');

        $this->gantiStatus($po, ['minta'], 'katim_kerja');
        $this->pesan($po, $uid, 'katim', 'Ketua Tim', $this->teksSiklus($po, 'mengerjakan revisi ' . ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU') . ' sendiri.', 'mengerjakan revisi ajuan perbaikan PO sendiri.'));
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /**
     * POST /po-revisi-ppk/@id/disposisi -- Ketua Tim mendisposisikan ke Ketua Pelaksana (juga membatalkan "kerjakan sendiri").
     * Ketua Tim Selulosa yang menjadi PIC order ini sendiri tidak punya "Ketua Pelaksana" lain: ia menunjuk PIC Cadangan (field cadangan_id, catatan opsional).
     */
    public function disposisi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat mendisposisikan.');
        $this->wajibState($po, ['ppk_minta', 'katim_kerja'], 'PO ini tidak bisa didisposisikan pada status sekarang.');

        $cad = 0; $pengantar = '';
        if ($this->picSendiri($po)) {
            $cad = (int) $f3->get('POST.cadangan_id');
            $sah = false;
            foreach ($this->opsiCadangan($uid, (string) $po['jenis_layanan_opti']) as $o) { if ((int) $o['id'] === $cad) { $sah = true; } }
            if (!$sah) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Pilih PIC Cadangan dari daftar staf Tim Kerja divisi ini.'], 422); }
            $pengantar = trim((string) $f3->get('POST.catatan'));
            if (mb_strlen($pengantar, 'UTF-8') > 300) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan terlalu panjang (maksimal 300 karakter).'], 422); }
            if (!$this->pastikanKolomCadangan()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom PIC Cadangan belum bisa dibuat. Hubungi admin sistem.'], 500); }
        }

        $semula = $this->stateDari($po) === 'katim_kerja' ? 'katim_kerja' : 'minta';
        $this->gantiStatus($po, ['minta', 'katim_kerja'], 'ketupel_kerja');
        if ($cad > 0) {
            try {
                $this->db->exec("UPDATE po_kegiatan SET pic_cadangan_id = ?, pic_cadangan_at = NOW(), ppk_alasan = ? WHERE id = ? AND ppk_status = 'ketupel_kerja'",
                    [1 => $cad, 2 => ($pengantar !== '' ? $pengantar : null), 3 => (int) $po['id']]);
            } catch (\Exception $e) {
                try { $this->db->exec("UPDATE po_kegiatan SET ppk_status = ? WHERE id = ? AND ppk_status = 'ketupel_kerja'", [1 => $semula, 2 => (int) $po['id']]); } catch (\Exception $e2) {}
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menunjuk PIC Cadangan.'], 500);
            }
            $namaCad = $this->namaPengguna($cad, 'PIC Cadangan');
            $this->pesan($po, $uid, 'katim', 'Ketua Tim', 'menunjuk PIC Cadangan: ' . $namaCad . ', untuk mengerjakan ' . $this->teksSiklus($po, 'revisi PPK BLU ini', 'revisi ajuan perbaikan PO ini') . ($pengantar !== '' ? '. Catatan: ' . $pengantar : '') . '.');
            $this->kabariKe([$cad], 'Anda ditunjuk sebagai PIC Cadangan', 'PO ' . $po['nomor_po'] . ': Anda ditunjuk sebagai PIC Cadangan untuk revisi ini. Silakan perbaiki PO, lalu kirim kembali.', '/po-revisi-ppk?buka=' . (int) $po['id']);
        } else {
            $this->pesan($po, $uid, 'katim', 'Ketua Tim', $this->teksSiklus($po, 'mendisposisikan revisi ' . ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU') . ' ke Ketua Pelaksana.', 'mendisposisikan revisi ajuan perbaikan PO ke Ketua Pelaksana.'));
            $this->kabariKe([(int) $po['ketua_pelaksana_id']], 'Revisi ' . ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU') . ' untuk Anda', $this->teksSiklus($po, 'PO ' . $po['nomor_po'] . ' didisposisikan Ketua Tim untuk direvisi sesuai catatan ' . ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU') . '.', 'Ajuan perbaikan PO ' . $po['nomor_po'] . ' didisposisikan Ketua Tim untuk diperbaiki.'), '/po-revisi-ppk?buka=' . (int) $po['id']);
        }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /** POST /po-revisi-ppk/@id/kembalikan-pic -- Ketua Tim menarik revisi dari PIC Cadangan; revisi kembali dikerjakan Ketua Tim (bisa menunjuk PIC Cadangan lagi) */
    public function kembalikanPic($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        if ($this->isSuperadmin()) { $sisi = 'katim'; }
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat mengembalikan revisi ke PIC.');
        $this->wajibState($po, ['ketupel_kerja'], 'PO ini tidak sedang dipegang PIC Cadangan.');
        $cad = (int) ($po['pic_cadangan_id'] ?? 0);
        if ($cad < 1) { $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini tidak sedang dipegang PIC Cadangan.'], 422); }

        $this->gantiStatus($po, ['ketupel_kerja'], 'katim_kerja');   // sekaligus melepas PIC Cadangan
        $namaCad = $this->namaPengguna($cad, 'PIC Cadangan');
        $this->pesan($po, $uid, 'katim', 'Ketua Tim', 'mengembalikan revisi dari PIC Cadangan (' . $namaCad . ') ke PIC. Revisi dikerjakan Ketua Tim.');
        $this->kabariKe([$cad], 'Revisi dikembalikan ke PIC', 'PO ' . $po['nomor_po'] . ': penugasan PIC Cadangan dilepas, revisi dikembalikan ke PIC.', '/po-revisi-ppk');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /* ---- PIC Cadangan (khusus Ketua Tim Selulosa yang menjadi PIC order sendiri) ---- */

    /** Pemegang revisi pada tahap ketupel_kerja: PIC Cadangan bila ditunjuk, kalau tidak Ketua Pelaksana. */
    protected static function idPemegang(array $r) {
        $c = (int) (isset($r['pic_cadangan_id']) ? $r['pic_cadangan_id'] : 0);
        return $c > 0 ? $c : (int) $r['ketua_pelaksana_id'];
    }

    /** Yang perlu dikabari saat revisi disetujui: Ketua Pelaksana dan PIC Cadangan (bila ada). */
    protected static function penerimaTim(array $r) {
        $a = [(int) $r['ketua_pelaksana_id']];
        $c = (int) (isset($r['pic_cadangan_id']) ? $r['pic_cadangan_id'] : 0);
        if ($c > 0 && $c !== $a[0]) { $a[] = $c; }
        return $a;
    }

    /** Ketua Tim (Selulosa / Lingkungan) yang sedang login adalah PIC (Ketua Pelaksana) order ini sendiri. Superadmin tidak dihitung. */
    protected function picSendiri(array $po) {
        $uid = (int) $this->getUserId();
        return !$this->isSuperadmin() && $this->getUserRole() === 'ketua_tim' && $uid > 0
            && $uid === (int) $po['ketua_pelaksana_id'] && in_array((string) $po['jenis_layanan_opti'], ['selulosa', 'lingkungan'], true);
    }

    /** Buat kolom PIC Cadangan di po_kegiatan bila belum ada (self-healing seperti kolom lain). */
    protected function pastikanKolomCadangan() {
        if (self::adaKolom($this->db, 'pic_cadangan_id')) { return true; }
        try {
            $this->db->exec("ALTER TABLE po_kegiatan ADD COLUMN pic_cadangan_id INT NULL DEFAULT NULL, ADD COLUMN pic_cadangan_at DATETIME NULL DEFAULT NULL");
        } catch (\Exception $e) {
            error_log('[PIC Cadangan] gagal membuat kolom: ' . $e->getMessage());
        }
        unset(self::$kolomCache['pic_cadangan_id']);
        return self::adaKolom($this->db, 'pic_cadangan_id');
    }

    /** Staf Tim Kerja (divisi PO ini: Selulosa atau Lingkungan) yang boleh ditunjuk sebagai PIC Cadangan: [['id' => int, 'nama' => string], ...]. Sumber sama dengan daftar Ketua Pelaksana di halaman Ketua Tim. */
    protected function opsiCadangan($kecuali, $divisi = 'selulosa') {
        $out = [];
        $divisi = ($divisi === 'lingkungan') ? 'lingkungan' : 'selulosa';
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.id_user, u.nama_user
                   FROM tb_arsipuser u
                   LEFT JOIN opti_user_map m ON u.id_user = m.id_user AND m.status_tampil = 'show' AND m.is_active = 1
                  WHERE (u.si_opti IN ('tim_kerja_" . $divisi . "', 'pic_po_" . $divisi . "')
                         OR (m.role IN ('pic_po', 'tim_kerja') AND m.jenis_layanan = '" . $divisi . "'))
                  ORDER BY u.nama_user ASC"
            );
            foreach ($rows as $r) {
                if ((int) $r['id_user'] !== (int) $kecuali) { $out[] = ['id' => (int) $r['id_user'], 'nama' => (string) $r['nama_user']]; }
            }
        } catch (\Exception $e) {
            error_log('[PIC Cadangan] gagal memuat daftar staf: ' . $e->getMessage());
        }
        return $out;
    }

    /** POST /po-revisi-ppk/@id/kirim-ppk -- Ketua Tim (kerja sendiri) mengirim langsung ke PPK BLU */
    public function kirimPpk($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat mengirim ke PPK BLU.');
        $this->wajibState($po, ['katim_kerja'], 'PO ini tidak sedang Anda kerjakan.');
        $this->wajibCatatanSelesai($po);

        if ($this->kembaliKeKabalai($po) && !$this->tujuanLewatPpk()) {   // revisi permintaan Kepala Balai: langsung kembali ke Kepala Balai (pilihan Ketua Tim)
            $this->gantiStatus($po, ['katim_kerja'], 'kabalai');
            $this->pesan($po, $uid, 'katim', 'Ketua Tim', 'mengirim revisi ke Kepala Balai.');
            $this->kabariKe(self::idKabalai($this->db), 'Revisi PO masuk', 'PO ' . $po['nomor_po'] . ' sudah direvisi dan menunggu verifikasi ulang Anda.', '/po-kabalai?buka=' . (int) $po['id']);
            $this->kabariPpkRevisiKabalai($po);
            // PO sudah keluar dari daftar Ketua Tim (menunggu Kepala Balai), jadi paketDetail() akan 404: cukup beri tahu browser bahwa pengiriman berhasil
            $this->keluarkanJson(['ok' => true, 'keluar' => true, 'pesan' => 'Revisi dikirim ke Kepala Balai.']);
        }
        $this->gantiStatus($po, ['katim_kerja'], null);
        $this->pesan($po, $uid, 'katim', 'Ketua Tim', $this->teksSiklus($po, $this->pemintaKabalai($po) ? 'mengirim revisi permintaan Kepala Balai ke PPK BLU (diteruskan ke Kepala Balai setelah diverifikasi PPK BLU).' : 'mengirim revisi ke PPK BLU.', 'mengirim revisi ajuan perbaikan PO ke PPK BLU.'));
        $this->kabariKe(self::idPpk($this->db), 'Revisi PO masuk', $this->teksSiklus($po, $this->pemintaKabalai($po) ? 'PO ' . $po['nomor_po'] . ': hasil revisi permintaan Kepala Balai, menunggu verifikasi Anda. Setelah diverifikasi, PO diteruskan ke Kepala Balai.' : 'PO ' . $po['nomor_po'] . ' sudah direvisi dan menunggu verifikasi ulang.', 'Ajuan perbaikan PO ' . $po['nomor_po'] . ' sudah direvisi dan menunggu keputusan Anda.'), '/po-ppk');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /** POST /po-revisi-ppk/@id/setujui-kirim -- Ketua Tim menyetujui hasil revisi Ketua Pelaksana dan mengirim ke PPK BLU */
    public function setujuKirim($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat menyetujui revisi.');
        $this->wajibState($po, ['katim_review'], 'PO ini tidak sedang menunggu review Ketua Tim.');
        if ($this->adaKolomAsal()) {
            $dk = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'katim');
            if ($dk['draf'] > 0) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada ' . $dk['draf'] . ' catatan perbaikan yang belum dikirim. Kembalikan ke Ketua Pelaksana atau hapus catatannya dulu.'], 422);
            }
        }

        if ($this->kembaliKeKabalai($po) && !$this->tujuanLewatPpk()) {   // revisi permintaan Kepala Balai: langsung kembali ke Kepala Balai (pilihan Ketua Tim)
            $this->gantiStatus($po, ['katim_review'], 'kabalai');
            $this->pesan($po, $uid, 'katim', 'Ketua Tim', 'menyetujui revisi dan mengirim ke Kepala Balai.');
            $this->kabariKe(self::idKabalai($this->db), 'Revisi PO masuk', 'PO ' . $po['nomor_po'] . ' sudah direvisi dan menunggu verifikasi ulang Anda.', '/po-kabalai?buka=' . (int) $po['id']);
            $this->kabariKe(self::penerimaTim($po), 'Revisi disetujui', 'PO ' . $po['nomor_po'] . ': revisi disetujui Ketua Tim dan dikirim ke Kepala Balai.', '/po-kegiatan/daftar');
            $this->kabariPpkRevisiKabalai($po);
            $this->keluarkanJson(['ok' => true, 'keluar' => true, 'pesan' => 'Revisi dikirim ke Kepala Balai.']);
        }
        $this->gantiStatus($po, ['katim_review'], null);
        $this->pesan($po, $uid, 'katim', 'Ketua Tim', $this->teksSiklus($po, $this->pemintaKabalai($po) ? 'menyetujui revisi permintaan Kepala Balai dan mengirim ke PPK BLU (diteruskan ke Kepala Balai setelah diverifikasi PPK BLU).' : 'menyetujui revisi dan mengirim ke PPK BLU.', 'menyetujui revisi ajuan perbaikan PO dan mengirim ke PPK BLU.'));
        $this->kabariKe(self::idPpk($this->db), 'Revisi PO masuk', $this->teksSiklus($po, $this->pemintaKabalai($po) ? 'PO ' . $po['nomor_po'] . ': hasil revisi permintaan Kepala Balai, menunggu verifikasi Anda. Setelah diverifikasi, PO diteruskan ke Kepala Balai.' : 'PO ' . $po['nomor_po'] . ' sudah direvisi dan menunggu verifikasi ulang.', 'Ajuan perbaikan PO ' . $po['nomor_po'] . ' sudah direvisi dan menunggu keputusan Anda.'), '/po-ppk');
        $this->kabariKe(self::penerimaTim($po), 'Revisi disetujui', $this->teksSiklus($po, 'PO ' . $po['nomor_po'] . ': revisi disetujui Ketua Tim dan dikirim ke PPK BLU.', 'Ajuan perbaikan PO ' . $po['nomor_po'] . ': revisi disetujui Ketua Tim dan dikirim ke PPK BLU.'), '/po-kegiatan/daftar');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /**
     * POST /po-revisi-ppk/@id/catatan -- Ketua Tim menambah catatan perbaikan (draf) saat review hasil revisi. Field: bagian, teks.
     * Draf baru berlaku (terbuka) setelah Ketua Tim menekan "Kembalikan" (minta-lagi); catatan PPK BLU tidak ikut dibuka ulang.
     */
    public function catatanTambahKatim($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat menambah catatan perbaikan.');
        $this->wajibState($po, ['katim_review'], 'Catatan perbaikan hanya bisa ditambah saat review hasil revisi.');
        $this->wajibKolomAsal();

        $bagian = trim((string) $f3->get('POST.bagian'));
        $teks   = trim((string) $f3->get('POST.teks'));
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $bagian)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Bagian PO tidak valid.'], 422);
        }
        if ($teks === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak boleh kosong.'], 422); }
        if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422);
        }
        $n = $this->hitungCatatan((int) $po['id'], 'ppk');
        if ($n['draf'] + $n['terbuka'] + $n['selesai'] >= self::CATATAN_BATAS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Jumlah catatan pada PO ini sudah mencapai batas ' . self::CATATAN_BATAS . '.'], 422);
        }
        try {
            $this->db->exec(
                "INSERT INTO po_revisi_catatan (po_id, tahap, bagian, teks, state, ronde, asal, putaran, dibuat_oleh, created_at)
                 VALUES (?, 'ppk', ?, ?, 'draf', ?, 'katim', 0, ?, NOW())",
                [1 => (int) $po['id'], 2 => $bagian, 3 => $teks, 4 => (int) $po['ronde_ppk'], 5 => (int) $this->getUserId()]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan catatan.'], 500);
        }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /**
     * POST /po-revisi-ppk/@id/minta-lagi -- Ketua Tim mengembalikan ke Ketua Pelaksana dengan catatan perbaikan per bagian.
     * Syarat: minimal satu catatan draf dari Ketua Tim. Field: alasan (opsional, pengantar singkat).
     */
    public function mintaLagi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'katim', 'Hanya Ketua Tim yang dapat meminta perbaikan lagi.');
        $this->wajibState($po, ['katim_review'], 'PO ini tidak sedang menunggu review Ketua Tim.');
        $this->wajibKolomAsal();

        $alasan = trim((string) $f3->get('POST.alasan'));
        if (mb_strlen($alasan, 'UTF-8') > self::ALASAN_MAKS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Pengantar terlalu panjang (maksimal ' . self::ALASAN_MAKS . ' karakter).'], 422);
        }
        $n = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'katim');
        if ($n['draf'] < 1) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Tambahkan minimal satu catatan perbaikan pada bagian PO yang perlu diperbaiki.'], 422);
        }

        $putaran = 1;
        try {
            $this->db->begin();
            $mx = $this->db->exec(
                "SELECT COALESCE(MAX(putaran), 0) AS m FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'ppk' AND asal = 'katim' AND ronde = ? AND state <> 'draf'",
                [1 => (int) $po['id'], 2 => (int) $po['ronde_ppk']]
            );
            $putaran = (!empty($mx) ? (int) $mx[0]['m'] : 0) + 1;
            $this->db->exec(
                "UPDATE po_revisi_catatan SET state = 'terbuka', putaran = ?
                  WHERE po_id = ? AND tahap = 'ppk' AND asal = 'katim' AND ronde = ? AND state = 'draf'",
                [1 => $putaran, 2 => (int) $po['id'], 3 => (int) $po['ronde_ppk']]
            );
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan SET ppk_status = 'ketupel_kerja', ppk_status_at = NOW(), ppk_alasan = ?, ppk_dibaca_at = NULL
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status = 'katim_review'",
                [1 => ($alasan !== '' ? $alasan : null), 2 => (int) $po['id']]
            );
            if ((int) $diubah === 0) {
                $this->db->rollback();
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
            }
            $this->db->commit();
        } catch (\Exception $e) {
            try { $this->db->rollback(); } catch (\Exception $e2) {}
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengembalikan PO.'], 500);
        }

        $this->pesan($po, $uid, 'katim', 'Ketua Tim', 'meminta perbaikan ' . $putaran . (!empty($po['ajuan_id']) ? ' pada ajuan perbaikan PO' : '') . ' (' . $n['draf'] . ' catatan dari Ketua Tim)' . ($alasan !== '' ? ': ' . $alasan : '.'));
        $this->kabariKe([self::idPemegang($po)], 'Perbaikan lagi diminta', (!empty($po['ajuan_id']) ? 'Ajuan perbaikan PO ' : 'PO ') . $po['nomor_po'] . ': ' . $n['draf'] . ' catatan perbaikan dari Ketua Tim' . ($alasan !== '' ? ' - ' . mb_substr($alasan, 0, 80, 'UTF-8') : '.'), '/po-kegiatan/daftar');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /* ============================================================
     * AKSI KETUA PELAKSANA
     * ============================================================ */

    /** POST /po-revisi-ppk/@id/kirim-katim -- Ketua Pelaksana mengirim hasil revisi ke Ketua Tim */
    public function kirimKatim($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $uid = (int) $this->getUserId();
        $this->wajibSisi($sisi, 'pembuat', 'Hanya Ketua Pelaksana yang dapat mengirim revisi ke Ketua Tim.');
        $this->wajibState($po, ['ketupel_kerja'], 'PO ini tidak sedang didisposisikan kepada Anda.');
        $this->wajibCatatanSelesai($po);

        try {
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan SET ppk_status = 'katim_review', ppk_status_at = NOW(), ppk_alasan = NULL, ppk_dibaca_at = NULL
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status = 'ketupel_kerja'",
                [1 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengirim revisi.'], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
        }

        $this->pesan($po, $uid, 'pembuat', 'Ketua Pelaksana', $this->teksSiklus($po, 'mengirim revisi ' . ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU') . ' ke Ketua Tim.', 'mengirim revisi ajuan perbaikan PO ke Ketua Tim.') . ((int) ($po['pic_cadangan_id'] ?? 0) > 0 ? ' (bertindak sebagai PIC Cadangan)' : ''));
        $this->kabariKe(self::idKatim($this->db, $po['jenis_layanan_opti']), 'Hasil revisi ' . ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU') . ' masuk', $this->teksSiklus($po, 'PO ', 'Ajuan perbaikan PO ') . $po['nomor_po'] . ' sudah direvisi Ketua Pelaksana, menunggu review Anda.', '/po-kegiatan/daftar');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /**
     * POST /po-revisi-ppk/@id/catatan/@nid -- tandai catatan PPK BLU. Field: aksi = selesai | batalselesai
     * Ketua Tim saat katim_kerja, atau Ketua Pelaksana saat ketupel_kerja; hanya catatan putaran yang berjalan.
     */
    public function catatanAksi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $nid  = (int) $params['nid'];
        $aksi = trim((string) $f3->get('POST.aksi'));

        $state = $this->stateDari($po);
        if ($aksi === 'ubah') {
            // Ketua Tim mengubah isi draf catatan perbaikannya sendiri (saat review hasil revisi)
            if ($sisi !== 'katim' || $state !== 'katim_review' || !$this->adaKolomAsal()) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak bisa diubah pada status ini.'], 403);
            }
            $teks = trim((string) $f3->get('POST.teks'));
            if ($teks === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak boleh kosong.'], 422); }
            if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422);
            }
            try {
                $ada = $this->db->exec(
                    "SELECT id FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' AND asal = 'katim' AND state = 'draf'",
                    [1 => $nid, 2 => (int) $po['id']]
                );
                if (empty($ada)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Hanya catatan draf Anda yang bisa diubah.'], 422); }
                $this->db->exec("UPDATE po_revisi_catatan SET teks = ? WHERE id = ? AND po_id = ? AND state = 'draf'", [1 => $teks, 2 => $nid, 3 => (int) $po['id']]);
            } catch (\Exception $e) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengubah catatan.'], 500);
            }
            $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
        }
        if ($aksi === 'hapus') {
            // Ketua Tim menghapus draf catatan perbaikannya sendiri (saat review hasil revisi)
            if ($sisi !== 'katim' || $state !== 'katim_review' || !$this->adaKolomAsal()) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak bisa dihapus pada status ini.'], 403);
            }
            try {
                $diubah = $this->db->exec(
                    "DELETE FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' AND asal = 'katim' AND state = 'draf'",
                    [1 => $nid, 2 => (int) $po['id']]
                );
            } catch (\Exception $e) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menghapus catatan.'], 500);
            }
            if ((int) $diubah === 0) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Hanya catatan draf Anda yang bisa dihapus.'], 422); }
            $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
        }
        $boleh = ($sisi === 'katim' && $state === 'katim_kerja') || ($sisi === 'pembuat' && $state === 'ketupel_kerja');
        if (!$boleh) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan hanya bisa ditandai oleh yang sedang mengerjakan revisi.'], 403);
        }

        try {
            $rows = $this->db->exec(
                "SELECT id, state, ronde FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' LIMIT 1",
                [1 => $nid, 2 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal membaca catatan.'], 500);
        }
        if (empty($rows)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak ditemukan.'], 404); }
        $c = $rows[0];
        if ((int) $c['ronde'] !== (int) $po['ronde_ppk']) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan ini bukan dari putaran revisi yang berjalan.'], 422);
        }

        $uid = (int) $this->getUserId();
        if ($aksi === 'selesai') {
            if ($c['state'] !== 'terbuka') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan ini tidak sedang terbuka.'], 422); }
            $sql = "UPDATE po_revisi_catatan SET state = 'selesai', selesai_oleh = ?, selesai_at = NOW() WHERE id = ? AND po_id = ? AND state = 'terbuka'";
            $prm = [1 => $uid, 2 => $nid, 3 => (int) $po['id']];
        } elseif ($aksi === 'batalselesai') {
            if ($c['state'] !== 'selesai') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan ini belum ditandai diperbaiki.'], 422); }
            $sql = "UPDATE po_revisi_catatan SET state = 'terbuka', selesai_oleh = NULL, selesai_at = NULL WHERE id = ? AND po_id = ? AND state = 'selesai'";
            $prm = [1 => $nid, 2 => (int) $po['id']];
        } else {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Aksi tidak dikenal.'], 422);
        }

        try {
            $diubah = $this->db->exec($sql, $prm);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal memperbarui catatan.'], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan sudah berubah. Muat ulang halaman.'], 409);
        }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], $sisi));
    }

    /**
     * POST /po-revisi-ppk/@id/catatan/@nid/balas -- Ketua Tim / Ketua Pelaksana membalas atau menjelaskan sebuah catatan (field: teks).
     * POST /po-ppk/@id/catatan/@nid/balas        -- PPK BLU membalas catatan miliknya. Balasan tidak mengubah status catatan.
     */
    public function catatanBalas($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $this->simpanBalasan($f3, $po, $sisi, (int) $params['nid']);
    }

    public function catatanBalasPpk($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        $this->simpanBalasan($f3, $po, 'ppk', (int) $params['nid']);
    }

    protected function simpanBalasan($f3, array $po, $sisi, $nid) {
        $teks = trim((string) $f3->get('POST.teks'));
        if ($teks === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan tidak boleh kosong.'], 422); }
        if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422);
        }
        $state = $this->stateDari($po);
        if (!in_array($state, ['ppk_minta', 'katim_kerja', 'ketupel_kerja', 'katim_review'], true)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan hanya bisa ditulis selama PO dalam proses revisi.'], 403);
        }
        if (!$this->siapkanTabelBalasan()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Tabel balasan belum bisa dibuat. Hubungi admin.'], 500); }

        try {
            $rows = $this->db->exec(
                "SELECT id, bagian, state, ronde, " . ($this->adaKolomAsal() ? "asal" : "'ppk' AS asal") . " FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' LIMIT 1",
                [1 => $nid, 2 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal membaca catatan.'], 500);
        }
        if (empty($rows)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak ditemukan.'], 404); }
        $c = $rows[0];
        if ($sisi === 'ppk' && $c['asal'] === 'katim') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan ini bukan milik PPK BLU.'], 403); }
        if ($c['state'] !== 'terbuka') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan hanya bisa ditulis pada catatan yang masih perlu diperbaiki.'], 422); }
        if ((int) $c['ronde'] !== (int) $po['ronde_ppk']) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan ini bukan dari putaran revisi yang berjalan.'], 422); }

        $uid = (int) $this->getUserId();
        try {
            $this->db->exec(
                "INSERT INTO po_catatan_balasan (catatan_id, po_id, sisi, teks, dibuat_oleh, created_at) VALUES (?, ?, ?, ?, ?, NOW())",
                [1 => $nid, 2 => (int) $po['id'], 3 => $sisi, 4 => $teks, 5 => $uid]
            );
        } catch (\Exception $e) {
            error_log('[PO balasan] gagal menyimpan: ' . $e->getMessage());
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan balasan.'], 500);
        }

        // kabari pihak lawan bicara (dan rekan satu tim yang sedang memegang PO)
        try {
            $katim = self::idKatim($this->db, $po['jenis_layanan_opti']);
            $ketupel = !empty($po['ketua_pelaksana_id']) ? [self::idPemegang($po)] : [];
            $untukPpk = []; $untukTim = [];
            if ($c['asal'] === 'katim') { $untukTim = ($sisi === 'pembuat') ? $katim : $ketupel; }
            elseif ($sisi === 'ppk') { $untukTim = ($state === 'ketupel_kerja') ? $ketupel : $katim; }
            else {
                $untukPpk = $this->idPeminta($po);
                if ($sisi === 'pembuat') { $untukTim = $katim; } elseif ($state === 'ketupel_kerja') { $untukTim = $ketupel; }
            }
            $bersih = function (array $a) use ($uid) { return array_values(array_filter(array_unique(array_map('intval', $a)), function ($x) use ($uid) { return $x > 0 && $x !== $uid; })); };
            $untukPpk = $bersih($untukPpk); $untukTim = $bersih($untukTim);
            $peran = ['ppk' => ($this->pemintaKabalai($po) ? 'Kepala Balai' : 'PPK BLU'), 'katim' => 'Ketua Tim', 'pembuat' => 'Ketua Pelaksana'][$sisi];
            $pesanN = 'PO ' . $po['nomor_po'] . ': ' . $this->namaPengguna($uid, $peran) . ' (' . $peran . ') membalas catatan pada bagian ' . $c['bagian'] . '.';
            if (!empty($untukPpk)) { $this->kabariKe($untukPpk, 'Balasan catatan revisi', $pesanN, $this->urlPeminta($po)); }
            if (!empty($untukTim)) { $this->kabariKe($untukTim, 'Balasan catatan revisi', $pesanN, '/po-revisi-ppk?buka=' . (int) $po['id']); }
        } catch (\Throwable $eN) { error_log('[PO balasan] notifikasi gagal: ' . $eN->getMessage()); }

        $bal = $this->balasanDari([$nid]);
        $this->keluarkanJson(['ok' => true, 'catatan_id' => $nid, 'balasan' => isset($bal[$nid]) ? $bal[$nid] : []]);
    }

    /** POST /po-revisi-ppk/@id/catatan/@nid/balas/@bid -- Ketua Tim / Ketua Pelaksana mengubah atau menghapus balasan miliknya (field: aksi = ubah | hapus, teks). */
    public function balasanAksi($f3, $params) {
        list($po, $sisi) = $this->aksesRevisi((int) $params['id']);
        $this->ubahHapusBalasan($f3, $po, $sisi, (int) $params['nid'], (int) $params['bid']);
    }

    /** POST /po-ppk/@id/catatan/@nid/balas/@bid -- PPK BLU mengubah atau menghapus balasan miliknya. */
    public function balasanAksiPpk($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        $this->ubahHapusBalasan($f3, $po, 'ppk', (int) $params['nid'], (int) $params['bid']);
    }

    /**
     * Ubah / hapus satu balasan. Hanya pemilik balasan, dan hanya selama syarat membalas masih berlaku (PO dalam proses revisi, catatan masih terbuka, putaran berjalan).
     * Kalau semua balasan sebuah catatan dihapus, catatan itu otomatis tampil merah lagi (belum ditanggapi).
     */
    protected function ubahHapusBalasan($f3, array $po, $sisi, $nid, $bid) {
        $aksi = trim((string) $f3->get('POST.aksi'));
        if ($aksi !== 'ubah' && $aksi !== 'hapus') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Aksi tidak dikenal.'], 422); }
        $state = $this->stateDari($po);
        if (!in_array($state, ['ppk_minta', 'katim_kerja', 'ketupel_kerja', 'katim_review'], true)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan hanya bisa diubah selama PO dalam proses revisi.'], 403);
        }
        if (!$this->siapkanTabelBalasan()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Tabel balasan belum bisa dibuat. Hubungi admin.'], 500); }
        $uid = (int) $this->getUserId();
        try {
            $cat = $this->db->exec(
                "SELECT id, state, ronde, " . ($this->adaKolomAsal() ? "asal" : "'ppk' AS asal") . " FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' LIMIT 1",
                [1 => $nid, 2 => (int) $po['id']]
            );
            $bal = $this->db->exec(
                "SELECT id, dibuat_oleh FROM po_catatan_balasan WHERE id = ? AND catatan_id = ? AND po_id = ? LIMIT 1",
                [1 => $bid, 2 => $nid, 3 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal membaca balasan.'], 500);
        }
        if (empty($cat) || empty($bal)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan tidak ditemukan. Muat ulang halaman.'], 404); }
        if ((int) $bal[0]['dibuat_oleh'] !== $uid) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Hanya penulis balasan yang bisa mengubah atau menghapusnya.'], 403); }
        // Catatan yang sudah dibalas otomatis ditandai selesai di form Ketua Tim / Ketua Pelaksana, jadi di sisi mereka balasannya tetap boleh diubah / dihapus
        $stCat = (string) $cat[0]['state'];
        if (!($stCat === 'terbuka' || ($stCat === 'selesai' && $sisi !== 'ppk')) || (int) $cat[0]['ronde'] !== (int) $po['ronde_ppk']) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan ini sudah tidak bisa diubah (catatan sudah ditutup atau bukan putaran berjalan).'], 422);
        }
        try {
            if ($aksi === 'ubah') {
                $teks = trim((string) $f3->get('POST.teks'));
                if ($teks === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan tidak boleh kosong.'], 422); }
                if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) {
                    $this->keluarkanJson(['ok' => false, 'pesan' => 'Balasan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422);
                }
                $this->db->exec("UPDATE po_catatan_balasan SET teks = ? WHERE id = ? AND dibuat_oleh = ?", [1 => $teks, 2 => $bid, 3 => $uid]);
            } else {
                $this->db->exec("DELETE FROM po_catatan_balasan WHERE id = ? AND dibuat_oleh = ?", [1 => $bid, 2 => $uid]);
            }
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan perubahan balasan.'], 500);
        }
        $semua = $this->balasanDari([$nid]);
        $this->keluarkanJson(['ok' => true, 'catatan_id' => $nid, 'balasan' => isset($semua[$nid]) ? $semua[$nid] : []]);
    }

    /** Tabel balasan catatan; dibuat otomatis sekali kalau belum ada. */
    protected function siapkanTabelBalasan() {
        static $ok = null;
        if ($ok !== null) { return $ok; }
        try {
            $this->db->exec(
                "CREATE TABLE IF NOT EXISTS po_catatan_balasan (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    catatan_id INT UNSIGNED NOT NULL,
                    po_id INT UNSIGNED NOT NULL,
                    sisi VARCHAR(10) NOT NULL,
                    teks TEXT NOT NULL,
                    dibuat_oleh INT UNSIGNED NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_catatan (catatan_id),
                    KEY idx_po (po_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
            $ok = true;
        } catch (\Exception $e) {
            error_log('[PO balasan] gagal membuat tabel po_catatan_balasan: ' . $e->getMessage());
            $ok = false;
        }
        return $ok;
    }

    /** Balasan per catatan: [id_catatan => [ {id, sisi, oleh, peran, teks, waktu}, ... ]] urut waktu. Kosong kalau tabel belum ada. */
    protected function balasanDari(array $ids) {
        $hasil = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids) || !$this->siapkanTabelBalasan()) { return $hasil; }
        try {
            $rows = $this->db->exec("SELECT id, catatan_id, sisi, teks, dibuat_oleh, created_at FROM po_catatan_balasan WHERE catatan_id IN (" . implode(',', $ids) . ") ORDER BY id ASC");
        } catch (\Exception $e) {
            return $hasil;
        }
        $peta = $this->petaNamaUser(array_map(function ($r) { return $r['dibuat_oleh']; }, $rows));
        $peran = ['ppk' => 'PPK BLU', 'katim' => 'Ketua Tim', 'pembuat' => 'Ketua Pelaksana'];
        foreach ($rows as $r) {
            $s = isset($peran[$r['sisi']]) ? $r['sisi'] : 'katim';
            $idu = (int) $r['dibuat_oleh'];
            $hasil[(int) $r['catatan_id']][] = ['id' => (int) $r['id'], 'sisi' => $s, 'oleh' => isset($peta[$idu]) ? $peta[$idu] : $peran[$s], 'peran' => $peran[$s],
                                                'teks' => (string) $r['teks'], 'waktu' => (string) $r['created_at'], 'milik' => $idu === (int) $this->getUserId()];
        }
        return $hasil;
    }

    /** GET /po-revisi-ppk/@id/catatan-form -- catatan yang harus dikerjakan, untuk panel di form Edit PO */
    public function catatanForm($f3, $params) {
        $this->requireAuth();
        $poId = (int) $params['id'];
        $uid = (int) $this->getUserId();
        list($boleh, $pesan, $konteks) = self::izinEdit($this->db, $poId, (string) $this->getUserRole(), $this->isSuperadmin(), $uid);
        if (!$boleh) { $this->keluarkanJson(['ok' => false, 'pesan' => $pesan], 403); }
        if ($konteks === '' || $konteks === 'katim') { $this->keluarkanJson(['ok' => true, 'konteks' => $konteks, 'catatan' => []]); }

        try {
            if ($konteks === 'ppk') {
                $kAsal = $this->adaKolomAsal() ? 'c.asal, c.putaran' : "'ppk' AS asal, 0 AS putaran";
                $rows = $this->db->exec(
                    "SELECT c.id, c.bagian, c.teks, c.state, c.ronde, c.created_at, " . $kAsal . " FROM po_revisi_catatan c
                       JOIN po_kegiatan p ON p.id = c.po_id
                      WHERE c.po_id = ? AND c.tahap = 'ppk' AND c.state <> 'draf' AND c.ronde = p.ronde_ppk ORDER BY c.id ASC",
                    [1 => $poId]
                );
            } else {
                $rows = $this->db->exec(
                    "SELECT c.id, c.bagian, c.teks, c.state, c.ronde, c.created_at FROM po_revisi_catatan c
                       JOIN po_kegiatan p ON p.id = c.po_id
                      WHERE c.po_id = ? AND c.tahap = 'review' AND c.state <> 'draf' AND c.ronde = p.ronde_revisi ORDER BY c.id ASC",
                    [1 => $poId]
                );
            }
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal memuat catatan.'], 500);
        }

        $catatan = [];
        foreach ($rows as $r) {
            $it = ['id' => (int) $r['id'], 'bagian' => (string) $r['bagian'], 'teks' => (string) $r['teks'], 'state' => (string) $r['state']];
            if ($konteks === 'ppk') { $it['asal'] = isset($r['asal']) ? (string) $r['asal'] : 'ppk'; $it['putaran'] = isset($r['putaran']) ? (int) $r['putaran'] : 0; }
            $catatan[] = $it;
        }
        if ($konteks === 'ppk') {
            $bal = $this->balasanDari(array_map(function ($c) { return $c['id']; }, $catatan));
            foreach ($catatan as $i => $c) { $catatan[$i]['balasan'] = isset($bal[$c['id']]) ? $bal[$c['id']] : []; }
        }
        $ajuanForm = null;
        try {
            $poAj = $this->ambilPo($poId);
            if ($poAj && !empty($poAj['ajuan_id'])) {
                $ia = \PoAjuanPerbaikanController::infoAjuan($this->db, [(int) $poAj['ajuan_id']]);
                $ajuanForm = isset($ia[(int) $poAj['ajuan_id']]) ? $ia[(int) $poAj['ajuan_id']] : null;
            }
        } catch (\Throwable $eAj) { $ajuanForm = null; }
        $this->keluarkanJson(['ok' => true, 'konteks' => $konteks, 'catatan' => $catatan, 'kirim' => $this->aksiKirimForm($poId, $konteks), 'ajuan' => $ajuanForm]);
    }

    /**
     * Tombol "kirim" di form Edit PO (muncul saat semua catatan sudah ditandai diperbaiki). null kalau pengguna ini tidak berhak mengirim.
     * review (Ketua Pelaksana) -> kirim revisi ke Ketua Tim; ppk + katim_kerja (Ketua Tim) -> PPK BLU; ppk + ketupel_kerja (Ketua Pelaksana) -> Ketua Tim.
     */
    protected function aksiKirimForm($poId, $konteks) {
        try { $po = $this->ambilPo((int) $poId); } catch (\Exception $e) { $po = null; }
        if (!$po) { return null; }
        $uid = (int) $this->getUserId();
        $pembuat = ($uid > 0 && $uid === self::idPemegang($po)) || $this->isSuperadmin();   // superadmin boleh menggantikan Ketua Pelaksana; PIC Cadangan memegang revisi bila ditunjuk
        $id = (int) $po['id'];
        if ($konteks === 'review') {
            return $pembuat ? ['url' => '/po-kegiatan/' . $id . '/kirim-revisi', 'label' => 'Kirim revisi ke Ketua Tim'] : null;
        }
        if ($konteks === 'ppk') {
            $ps = (string) $po['ppk_status'];
            // [BARU] ajuan perbaikan setelah PO disetujui: pengaju (Ketua Tim atau Ketua Pelaksana) mengirim langsung ke PPK BLU
            if (!empty($po['ajuan_id'])) {
                if ($ps === 'katim_kerja' && $this->modeRevisi() === 'katim') { return ['url' => '/po-ajuan/' . $id . '/kirim', 'label' => 'Kirim ke PPK BLU']; }
                if ($ps === 'ketupel_kerja' && $pembuat) { return ['url' => '/po-ajuan/' . $id . '/kirim', 'label' => 'Kirim ke PPK BLU']; }
            }
            if ($ps === 'katim_kerja' && $this->modeRevisi() === 'katim') {
                // revisi permintaan Kepala Balai: Ketua Tim memilih tujuan, lewat PPK BLU dulu ('ppk') atau langsung ke Kepala Balai ('kabalai')
                if ($this->kembaliKeKabalai($po)) {
                    return ['url' => '/po-revisi-ppk/' . $id . '/kirim-ppk', 'label' => 'Kirim ke PPK BLU', 'tujuan' => 'ppk',
                        'alt' => ['url' => '/po-revisi-ppk/' . $id . '/kirim-ppk', 'label' => 'Kirim ke Kepala Balai', 'tujuan' => 'kabalai']];
                }
                return ['url' => '/po-revisi-ppk/' . $id . '/kirim-ppk', 'label' => 'Kirim ke PPK BLU'];
            }
            if ($ps === 'ketupel_kerja' && $pembuat) { return ['url' => '/po-revisi-ppk/' . $id . '/kirim-katim', 'label' => 'Kirim revisi ke Ketua Tim']; }
        }
        return null;
    }

    /* ============================================================
     * AKSI PPK BLU
     * ============================================================ */

    /** POST /po-ppk/@id/catatan -- PPK BLU menambah catatan (draf). Field: bagian, teks */
    public function catatanTambah($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        if (strtolower(trim((string) ($po['order_status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, (int) ($po['order_id'] ?? 0))) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci.'], 422);
        }
        $this->wajibState($po, ['ppk_cek'], 'Catatan hanya bisa ditambah saat PO berada di PPK BLU.');

        $bagian = trim((string) $f3->get('POST.bagian'));
        $teks   = trim((string) $f3->get('POST.teks'));
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $bagian)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Bagian PO tidak valid.'], 422);
        }
        if ($teks === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak boleh kosong.'], 422); }
        if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422);
        }
        $n = $this->hitungCatatan((int) $po['id'], 'ppk');
        if ($n['draf'] + $n['terbuka'] + $n['selesai'] >= self::CATATAN_BATAS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Jumlah catatan pada PO ini sudah mencapai batas ' . self::CATATAN_BATAS . '.'], 422);
        }

        try {
            $this->db->exec(
                "INSERT INTO po_revisi_catatan (po_id, tahap, bagian, teks, state, ronde, dibuat_oleh, created_at)
                 VALUES (?, 'ppk', ?, ?, 'draf', 0, ?, NOW())",
                [1 => (int) $po['id'], 2 => $bagian, 3 => $teks, 4 => (int) $this->getUserId()]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan catatan. Sudah menjalankan migration_po_revisi_ppk.sql?'], 500);
        }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** POST /po-ppk/@id/catatan/@nid -- hapus draf catatan. Field: aksi = hapus */
    public function catatanHapus($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        $nid = (int) $params['nid'];
        $aksiCat = trim((string) $f3->get('POST.aksi'));
        if ($aksiCat === 'ubah') {   // ubah isi catatan draf milik PPK BLU (sebelum dikirim)
            $this->wajibState($po, ['ppk_cek'], 'Catatan hanya bisa diubah saat PO berada di PPK BLU.');
            $teks = trim((string) $f3->get('POST.teks'));
            if ($teks === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan tidak boleh kosong.'], 422); }
            if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Catatan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422);
            }
            try {
                $ada = $this->db->exec(
                    "SELECT id FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' AND state = 'draf'" . $this->sqlAsalPpk(),
                    [1 => $nid, 2 => (int) $po['id']]
                );
                if (empty($ada)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Hanya catatan draf yang bisa diubah.'], 422); }
                $this->db->exec("UPDATE po_revisi_catatan SET teks = ? WHERE id = ? AND po_id = ? AND state = 'draf'", [1 => $teks, 2 => $nid, 3 => (int) $po['id']]);
            } catch (\Exception $e) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengubah catatan.'], 500);
            }
            $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
        }
        if ($aksiCat !== 'hapus') {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Aksi tidak dikenal.'], 422);
        }
        try {
            $diubah = $this->db->exec(
                "DELETE FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'ppk' AND state = 'draf'" . $this->sqlAsalPpk(),
                [1 => $nid, 2 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menghapus catatan.'], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Hanya catatan draf yang bisa dihapus.'], 422);
        }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** POST /po-ppk/@id/minta-revisi -- kirim semua draf ke Ketua Tim */
    public function mintaRevisi($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        if (strtolower(trim((string) ($po['order_status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, (int) ($po['order_id'] ?? 0))) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci.'], 422);
        }
        $uid = (int) $this->getUserId();
        $this->wajibState($po, ['ppk_cek'], 'Revisi hanya bisa diminta saat PO berada di PPK BLU.');

        $n = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'ppk');
        if ($n['draf'] < 1) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Belum ada catatan untuk dikirim. Tambahkan catatan dulu.'], 422);
        }

        $ronde = (int) $po['ronde_ppk'] + 1;
        self::siapkanKolomKabalai($this->db);
        try {
            $this->db->begin();
            $this->db->exec(
                "UPDATE po_revisi_catatan SET state = 'terbuka', ronde = ? WHERE po_id = ? AND tahap = 'ppk' AND state = 'draf'" . $this->sqlAsalPpk(),
                [1 => $ronde, 2 => (int) $po['id']]
            );
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan
                    SET ppk_status = 'minta', ronde_ppk = ?, ppk_minta_at = NOW(), ppk_status_at = NOW(), ppk_alasan = NULL, ppk_dibaca_at = NULL" . ($this->kolomAda('minta_dari') ? ', minta_dari = NULL, kabalai_alasan = NULL, kabalai_alasan_at = NULL' : '') . "
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status IS NULL AND (validasi_keuangan_at IS NULL OR ajuan_id IS NOT NULL)",
                [1 => $ronde, 2 => (int) $po['id']]
            );
            if ((int) $diubah === 0) {
                $this->db->rollback();
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
            }
            $this->db->commit();
        } catch (\Exception $e) {
            try { $this->db->rollback(); } catch (\Exception $e2) {}
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengirim permintaan revisi.'], 500);
        }

        $this->simpanBaselinePpk((int) $po['id']);   // isi PO saat PPK BLU meminta revisi = pembanding untuk sorotan perubahan saat PO kembali
        $this->pesan($po, $uid, 'katim', 'PPK BLU', 'meminta revisi ' . (!empty($po['ajuan_id']) ? 'ajuan perbaikan PO ' : '') . '(' . $n['draf'] . ' catatan). Menunggu keputusan Ketua Tim.');
        $this->kabariKe(self::idKatim($this->db, $po['jenis_layanan_opti']), 'PPK BLU meminta revisi', $this->teksSiklus($po, 'PO ' . $po['nomor_po'] . ': ' . $n['draf'] . ' catatan dari PPK BLU. Tentukan siapa yang mengerjakan.', 'Ajuan perbaikan PO ' . $po['nomor_po'] . ': PPK BLU meminta revisi (' . $n['draf'] . ' catatan). Tentukan siapa yang mengerjakan.'), '/po-kegiatan/daftar');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** POST /po-ppk/@id/catatan-ppk -- simpan catatan PPK BLU saja (tanpa verifikasi / minta revisi), dipanggil otomatis saat mengetik. */
    public function simpanCatatanPpk($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        if (strtolower(trim((string) ($po['order_status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, (int) ($po['order_id'] ?? 0))) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci.'], 422);
        }
        $this->wajibState($po, ['ppk_cek'], 'Catatan hanya bisa diisi saat PO berada di PPK BLU.');
        $catatan = mb_substr(trim((string) $f3->get('POST.catatan')), 0, 500);
        if (!$this->siapkanKolomCatatanPpk()) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom catatan PPK BLU belum bisa dibuat di database.'], 500);
        }
        try {
            $this->db->exec("UPDATE po_kegiatan SET catatan_ppk = ? WHERE id = ? AND (validasi_keuangan_at IS NULL OR ajuan_id IS NOT NULL)", [1 => $catatan, 2 => (int) $po['id']]);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan catatan.'], 500);
        }
        $this->keluarkanJson(['ok' => true]);
    }

    /** POST /po-ppk/@id/validasi -- PPK BLU memvalidasi. PO selesai dan terkunci. */
    public function validasi($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        if (strtolower(trim((string) ($po['order_status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, (int) ($po['order_id'] ?? 0))) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci.'], 422);
        }
        $uid = (int) $this->getUserId();
        $this->wajibState($po, ['ppk_cek'], 'PO hanya bisa diverifikasi saat berada di PPK BLU.');
        $n = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'ppk');
        if ($n['draf'] > 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada ' . $n['draf'] . ' catatan draf yang belum dikirim. Kirim lewat Minta revisi atau hapus dulu.'], 422);
        }

        // [BARU] PO yang sedang diajukan perbaikan: menyetujui = menyetujui ajuan. Tanggal verifikasi PPK BLU yang pertama tidak diubah.
        if (!empty($po['ajuan_id'])) {
            $catatanAj = '';
            if ($f3->exists('POST.catatan')) {
                $catatanAj = mb_substr(trim((string) $f3->get('POST.catatan')), 0, 500);
                if ($this->siapkanKolomCatatanPpk()) {
                    try { $this->db->exec("UPDATE po_kegiatan SET catatan_ppk = ? WHERE id = ?", [1 => $catatanAj, 2 => (int) $po['id']]); } catch (\Exception $eCat) {}
                }
            }
            try {
                $perluTtd = \PoAjuanPerbaikanController::setujuiAjuan($this->db, (int) $po['id'], (int) $po['ajuan_id'], $uid, $catatanAj);
            } catch (\Exception $eAj) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyetujui ajuan perbaikan.'], 500);
            }
            try { if (class_exists('PoTtdSnapshot')) { \PoTtdSnapshot::bekukan($this->db, (int) $po['id'], 'ppk'); } } catch (\Throwable $eSnap) { error_log('[PoTtdSnapshot] ' . $eSnap->getMessage()); }
            $this->pesan($po, $uid, 'katim', 'PPK BLU', 'menyetujui ajuan perbaikan PO.' . ($perluTtd ? ' PO bertanda tangan lama dilepas dan perlu diunggah ulang.' : ''));
            $tujuanAj = self::idKatim($this->db, $po['jenis_layanan_opti']);
            $tujuanAj[] = (int) $po['ketua_pelaksana_id'];
            $this->kabariKe($tujuanAj, 'Ajuan perbaikan PO disetujui', 'PO ' . $po['nomor_po'] . ': ajuan perbaikan disetujui PPK BLU.' . ($perluTtd ? ' Cetak PO terbaru, tanda tangani, lalu unggah ulang PO bertanda tangan di Tahap 8.' : ''), !empty($po['order_id']) ? '/order/' . (int) $po['order_id'] : '/po-kegiatan/daftar');
            $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
        }

        // [BARU] Verifikasi Kepala Balai: bila berlaku, PPK BLU TIDAK langsung mengaktifkan PO. PO diteruskan ke Kepala Balai (ppk_status = 'kabalai'),
        // validasi_keuangan_at tetap kosong sampai Kepala Balai memverifikasi. Bila tidak berlaku (tidak ada akun Kepala Balai aktif / saklar mati), alur lama di bawah.
        if (self::kabalaiBerlaku($this->db)) {
            if (!self::siapkanKolomKabalai($this->db)) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom tahap Kepala Balai belum bisa dibuat di database. Hubungi admin.'], 500);
            }
            $setK = "ppk_status = 'kabalai', ppk_status_at = NOW(), ppk_dibaca_at = NULL, ppk_validasi_at = NOW(), ppk_validasi_by = ?, kabalai_alasan = NULL, kabalai_alasan_at = NULL, minta_dari = NULL";
            $prmK = [1 => $uid];
            $iK = 2;
            if ($f3->exists('POST.catatan')) {
                $catatanK = mb_substr(trim((string) $f3->get('POST.catatan')), 0, 500);
                if ($this->siapkanKolomCatatanPpk()) { $setK .= ', catatan_ppk = ?'; $prmK[$iK++] = $catatanK; }
            }
            $prmK[$iK++] = (int) $po['id'];
            try {
                $diubahK = $this->db->exec(
                    "UPDATE po_kegiatan SET " . $setK . "
                      WHERE id = ? AND status_review = 'disetujui' AND ppk_status IS NULL AND validasi_keuangan_at IS NULL",
                    $prmK
                );
            } catch (\Exception $e) {
                error_log('[PO PPK BLU -> Kepala Balai] gagal menyimpan verifikasi PO #' . (int) $po['id'] . ': ' . $e->getMessage());
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan verifikasi: ' . $e->getMessage()], 500);
            }
            if ((int) $diubahK === 0) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
            }
            $this->pesan($po, $uid, 'katim', 'PPK BLU', 'memverifikasi PO dan meneruskannya ke Kepala Balai.');
            $this->simpanBaselinePpk((int) $po['id']);   // isi PO yang PPK BLU setujui = pembanding sorotan "yang berubah" bila Kepala Balai meminta revisi
            $this->kabariKe(self::idKabalai($this->db), 'PO menunggu verifikasi Kepala Balai', 'PO ' . $po['nomor_po'] . ' sudah diverifikasi PPK BLU dan menunggu verifikasi Kepala Balai.', '/po-kabalai?buka=' . (int) $po['id']);
            $tujuanK = self::idKatim($this->db, $po['jenis_layanan_opti']);
            $tujuanK[] = (int) $po['ketua_pelaksana_id'];
            $this->kabariKe($tujuanK, 'PO diteruskan ke Kepala Balai', 'PO ' . $po['nomor_po'] . ' sudah diverifikasi PPK BLU dan kini menunggu verifikasi Kepala Balai.', !empty($po['order_id']) ? '/order/' . (int) $po['order_id'] : '/po-kegiatan');
            $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
        }

        $set = 'validasi_keuangan_at = NOW()';
        $prm = [];
        $i = 1;
        if ($this->kolomAda('validasi_keuangan_by')) { $set .= ', validasi_keuangan_by = ?'; $prm[$i++] = $uid; }
        // Catatan PPK BLU (opsional) ikut terkirim bersama verifikasi (isi kolom catatan di dock). Kolom dibuat otomatis kalau belum ada.
        if ($f3->exists('POST.catatan')) {
            $catatan = mb_substr(trim((string) $f3->get('POST.catatan')), 0, 500);
            if ($this->siapkanKolomCatatanPpk()) { $set .= ', catatan_ppk = ?'; $prm[$i++] = $catatan; }
        }
        $prm[$i++] = (int) $po['id'];
        try {
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan SET " . $set . "
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status IS NULL AND validasi_keuangan_at IS NULL",
                $prm
            );
        } catch (\Exception $e) {
            error_log('[PO PPK BLU] gagal menyimpan verifikasi PO #' . (int) $po['id'] . ': ' . $e->getMessage());
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan verifikasi: ' . $e->getMessage()], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
        }
        // Bekukan gambar TTD PPK BLU untuk PO ini (dokumen lama tidak ikut berubah bila TTD akun diganti / pejabat berganti).
        try { if (class_exists('PoTtdSnapshot')) { \PoTtdSnapshot::bekukan($this->db, (int) $po['id'], 'ppk'); } } catch (\Throwable $eSnap) { error_log('[PoTtdSnapshot] ' . $eSnap->getMessage()); }

        $this->pesan($po, $uid, 'katim', 'PPK BLU', 'memverifikasi PO.');
        $tujuan = self::idKatim($this->db, $po['jenis_layanan_opti']);
        $tujuan[] = (int) $po['ketua_pelaksana_id'];
        $this->kabariKe($tujuan, 'PO diverifikasi PPK BLU', 'PO ' . $po['nomor_po'] . ' telah diverifikasi PPK BLU dan resmi Aktif. Pelaksanaan kegiatan dapat berjalan dan Tahap 10 (Laporan Akhir) kini terbuka.', !empty($po['order_id']) ? '/order/' . (int) $po['order_id'] : '/po-kegiatan/daftar');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** Pastikan kolom po_kegiatan.catatan_ppk ada (dibuat otomatis sekali). false kalau tidak bisa dibuat. */
    protected function siapkanKolomCatatanPpk() {
        if ($this->kolomAda('catatan_ppk')) { return true; }
        try {
            $this->db->exec('ALTER TABLE po_kegiatan ADD COLUMN `catatan_ppk` TEXT NULL');
        } catch (\Exception $e) {
            error_log('[PO PPK] gagal membuat kolom catatan_ppk: ' . $e->getMessage());
            return false;
        }
        self::$kolomCache['catatan_ppk'] = true;
        return true;
    }

    /* ============================================================
     * HOOK UNTUK CONTROLLER LAIN (static)
     * ============================================================ */

    /**
     * Siapa boleh mengedit PO sekarang? Dipakai di PoKegiatanController::edit() dan update().
     * @return array [bool boleh, string pesan, string konteks]  konteks: '' (draf) | 'review' | 'ppk' | 'katim' (Ketua Tim mengedit sendiri saat review)
     */
    public static function izinEdit($db, $poId, $role, $superadmin, $userId) {
        $r = null;
        try {
            $rows = $db->exec(
                "SELECT p.status, p.status_review, p.ppk_status, " . (self::adaKolom($db, 'pic_cadangan_id') ? 'p.pic_cadangan_id' : 'NULL AS pic_cadangan_id') . ", o.ketua_pelaksana_id, o.jenis_layanan_opti
                   FROM po_kegiatan p JOIN order_layanan o ON o.id = p.order_id WHERE p.id = ?",
                [1 => (int) $poId]
            );
            $r = !empty($rows) ? $rows[0] : null;
        } catch (\Exception $e) {
            try {   // kolom ppk_status belum ada (migration belum jalan)
                $rows = $db->exec(
                    "SELECT p.status, p.status_review, NULL AS ppk_status, NULL AS pic_cadangan_id, o.ketua_pelaksana_id, o.jenis_layanan_opti
                       FROM po_kegiatan p JOIN order_layanan o ON o.id = p.order_id WHERE p.id = ?",
                    [1 => (int) $poId]
                );
                $r = !empty($rows) ? $rows[0] : null;
            } catch (\Exception $e2) {
                return [true, '', ''];   // jangan memblokir editing kalau tabel tidak terbaca
            }
        }
        if (!$r) { return [false, 'PO tidak ditemukan.', '']; }
        if (!in_array($r['status'], ['terkirim', 'disetujui_mitra', 'disetujui'], true)) { return [true, '', '']; }   // draf biasa; PO yang sudah diverifikasi Tim Mitra statusnya 'disetujui_mitra'

        $pembuat = ((int) $userId > 0 && (int) $userId === self::idPemegang($r));   // PIC Cadangan (bila ditunjuk) menggantikan Ketua Pelaksana
        $sr = (string) $r['status_review'];
        $ps = (string) $r['ppk_status'];

        if ($sr === 'perlu_revisi') {
            return [true, '', 'review'];   // sama seperti PoReviewController::bolehEdit(): aturan lama tidak diubah
        }
        if ($sr === 'disetujui') {
            // [BARU] Ketua Tim sedang mereview hasil revisi PPK BLU dari Ketua Pelaksana: boleh langsung memperbaiki isi PO (status revisi tidak berubah)
            if ($ps === 'katim_review') {
                if ($superadmin) { return [true, '', 'katim']; }
                if ($role === 'ketua_tim') {
                    $div = isset($_SESSION['jenis_layanan_opti']) ? (string) $_SESSION['jenis_layanan_opti'] : '';
                    if (!in_array($div, ['selulosa', 'lingkungan'], true) || $div === (string) $r['jenis_layanan_opti']) { return [true, '', 'katim']; }
                    return [false, 'PO ini bukan dari divisi Anda.', ''];
                }
                return [false, 'Hasil revisi PPK BLU sedang direview Ketua Tim.', ''];
            }
            if ($ps === 'katim_kerja') {
                if ($superadmin || $role === 'ketua_tim') { return [true, '', 'ppk']; }
                return [false, 'Revisi PPK BLU sedang dikerjakan Ketua Tim.', ''];
            }
            if ($ps === 'ketupel_kerja') {
                if ($superadmin || $pembuat) { return [true, '', 'ppk']; }
                if ((int) ($r['pic_cadangan_id'] ?? 0) > 0) { return [false, 'Revisi sedang dipegang PIC Cadangan. PO tidak dapat diedit sampai revisi dikirim atau dikembalikan ke PIC.', '']; }
                return [false, 'Revisi PPK BLU sedang dikerjakan Ketua Pelaksana pembuat PO.', ''];
            }
            return [false, 'PO sudah disetujui dan dikunci. Perubahan hanya bisa lewat revisi dari PPK BLU, atau minta Ketua Tim membuka kembali.', ''];
        }
        if ($sr === 'menunggu_review' || $sr === 'direvisi') {
            // [BARU] Ketua Tim boleh mengedit sendiri PO yang sedang direview (status review tidak berubah)
            if ($superadmin) { return [true, '', 'katim']; }
            if ($role === 'ketua_tim') {
                $div = isset($_SESSION['jenis_layanan_opti']) ? (string) $_SESSION['jenis_layanan_opti'] : '';
                if (!in_array($div, ['selulosa', 'lingkungan'], true) || $div === (string) $r['jenis_layanan_opti']) { return [true, '', 'katim']; }
                return [false, 'PO ini bukan dari divisi Anda.', ''];
            }
        }
        return [false, 'PO sedang direview Ketua Tim. PO baru bisa diedit setelah Ketua Tim meminta revisi.', ''];
    }

    /** True kalau PO sedang direvisi (review biasa atau PPK BLU). Dipakai bind(): status PO jangan balik ke draft. */
    public static function sedangDirevisi($db, $poId) {
        try {
            $rows = $db->exec("SELECT status_review, ppk_status FROM po_kegiatan WHERE id = ?", [1 => (int) $poId]);
        } catch (\Exception $e) {
            try {
                $rows = $db->exec("SELECT status_review, NULL AS ppk_status FROM po_kegiatan WHERE id = ?", [1 => (int) $poId]);
            } catch (\Exception $e2) {
                return false;
            }
        }
        if (empty($rows)) { return false; }
        return $rows[0]['status_review'] === 'perlu_revisi' || in_array((string) $rows[0]['ppk_status'], ['katim_kerja', 'ketupel_kerja'], true);
    }

    /**
     * Catat perubahan isi PO selama revisi PPK BLU. Panggil di PoKegiatanController::update() setelah save().
     * $sebelum / $sesudah = hasil siapkanDataPo() sebelum bind dan sesudah save.
     * Tidak melakukan apa-apa kalau PO tidak sedang dikerjakan untuk revisi PPK BLU.
     */
    public static function catatPerubahan($db, $poId, $userId, array $sebelum, array $sesudah) {
        try {
            $rows = $db->exec("SELECT ppk_status, ronde_ppk FROM po_kegiatan WHERE id = ?", [1 => (int) $poId]);
            if (empty($rows) || !in_array((string) $rows[0]['ppk_status'], ['katim_kerja', 'ketupel_kerja'], true)) { return; }
            $ronde = (int) $rows[0]['ronde_ppk'];
            $oleh  = $rows[0]['ppk_status'] === 'katim_kerja' ? 'Ketua Tim' : 'Ketua Pelaksana';

            $norm = function ($v) { return is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : trim((string) $v); };
            $beda = function (array $kunci) use ($sebelum, $sesudah, $norm) {
                foreach ($kunci as $k) {
                    $a = isset($sebelum[$k]) ? $norm($sebelum[$k]) : '';
                    $b = isset($sesudah[$k]) ? $norm($sesudah[$k]) : '';
                    if ($a !== $b) { return true; }
                }
                return false;
            };
            $rp = function ($n) { return 'Rp ' . number_format((float) $n, 0, ',', '.'); };

            $baris = [];   // [bagian, ringkasan]
            $label = ['dasar' => 'Dasar', 'tujuan' => 'Tujuan', 'lingkup' => 'Ruang Lingkup', 'alat' => 'Alat dan Bahan', 'metoda' => 'Metoda', 'alamat' => 'Alamat', 'tim' => 'Tim Pelaksana'];
            $peta  = ['dasar' => ['dasar'], 'tujuan' => ['tujuan'], 'lingkup' => ['ruang_lingkup'],
                      'alat' => ['alat_bahan', 'bahan_kimia', 'kebutuhan_tambahan'], 'metoda' => ['metoda'], 'alamat' => ['alamat'], 'tim' => ['tim_pelaksana']];
            foreach ($peta as $bagian => $kunci) {
                if ($beda($kunci)) { $baris[] = [$bagian, $label[$bagian] . ' diubah']; }
            }

            // Jadwal
            if ($beda(['jadwal_mulai', 'jadwal_selesai', 'jadwal'])) {
                $f = function ($d) { return (isset($d['jadwal_mulai']) && $d['jadwal_mulai'] ? $d['jadwal_mulai'] : '-') . ' s/d ' . (isset($d['jadwal_selesai']) && $d['jadwal_selesai'] ? $d['jadwal_selesai'] : '-'); };
                $baris[] = ['jadwal', $beda(['jadwal_mulai', 'jadwal_selesai']) ? 'Jadwal diubah: ' . $f($sebelum) . ' menjadi ' . $f($sesudah) : 'Jadwal (rincian kegiatan) diubah'];
            }

            // RAB: bandingkan angka hasil hitung per kategori
            if ($beda(['rab'])) {
                $ra = isset($sebelum['rab_hitung']) && is_array($sebelum['rab_hitung']) ? $sebelum['rab_hitung'] : [];
                $rb = isset($sesudah['rab_hitung']) && is_array($sesudah['rab_hitung']) ? $sesudah['rab_hitung'] : [];
                $n0 = count($baris);
                $ta = isset($ra['total_penerimaan']) ? (float) $ra['total_penerimaan'] : 0;
                $tb = isset($rb['total_penerimaan']) ? (float) $rb['total_penerimaan'] : 0;
                if (round($ta) !== round($tb)) { $baris[] = ['rab', 'Nilai kontrak (penerimaan) ' . $rp($ta) . ' menjadi ' . $rp($tb)]; }
                $ka = []; $kb = [];
                foreach ((isset($ra['kategori']) ? $ra['kategori'] : []) as $k) { $ka[(string) ($k['nama'] ?? '')] = (float) ($k['subtotal'] ?? 0); }
                foreach ((isset($rb['kategori']) ? $rb['kategori'] : []) as $k) { $kb[(string) ($k['nama'] ?? '')] = (float) ($k['subtotal'] ?? 0); }
                foreach ($kb as $nama => $sub) {
                    if (!isset($ka[$nama])) { $baris[] = ['rab', 'Kategori biaya ditambah: ' . $nama . ' ' . $rp($sub)]; }
                    elseif (round($ka[$nama]) !== round($sub)) { $baris[] = ['rab', 'Biaya ' . $nama . ' ' . $rp($ka[$nama]) . ' menjadi ' . $rp($sub)]; }
                }
                foreach ($ka as $nama => $sub) {
                    if (!isset($kb[$nama])) { $baris[] = ['rab', 'Kategori biaya dihapus: ' . $nama . ' ' . $rp($sub)]; }
                }
                $pa = isset($ra['total_pengeluaran']) ? (float) $ra['total_pengeluaran'] : 0;
                $pb = isset($rb['total_pengeluaran']) ? (float) $rb['total_pengeluaran'] : 0;
                if (round($pa) !== round($pb)) { $baris[] = ['rab', 'Total biaya ' . $rp($pa) . ' menjadi ' . $rp($pb)]; }
                if (count($baris) === $n0) { $baris[] = ['rab', 'RAB diubah (rincian item)']; }
            }

            if (empty($baris)) { return; }
            $baris = array_slice($baris, 0, 25);
            $bagianUnik = [];
            foreach ($baris as $b) {
                $db->exec(
                    "INSERT INTO po_ppk_perubahan (po_id, ronde_ppk, bagian, ringkasan, oleh, created_at) VALUES (?, ?, ?, ?, ?, NOW())",
                    [1 => (int) $poId, 2 => $ronde, 3 => $b[0], 4 => mb_substr($b[1], 0, 500, 'UTF-8'), 5 => (int) $userId]
                );
                $bagianUnik[$b[0]] = true;
            }
            $teks = 'Perubahan PO disimpan (' . $oleh . '): ' . implode(', ', array_map(function ($k) use ($label) { return $k === 'rab' ? 'RAB' : (isset($label[$k]) ? $label[$k] : ucfirst($k)); }, array_keys($bagianUnik))) . '.';
            \PoReviewController::catatPesanSistem($db, (int) $poId, (int) $userId, $oleh === 'Ketua Tim' ? 'katim' : 'pembuat', $teks);
        } catch (\Throwable $e) {
            // jejak perubahan bersifat pelengkap, jangan gagalkan penyimpanan PO
        }
    }

    /**
     * Angka badge menu.
     *   PPK BLU    : PO di meja PPK BLU (validasi pertama maupun ulang)
     *   Ketua Tim  : menunggu keputusan + sedang dikerjakan sendiri + menunggu review hasil revisi
     *   Ketua Pelaksana: revisi PPK BLU yang didisposisikan kepadanya
     * Pasang di Controller::render():
     *   $this->f3->set('jumlah_notif_revisi_ppk', \PoRevisiPpkController::hitungAksi($this->db, $role, $userId, $layanan));
     */
    public static function hitungAksi($db, $role, $userId, $divisi) {
        self::aktifkanTertahanKabalai($db);   // PO yang menunggu Kepala Balai saat saklar mati / akun nonaktif langsung Aktif
        try {
            if ($role === 'tim_kerja') {
                $r = $db->exec(
                    "SELECT COUNT(*) AS c FROM po_kegiatan p JOIN order_layanan o ON o.id = p.order_id
                      WHERE p.status IN ('terkirim', 'disetujui_mitra', 'disetujui') AND p.status_review = 'disetujui' AND p.ppk_status = 'ketupel_kerja' AND " . (self::adaKolom($db, 'pic_cadangan_id') ? 'COALESCE(p.pic_cadangan_id, o.ketua_pelaksana_id)' : 'o.ketua_pelaksana_id') . " = ?",
                    [1 => (int) $userId]
                );
            } elseif ($role === 'ketua_tim' || $role === 'superadmin') {
                $sql = "SELECT COUNT(*) AS c FROM po_kegiatan p JOIN order_layanan o ON o.id = p.order_id
                         WHERE p.status IN ('terkirim', 'disetujui_mitra', 'disetujui') AND p.status_review = 'disetujui' AND p.ppk_status IN ('minta', 'katim_kerja', 'katim_review')";
                $prm = [];
                $effDiv = $divisi;
                if ($role === 'ketua_tim' && in_array($effDiv, self::DIVISI_VALID, true)) { $sql .= " AND o.jenis_layanan_opti = ?"; $prm[1] = $effDiv; }
                $r = $db->exec($sql, $prm);
            } elseif (in_array($role, self::ROLE_PPK, true)) {
                $sql = "SELECT COUNT(*) AS c FROM po_kegiatan p
                         WHERE p.status IN ('terkirim', 'disetujui_mitra', 'disetujui') AND p.status_review = 'disetujui' AND p.ppk_status IS NULL AND (p.validasi_keuangan_at IS NULL OR p.ajuan_id IS NOT NULL)";
                $sql .= self::syaratSebelumPpk($db, 'p');
                $r = $db->exec($sql);
            } elseif ($role === 'kepala_balai') {
                // Kepala Balai: PO yang sudah diverifikasi PPK BLU dan menunggu verifikasinya
                $r = $db->exec(
                    "SELECT COUNT(*) AS c FROM po_kegiatan p
                      WHERE p.status IN ('terkirim', 'disetujui_mitra', 'disetujui') AND p.status_review = 'disetujui' AND p.ppk_status = 'kabalai' AND p.validasi_keuangan_at IS NULL"
                );
            } else {
                return 0;
            }
            return isset($r[0]['c']) ? (int) $r[0]['c'] : 0;
        } catch (\Exception $e) {
            return 0;
        }
    }

    /** id_user PPK BLU aktif (opti_user_map). Kosong = notifikasi dilewati. */
    public static function idPpk($db) {
        $hasil = [];
        try {
            $rows = $db->exec("SELECT id_user FROM opti_user_map WHERE role IN ('ppk_blu', 'ppk', 'pejabat') AND is_active = 1 AND status_tampil = 'show'");
            foreach ($rows as $r) { $hasil[] = (int) $r['id_user']; }
        } catch (\Exception $e) {
            // tanpa daftar PPK BLU, notifikasi dilewati
        }
        return $hasil;
    }

    /** id_user Ketua Tim aktif per divisi (sama dengan PoReviewController::idKatim). */
    public static function idKatim($db, $divisi) {
        return \PoReviewController::idKatim($db, $divisi);
    }

    /**
     * Kolom po_kegiatan yang WAJIB terisi sebelum PO sampai di meja PPK BLU: verifikasi Humas dan validasi Tim Mitra.
     * Hanya kolom yang ada di database yang dipakai (nama kolom Tim Mitra: tervalidasi_mitra_at, atau tervalidasi_keuangan_at pada skema lama).
     */
    public static function kolomSyarat($db) {
        $hasil = [];
        if (self::adaKolom($db, 'verifikasi_humas_at')) { $hasil[] = 'verifikasi_humas_at'; }
        if (self::adaKolom($db, 'tervalidasi_mitra_at')) { $hasil[] = 'tervalidasi_mitra_at'; }
        elseif (self::adaKolom($db, 'tervalidasi_keuangan_at')) { $hasil[] = 'tervalidasi_keuangan_at'; }
        return $hasil;
    }

    /**
     * Potongan SQL " AND ..." syarat PO sudah sampai ke PPK BLU: verifikasi Humas + validasi Tim Mitra.
     * PO Pengujian alurnya (Ketua Tim -> Tim Mitra -> PPK BLU) tidak lewat Humas, jadi syarat Humas tidak berlaku untuknya.
     */
    public static function syaratSebelumPpk($db, $alias = 'p') {
        $sql = '';
        $pg = self::adaKolom($db, 'layanan') ? " OR " . $alias . ".layanan IN ('pengujian', 'kalibrasi', 'sertifikasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi')" : '';   // Kalibrasi dan Sertifikasi: alur sama dengan Pengujian (tanpa Humas)
        foreach (self::kolomSyarat($db) as $k) {
            $sql .= ($k === 'verifikasi_humas_at')
                ? " AND (" . $alias . "." . $k . " IS NOT NULL" . $pg . ")"
                : " AND " . $alias . "." . $k . " IS NOT NULL";
        }
        return $sql;
    }

    /* ============================================================
     * HELPER: AKSES DAN STATUS
     * ============================================================ */

    /** 'katim' | 'pembuat' | null */
    protected function modeRevisi() {
        if ($this->isSuperadmin()) { return 'katim'; }
        $role = $this->getUserRole();
        if ($role === 'ketua_tim') { return 'katim'; }
        if ($role === 'tim_kerja') { return 'pembuat'; }
        return null;
    }

    protected function izinPpk() {
        return $this->isSuperadmin() || in_array($this->getUserRole(), self::ROLE_PPK, true);
    }

    protected function divisiKatim() {
        if ($this->isSuperadmin()) { return ''; }
        $d = (string) ($this->getDivisiKetuaTim() ?: '');
        return in_array($d, self::DIVISI_VALID, true) ? $d : '';
    }

    protected function ambilPo($poId) {
        $sql = "SELECT p.id, p.nomor_po, p.status, p.status_review, p.ppk_status, p.ronde_ppk,
                       p.verifikasi_humas_at, p.tervalidasi_mitra_at, p.validasi_keuangan_at, p.ajuan_id,
                       " . ($this->kolomAda('pic_cadangan_id') ? 'p.pic_cadangan_id' : 'NULL AS pic_cadangan_id') . ",
                       " . ($this->kolomAda('minta_dari') ? 'p.minta_dari' : 'NULL AS minta_dari') . ",
                       o.id AS order_id, o.status AS order_status, o.jenis_layanan_opti, o.ketua_pelaksana_id
                FROM po_kegiatan p
                JOIN order_layanan o ON o.id = p.order_id
                WHERE p.id = ? LIMIT 1";
        $rows = $this->db->exec($sql, [1 => (int) $poId]);
        return !empty($rows) ? $rows[0] : null;
    }

    /** Wajib login + sisi Ketua Tim / Ketua Pelaksana pada PO ini. Return [$po, $sisi] atau JSON error. */
    protected function aksesRevisi($poId) {
        $this->requireAuth();
        $po = $this->muatPo($poId);
        $mode = $this->modeRevisi();
        $sisi = null;
        if ($this->isSuperadmin()) {
            // Superadmin menggantikan siapa pun yang sedang mengerjakan: kalau PO ada di Ketua Pelaksana, bertindak sebagai Ketua Pelaksana; selain itu sebagai Ketua Tim
            $sisi = ($this->stateDari($po) === 'ketupel_kerja') ? 'pembuat' : 'katim';
        } elseif ($mode === 'katim') {
            $div = $this->divisiKatim();
            $sisi = ($div === '' || $div === $po['jenis_layanan_opti']) ? 'katim' : null;
        } elseif ($mode === 'pembuat') {
            $uid = (int) $this->getUserId();
            $sisi = ($uid > 0 && $uid === self::idPemegang($po)) ? 'pembuat' : null;   // PIC Cadangan memegang revisi menggantikan Ketua Pelaksana
        }
        if ($sisi === null) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses ke PO ini.'], 403); }
        return [$po, $sisi];
    }

    /** Wajib login + PPK BLU. Return $po atau JSON error. */
    protected function aksesPpk($poId) {
        $this->requireAuth();
        if (!$this->izinPpk()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses ke halaman ini.'], 403); }
        return $this->muatPo($poId);
    }

    /** Seperti aksesPpk(), tetapi hanya untuk endpoint BACA-SAJA: PO yang baru dikirim PIC (belum giliran PPK BLU) boleh dibuka. Aksi tetap lewat aksesPpk(). */
    protected function aksesPpkLihat($poId) {
        $this->requireAuth();
        if (!$this->izinPpk()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses ke halaman ini.'], 403); }
        return $this->muatPo($poId, true);
    }

    /**
     * Posisi PO yang SUDAH dikirim PIC tetapi belum giliran PPK BLU. Null bila PO sudah sampai ke PPK BLU (atau belum pernah dikirim).
     * key: katim | revisi_po | humas | mitra
     */
    protected static function infoAwal($status, $statusReview, $humasAt, $mitraAt) {
        if ($status !== 'terkirim') { return null; }
        $sr = strtolower(trim($statusReview));
        if ($sr === 'disetujui' && $humasAt !== '' && $mitraAt !== '') { return null; }
        if ($sr === 'perlu_revisi') { return ['key' => 'revisi_po', 'teks' => 'Revisi PO dikerjakan', 'oleh' => 'Ketua Pelaksana']; }
        if ($sr === 'direvisi')     { return ['key' => 'katim', 'teks' => 'Review hasil revisi PO', 'oleh' => 'Ketua Tim']; }
        if ($sr === 'disetujui')    { return $humasAt === '' ? ['key' => 'humas', 'teks' => 'Verifikasi Humas', 'oleh' => 'Humas'] : ['key' => 'mitra', 'teks' => 'Verifikasi Tim Mitra', 'oleh' => 'Tim Mitra']; }
        return ['key' => 'katim', 'teks' => 'Review Ketua Tim', 'oleh' => 'Ketua Tim'];
    }

    /** true bila PO (baris ambilPo) sudah dikirim PIC tetapi belum giliran PPK BLU. */
    protected static function poAwal(array $po) {
        return self::infoAwal((string) ($po['status'] ?? ''), (string) ($po['status_review'] ?? ''), (string) ($po['verifikasi_humas_at'] ?? ''), (string) ($po['tervalidasi_mitra_at'] ?? '')) !== null;
    }

    protected function muatPo($poId, $lihat = false) {
        try {
            $po = ($poId > 0) ? $this->ambilPo($poId) : null;
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal membaca data PO. Sudah menjalankan migration_po_revisi_ppk.sql? Detail: ' . $e->getMessage()], 500);
        }
        if (!$po) { $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); }
        if ($lihat && self::poAwal($po)) { return $po; }   // hanya dilihat: PO yang baru dikirim PIC boleh dibuka PPK BLU sebelum giliran verifikasinya
        if (!in_array($po['status'], ['disetujui_mitra', 'disetujui'], true)
            || $po['status_review'] !== 'disetujui'
            || empty($po['verifikasi_humas_at'])
            || empty($po['tervalidasi_mitra_at'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini belum melewati verifikasi Humas dan validasi Tim Mitra.'], 422);
        }
        return $po;
    }

    /** Siapa penerima kiriman pada state ini ('ppk' | 'katim' | 'pembuat'), null kalau tidak ada yang perlu "membaca". */
    protected static function penerimaDari($state) {
        $peta = ['ppk_cek' => 'ppk', 'kabalai_cek' => 'kabalai', 'ppk_minta' => 'katim', 'ketupel_kerja' => 'pembuat', 'katim_review' => 'katim'];
        return isset($peta[$state]) ? $peta[$state] : null;
    }

    /**
     * Catat "sudah dibaca" ketika penerima kiriman yang sedang berlaku membuka rincian PO (sekali per kiriman).
     * Penanda di-NULL-kan setiap PO berpindah tangan (gantiStatus / mintaRevisi). Superadmin tidak menandai.
     */
    protected function tandaiDibaca(array $po, $sisi) {
        try {
            $state = $this->stateDari($po);
            if (self::penerimaDari($state) !== $sisi) { return; }
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan SET ppk_dibaca_at = NOW()
                  WHERE id = ? AND ppk_dibaca_at IS NULL AND (validasi_keuangan_at IS NULL OR ajuan_id IS NOT NULL) AND ppk_status <=> ?",
                [1 => (int) $po['id'], 2 => ($po['ppk_status'] !== null && $po['ppk_status'] !== '') ? $po['ppk_status'] : null]
            );
            if ((int) $diubah > 0) {
                $peran = ['ppk' => 'PPK BLU', 'kabalai' => 'Kepala Balai', 'katim' => 'Ketua Tim', 'pembuat' => 'Ketua Pelaksana'][$sisi];
                $apa = ['ppk_cek' => ((int) $po['ronde_ppk'] > 0 ? 'revisi dari Ketua Tim' : 'PO untuk diverifikasi'), 'kabalai_cek' => 'PO untuk diverifikasi Kepala Balai',
                        'ppk_minta' => ($this->pemintaKabalai($po) ? 'permintaan revisi Kepala Balai' : 'permintaan revisi PPK BLU'),
                        'ketupel_kerja' => 'disposisi revisi dari Ketua Tim', 'katim_review' => 'hasil revisi dari Ketua Pelaksana'][$state];
                $this->pesan($po, (int) $this->getUserId(), $sisi === 'pembuat' ? 'pembuat' : 'katim', $peran, 'membaca ' . $apa . '.');
            }
        } catch (\Throwable $e) {
            // penanda baca bersifat pelengkap (mis. kolom ppk_dibaca_at belum dimigrasi)
        }
    }

    /** Status turunan satu PO: ppk_cek | kabalai_cek | ppk_minta | katim_kerja | ketupel_kerja | katim_review | selesai */
    protected function stateDari(array $r) {
        if (!empty($r['validasi_keuangan_at']) && empty($r['ajuan_id'])) { return 'selesai'; }   // PO yang sedang diajukan perbaikan tetap Aktif (validasi_keuangan_at tidak diubah), tapi alurnya jalan lagi
        switch ((string) $r['ppk_status']) {
            case 'minta':         return 'ppk_minta';
            case 'katim_kerja':   return 'katim_kerja';
            case 'ketupel_kerja': return 'ketupel_kerja';
            case 'katim_review':  return 'katim_review';
            case 'kabalai':       return 'kabalai_cek';
        }
        return 'ppk_cek';
    }

    protected function wajibSisi($sisi, $harus, $pesan) {
        if ($sisi !== $harus) { $this->keluarkanJson(['ok' => false, 'pesan' => $pesan], 403); }
    }

    protected function wajibState(array $po, array $boleh, $pesan) {
        if (!in_array($this->stateDari($po), $boleh, true)) { $this->keluarkanJson(['ok' => false, 'pesan' => $pesan], 422); }
    }

    protected function wajibCatatanSelesai(array $po) {
        $n = $this->hitungCatatan((int) $po['id'], 'ppk', (int) $po['ronde_ppk']);
        if ($n['terbuka'] > 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Masih ada ' . $n['terbuka'] . ' catatan yang belum ditandai diperbaiki.'], 422);
        }
    }

    /**
     * Ubah ppk_status dengan syarat status asal (optimistic lock). $ke null = kembali ke meja PPK BLU.
     * Menjawab 409 kalau status sudah berubah.
     */
    protected function gantiStatus(array $po, array $dari, $ke) {
        $in = "'" . implode("','", array_map(function ($s) { return preg_replace('/[^a-z_]/', '', $s); }, $dari)) . "'";
        try {
            if ($ke === null) {
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET ppk_status = NULL, ppk_status_at = NOW(), ppk_alasan = NULL, ppk_dibaca_at = NULL
                      WHERE id = ? AND status_review = 'disetujui' AND ppk_status IN (" . $in . ")",
                    [1 => (int) $po['id']]
                );
            } else {
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET ppk_status = ?, ppk_status_at = NOW(), ppk_dibaca_at = NULL
                      WHERE id = ? AND status_review = 'disetujui' AND ppk_status IN (" . $in . ")",
                    [1 => $ke, 2 => (int) $po['id']]
                );
            }
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengubah status PO.'], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
        }
        // PIC Cadangan hanya berlaku untuk satu putaran revisi: dilepas begitu PO keluar dari tahap itu (dikirim ke PPK BLU, dikerjakan Ketua Tim, atau menunggu keputusan)
        if ($ke !== 'ketupel_kerja' && $ke !== 'katim_review' && self::adaKolom($this->db, 'pic_cadangan_id')) {
            try { $this->db->exec("UPDATE po_kegiatan SET pic_cadangan_id = NULL, pic_cadangan_at = NULL WHERE id = ? AND pic_cadangan_id IS NOT NULL", [1 => (int) $po['id']]); }
            catch (\Exception $eCad) { error_log('[PIC Cadangan] gagal melepas: ' . $eCad->getMessage()); }
        }
    }

    /** Pilih teks menurut jenis siklus: PO yang sedang dalam ajuan perbaikan (ajuan_id terisi) memakai teks yang menyebut "ajuan perbaikan PO". */
    protected function teksSiklus(array $po, $biasa, $ajuan) {
        return !empty($po['ajuan_id']) ? $ajuan : $biasa;
    }

    /** Catat pesan sistem. Format: "<nama> (<peran>) <aksi>". Halaman memakai "(peran)" untuk menentukan pelaku di Alur. */
    protected function pesan(array $po, $uid, $sisi, $peran, $aksi) {
        $nama = $this->namaPengguna($uid, $peran);
        \PoReviewController::catatPesanSistem($this->db, (int) $po['id'], (int) $uid, $sisi, $nama . ' (' . $peran . ') ' . $aksi);
    }

    /**
     * Revisi permintaan Kepala Balai selesai dan kembali ke Kepala Balai: PPK BLU hanya diberi tahu bagian apa yang berubah (tanpa aksi).
     * Ringkasan diambil dari po_ppk_perubahan pada ronde berjalan. Pelengkap, tidak boleh menggagalkan aksi.
     */
    protected function kabariPpkRevisiKabalai(array $po) {
        try {
            $label = ['dasar' => 'Dasar', 'tujuan' => 'Tujuan', 'lingkup' => 'Ruang Lingkup', 'alat' => 'Alat dan Bahan', 'metoda' => 'Metoda', 'alamat' => 'Alamat', 'tim' => 'Tim Pelaksana', 'jadwal' => 'Jadwal', 'rab' => 'RAB'];
            $bagian = [];
            $r = $this->db->exec("SELECT DISTINCT g.bagian FROM po_ppk_perubahan g JOIN po_kegiatan p ON p.id = g.po_id WHERE g.po_id = ? AND g.ronde_ppk = p.ronde_ppk ORDER BY g.id ASC", [1 => (int) $po['id']]);
            foreach ((array) $r as $row) {
                $b = (string) $row['bagian'];
                $bagian[] = isset($label[$b]) ? $label[$b] : ucfirst($b);
            }
            $teks = 'PO ' . $po['nomor_po'] . ': revisi permintaan Kepala Balai sudah dikerjakan Ketua Tim dan dikirim kembali ke Kepala Balai. '
                  . (empty($bagian) ? 'Tidak ada perubahan isi yang tercatat. ' : 'Bagian yang berubah: ' . implode(', ', $bagian) . '. ')
                  . 'PPK BLU hanya mengetahui, tidak perlu tindakan.';
            $this->kabariKe(self::idPpk($this->db), 'Revisi PO dikirim ke Kepala Balai', $teks, '/po-ppk?buka=' . (int) $po['id']);
        } catch (\Throwable $e) {
            error_log('[po_kabalai] notifikasi PPK BLU gagal: ' . $e->getMessage());
        }
    }

    protected function kabariKe(array $userIds, $judul, $pesan, $urlRelatif, $orderId = 0, $poId = 0) {
        if ((int)$orderId <= 0 && preg_match('#/order/(\d+)#', (string)$urlRelatif, $mOrd)) {
            $orderId = (int)$mOrd[1];
        }
        // [BARU] lonceng di aplikasi (selalu) + Web Push di bawah kalau PushNotifikasi terpasang
        \PoReviewController::lonceng($this->db, $userIds, $judul, $pesan, $urlRelatif, (int)$orderId, (int)$poId);
        if (!class_exists('PushNotifikasi')) { return; }
        $base = (string) \Base::instance()->get('BASE');
        $sudah = [];
        foreach ($userIds as $id) {
            $id = (int) $id;
            if ($id <= 0 || isset($sudah[$id])) { continue; }
            $sudah[$id] = true;
            try {
                \PushNotifikasi::kirim($this->db, $id, $judul, $pesan, $base . \PoReviewController::linkTujuan($this->db, $id, $urlRelatif), 'po-review');
            } catch (\Throwable $e) {
                // notifikasi bersifat pelengkap
            }
        }
    }

    /* ============================================================
     * HELPER: DATA
     * ============================================================ */

    /**
     * Kolom asal ('ppk' | 'katim') dan putaran pada po_revisi_catatan. Dibuat otomatis sekali kalau belum ada.
     * Catatan lama otomatis berasal dari PPK BLU (asal = 'ppk', putaran 0).
     */
    protected function adaKolomAsal() {
        static $ok = null;
        if ($ok !== null) { return $ok; }
        $ada = function ($db, $kolom) {
            $r = $db->exec(
                "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'po_revisi_catatan' AND COLUMN_NAME = ?",
                [1 => $kolom]
            );
            return !empty($r) && (int) $r[0]['c'] > 0;
        };
        try {
            if (!$ada($this->db, 'asal')) {
                $this->db->exec("ALTER TABLE po_revisi_catatan ADD COLUMN `asal` VARCHAR(10) NOT NULL DEFAULT 'ppk'");
            }
            if (!$ada($this->db, 'putaran')) {
                $this->db->exec("ALTER TABLE po_revisi_catatan ADD COLUMN `putaran` INT NOT NULL DEFAULT 0");
            }
            $ok = $ada($this->db, 'asal') && $ada($this->db, 'putaran');
        } catch (\Exception $e) {
            error_log('[PO PPK] gagal menyiapkan kolom asal/putaran: ' . $e->getMessage());
            $ok = false;
        }
        return $ok;
    }

    protected function wajibKolomAsal() {
        if (!$this->adaKolomAsal()) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom asal catatan belum bisa dibuat di database. Jalankan: ALTER TABLE po_revisi_catatan ADD asal VARCHAR(10) NOT NULL DEFAULT \'ppk\', ADD putaran INT NOT NULL DEFAULT 0;'], 500);
        }
    }

    /** Potongan SQL "hanya catatan PPK BLU" (kosong kalau kolom asal belum ada). */
    protected function sqlAsalPpk($alias = '') {
        return $this->adaKolomAsal() ? " AND " . $alias . "asal <> 'katim'" : '';
    }

    /** Jumlah catatan per state untuk satu tahap (ronde opsional, asal opsional: 'ppk' | 'katim'). */
    protected function hitungCatatan($poId, $tahap, $ronde = null, $asal = null) {
        $sql = "SELECT SUM(state = 'draf') AS draf, SUM(state = 'terbuka') AS terbuka, SUM(state = 'selesai') AS selesai
                FROM po_revisi_catatan WHERE po_id = ? AND tahap = ?";
        $prm = [1 => (int) $poId, 2 => $tahap];
        if ($ronde !== null) { $sql .= " AND ronde = ?"; $prm[3] = (int) $ronde; }
        if ($asal === 'katim') { $sql .= " AND asal = 'katim'"; }
        elseif ($asal === 'ppk') { $sql .= $this->sqlAsalPpk(); }
        try {
            $r = $this->db->exec($sql, $prm);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal membaca catatan. Sudah menjalankan migration_po_revisi_ppk.sql?'], 500);
        }
        $r = !empty($r) ? $r[0] : [];
        return [
            'draf'    => isset($r['draf']) ? (int) $r['draf'] : 0,
            'terbuka' => isset($r['terbuka']) ? (int) $r['terbuka'] : 0,
            'selesai' => isset($r['selesai']) ? (int) $r['selesai'] : 0,
        ];
    }

    /**
     * Daftar PO sesuai mode. katim/pembuat: hanya PO yang sedang/pernah masuk revisi PPK BLU dan belum divalidasi.
     * ppk: semua PO yang sudah sampai di PPK BLU (Humas dan Tim Mitra selesai).
     */
    /** Ringkasan order untuk kolom Daftar PPK BLU (nomor permintaan, tanggal, durasi, biaya, status alur): sama dengan baris Daftar Order. */
    protected static function ringkasOrder(array $o) {
        return [
            'req'         => (string) ($o['nomor_permintaan'] ?? ''),
            'tgl'         => (string) ($o['tanggal_masuk'] ?? ''),
            'media'       => (string) ($o['media_permohonan'] ?? ''),
            'dur'         => !empty($o['durasi_ditentukan']) ? ['t' => (string) ($o['durasi_tampil'] ?? ''), 'c' => (string) ($o['durasi_badge_class'] ?? ''), 'k' => (string) ($o['durasi_tooltip'] ?? '')] : null,
            'biaya'       => (float) (!empty($o['estimasi_biaya']) ? $o['estimasi_biaya'] : ($o['biaya_po'] ?? 0)),
            'bayar'       => (float) ($o['total_terbayar'] ?? 0),
            'kesanggupan' => !empty($o['punya_kesanggupan']),
            'st_class'    => (string) ($o['stage_class'] ?? ''),
            'st_label'    => (string) ($o['stage_label'] ?? ''),
        ];
    }

    /**
     * Kolom Estimasi Biaya / Terbayar untuk PO yang tidak punya baris di order_layanan (Pengujian tanpa order, Sertifikasi): sama dengan Daftar PO.
     * Sertifikasi = nilai & pembayaran kontrak di database SISERTIFIKASI (cadangan: biaya di PO); Pengujian = biaya di PO. Tanpa ini kolom tampil Rp 0.
     */
    protected function ordTanpaOrder($poId, $orderId, $sert) {
        $o = ['req' => '', 'tgl' => '', 'media' => '', 'dur' => null, 'biaya' => 0.0, 'bayar' => 0.0, 'kesanggupan' => false, 'st_class' => '', 'st_label' => ''];
        $b = \PoBiayaTanpaOrder::hitung($this->db, (int) $poId);
        $o['biaya'] = $b['biaya'];
        $o['bayar'] = $b['bayar'];
        return $o;
    }

    /** Kolom Estimasi Biaya / Terbayar PO Kalibrasi = biaya struktural order Kalibrasi (struktural_biaya_kerjasama_total dan struktural_bayar_kerjasama, tb_arsip_kalibrasi). */
    protected function ordKalibrasi($orderId) {
        $o = ['req' => '', 'tgl' => '', 'media' => '', 'dur' => null, 'biaya' => 0.0, 'bayar' => 0.0, 'kesanggupan' => false, 'st_class' => '', 'st_label' => ''];
        if ($orderId <= 0 || !class_exists('PoKalibrasi')) { return $o; }
        try {
            $k = \PoKalibrasi::ambil($this->db, $orderId);
            if (!$k) {
                $sk = \PoKalibrasi::skema($this->db, \PoKalibrasi::TABEL_ORDER);
                if ($sk !== '') {
                    $rr = $this->db->exec('SELECT * FROM `' . str_replace('`', '', $sk) . '`.`' . \PoKalibrasi::TABEL_ORDER . '` WHERE id_arsip_kalibrasi = ? LIMIT 1', [1 => $orderId]);
                    if ($rr) { $k = \PoKalibrasi::petakan($rr[0], [], []); }
                }
            }
            if ($k && !empty($k['biaya'])) {
                $o['biaya'] = !empty($k['biaya']['total']) ? (float) $k['biaya']['total'] : 0.0;
                $o['bayar'] = !empty($k['biaya']['bayar_kerjasama']) ? (float) $k['biaya']['bayar_kerjasama'] : 0.0;
            }
        } catch (\Throwable $e) {
            error_log('[PO PPK] biaya struktural Kalibrasi: ' . $e->getMessage());
        }
        return $o;
    }

    /** Ekspresi SELECT untuk kolom order_layanan yang mungkin belum ada di database lama (NULL kalau belum ada). */
    protected function kolomOrderPpk($alias, $nama) {
        static $ada = null;
        if ($ada === null) {
            $ada = [];
            try {
                foreach ($this->db->exec('SHOW COLUMNS FROM order_layanan') as $c) { $ada[strtolower($c['Field'])] = true; }
            } catch (\Exception $e) {}
        }
        return isset($ada[strtolower($nama)]) ? $alias . '.' . $nama : 'NULL';
    }

    protected function daftarItems($mode, $uid, $poId) {
        self::siapkanKolomKabalai($this->db);   // kolom tahap Kepala Balai (dibuat sekali bila belum ada)
        $ex = function ($kolom) { return $this->kolomAda($kolom) ? 'p.' . $kolom : 'NULL'; };
        $mitraKol = $this->kolomAda('tervalidasi_mitra_at') ? 'tervalidasi_mitra_at' : ($this->kolomAda('tervalidasi_keuangan_at') ? 'tervalidasi_keuangan_at' : '');

        $asalAda = $this->adaKolomAsal();
        $fPpk = $asalAda ? " AND x.asal <> 'katim'" : '';
        $kt = "x.po_id = p.id AND x.tahap = 'ppk' AND x.asal = 'katim' AND x.ronde = p.ronde_ppk AND x.state <> 'draf'";
        $ktMax = "x.putaran = (SELECT MAX(y.putaran) FROM po_revisi_catatan y WHERE y.po_id = p.id AND y.tahap = 'ppk' AND y.asal = 'katim' AND y.ronde = p.ronde_ppk AND y.state <> 'draf')";
        $sql = "SELECT p.id, p.nomor_po, p.status AS po_status, p.status_review AS status_review_po, p.ppk_status, p.ronde_ppk, p.ppk_dibaca_at, p.ppk_minta_at, p.ppk_status_at, p.ppk_alasan, p.validasi_keuangan_at, p.ajuan_id,
                       " . $ex('ppk_validasi_at') . " AS ppk_validasi_at, " . $ex('ppk_validasi_by') . " AS ppk_validasi_by, " . $ex('kabalai_validasi_at') . " AS kabalai_validasi_at, " . $ex('kabalai_validasi_by') . " AS kabalai_validasi_by,
                       " . $ex('kabalai_alasan') . " AS kabalai_alasan, " . $ex('kabalai_alasan_at') . " AS kabalai_alasan_at, " . $ex('minta_dari') . " AS minta_dari,
                       p.created_at AS dibuat_at, COALESCE(p.dikirim_at, p.updated_at, p.created_at) AS dikirim_at, p.disetujui_at,
                       " . $ex('po_ttd_at') . " AS po_ttd_at, " . $ex('kontrak_dibuat_at') . " AS kontrak_dibuat_at, " . $ex('kontrak_nomor') . " AS kontrak_nomor,
                       " . $ex('po_ttd_nama') . " AS po_ttd_nama, " . $ex('po_ttd_oleh_nama') . " AS po_ttd_oleh_nama, " . $ex('kontrak_dibuat_oleh_nama') . " AS kontrak_dibuat_oleh_nama,
                       " . $ex('verifikasi_humas_at') . " AS humas_ver_at, " . $ex('layanan') . " AS layanan_po,
                       CASE WHEN " . $ex('humas_dibaca_at') . " IS NOT NULL AND (" . $ex('disposisi_humas_at') . " IS NULL OR " . $ex('humas_dibaca_at') . " >= " . $ex('disposisi_humas_at') . ") THEN " . $ex('humas_dibaca_at') . " ELSE NULL END AS humas_baca_at,
                       " . $ex('catatan_tim_mitra') . " AS catatan_tim_mitra, " . $ex('catatan_ppk') . " AS catatan_ppk, " . $ex('catatan_humas') . " AS catatan_humas,
                       " . ($mitraKol !== '' ? 'p.' . $mitraKol : 'NULL') . " AS mitra_valid_at,
                       COALESCE(NULLIF(p.judul_kegiatan, ''), o.judul_kegiatan) AS judul,
                       " . $ex('pic_cadangan_id') . " AS pic_cadangan_id,
                       o.id AS order_id, o.nomor_order, o.jenis_layanan_opti, o.ketua_pelaksana_id,
                       o.status AS order_status, " . $this->kolomOrderPpk('o', 'laporan_akhir_selesai_at') . " AS laporan_akhir_selesai_at,
                       " . $this->kolomProposal() . " AS tgl_proposal,
                       c.nmcustomer AS nama_perusahaan, c.pt_cv,
                       (SELECT COUNT(*) FROM po_revisi_catatan x
                         WHERE x.po_id = p.id AND x.tahap = 'ppk' AND x.ronde = p.ronde_ppk AND x.state <> 'draf'" . $fPpk . ") AS rn_total,
                       (SELECT COUNT(*) FROM po_revisi_catatan x
                         WHERE x.po_id = p.id AND x.tahap = 'ppk' AND x.ronde = p.ronde_ppk AND x.state = 'selesai'" . $fPpk . ") AS rn_selesai,
                       " . ($asalAda
                          ? "(SELECT COALESCE(MAX(x.putaran), 0) FROM po_revisi_catatan x WHERE " . $kt . ") AS putaran_katim,
                       (SELECT COUNT(*) FROM po_revisi_catatan x WHERE " . $kt . " AND " . $ktMax . ") AS kt_total,
                       (SELECT COUNT(*) FROM po_revisi_catatan x WHERE " . $kt . " AND " . $ktMax . " AND x.state = 'selesai') AS kt_selesai,"
                          : "0 AS putaran_katim, 0 AS kt_total, 0 AS kt_selesai,") . "
                       (SELECT COUNT(*) FROM po_ppk_perubahan g WHERE g.po_id = p.id AND g.ronde_ppk = p.ronde_ppk) AS jml_ubah,
                       (SELECT COUNT(*) FROM po_ppk_perubahan g WHERE g.po_id = p.id AND g.ronde_ppk = p.ronde_ppk AND (p.ppk_status_at IS NULL OR g.created_at >= p.ppk_status_at)) AS jml_ubah_baru,
                       (SELECT COUNT(*) FROM po_ppk_perubahan g WHERE g.po_id = p.id AND g.ronde_ppk = p.ronde_ppk AND g.bagian = 'rab') AS jml_ubah_rab,
                       (SELECT GROUP_CONCAT(g.ringkasan ORDER BY g.id SEPARATOR ' | ') FROM po_ppk_perubahan g WHERE g.po_id = p.id AND g.ronde_ppk = p.ronde_ppk AND g.bagian = 'rab') AS ket_rab
                FROM po_kegiatan p
                JOIN order_layanan o ON o.id = p.order_id
                JOIN tb_customer c ON c.id_customer = o.id_customer
                WHERE @@SYARAT@@";
        $params = [];
        $idx = 1;
        $wBase = "p.status IN ('terkirim', 'disetujui_mitra', 'disetujui') AND p.status_review = 'disetujui'";

        if ($mode === 'ppk') {
            $syaratSql = self::syaratSebelumPpk($this->db, 'p');
            $wBase .= $syaratSql;
            // Sedang Berjalan (awal): PO yang SUDAH dikirim PIC tetapi belum sampai ke PPK BLU (masih di Ketua Tim / revisi / Humas / Tim Mitra). Hanya untuk dilihat.
            $lolos = "p.status_review = 'disetujui'" . $syaratSql;
            $wBase = "(" . $wBase . ") OR (p.status = 'terkirim' AND NOT (" . $lolos . "))";
        }
        $sql = str_replace('@@SYARAT@@', "(" . $wBase . ")", $sql);
        if ($poId > 0) { $sql .= " AND p.id = ?"; $params[$idx++] = (int) $poId; }

        if ($mode === 'ppk') {
            // (syarat sudah ditangani di atas)
        } else {
            // PO yang sedang menunggu Kepala Balai ('kabalai') bukan urusan Ketua Tim / Ketua Pelaksana lagi, jadi tidak masuk daftar revisi
            $sql .= " AND COALESCE(p.ppk_status, '') <> 'kabalai' AND (p.ppk_status IS NOT NULL OR p.ajuan_id IS NOT NULL OR (p.ronde_ppk > 0 AND p.validasi_keuangan_at IS NULL))";
            if ($mode === 'katim') {
                $div = $this->divisiKatim();
                if ($div !== '') { $sql .= " AND o.jenis_layanan_opti = ?"; $params[$idx++] = $div; }
            } else {
                $sql .= " AND " . ($this->kolomAda('pic_cadangan_id') ? "COALESCE(p.pic_cadangan_id, o.ketua_pelaksana_id)" : "o.ketua_pelaksana_id") . " = ?"; $params[$idx++] = (int) $uid;
            }
        }
        $sqlDasar = $sql;   // dipakai jalur tambahan PO Pengujian di bawah (sebelum ORDER BY / LIMIT)
        $sql .= " ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR;

        $rows = $this->db->exec($sql, $params);
        // PO Kalibrasi tidak boleh ikut jalur PO OPTI ini: order_id-nya = id order Kalibrasi (bukan order_layanan), jadi bisa kebetulan cocok dengan order OPTI lain.
        // Kalibrasi diambil lewat jalur tersendiri di bawah.
        // PO Sertifikasi sama: order_id-nya = id order di database SISERTIFIKASI, bukan order_layanan.
        $rows = array_values(array_filter($rows, function ($x) { return !in_array(strtolower(trim((string) (isset($x['layanan_po']) ? $x['layanan_po'] : ''))), ['kalibrasi', 'sertifikasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true); }));

        // PO PENGUJIAN yang TIDAK terjangkau query di atas (JOIN ke order_layanan + tb_customer, sedangkan PO Pengujian dibuat dari surat masuk dan tidak selalu punya order).
        // Hanya baris yang memang terlewat yang diambil di sini (yang punya order tetap lewat query di atas, jadi tidak dobel). Query PO OPTI tidak diubah.
        if ($mode === 'ppk' && $this->kolomAda('layanan') && $this->kolomAda('id_arsip_surat')) {
            $cari = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,'];
            $nomorPc = "COALESCE((SELECT GROUP_CONCAT(pc.No_order ORDER BY pc.id_pc SEPARATOR ', ') FROM tb_penerimaan_contoh pc WHERE pc.id_arsip = p.id_arsip_surat), '')";   // No. order PO Pengujian = tb_penerimaan_contoh (sama dengan Daftar PO)
            $akhirPg = " AND p.layanan = 'pengujian' AND NOT EXISTS (SELECT 1 FROM order_layanan o2 JOIN tb_customer c2 ON c2.id_customer = o2.id_customer WHERE o2.id = p.order_id)"
                . " ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR;
            $rowsPg = null;
            foreach ([$nomorPc, "''"] as $ekspNomor) {   // percobaan kedua tanpa tb_penerimaan_contoh bila tabel itu tidak terbaca
                $ganti = ['LEFT JOIN order_layanan o ON o.id = p.order_id',
                          'LEFT JOIN tb_arsipsurat s ON s.id_arsip = p.id_arsip_surat LEFT JOIN tb_customer c ON c.id_customer = s.id_customer',
                          "COALESCE(o.id, 0) AS order_id, " . $ekspNomor . " AS nomor_order, 'pengujian' AS jenis_layanan_opti,"];
                $sqlPg = str_replace($cari, $ganti, $sqlDasar) . $akhirPg;
                try { $rowsPg = $this->db->exec($sqlPg, $params); break; }
                catch (\Throwable $e) { error_log('[PO PPK] PO Pengujian gagal dimuat: ' . $e->getMessage()); }
            }
            if (!empty($rowsPg)) {
                $rows = array_merge($rows, $rowsPg);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        // PO KALIBRASI (alur Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas): tidak punya order_layanan, jadi diambil dari po_kegiatan saja.
        // JOIN order diganti join kosong supaya id order Kalibrasi tidak mencocokkan order OPTI; nama perusahaan / nomor order dari kolom po_kegiatan sendiri.
        if ($mode === 'ppk' && $this->kolomAda('layanan')) {
            $cariK = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,', 'c.nmcustomer AS nama_perusahaan, c.pt_cv,'];
            $gantiK = ['LEFT JOIN order_layanan o ON 1 = 0', 'LEFT JOIN tb_customer c ON 1 = 0',
                       "0 AS order_id, p.order_id AS kal_order_id, " . ($this->kolomAda('order_nomor') ? "COALESCE(p.order_nomor, '')" : "''") . " AS nomor_order, 'kalibrasi' AS jenis_layanan_opti,",
                       ($this->kolomAda('nama_perusahaan') ? "COALESCE(NULLIF(TRIM(p.nama_perusahaan), ''), '-')" : "'-'") . " AS nama_perusahaan, NULL AS pt_cv,"];
            try {
                $rowsKal = $this->db->exec(str_replace($cariK, $gantiK, $sqlDasar) . " AND p.layanan = 'kalibrasi' ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR, $params);
            } catch (\Throwable $e) {
                $rowsKal = [];
                error_log('[PO PPK] PO Kalibrasi gagal dimuat: ' . $e->getMessage());
            }
            if (!empty($rowsKal)) {
                $rows = array_merge($rows, $rowsKal);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        // PO SERTIFIKASI (alur Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas): sama dengan Kalibrasi, diambil dari po_kegiatan saja (tanpa order_layanan).
        // Nomor order dibaca dari database SISERTIFIKASI; bila tidak terbaca, kosong. Baris di halaman ini hanya mengantar ke Daftar PO layanan Sertifikasi.
        if ($mode === 'ppk' && $this->kolomAda('layanan')) {
            $cariS = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,', 'c.nmcustomer AS nama_perusahaan, c.pt_cv,'];
            $nmDbSert = (string) \Base::instance()->get('db_sertifikasi_name');
            if (!preg_match('/^[A-Za-z0-9_]+$/', $nmDbSert)) { $nmDbSert = 'sisertifikasi2026'; }
            $rowsSert = null;
            foreach (["COALESCE((SELECT a.nomor_order FROM `" . $nmDbSert . "`.`tb_arsip_sertifikasi` a WHERE a.id_arsip_sertifikasi = p.order_id LIMIT 1), '')", "''"] as $ekspNomorS) {   // percobaan kedua tanpa database SISERTIFIKASI bila tidak terbaca
                $gantiS = ['LEFT JOIN order_layanan o ON 1 = 0', 'LEFT JOIN tb_customer c ON 1 = 0',
                           "0 AS order_id, " . $ekspNomorS . " AS nomor_order, 'sertifikasi' AS jenis_layanan_opti,",
                           ($this->kolomAda('nama_perusahaan') ? "COALESCE(NULLIF(TRIM(p.nama_perusahaan), ''), '-')" : "'-'") . " AS nama_perusahaan, NULL AS pt_cv,"];
                try {
                    $rowsSert = $this->db->exec(str_replace($cariS, $gantiS, $sqlDasar) . " AND p.layanan = 'sertifikasi' ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR, $params);
                    break;
                } catch (\Throwable $e) {
                    error_log('[PO PPK] PO Sertifikasi gagal dimuat: ' . $e->getMessage());
                }
            }
            if (!empty($rowsSert)) {
                $rows = array_merge($rows, $rowsSert);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        // PO PENDAMPINGAN TEKNIS (alur Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas): order-nya di database Pendampingan (bukan order_layanan), jadi diambil dari po_kegiatan saja.
        if ($mode === 'ppk' && $this->kolomAda('layanan')) {
            $cariP = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,', 'c.nmcustomer AS nama_perusahaan, c.pt_cv,'];
            $gantiP = ['LEFT JOIN order_layanan o ON 1 = 0', 'LEFT JOIN tb_customer c ON 1 = 0',
                       "0 AS order_id, " . ($this->kolomAda('order_nomor') ? "COALESCE(p.order_nomor, '')" : "''") . " AS nomor_order, 'pendampingan_teknis' AS jenis_layanan_opti,",
                       ($this->kolomAda('nama_perusahaan') ? "COALESCE(NULLIF(TRIM(p.nama_perusahaan), ''), '-')" : "'-'") . " AS nama_perusahaan, NULL AS pt_cv,"];
            try {
                $rowsPen = $this->db->exec(str_replace($cariP, $gantiP, $sqlDasar) . " AND p.layanan = 'pendampingan_teknis' ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR, $params);
            } catch (\Throwable $e) {
                $rowsPen = [];
                error_log('[PO PPK] PO Pendampingan Teknis gagal dimuat: ' . $e->getMessage());
            }
            if (!empty($rowsPen)) {
                $rows = array_merge($rows, $rowsPen);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        // PO UJI PROFISIENSI (alur Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas): order-nya di sil2020.tb_ujiprofisiensi (bukan order_layanan), jadi diambil dari po_kegiatan saja (sama dengan Pendampingan).
        if ($mode === 'ppk' && $this->kolomAda('layanan')) {
            $cariU = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,', 'c.nmcustomer AS nama_perusahaan, c.pt_cv,'];
            $gantiU = ['LEFT JOIN order_layanan o ON 1 = 0', 'LEFT JOIN tb_customer c ON 1 = 0',
                       "0 AS order_id, " . ($this->kolomAda('order_nomor') ? "COALESCE(p.order_nomor, '')" : "''") . " AS nomor_order, 'uji_profesiensi' AS jenis_layanan_opti,",
                       ($this->kolomAda('nama_perusahaan') ? "COALESCE(NULLIF(TRIM(p.nama_perusahaan), ''), '-')" : "'-'") . " AS nama_perusahaan, NULL AS pt_cv,"];
            try {
                $rowsUp = $this->db->exec(str_replace($cariU, $gantiU, $sqlDasar) . " AND p.layanan = 'uji_profesiensi' ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR, $params);
            } catch (\Throwable $e) {
                $rowsUp = [];
                error_log('[PO PPK] PO Uji Profisiensi gagal dimuat: ' . $e->getMessage());
            }
            if (!empty($rowsUp)) {
                $rows = array_merge($rows, $rowsUp);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        // PO INSPEKSI (alur Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas): order-nya di sil2020.tb_inspeksi_arsip (bukan order_layanan), jadi diambil dari po_kegiatan saja (sama dengan Uji Profisiensi).
        if ($mode === 'ppk' && $this->kolomAda('layanan')) {
            $cariI = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,', 'c.nmcustomer AS nama_perusahaan, c.pt_cv,'];
            $gantiI = ['LEFT JOIN order_layanan o ON 1 = 0', 'LEFT JOIN tb_customer c ON 1 = 0',
                       "0 AS order_id, " . ($this->kolomAda('order_nomor') ? "COALESCE(p.order_nomor, '')" : "''") . " AS nomor_order, 'inspeksi' AS jenis_layanan_opti,",
                       ($this->kolomAda('nama_perusahaan') ? "COALESCE(NULLIF(TRIM(p.nama_perusahaan), ''), '-')" : "'-'") . " AS nama_perusahaan, NULL AS pt_cv,"];
            try {
                $rowsIn = $this->db->exec(str_replace($cariI, $gantiI, $sqlDasar) . " AND p.layanan = 'inspeksi' ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR, $params);
            } catch (\Throwable $e) {
                $rowsIn = [];
                error_log('[PO PPK] PO Inspeksi gagal dimuat: ' . $e->getMessage());
            }
            if (!empty($rowsIn)) {
                $rows = array_merge($rows, $rowsIn);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        // PO KONSULTANSI (alur Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas): order_id-nya = id surat keluar penawaran (bukan order_layanan), jadi diambil dari po_kegiatan saja (sama dengan Inspeksi).
        if ($mode === 'ppk' && $this->kolomAda('layanan')) {
            $cariK = ['JOIN order_layanan o ON o.id = p.order_id', 'JOIN tb_customer c ON c.id_customer = o.id_customer', 'o.id AS order_id, o.nomor_order, o.jenis_layanan_opti,', 'c.nmcustomer AS nama_perusahaan, c.pt_cv,'];
            // nama mitra dari surat penawaran (sil2020.tb_surat_keluar + tb_customer, id surat = p.order_id), cadangan kolom PO
            $gantiK = ['LEFT JOIN order_layanan o ON 1 = 0', 'LEFT JOIN sil2020.tb_surat_keluar sk ON sk.id_surat_keluar = p.order_id LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer',
                       "0 AS order_id, " . ($this->kolomAda('order_nomor') ? "COALESCE(p.order_nomor, '')" : "''") . " AS nomor_order, 'konsultansi' AS jenis_layanan_opti,",
                       "COALESCE(NULLIF(TRIM(c.nmcustomer), '')" . ($this->kolomAda('nama_perusahaan') ? ", NULLIF(TRIM(p.nama_perusahaan), '')" : '') . ", '-') AS nama_perusahaan, c.pt_cv,"];
            try {
                $rowsKo = $this->db->exec(str_replace($cariK, $gantiK, $sqlDasar) . " AND p.layanan = 'konsultansi' ORDER BY COALESCE(p.ppk_status_at, p.disetujui_at, p.created_at) DESC LIMIT " . (int) self::LIMIT_DAFTAR, $params);
            } catch (\Throwable $e) {
                $rowsKo = [];
                error_log('[PO PPK] PO Konsultansi gagal dimuat: ' . $e->getMessage());
            }
            if (!empty($rowsKo)) {
                $rows = array_merge($rows, $rowsKo);
                usort($rows, function ($a, $b) {
                    $ka = (string) (!empty($a['ppk_status_at']) ? $a['ppk_status_at'] : (!empty($a['disetujui_at']) ? $a['disetujui_at'] : $a['dibuat_at']));
                    $kb = (string) (!empty($b['ppk_status_at']) ? $b['ppk_status_at'] : (!empty($b['disetujui_at']) ? $b['disetujui_at'] : $b['dibuat_at']));
                    return strcmp($kb, $ka);
                });
            }
        }

        $katim = $this->katimPerDivisi();
        $ids = array_values($katim);
        foreach ($rows as $r) { $ids[] = $r['ketua_pelaksana_id']; if (!empty($r['pic_cadangan_id'])) { $ids[] = $r['pic_cadangan_id']; } $ids[] = $r['ppk_validasi_by']; $ids[] = $r['kabalai_validasi_by']; }
        $peta = $this->petaNamaUser($ids);

        // Halaman PPK BLU: kolom daftar disamakan dengan Daftar Order, jadi datanya diambil dari model yang sama (OrderLayanan::allWithRelasi)
        $ordMap = [];
        if ($mode === 'ppk' && $rows) {
            try {
                $idOrd = array_values(array_filter(array_unique(array_map(function ($x) { return (int) $x['order_id']; }, $rows))));   // PO Pengujian tanpa order (id 0) tidak dicari
                $mdl = new \OrderLayanan($this->db);
                if (!empty($idOrd)) { foreach ($mdl->allWithRelasi('', '', '', '', 'semua', '', $idOrd) as $oo) { $ordMap[(int) $oo['id']] = $oo; } }
            } catch (\Throwable $e) { $ordMap = []; }
        }

        // [BARU] ajuan perbaikan PO setelah disetujui PPK BLU (banner di halaman PPK BLU dan Ketua Tim / Ketua Pelaksana)
        $infoAjuan = \PoAjuanPerbaikanController::infoAjuan($this->db, array_map(function ($x) { return (int) $x['ajuan_id']; }, $rows));
        if (!empty($infoAjuan)) {
            $namaAj = $this->petaNamaUser(array_map(function ($a) { return $a['oleh_id']; }, $infoAjuan));
            foreach ($infoAjuan as $kAj => $vAj) { $infoAjuan[$kAj]['oleh'] = isset($namaAj[$vAj['oleh_id']]) ? $namaAj[$vAj['oleh_id']] : $vAj['peran_teks']; }
        }

        $daftar = [];
        $ordListPp = [];   // PO Pendampingan Teknis: daftar order (nomor + tanggal) per PO untuk kolom No. & Tgl Order
        try {
            $idPpOrd = [];
            foreach ($rows as $r) { if (strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'pendampingan_teknis') { $idPpOrd[] = (int) $r['id']; } }
            if ($idPpOrd) { $ordListPp = \PoPendampingan::ordersPerPo($this->db, $idPpOrd); }
        } catch (\Throwable $e) { $ordListPp = []; }
        $ordListUp = [];   // PO Uji Profisiensi: daftar order (nomor, tanggal, mitra) per PO, tampilan sama dengan Pendampingan Teknis
        try {
            $idUpOrd = [];
            foreach ($rows as $r) { if (strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'uji_profesiensi') { $idUpOrd[] = (int) $r['id']; } }
            if ($idUpOrd) { $ordListUp = \PoUjiProfisiensi::ordersPerPo($this->db, $idUpOrd); }
        } catch (\Throwable $e) { $ordListUp = []; }
        $ordListIn = [];   // PO Inspeksi: daftar order (nomor, tanggal, mitra) per PO, tampilan sama dengan Uji Profisiensi
        try {
            $idInOrd = [];
            foreach ($rows as $r) { if (strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'inspeksi') { $idInOrd[] = (int) $r['id']; } }
            if ($idInOrd) { $ordListIn = \PoInspeksi::ordersPerPo($this->db, $idInOrd); }
        } catch (\Throwable $e) { $ordListIn = []; }
        $ordListPg = [];   // PO Pengujian dengan 2 order atau lebih: daftar order + biaya per PO (panel "N order")
        try {
            $idPgOrd = [];
            foreach ($rows as $r) { if (strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'pengujian') { $idPgOrd[] = (int) $r['id']; } }
            if ($idPgOrd) { $ordListPg = \PoPengujian::ordersPerPo($this->db, $idPgOrd); }
        } catch (\Throwable $e) { $ordListPg = []; }
        foreach ($rows as $r) {
            $idp = (int) $r['ketua_pelaksana_id'];
            $div = (string) $r['jenis_layanan_opti'];
            $idk = isset($katim[$div]) ? (int) $katim[$div] : 0;
            // PO awal = sudah dikirim PIC tetapi belum giliran PPK BLU; hanya dilihat
            $pengujianPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'pengujian';   // alur Pengujian tanpa Humas
            $kalibrasiPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'kalibrasi';   // alur Kalibrasi juga tanpa Humas
            $sertifikasiPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'sertifikasi';   // alur Sertifikasi juga tanpa Humas
            $ujiProfPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'uji_profesiensi';   // alur Uji Profisiensi juga tanpa Humas; memakai slide yang sama dengan Pendampingan (beda alamat rute: pg_slug)
            $inspeksiPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'inspeksi';   // alur Inspeksi juga tanpa Humas; memakai slide yang sama dengan Pendampingan (beda alamat rute: pg_slug)
            $konsultansiPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'konsultansi';   // alur Konsultansi juga tanpa Humas; memakai slide yang sama dengan Pendampingan (beda alamat rute: pg_slug)
            $pendampinganPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'pendampingan_teknis' || $ujiProfPo || $inspeksiPo || $konsultansiPo;   // alur Pendampingan Teknis juga tanpa Humas
            $awalInfo = ($mode === 'ppk') ? self::infoAwal((string) $r['po_status'], (string) $r['status_review_po'], ((string) ($r['humas_ver_at'] ?? '') !== '' || $pengujianPo || $kalibrasiPo || $sertifikasiPo || $pendampinganPo) ? ((string) ($r['humas_ver_at'] ?? '') !== '' ? (string) $r['humas_ver_at'] : '1') : '', (string) ($r['mitra_valid_at'] ?? '')) : null;
            $stt = $awalInfo ? 'awal' : $this->stateDari($r);
            // siklus perbaikan: 'katim' = sedang mengerjakan catatan perbaikan dari Ketua Tim, selain itu catatan PPK BLU
            $putK = (int) $r['putaran_katim'];
            $siklusKatim = $putK > 0 && in_array($stt, ['ketupel_kerja', 'katim_review'], true);
            $daftar[] = [
                'id'          => (int) $r['id'],
                'nomor'       => (string) $r['nomor_po'],
                'order_id'    => (int) $r['order_id'],
                'order'       => (string) $r['nomor_order'],
                'mitra'       => $this->formatMitra($r['nama_perusahaan'], $r['pt_cv']),
                'judul'       => (string) $r['judul'],
                'divisi'      => $div,
                'kalibrasi'   => $kalibrasiPo,   // PO Kalibrasi sama: dikerjakan di Daftar PO layanan Kalibrasi
                'uji_profisiensi' => $ujiProfPo,
                'inspeksi'    => $inspeksiPo,
                'konsultansi' => $konsultansiPo,
                'pg_slug'     => $ujiProfPo ? 'uji-profisiensi' : ($inspeksiPo ? 'inspeksi' : ($konsultansiPo ? 'konsultansi' : 'pendampingan')),
                'pendampingan' => $pendampinganPo, // PO Pendampingan Teknis: dikerjakan di slide khusus (sama dengan Kalibrasi), dokumennya dari halaman Lihat PO Pendampingan
                'sertifikasi' => $sertifikasiPo, // PO Sertifikasi: dikerjakan di panel Daftar PO layanan Sertifikasi; baris di sini hanya mengantar ke sana
                'pengujian'   => $pengujianPo,   // PO Pengujian dikerjakan di panel Daftar PO layanan Pengujian; baris di daftar gabungan ini hanya mengantar ke sana
                'pembuat'     => isset($peta[self::idPemegang($r)]) ? $peta[self::idPemegang($r)] : 'Ketua Pelaksana',   // pemegang revisi: PIC Cadangan bila ditunjuk
                'pic_sendiri' => ($mode === 'katim' && !$this->isSuperadmin() && (int) $uid > 0 && $idp === (int) $uid && in_array($div, ['selulosa', 'lingkungan'], true)) ? 1 : 0,   // Ketua Tim (Selulosa / Lingkungan) = PIC order: boleh menunjuk PIC Cadangan
                'cadangan_id' => !empty($r['pic_cadangan_id']) ? (int) $r['pic_cadangan_id'] : 0,
                'cadangan'    => (!empty($r['pic_cadangan_id']) && isset($peta[(int) $r['pic_cadangan_id']])) ? $peta[(int) $r['pic_cadangan_id']] : '',
                'katim'       => isset($peta[$idk]) ? $peta[$idk] : 'Ketua Tim',
                'state'       => $stt,
                'penerima'    => $awalInfo ? null : self::penerimaDari($this->stateDari($r)),
                'awal_key'    => $awalInfo ? $awalInfo['key'] : '',
                'awal_teks'   => $awalInfo ? $awalInfo['teks'] : '',
                'awal_oleh'   => $awalInfo ? $awalInfo['oleh'] : '',
                'dibaca_at'   => $r['ppk_dibaca_at'],
                'ronde'       => (int) $r['ronde_ppk'],
                'alasan'      => (string) $r['ppk_alasan'],
                'status_at'   => $r['ppk_status_at'],
                'minta_at'    => $r['ppk_minta_at'],
                'dibuat_at'   => $r['dibuat_at'],
                'dikirim_at'  => $r['dikirim_at'],
                'disetujui_at' => $r['disetujui_at'],
                'humas_ver_at' => $r['humas_ver_at'],
                'humas_baca_at' => $r['humas_baca_at'],
                'mitra_valid_at' => $r['mitra_valid_at'],
                // catatan biasa Tim Mitra saat validasi (bukan revisi); tampil di bawah dokumen PO. Baru terlihat setelah Tim Mitra memvalidasi
                'catatan_mitra' => (!empty($r['mitra_valid_at']) && isset($r['catatan_tim_mitra'])) ? trim((string) $r['catatan_tim_mitra']) : '',
                // catatan biasa Humas saat verifikasi; tampil di bawah dokumen PO (oranye)
                'catatan_humas' => (!empty($r['humas_ver_at']) && isset($r['catatan_humas'])) ? trim((string) $r['catatan_humas']) : '',
                // catatan PPK BLU (opsional, diisi di dock seperti catatan Tim Mitra, tersimpan otomatis); tampil di bawah dokumen PO (biru)
                'catatan_ppk' => isset($r['catatan_ppk']) ? trim((string) $r['catatan_ppk']) : '',
                'ppk_valid_at' => $r['validasi_keuangan_at'],
                // tahap Kepala Balai: kapan / siapa PPK BLU meneruskan, kapan / siapa Kepala Balai memverifikasi, alasan bila dikembalikan ke PPK BLU, dan siapa peminta revisi yang berjalan
                'ppk_oleh'        => (!empty($r['ppk_validasi_by']) && isset($peta[(int) $r['ppk_validasi_by']])) ? $peta[(int) $r['ppk_validasi_by']] : '',
                'ppk_oleh_at'     => $r['ppk_validasi_at'],
                'kabalai_valid_at' => $r['kabalai_validasi_at'],
                'kabalai_oleh'    => (!empty($r['kabalai_validasi_by']) && isset($peta[(int) $r['kabalai_validasi_by']])) ? $peta[(int) $r['kabalai_validasi_by']] : '',
                'kabalai_alasan'  => trim((string) ($r['kabalai_alasan'] ?? '')),
                'kabalai_alasan_at' => $r['kabalai_alasan_at'],
                'minta_dari'      => ((string) ($r['minta_dari'] ?? '') === 'kabalai') ? 'kabalai' : 'ppk',
                // PO Selesai = order sudah diselesaikan Ketua Tim (Laporan Akhir selesai) atau sudah ditutup lewat BAST (status order 'selesai')
                'order_selesai'    => trim((string) ($r['laporan_akhir_selesai_at'] ?? '')) !== '' || strtolower(trim((string) ($r['order_status'] ?? ''))) === 'selesai',
                'order_selesai_at' => trim((string) ($r['laporan_akhir_selesai_at'] ?? '')),
                // posisi akhir di kolom Status PO: PO belum / sudah di TTD, PKS telah dibuat
                'ttd_at'      => trim((string) ($r['po_ttd_at'] ?? '')),
                'kontrak_at'  => trim((string) ($r['kontrak_dibuat_at'] ?? '')),
                'kontrak_nomor' => (string) ($r['kontrak_nomor'] ?? ''),
                'kontrak_oleh' => (string) ($r['kontrak_dibuat_oleh_nama'] ?? ''),
                'ttd_nama'    => (string) ($r['po_ttd_nama'] ?? ''),
                'ttd_oleh'    => (string) ($r['po_ttd_oleh_nama'] ?? ''),
                'url_ttd'     => trim((string) ($r['po_ttd_at'] ?? '')) !== '' ? (\Base::instance()->get('BASE') . '/po-ppk/' . (int) $r['id'] . '/po-ttd') : '',
                'kontrak_url' => (trim((string) ($r['kontrak_dibuat_at'] ?? '')) !== '' && $this->isSuperadmin()) ? (\Base::instance()->get('BASE') . '/pks/' . (int) $r['id'] . '/unduh') : '',
                // ---- Map Kendali F.PJT-12-03/1 (kartu di tab Berkas; hanya tanggal, jam tidak dipakai) ----
                'disiapkan'   => $sertifikasiPo ? 'Tim Kerja Sertifikasi' : ($ujiProfPo ? 'Tim PO Uji Profisiensi' : ($inspeksiPo ? 'Tim PO Inspeksi' : ($konsultansiPo ? 'Tim PO Konsultansi' : ($pendampinganPo ? 'Tim PO Pendampingan Teknis' : ($div !== '' ? 'Tim Kerja OPTI ' . ucfirst(strtolower($div)) : 'Tim Kerja OPTI'))))),
                'map'         => [
                    'proposal' => self::tanggal((string) ($r['tgl_proposal'] ?? '')),
                    'humas'    => self::tanggal((string) ($r['humas_baca_at'] ?? '')),   // Humas hanya melihat: tanggal pertama kali membuka PO
                    'mitra'    => self::tanggal((string) ($r['mitra_valid_at'] ?? '')),
                    'keuangan' => self::tanggal((string) ($r['validasi_keuangan_at'] ?? '')),
                ],
                'rn_total'    => $siklusKatim ? (int) $r['kt_total'] : (int) $r['rn_total'],
                'rn_selesai'  => $siklusKatim ? (int) $r['kt_selesai'] : (int) $r['rn_selesai'],
                'putaran_katim' => $putK,
                'siklus'      => $siklusKatim ? 'katim' : 'ppk',
                'jml_ubah'    => (int) $r['jml_ubah'],
                // revisi permintaan Kepala Balai yang mengubah RAB: jadi keterangan di daftar PO PPK BLU (PPK BLU hanya mengetahui)
                'rab_ubah'    => (((string) ($r['minta_dari'] ?? '') === 'kabalai') ? (int) $r['jml_ubah_rab'] : 0),
                'rab_ket'     => (((string) ($r['minta_dari'] ?? '') === 'kabalai' && (int) $r['jml_ubah_rab'] > 0) ? mb_substr((string) $r['ket_rab'], 0, 400, 'UTF-8') : ''),
                'jml_ubah_baru' => (int) $r['jml_ubah_baru'],   // perubahan PO sejak PO terakhir dikirim/didisposisikan ke penerima
                'ord'         => ($kalibrasiPo && isset($r['kal_order_id'])) ? $this->ordKalibrasi((int) $r['kal_order_id']) : (isset($ordMap[(int) $r['order_id']]) ? self::ringkasOrder($ordMap[(int) $r['order_id']]) : (($pengujianPo || $sertifikasiPo || $pendampinganPo) ? $this->ordTanpaOrder((int) $r['id'], (int) $r['order_id'], $sertifikasiPo) : null)),
                'ajuan'       => (!empty($r['ajuan_id']) && isset($infoAjuan[(int) $r['ajuan_id']])) ? $infoAjuan[(int) $r['ajuan_id']] : null,
                'order_list'  => ($ordListPp[(int) $r['id']] ?? ($ordListUp[(int) $r['id']] ?? ($ordListIn[(int) $r['id']] ?? ($ordListPg[(int) $r['id']] ?? [])))),
                'up_rinci'    => isset($ordListUp[(int) $r['id']]) ? \PoUjiProfisiensi::rincianBiaya($ordListUp[(int) $r['id']]) : (isset($ordListIn[(int) $r['id']]) ? \PoInspeksi::rincianBiaya($ordListIn[(int) $r['id']]) : (isset($ordListPp[(int) $r['id']]) ? \PoPendampingan::rincianBiaya($ordListPp[(int) $r['id']]) : (isset($ordListPg[(int) $r['id']]) ? \PoPendampingan::rincianBiaya($ordListPg[(int) $r['id']]) : []))),
                'mitra_list'  => isset($ordListUp[(int) $r['id']]) ? \PoUjiProfisiensi::daftarMitra($ordListUp[(int) $r['id']], $this->formatMitra($r['nama_perusahaan'], $r['pt_cv'])) : (isset($ordListIn[(int) $r['id']]) ? \PoInspeksi::daftarMitra($ordListIn[(int) $r['id']], $this->formatMitra($r['nama_perusahaan'], $r['pt_cv'])) : []),
            ];
        }
        return $daftar;
    }

    /** Rincian satu PO: item daftar + catatan tahap PPK + perubahan putaran ini + riwayat sistem. Draf hanya untuk PPK BLU. */
    protected function paketDetail($poId, $sisi) {
        $mode = ($sisi === 'ppk') ? 'ppk' : $sisi;
        try {
            $items = $this->daftarItems($mode, (int) $this->getUserId(), (int) $poId);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal memuat PO.'], 500);
        }
        if (empty($items)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan atau tidak berada di tahap ini.'], 404);
        }

        $asalAda = $this->adaKolomAsal();
        if ($sisi === 'ppk') { $where = $asalAda ? " AND asal <> 'katim'" : ""; }
        elseif ($sisi === 'katim' && $asalAda) { $where = " AND (state <> 'draf' OR asal = 'katim')"; }
        else { $where = " AND state <> 'draf'"; }
        try {
            $rows = $this->db->exec(
                "SELECT id, bagian, teks, state, ronde, dibuat_oleh, created_at, " . ($asalAda ? "asal, putaran" : "'ppk' AS asal, 0 AS putaran") . " FROM po_revisi_catatan
                  WHERE po_id = ? AND tahap = 'ppk'" . $where . " ORDER BY id ASC",
                [1 => (int) $poId]
            );
            $chg = $this->db->exec(
                "SELECT g.bagian, g.ringkasan, g.oleh, g.created_at FROM po_ppk_perubahan g
                   JOIN po_kegiatan p ON p.id = g.po_id
                  WHERE g.po_id = ? AND g.ronde_ppk = p.ronde_ppk ORDER BY g.id ASC",
                [1 => (int) $poId]
            );
            $riw = $this->db->exec(
                "SELECT pesan, created_at FROM po_chat WHERE po_id = ? AND sistem = 1 ORDER BY id ASC",
                [1 => (int) $poId]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal memuat catatan. Sudah menjalankan migration_po_revisi_ppk.sql?'], 500);
        }

        $ids = [];
        foreach ($rows as $r) { $ids[] = $r['dibuat_oleh']; }
        foreach ($chg as $r) { $ids[] = $r['oleh']; }
        $peta = $this->petaNamaUser($ids);

        $catatan = [];
        foreach ($rows as $r) {
            $idu = (int) $r['dibuat_oleh'];
            $catatan[] = ['id' => (int) $r['id'], 'bagian' => (string) $r['bagian'], 'teks' => (string) $r['teks'], 'state' => (string) $r['state'],
                          'ronde' => (int) $r['ronde'], 'asal' => (string) $r['asal'], 'putaran' => (int) $r['putaran'],
                          'oleh' => isset($peta[$idu]) ? $peta[$idu] : ($r['asal'] === 'katim' ? 'Ketua Tim' : 'PPK BLU'), 'waktu' => (string) $r['created_at']];
        }
        $bal = $this->balasanDari(array_map(function ($c) { return $c['id']; }, $catatan));
        foreach ($catatan as $i => $c) { $catatan[$i]['balasan'] = isset($bal[$c['id']]) ? $bal[$c['id']] : []; }
        $perubahan = [];
        foreach ($chg as $r) {
            $idu = (int) $r['oleh'];
            $perubahan[] = ['bagian' => (string) $r['bagian'], 'ringkasan' => (string) $r['ringkasan'], 'oleh' => isset($peta[$idu]) ? $peta[$idu] : '-', 'waktu' => (string) $r['created_at']];
        }
        $riwayat = [];
        foreach ($riw as $r) { $riwayat[] = ['pesan' => (string) $r['pesan'], 'waktu' => (string) $r['created_at']]; }

        $opsiCad = (!empty($items[0]['pic_sendiri']) && $sisi === 'katim') ? $this->opsiCadangan((int) $this->getUserId(), (string) ($items[0]['divisi'] ?? '')) : [];
        return ['ok' => true, 'sisi' => $sisi, 'po' => $items[0], 'catatan' => $catatan, 'perubahan' => $perubahan, 'riwayat' => $riwayat, 'cadangan_opsi' => $opsiCad];
    }

    protected function katimPerDivisi() {
        $peta = ['selulosa' => 0, 'lingkungan' => 0];
        try {
            $rows = $this->db->exec("SELECT id_user, jenis_layanan AS jenis_layanan_opti FROM opti_user_map WHERE role = 'ketua_tim' AND is_active = 1 AND status_tampil = 'show' ORDER BY id ASC");
            foreach ($rows as $r) {
                $d = (string) $r['jenis_layanan_opti'];
                if (isset($peta[$d]) && $peta[$d] === 0) { $peta[$d] = (int) $r['id_user']; }
            }
        } catch (\Exception $e) {
            // nama Ketua Tim tampil generik
        }
        return $peta;
    }

    protected function namaPengguna($uid, $cadangan) {
        $peta = $this->petaNamaUser([$uid]);
        return isset($peta[(int) $uid]) ? $peta[(int) $uid] : $cadangan;
    }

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
        } catch (\Exception $e) {
            // nama tampil generik kalau database Sekretariat tidak terjangkau
        }
        return $peta;
    }

    protected function formatMitra($nama, $ptCv) {
        $bersih = trim((string) preg_replace('/^((PT|CV|UD)\.?\s+)+/i', '', (string) $nama));
        $badan  = trim((string) $ptCv);
        return ($badan !== '') ? $badan . ' ' . $bersih : $bersih;
    }

    protected function kolomAda($nama) {
        return self::adaKolom($this->db, $nama);
    }

    /** Apakah kolom ada di po_kegiatan (dicache per proses). */
    protected static function adaKolom($db, $nama) {
        if (!isset(self::$kolomCache[$nama])) {
            try {
                $r = $db->exec(
                    "SELECT COUNT(*) AS c FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'po_kegiatan' AND COLUMN_NAME = ?",
                    [1 => (string) $nama]
                );
                self::$kolomCache[$nama] = !empty($r) && (int) $r[0]['c'] > 0;
            } catch (\Exception $e) {
                self::$kolomCache[$nama] = false;
            }
        }
        return self::$kolomCache[$nama];
    }

    /** Bahan panel PPK BLU (mode baca-saja) yang ditanam di halaman: rincian + catatan, dokumen PO, dan berkas order. Null kalau dokumen PO gagal dibuat. */
    protected function bahanBukaPpk($id) {
        $po = $this->aksesPpkLihat($id);
        $detail = $this->paketDetail((int) $po['id'], 'ppk');
        $html = $this->htmlPratinjau((int) $po['id']);
        if ($html === null) { return null; }
        return ['id' => (int) $po['id'], 'detail' => $detail, 'preview' => $html, 'berkas' => $this->bangunBerkasPpk($po)];
    }

    /** Ringkasan pembayaran + berkas order untuk tab Berkas (bentuknya sama dengan GET /po-kegiatan/@id/berkas milik Ketua Tim). */
    protected function bangunBerkasPpk(array $po, $prefixBukti = '/po-ppk') {
        $base = (string) $this->f3->get('BASE');
        $orderId = (int) $po['order_id'];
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
                // lewat endpoint halaman ini (hak akses PPK BLU), BUKAN /pembayaran/bukti yang khusus Keuangan dan Superadmin
                'url'               => !empty($b['bukti_bayar']) ? ($base . $prefixBukti . '/' . (int) $po['id'] . '/berkas-bukti/' . (int) $b['id']) : null,
            ];
        }
        $kesanggupanAda = !empty($sp['surat_kesanggupan_bayar']);
        $skbUrl = $kesanggupanAda ? ($base . '/penawaran/surat-kesanggupan/' . $orderId) : null;
        return [
            'ok'    => true,
            'po'    => ['id' => (int) $po['id'], 'nomor' => (string) $po['nomor_po']],
            'order' => [
                'nomor' => (string) (isset($o['nomor_order']) ? $o['nomor_order'] : ''),
                'judul' => (string) (isset($o['judul_kegiatan']) ? $o['judul_kegiatan'] : ''),
            ],
            'nilai'          => $nilai,
            'total_terbayar' => $totalTerbayar,
            'lunas'          => $nilai > 0 && $totalTerbayar >= $nilai,
            'kesanggupan'    => ['ada' => $kesanggupanAda, 'url' => $skbUrl],
            'termin'         => $termin,
            'dokumen'        => $this->dokumenOrder($orderId, $skbUrl),
        ];
    }

    /** Nilai DATETIME -> 'Y-m-d', atau '' bila kosong/tidak valid (Map Kendali hanya memakai tanggal). */
    protected static function tanggal($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d', strtotime($v)) : '';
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

    protected function safeExec($sql, $params = []) {
        try { return $this->db->exec($sql, $params); } catch (\Exception $e) { return []; }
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

    protected function keluarkanJson($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
