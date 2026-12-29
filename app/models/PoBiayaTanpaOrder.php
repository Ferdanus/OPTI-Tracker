<?php
/**
 * Estimasi Biaya & pembayaran PO yang tidak punya baris di order_layanan (daftar Verifikasi Mitra / PPK BLU / Kepala Balai).
 * Angkanya sama dengan kolom Estimasi Biaya di Daftar PO:
 *  - Sertifikasi: nilai & pembayaran kontrak di tb_arsip_sertifikasi (database SISERTIFIKASI).
 *  - Pengujian  : Total Pengeluaran RAB (Excel / isi manual); bila belum ada, jumlah biaya struktural order (tb_arsipsurat).
 * Gagal membaca = 0 (daftar tetap tampil).
 */
class PoBiayaTanpaOrder {
    /** Angka dari isian RAB (bisa angka, atau teks berformat 1.234.567 / 1.234,50). */
    protected static function angka($v) {
        if ($v === null || $v === '') { return 0.0; }
        if (is_numeric($v)) { return (float) $v; }
        $s = preg_replace('/[^0-9,.\-]/', '', (string) $v);
        if ($s === '' || $s === '-') { return 0.0; }
        if (strpos($s, ',') !== false) { $s = str_replace('.', '', $s); $s = str_replace(',', '.', $s); }
        elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) { $s = str_replace('.', '', $s); }
        return (float) $s;
    }

    public static function hitung(\DB\SQL $db, $poId) {
        $out = ['biaya' => 0.0, 'bayar' => 0.0];
        try {
            $rows = $db->exec('SELECT * FROM po_kegiatan WHERE id = ? LIMIT 1', [1 => (int) $poId]);
            if (empty($rows)) { return $out; }
            $x = $rows[0];
            $lay = strtolower(trim((string) ($x['layanan'] ?? '')));
            if ($lay === 'sertifikasi') {
                $idO = (int) ($x['order_id'] ?? 0);
                if ($idO > 0) {
                    $nmDb = (string) \Base::instance()->get('db_sertifikasi_name');
                    if (!preg_match('/^[A-Za-z0-9_]+$/', $nmDb)) { $nmDb = 'sisertifikasi2026'; }
                    $a = $db->exec("SELECT total_nilai_kontrak, total_bayar_kontrak FROM `{$nmDb}`.`tb_arsip_sertifikasi` WHERE id_arsip_sertifikasi = ? LIMIT 1", [1 => $idO]);
                    if (!empty($a)) {
                        $out['biaya'] = (float) ($a[0]['total_nilai_kontrak'] ?? 0);
                        $out['bayar'] = (float) ($a[0]['total_bayar_kontrak'] ?? 0);
                    }
                }
            } elseif ($lay === 'pendampingan_teknis') {
                // Pendampingan Teknis: Estimasi Biaya = Total Penerimaan di RAB (po_kegiatan.rab -> masuk[]), hitungan sama dengan Daftar PO
                $rab = json_decode((string) ($x['rab'] ?? ''), true);
                $tot = 0.0;
                if (is_array($rab) && !empty($rab['masuk']) && is_array($rab['masuk'])) {
                    foreach ($rab['masuk'] as $m) {
                        if (!is_array($m)) { continue; }
                        $tarif = (float) ($m['tarif'] ?? 0);
                        if ($tarif > 0) { $tot += round(((float) ($m['qty'] ?? 0) ?: 1) * ((float) ($m['hari'] ?? 0) ?: 1) * $tarif); }
                        else { $tot += round((float) ($m['jumlah'] ?? 0)); }
                    }
                }
                // Estimasi Biaya = jumlah total_bayar semua order, Terbayar = jumlah total_bayar_terbayar (database); Total Penerimaan RAB hanya bila order belum punya biaya
                $sumT = 0.0; $sumB = 0.0; $jml = 0;
                if (class_exists('PoPendampingan')) {
                    $lst = \PoPendampingan::ordersPerPo($db, [(int) $poId]);
                    $l = isset($lst[(int) $poId]) ? $lst[(int) $poId] : [];
                    $jml = count($l);
                    foreach ($l as $it) { $sumT += (float) (isset($it['t']) ? $it['t'] : 0); $sumB += (float) (isset($it['b']) ? $it['b'] : 0); }
                }
                if ($sumT > 0) { $out['biaya'] = $sumT; $out['bayar'] = $sumB; }   // biaya order di database dulu (satu order maupun banyak)
                else { $out['biaya'] = $tot; }   // order belum punya biaya: Total Penerimaan RAB (Excel / isi manual)
            } elseif ($lay === 'uji_profesiensi') {
                // Uji Profisiensi: Estimasi Biaya = jumlah total bayar semua order di PO, Terbayar = jumlah yang sudah dibayar (sama dengan Daftar PO)
                if (class_exists('PoUjiProfisiensi')) {
                    $lst = \PoUjiProfisiensi::ordersPerPo($db, [(int) $poId]);
                    foreach ((isset($lst[(int) $poId]) ? $lst[(int) $poId] : []) as $it) { $out['biaya'] += (float) $it['t']; $out['bayar'] += (float) $it['b']; }
                }
            } elseif ($lay === 'inspeksi') {
                // Inspeksi: Estimasi Biaya = biaya order di database (biaya_kerjasama). Hanya bila order belum punya biaya: Nilai Kontrak di RAB (Biaya Inspeksi Produk + Biaya Petugas + Transportasi; cadangan Total Penerimaan Excel), sama dengan Daftar PO.
                // Terbayar = struktural_bayar_kerjasama order.
                $rab = json_decode((string) ($x['rab'] ?? ''), true);
                $tot = 0.0;
                if (is_array($rab)) {
                    $tot = self::angka($rab['inspeksi'] ?? 0) + self::angka($rab['petugas'] ?? 0) + self::angka($rab['transport'] ?? 0);
                    if ($tot <= 0 && isset($rab['sumber']) && is_array($rab['sumber'])) { $tot = self::angka($rab['sumber']['total_penerimaan'] ?? 0); }
                }
                $sumT = 0.0; $sumB = 0.0; $sumD = 0.0;
                if (class_exists('PoInspeksi')) {
                    $lst = \PoInspeksi::ordersPerPo($db, [(int) $poId]);
                    foreach ((isset($lst[(int) $poId]) ? $lst[(int) $poId] : []) as $it) { $sumT += (float) $it['t']; $sumB += (float) $it['b']; $sumD += (float) (isset($it['bd']) ? $it['bd'] : 0); }
                }
                // Estimasi Biaya = biaya order di database (biaya_kerjasama); RAB / Excel hanya dipakai bila order belum punya biaya
                $out['biaya'] = $sumD > 0 ? $sumD : ($tot > 0 ? $tot : $sumT);
                $out['bayar'] = $sumB;
            } elseif ($lay === 'konsultansi') {
                // Konsultansi: Estimasi Biaya = Total Penerimaan di Rencana Anggaran Biaya (po_kegiatan.rab -> penerimaan.items[].nominal; cadangan: Total Penerimaan dari Excel). Tanpa order, tanpa data pembayaran.
                $rab = json_decode((string) ($x['rab'] ?? ''), true);
                $tot = 0.0;
                if (is_array($rab) && !empty($rab['penerimaan']['items']) && is_array($rab['penerimaan']['items'])) {
                    foreach ($rab['penerimaan']['items'] as $it) { if (is_array($it)) { $tot += self::angka($it['nominal'] ?? 0); } }
                }
                if ($tot <= 0 && is_array($rab) && isset($rab['sumber']) && is_array($rab['sumber'])) { $tot = self::angka($rab['sumber']['total_penerimaan'] ?? 0); }
                // cadangan terakhir (Nilai Kontrak kosong): Total Pengeluaran dari Excel, supaya kolom tidak kosong selama RAB sudah terisi
                if ($tot <= 0 && is_array($rab) && isset($rab['sumber']) && is_array($rab['sumber'])) { $tot = self::angka($rab['sumber']['total_pengeluaran'] ?? 0); }
                $out['biaya'] = $tot > 0 ? $tot : 0.0;
            } elseif ($lay === 'pengujian') {
                // Estimasi Biaya = jumlah biaya struktural (biaya kerja sama) order di database. Hanya bila order belum punya biaya: total di RAB (Excel / isi manual).
                $nilai = 0.0;
                {
                    $ids = []; 
                    $dO = json_decode((string) ($x['daftar_order'] ?? ''), true);
                    if (is_array($dO) && !empty($dO['items']) && is_array($dO['items'])) {
                        foreach ($dO['items'] as $it) { if (is_array($it) && (int) ($it['id'] ?? 0) > 0) { $ids[(int) $it['id']] = true; } }
                    }
                    if (!$ids && (int) ($x['id_arsip_surat'] ?? 0) > 0) { $ids[(int) $x['id_arsip_surat']] = true; }
                    if ($ids && class_exists('PoPengujian')) {
                        $q = $db->exec('SELECT id_arsip, struktural_biaya_kerjasama AS biaya FROM tb_arsipsurat WHERE id_arsip IN (' . implode(',', array_map('intval', array_keys($ids))) . ')');
                        foreach ((array) $q as $b) { $v = \PoPengujian::angkaBiaya($b['biaya']); if ($v !== null && $v > 0) { $nilai += $v; } }
                    }
                }
                if ($nilai <= 0) {   // cadangan: order belum punya biaya di database -> total di RAB (Excel, lalu isi manual)
                    try {
                        $rab = json_decode((string) ($x['rab'] ?? ''), true);
                        if (is_array($rab) && !empty($rab['sumber']['total_pengeluaran'])) { $nilai = (float) $rab['sumber']['total_pengeluaran']; }
                        if ($nilai <= 0 && class_exists('PoPengujianDokumen') && is_array($rab)) {
                            $h = \PoPengujianDokumen::hitung(\PoPengujianDokumen::dariBaris($x));
                            $nilai = isset($h['total']) ? (float) $h['total'] : 0.0;
                        }
                    } catch (\Throwable $e) { $nilai = 0.0; }
                }
                $out['biaya'] = $nilai;
            }
        } catch (\Throwable $e) {
            error_log('[PoBiayaTanpaOrder] ' . $e->getMessage());
        }
        return $out;
    }
}
