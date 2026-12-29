<?php
namespace petunjuk_operasional;

/**
 * PoSertifikasiController -- Petunjuk Operasional (PO) jenis SERTIFIKASI.
 *
 * Sengaja DIPISAH dari modul PO OPTI (PoKegiatanController dkk): beda folder
 * (app/controllers/petunjuk_operasional/), beda namespace, beda folder view
 * (app/views/petunjuk_operasional/po_sertifikasi/), beda URL (/petunjuk-operasional/...).
 *
 * ALUR:
 *   1. /po-kegiatan/pilih -> pilih "Sertifikasi" -> modal daftar order dari database SISERTIFIKASI
 *      (sisertifikasi2026.tb_arsip_sertifikasi).
 *   2. /petunjuk-operasional/sertifikasi/create?order=<id_arsip_sertifikasi> -> isi form PO.
 *   3. Simpan -> tabel po_kegiatan (silopti2026):
 *        - order_id = id_arsip_sertifikasi
 *        - layanan  = 'sertifikasi' (otomatis; PO OPTI diisi 'opti-lingkungan'/'opti-selulosa')
 *        - nomor_po / id_nomor_urut = dari tabel po_nomor_urut, algoritma & format SAMA dengan PO OPTI
 *          ("N/PO/BBSPJIS/ROMAWI/TAHUN"), diterbitkan SEKALI saat PO DIKIRIM (bulan/tahun = tanggal kirim WIB; draft belum bernomor)
 *        - isi form dipecah ke kolom-kolom po_kegiatan seperti PO OPTI (dasar, tujuan, ruang_lingkup, alamat,
 *          tim_pelaksana, rab, jadwal) + kolom khusus sertifikasi (jenis, nama_perusahaan, no_penawaran,
 *          tanggal_penawaran, alamat_bagian, alamat_tampil); isian kosong disimpan NULL (lihat PoSchema::kolomDariForm)
 *      Satu order sertifikasi = satu PO; membuka create lagi untuk order yang sama diarahkan ke edit.
 *   4. Tombol di bawah form (sama seperti PO OPTI): "Simpan sebagai Draft" -> status 'draft',
 *      "Kirim" -> status 'terkirim'. Keduanya menampilkan popup (SweetAlert) lalu pindah ke daftar PO. Daftar PO-nya ada di PoIndexController (/petunjuk-operasional).
 *      Order yang sudah dibuatkan PO tidak muncul lagi di modal pilih order.
 *
 * Syarat order yang boleh dibuatkan PO Sertifikasi:
 *   1. status_penerimaan_order = 'Order'  (bukan 'Pendaftaran')
 *   2. total_nilai_kontrak = total_bayar_kontrak  (kontrak sudah terbayar penuh)
 *   3. total_nilai_kontrak > 0  (pengaman: 0 = 0 bukan berarti sudah lunas)
 *
 * Kompatibel PHP 7.2.
 */
class PoSertifikasiController extends \Controller {

    const DB_SERTIFIKASI_DEFAULT = 'sisertifikasi2026';

    /** Nama database SISERTIFIKASI. Bisa diganti lewat config.ini: db_sertifikasi_name=... */
    protected function namaDbSertifikasi() {
        $n = (string) \Base::instance()->get('db_sertifikasi_name');
        return preg_match('/^[A-Za-z0-9_]+$/', $n) ? $n : self::DB_SERTIFIKASI_DEFAULT;
    }

