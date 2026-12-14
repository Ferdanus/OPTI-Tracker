<?php
namespace petunjuk_operasional;

/**
 * PoDaftarUmum -- bentuk bersama kelas layanan yang memakai tab status umum (Draft / Sedang Berjalan / PO Aktif):
 * Kalibrasi, Pendampingan Teknis, Uji Profisiensi, Inspeksi dan "Lainnya". Hanya cara memanggil ambilGabungan();
 * aturan masing-masing layanan ada di kelas turunannya (PoDaftarKalibrasi dst.), jadi layanan yang nanti dibuat
 * beralur sendiri cukup mengganti ambil() di kelasnya.
 *
 * Kompatibel PHP 7.2.
 */
abstract class PoDaftarUmum extends PoDaftarLayanan {

    /** Layanan yang dikirim ke ambilGabungan(): kosong = semua layanan yang tidak dilewati. */
    protected function layananCari(array $c) { return $this->slug(); }

    public function ambil(array $c) {
        $this->rentangPeriode = $c['rentang'];   // filter rentang bulan
        $tab = $c['tab'];
        $tabPanggil = ($tab === 'berjalan' || $tab === 'ttd' || $tab === 'selesai') ? 'terkirim' : ($tab === 'perlu' ? 'revisi' : $c['tabLain']);
        $layanan = $this->layananCari($c);
        $h = $this->ambilGabungan($tabPanggil, $layanan, $c['q'], $c['tampilkanSemua'], $c['bulan'], $c['tahun'], $c['limit'], $c['semuaPerTab'], $c['sembunyiDraft']);
        if ($tab === 'berjalan') {
            // Tab Sedang Berjalan juga memuat PO yang berstatus 'disetujui_mitra' (tab itu sudah dilebur ke sini)
            $h2 = $this->ambilGabungan('disetujui_mitra', $layanan, $c['q'], $c['tampilkanSemua'], $c['bulan'], $c['tahun'], $c['limit'], $c['semuaPerTab']);
            $h['total'] = (int) $h['total'] + (int) $h2['total'];
            $h['rows'] = array_merge($h['rows'], $h2['rows']);
        }
        return $h;
    }
}
