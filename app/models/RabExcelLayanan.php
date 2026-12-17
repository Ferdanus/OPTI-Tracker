<?php
/**
 * RabExcelLayanan -- pelengkap RabExcel untuk halaman PO per layanan (Sertifikasi, Pengujian, Kalibrasi, dst.).
 *
 * Cara baca file Excel, hitung, dan susun dokumennya SAMA dengan PO OPTI (semuanya lewat RabExcel).
 * Kelas ini hanya menyediakan dua hal yang di PO OPTI ada di PoKegiatanController:
 *   - bersihkan() : membersihkan data "sumber Excel" yang dikirim browser sebelum disimpan (token wajib ada berkasnya)
 *   - html()      : isi sheet Excel apa adanya untuk dokumen PO (layar dan PDF)
 *   - dariPost()  : bentuk sumber dari field form biasa (halaman Pengujian)
 * Kompatibel PHP 7.2.
 */
class RabExcelLayanan {

    /** Lokasi berkas Excel RAB di server; string kosong bila token tidak valid. Sama dengan PoKegiatanController::rabExcelJalur. */
    public static function jalur($token) {
        $token = (string) $token;
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) { return ''; }
        return dirname(__DIR__, 2) . '/storage/rab_excel/' . $token . '.xlsx';
    }

    /**
     * Bersihkan data sumber Excel dari browser (rab.sumber). Mengembalikan null bila tidak valid / berkas tidak ada.
     * Aturan potong dan batas jumlah sama dengan PoKegiatanController::rabExcelSumberDariPost.
     */
    public static function bersihkan($in) {
        if (!is_array($in) || ($in['tipe'] ?? '') !== 'excel') { return null; }
        $tok = (string) ($in['token'] ?? '');
        $path = self::jalur($tok);
        if ($path === '' || !is_file($path)) { return null; }
        $potong = function ($v, $n) { return mb_substr(trim((string) $v), 0, $n); };
        $hasil = [
            'tipe'  => 'excel',
            'token' => $tok,
            'nama'  => $potong(isset($in['nama']) ? $in['nama'] : 'RAB.xlsx', 200),
            'waktu' => (isset($in['waktu']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $in['waktu'])) ? (string) $in['waktu'] : date('Y-m-d H:i:s'),
            'total_pengeluaran' => (float) ($in['total_pengeluaran'] ?? 0),
            'total_penerimaan'  => (float) ($in['total_penerimaan'] ?? 0),
            'kategori' => [],
            'koreksi'  => [],
            'masalah'  => [],
            'sheets'   => [],
            'tampilan' => in_array(($in['tampilan'] ?? ''), ['kolom', 'kalimat', 'ringkas'], true) ? $in['tampilan'] : 'kolom',   // cara rincian tampil di dokumen
            'rp'       => !isset($in['rp']) || !empty($in['rp']),                                                                      // tulis "Rp" di kolom jumlah
        ];
        foreach (array_slice(is_array($in['sheets'] ?? null) ? $in['sheets'] : [], 0, 20) as $sn) {
            if (is_string($sn) && trim($sn) !== '') { $hasil['sheets'][] = $potong($sn, 80); }
        }
        foreach (array_slice(is_array($in['kategori'] ?? null) ? $in['kategori'] : [], 0, 40) as $k) {
            if (!is_array($k)) { continue; }
            $hasil['kategori'][] = [
                'nama'  => $potong($k['nama'] ?? '', 150),
                'form'  => (float) ($k['form'] ?? 0),
                'rekap' => (isset($k['rekap']) && $k['rekap'] !== null && $k['rekap'] !== '') ? (float) $k['rekap'] : null,
            ];
        }
        foreach (array_slice(is_array($in['koreksi'] ?? null) ? $in['koreksi'] : [], 0, 60) as $k) {
            if (!is_array($k)) { continue; }
            $hasil['koreksi'][] = ['sheet' => $potong($k['sheet'] ?? '', 80), 'baris' => (int) ($k['baris'] ?? 0), 'catatan' => $potong($k['catatan'] ?? '', 250)];
        }
        foreach (array_slice(is_array($in['masalah'] ?? null) ? $in['masalah'] : [], 0, 60) as $k) {
            if (!is_array($k)) { continue; }
            $hasil['masalah'][] = ['sheet' => $potong($k['sheet'] ?? '', 80), 'baris' => (int) ($k['baris'] ?? 0), 'pesan' => $potong($k['pesan'] ?? '', 250)];
        }
        return $hasil;
    }

    /**
     * Sumber Excel dari field form biasa (halaman Pengujian memakai field bernama, bukan JSON):
     * rab_excel_token, rab_excel_nama, rab_excel_info (JSON isian kategori / sheet / catatan). Null bila tidak dipakai atau tidak valid.
     */
    public static function dariPost(array $p) {
        $tok = (isset($p['rab_excel_token']) && !is_array($p['rab_excel_token'])) ? trim((string) $p['rab_excel_token']) : '';
        if ($tok === '') { return null; }
        $in = ['tipe' => 'excel', 'token' => $tok, 'nama' => (isset($p['rab_excel_nama']) && !is_array($p['rab_excel_nama'])) ? (string) $p['rab_excel_nama'] : 'RAB.xlsx'];
        $in['tampilan'] = (isset($p['rab_excel_tampilan']) && !is_array($p['rab_excel_tampilan'])) ? (string) $p['rab_excel_tampilan'] : 'kolom';
        $in['rp'] = !isset($p['rab_excel_rp']) || (string) $p['rab_excel_rp'] !== '0';
        $info = (isset($p['rab_excel_info']) && !is_array($p['rab_excel_info'])) ? json_decode((string) $p['rab_excel_info'], true) : null;
        if (is_array($info)) {
            foreach (['waktu', 'sheets', 'total_pengeluaran', 'total_penerimaan', 'kategori', 'koreksi', 'masalah'] as $k) {
                if (array_key_exists($k, $info)) { $in[$k] = $info[$k]; }
            }
        }
        return self::bersihkan($in);
    }

    /** Isi sheet Excel untuk dokumen PO ('' bila berkas tidak ada / gagal dibaca; dokumen lalu memakai tabel RAB biasa). */
    public static function html($sumber) {
        if (!is_array($sumber) || ($sumber['tipe'] ?? '') !== 'excel') { return ''; }
        $path = self::jalur($sumber['token'] ?? '');
        if ($path === '' || !is_file($path)) { return ''; }
        return (string) \RabExcel::htmlDokumen($path, is_array($sumber['sheets'] ?? null) ? $sumber['sheets'] : [], (string) ($sumber['nama'] ?? ''),
            ['tampilan' => (string) ($sumber['tampilan'] ?? 'kolom'), 'rp' => !isset($sumber['rp']) || !empty($sumber['rp'])]);
    }
}
