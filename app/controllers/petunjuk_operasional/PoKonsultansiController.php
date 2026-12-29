<?php
namespace petunjuk_operasional;

/**
 * PoKonsultansiController -- Petunjuk Operasional (PO) jenis KONSULTANSI.
 *
 * Kerangka sama dengan PoInspeksiController (form, simpan draft, edit, lihat), tetapi TANPA order dan TANPA tabel / kolom baru:
 * Konsultansi dibuat langsung dari SATU surat penawaran di arsip surat keluar sekretariat (sil2020.tb_surat_keluar).
 *   - po_kegiatan.layanan = 'konsultansi', po_kegiatan.order_id = id_surat_keluar (unique key order_id + layanan bawaan
 *     membuat satu surat hanya bisa dipakai satu PO Konsultansi). Tampilan form = salinan form PO Lingkungan, isian disimpan
 *     di kolom po_kegiatan yang sama dengan PO Lingkungan (dibaca lewat PoKonsultansiBinder -> PoKegiatanController::bind).
 *   - Mode GABUNG (bawaan, lihat KonsultansiMode): daftar surat = surat_penawaran 'Y' dan dipilih_sis_opti 'Y'; hak akses = role OPTI Lingkungan.
 *   - Mode BERDIRI SENDIRI: daftar surat = pola layanan lain (dipilih_konsultansi 'N', belum dipilih layanan lain); surat diklaim lewat
 *     kolom dipilih_konsultansi dkk (SQL dijalankan manual oleh Superadmin, tidak otomatis); hak akses = role Konsultansi. Beralih mode = tombol Superadmin di halaman Buat Petunjuk Operasional.
 *
 * TAHAP 1: halaman buat / edit / lihat + simpan DRAFT. Tombol Kirim belum aktif (KIRIM_AKTIF) supaya Nomor PO tidak terpakai
 * sebelum alur review (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai) dan Daftar PO Konsultansi selesai (Tahap 2).
 *
 * Kompatibel PHP 7.2.
 */
class PoKonsultansiController extends \Controller {

    const LAYANAN = 'konsultansi';
    /** Tahap 2: Kirim aktif. PO terkirim masuk alur review (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai), mesin: PoAlurLayananController. */
    const KIRIM_AKTIF = true;
    /** Selama Konsultansi digabung: PIC PO OPTI Selulosa ikut boleh menyusun PO Konsultansi. Ubah ke false bila Selulosa ternyata tidak terlibat. */
    const SELULOSA_IKUT = true;

    /* ================================================================
     * HAK AKSES
     * ================================================================ */

    /** PIC PO / Tim Kerja OPTI Lingkungan (sesi bisa tercatat 'tim_kerja' atau 'pic_po' dengan layanan lingkungan, atau langsung 'pic_po_lingkungan'). Dipakai juga mesin alur dan berkas. */
    public static function penyusunLingkungan($r, $lay) {
        $r = (string) $r; $lay = strtolower(trim((string) $lay));
        if (in_array($r, array('pic_po_lingkungan', 'tim_kerja_lingkungan', 'tim_po_lingkungan'), true)) { return true; }
        if (self::SELULOSA_IKUT && in_array($r, array('pic_po_selulosa', 'tim_kerja_selulosa', 'tim_po_selulosa'), true)) { return true; }
        $layOk = array('lingkungan', 'semua', '');
        if (self::SELULOSA_IKUT) { $layOk[] = 'selulosa'; }
        return in_array($r, array('tim_kerja', 'pic_po'), true) && in_array($lay, $layOk, true);
    }

    /**
     * Penyusun PO Konsultansi (yang melihat tombol "Tambah PO Konsultansi" di Daftar PO) menurut mode:
     * digabung = PIC PO / Tim Kerja OPTI Lingkungan (dan PJT Lingkungan); berdiri sendiri = Tim Kerja / PIC PO Konsultansi, Lingkungan tidak lagi.
     * Ketua Tim tidak menyusun PO sehingga tidak termasuk.
     */
    public static function penyusunKonsultansi($r, $lay, $pjtLingkungan = false) {
        $r = (string) $r; $lay = strtolower(trim((string) $lay));
        if (\KonsultansiMode::berdiriSendiri()) {
            return in_array($r, array('tim_kerja_konsultansi', 'pic_po_konsultansi', 'tim_po_konsultansi'), true)
                || (in_array($r, array('tim_kerja', 'pic_po'), true) && $lay === 'konsultansi');
        }
        return (bool) $pjtLingkungan || self::penyusunLingkungan($r, $lay);
    }

    /** Role OPTI Lingkungan (dipakai selama Konsultansi digabung): PIC PO / Tim Kerja, PJT, dan Ketua Tim Lingkungan. */
    protected function roleLingkungan() {
        $r = $this->getUserRole(); $lay = strtolower(trim((string) $this->getUserLayanan()));
        if ($this->isPjtLingkungan()) { return true; }
        if (self::penyusunLingkungan($r, $lay)) { return true; }
        return $r === 'ketua_tim' && $lay === 'lingkungan';
    }

    /** Role Konsultansi (dipakai setelah berdiri sendiri). */
    protected function roleTimKonsultansi() {
        $r = $this->getUserRole(); $lay = strtolower(trim((string) $this->getUserLayanan()));
        return in_array($r, array('tim_kerja_konsultansi', 'pic_po_konsultansi', 'tim_po_konsultansi'), true)
            || (in_array($r, array('tim_kerja', 'pic_po'), true) && $lay === 'konsultansi');
    }

    protected function isKatimKonsultansi() {
        $r = $this->getUserRole(); $lay = strtolower(trim((string) $this->getUserLayanan()));
        if (\KonsultansiMode::berdiriSendiri()) {
            return in_array($r, array('ketua_tim_konsultansi', 'katim_konsultansi'), true) || ($r === 'ketua_tim' && $lay === 'konsultansi');
        }
        return $r === 'ketua_tim' && $lay === 'lingkungan';
    }

    protected function izinKonsultansi() {
        if ($this->isSuperadmin()) { return true; }
        if (\KonsultansiMode::berdiriSendiri()) { return $this->roleTimKonsultansi() || $this->isKatimKonsultansi(); }
        return $this->roleLingkungan();
    }

    protected function pesanAkses() {
        return \KonsultansiMode::berdiriSendiri()
            ? 'PO Konsultansi hanya bisa diakses Superadmin, Tim Kerja Konsultansi, dan Ketua Tim Konsultansi.'
            : 'PO Konsultansi hanya bisa diakses Superadmin dan Tim OPTI Lingkungan (Tim Kerja, PJT, Ketua Tim).';
    }

    /** Boleh MELIHAT PO Konsultansi: penyusun, pihak alur persetujuan, Humas dan Admin PKS. */
    protected function izinLihat() {
        if ($this->izinKonsultansi()) { return true; }
        $r = $this->getUserRole();
        return in_array($r, array_merge(array('humas', 'admin_kontrak', 'kepala_balai'), PoAlurLayananController::ROLE_MITRA, PoAlurLayananController::ROLE_PPK), true);
    }

    /** Boleh MEMBUAT PO Konsultansi (dipakai kartu Konsultansi di halaman pilih jenis PO). */
    public function izinBuat() {
        return $this->izinKonsultansi();
    }

    /**
     * Boleh MENGEDIT PO ini: draft atau revisi. Draft dan revisi hanya oleh PEMBUAT PO-nya (atau Superadmin), seperti layanan lain;
     * PO lama tanpa pembuat tercatat terbuka bagi semua Tim Konsultansi. Revisi permintaan PPK BLU yang dikerjakan Ketua Tim: Ketua Tim.
     */
    protected function izinEditPo(array $po) {
        if ($this->katimReview($po)) { return true; }
        $draft = in_array((string) ($po['status'] ?? ''), array('', 'draft'), true);
        $rev = PoAlurLayananController::sedangRevisi($po);
        if (!$draft && !$rev) { return false; }
        if ($this->isSuperadmin()) { return true; }
        if ($rev && PoAlurLayananController::katimMengerjakan($po)) { return $this->isKatimKonsultansi(); }
        if (!$this->izinKonsultansi()) { return false; }
        $pembuat = (int) ($po['created_by'] ?? 0);
        return $pembuat <= 0 || $pembuat === (int) $this->getUserId();
    }

    /** Ketua Tim (atau Superadmin) mengedit isi PO saat PO menunggu review: isi disimpan, status dan alur tidak berubah. */
    protected function katimReview(array $po) {
        return PoAlurLayananController::keadaan($po) === 'katim' && ($this->isSuperadmin() || $this->isKatimKonsultansi());
    }

