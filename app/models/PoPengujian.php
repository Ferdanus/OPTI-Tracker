<?php

/**
 * PoPengujian -- helper penyimpanan PO PENGUJIAN ke tabel po_kegiatan (layanan = 'pengujian').
 *
 * Dipisah dari PoSchema supaya PO Sertifikasi / PO OPTI tidak tersentuh. Memakai ulang kolom po_kegiatan yang sudah
 * ada (judul_kegiatan, dasar, tujuan, ruang_lingkup, tim_pelaksana, rab, jadwal, jenis, nama_perusahaan, no_penawaran,
 * tanggal_po, nomor_po, status, created_by, ...) dan menambah kolom yang baru dibutuhkan Pengujian
 * (lokasi, jenis_layanan, estimasi_contoh, tanda_tangan) secara otomatis (self-healing, pola yang sama dengan PoSchema).
 *
 * Catatan desain:
 *   - NOMOR PO Pengujian: "<urut>/PO/BBSPJIS/SVPK/<ROMAWI>/<TAHUN>", OTOMATIS dari tabel po_nomor_urut (nomorBaru()) --
 *     satu deret per tahun bersama PO OPTI & PO Sertifikasi (urut = angka tertinggi tahun itu + 1), terbit sekali saat PO
 *     pertama kali disimpan dan tidak berubah saat diedit. Penyisipan nomor + PO dalam satu transaksi (gagal simpan ->
 *     nomor tidak terbuang). id_nomor_urut menunjuk baris po_nomor_urut-nya.
 *   - ORDER: PO Pengujian dibuat dari order yang dipilih di modal (data: tb_arsipsurat di sil2020, sama seperti modal
 *     order Sertifikasi). Id-nya disimpan di kolom BARU po_kegiatan.id_arsip_surat. po_kegiatan.order_id sengaja tetap NULL:
 *     query review PO OPTI memakai JOIN order_layanan ON id = order_id, jadi PO Pengujian otomatis tidak ikut masuk alur
 *     review OPTI dan tidak bisa "nyasar" ke order_layanan yang kebetulan punya id sama.
 *   - Isian rich text (Dasar, Tujuan, Ruang Lingkup, uraian tugas) disimpan sebagai HTML yang SUDAH dibersihkan (whitelist tag).
 *
 * Kompatibel PHP 7.2.
 */
class PoPengujian
{
    const LAYANAN = 'pengujian';

    /** Kolom tambahan khusus Pengujian: nama => definisi (dibuat otomatis bila belum ada). */
    protected static $kolomBaru = array(
        'lokasi'          => 'VARCHAR(255) NULL',
        'jenis_layanan'   => 'VARCHAR(150) NULL',
        'estimasi_contoh' => 'LONGTEXT NULL',
        'tanda_tangan'    => 'LONGTEXT NULL',
        // order yang dipilih di modal "Pilih Order Pengujian" = tb_arsipsurat.id_arsip (database sil2020)
        'id_arsip_surat'  => 'INT NULL',
        // PO untuk BANYAK order: snapshot daftar order + pengaturan tampilan daftar mitra di dokumen (JSON)
        'daftar_order'    => 'LONGTEXT NULL',
        // jadwal pengambilan contoh per perusahaan (PO banyak order; opsional): JSON {mode, hari[{tgl, regu[{orders, ppc, supir}]}]}
        'jadwal_sampling' => 'LONGTEXT NULL',
    );

    protected static $sudahJalan = false;
    protected static $siap = false;
    protected static $kendala = '';

    /* ------------------------------------------------------------------ */
    /* Skema                                                              */
    /* ------------------------------------------------------------------ */

