<?php
namespace petunjuk_operasional;

/**
 * PoAlurLayananController -- ALUR PERSETUJUAN PO layanan SELAIN OPTI (sekarang: Pengujian; layanan lain menyusul dengan
 * menambah slug di PETA).
 *
 * Alur sama dengan PO OPTI, tanpa Humas:
 *   Tim Kerja kirim -> Ketua Tim review (setujui / minta revisi) -> Tim Mitra -> PPK BLU (verifikasi / minta revisi)
 *   -> [Kepala Balai: hanya bila akun Kepala Balai aktif + saklar "Verifikasi PO" nyala] -> PO Aktif.
 *
 * Memakai kolom po_kegiatan yang SAMA dengan PO OPTI (status_review, ronde_revisi, tervalidasi_mitra_at, ppk_status,
 * validasi_keuangan_at, dst.), tapi controller / rute / halamannya terpisah: modul PO OPTI TIDAK disentuh.
 *
 * Keadaan (diturunkan dari kolom, tidak disimpan):
 *   draft | katim (menunggu review Ketua Tim, termasuk revisi yang dikirim ulang) | perlu_revisi (dikerjakan Tim Kerja;
 *   minta_dari = katim | ppk | kabalai) | mitra | ppk | kabalai | aktif
 *
 * Rute:
 *   GET  /petunjuk-operasional/@layanan/@id/alur/state  -> JSON keadaan, tombol yang boleh dipakai pengguna ini, stepper
 *   POST /petunjuk-operasional/@layanan/@id/alur/aksi   -> aksi = setujui | minta_revisi | validasi_mitra | validasi_ppk
 *                                                          | verifikasi_kabalai | kembalikan_ppk   (+ catatan)
 *
 * Kompatibel PHP 7.2.
 */
class PoAlurLayananController extends \Controller {

    /** slug rute => nilai po_kegiatan.layanan */
    const PETA = ['pengujian' => 'pengujian'];
    const CATATAN_MAKS = 500;
    const ROLE_PPK = ['ppk_blu', 'ppk', 'pejabat'];
    const ROLE_MITRA = ['tim_mitra_industri', 'admin_order', 'tim_mitra', 'ketua_tim_mitra'];

    protected static $skemaSiap = false;

    /* ================================================================
     * SKEMA
     * ================================================================ */

