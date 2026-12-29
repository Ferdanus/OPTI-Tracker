<?php
namespace petunjuk_operasional;

/**
 * PoDaftarKalibrasi -- Daftar PO layanan Kalibrasi (tab status umum). Berkas ini milik layanan Kalibrasi saja.
 * Kompatibel PHP 7.2.
 */
class PoDaftarKalibrasi extends PoDaftarUmum {
    public function slug() { return 'kalibrasi'; }
        /* ================================================================
     * ALUR PERSETUJUAN (Ketua Tim -> Tim Mitra -> PPK BLU), mesin: PoAlurLayananController
     * Tab Perlu Tindakan: Ketua Tim = PO menunggu review / keputusannya; Tim Kerja Kalibrasi = PO yang diminta revisi (+ draf, ditambah controller).
     * Peran lain memakai aturan umum (PoDaftarUmum).
     * ================================================================ */

    /** 'katim' | 'tim' | 'superadmin' | '' untuk peran yang tidak punya tugas di alur ini. */
    protected function peranAlur(array $c) {
        $role = (string) (isset($c['role']) ? $c['role'] : '');
        if ($role === 'superadmin') { return 'superadmin'; }
        if ($role === 'ketua_tim') { return 'katim'; }
        if ($role === 'tim_kerja_kalibrasi') { return 'tim'; }
        return '';
    }

