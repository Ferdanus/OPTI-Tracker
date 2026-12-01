<?php

class NotificationController extends Controller
{
    /**
     * GET /notifikasi/unread
     * Mengembalikan data JSON notifikasi belum dibaca untuk polling / dynamic bubble UI
     */
    public function getUnread($f3)
    {
        $this->requireAuth();
        $userId  = (int)($this->getUserId() ?? 0);
        $role    = $this->getUserRole();
        $layanan = $this->getUserLayanan();

        $unreadCount = NotificationService::getUnreadCount($this->db, $userId, $role, $layanan);
        $items = NotificationService::getUserNotifications($this->db, $userId, $role, $layanan, 50, '', true);
        $recent = $items;

        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'count'   => $unreadCount,
            'items'   => $items,
            'recent'  => $recent
        ]);
        exit;
    }

    /**
     * POST /notifikasi/mark-read/@id
     * Menandai 1 notifikasi telah dibaca
     */
    public function markRead($f3, $params)
    {
        $this->requireAuth();
        $notifId = (int)($params['id'] ?? 0);
        $userId  = (int)($this->getUserId() ?? 0);
        if ($notifId > 0) {
            NotificationService::markAsRead($this->db, $notifId, $userId);
        }

        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }

    /**
     * GET /cron/wa-queue
     * Memproses antrean notifikasi WA secara bertahap (aman dipanggil Task Scheduler / Cron)
     */
    public function processWaQueue($f3)
    {
        $isCli = (PHP_SAPI === 'cli');
        $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $isLocal = in_array($remoteAddr, ['127.0.0.1', '::1'], true);
        $expectedToken = trim((string)($f3->get('cron_secret') ?? ''));
        $givenToken = trim((string)($f3->get('GET.token') ?? ($_SERVER['HTTP_X_CRON_TOKEN'] ?? '')));
        $hasValidToken = ($expectedToken !== '' && $givenToken !== '' && hash_equals($expectedToken, $givenToken));

        if (!$isCli && !$isLocal && !$hasValidToken && !$this->isSuperadmin()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Akses ditolak: endpoint cron WA hanya untuk localhost/CLI/Superadmin atau token cron valid.']);
            exit;
        }

        $result = WhatsAppService::processWaQueue($this->db, 10, 30);
        header('Content-Type: application/json');
        echo json_encode(['success' => true] + $result);
        exit;
    }

    /**
     * POST /notifikasi/mark-all-read
     * Menandai seluruh notifikasi user saat ini telah dibaca
     */
    public function markAllRead($f3)
    {
        $this->requireAuth();
        $userId  = (int)($this->getUserId() ?? 0);
        $role    = $this->getUserRole();
        $layanan = $this->getUserLayanan();

        NotificationService::markAllAsRead($this->db, $userId, $role, $layanan);

        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }

    /**
     * GET /notifikasi
     * Halaman lengkap daftar riwayat notifikasi
     */
    public function index($f3)
    {
        $this->requireAuth();
        $userId  = (int)($this->getUserId() ?? 0);
        $role    = $this->getUserRole();
        $layanan = $this->getUserLayanan();

        $q = trim($f3->get('GET.q') ?? '');
        $allNotif = NotificationService::getUserNotifications($this->db, $userId, $role, $layanan, 500, $q);
        $f3->set('daftar_notifikasi_semua', $allNotif);
        $f3->set('search_query', $q);

        $this->render('notifikasi/index.html', 'Pusat Pemberitahuan & Notifikasi', 'dashboard');
    }
}