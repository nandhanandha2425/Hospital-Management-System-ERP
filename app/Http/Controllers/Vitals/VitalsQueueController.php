<?php

namespace App\Http\Controllers\Vitals;

use App\Http\Controllers\Controller;
use App\Models\Vital;
use App\Services\Vitals\VitalsQueue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class VitalsQueueController extends Controller
{
    public function index(Request $request, VitalsQueue $queue): Response
    {
        Gate::authorize('viewAny', Vital::class);

        return Inertia::render('hms/nurse/VitalsQueue', [
            'generated_at' => now()->toIso8601String(),
            'queue' => $queue->entriesFor($request->user()),
            'endpoints' => [
                'save_vitals' => '/encounters/{encounter}/vitals',
                'update_vitals' => '/vitals/{vital}',
            ],
            'breadcrumbs' => [['title' => 'Vitals queue', 'href' => '#']],
        ]);
    }
}
