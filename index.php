<?php

// Pastikan file autoload composer dimuat
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

// Konfigurasi session agar bisa dipakai lintas folder (sinkron dengan SIP PISAN)
if (session_status() === PHP_SESSION_NONE) {
    session_name('MYAPPSESSION');
    $sessionDomain = $_SERVER['SERVER_NAME'] ?? '';
    // lifetime, path, domain, secure, httponly
    session_set_cookie_params(0, '/', $sessionDomain, false, true);
    session_start();
}

// Inisialisasi Fat-Free Framework
$f3 = \Base::instance();
$f3->set('JAR.path', '/');
if (!empty($_SERVER['SERVER_NAME'])) {
    $f3->set('JAR.domain', $_SERVER['SERVER_NAME']);
}
$f3->set('JAR.samesite', 'Lax');

// Muat file konfigurasi
$f3->config('config.ini');

// Set timezone
date_default_timezone_set('Asia/Jakarta');

// Penanganan URL dan BASE Path dinamis (mendukung subfolder seperti /silopti maupun root domain)
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_URI'])) {
    $rawUri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if (!empty($scriptDir) && stripos($rawUri, $scriptDir) === 0) {
        $realPath = substr($rawUri, strlen($scriptDir)) ?: '/';
        $f3->set('BASE', $scriptDir);
        $f3->set('PATH', $realPath);
    }
}

// Setup koneksi PDO Database melalui SQL Wrapper F3 (OptiDatabase untuk silopti2026 & sil2020)
require_once __DIR__ . '/app/helpers/OptiDatabase.php';

