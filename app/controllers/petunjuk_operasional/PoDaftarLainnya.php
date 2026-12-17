<?php
namespace petunjuk_operasional;

/**
 * PoDaftarLainnya -- Daftar PO layanan di luar yang punya kelas sendiri (Konsultansi dan slug lama yang mungkin masih ada di po_kegiatan).
 * Memastikan PO dengan layanan tak terduga tetap tampil dan tidak hilang dari Daftar PO. Kompatibel PHP 7.2.
 */
class PoDaftarLainnya extends PoDaftarUmum {
    public function slug() { return 'lainnya'; }

    public function __construct() {
        parent::__construct();
        // layanan yang punya kelas sendiri tidak ikut diambil di sini
        $this->lewatiLayanan = ['pengujian', 'sertifikasi', 'kalibrasi', 'pendampingan_teknis', 'uji_profesiensi', 'inspeksi'];
    }

    /** Konsultansi dipilih lewat filter; filter kosong = semua layanan lain. */
    public function melayani($filter) { return $filter === '' || $filter === 'konsultansi'; }

    protected function layananCari(array $c) { return $c['layananFilter'] === 'konsultansi' ? 'konsultansi' : ''; }
}
