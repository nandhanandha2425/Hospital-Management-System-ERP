<?php

namespace App\Http\Controllers\Lab;

use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Services\Dashboard\DashboardStats;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LabWorklistController
{
    public function dashboard(DashboardStats $stats): Response
    {
        return Inertia::render('dashboards/Lab', ['stats' => $stats->lab()]);
    }

    public function index(Request $request): Response
    {
        $technician = $request->user()->hasRole('lab_technician');
        $patientColumns = 'id,uhid,dob,age_years_approx,gender'.($technician ? '' : ',name');
        $items = LabOrderItem::query()->whereIn('status', ['ordered', 'collected', 'received', 'entered'])
            ->with(['order:id,priority,patient_id', 'order.patient:'.$patientColumns])
            ->orderByDesc(LabOrder::select('priority')->whereColumn('id', 'lab_order_items.lab_order_id'))
            ->orderBy('id')->get()->map(function ($item) use ($technician) {
                $patient = $item->order->patient;

                return [
                    'id' => $item->id,
                    'test' => $item->test_name,
                    'specimen' => $item->specimen,
                    'status' => $item->status->value,
                    'priority' => $item->order->priority->value,
                    'accession_no' => $item->accession_no,
                    'uhid' => $patient->uhid,
                    'age' => $patient->dob?->age ?? $patient->age_years_approx,
                    'sex' => $patient->gender->value,
                    ...($technician ? [] : ['name' => $patient->name]),
                ];
            })->groupBy('status');

        return Inertia::render('hms/lab/Worklist', [
            'groups' => $items,
            'canCollect' => $request->user()->can('lab.samples.collect'),
            'canReceive' => $request->user()->can('lab.samples.receive'),
        ]);
    }
}
