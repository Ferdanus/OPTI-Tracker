<?php
namespace petunjuk_operasional;

/**
 * PoLiburController -- daftar libur nasional (tabel tb_tanggal_libur) untuk hitungan "hari kerja saja"
 * di jadwal PO semua layanan (kecuali OPTI).
 *
 * GET /petunjuk-operasional/libur-nasional  ->  {"libur":["2026-01-01", ...]}
 * Hanya baca. Cukup login (tanpa batasan role) karena PO layanan mana pun butuh daftar ini.
 *
 * Kompatibel PHP 7.2.
 */
class PoLiburController extends \Controller {

    public function nasional($f3) {
        $this->requireAuth();
        $out = [];
        try {
            $rows = $this->db->exec('SELECT tanggal_libur FROM tb_tanggal_libur');
            foreach ($rows as $r) {
                $t = strtotime((string) ($r['tanggal_libur'] ?? ''));
                if ($t) { $out[$t] = date('Y-m-d', $t); }
            }
        } catch (\Throwable $e) {
            error_log('[PO Libur] gagal baca tb_tanggal_libur: ' . $e->getMessage());
        }
        ksort($out);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['libur' => array_values(array_unique($out))]);
    }
}