    /** Kolom alur di po_kegiatan (sebagian besar sudah dibuat modul PO OPTI) + tabel jejak. Aman dipanggil berulang. */
    public static function siapkanSkema($db) {
        if (self::$skemaSiap) { return true; }
        $perlu = [
            'status_review'        => 'VARCHAR(30) NULL',
            'dikirim_at'           => 'DATETIME NULL',
            'reviewed_at'          => 'DATETIME NULL',
            'reviewed_by'          => 'INT(11) NULL',
            'disetujui_at'         => 'DATETIME NULL',
            'disetujui_by'         => 'INT(11) NULL',
            'minta_at'             => 'DATETIME NULL',
            'minta_dibaca_at'      => 'DATETIME NULL',
            'revisi_at'            => 'DATETIME NULL',
            'revisi_dibaca_at'     => 'DATETIME NULL',
            'ronde_revisi'         => 'INT(11) NOT NULL DEFAULT 0',
            'minta_dari'           => 'VARCHAR(12) NULL',
            'tervalidasi_mitra_at' => 'DATETIME NULL',
            'tervalidasi_mitra_by' => 'INT(11) NULL',
            'catatan_tim_mitra'    => 'TEXT NULL',
            'mitra_dibaca_at'      => 'DATETIME NULL',
            'ppk_status'           => 'VARCHAR(50) NULL',
            'ppk_status_at'        => 'DATETIME NULL',
            'ppk_dibaca_at'        => 'DATETIME NULL',
            'ppk_minta_at'         => 'DATETIME NULL',
            'ppk_alasan'           => 'TEXT NULL',
            'ppk_validasi_at'      => 'DATETIME NULL',
            'ppk_validasi_by'      => 'INT(11) NULL',
            'validasi_keuangan_at' => 'DATETIME NULL',
            'validasi_keuangan_by' => 'INT(11) NULL',
            'kabalai_validasi_at'  => 'DATETIME NULL',
            'kabalai_validasi_by'  => 'INT(11) NULL',
            'kabalai_alasan'       => 'TEXT NULL',
            'kabalai_alasan_at'    => 'DATETIME NULL',
        ];
        try {
            $ada = [];
            foreach ($db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) { $ada[strtolower((string) $c['Field'])] = true; }
            foreach ($perlu as $k => $def) {
                if (isset($ada[$k])) { continue; }
                try { $db->exec('ALTER TABLE po_kegiatan ADD COLUMN `' . $k . '` ' . $def); }
                catch (\Throwable $e) { error_log('[PO Alur] gagal membuat kolom ' . $k . ': ' . $e->getMessage()); }
            }
            $db->exec("CREATE TABLE IF NOT EXISTS `po_alur_log` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `po_id` INT(11) NOT NULL,
                `tahap` VARCHAR(20) NOT NULL DEFAULT '',
                `aksi` VARCHAR(30) NOT NULL DEFAULT '',
                `oleh` INT(11) NULL,
                `nama` VARCHAR(150) NULL,
                `catatan` TEXT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_po_alur_log_po` (`po_id`, `id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Catatan revisi per bagian (tabel yang sama dengan PO OPTI; baris dibedakan per po_id, jadi tidak bercampur). Hanya dibuat bila belum ada.
            $db->exec("CREATE TABLE IF NOT EXISTS `po_revisi_catatan` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `po_id` INT(11) NOT NULL,
                `tahap` VARCHAR(10) NOT NULL DEFAULT 'review',
                `bagian` VARCHAR(40) NOT NULL DEFAULT 'umum',
                `teks` TEXT NOT NULL,
                `state` VARCHAR(10) NOT NULL DEFAULT 'draf',
                `ronde` INT(11) NOT NULL DEFAULT 0,
                `dibuat_oleh` INT(11) NULL,
                `selesai_oleh` INT(11) NULL,
                `selesai_at` DATETIME NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_po_revisi_catatan_po` (`po_id`, `tahap`, `state`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal menyiapkan skema: ' . $e->getMessage());
            return false;
        }
        self::$skemaSiap = true;
        return true;
    }

    /* ================================================================
     * KEADAAN (statis: dipakai juga PoPengujianController)
     * ================================================================ */

    protected static function ada($v) {
        $v = trim((string) $v);
        return $v !== '' && strpos($v, '0000') !== 0 && strtotime($v) !== false;
    }

    /** draft | katim | perlu_revisi | mitra | ppk | kabalai | aktif */
    public static function keadaan(array $po) {
        $st = (string) ($po['status'] ?? '');
        if ($st === '' || $st === 'draft') { return 'draft'; }
        if (self::ada($po['validasi_keuangan_at'] ?? '') || $st === 'disetujui') { return 'aktif'; }
        $sr = (string) ($po['status_review'] ?? '');
        if ($sr === 'perlu_revisi') { return 'perlu_revisi'; }
        if ($sr !== 'disetujui') { return 'katim'; }   // kosong / menunggu_review / direvisi
        if (!self::ada($po['tervalidasi_mitra_at'] ?? '')) { return 'mitra'; }
        return ((string) ($po['ppk_status'] ?? '') === 'kabalai') ? 'kabalai' : 'ppk';
    }

    /** PO terkirim yang sedang diminta revisi: isinya boleh diedit pembuat lalu dikirim ulang. */
    public static function sedangRevisi(array $po) {
        return in_array((string) ($po['status'] ?? ''), ['terkirim', 'disetujui_mitra'], true)
            && (string) ($po['status_review'] ?? '') === 'perlu_revisi';
    }

    /* ================================================================
     * CATATAN REVISI PER BAGIAN (Ketua Tim -> Tim Kerja), sama seperti PO OPTI:
     *   draf (hanya Ketua Tim) -> terbuka (terkirim lewat "Minta Revisi") -> selesai (ditandai Tim Kerja)
     * ================================================================ */

    const CATATAN_BATAS = 100;

    /** Nama bagian untuk kunci dari judul dokumen (cadangan bila bagian tak dikenal). */
    public static function labelBagian($k) {
        static $p = ['umum' => 'Umum', 'dasar' => 'Dasar', 'tujuan' => 'Tujuan Kegiatan', 'lingkup' => 'Ruang Lingkup', 'alamat' => 'Alamat', 'tim' => 'Tim Pelaksana Kegiatan',
                     'rab' => 'Rencana Anggaran dan Biaya', 'estimasi' => 'Estimasi', 'jadwal' => 'Jadwal Kegiatan'];
        $k = (string) $k;
        if (isset($p[$k])) { return $p[$k]; }
        $t = ucfirst(trim(str_replace('-', ' ', preg_replace('/^lain-/', '', $k))));
        return $t !== '' ? $t : 'Bagian';
    }

    /** Jumlah catatan review per state: ['draf', 'terbuka', 'selesai', 'total']. */
    public static function hitungCatatan($db, $poId) {
        $n = ['draf' => 0, 'terbuka' => 0, 'selesai' => 0, 'total' => 0];
        try {
            foreach ($db->exec("SELECT state, COUNT(*) AS c FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'review' GROUP BY state", [1 => (int) $poId]) as $r) {
                $st = (string) $r['state'];
                if (isset($n[$st])) { $n[$st] = (int) $r['c']; }
                $n['total'] += (int) $r['c'];
            }
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal menghitung catatan: ' . $e->getMessage());
        }
        return $n;
    }

    /** Catatan yang belum ditandai diperbaiki pada putaran revisi sekarang (dipakai PoPengujianController sebelum revisi dikirim ulang). */
    public static function catatanBelumSelesai($db, $poId, $ronde) {
        try {
            $r = $db->exec("SELECT COUNT(*) AS c FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'review' AND state = 'terbuka' AND ronde = ?", [1 => (int) $poId, 2 => (int) $ronde]);
            return (int) ($r[0]['c'] ?? 0);
        } catch (\Throwable $e) { return 0; }
    }

    /** Daftar catatan. $lihatDraf = true hanya untuk Ketua Tim / Superadmin. */
    public static function daftarCatatan($db, $poId, $lihatDraf) {
        $hasil = [];
        try {
            $rows = $db->exec(
                "SELECT id, bagian, teks, state, ronde, created_at, selesai_at FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'review'" . ($lihatDraf ? '' : " AND state <> 'draf'") . " ORDER BY id ASC",
                [1 => (int) $poId]
            );
            foreach ($rows as $r) {
                $hasil[] = ['id' => (int) $r['id'], 'bagian' => (string) $r['bagian'], 'label' => self::labelBagian($r['bagian']), 'teks' => (string) $r['teks'], 'state' => (string) $r['state'],
                            'ronde' => (int) $r['ronde'], 'waktu' => (string) $r['created_at'], 'selesai_at' => (string) $r['selesai_at'], 'oleh' => 'Ketua Tim'];
            }
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal membaca catatan: ' . $e->getMessage());
        }
        return $hasil;
    }

    /** Catatan revisi terakhir (teks, siapa, kapan) untuk spanduk di form edit. */
    public static function catatanRevisiTerakhir($db, $poId) {
        try {
            self::siapkanSkema($db);
            $r = $db->exec(
                "SELECT tahap, nama, catatan, created_at FROM po_alur_log WHERE po_id = ? AND aksi = 'minta_revisi' ORDER BY id DESC LIMIT 1",
                [1 => (int) $poId]
            );
            if ($r) {
                $hasil = ['teks' => (string) $r[0]['catatan'], 'oleh' => (string) $r[0]['nama'], 'tahap' => (string) $r[0]['tahap'], 'waktu' => (string) $r[0]['created_at']];
                // catatan per bagian dari Ketua Tim untuk putaran ini (sudah terkirim, bukan draf)
                $po = $db->exec('SELECT ronde_revisi FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => (int) $poId]);
                $ronde = $po ? (int) $po[0]['ronde_revisi'] : 0;
                $hasil['daftar'] = array_values(array_filter(self::daftarCatatan($db, (int) $poId, false), function ($c) use ($ronde) { return $c['ronde'] === $ronde; }));
                return $hasil;
            }
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal membaca catatan revisi: ' . $e->getMessage());
        }
        return null;
    }

    /* ================================================================
     * HOOK DARI FORM (dipanggil PoPengujianController saat PO dikirim)
     * ================================================================ */

    /**
     * PO baru dikirim ($ulang = false) atau revisi dikirim ulang ($ulang = true): masuk antrean review Ketua Tim.
     * Tidak pernah melempar (kegagalan hanya dicatat) supaya penyimpanan PO tidak ikut gagal.
     */
    public static function masukReview($db, $layanan, $poId, $ulang, $nomor) {
        try {
            self::siapkanSkema($db);
            if ($ulang) {
                $db->exec(
                    "UPDATE po_kegiatan SET status_review = 'direvisi', revisi_at = NOW(), revisi_dibaca_at = NULL
                      WHERE id = ? AND status_review = 'perlu_revisi'",
                    [1 => (int) $poId]
                );
            } else {
                $db->exec(
                    "UPDATE po_kegiatan SET dikirim_at = NOW(), status_review = 'menunggu_review', reviewed_at = NULL, reviewed_by = NULL,
                            disetujui_at = NULL, disetujui_by = NULL, minta_dari = NULL
                      WHERE id = ? AND layanan = ?",
                    [1 => (int) $poId, 2 => (string) $layanan]
                );
            }
            self::catat($db, $poId, 'pembuat', $ulang ? 'kirim_revisi' : 'kirim', '');
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal memasukkan PO ke antrean review: ' . $e->getMessage());
        }
        self::kabari(
            $db, self::idKatim($db, (string) $layanan), (int) $poId,
            $ulang ? 'Revisi PO masuk' : 'PO baru menunggu review',
            'PO ' . $nomor . ($ulang ? ' sudah direvisi dan menunggu review ulang.' : ' baru dikirim dan menunggu review Anda.'),
            (string) $layanan
        );
    }

    /* ================================================================
     * UTILITAS
     * ================================================================ */

    protected static function nama() {
        return isset($_SESSION['nama_lengkap']) ? (string) $_SESSION['nama_lengkap'] : 'Pengguna';
    }

    public static function catat($db, $poId, $tahap, $aksi, $catatan) {
        try {
            $uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
            $db->exec(
                "INSERT INTO po_alur_log (po_id, tahap, aksi, oleh, nama, catatan, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
                [1 => (int) $poId, 2 => (string) $tahap, 3 => (string) $aksi, 4 => $uid > 0 ? $uid : null, 5 => self::nama(), 6 => (string) $catatan]
            );
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal mencatat jejak: ' . $e->getMessage());
        }
    }

    /** Lonceng + Web Push. Tautan membuka Daftar PO layanan itu. Tidak pernah melempar. */
    public static function kabari($db, array $userIds, $poId, $judul, $pesan, $layanan) {
        $link = '/po-kegiatan?divisi=' . rawurlencode((string) $layanan) . '&tab=berjalan&semua=1';
        try {
            \PoReviewController::lonceng($db, $userIds, $judul, $pesan, $link, 'info', 'bi-clipboard-check', 0, (int) $poId);
        } catch (\Throwable $e) { error_log('[PO Alur] lonceng gagal: ' . $e->getMessage()); }
        if (!class_exists('PushNotifikasi')) { return; }
        $aku = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
        $base = (string) \Base::instance()->get('BASE');
        $sudah = [];
        foreach ($userIds as $id) {
            $id = (int) $id;
            if ($id <= 0 || $id === $aku || isset($sudah[$id])) { continue; }
            $sudah[$id] = true;
            try { \PushNotifikasi::kirim($db, $id, $judul, $pesan, $base . $link, 'po-review'); } catch (\Throwable $e) {}
        }
    }

    /** Ketua Tim layanan itu: role 'ketua_tim' dengan jenis_layanan = layanan, atau role 'ketua_tim_<layanan>'. */
    public static function idKatim($db, $layanan) {
        $hasil = [];
        try {
            $rows = $db->exec(
                "SELECT id_user FROM opti_user_map WHERE is_active = 1 AND status_tampil = 'show'
                    AND ((role = 'ketua_tim' AND jenis_layanan = ?) OR role = ?)",
                [1 => (string) $layanan, 2 => 'ketua_tim_' . $layanan]
            );
            foreach ($rows as $r) { $hasil[] = (int) $r['id_user']; }
        } catch (\Throwable $e) {}
        return $hasil;
    }

    protected static function idMitra($db) {
        $hasil = [];
        try {
            $rows = $db->exec("SELECT id_user FROM opti_user_map WHERE role IN ('tim_mitra_industri','admin_order','tim_mitra','ketua_tim_mitra') AND is_active = 1 AND status_tampil = 'show'");
            foreach ($rows as $r) { $hasil[] = (int) $r['id_user']; }
        } catch (\Throwable $e) {}
        return $hasil;
    }

    protected function json($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    /* ================================================================
     * PERAN PENGGUNA
     * ================================================================ */

    protected function peranKatim($layanan) {
        $r = $this->getUserRole();
        if ($r === 'ketua_tim_' . $layanan) { return true; }
        return $r === 'ketua_tim' && strtolower((string) $this->getUserLayanan()) === $layanan;
    }

    protected function peranPembuat() {
        return $this->getUserRole() === 'tim_kerja_pengujian';
    }

    /** Peran yang dipakai pengguna ini pada alur layanan tsb. Superadmin memegang semuanya. */
    protected function peranSaya($layanan) {
        $sa = $this->isSuperadmin();
        $r = $this->getUserRole();
        return [
            'katim'   => $sa || $this->peranKatim($layanan),
            'mitra'   => $sa || in_array($r, self::ROLE_MITRA, true),
            'ppk'     => $sa || in_array($r, self::ROLE_PPK, true),
            'kabalai' => $sa || $r === 'kepala_balai',
            'pembuat' => $sa || $this->peranPembuat(),
        ];
    }

    /* ================================================================
     * MUAT PO
     * ================================================================ */

    protected function muatPo($f3, $params, &$layanan) {
        $slug = (string) ($params['layanan'] ?? '');
        if (!isset(self::PETA[$slug])) { $this->json(['ok' => false, 'pesan' => 'Alur PO untuk layanan ini belum tersedia.'], 404); return null; }
        $layanan = self::PETA[$slug];
        if (!self::siapkanSkema($this->db)) { $this->json(['ok' => false, 'pesan' => 'Kolom alur PO belum bisa disiapkan.'], 500); return null; }
        try {
            $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? AND layanan = ? LIMIT 1', [1 => (int) ($params['id'] ?? 0), 2 => $layanan]);
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal membaca PO: ' . $e->getMessage());
            $this->json(['ok' => false, 'pesan' => 'PO belum bisa dibaca.'], 500);
            return null;
        }
        if (!$r) { $this->json(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); return null; }
        return $r[0];
    }

    /* ================================================================
     * GET .../alur/state
     * ================================================================ */

    public function state($f3, $params) {
        $this->requireAuth();
        $layanan = '';
        $po = $this->muatPo($f3, $params, $layanan);
        if ($po === null) { return; }
        $this->catatBaca($po, $layanan);
        $this->json(['ok' => true] + $this->bangunState($po, $layanan));
    }

    /** Penerima tahap yang sedang berjalan membuka PO: catat waktu baca (sekali). Dipakai penanda "Belum dibuka / Dibuka ..." di Daftar PO. Superadmin hanya melihat. */
    protected function catatBaca(array $po, $layanan) {
        if ($this->isSuperadmin()) { return; }
        $k = self::keadaan($po);
        $peran = $this->peranSaya($layanan);
        $kol = '';
        if ($k === 'katim' && $peran['katim']) { $kol = ((string) ($po['status_review'] ?? '') === 'direvisi') ? 'revisi_dibaca_at' : 'reviewed_at'; }
        elseif ($k === 'perlu_revisi' && $peran['pembuat']) { $kol = 'minta_dibaca_at'; }
        elseif ($k === 'mitra' && $peran['mitra']) { $kol = 'mitra_dibaca_at'; }
        elseif ($k === 'ppk' && $peran['ppk']) { $kol = 'ppk_dibaca_at'; }
        if ($kol === '') { return; }
        try {
            $this->db->exec("UPDATE po_kegiatan SET {$kol} = NOW() WHERE id = ? AND layanan = ? AND {$kol} IS NULL", [1 => (int) $po['id'], 2 => $layanan]);
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal mencatat waktu baca: ' . $e->getMessage());
        }
    }

    protected function bangunState(array $po, $layanan) {
        $kb = \PoRevisiPpkController::kabalaiBerlaku($this->db);
        $k = self::keadaan($po);
        $peran = $this->peranSaya($layanan);
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        $boleh = [];
        $pemegang = '';
        $bisaEdit = false;
        if ($k === 'katim') {
            $pemegang = 'Ketua Tim';
            if ($peran['katim']) { $boleh = ['setujui', 'minta_revisi']; }
        } elseif ($k === 'perlu_revisi') {
            $pemegang = 'Tim Kerja';
            $bisaEdit = $peran['pembuat'];
        } elseif ($k === 'mitra') {
            $pemegang = 'Tim Mitra';
            if ($peran['mitra']) { $boleh = ['validasi_mitra']; }
        } elseif ($k === 'ppk') {
            $pemegang = 'PPK BLU';
            if ($peran['ppk']) { $boleh = ['validasi_ppk', 'minta_revisi']; }
        } elseif ($k === 'kabalai') {
            $pemegang = 'Kepala Balai';
            if ($peran['kabalai']) { $boleh = ['verifikasi_kabalai', 'kembalikan_ppk', 'minta_revisi']; }
            elseif (!$kb && $peran['ppk']) { $boleh = ['verifikasi_kabalai']; }   // saklar Kepala Balai dimatikan saat PO menunggu: PPK BLU boleh menuntaskan
        }

        // stepper
        $nama = ['Dikirim', 'Review Ketua Tim', 'Verifikasi Tim Mitra', 'Verifikasi PPK BLU'];
        if ($kb || $k === 'kabalai' || (string) ($po['ppk_status'] ?? '') === 'kabalai' || self::ada($po['kabalai_validasi_at'] ?? '')) { $nama[] = 'Verifikasi Kepala Balai'; }
        $nama[] = 'PO Aktif';
        $idx = ['draft' => 0, 'katim' => 2, 'mitra' => 3, 'ppk' => 4, 'kabalai' => 5, 'aktif' => count($nama) + 1];
        if ($k === 'perlu_revisi') { $idx['perlu_revisi'] = $mintaDari === 'ppk' ? 4 : ($mintaDari === 'kabalai' ? 5 : 2); }
        $c = $idx[$k];
        $notes = [
            'draft' => '', 'katim' => 'Menunggu review Ketua Tim.', 'perlu_revisi' => 'PO dikembalikan untuk direvisi Tim Kerja' . ($mintaDari === 'ppk' ? ' (permintaan PPK BLU).' : ($mintaDari === 'kabalai' ? ' (permintaan Kepala Balai).' : '.')),
            'mitra' => 'Disetujui Ketua Tim, menunggu verifikasi Tim Mitra.', 'ppk' => 'Menunggu verifikasi PPK BLU.',
            'kabalai' => 'Diverifikasi PPK BLU, menunggu verifikasi Kepala Balai.', 'aktif' => 'PO sudah disetujui dan aktif.',
        ];
        $label = ['draft' => 'Draft PO', 'katim' => 'Review Ketua Tim', 'perlu_revisi' => 'Perlu revisi', 'mitra' => 'Verifikasi Tim Mitra', 'ppk' => 'Verifikasi PPK BLU', 'kabalai' => 'Verifikasi Kepala Balai', 'aktif' => 'PO Aktif'];

        // timeline (Tab Alur)
        $log = [];
        try {
            $rows = $this->db->exec("SELECT tahap, aksi, nama, catatan, created_at FROM po_alur_log WHERE po_id = ? ORDER BY id ASC", [1 => (int) $po['id']]);
            foreach ($rows as $r) { $log[] = $r; }
        } catch (\Throwable $e) {}
        $teksAksi = [
            'kirim' => 'PO dikirim', 'kirim_revisi' => 'Revisi dikirim ulang', 'setujui' => 'Disetujui Ketua Tim', 'minta_revisi' => 'Diminta revisi',
            'validasi_mitra' => 'Diverifikasi Tim Mitra', 'validasi_ppk' => 'Diverifikasi PPK BLU', 'verifikasi_kabalai' => 'Diverifikasi Kepala Balai',
            'kembalikan_ppk' => 'Dikembalikan Kepala Balai ke PPK BLU',
        ];
        $tahapNama = ['katim' => 'Ketua Tim', 'ppk' => 'PPK BLU', 'kabalai' => 'Kepala Balai', 'mitra' => 'Tim Mitra', 'pembuat' => 'Tim Kerja'];
        $riwayat = [];
        foreach ($log as $r) {
            $t = isset($teksAksi[$r['aksi']]) ? $teksAksi[$r['aksi']] : (string) $r['aksi'];
            if ($r['aksi'] === 'minta_revisi') { $t = 'Diminta revisi oleh ' . (isset($tahapNama[$r['tahap']]) ? $tahapNama[$r['tahap']] : $r['tahap']); }
            $riwayat[] = ['pesan' => $t . ($r['nama'] !== '' && $r['nama'] !== null ? ' (' . $r['nama'] . ')' : '') . ((string) $r['catatan'] !== '' ? ': ' . $r['catatan'] : ''), 'waktu' => (string) $r['created_at']];
        }

        $sah = function ($v) { return self::ada($v) ? date('Y-m-d H:i:s', strtotime((string) $v)) : ''; };
        $ronde = (int) ($po['ronde_revisi'] ?? 0);
        $langkah = [];
        $langkah[] = ['a' => 'PO disusun', 'b' => 'Tim Kerja', 't' => $sah($po['created_at'] ?? ''), 'done' => true];
        $langkah[] = ['a' => $k === 'draft' ? 'Kirim PO' : 'PO dikirim', 'b' => 'Tim Kerja', 't' => $k === 'draft' ? '' : $sah(!empty($po['dikirim_at']) ? $po['dikirim_at'] : ($po['tanggal_dikirim'] ?? '')), 'done' => $k !== 'draft'];
        if ($k === 'perlu_revisi') {
            $ct = self::catatanRevisiTerakhir($this->db, (int) $po['id']);
            $langkah[] = ['a' => 'Diminta revisi' . ($ronde ? ' (putaran ' . $ronde . ')' : ''), 'b' => $mintaDari === 'ppk' ? 'PPK BLU' : ($mintaDari === 'kabalai' ? 'Kepala Balai' : 'Ketua Tim'), 't' => $sah($po['minta_at'] ?? ''), 'done' => true, 'rev' => true, 'cat' => $ct ? $ct['teks'] : ''];
            $langkah[] = ['a' => 'Perbaikan dan kirim revisi', 'b' => 'Tim Kerja', 't' => '', 'done' => false];
        }
        $doneKatim = in_array($k, ['mitra', 'ppk', 'kabalai', 'aktif'], true) || ($k === 'perlu_revisi' && in_array($mintaDari, ['ppk', 'kabalai'], true));
        $langkah[] = ['a' => 'Review dan keputusan', 'b' => 'Ketua Tim', 't' => $sah($po['disetujui_at'] ?? ''), 'done' => $doneKatim];
        $langkah[] = ['a' => 'Verifikasi', 'b' => 'Tim Mitra', 't' => $sah($po['tervalidasi_mitra_at'] ?? ''), 'done' => self::ada($po['tervalidasi_mitra_at'] ?? '')];
        $langkah[] = ['a' => 'Verifikasi', 'b' => 'PPK BLU', 't' => $sah($po['ppk_validasi_at'] ?? ''), 'done' => self::ada($po['ppk_validasi_at'] ?? '') && in_array($k, ['kabalai', 'aktif'], true)];
        if (count($nama) === 6) {
            $langkah[] = ['a' => 'Verifikasi', 'b' => 'Kepala Balai', 't' => $sah($po['kabalai_validasi_at'] ?? ''), 'done' => $k === 'aktif' && self::ada($po['kabalai_validasi_at'] ?? '')];
        }
        $langkah[] = ['a' => 'PO Aktif', 'b' => 'Pengerjaan lab dimulai', 't' => $sah($po['validasi_keuangan_at'] ?? ''), 'done' => $k === 'aktif'];

        $catatan = null;
        if ($k === 'perlu_revisi') { $catatan = self::catatanRevisiTerakhir($this->db, (int) $po['id']); }
        elseif ($k === 'mitra' || $k === 'ppk' || $k === 'kabalai' || $k === 'aktif') {
            if ((string) ($po['kabalai_alasan'] ?? '') !== '' && $k === 'ppk') { $catatan = ['teks' => (string) $po['kabalai_alasan'], 'oleh' => 'Kepala Balai', 'tahap' => 'kabalai', 'waktu' => (string) $po['kabalai_alasan_at']]; }
        }
        // catatan revisi per bagian: draf hanya terlihat Ketua Tim / Superadmin
        $daftarCat = self::daftarCatatan($this->db, (int) $po['id'], $peran['katim']);
        $hitCat = self::hitungCatatan($this->db, (int) $po['id']);
        $statusRev = (string) ($po['status_review'] ?? '');
        $izinCat = [
            'tambah'  => $k === 'katim' && $peran['katim'],                                     // Ketua Tim menambah / mengubah / menghapus draf
            'selesai' => $k === 'perlu_revisi' && $mintaDari !== 'ppk' && $mintaDari !== 'kabalai' && $peran['pembuat'],   // Tim Kerja menandai diperbaiki
            'buka'    => $k === 'katim' && $statusRev === 'direvisi' && $peran['katim'],        // Ketua Tim membuka kembali catatan yang ditandai selesai
        ];
        return [
            'keadaan'   => $k,
            'catatan_daftar' => $daftarCat,
            'catatan_hitung' => $hitCat,
            'catatan_izin'   => $izinCat,
            'ronde'     => $ronde,
            'label'     => $label[$k],
            'pemegang'  => $pemegang,
            'minta_dari' => $mintaDari,
            'kabalai_berlaku' => $kb,
            'boleh'     => $boleh,
            'bisa_edit' => $bisaEdit,
            'url_edit'  => \Base::instance()->get('BASE') . '/petunjuk-operasional/' . $layanan . '/' . (int) $po['id'] . '/edit',
            'catatan'   => $catatan,
            'stepper'   => ['langkah' => $nama, 'c' => $c, 'note' => $notes[$k]],
            'p'         => [
                'keadaan' => $k, 'ronde' => $ronde, 'dibuat_at' => $sah($po['created_at'] ?? ''), 'langkah' => $langkah,
                'posisi' => $k === 'aktif' ? 'Alur selesai' : ($k === 'draft' ? 'Draft' : $pemegang), 'ket' => $notes[$k], 'riwayat' => $riwayat,
            ],
        ];
    }

    /* ================================================================
     * POST .../alur/catatan   (aksi: tambah | ubah | hapus | selesai | batalselesai | buka | batalbuka)
     * ================================================================ */

    public function catatan($f3, $params) {
        $this->requireAuth();
        $layanan = '';
        $po = $this->muatPo($f3, $params, $layanan);
        if ($po === null) { return; }
        $peran = $this->peranSaya($layanan);
        $k = self::keadaan($po);
        $id = (int) $po['id'];
        $uid = (int) $this->getUserId();
        $aksi = (string) $f3->get('POST.aksi');
        $ronde = (int) ($po['ronde_revisi'] ?? 0);
        $statusRev = (string) ($po['status_review'] ?? '');
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        $katimBisa = $k === 'katim' && $peran['katim'];
        $cid = (int) $f3->get('POST.id');
        $pesan = '';
        $cut = function ($t, $n) { $t = trim((string) $t); return function_exists('mb_substr') ? mb_substr($t, 0, $n, 'UTF-8') : substr($t, 0, $n); };

        try {
            if ($aksi === 'tambah') {
                if (!$katimBisa) { $this->json(['ok' => false, 'pesan' => 'Catatan hanya bisa ditambah Ketua Tim saat PO menunggu review.'], 403); return; }
                $bagian = strtolower(trim((string) $f3->get('POST.bagian')));
                if ($bagian === '') { $bagian = 'umum'; }
                if (!preg_match('/^[a-z0-9_-]{1,40}$/', $bagian)) { $this->json(['ok' => false, 'pesan' => 'Bagian tidak dikenal.'], 422); return; }
                $teks = $cut($f3->get('POST.teks'), 500);
                if ($teks === '') { $this->json(['ok' => false, 'pesan' => 'Isi catatan wajib diisi.'], 422); return; }
                $h = self::hitungCatatan($this->db, $id);
                if ($h['total'] >= self::CATATAN_BATAS) { $this->json(['ok' => false, 'pesan' => 'Jumlah catatan pada PO ini sudah mencapai batas.'], 422); return; }
                $this->db->exec("INSERT INTO po_revisi_catatan (po_id, tahap, bagian, teks, state, ronde, dibuat_oleh, created_at) VALUES (?, 'review', ?, ?, 'draf', 0, ?, NOW())", [1 => $id, 2 => $bagian, 3 => $teks, 4 => $uid]);
                $pesan = 'Catatan disimpan sebagai draf.';
            } elseif ($aksi === 'ubah' || $aksi === 'hapus') {
                if (!$katimBisa) { $this->json(['ok' => false, 'pesan' => 'Catatan hanya bisa diubah Ketua Tim saat PO menunggu review.'], 403); return; }
                if ($aksi === 'ubah') {
                    $teks = $cut($f3->get('POST.teks'), 500);
                    if ($teks === '') { $this->json(['ok' => false, 'pesan' => 'Isi catatan wajib diisi.'], 422); return; }
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET teks = ? WHERE id = ? AND po_id = ? AND tahap = 'review' AND state = 'draf'", [1 => $teks, 2 => $cid, 3 => $id]);
                    $pesan = 'Catatan diubah.';
                } else {
                    $n = $this->db->exec("DELETE FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = 'review' AND state = 'draf'", [1 => $cid, 2 => $id]);
                    $pesan = 'Catatan dihapus.';
                }
                if ((int) $n === 0) { $this->json(['ok' => false, 'pesan' => 'Hanya catatan draf yang bisa diubah atau dihapus.'], 409); return; }
            } elseif ($aksi === 'selesai' || $aksi === 'batalselesai') {
                if (!($k === 'perlu_revisi' && $peran['pembuat'] && $mintaDari !== 'ppk' && $mintaDari !== 'kabalai')) { $this->json(['ok' => false, 'pesan' => 'Catatan hanya bisa ditandai oleh Tim Kerja saat PO diminta revisi.'], 403); return; }
                if ($aksi === 'selesai') {
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET state = 'selesai', selesai_oleh = ?, selesai_at = NOW() WHERE id = ? AND po_id = ? AND tahap = 'review' AND state = 'terbuka' AND ronde = ?", [1 => $uid, 2 => $cid, 3 => $id, 4 => $ronde]);
                    $pesan = 'Ditandai sudah diperbaiki.';
                } else {
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET state = 'terbuka', selesai_oleh = NULL, selesai_at = NULL WHERE id = ? AND po_id = ? AND tahap = 'review' AND state = 'selesai' AND ronde = ?", [1 => $cid, 2 => $id, 3 => $ronde]);
                    $pesan = 'Tanda diperbaiki dibatalkan.';
                }
                if ((int) $n === 0) { $this->json(['ok' => false, 'pesan' => 'Catatan tidak ditemukan atau statusnya sudah berubah. Muat ulang.'], 409); return; }
            } elseif ($aksi === 'buka' || $aksi === 'batalbuka') {
                if (!($katimBisa && $statusRev === 'direvisi')) { $this->json(['ok' => false, 'pesan' => 'Catatan hanya bisa dibuka lagi Ketua Tim setelah revisi dikirim ulang.'], 403); return; }
                if ($aksi === 'buka') {
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET state = 'terbuka' WHERE id = ? AND po_id = ? AND tahap = 'review' AND state = 'selesai' AND ronde = ?", [1 => $cid, 2 => $id, 3 => $ronde]);
                    $pesan = 'Catatan dibuka lagi. Kirim lewat Minta Revisi.';
                } else {
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET state = 'selesai' WHERE id = ? AND po_id = ? AND tahap = 'review' AND state = 'terbuka' AND ronde = ? AND selesai_at IS NOT NULL", [1 => $cid, 2 => $id, 3 => $ronde]);
                    $pesan = 'Catatan dikembalikan ke status sudah diperbaiki.';
                }
                if ((int) $n === 0) { $this->json(['ok' => false, 'pesan' => 'Catatan tidak ditemukan atau statusnya sudah berubah. Muat ulang.'], 409); return; }
            } else {
                $this->json(['ok' => false, 'pesan' => 'Aksi catatan tidak dikenal.'], 422);
                return;
            }
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal memproses catatan ' . $aksi . ': ' . $e->getMessage());
            $this->json(['ok' => false, 'pesan' => 'Gagal menyimpan catatan. Coba lagi.'], 500);
            return;
        }
        $po2 = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => $id]);
        $this->json(['ok' => true, 'pesan' => $pesan, 'state' => $po2 ? $this->bangunState($po2[0], $layanan) : []]);
    }

    /* ================================================================
     * POST .../alur/aksi
     * ================================================================ */

    public function aksi($f3, $params) {
        $this->requireAuth();
        $layanan = '';
        $po = $this->muatPo($f3, $params, $layanan);
        if ($po === null) { return; }
        $aksi = (string) $f3->get('POST.aksi');
        $catatan = trim((string) $f3->get('POST.catatan'));
        $catatan = function_exists('mb_substr') ? mb_substr($catatan, 0, self::CATATAN_MAKS, 'UTF-8') : substr($catatan, 0, self::CATATAN_MAKS);

        $st = $this->bangunState($po, $layanan);
        if (!in_array($aksi, $st['boleh'], true)) {
            $this->json(['ok' => false, 'pesan' => $st['boleh'] ? 'Aksi ini tidak tersedia pada tahap PO saat ini.' : 'Anda tidak berhak memproses PO pada tahap ini, atau tahapnya sudah berubah. Muat ulang halaman.'], 403);
            return;
        }
        $k = $st['keadaan'];
        $uid = (int) $this->getUserId();
        $id = (int) $po['id'];
        $nomor = (string) ($po['nomor_po'] ?? '');
        $kb = (bool) $st['kabalai_berlaku'];
        $pembuat = [(int) ($po['created_by'] ?? 0)];
        $idKatim = self::idKatim($this->db, $layanan);
        $pesanOk = '';
        $diubah = 0;
        $tahapLog = 'katim';

        try {
            if ($aksi === 'minta_revisi') {
                // Ketua Tim: catatan per bagian (draf / dibuka lagi) sudah cukup; kolom catatan umum boleh kosong bila ada catatan per bagian
                $hCat = $k === 'katim' ? self::hitungCatatan($this->db, $id) : ['draf' => 0, 'terbuka' => 0];
                $adaCatBagian = ($hCat['draf'] + $hCat['terbuka']) > 0;
                if ($catatan === '' && !$adaCatBagian) { $this->json(['ok' => false, 'pesan' => $k === 'katim' ? 'Tambahkan catatan di bagian yang perlu diperbaiki, atau isi catatan umum.' : 'Catatan revisi wajib diisi.'], 422); return; }
                $ronde = (int) ($po['ronde_revisi'] ?? 0) + 1;
                if ($k === 'katim') {
                    $tahapLog = 'katim';
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET status_review = 'perlu_revisi', ronde_revisi = ?, minta_at = NOW(), minta_dibaca_at = NULL, minta_dari = 'katim',
                                reviewed_at = COALESCE(reviewed_at, NOW()), reviewed_by = COALESCE(reviewed_by, ?)
                          WHERE id = ? AND layanan = ? AND status IN ('terkirim', 'disetujui_mitra') AND validasi_keuangan_at IS NULL AND (status_review IS NULL OR status_review IN ('', 'menunggu_review', 'direvisi'))",
                        [1 => $ronde, 2 => $uid, 3 => $id, 4 => $layanan]
                    );
                } elseif ($k === 'ppk') {
                    $tahapLog = 'ppk';
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET status_review = 'perlu_revisi', ronde_revisi = ?, minta_at = NOW(), minta_dibaca_at = NULL, minta_dari = 'ppk',
                                ppk_minta_at = NOW(), ppk_alasan = ?
                          WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL
                            AND (ppk_status IS NULL OR ppk_status = '')",
                        [1 => $ronde, 2 => $catatan, 3 => $id, 4 => $layanan]
                    );
                } else {   // kabalai
                    $tahapLog = 'kabalai';
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET status_review = 'perlu_revisi', ronde_revisi = ?, minta_at = NOW(), minta_dibaca_at = NULL, minta_dari = 'kabalai',
                                ppk_minta_at = NOW(), ppk_alasan = ?
                          WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL AND ppk_status = 'kabalai'",
                        [1 => $ronde, 2 => $catatan, 3 => $id, 4 => $layanan]
                    );
                }
                $pesanOk = 'Permintaan revisi dikirim ke Tim Kerja.';
                if ($diubah && $k === 'katim') {
                    // catatan umum (kolom teks) jadi satu catatan bagian "Umum"; semua draf + catatan yang dibuka lagi dikirim bersama pada putaran ini
                    if ($catatan !== '') {
                        $this->db->exec("INSERT INTO po_revisi_catatan (po_id, tahap, bagian, teks, state, ronde, dibuat_oleh, created_at) VALUES (?, 'review', 'umum', ?, 'draf', 0, ?, NOW())", [1 => $id, 2 => $catatan, 3 => $uid]);
                    }
                    $this->db->exec("UPDATE po_revisi_catatan SET state = 'terbuka', ronde = ? WHERE po_id = ? AND tahap = 'review' AND state IN ('draf', 'terbuka')", [1 => $ronde, 2 => $id]);
                    $kirim = self::daftarCatatan($this->db, $id, true);
                    $kirim = array_values(array_filter($kirim, function ($c) use ($ronde) { return $c['ronde'] === $ronde && $c['state'] === 'terbuka'; }));
                    $bag = [];
                    foreach ($kirim as $c) { $bag[$c['label']] = true; }
                    if (!(count($kirim) === 1 && $kirim[0]['bagian'] === 'umum' && $catatan !== '')) {   // hanya catatan umum: teksnya dipakai apa adanya di riwayat
                        $catatan = count($kirim) . ' catatan (' . implode(', ', array_slice(array_keys($bag), 0, 6)) . (count($bag) > 6 ? ', dll' : '') . ')';
                    }
                }
                if ($diubah) {
                    self::catat($this->db, $id, $tahapLog, 'minta_revisi', $catatan);
                    self::kabari($this->db, $pembuat, $id, 'Permintaan revisi PO', 'PO ' . $nomor . ': ada catatan revisi dari ' . ($tahapLog === 'ppk' ? 'PPK BLU' : ($tahapLog === 'kabalai' ? 'Kepala Balai' : 'Ketua Tim')) . '.', $layanan);
                }
            } elseif ($aksi === 'setujui') {
                $hCat = self::hitungCatatan($this->db, $id);
                if ($hCat['terbuka'] > 0) {
                    $this->json(['ok' => false, 'pesan' => 'Masih ada ' . $hCat['terbuka'] . ' catatan yang dibuka lagi. Kirim sebagai Minta Revisi, atau tandai catatan itu selesai dulu.'], 422);
                    return;
                }
                if ($hCat['draf'] > 0 && (string) $f3->get('POST.buang_draf') !== '1') {
                    $this->json(['ok' => false, 'perlu_konfirmasi_draf' => $hCat['draf'], 'pesan' => 'Ada ' . $hCat['draf'] . ' catatan draf yang belum dikirim. Jika PO disetujui, draf itu dibuang.'], 409);
                    return;
                }
                // PO hasil revisi permintaan PPK BLU / Kepala Balai: setelah Ketua Tim setuju, langsung kembali ke peminta (Tim Mitra tidak mengulang)
                $kembali = (string) ($po['minta_dari'] ?? '');
                $sudahMitra = self::ada($po['tervalidasi_mitra_at'] ?? '');
                $ekstra = '';
                if ($sudahMitra && $kembali === 'kabalai') { $ekstra = ", ppk_status = 'kabalai', ppk_status_at = NOW(), ppk_dibaca_at = NULL"; }
                elseif ($sudahMitra && $kembali === 'ppk') { $ekstra = ", ppk_status = NULL, ppk_status_at = NOW(), ppk_dibaca_at = NULL"; }
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET status_review = 'disetujui', disetujui_at = NOW(), disetujui_by = ?, minta_dari = NULL, mitra_dibaca_at = NULL,
                            reviewed_at = COALESCE(reviewed_at, NOW()), reviewed_by = COALESCE(reviewed_by, ?)" . $ekstra . "
                      WHERE id = ? AND layanan = ? AND status IN ('terkirim', 'disetujui_mitra') AND validasi_keuangan_at IS NULL
                        AND (status_review IS NULL OR status_review IN ('', 'menunggu_review', 'direvisi'))",
                    [1 => $uid, 2 => $uid, 3 => $id, 4 => $layanan]
                );
                if ($diubah && $hCat['draf'] > 0) {
                    try { $this->db->exec("DELETE FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'review' AND state = 'draf'", [1 => $id]); }
                    catch (\Throwable $e) { error_log('[PO Alur] gagal membuang draf catatan: ' . $e->getMessage()); }
                }
                $pesanOk = $sudahMitra ? 'PO disetujui dan dikembalikan ke ' . ($kembali === 'kabalai' ? 'Kepala Balai' : 'PPK BLU') . '.' : 'PO disetujui dan diteruskan ke Tim Mitra.';
                if ($diubah) {
                    self::catat($this->db, $id, 'katim', 'setujui', '');
                    self::kabari($this->db, $pembuat, $id, 'PO disetujui Ketua Tim', 'PO ' . $nomor . ' disetujui Ketua Tim.', $layanan);
                    if (!$sudahMitra) { self::kabari($this->db, self::idMitra($this->db), $id, 'PO menunggu verifikasi Tim Mitra', 'PO ' . $nomor . ' disetujui Ketua Tim dan menunggu verifikasi Anda.', $layanan); }
                    elseif ($kembali === 'kabalai') { self::kabari($this->db, \PoRevisiPpkController::idKabalai($this->db), $id, 'PO menunggu verifikasi Kepala Balai', 'PO ' . $nomor . ' sudah direvisi dan menunggu verifikasi Anda.', $layanan); }
                    else { self::kabari($this->db, \PoRevisiPpkController::idPpk($this->db), $id, 'PO menunggu verifikasi PPK BLU', 'PO ' . $nomor . ' sudah direvisi dan menunggu verifikasi Anda.', $layanan); }
                }
            } elseif ($aksi === 'validasi_mitra') {
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET status = 'disetujui_mitra', tervalidasi_mitra_at = NOW(), tervalidasi_mitra_by = ?, catatan_tim_mitra = ?,
                            ppk_status = NULL, ppk_dibaca_at = NULL
                      WHERE id = ? AND layanan = ? AND status = 'terkirim' AND status_review = 'disetujui' AND tervalidasi_mitra_at IS NULL",
                    [1 => $uid, 2 => $catatan, 3 => $id, 4 => $layanan]
                );
                $pesanOk = 'PO diverifikasi dan diteruskan ke PPK BLU.';
                if ($diubah) {
                    self::catat($this->db, $id, 'mitra', 'validasi_mitra', $catatan);
                    self::kabari($this->db, \PoRevisiPpkController::idPpk($this->db), $id, 'PO menunggu verifikasi PPK BLU', 'PO ' . $nomor . ' sudah diverifikasi Tim Mitra dan menunggu verifikasi Anda.', $layanan);
                    self::kabari($this->db, array_merge($pembuat, $idKatim), $id, 'PO diverifikasi Tim Mitra', 'PO ' . $nomor . ' diverifikasi Tim Mitra dan diteruskan ke PPK BLU.', $layanan);
                }
            } elseif ($aksi === 'validasi_ppk') {
                if ($kb) {
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET ppk_status = 'kabalai', ppk_status_at = NOW(), ppk_dibaca_at = NULL, ppk_validasi_at = NOW(), ppk_validasi_by = ?
                          WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL
                            AND (ppk_status IS NULL OR ppk_status = '')",
                        [1 => $uid, 2 => $id, 3 => $layanan]
                    );
                    $pesanOk = 'PO diverifikasi dan diteruskan ke Kepala Balai.';
                } else {
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET status = 'disetujui', ppk_validasi_at = NOW(), ppk_validasi_by = ?, validasi_keuangan_at = NOW(), validasi_keuangan_by = ?
                          WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL
                            AND (ppk_status IS NULL OR ppk_status = '')",
                        [1 => $uid, 2 => $uid, 3 => $id, 4 => $layanan]
                    );
                    $pesanOk = 'PO diverifikasi. PO sekarang Aktif.';
                }
                if ($diubah) {
                    self::catat($this->db, $id, 'ppk', 'validasi_ppk', '');
                    if ($kb) {
                        self::kabari($this->db, \PoRevisiPpkController::idKabalai($this->db), $id, 'PO menunggu verifikasi Kepala Balai', 'PO ' . $nomor . ' sudah diverifikasi PPK BLU dan menunggu verifikasi Anda.', $layanan);
                    } else {
                        self::kabari($this->db, array_merge($pembuat, $idKatim), $id, 'PO Aktif', 'PO ' . $nomor . ' sudah disetujui PPK BLU dan sekarang Aktif.', $layanan);
                    }
                }
            } elseif ($aksi === 'verifikasi_kabalai') {
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET status = 'disetujui', validasi_keuangan_at = NOW(), validasi_keuangan_by = COALESCE(ppk_validasi_by, ?),
                            kabalai_validasi_at = NOW(), kabalai_validasi_by = ?
                      WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL AND ppk_status = 'kabalai'",
                    [1 => $uid, 2 => $uid, 3 => $id, 4 => $layanan]
                );
                $pesanOk = 'PO diverifikasi. PO sekarang Aktif.';
                if ($diubah) {
                    self::catat($this->db, $id, 'kabalai', 'verifikasi_kabalai', '');
                    self::kabari($this->db, array_merge($pembuat, $idKatim, \PoRevisiPpkController::idPpk($this->db)), $id, 'PO Aktif', 'PO ' . $nomor . ' sudah diverifikasi Kepala Balai dan sekarang Aktif.', $layanan);
                }
            } elseif ($aksi === 'kembalikan_ppk') {
                if ($catatan === '') { $this->json(['ok' => false, 'pesan' => 'Alasan pengembalian wajib diisi.'], 422); return; }
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET ppk_status = NULL, ppk_status_at = NOW(), ppk_dibaca_at = NULL, kabalai_alasan = ?, kabalai_alasan_at = NOW()
                      WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL AND ppk_status = 'kabalai'",
                    [1 => $catatan, 2 => $id, 3 => $layanan]
                );
                $pesanOk = 'PO dikembalikan ke PPK BLU.';
                if ($diubah) {
                    self::catat($this->db, $id, 'kabalai', 'kembalikan_ppk', $catatan);
                    self::kabari($this->db, \PoRevisiPpkController::idPpk($this->db), $id, 'PO dikembalikan Kepala Balai', 'PO ' . $nomor . ' dikembalikan Kepala Balai: ' . $catatan, $layanan);
                }
            }
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal memproses aksi ' . $aksi . ': ' . $e->getMessage());
            $this->json(['ok' => false, 'pesan' => 'Gagal menyimpan. Coba lagi.'], 500);
            return;
        }
        if ((int) $diubah === 0) {
            $this->json(['ok' => false, 'pesan' => 'Status PO sudah berubah (mungkin sudah diproses orang lain). Muat ulang halaman.'], 409);
            return;
        }
        // keadaan terbaru untuk disegarkan di panel
        $po2 = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => $id]);
        $baru = $po2 ? $this->bangunState($po2[0], $layanan) : [];
        $this->json(['ok' => true, 'pesan' => $pesanOk, 'state' => $baru, 'status' => $po2 ? (string) $po2[0]['status'] : '']);
    }
}
