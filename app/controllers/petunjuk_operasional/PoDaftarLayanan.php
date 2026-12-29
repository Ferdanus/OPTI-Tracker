<?php
namespace petunjuk_operasional;

/**
 * PoDaftarLayanan -- dasar "satu kelas per layanan" untuk Daftar PO gabungan (/po-kegiatan -> PoKegiatanController).
 *
 * Tiap layanan non-OPTI punya berkas sendiri (PoDaftarPengujian, PoDaftarSertifikasi, PoDaftarKalibrasi, PoDaftarPendampingan,
 * PoDaftarProfisiensi, PoDaftarInspeksi, PoDaftarLainnya). Mengubah cara satu layanan mengambil datanya, menentukan hanya-lihat,
 * atau memilih templat barisnya TIDAK menyentuh layanan lain. Tampilannya juga dipisah: baris tabel di
 * app/views/katim_kerja/po-kegiatan/baris/<layanan>.html dan modal di .../modal/<layanan>.html.
 * Penyimpanan data (tabel po_kegiatan dst.) tetap sama untuk semua layanan.
 *
 * Kontrak tiap kelas layanan:
 *   slug()            kunci layanan di po_kegiatan.layanan
 *   modeUi()          true = tab ala PO OPTI (Perlu Tindakan / Revisi / Sedang Berjalan / PO Aktif); false = tab status umum
 *   melayani($filter) true bila kelas ini ikut diambil untuk filter layanan di halaman (kosong = semua)
 *   bolehTampil($c)   false bila untuk filter yang sedang dipakai layanan ini tidak boleh muncul
 *   ambil($c)         data layanan: ['total','rows','counts','counts_semua','peringatan', (+'total_semua' bila modeUi)]
 *   hanyaLihat($row,$c) true bila baris hanya boleh dilihat (tanpa Edit / Review) oleh pengguna ini
 *   barisTpl()        nama berkas baris/<nama>.html
 *
 * Kompatibel PHP 7.2.
 */
abstract class PoDaftarLayanan extends PoIndexController {

    /** Urutan tetap: kelas bertab status umum dulu, lalu kelas bertab ala OPTI. Kunci 'lainnya' = layanan di luar yang terdaftar. */
    public static function peta() {
        return [
            'kalibrasi'           => 'PoDaftarKalibrasi',
            'pendampingan_teknis' => 'PoDaftarPendampingan',
            'uji_profesiensi'     => 'PoDaftarProfisiensi',
            'inspeksi'            => 'PoDaftarInspeksi',
            'konsultansi'         => 'PoDaftarKonsultansi',
            'lainnya'             => 'PoDaftarLainnya',
            'sertifikasi'         => 'PoDaftarSertifikasi',
            'pengujian'           => 'PoDaftarPengujian',
        ];
    }

    private static $objek = [];

    /** Objek kelas layanan untuk slug tertentu (slug yang tidak dikenal = 'lainnya'). */
    public static function untuk($slug) {
        $peta = self::peta();
        $kunci = isset($peta[$slug]) ? $slug : 'lainnya';
        if (!isset(self::$objek[$kunci])) {
            $kelas = __NAMESPACE__ . '\\' . $peta[$kunci];
            self::$objek[$kunci] = new $kelas();
        }
        return self::$objek[$kunci];
    }

    abstract public function slug();

    abstract public function ambil(array $c);

    /** true = tab ala PO OPTI. */
    public function modeUi() { return false; }

    public function melayani($filter) { return $filter === '' || $filter === $this->slug(); }

    public function bolehTampil(array $c) { return true; }

    public function barisTpl() { return $this->slug(); }

    /** Bawaan: hanya Superadmin dan role yang terkunci ke layanan ini yang boleh mengubah. */
    public function hanyaLihat(array $row, array $c) {
        return !($c['isSuperadmin'] || ($c['layananTerkunci'] !== '' && $c['layananTerkunci'] === $this->slug()));
    }
}
