<?php
/**
 * PoKepalaBalaiController
 *
 * Tahap Kepala Balai pada alur PO: PO yang sudah diverifikasi PPK BLU menunggu verifikasi Kepala Balai sebelum menjadi PO Aktif.
 * Tahap ini HANYA berlaku kalau PenggunaController::verifikasiKabalaiBerlaku() = true (ada akun Kepala Balai aktif dan saklar "Verifikasi PO"
 * di Data Pengguna menyala). Kalau tidak berlaku, PPK BLU langsung mengaktifkan PO seperti semula (lihat PoRevisiPpkController::validasi()).
 *
 * Urutan: ... Tim Mitra -> PPK BLU -> Kepala Balai (controller ini) -> PO Aktif.
 * Kepala Balai memilih:
 *   - Verifikasi          -> PO Aktif (validasi_keuangan_at diisi; validasi_keuangan_by tetap PPK BLU yang memverifikasi supaya TTD PPK pada dokumen benar)
 *   - Kembalikan ke PPK   -> PO kembali ke meja PPK BLU (alasan wajib; tampil sebagai banner di halaman PPK BLU)
 *   - Minta revisi        -> catatan per bagian ke Ketua Tim (sama seperti PPK BLU, minta_dari = 'kabalai'); hasil revisi kembali ke PPK BLU lebih dulu
 *
 * Controller ini mewarisi PoRevisiPpkController supaya daftar, rincian, catatan, balasan, berkas, dan PO TTD memakai kode yang sama dengan halaman PPK BLU.
 * Halaman: GET /po-kabalai (view validasi_kabalai.html). Ajuan perbaikan PO tidak melewati tahap ini.
 *
 * Kompatibel PHP 7.2.
 */
class PoKepalaBalaiController extends PoRevisiPpkController {

    /** Kepala Balai (dan Superadmin). Dipakai juga oleh aksesPpk() / aksesPpkLihat() milik kelas induk. */
    protected function izinPpk() {
        return $this->isSuperadmin() || $this->getUserRole() === 'kepala_balai';
    }

    /** Di halaman ini meja yang bertindak adalah Kepala Balai: 'ppk_cek' milik kelas induk dibaca sebagai 'kabalai_cek'. */
    protected function wajibState(array $po, array $boleh, $pesan) {
        $boleh = array_map(function ($s) { return $s === 'ppk_cek' ? 'kabalai_cek' : $s; }, $boleh);
        parent::wajibState($po, $boleh, str_replace('PPK BLU', 'Kepala Balai', $pesan));
    }

    /* ============================================================
     * HALAMAN
     * ============================================================ */

