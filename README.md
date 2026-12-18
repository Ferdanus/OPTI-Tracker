# SILOPTI — Sistem Informasi Layanan OPTI BBSPJIS

> **Sistem Optimalisasi Pemanfaatan Teknologi Industri (OPTI Selulosa & OPTI Lingkungan) + Modul Petunjuk Operasional (PO)**  
> Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa (**BBSPJIS**) — Kementerian Perindustrian RI.

---

## Ringkasan Teknis

| Komponen | Spesifikasi |
|---|---|
| **Bahasa & Runtime** | PHP `7.2.x` *(teruji pada PHP 7.2.33, kompatibel hingga PHP 7.4+)* |
| **Framework** | Fat-Free Framework (F3) — `lib/` & dependensi Composer di `vendor/` |
| **Database Utama** | MySQL / MariaDB — `silopti2026` / `SILOPTI` *(dinamis mengikuti `dbname` di `config.ini` — transaksi, alur OPTI 11 tahap, PO, PKS, BAST, dashboard)* |
| **Database Master** | MySQL / MariaDB — `sil2020` *(master pegawai `tb_arsipuser`, pelanggan `tb_customer`, arsip surat masuk `tb_arsipsurat` & surat keluar `tb_surat_keluar` SIP PISAN)* |
| **Autentikasi** | SSO lintas folder SIP PISAN (`MYAPPSESSION`) + validasi real-time `tb_arsipuser.status` & `si_opti` *(Superadmin Utama: `id_user = 1`)* |
| **Web Server** | Apache dengan `mod_rewrite` aktif (`.htaccess` proteksi file sensitif) |

---

## Alur Bisnis Layanan OPTI (11 Tahap)

Setelah **Tahap 5 (Surat Penawaran)** berstatus **DEAL**, **Tahap 6 (Kontrak PKS)**, **Tahap 7 (Pembayaran / SKB)**, dan **Tahap 8 (Data Sampel & Aktivasi SPM)** langsung terbuka **paralel**:

- **OPTI Selulosa (Opsi A)**: SPM (Tahap 8) dapat diaktifkan cukup dengan **2 prasyarat wajib** (**Pembayaran Lunas / Termin DP / SKB** + **Data Sampel**). **Kontrak PKS (Tahap 6)** dapat berjalan menyusul secara paralel, namun **tetap wajib selesai sebelum BAST (Tahap 11)**.
- **OPTI Lingkungan**: Aktivasi SPM (Tahap 8) tetap mewajibkan **3 prasyarat lengkap** (**Pembayaran Lunas / Termin DP / SKB** + **Data Sampel** + **Kontrak PKS**).
- **Pembayaran Termin (DP) & Surat Kesanggupan Bayar (SKB)**: Pembayaran **Termin 1 / DP (mis. 40%, tanpa SKB)** maupun **SKB terverifikasi Keuangan** langsung membuka **Aktivasi SPM (Tahap 8)** dan **Penerbitan & Verifikasi PO (Tahap 9)**. Tim Keuangan tetap dapat mencatat pelunasan termin berikutnya hingga **Lunas (100%)** kapan saja, termasuk setelah BAST selesai.
- **Profil Pelanggan & Alamat per Order**: Data master perusahaan (`sil2020.tb_customer`) bersifat *read-only* agar aman bagi layanan lain. **PIC Surat**, **No. HP / WA PIC Surat**, dan **Alamat Kantor / Pabrik** dapat disesuaikan khusus per order (`order_layanan.pic_klien`, `telepon_pic_klien`, `alamat_klien`) dan otomatis mengalir ke **Surat Penawaran, PKS, PO, dan BAST**.

