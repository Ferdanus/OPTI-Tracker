<?php
namespace petunjuk_operasional;

/**
 * Daftar PO layanan PENGUJIAN (alur: Tim Kerja -> Ketua Tim -> Tim Mitra -> PPK BLU -> [Kepala Balai] -> PO Aktif, lewat PoAlurLayananController).
 *
 * Berkas ini milik layanan tersebut saja: mengubahnya tidak memengaruhi layanan lain.
 * Daftar PO (/po-kegiatan -> PoKegiatanController) memanggil kelas ini lewat PoDaftarLayanan.
 * Tabel & kolom po_kegiatan TIDAK diubah di sini (penyimpanan tetap sama).
 *
 * Kompatibel PHP 7.2.
 */
class PoDaftarPengujian extends PoDaftarLayanan {

    public function slug() { return 'pengujian'; }
    public function modeUi() { return true; }

    public function hanyaLihat(array $row, array $c) { return !empty($row['hanya_lihat']); }

    /** PO Pengujian tidak punya filter posisi / jenis revisi / jenis tindakan seperti PO OPTI: bila dipakai, layanan ini tidak ditampilkan. */
    public function bolehTampil(array $c) { return $c['posisi'] === '' && $c['jenis'] === '' && $c['tindak'] === ''; }

    public function ambil(array $c) {
        $this->rentangPeriode = $c['rentang'];
        return $this->ambilUi([
            'tab' => $c['tabUi'], 'q' => $c['q'], 'bulan' => $c['bulan'], 'tahun' => $c['tahun'], 'limit' => $c['limit'],
            'semuaPerTab' => $c['semuaTabUi'],
            'gabungPerlu' => ($c['isSuperadmin'] && (string) (isset($c['tab']) ? $c['tab'] : '') === 'perlu'),   // tab Perlu Tindakan di daftar gabungan: superadmin juga melihat giliran Tim Mitra / PPK BLU / Kepala Balai
            'peran' => $c['isSuperadmin'] ? 'superadmin' : ($c['peranPg'] !== '' ? $c['peranPg'] : ($c['role'] === 'tim_kerja_pengujian' ? 'tim' : 'lain')),
            'sembunyiDraft' => $c['sembunyiDraft'],
        ]);
    }

