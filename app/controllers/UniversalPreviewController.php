<?php

require_once __DIR__ . '/Controller.php';

/**
 * UniversalPreviewController
 *
 * Controller terpusat untuk API Pratinjau Dokumen Bebas Intersepsi Download Manager (IDM).
 * Endpoint: GET /api/doc-preview?url={encoded_doc_url}
 *
 * Mengembalikan JSON:
 * {
 *   "success": true,
 *   "is_pdf": true,
 *   "base64": "...",
 *   "filename": "...",
 *   "mime": "application/pdf"
 * }
 */
class UniversalPreviewController extends Controller
{
    /**
     * Endpoint utama untuk fetch base64 data PDF/Gambar/Dokumen Word
     */
    public function getPreviewData($f3)
    {
        $rawUrl = trim($f3->get('GET.url') ?: '');
        if (empty($rawUrl)) {
            $this->jsonResponse(['success' => false, 'message' => 'Parameter URL dokumen wajib diisi.']);
            return;
        }

        $parsed = parse_url($rawUrl);
        $path = urldecode($parsed['path'] ?? '');
        $query = [];
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $query);
        }

        try {
            // 1. Pola Bukti Pembayaran: /pembayaran/bukti/@id
            if (preg_match('#pembayaran/bukti/(\d+)#i', $path, $m)) {
                $pembayaranId = (int)$m[1];
                $this->handleBuktiPembayaran($pembayaranId);
                return;
            }

            // 2a. Pola Dokumen Deal Surat Penawaran: /surat-penawaran/@id/dokumen-deal/@jenis/preview
            if (preg_match('#(?:surat-penawaran|penawaran)/(\d+)/dokumen-deal/([a-zA-Z0-9_-]+)/preview#i', $path, $m)) {
                $spId = (int)$m[1];
                $jenis = $m[2];
                $this->handleDokumenDeal($spId, $jenis);
                return;
            }

            // 2. Pola Surat Kesanggupan Bayar: /surat-penawaran/@id/surat-kesanggupan/preview ATAU /penawaran/surat-kesanggupan/@id
            if (preg_match('#(?:surat-penawaran|penawaran)/(?:(\d+)/surat-kesanggupan|surat-kesanggupan/(\d+))#i', $path, $m) || preg_match('#surat-kesanggupan/(\d+)#i', $path, $m)) {
                $spId = (int)(!empty($m[1]) ? $m[1] : (!empty($m[2]) ? $m[2] : $m[0]));
                $this->handleSuratKesanggupan($spId);
                return;
            }

            // 2b. [BARU] Pola Lampiran User Surat Penawaran:
            // /order/@id/penawaran/lampiran-user ATAU /surat-penawaran/@id/lampiran-user
            if (preg_match('#(?:surat-penawaran|penawaran|order)/(\d+)/(?:penawaran/)?lampiran-user#i', $path, $m)) {
                $targetId = (int)$m[1];
                $spId = (int)($query['id'] ?? 0);
                $this->handleLampiranUserPenawaran($targetId, $spId);
                return;
            }

            // 2c. Pola Lampiran Surat Penawaran:
            // /surat-penawaran/@id/lampiran ATAU /penawaran/@id/lampiran
            if (preg_match('#(?:surat-penawaran|penawaran)/(\d+)/lampiran#i', $path, $m)) {
                $spId = (int)$m[1];
                $this->handleLampiranPenawaran($spId);
                return;
            }

            // 3b. [BARU] Pola Berkas Proposal Teknis Asli: /order/@id/proposal/file atau /proposal/@id/file
            if (preg_match('#order/(\d+)/proposal/file#i', $path, $m)) {
                $this->handleProposalFile((int)$m[1], true);
                return;
            }
            if (preg_match('#proposal/(\d+)/file#i', $path, $m)) {
                $this->handleProposalFile((int)$m[1], false);
                return;
            }

            // 3. Pola Proposal Teknis: /order/@id/proposal/preview ATAU /proposal/preview/@id
            if (preg_match('#(?:order/(\d+)/proposal(?:/preview)?|proposal/preview/(\d+))#i', $path, $m)) {
                $orderId = (int)(!empty($m[1]) ? $m[1] : $m[2]);
                $this->handleProposal($orderId);
                return;
            }

            // 3c. Pola PO Bertanda Tangan: /order/@id/po-ttd
            if (preg_match('#order/(\d+)/po-ttd#i', $path, $m)) {
                $orderId = (int)$m[1];
                $rowsPo = $this->db->exec("SELECT po_ttd_file FROM po_kegiatan WHERE order_id = ? AND po_ttd_file IS NOT NULL AND po_ttd_file <> '' ORDER BY id DESC LIMIT 1", [1 => $orderId]);
                if (!empty($rowsPo[0]['po_ttd_file'])) {
                    $filePath = $this->resolveFilePath($rowsPo[0]['po_ttd_file'], ['storage/po_ttd', 'uploads/po_ttd']);
                    if ($filePath && is_file($filePath)) {
                        $this->sendFileAsBase64($filePath, 'PO_TTD_Order_' . $orderId);
                        return;
                    }
                }
                $this->jsonResponse(['success' => false, 'message' => 'Berkas PO bertanda tangan belum tersedia atau tidak ditemukan di server.']);
                return;
            }

            // 4. Pola Surat Penawaran: /order/@id/penawaran/(cetak|pdf) ATAU /surat-penawaran/@id/(cetak|pdf)
            if (preg_match('#(?:order/(\d+)/penawaran/(?:cetak|pdf)|surat-penawaran/(\d+)/(?:cetak|pdf)|penawaran/cetak/(\d+))#i', $path, $m)) {
                $isSpRoute = !empty($m[2]);
                $orderOrSpId = (int)(!empty($m[1]) ? $m[1] : (!empty($m[2]) ? $m[2] : $m[3]));
                $spIdExplicit = (int)($query['id'] ?? 0);
                $useKop = !isset($query['kop']) || ($query['kop'] !== '0' && $query['kop'] !== 'tanpa_kop');
                $this->handleSuratPenawaran($orderOrSpId, $spIdExplicit, $useKop, $query, $isSpRoute);
                return;
            }

            // 5. Pola BAST: /order/@id/bast/cetak ATAU /bast/@id/cetak
            if (preg_match('#(?:order/(\d+)/bast/cetak|bast/(\d+)/cetak)#i', $path, $m)) {
                $orderOrBastId = (int)(!empty($m[1]) ? $m[1] : $m[2]);
                $this->handleBast($orderOrBastId);
                return;
            }

            // 6. Pola Berkas Surat Masuk: /surat-masuk/@id/pdf ATAU /order/@id/surat-masuk/pdf ATAU /order/@id/surat-masuk-pdf
            if (preg_match('#order/(\d+)/surat-masuk(?:/pdf|-pdf)?#i', $path, $m)) {
                $orderId = (int)$m[1];
                $this->handleSuratMasukByOrder($orderId);
                return;
            }
            if (preg_match('#surat-masuk/(\d+)(?:/pdf)?#i', $path, $m)) {
                $suratId = (int)$m[1];
                $this->handleSuratMasuk($suratId);
                return;
            }

            // 7. Pola PO Kegiatan Cetak: /po-kegiatan/cetak/@id ATAU /po-kegiatan/@id/cetak ATAU /petunjuk-operasional/pengujian/@id/cetak
            if (preg_match('#(?:po-kegiatan/(?:cetak/(\d+)|(\d+)/cetak)|petunjuk-operasional/pengujian/(\d+)/cetak)#i', $path, $m)) {
                $poId = (int)(!empty($m[1]) ? $m[1] : (!empty($m[2]) ? $m[2] : $m[3]));
                $this->handlePoCetak($poId);
                return;
            }

            // 7b. Pola Arsip Surat Keluar: /arsip-surat-keluar/@id/preview
            if (preg_match('#arsip-surat-keluar/(\d+)(?:/preview)?#i', $path, $m)) {
                $skId = (int)$m[1];
                $this->handleSuratKeluar($skId);
                return;
            }

            // 8. Pola Direct File (misal file proposal, bukti bayar langsung dari URL fisik):
            // /uploads/... atau /storage/... atau .pdf/.jpg
            if (preg_match('#\.(pdf|jpg|jpeg|png|webp|bmp|doc|docx)$#i', $path)) {
                $this->handleDirectFile($path);
                return;
            }

            // Jika pola tidak spesifik, fallback cek apakah URL itu sendiri adalah path file yang tersimpan
            $resolved = $this->resolveFilePath($path);
            if ($resolved && is_file($resolved)) {
                $this->sendFileAsBase64($resolved);
                return;
            }

            $this->jsonResponse(['success' => false, 'message' => 'Pola dokumen tidak dikenali oleh sistem pratinjau.']);
        } catch (\Throwable $e) {
            $this->jsonResponse(['success' => false, 'message' => 'Terjadi kesalahan sistem: ' . $e->getMessage()]);
        }
    }

    /**
     * Berkas Bukti Pembayaran (PDF atau Gambar)
     */
    protected function handleBuktiPembayaran($pembayaranId)
    {
        // Bukti bayar disimpan di tabel opti_pembayaran (kolom bukti_bayar); tabel lama tb_pembayaran sudah tidak dipakai.
        $rows = $this->db->exec('SELECT bukti_bayar FROM opti_pembayaran WHERE id = ?', [1 => $pembayaranId]);
        if (empty($rows) || empty($rows[0]['bukti_bayar'])) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas bukti pembayaran tidak ditemukan di database.']);
            return;
        }

        $rawPath = $rows[0]['bukti_bayar'];
        $filePath = $this->resolveFilePath($rawPath, ['uploads/bukti_bayar', 'storage/pembayaran']);

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik bukti bayar tidak ditemukan di server.']);
            return;
        }

        $this->sendFileAsBase64($filePath, 'Bukti_Pembayaran_' . $pembayaranId);
    }

    /**
     * Berkas 3 Dokumen DEAL Penawaran (Surat Penawaran TTD, Bukti Persetujuan Klien, Surat Kesanggupan).
     */
    protected function handleDokumenDeal($spId, $jenis)
    {
        $colMap = [
            'penawaran_ttd'     => 'file_penawaran_ttd',
            'bukti_persetujuan' => 'file_bukti_persetujuan',
            'surat_kesanggupan' => 'surat_kesanggupan_bayar',
        ];
        $labelMap = [
            'penawaran_ttd'     => 'Surat Penawaran Bertandatangan',
            'bukti_persetujuan' => 'Bukti Persetujuan Klien',
            'surat_kesanggupan' => 'Surat Kesanggupan',
        ];

        if (!isset($colMap[$jenis])) {
            $this->jsonResponse(['success' => false, 'message' => 'Jenis dokumen deal tidak valid: ' . $jenis]);
            return;
        }

        $col = $colMap[$jenis];
        $label = $labelMap[$jenis];

        $rows = $this->db->exec(
            "SELECT id, order_id, nomor_surat, {$col} 
             FROM tb_surat_penawaran 
             WHERE (id = ? OR order_id = ?) AND {$col} IS NOT NULL AND {$col} <> '' 
             ORDER BY id DESC LIMIT 1",
            [1 => $spId, 2 => $spId]
        );

        if (empty($rows) || empty($rows[0][$col])) {
            $this->jsonResponse(['success' => false, 'message' => "Berkas {$label} belum diunggah untuk order/penawaran ini."]);
            return;
        }

        $rawPath = $rows[0][$col];
        $filePath = $this->resolveFilePath($rawPath, [
            'storage/kesanggupan_bayar',
            'uploads/penawaran',
            'uploads/kesanggupan_bayar',
            'public/uploads/kesanggupan_bayar',
            'public/uploads/penawaran'
        ]);

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => "Berkas fisik {$label} tidak ditemukan di server: " . basename($rawPath)]);
            return;
        }

        $docTitle = str_replace(' ', '_', $label) . '_' . ($rows[0]['order_id'] ?? $spId);
        $wordUrl = '/surat-penawaran/' . ($rows[0]['id'] ?? $spId) . '/dokumen-deal/' . $jenis . '/word';
        $this->sendFileAsBase64($filePath, $docTitle, $wordUrl);
    }

    protected function handleSuratKesanggupan($spId)
    {
        $rows = $this->db->exec(
            'SELECT id, order_id, nomor_surat, surat_kesanggupan_bayar 
             FROM tb_surat_penawaran 
             WHERE (id = ? OR order_id = ?) AND surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar <> \'\' 
             ORDER BY id DESC LIMIT 1',
            [1 => $spId, 2 => $spId]
        );
        if (empty($rows) || empty($rows[0]['surat_kesanggupan_bayar'])) {
            $this->jsonResponse(['success' => false, 'message' => 'Surat Kesanggupan Bayar belum diunggah untuk order/penawaran ini.']);
            return;
        }

        $rawPath = $rows[0]['surat_kesanggupan_bayar'];
        $filePath = $this->resolveFilePath($rawPath, ['storage/kesanggupan_bayar', 'uploads/kesanggupan_bayar', 'uploads/penawaran', 'public/uploads/kesanggupan_bayar']);

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik Surat Kesanggupan Bayar tidak ditemukan di server: ' . basename($rawPath)]);
            return;
        }

        $docTitle = 'Surat_Kesanggupan_Bayar_' . ($rows[0]['order_id'] ?? $spId);
        $wordUrl = '/surat-penawaran/' . ($rows[0]['id'] ?? $spId) . '/dokumen-deal/surat_kesanggupan/word';
        $this->sendFileAsBase64($filePath, $docTitle, $wordUrl);
    }

    /**
     * Berkas Surat Penawaran yang tersimpan di server (PDF resmi).
     * Selalu render format PDF terbaru secara konsisten dari satu sumber generator resmi.
     */
    protected function handleLampiranPenawaran($spId)
    {
        $this->handleSuratPenawaran($spId, $spId, true);
    }

    /**
     * Berkas Asli Proposal Teknis (PDF)
     */
    protected function handleProposalFile($propId, $byOrder = false)
    {
        if ($byOrder) {
            $rows = $this->db->exec(
                'SELECT id, order_id, file_proposal, judul_proposal 
                 FROM opti_proposal_riset 
                 WHERE order_id = ? 
                 ORDER BY id DESC LIMIT 1',
                [1 => $propId]
            );
        } else {
            $rows = $this->db->exec(
                'SELECT id, order_id, file_proposal, judul_proposal 
                 FROM opti_proposal_riset 
                 WHERE id = ? 
                 LIMIT 1',
                [1 => $propId]
            );
            if (empty($rows)) {
                $rows = $this->db->exec(
                    'SELECT id, order_id, file_proposal, judul_proposal 
                     FROM opti_proposal_riset 
                     WHERE order_id = ? 
                     ORDER BY id DESC LIMIT 1',
                    [1 => $propId]
                );
            }
        }

        if (empty($rows) || empty($rows[0]['file_proposal'])) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas PDF Proposal Teknis belum diunggah untuk order ini.']);
            return;
        }

        $rawPath = $rows[0]['file_proposal'];
        $filePath = $this->resolveFilePath($rawPath, ['public/uploads/proposals', 'uploads/proposals', 'uploads/proposal', 'uploads/proposal_riset', 'storage/proposal']);

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik Proposal Teknis tidak ditemukan di server: ' . basename($rawPath)]);
            return;
        }

        $docTitle = 'Proposal_Teknis_' . ($rows[0]['order_id'] ?? $propId);
        $this->sendFileAsBase64($filePath, $docTitle);
    }

    /**
     * Berkas Lampiran Tambahan User pada Surat Penawaran (Hal 3+)
     */
    protected function handleLampiranUserPenawaran($targetId, $spIdExplicit = 0)
    {
        $sp = null;
        if ($spIdExplicit > 0) {
            $r = $this->db->exec('SELECT * FROM tb_surat_penawaran WHERE id = ?', [1 => $spIdExplicit]);
            if (!empty($r)) $sp = $r[0];
        }
        if (!$sp) {
            $r = $this->db->exec(
                'SELECT * FROM tb_surat_penawaran 
                 WHERE id = ? OR order_id = ? 
                 ORDER BY (status_respon_klien = \'deal\') DESC, id DESC LIMIT 1',
                [1 => $targetId, 2 => $targetId]
            );
            if (!empty($r)) $sp = $r[0];
        }

        if (empty($sp) || empty($sp['lampiran_user'])) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas lampiran teknis pengguna belum diunggah untuk surat penawaran ini.']);
            return;
        }

        $rawPath = $sp['lampiran_user'];
        $filePath = $this->resolveFilePath($rawPath, ['uploads/penawaran/lampiran', 'uploads/penawaran', 'uploads/lampiran']);

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik lampiran penawaran tidak ditemukan di server: ' . basename($rawPath)]);
            return;
        }

        $this->sendFileAsBase64($filePath, 'Lampiran_Penawaran_' . ($sp['nomor_surat'] ?? $targetId));
    }

    /**
     * Berkas Surat Masuk berdasarkan order_id
     */
    protected function handleSuratMasukByOrder($orderId)
    {
        $rows = $this->db->exec('SELECT id, id_surat_masuk, file_bukti_permohonan, nomor_order, nomor_permintaan FROM order_layanan WHERE id = ?', [1 => $orderId]);
        if (empty($rows)) {
            $this->jsonResponse(['success' => false, 'message' => 'Order tidak ditemukan.']);
            return;
        }

        $order = $rows[0];

        // 1. Jika tertaut dengan registrasi surat masuk loket sekretariat (tb_arsipsurat)
        if (!empty($order['id_surat_masuk'])) {
            $this->handleSuratMasuk((int)$order['id_surat_masuk']);
            return;
        }

        // 2. Jika ada berkas bukti permohonan yang diunggah langsung di order
        if (!empty($order['file_bukti_permohonan'])) {
            $rawPath = $order['file_bukti_permohonan'];
            $filePath = $this->resolveFilePath($rawPath, ['uploads/surat_masuk', 'uploads/permohonan', 'storage/surat_masuk']);

            if ($filePath && is_file($filePath)) {
                $nomor = preg_replace('#[^a-zA-Z0-9_-]+#', '_', $order['nomor_permintaan'] ?: ($order['nomor_order'] ?: $orderId));
                $this->sendFileAsBase64($filePath, 'Surat_Permohonan_' . $nomor);
                return;
            }
        }

        $this->jsonResponse(['success' => false, 'message' => 'Berkas surat permohonan pelanggan belum tersedia untuk order ini.']);
    }

    /**
     * Pratinjau Surat Penawaran Resmi BBSPJIS
     * Render langsung dari Dompdf / generator sistem agar realtime dan bebas intercept download
     */
    protected function handleSuratPenawaran($orderOrSpId, $spIdExplicit = 0, $useKop = true, array $queryParams = [], bool $isSpRoute = false)
    {
        $spController = new SuratPenawaranController();
        $f3 = \Base::instance();

        $spModel = new SuratPenawaran($this->db);
        $orderModel = new OrderLayanan($this->db);

        $order = null;
        $sp = null;

        if ($spIdExplicit > 0) {
            $sp = $spModel->getById($spIdExplicit);
            if ($sp && !empty($sp['order_id'])) {
                $order = $orderModel->getDetail((int)$sp['order_id']);
            }
            if (!$order && $orderOrSpId > 0) {
                $order = $orderModel->getDetail($orderOrSpId);
            }
        } elseif ($isSpRoute) {
            // Route /surat-penawaran/@id/(pdf|cetak) -> @id adalah sp.id (bukan order_id)
            $sp = $spModel->getById($orderOrSpId);
            if ($sp && !empty($sp['order_id'])) {
                $order = $orderModel->getDetail((int)$sp['order_id']);
            }
            if (!$sp) {
                $order = $orderModel->getDetail($orderOrSpId);
                if ($order) {
                    $sp = $spModel->getByOrderId($orderOrSpId);
                }
            }
        } else {
            $order = $orderModel->getDetail($orderOrSpId);
            if ($order) {
                $sp = $spModel->getByOrderId($orderOrSpId);
            } else {
                $sp = $spModel->getById($orderOrSpId);
                if ($sp && !empty($sp['order_id'])) {
                    $order = $orderModel->getDetail((int)$sp['order_id']);
                }
            }
        }

        $orderIdActual = (int)($order['id'] ?? ($sp['order_id'] ?? $orderOrSpId));
        if (!$sp && $order) {
            $sp = [
                'id'                  => 0,
                'order_id'            => (int)$order['id'],
                'nomor_surat'         => 'DRAFT/SPH/' . date('Y'),
                'tanggal_surat'       => date('Y-m-d'),
                'nominal_penawaran'   => (float)($order['estimasi_total_biaya'] ?? 0),
                'perihal'             => 'Penawaran Layanan ' . ($order['layanan_nama'] ?? 'OPTI'),
                'jabatan_penandatangan' => 'Kepala Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa',
                'nama_penandatangan'  => 'Pejabat BBSPJIS',
                'lampiran_user'       => null,
            ];
        }

        if (!$sp) {
            $this->jsonResponse(['success' => false, 'message' => 'Data Surat Penawaran tidak ditemukan.']);
            return;
        }

        // Tentukan apakah gunakan kop surat atau kosongan
        $f3->set('GET.kop', $useKop ? '1' : '0');
        if (!empty($sp['id'])) {
            $f3->set('GET.id', (string)$sp['id']);
        }
        foreach ($queryParams as $k => $v) {
            if ($k !== 'kop' && $k !== 'id') {
                $f3->set('GET.' . $k, (string)$v);
            }
        }

        // Cek jika berkas PDF fisik penawaran resmi sudah di-generate sebelumnya dan match kop mode
        $physicalFile = null;
        if (!empty($sp['file_lampiran'])) {
            $physicalFile = $this->resolveFilePath($sp['file_lampiran'], ['uploads/penawaran']);
        }

        // Selalu render PDF on-the-fly dari generator resmi SuratPenawaranController
        // agar Pratinjau, Unduh PDF, dan Cetak selalu konsisten satu sumber dengan DOCX
        try {
            $pdfContent = $spController->renderPdfString($orderIdActual, $useKop, $queryParams);
        } catch (\Throwable $eCetak) {
            $pdfContent = null;
        }

        // Fallback hanya jika pembuatan PDF dinamis gagal dan berkas fisik ada
        if (empty($pdfContent) && $physicalFile && is_file($physicalFile)) {
            $pdfContent = file_get_contents($physicalFile);
        }

        if (empty($pdfContent)) {
            $this->jsonResponse(['success' => false, 'message' => 'Gagal mengompilasi pratinjau PDF Surat Penawaran.']);
            return;
        }

        $nomorSurat = preg_replace('#[^a-zA-Z0-9_-]+#', '_', $sp['nomor_surat'] ?? 'Draft');
        $wordUrl = !empty($orderIdActual) ? '/order/' . $orderIdActual . '/penawaran/word' : null;

        $this->jsonResponse([
            'success'   => true,
            'is_pdf'    => true,
            'base64'    => base64_encode($pdfContent),
            'filename'  => 'Surat_Penawaran_' . $nomorSurat . ($useKop ? '' : '_TanpaKop') . '.pdf',
            'mime'      => 'application/pdf',
            'word_url'  => $wordUrl,
        ]);
    }

    /**
     * Pratinjau Proposal Teknis (Word/PDF)
     */
    protected function handleProposal($orderId)
    {
        $rows = $this->db->exec(
            "SELECT * FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1",
            [1 => (int)$orderId]
        );
        $prop = !empty($rows) ? $rows[0] : null;

        if (!$prop) {
            $this->jsonResponse(['success' => false, 'message' => 'Proposal Teknis untuk order ini belum dibuat.']);
            return;
        }

        // Jika ada file proposal yang diupload (format PDF/Docx)
        if (!empty($prop['file_proposal'])) {
            $filePath = $this->resolveFilePath($prop['file_proposal'], ['public/uploads/proposals', 'uploads/proposals', 'uploads/proposal', 'uploads/proposal_riset', 'storage/proposal']);
            if ($filePath && is_file($filePath)) {
                $this->sendFileAsBase64($filePath, 'Proposal_Teknis_Order_' . $orderId);
                return;
            }
        }

        // Jika tidak ada berkas fisik, fallback ke endpoint download Word proposal teknis
        $this->jsonResponse([
            'success'   => true,
            'is_pdf'    => false,
            'is_word'   => true,
            'filename'  => 'Proposal_Teknis_' . (!empty($prop['nomor_proposal']) ? preg_replace('#[^a-zA-Z0-9_-]+#', '_', $prop['nomor_proposal']) : 'Order_' . $orderId) . '.docx',
            'word_url'  => '/order/' . $orderId . '/proposal/word',
            'ext'       => 'docx',
        ]);
    }

    /**
     * Pratinjau BAST
     */
    protected function handleBast($orderOrBastId)
    {
        $bastModel = new OptiBast($this->db);
        $orderModel = new OrderLayanan($this->db);

        $order = $orderModel->getDetail($orderOrBastId);
        $bast = null;
        if ($order) {
            $bast = $bastModel->getByOrderId($orderOrBastId);
        } else {
            $bast = $bastModel->getById($orderOrBastId);
        }

        if (!$bast) {
            $this->jsonResponse(['success' => false, 'message' => 'Data BAST belum diterbitkan untuk order ini.']);
            return;
        }

        $bastController = new OptiBastController();
        $f3 = \Base::instance();

        ob_start();
        $previousErrorHandler = set_error_handler(function($errno, $errstr) { return true; });
        try {
            $bastController->cetak($f3, ['id' => (int)$bast['id']]);
            $pdfContent = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            $pdfContent = null;
        } finally {
            if ($previousErrorHandler !== null) set_error_handler($previousErrorHandler);
            else restore_error_handler();
        }

        if (empty($pdfContent)) {
            $this->jsonResponse(['success' => false, 'message' => 'Gagal merender dokumen BAST.']);
            return;
        }

        $nomorBast = preg_replace('#[^a-zA-Z0-9_-]+#', '_', $bast['nomor_bast'] ?? 'BAST');
        $this->jsonResponse([
            'success'   => true,
            'is_pdf'    => true,
            'base64'    => base64_encode($pdfContent),
            'filename'  => 'BAST_' . $nomorBast . '.pdf',
            'mime'      => 'application/pdf',
        ]);
    }

    /**
     * Pratinjau Surat Masuk Resmi Loket Sekretariat (tb_arsipsurat)
     */
    protected function handleSuratMasuk($suratId)
    {
        $surat = null;
        try {
            $repo = new \SuratMasukRepository($this->db, $this->dbSekretariat);
            $surat = $repo->getSuratById((int)$suratId);
        } catch (\Throwable $eRepo) {
            error_log('[UniversalPreviewController::handleSuratMasuk] ' . $eRepo->getMessage());
        }

        if (!$surat) {
            $dbSekre = $this->dbSekretariat ?: $this->db;
            try {
                $rows = $dbSekre->exec(
                    "SELECT a.*, a.id_arsip AS id, a.nama_berkas AS file_path, a.nomor_surat,
                            COALESCE(c.nmcustomer, 'Instansi / Perusahaan') AS pengirim,
                            c.pt_cv, COALESCE(c.alamatcustomer, '-') AS alamat_pengirim,
                            COALESCE(NULLIF(a.kontak_person, ''), NULLIF(c.contactperson, ''), '-') AS pic_pengirim,
                            COALESCE(NULLIF(a.hp_kontakperson, ''), NULLIF(c.nohpcontactperson, ''), '-') AS no_telp_pengirim,
                            COALESCE(NULLIF(a.email_kontakperson, ''), NULLIF(c.emailcustomer, ''), '-') AS email_pengirim
                     FROM tb_arsipsurat a
                     LEFT JOIN tb_customer c ON a.id_customer = c.id_customer
                     WHERE a.id_arsip = ? LIMIT 1",
                    [1 => (int)$suratId]
                );
                if (!empty($rows)) {
                    $surat = $rows[0];
                }
            } catch (\Throwable $t) {}
        }

        // Fallback jika ID yang dikirim merupakan ID order
        if (!$surat) {
            $ordRows = $this->db->exec(
                "SELECT id, id_surat_masuk, file_bukti_permohonan, nomor_order, nomor_permintaan 
                 FROM order_layanan 
                 WHERE id = ? OR id_surat_masuk = ? LIMIT 1",
                [1 => $suratId, 2 => $suratId]
            );
            if (!empty($ordRows)) {
                $ord = $ordRows[0];
                if (!empty($ord['id_surat_masuk']) && (int)$ord['id_surat_masuk'] !== (int)$suratId) {
                    $this->handleSuratMasuk((int)$ord['id_surat_masuk']);
                    return;
                }
                if (!empty($ord['file_bukti_permohonan'])) {
                    $filePath = $this->resolveFilePath($ord['file_bukti_permohonan'], ['uploads/surat_masuk', 'uploads/permohonan', 'storage/surat_masuk']);
                    if ($filePath && is_file($filePath)) {
                        $this->sendFileAsBase64($filePath, 'Surat_Permohonan_' . ($ord['nomor_permintaan'] ?: $suratId));
                        return;
                    }
                }
            }
        }

        if (!$surat) {
            $this->jsonResponse(['success' => false, 'message' => 'Data surat permohonan / surat masuk tidak ditemukan di sistem.']);
            return;
        }

        $rawPath = trim((string)($surat['file_path'] ?? ($surat['nama_berkas'] ?? '')));
        if (empty($rawPath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik surat permohonan belum diunggah oleh sekretaris di tabel arsip (tb_arsipsurat).']);
            return;
        }

        $filePath = $this->resolveFilePath($rawPath, ['uploads/surat_masuk', 'public/uploads/surat_masuk', 'storage/surat_masuk', 'uploads/permohonan']);

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik surat masuk tidak ditemukan di server: ' . basename($rawPath)]);
            return;
        }

        $nomorSurat = preg_replace('#[^a-zA-Z0-9_-]+#', '_', $surat['nomor_surat'] ?? ('Surat_' . $suratId));
        $this->sendFileAsBase64($filePath, 'Surat_Masuk_' . $nomorSurat);
    }

    /**
     * Pratinjau Arsip Surat Keluar (dari tb_surat_keluar)
     */
    protected function handleSuratKeluar($skId)
    {
        $rows = $this->db->exec(
            "SELECT sk.*, c.nmcustomer, c.pt_cv 
             FROM sil2020.tb_surat_keluar sk
             LEFT JOIN sil2020.tb_customer c ON sk.id_customer = c.id_customer
             WHERE sk.id_surat_keluar = ? LIMIT 1",
            [1 => $skId]
        );

        if (empty($rows)) {
            $this->jsonResponse(['success' => false, 'message' => 'Data Surat Keluar tidak ditemukan di arsip sekretariat.']);
            return;
        }

        $sk = $rows[0];
        $berkas = trim($sk['nama_berkas_surat_keluar'] ?? '');
        $root = dirname(__DIR__, 2);

        $filePath = null;
        if (!empty($berkas)) {
            $kandidatPath = [
                $root . '/' . ltrim($berkas, '/\\'),
                $root . '/public/' . ltrim($berkas, '/\\'),
                $root . '/storage/kesanggupan_bayar/' . basename($berkas),
                $root . '/uploads/penawaran/' . basename($berkas),
                $root . '/storage/' . ltrim($berkas, '/\\'),
            ];
            foreach ($kandidatPath as $kp) {
                if (is_file($kp)) {
                    $filePath = $kp;
                    break;
                }
            }
        }

        // Jika fisik berkas belum diunggah atau tidak ditemukan, generate berkas pratinjau surat keluar via FPDF
        if (!$filePath || !is_file($filePath)) {
            $filePath = $this->generateFallbackPdfSuratKeluar($sk);
        }

        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas fisik surat penawaran keluar tidak ditemukan di server.']);
            return;
        }

        $nomorClean = preg_replace('#[^a-zA-Z0-9_-]+#', '_', $sk['no_surat'] ?? ('Surat_Keluar_' . $skId));
        $this->sendFileAsBase64($filePath, 'Surat_Penawaran_' . $nomorClean);
    }

    /**
     * Fallback generator PDF Surat Keluar jika berkas scan/upload belum diunggah
     */
    protected function generateFallbackPdfSuratKeluar(array $sk)
    {
        try {
            $fpdfPath = dirname(__DIR__, 2) . '/app/helpers/fpdf/fpdf.php';
            if (!file_exists($fpdfPath)) {
                return null;
            }
            require_once $fpdfPath;

            $pdf = new \FPDF('P', 'mm', 'A4');
            $pdf->SetMargins(20, 15, 20);
            $pdf->AddPage();

            // Kop Surat Resmi Balai
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->Cell(0, 6, 'KEMENTERIAN PERINDUSTRIAN REPUBLIK INDONESIA', 0, 1, 'C');
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(0, 5, 'BALAI BESAR STANDARDISASI DAN PELAYANAN JASA INDUSTRI SELULOSA', 0, 1, 'C');
            $pdf->SetFont('Arial', '', 8);
            $pdf->Cell(0, 4, 'Jl. Raya Dayeuhkolot No. 132 Bandung 40258 | Telp. (022) 5202871', 0, 1, 'C');
            $pdf->Ln(2);
            $pdf->SetLineWidth(0.8);
            $pdf->Line(20, $pdf->GetY(), 190, $pdf->GetY());
            $pdf->SetLineWidth(0.2);
            $pdf->Line(20, $pdf->GetY() + 0.8, 190, $pdf->GetY() + 0.8);
            $pdf->Ln(6);

            // Metadata Surat
            $pdf->SetFont('Arial', '', 9.5);
            $tgl = !empty($sk['tanggal_surat']) ? date('d F Y', strtotime($sk['tanggal_surat'])) : date('d F Y');
            $pdf->Cell(120, 5, 'Nomor   : ' . ($sk['no_surat'] ?: '-'), 0, 0);
            $pdf->Cell(50, 5, 'Bandung, ' . $tgl, 0, 1, 'R');
            $pdf->Cell(120, 5, 'Lampiran: 1 (satu) Berkas', 0, 1);
            $pdf->Cell(120, 5, 'Perihal : ' . ($sk['perihal_surat'] ?: 'Penawaran Layanan Jasa OPTI'), 0, 1);
            $pdf->Ln(5);

            $customerNama = trim(($sk['pt_cv'] ? $sk['pt_cv'] . ' ' : '') . ($sk['nmcustomer'] ?: ''));
            if (empty($customerNama)) {
                $customerNama = $sk['jabatan_surat'] ?: 'Pimpinan Perusahaan / Instansi';
            }

            $pdf->Cell(0, 5, 'Kepada Yth.', 0, 1);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(0, 5, $customerNama, 0, 1);
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->Cell(0, 5, 'Di Tempat', 0, 1);
            $pdf->Ln(5);

            $pdf->MultiCell(0, 5.5, "Dengan hormat,\n\nSehubungan dengan surat permohonan kerjasama yang telah diajukan, bersama ini kami sampaikan Surat Penawaran Pelayanan Jasa Optimalisasi Pemanfaatan Teknologi Industri (OPTI) dari Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa (BBSPJIS).\n\nDemikian surat penawaran ini kami sampaikan, atas perhatian dan kerjasama yang baik kami ucapkan terima kasih.");
            $pdf->Ln(15);

            $pdf->Cell(110, 5, '', 0, 0);
            $pdf->MultiCell(60, 5, "Kepala Balai Besar,\n\n\n\n\n( Pejabat Berwenang BBSPJIS )\nNIP. ....................................", 0, 'C');

            $tmpFile = tempnam(sys_get_temp_dir(), 'sk_pdf_') . '.pdf';
            $pdf->Output('F', $tmpFile);
            return $tmpFile;
        } catch (\Throwable $e) {
            error_log('[generateFallbackPdfSuratKeluar] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Generator fallback berkas PDF surat masuk berstandar resmi balai
     */
    protected function generateFallbackPdfSuratMasuk(array $surat)
    {
        try {
            $fpdfPath = dirname(__DIR__, 2) . '/app/helpers/fpdf/fpdf.php';
            if (!file_exists($fpdfPath)) {
                return null;
            }
            require_once $fpdfPath;

            $pdf = new \FPDF('P', 'mm', 'A4');
            $pdf->SetMargins(20, 15, 20);
            $pdf->AddPage();

            // 1. KOP SURAT
            $pdf->SetFont('Arial', 'B', 13);
            $pdf->SetTextColor(0, 0, 0);
            $namaPt = strtoupper((!empty($surat['pt_cv']) ? $surat['pt_cv'] . ' ' : '') . ($surat['pengirim'] ?? 'INSTANSI PEMOHON'));
            $pdf->Cell(0, 6, $namaPt, 0, 1, 'C');
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(50, 50, 50);
            $pdf->Cell(0, 4.5, 'PRODUSEN & JASA INDUSTRI TEKNOLOGI', 0, 1, 'C');
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetTextColor(70, 70, 70);
            $pdf->Cell(0, 4, (!empty($surat['alamat_pengirim']) ? $surat['alamat_pengirim'] : 'Kawasan Industri Terpadu, Indonesia') . ' | Telp: ' . (!empty($surat['no_telp_pengirim']) ? $surat['no_telp_pengirim'] : '-'), 0, 1, 'C');
            $pdf->Ln(2);
            $pdf->SetDrawColor(0, 0, 0);
            $pdf->SetLineWidth(0.8);
            $pdf->Line(20, $pdf->GetY(), 190, $pdf->GetY());
            $pdf->SetLineWidth(0.2);
            $pdf->Line(20, $pdf->GetY() + 0.8, 190, $pdf->GetY() + 0.8);
            $pdf->Ln(5);

            // 2. METADATA
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->Cell(20, 5, 'Nomor', 0, 0);
            $pdf->Cell(4, 5, ':', 0, 0);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(80, 5, $surat['nomor_surat'] ?? '-', 0, 0);
            $pdf->SetFont('Arial', '', 9.5);
            $tglSurat = !empty($surat['tanggal_surat']) ? date('d F Y', strtotime($surat['tanggal_surat'])) : date('d F Y');
            $pdf->Cell(0, 5, 'Bandung, ' . $tglSurat, 0, 1, 'R');

            $pdf->Cell(20, 5, 'Lampiran', 0, 0);
            $pdf->Cell(4, 5, ':', 0, 0);
            $pdf->Cell(0, 5, '1 (satu) berkas spesifikasi teknis', 0, 1);

            $pdf->Cell(20, 5, 'Hal', 0, 0);
            $pdf->Cell(4, 5, ':', 0, 0);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->MultiCell(0, 5, $surat['perihal'] ?? 'Permohonan Kerjasama Layanan OPTI', 0, 'L');
            $pdf->Ln(4);

            // 3. TUJUAN
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->Cell(0, 4.5, 'Kepada Yth.', 0, 1);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(0, 4.5, 'Kepala Balai Besar Standardisasi dan Pelayanan Jasa Industri Selulosa (BBSPJIS)', 0, 1);
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->Cell(0, 4.5, 'Kementerian Perindustrian Republik Indonesia', 0, 1);
            $pdf->Cell(0, 4.5, 'Jl. Raya Dayeuhkolot No. 132, Bandung, Jawa Barat 40258', 0, 1);
            $pdf->Ln(4);

            // 4. PEMBUKA
            $pdf->Cell(0, 5, 'Dengan hormat,', 0, 1);
            $pdf->MultiCell(0, 5, "Sehubungan dengan rencana pengujian mutu dan optimalisasi proses industri, bersama ini kami mengajukan permohonan kerjasama pelaksanaan Layanan Optimalisasi Teknologi Industri (OPTI) dengan rincian sebagai berikut:", 0, 'J');
            $pdf->Ln(3);

            // 5. DATA BERSTRUKTUR
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(0, 5, '1. Data Pemohon / Instansi:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'a. Nama Perusahaan', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->Cell(0, 4.8, $namaPt, 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'b. Alamat', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->MultiCell(0, 4.8, !empty($surat['alamat_pengirim']) ? $surat['alamat_pengirim'] : 'Kawasan Industri Terpadu, Indonesia', 0, 'L');
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'c. Narahubung / PIC', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->Cell(0, 4.8, !empty($surat['pic_pengirim']) ? $surat['pic_pengirim'] : 'Penanggung Jawab Teknis', 0, 1);
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'd. Telepon & Email', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->Cell(0, 4.8, (!empty($surat['no_telp_pengirim']) ? $surat['no_telp_pengirim'] : '-') . ' / ' . (!empty($surat['email_pengirim']) ? $surat['email_pengirim'] : '-'), 0, 1);
            $pdf->Ln(2);

            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(0, 5, '2. Rincian Kebutuhan Layanan OPTI:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'a. Judul Kegiatan', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->MultiCell(0, 4.8, $surat['perihal'] ?? 'Kajian Teknis & Evaluasi Industri', 0, 'L');
            $pdf->SetFont('Arial', '', 9);
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'b. Layanan Dimohon', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->Cell(0, 4.8, 'Layanan Optimalisasi Teknologi Industri (OPTI)', 0, 1);
            $pdf->Cell(8, 4.8, '', 0, 0);
            $pdf->Cell(38, 4.8, 'c. Ruang Lingkup', 0, 0);
            $pdf->Cell(4, 4.8, ':', 0, 0);
            $pdf->MultiCell(0, 4.8, 'Kajian Teknis, Karakterisasi Laboratorium & Penerbitan Sertifikat / Laporan Hasil Pengujian Resmi Balai', 0, 'L');
            $pdf->Ln(3);

            // 6. PENUTUP
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->MultiCell(0, 4.8, "Demikian surat permohonan ini kami sampaikan. Kami berharap dapat segera menerima Tinjauan Kelayakan Permintaan serta Surat Penawaran Biaya resmi dari BBSPJIS. Atas perhatian dan kerjasama Bapak/Ibu, kami ucapkan terima kasih.", 0, 'J');
            $pdf->Ln(5);

            // 7. TTD
            $pdf->SetX(110);
            $pdf->Cell(80, 4.5, 'Hormat kami,', 0, 1, 'C');
            $pdf->SetX(110);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(80, 4.5, $namaPt, 0, 1, 'C');
            $pdf->Ln(2);
            $pdf->SetX(125);
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->SetTextColor(90, 90, 90);
            $pdf->Cell(50, 4, '[ TTD & STEMPEL RESMI ]', 1, 1, 'C');
            $pdf->SetTextColor(0, 0, 0);
            $pdf->Ln(8);
            $pdf->SetX(110);
            $pdf->SetFont('Arial', 'BU', 9.5);
            $pdf->Cell(80, 4.5, !empty($surat['pic_pengirim']) ? $surat['pic_pengirim'] : 'Pimpinan Perusahaan', 0, 1, 'C');
            $pdf->SetX(110);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->Cell(80, 4, 'Direktur', 0, 1, 'C');

            $uploadDir = dirname(__DIR__, 2) . '/public/uploads/surat_masuk';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);
            $suratId = (int)($surat['id'] ?? ($surat['id_arsip'] ?? 0));
            $tempPath = $uploadDir . '/Surat_Masuk_' . $suratId . '.pdf';
            $pdf->Output('F', $tempPath);
            return $tempPath;
        } catch (\Throwable $eGen) {
            error_log('[UniversalPreviewController::generateFallbackPdfSuratMasuk] ' . $eGen->getMessage());
            return null;
        }
    }

    /**
     * Pratinjau PO Kegiatan
     */
    protected function handlePoCetak($poId)
    {
        $f3 = \Base::instance();
        $pdfContent = null;
        $filename = 'PO_Kegiatan_' . $poId . '.pdf';

        try {
            require_once dirname(__DIR__) . '/controllers/PoKegiatanController.php';
            require_once dirname(__DIR__) . '/models/PoKegiatan.php';
            require_once dirname(__DIR__) . '/models/OrderLayanan.php';

            $poModel = new \PoKegiatan($this->db);
            $poModel->load(['id = ?', (int)$poId]);

            if (!$poModel->dry()) {
                $orderModel = new \OrderLayanan($this->db);
                $orderData = $orderModel->getDetail((int)$poModel->order_id);

                $ctl = new \PoKegiatanController();
                $refClass = new \ReflectionClass($ctl);
                $siapkanMethod = $refClass->getMethod('siapkanDataPo');
                $siapkanMethod->setAccessible(true);
                $poData = $siapkanMethod->invoke($ctl, $poModel, $orderData);

                foreach (['dasar_lines', 'tujuan_lines', 'ruang_lingkup_deskripsi_lines', 'alat_bahan_lines', 'metoda_lines'] as $kunciLines) {
                    if (empty($poData[$kunciLines]) || !is_array($poData[$kunciLines])) { continue; }
                    foreach ($poData[$kunciLines] as $i => $baris) {
                        $t = (string) ($baris['teks'] ?? '');
                        $kosong = '(?:\s|&nbsp;|\x{00A0}|<br\s*\/?>|<p[^>]*>\s*(?:&nbsp;|<br\s*\/?>|\s)*<\/p>)+';
                        $t = preg_replace('/^' . $kosong . '/iu', '', $t);
                        $t = preg_replace('/' . $kosong . '$/iu', '', $t);
                        $poData[$kunciLines][$i]['teks'] = $t;
                    }
                }

                $f3->set('order', $orderData ?: null);
                $f3->set('po', $poData);
                $html = \Template::instance()->render('katim_kerja/po-kegiatan/cetak_pdf.html');

                $options = new \Dompdf\Options();
                $options->set('isRemoteEnabled', false);
                $options->set('defaultFont', 'Times-Roman');
                $dompdf = new \Dompdf\Dompdf($options);
                $dompdf->loadHtml($html);
                $dompdf->setPaper('A4', 'portrait');
                $dompdf->render();

                $sudahFinalMethod = $refClass->getMethod('poSudahFinal');
                $sudahFinalMethod->setAccessible(true);
                $final = $sudahFinalMethod->invoke($ctl, (int)$poModel->id);

                if (!$final) {
                    $watermarkMethod = $refClass->getMethod('pasangWatermarkDraft');
                    $watermarkMethod->setAccessible(true);
                    $watermarkMethod->invoke($ctl, $dompdf);
                }

                $pdfContent = $dompdf->output();
                $filename = 'PO-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $poData['nomor_po'] ?? $poModel->id) . ($final ? '' : '-DRAFT') . '.pdf';
            }
        } catch (\Throwable $e) {
            error_log('[UniversalPreviewController::handlePoCetak] ' . $e->getMessage());
            $pdfContent = null;
        }

        if (empty($pdfContent)) {
            $this->jsonResponse(['success' => false, 'message' => 'Gagal merender lembar PO Kegiatan.']);
            return;
        }

        $this->jsonResponse([
            'success'   => true,
            'is_pdf'    => true,
            'base64'    => base64_encode($pdfContent),
            'filename'  => $filename,
            'mime'      => 'application/pdf',
        ]);
    }
    protected function handleDirectFile($rawPath)
    {
        $filePath = $this->resolveFilePath($rawPath);
        if (!$filePath || !is_file($filePath)) {
            $this->jsonResponse(['success' => false, 'message' => 'Berkas dokumen fisik tidak ditemukan di server: ' . basename($rawPath)]);
            return;
        }

        $this->sendFileAsBase64($filePath);
    }

    /**
     * Helper resolusi path file relatif / absolut agar aman dan cross-platform
     */
    protected function resolveFilePath($rawPath, $fallbackDirs = [])
    {
        if (empty($rawPath)) return null;

        $appRoot = str_replace('\\', '/', dirname(__DIR__, 2));
        $root = rtrim(str_replace('\\', '/', $this->f3->get('ROOT') ?: $appRoot), '/');
        $clean = ltrim(urldecode(str_replace('\\', '/', $rawPath)), '/');

        // Bersihkan prefix URL folder seperti /Mini OPTI Tracker/ atau /Mini%20OPTI%20Tracker/
        $clean = preg_replace('#^(?:silopti/|Mini[\s_]OPTI[\s_]Tracker/|public/|htdocs/)+#i', '', $clean);
        $clean = ltrim($clean, '/');
        $basename = basename($clean);

        $candidates = [
            $appRoot . '/' . $clean,
            $appRoot . '/public/' . $clean,
            $appRoot . '/' . ltrim($rawPath, '/'),
            $root . '/' . $clean,
            $root . '/public/' . $clean,
            $root . '/' . ltrim($rawPath, '/'),
            $rawPath,
        ];

        // Berkas lama: sebagian modul (mis. upload proposal) masih menulis ke folder XAMPP lama. Dicari juga di sana supaya pratinjau tidak gagal.
        $legacyRoot = 'c:/xampp/htdocs/silopti';
        $candidates[] = $legacyRoot . '/' . $clean;
        $candidates[] = $legacyRoot . '/public/' . $clean;
        $candidates[] = $legacyRoot . '/' . ltrim($rawPath, '/');

        foreach ($fallbackDirs as $dir) {
            $cleanDir = trim($dir, '/');
            $candidates[] = $legacyRoot . '/public/' . $cleanDir . '/' . $basename;
            $candidates[] = $legacyRoot . '/' . $cleanDir . '/' . $basename;
            $candidates[] = $appRoot . '/' . $cleanDir . '/' . $basename;
            $candidates[] = $appRoot . '/public/' . $cleanDir . '/' . $basename;
            $candidates[] = $root . '/' . $cleanDir . '/' . $basename;
            $candidates[] = $root . '/public/' . $cleanDir . '/' . $basename;
        }

        foreach ($candidates as $c) {
            $norm = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $c);
            if (is_file($norm)) {
                return $norm;
            }
        }

        return null;
    }

    /**
     * POST /preview/temp-word
     * Konversi berkas Word (.doc/.docx) sementara ke PDF untuk pratinjau sebelum unggah.
     */
    public function previewTempWord($f3)
    {
        $this->requireLogin();

        $up = isset($_FILES['file']) ? $_FILES['file'] : null;
        if (!$up || (int)($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($up['tmp_name'])) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'Berkas tidak valid atau gagal diunggah.']);
            exit;
        }

        $ext = strtolower(pathinfo((string)$up['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['doc', 'docx'], true)) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'Hanya berkas Word (.doc / .docx) yang didukung.']);
            exit;
        }

        if ((int)($up['size'] ?? 0) > 10 * 1024 * 1024) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'Ukuran berkas maksimal 10 MB.']);
            exit;
        }

        $tmpDir = rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/') . '/tmp/preview_word';
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0777, true);
        }

        $token   = 'pv_' . time() . '_' . bin2hex(random_bytes(4));
        $tmpWord = $tmpDir . '/' . $token . '.' . $ext;
        $tmpPdf  = $tmpDir . '/' . $token . '.pdf';

        if (!move_uploaded_file($up['tmp_name'], $tmpWord)) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'Gagal menyimpan berkas sementara.']);
            exit;
        }

        $pdfPath = $this->convertWordToPdf($tmpWord);
        if (!$pdfPath || !is_file($pdfPath) || filesize($pdfPath) === 0) {
            $ps1 = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/helpers/convert_docx_to_pdf.ps1';
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' && is_file($ps1)) {
                $cmd = 'powershell -NoProfile -ExecutionPolicy Bypass -File '
                    . escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, $ps1))
                    . ' -docxPath ' . escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, $tmpWord))
                    . ' -pdfPath ' . escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, $tmpPdf))
                    . ' 2>&1';
                @exec($cmd, $psOut, $psCode);
                if (is_file($tmpPdf) && filesize($tmpPdf) > 0) {
                    $pdfPath = $tmpPdf;
                }
            }
        }

        @unlink($tmpWord);

        if (!$pdfPath || !is_file($pdfPath) || filesize($pdfPath) === 0) {
            @unlink($tmpPdf);
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => 'Konversi Word ke PDF tidak tersedia di server.']);
            exit;
        }

        $pdfBytes = file_get_contents($pdfPath);
        @unlink($pdfPath);
        if ($pdfPath !== $tmpPdf && is_file($tmpPdf)) {
            @unlink($tmpPdf);
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'     => true,
            'base64' => base64_encode($pdfBytes),
        ]);
        exit;
    }

    /**
     * Konversi berkas Word (.doc/.docx) menjadi PDF di server secara background menggunakan LibreOffice/soffice.
     * Hasil PDF disimpan di direktori cache untuk pemanggilan berikutnya yang instan.
     */
    protected function convertWordToPdf($filePath)
    {
        $appRoot = str_replace('\\', '/', dirname(__DIR__, 2));
        $cacheDir = $appRoot . '/storage/cache/doc_pdf';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0777, true);
        }

        $fileHash = md5($filePath . '|' . @filemtime($filePath) . '|' . @filesize($filePath));
        $cachedPdf = $cacheDir . '/' . pathinfo($filePath, PATHINFO_FILENAME) . '_' . substr($fileHash, 0, 8) . '.pdf';

        if (is_file($cachedPdf) && filesize($cachedPdf) > 0) {
            return $cachedPdf;
        }

        // Cari lokasi binary soffice (LibreOffice)
        // SOFFICE_PATH (config.ini / env) lebih dulu, lalu lokasi umum Windows & Linux, terakhir cari lewat PATH
        // ("where" di Windows, "command -v" di Linux/Mac).
        $sofficeCandidates = [];
        $cfgSoffice = $this->f3->get('SOFFICE_PATH');
        if (is_string($cfgSoffice) && $cfgSoffice !== '') { $sofficeCandidates[] = $cfgSoffice; }
        $envSoffice = getenv('SOFFICE_PATH');
        if (is_string($envSoffice) && $envSoffice !== '') { $sofficeCandidates[] = $envSoffice; }
        foreach ([
            'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
            'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            '/usr/bin/soffice', '/usr/bin/libreoffice', '/usr/local/bin/soffice', '/opt/libreoffice/program/soffice',
            '/Applications/LibreOffice.app/Contents/MacOS/soffice',
        ] as $lokasi) { $sofficeCandidates[] = $lokasi; }

        $sofficeBin = null;
        foreach ($sofficeCandidates as $bin) {
            if (is_file($bin)) { $sofficeBin = $bin; break; }
        }
        if (!$sofficeBin && function_exists('exec')) {
            $adaWin = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
            foreach (['soffice', 'libreoffice'] as $nama) {
                $out = [];
                @exec(($adaWin ? 'where ' : 'command -v ') . escapeshellarg($nama) . ($adaWin ? ' 2>NUL' : ' 2>/dev/null'), $out);
                if (!empty($out[0]) && is_file(trim($out[0]))) { $sofficeBin = trim($out[0]); break; }
            }
        }

        if (!$sofficeBin) {
            return null;
        }

        // Profil LibreOffice sendiri di storage/cache: user web server (www-data) sering tidak punya HOME yang bisa ditulis.
        $profilDir = $appRoot . '/storage/cache/lo_profile';
        if (!is_dir($profilDir)) { @mkdir($profilDir, 0777, true); }
        $profilUrl = 'file:///' . ltrim(str_replace('\\', '/', $profilDir), '/');

        $cmd = escapeshellarg($sofficeBin) . ' --headless --norestore --nologo ' . escapeshellarg('-env:UserInstallation=' . $profilUrl) . ' --convert-to pdf --outdir ' . escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, $cacheDir)) . ' ' . escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, $filePath));

        @exec($cmd, $output, $returnVar);

        $defaultExpected = $cacheDir . '/' . pathinfo($filePath, PATHINFO_FILENAME) . '.pdf';
        if (is_file($defaultExpected) && filesize($defaultExpected) > 0) {
            @rename($defaultExpected, $cachedPdf);
            return $cachedPdf;
        }

        return null;
    }

    /**
     * Response file dalam bentuk Base64 (PDF atau Gambar)
     */
    protected function sendFileAsBase64($filePath, $defaultName = 'Dokumen', $wordUrl = null)
    {
        $filename = basename($filePath);
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        // Jika dokumen adalah berkas Word (.docx atau .doc), otomatis konversi di belakang layar menjadi PDF
        if ($ext === 'docx' || $ext === 'doc') {
            $convertedPdf = $this->convertWordToPdf($filePath);
            if ($convertedPdf && is_file($convertedPdf)) {
                $pdfContent = file_get_contents($convertedPdf);
                if ($pdfContent !== false) {
                    $this->jsonResponse([
                        'success'   => true,
                        'is_pdf'    => true,
                        'is_image'  => false,
                        'filename'  => $filename,
                        'base64'    => base64_encode($pdfContent),
                        'mime'      => 'application/pdf',
                        'ext'       => 'pdf',
                        'original_ext' => $ext,
                        'is_converted_word' => true,
                        'word_url'  => $wordUrl,
                    ]);
                    return;
                }
            }
        }

        $isPdf = ($ext === 'pdf');
        $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);

        $mimeMap = [
            'pdf'  => 'application/pdf',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];

        $content = file_get_contents($filePath);
        if ($content === false) {
            $this->jsonResponse(['success' => false, 'message' => 'Gagal membaca isi berkas dari server.']);
            return;
        }

        $base64 = base64_encode($content);
        $mime = $mimeMap[$ext] ?? 'application/octet-stream';

        $this->jsonResponse([
            'success'   => true,
            'is_pdf'    => $isPdf,
            'is_image'  => $isImage,
            'filename'  => $filename ?: ($defaultName . '.' . $ext),
            'base64'    => $base64,
            'mime'      => $mime,
            'ext'       => $ext,
            'word_url'  => $wordUrl,
        ]);
    }

    /**
     * Kirim response JSON terstandarisasi
     */
    protected function jsonResponse($data)
    {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data);
        exit;
    }
}
