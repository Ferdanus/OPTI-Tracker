# SILOPTI — Sistem Informasi Layanan OPTI BBSPJIS

> **Sistem Optimalisasi Pemanfaatan Teknologi Industri (OPTI Selulosa & OPTI Lingkungan) + Modul Petunjuk Operasional (PO)**  
> Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa (**BBSPJIS**) — Kementerian Perindustrian RI.

---

## Ringkasan Teknis

| Komponen | Spesifikasi |
|---|---|
| **Bahasa & Runtime** | PHP `7.2.x` *(kompatibel hingga PHP 7.4+)* |
| **Framework** | Fat-Free Framework (F3) — `lib/` & dependensi Composer di `vendor/` |
| **Database Utama** | MySQL / MariaDB — `silopti2026` *(transaksi, alur OPTI, PO, PKS, BAST, dashboard)* |
| **Database Master** | MySQL / MariaDB — `sil2020` *(master pegawai `tb_arsipuser`, pelanggan `tb_customer`, surat masuk/keluar SIP PISAN)* |
| **Autentikasi** | Sesi lintas folder SIP PISAN (`MYAPPSESSION`) + validasi real-time `tb_arsipuser.status` & `si_opti` |
| **Web Server** | Apache dengan `mod_rewrite` aktif (`.htaccess`) |

---

## Alur Bisnis Layanan OPTI

```mermaid
flowchart LR
    T1["1. Surat Masuk & Klaim"] --> T2["2. Pilih Divisi & Kaji Kelayakan"]
    T2 --> T3["3. Tinjauan Permintaan & PIC Proposal"]
    T3 --> T4["4. Proposal Teknis & Biaya"]
    T4 --> T5["5. Surat Penawaran Resmi (MS)"]
    T5 --> T6["6. Pembayaran & Verifikasi"]
    T6 --> T7["7. PO Kegiatan & RAB"]
    T7 --> T8["8. Kontrak PKS"]
    T8 --> T9["9. Pelaksanaan & Laporan Akhir"]
    T9 --> T10["10. BAST & Selesai"]
```

---

## Struktur Direktori Utama

| Path | Jenis | Fungsi / Isi |
|---|:---:|---|
| `index.php` | File | Entry point utama, konfigurasi session `MYAPPSESSION`, dan seluruh routing Fat-Free Framework |
| `config.ini` | File | Konfigurasi `DEBUG`, koneksi 2 database, WhatsApp Gateway, SSO SIP PISAN, & Web Push VAPID |
| `.htaccess` | File | Rewrite rule Apache untuk mengarahkan seluruh request ke `index.php` |
| `app/controllers/` | Folder | Seluruh controller aplikasi per modul + submodul `petunjuk_operasional/` |
| `app/models/` | Folder | Model query database, generator dokumen PDF/DOCX, notifikasi, & layanan WhatsApp |
| `app/views/` | Folder | Template tampilan HTML (Fat-Free Framework) termasuk layout global `layout.html` |
| `public/` | Folder | Aset statis (`css/`, `js/`, `img/`, `photo/`, `template-rab/`, `uploads/`) |
| `storage/` | Folder | Template DOCX produksi (`templates/`), gambar TTD digital (`ttd/`), & output berkas PO/PKS/BAST |
| `uploads/` | Folder | File unggahan per tahap (surat masuk, bukti bayar, bukti sampel, penawaran, profil) |
| `tmp/` | Folder | Cache template Fat-Free Framework (otomatis dibuat ulang oleh sistem) |
| `lib/` & `vendor/` | Folder | Core Fat-Free Framework (`lib/`) & library Composer (`PhpSpreadsheet`, `FPDF/FPDI`, `PhpWord`, dll.) |

---

## Peta Tabel Database (`silopti2026` & `sil2020`)

