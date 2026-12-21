<?php
/**
 * MasterTimPelaksanaController -- Data Master "Tim Pelaksana PO" + "Jabatan Pelaksana PO".
 *
 * - Jabatan Pelaksana PO dikelola di MasterJabatanPelaksanaController (file terpisah). Jabatan dicatat PER LAYANAN
 *   (po_jabatan_pelaksana.layanan), sama seperti anggota tim, jadi tidak tercampur antar layanan.
 * - Tim Pelaksana PO (po_tim_pelaksana): pegawai + layanan + status aktif (TANPA jabatan; jabatan dipilih
 *   langsung di form PO dari Master Jabatan Pelaksana PO layanan yang sama). Aksi di tabel hanya hapus (tidak ada ubah).
 *     Superadmin   : semua layanan.
 *     Ketua Tim    : otomatis terkunci ke layanannya sendiri, boleh tambah/ubah/hapus.
 *     Tim Kerja    : terkunci ke layanannya, HANYA LIHAT (ubah konstanta TIM_KERJA_KELOLA kalau mau boleh kelola).
 * - Dipakai form PO lewat MasterTimPelaksanaController::ambilAktif($db, $divisi)
 *   (sudah dipanggil PoKegiatanController::ambilMasterPelaksanaUntukPo).
 *
 *   GET  /master-tim-pelaksana                      halaman Tim Pelaksana
 *   POST /master-tim-pelaksana/tambah               layanan, items=[{peg}]      (bisa banyak sekaligus)
 *   POST /master-tim-pelaksana/ubah                 (dinonaktifkan: anggota tidak punya data yang bisa diubah)
 *   POST /master-tim-pelaksana/hapus                ids=[..]
 *   POST /master-tim-pelaksana/@id/aktif            aktif=0|1
 *
 * Sinkron dari Data Pengguna: pengguna yang terdaftar di Data Pengguna dengan layanan OPTI Selulosa / OPTI Lingkungan (role Ketua Tim / Tim Kerja)
 * otomatis masuk ke Tim Pelaksana layanan itu (sumber = 'pengguna'). Kalau role-nya dicabut di Data Pengguna, anggota itu jadi NONAKTIF (tidak dihapus,
 * nonaktif_oleh = 'pengguna'); kalau didaftarkan lagi, aktif kembali. Anggota yang ditambah manual (sumber = 'manual') tidak disentuh sinkron,
 * dan tambah / nonaktif / hapus di Tim Pelaksana tidak mengubah Data Pengguna. Lihat sinkronDariPengguna().
 *
 * Riwayat data: po_tim_pelaksana & po_jabatan_pelaksana punya kolom updated_at (terisi tiap diaktifkan / dinonaktifkan / diubah)
 * dan deleted_at (soft delete: baris yang "dihapus" TIDAK dibuang dari DB, hanya diberi deleted_at dan tidak ditampilkan lagi).
 *
 * Kompatibel PHP 7.2.
 */
class MasterTimPelaksanaController extends Controller {

    /** true = Tim Kerja boleh tambah/ubah/hapus di layanannya sendiri. */
    const TIM_KERJA_KELOLA = false;

    /** role PIC PO (Tim PO layanan) => layanan yang dikunci untuknya */
    protected static $ROLE_PIC = [
        'tim_kerja_pengujian' => 'pengujian', 'tim_kerja_kalibrasi' => 'kalibrasi', 'tim_kerja_sertifikasi' => 'sertifikasi',
        'tim_kerja_pendampingan' => 'pendampingan', 'tim_kerja_inspeksi' => 'inspeksi', 'tim_kerja_profisiensi' => 'profisiensi',
    ];

    /** kunci layanan => label */
    protected static $LAYANAN = [
        'selulosa'     => 'OPTI Selulosa',
        'lingkungan'   => 'OPTI Lingkungan',
        'pengujian'    => 'Pengujian',
        'kalibrasi'    => 'Kalibrasi',
        'sertifikasi'  => 'Sertifikasi',
        'pendampingan' => 'Pendampingan Teknis',
        'inspeksi'     => 'Inspeksi',
        'profisiensi'  => 'Uji Profisiensi',
    ];

    /* ============================================================
     * AKSES
     * ============================================================ */

    /** Layanan yang terkunci untuk user ini ('' = bebas / superadmin, null = tidak punya akses). */
    protected function layananTerkunci() {
        if ($this->isSuperadmin()) { return ''; }
        $role = $this->getUserRole();
        if ($role === 'ketua_tim') {
            $l = strtolower(trim((string) $this->getUserLayanan()));
        } elseif ($role === 'tim_kerja') {
            $l = strtolower(trim((string) $this->getDivisiTimKerja()));
        } elseif (isset(self::$ROLE_PIC[$role])) {
            // PIC PO layanan (Pengujian, Kalibrasi, Sertifikasi, dst.): terkunci ke layanannya sendiri
            $l = self::$ROLE_PIC[$role];
        } else {
            return null;
        }
        return isset(self::$LAYANAN[$l]) ? $l : null;
    }

