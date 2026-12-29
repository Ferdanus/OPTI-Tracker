<?php
/**
 * PoInspeksi -- sumber data order PO INSPEKSI.
 *
 * Strukturnya sama dengan PoUjiProfisiensi / PoPendampingan: data order TIDAK disalin ke aplikasi ini, tetapi dibaca langsung
 * dari tabel arsip inspeksi sistem lain, `sil2020`.`tb_inspeksi_arsip` (kunci id_inp), memakai koneksi utama aplikasi.
 * Pelanggan (id_customer) disambungkan ke sil2020.tb_customer, petugas (id_user_1 / id_user_2 / id_user) ke sil2020.tb_arsipuser.
 *
 * Kolom tb_inspeksi_arsip yang dipakai:
 *   id_inp, no_pemeriksaan_lengkap, tanggal_pemeriksaan, tanggal_lhp, tanggal_lhp_exp, tanggal_masa_berlaku, tanggal_updated, tanggal_dibaca,
 *   biaya_inspeksi_perproduk, volume_jenis_produk, biaya_kerjasama, biaya_petugas, biaya_transport, petugas_hari,
 *   id_customer, nama_pabrik, data_pabrik_sama, kategori_produk, id_inspeksi_metoda, id_user_1, id_user_2, id_user,
 *   id_penandatanganan_1, id_penandatanganan_2, status_selesai, struktural_biaya_kerjasama.
 * Nama kolom dibaca otomatis lewat information_schema (kolom()); kolom yang tidak ada = kosong, tidak error.
 *
 * Alur data:  tb_inspeksi_arsip  --daftar()-->  baris mentah  --petakan()-->  array field PO  --> modal "Pilih Order" dan form PO.
 *
 * Kompatibel PHP 7.2.
 */
class PoInspeksi
{
    /** Nilai kolom po_kegiatan.layanan untuk PO Inspeksi (slug yang sama dengan daftar layanan di Daftar PO: inspeksi). */
    const LAYANAN = 'inspeksi';

    const DB_ORDER    = 'sil2020';
    const TABEL_ORDER = 'tb_inspeksi_arsip';
    /** Pelanggan (id_customer) menyambung ke tb_customer di database sekretariat sil2020, sama seperti Pendampingan. */
    const DB_CUSTOMER = 'sil2020';

    /** Panjang maksimum nilai teks yang dikirim ke modal (nilai lebih panjang dipotong). */
    const MAKS_TEKS = 400;

    protected static $cache = array();
    protected static $catatan = array();

    /* ------------------------------------------------------------------
     * BAGIAN 1 -- Menyambung ke tabel
     * ------------------------------------------------------------------ */

    protected static function q($ident)
    {
        return '`' . str_replace('`', '', (string) $ident) . '`';
    }

    /** `database`.`tabel` siap dipakai di SQL. */
    protected static function tabelPenuh()
    {
        return self::q(self::DB_ORDER) . '.' . self::q(self::TABEL_ORDER);
    }

    /** Pesan kendala ('' = aman): tabel order harus ada dan bisa dibaca. Dipanggil controller sebelum menampilkan daftar order. */
    public static function kendala($db)
    {
        try {
            $r = $db->exec(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                array(1 => self::DB_ORDER, 2 => self::TABEL_ORDER)
            );
            if (empty($r) || (int) $r[0]['c'] === 0) {
                return 'Tabel ' . self::TABEL_ORDER . ' tidak ditemukan di database ' . self::DB_ORDER
                     . '. Pastikan database itu ada di MySQL yang sama dan user MySQL aplikasi boleh membacanya.';
            }
        } catch (\Throwable $e) {
            error_log('[PO Inspeksi] ' . $e->getMessage());
            return 'Gagal memeriksa tabel order inspeksi. Pastikan user MySQL boleh membaca information_schema.';
        }
        return '';
    }

    /** Daftar kolom tabel berurutan: [['n' => nama, 't' => tipe data, 'k' => PRI/UNI/MUL/''], ...]. */
    public static function kolom($db)
    {
        if (!isset(self::$cache['kolom'])) {
            $out = array();
            $rows = $db->exec(
                'SELECT COLUMN_NAME AS n, DATA_TYPE AS t, COLUMN_KEY AS k FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                array(1 => self::DB_ORDER, 2 => self::TABEL_ORDER)
            );
            foreach ($rows as $r) {
                $out[] = array('n' => (string) $r['n'], 't' => strtolower((string) $r['t']), 'k' => (string) $r['k']);
            }
            self::$cache['kolom'] = $out;
        }
        return self::$cache['kolom'];
    }

