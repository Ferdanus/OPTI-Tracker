<?php
namespace petunjuk_operasional;

/**
 * PoPeranKatim -- layanan apa saja yang DIPEGANG seorang Ketua Tim (berdasarkan data pengguna, bukan ditulis tetap di tiap layanan).
 *
 * Sumber (berurutan):
 *   1. Sesi saat ini: role `ketua_tim` + layanan sesi, atau role `ketua_tim_<layanan>`.
 *   2. Tabel opti_user_map: SEMUA baris aktif milik pengguna itu (role `ketua_tim` + jenis_layanan, atau role `ketua_tim_<layanan>`).
 *      Jadi kalau satu orang jadi Ketua Tim di 2 layanan (atau lebih), cukup tambah barisnya di Data Pengguna: semua layanannya ikut tampil.
 *   3. PEMEGANG_SEMENTARA (di bawah): cadangan SEMENTARA sampai layanan itu punya Ketua Tim sendiri di Data Pengguna.
 *
 * Kalau suatu hari Uji Profisiensi dipegang orang lain (cukup tambah Ketua Tim UP di Data Pengguna), cadangan itu mati sendiri;
 * Ketua Tim Pengujian lalu hanya melihat Pengujian, dan Ketua Tim UP baru hanya melihat Uji Profisiensi.
 * Kompatibel PHP 7.2.
 */
class PoPeranKatim {

    /**
     * SATU-SATUNYA tempat cadangan: 'layanan yang belum punya Ketua Tim sendiri' => 'layanan Ketua Tim yang sementara memegangnya'.
     * Dipakai HANYA kalau di Data Pengguna belum ada Ketua Tim aktif untuk layanan itu. Kosongkan array ini kalau sudah tidak diperlukan.
     */
    const PEMEGANG_SEMENTARA = ['uji_profesiensi' => 'pengujian'];

    /** slug layanan => nama tampil */
    const LABEL = [
        'pengujian' => 'Pengujian', 'kalibrasi' => 'Kalibrasi', 'sertifikasi' => 'Sertifikasi',
        'pendampingan_teknis' => 'Pendampingan Teknis', 'uji_profesiensi' => 'Uji Profisiensi', 'inspeksi' => 'Inspeksi',
    ];

    protected static $cache = [];

    /** Samakan penulisan layanan (pendampingan -> pendampingan_teknis, profisiensi -> uji_profesiensi, ketua_tim_x -> x). '' kalau bukan layanan non-OPTI. */
    public static function normal($v) {
        $v = strtolower(trim((string) $v));
        foreach (['ketua_tim_', 'katim_'] as $pre) { if (strpos($v, $pre) === 0) { $v = substr($v, strlen($pre)); } }
        if ($v === 'pendampingan') { $v = 'pendampingan_teknis'; }
        if (in_array($v, ['profisiensi', 'profesiensi', 'uji_profisiensi', 'uji-profisiensi'], true)) { $v = 'uji_profesiensi'; }
        return isset(self::LABEL[$v]) ? $v : '';
    }

    /** Semua penulisan akun untuk satu layanan (dipakai mencari pemegangnya di Data Pengguna). */
    protected static function varian($slug) {
        if ($slug === 'uji_profesiensi') { return ['uji_profesiensi', 'profisiensi', 'profesiensi', 'uji_profisiensi']; }
        if ($slug === 'pendampingan_teknis') { return ['pendampingan_teknis', 'pendampingan']; }
        return [$slug];
    }

    /** Ada Ketua Tim AKTIF lain (siapa pun) untuk layanan ini di Data Pengguna? */
    public static function adaPemegang($db, $slug) {
        static $c = [];
        if (isset($c[$slug])) { return $c[$slug]; }
        $v = self::varian($slug);
        $in = implode(',', array_fill(0, count($v), '?'));
        $akun = [];
        foreach ($v as $x) { $akun[] = 'ketua_tim_' . $x; }
        $inAkun = implode(',', array_fill(0, count($akun), '?'));
        $p = []; $i = 1;
        foreach ($v as $x) { $p[$i++] = $x; }
        foreach ($akun as $x) { $p[$i++] = $x; }
        try {
            $r = $db->exec("SELECT COUNT(*) AS c FROM opti_user_map WHERE is_active = 1 AND status_tampil = 'show' AND ((role = 'ketua_tim' AND jenis_layanan IN ($in)) OR role IN ($inAkun))", $p);
            if ((int) (isset($r[0]['c']) ? $r[0]['c'] : 0) > 0) { return $c[$slug] = true; }
            $p2 = []; $i = 1;
            foreach ($akun as $x) { $p2[$i++] = $x; }
            $r2 = $db->exec("SELECT COUNT(*) AS c FROM tb_arsipuser WHERE si_opti IN ($inAkun) AND (status = 1 OR status = '1' OR status = 'aktif')", $p2);
            return $c[$slug] = ((int) (isset($r2[0]['c']) ? $r2[0]['c'] : 0) > 0);
        } catch (\Throwable $e) {
            return $c[$slug] = true;   // ragu = jangan beri hak tambahan
        }
    }

