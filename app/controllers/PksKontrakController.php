<?php
/**
 * PksKontrakController
 *
 * Kontrak (PKS) disusun Humas begitu Surat Penawaran sebuah order berstatus DEAL (sebelum PO terbit). Satu order = satu PKS (pks_kontrak.order_id).
 *   /pks                      index: daftar order deal (semua divisi) (tab Perlu Tindakan / Sedang Berjalan / PKS Selesai / Semua) + Unduh Word (tab Selesai)
 *   /pks/o/@id/form          form + pratinjau live (@id = id ORDER). Rute lama /pks/@id/... (@id = id PO) tetap jalan: id PO diubah ke id order-nya.
 *   POST /pks/@id/simpan  simpan draft            (multipart: field form + logo + hapus_logo)
 *   POST /pks/@id/selesai validasi lengkap lalu tandai selesai
 *   /pks/@id/unduh           unduh .docx dari template (hanya kontrak selesai)
 *   /pks/@id/pdf             unduh PDF (Word -> PDF lewat LibreOffice bila terpasang; kalau tidak, 501 dan halaman memakai dialog cetak)
 *   /pks/@id/logo            logo klien (butuh login)
 *
 * Nomor PKS "B/<urut>/BBSPJIS/HK/<romawi>/<tahun>": angka URUT diisi MANUAL oleh pengguna; bulan (romawi) dan tahun otomatis dari
 * Tanggal perjanjian (yang juga otomatis: hari kontrak diselesaikan). Nomor didaftarkan di tabel pks_nomor_urut saat kontrak
 * diselesaikan (daftarkanNomor()). Aturan unik: urut mulai lagi dari 1 tiap tahun (seperti Nomor PO), jadi satu angka urut hanya boleh
 * dipakai SEKALI per tahun, bulan berapa pun; urut yang sama baru boleh kalau tahunnya beda (UNIQUE KEY uniq_pks_tahun_urut jadi
 * pengaman terakhir). Cek langsung saat mengetik: GET /pks/@id/cek-nomor.
 *
 * Akses: Superadmin, Humas, dan Admin PKS (lihat ROLE_BOLEH).
 * Kompatibel PHP 7.2. Butuh: migration_pks_kontrak.sql, PksDocx.php, storage/templates/pks_selulosa_template.docx
 */
class PksKontrakController extends Controller {

    const ROLE_BOLEH = ['superadmin', 'humas', 'admin_kontrak'];
    /** Template Word per divisi (di storage/templates/). Lingkungan sementara memakai template yang sama; ganti nama file kalau sudah ada. */
    const TEMPLATE = [
        'selulosa'   => 'pks_selulosa_template.docx',
        'lingkungan' => 'pks_selulosa_template.docx',
    ];
    const TEMPLATE_DEFAULT = 'pks_selulosa_template.docx';
    /** Template untuk PKS yang BBSPJIS-nya berposisi PIHAK PERTAMA (hasil tukar peran dari template di atas). Berkasnya wajib ada (dibuat dari template biasa). */
    const TEMPLATE_PERTAMA = [
        'selulosa'   => 'pks_selulosa_template_pertama.docx',
        'lingkungan' => 'pks_selulosa_template_pertama.docx',
    ];
    const TEMPLATE_PERTAMA_DEFAULT = 'pks_selulosa_template_pertama.docx';
    const LOGO_MAKS  = 2097152;           // 2 MB

    /** Data BBSPJIS (Pihak Kedua): nilai awal; disimpan per kontrak dan boleh diubah di form. */
    const TETAP = [
        // kepalaNama + kepalaJabatan TIDAK di sini: diambil dari master penandatangan (daftarPejabat()), dipilih di form.
        'kepalaAlamat'  => 'Jl. Raya Dayeuhkolot No.132, Dayeuhkolot, Kec. Dayeuhkolot, Kabupaten Bandung, Jawa Barat 40258',
        'kedUpNama'     => 'Yani Kurniawati, S.S',
        'kedUpJabatan'  => 'Tim Administrasi Kerja Sama dan Humas',
        'kedTelepon'    => '+6222 520 2980 Ext. 116',
        'kedWa'         => '081232370878',
        'kedEmail'      => 'bbs@kemenperin.go.id',
    ];

    /**
     * Definisi isian: id (sama dengan form) => kolom DB, tipe, batas panjang, wajib, label.
     * tipe: teks | area | tgl | uang | bool
     */
    const FIELDS = [
        // Nomor urut diisi MANUAL (angka saja); bulan dan tahun nomor ikut Tanggal perjanjian. Wajib saat Selesai.
        'nomorUrut'         => ['nomor_urut',          'teks', 9,    true,  'Nomor urut PKS'],
        'nomorPihakPertama' => ['nomor_pihak_pertama', 'teks', 120,  false, 'Nomor perjanjian versi klien'],
        'tanggal'           => ['tanggal_perjanjian',  'tgl',  0,    true,  'Tanggal perjanjian'],
        'perusahaan'        => ['perusahaan',          'teks', 255,  true,  'Nama perusahaan'],
        'alamatPerusahaan'  => ['alamat_perusahaan',   'rich', 1000, true,  'Alamat perusahaan'],
        'ttdNama'           => ['ttd_nama',            'teks', 150,  false, 'Nama penandatangan'],       // opsional: boleh dikosongkan, klien menulisnya sendiri saat tanda tangan
        'ttdJabatan'        => ['ttd_jabatan',         'teks', 150,  false, 'Jabatan penandatangan'],   // opsional (lihat ttdNama)
        'judul'             => ['judul',               'rich', 1000, true,  'Judul pekerjaan'],
        'ruangLingkup'      => ['ruang_lingkup',       'rich', 6000, true,  'Ruang lingkup'],
        'mulai'             => ['tgl_mulai',           'tgl',  0,    true,  'Tanggal mulai'],
        'selesai'           => ['tgl_selesai',         'tgl',  0,    true,  'Tanggal selesai'],
        'jangka'            => ['jangka_hari',         'angka', 4,   false, 'Jangka waktu (hari)'],   // opsional: diisi Humas; kosong = Pasal 3 memakai selisih tanggal mulai dan selesai. Kolomnya dibuat lewat SQL (lihat adaKolomJangka)
        'biaya'             => ['biaya',               'uang', 0,    true,  'Nilai kontrak'],
        'sampel'            => ['sampel',              'bool', 0,    false, 'Klien menyiapkan sampel'],
        'upNama'            => ['up_nama',             'teks', 150,  true,  'UP (nama kontak)'],
        'upJabatan'         => ['up_jabatan',          'teks', 150,  false, 'Jabatan kontak'],
        'alamatNotif'       => ['alamat_notif',        'rich', 1000, true,  'Alamat pemberitahuan'],
        'telepon'           => ['telepon',             'angka', 20,  false, 'Telepon'],       // angka saja, opsional
        'whatsapp'          => ['whatsapp',            'angka', 20,  false, 'Whats App'],     // angka saja, opsional
        'email'             => ['email',               'teks', 150,  false, 'Email'],
        'kepalaNama'        => ['kepala_nama',         'teks', 150,  true,  'Nama Kepala BBSPJIS'],
        'kepalaJabatan'     => ['kepala_jabatan',      'teks', 150,  true,  'Jabatan Kepala BBSPJIS'],
        'kepalaAlamat'      => ['kepala_alamat',       'rich', 1000, true,  'Alamat BBSPJIS'],
        'kedUpNama'         => ['ked_up_nama',         'teks', 150,  true,  'UP Pihak Kedua'],
        'kedUpJabatan'      => ['ked_up_jabatan',      'teks', 150,  false, 'Jabatan UP Pihak Kedua'],
        'kedTelepon'        => ['ked_telepon',         'teks', 60,   true,  'Telepon Pihak Kedua'],
        'kedWa'             => ['ked_wa',              'teks', 60,   false, 'Whats App Pihak Kedua'],
        'kedEmail'          => ['ked_email',           'teks', 150,  true,  'Email Pihak Kedua'],
        // Posisi BBSPJIS di perjanjian: 'kedua' (bawaan, klien = Pihak Pertama) atau 'pertama' (BBSPJIS = Pihak Pertama, klien = Pihak Kedua)
        'posisi'            => ['posisi',              'teks', 10,   false, 'Posisi BBSPJIS'],
    ];

    const HARI   = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    const BULAN  = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    const ROMAWI = ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    /* ============================================================
     * HALAMAN
     * ============================================================ */

    /** GET /pks */
    public function index($f3) {
        $this->izinkanIndex();
        $lihat = $this->modeLihat();

        $errorMessage = null;
        $rows = [];
        $kontrak = [];
        try {
            $rows = $this->db->exec($this->sqlOrderPks() . " ORDER BY tgl_disposisi DESC");
            try { \PksMitraController::pastikanKolom($this->db); } catch (\Throwable $e) {}   // kolom PKS bertanda tangan (menu PKS Mitra)
            foreach ($this->db->exec("SELECT * FROM pks_kontrak ORDER BY id ASC") as $k) {
                $oid = (int) $k['order_id'];
                if (isset($kontrak[$oid]) && (string) $kontrak[$oid]['status'] === 'selesai' && (string) $k['status'] !== 'selesai') { continue; }   // order dengan >1 PKS (PKS lama per PO): yang selesai diutamakan
                $kontrak[$oid] = $k;
            }
        } catch (\Exception $e) {
            $errorMessage = 'Gagal memuat daftar PKS: ' . $e->getMessage() . ' (sudah menjalankan migration_pks_kontrak.sql?)';
        }

        if ($lihat) {
            // Ketua Tim dan Tim Mitra: hanya PKS yang sudah dibuat Humas. Ketua Tim juga dibatasi ke divisinya sendiri.
            $divisi = $this->isKetuaTim() ? strtolower(trim((string) $this->getDivisiKetuaTim())) : '';
            $rows = array_values(array_filter($rows, function ($r) use ($kontrak, $divisi) {
                $kk = isset($kontrak[(int) $r['order_id']]) ? $kontrak[(int) $r['order_id']] : null;
                if (!$kk || (string) $kk['status'] !== 'selesai') { return false; }
                return $divisi === '' || strtolower((string) $r['jenis_layanan_opti']) === $divisi;
            }));
        }

        $daftar = [];
        foreach ($rows as $r) {
            $id = (int) $r['order_id'];
            $k = isset($kontrak[$id]) ? $kontrak[$id] : null;
            $status = $k ? $k['status'] : 'baru';

            $terisi = 0;
            $total = 0;
            if ($k) {
                $vals = $this->dariBaris($k);
                foreach (self::FIELDS as $fid => $def) {
                    if ($def[3]) {
                        $total++;
                        if (!$this->kosong($vals[$fid], $def[1])) { $terisi++; }
                    }
                }
            }

            $ekstra = ['selesai_at' => '', 'selesai_waktu' => '', 'file_word' => '', 'logo_url' => '', 'logo_kb' => 0, 'pks_ttd_lacak' => false, 'pks_ttd_at' => '', 'url_pks_ttd' => '', 'pks_ttd_nama' => ''];
            if ($k && $k['status'] === 'selesai') {
                // PKS bertanda tangan klien (di-upload Tim Mitra). Kolomnya dibuat otomatis oleh PksMitraController::pastikanKolom.
                if (array_key_exists('pks_ttd_file', $k)) {
                    $ekstra['pks_ttd_lacak'] = true;
                    if ((string) $k['pks_ttd_file'] !== '') {
                        $ekstra['pks_ttd_at'] = (string) $k['pks_ttd_at'];
                        $ekstra['pks_ttd_nama'] = array_key_exists('pks_ttd_nama_file', $k) ? (string) $k['pks_ttd_nama_file'] : '';
                        $ekstra['url_pks_ttd'] = $f3->get('BASE') . '/pks-mitra/o/' . $id . '/ttd';
                    }
                }
                $ekstra['selesai_at'] = substr((string) $k['selesai_at'], 0, 10);
                $ekstra['selesai_waktu'] = (string) $k['selesai_at'];   // tanggal + jam penuh (untuk alur waktu pengerjaan)
                $ekstra['file_word'] = $this->namaBerkas($k, $vals, 'docx');
                if (!empty($k['logo_file'])) {
                    $pl = $this->dirLogo() . '/' . basename((string) $k['logo_file']);
                    if (is_file($pl)) {
                        $ekstra['logo_url'] = $f3->get('BASE') . '/pks/o/' . $id . '/logo?v=' . (int) strtotime((string) $k['updated_at']);
                        $ekstra['logo_kb'] = max(1, (int) round(filesize($pl) / 1024));
                    }
                }
            }

            $daftar[] = [
                'id'        => $id,
                'nomor'     => (string) $r['nomor_order_tampil'],   // nomor order (PO belum ada saat PKS dibuat)
                'po_id'     => (int) ($r['po_id'] ?? 0),
                'nomor_po'  => (string) ($r['nomor_po'] ?? ''),
                'divisi'    => ucwords(str_replace('_', ' ', (string) $r['jenis_layanan_opti'])),
                'layanan'   => (string) $r['jenis_layanan_opti'],
                'mitra'     => $this->formatMitra($r['nmcustomer'], $r['pt_cv']),
                'judul'     => $this->pilihJudul($r),
                'biaya'     => $this->pilihBiaya($r),
                'disposisi' => substr((string) $r['tgl_disposisi'], 0, 10),
                'status'    => $status,
                'nomor_pks' => $k ? (string) $k['nomor_pks'] : '',
                'terisi'    => $terisi,
                'total'     => $total,
                'baca_lacak' => $this->kolomBaca(),
                'baca_at'   => $this->bacaValid($r),
                'order_id'  => (int) ($r['order_id'] ?? 0),
                'url_detail' => !empty($r['order_id']) ? ($f3->get('BASE') . '/order/' . (int) $r['order_id']) : '',
                'url_po'    => !empty($r['po_ttd_file']) ? ($f3->get('BASE') . '/pks/o/' . $id . '/po-ttd') : '',
                'riwayat_po' => self::riwayatPo($r),
                'url_dok'   => !empty($r['po_id']) ? ($f3->get('BASE') . '/po-kegiatan/' . (int) $r['po_id'] . '/cetak') : '',
                'url_dok_unduh' => !empty($r['po_id']) ? ($f3->get('BASE') . '/po-kegiatan/' . (int) $r['po_id'] . '/unduh') : '',
                'info_ttd'  => self::infoTtd($r),
                'masuk_at'  => (string) ($r['tgl_disposisi'] ?? ''),   // saat penawaran DEAL (PKS masuk Humas)
            ] + $ekstra;
        }
        $daftar = $this->perkayaInfoOrder($daftar);   // kolom No. & Tgl Order, saluran, durasi, estimasi biaya: sama dengan Daftar PO / Daftar Order

        $tab = (string) $f3->get('GET.tab');
        $pesan = (string) $f3->get('GET.pesan');
        $f3->set('daftar_kontrak_json', json_encode($daftar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $tabBoleh = $lihat ? ['berjalan', 'selesai', 'semua'] : ['tindakan', 'baru', 'draft', 'berjalan', 'selesai', 'semua'];
        $f3->set('tab_awal_json', json_encode(in_array($tab, $tabBoleh, true) ? $tab : ($lihat ? 'berjalan' : 'tindakan')));
        $f3->set('mode_lihat_json', $lihat ? 'true' : 'false');
        $f3->set('pesan_awal_json', json_encode($pesan === 'selesai' ? 'PKS ditandai selesai. Klik Lihat untuk membuka, mengunduh, atau mencetaknya.' : '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('error_message', $errorMessage);

        $this->render('kontrak/index.html', 'Perjanjian Kerja Sama (PKS)', 'kontrak');
    }

    /**
     * POST /pks/@id/ttd : Humas / Admin PKS / Superadmin mengunggah PKS yang sudah ditandatangani (PDF) dari daftar PKS.
     * Disimpan di tempat dan kolom yang sama dengan upload Tim Mitra (storage/pks_ttd, kolom pks_ttd_*), jadi keduanya saling menggantikan
     * dan dibuka lewat GET /pks-mitra/@id/ttd. Nama tampil: pks_PT_Nama_Perusahaan.pdf. Hanya PDF, maksimal sama dengan upload Tim Mitra.
     */
    public function unggahTtd($f3, $params) {
        $this->izinkan(true);
        $poId = $this->idOrder($params);
        try { \PksMitraController::pastikanKolom($this->db); } catch (\Throwable $e) {}
        $k = $this->ambilKontrak($poId);
        if (!$k || (string) $k['status'] !== 'selesai') {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PKS belum selesai dibuat, jadi belum bisa diunggah dokumen ditandatangani.'], 409);
        }
        $po = $this->ambilOrder($poId);
        $orderId = $po ? (int) ($po['order_id'] ?? 0) : 0;
        if ($orderId > 0) {
            $ordRow = $this->db->exec('SELECT status FROM order_layanan WHERE id = ? LIMIT 1', [1 => $orderId]);
            if (!empty($ordRow[0]) && strtolower(trim((string) ($ordRow[0]['status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, $orderId)) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan terkunci. File PKS bertanda tangan tidak dapat diubah tanpa izin Superadmin.'], 423);
            }
        }

        $maks = \PksMitraController::TTD_MAKS_BYTE;
        $file = isset($_FILES['file_pks']) && is_array($_FILES['file_pks']) ? $_FILES['file_pks'] : null;
        if (!$file) {
            $lebih = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            $this->keluarkanJson(['ok' => false, 'pesan' => ($lebih > 0 ? 'Ukuran file terlalu besar untuk dikirim. Pilih file yang lebih kecil.' : 'Pilih file PKS yang sudah ditandatangani terlebih dahulu.')], $lebih > 0 ? 413 : 422);
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > $maks) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Ukuran file maksimal ' . (int) ($maks / 1048576) . ' MB. Pilih file yang lebih kecil.'], 422);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] <= 0 || !is_uploaded_file($file['tmp_name'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Terjadi kesalahan saat mengunggah file. Coba lagi.'], 422);
        }
        $kepala = (string) @file_get_contents($file['tmp_name'], false, null, 0, 5);
        if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'pdf' || strpos($kepala, '%PDF') !== 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Berkas harus berformat PDF.'], 422);
        }

        $dir = dirname(__DIR__, 2) . '/storage/pks_ttd/';
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        $disimpan = bin2hex(random_bytes(12)) . '.pdf';
        if (!move_uploaded_file($file['tmp_name'], $dir . $disimpan)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan file ke server.'], 500);
        }

        $perusahaan = trim((string) ($k['perusahaan'] ?? ''));
        if ($perusahaan === '' && $po) { $perusahaan = (string) $this->formatMitra($po['nmcustomer'], $po['pt_cv']); }
        $nama = self::namaBerkasTtd($perusahaan);
        $lama = (string) ($k['pks_ttd_file'] ?? '');
        $unama = !empty($_SESSION['nama_lengkap']) ? (string) $_SESSION['nama_lengkap'] : (!empty($_SESSION['nama_user']) ? (string) $_SESSION['nama_user'] : 'Humas');
        $this->db->exec(
            'UPDATE pks_kontrak SET pks_ttd_file = ?, pks_ttd_nama_file = ?, pks_ttd_asal = ?, pks_ttd_at = NOW(), pks_ttd_oleh_id = ?, pks_ttd_oleh_nama = ?, updated_at = updated_at WHERE order_id = ?',
            [1 => $disimpan, 2 => $nama, 3 => 'Humas', 4 => (int) $this->getUserId(), 5 => $unama, 6 => $poId]
        );
        if ($lama !== '' && $lama !== $disimpan && basename($lama) === $lama) { @unlink($dir . $lama); }
        if ($orderId > 0) {
            try { $this->logActivity($orderId, 'kontrak_pks', 'unggah_ttd_pks', ($lama !== '' ? 'Mengganti' : 'Mengunggah') . ' PKS yang sudah ditandatangani (' . $nama . ')'); } catch (\Throwable $e) {}
            try {
                $ordInfo = $this->db->exec("SELECT o.nomor_order, o.nomor_permintaan, o.jenis_layanan_opti, o.ketua_pelaksana_id, c.nmcustomer AS nama_perusahaan FROM order_layanan o LEFT JOIN tb_customer c ON o.id_customer = c.id_customer WHERE o.id = ? LIMIT 1", [1 => $orderId]);
                $oRow = !empty($ordInfo) ? $ordInfo[0] : [];
                $ordLbl = \NotificationService::formatOrderLabel($oRow, $orderId);
                $ptLbl = !empty($oRow['nama_perusahaan']) ? $oRow['nama_perusahaan'] : ($perusahaan ?: 'Klien');
                $layananPks = strtolower(trim((string)($oRow['jenis_layanan_opti'] ?? 'semua')));
                $uidCur = (int)$this->getUserId();

                \NotificationService::send($this->db, [
                    'order_id'        => $orderId,
                    'target_role'     => 'ketua_tim_mitra',
                    'target_layanan'  => 'semua',
                    'judul'           => 'PKS Bertanda Tangan Diunggah',
                    'pesan'           => "Berkas PKS bertanda tangan untuk order {$ordLbl} ({$ptLbl}) telah diunggah oleh {$unama}.",
                    'tipe'            => 'success',
                    'icon'            => 'bi-file-earmark-check-fill',
                    'link_url'        => "/order/{$orderId}#pane-stage-10",
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $unama
                ]);

                if (in_array($layananPks, ['selulosa', 'lingkungan'], true)) {
                    \NotificationService::send($this->db, [
                        'order_id'        => $orderId,
                        'target_role'     => 'ketua_tim',
                        'target_layanan'  => $layananPks,
                        'judul'           => 'PKS Bertanda Tangan Diunggah',
                        'pesan'           => "Berkas PKS bertanda tangan untuk order {$ordLbl} ({$ptLbl}) telah diunggah oleh {$unama}.",
                        'tipe'            => 'success',
                        'icon'            => 'bi-file-earmark-check-fill',
                        'link_url'        => "/order/{$orderId}#pane-stage-10",
                        'created_by'      => $uidCur ?: null,
                        'created_by_name' => $unama,
                    ]);
                }

                $ketupelId = (int)($oRow['ketua_pelaksana_id'] ?? 0);
                if ($ketupelId > 0 && $ketupelId !== $uidCur) {
                    \NotificationService::send($this->db, [
                        'order_id'        => $orderId,
                        'target_role'     => 'tim_kerja',
                        'target_user_id'  => $ketupelId,
                        'target_layanan'  => $layananPks,
                        'judul'           => 'PKS Bertanda Tangan Diunggah',
                        'pesan'           => "Berkas PKS bertanda tangan untuk order {$ordLbl} ({$ptLbl}) telah tersedia.",
                        'tipe'            => 'info',
                        'icon'            => 'bi-file-earmark-check-fill',
                        'link_url'        => "/order/{$orderId}#pane-stage-10",
                        'created_by'      => $uidCur ?: null,
                        'created_by_name' => $unama,
                        'skip_wa'         => true,
                    ]);
                }
            } catch (\Throwable $eNotifTtd) {}
        }
        $this->keluarkanJson(['ok' => true, 'file' => $nama, 'url' => $f3->get('BASE') . '/pks-mitra/o/' . $poId . '/ttd', 'waktu' => date('Y-m-d H:i:s'), 'oleh' => $unama, 'pesan' => 'PKS yang sudah ditandatangani tersimpan.']);
    }

    /** Nama tampil PKS ditandatangani: pks_PT_Nama_Perusahaan.pdf (awalan PT/CV dipertahankan). */
    protected static function namaBerkasTtd($perusahaan) {
        $p = trim((string) $perusahaan); $depan = ''; $isi = $p;
        if (preg_match('/^(PT|CV)\.?\s+(.*)$/i', $p, $m)) { $depan = strtoupper($m[1]) . ' '; $isi = trim($m[2]); }
        $s = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $depan . $isi), '_');
        if ($s === '') { $s = 'dokumen'; }
        return 'pks_' . substr($s, 0, 100) . '.pdf';
    }

