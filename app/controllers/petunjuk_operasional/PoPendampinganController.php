<?php
namespace petunjuk_operasional;

/**
 * PoPendampinganController -- Petunjuk Operasional (PO) jenis PENDAMPINGAN TEKNIS.
 *
 * Sengaja DIPISAH dari modul PO OPTI (PoKegiatanController dkk): beda folder
 * (app/controllers/petunjuk_operasional/), beda namespace, beda folder view
 * (app/views/petunjuk_operasional/po_pendampingan/), beda URL (/petunjuk-operasional/...).
 *
 * ALUR:
 *   0. Daftar PO -> "Tambah PO" -> kartu Pendampingan Teknis di /po-kegiatan/pilih -> modal "Pilih Order Pendampingan Teknis"
 *      (data order dari sippisan_pelatihan2022.tb_arsip_pelatihan, lihat model PoPendampingan) -> tombol "Buat PO dari order ini" ->
 *      /petunjuk-operasional/pendampingan/create?order=<tb_arsip_pelatihan.id_arsip_pelatihan>.
 *      Daftar order: GET /petunjuk-operasional/pendampingan/order?q=... (JSON). Satu order = satu PO.
 *   1. /petunjuk-operasional/pendampingan/create?order=ID -> langsung form PO; mitra, alamat, judul, lokasi dan jadwal
 *      terisi awal dari order (semuanya masih bisa diubah). Tanpa ?order= / order tidak ditemukan -> dialihkan ke
 *      Daftar PO dan modal pilih order terbuka.
 *   2. Simpan: "Simpan sebagai Draft" -> status 'draft' (belum bernomor); "Kirim" -> status 'terkirim' dan Nomor PO
 *      diterbitkan SEKALI (dialog "Generate Nomor PO") dari tabel po_nomor_urut -- satu deret per tahun bareng PO OPTI,
 *      Sertifikasi, Kalibrasi dst., format "N/PO/BBSPJIS/ROMAWI/TAHUN", sehingga nomor tidak pernah dobel/bentrok.
 *      Datanya disimpan di tabel po_kegiatan dengan layanan = 'pendampingan_teknis', order_id = id_arsip_pelatihan.
 *      Isi form lengkap disimpan di kolom isi_form (JSON); kolom lain (judul_kegiatan, nama_perusahaan, alamat, no_penawaran,
 *      tanggal_penawaran, dasar, tujuan, ruang_lingkup, tim_pelaksana, rab, jadwal, ttd_json) ikut diisi.
 *      Satu order = satu PO; create untuk order yang sudah punya PO -> ke edit.
 *   3. Surat penawaran: nomor + tanggal boleh DIKETIK, boleh DIAMBIL dari arsip surat keluar sekretariat (sil2020.tb_surat_keluar) lewat
 *      tombol "Ambil dari arsip" (klaim). Hasil klaim masuk ke form dan tetap bisa diubah. Penanda klaim memakai kolom SENDIRI
 *      (dipilih_pendampingan dst.) supaya tidak mengganggu klaim OPTI / Kalibrasi / dll.
 *
 * Akses: Superadmin dan Tim PO Pendampingan Teknis (si_opti pic_po_pendampingan -> role tim_kerja_pendampingan).
 *
 * Kompatibel PHP 7.2.
 */
class PoPendampinganController extends \Controller {

    /** Batas baris daftar order di modal (sisanya dicari lewat kolom cari). */
    const BATAS_ORDER = 300;

    /** Superadmin, Tim PO Pendampingan Teknis dan Ketua Tim Pendampingan (penyusun PO layanan ini). */
    protected function izinPendampingan() {
        return $this->isSuperadmin() || $this->isTimPendampingan() || $this->isKatimPendamping();
    }
    protected function isKatimPendamping() {
        $lay = strtolower(trim((string) $this->getUserLayanan()));
        $role = $this->getUserRole();
        return ($role === 'ketua_tim' && ($lay === 'pendampingan' || $lay === 'pendampingan_teknis')) || $role === 'ketua_tim_pendampingan';
    }

    /** Boleh MELIHAT PO Kalibrasi: penyusun, Ketua Tim Kalibrasi, pihak alur persetujuan (Tim Mitra, PPK BLU, Kepala Balai), Humas dan Admin PKS. */
    protected function izinLihat() {
        if ($this->izinPendampingan() || $this->isKatimPendamping()) { return true; }
        $r = $this->getUserRole();
        return in_array($r, array_merge(array('humas', 'admin_kontrak', 'kepala_balai'), PoAlurLayananController::ROLE_MITRA, PoAlurLayananController::ROLE_PPK), true);
    }

    /** Ketua Tim Pendampingan (atau Superadmin) yang sedang mereview PO ini: boleh mengedit isi PO langsung tanpa mengubah status / alur. */
    protected function katimReview(array $po) {
        return PoAlurLayananController::keadaan($po) === 'katim' && ($this->isSuperadmin() || $this->isKatimPendamping());
    }

    /** Isi PO sebelum Ketua Tim mengeditnya (array), hanya untuk Tim PO / Ketua Tim / Superadmin dan selama PO belum Aktif. Selain itu null. */
    protected function isiAsliKatim(array $po) {
        $raw = (string) ($po['katim_asli'] ?? '');
        if ($raw === '' || PoAlurLayananController::keadaan($po) === 'aktif') { return null; }
        if (!($this->isSuperadmin() || $this->isKatimPendamping() || $this->isTimPendampingan())) { return null; }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }

    protected function izinEditPo(array $po) {
        if ($this->katimReview($po)) { return true; }
        $draft = in_array((string) ($po['status'] ?? ''), array('', 'draft'), true);
        $rev = PoAlurLayananController::sedangRevisi($po);
        if (!$draft && !$rev) { return false; }
        if ($this->isSuperadmin()) { return true; }
        if ($rev && PoAlurLayananController::katimMengerjakan($po)) { return $this->isKatimPendamping(); }
        if (!$this->isTimPendampingan() && !$this->isKatimPendamping()) { return false; }
        // draf dan revisi: hanya yang MEMBUAT PO ini (PO lama tanpa pembuat tercatat: semua Tim / Ketua Tim Pendampingan)
        $pembuat = (int) ($po['created_by'] ?? 0);
        return $pembuat <= 0 || $pembuat === (int) $this->getUserId();
    }

    protected function json($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    protected function jsonHive($data) {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * GET /petunjuk-operasional/pendampingan/order[?q=kata]
     * JSON daftar order pendampingan (tb_arsip_pelatihan) untuk modal pilih order.
     */
    public function daftarOrder($f3) {
        $this->requireAuth();
        if (!$this->izinPendampingan()) {
            return $this->json(['ok' => false, 'message' => 'PO Pendampingan Teknis hanya bisa diakses Superadmin, Ketua Tim, dan Tim PO Pendampingan Teknis.'], 403);
        }
        $kendala = \PoPendampingan::kendala($this->db);
        if ($kendala !== '') {
            return $this->json(['ok' => false, 'message' => $kendala], 500);
        }
        if ((string) $f3->get('GET.debug') === '1') {
            try { return $this->json(['ok' => true, 'debug' => \PoPendampingan::diagnosa($this->db)]); }
            catch (\Throwable $e) { return $this->json(['ok' => false, 'message' => $e->getMessage()], 500); }
        }
        $q = trim((string) $f3->get('GET.q'));
        $q = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);
        try {
            $rows = \PoPendampingan::daftar($this->db, $q, self::BATAS_ORDER, ((int) $f3->get('GET.po')) > 0 ? (int) $f3->get('GET.po') : '');
            return $this->json([
                'ok'        => true,
                'data'      => $rows,
                'kunci'     => \PoPendampingan::kunci($this->db),
                'terpakai'  => $this->orderTerpakai(),
                'catatan'   => \PoPendampingan::catatan(),
                'batas'     => self::BATAS_ORDER,
                'terpotong' => count($rows) >= self::BATAS_ORDER,
            ]);
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] gagal baca daftar order: ' . $e->getMessage());
            return $this->json(['ok' => false, 'message' => 'Gagal membaca data order pendampingan (' . \PoPendampingan::DB_PELATIHAN . '.' . \PoPendampingan::TABEL_ORDER . '). Pastikan user MySQL punya akses baca.'], 500);
        }
    }

    /** Peta id order -> {po_id, nomor, status} untuk order yang sudah masuk PO Pendampingan (modal pilih order menandainya). */
    protected function orderTerpakai() {
        $out = array();
        try {
            $this->pastikanTabelOrder();
            $rows = $this->db->exec(
                'SELECT x.order_id AS oid, p.id AS pid, p.nomor_po AS nomor, p.status AS st FROM `' . self::TABEL_ORDER_PO . '` x JOIN po_kegiatan p ON p.id = x.po_id WHERE p.layanan = ?',
                array(1 => \PoPendampingan::LAYANAN)
            );
            foreach ($rows as $r) { $out[(string) $r['oid']] = array('po_id' => (int) $r['pid'], 'nomor' => (string) ($r['nomor'] ?? ''), 'status' => (string) ($r['st'] ?? '')); }
            $rows = $this->db->exec('SELECT order_id AS oid, id AS pid, nomor_po AS nomor, status AS st FROM po_kegiatan WHERE layanan = ? AND order_id > 0', array(1 => \PoPendampingan::LAYANAN));
            foreach ($rows as $r) { if (!isset($out[(string) $r['oid']])) { $out[(string) $r['oid']] = array('po_id' => (int) $r['pid'], 'nomor' => (string) ($r['nomor'] ?? ''), 'status' => (string) ($r['st'] ?? '')); } }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] orderTerpakai: ' . $e->getMessage()); }
        return (object) $out;
    }