    protected function bisaKelola() {
        if ($this->isSuperadmin()) { return true; }
        $role = $this->getUserRole();
        if ($role === 'ketua_tim') { return $this->layananTerkunci() !== null; }
        if ($role === 'tim_kerja') { return self::TIM_KERJA_KELOLA && $this->layananTerkunci() !== null; }
        // PIC PO Pengujian (yang membuat PO) boleh menambah/mengelola anggota tim layanan Pengujian saja (terkunci lewat layananTerkunci())
        if (isset(self::$ROLE_PIC[$role])) { return $this->layananTerkunci() === self::$ROLE_PIC[$role]; }
        return false;
    }

    protected function izinkan($json = false, $tulis = false, $khususSuperadmin = false) {
        $this->requireAuth();
        $lock = $this->layananTerkunci();
        $ok = ($lock !== null);
        if ($ok && $tulis) { $ok = $this->bisaKelola(); }
        if ($ok && $khususSuperadmin) { $ok = $this->isSuperadmin(); }
        if ($ok) { return; }
        if ($json) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses untuk aksi ini.'], 403); }
        $this->setFlashError('Anda tidak punya akses ke halaman Master Tim Pelaksana PO.');
        $this->f3->reroute('/dashboard');
        exit;
    }

    protected function keluarkanJson($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /* ============================================================
     * SKEMA (dibuat otomatis kalau belum ada)
     * ============================================================ */

    protected function pastikanSkema() {
        try {
            $this->db->exec("CREATE TABLE IF NOT EXISTS po_jabatan_pelaksana (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT, layanan VARCHAR(30) NOT NULL DEFAULT '', nama VARCHAR(80) NOT NULL, aktif TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY uq_jabatan_layanan_nama (layanan, nama)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->migrasiJabatanPerLayanan();
            $this->db->exec("CREATE TABLE IF NOT EXISTS po_tim_pelaksana (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT, id_user INT NOT NULL, layanan VARCHAR(30) NOT NULL,
                id_jabatan INT UNSIGNED NOT NULL DEFAULT 0, aktif TINYINT(1) NOT NULL DEFAULT 1, created_by INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id),
                UNIQUE KEY uq_user_layanan (id_user, layanan), KEY idx_layanan (layanan, aktif)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // tabel lama: id_jabatan dulu wajib diisi; sekarang anggota tidak punya jabatan -> beri default 0
            $kol = $this->db->exec("SHOW COLUMNS FROM po_tim_pelaksana LIKE 'id_jabatan'");
            if (!empty($kol[0]) && !isset($kol[0]['Default'])) {
                $this->db->exec("ALTER TABLE po_tim_pelaksana MODIFY id_jabatan INT UNSIGNED NOT NULL DEFAULT 0");
            }
            $this->migrasiSoftDelete();
            $n = $this->db->exec("SELECT COUNT(*) AS n FROM po_jabatan_pelaksana");
            if ((int) ($n[0]['n'] ?? 0) === 0) {
                foreach (array_keys(self::$LAYANAN) as $k) {
                    $this->db->exec("INSERT IGNORE INTO po_jabatan_pelaksana (layanan, nama) VALUES (?, 'Penanggung Jawab'), (?, 'Ketua Pelaksana'), (?, 'Anggota')", [1 => $k, 2 => $k, 3 => $k]);
                }
            }
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Tabel jabatan lama = satu daftar bersama. Sekarang per layanan: kolom layanan ditambah, kunci unik nama diganti
     * (layanan, nama), dan tiap jabatan lama disalin ke SEMUA layanan (supaya pilihan di form PO tidak berkurang),
     * lalu baris lama (layanan kosong) dihapus. Aman dijalankan berulang.
     */
    protected function migrasiJabatanPerLayanan() {
        $kol = $this->db->exec("SHOW COLUMNS FROM po_jabatan_pelaksana LIKE 'layanan'");
        if (empty($kol)) {
            $this->db->exec("ALTER TABLE po_jabatan_pelaksana ADD COLUMN layanan VARCHAR(30) NOT NULL DEFAULT '' AFTER id");
        }
        $baru = $this->db->exec("SHOW INDEX FROM po_jabatan_pelaksana WHERE Key_name IN ('uq_jabatan_layanan_nama', 'uq_jabatan_layanan_nama_del')");
        if (empty($baru)) {
            $lama = $this->db->exec("SHOW INDEX FROM po_jabatan_pelaksana WHERE Key_name = 'uq_jabatan_nama'");
            if (!empty($lama)) {
                $this->db->exec("ALTER TABLE po_jabatan_pelaksana DROP INDEX uq_jabatan_nama, ADD UNIQUE KEY uq_jabatan_layanan_nama (layanan, nama)");
            } else {
                $this->db->exec("ALTER TABLE po_jabatan_pelaksana ADD UNIQUE KEY uq_jabatan_layanan_nama (layanan, nama)");
            }
        }
        $umum = $this->db->exec("SELECT nama, aktif FROM po_jabatan_pelaksana WHERE layanan = '' ORDER BY id ASC");
        if (!empty($umum)) {
            foreach (array_keys(self::$LAYANAN) as $k) {
                foreach ($umum as $r) {
                    $this->db->exec("INSERT INTO po_jabatan_pelaksana (layanan, nama, aktif)
                                     SELECT ?, ?, ? FROM DUAL
                                      WHERE NOT EXISTS (SELECT 1 FROM po_jabatan_pelaksana x WHERE x.layanan = ? AND x.nama = ?)",
                        [1 => $k, 2 => $r['nama'], 3 => (int) $r['aktif'], 4 => $k, 5 => $r['nama']]);
                }
            }
            $this->db->exec("DELETE FROM po_jabatan_pelaksana WHERE layanan = ''");
        }
    }

    /**
     * Soft delete + riwayat ubah untuk kedua tabel master. Aman dijalankan berulang:
     *  - kolom updated_at (kapan terakhir diaktifkan / dinonaktifkan / diubah) dan deleted_at (kapan "dihapus") ditambah bila belum ada;
     *  - kunci unik lama ((id_user, layanan) / (layanan, nama)) diganti dengan versi yang ikut deleted_at, supaya baris yang sudah
     *    "dihapus" tidak menghalangi pegawai / nama jabatan yang sama ditambahkan lagi. Pencegahan dobel untuk data yang masih tampil
     *    dilakukan di kode (tambah / ubah), bukan oleh kunci unik.
     */
    protected function migrasiSoftDelete() {
        $tabel = [
            'po_tim_pelaksana'      => ['uq_user_layanan',          'uq_user_layanan_del',          '(id_user, layanan, deleted_at)'],
            'po_jabatan_pelaksana'  => ['uq_jabatan_layanan_nama',  'uq_jabatan_layanan_nama_del',  '(layanan, nama, deleted_at)'],
        ];
        foreach ($tabel as $t => $k) {
            $u = $this->db->exec("SHOW COLUMNS FROM $t LIKE 'updated_at'");
            if (empty($u)) { $this->db->exec("ALTER TABLE $t ADD COLUMN updated_at DATETIME NULL DEFAULT NULL AFTER created_at"); }
            $d = $this->db->exec("SHOW COLUMNS FROM $t LIKE 'deleted_at'");
            if (empty($d)) { $this->db->exec("ALTER TABLE $t ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL AFTER updated_at"); }
            if ($t === 'po_tim_pelaksana') {
                $s = $this->db->exec("SHOW COLUMNS FROM $t LIKE 'sumber'");
                if (empty($s)) { $this->db->exec("ALTER TABLE $t ADD COLUMN sumber VARCHAR(12) NOT NULL DEFAULT 'manual'"); }
                $n = $this->db->exec("SHOW COLUMNS FROM $t LIKE 'nonaktif_oleh'");
                if (empty($n)) { $this->db->exec("ALTER TABLE $t ADD COLUMN nonaktif_oleh VARCHAR(12) NULL DEFAULT NULL"); }
                // anggota di luar daftar pegawai (mis. tim driver): nama diketik sendiri, id_user diisi negatif (-id baris) supaya unik dan tidak bentrok dengan pegawai
                $m = $this->db->exec("SHOW COLUMNS FROM $t LIKE 'nama_manual'");
                if (empty($m)) { $this->db->exec("ALTER TABLE $t ADD COLUMN nama_manual VARCHAR(120) NULL DEFAULT NULL"); }
            }
            $baru = $this->db->exec("SHOW INDEX FROM $t WHERE Key_name = '" . $k[1] . "'");
            if (empty($baru)) {
                $lama = $this->db->exec("SHOW INDEX FROM $t WHERE Key_name = '" . $k[0] . "'");
                if (!empty($lama)) {
                    $this->db->exec("ALTER TABLE $t DROP INDEX " . $k[0] . ", ADD UNIQUE KEY " . $k[1] . " " . $k[2]);
                } else {
                    $this->db->exec("ALTER TABLE $t ADD UNIQUE KEY " . $k[1] . " " . $k[2]);
                }
            }
        }
    }

    /* ============================================================
     * DATA
     * ============================================================ */

    protected function dataTim() {
        $lock = $this->layananTerkunci();
        // 'off' = pegawainya tidak aktif di Data Pengguna (tb_arsipuser.status bukan 1). Barisnya tetap tampil (abu-abu), tidak bisa diubah.
        // [PENTING] status itu tinyint: jangan dibandingkan dengan teks ('aktif'), karena MySQL membaca teks itu sebagai 0 sehingga status 0 ikut lolos.
        $sql = "SELECT id, id_user, layanan, id_jabatan, aktif, sumber, nama_manual,
                       (CASE WHEN nama_manual IS NOT NULL THEN 0
                             WHEN EXISTS (SELECT 1 FROM tb_arsipuser u WHERE u.id_user = po_tim_pelaksana.id_user AND u.status = 1) THEN 0 ELSE 1 END) AS off
                  FROM po_tim_pelaksana
                 WHERE deleted_at IS NULL";
        $par = [];
        if ($lock) { $sql .= " AND layanan = ?"; $par[1] = $lock; }
        $sql .= " ORDER BY id ASC";
        $out = [];
        foreach ($this->db->exec($sql, $par) as $r) {
            $out[] = ['id' => (int) $r['id'], 'peg' => (int) $r['id_user'], 'lay' => $r['layanan'],
                      'jab' => (int) $r['id_jabatan'], 'aktif' => (int) $r['aktif'], 'sumber' => (string) $r['sumber'],
                      'off' => (int) $r['off'], 'nm' => (string) $r['nama_manual'], 'manual' => ($r['nama_manual'] !== null && $r['nama_manual'] !== '') ? 1 : 0];
        }
        return $out;
    }

    /** Jabatan per layanan. Ketua Tim / Tim Kerja hanya melihat layanannya sendiri; Superadmin semuanya. */
    protected function dataJabatan() {
        $lock = $this->layananTerkunci();
        $sql = "SELECT id, layanan, nama, aktif FROM po_jabatan_pelaksana WHERE deleted_at IS NULL";
        $par = [];
        if ($lock) { $sql .= " AND layanan = ?"; $par[1] = $lock; }
        $sql .= " ORDER BY id ASC";
        $out = [];
        foreach ($this->db->exec($sql, $par) as $r) {
            $out[] = ['id' => (int) $r['id'], 'lay' => (string) $r['layanan'], 'nama' => $r['nama'], 'aktif' => (int) $r['aktif']];
        }
        return $out;
    }

    protected function dataPegawai() {
        $out = [];
        // 's' = status pegawai (1 = aktif). Semua pegawai tetap dikirim supaya nama anggota lama tetap terbaca di tabel,
        // tetapi pilihan pegawai (dropdown & daftar centang) hanya menampilkan yang status = 1.
        foreach ($this->db->exec("SELECT id_user, nama_user, (CASE WHEN status = 1 THEN 1 ELSE 0 END) AS s FROM tb_arsipuser ORDER BY nama_user ASC") as $r) {
            $out[] = ['id' => (int) $r['id_user'], 'n' => (string) $r['nama_user'], 's' => (int) $r['s']];
        }
        return $out;
    }

    protected function dataLayanan() {
        $lock = $this->layananTerkunci();
        $out = [];
        foreach (self::$LAYANAN as $k => $v) {
            if ($lock === '' || $lock === $k) { $out[] = [$k, $v]; }
        }
        return $out;
    }

    protected function keluarkanState($pesan) {
        $this->keluarkanJson(['ok' => true, 'pesan' => $pesan, 'tim' => $this->dataTim(), 'jab' => $this->dataJabatan()]);
    }

    /** Huruf kecil untuk pencarian di sisi klien (data-cari). */
    protected function kecil($t) {
        return function_exists('mb_strtolower') ? mb_strtolower((string) $t, 'UTF-8') : strtolower((string) $t);
    }

    /** Baris tabel Tim Pelaksana yang siap di-<repeat> di view (nama sudah di-join). */
    protected function barisTim() {
        $peg = [];
        foreach ($this->dataPegawai() as $p) { $peg[$p['id']] = $p['n']; }
        $out = [];
        $no = 0;
        foreach ($this->dataTim() as $t) {
            $no++;
            $nama = $t['manual'] ? $t['nm'] : (isset($peg[$t['peg']]) ? $peg[$t['peg']] : '(pegawai dihapus)');
            $out[] = [
                'id'        => $t['id'],
                'no'        => $no,
                'peg'       => $t['peg'],
                'pegawai'   => $nama,
                'cari'      => $this->kecil($nama),
                'lay'       => $t['lay'],
                'layanan'   => isset(self::$LAYANAN[$t['lay']]) ? self::$LAYANAN[$t['lay']] : $t['lay'],
                // pegawai nonaktif di Data Pengguna dianggap nonaktif di tampilan (masuk tab Nonaktif), tapi tidak bisa diubah / dihapus
                'aktif'     => $t['off'] ? 0 : (int) $t['aktif'],
                'off'       => (int) $t['off'],
                'manual'    => (int) $t['manual'],
                'sumber'    => $t['sumber'],
                'judul_ck'  => $t['off'] ? 'Pegawai nonaktif di Data Pengguna' : ($t['aktif'] ? 'Nonaktifkan dulu untuk memilih' : ''),
                'judul_hps' => $t['off'] ? 'Pegawai nonaktif di Data Pengguna' : ($t['aktif'] ? 'Nonaktifkan dulu untuk menghapus' : 'Hapus'),
                'kunci_hps' => ($t['off'] || $t['aktif']) ? 1 : 0,
            ];
        }
        return $out;
    }

    protected function json($v) {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** Layanan Data Pengguna yang ikut disinkronkan ke Tim Pelaksana PO (role: Ketua Tim & Tim Kerja layanan itu). */
    protected static $SINKRON_LAYANAN = ['selulosa', 'lingkungan', 'kalibrasi', 'pendampingan'];

    /** Layanan di atas yang Tim Kerja-nya juga mencakup role Tim PO (pic_po_<layanan> / tim_po_<layanan>). Selulosa & Lingkungan tidak berubah. */
    protected static $SINKRON_PIC_PO = ['kalibrasi', 'pendampingan'];

    /**
     * Samakan Tim Pelaksana dengan Data Pengguna (opti_user_map). Aman dipanggil berulang; tidak melempar error.
     *  - pengguna aktif di layanan selulosa / lingkungan yang belum ada di Tim -> ditambahkan (aktif, sumber 'pengguna');
     *  - anggota sumber 'pengguna' yang rolenya dicabut -> dinonaktifkan (nonaktif_oleh 'pengguna'), TIDAK dihapus;
     *  - anggota yang dinonaktifkan karena dicabut lalu didaftarkan lagi -> aktif kembali;
     *  - anggota sumber 'manual', anggota yang dinonaktifkan manual oleh Ketua Tim, dan anggota yang sudah dihapus tidak disentuh.
     * Kalau kolom baru belum ada (halaman Master belum pernah dibuka sesudah update), sinkron dilewati dulu.
     */
    public static function sinkronDariPengguna($db) {
        try {
            $kol = $db->exec("SHOW COLUMNS FROM po_tim_pelaksana LIKE 'nonaktif_oleh'");
            if (empty($kol)) { return; }
            $kol = $db->exec("SHOW COLUMNS FROM po_tim_pelaksana LIKE 'deleted_at'");
            if (empty($kol)) { return; }
            if (!class_exists('PenggunaController')) { return; }
            $lay = "'" . implode("','", self::$SINKRON_LAYANAN) . "'";
            // Siapa saja yang "terdaftar" dihitung SAMA dengan daftar di halaman Data Pengguna: role dari tb_arsipuser.si_opti
            // (atau jabatan struktural bila si_opti kosong) digabung dengan role aktif di opti_user_map.
            $struktural = [170 => 'ketua_tim_selulosa', 180 => 'tim_kerja_selulosa', 190 => 'ketua_tim_lingkungan',
                           150 => 'ketua_tim_kalibrasi', 210 => 'ketua_tim_pendampingan'];
            $kunci = [];
            foreach (self::$SINKRON_LAYANAN as $lk) {
                $kunci['ketua_tim_' . $lk] = $lk;
                $kunci['tim_kerja_' . $lk] = $lk;
                if (in_array($lk, self::$SINKRON_PIC_PO, true)) { $kunci['pic_po_' . $lk] = $lk; }
            }
            $dipakai = [];
            // Pegawai berstatus tidak aktif (status 0) tidak ikut dimasukkan ke Tim Pelaksana.
            $nonaktif = [];
            foreach ($db->exec("SELECT id_user FROM tb_arsipuser WHERE status IS NULL OR status <> 1") as $x) { $nonaktif[(int) $x['id_user']] = 1; }
            $tandai = function ($uid, $roleKey) use (&$dipakai, $kunci, $nonaktif) {
                if (isset($nonaktif[(int) $uid])) { return; }
                $roleKey = \PenggunaController::normalizeRoleKey((string) $roleKey);
                if (isset($kunci[$roleKey])) { $dipakai[(int) $uid . '|' . $kunci[$roleKey]] = 1; }
            };
            foreach ($db->exec("SELECT id_user, si_opti, id_struktural_tim FROM tb_arsipuser") as $u) {
                $si = trim((string) $u['si_opti']);
                $st = (int) $u['id_struktural_tim'];
                if ($si !== '' && $si !== 'user') {
                    // si_opti bisa berisi beberapa role dipisah koma
                    $toks = explode(',', $si);
                    foreach ($toks as $tok) { if (trim($tok) !== '') { $tandai($u['id_user'], $tok); } }
                    // jabatan struktural ketua tim tetap dihitung bila role pertamanya kosong / ketua tim (sama seperti penentuan role saat login)
                    $t0 = strtolower(trim($toks[0]));
                    if (isset($struktural[$st]) && (strpos($t0, 'ketua_tim') === 0 || strpos($t0, 'katim') === 0)) { $tandai($u['id_user'], $struktural[$st]); }
                } elseif (isset($struktural[$st])) { $tandai($u['id_user'], $struktural[$st]); }
            }
            foreach ($db->exec("SELECT id_user, role, jenis_layanan FROM opti_user_map WHERE is_active = 1 AND status_tampil = 'show'") as $m) {
                $tandai($m['id_user'], \PenggunaController::mapEntryToRoleKey(trim((string) $m['role']), trim((string) $m['jenis_layanan'])));
            }
            // Layanan baru (Kalibrasi, Pendampingan): baca role PERSIS seperti saat user login (ArsipUser::resolveUserRoleAndLayanan),
            // supaya Tim PO / Tim Kerja yang tersimpan dalam bentuk lain (mis. si_opti 'tim_kerja' + layanan di opti_user_map) tetap terbaca.
            if (class_exists('ArsipUser')) {
                $petaMap = [];
                foreach ($db->exec("SELECT id_user, role, jenis_layanan FROM opti_user_map WHERE is_active = 1 AND status_tampil = 'show'") as $m) {
                    $petaMap[(int) $m['id_user']][] = $m;
                }
                foreach ($db->exec("SELECT * FROM tb_arsipuser") as $u) {
                    $varian = [[]];
                    if (!empty($petaMap[(int) $u['id_user']])) {
                        foreach ($petaMap[(int) $u['id_user']] as $m) { $varian[] = ['jenis_layanan' => (string) $m['jenis_layanan'], 'role' => (string) $m['role']]; }
                    }
                    foreach ($varian as $v) {
                        try {
                            $res = \ArsipUser::resolveUserRoleAndLayanan(array_merge($u, $v));
                        } catch (\Throwable $e0) { continue; }
                        $lk = strtolower((string) $res['jenis_layanan_opti']);
                        if (in_array($lk, self::$SINKRON_PIC_PO, true) && in_array($res['role'], ['ketua_tim', 'tim_kerja'], true)) {
                            $tandai($u['id_user'], $res['role'] . '_' . $lk);
                        }
                    }
                }
            }

            $ada = $db->exec("SELECT id, id_user, layanan, aktif, sumber, nonaktif_oleh, deleted_at FROM po_tim_pelaksana WHERE layanan IN ($lay)");
            $hidup = []; $terhapus = [];
            foreach ($ada as $r) {
                $k = (int) $r['id_user'] . '|' . $r['layanan'];
                if ($r['deleted_at'] === null) { $hidup[$k] = $r; } else { $terhapus[$k] = 1; }
            }

            foreach ($dipakai as $k => $v) {
                list($uid, $l) = explode('|', $k);
                if (!isset($hidup[$k])) {
                    if (isset($terhapus[$k])) { continue; }   // pernah sengaja dihapus dari Tim -> tidak dimasukkan lagi otomatis
                    try {
                        $db->exec("INSERT INTO po_tim_pelaksana (id_user, layanan, id_jabatan, aktif, sumber, created_by) VALUES (?, ?, 0, 1, 'pengguna', NULL)", [1 => (int) $uid, 2 => $l]);
                    } catch (\Throwable $eIns) {
                        error_log('[Tim Pelaksana] sinkron gagal menambah user ' . (int) $uid . ' (' . $l . '): ' . $eIns->getMessage());
                    }
                } elseif ((int) $hidup[$k]['aktif'] === 0 && $hidup[$k]['nonaktif_oleh'] === 'pengguna') {
                    $db->exec("UPDATE po_tim_pelaksana SET aktif = 1, nonaktif_oleh = NULL, updated_at = NOW() WHERE id = ?", [1 => (int) $hidup[$k]['id']]);
                }
            }
            foreach ($hidup as $k => $r) {
                if ($r['sumber'] === 'pengguna' && (int) $r['aktif'] === 1 && !isset($dipakai[$k])) {
                    $db->exec("UPDATE po_tim_pelaksana SET aktif = 0, nonaktif_oleh = 'pengguna', updated_at = NOW() WHERE id = ?", [1 => (int) $r['id']]);
                }
            }
        } catch (\Throwable $e) {
            // sinkron bersifat tambahan: jangan sampai mengganggu halaman / form PO
        }
    }

    /**
     * Dipakai form PO: anggota tim pelaksana AKTIF di satu layanan.
     * Format tiap baris: nama saja (jabatan & tugas dikosongkan; jabatan dipilih sendiri di form PO).
     */
    public static function ambilAktif($db, $divisi) {
        $d = strtolower(trim((string) $divisi));
        if (!isset(self::$LAYANAN[$d])) { return []; }
        self::sinkronDariPengguna($db);
        try {
            $rows = $db->exec(
                "SELECT u.nama_user AS nama
                   FROM po_tim_pelaksana t
                   JOIN tb_arsipuser u ON u.id_user = t.id_user
                  WHERE t.layanan = ? AND t.aktif = 1
                    AND u.status = 1
                  ORDER BY u.nama_user ASC", [1 => $d]);
        } catch (\Exception $e) {
            return [];
        }
        // anggota di luar daftar pegawai (kolom nama_manual baru ada setelah halaman master dibuka sekali); gagal -> abaikan saja
        try {
            $kolM = $db->exec("SHOW COLUMNS FROM po_tim_pelaksana LIKE 'nama_manual'");
            if (!empty($kolM)) {
                $man = $db->exec("SELECT nama_manual AS nama FROM po_tim_pelaksana
                                   WHERE layanan = ? AND aktif = 1 AND deleted_at IS NULL AND nama_manual IS NOT NULL AND nama_manual <> ''", [1 => $d]);
                foreach ($man as $m) { $rows[] = ['nama' => (string) $m['nama']]; }
                usort($rows, function ($a, $b) { return strcasecmp((string) $a['nama'], (string) $b['nama']); });
            }
        } catch (\Exception $e) { /* tetap pakai daftar pegawai */ }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['nama' => (string) $r['nama'], 'jabatan' => '', 'tugas_tanggung_jawab' => ''];
        }
        return $out;
    }

    /**
     * Dipakai form PO: nama jabatan AKTIF milik satu layanan (urut sesuai Master Jabatan) buat pilihan kolom jabatan/tugas.
     * Jabatan tiap layanan terpisah; layanan kosong / tidak dikenal -> [].
     */
    public static function ambilJabatanAktif($db, $divisi = '') {
        $d = strtolower(trim((string) $divisi));
        if (!isset(self::$LAYANAN[$d])) { return []; }
        try {
            $rows = $db->exec("SELECT nama FROM po_jabatan_pelaksana WHERE aktif = 1 AND layanan = ? ORDER BY id ASC", [1 => $d]);
        } catch (\Exception $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) { $out[] = (string) $r['nama']; }
        return $out;
    }

    /* ============================================================
     * HALAMAN
     * ============================================================ */

    /** GET /master-tim-pelaksana */
    public function index($f3) {
        $this->izinkan();
        $ok = $this->pastikanSkema();
        if ($ok) { self::sinkronDariPengguna($this->db); }
        $lock = $this->layananTerkunci();
        $kelola = $this->bisaKelola();
        $cfg = ['su' => $this->isSuperadmin(), 'kelola' => $kelola, 'lock' => (string) $lock, 'hal' => 'tim'];

        $rows = $ok ? $this->barisTim() : [];
        $aktif = 0;
        foreach ($rows as $r) { if ($r['aktif']) { $aktif++; } }

        $layOpts = [];
        foreach ($this->dataLayanan() as $l) { $layOpts[] = ['k' => $l[0], 'v' => $l[1]]; }

        if ($this->isSuperadmin()) {
            $sub = 'Daftar nama pegawai yang bisa dipilih di bagian Tim Pelaksana pada form PO. Jabatan dipilih langsung di form PO (daftar jabatannya dikelola di menu Jabatan Pelaksana PO).';
        } else {
            $nama = isset(self::$LAYANAN[$lock]) ? self::$LAYANAN[$lock] : '';
            $sub = 'Daftar tim pelaksana layanan ' . $nama . '.' . ($kelola ? ' Tambahkan pegawai yang masuk tim ini.' : ' Anda hanya bisa melihat daftar ini.');
        }

        // tabel di view dirender dengan <repeat> dari variabel *_rows; *_json hanya bahan form Tambah/Ubah
        $f3->set('mtp_tim_rows',     $rows);
        $f3->set('mtp_n_semua',      count($rows));
        $f3->set('mtp_n_aktif',      $aktif);
        $f3->set('mtp_n_non',        count($rows) - $aktif);
        $f3->set('mtp_lay_opts',     $layOpts);
        $f3->set('mtp_lock',         (string) $lock);
        $f3->set('mtp_kelola',       $kelola);
        $f3->set('mtp_subjudul',     $sub);
        $f3->set('mtp_pegawai_json', $this->json($ok ? $this->dataPegawai() : []));
        $f3->set('mtp_layanan_json', $this->json($this->dataLayanan()));
        $f3->set('mtp_tim_json',     $this->json($ok ? $this->dataTim() : []));
        $f3->set('mtp_cfg_json',     $this->json($cfg));
        $f3->set('error_message',    $ok ? null : 'Tabel master belum bisa dibuat otomatis (izin CREATE TABLE kurang). Jalankan migration_master_tim_pelaksana.sql.');
        $this->render('master-tim-pelaksana/index.html', 'Master Tim Pelaksana PO', 'master_tim_pelaksana');
    }

    /* ============================================================
     * TIM PELAKSANA
     * ============================================================ */

    /** POST /master-tim-pelaksana/tambah */
    public function tambah($f3) {
        $this->izinkan(true, true);
        $this->pastikanSkema();
        $lock = $this->layananTerkunci();
        $lay = $lock ?: strtolower(trim((string) $f3->get('POST.layanan')));
        if (!isset(self::$LAYANAN[$lay])) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Layanan tidak valid.'], 422); }

        $items = json_decode((string) $f3->get('POST.items'), true);
        if (!is_array($items) || !count($items)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Isi minimal satu anggota.'], 422); }

        $sudahPeg = [];
        $manual = [];   // anggota di luar daftar pegawai: nama diketik sendiri
        $namaPegawai = [];
        foreach ($this->db->exec("SELECT nama_user FROM tb_arsipuser WHERE status = 1") as $x) { $namaPegawai[$this->kecil(trim(preg_replace('/\s+/', ' ', (string) $x['nama_user'])))] = 1; }
        foreach ($items as $it) {
            if (isset($it['nama']) && (!isset($it['peg']) || (int) $it['peg'] <= 0)) {
                $nm = trim(preg_replace('/\s+/', ' ', (string) $it['nama']));
                if ($nm === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada baris di luar daftar yang namanya belum diisi.'], 422); }
                if (mb_strlen($nm) > 100) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Nama maksimal 100 karakter: "' . $nm . '".'], 422); }
                $kn = $this->kecil($nm);
                if (isset($namaPegawai[$kn])) { $this->keluarkanJson(['ok' => false, 'pesan' => '"' . $nm . '" sudah ada di daftar pegawai. Pilih dari daftar pegawai, jangan diketik manual.'], 422); }
                if (isset($manual[$kn])) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Nama "' . $nm . '" diisi dua kali.'], 422); }
                $manual[$kn] = $nm;
                continue;
            }
            $peg = (int) (isset($it['peg']) ? $it['peg'] : 0);
            if ($peg <= 0) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada baris yang belum lengkap.'], 422); }
            if (isset($sudahPeg[$peg])) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada pegawai yang dipilih dua kali.'], 422); }
            $sudahPeg[$peg] = 0;
        }
        if (count($manual)) {
            foreach ($this->db->exec("SELECT nama_manual FROM po_tim_pelaksana WHERE layanan = ? AND deleted_at IS NULL AND nama_manual IS NOT NULL", [1 => $lay]) as $x) {
                if (isset($manual[$this->kecil((string) $x['nama_manual'])])) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Nama "' . $x['nama_manual'] . '" sudah terdaftar di layanan ini.'], 422); }
            }
        }

        $ids = array_keys($sudahPeg);
        if (count($ids)) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $par = []; foreach ($ids as $i => $v) { $par[$i + 1] = $v; }
            $ada = $this->db->exec("SELECT id_user FROM tb_arsipuser WHERE id_user IN ($in) AND status = 1", $par);
            if (count($ada) !== count($ids)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada pegawai yang tidak ditemukan atau tidak aktif.'], 422); }
            $dobel = $this->db->exec("SELECT id_user FROM po_tim_pelaksana WHERE layanan = ? AND deleted_at IS NULL AND id_user IN ($in)", array_merge([1 => $lay], array_combine(range(2, count($ids) + 1), $ids)));
            if (count($dobel)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada pegawai yang sudah terdaftar di layanan ini.'], 422); }
        }

        $uid = (int) $this->getUserId();
        try {
            $this->db->begin();
            foreach ($sudahPeg as $peg => $jab) {
                $this->db->exec("INSERT INTO po_tim_pelaksana (id_user, layanan, id_jabatan, aktif, created_by) VALUES (?, ?, 0, 1, ?)",
                    [1 => $peg, 2 => $lay, 3 => $uid]);
            }
            foreach ($manual as $nm) {
                $this->db->exec("INSERT INTO po_tim_pelaksana (id_user, layanan, id_jabatan, aktif, created_by, nama_manual) VALUES (0, ?, 0, 1, ?, ?)",
                    [1 => $lay, 2 => $uid, 3 => $nm]);
                $baru = $this->db->exec("SELECT LAST_INSERT_ID() AS i");
                $nid = (int) ($baru[0]['i'] ?? 0);
                if ($nid > 0) { $this->db->exec("UPDATE po_tim_pelaksana SET id_user = ? WHERE id = ?", [1 => -$nid, 2 => $nid]); }
            }
            $this->db->commit();
        } catch (\Exception $e) {
            try { $this->db->rollback(); } catch (\Exception $e2) {}
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan: ' . $e->getMessage()], 500);
        }
        $this->keluarkanState((count($sudahPeg) + count($manual)) . ' anggota ditambahkan ke ' . self::$LAYANAN[$lay] . '.');
    }

    /** POST /master-tim-pelaksana/ubah -- tidak dipakai lagi (anggota tim hanya pegawai + layanan, tidak ada yang diubah). */
    public function ubah($f3) {
        $this->izinkan(true, true);
        $this->keluarkanJson(['ok' => false, 'pesan' => 'Anggota tim tidak bisa diubah. Hapus lalu tambahkan lagi bila perlu.'], 405);
    }

    /** POST /master-tim-pelaksana/hapus */
    public function hapus($f3) {
        $this->izinkan(true, true);
        $this->pastikanSkema();
        $ids = json_decode((string) $f3->get('POST.ids'), true);
        if (!is_array($ids) || !count($ids)) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Tidak ada data yang dipilih.'], 422); }
        $milik = [];
        foreach ($this->dataTim() as $t) { $milik[$t['id']] = $t; }
        // anggota yang masih aktif tidak boleh dihapus: nonaktifkan dulu
        foreach ($ids as $id) {
            $id = (int) $id;
            if (isset($milik[$id]) && !empty($milik[$id]['off'])) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Pegawai ini nonaktif di Data Pengguna, jadi tidak bisa diubah dari sini.'], 422);
            }
            if (isset($milik[$id]) && (int) $milik[$id]['aktif'] === 1) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Anggota masih aktif. Nonaktifkan dulu sebelum dihapus.'], 422);
            }
        }
        $n = 0;
        foreach ($ids as $id) {
            $id = (int) $id;
            if (!isset($milik[$id])) { continue; }
            // soft delete: baris tetap ada di DB, hanya ditandai deleted_at (dan tidak tampil lagi di sistem)
            $this->db->exec("UPDATE po_tim_pelaksana SET deleted_at = NOW(), updated_at = NOW() WHERE id = ? AND aktif = 0 AND deleted_at IS NULL", [1 => $id]);
            $n++;
        }
        $this->keluarkanState($n . ' anggota dihapus. PO yang sudah dibuat tidak berubah.');
    }

    /** POST /master-tim-pelaksana/@id/aktif */
    public function aktif($f3, $params) {
        $this->izinkan(true, true);
        $this->pastikanSkema();
        $id = (int) $params['id'];
        $milik = [];
        foreach ($this->dataTim() as $t) { $milik[$t['id']] = $t; }
        if (!isset($milik[$id])) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anggota tidak ditemukan.'], 404); }
        if (!empty($milik[$id]['off'])) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Pegawai ini nonaktif di Data Pengguna, jadi tidak bisa diubah dari sini.'], 422); }
        $a = ((int) $f3->get('POST.aktif')) ? 1 : 0;
        // dinonaktifkan manual oleh Ketua Tim -> sinkron dari Data Pengguna tidak akan mengaktifkannya lagi
        $this->db->exec("UPDATE po_tim_pelaksana SET aktif = ?, nonaktif_oleh = " . ($a ? "NULL" : "'manual'") . ", updated_at = NOW() WHERE id = ? AND deleted_at IS NULL", [1 => $a, 2 => $id]);
        $this->keluarkanState($a ? 'Anggota diaktifkan.' : 'Anggota dinonaktifkan.');
    }
}