```mermaid
flowchart LR
    T1["1. Surat Masuk & Klaim"] --> T2["2. Form Pelayanan & Pilih Divisi"]
    T2 --> T3["3. Tinjauan Permintaan & PIC Proposal"]
    T3 --> T4["4. Proposal Teknis & Biaya"]
    T4 --> T5["5. Surat Penawaran Resmi (DEAL)"]
    T5 --> T6["6. Kontrak PKS (Paralel)"]
    T5 --> T7["7. Pembayaran / SKB (Paralel)"]
    T5 --> T8["8. Data Sampel & Aktivasi SPM (Paralel)"]
    T7 --> T8
    T6 -. "Wajib SPM (Lingkungan) / Menyusul sblm BAST (Selulosa)" .-> T8
    T8 --> T9["9. PO Kegiatan & Verifikasi Berjenjang"]
    T9 --> T10["10. Laporan Akhir"]
    T10 --> T11["11. BAST & Selesai"]
    T6 --> T11
```

---

## Struktur Direktori Utama

| Path | Jenis | Fungsi / Isi |
|---|:---:|---|
| `index.php` | File | Entry point utama, konfigurasi session `MYAPPSESSION`, dan seluruh routing Fat-Free Framework |
| `config.ini` | File | Konfigurasi `DEBUG`, koneksi 2 database, WhatsApp Gateway (`wanotif`/`gowa`), SSO SIP PISAN, & Web Push VAPID |
| `.htaccess` | File | `DirectoryIndex index.php`, `Options -Indexes`, blokir akses HTTP langsung ke `config.ini`, `.sql`, & folder internal, serta rewrite rule ke `index.php` |
| `app/controllers/` | Folder | Seluruh controller aplikasi per modul + submodul `petunjuk_operasional/` |
| `app/models/` | Folder | Model query database, generator dokumen PDF/DOCX, notifikasi, & layanan WhatsApp |
| `app/helpers/` | Folder | Helper database (`OptiDatabase.php`), library FPDF/FPDI, & skrip konversi Word/PDF |
| `app/views/` | Folder | Template tampilan HTML (Fat-Free Framework) termasuk layout global `layout.html` |
| `public/` | Folder | Aset statis (`css/`, `js/`, `img/`, `photo/`, `template-rab/`, `uploads/`) |
| `storage/` | Folder | Template DOCX produksi (`templates/`), gambar TTD digital (`ttd/`), & output berkas PO/PKS/BAST/Laporan Akhir |
| `uploads/` | Folder | File unggahan per tahap (surat masuk, bukti bayar, bukti sampel, penawaran, profil) |
| `tmp/` | Folder | Cache template Fat-Free Framework & konversi sementara (`tmp/preview_word/`) |
| `lib/` & `vendor/` | Folder | Core Fat-Free Framework (`lib/`) & library Composer (`PhpSpreadsheet`, `FPDF/FPDI`, `PhpWord`, dll.) |

---

## Peta Tabel Database (`silopti2026` & `sil2020`)

| Kelompok Modul | Database | Daftar Tabel Utama |
|---|:---:|---|
| **Master Pegawai, Pelanggan & Surat** | `sil2020` | `tb_arsipuser` *(kolom `si_opti`, `no_hp`)*, `tb_customer` *(kolom `id_layanan_optimalisasi`, `contactperson_opti`, `nohpcontactperson_opti`)*, `tb_arsipsurat`, `tb_surat_keluar` *(kolom `dipilih_opti`, `tgl_klaim`, `id_user_klaim`, `id_order_klaim`)*, `tb_proses_bisnis_surat_keluar` *(nomor urut MS)*, `mst_penandatangan_lhu` |
| **Order, Kelayakan & Proposal (Tahap 1–4)** | `silopti2026` | `order_layanan` *(termasuk `pic_klien`, `telepon_pic_klien`, `alamat_klien`, `tanggal_spm_draft`, `tgl_prasyarat_bayar`, `tgl_prasyarat_pks`, `file_bukti_sampel`, `laporan_akhir_file`)*, `opti_tinjauan_kelayakan`, `opti_proposal_riset`, `opti_kalkulasi_uji_lingkungan`, `opti_stage_audit`, `opti_activity_log` |
| **Surat Penawaran, PKS & Pembayaran (Tahap 5–7)** | `silopti2026` | `tb_surat_penawaran` *(termasuk `kata_penyambung`, `tabel_rincian_json`, `surat_kesanggupan_bayar`)*, `pks_kontrak`, `pks_nomor_urut`, `pks_dibaca`, `opti_invoice`, `opti_pembayaran` |
| **SPM, PO Kegiatan & RAB (Tahap 8–9)** | `silopti2026` | `po_kegiatan`, `po_baseline`, `po_nomor_urut`, `po_rincian_anggaran`, `po_revisi_catatan`, `po_chat`, `po_ajuan_perbaikan`, `po_ajuan_lampiran`, `po_ppk_perubahan`, `po_ttd_snapshot`, `opti_po_jadwal_kerja`, `opti_po_sop_progress`, `po_pengujian_order` |
| **Laporan Akhir & BAST (Tahap 10–11)** | `silopti2026` | `opti_bast`, `bast_nomor_urut` |
| **Pengguna, Master & Notifikasi** | `silopti2026` | `opti_user_map`, `po_tim_pelaksana`, `po_jabatan_pelaksana`, `metode_uji`, `kategori_pengujian`, `pengujian_eksternal`, `opti_notifikasi`, `opti_notifikasi_user_read`, `push_subscriptions`, `opti_field_config`, `opti_user_alert_config`, `opti_alur_pengaturan`, `opti_login_otp` |

