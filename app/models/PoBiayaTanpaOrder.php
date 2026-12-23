<?php
/**
 * Estimasi Biaya & pembayaran PO yang tidak punya baris di order_layanan (daftar Verifikasi Mitra / PPK BLU / Kepala Balai).
 * Angkanya sama dengan kolom Estimasi Biaya di Daftar PO:
 *  - Sertifikasi: nilai & pembayaran kontrak di tb_arsip_sertifikasi (database SISERTIFIKASI).
 *  - Pengujian  : Total Pengeluaran RAB (Excel / isi manual); bila belum ada, jumlah biaya struktural order (tb_arsipsurat).
 * Gagal membaca = 0 (daftar tetap tampil).
 */
class PoBiayaTanpaOrder {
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
                $out['biaya'] = $tot;
            } elseif ($lay === 'uji_profesiensi') {
                // Uji Profisiensi: Estimasi Biaya = jumlah total bayar semua order di PO, Terbayar = jumlah yang sudah dibayar (sama dengan Daftar PO)
                if (class_exists('PoUjiProfisiensi')) {
                    $lst = \PoUjiProfisiensi::ordersPerPo($db, [(int) $poId]);
                    foreach ((isset($lst[(int) $poId]) ? $lst[(int) $poId] : []) as $it) { $out['biaya'] += (float) $it['t']; $out['bayar'] += (float) $it['b']; }
                }
            } elseif ($lay === 'pengujian') {
                $nilai = 0.0;
                try {
                    $rab = json_decode((string) ($x['rab'] ?? ''), true);
                    if (is_array($rab) && !empty($rab['sumber']['total_pengeluaran'])) { $nilai = (float) $rab['sumber']['total_pengeluaran']; }
                    if ($nilai <= 0 && class_exists('PoPengujianDokumen') && is_array($rab)) {
                        $h = \PoPengujianDokumen::hitung(\PoPengujianDokumen::dariBaris($x));
                        $nilai = isset($h['total']) ? (float) $h['total'] : 0.0;
                    }
                } catch (\Throwable $e) { $nilai = 0.0; }
                if ($nilai <= 0) {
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
                $out['biaya'] = $nilai;
            }
        } catch (\Throwable $e) {
            error_log('[PoBiayaTanpaOrder] ' . $e->getMessage());
        }
        return $out;
    }
}
