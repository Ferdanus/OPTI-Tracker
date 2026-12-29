<?php
namespace petunjuk_operasional;

/**
 * PoDaftarInspeksi -- Daftar PO layanan Inspeksi (tab status umum). Berkas ini milik layanan Inspeksi saja.
 * Kompatibel PHP 7.2.
 */
class PoDaftarInspeksi extends PoDaftarUmum {
    public function slug() { return 'inspeksi'; }

    /** Pengambilan data bawaan (PoDaftarUmum) dengan batas draf pembuat. */
    protected function ambilUmum(array $c) {
        return parent::ambil($c);
    }

    /** Ketua Tim yang memegang Inspeksi (walau layanan utama sesinya layanan lain) boleh bertindak atas baris UP; selain itu aturan bawaan. */
    public function hanyaLihat(array $row, array $c) {
        if (PoPeranKatim::memegang($this->db, $this->getUserRole(), $this->getUserLayanan(), (int) $this->getUserId(), 'inspeksi')) { return false; }
        return parent::hanyaLihat($row, $c);
    }

    /* ================================================================
     * ALUR PERSETUJUAN (Ketua Tim -> Tim Mitra -> PPK BLU), mesin: PoAlurLayananController
     * Tab Perlu Tindakan: Ketua Tim = PO menunggu review / keputusannya; Tim PO Inspeksi = PO yang diminta revisi (+ draf, ditambah controller).
     * Peran lain memakai aturan umum (PoDaftarUmum).
     * ================================================================ */

    /** 'katim' | 'tim' | 'superadmin' | '' untuk peran yang tidak punya tugas di alur ini. */
    protected function peranAlur(array $c) {
        $role = (string) (isset($c['role']) ? $c['role'] : '');
        if ($role === 'superadmin') { return 'superadmin'; }
        // Ketua Tim = pemegang layanan Inspeksi menurut data pengguna (sendirian atau bersama layanan lain), lihat PoPeranKatim
        if (PoPeranKatim::memegang($this->db, $role, $this->getUserLayanan(), (int) $this->getUserId(), 'inspeksi')) { return 'katim'; }
        if ($role === 'tim_kerja_inspeksi') { return 'tim'; }
        return '';
    }

    /** Kondisi SQL (alias p) PO Inspeksi yang menunggu tindakan peran itu. Sama dengan hitungan badge di Controller::notifikasi. */
    public static function kondisiPerlu($peran, $uid = 0) {
        $dasar = "p.layanan = 'inspeksi' AND p.status IN ('terkirim', 'disetujui_mitra') AND p.validasi_keuangan_at IS NULL";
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

    /** id PO Inspeksi yang menunggu tindakan peran itu (kosong bila kolom alur belum ada). */
    protected function idPerlu($peran) {
        $ids = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            $uidSaya = $peran === 'tim' ? (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0) : 0;
            foreach ($this->db->exec('SELECT p.id, p.status FROM po_kegiatan p WHERE ' . self::kondisiPerlu($peran, $uidSaya)) as $x) { $ids[(int) $x['id']] = (string) $x['status']; }
        } catch (\Throwable $e) { error_log('[PO Inspeksi] gagal membaca antrean alur: ' . $e->getMessage()); }
        return $ids;
    }

    public function ambil(array $c) {
        // Draf hanya terlihat oleh pembuatnya (Tim PO dan Ketua Tim Inspeksi); Superadmin melihat semua. Draf lama tanpa pembuat tercatat tetap terlihat.
        $role = isset($c['role']) ? (string) $c['role'] : '';
        $this->batasiDrafPembuat = ($role === 'superadmin') ? 0 : (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0);
        $peran = $this->peranAlur($c);
        if ($peran === '') { return $this->ambilUmum($c); }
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
        $tabIni = (string) $c['tab'];
        // Tampilan Ketua Tim memakai tab 'tindakan' (Perlu Tindakan); tampilan Tim PO memakai tab 'perlu'
        $tabTindakan = ($tabIni === 'perlu') || ($peran === 'katim' && ($tabIni === 'tindakan' || $tabIni === 'tinjau'));
        if ($tabTindakan) {
            $h = $hDasar;
            $h['rows'] = array_values($gabung);
            $h['total'] = count($gabung);
        } else {
            $h = $this->ambilUmum($c);
            if ($peran === 'katim' && $tabIni === 'berjalan') {
                // PO yang menunggu keputusan Ketua Tim hanya tampil di Perlu Tindakan (tidak dobel di Sedang Berjalan)
                $sisa = [];
                foreach ($h['rows'] as $rr) { if (!isset($ids[(int) (isset($rr['po_id']) ? $rr['po_id'] : 0)])) { $sisa[] = $rr; } }
                $h['total'] = max(0, (int) $h['total'] - (count($h['rows']) - count($sisa)));
                $h['rows'] = $sisa;
            }
        }
        if ($peran === 'katim') {
            // angka tab Sedang Berjalan tidak lagi memuat PO yang pindah ke Perlu Tindakan
            foreach ($gabung as $pid => $rr) { $st = isset($ids[$pid]) ? $ids[$pid] : ''; if (isset($h['counts'][$st])) { $h['counts'][$st] = max(0, (int) $h['counts'][$st] - 1); } }
            foreach ($ids as $pid => $st) { if (isset($h['counts_semua'][$st])) { $h['counts_semua'][$st] = max(0, (int) $h['counts_semua'][$st] - 1); } }
        }
        $h['perlu_alur'] = count($gabung);          // angka tab Perlu Tindakan (ikut filter periode)
        $h['perlu_alur_semua'] = count($ids);       // angka tanpa filter periode
        return $h;
    }