    /** Kolom kunci: kolom PRI pertama, kalau tidak ada kolom pertama tabel. Dipakai untuk mengurutkan dan mengambil satu order. */
    public static function kunci($db)
    {
        $kol = self::kolom($db);
        foreach ($kol as $k) { if ($k['k'] === 'PRI') { return $k['n']; } }
        return $kol ? $kol[0]['n'] : '';
    }

    /** Nama kolom kunci (huruf kecil) dari cache kolom; kosong bila belum dibaca. Dipakai petakan() yang tidak punya akses $db. */
    protected static function kunciCache()
    {
        if (!empty(self::$cache['kolom'])) {
            foreach (self::$cache['kolom'] as $k) { if ($k['k'] === 'PRI') { return array(strtolower($k['n'])); } }
        }
        return array();
    }

    protected static function tipeBiner($t)
    {
        return in_array($t, array('blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'), true);
    }

    protected static function tipeTeks($t)
    {
        return in_array($t, array('char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext'), true);
    }

    /** Kolom yang diambil (kolom biner / file dilewati supaya ringan). */
    protected static function kolomPilih($db)
    {
        $out = array();
        foreach (self::kolom($db) as $k) { if (!self::tipeBiner($k['t'])) { $out[] = $k['n']; } }
        return $out;
    }

    /* ------------------------------------------------------------------
     * BAGIAN 2 -- Alat bantu pembersih nilai
     * ------------------------------------------------------------------ */

    /** Nilai kolom pertama yang ada dan terisi dari daftar kandidat ('' bila tidak ada). */
    protected static function ambil(array $r, array $kandidat)
    {
        foreach ($kandidat as $k) {
            if (isset($r[$k]) && trim((string) $r[$k]) !== '' && strpos(trim((string) $r[$k]), '0000-00-00') !== 0) { return trim((string) $r[$k]); }
        }
        return '';
    }

    /** Tanggal apa pun -> 'Y-m-d' ('' bila kosong atau 0000-00-00). */
    protected static function tanggal($v)
    {
        $v = trim((string) $v);
        if ($v === '' || strpos($v, '0000') === 0) { return ''; }
        $t = strtotime($v);
        return $t ? date('Y-m-d', $t) : '';
    }

