<?php

use App\Models\Policy;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * COAlyst handed to the sales team through the system they already log in to.
 * Fixtures come from tests/Support/lab.php.
 */

test('sales can open the page and the program itself', function () {
    $sales = batchUser('sales');

    $this->actingAs($sales)->get('/tools/coalyst')->assertOk();

    $response = $this->actingAs($sales)->get('/tools/coalyst/app');

    $response->assertOk();
    $response->assertHeader('content-type', 'text/html; charset=utf-8');
    expect($response->getContent())->toContain('COAlyst');
});

test('the program is one self-contained file, not a page of links', function () {
    $html = $this->actingAs(batchUser('sales'))->get('/tools/coalyst/app')->getContent();

    // Nothing fetched from anywhere: this is why it can be served from here
    // and still work with no internet.
    expect($html)->not->toMatch('/<script[^>]+src="https?:/');
    expect($html)->not->toMatch('/<link[^>]+href="https?:/');
    expect(strlen($html))->toBeGreaterThan(200000);
});

test('both installers download', function () {
    $sales = batchUser('sales');

    foreach (['windows' => '.exe', 'mac' => '.zip', 'readme' => '.txt'] as $which => $extension) {
        $response = $this->actingAs($sales)->get("/tools/coalyst/download/{$which}");

        $response->assertOk();
        expect($response->headers->get('content-disposition'))->toContain($extension);
    }
});

test('an unknown download is refused rather than guessed at', function () {
    $this->actingAs(batchUser('sales'))
        ->get('/tools/coalyst/download/something-else')
        ->assertSessionHasErrors('which');
});

test('a download cannot be talked into reading another file', function () {
    // The name is matched against a fixed list, so a path never reaches disk.
    $this->actingAs(batchUser('sales'))
        ->get('/tools/coalyst/download/'.urlencode('../../../.env'))
        ->assertStatus(404);
});

test('it is behind the login, not sitting in the open', function () {
    $this->get('/tools/coalyst')->assertRedirect();
    $this->get('/tools/coalyst/app')->assertRedirect();
    $this->get('/tools/coalyst/download/windows')->assertRedirect();
});

test('design has no reason for it and does not get it', function () {
    $design = batchUser('design');

    $this->actingAs($design)->get('/tools/coalyst')->assertForbidden();
    $this->actingAs($design)->get('/tools/coalyst/app')->assertForbidden();
});

test('it was given to sales, as asked, and not quietly to everybody', function () {
    $keys = Policy::defaultPermissionKeys();

    expect($keys)->toContain('coalyst.use');

    expect(Policy::legacyRolePermissions()[Role::SALES])->toContain('coalyst.use');
    expect(Policy::legacyRolePermissions()[Role::ADMIN])->toContain('coalyst.use');

    foreach ([Role::LAB, Role::FACTORY, Role::DESIGN, Role::ACCOUNTANT] as $role) {
        expect(Policy::legacyRolePermissions()[$role])->not->toContain('coalyst.use');
    }
});
