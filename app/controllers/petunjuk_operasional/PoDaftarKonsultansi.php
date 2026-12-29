<?php
namespace petunjuk_operasional;

/**
 * PoDaftarKonsultansi -- Daftar PO layanan Konsultansi (tab status umum). Berkas ini milik layanan Konsultansi saja.
 * PO Konsultansi tidak punya order: order_id = id surat keluar penawaran, nomor suratnya di po_kegiatan.order_nomor.
 * Alur persetujuan sama dengan layanan lain (Ketua Tim -> Tim Mitra -> PPK BLU -> Kepala Balai), mesin: PoAlurLayananController.
 * Ketua Tim = Ketua Tim OPTI Lingkungan selama Konsultansi masih digabung, Ketua Tim Konsultansi setelah berdiri sendiri (KonsultansiMode).
 * Kompatibel PHP 7.2.
 */
class PoDaftarKonsultansi extends PoDaftarUmum {
    public function slug() { return 'konsultansi'; }

    protected function ambilUmum(array $c) {
        return parent::ambil($c);
    }

    /** Ketua Tim Konsultansi menurut mode: digabung = role ketua_tim layanan lingkungan; berdiri sendiri = ketua_tim_konsultansi / katim_konsultansi / ketua_tim + layanan konsultansi. */
    protected function isKatimKonsultansi($role) {
        $lay = strtolower(trim((string) $this->getUserLayanan()));
        if (\KonsultansiMode::berdiriSendiri()) {
            return in_array($role, ['ketua_tim_konsultansi', 'katim_konsultansi'], true) || ($role === 'ketua_tim' && $lay === 'konsultansi');
        }
        return $role === 'ketua_tim' && $lay === 'lingkungan';
    }

    /** Tim PO Konsultansi menurut mode (sama dengan PoKonsultansiController::izinKonsultansi tanpa Ketua Tim). */
    protected function isTimKonsultansi($role) {
        $lay = strtolower(trim((string) $this->getUserLayanan()));
        if (\KonsultansiMode::berdiriSendiri()) {
            return in_array($role, ['tim_kerja_konsultansi', 'pic_po_konsultansi', 'tim_po_konsultansi'], true) || (in_array($role, ['tim_kerja', 'pic_po'], true) && $lay === 'konsultansi');
        }
        return $this->isPjtLingkungan() || PoKonsultansiController::penyusunLingkungan($role, $lay);
    }

    /** Superadmin, Ketua Tim dan Tim PO Konsultansi boleh bertindak atas baris Konsultansi; peran lain hanya melihat. */
    public function hanyaLihat(array $row, array $c) {
        $role = (string) (isset($c['role']) ? $c['role'] : $this->getUserRole());
        if ($role === 'superadmin' || $this->isKatimKonsultansi($role) || $this->isTimKonsultansi($role)) { return false; }
        return parent::hanyaLihat($row, $c);
    }

    /* ================================================================
     * ALUR PERSETUJUAN: Perlu Tindakan
     * Ketua Tim = PO menunggu review / keputusannya; Tim PO = PO yang diminta revisi (hanya milik pembuatnya) + draf.
     * ================================================================ */

    /** 'katim' | 'tim' | 'superadmin' | '' untuk peran yang tidak punya tugas di alur ini. */
    protected function peranAlur(array $c) {
        $role = (string) (isset($c['role']) ? $c['role'] : '');
        if ($role === 'superadmin') { return 'superadmin'; }
        if ($this->isKatimKonsultansi($role)) { return 'katim'; }
        if ($this->isTimKonsultansi($role)) { return 'tim'; }
        return '';
    }