---

## Peta Kode per Tahapan

### A. Alur Pelayanan OPTI (Tahap 1 – 11)

| Tahap | Proses / Fitur | Controller (`app/controllers/`) | Model (`app/models/`) |
|:---:|---|---|---|
| **1** | Surat Masuk, Klaim Permohonan & Tolak Order | `SuratMasukController.php` | `SuratMasukRepository.php` |
| **2** | Formulir Pelayanan & Pemilihan Divisi (`Selulosa` / `Lingkungan`) | `OrderController.php` | `OrderLayanan.php` |
| **3** | Tinjauan Permintaan / Kontrak (4 Pilar Kesiapan) & Penunjukan PIC Proposal | `OrderController.php`, `KetuaTimController.php` | `OrderLayanan.php`, `StageAudit.php` |
| **4** | Proposal Teknis & Biaya *(Upload Word + Pratinjau PDF, Revisi PIC ↔ Ketua Tim, Auto-Approve jika Ketua Tim = PIC)* | `OrderController.php`, `UniversalPreviewController.php` | `OrderLayanan.php` |
| **5** | Surat Penawaran Resmi *(PDF/Word, No. MS Otomatis, Lampiran Proposal/Rincian Biaya, Kata Penyambung Hal. 1, Klaim Surat Keluar TTD + WA Pelanggan, Berkas DEAL & SKB, Disposisi Keuangan)* | `SuratPenawaranController.php` | `SuratPenawaran.php`, `WhatsAppService.php` |
| **6** | Perjanjian Kerja Sama / Kontrak PKS *(Paralel sejak DEAL — Word, PDF, Upload PKS TTD)* | `PksKontrakController.php`, `PksMitraController.php` | `PksDocx.php` |
| **7** | Pembayaran & Verifikasi Keuangan *(Termin, Pelunasan, SKB + Pelunasan Pasca-BAST, WA Konfirmasi Otomatis ke Pelanggan & Humas)* | `PembayaranOptiController.php`, `OrderController.php` | `OptiPembayaran.php`, `OptiInvoice.php`, `WhatsAppService.php` |
| **8** | Penunjukan PIC PO, Pencatatan Data Sampel *(Paralel, first-time only)* & Aktivasi SPM *(Opsi A Selulosa vs 3 Prasyarat Lingkungan)* | `OrderController.php`, `KetuaTimController.php` | `OrderLayanan.php`, `StageAudit.php` |
| **9** | PO Kegiatan, RAB Excel, Review Ketua Tim, Verifikasi Berjenjang *(Tim Mitra → PPK BLU → Kepala Balai)* & Revisi PO | `PoKegiatanController.php`, `PoReviewController.php`, `PoValidasiMitraController.php`, `PoHumasController.php`, `PoKepalaBalaiController.php`, `PoRevisiPpkController.php`, `PoAjuanPerbaikanController.php`, `PoRabExcelLayananController.php`, `petunjuk_operasional/*` | `PoKegiatan.php`, `RabExcel.php`, `RabExcelLayanan.php`, `PoRincianAnggaran.php`, `PoJadwalKerja.php`, `PoSopProgress.php`, `PoTtd.php` |
| **10** | Laporan Akhir *(Upload PDF Wajib & Upload Laporan Akhir TTD Menyusul)* | `LaporanAkhirController.php` | `OrderLayanan.php`, `BerkasAkhir.php` |
| **11** | BAST, Lampiran Berkas Order & Penutupan *(BAST terbuka setelah PKS + Laporan Akhir selesai; modal Lampiran menampilkan seluruh berkas termasuk PKS TTD & Laporan Akhir dengan filter cepat)* | `BastController.php`, `BerkasController.php` | `OptiBast.php`, `BastDocx.php`, `BerkasAkhir.php` |

