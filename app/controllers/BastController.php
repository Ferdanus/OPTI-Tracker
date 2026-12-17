<?php

/**
 * Controller untuk mengelola Berita Acara Serah Terima (BAST) & Penutupan Order
 *
 * Form BAST (form + pratinjau dokumen) memakai data PKS yang sudah selesai. Nomor BAST BERBEDA dari nomor kontrak (PKS): nomor BAST diisi manual oleh
 * Humas (kolom "Nomor BAST", bebas format) saat BAST diterbitkan / diarsipkan; nomor PKS tetap tersimpan terpisah (pks_nomor) sebagai dasar perjanjian.
 * Selama belum diisi, nomor_bast berisi penanda 'DRAFT-<id order>' dan BAST tampil "belum bernomor". (BAST lama yang terbit dengan nomor urut sendiri
 * atau dengan nomor PKS tetap memakai nomornya; Humas boleh menggantinya. Tabel bast_nomor_urut dibiarkan.) BAST diselesaikan = order otomatis selesai.
 */
class BastController extends Controller {

    const HARI  = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    const BATAS = array('nomorUrut' => 9, 'nomorBast' => 120, 'perusahaan' => 255, 'alamat' => 1000, 'ttdNama' => 150, 'ttdJabatan' => 200, 'judul' => 1000,
                        'pksNomor' => 120, 'pksNomorP1' => 120, 'keduaNama' => 150, 'keduaJabatan' => 200, 'keduaNip' => 60, 'mengetahuiNama' => 150, 'mengetahuiJabatan' => 150);
    /** Isian wajib saat Selesai: id => label */
    const WAJIB = array('nomorUrut' => 'Nomor urut BAST', 'tanggal' => 'Tanggal BAST', 'perusahaan' => 'Perusahaan', 'ttdNama' => 'Nama penandatangan', 'ttdJabatan' => 'Jabatan penandatangan', 'alamat' => 'Alamat perusahaan',
                        'judul' => 'Judul pekerjaan', 'pksNomorP1' => 'Nomor PKS Pihak Pertama', 'pksNomor' => 'Nomor PKS',
                        'pksTanggal' => 'Tanggal PKS', 'keduaNama' => 'Nama Pihak Kedua', 'keduaJabatan' => 'Jabatan Pihak Kedua', 'keduaNip' => 'NIP Pihak Kedua',
                        'mengetahuiNama' => 'Pejabat yang mengetahui', 'mengetahuiJabatan' => 'Jabatan pejabat yang mengetahui');
    /** Isian wajib saat Ketua Tim mengirim ke Humas (tanggal = hari kirim, pejabat yang mengetahui diisi Humas belakangan) */
    const WAJIB_KIRIM = array('perusahaan' => 'Perusahaan', 'ttdNama' => 'Nama penandatangan', 'ttdJabatan' => 'Jabatan penandatangan', 'alamat' => 'Alamat perusahaan',
                              'judul' => 'Judul pekerjaan', 'pksNomorP1' => 'Nomor PKS Pihak Pertama', 'pksNomor' => 'Nomor PKS', 'pksTanggal' => 'Tanggal PKS', 'keduaNama' => 'Nama Pihak Kedua', 'keduaJabatan' => 'Jabatan Pihak Kedua', 'keduaNip' => 'NIP Pihak Kedua');
    /** Isian yang dikunci dari PKS kalau PKS-nya ada */
    const DARI_PKS = array('pksNomor', 'pksTanggal');   // hanya nomor & tanggal PKS yang tetap terkunci; isian lain diisi bawaan PKS tapi boleh diubah / dilengkapi

    /**
     * Form BAST (form + pratinjau dokumen live), isinya mengikuti peran:
     *  - Ketua Tim layanan order ini: lengkapi jabatan + NIP Pihak Kedua, pilih pejabat yang mengetahui, lalu "Kirim ke Humas" (BAST selesai, order ditutup).
     *  - Humas / Admin PKS: menerima BAST (arsip) dan boleh memperbaiki tanggal / pejabat yang mengetahui. BAST langsung selesai saat Ketua Tim mengirim.
     *  - Superadmin: semua isian. Yang lain (termasuk Tim Mitra): hanya melihat.
     * Draf BAST dibuat otomatis oleh sistem (OptiBast::siapkanDraf) begitu PKS + Laporan Akhir selesai (PO bertanda tangan opsional).
     * Route: GET /order/@id/bast  dan  /order/@id/bast/buat
     */
    public function formBast($f3, $params) {
        $this->requirePermission('order:view', '/order');

        $orderId = (int)($params['id'] ?? 0);
        \OptiBast::pastikanSkema($this->db);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($orderId);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$orderId} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $sessionUser = $f3->get('SESSION.user') ?? [];
        $userId = (int)($sessionUser['id'] ?? ($this->getUserId() ?? 0));
        $userNama = $sessionUser['nama'] ?? ($sessionUser['nama_lengkap'] ?? ($_SESSION['nama_lengkap'] ?? 'Sistem'));
        \OptiBast::siapkanDraf($this->db, $orderId, $userId, (string) $userNama);   // order lama / hook yang terlewat

        $bastModel = new OptiBast($this->db);
        $bast = $bastModel->getByOrderId($orderId);
        $mode = $this->modeBast($order);
        $urlKembali = ($mode === 'humas') ? '/humas/bast' : '/order/' . $orderId;

        if (empty($bast)) {
            if ($mode !== 'penuh' || (!$this->poTtdSudahDiunggah($orderId) && !$this->canEditSubmittedData(true, $orderId))) {
                $this->setFlashError('BAST belum tersedia. BAST dibuat otomatis setelah PKS dibuat Humas dan Laporan Akhir (Tahap 10) diselesaikan.');
                $f3->reroute($urlKembali);
                return;
            }
        }
        $st = strtolower(trim((string) ($bast['status_bast'] ?? '')));
        if ($mode === 'humas' && $st === \OptiBast::ST_DRAF) {
            $this->setFlashError('BAST ini belum dikirim Ketua Tim. Humas baru bisa menyelesaikannya setelah Ketua Tim mengirimnya.');
            $f3->reroute('/humas/bast');
            return;
        }
        if ($mode === 'humas' && ($st === \OptiBast::ST_KIRIM || $st === \OptiBast::ST_SELESAI) && !empty($bast['dikirim_at']) && empty($bast['dibuka_humas_at'])) {
            try { $bastModel->tandaiDibuka((int) $bast['id']); $bast['dibuka_humas_at'] = date('Y-m-d H:i:s'); } catch (\Throwable $e) {}
        }

        // Humas menerima BAST yang sudah selesai sebagai arsip dan tetap boleh memperbaikinya; peran lain tetap terkunci kecuali dibuka Superadmin
        $terkunci = ($st === \OptiBast::ST_SELESAI) && $mode !== 'humas' && !$this->canEditSubmittedData(true, $orderId);
        $boleh = $terkunci ? array() : $this->bolehEdit($mode, $st, $bast);
        $aksi  = $terkunci ? array('draft' => false, 'kirim' => false, 'selesai' => false) : $this->aksiBoleh($mode, $st);

        $pks = $this->ambilPks($orderId);
        $pejabat = $this->daftarPejabat();
        $kepala = $this->pilihKepala($pejabat);

        $v = array(
            'nomorUrut' => '', 'nomorBast' => '', 'tanggal' => date('Y-m-d'),
            'perusahaan' => '', 'alamat' => '', 'ttdNama' => '', 'ttdJabatan' => '', 'judul' => '', 'pksNomor' => '', 'pksNomorP1' => '', 'pksTanggal' => '',
            'keduaNama' => '', 'keduaJabatan' => 'Pembina Industri', 'keduaNip' => '',   // jabatan bawaan Pihak Kedua; tetap bisa diubah
            'mengetahuiNama' => '', 'mengetahuiJabatan' => '',
        );
        $pksAsli = array();
        if (empty($bast) && $mode === 'penuh') { $v['mengetahuiNama'] = $kepala['nama']; $v['mengetahuiJabatan'] = $kepala['jabatan']; }   // BAST manual (Superadmin): usulan awal Kepala Balai
        if ($pks) {
            $v['perusahaan'] = $this->namaPerusahaan($pks, $order);
            $v['alamat']     = $this->teksPolos($pks['alamat_perusahaan']);
            $v['ttdNama']    = (string) $pks['ttd_nama'];
            $v['ttdJabatan'] = (string) $pks['ttd_jabatan'];
            $v['judul']      = $this->teksPolos($pks['judul']);
            $v['pksNomor']   = (string) $pks['nomor_pks'];
            $v['pksNomorP1'] = $this->nomorPihakPertama($pks);
            $v['pksTanggal'] = $pks['tanggal_perjanjian'] ? substr((string) $pks['tanggal_perjanjian'], 0, 10) : '';
            foreach (array('perusahaan', 'alamat', 'ttdNama', 'ttdJabatan', 'judul', 'pksNomorP1') as $id) { $pksAsli[$id] = (string) $v[$id]; }   // isian asli dari PKS: pembanding badge "Diubah di BAST"
        } else {
            $v['perusahaan'] = trim((string) ($order['nama_perusahaan'] ?? ''));
            $v['alamat']     = trim((string) ($order['alamat'] ?? '')) === '-' ? '' : trim((string) ($order['alamat'] ?? ''));
            $v['judul']      = trim((string) ($order['judul_kegiatan'] ?? ''));
        }

        $status = 'baru';
        $nomorTerbit = '';
        $fileUrl = '';
        if (!empty($bast)) {
            $status = ($st === \OptiBast::ST_SELESAI) ? 'selesai' : ($st === \OptiBast::ST_KIRIM ? 'dikirim' : 'draft');
            $dariBast = $this->nilaiDariBast($bast);
            foreach ($dariBast as $id => $nilai) {
                if ($pks && in_array($id, self::DARI_PKS, true) && !in_array($id, $boleh, true)) { continue; }   // PKS jadi sumber kebenaran, kecuali peran yang boleh memperbaikinya (Humas / Superadmin): pakai isian tersimpan
                if (trim((string) $nilai) !== '') { $v[$id] = (string) $nilai; }
            }
            if ($status === 'draft' && $mode === 'katim') { $v['tanggal'] = date('Y-m-d'); }       // tanggal BAST = hari Ketua Tim mengirim ke Humas (Humas bisa mengubahnya)
            elseif ($status === 'draft' && $mode !== 'penuh') { $v['tanggal'] = ''; }            // masih draft Ketua Tim: tanggal baru ada saat dikirim
            if ($status === 'selesai' && !self::nomorBastKosong((string) $bast['nomor_bast'])) { $nomorTerbit = (string) $bast['nomor_bast']; }
            if (!empty($bast['file_dokumen_bast'])) { $fileUrl = $f3->get('BASE') . '/' . $bast['file_dokumen_bast']; }
        }

