<?php
namespace petunjuk_operasional;

/**
 * PoDaftarPendampingan -- Daftar PO layanan Pendampingan Teknis (tab status umum). Berkas ini milik layanan Pendampingan Teknis saja.
 * Kompatibel PHP 7.2.
 */
class PoDaftarPendampingan extends PoDaftarUmum {
    public function slug() { return 'pendampingan_teknis'; }

    protected function peranAlur(array $c) {
        $role = (string) (isset($c['role']) ? $c['role'] : '');
        if ($role === 'superadmin') { return 'superadmin'; }
        if ($role === 'ketua_tim') { return 'katim'; }
        if ($role === 'tim_kerja_pendampingan') { return 'tim'; }
        return '';
    }

    /**
     * Kondisi PO Pendampingan Teknis yang menunggu tindakan.
     */
    public static function kondisiPerlu($peran, $uid = 0) {

        $dasar = "p.layanan = 'pendampingan_teknis'
            AND p.status IN ('terkirim', 'disetujui_mitra')
            AND p.validasi_keuangan_at IS NULL";

        $katim = "(
            COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')
            OR (
                p.status = 'disetujui_mitra'
                AND p.status_review = 'disetujui'
                AND p.ppk_status = 'minta'
            )
            OR (
                p.status_review = 'perlu_revisi'
                AND p.minta_dari = 'ppk'
                AND p.ppk_status = 'katim_kerja'
            )
        )";

