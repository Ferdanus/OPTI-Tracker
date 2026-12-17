<?php

/**
 * Controller untuk mengelola Permohonan Order Layanan OPTI
 * Dilengkapi Guard Permission (Order: Admin Order & Superadmin; Approve: Pejabat & Superadmin)
 */
class OrderController extends Controller {
    const PO_TTD_MAKS_BYTE = 31457280;   // 30 MB per upload (PDF akhir)
    const PO_TTD_MAKS_FOTO = 10;         // jumlah foto maksimal dalam satu kali upload
    /**
     * Feature flag Tahap 4 OPTI Lingkungan:
     * false = alur 2 tahap: PIC -> Ketua Tim OPTI Lingkungan (ACC) [PJT di-skip sementara]
     * true  = alur 3 tahap: PIC -> PJT Lingkungan (Review & Edit) -> Ketua Tim (ACC)
     */
    private const ENABLE_PJT_LINGKUNGAN_STEP = false;

    /**
     * Halaman Notifikasi & Kotak Disposisi Masuk (Dilebur satu pintu ke Daftar Order)
     * Route: GET /disposisi-masuk
     */
    public function disposisiMasuk($f3) {
        $this->requirePermission('order:tinjau', '/order');
        $f3->reroute('/order?tab=masuk');
        return;
    }

    /**
     * Menampilkan daftar semua order layanan
     * Route: GET /order
     */
    public function index($f3) {
        // PPK BLU boleh membuka Daftar Order (hanya lihat, hak order:view). Tugas PPK BLU tetap diberi tanda 'Giliran Anda' dan aksinya mengikuti role seperti biasa.
        if (!$this->bolehDaftarOrder()) {
            $this->setFlashError('Daftar Order hanya tersedia untuk OPTI.');
            $this->f3->reroute('/po');
            exit;
        }
        $this->requirePermission('order:view', '/po');

        $currentYear  = date('Y');
        $filterTahun  = $f3->exists('GET.tahun') ? trim($f3->get('GET.tahun')) : $currentYear;
        $filterBulan  = $f3->exists('GET.bulan') ? trim($f3->get('GET.bulan')) : 'all';
        $daftarTahun  = range((int)$currentYear, (int)$currentYear - 4);
        $daftarBulan  = [
            '01' => 'Januari',
            '02' => 'Februari',
            '03' => 'Maret',
            '04' => 'April',
            '05' => 'Mei',
            '06' => 'Juni',
            '07' => 'Juli',
            '08' => 'Agustus',
            '09' => 'September',
            '10' => 'Oktober',
            '11' => 'November',
            '12' => 'Desember'
        ];

        $userRole = $this->getUserRole();
        $userId = $this->getUserId();
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTim = $this->isKetuaTim();
        $userLayanan = $_SESSION['jenis_layanan_opti'] ?? '';

        if ($f3->exists('GET.jenis_layanan')) {
            $filterJenis = trim((string) $f3->get('GET.jenis_layanan'));
        } else {
            $filterJenis = '';
            if (!$isSuperadmin) {
                if ($this->isPjtLingkungan() || $this->isKepalaLabLingkungan()) {
                    $divisiDefault = 'lingkungan';
                } elseif ($this->isTimKerja()) {
                    $divisiDefault = $this->getDivisiTimKerja() ?: strtolower(trim((string) $userLayanan));
                } else {
                    $divisiDefault = strtolower(trim((string) $userLayanan));
                }
                if (in_array($divisiDefault, ['selulosa', 'lingkungan'], true)) {
                    $filterJenis = $divisiDefault;
                }
            }
        }
        $filterStatus = $f3->get('GET.status') ?? '';
        $search       = $f3->get('GET.q') ?? '';

        $orderModel = new OrderLayanan($this->db);
        
        // Counter untuk badge 4 tab navigasi & hitung tugas/aksi per user di tiap tab
        $allMasuk       = $orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'masuk', $filterBulan);
        $userTasksMasuk = $this->markUserTasks($allMasuk, $userRole, $userId, $userLayanan);
        $countMasuk     = count($allMasuk);

        $allBerlangsung       = $orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'berlangsung', $filterBulan);
        $userTasksBerlangsung = $this->markUserTasks($allBerlangsung, $userRole, $userId, $userLayanan);
        $countBerlangsung     = count($allBerlangsung);

        $allSelesai       = $orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'selesai', $filterBulan);
        $userTasksSelesai = $this->markUserTasks($allSelesai, $userRole, $userId, $userLayanan);
        $countSelesai     = count($allSelesai);

        $allDitolak       = $orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'ditolak', $filterBulan);
        $userTasksDitolak = $this->markUserTasks($allDitolak, $userRole, $userId, $userLayanan);
        $countDitolak     = count($allDitolak);

        $tabGet = $f3->get('GET.tab');
        if (!empty($tabGet)) {
            $filterTab = in_array($tabGet, ['masuk', 'berlangsung', 'selesai', 'ditolak']) ? $tabGet : 'masuk';
        } else {
            $filterTab = 'masuk';
        }

        // Data order sesuai tab yang dipilih
        $daftarOrder = $orderModel->allWithRelasi($filterJenis, $filterStatus, $search, $filterTahun, $filterTab, $filterBulan);

        
        // Counter untuk badge 4 tab navigasi
        $countMasuk       = count($orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'masuk', $filterBulan));
        $countBerlangsung = count($orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'berlangsung', $filterBulan));
        $countSelesai     = count($orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'selesai', $filterBulan));
        $countDitolak     = count($orderModel->allWithRelasi($filterJenis, '', '', $filterTahun, 'ditolak', $filterBulan));
        if (empty($filterStatus) && empty($search)) {
            if ($filterTab === 'masuk') {
                $daftarOrder = $allMasuk;
            } elseif ($filterTab === 'berlangsung') {
                $daftarOrder = $allBerlangsung;
            } elseif ($filterTab === 'selesai') {
                $daftarOrder = $allSelesai;
            } elseif ($filterTab === 'ditolak') {
                $daftarOrder = $allDitolak;
            } else {
                $daftarOrder = $allMasuk;
            }
        } else {
            $daftarOrder = $orderModel->allWithRelasi($filterJenis, $filterStatus, $search, $filterTahun, $filterTab, $filterBulan);
            $this->markUserTasks($daftarOrder, $userRole, $userId, $userLayanan);
        }

        // Tanda "Giliran Anda": order Tahap 8 yang PO-nya sedang menunggu role/akun yang login
        $uidLogin = (int) $this->getUserId();
        foreach ($daftarOrder as &$barisOrder) {
            $pemegang = (string) ($barisOrder['po_pemegang'] ?? '');
            $giliran = false;
            if (!$isSuperadmin && $pemegang !== '') {
                if ($pemegang === 'humas') {
                    $giliran = ($userRole === 'humas');
                } elseif ($pemegang === 'mitra') {
                    $giliran = $this->isTimMitra();
                } elseif ($pemegang === 'ppk') {
                    $giliran = in_array($userRole, array('ppk', 'ppk_blu', 'pejabat'), true);
                } elseif ($pemegang === 'kabalai') {
                    $giliran = ($userRole === 'kepala_balai');
                } elseif ($pemegang === 'katim' || $pemegang === 'katim_ttd') {
                    $giliran = $this->isKetuaTimForOrder($barisOrder);
                } elseif ($pemegang === 'humas_kontrak' || $pemegang === 'humas_bast') {
                    $giliran = in_array($userRole, array('humas', 'admin_kontrak'), true);
                } elseif ($pemegang === 'pic') {
                    $giliran = ($uidLogin > 0 && $uidLogin === (int) ($barisOrder['ketua_pelaksana_id'] ?? 0));
                }
            }
            $barisOrder['giliran_anda'] = $giliran;
        }
        unset($barisOrder);
        // Order yang sedang giliran akun ini dan belum dibaca naik ke paling atas (urutan lainnya tidak berubah).
        // Begitu dibuka/dibaca, status 'belum' hilang dan barisnya otomatis kembali ke posisi aslinya.
        $naik = array(); $biasa = array();
        foreach ($daftarOrder as $barisNaik) {
            if (!empty($barisNaik['giliran_anda']) && ($barisNaik['po_baca_status'] ?? '') !== 'sudah') { $naik[] = $barisNaik; } else { $biasa[] = $barisNaik; }
        }
        if (!empty($naik)) { $daftarOrder = array_merge($naik, $biasa); }
        unset($barisNaik);

        $currentTabUserTasks = ($filterTab === 'masuk') ? $userTasksMasuk : (($filterTab === 'berlangsung') ? $userTasksBerlangsung : 0);


        $fieldConfigModel = new OptiFieldConfig($this->db);
        $maskEnabled = $fieldConfigModel->isMaskClientNameEnabled();

        $f3->set('daftar_order', $daftarOrder);
        $f3->set('filter_tab', $filterTab);
        $f3->set('count_masuk', $countMasuk);
        $f3->set('count_berlangsung', $countBerlangsung);
        $f3->set('count_selesai', $countSelesai);
        $f3->set('count_ditolak', $countDitolak);
        $f3->set('count_aktif', $countMasuk + $countBerlangsung + $countSelesai);

        $f3->set('user_tasks_masuk', $userTasksMasuk);
        $f3->set('user_tasks_berlangsung', $userTasksBerlangsung);
        $f3->set('user_tasks_selesai', $userTasksSelesai);
        $f3->set('user_tasks_ditolak', $userTasksDitolak);
        $f3->set('current_tab_user_tasks', $currentTabUserTasks);
        
        $totalUserTasks = $userTasksMasuk + $userTasksBerlangsung;
        $f3->set('total_user_tasks', $totalUserTasks);
        if ($userRole !== 'superadmin') {
            $f3->set('jumlah_notif_order', $totalUserTasks);
            $f3->set('jumlah_notif_katim', $totalUserTasks);
        }

        $f3->set('filter_tahun', $filterTahun);
        $f3->set('filter_bulan', $filterBulan);
        $f3->set('daftar_tahun', $daftarTahun);
        $f3->set('daftar_bulan', $daftarBulan);
        $f3->set('filter_jenis_layanan', $filterJenis);
        $f3->set('filter_jenis', $filterJenis);
        $f3->set('filter_status', $filterStatus);
        $f3->set('search_q', $search);
        $f3->set('mask_client_name', $maskEnabled);
        $f3->set('is_locked_divisi', false);
        $f3->set('user_layanan', $userLayanan);

        $canInputPermohonan = $isSuperadmin || in_array($userRole, ['tim_mitra_industri', 'admin_order', 'tim_mitra', 'ketua_tim_mitra', 'admin']);
        $f3->set('can_input_permohonan', $canInputPermohonan);

        $daftarCustomerOpti = [];
        try {
            $custModel = new \Customer($this->db);
            $daftarCustomerOpti = $custModel->getRegisteredPelangganOpti();
            if (empty($daftarCustomerOpti)) {
                $daftarCustomerOpti = $custModel->all();
            }
        } catch (\Exception $eCust) {}
        $f3->set('daftar_customer_opti', $daftarCustomerOpti);

        $this->render('order/index.html', 'Daftar Order Layanan', 'order');
    }

    /**
     * Tandai order yang butuh aksi / merupakan tugas dari user yang sedang login
     */
    protected function markUserTasks(array &$rows, string $userRole, ?int $userId, string $userLayanan): int {
        return \OrderLayanan::markRowsUserTasks($rows, $userRole, $userId, $userLayanan);
    }

    /**
     * Menampilkan form penambahan order baru
     * Route: GET /order/tambah
     */
    public function tambah($f3) {
        $this->requirePermission('order:create', '/order');

        $customerModel = new Customer($this->db);
        $daftarCustomer = $customerModel->all();

        $fieldConfigModel = new OptiFieldConfig($this->db);
        $configSelulosa = $fieldConfigModel->getConfigForTim('selulosa');
        $configLingkungan = $fieldConfigModel->getConfigForTim('lingkungan');

        $userModel = new ArsipUser($this->db);
        $katimSelulosa = $userModel->getKetuaTim('selulosa');
        $katimLingkungan = $userModel->getKetuaTim('lingkungan');

        $f3->set('order', null);
        $f3->set('daftar_customer', $daftarCustomer);
        $f3->set('daftar_klien', $daftarCustomer);
        $f3->set('spm_list', OrderLayanan::$SPM_LIST);
        $f3->set('lab_internal_list', OrderLayanan::$LAB_INTERNAL_LIST);
        $f3->set('config_selulosa', $configSelulosa);
        $f3->set('config_lingkungan', $configLingkungan);
        $f3->set('katim_selulosa_nama', $katimSelulosa['nama_user'] ?? 'Andri Taufick Rizaluddin');
        $f3->set('katim_lingkungan_nama', $katimLingkungan['nama_user'] ?? 'Rina Masriani');

        $this->render('order/form.html', 'Tambah Order Layanan Baru', 'order');
    }

    /**
     * Memproses penyimpanan order baru
     * Route: POST /order/simpan
     */
    public function simpan($f3) {
        $this->requirePermission('order:create', '/order');

        $post = $f3->get('POST');

        $idCustomer       = (int)($post['id_customer'] ?? ($post['klien_id'] ?? 0));
        $tanggalMasuk     = $post['tanggal_masuk'] ?? date('Y-m-d');
        $judulKegiatan    = trim($post['judul_kegiatan'] ?? '');
        $deskripsi        = trim($post['deskripsi'] ?? '');
        $spmLayanan       = trim($post['spm_layanan'] ?? 'Lainnya');
        $jenisLayananOpti = $post['jenis_layanan_opti'] ?? ($post['jenis_layanan'] ?? 'selulosa');
        $lokasiPelaksanaan= $post['lokasi_pelaksanaan'] ?? ($post['lokasi_uji'] ?? 'internal');
        $labInternal      = $post['lab_internal'] ?? null;
        $lokasiLapangan   = $post['lokasi_lapangan'] ?? null;

        // Spesifikasi Teknis Sampel
        $tipeDataSampel   = trim($post['tipe_data_sampel'] ?? '');
        $jenisSampel      = trim($post['jenis_sampel'] ?? '');
        $volumeBerat      = trim($post['volume_berat'] ?? '');
        $karakteristikSerat = trim($post['karakteristik_serat'] ?? '');
        $karakteristikKimia = trim($post['karakteristik_kimia'] ?? ($post['karakteristik_sampel'] ?? ''));

        $jumlahPekerjaan  = trim($post['jumlah_pekerjaan'] ?? '1 paket kegiatan');
        $estimasiBiaya    = (float)($post['estimasi_biaya'] ?? 0);

        $actionBtn        = $post['action_btn'] ?? 'simpan';
        $statusOrder      = ($actionBtn === 'draft' || $actionBtn === 'save_draft') ? 'draft_disimpan' : 'baru';

        if ($idCustomer <= 0 || empty($judulKegiatan)) {
            $this->setFlashError('Pilih customer dan isi judul kegiatan permohonan layanan.');
            $f3->reroute('/order/tambah');
            return;
        }

        try {
            $orderModel = new OrderLayanan($this->db);
            $orderId = $orderModel->simpanBaru(array(
                'id_customer'        => $idCustomer,
                'nomor_order'        => '',
                'tanggal_masuk'      => $tanggalMasuk,
                'judul_kegiatan'     => $judulKegiatan,
                'deskripsi'          => $deskripsi,
                'spm_layanan'        => $spmLayanan,
                'jenis_layanan_opti' => $jenisLayananOpti,
                'lokasi_pelaksanaan' => $lokasiPelaksanaan,
                'lab_internal'       => $labInternal,
                'lokasi_lapangan'    => $lokasiLapangan,
                'tipe_data_sampel'   => $tipeDataSampel,
                'jenis_sampel'       => $jenisSampel,
                'volume_berat'       => $volumeBerat,
                'karakteristik_serat'=> $karakteristikSerat,
                'karakteristik_kimia'=> $karakteristikKimia,
                'jumlah_pekerjaan'   => $jumlahPekerjaan,
                'estimasi_biaya'     => $estimasiBiaya,
                'status'             => $statusOrder
            ));

            if ($statusOrder === 'draft_disimpan') {
                $this->logActivity($orderId, 'order', 'simpan_draft', "Menyimpan draf order layanan baru ({$judulKegiatan})");
                $this->setFlashSuccess('Order Layanan berhasil disimpan (Status: <strong>Draft Disimpan</strong>).');
            } else {
                $this->logActivity($orderId, 'order', 'tambah_order', "Membuat order layanan baru secara manual ({$judulKegiatan})");
                $this->setFlashSuccess('Order Layanan baru berhasil didaftarkan.');
            }
            $f3->reroute('/order');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyimpan order layanan: ' . $e->getMessage());
            $f3->reroute('/order/tambah');
        }
    }

    /**
     * Simpan permohonan baru dari saluran non-surat (WhatsApp, Telepon, Datang Langsung, Website)
     * Route: POST /order/simpan-manual
     */
    public function simpanPermohonanManual($f3) {
        $this->requireAuth();

        $userRole = $this->getUserRole();
        $userId   = $this->getUserId();
        $isSuperadmin = $this->isSuperadmin();

        if (!$isSuperadmin && !in_array($userRole, ['tim_mitra_industri', 'admin_order', 'tim_mitra', 'ketua_tim_mitra', 'admin'])) {
            $this->setFlashError('Anda tidak memiliki hak akses untuk menginput permohonan baru.');
            $f3->reroute('/order');
            return;
        }

        $post = $f3->get('POST');
        $idCustomer       = (int)($post['id_customer'] ?? 0);
        $mediaPermohonan  = trim($post['media_permohonan'] ?? 'whatsapp');
        $judulKegiatan    = trim($post['judul_kegiatan'] ?? '');
        $tanggalMasuk     = !empty($post['tanggal_masuk']) ? date('Y-m-d', strtotime($post['tanggal_masuk'])) : date('Y-m-d');
        $jenisLayananOpti = trim($post['jenis_layanan_opti'] ?? 'belum_ditentukan');
        $deskripsi        = trim($post['deskripsi'] ?? '');
        $picKlien         = trim((string)($post['pic_klien'] ?? ''));
        $teleponPicKlien  = trim((string)($post['telepon_pic_klien'] ?? ''));

        if ($idCustomer <= 0) {
            $this->setFlashError('Silakan pilih instansi pelanggan resmi dari master data terlebih dahulu.');
            $f3->reroute('/order');
            return;
        }

        if ($picKlien === '' || $teleponPicKlien === '') {
            $this->setFlashError('Nama dan No. HP / WA PIC Permohonan wajib diisi.');
            $f3->reroute('/order');
            return;
        }

        if (empty($judulKegiatan)) {
            $this->setFlashError('Judul permohonan / kegiatan wajib diisi.');
            $f3->reroute('/order');
            return;
        }

        $validMedia = ['whatsapp', 'telepon', 'datang_langsung', 'website'];
        if (!in_array($mediaPermohonan, $validMedia)) {
            $mediaPermohonan = 'whatsapp';
        }

        // Upload Berkas Bukti (Opsional)
        $fileBuktiPath = null;
        if (!empty($_FILES['file_bukti_permohonan']['name']) && $_FILES['file_bukti_permohonan']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['file_bukti_permohonan'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowedExt = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'];

            if (!in_array($ext, $allowedExt)) {
                $this->setFlashError('Format berkas bukti permohonan tidak valid. Gunakan PDF, Gambar (JPG/PNG), atau Dokumen Word.');
                $f3->reroute('/order');
                return;
            }

            if ($file['size'] > 15 * 1024 * 1024) {
                $this->setFlashError('Ukuran berkas bukti permohonan maksimal 15 MB.');
                $f3->reroute('/order');
                return;
            }

            $uploadDir = 'uploads/order/bukti/';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0777, true);
            }

            $fileName = 'bukti_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $targetPath = $uploadDir . $fileName;

            if (move_uploaded_file($file['tmp_name'], $targetPath)) {
                $fileBuktiPath = $targetPath;
            }
        }

        try {
            $orderModel = new OrderLayanan($this->db);
            $orderId = $orderModel->simpanPermohonanManual([
                'id_customer'           => $idCustomer,
                'tanggal_masuk'         => $tanggalMasuk,
                'media_permohonan'      => $mediaPermohonan,
                'judul_kegiatan'        => $judulKegiatan,
                'jenis_layanan_opti'    => $jenisLayananOpti,
                'deskripsi'             => $deskripsi,
                'pic_klien'             => $picKlien,
                'telepon_pic_klien'     => $teleponPicKlien,
                'file_bukti_permohonan' => $fileBuktiPath,
                'diklaim_oleh'          => $userId
            ]);

            $order = $orderModel->getDetail($orderId);
            $custName = $order['nama_perusahaan'] ?? 'Pelanggan';
            $nomorReq = $order['nomor_permintaan'] ?? '';

            $labelMap = [
                'whatsapp'        => 'WhatsApp',
                'telepon'         => 'Telepon',
                'datang_langsung' => 'Datang Langsung',
                'website'         => 'Website'
            ];
            $labelChannel = $labelMap[$mediaPermohonan] ?? ucfirst($mediaPermohonan);

            $this->logActivity($orderId, 'order', 'input_manual', "Input permohonan baru dari saluran {$labelChannel} ({$judulKegiatan})");

            // Permohonan manual dicatat oleh Tim Mitra (Notifikasi resmi ke Ka Tim dikirim saat Form Pelayanan disubmit)

            $this->setFlashSuccess("Permohonan layanan baru dari <strong>{$custName}</strong> via <strong>{$labelChannel}</strong> berhasil dicatat dengan Nomor Permintaan <strong>{$nomorReq}</strong>.");
            $f3->reroute("/order/{$orderId}");
            return;
        } catch (\Exception $e) {
            $this->setFlashError('Gagal mencatat permohonan layanan: ' . $e->getMessage());
            $f3->reroute('/order');
        }
    }

    /**
     * Menampilkan form edit order
     * Route: GET /order/@id/edit
     */
    public function edit($f3, $params) {
        $this->requirePermission('order:edit', '/order');
        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses ditolak: Hanya Tim Mitra Industri atau Superadmin yang berwenang mengubah data order layanan.');
            $f3->reroute('/order');
            return;
        }

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getById($id);

        if (!$order) {
            $this->setFlashError("Order Layanan dengan ID #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $orderArr = $order->cast();
        $isLocked = !empty($orderArr['didisp_ketua_at'])
            || !in_array(($orderArr['status_tinjauan'] ?? ''), ['', 'belum', 'belum_ditinjau'], true)
            || $this->isOrderDealOrSelesai($orderArr);
        if ($isLocked && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Akses Ditolak: Data order telah masuk tahap lanjutan / DEAL / Selesai sehingga dikunci dan hanya dapat diedit jika dibuka oleh Superadmin.');
            $f3->reroute("/order/{$id}");
            return;
        }

        $customerModel = new Customer($this->db);
        $daftarCustomer = $customerModel->all();

        $fieldConfigModel = new OptiFieldConfig($this->db);
        $configSelulosa = $fieldConfigModel->getConfigForTim('selulosa');
        $configLingkungan = $fieldConfigModel->getConfigForTim('lingkungan');

        $userModel = new ArsipUser($this->db);
        $katimSelulosa = $userModel->getKetuaTim('selulosa');
        $katimLingkungan = $userModel->getKetuaTim('lingkungan');

        $f3->set('order', $order->cast());
        $f3->set('daftar_customer', $daftarCustomer);
        $f3->set('daftar_klien', $daftarCustomer);
        $f3->set('spm_list', OrderLayanan::$SPM_LIST);
        $f3->set('lab_internal_list', OrderLayanan::$LAB_INTERNAL_LIST);
        $f3->set('config_selulosa', $configSelulosa);
        $f3->set('config_lingkungan', $configLingkungan);
        $f3->set('katim_selulosa_nama', $katimSelulosa['nama_user'] ?? 'Andri Taufick Rizaluddin');
        $f3->set('katim_lingkungan_nama', $katimLingkungan['nama_user'] ?? 'Rina Masriani');

        $this->render('order/form.html', 'Edit Order Layanan', 'order');
    }

    /**
     * Memproses update data order
     * Route: POST /order/@id/update
     */
    public function update($f3, $params) {
        $this->requirePermission('order:edit', '/order');
        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses ditolak: Hanya Tim Mitra Industri atau Superadmin yang berwenang memperbarui data order layanan.');
            $f3->reroute('/order');
            return;
        }

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $existingOrder = $orderModel->getById($id);
        if (!$existingOrder) {
            $this->setFlashError("Order Layanan dengan ID #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }
        $existingArr = $existingOrder->cast();
        $isLocked = !empty($existingArr['didisp_ketua_at'])
            || !in_array(($existingArr['status_tinjauan'] ?? ''), ['', 'belum', 'belum_ditinjau'], true)
            || $this->isOrderDealOrSelesai($existingArr);
        if ($isLocked && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Akses Ditolak: Data order telah masuk tahap lanjutan / DEAL / Selesai sehingga dikunci dan hanya dapat diubah jika dibuka oleh Superadmin.');
            $f3->reroute("/order/{$id}");
            return;
        }

        $post = $f3->get('POST');

        $idCustomer       = (int)($post['id_customer'] ?? ($post['klien_id'] ?? 0));
        $tanggalMasuk     = $post['tanggal_masuk'] ?? date('Y-m-d');
        $judulKegiatan    = trim($post['judul_kegiatan'] ?? '');
        $deskripsi        = trim($post['deskripsi'] ?? '');
        $spmLayanan       = trim($post['spm_layanan'] ?? 'Lainnya');
        $jenisLayananOpti = $post['jenis_layanan_opti'] ?? ($post['jenis_layanan'] ?? 'selulosa');
        $lokasiPelaksanaan= $post['lokasi_pelaksanaan'] ?? ($post['lokasi_uji'] ?? 'internal');
        $labInternal      = $post['lab_internal'] ?? null;
        $lokasiLapangan   = $post['lokasi_lapangan'] ?? null;

        // Spesifikasi Teknis Sampel
        $tipeDataSampel   = trim($post['tipe_data_sampel'] ?? '');
        $jenisSampel      = trim($post['jenis_sampel'] ?? '');
        $volumeBerat      = trim($post['volume_berat'] ?? '');
        $karakteristikSerat = trim($post['karakteristik_serat'] ?? '');
        $karakteristikKimia = trim($post['karakteristik_kimia'] ?? ($post['karakteristik_sampel'] ?? ''));

        $jumlahPekerjaan  = trim($post['jumlah_pekerjaan'] ?? '1 paket kegiatan');
        $estimasiBiaya    = (float)($post['estimasi_biaya'] ?? 0);

        if (empty($judulKegiatan)) {
            $this->setFlashError('Judul kegiatan permohonan layanan wajib diisi.');
            $f3->reroute("/order/{$id}/edit");
            return;
        }

        try {
            $orderModel = new OrderLayanan($this->db);
            $orderModel->updateData($id, array(
                'id_customer'        => $idCustomer,
                'tanggal_masuk'      => $tanggalMasuk,
                'judul_kegiatan'     => $judulKegiatan,
                'deskripsi'          => $deskripsi,
                'spm_layanan'        => $spmLayanan,
                'jenis_layanan_opti' => $jenisLayananOpti,
                'lokasi_pelaksanaan' => $lokasiPelaksanaan,
                'lab_internal'       => $labInternal,
                'lokasi_lapangan'    => $lokasiLapangan,
                'tipe_data_sampel'   => $tipeDataSampel,
                'jenis_sampel'       => $jenisSampel,
                'volume_berat'       => $volumeBerat,
                'karakteristik_serat'=> $karakteristikSerat,
                'karakteristik_kimia'=> $karakteristikKimia,
                'jumlah_pekerjaan'   => $jumlahPekerjaan,
                'estimasi_biaya'     => $estimasiBiaya
            ));

            $this->logActivity($id, 'order', 'update_order', "Memperbarui rincian data order layanan ({$judulKegiatan})");
            $this->setFlashSuccess("Data Order Layanan #{$id} berhasil diperbarui.");
            $f3->reroute('/order');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal memperbarui order: ' . $e->getMessage());
            $f3->reroute("/order/{$id}/edit");
        }
    }

    /**
     * Data slide "Lihat BAST" (dokumen BAST + tab Berkas). Dipakai Detail Order (variabel bast_slide_json) dan halaman Humas BAST (lewat bastSlideJson).
     */
    protected function bastSlideData($order, $poKegiatan, $bast, $kontrakPoId) {
        $f3 = \Base::instance();
        $id = (int) $order['id'];
        $bsBase = $f3->get('BASE');
        $bsPoId = !empty($poKegiatan['id']) ? (int) $poKegiatan['id'] : 0;
        // Data PO untuk kartu di tab Berkas (bentuknya sama dengan data slide PO di Daftar PO: Map Kendali, PO bertanda tangan, PKS)
        $bsPo = null;
        if ($bsPoId > 0) {
            $bsTgl = function ($v) { $v = trim((string) $v); return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? date('Y-m-d', strtotime($v)) : ''; };
            $bsTglProposal = '';
            try {
                $kolProp = $this->db->exec("SHOW COLUMNS FROM opti_proposal_riset LIKE 'disetujui_ketua_at'");
                if (!empty($kolProp)) {
                    $rowProp = $this->db->exec('SELECT disetujui_ketua_at FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1', array((int) $id));
                    if (!empty($rowProp[0]['disetujui_ketua_at'])) { $bsTglProposal = (string) $rowProp[0]['disetujui_ketua_at']; }
                }
            } catch (\Exception $e) {}
            // Humas "sudah membuka" hanya berlaku kalau dibuka SETELAH PO disetujui Ketua Tim
            $bsHumas = !empty($poKegiatan['humas_dibaca_at']) ? (string) $poKegiatan['humas_dibaca_at'] : '';
            if ($bsHumas !== '' && !empty($poKegiatan['disposisi_humas_at']) && $bsHumas < (string) $poKegiatan['disposisi_humas_at']) { $bsHumas = ''; }
            $bsDiv = strtolower(trim((string) ($order['jenis_layanan_opti'] ?? '')));
            $bsTtdAda = !empty($poKegiatan['po_ttd_at']);
            $bsKonAda = !empty($poKegiatan['kontrak_dibuat_at']);
            if (!$bsKonAda) {
                try {
                    $cekPksBs = $this->db->exec("SELECT id FROM pks_kontrak WHERE order_id = ? AND status = 'selesai' LIMIT 1", array(1 => (int) $id));
                    if (!empty($cekPksBs)) {
                        $bsKonAda = true;
                    }
                } catch (\Throwable $ePksBs) {}
            }
            $bsPo = array(
                'id'         => $bsPoId,
                'nomor'      => (string) ($poKegiatan['nomor_po'] ?? ''),
                'judul'      => (string) (!empty($poKegiatan['judul']) ? $poKegiatan['judul'] : ($order['judul_kegiatan'] ?? '')),
                'disiapkan'  => ($bsDiv !== '' && $bsDiv !== 'belum_ditentukan') ? ('Tim Kerja OPTI ' . ucfirst($bsDiv)) : 'Tim Kerja OPTI',
                'map'        => array(
                    'proposal' => $bsTgl($bsTglProposal),
                    'humas'    => $bsTgl($bsHumas),
                    'mitra'    => $bsTgl($poKegiatan['tervalidasi_mitra_at'] ?? ''),
                    'keuangan' => $bsTgl($poKegiatan['validasi_keuangan_at'] ?? ''),
                ),
                'ppk_valid_at' => !empty($poKegiatan['validasi_keuangan_at']) ? (string) $poKegiatan['validasi_keuangan_at'] : null,
                'ttd_at'       => $bsTtdAda ? (string) $poKegiatan['po_ttd_at'] : null,
                'ttd_nama'     => (string) ($poKegiatan['po_ttd_nama'] ?? ''),
                'ttd_oleh'     => (string) ($poKegiatan['po_ttd_oleh_nama'] ?? ''),
                'url_ttd'      => !empty($poKegiatan['po_ttd_file']) ? ($bsBase . '/order/' . (int) $order['id'] . '/po-ttd') : '',
                'kontrak_at'    => $bsKonAda ? (string) $poKegiatan['kontrak_dibuat_at'] : null,
                'kontrak_nomor' => (string) ($poKegiatan['kontrak_nomor'] ?? ''),
                'kontrak_oleh'  => (string) ($poKegiatan['kontrak_dibuat_oleh_nama'] ?? ''),
                'kontrak_url'   => ($bsKonAda && $kontrakPoId > 0) ? $this->urlPksKartu($kontrakPoId) : '',
            );
        }
        $bsSt = (string) ($bast['status_bast'] ?? '');
        $bsStTeks = ($bsSt === 'selesai') ? 'BAST diterbitkan' : (($bsSt === 'proses_ttd') ? 'Menunggu Humas' : 'Draft BAST');
        return array(
            'judul'       => ($bsSt === 'selesai' && !empty($bast['nomor_bast']) && strpos((string) $bast['nomor_bast'], 'DRAFT') !== 0) ? (string) $bast['nomor_bast'] : ('BAST · Order #' . (string) ($order['nomor_order'] ?? $id)),
            'sub'         => trim((string) ($order['nama_perusahaan'] ?? '') . ' · ' . $bsStTeks, ' ·'),
            'urlFragment' => $bsBase . '/order/' . (int) $id . '/bast/buat?fragment=1',
            'urlEmbed'    => $bsBase . '/order/' . (int) $id . '/bast/buat?embed=1',
            'urlUnduh'    => ($bsSt === 'selesai') ? ($bsBase . '/order/' . (int) $id . '/bast/unduh') : '',
            // sumber isi tab Berkas di slide PO: dicoba berurutan sesuai hak akses peran (Daftar PO, lalu halaman Humas)
            'urlBerkas'   => ($bsPoId > 0) ? array($bsBase . '/po-kegiatan/' . $bsPoId . '/berkas', $bsBase . '/po-humas/' . $bsPoId . '/berkas') : array(),
            'base'        => $bsBase,
            'po'          => $bsPo,
            'urlDokPo'      => ($bsPoId > 0) ? ($bsBase . '/po-kegiatan/' . $bsPoId . '/cetak') : '',
            'urlDokPoUnduh' => ($bsPoId > 0) ? ($bsBase . '/po-kegiatan/' . $bsPoId . '/unduh') : '',
            // PKS bertanda tangan, Laporan Akhir dan BAST untuk tab Berkas (ditambahkan Kaa)
            'dokAkhir'      => \BerkasAkhir::daftar($this->db, $id, $bsPoId, $this->opsiPksBerkas($id, $bsPoId) + array('boleh_ttd' => $this->bolehBukaPksTtd())),
        );
    }

    /**
     * GET /po-berkas-akhir/@id (id = id PO) : PKS, PKS bertanda tangan, Laporan Akhir dan BAST milik PO/order ini (JSON).
     * Dipakai tab Berkas di slide PKS dan slide PO untuk semua peran yang boleh melihat order; tiap berkas tetap dijaga hak aksesnya
     * oleh endpointnya sendiri. ?po_ttd=1 menambahkan baris PO bertanda tangan.
     */
    public function berkasAkhirJson($f3, $params) {
        $this->requireAuth();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        $peran = (string) $this->getUserRole();
        $boleh = $this->isSuperadmin() || $this->isTimMitra() || $this->hasPermission('order:view') || in_array($peran, array('humas', 'admin_kontrak', 'ketua_tim'), true);
        if (!$boleh) { http_response_code(403); echo json_encode(array('ok' => false, 'pesan' => 'Tidak punya akses.')); return; }
        $poId = (int) (isset($params['id']) ? $params['id'] : 0);
        $r = $poId > 0 ? $this->db->exec('SELECT id, order_id FROM po_kegiatan WHERE id = ? LIMIT 1', array(1 => $poId)) : array();
        $orderId = !empty($r) ? (int) $r[0]['order_id'] : 0;
        if (empty($r)) {
            // PKS dibuat per order, bisa sebelum PO ada: tanpa PO, pakai ?order=<id order> (order harus ada)
            $orderId = (int) $f3->get('GET.order');
            $poId = 0;
            $ada = $orderId > 0 ? $this->db->exec('SELECT id FROM order_layanan WHERE id = ? LIMIT 1', array(1 => $orderId)) : array();
            if (empty($ada)) { http_response_code(404); echo json_encode(array('ok' => false, 'pesan' => 'PO tidak ditemukan.')); return; }
        }
        $dok = \BerkasAkhir::daftar($this->db, $orderId, $poId, array(
            'boleh_ttd' => $this->bolehBukaPksTtd(), 'dengan_po_ttd' => ((string) $f3->get('GET.po_ttd') === '1'),
        ) + $this->opsiPksBerkas($orderId, $poId));
        $out = array('ok' => true, 'dokumen_akhir' => $dok);
        if ($poId <= 0) { $out = array_merge($out, $this->berkasOrderTanpaPo($orderId)); }   // PO belum ada: berkas order ikut dikirim
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Berkas order sebelum PO ada (Surat Masuk, Proposal, Surat Penawaran, Penawaran bertanda tangan, Surat Kesanggupan Bayar, bukti pembayaran).
     * Bentuk sama dengan PoHumasController::dokumenOrder() + 'termin' dari /po-humas/@id/berkas, tetapi hanya butuh id ORDER, dipakai tab Berkas
     * di slide PKS saat PKS dibuat sebelum PO. Hanya MEMBACA data.
     */
    protected function berkasOrderTanpaPo($orderId) {
        $base = (string) \Base::instance()->get('BASE');
        $orderId = (int) $orderId;
        $q = function ($sql, array $p) {
            try { $r = $this->db->exec($sql, $p); return is_array($r) ? $r : array(); } catch (\Throwable $e) { return array(); }
        };
        $baru = function ($kunci, $label, $ikon, $warna, $sub, $kosong = 'Belum Ada') {
            return array('kunci' => $kunci, 'label' => $label, 'ikon' => $ikon, 'warna' => $warna, 'sub' => $sub, 'ket' => '', 'ada' => false, 'url' => null,
                'badge' => '', 'kosong' => $kosong, 'nomor' => '', 'tanggal' => '', 'pengirim' => '', 'nominal' => 0,
                'status_respon' => '', 'status_proposal' => '', 'file_name' => '', 'perihal' => '');
        };
        $hasil = array();
        $o = $q('SELECT id_surat_masuk, jenis_layanan_opti, estimasi_biaya FROM order_layanan WHERE id = ? LIMIT 1', array(1 => $orderId));
        $o = !empty($o) ? $o[0] : array();
        $divisi = strtolower((string) (isset($o['jenis_layanan_opti']) ? $o['jenis_layanan_opti'] : ''));

        // 1. Surat Masuk Permohonan
        $sm = $baru('surat_masuk', 'Surat Masuk Permohonan', 'bi-envelope-paper-fill', 'amber', 'Dokumen permohonan kerjasama layanan dari mitra industri', 'Tidak Ada');
        if (!empty($o['id_surat_masuk']) && $this->dbSekretariat) {
            try {
                $s = $this->dbSekretariat->exec(
                    "SELECT a.id_arsip, a.nomor_surat, a.tanggal_surat, a.perihal, a.nama_berkas, COALESCE(c.nmcustomer, 'Mitra Pemohon') AS pengirim, c.pt_cv
                     FROM tb_arsipsurat a LEFT JOIN tb_customer c ON a.id_customer = c.id_customer WHERE a.id_arsip = ? LIMIT 1",
                    array(1 => (int) $o['id_surat_masuk'])
                );
                if (!empty($s)) {
                    $sm['ada'] = true;
                    $sm['url'] = $base . '/surat-masuk/' . (int) $s[0]['id_arsip'] . '/pdf';
                    $sm['nomor'] = (string) $s[0]['nomor_surat'];
                    $sm['tanggal'] = (string) $s[0]['tanggal_surat'];
                    $sm['perihal'] = (string) $s[0]['perihal'];
                    $sm['file_name'] = !empty($s[0]['nama_berkas']) ? basename((string) $s[0]['nama_berkas']) : '';
                    $sm['pengirim'] = class_exists('Customer') ? (string) \Customer::formatNamaPerusahaan(isset($s[0]['pt_cv']) ? $s[0]['pt_cv'] : '', $s[0]['pengirim']) : (string) $s[0]['pengirim'];
                }
            } catch (\Throwable $e) { /* data surat masuk bersifat pelengkap */ }
        }
        $sm['ket'] = $sm['ada'] ? 'Surat permohonan resmi dari mitra pemohon telah terdaftar di loket sekretariat.'
                                : 'Order diproses secara mandiri atau belum ditautkan dengan registrasi surat masuk loket balai.';
        $hasil[] = $sm;

        // 2. Proposal Riset / Teknis
        $pr = $q('SELECT id, file_proposal, judul_proposal, status_proposal FROM opti_proposal_riset WHERE order_id = ? ORDER BY id DESC LIMIT 1', array(1 => $orderId));
        if ($divisi === 'selulosa' || !empty($pr)) {
            $pr = !empty($pr) ? $pr[0] : array();
            $p = $baru('proposal', 'Proposal Riset / Teknis', 'bi-journal-text', 'danger', 'Dokumen kajian metodologi, parameter analisis, dan perencanaan teknis');
            $stp = (string) (isset($pr['status_proposal']) ? $pr['status_proposal'] : '');
            if (!empty($pr['file_proposal'])) {
                $p['ada'] = true;
                $p['url'] = $base . '/proposal/' . (int) $pr['id'] . '/file';
                $p['file_name'] = basename((string) $pr['file_proposal']);
            }
            $p['status_proposal'] = $stp !== '' ? ucwords(str_replace('_', ' ', $stp)) : '';
            $p['perihal'] = (string) (isset($pr['judul_proposal']) ? $pr['judul_proposal'] : '');
            $p['ket'] = !empty($pr) ? 'Proposal kajian teknis & metodologi riset telah disusun (' . ($p['status_proposal'] !== '' ? $p['status_proposal'] : 'Draft') . ').'
                                    : 'Proposal riset/kajian teknis belum disusun oleh PIC Teknis.';
            if (!empty($pr) && !$p['ada']) { $p['kosong'] = 'Belum Ada File'; }
            $hasil[] = $p;
        }

        // 3. Surat Penawaran Harga
        $sp = $q("SELECT id, nomor_surat, tanggal_surat, nominal_penawaran, status_respon_klien, file_lampiran FROM tb_surat_penawaran
                  WHERE order_id = ? ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1", array(1 => $orderId));
        $sp = !empty($sp) ? $sp[0] : array();
        $qq = $baru('penawaran', 'Surat Penawaran Harga (SPH)', 'bi-file-earmark-text-fill', 'primary', 'Dokumen resmi penawaran tarif PNBP dan ruang lingkup pekerjaan', 'Belum Diterbitkan');
        $st = strtolower((string) (isset($sp['status_respon_klien']) ? $sp['status_respon_klien'] : ''));
        if (!empty($sp['file_lampiran'])) {
            $qq['url'] = $base . '/penawaran/' . (int) $sp['id'] . '/lampiran';
            $qq['file_name'] = basename((string) $sp['file_lampiran']);
        } elseif (!empty($sp['nomor_surat'])) {
            $qq['url'] = $base . '/surat-penawaran/' . $orderId . '/pdf?id=' . (int) $sp['id'];
        }
        $qq['ada'] = $qq['url'] !== null;
        $qq['nomor'] = (string) (isset($sp['nomor_surat']) ? $sp['nomor_surat'] : '');
        $qq['tanggal'] = (string) (isset($sp['tanggal_surat']) ? $sp['tanggal_surat'] : '');
        $qq['nominal'] = (float) (isset($sp['nominal_penawaran']) ? $sp['nominal_penawaran'] : 0);
        $qq['status_respon'] = strtoupper($st);
        if ($st === 'deal') { $qq['badge'] = 'Disepakati (DEAL)'; $qq['ket'] = 'Surat penawaran harga telah disepakati oleh mitra (Status: DEAL).'; }
        elseif ($st === 'terkirim') { $qq['badge'] = 'Terkirim / Negosiasi'; $qq['ket'] = 'Surat penawaran harga telah dikirimkan ke mitra dan menunggu konfirmasi persetujuan.'; }
        elseif ($qq['ada']) { $qq['badge'] = 'Draft Penawaran'; $qq['ket'] = 'Surat penawaran telah dirancang dan tersimpan dalam sistem.'; }
        else { $qq['ket'] = 'Surat Penawaran Harga (SPH) belum diterbitkan oleh Tim Pemasaran.'; }
        $hasil[] = $qq;

        // 3b. Surat Penawaran Bertanda Tangan
        $tt = $q("SELECT id, nomor_surat, tanggal_surat, file_penawaran_ttd FROM tb_surat_penawaran
                  WHERE order_id = ? ORDER BY (COALESCE(file_penawaran_ttd, '') <> '') DESC, (status_respon_klien = 'deal') DESC, id DESC LIMIT 1", array(1 => $orderId));
        $tt = !empty($tt) ? $tt[0] : array();
        $qt = $baru('penawaran_ttd', 'Surat Penawaran Bertanda Tangan', 'bi-patch-check-fill', 'success', 'Arsip Surat Penawaran Resmi yang telah ditandatangani (Tahap 5 Deal)', 'Belum Ada');
        if (!empty($tt['file_penawaran_ttd'])) {
            $qt['ada'] = true;
            $qt['url'] = $base . '/surat-penawaran/' . (int) $tt['id'] . '/dokumen-deal/penawaran_ttd/preview';
            $qt['file_name'] = basename((string) $tt['file_penawaran_ttd']);
            $qt['nomor'] = (string) (isset($tt['nomor_surat']) ? $tt['nomor_surat'] : '');
            $qt['tanggal'] = (string) (isset($tt['tanggal_surat']) ? $tt['tanggal_surat'] : '');
            $qt['ket'] = 'Surat Penawaran Bertanda Tangan telah ditautkan dari arsip surat keluar.';
        } else {
            $qt['ket'] = 'Surat Penawaran Bertanda Tangan belum ditautkan pada Tahap 5 Deal.';
        }
        $hasil[] = $qt;

        // 4. Surat Kesanggupan Bayar
        $skb = $q("SELECT surat_kesanggupan_bayar, nominal_penawaran FROM tb_surat_penawaran WHERE order_id = ? AND surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar <> '' ORDER BY (status_respon_klien = 'deal') DESC, id DESC LIMIT 1", array(1 => $orderId));
        $skbUrl = $base . '/penawaran/surat-kesanggupan/' . $orderId;
        $b = $baru('kesanggupan', 'Surat Kesanggupan Bayar (SKB)', 'bi-file-earmark-check-fill', 'indigo', 'Surat komitmen penjaminan pembayaran dari mitra sebelum pekerjaan dimulai', 'Tidak Ada');
        $b['ada'] = !empty($skb);
        $b['url'] = $b['ada'] ? $skbUrl : null;
        $b['file_name'] = !empty($skb) ? basename((string) $skb[0]['surat_kesanggupan_bayar']) : '';
        $b['ket'] = $b['ada'] ? 'Surat pernyataan kesanggupan pembayaran dari mitra industri telah diunggah.'
                              : 'Mitra memilih skema pelunasan langsung/termin reguler tanpa penjaminan Surat Kesanggupan Bayar.';
        $hasil[] = $b;

        // Bukti pembayaran per termin (alamat file sama dengan modal berkas di Detail Order)
        $dealNom = $q("SELECT nominal_penawaran FROM tb_surat_penawaran WHERE order_id = ? AND status_respon_klien = 'deal' ORDER BY id DESC LIMIT 1", array(1 => $orderId));
        $nilai = (!empty($dealNom) && !empty($dealNom[0]['nominal_penawaran'])) ? (float) $dealNom[0]['nominal_penawaran'] : (float) (isset($o['estimasi_biaya']) ? $o['estimasi_biaya'] : 0);
        $rows = $q('SELECT id, termin_ke, jumlah, tanggal_bayar, status_verifikasi, bukti_bayar FROM opti_pembayaran WHERE order_id = ? AND (is_kesanggupan_bayar = 0 OR is_kesanggupan_bayar IS NULL) ORDER BY termin_ke ASC', array(1 => $orderId));
        $termin = array(); $terbayar = 0;
        foreach ($rows as $r) {
            if ($r['status_verifikasi'] === 'terverifikasi') { $terbayar += (float) $r['jumlah']; }
            $termin[] = array('termin_ke' => (int) $r['termin_ke'], 'jumlah' => (float) $r['jumlah'], 'tanggal_bayar' => $r['tanggal_bayar'], 'status_verifikasi' => $r['status_verifikasi'],
                'url' => !empty($r['bukti_bayar']) ? ($base . '/pembayaran/bukti/' . (int) $r['id']) : null);
        }
        return array('dokumen' => $hasil, 'termin' => $termin, 'nilai' => $nilai, 'total_terbayar' => $terbayar, 'lunas' => ($nilai > 0 && $terbayar >= $nilai),
            'kesanggupan' => array('ada' => !empty($skb), 'url' => !empty($skb) ? $skbUrl : null));
    }

    /**
     * Opsi alamat PKS untuk BerkasAkhir::daftar(). Dengan PO: sama seperti kartu PKS lama. Tanpa PO (PKS dibuat per order, sebelum PO ada):
     * pratinjau = halaman PKS mode lihat tanpa bingkai (embed), unduh Word = /pks/o/@order/unduh untuk peran yang boleh mengunduh.
     */
    protected function opsiPksBerkas($orderId, $poId) {
        $base = (string) \Base::instance()->get('BASE');
        $poId = (int) $poId; $orderId = (int) $orderId;
        if ($poId > 0) { return array('url_pks' => $this->urlPksKartu($poId)); }
        $boleh = $this->isSuperadmin() || $this->isTimMitra() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true);
        $o = array('url_pks' => ($orderId > 0) ? ($base . '/pks/o/' . $orderId . '/form?embed=1&lihat=1') : '');
        if ($boleh && $orderId > 0) { $o['url_pks_unduh'] = $base . '/pks/o/' . $orderId . '/unduh'; }
        return $o;
    }

    /** Peran yang boleh membuka PKS bertanda tangan (sama dengan PksMitraController::ttd). */
    protected function bolehBukaPksTtd() {
        return $this->isSuperadmin() || $this->isTimMitra() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak', 'ketua_tim'), true);
    }

    /** GET /order/@id/bast/slide-data : data slide BAST satu order (JSON), dipakai slide di halaman Humas BAST */
    public function bastSlideJson($f3, $params) {
        $this->requirePermission('order:view', '/order');
        header('Content-Type: application/json; charset=utf-8');
        $id = (int) ($params['id'] ?? 0);
        $order = (new OrderLayanan($this->db))->getDetail($id);
        if (!$order) { http_response_code(404); echo json_encode(array('ok' => false)); return; }
        $poKegiatan = null;
        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        try {
            $pm = new PoKegiatan($this->db);
            $pm->load(array('order_id = ?' . \PoSchema::bukanSertifikasi(''), $id));
            if (!$pm->dry()) { $poKegiatan = $this->sinkronKontrakPks($pm->cast()); }
        } catch (\Exception $e) {}
        $bast = (new OptiBast($this->db))->getByOrderId($id);
        // Humas / Admin PKS membuka BAST yang sudah dikirim Ketua Tim: catat pembukaan pertama (penanda "belum dibuka" dan badge menu BAST)
        $bastRole = (string) $this->getUserRole();
        if (!empty($bast) && ($bastRole === 'humas' || $bastRole === 'admin_kontrak') && !empty($bast['dikirim_at']) && empty($bast['dibuka_humas_at'])
            && in_array((string) ($bast['status_bast'] ?? ''), array('proses_ttd', 'selesai'), true)) {
            try { (new OptiBast($this->db))->tandaiDibuka((int) $bast['id']); } catch (\Throwable $e) {}
        }
        $kontrakPoId = (!empty($poKegiatan) && !empty($poKegiatan['id'])) ? (int) $poKegiatan['id'] : 0;
        echo json_encode($this->bastSlideData($order, $poKegiatan, $bast, $kontrakPoId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    /**
     * Menampilkan detail lengkap satu order layanan
     * Route: GET /order/@id
     */
    public function detail($f3, $params) {
        $this->requirePermission('order:view', '/order');

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $userId = (int)$this->getUserId();
        $userRole = $this->getUserRole();
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTim = $this->isKetuaTim();
        $userLayanan = $_SESSION['jenis_layanan_opti'] ?? '';

        // Tandai otomatis notifikasi lonceng yang terkait order ini sebagai sudah dibaca untuk user saat ini
        NotificationService::markOrderAsRead($this->db, $id, $userId, $userRole, $this->getUserLayanan());

        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $proposal = $orderModel->getProposalRiset($id);
        $kalkulasiLingkungan = ($order['jenis_layanan_opti'] === 'lingkungan') ? $orderModel->getKalkulasiLingkungan($id) : [];

        $spModel = new SuratPenawaran($this->db);
        $riwayatPenawaran = $spModel->getAllByOrderId($id);
        $penawaran = $spModel->getByOrderId($id);
        $totalPenawaran = count($riwayatPenawaran);

        $invModel = new OptiInvoice($this->db);
        $invoices = $invModel->getByOrderId($id);

        $payModel = new OptiPembayaran($this->db);
        $rawBayar = $payModel->getByOrderId($id);
        $riwayatBayar = [];
        $drafKesanggupan = null;
        foreach ((array)$rawBayar as $rb) {
            if (($rb['status_verifikasi'] ?? 'terverifikasi') === 'terverifikasi') {
                $riwayatBayar[] = $rb;
            } elseif (!empty($rb['is_kesanggupan_bayar'])) {
                $drafKesanggupan = $rb;
            }
        }
        $rekapKeuangan = $payModel->getRekapKeuanganOrder($id);

        $poDetail = null;
        $kontrakPks = null;
        $jadwalKerja = [];
        if (!empty($order['po_id'])) {
            $poModel = new Po($this->db);
            $poDetail = $poModel->getDetail((int)$order['po_id']);
            $kontrakModel = new KontrakPks($this->db);
            $kontrakPks = $kontrakModel->getByPoId((int)$order['po_id']);
            $jadwalModel = new PoJadwalKerja($this->db);
            $jadwalKerja = $jadwalModel->getByPoId((int)$order['po_id']);
        }

        $poKegiatan = null;
        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        try {
            $poKegiatanModel = new PoKegiatan($this->db);
            $poKegiatanModel->load(['order_id = ?' . \PoSchema::bukanSertifikasi(''), $id]);
            if (!$poKegiatanModel->dry()) {
                $poKegiatan = $this->sinkronKontrakPks($poKegiatanModel->cast());
            }
        } catch (\Exception $e) {}
        $f3->set('po_kegiatan', $poKegiatan);
        // [BARU] Tahap 8 terpadu: Ketua Pelaksana PO + posisi PO di rantai review/verifikasi
        $bastModel = new OptiBast($this->db);
        $bast = $bastModel->getByOrderId($id);
        if (empty($bast) && !empty($order['laporan_akhir_selesai_at'])) {
            // BAST dibuat otomatis begitu PO bertanda tangan + PKS + Laporan Akhir selesai (hook di Laporan Akhir / PKS; ini jaring pengaman untuk order lama)
            try {
                if (\OptiBast::siapkanDraf($this->db, (int) $id, (int) $this->getUserId(), (string) ($_SESSION['nama_lengkap'] ?? 'Sistem'))) { $bast = $bastModel->getByOrderId($id); }
            } catch (\Throwable $e) {}
        }
        $f3->set('po_alur', $this->alurPoTahap8($order, $poKegiatan, !empty($bast)));

        $customerModel = new Customer($this->db);
        $daftarCustomerOpti = $customerModel->getRegisteredPelangganOpti();
        $existingIds = array_column($daftarCustomerOpti, 'id_customer');
        if (!empty($order['id_customer']) && !in_array((int)$order['id_customer'], $existingIds)) {
            $custCurrent = $customerModel->getById((int)$order['id_customer']);
            if ($custCurrent && !$custCurrent->dry()) {
                $cData = $custCurrent->cast();
                $cData['nmcustomer_murni'] = Customer::cleanNamaPerusahaan($cData['nmcustomer'] ?? '', $cData['pt_cv'] ?? '');
                $cData['nama_perusahaan_bersih'] = Customer::formatNamaPerusahaan($cData['pt_cv'] ?? '', $cData['nmcustomer'] ?? '');
                $cData['pic_bersih'] = $cData['contactperson_opti'] ?: ($cData['contactperson'] ?: ($cData['nama_pribadi'] ?: '-'));
                $cData['hp_bersih'] = $cData['nohpcontactperson_opti'] ?: ($cData['nohpcontactperson'] ?: '-');
                $cData['telp_kantor_bersih'] = $cData['notelpcustomer'] ?: '-';
                $cData['telp_bersih'] = $cData['nohpcontactperson_opti'] ?: ($cData['notelpcustomer'] ?: '-');
                $cData['email_bersih'] = $cData['emailcustomer'] ?: ($cData['emailcustomer_sertifikasi'] ?: '-');
                $cData['alamat_bersih'] = $cData['alamatcustomer_baru'] ?: ($cData['alamatcustomer'] ?: '-');
                array_unshift($daftarCustomerOpti, $cData);
            }
        }
        $f3->set('daftar_customer_opti', $daftarCustomerOpti);
        $daftarCustomer = $customerModel->all();

        $daftarPic = OrderLayanan::getPICSpesialisasiList($this->db, $order['jenis_layanan_opti'] ?? null);

        $suratMasuk = null;
        if (!empty($order['id_surat_masuk'])) {
            try {
                $repoSurat = new \SuratMasukRepository($this->db, $this->dbSekretariat);
                $suratMasuk = $repoSurat->getSuratById((int)$order['id_surat_masuk']);
                if ($suratMasuk && !empty($suratMasuk['pengirim']) && $suratMasuk['pengirim'] !== 'Instansi / Perusahaan') {
                    $order['nama_perusahaan_surat'] = $suratMasuk['pengirim'];
                }
            } catch (\Exception $e) {
                // Ignore DB error
            }
        }

        $hasPenawaranDeal = false;
        if (!empty($riwayatPenawaran)) {
            foreach ($riwayatPenawaran as &$spItem) {
                if (($spItem['status'] ?? '') === 'draft') {
                    // Saat masih draft di tb_surat_penawaran, tampilkan status sebagai 'draft' di halaman detail
                    // walaupun pilihan progres status_respon_klien di DB tetap tersimpan untuk form edit.
                    $spItem['status_respon_klien'] = 'draft';
                } elseif (($spItem['status_respon_klien'] ?? '') === 'deal') {
                    $hasPenawaranDeal = true;
                }
            }
            unset($spItem);
        }
        if (!empty($penawaran)) {
            $penawaran['status_respon_klien_tersimpan'] = $penawaran['status_respon_klien'] ?? 'draft';
            if (($penawaran['status'] ?? '') === 'draft') {
                $penawaran['status_respon_klien'] = 'draft';
            }
        }
        if (!$hasPenawaranDeal && !empty($penawaran) && ($penawaran['status'] ?? '') !== 'draft' && ($penawaran['status_respon_klien'] ?? '') === 'deal') {
            $hasPenawaranDeal = true;
        }

        $userId = (int)$this->getUserId();
        $userLayanan = $this->getUserLayanan();
        $isPic = ($userId > 0 && (
            (int)($order['pic_proposal_id'] ?? 0) === $userId ||
            (int)($order['pic_proposal_cadangan_id'] ?? 0) === $userId
        ));
        // Draf BAST otomatis (belum diselesaikan Humas) belum berarti order selesai: hanya BAST berstatus selesai yang menutup order.
        $isOrderSelesai = (($order['status'] ?? '') === 'selesai') || (!empty($bast) && ($bast['status_bast'] ?? '') === 'selesai');
        $isUnlockedOrder = $orderModel->isOrderUnlocked((int)$id);
        $order['is_unlocked_edit'] = $isUnlockedOrder ? 1 : 0;
        $canKoreksi = ($isSuperadmin || $isUnlockedOrder);
        $isOrderDealOrSelesai = $this->isOrderDealOrSelesai($order, $penawaran);
        $isSpmActive = $orderModel->isTahapSpmReached((int)$id);

        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $isKetuaSelulosa = $isKetuaTimDivisi;

        // Cek apakah proposal sedang dalam status/kondisi REVISI (tidak dianggap revisi jika sudah diajukan ulang / disetujui)
        $stPropDetail = (string)($proposal['status_proposal'] ?? '');
        $stBiayaDetail = (string)($order['status_proposal_biaya'] ?? '');
        $isRevisi = !in_array($stPropDetail, ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            && !in_array($stBiayaDetail, ['menunggu_approval', 'siap_penawaran', 'disetujui'], true)
            && (
                !empty($proposal['catatan_revisi']) ||
                in_array($stPropDetail, ['ditolak', 'revisi', 'minta_revisi'], true) ||
                $stBiayaDetail === 'perlu_revisi' ||
                ($stBiayaDetail === 'draft' && !empty($proposal['direvisi_at']))
            );

        $tinjauanSelesai = (
            (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') ||
            (($order['status_tinjauan'] ?? '') === 'layak')
        );

        $hasProposalFile = !empty($proposal) && !empty($proposal['file_proposal']);
        $proposalDisetujui = (
            in_array($proposal['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan']) ||
            in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'])
        );

        $isSubmitted = $hasProposalFile && !$isRevisi && (
            in_array($proposal['status_proposal'] ?? '', ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan']) ||
            in_array($order['status_proposal_biaya'] ?? '', ['menunggu_approval', 'siap_penawaran', 'disetujui'])
        );
        $userDivisi = $this->getDivisiTimKerja();
        $efektifLayananTimKerja = ($userDivisi !== '') ? $userDivisi : strtolower(trim((string)$userLayanan));
        $isTimKerjaLayanan = ($this->isTimKerja() && ($efektifLayananTimKerja === strtolower((string)($order['jenis_layanan_opti'] ?? '')) || $efektifLayananTimKerja === 'semua'));
        $hasPicAssigned = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        $isTimKerjaNonPic = ($this->isTimKerja() && $hasPicAssigned && !$isPic && !$isSuperadmin);

        // Jika PIC sudah ditugaskan, Tim Kerja lain yang bukan PIC TIDAK boleh mengedit; Ketua Tim harus sesuai divisi OPTI
        if ($hasPicAssigned) {
            $canEditProposalRole = ($isPic || $isSuperadmin || $isKetuaTimDivisi);
        } else {
            $canEditProposalRole = ($isTimKerjaLayanan || $isSuperadmin || $isKetuaTimDivisi);
        }
        $canReviewProposal = ($isKetuaTimDivisi || $isSuperadmin) && (!$isOrderDealOrSelesai || $canKoreksi);

        $proposalLockMessage = '';
        if ($isTimKerjaNonPic) {
            $canEditProposal = false;
            $namaPicUtama = !empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : 'PIC Proposal yang ditunjuk';
            $namaPicCadangan = !empty($order['pic_proposal_cadangan_nama']) ? ' & ' . $order['pic_proposal_cadangan_nama'] . ' (Cadangan)' : '';
            $namaPic = $namaPicUtama . $namaPicCadangan;
            $proposalLockMessage = "Penyusunan proposal ini ditugaskan khusus kepada {$namaPic}. Akun Anda bukan PIC yang ditugaskan untuk order ini (Mode Lihat Saja).";
        } elseif ($this->isTimMitra() && !$isSuperadmin) {
            $canEditProposal = false;
            $proposalLockMessage = "Mode Pratinjau (Read-Only): Penyusunan dan pengelolaan proposal teknis merupakan tugas PIC Proposal / Tim Kerja.";
        } elseif (!$canEditProposalRole) {
            $canEditProposal = false;
            $proposalLockMessage = "Anda tidak memiliki hak akses untuk mengubah dokumen proposal ini.";
        } elseif (!$tinjauanSelesai) {
            $canEditProposal = false;
            $proposalLockMessage = "Kaji kelayakan belum selesai. Tidak bisa merubah data, silakan hubungi superadmin.";
        } elseif (($isOrderDealOrSelesai || $isOrderSelesai) && !$canKoreksi) {
            $canEditProposal = false;
            $proposalLockMessage = "Order telah memasuki tahap Penawaran DEAL / Selesai. Pengeditan proposal dikunci dan hanya dapat dibuka oleh Superadmin.";
        } elseif ($proposalDisetujui && !$canKoreksi) {
            $canEditProposal = false;
            $proposalLockMessage = "Proposal telah disetujui. Fitur edit data dikunci, silakan hubungi superadmin.";
        } elseif ($isSubmitted && !$isKetuaTimDivisi && !$isSuperadmin && !$canKoreksi) {
            $canEditProposal = false;
            $proposalLockMessage = "Proposal sedang menunggu review Ketua Tim. Pengeditan data dikunci sementara, silakan tunggu hasil review atau hubungi Superadmin jika perlu izin edit.";
        } elseif ($isKetuaTimDivisi && !$isPic && !$isSuperadmin && !$canKoreksi && !$isSubmitted) {
            $canEditProposal = false;
            $namaPicUtama = !empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : 'PIC Proposal yang ditunjuk';
            $proposalLockMessage = "Mode Lihat Saja: Penyusunan proposal sedang dikerjakan oleh PIC Proposal ({$namaPicUtama}). Ketua Tim dapat meninjau atau menyetujui setelah proposal diajukan oleh PIC.";
        } else {
            $canEditProposal = true;
        }

        // Kunci input proposal jika PIC Proposal belum dipilih / ditetapkan (berlaku untuk OPTI Selulosa & Lingkungan)
        if (in_array($order['jenis_layanan_opti'] ?? '', ['selulosa', 'lingkungan'], true) && empty($order['pic_proposal_id']) && !$proposalDisetujui && !$canKoreksi) {
            $canEditProposal = false;
            $proposalLockMessage = "PIC Proposal / Penyusun Proposal belum ditentukan. Silakan tetapkan PIC Proposal terlebih dahulu agar pengisian proposal dapat dilakukan.";
        }

        // Parse durasi kegiatan / SPM layanan secara dinamis dan akurat (Proposal Teknis terpadu untuk Selulosa & Lingkungan)
        $durasiStr = $proposal['durasi_kegiatan'] ?? '';
        if (!empty($durasiStr) && preg_match('/^(\d+)/', trim($durasiStr), $matches)) {
            $durasiNilai = (int)$matches[1];
            $durasiSatuan = (stripos($durasiStr, 'bulan') !== false) ? 'Bulan' : 'Hari Kerja';
            $durasiHari = $durasiNilai;
        } elseif (!empty($kalkulasiLingkungan)) {
            // Kompatibilitas mundur untuk order Lingkungan historis yang memakai tabel kalkulasi lama
            $durasiNilai = !empty($order['durasi_total_nilai']) ? (int)$order['durasi_total_nilai'] : (!empty($order['spm_durasi_nilai']) ? (int)$order['spm_durasi_nilai'] : (!empty($order['durasi_hari_kerja']) ? (int)$order['durasi_hari_kerja'] : 0));
            $durasiSatuan = !empty($order['durasi_satuan_efektif']) ? $order['durasi_satuan_efektif'] : (!empty($order['spm_durasi_satuan']) ? $order['spm_durasi_satuan'] : 'Bulan');
            if ($durasiNilai <= 0) {
                $maxBulan = 0;
                foreach ($kalkulasiLingkungan as $kIt) {
                    $b = (int)($kIt['durasi_bulan'] ?? ($kIt['durasi_nilai'] ?? 0));
                    if ($b > $maxBulan) $maxBulan = $b;
                }
                if ($maxBulan > 0) {
                    $durasiNilai = $maxBulan;
                    $durasiSatuan = 'Bulan';
                }
            }
            $durasiHari = $durasiNilai > 0 ? $durasiNilai : '';
        } else {
            // Default estimasi kerja untuk proposal teknis baru adalah KOSONG / 0
            $durasiNilai = 0;
            $durasiSatuan = 'Hari Kerja';
            $durasiHari = '';
        }

        // Jejak audit & riwayat aktivitas khusus proposal teknis
        $proposalActivityLogs = [];
        try {
            $proposalActivityLogs = $this->db->exec(
                "SELECT * FROM opti_activity_log 
                 WHERE order_id = ? 
                   AND modul = 'proposal' 
                   AND aksi IN ('simpan_draft', 'upload_file', 'ajukan_ke_ketua', 'minta_revisi', 'setujui_proposal')
                 ORDER BY id DESC",
                [1 => $id]
            );
        } catch (\Exception $eLogs) {}

        $proposalHasFileAndCost = !empty($proposal) && !empty($proposal['file_proposal']) && (float)($proposal['estimasi_total_biaya'] ?? 0) > 0 && !empty($durasiHari) && (int)$durasiHari > 0;

        // Siapkan Master Data & Hak Akses Form Kalkulasi Lingkungan (Tahap 4)
        $daftarMetode = [];
        $daftarLabEksternal = [];
        $canEditLingkungan = false;
        $lingkunganLockMessage = '';
        if ($order['jenis_layanan_opti'] === 'lingkungan') {
            $daftarMetode = $this->db->exec("
                SELECT m.*, k.nama_kategori,
                       CASE 
                           WHEN m.kategori_id IN (5, 6, 7) THEN 1
                           WHEN m.kategori_id IN (3, 4) THEN 2
                           ELSE 3
                       END AS prioritas_layanan
                FROM metode_uji m 
                LEFT JOIN kategori_pengujian k ON k.id = m.kategori_id 
                WHERE m.status = 'aktif' 
                ORDER BY prioritas_layanan ASC, m.kategori_id ASC, m.id ASC
            ");
            $daftarLabEksternal = $this->db->exec("SELECT * FROM pengujian_eksternal WHERE status = 'aktif' ORDER BY nama_lembaga ASC");

            $lingAccess = $this->resolveLingkunganAccess($order, $kalkulasiLingkungan, $isOrderDealOrSelesai || $isOrderSelesai, $canKoreksi);
            $canEditLingkungan = $lingAccess['can_edit'];
            $lingkunganLockMessage = $lingAccess['lock_message'];
            $f3->set('is_pjt_lingkungan', !empty($lingAccess['is_pjt_lingkungan']));
            $f3->set('is_pic_lingkungan', !empty($lingAccess['is_pic']));
        } else {
            $f3->set('is_pjt_lingkungan', false);
            $f3->set('is_pic_lingkungan', false);
        }
        $f3->set('enable_pjt_lingkungan_step', self::ENABLE_PJT_LINGKUNGAN_STEP);

        $f3->set('can_koreksi', $canKoreksi);
        $f3->set('is_order_selesai', $isOrderSelesai);
        $f3->set('is_order_deal_or_selesai', $isOrderDealOrSelesai);
        $f3->set('is_spm_active', $isSpmActive);
        $f3->set('is_ketua_tim_divisi', $isKetuaTimDivisi);
        $f3->set('can_edit_judul', ($isSuperadmin || $isKetuaTimDivisi) && !$isOrderSelesai && !$this->isOrderTerminated($order));
        $f3->set('order', $order);
        $f3->set('surat_masuk', $suratMasuk);
        $f3->set('tinjauan', $tinjauan);
        $f3->set('proposal', $proposal);
        $f3->set('kalkulasi_lingkungan', $kalkulasiLingkungan);
        $f3->set('kalkulasi_items', $kalkulasiLingkungan);
        $f3->set('daftar_metode', $daftarMetode);
        $f3->set('daftar_lab_eksternal', $daftarLabEksternal);
        $f3->set('can_edit_lingkungan', $canEditLingkungan);
        $f3->set('lingkungan_lock_message', $lingkunganLockMessage);
        $f3->set('penawaran', $penawaran);
        $f3->set('sp', $penawaran);
        $canEditPelayanan = ($this->isTimMitra() || $isSuperadmin) && ($canKoreksi || (!$tinjauanSelesai && !$isOrderDealOrSelesai && !$isOrderSelesai));
        $canEditTinjauan = ($isKetuaTimDivisi || $isSuperadmin) && ($canKoreksi || (!$tinjauanSelesai && !$isOrderDealOrSelesai && !$isOrderSelesai));
        $f3->set('can_edit_pelayanan', $canEditPelayanan);
        $f3->set('can_edit_tinjauan', $canEditTinjauan);
        $f3->set('can_edit_proposal', $canEditProposal);
        $f3->set('can_review_proposal', $canReviewProposal);
        $f3->set('is_revisi', $isRevisi);
        $f3->set('is_ketua_selulosa', $isKetuaSelulosa);
        $f3->set('is_ketua_tim_order', $isKetuaTimDivisi);
        $f3->set('is_katim_is_pic', ($isKetuaTimDivisi && ($isPic || $isSuperadmin)));
        $f3->set('durasi_nilai', $durasiNilai);
        $f3->set('durasi_satuan', $durasiSatuan);
        $f3->set('durasi_nilai', $durasiNilai);
        $f3->set('durasi_satuan', $durasiSatuan);
        $durasiSatuanProposal = 'Hari Kerja';
        if (!empty($proposal['durasi_kegiatan'])) {
            if (stripos($proposal['durasi_kegiatan'], 'tahun') !== false) {
                $durasiSatuanProposal = 'Tahun';
            } elseif (stripos($proposal['durasi_kegiatan'], 'bulan') !== false) {
                $durasiSatuanProposal = 'Bulan';
            }
        } elseif (!empty($order['spm_durasi_satuan']) && in_array($order['spm_durasi_satuan'], ['Hari Kerja', 'Bulan', 'Tahun'], true)) {
            $durasiSatuanProposal = $order['spm_durasi_satuan'];
        }
        $f3->set('durasi_hari', $durasiHari);
        $f3->set('durasi_satuan', $durasiSatuanProposal);
        $f3->set('spm_layanan_val', "{$durasiNilai} {$durasiSatuan}");
        $f3->set('spm_layanan_val', "{$durasiNilai} {$durasiSatuan}");
        $f3->set('proposal_lock_message', $proposalLockMessage);
        $f3->set('is_proposal_approved', $proposalDisetujui);
        $f3->set('proposal_has_file_cost', $proposalHasFileAndCost);
        $f3->set('proposal_activity_logs', $proposalActivityLogs);
        $f3->set('can_manage_pembayaran', ($isSuperadmin || $this->isKeuangan() || $userRole === 'keuangan'));
        $f3->set('opsi_permintaan', [
            'telepon'          => 'Telepon',
            'fax'              => 'Fax',
            'surat'            => 'Surat',
            'email'            => 'E-mail',
            'whatsapp'         => 'WhatsApp',
            'website'          => 'Website',
            'datang_langsung'  => 'Datang langsung',
        ]);

        // Ambil ruang lingkup / penjelasan murni dari Tim Mitra (Tahap 2) tanpa fallback ke judul kegiatan
        $rawMitraDesc = trim($order['deskripsi'] ?? '');
        $judulKegiatan = trim($order['judul_kegiatan'] ?? '');
        $perihalSurat = trim($suratMasuk['perihal'] ?? '');

        $ruangLingkupMitra = '';
        if (!empty($rawMitraDesc) && $rawMitraDesc !== '-' && strpos($rawMitraDesc, 'Klaim Surat Masuk') === false && $rawMitraDesc !== 'Dengan penjelasan sebagai berikut...') {
            if ($rawMitraDesc !== $judulKegiatan && $rawMitraDesc !== $perihalSurat) {
                $ruangLingkupMitra = $rawMitraDesc;
            }
        }
        $f3->set('ruang_lingkup_mitra', $ruangLingkupMitra);
        $f3->set('deskripsi_pelayanan_tampil', $ruangLingkupMitra);
        $f3->set('riwayat_penawaran', $riwayatPenawaran);
        $f3->set('total_penawaran', $totalPenawaran);
        $f3->set('has_penawaran_deal', $hasPenawaranDeal);
        $f3->set('invoices', $invoices);
        $f3->set('riwayat_bayar', $riwayatBayar);
        $f3->set('rekap_keuangan', $rekapKeuangan);

        // Hitung rincian keuangan untuk Tahap 6 Pembayaran
        $biayaAcuan = !empty($penawaran['nominal_penawaran']) ? (float)$penawaran['nominal_penawaran'] : (float)($order['estimasi_biaya'] ?? 0);
        $totalTerbayar = (float)($rekapKeuangan['total_terbayar'] ?? 0);
        $order['biaya_acuan'] = $biayaAcuan;
        $order['terbayar'] = $totalTerbayar;
        $order['sisa_tagihan'] = max(0, $biayaAcuan - $totalTerbayar);
        $order['termin_berikutnya'] = count($riwayatBayar) + 1;
        $order['surat_kesanggupan_bayar'] = !empty($penawaran['surat_kesanggupan_bayar']) ? $penawaran['surat_kesanggupan_bayar'] : ($order['surat_kesanggupan_bayar'] ?? null);
        $order['sp_id'] = $penawaran['id'] ?? null;
        $order['sudah_ada_pembayaran'] = !empty($riwayatBayar);
        $f3->set('order', $order);
        $f3->set('po_detail', $poDetail);
        $f3->set('kontrak_pks', $kontrakPks);
        $f3->set('jadwal_kerja', $jadwalKerja);
        $f3->set('bast', $bast);
        // Peran untuk kartu BAST (Tahap 11): penuh = Superadmin, humas = Humas / Admin PKS, katim = Ketua Tim layanan ini, lihat = lainnya (termasuk Tim Mitra)
        $bastRole = (string) $this->getUserRole();
        $bastSt = (string) ($bast['status_bast'] ?? '');
        $bastMd = $isSuperadmin ? 'penuh' : (($bastRole === 'humas' || $bastRole === 'admin_kontrak') ? 'humas' : (($this->isKetuaTim() && $this->isKetuaTimForOrder($order)) ? 'katim' : 'lihat'));
        // Form BAST tampil langsung di kartu Tahap 11 (iframe ?embed=1, seperti PO dan PKS) kalau peran ini memang bisa mengisinya pada status sekarang
        $f3->set('bast_embed', !empty($bast) && (($bastMd === 'penuh' && $bastSt !== 'selesai') || ($bastMd === 'katim' && $bastSt === 'draft') || ($bastMd === 'humas' && $bastSt === 'proses_ttd')));
        $f3->set('bast_embed_url', $f3->get('BASE') . '/order/' . (int) $id . '/bast/buat?embed=1');
        $f3->set('bast_mode', $isSuperadmin ? 'penuh' : (($bastRole === 'humas' || $bastRole === 'admin_kontrak') ? 'humas' : (($this->isKetuaTim() && $this->isKetuaTimForOrder($order)) ? 'katim' : 'lihat')));
        $f3->set('daftar_customer', $daftarCustomer);
        $f3->set('daftar_pic', $daftarPic);

        $curUserId = (int)$this->getUserId();
        $pelaksanaId = !empty($order['ketua_pelaksana_id']) ? (int)$order['ketua_pelaksana_id'] : 0;
        $isPicPo = ($curUserId > 0 && $curUserId === $pelaksanaId);
        $f3->set('is_pic_po', $isPicPo);
        // Pemisahan hak Tahap 7: PIC/Tim Teknis hanya catat draf data sampel; Aktivasi SPM eksklusif Ketua Tim OPTI & Superadmin
        $f3->set('can_input_sampel', (($isSuperadmin || $isKetuaTimDivisi || $isPicPo || $isPic) && (!$isOrderSelesai || $canKoreksi)));
        $f3->set('can_aktif_spm', (($isSuperadmin || $isKetuaTimDivisi) && (!$isOrderSelesai || $canKoreksi)));

        $kalkulasiSpm = null;
        $tglMulaiSpm = !empty($order['tanggal_spm_mulai']) ? $order['tanggal_spm_mulai'] : (!empty($order['tanggal_terima_sampel']) ? $order['tanggal_terima_sampel'] : null);
        if (!empty($tglMulaiSpm)) {
            $durasiNilai = !empty($order['spm_durasi_nilai']) ? (int)$order['spm_durasi_nilai'] : (!empty($order['durasi_hari_kerja']) ? (int)$order['durasi_hari_kerja'] : 30);
            $durasiSatuan = !empty($order['spm_durasi_satuan']) ? $order['spm_durasi_satuan'] : 'Hari Kerja';
            $kalkulasiSpm = $orderModel->hitungDeadlineFleksibel($tglMulaiSpm, $durasiNilai, $durasiSatuan);
        }
        $f3->set('kalkulasi_spm', $kalkulasiSpm);

        // Persiapan data Formulir Penawaran Langsung di Detail Order (Tahap 5)
        $spExisting = $penawaran;
        if (!empty($spExisting['status_respon_klien_tersimpan'])) {
            $spExisting['status_respon_klien'] = $spExisting['status_respon_klien_tersimpan'];
        }
        if (!empty($spExisting['perusahaan'])) {
            $spExisting['perusahaan'] = preg_replace('/^((?:PT|CV|UD|PD|Yayasan)\.?\s*){2,}/i', '$1 ', $spExisting['perusahaan']);
        }
        if (!empty($order['nama_perusahaan'])) {
            $order['nama_perusahaan'] = preg_replace('/^((?:PT|CV|UD|PD|Yayasan)\.?\s*){2,}/i', '$1 ', $order['nama_perusahaan']);
        }

        if (!empty($spExisting['nomor_surat']) && preg_match('/^\d+\/BBSPJIS\/MS\//i', $spExisting['nomor_surat'])) {
            $spExisting['nomor_surat'] = 'B/' . $spExisting['nomor_surat'];
        }

        // Cek apakah penawaran yang ada sebelumnya berstatus ditolak / batal / minta revisi baru (abaikan jika masih draft)
        $isSpDitolak = !empty($spExisting) && ($spExisting['status'] ?? '') !== 'draft' && in_array(strtolower($spExisting['status_respon_klien'] ?? ''), ['batal', 'tolak', 'ditolak']);
        $modeGet = strtolower((string)($f3->get('GET.mode') ?? ''));
        $isModeBaru = in_array($modeGet, ['baru', 'revisi', 'nego']);
        $isRevisiBaru = ($isSpDitolak || $isModeBaru);

        // Nomor baru berikutnya yang otomatis di-generate sistem
        $nomorSuratBaru = $spModel->generateNomorSurat();
        if (preg_match('/^\d+\/BBSPJIS\/MS\//i', $nomorSuratBaru)) {
            $nomorSuratBaru = 'B/' . $nomorSuratBaru;
        }

        $nomorSuratLama = !empty($spExisting['nomor_surat']) ? $spExisting['nomor_surat'] : '';

        // Jika SP sebelumnya ditolak atau mode revisi baru, otomatis gunakan nomor urut berikutnya (misal 06 ditolak -> otomatis ke 07)
        if ($isRevisiBaru) {
            $nomorSuratOtomatis = $nomorSuratBaru;
        } else {
            $nomorSuratOtomatis = !empty($nomorSuratLama) ? $nomorSuratLama : $nomorSuratBaru;
        }

        $canEditPenawaran = ($this->hasPermission('penawaran:create') || $this->hasPermission('penawaran:edit') || $isSuperadmin || $this->isAdminOrder() || $this->isTimMitra());

        $defaultNominal = 0;
        if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan' && !empty($kalkulasiLingkungan)) {
            $totalBruto = 0;
            foreach ($kalkulasiLingkungan as $kIt) {
                $totalBruto += (float)$kIt['total_biaya_item'];
            }
            $diskonPenawaran = (float)($order['diskon_penawaran'] ?? 0);
            $defaultNominal = max(0.0, $totalBruto - $diskonPenawaran);
        } elseif (($order['jenis_layanan_opti'] ?? '') === 'selulosa' && !empty($proposal)) {
            $defaultNominal = (float)($proposal['estimasi_total_biaya'] ?: ($order['estimasi_biaya'] ?: 0));
        } else {
            $defaultNominal = (float)($order['estimasi_biaya'] ?: 0);
        }

        if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan') {
            $defaultPejabatNama = 'Dodiet Prasetyo';
            $defaultJabatanPejabat = 'Kepala';
            $defaultHal = '';
            $defaultLampiranTeks = '1 (satu) lembar';
        } else {
            $defaultPejabatNama = 'Dodiet Prasetyo';
            $defaultJabatanPejabat = 'Kepala';
            $defaultHal = '';
            $defaultLampiranTeks = '1 (satu) lembar';
        }

        list($penandatanganList, $jabatanList) = $this->getMasterPenandatanganData();

        $lampiranUserExisting = !empty($spExisting['file_lampiran_user'])
            ? str_replace('\\', '/', (string)$spExisting['file_lampiran_user'])
            : str_replace('\\', '/', (string)($_SESSION['pending_lampiran_sp_' . $id] ?? ''));

        $hasCatatanKelayakan = false;
        $hasKendalaKelayakan = false;
        if (!empty($tinjauan)) {
            $hasCatatanKelayakan = !empty(trim($tinjauan['sdm_catatan'] ?? ''))
                || !empty(trim($tinjauan['peralatan_catatan'] ?? ''))
                || !empty(trim($tinjauan['bahan_catatan'] ?? ''))
                || !empty(trim($tinjauan['metode_catatan'] ?? ''))
                || !empty(trim($tinjauan['alasan_penolakan'] ?? ''));
            $hasKendalaKelayakan = (isset($tinjauan['sdm_tersedia']) && empty($tinjauan['sdm_tersedia']))
                || (isset($tinjauan['peralatan_tersedia']) && empty($tinjauan['peralatan_tersedia']))
                || (isset($tinjauan['bahan_tersedia']) && empty($tinjauan['bahan_tersedia']))
                || (isset($tinjauan['metode_tersedia']) && empty($tinjauan['metode_tersedia']))
                || (($tinjauan['keputusan'] ?? '') === 'tidak_dapat_dilaksanakan');
        }

        $isLockedDeal = false;
        $orderHasDeal = $isOrderDealOrSelesai || (($order['status_penawaran'] ?? '') === 'deal') || (!empty($spExisting) && ($spExisting['status'] ?? '') !== 'draft' && ($spExisting['status_respon_klien'] ?? '') === 'deal');
        if ($orderHasDeal || $isOrderSelesai) {
            $isLunas = ($order['status_keuangan'] ?? '') === 'lunas';
            $hasBayar = !empty($riwayatBayar);
            $hasPo = !empty($order['po_id']);
            $isPelaksanaan = in_array($order['status_pelaksanaan'] ?? '', ['sedang_berjalan', 'evaluasi_laporan', 'revisi_laporan', 'laporan_selesai']);
            if ($isLunas || $hasBayar || $hasPo || $isPelaksanaan || ($order['status_penawaran'] ?? '') === 'deal' || $isOrderDealOrSelesai || $isOrderSelesai) {
                $isLockedDeal = true;
            }
        }
        if (($isLockedDeal || $orderHasDeal || $isOrderSelesai) && !$canKoreksi) {
            $canEditPenawaran = false;
        }

        $currentNomorSurat = $isRevisiBaru ? $nomorSuratBaru : (!empty($nomorSuratLama) ? $nomorSuratLama : $nomorSuratBaru);
        $isNomorSuratLengkap = !empty($currentNomorSurat) && strpos($currentNomorSurat, '...') === false && strpos($currentNomorSurat, '..') === false;
        $f3->set('is_nomor_surat_lengkap', $isNomorSuratLengkap);

        $pembuatNama = $_SESSION['user']['nama'] ?? ($_SESSION['nama_lengkap'] ?? ($spExisting['pembuat_nama'] ?? 'Tim Mitra BBSPJIS'));

        // Media permintaan masuk tersinkronisasi dari data permohonan asal (surat masuk / input permohonan baru)
        $mediaRaw = !empty($order['media_permohonan']) 
            ? $order['media_permohonan'] 
            : (!empty($spExisting['permintaan_melalui']) 
                ? $spExisting['permintaan_melalui'] 
                : (!empty($order['permintaan_melalui']) 
                    ? $order['permintaan_melalui'] 
                    : (!empty($order['id_surat_masuk']) ? 'surat' : 'whatsapp')));

        $mediaLabels = [
            'surat'           => 'Surat Resmi',
            'surat_resmi'     => 'Surat Resmi',
            'email'           => 'E-mail',
            'whatsapp'        => 'WhatsApp',
            'telepon'         => 'Telepon',
            'fax'             => 'Fax',
            'website'         => 'Website',
            'datang_langsung' => 'Datang Langsung',
        ];
        $mediaPermintaanVal = strtolower(trim((string)$mediaRaw));
        if ($mediaPermintaanVal === 'surat_resmi') {
            $mediaPermintaanVal = 'surat';
        }
        $mediaPermintaanLabel = $mediaLabels[$mediaPermintaanVal] ?? (ucfirst(str_replace('_', ' ', $mediaPermintaanVal)));
        $f3->set('media_permintaan_val', $mediaPermintaanVal);
        $f3->set('media_permintaan_label', $mediaPermintaanLabel);

        $f3->set('all_sp', $riwayatPenawaran);
        $f3->set('sp_existing', $spExisting);
        $f3->set('nomor_surat_otomatis', $nomorSuratOtomatis);
        $f3->set('can_edit', $canEditPenawaran);
        $f3->set('default_nominal', $defaultNominal);
        $f3->set('default_pejabat_nama', $defaultPejabatNama);
        $f3->set('default_jabatan_pejabat', $defaultJabatanPejabat);
        $f3->set('default_hal', $defaultHal);
        $f3->set('default_lampiran_teks', $defaultLampiranTeks);
        $f3->set('daftar_penandatangan', $penandatanganList);
        $f3->set('daftar_jabatan', $jabatanList);
        $f3->set('lampiran_user_existing', $lampiranUserExisting);
        $f3->set('has_catatan_kelayakan', $hasCatatanKelayakan);
        $f3->set('has_kendala_kelayakan', $hasKendalaKelayakan);
        $f3->set('is_locked_deal', $isLockedDeal);
        $f3->set('is_revisi_baru', $isRevisiBaru);
        $f3->set('is_sp_ditolak', $isSpDitolak);
        $f3->set('nomor_surat_baru', $nomorSuratBaru);
        $f3->set('nomor_surat_lama', $nomorSuratLama);
        $f3->set('revisi_ke', $totalPenawaran + 1);
        $f3->set('kalkulasi', $kalkulasiLingkungan);
        $f3->set('pembuat_nama', $pembuatNama);
        $f3->set('is_embedded_in_detail', true);

        // Data Proposal Teknis & Berkas Lampiran untuk Formulir Penawaran (Tahap 5)
        $proposalFile = !empty($proposal['file_proposal']) ? str_replace('\\', '/', trim((string)$proposal['file_proposal'])) : '';
        $proposalFileExists = false;
        if (!empty($proposalFile)) {
            $cleanPath = ltrim($proposalFile, '/\\');
            $candidates = [
                $proposalFile,
                $cleanPath,
                'public/' . $cleanPath,
                (strpos($cleanPath, 'public/') === 0 ? substr($cleanPath, 7) : $cleanPath),
                __DIR__ . '/../../' . $cleanPath,
                __DIR__ . '/../../public/' . $cleanPath,
                dirname(__DIR__, 2) . '/' . $cleanPath,
                dirname(__DIR__, 2) . '/public/' . $cleanPath,
            ];
            foreach ($candidates as $cand) {
                if (!empty($cand) && is_file($cand)) {
                    $proposalFileExists = true;
                    if (is_file('public/' . $cleanPath)) {
                        $proposalFile = 'public/' . $cleanPath;
                    } elseif (is_file($cleanPath)) {
                        $proposalFile = $cleanPath;
                    }
                    break;
                }
            }
            if (!$proposalFileExists && !empty($proposal['file_proposal'])) {
                $proposalFileExists = true;
            }
        }
        $f3->set('proposal_file', $proposalFile);
        $f3->set('proposal_file_exists', $proposalFileExists);

        $tabelRincianJsonExisting = !empty($spExisting['tabel_rincian_json']) ? (string)$spExisting['tabel_rincian_json'] : '[]';
        $tabelRincianParsed = json_decode($tabelRincianJsonExisting, true);
        $sumberLampiranDefault = 'proposal';
        if (is_array($tabelRincianParsed) && !empty($tabelRincianParsed) && empty($lampiranUserExisting)) {
            $sumberLampiranDefault = 'rincian_biaya';
        }
        $f3->set('tabel_rincian_json_existing', $tabelRincianJsonExisting);
        $f3->set('sumber_lampiran_default', $sumberLampiranDefault);
        $f3->set('default_ruang_lingkup', '');

        // Resolusi Status 8-Tahap Progress Stepper secara berurutan (Strict Sequential Workflow BBSPJIS):
        $isSelulosa = (($order['jenis_layanan_opti'] ?? '') === 'selulosa');
        $isLingkungan = (($order['jenis_layanan_opti'] ?? '') === 'lingkungan');
        $hasLayanan = in_array($order['jenis_layanan_opti'] ?? '', ['selulosa', 'lingkungan']);

        // Step 1: Surat Masuk (selalu selesai karena order sudah tercatat)
        $isSuratMasukDone = true;

        // Step 2: Form Pelayanan (selesai jika formulir telah dikirim ke Ka. Tim dan jenis layanan sudah ditentukan)
        $isMasihDraftPelayanan = in_array($order['status'] ?? '', ['permintaan_masuk', 'draft_disimpan', 'draft', ''], true)
            && !in_array($order['status_tinjauan'] ?? '', ['layak', 'tidak_layak'], true);
        $isPelayananSentToKatim = !empty($order['status_tinjauan']) && in_array($order['status_tinjauan'], ['menunggu', 'layak', 'tidak_layak'], true);
        $hasMovedPastStage2 = !$isMasihDraftPelayanan && (($order['status'] ?? '') !== 'baru' || (!empty($tinjauan) && empty($tinjauan['is_draft'])));
        $isFormPelayananDone = !$isMasihDraftPelayanan && ($isPelayananSentToKatim || $hasMovedPastStage2) && $hasLayanan;

        // Step 3: Kaji Kelayakan (selesai jika kaji ulang kelayakan disetujui dan bukan draf)
        $tinjauanDisetujui = (($order['status_tinjauan'] ?? '') === 'layak') && (empty($tinjauan) || empty($tinjauan['is_draft']));
        $isTinjauanDone = $isFormPelayananDone && $tinjauanDisetujui;

        // Step 4: Proposal Teknis (Terpadu untuk OPTI Selulosa & OPTI Lingkungan)
        $hasPenawaran = !empty($penawaran);
        $proposalHasFileAndCost = !empty($proposal) && !empty($proposal['file_proposal']) && (float)($proposal['estimasi_total_biaya'] ?? 0) > 0 && !empty($durasiHari) && (int)$durasiHari > 0;
        $isLegacyKalkulasiApproved = $isLingkungan && !empty($kalkulasiLingkungan) && empty($proposal)
            && in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'], true);

        if ($hasLayanan) {
            $isPropDraftOrPending = in_array($order['status_proposal_biaya'] ?? '', ['draft', 'draft_disimpan', 'menunggu_pjt', 'menunggu_approval', 'perlu_revisi']) ||
                                    in_array($proposal['status_proposal'] ?? '', ['draft', 'draft_disimpan', 'diajukan', 'ditolak', 'revisi']);

            $isProposalApproved = $isTinjauanDone && !$isPropDraftOrPending && (
                ($proposalHasFileAndCost && (
                    in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui']) ||
                    in_array($proposal['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'])
                )) ||
                $isLegacyKalkulasiApproved ||
                $hasPenawaran
            );
            $isStep4Done = $isProposalApproved;
        } else {
            // Layanan belum ditentukan: Step 3 dan Step 4 BELUM SELESAI
            $isProposalApproved = false;
            $isStep4Done = false;
        }

        // Step 5: Penawaran DEAL & Sudah Didisposisikan ke Tim Keuangan
        $isDisposisiKeuangan = $hasPenawaranDeal && (
            in_array($order['status_keuangan'] ?? '', ['menunggu_pembayaran', 'terbayar_sebagian', 'lunas']) ||
            !empty($riwayatBayar)
        );
        $f3->set('is_disposisi_keuangan', $isDisposisiKeuangan);

        // Tahap 5 selesai jika Step 4 Selesai, Penawaran DEAL, dan Telah Didisposisikan ke Keuangan
        $isStep5Done = $isStep4Done && $hasPenawaranDeal && $isDisposisiKeuangan;

        // Step 6: Pembayaran
        // Status pembayaran yang sebenarnya: "ada baris pembayaran" BUKAN berarti lunas (bisa baru termin pertama / sebagian).
        $bayarTotal = 0.0;
        $bayarTermin = 0;      // termin terakhir yang sudah tercatat (ditampilkan sebagai "Termin N")
        $bayarBaris = 0;
        $punyaKesanggupan = false;
        // Pertahankan $drafKesanggupan yang sudah dipisahkan dari $rawBayar sebelumnya (jangan di-reset ke null)
        if (!isset($drafKesanggupan)) {
            $drafKesanggupan = null;
        }
        $riwayatBayarValid = [];
        foreach ((array)$riwayatBayar as $rb) {
            if (!empty($rb['is_kesanggupan_bayar'])) {
                if (($rb['status_verifikasi'] ?? '') === 'terverifikasi') {
                    $punyaKesanggupan = true;
                    $riwayatBayarValid[] = $rb;
                } else {
                    $drafKesanggupan = $rb;
                }
                continue;
            }
            if (($rb['status_verifikasi'] ?? 'terverifikasi') === 'terverifikasi') {
                $bayarTotal += (float)($rb['jumlah'] ?? 0);
                $bayarBaris++;
                $bayarTermin = max($bayarTermin, (int)($rb['termin_ke'] ?? 0));
                $riwayatBayarValid[] = $rb;
            }
        }
        $f3->set('riwayat_bayar', $riwayatBayarValid);
        $f3->set('draf_kesanggupan', $drafKesanggupan);
        if ($bayarTermin <= 0) { $bayarTermin = max(1, $bayarBaris); }
        $f3->set('bayar_termin', $bayarTermin);
        $bayarAcuan = !empty($penawaran['nominal_penawaran']) ? (float)$penawaran['nominal_penawaran'] : (float)($order['estimasi_biaya'] ?? 0);
        $statusKeuOrder = $order['status_keuangan'] ?? '';
        if ($statusKeuOrder === 'lunas' || ($bayarAcuan > 0 && $bayarTotal >= $bayarAcuan)) {
            $bayarStatus = 'lunas';
        } elseif ($bayarTotal > 0 || $statusKeuOrder === 'terbayar_sebagian') {
            $bayarStatus = 'sebagian';
        } elseif ($punyaKesanggupan) {
            $bayarStatus = 'kesanggupan';
        } else {
            $bayarStatus = 'belum';
        }
        // Tahap 6 dianggap tuntas (membuka Tahap 7 & 8) kalau lunas, atau SKB terverifikasi Keuangan, atau ada file SKB + pembayaran termin terverifikasi
        $punyaFileSkb = !empty(trim((string)($penawaran['surat_kesanggupan_bayar'] ?? '')));
        $punyaKesanggupan = $punyaKesanggupan || ($punyaFileSkb && $bayarTotal > 0);
        $bayarTuntas = ($bayarStatus === 'lunas' || $punyaKesanggupan);
        $f3->set('punya_kesanggupan', $punyaKesanggupan);
        $f3->set('bayar_status', $bayarStatus);
        $f3->set('bayar_tuntas', $bayarTuntas);
        $f3->set('bayar_total', $bayarTotal);
        $f3->set('bayar_acuan', $bayarAcuan);
        $f3->set('bayar_sisa', max(0, $bayarAcuan - $bayarTotal));

        // Tahap 7 (SPM) & Tahap 8 (PO) wajib pembayaran LUNAS atau Surat Kesanggupan Bayar terverifikasi
        $bayarMulai = $bayarTuntas;
        $f3->set('bayar_mulai', $bayarTuntas);
        $isPembayaranMulai = $isStep5Done && $bayarTuntas;

        // Khusus Lingkungan: Proposal teknis diunggah pasca pembayaran
        $proposalLingkunganUploaded = !empty($proposal) && !empty($proposal['file_proposal']);
        $f3->set('proposal_lingkungan_uploaded', $proposalLingkunganUploaded);

        // Step 7: Aktivasi SPM (selesai jika titik awal pengerjaan / SPM telah dicatat)
        $isSpmDone = $isPembayaranMulai && (
            !empty($order['tanggal_spm_mulai']) ||
            !empty($order['tanggal_terima_sampel'])
        );

        // Indikator 3 Prasyarat Aktivasi SPM (Pembayaran, Data Sampel, Status PKS) untuk verifikasi Ketua Tim
        // Tanggal Data Sampel mempertahankan tanggal pencatatan pertama (first-time only)
        $tglSampelInfo = (!empty($order['tanggal_spm_draft']) && strpos((string)$order['tanggal_spm_draft'], '0000') !== 0)
            ? $order['tanggal_spm_draft']
            : (!empty($order['tanggal_terima_sampel'])
                ? $order['tanggal_terima_sampel']
                : (!empty($order['tanggal_spm_mulai']) ? $order['tanggal_spm_mulai'] : ''));
        $isSampelTercatat = !empty($tglSampelInfo)
            || !empty(trim((string)($order['catatan_trigger_spm'] ?? '')))
            || !empty($order['file_bukti_sampel']);
        $pksNomorInfo = !empty($kontrakPks['nomor_pks'])
            ? trim((string)$kontrakPks['nomor_pks'])
            : (!empty($poKegiatan['kontrak_nomor']) ? trim((string)$poKegiatan['kontrak_nomor']) : '');
        $isPksAda = ($pksNomorInfo !== '')
            || !empty($kontrakPks['id'])
            || (!empty($poKegiatan['kontrak_status']) && $poKegiatan['kontrak_status'] === 'selesai');
        $fmtTglIndo = function ($raw) {
            $raw = trim((string)$raw);
            if ($raw === '' || strpos($raw, '0000') === 0) return '';
            $ts = strtotime($raw);
            if (!$ts) return '';
            $bln = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
            return date('j', $ts) . ' ' . $bln[(int)date('n', $ts)] . ' ' . date('Y', $ts);
        };

        // Pastikan kolom pengunci tanggal first-time only untuk 3 prasyarat SPM tersedia
        $isValidDate = function ($v) {
            $s = trim((string)$v);
            return ($s !== '' && strpos($s, '0000') !== 0 && strtotime($s) !== false);
        };
        try {
            $cekCols = $this->db->exec("SHOW COLUMNS FROM order_layanan WHERE Field IN ('tgl_prasyarat_bayar', 'tgl_prasyarat_pks')");
            $existingCols = array_column($cekCols ?: [], 'Field');
            if (!in_array('tgl_prasyarat_bayar', $existingCols, true)) {
                $this->db->exec("ALTER TABLE order_layanan ADD COLUMN tgl_prasyarat_bayar DATE NULL AFTER tanggal_spm_draft");
            }
            if (!in_array('tgl_prasyarat_pks', $existingCols, true)) {
                $this->db->exec("ALTER TABLE order_layanan ADD COLUMN tgl_prasyarat_pks DATE NULL AFTER tgl_prasyarat_bayar");
            }
        } catch (\Throwable $eColPrasyarat) {}

        // 1. Tanggal Pembayaran (first-time only, dikunci sekali saat pertama kali terverifikasi)
        $tglBayarRaw = trim((string)($order['tgl_prasyarat_bayar'] ?? ''));
        if ($bayarTuntas && !$isValidDate($tglBayarRaw)) {
            try {
                $rBayar = $this->db->exec(
                    "SELECT MIN(COALESCE(NULLIF(tanggal_pengesahan, '0000-00-00'), NULLIF(tanggal_bayar, '0000-00-00'), DATE(created_at))) AS tgl
                     FROM opti_pembayaran
                     WHERE order_id = ? AND status_verifikasi = 'terverifikasi'",
                    [1 => (int)$id]
                );
                $tglBayarRaw = trim((string)($rBayar[0]['tgl'] ?? ''));
                if (!$isValidDate($tglBayarRaw)) {
                    $tglBayarRaw = date('Y-m-d');
                }
                $this->db->exec(
                    "UPDATE order_layanan SET tgl_prasyarat_bayar = ? WHERE id = ? AND (tgl_prasyarat_bayar IS NULL OR tgl_prasyarat_bayar = '0000-00-00')",
                    [1 => date('Y-m-d', strtotime($tglBayarRaw)), 2 => (int)$id]
                );
            } catch (\Throwable $e) {
                $tglBayarRaw = '';
            }
        }

        // 2. Tanggal Data Sampel (first-time only, dikunci di tanggal_spm_draft jika belum terisi)
        if ($isSampelTercatat && !$isValidDate($order['tanggal_spm_draft'] ?? '') && $isValidDate($tglSampelInfo)) {
            try {
                $this->db->exec(
                    "UPDATE order_layanan SET tanggal_spm_draft = ? WHERE id = ? AND (tanggal_spm_draft IS NULL OR tanggal_spm_draft = '0000-00-00')",
                    [1 => date('Y-m-d', strtotime($tglSampelInfo)), 2 => (int)$id]
                );
            } catch (\Throwable $e) {}
        }

        // 3. Tanggal Status PKS (first-time only, dikunci sekali saat PKS pertama kali tercatat)
        $tglPksRaw = trim((string)($order['tgl_prasyarat_pks'] ?? ''));
        if ($isPksAda && !$isValidDate($tglPksRaw)) {
            $tglPksRaw = !empty($kontrakPks['tanggal_pks'])
                ? trim((string)$kontrakPks['tanggal_pks'])
                : (!empty($poKegiatan['kontrak_dibuat_at'])
                    ? trim((string)$poKegiatan['kontrak_dibuat_at'])
                    : (!empty($kontrakPks['created_at']) ? trim((string)$kontrakPks['created_at']) : date('Y-m-d')));
            if ($isValidDate($tglPksRaw)) {
                try {
                    $this->db->exec(
                        "UPDATE order_layanan SET tgl_prasyarat_pks = ? WHERE id = ? AND (tgl_prasyarat_pks IS NULL OR tgl_prasyarat_pks = '0000-00-00')",
                        [1 => date('Y-m-d', strtotime($tglPksRaw)), 2 => (int)$id]
                    );
                } catch (\Throwable $e) {}
            }
        }

        $isPksWajibSpm = (strtolower(trim((string)($order['jenis_layanan_opti'] ?? ''))) !== 'selulosa');
        $f3->set('spm_prasyarat', [
            'pembayaran_ok'      => (bool)$bayarTuntas,
            'pembayaran_label'   => $bayarTuntas
                ? ($bayarStatus === 'lunas' ? 'Lunas' : 'Kesanggupan Bayar (SKB)')
                : 'Belum Dibayar',
            'pembayaran_tanggal' => $bayarTuntas ? $fmtTglIndo($tglBayarRaw) : '',
            'sampel_ok'          => $isSampelTercatat,
            'sampel_label'       => $isSampelTercatat
                ? ($isSpmDone ? 'SPM Aktif' : 'Sampel Diterima')
                : 'Belum Dicatat',
            'sampel_tanggal'     => $isSampelTercatat ? $fmtTglIndo($tglSampelInfo) : '',
            'pks_ok'             => $isPksAda,
            'pks_wajib'          => $isPksWajibSpm,
            'pks_label'          => $isPksAda
                ? ($pksNomorInfo !== '' ? ('PKS ' . $pksNomorInfo) : 'PKS Tersedia')
                : ($isPksWajibSpm ? 'Belum Selesai' : 'Belum Selesai (Bisa Menyusul)'),
            'pks_tanggal'        => $isPksAda ? $fmtTglIndo($tglPksRaw) : '',
            'all_ok'             => ((bool)$bayarTuntas && $isSampelTercatat && (!$isPksWajibSpm || $isPksAda)),
        ]);

        // PO terbuka kalau pembayaran LUNAS (atau SKB terverifikasi) DAN SPM aktif
        $poTerbuka = ($isSpmDone && $bayarTuntas);
        $f3->set('po_terbuka', $poTerbuka);
        if (!$poTerbuka) {
            $sisaTxt = 'Rp ' . number_format(max(0, $bayarAcuan - $bayarTotal), 0, ',', '.');
            if (!$isSpmDone && !$bayarTuntas) {
                $f3->set('po_kunci_badge', 'Terkunci (Menunggu Pelunasan & SPM)');
                $f3->set('po_kunci_pesan', 'Penerbitan PO dibuka setelah pembayaran <strong>lunas</strong> (atau Surat Kesanggupan Bayar terverifikasi) pada <strong>Tahap 7</strong> dan SPM diaktifkan pada <strong>Tahap 8</strong>.');
            } elseif (!$bayarTuntas) {
                $f3->set('po_kunci_badge', 'Terkunci (Menunggu Pelunasan)');
                $f3->set('po_kunci_pesan', 'Penerbitan PO dibuka setelah pembayaran <strong>lunas</strong> (sisa tagihan: ' . $sisaTxt . ') atau Surat Kesanggupan Bayar terverifikasi pada <strong>Tahap 7</strong>.');
            } else {
                $f3->set('po_kunci_badge', 'Terkunci (Menunggu SPM)');
                $f3->set('po_kunci_pesan', 'Pembayaran sudah tuntas. Penerbitan PO dibuka setelah titik awal pengerjaan / SPM diaktifkan pada <strong>Tahap 8</strong>.');
            }
        } else {
            $f3->set('po_kunci_badge', '');
            $f3->set('po_kunci_pesan', '');
        }

        // Step 8: Petunjuk Operasional (PO)
        // Selesai jika PO sudah terbit dan pengerjaan lab selesai / ada BAST
        $poKegiatanAktif = (!empty($poKegiatan) && !empty($poKegiatan['validasi_keuangan_at']));
        // PO bertanda tangan: BAST (Tahap 9) baru terbuka setelah Ketua Tim mengunggah PO yang sudah ditandatangani.
        // Tidak dikunci: order yang sudah punya BAST, order berstatus selesai, dan order dengan PO versi lama (tanpa baris po_kegiatan).
        $poTtdAda = (!empty($poKegiatan) && !empty($poKegiatan['po_ttd_file']));
        $poTtdWajib = (!empty($poKegiatan) && empty($bast) && ($order['status'] ?? '') !== 'selesai');
        // Setelah PO bertanda tangan diunggah, Laporan Akhir terbuka; BAST baru terbuka setelah PKS dibuat Humas dan Laporan Akhir selesai.
        $poKontrakLegacy = (!empty($poKegiatan) && !empty($poKegiatan['kontrak_dibuat_at']));
        // PKS kini per ORDER dan dibuat setelah Penawaran DEAL (Tahap 6, paralel dengan pembayaran), jadi statusnya dibaca dari pks_kontrak, bukan dari PO.
        $pksRow = null;
        try {
            \PksKontrakController::pastikanSkema($this->db);
            $pr = $this->db->exec("SELECT * FROM pks_kontrak WHERE order_id = ? ORDER BY (status = 'selesai') DESC, id DESC LIMIT 1", [1 => (int) $id]);
            $pksRow = !empty($pr) ? $pr[0] : null;
        } catch (\Throwable $e) { $pksRow = null; }
        $pksSelesai = ($pksRow !== null && ($pksRow['status'] ?? '') === 'selesai');
        $poKontrakAda = ($poKontrakLegacy || $pksSelesai);
        // Sinkronkan status PKS dari pks_kontrak (Tahap 6 paralel) ke indikator 3 Prasyarat Aktivasi SPM
        if ($pksSelesai || $poKontrakAda) {
            $spmPrasyaratCur = $f3->get('spm_prasyarat');
            if (is_array($spmPrasyaratCur)) {
                $pksNoPras = !empty($pksRow['nomor_pks'])
                    ? trim((string)$pksRow['nomor_pks'])
                    : (!empty($poKegiatan['kontrak_nomor']) ? trim((string)$poKegiatan['kontrak_nomor']) : '');
                $pksTglPras = !empty($pksRow['pks_ttd_at'])
                    ? $pksRow['pks_ttd_at']
                    : (!empty($pksRow['selesai_at'])
                        ? $pksRow['selesai_at']
                        : (!empty($pksRow['tanggal_pks'])
                            ? $pksRow['tanggal_pks']
                            : (!empty($poKegiatan['kontrak_dibuat_at']) ? $poKegiatan['kontrak_dibuat_at'] : '')));
                $spmPrasyaratCur['pks_ok'] = true;
                $spmPrasyaratCur['pks_label'] = ($pksNoPras !== '') ? ('PKS ' . $pksNoPras) : 'PKS Selesai';
                if ($pksTglPras !== '') {
                    $spmPrasyaratCur['pks_tanggal'] = $fmtTglIndo($pksTglPras);
                }
                $pksWajibCur = isset($spmPrasyaratCur['pks_wajib']) ? (bool)$spmPrasyaratCur['pks_wajib'] : true;
                $spmPrasyaratCur['all_ok'] = (!empty($spmPrasyaratCur['pembayaran_ok']) && !empty($spmPrasyaratCur['sampel_ok']) && (!$pksWajibCur || !empty($spmPrasyaratCur['pks_ok'])));
                $f3->set('spm_prasyarat', $spmPrasyaratCur);
            }
        }
        // Waktu penawaran DEAL (terbaru) = saat PKS "masuk" Humas
        $dealAt = '';
        foreach ((array) $riwayatPenawaran as $spx) {
            if (($spx['status'] ?? '') !== 'draft' && ($spx['status_respon_klien'] ?? '') === 'deal') {
                $tx = trim((string) ($spx['disetujui_klien_at'] ?? ''));
                if ($tx === '' || strpos($tx, '0000') === 0) { $tx = trim((string) ($spx['updated_at'] ?? '')); }
                if ($tx !== '' && strpos($tx, '0000') !== 0 && strtotime($tx) && ($dealAt === '' || strtotime($tx) > strtotime($dealAt))) { $dealAt = $tx; }
            }
        }
        // PO Aktif = PO sudah disetujui PPK BLU. PO bertanda tangan sekarang opsional (hanya pelengkap berkas), jadi tidak lagi jadi syarat.
        $isPoDone = $poTerbuka && (!empty($order['po_id']) || $poKegiatanAktif) && (
            $poKegiatanAktif ||
            (!$poTtdWajib && (
                in_array($order['status'] ?? '', ['selesai']) ||
                ($order['status_pelaksanaan'] ?? '') === 'laporan_selesai' ||
                !empty($bast)
            ))
        );

        // ===== LAPORAN AKHIR (ditambahkan Kaa): Tahap 10 di antara PKS dan BAST =====
        // Selesai = tombol Selesai sudah ditekan (dengan / tanpa file laporan). Order lama (sudah punya BAST / berstatus selesai) dianggap sudah melewati tahap ini.
        $laSelesai = !empty($order['laporan_akhir_selesai_at']) || !empty($bast) || ($order['status'] ?? '') === 'selesai' || ($order['status_pelaksanaan'] ?? '') === 'laporan_selesai';

        // Tahap 9 (BAST) terbuka kalau PO sudah aktif (PO lama via po_id, atau PO Kegiatan yang sudah divalidasi PPK BLU)
        // DAN (PO bertanda tangan sudah diunggah, atau order ini tidak kena kunci PO bertanda tangan).
        $bastTerbuka = (!empty($order['po_id']) || $poKegiatanAktif) && (($poKontrakAda && $laSelesai) || !$poTtdWajib);   // + Laporan Akhir selesai (ditambahkan Kaa)
        $f3->set('po_bast_terbuka', $bastTerbuka);

        // Kontrak (PKS) merupakan langkah Tahap 9 (sebelum BAST di Tahap 10)
        // Terbuka setelah PO bertanda tangan di-upload & PO aktif
        // Form hanya untuk Humas, Admin PKS, dan Superadmin (sama dengan hak akses modul Kontrak).
        $kontrakPoId = (!empty($poKegiatan) && !empty($poKegiatan['id'])) ? (int) $poKegiatan['id'] : 0;
        $kontrakAlur = true;                                                // Selalu aktifkan 10 tahapan alur layanan
        $kontrakAkses = $poKegiatanAktif || ($poKontrakLegacy && $pksRow === null);   // PO Aktif (disetujui PPK BLU) membuka Laporan Akhir dan BAST; PKS sudah tidak bergantung pada PO (dibuat setelah Penawaran DEAL)
        $kontrakMenunggu = ($kontrakAkses && !$poKontrakAda && empty($bast) && ($order['status'] ?? '') !== 'selesai');
        // PKS (Tahap 9) sudah bisa dikerjakan Humas begitu PO diverifikasi Tim Mitra (sama dengan halaman PKS). PO baru berstatus Aktif setelah PPK BLU ACC dan PO TTD di-upload.
        // $kontrakAkses (PO Aktif penuh) tetap dipakai untuk Laporan Akhir dan BAST, jadi keduanya tidak ikut terbuka lebih awal.
        $mitraAcc = (!empty($poKegiatan) && !empty($poKegiatan['tervalidasi_mitra_at']) && strpos((string) $poKegiatan['tervalidasi_mitra_at'], '0000') !== 0);
        // PKS terbuka (Tahap 6) begitu Surat Penawaran berstatus DEAL resmi (selaras dengan menu /pks & badge sidebar). Jalur lama (PO aktif / PO diverifikasi Tim Mitra / PKS sudah ada) tetap membuka supaya order lama tidak terkunci.
        $pksDealBuka = ($isStep4Done && $hasPenawaranDeal && in_array((string) ($order['jenis_layanan_opti'] ?? ''), array('selulosa', 'lingkungan'), true));
        $pksTerbuka = ($pksDealBuka || $pksRow !== null || $kontrakAkses || $mitraAcc);
        $pksDraf = ($pksRow !== null && !$pksSelesai);
        $pksMenunggu = ($pksTerbuka && !$poKontrakAda && empty($bast) && ($order['status'] ?? '') !== 'selesai');

        // ===== LAPORAN AKHIR (ditambahkan Kaa): panel Tahap 10 =====
        $laAkses = $kontrakAkses;                                   // terbuka sejak PO Aktif penuh (PO bertanda tangan sudah di-upload): pengujian berjalan
        $laMenunggu = ($laAkses && !$laSelesai);
        $laBoleh = $this->isSuperadmin() || $this->isKetuaTimForOrder($order)
            || ($this->isTimKerja() && (int) ($order['ketua_pelaksana_id'] ?? 0) === (int) $this->getUserId());
        $laFile = trim((string) ($order['laporan_akhir_file'] ?? ''));
        $laPathFile = dirname(__DIR__, 2) . '/storage/laporan_akhir/' . $laFile;
        $laAda = ($laFile !== '' && basename($laFile) === $laFile && is_file($laPathFile));
        $laBase = $f3->get('BASE') . '/order/' . (int) $id . '/laporan-akhir';
        // Laporan akhir yang sudah ditandatangani (menyusul): file, nama, waktu unggah, dan lama penandatanganan (dari laporan belum TTD diunggah)
        $laTtdFile = trim((string) ($order['laporan_akhir_ttd_file'] ?? ''));
        $laTtdAda = ($laTtdFile !== '' && basename($laTtdFile) === $laTtdFile && is_file(dirname(__DIR__, 2) . '/storage/laporan_akhir/' . $laTtdFile));
        $laTgl = function ($v) { $v = trim((string) $v); return ($v !== '' && strtotime($v)) ? date('d M Y, H:i', strtotime($v)) : ''; };
        $laData = array(
            'id'          => (int) $id,
            'akses'       => (bool) $laAkses,
            'selesai'     => (bool) $laSelesai,
            'boleh'       => (bool) $laBoleh,
            'bast'        => !empty($bast),
            'pks'         => (bool) $poKontrakAda,
            'ada'         => (bool) $laAda,
            'nama'        => $laAda ? (string) ($order['laporan_akhir_nama'] ?? '') : '',
            'ukuran'      => $laAda ? (int) @filesize($laPathFile) : 0,
            'selesai_oleh' => !empty($order['laporan_akhir_selesai_at']) ? (string) ($order['laporan_akhir_selesai_oleh'] ?? '') : '',
            'selesai_at'  => $laTgl($order['laporan_akhir_selesai_at'] ?? ''),
            'ttd'         => array(
                'ada'    => (bool) $laTtdAda,
                'nama'   => $laTtdAda ? (string) ($order['laporan_akhir_ttd_nama'] ?? '') : '',
                'ukuran' => $laTtdAda ? (int) @filesize(dirname(__DIR__, 2) . '/storage/laporan_akhir/' . $laTtdFile) : 0,
                'at'     => $laTtdAda ? $laTgl($order['laporan_akhir_ttd_at'] ?? '') : '',
                'oleh'   => $laTtdAda ? (string) ($order['laporan_akhir_ttd_oleh'] ?? '') : '',
                'awal_at' => $laAda ? $laTgl($order['laporan_akhir_at'] ?? '') : '',
            ),
            'ringkas'     => array(
                'order'     => (string) ($order['nomor_order'] ?? '-'),
                'klien'     => (string) ($order['nama_perusahaan'] ?? '-'),
                'layanan'   => 'OPTI ' . ucfirst((string) ($order['jenis_layanan_opti'] ?? '')),
                'judul'     => (string) ($order['judul_kegiatan'] ?? '-'),
                'penawaran' => (string) (!empty($penawaran['nomor_surat']) ? $penawaran['nomor_surat'] : '-'),
                'po'        => (string) (!empty($poKegiatan['nomor_po']) ? $poKegiatan['nomor_po'] : (string) ($order['nomor_po'] ?? '-')),
                'pks'       => ($poKontrakAda && !empty($poKegiatan['kontrak_nomor'])) ? (string) $poKegiatan['kontrak_nomor'] : '',
            ),
            'url'         => array('lihat' => $laBase, 'unggah' => $laBase . '/unggah', 'hapus' => $laBase . '/hapus', 'selesai' => $laBase . '/selesai',
                                   'ttd_lihat' => $laBase . '/ttd', 'ttd_unggah' => $laBase . '/ttd/unggah', 'ttd_hapus' => $laBase . '/ttd/hapus'),
            // tab Berkas di slide Lihat laporan: berkas order (dicoba berurutan sesuai hak akses peran) + PKS, PKS ttd, Laporan Akhir, BAST
            'poId'        => (int) $kontrakPoId,
            'base'        => (string) $f3->get('BASE'),
            'urlBerkas'   => ($kontrakPoId > 0) ? array($f3->get('BASE') . '/po-kegiatan/' . $kontrakPoId . '/berkas', $f3->get('BASE') . '/po-humas/' . $kontrakPoId . '/berkas') : array(),
            'dokAkhir'    => \BerkasAkhir::daftar($this->db, (int) $id, (int) $kontrakPoId, $this->opsiPksBerkas((int) $id, (int) $kontrakPoId) + array('boleh_ttd' => $this->bolehBukaPksTtd(), 'dengan_po_ttd' => true)),
        );
        $laData['json'] = json_encode($laData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $f3->set('laporan_akhir', $laData);
        $kontrakProg = array('persen' => 0, 'terisi' => 0, 'total' => 0, 'draft' => false);
        if ($pksMenunggu && !$this->isSuperadmin() && !in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true)) {
            $kontrakProg = \PksKontrakController::progresPengisian($this->db, (int) $id);   // PKS per order
        }
        // Data slide "Lihat PO" (tombol di bar bingkai Tahap 9): PO bertanda tangan + riwayat
        $poSlideJson = '';
        // Tampilan atas slide disamakan dengan slide Lihat PO di halaman PKS (badge status, info divisi dan tanggal, alur langkah). Hanya selama PKS belum selesai.
        $poSlideChrome = null;
        if ($kontrakPoId > 0 && !$poKontrakAda) {
            $bln = array('Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des');
            $tglJam = function ($v) use ($bln) { $v = trim((string) $v); if ($v === '' || strpos($v, '0000') === 0 || !strtotime($v)) { return ''; } $t = strtotime($v); return (int) date('j', $t) . ' ' . $bln[(int) date('n', $t) - 1] . ' ' . date('Y H:i', $t); };
            $masukHumas = $tglJam($dealAt !== '' ? $dealAt : (isset($poKegiatan['tervalidasi_mitra_at']) ? $poKegiatan['tervalidasi_mitra_at'] : ''));
            $bacaHumas = '';
            if (!empty($poKegiatan['kontrak_dibaca_at']) && strpos((string) $poKegiatan['kontrak_dibaca_at'], '0000') !== 0
                && (empty($poKegiatan['tervalidasi_mitra_at']) || strtotime((string) $poKegiatan['kontrak_dibaca_at']) >= strtotime((string) $poKegiatan['tervalidasi_mitra_at']))) {
                $bacaHumas = $tglJam($poKegiatan['kontrak_dibaca_at']);
            }
            $poSlideChrome = array(
                'pill'       => $pksDraf ? 'Penyusunan PKS' : 'Menunggu PKS',
                'unduhLabel' => 'Unduh PO',
                'meta'       => 'Divisi <b>' . htmlspecialchars(ucfirst((string) ($order['jenis_layanan_opti'] ?? '-')), ENT_QUOTES, 'UTF-8') . '</b>'
                                . ($masukHumas !== '' ? ' &middot; Masuk Humas ' . $masukHumas : '')
                                . ($bacaHumas !== '' ? ' &middot; Dibuka Humas ' . $bacaHumas : ''),
                'steps'      => array('Penawaran terbit', 'Klien deal', 'Buat PKS (Humas)'),
                'c'          => 3,
                'note'       => $pksDraf ? 'PKS sedang disusun. Humas menyelesaikan PKS.' : 'Penawaran sudah deal. Humas membuat PKS.',
            );
            // PKS yang sedang disusun: tombol Unduh PKS di dock slide (hanya Humas / Admin PKS / Superadmin; PKS yang belum selesai tidak dibuka untuk peran lain)
            if ($pksDraf && ($this->isSuperadmin() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true))) {
                $poSlideChrome['dock'] = array(
                    'hint'   => '<i class="bi bi-hourglass-split"></i> PKS sedang disusun. Unduh untuk memeriksa isinya.',
                    'href2'  => $f3->get('BASE') . '/pks/o/' . (int) $id . '/unduh',
                    'label2' => 'Unduh PKS',
                    'icon2'  => 'bi-download',
                );
            }
        }
        if ($kontrakPoId > 0) {
            $poSlideJson = json_encode(array(
                'chrome'    => $poSlideChrome,
                'nomor'     => (string) (isset($poKegiatan['nomor_po']) ? $poKegiatan['nomor_po'] : ''),
                'sub'       => trim((string) (isset($order['nama_perusahaan']) ? $order['nama_perusahaan'] : '') . ' · ' . (string) (isset($order['nomor_order']) ? $order['nomor_order'] : ''), ' ·'),
                'urlDokumen'      => !empty($poKegiatan['id']) ? ($f3->get('BASE') . '/po-kegiatan/' . (int) $poKegiatan['id'] . '/cetak') : '',
                'urlDokumenUnduh' => !empty($poKegiatan['id']) ? ($f3->get('BASE') . '/po-kegiatan/' . (int) $poKegiatan['id'] . '/unduh') : '',
                'infoTtd'   => \PksKontrakController::infoTtd((array) $poKegiatan),
                'urlDoc'    => !empty($poKegiatan['po_ttd_file']) ? ($f3->get('BASE') . '/order/' . (int) $order['id'] . '/po-ttd') : '',
                'urlUnduh'  => !empty($poKegiatan['po_ttd_file']) ? ($f3->get('BASE') . '/order/' . (int) $order['id'] . '/po-ttd?unduh=1') : '',
                'riwayat'   => \PksKontrakController::riwayatPo((array) $poKegiatan),
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        // Alur waktu PKS (Tahap 6): didisposisi (Penawaran DEAL, PKS masuk Humas) > dibuka Humas > PKS dibuat. Hanya bila kartu PKS sudah terbuka.
        $alurPks = '';
        $okWaktu = function ($v) { $v = trim((string) $v); return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? $v : ''; };
        $aBuka = '';
        $aLacak = false;
        if (!empty($pksTerbuka)) {
            try {
                $rd = $this->db->exec('SELECT dibaca_at FROM pks_dibaca WHERE order_id = ?', [1 => (int) $id]);
                $aLacak = true;
                if (!empty($rd)) { $aBuka = $okWaktu($rd[0]['dibaca_at']); }
            } catch (\Throwable $e) {}
            if ($aBuka === '' && is_array($poKegiatan) && array_key_exists('kontrak_dibaca_at', $poKegiatan)) {
                $aBuka = $okWaktu($poKegiatan['kontrak_dibaca_at']);
                $aLacak = true;
            }
            $aDisp = $okWaktu($dealAt);
            if ($aDisp === '' && is_array($poKegiatan)) { $aDisp = $okWaktu(isset($poKegiatan['tervalidasi_mitra_at']) ? $poKegiatan['tervalidasi_mitra_at'] : ''); }
            if ($aBuka !== '' && $aDisp !== '' && strtotime($aBuka) < strtotime($aDisp)) { $aBuka = ''; }   // dibuka sebelum deal ulang: dihitung baru
            $aSelesai = '';
            if ($poKontrakAda) {
                $aSelesai = $pksSelesai ? $okWaktu($pksRow['selesai_at'] ?? '') : '';
                if ($aSelesai === '' && is_array($poKegiatan)) { $aSelesai = $okWaktu(isset($poKegiatan['kontrak_dibuat_at']) ? $poKegiatan['kontrak_dibuat_at'] : ''); }
            }
            if ($aDisp !== '') {
                $alurPks = json_encode(array(
                    'disp'    => $aDisp,
                    'buka'    => $aBuka,
                    'selesai' => $aSelesai,
                    'draft'   => $pksDraf || !empty($kontrakProg['draft']),
                    'lacak'   => $aLacak,
                ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        $kontrakDibuka = ($aBuka !== '');
        $pksAtRaw = $poKontrakAda ? ($pksSelesai ? $okWaktu($pksRow['selesai_at'] ?? '') : '') : '';
        if ($poKontrakAda && $pksAtRaw === '' && is_array($poKegiatan)) { $pksAtRaw = $okWaktu(isset($poKegiatan['kontrak_dibuat_at']) ? $poKegiatan['kontrak_dibuat_at'] : ''); }
        $pksNomorTampil = '';
        if ($poKontrakAda) {
            $pksNomorTampil = $pksSelesai ? (string) ($pksRow['nomor_pks'] ?? '') : '';
            if ($pksNomorTampil === '' && is_array($poKegiatan)) { $pksNomorTampil = (string) (isset($poKegiatan['kontrak_nomor']) ? $poKegiatan['kontrak_nomor'] : ''); }
        }
        $f3->set('kontrak_panel', array(
            'po_json'   => $poSlideJson,
            'alur_json' => $alurPks,
            'persen'    => (int) $kontrakProg['persen'],
            'terisi'    => (int) $kontrakProg['terisi'],
            'total'     => (int) $kontrakProg['total'],
            'dibuka'    => ($kontrakDibuka || $kontrakProg['draft']),
            'alur'      => $kontrakAlur,
            'akses'     => $pksTerbuka,   // kartu PKS terbuka sejak Tim Mitra ACC
            'po_aktif'  => (bool) $kontrakAkses,   // PO Aktif penuh (PPK BLU ACC + PO TTD di-upload)
            'menunggu'  => $kontrakMenunggu,
            'tampil'    => $kontrakAkses,
            'boleh'     => ($this->isSuperadmin() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true)),
            // Semua user boleh MELIHAT PKS yang sudah selesai; mengunduh / mencetak hanya Tim Mitra, Ketua Tim, Humas, Admin PKS, dan Superadmin.
            'lihat'     => true,
            // Upload PKS bertanda tangan dari kartu PKS: Humas / Admin PKS / Superadmin, setelah PKS selesai dan selama order belum dikunci selesai
            'boleh_upload' => ($pksSelesai && (!$isOrderSelesai || $canKoreksi) && ($this->isSuperadmin() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true))),
            // Boleh MELIHAT PKS bertanda tangan (sama dengan rute /pks-mitra/o/@id/ttd): Superadmin, Tim Mitra, Ketua Tim, Humas, Admin PKS
            'boleh_ttd_lihat' => ($this->isSuperadmin() || $this->isTimMitra() || $this->isKetuaTim() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak', 'ketua_tim'), true)),
            'ttd_nama'  => ($pksSelesai && !empty($pksRow['pks_ttd_file'])) ? (string) ($pksRow['pks_ttd_nama_file'] ?? '') : '',
            'ttd_at'    => ($pksSelesai && !empty($pksRow['pks_ttd_file']) && !empty($pksRow['pks_ttd_at'])) ? date('d M Y, H:i', strtotime((string) $pksRow['pks_ttd_at'])) : '',
            'ttd_oleh'  => ($pksSelesai && !empty($pksRow['pks_ttd_file'])) ? (string) ($pksRow['pks_ttd_oleh_nama'] ?? '') : '',
            'ttd_url'   => ($pksSelesai && !empty($pksRow['pks_ttd_file'])) ? ($f3->get('BASE') . '/pks-mitra/o/' . (int) $id . '/ttd') : '',
            'unduh'     => ($this->isSuperadmin() || $this->isTimMitra() || $this->isKetuaTim() || in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true)),
            'ada'       => $poKontrakAda,
            'sedang_disusun' => (bool) $pksDraf,   // PKS tersimpan tapi belum diselesaikan Humas
            'nomor'     => $pksNomorTampil,
            'oleh'      => $poKontrakAda ? ((is_array($poKegiatan) && !empty($poKegiatan['kontrak_dibuat_oleh_nama'])) ? (string) $poKegiatan['kontrak_dibuat_oleh_nama'] : 'Humas') : '',
            'at'        => ($pksAtRaw !== '') ? date('d M Y, H:i', strtotime($pksAtRaw)) : '',
            'po_id'     => $kontrakPoId,
            'order_id'  => (int) $id,
            'embed_url' => $f3->get('BASE') . '/pks/o/' . (int) $id . '/form?embed=1',
            'thumb_url' => $f3->get('BASE') . '/pks/o/' . (int) $id . '/form?embed=1&lihat=1',
        ));

        // Slide "Lihat BAST" (Detail Order, Tahap 11): isi tab BAST dimuat dari form BAST, tab Berkas memakai kartu yang sama dengan tab Berkas di slide PO
        $f3->set('bast_slide_json', json_encode($this->bastSlideData($order, $poKegiatan, $bast, $kontrakPoId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP));

        // Step 9: BAST
        $isBastDone = $isPoDone && !empty($bast) && (
            in_array($bast['status_bast'] ?? '', ['disetujui', 'selesai', 'terbit']) ||
            ($order['status'] ?? '') === 'selesai' ||
            ($order['status_pelaksanaan'] ?? '') === 'laporan_selesai'
        );

        // Tentukan tahap aktif saat ini (Sequential Step Position)
        if (!$isFormPelayananDone) {
            $currentStep = 2;
        } elseif (!$isTinjauanDone) {
            $currentStep = 3;
        } elseif (!$isStep4Done) {
            $currentStep = 4;
        } elseif (!$isStep5Done) {
            $currentStep = 5;
        } elseif (!$isPembayaranMulai) {
            $currentStep = 6;
        } elseif (!$isSpmDone) {
            $currentStep = 7;
        } elseif (!$isPoDone) {
            $currentStep = 8;
        } elseif (!$isBastDone) {
            $currentStep = 9;
        } else {
            $currentStep = 9;
        }

        $isTinjauanDitolak = (($order['status'] ?? '') === 'ditolak' || ($order['status_tinjauan'] ?? '') === 'tidak_layak' || (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'tidak_dapat_dilaksanakan'));

        // Bangun state stepper: Hanya tahap SEBELUM currentStep yang berstatus done!
        $stepper = [];
        for ($s = 1; $s <= 9; $s++) {
            if ($s < $currentStep) {
                $stepper[$s] = ['state' => 'done'];
            } elseif ($s === $currentStep) {
                $stepper[$s] = ['state' => ($s === 9 && $isBastDone) ? 'done' : (($s === 3 && $isTinjauanDitolak) ? 'rejected' : 'current')];
            } else {
                $stepper[$s] = ['state' => 'waiting'];
            }
        }
        // Langkah Kontrak (nomor internal 10, tampil sebagai Tahap 6 paralel bersama Pembayaran & Data Sampel/SPM).
        $stepper[10] = array('state' => $poKontrakAda ? 'done' : ($pksTerbuka ? 'current' : 'waiting'));
        if ($isStep5Done && !$isSpmDone && ($stepper[7]['state'] ?? '') === 'waiting') {
            $stepper[7] = ['state' => 'current'];
        }
        if ($kontrakMenunggu) { $stepper[9] = array('state' => 'waiting'); }
        // Laporan Akhir (nomor internal 11, tampil sebagai Tahap 10 di antara PKS dan BAST). BAST baru jalan kalau PKS dibuat DAN Laporan Akhir selesai.
        $stepper[11] = array('state' => $laSelesai ? 'done' : ($laAkses ? 'current' : 'waiting'));
        if ($poTtdWajib && $poKontrakAda && !$laSelesai) { $stepper[9] = array('state' => 'waiting'); }
        $f3->set('stepper', $stepper);
        $f3->set('current_step', $currentStep);

        // Hitung tahap maksimum yang sudah boleh diakses (diklik) oleh pengguna:
        // Setiap tahap yang sudah tercapai atau selesai wajib bisa dibuka!
        $maxAccessibleStep = 2;
        if ($isFormPelayananDone) {
            $maxAccessibleStep = max($maxAccessibleStep, 3);
        }
        if ($isTinjauanDone) {
            $maxAccessibleStep = max($maxAccessibleStep, 4);
        }
        if ($isStep4Done) {
            $maxAccessibleStep = max($maxAccessibleStep, 5);
        }
        if ($isStep5Done) {
            // Setelah Penawaran DEAL: Tahap 6 (Kontrak PKS), Tahap 7 (Pembayaran), dan Tahap 8 (Data Sampel / Aktivasi SPM) langsung terbuka paralel
            $maxAccessibleStep = max($maxAccessibleStep, 7);
        }
        // Tahap 7 (SPM) juga dapat diakses jika pembayaran sudah mulai atau SPM sudah aktif
        if ($isPembayaranMulai || $isSpmDone) {
            $maxAccessibleStep = max($maxAccessibleStep, 7);
        }
        // Tahap 8 (PO) dapat diakses jika PO sudah terbuka atau PO sudah selesai
        if ($poTerbuka || $isPoDone) {
            $maxAccessibleStep = max($maxAccessibleStep, 8);
        }
        // Tahap 9 (BAST) dapat diakses jika BAST terbuka atau sudah selesai
        if ($bastTerbuka || $isBastDone) {
            $maxAccessibleStep = max($maxAccessibleStep, 9);
        }
        $maxAccessibleStep = max($maxAccessibleStep, $currentStep);
        $f3->set('max_accessible_step', $maxAccessibleStep);

        // Ambil tahap aktif yang diminta via URL query (tahap / tab / stage), jika valid
        $requestedStep = (int)($f3->get('GET.tahap') ?: ($f3->get('GET.tab') ?: ($f3->get('GET.stage') ?: 0)));
        if ($requestedStep === 10 && $pksTerbuka) {
            $activeStep = 10;
        } elseif ($requestedStep === 11 && $laAkses) {
            $activeStep = 11;
        } elseif ($requestedStep >= 1 && $requestedStep <= $maxAccessibleStep) {
            $activeStep = $requestedStep;
        } else {
            $isRoleHumasPks = in_array((string) $this->getUserRole(), array('humas', 'admin_kontrak'), true);
            if ($isRoleHumasPks && $pksMenunggu) {
                $activeStep = 10;
            } elseif ($laMenunggu) {
                $activeStep = 11;
            } elseif ($kontrakMenunggu) {
                $activeStep = 10;
            } elseif ($currentStep === 7 && !$isSpmDone && $pksMenunggu && $isPksWajibSpm && $isSampelTercatat) {
                $activeStep = 10;
            } else {
                $activeStep = $currentStep;
            }
        }
        $f3->set('active_step', $activeStep);
        $f3->set('is_form_pelayanan_done', $isFormPelayananDone);
        $f3->set('is_tinjauan_done', $isTinjauanDone);

        $f3->set('is_tinjauan_ditolak', $isTinjauanDitolak);
        $canKoreksiPelayanan = ($this->isTimMitra() || $isSuperadmin) && ($canKoreksi || (!$isFormPelayananDone && !$isTinjauanDone && !$isOrderDealOrSelesai && !$isOrderSelesai));
        $canEditPelayanan = ($this->isTimMitra() || $isSuperadmin) && ($canKoreksi || (!$isFormPelayananDone && !$isTinjauanDone && !$isOrderDealOrSelesai && !$isOrderSelesai));
        $canEditTinjauan = ($isKetuaTimDivisi || $isSuperadmin) && ($canKoreksi || (!$isTinjauanDone && !$isOrderDealOrSelesai && !$isOrderSelesai));
        $f3->set('can_edit_pelayanan', $canEditPelayanan);
        $f3->set('can_edit_tinjauan', $canEditTinjauan);
        $f3->set('can_koreksi_pelayanan', $canKoreksiPelayanan);
        $f3->set('is_step4_done', $isStep4Done);
        $f3->set('proposal_has_file_cost', $proposalHasFileAndCost);
        $f3->set('is_proposal_approved', $isProposalApproved);

        $isOrderStage5Blocked = in_array(strtolower((string)($order['status'] ?? '')), ['permintaan_masuk', 'draft', 'draft_disimpan', 'ditolak', 'batal', ''], true);
        $isTahap4ApprovedStage5 = $hasLayanan && $isProposalApproved;
        $canOpenStage5 = (!$isOrderStage5Blocked && $isTinjauanDone && $isTahap4ApprovedStage5) || !empty($penawaran);
        $f3->set('can_open_stage5', $canOpenStage5);

        $perluPenunjukanPicSelulosa = ($hasLayanan && $isTinjauanDone && empty($order['pic_proposal_id']) && !$isStep4Done);
        $perluPenunjukanPicLingkungan = false;
        $f3->set('perlu_penunjukan_pic_selulosa', $perluPenunjukanPicSelulosa);
        $f3->set('perlu_penunjukan_pic_lingkungan', $perluPenunjukanPicLingkungan);

        // Panduan Langkah Selanjutnya yang Jelas & Ramah Awam (Non-IT)
        $isFinished = ($isBastDone || ($order['status'] ?? '') === 'selesai' || ($order['status_pelaksanaan'] ?? '') === 'laporan_selesai');

        $langkahBerikutnya = [
            'step' => $currentStep,
            'is_finished' => $isFinished,
            'judul' => '',
            'deskripsi' => '',
            'penanggung_jawab' => '',
            'role_icon' => 'bi-person-gear',
            'tipe_badge' => 'primary',
            'tombol_teks' => '',
            'tombol_url' => '',
            'tombol_modal' => '',
            'tombol_icon' => 'bi-arrow-right-circle-fill',
            'tombol_class' => 'btn-primary',
            'target_card' => '#cardPelayanan',
        ];

        if ($isTinjauanDitolak) {
            $langkahBerikutnya['judul'] = 'Permohonan Ditolak (Tidak Dapat Dilaksanakan)';
            $langkahBerikutnya['deskripsi'] = 'Kaji kelayakan teknis menyatakan permohonan ini TIDAK DAPAT DILAKSANAKAN' . (!empty($tinjauan['alasan_penolakan']) ? ': "' . $tinjauan['alasan_penolakan'] . '".' : '.');
            $langkahBerikutnya['penanggung_jawab'] = 'Ketua Tim OPTI ' . ($isSelulosa ? 'Selulosa' : ($isLingkungan ? 'Lingkungan' : ''));
            $langkahBerikutnya['role_icon'] = 'bi-x-circle-fill';
            $langkahBerikutnya['tipe_badge'] = 'danger';
            $langkahBerikutnya['tombol_teks'] = 'Lihat Evaluasi Teknis';
            $langkahBerikutnya['tombol_url'] = '#cardKajiKelayakan';
            $langkahBerikutnya['tombol_icon'] = 'bi-clipboard-x-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-danger';
            $langkahBerikutnya['target_card'] = '#cardKajiKelayakan';
        } elseif ($isFinished) {
            $langkahBerikutnya['judul'] = 'Layanan Selesai & Berita Acara (BAST) Telah Diterbitkan';
            $langkahBerikutnya['deskripsi'] = 'Seluruh siklus pengujian dari pendaftaran surat, kaji kelayakan, penawaran harga, pembayaran, pengujian laboratorium, hingga penyerahan dokumen BAST dan Laporan Hasil Uji (LHU) telah tuntas diselesaikan.';
            $langkahBerikutnya['penanggung_jawab'] = 'Layanan Selesai (Tuntas)';
            $langkahBerikutnya['role_icon'] = 'bi-check-circle-fill';
            $langkahBerikutnya['tipe_badge'] = 'success';
            $langkahBerikutnya['tombol_teks'] = 'Lihat Berkas BAST & Hasil';
            $langkahBerikutnya['tombol_url'] = '#cardPoBast';
            $langkahBerikutnya['tombol_icon'] = 'bi-patch-check-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-success';
            $langkahBerikutnya['target_card'] = '#cardPoBast';
        } elseif ($currentStep === 2) {
            $langkahBerikutnya['judul'] = 'Lengkapi Formulir Permintaan Pelayanan Jasa';
            $langkahBerikutnya['deskripsi'] = 'Surat permohonan telah diterima. Tim Kemitraan perlu menentukan laboratorium pelaksana (Lingkungan atau Selulosa) dan mengisi spesifikasi awal sebelum diajukan ke Ketua Tim.';
            $langkahBerikutnya['penanggung_jawab'] = 'Tim Kemitraan / Pelayanan';
            $langkahBerikutnya['role_icon'] = 'bi-person-lines-fill';
            $langkahBerikutnya['tipe_badge'] = 'warning';
            $langkahBerikutnya['tombol_teks'] = 'Buka Formulir Pelayanan';
            $langkahBerikutnya['tombol_url'] = '#cardPelayanan';
            $langkahBerikutnya['tombol_icon'] = 'bi-file-earmark-medical-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-warning text-dark';
            $langkahBerikutnya['target_card'] = '#cardPelayanan';
        } elseif ($currentStep === 3) {
            $langkahBerikutnya['judul'] = 'Lakukan Kaji Ulang Kelayakan Teknis';
            $langkahBerikutnya['deskripsi'] = 'Formulir pelayanan telah dikirimkan. Ketua Tim OPTI perlu memeriksa ketersediaan personil, peralatan uji, bahan kimia/reagen, serta metode standar sebelum menyetujui pelaksanaan layanan.';
            $langkahBerikutnya['penanggung_jawab'] = 'Ketua Tim OPTI ' . ($isSelulosa ? 'Selulosa' : ($isLingkungan ? 'Lingkungan' : ''));
            $langkahBerikutnya['role_icon'] = 'bi-clipboard-check-fill';
            $langkahBerikutnya['tipe_badge'] = 'primary';
            $langkahBerikutnya['tombol_teks'] = 'Lakukan Kaji Kelayakan';
            $langkahBerikutnya['tombol_url'] = '#cardKajiKelayakan';
            $langkahBerikutnya['tombol_icon'] = 'bi-clipboard-check-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-primary';
            $langkahBerikutnya['target_card'] = '#cardKajiKelayakan';
        } elseif ($currentStep === 4) {
            $divisiOptiLbl = $isLingkungan ? 'OPTI Lingkungan' : 'OPTI Selulosa';
            if (empty($order['pic_proposal_id'])) {
                $langkahBerikutnya['judul'] = "Penetapan PIC Proposal Teknis ({$divisiOptiLbl})";
                $langkahBerikutnya['deskripsi'] = "Kaji kelayakan permohonan telah disetujui, namun personil PIC Proposal belum ditetapkan. Ketua Tim {$divisiOptiLbl} perlu menunjuk PIC Proposal agar dokumen proposal teknis dapat mulai disusun.";
                $langkahBerikutnya['penanggung_jawab'] = "Ketua Tim {$divisiOptiLbl}";
                $langkahBerikutnya['role_icon'] = 'bi-person-exclamation';
                $langkahBerikutnya['tipe_badge'] = 'warning';
                $langkahBerikutnya['tombol_teks'] = 'Tunjuk PIC Proposal';
                $langkahBerikutnya['tombol_url'] = '#modalTunjukPic';
                $langkahBerikutnya['tombol_modal'] = '#modalTunjukPic';
                $langkahBerikutnya['tombol_icon'] = 'bi-person-check-fill';
                $langkahBerikutnya['tombol_class'] = 'btn-warning text-dark';
                $langkahBerikutnya['target_card'] = '#pane-stage-4';
            } elseif ($isRevisi) {
                $langkahBerikutnya['judul'] = 'Revisi Dokumen Proposal Teknis';
                $langkahBerikutnya['deskripsi'] = "Ketua Tim {$divisiOptiLbl} meminta revisi pada dokumen proposal teknis" . (!empty($proposal['catatan_revisi']) ? (': "' . $proposal['catatan_revisi'] . '"') : '.') . ' PIC Proposal perlu memperbarui berkas dan mengajukan kembali.';
                $langkahBerikutnya['penanggung_jawab'] = 'PIC Proposal (' . ($order['pic_proposal_nama'] ?? 'PIC') . ')';
                $langkahBerikutnya['role_icon'] = 'bi-arrow-repeat';
                $langkahBerikutnya['tipe_badge'] = 'danger';
                $langkahBerikutnya['tombol_teks'] = 'Perbaiki Proposal';
                $langkahBerikutnya['tombol_url'] = '#cardParameterBiaya';
                $langkahBerikutnya['tombol_icon'] = 'bi-pencil-square';
                $langkahBerikutnya['tombol_class'] = 'btn-danger';
                $langkahBerikutnya['target_card'] = '#cardParameterBiaya';
            } elseif (!$proposalHasFileAndCost) {
                $langkahBerikutnya['judul'] = 'Unggah Dokumen Proposal Teknis & Estimasi Biaya';
                $langkahBerikutnya['deskripsi'] = 'Kaji kelayakan disetujui. PIC Proposal (' . ($order['pic_proposal_nama'] ?? 'PIC') . ') perlu mengunggah berkas proposal teknis dan mengisi data estimasi biaya kegiatan.';
                $langkahBerikutnya['penanggung_jawab'] = 'PIC Proposal (' . ($order['pic_proposal_nama'] ?? 'PIC') . ')';
                $langkahBerikutnya['role_icon'] = 'bi-file-earmark-arrow-up-fill';
                $langkahBerikutnya['tipe_badge'] = 'primary';
                $langkahBerikutnya['tombol_teks'] = $isTimKerjaNonPic ? 'Lihat Ruang Proposal' : 'Buka Ruang Proposal';
                $langkahBerikutnya['tombol_url'] = '#cardParameterBiaya';
                $langkahBerikutnya['tombol_icon'] = 'bi-file-earmark-text-fill';
                $langkahBerikutnya['tombol_class'] = $isTimKerjaNonPic ? 'btn-outline-primary' : 'btn-primary';
                $langkahBerikutnya['target_card'] = '#cardParameterBiaya';
            } elseif (!$isSubmitted) {
                $langkahBerikutnya['judul'] = "Kirim Proposal Teknis ke Ka. Tim {$divisiOptiLbl}";
                $langkahBerikutnya['deskripsi'] = "Draf dokumen proposal teknis dan estimasi biaya telah disimpan. PIC proposal perlu meninjau dan mengirimkan proposal ke Ketua Tim {$divisiOptiLbl}.";
                $langkahBerikutnya['penanggung_jawab'] = 'PIC Proposal';
                $langkahBerikutnya['role_icon'] = 'bi-send-fill';
                $langkahBerikutnya['tipe_badge'] = 'primary';
                $langkahBerikutnya['target_card'] = '#cardParameterBiaya';
            } else {
                $langkahBerikutnya['judul'] = "Menunggu Persetujuan Proposal dari Ka. Tim {$divisiOptiLbl}";
                $langkahBerikutnya['deskripsi'] = "Proposal teknis telah diajukan. Menunggu persetujuan final (ACC) dari Ketua Tim {$divisiOptiLbl} sebelum penawaran resmi dapat diterbitkan.";
                $langkahBerikutnya['penanggung_jawab'] = "Ketua Tim {$divisiOptiLbl}";
                $langkahBerikutnya['role_icon'] = 'bi-shield-check';
                $langkahBerikutnya['tipe_badge'] = 'warning';
                $langkahBerikutnya['tombol_teks'] = 'Periksa Lembar Proposal';
                $langkahBerikutnya['tombol_url'] = '#cardParameterBiaya';
                $langkahBerikutnya['tombol_icon'] = 'bi-file-earmark-text-fill';
                $langkahBerikutnya['tombol_class'] = 'btn-outline-primary';
                $langkahBerikutnya['target_card'] = '#cardParameterBiaya';
            }
        } elseif ($currentStep === 5) {
            if (empty($penawaran)) {
                $langkahBerikutnya['judul'] = 'Terbitkan Surat Penawaran Harga Resmi';
                $langkahBerikutnya['deskripsi'] = 'Parameter pengujian dan rincian biaya telah disetujui. Terbitkan surat penawaran harga resmi untuk disampaikan kepada pihak pelanggan.';
                $langkahBerikutnya['penanggung_jawab'] = 'Tim Mitra Industri';
                $langkahBerikutnya['role_icon'] = 'bi-file-earmark-plus-fill';
                $langkahBerikutnya['tipe_badge'] = 'primary';
                $langkahBerikutnya['tombol_teks'] = 'Buat Surat Penawaran';
                $langkahBerikutnya['tombol_url'] = '#cardPenawaran';
                $langkahBerikutnya['tombol_icon'] = 'bi-file-earmark-plus-fill';
                $langkahBerikutnya['tombol_class'] = 'btn-primary';
                $langkahBerikutnya['target_card'] = '#cardPenawaran';
            } elseif (($penawaran['status_respon_klien'] ?? '') !== 'deal') {
                $langkahBerikutnya['judul'] = 'Menunggu Konfirmasi Persetujuan Pelanggan (DEAL)';
                $langkahBerikutnya['deskripsi'] = 'Surat Penawaran resmi (' . ($penawaran['nomor_surat'] ?? 'Draft') . ') telah diterbitkan. Lakukan komunikasi dengan pelanggan dan catat respon persetujuan (DEAL).';
                $langkahBerikutnya['penanggung_jawab'] = 'Pelanggan & Tim Mitra Industri';
                $langkahBerikutnya['role_icon'] = 'bi-telephone-forward-fill';
                $langkahBerikutnya['tipe_badge'] = 'warning';
                $langkahBerikutnya['tombol_teks'] = 'Catat Respon Pelanggan';
                $langkahBerikutnya['tombol_url'] = '#cardPenawaran';
                $langkahBerikutnya['tombol_icon'] = 'bi-check2-circle';
                $langkahBerikutnya['tombol_class'] = 'btn-primary';
                $langkahBerikutnya['target_card'] = '#cardPenawaran';
            } elseif (empty($penawaran['file_penawaran_ttd']) || empty($penawaran['file_bukti_persetujuan'])) {
                $langkahBerikutnya['judul'] = 'Unggah Dokumen Penawaran DEAL';
                $langkahBerikutnya['deskripsi'] = 'Penawaran telah disepakati (DEAL). Lengkapi Surat Penawaran bertandatangan dan Bukti Persetujuan terlebih dahulu sebelum order dapat didisposisikan ke Tim Keuangan.';
                $langkahBerikutnya['penanggung_jawab'] = 'Tim Mitra Industri';
                $langkahBerikutnya['role_icon'] = 'bi-file-earmark-arrow-up-fill';
                $langkahBerikutnya['tipe_badge'] = 'warning';
                $langkahBerikutnya['tombol_teks'] = 'Upload Dokumen Penawaran';
                $langkahBerikutnya['tombol_url'] = '#cardDokumenDeal1';
                $langkahBerikutnya['tombol_icon'] = 'bi-cloud-arrow-up-fill';
                $langkahBerikutnya['tombol_class'] = 'btn-warning text-dark fw-bold';
                $langkahBerikutnya['target_card'] = '#cardDokumenDeal1';
            } else {
                $langkahBerikutnya['judul'] = 'Disposisikan Order ke Tim Keuangan';
                $langkahBerikutnya['deskripsi'] = 'Surat Penawaran bertandatangan dan Bukti Persetujuan telah lengkap. Teruskan order ke Tim Keuangan untuk membuka tahap pembayaran dan penerbitan kuitansi/invoice.';
                $langkahBerikutnya['penanggung_jawab'] = 'Tim Mitra Industri';
                $langkahBerikutnya['role_icon'] = 'bi-send-check-fill';
                $langkahBerikutnya['tipe_badge'] = 'primary';
                $langkahBerikutnya['tombol_teks'] = 'Disposisi ke Keuangan';
                $langkahBerikutnya['tombol_url'] = '#cardDisposisiKeuangan';
                $langkahBerikutnya['tombol_icon'] = 'bi-send-check-fill';
                $langkahBerikutnya['tombol_class'] = 'btn-dark fw-bold';
                $langkahBerikutnya['target_card'] = '#cardDisposisiKeuangan';
            }
        } elseif ($currentStep === 6 && $isSpmDone && !$bayarTuntas) {
            $langkahBerikutnya['judul'] = 'Menunggu Pelunasan Pembayaran';
            $langkahBerikutnya['deskripsi'] = 'SPM sudah aktif dan pengerjaan dapat berjalan, tetapi Petunjuk Operasional (PO) baru bisa diterbitkan setelah pembayaran lunas. Sisa tagihan: Rp ' . number_format(max(0, $bayarAcuan - $bayarTotal), 0, ',', '.') . '. Tim Keuangan mencatat termin berikutnya.';
            $langkahBerikutnya['penanggung_jawab'] = 'Pelanggan & Tim Keuangan';
            $langkahBerikutnya['role_icon'] = 'bi-credit-card-2-front-fill';
            $langkahBerikutnya['tipe_badge'] = 'warning';
            $langkahBerikutnya['tombol_teks'] = 'Lihat Pembayaran';
            $langkahBerikutnya['tombol_url'] = '#cardPembayaran';
            $langkahBerikutnya['tombol_icon'] = 'bi-credit-card-2-front-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-success';
            $langkahBerikutnya['target_card'] = '#cardPembayaran';
            $langkahBerikutnya['tombol_sekunder_teks'] = 'Buka Aktivasi SPM';
            $langkahBerikutnya['tombol_sekunder_url'] = '#cardSampelSpm';
            $langkahBerikutnya['tombol_sekunder_icon'] = 'bi-stopwatch';
            $langkahBerikutnya['tombol_sekunder_class'] = 'btn-outline-primary';
        } elseif ($currentStep === 6) {
            $langkahBerikutnya['judul'] = 'Konfirmasi Penerimaan Pembayaran';
            $langkahBerikutnya['deskripsi'] = 'Penawaran harga telah disetujui (DEAL) oleh pelanggan. Tim Keuangan perlu mencatat bukti transfer pembayaran agar pengujian laboratorium dapat dijadwalkan.';
            $langkahBerikutnya['penanggung_jawab'] = 'Pelanggan & Tim Keuangan';
            $langkahBerikutnya['role_icon'] = 'bi-credit-card-2-front-fill';
            $langkahBerikutnya['tipe_badge'] = 'warning';
            $langkahBerikutnya['tombol_teks'] = 'Catat & Konfirmasi Pembayaran';
            $langkahBerikutnya['tombol_url'] = '#cardPembayaran';
            $langkahBerikutnya['tombol_icon'] = 'bi-credit-card-2-front-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-success';
            $langkahBerikutnya['target_card'] = '#cardPembayaran';
        } elseif ($currentStep === 7) {
            $triggerTipe = $order['spm_trigger_tipe'] ?? 'sampel_diterima';

            if ($triggerTipe === 'kick_off') {
                $langkahBerikutnya['judul'] = 'Aktifkan Jadwal SPM (Rapat Kick-Off)';
                $langkahBerikutnya['deskripsi'] = 'Pembayaran pelanggan telah dikonfirmasi. Catat tanggal pelaksanaan rapat kick-off untuk mengaktifkan perhitungan jadwal SPM pengerjaan.';
                $langkahBerikutnya['penanggung_jawab'] = 'Ketua Tim / PIC Pelaksana';
                $langkahBerikutnya['role_icon'] = 'bi-people-fill';
                $langkahBerikutnya['tombol_teks'] = 'Aktifkan Titik Awal SPM';
            } else {
                $langkahBerikutnya['judul'] = 'Aktifkan Titik Awal Pengerjaan & Jadwal SPM';
                $langkahBerikutnya['deskripsi'] = 'Pembayaran pelanggan telah dikonfirmasi. Catat penerimaan sampel / titik awal pengerjaan untuk mengaktifkan perhitungan batas waktu resmi (SPM).';
                $langkahBerikutnya['penanggung_jawab'] = 'Ketua Tim OPTI & PIC Pelaksana';
                $langkahBerikutnya['role_icon'] = 'bi-box-seam-fill';
                $langkahBerikutnya['tombol_teks'] = 'Aktifkan Titik Awal SPM';
            }
            $langkahBerikutnya['tipe_badge'] = 'warning';
            $langkahBerikutnya['tombol_url'] = '#cardSampelSpm';
            $langkahBerikutnya['tombol_icon'] = 'bi-calendar-check-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-warning text-dark';
            $langkahBerikutnya['target_card'] = '#cardSampelSpm';
        } elseif ($currentStep === 8) {
            if (empty($order['po_id']) && !$poKegiatanAktif) {
                $alur = $f3->get('po_alur');
                $deadlineStr = !empty($order['tanggal_deadline_spm']) ? date('d M Y', strtotime($order['tanggal_deadline_spm'])) : '-';
                $durasiStr = !empty($order['spm_durasi_nilai']) ? ($order['spm_durasi_nilai'] . ' ' . ($order['spm_durasi_satuan'] ?: 'Hari Kerja')) : ($order['spm_layanan'] ?: '-');
                $langkahBerikutnya['judul'] = $alur['judul'];
                $langkahBerikutnya['deskripsi'] = ($alur['state'] === 'belum_pic')
                    ? "Titik awal pengerjaan telah aktif (SPM: {$durasiStr}, Target Selesai: {$deadlineStr}). " . $alur['deskripsi']
                    : $alur['deskripsi'];
                $langkahBerikutnya['penanggung_jawab'] = $alur['pj'];
                $langkahBerikutnya['role_icon'] = 'bi-patch-check-fill';
                $langkahBerikutnya['tipe_badge'] = 'primary';
                $langkahBerikutnya['tombol_teks'] = $alur['aksi']['label'];
                $langkahBerikutnya['tombol_url'] = $alur['aksi']['url'];
                $langkahBerikutnya['tombol_modal'] = $alur['aksi']['modal'];
                $langkahBerikutnya['tombol_panel'] = !empty($alur['aksi']['panel']) ? (int) $alur['aksi']['panel'] : 0;
                $langkahBerikutnya['tombol_panel_jenis'] = !empty($alur['aksi']['panel_jenis']) ? (string) $alur['aksi']['panel_jenis'] : '';
                if ($alur['tampil_form']) {
                    // form PO sudah tampil langsung di bawah: tombol gulir tidak perlu, dan deskripsi digantikan info "Dibaca"
                    $langkahBerikutnya['tombol_teks'] = '';
                    $langkahBerikutnya['tombol_url'] = '';
                    $langkahBerikutnya['tombol_modal'] = '';
                    $langkahBerikutnya['tombol_panel'] = 0;
                    $langkahBerikutnya['deskripsi'] = '';
                }
                // kartu atas memegang info dibaca + badge status; kepala kartu Tahap 8 tidak ditampilkan lagi
                $f3->set('po_kartu_atas', true);
                // PO sudah dikirim: nomor PO dan pesan giliran sudah tampil di panel Tahap 8, jadi deskripsi di kartu atas tidak diulang
                if (!empty($alur['terkirim'])) { $langkahBerikutnya['deskripsi'] = ''; }
                // tombol aksi sudah ada di dalam panel Tahap 8 (baris Nomor PO / tombol Tunjuk), jadi tidak diulang di kartu atas
                $langkahBerikutnya['tombol_teks'] = '';
                $langkahBerikutnya['tombol_url'] = '';
                $langkahBerikutnya['tombol_modal'] = '';
                $langkahBerikutnya['tombol_panel'] = 0;
                $langkahBerikutnya['tombol_icon'] = 'bi-patch-check-fill';
                $langkahBerikutnya['tombol_class'] = 'btn-primary';
                $langkahBerikutnya['target_card'] = '#cardPo';
            } else {
                $langkahBerikutnya['judul'] = 'Pekerjaan Sedang Berjalan Sesuai Jadwal SPM';
                $langkahBerikutnya['deskripsi'] = 'Petunjuk Operasional (' . (!empty($order['nomor_po']) ? $order['nomor_po'] : (isset($poKegiatan['nomor_po']) ? $poKegiatan['nomor_po'] : '-')) . ') aktif. Tim pelaksana sedang menjalankan kegiatan teknis sesuai standar mutu dan target waktu SPM.';
                $langkahBerikutnya['penanggung_jawab'] = 'Tim Pelaksana Teknis';
                if ($poTtdWajib && empty($poKegiatan['kontrak_dibuat_at'])) {
                    $langkahBerikutnya['judul'] = 'PO Aktif, Menunggu PKS';
                    $langkahBerikutnya['deskripsi'] = 'PO sudah aktif. Laporan Akhir (Tahap 10) sudah terbuka. BAST (Tahap 11) terbuka setelah PKS dibuat dan Laporan Akhir selesai.';
                    $langkahBerikutnya['penanggung_jawab'] = 'Humas';
                }
                $langkahBerikutnya['role_icon'] = 'bi-gear-wide-connected';
                $langkahBerikutnya['tipe_badge'] = 'primary';
                $langkahBerikutnya['tombol_teks'] = !empty($order['po_id']) ? 'Buka Monitoring PO' : 'Lihat PO Aktif';
                $langkahBerikutnya['tombol_url'] = !empty($order['po_id']) ? ($f3->get('BASE') . "/po/" . $order['po_id']) : '#cardPo';
                $langkahBerikutnya['tombol_icon'] = 'bi-speedometer2';
                $langkahBerikutnya['tombol_class'] = 'btn-dark';
                $langkahBerikutnya['target_card'] = '#cardPo';
            }
        } elseif ($currentStep === 9) {
            $langkahBerikutnya['judul'] = 'Terbitkan Dokumen BAST & Serahkan Laporan Hasil Uji (LHU)';
            $langkahBerikutnya['deskripsi'] = 'Pekerjaan pengujian laboratorium telah selesai. Terbitkan Berita Acara Serah Terima (BAST) untuk menyerahkan hasil pengujian resmi kepada pihak pelanggan.';
            $langkahBerikutnya['penanggung_jawab'] = 'Tim Kemitraan & Laboratorium';
            $langkahBerikutnya['role_icon'] = 'bi-file-earmark-check-fill';
            $langkahBerikutnya['tipe_badge'] = 'primary';
            $langkahBerikutnya['tombol_teks'] = 'Terbitkan Dokumen BAST';
            $langkahBerikutnya['tombol_url'] = $f3->get('BASE') . "/order/{$id}/bast/buat";
            $langkahBerikutnya['tombol_icon'] = 'bi-file-earmark-plus-fill';
            $langkahBerikutnya['tombol_class'] = 'btn-primary';
            $langkahBerikutnya['target_card'] = '#cardBast';
            if ($kontrakMenunggu) {
                $langkahBerikutnya['judul'] = 'Menunggu PKS dari Humas';
                $langkahBerikutnya['deskripsi'] = 'PO bertanda tangan sudah diunggah. BAST (Tahap 11) terbuka setelah PKS dibuat dan Laporan Akhir (Tahap 10) selesai.';
                $langkahBerikutnya['penanggung_jawab'] = 'Humas';
                $langkahBerikutnya['role_icon'] = 'bi-file-earmark-text-fill';
                $langkahBerikutnya['tombol_teks'] = 'Buka PKS';
                $langkahBerikutnya['tombol_url'] = '#cardKontrak';
                $langkahBerikutnya['tombol_icon'] = 'bi-file-earmark-text';
                $langkahBerikutnya['tombol_class'] = 'btn-dark';
                $langkahBerikutnya['target_card'] = '#cardKontrak';
                // Jejak terbit + dibaca Humas untuk kartu atas, sama dengan kartu atas Tahap 8. Dibuka sebelum PO bertanda tangan di-upload tidak dihitung.
                $kaTerbit = trim((string) (!empty($poKegiatan['validasi_keuangan_at']) ? $poKegiatan['validasi_keuangan_at'] : (isset($poKegiatan['po_ttd_at']) ? $poKegiatan['po_ttd_at'] : '')));   // PO aktif = disetujui PPK BLU (PO bertanda tangan opsional)
                $kaBaca = trim((string) (isset($poKegiatan['kontrak_dibaca_at']) ? $poKegiatan['kontrak_dibaca_at'] : ''));
                if ($kaBaca !== '' && ($kaBaca === '0000-00-00 00:00:00' || !strtotime($kaBaca))) { $kaBaca = ''; }
                if ($kaBaca !== '' && $kaTerbit !== '' && strtotime($kaTerbit) && strtotime($kaBaca) < strtotime($kaTerbit)) { $kaBaca = ''; }
                $f3->set('kontrak_audit', array(
                    'terbit'      => ($kaTerbit !== '' && strtotime($kaTerbit)) ? date('d M Y, H:i', strtotime($kaTerbit)) : '',
                    'terbit_oleh' => (string) (isset($poKegiatan['po_ttd_oleh_nama']) ? $poKegiatan['po_ttd_oleh_nama'] : ''),
                    'dibaca'      => $kaBaca !== '' ? date('d M Y, H:i', strtotime($kaBaca)) : '',
                    'dibaca_oleh' => (string) (!empty($poKegiatan['kontrak_dibaca_oleh_nama']) ? $poKegiatan['kontrak_dibaca_oleh_nama'] : 'Humas'),
                ));
            } elseif (!empty($bast) && ($bast['status_bast'] ?? '') !== 'selesai') {
                // BAST otomatis dari PKS: Ketua Tim melengkapi lalu kirim ke Humas; Humas memilih pejabat yang mengetahui lalu menyelesaikan (nomor BAST diisi Humas)
                $bMode = (string) $f3->get('bast_mode');
                $langkahBerikutnya['role_icon'] = 'bi-file-earmark-text-fill';
                $langkahBerikutnya['tombol_url'] = '#cardBast';
                $langkahBerikutnya['tombol_class'] = 'btn-dark';
                if (($bast['status_bast'] ?? '') === 'proses_ttd') {
                    $langkahBerikutnya['judul'] = 'Menunggu Humas Menyelesaikan BAST';
                    $langkahBerikutnya['deskripsi'] = 'Ketua Tim sudah mengirim BAST. Humas mengisi nomor BAST dan memilih pejabat yang mengetahui; tanggal BAST otomatis hari BAST diselesaikan.';
                    $langkahBerikutnya['penanggung_jawab'] = 'Humas';
                    $langkahBerikutnya['tombol_teks'] = ($bMode === 'humas' || $bMode === 'penuh') ? 'Selesaikan BAST' : 'Lihat BAST';
                    $langkahBerikutnya['tombol_icon'] = ($bMode === 'humas' || $bMode === 'penuh') ? 'bi-pencil-square' : 'bi-eye';
                } else {
                    $langkahBerikutnya['judul'] = 'Lengkapi BAST dan Kirim ke Humas';
                    $langkahBerikutnya['deskripsi'] = 'BAST sudah disiapkan otomatis dari PKS. Ketua Tim melengkapi jabatan dan NIP Pihak Kedua, lalu mengirimnya ke Humas. Begitu dikirim, BAST selesai dan order ditutup; Humas menerimanya sebagai arsip. Nomor BAST diisi oleh Humas.';
                    $langkahBerikutnya['penanggung_jawab'] = 'Ketua Tim';
                    $langkahBerikutnya['tombol_teks'] = ($bMode === 'katim' || $bMode === 'penuh') ? 'Lengkapi BAST' : 'Lihat BAST';
                    $langkahBerikutnya['tombol_icon'] = ($bMode === 'katim' || $bMode === 'penuh') ? 'bi-pencil-square' : 'bi-eye';
                }
            } elseif ($laMenunggu) {
                // Laporan Akhir (ditambahkan Kaa): PKS sudah dibuat, tinggal menyelesaikan Laporan Akhir sebelum BAST
                $langkahBerikutnya['step'] = 10;
                $langkahBerikutnya['judul'] = 'Selesaikan Order (Laporan Akhir)';
                $langkahBerikutnya['deskripsi'] = 'Upload laporan akhir (wajib, PDF) lalu tekan Selesai. BAST (Tahap 11) terbuka setelah PKS dibuat dan Laporan Akhir selesai.';
                $langkahBerikutnya['penanggung_jawab'] = 'Ketua Pelaksana / Ketua Tim';
                $langkahBerikutnya['role_icon'] = 'bi-journal-check';
                $langkahBerikutnya['tombol_teks'] = 'Buka Laporan Akhir';
                $langkahBerikutnya['tombol_url'] = '#cardLaporanAkhir';
                $langkahBerikutnya['tombol_icon'] = 'bi-journal-check';
                $langkahBerikutnya['tombol_class'] = 'btn-dark';
                $langkahBerikutnya['target_card'] = '#cardLaporanAkhir';
            }
        }

        $langkahBerikutnya['tahap'] = $langkahBerikutnya['step'] ?? $currentStep;
        // Nomor tahap yang DITAMPILKAN di kartu atas (nomor internal BAST = 9, PKS = 10, Laporan Akhir = 11; yang tampil di stepper: PKS 9, Laporan Akhir 10, BAST 11)
        $petaTahapTampil = array('#cardBast' => 11, '#cardKontrak' => 9, '#cardLaporanAkhir' => 10);
        $tcKartu = (string) ($langkahBerikutnya['target_card'] ?? '');
        if ($currentStep === 9 && isset($petaTahapTampil[$tcKartu])) { $langkahBerikutnya['tahap_tampil'] = $petaTahapTampil[$tcKartu]; }
        $langkahBerikutnya['tipe'] = $langkahBerikutnya['tipe_badge'] ?? 'primary';
        $langkahBerikutnya['role'] = $langkahBerikutnya['penanggung_jawab'] ?? '';
        $langkahBerikutnya['tombol_label'] = $langkahBerikutnya['tombol_teks'] ?? 'Lanjutkan';

        $f3->set('langkah_berikutnya', $langkahBerikutnya);

        // ========================================================
        // AUDIT WAKTU & PETUGAS PER TAHAPAN (FIRST TIME ONLY)
        // Status dibaca dipicu saat user membuka detail tahap tersebut (bukan saat render halaman penuh)
        // ========================================================
        $auditStages = StageAudit::getAuditByOrder($this->db, $id, $order, [
            'surat_masuk'   => $suratMasuk,
            'penawaran'     => $penawaran,
            'tinjauan'      => $tinjauan,
            'proposal'      => $proposal,
            'riwayat_bayar' => $riwayatBayar,
            'bast'          => $bast
        ]);
        $f3->set('audit_stages', $auditStages);

        // ========================================================
        // RIWAYAT AKTIVITAS & JEJAK AUDIT (ACTIVITY TRACKER)
        // ========================================================
        $userId = (int)$this->getUserId();
        if ($userId > 0) {
            try {
                // FIRST TIME ONLY: Hanya catat 1x saat user pertama kali melihat order ini
                $hasViewed = $this->db->exec(
                    "SELECT id FROM opti_activity_log 
                     WHERE order_id = ? AND user_id = ? AND aksi = 'melihat_detail' 
                     LIMIT 1",
                    [1 => $id, 2 => $userId]
                );
                if (empty($hasViewed)) {
                    $this->logActivity($id, 'order', 'melihat_detail', 'Melihat detail order layanan');
                }
            } catch (\Exception $eView) {}
        }

        $activityLogs = [];
        try {
            $rawLogs = $this->db->exec(
                "SELECT * FROM opti_activity_log WHERE order_id = ? ORDER BY id DESC LIMIT 100",
                [1 => $id]
            );

            // Deduplikasi: Untuk aksi pembacaan ('melihat_...' atau 'baca_tahap'), pastikan per user per tahap hanya muncul 1x (First Time Only)
            // Serta kecualikan Superadmin dari tracking aktivitas/log akses
            $seenViewUsers = [];
            $picPropIdLog = (int)($order['pic_proposal_id'] ?? 0);
            $picPropCadIdLog = (int)($order['pic_proposal_cadangan_id'] ?? 0);
            $ketupelIdLog = (int)($order['ketua_pelaksana_id'] ?? 0);
            foreach ($rawLogs as $act) {
                $roleLowLog = strtolower(trim((string)($act['user_role'] ?? '')));
                $isViewActionLog = (strpos((string)($act['aksi'] ?? ''), 'melihat') !== false || ($act['aksi'] ?? '') === 'baca_tahap');
                if ($roleLowLog === 'superadmin' && $isViewActionLog) {
                    continue;
                }
                if ($isViewActionLog) {
                    $uKey = $act['user_id'] . '_' . ($act['user_nama'] ?? '') . '_' . $act['aksi'];
                    if (isset($seenViewUsers[$uKey])) {
                        continue; // Lewatkan duplikat pembacaan per user per tahap
                    }
                    $seenViewUsers[$uKey] = true;
                }
                $actUidLog = (int)($act['user_id'] ?? 0);
                $roleDisplayLog = ucwords(str_replace('_', ' ', (string)($act['user_role'] ?: 'User')));
                if (strpos($roleLowLog, 'tim_kerja') === 0 || $roleLowLog === 'tim_kerja') {
                    if ($picPropIdLog > 0 && $actUidLog === $picPropIdLog) {
                        $roleDisplayLog = 'Tim Kerja / PIC Proposal';
                    } elseif ($picPropCadIdLog > 0 && $actUidLog === $picPropCadIdLog) {
                        $roleDisplayLog = 'Tim Kerja / Wakil PIC Proposal';
                    } elseif ($ketupelIdLog > 0 && $actUidLog === $ketupelIdLog) {
                        $roleDisplayLog = 'Tim Kerja / Ketua Pelaksana';
                    }
                }
                $act['user_role_label'] = $roleDisplayLog;
                $activityLogs[] = $act;
            }
            // Tahap 9 (PKS): acuan waktu = saat PKS didisposisi ke Humas (Tim Mitra ACC), sama dengan kartu PKS
            $alurPksArr = (isset($alurPks) && $alurPks !== '') ? json_decode($alurPks, true) : null;
            $dispPksLog = (is_array($alurPksArr) && !empty($alurPksArr['disp'])) ? $alurPksArr['disp'] : '';
            // Tahap 8 (PO): "Pengerjaan" tiap log = lama sejak log PO sebelumnya (per langkah, cocok dengan rincian alur PO), bukan kumulatif sejak disposisi
            $poLogAsc = array();
            foreach ($activityLogs as $a0) {
                if (strpos($a0['aksi'], 'melihat') !== false || $a0['aksi'] === 'baca_tahap') { continue; }
                if (\StageAudit::getTahapFromActivity($a0) === 8) { $poLogAsc[] = array('id' => (int) $a0['id'], 't' => (int) strtotime($a0['created_at'])); }
            }
            usort($poLogAsc, function ($x, $y) { return ($x['t'] === $y['t']) ? ($x['id'] - $y['id']) : ($x['t'] - $y['t']); });
            $poPrevLog = array(); $poPt = null;
            foreach ($poLogAsc as $e0) { $poPrevLog[$e0['id']] = $poPt; $poPt = $e0['t']; }
            foreach ($activityLogs as &$act) {
                $act['time_ago'] = \NotificationService::timeAgo($act['created_at']);
                // Teks alur PO dipadatkan & tanpa nama pelaku (nama sudah tampil di bawah kartu); berlaku juga untuk catatan lama
                if (isset($act['modul']) && $act['modul'] === 'po_kegiatan' && isset($act['deskripsi'])) {
                    $act['deskripsi'] = \PoReviewController::ringkasDeskripsiRiwayat($act['deskripsi']);
                }

                // Hubungkan dengan audit waktu pengerjaan:
                // Dihitung dari waktu tahapan didisposisikan / diterima oleh user hingga aksi selesai diproses
                $act['durasi_pengerjaan'] = null;
                $actTahap = \StageAudit::getTahapFromActivity($act);
                $act['tahap'] = $actTahap;

                if (isset($act['modul']) && $act['modul'] === 'laporan_akhir') {
                    // Laporan Akhir terbuka sejak PO Aktif, jadi lama pengerjaannya dihitung dari PO Aktif (bukan dari Tahap 1)
                    $tPoAktif = (is_array($poKegiatan) && !empty($poKegiatan['validasi_keuangan_at']) && strpos((string) $poKegiatan['validasi_keuangan_at'], '0000') !== 0) ? $poKegiatan['validasi_keuangan_at'] : '';
                    if ($tPoAktif !== '' && strpos($act['aksi'], 'melihat') === false && $act['aksi'] !== 'baca_tahap') {
                        $act['durasi_pengerjaan'] = \StageAudit::formatDurasiPengerjaan($tPoAktif, $act['created_at']);
                    }
                } elseif ($actTahap > 0) {
                    // Hanya hitung durasi untuk aksi operasional / proses nyata (bukan log 'melihat_...')
                    if (strpos($act['aksi'], 'melihat') === false && $act['aksi'] !== 'baca_tahap') {
                        $waktuDisposisi = \StageAudit::getWaktuDisposisiTahap($actTahap, $auditStages, $order, $suratMasuk);
                        $waktuProses = $act['created_at'];
                        $aksiLower = strtolower(trim((string)($act['aksi'] ?? '')));
                        if (in_array($aksiLower, ['tunjuk_ketupel', 'simpan_pelaksana'], true)) {
                            // Penunjukan Ketua Pelaksana bisa dilakukan segera setelah verifikasi keuangan (sebelum/sesudah aktivasi SPM)
                            $tDisp8 = !empty($waktuDisposisi) ? strtotime($waktuDisposisi) : false;
                            $tProc  = !empty($waktuProses) ? strtotime($waktuProses) : false;
                            if ($tDisp8 === false || ($tProc !== false && $tProc < $tDisp8)) {
                                $waktuDisposisi = \StageAudit::getWaktuDisposisiTahap(7, $auditStages, $order, $suratMasuk);
                            }
                        } else {
                            if ($actTahap === 9 && $dispPksLog !== '') { $waktuDisposisi = $dispPksLog; }
                            if ($actTahap === 8 && array_key_exists((int) $act['id'], $poPrevLog)) {
                                $prevPo = $poPrevLog[(int) $act['id']];
                                $tDispPo = !empty($waktuDisposisi) ? (int) strtotime($waktuDisposisi) : 0;
                                $mulaiPo = max((int) $prevPo, $tDispPo);
                                if ($mulaiPo > 0) { $waktuDisposisi = date('Y-m-d H:i:s', $mulaiPo); }
                            }
                        }
                        $act['durasi_pengerjaan'] = \StageAudit::formatDurasiPengerjaan($waktuDisposisi, $waktuProses);
                    }
                }
                
                // Format & persingkat deskripsi agar ringkas dan rapi
                $desc = $act['deskripsi'];
                $desc = str_replace(' (Mode Pratinjau / Read-Only)', '', $desc);
                $desc = str_replace(' (PIC: PIC Terpilih)', '', $desc);
                $desc = str_replace('(PIC: PIC Terpilih)', '', $desc);
                $desc = str_replace('Menetapkan Kaji Ulang Kelayakan Teknis ISO 17025: Dapat Dilaksanakan', 'Kelayakan Teknis Dapat Dilaksanakan', $desc);
                $desc = str_replace('Menetapkan Kaji Ulang Kelayakan Teknis ISO 17025: Tidak Dapat Dilaksanakan', 'Kelayakan Teknis Tidak Dapat Dilaksanakan', $desc);
                $desc = str_replace('Menetapkan Kaji Ulang Kelayakan Teknis ISO 17025: ', '', $desc);
                $desc = str_replace('Menetapkan Kaji Ulang Kelayakan Teknis: Dapat Dilaksanakan', 'Kelayakan Teknis Dapat Dilaksanakan', $desc);
                $desc = str_replace('Menetapkan Kaji Ulang Kelayakan Teknis: Tidak Dapat Dilaksanakan', 'Kelayakan Teknis Tidak Dapat Dilaksanakan', $desc);
                $desc = str_replace('Menetapkan Kaji Ulang Kelayakan Teknis: ', '', $desc);
                $desc = str_replace(', Cadangan: ', ', Wakil PIC / Sekretaris: ', $desc);
                $desc = str_replace(', Wakil: ', ', Wakil PIC / Sekretaris: ', $desc);
                $desc = str_replace('Mengisi Formulir Permintaan Pelayanan Jasa dan mendisposisikan ke ', 'Disposisi layanan ke ', $desc);
                $desc = str_replace('Mengisi Formulir Permintaan Pelayanan Jasa & Kaji Kelayakan ', 'Formulir layanan & kaji kelayakan ', $desc);
                $desc = str_replace('Menyimpan Rancangan Percobaan & Estimasi Biaya Riset Selulosa sebesar ', 'RAB Selulosa ', $desc);
                $desc = str_replace('Menyimpan draf parameter dan tarif pengujian laboratorium lingkungan ', 'Draf tarif lab lingkungan ', $desc);
                $desc = str_replace('Mengajukan kalkulasi tarif pengujian laboratorium lingkungan ke ', 'Ajukan tarif lab ke ', $desc);
                $desc = str_replace('Menetapkan parameter & estimasi biaya pengujian laboratorium lingkungan sebesar ', 'Tarif lab lingkungan ', $desc);
                $desc = str_replace('Dokumen proposal teknis resmi diajukan ke Ketua Tim OPTI oleh ', 'Pengajuan proposal teknis oleh ', $desc);
                $desc = str_replace('Menerbitkan Surat Penawaran Biaya Resmi No. ', 'Terbitkan penawaran No. ', $desc);
                $desc = str_replace('Menyimpan draf Surat Penawaran Biaya No. ', 'Draf penawaran No. ', $desc);
                $desc = str_replace('Mencatat respon penawaran dari pelanggan: ', 'Respon penawaran: ', $desc);
                $desc = str_replace('Menyetujui SOP pengujian dan menerbitkan Petunjuk Operasional (PO) #', 'Terbitkan PO #', $desc);
                $desc = str_replace('Mencatat dan memverifikasi pembayaran ', 'Verifikasi pembayaran ', $desc);
                $desc = str_replace('Menerbitkan Berita Acara Serah Terima (BAST) Resmi No. ', 'Terbitkan BAST No. ', $desc);
                $desc = str_replace('Memperbarui dokumen Berita Acara Serah Terima (BAST) No. ', 'Perbarui BAST No. ', $desc);
                $desc = str_replace('Menutup dan menyelesaikan seluruh siklus Order Layanan (Closing Order)', 'Selesaikan order (Closing Order)', $desc);
                $desc = str_replace('Menerima dan mengklaim surat permohonan masuk ke antrean order', 'Klaim surat permohonan ke order', $desc);
                $desc = str_replace('Membatalkan klaim surat permohonan layanan', 'Batal klaim surat permohonan', $desc);
                $desc = str_replace('Mendisposisikan order ke ', 'Disposisi order ke ', $desc);
                $desc = str_replace('Mencatat bukti kesanggupan bayar dari pelanggan (Status Keuangan: Berjalan)', 'Unggah surat kesanggupan bayar (Berjalan)', $desc);
                $desc = str_replace('Mengunggah dokumen Surat Kesanggupan Bayar dari pelanggan', 'Unggah surat kesanggupan bayar', $desc);
                $desc = str_replace('Verifikasi pelaksanaan SOP Pengujian ', 'Verifikasi ', $desc);
                $desc = str_replace('Mengunggah berkas laporan hasil pengujian/riset', 'Unggah laporan pengujian', $desc);
                $desc = preg_replace('/Proposal Teknis & RAB Selulosa resmi disetujui \(Approved\) oleh .*$/', 'Persetujuan proposal teknis (Approved)', $desc);
                $desc = preg_replace('/Kalkulasi Biaya Pengujian Lingkungan resmi disetujui \(Approved\) oleh .*$/', 'Persetujuan estimasi biaya lingkungan (Approved)', $desc);
                $desc = preg_replace('/Penerimaan fisik sampel dicatat tanggal ([^.]+)\. Deadline SPM dihitung resmi: ([^.]+)\. Dilakukan oleh .*$/', 'Terima sampel (Deadline SPM: $2)', $desc);
                $desc = preg_replace('/Bukti pembayaran diunggah dan diverifikasi lunas \(Nominal: (Rp [^)]+)\) oleh .*$/', 'Verifikasi pembayaran lunas ($1)', $desc);
                $desc = preg_replace('/ \(PIC Proposal\)\.?$/', '', $desc);
                $desc = preg_replace('/ \(Status: Draft Disimpan\)\.?/', '', $desc);
                $act['deskripsi'] = $desc;
            }
            unset($act);
            $extraTahapan = [
                'surat_masuk'   => $suratMasuk,
                'penawaran'     => $penawaran,
                'tinjauan'      => $tinjauan,
                'proposal'      => $proposal,
                'riwayat_bayar' => $riwayatBayar,
                'bast'          => $bast,
                'po_kegiatan'   => $poKegiatan,
                'kontrak_panel' => $f3->get('kontrak_panel'),
                'laporan_akhir' => $f3->get('laporan_akhir')
            ];
            $alurTahapan = \StageAudit::getAlurTahapanData($order, $auditStages, $activityLogs, $suratMasuk, $stepper, $extraTahapan);
            // Tahap 6 (PKS): lama pengerjaan & waktu disposisi mengikuti kartu PKS (paralel setelah Penawaran DEAL)
            try {
                if (isset($alurTahapan[6]) && isset($alurPksArr) && is_array($alurPksArr)) { $alurTahapan[6] = $this->sesuaikanAlurTahap9($alurTahapan[6], $alurPksArr); }
            } catch (\Throwable $ePksT6) {}
            // Tahap 9 (PO): lama pengerjaan & rincian langkah mengikuti alur PO yang sama dengan kartu PO (Disposisi sampai PO Aktif)
            try {
                $poAT9 = $f3->get('po_alur');
                if (isset($alurTahapan[9]) && is_array($poAT9) && !empty($poAT9['langkah'])) { $alurTahapan[9] = $this->sesuaikanAlurTahap8($alurTahapan[9], $poAT9); }
            } catch (\Throwable $ePoT9) {}
            // Tahap 11 (BAST): alur baru (Ketua Tim kirim = final, Humas menerima); waktu selesai = saat dikirim ke Humas
            try {
                if (isset($alurTahapan[11])) { $alurTahapan[11] = $this->sesuaikanAlurTahap10($alurTahapan[11], is_array($bast) ? $bast : array(), (($order['jenis_layanan_opti'] ?? '') === 'lingkungan')); }
            } catch (\Throwable $eBastT11) {}
            $f3->set('alur_tahapan', $alurTahapan);
        } catch (\Exception $eAct) {}
        $f3->set('activity_logs', $activityLogs);
        $f3->set('total_activity', count($activityLogs));

        $pageTitle = "Detail Order";
        $this->render('order/detail.html', $pageTitle, 'order');
    }

    /**
     * Catat status dibaca untuk tahapan tertentu saat pengguna membuka/melihat tahap tersebut
     * Route: POST /order/@id/stage/@tahap/baca
     */
    public function catatTahapDibaca($f3, $params) {
        $orderId = (int)($params['id'] ?? 0);
        $tahap   = (int)($params['tahap'] ?? 0);

        if ($orderId <= 0 || $tahap < 1 || $tahap > 9) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Parameter order atau tahap tidak valid.']);
            return;
        }

        $userId = (int)$this->getUserId();
        if ($userId <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Sesi tidak valid.']);
            return;
        }

        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($orderId);
        if (!$order) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Order tidak ditemukan.']);
            return;
        }

        $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Petugas');
        $userRole = $this->getUserRole() ?? 'user';

        // Tentukan label role yang representatif untuk audit jejak baca
        $roleLabel = 'Petugas';
        if ($userRole === 'superadmin' || $userRole === 'admin') {
            $roleLabel = 'Administrator';
        } elseif ($userRole === 'ketua_tim') {
            $layanan = $this->getUserLayanan();
            $roleLabel = ($layanan === 'lingkungan') ? 'Ketua Tim Lingkungan' : 'Ketua Tim Selulosa';
        } elseif ($userRole === 'tim_mitra' || $userRole === 'tim_mitra_industri' || $userRole === 'admin_order') {
            $roleLabel = 'Tim Mitra';
        } elseif ($userRole === 'tim_kerja') {
            $roleLabel = 'Tim Teknis / PIC';
        } elseif ($userRole === 'keuangan') {
            $roleLabel = 'Bagian Keuangan';
        } elseif ($userRole === 'sekretaris') {
            $roleLabel = 'Sekretariat';
        }

        // Catat waktu dibaca (Prinsip FIRST TIME ONLY) ke opti_stage_audit
        StageAudit::recordDibaca($this->db, $orderId, $tahap, $userId, $userNama, $roleLabel);

        // Catat ke opti_activity_log (Prinsip FIRST TIME ONLY per user per tahap)
        $modulKey = 'order';
        $aksiKey = 'melihat_tahap_' . $tahap;
        $deskripsi = 'Melihat detail order layanan';

        $isLingkungan = (($order['jenis_layanan_opti'] ?? '') === 'lingkungan');

        switch ($tahap) {
            case 1:
                $modulKey = 'order';
                $aksiKey = 'melihat_detail';
                $deskripsi = 'Melihat detail order layanan';
                break;
            case 2:
                $modulKey = 'order';
                $aksiKey = 'melihat_tahap_2';
                $deskripsi = 'Melihat disposisi permohonan layanan';
                break;
            case 3:
                $modulKey = 'tinjauan';
                $aksiKey = 'melihat_tahap_3';
                $deskripsi = 'Melihat kaji kelayakan teknis';
                break;
            case 4:
                $modulKey = $isLingkungan ? 'kalkulasi_lingkungan' : 'proposal';
                $aksiKey = 'melihat_tahap_4';
                $deskripsi = $isLingkungan ? 'Melihat formulir tarif & parameter' : 'Melihat proposal teknis';
                break;
            case 5:
                $modulKey = 'penawaran';
                $aksiKey = 'melihat_tahap_5';
                $isDeal = in_array($order['status'] ?? '', ['penawaran_deal', 'pembayaran', 'proses_uji', 'selesai']) || ($order['status_penawaran'] ?? '') === 'deal';
                $deskripsi = $isDeal ? 'Melihat penawaran DEAL' : 'Melihat surat penawaran';
                break;
            case 6:
                $modulKey = 'pembayaran';
                $aksiKey = 'melihat_tahap_6';
                $deskripsi = 'Melihat invoice & bukti pembayaran';
                break;
            case 7:
                $modulKey = 'sampel';
                $aksiKey = 'melihat_tahap_7';
                $deskripsi = 'Melihat penerimaan fisik sampel & SPM';
                break;
            case 8:
                $modulKey = 'po';
                $aksiKey = 'melihat_tahap_8';
                $deskripsi = 'Melihat petunjuk operasional (PO)';
                break;
        }

        try {
            $hasLogged = $this->db->exec(
                "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND (aksi = ? OR (aksi = 'melihat_detail' AND ? = 1)) LIMIT 1",
                [1 => $orderId, 2 => $userId, 3 => $aksiKey, 4 => $tahap]
            );
            if (empty($hasLogged)) {
                $this->logActivity($orderId, $modulKey, $aksiKey, $deskripsi);
            }
        } catch (\Exception $eLog) {}

        // Ambil data audit tersimpan untuk tahapan ini
        $auditData = $this->db->exec(
            "SELECT waktu_dibaca, dibaca_nama, dibaca_role FROM opti_stage_audit WHERE order_id = ? AND tahap = ?",
            [1 => $orderId, 2 => $tahap]
        );

        $waktuDibaca = !empty($auditData[0]['waktu_dibaca']) ? $auditData[0]['waktu_dibaca'] : null;
        $dibacaNama  = !empty($auditData[0]['dibaca_nama']) ? $auditData[0]['dibaca_nama'] : (!empty($auditData[0]['dibaca_role']) ? $auditData[0]['dibaca_role'] : $userNama);
        $formattedTime = $waktuDibaca ? date('d M Y, H:i', strtotime($waktuDibaca)) : date('d M Y, H:i');

        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'order_id' => $orderId,
            'tahap' => $tahap,
            'waktu_dibaca' => $waktuDibaca,
            'waktu_dibaca_formatted' => $formattedTime,
            'dibaca_nama' => $dibacaNama
        ]);
    }

    /**
     * Update data pelanggan/klien langsung dari halaman Detail Order
     * Route: POST /order/@id/klien/update
     */
    public function updateCustomer($f3, $params) {
        $this->requirePermission('order:edit', '/order');
        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses ditolak: Hanya Tim Mitra Industri atau Superadmin yang berwenang mengubah profil pelanggan order.');
            $f3->reroute('/order');
            return;
        }

        $orderId = (int)($params['id'] ?? 0);
        $post    = $f3->get('POST');

        try {
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail($orderId);
            if (!$order) {
                throw new \Exception("Order #{$orderId} tidak ditemukan.");
            }

            $isStillDraftCust = in_array($order['status'] ?? '', ['permintaan_masuk', 'draft', 'draft_disimpan', ''], true);
            $isLocked = !empty($order['didisp_ketua_at'])
                || !$isStillDraftCust
                || !in_array(($order['status_tinjauan'] ?? ''), ['', 'belum', 'belum_ditinjau'], true)
                || $this->isOrderDealOrSelesai($order)
                || $this->isOrderTerminated($order);
            if ($isLocked && !$this->canEditSubmittedData(true, $orderId)) {
                $this->setFlashError('Akses ditolak: Data order ini telah masuk tahap lanjutan / DEAL / Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.');
                $f3->reroute("/order/{$orderId}");
                return;
            }

            $customerModel = new Customer($this->db);
            $pilihCustomerId = (int)($post['pilih_id_customer'] ?? 0);

            if ($pilihCustomerId > 0 && $pilihCustomerId !== (int)$order['id_customer']) {
                // Re-link order to a different existing customer
                $this->db->exec(
                    "UPDATE order_layanan SET id_customer = ? WHERE id = ?",
                    array(1 => $pilihCustomerId, 2 => $orderId)
                );
                $targetCustomerId = $pilihCustomerId;
            } else {
                $targetCustomerId = (int)$order['id_customer'];
            }

            // Update details on the target customer
            $namaPerusahaan = trim($post['nmcustomer'] ?? '');
            $ptCv           = trim($post['pt_cv'] ?? 'PT');
            $pic            = trim($post['pic'] ?? '');
            $telepon        = trim($post['telepon'] ?? '');
            $email          = trim($post['email'] ?? '');
            $alamat         = trim($post['alamat'] ?? '');

            if (!empty($namaPerusahaan)) {
                $customerModel->updateData($targetCustomerId, array(
                    'nmcustomer'             => $namaPerusahaan,
                    'pt_cv'                  => $ptCv,
                    'contactperson'          => $pic,
                    'contactperson_opti'     => $pic,
                    'notelpcustomer'         => $telepon,
                    'nohpcontactperson_opti' => $telepon,
                    'emailcustomer'          => $email,
                    'alamatcustomer'         => $alamat
                ));
            }

            // Update data surat masuk jika ada dan dikirimkan
            $nomorSurat    = trim($post['nomor_surat'] ?? '');
            $tanggalSurat  = trim($post['tanggal_surat'] ?? '');
            $perihal       = trim($post['perihal'] ?? '');
            $picSurat      = trim($post['pic_surat'] ?? ($post['kontak_person'] ?? ''));
            $hpPicSurat    = trim($post['hp_pic_surat'] ?? ($post['hp_kontakperson'] ?? ''));
            $emailPicSurat = trim($post['email_pic_surat'] ?? ($post['email_kontakperson'] ?? ''));

            if (!empty($order['id_surat_masuk'])) {
                $idArsip = (int)$order['id_surat_masuk'];
                $arsipUpdates = [];
                $arsipParams  = [];
                if ($targetCustomerId > 0) {
                    $arsipUpdates[] = "id_customer = ?";
                    $arsipParams[]  = $targetCustomerId;
                }
                if (!empty($nomorSurat)) {
                    $arsipUpdates[] = "nomor_surat = ?";
                    $arsipParams[]  = $nomorSurat;
                }
                if (!empty($tanggalSurat)) {
                    $arsipUpdates[] = "tanggal_surat = ?";
                    $arsipParams[]  = $tanggalSurat;
                }
                if (!empty($perihal)) {
                    $arsipUpdates[] = "perihal = ?";
                    $arsipParams[]  = $perihal;
                }
                if ($picSurat !== '') {
                    $arsipUpdates[] = "kontak_person = ?";
                    $arsipParams[]  = $picSurat;
                }
                if ($hpPicSurat !== '') {
                    $arsipUpdates[] = "hp_kontakperson = ?";
                    $arsipParams[]  = $hpPicSurat;
                }
                if ($emailPicSurat !== '') {
                    $arsipUpdates[] = "email_kontakperson = ?";
                    $arsipParams[]  = $emailPicSurat;
                }
                if (!empty($arsipUpdates)) {
                    $arsipParams[] = $idArsip;
                    try {
                        $targetDb = $this->dbSekretariat ?: $this->db;
                        $targetDb->exec(
                            "UPDATE tb_arsipsurat SET " . implode(', ', $arsipUpdates) . " WHERE id_arsip = ?",
                            $arsipParams
                        );
                    } catch (\Exception $eArsip) {}
                }
            }

            // Sinkronkan order_layanan jika nomor surat, tanggal masuk, atau perihal berubah
            $orderUpdates = [];
            $orderParams  = [];
            if (!empty($nomorSurat)) {
                $orderUpdates[] = "nomor_surat_masuk = ?";
                $orderParams[]  = $nomorSurat;
            }
            if (!empty($tanggalSurat)) {
                $orderUpdates[] = "tanggal_masuk = ?";
                $orderParams[]  = $tanggalSurat;
            }
            if (!empty($perihal)) {
                $orderUpdates[] = "judul_kegiatan = ?";
                $orderParams[]  = $perihal;
            }
            if (!empty($orderUpdates)) {
                $orderParams[] = $orderId;
                $this->db->exec(
                    "UPDATE order_layanan SET " . implode(', ', $orderUpdates) . " WHERE id = ?",
                    $orderParams
                );
            }

            // Sinkronkan ke tb_surat_penawaran HANYA pada draf SP terbaru (jangan menimpa SP terbit/DEAL/batal)
            try {
                $spModel = new \DB\SQL\Mapper($this->db, 'tb_surat_penawaran');
                $spModel->load(['order_id = ? AND status = ?', $orderId, 'draft'], ['order' => 'id DESC']);
                if (!$spModel->dry()) {
                    if (!empty($namaPerusahaan)) $spModel->perusahaan = $namaPerusahaan;
                    if (!empty($pic))            $spModel->nama       = $pic;
                    if (!empty($alamat))         $spModel->alamat     = $alamat;
                    $spModel->customer_id = $targetCustomerId;
                    $spModel->save();
                }
            } catch (\Exception $eSp) {}

            $this->logActivity($orderId, 'customer', 'update_customer', "Memperbarui data profil pelanggan / perusahaan mitra: {$namaPerusahaan}");
            $this->setFlashSuccess("Data profil pelanggan / rujukan surat untuk Order #{$order['nomor_order']} berhasil diperbarui!");
        } catch (\Exception $e) {
            $this->setFlashError("Gagal memperbarui data: " . $e->getMessage());
        }

        $f3->reroute("/order/{$orderId}");
    }

    /**
     * Menampilkan form Kaji Ulang Kelayakan Teknis (ISO) & Penunjukan PIC Proposal
     * Route: GET /order/@id/tinjauan
     */
    public function tinjauan($f3, $params) {
        $this->requireAuth();

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $userId = (int)$this->getUserId();
        $userRole = $this->getUserRole();
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTim = $this->isKetuaTim();
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $userLayanan = $_SESSION['jenis_layanan_opti'] ?? '';

        // Validasi Divisi untuk Ketua Tim:
        if ($isKetuaTim && !$isKetuaTimDivisi) {
            $this->setFlashError("Akses Ditolak: Anda hanya berwenang mengevaluasi order untuk Divisi OPTI " . ucfirst($userLayanan) . ".");
            $f3->reroute('/order');
            return;
        }

        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $daftarPic = OrderLayanan::getPICSpesialisasiList($this->db, $order['jenis_layanan_opti'] ?? null);

        // Otomatis arahkan ke Ketua Tim pelaksana terkait jika belum dipilih
        if (empty($order['pic_proposal_id'])) {
            if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan') {
                $order['pic_proposal_id'] = 61; // Andri Taufick Rizaluddin
            } elseif (($order['jenis_layanan_opti'] ?? '') === 'selulosa') {
                $order['pic_proposal_id'] = 3;  // Rina Masriani
            }
        }
        
        $suratMasuk = null;
        if (!empty($order['id_surat_masuk'])) {
            try {
                $repoSurat = new \SuratMasukRepository($this->db, $this->dbSekretariat);
                $suratMasuk = $repoSurat->getSuratById((int)$order['id_surat_masuk']);
                if ($suratMasuk && !empty($suratMasuk['pengirim']) && $suratMasuk['pengirim'] !== 'Instansi / Perusahaan') {
                    $order['nama_perusahaan_surat'] = $suratMasuk['pengirim'];
                }
            } catch (\Exception $e) {
                // Ignore DB error
            }
        }

        $isSubmitted = $this->isOrderDealOrSelesai($order) || (!empty($tinjauan) && empty($tinjauan['is_draft']) && in_array($order['status_tinjauan'] ?? '', ['layak', 'tidak_layak', 'revisi']));
        $canEdit = $isKetuaTimDivisi && $this->canEditSubmittedData($isSubmitted, $id);

        $f3->set('order', $order);
        $f3->set('tinjauan', $tinjauan);
        $f3->set('daftar_pic', $daftarPic);
        $f3->set('surat_masuk', $suratMasuk);
        $f3->set('can_edit', $canEdit);

        // Audit Tahap 3: Kaji Kelayakan Teknis dibuka / dibaca (First Time Only)
        $currentUserId = (int)$this->getUserId();
        $currentUserNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Petugas');
        if ($currentUserId > 0) {
            StageAudit::recordDibaca($this->db, $id, 3, $currentUserId, $currentUserNama, $isKetuaTim ? 'Ketua Tim OPTI' : 'Tim Teknis / PIC');
            try {
                $hasLogged = $this->db->exec(
                    "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND aksi = 'melihat_tahap_3' LIMIT 1",
                    [1 => $id, 2 => $currentUserId]
                );
                if (empty($hasLogged)) {
                    $this->logActivity($id, 'tinjauan', 'melihat_tahap_3', 'Melihat kaji kelayakan teknis');
                }
            } catch (\Exception $e) {}
        }

        $this->render('order/tinjauan_kelayakan.html', "Tinjauan Kelayakan Order #{$order['nomor_order']}", 'order');
    }

    /**
     * Memproses penyimpanan Tinjauan Kelayakan Permintaan & Penunjukan PIC Proposal
     * Route: POST /order/@id/tinjauan
     */
    public function tinjauanPost($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $redirectBack = (strpos($_SERVER['HTTP_REFERER'] ?? '', '/tinjauan') !== false) ? "/order/{$id}/tinjauan" : "/order/{$id}#pane-stage-3";

        $isAjaxTinjauan = (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');
        $failTinjauan = function (string $msg, string $url) use ($f3, $isAjaxTinjauan) {
            if ($isAjaxTinjauan) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => strip_tags($msg)]);
                exit;
            }
            $this->setFlashError($msg);
            $f3->reroute($url);
        };

        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $failTinjauan("Order Layanan #{$id} tidak ditemukan.", '/order');
            return;
        }

        if (!$this->isKetuaTimForOrder($order)) {
            $failTinjauan('Akses Ditolak: Kaji kelayakan teknis dan penunjukan PIC merupakan wewenang Ketua Tim OPTI divisi terkait atau Superadmin.', "/order/{$id}");
            return;
        }

        // Cek prasyarat Tahap 2: Form Pelayanan harus sudah dikirim & divisi layanan sudah ditentukan
        if (
            in_array($order['status'] ?? '', ['permintaan_masuk', 'draft_disimpan', 'draft'], true)
            || !in_array($order['jenis_layanan_opti'] ?? '', ['selulosa', 'lingkungan'], true)
        ) {
            $failTinjauan('Gagal: Formulir Permintaan Pelayanan Jasa (Tahap 2) harus dikirim terlebih dahulu oleh Tim Mitra sebelum Kaji Kelayakan (Tahap 3) dapat diproses.', "/order/{$id}#pane-stage-2");
            return;
        }

        $post = $f3->get('POST');
        $userId = $this->getUserId() ?? 1;
        $actionBtn = $post['action_btn'] ?? 'tetapkan';
        $isDraft = ($actionBtn === 'draft');

        $existingTinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanAlreadyDone = !empty($existingTinjauan) && empty($existingTinjauan['is_draft']) && !empty($existingTinjauan['keputusan']);
        // Order ditolak/batal diblokir; pengecualian hanya jika ditolak di Tahap 3 & Superadmin secara eksplisit membuka kunci (unlock)
        $ditolakDiTahap3 = !empty($existingTinjauan) && ($existingTinjauan['keputusan'] ?? '') === 'tidak_dapat_dilaksanakan';
        if ($this->blockIfOrderTerminated($order, $f3, $redirectBack, false, $ditolakDiTahap3)) {
            return;
        }
        $isLocked = $tinjauanAlreadyDone || $this->isOrderDealOrSelesai($order);

        if ($isLocked && !$this->canEditSubmittedData(true, $id)) {
            $failTinjauan("Akses Ditolak: Kaji kelayakan teknis / order telah ditetapkan / DEAL / Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.", $redirectBack);
            return;
        }

        // Simpan draf murni hanya jika belum ditetapkan sebelumnya
        if ($actionBtn === 'draft' && !$tinjauanAlreadyDone) {
            $isDraft = true;
        } elseif ($tinjauanAlreadyDone) {
            $isDraft = false;
        }

        $keputusan = ($post['keputusan'] ?? '') === 'tidak_dapat_dilaksanakan' ? 'tidak_dapat_dilaksanakan' : 'dapat_dilaksanakan';
        $picProposalId = !empty($post['pic_proposal_id']) ? (int)$post['pic_proposal_id'] : null;
        $picProposalCadanganId = !empty($post['pic_proposal_cadangan_id']) ? (int)$post['pic_proposal_cadangan_id'] : null;

        // Validasi Alasan Penolakan jika Tidak Dapat Dilaksanakan
        if (!$isDraft && $keputusan === 'tidak_dapat_dilaksanakan' && empty(trim($post['alasan_penolakan'] ?? ''))) {
            $failTinjauan("Alasan penolakan / kendala teknis wajib diisi jika permohonan 'Tidak Dapat Dilaksanakan'.", $redirectBack);
            return;
        }

        // Validasi backend 4 pilar kesiapan lab saat keputusan 'Dapat Dilaksanakan' (selaras dengan UI)
        if (!$isDraft && $keputusan === 'dapat_dilaksanakan') {
            $pilarKurang = [];
            if (empty($post['sdm_tersedia']) || (string)$post['sdm_tersedia'] === '0') { $pilarKurang[] = 'SDM'; }
            if (empty($post['peralatan_tersedia']) || (string)$post['peralatan_tersedia'] === '0') { $pilarKurang[] = 'Peralatan'; }
            if (empty($post['bahan_tersedia']) || (string)$post['bahan_tersedia'] === '0') { $pilarKurang[] = 'Bahan'; }
            if (empty($post['metode_tersedia']) || (string)$post['metode_tersedia'] === '0') { $pilarKurang[] = 'Metode'; }
            if (!empty($pilarKurang)) {
                $failTinjauan('Keputusan "Dapat Dilaksanakan" mensyaratkan keempat aspek kesiapan laboratorium terpenuhi. Aspek yang belum siap: ' . implode(', ', $pilarKurang) . '.', $redirectBack);
                return;
            }
        }

        // Validasi: PIC Utama wajib dipilih jika Dapat Dilaksanakan (berlaku untuk OPTI Selulosa & OPTI Lingkungan)
        if (!$isDraft && $keputusan === 'dapat_dilaksanakan' && in_array($order['jenis_layanan_opti'] ?? '', ['selulosa', 'lingkungan'], true) && empty($picProposalId)) {
            $failTinjauan("Penunjukan PIC Utama Proposal wajib diisi jika permohonan dinyatakan Dapat Dilaksanakan.", $redirectBack);
            return;
        }

        // Validasi Wakil PIC / Sekretaris tidak boleh sama dengan PIC Utama
        if (!empty($picProposalId) && !empty($picProposalCadanganId) && $picProposalId === $picProposalCadanganId) {
            $failTinjauan("Wakil PIC / Sekretaris tidak boleh sama dengan PIC Utama.", $redirectBack);
            return;
        }

        try {
            $orderModel = new OrderLayanan($this->db);
            $hasil = $orderModel->simpanTinjauanKelayakan($id, $post, $userId, $isDraft);
            $order = $orderModel->getDetail($id);

            if ($isDraft) {
                $this->logActivity($id, 'kaji_kelayakan', 'draf_tinjauan', 'Menyimpan draf Kaji Ulang Kelayakan Teknis');
                $msg = "Draf Kaji Ulang Kelayakan Teknis berhasil disimpan (Status: <strong>Draft Disimpan</strong>). Anda dapat melanjutkan dan menetapkan keputusannya nanti.";
                if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => true, 'message' => strip_tags($msg), 'saved_at' => date('H:i')]);
                    exit;
                }
                $this->setFlashSuccess($msg);
                $f3->reroute("/order/{$id}");
                return;
            }

            // Catat Audit Waktu Diproses / Kirim Tahap 3 (Hanya jika resmi Ditetapkan)
            $namaKetua = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Ketua Tim OPTI');
            StageAudit::recordKirim($this->db, $id, 3, 'Kaji Kelayakan Teknis Layanan', $userId, $namaKetua, 'Ketua Tim OPTI', null, 'Kaji Kelayakan Ditetapkan');

            $picNama = '';
            if (!empty($post['pic_proposal_id'])) {
                $picRow = $this->db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ?", [1 => (int)$post['pic_proposal_id']]);
                if (!empty($picRow[0]['nama_user'])) {
                    $picNama = $picRow[0]['nama_user'];
                }
            }
            if (empty($picNama) && !empty($post['pic_nama']) && $post['pic_nama'] !== 'PIC Terpilih') {
                $picNama = trim($post['pic_nama']);
            }

            $picCadanganNama = '';
            if (!empty($post['pic_proposal_cadangan_id'])) {
                $picCadRow = $this->db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ?", [1 => (int)$post['pic_proposal_cadangan_id']]);
                if (!empty($picCadRow[0]['nama_user'])) {
                    $picCadanganNama = $picCadRow[0]['nama_user'];
                }
            }

            $picSuffix = !empty($picNama) ? " (PIC Utama: {$picNama}" . (!empty($picCadanganNama) ? ", Wakil PIC / Sekretaris: {$picCadanganNama}" : "") . ")" : '';

            if ($hasil['keputusan'] === 'dapat_dilaksanakan') {
                $this->logActivity($id, 'kaji_kelayakan', 'simpan_tinjauan', "Kelayakan Teknis Dapat Dilaksanakan{$picSuffix}");
            } else {
                $alasan = !empty($post['alasan_penolakan']) ? ' (' . $post['alasan_penolakan'] . ')' : '';
                $this->logActivity($id, 'kaji_kelayakan', 'tolak_tinjauan', "Kelayakan Teknis Tidak Dapat Dilaksanakan{$alasan}");
            }

            // Kirim notifikasi ke Tim Mitra & PIC
            try {
                $orderLabel = \NotificationService::formatOrderLabel($order, $id);
                $namaPt = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                $actorName = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Ketua Tim OPTI');

                $jenisOptiTinjauan = strtolower(trim((string)($order['jenis_layanan_opti'] ?? '')));
                $isSelulosaTinjauan = ($jenisOptiTinjauan === 'selulosa');

                if ($hasil['keputusan'] === 'dapat_dilaksanakan') {
                    // Notif ke PIC Proposal / Tim Kerja (action: susun proposal atau tarif)
                    if (!empty($post['pic_proposal_id'])) {
                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'tim_kerja',
                            'target_user_id' => (int)$post['pic_proposal_id'],
                            'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                            'judul'          => 'Tugas Susun Proposal',
                            'pesan'          => "Anda ditunjuk oleh {$actorName} untuk menyusun proposal teknis order {$orderLabel} ({$namaPt}).",
                            'tipe'           => 'primary',
                            'icon'           => 'bi-file-earmark-arrow-up-fill',
                            'link_url'       => "/order/{$id}",
                            'created_by'     => $userId,
                            'created_by_name'=> $actorName
                        ]);
                    }

                    // Notif ke Wakil PIC / Sekretaris / Tim Kerja
                    if (!empty($post['pic_proposal_cadangan_id']) && (int)$post['pic_proposal_cadangan_id'] !== (int)$post['pic_proposal_id']) {
                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'tim_kerja',
                            'target_user_id' => (int)$post['pic_proposal_cadangan_id'],
                            'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                            'judul'          => 'Tugas Susun Proposal (Wakil PIC / Sekretaris)',
                            'pesan'          => "Anda ditunjuk oleh {$actorName} sebagai Wakil PIC / Sekretaris untuk order {$orderLabel} ({$namaPt}).",
                            'tipe'           => 'primary',
                            'icon'           => 'bi-file-earmark-arrow-up-fill',
                            'link_url'       => "/order/{$id}",
                            'created_by'     => $userId,
                            'created_by_name'=> $actorName
                        ]);
                    }

                    // Notif ke PJT Lingkungan bahwa order Lingkungan masuk Tahap 4 (Proposal Teknis)
                    if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan') {
                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'pjt_lingkungan',
                            'target_layanan' => 'lingkungan',
                            'judul'          => 'Tugas Susun Proposal',
                            'pesan'          => "Order {$orderLabel} ({$namaPt}) siap diproses. Segera susun proposal teknis.",
                            'tipe'           => 'primary',
                            'icon'           => 'bi-file-earmark-arrow-up-fill',
                            'link_url'       => "/order/{$id}",
                            'created_by'     => $userId,
                            'created_by_name'=> $actorName
                        ]);
                    }
                } else {
                    // Notif penolakan ke Ketua Tim Mitra (action: tindak lanjut ke klien)
                    $alasanTxt = !empty($post['alasan_penolakan']) ? " ({$post['alasan_penolakan']})" : "";
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim_mitra',
                        'target_layanan' => 'semua',
                        'judul'          => 'Order Ditolak (Tidak Layak)',
                        'pesan'          => "Order {$orderLabel} ({$namaPt}) dinyatakan tidak layak{$alasanTxt}.",
                        'tipe'           => 'warning',
                        'icon'           => 'bi-x-circle-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $actorName
                    ]);
                }
            } catch (\Exception $eNotif) {
                // Ignore notification errors
            }

            if ($hasil['keputusan'] === 'dapat_dilaksanakan') {
                $this->setFlashSuccess("Kaji Kelayakan Teknis disetujui: <strong>Dapat Dilaksanakan</strong>. Permintaan siap dilanjutkan ke penyusunan proposal teknis &amp; estimasi biaya.");
            } else {
                $this->setFlashWarning("Kaji Kelayakan Teknis disimpan. Status: <strong>Tidak Dapat Dilaksanakan (Ditolak)</strong>. Alasan penolakan telah dicatat.");
            }

            $f3->reroute("/order/{$id}");
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyimpan tinjauan kelayakan: ' . $e->getMessage());
            $f3->reroute("/order/{$id}");
        }
    }

    /**
     * Redirect legacy Rancop / Biaya Proposal ke Ruang Proposal Resmi
     * Route: GET /order/@id/biaya-proposal & GET /order/@id/rancop-selulosa
     */
    public function biayaProposal($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $f3->reroute("/order/{$id}/proposal");
    }

    public function rancopSelulosa($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $f3->reroute("/order/{$id}/proposal");
    }

    public function biayaProposalPost($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $f3->reroute("/order/{$id}/proposal");
    }

    public function simpanRancopSelulosa($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $f3->reroute("/order/{$id}/proposal");
    }

    /**
     * Resolusi hak akses & status kunci Tarif & Parameter Lingkungan (single source of truth untuk detail, form, dan simpan).
     */
    private function resolveLingkunganAccess(array $order, array $kalkulasiItems, ?bool $orderDealOrSelesai = null, ?bool $canKoreksi = null): array {
        $id = (int)($order['id'] ?? 0);
        $userId = (int)$this->getUserId();
        $isSuperadmin = $this->isSuperadmin();
        $isPic = ($userId > 0 && ($userId === (int)($order['pic_proposal_id'] ?? 0) || $userId === (int)($order['pic_proposal_cadangan_id'] ?? 0)));
        $hasPic = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $isPjtLingkungan = $this->isPjtForOrder($order);
        $isTimKerjaNonPic = ($this->isTimKerja() && $hasPic && !$isPic && !$isSuperadmin);

        $stBiaya = strtolower(trim((string)($order['status_proposal_biaya'] ?? '')));
        $isDealLocked = ($orderDealOrSelesai !== null) ? $orderDealOrSelesai : $this->isOrderDealOrSelesai($order);
        $isMenungguPjt = ($stBiaya === 'menunggu_pjt');
        $isMenungguKatim = ($stBiaya === 'menunggu_approval');
        $isApprovedOrPenawaran = in_array($stBiaya, ['siap_penawaran', 'disetujui'], true)
            || (!empty($order['penawaran_id']) && in_array($order['status'] ?? '', ['penawaran', 'negosiasi', 'po_terbit', 'selesai'], true));
        $canBypassLock = ($canKoreksi !== null) ? $canKoreksi : $this->canEditSubmittedData(true, $id);

        $usePjtStep = self::ENABLE_PJT_LINGKUNGAN_STEP;

        // Alur OPTI Lingkungan:
        // - Mode 2 tahap ($usePjtStep = false): PIC (atau Katim yang merangkap PIC) -> Ketua Tim OPTI Lingkungan (ACC)
        // - Mode 3 tahap ($usePjtStep = true) : PIC -> PJT Lingkungan (Review & Edit) -> Ketua Tim OPTI Lingkungan (ACC)
        $hasRoleAccess = $hasPic
            ? ($isPic || ($usePjtStep && $isPjtLingkungan) || $isKetuaTimDivisi || $isSuperadmin)
            : ($isKetuaTimDivisi || $isSuperadmin);

        $isSubmitted = $isDealLocked || $isApprovedOrPenawaran
            || ($usePjtStep && $isMenungguPjt && !$isPjtLingkungan && !$isSuperadmin)
            || ($isMenungguKatim && !$isKetuaTimDivisi && !$isSuperadmin);

        $canEdit = false;
        $lockMessage = '';
        if ($isTimKerjaNonPic) {
            $namaPic = !empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : 'PIC Pengujian yang ditunjuk';
            $lockMessage = "Kalkulasi tarif dan parameter ini ditugaskan khusus kepada {$namaPic}. Akun Anda bukan PIC yang ditugaskan untuk order ini (Mode Lihat Saja).";
        } elseif ($this->isTimMitra() && !$isSuperadmin) {
            $lockMessage = "Mode Pratinjau (Read-Only): Tim Mitra hanya dapat memantau rincian tarif dan parameter pengujian yang disusun oleh PIC / Ketua Tim.";
        } elseif (!$hasPic && !$isApprovedOrPenawaran && !$canBypassLock) {
            $lockMessage = "PIC Pengujian belum ditentukan. Silakan tetapkan PIC Pengujian terlebih dahulu agar pengisian parameter & tarif dapat dilakukan.";
        } elseif (!$hasRoleAccess) {
            $lockMessage = "Anda tidak memiliki hak akses untuk mengubah kalkulasi tarif pengujian ini.";
        } elseif ($isDealLocked && !$canBypassLock) {
            $lockMessage = "Order telah memasuki tahap Penawaran DEAL / Selesai. Pengeditan kalkulasi tarif dikunci dan hanya dapat dibuka oleh Superadmin.";
        } elseif ($isApprovedOrPenawaran && !$canBypassLock) {
            $lockMessage = "Rincian tarif dan parameter telah disetujui Ketua Tim OPTI Lingkungan (Siap Penawaran). Pengeditan dikunci, silakan hubungi superadmin.";
        } elseif ($isMenungguKatim && !$isKetuaTimDivisi && !$isSuperadmin && !$canBypassLock) {
            $lockMessage = "Rincian tarif dan parameter telah diajukan dan sedang menunggu persetujuan akhir (ACC) Ketua Tim OPTI Lingkungan.";
        } elseif ($usePjtStep && $isMenungguKatim && $isKetuaTimDivisi && !$isSuperadmin && !$canBypassLock) {
            $lockMessage = "Rincian parameter & tarif telah diperiksa PJT Lingkungan. Silakan berikan keputusan akhir (Setujui / Minta Revisi) pada panel Review Ketua Tim di atas.";
        } elseif ($usePjtStep && $isMenungguPjt && !$isPjtLingkungan && !$isSuperadmin && !$canBypassLock) {
            $lockMessage = "Rincian parameter & tarif telah diajukan oleh PIC dan sedang diperiksa / diedit oleh PJT Lingkungan.";
        } elseif ($usePjtStep && !$isMenungguPjt && !$isMenungguKatim && !$isApprovedOrPenawaran && !$isPic && !$isSuperadmin && !$canBypassLock) {
            $namaPic = !empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : 'PIC Pengujian';
            $lockMessage = "Tahap parameter & tarif wajib diisi terlebih dahulu oleh PIC ({$namaPic}) sebelum diperiksa oleh PJT Lingkungan dan disetujui Ketua Tim.";
        } else {
            $canEdit = true;
        }

        return [
            'can_edit'              => $canEdit,
            'lock_message'          => $lockMessage,
            'has_role_access'       => $hasRoleAccess,
            'is_submitted'          => $isSubmitted,
            'is_tim_kerja_non_pic'  => $isTimKerjaNonPic,
            'is_pic'                => $isPic,
            'has_pic'               => $hasPic,
            'is_ketua_tim_divisi'   => $isKetuaTimDivisi,
            'is_pjt_lingkungan'     => $isPjtLingkungan,
            'is_menunggu_pjt'       => $isMenungguPjt,
            'is_menunggu_katim'     => $isMenungguKatim,
        ];
    }

    /**
     * Review & Persetujuan / Permintaan Revisi Tarif & Parameter Lingkungan oleh Ketua Tim OPTI
     * Route: POST /order/@id/biaya-lingkungan/review
     */
    public function reviewBiayaLingkunganPost($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }
        $aksi = strtolower(trim((string)($f3->get('POST.aksi') ?? '')));
        $catatan = trim((string)($f3->get('POST.catatan_revisi') ?? ''));
        $isPjtAction = in_array($aksi, ['teruskan_katim', 'revisi_pjt'], true);
        $isKatimForOrder = $this->isKetuaTimForOrder($order) || $this->isSuperadmin();
        $isPjtForOrder = $this->isPjtForOrder($order) || $this->isSuperadmin();

        if ($isPjtAction && !$isPjtForOrder) {
            $this->setFlashError("Akses Ditolak: Review & penerusan parameter ke Ketua Tim hanya dapat dilakukan oleh PJT Lingkungan.");
            $f3->reroute("/order/{$id}");
            return;
        }
        if (!$isPjtAction && !$isKatimForOrder) {
            $this->setFlashError("Akses Ditolak: Keputusan akhir persetujuan (ACC) tarif & parameter hanya dapat dilakukan oleh Ketua Tim OPTI Lingkungan.");
            $f3->reroute("/order/{$id}");
            return;
        }
        if (strtolower(trim((string)($order['jenis_layanan_opti'] ?? ''))) !== 'lingkungan') {
            $this->setFlashError("Akses Ditolak: Endpoint review tarif hanya berlaku untuk layanan OPTI Lingkungan.");
            $f3->reroute("/order/{$id}");
            return;
        }
        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }
        if ($this->isOrderDealOrSelesai($order) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError("Akses Ditolak: Order sudah DEAL atau selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $userId = (int)$this->getUserId();
        $userNama = $_SESSION['nama_lengkap'] ?? ($isPjtAction ? 'PJT Lingkungan' : 'Ketua Tim OPTI');
        $ordLabel = \NotificationService::formatOrderLabel($order, $id);
        $stBiayaNow = strtolower(trim((string)($order['status_proposal_biaya'] ?? '')));

        if ($aksi === 'teruskan_katim') {
            $kalkItemsCheck = $orderModel->getKalkulasiLingkungan($id);
            if (empty($kalkItemsCheck) || (float)($order['estimasi_biaya'] ?? 0) <= 0) {
                $this->setFlashError("Gagal: Rincian parameter dan tarif pengujian Lingkungan (lebih dari Rp 0) wajib terisi sebelum diteruskan ke Ketua Tim.");
                $f3->reroute("/order/{$id}");
                return;
            }
            if ($stBiayaNow !== 'menunggu_pjt') {
                $this->setFlashError("Gagal: Status saat ini bukan Menunggu Review PJT Lingkungan.");
                $f3->reroute("/order/{$id}");
                return;
            }
        } elseif ($aksi === 'revisi_pjt') {
            if ($stBiayaNow !== 'menunggu_pjt') {
                $this->setFlashError("Gagal: Permintaan revisi PJT hanya dapat dilakukan saat status Menunggu Review PJT.");
                $f3->reroute("/order/{$id}");
                return;
            }
        } elseif ($aksi === 'setujui') {
            $kalkItemsCheck = $orderModel->getKalkulasiLingkungan($id);
            if (empty($kalkItemsCheck) || (float)($order['estimasi_biaya'] ?? 0) <= 0) {
                $this->setFlashError("Gagal: Rincian parameter dan tarif pengujian Lingkungan (lebih dari Rp 0) wajib diisi sebelum disetujui.");
                $f3->reroute("/order/{$id}");
                return;
            }
            $allowedApproveStates = self::ENABLE_PJT_LINGKUNGAN_STEP
                ? ['menunggu_approval', 'siap_penawaran', 'disetujui']
                : ['menunggu_approval', 'menunggu_pjt', 'siap_penawaran', 'disetujui'];
            $isKatimPicLing = ($userId > 0 && ($userId === (int)($order['pic_proposal_id'] ?? 0) || $userId === (int)($order['pic_proposal_cadangan_id'] ?? 0)));
            if (!in_array($stBiayaNow, $allowedApproveStates, true) && !( !self::ENABLE_PJT_LINGKUNGAN_STEP && $isKatimPicLing )) {
                $this->setFlashError("Gagal: Kalkulasi tarif belum diajukan ke Ketua Tim (status saat ini bukan Menunggu Persetujuan Ketua Tim).");
                $f3->reroute("/order/{$id}");
                return;
            }
        }

        try {
            $colCheck = $this->db->exec("SHOW COLUMNS FROM order_layanan LIKE 'catatan_revisi_biaya'");
            if (empty($colCheck)) {
                $this->db->exec("ALTER TABLE order_layanan ADD COLUMN catatan_revisi_biaya TEXT NULL AFTER status_proposal_biaya");
            }
            $stCol = $this->db->exec("SHOW COLUMNS FROM order_layanan LIKE 'status_proposal_biaya'");
            if (!empty($stCol[0]['Type']) && stripos($stCol[0]['Type'], 'enum(') === 0 && stripos($stCol[0]['Type'], 'perlu_revisi') === false) {
                $this->db->exec("ALTER TABLE order_layanan MODIFY COLUMN status_proposal_biaya VARCHAR(50) NULL DEFAULT 'draft'");
            }
        } catch (\Throwable $eCol) {}

        if ($aksi === 'teruskan_katim') {
            $this->db->exec(
                "UPDATE order_layanan SET status_proposal_biaya = 'menunggu_approval', catatan_revisi_biaya = NULL WHERE id = ?",
                [1 => $id]
            );
            $this->logActivity($id, 'kalkulasi_lingkungan', 'ajukan_kalkulasi', "PJT Lingkungan selesai mereview dan meneruskan tarif & parameter ke Ketua Tim OPTI Lingkungan untuk ACC");

            try {
                $ptLing = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'ketua_tim',
                    'target_layanan' => 'lingkungan',
                    'judul'          => 'Persetujuan Akhir Tarif Lingkungan',
                    'pesan'          => "PJT Lingkungan telah mereview tarif {$ordLabel} ({$ptLing}). Menunggu ACC Ketua Tim.",
                    'tipe'           => 'primary',
                    'icon'           => 'bi-shield-check',
                    'link_url'       => "/order/{$id}",
                    'created_by'     => $userId,
                    'created_by_name'=> $userNama,
                ]);
            } catch (\Throwable $eNotif) {}

            $this->setFlashSuccess("Rincian parameter & tarif berhasil diteruskan ke <strong>Ketua Tim OPTI Lingkungan</strong> untuk persetujuan akhir (ACC).");
        } elseif ($aksi === 'revisi_pjt') {
            if ($catatan === '') {
                $catatan = 'Mohon periksa dan perbaiki kembali rincian parameter & tarif pengujian sesuai catatan PJT Lingkungan.';
            }
            $this->db->exec(
                "UPDATE order_layanan SET status_proposal_biaya = 'perlu_revisi', catatan_revisi_biaya = ? WHERE id = ?",
                [1 => $catatan, 2 => $id]
            );
            $this->logActivity($id, 'kalkulasi_lingkungan', 'revisi_pjt', "PJT Lingkungan meminta revisi parameter & tarif ke PIC: {$catatan}");

            try {
                $picIds = array_unique(array_filter([
                    (int)($order['pic_proposal_id'] ?? 0),
                    (int)($order['pic_proposal_cadangan_id'] ?? 0),
                ]));
                foreach ($picIds as $picIdTarget) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => $picIdTarget,
                        'target_layanan' => 'lingkungan',
                        'judul'          => 'Revisi Parameter dari PJT',
                        'pesan'          => "PJT Lingkungan meminta revisi {$ordLabel}: {$catatan}",
                        'tipe'           => 'warning',
                        'icon'           => 'bi-exclamation-triangle-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $userNama,
                    ]);
                }
            } catch (\Throwable $eNotif) {}

            $this->setFlashSuccess("Permintaan revisi dari PJT Lingkungan berhasil dikirim kembali ke <strong>PIC Pengujian</strong>.");
        } elseif ($aksi === 'setujui') {
            $this->db->exec(
                "UPDATE order_layanan SET status_proposal_biaya = 'siap_penawaran', catatan_revisi_biaya = NULL WHERE id = ?",
                [1 => $id]
            );
            StageAudit::recordDisetujui($this->db, $id, 4, $userId, $userNama, 'Ketua Tim OPTI');
            $this->logActivity($id, 'kalkulasi_lingkungan', 'setujui_kalkulasi', "Menyetujui tarif & parameter pengujian (Siap Penawaran)");

            try {
                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'ketua_tim_mitra',
                    'target_layanan' => 'semua',
                    'judul'          => 'Siap Buat Penawaran',
                    'pesan'          => "Tarif {$ordLabel} disetujui. Silakan buat surat penawaran.",
                    'tipe'           => 'success',
                    'icon'           => 'bi-check-circle-fill',
                    'link_url'       => "/order/{$id}",
                    'created_by'     => $userId,
                    'created_by_name'=> $userNama,
                ]);
            } catch (\Throwable $eNotif) {}

            $this->setFlashSuccess("Tarif & parameter disetujui! Status berubah menjadi <strong>Siap Penawaran</strong>.");
        } elseif ($aksi === 'revisi') {
            if ($catatan === '') {
                $catatan = 'Mohon periksa dan sesuaikan kembali rincian tarif & parameter pengujian.';
            }
            $this->db->exec(
                "UPDATE order_layanan SET status_proposal_biaya = 'perlu_revisi', catatan_revisi_biaya = ? WHERE id = ?",
                [1 => $catatan, 2 => $id]
            );
            $this->logActivity($id, 'kalkulasi_lingkungan', 'revisi_kalkulasi', "Meminta revisi tarif & parameter: {$catatan}");

            try {
                $picIds = array_unique(array_filter([
                    (int)($order['pic_proposal_id'] ?? 0),
                    (int)($order['pic_proposal_cadangan_id'] ?? 0),
                ]));
                foreach ($picIds as $picIdTarget) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => $picIdTarget,
                        'target_layanan' => 'lingkungan',
                        'judul'          => 'Revisi Tarif Lingkungan',
                        'pesan'          => "Tarif {$ordLabel} perlu direvisi: {$catatan}",
                        'tipe'           => 'warning',
                        'icon'           => 'bi-exclamation-triangle-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $userNama,
                    ]);
                }
                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'pjt_lingkungan',
                    'target_layanan' => 'lingkungan',
                    'judul'          => 'Revisi Tarif Lingkungan',
                    'pesan'          => "Tarif {$ordLabel} perlu direvisi: {$catatan}",
                    'tipe'           => 'warning',
                    'icon'           => 'bi-exclamation-triangle-fill',
                    'link_url'       => "/order/{$id}",
                    'created_by'     => $userId,
                    'created_by_name'=> $userNama,
                ]);
            } catch (\Throwable $eNotif) {}

            $this->setFlashSuccess("Permintaan revisi tarif & parameter telah dikirim ke PIC / PJT Lingkungan.");
        } else {
            $this->setFlashError("Aksi review tidak valid.");
        }

        $f3->reroute("/order/{$id}");
    }

    /**
     * Menampilkan form Kalkulator Pengujian Multi-Metode (Divisi Lingkungan)
     * Route: GET /order/@id/biaya-lingkungan
     */
    public function biayaLingkungan($f3, $params) {
        $this->requireAuth();

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        // Tahap 4 OPTI Lingkungan kini disamakan dengan Proposal Teknis
        $f3->reroute("/order/{$id}/proposal");
        return;

        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }

        // Prasyarat Wajib: Kaji Kelayakan Teknis (Tahap 3) harus sudah selesai dan disetujui (dapat dilaksanakan)
        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanSelesai = (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') || (($order['status_tinjauan'] ?? '') === 'layak');
        if (!$tinjauanSelesai) {
            $this->setFlashError("Akses Ditolak: Kaji Ulang Kelayakan Teknis (Tahap 3) wajib diisi dan dinyatakan 'Dapat Dilaksanakan' terlebih dahulu sebelum mengelola tarif dan parameter.");
            $f3->reroute("/order/{$id}");
            return;
        }

        // Tandai otomatis notifikasi lonceng terkait order ini sebagai sudah dibaca saat membuka form kalkulasi lingkungan
        NotificationService::markOrderAsRead($this->db, $id, (int)$this->getUserId(), $this->getUserRole(), $this->getUserLayanan());

        $kalkulasiItems = $orderModel->getKalkulasiLingkungan($id);
        $daftarMetode = $this->db->exec("
            SELECT m.*, k.nama_kategori,
                   CASE 
                       WHEN m.kategori_id IN (5, 6, 7) THEN 1
                       WHEN m.kategori_id IN (3, 4) THEN 2
                       ELSE 3
                   END AS prioritas_layanan
            FROM metode_uji m 
            LEFT JOIN kategori_pengujian k ON k.id = m.kategori_id 
            WHERE m.status = 'aktif' 
            ORDER BY prioritas_layanan ASC, m.kategori_id ASC, m.id ASC
        ");
        $daftarLabEksternal = $this->db->exec("SELECT * FROM pengujian_eksternal WHERE status = 'aktif' ORDER BY nama_lembaga ASC");

        $lingAccess = $this->resolveLingkunganAccess($order, $kalkulasiItems);
        $canEdit = $lingAccess['can_edit'];
        $lockMessage = $lingAccess['lock_message'];

        $daftarPic = OrderLayanan::getPICSpesialisasiList($this->db, 'lingkungan');
        $f3->set('daftar_pic', $daftarPic);
        $f3->set('order', $order);
        $f3->set('kalkulasi_items', $kalkulasiItems);
        $f3->set('daftar_metode', $daftarMetode);
        $f3->set('daftar_lab_eksternal', $daftarLabEksternal);
        $f3->set('can_edit', $canEdit);
        $f3->set('lock_message', $lockMessage);

        // Audit Waktu & Petugas: Catat waktu pertama kali halaman kelola tarif dibuka (First Time Only)
        $currentUserId = (int)$this->getUserId();
        $currentUserNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Tim Pelaksana');
        $isPic = ($currentUserId > 0 && ($currentUserId === (int)($order['pic_proposal_id'] ?? 0) || $currentUserId === (int)($order['pic_proposal_cadangan_id'] ?? 0)));
        $roleLabel = ($this->isKetuaTim() ? 'Ketua Tim OPTI' : ($isPic ? 'PIC Teknis' : 'Tim Pelaksana'));
        StageAudit::recordDibaca($this->db, $id, 4, $currentUserId, $currentUserNama, $roleLabel);
        try {
            $hasLogged = $this->db->exec(
                "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND aksi = 'melihat_tahap_4' LIMIT 1",
                [1 => $id, 2 => $currentUserId]
            );
            if (empty($hasLogged)) {
                $this->logActivity($id, 'kalkulasi_lingkungan', 'melihat_tahap_4', 'Melihat formulir tarif & parameter');
            }
        } catch (\Exception $e) {}

        $this->render('order/form_biaya_lingkungan.html', "Kalkulasi Biaya Pengujian Lingkungan", 'order');
    }

    /**
     * Memproses simpan kalkulasi multi-metode lingkungan
     * Route: POST /order/@id/biaya-lingkungan
     */
    public function biayaLingkunganPost($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        if (($order['jenis_layanan_opti'] ?? '') !== 'lingkungan') {
            $this->setFlashError("Akses Ditolak: Kalkulasi tarif dan parameter pengujian hanya berlaku untuk order OPTI Lingkungan.");
            $f3->reroute("/order/{$id}");
            return;
        }

        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }

        if ($this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError("Akses Ditolak: Tim Mitra tidak memiliki wewenang untuk menyusun atau mengubah tarif dan parameter pengujian laboratorium.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $existingKalkulasi = $orderModel->getKalkulasiLingkungan($id);
        $lingAccess = $this->resolveLingkunganAccess($order, $existingKalkulasi);
        if ($lingAccess['is_tim_kerja_non_pic']) {
            $this->setFlashError("Akses Ditolak: Anda bukan PIC yang ditugaskan untuk menyusun kalkulasi tarif order ini.");
            $f3->reroute("/order/{$id}");
            return;
        }
        if (!$lingAccess['has_role_access']) {
            $this->setFlashError("Akses Ditolak: Perhitungan rincian pengujian merupakan wewenang PIC yang ditunjuk atau PJT Lingkungan.");
            $f3->reroute("/order/{$id}");
            return;
        }
        if (!$lingAccess['can_edit'] && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError("Gagal: " . ($lingAccess['lock_message'] ?: "Fitur edit data sedang terkunci."));
            $f3->reroute("/order/{$id}");
            return;
        }

        // Prasyarat Wajib: Kaji Kelayakan Teknis (Tahap 3) harus sudah selesai dan disetujui
        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanSelesai = (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') || (($order['status_tinjauan'] ?? '') === 'layak');
        if (!$tinjauanSelesai) {
            $this->setFlashError("Gagal: Kaji Ulang Kelayakan Teknis (Tahap 3) belum diselesaikan atau dinyatakan dapat dilaksanakan.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $post = $f3->get('POST');
        $userId = $this->getUserId() ?? 1;

        $diskon = (float)($post['diskon_penawaran'] ?? 0.0);
        if ($diskon < 0) {
            $this->setFlashError("Gagal: Diskon penawaran tidak boleh bernilai negatif.");
            $f3->reroute("/order/{$id}");
            return;
        }
        $tglSampel = !empty($post['tanggal_terima_sampel']) ? $post['tanggal_terima_sampel'] : null;
        $spmLayanan = !empty($post['spm_layanan']) ? trim($post['spm_layanan']) : null;
        $spmDurasiNilai = isset($post['spm_durasi_nilai']) && $post['spm_durasi_nilai'] !== '' ? (int)$post['spm_durasi_nilai'] : null;
        $spmDurasiSatuan = !empty($post['spm_durasi_satuan']) ? trim($post['spm_durasi_satuan']) : null;
        $spmTriggerTipe = !empty($post['spm_trigger_tipe']) ? trim($post['spm_trigger_tipe']) : null;
        $picProposalId = isset($post['pic_proposal_id']) && $post['pic_proposal_id'] !== '' ? (int)$post['pic_proposal_id'] : null;

        // Parse list item dari form
        $items = [];
        if (!empty($post['items']) && is_array($post['items'])) {
            foreach ($post['items'] as $item) {
                if (!empty($item['nama_pengujian'])) {
                    $items[] = [
                        'sub_layanan'      => $item['sub_layanan'] ?? 'uji_laboratorium',
                        'metode_uji_id'    => !empty($item['metode_uji_id']) ? (int)$item['metode_uji_id'] : null,
                        'nama_pengujian'   => trim($item['nama_pengujian']),
                        'standar_rujukan'  => trim($item['standar_rujukan'] ?? ''),
                        'tarif_per_sampel' => (float)($item['tarif_per_sampel'] ?? 0),
                        'jumlah_sampel'    => max(1, (int)($item['jumlah_sampel'] ?? 1)),
                        'durasi_nilai'     => (isset($item['durasi_nilai']) && $item['durasi_nilai'] !== '' && $item['durasi_nilai'] !== null) ? max(1, (int)$item['durasi_nilai']) : null,
                        'durasi_satuan'    => !empty($item['durasi_satuan']) ? trim($item['durasi_satuan']) : 'Hari',
                        'durasi_bulan'     => max(1, (int)($item['durasi_bulan'] ?? 1)),
                        'is_subkontrak'    => !empty($item['is_subkontrak']) ? 1 : 0,
                        'lab_eksternal_id' => !empty($item['lab_eksternal_id']) ? (int)$item['lab_eksternal_id'] : null
                    ];
                }
            }
        }

        try {
            $orderModel = new OrderLayanan($this->db);
            $orderBefore = $orderModel->getDetail($id);

            $actionBtn = $post['action_btn'] ?? 'save_draft';
            $stBefore = strtolower(trim((string)($orderBefore['status_proposal_biaya'] ?? '')));
            $isAlreadyApproved = in_array($stBefore, ['siap_penawaran', 'disetujui'], true);
            $isDraft = in_array($actionBtn, ['save_draft', 'draft'], true);
            $canApproveLingkungan = $this->isKetuaTimForOrder($orderBefore) || $this->isSuperadmin();
            $isPjtActor = $this->isPjtForOrder($orderBefore);
            $isSuperadminActor = $this->isSuperadmin();

            $usePjtStepPost = self::ENABLE_PJT_LINGKUNGAN_STEP;

            // Alur OPTI Lingkungan:
            // - Mode 2 tahap ($usePjtStepPost = false):
            //   * PIC (non-Katim / non-Superadmin): submit non-draft -> 'kirim_katim' (menunggu_approval)
            //   * Ketua Tim OPTI Lingkungan (termasuk saat merangkap PIC) & Superadmin: boleh langsung 'siap_penawaran' (ACC)
            // - Mode 3 tahap ($usePjtStepPost = true):
            //   * PIC -> 'kirim_pjt' (menunggu_pjt) -> PJT -> 'kirim_katim' (menunggu_approval) -> Katim ACC
            if (!$isDraft && !$isAlreadyApproved) {
                if ($usePjtStepPost) {
                    if ($stBefore === 'menunggu_pjt') {
                        if (!$isSuperadminActor) {
                            $actionBtn = 'kirim_katim';
                        }
                    } else {
                        if (!$isSuperadminActor) {
                            $actionBtn = 'kirim_pjt';
                        }
                    }
                } else {
                    if (!$canApproveLingkungan) {
                        $actionBtn = 'kirim_katim';
                    } elseif ($actionBtn === 'kirim_pjt') {
                        $actionBtn = 'siap_penawaran';
                    }
                }
            }

            // Validasi item & total tarif > 0 saat mengajukan atau menyetujui (bukan draf)
            if (!$isDraft) {
                $totalBrutoCheck = 0.0;
                foreach ($items as $itChk) {
                    $tarifChk = max(0.0, (float)($itChk['tarif_per_sampel'] ?? 0));
                    $jmlChk   = max(1, (int)($itChk['jumlah_sampel'] ?? 1));
                    $blnChk   = max(1, (int)($itChk['durasi_bulan'] ?? 1));
                    $subL     = (string)($itChk['sub_layanan'] ?? '');
                    $totalBrutoCheck += ($subL === 'pendampingan') ? ($tarifChk * $jmlChk * $blnChk) : ($tarifChk * $jmlChk);
                }
                $totalNettoCheck = max(0.0, $totalBrutoCheck - $diskon);
                if (empty($items) || $totalNettoCheck <= 0) {
                    $this->setFlashError("Gagal: Minimal satu parameter pengujian dengan total tarif lebih dari Rp 0 wajib diisi sebelum mengajukan atau menyetujui kalkulasi.");
                    $f3->reroute("/order/{$id}");
                    return;
                }
            }

            $canDirectApprove = $usePjtStepPost ? $isSuperadminActor : $canApproveLingkungan;
            $isWillBeApproved = !$isDraft && ($isAlreadyApproved || ($canDirectApprove && in_array($actionBtn, ['siap_penawaran', 'update_biaya'], true)));
            $statusToSave = 'draft_disimpan';
            if ($isDraft) {
                $statusToSave = ($usePjtStepPost && $stBefore === 'menunggu_pjt') ? 'menunggu_pjt' : 'draft_disimpan';
            } elseif ($usePjtStepPost && $actionBtn === 'kirim_pjt' && !$isAlreadyApproved) {
                $statusToSave = 'menunggu_pjt';
            } elseif ($actionBtn === 'kirim_katim' && !$isAlreadyApproved) {
                $statusToSave = 'menunggu_approval';
            } elseif ($isWillBeApproved) {
                $statusToSave = $isAlreadyApproved ? $orderBefore['status_proposal_biaya'] : 'siap_penawaran';
            }

            $judulKegiatan = isset($post['judul_kegiatan']) ? trim($post['judul_kegiatan']) : null;
            $hasil = $orderModel->simpanKalkulasiLingkungan(
                $id, $items, $diskon, $tglSampel, $userId,
                $spmLayanan, $spmDurasiNilai, $spmDurasiSatuan, $spmTriggerTipe,
                $statusToSave,
                $judulKegiatan
            );
            if (!empty($judulKegiatan)) {
                try {
                    $this->db->exec(
                        "UPDATE tb_surat_penawaran SET perihal = CONCAT('Penawaran Layanan Jasa OPTI - ', ?) WHERE order_id = ? AND (status_respon_klien IS NULL OR status_respon_klien = 'draft')",
                        [1 => $judulKegiatan, 2 => $id]
                    );
                } catch (\Exception $eSp) {}
            }

            // Simpan / Perbarui Penunjukan PIC Pengujian / Ketua Tim Pelaksana Lingkungan (Tahap 4) — hanya wewenang Ketua Tim / Superadmin
            if ($canApproveLingkungan && isset($post['pic_proposal_id'])) {
                $newPicId = !empty($post['pic_proposal_id']) ? (int)$post['pic_proposal_id'] : null;
                $oldPicId = !empty($orderBefore['pic_proposal_id']) ? (int)$orderBefore['pic_proposal_id'] : null;
                if ($newPicId !== $oldPicId) {
                    $this->db->exec("UPDATE order_layanan SET pic_proposal_id = ? WHERE id = ?", [$newPicId, $id]);
                    if (!empty($newPicId) && !$isDraft) {
                        try {
                            $uPic = $this->db->exec("SELECT nama_user FROM tb_arsipuser WHERE id_user = ?", [1 => $newPicId]);
                            $picNama = !empty($uPic) ? $uPic[0]['nama_user'] : 'PIC';
                            $this->logActivity($id, 'kalkulasi_lingkungan', 'tunjuk_pic_lingkungan', "Menetapkan PIC Pengujian & Lab Lingkungan: {$picNama}");
                            $ordLblLing = \NotificationService::formatOrderLabel($orderBefore, $id);
                            $ptLing = !empty($orderBefore['nama_perusahaan']) ? $orderBefore['nama_perusahaan'] : 'Klien';
                            $actorLing = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Ketua Tim OPTI');
                            \NotificationService::send($this->db, [
                                'order_id'       => $id,
                                'target_role'    => 'tim_kerja',
                                'target_user_id' => $newPicId,
                                'target_layanan' => 'lingkungan',
                                'judul'          => 'Tugas Kalkulasi Tarif',
                                'pesan'          => "Anda ditunjuk untuk order {$ordLblLing} ({$ptLing}).",
                                'tipe'           => 'primary',
                                'icon'           => 'bi-person-check-fill',
                                'link_url'       => "/order/{$id}",
                                'created_by'     => $userId,
                                'created_by_name'=> $actorLing
                            ]);
                        } catch (\Exception $eNotifPic) {}
                    }
                }
            }
            $order = $orderModel->getDetail($id);

            if ($isDraft) {
                if ($stBefore === 'menunggu_pjt') {
                    $this->logActivity($id, 'kalkulasi_lingkungan', 'simpan_koreksi_pjt', 'PJT Lingkungan menyimpan perubahan koreksi parameter & tarif (Total: Rp ' . number_format($hasil['total_netto'], 0, ',', '.') . ')');
                    $this->setFlashSuccess(
                        "Perubahan koreksi PJT berhasil disimpan (Total: Rp " . number_format($hasil['total_netto'], 0, ',', '.') . "). Klik <strong>Teruskan ke Ketua Tim</strong> jika sudah siap diajukan untuk ACC."
                    );
                } else {
                    $this->logActivity($id, 'kalkulasi_lingkungan', 'simpan_draft_kalkulasi', 'Menyimpan draf parameter dan tarif pengujian laboratorium lingkungan (Total: Rp ' . number_format($hasil['total_netto'], 0, ',', '.') . ')');
                    $this->setFlashSuccess(
                        "Draf kalkulasi parameter dan tarif pengujian berhasil disimpan (Status: <strong>Draft Disimpan</strong>, Total: Rp " . number_format($hasil['total_netto'], 0, ',', '.') . "). Anda dapat melanjutkannya kembali nanti."
                    );
                }
                $f3->reroute("/order/{$id}");
                return;
            }

            // Audit Waktu & Petugas: Catat waktu proses / simpan kalkulasi multi-metode (First time only) jika diajukan atau disetujui
            $currentUserNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Tim Pelaksana');
            $isPic = ((int)$userId > 0 && ((int)$userId === (int)($order['pic_proposal_id'] ?? 0) || (int)$userId === (int)($order['pic_proposal_cadangan_id'] ?? 0)));
            $roleLabel = ($this->isKetuaTim() ? 'Ketua Tim OPTI' : ($isPjtActor ? 'PJT Lingkungan' : ($isPic ? 'PIC Teknis' : 'Tim Pelaksana')));
            StageAudit::recordKirim(
                $this->db,
                $id,
                4,
                'Parameter Uji & Rincian Tarif Penawaran',
                $userId,
                $currentUserNama,
                $roleLabel,
                null,
                'Parameter & Tarif Disusun'
            );

            // Kirim notifikasi ke PJT / Ka Tim / Tim Mitra
            try {
                $ordLblKalk = \NotificationService::formatOrderLabel($order, $id);
                $ptKalk = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                if ($actionBtn === 'kirim_pjt' && !$isAlreadyApproved) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'pjt_lingkungan',
                        'target_layanan' => 'lingkungan',
                        'judul'          => 'Review Parameter & Tarif (PJT)',
                        'pesan'          => "PIC telah menyusun parameter & tarif {$ordLblKalk} ({$ptKalk}). Silakan diperiksa / diedit oleh PJT Lingkungan.",
                        'tipe'           => 'primary',
                        'icon'           => 'bi-clipboard2-check',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $currentUserNama
                    ]);
                } elseif ($actionBtn === 'kirim_katim' && !$isAlreadyApproved) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim',
                        'target_layanan' => 'lingkungan',
                        'judul'          => 'Persetujuan Akhir Tarif Lingkungan',
                        'pesan'          => "PJT Lingkungan telah mereview tarif {$ordLblKalk} ({$ptKalk}). Menunggu ACC Ketua Tim.",
                        'tipe'           => 'primary',
                        'icon'           => 'bi-shield-check',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $currentUserNama
                    ]);
                } elseif ($isWillBeApproved) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim_mitra',
                        'target_layanan' => 'semua',
                        'judul'          => 'Siap Buat Penawaran',
                        'pesan'          => "Tarif {$ordLblKalk} ({$ptKalk}) disetujui (Rp " . number_format($hasil['total_netto'], 0, ',', '.') . "). Silakan buat penawaran.",
                        'tipe'           => 'success',
                        'icon'           => 'bi-cash-stack',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $currentUserNama
                    ]);
                }
            } catch (\Exception $eNotif) {}

            if ($actionBtn === 'kirim_pjt' && !$isAlreadyApproved) {
                $this->db->exec("UPDATE order_layanan SET status_proposal_biaya = 'menunggu_pjt', catatan_revisi_biaya = NULL WHERE id = ?", array(1 => $id));
                $this->logActivity($id, 'kalkulasi_lingkungan', 'ajukan_ke_pjt', 'PIC mengajukan parameter & tarif lab lingkungan ke PJT Lingkungan (Rp ' . number_format($hasil['total_netto'], 0, ',', '.') . ')');
                $this->setFlashSuccess("Parameter & tarif berhasil disimpan dan <strong>diajukan ke PJT Lingkungan</strong> untuk diperiksa.");
            } elseif ($actionBtn === 'kirim_katim' && !$isAlreadyApproved) {
                $this->db->exec("UPDATE order_layanan SET status_proposal_biaya = 'menunggu_approval', catatan_revisi_biaya = NULL WHERE id = ?", array(1 => $id));
                $this->logActivity($id, 'kalkulasi_lingkungan', 'ajukan_kalkulasi', 'PJT Lingkungan meneruskan tarif lab lingkungan ke Ka. Tim untuk ACC (Rp ' . number_format($hasil['total_netto'], 0, ',', '.') . ')');
                $this->setFlashSuccess("Kalkulasi biaya berhasil disimpan &amp; <strong>diajukan ke Ketua Tim OPTI Lingkungan</strong> untuk persetujuan akhir (ACC).");
            } elseif ($isWillBeApproved) {
                $this->db->exec("UPDATE order_layanan SET status_proposal_biaya = 'siap_penawaran' WHERE id = ?", array(1 => $id));
                
                // Audit Persetujuan jika langsung siap penawaran / dilakukan Ka Tim
                if (!$isAlreadyApproved) {
                    StageAudit::recordDisetujui(
                        $this->db,
                        $id,
                        4,
                        $userId,
                        $currentUserNama,
                        'Ketua Tim OPTI'
                    );
                }

                $this->logActivity($id, 'kalkulasi_lingkungan', 'simpan_kalkulasi', 'Tarif lab lingkungan Rp ' . number_format($hasil['total_netto'], 0, ',', '.') . ($isAlreadyApproved ? ' (Perubahan Disimpan)' : ' (Siap Penawaran)'));

                $this->setFlashSuccess(
                    "Kalkulasi parameter dan tarif pengujian berhasil disimpan! Status: <strong>Siap Penawaran</strong> (Total Netto: Rp " . number_format($hasil['total_netto'], 0, ',', '.') . "). Tim Mitra kini dapat menerbitkan Surat Penawaran Resmi."
                );
            } else {
                $this->db->exec("UPDATE order_layanan SET status_proposal_biaya = 'draft_disimpan' WHERE id = ?", array(1 => $id));
                $this->logActivity($id, 'kalkulasi_lingkungan', 'simpan_kalkulasi', 'Draf tarif lab lingkungan Rp ' . number_format($hasil['total_netto'], 0, ',', '.'));
                $this->setFlashSuccess(
                    "Draf kalkulasi biaya pengujian lingkungan berhasil disimpan (Total: <strong>Rp " . number_format($hasil['total_netto'], 0, ',', '.') . "</strong>)."
                );
            }
            $f3->reroute("/order/{$id}");
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyimpan kalkulasi pengujian: ' . $e->getMessage());
            $f3->reroute("/order/{$id}");
        }
    }

    /**
     * Menyetujui order layanan dan menerbitkan PO otomatis
     * Route: POST /order/@id/approve
     * TODO: Konfirmasi ke user asli apakah approver juga boleh reject dengan catatan revisi (bukan cuma ya/tidak).
     */
    public function approve($f3, $params) {
        $this->requirePermission('po:approve', '/order');

        $id = (int)($params['id'] ?? 0);
        $syaratApprove = $this->syaratPoTerpenuhi($id);
        if (!$syaratApprove['ok'] && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Akses Ditolak: Penerbitan PO tidak dapat melewati tahapan Penawaran DEAL, Pembayaran Lunas, dan Aktivasi SPM.');
            $f3->reroute($id > 0 ? "/order/{$id}" : '/order');
            return;
        }
        $nomorPo = trim($f3->get('POST.nomor_po') ?? '');
        $biaya   = (float)($f3->get('POST.biaya') ?? 0);

        $picProposalId = !empty($f3->get('POST.pic_proposal_id')) ? (int)$f3->get('POST.pic_proposal_id') : 0;
        $sdmTersedia   = !empty($f3->get('POST.sdm_tersedia')) ? 1 : 0;
        $alatTersedia  = (!empty($f3->get('POST.peralatan_tersedia')) || !empty($f3->get('POST.alat_tersedia'))) ? 1 : 0;
        $bahanTersedia = (!empty($f3->get('POST.bahan_tersedia')) || !empty($f3->get('POST.bahan_kimia_tersedia'))) ? 1 : 0;
        $metodeTersedia= (!empty($f3->get('POST.metode_tersedia')) || !empty($f3->get('POST.metode_uji_tersedia'))) ? 1 : 0;
        $sdmCatatan    = trim($f3->get('POST.sdm_catatan') ?? '');

        try {
            // Update PIC Pelaksana jika dipilih
            if ($picProposalId > 0) {
                $this->db->exec("UPDATE order_layanan SET pic_proposal_id = ? WHERE id = ?", [1 => $picProposalId, 2 => $id]);
            }

            // Simpan / Update Checklist SOP Audit Balai
            $chkTinjauan = $this->db->exec("SELECT id FROM opti_tinjauan_kelayakan WHERE order_id = ?", [1 => $id]);
            if (!empty($chkTinjauan)) {
                $this->db->exec(
                    "UPDATE opti_tinjauan_kelayakan 
                     SET sdm_tersedia = ?, peralatan_tersedia = ?, bahan_tersedia = ?, metode_tersedia = ?, sdm_catatan = ? 
                     WHERE order_id = ?",
                    [1 => $sdmTersedia, 2 => $alatTersedia, 3 => $bahanTersedia, 4 => $metodeTersedia, 5 => $sdmCatatan, 6 => $id]
                );
            } else {
                $this->db->exec(
                    "INSERT INTO opti_tinjauan_kelayakan 
                     (order_id, sdm_tersedia, peralatan_tersedia, bahan_tersedia, metode_tersedia, sdm_catatan, keputusan, ditinjau_oleh, tanggal_tinjauan) 
                     VALUES (?, ?, ?, ?, ?, ?, 'dapat_dilaksanakan', ?, NOW())",
                    [1 => $id, 2 => $sdmTersedia, 3 => $alatTersedia, 4 => $bahanTersedia, 5 => $metodeTersedia, 6 => $sdmCatatan, 7 => $this->getUserId() ?? 1]
                );
            }

            $orderModel = new OrderLayanan($this->db);
            $hasil = $orderModel->approve($id, $nomorPo, $biaya);
            $order = $orderModel->getDetail($id);

            // Kirim notifikasi ke Tim Kerja (PIC) & Ka Tim
            try {
                $targetPicId = !empty($order['pic_proposal_id']) ? (int)$order['pic_proposal_id'] : (!empty($order['ketua_pelaksana_id']) ? (int)$order['ketua_pelaksana_id'] : null);
                if (!empty($targetPicId)) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'po_id'          => $hasil['po_id'] ?? null,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => $targetPicId,
                        'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                        'judul'          => 'PO Aktif - Mulai Pengujian',
                        'pesan'          => "PO #{$hasil['nomor_po']} (Order #{$order['nomor_order']}) aktif. Pengujian dapat dimulai.",
                        'tipe'           => 'success',
                        'icon'           => 'bi-gear-wide-connected',
                        'link_url'       => (!empty($hasil['po_id']) ? "/po/{$hasil['po_id']}" : "/po"),
                        'created_by'     => $this->getUserId() ?? 1,
                        'created_by_name'=> $_SESSION['nama_lengkap'] ?? 'Pimpinan Balai'
                    ]);
                }
            } catch (\Exception $eNotif) {}

            $this->logActivity($id, 'po', 'terbitkan_po', "Terbitkan PO #{$hasil['nomor_po']} (Rp " . number_format($biaya, 0, ',', '.') . ")");

            $this->setFlashSuccess(
                "Order #{$id} disetujui! Dokumen PO berhasil diterbitkan dengan Nomor: <strong>{$hasil['nomor_po']}</strong>."
            );
            $f3->reroute('/order');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyetujui order: ' . $e->getMessage());
            $f3->reroute('/order');
        }
    }

    /**
     * Menolak order layanan
     * Route: POST /order/@id/tolak
     * TODO: Konfirmasi ke user asli apakah approver juga boleh reject dengan catatan revisi (bukan cuma ya/tidak).
     */
    public function tolak($f3, $params) {
        $this->requirePermission('po:approve', '/order');

        $id = (int)($params['id'] ?? 0);

        try {
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail($id);
            if (!$order) {
                throw new \Exception("Order Layanan #{$id} tidak ditemukan.");
            }
            if ($this->isOrderDealOrSelesai($order) || $orderModel->isTahapSpmReached($id)) {
                throw new \Exception("Order sudah memasuki tahap DEAL / Pembayaran / SPM / Selesai sehingga tidak dapat ditolak melalui aksi cepat ini.");
            }
            $orderModel->tolak($id);

            $this->logActivity($id, 'order', 'tolak_order', "Menolak Order Layanan #{$id}");
            $this->setFlashSuccess("Order #{$id} telah ditolak.");
            $f3->reroute('/order');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menolak order: ' . $e->getMessage());
            $f3->reroute('/order');
        }
    }

    /**
     * Menghapus order layanan
     * Route: POST /order/@id/hapus
     */
    public function hapus($f3, $params) {
        $this->requirePermission('order:edit', '/order');
        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak: Hanya Tim Mitra Industri atau Superadmin yang berwenang menghapus order layanan.');
            $f3->reroute('/order');
            return;
        }

        $id = (int)($params['id'] ?? 0);

        try {
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail($id);
            if ($order) {
                $isPastStage2 = !empty($order['didisp_ketua_at'])
                    || !in_array(($order['status_tinjauan'] ?? ''), ['', 'belum', 'belum_ditinjau'], true)
                    || !in_array($order['status'] ?? '', ['permintaan_masuk', 'draft_disimpan', 'draft', 'baru', ''], true);
                if (($this->isOrderDealOrSelesai($order) || $isPastStage2) && !$this->isSuperadmin()) {
                    $this->setFlashError('Akses Ditolak: Order yang telah masuk tahap lanjut, DEAL, atau Selesai tidak dapat dihapus kecuali oleh Superadmin.');
                    $f3->reroute("/order/{$id}");
                    return;
                }
            }
            $orderModel->hapus($id);

            $this->logActivity($id, 'order', 'hapus_order', "Menghapus Order Layanan #{$id}");
            $this->setFlashSuccess("Order Layanan #{$id} berhasil dihapus.");
            $f3->reroute('/order');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menghapus order: ' . $e->getMessage());
            $f3->reroute('/order');
        }
    }

    /**
     * Memproses disposisi permohonan surat masuk ke Ketua Tim / Divisi OPTI
     * Route: POST /order/@id/disposisi
     */
    public function disposisi($f3, $params) {
        $this->requirePermission('order:edit', '/order');
        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak: Hanya Tim Mitra Industri atau Superadmin yang berwenang mendisposisikan order.');
            $f3->reroute('/order');
            return;
        }

        $id = (int)($params['id'] ?? 0);
        $post = $f3->get('POST');

        $jenisOpti = $post['jenis_layanan_opti'] ?? 'selulosa';
        $picId     = !empty($post['pic_proposal_id']) ? (int)$post['pic_proposal_id'] : null;
        $catatan   = trim($post['catatan_disposisi'] ?? '');

        try {
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getById($id);
            if (!$order) {
                throw new \Exception("Order #{$id} tidak ditemukan.");
            }
            $orderArr = $order->cast();
            if ($this->blockIfOrderTerminated($orderArr, $f3, "/order/{$id}")) {
                return;
            }
            $isStillDraftDisp = in_array($orderArr['status'] ?? '', ['', 'permintaan_masuk', 'draft', 'draft_disimpan'], true);
            $isDisposisiLocked = $this->isOrderDealOrSelesai($orderArr)
                || !$isStillDraftDisp
                || !empty($orderArr['didisp_ketua_at'])
                || !in_array(($orderArr['status_tinjauan'] ?? ''), ['', 'belum', 'belum_ditinjau'], true);
            if ($isDisposisiLocked && !$this->canEditSubmittedData(true, $id)) {
                $this->setFlashError('Akses Ditolak: Order telah didisposisikan / DEAL / Selesai sehingga disposisi ulang dikunci dan memerlukan izin Superadmin.');
                $f3->reroute("/order/{$id}");
                return;
            }

            // Update order sesuai SOP Tahap 2 -> Tahap 3 (Ketua Tim yang menunjuk PIC di Tahap 3, bukan Tim Mitra)
            $currentDeskripsi = $order->deskripsi ?? '';
            $newDeskripsi = !empty($catatan) ? (rtrim($currentDeskripsi) . "\n[Disposisi]: " . $catatan) : $currentDeskripsi;

            $orderModel->updateData($id, array(
                'jenis_layanan_opti' => $jenisOpti,
                'status_tinjauan'    => 'menunggu',
                'deskripsi'          => $newDeskripsi,
                'status'             => 'baru'
            ));

            // Sinkronisasi divisi ke tb_arsipsurat (arsip persuratan)
            if (!empty($order->id_surat_masuk)) {
                $namaLayananArsip = ($jenisOpti === 'selulosa') ? 'OPTI_Selulosa' : 'OPTI_lingkungan';
                try {
                    $this->db->exec(
                        "UPDATE tb_arsipsurat SET nama_layanan = ? WHERE id_arsip = ?",
                        [1 => $namaLayananArsip, 2 => (int)$order->id_surat_masuk]
                    );
                } catch (\Exception $eArsip) {}
            }

            $optiNama = $jenisOpti === 'selulosa' ? 'OPTI Selulosa' : 'OPTI Lingkungan';
            $this->logActivity($id, 'disposisi', 'disposisi_layanan', "Mendisposisikan order ke {$optiNama}" . ($picId ? " dengan penunjukan PIC" : ""));

            // Kirim notifikasi disposisi ke Ketua Tim OPTI, Tim Mitra, dan PIC
            try {
                $nomorOrderStr = !empty($order->nomor_order) ? $order->nomor_order : $id;
                $perusahaanStr = !empty($order->nama_perusahaan) ? $order->nama_perusahaan : ($order->judul_kegiatan ?? 'Klien');
                $userPengirim = $_SESSION['nama_lengkap'] ?? 'Tim Mitra';

                // 1. Notif ke Ketua Tim OPTI terkait (action: kaji kelayakan)
                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'ketua_tim',
                    'target_layanan' => $jenisOpti,
                    'judul'          => 'Kaji Kelayakan Diperlukan',
                    'pesan'          => "Order #{$nomorOrderStr} ({$perusahaanStr}) siap dikaji kelayakan.",
                    'tipe'           => 'primary',
                    'icon'           => 'bi-box-arrow-in-right',
                    'link_url'       => "/order/{$id}",
                    'created_by'     => (int)$this->getUserId(),
                    'created_by_name'=> $userPengirim
                ]);

                // 2. Notif ke PIC jika sudah langsung ditunjuk
                if (!empty($picId)) {
                    $nomorReq = !empty($order->nomor_permintaan) ? $order->nomor_permintaan : (!empty($order->nomor_order) ? $order->nomor_order : ('REQ-' . $id));
                    $isSelulosaDisp = (strtolower(trim((string)$jenisOpti)) === 'selulosa');
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => $picId,
                        'target_layanan' => $jenisOpti,
                        'judul'          => $isSelulosaDisp ? 'Tugas Susun Proposal' : 'Tugas Kalkulasi Tarif',
                        'pesan'          => "Anda ditunjuk untuk {$nomorReq}. Segera susun " . ($isSelulosaDisp ? 'proposal teknis.' : 'tarif & parameter.'),
                        'tipe'           => 'primary',
                        'icon'           => 'bi-person-check-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => (int)$this->getUserId(),
                        'created_by_name'=> $userPengirim
                    ]);
                }
            } catch (\Exception $eNotif) {}

            $this->setFlashSuccess("Permohonan berhasil didisposisikan ke <strong>{$optiNama}</strong>. Status order kini beralih menjadi <strong>Order Aktif</strong>.");
            $f3->reroute("/order/{$id}");
        } catch (\Exception $e) {
            $this->setFlashError("Gagal mendisposisikan order: " . $e->getMessage());
            $f3->reroute("/order/{$id}");
        }
    }

    /**
     * Kontrak (PKS) yang sudah berstatus selesai di modul Kontrak tetapi PO-nya belum ditandai (kontrak dibuat sebelum penandaan otomatis ada):
     * tandai sekarang supaya Detail Order tidak minta kontrak dibuat lagi dan BAST terbuka. Satu order = satu kontrak (pks_kontrak.order_id).
     */
    protected function sinkronKontrakPks(array $po) {
        if (empty($po['id']) || !empty($po['kontrak_dibuat_at'])) { return $po; }
        try {
            \PksKontrakController::pastikanSkema($this->db);
            $r = $this->db->exec("SELECT nomor_pks, selesai_at, updated_at FROM pks_kontrak WHERE order_id = ? AND status = 'selesai' ORDER BY id DESC LIMIT 1", array(1 => (int) ($po['order_id'] ?? 0)));
            if (empty($r)) { return $po; }
            $at = !empty($r[0]['selesai_at']) ? (string) $r[0]['selesai_at'] : (!empty($r[0]['updated_at']) ? (string) $r[0]['updated_at'] : date('Y-m-d H:i:s'));
            $nomor = (string) $r[0]['nomor_pks'];
            $this->db->exec(
                "UPDATE po_kegiatan SET kontrak_nomor = ?, kontrak_dibuat_at = ?, kontrak_dibuat_oleh_nama = ? WHERE id = ? AND kontrak_dibuat_at IS NULL",
                array(1 => $nomor, 2 => $at, 3 => 'Humas', 4 => (int) $po['id'])
            );
            $po['kontrak_nomor'] = $nomor;
            $po['kontrak_dibuat_at'] = $at;
            $po['kontrak_dibuat_oleh_nama'] = 'Humas';
        } catch (\Throwable $e) {
            // tabel kontrak atau kolom penanda belum ada: abaikan
        }
        return $po;
    }

    /**
     * GET /po-kegiatan/@id/alur-langkah -- potongan HTML stepper alur PO (data sama dengan Tahap 8 di detail order, lengkap dengan waktu pengerjaan)
     * untuk tab "Alur" di panel review Daftar PO. Hanya membaca; tidak mengubah apa pun.
     */
    public function alurPoPanel($f3, $params) {
        $this->requireAuth();
        header('Content-Type: text/html; charset=utf-8');
        $pesan = function ($t) { return '<div class="rvw-loading">' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</div>'; };
        $poId = (int) ($params['id'] ?? 0);
        try {
            try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
            $pkModel = new PoKegiatan($this->db);
            $pkModel->load(['id = ?' . \PoSchema::bukanSertifikasi(''), $poId]);
            if ($pkModel->dry()) { http_response_code(404); echo $pesan('Alur tahap ini hanya tersedia untuk PO OPTI.'); return; }
            $po = $this->sinkronKontrakPks($pkModel->cast());
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail((int) ($po['order_id'] ?? 0));
            if (!$order) { http_response_code(404); echo $pesan('Order untuk PO ini tidak ditemukan.'); return; }

            $uid = (int) $this->getUserId();
            $isSuper = $this->isSuperadmin();
            $isKatim = $this->isKetuaTim();
            $layananSaya = $_SESSION['jenis_layanan_opti'] ?? '';
            if ($isKatim && !$isSuper && in_array($layananSaya, ['selulosa', 'lingkungan'], true) && ($order['jenis_layanan_opti'] ?? '') !== $layananSaya) {
                http_response_code(403); echo $pesan('Anda hanya berwenang melihat PO divisi OPTI Anda.'); return;
            }
            $punyaAkses = $isSuper || $isKatim || ($uid > 0 && $uid === (int) ($order['ketua_pelaksana_id'] ?? 0)) || $this->hasPermission('order:view');
            if (!$punyaAkses) { http_response_code(403); echo $pesan('Anda tidak berhak melihat alur PO ini.'); return; }

            $bast = (new OptiBast($this->db))->getByOrderId((int) $order['id']);
            $f3->set('po_alur', $this->alurPoTahap8($order, $po, !empty($bast)));
            echo \Template::instance()->render('order/_po_alur_panel.html');
        } catch (\Throwable $e) {
            http_response_code(500);
            echo $pesan('Alur PO belum bisa dimuat.');
        }
    }

    /**
     * Tahapan Riwayat, Tahap 9 (PKS): waktu disposisi = saat Tim Mitra ACC dan PKS masuk ke Humas (sama dengan kartu PKS),
     * lama pengerjaan sampai PKS dibuat, dan langkah "Dibuka Humas" ditambahkan bila jejak bacanya ada.
     * Hanya mengubah data Tahap 9.
     */
    protected function sesuaikanAlurTahap9(array $stg, array $aw) {
        $disp = !empty($aw['disp']) ? (string) $aw['disp'] : '';
        if ($disp === '') { return $stg; }
        $buka = !empty($aw['buka']) ? (string) $aw['buka'] : '';
        $sel = !empty($aw['selesai']) ? (string) $aw['selesai'] : '';
        $status = isset($stg['status']) ? $stg['status'] : '';
        $lama = function ($a, $z) { $d = strtotime($z) - strtotime($a); return ($d >= 0) ? \PoAlurWaktu::durasi($d) : ''; };

        if ($status !== 'waiting') { $stg['waktu_disposisi'] = $disp; }
        if ($status === 'done' && $sel !== '') {
            $stg['waktu_proses'] = $sel;
            $dur = \StageAudit::formatDurasiPengerjaan($disp, $sel);
            if (!empty($dur)) { $stg['durasi_pengerjaan'] = $dur; }
        } elseif ($status === 'current') {
            $dur = \StageAudit::formatDurasiPengerjaan($disp, date('Y-m-d H:i:s'));
            if (!empty($dur)) { $stg['durasi_berjalan'] = $dur; }
        }

        $m = isset($stg['tonggak_alur']) && is_array($stg['tonggak_alur']) ? array_values($stg['tonggak_alur']) : array();
        if (count($m) >= 3) {
            $m[0]['waktu'] = $disp;
            $m[0]['status'] = 'done';
            $m[0]['deskripsi'] = 'PO Kegiatan diverifikasi Tim Mitra dan diterima Sub Tim Humas untuk penyusunan Kontrak Perjanjian Kerja Sama (PKS)';
            if ($buka !== '' && ($status === 'done' || $status === 'current')) {
                $m[0]['durasi'] = $lama($disp, $buka);
                $m[1]['judul'] = 'Dibuka & Disusun Sub Tim Humas';
                $m[1]['deskripsi'] = 'Sub Tim Humas membuka PO dan menyusun draf kontrak PKS, kesepakatan hak dan kewajiban para pihak';
                $m[1]['waktu'] = $buka;
                $m[1]['status'] = 'done';
                if ($sel !== '') { $m[1]['durasi'] = $lama($buka, $sel); }
            }
        }
        $stg['tonggak_alur'] = $m;
        $stg['total_tonggak'] = count($m);
        return $stg;
    }

    /**
     * Tahapan Riwayat, Tahap 10 (BAST) mengikuti alur BAST terbaru: Ketua Tim OPTI menyusun lalu mengirim ke Humas (langsung final,
     * order ditutup), Sub Tim Humas menerima dan boleh mengedit. Hanya mengubah data Tahap 10.
     */
    protected function sesuaikanAlurTahap10(array $stg, array $bast, $lingkungan) {
        $valid = function ($v) { $v = trim((string) $v); return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? $v : ''; };
        $lama = function ($a, $z) { $d = strtotime($z) - strtotime($a); return ($d >= 0) ? \PoAlurWaktu::durasi($d) : ''; };
        $status = isset($stg['status']) ? $stg['status'] : '';
        $mulai = ($status === 'done' || $status === 'current');
        $disp = $valid(isset($stg['waktu_disposisi']) ? $stg['waktu_disposisi'] : '');
        $kirim = $valid(isset($bast['dikirim_at']) ? $bast['dikirim_at'] : '');
        $buka = $valid(isset($bast['dibuka_humas_at']) ? $bast['dibuka_humas_at'] : '');
        $terkirim = ($kirim !== '' && in_array(isset($bast['status_bast']) ? $bast['status_bast'] : '', array('proses_ttd', 'selesai'), true));
        $final = ($status === 'done');   // order lama yang sudah selesai tanpa jejak kirim ke Humas
        $tKirim = $terkirim ? $kirim : ($final ? $valid(isset($stg['waktu_proses']) ? $stg['waktu_proses'] : '') : '');
        $penerima = 'Sub Tim Humas';
        $katim = (isset($bast['closed_by_nama']) && trim((string) $bast['closed_by_nama']) !== '') ? (string) $bast['closed_by_nama'] : 'Ketua Tim OPTI';

        $stg['penanggung_jawab'] = $lingkungan ? 'OPTI Lingkungan' : 'OPTI Selulosa';
        if ($terkirim && $status === 'done') {
            $stg['waktu_proses'] = $kirim;
            $dur = \StageAudit::formatDurasiPengerjaan($disp, $kirim);
            if (!empty($dur)) { $stg['durasi_pengerjaan'] = $dur; }
        }

        $nomor = (!empty($bast['nomor_bast']) && strpos((string) $bast['nomor_bast'], 'DRAFT') !== 0) ? (' No. ' . $bast['nomor_bast']) : '';
        $m = array();
        $m[] = array('urutan' => 1, 'judul' => 'Laporan Akhir Selesai, BAST Disiapkan',
            'deskripsi' => 'Laporan Akhir diselesaikan dan draf BAST otomatis disiapkan untuk disusun Ketua Tim OPTI',
            'pelaku' => 'Ketua Tim OPTI', 'role' => 'Ketua Tim OPTI',
            'waktu' => $mulai ? ($disp !== '' ? $disp : null) : null, 'status' => $mulai ? 'done' : 'waiting',
            'durasi' => '');
        $m[] = array('urutan' => 2, 'judul' => 'BAST Disusun & Dikirim Ketua Tim OPTI',
            'deskripsi' => 'Ketua Tim OPTI menyusun BAST' . $nomor . ' lalu mengirimnya ke ' . $penerima . '. BAST langsung selesai dan order otomatis ditutup',
            'pelaku' => $katim, 'role' => 'Ketua Tim OPTI',
            'waktu' => ($terkirim || $final) ? ($tKirim !== '' ? $tKirim : null) : null,
            'status' => ($terkirim || $final) ? 'done' : ($mulai ? 'current' : 'waiting'),
            'durasi' => (($terkirim || $final) && $disp !== '' && $tKirim !== '') ? $lama($disp, $tKirim) : '');
        $m[] = array('urutan' => 3, 'judul' => 'BAST Diterima Sub Tim Humas',
            'deskripsi' => $buka !== '' ? 'Sub Tim Humas menerima dan membuka BAST untuk diarsipkan (Humas dapat mengedit bila perlu)' : 'Menunggu Sub Tim Humas membuka BAST yang sudah dikirim',
            'pelaku' => $penerima, 'role' => $penerima,
            'waktu' => $buka !== '' ? $buka : null, 'status' => $buka !== '' ? 'done' : 'waiting',
            'durasi' => ($buka !== '' && $tKirim !== '') ? $lama($tKirim, $buka) : '');
        $stg['tonggak_alur'] = $m;
        $stg['total_tonggak'] = count($m);
        return $stg;
    }

    /**
     * Tahapan Riwayat (Riwayat Aktivitas > Tahapan), Tahap 8 (PO): lama pengerjaan dihitung sampai PO Aktif
     * dan rincian langkahnya mengikuti alur PO (Penyusunan, Peninjauan Ketua Tim, Verifikasi Tim Mitra, Verifikasi PPK BLU, PO Aktif).
     * Hanya mengubah data Tahap 8; tahap lain tidak disentuh.
     */
    protected function sesuaikanAlurTahap8(array $stg, array $poA) {
        $langkah = $poA['langkah'];
        $valid = function ($v) { $v = trim((string) $v); return ($v !== '' && strpos($v, '0000') !== 0 && strtotime($v)) ? $v : ''; };
        $aktif = !empty($poA['aktif']);
        $tAkhir = $aktif ? $valid(end($langkah)['waktu_raw'] ?? '') : '';
        reset($langkah);

        // waktu & lama tahap: sejak didisposisi sampai PO Aktif (sama dengan bar "Waktu pengerjaan PO" di kartu PO)
        if ($aktif && $tAkhir !== '' && !empty($stg['waktu_disposisi'])) {
            $stg['waktu_proses'] = $tAkhir;
            if (($stg['status'] ?? '') === 'done') {
                $lama = \StageAudit::formatDurasiPengerjaan($stg['waktu_disposisi'], $tAkhir);
                if (!empty($lama)) { $stg['durasi_pengerjaan'] = $lama; }
            }
        }

        // rincian langkah: dua langkah awal (SPM, penunjukan Ketua Pelaksana) dipertahankan, langkah terakhir diganti rincian alur PO
        $awal = array_slice(isset($stg['tonggak_alur']) ? $stg['tonggak_alur'] : array(), 0, 2);
        $judul = array('Penyusunan & Pengiriman PO', 'Peninjauan Ketua Tim OPTI', 'Verifikasi Tim Mitra', 'Verifikasi PPK BLU', 'PO Aktif');
        $desk = array(
            'Ketua Pelaksana menyusun PO lalu mengirimnya ke Ketua Tim OPTI',
            'Ketua Tim OPTI memeriksa PO: menyetujui atau meminta revisi',
            'Tim Mitra memverifikasi PO yang sudah disetujui Ketua Tim OPTI',
            'PPK BLU memverifikasi PO sebagai pengesahan akhir',
            'PO resmi aktif, pengerjaan pengujian berjalan sesuai jadwal SPM',
        );
        $pelaku = array((string) ($poA['ketupel_nama'] ?? '') !== '' ? (string) $poA['ketupel_nama'] : 'Ketua Pelaksana', 'Ketua Tim OPTI', 'Tim Mitra', 'PPK BLU', 'PPK BLU');
        $role = array('Ketua Pelaksana', 'Ketua Tim OPTI', 'Tim Mitra', 'PPK BLU', 'PPK BLU');
        if (count($langkah) === 6) {   // tahap Kepala Balai dipakai: langkah tersendiri sebelum PO Aktif
            $judul = array('Penyusunan & Pengiriman PO', 'Peninjauan Ketua Tim OPTI', 'Verifikasi Tim Mitra', 'Verifikasi PPK BLU', 'Verifikasi Kepala Balai', 'PO Aktif');
            $desk[3] = 'PPK BLU memverifikasi PO lalu meneruskannya ke Kepala Balai';
            array_splice($desk, 4, 0, array('Kepala Balai memverifikasi PO sebagai pengesahan akhir'));
            $pelaku = array($pelaku[0], 'Ketua Tim OPTI', 'Tim Mitra', 'PPK BLU', 'Kepala Balai', 'Kepala Balai');
            $role = array('Ketua Pelaksana', 'Ketua Tim OPTI', 'Tim Mitra', 'PPK BLU', 'Kepala Balai', 'Kepala Balai');
        }
        $urut = count($awal);
        foreach ($langkah as $i => $l) {
            if (!isset($judul[$i])) { continue; }
            $urut++;
            $cls = isset($l['cls']) ? $l['cls'] : '';
            $st = ($cls === 'done') ? 'done' : (($cls === 'cur' || $cls === 'rev') ? 'current' : 'waiting');
            $d = $desk[$i];
            if ($st === 'current' && !empty($poA['judul'])) { $d = $poA['judul']; }
            if (!empty($l['rev_tag']) && $st === 'done') { $d .= ' (' . $l['rev_tag'] . ')'; }
            $awal[] = array(
                'urutan' => $urut, 'judul' => $judul[$i], 'deskripsi' => $d, 'pelaku' => $pelaku[$i], 'role' => $role[$i],
                'waktu' => ($st === 'done') ? $valid(isset($l['waktu_raw']) ? $l['waktu_raw'] : '') : null,
                'status' => $st,
                'durasi' => ($st === 'done' && !empty($l['lama'])) ? $l['lama'] : '',
            );
        }
        $stg['tonggak_alur'] = $awal;
        $stg['total_tonggak'] = count($awal);
        return $stg;
    }

    /**
     * [BARU] Tahap 8 terpadu: posisi PO Kegiatan OPTI di rantai
     * Disusun -> Review Ketua Tim -> Verifikasi Humas -> Verifikasi Tim Mitra -> Verifikasi PPK BLU -> PO Aktif.
     * Hanya MEMBACA status po_kegiatan yang sudah ada (tidak mengubah alur review/verifikasi). Hasilnya dipakai view order/detail.html.
     */
    protected function alurPoTahap8($order, $po, $bastAda = false) {
        $base   = (string) $this->f3->get('BASE');
        $uid    = (int) $this->getUserId();
        $orderId = (int) ($order['id'] ?? 0);
        $ketupelId = (int) ($order['ketua_pelaksana_id'] ?? 0);
        $po     = is_array($po) ? $po : null;
        $poId   = $po ? (int) ($po['id'] ?? 0) : 0;
        $isSuper = $this->isSuperadmin();
        $isKatim = $this->isKetuaTimForOrder(is_array($order) ? $order : array());
        $isKetupel = ($ketupelId > 0 && $uid === $ketupelId);
        $isHumas = ($this->getUserRole() === 'humas');
        $isMitra = $this->isTimMitra();
        $isPpk = in_array($this->getUserRole(), array('ppk', 'ppk_blu', 'pejabat'), true);
        $isKabalai = ($this->getUserRole() === 'kepala_balai');
        $nomor  = $po ? (string) ($po['nomor_po'] ?? '') : '';

        $bulanPo = array('', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des');
        $fmt = function ($v) use ($bulanPo) {
            $t = $v ? strtotime((string) $v) : false;
            return $t ? date('d', $t) . ' ' . $bulanPo[(int) date('n', $t)] . ' ' . date('Y, H:i', $t) : '';
        };
        $kosong = function ($k) use ($po) { return !$po || empty($po[$k]); };

        $sent = ($po && in_array((string) ($po['status'] ?? ''), array('terkirim', 'disetujui_mitra', 'disetujui'), true));
        if ($ketupelId <= 0) {
            $state = 'belum_pic';
        } elseif (!$sent) {
            $state = 'disusun';
        } else {
            $sr = (string) ($po['status_review'] ?? '');
            if ($sr === 'disetujui') {
                $ps = (string) ($po['ppk_status'] ?? '');
                if (in_array($ps, array('minta', 'katim_kerja', 'ketupel_kerja', 'katim_review'), true)) {
                    $state = 'ppk_' . $ps;
                } elseif ($ps === 'kabalai' && $kosong('validasi_keuangan_at')) {
                    $state = 'verif_kabalai';   // sudah diverifikasi PPK BLU, menunggu Kepala Balai (PO belum Aktif)
                } elseif (!$kosong('validasi_keuangan_at') && $kosong('ajuan_id')) {
                    $state = 'aktif';
                } elseif (!$kosong('tervalidasi_mitra_at')) {
                    $state = 'verif_ppk';
                } else {
                    // Humas tidak memverifikasi lagi (hanya melihat): setelah disetujui Ketua Tim, PO langsung diverifikasi Tim Mitra
                    $state = 'verif_mitra';
                }
            } elseif (in_array($sr, array('perlu_revisi', 'direvisi'), true)) {
                $state = $sr;
            } else {
                $state = 'menunggu_review';
            }
        }

        // Revisi yang sedang berjalan diminta Kepala Balai (minta_dari = 'kabalai'): semua teks "PPK BLU" pada tahap revisi diganti "Kepala Balai"
        $kbM = ($po && strpos($state, 'ppk_') === 0 && (string) ($po['minta_dari'] ?? '') === 'kabalai');
        $gKb = function ($t) use ($kbM) {
            if (!$kbM || !is_string($t) || $t === '') { return $t; }
            return str_replace(
                array('kirim ke PPK BLU', 'Revisi PPK BLU', 'revisi PPK BLU', 'catatan PPK BLU', 'PPK BLU meminta revisi', 'bukan dari PPK BLU'),
                array('kirim ke Kepala Balai atau PPK BLU', 'Revisi Kepala Balai', 'revisi Kepala Balai', 'catatan Kepala Balai', 'Kepala Balai meminta revisi', 'bukan dari Kepala Balai'),
                $t
            );
        };

        // Perbaikan ulang dari Ketua Tim (bukan dari PPK BLU): nomor putaran perbaikan pada ronde PPK BLU yang berjalan; 0 = revisi murni dari PPK BLU
        $putKatim = 0;
        if ($poId > 0 && in_array($state, array('ppk_ketupel_kerja', 'ppk_katim_review'), true)) {
            try {
                $kc = $this->db->exec("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'po_revisi_catatan' AND COLUMN_NAME IN ('asal', 'putaran')");
                if (!empty($kc) && (int) $kc[0]['c'] >= 2) {
                    $kr = $this->db->exec(
                        "SELECT COALESCE(MAX(putaran), 0) AS m FROM po_revisi_catatan WHERE po_id = ? AND tahap = 'ppk' AND asal = 'katim' AND ronde = ? AND state <> 'draf'",
                        array(1 => $poId, 2 => (int) ($po['ronde_ppk'] ?? 0))
                    );
                    $putKatim = !empty($kr) ? (int) $kr[0]['m'] : 0;
                }
            } catch (\Exception $e) { $putKatim = 0; }
        }

        // cur = langkah yang sedang berjalan (0..5), actor = siapa yang memegang bola, rev = sedang dalam putaran revisi
        $def = array(
            'belum_pic'          => array(0, 'katim', false),
            'disusun'            => array(0, 'pic', false),
            'menunggu_review'    => array(1, 'katim', false),
            'perlu_revisi'       => array(1, 'pic', true),
            'direvisi'           => array(1, 'katim', false),
            'verif_mitra'        => array(2, '', false),
            'verif_ppk'          => array(3, '', false),
            'verif_kabalai'      => array(3, '', false),
            'ppk_minta'          => array(3, 'katim', true),
            'ppk_katim_kerja'    => array(3, 'katim', true),
            'ppk_ketupel_kerja'  => array(3, 'pic', true),
            'ppk_katim_review'   => array(3, 'katim', true),
            'aktif'              => array(4, '', false),
        );
        list($cur, $actor, $rev) = $def[$state];

        // Tahap Kepala Balai jadi langkah tersendiri ("Verifikasi Kepala Balai") bila berlaku, sedang berjalan, atau sudah dilewati PO ini.
        // Putaran revisi permintaan Kepala Balai (minta_dari = 'kabalai') ikut menempati langkah itu, bukan Verifikasi PPK BLU.
        $kbChain = ($po && (string) ($po['minta_dari'] ?? '') === 'kabalai' && in_array($state, array('verif_ppk', 'ppk_minta', 'ppk_katim_kerja', 'ppk_ketupel_kerja', 'ppk_katim_review'), true));
        $kbOn = ($state === 'verif_kabalai' || $kbChain || \PoRevisiPpkController::kabalaiBerlaku($this->db) || ($po && !empty($po['kabalai_validasi_at'])));
        if ($kbOn) {
            if ($state === 'verif_kabalai' || $kbChain) { $cur = 4; }
            elseif ($state === 'aktif') { $cur = 5; }
        }

        $sisi = ($actor === 'katim') ? $isKatim : (($actor === 'pic') ? ($isKetupel || $isSuper) : false);

        // PO bertanda tangan (langkah ke-7): hasil cetak PO yang sudah ditandatangani, diunggah Ketua Tim; syarat buka BAST (Tahap 9)
        $ttdAda = ($po && !empty($po['po_ttd_file']));
        $kontrakAda = ($po && !empty($po['kontrak_dibuat_at']));
        $ttd = array(
            'ada' => $ttdAda,
            'nama' => $ttdAda ? (string) ($po['po_ttd_nama'] ?? '') : '',
            'asal' => $ttdAda ? (preg_match('/^[A-Z]{3,4}$/', (string) ($po['po_ttd_asal'] ?? '')) ? 'Foto ' . $po['po_ttd_asal'] : (string) ($po['po_ttd_asal'] ?? '')) : '',
            'at' => $ttdAda ? $fmt($po['po_ttd_at'] ?? null) : '',
            'oleh' => $ttdAda ? (string) ($po['po_ttd_oleh_nama'] ?? '') : '',
            // PO bertanda tangan hanya bisa di-upload sekali (tidak bisa diganti); setelah diunggah PO Aktif penuh dan Laporan Akhir (Tahap 10) terbuka
            'boleh_unggah' => ($state === 'aktif' && $isKatim && $poId > 0 && !$bastAda && !$ttdAda && (($order['status'] ?? '') !== 'selesai' || $this->canEditSubmittedData(true, $orderId))),
            'boleh_ganti' => false,
            'persen' => ($state === 'aktif' ? 100 : 0),
            'kontrak_ada' => $kontrakAda,
            'kontrak_nomor' => $kontrakAda ? (string) ($po['kontrak_nomor'] ?? '') : '',
            'kontrak_at' => $kontrakAda ? $fmt($po['kontrak_dibuat_at'] ?? null) : '',
            'kontrak_oleh' => $kontrakAda ? (string) ($po['kontrak_dibuat_oleh_nama'] ?? '') : '',
            'url_unggah' => $base . '/order/' . $orderId . '/po-ttd/unggah',
            'url_lihat' => $base . '/order/' . $orderId . '/po-ttd',
            'url_cetak' => $base . '/po-kegiatan/' . $poId . '/cetak',
        );

        // 5 langkah: PO langsung Aktif begitu PPK BLU menyetujui. PO bertanda tangan tidak lagi jadi langkah, hanya berkas opsional.
        $namaLangkah = array('Penyusunan', 'Peninjauan Ketua Tim', 'Verifikasi Tim Mitra', 'Verifikasi PPK BLU', 'PO Aktif');
        $aktorLangkah = array('Ketua Pelaksana', 'Ketua Tim OPTI', 'Tim Mitra', 'PPK BLU', '');
        // Verifikasi Kepala Balai ($kbOn): langkah tersendiri sesudah Verifikasi PPK BLU (6 langkah). Kalau tidak dipakai tetap 5 langkah.
        if ($kbOn) {
            array_splice($namaLangkah, 4, 0, array('Verifikasi Kepala Balai'));
            array_splice($aktorLangkah, 4, 0, array('Kepala Balai'));
        }
        $tPpkSelesai = ($po && !empty($po['ppk_validasi_at'])) ? $po['ppk_validasi_at'] : ($po['validasi_keuangan_at'] ?? null);   // PPK BLU meneruskan; validasi_keuangan_at = verifikasi akhir (Kepala Balai bila dipakai)
        $waktu = array(
            $po ? $fmt(!empty($po['dikirim_at']) ? $po['dikirim_at'] : ($po['created_at'] ?? null)) : '',
            $po ? $fmt($po['disetujui_at'] ?? null) : '',
            $po ? $fmt($po['tervalidasi_mitra_at'] ?? null) : '',
            $po ? $fmt($kbOn ? $tPpkSelesai : ($po['validasi_keuangan_at'] ?? null)) : '',
            $po ? $fmt($po['validasi_keuangan_at'] ?? null) : '',
        );
        if ($kbOn) { $waktu[] = $waktu[4]; }
        // waktu mentah tiap langkah (dipakai Tahapan Riwayat Tahap 8 supaya rincian & lama pengerjaannya sama dengan kartu PO)
        $waktuRaw = array(
            $po ? (!empty($po['dikirim_at']) ? $po['dikirim_at'] : ($po['created_at'] ?? null)) : null,
            $po ? ($po['disetujui_at'] ?? null) : null,
            $po ? ($po['tervalidasi_mitra_at'] ?? null) : null,
            $po ? ($kbOn ? $tPpkSelesai : ($po['validasi_keuangan_at'] ?? null)) : null,
            $po ? ($po['validasi_keuangan_at'] ?? null) : null,
        );
        if ($kbOn) { $waktuRaw[] = $waktuRaw[4]; }
        $tagRev = array(
            'perlu_revisi' => 'Perlu revisi', 'ppk_minta' => 'Menunggu keputusan', 'ppk_katim_kerja' => 'Dikerjakan Ketua Tim',
            'ppk_ketupel_kerja' => 'Dikerjakan Ketua Pelaksana', 'ppk_katim_review' => 'Review hasil revisi',
        );
        if ($putKatim > 0) {
            $tagRev['ppk_ketupel_kerja'] = 'Perbaikan Ketua Tim ke-' . $putKatim;
            $tagRev['ppk_katim_review'] = 'Review hasil perbaikan';
        }
        // Status dibaca penerima PO di langkah yang sedang berjalan (kolom jejak baca yang sama dengan Daftar Review PO / Daftar PO Humas)
        $bacaDef = array(
            'menunggu_review' => array('reviewed_at', 'Ketua Tim', ''), 'perlu_revisi' => array('minta_dibaca_at', 'Ketua Pelaksana', ''),
            'direvisi' => array('revisi_dibaca_at', 'Ketua Tim', ''),
            'ppk_minta' => array('ppk_dibaca_at', 'Ketua Tim', ''), 'ppk_katim_review' => array('ppk_dibaca_at', 'Ketua Tim', ''),
            'ppk_ketupel_kerja' => array('ppk_dibaca_at', 'Ketua Pelaksana', ''),
            'verif_mitra' => array('mitra_dibaca_at', 'Tim Mitra', 'verifikasi_humas_at'),
            'verif_kabalai' => array('ppk_dibaca_at', 'Kepala Balai', 'ppk_status_at'),
            // meja PPK BLU berulang: pada ronde > 0 acuan waktu masuk = ppk_status_at (saat PO dikembalikan ke PPK BLU)
            'verif_ppk' => array('ppk_dibaca_at', 'PPK BLU', ($po && (int) ($po['ronde_ppk'] ?? 0) > 0 && !empty($po['ppk_status_at'])) ? 'ppk_status_at' : 'tervalidasi_mitra_at'),
        );
        $rondePpk = $po ? (int) ($po['ronde_ppk'] ?? 0) : 0;
        $baca = null;   // array(belum => bool, penerima => string, waktu => string)
        if ($po && isset($bacaDef[$state]) && array_key_exists($bacaDef[$state][0], $po)) {
            $bulanId = array('', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des');
            $tb = trim((string) $po[$bacaDef[$state][0]]);
            if ($tb !== '' && (strpos($tb, '0000') === 0 || !strtotime($tb))) { $tb = ''; }
            if ($tb !== '' && $bacaDef[$state][2] !== '' && !empty($po[$bacaDef[$state][2]]) && strtotime($tb) < strtotime((string) $po[$bacaDef[$state][2]])) { $tb = ''; }
            $baca = array('belum' => ($tb === ''), 'penerima' => $bacaDef[$state][1],
                'waktu' => ($tb === '' ? '' : ((int) date('j', strtotime($tb)) . ' ' . $bulanId[(int) date('n', strtotime($tb))] . ' ' . date('H:i', strtotime($tb)))));
        }
        // Lama tiap pihak mengerjakan PO (dari PO diterima sampai diteruskan), termasuk putaran revisi. Sumber: po_alur_log, cadangan kolom jejak.
        $wkAlur = array();
        $logAlur = array();
        if ($po && $poId > 0 && $sent) {
            try {
                $logAlur = PoAlurWaktu::muat($this->db, $poId);
                $wkAlur = PoAlurWaktu::susun($po, $logAlur);
                // PO tanpa po_alur_log (berjalan sebelum pencatatan aktif): rincian putaran revisi disusun dari Riwayat Aktivitas yang sudah tersimpan
                if (!PoAlurWaktu::punyaLog($logAlur)) {
                    $rwy = $this->db->exec("SELECT aksi, deskripsi, created_at FROM opti_activity_log WHERE order_id = ? AND modul = 'po_kegiatan' ORDER BY created_at ASC, id ASC", array(1 => (int) $orderId));
                    $sint = PoAlurWaktu::logDariRiwayat($po, is_array($rwy) ? $rwy : array());
                    if ($sint) {
                        $w2 = PoAlurWaktu::susun($po, $sint);
                        foreach (array(1, 3) as $sx) {
                            if (isset($w2[$sx]) && !empty($w2[$sx]['rinci'])) {
                                $w2[$sx]['catatan'] = 'Disusun dari Riwayat Aktivitas karena PO ini diproses sebelum pencatatan putaran aktif. Waktu dibuka tidak tercatat, tetapi waktu pengerjaan tetap dihitung sejak PO diterima.';
                                $wkAlur[$sx] = $w2[$sx];
                            }
                        }
                    }
                }
            } catch (\Throwable $e) { $wkAlur = array(); }
        }
        // PoAlurWaktu memakai langkah 4 = Kepala Balai, 5 = sesudah verifikasi. Tanpa tahap Kepala Balai, langkah 5 itu adalah "PO Aktif" (indeks 4).
        if (!$kbOn) {
            if (isset($wkAlur[5])) { $wkAlur[4] = $wkAlur[5]; }
            unset($wkAlur[5]);
        }
        $verbLangkah = array('Dikirim', 'Disetujui', 'Diverifikasi', 'Diverifikasi', 'Aktif sejak');
        if ($kbOn) { array_splice($verbLangkah, 4, 0, array('Diverifikasi')); }
        $pihakNama = array('katim' => 'Ketua Tim OPTI', 'ketupel' => 'Ketua Pelaksana', 'ppk' => 'PPK BLU', 'kabalai' => 'Kepala Balai', 'mitra' => 'Tim Mitra');
        $jm = function ($t, $ref) use ($bulanPo) {   // jam saja bila hari yang sama dengan acuan, selain itu tanggal singkat + jam
            if ($t === null) { return ''; }
            return (date('Ymd', $t) === date('Ymd', $ref)) ? date('H:i', $t) : (int) date('j', $t) . ' ' . $bulanPo[(int) date('n', $t)] . ' ' . date('H:i', $t);
        };
        $langkah = array();
        foreach ($namaLangkah as $n => $nm) {
            if ($state === 'aktif' || $n < $cur) { $cls = 'done'; }
            elseif ($n === $cur) { $cls = $rev ? 'rev' : 'cur'; }
            else { $cls = ''; }
            $tg = '';
            if ($cls === 'done') { $tg = $waktu[$n]; }
            elseif ($cls === 'cur') { $tg = 'Sedang berlangsung'; }
            elseif ($cls === 'rev') { $tg = isset($tagRev[$state]) ? $tagRev[$state] : 'Perlu revisi'; }
            $tg2 = ''; $tg2c = '';
            if ($baca && $n === $cur && ($cls === 'cur' || $cls === 'rev')) {
                $tg2 = $baca['belum'] ? 'Belum dibuka oleh ' . $baca['penerima'] : 'Dibuka pada ' . $baca['waktu'];
                if ($state === 'verif_ppk' && $rondePpk > 0) { $tg2 = 'Revisi ronde ' . $rondePpk . ' · ' . $tg2; }
                $tg2c = $baca['belum'] ? 'u' : 'd';
                if ($cls === 'cur') { $tg = ''; }   // "Sedang di sini" digantikan status dibaca
            }
            // keterangan waktu: kata kerja + tanggal selesai, lalu kapan diterima / dibuka, dan angka lama di garis penghubung
            $gl = ''; $bk = array(); $revTag = ''; $dd = array(); $ddJudul = ''; $ddInfo = ''; $jalur = '';
            if ($cls === 'done' && $tg !== '') { $tg = $verbLangkah[$n] . ' ' . $tg; }
            $w = isset($wkAlur[$n]) ? $wkAlur[$n] : null;
            if ($w) {
                $ref = $w['selesai'] !== null ? $w['selesai'] : ($w['terima'] !== null ? $w['terima'] : time());
                if ($cls === 'done') {
                    if ($w['terima'] !== null) { $bk[] = 'Diterima ' . $jm($w['terima'], $ref); }
                    if ($w['buka'] !== null) { $bk[] = 'Dibuka ' . $jm($w['buka'], $ref); }
                    if ($w['lama'] !== null) { $gl = PoAlurWaktu::durasi($w['lama']); }
                }
                if ($w['revisi'] && ($cls === 'done' || $w['rinci'])) {
                    $revTag = ($cls === 'done' ? 'Ada revisi' : 'Rincian putaran') . ($w['putaran'] > 0 && !$w['rinci'] ? ' (' . $w['putaran'] . 'x)' : '');
                }
                if ($w['rinci']) {
                    $ddJudul = 'Rincian putaran revisi';
                    foreach ($w['giliran'] as $gi) {
                        $mulaiT = ($gi['buka'] !== null) ? 'dibuka ' . $jm($gi['buka'], $gi['terima'] !== null ? $gi['terima'] : $ref) : 'diterima ' . $jm($gi['terima'], $gi['terima'] !== null ? $gi['terima'] : $ref);
                        $dd[] = array('no' => count($dd) + 1, 'pihak' => (isset($pihakNama[$gi['pihak']]) ? $pihakNama[$gi['pihak']] : '') . ($gi['aksi'] !== '' ? ' · ' . $gi['aksi'] : ''),
                            'waktu' => $gi['selesai'] !== null ? $mulaiT . ' → selesai ' . $jm($gi['selesai'], $gi['buka'] !== null ? $gi['buka'] : $gi['terima']) : $mulaiT . ' · sedang berjalan',
                            'lama' => ($gi['lama'] !== null) ? PoAlurWaktu::durasi($gi['lama']) : '');
                    }
                    // tampilan utama: jalur bolak-balik (SVG, satu baris per pihak); daftar $dd di atas hanya cadangan bila jalur tidak bisa dibuat
                    try { $jalur = PoAlurWaktu::jalurHtml($w, time(), $n + 1); } catch (\Throwable $e) { $jalur = ''; }
                    if ($jalur !== '') { $dd = array(); }
                } elseif ($w['revisi'] && $cls === 'done') {
                    // PO tanpa catatan log: coba susun jalur perkiraan dari kolom waktu (khusus Verifikasi PPK BLU)
                    $kw = ($n === 3 && $po) ? PoAlurWaktu::jalurDariKolom($po, $w) : null;
                    if ($kw) { try { $jalur = PoAlurWaktu::jalurHtml($kw, time(), $n + 1); } catch (\Throwable $e) { $jalur = ''; } }
                }
                if ($w['revisi'] && $cls === 'done' && !$w['rinci'] && $jalur === '') {
                    // PO yang catatan lognya belum ada (berjalan sebelum po_alur_log aktif): hanya total yang diketahui, jelaskan lewat panel yang sama
                    $ddJudul = 'Rincian putaran revisi';
                    $ddInfo = 'Tercatat ' . ($w['putaran'] > 0 ? $w['putaran'] . 'x ' : '') . 'revisi di langkah ini, tetapi rincian tiap putaran (siapa memegang PO dan berapa lama) belum ada di catatan log untuk PO ini. Angka lama di garis tetap total keseluruhan.';
                }
            }
            $lama0 = '';
            // Penyusunan (langkah 1): waktu pengerjaan = dari disposisi ke Ketua Pelaksana (ketua_pelaksana_at) sampai PO pertama kali dikirim
            if ($n === 0) {
                $tDisp = !empty($order['ketua_pelaksana_at']) ? strtotime((string) $order['ketua_pelaksana_at']) : false;
                if ($tDisp && $cls === 'done' && $po && $sent) {
                    $tKirim = false;
                    foreach ($logAlur as $le) {   // pengiriman pertama (log), bukan kirim ulang setelah revisi
                        if (isset($le['kolom']) && $le['kolom'] === 'dikirim_at') { $tKirim = strtotime((string) $le['waktu']); break; }
                    }
                    if (!$tKirim && !empty($po['dikirim_at'])) { $tKirim = strtotime((string) $po['dikirim_at']); }
                    if ($tKirim && $tKirim >= $tDisp) {
                        // langkah pertama tidak punya garis di kirinya, jadi angkanya ditulis di bawah langkah (bukan pill di garis)
                        $bk[] = 'Disposisi ' . $jm($tDisp, $tKirim);
                        $bk[] = 'Waktu pengerjaan ' . PoAlurWaktu::durasi($tKirim - $tDisp);
                        $lama0 = PoAlurWaktu::durasi($tKirim - $tDisp);
                    }
                } elseif ($tDisp && $cls === 'cur') {
                    $bk[] = 'Disposisi ' . $jm($tDisp, time());
                }
            }
            $langkah[] = array('no' => $n + 1, 'nama' => $nm, 'aktor' => $aktorLangkah[$n], 'cls' => $cls, 'lama' => ($n === 0 ? $lama0 : $gl), 'waktu_raw' => $waktuRaw[$n], 'dot' => ($cls === 'done' ? '&#10003;' : ($cls === 'rev' ? '!' : (string) ($n + 1))), 'tag' => $tg, 'tag2' => $tg2, 'tag2_cls' => $tg2c,
                'gl' => $gl, 'gl_rev' => ($gl !== '' && $revTag !== '' && ((bool) $dd || $ddInfo !== '' || $jalur !== '')), 'bk' => $bk, 'rev_tag' => $revTag, 'dd' => $dd, 'dd_judul' => $ddJudul, 'dd_info' => $ddInfo, 'jalur' => $jalur, 'dd_ada' => ((bool) $dd || $ddInfo !== '' || $jalur !== ''));
        }

        $ini = '';
        foreach (array_slice(preg_split('/\s+/', trim((string) ($order['ketua_pelaksana_nama'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $w) { $ini .= strtoupper(substr($w, 0, 1)); }
        if ($ini === '') { $ini = 'KP'; }
        $nkRaw = (string) ($order['ketua_pelaksana_nama'] ?? 'Ketua Pelaksana');
        $nk = htmlspecialchars((string) ($order['ketua_pelaksana_nama'] ?? 'Ketua Pelaksana'), ENT_QUOTES, 'UTF-8');
        $nomorH = htmlspecialchars($nomor, ENT_QUOTES, 'UTF-8');
        $urlDaftar = $base . '/po-kegiatan/daftar';
        $urlPpk = $base . '/po-revisi-ppk?buka=' . $poId . '&dari=daftar';

        // judul / deskripsi / penanggung jawab (kartu "Langkah Selanjutnya") + pesan di panel tahap 8
        $teks = array(
            'belum_pic' => array('Terbitkan Petunjuk Operasional (PO) Kegiatan', 'Titik awal pengerjaan telah aktif. Tetapkan Ketua Pelaksana yang akan menyusun lembar Petunjuk Operasional (PO).', 'Ketua Tim OPTI'),
            'disusun' => array('Susun dan Kirim Petunjuk Operasional (PO)', $nkRaw . ' menyusun PO pada tahap ini lalu mengirimnya ke Ketua Tim OPTI untuk direview.', 'Ketua Pelaksana'),
            'menunggu_review' => array('Review Petunjuk Operasional (PO)', 'PO ' . $nomor . ' menunggu pemeriksaan Ketua Tim OPTI: setujui, atau minta revisi dengan catatan.', 'Ketua Tim OPTI'),
            'perlu_revisi' => array('Perbaiki PO Sesuai Catatan Revisi', 'Ketua Tim OPTI meminta revisi. Perbaiki PO, tandai catatan yang sudah dikerjakan, lalu kirim revisi.', 'Ketua Pelaksana'),
            'direvisi' => array('Review Ulang PO yang Direvisi', 'Ketua Pelaksana sudah mengirim revisi. Periksa kembali, lalu setujui atau minta revisi lagi.', 'Ketua Tim OPTI'),
            'verif_mitra' => array('Menunggu Verifikasi Tim Mitra', 'PO disetujui Ketua Tim dan sedang diverifikasi Tim Mitra.', 'Tim Mitra'),
            'verif_ppk' => array('Menunggu Verifikasi PPK BLU', 'PO sudah diverifikasi Tim Mitra dan sedang diperiksa PPK BLU.', 'PPK BLU'),
            'verif_kabalai' => array('Menunggu Verifikasi Kepala Balai', 'PO sudah diverifikasi PPK BLU dan sedang diperiksa Kepala Balai.', 'Kepala Balai'),
            'ppk_minta' => array('Putuskan Penanganan Revisi PPK BLU', 'PPK BLU meminta revisi. Kerjakan sendiri, atau disposisikan ke ' . $nkRaw . '.', 'Ketua Tim OPTI'),
            'ppk_katim_kerja' => array('Revisi PPK BLU Dikerjakan Ketua Tim', 'Perbaiki PO sesuai catatan PPK BLU, centang catatan yang selesai, lalu kirim ke PPK BLU.', 'Ketua Tim OPTI'),
            'ppk_ketupel_kerja' => array('Revisi PPK BLU Didisposisikan ke Ketua Pelaksana', 'Ketua Tim OPTI mendisposisikan revisi PPK BLU. Perbaiki PO, centang catatan, lalu kirim ke Ketua Tim untuk direview.', 'Ketua Pelaksana'),
            'ppk_katim_review' => array('Review Hasil Revisi PPK BLU', $nkRaw . ' sudah mengirim hasil revisi. Setujui dan kirim ke PPK BLU, atau tambahkan catatan perbaikan lalu kembalikan.', 'Ketua Tim OPTI'),
            'aktif' => array('Pekerjaan Sedang Berjalan Sesuai Jadwal SPM', 'PO ' . $nomor . ' aktif. Tim pelaksana menjalankan kegiatan teknis sesuai target waktu SPM.', 'Tim Pelaksana Teknis'),
        );
        if ($putKatim > 0) {
            $teks['ppk_ketupel_kerja'] = array('Perbaikan Ketua Tim ke-' . $putKatim . ' Dikerjakan Ketua Pelaksana', 'Ketua Tim OPTI meminta perbaikan lagi. Catatan ini dari Ketua Tim, bukan dari PPK BLU. Perbaiki PO, centang catatan, lalu kirim ke Ketua Tim untuk direview.', 'Ketua Pelaksana');
            $teks['ppk_katim_review'] = array('Review Hasil Perbaikan ke-' . $putKatim, $nkRaw . ' sudah mengirim hasil perbaikan. Setujui dan kirim ke PPK BLU, atau tambahkan catatan perbaikan lalu kembalikan.', 'Ketua Tim OPTI');
        }
        list($judul, $deskripsi, $pj) = $teks[$state];
        $judul = $gKb($judul); $deskripsi = $gKb($deskripsi);

        // tombol aksi utama untuk pengguna yang sedang membuka halaman
        $aksi = array('label' => '', 'url' => '', 'modal' => '', 'panel' => 0);   // panel = id PO yang dibuka sebagai panel slide di halaman ini (tanpa pindah halaman)
        if ($state === 'belum_pic' && $isKatim) {
            $aksi = array('label' => 'Tunjuk Ketua Pelaksana PO', 'url' => '', 'modal' => '#modalTunjukKetupel');
        } elseif ($actor === 'katim' && $isKatim) {
            $m = array('menunggu_review' => array('Review PO', $urlDaftar), 'direvisi' => array('Review PO', $urlDaftar),
                'ppk_minta' => array('Putuskan Revisi PPK BLU', $urlPpk), 'ppk_katim_kerja' => array('Kerjakan Revisi PPK BLU', $urlPpk),
                'ppk_katim_review' => array($putKatim > 0 ? 'Review Hasil Perbaikan' : 'Review Hasil Revisi', $urlPpk));
            if (isset($m[$state])) { $aksi = array('label' => $gKb($m[$state][0]), 'url' => $m[$state][1], 'modal' => '', 'panel' => ($m[$state][1] === $urlDaftar && $poId > 0) ? $poId : 0); }
        } elseif ($state === 'verif_mitra' && ($isMitra || $isSuper) && $poId > 0) {
            // Tim Mitra / Superadmin: slide verifikasi yang sama dengan halaman Verifikasi PO Tim Mitra, dibuka langsung di atas detail order
            $aksi = array('label' => 'Verifikasi PO', 'url' => $base . '/po-kegiatan/validasi-mitra', 'modal' => '', 'panel' => $poId, 'panel_jenis' => 'mitra');
        } elseif ($state === 'verif_ppk' && ($isPpk || $isSuper) && $poId > 0) {
            // PPK BLU / Superadmin: slide verifikasi yang sama dengan halaman Daftar Review PO PPK BLU, dibuka langsung di atas detail order
            $aksi = array('label' => 'Verifikasi PO', 'url' => $base . '/po-ppk', 'modal' => '', 'panel' => $poId, 'panel_jenis' => 'ppk');
        } elseif ($state === 'verif_kabalai' && ($isKabalai || $isSuper) && $poId > 0) {
            // Kepala Balai / Superadmin: slide verifikasi yang sama dengan halaman Daftar PO Kepala Balai, dibuka langsung di atas detail order
            $aksi = array('label' => 'Verifikasi PO', 'url' => $base . '/po-kabalai', 'modal' => '', 'panel' => $poId, 'panel_jenis' => 'kabalai');
        } elseif ($isKabalai && !$isSuper && $poId > 0 && $sent) {
            $aksi = array('label' => 'Lihat PO', 'url' => '', 'modal' => '', 'panel' => 0, 'panel_lihat' => $poId, 'panel_jenis' => 'kabalai_lihat');
        } elseif ($isPpk && !$isSuper && $poId > 0 && in_array($state, array('ppk_minta', 'ppk_katim_kerja', 'ppk_ketupel_kerja', 'ppk_katim_review'), true)) {
            // PPK BLU saat revisi yang dia minta sedang dikerjakan: "Lihat PO" = slide yang sama, baca saja (catatan sudah terkirim).
            // panel_pra = slide dimuat lebih dulu (tersembunyi) supaya terbuka tanpa loading.
            $aksi = array('label' => 'Lihat PO', 'url' => '', 'modal' => '', 'panel' => 0, 'panel_lihat' => $poId, 'panel_jenis' => 'ppk_lihat', 'panel_pra' => 1);
        } elseif ($isPpk && !$isSuper && $poId > 0 && $state === 'aktif') {
            $aksi = array('label' => 'Lihat PO', 'url' => '', 'modal' => '', 'panel' => 0, 'panel_lihat' => $poId, 'panel_jenis' => 'ppk');
        } elseif ($isMitra && !$isSuper && $poId > 0 && in_array($state, array('verif_ppk', 'aktif'), true)) {
            $aksi = array('label' => 'Lihat PO', 'url' => '', 'modal' => '', 'panel' => 0, 'panel_lihat' => $poId, 'panel_jenis' => 'mitra');
        } elseif ($isHumas && $poId > 0 && in_array($state, array('verif_ppk', 'aktif'), true)) {
            // Humas melihat PO setelah diverifikasi Tim Mitra: tombol Lihat PO membuka slide yang sama (bukan modal dokumen biasa)
            $aksi = array('label' => 'Lihat PO', 'url' => '', 'modal' => '', 'panel' => 0, 'panel_lihat' => $poId, 'panel_jenis' => 'humas');
        } elseif ($actor === 'pic' && ($isKetupel || $isSuper)) {
            $m = array('perlu_revisi' => array('Buka Revisi', $urlDaftar), 'ppk_ketupel_kerja' => array($putKatim > 0 ? 'Buka Perbaikan Ketua Tim' : 'Buka Revisi PPK BLU', $urlPpk));
            if (isset($m[$state])) { $aksi = array('label' => $gKb($m[$state][0]), 'url' => $m[$state][1], 'modal' => '', 'panel' => ($m[$state][1] === $urlDaftar && $poId > 0) ? $poId : 0); }
        }

        // Ketua Tim / Ketua Pelaksana: saat PO ada di putaran revisi PPK BLU (atau sudah dikirim lagi ke PPK BLU), "Lihat PO" = slide
        // Revisi PPK BLU yang sama dengan halaman /po-revisi-ppk (rincian PO, catatan, dan mana yang sudah diperbaiki), dibuka langsung di atas detail order.
        if (empty($aksi['panel']) && empty($aksi['panel_lihat']) && $poId > 0 && ($isKatim || $isKetupel)
            && (in_array($state, array('ppk_minta', 'ppk_katim_kerja', 'ppk_ketupel_kerja', 'ppk_katim_review'), true)
                || ($state === 'verif_ppk' && (int) ($po['ronde_ppk'] ?? 0) > 0))) {
            $aksi['panel_lihat'] = $poId; $aksi['panel_jenis'] = 'revisi'; $aksi['panel_pra'] = 1;
        }

        // Ketua Tim / Ketua Pelaksana di tahap yang tidak punya aksi untuknya (mis. PO sedang menunggu review atau verifikasi): "Lihat PO" = slide
        // review yang sama dengan Daftar Review PO (bukan modal dokumen biasa), dimuat lebih dulu supaya terbuka tanpa loading.
        if (empty($aksi['panel']) && empty($aksi['panel_lihat']) && $poId > 0 && $sent && ($isKatim || $isKetupel)) {
            $aksi['panel_lihat'] = $poId; $aksi['panel_jenis'] = 'review'; $aksi['panel_pra'] = 1;
        }

        // form PO tampil langsung di Tahap 8 juga saat ada revisi: revisi Ketua Tim (Ketua Pelaksana), revisi PPK BLU (yang mengerjakannya)
        $revisiPpk = in_array($state, array('ppk_ketupel_kerja', 'ppk_katim_kerja'), true);
        // Ketua Tim mengedit PO sendiri saat review (tombol "Edit PO" di panel review): halaman dibuka dengan ?edit_po=1
        $editKatim = ($isKatim && in_array($state, array('menunggu_review', 'direvisi', 'ppk_katim_review'), true) && (string) $this->f3->get('GET.edit_po') === '1');
        $formRevisi = (($state === 'perlu_revisi' || $state === 'ppk_ketupel_kerja') && ($isKetupel || $isSuper))
            || ($state === 'ppk_katim_kerja' && $isKatim) || $editKatim;
        if ($formRevisi) {
            $aksi = array('label' => $editKatim ? 'Edit PO' : 'Kerjakan Revisi', 'url' => '#cardPo', 'modal' => '', 'panel' => 0);
            // revisi PPK BLU / perbaikan Ketua Tim: form tetap tampil, dan "Lihat catatan & PO" membuka slide catatan (dengan label asal PPK BLU atau Ketua Tim)
            if ($revisiPpk && $poId > 0 && ($isKatim || $isKetupel)) {
                $aksi['panel_lihat'] = $poId; $aksi['panel_jenis'] = 'revisi'; $aksi['panel_pra'] = 1;
            }
        }

        if (!isset($aksi['panel_jenis'])) { $aksi['panel_jenis'] = ''; }
        if (!isset($aksi['panel_lihat'])) { $aksi['panel_lihat'] = 0; }
        if (!isset($aksi['panel_pra'])) { $aksi['panel_pra'] = 0; }

        // pesan di bawah garis progres
        $info = array('tipe' => 'info', 'html' => '');
        $giliran = (bool) ($sisi && $actor !== '') || ($state === 'verif_mitra' && $isMitra && !$isSuper) || ($state === 'verif_ppk' && $isPpk && !$isSuper) || ($state === 'verif_kabalai' && $isKabalai && !$isSuper);
        $bidang = function ($t, $h) { return array('tipe' => $t, 'html' => $h); };
        switch ($state) {
            case 'menunggu_review':
                $info = $isKatim ? $bidang('warning', 'Silakan buka Review PO, kemudian setujui dokumen atau ajukan revisi disertai catatan.')
                    : ($isKetupel ? $bidang('info', 'PO telah berhasil dikirim dan saat ini tidak dapat diubah. Apabila Ketua Tim OPTI meminta revisi, tombol revisi akan tersedia pada halaman ini.') : $bidang('info', 'PO telah dikirim dan sedang menunggu peninjauan oleh Ketua Tim OPTI.'));
                break;
            case 'direvisi':
                $info = $isKatim ? $bidang('warning', 'Ketua Pelaksana telah mengirimkan revisi. Silakan tinjau kembali PO ini.') : $bidang('info', 'Revisi telah dikirim dan sedang menunggu peninjauan ulang oleh Ketua Tim OPTI.');
                break;
            case 'perlu_revisi':
                $info = ($isKetupel || $isSuper) ? $bidang('warning', 'Ketua Tim OPTI meminta perbaikan. Silakan buka revisi untuk membaca catatan, menyunting PO, dan mengirimkannya kembali.') : $bidang('info', 'Menunggu <b>' . $nk . '</b> memperbaiki PO sesuai catatan Ketua Tim OPTI.');
                break;
            case 'ppk_minta':
                $info = $isKatim ? $bidang('warning', 'PPK BLU meminta revisi. Silakan tentukan apakah revisi dikerjakan sendiri atau didisposisikan kepada ' . $nk . '.') : $bidang('info', 'PPK BLU meminta revisi. Menunggu keputusan Ketua Tim OPTI: dikerjakan sendiri atau didisposisikan kepada Ketua Pelaksana.');
                break;
            case 'ppk_katim_kerja':
                $info = $isKatim ? $bidang('warning', 'Revisi PPK BLU Anda kerjakan sendiri. Anda masih dapat mendisposisikannya kepada ' . $nk . ' sebelum dikirim.') : $bidang('info', 'Revisi PPK BLU sedang dikerjakan oleh Ketua Tim OPTI.');
                break;
            case 'ppk_ketupel_kerja':
                if ($putKatim > 0) {
                    $info = ($isKetupel || $isSuper) ? $bidang('warning', 'Ketua Tim OPTI meminta perbaikan kembali (perbaikan ke-' . $putKatim . '). Catatan ini berasal dari Ketua Tim OPTI, bukan dari PPK BLU.') : $bidang('info', 'Catatan perbaikan Ketua Tim OPTI (ke-' . $putKatim . ') sedang dikerjakan oleh <b>' . $nk . '</b>.');
                } else {
                    $info = ($isKetupel || $isSuper) ? $bidang('warning', 'Ketua Tim OPTI mendisposisikan revisi PPK BLU kepada Anda.') : $bidang('info', 'Revisi PPK BLU didisposisikan kepada <b>' . $nk . '</b>.');
                }
                break;
            case 'ppk_katim_review':
                if ($putKatim > 0) {
                    $info = $isKatim ? $bidang('warning', 'Silakan tinjau hasil perbaikan ke-' . $putKatim . ' dari ' . $nk . ', kemudian kirim ke PPK BLU atau tambahkan catatan perbaikan kembali.') : $bidang('info', 'Hasil perbaikan Ketua Tim OPTI (ke-' . $putKatim . ') menunggu peninjauan ulang.');
                } else {
                    $info = $isKatim ? $bidang('warning', 'Silakan tinjau hasil revisi dari ' . $nk . ', kemudian kirim ke PPK BLU atau tambahkan catatan perbaikan kembali.') : $bidang('info', 'Hasil revisi PPK BLU menunggu peninjauan Ketua Tim OPTI.');
                }
                break;
            case 'aktif':
                if ($kontrakAda) {
                    $info = $bidang('info', '');   // kontrak sudah dibuat: tidak perlu banner, statusnya tampil di kartu Kontrak
                } else {
                    $info = $bidang('info', 'PO disetujui PPK BLU dan langsung aktif. Laporan Akhir (Tahap 10) sudah terbuka, dan BAST (Tahap 11) terbuka setelah PKS (Tahap 6) dibuat dan Laporan Akhir selesai.');
                }
                break;
            case 'verif_mitra':
                $info = ($isMitra && !$isSuper) ? $bidang('warning', 'Silakan buka Verifikasi PO untuk memeriksa PO dan berkas, kemudian lakukan verifikasi.')
                    : $bidang('info', 'PO disetujui Ketua Tim OPTI dan saat ini berada pada <b>Tim Mitra</b>. Humas dapat melihat PO setelah diverifikasi Tim Mitra.');
                break;
            case 'verif_kabalai':
                $info = ($isKabalai && !$isSuper) ? $bidang('warning', 'Silakan buka Verifikasi PO untuk memeriksa PO, kemudian verifikasi atau ajukan revisi disertai catatan.')
                    : $bidang('info', 'PO telah diverifikasi PPK BLU dan saat ini berada pada <b>Kepala Balai</b>. PO menjadi Aktif setelah Kepala Balai memverifikasi.');
                break;
            case 'verif_ppk':
                $info = ($isPpk && !$isSuper) ? $bidang('warning', 'Silakan buka Verifikasi PO untuk memeriksa PO, kemudian lakukan verifikasi atau ajukan revisi disertai catatan.')
                    : $bidang('info', ($rondePpk > 0 ? 'Hasil revisi (ronde ' . $rondePpk . ') telah dikirim kembali kepada <b>PPK BLU</b>.' : 'PO telah diverifikasi Tim Mitra dan saat ini berada pada <b>PPK BLU</b>. Tahap 9 hanya menampilkan posisi PO.'));
                break;
        }

        if ($kbM && isset($info['html'])) { $info['html'] = $gKb($info['html']); }
        // keterangan dibuka / belum dibuka ditampilkan sebagai keterangan tersendiri di kartu status
        $info['baca'] = ''; $info['baca_belum'] = false;
        if ($baca && $info['tipe'] === 'info' && $info['html'] !== '') {
            $info['baca'] = $baca['belum'] ? 'Belum dibuka oleh ' . $baca['penerima'] : 'Telah dibuka oleh ' . $baca['penerima'] . ' pada ' . $baca['waktu'];
            $info['baca_belum'] = (bool) $baca['belum'];
        }

        // kartu status (tampilan): judul, ilustrasi amplop, dan keterangan pihak yang ditunggu
        $judulKartu = array(
            'menunggu_review' => array('Giliran Anda untuk Meninjau PO', 'Menunggu Peninjauan Ketua Tim OPTI'),
            'direvisi' => array('Giliran Anda untuk Meninjau Ulang PO', 'Menunggu Peninjauan Ulang Ketua Tim OPTI'),
            'perlu_revisi' => array('PO Memerlukan Perbaikan', 'Menunggu Perbaikan oleh Ketua Pelaksana'),
            'ppk_minta' => array('Revisi PPK BLU Menunggu Keputusan Anda', 'Menunggu Keputusan Ketua Tim OPTI'),
            'ppk_katim_kerja' => array('Kerjakan Revisi PPK BLU', 'Revisi PPK BLU Sedang Dikerjakan'),
            'ppk_ketupel_kerja' => array('Revisi PPK BLU Didisposisikan kepada Anda', 'Revisi PPK BLU Sedang Dikerjakan'),
            'ppk_katim_review' => array('Giliran Anda untuk Meninjau Hasil Revisi', 'Menunggu Peninjauan Hasil Revisi'),
            'verif_mitra' => array('Giliran Anda untuk Memverifikasi PO', 'Sedang Diverifikasi oleh Tim Mitra'),
            'verif_ppk' => array('Giliran Anda untuk Memverifikasi PO', 'Sedang Diverifikasi oleh PPK BLU'),
            'verif_kabalai' => array('Giliran Anda untuk Memverifikasi PO', 'Sedang Diverifikasi oleh Kepala Balai'),
            'aktif' => array('PO Telah Aktif', 'PO Telah Aktif'),
        );
        if ($putKatim > 0) {
            $judulKartu['ppk_ketupel_kerja'] = array('Perbaikan Ketua Tim Menunggu Anda', 'Perbaikan Ketua Tim Sedang Dikerjakan');
            $judulKartu['ppk_katim_review'] = array('Giliran Anda untuk Meninjau Hasil Perbaikan', 'Menunggu Peninjauan Hasil Perbaikan');
        }
        $adaGiliran = ($info['tipe'] === 'warning');
        $idxJudul = $adaGiliran ? 0 : 1;
        $info['judul'] = isset($judulKartu[$state]) ? $gKb($judulKartu[$state][$idxJudul]) : '';
        $info['eyebrow'] = $adaGiliran ? 'Perlu tindakan' : 'Status PO';
        if ($state === 'aktif') { $info['scene'] = 'selesai'; }
        elseif (in_array($state, array('verif_mitra', 'verif_ppk', 'verif_kabalai'), true)) { $info['scene'] = $adaGiliran ? 'giliran' : 'periksa'; }
        elseif (in_array($state, array('perlu_revisi', 'ppk_katim_kerja', 'ppk_ketupel_kerja'), true)) { $info['scene'] = 'revisi'; }
        else { $info['scene'] = $adaGiliran ? 'giliran' : 'tunggu'; }
        if ($state === 'aktif') { $info['pihak'] = 'Berikutnya: PKS (Humas) dan Laporan Akhir'; }
        else { $info['pihak'] = $adaGiliran ? 'Tindakan oleh: Anda' : 'Menunggu: ' . $pj; }
        $info['langkah'] = 'Langkah ' . ($state === 'aktif' ? count($namaLangkah) : ($cur + 1)) . ' dari ' . count($namaLangkah);
        $info['menunggu'] = in_array($info['scene'], array('tunggu', 'periksa'), true);

        // badge kepala kartu + label tab tahap 8: array(kelas bootstrap, teks panjang, teks pendek)
        $lab = array(
            'belum_pic' => array('po-bdg', 'Siap Terbit PO', 'Siap Terbit'),
            'disusun' => array('po-bdg', 'PO Sedang Disusun', 'Disusun'),
            'menunggu_review' => array('po-bdg', 'Menunggu Review', 'Review'),
            'perlu_revisi' => array('po-bdg po-bdg-red', 'Perlu Revisi', 'Revisi'),
            'direvisi' => array('po-bdg', 'Menunggu Review Ulang', 'Review'),
            'verif_mitra' => array('po-bdg', 'Verifikasi Tim Mitra', 'Tim Mitra'),
            'verif_ppk' => array('po-bdg', 'Verifikasi PPK BLU', 'PPK BLU'),
            'verif_kabalai' => array('po-bdg', 'Verifikasi Kepala Balai', 'Kepala Balai'),
            'ppk_minta' => array('po-bdg po-bdg-red', 'Revisi PPK BLU', 'Revisi PPK'),
            'ppk_katim_kerja' => array('po-bdg po-bdg-red', 'Revisi PPK BLU', 'Revisi PPK'),
            'ppk_ketupel_kerja' => array('po-bdg po-bdg-red', 'Revisi PPK BLU', 'Revisi PPK'),
            'ppk_katim_review' => array('po-bdg', 'Review Hasil Revisi', 'Review'),
            'aktif' => array('po-bdg', 'PO Aktif', 'PO Aktif'),
        );
        if ($putKatim > 0) {
            $lab['ppk_ketupel_kerja'] = array('po-bdg po-bdg-red', 'Perbaikan Ketua Tim', 'Perbaikan');
            $lab['ppk_katim_review'] = array('po-bdg', 'Review Hasil Perbaikan', 'Review');
        }

        if ($kbM && isset($lab[$state]) && $lab[$state][1] === 'Revisi PPK BLU') { $lab[$state][1] = 'Revisi Kepala Balai'; $lab[$state][2] = 'Revisi KBB'; }

        // Penanda di tombol "Lihat PO": PO sedang di meja pengguna ini dan belum pernah dia buka (hilang begitu dibuka)
        $tombolBaru = false;
        if ($baca && $baca['belum']) {
            $pn = (string) $baca['penerima'];
            $tombolBaru = ($pn === 'Ketua Tim' && $isKatim)
                || ($pn === 'Ketua Pelaksana' && ($isKetupel || $isSuper))
                || ($pn === 'Humas' && $isHumas)
                || ($pn === 'Tim Mitra' && $isMitra && !$isSuper)
                || ($pn === 'PPK BLU' && $isPpk && !$isSuper)
                || ($pn === 'Kepala Balai' && $isKabalai && !$isSuper);
        }

        $embedUrl = $poId > 0
            ? $base . '/po-kegiatan/' . $poId . '/edit?embed=1&dari=order'
            : $base . '/po-kegiatan/buat?order_id=' . $orderId . '&embed=1&dari=order';

        // Total waktu pengerjaan PO: sejak didisposisi ke Ketua Pelaksana sampai PO aktif (disetujui PPK BLU / divalidasi Keuangan)
        $totalWaktu = null;
        $tMulaiTot = !empty($order['ketua_pelaksana_at']) ? strtotime((string) $order['ketua_pelaksana_at']) : false;
        if ($tMulaiTot) {
            $tAkhirTot = ($state === 'aktif' && $po && !empty($po['validasi_keuangan_at'])) ? strtotime((string) $po['validasi_keuangan_at']) : false;
            $ujungTot = $tAkhirTot ? $tAkhirTot : time();
            if ($ujungTot >= $tMulaiTot && ($state !== 'aktif' || $tAkhirTot)) {
                $totalWaktu = array(
                    'label' => $tAkhirTot ? 'Waktu pengerjaan PO (sejak didisposisi sampai PO aktif)' : 'Sudah berjalan sejak didisposisi',
                    'lama' => PoAlurWaktu::durasi($ujungTot - $tMulaiTot),
                    'selesai' => (bool) $tAkhirTot,
                );
            }
        }

        return array(
            'state' => $state, 'judul' => $judul, 'deskripsi' => $deskripsi, 'pj' => $pj,
            'ketupel_id' => $ketupelId, 'ketupel_nama' => (string) ($order['ketua_pelaksana_nama'] ?? ''),
            'ketupel_inisial' => $ini,
            'ketupel_at' => $fmt($order['ketua_pelaksana_at'] ?? null),
            'is_ketupel' => $isKetupel, 'is_katim' => $isKatim,
            'boleh_ganti' => ($isKatim && in_array($state, array('belum_pic', 'disusun'), true)),
            'po_id' => $poId, 'nomor_po' => $nomor, 'dikirim_at' => $waktu[0], 'terkirim' => $sent,
            'langkah' => $langkah, 'giliran' => $giliran, 'aksi' => $aksi, 'info' => $info,
            'tampil_form' => (($state === 'disusun' && ($isKetupel || $isSuper)) || $formRevisi),
            'form_revisi' => $formRevisi,
            'bar_judul' => $editKatim ? 'Edit Petunjuk Operasional (PO)' : 'Revisi Petunjuk Operasional (PO)',
            'bar_ket' => $editKatim ? 'sebagai Ketua Tim' : ($revisiPpk ? ($putKatim > 0 ? 'catatan Ketua Tim (perbaikan ke-' . $putKatim . ')' : $gKb('catatan PPK BLU')) : 'catatan Ketua Tim'),
            'put_katim' => $putKatim,
            'revisi_ppk' => ($formRevisi && $revisiPpk),
            'url_ppk' => $urlPpk,
            'embed_url' => $embedUrl,
            'badge_kelas' => $lab[$state][0], 'badge_teks' => $lab[$state][1], 'tab_teks' => $lab[$state][2],
            'aktif' => ($state === 'aktif'),
            'ttd' => $ttd,
            'tombol_baru' => $tombolBaru,
            'total' => $totalWaktu,
        );
    }

    /**
     * Unggah PO yang sudah dicetak dan ditandatangani (Tahap 8). Syarat membuka BAST (Tahap 9).
     * Boleh satu PDF atau satu/beberapa foto JPG/PNG (maks. 10 foto, maks. 30 MB); foto otomatis digabung menjadi satu PDF bernama "PO <nomor>_<judul>".
     * Route: POST /order/@id/po-ttd/unggah
     */
    public function unggahPoTtd($f3, $params) {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $back = "/order/{$id}";

        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            return $this->poTtdBalas($f3, false, "Order Layanan #{$id} tidak ditemukan.", '/order');
        }
        if (!$this->isKetuaTimForOrder($order)) {
            return $this->poTtdBalas($f3, false, 'Akses Ditolak: PO bertanda tangan hanya dapat diunggah oleh Ketua Tim OPTI divisi terkait atau Superadmin.', $back);
        }
        if (($order['status'] ?? '') === 'selesai' && !$this->canEditSubmittedData(true, $id)) {
            return $this->poTtdBalas($f3, false, 'Akses Ditolak: Order telah selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.', $back);
        }

        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        $r = $this->db->exec('SELECT * FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' ORDER BY id DESC LIMIT 1', array(1 => $id));
        $po = $r ? $r[0] : null;
        if (!$po || empty($po['validasi_keuangan_at'])) {
            return $this->poTtdBalas($f3, false, 'PO belum aktif. PO bertanda tangan baru bisa diunggah setelah PPK BLU memverifikasi PO.', $back);
        }
        if (!empty($po['ajuan_id'])) {
            return $this->poTtdBalas($f3, false, 'Sedang ada Ajuan Perbaikan PO yang berjalan. Tunggu keputusan PPK BLU sebelum mengunggah PO bertanda tangan.', $back);
        }
        $bast = (new OptiBast($this->db))->getByOrderId($id);
        if (!empty($bast)) {
            return $this->poTtdBalas($f3, false, 'BAST sudah dibuat, PO bertanda tangan tidak bisa diganti lagi.', $back);
        }
        if (!empty($po['po_ttd_file'])) {
            return $this->poTtdBalas($f3, false, 'PO bertanda tangan sudah diunggah. File tidak bisa diganti.', $back);
        }

        // Satu PDF, atau satu/beberapa foto (JPG/PNG, maks. 10) yang otomatis digabung menjadi satu PDF.
        $berkas = $this->kumpulkanBerkasPoTtd();
        if (!$berkas) {
            $lebih = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
            if ($lebih > 0 && empty($_FILES)) {
                return $this->poTtdBalas($f3, false, 'Ukuran file terlalu besar untuk dikirim. Kurangi jumlah foto atau pilih file yang lebih kecil.', $back);
            }
            return $this->poTtdBalas($f3, false, 'Pilih file PO yang sudah ditandatangani terlebih dahulu.', $back);
        }
        if (count($berkas) > self::PO_TTD_MAKS_FOTO) {
            return $this->poTtdBalas($f3, false, 'Maksimal ' . self::PO_TTD_MAKS_FOTO . ' foto dalam satu kali upload.', $back);
        }
        $mimeOk = array('pdf' => array('application/pdf'), 'jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'), 'png' => array('image/png'));
        $daftarFoto = array();
        $adaPdf = false;
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        foreach ($berkas as $file) {
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > self::PO_TTD_MAKS_BYTE) {
                finfo_close($finfo);
                return $this->poTtdBalas($f3, false, 'Ukuran file maksimal 30 MB. Pilih file yang lebih kecil.', $back);
            }
            if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] <= 0 || !is_uploaded_file($file['tmp_name'])) {
                finfo_close($finfo);
                return $this->poTtdBalas($f3, false, 'Terjadi kesalahan saat mengunggah file. Coba lagi.', $back);
            }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!isset($mimeOk[$ext])) {
                finfo_close($finfo);
                return $this->poTtdBalas($f3, false, 'Format file harus PDF, JPG, atau PNG.', $back);
            }
            $mime = (string) finfo_file($finfo, $file['tmp_name']);
            if (!in_array($mime, $mimeOk[$ext], true)) {
                finfo_close($finfo);
                return $this->poTtdBalas($f3, false, 'Isi file tidak sesuai dengan format PDF, JPG, atau PNG.', $back);
            }
            if ($ext === 'pdf') { $adaPdf = true; } else { $daftarFoto[] = array('tmp' => $file['tmp_name'], 'mime' => $mime, 'ext' => $ext === 'jpeg' ? 'jpg' : $ext); }
        }
        finfo_close($finfo);
        if ($adaPdf && count($berkas) > 1) {
            return $this->poTtdBalas($f3, false, 'Upload satu file PDF saja, atau satu/beberapa foto. PDF tidak bisa dicampur dengan foto.', $back);
        }

        $dir = $this->dirPoTtd();
        $acak = bin2hex(random_bytes(12));
        $adaFoto = !$adaPdf;
        $disimpan = '';
        $namaTampil = '';
        $asal = '';
        $pesan = 'PO berhasil diunggah.';

        if ($adaFoto) {
            // Foto (satu atau banyak) -> satu PDF; nama baku "PO <nomor>_<judul>.pdf"
            try {
                $pdf = '';
                foreach (array(array(2000, 85), array(1600, 70), array(1200, 60)) as $mutu) {
                    $pdf = $this->fotoKePdf($daftarFoto, $mutu[0], $mutu[1]);
                    if (strlen($pdf) <= self::PO_TTD_MAKS_BYTE) { break; }
                }
                if (strlen($pdf) > self::PO_TTD_MAKS_BYTE) {
                    return $this->poTtdBalas($f3, false, 'Hasil PDF dari foto melebihi 30 MB. Kurangi jumlah foto lalu coba lagi.', $back);
                }
                $disimpan = $acak . '.pdf';
                if (file_put_contents($dir . $disimpan, $pdf) === false) { throw new \RuntimeException('gagal menulis PDF'); }
                $nomor = trim((string) ($po['nomor_po'] ?? ''));
                $judul = trim((string) ($po['judul_kegiatan'] ?? ''));
                $dasar = 'PO ' . $nomor . ($judul !== '' ? '_' . $judul : '');
                $dasar = trim(preg_replace('/[\x00-\x1F\\\\:*?"<>|]+/u', ' ', $dasar));
                $dasar = preg_replace('/\s+/u', ' ', $dasar);
                if (function_exists('mb_substr')) { $dasar = mb_substr($dasar, 0, 150, 'UTF-8'); } else { $dasar = substr($dasar, 0, 150); }
                $namaTampil = rtrim($dasar, ' .') . '.pdf';
                $jml = count($daftarFoto);
                $asal = ($jml > 1) ? ($jml . ' foto') : ('Foto ' . strtoupper($daftarFoto[0]['ext']));
                $pesan .= ($jml > 1) ? (' ' . $jml . ' foto otomatis digabung menjadi satu PDF.') : ' Foto otomatis diubah menjadi PDF.';
            } catch (\Throwable $e) {
                error_log('[PO-TTD] konversi foto ke PDF gagal: ' . $e->getMessage());
                @unlink($dir . $acak . '.pdf');
                return $this->poTtdBalas($f3, false, 'Foto belum bisa diubah menjadi PDF. Coba lagi, atau upload dalam bentuk PDF.', $back);
            }
        } else {
            $file = $berkas[0];
            $disimpan = $acak . '.pdf';
            if (!move_uploaded_file($file['tmp_name'], $dir . $disimpan)) {
                return $this->poTtdBalas($f3, false, 'Gagal menyimpan file ke server.', $back);
            }
            $namaTampil = preg_replace('/[\x00-\x1F\\\\\/:*?"<>|]+/u', '-', basename($file['name']));
        }

        $lama = (string) ($po['po_ttd_file'] ?? '');
        $uid = (int) $this->getUserId();
        $unama = isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : (isset($_SESSION['nama_user']) ? $_SESSION['nama_user'] : 'User');
        $this->db->exec(
            'UPDATE po_kegiatan SET po_ttd_file = ?, po_ttd_nama = ?, po_ttd_asal = ?, po_ttd_at = NOW(), po_ttd_oleh_id = ?, po_ttd_oleh_nama = ? WHERE id = ?',
            array(1 => $disimpan, 2 => $namaTampil, 3 => $asal, 4 => $uid, 5 => $unama, 6 => (int) $po['id'])
        );
        if ($lama !== '' && $lama !== $disimpan && basename($lama) === $lama) { @unlink($dir . $lama); }

        $this->logActivity($id, 'po', 'upload_po_ttd', 'Upload PO bertanda tangan. PO Aktif penuh, Laporan Akhir (Tahap 10) terbuka');
        $this->kabariHumasKontrak($order, $po, $unama);
        return $this->poTtdBalas($f3, true, $pesan, $back);
    }

    /**
     * PO bertanda tangan sudah diunggah -> beri tahu Humas (lonceng) sebagai informasi saja. Humas sudah bisa membuat PKS sejak PO diverifikasi Tim Mitra,
     * jadi ini bukan permintaan kerja baru. Daftar PKS ada di menu PKS (/pks). Notifikasi bersifat pelengkap.
     */
    protected function kabariHumasKontrak($order, $po, $pengunggah) {
        $ordId = (int) ($order['id'] ?? 0);
        $poId  = (int) ($po['id'] ?? 0);
        $noPo  = (string) ($po['nomor_po'] ?? '');
        $ordLbl = \NotificationService::formatOrderLabel($order, $ordId);
        $uidCur = (int) $this->getUserId();
        $layananPo = strtolower(trim((string) ($order['jenis_layanan_opti'] ?? 'semua')));

        // 1. Beri tahu Humas / Admin Kontrak jika PKS belum selesai
        if (empty($po['kontrak_dibuat_at'])) {
            try {
                \NotificationService::send($this->db, array(
                    'order_id'        => $ordId,
                    'po_id'           => $poId,
                    'target_role'     => 'humas',
                    'target_layanan'  => 'semua',
                    'judul'           => 'Buat Kontrak PKS',
                    'pesan'           => 'PO ' . $noPo . ' (Order ' . $ordLbl . ') sudah bertanda tangan. Silakan selesaikan PKS.',
                    'tipe'            => 'primary',
                    'icon'            => 'bi-file-earmark-check',
                    'link_url'        => '/pks',
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $pengunggah,
                ));
            } catch (\Throwable $e) {
                error_log('[PO-TTD] notifikasi Humas gagal: ' . $e->getMessage());
            }
        }

        // 2. Beri tahu Ketua Pelaksana bahwa PO bertanda tangan sudah diunggah (Tahap 10 Laporan Akhir terbuka)
        $ketupelId = (int) ($order['ketua_pelaksana_id'] ?? 0);
        if ($ketupelId > 0 && $ketupelId !== $uidCur) {
            try {
                \NotificationService::send($this->db, array(
                    'order_id'        => $ordId,
                    'po_id'           => $poId,
                    'target_role'     => 'tim_kerja',
                    'target_user_id'  => $ketupelId,
                    'target_layanan'  => $layananPo,
                    'judul'           => 'PO Bertanda Tangan Tersedia',
                    'pesan'           => 'PO ' . $noPo . ' (Order ' . $ordLbl . ') sudah bertanda tangan. Pelaksanaan kegiatan berjalan & Tahap Laporan Akhir telah terbuka.',
                    'tipe'            => 'success',
                    'icon'            => 'bi-file-earmark-check-fill',
                    'link_url'        => '/order/' . $ordId . '?tahap=11',
                    'created_by'      => $uidCur ?: null,
                    'created_by_name' => $pengunggah,
                ));
            } catch (\Throwable $e) {}
        }

        // 3. Beri tahu Ketua Tim Mitra
        try {
            \NotificationService::send($this->db, array(
                'order_id'        => $ordId,
                'po_id'           => $poId,
                'target_role'     => 'ketua_tim_mitra',
                'target_layanan'  => 'semua',
                'judul'           => 'PO Bertanda Tangan Diunggah',
                'pesan'           => 'PO ' . $noPo . ' untuk Order ' . $ordLbl . ' telah bertanda tangan dan aktif.',
                'tipe'            => 'info',
                'icon'            => 'bi-file-earmark-check-fill',
                'link_url'        => '/order/' . $ordId,
                'created_by'      => $uidCur ?: null,
                'created_by_name' => $pengunggah,
            ));
        } catch (\Throwable $e) {}
    }

    /**
     * Membuka / mengunduh PO bertanda tangan. Route: GET /order/@id/po-ttd (?unduh=1 untuk mengunduh)
     */
    public function lihatPoTtd($f3, $params) {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        if (!$this->hasPermission('order:view') && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak.');
            $f3->reroute('/order');
            return;
        }
        try { \PoSchema::pastikan($this->db); } catch (\Throwable $e) {}
        $r = $this->db->exec('SELECT po_ttd_file, po_ttd_nama FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' ORDER BY id DESC LIMIT 1', array(1 => $id));
        $nama = $r ? (string) $r[0]['po_ttd_file'] : '';
        $path = $this->dirPoTtd() . $nama;
        if ($nama === '' || basename($nama) !== $nama || !is_file($path)) {
            $this->setFlashError('File PO bertanda tangan tidak ditemukan.');
            $f3->reroute("/order/{$id}");
            return;
        }
        $ext = strtolower(pathinfo($nama, PATHINFO_EXTENSION));
        $tipe = ($ext === 'pdf') ? 'application/pdf' : (($ext === 'png') ? 'image/png' : 'image/jpeg');
        $unduh = (bool) $f3->get('GET.unduh');
        $tampil = (string) $r[0]['po_ttd_nama'];
        $tampil = str_replace('/', '-', $tampil !== '' ? $tampil : $nama);
        $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $tampil);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: ' . $tipe);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($unduh ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($tampil));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /** Folder penyimpanan PO bertanda tangan (di luar folder publik; dibuka lewat route /order/@id/po-ttd). */
    protected function dirPoTtd() {
        $d = dirname(__DIR__, 2) . '/storage/po_ttd/';
        if (!is_dir($d)) { @mkdir($d, 0755, true); }
        return $d;
    }

    /** Balasan unggah PO bertanda tangan: JSON untuk permintaan AJAX, selain itu flash + redirect. */
    protected function poTtdBalas($f3, $ok, $pesan, $kembali) {
        if ($ok) { $this->setFlashSuccess($pesan); } else { $this->setFlashError($pesan); }
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(array('success' => (bool) $ok, 'message' => $pesan));
            return;
        }
        $f3->reroute($kembali);
    }

    /** Susun $_FILES['file_po_ttd'] (satu file atau banyak file) menjadi daftar seragam; entri kosong dibuang. */
    protected function kumpulkanBerkasPoTtd() {
        $out = array();
        if (empty($_FILES['file_po_ttd'])) { return $out; }
        $fl = $_FILES['file_po_ttd'];
        if (is_array($fl['name'])) {
            foreach ($fl['name'] as $i => $n) {
                $out[] = array('name' => $n, 'type' => $fl['type'][$i], 'tmp_name' => $fl['tmp_name'][$i], 'error' => $fl['error'][$i], 'size' => $fl['size'][$i]);
            }
        } else {
            $out[] = $fl;
        }
        $hasil = array();
        foreach ($out as $o) { if ($o['error'] !== UPLOAD_ERR_NO_FILE) { $hasil[] = $o; } }
        return $hasil;
    }

    /**
     * Satu atau beberapa foto (JPG/PNG) -> satu PDF A4, satu foto satu halaman sesuai urutan, skala dijaga.
     * Paper landscape hanya bila semua foto melebar; selain itu portrait. $daftar = array(array('tmp'=>..., 'mime'=>...)).
     * $maks = sisi terpanjang (px), $kualitas = kualitas JPEG. Mengembalikan isi PDF (string); melempar exception bila gagal.
     */
    protected function fotoKePdf($daftar, $maks = 2000, $kualitas = 85) {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) { throw new \RuntimeException('GD tidak aktif'); }
        $halaman = array();
        $semuaLandscape = true;
        foreach ($daftar as $item) {
            $tmp = $item['tmp']; $mime = $item['mime'];
            $info = @getimagesize($tmp);
            if (!$info || $info[0] < 1 || $info[1] < 1) { throw new \RuntimeException('gambar tidak terbaca'); }
            $img = @imagecreatefromstring(file_get_contents($tmp));
            if (!$img) { throw new \RuntimeException('gambar tidak bisa dibuka'); }
            // putar sesuai EXIF (foto dari HP)
            if ($mime === 'image/jpeg' && function_exists('exif_read_data') && function_exists('imagerotate')) {
                $ex = @exif_read_data($tmp);
                $o = (is_array($ex) && isset($ex['Orientation'])) ? (int) $ex['Orientation'] : 1;
                $deg = ($o === 3) ? 180 : (($o === 6) ? -90 : (($o === 8) ? 90 : 0));
                if ($deg !== 0) { $rot = @imagerotate($img, $deg, 0); if ($rot) { imagedestroy($img); $img = $rot; } }
            }
            $w = imagesx($img); $h = imagesy($img);
            if (max($w, $h) > $maks && function_exists('imagescale')) {
                $skala = $maks / max($w, $h);
                $kecil = @imagescale($img, max(1, (int) round($w * $skala)), max(1, (int) round($h * $skala)));
                if ($kecil) { imagedestroy($img); $img = $kecil; $w = imagesx($img); $h = imagesy($img); }
            }
            // latar putih (PNG transparan) lalu simpan sebagai JPEG
            $kanvas = imagecreatetruecolor($w, $h);
            imagefill($kanvas, 0, 0, imagecolorallocate($kanvas, 255, 255, 255));
            imagecopy($kanvas, $img, 0, 0, 0, 0, $w, $h);
            ob_start();
            imagejpeg($kanvas, null, (int) $kualitas);
            $data = ob_get_clean();
            imagedestroy($img); imagedestroy($kanvas);
            if ($w <= $h) { $semuaLandscape = false; }
            $halaman[] = array('w' => $w, 'h' => $h, 'data' => $data);
        }
        if (!$halaman) { throw new \RuntimeException('tidak ada foto'); }

        $land = $semuaLandscape;
        $kotakW = $land ? 275.0 : 188.0;   // mm, A4 dikurangi margin 10 mm dan sedikit ruang agar tidak melompat halaman
        $kotakH = $land ? 188.0 : 275.0;
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>@page{margin:10mm}body{margin:0;text-align:center}.hal{text-align:center}img{display:block;margin:0 auto}</style></head><body>';
        $n = count($halaman);
        foreach ($halaman as $i => $hal) {
            $skala = min($kotakW / $hal['w'], $kotakH / $hal['h']);
            $wMm = round($hal['w'] * $skala, 2); $hMm = round($hal['h'] * $skala, 2);
            $html .= '<div class="hal"' . ($i < $n - 1 ? ' style="page-break-after:always"' : '') . '>'
                   . '<img src="data:image/jpeg;base64,' . base64_encode($hal['data']) . '" style="width:' . $wMm . 'mm;height:' . $hMm . 'mm"></div>';
        }
        $html .= '</body></html>';
        $opt = new \Dompdf\Options();
        $opt->set('isRemoteEnabled', false);
        $dompdf = new \Dompdf\Dompdf($opt);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', $land ? 'landscape' : 'portrait');
        $dompdf->render();
        $out = $dompdf->output();
        if (strncmp($out, '%PDF', 4) !== 0) { throw new \RuntimeException('PDF tidak valid'); }
        return $out;
    }

    /**
     * [BARU] Menunjuk / mengganti Ketua Pelaksana PO dari Tahap 8 halaman detail order.
     * Route: POST /order/@id/tunjuk-ketupel
     * Menulis kolom yang sama dengan halaman /ketua-tim/siap-po (order_layanan.ketua_pelaksana_id + ketua_pelaksana_at).
     * Ganti Ketua Pelaksana hanya boleh selama PO belum dikirim.
     */
    public function tunjukKetupel($f3, $params) {
        $this->requireAuth();
        $id = (int) (isset($params['id']) ? $params['id'] : 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }
        if (!$this->isKetuaTimForOrder($order)) {
            $this->setFlashError('Akses Ditolak: Penunjukan Ketua Pelaksana PO merupakan wewenang Ketua Tim OPTI divisi terkait atau Superadmin.');
            $f3->reroute("/order/{$id}");
            return;
        }
        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }
        if (($order['status'] ?? '') === 'selesai' && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Akses Ditolak: Order telah selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.');
            $f3->reroute("/order/{$id}");
            return;
        }

        $syaratPelaksana = $this->syaratTunjukPelaksanaTerpenuhi($id);
        if (empty($syaratPelaksana['deal']) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Penunjukan Ketua Pelaksana PO belum dibuka: pastikan surat penawaran sudah berstatus DEAL.');
            $f3->reroute("/order/{$id}");
            return;
        }

        $picId = (int) $f3->get('POST.ketua_pelaksana_id');
        if ($picId <= 0) {
            $this->setFlashError('Silakan pilih Ketua Pelaksana PO terlebih dahulu.');
            $f3->reroute("/order/{$id}");
            return;
        }

        $u = $this->db->exec('SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user = ? LIMIT 1', array(1 => $picId));
        if (empty($u)) {
            $this->setFlashError('Personil Ketua Pelaksana yang dipilih tidak ditemukan di data pengguna.');
            $f3->reroute("/order/{$id}");
            return;
        }
        $picNama = $u[0]['nama_user'];

        // Sinkron dengan KetuaTimController::simpanPelaksana():
        // Ketua Tim boleh mengganti pelaksana selama PO belum dikirim; setelah PO dikirim hanya Superadmin/order unlocked.
        try {
            $cek = $this->db->exec('SELECT id, status FROM po_kegiatan WHERE order_id = ?' . \PoSchema::bukanSertifikasi('') . ' ORDER BY id DESC LIMIT 1', array(1 => $id));
        } catch (\Exception $e) {
            $cek = array();
        }
        $poSudahKirim = (!empty($cek) && (string) $cek[0]['status'] !== 'draft');
        if ($poSudahKirim && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('PO sudah dikirim, perubahan Ketua Pelaksana dikunci. Hubungi Superadmin untuk membuka izin edit order ini.');
            $f3->reroute("/order/{$id}");
            return;
        }

        try {
            $this->db->exec('UPDATE order_layanan SET ketua_pelaksana_id = ?, ketua_pelaksana_at = NOW() WHERE id = ?', array(1 => $picId, 2 => $id));
            $userNama = isset($_SESSION['nama_lengkap']) ? $_SESSION['nama_lengkap'] : 'Ketua Tim OPTI';
            $this->logActivity($id, 'po', 'tunjuk_ketupel', "Menunjuk {$picNama} sebagai Ketua Pelaksana PO Kegiatan");
            try {
                $ordLblKp = \NotificationService::formatOrderLabel($order, $id);
                $ptKp = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                $isSpmAktifKp = !empty($order['tanggal_spm_mulai']) || !empty($order['tanggal_terima_sampel']);

                \NotificationService::send($this->db, array(
                    'order_id'        => $id,
                    'target_role'     => 'tim_kerja',
                    'target_user_id'  => $picId,
                    'target_layanan'  => isset($order['jenis_layanan_opti']) ? $order['jenis_layanan_opti'] : 'semua',
                    'judul'           => $isSpmAktifKp ? 'Tugas Susun PO Kegiatan' : 'Ditunjuk Ketua Pelaksana — Catat Data Sampel',
                    'pesan'           => $isSpmAktifKp
                        ? "Anda ditunjuk sebagai Ketua Pelaksana PO order {$ordLblKp} ({$ptKp}). SPM sudah aktif, silakan susun PO Kegiatan."
                        : "Anda ditunjuk sebagai Ketua Pelaksana (PIC PO) order {$ordLblKp} ({$ptKp}). Silakan catat data penerimaan sampel pada Tahap 8 sebelum Ketua Tim mengaktifkan SPM.",
                    'tipe'            => 'primary',
                    'icon'            => 'bi-person-check-fill',
                    'link_url'        => $isSpmAktifKp ? "/po-kegiatan/buat?order_id={$id}" : "/order/{$id}#pane-stage-7",
                    'created_by'      => (int) $this->getUserId(),
                    'created_by_name' => $userNama,
                ));
                if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan' && $isSpmAktifKp) {
                    \NotificationService::send($this->db, array(
                        'order_id'        => $id,
                        'target_role'     => 'pjt_lingkungan',
                        'target_layanan'  => 'lingkungan',
                        'judul'           => 'PO Lingkungan Siap Diproses',
                        'pesan'           => "Ketua Pelaksana ({$picNama}) ditunjuk dan SPM sudah aktif untuk order {$ordLblKp} ({$ptKp}). PO kini siap diproses.",
                        'tipe'            => 'primary',
                        'icon'            => 'bi-clipboard-check',
                        'link_url'        => "/order/{$id}#pane-stage-8",
                        'created_by'      => (int) $this->getUserId(),
                        'created_by_name' => $userNama,
                    ));
                }
            } catch (\Exception $eNotif) {}
            $this->setFlashSuccess('Ketua Pelaksana PO ditetapkan: <strong>' . htmlspecialchars((string) $picNama, ENT_QUOTES, 'UTF-8') . '</strong>. Form PO sekarang tersedia di Tahap 9 untuk yang bersangkutan.');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menetapkan Ketua Pelaksana: ' . $e->getMessage());
        }
        $f3->reroute("/order/{$id}");
    }

    /**
     * Ketua Tim OPTI / Superadmin Menunjuk & Menetapkan PIC Proposal
     * Route: POST /order/@id/tunjuk-pic
     */
    public function tunjukPicProposal($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        if (!$this->isKetuaTimForOrder($order)) {
            $this->setFlashError("Akses Ditolak: Penunjukan PIC Proposal merupakan wewenang Ketua Tim OPTI divisi terkait atau Superadmin.");
            $f3->reroute("/order/{$id}");
            return;
        }

        if (($order['status_tinjauan'] ?? '') !== 'layak' || ($order['status'] ?? '') === 'ditolak') {
            $this->setFlashError("Gagal: Penunjukan PIC hanya dapat dilakukan pada order yang sudah dinyatakan Layak pada Kaji Kelayakan (Tahap 3).");
            $f3->reroute("/order/{$id}");
            return;
        }

        if (($this->isOrderDealOrSelesai($order) || in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'], true)) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError("Akses Ditolak: Penunjukan/perubahan PIC Proposal dikunci karena order telah memasuki tahap Penawaran / DEAL / Selesai. Hubungi Superadmin untuk membuka izin edit.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $post = $f3->get('POST');
        $picId = !empty($post['pic_proposal_id']) ? (int)$post['pic_proposal_id'] : 0;
        $hasWakilField = array_key_exists('pic_proposal_cadangan_id', $post);
        $picCadanganId = $hasWakilField
            ? (!empty($post['pic_proposal_cadangan_id']) ? (int)$post['pic_proposal_cadangan_id'] : null)
            : (!empty($order['pic_proposal_cadangan_id']) ? (int)$order['pic_proposal_cadangan_id'] : null);

        if ($picId <= 0) {
            $this->setFlashError("Silakan pilih personil PIC Utama yang ditugaskan.");
            $f3->reroute("/order/{$id}");
            return;
        }

        if (!empty($picCadanganId) && $picCadanganId === $picId) {
            $this->setFlashError("Gagal: PIC Utama dan Wakil PIC / Sekretaris tidak boleh personil yang sama.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $userPic = $this->db->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user = ?", [1 => $picId]);
        if (empty($userPic)) {
            $this->setFlashError("Gagal: Personil PIC Utama yang dipilih tidak ditemukan di data pengguna.");
            $f3->reroute("/order/{$id}");
            return;
        }
        $picNama = $userPic[0]['nama_user'];

        $picCadanganNama = '';
        if (!empty($picCadanganId)) {
            $userWakil = $this->db->exec("SELECT id_user, nama_user FROM tb_arsipuser WHERE id_user = ?", [1 => $picCadanganId]);
            if (empty($userWakil)) {
                $this->setFlashError("Gagal: Personil Wakil PIC / Sekretaris yang dipilih tidak ditemukan di data pengguna.");
                $f3->reroute("/order/{$id}");
                return;
            }
            $picCadanganNama = $userWakil[0]['nama_user'];
        }

        try {
            $oldPicId = (int)($order['pic_proposal_id'] ?? 0);
            $oldWakilId = (int)($order['pic_proposal_cadangan_id'] ?? 0);

            $this->db->exec(
                "UPDATE order_layanan SET pic_proposal_id = ?, pic_proposal_cadangan_id = ? WHERE id = ?",
                [1 => $picId, 2 => $picCadanganId, 3 => $id]
            );

            // Update jika sudah ada record di opti_proposal_riset
            $this->db->exec(
                "UPDATE opti_proposal_riset SET pic_penyusun_id = ? WHERE order_id = ?",
                [1 => $picId, 2 => $id]
            );

            $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Ketua Tim OPTI');
            $logDesc = "Menetapkan PIC Utama: {$picNama}" . ($picCadanganNama !== '' ? " & Wakil PIC / Sekretaris: {$picCadanganNama}" : '');
            $this->logActivity($id, 'proposal', 'tunjuk_pic', $logDesc);

            // Kirim notifikasi ke PIC Utama & Wakil PIC / Sekretaris yang baru ditunjuk
            try {
                $orderLabel = \NotificationService::formatOrderLabel($order, $id);
                $namaPt = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';

                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'tim_kerja',
                    'target_user_id' => $picId,
                    'target_layanan' => $order['jenis_layanan_opti'] ?? 'selulosa',
                    'judul'          => 'Tugas Susun Proposal',
                    'pesan'          => "Anda ditunjuk sebagai PIC Utama untuk order {$orderLabel} ({$namaPt}).",
                    'tipe'           => 'primary',
                    'icon'           => 'bi-person-check-fill',
                    'link_url'       => "/order/{$id}",
                    'created_by'     => (int)$this->getUserId(),
                    'created_by_name'=> $userNama
                ]);

                if (!empty($picCadanganId)) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => $picCadanganId,
                        'target_layanan' => $order['jenis_layanan_opti'] ?? 'selulosa',
                        'judul'          => 'Tugas Susun Proposal (Wakil PIC / Sekretaris)',
                        'pesan'          => "Anda ditunjuk sebagai Wakil PIC / Sekretaris untuk order {$orderLabel} ({$namaPt}).",
                        'tipe'           => 'primary',
                        'icon'           => 'bi-person-check-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => (int)$this->getUserId(),
                        'created_by_name'=> $userNama
                    ]);
                }

                // Notif & WA ralat ke PIC lama yang digantikan
                $newIds = array_filter([(int)$picId, (int)($picCadanganId ?? 0)]);
                $removedPicIds = array_unique(array_diff(array_filter([$oldPicId, $oldWakilId]), $newIds));
                foreach ($removedPicIds as $remUid) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => (int)$remUid,
                        'target_layanan' => $order['jenis_layanan_opti'] ?? 'selulosa',
                        'judul'          => 'Penugasan Proposal Dialihkan',
                        'pesan'          => "Penugasan Anda pada order {$orderLabel} ({$namaPt}) telah dialihkan ke {$picNama}" . ($picCadanganNama !== '' ? " & {$picCadanganNama}" : "") . ".",
                        'tipe'           => 'warning',
                        'icon'           => 'bi-person-dash-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => (int)$this->getUserId(),
                        'created_by_name'=> $userNama
                    ]);
                }
            } catch (\Exception $eNotif) {}

            $flashMsg = "PIC Proposal berhasil diperbarui — PIC Utama: <strong>{$picNama}</strong>"
                . ($picCadanganNama !== '' ? ", Wakil PIC / Sekretaris: <strong>{$picCadanganNama}</strong>" : '')
                . ". Notifikasi penugasan telah dikirim.";
            $this->setFlashSuccess($flashMsg);
        } catch (\Exception $e) {
            $this->setFlashError("Gagal menetapkan PIC: " . $e->getMessage());
        }

        $f3->reroute("/order/{$id}");
    }

    /**
     * Menampilkan Formulir Permintaan Pelayanan Jasa untuk Tim Mitra
     * Route: GET /order/@id/form-pelayanan
     */
    public function formPelayanan($f3, $params) {
        $this->requireAuth();

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        // Sinkronisasi data dari Surat Masuk jika order berasal dari klaim surat
        if (!empty($order['id_surat_masuk'])) {
            $suratMasukData = null;
            try {
                $repoSurat = new \SuratMasukRepository($this->db, $this->dbSekretariat);
                $suratMasukData = $repoSurat->getSuratById((int)$order['id_surat_masuk']);
            } catch (\Exception $e) {}

            if ($suratMasukData) {
                $picSurat = trim($suratMasukData['pic_pengirim'] ?? ($suratMasukData['nama_pengirim'] ?? ''));
                if (!empty($picSurat)) {
                    $order['pic'] = $picSurat;
                }
                $alamatSurat = trim($suratMasukData['alamat_pengirim'] ?? '');
                if (!empty($alamatSurat)) {
                    $order['alamat'] = $alamatSurat;
                }
                if (!empty($suratMasukData['pengirim'])) {
                    $order['nama_perusahaan'] = \Customer::formatNamaPerusahaan($suratMasukData['pt_cv'] ?? '', $suratMasukData['pengirim']);
                    $order['nmcustomer'] = \Customer::cleanNamaPerusahaan($suratMasukData['pengirim'], $suratMasukData['pt_cv'] ?? '');
                    $order['nmcustomer_murni'] = $order['nmcustomer'];
                    $order['pt_cv'] = $suratMasukData['pt_cv'] ?? $order['pt_cv'];
                }
            }
        }

        $spModel = new SuratPenawaran($this->db);
        $spExisting = $spModel->getByOrderId($id);

        $sp = new \DB\SQL\Mapper($this->db, 'tb_surat_penawaran');
        if (!empty($spExisting['id'])) {
            $sp->load(['id = ?', (int)$spExisting['id']]);
            // Jika surat penawaran nama/perusahaan masih kosong atau draft awal, pastikan sesuai dengan PIC surat
            if (empty($sp->nama) || $sp->nama === '-' || $sp->nama === '—') {
                $sp->nama = ($order['pic'] !== '-' && !empty($order['pic'])) ? $order['pic'] : '';
            }
            if (empty($sp->perusahaan) || $sp->perusahaan === '-' || $sp->perusahaan === '—') {
                $sp->perusahaan = $order['nama_perusahaan'] ?: '';
            }
            if (empty($sp->alamat) || $sp->alamat === '-' || $sp->alamat === '—') {
                $sp->alamat = ($order['alamat'] !== '-' && !empty($order['alamat'])) ? $order['alamat'] : '';
            }
        } else {
            $sp->order_id            = $id;
            $sp->nama                = ($order['pic'] !== '-' && !empty($order['pic'])) ? $order['pic'] : '';
            $sp->perusahaan          = $order['nama_perusahaan'] ?: '';
            $sp->alamat              = ($order['alamat'] !== '-' && !empty($order['alamat'])) ? $order['alamat'] : '';
            $sp->nomor_surat         = $spModel->generateNomorSurat();
            $sp->tanggal_surat       = date('Y-m-d');
            $sp->perihal             = 'Permintaan Pelayanan Jasa OPTI - ' . $order['judul_kegiatan'];
            $sp->nominal_penawaran   = (float)($order['estimasi_biaya'] ?: 0);
            $sp->jenis_layanan       = ($order['jenis_layanan_opti'] === 'lingkungan') ? 'lingkungan' : 'selulosa';
            $sp->permintaan_melalui  = !empty($order['media_permohonan']) ? $order['media_permohonan'] : 'surat';
            $sp->status_respon_klien = 'draft';
            $sp->status              = 'draft';
            $sp->penjelasan          = $order['deskripsi'] ?: '';
        }

        $arsipUser = new \DB\SQL\Mapper($this->db, 'tb_arsipuser');
        $daftarPegawai = $arsipUser->find(null, ['order' => 'nama_user ASC']);

        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanDone = (!empty($order['status_tinjauan']) && in_array($order['status_tinjauan'], ['layak', 'tidak_layak'])) 
            || (!empty($tinjauan) && empty($tinjauan['is_draft']) && !empty($tinjauan['keputusan']));
        $isStillDraftStatus = in_array($order['status'] ?? '', ['permintaan_masuk', 'draft', 'draft_disimpan', ''], true);
        $alreadyDisposed = !$isStillDraftStatus && (
            (($order['status'] ?? '') === 'baru' && ($order['status_tinjauan'] ?? '') === 'menunggu')
            || (!empty($tinjauan) && empty($tinjauan['is_draft']))
        );
        $hasMovedBeyond = in_array($order['status'] ?? '', ['siap_penawaran', 'penawaran', 'negosiasi', 'deal', 'menunggu_pembayaran', 'terbayar_sebagian', 'lunas', 'po_terbit', 'spm_aktif', 'selesai', 'ditolak']);
        $isSubmitted = ($tinjauanDone || $alreadyDisposed || $hasMovedBeyond || $this->isOrderDealOrSelesai($order));
        $canEdit = ($this->hasPermission('order:form_pelayanan') || $this->isSuperadmin() || $this->isTimMitra()) && $this->canEditSubmittedData($isSubmitted, (int)$id);

        $f3->set('order', $order);
        $f3->set('sp', $sp);
        $f3->set('tinjauan', $tinjauan);
        $f3->set('daftar_pegawai', $daftarPegawai);
        $f3->set('can_edit', $canEdit);
        $f3->set('opsi_permintaan', [
            'telepon'          => 'Telepon',
            'fax'              => 'Fax',
            'surat'            => 'Surat',
            'email'            => 'E-mail',
            'whatsapp'         => 'WhatsApp',
            'website'          => 'Website',
            'datang_langsung'  => 'Datang langsung',
        ]);
        $f3->set('opsi_bidang', [
            'riset'            => 'Riset',
            'standardisasi'    => 'Standardisasi',
            'pengujian'        => 'Pengujian',
            'sertifikasi'      => 'Sertifikasi',
            'kalibrasi'        => 'Kalibrasi',
            'konsultansi'      => 'Konsultansi',
            'pelatihan_teknis' => 'Pelatihan Teknis',
            'perekayasaan'     => 'Perekayasaan',
            'lainnya'          => 'Lainnya',
        ]);
        $f3->set('opsi_kirim_ke', [
            'selulosa'    => 'Selulosa',
            'lingkungan'  => 'Lingkungan',
        ]);

        // Audit Tahap 2: Formulir Permintaan Pelayanan Jasa dibuka / diisi pertama kali (First Time Only)
        $currentUserId = (int)$this->getUserId();
        $currentUserNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Petugas');
        if ($currentUserId > 0) {
            StageAudit::recordDibaca($this->db, $id, 2, $currentUserId, $currentUserNama, 'Tim Mitra');
            try {
                $hasLogged = $this->db->exec(
                    "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND aksi = 'melihat_tahap_2' LIMIT 1",
                    [1 => $id, 2 => $currentUserId]
                );
                if (empty($hasLogged)) {
                    $this->logActivity($id, 'order', 'melihat_tahap_2', 'Melihat disposisi permohonan layanan');
                }
            } catch (\Exception $e) {}
        }

        $this->render('tim_mitra/surat Pelayanan/form.html', 'Formulir Pelayanan Jasa', 'order');
    }

    /**
     * Memproses simpan Formulir Permintaan Pelayanan Jasa
     * Route: POST /order/@id/form-pelayanan
     */
    public function formPelayananPost($f3, $params) {
        $id = (int)($params['id'] ?? 0);
        $isAjax = ($f3->get('AJAX') || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'));

        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Akses Ditolak: Pengisian formulir pelayanan jasa merupakan wewenang Tim Mitra Industri atau Superadmin.']);
                exit;
            }
            $this->setFlashError("Akses Ditolak: Pengisian formulir pelayanan jasa merupakan wewenang Tim Mitra Industri atau Superadmin.");
            $f3->reroute("/order/{$id}#pane-stage-2");
            return;
        }

        $post = $f3->get('POST');

        $aksi = $post['aksi'] ?? ($post['action_btn'] ?? 'simpan');
        $actionBtn = ($aksi === 'kirim' || $aksi === 'kirim_katim') ? 'kirim_katim' : 'simpan';
        $rawJenis = $post['jenis_layanan'] ?? ($post['jenis_layanan_opti'] ?? '');
        if ($actionBtn === 'kirim_katim' && !in_array($rawJenis, ['selulosa', 'lingkungan'])) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Silakan pilih Divisi OPTI (OPTI Selulosa atau OPTI Lingkungan) sebelum meneruskan ke Ketua Tim.']);
                exit;
            }
            $this->setFlashError("Silakan pilih Divisi OPTI (OPTI Selulosa atau OPTI Lingkungan) sebelum meneruskan ke Ketua Tim.");
            $f3->reroute("/order/{$id}#pane-stage-2");
            return;
        }
        $jenisLayanan = in_array($rawJenis, ['selulosa', 'lingkungan']) ? $rawJenis : 'belum_ditentukan';
        $nama = trim($post['nama'] ?? '');
        $perusahaan = trim($post['perusahaan'] ?? '');
        $alamat = trim($post['alamat'] ?? '');
        $penjelasan = trim($post['penjelasan'] ?? ($post['deskripsi'] ?? ''));
        $orderModel = new OrderLayanan($this->db);
        $orderPreload = $orderModel->getById($id);
        $permintaanMelalui = trim($post['permintaan_melalui'] ?? '');
        if (empty($permintaanMelalui)) {
            $permintaanMelalui = ($orderPreload && !$orderPreload->dry() && !empty($orderPreload->media_permohonan))
                ? $orderPreload->media_permohonan
                : (($orderPreload && !$orderPreload->dry() && !empty($orderPreload->id_surat_masuk)) ? 'surat' : 'whatsapp');
        }
        $permintaanMelalui = strtolower($permintaanMelalui);
        if ($permintaanMelalui === 'surat_resmi') {
            $permintaanMelalui = 'surat';
        }
        $pegawaiId = !empty($post['pegawai_id']) ? (int)$post['pegawai_id'] : null;

        // Parameter Kaji Kelayakan
        $keputusan = $post['keputusan_kelayakan'] ?? ($post['keputusan'] ?? 'dapat_dilaksanakan');
        $sdmTersedia = !empty($post['sdm_tersedia']) ? 1 : 0;
        $peralatanTersedia = (!empty($post['peralatan_tersedia']) || !empty($post['alat_tersedia'])) ? 1 : 0;
        $bahanTersedia = (!empty($post['bahan_tersedia']) || !empty($post['bahan_kimia_tersedia'])) ? 1 : 0;
        $metodeTersedia = (!empty($post['metode_tersedia']) || !empty($post['metode_uji_tersedia'])) ? 1 : 0;
        $catatanKelayakan = trim($post['catatan_kelayakan'] ?? '');
        $alasanPenolakan = trim($post['alasan_penolakan'] ?? '');
        $userId = $this->getUserId() ?? 1;

        $sertakanKaji = !empty($post['sertakan_kaji_kelayakan']) && $post['sertakan_kaji_kelayakan'] === '1';

        // Validasi: Alasan penolakan wajib diisi jika keputusan tidak dapat dilaksanakan dan kaji kelayakan disertakan
        if ($actionBtn === 'kirim_katim' && $sertakanKaji && $keputusan === 'tidak_dapat_dilaksanakan' && empty($alasanPenolakan)) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => "Alasan penolakan wajib diisi jika permohonan 'Tidak Dapat Dilaksanakan'."]);
                exit;
            }
            $this->setFlashError("Alasan penolakan wajib diisi jika permohonan 'Tidak Dapat Dilaksanakan'.");
            $f3->reroute("/order/{$id}#pane-stage-2");
            return;
        }

        try {
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getById($id);
            if (!$order || $order->dry()) {
                throw new \Exception("Order #{$id} tidak ditemukan.");
            }

            // Formulir pelayanan terkunci jika sudah didisposisikan ke Ketua Tim (Tahap 3),
            // Kaji Kelayakan telah diputuskan/disetujui, atau order telah berlanjut ke tahap berikutnya,
            // kecuali dibuka izin edit oleh Superadmin.
            $tinjauanExisting = $orderModel->getTinjauanKelayakan($id);
            $tinjauanDone = (!empty($order->status_tinjauan) && in_array($order->status_tinjauan, ['layak', 'tidak_layak'])) 
                || (!empty($tinjauanExisting) && empty($tinjauanExisting['is_draft']) && !empty($tinjauanExisting['keputusan']));
            $isStillDraftStatus = in_array($order->status ?? '', ['permintaan_masuk', 'draft', 'draft_disimpan', ''], true);
            $alreadyDisposed = !$isStillDraftStatus && (
                (($order->status ?? '') === 'baru' && ($order->status_tinjauan ?? '') === 'menunggu')
                || (!empty($tinjauanExisting) && empty($tinjauanExisting['is_draft']))
            );
            $hasMovedBeyond = in_array($order->status ?? '', ['siap_penawaran', 'penawaran', 'negosiasi', 'deal', 'menunggu_pembayaran', 'terbayar_sebagian', 'lunas', 'po_terbit', 'spm_aktif', 'selesai', 'ditolak']);
            $orderCast = $order->cast();

            $isPelayananSubmitted = ($tinjauanDone || $alreadyDisposed || $hasMovedBeyond || $this->isOrderDealOrSelesai($orderCast));
            if ($isPelayananSubmitted && !$this->canEditSubmittedData(true, $id)) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'message' => 'Akses ditolak: Formulir pelayanan telah disubmit / DEAL / Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.']);
                    exit;
                }
                $this->setFlashError('Akses ditolak: Formulir pelayanan telah disubmit / DEAL / Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.');
                $f3->reroute("/order/{$id}#pane-stage-2");
                return;
            }

            $oldJenisLayanan = strtolower(trim((string)($order->jenis_layanan_opti ?? '')));
            $order->jenis_layanan_opti = $jenisLayanan;
            $order->deskripsi = !empty($penjelasan) ? trim($penjelasan) : null;
            $order->media_permohonan = $permintaanMelalui;
            $this->db->exec(
                "UPDATE order_layanan SET jenis_layanan_opti = ?, deskripsi = ?, media_permohonan = ? WHERE id = ?",
                [$jenisLayanan, !empty($penjelasan) ? trim($penjelasan) : null, $permintaanMelalui, $id]
            );

            // Update kontak/alamat di tb_customer jika kosong/diperbarui (tanpa menimpa nama instansi master dengan pt_cv keliru)
            if (!empty($order->id_customer)) {
                $custRow = $this->db->exec("SELECT pt_cv FROM tb_customer WHERE id_customer = ? LIMIT 1", [1 => (int)$order->id_customer]);
                $ptCvMaster = !empty($custRow[0]['pt_cv']) ? (string)$custRow[0]['pt_cv'] : '';
                $custUpdates = [];
                $custParams = [];
                if (!empty($nama)) {
                    $custUpdates[] = "contactperson_opti = ?";
                    $custParams[] = $nama;
                }
                if (!empty($alamat)) {
                    $custUpdates[] = "alamatcustomer = ?";
                    $custParams[] = $alamat;
                }
                if (!empty($custUpdates)) {
                    $custParams[] = (int)$order->id_customer;
                    $this->db->exec("UPDATE tb_customer SET " . implode(', ', $custUpdates) . " WHERE id_customer = ?", $custParams);
                }
            }

            // Sinkronisasi ke tb_surat_penawaran HANYA pada draf SP terbaru (jangan menimpa SP terbit/DEAL/batal)
            try {
                $spModel = new \DB\SQL\Mapper($this->db, 'tb_surat_penawaran');
                $spModel->load(['order_id = ? AND status = ?', $id, 'draft'], ['order' => 'id DESC']);
                if (!$spModel->dry()) {
                    if (!empty($nama)) $spModel->nama = $nama;
                    if (!empty($perusahaan)) $spModel->perusahaan = $perusahaan;
                    if (!empty($alamat)) $spModel->alamat = $alamat;
                    $spModel->penjelasan = !empty($penjelasan) ? trim($penjelasan) : null;
                    $spModel->permintaan_melalui = $permintaanMelalui;
                    if (!empty($pegawaiId)) $spModel->pegawai_id = $pegawaiId;
                    if (!empty($jenisLayanan) && $jenisLayanan !== 'belum_ditentukan') {
                        $spModel->jenis_layanan = ($jenisLayanan === 'lingkungan') ? 'opti_lingkungan' : 'opti_selulosa';
                    }
                    $spModel->updated_at = date('Y-m-d H:i:s');
                    $spModel->save();
                }
            } catch (\Exception $eSp) {}

            if ($actionBtn === 'kirim_katim') {
                // Jika order sudah melewati Tahap 3/4/5 (mode koreksi Superadmin / unlocked),
                // JANGAN mereset status order, kaji kelayakan final, proposal, maupun PIC yang sudah ditetapkan.
                $sudahLewatTahap2 = ($alreadyDisposed || $tinjauanDone || $hasMovedBeyond || $this->isOrderDealOrSelesai($orderCast));
                if ($sudahLewatTahap2) {
                    $order->jenis_layanan_opti = $jenisLayanan;
                    $order->deskripsi = !empty($penjelasan) ? trim($penjelasan) : null;
                    $order->media_permohonan = $permintaanMelalui;
                    $order->save();

                    $this->logActivity($id, 'form_pelayanan', 'koreksi_form_pelayanan', 'Menyimpan koreksi data Formulir Pelayanan tanpa mereset progres tahap selanjutnya');
                } else {
                    // STANDAR SOP (berlaku sama untuk Tim Mitra maupun Superadmin):
                    // Tahap 2 selalu mendisposisikan ke Tahap 3 (Ketua Tim OPTI) untuk Kaji Ulang Kelayakan & Penunjukan PIC.
                    // Jika 4 pilar & catatan kaji kelayakan disertakan di Tahap 2, simpan sebagai draf (is_draft = 1)
                    // agar catatan 4 pilar tetap muncul di Tahap 3 tanpa melompati Tahap 3 ke Tahap 4.
                    if ($sertakanKaji) {
                        $tinjauanData = [
                            'sdm_tersedia'       => $sdmTersedia,
                            'sdm_catatan'        => trim($post['sdm_catatan'] ?? $catatanKelayakan),
                            'peralatan_tersedia' => $peralatanTersedia,
                            'peralatan_catatan'  => trim($post['peralatan_catatan'] ?? $catatanKelayakan),
                            'bahan_tersedia'     => $bahanTersedia,
                            'bahan_catatan'      => trim($post['bahan_catatan'] ?? $catatanKelayakan),
                            'metode_tersedia'    => $metodeTersedia,
                            'metode_catatan'     => trim($post['metode_catatan'] ?? $catatanKelayakan),
                            'keputusan'          => $keputusan,
                            'alasan_penolakan'   => $alasanPenolakan,
                            'pic_proposal_id'    => null
                        ];
                        $orderModel->simpanTinjauanKelayakan($id, $tinjauanData, $userId, true);
                        $order->load(['id = ?', $id]);
                    }

                    $order->status = 'baru';
                    $order->jenis_layanan_opti = $jenisLayanan;
                    $order->status_tinjauan = 'menunggu';
                    $order->status_proposal_biaya = 'draft';
                    $order->pic_proposal_id = null; // Biarkan Ketua Tim yang menunjuk PIC
                    $order->deskripsi = !empty($penjelasan) ? trim($penjelasan) : null;
                    $order->media_permohonan = $permintaanMelalui;
                    $order->save();

                    $this->logActivity($id, 'form_pelayanan', 'disposisi_layanan', 'Disposisi layanan ke Ketua Tim OPTI ' . ucfirst($jenisLayanan));

                    // Notifikasi ke Ketua Tim Layanan OPTI & Tim Mitra (Standar SOP: Kaji Kelayakan & PIC oleh Ketua Tim)
                    if (in_array($jenisLayanan, ['selulosa', 'lingkungan'])) {
                        try {
                            $orderLabel = \NotificationService::formatOrderLabel($order, $id);
                            $actorName = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Tim Mitra');

                            \NotificationService::send($this->db, [
                                'order_id'       => $id,
                                'target_role'    => 'ketua_tim',
                                'target_layanan' => $jenisLayanan,
                                'judul'          => 'Kaji Kelayakan Diperlukan',
                                'pesan'          => "Order {$orderLabel}" . (!empty($perusahaan) ? " ({$perusahaan})" : "") . " siap dikaji kelayakan.",
                            'tipe'           => 'primary',
                            'icon'           => 'bi-clipboard2-check',
                            'link_url'       => "/order/{$id}",
                            'created_by'     => $userId,
                            'created_by_name'=> $actorName
                        ]);
                        } catch (\Exception $eNotif) {}
                    }

                    // Audit Waktu & Pengirim Tahap 2 (First time only)
                    StageAudit::recordKirim(
                        $this->db,
                        $id,
                        2,
                        'Formulir Permintaan Pelayanan Jasa (F.PJT-08-01/02)',
                        $userId,
                        $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Tim Mitra'),
                        'Tim Mitra',
                        null,
                        'Diteruskan ke Ketua Tim ' . ucfirst($jenisLayanan)
                    );

                    $this->setFlashSuccess("Formulir Pelayanan Jasa berhasil dikirim ke <strong>Ketua Tim OPTI " . ucfirst($jenisLayanan) . "</strong> untuk Kaji Ulang Kelayakan Teknis &amp; Penunjukan PIC (Tahap 3).");
                }
                if ($sudahLewatTahap2) {
                    if (
                        in_array($oldJenisLayanan, ['selulosa', 'lingkungan'], true)
                        && in_array($jenisLayanan, ['selulosa', 'lingkungan'], true)
                        && $oldJenisLayanan !== $jenisLayanan
                    ) {
                        $oldPicDivIds = array_values(array_unique(array_filter([
                            (int)($order->pic_proposal_id ?? 0),
                            (int)($order->pic_proposal_cadangan_id ?? 0)
                        ])));
                        if (!$hasMovedBeyond) {
                            $this->db->exec("UPDATE order_layanan SET pic_proposal_id = NULL, pic_proposal_cadangan_id = NULL WHERE id = ?", [1 => $id]);
                        }
                        $this->logActivity($id, 'form_pelayanan', 'alih_divisi', 'Mengalihkan divisi OPTI dari ' . ucfirst($oldJenisLayanan) . ' ke ' . ucfirst($jenisLayanan));
                        try {
                            $orderLabelSwitch = \NotificationService::formatOrderLabel($order, $id);
                            $actorNameSwitch = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Superadmin');
                            $ptTxt = !empty($perusahaan) ? " ({$perusahaan})" : "";

                            // Notif & WA ralat ke PIC lama jika sebelumnya sudah ditugaskan
                            foreach ($oldPicDivIds as $oldPicUid) {
                                \NotificationService::send($this->db, [
                                    'order_id'       => $id,
                                    'target_role'    => 'tim_kerja',
                                    'target_user_id' => $oldPicUid,
                                    'target_layanan' => $oldJenisLayanan,
                                    'judul'          => 'Ralat: Penugasan Dialihkan ke Divisi Lain',
                                    'pesan'          => "Order {$orderLabelSwitch}{$ptTxt} telah dialihkan dari OPTI " . ucfirst($oldJenisLayanan) . " ke OPTI " . ucfirst($jenisLayanan) . ", sehingga penugasan Anda dibatalkan.",
                                    'tipe'           => 'warning',
                                    'icon'           => 'bi-arrow-left-right',
                                    'link_url'       => "/order/{$id}",
                                    'created_by'     => $userId,
                                    'created_by_name'=> $actorNameSwitch
                                ]);
                            }

                            // Notif & WA ke Ketua Tim divisi BARU
                            \NotificationService::send($this->db, [
                                'order_id'       => $id,
                                'target_role'    => 'ketua_tim',
                                'target_layanan' => $jenisLayanan,
                                'judul'          => 'Disposisi Order Dialihkan',
                                'pesan'          => "Order {$orderLabelSwitch}{$ptTxt} dialihkan dari OPTI " . ucfirst($oldJenisLayanan) . " ke OPTI " . ucfirst($jenisLayanan) . " dan siap ditindaklanjuti.",
                                'tipe'           => 'primary',
                                'icon'           => 'bi-arrow-left-right',
                                'link_url'       => "/order/{$id}",
                                'created_by'     => $userId,
                                'created_by_name'=> $actorNameSwitch
                            ]);

                            // Notif & WA ralat ke Ketua Tim divisi LAMA
                            \NotificationService::send($this->db, [
                                'order_id'       => $id,
                                'target_role'    => 'ketua_tim',
                                'target_layanan' => $oldJenisLayanan,
                                'judul'          => 'Ralat: Order Dialihkan ke Divisi Lain',
                                'pesan'          => "Order {$orderLabelSwitch}{$ptTxt} telah dialihkan ke OPTI " . ucfirst($jenisLayanan) . ", sehingga tidak perlu diproses oleh OPTI " . ucfirst($oldJenisLayanan) . ".",
                                'tipe'           => 'warning',
                                'icon'           => 'bi-info-circle-fill',
                                'link_url'       => "/order/{$id}",
                                'created_by'     => $userId,
                                'created_by_name'=> $actorNameSwitch
                            ]);
                        } catch (\Exception $eNotifSwitch) {}
                        $this->setFlashSuccess("Divisi OPTI berhasil dialihkan ke <strong>OPTI " . ucfirst($jenisLayanan) . "</strong>. Notifikasi &amp; WA ralat otomatis telah dikirim ke Ketua Tim divisi lama dan baru.");
                    } else {
                        $this->setFlashSuccess("Koreksi data Formulir Pelayanan berhasil disimpan tanpa mengubah progres tahap berikutnya.");
                    }
                }
            } else {
                if (in_array($order->status, ['permintaan_masuk', 'draft', 'draft_disimpan', ''], true) || empty($order->status)) {
                    $order->status = 'draft_disimpan';
                    if (empty($order->status_tinjauan) || in_array($order->status_tinjauan, ['belum_ditinjau', 'menunggu'], true)) {
                        $order->status_tinjauan = 'belum_ditinjau';
                    }
                }
                $order->jenis_layanan_opti = $jenisLayanan;
                $order->deskripsi = !empty($penjelasan) ? trim($penjelasan) : null;
                $order->media_permohonan = $permintaanMelalui;
                $order->save();
                if ($sertakanKaji && !$tinjauanDone) {
                    $tinjauanData = [
                        'sdm_tersedia'       => $sdmTersedia,
                        'sdm_catatan'        => trim($post['sdm_catatan'] ?? $catatanKelayakan),
                        'peralatan_tersedia' => $peralatanTersedia,
                        'peralatan_catatan'  => trim($post['peralatan_catatan'] ?? $catatanKelayakan),
                        'bahan_tersedia'     => $bahanTersedia,
                        'bahan_catatan'      => trim($post['bahan_catatan'] ?? $catatanKelayakan),
                        'metode_tersedia'    => $metodeTersedia,
                        'metode_catatan'     => trim($post['metode_catatan'] ?? $catatanKelayakan),
                        'keputusan'          => $keputusan,
                        'alasan_penolakan'   => $alasanPenolakan,
                        'pic_proposal_id'    => null
                    ];
                    $orderModel->simpanTinjauanKelayakan($id, $tinjauanData, $userId, true);
                }
                $this->logActivity($id, 'form_pelayanan', 'simpan_draft', 'Simpan draf formulir pelayanan (OPTI ' . ucfirst($jenisLayanan) . ')');
                $this->setFlashSuccess("Draf Surat Permintaan Pelayanan Jasa berhasil disimpan (Status: <strong>Draft Disimpan</strong>).");
            }

            // Sinkronisasi divisi ke sil2020.tb_arsipsurat hanya jika divisi layanan sudah ditetapkan (selulosa / lingkungan)
            if (!empty($order->id_surat_masuk) && in_array($jenisLayanan, ['selulosa', 'lingkungan'], true)) {
                $namaLayananArsip = ($jenisLayanan === 'selulosa') ? 'OPTI_Selulosa' : 'OPTI_lingkungan';
                try {
                    $dbArsipSync = $this->dbSekretariat ?: $this->db;
                    $dbArsipSync->exec(
                        "UPDATE tb_arsipsurat SET nama_layanan = ? WHERE id_arsip = ?",
                        [1 => $namaLayananArsip, 2 => (int)$order->id_surat_masuk]
                    );
                } catch (\Exception $eArsip) {}
            }

            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => ($actionBtn === 'simpan') ? 'Draf formulir pelayanan berhasil disimpan.' : 'Formulir pelayanan berhasil dikirim ke Ketua Tim.',
                    'action' => $actionBtn,
                    'status' => $order->status,
                    'jenis_layanan' => $jenisLayanan,
                    'redirect' => ($actionBtn === 'simpan') ? null : $f3->get('BASE') . "/order/{$id}#pane-stage-3"
                ]);
                exit;
            }

            if ($actionBtn === 'simpan') {
                $f3->reroute("/order/{$id}#pane-stage-2");
            } else {
                $f3->reroute("/order/{$id}#pane-stage-3");
            }
        } catch (\Exception $e) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan form pelayanan: ' . $e->getMessage()]);
                exit;
            }
            $this->setFlashError("Gagal menyimpan form pelayanan: " . $e->getMessage());
            $f3->reroute("/order/{$id}#pane-stage-2");
        }
    }

    /**
     * Halaman Pusat Tugas Proposal Teknis (Khusus PIC & Monitoring Ka Tim / Superadmin)
     * Route: GET /proposal
     */
    public function proposalIndex($f3) {
        $this->renderTahap4Index($f3, 'all');
    }

    /**
     * Redirect legacy /tarif-parameter ke Daftar Proposal terpadu
     * Route: GET /tarif-parameter
     */
    public function tarifParameterIndex($f3) {
        $f3->reroute('/proposal');
    }

    private function renderTahap4Index($f3, string $mode = 'all') {
        $this->requireAuth();
        $userId = (int)$this->getUserId();
        $userRole = $this->getUserRole();
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTim = $this->isKetuaTim();
        $isTimKerja = ($userRole === 'tim_kerja');
        $isPjtLingkungan = $this->isPjtLingkungan();

        $isTeknisTahap4 = $isSuperadmin || $isKetuaTim || $isTimKerja || $isPjtLingkungan || $this->isKepalaLabLingkungan();
        if (!$isTeknisTahap4) {
            $this->setFlashError("Akses Ditolak: Halaman ini hanya untuk Tim Kerja (PIC) atau Ketua Tim OPTI.");
            $f3->reroute('/order');
            return;
        }

        // Parameter filter status, pencarian, bulan, dan tahun
        $filterStatus = $f3->get('GET.status') ?: 'semua';
        $filterSearch = trim($f3->get('GET.q') ?? '');
        $currentYear  = date('Y');
        $filterTahun  = $f3->exists('GET.tahun') ? trim($f3->get('GET.tahun')) : $currentYear;
        $filterBulan  = $f3->exists('GET.bulan') ? trim($f3->get('GET.bulan')) : 'all';
        $daftarTahun  = range((int)$currentYear, (int)$currentYear - 4);
        $daftarBulan  = [
            '01' => 'Januari',
            '02' => 'Februari',
            '03' => 'Maret',
            '04' => 'April',
            '05' => 'Mei',
            '06' => 'Juni',
            '07' => 'Juli',
            '08' => 'Agustus',
            '09' => 'September',
            '10' => 'Oktober',
            '11' => 'November',
            '12' => 'Desember'
        ];

        $sql = "SELECT o.id, o.nomor_permintaan, o.nomor_order, c.nmcustomer AS nama_perusahaan, c.pt_cv, o.judul_kegiatan, 
                       o.jenis_layanan_opti, o.spm_layanan, o.spm_durasi_nilai, o.spm_durasi_satuan,
                       o.tanggal_masuk, o.tanggal_spm_mulai, o.tanggal_terima_sampel, o.tanggal_deadline_spm,
                       o.status, o.status_pelaksanaan,
                       o.pic_proposal_id, o.pic_proposal_cadangan_id, o.status_proposal_biaya,
                       COALESCE(NULLIF(p.estimasi_total_biaya, 0), NULLIF(o.estimasi_biaya, 0), (SELECT SUM(total_biaya_item) FROM opti_kalkulasi_uji_lingkungan WHERE order_id = o.id), 0) AS estimasi_total_biaya,
                       COALESCE(NULLIF(p.estimasi_total_biaya, 0), NULLIF(o.estimasi_biaya, 0), (SELECT SUM(total_biaya_item) FROM opti_kalkulasi_uji_lingkungan WHERE order_id = o.id), 0) AS estimasi_biaya,
                       p.id AS proposal_id, p.judul_proposal, p.durasi_kegiatan, p.durasi_kegiatan AS proposal_durasi,
                       p.file_proposal, p.status_proposal, 
                       p.catatan_revisi, p.disetujui_ketua_at, p.disetujui_ketua_at AS proposal_disetujui_at,
                       u.nama_user AS pic_nama,
                       u_cadangan.nama_user AS pic_cadangan_nama
                FROM order_layanan o
                LEFT JOIN tb_customer c ON o.id_customer = c.id_customer
                LEFT JOIN opti_proposal_riset p ON o.id = p.order_id
                LEFT JOIN tb_arsipuser u ON o.pic_proposal_id = u.id_user
                LEFT JOIN tb_arsipuser u_cadangan ON o.pic_proposal_cadangan_id = u_cadangan.id_user
                WHERE 1=1 
                  AND o.jenis_layanan_opti IN ('selulosa', 'lingkungan')
                  AND (o.status_tinjauan = 'layak' OR o.id IN (SELECT order_id FROM opti_tinjauan_kelayakan WHERE is_draft = 0 AND keputusan = 'dapat_dilaksanakan'))
                  AND o.status NOT IN ('batal', 'ditolak', 'draft_disimpan', 'permintaan_masuk', 'draft') ";
        
        $params = [];
        if (in_array($mode, ['selulosa', 'lingkungan'], true)) {
            $sql .= " AND o.jenis_layanan_opti = ? ";
            $params[] = $mode;
        }

        // Scope Hak Akses Khusus:
        if (($isTimKerja || $isPjtLingkungan) && !$isSuperadmin) {
            $sql .= " AND (o.pic_proposal_id = ? OR o.pic_proposal_cadangan_id = ?) ";
            $params[] = $userId;
            $params[] = $userId;
        } elseif (($isKetuaTim || $this->isKepalaLabLingkungan()) && !$isSuperadmin) {
            $layanan = $this->isKepalaLabLingkungan() ? 'lingkungan' : strtolower(trim((string)($_SESSION['jenis_layanan_opti'] ?? '')));
            if (in_array($layanan, ['selulosa', 'lingkungan'], true)) {
                $sql .= " AND o.jenis_layanan_opti = ? ";
                $params[] = $layanan;
            }
        }

        // Filter Tahun
        if (!empty($filterTahun) && $filterTahun !== 'all') {
            $sql .= " AND YEAR(COALESCE(o.tanggal_masuk, o.tanggal_klaim, o.created_at)) = ? ";
            $params[] = (int)$filterTahun;
        }

        // Filter Bulan
        if (!empty($filterBulan) && $filterBulan !== 'all') {
            $sql .= " AND MONTH(COALESCE(o.tanggal_masuk, o.tanggal_klaim, o.created_at)) = ? ";
            $params[] = (int)$filterBulan;
        }

        // Filter pencarian teks
        if (!empty($filterSearch)) {
            $sql .= " AND (o.nomor_permintaan LIKE ? OR o.nomor_order LIKE ? OR c.nmcustomer LIKE ? OR o.judul_kegiatan LIKE ? OR p.judul_proposal LIKE ?) ";
            $term = "%{$filterSearch}%";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $sql .= " ORDER BY o.id DESC";

        $binds = [];
        foreach ($params as $idx => $val) {
            $binds[$idx + 1] = $val;
        }

        // Ambil seluruh proposal dalam lingkup pengguna (unfiltered status) untuk kalkulasi statistik yang konsisten
        $allProposals = $this->db->exec($sql, $binds) ?: [];

        // Standarisasi format nama perusahaan & tandai baris tugas aktif user (highlight biru seperti Daftar Order)
        $orderDurasiModel = new OrderLayanan($this->db);
        foreach ($allProposals as &$pItem) {
            $pItem['nama_perusahaan'] = \Customer::formatNamaPerusahaan($pItem['pt_cv'] ?? '', $pItem['nama_perusahaan'] ?? '');
            $pItem = array_merge($pItem, $orderDurasiModel->resolveDurasiInfo($pItem));

            $stPropItem  = (string)($pItem['status_proposal'] ?? '');
            $stBiayaItem = (string)($pItem['status_proposal_biaya'] ?? '');
            $isAccItem   = in_array($stPropItem, ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
                || in_array($stBiayaItem, ['siap_penawaran', 'disetujui'], true);
            $isReviewItem = !$isAccItem && ($stPropItem === 'diajukan' || in_array($stBiayaItem, ['menunggu_approval', 'menunggu_pjt'], true));
            $isRevisiItem = !$isAccItem && !$isReviewItem && (in_array($stPropItem, ['ditolak', 'revisi', 'minta_revisi'], true) || $stBiayaItem === 'perlu_revisi');
            $isDraftItem  = !$isAccItem && !$isReviewItem && !$isRevisiItem;
            $isAssignedPic = ($userId > 0 && ((int)($pItem['pic_proposal_id'] ?? 0) === $userId || (int)($pItem['pic_proposal_cadangan_id'] ?? 0) === $userId));

            $isTaskRow = false;
            if (!$isAccItem) {
                if ($isSuperadmin) {
                    $isTaskRow = true;
                } elseif ($isTimKerja || $isPjtLingkungan) {
                    $isTaskRow = ($isDraftItem || $isRevisiItem) && $isAssignedPic;
                } elseif ($isKetuaTim || $this->isKepalaLabLingkungan()) {
                    if ($this->isKetuaTimForOrder($pItem)) {
                        $isTaskRow = $isReviewItem
                            || ($isAssignedPic && ($isDraftItem || $isRevisiItem))
                            || (empty($pItem['pic_proposal_id']) && ($isDraftItem || $isRevisiItem));
                    }
                }
            }
            $pItem['is_user_task'] = $isTaskRow;
        }
        unset($pItem);

        // Counter Statistik Konsisten di Semua Tab
        $statDraft = 0;
        $statDiajukan = 0;
        $statDisetujui = 0;
        $statDitolak = 0;

        foreach ($allProposals as $item) {
            $stProp = $item['status_proposal'] ?? '';
            $stBiaya = $item['status_proposal_biaya'] ?? '';

            if (in_array($stProp, ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true) || in_array($stBiaya, ['siap_penawaran', 'disetujui'], true)) {
                $statDisetujui++;
            } elseif ($stProp === 'diajukan' || in_array($stBiaya, ['menunggu_approval', 'menunggu_pjt'], true)) {
                $statDiajukan++;
            } elseif (in_array($stProp, ['ditolak', 'revisi', 'minta_revisi'], true) || $stBiaya === 'perlu_revisi') {
                $statDitolak++;
            } else {
                $statDraft++;
            }
        }

        // Filter data tabel berdasarkan tab status yang sedang aktif
        if ($filterStatus === 'semua') {
            $listProposal = $allProposals;
        } else {
            $listProposal = array_values(array_filter($allProposals, function($item) use ($filterStatus) {
                $stProp = $item['status_proposal'] ?? '';
                $stBiaya = $item['status_proposal_biaya'] ?? '';
                $isAcc = in_array($stProp, ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true) || in_array($stBiaya, ['siap_penawaran', 'disetujui'], true);
                $isRev = !$isAcc && ($stProp === 'diajukan' || in_array($stBiaya, ['menunggu_approval', 'menunggu_pjt'], true));
                $isRej = !$isAcc && !$isRev && (in_array($stProp, ['ditolak', 'revisi', 'minta_revisi'], true) || $stBiaya === 'perlu_revisi');

                if ($filterStatus === 'draft' || $filterStatus === 'draft_disimpan') {
                    return !$isAcc && !$isRev && !$isRej;
                } elseif ($filterStatus === 'diajukan') {
                    return $isRev;
                } elseif ($filterStatus === 'disetujui') {
                    return $isAcc;
                } elseif ($filterStatus === 'ditolak') {
                    return $isRej;
                }
                return true;
            }));
        }

        $f3->set('list_proposal', $listProposal);
        $f3->set('total_proposal', count($allProposals));
        $f3->set('stat_draft', $statDraft);
        $f3->set('stat_diajukan', $statDiajukan);
        $f3->set('stat_disetujui', $statDisetujui);
        $f3->set('stat_ditolak', $statDitolak);
        $f3->set('filter_status', $filterStatus);
        $f3->set('filter_q', $filterSearch);
        $f3->set('filter_tahun', $filterTahun);
        $f3->set('filter_bulan', $filterBulan);
        $f3->set('daftar_tahun', $daftarTahun);
        $f3->set('daftar_bulan', $daftarBulan);
        $f3->set('is_tim_kerja', $isTimKerja);
        $f3->set('tahap4_mode', 'all');
        $f3->set('route_base', '/proposal');
        $f3->set('page_heading', 'Daftar Proposal');
        $f3->set('page_icon', 'bi-journal-code');

        $this->render(
            'order/proposal_index.html',
            'Daftar Proposal',
            'proposal'
        );
    }

    /**
     * Halaman Unggah & Penyusunan Dokumen Proposal Teknis oleh PIC
     * Route: GET /order/@id/proposal
     */
    public function proposalForm($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $userId = (int)$this->getUserId();
        $userRole = $this->getUserRole();
        $isPic = ($userId > 0 && ((int)($order['pic_proposal_id'] ?? 0) === $userId || (int)($order['pic_proposal_cadangan_id'] ?? 0) === $userId));
        $hasPicAssigned = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTim = $this->isKetuaTim();
        $isTimKerjaNonPic = ($this->isTimKerja() && $hasPicAssigned && !$isPic && !$isSuperadmin);

        // Strict Access Control:
        // Jika user adalah Tim Kerja (PIC), HANYA PIC yang ditugaskan yang boleh membuka proposal ini jika PIC sudah ditunjuk
        if ($isTimKerjaNonPic) {
            $namaPicUtama = !empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : 'PIC Proposal';
            $namaPicCadangan = !empty($order['pic_proposal_cadangan_nama']) ? ' / ' . $order['pic_proposal_cadangan_nama'] : '';
            $this->setFlashError("Akses Ditolak: Anda bukan PIC yang ditugaskan untuk proposal Order #{$order['nomor_order']}. Proposal ini ditugaskan khusus kepada " . $namaPicUtama . $namaPicCadangan . ".");
            $f3->reroute("/order/{$id}");
            return;
        }

        // Tandai otomatis notifikasi lonceng terkait order ini sebagai sudah dibaca saat PIC / Ketua Tim membuka form proposal
        NotificationService::markOrderAsRead($this->db, $id, $userId, $userRole, $this->getUserLayanan());

        $proposal = $orderModel->getProposalRiset($id);
        $tinjauan = $orderModel->getTinjauanKelayakan($id);

        $userLayanan = $this->getUserLayanan();
        $userDivisi = $this->getDivisiTimKerja();
        $efektifLayananTimKerja = ($userDivisi !== '') ? $userDivisi : strtolower(trim((string)$userLayanan));
        $isTimKerjaLayanan = ($this->isTimKerja() && ($efektifLayananTimKerja === strtolower((string)($order['jenis_layanan_opti'] ?? '')) || $efektifLayananTimKerja === 'semua'));
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $isKetuaSelulosa = $isKetuaTimDivisi;

        // Cek apakah proposal sedang dalam status/kondisi REVISI (tidak dianggap revisi jika sudah diajukan ulang / disetujui)
        $stPropDetail = (string)($proposal['status_proposal'] ?? '');
        $stBiayaDetail = (string)($order['status_proposal_biaya'] ?? '');
        $isRevisi = !in_array($stPropDetail, ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            && !in_array($stBiayaDetail, ['menunggu_approval', 'siap_penawaran', 'disetujui'], true)
            && (
                !empty($proposal['catatan_revisi']) ||
                in_array($stPropDetail, ['ditolak', 'revisi', 'minta_revisi'], true) ||
                $stBiayaDetail === 'perlu_revisi' ||
                ($stBiayaDetail === 'draft' && !empty($proposal['direvisi_at']))
            );

        $tinjauanSelesai = (
            (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') ||
            (($order['status_tinjauan'] ?? '') === 'layak')
        );

        if (!$tinjauanSelesai) {
            $this->setFlashError("Akses Ditolak: Kaji Ulang Kelayakan Teknis (Tahap 3) wajib diselesaikan dan dinyatakan 'Dapat Dilaksanakan' terlebih dahulu sebelum mengelola dokumen proposal.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $hasProposalFile = !empty($proposal) && !empty($proposal['file_proposal']);
        $proposalDisetujui = (
            in_array($proposal['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan']) ||
            in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'])
        );

        $isSubmitted = $hasProposalFile && !$isRevisi && (
            in_array($proposal['status_proposal'] ?? '', ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan']) ||
            in_array($order['status_proposal_biaya'] ?? '', ['menunggu_approval', 'siap_penawaran', 'disetujui'])
        );
        $isOrderDealOrSelesai = $this->isOrderDealOrSelesai($order);
        $canKoreksiOrder = $this->canEditSubmittedData(true, $id);

        if ($hasPicAssigned) {
            $canEditRole = ($isPic || $isKetuaTimDivisi);
        } else {
            $canEditRole = ($isTimKerjaLayanan || $isKetuaTimDivisi);
        }
        $canReview = $isKetuaTimDivisi && (!$isOrderDealOrSelesai || $canKoreksiOrder);

        $lockMessage = '';
        if ($isTimKerjaNonPic) {
            $canEdit = false;
            $namaPic = !empty($order['pic_proposal_nama']) ? $order['pic_proposal_nama'] : 'PIC Proposal yang ditunjuk';
            $lockMessage = "Penyusunan proposal ini ditugaskan khusus kepada {$namaPic}. Akun Anda bukan PIC yang ditugaskan untuk order ini (Mode Lihat Saja).";
        } elseif ($this->isTimMitra() && !$isSuperadmin) {
            $canEdit = false;
            $lockMessage = "Mode Pratinjau (Read-Only): Penyusunan dan pengelolaan proposal teknis merupakan tugas PIC Proposal / Tim Kerja.";
        } elseif (!$canEditRole) {
            $canEdit = false;
            $lockMessage = "Anda tidak memiliki hak akses untuk mengubah dokumen proposal ini.";
        } elseif (!$tinjauanSelesai) {
            $canEdit = false;
            $lockMessage = "Kaji kelayakan belum selesai. Tidak bisa merubah data, silakan hubungi superadmin.";
        } elseif ($isOrderDealOrSelesai && !$canKoreksiOrder) {
            $canEdit = false;
            $lockMessage = "Order telah memasuki tahap DEAL Penawaran / Selesai. Pengeditan proposal dikunci dan hanya dapat dibuka oleh Superadmin.";
        } elseif ($proposalDisetujui && !$canKoreksiOrder) {
            $canEdit = false;
            $lockMessage = "Proposal telah disetujui. Fitur edit data dikunci, silakan hubungi superadmin.";
        } elseif ($isSubmitted && !$isKetuaTimDivisi && !$isSuperadmin && !$canKoreksiOrder) {
            $canEdit = false;
            $lockMessage = "Proposal sedang menunggu review Ketua Tim. Pengeditan data dikunci sementara, silakan tunggu hasil review atau hubungi Superadmin jika perlu izin edit.";
        } else {
            $canEdit = true;
        }

        // Kunci input proposal jika PIC Proposal belum dipilih / ditetapkan (OPTI Selulosa & Lingkungan)
        if (in_array($order['jenis_layanan_opti'] ?? '', ['selulosa', 'lingkungan'], true) && empty($order['pic_proposal_id']) && !$proposalDisetujui) {
            $canEdit = false;
            $lockMessage = "PIC Proposal / Penyusun Proposal belum ditentukan. Silakan tetapkan PIC Proposal terlebih dahulu agar pengisian proposal dapat dilakukan.";
        }

        // Ambil data surat masuk jika ada
        $suratMasuk = null;
        if (!empty($order['id_surat_masuk'])) {
            try {
                $repoSurat = new \SuratMasukRepository($this->db, $this->dbSekretariat);
                $suratMasuk = $repoSurat->getSuratById((int)$order['id_surat_masuk']);
            } catch (\Exception $e) {}
        }
        if (!$suratMasuk && !empty($order['nama_perusahaan'])) {
            try {
                $rowsSm = $this->db->exec("SELECT * FROM surat_masuk WHERE pengirim LIKE ? ORDER BY id DESC LIMIT 1", [1 => '%' . $order['nama_perusahaan'] . '%']);
                if (!empty($rowsSm)) {
                    $suratMasuk = $rowsSm[0];
                }
            } catch (\Exception $e) {}
        }

        // Parse durasi kegiatan / SPM layanan secara dinamis dan akurat (terpadu untuk Selulosa & Lingkungan)
        $durasiStr = $proposal['durasi_kegiatan'] ?? '';
        if (!empty($durasiStr) && preg_match('/^(\d+)/', trim($durasiStr), $matches)) {
            $durasiNilai = (int)$matches[1];
            $durasiSatuan = (stripos($durasiStr, 'bulan') !== false) ? 'Bulan' : 'Hari Kerja';
            $durasiHari = $durasiNilai;
        } else {
            // Default estimasi kerja untuk proposal teknis baru adalah KOSONG / 0
            $durasiNilai = 0;
            $durasiSatuan = 'Hari Kerja';
            $durasiHari = '';
        }

        // Ambil jejak audit & riwayat aktivitas khusus proposal teknis (Pengerjaan, Revisian, dan ACC antara Ka Tim OPTI & PIC)
        $activityLogs = $this->db->exec(
            "SELECT * FROM opti_activity_log 
             WHERE order_id = ? 
               AND modul = 'proposal' 
               AND aksi IN ('simpan_draft', 'upload_file', 'ajukan_ke_ketua', 'minta_revisi', 'setujui_proposal')
             ORDER BY id DESC",
            [1 => $id]
        );

        $f3->set('order', $order);
        $f3->set('proposal', $proposal);
        $f3->set('surat_masuk', $suratMasuk);
        $f3->set('tinjauan', $tinjauan);
        $f3->set('activity_logs', $activityLogs);
        $f3->set('durasi_nilai', $durasiNilai);
        $f3->set('durasi_satuan', $durasiSatuan);
        $f3->set('durasi_nilai', $durasiNilai);
        $f3->set('durasi_satuan', $durasiSatuan);
        $durasiSatuanProposal = 'Hari Kerja';
        if (!empty($proposal['durasi_kegiatan'])) {
            if (stripos($proposal['durasi_kegiatan'], 'tahun') !== false) {
                $durasiSatuanProposal = 'Tahun';
            } elseif (stripos($proposal['durasi_kegiatan'], 'bulan') !== false) {
                $durasiSatuanProposal = 'Bulan';
            }
        } elseif (!empty($order['spm_durasi_satuan']) && in_array($order['spm_durasi_satuan'], ['Hari Kerja', 'Bulan', 'Tahun'], true)) {
            $durasiSatuanProposal = $order['spm_durasi_satuan'];
        }
        $f3->set('durasi_hari', $durasiHari);
        $f3->set('durasi_satuan', $durasiSatuanProposal);
        $f3->set('spm_layanan_val', "{$durasiNilai} {$durasiSatuan}");
        $f3->set('spm_layanan_val', "{$durasiNilai} {$durasiSatuan}");
        $f3->set('is_pic', $isPic);
        $f3->set('can_edit', $canEdit);
        $f3->set('can_review', $canReview);
        $f3->set('is_revisi', $isRevisi);
        $f3->set('is_ketua_selulosa', $isKetuaSelulosa);
        $f3->set('is_ketua_tim_order', $isKetuaTimDivisi);
        $f3->set('is_katim_is_pic', ($isKetuaTimDivisi && ($isPic || $isSuperadmin)));
        $f3->set('lock_message', $lockMessage);
        $f3->set('is_proposal_approved', $proposalDisetujui);
        $proposalHasFileAndCost = !empty($proposal) && !empty($proposal['file_proposal']) && (float)($proposal['estimasi_total_biaya'] ?? 0) > 0 && !empty($durasiHari) && (int)$durasiHari > 0;
        $f3->set('proposal_has_file_cost', $proposalHasFileAndCost);

        // Ambil ruang lingkup / penjelasan murni dari Tim Mitra (Tahap 2) tanpa fallback ke judul kegiatan
        $rawMitraDesc = trim($order['deskripsi'] ?? '');
        $judulKegiatan = trim($order['judul_kegiatan'] ?? '');
        $perihalSurat = trim($suratMasuk['perihal'] ?? '');

        $ruangLingkupMitra = '';
        if (!empty($rawMitraDesc) && $rawMitraDesc !== '-' && strpos($rawMitraDesc, 'Klaim Surat Masuk') === false && $rawMitraDesc !== 'Dengan penjelasan sebagai berikut...') {
            if ($rawMitraDesc !== $judulKegiatan && $rawMitraDesc !== $perihalSurat) {
                $ruangLingkupMitra = $rawMitraDesc;
            }
        }
        $f3->set('ruang_lingkup_mitra', $ruangLingkupMitra);
        $f3->set('deskripsi_pelayanan_tampil', $ruangLingkupMitra);

        // Audit Waktu & Petugas: Catat waktu pertama kali ruang kerja proposal dibuka (Tahap 4 - First Time Only)
        $currentUserNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'PIC Proposal');
        $roleLabel = ($isKetuaTim ? 'Ketua Tim OPTI' : ($isPic ? 'PIC Proposal' : 'Tim Kerja'));
        StageAudit::recordDibaca($this->db, $id, 4, $userId, $currentUserNama, $roleLabel);
        try {
            $hasLogged = $this->db->exec(
                "SELECT id FROM opti_activity_log WHERE order_id = ? AND user_id = ? AND aksi = 'melihat_tahap_4' LIMIT 1",
                [1 => $id, 2 => $userId]
            );
            if (empty($hasLogged)) {
                $this->logActivity($id, 'proposal', 'melihat_tahap_4', 'Melihat proposal teknis');
            }
        } catch (\Exception $e) {}

        $this->render('order/proposal.html', "Dokumen Proposal Teknis - Order #{$order['nomor_order']}", 'proposal');
    }

    /**
     * Simpan / Unggah Dokumen Proposal Teknis & Ajukan ke Ketua Tim
     * Route: POST /order/@id/proposal/simpan
     */
    public function proposalSimpan($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $redirect = $f3->get('POST.redirect');
        $redirectUrl = ($redirect === 'detail') ? "/order/{$id}" : "/order/{$id}/proposal";
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute($redirect === 'detail' ? '/order' : '/proposal');
            return;
        }

        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }

        if ($this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError("Akses Ditolak: Tim Mitra tidak memiliki wewenang untuk mengubah atau menyimpan proposal teknis.");
            $f3->reroute("/order/{$id}");
            return;
        }

        $userId = (int)$this->getUserId();
        $userRole = $this->getUserRole();
        $userLayanan = $this->getUserLayanan();
        $userDivisi = $this->getDivisiTimKerja();
        $efektifLayananTimKerja = ($userDivisi !== '') ? $userDivisi : strtolower(trim((string)$userLayanan));
        $isTimKerjaLayanan = ($this->isTimKerja() && ($efektifLayananTimKerja === strtolower((string)($order['jenis_layanan_opti'] ?? '')) || $efektifLayananTimKerja === 'semua'));
        $isPic = ($userId > 0 && ((int)($order['pic_proposal_id'] ?? 0) === $userId || (int)($order['pic_proposal_cadangan_id'] ?? 0) === $userId));
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $isLingkungan = (($order['jenis_layanan_opti'] ?? '') === 'lingkungan');
        $divisiOptiLabel = $isLingkungan ? 'OPTI Lingkungan' : 'OPTI Selulosa';
        $isKetuaSelulosa = $isKetuaTimDivisi;

        $existing = $orderModel->getProposalRiset($id);
        $stPropSimpan = (string)($existing['status_proposal'] ?? '');
        $stBiayaSimpan = (string)($order['status_proposal_biaya'] ?? '');
        $isRevisi = !in_array($stPropSimpan, ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            && !in_array($stBiayaSimpan, ['menunggu_approval', 'siap_penawaran', 'disetujui'], true)
            && (
                !empty($existing['catatan_revisi']) ||
                in_array($stPropSimpan, ['ditolak', 'revisi', 'minta_revisi'], true) ||
                $stBiayaSimpan === 'perlu_revisi' ||
                ($stBiayaSimpan === 'draft' && !empty($existing['direvisi_at']))
            );

        $hasPicAssigned = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        
        // Strict Access Control:
        if ($this->isTimKerja() && $hasPicAssigned && !$isPic && !$isSuperadmin) {
            $this->setFlashError("Akses Ditolak: Anda bukan PIC yang ditugaskan untuk proposal ini.");
            $f3->reroute($redirectUrl);
            return;
        }

        if ($hasPicAssigned) {
            $hasRoleAccess = ($isPic || $isKetuaTimDivisi);
        } else {
            $hasRoleAccess = $isKetuaTimDivisi;
        }
        
        if (!$hasRoleAccess) {
            $this->setFlashError("Akses Ditolak: Anda tidak memiliki wewenang untuk menyimpan proposal ini.");
            $f3->reroute($redirectUrl);
            return;
        }

        // 1. Cek apakah order sudah DEAL/Selesai atau proposal sudah diajukan/disetujui dan dikunci
        $hasProposalFile = !empty($existing) && !empty($existing['file_proposal']);
        $proposalDisetujui = (
            in_array($existing['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan']) ||
            in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'])
        );
        $actionType = $f3->get('POST.action_type') ?? 'draft'; // 'draft', 'simpan_katim', 'simpan_dan_approve', atau 'ajukan'

        // Jika Ketua Tim divisi adalah PIC yang mengerjakan proposal, ajuan langsung diteruskan ke Tahap 5 (tidak dikirim ke diri sendiri)
        if ($actionType === 'ajukan' && $isKetuaTimDivisi && $isPic) {
            $actionType = 'simpan_dan_approve';
        }

        if ($actionType === 'simpan_dan_approve' && !$isKetuaTimDivisi) {
            $this->setFlashError("Akses Ditolak: Hanya Ketua Tim OPTI divisi terkait atau Superadmin yang berwenang menyetujui proposal.");
            $f3->reroute($redirectUrl);
            return;
        }

        // Jika proposal sudah disetujui Ka. Tim, opsi simpan draf tidak diizinkan lagi
        if ($proposalDisetujui && $actionType === 'draft') {
            $actionType = 'simpan_katim';
        }

        $isSubmitted = $hasProposalFile && !$isRevisi && in_array($existing['status_proposal'] ?? '', ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan']);
        $isOrderLocked = $this->isOrderDealOrSelesai($order);

        $isAjaxProp = (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');
        $failProp = function (string $msg) use ($f3, $redirectUrl, $isAjaxProp) {
            if ($isAjaxProp) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => strip_tags($msg)]);
                exit;
            }
            $this->setFlashError($msg);
            $f3->reroute($redirectUrl);
        };

        if ($isKetuaTimDivisi && !$isPic && !$isSuperadmin && !$this->canEditSubmittedData(true, $id) && !$isSubmitted) {
            $failProp("Mode Lihat Saja: Proposal belum diajukan oleh PIC Proposal yang ditugaskan.");
            return;
        }

        if (($isOrderLocked || $proposalDisetujui || ($isSubmitted && !$isKetuaTimDivisi && !$this->isSuperadmin())) && !$this->canEditSubmittedData(true, $id)) {
            $failProp("Gagal: Fitur edit data dikunci karena proposal sudah diajukan/disetujui atau order berstatus DEAL/Selesai. Hubungi Superadmin untuk membuka izin edit.");
            return;
        }

        // Jika Ketua Tim / Superadmin menyimpan perubahan pada proposal yang sudah diajukan, pertahankan status diajukan tanpa memicu notifikasi ajuan ulang
        if ($isSubmitted && ($isKetuaTimDivisi || $this->isSuperadmin()) && !$proposalDisetujui && $actionType === 'draft') {
            $actionType = 'simpan_katim';
        }

        // Validasi: Jika belum ada PIC Proposal, tidak boleh simpan proposal (berlaku untuk Selulosa & Lingkungan)
        if (empty($order['pic_proposal_id'])) {
            $failProp("Gagal: PIC Proposal belum ditentukan. Silakan pilih dan tetapkan PIC Proposal terlebih dahulu.");
            return;
        }

        // 2. Cek Prasyarat Kaji Ulang (Tahap 3)
        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanSelesai = (
            (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') ||
            (($order['status_tinjauan'] ?? '') === 'layak')
        );
        if (!$tinjauanSelesai) {
            $failProp("Gagal: Kaji Ulang Kelayakan Teknis (Tahap 3) belum selesai atau berstatus 'Tidak Dapat Dilaksanakan'. Proposal belum dapat disimpan.");
            return;
        }

        $post = $f3->get('POST');
        $judulProposal = trim($post['judul_proposal'] ?? '');
        $ruangLingkup = trim($post['ruang_lingkup'] ?? '');
        
        $durasiHari = (isset($post['durasi_hari']) && trim($post['durasi_hari']) !== '') ? (int)$post['durasi_hari'] : ((isset($post['durasi_angka']) && trim($post['durasi_angka']) !== '') ? (int)$post['durasi_angka'] : 0);
        $durasiSatuanRaw = trim((string)($post['durasi_satuan'] ?? 'Hari Kerja'));
        $durasiSatuan = in_array($durasiSatuanRaw, ['Hari Kerja', 'Bulan', 'Tahun'], true) ? $durasiSatuanRaw : 'Hari Kerja';
        $durasiKegiatan = $durasiHari > 0 ? "{$durasiHari} {$durasiSatuan}" : "";
        // Durasi kegiatan proposal


        $rawBiaya = str_replace(['Rp', '.', ' '], '', $post['estimasi_total_biaya'] ?? '0');
        $rawBiaya = str_replace(',', '.', $rawBiaya);
        $estimasiBiaya = max(0.0, (float)$rawBiaya);

        // 3. Handle File Upload dengan validasi ukuran maksimal (10 MB)
        $filePath = '';
        $files = $f3->get('FILES');
        if (!empty($files['file_proposal']['name'])) {
            $file = $files['file_proposal'];

            // Cek error bawaan PHP upload
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errorMsg = 'Terjadi kesalahan saat mengunggah file dokumen proposal.';
                if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
                    $errorMsg = 'Ukuran file melebihi batas maksimal server yang diperbolehkan.';
                }
                $failProp($errorMsg);
                return;
            }

            // Validasi ukuran maksimal (10 MB)
            $maxFileSize = 10 * 1024 * 1024;
            if ($file['size'] > $maxFileSize) {
                $failProp('Ukuran file melebihi batas maksimal 10 MB. Harap perkecil atau kompres dokumen Anda.');
                return;
            }

            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            // WAJIB WORD (.DOC / .DOCX) & DILARANG PDF untuk seluruh proposal teknis OPTI (Selulosa & Lingkungan)
            if ($ext === 'pdf') {
                $failProp("Gagal: Untuk proposal {$divisiOptiLabel}, dokumen WAJIB berformat Word (.doc / .docx) dan TIDAK DIPERBOLEHKAN menggunakan format PDF.");
                return;
            }
            if (!in_array($ext, ['doc', 'docx'])) {
                $failProp("Gagal: Format file tidak didukung. Dokumen proposal {$divisiOptiLabel} WAJIB berformat Word (.doc / .docx).");
                return;
            }

            $uploadDir = 'public/uploads/proposals/';
            $baseDir = dirname(__DIR__, 2);
            if (!is_dir($baseDir . '/' . $uploadDir)) {
                @mkdir($baseDir . '/' . $uploadDir, 0777, true);
            }

            $kodeOrdRaw = !empty($order['nomor_order']) ? $order['nomor_order'] : (!empty($order['nomor_permintaan']) ? $order['nomor_permintaan'] : ('ORD-' . $id));
            $kodeOrdSafe = preg_replace('/[^A-Za-z0-9\-]+/', '-', trim((string)$kodeOrdRaw));
            $kodeOrdSafe = trim((string)$kodeOrdSafe, '-');
            $namaPtRaw = trim((string)($order['nama_perusahaan'] ?? ''));
            $namaPtSafe = preg_replace('/[^A-Za-z0-9]+/', '_', $namaPtRaw);
            $namaPtSafe = trim(substr((string)$namaPtSafe, 0, 32), '_');
            $tglSuffix = date('Ymd');
            $baseLabel = 'Proposal_' . $kodeOrdSafe . ($namaPtSafe !== '' ? ('_' . $namaPtSafe) : '') . '_' . $tglSuffix;
            $newFileName = $baseLabel . '.' . $ext;
            if (is_file($baseDir . '/' . $uploadDir . $newFileName)) {
                $newFileName = $baseLabel . '_' . date('His') . '.' . $ext;
            }
            $destPath = $uploadDir . $newFileName;
            $fullDest = $baseDir . '/' . $destPath;

            if (move_uploaded_file($file['tmp_name'], $fullDest)) {
                $filePath = $destPath;
            }
        }

        if (empty($filePath) && $existing && !empty($existing['file_proposal'])) {
            $filePath = $existing['file_proposal'];
        }

        // Validasi jika diajukan ke Ketua Tim / disetujui: Dokumen proposal fisik wajib diunggah
        if ($actionType === 'ajukan' || $actionType === 'simpan_dan_approve') {
            if ($durasiHari <= 0) {
                $this->setFlashError("Gagal: Estimasi kerja / durasi pelaksanaan (minimal 1 hari kerja) wajib diisi sebelum proposal dapat diajukan/disetujui.");
                $f3->reroute($redirectUrl);
                return;
            }
            if (empty($filePath)) {
                $this->setFlashError("Gagal: Berkas dokumen proposal resmi Word (.doc/.docx) wajib diunggah sebelum dapat diajukan/disetujui.");
                $f3->reroute($redirectUrl);
                return;
            }
            if ($estimasiBiaya <= 0) {
                $this->setFlashError("Gagal: Estimasi total biaya/anggaran wajib diisi dan harus lebih dari Rp 0 sebelum proposal dapat diajukan/disetujui.");
                $f3->reroute($redirectUrl);
                return;
            }
            if (empty($ruangLingkup)) {
                $this->setFlashError("Gagal: Ruang lingkup kegiatan wajib diisi sebelum proposal dapat diajukan/disetujui.");
                $f3->reroute($redirectUrl);
                return;
            }
        }

        if ($actionType === 'simpan_dan_approve' && ($isKetuaSelulosa || $isSuperadmin || $this->isKetuaTim())) {
            $statusProposal = 'disetujui_ketua';
        } elseif ($actionType === 'ajukan') {
            $statusProposal = 'diajukan';
        } elseif ($proposalDisetujui) {
            $statusProposal = !empty($existing['status_proposal']) ? $existing['status_proposal'] : 'disetujui_ketua';
        } elseif ($actionType === 'simpan_katim') {
            $statusProposal = !empty($existing['status_proposal']) ? $existing['status_proposal'] : 'diajukan';
        } else {
            $statusProposal = 'draft_disimpan';
        }

        try {
            $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? ($isKetuaSelulosa ? 'Ketua Tim OPTI Selulosa' : 'PIC Proposal'));

            if ($existing) {
                $extraSql = "";
                if ($actionType === 'simpan_dan_approve') {
                    $extraSql = "disetujui_ketua_at = NOW(), disetujui_ketua_oleh = " . (int)$userId . ", catatan_revisi = NULL,";
                } elseif ($actionType === 'ajukan') {
                    $extraSql = "diajukan_at = NOW(), diajukan_oleh = " . (int)$userId . ", catatan_revisi = NULL,";
                } elseif ($actionType === 'draft') {
                    $extraSql = "diajukan_at = NULL, diajukan_oleh = NULL,";
                }
                $this->db->exec(
                    "UPDATE opti_proposal_riset SET 
                        judul_proposal = ?, ruang_lingkup = ?, durasi_kegiatan = ?, 
                        estimasi_total_biaya = ?, file_proposal = ?, status_proposal = ?,
                        {$extraSql}
                        updated_at = NOW(), updated_by = ?
                     WHERE order_id = ?",
                    [
                        1 => $judulProposal,
                        2 => $ruangLingkup,
                        3 => $durasiKegiatan,
                        4 => $estimasiBiaya,
                        5 => $filePath,
                        6 => $statusProposal,
                        7 => $userId,
                        8 => $id
                    ]
                );
            } else {
                $isApproveInsert = ($actionType === 'simpan_dan_approve');
                $isAjukanInsert = ($actionType === 'ajukan');
                $this->db->exec(
                    "INSERT INTO opti_proposal_riset (
                        order_id, pic_penyusun_id, spesialisasi, judul_proposal, 
                        ruang_lingkup, durasi_kegiatan, estimasi_total_biaya, file_proposal, status_proposal,
                        diajukan_at, diajukan_oleh, disetujui_ketua_at, disetujui_ketua_oleh, updated_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "
                    . ($isAjukanInsert ? "NOW(), ?, " : "NULL, NULL, ")
                    . ($isApproveInsert ? "NOW(), ?, " : "NULL, NULL, ")
                    . "?)",
                    $isAjukanInsert ? [
                        1 => $id,
                        2 => $order['pic_proposal_id'] ?: $userId,
                        3 => $order['jenis_layanan_opti'],
                        4 => $judulProposal,
                        5 => $ruangLingkup,
                        6 => $durasiKegiatan,
                        7 => $estimasiBiaya,
                        8 => $filePath,
                        9 => $statusProposal,
                        10 => $userId,
                        11 => $userId
                    ] : ($isApproveInsert ? [
                        1 => $id,
                        2 => $order['pic_proposal_id'] ?: $userId,
                        3 => $order['jenis_layanan_opti'],
                        4 => $judulProposal,
                        5 => $ruangLingkup,
                        6 => $durasiKegiatan,
                        7 => $estimasiBiaya,
                        8 => $filePath,
                        9 => $statusProposal,
                        10 => $userId,
                        11 => $userId
                    ] : [
                        1 => $id,
                        2 => $order['pic_proposal_id'] ?: $userId,
                        3 => $order['jenis_layanan_opti'],
                        4 => $judulProposal,
                        5 => $ruangLingkup,
                        6 => $durasiKegiatan,
                        7 => $estimasiBiaya,
                        8 => $filePath,
                        9 => $statusProposal,
                        10 => $userId
                    ])
                );
            }

            // Sinkronkan status, durasi, dan estimasi biaya ke tabel order_layanan
            if ($actionType === 'draft') {
                $statusProposalBiaya = 'draft_disimpan';
            } elseif ($actionType === 'simpan_dan_approve' || $proposalDisetujui || in_array($statusProposal, ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'])) {
                $statusProposalBiaya = 'siap_penawaran';
            } elseif ($actionType === 'ajukan' || $statusProposal === 'diajukan') {
                $statusProposalBiaya = 'menunggu_approval';
            } else {
                $statusProposalBiaya = 'draft_disimpan';
            }
            $orderUpdateSql = "UPDATE order_layanan SET estimasi_biaya = ?, status_proposal_biaya = ?, spm_layanan = ?, durasi_hari_kerja = ?, spm_durasi_nilai = ?, spm_durasi_satuan = ?";
            $orderUpdateParams = [1 => $estimasiBiaya, 2 => $statusProposalBiaya, 3 => $durasiKegiatan, 4 => $durasiHari, 5 => $durasiHari, 6 => $durasiSatuan];
            if (!empty($judulProposal)) {
                $orderUpdateSql .= ", judul_kegiatan = ?";
                $orderUpdateParams[] = $judulProposal;
            }
            $orderUpdateSql .= " WHERE id = ?";
            $orderUpdateParams[] = $id;
            $this->db->exec($orderUpdateSql, $orderUpdateParams);

            if (!empty($judulProposal)) {
                try {
                    $this->db->exec(
                        "UPDATE tb_surat_penawaran SET perihal = CONCAT('Penawaran Layanan Jasa OPTI - ', ?) WHERE order_id = ? AND (status_respon_klien IS NULL OR status_respon_klien = 'draft')",
                        [1 => $judulProposal, 2 => $id]
                    );
                } catch (\Exception $eSp) {}
            }

            // Audit Trail Activity Log
            if ($actionType === 'simpan_dan_approve') {
                $this->logActivity($id, 'proposal', 'setujui_proposal', "Ketua Tim {$divisiOptiLabel} memperbarui revisi proposal teknis dan menyetujui (Approved)");
                \StageAudit::recordDisetujui($this->db, $id, 4, $userId, $userNama, "Ketua Tim {$divisiOptiLabel}");
            } elseif ($actionType === 'ajukan') {
                $this->logActivity($id, 'proposal', 'ajukan_ke_ketua', "Pengajuan proposal teknis ke Ka. Tim {$divisiOptiLabel}");
                \StageAudit::recordKirim(
                    $this->db,
                    $id,
                    4,
                    'Proposal Teknis',
                    $userId,
                    $userNama,
                    'PIC Proposal'
                );
            } else {
                $actorLabel = $isKetuaSelulosa ? "Ketua Tim {$divisiOptiLabel}" : "PIC Proposal";
                if ($proposalDisetujui || $actionType === 'simpan_katim') {
                    $this->logActivity($id, 'proposal', 'simpan_proposal', "{$actorLabel} memperbarui data proposal teknis (Status: Disetujui)");
                } else {
                    $this->logActivity($id, 'proposal', 'simpan_draft', "{$actorLabel} menyimpan draf/revisi proposal teknis");
                }
            }

            // Notifikasi
            $ordLblProp = \NotificationService::formatOrderLabel($order, $id);
            $ptProp = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
            if ($actionType === 'simpan_dan_approve') {
                try {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim_mitra',
                        'target_layanan' => 'semua',
                        'judul'          => 'Siap Buat Penawaran',
                        'pesan'          => "Proposal {$ordLblProp} ({$ptProp}) disetujui. Silakan buat surat penawaran.",
                        'tipe'           => 'success',
                        'icon'           => 'bi-award-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $userNama
                    ]);
                } catch (\Exception $eNotif) {}

                $this->setFlashSuccess("Dokumen proposal teknis berhasil diperbarui dan <strong>langsung disetujui (Approved)</strong> oleh Ketua Tim {$divisiOptiLabel}. Tim Mitra kini dapat menerbitkan Surat Penawaran resmi.");
                $f3->reroute("/order/{$id}");
                return;
            } elseif ($actionType === 'ajukan') {
                try {
                    // Notif ke Ka Tim OPTI (action: review proposal)
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim',
                        'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                        'judul'          => 'Review Proposal Teknis',
                        'pesan'          => "Proposal {$ordLblProp} ({$ptProp}) siap direview.",
                        'tipe'           => 'info',
                        'icon'           => 'bi-file-earmark-check-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $userId,
                        'created_by_name'=> $userNama
                    ]);
                } catch (\Exception $eNotif) {}

                $this->setFlashSuccess("Dokumen proposal teknis berhasil disimpan dan <strong>diajukan ke Ketua Tim {$divisiOptiLabel}</strong> oleh <strong>{$userNama}</strong> pada " . date('d M Y H:i') . " WIB.");
            } else {
                if ($proposalDisetujui) {
                    $msg = "Perubahan dokumen proposal teknis berhasil disimpan. Status tetap: <strong>Disetujui Ka. Tim (Siap Penawaran)</strong>.";
                } elseif ($actionType === 'simpan_katim') {
                    $msg = "Perubahan dokumen proposal teknis berhasil disimpan.";
                } else {
                    $msg = $isKetuaSelulosa ? "Perubahan draf/revisi proposal teknis berhasil disimpan oleh Ketua Tim {$divisiOptiLabel}." : "Draf dokumen proposal teknis berhasil disimpan (Status: <strong>Draft Disimpan</strong>).";
                }
                if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => true, 'message' => strip_tags($msg), 'saved_at' => date('H:i')]);
                    exit;
                }
                $this->setFlashSuccess($msg);
            }
        } catch (\Exception $e) {
            if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan dokumen proposal: ' . $e->getMessage()]);
                exit;
            }
            $this->setFlashError("Gagal menyimpan dokumen proposal: " . $e->getMessage());
        }

        $f3->reroute($redirectUrl);
    }

    /**
     * Upload berkas proposal / dokumen pendukung oleh PIC
     * Route: POST /order/@id/proposal/upload
     */
    public function uploadProposalFile($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/proposal');
            return;
        }

        $redirect = $f3->get('POST.redirect');
        $redirectUrl = ($redirect === 'detail') ? "/order/{$id}" : "/order/{$id}/proposal";

        if ($this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError("Akses Ditolak: Tim Mitra tidak memiliki wewenang untuk mengunggah berkas proposal.");
            $f3->reroute($redirectUrl);
            return;
        }

        $userId = (int)$this->getUserId();
        $userRole = $this->getUserRole();
        $isPic = ($userId > 0 && ((int)($order['pic_proposal_id'] ?? 0) === $userId || (int)($order['pic_proposal_cadangan_id'] ?? 0) === $userId));
        $hasPicAssigned = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $userDivisi = $this->getDivisiTimKerja();
        $efektifLayananTimKerja = ($userDivisi !== '') ? $userDivisi : strtolower(trim((string)$this->getUserLayanan()));
        $isTimKerjaLayanan = ($this->isTimKerja() && ($efektifLayananTimKerja === strtolower((string)($order['jenis_layanan_opti'] ?? '')) || $efektifLayananTimKerja === 'semua'));

        // Strict Access Control:
        if ($this->isTimKerja() && $hasPicAssigned && !$isPic && !$this->isSuperadmin()) {
            $this->setFlashError("Akses Ditolak: Anda bukan PIC yang ditugaskan untuk mengunggah berkas proposal Order ini.");
            $f3->reroute($redirectUrl);
            return;
        }

        if ($hasPicAssigned) {
            $hasRoleAccess = ($isPic || $isKetuaTimDivisi);
        } else {
            $hasRoleAccess = ($isKetuaTimDivisi || ($isTimKerjaLayanan && empty($order['pic_proposal_id'])));
        }

        if (!$hasRoleAccess) {
            $this->setFlashError("Akses Ditolak: Anda tidak memiliki wewenang untuk mengunggah berkas proposal Order ini.");
            $f3->reroute($redirectUrl);
            return;
        }

        $isSelulosa = (($order['jenis_layanan_opti'] ?? '') === 'selulosa');
        $divisiOptiLabel = $isSelulosa ? 'OPTI Selulosa' : 'OPTI Lingkungan';

        if ($this->blockIfOrderTerminated($order, $f3, $redirectUrl)) {
            return;
        }

        if (empty($order['pic_proposal_id'])) {
            $this->setFlashError("Gagal: PIC Proposal belum ditentukan. Ketua Tim {$divisiOptiLabel} wajib menunjuk PIC Proposal terlebih dahulu.");
            $f3->reroute($redirectUrl);
            return;
        }

        // 1. Cek apakah proposal sudah diajukan/disetujui atau order DEAL/Selesai (Terkunci)
        $existing = $orderModel->getProposalRiset($id);
        $hasProposalFile = !empty($existing) && !empty($existing['file_proposal']);
        $stPropUpload = (string)($existing['status_proposal'] ?? '');
        $stBiayaUpload = (string)($order['status_proposal_biaya'] ?? '');
        $isRevisi = !in_array($stPropUpload, ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            && !in_array($stBiayaUpload, ['menunggu_approval', 'siap_penawaran', 'disetujui'], true)
            && (
                !empty($existing['catatan_revisi']) ||
                in_array($stPropUpload, ['ditolak', 'revisi', 'minta_revisi'], true) ||
                $stBiayaUpload === 'perlu_revisi' ||
                ($stBiayaUpload === 'draft' && !empty($existing['direvisi_at']))
            );
        $proposalDisetujui = (
            ($hasProposalFile && in_array($existing['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'])) ||
            ($hasProposalFile && in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui']))
        );
        $isProposalDiajukan = ($hasProposalFile && !$isRevisi && ($existing['status_proposal'] ?? '') === 'diajukan');
        if (($proposalDisetujui || ($isProposalDiajukan && !$isKetuaTimDivisi) || $this->isOrderDealOrSelesai($order)) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError("Akses Ditolak: Dokumen proposal telah diajukan/disetujui atau order berstatus DEAL/Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.");
            $f3->reroute($redirectUrl);
            return;
        }

        // 2. Cek Prasyarat Kaji Ulang (Tahap 3)
        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanDitolak = (($order['status_tinjauan'] ?? '') === 'tidak_layak')
            || (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'tidak_dapat_dilaksanakan');
        $tinjauanSelesai = !$tinjauanDitolak && (
            (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') ||
            (($order['status_tinjauan'] ?? '') === 'layak')
        );
        if (!$tinjauanSelesai) {
            $this->setFlashError("Gagal: Kaji Kelayakan (Tahap 3) belum selesai atau dinyatakan 'Tidak Dapat Dilaksanakan'.");
            $f3->reroute($redirectUrl);
            return;
        }
        
        $files = $f3->get('FILES');
        if (empty($files['file_proposal']['name'])) {
            $this->setFlashError('Pilih file dokumen proposal terlebih dahulu.');
            $f3->reroute($redirectUrl);
            return;
        }

        $file = $files['file_proposal'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errorMsg = 'Terjadi kesalahan saat mengunggah file dokumen proposal.';
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
                $errorMsg = 'Ukuran file melebihi batas maksimal server yang diperbolehkan.';
            }
            $this->setFlashError($errorMsg);
            $f3->reroute($redirectUrl);
            return;
        }

        // Validasi ukuran maksimal (10 MB)
        $maxFileSize = 10 * 1024 * 1024;
        if ($file['size'] > $maxFileSize) {
            $this->setFlashError('Ukuran file melebihi batas maksimal 10 MB. Harap perkecil atau kompres dokumen Anda.');
            $f3->reroute($redirectUrl);
            return;
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        // WAJIB WORD (.DOC / .DOCX) & DILARANG PDF untuk seluruh proposal teknis OPTI (Selulosa & Lingkungan)
        if ($ext === 'pdf') {
            $this->setFlashError("Gagal: Dokumen proposal {$divisiOptiLabel} WAJIB berformat Word (.doc / .docx) dan TIDAK DIPERBOLEHKAN menggunakan format PDF.");
            $f3->reroute($redirectUrl);
            return;
        }
        if (!in_array($ext, ['doc', 'docx'])) {
            $this->setFlashError("Gagal: Format file tidak didukung. Dokumen proposal {$divisiOptiLabel} WAJIB berformat Word (.doc / .docx).");
            $f3->reroute($redirectUrl);
            return;
        }

        $targetDir = 'public/uploads/proposals';
        $baseDir = dirname(__DIR__, 2);
        if (!is_dir($baseDir . '/' . $targetDir)) {
            @mkdir($baseDir . '/' . $targetDir, 0777, true);
        }

        $filename = ($isSelulosa ? 'Proposal_Selulosa_' : 'Proposal_Lingkungan_') . 'Order_' . $id . '_' . time() . '.' . $ext;
        $dest = $targetDir . '/' . $filename;
        $fullDest = $baseDir . '/' . $dest;

        if (move_uploaded_file($file['tmp_name'], $fullDest)) {
            if ($existing) {
                $this->db->exec(
                    "UPDATE opti_proposal_riset SET file_proposal = ?, updated_at = NOW(), updated_by = ? WHERE order_id = ?",
                    array(1 => $dest, 2 => $userId, 3 => $id)
                );
            } else {
                $this->db->exec(
                    "INSERT INTO opti_proposal_riset (order_id, pic_penyusun_id, spesialisasi, file_proposal, status_proposal, updated_by) VALUES (?, ?, ?, ?, 'draft', ?)",
                    array(1 => $id, 2 => $order['pic_proposal_id'] ?: $userId, 3 => $order['jenis_layanan_opti'], 4 => $dest, 5 => $userId)
                );
            }
            // Sinkronkan hanya ke draf surat penawaran yang masih aktif (jangan timpa riwayat SP terbit/DEAL/batal)
            $this->db->exec(
                "UPDATE tb_surat_penawaran SET file_lampiran_user = ?, updated_at = NOW() WHERE order_id = ? AND status = 'draft' AND COALESCE(status_respon_klien, '') NOT IN ('deal', 'batal')",
                array(1 => $dest, 2 => $id)
            );
            $this->logActivity($id, 'proposal', 'upload_file', "Unggah berkas proposal ({$filename})");
            $this->setFlashSuccess('Berkas dokumen proposal berhasil diunggah!');
        } else {
            $this->setFlashError('Gagal mengunggah file dokumen proposal.');
        }

        $f3->reroute($redirectUrl);
    }

    /**
     * PIC Mengajukan / Mengirimkan Proposal ke Ketua Tim
     * Route: POST /order/@id/proposal/kirim-katim
     */
    public function kirimProposalKeKatim($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $redirect = $f3->get('POST.redirect');
        $redirectUrl = ($redirect === 'detail') ? "/order/{$id}" : "/order/{$id}/proposal";

        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }

        // Tim Mitra & role lain tidak boleh mengajukan proposal (hanya PIC Proposal / Ketua Tim divisi / Superadmin)
        if ($this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError("Akses Ditolak: Pengajuan proposal ke Ketua Tim hanya dapat dilakukan oleh PIC Proposal.");
            $f3->reroute($redirectUrl);
            return;
        }

        $userIdCheck = (int)$this->getUserId();
        $isPicCheck = ($userIdCheck > 0 && ((int)($order['pic_proposal_id'] ?? 0) === $userIdCheck || (int)($order['pic_proposal_cadangan_id'] ?? 0) === $userIdCheck));
        $hasPicAssigned = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $userDivisi = $this->getDivisiTimKerja();
        $efektifLayananTimKerja = ($userDivisi !== '') ? $userDivisi : strtolower(trim((string)$this->getUserLayanan()));
        $isTimKerjaLayanan = ($this->isTimKerja() && ($efektifLayananTimKerja === strtolower((string)($order['jenis_layanan_opti'] ?? '')) || $efektifLayananTimKerja === 'semua'));
        if ($this->isTimKerja() && $hasPicAssigned && !$isPicCheck && !$this->isSuperadmin()) {
            $this->setFlashError("Akses Ditolak: Pengajuan proposal ke Ketua Tim hanya dapat dilakukan oleh PIC Proposal yang ditugaskan.");
            $f3->reroute($redirectUrl);
            return;
        }
        $hasRoleAccess = $hasPicAssigned ? ($isPicCheck || $isKetuaTimDivisi) : ($isTimKerjaLayanan || $isKetuaTimDivisi);
        if (!$hasRoleAccess) {
            $this->setFlashError("Akses Ditolak: Anda tidak memiliki wewenang untuk mengajukan proposal order ini.");
            $f3->reroute($redirectUrl);
            return;
        }

        $proposal = $orderModel->getProposalRiset($id);
        $proposalDisetujui = in_array($proposal['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            || in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'], true);
        if (($this->isOrderDealOrSelesai($order) || $proposalDisetujui) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError("Akses Ditolak: Proposal telah disetujui atau order berstatus DEAL/Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.");
            $f3->reroute($redirectUrl);
            return;
        }

        // Cek Prasyarat Kaji Ulang (Tahap 3)
        $tinjauan = $orderModel->getTinjauanKelayakan($id);
        $tinjauanSelesai = (
            (!empty($tinjauan) && empty($tinjauan['is_draft']) && ($tinjauan['keputusan'] ?? '') === 'dapat_dilaksanakan') ||
            (($order['status_tinjauan'] ?? '') === 'layak')
        );
        if (!$tinjauanSelesai) {
            $this->setFlashError("Gagal: Kaji Kelayakan (Tahap 3) belum selesai atau belum dinyatakan layak.");
            $f3->reroute($redirectUrl);
            return;
        }

        // Wajib input rincian & upload file dokumen proposal serta durasi kegiatan (berlaku untuk Selulosa & Lingkungan)
        $durasiKirim = 0;
        if (!empty($proposal['durasi_kegiatan']) && preg_match('/^(\d+)/', trim((string)$proposal['durasi_kegiatan']), $mDur)) {
            $durasiKirim = (int)$mDur[1];
        }
        if (empty($proposal) || empty($proposal['file_proposal']) || (float)($proposal['estimasi_total_biaya'] ?? 0) <= 0 || empty(trim($proposal['ruang_lingkup'] ?? '')) || $durasiKirim <= 0) {
            $this->setFlashError("Gagal: Anda harus mengisi data proposal (ruang lingkup, estimasi biaya, & durasi kerja) dan mengunggah dokumen proposal sebelum dapat mengajukan ke Ketua Tim.");
            $f3->reroute($redirectUrl);
            return;
        }

        try {
            $userId = (int)$this->getUserId();
            $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'PIC Proposal');

            // Jika Ketua Tim merangkap PIC Proposal, langsung auto-approve agar tidak deadlock di status menunggu_approval
            if ($isKetuaTimDivisi && $isPicCheck) {
                $this->db->exec(
                    "UPDATE opti_proposal_riset SET status_proposal = 'disetujui_ketua', catatan_revisi = NULL, diajukan_at = COALESCE(diajukan_at, NOW()), diajukan_oleh = COALESCE(diajukan_oleh, ?), disetujui_ketua_at = NOW(), disetujui_ketua_oleh = ?, updated_at = NOW(), updated_by = ? WHERE order_id = ?",
                    [1 => $userId, 2 => $userId, 3 => $userId, 4 => $id]
                );
                $this->db->exec(
                    "UPDATE order_layanan SET status_proposal_biaya = 'siap_penawaran' WHERE id = ?",
                    [1 => $id]
                );
                $this->logActivity($id, 'proposal', 'approve_proposal_katim', "Ketua Tim (sebagai PIC) menyetujui dan meneruskan Proposal Teknis langsung ke Tim Mitra");
                try {
                    $ordLblAuto = \NotificationService::formatOrderLabel($order, $id);
                    $ptAuto = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Pelanggan';
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim_mitra',
                        'target_layanan' => 'semua',
                        'judul'          => 'Proposal Disetujui — Siap Penawaran',
                        'pesan'          => "Proposal teknis untuk order {$ordLblAuto} ({$ptAuto}) telah disetujui oleh {$userNama}. Silakan terbitkan Surat Penawaran (Tahap 5).",
                        'tipe'           => 'success',
                        'icon'           => 'bi-file-earmark-check-fill',
                        'link_url'       => "/order/{$id}#pane-stage-5",
                        'created_by'     => $userId,
                        'created_by_name'=> $userNama
                    ]);
                } catch (\Throwable $eNotifAuto) {}
                $this->setFlashSuccess("Proposal berhasil disetujui dan langsung diteruskan ke <strong>Tim Mitra Industri</strong> untuk penerbitan Surat Penawaran (Tahap 5).");
                $f3->reroute($redirectUrl);
                return;
            }

            $this->db->exec(
                "UPDATE opti_proposal_riset SET status_proposal = 'diajukan', catatan_revisi = NULL, diajukan_at = NOW(), diajukan_oleh = ?, updated_at = NOW(), updated_by = ? WHERE order_id = ?",
                array(1 => $userId, 2 => $userId, 3 => $id)
            );
            $syncSql = "UPDATE order_layanan SET status_proposal_biaya = 'menunggu_approval'";
            $syncParams = [];
            if (!empty($proposal) && (float)($proposal['estimasi_total_biaya'] ?? 0) > 0) {
                $syncSql .= ", estimasi_biaya = ?";
                $syncParams[] = (float)$proposal['estimasi_total_biaya'];
            }
            if ($durasiKirim > 0) {
                $durasiTextKirim = (string)($proposal['durasi_kegiatan'] ?? '');
                $durasiSatuanKirim = (stripos($durasiTextKirim, 'tahun') !== false)
                    ? 'Tahun'
                    : ((stripos($durasiTextKirim, 'bulan') !== false) ? 'Bulan' : (!empty($order['spm_durasi_satuan']) ? $order['spm_durasi_satuan'] : 'Hari Kerja'));
                $syncSql .= ", spm_layanan = ?, durasi_hari_kerja = ?, spm_durasi_nilai = ?, spm_durasi_satuan = ?";
                $syncParams[] = $proposal['durasi_kegiatan'];
                $syncParams[] = $durasiKirim;
                $syncParams[] = $durasiKirim;
                $syncParams[] = $durasiSatuanKirim;
            }
            if (!empty($proposal['judul_proposal'])) {
                $syncSql .= ", judul_kegiatan = ?";
                $syncParams[] = trim((string)$proposal['judul_proposal']);
            }
            $syncSql .= " WHERE id = ?";
            $syncParams[] = $id;
            $this->db->exec($syncSql, $syncParams);

            $this->logActivity($id, 'proposal', 'ajukan_ke_ketua', "Pengajuan proposal teknis ke Ka. Tim OPTI");

            // Record Audit Stage 4 (Pengajuan Proposal Teknis)
            \StageAudit::recordKirim(
                $this->db,
                $id,
                4,
                'Proposal Teknis / Parameter Tarif',
                $userId,
                $userNama,
                'PIC Proposal'
            );

            // Notifikasi ke Ka Tim (action: review proposal)
            try {
                $ordLblAjukan = \NotificationService::formatOrderLabel($order, $id);
                $ptAjukan = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'ketua_tim',
                    'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                    'judul'          => 'Review Proposal Teknis',
                    'pesan'          => "Proposal {$ordLblAjukan} ({$ptAjukan}) siap direview.",
                    'tipe'           => 'info',
                    'icon'           => 'bi-file-earmark-check-fill',
                    'link_url'       => "/order/{$id}",
                    'created_by'     => $userId,
                    'created_by_name'=> $userNama
                ]);
            } catch (\Exception $eNotif) {}

            $this->setFlashSuccess('Proposal teknis berhasil diajukan ke <strong>Ketua Tim OPTI</strong> untuk diperiksa dan disetujui.');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal mengirim proposal: ' . $e->getMessage());
        }

        $f3->reroute($redirectUrl);
    }

    /**
     * Ketua Tim Memeriksa & Menyetujui / Meminta Revisi Proposal
     * Route: POST /order/@id/proposal/review-katim
     */
    public function reviewProposalKatim($f3, $params) {
        $this->requirePermission('order:proposal_review', '/order');
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $redirect = $f3->get('POST.redirect');
        $redirectUrl = ($redirect === 'detail') ? "/order/{$id}" : "/order/{$id}/proposal";

        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}")) {
            return;
        }

        if (!$this->isKetuaTimForOrder($order)) {
            $this->setFlashError("Akses Ditolak: Hanya Ketua Tim OPTI divisi terkait atau Superadmin yang berwenang mereview proposal ini.");
            $f3->reroute($redirectUrl);
            return;
        }

        if ($this->isOrderDealOrSelesai($order) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError("Akses Ditolak: Order telah berstatus DEAL Penawaran / Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.");
            $f3->reroute($redirectUrl);
            return;
        }

        $post = $f3->get('POST');
        $action = $post['action_review'] ?? 'approve';
        $catatan = trim($post['catatan_revisi'] ?? '');

        $curUid = (int)$this->getUserId();
        $isKatimIsPic = ($curUid > 0 && (
            (int)($order['pic_proposal_id'] ?? 0) === $curUid ||
            (int)($order['pic_proposal_cadangan_id'] ?? 0) === $curUid
        ));
        $propCheck = $orderModel->getProposalRiset($id);
        $isSubmittedProp = (($propCheck['status_proposal'] ?? '') === 'diajukan')
            || ((($order['status_proposal_biaya'] ?? '') === 'menunggu_approval') && (($propCheck['status_proposal'] ?? '') !== 'draft'));
        $diajukanOleh = (int)($propCheck['diajukan_oleh'] ?? 0);
        $isSubmittedByOtherPic = $isSubmittedProp && (!$isKatimIsPic || ($diajukanOleh > 0 && $diajukanOleh !== $curUid));

        if ($isKatimIsPic && !$this->isSuperadmin() && !$isSubmittedByOtherPic) {
            $this->setFlashError("Bagian Review & Persetujuan Ka. Tim dikunci karena Anda adalah PIC yang mengerjakan proposal ini. Gunakan tombol 'Kirim ke Tahap 5 (Siap Penawaran)' pada form proposal.");
            $f3->reroute($redirectUrl);
            return;
        }
        if (!$isSubmittedProp) {
            $this->setFlashError("Proposal masih berstatus Draf dan belum dikirim oleh PIC ke Ketua Tim. Ketua Tim belum dapat menyetujui atau meminta revisi pada proposal yang masih draft.");
            $f3->reroute($redirectUrl);
            return;
        }

        // Wajib ada input dan upload proposal sebelum ACC (berlaku untuk Selulosa & Lingkungan)
        if ($action === 'approve') {
            if (empty($propCheck) || empty($propCheck['file_proposal']) || (float)($propCheck['estimasi_total_biaya'] ?? 0) <= 0) {
                $this->setFlashError("Gagal: Dokumen proposal teknis belum lengkap atau file berkas proposal belum diunggah. Proposal belum dapat disetujui (ACC).");
                $f3->reroute($redirectUrl);
                return;
            }
        }

        try {
            $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Ketua Tim OPTI');
            $labelDokumen = 'Proposal teknis';
            $labelKapital = 'Proposal Teknis';
            $linkPic = "/order/{$id}";

            if ($action === 'approve') {
                $this->db->exec(
                    "UPDATE opti_proposal_riset SET 
                        status_proposal = 'disetujui_ketua', 
                        disetujui_ketua_at = NOW(), 
                        disetujui_ketua_oleh = ?, 
                        catatan_revisi = NULL, 
                        updated_at = NOW(), 
                        updated_by = ? 
                     WHERE order_id = ?",
                    array(1 => $this->getUserId(), 2 => $this->getUserId(), 3 => $id)
                );
                $this->db->exec(
                    "UPDATE order_layanan SET status_proposal_biaya = 'siap_penawaran' WHERE id = ?",
                    array(1 => $id)
                );

                // Audit Log Persetujuan
                $this->logActivity($id, 'proposal', 'setujui_proposal', "Persetujuan {$labelDokumen} (Approved)");

                // Audit Disetujui Tahap 4
                \StageAudit::recordDisetujui(
                    $this->db,
                    $id,
                    4,
                    $this->getUserId(),
                    $userNama,
                    'Ketua Tim OPTI'
                );

                // Kirim notifikasi ke Ketua Tim Mitra (action: buat Surat Penawaran)
                $ordLblRev = \NotificationService::formatOrderLabel($order, $id);
                $ptRev = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                try {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim_mitra',
                        'target_layanan' => 'semua',
                        'judul'          => 'Siap Buat Penawaran',
                        'pesan'          => "{$labelKapital} {$ordLblRev} ({$ptRev}) disetujui. Silakan buat surat penawaran.",
                        'tipe'           => 'success',
                        'icon'           => 'bi-award-fill',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $this->getUserId(),
                        'created_by_name'=> $userNama
                    ]);
                } catch (\Exception $e) {}

                $this->setFlashSuccess("{$labelKapital} telah <strong>disetujui (Approved)</strong> oleh <strong>{$userNama}</strong> pada " . date('d M Y H:i') . " WIB. Tim Mitra kini dapat menerbitkan Surat Penawaran resmi.");
            } else {
                $this->db->exec(
                    "UPDATE opti_proposal_riset SET 
                        status_proposal = 'ditolak', 
                        catatan_revisi = ?, 
                        direvisi_at = NOW(), 
                        direvisi_oleh = ?, 
                        updated_at = NOW(), 
                        updated_by = ? 
                     WHERE order_id = ?",
                    array(1 => $catatan, 2 => $this->getUserId(), 3 => $this->getUserId(), 4 => $id)
                );
                $this->db->exec(
                    "UPDATE order_layanan SET status_proposal_biaya = 'perlu_revisi' WHERE id = ?",
                    array(1 => $id)
                );

                // Audit Log Permintaan Revisi
                $this->logActivity($id, 'proposal', 'minta_revisi', "Permintaan revisi {$labelDokumen}" . (!empty($catatan) ? ": \"{$catatan}\"" : ""));

                // Kirim notifikasi revisi ke PIC Utama & Wakil PIC (action: revisi proposal)
                $ordLblRevTolak = \NotificationService::formatOrderLabel($order, $id);
                $catatanTxt = !empty($catatan) ? " ({$catatan})" : "";
                $picRevIds = array_values(array_unique(array_filter([
                    (int)($order['pic_proposal_id'] ?? 0),
                    (int)($order['pic_proposal_cadangan_id'] ?? 0)
                ])));
                foreach ($picRevIds as $picRevUid) {
                    try {
                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'tim_kerja',
                            'target_user_id' => $picRevUid,
                            'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                            'judul'          => "Revisi {$labelKapital}",
                            'pesan'          => "{$labelKapital} {$ordLblRevTolak} perlu direvisi{$catatanTxt}.",
                            'tipe'           => 'warning',
                            'icon'           => 'bi-exclamation-diamond-fill',
                            'link_url'       => $linkPic,
                            'created_by'     => $this->getUserId(),
                            'created_by_name'=> $userNama
                        ]);
                    } catch (\Exception $e) {}
                }

                $this->setFlashWarning('Proposal telah dikembalikan ke PIC Proposal dengan catatan revisi.');
            }
        } catch (\Exception $e) {
            $this->setFlashError('Gagal memproses review proposal: ' . $e->getMessage());
        }

        $f3->reroute($redirectUrl);
    }

    /**
     * Tim Mitra Mencatat Respon Pelanggan (Terima / Tolak Proposal)
     * Route: POST /order/@id/respon-klien
     */
    public function responKlien($f3, $params) {
        $this->requirePermission('order:respon_klien', '/order');
        if (!$this->isTimMitra() && !$this->isSuperadmin()) {
            $this->setFlashError('Akses Ditolak: Hanya Tim Mitra Industri atau Superadmin yang berwenang mencatat respon klien.');
            $f3->reroute('/order');
            return;
        }
        $id = (int)($params['id'] ?? 0);
        $post = $f3->get('POST');

        $keputusan = strtolower(trim((string)($post['keputusan_klien'] ?? '')));
        if (!in_array($keputusan, ['terkirim', 'nego', 'deal', 'batal'], true)) {
            $this->setFlashError('Status respon klien tidak valid.');
            $f3->reroute("/order/{$id}");
            return;
        }
        $catatan = trim($post['catatan_klien'] ?? '');
        $nominalBaru = isset($post['nominal_penawaran']) ? max(0.0, (float)$post['nominal_penawaran']) : 0.0;
        $spmBaru = trim($post['spm_layanan'] ?? '');

        try {
            $orderModelCheck = new \OrderLayanan($this->db);
            $orderCheck = $orderModelCheck->getDetail($id);
            if (!$orderCheck) {
                throw new \Exception("Order Layanan #{$id} tidak ditemukan.");
            }
            if ($this->blockIfOrderTerminated($orderCheck, $f3, "/order/{$id}")) {
                return;
            }
            $spModel = new \SuratPenawaran($this->db);
            $sp = $spModel->getByOrderId($id);

            $isSpmActive = $orderModelCheck->isTahapSpmReached($id);
            $isDisposisiKeu = in_array($orderCheck['status_keuangan'] ?? '', ['menunggu_pembayaran', 'terbayar_sebagian', 'sebagian', 'lunas'], true);
            if (($this->isOrderDealOrSelesai($orderCheck, $sp) || $isSpmActive || $isDisposisiKeu) && !$this->canEditSubmittedData(true, $id)) {
                $this->setFlashError('Akses Ditolak: Penawaran telah DEAL / Selesai / memasuki tahap pembayaran & SPM sehingga terkunci. Hubungi Superadmin untuk membuka izin edit.');
                $f3->reroute("/order/{$id}");
                return;
            }

            $nomorSuratOrd = trim((string)($sp['nomor_surat'] ?? ''));
            if (!$sp || ($sp['status'] ?? 'draft') === 'draft' || $nomorSuratOrd === '' || strpos($nomorSuratOrd, '...') !== false || strpos($nomorSuratOrd, '..') !== false) {
                $this->setFlashError('Respon klien belum dapat dicatat: Surat Penawaran resmi dengan Nomor Surat yang sah belum diterbitkan / masih berupa draf.');
                $f3->reroute("/order/{$id}");
                return;
            }

            $spModel->updateResponKlien((int)$sp['id'], $keputusan, $catatan, $nominalBaru, $spmBaru);

            if ($keputusan === 'deal') {
                $this->db->exec("UPDATE order_layanan SET status_penawaran = 'deal' WHERE id = ?", [1 => $id]);
                $displayNominal = $nominalBaru > 0 ? $nominalBaru : ($sp['nominal_penawaran'] ?? 0);

                $this->setFlashSuccess("Pelanggan telah <strong>menyetujui penawaran (DEAL)</strong> senilai Rp " . number_format($displayNominal, 0, ',', '.') . "! Lengkapi berkas, lalu disposisikan ke <strong>Tim Keuangan</strong> agar order masuk ke antrean pembayaran.");
            } elseif ($keputusan === 'nego') {
                $this->setFlashWarning("Hasil negosiasi harga &amp; waktu berhasil disimpan. Penawaran telah diperbarui.");
            } else {
                $this->setFlashWarning("Penawaran telah ditandai <strong>Ditolak / Batal</strong> oleh Pelanggan.");
            }

            $displayNominal = $nominalBaru > 0 ? $nominalBaru : ($sp['nominal_penawaran'] ?? 0);
            $this->logActivity($id, 'penawaran', 'respon_penawaran', "Respon penawaran: " . strtoupper($keputusan) . ($displayNominal > 0 ? " (Rp " . number_format($displayNominal, 0, ',', '.') . ")" : "") . (!empty($catatan) ? " - {$catatan}" : ""));
        } catch (\Exception $e) {
            $this->setFlashError('Gagal mencatat respon pelanggan: ' . $e->getMessage());
        }

        $f3->reroute("/order/{$id}");
    }

    /**
     * Ketua Tim / Admin mencatat titik awal pengerjaan (Penerimaan Sampel, Kick-Off, TTD Kontrak/PKS)
     * dan mengaktifkan kalkulator deadline SPM
     * Route: POST /order/@id/terima-sampel
     */
    public function simpanTerimaSampel($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $post = $f3->get('POST');

        $triggerTipe = trim($post['spm_trigger_tipe'] ?? 'sampel_diterima');
        if (!in_array($triggerTipe, ['sampel_diterima', 'kick_off', 'tanda_tangan_pks'])) {
            $triggerTipe = 'sampel_diterima';
        }

        $actionBtn = trim($post['action_btn'] ?? '');
        $isDraft = ($actionBtn === 'save_draft') || !empty($post['is_draft']);
        // Integritas Tanggal SLA/SPM: saat aktivasi resmi (non-draf), tanggal mulai SPM dicatat otomatis by system
        // (hanya Superadmin yang dapat melakukan koreksi tanggal manual untuk keperluan audit).
        if (!$isDraft && !$this->isSuperadmin()) {
            $tanggalMulai = date('Y-m-d');
        } else {
            $tanggalMulai = !empty($post['tanggal_spm_mulai']) ? $post['tanggal_spm_mulai'] : (!empty($post['tanggal_terima_sampel']) ? $post['tanggal_terima_sampel'] : date('Y-m-d'));
        }
        $catatanTrigger = isset($post['catatan_trigger_spm']) ? rtrim($post['catatan_trigger_spm']) : '';

        try {
            $orderModel = new OrderLayanan($this->db);
            $order = $orderModel->getDetail($id);
            if (!$order) {
                throw new \Exception("Order Layanan #{$id} tidak ditemukan.");
            }
            if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}#pane-stage-7")) {
                return;
            }

            // 0. Prasyarat Tahap 5 & 7:
            // - Simpan Data Sampel ($isDraft): cukup Penawaran sudah DEAL (alur paralel Tahap 6-8)
            // - Aktivasi Resmi SPM (!$isDraft): Penawaran DEAL dan pembayaran wajib Lunas (atau SKB terverifikasi)
            $syaratSpm = $this->syaratTunjukPelaksanaTerpenuhi($id);
            if ($isDraft) {
                if (empty($syaratSpm['deal']) && !$this->canEditSubmittedData(true, $id)) {
                    $this->setFlashError('Pencatatan Data Sampel belum dapat dilakukan: Surat Penawaran harus berstatus DEAL terlebih dahulu.');
                    $f3->reroute("/order/{$id}#pane-stage-7");
                    return;
                }
            } elseif (empty($syaratSpm['ok']) && !$this->canEditSubmittedData(true, $id)) {
                $this->setFlashError('Aktivasi SPM belum dapat dilakukan: Surat Penawaran harus berstatus DEAL dan pembayaran wajib Lunas (atau Surat Kesanggupan Bayar terverifikasi Keuangan).');
                $f3->reroute("/order/{$id}#pane-stage-7");
                return;
            }

            // 1. Syarat Utama: Ketua Tim harus sudah memilih PIC PO / Ketua Pelaksana terlebih dahulu (hanya saat aktivasi resmi, bukan draf)
            $pelaksanaId = !empty($order['ketua_pelaksana_id']) ? (int)$order['ketua_pelaksana_id'] : 0;
            if (!$isDraft && $pelaksanaId <= 0) {
                $this->setFlashError('Aktivasi SPM belum dapat dilakukan: Ketua Tim harus menunjuk PIC PO / Ketua Pelaksana terlebih dahulu.');
                $f3->reroute("/order/{$id}#pane-stage-7");
                return;
            }

            // 2. Otoritas Tahap 7 (Pemisahan Hak):
            // - Catat / Simpan Draf Data Sampel ($isDraft): Ketua Tim divisi, Superadmin, PIC PO, atau PIC Proposal
            // - Aktivasi Resmi SPM (!$isDraft): HANYA Ketua Tim OPTI divisi terkait atau Superadmin
            $curUserId = (int)$this->getUserId();
            $isSuperadmin = $this->isSuperadmin();
            $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
            $isPicPo = ($curUserId > 0 && $curUserId === $pelaksanaId);
            $isPicProposal = ($curUserId > 0 && (
                (int)($order['pic_proposal_id'] ?? 0) === $curUserId ||
                (int)($order['pic_proposal_cadangan_id'] ?? 0) === $curUserId
            ));

            if ($isDraft) {
                if (!$isSuperadmin && !$isKetuaTimDivisi && !$isPicPo && !$isPicProposal) {
                    $this->setFlashError('Akses Ditolak: Pencatatan draf data penerimaan sampel hanya dapat dilakukan oleh PIC / Tim Teknis yang ditugaskan atau Ketua Tim OPTI.');
                    $f3->reroute("/order/{$id}#pane-stage-7");
                    return;
                }
            } else {
                if (!$isSuperadmin && !$isKetuaTimDivisi) {
                    $this->setFlashError('Akses Ditolak: Aktivasi resmi titik awal SPM hanya dapat dilakukan oleh Ketua Tim OPTI divisi terkait atau Superadmin. PIC / Tim Teknis hanya berwenang mencatat draf data penerimaan sampel.');
                    $f3->reroute("/order/{$id}#pane-stage-7");
                    return;
                }
            }

            // 2b. Validasi 3 Pilar Prasyarat Aktivasi SPM (Pembayaran, Data Sampel, Status PKS) wajib terceklis semua saat aktivasi resmi
            if (!$isDraft) {
                $missingPillars = [];
                if (empty($syaratSpm['ok'])) {
                    $missingPillars[] = '1. Status Pembayaran';
                }
                $isSampelRecorded = !empty($order['tanggal_spm_mulai'])
                    || !empty($order['tanggal_terima_sampel'])
                    || !empty($order['tanggal_spm_draft'])
                    || !empty(trim((string)($order['catatan_trigger_spm'] ?? '')))
                    || !empty($order['file_bukti_sampel']);
                if (!$isSampelRecorded) {
                    $missingPillars[] = '2. Data Sampel (wajib klik Simpan Data Sampel terlebih dahulu)';
                }
                $isPksDoneCheck = false;
                try {
                    $cekPksBaru = $this->db->exec("SELECT id FROM pks_kontrak WHERE order_id = ? AND status = 'selesai' LIMIT 1", [1 => $id]);
                    if (!empty($cekPksBaru)) {
                        $isPksDoneCheck = true;
                    }
                } catch (\Throwable $ePksCek) {}
                if (!$isPksDoneCheck && !empty($order['po_id'])) {
                    try {
                        $cekPksLama = $this->db->exec("SELECT id FROM kontrak_pks WHERE po_id = ? LIMIT 1", [1 => (int)$order['po_id']]);
                        if (!empty($cekPksLama)) {
                            $isPksDoneCheck = true;
                        }
                    } catch (\Throwable $ePksLama) {}
                }
                if (!$isPksDoneCheck) {
                    try {
                        $cekPoPks = $this->db->exec("SELECT id FROM po_kegiatan WHERE order_id = ? AND kontrak_dibuat_at IS NOT NULL LIMIT 1", [1 => $id]);
                        if (!empty($cekPoPks)) {
                            $isPksDoneCheck = true;
                        }
                    } catch (\Throwable $ePoPks) {}
                }
                $isPksWajibSpmPost = (strtolower(trim((string)($order['jenis_layanan_opti'] ?? ''))) !== 'selulosa');
                if ($isPksWajibSpmPost && !$isPksDoneCheck) {
                    $missingPillars[] = '3. Status PKS';
                }
                if (!empty($missingPillars)) {
                    $this->setFlashError('Aktivasi SPM terkunci: Prasyarat wajib belum terpenuhi: <strong>' . implode(', ', $missingPillars) . '</strong>.');
                    $f3->reroute("/order/{$id}#pane-stage-7");
                    return;
                }
            }

            $hasPoKegiatan = false;
            try {
                $cekPo = $this->db->exec("SELECT id FROM po_kegiatan WHERE order_id = ? LIMIT 1", [1 => $id]);
                $hasPoKegiatan = !empty($cekPo);
            } catch (\Throwable $ePo) {}
            $isAlreadyActivated = !empty($order['tanggal_spm_mulai']) || !empty($order['tanggal_terima_sampel']);
            $isLockedSpm = (($order['status'] ?? '') === 'selesai') || !empty($order['po_id']) || $hasPoKegiatan;
            if ($isLockedSpm && !$this->canEditSubmittedData(true, $id)) {
                $this->setFlashError("Akses Ditolak: SPM / PO / Order sudah diaktifkan atau selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.");
                $f3->reroute("/order/{$id}#pane-stage-7");
                return;
            }

            $labelTrigger = [
                'sampel_diterima' => 'Penerimaan Fisik Sampel',
                'kick_off' => 'Rapat Kick-Off',
                'tanda_tangan_pks' => 'Aktivasi Titik Awal SPM'
            ][$triggerTipe] ?? 'Aktivasi Titik Awal SPM';

            // Upload opsional gambar bukti fisik sampel
            $orderModel->ensureKolomBuktiSampel();
            $fileBuktiSampel = null;
            if (!empty($_FILES['file_bukti_sampel']['name']) && (int)($_FILES['file_bukti_sampel']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmpPath = $_FILES['file_bukti_sampel']['tmp_name'] ?? '';
                $size    = (int)($_FILES['file_bukti_sampel']['size'] ?? 0);
                $ext     = strtolower(pathinfo((string)$_FILES['file_bukti_sampel']['name'], PATHINFO_EXTENSION));
                $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                if (!in_array($ext, $allowedExt, true)) {
                    throw new \Exception('Format gambar bukti fisik sampel harus JPG, JPEG, PNG, WEBP, atau GIF.');
                }
                if ($size <= 0 || $size > 5 * 1024 * 1024) {
                    throw new \Exception('Ukuran gambar bukti fisik sampel maksimal 5 MB.');
                }
                if (function_exists('finfo_open') && is_file($tmpPath)) {
                    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                    $mime  = $finfo ? (string)@finfo_file($finfo, $tmpPath) : '';
                    if ($finfo) { @finfo_close($finfo); }
                    if ($mime !== '' && strpos($mime, 'image/') !== 0) {
                        throw new \Exception('File bukti fisik sampel yang diunggah bukan gambar yang valid.');
                    }
                }
                $uploadDirRel = 'uploads/bukti_sampel/';
                $uploadDirAbs = dirname(__DIR__, 2) . '/' . $uploadDirRel;
                if (!is_dir($uploadDirAbs)) {
                    @mkdir($uploadDirAbs, 0775, true);
                }
                $namaFile = 'sampel_' . $id . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                if (!move_uploaded_file($tmpPath, $uploadDirAbs . $namaFile)) {
                    throw new \Exception('Gagal menyimpan file gambar bukti fisik sampel.');
                }
                $fileBuktiSampel = $uploadDirRel . $namaFile;
            }

            if ($isDraft) {
                // Jangan izinkan Simpan Draf menimpa data SPM yang sudah resmi diaktifkan
                if ($isAlreadyActivated) {
                    $this->setFlashError('SPM sudah diaktifkan secara resmi sehingga tidak dapat disimpan sebagai draf. Gunakan tombol simpan/aktifkan untuk memperbarui data SPM.');
                    $f3->reroute("/order/{$id}#pane-stage-7");
                    return;
                }
                // Pastikan kolom tanggal_spm_draft tersedia agar tanggal draf tersimpan tanpa mengaktifkan SPM resmi
                try {
                    $cekColDraftSpm = $this->db->exec("SHOW COLUMNS FROM order_layanan LIKE 'tanggal_spm_draft'");
                    if (empty($cekColDraftSpm)) {
                        $this->db->exec("ALTER TABLE order_layanan ADD COLUMN tanggal_spm_draft DATE NULL AFTER tanggal_spm_mulai");
                    }
                } catch (\Throwable $eColDraftSpm) {}

                // Tanggal Data Sampel & WA ke Humas bersifat first-time only (tidak menimpa tanggal pertama dan tidak spam saat diperbarui)
                $existingTglDraft = trim((string)($order['tanggal_spm_draft'] ?? ''));
                $isFirstTimeSampel = ($existingTglDraft === '' || strpos($existingTglDraft, '0000') === 0);

                if ($isFirstTimeSampel) {
                    $tglDraftSimpan = (!empty($post['tanggal_spm_mulai']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$post['tanggal_spm_mulai'])))
                        ? trim((string)$post['tanggal_spm_mulai'])
                        : date('Y-m-d');
                } else {
                    $tglDraftSimpan = $existingTglDraft;
                }

                if ($fileBuktiSampel !== null) {
                    $this->db->exec(
                        "UPDATE order_layanan SET spm_trigger_tipe = ?, catatan_trigger_spm = ?, file_bukti_sampel = ?, tanggal_spm_draft = ? WHERE id = ?",
                        [1 => $triggerTipe, 2 => (!empty($catatanTrigger) ? $catatanTrigger : null), 3 => $fileBuktiSampel, 4 => $tglDraftSimpan, 5 => $id]
                    );
                } else {
                    $this->db->exec(
                        "UPDATE order_layanan SET spm_trigger_tipe = ?, catatan_trigger_spm = ?, tanggal_spm_draft = ? WHERE id = ?",
                        [1 => $triggerTipe, 2 => (!empty($catatanTrigger) ? $catatanTrigger : null), 3 => $tglDraftSimpan, 4 => $id]
                    );
                }
                $this->logActivity($id, 'sampel', 'draft_spm', ($isFirstTimeSampel ? 'Mencatat' : 'Memperbarui') . " data penerimaan sampel / titik awal SPM ({$labelTrigger})");
                $ordLblDraft = \NotificationService::formatOrderLabel($order, $id);
                $ptDraft = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';
                $namaPencatat = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'PIC Teknis');
                $tglSampelNotif = ($tglDraftSimpan && strtotime($tglDraftSimpan)) ? date('d/m/Y', strtotime($tglDraftSimpan)) : date('d/m/Y');

                if ($isFirstTimeSampel) {
                    if (!$isKetuaTimDivisi && !$isSuperadmin) {
                        try {
                            $bayarSiapDraft = !empty($syaratSpm['ok']);
                            \NotificationService::send($this->db, [
                                'order_id'        => $id,
                                'target_role'     => 'ketua_tim',
                                'target_layanan'  => $order['jenis_layanan_opti'] ?? 'semua',
                                'judul'           => $bayarSiapDraft ? 'Data Sampel Tercatat — Verifikasi SPM' : 'Data Sampel Tercatat (Menunggu Pembayaran)',
                                'pesan'           => $bayarSiapDraft
                                    ? "{$namaPencatat} telah mencatat data sampel untuk order {$ordLblDraft} ({$ptDraft}) pada tanggal {$tglSampelNotif}. Silakan periksa prasyarat dan klik Aktifkan SPM."
                                    : "{$namaPencatat} telah mencatat data sampel untuk order {$ordLblDraft} ({$ptDraft}) pada tanggal {$tglSampelNotif}. Aktivasi SPM dapat dilakukan setelah pembayaran terverifikasi.",
                                'tipe'            => 'info',
                                'icon'            => 'bi-box-seam',
                                'link_url'        => "/order/{$id}#pane-stage-7",
                                'created_by'      => $curUserId > 0 ? $curUserId : null,
                                'created_by_name' => $namaPencatat
                            ]);
                        } catch (\Throwable $eNotifDraft) {}
                        $msgDraftSpm = "Data penerimaan sampel berhasil disimpan! Notifikasi telah dikirim ke Ketua Tim OPTI dan Humas.";
                    } else {
                        $msgDraftSpm = "Data penerimaan sampel berhasil disimpan! Tanggal sampel tercatat dan notifikasi telah dikirim ke Humas.";
                    }

                    // Kabari Humas (Bu Yani) via Notifikasi & WhatsApp — first-time only saat sampel pertama kali dicatat
                    try {
                        \NotificationService::send($this->db, [
                            'order_id'        => $id,
                            'target_role'     => 'humas',
                            'target_layanan'  => 'semua',
                            'judul'           => 'Sampel Diterima',
                            'pesan'           => "Data penerimaan sampel ({$labelTrigger}) untuk order {$ordLblDraft} ({$ptDraft}) telah dicatat pada tanggal {$tglSampelNotif}.",
                            'tipe'            => 'info',
                            'icon'            => 'bi-box-seam',
                            'link_url'        => "/order/{$id}#pane-stage-7",
                            'created_by'      => $curUserId > 0 ? $curUserId : null,
                            'created_by_name' => $namaPencatat
                        ]);
                    } catch (\Throwable $eNotifHumas) {}
                } else {
                    $msgDraftSpm = "Data sampel berhasil diperbarui (tanggal penerimaan awal {$tglSampelNotif} tetap dipertahankan).";
                }
                if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'success'                 => true,
                        'message'                 => $msgDraftSpm,
                        'saved_at'                => date('H:i'),
                        'file_bukti_sampel_url'   => $fileBuktiSampel ? ($f3->get('BASE') . '/' . $fileBuktiSampel) : null,
                        'file_bukti_sampel_name'  => $fileBuktiSampel ? basename($fileBuktiSampel) : null,
                    ]);
                    exit;
                }
                $this->setFlashSuccess($msgDraftSpm);
                $f3->reroute("/order/{$id}#pane-stage-7");
                return;
            }

            // Durasi dan satuan waktu mengikuti data tarif & parameter / proposal
            $durasiNilai = (int)($post['spm_durasi_nilai'] ?? 0);
            if ($durasiNilai <= 0) {
                $durasiNilai = (int)($order['spm_durasi_nilai'] ?? ($order['durasi_hari_kerja'] ?? 30));
            }
            if ($durasiNilai <= 0) {
                $durasiNilai = 30;
            }

            $durasiSatuan = trim($post['spm_durasi_satuan'] ?? '');
            if (!in_array($durasiSatuan, ['Hari Kerja', 'Hari Kalender', 'Minggu', 'Bulan', 'Tahun'])) {
                $durasiSatuan = !empty($order['spm_durasi_satuan']) ? $order['spm_durasi_satuan'] : 'Hari Kerja';
            }
            if (!in_array($durasiSatuan, ['Hari Kerja', 'Hari Kalender', 'Minggu', 'Bulan', 'Tahun'])) {
                $durasiSatuan = 'Hari Kerja';
            }

            $kalkulasi = $orderModel->simpanAktivasiSpm($id, $tanggalMulai, $durasiNilai, $durasiSatuan, $triggerTipe, $catatanTrigger, $fileBuktiSampel);
            $deadlineFormatted = date('d M Y', strtotime($kalkulasi['tanggal_deadline_spm']));
            $jmlLibur = count($kalkulasi['libur_dilewati'] ?? []);

            $labelTrigger = [
                'sampel_diterima' => 'Penerimaan Fisik Sampel',
                'kick_off' => 'Rapat Kick-Off',
                'tanda_tangan_pks' => 'Aktivasi Titik Awal SPM'
            ][$triggerTipe] ?? 'Aktivasi Titik Awal SPM';

            // Jejak Audit Activity Log
            $namaPetugas = $_SESSION['nama_lengkap'] ?? 'Ketua Tim Teknis';
            $this->logActivity($id, 'sampel', 'terima_sampel', "Aktivasi SPM via {$labelTrigger} (Target Selesai: {$kalkulasi['tanggal_deadline_spm']}, Durasi: {$durasiNilai} {$durasiSatuan})");

            // Audit Tahap 7: Titik awal pengerjaan dicatat & diselesaikan secara resmi
            $currentUserId = (int)$this->getUserId();
            $roleAuditSpm = $isSuperadmin ? 'Superadmin' : ($isKetuaTimDivisi ? 'Ketua Tim OPTI' : 'PIC PO / Ketua Pelaksana');
            $namaPelakuOpti = $namaPetugas ?: $roleAuditSpm;
            $waktuSelesaiSpm = date('Y-m-d H:i:s');
            StageAudit::recordDibaca($this->db, $id, 7, $currentUserId, $namaPelakuOpti, $roleAuditSpm);
            StageAudit::recordKirim($this->db, $id, 7, 'Aktivasi Titik Awal & Jadwal SPM', $currentUserId, $namaPelakuOpti, $roleAuditSpm, $waktuSelesaiSpm, "Aktivasi Titik Awal SPM ({$labelTrigger})");

            $msg = "Aktivasi SPM via <strong>{$labelTrigger}</strong> berhasil dicatat! Batas waktu penyelesaian resmi: <strong>{$deadlineFormatted}</strong> ({$durasiNilai} {$durasiSatuan}";
            if ($jmlLibur > 0 && strpos(strtolower($durasiSatuan), 'kerja') !== false) {
                $msg .= ", melewati {$jmlLibur} hari libur nasional";
            }
            $msg .= ").";

            $this->setFlashSuccess($msg);

            // Kirim Notifikasi aktivasi SPM ke pihak terkait (tanpa self-notif) & PJT Lingkungan jika divisi lingkungan
            try {
                $ordLblSpm = \NotificationService::formatOrderLabel($order, $id);
                $ptSpm = !empty($order['nama_perusahaan']) ? $order['nama_perusahaan'] : 'Klien';

                if (!$isKetuaTimDivisi || $isSuperadmin) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim',
                        'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                        'judul'          => 'SPM Aktif',
                        'pesan'          => "SPM order {$ordLblSpm} ({$ptSpm}) telah diaktifkan melalui {$labelTrigger} (Target selesai: {$deadlineFormatted}). Order siap untuk penyusunan PO.",
                        'tipe'           => 'info',
                        'icon'           => 'bi-box-seam-fill',
                        'link_url'       => "/order/{$id}#pane-stage-8",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPelakuOpti
                    ]);
                }

                // Kabari Humas (Bu Yani) via Notifikasi & WhatsApp hanya jika belum pernah dikabari saat Simpan Data Sampel (first-time only)
                $sudahAdaTglSampelDraft = !empty($order['tanggal_spm_draft']) && strpos((string)$order['tanggal_spm_draft'], '0000') !== 0;
                if (!$sudahAdaTglSampelDraft) {
                    $tglSpmNotif = ($tanggalMulai && strtotime($tanggalMulai)) ? date('d/m/Y', strtotime($tanggalMulai)) : date('d/m/Y');
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'humas',
                        'target_layanan' => 'semua',
                        'judul'          => 'Sampel Diterima / SPM Aktif',
                        'pesan'          => "Sampel diterima / SPM order {$ordLblSpm} ({$ptSpm}) tercatat pada tanggal {$tglSpmNotif} melalui {$labelTrigger}.",
                        'tipe'           => 'info',
                        'icon'           => 'bi-box-seam-fill',
                        'link_url'       => "/order/{$id}#pane-stage-7",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPelakuOpti
                    ]);
                }

                if ($pelaksanaId > 0 && $pelaksanaId !== $currentUserId) {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'tim_kerja',
                        'target_user_id' => $pelaksanaId,
                        'target_layanan' => $order['jenis_layanan_opti'] ?? 'semua',
                        'judul'          => 'SPM Aktif — Susun PO Kegiatan',
                        'pesan'          => "SPM order {$ordLblSpm} ({$ptSpm}) telah diaktifkan melalui {$labelTrigger} (Target selesai: {$deadlineFormatted}). Silakan susun PO Kegiatan.",
                        'tipe'           => 'primary',
                        'icon'           => 'bi-box-seam-fill',
                        'link_url'       => "/po-kegiatan/buat?order_id={$id}",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPelakuOpti
                    ]);
                }

                \NotificationService::send($this->db, [
                    'order_id'       => $id,
                    'target_role'    => 'ketua_tim_mitra',
                    'target_layanan' => 'semua',
                    'judul'          => 'SPM Order Aktif',
                    'pesan'          => "SPM order {$ordLblSpm} ({$ptSpm}) telah resmi diaktifkan melalui {$labelTrigger} (Target selesai: {$deadlineFormatted}).",
                    'tipe'           => 'info',
                    'icon'           => 'bi-stopwatch-fill',
                    'link_url'       => "/order/{$id}#pane-stage-7",
                    'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                    'created_by_name'=> $namaPelakuOpti
                ]);

                if (($order['jenis_layanan_opti'] ?? '') === 'lingkungan') {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'pjt_lingkungan',
                        'target_layanan' => 'lingkungan',
                        'judul'          => 'PO Lingkungan Siap Diproses',
                        'pesan'          => "SPM order {$ordLblSpm} ({$ptSpm}) telah aktif melalui {$labelTrigger} (Target selesai: {$deadlineFormatted}). PO Kegiatan kini siap diproses.",
                        'tipe'           => 'primary',
                        'icon'           => 'bi-clipboard-check',
                        'link_url'       => "/order/{$id}#pane-stage-8",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPelakuOpti
                    ]);
                }
            } catch (\Exception $eNotif) {}

            // [BARU] Sampel diterima bisa jadi syarat TERAKHIR dari tiga syarat "siap
            // ditunjuk pelaksana" (disposisi + lunas + sampel) -- cek & notif di sini juga.
            if (class_exists('KetuaTimController')) {
                \KetuaTimController::notifikasiJikaSiapPenunjukan($this->db, $id, $currentUserId > 0 ? $currentUserId : null);
            }
        } catch (\Exception $e) {
            $this->setFlashError('Gagal mencatat aktivasi SPM: ' . $e->getMessage());
        }

        $f3->reroute("/order/{$id}#cardPo");
    }

    /**
     * Tim Keuangan mengunggah berkas bukti pembayaran pelanggan dan mengonfirmasi lunas
     * Route: POST /order/@id/konfirmasi-pembayaran
     */
    public function konfirmasiPembayaran($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);

        $role = $this->getUserRole();
        $canBayar = $this->isSuperadmin() || $this->isKeuangan();
        if (!$canBayar) {
            $this->setFlashError('Akses Ditolak: Pengunggahan dan verifikasi bukti pembayaran merupakan wewenang Tim Keuangan.');
            $f3->reroute("/order/{$id}");
            return;
        }

        $post = $f3->get('POST');
        $userId = $this->getUserId() ?? 1;

        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            $this->setFlashError("Order Layanan #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $statusOrdKonf = strtolower(trim((string)($order['status'] ?? '')));
        $statusKeuKonf = strtolower(trim((string)($order['status_keuangan'] ?? '')));
        if (in_array($statusOrdKonf, ['batal', 'ditolak'], true)) {
            $this->setFlashError('Akses Ditolak: Order berstatus batal/ditolak dan tidak dapat menerima pembayaran.');
            $f3->reroute("/order/{$id}");
            return;
        }
        $spModelKonf = new \SuratPenawaran($this->db);
        $spKonf = $spModelKonf->getByOrderId($id);
        if (!$this->isOrderDealOrSelesai($order, $spKonf) || !in_array($statusKeuKonf, ['menunggu_pembayaran', 'terbayar_sebagian', 'sebagian', 'lunas'], true)) {
            $this->setFlashError('Tahap 7 belum terbuka: Penawaran harus berstatus DEAL dan sudah didisposisikan ke Tim Keuangan terlebih dahulu.');
            $f3->reroute("/order/{$id}#pane-stage-5");
            return;
        }

        // Hanya kunci jika pembayaran sudah LUNAS (agar order SKB yang sudah selesai/BAST tetap dapat dicatat pelunasannya)
        $isBayarLocked = ($statusKeuKonf === 'lunas');
        if ($isBayarLocked && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Akses Ditolak: Pembayaran telah berstatus LUNAS sehingga dikunci. Hubungi Superadmin untuk membuka izin edit.');
            $f3->reroute("/order/{$id}#pane-stage-6");
            return;
        }

        $biayaAcuan = (!empty($spKonf['nominal_penawaran']) && (float)$spKonf['nominal_penawaran'] > 0)
            ? (float)$spKonf['nominal_penawaran']
            : (float)($order['estimasi_biaya'] ?: 0);

        $tanggalBayar = !empty($post['tanggal_bayar']) ? $post['tanggal_bayar'] : date('Y-m-d');
        $tglSahRaw    = trim((string)($post['tanggal_pengesahan'] ?? ''));
        $tanggalPengesahan = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglSahRaw) ? $tglSahRaw : null;   // opsional
        $keterangan   = trim($post['keterangan'] ?? 'Pembayaran lunas via tagihan balai');
        $rawJumlah    = str_replace(['.', ',', ' '], '', (string)($post['jumlah'] ?? ''));
        $jumlah       = ($rawJumlah !== '' && is_numeric($rawJumlah)) ? (float)$rawJumlah : $biayaAcuan;
        $terminKe     = !empty($post['termin_ke']) ? (int)$post['termin_ke'] : 1;
        $isKesanggupanBayar = !empty($post['is_kesanggupan_bayar']) && $post['is_kesanggupan_bayar'] == '1';

        if (!$isKesanggupanBayar && empty($post['is_edit'])) {
            if ($jumlah <= 0) {
                $this->setFlashError('Nominal pembayaran harus lebih dari Rp 0.');
                $f3->reroute("/order/{$id}#pane-stage-6");
                return;
            }
            $payModelCheck = new OptiPembayaran($this->db);
            $sudahBayar = $payModelCheck->hitungTotalTerbayar($id);
            $sisaTagihan = max(0.0, $biayaAcuan - $sudahBayar);
            if ($biayaAcuan > 0 && $jumlah > $sisaTagihan) {
                $this->setFlashError('Nominal pembayaran (Rp ' . number_format($jumlah, 0, ',', '.') . ') melebihi sisa tagihan sebesar Rp ' . number_format($sisaTagihan, 0, ',', '.') . '.');
                $f3->reroute("/order/{$id}#pane-stage-6");
                return;
            }
        }

        // 1. Jalur Surat Kesanggupan Bayar (Skip pembayaran sekarang)
        if ($isKesanggupanBayar) {
            try {
                $isDisposisi = !empty($post['disposisi_langsung']) && $post['disposisi_langsung'] == '1';
                $statusVerif = $isDisposisi ? 'terverifikasi' : 'menunggu';

                // Cek jika sudah ada draf kesanggupan bayar sebelumnya
                $existingKb = $this->db->exec("SELECT id FROM opti_pembayaran WHERE order_id = ? AND is_kesanggupan_bayar = 1 ORDER BY id DESC LIMIT 1", [$id]);
                if (!empty($existingKb)) {
                    $payId = (int)$existingKb[0]['id'];
                    $this->db->exec(
                        "UPDATE opti_pembayaran SET keterangan = ?, status_verifikasi = ?, verifikator_id = ?, tanggal_bayar = ? WHERE id = ?",
                        [1 => ($keterangan ?: 'Dicatat via Surat Kesanggupan Bayar.'), 2 => $statusVerif, 3 => $userId, 4 => date('Y-m-d'), 5 => $payId]
                    );
                } else {
                    $pembayaran = new OptiPembayaran($this->db);
                    $pembayaran->order_id = $id;
                    $pembayaran->termin_ke = 0;
                    $pembayaran->tanggal_bayar = date('Y-m-d');
                    $pembayaran->jumlah = 0;
                    $pembayaran->metode_pembayaran = null;
                    $pembayaran->nomor_transaksi_ntpn = null;
                    $pembayaran->keterangan = $keterangan ?: 'Dicatat via Surat Kesanggupan Bayar.';
                    $pembayaran->bukti_bayar = null;
                    $pembayaran->status_verifikasi = $statusVerif;
                    $pembayaran->is_kesanggupan_bayar = 1;
                    $pembayaran->verifikator_id = $userId;
                    $pembayaran->created_at = date('Y-m-d H:i:s');
                    $pembayaran->save();
                }

                if ($isDisposisi) {
                    $orderModel->terbitkanNomorOrder($id);
                    $this->db->exec(
                        "UPDATE order_layanan SET status_keuangan = IF(status_keuangan = 'lunas', 'lunas', 'terbayar_sebagian'), disposisi_katim_at = COALESCE(disposisi_katim_at, NOW()), disposisi_katim_oleh = COALESCE(disposisi_katim_oleh, ?) WHERE id = ?",
                        [1 => $userId, 2 => $id]
                    );
                    $this->setFlashSuccess('Order berhasil dikonfirmasi via Surat Kesanggupan Bayar dan didisposisikan ke Ketua Tim. Tahap 8 (Aktivasi SPM) telah aktif.');
                    $this->logActivity($id, 'pembayaran', 'verifikasi_pembayaran', "Pencatatan Surat Kesanggupan Bayar (Diverifikasi & Disposisi ke Ketua Tim)");
                    \NotificationService::kabariHumasPembayaran($this->db, $id, 0, 0.0, null, true, $userId, $_SESSION['nama_lengkap'] ?? 'Tim Keuangan');   // Humas selalu diberi tahu

                    // Kirim notifikasi ke Tim Mitra & Ketua Tim OPTI
                    try {
                        $namaPetugas = $_SESSION['nama_lengkap'] ?? 'Tim Keuangan';
                        $layananOpti = $order['jenis_layanan_opti'] ?? 'semua';
                        $nomorOrderStr = \NotificationService::formatOrderLabel($order, $id);
                        $namaPt = $order['nama_perusahaan'] ?? 'Pelanggan';

                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'ketua_tim',
                            'target_layanan' => $layananOpti,
                            'judul'          => 'Tunjuk Ketua Pelaksana PO',
                            'pesan'          => "Order {$nomorOrderStr} ({$namaPt}) terkonfirmasi (Kesanggupan Bayar). Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8).",
                            'tipe'           => 'info',
                            'icon'           => 'bi-file-earmark-check',
                            'link_url'       => "/order/{$id}",
                            'created_by'     => $userId > 0 ? $userId : null,
                            'created_by_name'=> $namaPetugas
                        ]);

                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'ketua_tim_mitra',
                            'target_layanan' => 'semua',
                            'judul'          => 'SKB Order Terkonfirmasi',
                            'pesan'          => "Surat Kesanggupan Bayar untuk order {$nomorOrderStr} ({$namaPt}) telah terkonfirmasi dan diteruskan ke Ketua Tim OPTI.",
                            'tipe'           => 'success',
                            'icon'           => 'bi-file-earmark-check',
                            'link_url'       => "/order/{$id}",
                            'created_by'     => $userId > 0 ? $userId : null,
                            'created_by_name'=> $namaPetugas
                        ]);

                        \NotificationService::send($this->db, [
                            'order_id'       => $id,
                            'target_role'    => 'humas',
                            'target_layanan' => 'semua',
                            'judul'          => 'Surat Kesanggupan Bayar Diverifikasi — PKS Siap Dibuat',
                            'pesan'          => "Surat Kesanggupan Bayar untuk order {$nomorOrderStr} ({$namaPt}) telah diverifikasi oleh {$namaPetugas}. Dokumen Kontrak PKS siap disusun.",
                            'tipe'           => 'primary',
                            'icon'           => 'bi-file-earmark-check-fill',
                            'link_url'       => "/order/{$id}#pane-stage-10",
                            'created_by'     => $userId > 0 ? $userId : null,
                            'created_by_name'=> $namaPetugas
                        ]);
                    } catch (\Exception $eNotif) {}

                    // Kirim konfirmasi penerimaan Surat Kesanggupan Bayar ke WhatsApp pelanggan
                    try {
                        if (class_exists('WhatsAppService')) {
                            \WhatsAppService::sendPembayaranToClient($this->db, (int)$id, 0.0, 'kesanggupan', 0, date('Y-m-d'));
                        }
                    } catch (\Throwable $eSkbWaClient) {}
                } else {
                    $this->setFlashSuccess('Draf Surat Kesanggupan Bayar berhasil disimpan. Pembayaran belum didisposisikan ke Ketua Tim (order tetap di Tahap Pembayaran).');
                    $this->logActivity($id, 'pembayaran', 'simpan_draf_kesanggupan', "Simpan Draf Surat Kesanggupan Bayar");
                }
            } catch (\Exception $e) {
                $this->setFlashError('Gagal mencatat kesanggupan bayar: ' . $e->getMessage());
            }
            $f3->reroute("/order/{$id}?tahap=6");
            return;
        }

        // 2. Jalur Pembayaran Normal (Upload Bukti Bayar)
        $buktiBayarPath = null;
        if (!empty($_FILES['bukti_bayar']['name']) && $_FILES['bukti_bayar']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = 'uploads/bukti_bayar/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            $ext = strtolower(pathinfo($_FILES['bukti_bayar']['name'], PATHINFO_EXTENSION));
            $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
            if (!in_array($ext, $allowedExts, true)) {
                $this->setFlashError('Format berkas bukti bayar harus berupa PDF, JPG, JPEG, atau PNG.');
                $f3->reroute("/order/{$id}");
                return;
            }
            if ((int)($_FILES['bukti_bayar']['size'] ?? 0) > 5 * 1024 * 1024) {
                $this->setFlashError('Ukuran berkas bukti bayar melebihi batas maksimal 5 MB.');
                $f3->reroute("/order/{$id}");
                return;
            }
            if (function_exists('finfo_open')) {
                $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? @finfo_file($finfo, $_FILES['bukti_bayar']['tmp_name']) : '';
                if ($finfo) { @finfo_close($finfo); }
                if ($mime !== '' && !in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
                    $this->setFlashError('Isi berkas bukti bayar tidak valid (wajib PDF, JPG, atau PNG asli).');
                    $f3->reroute("/order/{$id}");
                    return;
                }
            }
            $fileName = 'bukti_' . $id . '_' . time() . '.' . $ext;
            $targetFile = $uploadDir . $fileName;
            if (move_uploaded_file($_FILES['bukti_bayar']['tmp_name'], $targetFile)) {
                $buktiBayarPath = $targetFile;
            }
        }

        if (empty($buktiBayarPath) && empty($post['is_edit'])) {
            $this->setFlashError('Harap lampirkan berkas bukti pembayaran/invoice pelanggan.');
            $f3->reroute("/order/{$id}");
            return;
        }

        try {
            $payModel = new OptiPembayaran($this->db);
            $existing = $payModel->getByOrderId($id);

            if (!empty($existing) && !empty($buktiBayarPath) && !empty($post['is_edit'])) {
                // Update pembayaran yang sudah ada jika upload ulang
                $payId = (int)$existing[0]['id'];
                // Perbarui bukti saja: keterangan lama dipertahankan kecuali diisi, dan status pembayaran TIDAK diubah
                // (sebelumnya langsung dipaksa 'lunas' walau baru bayar sebagian).
                $ketBaru = trim($post['keterangan'] ?? '');
                $this->db->exec(
                    "UPDATE opti_pembayaran SET tanggal_bayar = ?, bukti_bayar = ?, keterangan = ?, verifikator_id = ? WHERE id = ?",
                    array(1 => $tanggalBayar, 2 => $buktiBayarPath, 3 => ($ketBaru !== '' ? $ketBaru : ($existing[0]['keterangan'] ?? null)), 4 => $userId, 5 => $payId)
                );
                if ($tanggalPengesahan !== null) { $this->db->exec("UPDATE opti_pembayaran SET tanggal_pengesahan = ? WHERE id = ?", array(1 => $tanggalPengesahan, 2 => $payId)); }
                $this->logActivity($id, 'pembayaran', 'perbarui_bukti_bayar', "Perbarui berkas bukti pembayaran Termin #" . (int)($existing[0]['termin_ke'] ?? 1));
                $this->setFlashSuccess("Berkas bukti pembayaran berhasil diperbarui.");
                $f3->reroute("/order/{$id}");
                return;
            } else {
                // Tambah data pembayaran baru
                $payModel->tambahPembayaran([
                    'order_id'             => $id,
                    'po_id'                => !empty($order['po_id']) ? (int)$order['po_id'] : null,
                    'termin_ke'            => $terminKe,
                    'tanggal_bayar'        => $tanggalBayar,
                    'jumlah'               => $jumlah > 0 ? $jumlah : 1,
                    'metode_pembayaran'    => 'transfer_bank',
                    'nomor_transaksi_ntpn' => '',
                    'keterangan'           => $keterangan,
                    'bukti_bayar'          => $buktiBayarPath,
                    'status_verifikasi'    => 'terverifikasi',
                    'tanggal_pengesahan'   => $tanggalPengesahan,
                    'verifikator_id'       => $userId
                ]);
            }

            $orderModel->terbitkanNomorOrder($id);
            $statusBaru = method_exists($payModel, 'recalcStatusKeuangan') ? $payModel->recalcStatusKeuangan($id) : 'lunas';
            if (empty($statusBaru)) {
                $statusBaru = 'lunas';
            }

            // Perbarui status_keuangan (deadline SPM baru dihitung saat aktivasi titik awal di Tahap 7)
            $this->db->exec(
                "UPDATE order_layanan SET status_keuangan = ? WHERE id = ?",
                array(1 => $statusBaru, 2 => $id)
            );

            $skbSpRows = $this->db->exec("SELECT COUNT(*) AS c FROM tb_surat_penawaran WHERE order_id = ? AND surat_kesanggupan_bayar IS NOT NULL AND surat_kesanggupan_bayar <> ''", [1 => $id]);
            $punyaFileSkb = !empty($skbSpRows) && (int)($skbSpRows[0]['c'] ?? 0) > 0;
            $bolehLanjutKatim = ($statusBaru === 'lunas') || ($punyaFileSkb && $jumlah > 0);

            if ($bolehLanjutKatim) {
                $this->db->exec(
                    "UPDATE order_layanan SET disposisi_katim_at = NOW(), disposisi_katim_oleh = ? WHERE id = ? AND disposisi_katim_at IS NULL",
                    [1 => $userId, 2 => $id]
                );
            }
            if ($bolehLanjutKatim && class_exists('KetuaTimController')) {
                \KetuaTimController::notifikasiJikaSiapPenunjukan($this->db, $id, $userId);
            }

            $namaPetugas = $_SESSION['nama_lengkap'] ?? 'Tim Keuangan';
            $logLabelPay = ($statusBaru === 'lunas')
                ? "Verifikasi pembayaran lunas (Rp " . number_format($jumlah, 0, ',', '.') . ")"
                : "Verifikasi pembayaran Termin #{$terminKe} (Rp " . number_format($jumlah, 0, ',', '.') . ")";
            $this->logActivity($id, 'pembayaran', 'verifikasi_pembayaran', $logLabelPay);
            \NotificationService::kabariHumasPembayaran($this->db, $id, (int)$terminKe, (float)$jumlah, ($statusBaru === 'lunas'), false, $userId, $namaPetugas);   // Humas selalu diberi tahu

            // Audit Tahap 6: Pembayaran diverifikasi / diunggah (FIRST TIME ONLY)
            $currentUserId = (int)$this->getUserId();
            if ($currentUserId > 0) {
                StageAudit::recordDibaca($this->db, $id, 6, $currentUserId, $namaPetugas, 'Tim Keuangan');
            }

            // Kirim Notifikasi ke Ketua Tim OPTI, Ketua Tim Mitra, dan Humas serta WA Pelanggan
            $isLunas = ($statusBaru === 'lunas');
            $layananOpti = $order['jenis_layanan_opti'] ?? 'semua';
            $nomorOrderStr = \NotificationService::formatOrderLabel($order, $id);
            $namaPt = $order['nama_perusahaan'] ?? 'Pelanggan';
            $nominalFmt = 'Rp ' . number_format($jumlah, 0, ',', '.');
            if ($bolehLanjutKatim) {
                try {
                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim',
                        'target_layanan' => $layananOpti,
                        'judul'          => $isLunas ? 'Pembayaran Lunas' : 'Pembayaran Termin & SKB Dikonfirmasi',
                        'pesan'          => $isLunas
                            ? "Order {$nomorOrderStr} ({$namaPt}) sudah lunas. Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8)."
                            : "Pembayaran Termin #{$terminKe} & SKB order {$nomorOrderStr} ({$namaPt}) dikonfirmasi. Silakan tunjuk Ketua Pelaksana lalu aktifkan SPM (Tahap 8).",
                        'tipe'           => 'success',
                        'icon'           => 'bi-cash-coin',
                        'link_url'       => "/order/{$id}",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPetugas
                    ]);

                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'ketua_tim_mitra',
                        'target_layanan' => 'semua',
                        'judul'          => $isLunas ? 'Pembayaran Order Lunas' : 'Pembayaran Termin Diterima',
                        'pesan'          => $isLunas
                            ? "Pembayaran order {$nomorOrderStr} ({$namaPt}) sebesar {$nominalFmt} telah LUNAS diverifikasi oleh {$namaPetugas}."
                            : "Pembayaran Termin #{$terminKe} order {$nomorOrderStr} ({$namaPt}) sebesar {$nominalFmt} telah diverifikasi oleh {$namaPetugas}.",
                        'tipe'           => 'success',
                        'icon'           => 'bi-cash-coin',
                        'link_url'       => "/order/{$id}#pane-stage-6",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPetugas
                    ]);

                    \NotificationService::send($this->db, [
                        'order_id'       => $id,
                        'target_role'    => 'humas',
                        'target_layanan' => 'semua',
                        'judul'          => 'Pembayaran Terverifikasi — PKS Siap Dibuat',
                        'pesan'          => "Pembayaran untuk order {$nomorOrderStr} ({$namaPt}) sebesar {$nominalFmt} telah diverifikasi oleh {$namaPetugas}. Dokumen Kontrak PKS siap disusun.",
                        'tipe'           => 'primary',
                        'icon'           => 'bi-file-earmark-check-fill',
                        'link_url'       => "/order/{$id}#pane-stage-10",
                        'created_by'     => $currentUserId > 0 ? $currentUserId : null,
                        'created_by_name'=> $namaPetugas
                    ]);
                } catch (\Exception $eNotif) {}
            }

            // Kirim konfirmasi penerimaan pembayaran ke WhatsApp pelanggan (setara dengan PembayaranOptiController::simpan)
            try {
                if (class_exists('WhatsAppService')) {
                    \WhatsAppService::sendPembayaranToClient($this->db, (int)$id, (float)$jumlah, (string)$statusBaru, (int)$terminKe, $tanggalBayar);
                }
            } catch (\Throwable $ePayWaClient) {}

            $pesanFlash = ($statusBaru === 'lunas')
                ? "Bukti pembayaran berhasil diunggah! Status pembayaran: <strong>Lunas</strong>. Tim OPTI dapat segera memulai pelaksanaan pengujian laboratorium."
                : "Bukti pembayaran Termin #{$terminKe} berhasil dicatat!";
            $this->setFlashSuccess($pesanFlash);
        } catch (\Exception $e) {
            $this->setFlashError('Gagal menyimpan konfirmasi pembayaran: ' . $e->getMessage());
        }

        $f3->reroute("/order/{$id}");
    }

    /**
     * Stream Berkas Dokumen Proposal secara Inline (Bebas Intersepsi Download / IDM)
     * Route: GET /order/@id/proposal/pdf
     */
    public function previewProposalPdf($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            $f3->error(404, 'Data order tidak ditemukan.');
            return;
        }

        $proposal = $orderModel->getProposalRiset($id);
        $filePath = '';
        if (!empty($proposal['file_proposal'])) {
            $baseDir = dirname(__DIR__, 2);
            $target = $baseDir . '/' . ltrim($proposal['file_proposal'], "/\\");
            if (file_exists($target)) {
                $filePath = $target;
            }
        }

        // Jika belum ada file fisik yang diunggah, tidak ada proposal dummy yang ditampilkan
        if (empty($filePath)) {
            $this->setFlashError('Belum ada berkas dokumen proposal yang diunggah untuk order ini.');
            $f3->reroute('/order/' . $id . '/proposal');
            return;
        }

        $filename = basename($filePath);
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mime = ($ext === 'pdf') ? 'application/pdf' : 'application/octet-stream';

        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Content-Length: ' . filesize($filePath));
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');
        
        while (ob_get_level()) {
            ob_end_clean();
        }
        readfile($filePath);
        exit;
    }

    /**
     * Endpoint Data JSON untuk Pratinjau Proposal Bebas IDM (Zero Interception)
     * Route: GET /order/@id/proposal/raw-data
     */
    public function proposalRawData($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Order tidak ditemukan']);
            exit;
        }

        $proposal = $orderModel->getProposalRiset($id);
        $baseDir = dirname(__DIR__, 2);
        $filePath = '';
        $isUploaded = false;
        if (!empty($proposal['file_proposal'])) {
            $target = $baseDir . '/' . ltrim($proposal['file_proposal'], "/\\");
            if (file_exists($target)) {
                $filePath = $target;
                $isUploaded = true;
            }
        }

        // Jika belum ada file fisik yang diunggah, tidak ada proposal dummy yang ditampilkan
        if (empty($filePath)) {
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode([
                'success' => false,
                'message' => 'Belum ada dokumen proposal fisik yang diunggah untuk order ini.'
            ]);
            exit;
        }

        $filename = basename($filePath);
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $isPdf = ($ext === 'pdf');
        $isWord = in_array($ext, ['doc', 'docx']);
        $fileSize = file_exists($filePath) ? filesize($filePath) : 0;
        
        $previewPdfPath = '';
        if ($isPdf) {
            $previewPdfPath = $filePath;
        } elseif ($isWord && file_exists($filePath)) {
            // Konversi Word (.docx / .doc) ke PDF beresolusi tinggi di server via Microsoft Word COM
            $cacheDir = $baseDir . '/storage/cache/proposals_pdf';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0777, true);
            }
            $cachePdf = $cacheDir . '/proposal_' . $id . '_' . md5($filePath . filemtime($filePath)) . '.pdf';
            if (!file_exists($cachePdf) || filesize($cachePdf) === 0) {
                $normDocx = str_replace('/', '\\', realpath($filePath) ?: $filePath);
                $normPdf = str_replace('/', '\\', $cachePdf);
                $convScript = str_replace('/', '\\', realpath('app/helpers/convert_docx_to_pdf.ps1'));
                $cmd = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($convScript) . 
                       ' -docxPath ' . escapeshellarg($normDocx) . 
                       ' -pdfPath ' . escapeshellarg($normPdf);
                @exec($cmd . ' 2>&1');
            }
            if (file_exists($cachePdf) && filesize($cachePdf) > 0) {
                $previewPdfPath = $cachePdf;
            }
        }

        $base64 = '';
        if (!empty($previewPdfPath) && file_exists($previewPdfPath)) {
            $base64 = base64_encode(file_get_contents($previewPdfPath));
        }

        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode([
            'success' => true,
            'is_pdf' => true, // Selalu true untuk canvas renderer (karena Word dikonversi 1:1 ke PDF beresolusi tinggi)
            'is_word' => $isWord,
            'is_uploaded' => $isUploaded,
            'ext' => $ext,
            'filename' => $filename,
            'size' => $fileSize,
            'base64' => $base64,
            'file_url' => $f3->get('BASE') . '/' . ltrim($proposal['file_proposal'], "/\\") . '?v=' . filemtime($filePath)
        ]);
        exit;
    }

    /**
     * Menyimpan hasil editing dokumen Word proposal secara real-time dari modal editor
     * Route: POST /order/@id/proposal/save-editor-content
     */
    public function saveProposalEditorContent($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);

        if (!$order) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Order Layanan tidak ditemukan.']);
            exit;
        }

        $userId = (int)$this->getUserId();
        $isPic = ($userId > 0 && ((int)($order['pic_proposal_id'] ?? 0) === $userId || (int)($order['pic_proposal_cadangan_id'] ?? 0) === $userId));
        $hasPicAssigned = (!empty($order['pic_proposal_id']) || !empty($order['pic_proposal_cadangan_id']));
        $isSuperadmin = $this->isSuperadmin();
        $isKetuaTimDivisi = $this->isKetuaTimForOrder($order);
        $userDivisi = $this->getDivisiTimKerja();
        $efektifLayananTimKerja = ($userDivisi !== '') ? $userDivisi : strtolower(trim((string)$this->getUserLayanan()));
        $isTimKerjaLayanan = ($this->isTimKerja() && ($efektifLayananTimKerja === strtolower((string)($order['jenis_layanan_opti'] ?? '')) || $efektifLayananTimKerja === 'semua'));

        if ($this->isTimMitra() && !$isSuperadmin) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Akses ditolak: Tim Mitra tidak berwenang mengedit isi dokumen proposal.']);
            exit;
        }

        if ($this->isTimKerja() && $hasPicAssigned && !$isPic && !$isSuperadmin) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Akses ditolak: Anda bukan PIC yang ditugaskan untuk proposal ini.']);
            exit;
        }

        if ($hasPicAssigned) {
            $canEdit = ($isKetuaTimDivisi || $isPic);
        } else {
            $canEdit = ($isKetuaTimDivisi || ($isTimKerjaLayanan && empty($order['pic_proposal_id'])));
        }

        if (!$canEdit) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk mengedit proposal ini.']);
            exit;
        }

        $proposal = $orderModel->getProposalRiset($id);
        $stPropEd = (string)($proposal['status_proposal'] ?? '');
        $stBiayaEd = (string)($order['status_proposal_biaya'] ?? '');
        $isRevisi = !in_array($stPropEd, ['diajukan', 'disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            && !in_array($stBiayaEd, ['menunggu_approval', 'siap_penawaran', 'disetujui'], true)
            && (
                !empty($proposal['catatan_revisi']) ||
                in_array($stPropEd, ['ditolak', 'revisi', 'minta_revisi'], true) ||
                $stBiayaEd === 'perlu_revisi' ||
                ($stBiayaEd === 'draft' && !empty($proposal['direvisi_at']))
            );
        $isKetuaTimDivisiEd = $this->isKetuaTimForOrder($order);
        if ($this->blockIfOrderTerminated($order, $f3, "/order/{$id}", true)) {
            return;
        }
        $proposalDisetujui = in_array($proposal['status_proposal'] ?? '', ['disetujui', 'disetujui_ketua', 'disetujui_pimpinan'], true)
            || in_array($order['status_proposal_biaya'] ?? '', ['siap_penawaran', 'disetujui'], true);
        $isProposalDiajukan = (!$isRevisi && ($proposal['status_proposal'] ?? '') === 'diajukan');
        if (($this->isOrderDealOrSelesai($order) || $proposalDisetujui || ($isProposalDiajukan && !$isKetuaTimDivisiEd)) && !$this->canEditSubmittedData(true, $id)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Akses ditolak: Proposal telah diajukan/disetujui atau order berstatus DEAL/Selesai dan terkunci. Hubungi Superadmin untuk membuka izin edit.']);
            exit;
        }
        if (empty($proposal) || empty($proposal['file_proposal'])) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Berkas proposal fisik belum tersedia untuk diedit.']);
            exit;
        }

        $baseDir = dirname(__DIR__, 2);
        $targetPath = $baseDir . '/' . ltrim($proposal['file_proposal'], "/\\");
        if (!file_exists($targetPath)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Berkas proposal fisik tidak ditemukan di server: ' . basename($targetPath)]);
            exit;
        }

        // Jika ekstensi target asli adalah .doc, ubah target path ke .docx dan perbarui record db
        $ext = strtolower(pathinfo($targetPath, PATHINFO_EXTENSION));
        if ($ext === 'doc') {
            $newTarget = preg_replace('/\.doc$/i', '.docx', $targetPath);
            $newRelPath = preg_replace('/\.doc$/i', '.docx', $proposal['file_proposal']);
            $targetPath = $newTarget;
            $this->db->exec(
                "UPDATE opti_proposal_riset SET file_proposal = ? WHERE order_id = ?",
                [1 => $newRelPath, 2 => $id]
            );
            $proposal['file_proposal'] = $newRelPath;
        }

        $rawHtml = $f3->get('POST.html');
        if (empty($rawHtml)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Konten dokumen kosong.']);
            exit;
        }

        // Bungkus HTML dengan styling standar dokumen Word
        $fullHtml = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' .
            'body { font-family: "Calibri", "Arial", sans-serif; font-size: 11pt; line-height: 1.35; color: #111827; }' .
            'p { margin-top: 0; margin-bottom: 8pt; }' .
            'h1 { font-size: 16pt; font-weight: bold; margin-top: 12pt; margin-bottom: 6pt; color: #1e293b; }' .
            'h2 { font-size: 13pt; font-weight: bold; margin-top: 10pt; margin-bottom: 4pt; color: #334155; }' .
            'h3 { font-size: 11.5pt; font-weight: bold; margin-top: 8pt; margin-bottom: 3pt; color: #475569; }' .
            'table { border-collapse: collapse; width: 100%; margin: 8pt 0; }' .
            'th, td { border: 1px solid #94a3b8; padding: 5pt 7pt; font-size: 10pt; vertical-align: top; }' .
            'th { background-color: #f1f5f9; font-weight: bold; }' .
            'ul, ol { margin-top: 0; margin-bottom: 8pt; padding-left: 20pt; }' .
            'li { margin-bottom: 3pt; }' .
            'img { max-width: 100%; height: auto; }' .
            '</style></head><body>' . $rawHtml . '</body></html>';

        $tempHtml = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proposal_edit_' . $id . '_' . time() . '.html';
        file_put_contents($tempHtml, $fullHtml);

        // Backup berkas lama
        $backupPath = $targetPath . '.bak';
        @copy($targetPath, $backupPath);

        // Eksekusi skrip helper PowerShell Word COM
        $helperScript = $baseDir . '/app/helpers/save_html_to_docx.ps1';
        $cmd = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($helperScript) . 
               ' -htmlPath ' . escapeshellarg($tempHtml) . 
               ' -docxPath ' . escapeshellarg($targetPath);

        $output = [];
        $returnVar = 0;
        exec($cmd . ' 2>&1', $output, $returnVar);

        @unlink($tempHtml);

        if ($returnVar === 0 && file_exists($targetPath)) {
            // Update timestamp & updater di database
            $this->db->exec(
                "UPDATE opti_proposal_riset SET updated_at = NOW(), updated_by = ? WHERE order_id = ?",
                [1 => $userId, 2 => $id]
            );

            // Log aktivitas menggunakan helper standar agar skema kolom sesuai
            $this->logActivity($id, 'proposal', 'edit_proposal_word', 'Menyunting dokumen proposal Word secara real-time di sistem');

            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message' => 'Dokumen proposal berhasil disimpan dan disinkronkan ke server!',
                'file_url' => $f3->get('BASE') . '/' . ltrim($proposal['file_proposal'], "/\\") . '?v=' . time(),
                'updated_at' => date('d M Y H:i:s')
            ]);
            exit;
        } else {
            if (file_exists($backupPath)) {
                @copy($backupPath, $targetPath);
            }
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Gagal mengonversi perubahan ke berkas Word: ' . implode(" ", $output)
            ]);
            exit;
        }
    }

    /**
     * Menampilkan format cetak surat pelayanan jasa (sijagur)
     * Route: GET /surat/@id
     */
    public function showSurat($f3, $params)
    {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $order = new OrderLayanan($this->db);
        $data = $order->getDetailSurat($id);

        if (!$data) {
            $this->setFlashError("Order #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $f3->set('order', $data);
        $f3->set('BASE', $f3->get('BASE'));

        // Audit Tahap 2: Formulir Permintaan Pelayanan Jasa dibuka/dibaca
        $currentUserId = (int)$this->getUserId();
        $currentUserNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Petugas');
        if ($currentUserId > 0) {
            $divisiKetua = (($data['jenis_layanan_opti'] ?? '') === 'lingkungan') ? 'Ketua Tim Lingkungan' : 'Ketua Tim Selulosa';
            StageAudit::recordDibaca($this->db, $id, 2, $currentUserId, $currentUserNama, $divisiKetua);
        }

        $this->render(
            'order/surat.html',
            'Surat Permintaan Pelayanan Jasa #' . ($data['nomor_order'] ?? $id),
            'order'
        );
    }

    /**
     * Kontrol Super Admin: Buka / Kunci Izin Perubahan Data (Unlock Per-Order)
     * POST /order/@id/toggle-unlock
     */
    public function toggleUnlockOrder($f3, $params)
    {
        $this->requireAuth();
        
        // Hanya Super Admin yang berwenang membuka / mengunci gembok edit per-order
        if (!$this->isSuperadmin()) {
            if ($f3->get('AJAX')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => 'Hanya Super Admin yang berwenang mengatur izin perubahan data per-order.']);
                exit;
            }
            $this->setFlashError('Hanya Super Admin yang berwenang mengatur izin perubahan data per-order.');
            $f3->reroute('/order');
            return;
        }

        $id = (int)($params['id'] ?? 0);
        $orderModel = new OrderLayanan($this->db);
        $orderData = $orderModel->getDetail($id);

        if (!$orderData) {
            if ($f3->get('AJAX')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => "Order #{$id} tidak ditemukan."]);
                exit;
            }
            $this->setFlashError("Order #{$id} tidak ditemukan.");
            $f3->reroute('/order');
            return;
        }

        $userId = (int)$this->getUserId();
        $reason = trim($f3->get('POST.reason') ?? '');
        $durationDays = (int)($f3->get('POST.duration_days') ?? 3);
        if ($durationDays < 1) $durationDays = 3;

        try {
            $result = $orderModel->toggleUnlockEdit($id, $userId, $reason, $durationDays);
            $actionLabel = $result['action_label']; // 'dibuka' atau 'dikunci'
            $isUnlocked = ($result['is_unlocked_edit'] === 1);

            // Catat ke log aktivitas audit
            $this->logActivity(
                'order',
                $id,
                $isUnlocked ? 'unlock_edit' : 'lock_edit',
                "Super Admin {$actionLabel} gembok izin edit data untuk Order #" . ($orderData['nomor_order'] ?: $id) . ($isUnlocked ? " selama {$durationDays} hari (" . ($durationDays * 24) . " jam)" : "") . ". Alasan: " . ($result['unlocked_reason'] ?: '-')
            );

            // Audit activity log
            try {
                $userNama = $_SESSION['nama_lengkap'] ?? ($_SESSION['nama_user'] ?? 'Super Admin');
                $dbLog = $this->db;
                $dbLog->exec(
                    "INSERT INTO opti_activity_log (entity_type, entity_id, action, note, user_id, user_name, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
                    [
                        1 => 'order',
                        2 => $id,
                        3 => $isUnlocked ? 'unlock_edit' : 'lock_edit',
                        4 => "Super Admin {$actionLabel} gembok izin edit per-order" . ($isUnlocked ? " [Durasi: {$durationDays} hari / " . ($durationDays * 24) . " jam]" : "") . ". " . ($result['unlocked_reason'] ? "Alasan: {$result['unlocked_reason']}" : ''),
                        5 => $userId,
                        6 => $userNama
                    ]
                );
            } catch (\Exception $eAudit) {}

            $nomorDisplay = $orderData['nomor_order'] ?: ($orderData['nomor_permintaan'] ?: "#{$id}");
            $totalJam = ($result['unlocked_days'] ?? 3) * 24;
            $tglSampai = !empty($result['unlocked_until']) ? date('d/m/Y H:i', strtotime($result['unlocked_until'])) : '-';
            $msg = $isUnlocked 
                ? "Gembok izin edit data Order {$nomorDisplay} dibuka selama {$result['unlocked_days']} hari ({$totalJam} jam) hingga {$tglSampai}. Sistem akan otomatis mengunci kembali jika waktu habis."
                : "Gembok izin edit data Order {$nomorDisplay} berhasil dikunci kembali demi integritas audit data.";

            if ($f3->get('AJAX')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => true,
                    'message' => $msg,
                    'is_unlocked_edit' => $isUnlocked,
                    'unlocked_reason' => $result['unlocked_reason'],
                    'unlocked_until' => $result['unlocked_until'],
                    'unlocked_days' => $result['unlocked_days'],
                    'order_id' => $id,
                    'nomor_order' => $nomorDisplay
                ]);
                exit;
            }

            $this->setFlashSuccess($msg);
            $ref = $f3->get('SERVER.HTTP_REFERER');
            if (!empty($ref) && strpos($ref, '/order') !== false) {
                $f3->reroute($ref);
            } else {
                $f3->reroute('/order/' . $id);
            }
        } catch (\Exception $e) {
            if ($f3->get('AJAX')) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => 'Gagal mengubah status gembok order: ' . $e->getMessage()]);
                exit;
            }
            $this->setFlashError('Gagal mengubah status gembok order: ' . $e->getMessage());
            $f3->reroute('/order/' . $id);
        }
    }
    public function hapusDrafPembayaran($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $payId = (int)($params['pay_id'] ?? 0);
        $role = $this->getUserRole();
        if (!$this->isSuperadmin() && !$this->isKeuangan() && $role !== 'keuangan') {
            $this->setFlashError('Akses Ditolak.');
            $f3->reroute("/order/{$id}?tahap=6");
            return;
        }
        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        $statusOrd = strtolower(trim((string)($order['status'] ?? '')));
        $statusKeu = strtolower(trim((string)($order['status_keuangan'] ?? '')));
        if (($statusOrd === 'selesai' || $statusKeu === 'lunas' || $orderModel->isTahapSpmReached($id)) && !$this->canEditSubmittedData(true, $id)) {
            $this->setFlashError('Draf pembayaran tidak dapat dihapus karena order sudah lunas, memasuki tahap SPM, atau selesai.');
            $f3->reroute("/order/{$id}?tahap=6");
            return;
        }
        $this->db->exec("DELETE FROM opti_pembayaran WHERE id = ? AND order_id = ? AND status_verifikasi = 'menunggu'", [$payId, $id]);
        $this->logActivity($id, 'pembayaran', 'hapus_draf_kesanggupan', "Menghapus draf surat kesanggupan bayar ID #{$payId}");
        $this->setFlashSuccess('Draf kesanggupan bayar berhasil dihapus.');
        $f3->reroute("/order/{$id}?tahap=6");
    }

    /**
     * Ubah Judul Kegiatan Order (selama order belum selesai / ditolak / batal)
     * Hanya Superadmin dan Ketua Tim OPTI divisi terkait (Selulosa / Lingkungan)
     * Route: POST /order/@id/update-judul
     */
    public function updateJudulKegiatan($f3, $params) {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $tahap = trim((string)($f3->get('POST.tahap_aktif') ?? ''));
        $redirectUrl = "/order/{$id}" . ($tahap !== '' ? "?tahap=" . urlencode($tahap) : "");

        $orderModel = new OrderLayanan($this->db);
        $order = $orderModel->getDetail($id);
        if (!$order) {
            $this->setFlashError('Order tidak ditemukan.');
            $f3->reroute('/order');
            return;
        }

        if ($this->blockIfOrderTerminated($order, $f3, $redirectUrl)) {
            return;
        }

        if (strtolower(trim((string)($order['status'] ?? ''))) === 'selesai') {
            $this->setFlashError('Judul kegiatan tidak dapat diubah karena order sudah berstatus Selesai.');
            $f3->reroute($redirectUrl);
            return;
        }

        if (!$this->isSuperadmin() && !$this->isKetuaTimForOrder($order)) {
            $this->setFlashError('Akses Ditolak: Hanya Superadmin atau Ketua Tim OPTI divisi terkait yang dapat mengubah judul kegiatan.');
            $f3->reroute($redirectUrl);
            return;
        }

        $judulBaru = trim((string)($f3->get('POST.judul_kegiatan') ?? ''));
        $judulBaru = preg_replace('/\s+/', ' ', $judulBaru);
        if ($judulBaru === '') {
            $this->setFlashError('Judul kegiatan tidak boleh kosong.');
            $f3->reroute($redirectUrl);
            return;
        }
        if (mb_strlen($judulBaru) > 200) {
            $judulBaru = mb_substr($judulBaru, 0, 200);
        }

        $judulLama = trim((string)($order['judul_kegiatan'] ?? ''));
        if ($judulBaru === $judulLama) {
            $this->setFlashSuccess('Tidak ada perubahan pada judul kegiatan.');
            $f3->reroute($redirectUrl);
            return;
        }

        try {
            $this->db->exec(
                "UPDATE order_layanan SET judul_kegiatan = ? WHERE id = ?",
                [1 => $judulBaru, 2 => $id]
            );

            $this->logActivity(
                $id,
                'order',
                'ubah_judul',
                "Mengubah judul kegiatan dari \"{$judulLama}\" menjadi \"{$judulBaru}\""
            );

            $this->setFlashSuccess('Judul kegiatan berhasil diperbarui.');
        } catch (\Exception $e) {
            $this->setFlashError('Gagal memperbarui judul kegiatan: ' . $e->getMessage());
        }

        $f3->reroute($redirectUrl);
    }

}