<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Dashboard\DashboardStats;
use Inertia\Inertia;
use Inertia\Response;

/** The billing role's home (`dashboard.billing`). */
class InvoiceDashboardController extends Controller
{
    public function __invoke(DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Billing', ['stats' => $stats->billing()]);
    }
}