    /**
     * Kolom Status PO mengikuti alur persetujuan (Review Ketua Tim / Perlu Revisi / Verifikasi Tim Mitra / Verifikasi PPK BLU / ...).
     * Hanya baris Inspeksi yang diubah.
     */
    protected function labelAlur(array $daftar) {
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'inspeksi' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0 && (string) (isset($b['po_status']) ? $b['po_status'] : (isset($b['status']) ? $b['status'] : '')) !== 'draft') { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $raw = [];
        try {
            \petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db);
            foreach ($this->db->exec('SELECT * FROM po_kegiatan WHERE id IN (' . implode(',', $ids) . ')') as $x) { $raw[(int) $x['id']] = $x; }
        } catch (\Throwable $e) { error_log('[PO Inspeksi] gagal membaca status alur: ' . $e->getMessage()); return $daftar; }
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
            // Tab Sedang Berjalan / Semua: kolom Status Alur dan Keterangan dihitung PoKegiatanController dari posisi_teks; tanpa ini PO Inspeksi selalu tertulis "Review Ketua Tim"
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
     * Daftar PO Inspeksi: Tanggal Order (tanggal pemeriksaan order bila PO memuat satu order) dan Estimasi Biaya
     * (Nilai Kontrak di RAB = Biaya Inspeksi Produk + Biaya Petugas + Transportasi; cadangan: Total Penerimaan dari Excel,
     * lalu jumlah nilai kontrak order). Hanya baris layanan Inspeksi yang diubah; layanan lain dan OPTI tidak tersentuh.
     */
    protected function petakanBarisDaftar(array $rows, $noAwal, array $semuaLayanan, $f3) {
        return $this->labelAlur($this->petakanBarisInspeksi($rows, $noAwal, $semuaLayanan, $f3));
    }

