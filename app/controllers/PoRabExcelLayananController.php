<?php
/**
 * PoRabExcelLayananController -- penyaji isi sheet Excel RAB untuk dokumen PO per layanan.
 *
 * Pembacaan file (/po-rab-excel/baca, /grid, /hitung, pratinjau, unduh) tetap dilayani PoKegiatanController,
 * jadi cara kerja Excel di semua layanan SAMA dengan PO OPTI. Controller ini hanya menambah:
 *   GET /po-rab-excel/@token/dokumen?s=["Sheet1","Sheet2"]  -> {ok, html}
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
        $html = \RabExcelLayanan::html(['tipe' => 'excel', 'token' => (string) $params['token'], 'sheets' => $sheets, 'nama' => '']);
        $this->json(['ok' => true, 'html' => $html]);
    }
}