try {
    $db = new \OptiDatabase(
        $f3->get('db_dns'),
        $f3->get('db_user'),
        $f3->get('db_pass')
    );
    // Simpan object database ke hive F3 agar bisa diakses global
    $f3->set('DB', $db);

    // Skema bersama po_kegiatan (kolom layanan, data_po, nomor PO) -- self-healing, 1 query ringan bila sudah siap
    try { \PoSchema::pastikan($db); } catch (\Throwable $ePoSchema) { error_log('[PoSchema] ' . $ePoSchema->getMessage()); }

    // Setup koneksi kedua ke database SIP PISAN / sil2020 (mendukung key db_sippisan_* maupun alias lama db_sekretariat_*)
    try {
        $sippisanDns  = $f3->get('db_sippisan_dns') ?: $f3->get('db_sekretariat_dns');
        $sippisanUser = $f3->exists('db_sippisan_user') ? $f3->get('db_sippisan_user') : $f3->get('db_sekretariat_user');
        $sippisanPass = $f3->exists('db_sippisan_pass') ? $f3->get('db_sippisan_pass') : $f3->get('db_sekretariat_pass');
        if ($sippisanDns) {
            $dbSekretariat = new \DB\SQL(
                $sippisanDns,
                $sippisanUser,
                $sippisanPass
            );
            $f3->set('DB_SEKRETARIAT', $dbSekretariat);
        } else {
            $f3->set('DB_SEKRETARIAT', $db);
        }
    } catch (\Exception $eSekretariat) {
        // Fallback ke DB utama jika eksternal gagal
        $f3->set('DB_SEKRETARIAT', $db);
        $f3->set('DB_SEKRETARIAT_ERROR', $eSekretariat->getMessage());
    }
} catch (\Exception $e) {
    // Tangani jika koneksi database gagal
    error_log('[SILOPTI DB Error] ' . $e->getMessage());
    echo '<div style="font-family: sans-serif; padding: 20px; background: #fee2e2; border: 1px solid #ef4444; border-radius: 8px; margin: 20px;">';
    echo '<h3 style="color: #991b1b; margin-top: 0;">Gagal Terhubung ke Database MySQL</h3>';
    echo '<p style="color: #7f1d1d;">Pastikan service MySQL sudah berjalan dan konfigurasi database di <code>config.ini</code> sudah benar.</p>';
    if ((int)$f3->get('DEBUG') > 0) {
        echo '<p style="color: #7f1d1d; font-size: 0.85rem;"><strong>Error:</strong> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    }
    echo '</div>';
    exit;
}

// Handle global error page
$f3->set('ONERROR', function($f3) {
    $errorCode = (int)$f3->get('ERROR.code');
    $errorText = (string)$f3->get('ERROR.text');
    $isDebug   = ((int)$f3->get('DEBUG') > 0);
    if (!$isDebug && $errorCode >= 500) {
        error_log('[SILOPTI Error ' . $errorCode . '] ' . $errorText);
    }

    echo '<div style="font-family: sans-serif; padding: 30px; background: #fff1f2; border-left: 5px solid #e11d48; margin: 20px; border-radius: 8px;">';
    echo '<h2 style="color: #9f1239; margin-top: 0;">Terjadi Kesalahan Aplikasi (' . $errorCode . ')</h2>';
    $displayMsg = ($isDebug || $errorCode < 500) ? $errorText : 'Terjadi kesalahan internal pada server. Silakan hubungi administrator.';
    echo '<p style="color: #4c0519; font-size: 1.1rem;">' . htmlspecialchars($displayMsg, ENT_QUOTES, 'UTF-8') . '</p>';
    if ($isDebug) {
        echo '<pre style="background: #ffffff; padding: 15px; border-radius: 4px; overflow-x: auto; border: 1px solid #e2e8f0;">' . htmlspecialchars((string)$f3->get('ERROR.trace'), ENT_QUOTES, 'UTF-8') . '</pre>';
    }
    echo '<a href="' . htmlspecialchars((string)$f3->get('BASE'), ENT_QUOTES, 'UTF-8') . '/order" style="display: inline-block; padding: 8px 16px; background: #9f1239; color: #fff; text-decoration: none; border-radius: 4px; font-weight: bold; margin-top: 10px;">Kembali ke Beranda</a>';
    echo '</div>';
});

// Route Beranda -> langsung ke halaman default sesuai role
$f3->route('GET /', function($f3) {
    $role = strtolower(trim((string)($_SESSION['role'] ?? $f3->get('SESSION.role') ?? '')));
    if (in_array($role, ['keuangan', 'ketua_tim_keuangan'], true)) {
        $f3->reroute('/pembayaran');
        return;
    }
    $f3->reroute('/dashboard');
});

// ==========================================
// ROUTE AUTENTIKASI & PROFIL
// ==========================================
$f3->route('GET /login', 'AuthController->loginGet');
$f3->route('POST /login', 'AuthController->loginPost');
$f3->route('GET /login/switch/@id', 'AuthController->quickLogin');
$f3->route('POST /login/switch', 'AuthController->quickLogin');
$f3->route('GET /login/otp', 'AuthController->otpGet');
$f3->route('POST /login/otp/verify', 'AuthController->otpVerify');
$f3->route('GET /login/otp/resend', 'AuthController->otpResend');
$f3->route('POST /login/otp/resend', 'AuthController->otpResend');
$f3->route('GET /admin-access', 'AuthController->adminAccessGet');
$f3->route('POST /admin-access', 'AuthController->adminAccessPost');
$f3->route('GET /logout', 'AuthController->logout');
$f3->route('POST /logout', 'AuthController->logout');
$f3->route('GET /profil', 'AuthController->profileGet');
$f3->route('POST /profil/simpan', 'AuthController->profilePost');
// ===== TTD DIGITAL (ditambahkan Kaa, mulai): tanda tangan gambar milik pengguna, dipakai di dokumen PO =====
$f3->route('GET /profil/ttd/status', 'TtdPenggunaController->status');
$f3->route('GET /profil/ttd/gambar', 'TtdPenggunaController->gambar');
$f3->route('POST /profil/ttd/unggah', 'TtdPenggunaController->unggah');
$f3->route('POST /profil/ttd/hapus', 'TtdPenggunaController->hapus');
$f3->route('POST /profil/ttd/izin', 'TtdPenggunaController->izin');
// ===== TTD DIGITAL (selesai) =====
// ===== LAPORAN AKHIR (ditambahkan Kaa, mulai): Tahap 10 di antara PKS dan BAST, opsional =====
$f3->route('POST /order/@id/laporan-akhir/unggah', 'LaporanAkhirController->unggah');
$f3->route('POST /order/@id/laporan-akhir/hapus', 'LaporanAkhirController->hapus');
$f3->route('POST /order/@id/laporan-akhir/selesai', 'LaporanAkhirController->selesai');
$f3->route('GET /order/@id/laporan-akhir', 'LaporanAkhirController->lihat');
// Laporan akhir yang sudah ditandatangani (menyusul setelah laporan belum TTD diunggah)
$f3->route('POST /order/@id/laporan-akhir/ttd/unggah', 'LaporanAkhirController->unggahTtd');
$f3->route('POST /order/@id/laporan-akhir/ttd/hapus', 'LaporanAkhirController->hapusTtd');
$f3->route('GET /order/@id/laporan-akhir/ttd', 'LaporanAkhirController->lihatTtd');
// ===== LAPORAN AKHIR (selesai) =====

$f3->route('GET /dashboard', 'DashboardOptiController->index');
$f3->route('GET /dashboard/cek-perusahaan', 'DashboardOptiController->cekPerusahaan');

// ==========================================
// ROUTE MODUL CUSTOMER / KLIEN (tb_customer)
// ==========================================
$f3->route('GET /klien', 'CustomerController->index');
$f3->route('GET /klien/tambah', 'CustomerController->tambah');
$f3->route('POST /klien/simpan', 'CustomerController->simpan');
$f3->route('GET /klien/@id', 'CustomerController->detail');
$f3->route('GET /klien/@id/edit', 'CustomerController->edit');
$f3->route('POST /klien/@id/update', 'CustomerController->update');
$f3->route('POST /klien/@id/hapus', 'CustomerController->hapus');

$f3->route('GET /customer', 'CustomerController->index');
$f3->route('GET /customer/tambah', 'CustomerController->tambah');
$f3->route('POST /customer/simpan', 'CustomerController->simpan');
$f3->route('GET /customer/@id', 'CustomerController->detail');
$f3->route('GET /customer/@id/edit', 'CustomerController->edit');
$f3->route('POST /customer/@id/update', 'CustomerController->update');
$f3->route('POST /customer/@id/hapus', 'CustomerController->hapus');

// ==========================================
// ROUTE MASTER DATA PENGGUNA (tb_arsipuser)
// ==========================================
$f3->route('GET /pengguna', 'PenggunaController->index');
$f3->route('GET /data-pengguna', 'PenggunaController->index');
$f3->route('POST /pengguna/simpan', 'PenggunaController->simpan');
$f3->route('POST /pengguna/ubah', 'PenggunaController->ubah');
$f3->route('POST /pengguna/hapus', 'PenggunaController->hapus');
$f3->route('POST /pengguna/verifikasi-kabalai', 'PenggunaController->verifikasiKabalai');

// ==========================================
// ROUTE MASTER DATA PIC PENELITI (tb_arsipuser.si_opti)
// ==========================================
$f3->route('GET /master-pic', 'MasterPicController->index');
$f3->route('POST /master-pic/simpan', 'MasterPicController->simpan');
$f3->route('POST /master-pic/ubah-divisi', 'MasterPicController->ubahDivisi');
$f3->route('POST /master-pic/hapus', 'MasterPicController->hapus');

// ==========================================
// ROUTE MODUL ORDER LAYANAN
// ==========================================
$f3->route('GET /disposisi-masuk', 'OrderController->disposisiMasuk');
$f3->route('GET /order', 'OrderController->index');
$f3->route('GET /order/tambah', 'OrderController->tambah');
$f3->route('POST /order/simpan', 'OrderController->simpan');
$f3->route('POST /order/simpan-manual', 'OrderController->simpanPermohonanManual');
$f3->route('GET /order/@id', 'OrderController->detail');
$f3->route('GET /order/@id/edit', 'OrderController->edit');
$f3->route('POST /order/@id/update', 'OrderController->update');
$f3->route('POST /order/@id/update-judul', 'OrderController->updateJudulKegiatan');
$f3->route('POST /order/@id/klien/update', 'OrderController->updateCustomer');
$f3->route('POST /order/@id/stage/@tahap/baca', 'OrderController->catatTahapDibaca');
$f3->route('POST /order/@id/hapus', 'OrderController->hapus');
$f3->route('POST /order/@id/disposisi', 'OrderController->disposisi');
$f3->route('POST /order/@id/approve', 'OrderController->approve');
$f3->route('POST /order/@id/tolak', 'OrderController->tolak');
$f3->route('GET /order/@id/tinjauan', 'OrderController->tinjauan');
$f3->route('POST /order/@id/tinjauan', 'OrderController->tinjauanPost');
$f3->route('GET /order/@id/biaya-proposal', 'OrderController->biayaProposal');
$f3->route('POST /order/@id/biaya-proposal', 'OrderController->biayaProposalPost');
$f3->route('GET /order/@id/rancop-selulosa', 'OrderController->rancopSelulosa');
$f3->route('POST /order/@id/rancop-selulosa', 'OrderController->simpanRancopSelulosa');
$f3->route('GET /order/@id/biaya-lingkungan', 'OrderController->biayaLingkungan');
$f3->route('POST /order/@id/biaya-lingkungan', 'OrderController->biayaLingkunganPost');
$f3->route('POST /order/@id/biaya-lingkungan/review', 'OrderController->reviewBiayaLingkunganPost');
$f3->route('GET /order/@id/form-pelayanan', 'OrderController->formPelayanan');
$f3->route('POST /order/@id/form-pelayanan', 'OrderController->formPelayananPost');
$f3->route('POST /order/@id/tunjuk-pic', 'OrderController->tunjukPicProposal');
$f3->route('POST /order/@id/po-ttd/unggah', 'OrderController->unggahPoTtd');   // Tahap 8: unggah PO bertanda tangan (syarat buka BAST)
$f3->route('GET /order/@id/po-ttd', 'OrderController->lihatPoTtd');
$f3->route('POST /order/@id/tunjuk-ketupel', 'OrderController->tunjukKetupel');   // Tahap 8: tunjuk / ganti Ketua Pelaksana PO
$f3->route('GET /proposal', 'OrderController->proposalIndex');
$f3->route('GET /tarif-parameter', 'OrderController->tarifParameterIndex');
$f3->route('GET /order/@id/proposal', 'OrderController->proposalForm');
$f3->route('POST /order/@id/proposal/simpan', 'OrderController->proposalSimpan');
$f3->route('POST /order/@id/proposal/upload', 'OrderController->uploadProposalFile');
$f3->route('POST /order/@id/proposal/kirim-katim', 'OrderController->kirimProposalKeKatim');
$f3->route('POST /order/@id/proposal/review-katim', 'OrderController->reviewProposalKatim');
$f3->route('GET /order/@id/proposal/pdf', 'OrderController->previewProposalPdf');
$f3->route('GET /order/@id/proposal/raw-data', 'OrderController->proposalRawData');
$f3->route('POST /order/@id/proposal/save-editor-content', 'OrderController->saveProposalEditorContent');
$f3->route('POST /order/@id/respon-klien', 'OrderController->responKlien');
$f3->route('POST /order/@id/terima-sampel', 'OrderController->simpanTerimaSampel');
$f3->route('POST /order/@id/konfirmasi-pembayaran', 'OrderController->konfirmasiPembayaran');
$f3->route('POST /order/@id/hapus-draf-pembayaran/@pay_id', 'OrderController->hapusDrafPembayaran');
$f3->route('POST /order/@id/toggle-unlock', 'OrderController->toggleUnlockOrder');
$f3->route('POST /pembayaran/@id/disposisi-katim', 'PembayaranOptiController->disposisiKatim');


$f3->route('GET /ketua-tim/siap-po', 'KetuaTimController->index');
$f3->route('POST /ketua-tim/@id/pilih-pelaksana', 'KetuaTimController->simpanPelaksana');



$f3->route('GET /po-kegiatan/validasi-mitra', 'PoValidasiMitraController->index');
$f3->route('GET /po-kegiatan/@id/validasi-detail', 'PoValidasiMitraController->detailJson');
$f3->route('GET /po-kegiatan/@id/validasi-bukti/@pid', 'PoValidasiMitraController->berkasBukti');   // bukti pembayaran untuk Tim Mitra (bukan /pembayaran/bukti yang khusus Keuangan)
// path khusus Mitra: 'POST /po-kegiatan/@id/catatan' sudah dipakai PoReviewController (catatan Ketua Tim), route yang sama akan saling menimpa
$f3->route('POST /po-kegiatan/@id/catatan-mitra', 'PoValidasiMitraController->simpanCatatan');
$f3->route('POST /po-kegiatan/@id/baca-mitra', 'PoValidasiMitraController->baca');
// Map Kendali (kartu di tab Berkas slide Lihat PO): data baris + klik Validasi oleh pemegang tahap
$f3->route('GET /po-map-kendali/@id', 'MapKendaliController->data');
$f3->route('POST /po-map-kendali/@id/validasi', 'MapKendaliController->validasi');
$f3->route('POST /po-map-kendali/@id/batal', 'MapKendaliController->batal');
$f3->route('POST /po-map-kendali/@id/ket', 'MapKendaliController->ket');
$f3->route('POST /po-kegiatan/@id/validasi', 'PoValidasiMitraController->validasi');

// Daftar PO untuk Humas (verifikasi PO + Map Kendali) -- sementara Superadmin, role Humas menyusul
$f3->route('GET /po-humas', 'PoHumasController->index');
$f3->route('GET /po-humas/arsip', 'PoHumasController->arsip');   // Arsip PO Humas (hanya lihat: PO + PO bertanda tangan)
$f3->route('POST /po-humas/@id/verifikasi', 'PoHumasController->verifikasi');
$f3->route('GET /po-humas/@id/berkas', 'PoHumasController->berkas');
$f3->route('GET /po-berkas-akhir/@id', 'OrderController->berkasAkhirJson');   // PKS, PKS ttd, Laporan Akhir, BAST untuk tab Berkas slide PO / PKS (semua peran)
$f3->route('POST /po-humas/@id/kontrak', 'PoHumasController->tandaiKontrak');   // Humas menandai kontrak dibuat -> BAST terbuka
$f3->route('GET /po-humas/@id/po-ttd', 'PoHumasController->lihatPoTtd');          // Humas membuka PO bertanda tangan
$f3->route('GET /po-humas/@id/berkas/bukti/@pid', 'PoHumasController->berkasBukti');   // bukti pembayaran untuk Humas (bukan /pembayaran/bukti yang khusus Keuangan)

$f3->route('GET /order/@id/berkas', 'BerkasController->index');
$f3->route('GET /penawaran/@id/lampiran', 'BerkasController->lampiranPenawaran');
$f3->route('GET /proposal/@id/file', 'BerkasController->fileProposal');
$f3->route('GET /penawaran/surat-kesanggupan/@id', 'BerkasController->suratKesanggupan');
// Tempel di index.php, SEBELUM $f3->run() (dan sebelum route '/po-kegiatan/@id/...' yang sudah ada tidak masalah, path-nya berbeda).

// ---- Ketua Tim (dan Superadmin) + Ketua Pelaksana: halaman "Revisi PPK BLU" ----
$f3->route('GET /po-revisi-ppk',                        'PoRevisiPpkController->indexRevisi');
$f3->route('GET /po-revisi-ppk/data',                   'PoRevisiPpkController->dataRevisi');      // penyegaran daftar otomatis
$f3->route('GET /po-revisi-ppk/@id/detail',             'PoRevisiPpkController->detailRevisi');
$f3->route('GET /po-revisi-ppk/@id/berkas',             'PoRevisiPpkController->berkasRevisi');       // tab Berkas di slide Revisi PPK BLU
$f3->route('GET /po-revisi-ppk/@id/berkas-bukti/@pid',  'PoRevisiPpkController->berkasBuktiRevisi');  // file bukti pembayaran untuk Ketua Tim / Ketua Pelaksana

// Ketua Tim
$f3->route('POST /po-revisi-ppk/@id/kerjakan',          'PoRevisiPpkController->kerjakan');        // kerjakan sendiri
$f3->route('POST /po-revisi-ppk/@id/disposisi',         'PoRevisiPpkController->disposisi');       // disposisi ke Ketua Pelaksana (Ketua Tim Selulosa yang jadi PIC: menunjuk PIC Cadangan)
$f3->route('POST /po-revisi-ppk/@id/kembalikan-pic',    'PoRevisiPpkController->kembalikanPic');   // tarik revisi dari PIC Cadangan
$f3->route('POST /po-revisi-ppk/@id/kirim-ppk',         'PoRevisiPpkController->kirimPpk');        // selesai dikerjakan sendiri -> PPK BLU
$f3->route('POST /po-revisi-ppk/@id/setujui-kirim',     'PoRevisiPpkController->setujuKirim');     // setujui hasil Ketua Pelaksana -> PPK BLU
$f3->route('POST /po-revisi-ppk/@id/minta-lagi',        'PoRevisiPpkController->mintaLagi');       // minta perbaikan lagi (alasan wajib)

// Ketua Pelaksana
$f3->route('POST /po-revisi-ppk/@id/kirim-katim',       'PoRevisiPpkController->kirimKatim');

// Katim atau Ketua Pelaksana yang sedang mengerjakan: centang catatan selesai / batal
$f3->route('POST /po-revisi-ppk/@id/catatan',          'PoRevisiPpkController->catatanTambahKatim'); // Ketua Tim menambah catatan perbaikan (draf)
$f3->route('POST /po-revisi-ppk/@id/catatan/@nid',      'PoRevisiPpkController->catatanAksi');
$f3->route('POST /po-revisi-ppk/@id/catatan/@nid/balas/@bid', 'PoRevisiPpkController->balasanAksi');   // ubah / hapus balasan milik sendiri (aksi=ubah|hapus)
$f3->route('POST /po-revisi-ppk/@id/catatan/@nid/balas', 'PoRevisiPpkController->catatanBalas');       // balas / jelaskan catatan (Ketua Tim, Ketua Pelaksana)

// ---- PPK BLU: halaman "Validasi PPK BLU" ----
$f3->route('GET /po-ppk',                               'PoRevisiPpkController->indexPpk');
$f3->route('GET /po-ppk/data',                          'PoRevisiPpkController->dataPpk');
$f3->route('GET /po-ppk/@id/detail',                    'PoRevisiPpkController->detailPpk');
$f3->route('GET /po-revisi-ppk/@id/baseline',            'PoRevisiPpkController->baselineRevisi');   // pembanding sorotan perubahan di halaman Revisi PPK BLU (Ketua Tim / Ketua Pelaksana)
$f3->route('GET /po-ppk/@id/baseline',                  'PoRevisiPpkController->baselinePpk');   // pembanding sorotan perubahan di slide PPK BLU
$f3->route('GET /po-ppk/@id/berkas',                    'PoRevisiPpkController->berkasPpk');          // tab Berkas di slide PPK BLU
$f3->route('GET /po-ppk/@id/berkas-bukti/@pid',         'PoRevisiPpkController->berkasBuktiPpk');     // file bukti pembayaran untuk PPK BLU
$f3->route('POST /po-ppk/@id/catatan',                  'PoRevisiPpkController->catatanTambah');   // tambah catatan (draf)
$f3->route('POST /po-ppk/@id/catatan/@nid',             'PoRevisiPpkController->catatanHapus');    // hapus draf (aksi=hapus)
$f3->route('POST /po-ppk/@id/catatan/@nid/balas/@bid',   'PoRevisiPpkController->balasanAksiPpk');   // PPK BLU ubah / hapus balasan miliknya
$f3->route('POST /po-ppk/@id/catatan/@nid/balas',       'PoRevisiPpkController->catatanBalasPpk'); // PPK BLU membalas catatan miliknya
$f3->route('POST /po-ppk/@id/minta-revisi',             'PoRevisiPpkController->mintaRevisi');
$f3->route('POST /po-ppk/@id/validasi',                 'PoRevisiPpkController->validasi');
$f3->route('POST /po-ppk/@id/catatan-ppk',              'PoRevisiPpkController->simpanCatatanPpk');

// ---- Kepala Balai: verifikasi PO sesudah PPK BLU (hanya berlaku bila saklar "Verifikasi PO" di Data Pengguna menyala) ----
$f3->route('GET /po-kabalai',                           'PoKepalaBalaiController->indexKabalai');
$f3->route('GET /po-kabalai/data',                      'PoKepalaBalaiController->dataKabalai');
$f3->route('GET /po-kabalai/@id/detail',                'PoKepalaBalaiController->detailKabalai');
$f3->route('GET /po-kabalai/@id/berkas',                'PoKepalaBalaiController->berkasKabalai');
$f3->route('GET /po-kabalai/@id/berkas-bukti/@pid',     'PoKepalaBalaiController->berkasBuktiKabalai');
$f3->route('GET /po-kabalai/@id/baseline',              'PoKepalaBalaiController->baselineKabalai');
$f3->route('GET /po-kabalai/@id/po-ttd',                'PoKepalaBalaiController->lihatPoTtdKabalai');
$f3->route('POST /po-kabalai/@id/catatan',              'PoKepalaBalaiController->catatanTambah');
$f3->route('POST /po-kabalai/@id/catatan/@nid',         'PoKepalaBalaiController->catatanHapus');
$f3->route('POST /po-kabalai/@id/catatan/@nid/balas/@bid', 'PoKepalaBalaiController->balasanAksiPpk');
$f3->route('POST /po-kabalai/@id/catatan/@nid/balas',   'PoKepalaBalaiController->catatanBalasPpk');
$f3->route('POST /po-kabalai/@id/minta-revisi',         'PoKepalaBalaiController->mintaRevisi');
$f3->route('POST /po-kabalai/@id/verifikasi',           'PoKepalaBalaiController->verifikasi');
$f3->route('POST /po-kabalai/@id/kembalikan',           'PoKepalaBalaiController->kembalikan');   // catatan PPK BLU (simpan otomatis, seperti catatan Tim Mitra)

// ---- Ajuan perbaikan PO ke PPK BLU (PO yang sudah disetujui): Ketua Tim / Ketua Pelaksana mengajukan, PPK BLU memutuskan ----
$f3->route('GET /po-ajuan/status',          'PoAjuanPerbaikanController->status');      // siapa boleh mengajukan + ajuan yang berjalan (untuk tombol di daftar)
$f3->route('POST /po-ajuan/@id/mulai',      'PoAjuanPerbaikanController->mulai');       // pengaju memulai ajuan (alasan + lampiran)
$f3->route('POST /po-ajuan/@id/kirim',      'PoAjuanPerbaikanController->kirim');       // pengaju mengirim hasil perbaikan ke PPK BLU
$f3->route('POST /po-ajuan/@id/tarik',      'PoAjuanPerbaikanController->tarik');       // pengaju menarik ajuan
$f3->route('POST /po-ajuan/@id/tolak',      'PoAjuanPerbaikanController->tolak');       // PPK BLU menolak ajuan
$f3->route('GET /po-ajuan/@id/lampiran',    'PoAjuanPerbaikanController->lampiran');    // lampiran pendukung ajuan

// ---- Panel catatan di form Edit PO (Ketua Tim, Ketua Pelaksana, Superadmin; izin dicek di dalam) ----
$f3->route('GET /po-kegiatan/@id/catatan-form',         'PoRevisiPpkController->catatanForm');
// ==========================================
// ROUTE MODUL PEMBAYARAN MULTI-TERMIN & INVOICE
// ==========================================
// $f3->route('GET /pembayaran', 'PembayaranController->index');
// $f3->route('GET /pembayaran/tambah', 'PembayaranController->tambah');
// $f3->route('POST /pembayaran/simpan', 'PembayaranController->simpan');
// $f3->route('POST /pembayaran/@id/hapus', 'PembayaranController->hapus');
// $f3->route('GET /order/@id/invoice/buat', 'PembayaranController->invoiceForm');
// $f3->route('POST /order/@id/invoice/simpan', 'PembayaranController->invoiceSimpan');
// $f3->route('GET /order/@id/pembayaran/tambah', 'PembayaranController->tambahDariOrder');
// $f3->route('POST /order/@id/pembayaran/simpan', 'PembayaranController->simpanDariOrder');

$f3->route('POST /preview/temp-word', 'UniversalPreviewController->previewTempWord');
$f3->route('GET|POST /api/doc-preview', 'UniversalPreviewController->getPreviewData');
$f3->route('GET /pembayaran', 'PembayaranOptiController->index');
$f3->route('GET /pembayaran/tambah', 'PembayaranOptiController->tambah');
$f3->route('POST /pembayaran/simpan', 'PembayaranOptiController->simpan');
$f3->route('POST /pembayaran/@id/hapus', 'PembayaranOptiController->hapus');
$f3->route('GET /pembayaran/@id/edit', 'PembayaranOptiController->edit');          // halaman edit satu termin pembayaran
$f3->route('POST /pembayaran/@id/update', 'PembayaranOptiController->update');
$f3->route('GET /pembayaran/bukti/@id', 'PembayaranOptiController->unduhBukti');
$f3->route('GET /order/@id/invoice/buat', 'PembayaranController->invoiceForm');
$f3->route('POST /order/@id/invoice/simpan', 'PembayaranController->invoiceSimpan');
$f3->route('GET /order/@id/pembayaran/tambah', 'PembayaranController->tambahDariOrder');
$f3->route('POST /order/@id/pembayaran/simpan', 'PembayaranController->simpanDariOrder');

// ==========================================
// ROUTE MODUL BAST & PENUTUPAN ORDER
// ==========================================
$f3->route('GET /order/@id/bast', 'BastController->formBast');
$f3->route('GET /order/@id/bast/buat', 'BastController->formBast');
$f3->route('POST /order/@id/bast/simpan', 'BastController->simpanBast');
$f3->route('POST /order/@id/bast/tutup', 'BastController->tutupOrder');
$f3->route('POST /order/@id/bast/draft', 'BastController->simpanBast');
$f3->route('POST /order/@id/bast/selesai', 'BastController->selesaiBast');
$f3->route('POST /order/@id/bast/kirim', 'BastController->kirimBast');
$f3->route('POST /order/@id/bast/ttd', 'BastController->unggahTtd');   // unggah dokumen BAST bertanda tangan (daftar BAST Humas)
$f3->route('GET /humas/bast', 'BastController->halamanHumas');
$f3->route('GET /order/@id/bast/cek-nomor', 'BastController->cekNomor');
$f3->route('GET /order/@id/bast/unduh', 'BastController->unduh');
$f3->route('GET /order/@id/bast/slide-data', 'OrderController->bastSlideJson');   // data slide BAST (halaman Humas BAST)

// ==========================================
// ROUTE MODUL PO (DASHBOARD & MONITORING)
// ==========================================
$f3->route('GET /po', 'PoController->index');
$f3->route('GET /po/ekspor', 'PoController->ekspor');
$f3->route('GET /po/@id', 'PoController->detail');
$f3->route('POST /po/@id/update', 'PoController->update');
$f3->route('POST /po/@id/hapus', 'PoController->hapus');

// Map Kendali, SOP 19 Tahap, RAB, Jadwal Tim, Evaluasi
$f3->route('POST /po/@id/sop/@tahap/verifikasi', 'PoController->verifikasiSopTahap');
$f3->route('POST /po/@id/sop/@tahap/revisi', 'PoController->revisiSopTahap');
$f3->route('POST /po/@id/sop/skip-perkembangan', 'PoController->skipSopPerkembangan');
$f3->route('POST /po/@id/map/@stage', 'PoController->approveMap');
$f3->route('POST /po/@id/rab/tambah', 'PoController->tambahRab');
$f3->route('POST /po/@id/rab/@rab_id/hapus', 'PoController->hapusRab');
$f3->route('POST /po/@id/jadwal/tambah', 'PoController->tambahJadwal');
$f3->route('POST /po/@id/jadwal/@jadwal_id/status', 'PoController->updateJadwalStatus');
$f3->route('POST /po/@id/jadwal/@jadwal_id/hapus', 'PoController->hapusJadwal');
$f3->route('POST /po/@id/evaluasi', 'PoController->updateEvaluasi');
$f3->route('POST /po/@id/laporan/upload', 'PoController->uploadLaporan');

// ==========================================
// ROUTE MODUL KONTRAK PKS
// ==========================================
$f3->route('GET /kontrak', 'KontrakController->index');
$f3->route('GET /kontrak/tambah', 'KontrakController->tambah');
$f3->route('POST /kontrak/simpan', 'KontrakController->simpan');
$f3->route('GET /kontrak/@id/edit', 'KontrakController->edit');
$f3->route('POST /kontrak/@id/update', 'KontrakController->update');
$f3->route('POST /kontrak/@id/hapus', 'KontrakController->hapus');
$f3->route('GET /po/@id/kontrak/buat', 'KontrakController->tambahDariPo');
$f3->route('POST /po/@id/kontrak/simpan', 'KontrakController->simpanDariPo');

// ==========================================
// ROUTE PENGATURAN KONFIGURASI DINAMIS & PRIVASI
// ==========================================
$f3->route('GET /config', 'ConfigController->index');
$f3->route('GET /pengaturan', 'ConfigController->index');
$f3->route('POST /config/field/@id/update', 'ConfigController->updateField');
$f3->route('POST /config/toggle-masking', 'ConfigController->toggleMasking');
$f3->route('POST /config/toggle-edit-lock', 'ConfigController->toggleEditLock');
$f3->route('POST /config/set-ketua-tim', 'ConfigController->setKetuaTim');

// ==========================================
// ROUTE MASTER DATA TIM PELAKSANA (per divisi)
// ==========================================
$f3->route('GET /master-tim-pelaksana',                       'MasterTimPelaksanaController->index');
$f3->route('POST /master-tim-pelaksana/tambah',               'MasterTimPelaksanaController->tambah');
$f3->route('POST /master-tim-pelaksana/ubah',                 'MasterTimPelaksanaController->ubah');
$f3->route('POST /master-tim-pelaksana/hapus',                'MasterTimPelaksanaController->hapus');
$f3->route('POST /master-tim-pelaksana/@id/aktif',            'MasterTimPelaksanaController->aktif');
 
// --- Jabatan Pelaksana PO (MasterJabatanPelaksanaController.php, khusus Superadmin) ---
$f3->route('GET /master-jabatan-pelaksana',                   'MasterJabatanPelaksanaController->index');
$f3->route('POST /master-jabatan-pelaksana/tambah',           'MasterJabatanPelaksanaController->tambah');
$f3->route('POST /master-jabatan-pelaksana/ubah',             'MasterJabatanPelaksanaController->ubah');
$f3->route('POST /master-jabatan-pelaksana/hapus',            'MasterJabatanPelaksanaController->hapus');
$f3->route('POST /master-jabatan-pelaksana/@id/aktif',        'MasterJabatanPelaksanaController->aktif');

// ==========================================
// ROUTE ADMIN_ORDER
// ==========================================
$f3->route('GET /admin-order', 'DashboardController->adminOrder');
$f3->route('GET /kategori-uji', 'KategoriUjiController->index');
$f3->route('POST /kategori-uji/simpan', 'KategoriUjiController->simpan');
$f3->route('POST /kategori-uji/update', 'KategoriUjiController->update');
$f3->route('POST /kategori-uji/hapus', 'KategoriUjiController->hapus');

$f3->route('GET /metode-uji', 'MetodeUjiController->index');
$f3->route('POST /metode-uji/simpan', 'MetodeUjiController->simpan');
$f3->route('POST /metode-uji/update', 'MetodeUjiController->update');
$f3->route('POST /metode-uji/hapus', 'MetodeUjiController->hapus');

$f3->route('GET /pengujian-eksternal', 'PengujianEksternalController->index');
$f3->route('POST /pengujian-eksternal/simpan', 'PengujianEksternalController->simpan');
$f3->route('POST /pengujian-eksternal/update', 'PengujianEksternalController->update');
$f3->route('POST /pengujian-eksternal/hapus', 'PengujianEksternalController->hapus');

// ==========================================
// ROUTE SURAT PENAWARAN
// ==========================================
$f3->route('GET /surat-penawaran', 'SuratPenawaranController->index');
$f3->route('GET /surat-penawaran/tambah', 'SuratPenawaranController->tambah');
$f3->route('POST /surat-penawaran/simpan', 'SuratPenawaranController->simpan');
$f3->route('GET /surat-penawaran/@id/edit', 'SuratPenawaranController->edit');
$f3->route('POST /surat-penawaran/@id/update', 'SuratPenawaranController->update');
$f3->route('POST /surat-penawaran/@id/hapus', 'SuratPenawaranController->hapus');
$f3->route('POST /surat-penawaran/@id/delete', 'SuratPenawaranController->delete');
$f3->route('GET /surat-penawaran/@id/pdf', 'SuratPenawaranController->cetakPdf');
$f3->route('GET /surat-penawaran/@id/cetak', 'SuratPenawaranController->cetakPdf');
$f3->route('GET|POST /surat-penawaran/@id/word', 'SuratPenawaranController->unduhWord');
$f3->route('GET /surat-penawaran/@id/raw-data', 'SuratPenawaranController->penawaranRawData');
$f3->route('GET /order/@id/penawaran/buat', 'SuratPenawaranController->buatDariOrder');
$f3->route('POST /order/@id/penawaran/simpan', 'SuratPenawaranController->simpanDariOrder');
$f3->route('GET /order/@id/penawaran/cetak', 'SuratPenawaranController->cetakPdf');
$f3->route('GET|POST /order/@id/penawaran/word', 'SuratPenawaranController->unduhWord');
$f3->route('GET|POST /order/@id/penawaran/preview-pdf', 'SuratPenawaranController->previewPdf');
$f3->route('GET /order/@id/penawaran/raw-data', 'SuratPenawaranController->penawaranRawData');
$f3->route('POST /order/@id/penawaran/status', 'SuratPenawaranController->updateStatusKlien');
$f3->route('POST /order/@id/penawaran/disposisi-keuangan', 'SuratPenawaranController->disposisiKeuangan');
$f3->route('POST /surat-penawaran/@id/disposisi-keuangan', 'SuratPenawaranController->disposisiKeuangan');
$f3->route('POST /surat-penawaran/@id/dokumen-deal/@jenis/upload', 'SuratPenawaranController->uploadDokumenDeal');
$f3->route('GET /surat-penawaran/@id/dokumen-deal/@jenis/preview', 'SuratPenawaranController->previewDokumenDeal');
$f3->route('GET /surat-penawaran/@id/dokumen-deal/@jenis/word', 'SuratPenawaranController->unduhDokumenDealWord');
$f3->route('POST /surat-penawaran/@id/surat-kesanggupan/upload', 'SuratPenawaranController->uploadKesanggupanBayar');
$f3->route('GET /surat-penawaran/@id/surat-kesanggupan/preview', 'SuratPenawaranController->previewKesanggupanBayar');
$f3->route('POST /order/@id/penawaran/set-lampiran-proposal', 'SuratPenawaranController->setLampiranProposal');
$f3->route('POST /surat-penawaran/@id/set-lampiran-proposal', 'SuratPenawaranController->setLampiranProposal');
$f3->route('POST /order/@id/penawaran/upload-lampiran', 'SuratPenawaranController->uploadLampiranUser');
$f3->route('POST /surat-penawaran/@id/upload-lampiran', 'SuratPenawaranController->uploadLampiranUser');
$f3->route('POST /order/@id/penawaran/hapus-lampiran', 'SuratPenawaranController->hapusLampiranUser');
$f3->route('POST /surat-penawaran/@id/hapus-lampiran', 'SuratPenawaranController->hapusLampiranUser');
$f3->route('GET /order/@id/penawaran/lampiran-user', 'SuratPenawaranController->previewLampiranUser');
$f3->route('GET /surat-penawaran/@id/lampiran-user', 'SuratPenawaranController->previewLampiranUser');

// Integrasi Surat Penawaran dari Arsip Surat Keluar (Tanpa Upload)
$f3->route('GET /surat-penawaran/@id/arsip-keluar/tersedia', 'SuratPenawaranController->daftarSuratKeluarTersedia');
$f3->route('GET /order/@id/arsip-keluar/tersedia', 'SuratPenawaranController->daftarSuratKeluarTersedia');
$f3->route('POST /surat-penawaran/@id/klaim-surat-keluar', 'SuratPenawaranController->klaimSuratKeluar');
$f3->route('POST /order/@id/klaim-surat-keluar', 'SuratPenawaranController->klaimSuratKeluar');
$f3->route('POST /surat-penawaran/@id/batal-klaim-surat-keluar', 'SuratPenawaranController->batalKlaimSuratKeluar');
$f3->route('POST /order/@id/batal-klaim-surat-keluar', 'SuratPenawaranController->batalKlaimSuratKeluar');
$f3->route('GET /arsip-surat-keluar/@id/preview', 'SuratPenawaranController->previewSuratKeluar');

// Route publik (tanpa login) untuk akses PDF Surat Penawaran dari link WhatsApp klien
$f3->route('GET /view/surat-penawaran/@file', function () use ($f3) {
    $filename = basename((string) $f3->get('PARAMS.file')); // cegah path traversal
    if ($filename === '' || $filename === '.' || $filename === '..') {
        header('HTTP/1.1 404 Not Found');
        echo 'File tidak ditemukan.';
        exit;
    }

    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $mimeMap = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];
    if (!isset($mimeMap[$ext])) {
        header('HTTP/1.1 403 Forbidden');
        echo 'Format file tidak diizinkan.';
        exit;
    }

    // Prioritas 1: arsip surat keluar sekretariat (../teruploadDocs/suratkeluar/)
    // Fallback: folder penyimpanan lokal SILOPTI (uji coba / upload langsung)
    $kandidatFolder = [
        __DIR__ . '/../teruploadDocs/suratkeluar/',
        __DIR__ . '/storage/kesanggupan_bayar/',
        __DIR__ . '/uploads/penawaran/',
    ];

    $filepath = null;
    foreach ($kandidatFolder as $folder) {
        $candidate = $folder . $filename;
        if (is_file($candidate)) {
            $filepath = $candidate;
            break;
        }
    }

    if ($filepath !== null && is_file($filepath)) {
        header('Content-Type: ' . $mimeMap[$ext]);
        header('Content-Disposition: inline; filename="' . str_replace('"', '', $filename) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($filepath));
        while (ob_get_level()) {
            ob_end_clean();
        }
        readfile($filepath);
        exit;
    }

    header('HTTP/1.1 404 Not Found');
    echo 'File tidak ditemukan.';
    exit;
});