    /** Peran yang hanya boleh MELIHAT daftar PKS (Ketua Tim dan Tim Mitra): tanpa membuat, mengubah, atau mengunggah. */
    protected function modeLihat() {
        if ($this->isSuperadmin() || in_array((string) $this->getUserRole(), self::ROLE_BOLEH, true)) { return false; }
        return $this->isTimMitra() || $this->isKetuaTim();
    }

    /** Daftar PKS: Humas / Admin PKS / Superadmin (penuh) serta Ketua Tim dan Tim Mitra (hanya lihat). */
    protected function izinkanIndex() {
        $this->requireAuth();
        if ($this->modeLihat()) { return; }
        $this->izinkan();
    }

    /** GET /pks/@id/form */
    public function form($f3, $params) {
        $poId = $this->idOrder($params);
        $this->izinkanBaca($poId, true);
        $po = $this->ambilOrder($poId);
        if (!$po) {
            $f3->error(404, 'Order tidak ditemukan, atau Surat Penawarannya belum DEAL.');
            return;
        }

        // Humas membuka kontrak ini: catat "sudah dibuka" (miniatur halaman 1 di detail order tidak dihitung)
        if ((string) $f3->get('GET.lihat') !== '1') { $this->catatDibuka($poId); }

        $k = $this->ambilKontrak($poId);
        $pejabat = $this->daftarPejabat();
        // UP Pihak Kedua = pembuat kontrak (kontrak yang sudah ada: pembuat aslinya; kontrak baru: yang sedang login)
        $uidPembuat = ($k && !empty($k['created_by'])) ? (int) $k['created_by'] : (int) $this->getUserId();
        $db = $this->susunDefault($po, $pejabat, $uidPembuat);
        // Tanggal mulai (Pasal 3): bawaannya tanggal sampel diterima. Isian Humas yang sudah tersimpan tidak ditimpa (form menampilkan keterangan pembandingnya).
        $sampelTgl = $this->tanggalSampelDiterima((int) $po['order_id']);
        $mulaiPo = $db['mulai'];
        $durasiProposal = $this->durasiProposal((int) $po['order_id']);   // hanya informasi untuk Humas (Pasal 3), tidak mengisi apa pun
        if ($sampelTgl !== '') { $db['mulai'] = $sampelTgl; }
        $vals = $k ? $this->dariBaris($k) : $this->nilaiAwal($db);
        if ($k && trim((string) $vals['mulai']) === '') { $vals['mulai'] = $db['mulai']; }
        $vals['tanggal'] = $this->tanggalOtomatis($k);   // otomatis: hari ini, kecuali sudah terkunci saat nomor terbit

        $data = [
            'po' => [
                'id'        => $poId,
                'order_id'  => (int) $po['order_id'],
                'nomor'     => (string) $po['nomor_order_tampil'],
                'divisi'    => ucfirst((string) $po['jenis_layanan_opti']),
                'disposisi' => substr((string) $po['tgl_disposisi'], 0, 10),
                'mitra'     => $db['perusahaan'],
                'nomor_sp'  => trim((string) (isset($po['sp_nomor_surat']) ? $po['sp_nomor_surat'] : '')),   // nomor surat penawaran yang deal
                'sampel_tgl' => $sampelTgl,   // tanggal sampel diterima (Y-m-d), '' bila belum ada: acuan Tanggal mulai di Pasal 3
                'mulai_po'   => $mulaiPo,     // jadwal mulai dari PO (cadangan bila sampel belum diterima)
                'durasi_proposal' => $durasiProposal,   // mis. "30 Hari Kerja" dari proposal order; '' bila belum ada. Hanya keterangan di Pasal 3
            ],
            'db'      => $db,
            'pejabat' => $pejabat,
            'humas'   => $this->daftarHumas(),
            'libur'   => $this->daftarLibur(),   // hari libur untuk kalender tanggal (merah): dari tb_tanggal_libur
            'vals'    => $vals,
            'status'  => $k ? $k['status'] : 'baru',
            'nomorPks' => $this->nomorTerbit($k),
            'logoUrl' => ($k && !empty($k['logo_file'])) ? $f3->get('BASE') . '/pks/o/' . $poId . '/logo?v=' . (int) strtotime((string) $k['updated_at']) : '',
        ];

        $f3->set('kontrak_json', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        // ?fragment=1 : hanya isi form (tanpa layout), dipasang langsung di kartu Tahap 9 Detail Order (bukan di dalam iframe), sama seperti form BAST
        if ((string) $f3->get('GET.fragment') === '1') {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo \Template::instance()->render('kontrak/form.html');
            return;
        }
        $this->render('kontrak/form.html', 'PKS untuk ' . $po['nomor_order_tampil'], 'kontrak');
    }

    /* ============================================================
     * API
     * ============================================================ */

    /** POST /pks/@id/simpan */
    public function simpan($f3, $params) {
        $this->prosesSimpan($f3, $this->idOrder($params), false);
    }

    /** POST /pks/@id/selesai */
    public function selesai($f3, $params) {
        $this->prosesSimpan($f3, $this->idOrder($params), true);
    }

    protected function prosesSimpan($f3, $poId, $final) {
        $this->izinkan(true);

        $po = $this->ambilOrder($poId);
        if (!$po) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order tidak ditemukan atau Surat Penawarannya belum DEAL.'], 404);
        }

        $orderIdKontrak = (int) ($po['order_id'] ?? 0);
        if (strtolower(trim((string) ($po['order_status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, $orderIdKontrak)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kontrak / PKS dikunci karena order layanan sudah berstatus selesai. Hubungi Superadmin untuk membuka izin koreksi.'], 422);
        }

        $vals = $this->bacaInput($f3);
        self::pastikanKolomPosisi($this->db);
        $lama = $this->ambilKontrak($poId);

        // Tanggal perjanjian OTOMATIS (bukan input): hari kontrak diselesaikan/disimpan; kalau nomor sudah terbit, tanggalnya ikut terkunci.
        $vals['tanggal'] = $this->tanggalOtomatis($lama);

        // ---- validasi (khusus Selesai) ----
        if ($final) {
            $kosong = [];
            foreach (self::FIELDS as $fid => $def) {
                if ($def[3] && $this->kosong($vals[$fid], $def[1])) { $kosong[] = $fid; }
            }
            if ($kosong) {
                $label = [];
                foreach ($kosong as $fid) { $label[] = self::FIELDS[$fid][4]; }
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Masih ada isian wajib yang kosong: ' . implode(', ', array_slice($label, 0, 4)) . (count($label) > 4 ? ', dan lainnya' : '') . '.', 'kosong' => $kosong], 422);
            }
            if ($vals['selesai'] < $vals['mulai']) {
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Tanggal selesai harus sama atau setelah tanggal mulai.', 'kosong' => ['selesai']], 422);
            }
        }

        // ---- logo ----
        $logoFile = $lama ? $lama['logo_file'] : null;
        $logoMime = $lama ? $lama['logo_mime'] : null;
        $hapusLama = null;

        $adaBerkas = isset($_FILES['logo']) && is_array($_FILES['logo']) && (int) $_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE;
        if ($adaBerkas) {
            $baru = $this->simpanLogo($_FILES['logo']);
            if ($logoFile) { $hapusLama = $logoFile; }
            $logoFile = $baru['file'];
            $logoMime = $baru['mime'];
        } elseif ((string) $f3->get('POST.hapus_logo') === '1' && $logoFile) {
            $hapusLama = $logoFile;
            $logoFile = null;
            $logoMime = null;
        }

        // Logo perusahaan wajib saat Selesai (belum ada logo tersimpan dan tidak ada unggahan baru, atau logo lama dihapus)
        if ($final && !$logoFile) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Masih ada isian wajib yang kosong: Logo perusahaan.', 'kosong' => ['logoKlien']], 422);
        }

        // ---- simpan ----
        $uid = (int) $this->getUserId();
        $status = $final ? 'selesai' : 'draft';
        $sekarang = date('Y-m-d H:i:s');
        // ---- nomor PKS ----
        // Urut diisi manual. Didaftarkan ke pks_nomor_urut saat Selesai, atau saat kontrak yang nomornya sudah terbit disimpan lagi
        // (nomor yang sama boleh diubah, tetap dicek bentrok). Draft yang belum pernah terbit hanya menyimpan angka yang diketik.
        $nomorTerbit = $this->nomorTerbit($lama);
        $idNomorBaru = 0;
        $nomorLamaRow = null;
        $idNomorLama = ($lama && !empty($lama['id_nomor_urut'])) ? (int) $lama['id_nomor_urut'] : null;
        if ($nomorTerbit !== '' && $vals['nomorUrut'] === '') {
            $vals['nomorUrut'] = $this->urutBersih((string) $lama['nomor_urut']);   // tidak dikirim: pakai yang sudah terbit
        }
        if ($final || $nomorTerbit !== '') {
            if ($vals['nomorUrut'] === '') {
                if ($adaBerkas) { $this->hapusBerkasLogo($logoFile); }
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Nomor urut PKS wajib diisi (angka saja).', 'kosong' => ['nomorUrut']], 422);
            }
            try {
                $t = $this->daftarkanNomor((int) $vals['nomorUrut'], $vals['tanggal'], $idNomorLama);
            } catch (\Exception $e) {
                if ($adaBerkas) { $this->hapusBerkasLogo($logoFile); }
                $kode = (int) $e->getCode();
                $this->keluarkanJson(['ok' => false, 'pesan' => $e->getMessage(), 'kosong' => $kode === 409 ? ['nomorUrut'] : []], $kode === 409 ? 409 : 500);
            }
            $idNomorBaru  = $t['baru'] ? $t['id'] : 0;
            $nomorLamaRow = $t['lama'];
            $idNomorLama  = $t['id'];
            $nomorPks     = $t['detail_nomor'];
        } else {
            $nomorPks = $this->nomorPks($vals);   // draft: urut seperti yang diketik (kosong = titik-titik)
        }

        $kolom = [];
        $nilai = [];
        $adaPosisi = self::pastikanKolomPosisi($this->db);
        $adaJangka = self::adaKolomJangka($this->db);
        foreach (self::FIELDS as $fid => $def) {
            if ($fid === 'jangka' && !$adaJangka) { continue; }   // kolom belum dibuat: jangka waktu tidak disimpan
            if ($fid === 'posisi' && !$adaPosisi) { continue; }   // kolom gagal dibuat: simpan tanpa posisi, jangan menggagalkan simpan
            $kolom[] = $def[0];
            $nilai[] = $this->keNilaiDb($vals[$fid], $def[1]);
        }
        $kolom = array_merge($kolom, ['status', 'nomor_pks', 'id_nomor_urut', 'logo_file', 'logo_mime', 'updated_by', 'selesai_at']);
        $nilai = array_merge($nilai, [$status, $nomorPks, $idNomorLama, $logoFile, $logoMime, $uid, $final ? $sekarang : null]);

        try {
            if ($lama) {
                $set = [];
                $p = [];
                $i = 1;
                foreach ($kolom as $idx => $nama) {
                    $set[] = '`' . $nama . '` = ?';
                    $p[$i++] = $nilai[$idx];
                }
                $p[$i++] = (int) $lama['id'];
                $this->db->exec("UPDATE pks_kontrak SET " . implode(', ', $set) . " WHERE id = ?", $p);
            } else {
                $kolom[] = 'order_id';    $nilai[] = $poId;   // PKS per order; po_id dibiarkan kosong (PO terbit setelah PKS)
                $kolom[] = 'created_by';  $nilai[] = $uid;
                $ph = [];
                $p = [];
                $i = 1;
                foreach ($kolom as $idx => $nama) {
                    $ph[] = '?';
                    $p[$i++] = $nilai[$idx];
                }
                $this->db->exec("INSERT INTO pks_kontrak (`" . implode('`, `', $kolom) . "`) VALUES (" . implode(', ', $ph) . ")", $p);
            }
        } catch (\Exception $e) {
            if ($adaBerkas) { $this->hapusBerkasLogo($logoFile); }   // batalkan unggahan baru
            if ($idNomorBaru) { $this->lepasNomor($idNomorBaru); }   // nomor yang baru didaftarkan dilepas lagi
            elseif ($nomorLamaRow) { $this->pulihkanNomor($nomorLamaRow); }   // nomor yang diubah dikembalikan ke nilai semula
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan PKS. Detail: ' . $e->getMessage()], 500);
        }

        if ($hapusLama) { $this->hapusBerkasLogo($hapusLama); }

        // Alur order (Riwayat Aktivitas di Detail Order): hanya saat kontrak diselesaikan, atau diselesaikan ulang setelah diperbarui.
        if ($final) {
            $this->catatAlur($po, ($lama && $lama['status'] === 'selesai') ? 'perbarui_kontrak' : 'selesai_kontrak', $nomorPks);
            $this->tandaiKontrakDiPo($po, $poId, $nomorPks, !($lama && $lama['status'] === 'selesai'));
        } elseif ($lama && $lama['status'] === 'selesai') {
            // Jika kontrak sebelumnya sudah selesai lalu dikembalikan menjadi draft, reset penanda kontrak di po_kegiatan (semua PO order ini)
            try {
                $this->db->exec(
                    "UPDATE po_kegiatan SET kontrak_dibuat_at = NULL, kontrak_dibuat_oleh_id = NULL, kontrak_dibuat_oleh_nama = NULL, kontrak_nomor = NULL WHERE order_id = ?",
                    [1 => $poId]
                );
            } catch (\Throwable $eResetK) {}
        }

        $this->keluarkanJson([
            'ok'        => true,
            'status'    => $status,
            'nomor_pks' => $nomorPks,
            'nomor_terbit' => ($nomorTerbit !== '' || $idNomorLama !== null),
            'logoUrl'   => $logoFile ? $f3->get('BASE') . '/pks/o/' . $poId . '/logo?v=' . time() : '',
        ]);
    }

    /** GET /pks/@id/unduh */
    public function unduh($f3, $params) {
        $poId = $this->idOrder($params);
        $this->izinkanBaca($poId, false, true);
        $k = $this->ambilKontrak($poId);
        if (!$k) {   // PKS yang masih disusun (belum diselesaikan) juga boleh diunduh Humas / Admin PKS; izin baca tetap diatur izinkanBaca
            $f3->error(404, 'PKS belum dibuat, jadi belum bisa diunduh.');
            return;
        }

        $vals = $this->dariBaris($k);

        try {
            $isi = $this->isiDocx($poId, $k, $vals);
        } catch (\Exception $e) {
            $f3->error(500, 'Gagal membuat dokumen Word: ' . $e->getMessage());
            return;
        }

        $nama = $this->namaBerkas($k, $vals, 'docx');

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $nama . '"');
        header('Content-Length: ' . strlen($isi));
        header('Cache-Control: private, no-store, max-age=0');
        echo $isi;
        exit;
    }