    /** GET /petunjuk-operasional/pendampingan/create?order=ID */
    public function create($f3) {
        $this->requireAuth();
        if (!$this->izinPendampingan()) {
            $this->setFlashError('PO Pendampingan Teknis hanya bisa diakses Superadmin, Ketua Tim, dan Tim PO Pendampingan Teknis.');
            $f3->reroute('/dashboard');
            return;
        }

        // ?order=ID atau ?order=ID1,ID2,... (beberapa order dalam satu PO; order pertama = order utama)
        $ids = array();
        foreach (explode(',', trim((string) $f3->get('GET.order'))) as $t) {
            $t = trim($t);
            if ($t !== '' && ctype_digit($t) && (int) $t > 0 && !in_array((int) $t, $ids, true)) { $ids[] = (int) $t; }
        }
        if (!$ids) {
            // PO Pendampingan selalu dibuat dari order: ke Daftar PO dan buka modal pilih order
            $f3->reroute('/petunjuk-operasional?layanan=pendampingan_teknis&buat=1');
            return;
        }
        if (count($ids) > 30) { $ids = array_slice($ids, 0, 30); }

        $orders = array();
        foreach ($ids as $idOrder) {
            $order = null;
            try {
                $order = \PoPendampingan::satu($this->db, $idOrder);
            } catch (\Throwable $e) {
                error_log('[PO Pendampingan] gagal baca order: ' . $e->getMessage());
            }
            if ($order === null) {
                $this->setFlashError('Order pendampingan tidak ditemukan atau sudah tidak tersedia. Pilih ulang order.');
                $f3->reroute('/petunjuk-operasional?layanan=pendampingan_teknis&buat=1');
                return;
            }
            $orders[] = $order;
        }

        // satu order hanya boleh ada di satu PO: order yang sudah punya PO langsung dibuka di halaman edit PO-nya
        $this->kendalaSkema();
        foreach ($orders as $k => $o) {
            try {
                $ada = $this->cariPoOrder((int) $o['id']);
                if ($ada) {
                    if ($k === 0 && count($orders) === 1) {
                        $f3->reroute('/petunjuk-operasional/pendampingan/' . (int) $ada['id'] . '/edit');
                        return;
                    }
                    $this->setFlashError('Order ' . ($o['nomor'] !== '' ? $o['nomor'] : '#' . $o['id']) . ' sudah dipakai PO lain. Pilih order yang belum punya PO, atau buka PO-nya dari Daftar PO.');
                    $f3->reroute('/petunjuk-operasional?layanan=pendampingan_teknis&buat=1');
                    return;
                }
            } catch (\Throwable $e) {
                error_log('[PO Pendampingan] gagal cek PO yang sudah ada: ' . $e->getMessage());
            }
        }

        foreach ($orders as $k => $o) { $this->bersihkanKlaimYatim((int) $o['id']); $orders[$k]['klaim'] = $this->klaimUntukView((int) $o['id']); }
        $order = $orders[0];
        $f3->set('order_json', $this->jsonHive($order));
        $f3->set('orders_json', $this->jsonHive($orders));
        $f3->set('klaim_json', $this->jsonHive($order['klaim']));
        $this->setVarMaster($f3);
        $f3->set('po_json', 'null');
        $f3->set('mode_lihat', 'false');
        $f3->set('tanggal_default', date('Y-m-d'));
        $f3->set('csrf_po', (string) ($f3->get('csrf_token') ?? ''));

        $this->render(
            'petunjuk_operasional/po_pendampingan/create.html',
            'Buat PO Pendampingan Teknis',
            'po_pendampingan'
        );
    }

    /* ================================================================
     * SIMPAN KE DATABASE (po_kegiatan, layanan = 'pendampingan_teknis')
     * ================================================================ */

    protected static $kolomPen = array(
        'isi_form'    => 'LONGTEXT NULL',
        'order_nomor' => 'VARCHAR(150) NULL',
    );
    protected static $kolomPenSiap = false;