    /** Dokumen PO tersimpan (HTML, urutan Jadwal/RAB sudah ditukar) untuk salinan pembanding sorotan perubahan Ketua Tim. */
    protected function htmlDokumenPo(array $po) {
        $f3 = \Base::instance();
        $sebelum = array($f3->get('order'), $f3->get('po'));
        try {
            $binder = new PoKonsultansiBinder();
            $m = new \PoKegiatan($this->db);
            $m->load(array('id = ? AND layanan = ?', (int) $po['id'], self::LAYANAN));
            if ($m->dry()) { return ''; }
            $order = $this->orderSemu($this->suratById((int) $po['order_id']));
            $f3->set('order', $order);
            $f3->set('po', $binder->dataPo($m, $order));
            return PoKonsultansiBinder::tukarRabJadwal(\Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html'));
        } catch (\Throwable $e) {
            error_log('[PO Konsultansi] gagal membuat salinan dokumen: ' . $e->getMessage());
            return '';
        } finally {
            $f3->set('order', $sebelum[0]);
            $f3->set('po', $sebelum[1]);
        }
    }

    /** Salinan dokumen sebelum Ketua Tim mengedit (sekali saja, saat simpan pertama). Memakai kolom katim_asli yang sudah ada di po_kegiatan (tanpa kolom baru). */
    protected function simpanAsliKatim(array $po) {
        try {
            if (trim((string) ($po['katim_asli'] ?? '')) !== '') { return; }
            PoAlurLayananController::siapkanSkema($this->db);
            $html = $this->htmlDokumenPo($po);
            if ($html === '') { return; }
            $this->db->exec("UPDATE po_kegiatan SET katim_asli = ?, katim_ubah_at = NOW() WHERE id = ? AND layanan = ? AND (katim_asli IS NULL OR katim_asli = '')",
                array(1 => json_encode(array('html' => $html), JSON_UNESCAPED_UNICODE), 2 => (int) $po['id'], 3 => self::LAYANAN));
        } catch (\Throwable $e) { error_log('[PO Konsultansi] gagal menyimpan salinan isi asli: ' . $e->getMessage()); }
    }

    /** HTML dokumen sebelum diedit Ketua Tim (pembanding sorotan kuning), untuk yang berhak melihatnya; null bila belum ada / PO sudah aktif. */
    protected function isiAsliKatim(array $po) {
        $raw = (string) ($po['katim_asli'] ?? '');
        if ($raw === '' || PoAlurLayananController::keadaan($po) === 'aktif') { return null; }
        if (!$this->izinKonsultansi()) { return null; }
        $d = json_decode($raw, true);
        return (is_array($d) && !empty($d['html'])) ? (string) $d['html'] : null;
    }

    protected function jsonAsliKatim($html) {
        return $html === null ? 'null' : json_encode($html, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    protected function drafMilikOrangLain(array $po) {
        if ($this->isSuperadmin()) { return false; }
        if (!in_array((string) ($po['status'] ?? ''), array('', 'draft'), true)) { return false; }
        $pembuat = (int) ($po['created_by'] ?? 0);
        return $pembuat > 0 && $pembuat !== (int) $this->getUserId();
    }

    protected function json($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    protected function jsonHive($data) {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    protected function cekAkses() {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) {
            $this->json(array('ok' => false, 'message' => $this->pesanAkses()), 403);
            return false;
        }
        return true;
    }

    /* ================================================================
     * SKEMA po_kegiatan (kolom isi_form / order_nomor sudah dipakai layanan lain; di sini hanya dipastikan ada)
     * ================================================================ */

    protected static $kolomKons = array(
        'isi_form'    => 'LONGTEXT NULL',
        'order_nomor' => 'VARCHAR(150) NULL',
    );
    protected static $kolomKonsSiap = false;

    protected function pastikanKolomPo() {
        if (self::$kolomKonsSiap) { return ''; }
        self::$kolomKonsSiap = true;
        try {
            $ada = array();
            foreach ($this->db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) { $ada[] = $c['Field']; }
            $kurang = array();
            foreach (self::$kolomKons as $nama => $def) {
                if (in_array($nama, $ada, true)) { continue; }
                try { $this->db->exec('ALTER TABLE po_kegiatan ADD COLUMN `' . $nama . '` ' . $def); }
                catch (\Throwable $e) { error_log('[PO Konsultansi] ' . $e->getMessage()); $kurang[] = 'ADD COLUMN `' . $nama . '` ' . $def; }
            }
            if ($kurang) { return 'Kolom po_kegiatan belum lengkap. Jalankan manual: ALTER TABLE po_kegiatan ' . implode(', ', $kurang) . ';'; }
        } catch (\Throwable $e) {
            error_log('[PO Konsultansi] ' . $e->getMessage());
            return 'Gagal memeriksa kolom po_kegiatan.';
        }
        return '';
    }

    protected function kendalaSkema() {
        \PoSchema::pastikan($this->db);
        \PoSchema::pastikanTanggalDikirim($this->db);
        $k = \PoSchema::kendalaSertifikasi();
        if ($k !== '') { return $k; }
        return $this->pastikanKolomPo();
    }

    /* ================================================================
     * SURAT PENAWARAN (arsip surat keluar sekretariat)
     * ================================================================ */

    protected static $kolomLainAda = null;

    /** Kolom penanda layanan lain yang benar-benar ada di tb_surat_keluar. */
    protected function kolomLainAda() {
        if (self::$kolomLainAda === null) {
            try { self::$kolomLainAda = array_values(array_intersect(\KonsultansiMode::$kolomLain, \KonsultansiMode::kolomSuratKeluar($this->db))); }
            catch (\Throwable $e) { self::$kolomLainAda = array(); }
        }
        return self::$kolomLainAda;
    }

    protected function kolomAlamatCustomer() {
        static $k = null;
        if ($k !== null) { return $k; }
        $k = '';
        try {
            $ada = array();
            foreach ($this->db->exec('SHOW COLUMNS FROM sil2020.tb_customer') as $c) { $ada[] = $c['Field']; }
            foreach (array('alamatcustomer_baru', 'alamatcustomer', 'alamat_customer', 'alamat') as $cand) { if (in_array($cand, $ada, true)) { $k = $cand; break; } }
        } catch (\Throwable $e) { $k = ''; }
        return $k;
    }

    protected function selectSurat() {
        $al = $this->kolomAlamatCustomer();
        return 'SELECT sk.*, c.nmcustomer, c.pt_cv' . ($al !== '' ? ', c.`' . $al . '` AS alamat_customer' : ", '' AS alamat_customer") . '
                FROM sil2020.tb_surat_keluar sk LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer';
    }

    protected function petakanSurat(array $r) {
        $base = \Base::instance()->get('BASE') ?: '';
        $nama = '';
        try { $nama = \Customer::formatNamaPerusahaan(isset($r['pt_cv']) ? $r['pt_cv'] : '', isset($r['nmcustomer']) ? $r['nmcustomer'] : ''); }
        catch (\Throwable $e) { $nama = trim((isset($r['nmcustomer']) ? $r['nmcustomer'] : '')); }
        if ($nama === '') { $nama = !empty($r['jabatan_surat']) ? (string) $r['jabatan_surat'] : ('Customer #' . (int) $r['id_customer']); }
        $tgl = (string) ($r['tanggal_surat'] ?? '');
        $tglOk = ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) ? date('Y-m-d', strtotime($tgl)) : '';
        return array(
            'id'          => (int) $r['id_surat_keluar'],
            'no_surat'    => (string) ($r['no_surat'] ?? ''),
            'tanggal'     => $tglOk,
            'tanggal_fmt' => $tglOk !== '' ? date('d M Y', strtotime($tglOk)) : '-',
            'perihal'     => (string) ($r['perihal_surat'] ?? ''),
            'keterangan'  => (string) ($r['keterangan'] ?? ''),
            'jabatan'     => (string) ($r['jabatan_surat'] ?? ''),
            'customer'    => $nama,
            'alamat'      => trim((string) ($r['alamat_customer'] ?? '')),
            'cocok'       => false,
            'berkas'      => basename((string) ($r['nama_berkas_surat_keluar'] ?? '')),
            'preview_url' => $base . '/arsip-surat-keluar/' . (int) $r['id_surat_keluar'] . '/preview',
        );
    }

    /** Satu surat (bentuk JSON) atau null. */
    protected function suratById($id) {
        if ((int) $id <= 0) { return null; }
        try {
            $r = $this->db->exec($this->selectSurat() . ' WHERE sk.id_surat_keluar = ? LIMIT 1', array(1 => (int) $id));
            return empty($r) ? null : $this->petakanSurat($r[0]);
        } catch (\Throwable $e) { error_log('[PO Konsultansi] suratById: ' . $e->getMessage()); return null; }
    }

    /** PO Konsultansi yang memakai surat ini (kecuali PO $kecuali), atau null. */
    protected function poPakaiSurat($idSurat, $kecuali = 0) {
        $r = $this->db->exec('SELECT id, nomor_po, status FROM po_kegiatan WHERE layanan = ? AND order_id = ? AND id <> ? LIMIT 1',
            array(1 => self::LAYANAN, 2 => (int) $idSurat, 3 => (int) $kecuali));
        return empty($r) ? null : $r[0];
    }

    /**
     * GET /petunjuk-operasional/konsultansi/surat-keluar[?q=kata][&po=ID]
     * Daftar surat penawaran yang boleh dipilih (aturan tergantung mode, lihat KonsultansiMode). Surat yang sudah dipakai PO Konsultansi lain disembunyikan.
     */
    public function daftarSurat($f3) {
        if (!$this->cekAkses()) { return; }
        $poId = (int) $f3->get('GET.po');
        $q = trim((string) $f3->get('GET.q'));
        $alone = \KonsultansiMode::berdiriSendiri();
        if ($alone) {
            $kd = \KonsultansiMode::pastikanKolom($this->db);
            if (!$kd['ok']) { return $this->json(array('ok' => false, 'message' => $kd['pesan'], 'sql' => $kd['sql']), 500); }
        }

        $sql = $this->selectSurat() . " WHERE sk.surat_penawaran = 'Y'";
        if ($alone) {
            $sql .= " AND COALESCE(sk.dipilih_konsultansi, 'N') = 'N'";
            foreach ($this->kolomLainAda() as $k) { $sql .= " AND COALESCE(sk.`{$k}`, 'N') <> 'Y'"; }
        } else {
            $sql .= " AND COALESCE(sk.dipilih_sis_opti, 'N') = 'Y'";
        }
        $sql .= ' AND sk.id_surat_keluar NOT IN (SELECT order_id FROM po_kegiatan WHERE layanan = ? AND order_id > 0 AND id <> ?)';
        $args = array(1 => self::LAYANAN, 2 => $poId); $i = 3;
        if ($q !== '') {
            $sql .= ' AND (sk.no_surat LIKE ? OR sk.perihal_surat LIKE ? OR c.nmcustomer LIKE ? OR sk.keterangan LIKE ?)';
            $like = '%' . $q . '%';
            for ($k = 0; $k < 4; $k++) { $args[$i++] = $like; }
        }
        $sql .= ' ORDER BY sk.tanggal_surat DESC, sk.id_surat_keluar DESC LIMIT 300';
        try { $rows = $this->db->exec($sql, $args); }
        catch (\Throwable $e) {
            error_log('[PO Konsultansi] daftarSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal membaca arsip surat keluar.'), 500);
        }
        $out = array();
        foreach ($rows as $r) { $out[] = $this->petakanSurat($r); }
        return $this->json(array('ok' => true, 'total' => count($out), 'data' => $out));
    }

    /** Pastikan surat boleh dipakai PO ini. Return [pesanError|null, surat]. */
    protected function periksaSurat($idSurat, $poId) {
        if ($idSurat <= 0) { return array('Pilih surat penawaran dari arsip dulu (tombol "Ambil dari arsip").', null); }
        try {
            $r = $this->db->exec('SELECT * FROM sil2020.tb_surat_keluar WHERE id_surat_keluar = ? LIMIT 1', array(1 => $idSurat));
        } catch (\Throwable $e) { error_log('[PO Konsultansi] periksaSurat: ' . $e->getMessage()); return array('Arsip surat keluar tidak bisa dibaca.', null); }
        if (empty($r)) { return array('Surat tidak ditemukan di arsip surat keluar.', null); }
        $sk = $r[0];
        if (($sk['surat_penawaran'] ?? 'N') !== 'Y') { return array('Surat yang dipilih bukan kategori Surat Penawaran.', null); }
        if (\KonsultansiMode::berdiriSendiri()) {
            $milikSendiri = (($sk['dipilih_konsultansi'] ?? 'N') === 'Y' && (int) ($sk['id_order_klaim_konsultansi'] ?? 0) === (int) $poId && $poId > 0);
            if (!$milikSendiri) {
                if (($sk['dipilih_konsultansi'] ?? 'N') === 'Y') { return array('Surat ini sudah diklaim PO Konsultansi lain. Muat ulang daftar.', null); }
                foreach ($this->kolomLainAda() as $k) { if (($sk[$k] ?? 'N') === 'Y') { return array('Surat ini sudah dipilih untuk layanan lain. Muat ulang daftar.', null); } }
            }
        } elseif (($sk['dipilih_sis_opti'] ?? 'N') !== 'Y') {
            return array('Surat ini tidak ada di daftar surat Konsultansi (belum diklaim OPTI). Muat ulang daftar.', null);
        }
        $pakai = $this->poPakaiSurat($idSurat, $poId);
        if ($pakai) { return array('Surat ini sudah dipakai PO Konsultansi lain' . (trim((string) $pakai['nomor_po']) !== '' ? ' (' . $pakai['nomor_po'] . ')' : '') . '. Pilih surat lain.', null); }
        return array(null, $sk);
    }

    /** Mode berdiri sendiri: tandai surat sebagai milik PO ini dan lepas surat lama PO itu. Dipanggil di dalam transaksi. */
    protected function klaimSuratPo($idSurat, $poId) {
        if (!\KonsultansiMode::berdiriSendiri()) { return; }
        $this->db->exec("UPDATE sil2020.tb_surat_keluar SET dipilih_konsultansi = 'N', tgl_klaim_konsultansi = NULL, id_user_klaim_konsultansi = NULL, id_order_klaim_konsultansi = NULL
                         WHERE id_order_klaim_konsultansi = ? AND id_surat_keluar <> ?", array(1 => (int) $poId, 2 => (int) $idSurat));
        $uid = (int) ($this->getUserId() ?? 0);
        $this->db->exec("UPDATE sil2020.tb_surat_keluar SET dipilih_konsultansi = 'Y', tgl_klaim_konsultansi = NOW(), id_user_klaim_konsultansi = ?, id_order_klaim_konsultansi = ?
                         WHERE id_surat_keluar = ?", array(1 => $uid > 0 ? $uid : null, 2 => (int) $poId, 3 => (int) $idSurat));
    }

    /* ================================================================
     * UTILITAS FORM
     * ================================================================ */

    protected function ambilPo($id) {
        $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? AND layanan = ? LIMIT 1', array(1 => (int) $id, 2 => self::LAYANAN));
        return empty($r) ? null : $r[0];
    }

    protected function urlEdit($poId) {
        return \Base::instance()->get('BASE') . '/petunjuk-operasional/konsultansi/' . (int) $poId . '/edit';
    }

    protected function statusDariAksi($f3) {
        return ((string) $f3->get('POST.aksi')) === 'kirim' ? 'terkirim' : 'draft';
    }

    protected function tglDikirimTeks($po) {
        if (trim((string) ($po['nomor_po'] ?? '')) === '') { return ''; }
        $t = (string) ($po['tanggal_dikirim'] ?? '');
        if ($t === '' || strpos($t, '0000') === 0 || !strtotime($t)) { $t = (string) ($po['tanggal_po'] ?? ''); }
        return ($t !== '' && strpos($t, '0000') !== 0 && strtotime($t)) ? date('d/m/Y', strtotime($t)) : '';
    }

    protected function tolakKirimTahap1($f3) {
        if (!self::KIRIM_AKTIF && ((string) $f3->get('POST.aksi')) === 'kirim') {
            $this->json(array('ok' => false, 'message' => 'Tombol Kirim PO Konsultansi belum diaktifkan (menunggu alur review Tahap 2). Simpan sebagai Draft dulu.'), 409);
            return true;
        }
        return false;
    }

    /* ================================================================
     * HALAMAN & SIMPAN (tampilan form = salinan form PO Lingkungan; isian dibaca dengan bind() yang sama)
     * ================================================================ */

    protected function bacaJsonFlag() {
        return JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    }

    protected function adaXhr() {
        return strtolower((string) (isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '')) === 'xmlhttprequest';
    }

    /** Daftar PO Konsultansi (tanpa BASE; dipakai reroute, untuk JSON ditambah BASE). */
    protected function pathDaftar($tab = 'berjalan') {
        return '/po-kegiatan?divisi=' . self::LAYANAN . '&tab=' . $tab;
    }

    /**
     * Permintaan AJAX (dialog Kirim) dibalas JSON; submit biasa (Simpan Draft) memakai flash + redirect, seperti form Lingkungan.
     * $extra: nomor, tujuan (path tanpa BASE), tertahan, revisi, status, peringatan.
     */
    protected function balasSimpan($f3, $ok, $pesan, $poId = 0, $status = 200, array $extra = array()) {
        $tujuan = isset($extra['tujuan']) ? (string) $extra['tujuan'] : '';
        $base = (string) $f3->get('BASE');
        if ($this->adaXhr()) {
            $out = array(
                'ok'       => (bool) $ok,
                'message'  => $pesan,
                'id'       => (int) $poId,
                'nomor'    => isset($extra['nomor']) ? (string) $extra['nomor'] : '',
                'redirect' => $tujuan !== '' ? $base . $tujuan : ($poId > 0 ? $this->urlEdit($poId) : ''),
            );
            foreach (array('tertahan', 'revisi', 'status') as $k) { if (isset($extra[$k])) { $out[$k] = $extra[$k]; } }
            return $this->json($out, $ok ? 200 : $status);
        }
        if ($ok) { if (!empty($extra['peringatan'])) { $this->setFlashWarning($pesan); } else { $this->setFlashSuccess($pesan); } }
        else { $this->setFlashError($pesan); }
        $f3->reroute($tujuan !== '' ? $tujuan : ($poId > 0 ? '/petunjuk-operasional/konsultansi/' . (int) $poId . '/edit' : '/petunjuk-operasional/konsultansi/create'));
    }

    /** "Order" semu untuk template form Lingkungan: PO Konsultansi tidak punya order, hanya surat penawaran. */
    protected function orderSemu($klaim) {
        return array(
            'id'                 => 0,
            'nomor_order'        => $klaim ? (string) $klaim['no_surat'] : '',
            'nama_mitra'         => $klaim ? (string) $klaim['customer'] : '',
            'pt_cv'              => '',
            'jenis_layanan_opti' => 'lingkungan',   // bagian & aturan form = Lingkungan (Konsultansi masih digabung dengan OPTI Lingkungan)
            'estimasi_biaya'     => 0,
            'id_surat_masuk'     => 0,
        );
    }

    protected function setVarForm($f3, $poData, $klaim) {
        $fl = $this->bacaJsonFlag();
        $master = array(); $jabatan = array();
        try {
            // Selama masih digabung: daftar pelaksana & jabatan = master OPTI Lingkungan (hanya dibaca). Tambahan yang dicatat dari form PO Konsultansi (layanan 'konsultansi') ikut ditampilkan.
            if (class_exists('MasterTimPelaksanaController') && !\KonsultansiMode::berdiriSendiri()) {
                $master  = \MasterTimPelaksanaController::ambilAktif($this->db, 'lingkungan');
                $jabatan = \MasterTimPelaksanaController::ambilJabatanAktif($this->db, 'lingkungan');
            }
            $master  = $this->gabungMasterSendiri($master);
            $jabatan = $this->gabungJabatanSendiri($jabatan);
        } catch (\Throwable $e) { error_log('[PO Konsultansi] gagal baca master tim pelaksana: ' . $e->getMessage()); }

        $tahun = (int) date('Y'); $daftarTahun = array();
        for ($i = 0; $i < 5; $i++) { $daftarTahun[] = $tahun - $i; }

        $f3->set('revisi_konteks', '');
        $f3->set('info_revisi', '');
        $f3->set('catatan_revisi_json', 'null');   // catatan revisi per bagian (PIC yang diminta revisi): pita + kotak catatan di form
        $f3->set('revisi_katim_kerja', false);
        $f3->set('revisi_konsul', false);
        $f3->set('revisi_ppk_katim', false);
        $f3->set('katim_konsul', false);       // Ketua Tim mengedit PO saat review (diisi di tampilkan())
        $f3->set('katim_asli_json', 'null');   // salinan dokumen sebelum diedit Ketua Tim (pembanding sorotan kuning)
        $f3->set('dari', '');
        $f3->set('daftar_tahun', $daftarTahun);
        $f3->set('info_pembayaran_json', '"-"');
        $f3->set('info_kesanggupan_json', 'null');
        $f3->set('ringkasan_bayar_json', 'null');
        $f3->set('surat_dasar', null);
        $f3->set('surat_dasar_json', 'null');
        $f3->set('jadwal_auto', null);
        $f3->set('jadwal_auto_json', 'null');
        $f3->set('order', $this->orderSemu($klaim));
        $f3->set('po', $poData);
        $f3->set('po_json', $poData ? json_encode($poData, $fl) : 'null');
        $f3->set('surat_masuk_terkait', null);
        $f3->set('proposal_terkait', null);
        $f3->set('judul_form_awal', $poData ? (string) ($poData['judul_kegiatan'] ?? '') : '');
        $f3->set('judul_asli_form', '');
        $f3->set('sumber_judul_form', '');
        $f3->set('ruang_lingkup_proposal', '');
        $f3->set('tujuan_default', '');
        $f3->set('alamat_default', $klaim ? (string) $klaim['alamat'] : '');
        $f3->set('daftar_pegawai', $this->db->exec('SELECT id_user, nama_user FROM tb_arsipuser ORDER BY nama_user ASC'));
        $f3->set('daftar_master_pelaksana_json', json_encode($master, $fl));
        $f3->set('daftar_jabatan_pelaksana_json', json_encode($jabatan, $fl));
        // Bahan dan Metoda digabung jadi satu bagian (nomor 4), jadi bagian sesudahnya maju satu angka
        $f3->set('nomor_alat_bahan', 4);
        $f3->set('nomor_metoda', null);
        $f3->set('nomor_tim', 5);
        $f3->set('nomor_rab', 6);
        $f3->set('nomor_jadwal', 7);
        $f3->set('bm_default', '<p><i>Alat dan Bahan</i></p><ol><li>....</li></ol><p><i>Metoda</i></p><ol><li>....</li></ol>');
        $f3->set('klaim_json', $this->jsonHive($klaim));
        $f3->set('mode_konsultansi', \KonsultansiMode::saatIni());
    }

    /** GET /petunjuk-operasional/konsultansi/create */
    public function create($f3) {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) {
            $this->setFlashError($this->pesanAkses());
            $f3->reroute('/dashboard');
            return;
        }
        $this->kendalaSkema();
        $this->setVarForm($f3, null, null);
        $this->render('petunjuk_operasional/po_konsultansi/create.html', 'Buat Petunjuk Operasional', 'po_konsultansi');
    }

    /** POST /petunjuk-operasional/konsultansi/simpan -- draft, atau langsung Kirim (aksi=kirim: Nomor PO terbit, masuk review Ketua Tim). */
    public function simpan($f3) {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) { return $this->balasSimpan($f3, false, $this->pesanAkses(), 0, 403); }
        if ($this->tolakKirimTahap1($f3)) { return; }
        $kendala = $this->kendalaSkema();
        if ($kendala !== '') { return $this->balasSimpan($f3, false, $kendala, 0, 500); }

        $idSurat = (int) $f3->get('POST.id_surat_keluar');
        list($errS, $sk) = $this->periksaSurat($idSurat, 0);
        if ($errS !== null) { return $this->balasSimpan($f3, false, $errS, 0, 422); }

        $kirim = ((string) $f3->get('POST.aksi')) === 'kirim';
        $poId = 0; $nomor = '';
        $binder = new PoKonsultansiBinder();
        try {
            $po = new \PoKegiatan($this->db);
            $this->db->begin();
            try {
                $po->layanan    = self::LAYANAN;
                $po->created_by = (int) $this->getUserId();
                $binder->pakai($po, $f3, false);   // aksi=kirim: Nomor PO diterbitkan di sini (dilepas lagi lewat lepas() kalau penyimpanan gagal)
                $po->order_id   = $idSurat;
                if ($po->exists('order_nomor')) { $po->order_nomor = substr((string) ($sk['no_surat'] ?? ''), 0, 150); }
                $po->status     = $this->statusDariAksi($f3);
                if ($kirim && $po->exists('tanggal_dikirim')) { $po->tanggal_dikirim = \PoSchema::sekarangWib(); }
                $po->created_at = date('Y-m-d H:i:s');
                if ($po->exists('updated_at')) { $po->updated_at = $po->created_at; }
                $po->save();
                $poId = (int) $po->id;
                if ($poId <= 0) { throw new \Exception('PO gagal dibuat.'); }
                $nomor = (string) $po->nomor_po;
                $this->klaimSuratPo($idSurat, $poId);
                $this->db->commit();
            } catch (\Throwable $e) {
                try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                throw $e;
            }
        } catch (\Throwable $e) {
            $binder->lepas();
            error_log('[PO Konsultansi] gagal menyimpan PO: ' . $e->getMessage());
            $dup = stripos($e->getMessage(), 'duplicate') !== false;
            return $this->balasSimpan($f3, false, $dup ? 'Surat ini sudah dipakai PO Konsultansi lain. Pilih surat lain.' : 'Gagal menyimpan PO: ' . $e->getMessage(), 0, $dup ? 409 : 500);
        }
        if ($kirim) {
            PoAlurLayananController::masukReview($this->db, self::LAYANAN, $poId, false, $nomor);   // masuk antrean review Ketua Tim
            return $this->balasSimpan($f3, true, 'PO berhasil dibuat dan dikirim.', $poId, 200, array('nomor' => $nomor, 'status' => 'terkirim', 'tujuan' => $this->pathDaftar('berjalan')));
        }
        return $this->balasSimpan($f3, true, 'PO berhasil disimpan sebagai draft.', $poId, 200, array('tujuan' => $this->pathDaftar('draft')));
    }

    /**
     * POST /petunjuk-operasional/konsultansi/@id/update
     * Draft: disimpan, atau dikirim (Nomor PO terbit sekali, tidak berubah lagi). Revisi (diminta Ketua Tim / PPK BLU / Kepala Balai):
     * isi boleh diubah, status PO tidak berubah; dikirim ulang hanya kalau semua catatan sudah ditandai diperbaiki.
     */
    public function update($f3, $params) {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) { return $this->balasSimpan($f3, false, $this->pesanAkses(), 0, 403); }
        if ($this->tolakKirimTahap1($f3)) { return; }
        $kendala = $this->kendalaSkema();
        if ($kendala !== '') { return $this->balasSimpan($f3, false, $kendala, 0, 500); }

        $id = (int) $params['id'];
        try { $po = $this->ambilPo($id); } catch (\Throwable $e) { $po = null; }
        if (!$po) { return $this->balasSimpan($f3, false, 'PO Konsultansi tidak ditemukan.', 0, 404); }
        if ($this->drafMilikOrangLain($po)) { return $this->balasSimpan($f3, false, 'Draft PO ini milik pembuatnya dan hanya bisa diubah olehnya.', $id, 403); }
        $statusLama = (string) ($po['status'] ?? 'draft'); if ($statusLama === '') { $statusLama = 'draft'; }
        $revisi = PoAlurLayananController::sedangRevisi($po);
        $katimReview = $this->katimReview($po);   // Ketua Tim mengedit saat review: status dan alur tidak berubah
        if ($statusLama !== 'draft' && !$revisi && !$katimReview) {
            return $this->balasSimpan($f3, false, $statusLama === 'terkirim'
                ? 'PO ini sudah terkirim dan tidak bisa diedit lagi. Perubahan hanya bisa lewat permintaan revisi.'
                : 'PO ini sudah berstatus "' . $statusLama . '" dan tidak bisa diubah lagi.', $id, 409);
        }
        if (!$this->izinEditPo($po)) { return $this->balasSimpan($f3, false, 'Anda tidak berhak mengedit PO ini pada tahap saat ini.', $id, 403); }

        $kirim = ((string) $f3->get('POST.aksi')) === 'kirim';
        $kirimRevisi = $revisi && $kirim;
        $catatanTertahan = 0;
        $mintaDariPo = (string) ($po['minta_dari'] ?? '');
        if ($kirimRevisi && $mintaDariPo !== 'kabalai') {
            $catatanTertahan = $mintaDariPo === 'ppk'
                ? PoAlurLayananController::catatanBelumSelesai($this->db, (int) $po['id'], (int) ($po['ronde_ppk'] ?? 0), 'ppk')
                : PoAlurLayananController::catatanBelumSelesai($this->db, (int) $po['id'], (int) ($po['ronde_revisi'] ?? 0));
            if ($catatanTertahan > 0) { $kirimRevisi = false; }
        }

        $idSurat = (int) $f3->get('POST.id_surat_keluar');
        if ($idSurat <= 0) { $idSurat = (int) $po['order_id']; }
        $suratBerubah = $idSurat !== (int) $po['order_id'];
        $sk = null;
        if ($suratBerubah) {
            list($errS, $sk) = $this->periksaSurat($idSurat, $id);
            if ($errS !== null) { return $this->balasSimpan($f3, false, $errS, $id, 422); }
        }

        if ($katimReview) { $this->simpanAsliKatim($po); }   // salinan dokumen sebelum diedit: dasar sorotan kuning
        $binder = new PoKonsultansiBinder();
        $nomorLama = trim((string) ($po['nomor_po'] ?? ''));
        $nomorBaru = false; $nomor = $nomorLama;
        try {
            $m = new \PoKegiatan($this->db);
            $m->load(array('id = ? AND layanan = ?', $id, self::LAYANAN));
            if ($m->dry()) { throw new \Exception('PO Konsultansi tidak ditemukan.'); }
            $this->db->begin();
            try {
                $binder->pakai($m, $f3, false);
                if ($revisi || $katimReview) { $m->status = $statusLama; }   // revisi / Ketua Tim saat review: status PO tidak berubah
                else { $m->status = $this->statusDariAksi($f3); }
                if (!$revisi && !$katimReview && $kirim && $nomorLama === '') {
                    $nomorBaru = true; $nomor = (string) $m->nomor_po;
                    if ($m->exists('tanggal_dikirim')) { $m->tanggal_dikirim = \PoSchema::sekarangWib(); }
                }
                if ($suratBerubah) {
                    $m->order_id = $idSurat;
                    if ($m->exists('order_nomor')) { $m->order_nomor = substr((string) ($sk['no_surat'] ?? ''), 0, 150); }
                }
                if ($m->exists('updated_at')) { $m->updated_at = date('Y-m-d H:i:s'); }
                $m->save();
                if ($suratBerubah) { $this->klaimSuratPo($idSurat, $id); }
                $this->db->commit();
            } catch (\Throwable $e) {
                try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                throw $e;
            }
        } catch (\Throwable $e) {
            $binder->lepas();
            error_log('[PO Konsultansi] gagal memperbarui PO: ' . $e->getMessage());
            return $this->balasSimpan($f3, false, 'Gagal memperbarui PO: ' . $e->getMessage(), $id, 500);
        }

        if ($katimReview) {
            $jmlUbah = (int) $f3->get('POST.jml_ubah');
            if ((string) $f3->get('POST.setujui_setelah') === '1' && $jmlUbah > 0 && (int) ($po['created_by'] ?? 0) > 0) {   // Kirim ke Mitra: pembuat PO (PIC) dikabari ada bagian yang diperbaiki Ketua Tim
                try {
                    PoAlurLayananController::kabari($this->db, array((int) $po['created_by']), $id, 'Ketua Tim memperbaiki isi PO',
                        'PO ' . $nomor . ': Ketua Tim memperbaiki ' . $jmlUbah . ' bagian isi PO. Kalimat yang diubah ditandai kuning di dokumen.', self::LAYANAN);
                } catch (\Throwable $e) { error_log('[PO Konsultansi] gagal mengabari PIC: ' . $e->getMessage()); }
            }
            return $this->balasSimpan($f3, true, 'Perubahan PO berhasil disimpan.', $id, 200, array('nomor' => $nomor, 'status' => $statusLama, 'tujuan' => '/petunjuk-operasional/konsultansi/' . $id . '/edit'));
        }
        if ($revisi) {
            if ($kirimRevisi) {
                if (PoAlurLayananController::katimMengerjakan($po)) { PoAlurLayananController::kirimKatimKePpk($this->db, $po, (int) $this->getUserId()); }   // Ketua Tim mengerjakan sendiri: langsung kembali ke PPK BLU
                else { PoAlurLayananController::masukReview($this->db, self::LAYANAN, $id, true, $nomor); }
            }
            $pesan = $catatanTertahan > 0
                ? 'Perubahan tersimpan, tetapi revisi belum dikirim: masih ' . $catatanTertahan . ' catatan yang belum ditandai sudah diperbaiki (tandai di tab Alur pada Daftar PO).'
                : ($kirimRevisi ? 'Revisi PO berhasil dikirim.' : 'Perubahan PO berhasil disimpan.');
            return $this->balasSimpan($f3, true, $pesan, $id, 200, array(
                'nomor' => $nomor, 'revisi' => true, 'tertahan' => $catatanTertahan > 0, 'status' => $statusLama, 'peringatan' => $catatanTertahan > 0,
                'tujuan' => $kirimRevisi ? $this->pathDaftar('berjalan') : '/petunjuk-operasional/konsultansi/' . $id . '/edit',
            ));
        }
        if ($kirim) {
            PoAlurLayananController::masukReview($this->db, self::LAYANAN, $id, false, $nomor);   // draft dikirim pertama kali: masuk antrean review Ketua Tim
            return $this->balasSimpan($f3, true, 'PO berhasil diperbarui dan dikirim.', $id, 200, array('nomor' => $nomor, 'status' => 'terkirim', 'tujuan' => $this->pathDaftar('berjalan')));
        }
        return $this->balasSimpan($f3, true, 'PO berhasil diperbarui sebagai draft.', $id, 200, array('tujuan' => $this->pathDaftar('draft')));
    }

    public function edit($f3, $params) { return $this->tampilkan($f3, $params, false); }

    /**
     * GET /petunjuk-operasional/konsultansi/@id/lihat -- draf / revisi milik sendiri dibuka di halaman edit; PO yang sudah terkirim (dan PO orang lain
     * bagi Ketua Tim, Tim Mitra, PPK BLU, Kepala Balai, Humas, Admin PKS) dibuka sebagai dokumen PO (hanya lihat).
     */
    public function lihat($f3, $params) {
        $this->requireAuth();
        if (!($this->izinLihat() || PoPeranKatim::penggunaPo($this->getUserRole()))) {   // pengguna PO layanan lain: hanya melihat dokumen
            $this->setFlashError($this->pesanAkses());
            $f3->reroute('/dashboard');
            return;
        }
        $this->kendalaSkema();
        $po = null;
        try { $po = $this->ambilPo((int) $params['id']); }
        catch (\Throwable $e) { error_log('[PO Konsultansi] gagal baca PO: ' . $e->getMessage()); }
        if (!$po) {
            $this->setFlashError('PO Konsultansi tidak ditemukan.');
            $f3->reroute($this->pathDaftar('berjalan'));
            return;
        }
        $draft = in_array((string) ($po['status'] ?? ''), array('', 'draft'), true);
        if ($draft) {
            if ($this->drafMilikOrangLain($po)) {
                $this->setFlashError('Draft PO ini milik pembuatnya dan hanya bisa dibuka olehnya.');
                $f3->reroute($this->pathDaftar('draft'));
                return;
            }
            // Panel geser Daftar PO (?embed=1) hanya menampilkan dokumen PO; halaman edit penuh (sidebar, header) tidak boleh dimuat di dalam iframe
            if ((string) $f3->get('GET.embed') !== '1') {
                $f3->reroute('/petunjuk-operasional/konsultansi/' . (int) $po['id'] . '/edit');
                return;
            }
        }
        $this->tampilkanDokumen($f3, $po);
    }

    protected function tampilkanDokumen($f3, array $po) {
        try {
            $binder = new PoKonsultansiBinder();
            $m = new \PoKegiatan($this->db);
            $m->load(array('id = ? AND layanan = ?', (int) $po['id'], self::LAYANAN));
            if ($m->dry()) { throw new \Exception('PO Konsultansi tidak ditemukan.'); }
            $order = $this->orderSemu($this->suratById((int) $po['order_id']));
            $f3->set('order', $order);
            $f3->set('po', $binder->dataPo($m, $order));
            $f3->set('url_pdf', $f3->get('BASE') . '/petunjuk-operasional/konsultansi/' . (int) $po['id'] . '/pdf');
            // Dokumen dirender di sini (bukan lewat include) supaya urutan Jadwal dan RAB bisa ditukar
            $f3->set('dokumen_html', PoKonsultansiBinder::tukarRabJadwal(\Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html')));
            $f3->set('po_nomor_judul', (string) ($po['nomor_po'] ?? ''));
            $f3->set('katim_asli_json', $this->jsonAsliKatim($this->isiAsliKatim($po)));
            $f3->set('po_draf_katim', $this->katimReview($po));   // Ketua Tim masih mengedit / PO belum disetujui: banner diberi keterangan "belum disetujui"
            $f3->set('po_id_kons', (int) $po['id']);   // dipakai catatan per bagian di panel geser Ketua Tim
            $f3->set('po_status_kons', (string) ($po['status'] ?? ''));
        } catch (\Throwable $e) {
            error_log('[PO Konsultansi] gagal menyiapkan dokumen PO: ' . $e->getMessage());
            $this->setFlashError('Dokumen PO belum bisa ditampilkan: ' . $e->getMessage());
            $f3->reroute($this->pathDaftar('berjalan'));
            return;
        }
        $this->render('petunjuk_operasional/po_konsultansi/lihat.html', 'Lihat PO Konsultansi', 'po_konsultansi');
    }

    /** GET /petunjuk-operasional/konsultansi/@id/pdf -- PDF dokumen PO tersimpan (watermark DRAFT sampai PO Aktif). */
    public function pdf($f3, $params) {
        $this->requireAuth();
        if (!$this->izinLihat()) { echo 'Gagal mencetak PDF: ' . htmlspecialchars($this->pesanAkses()); exit; }
        try {
            $po = $this->ambilPo((int) $params['id']);
            if (!$po) { throw new \Exception('PO Konsultansi tidak ditemukan.'); }
            if (in_array((string) ($po['status'] ?? ''), array('', 'draft'), true) && $this->drafMilikOrangLain($po)) { throw new \Exception('Draft PO ini milik pembuatnya.'); }
            $binder = new PoKonsultansiBinder();
            $m = new \PoKegiatan($this->db);
            $m->load(array('id = ? AND layanan = ?', (int) $po['id'], self::LAYANAN));
            if ($m->dry()) { throw new \Exception('PO Konsultansi tidak ditemukan.'); }
            $order = $this->orderSemu($this->suratById((int) $po['order_id']));
            $f3->set('order', $order);
            $f3->set('po', $binder->dataPo($m, $order));
            $html = PoKonsultansiBinder::tukarRabJadwal(\Template::instance()->render('katim_kerja/po-kegiatan/cetak_pdf.html'));
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'Times-Roman');
            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            if (PoAlurLayananController::keadaan($po) !== 'aktif') { $binder->watermarkDraft($dompdf); }
            $nama = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($po['nomor_po'] ?? '')) ?: ('draft-' . (int) $po['id']);
            $dompdf->stream('PO-Konsultansi-' . $nama . '.pdf', array('Attachment' => ((string) $f3->get('GET.unduh') === '1')));   // ?unduh=1 (tombol Unduh PO di panel): langsung terunduh, tanpa membuka tab
            exit;
        } catch (\Throwable $e) {
            echo 'Gagal mencetak PDF: ' . htmlspecialchars($e->getMessage());
            exit;
        }
    }

    protected function tampilkan($f3, $params, $lihat) {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) {
            $this->setFlashError($this->pesanAkses());
            $f3->reroute('/dashboard');
            return;
        }
        $this->kendalaSkema();
        $po = null;
        try { $po = $this->ambilPo((int) $params['id']); }
        catch (\Throwable $e) { error_log('[PO Konsultansi] gagal baca PO: ' . $e->getMessage()); }
        if (!$po) {
            $this->setFlashError('PO Konsultansi tidak ditemukan.');
            $f3->reroute('/po-kegiatan/pilih');
            return;
        }
        if ($this->drafMilikOrangLain($po)) {
            $this->setFlashError('Draft PO ini milik pembuatnya dan hanya bisa dibuka olehnya.');
            $f3->reroute('/po-kegiatan/pilih');
            return;
        }
        if (!$this->izinEditPo($po)) {
            $this->setFlashWarning(in_array((string) ($po['status'] ?? ''), array('', 'draft'), true) ? 'Anda tidak berhak mengedit PO ini.' : 'PO yang sudah terkirim tidak bisa diedit lagi. Perubahan hanya bisa lewat permintaan revisi.');
            $f3->reroute('/petunjuk-operasional/konsultansi/' . (int) $po['id'] . '/lihat');
            return;
        }

        $katimEdit = $this->katimReview($po);
        $asliHtml = null;
        if ($katimEdit) {   // pembanding sorotan: salinan tersimpan, atau dokumen saat ini bila Ketua Tim belum pernah menyimpan perubahan
            $asliHtml = $this->isiAsliKatim($po);
            if ($asliHtml === null) { $asliHtml = $this->htmlDokumenPo($po); $asliHtml = $asliHtml !== '' ? $asliHtml : null; }
        }
        $this->setVarForm($f3, $po, $this->suratById((int) $po['order_id']));
        $f3->set('katim_konsul', $katimEdit);
        $f3->set('katim_asli_json', $this->jsonAsliKatim($asliHtml));
        if ($katimEdit) { $f3->set('revisi_konteks', 'katim'); }
        if (PoAlurLayananController::sedangRevisi($po)) {
            $f3->set('revisi_konsul', true);
            $f3->set('catatan_revisi_json', $this->jsonCatatanRevisi($po));
            $f3->set('revisi_katim_kerja', PoAlurLayananController::katimMengerjakan($po));
        }
        $this->render('petunjuk_operasional/po_konsultansi/create.html', 'Edit Petunjuk Operasional', 'po_konsultansi');
    }