| Kelompok Modul | Database | Daftar Tabel Utama |
|---|:---:|---|
| **Master Pegawai, Pelanggan & Surat** | `sil2020` | `tb_arsipuser` *(kolom `si_opti`)*, `tb_customer` *(kolom `id_layanan_optimalisasi`, `contactperson_opti`)*, `tb_arsipsurat`, `tb_proses_bisnis_surat_keluar` *(nomor urut MS)* |
| **Order, Kelayakan & Proposal (Tahap 1–4)** | `silopti2026` | `order_layanan`, `opti_tinjauan_kelayakan`, `opti_proposal_riset`, `opti_kalkulasi_uji_lingkungan`, `opti_stage_audit`, `opti_activity_log` |
| **Surat Penawaran & Pembayaran (Tahap 5–6)** | `silopti2026` | `tb_surat_penawaran`, `opti_invoice`, `opti_pembayaran` |
| **Petunjuk Operasional / PO (Tahap 7)** | `silopti2026` | `po_kegiatan`, `po_nomor_urut`, `po_rincian_anggaran`, `po_revisi_catatan`, `po_chat`, `po_ajuan_perbaikan`, `po_ajuan_lampiran`, `po_ppk_perubahan`, `po_ttd_snapshot`, `opti_po_jadwal_kerja`, `opti_po_sop_progress`, `po_pengujian_order` |
| **Kontrak PKS & BAST (Tahap 8–10)** | `silopti2026` | `pks_kontrak`, `pks_nomor_urut`, `pks_dibaca`, `opti_bast`, `bast_nomor_urut` |
| **Pengguna, Master & Notifikasi** | `silopti2026` | `opti_user_map`, `po_tim_pelaksana`, `po_jabatan_pelaksana`, `metode_uji`, `kategori_pengujian`, `pengujian_eksternal`, `opti_notifikasi`, `opti_notifikasi_user_read`, `push_subscriptions`, `opti_field_config`, `opti_user_alert_config`, `opti_alur_pengaturan`, `opti_login_otp` |

---

## Peta Kode per Tahapan

### A. Alur Pelayanan OPTI (Tahap 1 – 10)

| Tahap | Proses / Fitur | Controller (`app/controllers/`) | Model (`app/models/`) |
|:---:|---|---|---|
| **1** | Surat Masuk & Klaim Permohonan | `SuratMasukController.php` | `SuratMasukRepository.php` |
| **2** | Pemilihan Divisi & Kaji Kelayakan (Tim Mitra) | `OrderController.php` | `OrderLayanan.php` |
| **3** | Tinjauan Permintaan / Kontrak & Penunjukan PIC Proposal | `OrderController.php`, `KetuaTimController.php` | `OrderLayanan.php`, `StageAudit.php` |
| **4** | Penyusunan & Persetujuan Proposal Teknis + Estimasi Biaya | `OrderController.php` | `OrderLayanan.php` |
| **5** | Surat Penawaran Resmi *(PDF/Word, No. MS Otomatis, Tabel Rincian Biaya)* | `SuratPenawaranController.php` | `SuratPenawaran.php` |
| **6** | Pembayaran & Verifikasi Keuangan | `PembayaranOptiController.php`, `OrderController.php` | `OptiPembayaran.php`, `OptiInvoice.php` |
| **7** | PO Kegiatan, RAB Excel, Review Keuangan, Verifikasi Humas/PPK/Kepala Balai | `PoKegiatanController.php`, `PoReviewController.php`, `PoValidasiMitraController.php`, `PoHumasController.php`, `PoKepalaBalaiController.php`, `PoRevisiPpkController.php`, `PoAjuanPerbaikanController.php`, `PoRabExcelLayananController.php`, `petunjuk_operasional/*` | `PoKegiatan.php`, `RabExcel.php`, `RabExcelLayanan.php`, `PoRincianBiaya.php`, `PoJadwalKerja.php`, `PoSopProgress.php`, `PoTtd.php` |
| **8** | Perjanjian Kerja Sama (PKS / Kontrak — Word & PDF) | `PksKontrakController.php`, `PksMitraController.php` | `PksDocx.php` |
| **9–10** | Pelaksanaan, Laporan Akhir & BAST | `LaporanAkhirController.php`, `BastController.php`, `BerkasController.php` | `OptiBast.php`, `BastDocx.php`, `BerkasAkhir.php` |

### B. Dashboard, Autentikasi & Master Data

