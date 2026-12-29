<?php
/**
 * PoPendampingan -- sumber data order PO PENDAMPINGAN TEKNIS.
 *
 * Data order diambil dari database sistem pelatihan (tb_arsip_pelatihan), bukan dari database aplikasi ini.
 * Dibaca lewat nama lengkap `database`.`tabel` memakai koneksi utama, sama seperti PO Kalibrasi membaca tb_arsip_kalibrasi.
 *
 * Kolom tabel order: id_arsip_pelatihan, no_order, tanggal_mulai, tanggal_selesai, keterangan_proses, uraian_proses, id_customer,
 * total_bayar, no_sertifikat, lokasi, tanggal_simpan, id_jenis_sertifikasi, jumlah_peserta, total_bayar_terbayar, sisa_bayar,
 * hp_kontakperson, kontak_person, tanggal_sertifikat. Nama mitra / alamat diambil dari sil2020.tb_customer lewat id_customer.
 * Tiap kolom dicari secara toleran (beberapa kemungkinan nama), dan kolom yang tidak ada dibiarkan kosong.
 * Nama kolom tabel dibaca otomatis (information_schema), jadi tidak ada yang di-hardcode selain pemetaan di petakan().
 *
 * Kompatibel PHP 7.2.
 */
class PoPendampingan
{
    /** Nilai kolom po_kegiatan.layanan untuk PO Pendampingan Teknis (sama dengan slug di Daftar PO). */
    const LAYANAN = 'pendampingan_teknis';
    const DB_PELATIHAN = 'sippisan_pelatihan2022';
    const TABEL_ORDER  = 'tb_arsip_pelatihan';
    /** Pelanggan (id_customer) selalu menyambung ke tb_customer di database sekretariat sil2020, bukan ke database pelatihan. */
    const DB_CUSTOMER  = 'sil2020';

    /** Panjang maksimum nilai teks yang dikirim ke modal (nilai lebih panjang dipotong). */
    const MAKS_TEKS = 400;

    protected static $cache = array();

    protected static function q($ident)
    {
        return '`' . str_replace('`', '', (string) $ident) . '`';
    }

    protected static function tabelPenuh()
    {
        return self::q(self::DB_PELATIHAN) . '.' . self::q(self::TABEL_ORDER);
    }

    /** Pesan kendala ('' = aman): tabel order harus ada dan bisa dibaca. */
    public static function kendala($db)
    {
        try {
            $r = $db->exec(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                array(1 => self::DB_PELATIHAN, 2 => self::TABEL_ORDER)
            );
            if (empty($r) || (int) $r[0]['c'] === 0) {
                return 'Tabel ' . self::TABEL_ORDER . ' tidak ditemukan di database ' . self::DB_PELATIHAN
                     . '. Pastikan database itu sudah ada di MySQL yang sama dan user MySQL aplikasi boleh membacanya.';
            }
        } catch (\Throwable $e) {
            error_log('[PO Pendampingan] ' . $e->getMessage());
            return 'Gagal memeriksa tabel order pendampingan. Pastikan user MySQL boleh membaca information_schema.';
        }
        return '';
    }

    /** Daftar kolom berurutan: [['n' => nama, 't' => tipe data, 'k' => PRI/UNI/MUL/''], ...]. */
    public static function kolom($db)
    {
        if (!isset(self::$cache['kolom'])) {
            $out = array();
            $rows = $db->exec(
                'SELECT COLUMN_NAME AS n, DATA_TYPE AS t, COLUMN_KEY AS k FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                array(1 => self::DB_PELATIHAN, 2 => self::TABEL_ORDER)
            );
            foreach ($rows as $r) {
                $out[] = array('n' => (string) $r['n'], 't' => strtolower((string) $r['t']), 'k' => (string) $r['k']);
            }
            self::$cache['kolom'] = $out;
        }
        return self::$cache['kolom'];
    }

    protected static function tipeBiner($t)
    {
        return in_array($t, array('blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'), true);
    }

    protected static function tipeTeks($t)
    {
        return in_array($t, array('char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext'), true);
    }

