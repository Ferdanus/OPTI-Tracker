<?php
    /**
     * Dashboard & Daftar semua PO dengan multi-filter
     * Route: GET /po
     */
class DashboardController extends Controller
{
    public function index($f3)
    {
        $this->requireAuth();
        if (!$this->isAdminOrder() && !$this->isTimMitra() && !$this->isSuperadmin()) {
            $f3->reroute('/dashboard');
            return;
        }

        $f3->reroute('/order');
    }

    /**
     * Route: GET /admin-order
     */
    public function adminOrder($f3)
    {
        $this->index($f3);
    }
}