        $tim = "(
            COALESCE(p.status_review, '') = 'perlu_revisi'
            AND NOT (
                COALESCE(p.minta_dari, '') = 'ppk'
                AND COALESCE(p.ppk_status, '') = 'katim_kerja'
            )
        )";

        if ($peran === 'katim') {
            return $dasar . ' AND ' . $katim;
        }

        if ($peran === 'tim') {
            return $dasar . ' AND ' . $tim
                . ((int) $uid > 0
                    ? ' AND COALESCE(p.created_by, 0) IN (0, ' . (int) $uid . ')'
                    : '');
        }

        $mitra = "(
            p.status = 'terkirim'
            AND p.status_review = 'disetujui'
            AND p.tervalidasi_mitra_at IS NULL
        )";

        $ppk = "(
            p.status = 'disetujui_mitra'
            AND p.status_review = 'disetujui'
            AND COALESCE(p.ppk_status, '') = ''
        )";

        $kabalai = "(
            p.status = 'disetujui_mitra'
            AND p.status_review = 'disetujui'
            AND p.ppk_status = 'kabalai'
        )";

        return $dasar . ' AND (
            ' . $katim . '
            OR ' . $tim . '
            OR ' . $mitra . '
            OR ' . $ppk . '
            OR ' . $kabalai . '
        )';
    }

    /**
     * Mengambil ID PO yang menunggu tindakan.
     */
    protected function idPerlu($peran) {

        $ids = [];

        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);

            $uidSaya = $peran === 'tim'
                ? (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0)
                : 0;

            foreach (
                $this->db->exec(
                    'SELECT p.id FROM po_kegiatan p WHERE '
                    . self::kondisiPerlu($peran, $uidSaya)
                ) as $x
            ) {
                $ids[(int) $x['id']] = true;
            }

        } catch (\Throwable $e) {
            error_log(
                '[PO Pendampingan] gagal membaca antrean alur: '
                . $e->getMessage()
            );
        }

        return $ids;
    }

    /**
     * Kolom Status PO mengikuti alur persetujuan (Review Ketua Tim / Perlu Revisi / Verifikasi Tim Mitra / Verifikasi PPK BLU / ...).
     * Hanya baris Pendampingan Teknis yang diubah.
     */
    protected function labelAlur(array $daftar) {
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'pendampingan_teknis' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0 && (string) (isset($b['po_status']) ? $b['po_status'] : (isset($b['status']) ? $b['status'] : '')) !== 'draft') { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $raw = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            foreach ($this->db->exec('SELECT * FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) { $raw[(int) $x['id']] = $x; }
        } catch (\Throwable $e) { error_log('[PO Pendampingan] gagal membaca status alur: ' . $e->getMessage()); return $daftar; }
        $peta = [
            'katim' => ['Review Ketua Tim', 'blue'], 'perlu_revisi' => ['Perlu Revisi PO', 'rose'], 'ppk_minta' => ['Revisi PPK BLU', 'rose'],
            'mitra' => ['Verifikasi Tim Mitra', 'blue'], 'ppk' => ['Verifikasi PPK BLU', 'blue'], 'kabalai' => ['Verifikasi Kepala Balai', 'blue'], 'aktif' => ['PO Aktif', 'emerald'],
        ];
        foreach ($daftar as $i => $b) {
            $pid = (int) (isset($b['po_id']) ? $b['po_id'] : 0);
            if (!isset($raw[$pid])) { continue; }
            $po = $raw[$pid];
            $k = \petunjuk_operasional\PoAlurLayananController::keadaan($po);
            if (!isset($peta[$k])) { continue; }
            $lbl = $peta[$k];
            if ($k === 'katim' && (string) ($po['status_review'] ?? '') === 'direvisi') { $lbl = ['Review Revisi PO', 'rose']; }
            if ($k === 'perlu_revisi' && (string) ($po['minta_dari'] ?? '') === 'ppk') { $lbl = ['Revisi PPK BLU', 'rose']; }
            $daftar[$i]['status_po'] = $lbl[0];
            $daftar[$i]['status_po_kelas'] = $lbl[1];
            // Tab Sedang Berjalan / Semua: kolom Status Alur dan Keterangan dihitung PoKegiatanController dari posisi_teks; tanpa ini PO Pendampingan selalu tertulis "Review Ketua Tim"
            $sr = (string) ($po['status_review'] ?? ''); $md = (string) ($po['minta_dari'] ?? '');
            $posTeks = ['katim' => 'Review Ketua Tim', 'perlu_revisi' => 'Perlu revisi PO', 'ppk_minta' => 'PPK BLU meminta revisi', 'mitra' => 'Verifikasi Tim Mitra', 'ppk' => 'Verifikasi PPK BLU', 'kabalai' => 'Verifikasi Kepala Balai'];
            $posPemegang = ['katim' => 'Ketua Tim', 'perlu_revisi' => (\petunjuk_operasional\PoAlurLayananController::katimMengerjakan($po) ? 'Ketua Tim' : 'Tim Kerja'), 'ppk_minta' => 'Ketua Tim', 'mitra' => 'Tim Mitra', 'ppk' => 'PPK BLU', 'kabalai' => 'Kepala Balai'];
            if (isset($posTeks[$k])) {
                $teksPos = $posTeks[$k];
                if ($k === 'katim' && $sr === 'direvisi') { $teksPos = 'Revisi menunggu review'; }
                if ($k === 'perlu_revisi' && $md === 'ppk') { $teksPos = 'Revisi PPK BLU dikerjakan'; }
                if ($k === 'perlu_revisi' && $md === 'kabalai') { $teksPos = 'Revisi Kepala Balai dikerjakan'; }
                $daftar[$i]['posisi_teks'] = $teksPos;
                $daftar[$i]['posisi_pemegang'] = $posPemegang[$k];
            }
        }
        return $daftar;
    }

    /** Kolom Status PO / Posisi PO baris Pendampingan Teknis mengikuti alur persetujuan. */
    protected function petakanBarisDaftar(array $rows, $noAwal, array $semuaLayanan, $f3) {
        return $this->labelAlur(parent::petakanBarisDaftar($rows, $noAwal, $semuaLayanan, $f3));
    }

    /**
     * Menyesuaikan daftar PO dengan antrean alur persetujuan.
     */
    public function ambil(array $c) {

        $peran = $this->peranAlur($c);
        // draf hanya terlihat oleh pembuatnya (Tim PO dan Ketua Tim Pendampingan); Superadmin tetap melihat semua
        $this->batasiDrafPembuat = ($peran === 'superadmin' || (isset($c['role']) && $c['role'] === 'superadmin'))
            ? 0 : (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0);

        if ($peran === '') {
            return parent::ambil($c);
        }

        $ids = $this->idPerlu($peran);

        $layanan = $this->layananCari($c);
        $this->rentangPeriode = $c['rentang'];

        $gabung = [];
        $hDasar = null;

        foreach (['terkirim', 'disetujui_mitra'] as $stG) {

            $h2 = $this->ambilGabungan(
                $stG,
                $layanan,
                $c['q'],
                $c['tampilkanSemua'],
                $c['bulan'],
                $c['tahun'],
                500,
                $c['semuaPerTab'],
                $c['sembunyiDraft']
            );

            if ($hDasar === null) {
                $hDasar = $h2;
            }

            foreach ($h2['rows'] as $rr) {

                $pid = (int) (
                    isset($rr['po_id']) ? $rr['po_id'] : 0
                );

                if (isset($ids[$pid])) {
                    $gabung[$pid] = $rr;
                }
            }
        }

        if ((string) $c['tab'] === 'perlu') {

            $h = $hDasar;
            $h['rows'] = array_values($gabung);
            $h['total'] = count($gabung);

        } else {
            $h = parent::ambil($c);
        }

        $h['perlu_alur'] = count($gabung);
        $h['perlu_alur_semua'] = count($ids);

        return $h;
    }
}