    /** Kolom kunci: kolom PRI pertama, kalau tidak ada kolom pertama tabel. '' bila tabel tanpa kolom. */
    public static function kunci($db)
    {
        $kol = self::kolom($db);
        foreach ($kol as $k) { if ($k['k'] === 'PRI') { return $k['n']; } }
        return $kol ? $kol[0]['n'] : '';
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

    /** Kolom yang diambil (tanpa kolom biner). */
    protected static function kolomPilih($db)
    {
        $out = array();
        foreach (self::kolom($db) as $k) { if (!self::tipeBiner($k['t'])) { $out[] = $k['n']; } }
        return $out;
    }

    protected static function ubah(array $r, $kunci)
    {
        $kol = array();
        foreach ($r as $n => $v) { $kol[$n] = self::pendekkan($v); }
        return array('id' => $kunci !== '' && isset($r[$kunci]) ? (string) $r[$kunci] : '', 'kolom' => $kol);
    }

    /** Nilai kolom pertama yang ada & terisi dari daftar kandidat ('' bila tidak ada). */
    protected static function ambil(array $r, array $kandidat)
    {
        foreach ($kandidat as $k) {
            if (isset($r[$k]) && trim((string) $r[$k]) !== '' && strpos(trim((string) $r[$k]), '0000-00-00') !== 0) { return trim((string) $r[$k]); }
        }
        return '';
    }

    protected static function tanggal($v)
    {
        $v = trim((string) $v);
        if ($v === '' || strpos($v, '0000') === 0) { return ''; }
        $t = strtotime($v);
        return $t ? date('Y-m-d', $t) : '';
    }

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

    /** Catatan non-fatal untuk modal (mis. tb_customer tidak bisa dibaca). */
    protected static $catatan = array();

    public static function catatan()
    {
        return self::$catatan;
    }

    /** Tabel pelanggan yang dicoba berurutan: sil2020.tb_customer dulu, lalu tb_customer di database aplikasi sebagai cadangan. */
    protected static function tabelCustomerKandidat()
    {
        return array(self::q(self::DB_CUSTOMER) . '.' . self::q('tb_customer'), self::q('tb_customer'));
    }

    /**
     * [id_customer => ['nama' => ..., 'alamat' => ...]] untuk id yang diberikan.
     * Dibaca langsung dari sil2020.tb_customer (tanpa cek information_schema, supaya tidak bergantung izin metadata);
     * kegagalan dicatat di catatan() dan ditampilkan di modal.
     */
    protected static function customerUntuk($db, array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) { return array(); }
        $out = array();
        foreach (self::tabelCustomerKandidat() as $n => $tbl) {
            try {
                $rows = $db->exec('SELECT id_customer AS id, pt_cv, nmcustomer, alamatcustomer FROM ' . $tbl . ' WHERE id_customer IN (' . implode(',', $ids) . ')');
            } catch (\Throwable $e) {
                if ($n === 0) { self::$catatan[] = 'Gagal membaca ' . str_replace('`', '', $tbl) . ': ' . $e->getMessage(); }   // cadangan (tb_customer aplikasi) gagal = diam saja
                error_log('[PO Pendampingan] ' . $tbl . ': ' . $e->getMessage());
                continue;
            }
            foreach ($rows as $r) {
                $r = array_change_key_case($r, CASE_LOWER);
                $idc = (int) $r['id'];
                if (isset($out[$idc])) { continue; }
                $out[$idc] = array(
                    'nama'   => self::namaLengkap(isset($r['pt_cv']) ? $r['pt_cv'] : '', isset($r['nmcustomer']) ? $r['nmcustomer'] : ''),
                    'alamat' => self::ambil($r, array('alamatcustomer')),
                    'kontak' => isset($r['nmcustomer']) ? trim((string) $r['nmcustomer']) : '',
                );
            }
            if (count($out) >= count($ids)) { break; }
        }
        return $out;
    }

    /**
     * Nama mitra utuh: pt_cv hanya berisi badan usaha (PT / CV, ...), nama perusahaannya ada di nmcustomer.
     * Pakai aturan yang sama dengan Customer::formatNamaPerusahaan (mis. "PT" + "Supreme Paper Solution" -> "PT Supreme Paper Solution").
     */
    protected static function namaLengkap($ptCv, $nama)
    {
        $ptCv = trim((string) $ptCv);
        $nama = trim((string) $nama);
        if (class_exists('Customer') && method_exists('Customer', 'formatNamaPerusahaan')) {
            try { $n = \Customer::formatNamaPerusahaan($ptCv, $nama); if (trim((string) $n) !== '') { return trim((string) $n); } } catch (\Throwable $e) { /* pakai cara sederhana di bawah */ }
        }
        if ($nama === '') { return $ptCv; }
        return $ptCv !== '' && stripos($nama, $ptCv) !== 0 ? $ptCv . ' ' . $nama : $nama;
    }

