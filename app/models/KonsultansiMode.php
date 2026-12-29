<?php
/**
 * KonsultansiMode -- pengaturan "Konsultansi masih digabung dengan OPTI Lingkungan" atau "berdiri sendiri".
 *
 * Disimpan di SATU file kecil (storage/konsultansi_mode.json), BUKAN di tabel database, karena Konsultansi sengaja
 * tidak boleh menambah tabel / kolom selama masih digabung. File belum ada = mode 'merge' (gabung).
 *
 *   merge : daftar surat penawaran = tb_surat_keluar dengan surat_penawaran='Y' dan dipilih_sis_opti='Y' (surat yang sudah
 *           diklaim OPTI), dikurangi surat yang sudah dipakai PO Konsultansi lain. Hak akses = role OPTI Lingkungan.
 *           Penanda "surat sudah dipakai" = baris po_kegiatan (layanan 'konsultansi', order_id = id surat). Tanpa kolom baru.
 *   alone : daftar surat = pola layanan lain (surat_penawaran='Y', dipilih_konsultansi='N', belum dipilih layanan lain);
 *           klaim memakai kolom dipilih_konsultansi dkk di tb_surat_keluar (SQL-nya dijalankan MANUAL oleh Superadmin; tidak dibuat otomatis).
 *           Hak akses = role Konsultansi.
 *
 * Kompatibel PHP 7.2.
 */
class KonsultansiMode
{
    const LAYANAN = 'konsultansi';
    const BERKAS  = 'konsultansi_mode.json';

    /** Kolom klaim khusus Konsultansi di sil2020.tb_surat_keluar (hanya dibuat saat mode berdiri sendiri diaktifkan). */
    public static $kolomKlaim = array(
        'dipilih_konsultansi'        => "ENUM('Y','N') NOT NULL DEFAULT 'N'",
        'tgl_klaim_konsultansi'      => 'DATETIME NULL',
        'id_user_klaim_konsultansi'  => 'INT(11) NULL',
        'id_order_klaim_konsultansi' => 'INT(11) NULL',
    );

    /** Kolom penanda layanan lain di tb_surat_keluar (dibaca saja; tidak mengubah layanan lain). */
    public static $kolomLain = array('dipilih_opti', 'dipilih_sis_opti', 'dipilih_sis_pengujian', 'dipilih_sis_sertifikasi', 'dipilih_kalibrasi', 'dipilih_pendampingan', 'dipilih_profisiensi', 'dipilih_inspeksi', 'dipilih_po_pengujian', 'dipilih_po_sertifikasi');

    protected static $cache = null;

    protected static function jalur()
    {
        return dirname(__DIR__, 2) . '/storage/' . self::BERKAS;
    }

    /** Isi pengaturan: ['mode' => 'merge'|'alone', 'diubah_oleh' => '', 'diubah_pada' => '']. */
    public static function info()
    {
        if (self::$cache !== null) { return self::$cache; }
        $out = array('mode' => 'merge', 'diubah_oleh' => '', 'diubah_pada' => '');
        $f = self::jalur();
        if (is_file($f)) {
            $d = json_decode((string) @file_get_contents($f), true);
            if (is_array($d) && isset($d['mode']) && in_array($d['mode'], array('merge', 'alone'), true)) {
                $out['mode'] = $d['mode'];
                $out['diubah_oleh'] = (string) (isset($d['diubah_oleh']) ? $d['diubah_oleh'] : '');
                $out['diubah_pada'] = (string) (isset($d['diubah_pada']) ? $d['diubah_pada'] : '');
            }
        }
        return self::$cache = $out;
    }

    public static function saatIni()
    {
        $i = self::info();
        return $i['mode'];
    }

    public static function berdiriSendiri()
    {
        return self::saatIni() === 'alone';
    }

    /** Tulis mode baru. Return '' bila berhasil, atau pesan kendala. */
    public static function tulis($mode, $oleh)
    {
        if (!in_array($mode, array('merge', 'alone'), true)) { return 'Mode tidak dikenal.'; }
        $dir = dirname(self::jalur());
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) { return 'Folder storage tidak bisa dibuat. Buat folder storage di root aplikasi lalu coba lagi.'; }
        $isi = json_encode(array('mode' => $mode, 'diubah_oleh' => (string) $oleh, 'diubah_pada' => date('Y-m-d H:i:s')), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (@file_put_contents(self::jalur(), $isi, LOCK_EX) === false) { return 'File pengaturan tidak bisa ditulis (cek izin folder storage).'; }
        self::$cache = null;
        return '';
    }

    /** Nama kolom tb_surat_keluar yang sudah ada. */
    public static function kolomSuratKeluar($db)
    {
        $ada = array();
        foreach ($db->exec('SHOW COLUMNS FROM sil2020.tb_surat_keluar') as $c) { $ada[] = $c['Field']; }
        return $ada;
    }

