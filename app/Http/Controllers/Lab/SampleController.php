<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\SampleReasonRequest;
use App\Models\LabOrderItem;
use App\Services\Lab\SampleService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SampleController
{
    public function __construct(private readonly SampleService $samples) {}

    public function collect(Request $request, LabOrderItem $item): Response
    {
        $this->samples->collect($request->user(), $item);

        return response()->noContent();
    }

    public function receive(Request $request, LabOrderItem $item): Response
    {
        $this->samples->receive($request->user(), $item);

        return response()->noContent();
    }

    public function reject(SampleReasonRequest $request, LabOrderItem $item): Response
    {
        $this->samples->reject($request->user(), $item, $request->validated('reason'));

        return response()->noContent();
    }
}
