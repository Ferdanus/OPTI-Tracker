<?php
namespace petunjuk_operasional;

/**
 * PoPenandatanganController -- daftar pejabat penandatangan untuk dokumen Petunjuk Operasional (semua jenis PO).
 *
 * GET /petunjuk-operasional/penandatangan  -> JSON {ok, data:[{id, nama, nip, jabatan, baris, kategori, k}], ketua:[nama, ...]}
 *   ?layanan=selulosa|lingkungan  -> 'ketua' = nama Ketua Tim layanan itu (tanpa parameter: layanan user yang login)
 *   ?ketua_saja=1                 -> hanya 'ketua' (tanpa 'data')
 * Sumber: master penandatangan (mst_penandatangan_lhu, database sekretariat) yang sama dengan Surat Penawaran.
 * Dipakai komponen pilihan di app/views/petunjuk_operasional/_penandatangan.html.
 *
 * Kompatibel PHP 7.2.
 */
class PoPenandatanganController extends \Controller {

    public function daftar($f3) {
        $this->requireAuth();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $layanan = strtolower(trim((string) $f3->get('GET.layanan')));
            if (!in_array($layanan, array('selulosa', 'lingkungan', 'kalibrasi', 'inspeksi', 'pengujian', 'profisiensi'), true)) {
                $layanan = strtolower((string) $this->getUserLayanan());
            }
            $out = array('ok' => true, 'layanan' => $layanan, 'ketua' => $this->namaKetuaTim($layanan));
            if (!$f3->get('GET.ketua_saja')) {
                $out['data'] = \PoTtd::daftarMaster($this->dbSekretariat ?: $this->db);
            }
            echo json_encode($out, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['ok' => false, 'message' => 'Daftar penandatangan tidak bisa dimuat.'], JSON_UNESCAPED_UNICODE);
        }
    }

    /** Nama Ketua Tim aktif untuk satu layanan (opti_user_map). Layanan khusus didahulukan; 'semua' hanya bila tidak ada. */
    protected function namaKetuaTim($layanan) {
        // layanan non-OPTI ditulis bermacam-macam (pendampingan / pendampingan_teknis, profisiensi / uji_profesiensi): samakan dulu lewat PoPeranKatim
        $slug = \petunjuk_operasional\PoPeranKatim::normal($layanan);
        if ($slug === 'pendampingan_teknis') {
            return $this->namaKetuaPendampingan();
        }
        if ($slug === 'uji_profesiensi') {
            // Ketua Tim Uji Profisiensi sendiri; selama belum ada, yang memegangnya sementara (PoPeranKatim::PEMEGANG_SEMENTARA, mis. Ketua Tim Pengujian).
            // Begitu UP punya Ketua Tim sendiri di Data Pengguna, otomatis dia yang tampil dan Ketua Tim Pengujian tidak ikut.
            $own = $this->namaKetuaSpesifik(array('uji_profesiensi', 'profisiensi', 'profesiensi', 'uji_profisiensi'));
            if ($own) { return $own; }
            $sumber = \petunjuk_operasional\PoPeranKatim::sumberSementara($this->db, 'uji_profesiensi');
            if ($sumber === 'pengujian') {
                $pg = $this->namaKetuaSpesifik(array('pengujian'));
                return $pg ? $pg : $this->namaKetuaPengujian();
            }
            return array();
        }
        if ($slug === 'pengujian') {
            $pg = $this->namaKetuaSpesifik(array('pengujian'));
            if ($pg) { return $pg; }
        }
        if ($layanan === 'kalibrasi') {
            return $this->namaKetuaKalibrasi();
        }
        if ($layanan === 'pengujian') {
            return $this->namaKetuaPengujian();
        }
        if ($layanan === 'Pendampingan_teknis') {
            return $this->namaKetuaPendampingan();
        }
        if ($layanan === 'sertifikasi') {
            return $this->namaKetuaSertifikasi();
        }
        if ($layanan === 'inspeksi') {
            return $this->namaKetuaInspeksi();
        }
        if ($layanan === 'uji_profisiensi') {
            return $this->namaKetuaUjiProfisiensi();
        }
        if ($layanan === 'konsultansi') {
            return $this->namaKetuaKonsultansi();
        }
        if (!in_array($layanan, array('selulosa', 'lingkungan'), true)) {
            return array();
        }
        $nama = array();
        foreach (array($layanan, 'semua') as $jl) {
            try {
                $rows = $this->db->exec(
                    "SELECT DISTINCT u.nama_user FROM opti_user_map m
                       JOIN tb_arsipuser u ON u.id_user = m.id_user
                      WHERE m.role = 'ketua_tim' AND m.is_active = 1 AND m.status_tampil = 'show'
                        AND m.jenis_layanan = ? AND (u.status = 1 OR u.status = '1' OR u.status = 'aktif')",
                    array(1 => $jl)
                );
                foreach ($rows as $r) {
                    $n = trim((string) $r['nama_user']);
                    if ($n !== '') { $nama[] = $n; }
                }
            } catch (\Throwable $e) {
                error_log('[PoPenandatangan] ketua tim: ' . $e->getMessage());
            }
            if ($nama) { break; }
        }
        return $nama;
    }

    /** Nama Ketua Tim aktif yang tercatat khusus untuk layanan ini (role ketua_tim_x / katim_x, atau ketua_tim + jenis_layanan x). Tanpa aturan jabatan struktural, jadi tidak ikut Ketua Tim layanan lain. */
    protected function namaKetuaSpesifik(array $varian) {
        $nama = array();
        try {
            $akun = array();
            foreach ($varian as $v) { $akun[] = 'ketua_tim_' . $v; $akun[] = 'katim_' . $v; }
            $p = array(); $i = 1;
            $likes = array();
            foreach ($akun as $a) { $likes[] = 'u.si_opti LIKE ?'; $p[$i++] = '%' . $a . '%'; }
            $inAkun = implode(',', array_fill(0, count($akun), '?'));
            foreach ($akun as $a) { $p[$i++] = $a; }
            $inLay = implode(',', array_fill(0, count($varian), '?'));
            foreach ($varian as $v) { $p[$i++] = $v; }
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (" . implode(' OR ', $likes) . "
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ($inAkun) OR (m.role = 'ketua_tim' AND m.jenis_layanan IN ($inLay)))))",
                $p
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim spesifik: ' . $e->getMessage());
        }
        return $nama;
    }

    /** Nama Ketua Tim Kalibrasi aktif: jabatan struktural 150, si_opti ketua_tim_kalibrasi, atau role aktif di opti_user_map. */
    protected function namaKetuaKalibrasi() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.id_struktural_tim = 150
                         OR u.si_opti LIKE '%ketua_tim_kalibrasi%' OR u.si_opti LIKE '%katim_kalibrasi%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_kalibrasi', 'katim_kalibrasi')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'kalibrasi'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim kalibrasi: ' . $e->getMessage());
        }
        return $nama;
    }

    protected function namaKetuaPendampingan() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.id_struktural_tim = 150
                         OR u.si_opti LIKE '%ketua_tim_pendampingan%' OR u.si_opti LIKE '%katim_pendampingan%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_pendampingan', 'katim_pendampingan')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'pendampingan'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim pendampingan: ' . $e->getMessage());
        }
        return $nama;
    }

    protected function namaKetuaPengujian() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.id_struktural_tim = 150
                         OR u.si_opti LIKE '%ketua_tim_pengujian%' OR u.si_opti LIKE '%katim_pengujian%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_pengujian', 'katim_pengujian')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'pengujian'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim pengujian: ' . $e->getMessage());
        }
        return $nama;
    }

    protected function namaKetuaSertifikasi() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.id_struktural_tim = 150
                         OR u.si_opti LIKE '%ketua_tim_sertifikasi%' OR u.si_opti LIKE '%katim_sertifikasi%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_sertifikasi', 'katim_sertifikasi')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'sertifikasi'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim sertifikasi: ' . $e->getMessage());
        }
        return $nama;
    }

    protected function namaKetuaInspeksi() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.si_opti LIKE '%ketua_tim_inspeksi%' OR u.si_opti LIKE '%katim_inspeksi%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_inspeksi', 'katim_inspeksi')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'inspeksi'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim inspeksi: ' . $e->getMessage());
        }
        return $nama;
    }

    protected function namaKetuaUjiProfisiensi() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.id_struktural_tim = 150
                         OR u.si_opti LIKE '%ketua_tim_profisiensi%' OR u.si_opti LIKE '%katim_profisiensi%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_profisiensi', 'katim_profisiensi')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'profisiensi'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim profisiensi: ' . $e->getMessage());
        }
        return $nama;
    }

    protected function namaKetuaKonsultansi() {
        $nama = array();
        try {
            $rows = $this->db->exec(
                "SELECT DISTINCT u.nama_user FROM tb_arsipuser u
                  WHERE (u.status = 1 OR u.status = '1' OR u.status = 'aktif')
                    AND (u.id_struktural_tim = 150
                         OR u.si_opti LIKE '%ketua_tim_konsultansi%' OR u.si_opti LIKE '%katim_konsultansi%'
                         OR u.id_user IN (SELECT m.id_user FROM opti_user_map m
                                           WHERE m.is_active = 1 AND m.status_tampil = 'show'
                                             AND (m.role IN ('ketua_tim_konsultansi', 'katim_konsultansi')
                                                  OR (m.role = 'ketua_tim' AND m.jenis_layanan = 'konsultansi'))))"
            );
            foreach ($rows as $r) {
                $n = trim((string) $r['nama_user']);
                if ($n !== '') { $nama[] = $n; }
            }
        } catch (\Throwable $e) {
            error_log('[PoPenandatangan] ketua tim konsultansi: ' . $e->getMessage());
        }
        return $nama;
    }
}