    /** GET /pks/@id/pdf : Word -> PDF lewat LibreOffice (kalau terpasang). Kalau tidak ada, balas 501 supaya halaman memakai dialog cetak browser. */
    public function pdf($f3, $params) {
        $poId = $this->idOrder($params);
        $this->izinkanBaca($poId, false, true);
        $k = $this->ambilKontrak($poId);
        if (!$k) {
            $f3->error(404, 'PKS belum dibuat, jadi belum bisa diunduh.');
            return;
        }

        $soffice = $this->cariSoffice();
        if ($soffice === '') {
            $this->keluarkanJson(['ok' => false, 'kode' => 'tanpa_pdf', 'pesan' => 'LibreOffice belum terpasang di server ini.'], 501);
        }

        $vals = $this->dariBaris($k);
        try {
            $isi = $this->isiDocx($poId, $k, $vals);
        } catch (\Exception $e) {
            $f3->error(500, 'Gagal membuat dokumen: ' . $e->getMessage());
            return;
        }

        $tmp = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'pks_' . bin2hex(random_bytes(6));
        if (!@mkdir($tmp, 0700, true)) {
            $f3->error(500, 'Folder sementara untuk PDF tidak bisa dibuat.');
            return;
        }
        $in = $tmp . DIRECTORY_SEPARATOR . 'pks.docx';
        file_put_contents($in, $isi);
        $profil = 'file:///' . ltrim(str_replace('\\', '/', $tmp), '/') . '/profil';

        $cmd = escapeshellarg($soffice) . ' --headless --norestore --nologo ' . escapeshellarg('-env:UserInstallation=' . $profil)
             . ' --convert-to pdf --outdir ' . escapeshellarg($tmp) . ' ' . escapeshellarg($in);
        $pipa = [];
        $proses = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipa);
        $ok = false;
        if (is_resource($proses)) {
            $batas = time() + 90;
            while (true) {
                $st = proc_get_status($proses);
                if (!$st['running']) { break; }
                if (time() > $batas) { proc_terminate($proses); break; }
                usleep(200000);
            }
            foreach ($pipa as $p) { if (is_resource($p)) { fclose($p); } }
            proc_close($proses);
            $ok = is_file($tmp . DIRECTORY_SEPARATOR . 'pks.pdf') && filesize($tmp . DIRECTORY_SEPARATOR . 'pks.pdf') > 0;
        }
        $pdf = $ok ? file_get_contents($tmp . DIRECTORY_SEPARATOR . 'pks.pdf') : '';
        $this->hapusFolder($tmp);

        if ($pdf === '' || $pdf === false) {
            $f3->error(500, 'Konversi ke PDF gagal. Cek pemasangan LibreOffice dan izin folder sementara.');
            return;
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $this->namaBerkas($k, $vals, 'pdf') . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store, max-age=0');
        echo $pdf;
        exit;
    }

    /** Lokasi soffice: SOFFICE_PATH (config.ini / env), lalu lokasi umum Windows/Linux. '' = tidak ada. */
    protected function cariSoffice() {
        $kandidat = [];
        $cfg = $this->f3->get('SOFFICE_PATH');
        if (is_string($cfg) && $cfg !== '') { $kandidat[] = $cfg; }
        $env = getenv('SOFFICE_PATH');
        if (is_string($env) && $env !== '') { $kandidat[] = $env; }
        foreach (['C:\\Program Files\\LibreOffice\\program\\soffice.exe', 'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
                  '/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/local/bin/soffice', '/opt/libreoffice/program/soffice',
                  '/Applications/LibreOffice.app/Contents/MacOS/soffice'] as $p) { $kandidat[] = $p; }
        foreach ($kandidat as $p) { if (is_file($p)) { return $p; } }
        return '';
    }

    protected function hapusFolder($dir) {
        if (!is_dir($dir)) { return; }
        foreach (scandir($dir) as $f) {
            if ($f === '.' || $f === '..') { continue; }
            $p = $dir . DIRECTORY_SEPARATOR . $f;
            if (is_dir($p)) { $this->hapusFolder($p); } else { @unlink($p); }
        }
        @rmdir($dir);
    }

    /** Isi .docx dari data kontrak (dipakai unduh Word dan PDF). Melempar \Exception kalau template/logo bermasalah. */
    protected function isiDocx($poId, array $k, array $vals) {
        $logoPath = null;
        if (!empty($k['logo_file'])) {
            $p = $this->dirLogo() . '/' . basename((string) $k['logo_file']);
            if (is_file($p)) { $logoPath = $p; }
        }
        $pertama = (isset($vals['posisi']) && $vals['posisi'] === 'pertama');
        $tpl = $this->pathTemplate($this->divisiPo($poId), $pertama);
        return PksDocx::buat($tpl, $this->susunDataDocx($vals, $this->nomorTerbit($k)), $logoPath);
    }