    /** Pastikan skema siap. Aman dipanggil di setiap request (1-2 query ringan bila sudah siap). */
    public static function pastikan($db)
    {
        if (self::$sudahJalan) {
            return self::$siap;
        }
        self::$sudahJalan = true;

        if (!\PoSchema::pastikan($db)) {
            self::$kendala = \PoSchema::kendalaSertifikasi();
            if (self::$kendala === '') {
                self::$kendala = 'Skema po_kegiatan belum siap (kolom layanan belum ada).';
            }
            return false;
        }
        $kendalaPoSchema = \PoSchema::kendalaSertifikasi();
        if ($kendalaPoSchema !== '' && strpos($kendalaPoSchema, 'foreign key') === false) {
            // kolom bersama (judul_kegiatan, dasar, dst.) ada yang belum terbentuk
            self::$kendala = $kendalaPoSchema;
            return false;
        }

        try {
            $cols = array();
            foreach ($db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) {
                $cols[$c['Field']] = $c;
            }
            foreach (self::$kolomBaru as $nama => $def) {
                if (!isset($cols[$nama])) {
                    try { $db->exec('ALTER TABLE po_kegiatan ADD COLUMN `' . $nama . '` ' . $def); }
                    catch (\Throwable $e) { error_log('[PoPengujian] ' . $e->getMessage()); }
                }
            }
            // PO Pengujian belum terhubung ke order -> order_id harus boleh NULL
            if (isset($cols['order_id']) && $cols['order_id']['Null'] === 'NO') {
                try {
                    $db->exec('ALTER TABLE po_kegiatan MODIFY `order_id` ' . $cols['order_id']['Type'] . ' NULL');
                } catch (\Throwable $e) {
                    error_log('[PoPengujian] gagal membuat order_id boleh NULL: ' . $e->getMessage());
                }
            }

            // PO untuk banyak order: tiap order (id_arsip) hanya boleh ada di satu PO Pengujian
            try {
                $db->exec('CREATE TABLE IF NOT EXISTS po_pengujian_order (
                    id_arsip INT NOT NULL, id_po INT NOT NULL, urut INT NOT NULL DEFAULT 0,
                    PRIMARY KEY (id_arsip), KEY idx_po (id_po)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            } catch (\Throwable $e) {
                error_log('[PoPengujian] gagal membuat tabel po_pengujian_order: ' . $e->getMessage());
                self::$kendala = 'Tabel po_pengujian_order belum bisa dibuat otomatis (izin CREATE TABLE kurang).';
                return false;
            }

            // cek ulang hasilnya
            $ada = array();
            $orderNullable = false;
            foreach ($db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) {
                $ada[] = $c['Field'];
                if ($c['Field'] === 'order_id') {
                    $orderNullable = ($c['Null'] === 'YES');
                }
            }
            $kurang = array();
            foreach (array_keys(self::$kolomBaru) as $k) {
                if (!in_array($k, $ada, true)) {
                    $kurang[] = $k;
                }
            }
            if ($kurang) {
                $sql = array();
                foreach ($kurang as $k) { $sql[] = 'ADD COLUMN `' . $k . '` ' . self::$kolomBaru[$k]; }
                self::$kendala = 'Kolom po_kegiatan berikut belum berhasil dibuat otomatis: ' . implode(', ', $kurang)
                    . '. Cek hak ALTER TABLE user MySQL, atau jalankan manual: ALTER TABLE po_kegiatan ' . implode(', ', $sql) . ';';
                return false;
            }
            if (!$orderNullable) {
                self::$kendala = 'Kolom po_kegiatan.order_id belum boleh NULL (dibutuhkan PO Pengujian). Jalankan manual: '
                    . 'ALTER TABLE po_kegiatan MODIFY order_id ' . (isset($cols['order_id']) ? $cols['order_id']['Type'] : 'INT') . ' NULL;';
                return false;
            }
            self::$siap = true;
        } catch (\Throwable $e) {
            error_log('[PoPengujian] gagal memastikan skema: ' . $e->getMessage());
            self::$kendala = 'Gagal memeriksa skema po_kegiatan: ' . $e->getMessage();
            return false;
        }
        return true;
    }

    /** Pesan kendala skema ('' = aman). Panggil setelah pastikan(). */
    public static function kendala()
    {
        return self::$siap ? '' : self::$kendala;
    }

    /* ------------------------------------------------------------------ */
    /* Pembersih & util                                                   */
    /* ------------------------------------------------------------------ */

    protected static $tagBoleh = array(
        'b', 'strong', 'i', 'em', 'u', 'ol', 'ul', 'li', 'p', 'div', 'span', 'sub', 'sup',
        'table', 'thead', 'tbody', 'tr', 'td', 'th', 'colgroup', 'col',
    );

    /** Properti CSS yang boleh bertahan (editor memakainya untuk tabel, rata teks, warna sel). */
    protected static $cssBoleh = array(
        'text-align', 'font-weight', 'font-style', 'text-decoration', 'width', 'height', 'vertical-align', 'background-color', 'color',
        'border', 'border-top', 'border-bottom', 'border-left', 'border-right', 'border-collapse', 'border-style', 'border-color',
        'border-width', 'padding', 'margin-left', 'table-layout',
        // dipakai editor model OPTI (PoRte): ukuran huruf, jorok baris pertama, dan tipe penomoran (A., i., I., dst.)
        'font-size', 'text-indent', 'list-style-type',
    );

    /**
     * Rich text -> HTML aman (whitelist). Tag: b/strong/i/em/u/ol/ul/li/p/div/span/sub/sup/br dan tabel (table, thead, tbody,
     * tr, td, th, colgroup, col). Atribut: type (ol/ul: 1,a,A,i,I), colspan/rowspan/width (tabel) dan style terbatas
     * ($cssBoleh, tanpa url()/expression). Cermin dari filter di form (JS).
     */
    public static function bersihHtml($html)
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div id="__r">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $dom->getElementById('__r');
        if (!$root) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }
        return self::bersihNode($root);
    }

    protected static function bersihStyle($style)
    {
        $out = array();
        foreach (explode(';', (string) $style) as $d) {
            $p = explode(':', $d, 2);
            if (count($p) !== 2) { continue; }
            $prop = strtolower(trim($p[0]));
            $val = trim(str_replace(array('!important', '!IMPORTANT'), '', $p[1]));
            if ($val === '' || !in_array($prop, self::$cssBoleh, true)) { continue; }
            if (preg_match('/url\s*\(|expression|javascript|[<>"\\\\]/i', $val)) { continue; }
            $out[] = $prop . ':' . $val;
        }
        return implode(';', $out);
    }

    protected static function bersihNode(\DOMNode $n)
    {
        $out = '';
        foreach ($n->childNodes as $c) {
            if ($c->nodeType === XML_TEXT_NODE) {
                $out .= htmlspecialchars($c->nodeValue, ENT_QUOTES, 'UTF-8');
                continue;
            }
            if ($c->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            $t = strtolower($c->nodeName);
            if ($t === 'br') {
                $out .= '<br>';
                continue;
            }
            if (in_array($t, array('script', 'style'), true)) {
                continue; // isi script/style dibuang sama sekali
            }
            $inner = self::bersihNode($c);
            if (!in_array($t, self::$tagBoleh, true)) {
                $out .= $inner;
                continue;
            }
            $at = '';
            if ($t === 'ol' || $t === 'ul') {
                $ty = $c->getAttribute('type');
                if ($ty !== '' && preg_match('/^[1aAiI]$/', $ty)) {
                    $at .= ' type="' . $ty . '"';
                }
            }
            if ($t === 'td' || $t === 'th') {
                foreach (array('colspan', 'rowspan') as $a) {
                    $v = $c->getAttribute($a);
                    if ($v !== '' && ctype_digit($v) && (int) $v >= 1 && (int) $v <= 50) { $at .= ' ' . $a . '="' . (int) $v . '"'; }
                }
            }
            if (in_array($t, array('td', 'th', 'col', 'table'), true)) {
                $w = $c->getAttribute('width');
                if ($w !== '' && preg_match('/^\d{1,4}%?$/', $w)) { $at .= ' width="' . $w . '"'; }
            }
            $st = self::bersihStyle($c->getAttribute('style'));
            if ($st !== '') {
                $at .= ' style="' . htmlspecialchars($st, ENT_QUOTES, 'UTF-8') . '"';
            }
            $out .= '<' . $t . $at . '>' . $inner . '</' . $t . '>';
        }
        return $out;
    }

    /** Teks polos dari HTML (untuk cek "kosong"). */
    public static function teksPolos($html)
    {
        $t = preg_replace('/<[^>]*>/', ' ', (string) $html);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = str_replace("\xC2\xA0", ' ', $t);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    protected static function teks($v, $maks = 0)
    {
        if (is_array($v) || $v === null) {
            return null;
        }
        $t = trim((string) $v);
        if ($t === '') {
            return null;
        }
        if ($maks > 0) {
            $t = function_exists('mb_substr') ? mb_substr($t, 0, $maks) : substr($t, 0, $maks);
        }
        return $t;
    }

    protected static function larik($v)
    {
        return is_array($v) ? $v : array();
    }

    protected static function json($v)
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    protected static function tanggalValid($v)
    {
        $t = trim((string) $v);
        $dt = \DateTime::createFromFormat('Y-m-d', $t);
        return ($dt && $dt->format('Y-m-d') === $t) ? $t : null;
    }

    /* ------------------------------------------------------------------ */
    /* Nomor PO                                                           */
    /* ------------------------------------------------------------------ */

    /** Nomor urut tertinggi tahun $tahun yang terbaca dari nomor_po semua PO (termasuk nomor lama yang diisi manual). */
    protected static function urutanLegacy($db, $tahun)
    {
        $max = 0;
        try {
            $rows = $db->exec("SELECT nomor_po FROM po_kegiatan WHERE nomor_po LIKE ?", array(1 => '%/' . (int) $tahun));
            foreach ($rows as $r) {
                if (preg_match('/^\s*(\d+)\s*\//', (string) $r['nomor_po'], $m)) {
                    $max = max($max, (int) $m[1]);
                }
            }
        } catch (\Throwable $e) {
        }
        return $max;
    }

    /**
     * Terbitkan Nomor PO Pengujian: "N/PO/BBSPJIS/SVPK/ROMAWI/TAHUN". Satu deret per TAHUN bersama PO OPTI dan PO
     * Sertifikasi (N = MAX(nomor_urut) tahun itu dari po_nomor_urut DAN dari nomor_po lama + 1; kembali ke 1 saat ganti
     * tahun), bulan & tahun dari Tanggal Surat PO. Pengambilan nomor dikunci per tahun (GET_LOCK, kunci yang sama dengan
     * PO OPTI/Sertifikasi); UNIQUE KEY po_nomor_urut tetap jadi pengaman terakhir (bentrok -> coba angka berikutnya, maks. 5x).
     * Panggil \PoSchema::pastikanTabelNomor() SEBELUM membuka transaksi (DDL meng-commit transaksi yang berjalan).
     *
     * @return array{id:int, detail_nomor:string, nomor_urut:int}
     */
    public static function nomorBaru($db, $tanggalPo)
    {
        $ts    = strtotime((string) $tanggalPo) ?: time();
        $bulan = (int) date('n', $ts);
        $tahun = (int) date('Y', $ts);

        $namaKunci  = 'po_nomor_urut_' . $tahun;
        $kunciDapat = false;
        try {
            $r = $db->exec('SELECT GET_LOCK(?, 5) AS k', array(1 => $namaKunci));
            $kunciDapat = !empty($r) && (int) (isset($r[0]['k']) ? $r[0]['k'] : 0) === 1;
        } catch (\Throwable $e) {
        }

        try {
            for ($percobaan = 0; $percobaan < 5; $percobaan++) {
                $row = $db->exec('SELECT COALESCE(MAX(nomor_urut), 0) AS maxu FROM po_nomor_urut WHERE tahun = ?', array(1 => $tahun));
                $maxTercatat = (int) (isset($row[0]['maxu']) ? $row[0]['maxu'] : 0);
                $urutBaru    = max($maxTercatat, self::urutanLegacy($db, $tahun)) + 1 + $percobaan;
                $detailNomor = $urutBaru . '/PO/BBSPJIS/SVPK/' . \PoSchema::angkaRomawi($bulan) . '/' . $tahun;
                try {
                    $db->exec(
                        'INSERT INTO po_nomor_urut (nomor_urut, bulan, tahun, detail_nomor, updated_at) VALUES (?, ?, ?, ?, NOW())',
                        array(1 => $urutBaru, 2 => $bulan, 3 => $tahun, 4 => $detailNomor)
                    );
                    $idRow = $db->exec('SELECT LAST_INSERT_ID() AS id');
                    return array('id' => (int) (isset($idRow[0]['id']) ? $idRow[0]['id'] : 0), 'detail_nomor' => $detailNomor, 'nomor_urut' => $urutBaru);
                } catch (\Throwable $e) {
                    continue; // bentrok UNIQUE -> coba nomor berikutnya
                }
            }
        } finally {
            if ($kunciDapat) {
                try { $db->exec('SELECT RELEASE_LOCK(?)', array(1 => $namaKunci)); } catch (\Throwable $e) {}
            }
        }
        throw new \Exception('Gagal membuat Nomor PO baru, silakan coba simpan ulang.');
    }

    /* ------------------------------------------------------------------ */
    /* Order (arsip surat permintaan)                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Jenis pengujian untuk pilihan di modal "Pilih order". Pengelompokan mengikuti tb_arsipsurat.layanan_Kd_contoh.
     * 'kode' = nilai layanan_Kd_contoh yang masuk jenis itu (boleh lebih dari satu). Mau menambah / memisah jenis
     * (mis. limbah cair dipisah dari Air): tambah satu baris di sini, tidak ada yang lain yang perlu diubah.
     * Order yang layanan_Kd_contoh-nya 0 / tidak ada di daftar ini tidak ditampilkan.
     */
    public static $JENIS = array(
        'air'          => array('nama' => 'Air',                  'ket' => 'Termasuk limbah cair',   'kode' => array(1)),
        'kertas'       => array('nama' => 'Kertas, karton, pulp', 'ket' => '',                       'kode' => array(2)),
        'udara'        => array('nama' => 'Udara',                'ket' => 'Emisi dan ambien',       'kode' => array(4)),
        'limbah_padat' => array('nama' => 'Limbah padat',         'ket' => '',                       'kode' => array(6)),
        'amdk'         => array('nama' => 'AMDK',                 'ket' => 'Air minum dalam kemasan', 'kode' => array(7)),
        'bkb'          => array('nama' => 'BKB',                  'ket' => '',                       'kode' => array(13)),
    );

    /** Semua kode layanan_Kd_contoh yang dikenal (gabungan semua jenis). */
    public static function semuaKodeJenis()
    {
        $out = array();
        foreach (self::$JENIS as $j) { foreach ($j['kode'] as $k) { $out[] = (int) $k; } }
        return $out;
    }

    /** layanan_Kd_contoh -> kunci jenis ('air', 'kertas', ...); '' kalau tidak dikenal. */
    public static function jenisDariKode($kode)
    {
        foreach (self::$JENIS as $key => $j) {
            if (in_array((int) $kode, $j['kode'], true)) { return $key; }
        }
        return '';
    }

    /**
     * Syarat surat yang dianggap ORDER PENGUJIAN:
     *   - surat tercatat di tb_penerimaan_contoh (kolom id_arsip) -- tidak lagi memakai id_layanan, dan
     *   - layanan_Kd_contoh termasuk salah satu jenis di $JENIS (yang tidak dikenal / 0 dilewati dulu).
     * IN (subquery) dipilih supaya MySQL membangun daftar id_arsip sekali, bukan memindai penerimaan contoh untuk tiap surat.
     */
    protected static function syaratOrder()
    {
        $kode = self::semuaKodeJenis();
        return " AND a.id_arsip IN (SELECT pc.id_arsip FROM tb_penerimaan_contoh pc)"
             . " AND a.layanan_Kd_contoh IN (" . implode(',', array_map('intval', $kode)) . ")";
    }

    /**
     * Daftar order untuk modal pilih order. Sumber: tb_arsipsurat (+ tb_customer) di sil2020 -- OptiDatabase otomatis
     * mengarahkannya ke sil2020. $id > 0 -> satu order saja. $kecualiSudahPo=true -> sembunyikan order yang sudah
     * punya PO Pengujian. $q = kata kunci (nomor surat / perihal / nama mitra). Maksimal $batas baris, terbaru dulu (urut id_arsip: surat penerimaan contoh sering tanpa tanggal surat, jadi tanggal tidak dipakai mengurutkan).
     * $hanyaPengujian=false -> tanpa syaratOrder() (dipakai membaca order asal PO yang sudah tersimpan, untuk banner).
     */
    public static function queryOrder($db, $id = 0, $q = '', $kecualiSudahPo = true, $batas = 100, $hanyaPengujian = true, $ids = null, $kecualiPo = 0, $jenis = '')
    {
        // $jenis = kunci jenis ('air', 'kertas', ...): hanya order jenis itu. Kunci tidak dikenal -> kosong.
        $jenis = trim((string) $jenis);
        if ($jenis !== '' && !isset(self::$JENIS[$jenis])) { return array(); }
        $sql = "SELECT a.id_arsip, a.nomor_surat, a.perihal, a.tanggal_surat, a.tanggal_terima, a.id_customer, a.layanan_Kd_contoh,
                       c.nmcustomer, c.pt_cv, c.alamatcustomer
                FROM tb_arsipsurat a
                LEFT JOIN tb_customer c ON c.id_customer = a.id_customer
                WHERE 1 = 1";
        if ($hanyaPengujian) {
            $sql .= self::syaratOrder();
        }
        if ($jenis !== '') {
            $sql .= " AND a.layanan_Kd_contoh IN (" . implode(',', array_map('intval', self::$JENIS[$jenis]['kode'])) . ")";
        }
        $args = array();
        $i = 1;
        if ($id > 0) {
            $sql .= " AND a.id_arsip = ?";
            $args[$i++] = (int) $id;
        }
        if (is_array($ids)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) { return array(); }
            $sql .= " AND a.id_arsip IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
            foreach ($ids as $x) { $args[$i++] = $x; }
        }
        if ($kecualiSudahPo) {
            // $kecualiPo = PO yang sedang diedit: order miliknya sendiri tetap boleh muncul / dipilih
            $sql .= " AND NOT EXISTS (SELECT 1 FROM po_kegiatan pk WHERE pk.id_arsip_surat = a.id_arsip AND pk.layanan = ? AND pk.id <> ?)"
                  . " AND NOT EXISTS (SELECT 1 FROM po_pengujian_order x WHERE x.id_arsip = a.id_arsip AND x.id_po <> ?)";
            $args[$i++] = self::LAYANAN;
            $args[$i++] = (int) $kecualiPo;
            $args[$i++] = (int) $kecualiPo;
        }
        $q = trim((string) $q);
        if ($q !== '') {
            $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
            // cari di nomor surat, perihal, nama mitra, serta No. order dan keterangan contoh (tb_penerimaan_contoh)
            // tiap kolom dicari di tabelnya sendiri lalu digabung (UNION) menjadi himpunan id_arsip: tidak ada OR lintas join yang berat
            $sql .= " AND a.id_arsip IN ("
                  . "SELECT pq.id_arsip FROM tb_penerimaan_contoh pq WHERE pq.No_order LIKE ? OR pq.Ket_contoh LIKE ?"
                  . " UNION SELECT s1.id_arsip FROM tb_arsipsurat s1 WHERE s1.nomor_surat LIKE ? OR s1.perihal LIKE ?"
                  . " UNION SELECT s2.id_arsip FROM tb_arsipsurat s2 WHERE s2.id_customer IN (SELECT cc.id_customer FROM tb_customer cc WHERE cc.nmcustomer LIKE ? OR cc.pt_cv LIKE ?))";
            for ($n = 0; $n < 6; $n++) { $args[$i++] = $like; }
        }
        $sql .= " ORDER BY a.id_arsip DESC LIMIT " . max(1, (int) $batas);
        $rows = $db->exec($sql, $args);
        self::lengkapiPc($db, $rows);   // No. order / keterangan / tanggal order: satu query untuk semua baris (bukan 3 subquery per baris)
        self::lengkapiBiaya($db, $rows);   // biaya kerja sama order (untuk dicocokkan dengan Nilai Kontrak di Excel RAB)

        // Order yang TIDAK memenuhi syarat daftar (surat tidak ada di tb_arsipsurat / jenis belum diisi) tidak ditampilkan
        // di daftar biasa, tetapi ikut muncul kalau dicari (>= 2 huruf) atau kalau dibaca lewat daftar id.
        if ($id <= 0 && ((is_array($ids)) || (function_exists('mb_strlen') ? mb_strlen($q) : strlen($q)) >= 2)) {
            try {
                $extra = self::queryTanpaSurat($db, $q, $ids, $jenis, $kecualiSudahPo, $kecualiPo, $batas);
                if ($extra) {
                    $ada = array();
                    foreach ($rows as $r) { $ada[(int) $r['id_arsip']] = true; }
                    foreach ($extra as $r) { if (!isset($ada[(int) $r['id_arsip']])) { $rows[] = $r; } }
                    usort($rows, function ($x, $y) { return (int) $y['id_arsip'] - (int) $x['id_arsip']; });
                    $rows = array_slice($rows, 0, max(1, (int) $batas));
                }
            } catch (\Throwable $e) {
                error_log('[PoPengujian] gagal membaca order tanpa surat: ' . $e->getMessage());
            }
        }
        self::lengkapiDaerah($db, $rows);   // daerah (kabupaten/kota) perusahaan, untuk teks Dasar bawaan PO banyak order
        return $rows;
    }

    /**
     * Isi no_order_pc, ket_contoh_pc, tgl_order_pc tiap baris dari baris tb_penerimaan_contoh TERBARU (id_pc terbesar) per id_arsip.
     * Satu query untuk semua baris -- sebelumnya 3 subquery per baris yang masing-masing memindai tabel (lambat di ribuan baris).
     */
    protected static function lengkapiPc($db, array &$rows)
    {
        $ids = array();
        foreach ($rows as $r) { if (!array_key_exists('no_order_pc', $r)) { $ids[(int) $r['id_arsip']] = true; } }
        $ids = array_keys($ids);
        $peta = array();
        if ($ids) {
            $args = array(); $i = 1;
            foreach ($ids as $x) { $args[$i++] = $x; }
            $res = $db->exec("SELECT id_pc, id_arsip, No_order, Ket_contoh, Tanggal_order FROM tb_penerimaan_contoh WHERE id_arsip IN ("
                . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id_pc DESC", $args);
            foreach ($res as $p) { $k = (int) $p['id_arsip']; if (!isset($peta[$k])) { $peta[$k] = $p; } }
        }
        foreach ($rows as $n => $r) {
            if (array_key_exists('no_order_pc', $r)) { continue; }
            $p = isset($peta[(int) $r['id_arsip']]) ? $peta[(int) $r['id_arsip']] : null;
            $rows[$n]['no_order_pc']   = $p ? $p['No_order'] : '';
            $rows[$n]['ket_contoh_pc'] = $p ? $p['Ket_contoh'] : '';
            $rows[$n]['tgl_order_pc']  = $p ? $p['Tanggal_order'] : '';
        }
    }

    /**
     * Isi biaya_kerjasama tiap baris dari tb_arsipsurat.struktural_biaya_kerjasama (total biaya kerja sama order).
     * Satu query untuk semua baris. Kolom tidak ada / query gagal -> biaya_kerjasama dibiarkan null (form hanya tidak membandingkan).
     */
    protected static $biayaTersedia = null;
    protected static function lengkapiBiaya($db, array &$rows)
    {
        if (!$rows || self::$biayaTersedia === false) { return; }
        $ids = array();
        foreach ($rows as $r) { if (!array_key_exists('biaya_kerjasama', $r)) { $ids[(int) $r['id_arsip']] = true; } }
        $ids = array_keys($ids);
        if (!$ids) { return; }
        $peta = array();
        try {
            $args = array(); $i = 1;
            foreach ($ids as $x) { $args[$i++] = $x; }
            $res = $db->exec("SELECT id_arsip, struktural_biaya_kerjasama AS biaya FROM tb_arsipsurat WHERE id_arsip IN ("
                . implode(',', array_fill(0, count($ids), '?')) . ")", $args);
            foreach ($res as $b) { $peta[(int) $b['id_arsip']] = $b['biaya']; }
            self::$biayaTersedia = true;
        } catch (\Throwable $e) {
            self::$biayaTersedia = false;
            error_log('[PoPengujian] kolom struktural_biaya_kerjasama tidak terbaca: ' . $e->getMessage());
            return;
        }
        foreach ($rows as $n => $r) {
            if (array_key_exists('biaya_kerjasama', $r)) { continue; }
            $k = (int) $r['id_arsip'];
            $rows[$n]['biaya_kerjasama'] = isset($peta[$k]) ? $peta[$k] : null;
        }
    }

    /**
     * Daftar order tiap PO Pengujian dengan 2 order atau lebih, untuk panel "N order" di halaman verifikasi:
     * [po_id => [['no' => No_order, 'tgl' => dd/mm/YYYY, 't' => biaya, 'b' => terbayar], ...]].
     * PO dengan satu order tidak dimasukkan (tampilan lama tetap). Gagal membaca = daftar kosong.
     */
    public static function ordersPerPo($db, array $poIds)
    {
        $out = array();
        $ids = array();
        foreach ($poIds as $v) { $v = (int) $v; if ($v > 0) { $ids[$v] = $v; } }
        if (!$ids) { return $out; }
        try {
            $perPo = array(); $snap = array(); $semua = array();
            foreach ($db->exec('SELECT id, id_arsip_surat, daftar_order FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) {
                $pid = (int) $x['id']; $lst = array();
                $d = json_decode((string) (isset($x['daftar_order']) ? $x['daftar_order'] : ''), true);
                if (is_array($d) && !empty($d['items']) && is_array($d['items'])) {
                    foreach ($d['items'] as $it) {
                        if (is_array($it) && (int) (isset($it['id']) ? $it['id'] : 0) > 0) { $lst[(int) $it['id']] = true; $snap[$pid][(int) $it['id']] = trim((string) (isset($it['nomor_surat']) ? $it['nomor_surat'] : '')); }
                    }
                }
                if (count($lst) < 2) { continue; }
                $perPo[$pid] = array_keys($lst);
                foreach ($lst as $k => $v) { $semua[$k] = true; }
            }
            if (!$perPo) { return $out; }
            $in = implode(',', array_map('intval', array_keys($semua)));
            $pc = array();
            foreach ($db->exec('SELECT id_arsip, No_order, Tanggal_order FROM tb_penerimaan_contoh WHERE id_arsip IN (' . $in . ') ORDER BY id_pc ASC') as $r) {
                $k = (int) $r['id_arsip'];
                if (!isset($pc[$k])) { $pc[$k] = array('no' => '', 'tgl' => ''); }
                if (trim((string) $r['No_order']) !== '') { $pc[$k]['no'] = trim((string) $r['No_order']); }
                $tg = trim((string) $r['Tanggal_order']);
                if ($tg !== '' && strpos($tg, '0000') !== 0) { $pc[$k]['tgl'] = $tg; }
            }
            $biaya = array(); $bayar = array();
            foreach ($db->exec('SELECT id_arsip, struktural_biaya_kerjasama AS biaya FROM tb_arsipsurat WHERE id_arsip IN (' . $in . ')') as $r) {
                $v = self::angkaBiaya($r['biaya']); if ($v !== null && $v > 0) { $biaya[(int) $r['id_arsip']] = $v; }
            }
            try {
                $cx = $db->exec("SHOW COLUMNS FROM tb_arsipsurat LIKE 'struktural_bayar_kerjasama'");
                if (!empty($cx)) {
                    foreach ($db->exec('SELECT id_arsip, struktural_bayar_kerjasama AS bayar FROM tb_arsipsurat WHERE id_arsip IN (' . $in . ')') as $r) {
                        $v = self::angkaBiaya($r['bayar']); $bayar[(int) $r['id_arsip']] = ($v !== null && $v > 0) ? $v : 0.0;
                    }
                }
            } catch (\Throwable $e) { $bayar = array(); }
            foreach ($perPo as $pid => $lst) {
                foreach ($lst as $iA) {
                    $no = isset($pc[$iA]) ? $pc[$iA]['no'] : '';
                    if ($no === '' && !empty($snap[$pid][$iA])) { $no = $snap[$pid][$iA]; }
                    if ($no === '') { $no = '(belum ada No. Order)'; }
                    $tg = isset($pc[$iA]) ? $pc[$iA]['tgl'] : '';
                    if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})#', $tg, $m)) { $tg = sprintf('%02d/%02d/%04d', $m[3], $m[2], $m[1]); }
                    elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})#', $tg, $m)) { $tg = sprintf('%02d/%02d/%04d', $m[1], $m[2], $m[3]); }
                    $out[$pid][] = array('no' => $no, 'tgl' => $tg, 't' => isset($biaya[$iA]) ? (float) $biaya[$iA] : 0.0, 'b' => isset($bayar[$iA]) ? (float) $bayar[$iA] : 0.0);
                }
            }
        } catch (\Throwable $e) { return array(); }
        return $out;
    }

    /** Angka rupiah dari isi kolom biaya (boleh '1.500.000', '1500000.00', 'Rp 1.500.000'); kosong/tidak terbaca -> null. */
    public static function angkaBiaya($v)
    {
        if ($v === null || $v === '') { return null; }
        if (is_int($v) || is_float($v)) { return (float) $v; }
        $t = trim((string) $v);
        if ($t === '') { return null; }
        $t = preg_replace('/[^0-9,.\-]/', '', $t);
        if ($t === '' || $t === '-') { return null; }
        // format Indonesia (titik ribuan, koma desimal) vs format SQL (titik desimal)
        if (strpos($t, ',') !== false) { $t = str_replace('.', '', $t); $t = str_replace(',', '.', $t); }
        elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $t)) { $t = str_replace('.', '', $t); }
        return is_numeric($t) ? (float) $t : null;
    }

    /**
     * Peta tabel kabupaten/kota di sil2020 (nama tabel dan kolom ditemukan sendiri, dibaca sekali per proses).
     * Hasil: array('id' => array(nilai => nama), 'kode' => array(nilai => nama)) atau false bila tidak ketemu.
     */
    protected static $kabPeta = null;
    protected static function petaKabupaten($db)
    {
        if (self::$kabPeta !== null) { return self::$kabPeta; }
        self::$kabPeta = false;
        try {
            $cand = array();
            foreach ($db->exec("SHOW TABLES FROM sil2020 LIKE '%kab%'") as $t) { $n = (string) reset($t); if (preg_match('/^[A-Za-z0-9_]+$/', $n)) { $cand[] = $n; } }
            if (!$cand) { return false; }
            usort($cand, function ($a, $b) {
                $sa = preg_match('/^(tb_|m_)?kabupaten(_kota)?$/i', $a) ? 0 : 1; $sb = preg_match('/^(tb_|m_)?kabupaten(_kota)?$/i', $b) ? 0 : 1;
                return $sa === $sb ? strlen($a) - strlen($b) : $sa - $sb;
            });
            $tabel = $cand[0]; $nama = ''; $idCol = ''; $kodeCol = '';
            foreach ($db->exec('SHOW COLUMNS FROM sil2020.`' . $tabel . '`') as $c) {
                $f = isset($c['Field']) ? (string) $c['Field'] : '';
                if (!preg_match('/^[A-Za-z0-9_]+$/', $f)) { continue; }
                if ($nama === '' && preg_match('/^((nama|nm)_?(kabupaten|kab|kota|kabkota|wilayah)?|(kabupaten|kota|name)(_?nama)?)$/i', $f)) { $nama = $f; }
                elseif ($idCol === '' && preg_match('/^(id|id_?(kabupaten|kab|kota|kabkota))$/i', $f)) { $idCol = $f; }
                elseif ($kodeCol === '' && preg_match('/^(kode|kd|(kode|kd)_?(kabupaten|kab|kota|kabkota))$/i', $f)) { $kodeCol = $f; }
            }
            if ($nama === '' || ($idCol === '' && $kodeCol === '')) { return false; }
            $peta = array('id' => array(), 'kode' => array());
            $pilih = array_filter(array($idCol, $kodeCol, $nama), 'strlen');
            foreach ($db->exec('SELECT `' . implode('`, `', array_unique($pilih)) . '` FROM sil2020.`' . $tabel . '`') as $r) {
                $v = trim((string) $r[$nama]);
                if ($v === '') { continue; }
                if ($idCol !== '' && isset($r[$idCol])) { $peta['id'][(string) $r[$idCol]] = $v; }
                if ($kodeCol !== '' && isset($r[$kodeCol])) { $peta['kode'][(string) $r[$kodeCol]] = $v; }
            }
            self::$kabPeta = ($peta['id'] || $peta['kode']) ? $peta : false;
        } catch (\Throwable $e) {
            error_log('[PoPengujian] gagal membaca tabel kabupaten: ' . $e->getMessage());
            self::$kabPeta = false;
        }
        return self::$kabPeta;
    }

    /** Rapikan nama daerah: "KABUPATEN BOGOR" -> "Bogor", huruf kapital semua -> Title Case. */
    public static function rapikanDaerah($v)
    {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));
        if ($v === '') { return ''; }
        if ($v === strtoupper($v)) { $v = ucwords(strtolower($v)); }
        $v = preg_replace('/^(kabupaten|kab\.?)\s+/i', '', $v);
        return $v;
    }

    /** Isi daerah tiap baris (kabupaten/kota perusahaan). Tidak terbaca / kosong -> ''. Tidak pernah melempar galat. */
    protected static $daerahTersedia = null;
    protected static function lengkapiDaerah($db, array &$rows)
    {
        if (!$rows || self::$daerahTersedia === false) { return; }
        $cust = array();
        foreach ($rows as $r) { if (!array_key_exists('daerah', $r) && !empty($r['id_customer'])) { $cust[(int) $r['id_customer']] = true; } }
        $cust = array_keys($cust);
        if (!$cust) { return; }
        $peta = array();
        try {
            // tabel kabupaten (bila ada) dipakai dulu; kalau tidak ada / tidak terbaca, daerah dibaca dari teks alamat perusahaan
            $kab = self::petaKabupaten($db);
            $args = array(); $i = 1;
            foreach ($cust as $x) { $args[$i++] = $x; }
            $in = implode(',', array_fill(0, count($cust), '?'));
            try {
                $cs = $db->exec("SELECT id_customer, id_kabupaten, kode_kabupaten, alamatcustomer, alamatcustomer_baru, lokasi_pabrik FROM tb_customer WHERE id_customer IN (" . $in . ")", $args);
            } catch (\Throwable $e) {
                $cs = $db->exec("SELECT id_customer, alamatcustomer FROM tb_customer WHERE id_customer IN (" . $in . ")", $args);
            }
            foreach ($cs as $c) {
                $nm = '';
                if ($kab) {
                    $a = isset($c['id_kabupaten']) ? (string) $c['id_kabupaten'] : '';
                    $b = isset($c['kode_kabupaten']) ? (string) $c['kode_kabupaten'] : '';
                    if ($a !== '' && $a !== '0') { $nm = isset($kab['id'][$a]) ? $kab['id'][$a] : (isset($kab['kode'][$a]) ? $kab['kode'][$a] : ''); }
                    if ($nm === '' && $b !== '' && $b !== '0') { $nm = isset($kab['kode'][$b]) ? $kab['kode'][$b] : (isset($kab['id'][$b]) ? $kab['id'][$b] : ''); }
                    $nm = self::rapikanDaerah($nm);
                }
                if ($nm === '') {
                    foreach (array('alamatcustomer_baru', 'alamatcustomer', 'lokasi_pabrik') as $kol) {
                        if (!empty($c[$kol])) { $nm = self::daerahDariAlamat($c[$kol]); if ($nm !== '') { break; } }
                    }
                }
                $peta[(int) $c['id_customer']] = $nm;
            }
        } catch (\Throwable $e) {
            self::$daerahTersedia = false;
            error_log('[PoPengujian] daerah perusahaan tidak terbaca: ' . $e->getMessage());
            return;
        }
        foreach ($rows as $n => $r) {
            if (array_key_exists('daerah', $r)) { continue; }
            $k = !empty($r['id_customer']) ? (int) $r['id_customer'] : 0;
            $rows[$n]['daerah'] = isset($peta[$k]) ? $peta[$k] : '';
        }
    }

    /**
     * Cadangan bila tabel kabupaten tidak ada: ambil daerah dari teks alamat, mis. "Jl. X No. 1, Kabupaten Bogor, Jawa Barat" -> "Bogor",
     * "..., Kota Bandung, ..." -> "Kota Bandung". Tidak ketemu -> '' (isian bisa diketik sendiri).
     */
    public static function daerahDariAlamat($teks)
    {
        $t = trim(preg_replace('/\s+/', ' ', (string) $teks));
        if ($t === '') { return ''; }
        $stop = array('prov', 'provinsi', 'jawa', 'jabar', 'jateng', 'jatim', 'banten', 'kec', 'kecamatan', 'kel', 'kelurahan', 'desa', 'kode', 'kodepos', 'rt', 'rw', 'no', 'nomor', 'telp', 'tlp', 'indonesia');
        $ambil = function ($kata) use ($stop) {
            $out = array();
            foreach (preg_split('/\s+/', trim($kata)) as $w) {
                if ($w === '' || in_array(strtolower($w), $stop, true)) { break; }
                $out[] = $w;
                if (count($out) >= 3) { break; }
            }
            return implode(' ', $out);
        };
        if (preg_match('/(?:^|[,\s])(?:kabupaten|kab)\.?\s+([A-Za-z]+(?:\s+[A-Za-z]+){0,3})/i', $t, $m)) {
            $n = $ambil($m[1]);
            if ($n !== '') { return ucwords(strtolower($n)); }
        }
        if (preg_match('/(?:^|,\s*)kota\s+([A-Za-z]+(?:\s+[A-Za-z]+){0,3})/i', $t, $m)) {
            $n = $ambil($m[1]);
            if ($n !== '') { return 'Kota ' . ucwords(strtolower($n)); }
        }
        return '';
    }

    /** Peta kolom opsional di tb_penerimaan_contoh (id customer, nama perusahaan, kode jenis); '' = kolom tidak ditemukan. Dibaca sekali per proses. */
    protected static $kolomPc = null;
    public static function kolomPc($db)
    {
        if (self::$kolomPc !== null) { return self::$kolomPc; }
        $peta = array('cust_id' => '', 'nama' => '', 'jenis' => '');
        try {
            foreach ($db->exec('SHOW COLUMNS FROM sil2020.tb_penerimaan_contoh') as $c) {
                $n = isset($c['Field']) ? (string) $c['Field'] : '';
                if (!preg_match('/^[A-Za-z0-9_]+$/', $n)) { continue; }
                if ($peta['cust_id'] === '' && preg_match('/^(id_?customer|customer_?id|kd_?customer|id_?cust)$/i', $n)) { $peta['cust_id'] = $n; }
                elseif ($peta['jenis'] === '' && preg_match('/^(layanan_?)?kd_?contoh$/i', $n)) { $peta['jenis'] = $n; }
                elseif ($peta['nama'] === '' && preg_match('/^((nm|nama)_?(customer|pelanggan|perusahaan|pemohon|mitra)|pt_?cv|perusahaan|pelanggan|customer)$/i', $n)) { $peta['nama'] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPengujian] gagal membaca kolom tb_penerimaan_contoh: ' . $e->getMessage());
        }
        return self::$kolomPc = $peta;
    }

    /**
     * Order dari tb_penerimaan_contoh yang TIDAK lolos syaratOrder(): id_arsip tidak ada di tb_arsipsurat, atau layanan_Kd_contoh
     * belum diisi / tidak dikenal. Kuncinya tetap id_arsip (id_arsip = 0 tidak bisa dipakai, dilewati). Satu id_arsip = satu baris (No. order terbaru).
     * Bentuk baris sama dengan queryOrder(), ditambah kolom tanpa_arsip.
     */
    protected static function queryTanpaSurat($db, $q, $ids, $jenis, $kecualiSudahPo, $kecualiPo, $batas)
    {
        $k = self::kolomPc($db);
        $jenis = trim((string) $jenis);
        if ($jenis !== '' && $k['jenis'] === '') { return array(); }   // jenisnya tidak bisa diketahui -> tidak ikut saat difilter per jenis
        $kode = implode(',', array_map('intval', self::semuaKodeJenis()));
        $selNama  = $k['nama'] !== '' ? 'pc.`' . $k['nama'] . '`' : "''";
        $kodeExpr = $k['jenis'] !== '' ? 'COALESCE(NULLIF(pc.`' . $k['jenis'] . '`, 0), a.layanan_Kd_contoh, 0)' : 'COALESCE(a.layanan_Kd_contoh, 0)';
        $custExpr = $k['cust_id'] !== '' ? 'COALESCE(NULLIF(pc.`' . $k['cust_id'] . '`, 0), a.id_customer)' : 'a.id_customer';
        $sql = "SELECT pc.id_pc, pc.id_arsip, COALESCE(a.nomor_surat, '') AS nomor_surat, COALESCE(a.perihal, '') AS perihal,
                       a.tanggal_surat, a.tanggal_terima, a.id_customer, " . $kodeExpr . " AS layanan_Kd_contoh,
                       COALESCE(c.nmcustomer, " . $selNama . ") AS nmcustomer, c.pt_cv, c.alamatcustomer,
                       pc.No_order AS no_order_pc, pc.Ket_contoh AS ket_contoh_pc, pc.Tanggal_order AS tgl_order_pc,
                       (a.id_arsip IS NULL) AS tanpa_arsip
                FROM tb_penerimaan_contoh pc
                LEFT JOIN tb_arsipsurat a ON a.id_arsip = pc.id_arsip
                LEFT JOIN tb_customer c ON c.id_customer = " . $custExpr . "
                WHERE pc.id_arsip > 0
                  AND (a.id_arsip IS NULL OR a.layanan_Kd_contoh IS NULL OR a.layanan_Kd_contoh NOT IN (" . $kode . "))";
        $args = array();
        $i = 1;
        if ($jenis !== '') {
            if (!isset(self::$JENIS[$jenis])) { return array(); }
            $sql .= " AND " . $kodeExpr . " IN (" . implode(',', array_map('intval', self::$JENIS[$jenis]['kode'])) . ")";
        }
        if (is_array($ids)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            if (!$ids) { return array(); }
            $sql .= " AND pc.id_arsip IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
            foreach ($ids as $x) { $args[$i++] = $x; }
        }
        if ($kecualiSudahPo) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM po_kegiatan pk WHERE pk.id_arsip_surat = pc.id_arsip AND pk.layanan = ? AND pk.id <> ?)"
                  . " AND NOT EXISTS (SELECT 1 FROM po_pengujian_order x WHERE x.id_arsip = pc.id_arsip AND x.id_po <> ?)";
            $args[$i++] = self::LAYANAN;
            $args[$i++] = (int) $kecualiPo;
            $args[$i++] = (int) $kecualiPo;
        }
        $q = trim((string) $q);
        if ($q !== '') {
            $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
            $kond = "pc.No_order LIKE ? OR pc.Ket_contoh LIKE ? OR a.nomor_surat LIKE ? OR a.perihal LIKE ? OR c.nmcustomer LIKE ? OR c.pt_cv LIKE ?";
            $n = 6;
            if ($k['nama'] !== '') { $kond .= " OR " . $selNama . " LIKE ?"; $n = 7; }
            $sql .= " AND (" . $kond . ")";
            for ($j = 0; $j < $n; $j++) { $args[$i++] = $like; }
        }
        $sql .= " ORDER BY pc.id_pc DESC LIMIT " . (max(1, (int) $batas) * 4);
        $out = array();
        foreach ($db->exec($sql, $args) as $r) {
            $aid = (int) $r['id_arsip'];
            if (!isset($out[$aid])) { $out[$aid] = $r; }        // baris pertama = id_pc terbaru
            if (count($out) >= max(1, (int) $batas)) { break; }
        }
        return array_values($out);
    }

    /** Baris tb_arsipsurat -> larik untuk JSON modal / banner form. */
    public static function petakanOrder(array $r)
    {
        $tgl = isset($r['tanggal_surat']) ? (string) $r['tanggal_surat'] : '';
        $tglFmt = ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) ? date('d/m/Y', strtotime($tgl)) : '';
        return array(
            'id'            => (int) $r['id_arsip'],
            'nomor_surat'   => trim((string) (isset($r['nomor_surat']) ? $r['nomor_surat'] : '')),
            'perihal'       => trim((string) (isset($r['perihal']) ? $r['perihal'] : '')),
            'mitra'         => \Customer::formatNamaPerusahaan(isset($r['pt_cv']) ? $r['pt_cv'] : '', isset($r['nmcustomer']) ? $r['nmcustomer'] : ''),
            'alamat'        => trim((string) (isset($r['alamatcustomer']) ? $r['alamatcustomer'] : '')),
            'tanggal_surat' => $tglFmt,
            'tanggal_order' => (isset($r['tgl_order_pc']) && $r['tgl_order_pc'] !== '' && strpos((string) $r['tgl_order_pc'], '0000') !== 0 && strtotime($r['tgl_order_pc'])) ? date('d/m/Y', strtotime($r['tgl_order_pc'])) : '',
            // total biaya kerja sama order (null = tidak ada / belum terisi); dipakai pengecekan Nilai Kontrak Excel RAB
            'biaya'         => self::angkaBiaya(isset($r['biaya_kerjasama']) ? $r['biaya_kerjasama'] : null),
            'jenis'         => self::jenisDariKode(isset($r['layanan_Kd_contoh']) ? $r['layanan_Kd_contoh'] : 0),
            // nama jenis untuk teks (Jenis Pengujian otomatis, Dasar bawaan); 'jenis' di atas hanya kunci ('limbah_padat')
            'jenis_nama'    => (($k = self::jenisDariKode(isset($r['layanan_Kd_contoh']) ? $r['layanan_Kd_contoh'] : 0)) !== '' && isset(self::$JENIS[$k])) ? self::$JENIS[$k]['nama'] : '',
            'daerah'        => isset($r['daerah']) ? (string) $r['daerah'] : '',
            'no_order'      => trim((string) (isset($r['no_order_pc']) ? $r['no_order_pc'] : '')),
            'ket_contoh'    => trim((string) (isset($r['ket_contoh_pc']) ? $r['ket_contoh_pc'] : '')),
            // 'belum_surat' = surat tidak ada di arsip surat; 'jenis_kosong' = jenis layanan belum diisi/tidak dikenal; '' = normal
            'catatan'       => !empty($r['tanpa_arsip']) ? 'belum_surat' : (self::jenisDariKode(isset($r['layanan_Kd_contoh']) ? $r['layanan_Kd_contoh'] : 0) === '' ? 'jenis_kosong' : ''),
        );
    }

    /**
     * Ringkasan untuk langkah "pilih jenis" di modal: tiap jenis + jumlah order yang BELUM punya PO Pengujian
     * ($kecualiPo = PO yang sedang diedit: order miliknya tetap dihitung). Urutan mengikuti $JENIS.
     */
    public static function ringkasJenis($db, $kecualiPo = 0)
    {
        $sql = "SELECT a.layanan_Kd_contoh AS kode, COUNT(*) AS jml
                FROM tb_arsipsurat a
                WHERE 1 = 1" . self::syaratOrder()
             . " AND NOT EXISTS (SELECT 1 FROM po_kegiatan pk WHERE pk.id_arsip_surat = a.id_arsip AND pk.layanan = ? AND pk.id <> ?)"
             . " AND NOT EXISTS (SELECT 1 FROM po_pengujian_order x WHERE x.id_arsip = a.id_arsip AND x.id_po <> ?)"
             . " GROUP BY a.layanan_Kd_contoh";
        $rows = $db->exec($sql, array(1 => self::LAYANAN, 2 => (int) $kecualiPo, 3 => (int) $kecualiPo));
        $jml = array();
        foreach ($rows as $r) { $jml[(int) $r['kode']] = (int) $r['jml']; }
        $out = array();
        foreach (self::$JENIS as $key => $j) {
            $n = 0;
            foreach ($j['kode'] as $k) { if (isset($jml[(int) $k])) { $n += $jml[(int) $k]; } }
            $out[] = array('jenis' => $key, 'nama' => $j['nama'], 'ket' => $j['ket'], 'jumlah' => $n);
        }
        return $out;
    }

    /** Id PO Pengujian yang sudah memakai order (id_arsip) ini (0 = belum ada). */
    public static function poDariOrder($db, $idArsip)
    {
        $r = $db->exec(
            "SELECT id FROM po_kegiatan WHERE layanan = ? AND id_arsip_surat = ? LIMIT 1",
            array(1 => self::LAYANAN, 2 => (int) $idArsip)
        );
        if (!empty($r)) { return (int) $r[0]['id']; }
        $r = $db->exec("SELECT id_po FROM po_pengujian_order WHERE id_arsip = ? LIMIT 1", array(1 => (int) $idArsip));
        return empty($r) ? 0 : (int) $r[0]['id_po'];
    }

    /** "12,15,15,abc" -> [12, 15] (urutan dipertahankan, tanpa duplikat, maksimal $maks). */
    public static function idDariCsv($v, $maks = 300)
    {
        $out = array();
        foreach (explode(',', is_array($v) ? '' : (string) $v) as $x) {
            $n = (int) trim($x);
            if ($n > 0 && !in_array($n, $out, true)) { $out[] = $n; }
            if (count($out) >= $maks) { break; }
        }
        return $out;
    }

    /** Catat order milik sebuah PO (ganti seluruhnya). Panggil di dalam transaksi pemanggil; id_arsip yang sudah dipakai PO lain -> exception. */
    public static function tulisOrderPo($db, $idPo, array $ids)
    {
        $db->exec("DELETE FROM po_pengujian_order WHERE id_po = ?", array(1 => (int) $idPo));
        $urut = 0;
        foreach ($ids as $id) {
            $db->exec("INSERT INTO po_pengujian_order (id_arsip, id_po, urut) VALUES (?, ?, ?)", array(1 => (int) $id, 2 => (int) $idPo, 3 => ++$urut));
        }
    }

    /**
     * Jadwal pengambilan contoh per perusahaan (bagian opsional dokumen PO banyak order).
     * Bentuk: ['mode' => 'off'|'tabel', 'hari' => [['tgl' => 'Y-m-d', 'regu' => [['orders' => [id,...], 'ppc' => [nama,...], 'supir' => [nama,...]]]]]]
     * $idOrder (opsional) = id order yang sah di PO ini; id lain dibuang.
     */
    public static function samplingBersih($v, array $idOrder = null)
    {
        $v = is_array($v) ? $v : array();
        $out = array('mode' => (isset($v['mode']) && $v['mode'] === 'tabel') ? 'tabel' : 'off', 'hari' => array());
        $nama = function ($x) {
            $r = array();
            foreach (is_array($x) ? $x : array() as $n) {
                $n = is_array($n) ? '' : trim((string) $n);
                if ($n !== '' && !in_array($n, $r, true) && count($r) < 20) { $r[] = function_exists('mb_substr') ? mb_substr($n, 0, 120) : substr($n, 0, 120); }
            }
            return $r;
        };
        $nHari = 0;
        foreach (self::larik(isset($v['hari']) ? $v['hari'] : null) as $h) {
            if (++$nHari > 120) { break; }
            $h = self::larik($h);
            $tgl = isset($h['tgl']) && !is_array($h['tgl']) ? self::tanggalValid($h['tgl']) : '';
            $regu = array();
            foreach (self::larik(isset($h['regu']) ? $h['regu'] : null) as $r) {
                if (count($regu) >= 20) { break; }
                $r = self::larik($r);
                $ids = self::idDariCsv(implode(',', array_map('intval', self::larik(isset($r['orders']) ? $r['orders'] : null))));
                if ($idOrder !== null) { $ids = array_values(array_intersect($ids, $idOrder)); }
                $regu[] = array(
                    'orders' => $ids,
                    'ppc'    => $nama(isset($r['ppc']) ? $r['ppc'] : null),
                    'supir'  => $nama(isset($r['supir']) ? $r['supir'] : null),
                );
            }
            $out['hari'][] = array('tgl' => $tgl, 'regu' => $regu);
        }
        return $out;
    }

    /** Id order yang tercantum pada data form (S['orders']); dipakai membatasi jadwal pengambilan contoh. */
    public static function idOrderDariForm(array $d)
    {
        $ids = array();
        foreach (self::larik(isset($d['orders']) ? $d['orders'] : null) as $o) {
            if (is_array($o) && !empty($o['id'])) { $ids[] = (int) $o['id']; }
        }
        return $ids;
    }

    /** Nomor surat penawaran sebuah order sudah terisi sungguhan? (kosong atau masih pola titik-titik = belum) */
    public static function noPenawaranIsi($v)
    {
        $v = is_array($v) ? '' : trim((string) $v);
        return $v !== '' && !preg_match('/\.{2,}/', $v);
    }

    /** Gabungan nomor surat penawaran semua order (unik, urut order), dipisah koma: dipakai kode [no_penawaran] di dokumen. */
    public static function gabungNoPenawaran(array $orders)
    {
        $out = array();
        foreach ($orders as $o) {
            $n = is_array($o) && isset($o['noPenawaran']) ? trim((string) $o['noPenawaran']) : '';
            if (self::noPenawaranIsi($n) && !in_array($n, $out, true)) { $out[] = $n; }
        }
        return implode(', ', $out);
    }

    /** Pilihan jumlah kolom daftar mitra: 'auto' atau '1'..'4' (string). Selain itu dianggap 'auto'. */
    public static function pilihanKolomDaftar($v)
    {
        $v = is_array($v) ? '' : trim((string) $v);
        return in_array($v, array('1', '2', '3', '4'), true) ? $v : 'auto';
    }

    /** Jumlah kolom sebenarnya. Otomatis: sampai 15 mitra 2 kolom, lebih dari itu 3 kolom. */
    public static function kolomDaftar($pilihan, $jumlah)
    {
        $p = self::pilihanKolomDaftar($pilihan);
        if ($p !== 'auto') { return (int) $p; }
        return ((int) $jumlah) <= 15 ? 2 : 3;
    }

    /** Daftar order (snapshot) + pengaturan tampil di dokumen, dari data form -> larik yang disimpan di po_kegiatan.daftar_order. */
    public static function daftarDariForm(array $d, array $items = null)
    {
        if ($items === null) {
            $items = array();
            foreach (self::larik(isset($d['orders']) ? $d['orders'] : null) as $o) {
                $o = self::larik($o);
                $items[] = array(
                    'id'            => (int) (isset($o['id']) ? $o['id'] : 0),
                    'mitra'         => trim((string) (isset($o['mitra']) && !is_array($o['mitra']) ? $o['mitra'] : '')),
                    'nomor_surat'   => trim((string) (isset($o['nomor_surat']) && !is_array($o['nomor_surat']) ? $o['nomor_surat'] : '')),
                    'tanggal_surat' => trim((string) (isset($o['tanggal_surat']) && !is_array($o['tanggal_surat']) ? $o['tanggal_surat'] : '')),
                    'alamat'        => trim((string) (isset($o['alamat']) && !is_array($o['alamat']) ? $o['alamat'] : '')),
                    // surat penawaran milik order ini (nomor + tanggal Y-m-d); kosong bila belum diisi
                    'no_penawaran'  => self::teks(isset($o['noPenawaran']) && !is_array($o['noPenawaran']) ? $o['noPenawaran'] : '', 150),
                    'tgl_penawaran' => self::tanggalValid(isset($o['tglPenawaran']) && !is_array($o['tglPenawaran']) ? $o['tglPenawaran'] : ''),
                );
            }
        }
        return array(
            'tampil' => !isset($d['daftarTampil']) || !empty($d['daftarTampil']) ? 1 : 0,
            'kolom'  => self::pilihanKolomDaftar(isset($d['daftarKolom']) ? $d['daftarKolom'] : 'auto'),
            'urut'   => (isset($d['daftarUrut']) && $d['daftarUrut'] === 'abc') ? 'abc' : 'sel',
            'items'  => array_values($items),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Isi form  <->  kolom po_kegiatan                                   */
    /* ------------------------------------------------------------------ */

    /** Keterangan estimasi (template P) untuk PO lama: daftar bernomor dari nama personel + catatan 2 dan 3. */
    public static function ketEstimasiLama(array $v)
    {
        $h = function ($x) { return htmlspecialchars(trim((string) (is_array($x) ? '' : $x)), ENT_QUOTES, 'UTF-8'); };
        $li = 'Personel:';
        $i = 0;
        foreach (self::larik(isset($v['personel']) ? $v['personel'] : null) as $p) {
            $p = self::larik($p);
            $i++;
            $li .= '<br>- P' . $i . ': ' . $h(isset($p['nama']) ? $p['nama'] : '');
        }
        $html = '<ol><li>' . $li . '</li>';
        foreach (array('cat2', 'cat3') as $k) {
            $x = $h(isset($v[$k]) ? $v[$k] : '');
            if ($x !== '') { $html .= '<li>' . $x . '</li>'; }
        }
        return $html . '</ol>';
    }

    /**
     * Estimasi kegiatan pengambilan contoh dalam bentuk baku. Dua template:
     *  p = menit per personel (kolom P1, P2, ...) + Keterangan bebas (HTML dari editor, satu kotak)
     *  w = satu kolom Waktu Pengerjaan (+ teks tampil opsional) dan Keterangan per baris, total jam otomatis
     * Data lama (tanpa template / ketHtml) dibaca sebagai template p; nama personel + catatan 2-3 dipindah ke ketHtml.
     */
    public static function estimasiNormal($v, $versi = null)
    {
        $v = self::larik($v);
        $tpl = (isset($v['template']) && $v['template'] === 'w') ? 'w' : 'p';
        $pers = array();
        foreach (self::larik(isset($v['personel']) ? $v['personel'] : null) as $p) {
            $p = self::larik($p);
            $pers[] = array('nama' => trim((string) (isset($p['nama']) && !is_array($p['nama']) ? $p['nama'] : '')));
        }
        $rows = array();
        foreach (self::larik(isset($v['rows']) ? $v['rows'] : null) as $r) {
            $r = self::larik($r);
            $menit = array();
            foreach (self::larik(isset($r['menit']) ? $r['menit'] : null) as $m) {
                $menit[] = is_numeric($m) ? max(0, (int) $m) : 0;
            }
            $rows[] = array(
                'kegiatan' => trim((string) (isset($r['kegiatan']) && !is_array($r['kegiatan']) ? $r['kegiatan'] : '')),
                'menit'    => $menit,
            );
        }
        if (array_key_exists('ketHtml', $v) && !is_array($v['ketHtml'])) {
            $ket = self::bersihHtml((string) $v['ketHtml']);
        } else {
            $ket = self::ketEstimasiLama($v);
        }
        $w = self::larik(isset($v['w']) ? $v['w'] : null);
        $wRows = array();
        foreach (self::larik(isset($w['rows']) ? $w['rows'] : null) as $r) {
            $r = self::larik($r);
            $wRows[] = array(
                'kegiatan' => trim((string) (isset($r['kegiatan']) && !is_array($r['kegiatan']) ? $r['kegiatan'] : '')),
                'menit'    => (isset($r['menit']) && is_numeric($r['menit'])) ? max(0, (int) $r['menit']) : 0,
                'tampil'   => trim((string) (isset($r['tampil']) && !is_array($r['tampil']) ? $r['tampil'] : '')),
                'ket'      => trim((string) (isset($r['ket']) && !is_array($r['ket']) ? $r['ket'] : '')),
            );
        }
        if ($versi === null) { $versi = (isset($v['versi']) && (int) $v['versi'] >= 2) ? 2 : 0; }
        return array(
            'template' => $tpl,
            'personel' => $pers ? $pers : array(array('nama' => '')),
            'rows'     => $rows,
            'ketHtml'  => $ket,
            'w'        => array('rows' => $wRows),
            'versi'    => $versi,
        );
    }

    /**
     * Isi form (array hasil JSON dari form) -> nilai kolom po_kegiatan. Hanya kolom ISI FORM;
     * nomor_po, tanggal_po, judul_kegiatan, status, dst. diurus pemanggil.
     */
    public static function kolomDariForm(array $d)
    {
        $g = function ($k) use ($d) { return isset($d[$k]) ? $d[$k] : null; };

        $tim = array();
        foreach (self::larik($g('tim')) as $t) {
            $t = self::larik($t);
            $tim[] = array(
                'nama'   => trim((string) (isset($t['nama']) && !is_array($t['nama']) ? $t['nama'] : '')),
                'tugas'  => trim((string) (isset($t['tugas']) && !is_array($t['tugas']) ? $t['tugas'] : '')),
                'uraian' => self::bersihHtml(isset($t['uraian']) && !is_array($t['uraian']) ? $t['uraian'] : ''),
            );
        }

        $estimasi = self::estimasiNormal($g('estimasi'), (isset($d['versiEditor']) && (int) $d['versiEditor'] >= 2) ? 2 : 0);

        $jd = self::larik($g('jadwal'));
        $jadwal = array(
            'mulai'   => self::tanggalValid(isset($jd['mulai']) ? $jd['mulai'] : '') ?: '',
            'selesai' => self::tanggalValid(isset($jd['selesai']) ? $jd['selesai'] : '') ?: '',
            'kolom'   => array(), // kolom tanggal dibuat ulang dari mulai/selesai setiap kali dibutuhkan
            'rows'    => array(),
        );
        foreach (self::larik(isset($jd['rows']) ? $jd['rows'] : null) as $r) {
            $r = self::larik($r);
            $tanda = array();
            foreach (self::larik(isset($r['tanda']) ? $r['tanda'] : null) as $k) {
                if (is_string($k) && $k !== '') { $tanda[] = $k; }
            }
            $baris = array(
                'nama'  => trim((string) (isset($r['nama']) && !is_array($r['nama']) ? $r['nama'] : '')),
                'tanda' => $tanda,
            );
            // bagian jadwal (nomor urut mulai 0) tempat kegiatan tampil; dipakai form untuk kegiatan yang bersambung antar bagian
            $bagian = array();
            foreach (self::larik(isset($r['bagian']) ? $r['bagian'] : null) as $x) {
                if ((is_int($x) || (is_string($x) && ctype_digit($x))) && (int) $x >= 0 && (int) $x < 60) { $bagian[(int) $x] = (int) $x; }
            }
            ksort($bagian);
            if ($bagian) { $baris['bagian'] = array_values($bagian); }
            $jadwal['rows'][] = $baris;
        }

        return array(
            'jenis'           => self::teks($g('jenis'), 255),
            'nama_perusahaan' => self::teks($g('perusahaan'), 255),
            'lokasi'          => self::teks($g('lokasi'), 255),
            'jenis_layanan'   => self::teks($g('jenisLayanan'), 150),
            'no_penawaran'    => self::teks($g('noPenawaran'), 150),
            'dasar'           => self::bersihHtml($g('dasar')),
            'tujuan'          => self::bersihHtml($g('tujuan')),
            'ruang_lingkup'   => self::bersihHtml($g('ruang')),
            'tim_pelaksana'   => self::json($tim),
            'rab'             => self::json((object) self::larik($g('rab'))),
            'estimasi_contoh' => self::json($estimasi),
            'jadwal'          => self::json($jadwal),
            'tanda_tangan'    => self::json((object) \PoTtd::bersihkan(is_array($g('ttd')) ? $g('ttd') : array(), 'Bandung')),
            'daftar_order'    => self::json(self::daftarDariForm($d)),
            'jadwal_sampling' => self::json(self::samplingBersih(isset($d['sampling']) ? $d['sampling'] : null, self::idOrderDariForm($d))),
        );
    }

    /** Baris po_kegiatan -> isi form (kunci yang datanya tidak ada dihilangkan: form mengisi nilai awalnya). */
    public static function formDariBaris(array $r)
    {
        $S = array();
        $tgl = isset($r['tanggal_po']) ? (string) $r['tanggal_po'] : '';
        if ($tgl !== '' && strpos($tgl, '0000') !== 0 && strtotime($tgl)) {
            $S['tanggal'] = date('Y-m-d', strtotime($tgl));
        }
        $teks = array('jenis' => 'jenis', 'perusahaan' => 'nama_perusahaan', 'lokasi' => 'lokasi', 'jenisLayanan' => 'jenis_layanan', 'noPenawaran' => 'no_penawaran');
        foreach ($teks as $kForm => $kol) {
            if (isset($r[$kol]) && $r[$kol] !== null) { $S[$kForm] = (string) $r[$kol]; }
        }
        if (isset($r['judul_kegiatan']) && $r['judul_kegiatan'] !== null) { $S['judul'] = (string) $r['judul_kegiatan']; }

        foreach (array('dasar' => 'dasar', 'tujuan' => 'tujuan', 'ruang' => 'ruang_lingkup') as $kForm => $kol) {
            if (isset($r[$kol]) && $r[$kol] !== null) { $S[$kForm] = (string) $r[$kol]; }
        }

        $json = function ($kol) use ($r) {
            if (!isset($r[$kol]) || $r[$kol] === null || $r[$kol] === '') { return null; }
            $v = json_decode((string) $r[$kol], true);
            return is_array($v) ? $v : null;
        };
        $v = $json('tim_pelaksana');
        if ($v !== null) { $S['tim'] = array_values($v); }
        $v = $json('rab');
        if ($v !== null) { $S['rab'] = $v; }
        $v = $json('estimasi_contoh');
        if ($v !== null) {
            $S['estimasi'] = self::estimasiNormal($v);
            $S['versiEditor'] = (isset($v['versi']) && (int) $v['versi'] >= 2) ? 2 : 0;
        }
        $v = $json('jadwal');
        if ($v !== null) { $S['jadwal'] = $v; }
        $v = $json('jadwal_sampling');
        if ($v !== null) { $S['sampling'] = self::samplingBersih($v); }
        $v = $json('daftar_order');
        if ($v !== null) {
            $S['orders'] = isset($v['items']) && is_array($v['items']) ? array_values($v['items']) : array();
            $S['daftarTampil'] = !isset($v['tampil']) || !empty($v['tampil']);
            $S['daftarKolom'] = self::pilihanKolomDaftar(isset($v['kolom']) ? $v['kolom'] : 'auto');
            $S['daftarUrut'] = (isset($v['urut']) && $v['urut'] === 'abc') ? 'abc' : 'sel';
        }
        $v = $json('tanda_tangan');
        if ($v !== null) { $S['ttd'] = \PoTtd::dariLama($v, array('ketuaJabatan' => 'Ketua Tim Pengujian dan Uji Profisiensi')); }
        return $S;
    }

    /* ------------------------------------------------------------------ */
    /* Baca                                                               */
    /* ------------------------------------------------------------------ */

    public static function ambil($db, $id)
    {
        $r = $db->exec(
            "SELECT * FROM po_kegiatan WHERE id = ? AND layanan = ? LIMIT 1",
            array(1 => (int) $id, 2 => self::LAYANAN)
        );
        return empty($r) ? null : $r[0];
    }

    /**
     * Daftar PO Kepala Balai / PPK BLU (PoRevisiPpkController::daftarItems) mengisi kolom Estimasi Biaya dari order OPTI (order_layanan).
     * PO Pengujian tidak punya order di tabel itu (order_id NULL), jadi kolomnya jadi Rp 0. Fungsi ini HANYA melengkapi item
     * yang bertanda 'pengujian' dan belum punya data order ('ord' kosong): item layanan lain dikembalikan apa adanya.
     * Estimasi = Total Pengeluaran RAB (Excel / isi manual); bila RAB belum ada: jumlah biaya kerja sama order (tb_arsipsurat).
     * Hitungannya sama dengan kolom Estimasi Biaya di Daftar PO Pengujian (PoIndexController::petakanBarisDaftar).
     */
    public static function lengkapiBiayaDaftar($db, array $daftar)
    {
        $idPg = array();
        foreach ($daftar as $it) {
            if (!empty($it['pengujian']) && empty($it['ord']) && !empty($it['id'])) { $idPg[(int) $it['id']] = true; }
        }
        if (!$idPg) { return $daftar; }
        $est = array();
        try {
            $perPo = array();
            foreach ($db->exec('SELECT * FROM po_kegiatan WHERE id IN (' . implode(',', array_map('intval', array_keys($idPg))) . ')') as $x) {
                $nilai = 0.0;
                try {
                    $rab = json_decode((string) (isset($x['rab']) ? $x['rab'] : ''), true);
                    if (is_array($rab) && !empty($rab['sumber']['total_pengeluaran'])) { $nilai = (float) $rab['sumber']['total_pengeluaran']; }   // RAB dari Excel
                    if ($nilai <= 0 && class_exists('PoPengujianDokumen') && is_array($rab)) {
                        $h = \PoPengujianDokumen::hitung(\PoPengujianDokumen::dariBaris($x));
                        $nilai = isset($h['total']) ? (float) $h['total'] : 0.0;   // RAB isi manual
                    }
                } catch (\Throwable $e) { $nilai = 0.0; }
                if ($nilai > 0) { $est[(int) $x['id']] = $nilai; continue; }
                $ids = array();
                $dO = json_decode((string) (isset($x['daftar_order']) ? $x['daftar_order'] : ''), true);
                if (is_array($dO) && !empty($dO['items']) && is_array($dO['items'])) {
                    foreach ($dO['items'] as $itO) { if (is_array($itO) && (int) (isset($itO['id']) ? $itO['id'] : 0) > 0) { $ids[(int) $itO['id']] = true; } }
                }
                if (!$ids && (int) (isset($x['id_arsip_surat']) ? $x['id_arsip_surat'] : 0) > 0) { $ids[(int) $x['id_arsip_surat']] = true; }
                if ($ids) { $perPo[(int) $x['id']] = array_keys($ids); }
            }
            if ($perPo) {
                $semua = array();
                foreach ($perPo as $lst) { foreach ($lst as $i) { $semua[$i] = true; } }
                $peta = array();
                foreach ($db->exec('SELECT id_arsip, struktural_biaya_kerjasama AS biaya FROM tb_arsipsurat WHERE id_arsip IN (' . implode(',', array_map('intval', array_keys($semua))) . ')') as $bO) {
                    $v = self::angkaBiaya($bO['biaya']);
                    if ($v !== null && $v > 0) { $peta[(int) $bO['id_arsip']] = $v; }
                }
                foreach ($perPo as $pid => $lst) {
                    $t = 0.0;
                    foreach ($lst as $i) { if (isset($peta[$i])) { $t += $peta[$i]; } }
                    if ($t > 0) { $est[$pid] = $t; }
                }
            }
        } catch (\Throwable $e) { return $daftar; }   // gagal membaca: daftar tetap seperti semula
        foreach ($daftar as $k => $it) {
            if (!empty($it['pengujian']) && empty($it['ord']) && !empty($it['id']) && isset($est[(int) $it['id']])) {
                $daftar[$k]['ord'] = array('req' => '', 'tgl' => '', 'media' => '', 'dur' => null, 'biaya' => (float) $est[(int) $it['id']],
                                           'bayar' => 0.0, 'kesanggupan' => false, 'st_class' => '', 'st_label' => '');
            }
        }
        return $daftar;
    }
}
