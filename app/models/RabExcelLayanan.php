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

    /** Lokasi berkas pengaturan tampilan dokumen (lebar kolom, letak tabel, dst.) milik token ini; '' bila token tidak valid. */
    public static function jalurTampilan($token) {
        $p = self::jalur($token);
        return $p === '' ? '' : substr($p, 0, -5) . '.tampilan.json';
    }

    /**
     * Bersihkan pengaturan tampilan dokumen dari browser: {"NamaSheet": {cw:[persen...], tbl:{w, pos}, cell:{"E4":{i, fs}}}}.
     * Mengembalikan array siap simpan / pakai (kunci 'sheet'), batas ukuran dan nilai dijaga ketat karena datang dari klien.
     */
    public static function bersihTampilan($in) {
        $hasil = [];
        if (!is_array($in)) { return $hasil; }
        foreach (array_slice($in, 0, 20, true) as $nama => $dk) {
            if (!is_string($nama) || trim($nama) === '' || !is_array($dk)) { continue; }
            $o = [];
            if (isset($dk['cw']) && is_array($dk['cw']) && count($dk['cw']) >= 1 && count($dk['cw']) <= 40) {
                $cw = [];
                foreach ($dk['cw'] as $v) { if (!is_numeric($v) || $v < 1 || $v > 100) { $cw = []; break; } $cw[] = round((float) $v, 2); }
                if ($cw) { $o['cw'] = $cw; }
            }
            if (isset($dk['tbl']) && is_array($dk['tbl'])) {
                $w = (isset($dk['tbl']['w']) && is_numeric($dk['tbl']['w'])) ? (int) max(50, min(100, round((float) $dk['tbl']['w']))) : 100;
                $pos = (isset($dk['tbl']['pos']) && in_array($dk['tbl']['pos'], ['l', 'c', 'r'], true)) ? $dk['tbl']['pos'] : 'c';
                if ($w < 100 || $pos !== 'c') { $o['tbl'] = ['w' => $w, 'pos' => $pos]; }
            }
            if (isset($dk['cell']) && is_array($dk['cell'])) {
                $cell = [];
                foreach (array_slice($dk['cell'], 0, 600, true) as $adr => $c) {
                    if (!is_string($adr) || !preg_match('/^[A-Z]{1,3}\d{1,5}$/', $adr) || !is_array($c)) { continue; }
                    $x = [];
                    if (!empty($c['i'])) { $x['i'] = 1; }
                    if (isset($c['fs']) && is_numeric($c['fs']) && $c['fs'] >= 6 && $c['fs'] <= 20) { $x['fs'] = round((float) $c['fs'], 1); }
                    if ($x) { $cell[$adr] = $x; }
                }
                if ($cell) { $o['cell'] = $cell; }
            }
            if ($o) { $hasil[mb_substr(trim($nama), 0, 80)] = $o; }
        }
        return $hasil;
    }

    /** Pengaturan tampilan dokumen yang tersimpan untuk token ini (array per sheet, bisa kosong); null bila belum pernah diatur. */
    public static function bacaTampilan($token) {
        $p = self::jalurTampilan($token);
        if ($p === '' || !is_file($p)) { return null; }
        $j = json_decode((string) @file_get_contents($p), true);
        return (is_array($j) && isset($j['sheet']) && is_array($j['sheet'])) ? self::bersihTampilan($j['sheet']) : null;
    }

    /** Simpan pengaturan tampilan dokumen (sudah lewat bersihTampilan). Daftar kosong tetap disimpan sebagai penanda "perataan ikut Excel". */
    public static function simpanTampilan($token, array $sheet) {
        $p = self::jalurTampilan($token);
        if ($p === '' || !is_file(self::jalur($token))) { return false; }
        $tmp = $p . '.tmp';
        if (@file_put_contents($tmp, json_encode(['ikut' => 1, 'sheet' => $sheet], JSON_UNESCAPED_UNICODE)) === false) { return false; }
        if (!@rename($tmp, $p)) { @unlink($tmp); return false; }
        return true;
    }

    /** Isi sheet Excel untuk dokumen PO ('' bila berkas tidak ada / gagal dibaca; dokumen lalu memakai tabel RAB biasa). */
    public static function html($sumber) {
        if (!is_array($sumber) || ($sumber['tipe'] ?? '') !== 'excel') { return ''; }
        $path = self::jalur($sumber['token'] ?? '');
        if ($path === '' || !is_file($path)) { return ''; }
        $opsi = ['tampilan' => (string) ($sumber['tampilan'] ?? 'kolom'), 'rp' => !isset($sumber['rp']) || !empty($sumber['rp'])];
        $tp = self::bacaTampilan($sumber['token'] ?? '');   // hanya ada bila diatur lewat langkah "Pratinjau dokumen" (PO Kalibrasi); layanan lain tidak berubah
        if ($tp !== null) { $opsi['ikutExcel'] = true; $opsi['doc'] = $tp; }
        if (isset($sumber['fs']) && is_numeric($sumber['fs']) && $sumber['fs'] >= 6 && $sumber['fs'] <= 20) { $opsi['fs'] = (float) $sumber['fs']; }   // ukuran huruf tabel (hanya bila diminta halaman)
        return (string) \RabExcel::htmlDokumen($path, is_array($sumber['sheets'] ?? null) ? $sumber['sheets'] : [], (string) ($sumber['nama'] ?? ''), $opsi);
    }
}
