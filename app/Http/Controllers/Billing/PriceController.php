<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\PriceUpdateRequest;
use App\Services\Billing\PriceListService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Price list of the acting branch (admin only: `billing.prices.manage`). */
class PriceController extends Controller
{
    public function __construct(private readonly PriceListService $prices) {}

    public function index(Request $request): Response
    {
        return Inertia::render('hms/billing/PriceList', [
            ...$this->prices->overview($request->user()),
            'notice' => $request->session()->get('status'),
        ]);
    }

    public function update(PriceUpdateRequest $request): RedirectResponse
    {
        $this->prices->upsert($request->user(), $request->priceData());

        return back()->with('status', 'Price saved.');
    }
}
