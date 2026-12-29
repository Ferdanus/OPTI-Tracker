<?php
/**
 * PoValidasiMitraController
 *
 * PO masuk ke sini SETELAH diverifikasi Humas. Urutan alurnya: Ketua Pelaksana mengirim PO ->
 * Ketua Tim menyetujui (disposisi ke Humas) -> Humas memverifikasi -> BARU masuk ke Tim Mitra.
 * PO yang belum diverifikasi Humas (verifikasi_humas_at kosong) tidak tampil di sini dan tidak bisa
 * divalidasi lewat API. Tim Mitra mengecek bukti pembayaran order terkait (surat kesanggupan
 * bayar dan/atau bukti transfer per termin), menulis catatan, lalu memvalidasi.
 *
 * Tombol Validasi hanya aktif kalau order-nya SUDAH LUNAS atau PUNYA surat kesanggupan bayar.
 *
 * Tampilan disamakan dengan Daftar PO Humas / Daftar Review PO: baris tebal bertitik biru = belum dibaca Tim Mitra,
 * panel samping dengan stepper alur (Ketua Tim -> Humas -> Tim Mitra -> PPK BLU) dan tab PO | Berkas | Alur.
 * Penanda baca disimpan di po_kegiatan.mitra_dibaca_at (kolom dibuat otomatis, self-healing).
 *
 * Halaman ini punya 2 tab:
 *   - "Perlu Divalidasi"  -> PO status = 'terkirim' yang SUDAH diverifikasi Humas dan belum divalidasi Tim Mitra.
 *   - "Sudah Disetujui"   -> PO yang sudah divalidasi Tim Mitra (status 'disetujui_mitra', atau 'disetujui' bila PPK BLU
 *                            juga sudah memvalidasi, supaya Tim Mitra bisa memantau lanjutannya). Dikelompokkan per
 *                            bulan+tahun dari tervalidasi_mitra_at (default bulan berjalan,
 *                            bulan lain bisa dibuka lewat filter bulan/tahun atau search).
 *
 * [PENTING] Validasi di sini HANYA mengubah status PO (terkirim -> disetujui_mitra) +
 * tervalidasi_mitra_at/tervalidasi_mitra_by. Field status_review & disposisi_humas_at
 * SENGAJA tidak disentuh: keduanya sudah diisi saat Ketua Tim menyetujui PO.
 * Notifikasi lonceng "PO siap divalidasi" ke Tim Mitra dikirim oleh PoHumasController::verifikasi().
 *
 *   GET  /po-kegiatan/validasi-mitra           index: 2 tab (perlu divalidasi / sudah disetujui)
 *   GET  /po-kegiatan/@id/validasi-detail      JSON: info pembayaran order + dokumen + catatan
 *   POST /po-kegiatan/@id/baca-mitra           catat waktu PO pertama kali dibuka Tim Mitra
 *   POST /po-kegiatan/@id/catatan-mitra        simpan catatan saja (tanpa validasi)
 *   POST /po-kegiatan/@id/validasi             validasi -> status jadi disetujui_mitra
 *
 * Akses: Tim Mitra (tim_mitra_industri / admin_order / tim_mitra / ketua_tim_mitra) + Superadmin.
 * Kompatibel PHP 7.2.
 */
class PoValidasiMitraController extends Controller {

    /* ============================================================
     * HALAMAN
     * ============================================================ */

