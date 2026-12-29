<?php

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PoKegiatanController (REVISI BESAR)
 *
 * - PO SEKARANG TIDAK TERGANTUNG status_keuangan sama sekali. Order boleh
 *   dibikinin PO kalau status_tinjauan = 'layak' dan belum pernah punya PO.
 * - index() cuma nampilin PO yang SUDAH dibuat (bukan lagi daftar order
 *   yang "perlu dibuatkan PO").
 * - Alur "Buat PO" untuk OPTI: tombol "Buat PO" di baris order langsung ke
 *   /po-kegiatan/buat?order_id=... (form PO), tombol "Tambah PO" di atas ke
 *   /po-kegiatan/pilih?jenis=opti (langsung pilih order, tanpa pilih jenis).
 *   Halaman /po-kegiatan/pilih tanpa ?jenis=opti tetap menampilkan pilihan
 *   semua jenis PO.
 */
class PoKegiatanController extends Controller {

    /**
 * Bikin poin-poin otomatis buat Dasar (b, c, dst) dari riwayat opti_pembayaran.
 * Kosong kalau belum ada pembayaran tercatat sama sekali.
 */
/**
 * Info pembayaran buat Dasar poin b.
 * Lunas -> "dibayarkan pada tanggal [tanggal pembayaran terakhir]"
 * Belum lunas (termin/kosong) -> "-"
 */
protected function divisiDariRequest($f3) {
    $d = strtolower(trim((string) $f3->get('GET.divisi')));
    return in_array($d, ['lingkungan', 'selulosa'], true) ? $d : '';
}
protected function urlDaftarPoDariOrder($orderId) {
    $r = $this->safeQuery('SELECT jenis_layanan_opti FROM order_layanan WHERE id = ?', [1 => (int) $orderId]);
    $d = strtolower((string) ($r[0]['jenis_layanan_opti'] ?? ''));
    return '/po-kegiatan' . (in_array($d, ['lingkungan', 'selulosa'], true) ? '?divisi=' . $d : '');
}
/**
 * [BARU] Divisi yang "dikunci" buat role non-superadmin -- tim_kerja &
 * ketua_tim gak boleh ganti-ganti divisi sendiri lewat filter, otomatis
 * kepake sesuai divisi mereka masing-masing. Superadmin gak kena ini
 * (bebas pilih lewat ?divisi=). Return '' kalau superadmin, atau kalau
 * divisi user gak kedetect (misal Ketua Tim OPTI umum yang gak terikat
 * satu divisi tertentu).
 */
protected function divisiPenggunaSaatIni() {
    $role = $this->getUserRole();
    if ($role === 'tim_kerja') {
        return $this->getDivisiTimKerja();
    }
    if ($role === 'ketua_tim') {
        $lay = strtolower((string) $this->getUserLayanan());
        return in_array($lay, ['lingkungan', 'selulosa'], true) ? $lay : '';
    }
    return '';
}
/**
 * [BARU] Kunci menu sidebar yang harus aktif untuk halaman-halaman PO (buat / pilih jenis / edit).
 * Sama persis dengan aturan di index(): sidebar punya kunci berbeda per peran
 * (po_selulosa / po_lingkungan / po_layanan / po_kegiatan), jadi tidak boleh di-hardcode.
 */
protected function kunciMenuSidebarPo() {
    if ($this->getUserRole() === 'superadmin') { return 'po_kegiatan'; }
    $role = $this->getUserRole();
    if ($role === 'tim_kerja_pengujian' || $this->isRoleSertifikasi() || $this->isTimPendampingan() || $this->isTimKalibrasi() || $this->isTimProfisiensi() || $this->isTimInspeksi()) { return 'po_layanan'; }
    $div = $this->divisiPenggunaSaatIni();
    return in_array($div, ['selulosa', 'lingkungan'], true) ? 'po_' . $div : 'po_kegiatan';
}
protected function getInfoPembayaranOtomatis($orderId, $statusKeuangan) {
    if ($statusKeuangan !== 'lunas') {
        return '-';
    }

    $bulanIndo = ['', 'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];

    $riwayat = $this->safeQuery(
        "SELECT tanggal_bayar FROM opti_pembayaran WHERE order_id = ? AND status_verifikasi = 'terverifikasi' ORDER BY tanggal_bayar DESC LIMIT 1",
        [$orderId]
    );
    if (empty($riwayat)) return '-';

    $t = strtotime($riwayat[0]['tanggal_bayar']);
    $tanggalFormat = (int) date('d', $t) . ' ' . $bulanIndo[(int) date('n', $t)] . ' ' . date('Y', $t);

    return 'dibayarkan pada tanggal ' . $tanggalFormat;
}

/**
 * Tanggal Surat Kesanggupan Pembayaran yang sudah dicatat Keuangan untuk order ini (format "3 November 2026"), atau '' bila tidak ada.
 * Dipakai redaksi poin b "Pembayaran" di Dasar PO saat pembayaran belum lunas: PO tetap menyebut komitmen bayar mitra.
 */
protected function getTanggalKesanggupanBayar($orderId) {
    $bulanIndo = ['', 'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    $r = $this->safeQuery(
        "SELECT COALESCE(created_at, tanggal_bayar) AS t FROM opti_pembayaran WHERE order_id = ? AND is_kesanggupan_bayar = 1 ORDER BY id DESC LIMIT 1",
        [$orderId]
    );
    if (empty($r) || empty($r[0]['t'])) { return ''; }
    $t = strtotime($r[0]['t']);
    if (!$t) { return ''; }
    return (int) date('d', $t) . ' ' . $bulanIndo[(int) date('n', $t)] . ' ' . date('Y', $t);
}

protected function getRingkasanPembayaran($orderId) {
    $bulanIndo = ['', 'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];

    $b = $this->safeQuery(
        "SELECT COALESCE(SUM(jumlah), 0) AS bayar FROM opti_pembayaran WHERE order_id = ? AND status_verifikasi = 'terverifikasi'",
        [$orderId]
    );
    $bayar = (float) ($b[0]['bayar'] ?? 0);
    if ($bayar <= 0) { return null; }

    $a = $this->safeQuery(
        "SELECT o.estimasi_biaya, sp.nominal_penawaran
           FROM order_layanan o
           LEFT JOIN tb_surat_penawaran sp ON sp.id = (
                SELECT id FROM tb_surat_penawaran WHERE order_id = o.id
                ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1)
          WHERE o.id = ? LIMIT 1",
        [$orderId]
    );
    $total = 0.0;
    if (!empty($a)) {
        $total = !empty($a[0]['nominal_penawaran']) ? (float) $a[0]['nominal_penawaran'] : (float) $a[0]['estimasi_biaya'];
    }
    if ($total <= 0 || $bayar >= $total) { return null; }

    $t = $this->safeQuery(
        "SELECT termin_ke, tanggal_bayar FROM opti_pembayaran
          WHERE order_id = ? AND status_verifikasi = 'terverifikasi'
            AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL)
          ORDER BY tanggal_bayar DESC, id DESC LIMIT 1",
        [$orderId]
    );
    $terminKe = (int) ($t[0]['termin_ke'] ?? 1);
    $tgl = '';
    if (!empty($t[0]['tanggal_bayar']) && ($ts = strtotime($t[0]['tanggal_bayar']))) {
        $tgl = (int) date('d', $ts) . ' ' . $bulanIndo[(int) date('n', $ts)] . ' ' . date('Y', $ts);
    }

    return [
        'total'     => $total,
        'bayar'     => $bayar,
        'sisa'      => $total - $bayar,
        'pct'       => (int) floor($bayar / $total * 100),
        'termin_ke' => $terminKe,
        'tgl'       => $tgl,
    ];
}

protected function parsePerPointLines($text) {
    // Satu item = satu poin berpenanda (a. / 1. / - / •). Baris tanpa penanda yang menyusul sebuah poin
    // dianggap lanjutan poin itu (digabung dengan baris baru, isinya tidak diubah) supaya tampil rapi
    // dengan indentasi menggantung. Baris tanpa penanda sebelum poin pertama tetap berdiri sendiri.
    // HTML dari editor (daftar, paragraf, tabel) diperlakukan sebagai satu blok utuh. Baris baru di antara tag hanya
    // hasil tempelan; kalau dipisah per baris, <li> kehilangan induk <ol>/<ul> sehingga nomor/bulletnya hilang.
    if (preg_match('/<(ol|ul|li|p|div|table|br)[\s>\/]/i', (string) $text)) {
        $blok = trim(preg_replace('/\s*\n\s*/', ' ', (string) $text));
        return $blok === '' ? [] : [['marker' => '', 'teks' => $blok]];
    }
    $lines = [];
    $akhir = -1; // indeks poin berpenanda terakhir (-1 = belum ada)
    foreach (explode("\n", (string) $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^(\d+\.|[a-zA-Z]\.|[-•])\s*(.*)$/', $line, $m)) {
            $lines[] = ['marker' => $m[1], 'teks' => $m[2]];
            $akhir = count($lines) - 1;
        } elseif ($akhir >= 0) {
            $lines[$akhir]['teks'] .= "\n" . $line;
        } else {
            $lines[] = ['marker' => '', 'teks' => $line];
        }
    }
    return $lines;
}

/**
 * Uraian Tugas Spesifik (Tim Pelaksana) kini ditulis di editor teks (tebal, daftar, tabel, dll).
 * Yang disimpan hanya HTML dengan tag yang diizinkan; skrip, atribut on*, dan alamat javascript: dibuang.
 * Teks polos lama (tanpa tag) tetap diterima apa adanya.
 */
protected function bersihkanUraianHtml($v) {
    $v = trim((string) $v);
    if ($v === '') { return ''; }
    if (strlen($v) > 20000) { $v = substr($v, 0, 20000); }
    if (!preg_match('/<[a-z!\/]/i', $v)) { return $v; }   // teks polos
    $v = preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1\s*>#is', '', $v);
    $v = strip_tags($v, '<b><strong><i><em><u><br><p><div><span><ul><ol><li><table><thead><tbody><tfoot><tr><td><th><colgroup><col><font><sub><sup>');
    $v = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $v);
    $v = preg_replace('/\s+(href|src|action|formaction|xlink:href)\s*=\s*("\s*(javascript|vbscript|data):[^"]*"|\'\s*(javascript|vbscript|data):[^\']*\')/i', '', $v);
    $v = preg_replace_callback('/\sstyle\s*=\s*("([^"]*)"|\'([^\']*)\')/i', function ($m) {
        $st = isset($m[3]) && $m[3] !== '' ? $m[3] : (isset($m[2]) ? $m[2] : '');
        if (preg_match('/expression\s*\(|url\s*\(|javascript:|behavior\s*:|-moz-binding/i', $st)) { return ''; }
        return ' style="' . str_replace('"', '&quot;', $st) . '"';
    }, $v);
    // tanpa teks dan tanpa tabel = kosong
    $teks = trim(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', ' ', $v)), ENT_QUOTES, 'UTF-8'));
    $teks = trim(str_replace("\xC2\xA0", ' ', $teks));
    if ($teks === '' && !preg_match('/<table/i', $v)) { return ''; }
    return trim($v);
}

/** HTML uraian siap tampil di dokumen (pratinjau dan PDF): teks polos lama di-escape dan baris barunya dijaga. */
protected function uraianHtmlTampil($v) {
    $v = (string) $v;
    if (trim($v) === '') { return ''; }
    if (!preg_match('/<[a-z!\/]/i', $v)) { return nl2br(htmlspecialchars($v, ENT_QUOTES, 'UTF-8', false)); }
    return $this->bersihkanUraianHtml($v);
}

protected function hitungNomorSection($divisi) {
    if ($divisi === 'lingkungan') {
        return ['alat_bahan' => 4, 'metoda' => 5, 'tim' => 6, 'rab' => 7, 'jadwal' => 8];
    }
    if ($divisi === 'selulosa') {
        return ['alat_bahan' => 4, 'metoda' => null, 'tim' => 5, 'rab' => 6, 'jadwal' => 7];
    }
    return ['alat_bahan' => null, 'metoda' => null, 'tim' => 4, 'rab' => 5, 'jadwal' => 6];
}

/**
 * Ambil daftar Tim Pelaksana aktif dari Data Master (per divisi: lingkungan/selulosa)
 * buat ngisi dropdown "Nama" di bagian Tim Pelaksana form PO -- begitu nama dipilih,
 * Tugas/Tanggung Jawab otomatis keisi dari data master ini (lihat form.html).
 * Return [] kalau divisi-nya gak dikenali atau controller master-nya gak ada.
 */
protected function ambilMasterPelaksanaUntukPo($divisi) {
    $d = strtolower(trim((string) $divisi));
    if (!in_array($d, ['lingkungan', 'selulosa'], true) || !class_exists('MasterTimPelaksanaController')) {
        return [];
    }
    return \MasterTimPelaksanaController::ambilAktif($this->db, $d);
}

/** Nama jabatan aktif dari Master Jabatan Pelaksana milik divisi PO ini (pilihan kolom jabatan di Tim Pelaksana form PO). */
protected function ambilJabatanPelaksanaUntukPo($divisi = '') {
    $d = strtolower(trim((string) $divisi));
    if (!in_array($d, ['lingkungan', 'selulosa'], true) || !class_exists('MasterTimPelaksanaController')) {
        return [];
    }
    return \MasterTimPelaksanaController::ambilJabatanAktif($this->db, $d);
}

protected function getHariLiburSet() {
    $rows = $this->safeQuery('SELECT tanggal_libur FROM tb_tanggal_libur');
    return array_map(function ($r) { return date('Y-m-d', strtotime($r['tanggal_libur'])); }, $rows);
}
/**
 * [BARU] Nomor + tanggal Surat Persetujuan Biaya, diambil dari tb_surat_penawaran
 * berdasarkan order_id (surat penawaran terakhir untuk order itu, belum perlu 'deal').
 * Return null kalau order belum punya surat penawaran -> form jatuh ke input manual.
 */
protected function suratDasarDariOrder($orderId) {
    $orderId = (int) $orderId;
    if ($orderId <= 0) { return null; }
    $r = $this->safeQuery(
        "SELECT nomor_surat, tanggal_surat FROM tb_surat_penawaran
          WHERE order_id = ? AND nomor_surat IS NOT NULL AND nomor_surat <> ''
          ORDER BY id DESC LIMIT 1",
        [1 => $orderId]
    );
    if (empty($r[0])) { return null; }
    $nomor = trim((string) $r[0]['nomor_surat']);
    $out = [
        'nomor'        => $nomor,
        'tanggal'      => substr((string) $r[0]['tanggal_surat'], 0, 10),
        'nomor_urut'   => '',
        'bulan_romawi' => '',
        'tahun'        => '',
    ];
    // pecah best-effort kalau formatnya B/1574/BBSPJIS/MS/X/2026 (spasi diabaikan)
    if (preg_match('#^B\s*/\s*(\d+)\s*/\s*BBSPJIS\s*/\s*MS\s*/\s*([IVX]+)\s*/\s*(\d{4})$#i', $nomor, $m)) {
        $out['nomor_urut'] = $m[1]; $out['bulan_romawi'] = strtoupper($m[2]); $out['tahun'] = $m[3];
    }
    return $out;
}
/**
 * [BARU] Jadwal PO otomatis: mulai = tanggal fisik sampel masuk, selesai = tanggal_deadline_spm.
 * Return null kalau salah satu belum terisi -> form jatuh ke input manual.
 */
protected function jadwalOtomatisDariOrder($orderData) {
    if (!$orderData) { return null; }
    // GANTI nama kolom di sini kalau di tabel kamu beda
    $mulai   = substr((string) ($orderData['tanggal_terima_sampel'] ?? ''), 0, 10);
    $selesai = substr((string) ($orderData['tanggal_deadline_spm'] ?? ''), 0, 10);
    $kosong  = ['', '0000-00-00'];
    if (in_array($mulai, $kosong, true) || in_array($selesai, $kosong, true)) { return null; }
    if ($selesai < $mulai) { return null; }
    return ['mulai' => $mulai, 'selesai' => $selesai];
}


/**
 * Mode balasan JSON untuk dialog "Generate Nomor PO" (permintaan AJAX ke simpan/update): setiap $f3->reroute()
 * dibalas JSON {ok, message, nomor, redirect} alih-alih redirect. Pesan flash dikonsumsi supaya tidak muncul dua kali.
 * ("Simpan dan kirim" revisi punya jalur JSON sendiri lewat kirim_setelah=1 -- tidak ikut mode ini.)
 */
protected $jsonMode = false;
protected $berhasilAjax = false;
protected $nomorAjax = '';
protected $galatBasi = false;   // halaman pemanggil memakai status lama (PO sudah berubah di server): browser diminta memuat ulang

protected function siapkanBalasanJson($f3) {
    $xr = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $ac = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    if ($xr !== 'xmlhttprequest' || stripos($ac, 'application/json') === false) { return; }
    $this->jsonMode = true;
    unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['flash_warning']);
    $self = $this;
    $f3->set('ONREROUTE', function ($url) use ($self, $f3) {
        $err = (string) ($_SESSION['flash_error'] ?? '');
        $ok = (string) ($_SESSION['flash_success'] ?? '');
        unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['flash_warning']);
        if (is_string($url) && $url !== '' && $url[0] === '/') { $url = $f3->get('BASE') . $url; }
        $berhasil = $self->berhasilAjax;
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'       => $berhasil,
            'message'  => $berhasil ? $ok : ($err !== '' ? $err : 'Sesi berakhir atau akses ditolak. Muat ulang halaman lalu coba lagi.'),
            'nomor'    => $berhasil ? (string) $self->nomorAjax : '',
            'redirect' => (string) $url,
            'basi'     => (!$berhasil && $self->galatBasi),
        ], JSON_UNESCAPED_UNICODE);
        return true;
    });
}

/** Tambah ?tab= (draft / terkirim) ke alamat Daftar PO supaya PO yang baru disimpan langsung terlihat. */
protected function denganTab($url, $tab) {
    return $url . (strpos($url, '?') !== false ? '&' : '?') . 'tab=' . $tab;
}

/** id baris po_nomor_urut yang baru diterbitkan oleh bind() -- dilepas lagi kalau penyimpanan PO gagal (nomor tidak boleh bolong). */
protected $nomorBaruId = 0;

protected function lepasNomorBaru() {
    if ($this->nomorBaruId > 0) {
        try { $this->db->exec('DELETE FROM po_nomor_urut WHERE id = ?', [1 => $this->nomorBaruId]); } catch (\Throwable $e) {}
        $this->nomorBaruId = 0;
    }
}

