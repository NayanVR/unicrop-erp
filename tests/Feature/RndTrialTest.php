<?php

use App\Models\Bom;
use App\Models\InventoryTransaction;
use App\Models\RndTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * R&D. Fixtures come from tests/Support/lab.php — same company, same
 * material helper.
 */

function openTrial(array $attributes = [], $user = null): RndTrial
{
    $user ??= batchUser('admin');

    test()->actingAs($user)->post('/rnd/trials', array_merge([
        'title'      => 'Humic with lower assay input',
        'objective'  => 'See whether 60% technical can hold the finished spec.',
        'batch_size' => 10,
        'batch_unit' => 'kg',
    ], $attributes));

    return RndTrial::withoutGlobalScopes()->latest('id')->first();
}

/** @param array<int, array{0: int|null, 1: float}> $lines material id and quantity */
function setRecipe(RndTrial $trial, array $lines, $user = null): RndTrial
{
    $user ??= batchUser('admin');

    test()->actingAs($user)->post("/rnd/trials/{$trial->id}/items", [
        'items' => collect($lines)->map(fn ($line) => [
            'raw_material_id' => $line[0],
            'material_name'   => $line[0] ? null : 'Something off the shelf',
            'quantity'        => $line[1],
        ])->all(),
    ]);

    return $trial->fresh()->load('items');
}

test('a trial is numbered, and the next one follows it', function () {
    $user = batchUser('admin');

    $first = openTrial([], $user);
    $second = openTrial(['title' => 'Another go'], $user);

    expect($first->trial_number)->toBe('RND-'.now()->format('ym').'-001');
    expect($second->trial_number)->toBe('RND-'.now()->format('ym').'-002');
    expect($first->status)->toBe('planned');
    expect($first->owner_id)->toBe($user->id);
});

test('the recipe is costed at what the material costs today', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['cost_per_unit' => 120, 'unit' => 'kg']);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 2.5]], $user);

    $line = $trial->items->first();

    expect($line->material_name)->toBe('Folic Acid');
    expect((float) $line->rate)->toBe(120.0);
    expect((float) $line->amount)->toBe(300.0);
    expect($trial->materialCost())->toBe(300.0);
});

test('a later change in cost does not rewrite what the trial cost', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['cost_per_unit' => 120]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 2]], $user);

    $material->update(['cost_per_unit' => 400]);

    expect($trial->fresh()->materialCost())->toBe(240.0);
});

test('saving the recipe again replaces it rather than piling up', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();

    $trial = setRecipe(openTrial([], $user), [[$material->id, 2]], $user);
    $trial = setRecipe($trial, [[$material->id, 5]], $user);

    expect($trial->items)->toHaveCount(1);
    expect((float) $trial->items->first()->quantity)->toBe(5.0);
});

test('running a trial takes the material out of the store', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['stock_qty' => 100, 'cost_per_unit' => 50]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 7]], $user);

    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume")->assertRedirect();

    expect((float) $material->fresh()->stock_qty)->toBe(93.0);

    $movement = InventoryTransaction::withoutGlobalScopes()->latest('id')->first();

    expect($movement->type)->toBe('issue');
    expect((float) $movement->qty)->toBe(7.0);
    expect($movement->reference)->toContain($trial->trial_number);

    $trial->refresh();
    expect($trial->stock_consumed)->toBeTrue();
    expect($trial->status)->toBe('running');
});

test('a trial cannot be charged to stock twice', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['stock_qty' => 100]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 7]], $user);

    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume");
    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume")->assertSessionHas('error');

    // Charged twice, the experiment would look dearer than it was and the
    // store fuller than it is.
    expect((float) $material->fresh()->stock_qty)->toBe(93.0);
});

test('short stock is said out loud but does not stop the trial', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['stock_qty' => 2]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 7]], $user);

    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume")->assertRedirect();

    expect(session('error'))->toContain('did not hold enough');
    expect($trial->fresh()->stock_consumed)->toBeTrue();
});

test('the recipe is frozen once it has been charged to stock', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['stock_qty' => 100]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 7]], $user);
    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume");

    $this->actingAs($user)
        ->post("/rnd/trials/{$trial->id}/items", ['items' => []])
        ->assertSessionHas('error');

    expect($trial->fresh()->items)->toHaveCount(1);
});

test('a trial already charged to stock is not deleted', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['stock_qty' => 100]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 7]], $user);
    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume");

    $this->actingAs($user)->delete("/rnd/trials/{$trial->id}")->assertSessionHas('error');

    expect(RndTrial::withoutGlobalScopes()->count())->toBe(1);
});

test('a trial that has not been run can be removed', function () {
    $user = batchUser('admin');
    $trial = openTrial([], $user);

    $this->actingAs($user)->delete("/rnd/trials/{$trial->id}")->assertSessionHas('success');

    expect(RndTrial::withoutGlobalScopes()->count())->toBe(0);
});

test('a line typed in by hand is kept but takes nothing out of stock', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $material->update(['stock_qty' => 100]);

    $trial = setRecipe(openTrial([], $user), [[$material->id, 3], [null, 1]], $user);

    expect($trial->items)->toHaveCount(2);

    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/consume");

    expect((float) $material->fresh()->stock_qty)->toBe(97.0);
    expect(InventoryTransaction::withoutGlobalScopes()->count())->toBe(1);
});