$f3->route('GET /surat/@id', 'OrderController->showSurat');
$f3->route('GET /surat/@id/fragment', 'OrderController->showSuratFragment');
// ==========================================
// PO Kegiatan
// ==========================================
$f3->route('GET /po-kegiatan', 'PoKegiatanController->index');
$f3->route('GET /po-kegiatan/pilih', 'PoKegiatanController->pilihJenis');
$f3->route('GET /po-kegiatan/buat', 'PoKegiatanController->create');
$f3->route('GET /po-kegiatan/master/pegawai', 'PoKegiatanController->masterPegawai');          // form PO OPTI: cari pegawai yang belum ada di Master Tim Pelaksana
$f3->route('POST /po-kegiatan/master/tim', 'PoKegiatanController->masterTimTambah');              // catat pegawai ke Master Tim Pelaksana
$f3->route('POST /po-kegiatan/master/jabatan', 'PoKegiatanController->masterJabatanTambah');     // catat jabatan ke Master Jabatan Pelaksana
$f3->route('POST /po-kegiatan/simpan', 'PoKegiatanController->store');
// RAB dari file Excel: baca file (AJAX dari form PO) dan pratinjau/unduh berkas yang baru diunggah. Path sengaja tidak di bawah /po-kegiatan/@id/... supaya tidak bentrok.
$f3->route('POST /po-rab-excel/baca', 'PoKegiatanController->rabExcelBaca');
$f3->route('GET /po-rab-excel/@token', 'PoKegiatanController->rabExcelLihat');
$f3->route('GET /po-rab-excel/@token/grid', 'PoKegiatanController->rabExcelGrid');
$f3->route('GET /po-rab-excel/@token/dokumen', 'PoRabExcelLayananController->dokumen');   // isi sheet Excel untuk dokumen PO per layanan
$f3->route('POST /po-rab-excel/hitung', 'PoKegiatanController->rabExcelHitung');
$f3->route('POST /po-rab-excel/dokumen-grid', 'PoRabExcelLayananController->dokumenGrid');   // pratinjau dokumen dari isi tabel yang sedang diedit (PO Kalibrasi)
$f3->route('GET /po-rab-excel/@token/tampilan', 'PoRabExcelLayananController->tampilan');
$f3->route('POST /po-rab-excel/tampilan', 'PoRabExcelLayananController->simpanTampilan');
$f3->route('GET /po-kegiatan/@id/edit', 'PoKegiatanController->edit');
$f3->route('POST /po-kegiatan/@id/update', 'PoKegiatanController->update');
$f3->route('GET /po-kegiatan/@id/preview', 'PoKegiatanController->previewFragment');
$f3->route('POST /po-kegiatan/preview-live', 'PoKegiatanController->previewLive');
$f3->route('GET /po-kegiatan/jadwal-kolom', 'PoKegiatanController->jadwalKolom');
$f3->route('GET /po-kegiatan/@id/cetak', 'PoKegiatanController->cetak');
$f3->route('GET /po-kegiatan/@id/ttd-info', 'PoKegiatanController->ttdInfo');   // ringkasan TTD untuk dialog unduh PO (dengan / tanpa tanda tangan)
$f3->route('GET|POST /po-kegiatan/@id/unduh', 'PoKegiatanController->unduh');   // unduh PDF PO (watermark DRAFT sampai disetujui PPK BLU)
$f3->route('POST /po-kegiatan/cetak-live', 'PoKegiatanController->cetakLive');
$f3->route('GET /po-kegiatan/daftar', 'PoReviewController->index');
$f3->route('GET /po-kegiatan/daftar/data', 'PoReviewController->data');          // penyegaran daftar otomatis
$f3->route('GET /po-kegiatan/notif', 'PoReviewController->notifJson');
$f3->route('GET /po-kegiatan/@id/review', 'PoReviewController->detail');        // rincian + catatan
$f3->route('POST /po-kegiatan/@id/baca', 'PoReviewController->baca');          // tandai kiriman terbaca (dipanggil saat PO dibuka)