    /** Catatan revisi (teks + daftar per bagian + balasan) untuk pita dan kotak catatan di form saat PO diminta revisi; JSON aman untuk disisipkan di <script>. */
    protected function jsonCatatanRevisi(array $po) {
        $c = null;
        try { $c = PoAlurLayananController::catatanRevisiTerakhir($this->db, (int) $po['id']); }
        catch (\Throwable $e) { error_log('[PO Konsultansi] gagal membaca catatan revisi: ' . $e->getMessage()); }
        return json_encode(is_array($c) ? $c : null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** Dokumen pratinjau/PDF dari isian form saat ini (tanpa menyimpan). Dipakai pratinjau live & tombol PDF. */
    protected function dokumenLive($f3) {
        $binder = new PoKonsultansiBinder();
        $m = new \PoKegiatan($this->db);
        $poId = (int) $f3->get('POST.po_id');
        if ($poId > 0) {
            $m->load(array('id = ? AND layanan = ?', $poId, self::LAYANAN));
            if ($m->dry()) { throw new \Exception('PO Konsultansi tidak ditemukan.'); }
        }
        $binder->pakai($m, $f3, true);
        $order = $this->orderSemu(null);
        $poData = $binder->dataPo($m, $order);
        $f3->set('order', $order);
        $f3->set('po', $poData);
        return array($binder, $poData, $poId);
    }

    /** POST /petunjuk-operasional/konsultansi/preview-live */
    public function previewLive($f3) {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) {
            header('HTTP/1.1 403 Forbidden');
            echo '<div class="text-white text-center py-4"><p class="text-danger fw-bold mb-1">Gagal Menyiapkan Pratinjau</p><small class="text-white-50">' . htmlspecialchars($this->pesanAkses()) . '</small></div>';
            return;
        }
        try {
            $this->dokumenLive($f3);
            echo PoKonsultansiBinder::tukarRabJadwal(\Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html'));
        } catch (\Throwable $e) {
            header('HTTP/1.1 500 Internal Server Error');
            echo '<div class="text-white text-center py-4"><p class="text-danger fw-bold mb-1">Gagal Menyiapkan Pratinjau</p><small class="text-white-50">' . htmlspecialchars($e->getMessage()) . '</small></div>';
        }
    }

    /** POST /petunjuk-operasional/konsultansi/cetak-live */
    public function cetakLive($f3) {
        $this->requireAuth();
        if (!$this->izinKonsultansi()) { echo 'Gagal mencetak PDF: ' . htmlspecialchars($this->pesanAkses()); exit; }
        try {
            list($binder, $poData) = $this->dokumenLive($f3);
            $html = PoKonsultansiBinder::tukarRabJadwal(\Template::instance()->render('katim_kerja/po-kegiatan/cetak_pdf.html'));
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'Times-Roman');
            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            $binder->watermarkDraft($dompdf);   // Tahap 1: PO Konsultansi selalu DRAFT
            $namaFile = 'Preview-PO-Konsultansi-' . date('Ymd') . '.pdf';
            $dompdf->stream($namaFile, array('Attachment' => false));
            exit;
        } catch (\Throwable $e) {
            echo 'Gagal mencetak PDF: ' . htmlspecialchars($e->getMessage());
            exit;
        }
    }

    /** GET /petunjuk-operasional/konsultansi/@id/berkas (JSON): surat penawaran PO ini. */
    public function berkas($f3, $params) {
        $this->requireAuth();
        if (!$this->izinLihat()) { $this->json(array('ok' => false, 'message' => $this->pesanAkses()), 403); return; }
        $po = null;
        try { $po = $this->ambilPo((int) $params['id']); } catch (\Throwable $e) { $po = null; }
        if (!$po) { $this->json(array('ok' => false, 'message' => 'PO Konsultansi tidak ditemukan.'), 404); return; }
        $out = array();
        $k = $this->suratById((int) $po['order_id']);
        if ($k) {
            $out[] = array('jenis' => 'Surat Penawaran', 'no_surat' => $k['no_surat'], 'tanggal_fmt' => $k['tanggal_fmt'], 'customer' => $k['customer'],
                           'perihal' => $k['perihal'], 'berkas' => $k['berkas'], 'preview_url' => $k['preview_url']);
        }
        $this->json(array('ok' => true, 'berkas' => $out, 'biaya' => null, 'biaya_galat' => ''));
    }

    /* ===== Master Tim / Jabatan Pelaksana PO (Konsultansi): dicatat otomatis saat dipilih di form PO (tabel yang sudah ada, layanan = 'konsultansi') ===== */
    protected function kolomAda($tabel, $kolom) {
        try { $r = $this->db->exec("SHOW COLUMNS FROM " . $tabel . " LIKE '" . $kolom . "'"); return !empty($r); } catch (\Throwable $e) { return false; }
    }

    /** Master Tim yang dicatat dari form PO Konsultansi sendiri (po_tim_pelaksana, layanan 'konsultansi') digabung ke daftar dasar; nama kembar dibuang, urut abjad. */
    protected function gabungMasterSendiri(array $dasar) {
        $del = $this->kolomAda('po_tim_pelaksana', 'deleted_at') ? ' AND t.deleted_at IS NULL' : '';
        $rows = $this->db->exec("SELECT u.nama_user AS nama FROM po_tim_pelaksana t JOIN tb_arsipuser u ON u.id_user = t.id_user WHERE t.layanan = 'konsultansi' AND t.aktif = 1 AND u.status = 1" . $del);
        $ada = array();
        foreach ($dasar as $d) { $ada[strtolower(trim((string) (isset($d['nama']) ? $d['nama'] : '')))] = 1; }
        foreach ($rows as $r) {
            $n = trim((string) $r['nama']);
            if ($n === '' || isset($ada[strtolower($n)])) { continue; }
            $ada[strtolower($n)] = 1;
            $dasar[] = array('nama' => $n, 'jabatan' => '', 'tugas_tanggung_jawab' => '');
        }
        usort($dasar, function ($a, $b) { return strcasecmp((string) (isset($a['nama']) ? $a['nama'] : ''), (string) (isset($b['nama']) ? $b['nama'] : '')); });
        return $dasar;
    }

    /** Jabatan yang dicatat dari form PO Konsultansi (po_jabatan_pelaksana, layanan 'konsultansi') ditambahkan ke daftar dasar. */
    protected function gabungJabatanSendiri(array $dasar) {
        $del = $this->kolomAda('po_jabatan_pelaksana', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $rows = $this->db->exec("SELECT nama FROM po_jabatan_pelaksana WHERE aktif = 1 AND layanan = 'konsultansi'" . $del . " ORDER BY id ASC");
        $ada = array();
        foreach ($dasar as $d) { $ada[strtolower(trim((string) $d))] = 1; }
        foreach ($rows as $r) {
            $n = trim((string) $r['nama']);
            if ($n === '' || isset($ada[strtolower($n)])) { continue; }
            $ada[strtolower($n)] = 1; $dasar[] = $n;
        }
        return $dasar;
    }

    public function masterPegawai($f3) {
        if (!$this->cekAkses()) { return; }
        $q = trim((string) $f3->get('GET.q'));
        if ((function_exists('mb_strlen') ? mb_strlen($q) : strlen($q)) < 2) { return $this->json(array('ok' => true, 'data' => array())); }
        $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
        $del = $this->kolomAda('po_tim_pelaksana', 'deleted_at') ? ' AND t.deleted_at IS NULL' : '';
        $layIn = \KonsultansiMode::berdiriSendiri() ? "'konsultansi'" : "'konsultansi', 'lingkungan'";   // digabung: yang sudah ada di master Lingkungan tidak ditawarkan lagi sebagai "tambah baru"
        try {
            $rows = $this->db->exec(
                "SELECT u.id_user, u.nama_user FROM tb_arsipuser u
                  WHERE u.status = 1 AND u.nama_user LIKE ?
                    AND NOT EXISTS (SELECT 1 FROM po_tim_pelaksana t WHERE t.id_user = u.id_user AND t.layanan IN (" . $layIn . ") AND t.aktif = 1" . $del . ")
                  ORDER BY u.nama_user ASC LIMIT 8", array(1 => $like));
        } catch (\Throwable $e) {
            error_log('[PO Konsultansi] masterPegawai: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Data pengguna belum bisa dibaca.'), 500);
        }
        $out = array();
        foreach ($rows as $r) { $out[] = array('id' => (int) $r['id_user'], 'nama' => (string) $r['nama_user']); }
        return $this->json(array('ok' => true, 'data' => $out));
    }

    public function masterTimTambah($f3) {
        if (!$this->cekAkses()) { return; }
        $uid = (int) $f3->get('POST.id_user');
        if ($uid <= 0) { return $this->json(array('ok' => false, 'message' => 'Pegawai belum dipilih.'), 422); }
        $del = $this->kolomAda('po_tim_pelaksana', 'deleted_at');
        try {
            $u = $this->db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ? AND status = 1 LIMIT 1", array(1 => $uid));
            if (empty($u)) { return $this->json(array('ok' => false, 'message' => 'Pegawai tidak ditemukan atau tidak aktif.'), 422); }
            $nama = (string) $u[0]['nama_user'];
            $ada = $this->db->exec("SELECT id, aktif FROM po_tim_pelaksana WHERE id_user = ? AND layanan = 'konsultansi'" . ($del ? ' AND deleted_at IS NULL' : '') . " LIMIT 1", array(1 => $uid));
            if (!empty($ada)) {
                if ((int) $ada[0]['aktif'] !== 1) {
                    $set = 'aktif = 1' . ($this->kolomAda('po_tim_pelaksana', 'updated_at') ? ', updated_at = NOW()' : '') . ($this->kolomAda('po_tim_pelaksana', 'nonaktif_oleh') ? ', nonaktif_oleh = NULL' : '');
                    $this->db->exec("UPDATE po_tim_pelaksana SET " . $set . " WHERE id = ?", array(1 => (int) $ada[0]['id']));
                    return $this->json(array('ok' => true, 'nama' => $nama, 'dibuat' => false, 'diaktifkan' => true));
                }
                return $this->json(array('ok' => true, 'nama' => $nama, 'dibuat' => false));
            }
            $kol = 'id_user, layanan, id_jabatan, aktif, created_by'; $isi = '?, ?, 0, 1, ?'; $par = array(1 => $uid, 2 => 'konsultansi', 3 => (int) $this->getUserId());
            if ($this->kolomAda('po_tim_pelaksana', 'sumber')) { $kol .= ', sumber'; $isi .= ", 'manual'"; }
            $this->db->exec("INSERT INTO po_tim_pelaksana (" . $kol . ") VALUES (" . $isi . ")", $par);
        } catch (\Throwable $e) {
            error_log('[PO Konsultansi] masterTimTambah: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Belum bisa dicatat ke Master Tim Pelaksana.'), 500);
        }
        return $this->json(array('ok' => true, 'nama' => $nama, 'dibuat' => true));
    }

    public function masterJabatanTambah($f3) {
        if (!$this->cekAkses()) { return; }
        $nama = trim(preg_replace('/\s+/', ' ', (string) $f3->get('POST.nama')));
        $nama = function_exists('mb_substr') ? mb_substr($nama, 0, 80) : substr($nama, 0, 80);
        if ($nama === '') { return $this->json(array('ok' => false, 'message' => 'Nama jabatan kosong.'), 422); }
        $del = $this->kolomAda('po_jabatan_pelaksana', 'deleted_at');
        try {
            $ada = $this->db->exec("SELECT id, nama, aktif FROM po_jabatan_pelaksana WHERE layanan = 'konsultansi' AND LOWER(nama) = LOWER(?)" . ($del ? ' AND deleted_at IS NULL' : '') . " LIMIT 1", array(1 => $nama));
            if (!empty($ada)) {
                if ((int) $ada[0]['aktif'] !== 1) {
                    $this->db->exec("UPDATE po_jabatan_pelaksana SET aktif = 1" . ($this->kolomAda('po_jabatan_pelaksana', 'updated_at') ? ', updated_at = NOW()' : '') . " WHERE id = ?", array(1 => (int) $ada[0]['id']));
                    return $this->json(array('ok' => true, 'nama' => (string) $ada[0]['nama'], 'dibuat' => false, 'diaktifkan' => true));
                }
                return $this->json(array('ok' => true, 'nama' => (string) $ada[0]['nama'], 'dibuat' => false));
            }
            $this->db->exec("INSERT INTO po_jabatan_pelaksana (layanan, nama, aktif) VALUES ('konsultansi', ?, 1)", array(1 => $nama));
        } catch (\Throwable $e) {
            error_log('[PO Konsultansi] masterJabatanTambah: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Belum bisa dicatat ke Master Jabatan Pelaksana.'), 500);
        }
        return $this->json(array('ok' => true, 'nama' => $nama, 'dibuat' => true));
    }