    /** GET /po-kabalai */
    public function indexKabalai($f3) {
        $this->requireAuth();
        if (!$this->izinPpk()) {
            $f3->error(403, 'Halaman ini hanya untuk Kepala Balai.');
            return;
        }
        $errorMessage = null;
        $daftar = [];
        $buka = (int) $f3->get('GET.buka');
        $langsung = ($buka > 0 && (string) $f3->get('GET.lihat') === '1');   // slide baca-saja dari detail order: rincian + dokumen + berkas ditanam supaya langsung tampil
        try {
            $daftar = $this->daftarItems('ppk', (int) $this->getUserId(), $langsung ? $buka : 0);
        } catch (\Exception $e) {
            $errorMessage = 'Gagal memuat daftar PO: ' . $e->getMessage() . ' (sudah menjalankan migration_po_revisi_ppk.sql?)';
        }
        $boot = null;
        if ($langsung && $errorMessage === null && !empty($daftar)) { $boot = $this->bahanBukaPpk($buka); }
        $f3->set('boot_json', json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null');
        $f3->set('daftar_po_json', json_encode($daftar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP));
        $f3->set('mode', 'kabalai');
        $f3->set('prefix_api', '/po-kabalai');
        $f3->set('error_message', $errorMessage);
        // Saklar "Verifikasi PO" mati / tidak ada akun aktif: PO yang menunggu tampil abu-abu dan tidak bisa ditindaklanjuti (superadmin tetap bisa)
        $f3->set('kabalai_berlaku', self::kabalaiBerlaku($this->db) ? 1 : 0);
        $f3->set('kabalai_aksi', (self::kabalaiBerlaku($this->db) || $this->isSuperadmin()) ? 1 : 0);
        $this->render('katim_kerja/po-kegiatan/validasi_kabalai.html', 'Daftar PO', 'po_kabalai');
    }

    /** GET /po-kabalai/data */
    public function dataKabalai($f3) {
        $this->requireAuth();
        if (!$this->izinPpk()) { $this->keluarkanJson(['ok' => false, 'pesan' => 'Tidak ada akses.'], 403); }
        $this->keluarkanDaftar('ppk');
    }

    /** GET /po-kabalai/@id/detail */
    public function detailKabalai($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        if (!$this->isSuperadmin() && !self::poAwal($po)) { $this->tandaiDibaca($po, 'kabalai'); }
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** GET /po-kabalai/@id/berkas */
    public function berkasKabalai($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        $this->keluarkanJson($this->bangunBerkasPpk($po, '/po-kabalai'));
    }

    /** GET /po-kabalai/@id/po-ttd[?unduh=1] */
    public function lihatPoTtdKabalai($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        \PoSchema::kirimPoTtd($f3, $this->db, (int) $po['id']);
    }

    /** GET /po-kabalai/@id/berkas-bukti/@pid[?unduh=1] */
    public function berkasBuktiKabalai($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        $r = $this->safeExec(
            "SELECT bukti_bayar, termin_ke FROM opti_pembayaran
             WHERE id = ? AND order_id = ? AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL) LIMIT 1",
            [1 => (int) $params['pid'], 2 => (int) $po['order_id']]
        );
        $this->kirimBerkas(!empty($r) ? $r[0]['bukti_bayar'] : null, 'Bukti-Pembayaran-Termin-' . (!empty($r) ? (int) $r[0]['termin_ke'] : 0) . '-' . $po['nomor_po']);
    }

    /** GET /po-kabalai/@id/baseline -- isi PO saat Kepala Balai terakhir bertindak (dasar sorotan "yang berubah"); kalau belum ada, memakai pembanding PPK BLU */
    public function baselineKabalai($f3, $params) {
        $po = $this->aksesPpkLihat((int) $params['id']);
        $html = '';
        try {
            foreach (['kabalai', 'ppk'] as $sisiB) {
                $r = $this->db->exec("SELECT isi FROM po_baseline WHERE po_id = ? AND sisi = ? LIMIT 1", [1 => (int) $po['id'], 2 => $sisiB]);
                if (!empty($r) && (string) $r[0]['isi'] !== '') { $html = (string) $r[0]['isi']; break; }
            }
        } catch (\Throwable $e) { $html = ''; }
        $this->keluarkanJson(['ok' => true, 'html' => $html]);
    }

    /** Seperti kelas induk, tetapi berkas memakai alamat bukti pembayaran /po-kabalai. */
    protected function bahanBukaPpk($id) {
        $po = $this->aksesPpkLihat($id);
        $detail = $this->paketDetail((int) $po['id'], 'ppk');
        $html = $this->htmlPratinjau((int) $po['id']);
        if ($html === null) { return null; }
        return ['id' => (int) $po['id'], 'detail' => $detail, 'preview' => $html, 'berkas' => $this->bangunBerkasPpk($po, '/po-kabalai')];
    }

    /** Pembanding Kepala Balai: isi dokumen PO saat Kepala Balai bertindak. */
    protected function simpanBaselineKabalai($poId) {
        try {
            $k = new \PoKegiatanController();
            \PoReviewController::simpanBaseline($this->db, (int) $poId, 'kabalai', $k->htmlDokumenPo((int) $poId), true);
        } catch (\Throwable $e) { error_log('[po_baseline] pembanding Kepala Balai gagal disimpan: ' . $e->getMessage()); }
    }

    /* ============================================================
     * AKSI KEPALA BALAI
     * ============================================================ */

    /** Verifikasi PO sedang dinonaktifkan (saklar mati / tidak ada akun Kepala Balai aktif): aksi ditolak, kecuali superadmin. */
    protected function wajibBerlaku() {
        if ($this->isSuperadmin() || self::kabalaiBerlaku($this->db)) { return; }
        $this->keluarkanJson(['ok' => false, 'pesan' => 'Verifikasi PO sedang dinonaktifkan. Aktifkan dulu saklar Verifikasi PO di Data Pengguna.'], 423);
    }

    /** POST /po-kabalai/@id/verifikasi -- Kepala Balai memverifikasi: PO Aktif. Field opsional: catatan. */
    public function verifikasi($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        $this->wajibBerlaku();
        $this->tolakBilaOrderSelesai($po);
        $uid = (int) $this->getUserId();
        $this->wajibState($po, ['ppk_cek'], 'PO hanya bisa diverifikasi saat berada di Kepala Balai.');
        $n = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'ppk');
        if ($n['draf'] > 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada ' . $n['draf'] . ' catatan draf yang belum dikirim. Kirim lewat Minta revisi atau hapus dulu.'], 422);
        }
        if (!self::siapkanKolomKabalai($this->db)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom tahap Kepala Balai belum bisa dibuat di database. Hubungi admin.'], 500);
        }
        $catatan = mb_substr(trim((string) $f3->get('POST.catatan')), 0, 500);

        // validasi_keuangan_by = PPK BLU yang memverifikasi (TTD PPK pada dokumen PO tetap milik PPK BLU, bukan Kepala Balai)
        $ppkBy = 0;
        try {
            $r = $this->db->exec("SELECT ppk_validasi_by FROM po_kegiatan WHERE id = ? LIMIT 1", [1 => (int) $po['id']]);
            $ppkBy = !empty($r) ? (int) $r[0]['ppk_validasi_by'] : 0;
        } catch (\Exception $e) { $ppkBy = 0; }
        if ($ppkBy <= 0) { $daftarPpk = self::idPpk($this->db); $ppkBy = !empty($daftarPpk) ? (int) $daftarPpk[0] : $uid; }

        $set = "validasi_keuangan_at = NOW(), ppk_status = NULL, ppk_status_at = NOW(), ppk_dibaca_at = NULL, kabalai_validasi_at = NOW(), kabalai_validasi_by = ?, kabalai_alasan = NULL, kabalai_alasan_at = NULL, minta_dari = NULL";
        $prm = [1 => $uid];
        $i = 2;
        if ($this->kolomAda('validasi_keuangan_by')) { $set .= ', validasi_keuangan_by = ?'; $prm[$i++] = $ppkBy; }
        $prm[$i++] = (int) $po['id'];
        try {
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan SET " . $set . "
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status = 'kabalai' AND validasi_keuangan_at IS NULL",
                $prm
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal menyimpan verifikasi.'], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
        }
        // Bekukan gambar TTD PPK BLU untuk PO ini (dulu dibekukan saat PPK BLU memverifikasi; sekarang saat PO resmi Aktif)
        try { if (class_exists('PoTtdSnapshot')) { \PoTtdSnapshot::bekukan($this->db, (int) $po['id'], 'ppk'); } } catch (\Throwable $eSnap) { error_log('[PoTtdSnapshot] ' . $eSnap->getMessage()); }

        $this->pesan($po, $uid, 'katim', 'Kepala Balai', 'memverifikasi PO.' . ($catatan !== '' ? ' Catatan: ' . $catatan : ''));
        $tujuan = self::idKatim($this->db, $po['jenis_layanan_opti']);
        $tujuan[] = (int) $po['ketua_pelaksana_id'];
        $tujuan = array_merge($tujuan, self::idPpk($this->db));
        $this->kabariKe($tujuan, 'PO diverifikasi Kepala Balai', 'PO ' . $po['nomor_po'] . ' sudah diverifikasi Kepala Balai dan kini Aktif.', !empty($po['order_id']) ? '/order/' . (int) $po['order_id'] : '/po-kegiatan');
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** POST /po-kabalai/@id/kembalikan -- Kepala Balai mengembalikan PO ke PPK BLU. Field: alasan (wajib). */
    public function kembalikan($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        $this->wajibBerlaku();
        $this->tolakBilaOrderSelesai($po);
        $uid = (int) $this->getUserId();
        $this->wajibState($po, ['ppk_cek'], 'PO hanya bisa dikembalikan saat berada di Kepala Balai.');
        $alasan = trim((string) $f3->get('POST.alasan'));
        if ($alasan === '') { $this->keluarkanJson(['ok' => false, 'pesan' => 'Alasan pengembalian wajib diisi.'], 422); }
        if (mb_strlen($alasan, 'UTF-8') > self::ALASAN_MAKS) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Alasan terlalu panjang (maksimal ' . self::ALASAN_MAKS . ' karakter).'], 422);
        }
        $n = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'ppk');
        if ($n['draf'] > 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Ada ' . $n['draf'] . ' catatan draf yang belum dikirim. Kirim lewat Minta revisi atau hapus dulu.'], 422);
        }
        if (!self::siapkanKolomKabalai($this->db)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom tahap Kepala Balai belum bisa dibuat di database. Hubungi admin.'], 500);
        }
        try {
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan SET ppk_status = NULL, ppk_status_at = NOW(), ppk_dibaca_at = NULL, kabalai_alasan = ?, kabalai_alasan_at = NOW()
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status = 'kabalai' AND validasi_keuangan_at IS NULL",
                [1 => $alasan, 2 => (int) $po['id']]
            );
        } catch (\Exception $e) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengembalikan PO ke PPK BLU.'], 500);
        }
        if ((int) $diubah === 0) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
        }
        $this->pesan($po, $uid, 'katim', 'Kepala Balai', 'mengembalikan PO ke PPK BLU. Alasan: ' . $alasan);
        $this->kabariKe(self::idPpk($this->db), 'PO dikembalikan Kepala Balai', 'PO ' . $po['nomor_po'] . ' dikembalikan Kepala Balai ke PPK BLU. Alasan: ' . $alasan, '/po-ppk?buka=' . (int) $po['id']);
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** POST /po-kabalai/@id/minta-revisi -- kirim semua draf catatan ke Ketua Tim (PO berpindah ke Ketua Tim, ditandai minta_dari = 'kabalai'). */
    public function mintaRevisi($f3, $params) {
        $po = $this->aksesPpk((int) $params['id']);
        $this->wajibBerlaku();
        $this->tolakBilaOrderSelesai($po);
        $uid = (int) $this->getUserId();
        $this->wajibState($po, ['ppk_cek'], 'Revisi hanya bisa diminta saat PO berada di Kepala Balai.');
        $n = $this->hitungCatatan((int) $po['id'], 'ppk', null, 'ppk');
        if ($n['draf'] < 1) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Belum ada catatan untuk dikirim. Tambahkan catatan dulu.'], 422);
        }
        if (!self::siapkanKolomKabalai($this->db)) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Kolom tahap Kepala Balai belum bisa dibuat di database. Hubungi admin.'], 500);
        }
        $ronde = (int) $po['ronde_ppk'] + 1;
        try {
            $this->db->begin();
            $this->db->exec(
                "UPDATE po_revisi_catatan SET state = 'terbuka', ronde = ? WHERE po_id = ? AND tahap = 'ppk' AND state = 'draf'" . $this->sqlAsalPpk(),
                [1 => $ronde, 2 => (int) $po['id']]
            );
            $diubah = $this->db->exec(
                "UPDATE po_kegiatan
                    SET ppk_status = 'minta', ronde_ppk = ?, ppk_minta_at = NOW(), ppk_status_at = NOW(), ppk_alasan = NULL, ppk_dibaca_at = NULL, minta_dari = 'kabalai'
                  WHERE id = ? AND status_review = 'disetujui' AND ppk_status = 'kabalai' AND validasi_keuangan_at IS NULL",
                [1 => $ronde, 2 => (int) $po['id']]
            );
            if ((int) $diubah === 0) {
                $this->db->rollback();
                $this->keluarkanJson(['ok' => false, 'pesan' => 'Status PO sudah berubah. Muat ulang halaman.'], 409);
            }
            $this->db->commit();
        } catch (\Exception $e) {
            try { $this->db->rollback(); } catch (\Exception $e2) {}
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Gagal mengirim permintaan revisi.'], 500);
        }
        $this->simpanBaselineKabalai((int) $po['id']);   // isi PO saat Kepala Balai meminta revisi = pembanding sorotan perubahan saat PO kembali
        $this->pesan($po, $uid, 'katim', 'Kepala Balai', 'meminta revisi (' . $n['draf'] . ' catatan). Menunggu keputusan Ketua Tim.');
        $this->kabariKe(self::idKatim($this->db, $po['jenis_layanan_opti']), 'Kepala Balai meminta revisi', 'PO ' . $po['nomor_po'] . ': ' . $n['draf'] . ' catatan dari Kepala Balai. Tentukan siapa yang mengerjakan.', '/po-revisi-ppk?buka=' . (int) $po['id']);
        $this->kabariKe(self::idPpk($this->db), 'Kepala Balai meminta revisi PO', 'PO ' . $po['nomor_po'] . ': Kepala Balai memberi ' . $n['draf'] . ' catatan dan meneruskannya ke Ketua Tim. PPK BLU hanya mengetahui, tidak perlu tindakan.', '/po-ppk?buka=' . (int) $po['id']);
        $this->keluarkanJson($this->paketDetail((int) $po['id'], 'ppk'));
    }

    /** Order yang sudah selesai terkunci (kecuali pengguna yang berhak mengubah data terkirim). */
    protected function tolakBilaOrderSelesai(array $po) {
        if (strtolower(trim((string) ($po['order_status'] ?? ''))) === 'selesai' && !$this->canEditSubmittedData(true, (int) ($po['order_id'] ?? 0))) {
            $this->keluarkanJson(['ok' => false, 'pesan' => 'Order sudah selesai dan dikunci.'], 422);
        }
    }
}