$f3->route('POST /po-kegiatan/@id/dibuka', 'PoReviewController->baca');          // alias route lama
$f3->route('POST /po-kegiatan/@id/catatan', 'PoReviewController->catatanTambah'); // Ketua Tim: tambah catatan (draf)
$f3->route('POST /po-kegiatan/@id/catatan/@nid', 'PoReviewController->catatanAksi');   // hapus / selesai / batalselesai / buka / batalbuka
$f3->route('POST /po-kegiatan/@id/minta-revisi', 'PoReviewController->mintaRevisi');
$f3->route('POST /po-kegiatan/@id/kirim-revisi', 'PoReviewController->kirimRevisi');
$f3->route('POST /po-kegiatan/@id/setujui', 'PoReviewController->setujui');
$f3->route('GET /po-kegiatan/@id/baseline', 'PoReviewController->baseline');   // salinan PO terakhir yang ditinjau pengguna (tanda merah perubahan)
$f3->route('POST /po-kegiatan/@id/buka-kembali', 'PoReviewController->bukaKembali');
$f3->route('GET /po-kegiatan/@id/po-ttd', 'PoReviewController->lihatPoTtd');   // tab PO TTD di slide Ketua Tim / Ketua Pelaksana
$f3->route('GET /po-kegiatan/@id/po-ttd-mitra', 'PoValidasiMitraController->lihatPoTtd');   // tab PO TTD di slide Tim Mitra
$f3->route('GET /po-ppk/@id/po-ttd', 'PoRevisiPpkController->lihatPoTtdPpk');   // tab PO TTD di slide PPK BLU
$f3->route('GET /po-kegiatan/@id/rab-excel', 'PoReviewController->rabExcel');   // pratinjau / unduh Excel RAB asli (slide review)
$f3->route('GET /po-kegiatan/@id/berkas', 'PoReviewController->berkas');         // tab Dokumen: surat kesanggupan bayar + bukti pembayaran
$f3->route('GET /po-kegiatan/@id/berkas/kesanggupan', 'PoReviewController->berkasKesanggupan');
$f3->route('GET /po-kegiatan/@id/berkas/bukti/@pid', 'PoReviewController->berkasBukti');
$f3->route('GET /po-kegiatan/@id/alur-langkah', 'OrderController->alurPoPanel');   // tab Alur di panel review: stepper alur PO + waktu pengerjaan (potongan HTML)
$f3->route('GET /po-kegiatan/@id/chat', 'PoReviewController->chatList');
$f3->route('POST /po-kegiatan/@id/chat', 'PoReviewController->chatKirim');
$f3->route('POST /po-kegiatan/@id/chat/baca', 'PoReviewController->chatBaca');