### B. Dashboard, Autentikasi & Master Data

| Modul | Controller (`app/controllers/`) | Fungsi Utama |
|---|---|---|
| **Dashboard Executive Report** | `DashboardOptiController.php` | KPI tahunan Selulosa vs Lingkungan, SLA/SPM (SKP), realisasi kas masuk, grafik bulanan/tahunan, saluran permohonan, cek pelanggan OPTI, eksplorasi order + Export CSV |
| **Autentikasi & SSO SIP PISAN** | `AuthController.php`, `Controller.php` | Sesi lintas folder `MYAPPSESSION`, proteksi `dev_auto_login` khusus localhost, validasi real-time `sil2020.tb_arsipuser` |
| **Manajemen Pengguna & TTD** | `PenggunaController.php`, `TtdPenggunaController.php` | Sinkronisasi multi-role `sil2020.tb_arsipuser.si_opti` ↔ `silopti2026.opti_user_map` & gambar TTD digital |
| **Master Data & Konfigurasi** | `CustomerController.php`, `MasterTimPelaksanaController.php`, `MasterJabatanPelaksanaController.php`, `MetodeUjiController.php`, `KategoriUjiController.php`, `ConfigController.php` | Master pelanggan, tim pelaksana PO, jabatan PO, metode/kategori uji, dan pengaturan field sistem |
| **Notifikasi & Pratinjau** | `NotificationController.php`, `PushController.php`, `UniversalPreviewController.php` | Notifikasi lonceng, Web Push (VAPID), WhatsApp (`WhatsAppService.php`), & pratinjau dokumen PDF/Word-to-PDF bebas IDM |

---

## Panduan Instalasi di Server Produksi

### 1. Import & Persiapan Database

| Database | Tindakan |
|---|---|
| **`SILOPTI` / `silopti2026`** | Buat database di server (nama bebas, mis. `SILOPTI`, lalu sesuaikan `dbname=` di `config.ini`) dan import file `silopti2026.sql` bersih. **Hapus file `.sql`** dari folder web setelah selesai di-import. |
| **`sil2020`** | **Jangan menimpa `sil2020` produksi.** Cukup pastikan kolom berikut sudah ada: <br>• `tb_arsipuser.si_opti` (`VARCHAR(500) NULL`, isi multi-role dipisah koma; Superadmin Utama `id_user = 1`) & `no_hp` terisi.<br>• `tb_surat_keluar`: `dipilih_opti` (`ENUM('Y','N') NOT NULL DEFAULT 'N'`), `tgl_klaim` (`DATETIME NULL`), `id_user_klaim` (`INT NULL`), `id_order_klaim` (`INT NULL`).<br>• Akun MySQL di `config.ini` wajib memiliki hak akses ke **kedua database** (`SILOPTI` dan `sil2020`). |

### 2. Penyesuaian `config.ini` di Server

