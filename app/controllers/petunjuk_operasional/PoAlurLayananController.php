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
 *   minta_dari = katim | ppk | kabalai) | mitra | ppk | ppk_minta | kabalai | aktif
 *
 * Revisi PPK BLU (sama seperti PO OPTI): PPK BLU memberi catatan per bagian (tahap 'ppk') -> ppk_status 'minta' (keadaan ppk_minta,
 * di meja Ketua Tim) -> Ketua Tim memilih Disposisikan ke pembuat PO (ppk_status 'ketupel_kerja') atau Kerjakan sendiri
 * (ppk_status 'katim_kerja'); keduanya memakai status_review 'perlu_revisi' + minta_dari 'ppk' supaya form edit yang ada tetap dipakai.
 * Pembuat PO mengirim ulang -> review Ketua Tim -> kembali ke PPK BLU; Ketua Tim yang mengerjakan sendiri langsung kembali ke PPK BLU.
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
    const PETA = ['pengujian' => 'pengujian', 'kalibrasi' => 'kalibrasi', 'sertifikasi' => 'sertifikasi', 'pendampingan' => 'pendampingan_teknis', 'pendampingan_teknis' => 'pendampingan_teknis', 'uji-profisiensi' => 'uji_profesiensi', 'uji_profesiensi' => 'uji_profesiensi', 'inspeksi' => 'inspeksi', 'konsultansi' => 'konsultansi'];   // Uji Profisiensi: slug rute 'uji-profisiensi', nilai po_kegiatan.layanan 'uji_profesiensi'. // Pendampingan Teknis: slug rute 'pendampingan' (halaman PO) atau 'pendampingan_teknis' (slide Daftar PO); nilai po_kegiatan.layanan 'pendampingan_teknis'   // Sertifikasi: sama dengan OPTI (Ketua Tim -> Tim Mitra -> PPK BLU -> [Kepala Balai] -> PO Aktif), tanpa Humas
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
            'ronde_ppk'            => 'INT(11) NOT NULL DEFAULT 0',
            'ppk_validasi_at'      => 'DATETIME NULL',
            'ppk_validasi_by'      => 'INT(11) NULL',
            'validasi_keuangan_at' => 'DATETIME NULL',
            'validasi_keuangan_by' => 'INT(11) NULL',
            'kabalai_validasi_at'  => 'DATETIME NULL',
            'kabalai_validasi_by'  => 'INT(11) NULL',
            'kabalai_alasan'       => 'TEXT NULL',
            'kabalai_alasan_at'    => 'DATETIME NULL',
            'katim_asli'           => 'LONGTEXT NULL',       // isi_form sebelum Ketua Tim pertama kali mengedit saat review (dasar highlight untuk PIC)
            'katim_ubah_at'        => 'DATETIME NULL',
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
        $ps = (string) ($po['ppk_status'] ?? '');
        if ($ps === 'minta') { return 'ppk_minta'; }   // PPK BLU minta revisi: menunggu keputusan Ketua Tim
        return ($ps === 'kabalai') ? 'kabalai' : 'ppk';
    }

    /** Revisi yang diminta PPK BLU sedang dikerjakan Ketua Tim sendiri (ppk_status katim_kerja) -> editornya Ketua Tim, bukan pembuat PO. */
    public static function katimMengerjakan(array $po) {
        return (string) ($po['minta_dari'] ?? '') === 'ppk' && (string) ($po['ppk_status'] ?? '') === 'katim_kerja';
    }

    /** Tahap catatan per bagian yang berlaku saat ini: 'ppk' (catatan PPK BLU) selama revisi PPK BLU berjalan, selain itu 'review' (catatan Ketua Tim). */
    public static function tahapCatatan(array $po) {
        $k = self::keadaan($po);
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        if ($k === 'ppk' || $k === 'ppk_minta') { return 'ppk'; }
        if ($k === 'perlu_revisi' && $mintaDari === 'ppk') { return 'ppk'; }
        return 'review';
    }

    /** Putaran catatan untuk tahap tsb (ronde_ppk untuk catatan PPK BLU, ronde_revisi untuk catatan Ketua Tim). */
    public static function rondeCatatan(array $po, $tahap) {
        return $tahap === 'ppk' ? (int) ($po['ronde_ppk'] ?? 0) : (int) ($po['ronde_revisi'] ?? 0);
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
    public static function hitungCatatan($db, $poId, $tahap = 'review') {
        $n = ['draf' => 0, 'terbuka' => 0, 'selesai' => 0, 'total' => 0];
        try {
            foreach ($db->exec("SELECT state, COUNT(*) AS c FROM po_revisi_catatan WHERE po_id = ? AND tahap = ? GROUP BY state", [1 => (int) $poId, 2 => (string) $tahap]) as $r) {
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
    public static function catatanBelumSelesai($db, $poId, $ronde, $tahap = 'review') {
        try {
            $r = $db->exec("SELECT COUNT(*) AS c FROM po_revisi_catatan WHERE po_id = ? AND tahap = ? AND state = 'terbuka' AND ronde = ?", [1 => (int) $poId, 2 => (string) $tahap, 3 => (int) $ronde]);
            return (int) ($r[0]['c'] ?? 0);
        } catch (\Throwable $e) { return 0; }
    }

    /** Daftar catatan. $lihatDraf = true hanya untuk Ketua Tim / Superadmin. */
    public static function daftarCatatan($db, $poId, $lihatDraf, $tahap = 'review') {
        $hasil = [];
        try {
            $rows = $db->exec(
                "SELECT id, bagian, teks, state, ronde, created_at, selesai_at FROM po_revisi_catatan WHERE po_id = ? AND tahap = ?" . ($lihatDraf ? '' : " AND state <> 'draf'") . " ORDER BY id ASC",
                [1 => (int) $poId, 2 => (string) $tahap]
            );
            foreach ($rows as $r) {
                $hasil[] = ['id' => (int) $r['id'], 'bagian' => (string) $r['bagian'], 'label' => self::labelBagian($r['bagian']), 'teks' => (string) $r['teks'], 'state' => (string) $r['state'],
                            'ronde' => (int) $r['ronde'], 'waktu' => (string) $r['created_at'], 'selesai_at' => (string) $r['selesai_at'], 'oleh' => $tahap === 'ppk' ? 'PPK BLU' : 'Ketua Tim'];
            }
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal membaca catatan: ' . $e->getMessage());
        }
        if ($hasil) {
            $bal = self::balasanDari($db, array_column($hasil, 'id'));
            foreach ($hasil as $i => $h) { $hasil[$i]['balasan'] = isset($bal[$h['id']]) ? $bal[$h['id']] : []; }
        }
        return $hasil;
    }

    /** Tabel balasan catatan (sama dengan yang dipakai PO OPTI); dibuat otomatis sekali kalau belum ada. */
    public static function siapkanTabelBalasan($db) {
        static $ok = null;
        if ($ok !== null) { return $ok; }
        try {
            $db->exec(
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
        } catch (\Throwable $e) {
            error_log('[PO balasan] gagal membuat tabel po_catatan_balasan: ' . $e->getMessage());
            $ok = false;
        }
        return $ok;
    }

    /** Balasan per catatan: [id_catatan => [ {id, sisi, oleh, peran, teks, waktu, milik}, ... ]] urut waktu. Kosong kalau tabel belum ada. */
    public static function balasanDari($db, array $ids) {
        $hasil = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) { return $hasil; }
        $uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
        $sql = "SELECT id, catatan_id, sisi, teks, dibuat_oleh, created_at FROM po_catatan_balasan WHERE catatan_id IN (" . implode(',', $ids) . ") ORDER BY id ASC";
        try { $rows = $db->exec($sql); }
        catch (\Throwable $e) {
            if (!self::siapkanTabelBalasan($db)) { return $hasil; }
            try { $rows = $db->exec($sql); } catch (\Throwable $e2) { return $hasil; }
        }
        if (!$rows) { return $hasil; }
        $nama = [];
        try {
            $idu = array_values(array_unique(array_map('intval', array_column($rows, 'dibuat_oleh'))));
            foreach ($db->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user IN (" . implode(',', $idu) . ")") as $u) { $nama[(int) $u['id_user']] = trim((string) $u['nama_user']); }
        } catch (\Throwable $e) {}
        $peran = ['ppk' => 'PPK BLU', 'katim' => 'Ketua Tim', 'pembuat' => 'Tim Kerja'];
        foreach ($rows as $r) {
            $s = isset($peran[$r['sisi']]) ? $r['sisi'] : 'katim';
            $u = (int) $r['dibuat_oleh'];
            $hasil[(int) $r['catatan_id']][] = ['id' => (int) $r['id'], 'sisi' => $s, 'oleh' => (isset($nama[$u]) && $nama[$u] !== '') ? $nama[$u] : $peran[$s], 'peran' => $peran[$s],
                                                'teks' => (string) $r['teks'], 'waktu' => (string) $r['created_at'], 'milik' => $u === $uid];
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
                $po = $db->exec('SELECT ronde_revisi, ronde_ppk, minta_dari FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => (int) $poId]);
                $tahapC = ($po && (string) $po[0]['minta_dari'] === 'ppk') ? 'ppk' : 'review';   // revisi permintaan PPK BLU: catatan PPK BLU (putaran ronde_ppk)
                $ronde = $po ? (int) ($tahapC === 'ppk' ? $po[0]['ronde_ppk'] : $po[0]['ronde_revisi']) : 0;
                $hasil['daftar'] = array_values(array_filter(self::daftarCatatan($db, (int) $poId, false, $tahapC), function ($c) use ($ronde) { return $c['ronde'] === $ronde; }));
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
            if ($ulang) { self::tutupCatatanUmum($db, $poId, $layanan); }
            self::catat($db, $poId, 'pembuat', $ulang ? 'kirim_revisi' : 'kirim', '');
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal memasukkan PO ke antrean review: ' . $e->getMessage());
        }
        self::kabari(
            $db, self::idKatim($db, (string) $layanan), (int) $poId,
            $ulang ? 'Revisi PO masuk' : 'PO baru menunggu review',
            'PO ' . $nomor . ($ulang ? ' sudah direvisi dan menunggu review ulang.' : ' baru dikirim dan menunggu review Anda.'),
            (string) $layanan, 'tindakan'
        );
    }

    /**
     * Ketua Tim selesai mengerjakan sendiri revisi permintaan PPK BLU: langsung kembali ke PPK BLU (tanpa review ulang oleh dirinya sendiri).
     * Return jumlah baris yang berubah (0 = status sudah berubah / bukan haknya).
     */
    public static function kirimKatimKePpk($db, array $po, $uid) {
        $id = (int) $po['id'];
        try {
            $n = $db->exec(
                "UPDATE po_kegiatan SET status_review = 'disetujui', disetujui_at = NOW(), disetujui_by = ?, minta_dari = NULL,
                        ppk_status = NULL, ppk_status_at = NOW(), ppk_dibaca_at = NULL
                  WHERE id = ? AND layanan = ? AND status IN ('terkirim', 'disetujui_mitra') AND status_review = 'perlu_revisi'
                    AND minta_dari = 'ppk' AND ppk_status = 'katim_kerja' AND validasi_keuangan_at IS NULL",
                [1 => (int) $uid, 2 => $id, 3 => (string) ($po['layanan'] ?? 'pengujian')]
            );
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal mengirim revisi Ketua Tim ke PPK BLU: ' . $e->getMessage());
            return 0;
        }
        if ((int) $n > 0) {
            $layanan = (string) ($po['layanan'] ?? 'pengujian');
            $nomor = (string) ($po['nomor_po'] ?? '');
            self::tutupCatatanUmum($db, $id, $layanan);
            self::catat($db, $id, 'katim', 'kirim_ppk', '');
            self::kabari($db, \PoRevisiPpkController::idPpk($db), $id, 'PO menunggu verifikasi PPK BLU', 'PO ' . $nomor . ' sudah direvisi Ketua Tim dan menunggu verifikasi Anda.', $layanan, 'tindakan');
        }
        return (int) $n;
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
    public static function kabari($db, array $userIds, $poId, $judul, $pesan, $layanan, $tab = 'berjalan') {
        // Notifikasi tugas ($tab = 'tindakan'): "Buka Tugas" langsung ke tab Perlu Tindakan dan membuka panel PO-nya
        $link = '/po-kegiatan?divisi=' . rawurlencode((string) $layanan) . '&tab=' . rawurlencode((string) $tab) . '&semua=1' . ($tab === 'tindakan' && (int) $poId > 0 ? '&buka=' . (int) $poId : '');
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
    /** Nama-nama yang dipakai akun untuk layanan itu (Pendampingan Teknis tercatat 'pendampingan', slug PO-nya 'pendampingan_teknis'). */
    public static function namaLayananAkun($layanan) {
        $l = strtolower(trim((string) $layanan));
        if ($l === 'uji_profesiensi' || $l === 'uji-profisiensi' || $l === 'profisiensi' || $l === 'profesiensi') { return ['profisiensi', 'uji_profesiensi', 'profesiensi']; }   // Uji Profisiensi: akun tercatat 'profisiensi'
        if ($l === 'konsultansi') { return \KonsultansiMode::berdiriSendiri() ? ['konsultansi'] : ['lingkungan']; }   // masih digabung: Ketua Tim Konsultansi = Ketua Tim OPTI Lingkungan
        return $l === 'pendampingan_teknis' || $l === 'pendampingan' ? ['pendampingan', 'pendampingan_teknis'] : [$l];
    }

    /** Slug rute /petunjuk-operasional/@layanan/... untuk nilai po_kegiatan.layanan. */
    public static function slugRute($layanan) {
        if ((string) $layanan === 'uji_profesiensi') { return 'uji-profisiensi'; }
        return (string) $layanan === 'pendampingan_teknis' ? 'pendampingan' : (string) $layanan;
    }

    public static function idKatim($db, $layanan) {
        $hasil = [];
        try {
            $nama = self::namaLayananAkun($layanan);
            $srcSem = PoPeranKatim::sumberSementara($db, $layanan);   // cadangan sementara (hanya kalau layanan ini belum punya Ketua Tim sendiri di Data Pengguna)
            if ($srcSem !== '') { foreach (self::namaLayananAkun($srcSem) as $nSem) { if (!in_array($nSem, $nama, true)) { $nama[] = $nSem; } } }
            $in = implode(',', array_fill(0, count($nama), '?'));
            $params = []; $i = 1;
            foreach ($nama as $n) { $params[$i++] = $n; }
            foreach ($nama as $n) { $params[$i++] = 'ketua_tim_' . $n; }
            $rows = $db->exec(
                "SELECT id_user FROM opti_user_map WHERE is_active = 1 AND status_tampil = 'show'
                    AND ((role = 'ketua_tim' AND jenis_layanan IN ($in)) OR role IN ($in))",
                $params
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
        // Layanan yang dipegang Ketua Tim ini dibaca dari data pengguna (bisa lebih dari satu), lihat PoPeranKatim
        if (PoPeranKatim::memegang($this->db, $r, $this->getUserLayanan(), (int) $this->getUserId(), $layanan)) { return true; }
        foreach (self::namaLayananAkun($layanan) as $n) {
            if ($r === 'ketua_tim_' . $n) { return true; }
            if ($r === 'ketua_tim' && strtolower((string) $this->getUserLayanan()) === $n) { return true; }
        }
        return false;
    }

    /** Tim PO Konsultansi: berdiri sendiri = role Konsultansi; masih digabung = Tim Kerja / PJT Lingkungan (Ketua Tim Lingkungan lewat peranKatim). Sama dengan PoKonsultansiController::izinKonsultansi. */
    protected function peranTimKonsultansi() {
        $r = $this->getUserRole(); $lay = strtolower(trim((string) $this->getUserLayanan()));
        if (\KonsultansiMode::berdiriSendiri()) {
            return in_array($r, ['tim_kerja_konsultansi', 'pic_po_konsultansi', 'tim_po_konsultansi'], true) || (in_array($r, ['tim_kerja', 'pic_po'], true) && $lay === 'konsultansi');
        }
        return $this->isPjtLingkungan() || PoKonsultansiController::penyusunLingkungan($r, $lay);
    }

    protected function peranPembuat($layanan = 'pengujian') {
        if ($layanan === 'sertifikasi') { return $this->isTimSertifikasi(); }   // tim_kerja_sertifikasi / tk_sertifikasi
        if ($layanan === 'pendampingan_teknis') { return $this->isTimPendampingan() || $this->peranKatim($layanan); }   // Ketua Tim Pendampingan boleh menyusun PO sendiri (hanya POnya sendiri, lihat pembuatAsli)
        if ($layanan === 'inspeksi') { return $this->isTimInspeksi() || $this->peranKatim($layanan); }   // Ketua Tim Inspeksi boleh menyusun PO sendiri (hanya POnya sendiri, lihat pembuatAsli)
        if ($layanan === 'konsultansi') { return $this->peranTimKonsultansi() || $this->peranKatim($layanan); }   // Tim PO Konsultansi (merge: Tim Kerja / PJT / Ketua Tim Lingkungan); Ketua Tim boleh menyusun PO sendiri (hanya POnya sendiri, lihat pembuatAsli)
        if ($layanan === 'uji_profesiensi') { return $this->isTimProfisiensi() || $this->peranKatim($layanan); }   // Ketua Tim UP boleh menyusun PO sendiri (hanya POnya sendiri, lihat pembuatAsli)
        return $this->getUserRole() === ($layanan === 'kalibrasi' ? 'tim_kerja_kalibrasi' : 'tim_kerja_pengujian');
    }

    /** Catatan revisi per bagian dokumen (+ Catatan, ditandai diperbaiki satu per satu): berlaku untuk semua layanan di alur ini (Pengujian, Kalibrasi). */
    public static function catatanPerBagian($layanan) {
        return true;
    }

    /** PO layanan tanpa catatan per bagian dikirim ulang: catatan umum yang terbuka dianggap sudah diperbaiki (supaya tidak menahan Setujui). */
    public static function tutupCatatanUmum($db, $poId, $layanan) {
        if (self::catatanPerBagian($layanan)) { return; }
        try {
            $db->exec("UPDATE po_revisi_catatan SET state = 'selesai', selesai_at = NOW() WHERE po_id = ? AND state = 'terbuka'", [1 => (int) $poId]);
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal menutup catatan umum: ' . $e->getMessage());
        }
    }

    /** Peran yang dipakai pengguna ini pada alur layanan tsb. Superadmin memegang semuanya. */
    protected function peranSaya($layanan, $po = null) {
        $sa = $this->isSuperadmin();
        $r = $this->getUserRole();
        return [
            'katim'   => $sa || $this->peranKatim($layanan),
            'mitra'   => $sa || in_array($r, self::ROLE_MITRA, true),
            'ppk'     => $sa || in_array($r, self::ROLE_PPK, true),
            'kabalai' => $sa || $r === 'kepala_balai',
            'pembuat' => $sa || ($this->peranPembuat($layanan) && $this->pembuatAsli($layanan, $po)),
        ];
    }

    /** PO Kalibrasi: hanya yang MEMBUAT PO yang memegang perannya sebagai pembuat (revisi tidak masuk ke semua Tim Kerja). PO lama tanpa pembuat tercatat: terbuka. Layanan lain: aturan lama. */
    protected function pembuatAsli($layanan, $po) {
        if (!in_array($layanan, ['kalibrasi', 'sertifikasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true) || !is_array($po)) { return true; }   // Sertifikasi sama dengan Kalibrasi: revisi hanya kembali ke pembuat PO-nya
        $cb = (int) ($po['created_by'] ?? 0);
        return $cb <= 0 || $cb === (int) $this->getUserId();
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

    /** Keadaan alur PO (keadaan, tombol yang boleh dipakai pengguna ini, stepper, catatan) untuk dipakai slide Review PO Sertifikasi. */
    public function statePublik(array $po, $layanan) {
        return $this->bangunState($po, $layanan);
    }

    public function state($f3, $params) {
        $this->requireAuth();
        $layanan = '';
        $po = $this->muatPo($f3, $params, $layanan);
        if ($po === null) { return; }
        // ?tanpa_baca=1 (lembar detail PO di HP): hanya melihat tahapan alur, jangan ikut menandai PO sebagai "sudah dibuka"
        if ((string) $f3->get('GET.tanpa_baca') !== '1') { $this->catatBaca($po, $layanan); }
        $this->json(['ok' => true] + $this->bangunState($po, $layanan));
    }

    /** Penerima tahap yang sedang berjalan membuka PO: catat waktu baca (sekali). Dipakai penanda "Belum dibuka / Dibuka ..." di Daftar PO. Superadmin hanya melihat. */
    protected function catatBaca(array $po, $layanan) {
        if ($this->isSuperadmin()) { return; }
        $k = self::keadaan($po);
        $peran = $this->peranSaya($layanan, $po);
        $kol = '';
        if ($k === 'katim' && $peran['katim']) { $kol = ((string) ($po['status_review'] ?? '') === 'direvisi') ? 'revisi_dibaca_at' : 'reviewed_at'; }
        elseif ($k === 'perlu_revisi' && (self::katimMengerjakan($po) ? $peran['katim'] : $peran['pembuat'])) { $kol = 'minta_dibaca_at'; }
        elseif ($k === 'mitra' && $peran['mitra']) { $kol = 'mitra_dibaca_at'; }
        elseif ($k === 'ppk' && $peran['ppk']) { $kol = 'ppk_dibaca_at'; }
        if ($kol === '') { return; }
        try {
            $this->db->exec("UPDATE po_kegiatan SET {$kol} = NOW() WHERE id = ? AND layanan = ? AND {$kol} IS NULL", [1 => (int) $po['id'], 2 => $layanan]);
        } catch (\Throwable $e) {
            error_log('[PO Alur] gagal mencatat waktu baca: ' . $e->getMessage());
        }
    }

    /** Siapa yang boleh menandai catatan "sudah diperbaiki": Tim Kerja (revisi Ketua Tim), pembuat PO atau Ketua Tim sendiri (revisi PPK BLU, sesuai keputusan). */
    protected function bolehTandaiSelesai(array $po, $k, array $peran) {
        if ($k !== 'perlu_revisi') { return false; }
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        if ($mintaDari === 'kabalai') { return false; }
        if ($mintaDari === 'ppk') { return self::katimMengerjakan($po) ? $peran['katim'] : $peran['pembuat']; }
        return $peran['pembuat'];
    }

    protected function bangunState(array $po, $layanan) {
        $kb = \PoRevisiPpkController::kabalaiBerlaku($this->db);
        $k = self::keadaan($po);
        $peran = $this->peranSaya($layanan, $po);
        // Catatan revisi hanya untuk yang dituju: Tim Kerja yang BUKAN pembuat PO ini (anggota tim lain) tidak melihat catatan revisinya sama sekali
        $bukanTujuan = !$peran['katim'] && !$peran['mitra'] && !$peran['ppk'] && !$peran['kabalai'] && !$peran['pembuat'] && in_array($layanan, ['kalibrasi', 'sertifikasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true);
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        $boleh = [];
        $pemegang = '';
        $bisaEdit = false;
        if ($k === 'katim') {
            $pemegang = 'Ketua Tim';
            if ($peran['katim']) { $boleh = ['setujui', 'minta_revisi']; }
        } elseif ($k === 'perlu_revisi') {
            if (self::katimMengerjakan($po)) {
                $pemegang = 'Ketua Tim';
                $bisaEdit = $peran['katim'];
            } else {
                $pemegang = 'Tim Kerja';
                $bisaEdit = $peran['pembuat'];
            }
        } elseif ($k === 'ppk_minta') {
            $pemegang = 'Ketua Tim';
            if ($peran['katim']) { $boleh = ['disposisi_pembuat', 'kerjakan_sendiri']; }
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
        $idx = ['draft' => 0, 'katim' => 2, 'mitra' => 3, 'ppk' => 4, 'ppk_minta' => 4, 'kabalai' => 5, 'aktif' => count($nama) + 1];
        if ($k === 'perlu_revisi') { $idx['perlu_revisi'] = $mintaDari === 'ppk' ? 4 : ($mintaDari === 'kabalai' ? 5 : 2); }
        $c = $idx[$k];
        $notes = [
            'draft' => '', 'katim' => 'Menunggu review Ketua Tim.', 'perlu_revisi' => 'PO dikembalikan untuk direvisi ' . (self::katimMengerjakan($po) ? 'Ketua Tim' : 'Tim Kerja') . ($mintaDari === 'ppk' ? ' (permintaan PPK BLU).' : ($mintaDari === 'kabalai' ? ' (permintaan Kepala Balai).' : '.')),
            'mitra' => 'Disetujui Ketua Tim, menunggu verifikasi Tim Mitra.', 'ppk' => 'Menunggu verifikasi PPK BLU.',
            'ppk_minta' => 'PPK BLU meminta revisi. Menunggu keputusan Ketua Tim: disposisikan ke pembuat PO atau kerjakan sendiri.',
            'kabalai' => 'Diverifikasi PPK BLU, menunggu verifikasi Kepala Balai.', 'aktif' => 'PO sudah disetujui dan aktif.',
        ];
        $label = ['draft' => 'Draft PO', 'katim' => 'Review Ketua Tim', 'perlu_revisi' => 'Perlu revisi', 'mitra' => 'Verifikasi Tim Mitra', 'ppk' => 'Verifikasi PPK BLU', 'ppk_minta' => 'Revisi PPK BLU', 'kabalai' => 'Verifikasi Kepala Balai', 'aktif' => 'PO Aktif'];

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
            'disposisi_pembuat' => 'Revisi PPK BLU didisposisikan ke pembuat PO', 'kerjakan_sendiri' => 'Revisi PPK BLU dikerjakan Ketua Tim sendiri', 'kirim_ppk' => 'Revisi selesai, dikirim ke PPK BLU',
        ];
        $tahapNama = ['katim' => 'Ketua Tim', 'ppk' => 'PPK BLU', 'kabalai' => 'Kepala Balai', 'mitra' => 'Tim Mitra', 'pembuat' => 'Tim Kerja'];
        $riwayat = [];
        foreach ($log as $r) {
            $t = isset($teksAksi[$r['aksi']]) ? $teksAksi[$r['aksi']] : (string) $r['aksi'];
            if ($r['aksi'] === 'minta_revisi') { $t = 'Diminta revisi oleh ' . (isset($tahapNama[$r['tahap']]) ? $tahapNama[$r['tahap']] : $r['tahap']); }
            $riwayat[] = ['pesan' => $t . ($r['nama'] !== '' && $r['nama'] !== null ? ' (' . $r['nama'] . ')' : '') . ((string) $r['catatan'] !== '' && !$bukanTujuan ? ': ' . $r['catatan'] : ''), 'waktu' => (string) $r['created_at']];
        }

        $sah = function ($v) { return self::ada($v) ? date('Y-m-d H:i:s', strtotime((string) $v)) : ''; };
        $ronde = (int) ($po['ronde_revisi'] ?? 0);
        $langkah = [];
        $langkah[] = ['a' => 'PO disusun', 'b' => 'Tim Kerja', 't' => $sah($po['created_at'] ?? ''), 'done' => true];
        $langkah[] = ['a' => $k === 'draft' ? 'Kirim PO' : 'PO dikirim', 'b' => 'Tim Kerja', 't' => $k === 'draft' ? '' : $sah(!empty($po['dikirim_at']) ? $po['dikirim_at'] : ($po['tanggal_dikirim'] ?? '')), 'done' => $k !== 'draft'];
        if ($k === 'perlu_revisi') {
            $ct = self::catatanRevisiTerakhir($this->db, (int) $po['id']);
            $langkah[] = ['a' => 'Diminta revisi' . ($ronde ? ' (putaran ' . $ronde . ')' : ''), 'b' => $mintaDari === 'ppk' ? 'PPK BLU' : ($mintaDari === 'kabalai' ? 'Kepala Balai' : 'Ketua Tim'), 't' => $sah($po['minta_at'] ?? ''), 'done' => true, 'rev' => true, 'cat' => ($ct && !$bukanTujuan) ? $ct['teks'] : ''];
            $langkah[] = ['a' => 'Perbaikan dan kirim revisi', 'b' => self::katimMengerjakan($po) ? 'Ketua Tim' : 'Tim Kerja', 't' => '', 'done' => false];
        }
        $doneKatim = in_array($k, ['mitra', 'ppk', 'ppk_minta', 'kabalai', 'aktif'], true) || ($k === 'perlu_revisi' && in_array($mintaDari, ['ppk', 'kabalai'], true));
        $langkah[] = ['a' => 'Review dan keputusan', 'b' => 'Ketua Tim', 't' => $sah($po['disetujui_at'] ?? ''), 'done' => $doneKatim];
        $langkah[] = ['a' => 'Verifikasi', 'b' => 'Tim Mitra', 't' => $sah($po['tervalidasi_mitra_at'] ?? ''), 'done' => self::ada($po['tervalidasi_mitra_at'] ?? '')];
        if ($k === 'ppk_minta') {
            $langkah[] = ['a' => 'Diminta revisi' . ((int) ($po['ronde_ppk'] ?? 0) ? ' (putaran ' . (int) $po['ronde_ppk'] . ')' : ''), 'b' => 'PPK BLU', 't' => $sah($po['ppk_minta_at'] ?? ''), 'done' => true, 'rev' => true, 'cat' => $bukanTujuan ? '' : (string) ($po['ppk_alasan'] ?? '')];
            $langkah[] = ['a' => 'Keputusan: disposisikan ke pembuat PO atau kerjakan sendiri', 'b' => 'Ketua Tim', 't' => '', 'done' => false];
        }
        $langkah[] = ['a' => 'Verifikasi', 'b' => 'PPK BLU', 't' => $sah($po['ppk_validasi_at'] ?? ''), 'done' => self::ada($po['ppk_validasi_at'] ?? '') && in_array($k, ['kabalai', 'aktif'], true)];
        if (count($nama) === 6) {
            $langkah[] = ['a' => 'Verifikasi', 'b' => 'Kepala Balai', 't' => $sah($po['kabalai_validasi_at'] ?? ''), 'done' => $k === 'aktif' && self::ada($po['kabalai_validasi_at'] ?? '')];
        }
        $langkah[] = ['a' => 'PO Aktif', 'b' => 'Pengerjaan lab dimulai', 't' => $sah($po['validasi_keuangan_at'] ?? ''), 'done' => $k === 'aktif'];

        // Waktu pengerjaan tiap pihak: cara hitung sama dengan stepper Tahap 8 PO OPTI (PoAlurWaktu), yaitu dari PO diterima pihak itu sampai diteruskan, termasuk menunggu dibuka dan putaran revisi
        $totalWaktu = null;
        try {
            $logW = \PoAlurWaktu::muat($this->db, (int) $po['id']);
            // PO layanan menyimpan waktu kirim di tanggal_dikirim (dikirim_at sering kosong), padahal PoAlurWaktu membaca dikirim_at: samakan dulu, kalau tidak waktu Review Ketua Tim dan penyusunan tidak terhitung
            $poW = $po;
            if (!self::ada($poW['dikirim_at'] ?? '') && self::ada($poW['tanggal_dikirim'] ?? '')) { $poW['dikirim_at'] = $poW['tanggal_dikirim']; }
            $wk = \PoAlurWaktu::susun($poW, $logW);
            $blnW = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'];
            $jmW = function ($t, $ref) use ($blnW) {   // jam saja bila hari yang sama dengan acuan, selain itu tanggal singkat + jam
                if ($t === null) { return ''; }
                return (date('Ymd', $t) === date('Ymd', $ref)) ? date('H:i', $t) : (int) date('j', $t) . ' ' . $blnW[(int) date('n', $t)] . ' ' . date('H:i', $t);
            };
            // awal pengiriman pertama (dipakai waktu penyusunan oleh PIC PO dan total)
            $tMul = false;
            foreach ($logW as $le) { if (isset($le['kolom']) && $le['kolom'] === 'dikirim_at') { $tMul = strtotime((string) $le['waktu']); break; } }
            if (!$tMul && self::ada($poW['dikirim_at'] ?? '')) { $tMul = strtotime((string) $poW['dikirim_at']); }
            $tBuat = self::ada($po['created_at'] ?? '') ? strtotime((string) $po['created_at']) : false;
            $nowW = -1;
            foreach ($langkah as $iw0 => $lw0) { if (empty($lw0['done'])) { $nowW = $iw0; break; } }
            foreach ($langkah as $iw => $lw) {
                $s = 0;
                // Penyusunan oleh PIC PO: dari PO dibuat sampai pertama kali dikirim (selama masih draft: sudah berapa lama disusun)
                if ($lw['a'] === 'PO disusun' && $tBuat) {
                    if ($tMul && $k !== 'draft' && $tMul >= $tBuat) {
                        $langkah[$iw]['rows'] = [['Mulai disusun', date('Y-m-d H:i:s', $tBuat)], ['Dikirim', date('Y-m-d H:i:s', $tMul)]];
                        $langkah[$iw]['lama'] = \PoAlurWaktu::durasi($tMul - $tBuat);
                    } elseif ($k === 'draft') {
                        $langkah[$iw]['berjalan'] = \PoAlurWaktu::durasi(max(0, time() - $tBuat));
                    }
                    continue;
                }
                if ($lw['a'] === 'Review dan keputusan') { $s = 1; }
                elseif ($lw['a'] === 'Verifikasi' && $lw['b'] === 'Tim Mitra') { $s = 2; }
                elseif ($lw['a'] === 'Verifikasi' && $lw['b'] === 'PPK BLU') { $s = 3; }
                elseif ($lw['a'] === 'Verifikasi' && $lw['b'] === 'Kepala Balai') { $s = 4; }
                elseif ($lw['a'] === 'PO Aktif') { $s = 5; }
                if ($s === 0 || !isset($wk[$s])) { continue; }
                if (empty($lw['done'])) {   // tahap yang sedang berjalan: sudah berapa lama PO ada di pihak itu
                    if ($iw === $nowW && $wk[$s]['terima'] !== null && $wk[$s]['selesai'] === null) {
                        $langkah[$iw]['rows'] = [['Diterima', date('Y-m-d H:i:s', $wk[$s]['terima'])]];
                        if ($wk[$s]['buka'] !== null) { $langkah[$iw]['rows'][] = ['Dibuka', date('Y-m-d H:i:s', $wk[$s]['buka'])]; }
                        $langkah[$iw]['berjalan'] = \PoAlurWaktu::durasi(max(0, time() - $wk[$s]['terima']));
                    }
                    continue;
                }
                $w = $wk[$s];
                $ref = $w['selesai'] !== null ? $w['selesai'] : ($w['terima'] !== null ? $w['terima'] : time());
                $rows = [];   // "Diterima" (sejak tugas sampai ke pihak itu) dan "Dibuka" (info); "Dikirim" diambil dari waktu langkah di tampilan. Waktu dibuka tidak memengaruhi hitungan
                if ($w['terima'] !== null) { $rows[] = ['Diterima', date('Y-m-d H:i:s', $w['terima'])]; }
                if ($w['buka'] !== null) { $rows[] = ['Dibuka', date('Y-m-d H:i:s', $w['buka'])]; }   // info saja, tidak memengaruhi hitungan
                $langkah[$iw]['rows'] = $rows;
                if ($w['lama'] !== null) { $langkah[$iw]['lama'] = \PoAlurWaktu::durasi($w['lama']); }
                if (!empty($w['revisi'])) { $langkah[$iw]['revisi'] = $w['putaran'] > 0 ? 'Ada revisi (' . $w['putaran'] . 'x)' : 'Ada revisi'; }
            }
            // total: sejak PO pertama kali dikirim sampai PO aktif (PO layanan tidak punya disposisi Ketua Pelaksana seperti OPTI)
            $tAk = ($k === 'aktif' && self::ada($po['validasi_keuangan_at'] ?? '')) ? strtotime((string) $po['validasi_keuangan_at']) : false;
            $tMulTot = $tBuat ? $tBuat : $tMul;   // total ikut menghitung penyusunan oleh PIC PO (PO layanan tidak punya disposisi Ketua Pelaksana seperti OPTI)
            if ($tMulTot && $tMul && $k !== 'draft') {
                $ujung = $tAk ? $tAk : time();
                if ($ujung >= $tMulTot && ($k !== 'aktif' || $tAk)) {
                    $totalWaktu = ['label' => $tAk ? 'Waktu pengerjaan PO (sejak disusun sampai PO aktif)' : 'Sudah berjalan sejak PO disusun', 'lama' => \PoAlurWaktu::durasi($ujung - $tMulTot), 'selesai' => (bool) $tAk];
                }
            }
        } catch (\Throwable $e) { error_log('[PO alur waktu] ' . $e->getMessage()); }

        $catatan = null;
        if ($k === 'perlu_revisi') { $catatan = self::catatanRevisiTerakhir($this->db, (int) $po['id']); }
        elseif ($k === 'ppk_minta') {
            if ((string) ($po['ppk_alasan'] ?? '') !== '') { $catatan = ['teks' => (string) $po['ppk_alasan'], 'oleh' => 'PPK BLU', 'tahap' => 'ppk', 'waktu' => (string) ($po['ppk_minta_at'] ?? '')]; }
        } elseif ($k === 'mitra' || $k === 'ppk' || $k === 'kabalai' || $k === 'aktif') {
            if ((string) ($po['kabalai_alasan'] ?? '') !== '' && $k === 'ppk') { $catatan = ['teks' => (string) $po['kabalai_alasan'], 'oleh' => 'Kepala Balai', 'tahap' => 'kabalai', 'waktu' => (string) $po['kabalai_alasan_at']]; }
        }
        // catatan revisi per bagian: draf hanya terlihat Ketua Tim / Superadmin
        $tahapCat = self::tahapCatatan($po);
        $daftarCat = self::daftarCatatan($this->db, (int) $po['id'], $tahapCat === 'ppk' ? $peran['ppk'] : $peran['katim'], $tahapCat);
        $hitCat = self::hitungCatatan($this->db, (int) $po['id'], $tahapCat);
        // Ketua Tim mereview hasil revisi permintaan PPK BLU (keadaan 'katim', minta_dari masih 'ppk'): catatan PPK BLU putaran itu ikut tampil (hanya dibaca, ronde -1 supaya tanpa tombol aksi),
        // bersama catatan Ketua Tim yang baru (draf / putaran berjalan). Catatan putaran lama Ketua Tim -> pembuat tidak ditampilkan lagi.
        if ($k === 'katim' && $mintaDari === 'ppk') {
            $rKt = (int) ($po['ronde_revisi'] ?? 0); $rPp = (int) ($po['ronde_ppk'] ?? 0);
            $dKt = array_values(array_filter($daftarCat, function ($c) use ($rKt) { return $c['state'] === 'draf' || $c['ronde'] === $rKt; }));
            $dPp = array_values(array_filter(self::daftarCatatan($this->db, (int) $po['id'], false, 'ppk'), function ($c) use ($rPp) { return $c['ronde'] === $rPp; }));
            foreach ($dPp as $i => $c) { $dPp[$i]['ronde'] = -1; }
            $daftarCat = array_merge($dPp, $dKt);
            usort($daftarCat, function ($a, $b) { return $a['id'] - $b['id']; });
        }
        // Sertifikasi (sama dengan PO OPTI): catatan revisi Ketua Tim <-> Tim Kerja tidak ikut terbaca di tahap Tim Mitra / Kepala Balai / PO Aktif
        if ($layanan === 'sertifikasi' && in_array($k, ['mitra', 'kabalai', 'aktif'], true)) {
            $daftarCat = [];
            $hitCat = ['draf' => 0, 'terbuka' => 0, 'selesai' => 0, 'total' => 0];
        }
        if ($bukanTujuan) {
            $daftarCat = [];
            $hitCat = ['draf' => 0, 'terbuka' => 0, 'selesai' => 0, 'total' => 0];
            $catatan = null;
        }
        $statusRev = (string) ($po['status_review'] ?? '');
        $ronde = self::rondeCatatan($po, $tahapCat);
        $izinCat = [
            'tambah'  => self::catatanPerBagian($layanan) && (($k === 'katim' && $peran['katim']) || ($k === 'ppk' && $peran['ppk'])),   // Ketua Tim (review) / PPK BLU menambah, mengubah, menghapus draf
            'selesai' => $this->bolehTandaiSelesai($po, $k, $peran),                          // pengerjaan revisi menandai diperbaiki
            'buka'    => $k === 'katim' && $statusRev === 'direvisi' && $peran['katim'],        // Ketua Tim membuka kembali catatan yang ditandai selesai
            'balas'   => $this->sisiBalas($po, $layanan)[1] !== '',                             // boleh membalas catatan (sama dengan Revisi PPK BLU OPTI)
        ];
        // nama pembuat PO (Tim Kerja yang menyusun PO): dipakai untuk menyebut tujuan disposisi revisi PPK BLU
        $namaPembuat = '';
        try {
            $rn = $this->db->exec('SELECT nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1', [1 => (int) ($po['created_by'] ?? 0)]);
            if (!empty($rn)) { $namaPembuat = trim((string) $rn[0]['nama_user']); }
        } catch (\Throwable $e) {}
        // nama Ketua Tim layanan ini: tujuan tombol "Kirim revisi ke ..." di slide
        $namaKatim = '';
        try {
            $idKt = self::idKatim($this->db, $layanan);
            if ($idKt) {
                $rk = $this->db->exec('SELECT nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1', [1 => (int) $idKt[0]]);
                if (!empty($rk)) { $namaKatim = trim((string) $rk[0]['nama_user']); }
            }
        } catch (\Throwable $e) {}
        return [
            'keadaan'   => $k,
            'per_bagian' => self::catatanPerBagian($layanan),
            'pembuat'   => $namaPembuat,
            'katim_nama' => $namaKatim,
            'catatan_daftar' => $daftarCat,
            'catatan_hitung' => $hitCat,
            'catatan_izin'   => $izinCat,
            'ronde'     => $ronde,
            'tahap_catatan' => $tahapCat,
            'katim_mengerjakan' => self::katimMengerjakan($po),
            'saya_ppk'  => !$this->isSuperadmin() && in_array($this->getUserRole(), self::ROLE_PPK, true),   // pengguna ini PPK BLU (bukan superadmin): saklar Fokus RAB di slide PO
            'label'     => $label[$k],
            'pemegang'  => $pemegang,
            'minta_dari' => $mintaDari,
            'kabalai_berlaku' => $kb,
            'boleh'     => $boleh,
            'bisa_edit' => $bisaEdit,
            'katim_edit' => (in_array($layanan, ['pendampingan_teknis', 'inspeksi', 'konsultansi'], true) && $k === 'katim' && $peran['katim']),   // Ketua Tim boleh mengedit PO Pendampingan / Inspeksi langsung saat review (tombol Edit PO di samping Minta revisi / Setujui)
            'url_edit'  => \Base::instance()->get('BASE') . '/petunjuk-operasional/' . self::slugRute($layanan) . '/' . (int) $po['id'] . '/edit',
            'catatan'   => $catatan,
            'stepper'   => ['langkah' => $nama, 'c' => $c, 'note' => $notes[$k]],
            'p'         => [
                'keadaan' => $k, 'ronde' => $ronde, 'dibuat_at' => $sah($po['created_at'] ?? ''), 'langkah' => $langkah,
                'posisi' => $k === 'aktif' ? 'Alur selesai' : ($k === 'draft' ? 'Draft' : $pemegang), 'ket' => $notes[$k], 'riwayat' => $riwayat, 'total' => $totalWaktu,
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
        $peran = $this->peranSaya($layanan, $po);
        $k = self::keadaan($po);
        $id = (int) $po['id'];
        $uid = (int) $this->getUserId();
        $aksi = (string) $f3->get('POST.aksi');
        $tahapC = self::tahapCatatan($po);
        $ronde = self::rondeCatatan($po, $tahapC);
        $statusRev = (string) ($po['status_review'] ?? '');
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        $katimBisa = $k === 'katim' && $peran['katim'];
        $penulisBisa = $katimBisa || ($k === 'ppk' && $peran['ppk']);   // yang boleh menulis draf: Ketua Tim (review) atau PPK BLU (tahap verifikasi PPK)
        $tahapTulis = $k === 'ppk' ? 'ppk' : 'review';
        $selesaiBisa = $this->bolehTandaiSelesai($po, $k, $peran);
        $cid = (int) $f3->get('POST.id');
        $pesan = '';
        $cut = function ($t, $n) { $t = trim((string) $t); return function_exists('mb_substr') ? mb_substr($t, 0, $n, 'UTF-8') : substr($t, 0, $n); };

        try {
            if ($aksi === 'tambah') {
                if (!$penulisBisa) { $this->json(['ok' => false, 'pesan' => 'Catatan hanya bisa ditambah Ketua Tim saat PO menunggu review, atau PPK BLU saat PO menunggu verifikasinya.'], 403); return; }
                $bagian = strtolower(trim((string) $f3->get('POST.bagian')));
                if ($bagian === '') { $bagian = 'umum'; }
                if (!preg_match('/^[a-z0-9_-]{1,40}$/', $bagian)) { $this->json(['ok' => false, 'pesan' => 'Bagian tidak dikenal.'], 422); return; }
                $teks = $cut($f3->get('POST.teks'), 500);
                if ($teks === '') { $this->json(['ok' => false, 'pesan' => 'Isi catatan wajib diisi.'], 422); return; }
                $h = self::hitungCatatan($this->db, $id, $tahapTulis);
                if ($h['total'] >= self::CATATAN_BATAS) { $this->json(['ok' => false, 'pesan' => 'Jumlah catatan pada PO ini sudah mencapai batas.'], 422); return; }
                $this->db->exec("INSERT INTO po_revisi_catatan (po_id, tahap, bagian, teks, state, ronde, dibuat_oleh, created_at) VALUES (?, ?, ?, ?, 'draf', 0, ?, NOW())", [1 => $id, 2 => $tahapTulis, 3 => $bagian, 4 => $teks, 5 => $uid]);
                $pesan = 'Catatan disimpan sebagai draf.';
            } elseif ($aksi === 'ubah' || $aksi === 'hapus') {
                if (!$penulisBisa) { $this->json(['ok' => false, 'pesan' => 'Catatan draf hanya bisa diubah oleh penulisnya saat PO menunggu review / verifikasi.'], 403); return; }
                if ($aksi === 'ubah') {
                    $teks = $cut($f3->get('POST.teks'), 500);
                    if ($teks === '') { $this->json(['ok' => false, 'pesan' => 'Isi catatan wajib diisi.'], 422); return; }
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET teks = ? WHERE id = ? AND po_id = ? AND tahap = ? AND state = 'draf'", [1 => $teks, 2 => $cid, 3 => $id, 4 => $tahapTulis]);
                    $pesan = 'Catatan diubah.';
                } else {
                    $n = $this->db->exec("DELETE FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = ? AND state = 'draf'", [1 => $cid, 2 => $id, 3 => $tahapTulis]);
                    $pesan = 'Catatan dihapus.';
                }
                if ((int) $n === 0) { $this->json(['ok' => false, 'pesan' => 'Hanya catatan draf yang bisa diubah atau dihapus.'], 409); return; }
            } elseif ($aksi === 'selesai' || $aksi === 'batalselesai') {
                if (!$selesaiBisa) { $this->json(['ok' => false, 'pesan' => 'Catatan hanya bisa ditandai oleh yang mengerjakan revisi saat PO diminta revisi.'], 403); return; }
                if ($aksi === 'selesai') {
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET state = 'selesai', selesai_oleh = ?, selesai_at = NOW() WHERE id = ? AND po_id = ? AND tahap = ? AND state = 'terbuka' AND ronde = ?", [1 => $uid, 2 => $cid, 3 => $id, 4 => $tahapC, 5 => $ronde]);
                    $pesan = 'Ditandai sudah diperbaiki.';
                } else {
                    $n = $this->db->exec("UPDATE po_revisi_catatan SET state = 'terbuka', selesai_oleh = NULL, selesai_at = NULL WHERE id = ? AND po_id = ? AND tahap = ? AND state = 'selesai' AND ronde = ?", [1 => $cid, 2 => $id, 3 => $tahapC, 4 => $ronde]);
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
        if ($aksi === 'kirim_revisi') { $this->kirimRevisiDariSlide($po, $layanan, $st); return; }   // pembuat PO / Ketua Tim yang merevisi: kirim dari slide (sama dengan tombol Kirim di halaman Edit PO)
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
                $tahapMinta = $k === 'katim' ? 'review' : ($k === 'ppk' ? 'ppk' : '');
                $hCat = $tahapMinta !== '' ? self::hitungCatatan($this->db, $id, $tahapMinta) : ['draf' => 0, 'terbuka' => 0];
                $adaCatBagian = ($hCat['draf'] + $hCat['terbuka']) > 0;
                if ($catatan === '' && !$adaCatBagian) { $this->json(['ok' => false, 'pesan' => $tahapMinta !== '' ? 'Tambahkan catatan di bagian yang perlu diperbaiki, atau isi catatan umum.' : 'Catatan revisi wajib diisi.'], 422); return; }
                $ronde = (int) ($po['ronde_revisi'] ?? 0) + 1;
                $rondeP = (int) ($po['ronde_ppk'] ?? 0) + 1;
                if ($k === 'katim') {
                    $tahapLog = 'katim';
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET status_review = 'perlu_revisi', ronde_revisi = ?, minta_at = NOW(), minta_dibaca_at = NULL, minta_dari = 'katim',
                                reviewed_at = COALESCE(reviewed_at, NOW()), reviewed_by = COALESCE(reviewed_by, ?)
                          WHERE id = ? AND layanan = ? AND status IN ('terkirim', 'disetujui_mitra') AND validasi_keuangan_at IS NULL AND (status_review IS NULL OR status_review IN ('', 'menunggu_review', 'direvisi'))",
                        [1 => $ronde, 2 => $uid, 3 => $id, 4 => $layanan]
                    );
                } elseif ($k === 'ppk') {
                    // PPK BLU: catatan per bagian dikirim ke Ketua Tim dulu (ppk_status 'minta'); Ketua Tim memutuskan siapa yang mengerjakan
                    $tahapLog = 'ppk';
                    $diubah = $this->db->exec(
                        "UPDATE po_kegiatan SET ppk_status = 'minta', ronde_ppk = ?, ppk_minta_at = NOW(), ppk_status_at = NOW(), ppk_dibaca_at = NULL, ppk_alasan = ?
                          WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL
                            AND (ppk_status IS NULL OR ppk_status = '') AND ronde_ppk = ?",
                        [1 => $rondeP, 2 => $catatan, 3 => $id, 4 => $layanan, 5 => (int) ($po['ronde_ppk'] ?? 0)]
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
                $pesanOk = $k === 'ppk' ? 'Permintaan revisi dikirim ke Ketua Tim.' : 'Permintaan revisi dikirim ke Tim Kerja.';
                if ($diubah && $k === 'ppk') {
                    if ($catatan !== '') {
                        $this->db->exec("INSERT INTO po_revisi_catatan (po_id, tahap, bagian, teks, state, ronde, dibuat_oleh, created_at) VALUES (?, 'ppk', 'umum', ?, 'draf', 0, ?, NOW())", [1 => $id, 2 => $catatan, 3 => $uid]);
                    }
                    $this->db->exec("UPDATE po_revisi_catatan SET state = 'terbuka', ronde = ? WHERE po_id = ? AND tahap = 'ppk' AND state IN ('draf', 'terbuka')", [1 => $rondeP, 2 => $id]);
                    $kirim = array_values(array_filter(self::daftarCatatan($this->db, $id, true, 'ppk'), function ($c) use ($rondeP) { return $c['ronde'] === $rondeP && $c['state'] === 'terbuka'; }));
                    $bag = [];
                    foreach ($kirim as $c) { $bag[$c['label']] = true; }
                    if (!(count($kirim) === 1 && $kirim[0]['bagian'] === 'umum' && $catatan !== '')) {
                        $catatan = count($kirim) . ' catatan (' . implode(', ', array_slice(array_keys($bag), 0, 6)) . (count($bag) > 6 ? ', dll' : '') . ')';
                    }
                    try { $this->db->exec("UPDATE po_kegiatan SET ppk_alasan = ? WHERE id = ?", [1 => $catatan, 2 => $id]); } catch (\Throwable $e) {}
                }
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
                if ($diubah && $k === 'ppk') {
                    self::catat($this->db, $id, $tahapLog, 'minta_revisi', $catatan);
                    self::kabari($this->db, $idKatim, $id, 'Revisi dari PPK BLU: perlu keputusan', 'PO ' . $nomor . ': PPK BLU meminta revisi. Pilih: disposisikan ke pembuat PO atau kerjakan sendiri.', $layanan, 'tindakan');
                } elseif ($diubah) {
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
                    if (!$sudahMitra) { self::kabari($this->db, self::idMitra($this->db), $id, 'PO menunggu verifikasi Tim Mitra', 'PO ' . $nomor . ' disetujui Ketua Tim dan menunggu verifikasi Anda.', $layanan, 'tindakan'); }
                    elseif ($kembali === 'kabalai') { self::kabari($this->db, \PoRevisiPpkController::idKabalai($this->db), $id, 'PO menunggu verifikasi Kepala Balai', 'PO ' . $nomor . ' sudah direvisi dan menunggu verifikasi Anda.', $layanan, 'tindakan'); }
                    else { self::kabari($this->db, \PoRevisiPpkController::idPpk($this->db), $id, 'PO menunggu verifikasi PPK BLU', 'PO ' . $nomor . ' sudah direvisi dan menunggu verifikasi Anda.', $layanan, 'tindakan'); }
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
                    self::kabari($this->db, \PoRevisiPpkController::idPpk($this->db), $id, 'PO menunggu verifikasi PPK BLU', 'PO ' . $nomor . ' sudah diverifikasi Tim Mitra dan menunggu verifikasi Anda.', $layanan, 'tindakan');
                    self::kabari($this->db, array_merge($pembuat, $idKatim), $id, 'PO diverifikasi Tim Mitra', 'PO ' . $nomor . ' diverifikasi Tim Mitra dan diteruskan ke PPK BLU.', $layanan);
                }
            } elseif ($aksi === 'validasi_ppk') {
                $hPpk = self::hitungCatatan($this->db, $id, 'ppk');
                if ($hPpk['draf'] > 0 && (string) $f3->get('POST.buang_draf') !== '1') {
                    $this->json(['ok' => false, 'perlu_konfirmasi_draf' => $hPpk['draf'], 'pesan' => 'Ada ' . $hPpk['draf'] . ' catatan draf yang belum dikirim. Jika PO diverifikasi, draf itu dibuang.'], 409);
                    return;
                }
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
                if ($diubah && $hPpk['draf'] > 0) {
                    try { $this->db->exec("DELETE FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'ppk' AND state = 'draf'", [1 => $id]); }
                    catch (\Throwable $e) { error_log('[PO Alur] gagal membuang draf catatan PPK: ' . $e->getMessage()); }
                }
                if ($diubah) {
                    self::catat($this->db, $id, 'ppk', 'validasi_ppk', '');
                    if ($kb) {
                        self::kabari($this->db, \PoRevisiPpkController::idKabalai($this->db), $id, 'PO menunggu verifikasi Kepala Balai', 'PO ' . $nomor . ' sudah diverifikasi PPK BLU dan menunggu verifikasi Anda.', $layanan, 'tindakan');
                    } else {
                        self::kabari($this->db, array_merge($pembuat, $idKatim), $id, 'PO Aktif', 'PO ' . $nomor . ' sudah disetujui PPK BLU dan sekarang Aktif.', $layanan);
                    }
                }
            } elseif ($aksi === 'disposisi_pembuat' || $aksi === 'kerjakan_sendiri') {
                // Ketua Tim memutuskan revisi permintaan PPK BLU: ke pembuat PO (ppk_status ketupel_kerja) atau dikerjakan sendiri (katim_kerja)
                $ke = $aksi === 'disposisi_pembuat' ? 'ketupel_kerja' : 'katim_kerja';
                $diubah = $this->db->exec(
                    "UPDATE po_kegiatan SET status_review = 'perlu_revisi', ronde_revisi = ?, minta_at = NOW(), minta_dibaca_at = NULL, minta_dari = 'ppk', ppk_status = ?, ppk_status_at = NOW()
                      WHERE id = ? AND layanan = ? AND status = 'disetujui_mitra' AND status_review = 'disetujui' AND validasi_keuangan_at IS NULL AND ppk_status = 'minta'",
                    [1 => (int) ($po['ronde_revisi'] ?? 0) + 1, 2 => $ke, 3 => $id, 4 => $layanan]
                );
                $pesanOk = $aksi === 'disposisi_pembuat' ? 'Revisi didisposisikan ke pembuat PO.' : 'Revisi akan dikerjakan sendiri. Buka PO untuk mengeditnya.';
                if ($diubah) {
                    self::catat($this->db, $id, 'katim', $aksi, '');
                    if ($aksi === 'disposisi_pembuat') {
                        self::kabari($this->db, $pembuat, $id, 'Revisi PO dari PPK BLU', 'PO ' . $nomor . ': PPK BLU meminta revisi, didisposisikan Ketua Tim kepada Anda.', $layanan);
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
                    self::kabari($this->db, \PoRevisiPpkController::idPpk($this->db), $id, 'PO dikembalikan Kepala Balai', 'PO ' . $nomor . ' dikembalikan Kepala Balai: ' . $catatan, $layanan, 'tindakan');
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

    /**
     * Siapa yang boleh membalas catatan pada tahap PO sekarang: [tahap catatan, sisi]. Kosong kalau PO tidak sedang dalam proses revisi
     * atau pengguna bukan salah satu pihak (PPK BLU, Ketua Tim, Tim Kerja pembuat PO).
     */
    protected function sisiBalas(array $po, $layanan) {
        $k = self::keadaan($po);
        $md = (string) ($po['minta_dari'] ?? '');
        $sr = (string) ($po['status_review'] ?? '');
        $tahap = '';
        if ($k === 'ppk_minta' || ($k === 'perlu_revisi' && $md === 'ppk') || ($k === 'katim' && $sr === 'direvisi' && $md === 'ppk')) { $tahap = 'ppk'; }
        elseif (($k === 'perlu_revisi' && $md !== 'ppk' && $md !== 'kabalai') || ($k === 'katim' && $sr === 'direvisi' && $md !== 'ppk' && $md !== 'kabalai')) { $tahap = 'review'; }
        if ($tahap === '') { return ['', '']; }
        $peran = $this->peranSaya($layanan, $po);
        $sa = $this->isSuperadmin();
        $sisi = '';
        if ($tahap === 'ppk' && !$sa && $peran['ppk']) { $sisi = 'ppk'; }
        elseif ($peran['katim']) { $sisi = 'katim'; }
        elseif ($peran['pembuat']) { $sisi = 'pembuat'; }
        return [$tahap, $sisi];
    }

    /** POST .../alur/catatan/@nid/balas (field: teks) -- membalas atau menjelaskan sebuah catatan revisi. Balasan tidak mengubah status catatan. */
    public function balas($f3, $params) {
        $this->requireAuth();
        $layanan = '';
        $po = $this->muatPo($f3, $params, $layanan);
        if ($po === null) { return; }
        $nid = (int) ($params['nid'] ?? 0);
        $teks = trim((string) $f3->get('POST.teks'));
        if ($teks === '') { $this->json(['ok' => false, 'pesan' => 'Balasan tidak boleh kosong.'], 422); return; }
        if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) { $this->json(['ok' => false, 'pesan' => 'Balasan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422); return; }
        list($tahap, $sisi) = $this->sisiBalas($po, $layanan);
        if ($sisi === '') { $this->json(['ok' => false, 'pesan' => 'Balasan hanya bisa ditulis selama PO dalam proses revisi, oleh pihak yang terlibat.'], 403); return; }
        if (!self::siapkanTabelBalasan($this->db)) { $this->json(['ok' => false, 'pesan' => 'Tabel balasan belum bisa dibuat. Hubungi admin.'], 500); return; }
        $id = (int) $po['id'];
        try {
            $rows = $this->db->exec("SELECT id, bagian, state, ronde FROM po_revisi_catatan WHERE id = ? AND po_id = ? AND tahap = ? LIMIT 1", [1 => $nid, 2 => $id, 3 => $tahap]);
        } catch (\Throwable $e) {
            $this->json(['ok' => false, 'pesan' => 'Gagal membaca catatan.'], 500); return;
        }
        if (!$rows) { $this->json(['ok' => false, 'pesan' => 'Catatan tidak ditemukan.'], 404); return; }
        $c = $rows[0];
        if (!in_array((string) $c['state'], ['terbuka', 'selesai'], true)) { $this->json(['ok' => false, 'pesan' => 'Catatan ini belum dikirim.'], 422); return; }
        if ((int) $c['ronde'] !== self::rondeCatatan($po, $tahap)) { $this->json(['ok' => false, 'pesan' => 'Catatan ini bukan dari putaran revisi yang berjalan.'], 422); return; }
        $uid = (int) $this->getUserId();
        try {
            $this->db->exec("INSERT INTO po_catatan_balasan (catatan_id, po_id, sisi, teks, dibuat_oleh, created_at) VALUES (?, ?, ?, ?, ?, NOW())", [1 => $nid, 2 => $id, 3 => $sisi, 4 => $teks, 5 => $uid]);
        } catch (\Throwable $e) {
            error_log('[PO balasan] gagal menyimpan: ' . $e->getMessage());
            $this->json(['ok' => false, 'pesan' => 'Gagal menyimpan balasan.'], 500); return;
        }
        // kabari pihak lawan bicara
        try {
            $katim = self::idKatim($this->db, $layanan);
            $pembuat = [(int) ($po['created_by'] ?? 0)];
            $ppk = ($tahap === 'ppk') ? \PoRevisiPpkController::idPpk($this->db) : [];
            $tim = self::katimMengerjakan($po) ? $katim : array_merge($pembuat, $katim);
            $tujuan = ($sisi === 'ppk') ? $tim : array_merge($ppk, $sisi === 'katim' ? $pembuat : $katim);
            $namaPeran = ['ppk' => 'PPK BLU', 'katim' => 'Ketua Tim', 'pembuat' => 'Tim Kerja'][$sisi];
            self::kabari($this->db, array_values(array_unique(array_map('intval', $tujuan))), $id, 'Balasan catatan revisi',
                'PO ' . (string) ($po['nomor_po'] ?? '') . ': ' . self::nama() . ' (' . $namaPeran . ') membalas catatan pada bagian ' . self::labelBagian($c['bagian']) . '.', $layanan, 'tindakan');
        } catch (\Throwable $e) { error_log('[PO balasan] notifikasi gagal: ' . $e->getMessage()); }
        $bal = self::balasanDari($this->db, [$nid]);
        $this->json(['ok' => true, 'catatan_id' => $nid, 'balasan' => isset($bal[$nid]) ? $bal[$nid] : []]);
    }

    /** POST .../alur/catatan/@nid/balas/@bid (field: aksi = ubah | hapus, teks) -- penulis mengubah atau menghapus balasannya selama PO masih dalam proses revisi. */
    public function balasAksi($f3, $params) {
        $this->requireAuth();
        $layanan = '';
        $po = $this->muatPo($f3, $params, $layanan);
        if ($po === null) { return; }
        $nid = (int) ($params['nid'] ?? 0);
        $bid = (int) ($params['bid'] ?? 0);
        $aksi = (string) $f3->get('POST.aksi');
        list($tahap, $sisi) = $this->sisiBalas($po, $layanan);
        if ($sisi === '') { $this->json(['ok' => false, 'pesan' => 'Balasan hanya bisa diubah selama PO dalam proses revisi.'], 403); return; }
        if (!in_array($aksi, ['ubah', 'hapus'], true)) { $this->json(['ok' => false, 'pesan' => 'Aksi tidak dikenal.'], 422); return; }
        if (!self::siapkanTabelBalasan($this->db)) { $this->json(['ok' => false, 'pesan' => 'Tabel balasan belum bisa dibuat. Hubungi admin.'], 500); return; }
        $id = (int) $po['id'];
        $uid = (int) $this->getUserId();
        try {
            $bal = $this->db->exec("SELECT id, dibuat_oleh FROM po_catatan_balasan WHERE id = ? AND catatan_id = ? AND po_id = ? LIMIT 1", [1 => $bid, 2 => $nid, 3 => $id]);
        } catch (\Throwable $e) { $this->json(['ok' => false, 'pesan' => 'Gagal membaca balasan.'], 500); return; }
        if (!$bal) { $this->json(['ok' => false, 'pesan' => 'Balasan tidak ditemukan.'], 404); return; }
        if ((int) $bal[0]['dibuat_oleh'] !== $uid) { $this->json(['ok' => false, 'pesan' => 'Hanya penulis balasan yang bisa mengubah atau menghapusnya.'], 403); return; }
        try {
            if ($aksi === 'ubah') {
                $teks = trim((string) $f3->get('POST.teks'));
                if ($teks === '') { $this->json(['ok' => false, 'pesan' => 'Balasan tidak boleh kosong.'], 422); return; }
                if (mb_strlen($teks, 'UTF-8') > self::CATATAN_MAKS) { $this->json(['ok' => false, 'pesan' => 'Balasan terlalu panjang (maksimal ' . self::CATATAN_MAKS . ' karakter).'], 422); return; }
                $this->db->exec("UPDATE po_catatan_balasan SET teks = ? WHERE id = ? AND dibuat_oleh = ?", [1 => $teks, 2 => $bid, 3 => $uid]);
            } else {
                $this->db->exec("DELETE FROM po_catatan_balasan WHERE id = ? AND dibuat_oleh = ?", [1 => $bid, 2 => $uid]);
            }
        } catch (\Throwable $e) {
            error_log('[PO balasan] gagal mengubah: ' . $e->getMessage());
            $this->json(['ok' => false, 'pesan' => 'Gagal menyimpan perubahan balasan.'], 500); return;
        }
        $semua = self::balasanDari($this->db, [$nid]);
        $this->json(['ok' => true, 'catatan_id' => $nid, 'balasan' => isset($semua[$nid]) ? $semua[$nid] : []]);
    }

    /**
     * POST .../alur/aksi (aksi = kirim_revisi): yang sedang merevisi PO mengirim hasil revisinya langsung dari slide.
     * Aturannya sama dengan tombol Kirim di halaman Edit PO: semua catatan per bagian harus sudah ditandai diperbaiki;
     * Ketua Tim yang mengerjakan sendiri revisi PPK BLU langsung kembali ke PPK BLU, selain itu masuk review Ketua Tim.
     */
    protected function kirimRevisiDariSlide(array $po, $layanan, array $st) {
        if (($st['keadaan'] ?? '') !== 'perlu_revisi' || empty($st['bisa_edit'])) {
            $this->json(['ok' => false, 'pesan' => 'Anda tidak berhak mengirim revisi ini, atau tahapnya sudah berubah. Muat ulang halaman.'], 403);
            return;
        }
        $id = (int) $po['id'];
        $mintaDari = (string) ($po['minta_dari'] ?? '');
        if ($mintaDari !== 'kabalai' && self::catatanPerBagian($layanan)) {
            $tahan = $mintaDari === 'ppk'
                ? self::catatanBelumSelesai($this->db, $id, (int) ($po['ronde_ppk'] ?? 0), 'ppk')
                : self::catatanBelumSelesai($this->db, $id, (int) ($po['ronde_revisi'] ?? 0));
            if ($tahan > 0) {
                $this->json(['ok' => false, 'pesan' => 'Masih ' . $tahan . ' catatan yang belum ditandai sudah diperbaiki. Tandai dulu, lalu kirim lagi.'], 422);
                return;
            }
        }
        $katimSendiri = self::katimMengerjakan($po);
        if ($katimSendiri) {
            if (self::kirimKatimKePpk($this->db, $po, (int) $this->getUserId()) < 1) {
                $this->json(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
                return;
            }
        } else {
            self::masukReview($this->db, $layanan, $id, true, (string) ($po['nomor_po'] ?? ''));
        }
        $po2 = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => $id]);
        $this->json([
            'ok' => true,
            'pesan' => 'Revisi PO dikirim ke ' . ($katimSendiri ? 'PPK BLU' : 'Ketua Tim') . '.',
            'state' => $po2 ? $this->bangunState($po2[0], $layanan) : [],
            'status' => $po2 ? (string) $po2[0]['status'] : '',
        ]);
    }
}