    /** id_customer yang namanya cocok dengan kata cari (untuk pencarian lewat nama mitra). */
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

    /** Satu baris tabel -> bentuk yang dipakai modal & form PO. */
    protected static function petakan(array $r, array $cust)
    {
        $r = array_change_key_case($r, CASE_LOWER);
        $idc = (int) self::ambil($r, array('id_customer'));
        $c = isset($cust[$idc]) ? $cust[$idc] : array('nama' => '', 'alamat' => '', 'kontak' => '');
        $total = self::angka(self::ambil($r, array('total_bayar')));
        $terbayar = self::angka(self::ambil($r, array('total_bayar_terbayar')));
        $sisa = self::ambil($r, array('sisa_bayar')) !== '' ? self::angka(self::ambil($r, array('sisa_bayar'))) : max(0, $total - $terbayar);
        return array(
            'id'           => self::ambil($r, array('id_arsip_pelatihan')),
            'nomor'        => self::ambil($r, array('no_order')),
            'mitra'        => $c['nama'],
            'alamat'       => $c['alamat'],
            'id_customer'  => $idc,
            'tgl_mulai'    => self::tanggal(self::ambil($r, array('tanggal_mulai', 'tanggal mulai', 'tgl_mulai'))),
            'tgl_selesai'  => self::tanggal(self::ambil($r, array('tanggal_selesai', 'tanggal selesai', 'tgl_selesai'))),
            'lokasi'       => self::ambil($r, array('lokasi')),
            'peserta'      => (int) self::ambil($r, array('jumlah_peserta')),
            'uraian'       => self::ambil($r, array('uraian_proses')),
            'keterangan'   => self::ambil($r, array('keterangan_proses')),
            'kontak'       => self::ambil($r, array('kontak_person')),
            'hp'           => self::ambil($r, array('hp_kontakperson')),
            'id_jenis'     => self::ambil($r, array('id_jenis_sertifikasi')),
            'no_sertifikat'  => self::ambil($r, array('no_sertifikat')),
            'tgl_sertifikat' => self::tanggal(self::ambil($r, array('tanggal_sertifikat'))),
            'tgl_simpan'   => self::tanggal(self::ambil($r, array('tanggal_simpan'))),
            'total_bayar'  => $total,
            'terbayar'     => $terbayar,
            'sisa'         => $sisa,
        );
    }

    /**
     * Daftar order (terbaru dulu = kunci terbesar). $q mencari di kolom teks tabel order dan nama mitra. $id != '' -> satu order saja.
     */
    public static function daftar($db, $q = '', $batas = 100, $id = '')
    {
        self::$catatan = array();
        $kunci = self::kunci($db);
        $pilih = self::kolomPilih($db);
        if (!$pilih) { throw new \RuntimeException('Tabel ' . self::TABEL_ORDER . ' tidak punya kolom yang bisa dibaca.'); }
        $sql = 'SELECT ' . implode(', ', array_map(array('PoPendampingan', 'q'), $pilih)) . ' FROM ' . self::tabelPenuh() . ' WHERE 1 = 1';
        $args = array();
        $i = 1;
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
                $kolNama = array_map('strtolower', array_map(function ($k) { return $k['n']; }, self::kolom($db)));
                if (in_array('id_customer', $kolNama, true) && $q !== '') {
                    $cid = self::idCustomerCocok($db, $q);
                    if ($cid) { $atau[] = self::q('id_customer') . ' IN (' . implode(',', array_map('intval', $cid)) . ')'; }
                }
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
        return $out;
    }

