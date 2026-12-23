<?php
/**
 * MapKendaliController
 *
 * Map Kendali (form F.PJT-12-03/1) sebagai kartu di tab Berkas pada slide Lihat PO. Isinya hanya dua bagian:
 *   Petunjuk Operasional : 1. Pengaju PO / Ketua Tim   2. Tim Mitra Industri   3. PPK BLU   4. Ka. Balai Besar
 *   Distribusi           : Bag. TU
 * Tiap baris punya Verifikasi (tanggal otomatis dari sistem) dan Validasi (diklik oleh orang yang memegang baris itu).
 * Validasi HANYA catatan (tanggal + nama), tidak menahan alur PO.
 *
 *   GET  /po-map-kendali/@id          JSON data Map Kendali satu PO (baris, tanggal, siapa yang boleh menekan Validasi)
 *   POST /po-map-kendali/@id/validasi tahap + tanggal (Y-m-d)
 *   POST /po-map-kendali/@id/batal    tahap
 *   POST /po-map-kendali/@id/ket      tahap + teks (keterangan per baris, tampil di kolom Ket cetakan; teks kosong = hapus)
 *
 * Tabel po_map_validasi dan po_map_ket dibuat manual lewat SQL. Kalau belum ada, data tetap tampil, tombol Validasi / isian Ket mati.
 * Baris Ka. Balai Besar hanya tampil di layar bila PO melewati Kepala Balai (superadmin selalu melihatnya); di cetakan selalu ada.
 * Bag. TU tidak punya akun: hanya superadmin yang bisa memvalidasinya, selain itu diisi tangan di cetakan.
 * Superadmin boleh memvalidasi semua baris kapan saja (juga sebelum verifikasinya terisi).
 * Kompatibel PHP 7.2.
 */
class MapKendaliController extends Controller {

    const TAHAP = ['pengaju', 'mitra', 'ppk', 'kabalai', 'tu'];
    const KODE_DEFAULT = 'F.PJT-12-03/1';   // kode formulir di pojok kanan atas; superadmin boleh mengubahnya per PO (disimpan di po_map_ket, tahap 'kode')

    protected function keluar($data, $status = 200) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    protected function wajibLogin() {
        if (!$this->isLoggedIn()) { $this->keluar(['ok' => false, 'pesan' => 'Silakan login lagi.'], 401); }
    }

    protected function tabelAda() {
        try { $r = $this->db->exec("SHOW TABLES LIKE 'po_map_validasi'"); return !empty($r); } catch (\Throwable $e) { return false; }
    }

    protected function tabelKetAda() {
        try { $r = $this->db->exec("SHOW TABLES LIKE 'po_map_ket'"); return !empty($r); } catch (\Throwable $e) { return false; }
    }

    protected static function tgl($v) {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d', strtotime($v)) : '';
    }

    protected function ambilPo($id) {
        try {
            $r = $this->db->exec(
                "SELECT p.*, o.jenis_layanan_opti AS ord_layanan, o.judul_kegiatan AS ord_judul FROM po_kegiatan p LEFT JOIN opti_order o ON o.id = p.order_id WHERE p.id = ? LIMIT 1",
                [1 => (int) $id]
            );
            return !empty($r) ? $r[0] : null;
        } catch (\Throwable $e) {
            try {
                $r = $this->db->exec("SELECT p.* FROM po_kegiatan p WHERE p.id = ? LIMIT 1", [1 => (int) $id]);
                return !empty($r) ? $r[0] : null;
            } catch (\Throwable $e2) { return null; }
        }
    }

    protected function namaUser(array $ids) {
        $bersih = [];
        foreach ($ids as $i) { $n = (int) $i; if ($n > 0) { $bersih[$n] = true; } }
        if (empty($bersih) || !$this->dbSekretariat) { return []; }
        $ids = array_keys($bersih);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $peta = [];
        try {
            $rows = $this->dbSekretariat->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user IN ({$ph})", array_combine(range(1, count($ids)), $ids));
            foreach ($rows as $r) { $peta[(int) $r['id_user']] = $r['nama_user']; }
        } catch (\Throwable $e) {}
        return $peta;
    }

