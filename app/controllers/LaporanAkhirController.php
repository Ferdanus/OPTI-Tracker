<?php
/**
 * ====================================================================
 * LAPORAN AKHIR (tahap baru, ditambahkan Kaa)
 * ====================================================================
 * Tahap 10 di Detail Order, di antara Kontrak PKS (Tahap 9) dan BAST (sekarang Tahap 11).
 * Sifatnya WAJIB: Ketua Pelaksana / Ketua Tim harus meng-upload PDF laporan akhir lebih dulu, baru bisa menekan "Selesai".
 * Tanpa file, "Selesai" ditolak (order lama yang sudah Selesai tanpa file tidak berubah). BAST baru terbuka kalau PKS sudah dibuat DAN tahap ini sudah Selesai.
 *
 *   POST /order/@id/laporan-akhir/unggah   upload satu file PDF (maks. 30 MB); field 'file_laporan'
 *   POST /order/@id/laporan-akhir/hapus    hapus file laporan (hanya sebelum Selesai)
 *   POST /order/@id/laporan-akhir/selesai  tandai tahap Selesai (wajib sudah ada file laporan)
 *   GET  /order/@id/laporan-akhir          lihat PDF (?unduh=1 untuk mengunduh)
 *
 * Laporan akhir yang SUDAH ditandatangani (menyusul, tidak menahan penyelesaian order):
 *   POST /order/@id/laporan-akhir/ttd/unggah   upload PDF bertanda tangan; field 'file_laporan'. Baru bisa setelah laporan belum TTD ada,
 *                                              dan boleh sebelum maupun sesudah order selesai (bahkan sesudah BAST dibuat)
 *   POST /order/@id/laporan-akhir/ttd/hapus    hapus file TTD
 *   GET  /order/@id/laporan-akhir/ttd          lihat PDF TTD (?unduh=1 untuk mengunduh)
 * Kolom: order_layanan.laporan_akhir_ttd_file / _nama / _at / _oleh. Lama penandatanganan = laporan_akhir_at (belum TTD diunggah) s/d laporan_akhir_ttd_at.
 *
 * Data disimpan di kolom order_layanan.laporan_akhir_* (dibuat otomatis oleh OrderLayanan::ensureColumns).
 * File disimpan di storage/laporan_akhir/ (di luar folder publik), dibuka hanya lewat route di atas.
 */
class LaporanAkhirController extends Controller
{
    const MAKS_BYTE = 31457280;   // 30 MB

    protected function dir()
    {
        $d = dirname(__DIR__, 2) . '/storage/laporan_akhir/';
        if (!is_dir($d)) { @mkdir($d, 0755, true); }
        return $d;
    }

    /** Siapa yang boleh upload / hapus / menyelesaikan: Superadmin, Ketua Tim divisi terkait, atau Ketua Pelaksana order ini. */
    protected function bolehKelola(array $order)
    {
        if ($this->isSuperadmin()) { return true; }
        if ($this->isKetuaTimForOrder($order)) { return true; }
        return $this->isTimKerja() && (int) ($order['ketua_pelaksana_id'] ?? 0) === (int) $this->getUserId();
    }

    /** Balasan: JSON untuk permintaan AJAX, selain itu flash + redirect. */
    protected function balas($f3, $ok, $pesan, $kembali, $extra = array())
    {
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
        if ($isAjax) {
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array_merge(array('success' => (bool) $ok, 'message' => $pesan), $extra), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($ok) { $this->setFlashSuccess($pesan); } else { $this->setFlashError($pesan); }
        $f3->reroute($kembali);
    }

    /**
     * Muat order + PO + BAST dan cek syarat umum. Mengembalikan array(order, po, pesanError).
     * Syarat: order ada, pengguna berhak, PO Aktif (disetujui PPK BLU; PO bertanda tangan opsional), belum ada BAST, order belum ditutup.
     */
    protected function konteks($id)
    {
        try { \OrderLayanan::ensureColumns($this->db); } catch (\Throwable $e) {}
        $order = (new \OrderLayanan($this->db))->getDetail($id);
        if (!$order) { return array(null, null, "Order Layanan #{$id} tidak ditemukan."); }
        if (!$this->bolehKelola($order)) {
            return array($order, null, 'Akses Ditolak: Laporan Akhir hanya dapat dikelola oleh Ketua Tim, Ketua Pelaksana order ini, atau Superadmin.');
        }
        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' ORDER BY id DESC LIMIT 1', array(1 => $id));
        $po = $r ? $r[0] : null;
        if (!$po || empty($po['validasi_keuangan_at'])) {
            return array($order, $po, 'Laporan Akhir baru terbuka setelah PO disetujui PPK BLU (PO Aktif).');
        }
        $bast = (new \OptiBast($this->db))->getByOrderId($id);
        if (!empty($bast) || ($order['status'] ?? '') === 'selesai') {
            return array($order, $po, 'BAST sudah dibuat / order sudah selesai, Laporan Akhir tidak bisa diubah lagi.');
        }
        return array($order, $po, '');
    }