$f3->route('POST /po-humas/@id/baca', 'PoHumasController->baca');

// ===== Petunjuk Operasional (PO) -- modul TERPISAH dari PO OPTI =====
// Controller: app/controllers/petunjuk_operasional/ (namespace petunjuk_operasional)
// View      : app/views/petunjuk_operasional/<jenis_po>/
$f3->route('GET /petunjuk-operasional', 'petunjuk_operasional\PoIndexController->index');
$f3->route('GET /petunjuk-operasional/libur-nasional', 'petunjuk_operasional\PoLiburController->nasional');   // libur nasional (tb_tanggal_libur) untuk hitungan hari kerja di jadwal PO layanan
$f3->route('GET /petunjuk-operasional/penandatangan', 'petunjuk_operasional\PoPenandatanganController->daftar');   // daftar pejabat penandatangan (semua jenis PO)
$f3->route('GET /petunjuk-operasional/@layanan/@id/alur', 'petunjuk_operasional\PoIndexController->alur');   // tab Alur di slide Lihat PO (sertifikasi, pengujian, kalibrasi)
// Alur persetujuan PO layanan non-OPTI (sekarang: pengujian): Ketua Tim -> Tim Mitra -> PPK BLU -> [Kepala Balai] -> PO Aktif
$f3->route('GET /petunjuk-operasional/@layanan/@id/alur/state', 'petunjuk_operasional\PoAlurLayananController->state');
$f3->route('POST /petunjuk-operasional/@layanan/@id/alur/aksi', 'petunjuk_operasional\PoAlurLayananController->aksi');
$f3->route('POST /petunjuk-operasional/@layanan/@id/alur/catatan', 'petunjuk_operasional\PoAlurLayananController->catatan');
$f3->route('POST /petunjuk-operasional/@layanan/@id/alur/catatan/@nid/balas', 'petunjuk_operasional\PoAlurLayananController->balas');   // balasan atas catatan revisi per bagian (sama dengan Revisi PPK BLU OPTI)
$f3->route('POST /petunjuk-operasional/@layanan/@id/alur/catatan/@nid/balas/@bid', 'petunjuk_operasional\PoAlurLayananController->balasAksi');   // ubah / hapus balasan milik sendiri
$f3->route('GET /petunjuk-operasional/@layanan/@id/berkas-info', 'petunjuk_operasional\PoBerkasController->info');   // tab Alur di slide Lihat PO: status PO bertanda tangan + Laporan Akhir (sertifikasi, pengujian, kalibrasi)
$f3->route('POST /petunjuk-operasional/@layanan/@id/berkas-unggah/@jenis', 'petunjuk_operasional\PoBerkasController->unggah');   // jenis = ttd | laporan
$f3->route('GET /petunjuk-operasional/@layanan/@id/berkas-file/@jenis', 'petunjuk_operasional\PoBerkasController->lihat');
$f3->route('GET /petunjuk-operasional/@layanan/@id/berkas-penawaran/@sk', 'petunjuk_operasional\PoBerkasController->penawaran');   // surat penawaran yang diklaim PO Pendampingan (tab Berkas semua peran alur)
$f3->route('GET /petunjuk-operasional/pengujian/create', 'petunjuk_operasional\PoPengujianController->create');
$f3->route('GET /petunjuk-operasional/pengujian/order', 'petunjuk_operasional\PoPengujianController->daftarOrder');
$f3->route('GET /petunjuk-operasional/pengujian/review', 'petunjuk_operasional\PoPengujianController->review');
$f3->route('POST /petunjuk-operasional/pengujian/simpan', 'petunjuk_operasional\PoPengujianController->simpan');
$f3->route('POST /petunjuk-operasional/pengujian/preview-live', 'petunjuk_operasional\PoPengujianController->previewLive');
$f3->route('POST /petunjuk-operasional/pengujian/cetak-live', 'petunjuk_operasional\PoPengujianController->cetakLive');
$f3->route('GET /petunjuk-operasional/pengujian/jadwal-kolom', 'petunjuk_operasional\PoPengujianController->jadwalKolom');
$f3->route('GET /petunjuk-operasional/pengujian/surat-keluar', 'petunjuk_operasional\PoPengujianController->daftarSurat');          // arsip surat keluar sekretariat yang belum diklaim (JSON)
$f3->route('POST /petunjuk-operasional/pengujian/surat-keluar/klaim', 'petunjuk_operasional\PoPengujianController->klaimSurat');     // klaim surat penawaran untuk satu order pengujian
$f3->route('POST /petunjuk-operasional/pengujian/surat-keluar/batal', 'petunjuk_operasional\PoPengujianController->batalKlaimSurat'); // batal klaim
$f3->route('GET /petunjuk-operasional/pengujian/master/pegawai', 'petunjuk_operasional\PoPengujianController->masterPegawai');       // cari pegawai (tb_arsipuser) yang belum ada di Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/pengujian/master/tim', 'petunjuk_operasional\PoPengujianController->masterTimTambah');         // catat pegawai ke Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/pengujian/master/jabatan', 'petunjuk_operasional\PoPengujianController->masterJabatanTambah'); // catat jabatan ke Master Jabatan Pelaksana
$f3->route('GET /petunjuk-operasional/pengujian/@id/edit', 'petunjuk_operasional\PoPengujianController->edit');
$f3->route('GET /petunjuk-operasional/pengujian/@id/lihat', 'petunjuk_operasional\PoPengujianController->lihat');
$f3->route('GET /petunjuk-operasional/pengujian/@id/preview', 'petunjuk_operasional\PoPengujianController->previewTersimpan');   // fragmen dokumen untuk modal pratinjau Daftar PO
$f3->route('GET /petunjuk-operasional/pengujian/@id/cetak', 'petunjuk_operasional\PoPengujianController->cetakTersimpan');        // PDF PO tersimpan
$f3->route('GET /petunjuk-operasional/pengujian/@id/berkas', 'petunjuk_operasional\PoPengujianController->berkas');   // tab Berkas di slide Lihat PO (JSON)
$f3->route('POST /petunjuk-operasional/pengujian/@id/update', 'petunjuk_operasional\PoPengujianController->update');
$f3->route('GET /petunjuk-operasional/kalibrasi/create', 'petunjuk_operasional\PoKalibrasiController->create');
$f3->route('POST /petunjuk-operasional/kalibrasi/simpan', 'petunjuk_operasional\PoKalibrasiController->simpan');
$f3->route('GET /petunjuk-operasional/kalibrasi/@id/edit', 'petunjuk_operasional\PoKalibrasiController->edit');
$f3->route('GET /petunjuk-operasional/kalibrasi/@id/lihat', 'petunjuk_operasional\PoKalibrasiController->lihat');
$f3->route('GET /petunjuk-operasional/kalibrasi/@id/berkas', 'petunjuk_operasional\PoKalibrasiController->berkas');   // tab Berkas di slide Lihat PO (JSON)
$f3->route('POST /petunjuk-operasional/kalibrasi/@id/update', 'petunjuk_operasional\PoKalibrasiController->update');
$f3->route('GET /petunjuk-operasional/kalibrasi/surat-keluar', 'petunjuk_operasional\PoKalibrasiController->daftarSurat');          // arsip surat keluar sekretariat yang belum diklaim (JSON)
$f3->route('POST /petunjuk-operasional/kalibrasi/surat-keluar/klaim', 'petunjuk_operasional\PoKalibrasiController->klaimSurat');     // klaim surat penawaran untuk satu order kalibrasi
$f3->route('POST /petunjuk-operasional/kalibrasi/surat-keluar/batal', 'petunjuk_operasional\PoKalibrasiController->batalKlaimSurat'); // batal klaim
$f3->route('GET /petunjuk-operasional/kalibrasi/master/pegawai', 'petunjuk_operasional\PoKalibrasiController->masterPegawai');       // cari pegawai (tb_arsipuser) yang belum ada di Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/kalibrasi/master/tim', 'petunjuk_operasional\PoKalibrasiController->masterTimTambah');         // catat pegawai ke Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/kalibrasi/master/jabatan', 'petunjuk_operasional\PoKalibrasiController->masterJabatanTambah'); // catat jabatan ke Master Jabatan Pelaksana
$f3->route('GET /petunjuk-operasional/kalibrasi/order', 'petunjuk_operasional\PoKalibrasiController->daftarOrder');   // daftar order kalibrasi untuk modal pilih order (JSON)
$f3->route('GET /petunjuk-operasional/sertifikasi/create', 'petunjuk_operasional\PoSertifikasiController->create');
$f3->route('GET /petunjuk-operasional/sertifikasi/order', 'petunjuk_operasional\PoSertifikasiController->daftarOrder');
$f3->route('GET /petunjuk-operasional/sertifikasi/jadwal-kolom', 'petunjuk_operasional\PoSertifikasiController->jadwalKolom');
$f3->route('GET /petunjuk-operasional/sertifikasi/review', 'petunjuk_operasional\PoSertifikasiController->review');
$f3->route('GET /petunjuk-operasional/sertifikasi/review/data', 'petunjuk_operasional\PoSertifikasiController->reviewData');   // daftar review terbaru (JSON)
$f3->route('POST /petunjuk-operasional/sertifikasi/simpan', 'petunjuk_operasional\PoSertifikasiController->simpan');
$f3->route('GET /petunjuk-operasional/sertifikasi/@id/edit', 'petunjuk_operasional\PoSertifikasiController->edit');
$f3->route('GET /petunjuk-operasional/sertifikasi/@id/lihat', 'petunjuk_operasional\PoSertifikasiController->lihat');
$f3->route('POST /petunjuk-operasional/sertifikasi/@id/update', 'petunjuk_operasional\PoSertifikasiController->update');
$f3->route('GET /petunjuk-operasional/sertifikasi/surat-keluar', 'petunjuk_operasional\PoSertifikasiController->daftarSurat');          // arsip surat keluar sekretariat yang belum diklaim (surat penawaran)
$f3->route('POST /petunjuk-operasional/sertifikasi/surat-keluar/klaim', 'petunjuk_operasional\PoSertifikasiController->klaimSurat');     // klaim surat penawaran untuk satu order sertifikasi
$f3->route('POST /petunjuk-operasional/sertifikasi/surat-keluar/batal', 'petunjuk_operasional\PoSertifikasiController->batalKlaimSurat'); // batal klaim
$f3->route('GET /petunjuk-operasional/sertifikasi/master/pegawai', 'petunjuk_operasional\PoSertifikasiController->masterPegawai');       // cari pegawai (tb_arsipuser) yang belum ada di Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/sertifikasi/master/tim', 'petunjuk_operasional\PoSertifikasiController->masterTimTambah');         // catat pegawai ke Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/sertifikasi/master/jabatan', 'petunjuk_operasional\PoSertifikasiController->masterJabatanTambah'); // catat jabatan ke Master Jabatan Pelaksana
$f3->route('GET /petunjuk-operasional/pendampingan/create', 'petunjuk_operasional\PoPendampinganController->create');
$f3->route('POST /petunjuk-operasional/pendampingan/simpan', 'petunjuk_operasional\PoPendampinganController->simpan');
$f3->route('POST /petunjuk-operasional/pendampingan/cetak-pdf', 'petunjuk_operasional\PoPendampinganController->cetakPdf');   // unduh PDF PO Pendampingan Teknis langsung (Dompdf, watermark DRAFT sampai PO Aktif)
$f3->route('GET /petunjuk-operasional/pendampingan/@id/edit', 'petunjuk_operasional\PoPendampinganController->edit');
$f3->route('GET /petunjuk-operasional/pendampingan/@id/lihat', 'petunjuk_operasional\PoPendampinganController->lihat');
$f3->route('POST /petunjuk-operasional/pendampingan/@id/update', 'petunjuk_operasional\PoPendampinganController->update');
$f3->route('GET /petunjuk-operasional/pendampingan/surat-keluar', 'petunjuk_operasional\PoPendampinganController->daftarSurat');          // arsip surat keluar sekretariat yang belum diklaim (JSON)
$f3->route('POST /petunjuk-operasional/pendampingan/surat-keluar/klaim', 'petunjuk_operasional\PoPendampinganController->klaimSurat');     // klaim surat penawaran untuk satu order pendampingan
$f3->route('POST /petunjuk-operasional/pendampingan/surat-keluar/batal', 'petunjuk_operasional\PoPendampinganController->batalKlaimSurat'); // batal klaim
$f3->route('GET /petunjuk-operasional/pendampingan/master/pegawai', 'petunjuk_operasional\PoPendampinganController->masterPegawai');       // cari pegawai (tb_arsipuser) yang belum ada di Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/pendampingan/master/tim', 'petunjuk_operasional\PoPendampinganController->masterTimTambah');         // catat pegawai ke Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/pendampingan/master/jabatan', 'petunjuk_operasional\PoPendampinganController->masterJabatanTambah'); // catat jabatan ke Master Jabatan Pelaksana
$f3->route('GET /petunjuk-operasional/pendampingan/order', 'petunjuk_operasional\PoPendampinganController->daftarOrder');   // daftar order pendampingan (tb_arsip_pelatihan) untuk modal pilih order (JSON)
$f3->route('GET /petunjuk-operasional/konsultasi/create', 'petunjuk_operasional\PoKonsultasiController->create');
$f3->route('GET /petunjuk-operasional/inspeksi/create', 'petunjuk_operasional\PoInspeksiController->create');
$f3->route('POST /petunjuk-operasional/inspeksi/simpan', 'petunjuk_operasional\PoInspeksiController->simpan');
$f3->route('GET /petunjuk-operasional/inspeksi/@id/edit', 'petunjuk_operasional\PoInspeksiController->edit');
$f3->route('GET /petunjuk-operasional/inspeksi/@id/lihat', 'petunjuk_operasional\PoInspeksiController->lihat');
$f3->route('GET /petunjuk-operasional/inspeksi/@id/berkas', 'petunjuk_operasional\PoInspeksiController->berkas');   // tab Berkas di slide Lihat PO (JSON)
$f3->route('POST /petunjuk-operasional/inspeksi/@id/update', 'petunjuk_operasional\PoInspeksiController->update');
$f3->route('GET /petunjuk-operasional/inspeksi/surat-keluar', 'petunjuk_operasional\PoInspeksiController->daftarSurat');          // arsip surat keluar sekretariat yang belum diklaim (JSON)
$f3->route('POST /petunjuk-operasional/inspeksi/surat-keluar/klaim', 'petunjuk_operasional\PoInspeksiController->klaimSurat');     // klaim surat penawaran untuk satu order inspeksi
$f3->route('POST /petunjuk-operasional/inspeksi/surat-keluar/batal', 'petunjuk_operasional\PoInspeksiController->batalKlaimSurat'); // batal klaim
$f3->route('GET /petunjuk-operasional/inspeksi/master/pegawai', 'petunjuk_operasional\PoInspeksiController->masterPegawai');          // cari pegawai (tb_arsipuser) yang belum ada di Master Tim Pelaksana Inspeksi
$f3->route('POST /petunjuk-operasional/inspeksi/master/tim', 'petunjuk_operasional\PoInspeksiController->masterTimTambah');            // catat pegawai ke Master Tim Pelaksana Inspeksi
$f3->route('POST /petunjuk-operasional/inspeksi/master/jabatan', 'petunjuk_operasional\PoInspeksiController->masterJabatanTambah');   // catat jabatan ke Master Jabatan Pelaksana Inspeksi
$f3->route('GET /petunjuk-operasional/inspeksi/order', 'petunjuk_operasional\PoInspeksiController->daftarOrder');   // daftar order inspeksi (sil2020.tb_inspeksi_arsip) untuk modal pilih order (JSON)
// ---- PO KONSULTANSI (dari satu surat penawaran; tanpa tabel baru; mode gabung / berdiri sendiri: lihat app/models/KonsultansiMode.php) ----
$f3->route('GET /petunjuk-operasional/konsultansi/create', 'petunjuk_operasional\PoKonsultansiController->create');
$f3->route('POST /petunjuk-operasional/konsultansi/simpan', 'petunjuk_operasional\PoKonsultansiController->simpan');
$f3->route('POST /petunjuk-operasional/konsultansi/preview-live', 'petunjuk_operasional\PoKonsultansiController->previewLive');   // pratinjau dokumen dari isian form
$f3->route('POST /petunjuk-operasional/konsultansi/cetak-live', 'petunjuk_operasional\PoKonsultansiController->cetakLive');         // PDF dari isian form
$f3->route('GET /petunjuk-operasional/konsultansi/surat-keluar', 'petunjuk_operasional\PoKonsultansiController->daftarSurat');   // surat penawaran yang boleh dipilih (JSON)
$f3->route('GET /petunjuk-operasional/konsultansi/mode', 'petunjuk_operasional\PoKonsultansiController->modeStatus');             // Superadmin: status mode + pemeriksaan (JSON)
$f3->route('POST /petunjuk-operasional/konsultansi/mode', 'petunjuk_operasional\PoKonsultansiController->modeUbah');              // Superadmin: ganti mode gabung / berdiri sendiri
$f3->route('GET /petunjuk-operasional/konsultansi/master/pegawai', 'petunjuk_operasional\PoKonsultansiController->masterPegawai');
$f3->route('POST /petunjuk-operasional/konsultansi/master/tim', 'petunjuk_operasional\PoKonsultansiController->masterTimTambah');
$f3->route('POST /petunjuk-operasional/konsultansi/master/jabatan', 'petunjuk_operasional\PoKonsultansiController->masterJabatanTambah');
$f3->route('GET /petunjuk-operasional/konsultansi/@id/edit', 'petunjuk_operasional\PoKonsultansiController->edit');
$f3->route('GET /petunjuk-operasional/konsultansi/@id/lihat', 'petunjuk_operasional\PoKonsultansiController->lihat');
$f3->route('GET /petunjuk-operasional/konsultansi/@id/pdf', 'petunjuk_operasional\PoKonsultansiController->pdf');   // PDF dokumen PO tersimpan
$f3->route('GET /petunjuk-operasional/konsultansi/@id/berkas', 'petunjuk_operasional\PoKonsultansiController->berkas');
$f3->route('POST /petunjuk-operasional/konsultansi/@id/update', 'petunjuk_operasional\PoKonsultansiController->update');
$f3->route('GET /petunjuk-operasional/uji-profisiensi/create', 'petunjuk_operasional\PoUjiProfisiensiController->create');
$f3->route('POST /petunjuk-operasional/uji-profisiensi/simpan', 'petunjuk_operasional\PoUjiProfisiensiController->simpan');
$f3->route('GET /petunjuk-operasional/uji-profisiensi/@id/edit', 'petunjuk_operasional\PoUjiProfisiensiController->edit');
$f3->route('GET /petunjuk-operasional/uji-profisiensi/@id/lihat', 'petunjuk_operasional\PoUjiProfisiensiController->lihat');
$f3->route('GET /petunjuk-operasional/uji-profisiensi/@id/berkas', 'petunjuk_operasional\PoUjiProfisiensiController->berkas');   // tab Berkas di slide Lihat PO (JSON)
$f3->route('POST /petunjuk-operasional/uji-profisiensi/@id/update', 'petunjuk_operasional\PoUjiProfisiensiController->update');
$f3->route('GET /petunjuk-operasional/uji-profisiensi/surat-keluar', 'petunjuk_operasional\PoUjiProfisiensiController->daftarSurat');          // arsip surat keluar sekretariat yang belum diklaim (JSON)
$f3->route('POST /petunjuk-operasional/uji-profisiensi/surat-keluar/klaim', 'petunjuk_operasional\PoUjiProfisiensiController->klaimSurat');     // klaim surat penawaran untuk satu order uji profisiensi
$f3->route('POST /petunjuk-operasional/uji-profisiensi/surat-keluar/batal', 'petunjuk_operasional\PoUjiProfisiensiController->batalKlaimSurat'); // batal klaim
$f3->route('GET /petunjuk-operasional/uji-profisiensi/master/pegawai', 'petunjuk_operasional\PoUjiProfisiensiController->masterPegawai');       // cari pegawai (tb_arsipuser) yang belum ada di Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/uji-profisiensi/master/tim', 'petunjuk_operasional\PoUjiProfisiensiController->masterTimTambah');         // catat pegawai ke Master Tim Pelaksana
$f3->route('POST /petunjuk-operasional/uji-profisiensi/master/jabatan', 'petunjuk_operasional\PoUjiProfisiensiController->masterJabatanTambah'); // catat jabatan ke Master Jabatan Pelaksana
$f3->route('GET /petunjuk-operasional/uji-profisiensi/order', 'petunjuk_operasional\PoUjiProfisiensiController->daftarOrder');   // daftar order uji profisiensi (sil2020.tb_ujiprofisiensi) untuk modal pilih order (JSON)