    /**
     * Daftar order tiap PO Pendampingan Teknis untuk kolom "No. & Tgl Order": [po_id => [['no' => nomor order, 'tgl' => dd/mm/YYYY], ...]].
     * Satu PO bisa memuat banyak order (tabel penghubung po_pendampingan_order); PO lama memakai po_kegiatan.order_id.
     * Tanggal order = tanggal disimpan order (cadangan: tanggal mulai). Gagal membaca = daftar kosong (tampilan lama tetap jalan).
     */
    public static function ordersPerPo($db, array $poIds)
    {
        $out = array();
        $ids = array();
        foreach ($poIds as $v) { $v = (int) $v; if ($v > 0) { $ids[$v] = $v; } }
        if (!$ids) { return $out; }
        $peta = array();
        try {
            foreach ($db->exec('SELECT po_id, order_id, order_nomor FROM `po_pendampingan_order` WHERE po_id IN (' . implode(',', $ids) . ') ORDER BY po_id ASC, urut ASC, id ASC') as $x) {
                $peta[(int) $x['po_id']][] = array((int) $x['order_id'], trim((string) $x['order_nomor']));
            }
        } catch (\Throwable $e) { /* tabel penghubung belum ada */ }
        try {
            foreach ($db->exec('SELECT id, order_id, order_nomor FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) {
                if (empty($peta[(int) $x['id']]) && (int) $x['order_id'] > 0) { $peta[(int) $x['id']][] = array((int) $x['order_id'], trim((string) $x['order_nomor'])); }
            }
        } catch (\Throwable $e) { /* abaikan */ }
        $cache = array();
        foreach ($peta as $pid => $lst) {
            foreach ($lst as $o) {
                $oid = $o[0];
                if (!array_key_exists($oid, $cache)) {
                    $cache[$oid] = array('no' => '', 'tgl' => '', 'mitra' => '', 't' => 0.0, 'b' => 0.0);
                    try {
                        $d = self::satu($db, $oid);
                        if ($d) {
                            $t = (string) (!empty($d['tgl_simpan']) ? $d['tgl_simpan'] : (isset($d['tgl_mulai']) ? $d['tgl_mulai'] : ''));
                            $cache[$oid] = array('no' => trim((string) ($d['nomor'] ?? '')), 'tgl' => ($t !== '' && strtotime($t)) ? date('d/m/Y', strtotime($t)) : '', 'mitra' => trim((string) ($d['mitra'] ?? '')), 't' => (float) ($d['total_bayar'] ?? 0), 'b' => (float) ($d['terbayar'] ?? 0));   // total_bayar & total_bayar_terbayar dari tabel order
                        }
                    } catch (\Throwable $e) { /* order tidak terbaca */ }
                }
                $no = $o[1] !== '' ? $o[1] : $cache[$oid]['no'];
                $out[$pid][] = array('no' => $no !== '' ? $no : '(belum ada No. Order)', 'tgl' => $cache[$oid]['tgl'], 'mitra' => $cache[$oid]['mitra'], 't' => $cache[$oid]['t'], 'b' => $cache[$oid]['b']);
            }
        }
        return $out;
    }

    /** Rincian biaya per order (total, terbayar, sisa, lunas) untuk panel "N order"; kosong bila order kurang dari 2 atau tidak ada angkanya. */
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

    /** Satu order, atau null. */
    public static function satu($db, $id)
    {
        $r = self::daftar($db, '', 1, $id);
        return $r ? $r[0] : null;
    }

    /** Beberapa baris mentah (hanya untuk ?debug=1). */
    protected static function contohMentah($db, $n)
    {
        $kunci = self::kunci($db);
        $pilih = self::kolomPilih($db);
        $sql = 'SELECT ' . implode(', ', array_map(array('PoPendampingan', 'q'), $pilih)) . ' FROM ' . self::tabelPenuh()
             . ($kunci !== '' ? ' ORDER BY ' . self::q($kunci) . ' DESC' : '') . ' LIMIT ' . max(1, (int) $n);
        $out = array();
        foreach ($db->exec($sql) as $r) { $o = array(); foreach ($r as $k => $v) { $o[$k] = self::pendekkan($v); } $out[] = $o; }
        return $out;
    }

    /** Pemeriksaan skema (Superadmin): kolom, jumlah baris, dan beberapa baris contoh. */
    public static function diagnosa($db)
    {
        $jml = $db->exec('SELECT COUNT(*) AS c FROM ' . self::tabelPenuh());
        return array(
            'database' => self::DB_PELATIHAN,
            'tabel'    => self::TABEL_ORDER,
            'kunci'    => self::kunci($db),
            'jumlah'   => empty($jml) ? 0 : (int) $jml[0]['c'],
            'kolom'    => self::kolom($db),
            'contoh'   => self::contohMentah($db, 3),
            'contoh_terpetakan' => self::daftar($db, '', 3),
        );
    }
}