test('a trial that worked becomes a bill of materials', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();

    $trial = setRecipe(openTrial([], $user), [[$material->id, 4]], $user);

    $this->actingAs($user)->patch("/rnd/trials/{$trial->id}", [
        'title'      => $trial->title,
        'outcome'    => 'succeeded',
        'conclusion' => 'Held the spec at 60% input.',
    ]);

    $this->actingAs($user)
        ->post("/rnd/trials/{$trial->id}/promote", ['name' => 'Humic Economy 12%'])
        ->assertRedirect()
        ->assertSessionHas('success');

    $bom = Bom::withoutGlobalScopes()->with('items')->first();

    expect($bom->name)->toBe('Humic Economy 12%');
    expect((float) $bom->batch_size)->toBe(10.0);
    expect($bom->items)->toHaveCount(1);
    expect((float) $bom->items->first()->qty_per_batch)->toBe(4.0);
    expect($bom->notes)->toContain($trial->trial_number);

    expect($trial->fresh()->promoted_bom_id)->toBe($bom->id);
    expect($trial->fresh()->isPromoted())->toBeTrue();
});

test('a trial that has not succeeded is not promoted', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $trial = setRecipe(openTrial([], $user), [[$material->id, 4]], $user);

    // A bill of materials tells the factory to make something.
    $this->actingAs($user)
        ->post("/rnd/trials/{$trial->id}/promote")
        ->assertSessionHas('error');

    expect(Bom::withoutGlobalScopes()->count())->toBe(0);
    expect(session('error'))->toContain('succeeded');
});

test('a failed trial stays on file with its reason', function () {
    $user = batchUser('admin');
    $trial = openTrial([], $user);

    $this->actingAs($user)->patch("/rnd/trials/{$trial->id}", [
        'title'      => $trial->title,
        'status'     => 'completed',
        'outcome'    => 'failed',
        'conclusion' => 'Settled out below 15°C. Not worth repeating.',
    ])->assertRedirect();

    $trial->refresh();

    expect($trial->outcome)->toBe('failed');
    expect($trial->status)->toBe('completed');
    expect($trial->conclusion)->toContain('Not worth repeating');
});

test('promoting twice is refused', function () {
    $user = batchUser('admin');
    $material = labMaterialFor();
    $trial = setRecipe(openTrial([], $user), [[$material->id, 4]], $user);

    $this->actingAs($user)->patch("/rnd/trials/{$trial->id}", ['title' => $trial->title, 'outcome' => 'succeeded']);
    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/promote");
    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/promote")->assertSessionHas('error');

    expect(Bom::withoutGlobalScopes()->count())->toBe(1);
});

test('an observation is dated and kept with its photo', function () {
    Storage::fake('local');

    $user = batchUser('admin');
    $trial = openTrial([], $user);

    $this->actingAs($user)
        ->post("/rnd/trials/{$trial->id}/observations", [
            'note'  => 'Clear at 24 hours, slight haze at 48.',
            'photo' => UploadedFile::fake()->image('day2.jpg'),
        ])
        ->assertRedirect();

    $observation = $trial->observations()->first();

    expect($observation->note)->toContain('slight haze');
    expect($observation->observed_at)->not->toBeNull();
    expect($observation->user_id)->toBe($user->id);
    Storage::disk('local')->assertExists($observation->file);

    $this->actingAs($user)->get("/rnd/observations/{$observation->id}/file")->assertOk();
});

test('removing an observation takes its file with it', function () {
    Storage::fake('local');

    $user = batchUser('admin');
    $trial = openTrial([], $user);

    $this->actingAs($user)->post("/rnd/trials/{$trial->id}/observations", [
        'note'  => 'Looks fine.',
        'photo' => UploadedFile::fake()->image('day1.jpg'),
    ]);

    $observation = $trial->observations()->first();
    $path = $observation->file;

    $this->actingAs($user)->delete("/rnd/observations/{$observation->id}")->assertRedirect();

    Storage::disk('local')->assertMissing($path);
});

test('an observation needs something written in it', function () {
    $user = batchUser('admin');
    $trial = openTrial([], $user);

    $this->actingAs($user)
        ->post("/rnd/trials/{$trial->id}/observations", ['note' => ''])
        ->assertSessionHasErrors('note');
});

test('a trial cannot end before it started', function () {
    $user = batchUser('admin');
    $trial = openTrial([], $user);

    $this->actingAs($user)
        ->patch("/rnd/trials/{$trial->id}", [
            'title'      => $trial->title,
            'started_on' => '2026-06-01',
            'ended_on'   => '2026-01-01',
        ])
        ->assertSessionHasErrors('ended_on');
});

test('only people given R&D can reach it', function () {
    $sales = batchUser('sales');

    $this->actingAs($sales)->get('/rnd/trials')->assertForbidden();
    $this->actingAs($sales)->post('/rnd/trials', ['title' => 'Mine now'])->assertForbidden();

    // The lab has it; that is who runs trials.
    $this->actingAs(batchUser('lab'))->get('/rnd/trials')->assertOk();
});