    protected function petakanBarisInspeksi(array $rows, $noAwal, array $semuaLayanan, $f3) {
        $daftar = parent::petakanBarisDaftar($rows, $noAwal, $semuaLayanan, $f3);
        $ids = [];
        foreach ($daftar as $b) {
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') === 'inspeksi' && (int) (isset($b['po_id']) ? $b['po_id'] : 0) > 0) { $ids[] = (int) $b['po_id']; }
        }
        if (!$ids) { return $daftar; }
        $inList = implode(',', $ids);
        $rab = [];
        $orderIds = [];
        try {
            foreach ($this->db->exec('SELECT id, rab, order_id FROM po_kegiatan WHERE id IN (' . $inList . ')') as $x) {
                $rab[(int) $x['id']] = json_decode((string) (isset($x['rab']) ? $x['rab'] : ''), true);
                if ((int) $x['order_id'] > 0) { $orderIds[(int) $x['id']] = [(int) $x['order_id']]; }
            }
        } catch (\Throwable $e) { error_log('[PO Inspeksi] daftar (rab): ' . $e->getMessage()); }
        try {
            $tmp = [];
            foreach ($this->db->exec('SELECT po_id, order_id FROM `po_inspeksi_order` WHERE po_id IN (' . $inList . ') ORDER BY po_id ASC, urut ASC, id ASC') as $x) {
                $tmp[(int) $x['po_id']][] = (int) $x['order_id'];
            }
            foreach ($tmp as $pid => $lst) { $orderIds[$pid] = $lst; }
        } catch (\Throwable $e) { /* tabel penghubung belum ada: pakai order_id di po_kegiatan */ }
        $cache = [];
        $ambilOrder = function ($oid) use (&$cache) {
            if (!array_key_exists($oid, $cache)) {
                $cache[$oid] = null;
                try { $cache[$oid] = \PoInspeksi::satu($this->db, $oid); } catch (\Throwable $e) { error_log('[PO Inspeksi] daftar (order): ' . $e->getMessage()); }
            }
            return $cache[$oid];
        };
        foreach ($daftar as $i => $b) {
            $pid = (int) (isset($b['po_id']) ? $b['po_id'] : 0);
            if ((string) (isset($b['layanan']) ? $b['layanan'] : '') !== 'inspeksi' || $pid <= 0) { continue; }
            $lst = isset($orderIds[$pid]) ? $orderIds[$pid] : [];
            $sumOrder = 0.0; $sumDb = 0.0; $sumBayar = 0.0; $adaBayarK = false;
            $tglSatu = '';
            $dftOrder = [];
            foreach ($lst as $oid) {
                $o = $ambilOrder($oid);
                if (!is_array($o)) { continue; }
                $tO = (string) (isset($o['tgl_order']) ? $o['tgl_order'] : '');
                $noO = trim((string) (isset($o['nomor']) ? $o['nomor'] : ''));
                $bdO = (float) (isset($o['biaya_db']) ? $o['biaya_db'] : 0); $byO = (float) (isset($o['bayar_db']) ? $o['bayar_db'] : 0); $baO = !empty($o['bayar_ada']);
                $sdO = max(0.0, $bdO - $byO);
                // biaya + status bayar per order (dari database: biaya_kerjasama dan struktural_bayar_kerjasama), untuk kolom No. & Tgl Order
                $dftOrder[] = ['no' => $noO !== '' ? $noO : '(belum ada No. Order)', 'tgl' => ($tO !== '' && strtotime($tO)) ? date('d/m/Y', strtotime($tO)) : '', 'mitra' => '', 'cocok' => 0, 'urut' => count($dftOrder),
                    'ada_biaya' => $bdO > 0 ? 1 : 0, 'biaya' => 'Rp ' . number_format($bdO, 0, ',', '.'), 'ada_bayar' => ($baO && $bdO > 0) ? 1 : 0,
                    'terbayar' => 'Rp ' . number_format($byO, 0, ',', '.'), 'sisa' => 'Rp ' . number_format($sdO, 0, ',', '.'),
                    'lunas' => ($bdO > 0 && $byO >= $bdO) ? 1 : 0, 'ada_terbayar' => $byO > 0 ? 1 : 0, 'ada_sisa' => ($bdO > 0 && $sdO > 0) ? 1 : 0];
                $sumDb += $bdO; $sumBayar += $byO; if ($baO) { $adaBayarK = true; }
                $sumOrder += (float) (isset($o['total_bayar']) ? $o['total_bayar'] : 0);
                if (count($lst) === 1) {
                    $t = (string) (isset($o['tgl_order']) ? $o['tgl_order'] : '');
                    if ($t !== '' && strtotime($t)) { $tglSatu = date('d/m/Y', strtotime($t)); }
                }
            }
            if ($tglSatu !== '' && (string) (isset($b['tanggal_order']) ? $b['tanggal_order'] : '') === '') { $daftar[$i]['tanggal_order'] = $tglSatu; }
            // PO dengan 2 order atau lebih: daftar order untuk tampilan kolom No. & Tgl Order (sama dengan Uji Profisiensi: 3 order atau lebih = order pertama + dropdown)
            if (count($dftOrder) > 1) {
                $daftar[$i]['order_list'] = $dftOrder;
                $daftar[$i]['order_jml'] = count($dftOrder);
                $daftar[$i]['order_pertama'] = $dftOrder[0]['no'];
                $daftar[$i]['order_pertama_tgl'] = $dftOrder[0]['tgl'];
                $daftar[$i]['order_ringkas'] = $dftOrder[0]['no'] . ' (+' . (count($dftOrder) - 1) . ' order lain)';
                $daftar[$i]['order_cocok_sembunyi'] = 0;
            }
            // Estimasi Biaya = biaya order di database. RAB / Excel hanya dipakai bila order belum punya biaya (lalu jumlah nilai kontrak order sebagai cadangan terakhir)
            $dariDb = $sumDb > 0;
            $n = $dariDb ? $sumDb : $this->estimasiDariRab(isset($rab[$pid]) ? $rab[$pid] : null);
            if ($n <= 0) { $n = $sumOrder; }
            if ($n > 0) { $daftar[$i]['nilai_kontrak'] = $n; }
            // Terbayar / Sisa hanya bila angkanya dari biaya order di database dan kolom pembayarannya ada
            if ($dariDb && $adaBayarK) {
                $daftar[$i]['terbayar'] = $sumBayar;
                $daftar[$i]['is_lunas'] = ($sumBayar >= $sumDb) ? 1 : 0;
                $daftar[$i]['is_sisa_fmt'] = ($sumDb - $sumBayar > 0) ? 'Rp ' . number_format($sumDb - $sumBayar, 0, ',', '.') : '';
            }
        }
        return $daftar;
    }

    protected function estimasiDariRab($rab) {
        if (!is_array($rab)) { return 0.0; }
        $n = $this->angkaRab(isset($rab['inspeksi']) ? $rab['inspeksi'] : 0) + $this->angkaRab(isset($rab['petugas']) ? $rab['petugas'] : 0) + $this->angkaRab(isset($rab['transport']) ? $rab['transport'] : 0);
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