// ==========================================
// SURAT PENAWARAN MITRA
// ==========================================
$f3->route('GET /surat-penawaran-mitra', 'SuratPenawaranMitraController->index');
$f3->route('GET /surat-penawaran-mitra/tambah', 'SuratPenawaranMitraController->create');
$f3->route('POST /surat-penawaran-mitra/simpan', 'SuratPenawaranMitraController->store');
$f3->route('GET /surat-penawaran-mitra/@id/edit', 'SuratPenawaranMitraController->edit');
$f3->route('POST /surat-penawaran-mitra/@id/update', 'SuratPenawaranMitraController->update');
$f3->route('POST /surat-penawaran-mitra/@id/hapus', 'SuratPenawaranMitraController->delete');
// ==========================================
// ROUTE MODUL SURAT MASUK (INTEGRASI SEKRETARIAT)
// ==========================================
$f3->route('GET /surat-masuk', 'SuratMasukController->index');
$f3->route('POST /surat-masuk/klaim', 'SuratMasukController->klaim');
$f3->route('POST /surat-masuk/batal', 'SuratMasukController->batalKlaim');
$f3->route('POST /surat-masuk/tolak', 'SuratMasukController->tolak');
$f3->route('GET /surat-masuk/@id/pdf', 'SuratMasukController->previewPdf');
$f3->route('GET /surat-masuk/@id/raw-data', 'SuratMasukController->suratRawData');
$f3->route('GET /surat-masuk/@id/detail', 'SuratMasukController->detailJson');

