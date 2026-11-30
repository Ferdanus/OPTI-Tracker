<?php
namespace petunjuk_operasional;

/**
 * PoBerkasController -- berkas PO untuk layanan yang TIDAK punya halaman Detail Order (Sertifikasi, Pengujian, Kalibrasi).
 *
 * Alurnya disamakan dengan PO OPTI:
 *   1. PO Aktif            Sertifikasi = sudah diverifikasi PPK BLU; Pengujian / Kalibrasi = PO sudah dikirim (belum ada alur review).
 *   2. PO bertanda tangan  OPSIONAL, diunggah kapan saja setelah PO Aktif (kolom po_ttd_*).
 *   3. Laporan Akhir       diunggah setelah PO Aktif; menutup PO jadi "PO Selesai" (kolom laporan_akhir_*).
 *
 * Satu PDF, atau satu/beberapa foto JPG/PNG (maks. 10) yang otomatis digabung jadi satu PDF; maks. 30 MB. File tidak bisa diganti
 * setelah diunggah (sama seperti PO bertanda tangan di Detail Order).
 *
 * Route (index.php):
 *   GET  /petunjuk-operasional/@layanan/@id/berkas-info             JSON status berkas (dipakai tab Alur di slide Lihat PO)
 *   POST /petunjuk-operasional/@layanan/@id/berkas-unggah/@jenis    jenis = ttd | laporan
 *   GET  /petunjuk-operasional/@layanan/@id/berkas-file/@jenis      buka file (?unduh=1 untuk mengunduh)
 *
 * Kompatibel PHP 7.2.
 */
class PoBerkasController extends \Controller {

    const MAKS_BYTE = 31457280;   // 30 MB per upload (PDF akhir)
    const MAKS_FOTO = 10;         // jumlah foto maksimal dalam satu kali upload