    /** Kolom tambahan di po_kegiatan (dibuat sekali bila belum ada; tidak menyentuh PO layanan lain). */
    protected function pastikanKolomPen() {
        if (self::$kolomPenSiap) { return ''; }
        self::$kolomPenSiap = true;
        try {
            $ada = array();
            foreach ($this->db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) { $ada[] = $c['Field']; }
            $kurang = array();
            foreach (self::$kolomPen as $nama => $def) {
                if (in_array($nama, $ada, true)) { continue; }
                try { $this->db->exec('ALTER TABLE po_kegiatan ADD COLUMN `' . $nama . '` ' . $def); }
                catch (\Throwable $e) { error_log('[PO Pendampingan] ' . $e->getMessage()); $kurang[] = 'ADD COLUMN `' . $nama . '` ' . $def; }
            }
            if ($kurang) {
                return 'Kolom po_kegiatan untuk PO Pendampingan belum berhasil dibuat otomatis. Cek hak ALTER TABLE user MySQL, atau jalankan manual: ALTER TABLE po_kegiatan ' . implode(', ', $kurang) . ';';
            }
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] ' . $e->getMessage());
            return 'Gagal memeriksa kolom po_kegiatan.';
        }
        return '';
    }

    protected static $tabelOrderSiap = false;
    const TABEL_ORDER_PO = 'po_pendampingan_order';

    /**
     * Satu PO Pendampingan bisa memuat beberapa order (tiap order punya surat penawaran sendiri di bagian Dasar).
     * Tabel penghubung PO <-> order; order_id UNIQUE = satu order hanya boleh ada di satu PO. po_kegiatan.order_id tetap berisi order pertama.
     */
    protected function pastikanTabelOrder() {
        if (self::$tabelOrderSiap) { return ''; }
        try {
            $this->db->exec('CREATE TABLE IF NOT EXISTS `' . self::TABEL_ORDER_PO . '` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `po_id` INT(11) NOT NULL,
                `order_id` INT(11) NOT NULL,
                `order_nomor` VARCHAR(150) NULL,
                `urut` INT(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_order` (`order_id`),
                KEY `k_po` (`po_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            self::$tabelOrderSiap = true;
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] ' . $e->getMessage());
            return 'Tabel penghubung PO-order (' . self::TABEL_ORDER_PO . ') belum berhasil dibuat otomatis. Cek hak CREATE TABLE user MySQL.';
        }
        return '';
    }

    /** Pastikan skema po_kegiatan siap; return pesan kendala ('' = aman). */
    protected function kendalaSkema() {
        \PoSchema::pastikan($this->db);
        \PoSchema::pastikanTanggalDikirim($this->db);
        $k = \PoSchema::kendalaSertifikasi();
        if ($k !== '') { return $k; }
        $k = $this->pastikanKolomPen();
        if ($k !== '') { return $k; }
        return $this->pastikanTabelOrder();
    }

    /** PO Pendampingan yang memuat order ini (sebagai order pertama atau order tambahan), atau null. */
    protected function cariPoOrder($orderId) {
        $this->pastikanTabelOrder();
        $r = $this->db->exec(
            'SELECT * FROM po_kegiatan WHERE layanan = ? AND (order_id = ? OR id IN (SELECT po_id FROM `' . self::TABEL_ORDER_PO . '` WHERE order_id = ?)) ORDER BY id DESC LIMIT 1',
            array(1 => \PoPendampingan::LAYANAN, 2 => (int) $orderId, 3 => (int) $orderId)
        );
        return empty($r) ? null : $r[0];
    }

    /** Daftar id order sebuah PO sesuai urutan (cadangan: order_id di po_kegiatan untuk PO lama yang belum punya baris penghubung). */
    protected function idOrderPo($po) {
        $ids = array();
        try {
            foreach ($this->db->exec('SELECT order_id FROM `' . self::TABEL_ORDER_PO . '` WHERE po_id = ? ORDER BY urut ASC, id ASC', array(1 => (int) $po['id'])) as $r) { $ids[] = (int) $r['order_id']; }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] idOrderPo: ' . $e->getMessage()); }
        if (!$ids && (int) ($po['order_id'] ?? 0) > 0) { $ids[] = (int) $po['order_id']; }
        return $ids;
    }

    /** Order-order sebuah PO (data order + klaim surat), untuk form. */
    protected function orderPoUntukView($po) {
        $out = array();
        foreach ($this->idOrderPo($po) as $id) {
            $o = null;
            try { $o = \PoPendampingan::satu($this->db, $id); } catch (\Throwable $e) { error_log('[PO Pendampingan] baca order PO: ' . $e->getMessage()); }
            if ($o === null) {
                $o = array('id' => $id, 'nomor' => '', 'mitra' => '', 'alamat' => '', 'uraian' => '', 'lokasi' => '', 'tgl_mulai' => '', 'tgl_selesai' => '', 'peserta' => 0);
                if ($id === (int) ($po['order_id'] ?? 0)) { $o['nomor'] = (string) ($po['order_nomor'] ?? ''); $o['mitra'] = (string) ($po['nama_perusahaan'] ?? ''); }
            }
            $o['klaim'] = $this->klaimUntukView($id);
            $out[] = $o;
        }
        return $out;
    }

    /**
     * Order yang dikirim form (JSON array id di POST order_ids; cadangan order_id tunggal). Tiap order harus ada
     * dan tidak boleh sudah masuk PO lain. Return [pesanError|null, array order].
     */
    protected function ordersDariInput($f3, $poId = 0) {
        $ids = array();
        $raw = (string) ($f3->get('POST.order_ids') ?? '');
        if ($raw !== '') {
            $j = json_decode($raw, true);
            if (is_array($j)) { foreach ($j as $v) { $v = (int) $v; if ($v > 0 && !in_array($v, $ids, true)) { $ids[] = $v; } } }
        }
        if (!$ids) { $one = (int) ($f3->get('POST.order_id') ?? 0); if ($one > 0) { $ids[] = $one; } }
        if (!$ids) { return array('PO harus dibuat dari order. Pilih order dulu lewat Petunjuk Operasional > Pendampingan Teknis.', array()); }
        if (count($ids) > 30) { return array('Terlalu banyak order dalam satu PO (maksimal 30).', array()); }
        $out = array();
        foreach ($ids as $id) {
            try { $o = \PoPendampingan::satu($this->db, $id); }
            catch (\Throwable $e) { error_log('[PO Pendampingan] gagal validasi order saat simpan: ' . $e->getMessage()); $o = null; }
            if ($o === null) { return array('Order pendampingan #' . $id . ' tidak ditemukan atau sudah tidak tersedia.', array()); }
            try { $ada = $this->cariPoOrder($id); } catch (\Throwable $e) { $ada = null; }
            if ($ada && (int) $ada['id'] !== (int) $poId) {
                return array('Order ' . ($o['nomor'] !== '' ? $o['nomor'] : '#' . $id) . ' sudah dipakai PO lain.', array(), $ada);
            }
            $out[] = $o;
        }
        return array(null, $out);
    }

    /** Simpan ulang baris penghubung PO-order (dalam transaksi pemanggil). */
    protected function simpanOrderPo($poId, array $orders) {
        $this->db->exec('DELETE FROM `' . self::TABEL_ORDER_PO . '` WHERE po_id = ?', array(1 => (int) $poId));
        $u = 0;
        foreach ($orders as $o) {
            $this->db->exec(
                'INSERT INTO `' . self::TABEL_ORDER_PO . '` (po_id, order_id, order_nomor, urut) VALUES (?, ?, ?, ?)',
                array(1 => (int) $poId, 2 => (int) $o['id'], 3 => self::teksOrNull(isset($o['nomor']) ? $o['nomor'] : '', 150), 4 => $u++)
            );
        }
    }

    protected static function nomorGabung(array $orders) {
        $n = array();
        foreach ($orders as $o) { $t = trim((string) ($o['nomor'] ?? '')); if ($t !== '') { $n[] = $t; } }
        return implode(', ', $n);
    }

    /** Lepas klaim surat penawaran sebuah order (idempotent). */
    protected function lepasKlaimOrder($orderId) {
        try {
            $this->pastikanKolomKlaim();
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_pendampingan = 'N', tgl_klaim_pendampingan = NULL, id_user_klaim_pendampingan = NULL, id_order_klaim_pendampingan = NULL
                 WHERE id_order_klaim_pendampingan = ? AND dipilih_pendampingan = 'Y'",
                array(1 => (int) $orderId)
            );
        } catch (\Throwable $e) { error_log('[PO Pendampingan] lepasKlaimOrder: ' . $e->getMessage()); }
    }

    /**
     * Klaim surat sebuah order yang BELUM punya PO tersimpan = sisa percobaan sebelumnya (form PO ditutup / dihapus tanpa disimpan).
     * Dilepas supaya PO baru selalu mulai tanpa surat yang sudah terklaim. Order yang sudah punya PO tidak disentuh.
     */
    protected function bersihkanKlaimYatim($orderId) {
        try {
            if (!$this->cariPoOrder((int) $orderId)) { $this->lepasKlaimOrder((int) $orderId); }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] bersihkanKlaimYatim: ' . $e->getMessage()); }
    }

    protected function ambilPo($id) {
        $r = $this->db->exec(
            'SELECT * FROM po_kegiatan WHERE id = ? AND layanan = ? LIMIT 1',
            array(1 => (int) $id, 2 => \PoPendampingan::LAYANAN)
        );
        return empty($r) ? null : $r[0];
    }

    protected function urlIndex($tab = 'draft') {
        $base = \Base::instance()->get('BASE');
        return $base . '/petunjuk-operasional?layanan=pendampingan_teknis&tab=' . $tab;
    }

    protected function urlEdit($poId) {
        return \Base::instance()->get('BASE') . '/petunjuk-operasional/pendampingan/' . (int) $poId . '/edit';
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

    /** Daftar kekurangan isian (diisi bila aksi=kirim dan ada yang belum lengkap). */
    protected $errKirim = array();

    protected static function adaIsi($v) {
        return !is_array($v) && trim((string) $v) !== '';
    }

    protected static function teksRte($html) {
        $t = preg_replace('/<[^>]*>/', ' ', (string) $html);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace("\xC2\xA0", ' ', $t);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /**
     * Aturan Kirim (dicerminkan validasiKirim() di form): judul, mitra, nomor & tanggal surat penawaran,
     * dasar/tujuan/ruang lingkup, nama tim, dan penandatangan wajib; ALAMAT boleh kosong. Draft tidak diperiksa.
     * @return string[]
     */
    protected function kekuranganKirim(array $d) {
        $m = array();
        $isi = function ($v) { return PoPendampinganController::adaIsi($v); };
        if (!$isi($d['judul'] ?? '')) { $m[] = 'Judul belum diisi'; }
        if (!$isi($d['perusahaan'] ?? '')) { $m[] = 'Nama perusahaan / mitra belum diisi'; }
        if (!empty($d['orders']) && is_array($d['orders'])) {
            foreach ($d['orders'] as $i => $o) {
                $nm = trim((string) (is_array($o) && isset($o['mitra']) ? $o['mitra'] : '')); $lb = $nm !== '' ? $nm : ('order ke-' . ($i + 1));
                $no = is_array($o) && isset($o['noPenawaran']) ? (string) $o['noPenawaran'] : '';
                if (!$isi($no) || preg_match('/\.{2,}/', $no)) { $m[] = 'Nomor surat penawaran ' . $lb . ' belum diisi'; }
                if (!$isi(is_array($o) && isset($o['tglPenawaran']) ? $o['tglPenawaran'] : '')) { $m[] = 'Tanggal surat penawaran ' . $lb . ' belum diisi'; }
            }
        } else {
            if (!$isi($d['noPenawaran'] ?? '') || preg_match('/\.{2,}/', (string) $d['noPenawaran'])) { $m[] = 'Nomor surat penawaran belum diisi'; }
            if (!$isi($d['tglPenawaran'] ?? '')) { $m[] = 'Tanggal surat penawaran belum diisi'; }
        }
        if (self::teksRte($d['dasar'] ?? '') === '') { $m[] = 'Dasar belum diisi'; }
        if (self::teksRte($d['tujuan'] ?? '') === '') { $m[] = 'Tujuan belum diisi'; }
        if (self::teksRte($d['ruang'] ?? '') === '') { $m[] = 'Ruang lingkup belum diisi'; }
        $tim = (isset($d['tim']) && is_array($d['tim'])) ? array_values($d['tim']) : array();
        if (!$tim) { $m[] = 'Tim pelaksana belum diisi'; }
        foreach ($tim as $t) {
            if (!is_array($t) || !$isi($t['nama'] ?? '')) { $m[] = 'Tim pelaksana: ada nama anggota yang belum diisi'; break; }
        }
        foreach (\PoTtd::kekurangan(\PoTtd::bersihkan(isset($d['ttd']) ? $d['ttd'] : array())) as $pesan) {
            $m[] = $pesan;
        }
        return $m;
    }

    protected function tolakInput($err) {
        $out = array('ok' => false, 'message' => $err);
        if ($this->errKirim) { $out['errors'] = $this->errKirim; }
        return $this->json($out, 422);
    }

    protected static function teksOrNull($v, $maks = 0) {
        if (is_array($v) || $v === null) { return null; }
        $t = trim((string) $v);
        if ($t === '') { return null; }
        if ($maks > 0) { $t = function_exists('mb_substr') ? mb_substr($t, 0, $maks) : substr($t, 0, $maks); }
        return $t;
    }

    protected static function tglOrNull($v) {
        $t = trim((string) $v);
        $dt = \DateTime::createFromFormat('Y-m-d', $t);
        return ($dt && $dt->format('Y-m-d') === $t) ? $t : null;
    }

    protected static function jsonKol($v) {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Validasi & rapikan input. Form mengirim seluruh isian sebagai satu JSON di 'isi_form'; di sini disimpan utuh
     * (kolom isi_form) dan dipecah ke kolom-kolom po_kegiatan. Return [pesanError|null, data].
     */
    protected function bacaInput($f3, $tglTetap = null) {
        $post = $f3->get('POST');
        $raw = (string) ($post['isi_form'] ?? '');
        if ($raw === '' || strlen($raw) > 3000000) { return array('Data PO kosong atau terlalu besar.', null); }
        $d = json_decode($raw, true);
        if (!is_array($d)) { return array('Data PO tidak valid.', null); }
        // RAB dari file Excel (sistem sama dengan PO OPTI): rujukan berkas dibersihkan; tidak valid / berkas tidak ada -> dibuang
        if (isset($d['rab']) && is_array($d['rab']) && array_key_exists('sumber', $d['rab'])) {
            $sx = class_exists('RabExcelLayanan') ? \RabExcelLayanan::bersihkan($d['rab']['sumber']) : null;
            if ($sx) { $d['rab']['sumber'] = $sx; } else { unset($d['rab']['sumber']); }
        }

        $this->errKirim = array();
        $judul = trim((string) ($post['judul_kegiatan'] ?? ''));
        $d['judul'] = $judul;
        if (((string) ($post['aksi'] ?? '')) === 'kirim') {
            $kurang = $this->kekuranganKirim($d);
            if ($kurang) {
                $this->errKirim = $kurang;
                return array('Data PO belum lengkap, semua isian wajib diisi kecuali alamat.', null);
            }
        }
        if ($judul === '') { return array('Judul wajib diisi.', null); }
        $judul = function_exists('mb_substr') ? mb_substr($judul, 0, 255) : substr($judul, 0, 255);

        // Tanggal PO = hari PO pertama kali disimpan (WIB), lalu TETAP; bulan/tahun Nomor PO = hari PO dikirim
        $tgl = ($tglTetap !== null && $tglTetap !== '') ? (string) $tglTetap : \PoSchema::hariIniWib();
        $d['tanggal'] = substr($tgl, 0, 7);
        $d['urut'] = '';
        $d['kode'] = '';

        $alamat = self::teksRte(isset($d['alamat']) ? $d['alamat'] : '') === '' ? null : trim((string) $d['alamat']);
        // beberapa order: no_penawaran = gabungan nomor tiap order, tanggal_penawaran = tanggal order pertama
        $noGab = isset($d['noPenawaran']) ? (string) $d['noPenawaran'] : ''; $tglPertama = isset($d['tglPenawaran']) ? (string) $d['tglPenawaran'] : '';
        if (!empty($d['orders']) && is_array($d['orders'])) {
            $nn = array();
            foreach ($d['orders'] as $i => $o) {
                if (!is_array($o)) { continue; }
                $t = trim((string) ($o['noPenawaran'] ?? '')); if ($t !== '') { $nn[] = $t; }
                if ($i === 0) { $tglPertama = (string) ($o['tglPenawaran'] ?? ''); }
            }
            $noGab = implode('; ', $nn);
        }
        $kolom = array(
            'isi_form'          => self::jsonKol($d),
            'nama_perusahaan'   => self::teksOrNull($d['perusahaan'] ?? '', 255),
            'no_penawaran'      => self::teksOrNull($noGab, 150),
            'tanggal_penawaran' => self::tglOrNull($tglPertama),
            'dasar'             => self::teksOrNull($d['dasar'] ?? ''),
            'tujuan'            => self::teksOrNull($d['tujuan'] ?? ''),
            'ruang_lingkup'     => self::jsonKol(array(
                'teks'     => isset($d['ruang']) ? $d['ruang'] : '',
                'silabus'  => isset($d['silabus']) ? $d['silabus'] : array(),
                'lanjut'   => (!empty($d['ruangLanjutAktif']) && isset($d['ruangLanjut'])) ? $d['ruangLanjut'] : '',
                'bahan'    => (!empty($d['show']['bahan']) && isset($d['bahan'])) ? $d['bahan'] : '',
            )),
            'tim_pelaksana'     => self::jsonKol(isset($d['tim']) ? $d['tim'] : array()),
            'rab'               => self::jsonKol(isset($d['rab']) ? $d['rab'] : array()),
            'jadwal'            => self::jsonKol(isset($d['jadwal']) ? $d['jadwal'] : array()),
            'ttd_json'          => self::jsonKol(\PoTtd::bersihkan(isset($d['ttd']) ? $d['ttd'] : array())),
        );
        return array(null, array('tanggal_po' => $tgl, 'judul' => $judul, 'alamat' => $alamat, 'kolom' => $kolom));
    }

    /**
     * POST /petunjuk-operasional/pendampingan/simpan  (AJAX, balasan JSON)
     * Nomor PO diterbitkan hanya saat Kirim, bersama pembuatan baris po_kegiatan dalam satu transaksi.
     */
    public function simpan($f3) {
        $this->requireAuth();
        if (!$this->izinPendampingan()) {
            return $this->json(array('ok' => false, 'message' => 'PO Pendampingan Teknis hanya bisa diakses Superadmin, Ketua Tim, dan Tim PO Pendampingan Teknis.'), 403);
        }
        $kendala = $this->kendalaSkema();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }

        $hasilO = $this->ordersDariInput($f3, 0);
        $errO = $hasilO[0]; $orders = $hasilO[1];
        if ($errO !== null) {
            if (!empty($hasilO[2])) { return $this->json(array('ok' => false, 'message' => 'Order ini sudah punya PO.', 'redirect' => $this->urlEdit($hasilO[2]['id'])), 409); }
            return $this->json(array('ok' => false, 'message' => $errO), 422);
        }
        $orderId = (int) $orders[0]['id'];

        list($err, $in) = $this->bacaInput($f3);
        if ($err !== null) { return $this->tolakInput($err); }
        $status = $this->statusDariAksi($f3);

        try {
            $ada = $this->cariPoOrder($orderId);
            if ($ada) {
                return $this->json(array('ok' => false, 'message' => 'Order ini sudah punya PO.', 'redirect' => $this->urlEdit($ada['id'])), 409);
            }
            \PoSchema::pastikanTabelNomor($this->db); // DDL harus di luar transaksi
            $this->db->begin();
            try {
                $nomor = ($status === 'terkirim')
                    ? \PoSchema::nomorBaru($this->db, \PoSchema::hariIniWib(), false)
                    : array('id' => null, 'detail_nomor' => null);
                $now = date('Y-m-d H:i:s');
                $poId = \PoSchema::sisipPo($this->db, array_merge($in['kolom'], array(
                    'order_id'           => $orderId,
                    'order_nomor'        => self::teksOrNull(self::nomorGabung($orders), 150),
                    'layanan'            => \PoPendampingan::LAYANAN,
                    'jenis'              => '',
                    'nomor_po'           => $nomor['detail_nomor'],
                    'id_nomor_urut'      => $nomor['id'],
                    'tanggal_po'         => $in['tanggal_po'],
                    'tanggal_dikirim'    => ($status === 'terkirim') ? \PoSchema::sekarangWib() : null,
                    'judul_kegiatan'     => $in['judul'],
                    'alamat'             => $in['alamat'],
                    'status'             => $status,
                    'created_by'         => (int) $this->getUserId(),
                    'created_at'         => $now,
                    'updated_at'         => $now,
                )));
                if ($poId <= 0) { throw new \Exception('PO gagal dibuat.'); }
                $this->simpanOrderPo($poId, $orders);
                $this->db->commit();
            } catch (\Throwable $e) {
                try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                throw $e;
            }
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] gagal menyimpan PO: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal menyimpan PO: ' . $e->getMessage()), 500);
        }

        $kirim = ($status === 'terkirim');
        if ($kirim) { PoAlurLayananController::masukReview($this->db, \PoPendampingan::LAYANAN, (int) $poId, false, (string) $nomor['detail_nomor']); }   // masuk antrean review Ketua Tim
        return $this->json(array(
            'ok'             => true,
            'message'        => $kirim ? 'PO berhasil dibuat dan dikirim.' : 'PO berhasil disimpan sebagai draft.',
            'id'             => $poId,
            'nomor'          => (string) $nomor['detail_nomor'],
            'nomor_baru'     => $nomor['detail_nomor'] !== null,
            'tanggal_po'     => $in['tanggal_po'],
            'dikirim'        => $nomor['detail_nomor'] !== null ? date('d/m/Y') : '',
            'dibuat'         => date('d/m/Y'),
            'status'         => $status,
            'redirect'       => $this->urlEdit($poId),
            'redirect_index' => $this->urlIndex($kirim ? 'terkirim' : 'draft'),
        ));
    }

    /**
     * POST /petunjuk-operasional/pendampingan/@id/update  (AJAX, balasan JSON)
     * Nomor PO yang sudah terbit TIDAK berubah; draft yang dikirim pertama kali mendapat nomor sekarang.
     */
    public function update($f3, $params) {
        $this->requireAuth();
        if (!$this->izinPendampingan()) {
            return $this->json(array('ok' => false, 'message' => 'PO Pendampingan Teknis hanya bisa diakses Superadmin, Ketua Tim, dan Tim PO Pendampingan Teknis.'), 403);
        }
        $kendala = $this->kendalaSkema();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }

        try { $po = $this->ambilPo((int) $params['id']); } catch (\Throwable $e) { $po = null; }
        if (!$po) { return $this->json(array('ok' => false, 'message' => 'PO Pendampingan Teknis tidak ditemukan.'), 404); }
        $statusLama = (string) ($po['status'] ?? 'draft');
        $revisi = PoAlurLayananController::sedangRevisi($po);   // diminta revisi (Ketua Tim / PPK BLU / Kepala Balai): isi boleh diubah lalu dikirim ulang
        $katimReview = $this->katimReview($po);   // Ketua Tim mengedit saat review: isi disimpan, status dan alur tidak berubah
        if (!in_array($statusLama, array('', 'draft'), true) && !$revisi && !$katimReview) {
            return $this->json(array('ok' => false, 'message' => $statusLama === 'terkirim'
                ? 'PO ini sudah terkirim dan tidak bisa diedit lagi. Perubahan hanya bisa lewat permintaan revisi.'
                : 'PO ini sudah berstatus "' . $statusLama . '" dan tidak bisa diubah lagi.'), 409);
        }
        if (!$this->izinEditPo($po)) {
            return $this->json(array('ok' => false, 'message' => 'Anda tidak berhak mengedit PO ini pada tahap saat ini.'), 403);
        }
        $status = ($revisi || $katimReview) ? $statusLama : $this->statusDariAksi($f3);   // revisi: status PO tidak berubah
        $kirimRevisi = $revisi && ((string) $f3->get('POST.aksi') === 'kirim');
        // revisi: semua catatan per bagian harus sudah ditandai diperbaiki sebelum dikirim ulang (perubahan tetap disimpan)
        $catatanTertahan = 0;
        $mintaDariPo = (string) ($po['minta_dari'] ?? '');
        if ($kirimRevisi && $mintaDariPo !== 'kabalai') {
            $catatanTertahan = $mintaDariPo === 'ppk'
                ? PoAlurLayananController::catatanBelumSelesai($this->db, (int) $po['id'], (int) ($po['ronde_ppk'] ?? 0), 'ppk')
                : PoAlurLayananController::catatanBelumSelesai($this->db, (int) $po['id'], (int) ($po['ronde_revisi'] ?? 0));
            if ($catatanTertahan > 0) { $kirimRevisi = false; }
        }

        $tglLama = (string) ($po['tanggal_po'] ?? '');
        $tglTetap = ($tglLama !== '' && strpos($tglLama, '0000') !== 0 && strtotime($tglLama)) ? date('Y-m-d', strtotime($tglLama)) : null;
        list($err, $in) = $this->bacaInput($f3, $tglTetap);
        if ($err !== null) { return $this->tolakInput($err); }
        // order PO: kalau form mengirim daftar order, ikuti daftar itu (tambah / hapus order); kalau tidak, tetap seperti tersimpan
        $orders = null; $dilepas = array();
        if ((string) ($f3->get('POST.order_ids') ?? '') !== '') {
            $hO = $this->ordersDariInput($f3, (int) $po['id']); $errO = $hO[0]; $orders = $hO[1];
            if ($errO !== null) { return $this->json(array('ok' => false, 'message' => $errO), 422); }
            $baru = array(); foreach ($orders as $o) { $baru[] = (int) $o['id']; }
            foreach ($this->idOrderPo($po) as $lama) { if (!in_array((int) $lama, $baru, true)) { $dilepas[] = (int) $lama; } }
        }

        if ($katimReview) {   // salinan isi PO sebelum diedit Ketua Tim (sekali saja): dasar highlight "bagian yang diubah" untuk Tim PO / PIC
            try {
                PoAlurLayananController::siapkanSkema($this->db);
                $this->db->exec("UPDATE po_kegiatan SET katim_asli = isi_form, katim_ubah_at = NOW() WHERE id = ? AND layanan = ? AND (katim_asli IS NULL OR katim_asli = '') AND isi_form IS NOT NULL", array(1 => (int) $po['id'], 2 => \PoPendampingan::LAYANAN));
            } catch (\Throwable $e) { error_log('[PO Pendampingan] gagal menyimpan salinan isi asli: ' . $e->getMessage()); }
        }

        $sudahNomor = trim((string) ($po['nomor_po'] ?? '')) !== '';
        $nomorBaru = null;
        try {
            $ubah = array_merge($in['kolom'], array(
                'tanggal_po'     => $in['tanggal_po'],
                'judul_kegiatan' => $in['judul'],
                'alamat'         => $in['alamat'],
                'status'         => $status,
                'updated_at'     => date('Y-m-d H:i:s'),
            ));
            if ($orders) {
                $ubah['order_id'] = (int) $orders[0]['id'];
                $ubah['order_nomor'] = self::teksOrNull(self::nomorGabung($orders), 150);
            }
            if (!$sudahNomor && $status === 'terkirim') {
                \PoSchema::pastikanTabelNomor($this->db); // DDL harus di luar transaksi
                $this->db->begin();
                try {
                    $nomorBaru = \PoSchema::nomorBaru($this->db, \PoSchema::hariIniWib(), false);
                    $ubah['tanggal_dikirim'] = \PoSchema::sekarangWib();
                    $ubah['nomor_po']        = $nomorBaru['detail_nomor'];
                    $ubah['id_nomor_urut']   = $nomorBaru['id'];
                    \PoSchema::ubahPo($this->db, (int) $po['id'], $ubah);
                    if ($orders) { $this->simpanOrderPo((int) $po['id'], $orders); }
                    $this->db->commit();
                } catch (\Throwable $e) {
                    try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                    throw $e;
                }
            } else {
                if ($orders) {
                    $this->db->begin();
                    try {
                        \PoSchema::ubahPo($this->db, (int) $po['id'], $ubah);
                        $this->simpanOrderPo((int) $po['id'], $orders);
                        $this->db->commit();
                    } catch (\Throwable $e) {
                        try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                        throw $e;
                    }
                } else {
                    \PoSchema::ubahPo($this->db, (int) $po['id'], $ubah);
                }
            }
            foreach ($dilepas as $idLepas) { $this->lepasKlaimOrder($idLepas); }
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] gagal memperbarui PO: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal memperbarui PO: ' . $e->getMessage()), 500);
        }
        $nomorAkhir = $nomorBaru ? $nomorBaru['detail_nomor'] : (string) ($po['nomor_po'] ?? '');
        if ($revisi) {
            if ($kirimRevisi) {
                if (PoAlurLayananController::katimMengerjakan($po)) { PoAlurLayananController::kirimKatimKePpk($this->db, $po, (int) $this->getUserId()); }   // Ketua Tim mengerjakan sendiri: langsung kembali ke PPK BLU
                else { PoAlurLayananController::masukReview($this->db, \PoPendampingan::LAYANAN, (int) $po['id'], true, $nomorAkhir); }
            }
            return $this->json(array(
                'ok'             => true,
                'tertahan'       => $catatanTertahan > 0,
                'message'        => $catatanTertahan > 0
                    ? 'Perubahan tersimpan, tetapi revisi belum dikirim: masih ' . $catatanTertahan . ' catatan yang belum ditandai sudah diperbaiki.'
                    : ($kirimRevisi ? 'Revisi PO berhasil dikirim.' : 'Perubahan PO berhasil disimpan.'),
                'id'             => (int) $po['id'],
                'nomor'          => $nomorAkhir,
                'nomor_baru'     => false,
                'tanggal_po'     => $in['tanggal_po'],
                'dikirim'        => $this->tglDikirimTeks($po),
                'status'         => $status,
                'revisi'         => true,
                'redirect_index' => $this->urlIndex('terkirim'),
            ));
        }
        if ($katimReview) {
            $jmlUbah = (int) $f3->get('POST.jml_ubah');
            if ((string) $f3->get('POST.aksi') === 'kirim' && $jmlUbah > 0 && (int) ($po['created_by'] ?? 0) > 0) {   // Kirim & Setujui: pembuat PO (PIC) dikabari ada bagian yang dibenerin Ketua Tim
                try {
                    PoAlurLayananController::kabari($this->db, array((int) $po['created_by']), (int) $po['id'], 'Ketua Tim memperbaiki isi PO',
                        'PO ' . $nomorAkhir . ': Ketua Tim memperbaiki ' . $jmlUbah . ' bagian isi PO. Bagian yang diubah ditandai kuning di dokumen.', \PoPendampingan::LAYANAN);
                } catch (\Throwable $e) { error_log('[PO Pendampingan] gagal mengabari PIC: ' . $e->getMessage()); }
            }
            return $this->json(array(
                'ok' => true, 'message' => 'Perubahan PO berhasil disimpan.', 'id' => (int) $po['id'], 'nomor' => $nomorAkhir, 'nomor_baru' => false,
                'tanggal_po' => $in['tanggal_po'], 'dikirim' => $this->tglDikirimTeks($po), 'status' => $status, 'revisi' => false, 'katim_edit' => true,
                'redirect_index' => \Base::instance()->get('BASE') . '/po-kegiatan',   // Ketua Tim kembali ke Daftar PO miliknya (halaman Daftar PO layanan hanya untuk Tim PO / Superadmin)
            ));
        }
        $kirim = ($status === 'terkirim');
        if ($status === 'terkirim') { PoAlurLayananController::masukReview($this->db, \PoPendampingan::LAYANAN, (int) $po['id'], false, $nomorAkhir); }   // draft dikirim pertama kali: masuk antrean review Ketua Tim
        return $this->json(array(
            'ok'             => true,
            'message'        => $kirim ? 'PO berhasil diperbarui dan dikirim.' : 'PO berhasil diperbarui sebagai draft.',
            'id'             => (int) $po['id'],
            'nomor'          => $nomorAkhir,
            'nomor_baru'     => $nomorBaru !== null,
            'tanggal_po'     => $in['tanggal_po'],
            'dikirim'        => $nomorBaru !== null ? date('d/m/Y') : $this->tglDikirimTeks($po),
            'status'         => $status,
            'redirect_index' => $this->urlIndex($kirim ? 'terkirim' : 'draft'),
        ));
    }

    /* ================================================================
     * KLAIM SURAT PENAWARAN dari ARSIP SURAT KELUAR sekretariat (sil2020.tb_surat_keluar)
     * Penanda SENDIRI untuk Pendampingan: dipilih_pendampingan ('N' default -> 'Y' saat diklaim), tgl_klaim_pendampingan,
     * id_user_klaim_pendampingan, id_order_klaim_pendampingan. Yang tampil di daftar: surat_penawaran='Y', dipilih_pendampingan='N',
     * dan belum dipilih untuk layanan lain (dipilih_opti / dipilih_sis_opti / dipilih_sis_pengujian / dipilih_sis_sertifikasi /
     * dipilih_kalibrasi bukan 'Y'). Satu order = satu surat; klaim ulang (Ganti) otomatis melepas klaim lama order itu.
     * Mengklaim TIDAK wajib: nomor dan tanggal surat boleh diketik sendiri.
     * ================================================================ */

    protected static $kolomKlaimSiap = false;
    protected static $kolomKlaim = array(
        'dipilih_pendampingan'        => "ENUM('Y','N') NOT NULL DEFAULT 'N'",
        'tgl_klaim_pendampingan'      => 'DATETIME NULL',
        'id_user_klaim_pendampingan'  => 'INT(11) NULL',
        'id_order_klaim_pendampingan' => 'INT(11) NULL',
    );
    /** Nama kolom penanda layanan lain yang ada di tb_surat_keluar (diisi pastikanKolomKlaim). */
    protected static $kolomLain = array();

    /** Pastikan kolom klaim Pendampingan ada di sil2020.tb_surat_keluar; return pesan kendala ('' = aman). */
    protected function pastikanKolomKlaim() {
        if (self::$kolomKlaimSiap) { return ''; }
        try {
            // kolom klaim OPTI (dipilih_opti dkk) dipakai sebagai filter; ikut dipastikan ada
            $sp = new \SuratPenawaran($this->db);
            $sp->pastikanKolomKlaimSuratKeluar();
            $ada = array();
            foreach ($this->db->exec('SHOW COLUMNS FROM sil2020.tb_surat_keluar') as $c) { $ada[] = $c['Field']; }
            $kurang = array();
            foreach (self::$kolomKlaim as $nama => $def) {
                if (in_array($nama, $ada, true)) { continue; }
                try { $this->db->exec('ALTER TABLE sil2020.tb_surat_keluar ADD COLUMN `' . $nama . '` ' . $def); }
                catch (\Throwable $e) { error_log('[PO Pendampingan] ' . $e->getMessage()); $kurang[] = 'ADD COLUMN `' . $nama . '` ' . $def; }
            }
            if ($kurang) {
                return 'Kolom klaim Pendampingan di tb_surat_keluar belum berhasil dibuat otomatis. Cek hak ALTER TABLE user MySQL, atau jalankan manual: ALTER TABLE sil2020.tb_surat_keluar ' . implode(', ', $kurang) . ';';
            }
            self::$kolomLain = array_values(array_intersect(array('dipilih_opti', 'dipilih_sis_opti', 'dipilih_sis_pengujian', 'dipilih_sis_sertifikasi', 'dipilih_kalibrasi', 'dipilih_profisiensi', 'dipilih_inspeksi', 'dipilih_po_pengujian', 'dipilih_po_sertifikasi', 'dipilih_konsultansi'), $ada));
            self::$kolomKlaimSiap = true;
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] ' . $e->getMessage());
            return 'Gagal memeriksa kolom tb_surat_keluar.';
        }
        return '';
    }

    /** Potongan SQL "surat belum dipilih layanan lain" (alias tabel $a); kolom yang belum ada di tabel dilewati. */
    protected function sqlBebasLayananLain($a = 'sk') {
        $s = '';
        foreach (self::$kolomLain as $k) { $s .= " AND COALESCE({$a}.`{$k}`, 'N') <> 'Y'"; }
        return $s;
    }

    /** Satu baris tb_surat_keluar (+ nama customer) -> bentuk untuk JSON. */
    protected function petakanSurat(array $r, $idCustomerOrder = 0, $namaMitra = '') {
        $base = \Base::instance()->get('BASE') ?: '';
        $nama = '';
        try { $nama = \Customer::formatNamaPerusahaan(isset($r['pt_cv']) ? $r['pt_cv'] : '', isset($r['nmcustomer']) ? $r['nmcustomer'] : ''); }
        catch (\Throwable $e) { $nama = trim((isset($r['nmcustomer']) ? $r['nmcustomer'] : '')); }
        if ($nama === '') { $nama = !empty($r['jabatan_surat']) ? (string) $r['jabatan_surat'] : ('Customer #' . (int) $r['id_customer']); }
        $tgl = (string) ($r['tanggal_surat'] ?? '');
        $tglOk = ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) ? date('Y-m-d', strtotime($tgl)) : '';
        $cocok = ($idCustomerOrder > 0 && (int) $r['id_customer'] === (int) $idCustomerOrder)
            || ($namaMitra !== '' && $nama !== '' && strtolower(trim($namaMitra)) === strtolower(trim($nama)));
        return array(
            'id'          => (int) $r['id_surat_keluar'],
            'no_surat'    => (string) ($r['no_surat'] ?? ''),
            'tanggal'     => $tglOk,
            'tanggal_fmt' => $tglOk !== '' ? date('d M Y', strtotime($tglOk)) : '-',
            'perihal'     => (string) ($r['perihal_surat'] ?? ''),
            'keterangan'  => (string) ($r['keterangan'] ?? ''),
            'jabatan'     => (string) ($r['jabatan_surat'] ?? ''),
            'customer'    => $nama,
            'cocok'       => $cocok,
            'berkas'      => basename((string) ($r['nama_berkas_surat_keluar'] ?? '')),
            'preview_url' => $base . '/arsip-surat-keluar/' . (int) $r['id_surat_keluar'] . '/preview',
        );
    }

    /** Surat yang sedang diklaim order ini (null = belum ada / kolom belum ada). */
    protected function suratKlaimOrder($orderId) {
        $r = $this->db->exec(
            "SELECT sk.*, c.nmcustomer, c.pt_cv FROM sil2020.tb_surat_keluar sk
             LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer
             WHERE sk.dipilih_pendampingan = 'Y' AND sk.id_order_klaim_pendampingan = ? LIMIT 1",
            array(1 => (int) $orderId)
        );
        return empty($r) ? null : $this->petakanSurat($r[0]);
    }

    /** Untuk form: klaim aktif order (null kalau belum ada atau kolom belum dibuat). */
    protected function klaimUntukView($orderId) {
        try { return $this->suratKlaimOrder($orderId); }
        catch (\Throwable $e) { return null; }
    }

    /** PO order ini masih boleh diubah klaimnya? (belum ada PO, atau PO masih draft) */
    protected function poMasihDraft($orderId) {
        try {
            $po = $this->cariPoOrder($orderId);
            return !$po || in_array((string) ($po['status'] ?? ''), array('', 'draft'), true);
        } catch (\Throwable $e) { return true; }
    }

    protected function cekAkses() {
        $this->requireAuth();
        if (!$this->izinPendampingan()) {
            $this->json(array('ok' => false, 'message' => 'PO Pendampingan Teknis hanya bisa diakses Superadmin, Ketua Tim, dan Tim PO Pendampingan Teknis.'), 403);
            return false;
        }
        return true;
    }

    /**
     * GET /petunjuk-operasional/pendampingan/surat-keluar?order=ID[&q=kata]
     * Daftar surat penawaran di arsip sekretariat yang masih bebas (dipilih_pendampingan = 'N').
     */
    public function daftarSurat($f3) {
        if (!$this->cekAkses()) { return; }
        $kendala = $this->pastikanKolomKlaim();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }

        $orderId = (int) $f3->get('GET.order');
        if ((string) $f3->get('GET.hanya_klaim') === '1') {   // form PO: cukup klaim aktif order ini (dipakai saat order ditambahkan ke PO)
            if ($orderId > 0) { $this->bersihkanKlaimYatim($orderId); }
            return $this->json(array('ok' => true, 'klaim' => $orderId > 0 ? $this->klaimUntukView($orderId) : null));
        }
        $q = trim((string) $f3->get('GET.q'));
        $idCust = 0; $namaMitra = '';
        if ($orderId > 0) {
            try { $o = \PoPendampingan::satu($this->db, $orderId); if ($o) { $idCust = (int) ($o['id_customer'] ?? 0); $namaMitra = (string) ($o['mitra'] ?? ''); } }
            catch (\Throwable $e) { error_log('[PO Pendampingan] daftarSurat order: ' . $e->getMessage()); }
        }

        $sql = "SELECT sk.*, c.nmcustomer, c.pt_cv
                FROM sil2020.tb_surat_keluar sk
                LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer
                WHERE sk.surat_penawaran = 'Y'
                  AND sk.dipilih_pendampingan = 'N'" . $this->sqlBebasLayananLain('sk');
        $args = array(); $i = 1;
        if ($q !== '') {
            $sql .= ' AND (sk.no_surat LIKE ? OR sk.perihal_surat LIKE ? OR c.nmcustomer LIKE ? OR sk.keterangan LIKE ?)';
            $like = '%' . $q . '%';
            for ($k = 0; $k < 4; $k++) { $args[$i++] = $like; }
        }
        $sql .= ' ORDER BY ' . ($idCust > 0 ? '(sk.id_customer = ' . $idCust . ') DESC, ' : '') . 'sk.tanggal_surat DESC, sk.id_surat_keluar DESC LIMIT 300';

        try { $rows = $this->db->exec($sql, $args); }
        catch (\Throwable $e) {
            error_log('[PO Pendampingan] daftarSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal membaca arsip surat keluar.'), 500);
        }
        $out = array();
        foreach ($rows as $r) { $out[] = $this->petakanSurat($r, $idCust, $namaMitra); }
        // yang cocok dengan mitra order di atas (urutan sama dipertahankan)
        usort($out, function ($a, $b) { return ((int) $b['cocok']) - ((int) $a['cocok']); });
        return $this->json(array('ok' => true, 'total' => count($out), 'data' => $out));
    }

    /**
     * POST /petunjuk-operasional/pendampingan/surat-keluar/klaim  (order_id, id_surat_keluar)
     * Klaim surat untuk order. Klaim lama order yang sama otomatis dilepas (kembali 'N').
     */
    public function klaimSurat($f3) {
        if (!$this->cekAkses()) { return; }
        $kendala = $this->pastikanKolomKlaim();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }

        $orderId = (int) $f3->get('POST.order_id');
        $idSk = (int) $f3->get('POST.id_surat_keluar');
        if ($orderId <= 0 || $idSk <= 0) { return $this->json(array('ok' => false, 'message' => 'Order atau surat belum dipilih.'), 422); }
        try { $order = \PoPendampingan::satu($this->db, $orderId); } catch (\Throwable $e) { $order = null; }
        if ($order === null) { return $this->json(array('ok' => false, 'message' => 'Order pendampingan tidak ditemukan.'), 422); }
        if (!$this->poMasihDraft($orderId)) {
            return $this->json(array('ok' => false, 'message' => 'PO order ini sudah terkirim, surat penawarannya tidak bisa diganti lagi.'), 409);
        }
        $userId = (int) ($this->getUserId() ?? 0);

        try {
            $this->db->begin();
            $r = $this->db->exec('SELECT * FROM sil2020.tb_surat_keluar WHERE id_surat_keluar = ? LIMIT 1 FOR UPDATE', array(1 => $idSk));
            if (empty($r)) { $this->db->rollback(); return $this->json(array('ok' => false, 'message' => 'Surat tidak ditemukan di arsip surat keluar.'), 404); }
            $sk = $r[0];
            if (($sk['surat_penawaran'] ?? 'N') !== 'Y') { $this->db->rollback(); return $this->json(array('ok' => false, 'message' => 'Surat yang dipilih bukan kategori Surat Penawaran.'), 422); }
            $dipakaiLain = (($sk['dipilih_pendampingan'] ?? 'N') === 'Y' && (int) ($sk['id_order_klaim_pendampingan'] ?? 0) !== $orderId);
            foreach (self::$kolomLain as $k) { if (($sk[$k] ?? 'N') === 'Y') { $dipakaiLain = true; } }
            if ($dipakaiLain) { $this->db->rollback(); return $this->json(array('ok' => false, 'message' => 'Surat ini sudah diklaim / dipilih untuk layanan atau order lain. Muat ulang daftar.'), 409); }

            // lepas klaim lama order ini (kalau Ganti)
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_pendampingan = 'N', tgl_klaim_pendampingan = NULL, id_user_klaim_pendampingan = NULL, id_order_klaim_pendampingan = NULL
                 WHERE id_order_klaim_pendampingan = ? AND id_surat_keluar <> ?",
                array(1 => $orderId, 2 => $idSk)
            );
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_pendampingan = 'Y', tgl_klaim_pendampingan = NOW(), id_user_klaim_pendampingan = ?, id_order_klaim_pendampingan = ?
                 WHERE id_surat_keluar = ?",
                array(1 => $userId > 0 ? $userId : null, 2 => $orderId, 3 => $idSk)
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            try { $this->db->rollback(); } catch (\Throwable $e2) {}
            error_log('[PO Pendampingan] klaimSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal mengklaim surat. Coba lagi.'), 500);
        }

        $surat = null;
        try { $surat = $this->suratKlaimOrder($orderId); } catch (\Throwable $e) {}
        return $this->json(array('ok' => true, 'message' => 'Surat penawaran berhasil diklaim.', 'surat' => $surat));
    }

    /** POST /petunjuk-operasional/pendampingan/surat-keluar/batal  (order_id) -- surat kembali ke daftar (dipilih_pendampingan = 'N'). */
    public function batalKlaimSurat($f3) {
        if (!$this->cekAkses()) { return; }
        $kendala = $this->pastikanKolomKlaim();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }
        $orderId = (int) $f3->get('POST.order_id');
        if ($orderId <= 0) { return $this->json(array('ok' => false, 'message' => 'Order tidak valid.'), 422); }
        if (!$this->poMasihDraft($orderId)) {
            return $this->json(array('ok' => false, 'message' => 'PO order ini sudah terkirim, klaim surat tidak bisa dibatalkan.'), 409);
        }
        try {
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_pendampingan = 'N', tgl_klaim_pendampingan = NULL, id_user_klaim_pendampingan = NULL, id_order_klaim_pendampingan = NULL
                 WHERE id_order_klaim_pendampingan = ? AND dipilih_pendampingan = 'Y'",
                array(1 => $orderId)
            );
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] batalKlaimSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal membatalkan klaim. Coba lagi.'), 500);
        }
        return $this->json(array('ok' => true, 'message' => 'Klaim dibatalkan, surat kembali ke daftar arsip.'));
    }

    public function edit($f3, $params) { return $this->tampilkan($f3, $params, false); }

    /** GET /petunjuk-operasional/pendampingan/@id/lihat -- hanya pratinjau dokumen PO (tanpa form). */
    public function lihat($f3, $params) { return $this->tampilkan($f3, $params, true); }

    /**
     * Pilihan Nama di Tim Pelaksana form PO: HANYA anggota aktif Data Master Tim Pelaksana PO layanan Pendampingan.
     * Master masih kosong -> daftar kosong (Ketua Tim yang mengisi master dulu); tidak ada cadangan "semua pegawai".
     */
    protected function setVarMaster($f3) {
        $nama = array();
        try {
            if (class_exists('MasterTimPelaksanaController')) {
                foreach (\MasterTimPelaksanaController::ambilAktif($this->db, 'pendampingan') as $r) { $nama[] = (string) $r['nama']; }
            }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] gagal baca master tim pelaksana: ' . $e->getMessage()); }
        $f3->set('master_pelaksana_json', $this->jsonHive(array_values(array_unique($nama))));
        // Pilihan Pengajar di silabus dan Tim Pengajar: pegawai aktif saja (tb_arsipuser.status = 1; yang nonaktif tidak ditampilkan). Gagal baca -> daftar kosong, pengajar tetap bisa diketik sebagai pengajar luar.
        $pegawai = array();
        try {
            foreach ($this->db->exec("SELECT nama_user FROM tb_arsipuser WHERE (status = 1 OR status = '1' OR status = 'aktif') AND nama_user IS NOT NULL AND nama_user <> '' AND nama_user <> '--Pilih--' ORDER BY nama_user ASC") as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $pegawai[] = $n; }
            }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] gagal baca pegawai: ' . $e->getMessage()); }
        $f3->set('pegawai_json', $this->jsonHive(array_values(array_unique($pegawai))));
        // Pilihan Jabatan di Tim Pelaksana: Data Master Jabatan Pelaksana PO layanan Pendampingan (aktif). Kosong -> pilihan kosong.
        $jabatan = array();
        try {
            if (class_exists('MasterTimPelaksanaController')) { $jabatan = \MasterTimPelaksanaController::ambilJabatanAktif($this->db, 'pendampingan'); }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] gagal baca master jabatan pelaksana: ' . $e->getMessage()); }
        $f3->set('jabatan_pelaksana_json', $this->jsonHive(array_values($jabatan)));
    }

    /**
     * POST /petunjuk-operasional/pendampingan/cetak-pdf -- PDF dokumen PO Pendampingan Teknis, langsung terunduh (tanpa dialog cetak browser).
     * Halaman A4 yang sudah dipaginasi di form (field html) dibuat PDF dengan Dompdf, seperti PO OPTI. Watermark DRAFT dipasang di tiap halaman
     * sampai PO Aktif (diverifikasi PPK BLU dan Kepala Balai); PO yang belum tersimpan selalu DRAFT. Nama file: "PO <nomor PO> <Judul PO>.pdf".
     */
    public function cetakPdf($f3) {
        $this->requireAuth();
        if (!($this->izinLihat() || $this->izinPendampingan())) {
            return $this->json(array('ok' => false, 'message' => 'Anda tidak berhak mengunduh PO ini.'), 403);
        }
        $html = isset($_POST['html']) ? (string) $_POST['html'] : '';
        if (trim($html) === '') { return $this->json(array('ok' => false, 'message' => 'Isi dokumen kosong.'), 422); }
        $poId = (int) (isset($_POST['po_id']) ? $_POST['po_id'] : 0);
        $po = null;
        if ($poId > 0) {
            try { $po = $this->ambilPo($poId); } catch (\Throwable $e) { $po = null; }
            if (!$po) { return $this->json(array('ok' => false, 'message' => 'PO tidak ditemukan.'), 404); }
        }
        $final = $po ? (PoAlurLayananController::keadaan($po) === 'aktif') : false;

        try {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'Times-Roman');
            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml('<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $this->cssPdf() . '</style></head><body>' . $this->bersihkanHtmlPdf($html) . '</body></html>');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            if (!$final) { $this->watermarkDraft($dompdf); }
            $pdf = $dompdf->output();
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] cetakPdf: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'PDF gagal dibuat: ' . $e->getMessage()), 500);
        }

        // nama file: PO <nomor PO> <Judul PO>.pdf
        $bersih = function ($t, $maks) {
            $t = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '-', (string) $t);
            $t = trim(preg_replace('/\s+/u', ' ', (string) $t));
            $t = preg_replace('/(\s*-\s*){2,}/u', '-', (string) $t);
            $t = trim((string) $t, " .-");
            if (function_exists('mb_substr')) { $t = mb_substr($t, 0, $maks, 'UTF-8'); } else { $t = substr($t, 0, $maks); }
            return rtrim($t, " .-");
        };
        $nomor = $bersih($po ? ($po['nomor_po'] ?? '') : '', 60);
        $judul = $bersih(isset($_POST['judul']) ? $_POST['judul'] : '', 110);
        if ($judul === '' && $po) { $judul = $bersih($po['judul_kegiatan'] ?? '', 110); }
        $nama = trim('PO ' . ($nomor !== '' ? $nomor : 'Draft') . ($judul !== '' ? ' ' . $judul : '')) . '.pdf';

        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', preg_replace('/[^\x20-\x7e]/', '_', $nama)) . '"; filename*=UTF-8\'\'' . rawurlencode($nama));
        header('Cache-Control: no-store');
        header('X-Nama-File: ' . rawurlencode($nama));
        echo $pdf;
        exit;
    }

    /** Buang tag / sumber berbahaya dari HTML kiriman form sebelum diberikan ke Dompdf (gambar hanya boleh data:image). */
    protected function bersihkanHtmlPdf($html) {
        $html = preg_replace('#<(script|style|link|iframe|object|embed|base|meta|form|input|button)\b[^>]*>.*?</\1\s*>#is', '', $html);
        $html = preg_replace('#<(script|style|link|iframe|object|embed|base|meta|form|input|button)\b[^>]*/?>#is', '', $html);
        $html = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace_callback('/<img\b[^>]*>/i', function ($m) {
            return preg_match('/\ssrc\s*=\s*["\']data:image\/(png|jpe?g|gif);base64,/i', $m[0]) ? $m[0] : '';
        }, $html);
        $html = preg_replace('/url\s*\(\s*["\']?(?!data:)[^)]*\)/i', 'none', $html);
        return $html;
    }

    /** CSS dokumen untuk Dompdf: salinan gaya dokumen di form (create.html), tanpa flex / calc / counter yang tidak didukung Dompdf. */
    protected function cssPdf() {
        return '
@page { margin: 92px 70px 90px 70px; }
body { margin: 0; font-family: "Times-Roman", serif; font-size: 12pt; line-height: 1.35; color: #000; }
.pp-page { font-family: "Times-Roman", serif; font-size: 12pt; line-height: 1.35; color: #000; page-break-after: always; }
.pp-page.pg:last-child { page-break-after: auto; }
.pp-page table { width: 100%; border-collapse: collapse; }
.pp-page td, .pp-page th { border: 1px solid #000; padding: 4px 7px; vertical-align: middle; }
.pp-page th { font-weight: 700; text-align: center; }
.pp-page .blk { margin: 0 0 12px; }
.pp-doc-title { text-align: center; font-weight: 700; text-decoration: underline; font-size: 12.5pt; margin-bottom: 0 !important; }
.pp-doc-nomor { text-align: center; font-weight: 700; text-decoration: underline; font-size: 12.5pt; margin-bottom: 22px !important; }
.pp-page table.pdf-row, .pp-page table.pdf-li { border: 0; border-collapse: collapse; }
.pp-page table.pdf-row td, .pp-page table.pdf-li td { border: 0; padding: 0; vertical-align: top; text-align: left; font-weight: inherit; }
.pp-page table.pdf-row { font-weight: 700; margin-bottom: 16px !important; }
.pp-page table.pdf-li td.pdf-lb { white-space: nowrap; }
.pp-sec { font-weight: 700; margin: 0 0 4px; }
.pp-rich { margin-left: 44px; text-align: justify; margin-bottom: 0 !important; }
.pp-rich.last { margin-bottom: 14px !important; }
.pp-page .pp-rich.blk { margin-left: 24px; }
.pp-rich p { margin: 0 0 3px; }
.pp-rt { margin-left: 24px !important; font-size: 11pt; line-height: 1.3; }
.pp-rt.last { margin-bottom: 14px !important; }
.pp-rt th, .pp-rt td { text-align: left; vertical-align: top; }
.pp-rt th { font-weight: 700; }
.pp-tim { font-size: 11pt; line-height: 1.35; }
.pp-tim td { padding: 5px 7px; vertical-align: middle; text-align: left; }
.pp-tim th { font-size: 11pt; padding: 8px 5px; }
.pp-c { text-align: center !important; }
.pp-r { text-align: right !important; }
.pp-l { text-align: left !important; }
.pp-b { font-weight: 700; }
.pp-rp { white-space: nowrap; }
.pp-ph { color: #94a3b8; }
.pp-cell { font-size: 11pt; line-height: 1.3; text-align: left; vertical-align: top !important; }
.pp-cell p, .pp-cell div { margin: 0; }
.pp-sil { font-size: 11pt; line-height: 1.3; }
.pp-sil th { padding: 7px 5px; }
.pp-sil td { vertical-align: top; }
.pp-nb td { border: 0 !important; padding: 5px 0 0 0 !important; text-align: left !important; }
.pp-blue th { background: #ddebf7; }
.pp-renc { font-size: 11pt; line-height: 1.3; }
.pp-renc th { padding: 7px 5px; }
.pp-renc td { vertical-align: top; text-align: center; }
.pp-renc td.pp-cell { text-align: left; }
.pp-renc tr.hari td { background: #f2f2f2; font-weight: 700; text-align: left; }
.pp-renc tr.brk td { background: #d9d9d9; font-weight: 700; text-align: center; vertical-align: middle; }
.pp-rab td { text-align: left; padding: 3px 7px; }
.pp-rab td.pp-c { text-align: center; }
.pp-rab td.pp-r { text-align: right; }
.pp-rab.pp-wide td { padding: 5px 8px; }
.pp-rinc { font-size: 11pt; line-height: 1.3; }
.pp-gantt { font-size: 10.5pt; }
.pp-gantt th, .pp-gantt td { text-align: center; }
.pp-gantt td.pp-l { text-align: left; }
.pp-gray { background: #bfbfbf; }
';
    }

    /** Watermark "DRAFT" besar miring di tengah setiap halaman + keterangan kecil di bawah (sama dengan PDF PO OPTI), dipasang setelah render. */
    protected function watermarkDraft($dompdf) {
        $canvas = $dompdf->getCanvas();
        $ratio = (float) $dompdf->getOptions()->getFontHeightRatio();
        if ($ratio <= 0) { $ratio = 1.0; }
        $canvas->page_script(function ($no, $total, $c, $fm) use ($ratio) {
            $tebal = $fm->getFont('Helvetica', 'bold');
            $biasa = $fm->getFont('Helvetica', 'normal');
            $w = $c->get_width();
            $h = $c->get_height();
            $teks = 'DRAFT';
            $ukuran = 120;
            $lebar = $c->get_text_width($teks, $tebal, $ukuran);
            $tinggiMentah = $c->get_font_height($tebal, $ukuran) / $ratio;
            $rad = deg2rad(45);
            $tinggiHuruf = $ukuran * 0.72;
            $sx = $w / 2 - ($lebar / 2) * cos($rad) + ($tinggiHuruf / 2) * sin($rad);
            $sy = $h / 2 - ($lebar / 2) * sin($rad) - ($tinggiHuruf / 2) * cos($rad);
            $c->set_opacity(0.16);
            $c->text($sx, $h - $sy - $tinggiMentah, $teks, $tebal, $ukuran, array(0.39, 0.45, 0.55), 0.0, 0.0, -45);
            $c->set_opacity(1.0);
            $ket = 'DOKUMEN DRAFT - belum disetujui PPK BLU dan Kepala Balai';
            $c->text(($w - $c->get_text_width($ket, $biasa, 7.5)) / 2, $h - 30, $ket, $biasa, 7.5, array(0.45, 0.5, 0.58));
        });
    }

    protected function tampilkan($f3, $params, $lihat) {
        $this->requireAuth();
        // Humas / Admin PKS: boleh MELIHAT PO (halaman lihat saja), tidak boleh mengedit
        if (!($lihat ? ($this->izinLihat() || $this->izinPendampingan() || PoPeranKatim::penggunaPo($this->getUserRole())) : $this->izinPendampingan())) {
            $this->setFlashError('PO Pendampingan Teknis hanya bisa diakses Superadmin, Ketua Tim, dan Tim PO Pendampingan Teknis.');
            $f3->reroute('/dashboard');
            return;
        }
        $this->kendalaSkema();
        $po = null;
        try { $po = $this->ambilPo((int) $params['id']); }
        catch (\Throwable $e) { error_log('[PO Pendampingan] gagal baca PO: ' . $e->getMessage()); }
        if (!$po) {
            $this->setFlashError('PO Pendampingan Teknis tidak ditemukan.');
            $f3->reroute('/petunjuk-operasional?layanan=pendampingan_teknis');
            return;
        }
        if (!$lihat && !$this->izinEditPo($po)) {
            $this->setFlashWarning(in_array((string) ($po['status'] ?? ''), array('', 'draft'), true) ? 'Anda tidak berhak mengedit PO ini.' : 'PO yang sudah terkirim tidak bisa diedit lagi. Perubahan hanya bisa lewat permintaan revisi.');
            $f3->reroute('/petunjuk-operasional/pendampingan/' . (int) $po['id'] . '/lihat');
            return;
        }

        // order-order PO ini (order yang sudah tidak terbaca tetap muncul dari data tersimpan, supaya PO tetap bisa dibuka)
        $orders = $this->orderPoUntukView($po);
        $order = $orders ? $orders[0] : array('id' => (int) $po['order_id'], 'nomor' => (string) ($po['order_nomor'] ?? ''), 'mitra' => (string) ($po['nama_perusahaan'] ?? ''),
                           'alamat' => '', 'uraian' => '', 'lokasi' => '', 'tgl_mulai' => '', 'tgl_selesai' => '', 'peserta' => 0, 'klaim' => null);

        $data = json_decode((string) ($po['isi_form'] ?? ''), true);
        $tgl = (string) ($po['tanggal_po'] ?? '');
        $poInfo = array(
            'id'         => (int) $po['id'],
            'nomor'      => (string) ($po['nomor_po'] ?? ''),
            'tanggal_po' => ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) ? date('Y-m-d', strtotime($tgl)) : '',
            'dikirim'    => $this->tglDikirimTeks($po),
            'dibuat'     => !empty($po['created_at']) && strtotime((string) $po['created_at']) ? date('d/m/Y', strtotime((string) $po['created_at'])) : '',
            'judul'      => (string) ($po['judul_kegiatan'] ?? ''),
            'status'     => (string) ($po['status'] ?? ''),
            'aktif'      => PoAlurLayananController::keadaan($po) === 'aktif',   // PO Aktif (PPK BLU + Kepala Balai sudah verifikasi): watermark DRAFT hilang
            'data'       => is_array($data) ? $data : null,
            'revisi'     => PoAlurLayananController::sedangRevisi($po),
            'catatan_revisi' => (PoAlurLayananController::sedangRevisi($po) && ($this->isSuperadmin() || !$this->isTimPendampingan() || (int) ($po['created_by'] ?? 0) <= 0 || (int) $po['created_by'] === (int) $this->getUserId())) ? PoAlurLayananController::catatanRevisiTerakhir($this->db, (int) $po['id']) : null,   // catatan revisi hanya untuk pembuat PO (anggota Tim lain tidak melihatnya)
            'katim_mengerjakan' => PoAlurLayananController::sedangRevisi($po) && PoAlurLayananController::katimMengerjakan($po),
            'katim_edit' => $this->katimReview($po),   // Ketua Tim mengedit saat review: tombol Kembali / Simpan Draft / Kirim & Setujui
            'url_daftar' => $this->katimReview($po) ? \Base::instance()->get('BASE') . '/po-kegiatan' : '',   // tujuan tombol Kembali / setelah simpan untuk Ketua Tim
            'katim_asli' => $this->isiAsliKatim($po),   // isi PO sebelum diedit Ketua Tim: dasar highlight untuk PIC
        );

        $f3->set('order_json', $this->jsonHive($order));
        $f3->set('orders_json', $this->jsonHive($orders ? $orders : array($order)));
        $f3->set('klaim_json', $this->jsonHive($order['klaim']));
        $this->setVarMaster($f3);
        $f3->set('po_json', $this->jsonHive($poInfo));
        $f3->set('mode_lihat', $lihat ? 'true' : 'false');
        $f3->set('tanggal_default', date('Y-m-d'));
        $f3->set('csrf_po', (string) ($f3->get('csrf_token') ?? ''));

        $this->render(
            'petunjuk_operasional/po_pendampingan/create.html',
            $lihat ? 'Preview PO Pendampingan Teknis' : 'Edit PO Pendampingan Teknis',
            'po_pendampingan'
        );
    }

    /* ===== Master Tim / Jabatan Pelaksana PO: pegawai atau jabatan yang belum ada di master dicatat otomatis saat dipilih di form PO (logika bersama: PoMasterTim) ===== */
    public function masterPegawai($f3) {
        if (!$this->cekAkses()) { return; }
        $r = \PoMasterTim::pegawai($this->db, 'pendampingan', (string) $f3->get('GET.q'));
        return $this->json($r[1], $r[0]);
    }
    public function masterTimTambah($f3) {
        if (!$this->cekAkses()) { return; }
        $r = \PoMasterTim::timTambah($this->db, 'pendampingan', $f3->get('POST.id_user'), (int) $this->getUserId());
        return $this->json($r[1], $r[0]);
    }
    public function masterJabatanTambah($f3) {
        if (!$this->cekAkses()) { return; }
        $r = \PoMasterTim::jabatanTambah($this->db, 'pendampingan', (string) $f3->get('POST.nama'));
        return $this->json($r[1], $r[0]);
    }
}
