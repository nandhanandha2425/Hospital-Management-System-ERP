<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use App\Policies\BasePolicy;
use App\Services\Rbac\BranchScopeViolation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\BranchOwnedRecord;

beforeEach(function () {
    BranchOwnedRecord::createTable();

    $this->branchA = Branch::query()->create(['name' => 'Branch A', 'code' => 'BRA']);
    $this->branchB = Branch::query()->create(['name' => 'Branch B', 'code' => 'BRB']);

    $this->recordA = BranchOwnedRecord::query()->create(['label' => 'a', 'branch_id' => $this->branchA->id]);
    $this->recordB = BranchOwnedRecord::query()->create(['label' => 'b', 'branch_id' => $this->branchB->id]);

    $this->userA = User::factory()->withRoles('doctor')->inBranch($this->branchA)->create();

    Route::middleware(['web', 'auth', 'can:patients.view'])
        ->get('/_test/records/{record}', fn (BranchOwnedRecord $record) => response()->json(['id' => $record->id]));
    Route::middleware(['web', 'auth'])
        ->post('/_test/records', fn () => response()->json(BranchOwnedRecord::query()->create(['label' => 'x'])));
});

it('lists only rows from the user\'s branches', function () {
    $this->actingAs($this->userA);

    expect(BranchOwnedRecord::query()->pluck('id')->all())->toBe([$this->recordA->id])
        ->and(BranchOwnedRecord::query()->find($this->recordB->id))->toBeNull();
});

it('returns 404, not 403, for another branch\'s row requested by ID', function () {
    $this->actingAs($this->userA)->getJson("/_test/records/{$this->recordA->id}")->assertOk();
    $this->actingAs($this->userA)->getJson("/_test/records/{$this->recordB->id}")->assertNotFound();
});

it('lets a multi-branch user see both branches', function () {
    $this->userA->branches()->attach($this->branchB);
    $this->actingAs($this->userA->fresh());

    expect(BranchOwnedRecord::query()->count())->toBe(2);
});

it('hides rows of a deactivated branch', function () {
    $this->branchA->update(['is_active' => false]);
    $this->actingAs($this->userA->fresh());

    expect(BranchOwnedRecord::query()->count())->toBe(0);
});

it('shows nothing to a user with no branch', function () {
    $this->actingAs(User::factory()->withRoles('doctor')->create());

    expect(BranchOwnedRecord::query()->count())->toBe(0);
});

it('sets branch_id on create from the acting branch', function () {
    $this->actingAs($this->userA);

    $record = BranchOwnedRecord::query()->create(['label' => 'new']);

    expect($record->branch_id)->toBe($this->branchA->id);
});

it('uses the session-selected branch when the user belongs to it', function () {
    $this->userA->branches()->attach($this->branchB);

    $this->actingAs($this->userA->fresh())
        ->withSession(['branch_id' => $this->branchB->id])
        ->postJson('/_test/records')
        ->assertJson(['branch_id' => $this->branchB->id]);
});

it('ignores a session branch the user does not belong to', function () {
    $this->actingAs($this->userA)
        ->withSession(['branch_id' => $this->branchB->id])
        ->postJson('/_test/records')
        ->assertJson(['branch_id' => $this->branchA->id]);
});

it('refuses to write into another branch', function () {
    $this->actingAs($this->userA);

    BranchOwnedRecord::query()->create(['label' => 'x', 'branch_id' => $this->branchB->id]);
})->throws(BranchScopeViolation::class);

it('refuses to move a row into another branch', function () {
    $this->actingAs($this->userA);

    $this->recordA->update(['branch_id' => $this->branchB->id]);
})->throws(BranchScopeViolation::class);

it('refuses to create a row when the user has no branch', function () {
    $this->actingAs(User::factory()->withRoles('doctor')->create());

    BranchOwnedRecord::query()->create(['label' => 'x']);
})->throws(BranchScopeViolation::class);

it('checks the record branch in Gates and in BasePolicy', function () {
    $policy = new class extends BasePolicy
    {
        public function view(User $user, BranchOwnedRecord $record): bool
        {
            return $this->allows($user, 'patients.view', $record);
        }
    };

    expect(Gate::forUser($this->userA)->allows('patients.view', $this->recordA))->toBeTrue()
        ->and(Gate::forUser($this->userA)->allows('patients.view', $this->recordB))->toBeFalse()
        ->and($policy->view($this->userA, $this->recordA))->toBeTrue()
        ->and($policy->view($this->userA, $this->recordB))->toBeFalse();

    $nurse = User::factory()->withRoles('lab_technician')->inBranch($this->branchA)->create();
    expect($policy->view($nurse, $this->recordA))->toBeTrue();

    $noRole = User::factory()->inBranch($this->branchA)->create();
    expect($policy->view($noRole, $this->recordA))->toBeFalse();
});

it('records the acting branch on audit entries', function () {
    $this->actingAs($this->userA);

    expect(audit('patient.viewed', $this->recordA)->branch_id)->toBe($this->branchA->id)
        ->and(AuditLog::query()->sole()->branch_id)->toBe($this->branchA->id);
});