        if ($status !== 'selesai' && trim((string) $v['mengetahuiNama']) === '' && $kepala['nama'] !== '') {   // bawaan: Kepala, Humas boleh menggantinya
            $v['mengetahuiNama'] = $kepala['nama']; $v['mengetahuiJabatan'] = $kepala['jabatan'];
        }

        // NIP Pihak Kedua: kalau ada di master penandatangan langsung diisi; kalau tidak ada, Ketua Tim mengisinya sendiri
        $v['keduaNip'] = $this->angkaSaja($v['keduaNip']);
        $nipMaster = $this->angkaSaja($this->nipDariMaster($v['keduaNama']));
        if ($status !== 'selesai' && trim((string) $v['keduaNip']) === '' && $nipMaster !== '') { $v['keduaNip'] = $nipMaster; }
        $nipDariMaster = ($nipMaster !== '' && trim((string) $v['keduaNip']) === $nipMaster);

        $info = array('dikirimAt' => '', 'dikirimOleh' => '', 'dibukaHumas' => '');
        if (!empty($bast['dikirim_at'])) {
            $info['dikirimAt'] = date('d-m-Y H:i', strtotime((string) $bast['dikirim_at']));
            if (!empty($bast['dikirim_oleh'])) {
                try {
                    $u = $this->db->exec('SELECT nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1', array(1 => (int) $bast['dikirim_oleh']));
                    $info['dikirimOleh'] = !empty($u) ? (string) $u[0]['nama_user'] : '';
                } catch (\Throwable $e) {}
            }
        }
        if (!empty($bast['dibuka_humas_at'])) { $info['dibukaHumas'] = date('d-m-Y H:i', strtotime((string) $bast['dibuka_humas_at'])); }

        $data = array(
            'order' => array('id' => $orderId, 'nomor' => (string) ($order['nomor_order'] ?? $orderId), 'perusahaan' => (string) ($order['nama_perusahaan'] ?? '')),
            'status' => $status,
            'mode' => $mode,
            'boleh' => array_values($boleh),
            'aksi' => $aksi,
            'terkunci' => $terkunci,
            'info' => $info,
            'kembaliUrl' => $f3->get('BASE') . $urlKembali,
            'nomorTerbit' => $nomorTerbit,
            'nomorBast' => trim((string) $v['nomorBast']),   // nomor BAST diisi manual Humas (beda dari nomor PKS); kosong = belum bernomor
            'pksAda' => (bool) $pks,
            'vals' => $v,
            'pksAsli' => (object) $pksAsli,
            'pejabat' => $pejabat,
            'urutUtama' => $this->urutanUtama,
            'nipMaster' => $nipDariMaster,
            'fileUrl' => $fileUrl,
        );
        $f3->set('bast_json', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('order', $order);
        $f3->set('bast_kembali', $f3->get('BASE') . $urlKembali);

        // Audit Tahap 9: BAST dibuka Tim Mitra / Superadmin (First Time Only)
        if ($userId > 0 && $orderId > 0 && ($this->isTimMitra() || $this->isSuperadmin())) {
            \StageAudit::recordDibaca($this->db, $orderId, 9, $userId, $userNama, 'Tim Mitra');
            try {
                $hasLogged = $this->db->exec(
                    "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND (aksi = 'melihat_tahap_9' OR aksi = 'melihat_tahap_bast') LIMIT 1",
                    [1 => $orderId, 2 => $userId]
                );
                if (empty($hasLogged)) {
                    $this->logActivity($orderId, 'bast', 'melihat_tahap_bast', 'Melihat dokumen BAST');
                }
            } catch (\Exception $e) {}
        }

        // ?fragment=1 : hanya isi form (tanpa layout), dipasang langsung di kartu Tahap 11 Detail Order (bukan di dalam iframe)
        if ((string) $f3->get('GET.fragment') === '1') {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo \Template::instance()->render('bast/form.html');
            return;
        }

        // menu sidebar yang aktif: Humas (atau Superadmin yang membukanya dari daftar BAST Humas) tetap di menu BAST, bukan Daftar Order
        $dariHumas = ($mode === 'humas') || (strpos((string) ($_SERVER['HTTP_REFERER'] ?? ''), '/humas/bast') !== false);
        $this->render('bast/form.html', "Berita Acara Serah Terima - Order #{$order['nomor_order']}", $dariHumas ? 'bast_humas' : 'order');
    }

    /* ---------- peran dan hak edit ---------- */

    /** penuh = Superadmin; humas = Humas / Admin PKS; katim = Ketua Tim layanan order ini; lihat = selain itu (termasuk Tim Mitra). */
    protected function modeBast(array $order) {
        if ($this->isSuperadmin()) { return 'penuh'; }
        $role = (string) $this->getUserRole();
        if ($role === 'humas' || $role === 'admin_kontrak') { return 'humas'; }
        if ($this->isKetuaTim() && $this->isKetuaTimForOrder($order)) { return 'katim'; }
        return 'lihat';
    }

    /** Isian yang boleh diubah mode ini pada status BAST ini ('berkas' = unggah BAST bertanda tangan). Selain itu terkunci. */
    protected function bolehEdit($mode, $st, $bast) {
        if ($mode === 'penuh') {
            return array('nomorBast', 'nomorUrut', 'tanggal', 'perusahaan', 'alamat', 'ttdNama', 'ttdJabatan', 'judul', 'pksNomor', 'pksNomorP1', 'pksTanggal', 'keduaNama', 'keduaJabatan', 'keduaNip', 'mengetahuiNama', 'mengetahuiJabatan', 'berkas');
        }
        if ($mode === 'katim' && $st === \OptiBast::ST_DRAF) {
            $b = array('perusahaan', 'alamat', 'ttdNama', 'ttdJabatan', 'judul', 'pksNomorP1', 'keduaJabatan', 'keduaNip', 'mengetahuiNama', 'mengetahuiJabatan');   // Ketua Tim juga boleh memilih pejabat yang mengetahui (bawaan Kepala)
            if (!$bast || trim((string) ($bast['pihak_kedua_nama'] ?? '')) === '') { $b[] = 'keduaNama'; }   // belum ada Ketua Tim terdaftar: diketik sendiri
            return $b;
        }
        if ($mode === 'humas' && ($st === \OptiBast::ST_KIRIM || $st === \OptiBast::ST_SELESAI)) {
            return array('nomorBast', 'nomorUrut', 'tanggal', 'perusahaan', 'alamat', 'ttdNama', 'ttdJabatan', 'judul', 'pksNomor', 'pksNomorP1', 'pksTanggal', 'mengetahuiNama', 'mengetahuiJabatan', 'berkas');   // nomor & tanggal PKS bawaan PKS, Humas boleh memperbaiki kalau keliru / belum terisi   // nomor BAST diisi Humas; tanggal terisi dari tanggal kirim Ketua Tim, Humas boleh mengubah
        }
        return array();
    }

    /** Tombol aksi yang berlaku untuk mode + status ini. */
    protected function aksiBoleh($mode, $st) {
        $a = array('draft' => false, 'kirim' => false, 'selesai' => false);
        if ($mode === 'penuh') { $a['draft'] = true; $a['selesai'] = true; }
        elseif ($mode === 'katim' && $st === \OptiBast::ST_DRAF) { $a['draft'] = true; $a['kirim'] = true; }
        elseif ($mode === 'humas' && ($st === \OptiBast::ST_KIRIM || $st === \OptiBast::ST_SELESAI)) { $a['draft'] = true; $a['selesai'] = true; }
        return $a;
    }

    /** true bila nomor_bast belum diisi (kosong atau penanda 'DRAFT-<id order>'). */
    protected static function nomorBastKosong($n) {
        $n = trim((string) $n);
        return $n === '' || strpos($n, 'DRAFT') === 0;
    }

    /** Baris opti_bast -> nilai isian form (kunci sama dengan input form). */
    protected function nilaiDariBast(array $b) {
        $peta = array('nomorUrut' => 'nomor_urut', 'perusahaan' => 'pihak_pertama_perusahaan', 'alamat' => 'pihak_pertama_alamat', 'ttdNama' => 'pihak_pertama_nama',
                      'ttdJabatan' => 'pihak_pertama_jabatan', 'judul' => 'judul_pekerjaan', 'pksNomor' => 'pks_nomor', 'pksNomorP1' => 'pks_nomor_p1', 'keduaNama' => 'pihak_kedua_nama',
                      'keduaJabatan' => 'pihak_kedua_jabatan', 'keduaNip' => 'pihak_kedua_nip', 'mengetahuiNama' => 'mengetahui_nama', 'mengetahuiJabatan' => 'mengetahui_jabatan');
        $h = array();
        foreach ($peta as $id => $kol) { $h[$id] = isset($b[$kol]) ? (string) $b[$kol] : ''; }
        $h['nomorBast']  = (isset($b['nomor_bast']) && !self::nomorBastKosong((string) $b['nomor_bast'])) ? trim((string) $b['nomor_bast']) : '';
        $h['tanggal']    = !empty($b['tanggal_bast']) ? substr((string) $b['tanggal_bast'], 0, 10) : '';
        $h['pksTanggal'] = !empty($b['pks_tanggal']) ? substr((string) $b['pks_tanggal'], 0, 10) : '';
        return $h;
    }