    /** Apakah akun yang sedang login memegang baris $tahap pada PO ini? (superadmin selalu boleh) */
    protected function memegang($tahap, $po) {
        if ($this->isSuperadmin()) { return true; }
        switch ($tahap) {
            case 'pengaju':
                $uid = (int) $this->getUserId();
                return ($uid > 0 && (int) ($po['created_by'] ?? 0) === $uid) || $this->isKetuaTim();
            case 'mitra':
                return $this->isTimMitra();
            case 'ppk':
                return in_array($this->getUserRole(), \PoRevisiPpkController::ROLE_PPK, true);
            case 'kabalai':
                return $this->isKepalaBalai();
            case 'tu':
                return false;   // tidak ada akun Bag. TU; hanya superadmin (sudah dicek di atas)
        }
        return false;
    }

    /** Susunan Map Kendali satu PO. */
    protected function susun($po) {
        $id = (int) $po['id'];
        $adaTabel = $this->tabelAda();
        $val = [];
        if ($adaTabel) {
            try {
                foreach ($this->db->exec("SELECT tahap, tanggal, oleh_id, oleh_nama FROM po_map_validasi WHERE po_id = ?", [1 => $id]) as $r) { $val[$r['tahap']] = $r; }
            } catch (\Throwable $e) { $adaTabel = false; }
        }
        $adaKet = $this->tabelKetAda();
        $ket = [];
        if ($adaKet) {
            try {
                foreach ($this->db->exec("SELECT tahap, teks FROM po_map_ket WHERE po_id = ?", [1 => $id]) as $r) { $ket[$r['tahap']] = (string) $r['teks']; }
            } catch (\Throwable $e) { $adaKet = false; }
        }
        $reviewAt = self::tgl($po['reviewed_at'] ?? '');
        if ($reviewAt === '' && (string) ($po['status_review'] ?? '') === 'disetujui') { $reviewAt = self::tgl($po['dikirim_at'] ?? ''); }
        $ppkAt = self::tgl($po['ppk_validasi_at'] ?? '');
        if ($ppkAt === '') { $ppkAt = self::tgl($po['validasi_keuangan_at'] ?? ''); }
        $kabAt = self::tgl($po['kabalai_validasi_at'] ?? '');
        $ver = [
            'pengaju' => [$reviewAt, (int) ($po['reviewed_by'] ?? 0)],
            'mitra'   => [self::tgl($po['tervalidasi_mitra_at'] ?? ''), (int) ($po['tervalidasi_mitra_by'] ?? 0)],
            'ppk'     => [$ppkAt, (int) ($po['ppk_validasi_by'] ?? ($po['validasi_keuangan_by'] ?? 0))],
            'kabalai' => [$kabAt, (int) ($po['kabalai_validasi_by'] ?? 0)],
            'tu'      => ['', 0],
        ];
        $peta = $this->namaUser(array_map(function ($v) { return $v[1]; }, array_values($ver)));
        $lewatKabalai = $kabAt !== '' || (string) ($po['ppk_status'] ?? '') === 'kabalai';
        if (!$lewatKabalai) {
            try { $lewatKabalai = class_exists('PenggunaController') && \PenggunaController::verifikasiKabalaiBerlaku($this->db); } catch (\Throwable $e) {}
        }
        $label = ['pengaju' => 'Pengaju PO / Ketua Tim', 'mitra' => 'Tim Mitra Industri', 'ppk' => 'PPK BLU', 'kabalai' => 'Ka. Balai Besar', 'tu' => 'Bag. TU'];
        $baris = [];
        foreach (self::TAHAP as $k) {
            $v = $ver[$k];
            $x = ['k' => $k, 'label' => $label[$k], 'ver' => null, 'val' => null, 'bisa' => false, 'tampil' => ($k !== 'kabalai' || $lewatKabalai || $this->isSuperadmin())];
            if ($v[0] !== '') { $x['ver'] = ['d' => $v[0], 'o' => isset($peta[$v[1]]) ? (string) $peta[$v[1]] : '']; }
            if (isset($val[$k])) { $x['val'] = ['d' => self::tgl($val[$k]['tanggal']), 'o' => (string) $val[$k]['oleh_nama']]; }
            $x['bisa'] = $adaTabel && $x['val'] === null && ($this->isSuperadmin() || ($x['ver'] !== null && $this->memegang($k, $po)));
            $x['ket'] = isset($ket[$k]) ? $ket[$k] : '';
            $x['bisa_ket'] = $adaKet && $this->memegang($k, $po);
            // akun ini sebenarnya boleh, tapi tabelnya belum dibuat: tombol tampil abu-abu dan memberi tahu penyebabnya saat diklik
            $x['mati'] = !$adaTabel && $x['val'] === null && ($this->isSuperadmin() || ($x['ver'] !== null && $this->memegang($k, $po)));
            $x['mati_ket'] = !$adaKet && $this->memegang($k, $po);
            $x['bisa_batal'] = $adaTabel && $x['val'] !== null && $this->memegang($k, $po);
            $baris[] = $x;
        }
        $lay = strtolower(trim((string) ($po['layanan'] ?? '')));
        if ($lay === '' || $lay === 'opti') { $lay = strtolower(trim((string) ($po['ord_layanan'] ?? ''))); }
        $disiapkan = ($lay === '' || in_array($lay, ['lingkungan', 'selulosa'], true)) ? ('Tim Kerja OPTI' . ($lay !== '' ? ' ' . ucfirst($lay) : '')) : ('Tim Kerja ' . ucwords(str_replace('_', ' ', $lay)));
        return [
            'ok' => true, 'id' => $id, 'nomor' => (string) ($po['nomor_po'] ?? ''), 'judul' => (string) (trim((string) ($po['judul_kegiatan'] ?? '')) !== '' ? $po['judul_kegiatan'] : ($po['ord_judul'] ?? ($po['judul'] ?? ''))),
            'disiapkan' => $disiapkan, 'tabel' => $adaTabel, 'tabel_ket' => $adaKet, 'baris' => $baris,
            'kode' => (isset($ket['kode']) && $ket['kode'] !== '') ? $ket['kode'] : self::KODE_DEFAULT, 'kode_default' => self::KODE_DEFAULT, 'bisa_kode' => $this->isSuperadmin(),
        ];
    }