    /** Kondisi SQL (alias p) PO Kalibrasi yang menunggu tindakan peran itu. Sama dengan hitungan badge di Controller::notifikasi. */
    public static function kondisiPerlu($peran, $uid = 0) {
        $dasar = "p.layanan = 'kalibrasi' AND p.status IN ('terkirim', 'disetujui_mitra') AND p.validasi_keuangan_at IS NULL";
        $katim = "(COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')
                    OR (p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND p.ppk_status = 'minta')
                    OR (p.status_review = 'perlu_revisi' AND p.minta_dari = 'ppk' AND p.ppk_status = 'katim_kerja'))";
        $tim = "(COALESCE(p.status_review, '') = 'perlu_revisi' AND NOT (COALESCE(p.minta_dari, '') = 'ppk' AND COALESCE(p.ppk_status, '') = 'katim_kerja'))";
        if ($peran === 'katim') { return $dasar . ' AND ' . $katim; }
        // Tim Kerja: revisi hanya kembali ke yang MEMBUAT PO itu (PO lama tanpa pembuat tercatat tetap terlihat semua Tim Kerja)
        if ($peran === 'tim') { return $dasar . ' AND ' . $tim . ((int) $uid > 0 ? ' AND COALESCE(p.created_by, 0) IN (0, ' . (int) $uid . ')' : ''); }
        // Superadmin: semua yang menunggu siapa pun di alur, termasuk giliran Tim Mitra, PPK BLU dan Kepala Balai (sama seperti Daftar PO Pengujian)
        $mitra = "(p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)";
        $ppk = "(p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND COALESCE(p.ppk_status, '') = '')";
        $kabalai = "(p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND p.ppk_status = 'kabalai')";
        return $dasar . ' AND (' . $katim . ' OR ' . $tim . ' OR ' . $mitra . ' OR ' . $ppk . ' OR ' . $kabalai . ')';
    }

    /** id PO Kalibrasi yang menunggu tindakan peran itu (kosong bila kolom alur belum ada). */
    protected function idPerlu($peran) {
        $ids = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            $uidSaya = $peran === 'tim' ? (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0) : 0;
            foreach ($this->db->exec('SELECT p.id FROM po_kegiatan p WHERE ' . self::kondisiPerlu($peran, $uidSaya)) as $x) { $ids[(int) $x['id']] = true; }
        } catch (\Throwable $e) { error_log('[PO Kalibrasi] gagal membaca antrean alur: ' . $e->getMessage()); }
        return $ids;
    }

    /** id draf PO kalibrasi buatan pengguna ini (untuk Ketua Tim yang ikut menyusun PO). */
    protected function idDrafSaya() {
        $ids = [];
        $uid = (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0);
        if ($uid <= 0) { return $ids; }
        try {
            foreach ($this->db->exec("SELECT p.id FROM po_kegiatan p WHERE p.layanan = 'kalibrasi' AND COALESCE(p.status, 'draft') IN ('draft', '') AND COALESCE(p.created_by, 0) = " . $uid) as $x) { $ids[(int) $x['id']] = true; }
        } catch (\Throwable $e) { error_log('[PO] gagal membaca draf Ketua Tim: ' . $e->getMessage()); }
        return $ids;
    }

    public function ambil(array $c) {
        $peran = $this->peranAlur($c);
        if ($peran === '') { return parent::ambil($c); }
        $ids = $this->idPerlu($peran);
        $layanan = $this->layananCari($c);
        $this->rentangPeriode = $c['rentang'];
        // baris yang menunggu tindakan di periode yang sedang dipilih (status terkirim + disetujui_mitra, disaring lewat id di atas); batas 500 baris sama seperti penggabungan di controller
        $gabung = [];
        $hDasar = null;
        foreach (['terkirim', 'disetujui_mitra'] as $stG) {
            $h2 = $this->ambilGabungan($stG, $layanan, $c['q'], $c['tampilkanSemua'], $c['bulan'], $c['tahun'], 500, $c['semuaPerTab'], $c['sembunyiDraft']);
            if ($hDasar === null) { $hDasar = $h2; }
            foreach ($h2['rows'] as $rr) { if (isset($ids[(int) (isset($rr['po_id']) ? $rr['po_id'] : 0)])) { $gabung[(int) $rr['po_id']] = $rr; } }
        }
        // Ketua Tim ikut menyusun PO: draf buatannya sendiri tampil di Perlu Tindakan (tab Draft tidak dipakai tampilan Ketua Tim)
        if ($peran === 'katim') {
            $idDraf = $this->idDrafSaya();
            if ($idDraf) {
                $hDr = $this->ambilGabungan('draft', $layanan, $c['q'], $c['tampilkanSemua'], $c['bulan'], $c['tahun'], 500, $c['semuaPerTab'], false);
                foreach ($hDr['rows'] as $rr) { $pidD = (int) (isset($rr['po_id']) ? $rr['po_id'] : 0); if (isset($idDraf[$pidD])) { $gabung[$pidD] = $rr; } }
            }
        }
        if ((string) $c['tab'] === 'perlu') {
            $h = $hDasar;
            $h['rows'] = array_values($gabung);
            $h['total'] = count($gabung);
        } else {
            $h = parent::ambil($c);
        }
        $h['perlu_alur'] = count($gabung);          // angka tab Perlu Tindakan (ikut filter periode)
        $h['perlu_alur_semua'] = count($ids);       // angka tanpa filter periode
        return $h;
    }

    /**
     * Kolom Status PO mengikuti alur persetujuan (Review Ketua Tim / Perlu Revisi / Verifikasi Tim Mitra / Verifikasi PPK BLU / ...).
     * Hanya baris Kalibrasi yang diubah.
     */
    protected function labelAlur(array $daftar) {
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'kalibrasi' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0 && (string) (isset($b['po_status']) ? $b['po_status'] : (isset($b['status']) ? $b['status'] : '')) !== 'draft') { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $raw = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            foreach ($this->db->exec('SELECT * FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) { $raw[(int) $x['id']] = $x; }
        } catch (\Throwable $e) { error_log('[PO Kalibrasi] gagal membaca status alur: ' . $e->getMessage()); return $daftar; }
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
            // Tab Sedang Berjalan / Semua: kolom Status Alur dan Keterangan dihitung PoKegiatanController dari posisi_teks; tanpa ini PO Kalibrasi selalu tertulis "Review Ketua Tim"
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
            // Kolom Aksi disamakan dengan Daftar PO Pengujian: baris yang menunggu tindakan peran ini hanya satu tombol (Review / Verifikasi / Buka), tanpa klip; tanda biru bila belum dibuka
            $pemMap = ['katim' => 'katim', 'perlu_revisi' => (\petunjuk_operasional\PoAlurLayananController::katimMengerjakan($po) ? 'katim' : 'tim'), 'ppk_minta' => 'katim', 'mitra' => 'mitra', 'ppk' => 'ppk', 'kabalai' => 'kabalai'];
            $lblPanel = ['katim' => 'Review', 'perlu_revisi' => 'Buka', 'ppk_minta' => 'Review', 'mitra' => 'Verifikasi', 'ppk' => 'Verifikasi', 'kabalai' => 'Verifikasi'];
            $jejak = ['katim' => ($sr === 'direvisi' ? ['revisi_dibaca_at', ''] : ['reviewed_at', '']), 'perlu_revisi' => ['minta_dibaca_at', ''], 'mitra' => ['mitra_dibaca_at', 'disetujui_at'], 'ppk' => ['ppk_dibaca_at', 'tervalidasi_mitra_at']];
            $peranKl = $this->peranAlur(['role' => (string) $this->getUserRole()]);
            $bisaKl = isset($pemMap[$k]) && ($peranKl === 'superadmin' || $peranKl === $pemMap[$k]);
            $daftar[$i]['aksi_mode'] = $bisaKl ? 'review' : 'modal';
            $daftar[$i]['aksi_ringkas'] = $bisaKl ? 1 : 0;
            $daftar[$i]['panel_label'] = $bisaKl ? $lblPanel[$k] : '';
            $daftar[$i]['panel_jenis'] = $bisaKl ? 'pg' : '';
            $daftar[$i]['aksi_langsung'] = ($bisaKl && $k === 'mitra') ? 'validasi_mitra' : '';
            $daftar[$i]['belum_dibaca'] = false;
            if (isset($jejak[$k])) {
                $adaW = function ($v) { $v = trim((string) $v); return $v !== '' && strpos($v, '0000') !== 0 && strtotime($v); };
                $tb = trim((string) ($po[$jejak[$k][0]] ?? ''));
                if ($tb !== '' && !$adaW($tb)) { $tb = ''; }
                if ($tb !== '' && $jejak[$k][1] !== '' && $adaW($po[$jejak[$k][1]] ?? '') && strtotime($tb) < strtotime((string) $po[$jejak[$k][1]])) { $tb = ''; }
                $daftar[$i]['belum_dibaca'] = $bisaKl && $peranKl !== 'superadmin' && $tb === '';
            }
        }
        return $daftar;
    }

    /**
     * Estimasi Biaya PO Kalibrasi = Nilai Kontrak di RAB (Biaya Kalibrasi dan Petugas + Transportasi, po_kegiatan.rab).
     * Bila bagian itu kosong tapi RAB dari Excel sudah diterapkan: Total Penerimaan dari Excel.
     * Hanya baris layanan Kalibrasi yang diubah; layanan lain dan OPTI tidak tersentuh.
     */
    protected function petakanBarisDaftar(array $rows, $noAwal, array $semuaLayanan, $f3) {
        $daftar = $this->labelAlur(parent::petakanBarisDaftar($rows, $noAwal, $semuaLayanan, $f3));
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'kalibrasi' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0) { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $estimasi = [];
        try {
            foreach ($this->db->exec('SELECT id, rab FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) {
                $n = $this->estimasiDariRab(json_decode((string) (isset($x['rab']) ? $x['rab'] : ''), true));
                if ($n > 0) { $estimasi[(int) $x['id']] = $n; }
            }
        } catch (\Throwable $e) { error_log('[PO Kalibrasi] estimasi biaya daftar: ' . $e->getMessage()); }   // kolom rab belum ada: Estimasi Biaya dikosongkan
        foreach ($daftar as $i => $b) {
            $pid = (int) (isset($b['po_id']) ? $b['po_id'] : 0);
            if (isset($estimasi[$pid])) { $daftar[$i]['nilai_kontrak'] = $estimasi[$pid]; }
        }
        return $daftar;
    }

    protected function estimasiDariRab($rab) {
        if (!is_array($rab)) { return 0.0; }
        $n = $this->angkaRab(isset($rab['kalibrasi']) ? $rab['kalibrasi'] : 0) + $this->angkaRab(isset($rab['transport']) ? $rab['transport'] : 0);
        if ($n <= 0 && isset($rab['sumber']) && is_array($rab['sumber'])) { $n = $this->angkaRab(isset($rab['sumber']['total_penerimaan']) ? $rab['sumber']['total_penerimaan'] : 0); }
        return $n > 0 ? $n : 0.0;
    }

    protected function angkaRab($v) {
        if ($v === null || $v === '') { return 0.0; }
        if (is_numeric($v)) { return (float) $v; }
        $s = preg_replace('/[^0-9,.\-]/', '', (string) $v);
        if ($s === '' || $s === '-') { return 0.0; }
        if (strpos($s, ',') !== false) { $s = str_replace('.', '', $s); $s = str_replace(',', '.', $s); }
        elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) { $s = str_replace('.', '', $s); }
        return (float) $s;
    }
}