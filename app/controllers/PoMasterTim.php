<?php
/**
 * Pencatatan otomatis ke Master Tim Pelaksana PO dan Master Jabatan Pelaksana PO dari form PO.
 * Dipakai bersama oleh controller PO tiap layanan (cek akses tetap di controller masing-masing):
 *   - pegawai($db, $layanan, $q)         pegawai aktif (tb_arsipuser) yang cocok dan BELUM ada di master layanan itu
 *   - timTambah($db, $layanan, $uid, $oleh)   masuk master bila belum ada (yang sudah ada tidak dibuat ulang)
 *   - jabatanTambah($db, $layanan, $nama)     masuk master jabatan bila belum ada (yang sudah ada tidak dibuat ulang)
 * Setiap method mengembalikan array(status_http, data).
 */
class PoMasterTim {
    const LAYANAN = 'kalibrasi,sertifikasi,profisiensi,pendampingan,pengujian,inspeksi,selulosa,lingkungan';   // selulosa + lingkungan = divisi PO OPTI

    protected static function sah($layanan) { return in_array($layanan, explode(',', self::LAYANAN), true); }

    protected static function kolomAda($db, $tabel, $kolom) {
        try { $r = $db->exec("SHOW COLUMNS FROM " . $tabel . " LIKE '" . $kolom . "'"); return !empty($r); } catch (\Throwable $e) { return false; }
    }

    public static function pegawai($db, $layanan, $q) {
        if (!self::sah($layanan)) { return array(422, array('ok' => false, 'message' => 'Layanan tidak dikenal.')); }
        $q = trim((string) $q);
        if ((function_exists('mb_strlen') ? mb_strlen($q) : strlen($q)) < 2) { return array(200, array('ok' => true, 'data' => array())); }
        $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
        $del = self::kolomAda($db, 'po_tim_pelaksana', 'deleted_at') ? ' AND t.deleted_at IS NULL' : '';
        try {
            $rows = $db->exec(
                "SELECT u.id_user, u.nama_user FROM tb_arsipuser u
                  WHERE u.status = 1 AND u.nama_user LIKE ?
                    AND NOT EXISTS (SELECT 1 FROM po_tim_pelaksana t WHERE t.id_user = u.id_user AND t.layanan = ? AND t.aktif = 1" . $del . ")
                  ORDER BY u.nama_user ASC LIMIT 8", array(1 => $like, 2 => $layanan));
        } catch (\Throwable $e) {
            error_log('[PO ' . $layanan . '] masterPegawai: ' . $e->getMessage());
            return array(500, array('ok' => false, 'message' => 'Data pengguna belum bisa dibaca.'));
        }
        $out = array();
        foreach ($rows as $r) { $out[] = array('id' => (int) $r['id_user'], 'nama' => (string) $r['nama_user']); }
        return array(200, array('ok' => true, 'data' => $out));
    }

    public static function timTambah($db, $layanan, $uid, $oleh) {
        if (!self::sah($layanan)) { return array(422, array('ok' => false, 'message' => 'Layanan tidak dikenal.')); }
        $uid = (int) $uid;
        if ($uid <= 0) { return array(422, array('ok' => false, 'message' => 'Pegawai belum dipilih.')); }
        $del = self::kolomAda($db, 'po_tim_pelaksana', 'deleted_at');
        try {
            $u = $db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ? AND status = 1 LIMIT 1", array(1 => $uid));
            if (empty($u)) { return array(422, array('ok' => false, 'message' => 'Pegawai tidak ditemukan atau tidak aktif.')); }
            $nama = (string) $u[0]['nama_user'];
            $ada = $db->exec("SELECT id, aktif FROM po_tim_pelaksana WHERE id_user = ? AND layanan = ?" . ($del ? ' AND deleted_at IS NULL' : '') . " LIMIT 1", array(1 => $uid, 2 => $layanan));
            if (!empty($ada)) {
                if ((int) $ada[0]['aktif'] !== 1) {   // sudah pernah tercatat tapi nonaktif: dipakai lagi = diaktifkan kembali
                    $set = 'aktif = 1' . (self::kolomAda($db, 'po_tim_pelaksana', 'updated_at') ? ', updated_at = NOW()' : '') . (self::kolomAda($db, 'po_tim_pelaksana', 'nonaktif_oleh') ? ', nonaktif_oleh = NULL' : '');
                    $db->exec("UPDATE po_tim_pelaksana SET " . $set . " WHERE id = ?", array(1 => (int) $ada[0]['id']));
                    return array(200, array('ok' => true, 'nama' => $nama, 'dibuat' => false, 'diaktifkan' => true));
                }
                return array(200, array('ok' => true, 'nama' => $nama, 'dibuat' => false));
            }
            $kol = 'id_user, layanan, id_jabatan, aktif, created_by'; $isi = '?, ?, 0, 1, ?'; $par = array(1 => $uid, 2 => $layanan, 3 => (int) $oleh);
            if (self::kolomAda($db, 'po_tim_pelaksana', 'sumber')) { $kol .= ', sumber'; $isi .= ", 'manual'"; }
            $db->exec("INSERT INTO po_tim_pelaksana (" . $kol . ") VALUES (" . $isi . ")", $par);
        } catch (\Throwable $e) {
            error_log('[PO ' . $layanan . '] masterTimTambah: ' . $e->getMessage());
            return array(500, array('ok' => false, 'message' => 'Belum bisa dicatat ke Master Tim Pelaksana.'));
        }
        return array(200, array('ok' => true, 'nama' => $nama, 'dibuat' => true));
    }

    public static function jabatanTambah($db, $layanan, $nama) {
        if (!self::sah($layanan)) { return array(422, array('ok' => false, 'message' => 'Layanan tidak dikenal.')); }
        $nama = trim(preg_replace('/\s+/', ' ', (string) $nama));
        $nama = function_exists('mb_substr') ? mb_substr($nama, 0, 80) : substr($nama, 0, 80);
        if ($nama === '') { return array(422, array('ok' => false, 'message' => 'Nama jabatan kosong.')); }
        $del = self::kolomAda($db, 'po_jabatan_pelaksana', 'deleted_at');
        try {
            $ada = $db->exec("SELECT id, nama, aktif FROM po_jabatan_pelaksana WHERE layanan = ? AND LOWER(nama) = LOWER(?)" . ($del ? ' AND deleted_at IS NULL' : '') . " LIMIT 1", array(1 => $layanan, 2 => $nama));
            if (!empty($ada)) {
                if ((int) $ada[0]['aktif'] !== 1) {
                    $db->exec("UPDATE po_jabatan_pelaksana SET aktif = 1" . (self::kolomAda($db, 'po_jabatan_pelaksana', 'updated_at') ? ', updated_at = NOW()' : '') . " WHERE id = ?", array(1 => (int) $ada[0]['id']));
                    return array(200, array('ok' => true, 'nama' => (string) $ada[0]['nama'], 'dibuat' => false, 'diaktifkan' => true));
                }
                return array(200, array('ok' => true, 'nama' => (string) $ada[0]['nama'], 'dibuat' => false));
            }
            $db->exec("INSERT INTO po_jabatan_pelaksana (layanan, nama, aktif) VALUES (?, ?, 1)", array(1 => $layanan, 2 => $nama));
        } catch (\Throwable $e) {
            error_log('[PO ' . $layanan . '] masterJabatanTambah: ' . $e->getMessage());
            return array(500, array('ok' => false, 'message' => 'Belum bisa dicatat ke Master Jabatan Pelaksana.'));
        }
        return array(200, array('ok' => true, 'nama' => $nama, 'dibuat' => true));
    }
}