    protected function json($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    protected function layananSah($slug) {
        return in_array((string) $slug, array('sertifikasi', 'pengujian', 'kalibrasi'), true);
    }

    /** Peta jenis berkas ke kolom po_kegiatan dan folder penyimpanan. */
    protected function petaJenis($jenis) {
        if ($jenis === 'ttd') {
            return array('file' => 'po_ttd_file', 'nama' => 'po_ttd_nama', 'asal' => 'po_ttd_asal', 'at' => 'po_ttd_at',
                'oleh_id' => 'po_ttd_oleh_id', 'oleh_nama' => 'po_ttd_oleh_nama', 'dir' => 'po_ttd', 'label' => 'PO bertanda tangan', 'awalan' => 'PO');
        }
        if ($jenis === 'laporan') {
            return array('file' => 'laporan_akhir_file', 'nama' => 'laporan_akhir_nama', 'asal' => 'laporan_akhir_asal', 'at' => 'laporan_akhir_at',
                'oleh_id' => 'laporan_akhir_oleh_id', 'oleh_nama' => 'laporan_akhir_oleh_nama', 'dir' => 'po_laporan_akhir', 'label' => 'Laporan Akhir', 'awalan' => 'Laporan Akhir');
        }
        return null;
    }

    /** Boleh melihat berkas: sama dengan batas akses tab Alur (role layanan lain tidak boleh melihat PO layanan yang bukan miliknya). */
    protected function bolehLihat($slug) {
        if ($this->isSuperadmin()) { return true; }
        if ($slug === 'sertifikasi') { return $this->getUserRole() !== 'tim_kerja_pengujian'; }
        if ($slug === 'pengujian') { return !$this->isRoleSertifikasi(); }
        return true;
    }

    /** Boleh mengunggah: Ketua Tim layanan (Sertifikasi), Tim Kerja Pengujian (Pengujian), Superadmin (semua, termasuk Kalibrasi). */
    protected function bolehUnggah($slug) {
        if ($this->isSuperadmin()) { return true; }
        if ($slug === 'sertifikasi') { return $this->isKetuaSertifikasi(); }
        if ($slug === 'pengujian') { return $this->getUserRole() === 'tim_kerja_pengujian'; }
        return false;
    }

    protected function sah($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d H:i:s', strtotime($v)) : '';
    }

    protected function ambilPo($id, $slug) {
        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE id = ? AND layanan = ? LIMIT 1', array(1 => (int) $id, 2 => (string) $slug));
        return $r ? $r[0] : null;
    }

    /** PO Aktif: Sertifikasi = sudah diverifikasi PPK BLU; Pengujian / Kalibrasi = sudah dikirim dan bernomor. */
    protected function poAktif($po, $slug) {
        if ($slug === 'sertifikasi') { return $this->sah($po['validasi_keuangan_at'] ?? '') !== ''; }
        $st = (string) ($po['status'] ?? '');
        return $st !== '' && $st !== 'draft' && trim((string) ($po['nomor_po'] ?? '')) !== '';
    }

    protected function dirBerkas($dir) {
        $d = dirname(__DIR__, 3) . '/storage/' . $dir . '/';
        if (!is_dir($d)) { @mkdir($d, 0755, true); }
        return $d;
    }

    protected function infoJenis($po, $slug, $jenis) {
        $m = $this->petaJenis($jenis);
        $file = (string) ($po[$m['file']] ?? '');
        $ada = $file !== '';
        $base = $this->f3->get('BASE') . '/petunjuk-operasional/' . $slug . '/' . (int) $po['id'] . '/berkas-file/' . $jenis;
        return array(
            'ada'       => $ada,
            'nama'      => $ada ? (string) ($po[$m['nama']] ?? '') : '',
            'asal'      => $ada ? (string) ($po[$m['asal']] ?? '') : '',
            'at'        => $ada ? $this->sah($po[$m['at']] ?? '') : '',
            'oleh'      => $ada ? (string) ($po[$m['oleh_nama']] ?? '') : '',
            'url'       => $ada ? $base : '',
            'url_unduh' => $ada ? $base . '?unduh=1' : '',
        );
    }

    /** GET /petunjuk-operasional/@layanan/@id/berkas-info */
    public function info($f3, $params) {
        $this->requireAuth();
        $slug = (string) ($params['layanan'] ?? '');
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0 || !$this->layananSah($slug)) { $this->json(array('ok' => false, 'pesan' => 'Berkas PO tidak ditemukan.'), 404); return; }
        if (!$this->bolehLihat($slug)) { $this->json(array('ok' => false, 'pesan' => 'Tidak berhak melihat berkas PO ini.'), 403); return; }
        try {
            $po = $this->ambilPo($id, $slug);
            if (!$po) { $this->json(array('ok' => false, 'pesan' => 'PO tidak ditemukan.'), 404); return; }
            $aktif = $this->poAktif($po, $slug);
            $ttd = $this->infoJenis($po, $slug, 'ttd');
            $lap = $this->infoJenis($po, $slug, 'laporan');
            $this->json(array(
                'ok'           => true,
                'layanan'      => $slug,
                'nomor_po'     => (string) ($po['nomor_po'] ?? ''),
                'aktif'        => $aktif,
                'boleh_unggah' => $aktif && $this->bolehUnggah($slug),
                'kunci'        => $aktif ? '' : ($slug === 'sertifikasi' ? 'Berkas bisa diunggah setelah PO diverifikasi PPK BLU.' : 'Berkas bisa diunggah setelah PO dikirim.'),
                'selesai'      => $lap['ada'],
                'ttd'          => $ttd,
                'laporan'      => $lap,
                'url_unggah'   => $f3->get('BASE') . '/petunjuk-operasional/' . $slug . '/' . $id . '/berkas-unggah/',
            ));
        } catch (\Throwable $e) {
            error_log('[PO berkas] ' . $e->getMessage());
            $this->json(array('ok' => false, 'pesan' => 'Berkas PO belum bisa dimuat.'), 500);
        }
    }