    /**
     * POST /order/@id/bast/ttd : unggah dokumen BAST bertanda tangan (PDF) dari daftar BAST Humas.
     * Nama file mengikuti perusahaan: bast_PT_Nama_Perusahaan.pdf (disimpan di uploads/bast/ord_<id>/ supaya tidak bentrok antar order).
     */
    public function unggahTtd($f3, $params) {
        $orderId = (int) ($params['id'] ?? 0);
        $this->izinkanJson('order:view');
        \OptiBast::pastikanSkema($this->db);
        $order = (new OrderLayanan($this->db))->getDetail($orderId);
        if (!$order) { $this->json(array('ok' => false, 'pesan' => "Order #{$orderId} tidak ditemukan."), 404); }
        $bastModel = new OptiBast($this->db);
        $bast = $bastModel->getByOrderId($orderId);
        if (!$bast) { $this->json(array('ok' => false, 'pesan' => 'BAST untuk order ini belum ada.'), 409); }
        $mode = $this->modeBast($order);
        $st = strtolower(trim((string) ($bast['status_bast'] ?? '')));
        if ($st === \OptiBast::ST_SELESAI && $mode !== 'humas' && !$this->canEditSubmittedData(true, $orderId)) {
            $this->json(array('ok' => false, 'pesan' => 'Dokumen BAST sudah selesai dan dikunci. Hubungi Superadmin untuk membuka izin edit.'), 423);
        }
        if (!in_array('berkas', $this->bolehEdit($mode, $st, $bast), true)) {
            $this->json(array('ok' => false, 'pesan' => 'Anda tidak punya akses untuk mengunggah dokumen BAST bertanda tangan.'), 403);
        }
        $up = isset($_FILES['file_bast']) ? $_FILES['file_bast'] : null;
        if (!$up || (int) $up['error'] !== UPLOAD_ERR_OK || empty($up['tmp_name'])) {
            $this->json(array('ok' => false, 'pesan' => 'Pilih berkas PDF dulu.'), 422);
        }
        $ext = strtolower(pathinfo((string) $up['name'], PATHINFO_EXTENSION));
        $kepala = (string) @file_get_contents($up['tmp_name'], false, null, 0, 5);
        if ($ext !== 'pdf' || strpos($kepala, '%PDF') !== 0) { $this->json(array('ok' => false, 'pesan' => 'Berkas harus berformat PDF.'), 422); }
        if ((int) $up['size'] > 10 * 1024 * 1024) { $this->json(array('ok' => false, 'pesan' => 'Ukuran berkas maksimal 10 MB.'), 422); }

        $nama = self::namaBerkasTtd(trim((string) $bast['pihak_pertama_perusahaan']) !== '' ? $bast['pihak_pertama_perusahaan'] : ($order['nama_perusahaan'] ?? ''));
        $dir = 'uploads/bast/ord_' . $orderId . '/';
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        $target = $dir . $nama;
        $lama = trim((string) ($bast['file_dokumen_bast'] ?? ''));
        if (!move_uploaded_file($up['tmp_name'], $target)) { $this->json(array('ok' => false, 'pesan' => 'Berkas gagal disimpan di server.'), 500); }
        try {
            $bastModel->simpanBerkas((int) $bast['id'], $target);
        } catch (\Throwable $e) {
            if ($target !== $lama) { @unlink($target); }
            $this->json(array('ok' => false, 'pesan' => 'Gagal menyimpan dokumen. Detail: ' . $e->getMessage()), 500);
        }
        if ($lama !== '' && $lama !== $target && strpos($lama, 'uploads/bast/') === 0 && strpos($lama, '..') === false && is_file($lama)) { @unlink($lama); }   // dokumen lama diganti
        if (!empty($order['po_id'])) {
            try { $this->db->exec('UPDATE po SET bast_dokumen = ? WHERE id = ?', array(1 => $target, 2 => (int) $order['po_id'])); } catch (\Throwable $e) {}
        }
        try { $this->logActivity($orderId, 'bast', 'unggah_ttd_bast', 'Mengunggah dokumen BAST bertanda tangan (' . $nama . ')'); } catch (\Throwable $e) {}
        try {
            $ordLblBast = \NotificationService::formatOrderLabel($order, $orderId);
            $ptBast = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
            $layananBast = strtolower(trim((string) ($order['jenis_layanan_opti'] ?? 'semua')));
            $uidCur = (int) $this->getUserId();
            $actorBast = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Humas');

            \NotificationService::send($this->db, array(
                'order_id'        => $orderId,
                'target_role'     => 'ketua_tim_mitra',
                'target_layanan'  => 'semua',
                'judul'           => 'BAST Bertanda Tangan Diunggah',
                'pesan'           => "Dokumen BAST bertanda tangan untuk order {$ordLblBast} ({$ptBast}) telah diunggah oleh {$actorBast}.",
                'tipe'            => 'success',
                'icon'            => 'bi-file-earmark-check-fill',
                'link_url'        => "/order/{$orderId}",
                'created_by'      => $uidCur ?: null,
                'created_by_name' => $actorBast,
            ));

            if (in_array($layananBast, ['selulosa', 'lingkungan'], true)) {
                \NotificationService::send($this->db, array(
                    'order_id'        => $orderId,
                    'target_role'     => 'ketua_tim',
                    'target_layanan'  => $layananBast,
                    'judul'           => 'BAST Bertanda Tangan Diunggah',
                    'pesan'           => "Dokumen BAST bertanda tangan untuk order {$ordLblBast} ({$ptBast}) telah diunggah oleh {$actorBast}.",
                    'tipe'            => 'success',
                    'icon'            => 'bi-file-earmark-check-fill',
                    'link_url'        => "/order/{$orderId}",
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $actorBast,
                ));
            }

            $ketupelBast = (int) ($order['ketua_pelaksana_id'] ?? 0);
            if ($ketupelBast > 0 && $ketupelBast !== $uidCur) {
                \NotificationService::send($this->db, array(
                    'order_id'        => $orderId,
                    'target_role'     => 'tim_kerja',
                    'target_user_id'  => $ketupelBast,
                    'target_layanan'  => $layananBast,
                    'judul'           => 'BAST Bertanda Tangan Diunggah',
                    'pesan'           => "Dokumen BAST bertanda tangan untuk order {$ordLblBast} ({$ptBast}) telah tersedia.",
                    'tipe'            => 'info',
                    'icon'            => 'bi-file-earmark-check-fill',
                    'link_url'        => "/order/{$orderId}",
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $actorBast,
                    'skip_wa'         => true,
                ));
            }
        } catch (\Throwable $eNotifBastTtd) {}
        $this->json(array('ok' => true, 'file' => $nama, 'url' => $f3->get('BASE') . '/' . $target, 'pesan' => 'Dokumen BAST bertanda tangan tersimpan.'));
    }