// ==========================================
// ROUTE SIMULASI SEKRETARIAT (DEMO PRESENTASI)
// ==========================================
$f3->route('GET /simulasi-sekretariat', 'SuratMasukController->simulasiSekretariat');
$f3->route('POST /simulasi-sekretariat/kirim', 'SuratMasukController->kirimSimulasi');
$f3->route('POST /simulasi-sekretariat/@id/hapus', 'SuratMasukController->hapusSimulasi');

// ==========================================
// ROUTE STATIC SERVE UPLOADS SURAT MASUK (FALLBACK)
// ==========================================
$f3->route('GET /uploads/surat_masuk/@filename', function($f3, $params) {
    if (empty($_SESSION['user_id'])) {
        $f3->error(403, 'Akses ditolak: Anda harus login untuk mengakses berkas surat masuk.');
        return;
    }
    $ctrlGuard = new SuratMasukController();
    if (!$ctrlGuard->hasPermission('surat_masuk:view') && !$ctrlGuard->hasPermission('order:view')) {
        $f3->error(403, 'Akses ditolak: Anda tidak memiliki izin melihat berkas surat masuk.');
        return;
    }
    $file = 'uploads/surat_masuk/' . basename($params['filename']);
    if (file_exists($file)) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . basename($file) . '"');
        readfile($file);
        exit;
    }
    // If not found, look up by filename in surat_masuk table and serve via dynamic previewPdf
    $db = $f3->get('DB');
    $row = $db->exec("SELECT id FROM surat_masuk WHERE file_path LIKE ? LIMIT 1", ['%' . $params['filename'] . '%']);
    if (!empty($row[0]['id'])) {
        $ctrl = new SuratMasukController();
        $ctrl->previewPdf($f3, ['id' => $row[0]['id']]);
        return;
    }
    $f3->error(404, 'Berkas surat tidak ditemukan.');
});