    /** GET /po-map-kendali/@id */
    public function data($f3, $params) {
        $this->wajibLogin();
        $po = $this->ambilPo((int) $params['id']);
        if (!$po) { $this->keluar(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); }
        $this->keluar($this->susun($po));
    }

    protected function tahapDariPost() {
        $t = (string) $this->f3->get('POST.tahap');
        if (!in_array($t, self::TAHAP, true)) { $this->keluar(['ok' => false, 'pesan' => 'Tahap tidak dikenal.'], 422); }
        return $t;
    }

    /** POST /po-map-kendali/@id/validasi */
    public function validasi($f3, $params) {
        $this->wajibLogin();
        $po = $this->ambilPo((int) $params['id']);
        if (!$po) { $this->keluar(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); }
        if (!$this->tabelAda()) { $this->keluar(['ok' => false, 'pesan' => 'Tabel po_map_validasi belum dibuat di database.'], 500); }
        $t = $this->tahapDariPost();
        $data = $this->susun($po);
        $baris = null;
        foreach ($data['baris'] as $b) { if ($b['k'] === $t) { $baris = $b; } }
        if (!$baris || !$baris['bisa']) { $this->keluar(['ok' => false, 'pesan' => 'Baris ini belum bisa divalidasi oleh akun Anda.'], 403); }
        $tgl = (string) $f3->get('POST.tanggal');
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl) ? strtotime($tgl) : false;
        if (!$ts) { $this->keluar(['ok' => false, 'pesan' => 'Tanggal tidak valid.'], 422); }
        if ($tgl > date('Y-m-d')) { $this->keluar(['ok' => false, 'pesan' => 'Tanggal validasi tidak boleh lebih dari hari ini.'], 422); }
        if ($baris['ver'] !== null && $tgl < $baris['ver']['d']) { $this->keluar(['ok' => false, 'pesan' => 'Tanggal validasi tidak boleh lebih awal dari tanggal verifikasi.'], 422); }
        $nama = (string) ($_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? ''));
        try {
            $this->db->exec(
                "INSERT INTO po_map_validasi (po_id, tahap, tanggal, oleh_id, oleh_nama, dibuat_at) VALUES (?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE tanggal = VALUES(tanggal), oleh_id = VALUES(oleh_id), oleh_nama = VALUES(oleh_nama), dibuat_at = NOW()",
                [1 => (int) $po['id'], 2 => $t, 3 => $tgl, 4 => (int) $this->getUserId(), 5 => $nama]
            );
        } catch (\Throwable $e) { $this->keluar(['ok' => false, 'pesan' => 'Gagal menyimpan validasi.'], 500); }
        $this->keluar($this->susun($po));
    }

    /** POST /po-map-kendali/@id/ket */
    public function ket($f3, $params) {
        $this->wajibLogin();
        $po = $this->ambilPo((int) $params['id']);
        if (!$po) { $this->keluar(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); }
        if (!$this->tabelKetAda()) { $this->keluar(['ok' => false, 'pesan' => 'Tabel po_map_ket belum dibuat di database.'], 500); }
        $kode = ((string) $f3->get('POST.tahap') === 'kode');
        $t = $kode ? 'kode' : $this->tahapDariPost();
        if ($kode ? !$this->isSuperadmin() : !$this->memegang($t, $po)) { $this->keluar(['ok' => false, 'pesan' => $kode ? 'Hanya superadmin yang bisa mengubah kode formulir.' : 'Hanya pemegang baris ini yang bisa mengisi keterangan.'], 403); }
        $maks = $kode ? 30 : 200;
        $teks = trim(preg_replace('/\s+/u', ' ', (string) $f3->get('POST.teks')));
        if (function_exists('mb_substr')) { $teks = mb_substr($teks, 0, $maks, 'UTF-8'); } else { $teks = substr($teks, 0, $maks); }
        try {
            if ($teks === '') {
                $this->db->exec("DELETE FROM po_map_ket WHERE po_id = ? AND tahap = ?", [1 => (int) $po['id'], 2 => $t]);
            } else {
                $nama = (string) ($_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? ''));
                $this->db->exec(
                    "INSERT INTO po_map_ket (po_id, tahap, teks, oleh_id, oleh_nama, diubah_at) VALUES (?, ?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE teks = VALUES(teks), oleh_id = VALUES(oleh_id), oleh_nama = VALUES(oleh_nama), diubah_at = NOW()",
                    [1 => (int) $po['id'], 2 => $t, 3 => $teks, 4 => (int) $this->getUserId(), 5 => $nama]
                );
            }
        } catch (\Throwable $e) { $this->keluar(['ok' => false, 'pesan' => 'Gagal menyimpan keterangan.'], 500); }
        $this->keluar($this->susun($po));
    }

    /** POST /po-map-kendali/@id/batal */
    public function batal($f3, $params) {
        $this->wajibLogin();
        $po = $this->ambilPo((int) $params['id']);
        if (!$po) { $this->keluar(['ok' => false, 'pesan' => 'PO tidak ditemukan.'], 404); }
        if (!$this->tabelAda()) { $this->keluar(['ok' => false, 'pesan' => 'Tabel po_map_validasi belum dibuat di database.'], 500); }
        $t = $this->tahapDariPost();
        if (!$this->memegang($t, $po)) { $this->keluar(['ok' => false, 'pesan' => 'Hanya pemegang baris ini yang bisa membatalkan.'], 403); }
        try { $this->db->exec("DELETE FROM po_map_validasi WHERE po_id = ? AND tahap = ?", [1 => (int) $po['id'], 2 => $t]); }
        catch (\Throwable $e) { $this->keluar(['ok' => false, 'pesan' => 'Gagal membatalkan.'], 500); }
        $this->keluar($this->susun($po));
    }
}