    /* ================================================================
     * PENGATURAN MODE (hanya Superadmin): gabung / berdiri sendiri
     * ================================================================ */

    protected function cekSuperadminJson() {
        $this->requireAuth();
        if (!$this->isSuperadmin()) { $this->json(array('ok' => false, 'message' => 'Pengaturan ini hanya untuk Superadmin.'), 403); return false; }
        return true;
    }

    /** GET /petunjuk-operasional/konsultansi/mode -- status mode + hasil pemeriksaan untuk popup. */
    public function modeStatus($f3) {
        if (!$this->cekSuperadminJson()) { return; }
        $i = \KonsultansiMode::info();
        return $this->json(array(
            'ok' => true, 'mode' => $i['mode'], 'diubah_oleh' => $i['diubah_oleh'], 'diubah_pada' => $i['diubah_pada'],
            'jumlah_po' => \KonsultansiMode::hitungPo($this->db),
            'pemeriksaan' => \KonsultansiMode::pemeriksaan($this->db),
        ));
    }

    /** POST /petunjuk-operasional/konsultansi/mode (mode=alone|merge) */
    public function modeUbah($f3) {
        if (!$this->cekSuperadminJson()) { return; }
        $mode = (string) $f3->get('POST.mode');
        if (!in_array($mode, array('alone', 'merge'), true)) { return $this->json(array('ok' => false, 'message' => 'Mode tidak dikenal.'), 422); }
        if ($mode === 'alone') {
            $kd = \KonsultansiMode::pastikanKolom($this->db);
            if (!$kd['ok']) { return $this->json(array('ok' => false, 'message' => $kd['pesan'], 'sql' => $kd['sql']), 500); }
        }
        $oleh = trim((string) ($_SESSION['nama_user'] ?? $_SESSION['username'] ?? ('user #' . (int) $this->getUserId())));
        $err = \KonsultansiMode::tulis($mode, $oleh);
        if ($err !== '') { return $this->json(array('ok' => false, 'message' => $err), 500); }
        return $this->json(array('ok' => true, 'mode' => $mode, 'message' => $mode === 'alone' ? 'Konsultansi sekarang berdiri sendiri.' : 'Konsultansi kembali digabung dengan OPTI Lingkungan.'));
    }
}