    /** Nama berkas unduhan: PKS_<nomor>_<perusahaan>.<ext>, atau <awal>_<perusahaan>.<ext> untuk berkas lain (mis. Logo). */
    protected function namaBerkas($k, array $vals, $ext, $awal = 'PKS') {
        $per = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $this->hapusAwalan(isset($vals['perusahaan']) ? $vals['perusahaan'] : '')), '-');
        if ($awal === 'PKS') {
            $no = trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $k['nomor_pks']), '-');
            return 'PKS_' . ($no !== '' ? $no . '_' : '') . ($per !== '' ? $per : 'dokumen') . '.' . $ext;
        }
        return $awal . '_' . $per . '.' . $ext;
    }

    /** Catat ke Riwayat Aktivitas order (alur di Detail Order). Gagal mencatat tidak boleh menggagalkan penyimpanan kontrak. */
    protected function catatAlur($po, $aksi, $nomorPks) {
        $orderId = (int) (isset($po['order_id']) ? $po['order_id'] : 0);
        if ($orderId <= 0) { return; }
        $teks = ($aksi === 'perbarui_kontrak' ? 'Memperbarui' : 'Menyelesaikan') . ' Perjanjian Kerja Sama (PKS) No. ' . $nomorPks;
        if (!empty($po['nomor_order_tampil'])) { $teks .= ' untuk Order ' . $po['nomor_order_tampil']; }
        try {
            $this->logActivity($orderId, 'kontrak_pks', $aksi, $teks);
        } catch (\Throwable $e) {
            // abaikan
        }
    }

    /**
     * Kontrak selesai: catat riwayat, kabari Ketua Tim + Tim Mitra, dan siapkan draf BAST. Dipanggil sekali per PKS ($pertama); kontrak yang dibuka lagi
     * hanya memperbarui nomornya. Penanda lama po_kegiatan.kontrak_dibuat_at ikut diisi untuk semua PO order ini (dibaca modul PO / BAST yang belum pindah).
     * Gagal menandai tidak boleh menggagalkan penyimpanan kontrak.
     */
    protected function tandaiKontrakDiPo($po, $orderId, $nomorPks, $pertama = true) {
        try {
            $uid = (int) $this->getUserId();
            $unama = isset($_SESSION['nama_lengkap']) ? (string) $_SESSION['nama_lengkap'] : 'Humas';
            try {
                $this->db->exec(
                    "UPDATE po_kegiatan SET kontrak_nomor = ?, kontrak_dibuat_at = COALESCE(kontrak_dibuat_at, NOW()), kontrak_dibuat_oleh_id = COALESCE(kontrak_dibuat_oleh_id, ?), kontrak_dibuat_oleh_nama = COALESCE(kontrak_dibuat_oleh_nama, ?) WHERE order_id = ?",
                    [1 => (string) $nomorPks, 2 => $uid, 3 => $unama, 4 => (int) $orderId]
                );
            } catch (\Throwable $e) {
                // kolom kontrak di PO belum ada
            }
            if (!$pertama) { return; }
            $label = (string) (isset($po['nomor_order_tampil']) ? $po['nomor_order_tampil'] : $orderId);
            try {
                if (!empty($po['po_id'])) {
                    \PoReviewController::catatRiwayatOrder($this->db, (int) $po['po_id'], $uid, 'Humas membuat PKS (' . $nomorPks . ').', 'kontrak_humas');
                }
                $div = (string) (isset($po['jenis_layanan_opti']) ? $po['jenis_layanan_opti'] : '');
                $katim = \ArsipUser::getKatimMap($this->db, ['selulosa', 'lingkungan']);
                $penerima = [isset($katim[$div]) ? (int) $katim[$div] : 0];   // "PKS Sudah Dibuat" hanya untuk Ketua Tim divisi (bukan Ketua Pelaksana)
                \PoReviewController::kabari(
                    $this->db, $penerima, 'PKS Sudah Dibuat',
                    'Humas sudah membuat PKS (' . $nomorPks . ') untuk Order ' . $label . '.',
                    '/order/' . (int) $orderId
                );
            } catch (\Throwable $e) {
                // riwayat dan notifikasi bersifat pelengkap
            }
            // Tim Mitra: ada PKS baru untuk dicetak, diserahkan ke klien, lalu di-upload setelah ditandatangani (menu PKS Mitra)
            \PksMitraController::kabariMitraPksBaru($this->db, ['order_id' => (int) $orderId, 'po_id' => (int) (isset($po['po_id']) ? $po['po_id'] : 0), 'nomor_po' => '', 'label_order' => $label], $nomorPks, $unama);
            // BAST otomatis: kalau Laporan Akhir sudah selesai, draf BAST langsung dibuat dari PKS ini (Ketua Tim diberi tahu)
            try { \OptiBast::siapkanDraf($this->db, (int) $orderId, $uid, $unama); } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            // abaikan
        }
    }

    /** GET /pks/@id/logo */
    public function logo($f3, $params) {
        $oid = $this->idOrder($params);
        $this->izinkanBaca($oid, false, (string) $f3->get('GET.unduh') === '1');   // tampil: semua user; ?unduh=1: hanya yang boleh mengunduh

        $k = $this->ambilKontrak($oid);
        if (!$k || empty($k['logo_file'])) {
            $f3->error(404);
            return;
        }
        $path = $this->dirLogo() . '/' . basename((string) $k['logo_file']);
        if (!is_file($path)) {
            $f3->error(404);
            return;
        }
        header('Content-Type: ' . ($k['logo_mime'] ?: 'image/png'));
        if ((string) $f3->get('GET.unduh') === '1') {
            $ext = (strpos((string) $k['logo_mime'], 'jpeg') !== false) ? 'jpg' : 'png';
            header('Content-Disposition: attachment; filename="' . $this->namaBerkas($k, $this->dariBaris($k), $ext, 'Logo') . '"');
        }
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        readfile($path);
        exit;
    }

    /* ============================================================
     * DATA PO -> NILAI AWAL
     * ============================================================ */

    /**
     * SELECT dasar: order yang berhak punya PKS = Surat Penawaran-nya sudah DEAL (bukan draf), divisi Selulosa / Lingkungan.
     * Order yang sudah punya PKS, atau punya PO yang sudah diverifikasi Tim Mitra (alur lama), tetap tampil.
     * Satu baris per order. PO terakhir order (kalau sudah ada) ikut sebagai kolom po_*.
     */
    protected function sqlOrderPks() {
        self::pastikanSkema($this->db);
        $kolomPo = $this->kolomBaca()
            ? "pp.po_ttd_at, pp.po_ttd_file, pp.po_ttd_asal, pp.po_ttd_oleh_nama, pp.tervalidasi_mitra_at, pp.validasi_keuangan_at, pp.kontrak_dibuat_oleh_nama, pp.kontrak_dibaca_at, pp.kontrak_dibaca_oleh_nama,"
            : "";
        return "SELECT o.id AS order_id, o.id_customer, o.status AS order_status, o.jenis_layanan_opti, o.judul_kegiatan AS order_judul, o.estimasi_biaya,
                       COALESCE(NULLIF(o.nomor_order, ''), NULLIF(o.nomor_permintaan, ''), CONCAT('#', o.id)) AS nomor_order_tampil,
                       pp.id AS po_id, pp.nomor_po, pp.status_review, pp.judul_kegiatan AS po_judul, pp.ruang_lingkup AS po_ruang_lingkup, pp.jadwal_mulai, pp.jadwal_selesai,
                       " . $kolomPo . "
                       sp.ruang_lingkup AS sp_ruang_lingkup, sp.jadwal_pelaksanaan AS sp_jadwal, sp.disetujui_klien_at AS deal_at, sp.nominal_penawaran, sp.nomor_surat AS sp_nomor_surat,
                       COALESCE(sp.disetujui_klien_at, sp.updated_at, pp.tervalidasi_mitra_at) AS tgl_disposisi,
                       (SELECT kx.selesai_at FROM pks_kontrak kx WHERE kx.order_id = o.id AND kx.status = 'selesai' ORDER BY kx.id DESC LIMIT 1) AS kontrak_dibuat_at,
                       dd.dibaca_at AS pks_dibaca_at, dd.dibaca_oleh_nama AS pks_dibaca_oleh_nama,
                       c.nmcustomer, c.pt_cv
                FROM order_layanan o
                JOIN tb_customer c ON c.id_customer = o.id_customer
                LEFT JOIN tb_surat_penawaran sp ON sp.id = (SELECT s2.id FROM tb_surat_penawaran s2 WHERE s2.order_id = o.id AND s2.status_respon_klien = 'deal' ORDER BY s2.id DESC LIMIT 1)
                LEFT JOIN po_kegiatan pp ON pp.id = (SELECT p2.id FROM po_kegiatan p2 WHERE p2.order_id = o.id" . \PoSchema::bukanSertifikasi('p2') . " ORDER BY p2.id DESC LIMIT 1)
                LEFT JOIN pks_dibaca dd ON dd.order_id = o.id
                WHERE ((sp.id IS NOT NULL AND COALESCE(sp.status, '') <> 'draft' AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan'))
                       OR EXISTS (SELECT 1 FROM pks_kontrak kk WHERE kk.order_id = o.id)
                       OR EXISTS (SELECT 1 FROM po_kegiatan px WHERE px.order_id = o.id AND px.tervalidasi_mitra_at IS NOT NULL))";
    }

    /**
     * Riwayat PO (slide "Lihat PO"): urut waktu naik. $r = baris po_kegiatan (kolom yang tidak ada dilewati).
     * @return array [['judul','waktu','oleh','ikon'], ...]
     */
    /** Keterangan singkat PO bertanda tangan untuk slide "Lihat PO": "Di-upload Ketua Tim, 8 Nov 2026 18:50 · Foto JPG diubah jadi PDF". '' bila belum di-upload. */
    public static function infoTtd(array $r) {
        $v = trim((string) ($r['po_ttd_at'] ?? ''));
        if (empty($r['po_ttd_file']) || $v === '' || strpos($v, '0000') === 0 || !strtotime($v)) { return ''; }
        $oleh = trim((string) ($r['po_ttd_oleh_nama'] ?? ''));
        $t = 'Di-upload ' . ($oleh !== '' ? $oleh . ', ' : '') . date('d M Y, H:i', strtotime($v));
        $asal = trim((string) ($r['po_ttd_asal'] ?? ''));
        if ($asal !== '') { $t .= ' · ' . $asal . (preg_match('/^\d+\s*foto/i', $asal) ? ' digabung jadi PDF' : ' diubah jadi PDF'); }
        return $t;
    }

    public static function riwayatPo(array $r) {
        $tgl = function ($v) {
            $v = trim((string) $v);
            if ($v === '' || strpos($v, '0000') === 0 || !strtotime($v)) { return array('', 0); }
            return array(date('d M Y, H:i', strtotime($v)), strtotime($v));
        };
        $rows = array();
        $tambah = function ($judul, $kolom, $oleh, $ikon) use (&$rows, $tgl, $r) {
            if (!isset($r[$kolom])) { return; }
            list($w, $ts) = $tgl($r[$kolom]);
            if ($w === '') { return; }
            $rows[] = array('ts' => $ts, 'judul' => $judul, 'waktu' => $w, 'oleh' => $oleh, 'ikon' => $ikon);
        };
        $tambah('Penawaran DEAL (PKS bisa dibuat)', 'deal_at', '', 'bi-check2-circle');
        $tambah('PO diverifikasi Tim Mitra', 'tervalidasi_mitra_at', '', 'bi-patch-check');
        $tambah('PO disetujui PPK BLU', 'validasi_keuangan_at', '', 'bi-patch-check');
        $tambah('PO bertanda tangan di-upload', 'po_ttd_at', (string) ($r['po_ttd_oleh_nama'] ?? ''), 'bi-pen');
        // dibuka sebelum PO diverifikasi Tim Mitra tidak dihitung
        if (!empty($r['kontrak_dibaca_at']) && (empty($r['tervalidasi_mitra_at']) || strtotime((string) $r['kontrak_dibaca_at']) >= strtotime((string) $r['tervalidasi_mitra_at']))) {
            $tambah('Dibuka Humas', 'kontrak_dibaca_at', (string) ($r['kontrak_dibaca_oleh_nama'] ?? ''), 'bi-envelope-open');
        }
        $tambah('PKS dibuat', 'kontrak_dibuat_at', (string) ($r['kontrak_dibuat_oleh_nama'] ?? ''), 'bi-file-earmark-check');
        usort($rows, function ($a, $b) { return $a['ts'] <=> $b['ts']; });
        foreach ($rows as &$x) { unset($x['ts']); }
        unset($x);
        return $rows;
    }

    /** GET /pks/@id/po-ttd -- PO bertanda tangan untuk slide "Lihat PO" (?unduh=1 untuk mengunduh). Hak akses sama dengan modul Kontrak. */
    public function poTtd($f3, $params) {
        $this->izinkan();
        $r = $this->ambilOrder($this->idOrder($params));
        if (!$r || empty($r['po_id'])) { $f3->error(404, 'PO untuk order ini belum diterbitkan.'); return; }
        \PoSchema::kirimPoTtd($f3, $this->db, (int) $r['po_id']);
    }

    /**
     * Progres pengisian kontrak untuk satu PO (dipakai panel "Menunggu Humas membuat kontrak" di detail order).
     * Persen = kolom wajib yang sudah terisi / seluruh kolom wajib. Belum ada draft = 0%.
     * @return array ['persen'=>int, 'terisi'=>int, 'total'=>int, 'draft'=>bool]
     */
    public static function progresPengisian($db, $orderId) {
        $poId = (int) $orderId;   // id ORDER (PKS kini per order)
        $total = 0; $terisi = 0; $draft = false;
        try {
            self::pastikanSkema($db);
            $rows = $db->exec("SELECT * FROM pks_kontrak WHERE order_id = ? ORDER BY (status = 'selesai') DESC, id DESC LIMIT 1", [1 => (int) $poId]);
            $k = !empty($rows) ? $rows[0] : null;
            foreach (self::FIELDS as $fid => $def) {
                if (!$def[3]) { continue; }
                $total++;
                if (!$k) { continue; }
                $v = isset($k[$def[0]]) ? $k[$def[0]] : null;
                if ($def[1] === 'bool') { $isi = true; }
                elseif ($def[1] === 'uang') { $isi = ((int) round((float) $v) > 0); }
                else { $isi = (trim((string) $v) !== ''); }
                if ($isi) { $terisi++; }
            }
            $draft = ($k !== null);
        } catch (\Throwable $e) {
            // tabel belum ada / gagal: anggap belum mulai
        }
        return array('persen' => $total > 0 ? (int) round($terisi * 100 / $total) : 0, 'terisi' => $terisi, 'total' => $total, 'draft' => $draft);
    }

    /** true bila kolom penanda dibuka (po_kegiatan.kontrak_dibaca_at dst.) sudah ada. Dibuat otomatis lewat PoSchema. */
    protected function kolomBaca() {
        static $ada = null;
        if ($ada === null) {
            $ada = false;
            try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
            try {
                $k = [];
                foreach ($this->db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) { $k[$c['Field']] = true; }
                $ada = isset($k['kontrak_dibaca_at']) && isset($k['kontrak_dibaca_oleh_nama']) && isset($k['po_ttd_at']);
            } catch (\Throwable $e) { $ada = false; }
        }
        return $ada;
    }

    /**
     * Tambahkan data Daftar Order ke tiap baris PKS supaya kolom tabel sama dengan Daftar PO:
     * nomor order, nomor permintaan, tanggal order, durasi, saluran permohonan, dan estimasi biaya / terbayar / sisa.
     */
    protected function perkayaInfoOrder(array $hasil) {
        $info = [];
        $orderSelesai = [];   // order yang masuk tab Selesai di Daftar Order (tuntas dan lunas): menentukan PKS Selesai vs Sedang Berjalan
        try {
            $ids = [];
            foreach ($hasil as $h) { if (!empty($h['order_id'])) { $ids[] = (int) $h['order_id']; } }
            if ($ids) {
                $model = new \OrderLayanan($this->db);
                $idsU = array_values(array_unique($ids));
                foreach ($model->allWithRelasi('', '', '', 'all', 'semua', 'all', $idsU) as $ro) { $info[(int) $ro['id']] = $ro; }
                try {
                    foreach ($model->allWithRelasi('', '', '', 'all', 'selesai', 'all', $idsU) as $ro) { $orderSelesai[(int) $ro['id']] = true; }
                } catch (\Throwable $e) { $orderSelesai = []; }
            }
        } catch (\Throwable $e) { $info = []; }
        // Rincian termin per order (kolom Pembayaran): Termin ke-N, tanggal bayar, jumlah. Baris Surat Kesanggupan Bayar ditandai sendiri.
        $petaTermin = [];
        try {
            $idsT = [];
            foreach ($hasil as $h) { if (!empty($h['order_id'])) { $idsT[(int) $h['order_id']] = true; } }
            if ($idsT) {
                $in = implode(',', array_map('intval', array_keys($idsT)));
                try {
                    $rt = $this->db->exec("SELECT order_id, termin_ke, tanggal_bayar, jumlah, is_kesanggupan_bayar FROM opti_pembayaran WHERE order_id IN (" . $in . ") ORDER BY order_id ASC, termin_ke ASC, id ASC");
                } catch (\Throwable $e1) {
                    $rt = $this->db->exec("SELECT order_id, termin_ke, tanggal_bayar, jumlah, 0 AS is_kesanggupan_bayar FROM opti_pembayaran WHERE order_id IN (" . $in . ") ORDER BY order_id ASC, termin_ke ASC, id ASC");
                }
                foreach ((array) $rt as $t) {
                    $tg = trim((string) ($t['tanggal_bayar'] ?? ''));
                    $petaTermin[(int) $t['order_id']][] = [
                        'skb'    => !empty($t['is_kesanggupan_bayar']),
                        'termin' => (int) $t['termin_ke'],
                        'tgl'    => ($tg !== '' && strpos($tg, '0000') !== 0 && strtotime($tg)) ? date('d/m/Y', strtotime($tg)) : '',
                        'jumlah' => number_format((float) $t['jumlah'], 0, ',', '.'),
                    ];
                }
            }
        } catch (\Throwable $e) { $petaTermin = []; }
        $petaMedia = [
            'whatsapp' => ['WhatsApp', 'bi-chat-dots'], 'telepon' => ['Telepon', 'bi-telephone'], 'email' => ['E-mail', 'bi-envelope-at'],
            'fax' => ['Fax', 'bi-printer'], 'datang_langsung' => ['Datang Langsung', 'bi-building'], 'website' => ['Website', 'bi-laptop'],
        ];
        foreach ($hasil as &$h) {
            $ro = isset($info[(int) ($h['order_id'] ?? 0)]) ? $info[(int) $h['order_id']] : null;
            $pm = $petaMedia[$ro ? (string) ($ro['media_permohonan'] ?? '') : ''] ?? ['Surat', 'bi-envelope-paper'];
            $acuan = $ro ? (float) (($ro['estimasi_biaya'] ?? 0) ?: ($ro['biaya_po'] ?? 0)) : (float) ($h['biaya'] ?? 0);
            $bayar = $ro ? (float) ($ro['total_terbayar'] ?? 0) : 0.0;
            $lunas = $ro ? !empty($ro['bayar_lunas']) : false;
            $h['punya_info_order'] = $ro !== null;
            $h['order_selesai']    = isset($orderSelesai[(int) ($h['order_id'] ?? 0)]);   // true = order sudah selesai (tab PKS Selesai)
            $h['order']            = $ro ? (string) ($ro['nomor_order'] ?? '') : '';
            $h['ket_pelaksana']    = $ro ? (string) ($ro['keterangan_pelaksana'] ?? '') : '';   // baris "Pelaksana: ..." di kolom Keterangan, sama dengan Daftar Order
            $h['ket_aksi'] = $ro ? (string) ($ro['keterangan_aksi'] ?? '') : '';
            $h['ket_sub'] = $ro ? (string) ($ro['keterangan_sub'] ?? '') : '';
            $h['ket_detail'] = $ro ? (string) ($ro['keterangan_detail'] ?? '') : '';
            $h['ket_baca'] = $ro ? (string) ($ro['keterangan_baca'] ?? '') : '';
            $h['ket_baca_status'] = $ro ? (string) ($ro['po_baca_status'] ?? '') : '';
            $h['ket_stage_label'] = $ro ? (string) ($ro['stage_label'] ?? '') : '';   // pil Status Alur, sama dengan Daftar Order
            $h['ket_stage_class'] = $ro ? (string) ($ro['stage_class'] ?? '') : '';
            $h['nomor_permintaan'] = $ro ? (string) ($ro['nomor_permintaan'] ?? '') : '';
            $h['tanggal_order']    = ($ro && !empty($ro['tanggal_masuk'])) ? date('d/m/Y', strtotime($ro['tanggal_masuk'])) : '';
            $h['media_label']      = $pm[0];
            $h['media_icon']       = $pm[1];
            $h['durasi_ditentukan'] = $ro ? !empty($ro['durasi_ditentukan']) : false;
            $h['durasi_tampil']    = $ro ? (string) ($ro['durasi_tampil'] ?? '') : '';
            $h['durasi_badge_class'] = $ro ? (string) ($ro['durasi_badge_class'] ?? '') : '';
            $h['durasi_tooltip']   = $ro ? (string) ($ro['durasi_tooltip'] ?? '') : '';
            $h['eb_acuan']         = number_format($acuan, 0, ',', '.');
            $h['eb_terbayar']      = $bayar > 0 ? number_format($bayar, 0, ',', '.') : '';
            $h['eb_lunas']         = $lunas;
            $h['eb_sisa']          = (!$lunas && $bayar > 0 && $ro) ? number_format((float) ($ro['sisa_tagihan_order'] ?? 0), 0, ',', '.') : '';
            // Kolom Pembayaran: status + terbayar dari total + persen (data sama dengan menu Pembayaran / Daftar Order)
            $skbAda = $ro ? !empty($ro['punya_kesanggupan']) : false;
            $h['by_status']   = $lunas ? 'lunas' : ($bayar > 0 ? 'sebagian' : ($skbAda ? 'skb' : 'belum'));
            $h['by_skb']      = $skbAda;
            $h['by_termin']   = isset($petaTermin[(int) ($h['order_id'] ?? 0)]) ? $petaTermin[(int) $h['order_id']] : [];
            $h['by_terbayar'] = number_format($bayar, 0, ',', '.');
            $h['by_persen']   = $acuan > 0 ? (int) min(100, round($bayar / $acuan * 100)) : ($lunas ? 100 : 0);
            // Kolom Sampel datang: titik awal SPM (tanggal sampel diterima / kick-off / TTD PKS), sama dengan Detail Order
            $tglMulaiSpm = $ro ? trim((string) (($ro['tanggal_spm_mulai'] ?? '') ?: ($ro['tanggal_terima_sampel'] ?? ''))) : '';
            $tipeSpm = $ro ? trim((string) ($ro['spm_trigger_tipe'] ?? '')) : '';
            $h['sampel_tipe'] = in_array($tipeSpm, ['kick_off', 'tanda_tangan_pks'], true) ? $tipeSpm : 'sampel_diterima';
            $h['sampel_tgl']  = ($tglMulaiSpm !== '' && strpos($tglMulaiSpm, '0000') !== 0 && strtotime($tglMulaiSpm)) ? date('d/m/Y', strtotime($tglMulaiSpm)) : '';
        }
        unset($h);
        return $hasil;
    }

    /** Waktu Humas pertama kali membuka antrean kontrak ini. Dibuka sebelum PO diverifikasi Tim Mitra tidak dihitung. Kosong = belum dibuka. */
    protected function bacaValid(array $r) {
        $n = isset($r['pks_dibaca_at']) ? trim((string) $r['pks_dibaca_at']) : '';
        if ($n !== '' && strpos($n, '0000') !== 0 && strtotime($n)) { return date('Y-m-d H:i:s', strtotime($n)); }   // dicatat per order (alur baru)
        $b = isset($r['kontrak_dibaca_at']) ? trim((string) $r['kontrak_dibaca_at']) : '';   // PKS lama: dicatat di PO
        if ($b === '' || strpos($b, '0000') === 0 || !strtotime($b)) { return ''; }
        $t = isset($r['tervalidasi_mitra_at']) ? trim((string) $r['tervalidasi_mitra_at']) : '';
        if ($t !== '' && strtotime($t) && strtotime($b) < strtotime($t)) { return ''; }
        return date('Y-m-d H:i:s', strtotime($b));
    }

    /** Catat Humas membuka form kontrak (sekali; dibuka lagi setelah PO diunggah ulang dihitung baru). Gagal mencatat tidak boleh menggagalkan halaman. */
    protected function catatDibuka($orderId) {
        $this->catatBacaMapKendali($orderId);
        $nama = isset($_SESSION['nama_lengkap']) ? (string) $_SESSION['nama_lengkap'] : 'Humas';
        try {
            self::pastikanSkema($this->db);
            $this->db->exec("INSERT INTO pks_dibaca (order_id, dibaca_at, dibaca_oleh_nama) VALUES (?, NOW(), ?) ON DUPLICATE KEY UPDATE order_id = order_id", [1 => (int) $orderId, 2 => $nama]);
        } catch (\Throwable $e) {
            // abaikan
        }
        if (!$this->kolomBaca()) { return; }
        try {
            $this->db->exec(
                "UPDATE po_kegiatan SET kontrak_dibaca_at = NOW(), kontrak_dibaca_oleh_nama = ?
                  WHERE order_id = ? AND (kontrak_dibaca_at IS NULL OR (tervalidasi_mitra_at IS NOT NULL AND kontrak_dibaca_at < tervalidasi_mitra_at))",
                [1 => $nama, 2 => (int) $orderId]
            );
        } catch (\Throwable $e) {
            // abaikan
        }
    }

    /**
     * Tanggal baca Humas untuk Map Kendali (po_kegiatan.humas_dibaca_at). Daftar PO Humas sudah tidak ada di menu:
     * Humas membaca PO yang baru masuk lewat daftar PKS (tombol Lihat PO) atau saat membuka form PKS.
     * Hanya Humas / Admin PKS yang dicatat (Superadmin yang melihat-lihat tidak mengisi tanggal Humas). Sekali saja, tidak ditimpa;
     * dihitung baru bila PO diverifikasi ulang Tim Mitra. Gagal mencatat tidak boleh mengganggu halaman.
     */
    protected function catatBacaMapKendali($poId) {
        if (!in_array((string) $this->getUserRole(), ['humas', 'admin_kontrak'], true)) { return; }
        try {
            $this->db->exec(
                "UPDATE po_kegiatan SET humas_dibaca_at = NOW()
                  WHERE order_id = ? AND status_review = 'disetujui' AND tervalidasi_mitra_at IS NOT NULL
                    AND (humas_dibaca_at IS NULL OR humas_dibaca_at < tervalidasi_mitra_at)",
                [1 => (int) $poId]
            );
        } catch (\Throwable $e) {
            // kolom humas_dibaca_at belum ada (dibuat otomatis oleh Daftar PO Humas / PoSchema): abaikan
        }
    }

    /** POST /pks/@id/baca -- Humas membuka antrean PKS (tombol lihat) di daftar PKS: catat waktu baca. Mengembalikan waktu baca yang berlaku ('' bila tidak dicatat). */
    public function baca($f3, $params) {
        $this->izinkan(true);
        $poId = $this->idOrder($params);
        $po = $this->ambilOrder($poId);
        if (!$po) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order tidak ditemukan atau Surat Penawarannya belum DEAL.'], 404);
        }
        if (in_array((string) $this->getUserRole(), ['humas', 'admin_kontrak'], true)) { $this->catatDibuka($poId); }
        $waktu = '';
        try {
            $r = $this->ambilOrder($poId);
            $waktu = $r ? $this->bacaValid($r) : '';
        } catch (\Throwable $e) {
            $waktu = '';
        }
        $this->keluarkanJson(['ok' => true, 'waktu' => $waktu]);
    }

    /** Baris order (SELECT sqlOrderPks) yang berhak punya PKS, atau null. */
    protected function ambilOrder($orderId) {
        if ($orderId <= 0) { return null; }
        try {
            $rows = $this->db->exec($this->sqlOrderPks() . " AND o.id = ? LIMIT 1", [1 => $orderId]);
        } catch (\Exception $e) {
            return null;
        }
        return !empty($rows) ? $rows[0] : null;
    }

    protected function ambilKontrak($orderId) {
        try {
            self::pastikanSkema($this->db);
            $rows = $this->db->exec("SELECT * FROM pks_kontrak WHERE order_id = ? ORDER BY (status = 'selesai') DESC, id DESC LIMIT 1", [1 => (int) $orderId]);
        } catch (\Exception $e) {
            return null;
        }
        return !empty($rows) ? $rows[0] : null;
    }

    /**
     * Id order dari parameter rute. Rute baru /pks/o/@id/... membawa id ORDER. Rute lama /pks/@id/... membawa id PO (dipakai tautan di halaman PO):
     * id PO itu diubah ke id order-nya. 0 bila tidak ditemukan.
     */
    protected function idOrder($params) {
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        if ($id <= 0) { return 0; }
        if (strpos((string) $this->f3->get('PATH'), '/pks/o/') === 0) { return $id; }
        try {
            $r = $this->db->exec("SELECT order_id FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => $id]);
            return !empty($r) ? (int) $r[0]['order_id'] : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Penawaran sebuah order baru saja DEAL -> Humas diberi tahu bahwa PKS-nya siap dibuat (lonceng + push). Hanya divisi Selulosa / Lingkungan.
     * Dipanggil dari SuratPenawaran::updateResponKlien. Pelengkap: gagal tidak boleh menggagalkan perubahan status penawaran.
     */
    public static function kabariHumasDeal($db, $orderId) {
        try {
            $o = $db->exec("SELECT o.id, o.jenis_layanan_opti, o.nomor_order, o.nomor_permintaan, c.nmcustomer, c.pt_cv
                              FROM order_layanan o JOIN tb_customer c ON c.id_customer = o.id_customer WHERE o.id = ? LIMIT 1", [1 => (int) $orderId]);
            if (empty($o)) { return; }
            $o = $o[0];
            if (!in_array((string) $o['jenis_layanan_opti'], ['selulosa', 'lingkungan'], true)) { return; }
            $bersih = trim((string) preg_replace('/^((PT|CV|UD)\.?\s+)+/i', '', (string) $o['nmcustomer']));
            $badan = trim((string) $o['pt_cv']);
            $mitra = ($badan !== '') ? $badan . ' ' . $bersih : $bersih;
            $no = trim((string) $o['nomor_order']) !== '' ? $o['nomor_order'] : (trim((string) $o['nomor_permintaan']) !== '' ? $o['nomor_permintaan'] : ('#' . $o['id']));
            $judul = 'PKS Baru Siap Dibuat';
            $pesan = 'Penawaran Order ' . $no . ' (' . $mitra . ') sudah DEAL. PKS siap dibuat.';
            \NotificationService::send($db, [
                'order_id'        => (int) $orderId,
                'target_role'     => 'humas',
                'target_layanan'  => 'semua',
                'judul'           => $judul,
                'pesan'           => $pesan,
                'tipe'            => 'primary',
                'icon'            => 'bi-file-earmark-ruled',
                'link_url'        => '/pks?tab=tindakan',
                'created_by'      => isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
                'created_by_name' => isset($_SESSION['nama_lengkap']) ? (string) $_SESSION['nama_lengkap'] : 'Tim Mitra',
            ]);
            \PoReviewController::kabari($db, \PksMitraController::idPeran($db, ['humas']), $judul, $pesan, '/pks?tab=tindakan', false);
        } catch (\Throwable $e) {
            error_log('[PKS] kabariHumasDeal gagal: ' . $e->getMessage());
        }
    }

    /**
     * Skema PKS per order: kolom pks_kontrak.order_id (po_id boleh kosong, karena PKS dibuat sebelum PO), isi order_id dari PO untuk PKS lama,
     * dan tabel penanda "dibuka Humas" per order. Dijalankan otomatis (sekali per permintaan), tidak perlu SQL manual.
     */
    /**
     * Apakah kolom pks_kontrak.jangka_hari sudah ada. Hanya MEMERIKSA (tidak membuat kolom): kolomnya dibuat dengan SQL yang dijalankan manual.
     * Kolom belum ada = jangka waktu tidak disimpan dan Pasal 3 memakai selisih tanggal, jadi simpan tetap berjalan.
     *   ALTER TABLE pks_kontrak ADD COLUMN `jangka_hari` VARCHAR(4) NOT NULL DEFAULT '';
     */
    public static function adaKolomJangka($db) {
        static $ada = null;
        if ($ada !== null) { return $ada; }
        $ada = false;
        try {
            $r = $db->exec("SHOW COLUMNS FROM pks_kontrak LIKE 'jangka_hari'");
            $ada = !empty($r);
        } catch (\Throwable $e) {
            error_log('[PKS] cek kolom jangka_hari gagal: ' . $e->getMessage());
        }
        return $ada;
    }

    /** Kolom pks_kontrak.posisi (posisi BBSPJIS: kedua | pertama). Dibuat otomatis sekali, PKS lama tetap 'kedua'. */
    public static function pastikanKolomPosisi($db) {
        static $ada = null;
        if ($ada !== null) { return $ada; }
        $ada = false;
        try {
            $r = $db->exec("SHOW COLUMNS FROM pks_kontrak LIKE 'posisi'");
            if (empty($r)) { $db->exec("ALTER TABLE pks_kontrak ADD COLUMN `posisi` VARCHAR(10) NOT NULL DEFAULT 'kedua'"); }
            $ada = true;
        } catch (\Throwable $e) {
            error_log('[PKS] kolom posisi gagal dibuat: ' . $e->getMessage());
        }
        return $ada;
    }

    public static function pastikanSkema($db) {
        static $siap = null;
        if ($siap !== null) { return $siap; }
        $siap = false;
        try {
            $kol = [];
            foreach ((array) $db->exec('SHOW COLUMNS FROM pks_kontrak') as $c) { $kol[$c['Field']] = $c; }
            if (!isset($kol['order_id'])) {
                $db->exec('ALTER TABLE pks_kontrak ADD COLUMN `order_id` INT UNSIGNED NULL AFTER `po_id`');
                try { $db->exec('ALTER TABLE pks_kontrak ADD KEY `idx_pks_order` (`order_id`)'); } catch (\Throwable $e) {}
            }
            if (isset($kol['po_id']) && strtoupper((string) $kol['po_id']['Null']) === 'NO') {
                $db->exec('ALTER TABLE pks_kontrak MODIFY `po_id` INT UNSIGNED NULL');
            }
            $perlu = $db->exec('SELECT 1 AS x FROM pks_kontrak WHERE order_id IS NULL AND po_id IS NOT NULL LIMIT 1');
            if (!empty($perlu)) {
                $db->exec('UPDATE pks_kontrak k JOIN po_kegiatan p ON p.id = k.po_id SET k.order_id = p.order_id, k.updated_at = k.updated_at WHERE k.order_id IS NULL AND k.po_id IS NOT NULL');
            }
            $db->exec("CREATE TABLE IF NOT EXISTS `pks_dibaca` (
                `order_id` INT UNSIGNED NOT NULL,
                `dibaca_at` DATETIME NOT NULL,
                `dibaca_oleh_nama` VARCHAR(150) NOT NULL DEFAULT '',
                PRIMARY KEY (`order_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            self::pastikanKolomPosisi($db);
            $siap = true;
        } catch (\Throwable $e) {
            error_log('[PKS] pastikanSkema gagal: ' . $e->getMessage());
        }
        return $siap;
    }

    protected function pilihJudul(array $r) {
        $j = trim((string) $r['po_judul']);
        return $j !== '' ? $j : trim((string) $r['order_judul']);
    }

    protected function pilihBiaya(array $r) {
        $b = !empty($r['nominal_penawaran']) ? (float) $r['nominal_penawaran'] : (float) $r['estimasi_biaya'];
        return (int) round($b);
    }

    /**
     * Ruang lingkup dari proposal order (opti_proposal_riset, proposal terbaru), sama dengan sumber ruang lingkup di form PO.
     * Dibaca dalam query terpisah: kalau tabel/kolomnya belum ada di database, hasilnya kosong dan form PKS tetap terbuka.
     */
    protected function ruangLingkupProposal($orderId) {
        if ($orderId <= 0) { return ''; }
        try {
            $r = $this->db->exec("SELECT ruang_lingkup FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1", [1 => $orderId]);
        } catch (\Throwable $e) {
            return '';
        }
        return !empty($r) ? trim((string) ($r[0]['ruang_lingkup'] ?? '')) : '';
    }

    /** Nilai yang diambil dari PO/database (isian "biru" di form). */
    protected function susunDefault(array $po, array $pejabat = [], $uidPembuat = 0) {
        $cust = [];
        try {
            $rows = $this->db->exec(
                "SELECT nmcustomer, pt_cv, alamatcustomer, alamatcustomer_baru, contactperson, contactperson_opti, nama_pribadi,
                        notelpcustomer, nohpcontactperson, nohpcontactperson_opti, emailcustomer, emailcustomer_sertifikasi
                 FROM tb_customer WHERE id_customer = ? LIMIT 1",
                [1 => (int) $po['id_customer']]
            );
            if (!empty($rows)) { $cust = $rows[0]; }
        } catch (\Exception $e) {
            // dibiarkan kosong: form tetap terbuka, isian diisi manual
        }

        // Prioritas 1: alamat khusus order (order_layanan.alamat_klien); Prioritas 2: alamatcustomer_baru / alamatcustomer
        $alamatOrder = '';
        if (!empty($po['order_id'])) {
            try {
                $oRows = $this->db->exec("SELECT alamat_klien FROM order_layanan WHERE id = ? LIMIT 1", [1 => (int) $po['order_id']]);
                if (!empty($oRows)) {
                    $alamatOrder = trim((string) ($oRows[0]['alamat_klien'] ?? ''));
                }
            } catch (\Throwable $eOrdAlmt) {}
        }
        $alamat = $alamatOrder !== ''
            ? $alamatOrder
            : trim((string) (!empty($cust['alamatcustomer_baru']) ? $cust['alamatcustomer_baru'] : (isset($cust['alamatcustomer']) ? $cust['alamatcustomer'] : '')));

        $hasil = self::TETAP + [
            'perusahaan'       => $this->formatMitra(isset($cust['nmcustomer']) ? $cust['nmcustomer'] : $po['nmcustomer'], isset($cust['pt_cv']) ? $cust['pt_cv'] : $po['pt_cv']),
            'alamatPerusahaan' => $alamat,
            'alamatNotif'      => $alamat,
            'judul'            => $this->pilihJudul($po),
            'ruangLingkup'     => $this->ekstrakRuangLingkup($this->ruangLingkupProposal((int) ($po['order_id'] ?? 0))),   // dari proposal order (sama seperti pembuatan PO); kosong bila proposal belum punya ruang lingkup
            'mulai'            => $this->tanggalValid(substr((string) ($po['jadwal_mulai'] ?? ''), 0, 10)),   // dari PO bila sudah ada, kalau tidak diisi Humas
            'selesai'          => $this->tanggalValid(substr((string) ($po['jadwal_selesai'] ?? ''), 0, 10)),
            'biaya'            => $this->pilihBiaya($po),
            'upNama'           => $this->pertama($cust, ['contactperson_opti', 'contactperson', 'nama_pribadi']),
            'telepon'          => preg_replace('/\D+/', '', (string) $this->pertama($cust, ['nohpcontactperson_opti', 'nohpcontactperson', 'notelpcustomer'])),
            'email'            => $this->pertama($cust, ['emailcustomer', 'emailcustomer_sertifikasi']),
        ];

        // Kepala (Pihak Kedua): dari master penandatangan; kalau tidak ada yang cocok dibiarkan kosong (wajib dipilih di form)
        $kepala = $this->pilihKepala($pejabat);
        $hasil['kepalaNama']    = $kepala['nama'];
        $hasil['kepalaJabatan'] = $kepala['jabatan'];

        // UP Pihak Kedua: nama dan nomor HP pembuat kontrak (jabatan, telepon kantor, email tetap, bisa diubah di form)
        $pembuat = $this->dataPembuat((int) $uidPembuat);
        if ($pembuat['nama'] !== '') { $hasil['kedUpNama'] = $pembuat['nama']; }
        if ($pembuat['wa'] !== '')   { $hasil['kedWa'] = $pembuat['wa']; }

        return $hasil;
    }

    /**
     * Pejabat dari master penandatangan (mst_penandatangan_lhu di database sekretariat), HANYA yang showhide = 'show'.
     * Kosong kalau master tidak terbaca / tidak ada yang 'show' -> form meminta Kepala diisi manual.
     * @return array<int, array{id:int, nama:string, jabatan:string}>
     */
    protected function daftarPejabat() {
        try {
            $sumber = $this->dbSekretariat ?: $this->db;
            $rows = $sumber->exec("SELECT id_penandatangan, jabatan, nama, nip FROM mst_penandatangan_lhu WHERE showhide = 'show' ORDER BY id_penandatangan DESC");
        } catch (\Throwable $e) {
            return [];
        }
        $hasil = [];
        $lihat = [];
        foreach ($rows as $r) {
            $nama = trim(preg_replace('/\s+/', ' ', strip_tags((string) $r['nama'])));
            $jab = preg_replace('~<br\s*/?>~i', ' ', str_ireplace('&nbsp;', ' ', (string) $r['jabatan']));
            $jab = trim(preg_replace('/\s+/', ' ', strip_tags($jab)), " \t\n\r\0\x0B,");
            $jab = trim(preg_replace('/^a\.?\s?n\.?\s+/i', '', $jab));   // buang "a.n."
            if ($nama === '' || $jab === '') { continue; }
            $kunci = strtolower($nama . '|' . $jab);
            if (isset($lihat[$kunci])) { continue; }
            $lihat[$kunci] = true;
            $hasil[] = ['id' => (int) $r['id_penandatangan'], 'nama' => $nama, 'jabatan' => $jab, 'nip' => trim((string) (isset($r['nip']) ? $r['nip'] : ''))];
        }
        return $hasil;
    }

    /** Kepala balai dari daftar pejabat ("Kepala", boleh berawalan Plh./Plt.). Yang terbaru dipilih; tidak ada -> kosong. */
    protected function pilihKepala(array $pejabat) {
        foreach ($pejabat as $p) {
            if (preg_match('/^(?:p\.?l\.?[ht]\.?\s*)?kepala(?:\s+balai.*)?$/i', $p['jabatan'])) {
                return ['nama' => $p['nama'], 'jabatan' => $p['jabatan']];
            }
        }
        return ['nama' => '', 'jabatan' => ''];
    }

    /** Nama dan nomor HP (format 08xx) akun pembuat kontrak. */
    protected function dataPembuat($uid) {
        $hasil = ['nama' => '', 'wa' => ''];
        if ($uid > 0) {
            try {
                $sumber = $this->dbSekretariat ?: $this->db;
                $r = $sumber->exec('SELECT nama_user, no_hp FROM tb_arsipuser WHERE id_user = ? LIMIT 1', [1 => $uid]);
                if (!empty($r)) {
                    $hasil['nama'] = trim((string) $r[0]['nama_user']);
                    $hp = preg_replace('/\D+/', '', (string) $r[0]['no_hp']);
                    if ($hp !== '') {
                        if (substr($hp, 0, 2) === '62') { $hp = '0' . substr($hp, 2); }
                        elseif ($hp[0] === '8') { $hp = '0' . $hp; }
                        $hasil['wa'] = $hp;
                    }
                }
            } catch (\Throwable $e) {
            }
        }
        if ($hasil['nama'] === '' && $uid === (int) $this->getUserId()) {
            $hasil['nama'] = trim((string) (isset($_SESSION['nama_user']) ? $_SESSION['nama_user'] : ''));
        }
        return $hasil;
    }

    /** Nomor HP -> format 08xx ('' kalau kosong). */
    protected function normalHp($hp) {
        $hp = preg_replace('/\D+/', '', (string) $hp);
        if ($hp === '') { return ''; }
        if (substr($hp, 0, 2) === '62') { return '0' . substr($hp, 2); }
        if ($hp[0] === '8') { return '0' . $hp; }
        return $hp;
    }

    /** Anggota Tim Humas (akun aktif berperan humas di tb_arsipuser / opti_user_map) untuk pilihan UP Pihak Kedua. */
    protected function daftarHumas() {
        $hasil = [];
        $sql = "SELECT DISTINCT u.id_user, u.nama_user, u.no_hp
                  FROM tb_arsipuser u
                  LEFT JOIN opti_user_map m ON m.id_user = u.id_user AND m.status_tampil = 'show' AND (m.is_active = 1 OR m.is_active = '1')
                 WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                   AND (u.si_opti = 'humas' OR m.role = 'humas')
                 ORDER BY u.nama_user ASC";
        try {
            $baris = $this->db->exec($sql);
        } catch (\Throwable $e) {
            try {
                $sumber = $this->dbSekretariat ?: $this->db;
                $baris = $sumber->exec("SELECT id_user, nama_user, no_hp FROM tb_arsipuser WHERE si_opti = 'humas' AND (status = 1 OR status = '1' OR status = 'aktif') ORDER BY nama_user ASC");
            } catch (\Throwable $e2) {
                return [];
            }
        }
        $sudah = [];
        foreach ((array) $baris as $r) {
            $nama = trim((string) $r['nama_user']);
            if ($nama === '' || isset($sudah[$nama])) { continue; }
            $sudah[$nama] = true;
            $hasil[] = ['id' => (int) $r['id_user'], 'nama' => $nama, 'wa' => $this->normalHp($r['no_hp'])];
        }
        return $hasil;
    }

    /** Isian manual dimulai kosong; sisanya salinan nilai dari PO. */
    protected function nilaiAwal(array $db) {
        return $db + [
            'nomorUrut' => '', 'nomorPihakPertama' => '', 'tanggal' => date('Y-m-d'),
            'ttdNama' => '', 'ttdJabatan' => '', 'sampel' => false, 'upJabatan' => '', 'whatsapp' => '', 'posisi' => 'kedua', 'jangka' => '',
        ];
    }

    protected function pertama(array $baris, array $kunci) {
        foreach ($kunci as $k) {
            if (isset($baris[$k]) && trim((string) $baris[$k]) !== '' && trim((string) $baris[$k]) !== '-') {
                return trim((string) $baris[$k]);
            }
        }
        return '';
    }

    /**
     * po_kegiatan.ruang_lingkup: JSON {deskripsi, items} (atau teks biasa) -> satu poin per baris.
     * Penanda di awal baris dibuang, tetapi tingkatnya dipertahankan: "1." = poin bernomor, "a." = sub-poin huruf, "-" / bullet = sub-poin bullet.
     * Hasil: teks biasa bila semua poin bernomor, atau HTML sederhana (<div data-t="a|b">) bila ada sub-poin.
     */
    protected function ekstrakRuangLingkup($mentah) {
        $rl = json_decode((string) $mentah, true);
        if (!is_array($rl)) {
            $rl = ['deskripsi' => (string) $mentah, 'items' => []];
        }
        if (isset($rl[0])) {
            $rl = ['deskripsi' => '', 'items' => $rl];
        }

        $baris = [];   // [teks, jenis]
        $adaSub = false;
        $deskripsi = isset($rl['deskripsi']) ? (string) $rl['deskripsi'] : '';
        foreach (preg_split('/\R/u', $deskripsi) as $b) {
            $b = trim($b);
            $tp = 'n';
            if (preg_match('/^(\d+\.|\d+\)|[a-z]\.|[a-z]\)|[A-Z]\.|[-\x{2022}])\s*/u', $b, $mm)) {
                $m0 = mb_substr($mm[1], 0, 1, 'UTF-8');
                if (preg_match('/^[a-z]$/', $m0) || preg_match('/^\d+\)$/', $mm[1])) { $tp = 'a'; }
                elseif ($m0 === '-' || $m0 === "\u{2022}") { $tp = 'b'; }
                $b = trim((string) preg_replace('/^(\d+\.|\d+\)|[a-zA-Z]\.|[a-z]\)|[-\x{2022}])\s*/u', '', $b));
            }
            if ($b !== '') { $baris[] = [$b, $tp]; if ($tp !== 'n') { $adaSub = true; } }
        }
        $items = isset($rl['items']) ? (array) $rl['items'] : [];
        foreach ($items as $it) {
            if (is_array($it)) {
                $t = '';
                foreach (['nama', 'uraian', 'teks', 'kegiatan'] as $kunci) {
                    if (isset($it[$kunci]) && trim((string) $it[$kunci]) !== '') { $t = trim((string) $it[$kunci]); break; }
                }
            } else {
                $t = trim((string) $it);
            }
            if ($t !== '') { $baris[] = [$t, 'n']; }
        }
        if (!$adaSub) {
            return implode("\n", array_map(function ($x) { return $x[0]; }, $baris));
        }
        $html = '';
        foreach ($baris as $x) {
            $html .= '<div' . ($x[1] !== 'n' ? ' data-t="' . $x[1] . '"' : '') . '>' . htmlspecialchars($x[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
        }
        return $html;
    }

    /* ============================================================
     * INPUT / DB
     * ============================================================ */

    /** Baca dan bersihkan isian dari POST. Kunci yang tidak dikirim memakai nilai kosong (atau data tetap BBSPJIS). */
    protected function bacaInput($f3) {
        $hasil = [];
        foreach (self::FIELDS as $fid => $def) {
            $mentah = $f3->get('POST.' . $fid);
            if ($mentah === null && isset(self::TETAP[$fid])) { $mentah = self::TETAP[$fid]; }
            $hasil[$fid] = $this->bersihkan($mentah, $def[1], $def[2]);
        }
        $hasil['jangka'] = ltrim((string) $hasil['jangka'], '0');   // angka saja, tanpa nol di depan
        $hasil['nomorUrut'] = $this->urutBersih($hasil['nomorUrut']);   // angka saja, tanpa nol di depan
        $hasil['posisi'] = $hasil['posisi'] === 'pertama' ? 'pertama' : 'kedua';   // hanya dua nilai ini
        return $hasil;
    }

    protected function bersihkan($v, $tipe, $maks) {
        if (is_array($v)) { $v = ''; }
        switch ($tipe) {
            case 'bool':
                return in_array((string) $v, ['1', 'true', 'on', 'ya'], true);
            case 'uang':
                $n = (float) preg_replace('/[^0-9]/', '', (string) $v);
                return (int) min($n, 999999999999);
            case 'tgl':
                return $this->tanggalValid(trim((string) $v));
            case 'angka':
                return substr((string) preg_replace('/\D+/', '', (string) $v), 0, (int) $maks);
            case 'rich':
                // teks berformat dari editor (teks biasa, atau HTML sederhana b/i/u per baris): dibersihkan ke bentuk baku
                $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $v);
                return \PksDocx::kanonik((string) $s, $maks);
            case 'area':
                $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $v);
                $s = str_replace(["\r\n", "\r"], "\n", (string) $s);
                $s = implode("\n", array_map('trim', explode("\n", (string) $s)));
                return mb_substr(trim((string) $s), 0, $maks, 'UTF-8');
            default:
                $s = preg_replace('/[\x00-\x1F]/u', ' ', (string) $v);
                $s = trim((string) preg_replace('/\s+/u', ' ', (string) $s));
                return mb_substr($s, 0, $maks, 'UTF-8');
        }
    }

    /**
     * Hari libur untuk kalender di form: [[Y-m-d, nama, 'n'|'c'], ...].
     * Tanggalnya dari tabel tb_tanggal_libur (database sil2020), tabel yang sama dengan jadwal PO, jadi kalender selalu sesuai jadwal di sana.
     * Nama libur dibaca dari kolom keterangan tabel itu kalau ada; kalau tidak ada, dilengkapi dari storage/hari_libur.json (cocok per tanggal),
     * dan kalau tidak ada juga, ditulis "Hari libur". Tabel tidak bisa dibaca = seluruh daftar dari storage/hari_libur.json. File tidak ada = tanpa penanda (Minggu tetap merah).
     */
    protected function daftarLibur() {
        $berkas = $this->liburDariBerkas();
        $peta = [];
        foreach ($berkas as $b) { $peta[$b[0]] = $b; }
        try {
            $rows = $this->db->exec('SELECT * FROM tb_tanggal_libur ORDER BY tanggal_libur');
        } catch (\Throwable $e) {
            return $berkas;
        }
        if (!is_array($rows)) { return $berkas; }
        $hasil = [];
        foreach ($rows as $r) {
            if (!is_array($r) || count($hasil) >= 3000) { continue; }
            $r = array_change_key_case($r, CASE_LOWER);
            $mentah = trim((string) ($r['tanggal_libur'] ?? ''));
            $t = ($mentah === '' || strpos($mentah, '0000') === 0) ? false : strtotime($mentah);
            if (!$t) { continue; }
            $tgl = date('Y-m-d', $t);
            if (isset($hasil[$tgl])) { continue; }
            $nama = '';
            foreach (['keterangan', 'nama_libur', 'nama_hari_libur', 'nama', 'uraian', 'deskripsi', 'ket', 'judul', 'hari_libur'] as $k) {
                if (isset($r[$k]) && trim((string) $r[$k]) !== '') { $nama = mb_substr(trim((string) $r[$k]), 0, 100); break; }
            }
            $cuti = false;
            foreach (['jenis', 'tipe', 'kategori', 'jenis_libur', 'tipe_libur'] as $k) {
                if (isset($r[$k]) && stripos((string) $r[$k], 'cuti') !== false) { $cuti = true; }
            }
            if ($nama === '' && isset($peta[$tgl])) { $nama = $peta[$tgl][1]; if ($peta[$tgl][2] === 'c') { $cuti = true; } }
            if ($nama === '') { $nama = 'Hari libur'; }
            if (stripos($nama, 'cuti bersama') === 0) { $cuti = true; }
            $hasil[$tgl] = [$tgl, $nama, $cuti ? 'c' : 'n'];
        }
        return array_values($hasil);
    }

    /** Daftar libur dari storage/hari_libur.json (cadangan / pelengkap nama): [[Y-m-d, nama, 'n'|'c'], ...]. Kosong bila file tidak ada atau rusak. */
    protected function liburDariBerkas() {
        $berkas = dirname(__DIR__, 2) . '/storage/hari_libur.json';
        if (!is_file($berkas)) { return []; }
        try {
            $j = json_decode((string) file_get_contents($berkas), true);
        } catch (\Throwable $e) {
            return [];
        }
        $hasil = [];
        foreach ((is_array($j) && isset($j['libur']) && is_array($j['libur'])) ? $j['libur'] : [] as $b) {
            if (!is_array($b) || count($b) < 2 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $b[0])) { continue; }
            $hasil[] = [(string) $b[0], mb_substr(trim((string) $b[1]), 0, 100), (isset($b[2]) && $b[2] === 'c') ? 'c' : 'n'];
        }
        return $hasil;
    }

    /**
     * Durasi pelaksanaan pada proposal order (opti_proposal_riset.durasi_kegiatan), mis. "30 Hari Kerja". '' bila proposal / kolomnya belum ada.
     * Hanya ditampilkan sebagai keterangan di Pasal 3 supaya Humas bisa menghitung sendiri jangka waktunya; tidak mengisi atau mengubah tanggal.
     */
    protected function durasiProposal($orderId) {
        if ($orderId <= 0) { return ''; }
        try {
            $r = $this->db->exec("SELECT durasi_kegiatan FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1", [1 => $orderId]);
        } catch (\Throwable $e) {
            return '';
        }
        $s = !empty($r) ? trim((string) ($r[0]['durasi_kegiatan'] ?? '')) : '';
        if ($s === '') { return ''; }
        if (preg_match('/^(\d+)/', $s, $m)) {
            $satuan = stripos($s, 'tahun') !== false ? 'Tahun' : (stripos($s, 'bulan') !== false ? 'Bulan' : 'Hari Kerja');
            return (int) $m[1] . ' ' . $satuan;
        }
        return mb_substr($s, 0, 60);
    }

    /**
     * Tanggal sampel diterima, Y-m-d ('' bila belum ada). Sumbernya sama dengan kartu "Data Sampel" di Detail Order (Prasyarat Aktifasi SPM):
     * tanggal_spm_draft (sampel sudah dicatat tetapi SPM belum diaktifkan), lalu tanggal_terima_sampel, lalu tanggal_spm_mulai.
     * Kalau titik awal SPM-nya Kick-off / TTD PKS, tanggal draf dan tanggal mulai SPM bukan tanggal sampel, jadi hanya tanggal_terima_sampel yang dipakai.
     */
    protected function tanggalSampelDiterima($orderId) {
        if ($orderId <= 0) { return ''; }
        try {
            $r = $this->db->exec("SELECT * FROM order_layanan WHERE id = ? LIMIT 1", [1 => $orderId]);
        } catch (\Throwable $e) {
            return '';
        }
        if (empty($r)) { return ''; }
        $o = $r[0];
        $tipe = trim((string) ($o['spm_trigger_tipe'] ?? ''));
        $urut = in_array($tipe, ['kick_off', 'tanda_tangan_pks'], true)
            ? ['tanggal_terima_sampel']
            : ['tanggal_spm_draft', 'tanggal_terima_sampel', 'tanggal_spm_mulai'];
        foreach ($urut as $kol) {
            $v = $this->tanggalValid(substr(trim((string) ($o[$kol] ?? '')), 0, 10));
            if ($v !== '' && strpos($v, '0000') !== 0) { return $v; }
        }
        return '';
    }

    protected function tanggalValid($s) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $s, $m)) { return ''; }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? (string) $s : '';
    }

    protected function keNilaiDb($v, $tipe) {
        switch ($tipe) {
            case 'bool': return $v ? 1 : 0;
            case 'uang': return (int) $v;
            case 'tgl':  return $v === '' ? null : $v;
            default:     return (string) $v;
        }
    }

    /** Baris DB -> nilai berkunci sama dengan form. */
    protected function dariBaris(array $k) {
        $vals = [];
        foreach (self::FIELDS as $fid => $def) {
            $v = isset($k[$def[0]]) ? $k[$def[0]] : null;
            switch ($def[1]) {
                case 'bool': $vals[$fid] = !empty($v); break;
                case 'uang': $vals[$fid] = (int) round((float) $v); break;
                case 'tgl':  $vals[$fid] = $v ? substr((string) $v, 0, 10) : ''; break;
                case 'angka': $vals[$fid] = (string) preg_replace('/\D+/', '', (string) $v); break;
                default:     $vals[$fid] = (string) $v;
            }
        }
        $vals['posisi'] = (isset($vals['posisi']) && $vals['posisi'] === 'pertama') ? 'pertama' : 'kedua';   // kolom belum ada / kosong = bawaan Pihak Kedua
        return $vals;
    }

    protected function kosong($v, $tipe) {
        if ($tipe === 'uang') { return !((int) $v > 0); }
        if ($tipe === 'bool') { return false; }
        return trim((string) $v) === '';
    }

    /* ============================================================
     * LOGO
     * ============================================================ */

    protected function dirLogo() {
        return dirname(__DIR__, 2) . '/storage/pks_logo';
    }

    protected function pathTemplate($divisi = '', $pertama = false) {
        $d = strtolower(trim((string) $divisi));
        $berkas = isset(self::TEMPLATE[$d]) ? self::TEMPLATE[$d] : self::TEMPLATE_DEFAULT;
        $dir = dirname(__DIR__, 2) . '/storage/templates/';
        if ($pertama) {
            $bp = isset(self::TEMPLATE_PERTAMA[$d]) ? self::TEMPLATE_PERTAMA[$d] : self::TEMPLATE_PERTAMA_DEFAULT;
            if (!is_file($dir . $bp)) { throw new \RuntimeException('Template PKS untuk posisi Pihak Pertama belum ada: storage/templates/' . $bp); }
            return $dir . $bp;
        }
        return $dir . $berkas;
    }

    /** Divisi sebuah order (untuk memilih template). */
    protected function divisiPo($orderId) {
        try {
            $r = $this->db->exec("SELECT jenis_layanan_opti FROM order_layanan WHERE id = ? LIMIT 1", [1 => (int) $orderId]);
            return !empty($r) ? (string) $r[0]['jenis_layanan_opti'] : '';
        } catch (\Exception $e) {
            return '';
        }
    }

    /** Validasi + simpan logo. Input PNG/JPG, disimpan selalu sebagai PNG berlatar putih. */
    protected function simpanLogo(array $f) {
        if ((int) $f['error'] !== UPLOAD_ERR_OK) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Logo gagal diunggah (kode ' . (int) $f['error'] . '). Coba file lain.'], 422);
        }
        if ($f['size'] > self::LOGO_MAKS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Ukuran logo maksimal 2 MB.'], 422);
        }
        if (!is_uploaded_file($f['tmp_name'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Berkas logo tidak valid.'], 422);
        }
        $info = @getimagesize($f['tmp_name']);
        if (!$info || ($info[2] !== IMAGETYPE_PNG && $info[2] !== IMAGETYPE_JPEG) || $info[0] < 1 || $info[1] < 1) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Format logo harus PNG atau JPG.'], 422);
        }

        $dir = $this->dirLogo();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Folder penyimpanan logo tidak bisa dibuat: ' . $dir], 500);
        }

        // Selalu simpan sebagai PNG dengan latar putih (transparan diratakan), sama seperti di PDF.
        $nama = bin2hex(random_bytes(16)) . '.png';
        $tujuan = $dir . '/' . $nama;
        if ($this->ratakanKePng($f['tmp_name'], $info[2], $tujuan)) {
            return ['file' => $nama, 'mime' => 'image/png'];
        }

        // GD tidak tersedia / gagal: simpan apa adanya (browser sudah mengirim PNG hasil konversi).
        $ext = ($info[2] === IMAGETYPE_PNG) ? 'png' : 'jpg';
        $nama = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $nama)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Logo gagal disimpan di server.'], 500);
        }
        return ['file' => $nama, 'mime' => ($ext === 'png') ? 'image/png' : 'image/jpeg'];
    }

    /**
     * POST /pks/@id/logo-link -- ambil gambar logo dari sebuah link (https://...) supaya Humas tidak perlu mengunduh dan mengunggah manual.
     * Server yang mengunduh (browser sering terblokir aturan CORS), lalu mengirim gambarnya apa adanya ke form. Form memprosesnya persis seperti
     * unggahan biasa (latar jadi putih, ruang kosong dipotong) dan baru disimpan saat tombol Simpan draft / Selesai ditekan.
     * Pengamanan: hanya http/https port 80/443, alamat internal / localhost ditolak (juga setelah pengalihan), maksimal 2 MB, isinya harus gambar sungguhan.
     */
    public function logoLink($f3, $params) {
        $this->izinkan(true);
        if (!$this->ambilOrder($this->idOrder($params))) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order tidak ditemukan atau Surat Penawarannya belum DEAL.'], 404);
        }
        $url = isset($_POST['url']) ? trim((string) $_POST['url']) : '';
        $h = $this->unduhGambarDariLink($url);
        if (isset($h['galat'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => $h['galat']], 422);
        }
        http_response_code(200);
        header('Content-Type: ' . $h['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('Content-Length: ' . strlen($h['data']));
        echo $h['data'];
        exit;
    }

    /** @return array ['data'=>bytes, 'mime'=>...] atau ['galat'=>pesan] */
    protected function unduhGambarDariLink($url) {
        if ($url === '') { return ['galat' => 'Tempel dulu link gambar logonya.']; }
        if (strlen($url) > 2000) { return ['galat' => 'Link terlalu panjang.']; }
        if (!preg_match('~^[a-z][a-z0-9+.\-]*://~i', $url)) { $url = 'https://' . $url; }
        if (!function_exists('curl_init')) { return ['galat' => 'Ambil dari link belum aktif di server ini (ekstensi cURL PHP belum menyala). Unggah file logonya saja.']; }

        $r = null;
        for ($alih = 0; $alih <= 3; $alih++) {
            $p = @parse_url($url);
            $skema = strtolower((string) (isset($p['scheme']) ? $p['scheme'] : ''));
            $host = strtolower((string) (isset($p['host']) ? $p['host'] : ''));
            if (!in_array($skema, ['http', 'https'], true) || $host === '' || isset($p['user']) || isset($p['pass'])) {
                return ['galat' => 'Link harus diawali http:// atau https:// dan berisi alamat gambar.'];
            }
            $port = isset($p['port']) ? (int) $p['port'] : ($skema === 'https' ? 443 : 80);
            if ($port !== 80 && $port !== 443) { return ['galat' => 'Link dengan port khusus tidak diizinkan.']; }
            $ip = $this->ipPublik($host);
            if ($ip === '') { return ['galat' => 'Alamat link tidak bisa dijangkau. Cek ejaan link-nya (alamat internal / localhost tidak diizinkan).']; }

            $r = $this->ambilUrlGambar($url, $host, $port, $ip, true);
            if ($r['err'] === 60 || $r['err'] === 77 || $r['err'] === 58 || $r['err'] === 35) {
                // sertifikat SSL tidak bisa diperiksa (umum di Windows tanpa CA bundle). Isinya gambar publik tanpa data rahasia, jadi coba lagi tanpa pemeriksaan.
                $r = $this->ambilUrlGambar($url, $host, $port, $ip, false);
            }
            if ($r['kode'] >= 300 && $r['kode'] < 400 && $r['lokasi'] !== '') {
                $url = $this->urlGabung($url, $r['lokasi']);
                continue;
            }
            break;
        }
        if ($r === null) { return ['galat' => 'Link tidak bisa dibuka.']; }
        if ($r['kode'] >= 300 && $r['kode'] < 400) { return ['galat' => 'Link dialihkan terlalu banyak kali. Pakai alamat gambar langsungnya.']; }
        if ($r['terlalu']) { return ['galat' => 'Ukuran gambar dari link ini lebih dari 2 MB. Pilih gambar yang lebih kecil.']; }
        if ($r['err'] !== 0) { return ['galat' => 'Link tidak bisa dibuka (' . ($r['err'] === 28 ? 'terlalu lama merespons' : 'gagal tersambung') . '). Coba lagi atau unggah file logonya.']; }
        if ($r['kode'] >= 400) { return ['galat' => 'Link tidak bisa dibuka (kode ' . $r['kode'] . '). Pastikan link bisa dibuka tanpa login.']; }

        $data = $r['data'];
        $info = ($data !== '') ? @getimagesizefromstring($data) : false;
        $webp = defined('IMAGETYPE_WEBP') ? IMAGETYPE_WEBP : -1;
        $peta = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_GIF => 'image/gif', $webp => 'image/webp'];
        if (!$info || !isset($peta[$info[2]]) || $info[0] < 1 || $info[1] < 1) {
            $awal = strtolower(substr($data, 0, 600));
            if (strpos($awal, '<svg') !== false) { return ['galat' => 'Format SVG belum didukung. Pakai logo PNG, JPG, atau WEBP.']; }
            if (strpos($awal, '<html') !== false || strpos($awal, '<!doctype') !== false) {
                return ['galat' => 'Link ini halaman web, bukan alamat gambar. Klik kanan logonya di website, pilih "Salin alamat gambar", lalu tempel di sini.'];
            }
            return ['galat' => 'Isi link bukan gambar PNG, JPG, atau WEBP.'];
        }
        if ($info[0] > 8000 || $info[1] > 8000) { return ['galat' => 'Dimensi gambar terlalu besar (maksimal 8000 piksel). Pilih gambar yang lebih kecil.']; }
        return ['data' => $data, 'mime' => $peta[$info[2]]];
    }

    /** IPv4 publik untuk host ('' bila host tidak valid / memuat alamat privat atau khusus / tidak ketemu). Dipakai untuk mengunci koneksi ke IP yang sudah diperiksa. */
    protected function ipPublik($host) {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $daftar = [$host];
        } else {
            if (!preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $host) || $host === 'localhost') { return ''; }
            $daftar = @gethostbynamel($host);
        }
        if (!$daftar) { return ''; }
        foreach ($daftar as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { return ''; }
        }
        return $daftar[0];
    }

    /** Satu kali unduh (tanpa mengikuti pengalihan). Berhenti begitu melewati batas 2 MB. */
    protected function ambilUrlGambar($url, $host, $port, $ip, $periksaSsl) {
        $data = ''; $lokasi = ''; $terlalu = false;
        $ch = curl_init($url);
        $opsi = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . $ip],
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; SILOPTI-Logo/1.0)',
            CURLOPT_HTTPHEADER     => ['Accept: image/png,image/jpeg,image/webp,image/gif,image/*;q=0.8'],
            CURLOPT_SSL_VERIFYPEER => (bool) $periksaSsl,
            CURLOPT_SSL_VERIFYHOST => $periksaSsl ? 2 : 0,
            CURLOPT_HEADERFUNCTION => function ($c, $baris) use (&$lokasi) {
                if (stripos($baris, 'location:') === 0) { $lokasi = trim(substr($baris, 9)); }
                return strlen($baris);
            },
            CURLOPT_WRITEFUNCTION  => function ($c, $potong) use (&$data, &$terlalu) {
                $data .= $potong;
                if (strlen($data) > self::LOGO_MAKS) { $terlalu = true; return 0; }
                return strlen($potong);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP')) { $opsi[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS; }
        curl_setopt_array($ch, $opsi);
        curl_exec($ch);
        $err = (int) curl_errno($ch);
        $kode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($terlalu) { $err = 0; }   // dihentikan sengaja karena kebesaran
        return ['data' => $data, 'lokasi' => $lokasi, 'terlalu' => $terlalu, 'err' => $err, 'kode' => $kode];
    }

    /** Gabungkan alamat pengalihan (bisa relatif) dengan alamat asal. */
    protected function urlGabung($asal, $lokasi) {
        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $lokasi)) { return $lokasi; }
        $p = parse_url($asal);
        $dasar = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (strpos($lokasi, '//') === 0) { return $p['scheme'] . ':' . $lokasi; }
        if (strpos($lokasi, '/') === 0) { return $dasar . $lokasi; }
        $jalur = isset($p['path']) ? $p['path'] : '/';
        return $dasar . substr($jalur, 0, strrpos($jalur, '/') + 1) . $lokasi;
    }

    /** Konversi gambar ke PNG dengan latar putih memakai GD. false kalau GD tidak ada atau gagal. */
    protected function ratakanKePng($src, $tipe, $tujuan) {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) { return false; }
        $im = ($tipe === IMAGETYPE_PNG && function_exists('imagecreatefrompng')) ? @imagecreatefrompng($src)
            : (($tipe === IMAGETYPE_JPEG && function_exists('imagecreatefromjpeg')) ? @imagecreatefromjpeg($src) : false);
        if (!$im) { return false; }
        $w = imagesx($im); $h = imagesy($im);
        // Kanvas = rasio kotak logo di template Word (6,6 x 2,28 cm); logo rata kiri, tengah vertikal, proporsi tetap.
        $rasio = 2376805 / 821690;
        $cw = $w; $ch = (int) round($w / $rasio);
        if ($ch < $h) { $ch = $h; $cw = (int) round($h * $rasio); }
        $kanvas = imagecreatetruecolor($cw, $ch);
        imagefill($kanvas, 0, 0, imagecolorallocate($kanvas, 255, 255, 255));
        imagealphablending($kanvas, true);
        imagecopy($kanvas, $im, 0, (int) round(($ch - $h) / 2), 0, 0, $w, $h);
        $ok = @imagepng($kanvas, $tujuan, 6);
        imagedestroy($im); imagedestroy($kanvas);
        return $ok && is_file($tujuan) && filesize($tujuan) > 0;
    }

    protected function hapusBerkasLogo($nama) {
        if (!$nama) { return; }
        $p = $this->dirLogo() . '/' . basename((string) $nama);
        if (is_file($p)) { @unlink($p); }
    }

    /* ============================================================
     * PENYUSUNAN DATA DOCX
     * ============================================================ */

    protected function infoTanggal($s) {
        $s = $this->tanggalValid((string) $s);
        if ($s === '') { return null; }
        return \DateTime::createFromFormat('!Y-m-d', $s);
    }

    /** Nomor PKS lengkap yang SUDAH terbit untuk kontrak ini ('' kalau belum / baru draft tanpa nomor). */
    protected function nomorTerbit($k) {
        if (!$k || trim((string) $k['nomor_urut']) === '') { return ''; }
        // terbit = sudah didaftarkan di pks_nomor_urut (id_nomor_urut), atau kontrak lama berstatus selesai; draft berisi urut ketikan belum terbit
        if (empty($k['id_nomor_urut']) && (string) $k['status'] !== 'selesai') { return ''; }
        return (string) $k['nomor_pks'];
    }

    /** Urut dari isian: angka saja, tanpa nol di depan, maksimal 9 digit ('' kalau kosong atau 0). */
    protected function urutBersih($v) {
        $d = ltrim(preg_replace('/\D+/', '', (string) $v), '0');
        return substr($d, 0, 9);
    }

    protected function detailNomor($urut, $bulan, $tahun) {
        return 'B/' . (int) $urut . '/BBSPJIS/HK/' . self::ROMAWI[(int) $bulan] . '/' . (int) $tahun;
    }

    /** Tanggal perjanjian otomatis: tanggal tersimpan kalau nomor sudah terbit (terkunci), kalau belum = hari ini. */
    protected function tanggalOtomatis($k) {
        if ($this->nomorTerbit($k) !== '' && !empty($k['tanggal_perjanjian'])) { return substr((string) $k['tanggal_perjanjian'], 0, 10); }
        return date('Y-m-d');
    }

    /** Lepas nomor yang baru diterbitkan kalau penyimpanan kontrak gagal. */
    protected function lepasNomor($id) {
        try { $this->db->exec('DELETE FROM pks_nomor_urut WHERE id = ?', [1 => (int) $id]); } catch (\Throwable $e) {}
    }

    /**
     * Cari nomor yang bentrok: urut + tahun SAMA (bulan tidak dihitung; urut sama tapi tahun beda = boleh).
     * $kecualiId = baris pks_nomor_urut milik kontrak ini sendiri (tidak dianggap bentrok).
     *
     * @return array|null  ['id', 'detail_nomor', 'nomor_po'] atau null kalau aman
     */
    protected function cariBentrok($urut, $bulan, $tahun, $kecualiId = null) {
        try {
            $r = $this->db->exec(
                'SELECT n.id, n.detail_nomor, (SELECT COALESCE(NULLIF(o.nomor_order, \'\'), NULLIF(o.nomor_permintaan, \'\'), CONCAT(\'#\', o.id)) FROM pks_kontrak k JOIN order_layanan o ON o.id = k.order_id WHERE k.id_nomor_urut = n.id LIMIT 1) AS nomor_po
                   FROM pks_nomor_urut n WHERE n.nomor_urut = ? AND n.tahun = ? AND n.id <> ? LIMIT 1',
                [1 => (int) $urut, 2 => (int) $tahun, 3 => (int) $kecualiId]
            );
        } catch (\Throwable $e) {
            try {   // kolom/tabel PO tidak terbaca: cek tanpa nama PO
                $r = $this->db->exec(
                    'SELECT n.id, n.detail_nomor, NULL AS nomor_po FROM pks_nomor_urut n WHERE n.nomor_urut = ? AND n.tahun = ? AND n.id <> ? LIMIT 1',
                    [1 => (int) $urut, 2 => (int) $tahun, 3 => (int) $kecualiId]
                );
            } catch (\Throwable $e2) {
                throw new \Exception('Tabel pks_nomor_urut belum ada. Jalankan migration_pks_kontrak.sql dulu di phpMyAdmin.');
            }
        }
        return empty($r) ? null : $r[0];
    }

    /**
     * Patokan nomor urut (hanya teks, tidak menyaran angka: nomor PKS juga dipakai di luar sistem / offline, jadi celah belum tentu kosong).
     * Isinya nomor terbesar di sistem pada tahun itu, beserta order-nya bila ada.
     *
     * @return string  mis. "Nomor terbesar di sistem tahun 2026: 13 (Order ORD-202610-0012)." ('' bila tidak bisa dihitung)
     */
    protected function teksSaranUrut($tahun, $kecualiId = null) {
        try {
            $r = $this->db->exec(
                'SELECT n.nomor_urut, (SELECT COALESCE(NULLIF(o.nomor_order, \'\'), NULLIF(o.nomor_permintaan, \'\'), CONCAT(\'#\', o.id)) FROM pks_kontrak k JOIN order_layanan o ON o.id = k.order_id WHERE k.id_nomor_urut = n.id LIMIT 1) AS nomor_po
                   FROM pks_nomor_urut n WHERE n.tahun = ? AND n.id <> ? ORDER BY n.nomor_urut DESC LIMIT 1',
                [1 => (int) $tahun, 2 => (int) $kecualiId]
            );
        } catch (\Throwable $e) {
            try {
                $r = $this->db->exec('SELECT nomor_urut, NULL AS nomor_po FROM pks_nomor_urut WHERE tahun = ? AND id <> ? ORDER BY nomor_urut DESC LIMIT 1', [1 => (int) $tahun, 2 => (int) $kecualiId]);
            } catch (\Throwable $e2) {
                return '';
            }
        }
        if (empty($r)) { return ''; }
        return 'Nomor terbesar di sistem silopti tahun ' . (int) $tahun . ': ' . (int) $r[0]['nomor_urut'] . (!empty($r[0]['nomor_po']) ? ' (Order ' . $r[0]['nomor_po'] . ')' : '') . '.';
    }

    protected function pesanBentrok(array $b, $urut, $bulan, $tahun) {
        return 'Nomor urut ' . (int) $urut . ' sudah dipakai di tahun ' . (int) $tahun . ' (' . $b['detail_nomor'] .
            (!empty($b['nomor_po']) ? ', Order ' . $b['nomor_po'] : '') . '). Isi ulang nomor.';
    }

    /**
     * Daftarkan nomor PKS "B/<urut>/BBSPJIS/HK/<ROMAWI>/<TAHUN>" (bulan dan tahun dari Tanggal perjanjian) ke pks_nomor_urut.
     * Kontrak yang sudah punya baris ($idLama) memperbarui barisnya sendiri; yang belum, menambah baris baru. Pengecekan bentrok
     * dikunci per tahun (GET_LOCK) dan UNIQUE KEY (tahun, nomor_urut) jadi pengaman terakhir.
     * Bentrok: Exception dengan kode 409.
     *
     * @return array{id:int, detail_nomor:string, baru:bool, lama:?array}
     */
    protected function daftarkanNomor($urut, $tanggal, $idLama = null) {
        $ts    = strtotime((string) $tanggal) ?: time();
        $bulan = (int) date('n', $ts);
        $tahun = (int) date('Y', $ts);
        $detail = $this->detailNomor($urut, $bulan, $tahun);

        $namaKunci  = 'pks_nomor_' . $tahun;
        $kunciDapat = false;
        try {
            $r = $this->db->exec('SELECT GET_LOCK(?, 5) AS k', [1 => $namaKunci]);
            $kunciDapat = !empty($r) && (int) (isset($r[0]['k']) ? $r[0]['k'] : 0) === 1;
        } catch (\Throwable $e) {
        }

        try {
            $b = $this->cariBentrok($urut, $bulan, $tahun, $idLama);
            if ($b) { throw new \Exception($this->pesanBentrok($b, $urut, $bulan, $tahun), 409); }

            try {
                if ($idLama) {
                    $lama = $this->db->exec('SELECT * FROM pks_nomor_urut WHERE id = ?', [1 => (int) $idLama]);
                    if (!empty($lama)) {
                        $this->db->exec(
                            'UPDATE pks_nomor_urut SET nomor_urut = ?, bulan = ?, tahun = ?, detail_nomor = ?, updated_at = NOW() WHERE id = ?',
                            [1 => (int) $urut, 2 => $bulan, 3 => $tahun, 4 => $detail, 5 => (int) $idLama]
                        );
                        return ['id' => (int) $idLama, 'detail_nomor' => $detail, 'baru' => false, 'lama' => $lama[0]];
                    }
                }
                $this->db->exec(
                    'INSERT INTO pks_nomor_urut (nomor_urut, bulan, tahun, detail_nomor, updated_at) VALUES (?, ?, ?, ?, NOW())',
                    [1 => (int) $urut, 2 => $bulan, 3 => $tahun, 4 => $detail]
                );
                $idRow = $this->db->exec('SELECT LAST_INSERT_ID() AS id');
                return ['id' => (int) (isset($idRow[0]['id']) ? $idRow[0]['id'] : 0), 'detail_nomor' => $detail, 'baru' => true, 'lama' => null];
            } catch (\Throwable $e) {
                if (stripos($e->getMessage(), 'duplicate') !== false || stripos($e->getMessage(), '1062') !== false) {
                    throw new \Exception('Nomor ' . $detail . ' ditolak database. Kalau nomornya sebenarnya belum dipakai, jalankan SQL pembaruan indeks nomor PKS (migration_pks_kontrak.sql) di phpMyAdmin.', 409);
                }
                throw new \Exception('Gagal mendaftarkan nomor PKS. Detail: ' . $e->getMessage());
            }
        } finally {
            if ($kunciDapat) {
                try { $this->db->exec('SELECT RELEASE_LOCK(?)', [1 => $namaKunci]); } catch (\Throwable $e) {}
            }
        }
    }

    /** Kembalikan baris pks_nomor_urut ke nilai semula (kalau penyimpanan kontrak gagal setelah nomornya diubah). */
    protected function pulihkanNomor(array $row) {
        try {
            $this->db->exec(
                'UPDATE pks_nomor_urut SET nomor_urut = ?, bulan = ?, tahun = ?, detail_nomor = ? WHERE id = ?',
                [1 => (int) $row['nomor_urut'], 2 => (int) $row['bulan'], 3 => (int) $row['tahun'], 4 => (string) $row['detail_nomor'], 5 => (int) $row['id']]
            );
        } catch (\Throwable $e) {}
    }

    /** GET /pks/@id/cek-nomor?urut=12 : apakah urut ini bentrok (urut + tahun sama) pada tanggal perjanjian kontrak ini. */
    public function cekNomor($f3, $params) {
        $this->izinkan(true);
        $poId = $this->idOrder($params);
        $lama = $this->ambilKontrak($poId);
        $tgl  = $this->tanggalOtomatis($lama);
        $ts   = strtotime($tgl) ?: time();
        $bulan = (int) date('n', $ts);
        $tahun = (int) date('Y', $ts);
        $urut = $this->urutBersih((string) $f3->get('GET.urut'));
        if ($urut === '') { $this->keluarkanJson(['ok' => true, 'bentrok' => false, 'nomor' => $this->nomorPks(['tanggal' => $tgl, 'nomorUrut' => ''])]); }
        try {
            $b = $this->cariBentrok((int) $urut, $bulan, $tahun, ($lama && !empty($lama['id_nomor_urut'])) ? (int) $lama['id_nomor_urut'] : null);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => $e->getMessage()], 500);
        }
        $this->keluarkanJson([
            'ok' => true, 'bentrok' => (bool) $b, 'nomor' => $this->detailNomor($urut, $bulan, $tahun),
            'pesan' => $b ? $this->pesanBentrok($b, $urut, $bulan, $tahun) : '',
            'saran' => $b ? $this->teksSaranUrut($tahun, ($lama && !empty($lama['id_nomor_urut'])) ? (int) $lama['id_nomor_urut'] : null) : '',
        ]);
    }

    protected function nomorPks(array $v) {
        $d = $this->infoTanggal($v['tanggal']);
        $urut = trim((string) $v['nomorUrut']);
        return 'B/' . ($urut !== '' ? $urut : '.....') . '/BBSPJIS/HK/' . ($d ? self::ROMAWI[(int) $d->format('n')] : 'Bulan') . '/' . ($d ? $d->format('Y') : 'Tahun');
    }

    /** Nilai form -> penanda template Word (lihat PksDocx). */
    protected function susunDataDocx(array $v, $nomorTetap = '') {
        $d = $this->infoTanggal($v['tanggal']);
        $m = $this->infoTanggal($v['mulai']);
        $s = $this->infoTanggal($v['selesai']);
        $n = ($m && $s && $s >= $m) ? ((int) $m->diff($s)->days + 1) : 0;
        $jg = (int) preg_replace('/\D+/', '', (string) (isset($v['jangka']) ? $v['jangka'] : ''));
        if ($jg > 0) { $n = $jg; }   // jangka waktu yang diisi Humas dipakai apa adanya; kosong = selisih tanggal

        $lingkup = [];   // satu poin = satu baris berformat (daftar run)
        foreach (\PksDocx::barisBertipe($v['ruangLingkup']) as $b) {   // [tp => n|a|b, runs => ...]: poin bernomor, sub-poin huruf, sub-poin bullet
            if (\PksDocx::teksBaris($b['runs']) !== '') { $lingkup[] = $b; }
        }
        $atauStrip = function ($x) { $x = trim((string) $x); return $x !== '' ? $x : '-'; };
        $bersih = function ($x) { return trim((string) $x); };   // penandatangan klien kosong: dibiarkan kosong (tanpa titik-titik), klien menulisnya sendiri

        return [
            'perusahaan'          => $v['perusahaan'],
            'judul'               => $v['judul'],
            'nomor_pihak_pertama' => $bersih($v['nomorPihakPertama']),   // kosong: "NOMOR :" tetap ada (klien menulis sendiri), tanpa titik dan tanpa "(Nomor Pihak Pertama)"
            'nomor_pks'           => ($nomorTetap !== '' ? $nomorTetap : $this->nomorPks($v)),
            'hari'                => $d ? self::HARI[(int) $d->format('N') - 1] : '',
            'tanggal_kata'        => $d ? self::terbilang((int) $d->format('j')) : '',
            'bulan'               => $d ? self::BULAN[(int) $d->format('n') - 1] : '',
            'tahun_kata'          => $d ? self::terbilang((int) $d->format('Y')) : '',
            'tanggal_angka'       => $d ? $d->format('d-m-Y') : '',
            'ttd_nama'            => $bersih($v['ttdNama']),
            'ttd_jabatan'         => $bersih($v['ttdJabatan']),
            '_hapus_baris'        => array_values(array_filter(['whatsapp', 'email'], function ($k) use ($v) { return trim((string) $v[$k]) === ''; })),   // WhatsApp / Email Pihak Pertama kosong: barisnya tidak ikut tampil di Word
            '_hapus_ket_jika_kosong' => ['nomor_pihak_pertama' => (isset($v['posisi']) && $v['posisi'] === 'pertama') ? '    (Nomor Pihak Kedua)' : '    (Nomor Pihak Pertama)'],   // teks keterangan di template yang ikut dibuang bila nilainya kosong
            'alamat_perusahaan'   => $v['alamatPerusahaan'],
            'kepala_nama'         => $v['kepalaNama'],
            'kepala_jabatan'      => $v['kepalaJabatan'],
            'kepala_alamat'       => $v['kepalaAlamat'],
            'ruang_lingkup'       => $lingkup,
            'durasi'              => $n ? $n . ' (' . self::terbilang($n) . ') hari' : '',
            'mulai_tgl'           => $m ? $m->format('j') : '',
            'mulai_bulan'         => $m ? self::BULAN[(int) $m->format('n') - 1] : '',
            'mulai_tahun'         => $m ? $m->format('Y') : '',
            'selesai_tgl'         => $s ? $s->format('j') : '',
            'selesai_bulan'       => $s ? self::BULAN[(int) $s->format('n') - 1] : '',
            'selesai_tahun'       => $s ? $s->format('Y') : '',
            'biaya'               => number_format((float) $v['biaya'], 2, ',', '.'),
            'biaya_terbilang'     => self::terbilang((int) $v['biaya']),
            'sampel'              => (bool) $v['sampel'],
            'up_nama'             => $v['upNama'],
            'up_jabatan'          => trim((string) $v['upJabatan']),
            'alamat_notif'        => $v['alamatNotif'],
            'telepon'             => $atauStrip($v['telepon']),
            'whatsapp'            => $atauStrip($v['whatsapp']),
            'email'               => $atauStrip($v['email']),
            'ked_up_nama'         => $v['kedUpNama'],
            'ked_up_jabatan'      => $v['kedUpJabatan'],
            'ked_telepon'         => $v['kedTelepon'],
            'ked_wa'              => $v['kedWa'],
            'ked_email'           => $v['kedEmail'],
        ];
    }

    protected static function terbilang($n) {
        $n = (int) floor($n);
        return $n === 0 ? 'nol' : self::tb($n);
    }

    protected static function tb($x) {
        static $satuan = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
        if ($x < 12)   { return $satuan[$x]; }
        if ($x < 20)   { return self::tb($x - 10) . ' belas'; }
        if ($x < 100)  { return self::tb((int) floor($x / 10)) . ' puluh' . ($x % 10 ? ' ' . self::tb($x % 10) : ''); }
        if ($x < 200)  { return 'seratus' . ($x - 100 ? ' ' . self::tb($x - 100) : ''); }
        if ($x < 1000) { return self::tb((int) floor($x / 100)) . ' ratus' . ($x % 100 ? ' ' . self::tb($x % 100) : ''); }
        if ($x < 2000) { return 'seribu' . ($x - 1000 ? ' ' . self::tb($x - 1000) : ''); }
        if ($x < 1000000)       { return self::tb((int) floor($x / 1000)) . ' ribu' . ($x % 1000 ? ' ' . self::tb($x % 1000) : ''); }
        if ($x < 1000000000)    { return self::tb((int) floor($x / 1000000)) . ' juta' . ($x % 1000000 ? ' ' . self::tb($x % 1000000) : ''); }
        if ($x < 1000000000000) { return self::tb((int) floor($x / 1000000000)) . ' miliar' . ($x % 1000000000 ? ' ' . self::tb($x % 1000000000) : ''); }
        return self::tb((int) floor($x / 1000000000000)) . ' triliun' . ($x % 1000000000000 ? ' ' . self::tb($x % 1000000000000) : '');
    }

    /* ============================================================
     * HELPER UMUM
     * ============================================================ */

    /** Hanya peran yang diizinkan. $json = true untuk endpoint API. */
    protected function izinkan($json = false) {
        $this->requireAuth();
        $role = (string) $this->getUserRole();
        if ($this->isSuperadmin() || in_array($role, self::ROLE_BOLEH, true)) {
            return;
        }
        if ($json) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses ke modul PKS.'], 403);
        }
        $this->f3->error(403, 'Modul PKS hanya untuk Humas, Admin PKS, dan Superadmin.');
        exit;
    }

    /**
     * Akses BACA PKS yang sudah SELESAI dibuat Humas.
     *  - Melihat (halaman form hanya dengan ?lihat=1, logo untuk tampilan): semua user yang sudah login.
     *  - Mengunduh / mencetak ($unduh = true: Word, PDF, unduh logo): Humas, Admin PKS, Superadmin, Tim Mitra, dan Ketua Tim.
     * Menyimpan / menyelesaikan PKS tetap hanya untuk Humas, Admin PKS, dan Superadmin (lihat izinkan()).
     * $halamanForm = true untuk GET /pks/@id/form.
     */
    protected function izinkanBaca($orderId, $halamanForm = false, $unduh = false) {
        $poId = $orderId;
        $this->requireAuth();
        if ($this->isSuperadmin() || in_array((string) $this->getUserRole(), self::ROLE_BOLEH, true)) { return; }   // Humas / Admin PKS: akses penuh seperti sebelumnya
        $k = $this->ambilKontrak((int) $poId);
        $selesai = ($k && $k['status'] === 'selesai');
        if ($unduh) {
            if ($selesai && ($this->isTimMitra() || $this->isKetuaTim())) { return; }
            $this->f3->error(403, 'Mengunduh PKS hanya untuk Tim Mitra, Ketua Tim, Humas, dan Superadmin. Anda masih bisa melihatnya lewat tombol Lihat PKS.');
            exit;
        }
        if ($selesai && (!$halamanForm || (string) $this->f3->get('GET.lihat') === '1')) { return; }
        $this->f3->error(403, 'PKS ini belum selesai dibuat Humas, atau hanya bisa dibuka lewat tombol Lihat PKS.');
        exit;
    }

    /** "PT PT Kertas X" + pt_cv "PT" -> "PT Kertas X". */
    protected function formatMitra($nama, $ptCv) {
        $bersih = trim((string) preg_replace('/^((PT|CV|UD)\.?\s+)+/i', '', (string) $nama));
        $badan  = trim((string) $ptCv);
        return ($badan !== '') ? $badan . ' ' . $bersih : $bersih;
    }

    protected function hapusAwalan($nama) {
        return trim((string) preg_replace('/^((PT|CV|UD)\.?\s+)+/i', '', (string) $nama));
    }

    protected function keluarkanJson($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
}