    /**
     * [BARU] Data PO PENGUJIAN untuk Daftar PO (/po-kegiatan), memakai alur persetujuan PoAlurLayananController:
     *   Tim Kerja -> Ketua Tim -> Tim Mitra -> PPK BLU -> [Kepala Balai] -> PO Aktif.
     * Tab: draft | tindakan (menunggu tindakan PERAN ini) | revisi (dikerjakan Tim Kerja) | berjalan | disetujui (PO Aktif) | semua.
     * Opsi $o: tab, q, bulan, tahun, limit, semuaPerTab, peran ('superadmin' | 'katim' | 'tim' | 'mitra' | 'ppk' | 'kabalai' | 'lain'), sembunyiDraft.
     * Return: sama seperti PoDaftarSertifikasi::ambilUi().
     */
    public function ambilUi(array $o) {
        $tabs = ['draft', 'tindakan', 'revisi', 'berjalan', 'disetujui', 'semua'];
        $nol = array_fill_keys($tabs, 0);
        $hasil = ['total' => 0, 'rows' => [], 'counts' => $nol, 'counts_semua' => $nol, 'peringatan' => '', 'total_semua' => 0];
        $tab = isset($o['tab']) ? (string) $o['tab'] : 'berjalan';
        $q = isset($o['q']) ? (string) $o['q'] : '';
        $bulan = isset($o['bulan']) ? (int) $o['bulan'] : (int) date('n');
        $tahun = isset($o['tahun']) ? (int) $o['tahun'] : (int) date('Y');
        $limit = isset($o['limit']) ? max(1, (int) $o['limit']) : 5;
        $semuaPerTab = (isset($o['semuaPerTab']) && is_array($o['semuaPerTab'])) ? $o['semuaPerTab'] : [];
        $peran = isset($o['peran']) ? (string) $o['peran'] : 'lain';
        $sembunyiDraft = !empty($o['sembunyiDraft']);
        $f3 = \Base::instance();
        $LAY = \PoPengujian::LAYANAN;

        try { $this->kendalaSkema(); } catch (\Throwable $e) { error_log('[PO Pengujian UI] ' . $e->getMessage()); }
        try { \PoPengujian::pastikan($this->db); } catch (\Throwable $e) { error_log('[PO Pengujian UI] ' . $e->getMessage()); }
        if (!\petunjuk_operasional\PoAlurLayananController::siapkanSkema($this->db)) { return $hasil; }
        $adaTglKirim = false;
        try { $adaTglKirim = \PoSchema::pastikanTanggalDikirim($this->db); } catch (\Throwable $e) {}
        $adaDaftarOrder = false;
        try { $kol = $this->db->exec("SHOW COLUMNS FROM po_kegiatan LIKE 'daftar_order'"); $adaDaftarOrder = !empty($kol); } catch (\Throwable $e) {}

        $sr = "COALESCE(p.status_review, '')";
        $stEf = "(CASE WHEN p.validasi_keuangan_at IS NOT NULL OR p.status = 'disetujui' THEN 'disetujui' ELSE p.status END)";
        $kRevisi = "({$sr} = 'perlu_revisi')";
        $kKatim = "({$stEf} IN ('terkirim', 'disetujui_mitra') AND {$sr} NOT IN ('disetujui', 'perlu_revisi'))";
        $kMitra = "({$stEf} = 'terkirim' AND {$sr} = 'disetujui' AND p.tervalidasi_mitra_at IS NULL)";
        $kPpk = "({$stEf} = 'disetujui_mitra' AND {$sr} = 'disetujui' AND COALESCE(p.ppk_status, '') = '')";
        $kKabalai = "({$stEf} = 'disetujui_mitra' AND {$sr} = 'disetujui' AND p.ppk_status = 'kabalai')";
        $kBerjalan = "{$stEf} IN ('terkirim', 'disetujui_mitra')";
        // revisi permintaan PPK BLU: PPK minta -> Ketua Tim memutuskan (ppk_status 'minta'); bila dikerjakan Ketua Tim sendiri (katim_kerja) PO juga di mejanya
        $kPpkMinta = "({$stEf} = 'disetujui_mitra' AND {$sr} = 'disetujui' AND p.ppk_status = 'minta')";
        $kKatimKerja = "({$stEf} IN ('terkirim', 'disetujui_mitra') AND {$sr} = 'perlu_revisi' AND p.minta_dari = 'ppk' AND p.ppk_status = 'katim_kerja')";
        $tindakan = ['katim' => '(' . $kKatim . ' OR ' . $kPpkMinta . ' OR ' . $kKatimKerja . ')', 'mitra' => $kMitra, 'ppk' => $kPpk, 'kabalai' => $kKabalai];
        $cond = [
            'draft'     => "{$stEf} = 'draft'",
            'tindakan'  => '1 = 0',
            'revisi'    => "{$stEf} IN ('terkirim', 'disetujui_mitra') AND {$kRevisi}",
            'berjalan'  => $kBerjalan,
            'disetujui' => "{$stEf} = 'disetujui'",
        ];
        if ($peran === 'superadmin') { $cond['tindakan'] = '(' . implode(' OR ', $tindakan) . ')'; }
        elseif (isset($tindakan[$peran])) { $cond['tindakan'] = $tindakan[$peran]; }
        if (isset($tindakan[$peran]) || $peran === 'superadmin') {
            if ($peran !== 'superadmin') { $cond['draft'] = '1 = 0'; $cond['revisi'] = '1 = 0'; }
            $cond['berjalan'] = "({$kBerjalan}) AND NOT ({$cond['tindakan']})";   // yang menunggu peran ini hanya tampil di Perlu Tindakan
        } elseif ($peran === 'tim') {
            $cond['berjalan'] = "({$kBerjalan}) AND NOT ({$kRevisi})";
        } else {   // lain: hanya melihat
            $cond['revisi'] = '1 = 0';
        }
        // Ketua Tim ikut menyusun PO: draf buatannya sendiri tampil di Perlu Tindakan (tab Draft tidak dipakai tampilan Ketua Tim)
        if ($peran === 'katim') {
            $uidDraf = (int) (isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0);
            if ($uidDraf > 0) { $cond['tindakan'] = '(' . $cond['tindakan'] . " OR ({$stEf} = 'draft' AND COALESCE(p.created_by, 0) = {$uidDraf}))"; }
        }
        if ($sembunyiDraft) { $cond['draft'] = '1 = 0'; }
        if (!empty($o['gabungPerlu']) && $peran === 'superadmin') { $cond['revisi'] = '((' . $cond['revisi'] . ') OR ' . $cond['tindakan'] . ')'; }   // daftar gabungan: tab Perlu Tindakan memakai kolom 'revisi'; di sini ditambah yang menunggu tindakan peran mana pun

        $tglDraft = "COALESCE(p.updated_at, p.created_at)";
        $kolomTanggal = [
            'draft' => $tglDraft, 'tindakan' => $tglDraft, 'revisi' => $tglDraft, 'berjalan' => $tglDraft, 'semua' => $tglDraft,
            'disetujui' => "COALESCE(p.validasi_keuangan_at, p.updated_at, p.created_at)",
        ];
        $semuaUntuk = function ($t) use ($semuaPerTab) { return array_key_exists($t, $semuaPerTab) ? (bool) $semuaPerTab[$t] : false; };
        $bagianSemua = [];
        foreach (['draft', 'tindakan', 'revisi', 'berjalan', 'disetujui'] as $tS) {
            if ($cond[$tS] === '1 = 0') { continue; }
            $cS = '(' . $cond[$tS] . ')';
            if (!$semuaUntuk($tS)) { $cS .= " AND " . $this->sqlPeriode($kolomTanggal[$tS], $bulan, $tahun); }
            $bagianSemua[] = '(' . $cS . ')';
        }
        $cond['semua'] = $bagianSemua ? '(' . implode(' OR ', $bagianSemua) . ')' : '1 = 0';
        if (!isset($cond[$tab])) { $tab = 'berjalan'; }

        $dasar = "p.layanan = ?";
        $dasarParams = [$LAY];
        $whereQ = $dasar; $paramsQ = $dasarParams;
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $whereQ .= " AND (p.nomor_po LIKE ? OR p.judul_kegiatan LIKE ? OR c.nmcustomer LIKE ? OR p.nama_perusahaan LIKE ? OR s.nomor_surat LIKE ?" . ($adaDaftarOrder ? " OR p.daftar_order LIKE ?" : "") . $this->sqlCariNoOrderPengujian($adaDaftarOrder) . ")";
            for ($k = 0; $k < ($adaDaftarOrder ? 6 : 5); $k++) { $paramsQ[] = $like; }
            $paramsQ[] = $like;
        }
        $from = "FROM po_kegiatan p
                 LEFT JOIN tb_arsipsurat s ON s.id_arsip = p.id_arsip_surat
                 LEFT JOIN tb_customer c ON c.id_customer = s.id_customer";

