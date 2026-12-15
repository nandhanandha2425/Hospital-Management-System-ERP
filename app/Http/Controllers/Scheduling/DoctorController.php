<?php

namespace App\Http\Controllers\Scheduling;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Policies\AppointmentPolicy;
use App\Services\Rbac\BranchContext;
use App\Services\Scheduling\DoctorDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** GET /doctors: active doctors in the user's branches (a doctor sees only themself). */
class DoctorController extends Controller
{
    public function index(Request $request, BranchContext $branches, DoctorDirectory $directory): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);

        $user = $request->user();
        $doctors = $directory->list($branches->branchIds($user));

        if (AppointmentPolicy::seesOwnOnly($user)) {
            $doctors = $doctors->where('id', $user->id);
        }

        return response()->json([
            'data' => $doctors->map(fn ($doctor) => DoctorDirectory::option($doctor))->values(),
        ]);
    }
}