    /** Kondisi SQL (alias p) PO Konsultansi yang menunggu tindakan peran itu. Sama dengan layanan lain yang beralur Ketua Tim -> Tim Mitra -> PPK BLU. */
    public static function kondisiPerlu($peran, $uid = 0) {
        $dasar = "p.layanan = 'konsultansi' AND p.status IN ('terkirim', 'disetujui_mitra') AND p.validasi_keuangan_at IS NULL";
        $katim = "(COALESCE(p.status_review, '') NOT IN ('disetujui', 'perlu_revisi')
                    OR (p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND p.ppk_status = 'minta')
                    OR (p.status_review = 'perlu_revisi' AND p.minta_dari = 'ppk' AND p.ppk_status = 'katim_kerja'))";
        $tim = "(COALESCE(p.status_review, '') = 'perlu_revisi' AND NOT (COALESCE(p.minta_dari, '') = 'ppk' AND COALESCE(p.ppk_status, '') = 'katim_kerja'))";
        if ($peran === 'katim') { return $dasar . ' AND ' . $katim; }
        // Tim PO: revisi hanya kembali ke yang MEMBUAT PO itu (PO lama tanpa pembuat tercatat terlihat semua Tim PO)
        if ($peran === 'tim') { return $dasar . ' AND ' . $tim . ((int) $uid > 0 ? ' AND COALESCE(p.created_by, 0) IN (0, ' . (int) $uid . ')' : ''); }
        $mitra = "(p.status = 'terkirim' AND p.status_review = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)";
        $ppk = "(p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND COALESCE(p.ppk_status, '') = '')";
        $kabalai = "(p.status = 'disetujui_mitra' AND p.status_review = 'disetujui' AND p.ppk_status = 'kabalai')";
        return $dasar . ' AND (' . $katim . ' OR ' . $tim . ' OR ' . $mitra . ' OR ' . $ppk . ' OR ' . $kabalai . ')';
    }

    protected function idPerlu($peran) {
        $ids = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            $uidSaya = $peran === 'tim' ? (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0) : 0;
            foreach ($this->db->exec('SELECT p.id, p.status FROM po_kegiatan p WHERE ' . self::kondisiPerlu($peran, $uidSaya)) as $x) { $ids[(int) $x['id']] = (string) $x['status']; }
        } catch (\Throwable $e) { error_log('[PO Konsultansi] gagal membaca antrean alur: ' . $e->getMessage()); }
        return $ids;
    }

    public function ambil(array $c) {
        // Draf hanya terlihat oleh pembuatnya; Superadmin melihat semua. Draf lama tanpa pembuat tercatat tetap terlihat.
        $role = isset($c['role']) ? (string) $c['role'] : '';
        $this->batasiDrafPembuat = ($role === 'superadmin') ? 0 : (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0);
        $peran = $this->peranAlur($c);
        if ($peran === '') { return $this->ambilUmum($c); }
        $ids = $this->idPerlu($peran);
        $layanan = $this->layananCari($c);
        $this->rentangPeriode = $c['rentang'];
        $gabung = [];
        $hDasar = null;
        foreach (['terkirim', 'disetujui_mitra'] as $stG) {
            $h2 = $this->ambilGabungan($stG, $layanan, $c['q'], $c['tampilkanSemua'], $c['bulan'], $c['tahun'], 500, $c['semuaPerTab'], $c['sembunyiDraft']);
            if ($hDasar === null) { $hDasar = $h2; }
            foreach ($h2['rows'] as $rr) { if (isset($ids[(int) (isset($rr['po_id']) ? $rr['po_id'] : 0)])) { $gabung[(int) $rr['po_id']] = $rr; } }
        }
        $tabIni = (string) $c['tab'];
        $tabTindakan = ($tabIni === 'perlu') || ($peran === 'katim' && ($tabIni === 'tindakan' || $tabIni === 'tinjau'));
        if ($tabTindakan) {
            $h = $hDasar;
            $h['rows'] = array_values($gabung);
            $h['total'] = count($gabung);
        } else {
            $h = $this->ambilUmum($c);
            if ($peran === 'katim' && $tabIni === 'berjalan') {
                $sisa = [];
                foreach ($h['rows'] as $rr) { if (!isset($ids[(int) (isset($rr['po_id']) ? $rr['po_id'] : 0)])) { $sisa[] = $rr; } }
                $h['total'] = max(0, (int) $h['total'] - (count($h['rows']) - count($sisa)));
                $h['rows'] = $sisa;
            }
        }
        if ($peran === 'katim') {
            foreach ($gabung as $pid => $rr) { $st = isset($ids[$pid]) ? $ids[$pid] : ''; if (isset($h['counts'][$st])) { $h['counts'][$st] = max(0, (int) $h['counts'][$st] - 1); } }
            foreach ($ids as $pid => $st) { if (isset($h['counts_semua'][$st])) { $h['counts_semua'][$st] = max(0, (int) $h['counts_semua'][$st] - 1); } }
        }
        $h['perlu_alur'] = count($gabung);
        $h['perlu_alur_semua'] = count($ids);
        return $h;
    }

    /** Kolom Status PO mengikuti alur persetujuan (Review Ketua Tim / Perlu Revisi / Verifikasi Tim Mitra / PPK BLU / Kepala Balai / PO Aktif). Hanya baris Konsultansi yang diubah. */
    protected function labelAlur(array $daftar) {
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'konsultansi' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0 && (string) (isset($b['po_status']) ? $b['po_status'] : (isset($b['status']) ? $b['status'] : '')) !== 'draft') { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $raw = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            foreach ($this->db->exec('SELECT * FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) { $raw[(int) $x['id']] = $x; }
        } catch (\Throwable $e) { error_log('[PO Konsultansi] gagal membaca status alur: ' . $e->getMessage()); return $daftar; }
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

    /**
     * Baris Daftar PO Konsultansi: Mitra dan Nomor Surat dari surat penawaran (sil2020.tb_surat_keluar + tb_customer, id surat = po_kegiatan.order_id),
     * Estimasi Biaya = Total Penerimaan di RAB (PoBiayaTanpaOrder). Hanya baris layanan Konsultansi yang diubah.
     */
    protected function petakanBarisDaftar(array $rows, $noAwal, array $semuaLayanan, $f3) {
        return $this->labelAlur($this->petakanBarisKonsultansi($rows, $noAwal, $semuaLayanan, $f3));
    }

    protected function petakanBarisKonsultansi(array $rows, $noAwal, array $semuaLayanan, $f3) {
        $daftar = parent::petakanBarisDaftar($rows, $noAwal, $semuaLayanan, $f3);
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'konsultansi' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0) { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $idSurat = [];
        try {
            foreach ($this->db->exec('SELECT id, order_id FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) { $idSurat[(int) $x['id']] = (int) $x['order_id']; }
        } catch (\Throwable $e) { error_log('[PO Konsultansi] daftar (surat): ' . $e->getMessage()); }
        $mitra = [];
        $sid = array_values(array_unique(array_filter($idSurat)));
        if ($sid) {
            try {
                foreach ($this->db->exec('SELECT sk.id_surat_keluar AS id, c.nmcustomer, c.pt_cv FROM sil2020.tb_surat_keluar sk LEFT JOIN sil2020.tb_customer c ON c.id_customer = sk.id_customer WHERE sk.id_surat_keluar IN (' . implode(',', array_map('intval', $sid)) . ')') as $x) {
                    $nm = '';
                    try { $nm = \Customer::formatNamaPerusahaan(isset($x['pt_cv']) ? $x['pt_cv'] : '', isset($x['nmcustomer']) ? $x['nmcustomer'] : ''); }
                    catch (\Throwable $e) { $nm = trim((string) (isset($x['nmcustomer']) ? $x['nmcustomer'] : '')); }
                    $mitra[(int) $x['id']] = $nm;
                }
            } catch (\Throwable $e) { error_log('[PO Konsultansi] daftar (mitra): ' . $e->getMessage()); }
        }
        foreach ($daftar as $i => $b) {
            $pid = (int) (isset($b['po_id']) ? $b['po_id'] : 0);
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') !== 'konsultansi' || $pid <= 0) { continue; }
            $nm = isset($idSurat[$pid], $mitra[$idSurat[$pid]]) ? trim((string) $mitra[$idSurat[$pid]]) : '';
            if ($nm !== '' && trim((string) (isset($b['mitra']) ? $b['mitra'] : '')) === '') { $daftar[$i]['mitra'] = $nm; }
            if ($nm !== '' && trim((string) (isset($b['nama_mitra']) ? $b['nama_mitra'] : '')) === '') { $daftar[$i]['nama_mitra'] = $nm; }
            try {
                $by = \PoBiayaTanpaOrder::hitung($this->db, $pid);
                if ($by['biaya'] > 0) { $daftar[$i]['nilai_kontrak'] = $by['biaya']; }
            } catch (\Throwable $e) { error_log('[PO Konsultansi] daftar (biaya): ' . $e->getMessage()); }
        }
        return $daftar;
    }
}
