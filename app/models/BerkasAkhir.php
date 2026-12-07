<?php
/**
 * BerkasAkhir -- daftar dokumen "hilir" sebuah order untuk tab Berkas di slide PKS, slide Laporan Akhir dan slide BAST:
 *   pks, pks_ttd, laporan_akhir, bast.
 * Bentuk tiap baris sama dengan baris dokumenOrder() di controller PO (kunci, label, ikon, warna, sub, ket, ada, url, badge, kosong,
 * nomor, tanggal, pengirim, file_name, ...) ditambah url_unduh, supaya kartu/baris yang sudah ada bisa memakainya apa adanya.
 * Hanya MEMBACA data (tidak mengubah apa pun). Kompatibel PHP 7.2.
 *
 * $opsi: 'url_pks' (alamat PKS sesuai hak akses peran, biasanya dari Controller::urlPksKartu), 'boleh_ttd' (bool, hak buka PKS bertanda tangan).
 */
class BerkasAkhir
{
    protected static function baris($db, $sql, array $param)
    {
        try {
            $r = $db->exec($sql, $param);
            return (!empty($r) && isset($r[0])) ? $r[0] : array();
        } catch (\Throwable $e) {
            return array();
        }
    }

    protected static function baru($kunci, $label, $ikon, $warna, $sub, $kosong)
    {
        return array('kunci' => $kunci, 'label' => $label, 'ikon' => $ikon, 'warna' => $warna, 'sub' => $sub, 'ket' => '', 'ada' => false,
            'url' => null, 'url_unduh' => null, 'badge' => '', 'kosong' => $kosong, 'nomor' => '', 'tanggal' => '', 'pengirim' => '', 'nominal' => 0,
            'status_respon' => '', 'status_proposal' => '', 'file_name' => '', 'perihal' => '');
    }

    protected static function tglOk($v)
    {
        $v = trim((string) $v);
        return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d H:i:s', strtotime($v)) : '';
    }