    /** GET /po-kegiatan/validasi-mitra */
    public function index($f3) {
        $this->izinkan();
        $this->ensureSchemaStatusMitra();

        $errorMessage = null;

        $this->pastikanKolomBaca();

        // Tab 1: "Perlu Divalidasi" -- PO yang sudah disetujui Ketua Tim & diverifikasi Humas, belum divalidasi Tim Mitra.
        $errPerlu = null;
        $daftar = $this->ambilDaftar(
            "p.status = 'terkirim' AND p.status_review = 'disetujui'" . \PoSchema::bukanSertifikasi('p') . $this->syaratLewatHumas('p'),
            $this->kolomHumas('p') . " DESC, p.created_at DESC",
            $errPerlu
        );
        if ($errPerlu) { $errorMessage = 'Gagal memuat daftar: ' . $errPerlu; }
        // PO Pengujian yang menunggu Tim Mitra tetapi tidak terjangkau query di atas (PO Pengujian dibuat dari surat masuk, tidak selalu punya order): ikut Perlu Tindakan
        $errPg = null;
        $pgPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errPg);
        if ($errPg && !$errorMessage) { $errorMessage = 'Gagal memuat PO Pengujian: ' . $errPg; }
        $errKl = null;
        $klPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errKl, 'kalibrasi');
        if (!empty($klPerlu)) { $pgPerlu = array_merge($pgPerlu, $klPerlu); }
        // PO Sertifikasi: alur sama (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas), dikerjakan di Daftar PO layanan Sertifikasi
        $errSt = null;
        $stPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errSt, 'sertifikasi');
        if (!empty($stPerlu)) { $pgPerlu = array_merge($pgPerlu, $stPerlu); }
        // PO Pendampingan Teknis: alur sama (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas), dibuka di slide halaman ini
        $errPn = null;
        $pnPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errPn, 'pendampingan_teknis');
        if (!empty($pnPerlu)) { $pgPerlu = array_merge($pgPerlu, $pnPerlu); }
        // PO Uji Profisiensi: alur sama (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas), dibuka di slide halaman ini
        $errUp = null;
        $upPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errUp, 'uji_profesiensi');
        if (!empty($upPerlu)) { $pgPerlu = array_merge($pgPerlu, $upPerlu); }
        // PO Inspeksi: alur sama (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas), dibuka di slide halaman ini
        $errIn = null;
        $inPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errIn, 'inspeksi');
        if (!empty($inPerlu)) { $pgPerlu = array_merge($pgPerlu, $inPerlu); }
        // PO Konsultansi: alur sama (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai, tanpa Humas), dibuka di slide halaman ini
        $errKo = null;
        $koPerlu = $this->ambilDaftarPengujian("p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL", $errKo, 'konsultansi');
        if (!empty($koPerlu)) { $pgPerlu = array_merge($pgPerlu, $koPerlu); }
        if (!empty($pgPerlu)) {
            $daftar = array_merge($daftar, $pgPerlu);
            usort($daftar, function ($a, $b) { return strcmp((string) ($b['dikirim'] ?? ''), (string) ($a['dikirim'] ?? '')); });
        }

        // Tab 2: "Sudah Disetujui" -- PO yang udah divalidasi Tim Mitra (termasuk yang sudah lanjut divalidasi PPK BLU).
        // Dikelompokkan per bulan+tahun dari tervalidasi_mitra_at, biar frontend bisa
        // nampilin cuma bulan berjalan secara default & browsing bulan lain lewat
        // filter bulan/tahun atau pencarian.
        $errSetuju = null;
        $daftarDisetujui = $this->ambilDaftar(
            "p.status IN ('disetujui_mitra','disetujui') AND p.tervalidasi_mitra_at IS NOT NULL" . \PoSchema::bukanSertifikasi('p'),
            "p.tervalidasi_mitra_at DESC",
            $errSetuju
        );
        $errStS = null;
        $stSetuju = $this->ambilDaftarPengujian("p.status IN ('disetujui_mitra','disetujui') AND p.tervalidasi_mitra_at IS NOT NULL", $errStS, 'sertifikasi');
        $errPnS = null;
        $pnSetuju = $this->ambilDaftarPengujian("p.status IN ('disetujui_mitra','disetujui') AND p.tervalidasi_mitra_at IS NOT NULL", $errPnS, 'pendampingan_teknis');
        if (!empty($pnSetuju)) { $stSetuju = array_merge((array) $stSetuju, $pnSetuju); }
        $errUpS = null;
        $upSetuju = $this->ambilDaftarPengujian("p.status IN ('disetujui_mitra','disetujui') AND p.tervalidasi_mitra_at IS NOT NULL", $errUpS, 'uji_profesiensi');
        if (!empty($upSetuju)) { $stSetuju = array_merge((array) $stSetuju, $upSetuju); }
        $errInS = null;
        $inSetuju = $this->ambilDaftarPengujian("p.status IN ('disetujui_mitra','disetujui') AND p.tervalidasi_mitra_at IS NOT NULL", $errInS, 'inspeksi');
        if (!empty($inSetuju)) { $stSetuju = array_merge((array) $stSetuju, $inSetuju); }
        $errKoS = null;
        $koSetuju = $this->ambilDaftarPengujian("p.status IN ('disetujui_mitra','disetujui') AND p.tervalidasi_mitra_at IS NOT NULL", $errKoS, 'konsultansi');
        if (!empty($koSetuju)) { $stSetuju = array_merge((array) $stSetuju, $koSetuju); }
        if (!empty($stSetuju)) {
            $daftarDisetujui = array_merge($daftarDisetujui, $stSetuju);
            usort($daftarDisetujui, function ($a, $b) { return strcmp((string) ($b['tgl_validasi'] ?? ''), (string) ($a['tgl_validasi'] ?? '')); });
        }

        // Sedang Berjalan (awal): PO yang SUDAH dikirim PIC tetapi belum giliran Tim Mitra (masih di Ketua Tim / revisi / Humas). Hanya untuk dilihat.
        // PO draf yang belum pernah dikirim tidak ikut (status bukan 'terkirim').
        $errAwal = null;
        $daftarAwal = $this->ambilDaftar(
            "p.status = 'terkirim' AND NOT (p.status_review = 'disetujui' AND " . $this->ekspresiLewatHumas('p') . ")" . \PoSchema::bukanSertifikasi('p'),
            "p.created_at DESC",
            $errAwal
        );
        $errStA = null;
        $stAwal = $this->ambilDaftarPengujian("p.status = 'terkirim' AND NOT (p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)", $errStA, 'sertifikasi');
        if (!empty($stAwal)) { $daftarAwal = array_merge($daftarAwal, $stAwal); }
        $errPnA = null;
        $pnAwal = $this->ambilDaftarPengujian("p.status = 'terkirim' AND NOT (p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)", $errPnA, 'pendampingan_teknis');
        if (!empty($pnAwal)) { $daftarAwal = array_merge($daftarAwal, $pnAwal); }
        $errUpA = null;
        $upAwal = $this->ambilDaftarPengujian("p.status = 'terkirim' AND NOT (p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)", $errUpA, 'uji_profesiensi');
        if (!empty($upAwal)) { $daftarAwal = array_merge($daftarAwal, $upAwal); }
        $errInA = null;
        $inAwal = $this->ambilDaftarPengujian("p.status = 'terkirim' AND NOT (p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)", $errInA, 'inspeksi');
        if (!empty($inAwal)) { $daftarAwal = array_merge($daftarAwal, $inAwal); }
        $errKoA = null;
        $koAwal = $this->ambilDaftarPengujian("p.status = 'terkirim' AND NOT (p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)", $errKoA, 'konsultansi');
        if (!empty($koAwal)) { $daftarAwal = array_merge($daftarAwal, $koAwal); }

        $f3->set('daftar_po_json', json_encode($daftar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('daftar_awal_json', json_encode($daftarAwal, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('daftar_disetujui_json', json_encode($daftarDisetujui, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('bulan_ini', (int) date('n'));
        $f3->set('tahun_ini', (int) date('Y'));
        $f3->set('error_message', $errorMessage);
        $this->render('katim_kerja/po-kegiatan/validasi_mitra.html', 'Verifikasi Mitra', 'po_validasi_mitra');
    }

    /**
     * Ambil daftar PO untuk satu tab + info pembayaran order + bahan tab Alur. Hasil sudah dalam bentuk array siap di-JSON.
     * Kolom yang mungkin belum ada di database lama dipilih lewat kolom() supaya query tidak gagal.
     */
    protected function ambilDaftar($where, $orderBy, &$galat) {
        $galat = null;
        try {
            $rows = $this->db->exec(
                "SELECT p.id, p.nomor_po, p.status, p.created_at, p.updated_at, p.catatan_tim_mitra, p.tervalidasi_mitra_at,
                        o.id AS order_id, o.nomor_order, o.judul_kegiatan, o.jenis_layanan_opti, o.estimasi_biaya, o.ketua_pelaksana_id, o.status_keuangan, o.status AS order_status,
                        " . $this->kolomOrder('o', 'laporan_akhir_selesai_at') . " AS laporan_akhir_selesai_at,
                        c.nmcustomer, c.pt_cv,
                        sp.nominal_penawaran, sp.surat_kesanggupan_bayar,
                        EXISTS(SELECT 1 FROM opti_pembayaran pb WHERE pb.order_id = o.id AND pb.is_kesanggupan_bayar = 1 AND pb.status_verifikasi = 'terverifikasi') AS skb_terverifikasi,
                        " . $this->kolom('p', 'verifikasi_humas_at') . " AS verifikasi_humas_at,
                        " . $this->kolom('p', 'layanan') . " AS layanan_po,
                        " . $this->kolom('p', 'humas_dibaca_at') . " AS humas_dibaca_at,
                        " . $this->kolom('p', 'disposisi_humas_at') . " AS disposisi_humas_at,
                        " . $this->kolom('p', 'catatan_humas') . " AS catatan_humas,
                        " . $this->kolom('p', 'mitra_dibaca_at') . " AS mitra_dibaca_at,
                        " . $this->kolomProposal() . " AS tgl_proposal,
                        " . $this->kolom('p', 'status_review') . " AS status_review,
                        " . $this->kolom('p', 'ppk_status') . " AS ppk_status,
                        " . $this->kolom('p', 'ppk_dibaca_at') . " AS ppk_dibaca_at,
                        " . $this->kolom('p', 'validasi_keuangan_at') . " AS validasi_keuangan_at,
                        " . $this->kolom('p', 'po_ttd_at') . " AS po_ttd_at,
                        " . $this->kolom('p', 'kontrak_dibuat_at') . " AS kontrak_dibuat_at,
                        " . $this->kolom('p', 'kontrak_nomor') . " AS kontrak_nomor,
                        " . $this->kolom('p', 'po_ttd_nama') . " AS po_ttd_nama,
                        " . $this->kolom('p', 'po_ttd_oleh_nama') . " AS po_ttd_oleh_nama,
                        " . $this->kolom('p', 'kontrak_dibuat_oleh_nama') . " AS kontrak_dibuat_oleh_nama,
                        " . $this->kolom('p', 'dikirim_at') . " AS kirim_at,
                        " . $this->kolom('p', 'reviewed_at') . " AS katim_baca_at,
                        " . $this->kolom('p', 'disetujui_at') . " AS disetujui_at,
                        COALESCE((SELECT SUM(pb.jumlah) FROM opti_pembayaran pb
                                   WHERE pb.order_id = o.id AND pb.status_verifikasi = 'terverifikasi'), 0) AS total_terbayar,
                        (SELECT MAX(pb.tanggal_bayar) FROM opti_pembayaran pb
                          WHERE pb.order_id = o.id AND pb.status_verifikasi = 'terverifikasi') AS tanggal_bayar_terakhir
                 FROM po_kegiatan p
                 JOIN order_layanan o ON o.id = p.order_id
                 JOIN tb_customer c ON c.id_customer = o.id_customer
                 LEFT JOIN tb_surat_penawaran sp ON sp.order_id = o.id AND sp.status_respon_klien = 'deal'
                 WHERE " . $where . "
                 ORDER BY " . $orderBy
            );
        } catch (\Exception $e) {
            $galat = $e->getMessage();
            return [];
        }

        $katim = $this->katimPerDivisi();
        $ids = array_values($katim);
        foreach ($rows as $r) { $ids[] = $r['ketua_pelaksana_id']; }
        $peta = $this->petaNamaUser($ids);

        $hasil = [];
        foreach ($rows as $r) {
            $div = (string) ($r['jenis_layanan_opti'] ?? '');
            $idp = (int) ($r['ketua_pelaksana_id'] ?? 0);
            $idk = isset($katim[$div]) ? (int) $katim[$div] : 0;
            $r['nama_pembuat'] = isset($peta[$idp]) ? $peta[$idp] : '';
            $r['nama_katim']   = isset($peta[$idk]) ? $peta[$idk] : '';
            $hasil[] = $this->petakan($r);
        }
        return $this->perkayaInfoOrder($hasil);
    }

    /**
     * PO PENGUJIAN yang TIDAK terjangkau ambilDaftar() (query itu memakai JOIN ke order_layanan + tb_customer, sedangkan PO Pengujian dibuat dari surat masuk
     * dan tidak selalu punya order). Hanya baris yang memang terlewat yang diambil di sini (PO Pengujian yang punya order tetap lewat ambilDaftar(), jadi tidak dobel).
     * Bentuk baris sama dengan petakan(); di tampilan, baris Pengujian membuka panel di Daftar PO layanan Pengujian. Tidak menyentuh query PO OPTI.
     * $syaratStatus = potongan WHERE tambahan (alias tabel p).
     */
    protected function ambilDaftarPengujian($syaratStatus, &$galat, $layanan = 'pengujian') {
        $galat = null;
        if (!$this->kolomTersedia('layanan')) { return []; }
        $sert = ($layanan === 'sertifikasi');   // PO Sertifikasi: order_id = id order di database SISERTIFIKASI (bukan order_layanan); tidak dipakai untuk JOIN
        $kal = ($layanan === 'kalibrasi');   // PO Kalibrasi: order_id berisi id order Kalibrasi (bukan order_layanan) dan id_arsip_surat berisi id surat keluar, jadi keduanya tidak dipakai untuk JOIN
        $pen = ($layanan === 'pendampingan_teknis');   // PO Pendampingan Teknis: order_id = id order di database Pendampingan (bukan order_layanan), nomor order di p.order_nomor
        $upr = ($layanan === 'uji_profesiensi');   // PO Uji Profisiensi: order_id = id order di sil2020.tb_ujiprofisiensi (bukan order_layanan), nomor order di p.order_nomor
        $ins = ($layanan === 'inspeksi');   // PO Inspeksi: order_id = id order di sil2020.tb_inspeksi_arsip (bukan order_layanan), nomor order di p.order_nomor
        $kon = ($layanan === 'konsultansi');   // PO Konsultansi: order_id = id surat keluar penawaran (bukan order_layanan), nomor surat di p.order_nomor
        $layanan = $kal ? 'kalibrasi' : ($sert ? 'sertifikasi' : ($pen ? 'pendampingan_teknis' : ($upr ? 'uji_profesiensi' : ($ins ? 'inspeksi' : ($kon ? 'konsultansi' : 'pengujian')))));
        $adaArsip = $this->kolomTersedia('id_arsip_surat') && !$kal && !$sert && !$pen && !$upr && !$ins && !$kon;
        $nmPerusahaan = $this->kolomTersedia('nama_perusahaan') ? "NULLIF(TRIM(p.nama_perusahaan), '')" : 'NULL';
        $nomorOrder = $this->kolomTersedia('daftar_order') ? "COALESCE(p.daftar_order, '')" : "''";
        if (($kal || $pen || $upr || $ins || $kon) && $this->kolomTersedia('order_nomor')) { $nomorOrder = "COALESCE(p.order_nomor, '')"; }
        if ($sert) {
            $dbS = (string) \Base::instance()->get('db_sertifikasi_name');
            if (!preg_match('/^[A-Za-z0-9_]+$/', $dbS)) { $dbS = 'sisertifikasi2026'; }
            $nomorOrder = "COALESCE((SELECT a.nomor_order FROM `{$dbS}`.`tb_arsip_sertifikasi` a WHERE a.id_arsip_sertifikasi = p.order_id LIMIT 1), '')";
        }
        // Estimasi Biaya & pembayaran: sama dengan Daftar PO. Sertifikasi = nilai & pembayaran kontrak di database SISERTIFIKASI (cadangan: biaya di PO); Pengujian tanpa order_layanan = biaya di PO.
        // Kalibrasi diisi di PHP (biayaBayarKalibrasi). Tanpa ini kolom Estimasi Biaya tampil Rp 0.
        $biayaPo = $this->kolomTersedia('biaya') ? "COALESCE(p.biaya, 0)" : '0';
        $sqlBiaya = $kal ? '0' : $biayaPo;
        $sqlBayar = '0';
        if ($sert) {
            $sqlBiaya = "COALESCE(NULLIF((SELECT a.total_nilai_kontrak FROM `{$dbS}`.`tb_arsip_sertifikasi` a WHERE a.id_arsip_sertifikasi = p.order_id LIMIT 1), 0), {$biayaPo})";
            $sqlBayar = "COALESCE((SELECT a.total_bayar_kontrak FROM `{$dbS}`.`tb_arsip_sertifikasi` a WHERE a.id_arsip_sertifikasi = p.order_id LIMIT 1), 0)";
        }
        try {
            $rows = $this->db->exec(
                "SELECT p.id, p.nomor_po, p.status, p.created_at, p.updated_at, p.catatan_tim_mitra, p.tervalidasi_mitra_at, p.created_by,
                        COALESCE(p.order_id, 0) AS order_id, {$nomorOrder} AS nomor_order, p.judul_kegiatan, '{$layanan}' AS jenis_layanan_opti,
                        {$sqlBiaya} AS estimasi_biaya, NULL AS ketua_pelaksana_id, NULL AS status_keuangan, NULL AS order_status, NULL AS laporan_akhir_selesai_at,
                        " . ($adaArsip ? "COALESCE(NULLIF(TRIM(c.nmcustomer), ''), {$nmPerusahaan}, '-')" : "COALESCE({$nmPerusahaan}, '-')") . " AS nmcustomer,
                        " . ($adaArsip ? 'c.pt_cv' : 'NULL') . " AS pt_cv,
                        NULL AS nominal_penawaran, NULL AS surat_kesanggupan_bayar, 0 AS skb_terverifikasi,
                        " . $this->kolom('p', 'verifikasi_humas_at') . " AS verifikasi_humas_at,
                        " . $this->kolom('p', 'layanan') . " AS layanan_po,
                        " . $this->kolom('p', 'humas_dibaca_at') . " AS humas_dibaca_at,
                        " . $this->kolom('p', 'disposisi_humas_at') . " AS disposisi_humas_at,
                        " . $this->kolom('p', 'catatan_humas') . " AS catatan_humas,
                        " . $this->kolom('p', 'mitra_dibaca_at') . " AS mitra_dibaca_at,
                        NULL AS tgl_proposal,
                        " . $this->kolom('p', 'status_review') . " AS status_review,
                        " . $this->kolom('p', 'ppk_status') . " AS ppk_status,
                        " . $this->kolom('p', 'ppk_dibaca_at') . " AS ppk_dibaca_at,
                        " . $this->kolom('p', 'validasi_keuangan_at') . " AS validasi_keuangan_at,
                        " . $this->kolom('p', 'po_ttd_at') . " AS po_ttd_at,
                        " . $this->kolom('p', 'kontrak_dibuat_at') . " AS kontrak_dibuat_at,
                        " . $this->kolom('p', 'kontrak_nomor') . " AS kontrak_nomor,
                        " . $this->kolom('p', 'po_ttd_nama') . " AS po_ttd_nama,
                        " . $this->kolom('p', 'po_ttd_oleh_nama') . " AS po_ttd_oleh_nama,
                        " . $this->kolom('p', 'kontrak_dibuat_oleh_nama') . " AS kontrak_dibuat_oleh_nama,
                        " . $this->kolom('p', 'dikirim_at') . " AS kirim_at,
                        " . $this->kolom('p', 'reviewed_at') . " AS katim_baca_at,
                        " . $this->kolom('p', 'disetujui_at') . " AS disetujui_at,
                        {$sqlBayar} AS total_terbayar, NULL AS tanggal_bayar_terakhir
                 FROM po_kegiatan p
                 " . ($adaArsip ? "LEFT JOIN tb_arsipsurat s ON s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = s.id_customer" : '') . "
                 WHERE p.layanan = '{$layanan}' AND (" . $syaratStatus . ")" . (($kal || $sert || $pen || $upr || $ins) ? '' : "
                   AND NOT EXISTS (SELECT 1 FROM order_layanan o2 JOIN tb_customer c2 ON c2.id_customer = o2.id_customer WHERE o2.id = p.order_id)") . "
                 ORDER BY p.created_at DESC"
            );
        } catch (\Throwable $e) {
            $galat = $e->getMessage();
            error_log('[PO Validasi Mitra] PO Pengujian gagal dimuat: ' . $e->getMessage());
            return [];
        }
        $peta = $this->petaNamaUser(array_map(function ($r) { return (int) ($r['created_by'] ?? 0); }, $rows));
        // PO Konsultansi: nama mitra dari surat penawaran (sil2020.tb_surat_keluar + tb_customer, id surat = order_id), bukan dari kolom PO
        $suratKon = [];
        if ($kon) {
            $sidKon = array_values(array_unique(array_filter(array_map(function ($r) { return (int) ($r['order_id'] ?? 0); }, $rows))));
            if ($sidKon) {
                try {
                    foreach ($this->db->exec('SELECT sk.id_surat_keluar AS id, c.nmcustomer, c.pt_cv FROM sil2020.tb_surat_keluar sk LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer WHERE sk.id_surat_keluar IN (' . implode(',', $sidKon) . ')') as $xk) { $suratKon[(int) $xk['id']] = $xk; }
                } catch (\Throwable $eKon) { error_log('[PO Validasi Mitra] nama mitra Konsultansi: ' . $eKon->getMessage()); }
            }
        }
        $hasil = [];
        foreach ($rows as $r) {
            if ($kon && isset($suratKon[(int) ($r['order_id'] ?? 0)]) && trim((string) $suratKon[(int) $r['order_id']]['nmcustomer']) !== '') {
                $r['nmcustomer'] = (string) $suratKon[(int) $r['order_id']]['nmcustomer'];
                $r['pt_cv'] = $suratKon[(int) $r['order_id']]['pt_cv'];
            }
            $r['nama_pembuat'] = isset($peta[(int) ($r['created_by'] ?? 0)]) ? $peta[(int) $r['created_by']] : '';
            $r['nama_katim'] = '';
            if ($kal) {
                $by = $this->biayaBayarKalibrasi((int) ($r['order_id'] ?? 0));   // biaya + pembayaran struktural order (dibaca sebelum order_id dikosongkan)
                $r['estimasi_biaya'] = $by['total'];
                $r['total_terbayar'] = $by['bayar'];   // struktural_bayar_kerjasama: dipakai petakan() untuk status lunas / bisa_validasi
                $r['order_id'] = 0;   // supaya perkayaInfoOrder() tidak mencocokkan id order Kalibrasi dengan order_layanan yang kebetulan bernomor sama
            }
            if ($sert || $pen || $upr || $ins || $kon) { $r['order_id'] = 0; }   // idem untuk id order Sertifikasi / Pendampingan / Uji Profisiensi (database lain) dan id surat keluar Konsultansi
            if (!$kal && !$sert) {   // Pengujian tanpa order_layanan: Estimasi Biaya dari RAB / biaya struktural, sama dengan Daftar PO
                $bp = \PoBiayaTanpaOrder::hitung($this->db, (int) $r['id']);
                if ($bp['biaya'] > 0) { $r['estimasi_biaya'] = $bp['biaya']; }
            }
            $hasil[] = $this->petakan($r);
        }
        return $this->perkayaInfoOrder($hasil);
    }

    /** Estimasi Biaya PO Kalibrasi = biaya struktural order Kalibrasi (struktural_biaya_kerjasama_total di tb_arsip_kalibrasi), acuan yang sama dengan form PO. 0 bila tidak ditemukan. */
    protected function biayaStrukturalKalibrasi($orderId) {
        $by = $this->biayaBayarKalibrasi($orderId);
        return $by['total'];
    }

    /** Biaya (struktural_biaya_kerjasama_total) dan pembayaran (struktural_bayar_kerjasama) order Kalibrasi, satu tabel tb_arsip_kalibrasi. */
    protected function biayaBayarKalibrasi($orderId) {
        $nol = ['total' => 0.0, 'bayar' => 0.0];
        if ($orderId <= 0 || !class_exists('PoKalibrasi')) { return $nol; }
        try {
            $o = \PoKalibrasi::ambil($this->db, $orderId);
            if (!$o) {   // order tersembunyi / disaring dari daftar: baca barisnya langsung (sama dengan PoKalibrasiController)
                $sk = \PoKalibrasi::skema($this->db, \PoKalibrasi::TABEL_ORDER);
                if ($sk !== '') {
                    $rr = $this->db->exec('SELECT * FROM `' . str_replace('`', '', $sk) . '`.`' . \PoKalibrasi::TABEL_ORDER . '` WHERE id_arsip_kalibrasi = ? LIMIT 1', [1 => $orderId]);
                    if ($rr) { $o = \PoKalibrasi::petakan($rr[0], [], []); }
                }
            }
            if (!$o) { return $nol; }
            return [
                'total' => !empty($o['biaya']['total']) ? (float) $o['biaya']['total'] : 0.0,
                'bayar' => !empty($o['biaya']['bayar_kerjasama']) ? (float) $o['biaya']['bayar_kerjasama'] : 0.0,
            ];
        } catch (\Throwable $e) {
            error_log('[PO Validasi Mitra] biaya struktural Kalibrasi: ' . $e->getMessage());
            return $nol;
        }
    }

    /**
     * Info order untuk tabel yang disamakan dengan Daftar Order / Daftar PO: nomor permintaan, tanggal order, saluran permohonan, durasi dan Estimasi Biaya.
     * Diambil dari model order yang sama dengan Daftar Order; kalau gagal, daftar tetap tampil tanpa info tambahan.
     */
    protected function perkayaInfoOrder(array $hasil) {
        $info = [];
        try {
            $ids = [];
            foreach ($hasil as $h) { if (!empty($h['order_id'])) { $ids[] = (int) $h['order_id']; } }
            if ($ids) {
                $model = new \OrderLayanan($this->db);
                foreach ($model->allWithRelasi('', '', '', 'all', 'semua', 'all', array_values(array_unique($ids))) as $ro) { $info[(int) $ro['id']] = $ro; }
            }
        } catch (\Throwable $e) { $info = []; }
        $petaMedia = [
            'whatsapp' => ['WhatsApp', 'bi-chat-dots'], 'telepon' => ['Telepon', 'bi-telephone'], 'email' => ['E-mail', 'bi-envelope-at'],
            'fax' => ['Fax', 'bi-printer'], 'datang_langsung' => ['Datang Langsung', 'bi-building'], 'website' => ['Website', 'bi-laptop'],
        ];
        $ordListPp = [];   // PO Pendampingan Teknis: daftar order (nomor + tanggal) per PO
        try {
            $idPpOrd = [];
            foreach ($hasil as $h) { if (!empty($h['pendampingan']) && empty($h['uji_profisiensi']) && empty($h['inspeksi']) && empty($h['konsultansi'])) { $idPpOrd[] = (int) $h['id']; } }
            if ($idPpOrd) { $ordListPp = \PoPendampingan::ordersPerPo($this->db, $idPpOrd); }
        } catch (\Throwable $e) { $ordListPp = []; }
        $ordListUp = [];   // PO Uji Profisiensi: daftar order (nomor, tanggal, mitra) per PO, sama tampilannya dengan Pendampingan Teknis
        try {
            $idUpOrd = [];
            foreach ($hasil as $h) { if (!empty($h['uji_profisiensi'])) { $idUpOrd[] = (int) $h['id']; } }
            if ($idUpOrd) { $ordListUp = \PoUjiProfisiensi::ordersPerPo($this->db, $idUpOrd); }
        } catch (\Throwable $e) { $ordListUp = []; }
        $ordListIn = [];   // PO Inspeksi: daftar order (nomor, tanggal, mitra) per PO, sama tampilannya dengan Uji Profisiensi
        try {
            $idInOrd = [];
            foreach ($hasil as $h) { if (!empty($h['inspeksi'])) { $idInOrd[] = (int) $h['id']; } }
            if ($idInOrd) { $ordListIn = \PoInspeksi::ordersPerPo($this->db, $idInOrd); }
        } catch (\Throwable $e) { $ordListIn = []; }
        $ordListPg = [];   // PO Pengujian dengan 2 order atau lebih: daftar order + biaya per PO (panel "N order")
        try {
            $idPgOrd = [];
            foreach ($hasil as $h) { if (!empty($h['pengujian'])) { $idPgOrd[] = (int) $h['id']; } }
            if ($idPgOrd) { $ordListPg = \PoPengujian::ordersPerPo($this->db, $idPgOrd); }
        } catch (\Throwable $e) { $ordListPg = []; }
        foreach ($hasil as &$h) {
            if (!empty($h['inspeksi'])) {   // Inspeksi: Estimasi Biaya / Terbayar = jumlah semua order di PO (sama dengan Daftar PO)
                $sTi = 0.0; $sBi = 0.0;
                foreach (($ordListIn[(int) $h['id']] ?? []) as $itI) { $sTi += (float) $itI['t']; $sBi += (float) $itI['b']; }
                if ($sTi > 0 || $sBi > 0) { $h['nilai'] = $sTi; $h['terbayar'] = $sBi; $h['lunas'] = ($sTi > 0 && $sBi >= $sTi); }
            }
            if (!empty($h['uji_profisiensi'])) {   // Uji Profisiensi: Estimasi Biaya / Terbayar = jumlah semua order di PO (sama dengan Daftar PO)
                $sTu = 0.0; $sBu = 0.0;
                foreach (($ordListUp[(int) $h['id']] ?? []) as $itU) { $sTu += (float) $itU['t']; $sBu += (float) $itU['b']; }
                if ($sTu > 0 || $sBu > 0) { $h['nilai'] = $sTu; $h['terbayar'] = $sBu; $h['lunas'] = ($sTu > 0 && $sBu >= $sTu); }
            }
            $ro = isset($info[(int) ($h['order_id'] ?? 0)]) ? $info[(int) $h['order_id']] : null;
            $pm = $petaMedia[$ro ? (string) ($ro['media_permohonan'] ?? '') : ''] ?? ['Surat', 'bi-envelope-paper'];
            $acuan = $ro ? (float) (($ro['estimasi_biaya'] ?? 0) ?: ($ro['biaya_po'] ?? 0)) : (float) ($h['nilai'] ?? 0);
            $bayar = $ro ? (float) ($ro['total_terbayar'] ?? 0) : (float) ($h['terbayar'] ?? 0);
            $lunas = $ro ? !empty($ro['bayar_lunas']) : !empty($h['lunas']);
            $h['punya_info_order'] = $ro !== null;
            $h['nomor_permintaan'] = $ro ? (string) ($ro['nomor_permintaan'] ?? '') : '';
            $h['tanggal_order']    = ($ro && !empty($ro['tanggal_masuk'])) ? date('d/m/Y', strtotime($ro['tanggal_masuk'])) : '';
            $h['order_list']       = !empty($h['inspeksi']) ? ($ordListIn[(int) $h['id']] ?? []) : (!empty($h['uji_profisiensi']) ? ($ordListUp[(int) $h['id']] ?? []) : (!empty($h['pendampingan']) ? ($ordListPp[(int) $h['id']] ?? []) : (!empty($h['pengujian']) ? ($ordListPg[(int) $h['id']] ?? []) : [])));
            $h['mitra_list']       = !empty($h['inspeksi']) ? \PoInspeksi::daftarMitra($h['order_list'], (string) $h['mitra']) : (!empty($h['uji_profisiensi']) ? \PoUjiProfisiensi::daftarMitra($h['order_list'], (string) $h['mitra']) : []);
            $h['up_rinci']         = !empty($h['inspeksi']) ? \PoInspeksi::rincianBiaya($h['order_list']) : (!empty($h['uji_profisiensi']) ? \PoUjiProfisiensi::rincianBiaya($h['order_list']) : (!empty($h['pendampingan']) ? \PoPendampingan::rincianBiaya($h['order_list']) : (!empty($h['pengujian']) ? \PoPendampingan::rincianBiaya($h['order_list']) : [])));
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
            if ((!empty($h['uji_profisiensi']) || !empty($h['inspeksi'])) && !$lunas && $bayar > 0 && $acuan > $bayar) { $h['eb_sisa'] = number_format($acuan - $bayar, 0, ',', '.'); }
        }
        unset($h);
        return $hasil;
    }

    /** Waktu Humas pertama kali membuka PO (setelah PO masuk), atau '' bila belum. */
    protected static function bacaHumas(array $r) {
        $b = self::tanggalJam((string) ($r['humas_dibaca_at'] ?? ''));
        if ($b === '') { return ''; }
        $m = self::tanggalJam((string) ($r['disposisi_humas_at'] ?? ''));
        if ($m !== '' && strtotime($b) < strtotime($m)) { return ''; }
        return $b;
    }

    /** Baris DB -> item JSON (daftar + bahan panel samping / tab Alur). */
    protected function petakan(array $r) {
        $nilai = !empty($r['nominal_penawaran']) ? (float) $r['nominal_penawaran'] : (float) $r['estimasi_biaya'];
        $terbayar = (float) $r['total_terbayar'];
        $lunas = ($nilai > 0 && $terbayar >= $nilai) || strtolower((string) ($r['status_keuangan'] ?? '')) === 'lunas';
        $punyaKesanggupan = !empty($r['skb_terverifikasi']) || (!empty($r['surat_kesanggupan_bayar']) && strtolower((string) ($r['status_keuangan'] ?? '')) === 'lunas');
        $verif = self::tanggalJam((string) ($r['verifikasi_humas_at'] ?? ''));
        $tglValidasi = self::tanggalJam((string) ($r['tervalidasi_mitra_at'] ?? ''));
        $ts = $tglValidasi !== '' ? strtotime($tglValidasi) : false;
        $divalidasi = ((string) $r['status']) !== 'terkirim' && $tglValidasi !== '';
        // PO awal = sudah dikirim PIC tetapi belum giliran Tim Mitra (belum disetujui Ketua Tim, atau belum diverifikasi Humas). Hanya dilihat.
        $sr = strtolower(trim((string) ($r['status_review'] ?? '')));
        // PO Pengujian: alurnya Ketua Tim -> Tim Mitra -> PPK BLU (tanpa Humas), jadi setelah disetujui Ketua Tim langsung giliran Tim Mitra
        $pengujian = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'pengujian';
        $kalibrasi = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'kalibrasi';   // PO Kalibrasi: alur sama dengan Pengujian (tanpa Humas), dibuka di Daftar PO layanan Kalibrasi
        $sertifikasi = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'sertifikasi';   // PO Sertifikasi: alur sama dengan Pengujian (tanpa Humas), dibuka di Daftar PO layanan Sertifikasi
        $pendampingan = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'pendampingan_teknis';   // PO Pendampingan Teknis: alur sama (tanpa Humas), dibuka di slide halaman ini
        $ujiProf = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'uji_profesiensi';   // PO Uji Profisiensi: alur sama dengan Pendampingan (tanpa Humas), dibuka di slide halaman ini
        $inspeksiPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'inspeksi';   // PO Inspeksi: alur sama dengan Uji Profisiensi (tanpa Humas), dibuka di slide halaman ini
        $konsultansiPo = strtolower(trim((string) ($r['layanan_po'] ?? ''))) === 'konsultansi';   // PO Konsultansi: alur sama dengan Inspeksi (tanpa Humas), dibuka di slide halaman ini
        $pendampingan = $pendampingan || $ujiProf || $inspeksiPo || $konsultansiPo;   // Uji Profisiensi, Inspeksi dan Konsultansi memakai slide yang sama dengan Pendampingan (bedanya hanya alamat rute: 'pg_slug')
        $awal = ((string) $r['status']) === 'terkirim' && !($sr === 'disetujui' && ($verif !== '' || $pengujian || $kalibrasi || $sertifikasi || $pendampingan));
        $awalKey = ''; $awalTeks = ''; $awalOleh = '';
        if ($awal) {
            if ($sr === 'perlu_revisi')      { $awalKey = 'revisi_po'; $awalTeks = 'Revisi PO dikerjakan';          $awalOleh = 'Ketua Pelaksana'; }
            elseif ($sr === 'direvisi')      { $awalKey = 'katim';     $awalTeks = 'Review hasil revisi PO';        $awalOleh = 'Ketua Tim'; }
            elseif ($sr === 'disetujui')     { $awalKey = 'humas';     $awalTeks = 'Verifikasi Humas';              $awalOleh = 'Humas'; }
            else                              { $awalKey = 'katim';     $awalTeks = 'Review Ketua Tim';              $awalOleh = 'Ketua Tim'; }
        }
        $tglKirim = self::tanggalJam((string) ($r['kirim_at'] ?? ''));
        return [
            'id'                 => (int) $r['id'],
            'order_id'           => (int) ($r['order_id'] ?? 0),
            'nomor'              => (string) $r['nomor_po'],
            'order'              => (string) $r['nomor_order'],
            'mitra'              => $this->formatMitra($r['nmcustomer'], $r['pt_cv']),
            'judul'              => (string) $r['judul_kegiatan'],
            'divisi'             => (string) $r['jenis_layanan_opti'],
            'nilai'              => $nilai,
            'terbayar'           => $terbayar,
            'lunas'              => $lunas,
            'punya_kesanggupan'  => $punyaKesanggupan,
            'bisa_validasi'      => !$awal && ($lunas || $terbayar > 0 || $punyaKesanggupan || $pendampingan),   // Pendampingan Teknis: tanpa syarat pembayaran order
            'tanggal_bayar'      => $r['tanggal_bayar_terakhir'],
            // waktu PO masuk ke Tim Mitra = saat Humas memverifikasi (cadangan: waktu terakhir PO diubah)
            'dikirim'            => $verif !== '' ? $verif : (($pengujian || $kalibrasi || $sertifikasi || $pendampingan) && self::tanggalJam((string) ($r['disetujui_at'] ?? '')) !== '' ? self::tanggalJam((string) $r['disetujui_at']) : (($awal && $tglKirim !== '') ? $tglKirim : self::tanggalJam((string) ($r['updated_at'] ?: $r['created_at'])))),
            // PO Pengujian dikerjakan di Daftar PO layanan Pengujian (panel alurnya sendiri); baris di daftar gabungan ini hanya mengantar ke sana
            'pengujian'          => $pengujian,
            'kalibrasi'          => $kalibrasi,
            'sertifikasi'        => $sertifikasi,
            'pendampingan'       => $pendampingan,
            'uji_profisiensi'    => $ujiProf,
            'inspeksi'           => $inspeksiPo,
            'konsultansi'        => $konsultansiPo,
            'pg_slug'            => $ujiProf ? 'uji-profisiensi' : ($inspeksiPo ? 'inspeksi' : ($konsultansiPo ? 'konsultansi' : 'pendampingan')),
            'awal'               => $awal,
            'awal_key'           => $awalKey,
            'awal_teks'          => $awalTeks,
            'awal_oleh'          => $awalOleh,
            // dibaca hanya dihitung kalau terjadi SETELAH PO masuk ke Tim Mitra
            'dibaca_at'          => $awal ? '' : $this->bacaSetelahMasuk($r),
            'divalidasi'         => $divalidasi,
            'tgl_validasi'       => $tglValidasi,
            'tanggal'            => $tglValidasi !== '' ? substr($tglValidasi, 0, 10) : null,
            'bulan'              => $ts ? (int) date('n', $ts) : null,
            'tahun'              => $ts ? (int) date('Y', $ts) : null,
            'catatan'            => (string) ($r['catatan_tim_mitra'] ?? ''),
            // ---- bahan tab Alur dan header panel ----
            'pembuat'            => (string) ($r['nama_pembuat'] ?? ''),
            'katim'              => (string) ($r['nama_katim'] ?? ''),
            'dibuat_at'          => self::tanggalJam((string) ($r['created_at'] ?? '')),
            'kirim_at'           => self::tanggalJam((string) ($r['kirim_at'] ?? '')),
            'katim_baca_at'      => self::tanggalJam((string) ($r['katim_baca_at'] ?? '')),
            'disetujui_at'       => self::tanggalJam((string) ($r['disetujui_at'] ?? '')),
            'humas_baca_at'      => self::tanggalJam((string) ($r['humas_dibaca_at'] ?? '')),
            'humas_valid_at'     => $verif,
            'catatan_humas'      => (string) ($r['catatan_humas'] ?? ''),
            'mitra_valid_at'     => $tglValidasi,
            'ppk_valid_at'       => self::tanggalJam((string) ($r['validasi_keuangan_at'] ?? '')),
            // untuk posisi akhir di kolom Status PO: PO belum / sudah di TTD, PKS telah dibuat
            'ttd_at'             => self::tanggalJam((string) ($r['po_ttd_at'] ?? '')),
            // PO Selesai = order sudah diselesaikan Ketua Tim (Laporan Akhir selesai) atau sudah ditutup lewat BAST (status order 'selesai'); aturan sama dengan Daftar PO Ketua Tim
            'order_selesai'      => self::tanggalJam((string) ($r['laporan_akhir_selesai_at'] ?? '')) !== '' || strtolower(trim((string) ($r['order_status'] ?? ''))) === 'selesai',
            'order_selesai_at'   => self::tanggalJam((string) ($r['laporan_akhir_selesai_at'] ?? '')),
            'kontrak_at'         => self::tanggalJam((string) ($r['kontrak_dibuat_at'] ?? '')),
            'kontrak_nomor'      => (string) ($r['kontrak_nomor'] ?? ''),
            'kontrak_oleh'       => (string) ($r['kontrak_dibuat_oleh_nama'] ?? ''),
            'ttd_nama'           => (string) ($r['po_ttd_nama'] ?? ''),
            'ttd_oleh'           => (string) ($r['po_ttd_oleh_nama'] ?? ''),
            'url_ttd'            => trim((string) ($r['po_ttd_at'] ?? '')) !== '' ? (\Base::instance()->get('BASE') . '/po-kegiatan/' . (int) $r['id'] . '/po-ttd-mitra') : '',
            'kontrak_url'        => trim((string) ($r['kontrak_dibuat_at'] ?? '')) !== '' ? $this->urlPksKartu($r['id']) : '',
            // untuk kolom Status PO: revisi PPK BLU dan sudah dibuka PPK BLU atau belum (penanda di-reset tiap perpindahan tahap)
            'ppk_status'         => (string) ($r['ppk_status'] ?? ''),
            // ---- Map Kendali F.PJT-12-03/1 (kartu di tab Berkas; hanya tanggal, jam tidak dipakai) ----
            'disiapkan'          => ((string) ($r['jenis_layanan_opti'] ?? '')) !== '' ? 'Tim Kerja OPTI ' . ucfirst(strtolower((string) $r['jenis_layanan_opti'])) : 'Tim Kerja OPTI',
            'map' => [
                'proposal' => self::tanggal((string) ($r['tgl_proposal'] ?? '')),
                'humas'    => self::tanggal(self::bacaHumas($r)),   // Humas hanya melihat: tanggal pertama kali membuka PO
                'mitra'    => self::tanggal((string) ($r['tervalidasi_mitra_at'] ?? '')),
                'keuangan' => self::tanggal((string) ($r['validasi_keuangan_at'] ?? '')),
            ],
            'ppk_baca_at'        => $tglValidasi !== '' ? self::tanggalJam((string) ($r['ppk_dibaca_at'] ?? '')) : '',
        ];
    }

    /* ============================================================
     * API
     * ============================================================ */

    /** POST /po-kegiatan/@id/baca-mitra -- Tim Mitra membuka PO: catat waktu baca (sekali saja; dihitung ulang kalau PO masuk lagi). */
    public function baca($f3, $params) {
        list($po, $order) = $this->akses((int) $params['id']);
        if (!$this->pastikanKolomBaca()) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom penanda baca belum tersedia di database.'], 500);
        }
        $id = (int) $po['id'];
        $r = [];
        try {
            $this->db->exec(
                "UPDATE po_kegiatan SET mitra_dibaca_at = NOW()
                 WHERE id = ? AND status = 'terkirim' AND status_review = 'disetujui' AND verifikasi_humas_at IS NOT NULL
                   AND (mitra_dibaca_at IS NULL OR mitra_dibaca_at < verifikasi_humas_at)",
                [1 => $id]
            );
            $r = $this->db->exec("SELECT mitra_dibaca_at, verifikasi_humas_at FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => $id]);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mencatat waktu baca.'], 500);
        }
        $this->keluarkanJson(['ok' => true, 'waktu' => !empty($r[0]) ? $this->bacaSetelahMasuk($r[0]) : null]);
    }

    /** GET /po-kegiatan/@id/validasi-bukti/@pid[?unduh=1] -- file bukti pembayaran satu termin (harus milik order PO ini). Hak akses: Tim Mitra dan Superadmin. */
    public function berkasBukti($f3, $params) {
        list($po, $order) = $this->akses((int) $params['id']);
        $this->wajibVerifikasiHumas($po);
        $r = $this->safeExec(
            "SELECT bukti_bayar, termin_ke FROM opti_pembayaran WHERE id = ? AND order_id = ? LIMIT 1",
            [1 => (int) $params['pid'], 2 => (int) $order['id']]
        );
        $this->kirimBerkas(!empty($r) ? $r[0]['bukti_bayar'] : null, 'Bukti-Pembayaran-Termin-' . (!empty($r) ? (int) $r[0]['termin_ke'] : 0) . '-' . $po['nomor_po']);
    }

    /** Kirim berkas bukti bayar ke browser (sama dengan PoReviewController::kirimBerkas). */
    protected function kirimBerkas($relPath, $namaUnduh) {
        $relPath = ltrim((string) $relPath, "/\\");
        if ($relPath === '') { $this->f3->error(404, 'Berkas tidak tersedia.'); return; }
        $appRoot = str_replace('\\', '/', dirname(__DIR__, 2));
        $docRoot = rtrim(str_replace('\\', '/', (string) $this->f3->get('ROOT')), '/\\');
        $nama = basename($relPath);

        $kandidat = [
            $appRoot . '/' . $relPath,
            $appRoot . '/public/' . $relPath,
            $appRoot . '/storage/' . $relPath,
            $appRoot . '/storage/pembayaran/' . $nama,
            $appRoot . '/uploads/' . $nama,
            $appRoot . '/uploads/bukti_bayar/' . $nama,
            $docRoot . '/' . $relPath,
            $docRoot . '/storage/pembayaran/' . $nama,
            $docRoot . '/uploads/bukti_bayar/' . $nama,
            $relPath,
        ];
        $path = null;
        foreach ($kandidat as $k) {
            if ($k !== '' && is_file($k)) { $path = $k; break; }
        }
        if (!$path) { $this->f3->error(404, 'Berkas tidak ditemukan di server.'); return; }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        if (!isset($mime[$ext])) { $this->f3->error(404, 'Jenis berkas tidak didukung.'); return; }

        $unduh = (string) $this->f3->get('GET.unduh') === '1';
        $bersih = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $namaUnduh), '-') . '.' . $ext;
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: ' . $mime[$ext]);
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $bersih . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=300');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /**
     * Berkas order untuk tab Berkas pada slide (Surat Masuk Permohonan, Proposal Riset / Teknis, Surat Penawaran Harga, Surat Kesanggupan Bayar).
     * Isi dan keterangannya disamakan dengan modal berkas di detail order (BerkasController). Alamat file memakai route yang hanya butuh
     * login / izin lihat surat (bukan /pembayaran/bukti yang khusus Keuangan). $skbUrl = alamat file Surat Kesanggupan Bayar milik halaman ini.
     */
    protected function dokumenOrder($orderId, $skbUrl = null) {
        $base = (string) $this->f3->get('BASE');
        $orderId = (int) $orderId;
        $baru = function ($kunci, $label, $ikon, $warna, $sub, $kosong = 'Belum Ada') {
            return ['kunci' => $kunci, 'label' => $label, 'ikon' => $ikon, 'warna' => $warna, 'sub' => $sub, 'ket' => '', 'ada' => false, 'url' => null,
                    'badge' => '', 'kosong' => $kosong, 'nomor' => '', 'tanggal' => '', 'pengirim' => '', 'nominal' => 0,
                    'status_respon' => '', 'status_proposal' => '', 'file_name' => '', 'perihal' => ''];
        };
        $hasil = [];
        $o = $this->safeExec("SELECT id_surat_masuk, jenis_layanan_opti FROM order_layanan WHERE id = ? LIMIT 1", [1 => $orderId]);
        $o = !empty($o) ? $o[0] : [];
        $divisi = strtolower((string) (isset($o['jenis_layanan_opti']) ? $o['jenis_layanan_opti'] : ''));

        // 1. Surat Masuk Permohonan
        $sm = $baru('surat_masuk', 'Surat Masuk Permohonan', 'bi-envelope-paper-fill', 'amber', 'Dokumen permohonan kerjasama layanan dari mitra industri', 'Tidak Ada');
        if (!empty($o['id_surat_masuk']) && $this->dbSekretariat) {
            try {
                $s = $this->dbSekretariat->exec(
                    "SELECT a.id_arsip, a.nomor_surat, a.tanggal_surat, a.perihal, a.nama_berkas, COALESCE(c.nmcustomer, 'Mitra Pemohon') AS pengirim, c.pt_cv
                     FROM tb_arsipsurat a LEFT JOIN tb_customer c ON a.id_customer = c.id_customer WHERE a.id_arsip = ? LIMIT 1",
                    [1 => (int) $o['id_surat_masuk']]
                );
                if (!empty($s)) {
                    $sm['ada'] = true;
                    $sm['url'] = $base . '/surat-masuk/' . (int) $s[0]['id_arsip'] . '/pdf';
                    $sm['nomor'] = (string) $s[0]['nomor_surat'];
                    $sm['tanggal'] = (string) $s[0]['tanggal_surat'];
                    $sm['perihal'] = (string) $s[0]['perihal'];
                    $sm['file_name'] = !empty($s[0]['nama_berkas']) ? basename((string) $s[0]['nama_berkas']) : '';
                    $sm['pengirim'] = class_exists('Customer') ? (string) \Customer::formatNamaPerusahaan(isset($s[0]['pt_cv']) ? $s[0]['pt_cv'] : '', $s[0]['pengirim']) : (string) $s[0]['pengirim'];
                }
            } catch (\Throwable $e) { /* data surat masuk bersifat pelengkap */ }
        }
        $sm['ket'] = $sm['ada'] ? 'Surat permohonan resmi dari mitra pemohon telah terdaftar di loket sekretariat.'
                                : 'Order diproses secara mandiri atau belum ditautkan dengan registrasi surat masuk loket balai.';
        $hasil[] = $sm;

        // 2. Proposal Riset / Teknis (hanya bila divisi selulosa atau order memang punya proposal)
        $pr = $this->safeExec("SELECT id, file_proposal, judul_proposal, status_proposal FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1", [1 => $orderId]);
        if ($divisi === 'selulosa' || !empty($pr)) {
            $pr = !empty($pr) ? $pr[0] : [];
            $p = $baru('proposal', 'Proposal Riset / Teknis', 'bi-journal-text', 'danger', 'Dokumen kajian metodologi, parameter analisis, dan perencanaan teknis');
            $stp = (string) (isset($pr['status_proposal']) ? $pr['status_proposal'] : '');
            if (!empty($pr['file_proposal'])) {
                $p['ada'] = true;
                $p['url'] = $base . '/proposal/' . (int) $pr['id'] . '/file';
                $p['file_name'] = basename((string) $pr['file_proposal']);
            }
            $p['status_proposal'] = $stp !== '' ? ucwords(str_replace('_', ' ', $stp)) : '';
            $p['perihal'] = (string) (isset($pr['judul_proposal']) ? $pr['judul_proposal'] : '');
            $p['ket'] = !empty($pr) ? 'Proposal kajian teknis & metodologi riset telah disusun (' . ($p['status_proposal'] !== '' ? $p['status_proposal'] : 'Draft') . ').'
                                    : 'Proposal riset/kajian teknis belum disusun oleh PIC Teknis.';
            if (!empty($pr) && !$p['ada']) { $p['kosong'] = 'Belum Ada File'; }
            $hasil[] = $p;
        }

        // 3. Surat Penawaran Harga
        $sp = $this->safeExec(
            "SELECT id, nomor_surat, tanggal_surat, nominal_penawaran, status_respon_klien, file_lampiran FROM tb_surat_penawaran
             WHERE order_id = ? ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1",
            [1 => $orderId]
        );
        $sp = !empty($sp) ? $sp[0] : [];
        $q = $baru('penawaran', 'Surat Penawaran Harga (SPH)', 'bi-file-earmark-text-fill', 'primary', 'Dokumen resmi penawaran tarif PNBP dan ruang lingkup pekerjaan', 'Belum Diterbitkan');
        $st = strtolower((string) (isset($sp['status_respon_klien']) ? $sp['status_respon_klien'] : ''));
        if (!empty($sp['file_lampiran'])) {
            $q['url'] = $base . '/penawaran/' . (int) $sp['id'] . '/lampiran';
            $q['file_name'] = basename((string) $sp['file_lampiran']);
        } elseif (!empty($sp['nomor_surat'])) {
            $q['url'] = $base . '/surat-penawaran/' . $orderId . '/pdf?id=' . (int) $sp['id'];
        }
        $q['ada'] = $q['url'] !== null;
        $q['nomor'] = (string) (isset($sp['nomor_surat']) ? $sp['nomor_surat'] : '');
        $q['tanggal'] = (string) (isset($sp['tanggal_surat']) ? $sp['tanggal_surat'] : '');
        $q['nominal'] = (float) (isset($sp['nominal_penawaran']) ? $sp['nominal_penawaran'] : 0);
        $q['status_respon'] = strtoupper($st);
        if ($st === 'deal') { $q['badge'] = 'Disepakati (DEAL)'; $q['ket'] = 'Surat penawaran harga telah disepakati oleh mitra (Status: DEAL).'; }
        elseif ($st === 'terkirim') { $q['badge'] = 'Terkirim / Negosiasi'; $q['ket'] = 'Surat penawaran harga telah dikirimkan ke mitra dan menunggu konfirmasi persetujuan.'; }
        elseif ($q['ada']) { $q['badge'] = 'Draft Penawaran'; $q['ket'] = 'Surat penawaran telah dirancang dan tersimpan dalam sistem.'; }
        else { $q['ket'] = 'Surat Penawaran Harga (SPH) belum diterbitkan oleh Tim Pemasaran.'; }
        $hasil[] = $q;

        // 3b. Surat Penawaran Bertanda Tangan (sama dengan modal berkas di detail order: file TTD yang ditautkan pada Tahap 5 Deal)
        $tt = $this->safeExec(
            "SELECT id, nomor_surat, tanggal_surat, file_penawaran_ttd FROM tb_surat_penawaran
             WHERE order_id = ? ORDER BY (COALESCE(file_penawaran_ttd, '') <> '') DESC, (status_respon_klien = 'deal') DESC, id DESC LIMIT 1",
            [1 => $orderId]
        );
        $tt = !empty($tt) ? $tt[0] : [];
        $qt = $baru('penawaran_ttd', 'Surat Penawaran Bertanda Tangan', 'bi-patch-check-fill', 'success', 'Arsip Surat Penawaran Resmi yang telah ditandatangani (Tahap 5 Deal)', 'Belum Ada');
        if (!empty($tt['file_penawaran_ttd'])) {
            $qt['ada'] = true;
            $qt['url'] = $base . '/surat-penawaran/' . (int) $tt['id'] . '/dokumen-deal/penawaran_ttd/preview';
            $qt['file_name'] = basename((string) $tt['file_penawaran_ttd']);
            $qt['nomor'] = (string) (isset($tt['nomor_surat']) ? $tt['nomor_surat'] : '');
            $qt['tanggal'] = (string) (isset($tt['tanggal_surat']) ? $tt['tanggal_surat'] : '');
            $qt['ket'] = 'Surat Penawaran Bertanda Tangan telah ditautkan dari arsip surat keluar.';
        } else {
            $qt['ket'] = 'Surat Penawaran Bertanda Tangan belum ditautkan pada Tahap 5 Deal.';
        }
        $hasil[] = $qt;

        // 4. Surat Kesanggupan Bayar
        $skb = $this->safeExec(
            "SELECT surat_kesanggupan_bayar FROM tb_surat_penawaran WHERE order_id = ? AND surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar <> '' ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1",
            [1 => $orderId]
        );
        $b = $baru('kesanggupan', 'Surat Kesanggupan Bayar (SKB)', 'bi-file-earmark-check-fill', 'indigo', 'Surat komitmen penjaminan pembayaran dari mitra sebelum pekerjaan dimulai', 'Tidak Ada');
        $b['ada'] = !empty($skb) && $skbUrl !== null;
        $b['url'] = $b['ada'] ? $skbUrl : null;
        $b['file_name'] = !empty($skb) ? basename((string) $skb[0]['surat_kesanggupan_bayar']) : '';
        $b['ket'] = $b['ada'] ? 'Surat pernyataan kesanggupan pembayaran dari mitra industri telah diunggah.'
                              : 'Mitra memilih skema pelunasan langsung/termin reguler tanpa penjaminan Surat Kesanggupan Bayar.';
        $hasil[] = $b;
        return $hasil;
    }

    /** GET /po-kegiatan/@id/validasi-detail */
    public function detailJson($f3, $params) {
        list($po, $order) = $this->akses((int) $params['id']);
        // Dilihat saja boleh sebelum PO diverifikasi Humas (PO "Sedang Berjalan" yang baru dikirim PIC); verifikasi/catatan/validasi tetap wajib lewat Humas.
        $belumGiliran = (string) $po['status'] === 'terkirim' && !$this->sudahVerifikasiHumas($po);

        $sp = $this->safeExec(
            "SELECT surat_kesanggupan_bayar, nominal_penawaran FROM tb_surat_penawaran
             WHERE order_id = ? AND status_respon_klien = 'deal' ORDER BY id DESC LIMIT 1",
            [1 => (int) $order['id']]
        );
        $sp = !empty($sp) ? $sp[0] : [];

        $nilai = !empty($sp['nominal_penawaran']) ? (float) $sp['nominal_penawaran'] : (float) $order['estimasi_biaya'];

        $bayarRows = $this->safeExec(
            "SELECT id, termin_ke, jumlah, tanggal_bayar, status_verifikasi, bukti_bayar
             FROM opti_pembayaran WHERE order_id = ? ORDER BY termin_ke ASC",
            [1 => (int) $order['id']]
        );
        $totalTerbayar = 0;
        $termin = [];
        foreach ($bayarRows as $b) {
            if ($b['status_verifikasi'] === 'terverifikasi') { $totalTerbayar += (float) $b['jumlah']; }
            $termin[] = [
                'termin_ke'         => (int) $b['termin_ke'],
                'jumlah'            => (float) $b['jumlah'],
                'tanggal_bayar'     => $b['tanggal_bayar'],
                'status_verifikasi' => $b['status_verifikasi'],
                // lewat endpoint halaman ini (hak akses Tim Mitra), BUKAN /pembayaran/bukti yang khusus Keuangan dan Superadmin
                'url'               => !empty($b['bukti_bayar']) ? ($f3->get('BASE') . '/po-kegiatan/' . (int) $po['id'] . '/validasi-bukti/' . (int) $b['id']) : null,
            ];
        }

        $kesanggupanAda = !empty($sp['surat_kesanggupan_bayar']);
        $skbVerifRows = $this->safeExec(
            "SELECT COUNT(*) AS c FROM opti_pembayaran WHERE order_id = ? AND is_kesanggupan_bayar = 1 AND status_verifikasi = 'terverifikasi'",
            [1 => (int) $order['id']]
        );
        $kesanggupanTerverifikasi = (!empty($skbVerifRows) && (int) ($skbVerifRows[0]['c'] ?? 0) > 0)
            || ($kesanggupanAda && $totalTerbayar > 0);
        $lunasOrder = ($nilai > 0 && $totalTerbayar >= $nilai) || strtolower(trim((string) ($order['status_keuangan'] ?? ''))) === 'lunas';   // sama dengan pengecekan di validasi()

        // Riwayat untuk tab Alur: catatan otomatis sistem pada thread PO (disetujui, minta revisi, buka kembali, dst.)
        $riwayat = [];
        foreach ($this->safeExec("SELECT pesan, created_at FROM po_chat WHERE po_id = ? AND sistem = 1 ORDER BY id ASC", [1 => (int) $po['id']]) as $m) {
            $riwayat[] = ['pesan' => (string) $m['pesan'], 'waktu' => (string) $m['created_at']];
        }

        $this->keluarkanJson([
            'ok' => true,
            'riwayat' => $riwayat,
            'po' => [
                'id' => (int) $po['id'],
                'nomor' => (string) $po['nomor_po'],
                'catatan' => (string) ($po['catatan_tim_mitra'] ?? ''),
                'sudah_disetujui' => $po['status'] !== 'terkirim',
                'belum_giliran' => $belumGiliran,
            ],
            'order' => ['nomor' => (string) $order['nomor_order'], 'judul' => (string) $order['judul_kegiatan']],
            'nilai' => $nilai,
            'total_terbayar' => $totalTerbayar,
            'lunas' => $lunasOrder,
            'kesanggupan' => [
                'ada' => $kesanggupanAda,
                'url' => $kesanggupanAda ? ($f3->get('BASE') . '/penawaran/surat-kesanggupan/' . (int) $order['id']) : null,
            ],
            'termin' => $termin,
            'dokumen' => $this->dokumenOrder((int) $order['id'], $kesanggupanAda ? ($f3->get('BASE') . '/penawaran/surat-kesanggupan/' . (int) $order['id']) : null),
            'bisa_validasi' => !$belumGiliran && ($lunasOrder || $totalTerbayar > 0 || $kesanggupanTerverifikasi),   // lunas, ada termin terverifikasi, ATAU Surat Kesanggupan Bayar
        ]);
    }

    /** POST /po-kegiatan/@id/catatan-mitra -- simpan catatan tanpa validasi */
    public function simpanCatatan($f3, $params) {
        list($po, $order) = $this->akses((int) $params['id']);
        $this->wajibVerifikasiHumas($po);

        $catatan = trim((string) $f3->get('POST.catatan'));
        try {
            $this->db->exec("UPDATE po_kegiatan SET catatan_tim_mitra = ? WHERE id = ?", [1 => $catatan, 2 => (int) $po['id']]);
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan catatan.'], 500);
        }
        $this->keluarkanJson(['ok' => true]);
    }

    /** POST /po-kegiatan/@id/validasi */
    public function validasi($f3, $params) {
        list($po, $order) = $this->akses((int) $params['id']);
        $uid = (int) $this->getUserId();

        if (strtolower(trim((string) ($order['status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, (int) $order['id'])) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci. Hubungi Superadmin untuk membuka izin edit.'], 422);
        }
        if ($po['status'] === 'disetujui_mitra' || $po['status'] === 'disetujui') {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini sudah diverifikasi sebelumnya.'], 422);
        }
        if ($po['status'] !== 'terkirim') {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini belum dikirim, jadi belum bisa diverifikasi.'], 422);
        }
        if ((string) ($po['status_review'] ?? '') !== 'disetujui') {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini belum disetujui Ketua Tim.'], 422);
        }
        $this->wajibVerifikasiHumas($po);

        // cek ulang di server -- jangan percaya tombol frontend doang
        $sp = $this->safeExec(
            "SELECT surat_kesanggupan_bayar, nominal_penawaran FROM tb_surat_penawaran
             WHERE order_id = ? AND status_respon_klien = 'deal' ORDER BY id DESC LIMIT 1",
            [1 => (int) $order['id']]
        );
        $sp = !empty($sp) ? $sp[0] : [];
        $nilai = !empty($sp['nominal_penawaran']) ? (float) $sp['nominal_penawaran'] : (float) $order['estimasi_biaya'];
        $totalTerbayar = (float) $this->safeExecScalar(
            "SELECT COALESCE(SUM(jumlah),0) FROM opti_pembayaran WHERE order_id = ? AND status_verifikasi = 'terverifikasi'",
            [1 => (int) $order['id']]
        );
        $skbVerifCount = (int) $this->safeExecScalar(
            "SELECT COUNT(*) FROM opti_pembayaran WHERE order_id = ? AND is_kesanggupan_bayar = 1 AND status_verifikasi = 'terverifikasi'",
            [1 => (int) $order['id']]
        );
        $statusKeuOrd = strtolower(trim((string) ($order['status_keuangan'] ?? '')));
        $lunas = ($nilai > 0 && $totalTerbayar >= $nilai) || $statusKeuOrd === 'lunas';
        $kesanggupanAda = $skbVerifCount > 0 || (!empty($sp['surat_kesanggupan_bayar']) && ($statusKeuOrd === 'lunas' || $totalTerbayar > 0));

        // PO ditahan hanya kalau belum ada pembayaran sama sekali (minimal Termin 1 / Lunas) DAN tidak ada Surat Kesanggupan Bayar
        if (!$lunas && $totalTerbayar <= 0 && !$kesanggupanAda) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Belum bisa diverifikasi: order ini belum ada pembayaran (minimal Termin 1 / Lunas) dan belum ada Surat Kesanggupan Bayar.'], 422);
        }

        $catatan = trim((string) $f3->get('POST.catatan'));

        // [PENTING] status -> 'disetujui_mitra' (bukan status_review); status_review & disposisi_humas_at
        // tidak disentuh (sudah diisi saat Ketua Tim menyetujui PO).
        try {
            $this->db->exec(
                "UPDATE po_kegiatan
                    SET status = 'disetujui_mitra',
                        tervalidasi_mitra_at = NOW(), tervalidasi_mitra_by = ?,
                        catatan_tim_mitra = ?,
                        reviewed_at = COALESCE(reviewed_at, NOW()), reviewed_by = COALESCE(reviewed_by, ?)
                  WHERE id = ? AND status = 'terkirim' AND status_review = 'disetujui' AND verifikasi_humas_at IS NOT NULL",
                [1 => $uid, 2 => $catatan, 3 => $uid, 4 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan verifikasi: ' . $e->getMessage()], 500);
        }

        // catatan sistem di thread PO (kalau tabel po_chat ada) -- biar pembuat PO (tim_kerja) kebagian notifikasi
        if (class_exists('PoReviewController')) {
            try {
                \PoReviewController::catatPesanSistem($this->db, (int) $po['id'], $uid, 'katim', 'PO diverifikasi Tim Mitra (pembayaran OK).');
            } catch (\Exception $e) {}
        }

        // [BARU] Notifikasi lonceng ke PPK BLU -- giliran PPK BLU memverifikasi PO (halaman /po-ppk)
        try {
            \PoReviewController::lonceng(
                $this->db,
                \PoRevisiPpkController::idPpk($this->db),
                'PO Menunggu Verifikasi PPK BLU',
                "PO #{$po['nomor_po']} untuk Order #{$order['nomor_order']} ({$order['judul_kegiatan']}) sudah diverifikasi Tim Mitra, menunggu verifikasi PPK BLU.",
                '/po-ppk', 'primary', 'bi-clipboard-check', (int) $order['id'], (int) $po['id']
            );
        } catch (\Throwable $eNotif2) {}

        $this->keluarkanJson(['ok' => true]);
    }

    /* ============================================================
     * HELPER
     * ============================================================ */

    /**
     * [FIX] Kolom po_kegiatan.status di beberapa server masih ENUM('draft','kirim')
     * (skema lama) padahal kode di sini pakai nilai 'terkirim'/'disetujui_mitra'.
     * Lebar-in jadi VARCHAR biar nilai baru 'disetujui_mitra' gak ditolak / ke-coerce
     * jadi string kosong oleh MySQL. Pola sama kayak ensureSchemaNomorPo() di
     * PoKegiatanController, jadi gak perlu migrasi manual di server produksi.
     */
    protected function ensureSchemaStatusMitra(): void {
        static $done = false;
        if ($done) return;
        try {
            $cols = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'status'");
            if (!empty($cols)) {
                $type = strtolower((string) $cols[0]['Type']);
                $perluWiden = strpos($type, 'enum') !== false && strpos($type, 'disetujui_mitra') === false;
                if ($perluWiden) {
                    $this->db->exec("ALTER TABLE po_kegiatan MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'draft'");
                }
            }
        } catch (\Exception $e) {
            // biarin -- kalau gagal alter (misal gak ada izin DDL), query tetap
            // dicoba jalan apa adanya, cuma gak self-healing.
        }
        $done = true;
    }

    protected function ambilPo($poId) {
        if ($poId <= 0) { return null; }
        $rows = $this->safeExec(
            "SELECT p.id, p.nomor_po, p.status, p.status_review, p.catatan_tim_mitra, p.order_id
             FROM po_kegiatan p WHERE p.id = ?" . \PoSchema::bukanSertifikasi('p') . " LIMIT 1",
            [1 => $poId]
        );
        return !empty($rows) ? $rows[0] : null;
    }

    protected function ambilOrder($orderId) {
        $rows = $this->safeExec(
            "SELECT id, nomor_order, judul_kegiatan, estimasi_biaya, jenis_layanan_opti, status, status_keuangan FROM order_layanan WHERE id = ? LIMIT 1",
            [1 => (int) $orderId]
        );
        return !empty($rows) ? $rows[0] : null;
    }

    /** Wajib login + role Tim Mitra/Superadmin + PO & order valid. Return [$po, $order] atau langsung jawab JSON error. */
    protected function akses($poId) {
        $this->izinkan(true);
        $this->ensureSchemaStatusMitra();
        $po = $this->ambilPo($poId);
        if (!$po) { $this->keluarkanJson(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); }
        $order = $this->ambilOrder($po['order_id']);
        if (!$order) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Order terkait tidak ditemukan.'], 404); }
        return [$po, $order];
    }

    /** GET /po-kegiatan/@id/po-ttd-mitra[?unduh=1] -- PO bertanda tangan untuk tab PO TTD di slide Tim Mitra */
    public function lihatPoTtd($f3, $params) {
        $this->izinkan();
        \PoSchema::kirimPoTtd($f3, $this->db, (int) $params['id']);
    }

    protected function izinkan($json = false) {
        $this->requireAuth();
        if ($this->isSuperadmin() || $this->isTimMitra()) { return; }
        if ($json) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Anda tidak punya akses ke halaman ini.'], 403); }
        $this->f3->error(403, 'Halaman ini hanya untuk Tim Mitra dan Superadmin.');
        exit;
    }

    /** true bila kolom po_kegiatan.verifikasi_humas_at ada (dibuat PoHumasController). */
    protected function kolomHumasAda() {
        static $ada = null;
        if ($ada === null) {
            try {
                $r = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'verifikasi_humas_at'");
                $ada = !empty($r);
            } catch (\Exception $e) {
                $ada = false;
            }
        }
        return $ada;
    }

    /** Ekspresi SELECT waktu verifikasi Humas, atau NULL bila kolomnya belum ada. */
    protected function kolomHumas($alias = 'p') {
        return $this->kolomHumasAda() ? $alias . '.verifikasi_humas_at' : 'NULL';
    }

    /** Syarat SQL: hanya PO yang sudah diverifikasi Humas. Kolom belum ada = belum ada PO yang diverifikasi. */
    protected function syaratHumas($alias = 'p') {
        return $this->kolomHumasAda() ? ' AND ' . $alias . '.verifikasi_humas_at IS NOT NULL' : ' AND 1 = 0';
    }

    /** Ekspresi SQL "sudah lewat tahap Humas": verifikasi Humas terisi, atau PO Pengujian (alur Pengujian tidak lewat Humas). */
    protected function ekspresiLewatHumas($alias = 'p') {
        $bagian = [];
        if ($this->kolomHumasAda()) { $bagian[] = $alias . '.verifikasi_humas_at IS NOT NULL'; }
        if ($this->kolomTersedia('layanan')) { $bagian[] = $alias . ".layanan = 'pengujian'"; }
        return $bagian ? '(' . implode(' OR ', $bagian) . ')' : '1 = 0';
    }

    /** Seperti syaratHumas(), tetapi PO Pengujian ikut (tidak ada tahap Humas di alurnya). */
    protected function syaratLewatHumas($alias = 'p') {
        return ' AND ' . $this->ekspresiLewatHumas($alias);
    }

    /**
     * PO yang masih menunggu Tim Mitra (status 'terkirim') wajib sudah diverifikasi Humas.
     * PO yang sudah divalidasi (disetujui_mitra) tetap boleh dibuka dari tab "Sudah Disetujui".
     */
    protected function wajibVerifikasiHumas(array $po) {
        if ((string) $po['status'] !== 'terkirim') { return; }
        if (!$this->sudahVerifikasiHumas($po)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'PO ini belum diverifikasi Humas, jadi belum bisa diproses Tim Mitra.'], 422);
        }
    }

    /** true bila PO sudah diverifikasi Humas (verifikasi_humas_at terisi). */
    protected function sudahVerifikasiHumas(array $po) {
        $r = $this->safeExec("SELECT verifikasi_humas_at FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => (int) $po['id']]);
        return !empty($r) && !empty($r[0]['verifikasi_humas_at']);
    }

    /** Daftar kolom po_kegiatan (satu kali SHOW COLUMNS per request). */
    protected function kolomTersedia($nama) {
        static $ada = null;
        if ($ada === null) {
            $ada = [];
            try {
                foreach ($this->db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) { $ada[strtolower($c['Field'])] = true; }
            } catch (\Exception $e) {}
        }
        return isset($ada[strtolower($nama)]);
    }

    /** Seperti kolomTersedia(), tetapi untuk tabel order_layanan (kolom Laporan Akhir dibuat belakangan; NULL kalau belum ada). */
    protected function kolomOrder($alias, $nama) {
        static $ada = null;
        if ($ada === null) {
            $ada = [];
            try {
                foreach ($this->db->exec('SHOW COLUMNS FROM order_layanan') as $c) { $ada[strtolower($c['Field'])] = true; }
            } catch (\Exception $e) {}
        }
        return isset($ada[strtolower($nama)]) ? $alias . '.' . $nama : 'NULL';
    }

    /** Ekspresi SELECT untuk kolom po_kegiatan yang mungkin belum ada di database lama (NULL kalau belum ada). */
    protected function kolom($alias, $nama) {
        return $this->kolomTersedia($nama) ? $alias . '.' . $nama : 'NULL';
    }

    /**
     * Pastikan kolom penanda baca ada (self-healing, pola sama dengan PoHumasController::pastikanKolom()).
     * Return false bila gagal dibuat (mis. izin ALTER kurang) -- halaman tetap jalan, hanya penanda baca yang mati.
     */
    protected function pastikanKolomBaca() {
        static $hasil = null;
        if ($hasil !== null) { return $hasil; }
        try {
            $ada = false;
            foreach ($this->db->exec('SHOW COLUMNS FROM po_kegiatan') as $c) {
                if (strtolower($c['Field']) === 'mitra_dibaca_at') { $ada = true; }
            }
            if (!$ada) { $this->db->exec('ALTER TABLE po_kegiatan ADD COLUMN `mitra_dibaca_at` DATETIME NULL'); }
            $hasil = true;
        } catch (\Exception $e) {
            error_log('[PO Mitra] gagal menyiapkan kolom mitra_dibaca_at: ' . $e->getMessage());
            $hasil = false;
        }
        return $hasil;
    }

    /** Waktu baca Tim Mitra, atau null kalau belum dibaca / bacanya terjadi sebelum PO diverifikasi (masuk) ulang. */
    protected function bacaSetelahMasuk(array $r) {
        $baca = self::tanggalJam((string) ($r['mitra_dibaca_at'] ?? ''));
        if ($baca === '') { return null; }
        $masuk = self::tanggalJam((string) ($r['verifikasi_humas_at'] ?? ''));
        if ($masuk !== '' && strtotime($baca) < strtotime($masuk)) { return null; }
        return $baca;
    }

    /** Nilai DATETIME -> 'Y-m-d H:i:s', atau '' bila kosong/tidak valid. */
    protected static function tanggal($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d', strtotime($v)) : '';
    }

    /** Subquery tanggal proposal disetujui Ketua (proposal terbaru per order); NULL bila kolomnya belum ada. */
    protected function kolomProposal() {
        try {
            $r = $this->db->exec("SHOW COLUMNS FROM opti_proposal_riset LIKE 'disetujui_ketua_at'");
            if (!empty($r)) {
                return "(SELECT pr.disetujui_ketua_at FROM opti_proposal_riset pr WHERE pr.order_id = o.id ORDER BY pr.id DESC LIMIT 1)";
            }
        } catch (\Exception $e) {}
        return 'NULL';
    }

    protected static function tanggalJam($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d H:i:s', strtotime($v)) : '';
    }

    /** Nama pegawai dari tb_arsipuser (database Sekretariat). Peta: id_user => nama_user. */
    protected function petaNamaUser(array $ids) {
        $bersih = [];
        foreach ($ids as $id) {
            $n = (int) $id;
            if ($n > 0) { $bersih[$n] = true; }
        }
        if (empty($bersih)) { return []; }
        $ids = array_keys($bersih);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = array_combine(range(1, count($ids)), $ids);
        $peta = [];
        try {
            $rows = $this->dbSekretariat->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user IN ({$ph})", $params);
            foreach ($rows as $r) { $peta[(int) $r['id_user']] = $r['nama_user']; }
        } catch (\Throwable $e) {
            // nama dikosongkan kalau database Sekretariat tidak terjangkau
        }
        return $peta;
    }

    /** Ketua Tim aktif per divisi (opti_user_map). */
    protected function katimPerDivisi() {
        try {
            return \ArsipUser::getKatimMap($this->db, ['selulosa', 'lingkungan']);
        } catch (\Throwable $e) {
            return ['selulosa' => 0, 'lingkungan' => 0];
        }
    }

    protected function safeExec($sql, $params = []) {
        try { return $this->db->exec($sql, $params); } catch (\Exception $e) { return []; }
    }

    protected function safeExecScalar($sql, $params = []) {
        $r = $this->safeExec($sql, $params);
        if (empty($r)) { return 0; }
        $row = $r[0];
        return reset($row);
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

    protected function formatMitra($nama, $ptCv) {
        $bersih = trim((string) preg_replace('/^((PT|CV|UD)\.?\s+)+/i', '', (string) $nama));
        $badan  = trim((string) $ptCv);
        return ($badan !== '') ? $badan . ' ' . $bersih : $bersih;
    }

    protected function keluarkanJson($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
}