        // angka kartu ringkasan (tanpa pencarian & bulan)
        try {
            $sel = [];
            foreach ($tabs as $t) { $sel[] = "SUM(CASE WHEN {$cond[$t]} THEN 1 ELSE 0 END) AS {$t}"; }
            $rc = $this->db->exec("SELECT " . implode(', ', $sel) . ", SUM(CASE WHEN " . ($sembunyiDraft ? "{$stEf} <> 'draft'" : '1 = 1') . " THEN 1 ELSE 0 END) AS total_semua FROM po_kegiatan p WHERE {$dasar}", $this->indeks($dasarParams));
            foreach ($tabs as $t) { $hasil['counts_semua'][$t] = (int) (isset($rc[0][$t]) ? $rc[0][$t] : 0); }
            $hasil['total_semua'] = (int) (isset($rc[0]['total_semua']) ? $rc[0]['total_semua'] : 0);
        } catch (\Throwable $e) {
            error_log('[PO Pengujian UI] gagal menghitung status: ' . $e->getMessage());
        }
        $hasil['counts'] = $hasil['counts_semua'];

        $selF = [];
        foreach ($tabs as $t) {
            $c = $cond[$t];
            if (!$semuaUntuk($t)) { $c .= " AND " . $this->sqlPeriode($kolomTanggal[$t], $bulan, $tahun); }
            $selF[] = "SUM(CASE WHEN ({$c})" . $this->sqlFilterTtd() . " THEN 1 ELSE 0 END) AS {$t}";   // angka tab ikut filter tanda tangan PO
        }
        $where = $whereQ . " AND ({$cond[$tab]})";
        if (!$semuaUntuk($tab)) { $where .= " AND " . $this->sqlPeriode($kolomTanggal[$tab], $bulan, $tahun); }