/**
 * Jembatan ke logika isian form PO Lingkungan (PoKegiatanController::bind / siapkanDataPo) TANPA mengubah kode OPTI.
 * order_id dikosongkan sementara selama bind() berjalan: di PoKegiatanController angka itu dianggap id order_layanan
 * (pemeriksaan kunci order, Ketua Pelaksana, sinkron judul ke order), padahal di PO Konsultansi isinya id surat keluar.
 */
class PoKonsultansiBinder extends \PoKegiatanController {
    public function pakai($po, $f3, $pratinjau) {
        $asli = $po->order_id;
        $po->order_id = 0;
        try { $this->bind($po, $f3, true, (bool) $pratinjau); }
        finally { $po->order_id = $asli; }
        // Jenis kegiatan (kolom "Jenis" di Informasi Utama PO): bind() milik OPTI tidak membacanya, jadi diisi di sini
        $jenis = trim(preg_replace('/\s+/', ' ', (string) $f3->get('POST.jenis')));
        $po->jenis = function_exists('mb_substr') ? mb_substr($jenis, 0, 255) : substr($jenis, 0, 255);
        // Dasar kini editor bebas (HTML): dibersihkan dulu. Penanda 'manual' menyimpan apakah isinya sudah diubah user (kalau belum, form mengisi otomatis lagi)
        $po->dasar = $this->bersihkanUraianHtml($po->dasar);
        // Bahan dan Metoda: satu isian (kolom alat_bahan), kolom metoda tidak dipakai lagi
        $po->alat_bahan = $this->bersihkanUraianHtml($po->alat_bahan);
        $po->metoda = '';
        // Catatan Tambahan RAB (opsional): disimpan di JSON RAB (tanpa kolom baru)
        $kr = $this->bersihkanUraianHtml((string) $f3->get('POST.rab_keterangan'));
        $rabJ = json_decode((string) $po->rab, true); if (!is_array($rabJ)) { $rabJ = array(); }
        if ($kr !== '' && trim(strip_tags($kr)) !== '') { $rabJ['keterangan'] = $kr; } else { unset($rabJ['keterangan']); }
        $po->rab = json_encode($rabJ, JSON_UNESCAPED_UNICODE);
        $st = json_decode((string) $po->dasar_struktur, true);
        if (!is_array($st)) { $st = array(); }
        unset($st['tambahan']);
        $st['manual'] = ((string) $f3->get('POST.dasar_manual') === '1');
        $po->dasar_struktur = json_encode($st, JSON_UNESCAPED_UNICODE);
    }