| Kunci di `config.ini` | Nilai Produksi yang Disarankan | Keterangan |
|---|---|---|
| `DEBUG` | `0` | Wajib `0` agar error/stack trace PHP tidak tampil ke pengguna |
| `db_dns`, `db_user`, `db_pass` | *(sesuai server)* | Kredensial MySQL untuk database utama (`dbname=SILOPTI` / `silopti2026`) |
| `db_sippisan_dns`, `db_sippisan_user`, `db_sippisan_pass` | *(sesuai server)* | Kredensial MySQL untuk database SIP PISAN (`dbname=sil2020`) |
| `wa_provider` | `wanotif` | Gateway WhatsApp produksi (`gowa` hanya untuk uji coba lokal) |
| `wa_test_redirect_phone` | *(kosongkan)* | Wajib kosong agar notifikasi WA terkirim ke nomor pegawai & pelanggan asli |
| `wa_auto_send_notif` | `1` | Mengaktifkan pengiriman WA otomatis untuk notifikasi sistem |
| `dev_auto_login` | `0` | Sudah diproteksi hanya aktif di `localhost`, tetap set `0` di server |
| `sso_login_url` | `https://sippisan-bbs.kemenperin.go.id/login` | Tujuan redirect otomatis jika user belum login di SIP PISAN |
| `app_public_url` | `https://sippisan-bbs.kemenperin.go.id/silopti` | Base URL publik untuk tautan PDF Surat Penawaran di WA pelanggan |

> **Catatan Keamanan:** `AuthController::$bypassLogin` sudah diset `false` dan tombol **Ganti User** hanya tampil bagi Superadmin.

### 3. Izin Tulis Folder (*Writable*)

| Path Folder | Status Izin | Catatan Penting |
|---|:---:|---|
| `tmp/` & `tmp/preview_word/` | Writable (`775`) | Cache template Fat-Free Framework & konversi sementara Word-to-PDF |
| `uploads/` & seluruh subfoldernya | Writable (`775`) | Menyimpan unggahan surat masuk, bukti bayar, sampel, penawaran, dll. |
| `public/uploads/` & seluruh subfoldernya | Writable (`775`) | Menyimpan file proposal & surat masuk yang dipratinjau |
| `storage/laporan_akhir/`, `storage/pks_logo/`, `storage/pks_ttd/`, `storage/rab_excel/`, `storage/ttd/`, `storage/cache/` | Writable (`775`) | **Jangan hapus** `storage/templates/*.docx`, `storage/ttd/*.png`, dan `storage/rab_excel/.htaccess` |

---

## Catatan Keamanan & Integrasi SIP PISAN

| Aspek | Implementasi |
|---|---|
| **Single Sign-On (Session)** | `index.php` menggunakan `session_name('MYAPPSESSION')` dengan cookie path `/` agar sesi login SIP PISAN otomatis terbaca di SILOPTI (`$_SESSION['id_user']` / `login` / `username`). |
| **Blokir User Nonaktif** | Setiap request terautentikasi memverifikasi `sil2020.tb_arsipuser.status` secara real-time; bila diubah ke `0`, sesi langsung dihentikan. |
| **Sinkronisasi Role** | Perubahan role lewat menu *Data Pengguna* otomatis menulis ke `sil2020.tb_arsipuser.si_opti` dan `silopti2026.opti_user_map`. Jika `si_opti` dikosongkan/`NULL` di database, hak akses otomatis turun menjadi user biasa. |
| **Integritas Tanggal Prasyarat & SLA** | Tanggal penerimaan sampel (`tanggal_spm_draft`), tanggal prasyarat bayar/PKS, serta tanggal mulai & deadline SPM dicatat otomatis (*first-time only*) dan tidak tertimpa saat aktivasi SPM atau pembaruan draf. |
| **Notifikasi WhatsApp Terarah** | Pelanggan menerima WA resmi BBSPJIS otomatis saat Surat Penawaran TTD diklaim & saat Pembayaran/SKB diverifikasi; Humas menerima WA saat Pembayaran/SKB diverifikasi & saat Data Sampel pertama kali dicatat. |
