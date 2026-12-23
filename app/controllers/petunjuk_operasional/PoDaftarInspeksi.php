<?php
namespace petunjuk_operasional;

/**
 * PoDaftarInspeksi -- Daftar PO layanan Inspeksi (tab status umum). Berkas ini milik layanan Inspeksi saja.
 * Kompatibel PHP 7.2.
 */
class PoDaftarInspeksi extends PoDaftarUmum {
    public function slug() { return 'inspeksi'; }

    public function ambil(array $c) {
        // Ketua Tim Inspeksi ikut menyusun PO: draf hanya terlihat oleh pembuatnya (Tim PO Inspeksi tetap seperti semula; Superadmin melihat semua)
        $role = isset($c['role']) ? (string) $c['role'] : '';
        $this->batasiDrafPembuat = ($role === 'ketua_tim') ? (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0) : 0;
        return parent::ambil($c);
    }
}