    public function dataPo($po, array $order) {
        // PO lama yang masih punya isian Metoda terpisah: digabung ke bawah Alat dan Bahan (hanya di memori, tidak disimpan)
        if (trim((string) $po->metoda) !== '') {
            $ab = trim((string) $po->alat_bahan); $mt = trim((string) $po->metoda);
            $html = '/<(p|div|ol|ul|li|table|br)[\s>\/]/i';
            if ($ab !== '' && !preg_match($html, $ab)) { $ab = '<p>' . nl2br(htmlspecialchars($ab, ENT_QUOTES, 'UTF-8')) . '</p>'; }
            if (!preg_match($html, $mt)) { $mt = '<p>' . nl2br(htmlspecialchars($mt, ENT_QUOTES, 'UTF-8')) . '</p>'; }
            $po->alat_bahan = $ab . '<p><i>Metoda</i></p>' . $mt;
            $po->metoda = '';
        }
        $d = $this->siapkanDataPo($po, $order);
        // Tabel Tim Pelaksana di dokumen: kolom kedua berjudul "Jabatan" dan kolom Uraian dilebarkan (khusus Konsultansi; layanan lain tidak membaca kunci ini)
        $d['label_tim_tugas'] = 'Jabatan';
        // Bahan dan Metoda satu bagian: judul gabungan, tanpa bagian Metoda terpisah, nomor bagian sesudahnya maju satu angka
        if (!empty($d['nomor_alat_bahan']) && !empty($d['nomor_metoda'])) {
            $d['gabung_bm'] = true;
            $d['nomor_metoda'] = null;
            foreach (array('nomor_alamat', 'nomor_tim', 'nomor_rab', 'nomor_jadwal') as $k) { if (!empty($d[$k])) { $d[$k] = (int) $d[$k] - 1; } }
            $d['metoda_lines'] = array();
        }
        // RAB dari Excel yang sudah diatur lewat langkah "Pratinjau dokumen" (perataan, ukuran huruf, lebar kolom): dokumen memakai pengaturan itu, persis seperti pratinjaunya.
        // PO tanpa pengaturan itu tetap memakai tabel Excel bawaan.
        if (!empty($d['rab_excel']) && is_array($d['rab_excel'])) {
            try {
                $rabJ = json_decode((string) $po->rab, true);
                $sm = (is_array($rabJ) && isset($rabJ['sumber']) && is_array($rabJ['sumber']) && (($rabJ['sumber']['tipe'] ?? '') === 'excel')) ? $rabJ['sumber'] : null;
                if ($sm && \RabExcelLayanan::bacaTampilan((string) ($sm['token'] ?? '')) !== null) {
                    // hasil akhir langkah Pratinjau dokumen dipakai apa adanya (tanpa ukuran huruf paksaan)
                    $h = \RabExcelLayanan::html($sm);
                    if ($h !== '') { $d['rab_excel']['html'] = $h; }
                }
            } catch (\Throwable $e) { error_log('[PO Konsultansi] tabel RAB Excel: ' . $e->getMessage()); }
        }
        // Dasar kini HTML dari editor: tandai supaya pratinjau menampilkannya sebagai daftar (bukan teks berisi tag). Isinya sudah dibersihkan saat disimpan.
        if (!empty($d['dasar_lines']) && is_array($d['dasar_lines'])) {
            foreach ($d['dasar_lines'] as $i => $b) {
                if (empty($b['marker']) && preg_match('/<(ol|ul|li|p|div|table|br)[\s>\/]/i', (string) (isset($b['teks']) ? $b['teks'] : ''))) { $d['dasar_lines'][$i]['html'] = true; }
            }
        }
        // Tabel Jadwal Konsultansi: kolom No (penomoran berlanjut antar tahap), huruf 12 pt, judul Kegiatan digabung (lihat template dokumen)
        $d['jadwal_kons'] = true;
        if (!empty($d['jadwal_groups']) && is_array($d['jadwal_groups'])) {
            $multi = !empty($d['jadwal_chunks']) && is_array($d['jadwal_chunks']) && count($d['jadwal_chunks']) > 1;
            $acc = 0;
            foreach ($d['jadwal_groups'] as $gi => $g) {
                $d['jadwal_groups'][$gi]['no_awal'] = $acc;
                $ks = (isset($g['kegiatan']) && is_array($g['kegiatan'])) ? array_values(array_filter($g['kegiatan'], 'is_array')) : array();
                if (!$multi) { $acc += count($ks); continue; }
                $uniq = array(); $tanpaNama = 0;
                foreach ($ks as $k) {
                    $n = trim((string) (isset($k['nama']) ? $k['nama'] : ''));
                    if ($n === '') { $tanpaNama++; continue; }
                    $uniq[function_exists('mb_strtolower') ? mb_strtolower(preg_replace('/\s+/u', ' ', $n)) : strtolower(preg_replace('/\s+/', ' ', $n))] = 1;
                }
                $acc += count($uniq) + $tanpaNama;
            }
        }
        // Catatan Tambahan Jadwal Konsultansi: huruf hitam dan tidak miring (layanan lain tetap gaya bawaan)
        // Urutan bagian di dokumen Konsultansi: Jadwal dulu, baru RAB (nomor bagian ikut bertukar; tata letaknya ditukar di tukarRabJadwal)
        $nr = isset($d['nomor_rab']) ? $d['nomor_rab'] : null; $d['nomor_rab'] = isset($d['nomor_jadwal']) ? $d['nomor_jadwal'] : null; $d['nomor_jadwal'] = $nr;
        // Catatan Tambahan RAB (opsional): disimpan di dalam JSON RAB
        $d['rab_keterangan_html'] = '';
        $rj = json_decode((string) $po->rab, true);
        if (is_array($rj) && !empty($rj['keterangan']) && trim(strip_tags((string) $rj['keterangan'])) !== '') {
            $kt = (string) $rj['keterangan'];
            $d['rab_keterangan_html'] = preg_match('/<[a-z!\/]/i', $kt) ? $this->bersihkanUraianHtml($kt) : '<p>' . nl2br(htmlspecialchars($kt, ENT_QUOTES, 'UTF-8')) . '</p>';
        }
        $d['ket_jadwal_gaya'] = 'font-size:11px; color:#000; font-style:normal;';
        $d['ket_jadwal_attr'] = ' style="color:#000; font-style:normal;"';
        // Catatan Tambahan Jadwal juga HTML dari editor: dibersihkan lalu ditandai supaya tampil sebagai teks berformat, bukan tag mentah
        if (!empty($d['jadwal_keterangan_lines']) && is_array($d['jadwal_keterangan_lines'])) {
            foreach ($d['jadwal_keterangan_lines'] as $i => $b) {
                if (empty($b['marker']) && preg_match('/<(ol|ul|li|p|div|table|br)[\s>\/]/i', (string) (isset($b['teks']) ? $b['teks'] : ''))) {
                    $d['jadwal_keterangan_lines'][$i]['teks'] = $this->bersihkanUraianHtml($b['teks']);
                    $d['jadwal_keterangan_lines'][$i]['html'] = true;
                }
            }
        }
        return $d;
    }

    /** Menukar posisi bagian RAB dan Jadwal di HTML dokumen (kedua bagian diberi penanda di template; tanpa penanda HTML tidak diubah). */
    public static function tukarRabJadwal($html) {
        if (preg_match('/<!--SEK-RAB-->(.*?)<!--\/SEK-RAB--><!--SEK-JDW-->(.*?)<!--\/SEK-JDW-->/s', $html, $m)) {
            return str_replace($m[0], $m[2] . $m[1], $html);
        }
        return $html;
    }

    public function watermarkDraft($dompdf) { $this->pasangWatermarkDraft($dompdf); }

    /** Nomor PO yang baru diterbitkan bind() dikembalikan kalau penyimpanan PO gagal (nomor tidak boleh bolong). */
    public function lepas() { $this->lepasNomorBaru(); }
}