protected function bind(PoKegiatan $po, $f3, $isUpdate, $isLivePreview = false) {

    $post = $f3->get('POST');

    if (!$isUpdate) {
        $orderIdBaru = (int) ($post['order_id'] ?? 0);
        $po->order_id = $orderIdBaru;
        $po->created_by = (int) $this->getUserId();

        if (!$isLivePreview && $orderIdBaru > 0) {
            $syaratPo = $this->syaratPoTerpenuhi($orderIdBaru);
            if (empty($syaratPo['ok'])) {
                $this->logActivity($orderIdBaru, 'po', 'ditolak', 'Penyimpanan PO baru ditolak: ' . ($syaratPo['pesan'] ?? 'syarat belum terpenuhi.'));
                throw new \Exception('Syarat pembuatan PO belum terpenuhi: ' . ($syaratPo['pesan'] ?? 'Tahapan sebelumnya belum selesai.'));
            }
            $ordLayak = $this->safeQuery('SELECT status_tinjauan FROM order_layanan WHERE id = ? LIMIT 1', [1 => $orderIdBaru]);
            if (empty($ordLayak[0]) || (string) ($ordLayak[0]['status_tinjauan'] ?? '') !== 'layak') {
                $this->logActivity($orderIdBaru, 'po', 'ditolak', 'Penyimpanan PO baru ditolak: order belum dinyatakan layak.');
                throw new \Exception('Order ini belum dinyatakan layak (Tinjauan Kelayakan Teknis belum selesai).');
            }
            $dupPo = $this->safeQuery(
                'SELECT id FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' LIMIT 1',
                [1 => $orderIdBaru]
            );
            if (!empty($dupPo) && !$this->isSuperadmin()) {
                throw new \Exception('PO Kegiatan untuk order ini sudah pernah dibuat.');
            }
        }

        // Validasi otoritas Ketua Pelaksana
        if ($orderIdBaru > 0 && $this->isTimKerja() && !$this->isSuperadmin()) {
            $ordRow = $this->safeQuery('SELECT ketua_pelaksana_id FROM order_layanan WHERE id = ? LIMIT 1', [1 => $orderIdBaru]);
            $ketupelId = !empty($ordRow[0]['ketua_pelaksana_id']) ? (int) $ordRow[0]['ketua_pelaksana_id'] : 0;
            if ($ketupelId > 0 && (int) $this->getUserId() !== $ketupelId) {
                throw new \Exception('Akses Ditolak: Anda bukan Ketua Pelaksana yang ditugaskan untuk menyusun PO Kegiatan order ini.');
            }
        }
    }

    $targetOrderId = (int) ($po->order_id ?? 0);
    if ($targetOrderId > 0) {
        $ordLockRows = $this->safeQuery('SELECT id, status, jenis_layanan_opti, ketua_pelaksana_id FROM order_layanan WHERE id = ? LIMIT 1', [1 => $targetOrderId]);
        if (!empty($ordLockRows[0])) {
            $ordLock = $ordLockRows[0];
            if (strtolower(trim((string) ($ordLock['status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, $targetOrderId)) {
                throw new \Exception('PO Kegiatan dikunci karena order layanan sudah berstatus selesai. Hubungi Superadmin untuk membuka izin koreksi.');
            }
            if ($this->isKetuaTim() && !$this->isSuperadmin() && !$this->isKetuaTimForOrder($ordLock)) {
                throw new \Exception('Akses Ditolak: Order ini milik divisi OPTI lain dan di luar kewenangan Ketua Tim Anda.');
            }
            if ($this->isTimKerja() && !$this->isSuperadmin()) {
                $ketupelIdLock = (int) ($ordLock['ketua_pelaksana_id'] ?? 0);
                $cadLock = ($po->exists('pic_cadangan_id') && $po->exists('ppk_status') && (string) $po->ppk_status === 'ketupel_kerja') ? (int) $po->pic_cadangan_id : 0;   // PIC Cadangan yang memegang revisi boleh menyimpan
                if ($ketupelIdLock > 0 && (int) $this->getUserId() !== $ketupelIdLock && !($cadLock > 0 && $cadLock === (int) $this->getUserId())) {
                    throw new \Exception('Akses Ditolak: Anda bukan Ketua Pelaksana yang ditugaskan untuk menyusun PO Kegiatan order ini.');
                }
            }
        }
    }
    if (empty($po->pic_po_id)) {
        $po->pic_po_id = (int) $this->getUserId();
    }

    // [BARU] Penandatangan (Menyetujui / Pelaksana Kegiatan / Mengetahui) dipilih dari master penandatangan, sama
    // dengan Surat Penawaran. Yang disimpan salinan nama, NIP, dan jabatannya (PoTtd), supaya PO yang sudah terkirim
    // tidak ikut berubah kalau pejabat di master berganti. PO tidak boleh dikirim sebelum ketiganya dipilih.
    $ttd = \PoTtd::dariPost(is_array($post) ? $post : [], \PoTtd::KOTA_BAWAAN);
    if (!$isLivePreview && ($post['aksi'] ?? '') === 'kirim') {
        $kurangTtd = \PoTtd::kekurangan($ttd);
        if ($kurangTtd) {
            throw new \Exception(implode('; ', $kurangTtd));
        }
    }
    $po->ttd_json = json_encode($ttd, JSON_UNESCAPED_UNICODE);

    if (!$isLivePreview) {
        $this->ensureSchemaNomorPo();

        // [BARU] Nomor PO TIDAK lagi dibuat saat draft pertama disimpan, tapi baru saat PO DIKIRIM
        // (aksi = kirim). Bulan-romawi & tahun di nomor, juga Tanggal PO yang tercetak di dokumen,
        // mengikuti TANGGAL KIRIM (WIB). Tanggal pembuatan = created_at (draft pertama disimpan).
        // Nomor diambil dari tabel master po_nomor_urut (satu deret per tahun, bareng Sertifikasi &
        // Pengujian); po_kegiatan menyimpan id_nomor_urut + salinan nomor_po. PO yang sudah punya nomor
        // (dikirim sebelumnya, atau draft lama) TIDAK diubah lagi: nomor & tanggalnya dipertahankan,
        // termasuk saat direvisi dan dikirim ulang.
        $hari = \PoSchema::hariIniWib();
        if (empty($po->nomor_po)) {
            if (($post['aksi'] ?? '') === 'kirim') {
                $nomorBaru         = $this->generateNomorPoBaru($hari);
                $po->id_nomor_urut = $nomorBaru['id'];
                $po->nomor_po      = $nomorBaru['detail_nomor'];
                $this->nomorBaruId = (int) $nomorBaru['id'];
            }
            $po->tanggal_po = $hari;   // draft: sementara (tanggal resmi = tanggal kirim)
        } elseif (empty($po->tanggal_po) || strpos((string) $po->tanggal_po, '0000') === 0) {
            $po->tanggal_po = $hari;
        }
    } else {
        // pratinjau live: tanpa menyimpan & tanpa memakai nomor. PO yang sudah bernomor memakai nomor/tanggalnya.
        if (empty($po->nomor_po) || empty($po->tanggal_po) || strpos((string) $po->tanggal_po, '0000') === 0) {
            $po->tanggal_po = \PoSchema::hariIniWib();
        }
    }

    $po->judul_kegiatan = trim((string) ($post['judul_kegiatan'] ?? ''));

    // [BARU] Judul Kegiatan diedit dari form PO -> sinkronkan juga ke
    // order_layanan.judul_kegiatan biar PO dan Order gak beda-beda lagi.
    if (!$isLivePreview && (int) $po->order_id > 0 && $po->judul_kegiatan !== '') {
        $this->db->exec(
            'UPDATE order_layanan SET judul_kegiatan = ? WHERE id = ?',
            [1 => $po->judul_kegiatan, 2 => (int) $po->order_id]
        );
    }

    // [BARU] Nomor & tanggal surat persetujuan biaya TIDAK dipercaya dari form: kalau order
    // punya surat penawaran, nilainya ditimpa dari tb_surat_penawaran (anti utak-atik inspect element).
    $suratDasar = $this->suratDasarDariOrder((int) $po->order_id);
    if ($suratDasar) {
        $post['dasar_nomor_urut']   = $suratDasar['nomor_urut'];
        $post['dasar_bulan_romawi'] = $suratDasar['bulan_romawi'];
        $post['dasar_tahun']        = $suratDasar['tahun'];
        $post['dasar_tanggal']      = $suratDasar['tanggal'];
    }

    $po->dasar          = trim((string) ($post['dasar'] ?? ''));
    $po->dasar_struktur = json_encode([
        'nomor_urut'   => trim((string) ($post['dasar_nomor_urut'] ?? '')),
        'bulan_romawi' => trim((string) ($post['dasar_bulan_romawi'] ?? '')),
        'tahun'        => trim((string) ($post['dasar_tahun'] ?? '')),
        'tanggal'      => trim((string) ($post['dasar_tanggal'] ?? '')),
        'tentang'      => trim((string) ($post['dasar_tentang'] ?? '')),
        'nomor_surat'  => $suratDasar ? $suratDasar['nomor'] : '',
    ], JSON_UNESCAPED_UNICODE);
    $po->tujuan         = trim((string) ($post['tujuan'] ?? ''));

    $ruangLingkupItems = [];
    $rlNama = $post['rl_nama'] ?? [];
    foreach ($rlNama as $i => $nama) {
        if (trim($nama) === '') continue;
        $ruangLingkupItems[] = [
            'nama_alat'   => trim($nama),
            'jumlah'      => (int) ($post['rl_jumlah'][$i] ?? 0),
            'waktu_menit' => (int) ($post['rl_waktu_menit'][$i] ?? 0),
            'total_jam'   => (float) ($post['rl_total_jam'][$i] ?? 0),
            'keterangan'  => trim((string) ($post['rl_keterangan'][$i] ?? '')),
        ];
    }
    $po->ruang_lingkup = json_encode([
        'deskripsi' => trim((string) ($post['ruang_lingkup_deskripsi'] ?? '')),
        'items'     => $ruangLingkupItems,
    ], JSON_UNESCAPED_UNICODE);

    $po->alat_bahan = trim((string) ($post['alat_bahan'] ?? ''));
    $po->metoda     = trim((string) ($post['metoda'] ?? ''));
    // 4.2 Bahan dan Bahan Kimia (khusus Selulosa) -- Nama/Jumlah/Satuan, tanpa harga
    $bahanKimiaList = [];
    $bkNama = $post['bahan_kimia_nama'] ?? [];
    foreach ($bkNama as $i => $nama) {
        if (trim($nama) === '') continue;
        $bahanKimiaList[] = [
            'nama'   => trim($nama),
            'jumlah' => trim((string) ($post['bahan_kimia_jumlah'][$i] ?? '')),
            'satuan' => trim((string) ($post['bahan_kimia_satuan'][$i] ?? '')),
        ];
    }
    $po->bahan_kimia = json_encode($bahanKimiaList, JSON_UNESCAPED_UNICODE);

    // Rincian Kebutuhan Lain -- opsional & dinamis (bisa banyak kategori: ATK, Computer Supply, dll)
    $kebutuhanList = [];
    $kebNama = $post['keb_nama'] ?? [];
    foreach ($kebNama as $katIdx => $namaKategori) {
        $items = [];
        $itemNamaList = $post['keb_item_nama'][$katIdx] ?? [];
        foreach ($itemNamaList as $i => $namaItem) {
            if (trim($namaItem) === '') continue;
            $items[] = [
                'nama'   => trim($namaItem),
                'jumlah' => (float) ($post['keb_item_jumlah'][$katIdx][$i] ?? 0),
                'satuan' => trim((string) ($post['keb_item_satuan'][$katIdx][$i] ?? '')),
                'harga'  => (float) ($post['keb_item_harga'][$katIdx][$i] ?? 0),
            ];
        }
        if (empty($items)) continue;
        // Nama kategori boleh dikosongkan: barang tetap masuk dengan nama bawaan "Lain-lain" (dulu diam-diam dibuang sehingga tidak muncul di preview)
        $namaKategori = trim((string) $namaKategori);
        if ($namaKategori === '') { $namaKategori = 'Lain-lain'; }
        $kebutuhanList[] = ['nama' => $namaKategori, 'items' => $items];
    }
    $po->kebutuhan_tambahan = json_encode($kebutuhanList, JSON_UNESCAPED_UNICODE);

    $po->alamat = trim((string) ($post['alamat'] ?? ''));
    $timPelaksana = [];
    $tpNama = $post['tp_nama'] ?? [];
    foreach ($tpNama as $i => $nama) {
        if (trim($nama) === '') continue;
        $timPelaksana[] = [
            'nama'         => trim($nama),
            'tugas'        => trim((string) ($post['tp_tugas'][$i] ?? '')),
            'uraian_tugas' => $this->bersihkanUraianHtml($post['tp_uraian'][$i] ?? ''),
        ];
    }
    $po->tim_pelaksana = json_encode($timPelaksana, JSON_UNESCAPED_UNICODE);

    $penerimaanItems = [];
    foreach (($post['pen_nama'] ?? []) as $i => $nama) {
        if (trim($nama) === '') continue;
        $penerimaanItems[] = ['nama' => trim($nama), 'nominal' => (float) ($post['pen_nominal'][$i] ?? 0)];
    }

    $kategoriList = [];
    $katNama = $post['kat_nama'] ?? [];
    foreach ($katNama as $catIdx => $namaKategori) {
        if (trim($namaKategori) === '') continue;

        // [BARU] Kategori "tanpa rincian" (mis. Biaya Penunjang Pelayanan Klien): nilainya
        // dihitung langsung dari persen x Nilai Kontrak di hitungRab(), gak perlu isi
        // Kegiatan/Lokasi/Item ataupun items flat sama sekali.
        if (!empty($post['kat_tanpa_rincian'][$catIdx])) {
            $kategoriList[] = [
                'nama'          => trim($namaKategori),
                'persen_manual' => trim((string) ($post['kat_persen_manual'][$catIdx] ?? '')),
                'tanpa_rincian' => true,
            ];
            continue;
        }

        // [BARU] RAB lingkungan: struktur berjenjang Kegiatan -> Lokasi/Kelompok -> Item Biaya,
        // dikirim JS sebagai satu blok JSON per kategori (kat_kegiatan_json[idx]).
        $kegiatanJsonRaw = $post['kat_kegiatan_json'][$catIdx] ?? '';
        $kegiatanDecoded = $kegiatanJsonRaw !== '' ? json_decode($kegiatanJsonRaw, true) : null;

        if (is_array($kegiatanDecoded) && !empty($kegiatanDecoded)) {
            $kategoriList[] = [
                'nama'          => trim($namaKategori),
                'persen_manual' => trim((string) ($post['kat_persen_manual'][$catIdx] ?? '')),
                'kegiatan'      => $kegiatanDecoded,
            ];
            continue;
        }

        $items = [];
        $itemNamaList = $post['kat_item_nama'][$catIdx] ?? [];
        foreach ($itemNamaList as $i => $namaItem) {
            if (trim($namaItem) === '') continue;
            $items[] = [
                'nama'    => trim($namaItem),
                'qty_a'   => (float) ($post['kat_item_qtya'][$catIdx][$i] ?? 1) ?: 1,
                'label_a' => trim((string) ($post['kat_item_labela'][$catIdx][$i] ?? '')),
                'qty_b'   => (float) ($post['kat_item_qtyb'][$catIdx][$i] ?? 1) ?: 1,
                'label_b' => trim((string) ($post['kat_item_labelb'][$catIdx][$i] ?? '')),
                'tarif'   => (float) ($post['kat_item_tarif'][$catIdx][$i] ?? 0),
            ];
        }
        $kategoriList[] = [
            'nama'          => trim($namaKategori),
            'persen_manual' => trim((string) ($post['kat_persen_manual'][$catIdx] ?? '')),
            'items'         => $items,
        ];
    }
    $rabData = [
        'penerimaan'  => ['items' => $penerimaanItems],
        'pengeluaran' => ['kategori' => $kategoriList],
    ];
    // [BARU] RAB yang diisi dari file Excel: simpan rujukan ke berkas asli + hasil pengecekan otomatis (ditampilkan di review)
    $sumberExcel = $this->rabExcelSumberDariPost($post);
    if ($sumberExcel) { $rabData['sumber'] = $sumberExcel; }
    $po->rab = json_encode($rabData, JSON_UNESCAPED_UNICODE);

    $jadwalAuto = $this->jadwalOtomatisDariOrder($this->getOrderDenganMitra((int) $po->order_id));
    $po->jadwal_mulai   = $jadwalAuto ? $jadwalAuto['mulai']   : ($post['jadwal_mulai'] ?: null);
    $po->jadwal_selesai = $jadwalAuto ? $jadwalAuto['selesai'] : ($post['jadwal_selesai'] ?: null);

$tahapNamaList    = $post['tahap_nama'] ?? [];
$kegiatanNamaAll  = $post['jadwal_kegiatan_nama'] ?? [];
$kegiatanTandaAll = $post['jadwal_kegiatan_tanda'] ?? [];
$kegiatanBagianAll = $post['jadwal_kegiatan_bagian'] ?? [];   // tempat tampil tiap kegiatan di jadwal yang terbagi beberapa bagian ("0,1")

$groups = [];
foreach ($tahapNamaList as $gIdx => $namaTahap) {
$kegiatanList = [];
$namaList = $kegiatanNamaAll[$gIdx] ?? [];
foreach ($namaList as $kIdx => $namaKeg) {
    if (trim($namaKeg) === '') continue;
    $itemKeg = [
        'nama'  => trim($namaKeg),
        'tanda' => array_map('strval', $kegiatanTandaAll[$gIdx][$kIdx] ?? []),
    ];
    $bagianKeg = array_values(array_unique(array_map('intval', array_filter(explode(',', (string) ($kegiatanBagianAll[$gIdx][$kIdx] ?? '')), 'strlen'))));
    if ($bagianKeg) { $itemKeg['bagian'] = $bagianKeg; }
    $kegiatanList[] = $itemKeg;
}
$groups[] = ['nama_tahap' => trim($namaTahap), 'kegiatan' => $kegiatanList];
}

// Pratinjau live / cetak live mengirim jadwal sebagai satu string JSON (jadwal_groups), bukan sebagai field tahap_nama[] dst.
// Tanpa pembacaan ini tabel jadwal di pratinjau kosong (cuma judul "JADWAL" yang muncul).
if (empty($groups) && isset($post['jadwal_groups']) && is_string($post['jadwal_groups']) && $post['jadwal_groups'] !== '') {
    $jg = json_decode($post['jadwal_groups'], true);
    if (is_array($jg)) {
        foreach ($jg as $g) {
            if (!is_array($g)) continue;
            $kegiatanList = [];
            foreach (($g['kegiatan'] ?? []) as $keg) {
                if (!is_array($keg) || trim((string) ($keg['nama'] ?? '')) === '') continue;
                $itemKeg = [
                    'nama'  => trim((string) $keg['nama']),
                    'tanda' => array_map('strval', is_array($keg['tanda'] ?? null) ? $keg['tanda'] : []),
                ];
                if (is_array($keg['bagian'] ?? null) && $keg['bagian']) { $itemKeg['bagian'] = array_values(array_unique(array_map('intval', $keg['bagian']))); }
                $kegiatanList[] = $itemKeg;
            }
            $groups[] = ['nama_tahap' => trim((string) ($g['nama_tahap'] ?? '')), 'kegiatan' => $kegiatanList];
        }
    }
}

$po->jadwal = json_encode([
'groups'     => $groups,
'keterangan' => trim((string) ($post['jadwal_keterangan'] ?? '')),
], JSON_UNESCAPED_UNICODE);

    // [FIX] PO yang udah lewat tahap validasi Tim Mitra (status 'disetujui_mitra')
    // atau udah final disetujui Keuangan (status 'disetujui') -- statusnya JANGAN
    // direset balik ke 'terkirim'/'draft' cuma gara-gara pembuat edit & kirim ulang
    // pas lagi revisi. Status cuma boleh maju lewat PoValidasiMitraController::validasi()
    // / PoReviewController::setujui(), dan cuma boleh mundur lewat PoReviewController::
    // bukaKembali(). Edit biasa (revisi) gak boleh ngubah tahapnya.
    $statusSaatIni = $isUpdate ? (string) ($po->status ?? '') : '';
    // [BARU] Saat revisi (review biasa / PPK BLU) PO yang sudah 'terkirim' tetap 'terkirim'.
    $sedangDirevisi = $isUpdate && class_exists('PoRevisiPpkController')
        && \PoRevisiPpkController::sedangDirevisi($this->db, (int) $po->id);
    if (!$sedangDirevisi && !in_array($statusSaatIni, ['disetujui_mitra', 'disetujui'], true)) {
        $po->status = ($post['aksi'] ?? '') === 'kirim' ? 'terkirim' : 'draft';
    }
}

    /**
     * GET /po-kegiatan -- Daftar PO dengan 5 tab (PO Masuk / Draft / Revisi /
     * Sedang Berjalan [+ kolom Posisi PO] / PO Aktif), filter bulan+tahun,
     * divisi dikunci buat non-superadmin, dan paginasi 10 baris/halaman.
     *
     * [BARU] Rework total sesuai permintaan: tab, filter periode, kunci
     * divisi per-role, toggle "tampilkan semua", dan paginasi.
     */
public function index($f3) {
    $this->requireAuth();
    $role = $this->getUserRole();
    // PJT Lingkungan dan Kepala Lab Lingkungan tidak ikut alur PO (review PO hanya Ketua Tim), jadi Daftar PO tidak dibuka untuk keduanya
    if ($this->isPjtLingkungan() || $this->isKepalaLabLingkungan()) {
        $this->setFlashError('Daftar PO tidak tersedia untuk peran ini.');
        $f3->reroute('/order');
        return;
    }
    $isSuperadmin = $role === 'superadmin';
    // Layanan non-OPTI yang dikunci untuk role layanan (Tim Kerja / Ketua Tim Sertifikasi, Tim Kerja Pengujian): halaman ini dibuka di layanan itu
    // secara bawaan, sama seperti Ketua Pelaksana / Ketua Tim OPTI yang dibuka di divisinya.
    // [BARU] Alur persetujuan PO Pengujian (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai): Ketua Tim Pengujian terkunci ke layanannya; Tim Mitra / PPK BLU / Kepala Balai
    // memakai tampilan yang sama saat membuka divisi Pengujian (?divisi=pengujian)
    $divReqPg = strtolower(trim((string) $f3->get('GET.divisi')));
    // Pendampingan Teknis: Tim Mitra / PPK BLU / Kepala Balai memverifikasi PO di halaman verifikasi masing-masing (tautan notifikasi layanan ini membawa mereka ke sana)
    if ($divReqPg === 'pendampingan_teknis' || $divReqPg === 'pendampingan' || $divReqPg === 'uji_profesiensi' || $divReqPg === 'uji-profisiensi' || $divReqPg === 'inspeksi') {   // Uji Profisiensi dan Inspeksi: sama dengan Pendampingan
        $qPn = ((int) $f3->get('GET.buka')) > 0 ? '?buka=' . (int) $f3->get('GET.buka') : '';
        if ($this->isTimMitra()) { $f3->reroute('/po-kegiatan/validasi-mitra' . $qPn); return; }
        if (in_array($role, ['ppk_blu', 'ppk', 'pejabat'], true)) { $f3->reroute('/po-ppk' . $qPn); return; }
        if ($role === 'kepala_balai') { $f3->reroute('/po-kabalai' . $qPn); return; }
    }
    $peranPg = '';
    if ($role === 'ketua_tim_pengujian' || ($role === 'ketua_tim' && strtolower((string) $this->getUserLayanan()) === 'pengujian')) { $peranPg = 'katim'; }
    elseif ($divReqPg === 'pengujian' || $divReqPg === 'sertifikasi') {   // Sertifikasi: alur sama dengan Pengujian (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai)
        if ($this->isTimMitra()) { $peranPg = 'mitra'; }
        elseif (in_array($role, ['ppk_blu', 'ppk', 'pejabat'], true)) { $peranPg = 'ppk'; }
        elseif ($role === 'kepala_balai') { $peranPg = 'kabalai'; }
    }
    $katimPg = $peranPg !== '';
    $layananTerkunci = ($role === 'tim_kerja_pengujian' || $peranPg === 'katim') ? 'pengujian' : ($this->isRoleSertifikasi() ? 'sertifikasi' : (($this->isTimPendampingan() || ($role === 'ketua_tim' && in_array(strtolower((string) $this->getUserLayanan()), ['pendampingan', 'pendampingan_teknis'], true))) ? 'pendampingan_teknis' : (($this->isTimKalibrasi() || ($role === 'ketua_tim' && strtolower((string) $this->getUserLayanan()) === 'kalibrasi')) ? 'kalibrasi' : (($this->isTimProfisiensi() || ($role === 'ketua_tim' && in_array(strtolower((string) $this->getUserLayanan()), ['profisiensi', 'uji_profesiensi', 'profesiensi'], true))) ? 'uji_profesiensi' : (($this->isTimInspeksi() || ($role === 'ketua_tim' && \petunjuk_operasional\PoPeranKatim::normal($this->getUserLayanan()) === 'inspeksi')) ? 'inspeksi' : '')))));
    $untukKatim = ($role === 'ketua_tim') && $layananTerkunci === '';
    // Ketua Tim / Tim Kerja Sertifikasi: PO Sertifikasi memakai alur yang sama dengan PO OPTI (Ketua Tim review -> Tim Mitra -> PPK BLU -> Kepala Balai)
    $katimSert = $this->isKetuaSertifikasi();
    $timSert = $this->isTimSertifikasi();
    $katimLay = $katimSert || $katimPg;   // Ketua Tim layanan (Sertifikasi / Pengujian) dan pihak alur Pengujian: tampilan ala Ketua Tim
    $katimUi = $untukKatim || $katimSert || $katimPg;   // tampilan tab & kartu ala Ketua Tim (Perlu Tindakan di awal, tanpa Draft / Revisi)
    // Layanan yang dipegang Ketua Tim ini, dibaca dari data pengguna (bukan tetap per layanan, lihat PoPeranKatim). Lebih dari satu = "Semua layanan saya" (gabungan) jadi tampilan bawaan.
    $layananSaya = $isSuperadmin ? [] : \petunjuk_operasional\PoPeranKatim::layananDipegang($this->db, $role, $this->getUserLayanan(), (int) $this->getUserId());
    $katimMulti = count($layananSaya) > 1;

    // --- Tab aktif ---
    // Tab: PO Masuk, Draft, Perlu Tindakan (khusus Ketua Tim / Superadmin: PO yang menunggu review / keputusan Ketua Tim),
    // Revisi, Sedang Berjalan (SEMUA PO yang sedang berjalan, termasuk yang direvisi; dengan kolom Posisi PO), PO Aktif.
    // Tab lama "Terkirim" / "Disetujui Mitra" dilebur ke Sedang Berjalan; tautan lama tetap jalan lewat alias di bawah.
    // Kunci tab 'disetujui' dipertahankan untuk tab PO Aktif supaya tautan lama tidak putus.
    $tabsValid = ['semua', 'perlu', 'masuk', 'draft', 'tindakan', 'tinjau', 'ajuan', 'revisi', 'berjalan', 'ttd', 'disetujui', 'selesai'];   // 'ajuan' = sub-tab Ajuan Perbaikan di Perlu Tindakan; 'selesai' = PO Selesai (order sudah diselesaikan Ketua Tim); 'semua' = gabungan semua tab yang tampil untuk peran ini; 'ttd' = disetujui PPK BLU, menunggu PO bertanda tangan
    $tab = strtolower(trim((string) $f3->get('GET.tab')));
    $aliasTab = ['terkirim' => 'berjalan', 'disetujui_mitra' => 'berjalan', 'review' => 'berjalan', 'aktif' => 'disetujui'];
    if (isset($aliasTab[$tab])) { $tab = $aliasTab[$tab]; }
    // Ketua Tim tidak menyusun PO: tab pertamanya Sedang Berjalan (PO yang menunggu review Anda)
    if (!in_array($tab, $tabsValid, true)) { $tab = ($role === 'ketua_tim') ? 'tindakan' : 'perlu'; }
    // 'perlu' = tab gabungan Perlu Tindakan (PO Masuk + Revisi + Menunggu Tanda Tangan) untuk pembuat PO; tampilan Ketua Tim tidak memakainya
    if ($katimUi && $tab === 'perlu') { $tab = 'tindakan'; }
    // Ketua Tim tidak punya tab Revisi (revisi PPK BLU yang perlu dikerjakan ada di Perlu Tindakan, yang sudah dikirim ke Sedang Berjalan): tautan lama ke tab itu dialihkan
    if ($untukKatim && $tab === 'revisi') { $tab = 'tindakan'; }
    // 'tinjau' = sub-tab Review di dalam Perlu Tindakan Ketua Tim OPTI (Perlu Tindakan = Review + Menunggu Tanda Tangan); peran lain tidak memakainya
    if (!$untukKatim && $tab === 'tinjau') { $tab = $katimUi ? 'tindakan' : 'perlu'; }
    // Sub-tab "Semua" di Perlu Tindakan Ketua Tim OPTI dikembalikan dan jadi tampilan bawaan: tab gabungan 'tindakan' = Review + Ajuan Perbaikan + Menunggu Tanda Tangan (+ PO Masuk kalau PIC)

    // --- Divisi: superadmin bebas pilih lewat ?divisi=, role lain (tim_kerja
    // / ketua_tim) dikunci ke divisi mereka sendiri -- parameter GET divisi
    // dari non-superadmin SENGAJA diabaikan biar gak bisa ngintip data
    // divisi lain cuma dengan ganti URL manual. ---
    // [UBAH] Filter Divisi jadi satu-satunya penentu untuk semua peran: tanpa ?divisi= otomatis ke divisi sendiri (non-superadmin) atau semua (superadmin).
    // Non-superadmin boleh memilih divisi / layanan lain, tapi hanya untuk DILIHAT (baris diberi hanya_lihat); semua tindakan tetap dijaga di sisi server
    // (PoReviewController dibatasi divisi / pelaksana), jadi mengganti URL tidak membuka hak ubah.
    $divisiTerkunci = $this->divisiPenggunaSaatIni();
    if (!in_array($divisiTerkunci, ['selulosa', 'lingkungan'], true)) { $divisiTerkunci = ''; }
    $divRaw = strtolower(trim((string) $f3->get('GET.divisi')));
    if ($divRaw === 'layanan_saya' && !$katimMulti) { $divRaw = ''; }   // opsi hanya ada untuk Ketua Tim yang memegang lebih dari satu layanan
    if ($divRaw === '' && $katimMulti) { $divRaw = 'layanan_saya'; }    // Ketua Tim multi-layanan: bawaan = semua layanan yang dipegangnya
    if ($divRaw === '' && !$isSuperadmin && $layananTerkunci !== '') { $divRaw = $layananTerkunci; }   // role layanan: bawaan ke layanannya sendiri
    $divisi = ($isSuperadmin || $divRaw !== '') ? $this->divisiDariRequest($f3) : $divisiTerkunci;
    $namaDivisiTampilan = $divisi === 'lingkungan' ? 'Lingkungan' : ($divisi === 'selulosa' ? 'Selulosa' : 'Semua Divisi');

    // [BARU] Superadmin: Daftar PO gabungan. "Semua Divisi" memuat PO OPTI + PO layanan lain (Sertifikasi, Pengujian, dst.);
    // memilih satu layanan non-OPTI hanya menampilkan PO layanan itu (PO OPTI disembunyikan).
    $labelLayananLain = [
        'sertifikasi' => 'Sertifikasi', 'pengujian' => 'Pengujian', 'kalibrasi' => 'Kalibrasi', 'pendampingan_teknis' => 'Pendampingan Teknis',
        'konsultansi' => 'Konsultansi', 'inspeksi' => 'Inspeksi', 'uji_profesiensi' => 'Uji Profisiensi',
    ];
    $modeSaya = $katimMulti && $divRaw === 'layanan_saya';
    $layananFilter = $modeSaya ? $layananSaya[0] : (isset($labelLayananLain[$divRaw]) ? $divRaw : '');   // mode "saya": PO OPTI disembunyikan seperti memilih satu layanan; tiap layanan yang dipegang diambil di bawah
    $gabung = $isSuperadmin ? !$divisi : (!$divisi && ($divRaw === 'semua' || $layananFilter !== ''));
    // Konsultansi masih digabung dengan OPTI Lingkungan (KonsultansiMode): PO Konsultansi ikut tampil di filter OPTI Lingkungan. Setelah berdiri sendiri, hanya tampil di filternya sendiri.
    $konsGabungLing = (!\KonsultansiMode::berdiriSendiri() && $divisi === 'lingkungan' && $layananFilter === '' && !$modeSaya);
    if ($konsGabungLing) { $gabung = true; }
    // draf divisi / layanan lain tidak ditampilkan untuk non-superadmin (draf belum dikirim, masih milik pembuatnya)
    // (role layanan boleh melihat draf layanannya sendiri; draf divisi / layanan lain tetap disembunyikan)
    $sembunyikanDrafLain = !$isSuperadmin && ($layananTerkunci === '' || $layananFilter !== $layananTerkunci || ($role === 'ketua_tim' && !in_array($layananTerkunci, ['pendampingan_teknis', 'inspeksi'], true)));   // Ketua Tim Kalibrasi tidak melihat draf (belum dikirim); Ketua Tim Pendampingan hanya melihat drafnya sendiri (disaring di PoDaftarPendampingan)
    // PO Konsultansi: penyusunnya (PIC PO Lingkungan/Selulosa saat digabung) melihat draf Konsultansi buatannya sendiri; daftar Konsultansi sudah membatasi draf hanya untuk pembuatnya
    if ($sembunyikanDrafLain && ($layananFilter === 'konsultansi' || $konsGabungLing) && \petunjuk_operasional\PoKonsultansiController::penyusunKonsultansi($role, $this->getUserLayanan(), $this->isPjtLingkungan())) { $sembunyikanDrafLain = false; }
    $bolehDrafDivisi = ($divisiTerkunci !== '') ? $divisiTerkunci : ($layananTerkunci !== '' ? 'tidak-ada' : '');
    if ($layananFilter !== '') {
        $namaDivisiTampilan = $modeSaya ? 'Semua layanan saya' : $labelLayananLain[$layananFilter];
        // "PO Masuk" hanya untuk order OPTI (Lingkungan & Selulosa). Superadmin dan Tim Kerja layanan membuka Draft dulu; Ketua Tim layanan membuka Sedang Berjalan.
        if (trim((string) $f3->get('GET.tab')) === '' || $tab === 'masuk' || $tab === 'selesai') { $tab = $katimLay ? 'tindakan' : (($isSuperadmin || $layananTerkunci !== '') ? ((!$isSuperadmin && (in_array($layananFilter, ['pengujian', 'sertifikasi', 'kalibrasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi', 'konsultansi'], true) || $role === 'ketua_tim')) ? 'perlu' : 'draft') : (($layananFilter === 'konsultansi' && !$katimUi) ? 'perlu' : 'berjalan')); }   // Tim Kerja layanan bertab ala OPTI: dibuka di Perlu Tindakan seperti Ketua Pelaksana OPTI
    }
    // Ketua Tim Sertifikasi tidak menyusun PO: tab PO Masuk / Draft / Revisi tidak ada, tautan lama dialihkan ke Perlu Tindakan
    if ($katimLay && in_array($tab, ['masuk', 'draft', 'revisi'], true)) { $tab = 'tindakan'; }
    // Sub-tab "Semua" di Perlu Tindakan dihapus (jumlahnya sudah ada di tombol Perlu Tindakan): tab gabungan 'perlu' dialihkan ke sub-tab pertamanya
    // Ketua Tim OPTI yang ditunjuk jadi PIC / Ketua Pelaksana PO (order_layanan.ketua_pelaksana_id = dirinya) ikut punya sub-tab PO Masuk di Perlu Tindakan:
    // isinya hanya order milik PIC-nya sendiri (belum ada PO + draf PO buatannya), aturannya sama seperti Ketua Pelaksana. Ketua Tim yang bukan PIC: tampilan tidak berubah.
    $idSayaKatim = (int) $this->getUserId();
    $katimPic = false;
    if ($untukKatim && $idSayaKatim > 0) {
        foreach ($this->safeQuery("SELECT 1 AS ada FROM order_layanan WHERE ketua_pelaksana_id = ? LIMIT 1", [1 => $idSayaKatim]) as $rPicK) { $katimPic = true; }
    }
    if ($untukKatim && ($tab === 'masuk' || $tab === 'draft') && !$katimPic) { $tab = 'tinjau'; }   // PO Masuk dan Draft hanya untuk Ketua Tim yang jadi PIC
    // Sub-tab Ajuan Perbaikan (PO Aktif yang diajukan perbaikan): Ketua Tim OPTI dan pembuat PO OPTI saja; tidak untuk PJT, Ketua Tim Sertifikasi, atau layanan lain
    $tampilFilterAjuan = false;   // filter "Semua / Ada ajuan" di dalam tab PO Aktif
    $tampilTabAjuan = false;   // Ajuan perbaikan TIDAK punya sub-tab di Perlu Tindakan lagi: PO-nya tetap di PO Aktif (tidak dobel), dicari lewat filter "Ada ajuan"
    if ($tab === 'ajuan' && !$tampilTabAjuan) { $tab = $untukKatim ? 'tinjau' : (($katimUi || $katimSert) ? 'tindakan' : 'perlu'); }
    // Sub-tab "Semua" di Perlu Tindakan pembuat PO dikembalikan dan jadi tampilan bawaan: tab gabungan 'perlu' = PO Masuk + Revisi + Ajuan Perbaikan + Menunggu Tanda Tangan

    // --- Filter bulan/tahun & toggle "Tampilkan Semua Data" ---
    // Default kalau togglenya belum pernah disentuh user (parameter
    // "semua" belum ada di URL): tab "PO Masuk" -> tampilkan semua (gak
    // ada histori bulanan yang jelas buat order yang belum/baru mau
    // dibikinin PO); tab lain (Terkirim/Disetujui Mitra/Disetujui
    // Keuangan) -> default kefilter bulan berjalan. Begitu user pencet
    // togglenya sendiri, pilihan itu yang dipakai & ikut kebawa pas
    // pindah tab/halaman (lewat link yang nyertain parameter semua=).
    // Filter periode "Tampilkan data berdasarkan": ?mode=bulan (bawaan, satu bulan) | rentang (dari_b/dari_t sampai sampai_b/sampai_t) | semua.
    // Tautan lama (?semua=1) tetap jalan sebagai mode semua.
    $modePeriode = strtolower(trim((string) $f3->get('GET.mode')));
    if (!in_array($modePeriode, ['bulan', 'rentang', 'semua'], true)) { $modePeriode = ((string) $f3->get('GET.semua') === '1') ? 'semua' : 'bulan'; }
    // Tab tugas (PO Masuk, Draft, Revisi, Perlu Tindakan) TIDAK PERNAH kena filter periode: PO yang masih jadi tugas tidak boleh hilang saat bulan berganti.
    $tabTugas = ['perlu', 'masuk', 'draft', 'revisi', 'tindakan', 'tinjau', 'ajuan', 'ttd'];
    // Perlu/tidaknya filter periode per tab (dipakai juga untuk angka di tiap tab, supaya angka tab = isi tab kalau diklik)
    $semuaUntukTab = function ($t) use ($modePeriode, $tabTugas) {
        if ($t === 'semua') { return true; }   // tab Semua memakai aturan tiap tab penyusunnya (lihat $tabGabungan), bukan satu aturan sendiri
        if (in_array($t, $tabTugas, true)) { return true; }
        return $modePeriode === 'semua';
    };
    $tampilkanSemua = $semuaUntukTab($tab);

    $bulanGet = (int) $f3->get('GET.bulan');
    $tahunGet = (int) $f3->get('GET.tahun');
    $bulan = ($bulanGet >= 1 && $bulanGet <= 12) ? $bulanGet : (int) date('n');
    $tahun = ($tahunGet >= 2000 && $tahunGet <= 2100) ? $tahunGet : (int) date('Y');

    // Rentang bulan (mode=rentang): dari awal bulan "dari" sampai akhir bulan "sampai"; kalau terbalik, otomatis ditukar
    $tahunSkr0 = (int) date('Y');
    $bacaBt = function ($kb, $kt, $bDef, $tDef) use ($f3) {
        $bb = (int) $f3->get('GET.' . $kb); $tt = (int) $f3->get('GET.' . $kt);
        return [($bb >= 1 && $bb <= 12) ? $bb : $bDef, ($tt >= 2000 && $tt <= 2100) ? $tt : $tDef];
    };
    list($rDariB, $rDariT) = $bacaBt('dari_b', 'dari_t', (int) date('n'), $tahunSkr0);
    list($rSampaiB, $rSampaiT) = $bacaBt('sampai_b', 'sampai_t', (int) date('n'), $tahunSkr0);
    if ($rDariT * 12 + $rDariB > $rSampaiT * 12 + $rSampaiB) { list($rDariB, $rDariT, $rSampaiB, $rSampaiT) = [$rSampaiB, $rSampaiT, $rDariB, $rDariT]; }
    $rAwal = sprintf('%04d-%02d-01', $rDariT, $rDariB);
    $rAkhir = ($rSampaiB === 12) ? sprintf('%04d-01-01', $rSampaiT + 1) : sprintf('%04d-%02d-01', $rSampaiT, $rSampaiB + 1);
    // Potongan SQL filter periode untuk satu kolom tanggal (satu bulan atau rentang bulan)
    $polaPeriode = function ($kol) use ($modePeriode, $bulan, $tahun, $rAwal, $rAkhir) {
        if ($modePeriode === 'rentang') { return "{$kol} IS NOT NULL AND {$kol} >= '{$rAwal}' AND {$kol} < '{$rAkhir}'"; }
        return "{$kol} IS NOT NULL AND MONTH({$kol}) = " . (int) $bulan . " AND YEAR({$kol}) = " . (int) $tahun;
    };

    $terapkanFilterBulan = !$tampilkanSemua;

    // Kolom tanggal acuan filter bulan, beda-beda per tab sesuai histori
    // status yang beneran tercatat di po_kegiatan/order_layanan.
    $kolomTanggalPerTab = [
        'semua'           => 'COALESCE(p.updated_at, p.created_at, o.ketua_pelaksana_at)',
        'perlu'           => 'p.updated_at',
        'masuk'           => 'o.ketua_pelaksana_at',
        'draft'           => 'COALESCE(p.updated_at, p.created_at)',
        'tindakan'        => 'p.updated_at',
        'tinjau'          => 'p.updated_at',
        'ajuan'           => 'p.updated_at',
        'revisi'          => 'p.updated_at',
        'berjalan'        => 'p.updated_at',
        'ttd'             => 'p.validasi_keuangan_at',
        'disetujui'       => 'p.validasi_keuangan_at',
        'selesai'         => 'p.validasi_keuangan_at',
    ];
    $kolomTanggal = $kolomTanggalPerTab[$tab];

    // Status efektif PO: verifikasi PPK BLU hanya mengisi validasi_keuangan_at (kolom status tidak berubah),
    // jadi PO yang sudah diverifikasi PPK BLU dihitung 'disetujui' (Final) walau status mentahnya masih terkirim / disetujui_mitra.
    $stEf = "(CASE WHEN p.id IS NULL THEN NULL WHEN p.validasi_keuangan_at IS NOT NULL OR p.status = 'disetujui' THEN 'disetujui' ELSE p.status END)";
    // Kolom opsional po_kegiatan (belum tentu ada di semua database): dicek dulu supaya query daftar tidak gagal.
    $kolomPo = [];
    foreach ($this->safeQuery("SELECT COLUMN_NAME AS nama FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'po_kegiatan'") as $rKol) {
        $kolomPo[strtolower((string) $rKol['nama'])] = true;
    }
    $kolomOpsi = function ($nama) use ($kolomPo) { return isset($kolomPo[$nama]) ? 'p.' . $nama : 'NULL'; };
    // PO Aktif = PO sudah disetujui PPK BLU. PO bertanda tangan sekarang opsional (hanya berkas pelengkap), jadi tidak lagi jadi syarat PO Aktif dan tab Menunggu Tanda Tangan kosong.
    // Filter periode PO Aktif memakai tanggal persetujuan PPK BLU.
    $sudahTtd = "1 = 1";
    $kolomTanggalPerTab['disetujui'] = 'p.validasi_keuangan_at'; $kolomTanggal = $kolomTanggalPerTab[$tab];
    // PO Selesai = order sudah diselesaikan Ketua Tim (Laporan Akhir selesai) atau sudah ditutup lewat BAST (status order 'selesai').
    // Kolom laporan_akhir_selesai_at dibuat OrderLayanan::ensureColumns; dicek dulu supaya query tidak gagal di database yang belum punya kolomnya.
    $adaLaporanAkhir = false;
    foreach ($this->safeQuery("SELECT COLUMN_NAME AS nama FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_layanan' AND COLUMN_NAME = 'laporan_akhir_selesai_at'") as $rLa) { $adaLaporanAkhir = true; }
    $kondOrdSelesai = $adaLaporanAkhir ? "(o.laporan_akhir_selesai_at IS NOT NULL OR COALESCE(o.status, '') = 'selesai')" : "(COALESCE(o.status, '') = 'selesai')";
    $kolomTanggalPerTab['selesai'] = $adaLaporanAkhir
        ? 'COALESCE(o.laporan_akhir_selesai_at, p.validasi_keuangan_at)'
        : 'p.validasi_keuangan_at';
    $kolomTanggal = $kolomTanggalPerTab[$tab];
    $exPpkStatus = $kolomOpsi('ppk_status');
    $exAjuanId = $kolomOpsi('ajuan_id');   // PO yang sedang diajukan perbaikan
    $exVerifHumas = $kolomOpsi('verifikasi_humas_at');
    // Jejak "sudah dibuka penerima" (sama dengan yang dipakai Daftar Review PO): dipakai untuk penanda baris belum dibaca
    $exBacaReview = $kolomOpsi('reviewed_at');
    $exBacaMinta = $kolomOpsi('minta_dibaca_at');
    $exBacaRevisi = $kolomOpsi('revisi_dibaca_at');
    $exBacaPpk = $kolomOpsi('ppk_dibaca_at');
    $exBacaHumas = $kolomOpsi('humas_dibaca_at');
    $exBacaMitra = $kolomOpsi('mitra_dibaca_at');
    $exDispHumas = $kolomOpsi('disposisi_humas_at');
    $exPpkStatusAt = $kolomOpsi('ppk_status_at');
    $exMintaDari = $kolomOpsi('minta_dari');   // 'kabalai' = revisi yang sedang berjalan diminta Kepala Balai (ditandai Revisi KBB)
    $exPicCad = $kolomOpsi('pic_cadangan_id');
    $exRondePpk = $kolomOpsi('ronde_ppk');
    $exDikirimAt = $kolomOpsi('dikirim_at');
    // PO bertanda tangan + kontrak (untuk posisi akhir: PO belum di TTD / PO sudah di TTD / PKS telah dibuat)
    $exPoTtd = $kolomOpsi('po_ttd_file');
    $exPoTtdAt = $kolomOpsi('po_ttd_at');
    $exPoTtdNama = $kolomOpsi('po_ttd_nama');
    $exKontrakAt = $kolomOpsi('kontrak_dibuat_at');
    $exKontrakNo = $kolomOpsi('kontrak_nomor');
    // PO yang sedang dalam putaran revisi (aturan sama dengan Tahap 8 di detail order):
    // Ketua Tim minta revisi, atau PPK BLU minta revisi (minta / dikerjakan Ketua Tim / dikerjakan Pelaksana / review hasil revisi).
    $kondisiRevisi = "(COALESCE(p.status_review, '') = 'perlu_revisi'"
        . (isset($kolomPo['ppk_status']) ? " OR (COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'ketupel_kerja', 'katim_review'))" : "")
        . ")";
    // Revisi PO baru (tanpa ajuan perbaikan). PO yang sedang diajukan perbaikan (ajuan_id terisi) tetap berstatus aktif karena PO versi lama masih berlaku,
    // jadi tidak keluar dari PO Aktif / Menunggu TTD / PO Selesai dan tidak masuk Sedang Berjalan. Pihak yang harus bertindak tetap melihatnya di Perlu Tindakan / Revisi.
    $kondisiRevisiBiasa = "(COALESCE(p.status_review, '') = 'perlu_revisi'"
        . (isset($kolomPo['ppk_status']) ? " OR (COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'ketupel_kerja', 'katim_review'))" : "")
        // Ajuan perbaikan PO yang masih berjalan (termasuk yang menunggu keputusan PPK BLU) ikut dianggap sedang direvisi: masuk Sedang Berjalan, bukan PO Aktif
        . (isset($kolomPo['ajuan_id']) ? " OR (COALESCE(p.status_review, '') = 'disetujui' AND p.ajuan_id IS NOT NULL)" : "")
        . ")";
    // PO yang sedang menunggu Ketua Tim (review PO / hasil revisi, keputusan & review revisi PPK BLU): tab "Perlu Tindakan" dan kotak "Perlu Tindakan" Ketua Tim.
    // Begitu Ketua Tim menindaklanjuti (setujui / minta revisi / putuskan), PO keluar dari tab ini tetapi tetap ada di "Sedang Berjalan".
    $kondisiKatim = "(({$stEf} = 'terkirim' AND COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi'))"
        . (isset($kolomPo['ppk_status']) ? " OR (COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'katim_review'))" : "") . ")";
    $kondisiTindakAktif = $kondisiKatim;
    $kondisiTabPerTab = [
        // PO Masuk = belum ada PO DAN syarat penerbitan sudah terpenuhi (DEAL + pembayaran mulai + SPM aktif, bukan sekadar draf SPM)
        'masuk'           => "(p.id IS NULL AND " . $this->sqlSyaratPoMasuk('o') . ")",
        'draft'           => "{$stEf} = 'draft'",
        'tindakan'        => $kondisiTindakAktif,
        'tinjau'          => $kondisiTindakAktif,   // hanya review / keputusan Ketua Tim (tanpa Menunggu Tanda Tangan)
        'revisi'          => "{$stEf} IN ('terkirim', 'disetujui_mitra', 'disetujui') AND {$kondisiRevisi}",
        // Sedang Berjalan = semua PO yang sudah dikirim dan belum aktif, termasuk yang sedang direvisi
        'berjalan'        => "({$stEf} IN ('terkirim', 'disetujui_mitra') OR ({$stEf} = 'disetujui' AND {$kondisiRevisiBiasa}))",
        // Menunggu TTD = sudah disetujui PPK BLU tetapi PO bertanda tangan belum di-upload; PO Aktif = PO bertanda tangan sudah di-upload
        'ttd'             => "{$stEf} = 'disetujui' AND NOT {$kondisiRevisiBiasa} AND NOT {$sudahTtd}",
        'disetujui'       => "{$stEf} = 'disetujui' AND NOT {$kondisiRevisiBiasa} AND {$sudahTtd} AND NOT {$kondOrdSelesai}",
        // PO Selesai = PO Aktif yang order-nya sudah diselesaikan Ketua Tim: pindah dari PO Aktif ke tab ini
        'selesai'         => "{$stEf} = 'disetujui' AND NOT {$kondisiRevisiBiasa} AND {$sudahTtd} AND {$kondOrdSelesai}",
    ];
    // Ketua Tim: PO yang masih menunggu tindakan Ketua Tim (termasuk revisi PPK BLU yang dikerjakan sendiri / masih draf) hanya muncul di Perlu Tindakan.
    // Baru setelah dikirim (ke PPK BLU, atau didisposisikan ke Ketua Pelaksana) PO pindah ke Sedang Berjalan, jadi tidak ada PO yang tampil dobel.
    if ($untukKatim) {
        $kondisiTabPerTab['berjalan'] = "(" . $kondisiTabPerTab['berjalan'] . ") AND NOT (" . $kondisiTindakAktif . ")";
        // Revisi yang masih draf di tangan Ketua Tim sudah tampil di Perlu Tindakan, jangan dobel di tab Draft
        $kondisiTabPerTab['draft'] = "{$stEf} = 'draft' AND NOT (" . $kondisiTindakAktif . ")";
    }
    // Ketua Tim (OPTI): PO yang sudah disetujui PPK BLU tetapi PO bertanda tangannya belum di-upload (Menunggu Tanda Tangan) juga tugas Ketua Tim,
    // jadi ikut masuk Perlu Tindakan (isi tab & angka badge). Tidak dobel dengan Sedang Berjalan / PO Aktif karena kondisinya saling lepas.
    if ($untukKatim) {
        $kondisiTabPerTab['tindakan'] = "((" . $kondisiTabPerTab['tindakan'] . ") OR (" . $kondisiTabPerTab['ttd'] . "))";
    }
    // Ketua Pelaksana (bukan Ketua Tim / Superadmin): tab Revisi hanya berisi revisi yang MEMANG harus dia kerjakan (perbaikan dari Ketua Tim, atau revisi PPK BLU
    // yang didisposisikan kepadanya). Begitu dikirim ke Ketua Tim (atau sedang di tangan Ketua Tim / PPK BLU) PO pindah ke Sedang Berjalan, tidak tampil dobel.
    if (!$isSuperadmin && !$untukKatim) {
        $kondisiRevisiSaya = "(COALESCE(p.status_review, '') = 'perlu_revisi'"
            . (isset($kolomPo['ppk_status']) ? " OR (COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') = 'ketupel_kerja')" : "")
            . ")";
        // Termasuk revisi yang tersimpan sebagai draf (belum dikirim): memang masih harus dikerjakan, jadi tetap di Revisi (bukan di tab Draft)
        $kondisiTabPerTab['revisi']   = "{$stEf} IN ('draft', 'terkirim', 'disetujui_mitra', 'disetujui') AND {$kondisiRevisiSaya}";
        $kondisiTabPerTab['draft']    = "{$stEf} = 'draft' AND NOT (COALESCE(" . $kondisiRevisiSaya . ", 0))";
        $kondisiTabPerTab['berjalan'] = "(" . $kondisiTabPerTab['berjalan'] . ") AND NOT (COALESCE(" . $kondisiRevisiSaya . ", 0))";
    }

    // Tim Kerja (Ketua Pelaksana): PO Masuk, Draft, dan Revisi HANYA berisi order yang ditunjuk Ketua Tim kepada dirinya sendiri (o.ketua_pelaksana_id).
    // Yang tidak ditunjuk tidak punya PO masuk / draft / revisi, tetapi tetap bisa melihat PO yang sedang berjalan dan PO aktif (tab Sedang Berjalan & PO Aktif tidak dibatasi).
    if ($role === 'tim_kerja') {
        $idSaya = (int) $this->getUserId();
        // Tab Revisi: selain order yang ia PIC-i, juga PO yang revisinya DIPEGANG dirinya sebagai PIC Cadangan (ditunjuk Ketua Tim yang jadi PIC order)
        $pemilikRevisi = isset($kolomPo['pic_cadangan_id'])
            ? "(o.ketua_pelaksana_id = " . $idSaya . " OR (p.pic_cadangan_id = " . $idSaya . " AND COALESCE(p.ppk_status, '') = 'ketupel_kerja'))"
            : "o.ketua_pelaksana_id = " . $idSaya;
        foreach (['masuk', 'draft', 'revisi'] as $kPribadi) {
            $kondisiTabPerTab[$kPribadi] = "(" . $kondisiTabPerTab[$kPribadi] . ") AND " . ($kPribadi === 'revisi' ? $pemilikRevisi : "o.ketua_pelaksana_id = " . $idSaya);
        }
    }

    // Ajuan perbaikan PO (PO Aktif yang diajukan perbaikan) punya sub-tab sendiri: dipisah dari Review (Ketua Tim) dan Revisi (pembuat PO), bukan digandakan.
    // Total di tombol Perlu Tindakan tetap sama, hanya dipecah. PO-nya tetap tampil juga di PO Aktif.
    $kAjuanAda = isset($kolomPo['ppk_status']) && isset($kolomPo['ajuan_id']);
    $kAjuanYa = $kAjuanAda ? 'p.ajuan_id IS NOT NULL' : '1 = 0';
    $kAjuanTdk = '1 = 1';   // ajuan perbaikan diperlakukan seperti revisi biasa: yang harus bertindak melihatnya di Perlu Tindakan / Revisi, pihak lain di Sedang Berjalan (bukan PO Aktif)
    // Ajuan perbaikan hanya tampil di PO Aktif (tidak dobel di Perlu Tindakan / Revisi), jadi semua tab tugas memakai aturan "bukan ajuan".
    if ($untukKatim) {
        $kondisiTabPerTab['ajuan'] = '1 = 0';
        $kondisiTabPerTab['tinjau'] = "(" . $kondisiTindakAktif . ") AND {$kAjuanTdk}";
        $kondisiTabPerTab['tindakan'] = "(((" . $kondisiTindakAktif . ") AND {$kAjuanTdk}) OR (" . $kondisiTabPerTab['ttd'] . "))";
    } elseif (!$katimUi) {
        $kondisiTabPerTab['ajuan'] = '1 = 0';
        $kondisiTabPerTab['revisi'] = "(" . $kondisiTabPerTab['revisi'] . ") AND {$kAjuanTdk}";
        $kondisiTabPerTab['tindakan'] = "(" . $kondisiTabPerTab['tindakan'] . ") AND {$kAjuanTdk}";
    } else {
        $kondisiTabPerTab['ajuan'] = '1 = 0';
    }
    // Ketua Tim yang jadi PIC: PO Masuk = order miliknya yang belum ada PO; Draft = draf PO buatannya (sub-tab sendiri, seperti Tim Kerja). Keduanya ikut dihitung di Perlu Tindakan (tidak dobel dengan tab lain).
    if ($untukKatim && $katimPic) {
        $kMasukSaya = "(" . $kondisiTabPerTab['masuk'] . ") AND o.ketua_pelaksana_id = " . $idSayaKatim;
        $kDrafSaya  = "{$stEf} = 'draft' AND o.ketua_pelaksana_id = " . $idSayaKatim;
        $kondisiTabPerTab['masuk'] = $kMasukSaya;
        $kondisiTabPerTab['draft'] = $kDrafSaya;
        $kondisiTabPerTab['tindakan'] = "((" . $kondisiTabPerTab['tindakan'] . ") OR (" . $kMasukSaya . ") OR (" . $kDrafSaya . "))";
    }

    // Tab gabungan "Perlu Tindakan" (pembuat PO): PO Masuk + Revisi + Menunggu Tanda Tangan, memakai aturan tiap tab apa adanya (sudah termasuk pembatasan Tim Kerja di atas).
    // Tab aslinya (?tab=masuk / revisi / ttd) tetap ada sebagai sub-tab di dalam Perlu Tindakan, jadi tautan lama tidak putus.
    $bagianPerlu = [];
    if ($layananFilter === '') { $bagianPerlu[] = '(' . $kondisiTabPerTab['masuk'] . ')'; }
    $bagianPerlu[] = '(' . $kondisiTabPerTab['revisi'] . ')';
    // Draft ikut di Perlu Tindakan > Semua (tab Draft tetap ada sebagai sub-tab); aturan draf divisi / layanan lain sama persis dengan tab Draft
    $kondDrafPerlu = '(' . $kondisiTabPerTab['draft'] . ')';
    if ($sembunyikanDrafLain && $bolehDrafDivisi !== '') { $kondDrafPerlu = '(' . $kondDrafPerlu . " AND o.jenis_layanan_opti = '" . $bolehDrafDivisi . "')"; }
    $bagianPerlu[] = $kondDrafPerlu;
    $bagianPerlu[] = '(' . $kondisiTabPerTab['ttd'] . ')';
    $kondisiTabPerTab['perlu'] = '(' . implode(' OR ', $bagianPerlu) . ')';

    // Tab "Semua": gabungan isi semua tab yang tampil untuk peran ini (aturan per tab di atas dipakai apa adanya, jadi tidak ada PO yang hilang / dobel).
    // Ketua Tim: Perlu Tindakan + Sedang Berjalan + PO Aktif. Pembuat: PO Masuk (OPTI) + Draft + Revisi + Sedang Berjalan + PO Aktif. Superadmin: semuanya.
    $tabGabungan = [];
    if (!$katimUi) {
        if ($layananFilter === '') { $tabGabungan[] = 'masuk'; }
        $tabGabungan[] = 'draft'; $tabGabungan[] = 'revisi';
    }
    if ($katimUi || $isSuperadmin) { $tabGabungan[] = 'tindakan'; }
    $tabGabungan[] = 'berjalan'; if (!$untukKatim) { $tabGabungan[] = 'ttd'; } $tabGabungan[] = 'disetujui'; $tabGabungan[] = 'selesai';   // Ketua Tim: TTD sudah ikut di Perlu Tindakan
    $bagianSemua = [];
    foreach ($tabGabungan as $kG) {
        $cG0 = $kondisiTabPerTab[$kG];
        // draf divisi / layanan lain tidak ditampilkan (sama seperti tab Draft)
        if ($kG === 'draft' && $sembunyikanDrafLain && $bolehDrafDivisi !== '') { $cG0 = "({$cG0}) AND o.jenis_layanan_opti = '" . $bolehDrafDivisi . "'"; }
        // aturan bulan sama persis dengan tab itu sendiri, supaya isi & angka Semua = jumlah tab-tab penyusunnya
        if (!$semuaUntukTab($kG)) {
            $kolG = $kolomTanggalPerTab[$kG];
            $cG0 = "({$cG0}) AND " . $polaPeriode($kolG);
        }
        $bagianSemua[] = "({$cG0})";
    }
    $kondisiTabPerTab['semua'] = '(' . implode(' OR ', $bagianSemua) . ')';

    // Filter tambahan per tab (hanya memperkecil isi tab; angka di tab & kotak tidak ikut berubah):
    //  - Sedang Berjalan: posisi PO (review Ketua Tim / Humas / Tim Mitra / PPK BLU)
    //  - Revisi: jenis revisi (Ketua Tim / PPK BLU)
    $posisiFilter = strtolower(trim((string) $f3->get('GET.posisi')));
    $jenisFilter = strtolower(trim((string) $f3->get('GET.jenis')));
    $kondisiPosisi = [
        'review' => "COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')",
        'revisi' => $kondisiRevisi,
        'humas'  => '1 = 0',   // Humas tidak memverifikasi lagi (hanya melihat)
        'mitra'  => "COALESCE(p.status_review, '') = 'disetujui' AND p.tervalidasi_mitra_at IS NULL AND NOT {$kondisiRevisi}",
        'ppk'    => "COALESCE(p.status_review, '') = 'disetujui' AND p.tervalidasi_mitra_at IS NOT NULL AND NOT {$kondisiRevisi}",
    ];
    // Revisi KBB = revisi PO yang diminta Kepala Balai (minta_dari = 'kabalai'); Revisi PPK BLU = revisi yang diminta PPK BLU (tidak berubah)
    $adaKbb = isset($kolomPo['minta_dari']) && isset($kolomPo['ppk_status']);
    $kbbSql = $adaKbb ? "(COALESCE(p.minta_dari, '') = 'kabalai'" . (isset($kolomPo['ajuan_id']) ? " AND p.ajuan_id IS NULL" : "") . ")" : "(1 = 0)";
    $bukanKbbSql = "(NOT " . $kbbSql . ")";
    // Tab Perlu Tindakan: jenis tindakan Ketua Tim
    $kondisiTindak = [
        'baru'    => "COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi', 'direvisi')",
        'revisi'  => "COALESCE(p.status_review, '') = 'direvisi'",
        'ppk'     => "COALESCE(p.status_review, '') = 'disetujui' AND {$kondisiRevisi} AND {$bukanKbbSql}",
        'kbb'     => "COALESCE(p.status_review, '') = 'disetujui' AND {$kondisiRevisi} AND {$kbbSql}",
        'review'  => "COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')",   // sub-tab Review: PO baru + hasil revisi (tanpa Revisi PPK BLU)
    ];
    $kondisiJenis = [
        'katim' => "COALESCE(p.status_review, '') = 'perlu_revisi'",
        'ppk'   => isset($kolomPo['ppk_status']) ? "COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'ketupel_kerja', 'katim_review') AND {$bukanKbbSql}" : "1 = 0",
        'kbb'   => isset($kolomPo['ppk_status']) ? "COALESCE(p.status_review, '') = 'disetujui' AND COALESCE(p.ppk_status, '') IN ('minta', 'katim_kerja', 'ketupel_kerja', 'katim_review') AND {$kbbSql}" : "1 = 0",
    ];
    $tindakFilter = strtolower(trim((string) $f3->get('GET.tindak')));
    if (!in_array($tab, ['tindakan', 'tinjau'], true) || !isset($kondisiTindak[$tindakFilter])) { $tindakFilter = ''; }
    if ($tab !== 'berjalan' || !isset($kondisiPosisi[$posisiFilter])) { $posisiFilter = ''; }
    if ($tab !== 'revisi' || !isset($kondisiJenis[$jenisFilter])) { $jenisFilter = ''; }
    // Filter tanda tangan (PO bertanda tangan sudah / belum diunggah): hanya tab PO Aktif dan PO Selesai
    $ttdFilter = strtolower(trim((string) $f3->get('GET.ttd')));
    if (!in_array($ttdFilter, ['ada', 'belum'], true)) { $ttdFilter = ''; }
    // Tab PO Aktif: filter kecil "Semua / Ada ajuan" (?ajuan=1 = hanya PO yang sedang diajukan perbaikan)
    $ajuanFilter = ($tab === 'disetujui' && $tampilFilterAjuan && $kAjuanAda && (string) $f3->get('GET.ajuan') === '1');

    // Judul kegiatan di daftar ini: PO Selulosa mengambil judul proposal (opti_proposal_riset.judul_proposal, proposal terbaru order itu);
    // kalau proposalnya belum ada / judulnya kosong, dipakai judul order. PO Lingkungan tetap memakai judul order.
    $sqlJudul = "CASE WHEN o.jenis_layanan_opti = 'selulosa'
                      THEN COALESCE(NULLIF(TRIM((SELECT pr_j.judul_proposal FROM opti_proposal_riset pr_j WHERE pr_j.order_id = o.id ORDER BY pr_j.id DESC LIMIT 1)), ''), o.judul_kegiatan)
                      ELSE o.judul_kegiatan END";

    $where = ($layananFilter !== '' ? "1 = 0 AND " : "") . "o.ketua_pelaksana_id IS NOT NULL AND " . $kondisiTabPerTab[$tab];
    if ($posisiFilter !== '') { $where .= " AND ({$kondisiPosisi[$posisiFilter]})"; }
    if ($jenisFilter !== '') { $where .= " AND ({$kondisiJenis[$jenisFilter]})"; }
    if ($tindakFilter !== '') { $where .= " AND ({$kondisiTindak[$tindakFilter]})"; }
    if ($ajuanFilter) { $where .= " AND p.ajuan_id IS NOT NULL"; }
    $params = [];
    $idx = 1;
    if ($divisi) {
        $where .= " AND o.jenis_layanan_opti = ?";
        $params[$idx++] = $divisi;
    }
    if ($sembunyikanDrafLain && $bolehDrafDivisi !== '' && $tab === 'draft') {
        $where .= " AND o.jenis_layanan_opti = ?";
        $params[$idx++] = $bolehDrafDivisi;
    }
    // Pencarian bebas (realtime dari kolom Cari)
    $q = trim((string) $f3->get('GET.q'));
    if (function_exists('mb_substr')) { $q = mb_substr($q, 0, 100); } else { $q = substr($q, 0, 100); }
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where .= " AND (o.nomor_order LIKE ? OR p.nomor_po LIKE ? OR c.nmcustomer LIKE ? OR {$sqlJudul} LIKE ?)";
        for ($k = 0; $k < 4; $k++) { $params[$idx++] = $like; }
    }
    if ($terapkanFilterBulan && !$ajuanFilter) {   // Ajuan Perbaikan (PO Aktif) dikunci: selalu tampil semua, tidak ikut filter periode
        $where .= " AND " . $polaPeriode($kolomTanggal);
    }

    // --- Total baris buat paginasi (10 data/halaman) ---
    $resCount = $this->safeQuery(
        "SELECT COUNT(*) AS c
         FROM order_layanan o
         JOIN tb_customer c ON o.id_customer = c.id_customer
         LEFT JOIN po_kegiatan p ON p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . "
         WHERE {$where}",
        $params
    );
    $totalBaris = (int) ($resCount[0]['c'] ?? 0);

    // [BARU] Gabungan: ambil juga PO layanan lain. Dari tiap sumber diambil N baris teratas (N = halaman x 10), lalu digabung & diurutkan.
    $perHalaman = 500;   // semua baris (maks. 500) dimuat sekali; 5 baris per halaman diatur table-pagination.js (data-page-size), footer paginasi server dihapus
    $lain = null;
    $uiLay = [];   // hasil layanan bertab ala OPTI (Sertifikasi, Pengujian), per slug
    if ($gabung) {
        $halamanDiminta = max(1, (int) $f3->get('GET.page'));
        $semuaPerTab = [];
        foreach (['draft', 'terkirim', 'disetujui_mitra', 'disetujui'] as $kT0) { $semuaPerTab[$kT0] = $semuaUntukTab($kT0); }
        $semuaPerTab['semua'] = $semuaUntukTab('semua');
        $semuaTabUi = [];
        foreach (['semua', 'draft', 'tindakan', 'revisi', 'berjalan', 'disetujui'] as $kT1) { $semuaTabUi[$kT1] = $semuaUntukTab($kT1); }
        $tabLain = ($tab === 'tinjau') ? 'tindakan' : (($tab === 'ajuan') ? 'revisi' : $tab);   // sub-tab Review Ketua Tim memakai aturan Perlu Tindakan untuk PO layanan lain
        // Konteks yang sama untuk semua kelas layanan (petunjuk_operasional\PoDaftarLayanan): tiap layanan mengambil datanya di kelasnya sendiri
        $ctxLayanan = [
            'tab' => $tab, 'tabLain' => $tabLain,
            'tabUi' => (($tab === 'ttd' || $tab === 'selesai') ? 'berjalan' : ($tab === 'perlu' ? 'revisi' : $tabLain)),
            'q' => $q, 'bulan' => $bulan, 'tahun' => $tahun, 'tampilkanSemua' => $tampilkanSemua,
            'limit' => min(500, $halamanDiminta * $perHalaman),
            'semuaPerTab' => $semuaPerTab, 'semuaTabUi' => $semuaTabUi,
            'sembunyiDraft' => $sembunyikanDrafLain,
            'rentang' => ($modePeriode === 'rentang') ? [$rAwal, $rAkhir] : null,   // filter rentang bulan juga berlaku untuk PO layanan lain
            'layananFilter' => $layananFilter, 'layananTerkunci' => $layananTerkunci,
            'isSuperadmin' => $isSuperadmin, 'role' => $role, 'peranPg' => $peranPg, 'katimSert' => $katimSert, 'timSert' => $timSert,
            'posisi' => $posisiFilter, 'jenis' => $jenisFilter, 'tindak' => $tindakFilter,
        ];
        // Perlu Tindakan > Semua juga memuat Draft: untuk PO layanan lain, baris draf diambil dengan aturan tab Draft layanan itu lalu digabung (tanpa dobel)
        $gabungDrafPerlu = function ($objL, array $hL) use ($tab, $ctxLayanan) {
            if ($tab !== 'perlu') { return $hL; }
            $hD = $objL->ambil(array_merge($ctxLayanan, ['tab' => 'draft', 'tabLain' => 'draft', 'tabUi' => 'draft']));
            $ada = [];
            foreach ($hL['rows'] as $rr) { $ada[(string) ($rr['layanan'] ?? '') . '#' . (string) ($rr['id'] ?? ($rr['po_id'] ?? ''))] = 1; }
            foreach ($hD['rows'] as $rr) {
                $kk = (string) ($rr['layanan'] ?? '') . '#' . (string) ($rr['id'] ?? ($rr['po_id'] ?? ''));
                if (isset($ada[$kk])) { continue; }
                $ada[$kk] = 1; $hL['rows'][] = $rr; $hL['total'] = (int) $hL['total'] + 1;
            }
            return $hL;
        };
        $nolL = ['draft' => 0, 'terkirim' => 0, 'disetujui_mitra' => 0, 'disetujui' => 0];
        $lain = ['total' => 0, 'rows' => [], 'counts' => $nolL + ['semua' => 0], 'counts_semua' => $nolL, 'peringatan' => ''];
        // Mode "Semua layanan saya": hanya layanan yang dipegang Ketua Tim ini; tiap layanan memakai filternya sendiri
        $melayaniF = function ($o) use ($modeSaya, $layananSaya, $layananFilter, $konsGabungLing) { if ($konsGabungLing) { return $o->slug() === 'konsultansi'; } return $modeSaya ? in_array($o->slug(), $layananSaya, true) : $o->melayani($layananFilter); };
        $ctxUntuk = function ($o) use ($modeSaya, $ctxLayanan) { return $modeSaya ? array_merge($ctxLayanan, ['layananFilter' => $o->slug()]) : $ctxLayanan; };
        // 1) layanan bertab status umum (Kalibrasi, Pendampingan Teknis, Uji Profisiensi, Inspeksi, lainnya)
        foreach (array_keys(\petunjuk_operasional\PoDaftarLayanan::peta()) as $slugL) {
            $objL = \petunjuk_operasional\PoDaftarLayanan::untuk($slugL);
            if ($objL->modeUi() || !$melayaniF($objL)) { continue; }
            $objL->filterTtd = $ttdFilter;   // dipakai untuk angka tab (baris disaring di bawah)
            $hL = $objL->ambil($ctxUntuk($objL));
            $hL = $gabungDrafPerlu($objL, $hL);
            $lain['total'] = (int) $lain['total'] + (int) $hL['total'];
            $lain['rows'] = array_merge($lain['rows'], $hL['rows']);
            foreach (['counts', 'counts_semua'] as $kC) {
                foreach ($hL[$kC] as $kSt => $nSt) { $lain[$kC][$kSt] = (int) ($lain[$kC][$kSt] ?? 0) + (int) $nSt; }
            }
            foreach (['perlu_alur', 'perlu_alur_semua'] as $kX) { if (isset($hL[$kX])) { $lain[$kX] = (int) ($lain[$kX] ?? 0) + (int) $hL[$kX]; } }   // PO Kalibrasi yang menunggu tindakan (alur persetujuan)
            if ($lain['peringatan'] === '' && !empty($hL['peringatan'])) { $lain['peringatan'] = $hL['peringatan']; }
        }
        if ($posisiFilter !== '' || $jenisFilter !== '' || $tindakFilter !== '') { $lain['total'] = 0; $lain['rows'] = []; }   // PO layanan lain tidak punya posisi / jenis revisi
        if ($sembunyikanDrafLain) {
            if ($tab === 'draft') { $lain['total'] = 0; $lain['rows'] = []; }
            $lain['counts']['draft'] = 0; $lain['counts_semua']['draft'] = 0;   // angka 'semua' sudah tanpa draf (parameter $tanpaDraft)
        }
        // 2) layanan bertab ala PO OPTI (Sertifikasi, Pengujian): tab Perlu Tindakan / Revisi / Sedang Berjalan / PO Aktif + kolom Posisi / Keterangan
        foreach (array_keys(\petunjuk_operasional\PoDaftarLayanan::peta()) as $slugL) {
            $objL = \petunjuk_operasional\PoDaftarLayanan::untuk($slugL);
            if (!$objL->modeUi() || !$melayaniF($objL) || !$objL->bolehTampil($ctxUntuk($objL))) { continue; }
            $objL->filterTtd = $ttdFilter;   // dipakai untuk angka tab (baris disaring di bawah)
            $hL = $objL->ambil($ctxUntuk($objL));
            $hL = $gabungDrafPerlu($objL, $hL);
            $lain['total'] = (int) $lain['total'] + (int) $hL['total'];
            $lain['rows'] = array_merge($lain['rows'], $hL['rows']);
            if ($lain['peringatan'] === '' && !empty($hL['peringatan'])) { $lain['peringatan'] = $hL['peringatan']; }
            $uiLay[$slugL] = $hL;
        }
        if ($tab === 'ttd' || $tab === 'selesai' || $tab === 'ajuan' || $ajuanFilter) { $lain['total'] = 0; $lain['rows'] = []; }   // PO layanan lain / Sertifikasi tidak punya tahap TTD ini, dan tidak punya Laporan Akhir (PO Selesai)
        $totalBaris += (int) $lain['total'];
    }

    $totalHalaman = max(1, (int) ceil($totalBaris / $perHalaman));
    $halamanSaatIni = max(1, (int) $f3->get('GET.page'));
    if ($halamanSaatIni > $totalHalaman) { $halamanSaatIni = $totalHalaman; }
    $offset = ($halamanSaatIni - 1) * $perHalaman;

    // Tab Semua: urut order TERBARU di atas (sama seperti Daftar Order, nomor urut order); tab lain tetap menurut tanggal tabnya
    $sqlSortTs = ($tab === 'semua') ? "LPAD(CAST(o.id AS CHAR), 12, '0')" : "CAST(COALESCE({$kolomTanggal}, p.created_at, o.ketua_pelaksana_at) AS DATETIME)";
    $sqlUrut   = ($tab === 'semua') ? "o.id DESC" : "COALESCE({$kolomTanggal}, p.created_at, o.ketua_pelaksana_at) DESC, o.id DESC";
    $sql = "SELECT p.id AS po_id, p.nomor_po, {$stEf} AS po_status, p.created_at AS po_created_at,
                   o.id AS order_id, o.nomor_order, {$sqlJudul} AS judul_kegiatan, o.jenis_layanan_opti, o.status_tinjauan,
                   o.ketua_pelaksana_id, o.ketua_pelaksana_at, o.id_surat_masuk, o.status_keuangan,
                   (CASE WHEN {$kondOrdSelesai} THEN 1 ELSE 0 END) AS order_selesai,
                   p.status_review, {$exPpkStatus} AS ppk_status, {$exPicCad} AS pic_cadangan_id, {$exAjuanId} AS ajuan_id, {$exVerifHumas} AS verif_humas_at,
                   {$exPoTtd} AS po_ttd_file, {$exPoTtdNama} AS po_ttd_nama, {$exPoTtdAt} AS po_ttd_at, {$exKontrakAt} AS kontrak_dibuat_at, {$exKontrakNo} AS kontrak_nomor,
                   {$exBacaReview} AS baca_review, {$exBacaMinta} AS baca_minta, {$exBacaRevisi} AS baca_revisi, {$exBacaPpk} AS baca_ppk, {$exBacaHumas} AS baca_humas, {$exBacaMitra} AS baca_mitra, {$exDispHumas} AS disp_humas_at, {$exPpkStatusAt} AS ppk_status_at_x, {$exMintaDari} AS minta_dari_x, {$exRondePpk} AS ronde_ppk_x, {$exDikirimAt} AS po_dikirim_at,
                   p.tervalidasi_mitra_at AS verif_mitra_at, p.validasi_keuangan_at AS validasi_ppk_at, u_pic.nama_user AS nama_pembuat,
                   c.nmcustomer AS nama_mitra, c.pt_cv,
                   sp.id AS sp_id, sp.surat_kesanggupan_bayar, sp.nominal_penawaran, o.estimasi_biaya,
                   (SELECT id FROM opti_proposal_riset pr WHERE pr.order_id = o.id ORDER BY pr.id DESC LIMIT 1) AS proposal_id,
                   COALESCE((SELECT MAX(pb.is_kesanggupan_bayar) FROM opti_pembayaran pb WHERE pb.order_id = o.id), 0) AS punya_kesanggupan_bayar,
                   (SELECT MAX(COALESCE(pb.created_at, pb.tanggal_bayar)) FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.is_kesanggupan_bayar = 1) AS tanggal_surat_kesanggupan,
                   (SELECT MAX(pb.tanggal_bayar) FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.status_verifikasi = 'terverifikasi' AND (pb.is_kesanggupan_bayar = 0 OR pb.is_kesanggupan_bayar IS NULL)) AS tanggal_bayar_terakhir,
                   {$sqlSortTs} AS sort_ts
            FROM order_layanan o
            JOIN tb_customer c ON o.id_customer = c.id_customer
            LEFT JOIN po_kegiatan p ON p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . "
            LEFT JOIN tb_surat_penawaran sp ON sp.order_id = o.id AND sp.status_respon_klien = 'deal'
            LEFT JOIN tb_arsipuser u_pic ON u_pic.id_user = o.ketua_pelaksana_id
            WHERE {$where}
            ORDER BY {$sqlUrut}
            LIMIT " . ($gabung ? (int) min(500, $halamanSaatIni * $perHalaman) : (int) $perHalaman) . " OFFSET " . ($gabung ? 0 : (int) $offset);

$daftarPo = $this->safeQuery($sql, $params);

    // [dipertahankan dari versi lama] Riwayat Bukti Pembayaran per-termin buat
    // modal "Lihat File" -- diambil cuma buat baris yang lagi tampil di
    // halaman ini (maks 10), dikelompokin per order_id di PHP (bukan JOIN
    // langsung, soalnya 1 order bisa punya banyak termin). Baris
    // is_kesanggupan_bayar=1 (termin_ke=0, jumlah=0, tanpa bukti) sengaja
    // DIKELUARIN dari sini -- itu bukan termin pembayaran beneran, cuma
    // penanda "pakai Surat Kesanggupan Bayar", jadi ditampilin terpisah di
    // bawah.
    $orderIdUnik = array_values(array_unique(array_map(function ($r) {
        return (int) $r['order_id'];
    }, $daftarPo)));

    $pembayaranByOrder = [];
    if (!empty($orderIdUnik)) {
        $placeholder = implode(',', array_fill(0, count($orderIdUnik), '?'));
        $rowsBayar = $this->safeQuery(
            "SELECT id, order_id, termin_ke, tanggal_bayar, jumlah, keterangan, bukti_bayar, status_verifikasi
             FROM opti_pembayaran
             WHERE order_id IN ($placeholder) AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL)
             ORDER BY termin_ke ASC",
            $orderIdUnik
        );
        foreach ($rowsBayar as $rb) {
            $pembayaranByOrder[(int) $rb['order_id']][] = $rb;
        }
    }
    foreach ($daftarPo as $i => &$p) {
        $p['no_urut'] = $offset + $i + 1;
        $p['daftar_pembayaran'] = $pembayaranByOrder[(int) $p['order_id']] ?? [];

        // Data modal "Berkas" -- disamakan dengan "Lihat file" di Daftar Review PO / Validasi PO Mitra:
        // nilai kontrak (penawaran deal, fallback estimasi biaya), total terbayar (hanya yang terverifikasi),
        // Surat Kesanggupan Bayar, dan bukti pembayaran per termin lengkap dengan statusnya.
        $nilai = !empty($p['nominal_penawaran']) ? (float) $p['nominal_penawaran'] : (float) ($p['estimasi_biaya'] ?? 0);
        $terbayar = 0;
        foreach ($p['daftar_pembayaran'] as &$bayar) {
            if (($bayar['status_verifikasi'] ?? '') === 'terverifikasi') { $terbayar += (float) $bayar['jumlah']; }
            $bayar['jumlah_fmt']   = $this->formatRupiahBerkas($bayar['jumlah']);
            $bayar['tanggal_fmt']  = $this->formatTanggalBerkas($bayar['tanggal_bayar']);
            $bayar['bukti_url']    = !empty($bayar['bukti_bayar']) ? ($f3->get('BASE') . '/pembayaran/bukti/' . $this->buatTokenBukti((int) $bayar['id'])) : '';
            $st = $bayar['status_verifikasi'] ?? '';
            $bayar['status_label'] = ($st === 'terverifikasi') ? 'Terverifikasi' : (($st === 'ditolak') ? 'Ditolak' : 'Menunggu');
            $bayar['status_kelas'] = ($st === 'terverifikasi') ? 'emerald' : (($st === 'ditolak') ? 'rose' : 'amber');
        }
        unset($bayar);
        $p['nilai_fmt']        = $this->formatRupiahBerkas($nilai);
        $p['terbayar_fmt']     = $this->formatRupiahBerkas($terbayar);
        $p['kontrak_lunas']    = ($nilai > 0 && $terbayar >= $nilai);
        $p['kesanggupan_url']  = !empty($p['surat_kesanggupan_bayar']) ? ($f3->get('BASE') . '/penawaran/surat-kesanggupan/' . (int) $p['order_id']) : '';
    }
    unset($p);

    // [dipertahankan dari versi lama] Label+tanggal yang ditampilin di modal
    // "Berkas Terkait": kalo order-nya udah beneran lunas (status_keuangan=
    // 'lunas' & ada tanggal pembayaran riil yang terverifikasi) -> "Tanggal
    // Bayar" pake tanggal pembayaran terakhir; kalo belum lunas tapi pakai
    // Surat Kesanggupan Bayar -> "Tanggal Surat Kesanggupan" pake tanggal
    // baris opti_pembayaran (is_kesanggupan_bayar=1) itu dicatat, alias
    // tanggal surat itu diunggah.
    foreach ($daftarPo as &$p) {
        $sudahLunas = ($p['status_keuangan'] ?? '') === 'lunas' && !empty($p['tanggal_bayar_terakhir']);
        $p['sudah_lunas'] = $sudahLunas;
        $p['label_tanggal_pembayaran'] = null;
        $p['tanggal_pembayaran_ditampilkan'] = null;

        if ($sudahLunas) {
            $p['label_tanggal_pembayaran'] = 'Tanggal Bayar';
            $p['tanggal_pembayaran_ditampilkan'] = $p['tanggal_bayar_terakhir'];
        } elseif (!empty($p['punya_kesanggupan_bayar']) && !empty($p['tanggal_surat_kesanggupan'])) {
            $p['label_tanggal_pembayaran'] = 'Tanggal Surat Kesanggupan';
            $p['tanggal_pembayaran_ditampilkan'] = $p['tanggal_surat_kesanggupan'];
        }
    }
    unset($p);

    // Posisi PO di rantai Disusun -> Review Ketua Tim -> Humas -> Tim Mitra -> PPK BLU -> PO Aktif (aturan sama dengan Tahap 8 detail order).
    // Hanya MEMBACA kolom yang sudah ada; tidak mengubah alur review/verifikasi.
    $adaWaktu = function ($v) { $v = trim((string) $v); return $v !== '' && strpos($v, '0000') !== 0; };
    // PO Aktif: tandai yang masih menunggu PO bertanda tangan (Ketua Tim) atau kontrak (Humas). Kolom dibuat otomatis oleh PoSchema; dicek dulu supaya query tidak gagal.
    $infoTtd = [];
    if (isset($kolomPo['po_ttd_file'])) {
        $idsAktif = [];
        foreach ($daftarPo as $pAktif) {
            if (!empty($pAktif['po_id']) && (string) ($pAktif['po_status'] ?? '') === 'disetujui') { $idsAktif[] = (int) $pAktif['po_id']; }
        }
        if ($idsAktif) {
            $kolKontrak = isset($kolomPo['kontrak_dibuat_at']) ? 'kontrak_dibuat_at' : 'NULL';
            foreach ($this->safeQuery('SELECT id, po_ttd_file, ' . $kolKontrak . ' AS kontrak_at FROM po_kegiatan WHERE id IN (' . implode(',', $idsAktif) . ')') as $rTtd) {
                $infoTtd[(int) $rTtd['id']] = $rTtd;
            }
        }
    }
    foreach ($daftarPo as &$pPos) {
        $pos = ['aktif_ket' => '', 'po_revisi' => false, 'status_revisi' => false, 'posisi_teks' => '', 'posisi_pemegang' => '', 'posisi_kelas' => '', 'panel_jenis' => '', 'panel_label' => '', 'panel_w' => '3.6em', 'belum_dibaca' => false, 'baca_teks' => '', 'baca_status' => '', 'po_dikirim_at' => '', 'aksi_mode' => 'modal', 'lihat_n' => '1', 'hanya_lihat' => false, 'url_edit' => ''];
        $stPo = (string) ($pPos['po_status'] ?? '');
        if (!empty($pPos['po_id']) && in_array($stPo, ['terkirim', 'disetujui_mitra', 'disetujui'], true)) {
            $sr = (string) ($pPos['status_review'] ?? '');
            $ps = (string) ($pPos['ppk_status'] ?? '');
            $mk = ((string) ($pPos['minta_dari_x'] ?? '') === 'kabalai');   // revisi permintaan Kepala Balai (KBB)
            // $panel = jenis panel slide yang sama dengan Tahap 8 detail order ('review' = Daftar Review PO, 'revisi' = Revisi PPK BLU); $label = teks tombol
            // $baca = kolom jejak baca penerima langkah ini (baca_review / baca_minta / baca_revisi / baca_ppk); kosong = belum dibuka -> baris ditandai "belum dibaca" untuk penerimanya
            $kolAsli = ['baca_review' => 'reviewed_at', 'baca_minta' => 'minta_dibaca_at', 'baca_revisi' => 'revisi_dibaca_at', 'baca_ppk' => 'ppk_dibaca_at', 'baca_humas' => 'humas_dibaca_at', 'baca_mitra' => 'mitra_dibaca_at'];
            $set = function ($teks, $pemegang, $kelas, $rev = false, $panel = '', $label = '', $baca = '') use ($role, $isSuperadmin, $pPos, $kolomPo, $kolAsli, $adaWaktu) {
                $bisa = false;
                if ($panel !== '') {
                    $bisa = ($isSuperadmin || ($pemegang === 'Ketua Tim' ? $role === 'ketua_tim' : $role !== 'ketua_tim'));
                }
                $belum = $bisa && $baca !== '' && isset($kolomPo[$kolAsli[$baca]]) && !$adaWaktu($pPos[$baca] ?? '');
                return ['po_revisi' => $rev, 'posisi_teks' => $teks, 'posisi_pemegang' => $pemegang, 'posisi_kelas' => $kelas,
                        'panel_jenis' => $bisa ? $panel : '', 'panel_label' => $label, 'panel_w' => (string) round(max(2.4, mb_strlen((string) $label) * 0.6), 1) . 'em', 'belum_dibaca' => $belum];
            };
            if ($sr === 'disetujui') {
                if (!empty($pPos['ajuan_id'])) {
                    // Ajuan perbaikan PO (PO sudah Aktif, PO versi lama tetap berlaku): tahapnya diberi awalan "Ajuan" supaya tidak tertukar dengan revisi PO baru
                    if ($ps === 'minta') { $pos = $set('PPK BLU meminta revisi ajuan perbaikan', 'Ketua Tim', 'rose', true, 'revisi', 'Review', 'baca_ppk'); }
                    elseif ($ps === 'katim_kerja') { $pos = $set('Ajuan perbaikan dikerjakan', 'Ketua Tim', 'rose', true, 'revisi', 'Buka'); }
                    elseif ($ps === 'ketupel_kerja') { $pos = $set('Ajuan perbaikan dikerjakan', 'Ketua Pelaksana', 'rose', true, 'revisi', 'Buka', 'baca_ppk'); }
                    elseif ($ps === 'katim_review') { $pos = $set('Review hasil revisi ajuan perbaikan', 'Ketua Tim', 'rose', true, 'revisi', 'Review', 'baca_ppk'); }
                    else { $pos = $set('Ajuan menunggu keputusan PPK BLU', 'PPK BLU', 'blue'); }
                }
                elseif ($ps === 'minta') { $pos = $set($mk ? 'Kepala Balai meminta revisi' : 'PPK BLU meminta revisi', 'Ketua Tim', 'rose', true, 'revisi', 'Review', 'baca_ppk'); }
                elseif ($ps === 'katim_kerja') { $pos = $set($mk ? 'Revisi Kepala Balai dikerjakan' : 'Revisi PPK BLU dikerjakan', 'Ketua Tim', 'rose', true, 'revisi', 'Buka'); }
                elseif ($ps === 'ketupel_kerja') { $pos = $set($mk ? 'Revisi Kepala Balai dikerjakan' : 'Revisi PPK BLU dikerjakan', 'Ketua Pelaksana', 'rose', true, 'revisi', 'Buka', 'baca_ppk'); }
                elseif ($ps === 'katim_review') { $pos = $set($mk ? 'Review hasil revisi Kepala Balai' : 'Review hasil revisi PPK BLU', 'Ketua Tim', 'rose', true, 'revisi', 'Review', 'baca_ppk'); }
                elseif ($ps === 'kabalai' && !$adaWaktu($pPos['validasi_ppk_at'] ?? '')) { $pos = $set('Verifikasi Kepala Balai', 'Kepala Balai', 'blue', false, '', '', 'baca_ppk'); }   // sudah diverifikasi PPK BLU, menunggu Kepala Balai (PO belum Aktif)
                elseif ($adaWaktu($pPos['validasi_ppk_at'] ?? '')) {
                    // PO sudah aktif: posisi akhir mengikuti TTD dan kontrak (sama dengan Tahap 8 detail order)
                    if (!empty($pPos['order_selesai'])) { $pos = $set('PO Selesai', 'Order telah selesai', 'emerald'); }   // order sudah diselesaikan Ketua Tim
                    elseif ($adaWaktu($pPos['kontrak_dibuat_at'] ?? '')) { $pos = $set('PO Aktif', 'PKS telah dibuat', 'emerald'); }
                    elseif (trim((string) ($pPos['po_ttd_file'] ?? '')) !== '' || $adaWaktu($pPos['po_ttd_at'] ?? '')) { $pos = $set('PO Aktif', 'PO sudah ditandatangani', 'emerald'); }
                    else { $pos = $set('PO Aktif', 'Menunggu PKS', 'emerald'); }   // disetujui PPK BLU = PO Aktif; PO bertanda tangan opsional
                }
                elseif ($adaWaktu($pPos['verif_mitra_at'] ?? '')) { $pos = $set('Verifikasi PPK BLU', 'PPK BLU', 'blue'); }
                else { $pos = $set('Verifikasi Tim Mitra', 'Tim Mitra', 'blue'); }
            } elseif ($sr === 'perlu_revisi') {
                $pos = $set('Perlu revisi PO', 'Ketua Pelaksana', 'rose', true, 'review', 'Buka', 'baca_minta');
            } elseif ($sr === 'direvisi') {
                $pos = $set('Revisi menunggu review', 'Ketua Tim', 'amber', false, 'review', 'Review', 'baca_revisi');
            } else {
                $pos = $set('Review Ketua Tim', 'Ketua Tim', 'amber', false, 'review', 'Review', 'baca_review');
            }
        }
        // Status PO yang ditampilkan: "Revisi" hanya bila revisinya sedang di meja peran yang melihat daftar ini (Ketua Tim: revisi PPK BLU / hasil revisi menunggu review;
        // Ketua Pelaksana: perbaikan yang harus dia kerjakan). Begitu dioper ke pihak lain (didisposisikan, dikirim ke Ketua Tim / PPK BLU) statusnya Sedang Berjalan.
        $revisiBerjalan = !empty($pos['po_revisi']) || ((string) ($pPos['status_review'] ?? '') === 'direvisi' && $pos['posisi_teks'] !== '');
        if ($revisiBerjalan) {
            if ($isSuperadmin) { $pos['status_revisi'] = true; }
            elseif ($role === 'ketua_tim') { $pos['status_revisi'] = ($pos['posisi_pemegang'] === 'Ketua Tim'); }
            else { $pos['status_revisi'] = ($pos['posisi_pemegang'] === 'Ketua Pelaksana'); }
        }
        // Keterangan "dibuka / belum dibuka" penerima di langkah yang sedang berjalan (aturan sama dengan Tahap 8 detail order)
        $pos['baca_teks'] = ''; $pos['baca_status'] = '';
        if ($pos['posisi_teks'] !== '' && !in_array($pos['posisi_teks'], ['PO Aktif', 'PO Selesai', 'Menunggu Tanda Tangan'], true)) {
            $sr2 = (string) ($pPos['status_review'] ?? ''); $ps2 = (string) ($pPos['ppk_status'] ?? '');
            $b = null;   // [kolom jejak baca, penerima, kolom waktu masuk (baca sebelum itu tidak dihitung)]
            if ($sr2 === 'disetujui') {
                if ($ps2 === 'minta' || $ps2 === 'katim_review') { $b = ['baca_ppk', 'Ketua Tim', '']; }
                elseif ($ps2 === 'ketupel_kerja') { $b = ['baca_ppk', 'Ketua Pelaksana', '']; }
                elseif ($ps2 === 'katim_kerja') { $b = null; }
                elseif ($ps2 === 'kabalai') { $b = ['baca_ppk', 'Kepala Balai', 'ppk_status_at_x']; }
                elseif ($adaWaktu($pPos['verif_mitra_at'] ?? '')) { $b = ['baca_ppk', 'PPK BLU', ((int) ($pPos['ronde_ppk_x'] ?? 0) > 0 && $adaWaktu($pPos['ppk_status_at_x'] ?? '')) ? 'ppk_status_at_x' : 'verif_mitra_at']; }
                else { $b = ['baca_mitra', 'Tim Mitra', 'verif_humas_at']; }
            } elseif ($sr2 === 'perlu_revisi') { $b = ['baca_minta', 'Ketua Pelaksana', '']; }
            elseif ($sr2 === 'direvisi') { $b = ['baca_revisi', 'Ketua Tim', '']; }
            else { $b = ['baca_review', 'Ketua Tim', '']; }
            if ($b !== null && isset($kolomPo[$kolAsli[$b[0]]])) {
                $tb = trim((string) ($pPos[$b[0]] ?? ''));
                if ($tb !== '' && (!$adaWaktu($tb) || !strtotime($tb))) { $tb = ''; }
                if ($tb !== '' && $b[2] !== '' && $adaWaktu($pPos[$b[2]] ?? '') && strtotime($tb) < strtotime((string) $pPos[$b[2]])) { $tb = ''; }
                $blnId = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
                $pos['baca_status'] = ($tb === '') ? 'belum' : 'sudah';
                $pos['baca_teks'] = ($tb === '') ? 'Belum dibuka ' . $b[1] : 'Dibuka ' . (int) date('j', strtotime($tb)) . ' ' . $blnId[(int) date('n', strtotime($tb))] . ' ' . date('Y H:i', strtotime($tb));
            }
        }
        // Tombol mata di kolom Aksi: 'review' = panel slide untuk pemegang PO (Review / Kerjakan / Putuskan), 'lihat' = panel slide yang sama tanpa tombol tindakan
        // (lihat_n 2 = dengan catatan revisi, 1 = tanpa catatan revisi), 'modal' = pratinjau dokumen biasa (pengguna tanpa akses panel)
        $pos['lihat_n'] = in_array($tab, ['tindakan', 'tinjau', 'ajuan', 'revisi', 'perlu'], true) ? '2' : '1';
        // Tab Semua: slide dengan catatan revisi dipakai untuk PO yang sedang direvisi / menunggu review (isi tab Perlu Tindakan & Revisi)
        if ($tab === 'semua' && (!empty($pos['po_revisi']) || ($stPo === 'terkirim' && !in_array((string) ($pPos['status_review'] ?? ''), ['disetujui', 'perlu_revisi'], true)))) { $pos['lihat_n'] = '2'; }
        // PIC Cadangan: memegang revisi PPK BLU PO ini (ppk_status ketupel_kerja) menggantikan PIC order
        $milikPicCadangan = (int) ($pPos['pic_cadangan_id'] ?? 0) > 0 && (int) $pPos['pic_cadangan_id'] === (int) $this->getUserId() && (string) ($pPos['ppk_status'] ?? '') === 'ketupel_kerja';
        $bisaLihatPanel = !empty($pPos['po_id']) && in_array($stPo, ['terkirim', 'disetujui_mitra', 'disetujui'], true)
            && ($stPo === 'terkirim' || (string) ($pPos['status_review'] ?? '') === 'disetujui')
            && ($isSuperadmin || $role === 'ketua_tim' || ($role === 'tim_kerja' && ((int) ($pPos['ketua_pelaksana_id'] ?? 0) === (int) $this->getUserId() || $milikPicCadangan)));
        // PO yang sedang direvisi (Ketua Tim sudah mengirim catatan, PIC masih memperbaiki atau sudah mengirim revisinya): slide Lihat di tab mana pun memuat catatan revisinya, supaya Ketua Tim tetap bisa membaca catatan yang ia kirim
        if ($bisaLihatPanel && in_array((string) ($pPos['status_review'] ?? ''), ['perlu_revisi', 'direvisi'], true)) { $pos['lihat_n'] = '2'; }
        if ($pos['panel_jenis'] !== '' && !in_array($tab, ['berjalan', 'ttd', 'disetujui', 'selesai'], true)) { $pos['aksi_mode'] = 'review'; }
        elseif ($bisaLihatPanel) { $pos['aksi_mode'] = 'lihat'; }
        // PO yang sudah terkirim / disetujui tetapi bukan milik pengguna ini (pelaksana lain di divisi yang sama): slide baca-saja ('ro'), bukan pratinjau modal
        elseif (!empty($pPos['po_id']) && in_array($role, ['superadmin', 'ketua_tim', 'tim_kerja'], true)
            && ($stPo === 'terkirim' || (in_array($stPo, ['disetujui_mitra', 'disetujui'], true) && (string) ($pPos['status_review'] ?? '') === 'disetujui'))) { $pos['aksi_mode'] = 'ro'; }
        else { $pos['aksi_mode'] = 'modal'; }
        // Pemegang PO yang memang harus mengerjakan (tombol "Buka": perbaikan dari Ketua Tim, atau revisi PPK BLU yang dikerjakan): tombol langsung membuka halaman Edit PO, tanpa slide dulu.
        // Hanya bila PO ini miliknya (Ketua Tim / Superadmin, atau Ketua Pelaksana yang ditunjuk); halaman edit tetap memeriksa izin sendiri.
        if ($pos['aksi_mode'] === 'review' && $pos['panel_jenis'] !== '' && $pos['panel_label'] === 'Buka' && !empty($pPos['po_id'])
            && ($isSuperadmin || $role === 'ketua_tim' || ($role === 'tim_kerja' && ((int) ($pPos['ketua_pelaksana_id'] ?? 0) === (int) $this->getUserId() || $milikPicCadangan)))) {
            $pos['url_edit'] = '/po-kegiatan/' . (int) $pPos['po_id'] . '/edit?dari=' . ($pos['panel_jenis'] === 'revisi' ? 'ppk' : 'index');
        }
        // Divisi lain (non-superadmin) = hanya lihat: tanpa tombol review / buat PO / edit / PDF / berkas, hanya ikon mata
        // Role layanan (Sertifikasi / Pengujian) tidak punya hak apa pun atas PO OPTI: semua baris OPTI hanya lihat
        if (!$isSuperadmin && (($divisiTerkunci !== '' && (string) ($pPos['jenis_layanan_opti'] ?? '') !== $divisiTerkunci) || $layananTerkunci !== '')) {
            $pos['hanya_lihat'] = true; $pos['panel_jenis'] = ''; $pos['belum_dibaca'] = false; $pos['url_edit'] = '';
            // slide hanya lihat (sama seperti tombol Lihat milik sendiri) bila PO sudah terkirim dan peran punya akses halaman review; selain itu pratinjau biasa
            $pos['aksi_mode'] = (!empty($pPos['po_id']) && in_array($role, ['superadmin', 'ketua_tim', 'tim_kerja'], true)
                && ($stPo === 'terkirim' || (in_array($stPo, ['disetujui_mitra', 'disetujui'], true) && (string) ($pPos['status_review'] ?? '') === 'disetujui'))) ? 'ro' : 'modal';
        }
        $pos['po_dikirim_at'] = ($adaWaktu($pPos['po_dikirim_at'] ?? '') && strtotime((string) $pPos['po_dikirim_at'])) ? (string) $pPos['po_dikirim_at'] : '';
        // Aksi ringkas (tombol berlabel Lihat / Review / Detail): tab Perlu Tindakan, Revisi, Sedang Berjalan, PO Aktif. Di tab Semua ditentukan per baris: semua PO yang sudah dikirim.
        $pos['ringkas'] = ($tab === 'semua' || $tab === 'perlu') ? ($stPo !== '' && $stPo !== 'draft') : in_array($tab, ['tindakan', 'tinjau', 'ajuan', 'revisi', 'berjalan', 'ttd', 'disetujui', 'selesai'], true);
        $pidTtd = (int) ($pPos['po_id'] ?? 0);
        if ($pidTtd > 0 && (string) ($pPos['po_status'] ?? '') === 'disetujui' && isset($infoTtd[$pidTtd])) {
            $pos['aktif_ket'] = empty($infoTtd[$pidTtd]['po_ttd_file']) ? 'ttd' : (empty($infoTtd[$pidTtd]['kontrak_at']) ? 'kontrak' : 'lengkap');
        }
        // Status PO (kolom di Perlu Tindakan > Semua): PO Baru / Draft / Review / Revisi Ketua Tim / Revisi PPK BLU. Hanya membaca kolom yang sudah ada.
        $spLabel = ''; $spKelas = 'slate';
        $srX = (string) ($pPos['status_review'] ?? ''); $psX = (string) ($pPos['ppk_status'] ?? '');
        if (empty($pPos['po_id'])) { $spLabel = 'PO Baru'; $spKelas = 'blue'; }
        elseif ($srX === 'perlu_revisi') { $spLabel = 'Revisi Ketua Tim'; $spKelas = 'rose'; }
        elseif ($srX === 'disetujui' && in_array($psX, ['minta', 'katim_kerja', 'ketupel_kerja', 'katim_review'], true)) { $spLabel = !empty($pPos['ajuan_id']) ? 'Ajuan Perbaikan' : (((string) ($pPos['minta_dari_x'] ?? '') === 'kabalai') ? 'Revisi KBB' : 'Revisi PPK BLU'); $spKelas = 'rose'; }
        elseif ($stPo === 'draft') { $spLabel = 'Draft'; $spKelas = 'amber'; }
        elseif ($stPo === 'terkirim' && $srX !== 'disetujui') { $spLabel = 'Review'; $spKelas = 'amber'; }
        else { $spLabel = (string) ($pos['posisi_teks'] ?? ''); $spKelas = (string) ($pos['posisi_kelas'] ?? '') ?: 'slate'; }
        $pos['status_po'] = $spLabel; $pos['status_po_kelas'] = $spKelas;
        $pPos = array_merge($pPos, $pos);
    }
    unset($pPos);

    // Hitungan + filter tanda tangan PO (tab PO Aktif / PO Selesai). Dihitung dari baris yang sudah lolos filter lain (cari, divisi, periode, dst.), jadi angka menu tidak ikut berubah saat filter tanda tangan dipilih.
    $ttdHitung = ['semua' => 0, 'ada' => 0, 'belum' => 0];
    {
        $barisTtd = $daftarPo;
        if ($gabung && $lain !== null) { $barisTtd = array_merge($daftarPo, $lain['rows']); }
        $idCekTtd = [];
        foreach ($barisTtd as $xCt) { if (!array_key_exists('po_ttd_file', $xCt) && (int) ($xCt['po_id'] ?? 0) > 0) { $idCekTtd[(int) $xCt['po_id']] = true; } }
        $berkasTtdAda = [];
        if ($idCekTtd && isset($kolomPo['po_ttd_file'])) {
            foreach ($this->safeQuery('SELECT id, po_ttd_file FROM po_kegiatan WHERE id IN (' . implode(',', array_map('intval', array_keys($idCekTtd))) . ')') as $rCt) { $berkasTtdAda[(int) $rCt['id']] = trim((string) ($rCt['po_ttd_file'] ?? '')) !== ''; }
        }
        $punyaTtd = function (array $xPt) use ($berkasTtdAda) {
            if (array_key_exists('po_ttd_file', $xPt)) { return trim((string) $xPt['po_ttd_file']) !== ''; }
            return !empty($berkasTtdAda[(int) ($xPt['po_id'] ?? 0)]);
        };
        foreach ($barisTtd as $xCt) { $ttdHitung[$punyaTtd($xCt) ? 'ada' : 'belum']++; }
        $ttdHitung['semua'] = $ttdHitung['ada'] + $ttdHitung['belum'];
        if ($ttdFilter !== '') {
            $lolosTtd = function (array $xLt) use ($punyaTtd, $ttdFilter) { return $punyaTtd($xLt) === ($ttdFilter === 'ada'); };
            $daftarPo = array_values(array_filter($daftarPo, $lolosTtd));
            if ($gabung && $lain !== null) { $lain['rows'] = array_values(array_filter($lain['rows'], $lolosTtd)); }
        }
    }

    // [BARU] Gabungan: urutkan PO OPTI + PO layanan lain berdasarkan tanggal terbaru, lalu ambil baris untuk halaman ini
    foreach ($daftarPo as &$pSumber) { $pSumber['sumber'] = 'opti'; }
    unset($pSumber);
    if ($gabung && $lain !== null) {
        // baris PO layanan dilengkapi kunci yang dipakai tabel OPTI (template menghentikan halaman bila ada kunci yang hilang)
        $kunciKosong = ['ajuan_label' => '', 'ajuan_kelas' => '', 'po_id' => 0, 'po_status' => '', 'po_created_at' => '', 'order_id' => 0, 'nama_mitra' => '', 'pt_cv' => '', 'nama_pembuat' => '', 'jenis_layanan_opti' => '',
                        'judul_kegiatan' => '', 'status_review' => '', 'nilai_fmt' => '', 'terbayar_fmt' => '', 'kontrak_lunas' => false, 'kesanggupan_url' => '', 'daftar_pembayaran' => [], 'po_dikirim_at' => '', 'aksi_mode' => 'modal', 'lihat_n' => '1', 'hanya_lihat' => false,
                        'aktif_ket' => '', 'po_revisi' => false, 'status_revisi' => false, 'posisi_teks' => '', 'posisi_pemegang' => '', 'posisi_kelas' => '', 'panel_jenis' => '', 'panel_label' => '', 'panel_w' => '3.6em', 'belum_dibaca' => false, 'baca_teks' => '', 'baca_status' => '', 'ringkas' => false];
        foreach ($lain['rows'] as $iL => $rL) {
            $lain['rows'][$iL] = array_merge($kunciKosong, $rL, ['hanya_lihat' => \petunjuk_operasional\PoDaftarLayanan::untuk((string) $rL['layanan'])->hanyaLihat($rL, $ctxLayanan), 'baris_tpl' => \petunjuk_operasional\PoDaftarLayanan::untuk((string) $rL['layanan'])->barisTpl(), 'sumber' => 'layanan', 'po_status' => (string) $rL['status'], 'judul_kegiatan' => (string) $rL['judul'], 'nama_mitra' => (string) $rL['mitra'],
                'nilai_fmt' => $rL['nilai_kontrak'] !== null ? 'Rp ' . number_format((float) $rL['nilai_kontrak'], 0, ',', '.') : '-',
                'terbayar_fmt' => $rL['terbayar'] !== null ? 'Rp ' . number_format((float) $rL['terbayar'], 0, ',', '.') : '-']);
        }
        $gabungan = [];
        foreach (array_merge($daftarPo, $lain['rows']) as $iG => $rG) { $rG['_i'] = $iG; $gabungan[] = $rG; }
        usort($gabungan, function ($a, $b) {
            $c = strcmp((string) (isset($b['sort_ts']) ? $b['sort_ts'] : ''), (string) (isset($a['sort_ts']) ? $a['sort_ts'] : ''));
            return $c !== 0 ? $c : ($a['_i'] - $b['_i']);
        });
        $daftarPo = array_slice($gabungan, $offset, $perHalaman);
        foreach ($daftarPo as $iG => &$rG) { $rG['no_urut'] = $offset + $iG + 1; }
        unset($rG);
    }

    // --- Badge jumlah per tab: ikut filter yang sedang aktif (divisi, pencarian, bulan/tahun) ---
    // Tiap tab dihitung dengan aturan yang sama seperti isi tabnya, jadi angkanya = jumlah baris kalau tab itu diklik.
    $selTab = [];
    $sqlTtdTab = ($ttdFilter !== '') ? " AND COALESCE({$exPoTtd}, '') " . ($ttdFilter === 'ada' ? "<> ''" : "= ''") : '';   // filter tanda tangan PO ikut ke angka semua tab
    foreach ($tabsValid as $kT) {
        $cond = $kondisiTabPerTab[$kT];
        if ($kT === 'draft' && $sembunyikanDrafLain && $bolehDrafDivisi !== '') { $cond .= " AND o.jenis_layanan_opti = '" . $bolehDrafDivisi . "'"; }
        if (!$semuaUntukTab($kT)) {
            $kol = $kolomTanggalPerTab[$kT];
            $cond .= " AND " . $polaPeriode($kol);
        }
        $selTab[] = "SUM(CASE WHEN ({$cond})" . $sqlTtdTab . " THEN 1 ELSE 0 END) AS {$kT}";
    }
    // Sub-tab Review dan Revisi PPK BLU (sama-sama bagian dari tab 'tinjau', dibedakan filter tindak): angka memakai aturan yang sama dengan isinya
    $condTj = "(" . $kondisiTabPerTab['tinjau'] . ")";
    $selTab[] = "SUM(CASE WHEN {$condTj} AND ({$kondisiTindak['ppk']})" . $sqlTtdTab . " THEN 1 ELSE 0 END) AS tinjau_ppk";
    $selTab[] = "SUM(CASE WHEN {$condTj} AND ({$kondisiTindak['review']})" . $sqlTtdTab . " THEN 1 ELSE 0 END) AS tinjau_review";
    $selTab[] = "SUM(CASE WHEN {$condTj} AND ({$kondisiTindak['kbb']})" . $sqlTtdTab . " THEN 1 ELSE 0 END) AS tinjau_kbb";
    if ($kAjuanAda) {   // angka "Ada ajuan" di filter PO Aktif: aturan sama persis dengan tab PO Aktif
        $condAj = $kondisiTabPerTab['disetujui'];   // tanpa filter periode: ajuan perbaikan dikunci, selalu tampil semua
        $selTab[] = "SUM(CASE WHEN ({$condAj}) AND p.ajuan_id IS NOT NULL" . $sqlTtdTab . " THEN 1 ELSE 0 END) AS ajuan_aktif";
    }
    $whereTab = ($layananFilter !== '' ? "1 = 0 AND " : "") . "o.ketua_pelaksana_id IS NOT NULL";
    $paramsTab = [];
    $iT = 1;
    if ($divisi) { $whereTab .= " AND o.jenis_layanan_opti = ?"; $paramsTab[$iT++] = $divisi; }
    if ($q !== '') {
        $whereTab .= " AND (o.nomor_order LIKE ? OR p.nomor_po LIKE ? OR c.nmcustomer LIKE ? OR {$sqlJudul} LIKE ?)";
        for ($k = 0; $k < 4; $k++) { $paramsTab[$iT++] = $like; }
    }
    $resTab = $this->safeQuery(
        "SELECT " . implode(', ', $selTab) . "
         FROM order_layanan o
         JOIN tb_customer c ON o.id_customer = c.id_customer
         LEFT JOIN po_kegiatan p ON p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . "
         WHERE {$whereTab}",
        $paramsTab
    );
    $tabStat = $resTab[0] ?? [];
    $f3->set('ajuan_aktif_n', (int) ($tabStat['ajuan_aktif'] ?? 0));
    $f3->set('tinjau_ppk_n', (int) ($tabStat['tinjau_ppk'] ?? 0));
    $f3->set('tinjau_review_n', (int) ($tabStat['tinjau_review'] ?? 0));
    $f3->set('tinjau_kbb_n', (int) ($tabStat['tinjau_kbb'] ?? 0));
    $f3->set('tampil_kbb', $adaKbb);
    $f3->set('tampil_filter_ajuan', $tampilFilterAjuan && $kAjuanAda);
    $f3->set('filter_ajuan', $ajuanFilter ? '1' : '');
    $tabCounts = [];
    foreach ($tabsValid as $kT) { $tabCounts[$kT] = (int) ($tabStat[$kT] ?? 0); }

    // Kartu ringkasan di atas daftar: total keseluruhan per status (ikut filter divisi saja, tidak kena pencarian / bulan)
    $selGlobal = [];
    foreach ($tabsValid as $kT) {
        $cG = $kondisiTabPerTab[$kT];
        if ($kT === 'draft' && $sembunyikanDrafLain && $bolehDrafDivisi !== '') { $cG .= " AND o.jenis_layanan_opti = '" . $bolehDrafDivisi . "'"; }
        $selGlobal[] = "SUM(CASE WHEN {$cG} THEN 1 ELSE 0 END) AS {$kT}";
    }
    $sqlTab = "SELECT " . implode(', ', $selGlobal) . ", SUM(CASE WHEN (p.id IS NOT NULL OR " . $this->sqlSyaratPoMasuk('o') . ") THEN 1 ELSE 0 END) AS total
                FROM order_layanan o
                LEFT JOIN po_kegiatan p ON p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . "
                WHERE o.ketua_pelaksana_id IS NOT NULL" . ($divisi ? " AND o.jenis_layanan_opti = ?" : "") . ($layananFilter !== '' ? " AND 1 = 0" : "");
    $resGlobal = $this->safeQuery($sqlTab, $divisi ? [1 => $divisi] : []);
    $gStat = $resGlobal[0] ?? [];
    $tabGlobal = [];
    foreach ($tabsValid as $kT) { $tabGlobal[$kT] = (int) ($gStat[$kT] ?? 0); }

    $totalPoSemua = (int) ($gStat['total'] ?? 0);
    if ($lain !== null) {
        // PO layanan lain belum punya alur revisi: tab Revisi tidak ditambah; 'disetujui_mitra' masuk ke Terkirim
        $tabCounts['semua'] += (int) ($lain['counts']['semua'] ?? 0);
        foreach (['draft' => ['draft'], 'berjalan' => ['terkirim', 'disetujui_mitra'], 'disetujui' => ['disetujui']] as $kTab => $statusLain) {
            foreach ($statusLain as $kSt) {
                $tabCounts[$kTab] += (int) $lain['counts'][$kSt];
                $tabGlobal[$kTab] += (int) $lain['counts_semua'][$kSt];
            }
        }
        // Tab gabungan Perlu Tindakan: draf PO layanan lain ikut dihitung (sama seperti tab Draft)
        $tabCounts['perlu'] += (int) $lain['counts']['draft'];
        $tabGlobal['perlu'] += (int) $lain['counts_semua']['draft'];
        // Alur persetujuan PO Kalibrasi: PO yang menunggu tindakan peran ini (Ketua Tim: review / keputusan; Tim Kerja Kalibrasi: revisi) ikut dihitung di Perlu Tindakan
        $tabCounts['perlu'] += (int) ($lain['perlu_alur'] ?? 0);
        $tabGlobal['perlu'] += (int) ($lain['perlu_alur_semua'] ?? 0);
        if ($katimUi) {   // tampilan Ketua Tim memakai tab Perlu Tindakan = 'tindakan'
            $tabCounts['tindakan'] += (int) ($lain['perlu_alur'] ?? 0);
            $tabGlobal['tindakan'] += (int) ($lain['perlu_alur_semua'] ?? 0);
        }
        $totalPoSemua += array_sum($lain['counts_semua']);
    }
    foreach ($uiLay as $hUi) {
        // Layanan bertab ala OPTI (Sertifikasi, Pengujian): angka tab sama dengan tab PO OPTI
        foreach (['semua', 'draft', 'tindakan', 'revisi', 'berjalan', 'disetujui'] as $kS) {
            $tabCounts[$kS] += (int) $hUi['counts'][$kS];
            $tabGlobal[$kS] += (int) $hUi['counts_semua'][$kS];
        }
        // Tab gabungan Perlu Tindakan: PO yang perlu revisi ikut dihitung (sama seperti tab Revisi)
        $tabCounts['perlu'] += (int) $hUi['counts']['revisi'];
        $tabGlobal['perlu'] += (int) $hUi['counts_semua']['revisi'];
        $tabCounts['perlu'] += (int) $hUi['counts']['draft'];
        $tabGlobal['perlu'] += (int) $hUi['counts_semua']['draft'];
        $totalPoSemua += (int) $hUi['total_semua'];
    }

    // Dibuka tanpa memilih tab dan tab bawaannya (Perlu Tindakan) kosong: langsung ke Sedang Berjalan dari server (bukan lewat script di browser, supaya tidak kedip ke Perlu Tindakan dulu)
    if (trim((string) $f3->get('GET.tab')) === '' && in_array($tab, ['tindakan', 'perlu'], true) && (int) ($tabCounts[$tab] ?? 0) === 0 && (string) $f3->get('VERB') === 'GET') {
        $paramBawaan = (array) $f3->get('GET');
        $paramBawaan['tab'] = ($tab === 'perlu' && $layananFilter !== '' && (int) ($tabCounts['draft'] ?? 0) > 0) ? 'draft' : 'berjalan';   // Tim Kerja layanan: tidak ada yang perlu ditindak tapi masih punya draf -> buka Draft
        $f3->reroute('/po-kegiatan?' . http_build_query($paramBawaan));
        return;
    }

    $tahunSekarang = (int) date('Y');

    // Info tambahan supaya baris sama dengan Daftar Order: nomor permintaan, tanggal order, saluran permohonan, berkas bukti, dan durasi hari kerja.
    // Diambil dari model order yang sama dengan Daftar Order; kalau gagal, daftar tetap tampil tanpa info tambahan.
    $infoOrderPo = [];
    try {
        $idTampilPo = [];
        foreach ($daftarPo as $xPo) { if (!empty($xPo['order_id'])) { $idTampilPo[] = (int) $xPo['order_id']; } }
        if ($idTampilPo) {
            $modelOrderPo = new \OrderLayanan($this->db);
            foreach ($modelOrderPo->allWithRelasi('', '', '', 'all', 'semua', 'all', array_values(array_unique($idTampilPo))) as $roPo) {
                $infoOrderPo[(int) $roPo['id']] = $roPo;
            }
        }
    } catch (\Throwable $ePo) {
        $infoOrderPo = [];
    }
    $petaMediaPo = [
        'whatsapp' => ['WhatsApp', 'bi-chat-dots'], 'telepon' => ['Telepon', 'bi-telephone'], 'email' => ['E-mail', 'bi-envelope-at'],
        'fax' => ['Fax', 'bi-printer'], 'datang_langsung' => ['Datang Langsung', 'bi-building'], 'website' => ['Website', 'bi-laptop'],
    ];
    // Keputusan ajuan perbaikan terakhir (disetujui / ditolak) per PO: tanda kecil di bawah No. PO. PO yang sedang diajukan lagi memakai chip "Ada ajuan" di Keterangan, jadi tidak diberi tanda ini.
    $putusanAjuan = [];
    $idsPoAj = [];
    // id PO di po_kegiatan: baris OPTI membawa 'po_id'; baris layanan Pengujian (po_id kosong) membawa id PO-nya di 'id'
    $idPoAjuan = function ($x) {
        if (!empty($x['po_id'])) { return (int) $x['po_id']; }
        if ((string) ($x['sumber'] ?? '') === 'layanan' && (string) ($x['layanan'] ?? '') === 'pengujian' && !empty($x['id'])) { return (int) $x['id']; }
        return 0;
    };
    foreach ($daftarPo as $xAj) { $iAj = $idPoAjuan($xAj); if ($iAj > 0 && empty($xAj['ajuan_id'])) { $idsPoAj[$iAj] = true; } }
    if (!empty($idsPoAj)) {
        $inAj = implode(',', array_map('intval', array_keys($idsPoAj)));
        $rAj = $this->safeQuery(
            "SELECT a.po_id, a.status, a.peran, a.diputus_at, a.putusan_catatan
               FROM po_ajuan_perbaikan a
               JOIN (SELECT po_id, MAX(id) AS mid FROM po_ajuan_perbaikan WHERE po_id IN (" . $inAj . ") AND status IN ('disetujui', 'ditolak') GROUP BY po_id) m ON m.mid = a.id
              WHERE NOT EXISTS (SELECT 1 FROM po_ajuan_perbaikan b WHERE b.po_id = a.po_id AND b.status = 'berjalan')"
        );
        foreach ((array) $rAj as $ra) { $putusanAjuan[(int) $ra['po_id']] = $ra; }
    }

    // File PO bertanda tangan per baris (chip di kolom Keterangan): baris OPTI sudah membawa po_ttd_file / po_ttd_nama; baris layanan lain diambil satu query.
    $ttdLayananBaris = [];
    if (isset($kolomPo['po_ttd_file'])) {
        $idTtdLain = [];
        foreach ($daftarPo as $xT) { if (!array_key_exists('po_ttd_file', $xT) && (int) ($xT['po_id'] ?? 0) > 0) { $idTtdLain[(int) $xT['po_id']] = true; } }
        if ($idTtdLain) {
            $kolNama = isset($kolomPo['po_ttd_nama']) ? 'po_ttd_nama' : "'' AS po_ttd_nama";
            foreach ($this->safeQuery('SELECT id, po_ttd_file, ' . $kolNama . ' FROM po_kegiatan WHERE id IN (' . implode(',', array_map('intval', array_keys($idTtdLain))) . ')') as $rTl) { $ttdLayananBaris[(int) $rTl['id']] = $rTl; }
        }
    }
    foreach ($daftarPo as &$xPo) {
        $ro = $infoOrderPo[(int) ($xPo['order_id'] ?? 0)] ?? null;
        $xPo['ajuan_putusan'] = ''; $xPo['ajuan_putusan_label'] = ''; $xPo['ajuan_putusan_tip'] = '';
        $idAjRow = $idPoAjuan($xPo);
        if ($idAjRow > 0 && empty($xPo['ppk_status']) && empty($xPo['po_revisi']) && in_array($tab, ['semua', 'disetujui', 'selesai'], true) && isset($putusanAjuan[$idAjRow])) {   // hanya PO yang sedang tidak dalam revisi
            $pa = $putusanAjuan[$idAjRow];
            $setuju = ((string) $pa['status'] === 'disetujui');
            $xPo['ajuan_putusan'] = $setuju ? 'disetujui' : 'ditolak';
            $xPo['ajuan_putusan_label'] = $setuju ? 'Ajuan disetujui' : 'Ajuan ditolak';
            $tipAj = 'Ajuan perbaikan PO ' . ($setuju ? 'disetujui' : 'ditolak') . ' PPK BLU';
            if (!empty($pa['diputus_at']) && strtotime((string) $pa['diputus_at'])) { $tipAj .= ' pada ' . date('d/m/Y H:i', strtotime((string) $pa['diputus_at'])); }
            $tipAj .= '. Diajukan ' . (((string) $pa['peran']) === 'pembuat' ? 'Ketua Pelaksana' : 'Ketua Tim') . '.';
            if (trim((string) ($pa['putusan_catatan'] ?? '')) !== '') { $tipAj .= ' Catatan PPK BLU: ' . mb_substr(trim((string) $pa['putusan_catatan']), 0, 160, 'UTF-8'); }
            $xPo['ajuan_putusan_tip'] = $tipAj;
        }
        $media = $ro ? (string) ($ro['media_permohonan'] ?? '') : '';
        $pm = $petaMediaPo[$media] ?? ['Surat', 'bi-envelope-paper'];
        $xPo['punya_info_order']      = $ro !== null;
        // Chip file PO bertanda tangan: nama file asli yang diunggah, klik = buka di tab baru. Layanan di luar OPTI hanya yang punya rute berkas (Sertifikasi, Pengujian, Kalibrasi).
        $xPo['pottd_ada'] = false; $xPo['pottd_nama'] = ''; $xPo['pottd_url'] = '';
        $idTtdBaris = (int) ($xPo['po_id'] ?? 0);
        if ($idTtdBaris > 0) {
            $infoTtdBaris = array_key_exists('po_ttd_file', $xPo) ? $xPo : (isset($ttdLayananBaris[$idTtdBaris]) ? $ttdLayananBaris[$idTtdBaris] : []);
            $fileTtdBaris = trim((string) ($infoTtdBaris['po_ttd_file'] ?? ''));
            if ($fileTtdBaris !== '') {
                $layTtdBaris = (string) ($xPo['layanan'] ?? '');
                if (($xPo['sumber'] ?? '') !== 'layanan') { $urlTtdBaris = $f3->get('BASE') . '/po-kegiatan/' . $idTtdBaris . '/po-ttd'; }
                elseif (in_array($layTtdBaris, ['sertifikasi', 'pengujian', 'kalibrasi'], true)) { $urlTtdBaris = $f3->get('BASE') . '/petunjuk-operasional/' . $layTtdBaris . '/' . $idTtdBaris . '/berkas-file/ttd'; }
                else { $urlTtdBaris = ''; }
                if ($urlTtdBaris !== '') {
                    $namaTtdBaris = trim((string) ($infoTtdBaris['po_ttd_nama'] ?? ''));
                    $xPo['pottd_ada'] = true;
                    $xPo['pottd_nama'] = $namaTtdBaris !== '' ? $namaTtdBaris : 'PO bertanda tangan.pdf';
                    $xPo['pottd_url'] = $urlTtdBaris;
                }
            }
        }
        $xPo['nomor_permintaan']      = $ro ? (string) ($ro['nomor_permintaan'] ?? '') : '';
        // baris PO layanan (Pengujian) sudah membawa tanggal ordernya sendiri dari tb_penerimaan_contoh: jangan ditimpa kosong
        $xPo['tanggal_order']         = ($ro && !empty($ro['tanggal_masuk'])) ? date('d/m/Y', strtotime($ro['tanggal_masuk'])) : ((($xPo['sumber'] ?? '') === 'layanan') ? (string) ($xPo['tanggal_order'] ?? '') : '');
        $xPo['media_label']           = $pm[0];
        $xPo['media_icon']            = $pm[1];
        $xPo['file_bukti_permohonan'] = $ro ? (string) ($ro['file_bukti_permohonan'] ?? '') : '';
        $xPo['kb_ada']                = ($ro && !empty($ro['surat_kesanggupan_bayar']) && !empty($ro['surat_penawaran_id']));   // Surat Kesanggupan Bayar
        $xPo['kb_sp_id']              = $ro ? (int) ($ro['surat_penawaran_id'] ?? 0) : 0;
        $xPo['durasi_ditentukan']     = $ro ? !empty($ro['durasi_ditentukan']) : false;
        $xPo['durasi_tampil']         = $ro ? (string) ($ro['durasi_tampil'] ?? '') : '';
        $xPo['durasi_badge_class']    = $ro ? (string) ($ro['durasi_badge_class'] ?? '') : '';
        $xPo['durasi_tooltip']        = $ro ? (string) ($ro['durasi_tooltip'] ?? '') : '';
        // Estimasi Biaya (sama dengan Daftar Order): nilai, terbayar, dan sisa tagihan
        $acuanEb = $ro ? (float) (($ro['estimasi_biaya'] ?? 0) ?: ($ro['biaya_po'] ?? 0)) : 0;
        $bayarEb = $ro ? (float) ($ro['total_terbayar'] ?? 0) : 0;
        $xPo['eb_ada']      = $ro !== null;
        $xPo['eb_acuan']    = number_format($acuanEb, 0, ',', '.');
        $xPo['eb_terbayar'] = $bayarEb > 0 ? number_format($bayarEb, 0, ',', '.') : '';
        $xPo['eb_lunas']    = $ro ? !empty($ro['bayar_lunas']) : false;
        $xPo['eb_sisa']     = ($ro && empty($ro['bayar_lunas']) && $bayarEb > 0) ? number_format((float) ($ro['sisa_tagihan_order'] ?? 0), 0, ',', '.') : '';
        // Status Alur: nama tahap yang sama dengan detail order (tidak ada pill generik "Sedang Berjalan")
        $tAlur = (string) ($xPo['posisi_teks'] ?? ''); $stAlur = (string) ($xPo['po_status'] ?? '');
        $petaAlur = [
            'PPK BLU meminta revisi' => ['Revisi PPK BLU', 'rose'], 'Revisi PPK BLU dikerjakan' => ['Revisi PPK BLU', 'rose'], 'Review hasil revisi PPK BLU' => ['Revisi PPK BLU', 'rose'],
            'Kepala Balai meminta revisi' => ['Revisi KBB', 'rose'], 'Revisi Kepala Balai dikerjakan' => ['Revisi KBB', 'rose'], 'Review hasil revisi Kepala Balai' => ['Revisi KBB', 'rose'],
            'PPK BLU meminta revisi ajuan perbaikan' => ['Ajuan: Revisi PPK BLU', 'rose'], 'Ajuan perbaikan dikerjakan' => ['Ajuan: Dikerjakan', 'rose'], 'Review hasil revisi ajuan perbaikan' => ['Ajuan: Review Revisi', 'rose'], 'Ajuan menunggu keputusan PPK BLU' => ['Ajuan: Menunggu PPK BLU', 'blue'],
            'Verifikasi PPK BLU' => ['Verifikasi PPK BLU', 'blue'], 'Verifikasi Kepala Balai' => ['Verifikasi Kepala Balai', 'blue'], 'Verifikasi Tim Mitra' => ['Verifikasi Tim Mitra', 'blue'],
            'Menunggu Tanda Tangan' => ['Menunggu Tanda Tangan', 'rose'], 'PO Aktif' => ['PO Aktif', 'emerald'], 'PO Selesai' => ['PO Selesai', 'emerald'],
            'Perlu revisi PO' => ['Perlu Revisi PO', 'rose'], 'Revisi menunggu review' => ['Review Revisi PO', 'rose'], 'Review Ketua Tim' => ['Review Ketua Tim', 'blue'],
        ];
        if (isset($petaAlur[$tAlur])) { $alur = $petaAlur[$tAlur]; }
        elseif (empty($xPo['po_id']) || $stAlur === 'draft') { $alur = ['Penyusunan PO', 'blue']; }
        elseif ($stAlur === 'disetujui') { $alur = ['PO Aktif', 'emerald']; }
        else { $alur = ['Review Ketua Tim', 'blue']; }
        $xPo['alur_label'] = $alur[0];
        $xPo['alur_kelas'] = $alur[1];
        $xPo['alur_teks']  = ($tAlur !== '' ? $tAlur : ($alur[0] === 'Penyusunan PO' ? 'Penyusunan PO' : $alur[0]));
        if (($xPo['aktif_ket'] ?? '') === 'kontrak' && $alur[0] === 'PO Aktif') { $xPo['alur_teks'] = 'PO Aktif · Menunggu PKS'; }
        // PO Aktif yang sedang diajukan perbaikan: tanda "Ada ajuan" + tahap ajuannya, dipakai di kolom Keterangan tab PO Aktif
        $xPo['ajuan_label'] = ''; $xPo['ajuan_kelas'] = '';
        if (!empty($xPo['ajuan_id'])) { $xPo['ajuan_label'] = (strpos((string) $alur[0], 'Ajuan') === 0) ? (string) $alur[0] : 'Ajuan perbaikan'; $xPo['ajuan_kelas'] = (string) $alur[1]; }
        $xPo['alur_catatan'] = empty($xPo['po_id']) ? 'PO belum dibuat' : (($stAlur === 'draft') ? 'PO belum dikirim' : '');
        // Keterangan sama persis dengan kolom Keterangan di Daftar Order (dihitung OrderLayanan::resolveStageStatus)
        $xPo['ket_ada']          = $ro !== null && ((string) ($ro['keterangan_aksi'] ?? '') !== '' || (string) ($ro['keterangan_sub'] ?? '') !== '');
        $xPo['ket_pelaksana']    = $ro ? preg_replace('/^\s*Pelaksana\s*:/u', 'PIC PO:', (string) ($ro['keterangan_pelaksana'] ?? '')) : '';
        $xPo['ket_sub']          = $ro ? (string) ($ro['keterangan_sub'] ?? '') : '';
        $xPo['ket_aksi']         = $ro ? (string) ($ro['keterangan_aksi'] ?? '') : '';
        $xPo['ket_detail']       = $ro ? (string) ($ro['keterangan_detail'] ?? '') : '';
        $xPo['ket_baca']         = $ro ? (string) ($ro['keterangan_baca'] ?? '') : '';
        $xPo['ket_baca_status']  = $ro ? (string) ($ro['po_baca_status'] ?? '') : '';
        // PO Uji Profisiensi (tidak punya data order seperti OPTI / Pengujian): Keterangan 3 baris dengan teks yang sama dengan Daftar PO Pengujian
        // (Pelaksana / posisi PO sekarang / catatan + penanda dibuka). Layanan lain tidak disentuh.
        $layKet = (string) ($xPo['layanan'] ?? '');   // Keterangan 3 baris juga dipakai PO Inspeksi (Pelaksana / tahap / penjelasan); layanan lain tidak berubah
        if ($ro === null && (strpos($layKet, 'uji_pro') === 0 || $layKet === 'inspeksi' || $layKet === 'konsultansi') && !empty($xPo['po_id'])) {
            if (!isset($upPembuat)) {
                $upPembuat = [];
                try {
                    $idUp = [];
                    foreach ($daftarPo as $dU) { if ((strpos((string) ($dU['layanan'] ?? ''), 'uji_pro') === 0 || in_array((string) ($dU['layanan'] ?? ''), ['inspeksi', 'konsultansi'], true)) && !empty($dU['po_id'])) { $idUp[] = (int) $dU['po_id']; } }
                    if ($idUp) {
                        foreach ($this->db->exec('SELECT p.id, u.nama_user AS nama FROM po_kegiatan p LEFT JOIN tb_arsipuser u ON u.id_user = p.created_by WHERE p.id IN (' . implode(',', $idUp) . ')') as $xU) { $upPembuat[(int) $xU['id']] = trim((string) ($xU['nama'] ?? '')); }
                    }
                } catch (\Throwable $eU) { $upPembuat = []; }
            }
            $nmU = $upPembuat[(int) $xPo['po_id']] ?? '';
            $petaKetUp = [
                'Review Ketua Tim' => ['Menunggu Review Ketua Tim', 'PO sudah dikirim'],
                'Perlu revisi PO' => ['Perlu Revisi PO', 'Ketua Tim memberi catatan revisi'],
                'Revisi menunggu review' => ['Revisi Menunggu Review', 'Revisi sudah dikirim ulang'],
                'Verifikasi Tim Mitra' => ['Menunggu Verifikasi Tim Mitra', 'Disetujui Ketua Tim'],
                'Verifikasi PPK BLU' => ['Menunggu Verifikasi PPK BLU', 'Tim Mitra sudah memverifikasi'],
                'Verifikasi Kepala Balai' => ['Menunggu Verifikasi Kepala Balai', 'PPK BLU sudah memverifikasi'],
                'PPK BLU meminta revisi' => ['PPK Meminta Revisi', 'Menunggu keputusan Ketua Tim'],
                'Kepala Balai meminta revisi' => ['Kepala Balai Meminta Revisi', 'Menunggu keputusan Ketua Tim'],
                'Review hasil revisi PPK BLU' => ['Review Hasil Revisi PPK', 'Menunggu review Ketua Tim'],
                'Review hasil revisi Kepala Balai' => ['Review Hasil Revisi Kepala Balai', 'Menunggu review Ketua Tim'],
            ];
            $kU = (string) ($xPo['posisi_teks'] ?? '');
            if (($layKet === 'inspeksi' || $layKet === 'konsultansi') && $kU === '' && (string) ($alur[0] ?? '') === 'Review Ketua Tim') { $kU = 'Review Ketua Tim'; }   // Inspeksi belum punya posisi alur sendiri: PO terkirim = menunggu review Ketua Tim
            if (isset($petaKetUp[$kU])) { $aksiU = $petaKetUp[$kU][0]; $detU = $petaKetUp[$kU][1]; }
            elseif (in_array($kU, ['Revisi PPK BLU dikerjakan', 'Revisi Kepala Balai dikerjakan'], true)) {
                $pelU = ((string) ($xPo['posisi_pemegang'] ?? '') === 'Ketua Pelaksana');
                $aksiU = ($kU === 'Revisi PPK BLU dikerjakan' ? 'Revisi PPK Dikerjakan ' : 'Revisi Kepala Balai Dikerjakan ') . ($pelU ? 'Pelaksana' : 'Ketua Tim');
                $detU = $pelU ? 'Didisposisikan ke Ketua Pelaksana' : 'Ketua Tim sedang memperbaiki PO';
            }
            elseif (in_array($kU, ['PO Aktif', 'PO Selesai'], true)) { $aksiU = $kU; $detU = (string) ($xPo['posisi_pemegang'] ?? ''); }
            else { $aksiU = (string) ($xPo['alur_teks'] ?? ''); $detU = (string) ($xPo['alur_catatan'] ?? ''); }
            if (($layKet === 'inspeksi' || $layKet === 'konsultansi') && $aksiU === 'PO Aktif' && $detU === '') { $detU = 'Pengerjaan lapangan dimulai'; }
            $xPo['ket_ada']         = $aksiU !== '';
            $xPo['ket_pelaksana']   = $nmU !== '' ? 'PIC PO: ' . $nmU : '';
            $xPo['ket_sub']         = '';
            $xPo['ket_aksi']        = $aksiU;
            $xPo['ket_detail']      = $detU;
            $xPo['ket_baca']        = (string) ($xPo['baca_teks'] ?? '');
            $xPo['ket_baca_status'] = (string) ($xPo['baca_status'] ?? '');
        }
    }
    unset($xPo);

    // Pembuat PO (Ketua Pelaksana) yang sedang login tidak perlu melihat namanya sendiri di kolom Judul (PIC) dan Keterangan (Pelaksana).
    $idSaya = (int) $this->getUserId();
    foreach ($daftarPo as &$xSaya) { $xSaya['pic_sendiri'] = ($idSaya > 0 && (int) ($xSaya['ketua_pelaksana_id'] ?? 0) === $idSaya) ? 1 : 0; }
    unset($xSaya);

    $f3->set('daftar_po', $daftarPo);
    // kolom Status PO tampil di Perlu Tindakan: Semua dan semua sub-tabnya (PO Masuk, Draft, Review, Revisi PPK BLU, Revisi, Ajuan Perbaikan, Menunggu TTD)
    $f3->set('kolom_status_po', in_array($tab, $untukKatim ? ['tindakan', 'masuk', 'draft', 'tinjau', 'ajuan', 'ttd'] : ['tindakan', 'perlu', 'masuk', 'revisi', 'ajuan', 'ttd'], true));
    $f3->set('kolom_alur', in_array($tab, ['semua', 'berjalan', 'disetujui', 'selesai'], true));   // kolom Status Alur & Keterangan hanya di tab Semua, Sedang Berjalan, PO Aktif, PO Selesai
    $f3->set('tab_aktif', $tab);
    $f3->set('q', $q);
    $f3->set('q_url', rawurlencode($q));
    $f3->set('tab_counts', $tabCounts);
    $f3->set('mode_layanan_saya', $modeSaya);   // Ketua Tim multi-layanan: opsi "Semua layanan saya" + chip layanan
    $chipSaya = [];
    if ($katimMulti) {
        foreach ($layananSaya as $sl) {
            $chipSaya[] = ['slug' => $sl, 'label' => $labelLayananLain[$sl], 'n' => \petunjuk_operasional\PoPeranKatim::hitungPerlu($this->db, $sl), 'aktif' => (!$modeSaya && $layananFilter === $sl)];
        }
    }
    $f3->set('layanan_saya_chip', $chipSaya);
    $f3->set('layanan_saya_total', array_sum(array_map(function ($x) { return (int) $x['n']; }, $chipSaya)));
    $f3->set('divisi', $modeSaya ? 'layanan_saya' : ($layananFilter !== '' ? $layananFilter : (($divisi === '' && !$isSuperadmin && $divRaw === 'semua') ? 'semua' : $divisi)));
    $f3->set('nilai_semua', $isSuperadmin ? '' : 'semua');   // nilai opsi "Semua Divisi": non-superadmin tanpa parameter = divisi sendiri, jadi "semua" harus eksplisit
    $f3->set('peringatan_index', $lain !== null ? $lain['peringatan'] : '');
    $f3->set('divisi_default', $isSuperadmin ? '' : ($katimMulti ? 'layanan_saya' : ($divisiTerkunci !== '' ? $divisiTerkunci : $layananTerkunci)));   // nilai filter Divisi saat halaman dibuka tanpa parameter (untuk tombol reset)
    $f3->set('bisa_pilih_divisi', true);   // semua peran memakai filter Divisi yang sama; divisi lain hanya bisa dilihat
    $f3->set('hanya_lihat_halaman', !$isSuperadmin && $divisiTerkunci !== '' && $divisi !== $divisiTerkunci);
    $f3->set('nama_divisi_tampilan', $namaDivisiTampilan);
    $f3->set('bulan_filter', $bulan);
    $f3->set('tahun_filter', $tahun);
    $f3->set('daftar_tahun', range($tahunSekarang + 1, $tahunSekarang - 4));
    $f3->set('tampilkan_semua', $modePeriode === 'semua');
    $f3->set('mode_periode', $modePeriode);
    // Ikut di semua tautan tab / halaman supaya pilihan periode terbawa
    $f3->set('semua_param', $modePeriode === 'semua' ? '&mode=semua' : ($modePeriode === 'rentang' ? '&mode=rentang&dari_b=' . $rDariB . '&dari_t=' . $rDariT . '&sampai_b=' . $rSampaiB . '&sampai_t=' . $rSampaiT : ''));
    $namaBln = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $optBln = function ($pilih) use ($namaBln) { $h = ''; for ($m = 1; $m <= 12; $m++) { $h .= '<option value="' . $m . '"' . ($m === (int) $pilih ? ' selected' : '') . '>' . $namaBln[$m] . '</option>'; } return $h; };
    $optThn = function ($pilih) use ($tahunSekarang) { $h = ''; for ($y = $tahunSekarang + 1; $y >= $tahunSekarang - 4; $y--) { $h .= '<option value="' . $y . '"' . ($y === (int) $pilih ? ' selected' : '') . '>' . $y . '</option>'; } return $h; };
    $f3->set('opt_dari_b', $optBln($rDariB)); $f3->set('opt_dari_t', $optThn($rDariT));
    $f3->set('opt_sampai_b', $optBln($rSampaiB)); $f3->set('opt_sampai_t', $optThn($rSampaiT));
    $labelPeriode = ($modePeriode === 'semua') ? 'Semua data'
        : (($modePeriode === 'rentang' && $rDariB === $rSampaiB && $rDariT === $rSampaiT) ? $namaBln[$rDariB] . ' ' . $rDariT : (($modePeriode === 'rentang') ? substr($namaBln[$rDariB], 0, 3) . ' ' . $rDariT . ' - ' . substr($namaBln[$rSampaiB], 0, 3) . ' ' . $rSampaiT : $namaBln[$bulan] . ' ' . $tahun));
    $f3->set('label_periode', $labelPeriode);
    $f3->set('info_periode', 'Periode: ' . $labelPeriode . '. Berlaku untuk Sedang Berjalan, PO Aktif, dan PO Selesai; PO Masuk, Draft, Revisi, Perlu Tindakan, dan Menunggu Tanda Tangan selalu tampil semua.');
    $f3->set('bulan_default', (int) date('n'));
    $f3->set('tahun_default', (int) date('Y'));
    $f3->set('halaman_saat_ini', $halamanSaatIni);
    $f3->set('total_halaman', $totalHalaman);
    // Daftar nomor halaman ala DataTables: 1 ... (sekitar halaman aktif) ... terakhir. n = 0 berarti titik-titik.
    $daftarHalaman = [];
    $tampilHalaman = [];
    for ($h = 1; $h <= $totalHalaman; $h++) {
        if ($h === 1 || $h === $totalHalaman || abs($h - $halamanSaatIni) <= 1) { $tampilHalaman[] = $h; }
    }
    $sebelum = 0;
    foreach ($tampilHalaman as $h) {
        if ($sebelum && $h - $sebelum > 1) { $daftarHalaman[] = ['n' => 0, 'aktif' => false]; }
        $daftarHalaman[] = ['n' => $h, 'aktif' => ($h === $halamanSaatIni)];
        $sebelum = $h;
    }
    $f3->set('daftar_halaman', $daftarHalaman);
    $f3->set('baris_awal', $totalBaris > 0 ? $offset + 1 : 0);
    $f3->set('baris_akhir', $totalBaris > 0 ? $offset + count($daftarPo) : 0);
    $f3->set('total_baris', $totalBaris);
    // Ketua Tim hanya melihat Perlu Tindakan + Sedang Berjalan + PO Aktif (tanpa PO Masuk / Draft), jadi Total Dokumen = jumlah ketiganya (sama dengan tab Semua)
    if ($katimUi) { $totalPoSemua = (int) $tabGlobal['tindakan'] + (int) $tabGlobal['berjalan'] + ($untukKatim ? 0 : (int) $tabGlobal['ttd']) + (int) $tabGlobal['disetujui'] + (int) $tabGlobal['selesai']; }
    $f3->set('total_po', $totalPoSemua);
    // Angka 4 kartu ringkasan di atas daftar (ikut filter divisi, gak kena filter bulan)
    // Kotak "Perlu Tindakan": Ketua Pelaksana / Superadmin = PO Masuk + Draft + Revisi; Ketua Tim = PO yang menunggu review / keputusan Anda
    $f3->set('total_perlu_tindakan', $katimUi ? $tabGlobal['tindakan'] : $tabGlobal['masuk'] + $tabGlobal['draft'] + $tabGlobal['revisi']);
    $f3->set('ket_perlu_tindakan',   $katimUi ? 'Menunggu review Anda' : 'PO masuk, draft &amp; revisi');
    $f3->set('tab_kartu_tindakan',   $katimUi ? 'tindakan' : ($layananFilter !== '' ? 'draft' : 'masuk'));
    $f3->set('tampil_tab_revisi',    !$katimUi);   // Ketua Tim (OPTI & Sertifikasi) tidak punya tab Revisi
    $f3->set('tampil_tab_pembuat',   !$katimUi);   // Ketua Tim tidak menyusun PO: tab PO Masuk & Draft disembunyikan
    $f3->set('tampil_tab_masuk',     (!$katimUi && $layananFilter === '') || ($untukKatim && $katimPic));   // "PO Masuk" hanya untuk OPTI (Lingkungan & Selulosa)
    $f3->set('tampil_modal_layanan', $isSuperadmin || $layananTerkunci !== '');   // modal pratinjau PO Pengujian / Sertifikasi
    $f3->set('total_berjalan',       $tabGlobal['berjalan']);
    $f3->set('tampil_tab_perlu',     !$katimUi);   // tab gabungan Perlu Tindakan (dengan sub-tab PO Masuk / Revisi / Menunggu Tanda Tangan) untuk pembuat PO
    $f3->set('perlu_aktif',          !$katimUi && in_array($tab, ['perlu', 'masuk', 'revisi', 'ajuan', 'ttd'], true));
    $f3->set('tampil_tab_ajuan',     $tampilTabAjuan);   // sub-tab Ajuan Perbaikan (Ketua Tim OPTI & pembuat PO OPTI)
    $f3->set('sub_katim',            $untukKatim);   // Ketua Tim OPTI: Perlu Tindakan punya sub-tab Semua / Review / Menunggu Tanda Tangan
    $f3->set('tindakan_aktif',       $untukKatim ? in_array($tab, ['tindakan', 'masuk', 'draft', 'tinjau', 'ajuan', 'ttd'], true) : ($tab === 'tindakan'));
    $f3->set('tampil_tab_ttd',       false);   // tab Menunggu Tanda Tangan dihapus: PO langsung Aktif setelah disetujui PPK BLU, PO bertanda tangan opsional
    $f3->set('tampil_tab_tindakan',  $katimUi || $isSuperadmin);   // tab Perlu Tindakan hanya untuk Ketua Tim / Superadmin
    $f3->set('tindakan_di_awal',     $katimUi);                    // Ketua Tim: tab pertama; Superadmin: sesudah Revisi
    $f3->set('tampil_posisi', in_array($tab, ['semua', 'perlu', 'tindakan', 'tinjau', 'ajuan', 'revisi', 'berjalan', 'ttd', 'disetujui', 'selesai'], true));
    $f3->set('aksi_ringkas', in_array($tab, ['semua', 'perlu', 'tindakan', 'tinjau', 'ajuan', 'revisi', 'berjalan', 'ttd', 'disetujui', 'selesai'], true));
    $f3->set('sembunyi_alur', in_array($tab, ['disetujui', 'selesai'], true));   // tab PO Aktif & PO Selesai: tanpa kolom Status Alur, PIC hanya di kolom Keterangan
    $f3->set('tampil_tab_selesai', $layananFilter === '');   // PO Selesai hanya untuk PO OPTI (punya Laporan Akhir)
    $f3->set('total_selesai', $tabGlobal['selesai']);
    $f3->set('filter_posisi', $posisiFilter);
    $f3->set('filter_jenis', $jenisFilter);
    $f3->set('filter_tindak', $tindakFilter);
    $f3->set('filter_ttd', $ttdFilter);
    $f3->set('ttd_n_semua', (int) $ttdHitung['semua']);
    $f3->set('ttd_n_ada', (int) $ttdHitung['ada']);
    $f3->set('ttd_n_belum', (int) $ttdHitung['belum']);
    $f3->set('filter_param', ($posisiFilter !== '' ? '&posisi=' . $posisiFilter : '') . ($jenisFilter !== '' ? '&jenis=' . $jenisFilter : '') . ($tindakFilter !== '' ? '&tindak=' . $tindakFilter : '') . ($ttdFilter !== '' ? '&ttd=' . $ttdFilter : ''));
    $f3->set('total_disetujui',      $tabGlobal['disetujui']);
    $f3->set('bisa_tambah_po', $role !== 'ketua_tim');
    $f3->set('bisa_upload_ttd', $isSuperadmin || $role === 'ketua_tim');   // upload PO bertanda tangan (sama dengan Tahap 8 detail order): Ketua Tim dan Superadmin
    // Tambah PO di atas: tidak untuk OPTI (Lingkungan & Selulosa). Role layanan hanya di layanannya sendiri; di layanan lain / Semua Divisi hanya melihat.
    $tombolTambahAtas = !in_array($divisi, ['selulosa', 'lingkungan'], true);
    if (!$isSuperadmin) {
        $tombolTambahAtas = $tombolTambahAtas && ($layananTerkunci !== '' ? $layananFilter === $layananTerkunci : $divisiTerkunci === '');
    }
    $f3->set('tombol_tambah_atas', $tombolTambahAtas);
    // Ketua Tim layanan non-OPTI (mis. Ketua Tim Sertifikasi) juga boleh Tambah PO; di OPTI (Lingkungan / Selulosa) tetap tidak.
    $f3->set('katim_tambah_atas', $role === 'ketua_tim' && $layananFilter !== '');
    // Tombol "Tambah PO Konsultansi" di atas daftar: selama digabung untuk PIC PO OPTI Lingkungan, setelah berdiri sendiri pindah ke PIC PO Konsultansi (hilang di Lingkungan). Superadmin: saat melihat divisi Konsultansi.
    $f3->set('tambah_konsultansi', $isSuperadmin ? ($layananFilter === 'konsultansi') : \petunjuk_operasional\PoKonsultansiController::penyusunKonsultansi($role, $this->getUserLayanan(), $this->isPjtLingkungan()));

    $this->render('katim_kerja/po-kegiatan/index.html', 'Petunjuk Operasional (PO)', ($divisiTerkunci && !$isSuperadmin) ? 'po_' . $divisiTerkunci : (($layananTerkunci !== '' && !$isSuperadmin && $peranPg !== 'katim' && $role !== 'ketua_tim') ? 'po_layanan' : 'po_kegiatan'));   // Ketua Tim Pengujian: menu sidebarnya 'po_kegiatan' (sama dengan Ketua Tim layanan lain), bukan 'po_layanan' milik Tim Kerja
}

    /**
     * GET /po-kegiatan/pilih
     * Halaman pemilihan jenis PO + pilih order + form PO (semua di satu
     * halaman, tanpa reload). Untuk jenis "Optimalisasi Pemanfaatan
     * Teknologi Industri" (OPTI). Jenis lain belum terintegrasi di sini.
     */
    public function pilihJenis($f3) {
        $this->requireAuth();

        $jenisPoList = [
            ['slug' => 'pengujian',           'label' => 'Pengujian',                                   'icon' => 'bi-clipboard2-data'],
            ['slug' => 'kalibrasi',           'label' => 'Kalibrasi',                                   'icon' => 'bi-speedometer2'],
            ['slug' => 'sertifikasi',         'label' => 'Sertifikasi',                                 'icon' => 'bi-patch-check'],
            ['slug' => 'pendampingan_teknis', 'label' => 'Pendampingan Teknis',                         'icon' => 'bi-people'],
            ['slug' => 'konsultansi',         'label' => 'Konsultansi',                                 'icon' => 'bi-chat-square-text'],
            ['slug' => 'opti',                'label' => 'Optimalisasi Pemanfaatan Teknologi Industri', 'icon' => 'bi-gear-wide-connected'],
            ['slug' => 'inspeksi',            'label' => 'Inspeksi',                                    'icon' => 'bi-search'],
            ['slug' => 'uji_profesiensi',     'label' => 'Uji Profisiensi',                             'icon' => 'bi-award'],
        ];

        // Role layanan (mis. tim_kerja_pengujian) hanya boleh memakai jenis PO layanannya; kartu lain ditampilkan redup & tidak bisa diklik
        $jenisTerkunci = $this->getUserRole() === 'tim_kerja_pengujian' ? 'pengujian' : ($this->isRoleSertifikasi() ? 'sertifikasi' : ($this->isTimPendampingan() ? 'pendampingan_teknis' : ($this->isTimKalibrasi() ? 'kalibrasi' : ($this->isTimProfisiensi() ? 'uji_profesiensi' : ($this->isTimInspeksi() ? 'inspeksi' : null)))));
        foreach ($jenisPoList as $k => $j) {
            $jenisPoList[$k]['terkunci'] = ($jenisTerkunci !== null && $j['slug'] !== $jenisTerkunci) ? 1 : 0;
            // Kartu Konsultansi mengikuti mode: digabung = PIC PO OPTI Lingkungan, berdiri sendiri = PIC PO Konsultansi (di Lingkungan terkunci); Superadmin selalu bisa
            if ($j['slug'] === 'konsultansi' && !$this->isSuperadmin() && !\petunjuk_operasional\PoKonsultansiController::penyusunKonsultansi($this->getUserRole(), $this->getUserLayanan(), $this->isPjtLingkungan())) { $jenisPoList[$k]['terkunci'] = 1; }
        }

        $divisi = $this->divisiDariRequest($f3);

$sqlOrder = "SELECT o.id, o.nomor_order, o.judul_kegiatan, o.tanggal_masuk, o.jenis_layanan_opti,
                    c.nmcustomer AS nama_mitra, COALESCE(NULLIF(o.alamat_klien, ''), NULLIF(c.alamatcustomer_baru, ''), c.alamatcustomer) AS alamat_mitra, c.pt_cv
             FROM order_layanan o
             JOIN tb_customer c ON o.id_customer = c.id_customer

             WHERE o.ketua_pelaksana_id IS NOT NULL
               AND o.status_tinjauan = 'layak'
               AND EXISTS (SELECT 1 FROM tb_surat_penawaran spd WHERE spd.order_id = o.id AND spd.status_respon_klien = 'deal')
               AND (
                   o.status_keuangan IN ('lunas', 'terbayar_sebagian')
                   OR EXISTS (SELECT 1 FROM tb_surat_penawaran sp WHERE sp.order_id = o.id AND sp.surat_kesanggupan_bayar IS NOT NULL AND sp.surat_kesanggupan_bayar <> '')
                   OR EXISTS (SELECT 1 FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.is_kesanggupan_bayar = 1 AND pb.status_verifikasi = 'terverifikasi')
               )
               AND (o.tanggal_spm_mulai IS NOT NULL OR o.tanggal_terima_sampel IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM po_kegiatan p WHERE p.order_id = o.id" . \PoSchema::bukanSertifikasi('p') . ")
               AND o.status NOT IN ('batal', 'ditolak', 'selesai')";
$paramsOrder = [];
$i = 1;


if ($divisi) {
    $sqlOrder .= " AND o.jenis_layanan_opti = ?";
    $paramsOrder[$i++] = $divisi;
}
if ($this->getUserRole() === 'tim_kerja') {
    $sqlOrder .= " AND o.ketua_pelaksana_id = ?";
    $paramsOrder[$i++] = (int) $this->getUserId();
}
$sqlOrder .= " ORDER BY o.id DESC";

$daftarOrder = $this->safeQuery($sqlOrder, $paramsOrder);

$f3->set('daftar_pegawai', $this->safeQuery('SELECT id_user, nama_user FROM tb_arsipuser ORDER BY nama_user ASC'));
$f3->set('nomor_po_saran', $this->generateNomorPo());
$f3->set('jenis_po_list', $jenisPoList);
$f3->set('daftar_order', $daftarOrder);
$f3->set('divisi', $divisi);

// Tombol "Kembali": kalau halaman ini dibuka dari daftar Petunjuk Operasional (?asal=petunjuk), balik ke sana
// (lengkap dengan filter layanannya), bukan ke daftar PO OPTI.
$kembaliUrl = '/po-kegiatan';
if ((string) $f3->get('GET.asal') === 'petunjuk') {
    $kembaliUrl = '/petunjuk-operasional';
    $layAsal = preg_replace('/[^a-z_]/', '', strtolower((string) $f3->get('GET.layanan')));
    if ($layAsal !== '') { $kembaliUrl .= '?layanan=' . $layAsal; }
}
$f3->set('kembali_url', $kembaliUrl);
$f3->set('konsultansi_mode', \KonsultansiMode::saatIni());   // strip "Atur Konsultansi" (khusus Superadmin) di halaman pilih jenis PO

$this->render('katim_kerja/po-kegiatan/pilih_jenis.html', 'Buat Petunjuk Operasional', $this->kunciMenuSidebarPo());
    }

    /**
     * GET /po-kegiatan/buat?order_id=@id
     * [Dipertahankan buat kompatibel ke belakang -- UI utama sekarang pakai
     * pilihJenis() di atas, bukan halaman ini lagi.]
     */
    public function create($f3) {
        $this->requireAuth();

        $orderId = (int) ($f3->get('GET.order_id') ?? 0);
        $orderData = $this->getOrderDenganMitra($orderId);

        if (!$orderData) {
            $this->setFlashError('Order tidak ditemukan.');
            $f3->reroute('/po-kegiatan/pilih?jenis=opti');
            return;
        }

        // Strict PIC User ID Binding:
        // Jika user adalah Tim Kerja dan ada Ketua Pelaksana yang ditunjuk:
        // HANYA Ketua Pelaksana tersebut yang berhak menyusun PO Kegiatan!
        $roleUser = (string) $this->getUserRole();
        $userIdAktif = (int) $this->getUserId();
        if (!$this->isSuperadmin() && !in_array($roleUser, ['tim_kerja', 'ketua_tim', 'tim_kerja_sertifikasi', 'tk_sertifikasi'], true)) {
            $this->setFlashError('Akses Ditolak: Anda tidak memiliki hak akses untuk menyusun PO Kegiatan.');
            $f3->reroute('/order/' . $orderId);
            return;
        }
        $ketupelId = (int) ($orderData['ketua_pelaksana_id'] ?? 0);
        if ($roleUser === 'tim_kerja' && !$this->isSuperadmin() && $ketupelId > 0 && $userIdAktif !== $ketupelId) {
            $this->setFlashError('Akses Ditolak: Anda bukan Ketua Pelaksana yang ditugaskan untuk menyusun PO Kegiatan order ini.');
            $f3->reroute('/order/' . $orderId);
            return;
        }

        if (($orderData['status_tinjauan'] ?? '') !== 'layak') {
            $this->setFlashError('Order ini belum dinyatakan layak (Tinjauan Kelayakan Teknis belum selesai).');
            $f3->reroute('/po-kegiatan/pilih?jenis=opti');
            return;
        }

        // Kalau sudah pernah dibuatkan PO, arahkan ke edit alih-alih bikin baru
        $existing = new PoKegiatan($this->db);
        $existing->load(['order_id = ?' . \PoSchema::bukanSertifikasi(''), $orderId]);
        if (!$existing->dry()) {
            $f3->reroute('/po-kegiatan/' . $existing->id . '/edit' . ((string) $f3->get('GET.dari') === 'order' ? '?embed=1&dari=order' : ''));
            return;
        }
        // PO baru boleh disusun kalau pembayaran sudah mulai (termin 1 pun cukup) dan SPM sudah aktif
        $syaratPo = $this->syaratPoTerpenuhi($orderId);
        if (!$syaratPo['ok']) {
            $pesanSyarat = 'Penerbitan PO belum bisa dibuka: ' . (!empty($syaratPo['pesan']) ? $syaratPo['pesan'] : 'syarat tahapan sebelumnya belum terpenuhi.');
            $this->logActivity($orderId, 'po', 'ditolak', 'Pembukaan form PO ditolak: ' . $pesanSyarat);

            // Jika diakses di dalam iframe (embed=1 atau dari=order), tampilkan pesan aman tanpa reroute untuk mencegah infinite reload loop!
            if ((string) $f3->get('GET.embed') === '1' || (string) $f3->get('GET.dari') === 'order') {
                echo '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="' . $f3->get('BASE') . '/public/css/bootstrap.min.css"></head><body class="p-3 bg-light"><div class="alert alert-warning m-0 shadow-xs"><strong>Perhatian:</strong> ' . htmlspecialchars($pesanSyarat, ENT_QUOTES, 'UTF-8') . '</div></body></html>';
                exit;
            }
            $this->setFlashError($pesanSyarat);
            $f3->reroute('/order/' . $orderId);
            return;
        }
        $f3->set('dari', ((string) $f3->get('GET.dari') === 'order') ? 'order' : '');   // dari Tahap 8 detail order (form tertanam di iframe)
        $tahunSekarang = (int) date('Y');
    $daftarTahun = [];
    for ($i = 0; $i < 5; $i++) { $daftarTahun[] = $tahunSekarang - $i; }
    $f3->set('daftar_tahun', $daftarTahun);

    $infoPembayaran = $this->getInfoPembayaranOtomatis($orderId, $orderData['status_keuangan'] ?? '');
$f3->set('info_pembayaran_json', json_encode($infoPembayaran, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
$f3->set('info_kesanggupan_json', json_encode($this->getTanggalKesanggupanBayar((int) $orderId), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
$f3->set('ringkasan_bayar_json', json_encode($this->getRingkasanPembayaran((int) $orderId), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $suratDasar = $this->suratDasarDariOrder($orderId);
        $jadwalAuto = $this->jadwalOtomatisDariOrder($orderData);
$f3->set('jadwal_auto', $jadwalAuto);
$f3->set('jadwal_auto_json', json_encode($jadwalAuto, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('surat_dasar', $suratDasar);
        $f3->set('surat_dasar_json', json_encode($suratDasar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));

        $f3->set('order', $orderData);
        $f3->set('po', null);
        $f3->set('po_json', 'null');
        // PO Selulosa memakai proposal (bukan surat masuk) sebagai acuan judul; "Lihat Surat Masuk" hanya untuk PO Lingkungan
        $f3->set('surat_masuk_terkait', (($orderData['jenis_layanan_opti'] ?? '') === 'selulosa') ? null : $this->getSuratMasukTerkait($orderData));
        $proposalTerkait = $this->getProposalTerkait($orderData);
        $f3->set('proposal_terkait', $proposalTerkait);
        $f3->set('judul_form_awal', $this->judulAwalForm('', $orderData, $proposalTerkait));
        $this->setPenandaJudul($proposalTerkait, $f3->get('surat_masuk_terkait'));
        // PO Selulosa dan Lingkungan: Penjelasan Ruang Lingkup terisi dari proposal order (ada penanda Sesuai Proposal)
        $f3->set('ruang_lingkup_proposal', $this->ruangLingkupDariProposal($orderData, $proposalTerkait));
        $f3->set('nomor_po_saran', $this->generateNomorPo());
        $f3->set('tahun_po_wajib', $this->tahunPoWajib(''));
        $f3->set('daftar_pegawai', $this->safeQuery('SELECT id_user, nama_user FROM tb_arsipuser ORDER BY nama_user ASC'));
        $f3->set('daftar_master_pelaksana_json', json_encode(
            $this->ambilMasterPelaksanaUntukPo($orderData['jenis_layanan_opti'] ?? ''),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
        ));
        $f3->set('daftar_jabatan_pelaksana_json', json_encode(
            $this->ambilJabatanPelaksanaUntukPo($orderData['jenis_layanan_opti'] ?? ''),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
        ));

        $nomor = $this->hitungNomorSection($orderData['jenis_layanan_opti'] ?? '');
        $f3->set('nomor_alat_bahan', $nomor['alat_bahan']);
        $f3->set('nomor_metoda', $nomor['metoda']);
        $f3->set('nomor_tim', $nomor['tim']);
        $f3->set('nomor_rab', $nomor['rab']);
        $f3->set('nomor_jadwal', $nomor['jadwal']);

        // Audit Tahap 7: PO dibuka/dikelola
        $sessionUser = $f3->get('SESSION.user') ?? [];
        $userId = (int)($sessionUser['id'] ?? ($this->getUserId() ?? 0));
        $userNama = $sessionUser['nama'] ?? ($sessionUser['nama_lengkap'] ?? 'Laboratorium / Tim Pelaksana');
        if ($userId > 0 && $orderId > 0) {
            \StageAudit::recordDibaca($this->db, $orderId, 7, $userId, $userNama, 'Laboratorium / Tim Pelaksana');
        }

        $this->render('katim_kerja/po-kegiatan/form.html', 'Buat Petunjuk Operasional', $this->kunciMenuSidebarPo());
    }

    /** GET /po-kegiatan/@id/edit */
    public function edit($f3, $params) {
        $this->requireAuth();

        $po = new PoKegiatan($this->db);
        $po->load(['id = ?', (int) $params['id']]);

        if ($po->dry()) {
            $this->setFlashError('PO tidak ditemukan.');
            $f3->reroute('/po-kegiatan');
            return;
        }

        // [BARU] Siapa boleh edit PO ini sekarang + konteks revisi ('' | 'review' | 'ppk')
        $konteksRevisi = '';
        if (class_exists('PoRevisiPpkController')) {
            list($bolehEdit, $pesanEdit, $konteksRevisi) = \PoRevisiPpkController::izinEdit(
                $this->db, (int) $po->id, (string) $this->getUserRole(), $this->getUserRole() === 'superadmin', (int) $this->getUserId()
            );
            if (!$bolehEdit) {
                $this->setFlashError($pesanEdit);
                $f3->reroute('/po-kegiatan/daftar');   // revisi PPK BLU kini dikelola dari Daftar Review PO
                return;
            }
        }
        // Ketua Pelaksana membuka form revisi: permintaan revisi dicatat "sudah dibuka" (sekali saja; sama dengan saat dia membukanya dari Daftar Review PO)
        if ($konteksRevisi === 'review' && $po->exists('status_review') && (string) $po->status_review === 'perlu_revisi') {
            try {
                $this->db->exec(
                    "UPDATE po_kegiatan p JOIN order_layanan o ON o.id = p.order_id SET p.minta_dibaca_at = NOW()
                      WHERE p.id = ? AND p.status_review = 'perlu_revisi' AND p.minta_dibaca_at IS NULL AND o.ketua_pelaksana_id = ?",
                    [1 => (int) $po->id, 2 => (int) $this->getUserId()]
                );
            } catch (\Throwable $eBaca) { /* kolom jejak baca belum ada: abaikan */ }
        }
        // Ketua Pelaksana membuka form revisi hasil disposisi Ketua Tim (revisi PPK BLU): tercatat "sudah dibuka" (ppk_dibaca_at), sekali per kiriman
        if ($konteksRevisi === 'ppk' && $po->exists('ppk_status') && (string) $po->ppk_status === 'ketupel_kerja') {
            try {
                $uidBaca = (int) $this->getUserId();
                $adaCadBaca = $po->exists('pic_cadangan_id');
                $diubahBaca = $this->db->exec(
                    "UPDATE po_kegiatan p JOIN order_layanan o ON o.id = p.order_id SET p.ppk_dibaca_at = NOW()
                      WHERE p.id = ? AND p.ppk_status = 'ketupel_kerja' AND p.ppk_dibaca_at IS NULL AND p.validasi_keuangan_at IS NULL AND " . ($adaCadBaca ? "COALESCE(p.pic_cadangan_id, o.ketua_pelaksana_id)" : "o.ketua_pelaksana_id") . " = ?",
                    [1 => (int) $po->id, 2 => $uidBaca]
                );
                if ((int) $diubahBaca > 0 && class_exists('PoReviewController')) {
                    $namaBaca = isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : (isset($_SESSION['nama_user']) ? $_SESSION['nama_user'] : 'Ketua Pelaksana');
                    \PoReviewController::catatPesanSistem($this->db, (int) $po->id, $uidBaca, 'pembuat', $namaBaca . ' (Ketua Pelaksana) membaca disposisi revisi dari Ketua Tim.');
                }
            } catch (\Throwable $eBacaPpk) { /* kolom jejak baca belum ada: abaikan */ }
        }
        $f3->set('revisi_konteks', $konteksRevisi);
        // Ketua Tim mengedit saat mereview hasil revisi PPK BLU (bukan review PO biasa): tombol "Simpan dan setujui" tidak berlaku
        $f3->set('revisi_ppk_katim', $konteksRevisi === 'katim' && $po->exists('ppk_status') && (string) $po->ppk_status === 'katim_review');

        $orderData = $this->getOrderDenganMitra((int) $po->order_id);
        $poData = $po->cast();

        // [BARU] Nomor PO yang ditampilin di view ngambil langsung dari
        // po_nomor_urut.detail_nomor (sumber aslinya), bukan dari po_kegiatan.nomor_po
        // -- biar selalu sinkron sama tabel master, walaupun nomor_po cuma salinan.
        if (!empty($poData['id_nomor_urut'])) {
            $rowNomor = $this->safeQuery(
                'SELECT detail_nomor FROM po_nomor_urut WHERE id = ?',
                [1 => (int) $poData['id_nomor_urut']]
            );
            if (!empty($rowNomor[0]['detail_nomor'])) {
                $poData['nomor_po'] = $rowNomor[0]['detail_nomor'];
            }
        }

        $tahunSekarang = (int) date('Y');
    $daftarTahun = [];
    for ($i = 0; $i < 5; $i++) { $daftarTahun[] = $tahunSekarang - $i; }
    $f3->set('daftar_tahun', $daftarTahun);

    $infoPembayaran = $this->getInfoPembayaranOtomatis((int) $po->order_id, $orderData['status_keuangan'] ?? '');
    $f3->set('info_pembayaran_json', json_encode($infoPembayaran, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    $f3->set('info_kesanggupan_json', json_encode($this->getTanggalKesanggupanBayar((int) $po->order_id), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    $f3->set('ringkasan_bayar_json', json_encode($this->getRingkasanPembayaran((int) $po->order_id), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $suratDasar = $this->suratDasarDariOrder((int) $po->order_id);
        $jadwalAuto = $this->jadwalOtomatisDariOrder($orderData);
$f3->set('jadwal_auto', $jadwalAuto);
$f3->set('jadwal_auto_json', json_encode($jadwalAuto, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('surat_dasar', $suratDasar);
        $f3->set('surat_dasar_json', json_encode($suratDasar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));

        $f3->set('order', $orderData ?: null);
        $f3->set('po', $poData);
        $f3->set('po_json', json_encode($poData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        $f3->set('tahun_po_wajib', $this->tahunPoWajib((string) ($poData['nomor_po'] ?? '')));
        $f3->set('surat_masuk_terkait', ($orderData && ($orderData['jenis_layanan_opti'] ?? '') !== 'selulosa') ? $this->getSuratMasukTerkait($orderData) : null);
        $proposalTerkait = $orderData ? $this->getProposalTerkait($orderData) : null;
        $f3->set('proposal_terkait', $proposalTerkait);
        $f3->set('judul_form_awal', $this->judulAwalForm((string) ($poData['judul_kegiatan'] ?? ''), $orderData ?: [], $proposalTerkait));
        $this->setPenandaJudul($proposalTerkait, $f3->get('surat_masuk_terkait'));
        $f3->set('ruang_lingkup_proposal', $this->ruangLingkupDariProposal($orderData ?: [], $proposalTerkait));
        $f3->set('daftar_pegawai', $this->safeQuery('SELECT id_user, nama_user FROM tb_arsipuser ORDER BY nama_user ASC'));
        $f3->set('daftar_master_pelaksana_json', json_encode(
            $this->ambilMasterPelaksanaUntukPo($orderData['jenis_layanan_opti'] ?? ''),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
        ));
        $f3->set('daftar_jabatan_pelaksana_json', json_encode(
            $this->ambilJabatanPelaksanaUntukPo($orderData['jenis_layanan_opti'] ?? ''),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
        ));

        $nomor = $this->hitungNomorSection($orderData['jenis_layanan_opti'] ?? '');
        $f3->set('nomor_alat_bahan', $nomor['alat_bahan']);
        $f3->set('nomor_metoda', $nomor['metoda']);
        $f3->set('nomor_tim', $nomor['tim']);
        $f3->set('nomor_rab', $nomor['rab']);
        $f3->set('nomor_jadwal', $nomor['jadwal']);

        // Audit Tahap 7: PO dibuka/diedit
        $sessionUser = $f3->get('SESSION.user') ?? [];
        $userId = (int)($sessionUser['id'] ?? ($this->getUserId() ?? 0));
        $userNama = $sessionUser['nama'] ?? ($sessionUser['nama_lengkap'] ?? 'Laboratorium / Tim Pelaksana');
        $poOrderId = (int)($po->order_id ?? 0);
        if ($userId > 0 && $poOrderId > 0) {
            \StageAudit::recordDibaca($this->db, $poOrderId, 7, $userId, $userNama, 'Laboratorium / Tim Pelaksana');
        }

        // [FIX] Dibawa dari query string (?dari=daftar) pas link edit-nya datang dari
        // halaman "Daftar Review PO"/"Diskusi PO" -- disimpan di hidden field form biar
        // kebawa lagi pas submit, jadi update() tau harus reroute balik ke mana.
        $dariValid = ['daftar', 'ppk', 'order', 'index'];
        $dari = (string) $f3->get('GET.dari');
        $f3->set('dari', in_array($dari, $dariValid, true) ? $dari : '');

        $this->render('katim_kerja/po-kegiatan/form.html', 'Edit Petunjuk Operasional', $this->kunciMenuSidebarPo());
    }

    /**
     * Tujuan sesudah simpan / kirim saat form PO tertanam di Tahap 8 detail order (hidden field dari = order):
     * PO terkirim -> detail order (halaman induk), draft -> tetap di form tertanam, belum tersimpan -> form baru tertanam.
     */
    /**
     * Pindah ke tujuan setelah simpan dari Tahap 8 detail order. Form ini berjalan di dalam iframe; kalau tujuannya halaman detail order
     * (/order/ID), halaman itu harus dimuat di jendela utama -- bukan di dalam iframe -- jadi balasannya skrip kecil yang memindahkan jendela utama.
     */
    protected function keTujuanDariOrder($f3, $url) {
        // Permintaan AJAX (dialog "Generate Nomor PO"): balas JSON lewat ONREROUTE, jangan HTML -- kalau tidak, browser
        // menganggap respons tidak valid padahal PO sudah tersimpan dan terkirim.
        if ($this->jsonMode) {
            $f3->reroute($url);
            return;
        }
        if (strpos((string) $url, '/order/') === 0) {
            $u = (string) $f3->get('BASE') . $url;
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html><head><meta charset="utf-8"><title>Memuat...</title></head><body>'
                . '<script>try{window.top.location.replace(' . json_encode($u) . ');}catch(e){window.location.replace(' . json_encode($u) . ');}</script>'
                . '<noscript><a href="' . htmlspecialchars($u, ENT_QUOTES, 'UTF-8') . '">Lanjut</a></noscript></body></html>';
            exit;
        }
        $f3->reroute($url);
    }

    protected function tujuanDariOrder($orderId, $poId, $status) {
        if ($poId > 0 && (string) $status !== '' && (string) $status !== 'draft') { return '/order/' . (int) $orderId; }
        if ($poId > 0) { return '/po-kegiatan/' . (int) $poId . '/edit?embed=1&dari=order'; }
        return '/po-kegiatan/buat?order_id=' . (int) $orderId . '&embed=1&dari=order';
    }

    /** POST /po-kegiatan/simpan */
    public function store($f3) {
        $this->siapkanBalasanJson($f3);
        $this->requireAuth();
        $rolePoStore = $this->getUserRole();
        if (!$this->isSuperadmin() && !in_array($rolePoStore, ['tim_kerja', 'ketua_tim', 'tim_kerja_sertifikasi', 'tk_sertifikasi', 'tim_kerja_pendampingan', 'tim_kerja_pengujian', 'tim_kerja_kalibrasi'], true)) {
            $this->setFlashError('Akses Ditolak: Pembuatan PO Kegiatan hanya dapat dilakukan oleh Tim Kerja / Ketua Tim terkait atau Superadmin.');
            $f3->reroute('/po-kegiatan');
            return;
        }
        $tabTujuan = '';
        $idBaru = 0;
        $statusBaru = '';

        try {
            $po = new PoKegiatan($this->db);
            $this->nomorBaruId = 0;
            $this->bind($po, $f3, false);
            $po->created_at = date('Y-m-d H:i:s');
            try {
                $po->save();
            } catch (\Throwable $eSimpan) {
                $this->lepasNomorBaru();   // gagal simpan -> nomor dikembalikan, urutan tidak bolong
                throw $eSimpan;
            }

            // [BARU] Kolom layanan diisi otomatis dari divisi order: 'opti-lingkungan' / 'opti-selulosa'.
            \PoSchema::tandaiLayananOpti($this->db, (int) $po->id, (int) $po->order_id);

            \PoReviewController::tandaiDikirim($this->db, (int) $po->id, (int) $this->getUserId(), ($this->isKetuaTim() && !$this->isSuperadmin()), (string) ($_SESSION['nama_user'] ?? ''));

            // Notifikasi ke Tim Mitra TIDAK dikirim di sini lagi: PO baru masuk ke Mitra setelah
            // Ketua Tim menyetujui dan Humas memverifikasi (lihat PoHumasController::verifikasi()).

            $this->setFlashSuccess($f3->get('POST.aksi') === 'kirim'
                ? 'PO berhasil dibuat dan dikirim.'
                : 'PO berhasil disimpan sebagai draft.');
            $this->berhasilAjax = true;
            $this->nomorAjax = (string) $po->nomor_po;
            $tabTujuan = ((string) $po->status === 'terkirim') ? 'terkirim' : 'draft';
            $idBaru = (int) $po->id;
            $statusBaru = (string) $po->status;
        } catch (\Exception $e) {
            $this->lepasNomorBaru();
            $this->setFlashError('Gagal menyimpan PO: ' . $e->getMessage());
        }

        if ((string) $f3->get('POST.dari') === 'order') {
            $this->keTujuanDariOrder($f3, $this->tujuanDariOrder((int) $f3->get('POST.order_id'), $idBaru, $statusBaru));
            return;
        }
        $tujuan = $this->urlDaftarPoDariOrder((int) $f3->get('POST.order_id'));
        $f3->reroute($tabTujuan !== '' ? $this->denganTab($tujuan, $tabTujuan) : $tujuan);
    }

    /** POST /po-kegiatan/@id/update */
        /** Permintaan datang dari form revisi (bukan pengiriman pertama)? Pengiriman pertama tidak membawa kirim_setelah. */
        protected function isRevisiHalaman($f3) { return (string) $f3->get('POST.kirim_setelah') === '1'; }

        /** POST /po-kegiatan/@id/update */
        public function update($f3, $params) {
            $this->requireAuth();

            // [BARU] "Simpan dan kirim" dari form revisi: dikirim lewat fetch (X-Requested-With) + kirim_setelah=1.
            // Balasannya JSON; pengiriman (kirim-revisi / kirim-ppk / kirim-katim) dipanggil browser sesudah simpan berhasil.
            $ajaxKirim = ((string) $f3->get('POST.kirim_setelah') === '1')
                && strtolower((string) (isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? $_SERVER['HTTP_X_REQUESTED_WITH'] : '')) === 'xmlhttprequest';
            $berhasilSimpan = false;
            $galatSimpan = '';
            if (!$ajaxKirim) { $this->siapkanBalasanJson($f3); }
    
            $po = new PoKegiatan($this->db);
            $po->load(['id = ?', (int) $params['id']]);
    
            if ($po->dry()) {
                if ($ajaxKirim) { $this->jsonSimpan(false, 'PO tidak ditemukan.', 404); }
                $this->setFlashError('PO tidak ditemukan.');
                $f3->reroute('/po-kegiatan');
                return;
            }
    
            $statusSebelum = (string) ($po->status ?? '');
    
            // [BARU] PO yang sedang direview Ketua Tim atau sudah disetujui tidak boleh diedit sembarangan
            // [UBAH] bolehEdit() diganti izinEdit(): sama aturannya, ditambah revisi PPK BLU.
            $konteksRevisi = '';
            if (class_exists('PoRevisiPpkController')) {
                list($boleh, $pesan, $konteksRevisi) = \PoRevisiPpkController::izinEdit(
                    $this->db, (int) $po->id, (string) $this->getUserRole(), $this->getUserRole() === 'superadmin', (int) $this->getUserId()
                );
            } else {
                list($boleh, $pesan) = \PoReviewController::bolehEdit($this->db, (int) $po->id);
            }
            if ($boleh && (int) ($po->order_id ?? 0) > 0) {
                $poOrderId = (int) $po->order_id;
                $ordLockRows = $this->safeQuery('SELECT id, status, jenis_layanan_opti FROM order_layanan WHERE id = ? LIMIT 1', [1 => $poOrderId]);
                if (!empty($ordLockRows[0])) {
                    $ordLock = $ordLockRows[0];
                    if (strtolower(trim((string) ($ordLock['status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, $poOrderId)) {
                        $boleh = false;
                        $pesan = 'PO Kegiatan dikunci karena order layanan sudah selesai. Hubungi Superadmin untuk membuka izin koreksi.';
                    } elseif ($this->isKetuaTim() && !$this->isSuperadmin() && !$this->isKetuaTimForOrder($ordLock)) {
                        $boleh = false;
                        $pesan = 'Akses Ditolak: Order ini milik divisi OPTI lain dan di luar kewenangan Ketua Tim Anda.';
                    }
                }
            }

            if (!$boleh) {
                if ($ajaxKirim) { $this->jsonSimpan(false, $pesan, 403); }
                // Dialog "Generate Nomor PO" pada PO yang ternyata sudah terkirim (mis. klik sebelumnya sudah berhasil, tampilan belum diperbarui)
                if (!$this->isRevisiHalaman($f3) && in_array($statusSebelum, ['terkirim', 'disetujui_mitra', 'disetujui'], true) && (string) $f3->get('POST.aksi') === 'kirim') {
                    $this->galatBasi = true;
                    $pesan = 'PO ini sudah terkirim (kemungkinan dari klik sebelumnya), jadi nomornya tidak dibuat lagi. Halaman akan dimuat ulang supaya statusnya terbaru.';
                }
                $this->setFlashError($pesan);
                $f3->reroute('/po-kegiatan/daftar');
                return;
            }
            if ($ajaxKirim && !in_array($konteksRevisi, ['review', 'ppk', 'katim'], true)) {
                $this->jsonSimpan(false, 'PO ini tidak sedang dalam revisi, tidak ada yang bisa dikirim.', 422);
            }
            // [BARU] Saat draft dikirim, syarat order diperiksa ulang di server (Surat Penawaran DEAL, pembayaran sudah mulai, SPM aktif)
            if ((string) $f3->get('POST.aksi') === 'kirim' && $statusSebelum !== 'terkirim' && (int) ($po->order_id ?? 0) > 0) {
                $syaratKirim = $this->syaratPoTerpenuhi((int) $po->order_id);
                if (empty($syaratKirim['ok'])) {
                    $pesanKirim = 'PO belum bisa dikirim: ' . (!empty($syaratKirim['pesan']) ? $syaratKirim['pesan'] : 'syarat order belum terpenuhi.');
                    $this->logActivity((int) $po->order_id, 'po', 'ditolak', 'Pengiriman PO ditolak: ' . $pesanKirim);
                    if ($ajaxKirim) { $this->jsonSimpan(false, $pesanKirim, 422); }
                    $this->setFlashError($pesanKirim);
                    $f3->reroute('/po-kegiatan/daftar');
                    return;
                }
            }
            $sudahTerkirim = ($statusSebelum === 'terkirim');
            // jejak perubahan revisi PPK BLU: juga dicatat saat Ketua Tim memperbaiki langsung ketika mereview hasil revisi
            $catatPerubahanPpk = ($konteksRevisi === 'ppk') || ($konteksRevisi === 'katim' && $po->exists('ppk_status') && (string) $po->ppk_status === 'katim_review');

            // [BARU] Potret isi PO sebelum diubah (jejak perubahan, hanya revisi PPK BLU)
            $potretSebelum = [];
            if ($catatPerubahanPpk) {
                try { $potretSebelum = $this->siapkanDataPo($po, $this->getOrderDenganMitra((int) $po->order_id)); } catch (\Throwable $eSnap) { $potretSebelum = []; }
            }
    
            // [BARU] Tanda perubahan untuk pihak lawan: salinan dokumen sebelum diedit (hanya saat PO dalam siklus review Ketua Tim)
            $htmlSebelum = '';
            $dalamReview = ($statusSebelum === 'terkirim') && $po->exists('status_review') && in_array((string) $po->status_review, ['menunggu_review', 'direvisi', 'perlu_revisi'], true);
            if ($dalamReview) { try { $htmlSebelum = $this->htmlDokumenPo((int) $po->id); } catch (\Throwable $eHs) { $htmlSebelum = ''; } }

            try {
                $this->nomorBaruId = 0;
                $this->bind($po, $f3, true);
                if ($sudahTerkirim) { $po->status = 'terkirim'; }   // "Simpan draft" saat revisi tidak boleh melempar PO jadi draft
                $po->updated_at = date('Y-m-d H:i:s');
                try {
                    $po->save();
                } catch (\Throwable $eSimpan) {
                    $this->lepasNomorBaru();   // gagal simpan -> nomor dikembalikan
                    throw $eSimpan;
                }

                if ($dalamReview && $htmlSebelum !== '' && class_exists('PoReviewController')) {
                    try {
                        // penyunting: Ketua Pelaksana = pembuat; saat PO berstatus perlu revisi hanya pembuat yang menyunting (superadmin menggantikannya), selain itu Ketua Tim
                        $sisiEditor = ((string) $this->getUserRole() === 'tim_kerja' || (string) $po->status_review === 'perlu_revisi') ? 'pembuat' : 'katim';
                        \PoReviewController::catatBaselineEdit($this->db, (int) $po->id, $sisiEditor, $htmlSebelum, $this->htmlDokumenPo((int) $po->id));
                    } catch (\Throwable $eBl) { error_log('[po_baseline] catat edit gagal: ' . $eBl->getMessage()); }
                }

                // [BARU] Catat bagian PO yang berubah selama revisi PPK BLU
                if ($catatPerubahanPpk && !empty($potretSebelum)) {
                    try {
                        $potretSesudah = $this->siapkanDataPo($po, $this->getOrderDenganMitra((int) $po->order_id));
                        \PoRevisiPpkController::catatPerubahan($this->db, (int) $po->id, (int) $this->getUserId(), $potretSebelum, $potretSesudah);
                    } catch (\Throwable $ePerubahan) {
                        // jejak perubahan pelengkap
                    }
                }

                // [BARU] Draf yang baru dikirim: catat dikirim_at (sekali), pesan sistem, notifikasi ke Ketua Tim.
                // Aman dipanggil berulang, hanya bertindak kalau status 'terkirim' dan dikirim_at masih kosong.
                \PoReviewController::tandaiDikirim($this->db, (int) $po->id, (int) $this->getUserId(), ($this->isKetuaTim() && !$this->isSuperadmin()), (string) ($_SESSION['nama_user'] ?? ''));
    
                // [FIX] Dipanggil SETELAH save() berhasil. Sekarang hanya shim yang aman (tidak melakukan apa-apa).
                if (class_exists('PoReviewController')) {
                    try {
                        \PoReviewController::tandaiRevisiBilaPerlu($this->db, (int) $po->id, (int) $this->getUserId());
                    } catch (\Exception $eRevisi) {
                        // catatan revisi bersifat pelengkap -- jangan gagalkan penyimpanan PO
                    }
                }
    
                $berhasilSimpan = true;
                $this->berhasilAjax = true;
                $this->nomorAjax = (string) $po->nomor_po;
                if ($ajaxKirim) {
                    // flash tidak dipasang: halaman tujuan sesudah kirim tidak perlu pesan "tandai catatan"
                    // Ketua Tim "Simpan dan setujui" dari Tahap 8: jejak edit tetap dicatat (persetujuan dipanggil browser sesudah ini)
                    if ($konteksRevisi === 'katim') { $this->catatEditKatim($po); }
                } elseif ($konteksRevisi === 'katim') {
                    // [BARU] Ketua Tim mengedit sendiri saat review: status review tetap, pembuat diberi tahu lewat tab Alur + notifikasi
                    $this->catatEditKatim($po);
                    $this->setFlashSuccess('Perubahan PO disimpan. PO tetap menunggu review Anda.');
                } elseif ($konteksRevisi !== '') {
                    $this->setFlashSuccess('Perubahan PO disimpan. Tandai catatan yang sudah diperbaiki, lalu kirim revisi.');
                } else {
                $this->setFlashSuccess($f3->get('POST.aksi') === 'kirim'
                    ? 'PO berhasil diperbarui dan dikirim.'
                    : 'PO berhasil diperbarui sebagai draft.');
                }
            } catch (\Exception $e) {
                $this->lepasNomorBaru();
                $galatSimpan = 'Gagal memperbarui PO: ' . $e->getMessage();
                if (!$ajaxKirim) { $this->setFlashError($galatSimpan); }
            }

            if ($ajaxKirim) {
                $this->jsonSimpan($berhasilSimpan, $berhasilSimpan ? 'Perubahan PO disimpan.' : ($galatSimpan !== '' ? $galatSimpan : 'Gagal memperbarui PO.'), $berhasilSimpan ? 200 : 500);
            }
    
            // [FIX] Kalau edit ini datang dari halaman "Daftar Review PO"/"Diskusi PO"
            // (hidden field 'dari' = 'daftar'), reroute balik ke situ -- bukan ke daftar PO
            // per-divisi yang biasa.
            if ((string) $f3->get('POST.dari') === 'order') {
                $this->keTujuanDariOrder($f3, $this->tujuanDariOrder((int) $po->order_id, (int) $po->id, $berhasilSimpan ? (string) $po->status : 'draft'));
                return;
            }
            if ((string) $f3->get('POST.dari') === 'daftar') {
                $f3->reroute('/po-kegiatan/daftar');
                return;
            }
            // [BARU] Edit dibuka dari halaman /po-kegiatan (panel review) -> balik ke halaman itu, bukan ke detail order
            if ((string) $f3->get('POST.dari') === 'index') {
                $f3->reroute('/po-kegiatan');
                return;
            }
            // [BARU] Edit dari revisi PPK BLU -> balik ke panel revisinya; menutup panel kembali ke Daftar Review PO
            if ((string) $f3->get('POST.dari') === 'ppk') {
                $f3->reroute('/po-revisi-ppk?buka=' . (int) $po->id . '&dari=daftar');
                return;
            }
            // [BARU] Edit PO yang sedang direview/direvisi tetapi dibuka dari halaman lain (mis. daftar PO per order):
            // balik ke Daftar Review PO / panel revisi PPK BLU, bukan ke halaman daftar PO biasa tempat tombol Buat PO.
            if ($konteksRevisi === 'ppk') {
                $f3->reroute('/po-revisi-ppk?buka=' . (int) $po->id . '&dari=daftar');
                return;
            }
            if ($konteksRevisi === 'review' || $konteksRevisi === 'katim') {
                $f3->reroute('/po-kegiatan/daftar');
                return;
            }
    
            $tujuanDaftar = $this->urlDaftarPoDariOrder((int) $f3->get('POST.order_id'));
            if ($berhasilSimpan) { $tujuanDaftar = $this->denganTab($tujuanDaftar, ((string) $po->status === 'terkirim') ? 'terkirim' : 'draft'); }
            $f3->reroute($tujuanDaftar);
        }

    /* ============================================================ */
    /*  RAB dari file Excel                                          */
    /* ============================================================ */

    /** Lokasi berkas Excel RAB di server; string kosong bila token tidak valid. */
    public static function rabExcelJalur($token) {
        $token = (string) $token;
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) { return ''; }
        return dirname(__DIR__, 2) . '/storage/rab_excel/' . $token . '.xlsx';
    }

    /** Ambil data "sumber Excel" dari isian form (token berkas + ringkasan pengecekan), sudah dibersihkan. */
    protected function rabExcelSumberDariPost($post) {
        $tok = (string) ($post['rab_excel_token'] ?? '');
        $path = self::rabExcelJalur($tok);
        if ($path === '' || !is_file($path)) { return null; }
        $info = json_decode((string) ($post['rab_excel_info'] ?? ''), true);
        if (!is_array($info)) { $info = []; }
        $potong = function ($v, $n) { return mb_substr(trim((string) $v), 0, $n); };
        $hasil = [
            'tipe'  => 'excel',
            'token' => $tok,
            'nama'  => $potong($post['rab_excel_nama'] ?? 'RAB.xlsx', 200),
            'waktu' => (isset($info['waktu']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $info['waktu'])) ? (string) $info['waktu'] : date('Y-m-d H:i:s'),
            'total_pengeluaran' => (float) ($info['total_pengeluaran'] ?? 0),
            'total_penerimaan'  => (float) ($info['total_penerimaan'] ?? 0),
            'kategori' => [],
            'koreksi'  => [],
            'masalah'  => [],
            'sheets'   => [],
        ];
        // ukuran huruf dasar tabel Excel di dokumen PO (sama dengan yang dipakai di Pratinjau dokumen)
        if (isset($info['fs']) && is_numeric($info['fs']) && $info['fs'] >= 6 && $info['fs'] <= 20) { $hasil['fs'] = round((float) $info['fs'], 1); }
        foreach (array_slice(is_array($info['sheets'] ?? null) ? $info['sheets'] : [], 0, 20) as $sn) {
            if (is_string($sn) && trim($sn) !== '') { $hasil['sheets'][] = $potong($sn, 80); }
        }
        foreach (array_slice(is_array($info['kategori'] ?? null) ? $info['kategori'] : [], 0, 40) as $k) {
            if (!is_array($k)) { continue; }
            $hasil['kategori'][] = [
                'nama'  => $potong($k['nama'] ?? '', 150),
                'form'  => (float) ($k['form'] ?? 0),
                'rekap' => (isset($k['rekap']) && $k['rekap'] !== null && $k['rekap'] !== '') ? (float) $k['rekap'] : null,
            ];
        }
        foreach (array_slice(is_array($info['koreksi'] ?? null) ? $info['koreksi'] : [], 0, 60) as $k) {
            if (!is_array($k)) { continue; }
            $hasil['koreksi'][] = ['sheet' => $potong($k['sheet'] ?? '', 80), 'baris' => (int) ($k['baris'] ?? 0), 'catatan' => $potong($k['catatan'] ?? '', 250)];
        }
        foreach (array_slice(is_array($info['masalah'] ?? null) ? $info['masalah'] : [], 0, 60) as $k) {
            if (!is_array($k)) { continue; }
            $hasil['masalah'][] = ['sheet' => $potong($k['sheet'] ?? '', 80), 'baris' => (int) ($k['baris'] ?? 0), 'pesan' => $potong($k['pesan'] ?? '', 250)];
        }
        return $hasil;
    }

    protected function rabExcelJson($data, $status = 200) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }

    /** POST /po-rab-excel/baca -- terima file .xlsx, simpan, baca, dan kembalikan hasil bacaan (JSON). */
    public function rabExcelBaca($f3) {
        $this->requireAuth();
        $f = isset($_FILES['berkas']) ? $_FILES['berkas'] : null;
        if (!$f || !isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
            $kode = $f && isset($f['error']) ? (int) $f['error'] : UPLOAD_ERR_NO_FILE;
            $pesan = ($kode === UPLOAD_ERR_INI_SIZE || $kode === UPLOAD_ERR_FORM_SIZE) ? 'Ukuran file melebihi batas unggah server (maksimal 5 MB).'
                   : ($kode === UPLOAD_ERR_NO_FILE ? 'Belum ada file yang dipilih.' : 'File gagal diunggah. Coba lagi.');
            $this->rabExcelJson(['ok' => false, 'pesan' => $pesan], 422);
        }
        $nama = (string) ($f['name'] ?? 'RAB.xlsx');
        $ext = strtolower(pathinfo($nama, PATHINFO_EXTENSION));
        if ($ext === 'xls') { $this->rabExcelJson(['ok' => false, 'pesan' => 'Format .xls lama belum didukung. Buka di Excel, pilih Simpan Sebagai, lalu pilih format .xlsx.'], 422); }
        if ($ext !== 'xlsx') { $this->rabExcelJson(['ok' => false, 'pesan' => 'Hanya file Excel .xlsx yang bisa dibaca.'], 422); }
        if ((int) $f['size'] > \RabExcel::MAKS_UKURAN) { $this->rabExcelJson(['ok' => false, 'pesan' => 'Ukuran file terlalu besar (maksimal 5 MB).'], 422); }
        $kepala = @file_get_contents($f['tmp_name'], false, null, 0, 2);
        if ($kepala !== 'PK') { $this->rabExcelJson(['ok' => false, 'pesan' => 'Isi file bukan Excel .xlsx yang valid.'], 422); }

        $dir = dirname(__DIR__, 2) . '/storage/rab_excel';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        // berkas hanya boleh dibuka lewat aplikasi (yang mengecek hak akses), bukan lewat alamat langsung
        if (!is_file($dir . '/.htaccess')) { @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n"); }
        $token = bin2hex(random_bytes(16));
        $tujuan = $dir . '/' . $token . '.xlsx';
        if (!@move_uploaded_file($f['tmp_name'], $tujuan)) {
            $this->rabExcelJson(['ok' => false, 'pesan' => 'File tidak bisa disimpan di server. Periksa izin folder storage.'], 500);
        }
        try {
            $buku = \RabExcel::bacaBuku($tujuan);
            $an = \RabExcel::analisis($buku);
        } catch (\RuntimeException $e) {
            @unlink($tujuan);
            $this->rabExcelJson(['ok' => false, 'pesan' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            @unlink($tujuan);
            @error_log('[RabExcel] ' . $e->getMessage());
            $this->rabExcelJson(['ok' => false, 'pesan' => 'File tidak bisa dibaca. Pastikan bukan file rusak atau terkunci kata sandi.'], 500);
        }
        $this->rabExcelJson([
            'ok' => true, 'token' => $token,
            'nama' => mb_substr(preg_replace('/[\x00-\x1f\\\\\/]+/u', '', $nama), 0, 200),
            'ukuran' => (int) $f['size'], 'jumlah_sheet' => count($buku['sheets']),
            'hasil' => $this->rabExcelSiapkanHasil($an, $buku),
            'grid' => \RabExcel::gridDariBuku($buku),
        ]);
    }

    /** Hasil analisis -> bentuk untuk browser: tiap kategori membawa `form` (format form RAB), rincian kegiatan dibuang. */
    /** Nilai Kontrak dari baris berlabel "Nilai Kontrak" (angka paling kanan > 0 di baris itu, baris pertama dari atas). Dipakai bila tabel biaya tidak punya judul kolom yang dikenali. */
    protected static function nilaiKontrakDariBaris(array $buku) {
        foreach ($buku['sheets'] as $sh) {
            if (empty($sh['baris']) || !is_array($sh['baris'])) { continue; }
            $nos = array_keys($sh['baris']); sort($nos, SORT_NUMERIC);
            foreach ($nos as $no) {
                $cells = $sh['baris'][$no];
                if (!is_array($cells) || !$cells) { continue; }
                $ada = false;
                foreach ($cells as $v) { if (is_string($v) && preg_match('/\bnilai\s+kontrak\b/iu', preg_replace('/\s+/u', ' ', $v))) { $ada = true; break; } }
                if (!$ada) { continue; }
                $kol = array_keys($cells); rsort($kol, SORT_NUMERIC);
                foreach ($kol as $k) {
                    $v = $cells[$k];
                    if (is_string($v)) { $t = preg_replace('/[^0-9,.\-]/', '', $v); $t = str_replace('.', '', $t); $t = str_replace(',', '.', $t); $v = is_numeric($t) ? (float) $t : null; }
                    if (is_int($v) || is_float($v)) { if ($v > 0) { return (float) $v; } }
                }
            }
        }
        return null;
    }

    protected function rabExcelSiapkanHasil(array $an, $buku = null) {
        if ($buku && is_array($buku) && ($an['nilai_kontrak'] ?? null) === null) {
            try { $nkb = self::nilaiKontrakDariBaris($buku); if ($nkb !== null) { $an['nilai_kontrak'] = $nkb; } } catch (\Throwable $e) { /* tanpa Nilai Kontrak dari baris */ }
        }
        foreach ($an['kategori'] as $i => $k) { $an['kategori'][$i]['form'] = \RabExcel::keFormKategori($k); $an['kategori'][$i]['ringkas'] = \RabExcel::ringkasKategori($k); unset($an['kategori'][$i]['kegiatan']); }
        return $an;
    }

    /** GET /po-rab-excel/@token/grid -- isi Excel (sel-sel) + hasil bacaan, untuk dibuka lagi di editor tabel pada form. */
    public function rabExcelGrid($f3, $params) {
        $this->requireAuth();
        $path = self::rabExcelJalur($params['token'] ?? '');
        if ($path === '' || !is_file($path)) { $this->rabExcelJson(['ok' => false, 'pesan' => 'Berkas Excel tidak ditemukan di server. Unggah ulang file-nya.'], 404); }
        try {
            $buku = \RabExcel::bacaBuku($path);
            $an = \RabExcel::analisis($buku);
        } catch (\Throwable $e) {
            $this->rabExcelJson(['ok' => false, 'pesan' => 'Berkas tidak bisa dibaca. Unggah ulang file-nya.'], 422);
        }
        $this->rabExcelJson(['ok' => true, 'ukuran' => (int) @filesize($path), 'hasil' => $this->rabExcelSiapkanHasil($an, $buku), 'grid' => \RabExcel::gridDariBuku($buku)]);
    }

    /**
     * POST /po-rab-excel/hitung -- isi tabel yang sudah diedit di browser (JSON di field `data`) dihitung ulang.
     * simpan=1: hasil edit ditulis kembali ke berkas Excel di server (berkas awal disimpan sebagai <token>.asli.xlsx).
     */
    public function rabExcelHitung($f3) {
        $this->requireAuth();
        $token = (string) ($_POST['token'] ?? '');
        $path = self::rabExcelJalur($token);
        if ($path === '' || !is_file($path)) { $this->rabExcelJson(['ok' => false, 'pesan' => 'Berkas Excel tidak ditemukan di server. Unggah ulang file-nya.'], 404); }
        $data = json_decode((string) ($_POST['data'] ?? ''), true);
        try {
            $buku = \RabExcel::bukuDariGrid($data);
            // sheet yang dicentang pengguna saja yang dianalisis; berkas yang disimpan tetap memuat semua sheet
            $bukuAn = $buku;
            $pakai = json_decode((string) ($_POST['pakai'] ?? ''), true);
            if (is_array($pakai)) {
                $bukuAn = ['sheets' => array_values(array_filter($buku['sheets'], function ($sh) use ($pakai) { return in_array($sh['nama'], $pakai, true); }))];
            }
            $an = \RabExcel::analisis($bukuAn);
        } catch (\RuntimeException $e) {
            $this->rabExcelJson(['ok' => false, 'pesan' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            @error_log('[RabExcel hitung] ' . $e->getMessage());
            $this->rabExcelJson(['ok' => false, 'pesan' => 'Isi tabel tidak bisa dihitung.'], 500);
        }
        $ukuran = (int) @filesize($path);
        if ((string) ($_POST['simpan'] ?? '') === '1') {
            $asli = dirname($path) . '/' . $token . '.asli.xlsx';
            if (!is_file($asli)) { @copy($path, $asli); }
            $tmp = $path . '.tmp';
            try {
                \RabExcel::tulisXlsx($buku, $tmp);
                if (!@rename($tmp, $path)) { @unlink($tmp); throw new \RuntimeException('Berkas tidak bisa diperbarui. Periksa izin folder storage.'); }
            } catch (\RuntimeException $e) {
                @unlink($tmp);
                $this->rabExcelJson(['ok' => false, 'pesan' => $e->getMessage()], 500);
            }
            clearstatcache(true, $path); $ukuran = (int) @filesize($path);
        }
        $this->rabExcelJson(['ok' => true, 'ukuran' => $ukuran, 'hasil' => $this->rabExcelSiapkanHasil($an, $bukuAn)]);
    }

    /** GET /po-rab-excel/@token[?unduh=1] -- pratinjau (atau unduh) berkas Excel yang baru diunggah di form. */
    public function rabExcelLihat($f3, $params) {
        $this->requireAuth();
        $path = self::rabExcelJalur($params['token'] ?? '');
        \RabExcel::sajikan($path, 'RAB (pratinjau)', $f3->get('BASE') . '/po-rab-excel/' . (string) ($params['token'] ?? '') . '?unduh=1');
    }

    /** Balasan JSON untuk "Simpan dan kirim" (lihat update()). Mengakhiri request. */
    /* ===== Master Tim / Jabatan Pelaksana dari form PO OPTI: pegawai atau jabatan yang belum ada di master dicatat otomatis saat dipilih (logika bersama: PoMasterTim, sama dengan PO layanan lain) ===== */
    protected function cekAksesMasterTim() {
        $this->requireAuth();
        if (!($this->isSuperadmin() || \petunjuk_operasional\PoPeranKatim::penggunaPo($this->getUserRole()))) {
            $this->keluarMasterTim(403, ['ok' => false, 'message' => 'Hanya Superadmin, Ketua Tim, dan Tim Kerja yang bisa menambah master Tim Pelaksana.']);
            return false;
        }
        return true;
    }
    protected function divisiMasterTim($v) {
        $d = strtolower(trim((string) $v));
        return in_array($d, ['selulosa', 'lingkungan'], true) ? $d : '';
    }
    protected function keluarMasterTim($status, $data) {
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
    /** GET /po-kegiatan/master/pegawai?divisi=selulosa|lingkungan&q=nama */
    public function masterPegawai($f3) {
        if (!$this->cekAksesMasterTim()) { return; }
        $d = $this->divisiMasterTim($f3->get('GET.divisi'));
        if ($d === '') { $this->keluarMasterTim(422, ['ok' => false, 'message' => 'Divisi PO tidak dikenal.']); }
        $r = \PoMasterTim::pegawai($this->db, $d, (string) $f3->get('GET.q'));
        $this->keluarMasterTim($r[0], $r[1]);
    }
    /** POST /po-kegiatan/master/tim (divisi, id_user) */
    public function masterTimTambah($f3) {
        if (!$this->cekAksesMasterTim()) { return; }
        $d = $this->divisiMasterTim($f3->get('POST.divisi'));
        if ($d === '') { $this->keluarMasterTim(422, ['ok' => false, 'message' => 'Divisi PO tidak dikenal.']); }
        $r = \PoMasterTim::timTambah($this->db, $d, $f3->get('POST.id_user'), (int) $this->getUserId());
        $this->keluarMasterTim($r[0], $r[1]);
    }
    /** POST /po-kegiatan/master/jabatan (divisi, nama) */
    public function masterJabatanTambah($f3) {
        if (!$this->cekAksesMasterTim()) { return; }
        $d = $this->divisiMasterTim($f3->get('POST.divisi'));
        if ($d === '') { $this->keluarMasterTim(422, ['ok' => false, 'message' => 'Divisi PO tidak dikenal.']); }
        $r = \PoMasterTim::jabatanTambah($this->db, $d, (string) $f3->get('POST.nama'));
        $this->keluarMasterTim($r[0], $r[1]);
    }

    protected function jsonSimpan($ok, $pesan, $status = 200) {
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => (bool) $ok, 'pesan' => (string) $pesan], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** Jejak di tab Alur + notifikasi ke Ketua Pelaksana pembuat saat Ketua Tim mengedit PO yang sedang direview. */
    protected function catatEditKatim($po) {
        try {
            $uid = (int) $this->getUserId();
            $nama = 'Ketua Tim';
            try {   // tb_arsipuser ada di database Sekretariat
                $r = $this->dbSekretariat->exec('SELECT nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1', [1 => $uid]);
                if (!empty($r[0]['nama_user'])) { $nama = trim((string) $r[0]['nama_user']); }
            } catch (\Throwable $eNama) { /* nama generik */ }
            $o = $this->safeQuery('SELECT ketua_pelaksana_id FROM order_layanan WHERE id = ? LIMIT 1', [1 => (int) $po->order_id]);
            $pembuatId = !empty($o[0]['ketua_pelaksana_id']) ? (int) $o[0]['ketua_pelaksana_id'] : 0;
            \PoReviewController::catatPesanSistem($this->db, (int) $po->id, $uid, 'katim', $nama . ' (Ketua Tim) mengedit isi PO ini saat review.');
            if ($pembuatId > 0) {
                \PoReviewController::kabari($this->db, [$pembuatId], 'PO diedit Ketua Tim', 'PO ' . $po->nomor_po . ' diperbarui langsung oleh Ketua Tim saat review.');
            }
        } catch (\Throwable $e) {
            // jejak bersifat pelengkap, jangan gagalkan penyimpanan
        }
    }

    protected function formatRupiahBerkas($n) {
        return 'Rp ' . number_format((float) $n, 0, ',', '.');
    }

    protected function formatTanggalBerkas($s) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $s, $m)) { return '-'; }
        $bln = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Ags','Sep','Okt','Nov','Des'];
        return (int) $m[3] . ' ' . $bln[(int) $m[2] - 1] . ' ' . $m[1];
    }

    /** Sama persis dengan PembayaranOptiController::buatTokenBukti() -- kunci BUKTI_KEY yang sama. */
    protected function buatTokenBukti($id) {
        $secret = (string) $this->f3->get('BUKTI_KEY');
        if ($secret === '') { return (string) (int) $id; }
        $key = hash('sha256', $secret, true);
        $iv  = random_bytes(16);
        $enc = openssl_encrypt((string) (int) $id, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return rtrim(strtr(base64_encode($iv . $enc), '+/', '-_'), '=');
    }

    /** HTML dokumen PO (sama dengan pratinjau) tanpa catatan audit "dilihat". Dipakai untuk tanda perubahan antar pihak. */
    public function htmlDokumenPo($poId) {
        $f3 = \Base::instance();
        $lamaOrder = $f3->exists('order') ? $f3->get('order') : null;
        $lamaPo = $f3->exists('po') ? $f3->get('po') : null;
        try {
            $po = new PoKegiatan($this->db);
            $po->load(['id = ?', (int) $poId]);
            if ($po->dry()) { return ''; }
            $orderData = $this->getOrderDenganMitra((int) $po->order_id);
            $poData = $this->siapkanDataPo($po, $orderData);
            $f3->set('order', $orderData ?: null);
            $f3->set('po', $poData);
            return (string) \Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html');
        } catch (\Throwable $e) {
            return '';
        } finally {
            $f3->set('order', $lamaOrder);
            $f3->set('po', $lamaPo);
        }
    }

    /**
     * HTML dokumen PO dengan isi diganti salinan lama ($isi = kolom isi PO sebelum diubah, mis. potret ajuan perbaikan), tanpa menyimpan apa pun.
     * $rabHtmlLama (opsional) menggantikan tabel RAB Excel di dokumen. Dipakai sebagai pembanding sorotan perubahan PPK BLU untuk ajuan
     * yang dimulai sebelum salinan pembanding disimpan otomatis.
     */
    public function htmlDokumenPoDariSnapshot($poId, array $isi, $rabHtmlLama = null) {
        $f3 = \Base::instance();
        $lamaOrder = $f3->exists('order') ? $f3->get('order') : null;
        $lamaPo = $f3->exists('po') ? $f3->get('po') : null;
        try {
            $po = new PoKegiatan($this->db);
            $po->load(['id = ?', (int) $poId]);
            if ($po->dry()) { return ''; }
            foreach ($isi as $k => $v) { if ($po->exists($k)) { $po->set($k, $v); } }
            $orderData = $this->getOrderDenganMitra((int) $po->order_id);
            $poData = $this->siapkanDataPo($po, $orderData);
            if ($rabHtmlLama !== null && is_array($poData['rab_excel'] ?? null)) { $poData['rab_excel']['html'] = (string) $rabHtmlLama; }
            $f3->set('order', $orderData ?: null);
            $f3->set('po', $poData);
            return (string) \Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html');
        } catch (\Throwable $e) {
            return '';
        } finally {
            $f3->set('order', $lamaOrder);
            $f3->set('po', $lamaPo);
        }
    }

    /** GET /po-kegiatan/@id/preview -- fragment AJAX buat modal preview di index */
    public function previewFragment($f3, $params) {
        $po = new PoKegiatan($this->db);
        $po->load(['id = ?', (int) $params['id']]);
    
        if ($po->dry()) {
            http_response_code(404);
            echo '<div class="text-center text-danger py-5">PO tidak ditemukan.</div>';
            return;
        }
    
        $orderData = $this->getOrderDenganMitra((int) $po->order_id);
        $poData = $this->siapkanDataPo($po, $orderData);
    
        $f3->set('order', $orderData ?: null);
        $f3->set('po', $poData);
    
        // Audit Tahap 7: PO dilihat di modal preview
        $sessionUser = $f3->get('SESSION.user') ?? [];
        $userId = (int)($sessionUser['id'] ?? ($this->getUserId() ?? 0));
        $userNama = $sessionUser['nama'] ?? ($sessionUser['nama_lengkap'] ?? 'Laboratorium / Tim Pelaksana');
        $poOrderId = (int)($po->order_id ?? 0);
        if ($userId > 0 && $poOrderId > 0) {
            \StageAudit::recordDibaca($this->db, $poOrderId, 7, $userId, $userNama, 'Laboratorium / Tim Pelaksana');
        }

        echo \Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html');
    }

    /** GET /po-kegiatan/@id/cetak -- PDF PO ditampilkan di browser (pratinjau). */
    public function cetak($f3, $params) {
        $this->kirimPdfPo($f3, (int) $params['id'], false);
    }

    /**
     * GET /po-kegiatan/@id/unduh -- PDF PO yang sama, tapi langsung diunduh (Content-Disposition: attachment).
     * Route sengaja bukan ".../cetak": link yang mengandung "/cetak" dicegat layout dan dibuka di modal preview, bukan diunduh.
     */
    public function unduh($f3, $params) {
        $this->kirimPdfPo($f3, (int) $params['id'], true);
    }

    /**
     * PO dianggap FINAL bila sudah diverifikasi PPK BLU (validasi_keuangan_at terisi) atau status efektifnya 'disetujui'
     * (aturan yang sama dengan status efektif di daftar PO). Selain itu PDF diberi watermark DRAFT.
     */
    /**
     * Penanda APPROVE di blok tanda tangan dokumen PO.
     *  ketua = Ketua Tim sudah menyetujui PO (status_review = disetujui); kembali tanpa cap bila PO dikembalikan untuk revisi.
     *  ppk   = PPK BLU sudah memvalidasi (aturan yang sama dengan hilangnya watermark DRAFT).
     * @return array ['ketua' => bool, 'ppk' => bool]
     */
    protected function capPersetujuan($poId) {
        $hasil = ['ketua' => false, 'ppk' => false, 'kabalai' => false, 'ttd_ketua' => '', 'ttd_ppk' => '', 'ttd_kabalai' => ''];
        $baris = [];
        try {
            $r = $this->db->exec("SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => (int) $poId]);
            $baris = !empty($r) ? $r[0] : [];
            $hasil['ketua'] = !empty($baris) && (string) ($baris['status_review'] ?? '') === 'disetujui';
        } catch (\Throwable $e) {
            $hasil['ketua'] = false;
        }
        $ppkFinal = $hasil['ketua'] && $this->poSudahFinal($poId);
        // PPK BLU sudah memverifikasi dan PO menunggu Kepala Balai (ppk_status = 'kabalai'): validasi_keuangan_at baru terisi saat Kepala Balai verifikasi,
        // jadi di tahap ini PPK BLU dibaca dari ppk_validasi_at / ppk_validasi_by supaya cap APPROVE-nya sudah tampil.
        $ppkMenungguKb = !$ppkFinal && $hasil['ketua'] && !empty($baris) && (string) ($baris['ppk_status'] ?? '') === 'kabalai'
            && !empty($baris['ppk_validasi_by']) && trim((string) ($baris['ppk_validasi_at'] ?? '')) !== '' && strpos(trim((string) $baris['ppk_validasi_at']), '0000-00-00') !== 0;
        $hasil['ppk'] = $ppkFinal || $ppkMenungguKb;
        // Kepala Balai: cap muncul setelah dia memverifikasi PO (kabalai_validasi_at / _by terisi) dan PO sudah final (Aktif)
        $hasil['kabalai'] = $ppkFinal && !empty($baris['kabalai_validasi_by']) && trim((string) ($baris['kabalai_validasi_at'] ?? '')) !== '' && strpos(trim((string) $baris['kabalai_validasi_at']), '0000-00-00') !== 0;
        $hasil['waktu_kabalai'] = $hasil['kabalai'] ? (string) $baris['kabalai_validasi_at'] : '';
        // waktu approve (ditulis di bawah cap APPROVE pada pratinjau): Ketua Tim = disetujui_at, PPK BLU = validasi_keuangan_at
        $hasil['waktu_ketua'] = $hasil['ketua'] ? (string) ($baris['disetujui_at'] ?? '') : '';
        $hasil['waktu_ppk'] = $ppkFinal ? (string) ($baris['validasi_keuangan_at'] ?? '') : ($ppkMenungguKb ? (string) $baris['ppk_validasi_at'] : '');
        // [TTD DIGITAL] gambar TTD milik akun yang menekan Approve (disetujui_by = Ketua Tim, validasi_keuangan_by = PPK BLU). Belum upload = kosong.
        // Gambar TTD dibekukan per PO saat approve (PoTtdSnapshot), jadi dokumen lama tidak ikut berubah bila pemilik akun mengganti / menghapus TTD atau berhenti menjabat.
        if (class_exists('PoTtdSnapshot')) {
            if ($hasil['ketua'] && !empty($baris['disetujui_by'])) { $hasil['ttd_ketua'] = \PoTtdSnapshot::gambar($this->db, (int) $poId, 'ketua', (int) $baris['disetujui_by'], (string) ($baris['disetujui_at'] ?? '')); }
            if ($ppkMenungguKb) { $hasil['ttd_ppk'] = \PoTtdSnapshot::gambar($this->db, (int) $poId, 'ppk', (int) $baris['ppk_validasi_by'], (string) $baris['ppk_validasi_at']); }
            elseif ($hasil['ppk'] && !empty($baris['validasi_keuangan_by'])) { $hasil['ttd_ppk'] = \PoTtdSnapshot::gambar($this->db, (int) $poId, 'ppk', (int) $baris['validasi_keuangan_by'], (string) ($baris['validasi_keuangan_at'] ?? '')); }
            if ($hasil['kabalai']) { $hasil['ttd_kabalai'] = \PoTtdSnapshot::gambar($this->db, (int) $poId, 'kabalai', (int) $baris['kabalai_validasi_by'], (string) $baris['kabalai_validasi_at']); }
        } elseif (class_exists('TtdPenggunaController')) {
            if ($hasil['ketua'] && !empty($baris['disetujui_by'])) { $hasil['ttd_ketua'] = \TtdPenggunaController::dataUri((int) $baris['disetujui_by']); }
            if ($ppkMenungguKb) { $hasil['ttd_ppk'] = \TtdPenggunaController::dataUri((int) $baris['ppk_validasi_by']); }
            elseif ($hasil['ppk'] && !empty($baris['validasi_keuangan_by'])) { $hasil['ttd_ppk'] = \TtdPenggunaController::dataUri((int) $baris['validasi_keuangan_by']); }
            if ($hasil['kabalai']) { $hasil['ttd_kabalai'] = \TtdPenggunaController::dataUri((int) $baris['kabalai_validasi_by']); }
        }
        // [IZIN TTD] pemilik TTD yang mematikan "diizinkan dimunculkan di sistem": TTD-nya tidak ikut di dokumen orang lain. Pemilik sendiri tetap bisa memakainya.
        $hasil['blokir_ketua'] = false;
        $hasil['blokir_ppk'] = false;
        $hasil['blokir_kabalai'] = false;
        if (class_exists('TtdPenggunaController')) {
            $uidSaya = (int) $this->getUserId();
            foreach (['ketua' => 'disetujui_by', 'ppk' => 'validasi_keuangan_by', 'kabalai' => 'kabalai_validasi_by'] as $peranIzin => $kolIzin) {
                $pemilik = (int) ($baris[$kolIzin] ?? 0);
                if ($peranIzin === 'ppk' && $pemilik <= 0 && $ppkMenungguKb) { $pemilik = (int) $baris['ppk_validasi_by']; }   // tahap Kepala Balai: PPK BLU yang memverifikasi
                if ((string) $hasil['ttd_' . $peranIzin] !== '' && $pemilik > 0 && $pemilik !== $uidSaya && !\TtdPenggunaController::izinTampil($pemilik)) {
                    $hasil['ttd_' . $peranIzin] = '';
                    $hasil['blokir_' . $peranIzin] = true;
                }
            }
        }
        if ($this->modeDokumen === 'cetak') { $this->terapkanPilihanTtd($hasil, $baris, (int) $poId); }
        return $hasil;
    }

    /** [TTD DIGITAL] 'layar' = pratinjau (hanya cap APPROVE); 'cetak' = PDF / unduh (hanya TTD, bila dipilih). Diisi 'cetak' oleh kirimPdfPo. */
    protected $modeDokumen = 'layar';

    /** [TTD UNDUH] pilihan pengunduh di dialog: null = bawaan (ikut TTD yang ada), true = dengan TTD, false = tanpa TTD (kolom dikosongkan untuk tanda tangan basah). */
    protected $ttdPilihan = null;

    /** [TTD UNDUH] TTD sekali pakai (data URI PNG) milik pengunduh bila dia penandatangan PO ini. Hanya hidup selama satu permintaan, tidak disimpan. */
    protected $ttdSekaliUri = '';

    /** [TTD UNDUH] Baca pilihan ttd=1 / ttd=0 (GET atau POST) dan berkas ttd_sekali (opsional, hanya bila ttd=1). */
    protected function bacaPilihanTtd() {
        $p = null;
        if (isset($_POST['ttd'])) { $p = (string) $_POST['ttd']; } elseif (isset($_GET['ttd'])) { $p = (string) $_GET['ttd']; }
        $this->ttdPilihan = ($p === '0') ? false : (($p === '1') ? true : null);
        $this->ttdSekaliUri = '';
        if ($this->ttdPilihan !== true || empty($_FILES['ttd_sekali']) || !class_exists('TtdPenggunaController') || !function_exists('imagecreatefromstring')) { return; }
        $f = $_FILES['ttd_sekali'];
        if (!is_uploaded_file($f['tmp_name']) || (int) $f['error'] !== UPLOAD_ERR_OK || (int) $f['size'] > \TtdPenggunaController::MAKS_BYTE) { return; }
        $raw = @file_get_contents($f['tmp_name']);
        if ($raw === false || $raw === '') { return; }
        $warna = ((string) (isset($_POST['warna']) ? $_POST['warna'] : '') === 'hitam') ? [17, 24, 39] : [30, 58, 138];
        $hasil = \TtdPenggunaController::proses((string) $raw, 215, $warna);
        if (is_string($hasil) && $hasil !== '') { $this->ttdSekaliUri = 'data:image/png;base64,' . base64_encode($hasil); }
    }

    /**
     * [TTD UNDUH] Terapkan pilihan dialog ke gambar TTD (hanya mode 'cetak').
     *  tanpa (false)  : semua gambar dikosongkan, ruangnya tinggal untuk tanda tangan basah.
     *  dengan (true)  : gambar salinan PO dipakai; bila salinan kosong dan pengunduh adalah penandatangannya, dipakai TTD sekali pakai
     *                   (tidak disimpan) atau TTD akunnya (salinan PO ini ikut diisi).
     */
    protected function terapkanPilihanTtd(array &$hasil, array $baris, $poId) {
        if ($this->ttdPilihan === false) { $hasil['ttd_ketua'] = ''; $hasil['ttd_ppk'] = ''; $hasil['ttd_kabalai'] = ''; return; }
        if ($this->ttdPilihan !== true) { return; }
        $uid = (int) $this->getUserId();
        if ($uid <= 0) { return; }
        $peta = ['ketua' => ['disetujui_by', 'disetujui_at', 'ttd_ketua'], 'ppk' => ['validasi_keuangan_by', 'validasi_keuangan_at', 'ttd_ppk'], 'kabalai' => ['kabalai_validasi_by', 'kabalai_validasi_at', 'ttd_kabalai']];
        foreach ($peta as $peran => $k) {
            if (empty($hasil[$peran]) || (string) $hasil[$k[2]] !== '') { continue; }
            if ((int) (isset($baris[$k[0]]) ? $baris[$k[0]] : 0) !== $uid) { continue; }
            $uri = $this->ttdSekaliUri;
            $dariAkun = false;
            if ($uri === '' && class_exists('TtdPenggunaController')) { $uri = (string) \TtdPenggunaController::dataUri($uid); $dariAkun = ($uri !== ''); }
            if ($uri === '') { continue; }
            $hasil[$k[2]] = $uri;
            if ($dariAkun && class_exists('PoTtdSnapshot')) { \PoTtdSnapshot::isiUlang($this->db, $poId, $peran, $uid, (string) (isset($baris[$k[1]]) ? $baris[$k[1]] : ''), $uri); }
        }
    }

    /** GET /po-kegiatan/@id/ttd-info -- ringkasan TTD pada PO ini untuk dialog unduh (hanya ada / tidak ada, tanpa gambar). */
    public function ttdInfo($f3, $params) {
        $this->requireAuth();
        $poId = (int) (isset($params['id']) ? $params['id'] : 0);
        $hasil = ['ok' => false];
        try {
            $this->modeDokumen = 'layar';
            $cap = $this->capPersetujuan($poId);
            $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => $poId]);
            if (!empty($r)) {
                $uid = (int) $this->getUserId();
                $akun = ($uid > 0 && class_exists('TtdPenggunaController')) ? ((string) \TtdPenggunaController::dataUri($uid) !== '') : false;
                $peran = '';
                if (!empty($cap['ketua']) && (int) $r[0]['disetujui_by'] === $uid) { $peran = 'ketua'; }
                elseif (!empty($cap['ppk']) && (int) $r[0]['validasi_keuangan_by'] === $uid) { $peran = 'ppk'; }
                elseif (!empty($cap['kabalai']) && (int) ($r[0]['kabalai_validasi_by'] ?? 0) === $uid) { $peran = 'kabalai'; }
                $hasil = [
                    'ok' => true,
                    'ada_approve' => !empty($cap['ketua']) || !empty($cap['ppk']) || !empty($cap['kabalai']),
                    'ketua' => ['approve' => !empty($cap['ketua']), 'ada' => ((string) $cap['ttd_ketua'] !== '') || ($peran === 'ketua' && $akun), 'diblokir' => !empty($cap['blokir_ketua'])],
                    'ppk' => ['approve' => !empty($cap['ppk']), 'ada' => ((string) $cap['ttd_ppk'] !== '') || ($peran === 'ppk' && $akun), 'diblokir' => !empty($cap['blokir_ppk'])],
                    'kabalai' => ['approve' => !empty($cap['kabalai']), 'ada' => ((string) $cap['ttd_kabalai'] !== '') || ($peran === 'kabalai' && $akun), 'diblokir' => !empty($cap['blokir_kabalai'])],
                    'peran_saya' => $peran,
                    'punya_ttd_akun' => $akun,
                ];
            }
        } catch (\Throwable $e) {
            $hasil = ['ok' => false];
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($hasil, JSON_UNESCAPED_UNICODE);
        exit;
    }

    protected function poSudahFinal($poId) {
        try {
            $r = $this->db->exec("SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => (int) $poId]);
        } catch (\Throwable $e) {
            return false;
        }
        if (empty($r)) { return false; }
        $r = $r[0];
        $v = trim((string) (isset($r['validasi_keuangan_at']) ? $r['validasi_keuangan_at'] : ''));
        if ($v !== '' && strpos($v, '0000-00-00') !== 0) { return true; }
        return isset($r['status']) && (string) $r['status'] === 'disetujui';
    }

    /**
     * Watermark "DRAFT" besar miring di tengah setiap halaman + keterangan kecil di bawah.
     * Dipasang SETELAH $dompdf->render() lewat page_script, jadi tidak mengubah tata letak dokumen.
     */
    protected function pasangWatermarkDraft($dompdf) {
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
            // Canvas::text() menaruh pangkal garis dasar di (x, h - y - tinggiFontMentah) dan memutar searah jarum jam untuk sudut positif,
            // jadi sudut -45 = naik ke kanan. Titik awal dihitung supaya teks berpusat di tengah halaman.
            $tinggiMentah = $c->get_font_height($tebal, $ukuran) / $ratio;
            $rad = deg2rad(45);
            $tinggiHuruf = $ukuran * 0.72;
            $sx = $w / 2 - ($lebar / 2) * cos($rad) + ($tinggiHuruf / 2) * sin($rad);
            $sy = $h / 2 - ($lebar / 2) * sin($rad) - ($tinggiHuruf / 2) * cos($rad);
            $c->set_opacity(0.16);
            $c->text($sx, $h - $sy - $tinggiMentah, $teks, $tebal, $ukuran, [0.39, 0.45, 0.55], 0.0, 0.0, -45);
            $c->set_opacity(1.0);
            $ket = 'DOKUMEN DRAFT - belum disetujui PPK BLU';
            $c->text(($w - $c->get_text_width($ket, $biasa, 7.5)) / 2, $h - 30, $ket, $biasa, 7.5, [0.45, 0.5, 0.58]);
        });
    }

    protected function kirimPdfPo($f3, $poId, $unduh) {
        $this->bacaPilihanTtd();
        // [TTD UNDUH] unduhan atau pilihan eksplisit = mode cetak (gambar TTD bila dipilih, tanpa cap APPROVE); pratinjau tanpa pilihan = tampilan layar (cap APPROVE saja)
        $this->modeDokumen = ($unduh || $this->ttdPilihan !== null) ? 'cetak' : 'layar';
        $po = new PoKegiatan($this->db);
        $po->load(['id = ?', (int) $poId]);

        if ($po->dry()) {
            if ($unduh) {
                http_response_code(404);
                echo 'PO tidak ditemukan.';
                exit;
            }
            $this->setFlashError('PO tidak ditemukan.');
            $f3->reroute('/po-kegiatan');
            return;
        }

        $orderData = $this->getOrderDenganMitra((int) $po->order_id);
        $poData = $this->siapkanDataPo($po, $orderData);
        // Rapikan baris kosong di awal/akhir tiap poin (<br>, <p><br></p>, &nbsp;) supaya jarak di PDF sama seperti preview
        foreach (['dasar_lines', 'tujuan_lines', 'ruang_lingkup_deskripsi_lines', 'alat_bahan_lines', 'metoda_lines'] as $kunciLines) {
            if (empty($poData[$kunciLines]) || !is_array($poData[$kunciLines])) { continue; }
            foreach ($poData[$kunciLines] as $i => $baris) {
                $t = (string) ($baris['teks'] ?? '');
                $kosong = '(?:\s|&nbsp;|\x{00A0}|<br\s*\/?>|<p[^>]*>\s*(?:&nbsp;|<br\s*\/?>|\s)*<\/p>)+';
                $t = preg_replace('/^' . $kosong . '/iu', '', $t);
                $t = preg_replace('/' . $kosong . '$/iu', '', $t);
                $poData[$kunciLines][$i]['teks'] = $t;
            }
        }

        $f3->set('order', $orderData ?: null);
        $f3->set('po', $poData);
        $html = \Template::instance()->render('katim_kerja/po-kegiatan/cetak_pdf.html');

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Times-Roman');
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $final = $this->poSudahFinal((int) $po->id);
        if (!$final) { $this->pasangWatermarkDraft($dompdf); }

        $namaFile = 'PO-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $poData['nomor_po'] ?? $po->id) . ($final ? '' : '-DRAFT') . '.pdf';

        $dompdf->stream($namaFile, ['Attachment' => (bool) $unduh]);
        exit;
    }

    /** POST /po-kegiatan/preview-live -- render live preview fragment dari data form saat ini (tanpa save DB) */
    public function previewLive($f3) {
        $this->requireAuth();

        try {
            $po = new PoKegiatan($this->db);
            $orderId = (int) ($f3->get('POST.order_id') ?? 0);
            $poId = (int) ($f3->get('POST.po_id') ?? 0);
            if ($poId > 0) {
                $po->load(['id = ?', $poId]);
            }
            
            $this->bind($po, $f3, $poId > 0, true);
            
            $orderData = $this->getOrderDenganMitra($orderId);
            $poData = $this->siapkanDataPo($po, $orderData);

            $f3->set('order', $orderData ?: null);
            $f3->set('po', $poData);

            echo \Template::instance()->render('katim_kerja/po-kegiatan/preview_fragment.html');
        } catch (\Throwable $e) {
            header('HTTP/1.1 500 Internal Server Error');
            echo '<div class="text-white text-center py-4"><p class="text-danger fw-bold mb-1">Gagal Menyiapkan Pratinjau</p><small class="text-white-50">' . htmlspecialchars($e->getMessage()) . '</small></div>';
        }
    }

    /** POST /po-kegiatan/cetak-live -- render live PDF stream dari data form saat ini */
    public function cetakLive($f3) {
        $this->requireAuth();

        try {
            $po = new PoKegiatan($this->db);
            $orderId = (int) ($f3->get('POST.order_id') ?? 0);
            $poId = (int) ($f3->get('POST.po_id') ?? 0);
            if ($poId > 0) {
                $po->load(['id = ?', $poId]);
            }
            
            $this->bind($po, $f3, $poId > 0, true);
            
            $orderData = $this->getOrderDenganMitra($orderId);
            $poData = $this->siapkanDataPo($po, $orderData);

            $f3->set('order', $orderData ?: null);
            $f3->set('po', $poData);
            $html = \Template::instance()->render('katim_kerja/po-kegiatan/cetak_pdf.html');

            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'Times-Roman');

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            // PDF dari form: watermark DRAFT selama PO belum disetujui PPK BLU (PO baru / belum tersimpan selalu DRAFT)
            if (!($poId > 0 && $this->poSudahFinal($poId))) { $this->pasangWatermarkDraft($dompdf); }

            $namaFile = 'Preview-PO-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $poData['nomor_po'] ?: 'Draft') . '.pdf';
            $dompdf->stream($namaFile, ['Attachment' => false]);
            exit;
        } catch (\Throwable $e) {
            echo 'Gagal mencetak PDF: ' . htmlspecialchars($e->getMessage());
            exit;
        }
    }

protected function siapkanDataPo($po, $orderData) {
    $poData = $po->cast();

    // [BARU] Penanda DRAFT di pratinjau: tampil selama PO belum disetujui PPK BLU, hilang setelah disetujui (aturan sama dengan watermark PDF)
    $poData['sudah_final'] = !empty($poData['id']) && $this->poSudahFinal((int) $poData['id']);

    // [BARU] PO yang belum dikirim belum punya nomor: dokumen pratinjau/PDF memakai nomor sementara
    // dan tanggal hari ini (WIB). Nomor & tanggal resmi baru ada saat PO dikirim.
    $poData['belum_bernomor'] = empty($poData['nomor_po']);
    if ($poData['belum_bernomor']) {
        $hariIni = \PoSchema::hariIniWib();
        $poData['tanggal_po'] = $hariIni;
        $poData['nomor_po'] = 'DRAFT/PO/BBSPJIS/' . \PoSchema::angkaRomawi((int) substr($hariIni, 5, 2)) . '/' . substr($hariIni, 0, 4);
    }

    $rlDecoded = json_decode($poData['ruang_lingkup'] ?? '{}', true) ?: [];
    if (isset($rlDecoded[0])) { $rlDecoded = ['deskripsi' => '', 'items' => $rlDecoded]; }
    $poData['ruang_lingkup_deskripsi'] = $rlDecoded['deskripsi'] ?? '';
    $poData['ruang_lingkup_deskripsi_lines'] = $this->parsePerPointLines($poData['ruang_lingkup_deskripsi']);
    $poData['ruang_lingkup_items'] = $rlDecoded['items'] ?? [];

    $poData['dasar_lines']  = $this->parsePerPointLines($poData['dasar'] ?? '');
    $poData['tujuan_lines'] = $this->parsePerPointLines($poData['tujuan'] ?? '');
    $poData['alat_bahan_lines'] = $this->parsePerPointLines($poData['alat_bahan'] ?? '');
    $poData['metoda_lines']     = $this->parsePerPointLines($poData['metoda'] ?? '');
    $poData['bahan_kimia_items'] = json_decode($poData['bahan_kimia'] ?? '[]', true) ?: [];

    $kebutuhanRaw = json_decode($poData['kebutuhan_tambahan'] ?? '[]', true) ?: [];
    $kebutuhanHitung = [];
    foreach ($kebutuhanRaw as $kat) {
        $subtotal = 0; $items = [];
        foreach (($kat['items'] ?? []) as $it) {
            $jumlah = (float) ($it['jumlah'] ?? 0);
            $harga  = (float) ($it['harga'] ?? 0);
            $total  = $jumlah * $harga;
            $subtotal += $total;
            $items[] = array_merge($it, ['total' => $total]);
        }
        $kebutuhanHitung[] = ['nama' => $kat['nama'] ?? '', 'items' => $items, 'subtotal' => $subtotal];
    }

    $poData['tim_pelaksana'] = json_decode($poData['tim_pelaksana'] ?? '[]', true) ?: [];
    foreach ($poData['tim_pelaksana'] as $iTim => $tTim) {
        $poData['tim_pelaksana'][$iTim]['uraian_html'] = $this->uraianHtmlTampil(isset($tTim['uraian_tugas']) ? $tTim['uraian_tugas'] : '');
    }

    // [BARU] Blok tanda tangan dokumen (3 penandatangan dari master). PO lama yang belum punya data -> kolom kosong
    // ( ..... ) sampai penandatangannya dipilih di form.
    $ttdTersimpan = json_decode((string) ($poData['ttd_json'] ?? ''), true);
    $poData['ttd'] = \PoTtd::bersihkan(is_array($ttdTersimpan) ? $ttdTersimpan : [], \PoTtd::KOTA_BAWAAN);
    $cap = !empty($poData['id']) ? $this->capPersetujuan((int) $poData['id']) : ['ketua' => false, 'ppk' => false, 'kabalai' => false, 'ttd_ketua' => '', 'ttd_ppk' => '', 'ttd_kabalai' => ''];
    $poData['ttd_blok'] = \PoTtd::htmlBlok($poData['ttd'], \PoTtd::bulanTahun((string) ($poData['tanggal_po'] ?? '')), [
        'ketuaBawaan' => 'Ketua Tim Kerja',
        // tulisan APPROVE di ruang tanda tangan: Ketua Tim setelah menyetujui PO, PPK BLU setelah memvalidasi. Pratinjau form (tanpa id) tidak diberi cap.
        'cap' => !empty($poData['id']) ? $cap : [],
        // [TTD DIGITAL] gambar TTD milik akun yang approve; layar = TTD + cap APPROVE, cetak/PDF = hanya TTD
        'ttd' => !empty($poData['id']) ? ['ppk' => $cap['ttd_ppk'], 'ketua' => $cap['ttd_ketua'], 'kabalai' => $cap['ttd_kabalai']] : [],
        'waktu' => !empty($poData['id']) ? ['ppk' => (string) ($cap['waktu_ppk'] ?? ''), 'ketua' => (string) ($cap['waktu_ketua'] ?? ''), 'kabalai' => (string) ($cap['waktu_kabalai'] ?? '')] : [],
        'mode' => $this->modeDokumen,
    ]);

    // [BARU] Peta nama-kategori -> hasil hitung "Rincian Kebutuhan Lain" (bagian 2. Alat dan
    // Bahan), dipakai item RAB tipe "kebutuhan" (selulosa) yang nyambung ke sini biar biayanya
    // gak usah diketik ulang manual -- cukup pilih kategorinya di form.
    $kebutuhanMap = [];
    foreach ($kebutuhanHitung as $kat) {
        if (($kat['nama'] ?? '') !== '') { $kebutuhanMap[$kat['nama']] = $kat; }
    }

    $rab = json_decode($poData['rab'] ?? '{}', true) ?: [];
    $poData['rab_hitung'] = $this->hitungRab($rab, $kebutuhanMap);

    // [BARU] RAB dari Excel: penanda sumber + tombol "Lihat Excel" di dokumen pratinjau (hanya tampil di layar, tidak ikut tercetak)
    $poData['rab_excel'] = null;
    $smx = (isset($rab['sumber']) && is_array($rab['sumber']) && ($rab['sumber']['tipe'] ?? '') === 'excel') ? $rab['sumber'] : null;
    if ($smx) {
        $jx = self::rabExcelJalur($smx['token'] ?? '');
        if ($jx !== '' && is_file($jx)) {
            $baseX = (string) $this->f3->get('BASE');
            $idX = (int) ($poData['id'] ?? 0);
            $urlX = $idX > 0 ? $baseX . '/po-kegiatan/' . $idX . '/rab-excel' : $baseX . '/po-rab-excel/' . $smx['token'];
            // Tabel diatur lewat langkah "Pratinjau dokumen" (tampilan.json ada): dokumen memakai pengaturan itu, persis seperti pratinjaunya. Tanpa pengaturan: tabel Excel bawaan seperti sebelumnya.
            $htmlX = \RabExcel::htmlDokumen($jx, is_array($smx['sheets'] ?? null) ? $smx['sheets'] : [], (string) ($smx['nama'] ?? ''));
            try {
                if (\RabExcelLayanan::bacaTampilan((string) ($smx['token'] ?? '')) !== null) {
                    $hTp = (string) \RabExcelLayanan::html($smx);
                    if ($hTp !== '') { $htmlX = $hTp; }
                }
            } catch (\Throwable $eTp) { error_log('[PO] tampilan RAB Excel: ' . $eTp->getMessage()); }
            $poData['rab_excel'] = [
                'nama'      => (string) ($smx['nama'] ?? 'RAB.xlsx'),
                'token'     => (string) ($smx['token'] ?? ''),   // penanda berkas: dipakai sorotan perubahan (berkas diganti = tidak disorot)
                'waktu'     => $this->formatTanggalBerkas($smx['waktu'] ?? ''),
                'url'       => $urlX,
                'url_unduh' => $urlX . '?unduh=1',
                // tabel RAB di dokumen = isi sheet Excel apa adanya (dirapikan); kosong bila gagal dibuat -> dokumen memakai tabel RAB biasa
                'html'      => $htmlX,
            ];
        }
    }

    $kolomInfo = $this->generateJadwalKolom($poData['jadwal_mulai'] ?? null, $poData['jadwal_selesai'] ?? null);
    $poData['jadwal_kolom']        = $kolomInfo['kolom'];
    $poData['jadwal_bulan_header'] = $this->groupBulanHeader($kolomInfo['kolom']);
    $poData['jadwal_chunks']       = $this->chunkJadwalKolom($kolomInfo['kolom']);

    $jadwalDecoded = json_decode($poData['jadwal'] ?? '{}', true) ?: [];
    $poData['jadwal_groups']           = $jadwalDecoded['groups'] ?? [];
    // Periode (bagian tabel) yang tidak punya centang di Tahap itu tidak ditampilkan; Tahap yang belum dicentang sama sekali tetap menampilkan periode pertama
    foreach ($poData['jadwal_groups'] as $gi => $grp) {
        $poData['jadwal_groups'][$gi]['chunks_tampil'] = $this->chunkJadwalTampil(is_array($grp) ? $grp : [], $poData['jadwal_chunks']);
    }
    $poData['jadwal_keterangan_lines'] = $this->parsePerPointLines($jadwalDecoded['keterangan'] ?? '');
    $divisi = $orderData['jenis_layanan_opti'] ?? '';
    $nomor = 3;

    $poData['nomor_alat_bahan'] = null;
    $poData['nomor_metoda'] = null;
    if ($divisi === 'lingkungan') {
        $nomor++; $poData['nomor_alat_bahan'] = $nomor;
        $nomor++; $poData['nomor_metoda'] = $nomor;
    } elseif ($divisi === 'selulosa') {
        $nomor++; $poData['nomor_alat_bahan'] = $nomor;
    }

    // Alamat tampil SETELAH Alat dan Bahan / Metoda di dokumen (pratinjau dan PDF), jadi nomornya dihitung setelahnya
    $poData['nomor_alamat'] = null;
    if (!empty($poData['alamat'])) { $nomor++; $poData['nomor_alamat'] = $nomor; }

    $nomor++; $poData['nomor_tim']    = $nomor;
    $nomor++; $poData['nomor_rab']    = $nomor;
    $nomor++; $poData['nomor_jadwal'] = $nomor;
    if ($divisi === 'selulosa') {
        $sub = 1;
        $poData['sub_nomor_alat'] = $sub; $sub++;
        $poData['sub_nomor_bahan_kimia'] = $sub;
        $poData['sub_nomor_metode'] = null;
        if (!empty($poData['metoda'])) { $sub++; $poData['sub_nomor_metode'] = $sub; }
        foreach ($kebutuhanHitung as &$kat) { $sub++; $kat['sub_nomor'] = $sub; }
        unset($kat);
    }
    $poData['kebutuhan_tambahan_hitung'] = $kebutuhanHitung;

    return $poData;
}

    /** GET /po-kegiatan/jadwal-kolom?mulai=YYYY-MM-DD&selesai=YYYY-MM-DD&mode=mingguan */
    public function jadwalKolom($f3) {
        $mulai = (string) ($f3->get('GET.mulai') ?? '');
        $selesai = (string) ($f3->get('GET.selesai') ?? '');
        $modeReq = (string) ($f3->get('GET.mode') ?? '');

        $hasil = $this->generateJadwalKolom($mulai, $selesai, $modeReq);
        $hasil['bulan_header'] = $this->groupBulanHeader($hasil['kolom']);
        $hasil['chunks']       = $this->chunkJadwalKolom($hasil['kolom']);

        header('Content-Type: application/json');
        echo json_encode($hasil);
    }

    /**
     * Pilih periode (chunk) yang ditampilkan untuk satu Tahap: hanya yang punya centang.
     * Kalau tidak ada satupun yang tercentang, tampilkan periode pertama saja supaya tabel tidak hilang.
     * Periode tampil ke-2 dan seterusnya diberi penanda 'lanjutan'.
     */
    protected function chunkJadwalTampil(array $group, array $chunks) {
        $kegiatan = array_values(array_filter((array) ($group['kegiatan'] ?? []), 'is_array'));
        // Jadwal yang terbagi beberapa bagian: satu baris per kegiatan, dan baris itu muncul di SEMUA bagian yang ditampilkan.
        // Kegiatan yang namanya sama (mis. diketik dua kali di bagian berbeda) digabung jadi satu baris dengan centang gabungan,
        // jadi kegiatan yang bersambung antar bagian tetap satu baris utuh.
        $gabung = [];
        foreach ($kegiatan as $keg) {
            $nama = trim((string) ($keg['nama'] ?? ''));
            $kunci = $nama === '' ? '#' . count($gabung) : mb_strtolower(preg_replace('/\s+/u', ' ', $nama));
            if (!isset($gabung[$kunci])) { $gabung[$kunci] = $keg; $gabung[$kunci]['tanda'] = array_values(array_unique(array_map('strval', (array) ($keg['tanda'] ?? [])))); continue; }
            $gabung[$kunci]['tanda'] = array_values(array_unique(array_merge($gabung[$kunci]['tanda'], array_map('strval', (array) ($keg['tanda'] ?? [])))));
        }
        $gabung = array_values($gabung);
        $banyakBagian = count($chunks) > 1;
        $tampil = [];
        foreach ($chunks as $ch) {
            $keys = array_column($ch['kolom'], 'key');
            $ada = false;
            foreach ($gabung as $keg) {
                if (array_intersect($keys, (array) ($keg['tanda'] ?? []))) { $ada = true; break; }
            }
            if ($ada) { $ch['kegiatan_tampil'] = $banyakBagian ? $gabung : null; $tampil[] = $ch; }
        }
        if (empty($tampil) && !empty($chunks)) { $tampil = [$chunks[0]]; $tampil[0]['kegiatan_tampil'] = $banyakBagian ? $gabung : null; }
        foreach ($tampil as $i => $ch) { $tampil[$i]['lanjutan'] = ($i > 0); }
        return $tampil;
    }

    /**
     * Membagi kolom jadwal menjadi beberapa chunk (maksimal 16 kolom per chunk)
     * agar tabel tidak memanjang ke samping (mentok kanan) pada durasi berbulan-bulan/bertahun-tahun.
     * Pembagian dihitung utuh per bulan sehingga minggu dalam satu bulan tidak terpisah.
     */
    protected function chunkJadwalKolom($kolom, $maxColsPerChunk = 16) {
        if (empty($kolom)) return [];

        if (count($kolom) <= $maxColsPerChunk) {
            $bh = $this->groupBulanHeader($kolom);
            $firstMonth = $bh[0]['label'] ?? '';
            $lastMonth  = $bh[count($bh) - 1]['label'] ?? '';
            $label = ($firstMonth === $lastMonth) ? $firstMonth : $firstMonth . ' – ' . $lastMonth;
            return [[
                'label'        => $label,
                'kolom'        => $kolom,
                'bulan_header' => $bh,
            ]];
        }

        // Kelompokkan kolom per bulan
        $monthGroups = [];
        foreach ($kolom as $k) {
            $m = $k['bulan_label'];
            if (!isset($monthGroups[$m])) {
                $monthGroups[$m] = [];
            }
            $monthGroups[$m][] = $k;
        }

        $chunks = [];
        $currentChunkCols = [];

        foreach ($monthGroups as $mCols) {
            if (!empty($currentChunkCols) && (count($currentChunkCols) + count($mCols)) > $maxColsPerChunk) {
                $bh = $this->groupBulanHeader($currentChunkCols);
                $firstMonth = $bh[0]['label'] ?? '';
                $lastMonth  = $bh[count($bh) - 1]['label'] ?? '';
                $label = ($firstMonth === $lastMonth) ? $firstMonth : $firstMonth . ' – ' . $lastMonth;
                $chunks[] = [
                    'label'        => $label,
                    'kolom'        => $currentChunkCols,
                    'bulan_header' => $bh,
                ];
                $currentChunkCols = [];
            }
            foreach ($mCols as $c) {
                $currentChunkCols[] = $c;
            }
        }

        if (!empty($currentChunkCols)) {
            $bh = $this->groupBulanHeader($currentChunkCols);
            $firstMonth = $bh[0]['label'] ?? '';
            $lastMonth  = $bh[count($bh) - 1]['label'] ?? '';
            $label = ($firstMonth === $lastMonth) ? $firstMonth : $firstMonth . ' – ' . $lastMonth;
            $chunks[] = [
                'label'        => $label,
                'kolom'        => $currentChunkCols,
                'bulan_header' => $bh,
            ];
        }

        return $chunks;
    }

    /**
     * Ambil satu order_layanan lengkap dengan data mitra (JOIN tb_customer).
     * o.* otomatis kebawa status_tinjauan, jadi gak perlu tambah kolom lagi.
     */
    protected function getOrderDenganMitra($orderId) {
        if ($orderId <= 0) return null;

        $sql = "SELECT o.*,
                       c.nmcustomer AS nama_mitra, c.pt_cv, COALESCE(NULLIF(o.alamat_klien, ''), NULLIF(c.alamatcustomer_baru, ''), c.alamatcustomer) AS alamat_mitra,
                       o.tanggal_masuk AS tanggal_permintaan,
                       o.created_at AS tanggal_bayar,
                       o.estimasi_biaya AS nilai_kontrak,
                       0 AS nilai_transportasi
                FROM order_layanan o
                INNER JOIN tb_customer c ON o.id_customer = c.id_customer
                WHERE o.id = ?
                LIMIT 1";

        $rows = $this->safeQuery($sql, [1 => $orderId]);
        if (!empty($rows[0])) {
            $rows[0]['nama_mitra'] = \Customer::formatNamaPerusahaan($rows[0]['pt_cv'] ?? '', $rows[0]['nama_mitra'] ?? '');
            return $rows[0];
        }
        return null;
    }

    /**
     * [BARU] Ambil data surat masuk yang jadi asal Order ini (kalau ada),
     * buat tombol "Lihat Surat Masuk" + penanda judul di form PO.
     */
    protected function getSuratMasukTerkait($orderData) {
        $idSurat = (int) ($orderData['id_surat_masuk'] ?? 0);
        if ($idSurat <= 0) return null;

        $repo = new \SuratMasukRepository($this->db, $this->dbSekretariat);
        return $repo->getSuratById($idSurat);
    }

    /**
     * PO Selulosa: proposal (opti_proposal_riset, yang terbaru) milik order ini -- judulnya jadi acuan judul PO dan filenya
     * dibuka lewat tombol "Lihat Proposal" (menggantikan "Lihat Surat Masuk"). PO Lingkungan: null (tetap pakai surat masuk).
     */
    protected function getProposalTerkait($orderData) {
        if (($orderData['jenis_layanan_opti'] ?? '') !== 'selulosa') { return null; }
        $orderId = (int) ($orderData['id'] ?? 0);
        if ($orderId <= 0) { return null; }
        $r = $this->safeQuery(
            "SELECT id, judul_proposal, file_proposal FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1",
            [1 => $orderId]
        );
        if (empty($r)) { return null; }
        $pr = $r[0];
        $base = (string) $this->f3->get('BASE');
        $adaFile = !empty($pr['file_proposal']);
        // ruang lingkup dibaca terpisah: kalau kolomnya belum ada di database, cuma ruang lingkupnya yang kosong (judul dan file tetap jalan)
        $rl = $this->safeQuery("SELECT ruang_lingkup FROM opti_proposal_riset WHERE id = ? LIMIT 1", [1 => (int) $pr['id']]);
        $ruangLingkup = !empty($rl) ? trim((string) ($rl[0]['ruang_lingkup'] ?? '')) : '';
        return [
            'id'       => (int) $pr['id'],
            'judul'    => trim((string) $pr['judul_proposal']),
            'ruang_lingkup' => $ruangLingkup,
            'ada_file' => $adaFile,
            // sama dengan tab Berkas: file proposal kalau sudah diunggah, kalau belum halaman proposal order itu
            'url'      => $adaFile ? ($base . '/proposal/' . (int) $pr['id'] . '/file') : ($base . '/order/' . $orderId . '/proposal'),
        ];
    }

    /** Pembanding untuk penanda "Sesuai / Sudah Diubah dari ..." di samping Judul Kegiatan: judul proposal (Selulosa) atau perihal surat masuk. */
    /**
     * Isi acuan Penjelasan Ruang Lingkup di form PO dari proposal order (opti_proposal_riset yang terbaru).
     * PO Selulosa: dari proposal terkait seperti sebelumnya. PO Lingkungan: judulnya tetap dari Surat Masuk (tidak ada proposal terkait),
     * tapi ruang lingkupnya ikut proposal order itu juga, jadi form terisi dan badge Sesuai Proposal / Sudah Diubah dari Proposal muncul. Layanan lain: kosong.
     */
    protected function ruangLingkupDariProposal($orderData, $proposalTerkait) {
        if (is_array($proposalTerkait)) { return (string) $proposalTerkait['ruang_lingkup']; }
        if (($orderData['jenis_layanan_opti'] ?? '') !== 'lingkungan') { return ''; }
        $orderId = (int) ($orderData['id'] ?? 0);
        if ($orderId <= 0) { return ''; }
        $r = $this->safeQuery("SELECT ruang_lingkup FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1", [1 => $orderId]);
        return !empty($r) ? trim((string) ($r[0]['ruang_lingkup'] ?? '')) : '';
    }

    protected function setPenandaJudul($proposalTerkait, $suratMasukTerkait) {
        if (is_array($proposalTerkait)) {
            $this->f3->set('judul_asli_form', (string) $proposalTerkait['judul']);
            $this->f3->set('sumber_judul_form', 'Proposal');
        } else {
            $this->f3->set('judul_asli_form', is_array($suratMasukTerkait) ? (string) ($suratMasukTerkait['perihal'] ?? '') : '');
            $this->f3->set('sumber_judul_form', 'Surat Masuk');
        }
    }

    /** Isi awal kolom Judul Kegiatan di form PO: judul PO yang tersimpan; kalau belum ada, judul proposal (Selulosa); kalau tidak ada juga, judul order. */
    protected function judulAwalForm($judulPo, $orderData, $proposalTerkait) {
        if (trim((string) $judulPo) !== '') { return (string) $judulPo; }
        if (is_array($proposalTerkait) && $proposalTerkait['judul'] !== '') { return $proposalTerkait['judul']; }
        return (string) ($orderData['judul_kegiatan'] ?? '');
    }

    /** [PERLU DIVERIFIKASI ULANG tiap tahun sesuai SKB 3 Menteri] */
    protected function getHariLibur() {
        return [
            '2026-01-01', '2026-02-17', '2026-03-19', '2026-03-20', '2026-03-21',
            '2026-04-03', '2026-05-01', '2026-05-14', '2026-05-27', '2026-05-31',
            '2026-06-01', '2026-06-17', '2026-08-17', '2026-08-26', '2026-12-25',
        ];
    }

    protected function generateJadwalKolom($mulaiStr, $selesaiStr, $modeReq = '') {
        if (empty($mulaiStr) || empty($selesaiStr)) return ['mode' => null, 'kolom' => []];
    
        $mulai = new \DateTime($mulaiStr);
        $selesai = new \DateTime($selesaiStr);
        if ($selesai < $mulai) return ['mode' => null, 'kolom' => []];
    
        $selisihHari = $mulai->diff($selesai)->days + 1;
        $liburSet = $this->getHariLiburSet();
        // Singkatan bulan supaya judul kolom jadwal tidak meluber di kolom sempit (mis. "Feb 2027", bukan "Februari 2027")
        $bulanNama = ['', 'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    
        $kolom = [];
    
        // Jika mode explicitly requested as 'mingguan' atau 'bulanan', atau durasi > 31 hari
        if (($modeReq === 'mingguan' || $modeReq === 'bulanan') || (empty($modeReq) && $selisihHari > 31)) {
            $mode = 'bulanan';
            $startYear  = (int) $mulai->format('Y');
            $startMonth = (int) $mulai->format('n');
            $endYear    = (int) $selesai->format('Y');
            $endMonth   = (int) $selesai->format('n');

            // Minggu dalam bulan: 1 = tgl 1-7, 2 = 8-14, 3 = 15-21, 4 = 22-akhir bulan.
            // Bulan pertama mulai dari minggu tempat tanggal mulai jatuh, bulan terakhir berhenti di minggu tempat tanggal selesai jatuh
            // (bulan di antaranya penuh 4 minggu), jadi tabel mengikuti rentang tanggal yang diisi.
            $mingguDariTgl = function ($hari) { return min(4, (int) ceil(((int) $hari) / 7)); };
            $mingguAwal  = $mingguDariTgl($mulai->format('j'));
            $mingguAkhir = $mingguDariTgl($selesai->format('j'));

            $currYear  = $startYear;
            $currMonth = $startMonth;

            while ($currYear < $endYear || ($currYear === $endYear && $currMonth <= $endMonth)) {
                $bLabel = $bulanNama[$currMonth] . ' ' . $currYear;
                $dariMinggu   = ($currYear === $startYear && $currMonth === $startMonth) ? $mingguAwal : 1;
                $sampaiMinggu = ($currYear === $endYear && $currMonth === $endMonth) ? $mingguAkhir : 4;
                for ($w = $dariMinggu; $w <= $sampaiMinggu; $w++) {
                    $key = $currYear . '-' . str_pad($currMonth, 2, '0', STR_PAD_LEFT) . '-w' . $w;
                    $kolom[] = [
                        'key'         => $key,
                        'label'       => (string) $w,
                        'bulan_label' => $bLabel,
                        'libur'       => false,
                    ];
                }
                $currMonth++;
                if ($currMonth > 12) {
                    $currMonth = 1;
                    $currYear++;
                }
            }
        } else {
            $mode = 'harian';
            $cursor = clone $mulai;
            while ($cursor <= $selesai) {
                $hariKe = (int) $cursor->format('N');
                $tglStr = $cursor->format('Y-m-d');
                $isLibur = ($hariKe >= 6) || in_array($tglStr, $liburSet, true);
                $kolom[] = [
                    'key'         => $tglStr,
                    'label'       => $cursor->format('j'),
                    'bulan_label' => $bulanNama[(int) $cursor->format('n')] . ' ' . $cursor->format('Y'),
                    'libur'       => $isLibur,
                ];
                $cursor->modify('+1 day');
            }
        }
    
        return ['mode' => $mode, 'kolom' => $kolom];
    }

    protected function groupBulanHeader($kolom) {
        $groups = [];
        foreach ($kolom as $k) {
            $lastIdx = count($groups) - 1;
            if ($lastIdx >= 0 && $groups[$lastIdx]['label'] === $k['bulan_label']) {
                $groups[$lastIdx]['span']++;
            } else {
                $groups[] = ['label' => $k['bulan_label'], 'span' => 1];
            }
        }
        return $groups;
    }

    protected function hitungRab($rab, $kebutuhanMap = []) {
        $penerimaanItems = $rab['penerimaan']['items'] ?? [];
        $totalPenerimaan = array_sum(array_column($penerimaanItems, 'nominal'));

        $kategoriList = $rab['pengeluaran']['kategori'] ?? [];
        $kategoriHasil = [];
        $totalPengeluaran = 0;

        foreach ($kategoriList as $kat) {
            // [BARU] Kategori "tanpa rincian" (mis. Biaya Penunjang Pelayanan Klien): nilainya
            // langsung persen x Nilai Kontrak (Total Penerimaan), tanpa itemisasi Kegiatan/
            // Lokasi/Item sama sekali -- 'baris' & 'items' sengaja gak diisi biar templatenya
            // gak nampilin rincian apa-apa di bawah baris kategori ini.
            if (!empty($kat['tanpa_rincian'])) {
                $persenManual = trim((string) ($kat['persen_manual'] ?? ''));
                $persenNum = (float) str_replace(',', '.', str_replace('%', '', $persenManual));
                $subtotal = $totalPenerimaan > 0 ? round(($persenNum / 100) * $totalPenerimaan) : 0;
                $kategoriHasil[] = [
                    'nama'          => $kat['nama'] ?? '',
                    'persen_manual' => $persenManual,
                    'tanpa_rincian' => true,
                    'subtotal'      => $subtotal,
                ];
                $totalPengeluaran += $subtotal;
                continue;
            }

            // [BARU] Kategori dengan struktur RAB berjenjang (lingkungan): Kegiatan -> Lokasi/
            // Kelompok -> Item Biaya. Diratakan (flatten) jadi daftar baris ber-depth biar
            // gampang dirender di template tanpa perlu <repeat> rekursif.
            if (!empty($kat['kegiatan'])) {
                $hasilKeg = $this->hitungKegiatanRab($kat['kegiatan'], $kebutuhanMap);
                $kategoriHasil[] = [
                    'nama'          => $kat['nama'] ?? '',
                    'persen_manual' => $kat['persen_manual'] ?? '',
                    'baris'         => $hasilKeg['baris'],
                    'subtotal'      => $hasilKeg['subtotal'],
                    // [BARU] Struktur khusus tampilan preview/cetak RAB selulosa (kegiatan diberi
                    // nomor urut, item tunggal digabung ke baris nomornya, lembur dikelompokkan).
                    'kegiatan_selulosa' => $this->susunKegiatanSelulosa($kat['kegiatan'], $kebutuhanMap),
                ];
                $totalPengeluaran += $hasilKeg['subtotal'];
                continue;
            }

            $subtotal = 0;
            $itemHasil = [];
            foreach (($kat['items'] ?? []) as $item) {
                $qtyA   = (float) ($item['qty_a'] ?? 1) ?: 1;
                $qtyB   = (float) ($item['qty_b'] ?? 1) ?: 1;
                $tarif  = (float) ($item['tarif'] ?? 0);
                $nominal = $qtyA * $qtyB * $tarif;
                $subtotal += $nominal;
                $itemHasil[] = array_merge($item, ['nominal' => $nominal]);
            }
            $kategoriHasil[] = [
                'nama'          => $kat['nama'] ?? '',
                'persen_manual' => $kat['persen_manual'] ?? '',
                'items'         => $itemHasil,
                'subtotal'      => $subtotal,
            ];
            $totalPengeluaran += $subtotal;
        }

        // [BARU] Label huruf besar (A./B./dst) per kategori pengeluaran, dipakai di tampilan
        // RAB selulosa yang formatnya ngikutin RAB fisik (bukan "1. Nama Kategori" kaya lingkungan).
        $hurufKategori = range('A', 'Z');
        foreach ($kategoriHasil as $idxKat => &$kat) {
            $kat['persen_tampil'] = ($kat['persen_manual'] !== '')
                ? $kat['persen_manual']
                : ($totalPenerimaan > 0 ? round($kat['subtotal'] / $totalPenerimaan * 100, 1) . '%' : '0%');
            $kat['label_huruf'] = $hurufKategori[$idxKat] ?? (string) ($idxKat + 1);
        }
        unset($kat);

        // [BARU] Format RAB baru (lingkungan): Nilai Kontrak dipecah ke kategori berpersen,
        // salah satunya (atau lebih) punya rincian Kegiatan->Lokasi->Item. Dipakai buat milih
        // tampilan mana yang dirender di preview/cetak (RAB baru vs A.Penerimaan/B.Pengeluaran lama).
        $isRabBaru = false;
        foreach ($kategoriHasil as $kat) {
            if (!empty($kat['baris']) || !empty($kat['tanpa_rincian'])) { $isRabBaru = true; break; }
        }

        return [
            'penerimaan_items'  => $penerimaanItems,
            'total_penerimaan'  => $totalPenerimaan,
            'kategori'          => $kategoriHasil,
            'total_pengeluaran' => $totalPengeluaran,
            'selisih'           => $totalPenerimaan - $totalPengeluaran,
            'is_rab_baru'       => $isRabBaru,
        ];
    }

    /**
     * [BARU] Ratakan struktur RAB berjenjang (lingkungan) -- Kegiatan -> Lokasi/Kelompok
     * (bisa nested) -> Item Biaya (Lumpsum/Transport/Hotel/dll) -- jadi daftar baris flat
     * bertanda depth & nomor, biar template gak perlu <repeat> rekursif.
     * @return array{baris: array, subtotal: float}
     */
    protected function hitungKegiatanRab($kegiatanList, $kebutuhanMap = []) {
        $baris = [];
        $subtotalTotal = 0;
        $noKeg = 0;

        foreach ($kegiatanList as $keg) {
            $namaKeg = trim($keg['nama'] ?? '');
            if ($namaKeg === '') continue;
            $noKeg++;

            $subtotalKeg = 0;
            $barisKeg = [];
            $this->flattenRabItems($keg['items'] ?? [], 1, $barisKeg, $subtotalKeg, $kebutuhanMap);
            $this->flattenRabGrup($keg['grup'] ?? [], 0, $barisKeg, $subtotalKeg, $kebutuhanMap);

            $baris[] = ['tipe' => 'kegiatan', 'depth' => 0, 'nomor' => $noKeg . '.', 'nama' => $namaKeg, 'biaya' => $subtotalKeg];
            foreach ($barisKeg as $b) { $baris[] = $b; }
            $subtotalTotal += $subtotalKeg;
        }

        return ['baris' => $baris, 'subtotal' => $subtotalTotal];
    }

    /** Grup/Lokasi/Kelompok, bisa bersarang (children) tak terbatas. $depth: 0 = anak langsung Kegiatan. */
    protected function flattenRabGrup($grupList, $depth, &$baris, &$subtotalAcc, $kebutuhanMap = []) {
        $alpha  = range('a', 'z');
        $romawi = ['i','ii','iii','iv','v','vi','vii','viii','ix','x','xi','xii','xiii','xiv','xv'];

        $no = 0;
        foreach ($grupList as $grup) {
            $namaGrup = trim($grup['nama'] ?? '');
            $ptNama   = trim((string) ($grup['disediakan_pt'] ?? ''));
            $no++;

            if ($depth === 0)      { $label = $no . '.'; }
            elseif ($depth === 1)  { $label = ($alpha[$no - 1] ?? $no) . '.'; }
            else                   { $label = ($romawi[$no - 1] ?? $no) . '.'; }

            // [BARU] Lokasi/Kelompok "Disediakan PT X" -- biaya ditanggung partner, jadi Rp 0
            // dan gak usah masuk itemisasi (items/children-nya diabaikan sama sekali).
            if ($ptNama !== '') {
                $baris[] = [
                    'tipe' => 'grup', 'depth' => $depth, 'nomor' => $label, 'nama' => $namaGrup,
                    'biaya' => 0, 'disediakan_pt' => $ptNama,
                ];
                continue;
            }

            $subtotalGrup = 0;
            $barisAnak = [];
            $this->flattenRabItems($grup['items'] ?? [], $depth + 1, $barisAnak, $subtotalGrup, $kebutuhanMap);
            $this->flattenRabGrup($grup['children'] ?? [], $depth + 1, $barisAnak, $subtotalGrup, $kebutuhanMap);

            $baris[] = ['tipe' => 'grup', 'depth' => $depth, 'nomor' => $label, 'nama' => $namaGrup, 'biaya' => $subtotalGrup];
            foreach ($barisAnak as $b) { $baris[] = $b; }
            $subtotalAcc += $subtotalGrup;
        }
    }

    /** Baris biaya (Lumpsum/Transport/Hotel/dll): Kali x (Orang/Kamar) x Hari x Tarif Satuan. */
    protected function flattenRabItems($items, $depth, &$baris, &$subtotalAcc, $kebutuhanMap = []) {
        foreach ($items as $item) {
            // [BARU] Item yang nyambung ke kategori "Rincian Kebutuhan Lain" (bagian 2. Alat
            // dan Bahan) -- biayanya diambil dari subtotal kategori itu, bukan diketik manual,
            // biar jelas asalnya darimana & gak dobel-input (dipakai khusus selulosa). Nama di
            // RAB-nya juga langsung ngikut nama kategorinya, gak ada input "Jenis" terpisah lagi.
            if (($item['tipe_item'] ?? '') === 'kebutuhan') {
                $namaKategori = trim((string) ($item['keb_kategori'] ?? ''));
                if ($namaKategori === '') continue;

                $kebKat  = $kebutuhanMap[$namaKategori] ?? null;
                $biaya   = (float) ($kebKat['subtotal'] ?? 0);
                $barangList = array_map(function ($it) {
                    $jumlah = trim($this->formatAngkaRab((float) ($it['jumlah'] ?? 0)));
                    $satuan = trim((string) ($it['satuan'] ?? ''));
                    return trim($it['nama'] ?? '') . ' (' . $jumlah . ($satuan !== '' ? ' ' . $satuan : '') . ')';
                }, $kebKat['items'] ?? []);
                $rincian = $barangList
                    ? ('Rincian Kebutuhan Lain -- ' . implode(', ', $barangList))
                    : 'Rincian Kebutuhan Lain';

                $baris[] = [
                    'tipe'         => 'item',
                    'depth'        => $depth,
                    'nomor'        => '',
                    'nama'         => $namaKategori,
                    'rincian'      => $rincian,
                    'kali_fmt'     => '',
                    'dim2_fmt'     => '',
                    'dim2_label'   => '',
                    'hari_fmt'     => '',
                    'satuan_biaya' => 0,
                    'biaya'        => $biaya,
                ];
                $subtotalAcc += $biaya;
                continue;
            }

            $jenis = trim($item['jenis'] ?? '');
            if ($jenis === '') continue;

            // [BARU] Item "Disediakan PT X" (RAB Lingkungan) -- biaya ditanggung partner: Rp 0, tanpa rincian kali/jumlah/hari/tarif
            $ptItem = trim((string) ($item['disediakan_pt'] ?? ''));
            if ($ptItem !== '' && ($item['tipe_item'] ?? 'biasa') === 'biasa') {
                $baris[] = [
                    'tipe' => 'item', 'depth' => $depth, 'nomor' => '', 'nama' => $jenis, 'rincian' => '',
                    'kali_fmt' => '', 'dim2_fmt' => '', 'dim2_label' => '', 'hari_fmt' => '',
                    'satuan_biaya' => 0, 'biaya' => 0, 'disediakan_pt' => $ptItem,
                ];
                continue;
            }

            // [BARU] Item "Lembur" -- rumusnya beda dari item biasa (Kali x Jumlah x Hari x
            // Satuan): Biaya Lembur = Hari x Jam x Tarif per-OJ x %Lembur, ditambah Uang Makan
            // = Hari x Rp/hari. Dipakai buat kasus kayak "RAB KS Chitose" yang gak ngikutin
            // pola qty x harga biasa.
            if (($item['tipe_item'] ?? '') === 'lembur') {
                $hari      = (float) ($item['hari'] ?? 0);
                $jam       = (float) ($item['jam'] ?? 0);
                $oj        = (float) ($item['oj'] ?? 0);
                $persen    = (float) ($item['persen'] ?? 200);
                $uangMakan = (float) ($item['uang_makan'] ?? 0);

                $biayaLembur = $hari * $jam * $oj * ($persen / 100);
                $biayaMakan  = $hari * $uangMakan;
                $biaya       = $biayaLembur + $biayaMakan;

                $rincian = $this->formatAngkaRab($hari) . ' hari x ' . $this->formatAngkaRab($jam) . ' jam x Rp'
                    . number_format($oj, 0, ',', '.') . '/OJ x ' . $this->formatAngkaRab($persen) . '%'
                    . ($uangMakan > 0 ? ' + Rp' . number_format($uangMakan, 0, ',', '.') . '/hari uang makan' : '');

                $baris[] = [
                    'tipe'         => 'item',
                    'depth'        => $depth,
                    'nomor'        => '',
                    'nama'         => $jenis,
                    'rincian'      => $rincian,
                    'kali_fmt'     => '',
                    'dim2_fmt'     => '',
                    'dim2_label'   => '',
                    'hari_fmt'     => $this->formatAngkaRab($hari),
                    'satuan_biaya' => $oj,
                    'biaya'        => $biaya,
                ];
                $subtotalAcc += $biaya;
                continue;
            }

            $kali   = (float) ($item['kali'] ?? 0);
            $dim2   = (($item['dim2'] ?? null) !== null && $item['dim2'] !== '') ? (float) $item['dim2'] : null;
            $hari   = (($item['hari'] ?? null) !== null && $item['hari'] !== '') ? (float) $item['hari'] : null;
            $satuan = (float) ($item['satuan'] ?? 0);
            $biaya  = $kali * ($dim2 ?: 1) * ($hari ?: 1) * $satuan;

            $rincian = [$this->formatAngkaRab($kali) . ' kali'];
            if ($dim2 !== null) { $rincian[] = $this->formatAngkaRab($dim2) . ' ' . trim((string) ($item['dim2_label'] ?? '')); }
            if ($hari !== null) { $rincian[] = $this->formatAngkaRab($hari) . ' hari'; }

            // [BARU] Kolom terpisah (Kali | Jumlah | Hari) biar tabel cetak/preview-nya
            // persis kaya format RAB asli (tiap angka + satuannya kolom sendiri-sendiri),
            // bukan digabung jadi satu teks "rincian".
            $baris[] = [
                'tipe'         => 'item',
                'depth'        => $depth,
                'nomor'        => '',
                'nama'         => $jenis,
                'rincian'      => trim(implode(', ', $rincian)),
                'kali_fmt'     => $this->formatAngkaRab($kali),
                'dim2_fmt'     => $dim2 !== null ? $this->formatAngkaRab($dim2) : '',
                'dim2_label'   => trim((string) ($item['dim2_label'] ?? '')),
                'hari_fmt'     => $hari !== null ? $this->formatAngkaRab($hari) : '',
                'satuan_biaya' => $satuan,
                'biaya'        => $biaya,
            ];
            $subtotalAcc += $biaya;
        }
    }

    /**
     * [BARU] Susun ulang data Kegiatan->Grup->Item RAB selulosa jadi struktur siap-tampil yang
     * ngikutin format RAB fisik (mis. "RAB KS Chitose"): kategori dikasih label huruf besar
     * (A./B./dst -- lihat 'label_huruf' di hitungRab), dan tiap Kegiatan diberi nomor urut
     * (1./2./dst) TANPA baris "Kegiatan" terpisah kaya di preview lingkungan. Kalau Kegiatan
     * cuma punya 1 anak (1 item biasa/kebutuhan, gak ada Lokasi/Grup), rincian qty/satuannya
     * digabung nempel di baris nomor yang sama (kaya "2. Konsumsi rapat  50 pax  Rp60.000").
     * Kalau lebih dari 1 anak, tiap anak ditampilin baris tersendiri di bawahnya pakai tanda "-".
     * Item "Lembur" yang beruntun dikumpulin jadi satu blok mini-tabel Hari|Jam|OJ|%|Uang Makan,
     * persis kaya contoh RAB fisik yang nunjukin beberapa baris lembur di bawah satu judul "Lembur".
     */
    protected function susunKegiatanSelulosa($kegiatanList, $kebutuhanMap = []) {
        $hasil = [];
        $no = 0;

        foreach ($kegiatanList as $keg) {
            $namaKeg = trim($keg['nama'] ?? '');
            if ($namaKeg === '') continue;
            $no++;

            $anak = [];
            $subtotalKeg = 0;
            $this->kumpulkanAnakSelulosa($keg['items'] ?? [], $anak, $subtotalKeg, $kebutuhanMap);
            $this->kumpulkanGrupSelulosa($keg['grup'] ?? [], $anak, $subtotalKeg, $kebutuhanMap);

            if (count($anak) === 1 && in_array($anak[0]['tipe'], ['item', 'kebutuhan'], true)) {
                $hasil[] = [
                    'nomor'        => $no . '.',
                    'nama'         => $namaKeg,
                    'biaya'        => $subtotalKeg,
                    'gabung'       => true,
                    'rincian'      => $anak[0]['rincian'],
                    'satuan_biaya' => $anak[0]['satuan_biaya'],
                ];
            } else {
                $hasil[] = [
                    'nomor'  => $no . '.',
                    'nama'   => $namaKeg,
                    'biaya'  => $subtotalKeg,
                    'gabung' => false,
                    'anak'   => $anak,
                ];
            }
        }

        return $hasil;
    }

    /** Kumpulin item (biasa/lembur/kebutuhan) jadi baris "anak" tampilan selulosa. */
    protected function kumpulkanAnakSelulosa($items, &$anak, &$subtotalAcc, $kebutuhanMap) {
        foreach ($items as $item) {
            if (($item['tipe_item'] ?? '') === 'kebutuhan') {
                $namaKategori = trim((string) ($item['keb_kategori'] ?? ''));
                if ($namaKategori === '') continue;

                $kebKat = $kebutuhanMap[$namaKategori] ?? null;
                $biaya  = (float) ($kebKat['subtotal'] ?? 0);
                $barangList = array_map(function ($it) {
                    $jumlah = trim($this->formatAngkaRab((float) ($it['jumlah'] ?? 0)));
                    $satuan = trim((string) ($it['satuan'] ?? ''));
                    return trim($it['nama'] ?? '') . ' (' . $jumlah . ($satuan !== '' ? ' ' . $satuan : '') . ')';
                }, $kebKat['items'] ?? []);

                $anak[] = [
                    'tipe'         => 'kebutuhan',
                    'nama'         => $namaKategori,
                    'rincian'      => $barangList ? implode(', ', $barangList) : '',
                    'satuan_biaya' => 0,
                    'biaya'        => $biaya,
                ];
                $subtotalAcc += $biaya;
                continue;
            }

            if (($item['tipe_item'] ?? '') === 'lembur') {
                $hari      = (float) ($item['hari'] ?? 0);
                $jam       = (float) ($item['jam'] ?? 0);
                $oj        = (float) ($item['oj'] ?? 0);
                $persen    = (float) ($item['persen'] ?? 200);
                $uangMakan = (float) ($item['uang_makan'] ?? 0);
                $biaya     = ($hari * $jam * $oj * ($persen / 100)) + ($hari * $uangMakan);
                $jenis     = trim($item['jenis'] ?? '');

                $baris = [
                    'nama' => $jenis, 'hari' => $hari, 'jam' => $jam, 'oj' => $oj,
                    'persen' => $persen, 'uang_makan' => $uangMakan, 'biaya' => $biaya,
                ];

                $lastIdx = count($anak) - 1;
                if ($lastIdx >= 0 && $anak[$lastIdx]['tipe'] === 'lembur_group') {
                    $anak[$lastIdx]['items'][] = $baris;
                    $anak[$lastIdx]['subtotal'] += $biaya;
                } else {
                    $anak[] = ['tipe' => 'lembur_group', 'nama' => 'Lembur', 'subtotal' => $biaya, 'items' => [$baris]];
                }
                $subtotalAcc += $biaya;
                continue;
            }

            $jenis = trim($item['jenis'] ?? '');
            if ($jenis === '') continue;

            $kali   = (float) ($item['kali'] ?? 0);
            $dim2   = (($item['dim2'] ?? null) !== null && $item['dim2'] !== '') ? (float) $item['dim2'] : null;
            $hari   = (($item['hari'] ?? null) !== null && $item['hari'] !== '') ? (float) $item['hari'] : null;
            $satuan = (float) ($item['satuan'] ?? 0);
            $biaya  = $kali * ($dim2 ?: 1) * ($hari ?: 1) * $satuan;

            $rincianParts = [$this->formatAngkaRab($kali) . ' kali'];
            if ($dim2 !== null) { $rincianParts[] = $this->formatAngkaRab($dim2) . ' ' . trim((string) ($item['dim2_label'] ?? '')); }
            if ($hari !== null) { $rincianParts[] = $this->formatAngkaRab($hari) . ' hari'; }

            $anak[] = [
                'tipe'         => 'item',
                'nama'         => $jenis,
                'rincian'      => trim(implode(', ', $rincianParts)),
                'satuan_biaya' => $satuan,
                'biaya'        => $biaya,
            ];
            $subtotalAcc += $biaya;
        }
    }

    /** Kumpulin Lokasi/Kelompok (bisa nested) jadi baris "anak" tampilan selulosa. */
    protected function kumpulkanGrupSelulosa($grupList, &$anak, &$subtotalAcc, $kebutuhanMap) {
        foreach ($grupList as $grup) {
            $namaGrup = trim($grup['nama'] ?? '');
            $ptNama   = trim((string) ($grup['disediakan_pt'] ?? ''));

            if ($ptNama !== '') {
                $anak[] = ['tipe' => 'grup', 'nama' => $namaGrup, 'biaya' => 0, 'disediakan_pt' => $ptNama, 'anak' => []];
                continue;
            }

            $anakGrup = [];
            $subtotalGrup = 0;
            $this->kumpulkanAnakSelulosa($grup['items'] ?? [], $anakGrup, $subtotalGrup, $kebutuhanMap);
            $this->kumpulkanGrupSelulosa($grup['children'] ?? [], $anakGrup, $subtotalGrup, $kebutuhanMap);

            $anak[] = ['tipe' => 'grup', 'nama' => $namaGrup, 'biaya' => $subtotalGrup, 'anak' => $anakGrup];
            $subtotalAcc += $subtotalGrup;
        }
    }

    protected function formatAngkaRab($n) {
        if ((float) $n == (int) $n) return (string) (int) $n;
        return rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ',');
    }

    protected function generateNomorPo() {
        return rand(100, 999) . '/PO/BBSPJIS/' . date('m') . '/' . date('Y');
    }

    /**
     * [BARU] Pastiin kolom po_kegiatan.tanggal_po & id_nomor_urut, plus tabel
     * master po_nomor_urut, udah ada di DB -- dibuat/di-migrasi otomatis kalau
     * belum ada/masih skema lama (pola self-healing yang sama kaya
     * ensureSchema() di PembayaranOptiController), jadi gak perlu migrasi
     * manual di server produksi.
     */
    protected function ensureSchemaNomorPo(): void {
        static $done = false;
        if ($done) return;
        try {
            $colsTgl = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'tanggal_po'");
            if (empty($colsTgl)) {
                $this->db->exec("ALTER TABLE po_kegiatan ADD COLUMN tanggal_po DATE NULL AFTER nomor_po");
            }
            $colsIdNomor = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'id_nomor_urut'");
            if (empty($colsIdNomor)) {
                $this->db->exec("ALTER TABLE po_kegiatan ADD COLUMN id_nomor_urut INT UNSIGNED NULL AFTER nomor_po");
            }

            // [FIX] dasar_struktur ternyata BUKAN kolom asli di po_kegiatan (cuma
            // properti yang di-set langsung di bind() tanpa pernah dibikinin
            // kolomnya). Akibatnya F3 Mapper nganggep ini "adhoc field" & nyimpen
            // nilainya (JSON) sebagai ekspresi SQL MENTAH (gak di-escape/bind),
            // yang bikin query SELECT reload setelah INSERT jadi rusak & error
            // "...}) AS" pas bikin PO baru. Fix-nya: bikinin kolom asli biar F3
            // nganggep ini kolom biasa (ke-bind aman kaya kolom lain).
            // [BARU] nomor_po harus boleh NULL: nomor baru dibuat saat PO dikirim, draft belum bernomor.
            \PoSchema::nomorPoBolehKosong($this->db);

            $colsDasarStruktur = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'dasar_struktur'");
            if (empty($colsDasarStruktur)) {
                $this->db->exec("ALTER TABLE po_kegiatan ADD COLUMN dasar_struktur TEXT NULL AFTER dasar");
            }

            $tabelAda = $this->db->exec("SHOW TABLES LIKE 'po_nomor_urut'");
            if (!empty($tabelAda)) {
                $colsDetail = $this->db->exec("SHOW COLUMNS FROM po_nomor_urut LIKE 'detail_nomor'");
                if (empty($colsDetail)) {
                    // [MIGRASI] Skema lama po_nomor_urut cuma 1 baris counter per
                    // bulan+tahun (tanpa detail_nomor) -- strukturnya beda total
                    // sama skema baru (1 baris per nomor yang DITERBITKAN). Fitur
                    // ini baru aja dipasang & belum sempet kepake buat PO beneran,
                    // jadi aman di-drop & dibikin ulang pakai skema baru.
                    $this->db->exec("DROP TABLE po_nomor_urut");
                }
            }

            $this->db->exec(
                "CREATE TABLE IF NOT EXISTS po_nomor_urut (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    nomor_urut INT UNSIGNED NOT NULL,
                    bulan TINYINT UNSIGNED NOT NULL,
                    tahun SMALLINT UNSIGNED NOT NULL,
                    detail_nomor VARCHAR(60) NOT NULL,
                    updated_at DATETIME NULL,
                    UNIQUE KEY uniq_bulan_tahun_urut (bulan, tahun, nomor_urut),
                    UNIQUE KEY uniq_detail_nomor (detail_nomor)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
            $done = true;
        } catch (\Exception $e) {}
    }

    /** [BARU] 1-12 -> angka romawi (I..XII), buat format Nomor PO. */
    protected function angkaRomawi($bulan) {
        $peta = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
                 7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'];
        return $peta[(int) $bulan] ?? 'I';
    }

    /**
     * [BARU] Tahun yang diwajibkan untuk Tanggal Surat PO: PO baru = tahun berjalan; PO yang sudah punya
     * nomor (lagi diedit) = tahun di nomornya (mis. "12/PO/BBSPJIS/X/2026" -> 2026), biar draft lama
     * tetap bisa diedit di tahun berikutnya tanpa menabrak nomornya sendiri.
     */
    protected function tahunPoWajib($nomorPo = '') {
        if (preg_match('/\/(\d{4})\s*$/', (string) $nomorPo, $m)) { return (int) $m[1]; }
        return (int) date('Y');
    }

    /**
     * [BARU] Nomor urut tertinggi yang KEBACA dari nomor_po di po_kegiatan untuk satu TAHUN (format
     * "<urut>/PO/BBSPJIS/<romawi>/<tahun>"), termasuk nomor lama yang diisi manual sebelum tabel master
     * po_nomor_urut ada -- dipakai bareng MAX() di tabel master biar nomor baru gak bentrok.
     */
    protected function cariUrutanTertinggiTahunIni($tahun) {
        $rows = $this->safeQuery(
            "SELECT nomor_po FROM po_kegiatan WHERE nomor_po LIKE ? AND nomor_po NOT LIKE '%/SVPK/%'", // deret nomor PO Pengujian (.../SVPK/...) terpisah
            [1 => '%/' . (int) $tahun]
        );
        $max = 0;
        foreach ($rows as $r) {
            if (preg_match('/^\s*(\d+)\s*\//', (string) ($r['nomor_po'] ?? ''), $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        return $max;
    }

    /**
     * [BARU] Generate Nomor PO beneran -- nomor urut BERLANJUT sepanjang TAHUN (tidak reset tiap bulan)
     * dan kembali ke 1 begitu ganti tahun. Format: "<urut>/PO/BBSPJIS/<bulan romawi>/<tahun>", bulan &
     * tahun diambil dari Tanggal Surat PO. Tabel master po_nomor_urut nyimpen SATU BARIS per nomor yang
     * pernah diterbitkan. Nomor urut baru = MAX(nomor_urut) tahun itu (dari tabel master DAN dari
     * nomor_po lama) + 1. Proses ambil-nomor dikunci per tahun (GET_LOCK) biar dua orang yang simpan
     * barengan gak dapat nomor yang sama; UNIQUE KEY detail_nomor tetap jadi pengaman terakhir.
     * Dipanggil SEKALI per PO, pas pertama kali disimpan (lihat bind()).
     *
     * @return array{id:int, detail_nomor:string}
     */
    protected function generateNomorPoBaru($tanggalPo) {
        $this->ensureSchemaNomorPo();

        $ts    = strtotime((string) $tanggalPo) ?: time();
        $bulan = (int) date('n', $ts);
        $tahun = (int) date('Y', $ts);

        $namaKunci = 'po_nomor_urut_' . $tahun;
        $kunciDapat = false;
        try {
            $r = $this->db->exec('SELECT GET_LOCK(?, 5) AS k', [1 => $namaKunci]);
            $kunciDapat = !empty($r) && (int) ($r[0]['k'] ?? 0) === 1;
        } catch (\Exception $e) {}

        try {
            for ($percobaan = 0; $percobaan < 5; $percobaan++) {
                $row = $this->safeQuery(
                    'SELECT COALESCE(MAX(nomor_urut), 0) AS maxu FROM po_nomor_urut WHERE tahun = ?',
                    [1 => $tahun]
                );
                $maxTercatat = (int) ($row[0]['maxu'] ?? 0);
                $maxLegacy   = $this->cariUrutanTertinggiTahunIni($tahun);
                $urutanBaru  = max($maxTercatat, $maxLegacy) + 1 + $percobaan;
                $detailNomor = $urutanBaru . '/PO/BBSPJIS/' . $this->angkaRomawi($bulan) . '/' . $tahun;

                try {
                    $this->db->exec(
                        'INSERT INTO po_nomor_urut (nomor_urut, bulan, tahun, detail_nomor, updated_at) VALUES (?, ?, ?, ?, NOW())',
                        [1 => $urutanBaru, 2 => $bulan, 3 => $tahun, 4 => $detailNomor]
                    );
                    $idBaru = (int) ($this->db->exec('SELECT LAST_INSERT_ID() AS id')[0]['id'] ?? 0);
                    return ['id' => $idBaru, 'detail_nomor' => $detailNomor];
                } catch (\Exception $e) {
                    // Bentrok UNIQUE KEY -- coba lagi dari angka berikutnya (maksimal 5x).
                    continue;
                }
            }
        } finally {
            if ($kunciDapat) {
                try { $this->db->exec('SELECT RELEASE_LOCK(?)', [1 => $namaKunci]); } catch (\Exception $e) {}
            }
        }

        throw new \Exception('Gagal membuat Nomor PO baru, silakan coba simpan ulang.');
    }

    protected function safeQuery($sql, $params = []) {
        try {
            return $this->db->exec($sql, $params);
        } catch (\Exception $e) {
            return [];
        }
    }
}