    /** SQL penambahan 4 kolom klaim (dijalankan manual oleh Superadmin). */
    public static function sqlKolom()
    {
        $p = array();
        foreach (self::$kolomKlaim as $nama => $def) { $p[] = 'ADD COLUMN `' . $nama . '` ' . $def; }
        return 'ALTER TABLE sil2020.tb_surat_keluar ' . implode(', ', $p) . ';';
    }

    /**
     * Periksa 4 kolom klaim Konsultansi (TIDAK mengubah database). Return ['ok' => bool, 'pesan' => string, 'sql' => string].
     */
    public static function pastikanKolom($db)
    {
        try {
            $ada = self::kolomSuratKeluar($db);
        } catch (\Throwable $e) {
            error_log('[KonsultansiMode] ' . $e->getMessage());
            return array('ok' => false, 'pesan' => 'Tabel tb_surat_keluar tidak bisa dibaca.', 'sql' => '');
        }
        $kurang = array();
        foreach (self::$kolomKlaim as $nama => $def) {
            if (!in_array($nama, $ada, true)) { $kurang[] = 'ADD COLUMN `' . $nama . '` ' . $def; }
        }
        if ($kurang) {
            return array('ok' => false, 'pesan' => 'Kolom klaim Konsultansi belum ada di tb_surat_keluar. Jalankan SQL di bawah sekali di database, lalu coba lagi.',
                         'sql' => 'ALTER TABLE sil2020.tb_surat_keluar ' . implode(', ', $kurang) . ';');
        }
        return array('ok' => true, 'pesan' => '', 'sql' => '');
    }

    /** Pengguna aktif dengan role Konsultansi (Tim Kerja / Ketua Tim) di data pengguna. */
    public static function hitungPengguna($db)
    {
        $n = array('tim' => 0, 'katim' => 0);
        try {
            $r = $db->exec("SELECT role, jenis_layanan FROM opti_user_map WHERE is_active = 1 AND status_tampil = 'show'");
            foreach ($r as $m) {
                $role = strtolower(trim((string) $m['role'])); $lay = strtolower(trim((string) $m['jenis_layanan']));
                if ($role === 'ketua_tim_konsultansi' || $role === 'katim_konsultansi' || ($role === 'ketua_tim' && $lay === 'konsultansi')) { $n['katim']++; }
                elseif (in_array($role, array('tim_kerja_konsultansi', 'pic_po_konsultansi', 'tim_po_konsultansi'), true) || (in_array($role, array('tim_kerja', 'pic_po'), true) && $lay === 'konsultansi')) { $n['tim']++; }
            }
        } catch (\Throwable $e) { error_log('[KonsultansiMode] ' . $e->getMessage()); }
        return $n;
    }

    /** Jumlah PO Konsultansi yang sudah ada (draft maupun terkirim). */
    public static function hitungPo($db)
    {
        try {
            $r = $db->exec('SELECT COUNT(*) AS c FROM po_kegiatan WHERE layanan = ?', array(1 => self::LAYANAN));
            return (int) (isset($r[0]['c']) ? $r[0]['c'] : 0);
        } catch (\Throwable $e) { return 0; }
    }

    /** Daftar pemeriksaan untuk popup Superadmin: [ ['id','judul','keterangan','jenis'=>otomatis|data,'status'=>ok|warn,'hasil'] ]. */
    public static function pemeriksaan($db)
    {
        $out = array();
        $kolomAda = false;
        try { $kolomAda = count(array_intersect(array_keys(self::$kolomKlaim), self::kolomSuratKeluar($db))) === count(self::$kolomKlaim); } catch (\Throwable $e) {}
        $out[] = array('id' => 'kolom', 'judul' => 'Tambah 4 kolom klaim di tb_surat_keluar', 'jenis' => 'manual', 'status' => $kolomAda ? 'ok' : 'warn',
                       'hasil' => $kolomAda ? 'Keempat kolom sudah ada.' : 'Belum ada. Jalankan SQL di bawah sekali di database sekretariat (tidak dibuat otomatis).', 'sql' => $kolomAda ? '' : self::sqlKolom());
        $out[] = array('id' => 'akses', 'judul' => 'Pindahkan akses ke role Konsultansi', 'jenis' => 'otomatis', 'status' => 'tunggu',
                       'hasil' => 'Setelah berdiri sendiri, PO Konsultansi hanya bisa dibuka Superadmin dan role Konsultansi. PO dan klaim surat yang sudah ada tetap aman.');
        $p = self::hitungPengguna($db);
        $ada = ($p['tim'] + $p['katim']) > 0;
        $out[] = array('id' => 'pengguna', 'judul' => 'Pengguna role Konsultansi', 'jenis' => 'data', 'status' => $ada ? 'ok' : 'warn',
                       'hasil' => $ada ? ('Ditemukan ' . $p['katim'] . ' Ketua Tim dan ' . $p['tim'] . ' Tim Kerja.') : 'Belum ada. Isi lewat Kelola Pengguna (role tim_kerja_konsultansi / ketua_tim_konsultansi). Selama kosong, hanya Superadmin yang bisa membuat PO Konsultansi.');
        return $out;
    }
}