    protected function balas($ok, $pesan, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('success' => (bool) $ok, 'message' => $pesan), JSON_UNESCAPED_UNICODE);
    }

    /** Susun $_FILES['file_po_ttd'] (satu file atau banyak file) menjadi daftar seragam; entri kosong dibuang. */
    protected function kumpulkanBerkas() {
        $out = array();
        if (empty($_FILES['file_po_ttd'])) { return $out; }
        $fl = $_FILES['file_po_ttd'];
        if (is_array($fl['name'])) {
            foreach ($fl['name'] as $i => $n) {
                $out[] = array('name' => $n, 'type' => $fl['type'][$i], 'tmp_name' => $fl['tmp_name'][$i], 'error' => $fl['error'][$i], 'size' => $fl['size'][$i]);
            }
        } else {
            $out[] = $fl;
        }
        $hasil = array();
        foreach ($out as $o) { if ($o['error'] !== UPLOAD_ERR_NO_FILE) { $hasil[] = $o; } }
        return $hasil;
    }

    /** POST /petunjuk-operasional/@layanan/@id/berkas-unggah/@jenis */
    public function unggah($f3, $params) {
        $this->requireAuth();
        $slug = (string) ($params['layanan'] ?? '');
        $id = (int) ($params['id'] ?? 0);
        $jenis = (string) ($params['jenis'] ?? '');
        $m = $this->petaJenis($jenis);
        if ($id <= 0 || !$this->layananSah($slug) || $m === null) { $this->balas(false, 'Berkas PO tidak ditemukan.', 404); return; }
        if (!$this->bolehUnggah($slug)) { $this->balas(false, 'Akses ditolak: ' . $m['label'] . ' hanya dapat diunggah oleh Ketua Tim layanan terkait atau Superadmin.', 403); return; }
        $po = $this->ambilPo($id, $slug);
        if (!$po) { $this->balas(false, 'PO tidak ditemukan.', 404); return; }
        if (!$this->poAktif($po, $slug)) {
            $this->balas(false, $slug === 'sertifikasi' ? 'PO belum aktif. Berkas baru bisa diunggah setelah PPK BLU memverifikasi PO.' : 'PO belum dikirim. Berkas baru bisa diunggah setelah PO dikirim.', 422);
            return;
        }
        if (!empty($po[$m['file']])) { $this->balas(false, $m['label'] . ' sudah diunggah. File tidak bisa diganti.', 422); return; }

        $berkas = $this->kumpulkanBerkas();
        if (!$berkas) {
            $lebih = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            if ($lebih > 0 && empty($_FILES)) { $this->balas(false, 'Ukuran file terlalu besar untuk dikirim. Kurangi jumlah foto atau pilih file yang lebih kecil.', 422); return; }
            $this->balas(false, 'Pilih file ' . $m['label'] . ' terlebih dahulu.', 422);
            return;
        }
        if (count($berkas) > self::MAKS_FOTO) { $this->balas(false, 'Maksimal ' . self::MAKS_FOTO . ' foto dalam satu kali upload.', 422); return; }

        $mimeOk = array('pdf' => array('application/pdf'), 'jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'), 'png' => array('image/png'));
        $daftarFoto = array();
        $adaPdf = false;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        foreach ($berkas as $file) {
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > self::MAKS_BYTE) {
                finfo_close($finfo); $this->balas(false, 'Ukuran file maksimal 30 MB. Pilih file yang lebih kecil.', 422); return;
            }
            if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] <= 0 || !is_uploaded_file($file['tmp_name'])) {
                finfo_close($finfo); $this->balas(false, 'Terjadi kesalahan saat mengunggah file. Coba lagi.', 422); return;
            }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!isset($mimeOk[$ext])) { finfo_close($finfo); $this->balas(false, 'Format file harus PDF, JPG, atau PNG.', 422); return; }
            $mime = (string) finfo_file($finfo, $file['tmp_name']);
            if (!in_array($mime, $mimeOk[$ext], true)) { finfo_close($finfo); $this->balas(false, 'Isi file tidak sesuai dengan format PDF, JPG, atau PNG.', 422); return; }
            if ($ext === 'pdf') { $adaPdf = true; } else { $daftarFoto[] = array('tmp' => $file['tmp_name'], 'mime' => $mime, 'ext' => $ext === 'jpeg' ? 'jpg' : $ext); }
        }
        finfo_close($finfo);
        if ($adaPdf && count($berkas) > 1) { $this->balas(false, 'Upload satu file PDF saja, atau satu/beberapa foto. PDF tidak bisa dicampur dengan foto.', 422); return; }

        $dir = $this->dirBerkas($m['dir']);
        $acak = bin2hex(random_bytes(12));
        $disimpan = $acak . '.pdf';
        $namaTampil = '';
        $asal = '';
        $pesan = $m['label'] . ' berhasil diunggah.';

        if (!$adaPdf) {
            try {
                $pdf = '';
                foreach (array(array(2000, 85), array(1600, 70), array(1200, 60)) as $mutu) {
                    $pdf = $this->fotoKePdf($daftarFoto, $mutu[0], $mutu[1]);
                    if (strlen($pdf) <= self::MAKS_BYTE) { break; }
                }
                if (strlen($pdf) > self::MAKS_BYTE) { $this->balas(false, 'Hasil PDF dari foto melebihi 30 MB. Kurangi jumlah foto lalu coba lagi.', 422); return; }
                if (file_put_contents($dir . $disimpan, $pdf) === false) { throw new \RuntimeException('gagal menulis PDF'); }
                $nomor = trim((string) ($po['nomor_po'] ?? ''));
                $judul = trim((string) ($po['judul_kegiatan'] ?? ''));
                $dasar = $m['awalan'] . ' ' . $nomor . ($judul !== '' ? '_' . $judul : '');
                $dasar = trim(preg_replace('/[\x00-\x1F\\\\:*?"<>|\/]+/u', ' ', $dasar));
                $dasar = preg_replace('/\s+/u', ' ', $dasar);
                $dasar = function_exists('mb_substr') ? mb_substr($dasar, 0, 150, 'UTF-8') : substr($dasar, 0, 150);
                $namaTampil = rtrim($dasar, ' .') . '.pdf';
                $jml = count($daftarFoto);
                $asal = ($jml > 1) ? ($jml . ' foto') : ('Foto ' . strtoupper($daftarFoto[0]['ext']));
                $pesan .= ($jml > 1) ? (' ' . $jml . ' foto otomatis digabung menjadi satu PDF.') : ' Foto otomatis diubah menjadi PDF.';
            } catch (\Throwable $e) {
                error_log('[PO berkas] konversi foto ke PDF gagal: ' . $e->getMessage());
                @unlink($dir . $disimpan);
                $this->balas(false, 'Foto belum bisa diubah menjadi PDF. Coba lagi, atau upload dalam bentuk PDF.', 500);
                return;
            }
        } else {
            $file = $berkas[0];
            if (!move_uploaded_file($file['tmp_name'], $dir . $disimpan)) { $this->balas(false, 'Gagal menyimpan file ke server.', 500); return; }
            $namaTampil = preg_replace('/[\x00-\x1F\\\\\/:*?"<>|]+/u', '-', basename($file['name']));
        }

        $uid = (int) $this->getUserId();
        $unama = isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : (isset($_SESSION['nama_user']) ? $_SESSION['nama_user'] : 'User');
        try {
            $this->db->exec(
                'UPDATE po_kegiatan SET `' . $m['file'] . '` = ?, `' . $m['nama'] . '` = ?, `' . $m['asal'] . '` = ?, `' . $m['at'] . '` = NOW(), `' . $m['oleh_id'] . '` = ?, `' . $m['oleh_nama'] . '` = ? WHERE id = ? AND layanan = ?',
                array(1 => $disimpan, 2 => $namaTampil, 3 => $asal, 4 => $uid, 5 => $unama, 6 => (int) $po['id'], 7 => $slug)
            );
        } catch (\Throwable $e) {
            @unlink($dir . $disimpan);
            error_log('[PO berkas] simpan gagal: ' . $e->getMessage());
            $this->balas(false, 'Berkas belum bisa disimpan. Muat ulang halaman lalu coba lagi.', 500);
            return;
        }
        if ($jenis === 'laporan') { $pesan .= ' PO ditandai selesai.'; }
        $this->balas(true, $pesan);
    }

    /** GET /petunjuk-operasional/@layanan/@id/berkas-file/@jenis (?unduh=1) */
    public function lihat($f3, $params) {
        $this->requireAuth();
        $slug = (string) ($params['layanan'] ?? '');
        $id = (int) ($params['id'] ?? 0);
        $jenis = (string) ($params['jenis'] ?? '');
        $m = $this->petaJenis($jenis);
        if ($id <= 0 || !$this->layananSah($slug) || $m === null || !$this->bolehLihat($slug)) { $f3->error(404, 'Berkas tidak ditemukan.'); return; }
        $po = $this->ambilPo($id, $slug);
        $nama = $po ? (string) ($po[$m['file']] ?? '') : '';
        $path = $this->dirBerkas($m['dir']) . $nama;
        if ($nama === '' || basename($nama) !== $nama || !is_file($path)) { $f3->error(404, 'Berkas tidak ditemukan.'); return; }
        $tampil = str_replace('/', '-', trim((string) ($po[$m['nama']] ?? '')) !== '' ? (string) $po[$m['nama']] : $nama);
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $tampil);
        $unduh = (bool) $f3->get('GET.unduh');
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($tampil));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /**
     * Satu atau beberapa foto (JPG/PNG) -> satu PDF A4, satu foto satu halaman sesuai urutan, skala dijaga.
     * Sama dengan OrderController::fotoKePdf (PO bertanda tangan di Detail Order).
     */
    protected function fotoKePdf($daftar, $maks = 2000, $kualitas = 85) {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) { throw new \RuntimeException('GD tidak aktif'); }
        $halaman = array();
        $semuaLandscape = true;
        foreach ($daftar as $item) {
            $tmp = $item['tmp']; $mime = $item['mime'];
            $info = @getimagesize($tmp);
            if (!$info || $info[0] < 1 || $info[1] < 1) { throw new \RuntimeException('gambar tidak terbaca'); }
            $img = @imagecreatefromstring(file_get_contents($tmp));
            if (!$img) { throw new \RuntimeException('gambar tidak bisa dibuka'); }
            if ($mime === 'image/jpeg' && function_exists('exif_read_data') && function_exists('imagerotate')) {
                $ex = @exif_read_data($tmp);
                $o = (is_array($ex) && isset($ex['Orientation'])) ? (int) $ex['Orientation'] : 1;
                $deg = ($o === 3) ? 180 : (($o === 6) ? -90 : (($o === 8) ? 90 : 0));
                if ($deg !== 0) { $rot = @imagerotate($img, $deg, 0); if ($rot) { imagedestroy($img); $img = $rot; } }
            }
            $w = imagesx($img); $h = imagesy($img);
            if (max($w, $h) > $maks && function_exists('imagescale')) {
                $skala = $maks / max($w, $h);
                $kecil = @imagescale($img, max(1, (int) round($w * $skala)), max(1, (int) round($h * $skala)));
                if ($kecil) { imagedestroy($img); $img = $kecil; $w = imagesx($img); $h = imagesy($img); }
            }
            $kanvas = imagecreatetruecolor($w, $h);
            imagefill($kanvas, 0, 0, imagecolorallocate($kanvas, 255, 255, 255));
            imagecopy($kanvas, $img, 0, 0, 0, 0, $w, $h);
            ob_start();
            imagejpeg($kanvas, null, (int) $kualitas);
            $data = ob_get_clean();
            imagedestroy($img); imagedestroy($kanvas);
            if ($w <= $h) { $semuaLandscape = false; }
            $halaman[] = array('w' => $w, 'h' => $h, 'data' => $data);
        }
        if (!$halaman) { throw new \RuntimeException('tidak ada foto'); }

        $land = $semuaLandscape;
        $kotakW = $land ? 275.0 : 188.0;
        $kotakH = $land ? 188.0 : 275.0;
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>@page{margin:10mm}body{margin:0;text-align:center}.hal{text-align:center}img{display:block;margin:0 auto}</style></head><body>';
        $n = count($halaman);
        foreach ($halaman as $i => $hal) {
            $skala = min($kotakW / $hal['w'], $kotakH / $hal['h']);
            $wMm = round($hal['w'] * $skala, 2); $hMm = round($hal['h'] * $skala, 2);
            $html .= '<div class="hal"' . ($i < $n - 1 ? ' style="page-break-after:always"' : '') . '>'
                   . '<img src="data:image/jpeg;base64,' . base64_encode($hal['data']) . '" style="width:' . $wMm . 'mm;height:' . $hMm . 'mm"></div>';
        }
        $html .= '</body></html>';
        $opt = new \Dompdf\Options();
        $opt->set('isRemoteEnabled', false);
        $dompdf = new \Dompdf\Dompdf($opt);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', $land ? 'landscape' : 'portrait');
        $dompdf->render();
        $out = $dompdf->output();
        if (strncmp($out, '%PDF', 4) !== 0) { throw new \RuntimeException('PDF tidak valid'); }
        return $out;
    }
}