| Modul | Controller (`app/controllers/`) | Fungsi Utama |
|---|---|---|
| **Dashboard Executive Report** | `DashboardOptiController.php` | KPI tahunan Selulosa vs Lingkungan, SLA/SPM (SKP), realisasi kas masuk, grafik bulanan/tahunan, saluran permohonan, cek pelanggan OPTI, eksplorasi order + Export CSV |
| **Autentikasi & SSO SIP PISAN** | `AuthController.php`, `Controller.php` | Sesi lintas folder `MYAPPSESSION`, proteksi `dev_auto_login` khusus localhost, validasi real-time `sil2020.tb_arsipuser` |
| **Manajemen Pengguna & TTD** | `PenggunaController.php`, `TtdPenggunaController.php` | Sinkronisasi multi-role `sil2020.tb_arsipuser.si_opti` ↔ `silopti2026.opti_user_map` & gambar TTD digital |
| **Master Data & Konfigurasi** | `CustomerController.php`, `MasterTimPelaksanaController.php`, `MasterJabatanPelaksanaController.php`, `MetodeUjiController.php`, `KategoriUjiController.php`, `ConfigController.php` | Master pelanggan, tim pelaksana PO, jabatan PO, metode/kategori uji, dan pengaturan field sistem |
| **Notifikasi & Pratinjau** | `NotificationController.php`, `PushController.php`, `UniversalPreviewController.php` | Notifikasi lonceng, Web Push (VAPID), WhatsApp (`WhatsAppService.php`), & pratinjau dokumen PDF/DOCX |

---

## Panduan Instalasi di Server Produksi

### 1. Import & Persiapan Database

| Database | Tindakan |
|---|---|
| **`silopti2026`** | Import file SQL produksi bersih ke database `silopti2026`. |
| **`sil2020`** | Pastikan kolom `tb_arsipuser.si_opti` bertipe `VARCHAR(500) NULL DEFAULT NULL` *(untuk multi-role dipisah koma)* dan tabel `tb_proses_bisnis_surat_keluar` tersedia *(untuk penomoran otomatis MS Surat Penawaran)*. |

### 2. Penyesuaian `config.ini`

| Kunci di `config.ini` | Nilai Produksi yang Disarankan | Keterangan |
|---|---|---|
| `DEBUG` | `0` | Wajib `0` agar error/stack trace PHP tidak tampil ke pengguna |
| `db_dns`, `db_user`, `db_pass` | *(sesuai server)* | Kredensial MySQL untuk database `silopti2026` |
| `db_sekretariat_dns`, `db_sekretariat_user`, `db_sekretariat_pass` | *(sesuai server)* | Kredensial MySQL untuk database `sil2020` |
| `wa_provider` | `wanotif` | Gateway WhatsApp produksi (`gowa` hanya untuk uji coba lokal) |
| `wa_test_redirect_phone` | *(kosongkan)* | Wajib kosong agar notifikasi WA terkirim ke nomor pegawai yang sebenarnya |
| `dev_auto_login` | `0` | Sudah diproteksi hanya aktif di `localhost`, disarankan tetap set `0` di server |
| `sso_login_url` | `https://sippisan-bbs.kemenperin.go.id/login` | Tujuan redirect otomatis jika user belum login di SIP PISAN |

### 3. Izin Tulis Folder (*Writable*)

| Path Folder | Status Izin | Catatan Penting |
|---|:---:|---|
| `tmp/` | Writable (`775`) | Cache template Fat-Free Framework (boleh dikosongkan, foldernya wajib ada) |
| `uploads/` & seluruh subfoldernya | Writable (`775`) | Menyimpan unggahan surat masuk, bukti bayar, sampel, penawaran, dll. |
| `public/uploads/` & seluruh subfoldernya | Writable (`775`) | Menyimpan file proposal & surat masuk yang dipratinjau |
| `storage/laporan_akhir/`, `storage/pks_logo/`, `storage/pks_ttd/`, `storage/rab_excel/`, `storage/ttd/` | Writable (`775`) | **Jangan hapus** `storage/templates/*.docx`, `storage/ttd/*.png`, dan `storage/rab_excel/.htaccess` |

---

## Catatan Keamanan & Integrasi SIP PISAN

| Aspek | Implementasi |
|---|---|
| **Single Sign-On (Session)** | `index.php` menggunakan `session_name('MYAPPSESSION')` dengan cookie path `/` agar sesi login SIP PISAN otomatis terbaca di SILOPTI. |
| **Blokir User Nonaktif** | Setiap request terautentikasi memverifikasi `sil2020.tb_arsipuser.status` secara real-time; bila diubah ke `0`, sesi langsung dihentikan. |
| **Sinkronisasi Role** | Perubahan role lewat menu *Data Pengguna* otomatis menulis ke `sil2020.tb_arsipuser.si_opti` dan `silopti2026.opti_user_map`. Jika `si_opti` dikosongkan/`NULL` di database, hak akses otomatis turun menjadi user biasa. |
| **Integritas Tanggal SLA** | Tanggal mulai & deadline SPM tercatat otomatis oleh sistem (tidak dapat diubah manual oleh user operasional) sebagai acuan objektif evaluasi SKP. |
