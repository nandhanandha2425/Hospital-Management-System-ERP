<?php

namespace App\Http\Controllers\Pharmacy;

use App\Services\Dashboard\DashboardStats;
use Inertia\Inertia;
use Inertia\Response;

class StockDashboardController
{
    public function __invoke(DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Pharmacy', ['stats' => $stats->pharmacy()]);
    }
}
