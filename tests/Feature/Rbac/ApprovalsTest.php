<?php

use App\Models\User;
use App\Services\Rbac\Approvals;

it('never lets a senior lab tech approve a result they entered', function () {
    $senior = User::factory()->withRoles('lab_technician', 'senior_lab_technician')->create();
    $other = User::factory()->withRoles('lab_technician')->create();

    expect(Approvals::canApproveLabResult($senior, $senior->id))->toBeFalse()
        ->and(Approvals::canApproveLabResult($senior, $other->id))->toBeTrue();
});

it('requires lab.results.approve to approve a lab result', function () {
    $tech = User::factory()->withRoles('lab_technician')->create();
    $doctor = User::factory()->withRoles('doctor')->create();
    $enteredBy = User::factory()->create();

    expect(Approvals::canApproveLabResult($tech, $enteredBy->id))->toBeFalse()
        ->and(Approvals::canApproveLabResult($doctor, $enteredBy->id))->toBeFalse()
        ->and(Approvals::canApproveLabResult(null, $enteredBy->id))->toBeFalse();
});

it('fails closed when the result author is unknown', function () {
    $senior = User::factory()->withRoles('lab_technician', 'senior_lab_technician')->create();

    expect(Approvals::canApproveLabResult($senior, null))->toBeFalse();
});

it('never lets the requester approve their own refund', function () {
    $admin = User::factory()->withRoles('admin')->create();
    $billing = User::factory()->withRoles('billing')->create();

    expect(Approvals::canApproveRefund($admin, $admin->id))->toBeFalse()
        ->and(Approvals::canApproveRefund($admin, $billing->id))->toBeTrue()
        ->and(Approvals::canApproveRefund($admin, null))->toBeFalse();
});

it('requires billing.refunds.approve to approve a refund', function () {
    $billing = User::factory()->withRoles('billing')->create();
    $requester = User::factory()->withRoles('billing')->create();

    expect(Approvals::canApproveRefund($billing, $requester->id))->toBeFalse();
});

it('denies approvals to a deactivated approver', function () {
    $admin = User::factory()->withRoles('admin')->inactive()->create();
    $requester = User::factory()->withRoles('billing')->create();

    expect(Approvals::canApproveRefund($admin, $requester->id))->toBeFalse();
});
