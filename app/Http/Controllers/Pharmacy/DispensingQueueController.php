<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Services\Pharmacy\DispensePages;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DispensingQueueController extends Controller
{
    public function index(Request $request, DispensePages $pages): Response
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:30']]);

        return Inertia::render('hms/pharmacy/DispenseQueue', [
            'prescriptions' => $pages->queue($data['q'] ?? null),
            'search' => $data['q'] ?? '',
            'queueDays' => DispensePages::QUEUE_DAYS,
        ]);
    }
}
