<?php

use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inpatient\InpatientFixtures;

uses(InpatientFixtures::class);

beforeEach(function () {
    $this->setUpInpatient();
    $this->withoutVite();
});

it('shows staff a readable page with a way back when a role is refused', function () {
    $this->actingAs($this->staff('receptionist'))
        ->get(route('reports.index'))
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('ErrorPage')->where('status', 403));
});

it('shows the same page for an unknown address, without signing anyone in', function () {
    $this->get('/this-page-does-not-exist')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('ErrorPage')->where('status', 404));
});

it('keeps plain JSON errors as JSON', function () {
    $this->actingAs($this->staff('receptionist'))
        ->getJson(route('reports.index'))
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});

it('never puts patient or record details on the error page', function () {
    $response = $this->actingAs($this->staff('receptionist'))->get(route('reports.index'));

    expect($response->getContent())->not->toContain('Meera')->not->toContain('UHID');
});
