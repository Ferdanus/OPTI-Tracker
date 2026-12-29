<?php
/**
 * PoRabExcelLayananController -- penyaji isi sheet Excel RAB untuk dokumen PO per layanan.
 *
 * Pembacaan file (/po-rab-excel/baca, /grid, /hitung, pratinjau, unduh) tetap dilayani PoKegiatanController,
 * jadi cara kerja Excel di semua layanan SAMA dengan PO OPTI. Controller ini hanya menambah:
 *   GET  /po-rab-excel/@token/dokumen?s=["Sheet1","Sheet2"]  -> {ok, html}
 *   POST /po-rab-excel/dokumen-grid                          -> {ok, html}   pratinjau dokumen dari isi tabel yang sedang diedit (belum disimpan)
 *   GET  /po-rab-excel/@token/tampilan                       -> {ok, tampilan}   pengaturan tampilan dokumen tersimpan
 *   POST /po-rab-excel/tampilan                              -> {ok}             simpan pengaturan tampilan dokumen
 * dipakai halaman layanan yang menyusun dokumennya di browser, supaya tabel RAB di dokumen = isi sheet Excel apa adanya.
 * Kompatibel PHP 7.2.
 */
class PoRabExcelLayananController extends Controller {

    protected function json($data, $status = 200) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }

    public function dokumen($f3, $params) {
        $this->requireAuth();
        $path = \RabExcelLayanan::jalur($params['token'] ?? '');
        if ($path === '' || !is_file($path)) { $this->json(['ok' => false, 'pesan' => 'Berkas Excel tidak ditemukan di server. Unggah ulang file-nya.'], 404); }
        $s = json_decode((string) ($f3->get('GET.s') ?? ''), true);
        if (!is_array($s)) { $s = []; }
        $sheets = [];
        foreach (array_slice($s, 0, 20) as $n) { if (is_string($n) && trim($n) !== '') { $sheets[] = mb_substr(trim($n), 0, 80); } }
        $fs = (float) ($f3->get('GET.fs') ?? 0);
        $sumberDok = ['tipe' => 'excel', 'token' => (string) $params['token'], 'sheets' => $sheets, 'nama' => ''];
        if ($fs >= 6 && $fs <= 20) { $sumberDok['fs'] = $fs; }
        $html = \RabExcelLayanan::html($sumberDok);
        $this->json(['ok' => true, 'html' => $html]);
    }

    /** POST /po-rab-excel/dokumen-grid: token, data (XL.toGrid), pakai (nama sheet), opsi (pengaturan tampilan per sheet). */
    public function dokumenGrid($f3) {
        $this->requireAuth();
        $token = (string) ($_POST['token'] ?? '');
        $path = \RabExcelLayanan::jalur($token);
        if ($path === '' || !is_file($path)) { $this->json(['ok' => false, 'pesan' => 'Berkas Excel tidak ditemukan di server. Unggah ulang file-nya.'], 404); }
        $data = json_decode((string) ($_POST['data'] ?? ''), true);
        $pakai = json_decode((string) ($_POST['pakai'] ?? ''), true);
        $sheets = [];
        foreach (array_slice(is_array($pakai) ? $pakai : [], 0, 20) as $n) { if (is_string($n) && trim($n) !== '') { $sheets[] = mb_substr(trim($n), 0, 80); } }
        $fsP = (float) ($_POST['fs'] ?? 0);
        $opsi = ['tampilan' => 'kolom', 'rp' => true, 'ikutExcel' => true, 'doc' => \RabExcelLayanan::bersihTampilan(json_decode((string) ($_POST['opsi'] ?? ''), true))];
        if ($fsP >= 6 && $fsP <= 20) { $opsi['fs'] = $fsP; }
        $html = \RabExcel::htmlDokumenData($data, $sheets, $opsi);
        if ($html === '') { $this->json(['ok' => false, 'pesan' => 'Pratinjau dokumen tidak bisa dibuat dari isi tabel ini.'], 422); }
        $this->json(['ok' => true, 'html' => $html]);
    }

    public function tampilan($f3, $params) {
        $this->requireAuth();
        $token = (string) ($params['token'] ?? '');
        if (\RabExcelLayanan::jalur($token) === '') { $this->json(['ok' => false, 'pesan' => 'Token tidak valid.'], 404); }
        $tp = \RabExcelLayanan::bacaTampilan($token);
        $this->json(['ok' => true, 'ada' => $tp !== null, 'tampilan' => (object) ($tp ?: [])]);
    }

    /** POST /po-rab-excel/tampilan: token, tampilan (JSON per sheet). Dipanggil saat "Terapkan ke RAB". */
    public function simpanTampilan($f3) {
        $this->requireAuth();
        $token = (string) ($_POST['token'] ?? '');
        $path = \RabExcelLayanan::jalur($token);
        if ($path === '' || !is_file($path)) { $this->json(['ok' => false, 'pesan' => 'Berkas Excel tidak ditemukan di server.'], 404); }
        $bersih = \RabExcelLayanan::bersihTampilan(json_decode((string) ($_POST['tampilan'] ?? ''), true));
        if (!\RabExcelLayanan::simpanTampilan($token, $bersih)) { $this->json(['ok' => false, 'pesan' => 'Pengaturan tampilan tidak bisa disimpan. Periksa izin folder storage.'], 500); }
        $this->json(['ok' => true]);
    }
}