        $rows = [];
        try {
            $rf = $this->db->exec("SELECT " . implode(', ', $selF) . " {$from} WHERE {$whereQ}", $this->indeks($paramsQ));
            foreach ($tabs as $t) { $hasil['counts'][$t] = (int) (isset($rf[0][$t]) ? $rf[0][$t] : 0); }
            $res = $this->db->exec("SELECT COUNT(*) AS c {$from} WHERE {$where}", $this->indeks($paramsQ));
            $hasil['total'] = (int) (isset($res[0]['c']) ? $res[0]['c'] : 0);
            $rows = $this->db->exec(
                "SELECT p.id, p.layanan, p.nomor_po, p.tanggal_po, " . ($adaTglKirim ? 'p.tanggal_dikirim, ' : '') . "p.judul_kegiatan, p.status, p.order_id, p.created_by, p.created_at, p.updated_at, p.nama_perusahaan, p.jenis," . ($adaDaftarOrder ? ' p.daftar_order,' : '') . "
                        p.status_review, p.dikirim_at, p.reviewed_at, p.revisi_dibaca_at, p.minta_dibaca_at, p.minta_at, p.minta_dari, p.disetujui_at, p.tervalidasi_mitra_at, p.mitra_dibaca_at,
                        p.ppk_status, p.ppk_dibaca_at, p.ppk_validasi_at, p.validasi_keuangan_at,
                        NULL AS nomor_order, NULL AS no_id_order, NULL AS total_nilai_kontrak, NULL AS total_bayar_kontrak, s.nomor_surat, c.nmcustomer, c.pt_cv,
                        {$stEf} AS status_efektif, {$kolomTanggal[$tab]} AS sort_ts
                 {$from}
                 WHERE {$where}
                 ORDER BY {$kolomTanggal[$tab]} DESC, p.id DESC
                 LIMIT " . $limit,
                $this->indeks($paramsQ)
            );
        } catch (\Throwable $e) {
            error_log('[PO Pengujian UI] gagal membaca daftar: ' . $e->getMessage());
            $hasil['total'] = 0; $rows = [];
        }
        if (empty($rows)) { return $hasil; }

        $idUser = [];
        foreach ($rows as $r) { $idUser[] = (int) ($r['created_by'] ?? 0); }
        $namaUser = $this->namaUserSert($idUser);
        $kabalaiBerlaku = \PoRevisiPpkController::kabalaiBerlaku($this->db);

        $semuaLayanan = $this->daftarLayanan();
        $siap = [];
        foreach ($rows as $r) { $r['status'] = $r['status_efektif']; $siap[] = $r; }
        $peta = $this->petakanBarisDaftar($siap, 0, $semuaLayanan, $f3);