    protected function namaPengguna()
    {
        return isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : (isset($_SESSION['nama_user']) ? $_SESSION['nama_user'] : 'User');
    }

    // ---------------------------------------------------------------- upload
    public function unggah($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $back = "/order/{$id}?tahap=11";
        list($order, $po, $err) = $this->konteks($id);
        if ($err !== '') { return $this->balas($f3, false, $err, $back); }
        // setelah Selesai, file hanya boleh ditambahkan kalau belum ada (tidak boleh diganti)
        if (!empty($order['laporan_akhir_selesai_at']) && !empty($order['laporan_akhir_file'])) {
            return $this->balas($f3, false, 'Laporan Akhir sudah Selesai, file tidak bisa diganti lagi.', $back);
        }

        $file = isset($_FILES['file_laporan']) ? $_FILES['file_laporan'] : null;
        if (!$file || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
            $lebih = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            if ($lebih > 0 && empty($_FILES)) { return $this->balas($f3, false, 'Ukuran file terlalu besar untuk dikirim. Maksimal 30 MB.', $back); }
            return $this->balas($f3, false, 'Pilih file PDF laporan akhir terlebih dahulu.', $back);
        }
        if ((int) $file['error'] === UPLOAD_ERR_INI_SIZE || (int) $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > self::MAKS_BYTE) {
            return $this->balas($f3, false, 'Ukuran file maksimal 30 MB. Pilih file yang lebih kecil.', $back);
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] <= 0 || !is_uploaded_file($file['tmp_name'])) {
            return $this->balas($f3, false, 'Terjadi kesalahan saat mengunggah file. Coba lagi.', $back);
        }
        if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'pdf') {
            return $this->balas($f3, false, 'Format file harus PDF.', $back);
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string) finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $kepala = (string) @file_get_contents($file['tmp_name'], false, null, 0, 5);
        if ($mime !== 'application/pdf' || $kepala !== '%PDF-') {
            return $this->balas($f3, false, 'Isi file tidak sesuai dengan format PDF.', $back);
        }

        $dir = $this->dir();
        $simpan = bin2hex(random_bytes(12)) . '.pdf';
        if (!move_uploaded_file($file['tmp_name'], $dir . $simpan)) {
            return $this->balas($f3, false, 'Gagal menyimpan file ke server.', $back);
        }
        $nama = preg_replace('/[\x00-\x1F\\\\\/:*?"<>|]+/u', '-', basename($file['name']));
        $lama = (string) ($order['laporan_akhir_file'] ?? '');
        $oleh = $this->namaPengguna();
        $this->db->exec(
            'UPDATE order_layanan SET laporan_akhir_file = ?, laporan_akhir_nama = ?, laporan_akhir_at = NOW(), laporan_akhir_oleh = ? WHERE id = ?',
            array(1 => $simpan, 2 => $nama, 3 => $oleh, 4 => $id)
        );
        if ($lama !== '' && $lama !== $simpan && basename($lama) === $lama) { @unlink($dir . $lama); }

        $this->logActivity($id, 'laporan_akhir', 'upload_laporan_akhir', 'Upload laporan akhir: ' . $nama);
        try {
            $ordLbl = \NotificationService::formatOrderLabel($order, $id);
            $layananLa = strtolower(trim((string) ($order['jenis_layanan_opti'] ?? 'semua')));
            if (in_array($layananLa, ['selulosa', 'lingkungan'], true)) {
                \NotificationService::send($this->db, array(
                    'order_id'        => $id,
                    'target_role'     => 'ketua_tim',
                    'target_layanan'  => $layananLa,
                    'judul'           => 'Laporan Akhir Diunggah',
                    'pesan'           => "Berkas Laporan Akhir untuk order {$ordLbl} telah diunggah oleh {$oleh} ({$nama}).",
                    'tipe'            => 'info',
                    'icon'            => 'bi-file-earmark-pdf-fill',
                    'link_url'        => "/order/{$id}?tahap=11",
                    'created_by'      => (int) $this->getUserId() ?: null,
                    'created_by_name' => $oleh,
                ));
            }
        } catch (\Throwable $eNotifLa) {}
        return $this->balas($f3, true, 'Laporan akhir berhasil di-upload.', $back, array('nama' => $nama, 'ukuran' => (int) $file['size']));
    }

    // ---------------------------------------------------------------- hapus
    public function hapus($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $back = "/order/{$id}?tahap=11";
        list($order, $po, $err) = $this->konteks($id);
        if ($err !== '') { return $this->balas($f3, false, $err, $back); }
        if (!empty($order['laporan_akhir_selesai_at'])) {
            return $this->balas($f3, false, 'Laporan Akhir sudah Selesai, file tidak bisa dihapus.', $back);
        }
        $lama = (string) ($order['laporan_akhir_file'] ?? '');
        $lamaTtd = (string) ($order['laporan_akhir_ttd_file'] ?? '');
        // laporan TTD bergantung pada laporan belum TTD: ikut dibersihkan supaya tidak ada file TTD tanpa laporan awal
        $this->db->exec('UPDATE order_layanan SET laporan_akhir_file = NULL, laporan_akhir_nama = NULL, laporan_akhir_at = NULL, laporan_akhir_oleh = NULL, laporan_akhir_ttd_file = NULL, laporan_akhir_ttd_nama = NULL, laporan_akhir_ttd_at = NULL, laporan_akhir_ttd_oleh = NULL WHERE id = ?', array(1 => $id));
        if ($lama !== '' && basename($lama) === $lama) { @unlink($this->dir() . $lama); }
        if ($lamaTtd !== '' && basename($lamaTtd) === $lamaTtd) { @unlink($this->dir() . $lamaTtd); }
        $this->logActivity($id, 'laporan_akhir', 'hapus_laporan_akhir', 'Hapus file laporan akhir (sebelum diselesaikan)');
        return $this->balas($f3, true, 'File laporan akhir dihapus.', $back);
    }

    // ---------------------------------------------------------------- selesai
    public function selesai($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $back = "/order/{$id}?tahap=11";
        list($order, $po, $err) = $this->konteks($id);
        if ($err !== '') { return $this->balas($f3, false, $err, $back); }
        if (!empty($order['laporan_akhir_selesai_at'])) {
            return $this->balas($f3, true, 'Laporan Akhir sudah diselesaikan sebelumnya.', $back);
        }
        // Laporan akhir WAJIB: tanpa file PDF yang tersimpan, order tidak bisa diselesaikan
        $fileLa = (string) ($order['laporan_akhir_file'] ?? '');
        if ($fileLa === '' || basename($fileLa) !== $fileLa || !is_file($this->dir() . $fileLa)) {
            return $this->balas($f3, false, 'Laporan akhir wajib diunggah (PDF) sebelum order bisa diselesaikan.', $back);
        }
        $oleh = $this->namaPengguna();
        $this->db->exec('UPDATE order_layanan SET laporan_akhir_selesai_at = NOW(), laporan_akhir_selesai_oleh = ? WHERE id = ?', array(1 => $oleh, 2 => $id));
        // BAST otomatis: kalau PKS sudah dibuat, draf BAST langsung dibuat dari PKS (Ketua Tim diberi tahu). Kalau PKS belum, dibuat saat PKS selesai.
        try { \OptiBast::siapkanDraf($this->db, $id, (int) $this->getUserId(), $oleh); } catch (\Throwable $e) {}
        $this->logActivity($id, 'laporan_akhir', 'selesai_laporan_akhir', 'Order diselesaikan (Laporan Akhir) dengan laporan akhir terlampir');
        $pks = !empty($po['kontrak_dibuat_at']);
        if (!$pks) {
            try {
                $cekPksLa = $this->db->exec("SELECT id FROM pks_kontrak WHERE order_id = ? AND status = 'selesai' LIMIT 1", array(1 => $id));
                if (!empty($cekPksLa)) {
                    $pks = true;
                }
            } catch (\Throwable $ePksLa) {}
        }
        try {
            $ordLbl = \NotificationService::formatOrderLabel($order, $id);
            $layananLa = strtolower(trim((string) ($order['jenis_layanan_opti'] ?? 'semua')));
            $uidCur = (int) $this->getUserId();

            // 1. Notif ke Ketua Tim Mitra
            \NotificationService::send($this->db, array(
                'order_id'        => $id,
                'target_role'     => 'ketua_tim_mitra',
                'target_layanan'  => 'semua',
                'judul'           => 'Laporan Akhir Selesai',
                'pesan'           => "Laporan Akhir order {$ordLbl} telah diselesaikan oleh {$oleh}." . ($pks ? ' Draf BAST siap dilengkapi.' : ' Menunggu PKS selesai untuk penerbitan BAST.'),
                'tipe'            => 'success',
                'icon'            => 'bi-check-circle-fill',
                'link_url'        => "/order/{$id}?tahap=11",
                'created_by'      => $uidCur ?: null,
                'created_by_name' => $oleh,
            ));

            // 2. Jika PKS belum selesai -> notif ke Katim & pengingat ke Humas
            if (!$pks) {
                if (in_array($layananLa, ['selulosa', 'lingkungan'], true)) {
                    \NotificationService::send($this->db, array(
                        'order_id'        => $id,
                        'target_role'     => 'ketua_tim',
                        'target_layanan'  => $layananLa,
                        'judul'           => 'Laporan Akhir Selesai (Menunggu PKS)',
                        'pesan'           => "Laporan Akhir order {$ordLbl} telah diselesaikan oleh {$oleh}. BAST akan terbuka otomatis setelah PKS selesai.",
                        'tipe'            => 'info',
                        'icon'            => 'bi-check-circle-fill',
                        'link_url'        => "/order/{$id}?tahap=11",
                        'created_by'      => $uidCur ?: null,
                        'created_by_name' => $oleh,
                    ));
                }
                \NotificationService::send($this->db, array(
                    'order_id'        => $id,
                    'target_role'     => 'humas',
                    'target_layanan'  => 'semua',
                    'judul'           => 'Laporan Akhir Selesai — Menunggu PKS untuk BAST',
                    'pesan'           => "Laporan Akhir order {$ordLbl} sudah selesai. Mohon segera selesaikan PKS agar BAST dapat diterbitkan.",
                    'tipe'            => 'warning',
                    'icon'            => 'bi-file-earmark-text',
                    'link_url'        => "/order/{$id}#pane-stage-10",
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $oleh,
                ));
            }
        } catch (\Throwable $eNotifLaSel) {}
        $pesan = $pks ? 'Order diselesaikan. BAST sudah disiapkan otomatis untuk Ketua Tim.' : 'Order diselesaikan. BAST disiapkan otomatis setelah PKS dibuat.';
        return $this->balas($f3, true, $pesan, $back, array('pks' => $pks));
    }

    // ---------------------------------------------------------------- laporan akhir yang sudah ditandatangani (TTD)
    /**
     * Konteks untuk laporan TTD: pengguna berhak, PO Aktif, dan laporan (belum TTD) sudah diunggah.
     * Tidak seperti konteks(): tidak ditolak kalau order sudah selesai / BAST sudah ada, karena laporan TTD memang menyusul belakangan.
     */
    protected function konteksTtd($id)
    {
        try { \OrderLayanan::ensureColumns($this->db); } catch (\Throwable $e) {}
        $order = (new \OrderLayanan($this->db))->getDetail($id);
        if (!$order) { return array(null, null, "Order Layanan #{$id} tidak ditemukan."); }
        if (!$this->bolehKelola($order)) {
            return array($order, null, 'Akses Ditolak: Laporan Akhir hanya dapat dikelola oleh Ketua Tim, Ketua Pelaksana order ini, atau Superadmin.');
        }
        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' ORDER BY id DESC LIMIT 1', array(1 => $id));
        $po = $r ? $r[0] : null;
        if (!$po || empty($po['validasi_keuangan_at'])) {
            return array($order, $po, 'Laporan Akhir baru terbuka setelah PO disetujui PPK BLU (PO Aktif).');
        }
        $awal = trim((string) ($order['laporan_akhir_file'] ?? ''));
        if ($awal === '' || basename($awal) !== $awal || !is_file($this->dir() . $awal)) {
            return array($order, $po, 'Unggah laporan akhir (belum TTD) dulu, baru laporan yang sudah TTD bisa diunggah.');
        }
        return array($order, $po, '');
    }

    /** Validasi + simpan satu file PDF dari field 'file_laporan'. Mengembalikan array(namaSimpan, namaAsli, ukuran) atau string pesan error. */
    protected function simpanPdf()
    {
        $file = isset($_FILES['file_laporan']) ? $_FILES['file_laporan'] : null;
        if (!$file || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
            $lebih = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            if ($lebih > 0 && empty($_FILES)) { return 'Ukuran file terlalu besar untuk dikirim. Maksimal 30 MB.'; }
            return 'Pilih file PDF laporan akhir terlebih dahulu.';
        }
        if ((int) $file['error'] === UPLOAD_ERR_INI_SIZE || (int) $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > self::MAKS_BYTE) {
            return 'Ukuran file maksimal 30 MB. Pilih file yang lebih kecil.';
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] <= 0 || !is_uploaded_file($file['tmp_name'])) {
            return 'Terjadi kesalahan saat mengunggah file. Coba lagi.';
        }
        if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'pdf') { return 'Format file harus PDF.'; }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string) finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $kepala = (string) @file_get_contents($file['tmp_name'], false, null, 0, 5);
        if ($mime !== 'application/pdf' || $kepala !== '%PDF-') { return 'Isi file tidak sesuai dengan format PDF.'; }
        $simpan = bin2hex(random_bytes(12)) . '.pdf';
        if (!move_uploaded_file($file['tmp_name'], $this->dir() . $simpan)) { return 'Gagal menyimpan file ke server.'; }
        $nama = preg_replace('/[\x00-\x1F\\\\\/:*?"<>|]+/u', '-', basename($file['name']));
        return array($simpan, $nama, (int) $file['size']);
    }

    public function unggahTtd($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $back = "/order/{$id}?tahap=11";
        list($order, $po, $err) = $this->konteksTtd($id);
        if ($err !== '') { return $this->balas($f3, false, $err, $back); }
        $h = $this->simpanPdf();
        if (is_string($h)) { return $this->balas($f3, false, $h, $back); }
        list($simpan, $nama, $ukuran) = $h;
        $lama = (string) ($order['laporan_akhir_ttd_file'] ?? '');
        $oleh = $this->namaPengguna();
        $this->db->exec(
            'UPDATE order_layanan SET laporan_akhir_ttd_file = ?, laporan_akhir_ttd_nama = ?, laporan_akhir_ttd_at = NOW(), laporan_akhir_ttd_oleh = ? WHERE id = ?',
            array(1 => $simpan, 2 => $nama, 3 => $oleh, 4 => $id)
        );
        if ($lama !== '' && $lama !== $simpan && basename($lama) === $lama) { @unlink($this->dir() . $lama); }
        $this->logActivity($id, 'laporan_akhir', 'upload_laporan_akhir_ttd', 'Upload laporan akhir yang sudah ditandatangani: ' . $nama);
        try {
            $ordLbl = \NotificationService::formatOrderLabel($order, $id);
            $layananLa = strtolower(trim((string) ($order['jenis_layanan_opti'] ?? 'semua')));
            $uidCur = (int) $this->getUserId();

            \NotificationService::send($this->db, array(
                'order_id'        => $id,
                'target_role'     => 'ketua_tim_mitra',
                'target_layanan'  => 'semua',
                'judul'           => 'Laporan Akhir Bertanda Tangan Diunggah',
                'pesan'           => "Berkas Laporan Akhir bertanda tangan untuk order {$ordLbl} telah diunggah oleh {$oleh}.",
                'tipe'            => 'success',
                'icon'            => 'bi-file-earmark-check-fill',
                'link_url'        => "/order/{$id}?tahap=11",
                'created_by'      => $uidCur ?: null,
                'created_by_name' => $oleh,
            ));

            if (in_array($layananLa, ['selulosa', 'lingkungan'], true)) {
                \NotificationService::send($this->db, array(
                    'order_id'        => $id,
                    'target_role'     => 'ketua_tim',
                    'target_layanan'  => $layananLa,
                    'judul'           => 'Laporan Akhir Bertanda Tangan Diunggah',
                    'pesan'           => "Berkas Laporan Akhir bertanda tangan untuk order {$ordLbl} telah diunggah oleh {$oleh}.",
                    'tipe'            => 'success',
                    'icon'            => 'bi-file-earmark-check-fill',
                    'link_url'        => "/order/{$id}?tahap=11",
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $oleh,
                ));
            }
        } catch (\Throwable $eNotifLaTtd) {}
        $baru = $this->db->exec('SELECT laporan_akhir_at, laporan_akhir_ttd_at FROM order_layanan WHERE id = ? LIMIT 1', array(1 => $id));
        $tglTtd = ($baru && !empty($baru[0]['laporan_akhir_ttd_at']) && strtotime($baru[0]['laporan_akhir_ttd_at'])) ? date('d M Y, H:i', strtotime($baru[0]['laporan_akhir_ttd_at'])) : '';
        return $this->balas($f3, true, 'Laporan akhir yang sudah ditandatangani berhasil di-upload.', $back, array('nama' => $nama, 'ukuran' => $ukuran, 'at' => $tglTtd, 'oleh' => $oleh));
    }

    public function hapusTtd($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $back = "/order/{$id}?tahap=11";
        list($order, $po, $err) = $this->konteksTtd($id);
        if ($err !== '') { return $this->balas($f3, false, $err, $back); }
        $lama = (string) ($order['laporan_akhir_ttd_file'] ?? '');
        $this->db->exec('UPDATE order_layanan SET laporan_akhir_ttd_file = NULL, laporan_akhir_ttd_nama = NULL, laporan_akhir_ttd_at = NULL, laporan_akhir_ttd_oleh = NULL WHERE id = ?', array(1 => $id));
        if ($lama !== '' && basename($lama) === $lama) { @unlink($this->dir() . $lama); }
        $this->logActivity($id, 'laporan_akhir', 'hapus_laporan_akhir_ttd', 'Hapus file laporan akhir yang sudah ditandatangani');
        return $this->balas($f3, true, 'File laporan akhir yang sudah ditandatangani dihapus.', $back);
    }

    public function lihatTtd($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        if (!$this->hasPermission('order:view') && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak.');
            $f3->reroute('/order');
            return;
        }
        $r = $this->db->exec('SELECT laporan_akhir_ttd_file, laporan_akhir_ttd_nama FROM order_layanan WHERE id = ? LIMIT 1', array(1 => $id));
        $nama = $r ? (string) $r[0]['laporan_akhir_ttd_file'] : '';
        $path = $this->dir() . $nama;
        if ($nama === '' || basename($nama) !== $nama || !is_file($path)) {
            $this->setFlashError('File laporan akhir yang sudah ditandatangani tidak ditemukan.');
            $f3->reroute("/order/{$id}");
            return;
        }
        $unduh = (bool) $f3->get('GET.unduh');
        $tampil = (string) $r[0]['laporan_akhir_ttd_nama'];
        $tampil = str_replace('/', '-', $tampil !== '' ? $tampil : $nama);
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $tampil);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($tampil));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    // ---------------------------------------------------------------- lihat / unduh
    public function lihat($f3, $params)
    {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        if (!$this->hasPermission('order:view') && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak.');
            $f3->reroute('/order');
            return;
        }
        $r = $this->db->exec('SELECT laporan_akhir_file, laporan_akhir_nama FROM order_layanan WHERE id = ? LIMIT 1', array(1 => $id));
        $nama = $r ? (string) $r[0]['laporan_akhir_file'] : '';
        $path = $this->dir() . $nama;
        if ($nama === '' || basename($nama) !== $nama || !is_file($path)) {
            $this->setFlashError('File laporan akhir tidak ditemukan.');
            $f3->reroute("/order/{$id}");
            return;
        }
        $unduh = (bool) $f3->get('GET.unduh');
        $tampil = (string) $r[0]['laporan_akhir_nama'];
        $tampil = str_replace('/', '-', $tampil !== '' ? $tampil : $nama);
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $tampil);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($tampil));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