    /** Pastikan database SISERTIFIKASI dan tb_arsip_sertifikasi tersedia di server MySQL */
    public function ensureDatabaseSertifikasi(): void {
        static $checked = false;
        if ($checked) return;
        try {
            $dbName = $this->namaDbSertifikasi();
            $this->db->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $this->db->exec("CREATE TABLE IF NOT EXISTS `{$dbName}`.`tb_arsip_sertifikasi` (
                `id_arsip_sertifikasi` INT(11) NOT NULL AUTO_INCREMENT,
                `no_id_order` VARCHAR(50) DEFAULT NULL,
                `nomor_order` VARCHAR(100) DEFAULT NULL,
                `tanggal_order` DATE DEFAULT NULL,
                `status_order` VARCHAR(50) DEFAULT 'Diproses',
                `status_penerimaan_order` VARCHAR(50) DEFAULT 'Order',
                `id_customer` INT(11) DEFAULT NULL,
                `no_pks` VARCHAR(100) DEFAULT NULL,
                `keterangan` TEXT DEFAULT NULL,
                `total_nilai_kontrak` DECIMAL(15,2) NOT NULL DEFAULT '0.00',
                `total_bayar_kontrak` DECIMAL(15,2) NOT NULL DEFAULT '0.00',
                `tanggal_update` DATETIME DEFAULT NULL,
                PRIMARY KEY (`id_arsip_sertifikasi`),
                KEY `idx_customer` (`id_customer`),
                KEY `idx_status_order` (`status_penerimaan_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $checked = true;
        } catch (\Throwable $e) {}
    }

    /**
     * Ambil order sertifikasi yang memenuhi syarat. $id > 0 -> cek satu order saja
     * (dipakai untuk validasi di create()/simpan()). $kecualiSudahPo=true -> sembunyikan order yang sudah punya PO (daftar di modal). $hanyaLayak=false -> tanpa syarat
     * Order+lunas (dipakai saat mengedit PO yang sudah tersimpan). tb_customer otomatis diarahkan ke sil2020
     * oleh OptiDatabase; tabel sertifikasi dibaca lintas-database (server MySQL yang sama).
     */
    protected function queryOrderLayak($id = 0, $hanyaLayak = true, $kecualiSudahPo = false) {
        $this->ensureDatabaseSertifikasi();
        $dbName = $this->namaDbSertifikasi();
        $sql = "SELECT a.id_arsip_sertifikasi, a.no_id_order, a.nomor_order, a.tanggal_order, a.status_order,
                       a.no_pks, a.keterangan, a.total_nilai_kontrak, a.total_bayar_kontrak,
                       " . $this->kolomTanggalUpdate($dbName) . " AS tanggal_update,
                       c.nmcustomer, c.pt_cv, c.alamatcustomer
                FROM `{$dbName}`.`tb_arsip_sertifikasi` a
                LEFT JOIN tb_customer c ON c.id_customer = a.id_customer
                WHERE 1 = 1";
        if ($hanyaLayak) {
            $sql .= " AND a.status_penerimaan_order = 'Order'
                  AND a.total_nilai_kontrak = a.total_bayar_kontrak
                  AND a.total_nilai_kontrak > 0";
        }
        if ($kecualiSudahPo && $this->kolomKlaimAda($dbName)) {
            // penanda: order yang sudah diklaim PO (status_klaim_po = 'Y', terisi otomatis saat PO disimpan) tidak ditawarkan lagi
            $sql .= " AND COALESCE(a.status_klaim_po, 'N') <> 'Y'";
        }
        if ($kecualiSudahPo && \PoSchema::siap()) {
            // pengaman: order yang sudah dibuatkan PO Sertifikasi (po_kegiatan.order_id = id_arsip_sertifikasi) tidak ditawarkan lagi
            $sql .= " AND NOT EXISTS (SELECT 1 FROM po_kegiatan pk WHERE pk.order_id = a.id_arsip_sertifikasi AND pk.layanan = '" . \PoSchema::SERTIFIKASI . "')";
        }
        $args = [];
        if ($id > 0) {
            $sql .= " AND a.id_arsip_sertifikasi = ?";
            $args[1] = (int) $id;
        }
        $sql .= " ORDER BY a.tanggal_order DESC, a.id_arsip_sertifikasi DESC";
        if ($id > 0) {
            $sql .= " LIMIT 1";
        }
        return $this->db->exec($sql, $args);
    }

    /** a.tanggal_update bila kolomnya ada di tb_arsip_sertifikasi, kalau tidak NULL (supaya query tidak error). */
    protected function kolomTanggalUpdate($dbName) {
        static $ada = null;
        if ($ada === null) {
            try {
                $r = $this->db->exec("SHOW COLUMNS FROM `{$dbName}`.`tb_arsip_sertifikasi` LIKE 'tanggal_update'");
                $ada = !empty($r);
            } catch (\Throwable $e) {
                $ada = false;
            }
        }
        return $ada ? 'a.tanggal_update' : 'NULL';
    }

    /**
     * Kolom penanda tb_arsip_sertifikasi.status_klaim_po ('N' = belum diklaim PO, 'Y' = sudah punya PO, termasuk draft).
     * Dianggap ada hanya bila bertipe teks (ENUM / CHAR / VARCHAR), supaya nilai 'Y' / 'N' aman dibandingkan;
     * kalau kolom belum ada, aplikasi jalan seperti sebelumnya (cukup cek po_kegiatan).
     */
    protected function kolomKlaimAda($dbName) {
        static $ada = null;
        if ($ada === null) {
            try {
                $r = $this->db->exec("SHOW COLUMNS FROM `{$dbName}`.`tb_arsip_sertifikasi` LIKE 'status_klaim_po'");
                $ada = !empty($r) && preg_match('/^(enum|char|varchar)/i', (string) ($r[0]['Type'] ?? $r[0]['type'] ?? '')) === 1;
            } catch (\Throwable $e) {
                $ada = false;
            }
        }
        return $ada;
    }

    /**
     * Set penanda klaim order ('Y' saat PO disimpan, 'N' bila dilepas). Gagal menandai tidak membatalkan simpan PO:
     * filter modal tetap aman karena po_kegiatan ikut dicek.
     */
    protected function tandaiKlaim($orderId, $nilai = 'Y') {
        try {
            $dbName = $this->namaDbSertifikasi();
            if (!$this->kolomKlaimAda($dbName)) { return false; }
            $this->db->exec(
                "UPDATE `{$dbName}`.`tb_arsip_sertifikasi` SET status_klaim_po = ? WHERE id_arsip_sertifikasi = ?",
                [1 => ($nilai === 'Y' ? 'Y' : 'N'), 2 => (int) $orderId]
            );
            return true;
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal mengisi status_klaim_po order #' . (int) $orderId . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Tulis id PO ke baris order di tb_arsip_sertifikasi (kolom no_id_po, atau id_po bila itu nama kolomnya), sama seperti Kalibrasi: sejak draft dibuat,
     * order sudah menunjuk ke PO-nya sebagai arsip (di daftar modal order tetap hilang karena sudah punya PO).
     * Tidak fatal: kolom belum ada / tidak ada hak tulis -> hanya dicatat di log, PO tetap tersimpan.
     */
    protected function tautkanPo($orderId, $poId) {
        try {
            if ((int) $orderId <= 0 || (int) $poId <= 0) { return false; }
            $dbName = $this->namaDbSertifikasi();
            $kol = $this->kolomTabel($dbName, 'tb_arsip_sertifikasi');
            $nama = isset($kol['no_id_po']) ? $kol['no_id_po']['field'] : (isset($kol['id_po']) ? $kol['id_po']['field'] : '');
            if ($nama === '') { return false; }
            $this->db->exec(
                "UPDATE `{$dbName}`.`tb_arsip_sertifikasi` SET `" . str_replace('`', '', $nama) . "` = ? WHERE id_arsip_sertifikasi = ?",
                [1 => (int) $poId, 2 => (int) $orderId]
            );
            return true;
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal mengisi id PO di order #' . (int) $orderId . ': ' . $e->getMessage());
            return false;
        }
    }

    /** Tanggal valid (Y-m-d) dari nilai DATE/DATETIME, atau ''. */
    protected static function tanggalValid($v) {
        $v = (string) $v;
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d', strtotime($v)) : '';
    }

    /** Lunas bila total nilai kontrak = total bayar kontrak (dan > 0). */
    protected static function orderLunas(array $r) {
        $nilai = (float) ($r['total_nilai_kontrak'] ?? 0);
        return $nilai > 0 && abs($nilai - (float) ($r['total_bayar_kontrak'] ?? 0)) < 0.005;
    }

    /**
     * Kalimat poin terakhir Dasar. Lunas -> "... telah lunas pada tanggal <tanggal_update>"; sama dengan yang tampil di form.
     * $r = baris order mentah (null = order tidak terbaca -> kalimat netral).
     */
    protected function teksPembayaran($r, $perusahaan) {
        $nm = trim((string) $perusahaan);
        $dasar = 'Pembayaran biaya oleh ' . ($nm === '' ? '...' : $nm);
        if (!is_array($r)) {
            return $dasar;
        }
        if (!self::orderLunas($r)) {
            return $dasar . ' belum lunas';
        }
        $tgl = \PoSchema::tanggalIndo(self::tanggalValid($r['tanggal_update'] ?? ''));
        return $dasar . ' telah lunas' . ($tgl !== '' ? ' pada tanggal ' . $tgl : '');
    }

    /** Kolom sebuah tabel (nama huruf kecil => field/type/key); [] bila tabel tidak ada. */
    protected function kolomTabel($dbName, $tabel) {
        static $cache = [];
        $k = $dbName . '.' . $tabel;
        if (!isset($cache[$k])) {
            $out = [];
            try {
                foreach ((array) $this->db->exec("SHOW COLUMNS FROM `{$dbName}`.`{$tabel}`") as $c) {
                    $out[strtolower((string) $c['Field'])] = ['field' => (string) $c['Field'], 'type' => strtolower((string) $c['Type']), 'key' => (string) $c['Key']];
                }
            } catch (\Throwable $e) {
                $out = [];
            }
            $cache[$k] = $out;
        }
        return $cache[$k];
    }

    /**
     * Teks (nama) dari tabel master untuk satu id. Kolom id = kunci utama master (atau kolom bernama sama dengan
     * kolom FK di order, atau 'id'); kolom teks dipilih otomatis (nama/jenis/kegiatan/... lalu kolom teks pertama).
     * Gagal/tidak ketemu -> '' (tampilan jatuh ke id).
     */
    protected function labelMaster($dbName, $tabel, $kolomFk, $id, $kolomUtama = '', $kolomId = '') {
        $kol = $this->kolomTabel($dbName, $tabel);
        if (!$kol || $id === '' || $id === null) {
            return '';
        }
        $pk = '';
        if ($kolomId !== '' && isset($kol[strtolower($kolomId)])) { $pk = $kol[strtolower($kolomId)]['field']; }   // kolom id yang ditentukan (mis. id_jenis_ws)
        if ($pk === '') {
            foreach ($kol as $c) {
                if ($c['key'] === 'PRI') { $pk = $c['field']; break; }
            }
        }
        if ($pk === '') {
            $pk = isset($kol[strtolower($kolomFk)]) ? $kol[strtolower($kolomFk)]['field'] : (isset($kol['id']) ? $kol['id']['field'] : '');
        }
        if ($pk === '') {   // terakhir: kolom pertama tabel master (umumnya id)
            $pertama = reset($kol);
            $pk = $pertama ? $pertama['field'] : '';
        }
        if ($pk === '') {
            return '';
        }
        $teks = [];
        foreach ($kol as $c) {
            $nm = strtolower($c['field']);
            if ($c['field'] === $pk || $nm === 'id' || strpos($nm, 'id_') === 0) { continue; }
            if (preg_match('/^(var)?char|text/', $c['type']) && !preg_match('/(created|updated|dibuat|diubah|status|aktif|password)/i', $c['field'])) {
                $teks[] = $c['field'];
            }
        }
        $adaKolomUtama = ($kolomUtama !== '' && isset($kol[strtolower($kolomUtama)]));   // kolom yang diminta boleh bertipe enum (mis. nama_ws = enum Wajib/Sukarela)
        if (!$teks && !$adaKolomUtama) {
            return '';
        }
        $pilih = $teks ? $teks[0] : '';
        foreach ($teks as $t) {
            if (preg_match('/^(nama|nm|jenis|kegiatan|ws|label|uraian|judul)/i', $t)) { $pilih = $t; break; }
        }
        if ($adaKolomUtama) { $pilih = $kol[strtolower($kolomUtama)]['field']; }   // kolom yang diminta (mis. nama_ws) diutamakan
        try {
            $r = $this->db->exec("SELECT `{$pilih}` AS teks FROM `{$dbName}`.`{$tabel}` WHERE `{$pk}` = ? LIMIT 1", [1 => $id]);
            return trim((string) ($r[0]['teks'] ?? ''));
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal baca ' . $tabel . ': ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Cari nama_ws bila tabel master tidak terbaca di database sertifikasi: cari di database MANA PUN di server yang sama
     * (tabel mst_jenis_ws_sertifikasi lebih dulu, lalu tabel apa pun yang punya kolom nama_ws). $dbName diprioritaskan.
     * $r = baris order (kunci huruf kecil). '' bila tidak ketemu.
     */
    protected function cariNamaWs($dbName, array $r) {
        $id = null;
        foreach ($r as $nmKol => $v) {
            if (strpos($nmKol, 'id_') === 0 && preg_match('/(^|_)ws(_|$)/', $nmKol) && $v !== null && $v !== '' && (string) $v !== '0') {
                $id = $v;
                if ($nmKol === 'id_jenis_ws') { break; }
            }
        }
        if ($id === null) { return ''; }
        try {
            $tab = $this->db->exec(
                "SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t FROM information_schema.COLUMNS
                  WHERE COLUMN_NAME = 'nama_ws' AND TABLE_SCHEMA NOT IN ('mysql', 'information_schema', 'performance_schema', 'sys')
                  ORDER BY (TABLE_SCHEMA = ?) DESC, (TABLE_NAME = 'mst_jenis_ws_sertifikasi') DESC, TABLE_SCHEMA, TABLE_NAME LIMIT 8",
                [1 => $dbName]
            );
            foreach ((array) $tab as $row) {
                if ((string) $row['t'] === 'tb_arsip_sertifikasi') { continue; }
                $nama = $this->labelMaster((string) $row['s'], (string) $row['t'], 'id_jenis_ws', $id, 'nama_ws', 'id_jenis_ws');
                if ($nama !== '') { return $nama; }
            }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal mencari nama_ws: ' . $e->getMessage());
        }
        return '';
    }

    /**
     * Informasi tambahan order untuk kartu "Informasi Order": tanggal pendaftaran + jenis sertifikasi,
     * kegiatan, jenis WS (nama dari tabel master). Kolom yang belum ada di tb_arsip_sertifikasi dilewati
     * supaya halaman tidak error. Hasil digabung ke array order dari petakanOrder().
     */
    protected function lengkapiInfoOrder(array $order) {
        $order += ['tanggal_pendaftaran' => '', 'jenis_sertifikasi' => '', 'kegiatan' => '', 'jenis_ws' => ''];
        if (empty($order['id'])) {
            return $order;
        }
        try {
            $this->ensureDatabaseSertifikasi();
            $dbName = $this->namaDbSertifikasi();
            $kol = $this->kolomTabel($dbName, 'tb_arsip_sertifikasi');
            $ambil = [];
            $kolomWs = [];
            foreach ($kol as $nmKol => $infoKol) {   // kolom lain yang berhubungan dengan WS (id_ws, nama_ws, dst.)
                if ($nmKol !== 'id_jenis_ws' && preg_match('/(^|_)ws(_|$)/', $nmKol)) { $kolomWs[] = $nmKol; }
            }
            foreach (array_merge(['tanggal_pendaftaran', 'id_jenis_sertifikasi', 'id_kegiatan', 'id_jenis_ws'], $kolomWs) as $c) {
                if (isset($kol[$c])) { $ambil[] = '`' . $kol[$c]['field'] . '`'; }
            }
            if (!$ambil) {
                return $order;
            }
            $r = $this->db->exec("SELECT " . implode(', ', $ambil) . " FROM `{$dbName}`.`tb_arsip_sertifikasi` WHERE id_arsip_sertifikasi = ? LIMIT 1", [1 => (int) $order['id']]);
            $r = array_change_key_case($r[0] ?? [], CASE_LOWER);
            $tgl = self::tanggalValid($r['tanggal_pendaftaran'] ?? '');
            $order['tanggal_pendaftaran'] = $tgl !== '' ? date('d/m/Y', strtotime($tgl)) : '';
            $map = [
                'jenis_sertifikasi' => ['id_jenis_sertifikasi', 'mst_jenis_sertifikasi'],
                'kegiatan'          => ['id_kegiatan', 'mst_kegiatan_sertifikasi'],
                'jenis_ws'          => ['id_jenis_ws', 'mst_jenis_ws_sertifikasi'],
            ];
            foreach ($map as $key => $m) {
                $id = $r[$m[0]] ?? null;
                if ($id === null || $id === '' || (string) $id === '0') { continue; }
                $nama = $this->labelMaster($dbName, $m[1], $m[0], $id, $key === 'jenis_ws' ? 'nama_ws' : '', $key === 'jenis_ws' ? 'id_jenis_ws' : '');
                $order[$key] = $nama !== '' ? $nama : ('#' . $id);
            }
            // Jenis WS: tampilkan nama_ws. Kolom nama_ws bisa langsung ada di tb_arsip_sertifikasi, atau di tabel master
            // (nama tabel/kolom id dilacak otomatis kalau berbeda dari dugaan).
            $namaWs = trim((string) ($r['nama_ws'] ?? ''));
            if ($namaWs === '') { $namaWs = $this->cariNamaWs($dbName, $r); }
            if ($namaWs !== '') { $order['jenis_ws'] = $namaWs; }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal baca info order: ' . $e->getMessage());
        }
        return $order;
    }

    protected function petakanOrder(array $r) {
        $nomor = trim((string) ($r['nomor_order'] ?? ''));
        if ($nomor === '') {
            $nomor = trim((string) ($r['no_id_order'] ?? ''));
        }
        $tgl = (string) ($r['tanggal_order'] ?? '');
        $tglFmt = '';
        if ($tgl !== '' && $tgl !== '0000-00-00' && strtotime($tgl)) {
            $tglFmt = date('d/m/Y', strtotime($tgl));
        }
        return [
            'id'            => (int) $r['id_arsip_sertifikasi'],
            'nomor_order'   => $nomor,
            'no_id_order'   => trim((string) ($r['no_id_order'] ?? '')),
            'no_pks'        => trim((string) ($r['no_pks'] ?? '')),
            'mitra'         => \Customer::formatNamaPerusahaan($r['pt_cv'] ?? '', $r['nmcustomer'] ?? ''),
            'alamat'        => trim((string) ($r['alamatcustomer'] ?? '')),
            'tanggal_order' => $tglFmt,
            'status_order'  => (string) ($r['status_order'] ?? ''),
            'nilai_kontrak' => (int) ($r['total_nilai_kontrak'] ?? 0),
            'total_bayar'   => (int) ($r['total_bayar_kontrak'] ?? 0),
            'keterangan'    => trim((string) ($r['keterangan'] ?? '')),
            'lunas'         => self::orderLunas($r),
            'tanggal_bayar' => self::tanggalValid($r['tanggal_update'] ?? ''),
        ];
    }

    /**
     * Tambahkan nama kegiatan sertifikasi (mst_kegiatan_sertifikasi lewat tb_arsip_sertifikasi.id_kegiatan) ke tiap order
     * di daftar modal. Satu query untuk semua id order; nama master dicari sekali per id kegiatan. Gagal -> kegiatan kosong.
     */
    protected function tambahKegiatanOrder(array $data) {
        foreach ($data as $i => $d) { $data[$i]['kegiatan'] = ''; }
        if (!$data) { return $data; }
        try {
            $dbName = $this->namaDbSertifikasi();
            $kol = $this->kolomTabel($dbName, 'tb_arsip_sertifikasi');
            if (!isset($kol['id_kegiatan'])) { return $data; }
            $ids = [];
            foreach ($data as $d) { $ids[] = (int) $d['id']; }
            $rows = $this->db->exec("SELECT id_arsip_sertifikasi AS id, id_kegiatan AS k FROM `{$dbName}`.`tb_arsip_sertifikasi` WHERE id_arsip_sertifikasi IN (" . implode(',', $ids) . ")");
            $label = [];
            $peta = [];
            foreach ((array) $rows as $r) {
                $k = $r['k'];
                if ($k === null || $k === '' || (string) $k === '0') { continue; }
                if (!isset($label[$k])) {
                    $nama = $this->labelMaster($dbName, 'mst_kegiatan_sertifikasi', 'id_kegiatan', $k);
                    $label[$k] = $nama !== '' ? $nama : ('#' . $k);
                }
                $peta[(int) $r['id']] = $label[$k];
            }
            foreach ($data as $i => $d) { $data[$i]['kegiatan'] = isset($peta[$d['id']]) ? $peta[$d['id']] : ''; }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal baca kegiatan order: ' . $e->getMessage());
        }
        return $data;
    }

    /**
     * GET /petunjuk-operasional/sertifikasi/order
     * JSON daftar order sertifikasi yang layak dibuatkan PO (untuk modal di /po-kegiatan/pilih).
     */
    public function daftarOrder($f3) {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain() || $this->terlarangMenulis()) {
            return $this->json(['ok' => false, 'message' => 'PO Sertifikasi tidak tersedia untuk role Anda.'], 403);
        }
        header('Content-Type: application/json; charset=utf-8');
        try {
            $this->kendalaSkema(); // pastikan kolom layanan ada supaya filter 'sudah punya PO' aktif
            $rows = $this->queryOrderLayak(0, false, true);   // semua order (yang belum punya PO), termasuk yang belum terbayar penuh; penandanya ada di modal
            $data = $this->tambahKegiatanOrder(array_map([$this, 'petakanOrder'], $rows));
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal baca daftar order: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode([
                'ok' => false,
                'message' => 'Gagal membaca data order dari database ' . $this->namaDbSertifikasi() . '. Pastikan database tersebut ada dan user MySQL punya akses baca.'
            ], JSON_UNESCAPED_UNICODE);
        }
    }

    /** Hari libur nasional (tabel yang sama dengan jadwal PO OPTI dan PO Pengujian). */
    protected function daftarLibur() {
        try {
            $rows = $this->db->exec('SELECT tanggal_libur FROM tb_tanggal_libur');
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $t = strtotime((string) ($r['tanggal_libur'] ?? ''));
            if ($t) { $out[] = date('Y-m-d', $t); }
        }
        return $out;
    }

    /**
     * GET /petunjuk-operasional/sertifikasi/jadwal-kolom?mulai=YYYY-MM-DD&selesai=YYYY-MM-DD (JSON)
     * Kolom jadwal otomatis, sama dengan PO Pengujian dan PO OPTI: <= 31 hari harian (Sabtu/Minggu dan libur nasional
     * terkunci), selebihnya mingguan (4 minggu per bulan). Dipakai juga saat PO dilihat (ikon mata), jadi tidak
     * dibatasi untuk Ketua Tim.
     */
    public function jadwalKolom($f3) {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain()) {
            return $this->json(['mode' => null, 'kolom' => [], 'bulan_header' => []], 403);
        }
        $hasil = \PoPengujianDokumen::kolomJadwal((string) ($f3->get('GET.mulai') ?? ''), (string) ($f3->get('GET.selesai') ?? ''), $this->daftarLibur());
        return $this->json($hasil);
    }

    /**
     * Pilihan Nama & Jabatan di Tim Pelaksana form PO: Data Master Tim Pelaksana PO dan Master Jabatan Pelaksana PO
     * layanan Sertifikasi (yang aktif). Master kosong -> pilihan kosong (sama seperti Kalibrasi / Pengujian), tidak ada cadangan semua pegawai.
     */
    protected function setVarMaster($f3) {
        $nama = [];
        $jabatan = [];
        try {
            if (class_exists('MasterTimPelaksanaController')) {
                foreach (\MasterTimPelaksanaController::ambilAktif($this->db, 'sertifikasi') as $r) { $nama[] = (string) $r['nama']; }
                $jabatan = \MasterTimPelaksanaController::ambilJabatanAktif($this->db, 'sertifikasi');
            }
        } catch (\Throwable $e) { error_log('[PO Sertifikasi] gagal baca master tim pelaksana: ' . $e->getMessage()); }
        $f3->set('master_pelaksana_json', $this->jsonHive(array_values(array_unique($nama))));
        $f3->set('jabatan_pelaksana_json', $this->jsonHive(array_values($jabatan)));
    }

    /** Role layanan lain (tim_kerja_pengujian) tidak boleh memakai PO Sertifikasi. */
    protected function terlarangRoleLayananLain() {
        return $this->getUserRole() === 'tim_kerja_pengujian';
    }

    /** Ketua Tim Sertifikasi hanya meninjau PO (lihat/review); membuat & mengedit PO tugas Tim Kerja. */
    protected function terlarangMenulis() {
        return $this->isKetuaSertifikasi() || $this->pihakAlur();   // Tim Mitra / PPK BLU / Kepala Balai juga hanya memeriksa PO
    }

    protected function json($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    protected function jsonHive($data) {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** Pastikan skema po_kegiatan siap; return pesan kendala ('' = aman). */
    protected function kendalaSkema() {
        \PoSchema::pastikan($this->db);
        \PoSchema::pastikanTanggalDikirim($this->db);
        return \PoSchema::kendalaSertifikasi();
    }

    /** 'kirim' -> 'terkirim'; selain itu -> 'draft' (sama seperti PO OPTI). */
    protected function statusDariAksi($f3) {
        return ((string) $f3->get('POST.aksi')) === 'kirim' ? 'terkirim' : 'draft';
    }

    /**
     * Tujuan setelah simpan draft / kirim. Superadmin: Daftar PO gabungan (/po-kegiatan), tempat semua PO layanan tampil.
     * Role layanan (Tim Kerja / Ketua Tim Sertifikasi): tetap ke daftar layanannya, karena /po-kegiatan tidak memuat PO layanan untuk mereka.
     */
    protected function urlIndex($tab = 'draft') {
        $base = \Base::instance()->get('BASE');
        if ($this->isSuperadmin()) { return $base . '/po-kegiatan?tab=' . $tab; }
        return $base . '/petunjuk-operasional?layanan=sertifikasi&tab=' . $tab;
    }

    protected function urlEdit($poId) {
        return \Base::instance()->get('BASE') . '/petunjuk-operasional/sertifikasi/' . (int) $poId . '/edit';
    }

    /**
     * GET /petunjuk-operasional/sertifikasi/create[?order=@id_arsip_sertifikasi]
     * Tanpa ?order= -> form kosong (mode lihat tampilan; belum bisa disimpan). Dengan ?order= -> order
     * divalidasi ulang di server (syarat sama seperti daftar) lalu data mitra mengisi form.
     * Kalau order itu SUDAH punya PO Sertifikasi -> diarahkan ke halaman edit PO tersebut.
     */
    public function create($f3) {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain() || $this->terlarangMenulis()) {
            $this->setFlashError('PO Sertifikasi tidak tersedia untuk role Anda.');
            $f3->reroute('/petunjuk-operasional');
            return;
        }

        $orderId = (int) ($f3->get('GET.order') ?? 0);
        $order = null;
        if ($orderId > 0) {
            try {
                $rows = $this->queryOrderLayak($orderId, false);
            } catch (\Throwable $e) {
                error_log('[PO Sertifikasi] gagal baca order: ' . $e->getMessage());
                $rows = [];
            }
            if (empty($rows[0])) {
                $this->setFlashError('Order sertifikasi tidak ditemukan atau belum memenuhi syarat (harus berstatus Order dan kontrak sudah terbayar penuh).');
                $f3->reroute('/petunjuk-operasional?layanan=sertifikasi');
                return;
            }
            $order = $this->lengkapiInfoOrder($this->petakanOrder($rows[0]));

            $this->kendalaSkema();
            if (\PoSchema::siap()) {
                try {
                    $ada = \PoSchema::cariPoSertifikasi($this->db, $orderId);
                    if ($ada) {
                        $f3->reroute('/petunjuk-operasional/sertifikasi/' . (int) $ada['id'] . '/edit');
                        return;
                    }
                } catch (\Throwable $e) {
                    error_log('[PO Sertifikasi] gagal cek PO yang sudah ada: ' . $e->getMessage());
                }
            }
        }

        if ($orderId > 0) { $this->lepasKlaimTanpaPo($orderId); }   // belum ada PO: klaim surat sisa sesi sebelumnya dilepas dulu
        $f3->set('klaim_json', $this->jsonHive($orderId > 0 ? $this->klaimUntukView($orderId) : null));
        $f3->set('order_json', $this->jsonHive($order));
        $f3->set('po_json', 'null');
        $this->setVarMaster($f3);
        $f3->set('mode_lihat', 'false');
        $f3->set('tanggal_default', date('Y-m-d'));
        $f3->set('csrf_po', (string) ($f3->get('csrf_token') ?? ''));

        $this->render(
            'petunjuk_operasional/po_sertifikasi/create.html',
            'Buat PO Sertifikasi',
            'po_sertifikasi'
        );
    }

    /* ================================================================
     * KLAIM SURAT PENAWARAN dari ARSIP SURAT KELUAR sekretariat (sil2020.tb_surat_keluar)
     * Konsep sama dengan Kalibrasi / Inspeksi: memakai penanda SENDIRI untuk PO Sertifikasi supaya tidak mengganggu klaim layanan lain:
     *   dipilih_po_sertifikasi ('N' default -> 'Y' saat diklaim), tgl_klaim_po_sertifikasi, id_user_klaim_po_sertifikasi, id_order_klaim_po_sertifikasi.
     * (dipilih_sis_sertifikasi milik aplikasi SISERTIFIKASI tidak disentuh; hanya dipakai sebagai penyaring.)
     * Yang tampil di daftar: surat_penawaran='Y', dipilih_po_sertifikasi='N', dan belum dipilih untuk layanan lain.
     * Satu order = satu surat; klaim ulang (Ganti) otomatis melepas klaim lama order itu. Klaim tidak wajib: nomor/tanggal boleh diketik.
     * ================================================================ */

    protected static $kolomKlaimSiap = false;
    /** Nama kolom penanda layanan lain yang ada di tb_surat_keluar (diisi pastikanKolomKlaim). */
    protected static $kolomLain = array();
    protected static $kolomKlaim = array(
        'dipilih_po_sertifikasi'        => "ENUM('Y','N') NOT NULL DEFAULT 'N'",
        'tgl_klaim_po_sertifikasi'      => 'DATETIME NULL',
        'id_user_klaim_po_sertifikasi'  => 'INT(11) NULL',
        'id_order_klaim_po_sertifikasi' => 'INT(11) NULL',
    );

    /** Pastikan kolom klaim PO Sertifikasi ada di sil2020.tb_surat_keluar; return pesan kendala ('' = aman). */
    protected function pastikanKolomKlaim() {
        if (self::$kolomKlaimSiap) { return ''; }
        try {
            $sp = new \SuratPenawaran($this->db);
            $sp->pastikanKolomKlaimSuratKeluar();   // kolom klaim OPTI (dipilih_opti dkk) dipakai sebagai penyaring; ikut dipastikan ada
            $ada = array();
            foreach ($this->db->exec('SHOW COLUMNS FROM sil2020.tb_surat_keluar') as $c) { $ada[] = $c['Field']; }
            $kurang = array();
            foreach (self::$kolomKlaim as $nama => $def) {
                if (in_array($nama, $ada, true)) { continue; }
                try { $this->db->exec('ALTER TABLE sil2020.tb_surat_keluar ADD COLUMN `' . $nama . '` ' . $def); }
                catch (\Throwable $e) { error_log('[PO Sertifikasi] ' . $e->getMessage()); $kurang[] = 'ADD COLUMN `' . $nama . '` ' . $def; }
            }
            if ($kurang) {
                return 'Kolom klaim PO Sertifikasi di tb_surat_keluar belum berhasil dibuat otomatis. Cek hak ALTER TABLE user MySQL, atau jalankan manual: ALTER TABLE sil2020.tb_surat_keluar ' . implode(', ', $kurang) . ';';
            }
            self::$kolomLain = array_values(array_intersect(array('dipilih_opti', 'dipilih_sis_opti', 'dipilih_sis_pengujian', 'dipilih_sis_sertifikasi', 'dipilih_kalibrasi', 'dipilih_pendampingan', 'dipilih_profisiensi', 'dipilih_inspeksi', 'dipilih_po_pengujian', 'dipilih_konsultansi'), $ada));
            self::$kolomKlaimSiap = true;
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] ' . $e->getMessage());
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
    protected function petakanSurat(array $r, $namaMitra = '') {
        $base = \Base::instance()->get('BASE') ?: '';
        $nama = '';
        try { $nama = \Customer::formatNamaPerusahaan(isset($r['pt_cv']) ? $r['pt_cv'] : '', isset($r['nmcustomer']) ? $r['nmcustomer'] : ''); }
        catch (\Throwable $e) { $nama = trim((isset($r['nmcustomer']) ? $r['nmcustomer'] : '')); }
        if ($nama === '') { $nama = !empty($r['jabatan_surat']) ? (string) $r['jabatan_surat'] : ('Customer #' . (int) $r['id_customer']); }
        $tgl = (string) ($r['tanggal_surat'] ?? '');
        $tglOk = ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) ? date('Y-m-d', strtotime($tgl)) : '';
        $cocok = ($namaMitra !== '' && $nama !== '' && strtolower(trim($namaMitra)) === strtolower(trim($nama)));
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

    /** Surat yang sedang diklaim order ini (null = belum ada). */
    protected function suratKlaimOrder($orderId) {
        $r = $this->db->exec(
            "SELECT sk.*, c.nmcustomer, c.pt_cv FROM sil2020.tb_surat_keluar sk
             LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer
             WHERE sk.dipilih_po_sertifikasi = 'Y' AND sk.id_order_klaim_po_sertifikasi = ? LIMIT 1",
            array(1 => (int) $orderId)
        );
        return empty($r) ? null : $this->petakanSurat($r[0]);
    }

    /** Untuk form: klaim aktif order (null kalau belum ada atau kolom belum dibuat). */
    protected function klaimUntukView($orderId) {
        if ((int) $orderId <= 0) { return null; }
        try { return $this->suratKlaimOrder($orderId); }
        catch (\Throwable $e) { return null; }
    }

    /** PO order ini masih boleh diubah klaimnya? (belum ada PO, atau PO masih draft) */
    protected function poMasihDraft($orderId) {
        try {
            $po = \PoSchema::cariPoSertifikasi($this->db, (int) $orderId);
            return !$po || in_array((string) ($po['status'] ?? ''), array('', 'draft'), true);
        } catch (\Throwable $e) { return true; }
    }

    /** Isi po_kegiatan.id_arsip_surat dengan id surat penawaran yang diklaim order ini; kosong bila belum ada klaim. Tidak fatal. */
    protected function tautkanSurat($orderId, $poId = 0) {
        $orderId = (int) $orderId;
        if ($orderId <= 0) { return; }
        try {
            if (!$this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'id_arsip_surat'")) { return; }
            if ((int) $poId <= 0) {
                $ada = \PoSchema::cariPoSertifikasi($this->db, $orderId);
                if (!$ada) { return; }
                $poId = (int) $ada['id'];
            }
            $idSurat = 0;
            try { $s = $this->suratKlaimOrder($orderId); $idSurat = $s ? (int) $s['id'] : 0; } catch (\Throwable $e) { $idSurat = 0; }
            $this->db->exec('UPDATE po_kegiatan SET id_arsip_surat = ? WHERE id = ? AND layanan = ?', array(1 => $idSurat > 0 ? $idSurat : null, 2 => (int) $poId, 3 => \PoSchema::SERTIFIKASI));
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal mengisi id_arsip_surat PO ' . (int) $poId . ': ' . $e->getMessage());
        }
    }

    protected function cekAksesSurat() {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain() || $this->terlarangMenulis()) {
            $this->json(array('ok' => false, 'message' => 'PO Sertifikasi tidak tersedia untuk role Anda.'), 403);
            return false;
        }
        return true;
    }

    /**
     * GET /petunjuk-operasional/sertifikasi/surat-keluar?order=ID[&q=kata]
     * Daftar surat penawaran di arsip sekretariat yang masih bebas.
     */
    public function daftarSurat($f3) {
        if (!$this->cekAksesSurat()) { return; }
        $kendala = $this->pastikanKolomKlaim();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }

        $orderId = (int) $f3->get('GET.order');
        $q = trim((string) $f3->get('GET.q'));
        $namaMitra = '';
        if ($orderId > 0) {
            try {
                $rows = $this->queryOrderLayak($orderId, false);
                if (!empty($rows[0])) { $o = $this->petakanOrder($rows[0]); $namaMitra = (string) ($o['mitra'] ?? ''); }
            } catch (\Throwable $e) { error_log('[PO Sertifikasi] daftarSurat order: ' . $e->getMessage()); }
        }

        $sql = "SELECT sk.*, c.nmcustomer, c.pt_cv
                FROM sil2020.tb_surat_keluar sk
                LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer
                WHERE sk.surat_penawaran = 'Y'
                  AND sk.dipilih_po_sertifikasi = 'N'" . $this->sqlBebasLayananLain('sk');
        $args = array(); $i = 1;
        if ($q !== '') {
            $sql .= ' AND (sk.no_surat LIKE ? OR sk.perihal_surat LIKE ? OR c.nmcustomer LIKE ? OR sk.keterangan LIKE ?)';
            $like = '%' . $q . '%';
            for ($k = 0; $k < 4; $k++) { $args[$i++] = $like; }
        }
        $sql .= ' ORDER BY sk.tanggal_surat DESC, sk.id_surat_keluar DESC LIMIT 300';

        try { $rows = $this->db->exec($sql, $args); }
        catch (\Throwable $e) {
            error_log('[PO Sertifikasi] daftarSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal membaca arsip surat keluar.'), 500);
        }
        $out = array();
        foreach ($rows as $r) { $out[] = $this->petakanSurat($r, $namaMitra); }
        usort($out, function ($a, $b) { return ((int) $b['cocok']) - ((int) $a['cocok']); });   // yang cocok dengan mitra order di atas
        return $this->json(array('ok' => true, 'total' => count($out), 'data' => $out));
    }

    /** POST /petunjuk-operasional/sertifikasi/surat-keluar/klaim  (order_id, id_surat_keluar). Klaim lama order yang sama otomatis dilepas. */
    public function klaimSurat($f3) {
        if (!$this->cekAksesSurat()) { return; }
        $kendala = $this->pastikanKolomKlaim();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }

        $orderId = (int) $f3->get('POST.order_id');
        $idSk = (int) $f3->get('POST.id_surat_keluar');
        if ($orderId <= 0 || $idSk <= 0) { return $this->json(array('ok' => false, 'message' => 'Order atau surat belum dipilih.'), 422); }
        try { $rows = $this->queryOrderLayak($orderId, false); } catch (\Throwable $e) { $rows = array(); }
        if (empty($rows[0])) { return $this->json(array('ok' => false, 'message' => 'Order sertifikasi tidak ditemukan.'), 422); }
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
            $dipakaiLain = (($sk['dipilih_po_sertifikasi'] ?? 'N') === 'Y' && (int) ($sk['id_order_klaim_po_sertifikasi'] ?? 0) !== $orderId);
            foreach (self::$kolomLain as $kl) { if (($sk[$kl] ?? 'N') === 'Y') { $dipakaiLain = true; } }
            if ($dipakaiLain) { $this->db->rollback(); return $this->json(array('ok' => false, 'message' => 'Surat ini sudah diklaim / dipilih untuk layanan atau order lain. Muat ulang daftar.'), 409); }

            // lepas klaim lama order ini (kalau Ganti)
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_po_sertifikasi = 'N', tgl_klaim_po_sertifikasi = NULL, id_user_klaim_po_sertifikasi = NULL, id_order_klaim_po_sertifikasi = NULL
                 WHERE id_order_klaim_po_sertifikasi = ? AND id_surat_keluar <> ?",
                array(1 => $orderId, 2 => $idSk)
            );
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_po_sertifikasi = 'Y', tgl_klaim_po_sertifikasi = NOW(), id_user_klaim_po_sertifikasi = ?, id_order_klaim_po_sertifikasi = ?
                 WHERE id_surat_keluar = ?",
                array(1 => $userId > 0 ? $userId : null, 2 => $orderId, 3 => $idSk)
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            try { $this->db->rollback(); } catch (\Throwable $e2) {}
            error_log('[PO Sertifikasi] klaimSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal mengklaim surat. Coba lagi.'), 500);
        }

        $surat = null;
        try { $surat = $this->suratKlaimOrder($orderId); } catch (\Throwable $e) {}
        $this->tautkanSurat($orderId, 0);   // PO draft order ini sudah ada: id_arsip_surat ikut diperbarui
        return $this->json(array('ok' => true, 'message' => 'Surat penawaran berhasil diklaim.', 'surat' => $surat));
    }

    /** POST /petunjuk-operasional/sertifikasi/surat-keluar/batal  (order_id) -- surat kembali ke daftar. */
    public function batalKlaimSurat($f3) {
        if (!$this->cekAksesSurat()) { return; }
        $kendala = $this->pastikanKolomKlaim();
        if ($kendala !== '') { return $this->json(array('ok' => false, 'message' => $kendala), 500); }
        $orderId = (int) $f3->get('POST.order_id');
        if ($orderId <= 0) { return $this->json(array('ok' => false, 'message' => 'Order tidak valid.'), 422); }
        if (!$this->poMasihDraft($orderId)) {
            return $this->json(array('ok' => false, 'message' => 'PO order ini sudah terkirim, klaim surat tidak bisa dibatalkan.'), 409);
        }
        try {
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_po_sertifikasi = 'N', tgl_klaim_po_sertifikasi = NULL, id_user_klaim_po_sertifikasi = NULL, id_order_klaim_po_sertifikasi = NULL
                 WHERE id_order_klaim_po_sertifikasi = ? AND dipilih_po_sertifikasi = 'Y'",
                array(1 => $orderId)
            );
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] batalKlaimSurat: ' . $e->getMessage());
            return $this->json(array('ok' => false, 'message' => 'Gagal membatalkan klaim. Coba lagi.'), 500);
        }
        $this->tautkanSurat($orderId, 0);
        return $this->json(array('ok' => true, 'message' => 'Klaim dibatalkan, surat kembali ke daftar arsip.'));
    }

    /** Belum ada PO (belum disimpan draft / dikirim) -> klaim surat order ini dilepas, supaya surat tidak "nempel". */
    protected function lepasKlaimTanpaPo($orderId) {
        $orderId = (int) $orderId;
        if ($orderId <= 0) { return; }
        try {
            if (\PoSchema::cariPoSertifikasi($this->db, $orderId)) { return; }   // sudah ada PO (draft / terkirim): klaim dibiarkan
            if ($this->pastikanKolomKlaim() !== '') { return; }
            $this->db->exec(
                "UPDATE sil2020.tb_surat_keluar SET dipilih_po_sertifikasi = 'N', tgl_klaim_po_sertifikasi = NULL, id_user_klaim_po_sertifikasi = NULL, id_order_klaim_po_sertifikasi = NULL
                 WHERE id_order_klaim_po_sertifikasi = ? AND dipilih_po_sertifikasi = 'Y'",
                array(1 => $orderId)
            );
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] lepasKlaimTanpaPo: ' . $e->getMessage());
        }
    }

    /** GET /petunjuk-operasional/sertifikasi/@id/edit */
    public function edit($f3, $params) {
        return $this->tampilkan($f3, $params, false);
    }

    /** GET /petunjuk-operasional/sertifikasi/@id/lihat -- hanya melihat preview dokumen PO (tanpa form), dipakai ikon mata di daftar PO. */
    public function lihat($f3, $params) {
        return $this->tampilkan($f3, $params, true);
    }

    protected function tampilkan($f3, $params, $lihat) {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain() && !($lihat && \petunjuk_operasional\PoPeranKatim::penggunaPo($this->getUserRole()))) {   // Tim Kerja Pengujian tetap boleh MELIHAT dokumen PO Sertifikasi
            $this->setFlashError('PO Sertifikasi tidak tersedia untuk role Anda.');
            $f3->reroute('/petunjuk-operasional');
            return;
        }
        $this->kendalaSkema();
        $po = null;
        if (\PoSchema::siap()) {
            try {
                $po = \PoSchema::ambilPoSertifikasi($this->db, (int) $params['id']);
            } catch (\Throwable $e) {
                error_log('[PO Sertifikasi] gagal baca PO: ' . $e->getMessage());
            }
        }
        if (!$po) {
            $this->setFlashError('PO Sertifikasi tidak ditemukan.');
            $f3->reroute('/petunjuk-operasional?layanan=sertifikasi');
            return;
        }
        $editKatim = !$lihat && $this->bolehEditKatim($po);   // Ketua Tim mengedit PO sendiri saat review (tombol Edit PO di slide), sama dengan PO OPTI
        $katimKerja = !$lihat && $this->katimKerja($po);      // Ketua Tim mengerjakan sendiri revisi permintaan PPK BLU
        if (!$lihat && $this->terlarangMenulis() && !$editKatim && !$katimKerja) {
            // Ketua Tim hanya melihat dokumen, tidak mengedit (kecuali saat PO menunggu reviewnya)
            $f3->reroute('/petunjuk-operasional/sertifikasi/' . (int) $params['id'] . '/lihat');
            return;
        }
        if (!$lihat && !in_array((string) ($po['status'] ?? ''), ['', 'draft'], true) && !$this->sedangRevisi($po) && !$editKatim) {
            // PO yang sudah dikirim hanya bisa dilihat (edit lagi hanya lewat permintaan revisi)
            $this->setFlashWarning('PO yang sudah terkirim tidak bisa diedit lagi.');
            $f3->reroute('/petunjuk-operasional/sertifikasi/' . (int) $po['id'] . '/lihat');
            return;
        }

        $order = null;
        try {
            $rows = $this->queryOrderLayak((int) $po['order_id'], false);
            if (!empty($rows[0])) {
                $order = $this->lengkapiInfoOrder($this->petakanOrder($rows[0]));
            }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal baca order PO: ' . $e->getMessage());
        }
        if ($order === null) {
            // order di SISERTIFIKASI sudah tidak terbaca -> tetap bisa dibuka dari data yang tersimpan
            $order = ['id' => (int) $po['order_id'], 'nomor_order' => '', 'no_pks' => '', 'mitra' => '', 'alamat' => (string) ($po['alamat'] ?? ''),
                      'no_id_order' => '', 'tanggal_order' => '', 'status_order' => '', 'nilai_kontrak' => 0, 'keterangan' => '', 'lunas' => null, 'tanggal_bayar' => '',
                      'tanggal_pendaftaran' => '', 'jenis_sertifikasi' => '', 'kegiatan' => '', 'jenis_ws' => ''];
        }

        $data = \PoSchema::formDariBaris($po); // isi form dari kolom-kolom po_kegiatan
        $tgl = (string) ($po['tanggal_po'] ?? '');
        $poInfo = [
            'id'         => (int) $po['id'],
            'nomor'      => (string) ($po['nomor_po'] ?? ''),
            'tanggal_po' => ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) ? date('Y-m-d', strtotime($tgl)) : '',
            'dikirim'    => $this->tglDikirimTeks($po),
            'dibuat'     => !empty($po['created_at']) && strtotime((string) $po['created_at']) ? date('d/m/Y', strtotime((string) $po['created_at'])) : '',
            'judul'      => (string) ($po['judul_kegiatan'] ?? ''),
            'status'     => (string) ($po['status'] ?? ''),
            'data'       => $data,
            'revisi'     => $this->sedangRevisi($po),
            'catatan_revisi' => $this->catatanRevisiEdit($po),
            'katim_mengerjakan' => PoAlurLayananController::katimMengerjakan($po),
            'edit_katim' => $editKatim,
        ];

        $f3->set('klaim_json', $this->jsonHive($this->klaimUntukView((int) $po['order_id'])));
        $f3->set('order_json', $this->jsonHive($order));
        $f3->set('po_json', $this->jsonHive($poInfo));
        $this->setVarMaster($f3);
        $f3->set('mode_lihat', $lihat ? 'true' : 'false');
        $f3->set('tanggal_default', date('Y-m-d'));
        $f3->set('csrf_po', (string) ($f3->get('csrf_token') ?? ''));

        $this->render(
            'petunjuk_operasional/po_sertifikasi/create.html',
            $lihat ? 'Preview PO Sertifikasi' : 'Edit PO Sertifikasi',
            'po_sertifikasi'
        );
    }

    /** Daftar kekurangan isian (diisi bila aksi=kirim dan ada yang belum lengkap). */
    protected $errKirim = [];

    protected static function adaIsi($v) {
        return !is_array($v) && trim((string) $v) !== '';
    }

    /** Teks polos dari isian rich text (tag, &nbsp;, spasi ganda dibuang). */
    protected static function teksRte($html) {
        $t = preg_replace('/<[^>]*>/', ' ', (string) $html);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace("\xC2\xA0", ' ', $t);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    protected static function angka($v) {
        return is_numeric($v) ? (float) $v : 0.0;
    }

    protected static function hurufUrut($i) {
        $s = '';
        $i = (int) $i;
        do { $s = chr(65 + ($i % 26)) . $s; $i = intdiv($i, 26) - 1; } while ($i >= 0);
        return $s;
    }

    /**
     * Aturan Kirim (dicerminkan dengan validasiKirim() di form): semua isian wajib,
     * KECUALI alamat (alamat perusahaan & bagian Alamat). Draft tidak diperiksa.
     * @return string[] pesan kekurangan; kosong = lengkap
     */
    protected function kekuranganKirim(array $post, array $d) {
        $m = [];
        $isi = function ($v) { return self::adaIsi($v); };

        if (!$isi($post['judul_kegiatan'] ?? '')) { $m[] = 'Judul Kegiatan belum diisi'; }
        if (!$isi($post['jenis'] ?? '')) { $m[] = 'Jenis belum diisi'; }

        // Dasar: a. surat penawaran (nomor + tanggal; romawi & tahun otomatis dari tanggal), b dst. poin penjelasan
        $dp = (isset($d['dasarPenawaran']) && is_array($d['dasarPenawaran'])) ? $d['dasarPenawaran'] : [];
        if (!$isi($dp['nomor'] ?? '')) { $m[] = 'Poin a: nomor surat penawaran belum diisi'; }
        if (!$isi($dp['tanggal'] ?? '')) { $m[] = 'Poin a: tanggal surat penawaran belum diisi'; }
        $poin = (isset($d['dasarPoin']) && is_array($d['dasarPoin'])) ? array_values($d['dasarPoin']) : [];
        if (!$poin) { $m[] = 'Dasar: belum ada poin penjelasan (b, c, ...)'; }
        foreach ($poin as $i => $p) {
            $lbl = 'Dasar: poin ' . \PoSchema::hurufPoin($i + 1);
            $t = self::teksRte(is_array($p) ? ($p['teks'] ?? '') : '');
            if ($t === '') { $m[] = $lbl . ' belum diisi'; }
            elseif (preg_match('/\.{3}|\x{2026}/u', $t)) { $m[] = $lbl . ' masih ada titik-titik (...) yang belum diganti'; }
        }

        foreach (['tujuan' => 'Tujuan', 'ruang' => 'Ruang Lingkup'] as $k => $lbl) {
            $t = self::teksRte($d[$k] ?? '');
            if ($t === '') { $m[] = $lbl . ' belum diisi'; }
            elseif (preg_match('/\.{3}|\x{2026}/u', $t)) { $m[] = $lbl . ' masih ada titik-titik (...) yang belum diganti'; }
        }

        $rt = (isset($d['ruangTbl']) && is_array($d['ruangTbl'])) ? $d['ruangTbl'] : [];
        if (!empty($rt['aktif'])) {
            $kol = (isset($rt['kolom']) && is_array($rt['kolom'])) ? $rt['kolom'] : [];
            $rows = (isset($rt['rows']) && is_array($rt['rows'])) ? $rt['rows'] : [];
            if (!$kol) { $m[] = 'Tabel Ruang Lingkup belum punya kolom (atau matikan centang tabelnya)'; }
            else {
                foreach ($kol as $k) { if (!$isi($k['nama'] ?? '')) { $m[] = 'Tabel Ruang Lingkup: nama kolom belum diisi (atau matikan centang tabelnya)'; break; } }
            }
            if (!$rows) { $m[] = 'Tabel Ruang Lingkup belum punya baris (atau matikan centang tabelnya)'; }
            else {
                foreach ($rows as $r) {
                    $c = (isset($r['c']) && is_array($r['c'])) ? $r['c'] : [];
                    $ada = false;
                    foreach ($c as $v) { if ($isi($v)) { $ada = true; break; } }
                    if (!$ada) { $m[] = 'Tabel Ruang Lingkup: ada baris yang masih kosong (isi, hapus, atau matikan centang tabelnya)'; break; }
                }
            }
        }

        $tim = (isset($d['tim']) && is_array($d['tim'])) ? array_values($d['tim']) : [];
        if (!$tim) { $m[] = 'Tim Pelaksana belum ada anggota'; }
        foreach (['nama' => 'nama petugas', 'tugas' => 'tugas / tanggung jawab', 'uraian' => 'uraian tugas'] as $k => $lbl) {
            $bad = [];
            foreach ($tim as $i => $t) { if (!$isi(is_array($t) ? ($t[$k] ?? '') : '')) { $bad[] = $i + 1; } }
            if ($bad) { $m[] = 'Tim Pelaksana: ' . $lbl . ' belum diisi (baris ' . implode(', ', $bad) . ')'; }
        }

        $rab = (isset($d['rab']) && is_array($d['rab'])) ? $d['rab'] : [];
        $terima = (isset($rab['terima']) && is_array($rab['terima'])) ? array_values($rab['terima']) : [];
        $induk = (isset($rab['induk']) && is_array($rab['induk'])) ? array_values($rab['induk']) : [];
        // RAB dari file Excel: murni dari berkas (tanpa penerimaan / aturan kategori). Berkas harus benar-benar ada di server.
        $rabExcel = (!empty($rab['sumber']) && class_exists('RabExcelLayanan') && \RabExcelLayanan::bersihkan($rab['sumber']) !== null);
        if (!$rabExcel) {
        if (!$terima) { $m[] = 'RAB: penerimaan belum ada'; }
        else {
            $tot = 0.0; $bad = [];
            foreach ($terima as $i => $t) {
                $t = is_array($t) ? $t : [];
                $tot += self::angka($t['nilai'] ?? 0);
                if (!$isi($t['nama'] ?? '')) { $bad[] = $i + 1; }
            }
            if ($bad) { $m[] = 'RAB: keterangan penerimaan belum diisi (baris ' . implode(', ', $bad) . ')'; }
            if ($tot <= 0) { $m[] = 'RAB: nilai penerimaan belum diisi'; }
        }
        $tot_terima_rab = 0.0;
        foreach ($terima as $t) { $tot_terima_rab += self::angka(is_array($t) ? ($t['nilai'] ?? 0) : 0); }
        if (!$induk) { $m[] = 'RAB: rencana pengeluaran belum ada kategori'; }
        // jumlah rincian satu kategori (sama dengan hitungan di form)
        // semua baris rincian satu kategori: kelompok utama (rincian) + kelompok berjudul lain (grup[].rincian)
        $semuaRincian = function ($x) {
            $rr = (isset($x['rincian']) && is_array($x['rincian'])) ? array_values($x['rincian']) : [];
            if (isset($x['grup']) && is_array($x['grup'])) {
                foreach ($x['grup'] as $g) {
                    if (is_array($g) && isset($g['rincian']) && is_array($g['rincian'])) { $rr = array_merge($rr, array_values($g['rincian'])); }
                }
            }
            return $rr;
        };
        $jmlRincian = function ($x) use ($semuaRincian) {
            $rr = $semuaRincian($x);
            $jml = 0.0;
            foreach ($rr as $b) {
                $b = is_array($b) ? $b : [];
                $tarif = self::angka($b['tarif'] ?? 0);
                if ($tarif > 0) {
                    $q = self::angka($b['qty'] ?? 0); $hr = self::angka($b['hari'] ?? 0);
                    $jml += round(($q ?: 1) * ($hr ?: 1) * $tarif);
                } else { $jml += round(self::angka($b['jumlah'] ?? 0)); }
            }
            return $jml;
        };
        // nilai tiap kategori: Nominal (atau total rincian), lalu Persentase dari sisa setelah Nominal, lalu Sisa Penerimaan
        $nilaiInduk = []; $totalNominal = 0.0;
        foreach ($induk as $i => $x) {
            $x = is_array($x) ? $x : [];
            $nilaiInduk[$i] = 0.0;
            if ((string) ($x['tipe'] ?? 'harga') === 'harga') {
                $nilaiInduk[$i] = !empty($x['rinci']) ? $jmlRincian($x) : round(self::angka($x['nilai'] ?? 0));
                $totalNominal += $nilaiInduk[$i];
            }
        }
        $tetapInduk = $totalNominal;
        foreach ($induk as $i => $x) {
            $x = is_array($x) ? $x : [];
            if ((string) ($x['tipe'] ?? 'harga') === 'persen') {
                $nilaiInduk[$i] = round(($tot_terima_rab - $totalNominal) * self::angka($x['persen'] ?? 0) / 100);
                $tetapInduk += $nilaiInduk[$i];
            }
        }
        foreach ($induk as $i => $x) {
            $x = is_array($x) ? $x : [];
            if ((string) ($x['tipe'] ?? 'harga') === 'sisa') { $nilaiInduk[$i] = $tot_terima_rab - $tetapInduk; }
        }
        if ($tot_terima_rab > 0 && $tetapInduk > $tot_terima_rab + 0.5) {
            $m[] = 'RAB: total kategori Nominal dan Persentase melebihi penerimaan sebesar Rp ' . number_format($tetapInduk - $tot_terima_rab, 0, ',', '.');
        }
        foreach ($induk as $i => $x) {
            $x = is_array($x) ? $x : [];
            $h = self::hurufUrut($i);
            $nm = $isi($x['nama'] ?? '') ? '"' . trim((string) $x['nama']) . '"' : 'kategori ' . $h;
            if (!$isi($x['nama'] ?? '')) { $m[] = 'RAB: nama kategori ' . $h . ' belum diisi'; }
            $tipe = (string) ($x['tipe'] ?? 'harga');
            if ($tipe === 'harga') {
                if (!empty($x['rinci'])) {
                    $rr = $semuaRincian($x);
                    if (!$rr) { $m[] = 'RAB: rincian ' . $nm . ' belum ada baris'; continue; }
                    $jml = 0.0; $tanpaNama = 0;
                    foreach ($rr as $b) {
                        $b = is_array($b) ? $b : [];
                        if (!$isi($b['nama'] ?? '')) { $tanpaNama++; }
                        $tarif = self::angka($b['tarif'] ?? 0);
                        if ($tarif > 0) {
                            $q = self::angka($b['qty'] ?? 0); $hr = self::angka($b['hari'] ?? 0);
                            $jml += round(($q ?: 1) * ($hr ?: 1) * $tarif);
                        } else { $jml += round(self::angka($b['jumlah'] ?? 0)); }
                    }
                    if ($tanpaNama) { $m[] = 'RAB: uraian rincian ' . $nm . ' belum diisi'; }
                    elseif ($jml <= 0) { $m[] = 'RAB: nilai rincian ' . $nm . ' belum diisi'; }
                } elseif (round(self::angka($x['nilai'] ?? 0)) <= 0) {
                    $m[] = 'RAB: nilai ' . $nm . ' belum diisi';
                }
            } elseif ($tipe === 'persen' && self::angka($x['persen'] ?? 0) <= 0) {
                $m[] = 'RAB: persen ' . $nm . ' belum diisi';
            }
            // rincian pada Persentase / Sisa Penerimaan: harus ada isinya dan jumlahnya sama dengan nilai kategori
            if ($tipe !== 'harga' && !empty($x['rinci'])) {
                $rr = $semuaRincian($x);
                if (!$rr) { $m[] = 'RAB: rincian ' . $nm . ' belum ada baris'; continue; }
                $tanpaNama = 0;
                foreach ($rr as $b) { if (!$isi(is_array($b) ? ($b['nama'] ?? '') : '')) { $tanpaNama++; } }
                if ($tanpaNama) { $m[] = 'RAB: uraian rincian ' . $nm . ' belum diisi'; }
                else {
                    $selisih = round($nilaiInduk[$i]) - round($jmlRincian($x));
                    if ($selisih != 0) { $m[] = 'RAB: jumlah rincian ' . $nm . ' ' . ($selisih > 0 ? 'kurang' : 'lebih') . ' Rp ' . number_format(abs($selisih), 0, ',', '.') . ' dari nilai kategori'; }
                }
            }
        }

        }

        $jd = (isset($d['jadwal']) && is_array($d['jadwal'])) ? $d['jadwal'] : [];
        $modeJd = (string) ($jd['mode'] ?? 'teks');
        if ($modeJd === 'tanggal') {
            $tglOk = function ($v) { $v = (string) $v; return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false; };
            // jadwal pertama = kunci utama; jadwal berikutnya (Kegiatan II, dst.) = jadwal['extra']
            $blokJd = [$jd];
            if (isset($jd['extra']) && is_array($jd['extra'])) { foreach ($jd['extra'] as $ex) { $blokJd[] = is_array($ex) ? $ex : []; } }
            $romawi = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X'];
            foreach ($blokJd as $bi => $bj) {
                $pre = count($blokJd) > 1 ? 'Jadwal Kegiatan ' . ($romawi[$bi] ?? ($bi + 1)) : 'Jadwal';
                $mulai = (string) ($bj['mulai'] ?? ''); $selesai = (string) ($bj['selesai'] ?? '');
                if (count($blokJd) > 1 && !$isi($bj['judul'] ?? '')) { $m[] = $pre . ': judul kegiatan belum diisi'; }
                if (!$tglOk($mulai)) { $m[] = $pre . ': tanggal mulai belum diisi'; }
                if (!$tglOk($selesai)) { $m[] = $pre . ': tanggal selesai belum diisi'; }
                elseif ($tglOk($mulai) && strtotime($selesai) < strtotime($mulai)) { $m[] = $pre . ': tanggal selesai lebih awal dari tanggal mulai'; }
                $rows = (isset($bj['rows']) && is_array($bj['rows'])) ? $bj['rows'] : [];
                if (!$rows) { $m[] = $pre . ' belum punya kegiatan'; }
                else {
                    $tanpaNama = false; $tanpaCentang = false;
                    foreach ($rows as $r) {
                        $r = is_array($r) ? $r : [];
                        if (!$isi($r['nama'] ?? '')) { $tanpaNama = true; }
                        $tanda = (isset($r['tanda']) && is_array($r['tanda'])) ? $r['tanda'] : [];
                        if (!array_filter($tanda)) { $tanpaCentang = true; }
                    }
                    if ($tanpaNama) { $m[] = $pre . ': nama kegiatan belum diisi'; }
                    if ($tanpaCentang) { $m[] = $pre . ': ada kegiatan yang belum dicentang jadwalnya'; }
                }
            }
        } elseif ($modeJd === 'gantt') {
            $bulan = (isset($jd['bulan']) && is_array($jd['bulan'])) ? $jd['bulan'] : [];
            $rows = (isset($jd['rows']) && is_array($jd['rows'])) ? $jd['rows'] : [];
            if (!$bulan) { $m[] = 'Jadwal belum punya bulan'; }
            else { foreach ($bulan as $b) { if (!$isi(is_array($b) ? ($b['nama'] ?? '') : '')) { $m[] = 'Jadwal: nama bulan belum diisi'; break; } } }
            if (!$rows) { $m[] = 'Jadwal belum punya kegiatan'; }
            else {
                $tanpaNama = false; $tanpaCentang = false;
                foreach ($rows as $r) {
                    $r = is_array($r) ? $r : [];
                    if (!$isi($r['nama'] ?? '')) { $tanpaNama = true; }
                    $on = (isset($r['on']) && is_array($r['on'])) ? $r['on'] : [];
                    if (!array_filter($on)) { $tanpaCentang = true; }
                }
                if ($tanpaNama) { $m[] = 'Jadwal: nama kegiatan belum diisi'; }
                if ($tanpaCentang) { $m[] = 'Jadwal: ada kegiatan yang belum dicentang minggunya'; }
            }
        } elseif (self::teksRte($d['jadwalTeks'] ?? '') === '') {
            $m[] = 'Jadwal belum diisi';
        }

        foreach (\PoTtd::kekurangan(\PoTtd::bersihkan(isset($d['ttd']) ? $d['ttd'] : [])) as $pesan) {
            $m[] = $pesan;
        }
        return $m;
    }

    /** Tanggal PO dikirim (d/m/Y): kolom tanggal_dikirim; PO terkirim versi lama (belum ada kolom/isinya) memakai tanggal PO-nya. */
    protected function tglDikirimTeks($po) {
        if (trim((string) ($po['nomor_po'] ?? '')) === '') { return ''; }
        $t = (string) ($po['tanggal_dikirim'] ?? '');
        if ($t === '' || strpos($t, '0000') === 0 || !strtotime($t)) { $t = (string) ($po['tanggal_po'] ?? ''); }
        return ($t !== '' && strpos($t, '0000') !== 0 && strtotime($t)) ? date('d/m/Y', strtotime($t)) : '';
    }

    /** Balasan 422 untuk input yang ditolak; sertakan daftar kekurangan bila dari validasi Kirim. */
    protected function tolakInput($err) {
        $out = ['ok' => false, 'message' => $err];
        if ($this->errKirim) { $out['errors'] = $this->errKirim; }
        return $this->json($out, 422);
    }

    /**
     * Validasi & rapikan input form. Return [pesanError|null, data].
     * Form mengirim seluruh isian sebagai satu JSON di field 'isi_form' (hanya untuk perjalanan data);
     * di sini dipecah ke kolom-kolom po_kegiatan lewat PoSchema::kolomDariForm(). Tidak ada kolom JSON gabungan.
     */
    protected function bacaInput($f3, $orderRaw = null, $tglTetap = null) {
        $post = $f3->get('POST');

        $this->errKirim = [];
        if (((string) ($post['aksi'] ?? '')) === 'kirim') {
            $dd = json_decode((string) ($post['isi_form'] ?? ''), true);
            $kurang = $this->kekuranganKirim($post, is_array($dd) ? $dd : []);
            if ($kurang) {
                $this->errKirim = $kurang;
                return ['Data PO belum lengkap, semua isian wajib diisi kecuali alamat.', null];
            }
        }

        // Tanggal PO tidak diisi dari form (sama seperti PO Pengujian): dibuat sekali saat PO pertama kali disimpan (draft / kirim),
        // yaitu hari ini (WIB), lalu TETAP walau PO diedit / dikirim belakangan ($tglTetap = tanggal PO yang sudah tercatat).
        // Tanggal PO dikirim TIDAK dari form: dicatat otomatis (tanggal_dikirim) saat PO dikirim, dan jadi patokan bulan/tahun Nomor PO.
        $tgl = ($tglTetap !== null && $tglTetap !== '') ? (string) $tglTetap : \PoSchema::hariIniWib();
        $judul = trim((string) ($post['judul_kegiatan'] ?? ''));
        if ($judul === '') {
            return ['Judul Kegiatan wajib diisi.', null];
        }
        if (function_exists('mb_substr')) { $judul = mb_substr($judul, 0, 255); } else { $judul = substr($judul, 0, 255); }
        $alamat = trim((string) ($post['alamat'] ?? ''));

        $raw = (string) ($post['isi_form'] ?? '');
        if ($raw === '' || strlen($raw) > 3000000) {
            return ['Data PO kosong atau terlalu besar.', null];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['Data PO tidak valid.', null];
        }
        // nilai kolom biasa dan isi form dijaga selalu sama
        $decoded['tanggal'] = $tgl;
        $decoded['judul']   = $judul;
        $decoded['jenis']   = trim((string) ($post['jenis'] ?? ''));
        $decoded['alamat']  = $alamat;
        // Nilai Kontrak = total_nilai_kontrak order, baris pertama penerimaan; tidak bisa diubah dari form
        if (is_array($orderRaw) && (float) ($orderRaw['total_nilai_kontrak'] ?? 0) > 0) {
            $terima = (isset($decoded['rab']['terima']) && is_array($decoded['rab']['terima'])) ? array_values($decoded['rab']['terima']) : [];
            $kunci = ['nama' => 'Nilai Kontrak', 'nilai' => (float) $orderRaw['total_nilai_kontrak']];
            if ($terima && is_array($terima[0]) && preg_match('/^nilai kontrak$/i', trim((string) ($terima[0]['nama'] ?? '')))) {
                $terima[0] = $kunci;
            } else {
                array_unshift($terima, $kunci);
            }
            if (!isset($decoded['rab']) || !is_array($decoded['rab'])) { $decoded['rab'] = []; }
            $decoded['rab']['terima'] = $terima;
        }

        return [null, [
            'tanggal_po' => $tgl,
            'judul'      => $judul,
            'alamat'     => $alamat === '' ? null : $alamat,
            // dasar(+dasar_struktur), tujuan, ruang_lingkup, tim_pelaksana, rab, jadwal, jenis, ...; poin pembayaran ikut ditulis di kolom `dasar`
            'kolom'      => \PoSchema::kolomDariForm($decoded, $this->teksPembayaran($orderRaw, $decoded['perusahaan'] ?? '')),
        ]];
    }


    /**
     * POST /petunjuk-operasional/sertifikasi/simpan  (AJAX, balasan JSON)
     * Membuat PO baru: nomor PO diterbitkan dari po_nomor_urut + baris po_kegiatan dibuat dalam
     * satu transaksi (gagal simpan -> nomor tidak terbuang).
     */
    public function simpan($f3) {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain() || $this->terlarangMenulis()) {
            return $this->json(['ok' => false, 'message' => 'PO Sertifikasi tidak tersedia untuk role Anda.'], 403);
        }

        $kendala = $this->kendalaSkema();
        if ($kendala !== '') {
            return $this->json(['ok' => false, 'message' => $kendala], 500);
        }

        $orderId = (int) ($f3->get('POST.order_id') ?? 0);
        if ($orderId <= 0) {
            return $this->json(['ok' => false, 'message' => 'PO harus dibuat dari order. Pilih order dulu lewat Petunjuk Operasional > Sertifikasi.'], 422);
        }
        try {
            $rows = $this->queryOrderLayak($orderId, false);
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal validasi order saat simpan: ' . $e->getMessage());
            return $this->json(['ok' => false, 'message' => 'Gagal membaca order dari database SISERTIFIKASI.'], 500);
        }
        if (empty($rows[0])) {
            return $this->json(['ok' => false, 'message' => 'Order sertifikasi tidak ditemukan atau belum memenuhi syarat.'], 422);
        }

        list($err, $in) = $this->bacaInput($f3, $rows[0]);
        if ($err !== null) {
            return $this->tolakInput($err);
        }
        $status = $this->statusDariAksi($f3);

        try {
            $ada = \PoSchema::cariPoSertifikasi($this->db, $orderId);
            if ($ada) {
                return $this->json(['ok' => false, 'message' => 'Order ini sudah punya PO.', 'redirect' => $this->urlEdit($ada['id'])], 409);
            }

            \PoSchema::pastikanTabelNomor($this->db); // DDL harus di luar transaksi
            $this->db->begin();
            try {
                // [BARU] nomor baru diterbitkan hanya saat PO DIKIRIM (bulan/tahun = tanggal kirim, WIB); draft belum bernomor
                $nomor = ($status === 'terkirim')
                    ? \PoSchema::nomorBaru($this->db, \PoSchema::hariIniWib(), false)
                    : ['id' => null, 'detail_nomor' => null];
                $now = date('Y-m-d H:i:s');
                $poId = \PoSchema::sisipPo($this->db, array_merge($in['kolom'], [
                    'order_id'       => $orderId,
                    'layanan'        => \PoSchema::SERTIFIKASI,
                    'nomor_po'       => $nomor['detail_nomor'],
                    'id_nomor_urut'  => $nomor['id'],
                    'tanggal_po'     => $in['tanggal_po'],
                    'tanggal_dikirim' => ($status === 'terkirim') ? \PoSchema::sekarangWib() : null,
                    'judul_kegiatan' => $in['judul'],
                    'alamat'         => $in['alamat'],
                    'status'         => $status,
                    'created_by'     => (int) $this->getUserId(),
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]));
                if ($poId <= 0) {
                    throw new \Exception('PO gagal dibuat.');
                }
                $this->tandaiKlaim($orderId, 'Y'); // order ini sekarang diklaim PO (draft pun dihitung)
                $this->tautkanPo($orderId, (int) $poId);   // arsip: id PO ditulis ke baris order sejak draft
                $this->tautkanSurat($orderId, (int) $poId);   // id surat penawaran yang diklaim -> po_kegiatan.id_arsip_surat
                $this->db->commit();
            } catch (\Throwable $e) {
                try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                throw $e;
            }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal menyimpan PO: ' . $e->getMessage());
            return $this->json(['ok' => false, 'message' => 'Gagal menyimpan PO: ' . $e->getMessage()], 500);
        }

        $kirim = ($status === 'terkirim');
        if ($kirim) { $this->masukReview((int) $poId, false, (string) $nomor['detail_nomor']); }   // [BARU] PO terkirim masuk antrean review Ketua Tim Sertifikasi
        $pesan = $kirim ? 'PO berhasil dibuat dan dikirim.' : 'PO berhasil disimpan sebagai draft.';
        // popup berhasil + pindah ke daftar PO ditangani di halaman form (tab sesuai status)
        return $this->json([
            'ok'             => true,
            'message'        => $pesan,
            'id'             => $poId,
            'nomor'          => (string) $nomor['detail_nomor'],
            'nomor_baru'     => $nomor['detail_nomor'] !== null,
            'tanggal_po'     => $in['tanggal_po'],
            'dikirim'        => $nomor['detail_nomor'] !== null ? date('d/m/Y') : '',
            'dibuat'         => date('d/m/Y'),
            'status'         => $status,
            'redirect'       => $this->urlEdit($poId),
            'redirect_index' => $this->urlIndex($kirim ? 'terkirim' : 'draft'),
        ]);
    }

    /**
     * POST /petunjuk-operasional/sertifikasi/@id/update  (AJAX, balasan JSON)
     * Nomor PO TIDAK berubah saat diedit (sama seperti PO OPTI).
     */
    public function update($f3, $params) {
        $this->requireAuth();
        if ($this->terlarangRoleLayananLain()) {
            return $this->json(['ok' => false, 'message' => 'PO Sertifikasi tidak tersedia untuk role Anda.'], 403);
        }

        $kendala = $this->kendalaSkema();
        if ($kendala !== '') {
            return $this->json(['ok' => false, 'message' => $kendala], 500);
        }

        try {
            $po = \PoSchema::ambilPoSertifikasi($this->db, (int) $params['id']);
        } catch (\Throwable $e) {
            $po = null;
        }
        if (!$po) {
            return $this->json(['ok' => false, 'message' => 'PO Sertifikasi tidak ditemukan.'], 404);
        }
        $editKatim = $this->bolehEditKatim($po);   // Ketua Tim mengedit saat review: status & antrean review tidak berubah
        $katimKerja = $this->katimKerja($po);      // Ketua Tim mengerjakan sendiri revisi permintaan PPK BLU
        if ($this->terlarangMenulis() && !$editKatim && !$katimKerja) {
            return $this->json(['ok' => false, 'message' => 'Ketua Tim hanya bisa mengedit PO yang sedang menunggu reviewnya.'], 403);
        }
        $statusLama = (string) ($po['status'] ?? 'draft');
        $revisi = $this->sedangRevisi($po);   // [BARU] PO terkirim yang diminta revisi Ketua Tim: isi boleh diubah, status tetap terkirim
        if (!in_array($statusLama, ['', 'draft'], true) && !$revisi && !$editKatim) {
            // PO yang sudah dikirim terkunci; perubahan hanya lewat permintaan revisi (Review)
            return $this->json(['ok' => false, 'message' => $statusLama === 'terkirim'
                ? 'PO ini sudah terkirim dan tidak bisa diedit lagi. Perubahan hanya bisa lewat permintaan revisi.'
                : 'PO ini sudah berstatus "' . $statusLama . '" dan tidak bisa diubah lagi.'], 409);
        }
        $status = ($revisi || $editKatim) ? $statusLama : $this->statusDariAksi($f3);   // PO terkirim tetap pada statusnya (terkirim / disetujui_mitra bila revisi datang dari PPK BLU)
        $kirimRevisi = $revisi && ((string) $f3->get('POST.aksi') === 'kirim');
        if ($kirimRevisi) {
            $tahan = $this->catatanBelumDiperbaiki($po);
            if ($tahan > 0) {
                $dari = (string) ($po['minta_dari'] ?? '') === 'ppk' ? 'PPK BLU' : 'Ketua Tim';
                return $this->json(['ok' => false, 'message' => 'Masih ' . $tahan . ' catatan ' . $dari . ' yang belum ditandai sudah diperbaiki. Centang tiap catatan yang sudah diperbaiki (di pita Catatan revisi atau panel Catatan), lalu kirim revisi.'], 422);
            }
        }

        $orderRaw = null;
        try {
            $ro = $this->queryOrderLayak((int) $po['order_id'], false);
            $orderRaw = !empty($ro[0]) ? $ro[0] : null;
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal baca order saat update: ' . $e->getMessage());
        }

        // PO yang sudah bernomor: nomornya TETAP; Tanggal PO (tanggal dibuat) juga TETAP (dibuat saat PO pertama kali disimpan), tanggal dikirimnya tidak berubah
        $sudahNomor = trim((string) ($po['nomor_po'] ?? '')) !== '';
        $tglLama = (string) ($po['tanggal_po'] ?? '');
        $tglTetap = ($tglLama !== '' && strpos($tglLama, '0000') !== 0 && strtotime($tglLama)) ? date('Y-m-d', strtotime($tglLama)) : null;
        list($err, $in) = $this->bacaInput($f3, $orderRaw, $tglTetap);
        if ($err !== null) {
            return $this->tolakInput($err);
        }

        $nomorBaru = null;
        try {
            $ubah = array_merge($in['kolom'], [
                'tanggal_po'     => $in['tanggal_po'],
                'judul_kegiatan' => $in['judul'],
                'alamat'         => $in['alamat'],
                'status'         => $status,
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            if (!$sudahNomor && $status === 'terkirim') {
                // [BARU] draft dikirim untuk pertama kali -> nomor diterbitkan sekarang (bulan/tahun = hari kirim, WIB);
                // nomor + update PO satu transaksi supaya gagal simpan tidak membuang nomor
                \PoSchema::pastikanTabelNomor($this->db); // DDL harus di luar transaksi
                $this->db->begin();
                try {
                    $nomorBaru = \PoSchema::nomorBaru($this->db, \PoSchema::hariIniWib(), false);
                    $ubah['tanggal_dikirim'] = \PoSchema::sekarangWib();
                    $ubah['nomor_po']      = $nomorBaru['detail_nomor'];
                    $ubah['id_nomor_urut'] = $nomorBaru['id'];
                    \PoSchema::ubahPo($this->db, (int) $po['id'], $ubah);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    try { $this->db->rollback(); } catch (\Throwable $eRb) {}
                    throw $e;
                }
            } else {
                \PoSchema::ubahPo($this->db, (int) $po['id'], $ubah);
            }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal memperbarui PO: ' . $e->getMessage());
            return $this->json(['ok' => false, 'message' => 'Gagal memperbarui PO: ' . $e->getMessage()], 500);
        }
        $this->tandaiKlaim((int) $po['order_id'], 'Y'); // PO lama (dibuat sebelum kolom penanda ada) ikut terisi saat disimpan ulang
        $this->tautkanPo((int) $po['order_id'], (int) $po['id']);
        $this->tautkanSurat((int) $po['order_id'], (int) $po['id']);
        $nomorAkhir = $nomorBaru ? $nomorBaru['detail_nomor'] : (string) ($po['nomor_po'] ?? '');

        $kirim = ($status === 'terkirim');
        if ($editKatim) {
            // jejak di tab Alur + kabari pembuat PO (sama dengan PO OPTI); PO tetap menunggu review
            $uidK = (int) $this->getUserId();
            $namaK = $this->namaUserSert([$uidK]);
            $this->pesanChat((int) $po['id'], 'katim', (isset($namaK[$uidK]) ? $namaK[$uidK] : 'Ketua Tim') . ' (Ketua Tim) mengedit isi PO ini saat review.', true);
            $this->kabariSert([(int) ($po['created_by'] ?? 0)], 'PO diedit Ketua Tim', 'PO ' . $nomorAkhir . ' diperbarui langsung oleh Ketua Tim saat review.');
        } elseif ($revisi) {
            if ($kirimRevisi) {
                if ($katimKerja) {   // Ketua Tim mengerjakan sendiri revisi PPK BLU: langsung kembali ke PPK BLU (tanpa review ulang oleh dirinya sendiri)
                    if (PoAlurLayananController::kirimKatimKePpk($this->db, $po, (int) $this->getUserId()) < 1) {
                        return $this->json(['ok' => false, 'message' => 'Perubahan tersimpan, tetapi status PO sudah berubah sehingga tidak bisa dikirim ke PPK BLU. Muat ulang halaman.'], 409);
                    }
                } else {
                    $this->masukReview((int) $po['id'], true, $nomorAkhir);   // revisi dikirim ulang -> kembali ke antrean review Ketua Tim
                }
            }
        } elseif ($kirim) {
            $this->masukReview((int) $po['id'], false, $nomorAkhir);   // draft dikirim untuk pertama kali
        }
        $pesan = $editKatim
            ? 'Perubahan PO tersimpan. PO tetap menunggu review Anda.'
            : ($revisi
            ? ($kirimRevisi ? ($katimKerja ? 'Revisi PO berhasil disimpan dan dikirim ke PPK BLU.' : 'Revisi PO berhasil disimpan dan dikirim ulang ke Ketua Tim.') : 'Perubahan revisi tersimpan (belum dikirim).')
            : ($kirim ? 'PO berhasil diperbarui dan dikirim.' : 'PO berhasil diperbarui sebagai draft.'));
        return $this->json([
            'ok'             => true,
            'message'        => $pesan,
            'id'             => (int) $po['id'],
            'nomor'          => $nomorAkhir,
            'nomor_baru'     => $nomorBaru !== null,
            'tanggal_po'     => $in['tanggal_po'],
            'dikirim'        => $nomorBaru !== null ? date('d/m/Y') : $this->tglDikirimTeks($po),
            'status'         => $status,
            'redirect_index' => ($editKatim || $katimKerja) ? (\Base::instance()->get('BASE') . '/po-kegiatan?divisi=sertifikasi&tab=tindakan&semua=1&buka=' . (int) $po['id']) : $this->urlIndex(($kirim || $revisi) ? 'terkirim' : 'draft'),
        ]);
    }

    /* ================================================================
     * [BARU] ALUR PO SERTIFIKASI (sama dengan PO OPTI, tanpa Humas): Tim Kerja kirim -> Ketua Tim review -> Tim Mitra -> PPK BLU -> [Kepala Balai] -> PO Aktif
     * Pakai kolom status_review yang sama dengan PO OPTI: menunggu_review -> (perlu_revisi -> direvisi ->) disetujui.
     * Aksi tiap pihak (setujui, minta revisi, verifikasi, dst.) berjalan di PoAlurLayananController (rute .../alur/aksi); berkas ini mengurus form PO dan data slide Review.
     * ================================================================ */

    /** Hanya Ketua Tim Sertifikasi dan Superadmin yang boleh menyetujui / meminta revisi. */
    protected function bolehReview() {
        return $this->isSuperadmin() || $this->isKetuaSertifikasi();
    }

    /** Ketua Tim / Superadmin boleh mengedit isi PO selagi PO menunggu reviewnya (tombol Edit PO di slide review). Status dan antrean review tidak berubah. */
    protected function bolehEditKatim($po) {
        return $this->bolehReview() && (string) ($po['status'] ?? '') === 'terkirim'
            && in_array((string) ($po['status_review'] ?? ''), ['', 'menunggu_review', 'direvisi'], true);
    }

    /** PO yang sedang diminta revisi (Ketua Tim, PPK BLU atau Kepala Balai): isinya boleh diedit lagi oleh pembuat. Aturan sama dengan alur Pengujian / Kalibrasi. */
    protected function sedangRevisi($po) {
        return PoAlurLayananController::sedangRevisi((array) $po);
    }

    /** Revisi permintaan PPK BLU yang dikerjakan Ketua Tim sendiri (keputusan "Kerjakan sendiri"): Ketua Tim yang mengeditnya, lalu PO kembali ke PPK BLU. */
    protected function katimKerja($po) {
        return $this->bolehReview() && $this->sedangRevisi($po) && PoAlurLayananController::katimMengerjakan((array) $po);
    }

    /** Jumlah catatan putaran revisi yang sedang berjalan yang belum ditandai sudah diperbaiki (0 untuk revisi Kepala Balai: tanpa catatan per bagian). */
    protected function catatanBelumDiperbaiki(array $po) {
        $md = (string) ($po['minta_dari'] ?? '');
        if ($md === 'kabalai') { return 0; }
        $this->siapkanCatatan();
        return $md === 'ppk'
            ? PoAlurLayananController::catatanBelumSelesai($this->db, (int) $po['id'], (int) ($po['ronde_ppk'] ?? 0), 'ppk')
            : PoAlurLayananController::catatanBelumSelesai($this->db, (int) $po['id'], (int) ($po['ronde_revisi'] ?? 0), 'review');
    }

    /** Nama pengguna dari tb_arsipuser (database Sekretariat). Peta: id_user => nama_user. */
    protected function namaUserSert(array $ids) {
        $bersih = [];
        foreach ($ids as $id) {
            $n = (int) $id;
            if ($n > 0) { $bersih[$n] = true; }
        }
        if (empty($bersih) || !$this->dbSekretariat) { return []; }
        $peta = [];
        try {
            $rows = $this->dbSekretariat->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user IN (" . implode(',', array_keys($bersih)) . ")");
            foreach ($rows as $r) { $peta[(int) $r['id_user']] = (string) $r['nama_user']; }
        } catch (\Throwable $e) {
            // nama dikosongkan kalau database Sekretariat tidak terjangkau
        }
        return $peta;
    }

    /** Catatan pada thread PO (po_chat). sisi: 'katim' | 'pembuat'. sistem = true untuk pesan otomatis. Tidak pernah menggagalkan proses utama. */
    protected function pesanChat($poId, $sisi, $teks, $sistem) {
        try {
            $this->db->exec(
                "INSERT INTO po_chat (po_id, pengirim_id, sisi, pesan, sistem, created_at) VALUES (?, ?, ?, ?, ?, NOW())",
                [1 => (int) $poId, 2 => (int) $this->getUserId(), 3 => $sisi, 4 => $teks, 5 => $sistem ? 1 : 0]
            );
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal mencatat pesan PO: ' . $e->getMessage());
        }
    }

    /** Web Push (kalau terpasang) ke beberapa pengguna; tautannya ke halaman Review PO Sertifikasi. */
    protected function kabariSert(array $userIds, $judul, $pesan) {
        if (!class_exists('PushNotifikasi')) { return; }
        $base = (string) \Base::instance()->get('BASE');
        $sudah = [];
        foreach ($userIds as $id) {
            $id = (int) $id;
            if ($id <= 0 || isset($sudah[$id])) { continue; }
            $sudah[$id] = true;
            try {
                \PushNotifikasi::kirim($this->db, $id, $judul, $pesan, $base . '/petunjuk-operasional/sertifikasi/review', 'po-review');
            } catch (\Throwable $e) {
                // notifikasi bersifat pelengkap
            }
        }
    }

    /** PO baru dikirim ($ulang = false) atau revisi dikirim ulang ($ulang = true): masuk antrean review Ketua Tim Sertifikasi. */
    protected function masukReview($poId, $ulang, $nomor) {
        try {
            if ($ulang) {
                $this->db->exec(
                    "UPDATE po_kegiatan SET status_review = 'direvisi', revisi_at = NOW(), revisi_dibaca_at = NULL WHERE id = ? AND status_review = 'perlu_revisi'",
                    [1 => (int) $poId]
                );
            } else {
                $this->db->exec(
                    "UPDATE po_kegiatan SET dikirim_at = NOW(), status_review = 'menunggu_review', reviewed_at = NULL, reviewed_by = NULL WHERE id = ?",
                    [1 => (int) $poId]
                );
            }
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal memasukkan PO ke antrean review: ' . $e->getMessage());
        }
        $this->pesanChat($poId, 'pembuat', $ulang ? 'Revisi PO dikirim ulang untuk direview.' : 'PO dikirim untuk direview.', true);
        $this->kabariSert(
            \PoReviewController::idKatim($this->db, 'sertifikasi'),
            $ulang ? 'Revisi PO Sertifikasi masuk' : 'PO Sertifikasi menunggu review',
            'PO ' . $nomor . ($ulang ? ' sudah direvisi dan menunggu review ulang.' : ' baru dikirim dan menunggu review.')
        );
    }

    /**
     * Daftar PO Sertifikasi yang sudah dikirim, lengkap dengan keadaan review-nya.
     * keadaan: menunggu (baru masuk) | direvisi (revisi dikirim ulang) | perlu_revisi | disetujui
     */
    protected function dataReview($hanyaId = 0) {
        $this->ensureDatabaseSertifikasi();
        $dbName = $this->namaDbSertifikasi();
        // Draft hanya ikut dimuat untuk satu PO (slide dari Daftar PO) dan hanya bagi Superadmin / Tim Kerja Sertifikasi
        $stDraft = ((int) $hanyaId > 0 && ($this->isSuperadmin() || $this->isTimSertifikasi())) ? ", 'draft'" : '';
        $akhir = " WHERE p.layanan = ? AND p.status IN ('terkirim', 'disetujui_mitra', 'disetujui'{$stDraft})" . ((int) $hanyaId > 0 ? ' AND p.id = ' . (int) $hanyaId : '') . " ORDER BY p.updated_at DESC, p.id DESC";
        $varian = [
            "SELECT p.*, a.nomor_order, a.no_id_order, a.total_nilai_kontrak, a.total_bayar_kontrak, c.nmcustomer, c.pt_cv FROM po_kegiatan p
               LEFT JOIN `{$dbName}`.`tb_arsip_sertifikasi` a ON a.id_arsip_sertifikasi = p.order_id
               LEFT JOIN tb_customer c ON c.id_customer = a.id_customer" . $akhir,
            // cadangan bila database SISERTIFIKASI tidak terbaca: daftar tetap tampil tanpa No. Order & Mitra dari order
            "SELECT p.*, NULL AS nomor_order, NULL AS no_id_order, NULL AS total_nilai_kontrak, NULL AS total_bayar_kontrak, NULL AS nmcustomer, NULL AS pt_cv FROM po_kegiatan p" . $akhir,
        ];
        $rows = [];
        foreach ($varian as $sql) {
            try {
                $rows = $this->db->exec($sql, [1 => \PoSchema::SERTIFIKASI]);
                break;
            } catch (\Throwable $e) {
                error_log('[PO Sertifikasi] gagal membaca daftar review: ' . $e->getMessage());
                $rows = [];
            }
        }
        $ids = [];
        $pembuat = [];
        foreach ($rows as $r) { $ids[] = (int) $r['id']; $pembuat[] = (int) ($r['created_by'] ?? 0); $pembuat[] = (int) ($r['disetujui_by'] ?? 0); $pembuat[] = (int) ($r['reviewed_by'] ?? 0); }
        $nama = $this->namaUserSert($pembuat);

        // riwayat alur (pesan sistem po_chat) -- hanya dimuat untuk satu PO (slide Review), bukan untuk daftar
        $riwayat = [];
        if ($ids && (int) $hanyaId > 0) {
            try {
                $rs = $this->db->exec("SELECT po_id, pesan, created_at FROM po_chat WHERE po_id IN (" . implode(',', $ids) . ") AND sistem = 1 ORDER BY id ASC");
                foreach ($rs as $m) { $riwayat[(int) $m['po_id']][] = ['pesan' => (string) $m['pesan'], 'waktu' => (string) $m['created_at']]; }
            } catch (\Throwable $e) {
                // tanpa riwayat
            }
            // jejak alur yang dicatat mesin alur bersama (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai): digabung dengan pesan di atas, urut waktu
            try {
                $this->siapkanCatatan();
                $teksAksi = [
                    'kirim' => 'PO dikirim', 'kirim_revisi' => 'Revisi dikirim ulang', 'setujui' => 'Disetujui Ketua Tim', 'minta_revisi' => 'Diminta revisi',
                    'validasi_mitra' => 'Diverifikasi Tim Mitra', 'validasi_ppk' => 'Diverifikasi PPK BLU', 'verifikasi_kabalai' => 'Diverifikasi Kepala Balai',
                    'kembalikan_ppk' => 'Dikembalikan Kepala Balai ke PPK BLU', 'disposisi_pembuat' => 'Revisi PPK BLU didisposisikan ke pembuat PO',
                    'kerjakan_sendiri' => 'Revisi PPK BLU dikerjakan Ketua Tim sendiri', 'kirim_ppk' => 'Revisi selesai, dikirim ke PPK BLU',
                ];
                $namaTahap = ['katim' => 'Ketua Tim', 'ppk' => 'PPK BLU', 'kabalai' => 'Kepala Balai', 'mitra' => 'Tim Mitra', 'pembuat' => 'Tim Kerja'];
                $ikonAksi = ['setujui' => 'bi-check2-circle', 'minta_revisi' => 'bi-pencil-square', 'validasi_mitra' => 'bi-patch-check', 'validasi_ppk' => 'bi-patch-check',
                             'verifikasi_kabalai' => 'bi-patch-check', 'kembalikan_ppk' => 'bi-arrow-return-left', 'disposisi_pembuat' => 'bi-person-up', 'kerjakan_sendiri' => 'bi-pencil'];
                foreach ($this->db->exec("SELECT po_id, tahap, aksi, nama, catatan, created_at FROM po_alur_log WHERE po_id IN (" . implode(',', $ids) . ") ORDER BY id ASC") as $m) {
                    $aksi = (string) $m['aksi'];
                    $oleh = isset($namaTahap[$m['tahap']]) ? $namaTahap[$m['tahap']] : 'Tim Kerja';
                    $teks = isset($teksAksi[$aksi]) ? $teksAksi[$aksi] : $aksi;
                    if ($aksi === 'minta_revisi') { $teks = 'Diminta revisi oleh ' . $oleh; }
                    $riwayat[(int) $m['po_id']][] = [
                        'pesan' => $teks . (trim((string) $m['nama']) !== '' ? ' (' . $m['nama'] . ')' : ''), 'waktu' => (string) $m['created_at'],
                        'oleh' => $oleh, 'ic' => isset($ikonAksi[$aksi]) ? $ikonAksi[$aksi] : 'bi-send', 'cat' => (string) $m['catatan'], 'aksi' => $aksi,
                    ];
                }
                foreach ($riwayat as $pid => $lst) { usort($lst, function ($a, $b) { return strcmp($a['waktu'], $b['waktu']); }); $riwayat[$pid] = $lst; }
            } catch (\Throwable $e) {
                // tanpa jejak alur
            }
        }

        // catatan revisi terakhir dari Ketua Tim (po_chat, bukan pesan sistem) untuk PO yang sedang diminta revisi
        $catatan = [];
        if ($ids) {
            try {
                $cs = $this->db->exec("SELECT po_id, pesan FROM po_chat WHERE po_id IN (" . implode(',', $ids) . ") AND sisi = 'katim' AND sistem = 0 ORDER BY id ASC");
                foreach ($cs as $c) { $catatan[(int) $c['po_id']] = (string) $c['pesan']; }
            } catch (\Throwable $e) {
                // tanpa catatan
            }
        }

        $base = (string) \Base::instance()->get('BASE');
        $sah = function ($v) { $v = trim((string) $v); return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d H:i:s', strtotime($v)) : ''; };
        $hasil = [];
        if ((int) $hanyaId > 0) { $this->siapkanCatatan(); }
        foreach ($rows as $r) {
            $sr = (string) ($r['status_review'] ?? '');
            $keadaan = ((string) ($r['status'] ?? '') === 'draft') ? 'draft' : (($sr === 'disetujui') ? 'disetujui' : (($sr === 'perlu_revisi') ? 'perlu_revisi' : (($sr === 'direvisi') ? 'direvisi' : 'menunggu')));
            $order = trim((string) ($r['nomor_order'] ?? ''));
            if ($order === '') { $order = trim((string) ($r['no_id_order'] ?? '')); }
            $mitra = (($r['nmcustomer'] ?? '') !== '' || ($r['pt_cv'] ?? '') !== '')
                ? \Customer::formatNamaPerusahaan($r['pt_cv'] ?? '', $r['nmcustomer'] ?? '')
                : trim((string) ($r['nama_perusahaan'] ?? ''));
            $id = (int) $r['id'];
            $namaKatim = isset($nama[(int) ($r['disetujui_by'] ?? 0)]) ? $nama[(int) $r['disetujui_by']] : (isset($nama[(int) ($r['reviewed_by'] ?? 0)]) ? $nama[(int) $r['reviewed_by']] : '');
            $tglVer = $sah($r['verifikasi_humas_at'] ?? '');
            $tglMitra = $sah($r['tervalidasi_mitra_at'] ?? '');
            $tglAktif = $sah($r['validasi_keuangan_at'] ?? '');   // PO Aktif
            $tglPpk = $sah($r['ppk_validasi_at'] ?? '');
            if ($tglPpk === '') { $tglPpk = $tglAktif; }          // PO lama: tanggal verifikasi akhir
            $hasil[] = [
                'id'          => $id,
                'nilai'       => (float) ($r['total_nilai_kontrak'] ?? 0),
                'terbayar'    => (float) ($r['total_bayar_kontrak'] ?? 0),
                'layanan'     => 'sertifikasi',
                'divisi'      => 'sertifikasi',
                'disiapkan'   => 'Tim Kerja Sertifikasi',
                'katim'       => $namaKatim,
                'status_po'   => (string) ($r['status'] ?? ''),
                'ronde'       => (int) ($r['ronde_revisi'] ?? 0),
                'dibuat_at'   => $sah($r['created_at'] ?? ''),
                'katim_baca_at' => $sah($r['reviewed_at'] ?? ''),
                'minta_dibaca_at' => $sah($r['minta_dibaca_at'] ?? ''),
                'revisi_dibaca_at' => $sah($r['revisi_dibaca_at'] ?? ''),
                'humas_baca_at' => $sah($r['humas_dibaca_at'] ?? ''),
                'humas_ver_at'  => $tglVer,
                'mitra_valid_at' => $tglMitra,
                'ppk_valid_at'  => $tglPpk,
                'kabalai_valid_at' => $sah($r['kabalai_validasi_at'] ?? ''),
                'aktif_at'      => $tglAktif,
                'fase'          => ((string) ($r['status'] ?? '') === 'draft') ? 'draft' : PoAlurLayananController::keadaan($r),   // keadaan alur bersama: katim | perlu_revisi | mitra | ppk | ppk_minta | kabalai | aktif
                'minta_dari'    => (string) ($r['minta_dari'] ?? ''),
                'catatan_mitra' => $tglMitra !== '' ? trim((string) ($r['catatan_tim_mitra'] ?? '')) : '',
                'catatan_humas' => trim((string) ($r['catatan_humas'] ?? '')),
                'map'         => ['proposal' => '', 'humas' => substr($tglVer, 0, 10), 'mitra' => substr($tglMitra, 0, 10), 'keuangan' => substr($tglPpk, 0, 10)],
                'riwayat'     => isset($riwayat[$id]) ? $riwayat[$id] : [],
                'nomor'       => (string) ($r['nomor_po'] ?? ''),
                'judul'       => (string) ($r['judul_kegiatan'] ?? ''),
                'jenis'       => trim((string) ($r['jenis'] ?? '')),
                'order'       => $order,
                'mitra'       => $mitra,
                'pembuat'     => isset($nama[(int) ($r['created_by'] ?? 0)]) ? $nama[(int) $r['created_by']] : '',
                'keadaan'     => $keadaan,
                'dikirim'     => $sah(isset($r['dikirim_at']) && $r['dikirim_at'] ? $r['dikirim_at'] : ($r['tanggal_dikirim'] ?? '')),
                'minta_at'    => $sah($r['minta_at'] ?? ''),
                'revisi_at'   => $sah($r['revisi_at'] ?? ''),
                'disetujui_at' => $sah($r['disetujui_at'] ?? ''),
                'catatan'     => isset($catatan[$id]) ? $catatan[$id] : '',
                'url_lihat'   => $base . '/petunjuk-operasional/sertifikasi/' . $id . '/lihat?embed=1',
                'url_edit'    => $base . '/petunjuk-operasional/sertifikasi/' . $id . '/edit',
                'al'          => ((int) $hanyaId > 0 && (string) ($r['status'] ?? '') !== 'draft') ? $this->stateAlur($r) : null,   // keadaan alur + tombol yang boleh + catatan per bagian (slide Review)
            ];
        }
        return $hasil;
    }

    /**
     * GET /petunjuk-operasional/sertifikasi/review
     * Review PO Sertifikasi. Ketua Tim Sertifikasi (dan Superadmin): setujui / minta revisi. Tim Kerja Sertifikasi: memantau status
     * dan memperbaiki PO yang diminta revisi.
     */
    public function review($f3) {
        $this->requireAuth();
        if (!($this->isSuperadmin() || $this->isRoleSertifikasi() || $this->pihakAlur())) {
            $f3->error(403, 'Halaman ini hanya untuk pihak yang terlibat di alur PO Sertifikasi.');
            return;
        }
        // Review PO Sertifikasi kini bagian dari Daftar PO (tab Perlu Tindakan / Revisi, slide Review). Halaman ini hanya dipakai sebagai panel slide (?embed=1&buka=ID).
        if ((string) $f3->get('GET.embed') !== '1') {
            $f3->reroute('/po-kegiatan?divisi=sertifikasi' . ($this->isKetuaSertifikasi() ? '&tab=tindakan' : ''));
            return;
        }
        $this->kendalaSkema();
        $buka = (int) $f3->get('GET.buka');
        $f3->set('review_json', $this->jsonHive($this->dataReview($buka)));
        $f3->set('boleh_review', $this->bolehReview() ? 'true' : 'false');
        $f3->set('boleh_edit', ($this->isSuperadmin() || $this->isTimSertifikasi()) ? 'true' : 'false');
        $f3->set('csrf_po', (string) ($f3->get('csrf_token') ?? ''));

        $this->render(
            'petunjuk_operasional/po_sertifikasi/review.html',
            'Review PO Sertifikasi',
            'review_po_sertifikasi'
        );
    }

    /** GET /petunjuk-operasional/sertifikasi/review/data -- daftar terbaru (JSON), dipakai halaman review setelah tiap tindakan. */
    public function reviewData($f3) {
        $this->requireAuth();
        if (!($this->isSuperadmin() || $this->isRoleSertifikasi() || $this->pihakAlur())) {
            return $this->json(['ok' => false, 'pesan' => 'Tidak punya akses.'], 403);
        }
        return $this->json(['ok' => true, 'daftar' => $this->dataReview((int) $f3->get('GET.id'))]);
    }


    /** Pihak alur PO selain Tim Kerja / Ketua Tim Sertifikasi: Tim Mitra, PPK BLU dan Kepala Balai (sama dengan alur PO OPTI / Pengujian / Kalibrasi). */
    protected function pihakAlur() {
        $r = $this->getUserRole();
        return $this->isTimMitra() || in_array($r, PoAlurLayananController::ROLE_PPK, true) || $r === 'kepala_balai';
    }

    /**
     * Keadaan alur satu PO untuk slide Review: keadaan (katim | perlu_revisi | mitra | ppk | ppk_minta | kabalai | aktif), tombol yang boleh dipakai pengguna ini,
     * stepper, serta daftar / hitungan / izin catatan per bagian. Mesin: PoAlurLayananController (sama dengan Pengujian / Kalibrasi).
     */
    protected function stateAlur(array $r) {
        $this->siapkanCatatan();
        try {
            $mesin = new PoAlurLayananController();
            $st = $mesin->statePublik($r, 'sertifikasi');
        } catch (\Throwable $e) {
            error_log('[PO Sertifikasi] gagal membangun keadaan alur: ' . $e->getMessage());
            return null;
        }
        $st['poid'] = (int) $r['id'];
        return $st;
    }

    /* ----------------------------------------------------------------
     * CATATAN REVISI PER BAGIAN (Ketua Tim -> Tim Kerja), sama dengan PO Pengujian / Kalibrasi.
     * Tabel po_revisi_catatan (tahap 'review'): draf (hanya Ketua Tim) -> terbuka (dikirim lewat Minta Revisi) -> selesai (ditandai Tim Kerja).
     * ---------------------------------------------------------------- */

    /** Pastikan tabel catatan ada (dibuat sekali oleh modul alur Pengujian / Kalibrasi). Tidak pernah menggagalkan proses utama. */
    protected function siapkanCatatan() {
        try { PoAlurLayananController::siapkanSkema($this->db); } catch (\Throwable $e) { error_log('[PO Sertifikasi] gagal menyiapkan tabel catatan: ' . $e->getMessage()); }
    }



    /** Catatan revisi Ketua Tim untuk putaran yang sedang berjalan (dipakai halaman Edit PO). null kalau PO tidak sedang diminta revisi. */
    protected function catatanRevisiEdit(array $po) {
        if (!$this->sedangRevisi($po)) { return null; }
        $this->siapkanCatatan();
        $md = (string) ($po['minta_dari'] ?? '');
        if ($md === 'ppk' || $md === 'kabalai') {
            // revisi permintaan PPK BLU (catatan per bagian tahap 'ppk') atau Kepala Balai (alasan tertulis)
            $daftarP = [];
            if ($md === 'ppk') {
                $rondeP = (int) ($po['ronde_ppk'] ?? 0);
                foreach (PoAlurLayananController::daftarCatatan($this->db, (int) $po['id'], false, 'ppk') as $c) { if ((int) $c['ronde'] === $rondeP) { $daftarP[] = $c; } }
            }
            return ['teks' => $daftarP ? '' : trim((string) ($po['ppk_alasan'] ?? '')), 'oleh' => $md === 'ppk' ? 'PPK BLU' : 'Kepala Balai', 'tahap' => $md, 'daftar' => $daftarP];
        }
        $ronde = (int) ($po['ronde_revisi'] ?? 0);
        $semua = PoAlurLayananController::daftarCatatan($this->db, (int) $po['id'], false, 'review');
        $daftar = [];
        foreach ($semua as $c) { if ((int) $c['ronde'] === $ronde) { $daftar[] = $c; } }
        $teks = '';
        if (!$daftar) {
            try {
                $r = $this->db->exec("SELECT pesan FROM po_chat WHERE po_id = ? AND sisi = 'katim' AND sistem = 0 ORDER BY id DESC LIMIT 1", [1 => (int) $po['id']]);
                if ($r) { $teks = (string) $r[0]['pesan']; }
            } catch (\Throwable $e) {}
        }
        return ['teks' => $teks, 'oleh' => 'Ketua Tim', 'tahap' => 'review', 'daftar' => $daftar];
    }

    /* ===== Master Tim / Jabatan Pelaksana PO: pegawai atau jabatan yang belum ada di master dicatat otomatis saat dipilih di form PO (logika bersama: PoMasterTim) ===== */
    public function masterPegawai($f3) {
        if (!$this->cekAksesSurat()) { return; }
        $r = \PoMasterTim::pegawai($this->db, 'sertifikasi', (string) $f3->get('GET.q'));
        return $this->json($r[1], $r[0]);
    }
    public function masterTimTambah($f3) {
        if (!$this->cekAksesSurat()) { return; }
        $r = \PoMasterTim::timTambah($this->db, 'sertifikasi', $f3->get('POST.id_user'), (int) $this->getUserId());
        return $this->json($r[1], $r[0]);
    }
    public function masterJabatanTambah($f3) {
        if (!$this->cekAksesSurat()) { return; }
        $r = \PoMasterTim::jabatanTambah($this->db, 'sertifikasi', (string) $f3->get('POST.nama'));
        return $this->json($r[1], $r[0]);
    }
}