        $adaWaktu = function ($v) { $v = trim((string) $v); return $v !== '' && strpos($v, '0000') !== 0 && strtotime($v); };
        $blnId = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        foreach ($peta as $i => $b) {
            $r = $siap[$i];
            $st = (string) $r['status_efektif'];
            $po = $r;
            $k = \petunjuk_operasional\PoAlurLayananController::keadaan($po);
            $b['sort_ts'] = (string) $r['sort_ts'];
            $b['status'] = $st;
            $b['status_review'] = (string) ($r['status_review'] ?? '');
            $b['nama_pembuat'] = isset($namaUser[(int) ($r['created_by'] ?? 0)]) ? $namaUser[(int) $r['created_by']] : '';
            $b['dibuat_beda'] = '';
            $b['tanggal_po'] = ($st === 'draft') ? $b['tanggal_po'] : 'Dibuat ' . ($adaWaktu($r['tanggal_po'] ?? '') ? date('d/m/Y', strtotime((string) $r['tanggal_po'])) : date('d/m/Y', strtotime((string) $r['created_at'])));
            $kirim = !empty($r['dikirim_at']) ? $r['dikirim_at'] : ($r['tanggal_dikirim'] ?? '');
            $b['po_dikirim_at'] = ($st !== 'draft' && $adaWaktu($kirim)) ? (string) $kirim : '';
            $b['hanya_lihat'] = ($peran === 'lain');

            $pos = ['po_revisi' => false, 'posisi_teks' => '', 'posisi_pemegang' => '', 'posisi_kelas' => '', 'panel_jenis' => '', 'panel_label' => '', 'aksi_langsung' => '',
                    'belum_dibaca' => false, 'baca_teks' => '', 'baca_status' => '', 'aksi_mode' => 'modal'];
            $pemegang = '';   // peran pemegang tahap ini
            $b2 = null;       // [kolom jejak baca, penerima, kolom waktu masuk]
            if ($k === 'katim') {
                $dir = ((string) ($r['status_review'] ?? '') === 'direvisi');
                $pos = array_merge($pos, ['posisi_teks' => $dir ? 'Revisi menunggu review' : 'Review Ketua Tim', 'posisi_pemegang' => 'Ketua Tim', 'posisi_kelas' => 'amber', 'panel_label' => 'Review']);
                $pemegang = 'katim'; $b2 = $dir ? ['revisi_dibaca_at', 'Ketua Tim', ''] : ['reviewed_at', 'Ketua Tim', ''];
            } elseif ($k === 'perlu_revisi') {
                $md = (string) ($r['minta_dari'] ?? '');
                $sendiri = \petunjuk_operasional\PoAlurLayananController::katimMengerjakan($po);   // revisi PPK BLU dikerjakan Ketua Tim sendiri
                $namaPegang = $sendiri ? 'Ketua Tim' : 'Tim Kerja';
                $pos = array_merge($pos, ['po_revisi' => true, 'posisi_teks' => 'Perlu revisi PO', 'posisi_pemegang' => $namaPegang . ($md === 'ppk' ? ' (revisi PPK BLU)' : ($md === 'kabalai' ? ' (revisi Kepala Balai)' : '')), 'posisi_kelas' => 'rose', 'panel_label' => 'Buka']);
                $pemegang = $sendiri ? 'katim' : 'tim'; $b2 = ['minta_dibaca_at', $namaPegang, ''];
            } elseif ($k === 'ppk_minta') {
                $pos = array_merge($pos, ['posisi_teks' => 'Revisi PPK BLU: keputusan Ketua Tim', 'posisi_pemegang' => 'Ketua Tim', 'posisi_kelas' => 'rose', 'panel_label' => 'Review']);
                $pemegang = 'katim';
            } elseif ($k === 'mitra') {
                $pos = array_merge($pos, ['posisi_teks' => 'Verifikasi Tim Mitra', 'posisi_pemegang' => 'Tim Mitra', 'posisi_kelas' => 'blue', 'panel_label' => 'Verifikasi']);
                $pemegang = 'mitra'; $b2 = ['mitra_dibaca_at', 'Tim Mitra', 'disetujui_at'];
            } elseif ($k === 'ppk') {
                $pos = array_merge($pos, ['posisi_teks' => 'Verifikasi PPK BLU', 'posisi_pemegang' => 'PPK BLU', 'posisi_kelas' => 'blue', 'panel_label' => 'Verifikasi']);
                $pemegang = 'ppk'; $b2 = ['ppk_dibaca_at', 'PPK BLU', 'tervalidasi_mitra_at'];
            } elseif ($k === 'kabalai') {
                $pos = array_merge($pos, ['posisi_teks' => 'Verifikasi Kepala Balai', 'posisi_pemegang' => 'Kepala Balai', 'posisi_kelas' => 'blue', 'panel_label' => 'Verifikasi']);
                $pemegang = 'kabalai';
            } elseif ($k === 'aktif') {
                $pos = array_merge($pos, ['posisi_teks' => 'PO Aktif', 'posisi_pemegang' => 'Pengerjaan lab dimulai', 'posisi_kelas' => 'emerald']);
            }
            // Kolom Status PO: semua tahap revisi PPK BLU (minta revisi, dikerjakan, hasil revisi menunggu review) tampil "Revisi PPK BLU", sama dengan Daftar PO OPTI
            $revPpk = ($k === 'ppk_minta')
                || ($k === 'perlu_revisi' && (string) ($r['minta_dari'] ?? '') === 'ppk')
                || ($k === 'katim' && (string) ($r['status_review'] ?? '') === 'direvisi' && (string) ($r['minta_dari'] ?? '') === 'ppk');
            if ($revPpk) { $pos['status_po'] = 'Revisi PPK BLU'; $pos['status_po_kelas'] = 'rose'; }
            $bisa = $pemegang !== '' && ($peran === 'superadmin' || $peran === $pemegang);
            if ($bisa) { $pos['panel_jenis'] = 'pg'; }
            else { $pos['panel_label'] = ''; }
            if ($bisa && $k === 'mitra') { $pos['aksi_langsung'] = 'validasi_mitra'; }   // tombol Verifikasi Tim Mitra di baris: popup konfirmasi lalu langsung memverifikasi (tanpa membuka slide)
            if ($b2 !== null && $k !== 'aktif') {
                $tb = trim((string) ($r[$b2[0]] ?? ''));
                if ($tb !== '' && !$adaWaktu($tb)) { $tb = ''; }
                if ($tb !== '' && $b2[2] !== '' && $adaWaktu($r[$b2[2]] ?? '') && strtotime($tb) < strtotime((string) $r[$b2[2]])) { $tb = ''; }
                $pos['baca_status'] = ($tb === '') ? 'belum' : 'sudah';
                $pos['baca_teks'] = ($tb === '') ? 'Belum dibuka ' . $b2[1] : 'Dibuka ' . (int) date('j', strtotime($tb)) . ' ' . $blnId[(int) date('n', strtotime($tb))] . ' ' . date('Y H:i', strtotime($tb));
                $pos['belum_dibaca'] = $bisa && $peran !== 'superadmin' && $tb === '';
            }
            $pos['aksi_mode'] = ($pos['panel_jenis'] !== '') ? 'review' : 'modal';
            if ($peran === 'lain') { $pos['panel_jenis'] = ''; $pos['belum_dibaca'] = false; $pos['aksi_mode'] = 'modal'; $pos['panel_label'] = ''; }
            // Kolom Aksi disamakan dengan Daftar PO OPTI: yang harus merevisi = tombol "Edit PO" (langsung ke halaman edit) + ikon mata (slide);
            // baris yang sedang menunggu tindakan (Review / Verifikasi) hanya satu tombol. PDF dan klip tidak lagi di baris (Unduh PO ada di slide).
            $pos['aksi_ringkas'] = ($pos['aksi_mode'] === 'review');
            $pos['edit_langsung'] = ($pos['aksi_mode'] === 'review' && $k === 'perlu_revisi');
            $hasil['rows'][] = array_merge($b, $pos);
        }
        return $hasil;
    }
}