    /** bast_PT_Nama_Perusahaan.pdf : awalan PT / CV dipertahankan, selain huruf dan angka jadi garis bawah. */
    protected static function namaBerkasTtd($perusahaan) {
        $p = trim((string) $perusahaan);
        $depan = ''; $isi = $p;
        if (preg_match('/^(PT|CV)\.?\s+(.*)$/i', $p, $m)) { $depan = strtoupper($m[1]) . ' '; $isi = trim($m[2]); }
        $s = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $depan . $isi), '_');
        if ($s === '') { $s = 'dokumen'; }
        return 'bast_' . substr($s, 0, 100) . '.pdf';
    }

    /** POST /order/@id/bast/draft */
    public function simpanBast($f3, $params) {
        $this->prosesSimpan($f3, (int)($params['id'] ?? 0), 'draft');
    }

    /** POST /order/@id/bast/kirim : Ketua Tim mengirim BAST ke Humas (menunggu Humas menyelesaikan). */
    public function kirimBast($f3, $params) {
        $this->prosesSimpan($f3, (int)($params['id'] ?? 0), 'kirim');
    }

    /** POST /order/@id/bast/selesai : Humas menyelesaikan BAST (nomor = nomor PKS, otomatis). */
    public function selesaiBast($f3, $params) {
        $this->prosesSimpan($f3, (int)($params['id'] ?? 0), 'selesai');
    }

    /** GET /order/@id/bast/cek-nomor?urut=12&tanggal=2026-10-21 : bentrok kalau urut + tahun sama dengan BAST lain (aturan sama dengan PKS). */
    public function cekNomor($f3, $params) {
        $this->izinkanJson('order:view');
        $orderId = (int)($params['id'] ?? 0);
        \OptiBast::pastikanSkema($this->db);
        $bastModel = new OptiBast($this->db);
        $bast = $bastModel->getByOrderId($orderId);
        $tgl = $this->tanggalValid((string) $f3->get('GET.tanggal'));
        $ts = strtotime($tgl !== '' ? $tgl : date('Y-m-d'));
        $bulan = (int) date('n', $ts);
        $tahun = (int) date('Y', $ts);
        $urut = $this->urutBersih((string) $f3->get('GET.urut'));
        if ($urut === '') { $this->json(array('ok' => true, 'bentrok' => false, 'nomor' => '')); }
        try {
            $b = $bastModel->cariBentrok((int) $urut, $bulan, $tahun, ($bast && !empty($bast['id_nomor_urut'])) ? (int) $bast['id_nomor_urut'] : null);
        } catch (\Throwable $e) {
            $this->json(array('ok' => false, 'pesan' => 'Gagal memeriksa nomor: ' . $e->getMessage()), 500);
        }
        $this->json(array('ok' => true, 'bentrok' => (bool) $b, 'nomor' => OptiBast::detailNomor($urut, $bulan, $tahun),
                          'pesan' => $b ? OptiBast::pesanBentrok($b, $urut, $bulan, $tahun) : '',
                          'saran' => $b ? $this->teksSaranUrut($tahun, ($bast && !empty($bast['id_nomor_urut'])) ? (int) $bast['id_nomor_urut'] : null) : ''));
    }

    /** Patokan untuk Humas saat nomor bentrok: nomor urut terbesar BAST di sistem pada tahun itu ('' bila tidak bisa dihitung). */
    protected function teksSaranUrut($tahun, $kecualiId = null) {
        try {
            $r = $this->db->exec(
                'SELECT n.nomor_urut, (SELECT o.nomor_order FROM opti_bast b JOIN order_layanan o ON o.id = b.order_id WHERE b.id_nomor_urut = n.id LIMIT 1) AS nomor_order
                   FROM bast_nomor_urut n WHERE n.tahun = ? AND n.id <> ? ORDER BY n.nomor_urut DESC LIMIT 1',
                array(1 => (int) $tahun, 2 => (int) $kecualiId));
        } catch (\Throwable $e) {
            try {
                $r = $this->db->exec('SELECT nomor_urut, NULL AS nomor_order FROM bast_nomor_urut WHERE tahun = ? AND id <> ? ORDER BY nomor_urut DESC LIMIT 1', array(1 => (int) $tahun, 2 => (int) $kecualiId));
            } catch (\Throwable $e2) { return ''; }
        }
        if (empty($r)) { return ''; }
        return 'Nomor BAST terbesar di sistem silopti tahun ' . (int) $tahun . ': ' . (int) $r[0]['nomor_urut'] . (!empty($r[0]['nomor_order']) ? ' (Order ' . $r[0]['nomor_order'] . ')' : '') . '.';
    }

    /** GET /order/@id/bast/unduh : BAST sebagai file Word dari template (storage/templates/bast_template.docx). */
    public function unduh($f3, $params) {
        $this->requirePermission('order:view', '/order');
        $orderId = (int)($params['id'] ?? 0);
        \OptiBast::pastikanSkema($this->db);
        $bast = (new OptiBast($this->db))->getByOrderId($orderId);
        if (!$bast || $bast['status_bast'] !== 'selesai') {
            $f3->error(404, 'BAST belum berstatus selesai, jadi belum bisa diunduh.');
            return;
        }
        $path = dirname(__DIR__, 2) . '/storage/templates/bast_template.docx';
        try {
            $isi = \BastDocx::buat($path, $this->dataDocx($bast));
        } catch (\Throwable $e) {
            $f3->error(500, 'Gagal membuat dokumen Word BAST: ' . $e->getMessage());
            return;
        }
        $per = trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $bast['pihak_pertama_perusahaan']), '-');
        $kodeNama = self::nomorBastKosong((string) $bast['nomor_bast']) ? 'Order-' . (int) $bast['order_id'] : trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $bast['nomor_bast']), '-');
        $nama = 'BAST_' . $kodeNama . ($per !== '' ? '_' . $per : '') . '.docx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $nama . '"');
        header('Content-Length: ' . strlen($isi));
        header('Cache-Control: private, no-store, max-age=0');
        echo $isi;
        exit;
    }

    /** Baris BAST -> penanda template Word. */
    protected function dataDocx(array $b) {
        $ts = strtotime((string) $b['tanggal_bast']) ?: time();
        $tsPks = !empty($b['pks_tanggal']) ? strtotime((string) $b['pks_tanggal']) : false;
        $nip = trim((string) $b['pihak_kedua_nip']);
        $jab = trim((string) $b['pihak_kedua_jabatan']);
        // Nomor PKS di dokumen: nomor perjanjian versi klien (Pihak Pertama, kalau diisi di PKS); nomor kita (Pihak Kedua). Kosong -> tidak ditampilkan.
        $nomorPks = (string) $b['pks_nomor'];
        if (!empty($b['order_id'])) {
            $pksDoc = $this->ambilPks((int) $b['order_id']);
            $p1 = trim((string) (isset($b['pks_nomor_p1']) ? $b['pks_nomor_p1'] : '')) !== '' ? trim((string) $b['pks_nomor_p1']) : ($pksDoc ? $this->nomorPihakPertama($pksDoc) : '');   // isian di BAST (kalau ada) lebih dulu dari PKS
            if ($p1 !== '') { $nomorPks = $p1 . '; ' . $nomorPks; }
        }
        return array(
            'nomor_bast'         => self::nomorBastKosong((string) $b['nomor_bast']) ? '..........' : (string) $b['nomor_bast'],   // belum diberi nomor: titik-titik untuk diisi tangan
            'hari'               => self::HARI[(int) date('N', $ts) - 1],
            'tanggal_kata'       => self::terbilang((int) date('j', $ts)),
            'bulan'              => OptiBast::BULAN[(int) date('n', $ts) - 1],
            'tahun_kata'         => self::terbilang((int) date('Y', $ts)),
            'ttd_nama'           => (string) $b['pihak_pertama_nama'],
            'ttd_jabatan'        => (string) $b['pihak_pertama_jabatan'],
            'perusahaan'         => (string) $b['pihak_pertama_perusahaan'],
            'alamat_perusahaan'  => (string) $b['pihak_pertama_alamat'],
            'kedua_nama'         => (string) $b['pihak_kedua_nama'],
            'kedua_nip_jabatan'  => ($nip !== '' ? 'NIP. ' . $nip . ($jab !== '' ? ' & ' : '') : '') . $jab,
            'judul'              => (string) $b['judul_pekerjaan'],
            'nomor_pks'          => $nomorPks,
            'tanggal_pks'        => $tsPks ? ((int) date('j', $tsPks) . ' ' . OptiBast::BULAN[(int) date('n', $tsPks) - 1] . ' ' . date('Y', $tsPks)) : '',
            'mengetahui_jabatan' => (string) $b['mengetahui_jabatan'],
            'mengetahui_nama'    => (string) $b['mengetahui_nama'],
        );
    }

    /**
     * Simpan BAST. $aksi: 'draft' (simpan), 'kirim' (Ketua Tim -> Humas), 'selesai' (Humas menyelesaikan).
     * Nomor BAST diisi manual oleh Humas (beda dari nomor PKS; tidak didaftarkan ke bast_nomor_urut lagi). Selesai: BAST berstatus selesai dan order otomatis ditutup
     * (Order Selesai) lewat OptiBast::tutupOrder.
     * Isian yang boleh diubah dibatasi menurut peran (bolehEdit); isian lain selalu diambil dari data tersimpan, bukan dari kiriman form.
     */
    protected function prosesSimpan($f3, $orderId, $aksi) {
        $this->izinkanJson('order:view');
        \OptiBast::pastikanSkema($this->db);

        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($orderId);
        if (!$order) { $this->json(array('ok' => false, 'pesan' => "Order #{$orderId} tidak ditemukan."), 404); }

        $final = ($aksi === 'selesai');
        $kirim = ($aksi === 'kirim');
        $bastModel = new OptiBast($this->db);
        $lama = $bastModel->getByOrderId($orderId);
        $mode = $this->modeBast($order);
        $statusLama = $lama ? strtolower(trim((string) ($lama['status_bast'] ?? ''))) : '';

        if (!$lama) {
            if ($mode !== 'penuh') { $this->json(array('ok' => false, 'pesan' => 'BAST belum tersedia. BAST dibuat otomatis setelah PKS dan Laporan Akhir selesai.'), 409); }
            if (!$this->poTtdSudahDiunggah($orderId) && !$this->canEditSubmittedData(true, $orderId)) {
                $this->json(array('ok' => false, 'pesan' => 'BAST belum bisa dibuat: tunggu Humas membuat PKS dan Laporan Akhir selesai.'), 409);
            }
        }
        if ($statusLama === \OptiBast::ST_SELESAI && $mode !== 'humas' && !$this->canEditSubmittedData(true, $orderId)) {
            $this->json(array('ok' => false, 'pesan' => 'Dokumen BAST sudah selesai dan dikunci. Hubungi Superadmin untuk membuka izin edit.'), 423);
        }
        $aksiOk = $this->aksiBoleh($mode, $statusLama);
        if (empty($aksiOk[$aksi])) {
            if ($mode === 'lihat') { $pesan = 'Anda tidak punya akses untuk mengubah BAST ini.'; }
            elseif ($mode === 'katim' && $statusLama !== \OptiBast::ST_DRAF) { $pesan = 'BAST ini sudah dikirim ke Humas dan tidak bisa diubah lagi oleh Ketua Tim.'; }
            elseif ($mode === 'humas') { $pesan = 'BAST ini belum dikirim Ketua Tim, jadi Humas belum bisa menyelesaikannya.'; }
            else { $pesan = 'Tindakan ini tidak tersedia untuk peran Anda pada BAST ini.'; }
            $this->json(array('ok' => false, 'pesan' => $pesan), 403);
        }
        // BAST yang sudah selesai tidak kembali jadi draft. Humas / Superadmin boleh "Simpan Draft" (isian wajib belum perlu lengkap, tidak ada notifikasi,
        // status tetap selesai); "Kirim" (aksi selesai) memeriksa semua isian wajib seperti biasa.
        $draftSaja = false;
        if ($statusLama === \OptiBast::ST_SELESAI) {
            $draftSaja = ($aksi === 'draft' && in_array($mode, array('humas', 'penuh'), true));
            $final = !$draftSaja; $kirim = false;
        }
        // Humas hanya menerima BAST: begitu Ketua Tim mengirim, BAST langsung selesai dan order ditutup (tidak ada lagi langkah "Selesaikan BAST" oleh Humas)
        if ($kirim && $mode === 'katim') { $final = true; }

        // ---- isian: hanya yang boleh diubah peran ini yang diambil dari form ----
        $boleh = $this->bolehEdit($mode, $statusLama, $lama);
        $post = $this->bacaInput($f3);
        if (array_key_exists('keduaNip', $post) && in_array('keduaNip', $boleh, true)) {   // NIP hanya boleh angka dan titik
            $nipIn = trim((string) $post['keduaNip']);
            if ($nipIn !== '' && preg_match('/[^0-9.\s]/', $nipIn)) {
                $this->json(array('ok' => false, 'kosong' => array('keduaNip'), 'pesan' => 'NIP hanya boleh berisi angka dan titik.'), 422);
            }
            $post['keduaNip'] = $this->angkaSaja($nipIn);
            if (strlen($post['keduaNip']) > 20) {
                $this->json(array('ok' => false, 'kosong' => array('keduaNip'), 'pesan' => 'NIP maksimal 20 karakter.'), 422);
            }
        }
        if ($lama) {
            $v = $this->nilaiDariBast($lama);
            foreach ($boleh as $id) { if (array_key_exists($id, $post)) { $v[$id] = $post[$id]; } }
        } else {
            $v = $post;
        }
        $pks = $this->ambilPks($orderId);
        if ($pks) {   // nomor & tanggal PKS dikunci; isian lain: kalau kosong diisi bawaan PKS, kalau sudah diisi / diubah di BAST dipakai apa adanya
            $bawaan = array('perusahaan' => $this->namaPerusahaan($pks, $order), 'alamat' => $this->teksPolos($pks['alamat_perusahaan']),
                            'ttdNama' => trim((string) ($pks['ttd_nama'] ?? '')) !== '' ? trim((string) $pks['ttd_nama']) : trim((string) ($order['pic_klien'] ?? '')), 'ttdJabatan' => (string) $pks['ttd_jabatan'], 'judul' => $this->teksPolos($pks['judul']));
            foreach ($bawaan as $id => $nilaiPks) {
                if (trim((string) (isset($v[$id]) ? $v[$id] : '')) === '') { $v[$id] = $nilaiPks; }
            }
            // nomor & tanggal PKS: ikut PKS, kecuali Humas / Superadmin mengisi / memperbaikinya di BAST (kosong = tetap ikut PKS)
            if (!in_array('pksNomor', $boleh, true) || trim((string) (isset($v['pksNomor']) ? $v['pksNomor'] : '')) === '') { $v['pksNomor'] = (string) $pks['nomor_pks']; }
            if (trim((string) (isset($v['pksNomorP1']) ? $v['pksNomorP1'] : '')) === '') { $v['pksNomorP1'] = $this->nomorPihakPertama($pks); }   // boleh diisi / diubah di BAST; kosong = ikut PKS
            if (!in_array('pksTanggal', $boleh, true) || $this->tanggalValid((string) (isset($v['pksTanggal']) ? $v['pksTanggal'] : '')) === '') { $v['pksTanggal'] = $pks['tanggal_perjanjian'] ? substr((string) $pks['tanggal_perjanjian'], 0, 10) : ''; }
        }
        if (trim((string) (isset($v['mengetahuiNama']) ? $v['mengetahuiNama'] : '')) === '' && $statusLama !== \OptiBast::ST_SELESAI) {   // pejabat yang mengetahui bawaan = Kepala (Humas boleh menggantinya)
            $kp = $this->pilihKepala($this->daftarPejabat());
            if ($kp['nama'] !== '') { $v['mengetahuiNama'] = $kp['nama']; $v['mengetahuiJabatan'] = $kp['jabatan']; }
        }
        if (trim((string) (isset($v['keduaNip']) ? $v['keduaNip'] : '')) === '' && $statusLama !== \OptiBast::ST_SELESAI) {   // NIP kosong: ambil dari master penandatangan kalau ada
            $nm = $this->angkaSaja($this->nipDariMaster(isset($v['keduaNama']) ? $v['keduaNama'] : ''));
            if ($nm !== '') { $v['keduaNip'] = $nm; }
        }
        if ($mode === 'katim' && $kirim) {   // tanggal BAST = hari Ketua Tim mengirim ke Humas
            $v['tanggal'] = date('Y-m-d');
        } elseif ($mode === 'humas' && $this->tanggalValid((string) $v['tanggal']) === '') {   // Humas boleh mengubah tanggal; kalau dikosongkan, pakai tanggal tersimpan
            $v['tanggal'] = ($lama && !empty($lama['tanggal_bast'])) ? substr((string) $lama['tanggal_bast'], 0, 10) : date('Y-m-d');
        }
        if ($v['tanggal'] === '') { $v['tanggal'] = date('Y-m-d'); }

        if ($final || $kirim) {
            $kosong = array(); $label = array();
            foreach (($final ? self::WAJIB : self::WAJIB_KIRIM) as $id => $lbl) {
                if ($id === 'nomorUrut') {   // nomor urut diisi Humas / Superadmin; peran lain tidak ditahan. BAST lama dengan nomor bebas yang sudah ada dianggap terisi.
                    if (!in_array('nomorUrut', $boleh, true)) { continue; }
                    if ($lama && !self::nomorBastKosong((string) $lama['nomor_bast'])) { continue; }
                }
                if ($id === 'pksNomorP1' && $mode === 'katim') { continue; }   // nomor PKS Pihak Pertama (versi klien) opsional untuk Ketua Tim; wajib hanya untuk Humas / Superadmin
                if ($id === 'keduaNip' && !in_array('keduaNip', $boleh, true)) { continue; }   // NIP diisi Ketua Tim; peran lain (mis. Humas pada BAST lama tanpa NIP) tidak bisa mengisinya, jadi tidak ditahan di sini
                if (trim((string) $v[$id]) === '') { $kosong[] = $id; $label[] = $lbl; }
            }
            if ($kosong) {
                $this->json(array('ok' => false, 'kosong' => $kosong, 'pesan' => 'Masih ada isian wajib yang kosong: ' . implode(', ', array_slice($label, 0, 4)) . (count($label) > 4 ? ', dan lainnya' : '') . '.'), 422);
            }
        }

        // ---- berkas BAST bertanda tangan (opsional, Humas / Superadmin) ----
        $fileDokumen = $lama ? ($lama['file_dokumen_bast'] ?: null) : null;
        $fileBaru = null;
        if (in_array('berkas', $boleh, true) && !empty($_FILES['file_bast']['name']) && (int) $_FILES['file_bast']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['file_bast']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, array('pdf', 'doc', 'docx', 'png', 'jpg', 'jpeg'), true) || (int) $_FILES['file_bast']['size'] > 10 * 1024 * 1024) {
                $this->json(array('ok' => false, 'pesan' => 'Berkas BAST harus PDF, DOC, DOCX, JPG, atau PNG dan maksimal 10 MB.'), 422);
            }
            if (function_exists('finfo_open')) {
                $fiBast = @finfo_open(FILEINFO_MIME_TYPE);
                $mimeBast = $fiBast ? (string)@finfo_file($fiBast, $_FILES['file_bast']['tmp_name']) : '';
                if ($fiBast) { @finfo_close($fiBast); }
                $allowedMimeBast = array(
                    'application/pdf', 'application/x-pdf',
                    'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/zip', 'application/octet-stream',
                    'image/png', 'image/jpeg', 'image/pjpeg'
                );
                if ($mimeBast !== '' && !in_array($mimeBast, $allowedMimeBast, true)) {
                    $this->json(array('ok' => false, 'pesan' => 'Tipe konten berkas BAST tidak valid (' . $mimeBast . '). Gunakan berkas PDF, Word, JPG, atau PNG yang sah.'), 422);
                }
            }
            $dir = 'uploads/bast/';
            if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
            $target = $dir . 'bast_ord_' . $orderId . '_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['file_bast']['tmp_name'], $target)) { $fileBaru = $target; $fileDokumen = $target; }
        }

        // ---- nomor ---- Humas / Superadmin mengisi NOMOR URUT saja; nomor lengkap "B/<urut>/BBSPJIS/HK/<ROMAWI>/<TAHUN>" (bulan dan tahun dari tanggal BAST)
        // didaftarkan ke bast_nomor_urut (deret BAST sendiri, terpisah dari PKS) dan dicek bentrok seperti PKS. Satu angka hanya boleh dipakai sekali dalam setahun.
        // BAST lama dengan nomor bebas (mis. memakai nomor PKS) tetap memakai nomornya sampai Humas mengisi nomor urut. Belum diisi = penanda 'DRAFT-<id order>'.
        $idNomor = ($lama && !empty($lama['id_nomor_urut'])) ? (int) $lama['id_nomor_urut'] : null;
        $idNomorBaru = 0; $nomorLamaRow = null;
        $nomorBast = $lama ? trim((string) $lama['nomor_bast']) : '';
        $urutIn = in_array('nomorUrut', $boleh, true) ? $this->urutBersih((string) (isset($v['nomorUrut']) ? $v['nomorUrut'] : '')) : '';
        if ($urutIn !== '') {
            $tsNomor = strtotime((string) $v['tanggal']) ?: time();
            $blnNomor = (int) date('n', $tsNomor); $thnNomor = (int) date('Y', $tsNomor);
            $barisNomor = null;
            if ($idNomor !== null) {
                try { $rr = $this->db->exec('SELECT * FROM bast_nomor_urut WHERE id = ?', array(1 => $idNomor)); $barisNomor = !empty($rr) ? $rr[0] : null; } catch (\Throwable $e) { $barisNomor = null; }
            }
            if ($barisNomor && (int) $barisNomor['nomor_urut'] === (int) $urutIn && (int) $barisNomor['bulan'] === $blnNomor && (int) $barisNomor['tahun'] === $thnNomor) {
                $nomorBast = (string) $barisNomor['detail_nomor'];   // tidak berubah: tidak perlu mendaftar ulang
            } else {
                try {
                    $hasilNomor = $bastModel->daftarkanNomor((int) $urutIn, (string) $v['tanggal'], $idNomor);
                } catch (\Throwable $e) {
                    $kode = (int) $e->getCode();
                    $this->json(array('ok' => false, 'kosong' => array('nomorUrut'), 'pesan' => $e->getMessage()), $kode === 409 ? 422 : 500);
                }
                $idNomor = (int) $hasilNomor['id'];
                if (!empty($hasilNomor['baru'])) { $idNomorBaru = $idNomor; } else { $nomorLamaRow = $hasilNomor['lama']; }
                $nomorBast = (string) $hasilNomor['detail_nomor'];
            }
        } elseif ($nomorBast === '') {
            $nomorBast = 'DRAFT-' . $orderId;
        }
        $nomorBelum = self::nomorBastKosong($nomorBast);
        $noTeks = $nomorBelum ? '' : ' No. ' . $nomorBast;   // untuk pesan log / notifikasi
        $v['nomorUrut'] = ($idNomor === null) ? '' : ($urutIn !== '' ? $urutIn : (string) ($lama ? $lama['nomor_urut'] : ''));

        $statusBaru = ($final || $draftSaja) ? \OptiBast::ST_SELESAI : ($kirim ? \OptiBast::ST_KIRIM : ($statusLama === \OptiBast::ST_KIRIM ? \OptiBast::ST_KIRIM : \OptiBast::ST_DRAF));
        $uid = (int) ($this->getUserId() ?? 0);
        try {
            $bastId = $bastModel->simpanFormulir(array(
                'order_id' => $orderId, 'po_id' => !empty($order['po_id']) ? (int) $order['po_id'] : null,
                'nomor_bast' => $nomorBast, 'nomor_urut' => $v['nomorUrut'], 'id_nomor_urut' => $idNomor,
                'tanggal_bast' => $v['tanggal'],
                'pihak_pertama_nama' => $v['ttdNama'], 'pihak_pertama_jabatan' => $v['ttdJabatan'],
                'pihak_pertama_perusahaan' => $v['perusahaan'], 'pihak_pertama_alamat' => $v['alamat'],
                'pihak_kedua_nama' => $v['keduaNama'], 'pihak_kedua_jabatan' => $v['keduaJabatan'], 'pihak_kedua_nip' => $v['keduaNip'],
                'judul_pekerjaan' => $v['judul'], 'mengetahui_nama' => $v['mengetahuiNama'], 'mengetahui_jabatan' => $v['mengetahuiJabatan'],
                'pks_nomor' => $v['pksNomor'], 'pks_nomor_p1' => (trim((string) $v['pksNomorP1']) !== '' && trim((string) $v['pksNomorP1']) !== $this->nomorPihakPertama($pks)) ? trim((string) $v['pksNomorP1']) : null, 'pks_tanggal' => $v['pksTanggal'] !== '' ? $v['pksTanggal'] : null,
                'file_dokumen_bast' => $fileDokumen, 'status_bast' => $statusBaru,
            ), $lama ? (int) $lama['id'] : null);
        } catch (\Throwable $e) {
            if ($fileBaru) { @unlink($fileBaru); }
            if ($idNomorBaru) { $bastModel->lepasNomor($idNomorBaru); }
            elseif ($nomorLamaRow) { $bastModel->pulihkanNomor($nomorLamaRow); }
            $this->json(array('ok' => false, 'pesan' => 'Gagal menyimpan BAST. Detail: ' . $e->getMessage()), 500);
        }

        $unama = (string) ($_SESSION['nama_lengkap'] ?? 'Pengguna');
        if ($kirim) {
            try { $bastModel->tandaiDikirim($bastId, $uid); } catch (\Throwable $e) { error_log('[BAST] tandaiDikirim: ' . $e->getMessage()); }
            try { $this->logActivity($orderId, 'bast', 'kirim_bast_humas', 'Kirim BAST ke Humas (BAST langsung selesai, Humas menerima sebagai arsip)'); } catch (\Throwable $e) {}
            $this->kabariHumasBast($order, $unama);
        }

        $pertamaKali = !($lama && $statusLama === \OptiBast::ST_SELESAI);
        if ($final) {
            try {
                if (!$pertamaKali && $mode === 'humas') {
                    $this->logActivity($orderId, 'bast', 'edit_bast_humas', "Humas memperbarui BAST{$noTeks}");
                } else {
                    $this->logActivity($orderId, 'bast', 'terbitkan_bast', ($pertamaKali ? 'Terbitkan' : 'Perbarui') . " BAST{$noTeks} (Selesai)");
                }
            } catch (\Throwable $e) {}
            if (!$pertamaKali && $mode === 'humas') {   // koreksi oleh Humas: Tim Mitra dan Ketua Tim diberi tahu
                $this->kabari($order, 'BAST Diperbarui Humas', "Humas memperbarui BAST{$noTeks} untuk Order #{$order['nomor_order']} {$order['nama_perusahaan']}.", 'bi-pencil-square');
            }
            // Selesai BAST = order selesai (hanya sekali; BAST yang sudah menutup order tidak menutup ulang)
            $sudahTutup = ($lama && ($lama['status_penutupan'] ?? '') === 'selesai_diarsipkan');
            if (!$sudahTutup) {
                try {
                    $bastModel->tutupOrder($bastId, $orderId, 'Order ditutup otomatis saat BAST diselesaikan.', $uid);
                    $this->logActivity($orderId, 'bast', 'tutup_order', 'Selesaikan order (Closing Order) - BAST diselesaikan');
                } catch (\Throwable $e) {
                    $this->json(array('ok' => false, 'pesan' => 'BAST tersimpan, tetapi order gagal ditutup: ' . $e->getMessage()), 500);
                }
            }
            if ($pertamaKali) {
                $this->kabari($order, 'BAST Resmi Diterbitkan', "Dokumen BAST{$noTeks} untuk Order #{$order['nomor_order']} {$order['nama_perusahaan']} telah diterbitkan.", 'bi-file-earmark-check-fill');
                $this->kabari($order, 'Order Selesai & Ditutup (Closing)', "Order #{$order['nomor_order']} {$order['nama_perusahaan']} berhasil ditutup dan diarsipkan secara resmi. Seluruh siklus layanan tuntas.", 'bi-check-all');
                // Konfirmasi juga ke Ketua Pelaksana PO
                $ketupelId = (int) ($order['ketua_pelaksana_id'] ?? 0);
                if ($ketupelId > 0 && $ketupelId !== (int) $this->getUserId()) {
                    try {
                        \NotificationService::send($this->db, array(
                            'order_id' => $orderId, 'target_user_id' => $ketupelId, 'target_role' => 'tim_kerja',
                            'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua', 'judul' => 'BAST Resmi Diterbitkan',
                            'pesan' => "Dokumen BAST{$noTeks} untuk Order #{$order['nomor_order']} {$order['nama_perusahaan']} telah berhasil diterbitkan.",
                            'tipe' => 'success', 'icon' => 'bi-file-earmark-check-fill', 'link_url' => "/order/{$orderId}",
                            'created_by' => (int) $this->getUserId(), 'created_by_name' => $unama,
                            'skip_wa' => true,
                        ));
                    } catch (\Throwable $e) {}
                }
            }
        }

        $statusKeluar = ($final || $draftSaja) ? 'selesai' : ($statusBaru === \OptiBast::ST_KIRIM ? 'dikirim' : 'draft');
        $this->json(array(
            'ok' => true, 'status' => $statusKeluar, 'nomor_bast' => ($final && !$nomorBelum) ? $nomorBast : '',
            'nomor_terbit' => (bool) $final,
            'fileUrl' => $fileDokumen ? ($f3->get('BASE') . '/' . $fileDokumen) : '',
            'redirect' => $f3->get('BASE') . ($mode === 'humas' ? '/humas/bast?tab=selesai' : '/order/' . $orderId),
        ));
    }

    /** Beri tahu Humas (lonceng) bahwa Ketua Tim mengirim BAST. Gagal kirim tidak menggagalkan penyimpanan. */
    protected function kabariHumasBast($order, $pengirim) {
        $orderId = (int) $order['id'];
        try {
            \NotificationService::send($this->db, array(
                'order_id' => $orderId, 'target_role' => 'humas', 'target_layanan' => 'semua',
                'judul' => 'BAST Masuk ke Humas',
                'pesan' => 'Ketua Tim ' . $pengirim . ' mengirim BAST Order #' . (string) ($order['nomor_order'] ?? $orderId) . ' ' . (string) ($order['nama_perusahaan'] ?? '') . '. BAST sudah selesai dan tersimpan di menu BAST.',
                'tipe' => 'primary', 'icon' => 'bi-file-earmark-text', 'link_url' => '/humas/bast',
                'created_by' => (int) ($this->getUserId() ?? 0), 'created_by_name' => $pengirim,
            ));
        } catch (\Throwable $e) {
            error_log('[BAST] notifikasi Humas gagal: ' . $e->getMessage());
        }
    }

    /**
     * Halaman BAST di menu Humas: daftar BAST yang sudah dikirim Ketua Tim (Perlu Tindakan Humas) dan yang sudah selesai.
     * Route: GET /humas/bast
     */
    public function halamanHumas($f3) {
        $this->requireAuth();
        $role = (string) $this->getUserRole();
        if (!$this->isSuperadmin() && $role !== 'humas' && $role !== 'admin_kontrak') {
            $f3->error(403, 'Halaman BAST hanya untuk Humas, Admin PKS, dan Superadmin.');
            exit;
        }
        \OptiBast::pastikanSkema($this->db);
        $base = (string) $f3->get('BASE');
        // Data Daftar Order untuk kolom tabel (nomor, tanggal order, saluran, durasi, estimasi biaya): sumbernya sama dengan halaman PKS
        $rowsPerlu = \OptiBast::daftarHumas($this->db, \OptiBast::ST_KIRIM);
        $rowsSelesai = \OptiBast::daftarHumas($this->db, \OptiBast::ST_SELESAI);
        $rowsDraf = array();   // BAST yang masih disusun Ketua Tim (belum dikirim) tidak ditampilkan di Humas; baru muncul setelah dikirim.
        $infoOrder = array();
        try {
            $ids = array();
            foreach (array_merge($rowsPerlu, $rowsSelesai, $rowsDraf) as $r) { if (!empty($r['order_id'])) { $ids[] = (int) $r['order_id']; } }
            if ($ids) {
                $om = new \OrderLayanan($this->db);
                foreach ($om->allWithRelasi('', '', '', 'all', 'semua', 'all', array_values(array_unique($ids))) as $ro) { $infoOrder[(int) $ro['id']] = $ro; }
            }
        } catch (\Throwable $e) { $infoOrder = array(); }
        $petaMedia = array(
            'whatsapp' => array('WhatsApp', 'bi-chat-dots'), 'telepon' => array('Telepon', 'bi-telephone'), 'email' => array('E-mail', 'bi-envelope-at'),
            'fax' => array('Fax', 'bi-printer'), 'datang_langsung' => array('Datang Langsung', 'bi-building'), 'website' => array('Website', 'bi-laptop'),
        );
        $superadmin = $this->isSuperadmin();
        $petakan = function ($rows) use ($base, $infoOrder, $petaMedia, $superadmin) {
            $h = array();
            foreach ($rows as $r) {
                $oid = (int) $r['order_id'];
                $ro = isset($infoOrder[$oid]) ? $infoOrder[$oid] : null;
                $pm = $petaMedia[$ro ? (string) ($ro['media_permohonan'] ?? '') : ''] ?? array('Surat', 'bi-envelope-paper');
                $acuan = $ro ? (float) (($ro['estimasi_biaya'] ?? 0) ?: ($ro['biaya_po'] ?? 0)) : 0.0;
                $bayar = $ro ? (float) ($ro['total_terbayar'] ?? 0) : 0.0;
                $lunas = $ro ? !empty($ro['bayar_lunas']) : false;
                $berkas = trim((string) ($r['file_dokumen_bast'] ?? ''));
                $adaBerkas = ($berkas !== '' && is_file($berkas));
                $stR = strtolower(trim((string) ($r['status_bast'] ?? '')));
                $h[] = array(
                    'file_ttd' => $adaBerkas ? basename($berkas) : '',                                   // dokumen BAST bertanda tangan (PDF) yang diunggah Humas
                    'file_ttd_url' => $adaBerkas ? $base . '/' . ltrim(str_replace('\\', '/', $berkas), '/') : '',
                    'ttd_at' => ($adaBerkas && ($mt = @filemtime($berkas))) ? date('Y-m-d H:i:s', (int) $mt) : '',   // waktu berkas bertanda tangan diunggah (dari waktu berkas di server)
                    'boleh_unggah' => ($superadmin || in_array($stR, array(\OptiBast::ST_KIRIM, \OptiBast::ST_SELESAI), true)),
                    'layanan_kode' => (string) $r['jenis_layanan_opti'],
                    'tanggal_order' => ($ro && !empty($ro['tanggal_masuk'])) ? date('d/m/Y', strtotime($ro['tanggal_masuk'])) : '',
                    'nomor_permintaan' => $ro ? (string) ($ro['nomor_permintaan'] ?? '') : '',
                    'media_label' => $pm[0], 'media_icon' => $pm[1],
                    'punya_info_order' => $ro ? true : false,
                    'durasi_ditentukan' => $ro ? !empty($ro['durasi_ditentukan']) : false,
                    'durasi_tampil' => $ro ? (string) ($ro['durasi_tampil'] ?? '') : '',
                    'durasi_badge_class' => $ro ? (string) ($ro['durasi_badge_class'] ?? '') : '',
                    'durasi_tooltip' => $ro ? (string) ($ro['durasi_tooltip'] ?? '') : '',
                    'eb_acuan' => number_format($acuan, 0, ',', '.'),
                    'eb_terbayar' => $bayar > 0 ? number_format($bayar, 0, ',', '.') : '',
                    'eb_lunas' => $lunas,
                    'eb_sisa' => (!$lunas && $bayar > 0 && $ro) ? number_format((float) ($ro['sisa_tagihan_order'] ?? 0), 0, ',', '.') : '',
                    // Keterangan yang sama persis dengan kolom Keterangan di Daftar Order (dihitung OrderLayanan::resolveStageStatus)
                    'ket_pelaksana' => $ro ? (string) ($ro['keterangan_pelaksana'] ?? '') : '',
                    'ket_aksi' => $ro ? (string) (($ro['keterangan_sub'] ?? '') !== '' ? $ro['keterangan_sub'] : ($ro['keterangan_aksi'] ?? '')) : '',
                    'ket_detail' => $ro ? (string) ($ro['keterangan_detail'] ?? '') : '',
                    'ket_baca' => $ro ? (string) ($ro['keterangan_baca'] ?? '') : '',
                    'ket_baca_status' => $ro ? (string) ($ro['po_baca_status'] ?? '') : '',
                    'ket_stage_label' => $ro ? (string) ($ro['stage_label'] ?? '') : '',   // pil Status Alur: disalin dari Daftar Order, sama dengan halaman PKS
                    'ket_stage_class' => $ro ? (string) ($ro['stage_class'] ?? '') : '',
                    'selesai_at' => !empty($r['updated_at']) ? (string) $r['updated_at'] : '',
                    'id' => (int) $r['id'], 'order_id' => $oid, 'nomor_order' => (string) $r['nomor_order'],
                    'perusahaan' => (string) $r['pihak_pertama_perusahaan'], 'judul' => (string) $r['judul_pekerjaan'],
                    'layanan' => ucwords(str_replace('_', ' ', (string) $r['jenis_layanan_opti'])),
                    'katim' => (string) $r['pihak_kedua_nama'], 'pengirim' => (string) ($r['pengirim'] ?? ''),
                    'pks_nomor' => (string) $r['pks_nomor'],
                    'dikirim_at' => !empty($r['dikirim_at']) ? (string) $r['dikirim_at'] : '',
                    'dibuka_at' => !empty($r['dibuka_humas_at']) ? (string) $r['dibuka_humas_at'] : '',
                    'nomor_bast' => self::nomorBastKosong((string) $r['nomor_bast']) ? '' : (string) $r['nomor_bast'],   // nomor BAST diisi Humas (beda dari nomor PKS); kosong = belum bernomor
                    'tanggal_bast' => !empty($r['tanggal_bast']) ? substr((string) $r['tanggal_bast'], 0, 10) : '',
                    'url_isi' => $base . '/order/' . $oid . '/bast/buat',
                    // tombol Edit BAST di daftar: Humas bisa mengedit BAST yang sudah dikirim Katim (termasuk yang sudah selesai); BAST draf tidak tampil di Humas
                    'boleh_edit' => ($superadmin || in_array((string) ($r['status_bast'] ?? ''), array(\OptiBast::ST_KIRIM, \OptiBast::ST_SELESAI), true)),
                    'url_unduh' => $base . '/order/' . $oid . '/bast/unduh',
                    'url_order' => $base . '/order/' . $oid,
                );
            }
            return $h;
        };
        $data = array('perlu' => $petakan($rowsPerlu), 'draft' => $petakan($rowsDraf), 'selesai' => $petakan($rowsSelesai));
        $tab = (string) $f3->get('GET.tab');
        $f3->set('bast_humas_json', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('bast_slide_json', '{}');   // slide BAST dipakai untuk banyak order: datanya diambil per order saat tombol Lihat BAST diklik
        $f3->set('bast_humas_tab', json_encode('semua'));   // satu tab saja: Semua (permintaan Kaa)
        $this->render('humas/bast.html', 'BAST', 'bast_humas');
    }

    /** Notifikasi ke Tim Mitra dan Ketua Tim layanan order ini. Gagal kirim tidak menggagalkan penyimpanan. */
    protected function kabari($order, $judul, $pesan, $ikon) {
        $orderId = (int) $order['id'];
        $targets = array(array('ketua_tim_mitra', 'semua'));
        if (!($this->isKetuaTim() && $this->isKetuaTimForOrder($order))) {
            $targets[] = array('ketua_tim', $order['jenis_layanan_opti'] ?? 'semua');
        }
        foreach ($targets as $t) {
            try {
                \NotificationService::send($this->db, array(
                    'order_id' => $orderId, 'target_role' => $t[0], 'target_layanan' => $t[1], 'judul' => $judul, 'pesan' => $pesan,
                    'tipe' => 'success', 'icon' => $ikon, 'link_url' => "/order/{$orderId}",
                    'created_by' => (int) $this->getUserId(), 'created_by_name' => $_SESSION['nama_lengkap'] ?? 'Tim Mitra',
                ));
            } catch (\Throwable $e) {}
        }
    }

    /* ---------- input & data PKS ---------- */

    protected function bacaInput($f3) {
        $h = array();
        foreach (array('nomorBast', 'perusahaan', 'ttdNama', 'ttdJabatan', 'pksNomor', 'pksNomorP1', 'keduaNama', 'keduaJabatan', 'keduaNip', 'mengetahuiNama', 'mengetahuiJabatan') as $id) {
            $h[$id] = $this->bersihTeks($f3->get('POST.' . $id), self::BATAS[$id], false);
        }
        foreach (array('alamat', 'judul') as $id) {
            $h[$id] = $this->bersihTeks($f3->get('POST.' . $id), self::BATAS[$id], true);
        }
        $h['nomorUrut']  = $this->urutBersih((string) $f3->get('POST.nomorUrut'));
        $h['tanggal']    = $this->tanggalValid((string) $f3->get('POST.tanggal'));
        $h['pksTanggal'] = $this->tanggalValid((string) $f3->get('POST.pksTanggal'));
        return $h;
    }

    protected function bersihTeks($v, $maks, $baris) {
        if (is_array($v) || $v === null) { return ''; }
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $v);
        if ($baris) {
            $s = str_replace(array("\r\n", "\r"), "\n", $s);
            $s = implode("\n", array_map('trim', explode("\n", $s)));
            $s = trim($s);
        } else {
            $s = trim(preg_replace('/\s+/u', ' ', $s));
        }
        return mb_substr($s, 0, $maks, 'UTF-8');
    }

    /** Urut dari isian: angka saja, tanpa nol di depan, maksimal 9 digit ('' kalau kosong atau 0). */
    protected function urutBersih($v) {
        return substr(ltrim(preg_replace('/\D+/', '', (string) $v), '0'), 0, 9);
    }

    protected function tanggalValid($s) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $s, $m)) { return ''; }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? (string) $s : '';
    }

    /** PKS selesai milik order ini, atau null (order lama tanpa PKS: isian diketik manual). */
    protected function ambilPks($orderId) {
        try {
            \PoSchema::pastikan($this->db);
            \PksKontrakController::pastikanSkema($this->db);
            $r = $this->db->exec(
                "SELECT k.* FROM pks_kontrak k WHERE k.order_id = ? AND k.status = 'selesai' ORDER BY k.id DESC LIMIT 1",
                array(1 => (int) $orderId)
            );
            return !empty($r) ? $r[0] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Nomor perjanjian versi klien (Pihak Pertama) dari PKS; kosong / strip dianggap tidak diisi. */
    protected function nomorPihakPertama($pks) {
        $n = trim((string) (is_array($pks) && isset($pks['nomor_pihak_pertama']) ? $pks['nomor_pihak_pertama'] : ''));
        return ($n === '-' ) ? '' : $n;
    }

    protected function namaPerusahaan($pks, $order) {
        $n = trim((string) $pks['perusahaan']);
        return $n !== '' ? $n : trim((string) ($order['nama_perusahaan'] ?? ''));
    }

    /** Teks berformat PKS (b/i/u) -> teks polos, satu poin per baris. */
    protected function teksPolos($v) {
        try {
            $baris = array();
            foreach (\PksDocx::barisDariTeks((string) $v) as $b) {
                $t = \PksDocx::teksBaris($b);
                if (trim($t) !== '') { $baris[] = $t; }
            }
            return implode("\n", $baris);
        } catch (\Throwable $e) {
            return trim(strip_tags((string) $v));
        }
    }

    /** Pejabat dari master penandatangan (database sekretariat), hanya yang showhide = 'show'. NIP ikut kalau kolomnya ada. */
    protected function daftarPejabat() {
        try {
            $sumber = $this->dbSekretariat ?: $this->db;
            $rows = $sumber->exec("SELECT * FROM mst_penandatangan_lhu WHERE showhide = 'show' ORDER BY id_penandatangan DESC");
        } catch (\Throwable $e) {
            return array();
        }
        // Kepala (ttd_hal1 = pimpinan) jadi isian bawaan pejabat yang mengetahui; di bawahnya Wakil. Hanya baris showhide = 'show'.
        $kPim = null; $kCad = null; $wakil = array();
        foreach ($rows as $r) {
            $n0 = trim(preg_replace('/\s+/', ' ', strip_tags((string) $r['nama'])));
            $j0 = preg_replace('~<br\s*/?>~i', ' ', str_ireplace('&nbsp;', ' ', (string) $r['jabatan']));
            $j0 = trim(preg_replace('/\s+/', ' ', strip_tags($j0)), " \t\n\r\0\x0B,");
            if ($n0 === '' || $j0 === '') { continue; }
            $ttd = strtolower(trim((string) (isset($r['ttd_hal1']) ? $r['ttd_hal1'] : '')));
            if (preg_match('/^(?:p\.?l\.?[ht]\.?\s*)?kepala(?:\s+balai.*)?$/i', $j0)) {
                $c = array('id' => (int) $r['id_penandatangan'], 'nama' => $n0, 'jabatan' => $j0);
                if ($ttd === 'pimpinan') { if ($kPim === null) { $kPim = $c; } }
                elseif ($kCad === null) { $kCad = $c; }
            } elseif (preg_match('/^wakil\b/i', $j0)) {
                $wakil[] = (int) $r['id_penandatangan'];
            }
        }
        $kep = $kPim !== null ? $kPim : $kCad;
        $this->kepalaBawaan = $kep !== null ? array('nama' => $kep['nama'], 'jabatan' => $kep['jabatan']) : array('nama' => '', 'jabatan' => '');
        $this->urutanUtama = array_merge($kep !== null ? array($kep['id']) : array(), $wakil);

        $hasil = array(); $lihat = array();
        foreach ($rows as $r) {
            $nama = trim(preg_replace('/\s+/', ' ', strip_tags((string) $r['nama'])));
            $jab = preg_replace('~<br\s*/?>~i', ' ', str_ireplace('&nbsp;', ' ', (string) $r['jabatan']));
            $jab = trim(preg_replace('/\s+/', ' ', strip_tags($jab)), " \t\n\r\0\x0B,");
            $jab = trim(preg_replace('/^a\.?\s?n\.?\s+/i', '', $jab));
            if ($nama === '' || $jab === '') { continue; }
            $kunci = strtolower($nama . '|' . $jab);
            if (isset($lihat[$kunci])) { continue; }
            $lihat[$kunci] = true;
            $nip = '';
            foreach (array('nip', 'NIP', 'nip_penandatangan') as $kn) {
                if (isset($r[$kn]) && trim((string) $r[$kn]) !== '') { $nip = trim(preg_replace('/\s+/', ' ', strip_tags((string) $r[$kn]))); break; }
            }
            $hasil[] = array('id' => (int) $r['id_penandatangan'], 'nama' => $nama, 'jabatan' => $jab, 'nip' => $nip);
        }
        $pos = array_flip($this->urutanUtama);   // Kepala lalu Wakil di paling atas, sisanya tetap urutan semula
        $atas = array(); $sisa = array();
        foreach ($hasil as $h) { if (isset($pos[$h['id']])) { $atas[$pos[$h['id']]] = $h; } else { $sisa[] = $h; } }
        ksort($atas);
        return array_merge(array_values($atas), $sisa);
    }

    /** NIP hanya berisi angka dan titik (spasi, huruf, dan tanda baca lain dibuang). */
    protected function angkaSaja($n) { return preg_replace('/[^0-9.]/', '', (string) $n); }

    /** NIP dari master penandatangan (mst_penandatangan_lhu) menurut nama. Cocok persis lebih dulu, lalu mirip (nama minimal dua kata). Kosong kalau tidak ada. */
    protected function nipDariMaster($nama) {
        $norm = function ($n) { $p = explode(',', strip_tags((string) $n)); $n = strtolower($p[0]); $n = preg_replace('/[^a-z\s]/', ' ', $n); return trim(preg_replace('/\s+/', ' ', $n)); };
        $a = $norm($nama);
        if ($a === '') { return ''; }
        try {
            $sumber = $this->dbSekretariat ?: $this->db;
            $rows = $sumber->exec("SELECT nama, nip, showhide FROM mst_penandatangan_lhu WHERE nip IS NOT NULL AND TRIM(nip) <> '' ORDER BY FIELD(showhide, 'show', 'hide'), id_penandatangan DESC");
        } catch (\Throwable $e) {
            return '';
        }
        $mirip = '';
        foreach ($rows as $r) {
            $b = $norm($r['nama']);
            $nip = trim(preg_replace('/\s+/', ' ', strip_tags((string) $r['nip'])));
            if ($b === '' || $nip === '') { continue; }
            if ($a === $b) { return $nip; }
            if ($mirip === '' && str_word_count($a) >= 2 && str_word_count($b) >= 2 && (strpos($a, $b) !== false || strpos($b, $a) !== false)) { $mirip = $nip; }
        }
        return $mirip;
    }

    protected $kepalaBawaan = array('nama' => '', 'jabatan' => '');
    protected $urutanUtama = array();

    protected function pilihKepala(array $pejabat) {
        if (trim((string) $this->kepalaBawaan['nama']) !== '') { return $this->kepalaBawaan; }   // Kepala dari master (showhide = show, ttd_hal1 = pimpinan)
        foreach ($pejabat as $p) {
            if (preg_match('/^(?:p\.?l\.?[ht]\.?\s*)?kepala(?:\s+balai.*)?$/i', $p['jabatan'])) {
                return array('nama' => $p['nama'], 'jabatan' => $p['jabatan']);
            }
        }
        return array('nama' => '', 'jabatan' => '');
    }

    protected function izinkanJson($izin) {
        $this->requireAuth();
        if (!$this->hasPermission($izin)) {
            $this->json(array('ok' => false, 'pesan' => 'Anda tidak punya akses untuk tindakan ini.'), 403);
        }
    }

    protected function json($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    protected static function terbilang($n) {
        $n = (int) floor($n);
        return $n === 0 ? 'nol' : self::tb($n);
    }

    protected static function tb($x) {
        static $satuan = array('', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas');
        if ($x < 12)   { return $satuan[$x]; }
        if ($x < 20)   { return self::tb($x - 10) . ' belas'; }
        if ($x < 100)  { return self::tb((int) floor($x / 10)) . ' puluh' . ($x % 10 ? ' ' . self::tb($x % 10) : ''); }
        if ($x < 200)  { return 'seratus' . ($x - 100 ? ' ' . self::tb($x - 100) : ''); }
        if ($x < 1000) { return self::tb((int) floor($x / 100)) . ' ratus' . ($x % 100 ? ' ' . self::tb($x % 100) : ''); }
        if ($x < 2000) { return 'seribu' . ($x - 1000 ? ' ' . self::tb($x - 1000) : ''); }
        return self::tb((int) floor($x / 1000)) . ' ribu' . ($x % 1000 ? ' ' . self::tb($x % 1000) : '');
    }

    /**
     * Memproses Penutupan & Pengarsipan Order (Closing Order)
     * Route: POST /order/@id/bast/tutup
     */
    public function tutupOrder($f3, $params) {
        $this->requirePermission('order:edit', '/order');

        $orderId = (int)($params['id'] ?? 0);
        $post    = $f3->get('POST');
        $catatan = trim($post['catatan_penutupan'] ?? 'Seluruh rangkaian pekerjaan jasa layanan telah selesai, BAST ditandatangani dan diarsipkan.');
        $userId  = (int)($this->getUserId() ?? 1);

        if (!$this->isTimMitra() && !$this->isAdminOrder() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses ditolak: penutupan order hanya dapat dilakukan oleh Tim Mitra Industri.');
            $f3->reroute('/order/' . $orderId);
            return;
        }

        try {
            $bastModel = new OptiBast($this->db);
            $bast = $bastModel->getByOrderId($orderId);
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail($orderId);
            $statusOrder = strtolower(trim((string)($order['status'] ?? '')));
            $statusBast  = strtolower(trim((string)($bast['status_bast'] ?? '')));
            if ($statusOrder === 'selesai' && !$this->canEditSubmittedData(true, $orderId)) {
                throw new \Exception('Order sudah berstatus selesai dan dikunci. Hubungi Superadmin untuk membuka izin edit.');
            }

            if (!$this->poTtdSudahDiunggah($orderId) && !$this->canEditSubmittedData(true, $orderId)) {
                throw new \Exception('Order belum bisa ditutup: upload dulu PO yang sudah ditandatangani, lalu tunggu Humas membuat kontrak (Tahap 8).');
            }
            if ($bast && $statusBast !== 'selesai' && !$this->isSuperadmin()) {
                throw new \Exception('Order belum bisa ditutup: BAST belum diselesaikan Humas.');
            }

            if (!$bast) {
                // Buat BAST otomatis jika belum ada sebelum closing
                $bastId = $bastModel->simpanBaru(array(
                    'order_id'              => $orderId,
                    'po_id'                 => !empty($order['po_id']) ? (int)$order['po_id'] : null,
                    'nomor_bast'            => $bastModel->generateNomorBast(),
                    'tanggal_bast'         => date('Y-m-d'),
                    'pihak_pertama_nama'    => 'Kepala BBSPJIS',
                    'pihak_pertama_jabatan' => 'Kepala Balai Besar',
                    'pihak_kedua_nama'      => $order['pic'] ?: 'Pimpinan Mitra',
                    'pihak_kedua_jabatan'   => 'Pimpinan Perusahaan',
                    'judul_pekerjaan'       => $order['judul_kegiatan'],
                    'ringkasan_serah_terima'=> 'Serah terima hasil pekerjaan jasa layanan balai.',
                    'status_bast'           => 'selesai'
                ));
            } else {
                $bastId = (int)$bast['id'];
            }

            $bastModel->tutupOrder($bastId, $orderId, $catatan, $userId);

            $this->logActivity($orderId, 'bast', 'tutup_order', "Selesaikan order (Closing Order)" . (!empty($catatan) ? " - {$catatan}" : ""));

            // Kirim notifikasi Closing ke Tim Mitra & Ka Tim OPTI
            try {
                $nomorOrderStr = $order['nomor_order'] ?? $orderId;
                $perusahaanStr = $order['nama_perusahaan'] ?? 'Klien';
                \NotificationService::send($this->db, [
                    'order_id'        => $orderId,
                    'target_role'     => 'ketua_tim_mitra',
                    'target_layanan'  => 'semua',
                    'judul'           => 'Order Selesai & Ditutup (Closing)',
                    'pesan'           => "Order #{$nomorOrderStr} {$perusahaanStr} berhasil ditutup dan diarsipkan secara resmi. Seluruh siklus layanan tuntas.",
                    'tipe'            => 'success',
                    'icon'            => 'bi-check-all',
                    'link_url'        => "/order/{$orderId}",
                    'created_by'      => $userId,
                    'created_by_name' => $_SESSION['nama_lengkap'] ?? 'Tim Mitra'
                ]);

                \NotificationService::send($this->db, [
                    'order_id'        => $orderId,
                    'target_role'     => 'ketua_tim',
                    'target_layanan'  => $order['jenis_layanan_opti'] ?? 'semua',
                    'judul'           => 'Order Selesai & Ditutup (Closing)',
                    'pesan'           => "Order #{$nomorOrderStr} {$perusahaanStr} telah ditutup dan diarsipkan secara resmi.",
                    'tipe'            => 'success',
                    'icon'            => 'bi-check-all',
                    'link_url'        => "/order/{$orderId}",
                    'created_by'      => $userId,
                    'created_by_name' => $_SESSION['nama_lengkap'] ?? 'Tim Mitra'
                ]);

                // Kirim notifikasi penutupan order juga ke Ketua Pelaksana PO
                $ketupelId = (int)($order['ketua_pelaksana_id'] ?? 0);
                if ($ketupelId > 0 && $ketupelId !== (int)$userId) {
                    \NotificationService::send($this->db, [
                        'order_id'        => $orderId,
                        'target_user_id'  => $ketupelId,
                        'target_role'     => 'tim_kerja',
                        'target_layanan'  => $order['jenis_layanan_opti'] ?? 'semua',
                        'judul'           => 'Order Selesai & Ditutup (Closing)',
                        'pesan'           => "Order #{$nomorOrderStr} {$perusahaanStr} telah selesai secara keseluruhan, ditutup dan diarsipkan secara resmi. Terima kasih atas kinerjanya!",
                        'tipe'            => 'success',
                        'icon'            => 'bi-check-all',
                        'link_url'        => "/order/{$orderId}",
                        'created_by'      => $userId,
                        'created_by_name' => $_SESSION['nama_lengkap'] ?? 'Tim Mitra',
                        'skip_wa'         => true,
                    ]);
                }
            } catch (\Exception $eNotif) {}

            $this->setFlashSuccess("Order Layanan #{$orderId} berhasil DITUTUP & DIARSIPKAN (Selesai). Seluruh siklus layanan tuntas!");
            $f3->reroute("/order/{$orderId}");
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menutup order: ' . $e->getMessage());
            $f3->reroute("/order/{$orderId}");
        }
    }

    /**
     * Syarat BAST: Humas sudah menandai kontraknya (PKS) dibuat (kontrak_dibuat_at) DAN Laporan Akhir selesai. PO bertanda tangan opsional, jadi tidak lagi jadi syarat. Order yang memakai PO versi lama (tanpa baris po_kegiatan) tidak dikunci.
     */
    protected function poTtdSudahDiunggah($orderId) {
        try {
            \PoSchema::pastikan($this->db);
            $r = $this->db->exec(
                'SELECT id, po_ttd_file, kontrak_dibuat_at FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' ORDER BY id DESC LIMIT 1',
                array(1 => (int) $orderId)
            );
        } catch (\Throwable $e) {
            return false;
        }
        if (empty($r)) {
            try {
                $ord = $this->db->exec('SELECT po_id FROM order_layanan WHERE id = ? LIMIT 1', array(1 => (int) $orderId));
                return !empty($ord[0]['po_id']);
            } catch (\Throwable $e) {
                return false;
            }
        }
        $pksAdaBast = !empty($r[0]['kontrak_dibuat_at']);
        if (!$pksAdaBast) {
            try {
                $cekPksBast = $this->db->exec("SELECT id FROM pks_kontrak WHERE order_id = ? AND status = 'selesai' LIMIT 1", array(1 => (int) $orderId));
                if (!empty($cekPksBast)) {
                    $pksAdaBast = true;
                }
            } catch (\Throwable $ePksBast) {}
        }
        return $pksAdaBast && $this->laporanAkhirSelesai($orderId);
    }

    /**
     * LAPORAN AKHIR (ditambahkan Kaa): syarat BAST berikutnya, tahap Laporan Akhir (di antara PKS dan BAST) sudah diselesaikan
     * (file laporan boleh kosong). Order lama (sudah berstatus selesai / pelaksanaan selesai) tidak dikunci.
     */
    protected function laporanAkhirSelesai($orderId) {
        try {
            \OrderLayanan::ensureColumns($this->db);
            $r = $this->db->exec('SELECT status, status_pelaksanaan, laporan_akhir_selesai_at FROM order_layanan WHERE id = ? LIMIT 1', array(1 => (int) $orderId));
        } catch (\Throwable $e) {
            return false;
        }
        if (empty($r)) { return false; }
        return !empty($r[0]['laporan_akhir_selesai_at']) || ($r[0]['status'] ?? '') === 'selesai' || ($r[0]['status_pelaksanaan'] ?? '') === 'laporan_selesai';
    }
}