    public static function daftar($db, $orderId, $poId = 0, array $opsi = array())
    {
        $base = (string) \Base::instance()->get('BASE');
        $orderId = (int) $orderId;
        $poId = (int) $poId;
        $urlPks = isset($opsi['url_pks']) ? (string) $opsi['url_pks'] : '';
        $bolehTtd = !isset($opsi['boleh_ttd']) || !empty($opsi['boleh_ttd']);
        $hasil = array();

        // ---- 0. PO bertanda tangan (hanya bila diminta lewat opsi 'dengan_po_ttd'; slide PKS dan BAST sudah punya kartu PO sendiri)
        if (!empty($opsi['dengan_po_ttd'])) {
            $pt = ($poId > 0) ? self::baris($db, 'SELECT po_ttd_file, po_ttd_at, po_ttd_nama, po_ttd_oleh_nama FROM po_kegiatan WHERE id = ? LIMIT 1', array(1 => $poId)) : array();
            $pd = self::baru('po_ttd', 'PO Bertanda Tangan', 'bi-file-earmark-text-fill', 'success', 'PO yang sudah ditandatangani Ketua Tim', 'Belum Diunggah');
            if (!empty($pt['po_ttd_file'])) {
                $pd['ada'] = true;
                $pd['url'] = $base . '/order/' . $orderId . '/po-ttd';
                $pd['file_name'] = (string) (isset($pt['po_ttd_nama']) ? $pt['po_ttd_nama'] : '');
                $pd['tanggal'] = self::tglOk(isset($pt['po_ttd_at']) ? $pt['po_ttd_at'] : '');
                $pd['pengirim'] = (string) (isset($pt['po_ttd_oleh_nama']) ? $pt['po_ttd_oleh_nama'] : '');
                $pd['badge'] = 'Sudah di TTD';
                $pd['ket'] = 'PO bertanda tangan telah diunggah Ketua Tim.';
            } else {
                $pd['ket'] = 'Ketua Tim belum mengunggah PO yang sudah ditandatangani.';
            }
            $hasil[] = $pd;
        }

        // ---- 1. Kontrak (PKS) buatan Humas. PKS per order (dibuat sesudah Surat Penawaran DEAL, bisa sebelum PO); penanda lama di PO tetap dibaca.
        $po = ($poId > 0) ? self::baris($db, 'SELECT kontrak_dibuat_at, kontrak_nomor, kontrak_dibuat_oleh_nama FROM po_kegiatan WHERE id = ? LIMIT 1', array(1 => $poId)) : array();
        $kp = array();
        if ($orderId > 0) {
            try { \PksKontrakController::pastikanSkema($db); } catch (\Throwable $e) {}
            $kp = self::baris($db, "SELECT nomor_pks, selesai_at, updated_at FROM pks_kontrak WHERE order_id = ? AND status = 'selesai' ORDER BY id DESC LIMIT 1", array(1 => $orderId));
        }
        $pks = self::baru('pks', 'Kontrak (PKS)', 'bi-journal-text', 'primary', 'Perjanjian Kerja Sama yang dibuat Humas setelah penawaran deal', 'Belum Dibuat');
        $tglPks = !empty($kp) ? self::tglOk(!empty($kp['selesai_at']) ? $kp['selesai_at'] : (isset($kp['updated_at']) ? $kp['updated_at'] : '')) : self::tglOk(isset($po['kontrak_dibuat_at']) ? $po['kontrak_dibuat_at'] : '');
        if ($tglPks !== '' && ($orderId > 0 || $poId > 0)) {
            $pks['ada'] = true;
            $pks['url'] = ($urlPks !== '') ? $urlPks : ($orderId > 0 ? ($base . '/pks/o/' . $orderId . '/form?lihat=1') : ($base . '/pks/' . $poId . '/form?lihat=1'));
            $pks['url_unduh'] = ($urlPks !== '' && substr($urlPks, -6) === '/unduh') ? $urlPks : null;
            $pks['nomor'] = (string) (!empty($kp['nomor_pks']) ? $kp['nomor_pks'] : (isset($po['kontrak_nomor']) ? $po['kontrak_nomor'] : ''));
            $pks['tanggal'] = $tglPks;
            $pks['pengirim'] = (string) (isset($po['kontrak_dibuat_oleh_nama']) && $po['kontrak_dibuat_oleh_nama'] !== '' ? $po['kontrak_dibuat_oleh_nama'] : 'Humas');
            $pks['badge'] = 'PKS Telah Dibuat';
            $pks['ket'] = 'Perjanjian Kerja Sama telah dibuat Humas dan siap dilihat.';
        } else {
            $pks['ket'] = 'Kontrak (PKS) dibuat Humas setelah penawaran deal.';
        }
        $hasil[] = $pks;

        // ---- 2. PKS bertanda tangan (diunggah Tim Mitra / Humas)
        $kt = ($orderId > 0) ? self::baris($db, 'SELECT pks_ttd_file, pks_ttd_nama_file, pks_ttd_at, pks_ttd_oleh_nama FROM pks_kontrak WHERE order_id = ? ORDER BY (status = \'selesai\') DESC, id DESC LIMIT 1', array(1 => $orderId)) : array();
        $ttd = self::baru('pks_ttd', 'PKS Bertanda Tangan Mitra', 'bi-pen-fill', 'success', 'PKS yang sudah ditandatangani klien, diunggah Tim Mitra', 'Belum Diunggah');
        if (!empty($kt['pks_ttd_file']) && $bolehTtd) {
            $ttd['ada'] = true;
            $ttd['url'] = $base . '/pks-mitra/o/' . $orderId . '/ttd';
            $ttd['url_unduh'] = $base . '/pks-mitra/o/' . $orderId . '/ttd?unduh=1';
            $ttd['file_name'] = (string) $kt['pks_ttd_nama_file'];
            $ttd['tanggal'] = self::tglOk(isset($kt['pks_ttd_at']) ? $kt['pks_ttd_at'] : '');
            $ttd['pengirim'] = (string) (isset($kt['pks_ttd_oleh_nama']) ? $kt['pks_ttd_oleh_nama'] : '');
            $ttd['badge'] = 'Sudah di TTD';
            $ttd['ket'] = 'PKS yang sudah ditandatangani klien telah diunggah Tim Mitra.';
        } else {
            $ttd['ket'] = 'Menunggu Tim Mitra mengunggah PKS yang sudah ditandatangani klien.';
        }
        $hasil[] = $ttd;

        // ---- 3. Laporan Akhir (PDF)
        $o = ($orderId > 0) ? self::baris($db, 'SELECT laporan_akhir_file, laporan_akhir_nama, laporan_akhir_selesai_at, laporan_akhir_selesai_oleh, laporan_akhir_ttd_file, laporan_akhir_ttd_nama, laporan_akhir_ttd_at, laporan_akhir_ttd_oleh FROM order_layanan WHERE id = ? LIMIT 1', array(1 => $orderId)) : array();
        $la = self::baru('laporan_akhir', 'Laporan Akhir', 'bi-journal-check', 'amber', 'Laporan hasil pekerjaan (PDF) yang diunggah Ketua Tim / Ketua Pelaksana', 'Belum Diunggah');
        $laFile = trim((string) (isset($o['laporan_akhir_file']) ? $o['laporan_akhir_file'] : ''));
        $laPath = dirname(__DIR__, 2) . '/storage/laporan_akhir/' . $laFile;
        if ($laFile !== '' && basename($laFile) === $laFile && is_file($laPath)) {
            $la['ada'] = true;
            $la['url'] = $base . '/order/' . $orderId . '/laporan-akhir';
            $la['url_unduh'] = $la['url'] . '?unduh=1';
            $la['file_name'] = (string) (!empty($o['laporan_akhir_nama']) ? $o['laporan_akhir_nama'] : $laFile);
            $la['tanggal'] = self::tglOk(isset($o['laporan_akhir_selesai_at']) ? $o['laporan_akhir_selesai_at'] : '');
            $la['pengirim'] = (string) (isset($o['laporan_akhir_selesai_oleh']) ? $o['laporan_akhir_selesai_oleh'] : '');
            $la['badge'] = ($la['tanggal'] !== '') ? 'Selesai' : 'Sudah Diunggah';
            $la['ket'] = 'File laporan akhir pekerjaan telah diunggah.';
        } else {
            $la['ket'] = 'Laporan akhir belum diunggah (wajib diunggah sebelum order bisa diselesaikan).';
        }
        $hasil[] = $la;

        // ---- 3b. Laporan Akhir yang sudah ditandatangani (menyusul, PDF)
        $laT = self::baru('laporan_akhir_ttd', 'Laporan Akhir (sudah TTD)', 'bi-pen', 'amber', 'Laporan akhir yang sudah ditandatangani (PDF), diunggah menyusul setelah order selesai', 'Belum Diunggah');
        $laTFile = trim((string) (isset($o['laporan_akhir_ttd_file']) ? $o['laporan_akhir_ttd_file'] : ''));
        $laTPath = dirname(__DIR__, 2) . '/storage/laporan_akhir/' . $laTFile;
        if ($laTFile !== '' && basename($laTFile) === $laTFile && is_file($laTPath)) {
            $laT['ada'] = true;
            $laT['url'] = $base . '/order/' . $orderId . '/laporan-akhir/ttd';
            $laT['url_unduh'] = $laT['url'] . '?unduh=1';
            $laT['file_name'] = (string) (!empty($o['laporan_akhir_ttd_nama']) ? $o['laporan_akhir_ttd_nama'] : $laTFile);
            $laT['tanggal'] = self::tglOk(isset($o['laporan_akhir_ttd_at']) ? $o['laporan_akhir_ttd_at'] : '');
            $laT['pengirim'] = (string) (isset($o['laporan_akhir_ttd_oleh']) ? $o['laporan_akhir_ttd_oleh'] : '');
            $laT['badge'] = 'Sudah di TTD';
            $laT['ket'] = 'Laporan akhir yang sudah ditandatangani telah diunggah.';
        } else {
            $laT['ket'] = 'Laporan akhir yang sudah ditandatangani belum diunggah (boleh menyusul).';
        }
        $hasil[] = $laT;

        // ---- 4. BAST (Word, tersedia setelah diterbitkan)
        $b = ($orderId > 0) ? self::baris($db, 'SELECT nomor_bast, tanggal_bast, status_bast FROM opti_bast WHERE order_id = ? ORDER BY id DESC LIMIT 1', array(1 => $orderId)) : array();
        $st = (string) (isset($b['status_bast']) ? $b['status_bast'] : '');
        $bs = self::baru('bast', 'Berita Acara Serah Terima (BAST)', 'bi-file-earmark-check-fill', 'indigo', 'Berita acara serah terima hasil pekerjaan kepada mitra', 'Belum Diterbitkan');
        if ($st === 'selesai') {
            $bs['ada'] = true;
            $bs['url'] = $base . '/order/' . $orderId . '/bast/buat?embed=1&lihat=1';   // pratinjau memakai tampilan BAST asli (bukan render file Word, yang kop dan nomornya berantakan)
            $bs['url_unduh'] = $base . '/order/' . $orderId . '/bast/unduh';
            $bs['nomor'] = (string) (isset($b['nomor_bast']) ? $b['nomor_bast'] : '');
            $bs['tanggal'] = self::tglOk(isset($b['tanggal_bast']) ? $b['tanggal_bast'] : '');
            $bs['badge'] = 'BAST Diterbitkan';
            $bs['ket'] = 'BAST telah diterbitkan dan bisa diunduh dalam format Word.';
        } elseif ($st === 'proses_ttd') {
            $bs['ket'] = 'BAST sudah dikirim dan menunggu Humas.';
            $bs['kosong'] = 'Menunggu Humas';
        } elseif ($st !== '') {
            $bs['ket'] = 'BAST masih berupa draft.';
            $bs['kosong'] = 'Masih Draft';
        } else {
            $bs['ket'] = 'BAST belum dibuat.';
        }
        $hasil[] = $bs;

        return $hasil;
    }
}