    /** Angka berformat Indonesia ('1.500.000,50') atau biasa -> float. */
    protected static function angka($v)
    {
        if ($v === null || $v === '') { return 0.0; }
        if (is_numeric($v)) { return (float) $v; }
        $s = preg_replace('/[^0-9,.\-]/', '', (string) $v);
        if ($s === '' || $s === '-') { return 0.0; }
        if (strpos($s, ',') !== false) { $s = str_replace('.', '', $s); $s = str_replace(',', '.', $s); }
        elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) { $s = str_replace('.', '', $s); }
        return (float) $s;
    }

    protected static function pendekkan($v)
    {
        if ($v === null) { return ''; }
        $s = trim((string) $v);
        if ($s === '' || strpos($s, '0000-00-00') === 0) { return ''; }
        if (function_exists('mb_strlen') && mb_strlen($s, 'UTF-8') > self::MAKS_TEKS) { return mb_substr($s, 0, self::MAKS_TEKS, 'UTF-8') . '...'; }
        if (!function_exists('mb_strlen') && strlen($s) > self::MAKS_TEKS) { return substr($s, 0, self::MAKS_TEKS) . '...'; }
        return $s;
    }

    /** Catatan non-fatal untuk modal (mis. tb_customer tidak bisa dibaca). */
    public static function catatan()
    {
        return self::$catatan;
    }

    /* ------------------------------------------------------------------
     * BAGIAN 3 -- Mitra (pelanggan)
     * Hanya dipakai kalau tabel order punya kolom id_customer. Kalau tidak, nama mitra bisa diambil dari kolom teks di petakan().
     * ------------------------------------------------------------------ */

    protected static function tabelCustomerKandidat()
    {
        return array(self::q(self::DB_CUSTOMER) . '.' . self::q('tb_customer'), self::q('tb_customer'));
    }

    /** [id_customer => ['nama' => ..., 'alamat' => ..., 'kontak' => ...]] untuk id yang diberikan. */
    protected static function customerUntuk($db, array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) { return array(); }
        $out = array();
        foreach (self::tabelCustomerKandidat() as $n => $tbl) {
            try {
                $rows = $db->exec('SELECT id_customer AS id, pt_cv, nmcustomer, alamatcustomer FROM ' . $tbl . ' WHERE id_customer IN (' . implode(',', $ids) . ')');
            } catch (\Throwable $e) {
                if ($n === 0) { self::$catatan[] = 'Gagal membaca ' . str_replace('`', '', $tbl) . ': ' . $e->getMessage(); }
                error_log('[PO Inspeksi] ' . $tbl . ': ' . $e->getMessage());
                continue;
            }
            foreach ($rows as $r) {
                $r = array_change_key_case($r, CASE_LOWER);
                $idc = (int) $r['id'];
                if (isset($out[$idc])) { continue; }
                $nama = trim((string) (isset($r['nmcustomer']) ? $r['nmcustomer'] : ''));
                $pt = trim((string) (isset($r['pt_cv']) ? $r['pt_cv'] : ''));
                $out[$idc] = array(
                    'nama'   => ($pt !== '' && stripos($nama, $pt) !== 0) ? trim($pt . ' ' . $nama) : $nama,
                    'alamat' => self::ambil($r, array('alamatcustomer')),
                    'kontak' => $nama,
                );
            }
            if (count($out) >= count($ids)) { break; }
        }
        return $out;
    }

    /** id_customer yang namanya cocok dengan kata cari (supaya order bisa dicari lewat nama mitra). */
    protected static function idCustomerCocok($db, $q)
    {
        $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
        $kand = self::tabelCustomerKandidat();
        try {
            $rows = $db->exec('SELECT id_customer AS id FROM ' . $kand[0] . ' WHERE pt_cv LIKE ? OR nmcustomer LIKE ? LIMIT 500', array(1 => $like, 2 => $like));
        } catch (\Throwable $e) {
            return array();
        }
        $out = array();
        foreach ($rows as $r) { $out[] = (int) $r['id']; }
        return $out;
    }

    /* ------------------------------------------------------------------
     * BAGIAN 4 -- PEMETAAN: kolom tabel  ->  field PO   (INI YANG KAMU ISI)
     * Kiri  : nama field yang dipakai form PO (jangan diubah kalau form-nya belum disesuaikan).
     * Kanan : daftar kandidat nama kolom di tabelmu. Tulis nama kolom yang benar; boleh lebih dari satu kandidat.
     * ------------------------------------------------------------------ */

    protected static function petakan(array $r, array $cust)
    {
        $r = array_change_key_case($r, CASE_LOWER);   // nama kolom selalu huruf kecil

        // Mitra: lewat id_customer -> sil2020.tb_customer (nama perusahaan, alamat, kontak).
        $idc = (int) self::ambil($r, array('id_customer'));
        $c = isset($cust[$idc]) ? $cust[$idc] : array('nama' => '', 'alamat' => '', 'kontak' => '');

        // Biaya: biaya_kerjasama = nilai kontrak. Bila kosong, dihitung dari biaya inspeksi per produk x jumlah jenis produk + biaya petugas + transport.
        $perProduk = self::angka(self::ambil($r, array('biaya_inspeksi_perproduk')));
        $volume    = self::angka(self::ambil($r, array('volume_jenis_produk')));
        $petugas   = self::angka(self::ambil($r, array('biaya_petugas')));
        $transport = self::angka(self::ambil($r, array('biaya_transport')));
        $inspeksi  = $perProduk * ($volume > 0 ? $volume : 1);
        $kerjasama = self::angka(self::ambil($r, array('biaya_kerjasama')));
        $strukt    = self::angka(self::ambil($r, array('struktural_biaya_kerjasama')));
        $total     = $kerjasama > 0 ? $kerjasama : ($strukt > 0 ? $strukt : ($inspeksi + $petugas + $transport));
        // Biaya & pembayaran APA ADANYA di database (tanpa hitungan tebakan): biaya_kerjasama (cadangan struktural_biaya_kerjasama) dan struktural_bayar_kerjasama.
        $biayaDb   = $kerjasama > 0 ? $kerjasama : $strukt;
        $bayarDb   = self::angka(self::ambil($r, array('struktural_bayar_kerjasama')));
        $bayarAda  = array_key_exists('struktural_bayar_kerjasama', $r) ? 1 : 0;

        $st = strtolower(self::ambil($r, array('status_selesai')));
        $selesai = ($st === '') ? null : in_array($st, array('1', 'y', 'ya', 'yes', 'true', 'selesai', 's'), true);

        $pabrik = self::ambil($r, array('nama_pabrik'));
        $kat    = self::ambil($r, array('kategori_produk'));

        return array(
            // --- identitas order ---
            'id'          => (int) self::ambil($r, array_merge(self::kunciCache(), array('id_inp', 'id'))),   // kolom kunci tabel (PRI), cadangan nama umum
            'nomor'       => self::ambil($r, array('no_pemeriksaan_lengkap')),
            // --- mitra ---
            'mitra'       => $c['nama'],
            'alamat'      => $c['alamat'],
            'id_customer' => $idc,
            'kontak'      => $c['kontak'],
            // --- tanggal ---
            'tgl_order'   => self::tanggal(self::ambil($r, array('tanggal_pemeriksaan'))),   // tanggal pemeriksaan (tabel tidak punya tanggal order lain)
            'tgl_mulai'   => self::tanggal(self::ambil($r, array('tanggal_pemeriksaan'))),
            'tgl_selesai' => self::tanggal(self::ambil($r, array('tanggal_lhp'))),
            'tgl_lhp_exp' => self::tanggal(self::ambil($r, array('tanggal_lhp_exp', 'tanggal_masa_berlaku'))),
            'tgl_bayar'   => '',
            'tgl_simpan'  => self::tanggal(self::ambil($r, array('tanggal_dibaca'))),
            'tgl_update'  => self::tanggal(self::ambil($r, array('tanggal_updated'))),
            // --- isi order inspeksi ---
            'pabrik'      => $pabrik,                      // nama pabrik / lokasi yang diinspeksi
            'pabrik_sama' => self::ambil($r, array('data_pabrik_sama')),
            'kategori'    => $kat,                         // kategori produk
            'pengujian'   => trim($kat . ($kat !== '' && $pabrik !== '' ? ' - ' : '') . $pabrik),   // ringkasan untuk daftar / modal
            'uraian'      => $pabrik,
            'keterangan'  => '',
            'jml_sampel'  => (int) $volume,                // jumlah jenis produk
            'petugas_hari'=> (int) self::angka(self::ambil($r, array('petugas_hari'))),
            'petugas_id'  => array_values(array_filter(array((int) self::ambil($r, array('id_user_1')), (int) self::ambil($r, array('id_user_2'))))),
            'selesai'     => $selesai,
            // --- biaya ---
            'biaya_inspeksi' => $inspeksi,
            'biaya_perproduk'=> $perProduk,
            'biaya_petugas'  => $petugas,
            'biaya_transport'=> $transport,
            'total_bayar' => $total,
            'terbayar'    => $bayarDb,
            'sisa'        => max(0.0, $total - $bayarDb),
            'biaya_db'    => $biayaDb,    // 0 = order belum punya biaya di database
            'bayar_db'    => $bayarDb,
            'bayar_ada'   => $bayarAda,   // 1 = kolom struktural_bayar_kerjasama ada di tabel order
        );
    }

    /* ------------------------------------------------------------------
     * BAGIAN 5 -- Membaca order (dipanggil controller)
     * ------------------------------------------------------------------ */

    /**
     * Daftar order, terbaru dulu (kunci terbesar). $q mencari di semua kolom teks tabel. $id != '' = ambil satu order saja.
     * Hasil: array berisi bentuk dari petakan().
     */
    public static function daftar($db, $q = '', $batas = 100, $id = '')
    {
        self::$catatan = array();
        $kunci = self::kunci($db);
        $pilih = self::kolomPilih($db);
        if (!$pilih) { throw new \RuntimeException('Tabel ' . self::TABEL_ORDER . ' tidak punya kolom yang bisa dibaca.'); }
        $sql = 'SELECT ' . implode(', ', array_map(array('PoInspeksi', 'q'), $pilih)) . ' FROM ' . self::tabelPenuh() . ' WHERE 1 = 1';
        $args = array();
        $i = 1;
        // showhide: order yang disembunyikan (hide) tidak ditampilkan
        $kolNamaSemua = array_map('strtolower', array_map(function ($k) { return $k['n']; }, self::kolom($db)));
        if (in_array('showhide', $kolNamaSemua, true)) {
            $sql .= " AND (showhide IS NULL OR LOWER(TRIM(showhide)) NOT IN ('hide', '0', 'n'))";
        }
        if ((string) $id !== '' && $kunci !== '') {
            $sql .= ' AND ' . self::q($kunci) . ' = ?';
            $args[$i++] = (string) $id;
        } else {
            $q = trim((string) $q);
            if ($q !== '') {
                $teks = array();
                foreach (self::kolom($db) as $k) { if (self::tipeTeks($k['t'])) { $teks[] = 'COALESCE(' . self::q($k['n']) . ", '')"; } }
                $atau = array();
                if ($teks) {
                    $teks = array_slice($teks, 0, 20);
                    $atau[] = 'CONCAT_WS(\' \', ' . implode(', ', $teks) . ') LIKE ?';
                    $args[$i++] = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
                }
                $cid = self::idCustomerCocok($db, $q);   // cari juga lewat nama mitra
                if ($cid) { $atau[] = self::q('id_customer') . ' IN (' . implode(',', array_map('intval', $cid)) . ')'; }
                if ($atau) { $sql .= ' AND (' . implode(' OR ', $atau) . ')'; }
            }
        }
        if ($kunci !== '') { $sql .= ' ORDER BY ' . self::q($kunci) . ' DESC'; }
        $sql .= ' LIMIT ' . max(1, (int) $batas);
        $rows = $db->exec($sql, $args);

        $idc = array();
        foreach ($rows as $r) { $r2 = array_change_key_case($r, CASE_LOWER); if (isset($r2['id_customer'])) { $idc[] = $r2['id_customer']; } }
        $cust = self::customerUntuk($db, $idc);
        $out = array();
        foreach ($rows as $r) { $out[] = self::petakan($r, $cust); }
        // nama petugas inspeksi (id_user_1 / id_user_2) dari sil2020.tb_arsipuser
        $idu = array();
        foreach ($out as $o) { foreach ($o['petugas_id'] as $u) { $idu[] = $u; } }
        $nm = self::namaUser($db, $idu);
        foreach ($out as $i => $o) {
            $out[$i]['petugas'] = array();
            foreach ($o['petugas_id'] as $u) { if (isset($nm[$u]) && $nm[$u] !== '') { $out[$i]['petugas'][] = $nm[$u]; } }
        }
        return $out;
    }

    /** [id_user => nama_user] dari sil2020.tb_arsipuser (kosong bila tabel tidak bisa dibaca; hanya melengkapi tampilan). */
    protected static function namaUser($db, array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) { return array(); }
        $out = array();
        foreach (array(self::q(self::DB_CUSTOMER) . '.' . self::q('tb_arsipuser'), self::q('tb_arsipuser')) as $tbl) {
            try {
                foreach ($db->exec('SELECT id_user AS id, nama_user AS nama FROM ' . $tbl . ' WHERE id_user IN (' . implode(',', $ids) . ')') as $r) {
                    $r = array_change_key_case($r, CASE_LOWER);
                    if (!isset($out[(int) $r['id']])) { $out[(int) $r['id']] = trim((string) $r['nama']); }
                }
            } catch (\Throwable $e) { error_log('[PO Inspeksi] ' . $tbl . ': ' . $e->getMessage()); continue; }
            if (count($out) >= count($ids)) { break; }
        }
        return $out;
    }

    /** Satu order, atau null. */
    public static function satu($db, $id)
    {
        $r = self::daftar($db, '', 1, $id);
        return $r ? $r[0] : null;
    }

    /**
     * Pemeriksaan skema (untuk Superadmin / debug): nama kolom asli, jumlah baris, dan beberapa baris contoh yang sudah dipetakan.
     * Pakai ini pertama kali untuk melihat nama kolom tabelmu, lalu isi petakan().
     */
    public static function diagnosa($db)
    {
        $jml = $db->exec('SELECT COUNT(*) AS c FROM ' . self::tabelPenuh());
        return array(
            'database' => self::DB_ORDER,
            'tabel'    => self::TABEL_ORDER,
            'kunci'    => self::kunci($db),
            'jumlah'   => empty($jml) ? 0 : (int) $jml[0]['c'],
            'kolom'    => self::kolom($db),
            'contoh_terpetakan' => self::daftar($db, '', 3),
        );
    }

    /** Pecah nomor order gabungan ("a, b, c") milik PO lama yang hanya menyimpan teks jadi daftar nomor. */
    public static function pecahTeksOrder($teks)
    {
        $p = preg_split('/\s*[,;]\s*/', trim((string) $teks), -1, PREG_SPLIT_NO_EMPTY);
        return $p ? array_values($p) : array();
    }

    /**
     * Pecah nama perusahaan gabungan ("A, PT B, PT C dan PT D") jadi daftar mitra. Hanya memecah di depan awalan badan usaha yang dikenal
     * (PT, CV, UD, dst.), jadi nama yang tidak dikenali tetap utuh (tidak salah potong).
     */
    public static function pecahTeksMitra($teks)
    {
        $t = trim((string) $teks);
        if ($t === '' || $t === '-') { return array(); }
        $p = preg_split('/\s*(?:,|\s+dan|\s+&)\s+(?=(?:PT|CV|UD|PD|Koperasi|Yayasan|Perum|Perusahaan|Balai|Universitas|Institut|Politeknik|Dinas|Badan)\b)/u', $t, -1, PREG_SPLIT_NO_EMPTY);
        return $p ? array_values(array_map('trim', $p)) : array($t);
    }

    /** Rincian biaya per order (total, terbayar, sisa, lunas) untuk popup "Rincian N order"; kosong bila order kurang dari 2 atau tidak ada angkanya. */
    public static function rincianBiaya(array $orderList)
    {
        $out = array();
        $ada = false;
        foreach ($orderList as $it) {
            $t = (float) (isset($it['t']) ? $it['t'] : 0); $b = (float) (isset($it['b']) ? $it['b'] : 0);
            if ($t > 0 || $b > 0) { $ada = true; }
            $sisa = max(0.0, $t - $b);
            $out[] = array('no' => (string) $it['no'], 'mitra' => (string) (isset($it['mitra']) ? $it['mitra'] : ''), 'total' => 'Rp ' . number_format($t, 0, ',', '.'), 'terbayar' => 'Rp ' . number_format($b, 0, ',', '.'),
                           'sisa' => 'Rp ' . number_format($sisa, 0, ',', '.'), 'ada_terbayar' => $b > 0 ? 1 : 0, 'lunas' => ($t > 0 && $b >= $t) ? 1 : 0, 'ada_sisa' => $sisa > 0 ? 1 : 0);
        }
        return ($ada && count($out) > 1) ? $out : array();
    }

    /** Daftar mitra unik sebuah PO Inspeksi: dari order-ordernya; kalau kurang dari 2 dan teks nama perusahaan memuat beberapa mitra, teks itu dipecah. */
    public static function daftarMitra(array $orderList, $teksMitra)
    {
        $m = array();
        foreach ($orderList as $o) { $n = trim((string) (isset($o['mitra']) ? $o['mitra'] : '')); if ($n !== '' && !in_array($n, $m, true)) { $m[] = $n; } }
        if (count($m) < 2) { $p = self::pecahTeksMitra($teksMitra); if (count($p) > 1) { $m = $p; } }
        return $m;
    }

    /**
     * Daftar order per PO Inspeksi: [po_id => [['no' =>, 'tgl' =>, 'mitra' =>], ...]] (urut seperti di PO).
     * Sumber: tabel penghubung po_inspeksi_order; PO lama tanpa baris penghubung memakai po_kegiatan.order_id / order_nomor.
     * Bila yang tersimpan hanya satu teks gabungan ("a, b, c"), dipecah jadi order terpisah supaya tampil sama seperti PO banyak order lainnya.
     */
    public static function ordersPerPo($db, array $poIds)
    {
        $out = array();
        $ids = array();
        foreach ($poIds as $v) { $v = (int) $v; if ($v > 0) { $ids[$v] = $v; } }
        if (!$ids) { return $out; }
        $peta = array();
        try {
            foreach ($db->exec('SELECT po_id, order_id, order_nomor FROM `po_inspeksi_order` WHERE po_id IN (' . implode(',', $ids) . ') ORDER BY po_id ASC, urut ASC, id ASC') as $x) {
                $peta[(int) $x['po_id']][] = array((int) $x['order_id'], trim((string) $x['order_nomor']));
            }
        } catch (\Throwable $e) { /* tabel penghubung belum ada */ }
        try {
            foreach ($db->exec('SELECT id, order_id, order_nomor FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) {
                if (empty($peta[(int) $x['id']]) && ((int) $x['order_id'] > 0 || trim((string) $x['order_nomor']) !== '')) { $peta[(int) $x['id']][] = array((int) $x['order_id'], trim((string) $x['order_nomor'])); }
            }
        } catch (\Throwable $e) { /* abaikan */ }
        $cache = array();
        foreach ($peta as $pid => $lst) {
            $daftar = array();
            foreach ($lst as $o) {
                $oid = $o[0];
                if (!array_key_exists($oid, $cache)) {
                    $cache[$oid] = array('no' => '', 'tgl' => '', 'mitra' => '', 't' => 0.0, 'b' => 0.0, 'bd' => 0.0, 'ba' => 0);
                    if ($oid > 0) {
                        try {
                            $d = self::satu($db, $oid);
                            if ($d) {
                                $t = (string) (!empty($d['tgl_order']) ? $d['tgl_order'] : (!empty($d['tgl_simpan']) ? $d['tgl_simpan'] : ''));
                                $cache[$oid] = array('no' => trim((string) (isset($d['nomor']) ? $d['nomor'] : '')), 'tgl' => ($t !== '' && strtotime($t)) ? date('d/m/Y', strtotime($t)) : '', 'mitra' => trim((string) (isset($d['mitra']) ? $d['mitra'] : '')), 't' => (float) (isset($d['total_bayar']) ? $d['total_bayar'] : 0), 'b' => (float) (isset($d['terbayar']) ? $d['terbayar'] : 0), 'bd' => (float) (isset($d['biaya_db']) ? $d['biaya_db'] : 0), 'ba' => (int) (isset($d['bayar_ada']) ? $d['bayar_ada'] : 0));
                            }
                        } catch (\Throwable $e) { /* order tidak terbaca */ }
                    }
                }
                $no = $o[1] !== '' ? $o[1] : $cache[$oid]['no'];
                $daftar[] = array('no' => $no !== '' ? $no : '(belum ada No. Order)', 'tgl' => $cache[$oid]['tgl'], 'mitra' => $cache[$oid]['mitra'], 't' => $cache[$oid]['t'], 'b' => $cache[$oid]['b'], 'bd' => $cache[$oid]['bd'], 'ba' => $cache[$oid]['ba']);
            }
            if (count($daftar) === 1 && strpos($daftar[0]['no'], ',') !== false) {
                $pec = self::pecahTeksOrder($daftar[0]['no']);
                if (count($pec) > 1) {
                    $tSatu = $daftar[0]['t']; $bSatu = $daftar[0]['b']; $bdSatu = $daftar[0]['bd']; $baSatu = $daftar[0]['ba'];   // nilai & terbayar hanya melekat di satu order asli: ditaruh di baris pertama (tidak dihitung ganda)
                    $daftar = array();
                    $ke = 0;
                    foreach ($pec as $nn) { $daftar[] = array('no' => $nn, 'tgl' => '', 'mitra' => '', 't' => ($ke === 0 ? $tSatu : 0.0), 'b' => ($ke === 0 ? $bSatu : 0.0), 'bd' => ($ke === 0 ? $bdSatu : 0.0), 'ba' => $baSatu); $ke++; }
                }
            }
            $out[$pid] = $daftar;
        }
        return $out;
    }
}