    /** Layanan (slug) yang cadangan sementaranya aktif untuk $target: nama layanan sumber, atau '' kalau tidak berlaku. */
    public static function sumberSementara($db, $target) {
        if (!isset(self::PEMEGANG_SEMENTARA[$target])) { return ''; }
        return self::adaPemegang($db, $target) ? '' : self::PEMEGANG_SEMENTARA[$target];
    }

    /**
     * Layanan yang dipegang pengguna ini sebagai Ketua Tim. Urutan: layanan sesi dulu, lalu yang lain.
     * Kosong untuk yang bukan Ketua Tim layanan (termasuk Ketua Tim OPTI Selulosa / Lingkungan: tampilannya tidak berubah).
     */
    public static function layananDipegang($db, $role, $layananSesi, $uid) {
        $role = strtolower(trim((string) $role));
        $uid = (int) $uid;
        $kunci = $role . '|' . strtolower(trim((string) $layananSesi)) . '|' . $uid;
        if (isset(self::$cache[$kunci])) { return self::$cache[$kunci]; }
        $set = [];
        $tambah = function ($v) use (&$set) { $n = PoPeranKatim::normal($v); if ($n !== '' && !in_array($n, $set, true)) { $set[] = $n; } };
        $katim = ($role === 'ketua_tim' || strpos($role, 'ketua_tim_') === 0);
        if ($katim) {
            $utama = ($role === 'ketua_tim') ? self::normal($layananSesi) : self::normal($role);
            if ($utama !== '') {   // Ketua Tim OPTI (selulosa / lingkungan / semua) tidak ikut: tampilannya tetap seperti sebelumnya
                $tambah($utama);
                if ($db && $uid > 0) {
                    try {
                        foreach ($db->exec("SELECT role, jenis_layanan FROM opti_user_map WHERE id_user = ? AND is_active = 1 AND status_tampil = 'show'", [1 => $uid]) as $m) {
                            $rm = strtolower(trim((string) $m['role']));
                            if ($rm === 'ketua_tim') { $tambah($m['jenis_layanan']); }
                            elseif (strpos($rm, 'ketua_tim_') === 0) { $tambah($rm); }
                        }
                    } catch (\Throwable $e) { /* tanpa data tambahan: pakai sesi saja */ }
                }
                if ($db) {
                    foreach (self::PEMEGANG_SEMENTARA as $target => $sumber) {
                        if (in_array($sumber, $set, true) && !in_array($target, $set, true) && !self::adaPemegang($db, $target)) { $set[] = $target; }
                    }
                }
            }
        }
        return self::$cache[$kunci] = $set;
    }

    /**
     * Pengguna PO layanan mana pun (Tim PO / Tim Kerja / Ketua Tim): boleh MELIHAT dokumen PO layanan lain dari slide Daftar PO (hanya dokumennya).
     * Hanya dipakai di jalur lihat / pratinjau; berkas, alur, tindakan, unduh, dan edit tetap mengikuti izin layanannya masing-masing.
     */
    public static function penggunaPo($role) {
        $r = strtolower(trim((string) $role));
        foreach (array('tim_kerja', 'ketua_tim', 'pic_po', 'tim_po') as $awal) {
            if ($r !== '' && strpos($r, $awal) === 0) { return true; }
        }
        return false;
    }

    /** Apakah pengguna ini Ketua Tim layanan $slug? */
    public static function memegang($db, $role, $layananSesi, $uid, $slug) {
        return in_array(self::normal($slug), self::layananDipegang($db, $role, $layananSesi, $uid), true);
    }

    /** Kondisi SQL (alias p) PO layanan itu yang menunggu Ketua Tim -- sama dengan isi tab Perlu Tindakan; '' kalau layanan tidak punya alur ini. */
    public static function kondisiPerlu($slug) {
        $map = ['kalibrasi' => 'PoDaftarKalibrasi', 'pendampingan_teknis' => 'PoDaftarPendampingan', 'sertifikasi' => 'PoDaftarSertifikasi', 'uji_profesiensi' => 'PoDaftarProfisiensi', 'inspeksi' => 'PoDaftarInspeksi', 'konsultansi' => 'PoDaftarKonsultansi'];
        if ($slug === 'pengujian') {
            return "p.layanan = 'pengujian' AND p.status IN ('terkirim', 'disetujui_mitra') AND p.validasi_keuangan_at IS NULL AND (COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')
                OR (p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND p.ppk_status = 'minta')
                OR (p.status_review = 'perlu_revisi' AND p.minta_dari = 'ppk' AND p.ppk_status = 'katim_kerja'))";
        }
        if (!isset($map[$slug])) { return ''; }
        $kelas = '\\petunjuk_operasional\\' . $map[$slug];
        return $kelas::kondisiPerlu('katim');
    }

    /** Jumlah PO layanan itu yang menunggu Ketua Tim (untuk badge & chip). */
    public static function hitungPerlu($db, $slug) {
        $k = self::kondisiPerlu($slug);
        if ($k === '') { return 0; }
        try {
            PoAlurLayananController::siapkanSkema($db);
            $r = $db->exec('SELECT COUNT(*) AS c FROM po_kegiatan p WHERE ' . $k);
            return (int) (isset($r[0]['c']) ? $r[0]['c'] : 0);
        } catch (\Throwable $e) { return 0; }
    }
}