// ==========================================
// ROUTE PUSAT NOTIFIKASI & FLOATING MESSAGE
// ==========================================
$f3->route('GET /notifikasi', 'NotificationController->index');
$f3->route('GET /notifikasi/unread', 'NotificationController->getUnread');
$f3->route('GET /cron/wa-queue', 'NotificationController->processWaQueue');
$f3->route('POST /notifikasi/mark-read/@id', 'NotificationController->markRead');
$f3->route('POST /notifikasi/mark-all-read', 'NotificationController->markAllRead');

// ==========================================
// ROUTE WEB PUSH NOTIFICATION (desktop) -- revisi PO Keuangan ke Ketua Pelaksana
// [PENTING] Path Service Worker SENGAJA tanpa ekstensi ".js" (bukan "/sw.js") --
// PHP built-in dev server (php -S) nganggep path berakhiran ".js" sebagai file
// statis dan langsung 404 duluan TANPA pernah masuk ke index.php/router F3 kalau
// file fisiknya gak ada. Browser gak masalah daftar Service Worker dari path tanpa
// ekstensi, asal Content-Type response-nya "application/javascript" (sudah diatur
// di PushController::serviceWorker()).
// ==========================================
$f3->route('GET /service-worker', 'PushController->serviceWorker');
$f3->route('POST /push/subscribe', 'PushController->subscribe');
$f3->route('POST /push/unsubscribe', 'PushController->unsubscribe');

// ==========================================
// pks (Kontrak / Perjanjian Kerja Sama)
// ==========================================
$f3->route('GET /pks',               'PksKontrakController->index');
$f3->route('GET /pks/@id/form',      'PksKontrakController->form');
$f3->route('GET /pks/@id/po-ttd',    'PksKontrakController->poTtd');       // slide "Lihat PO": PO bertanda tangan milik kontrak ini
$f3->route('POST /pks/@id/ttd',      'PksKontrakController->unggahTtd');   // Humas mengunggah PKS yang sudah ditandatangani (PDF) dari daftar PKS
$f3->route('POST /pks/@id/baca',     'PksKontrakController->baca');        // Humas membuka "Lihat PO" di daftar PKS: catat waktu baca (dipakai Map Kendali)
$f3->route('GET /pks/@id/cek-nomor', 'PksKontrakController->cekNomor');   // cek bentrok nomor urut (urut + bulan + tahun) saat mengetik
$f3->route('POST /pks/@id/simpan',   'PksKontrakController->simpan');
$f3->route('POST /pks/@id/selesai',  'PksKontrakController->selesai');
$f3->route('GET /pks/@id/unduh',     'PksKontrakController->unduh');
$f3->route('GET /pks/@id/pdf',       'PksKontrakController->pdf');
$f3->route('GET /pks/@id/logo',      'PksKontrakController->logo');
$f3->route('POST /pks/@id/logo-link', 'PksKontrakController->logoLink');   // ambil logo klien dari link gambar
// Rute BARU: @id = id ORDER (PKS dibuat sesudah Surat Penawaran DEAL, sebelum PO). Rute lama di atas (@id = id PO) tetap jalan untuk tautan di halaman PO.
$f3->route('GET /pks/o/@id/form',      'PksKontrakController->form');
$f3->route('GET /pks/o/@id/po-ttd',    'PksKontrakController->poTtd');       // slide "Lihat PO": PO bertanda tangan milik kontrak ini
$f3->route('POST /pks/o/@id/ttd',      'PksKontrakController->unggahTtd');   // Humas mengunggah PKS yang sudah ditandatangani (PDF) dari daftar PKS
$f3->route('POST /pks/o/@id/baca',     'PksKontrakController->baca');        // Humas membuka "Lihat PO" di daftar PKS: catat waktu baca (dipakai Map Kendali)
$f3->route('GET /pks/o/@id/cek-nomor', 'PksKontrakController->cekNomor');   // cek bentrok nomor urut (urut + bulan + tahun) saat mengetik
$f3->route('POST /pks/o/@id/simpan',   'PksKontrakController->simpan');
$f3->route('POST /pks/o/@id/selesai',  'PksKontrakController->selesai');
$f3->route('GET /pks/o/@id/unduh',     'PksKontrakController->unduh');
$f3->route('GET /pks/o/@id/pdf',       'PksKontrakController->pdf');
$f3->route('GET /pks/o/@id/logo',      'PksKontrakController->logo');
$f3->route('POST /pks/o/@id/logo-link', 'PksKontrakController->logoLink');   // ambil logo klien dari link gambar

// pks-mitra (menu PKS untuk Tim Mitra: lihat/cetak PKS dari Humas, upload PKS bertanda tangan klien)
$f3->route('GET /pks-mitra',                'PksMitraController->index');
$f3->route('POST /pks-mitra/@id/baca',      'PksMitraController->baca');      // PKS dibuka (sekali)
$f3->route('POST /pks-mitra/@id/cetak',     'PksMitraController->cetak');     // PKS dicetak / diunduh (sekali)
$f3->route('POST /pks-mitra/@id/upload',    'PksMitraController->upload');    // PKS bertanda tangan klien (PDF, atau foto digabung jadi PDF)
$f3->route('GET /pks-mitra/@id/ttd',        'PksMitraController->ttd');       // buka / unduh PKS bertanda tangan
$f3->route('POST /pks-mitra/o/@id/baca',    'PksMitraController->baca');      // rute baru: @id = id ORDER
$f3->route('POST /pks-mitra/o/@id/cetak',   'PksMitraController->cetak');
$f3->route('POST /pks-mitra/o/@id/upload',  'PksMitraController->upload');
$f3->route('GET /pks-mitra/o/@id/ttd',      'PksMitraController->ttd');

// Alamat lama /kontrak diarahkan ke /pks (query string ikut dibawa: ?tab=..., ?pesan=...).
// Hanya rute milik halaman PKS; rute KontrakController lama (/kontrak/tambah, /kontrak/@id/edit, dst.) tidak disentuh.
$f3->route('GET /kontrak', function ($f3) {
    $qs = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
    $f3->reroute('/pks' . $qs, true);
});
$f3->route('GET /kontrak/@id/form', function ($f3, $p) {
    $qs = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
    $f3->reroute('/pks/' . (int) $p['id'] . '/form' . $qs, true);
});
// Alias POST lama supaya halaman yang masih terbuka (belum direfresh) tetap bisa menyimpan.
$f3->route('POST /kontrak/@id/simpan',  'PksKontrakController->simpan');
$f3->route('POST /kontrak/@id/selesai', 'PksKontrakController->selesai');
$f3->route('GET /kontrak/@id/unduh',    'PksKontrakController->unduh');
$f3->route('GET /kontrak/@id/pdf',      'PksKontrakController->pdf');
$f3->route('GET /kontrak/@id/logo',     'PksKontrakController->logo');

// Performa: kompres (gzip) halaman HTML / JSON yang besar. Server bawaan PHP (php -S) tidak mengompres sendiri, sehingga satu halaman Daftar PO ±700 KB
// dikirim utuh. Aturan pengaman: hanya GET, hanya bila browser menerima gzip, hanya satu kali kirim utuh, dan tidak pernah menyentuh unduhan berkas
// (yang memakai Content-Length / Content-Disposition, atau mengosongkan buffer lebih dulu seperti readfile di atas). Bila ada yang tidak cocok, keluaran dikirim apa adanya.
if (PHP_SAPI !== 'cli' && function_exists('gzencode') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && stripos((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false
    && !ini_get('zlib.output_compression')) {   // (php.ini bisa sudah punya output_buffering; buffer ini ditumpuk di atasnya)
    ob_start(function ($buf, $fase) {
        if (!(($fase & PHP_OUTPUT_HANDLER_START) && ($fase & PHP_OUTPUT_HANDLER_FINAL))) { return false; }   // pembilasan di tengah jalan: kirim apa adanya
        if (strlen($buf) < 4096 || headers_sent()) { return false; }
        $ct = '';
        foreach (headers_list() as $h) {
            $l = strtolower($h);
            if (strpos($l, 'content-type:') === 0) { $ct = $l; }
            elseif (strpos($l, 'content-encoding:') === 0 || strpos($l, 'content-length:') === 0 || strpos($l, 'content-disposition:') === 0) { return false; }
        }
        if ($ct !== '' && strpos($ct, 'text/html') === false && strpos($ct, 'application/json') === false) { return false; }
        $z = gzencode($buf, 5);
        if ($z === false || strlen($z) >= strlen($buf)) { return false; }
        header('Content-Encoding: gzip');
        header('Vary: Accept-Encoding');
        return $z;
    });
}

// Jalankan Fat-Free Framework Router
$f3->run();
