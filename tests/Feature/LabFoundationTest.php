<?php

use App\Models\LabBatch;
use App\Models\LabSpecLimit;
use App\Models\LabTest;
use App\Models\LabTestResult;
use App\Models\Policy;
use App\Models\Role;

/**
 * The lab's judgement, before any screen is built on top of it.
 *
 * Whether a reading passes is the one place in this module where being
 * approximately right is not good enough: a batch is released or rejected on
 * what this says.
 */
function result(array $attributes = []): LabTestResult
{
    return new LabTestResult(array_merge([
        'parameter_name' => 'Assay',
        'unit' => '%',
    ], $attributes));
}

test('a reading inside the limits passes', function () {
    expect(result(['value_number' => 70, 'min_value' => 68, 'max_value' => 72])->judge())
        ->toBe(LabTest::PASS);
});

test('the limits themselves are inside, not outside', function () {
    expect(result(['value_number' => 68, 'min_value' => 68, 'max_value' => 72])->judge())
        ->toBe(LabTest::PASS);

    expect(result(['value_number' => 72, 'min_value' => 68, 'max_value' => 72])->judge())
        ->toBe(LabTest::PASS);
});

test('a reading outside either limit fails', function () {
    expect(result(['value_number' => 67.9, 'min_value' => 68, 'max_value' => 72])->judge())
        ->toBe(LabTest::FAIL);

    expect(result(['value_number' => 72.1, 'min_value' => 68, 'max_value' => 72])->judge())
        ->toBe(LabTest::FAIL);
});

test('one-sided limits judge only the side they state', function () {
    expect(result(['value_number' => 99, 'min_value' => 98])->judge())->toBe(LabTest::PASS);
    expect(result(['value_number' => 97, 'min_value' => 98])->judge())->toBe(LabTest::FAIL);
    expect(result(['value_number' => 0.3, 'max_value' => 0.5])->judge())->toBe(LabTest::PASS);
    expect(result(['value_number' => 0.7, 'max_value' => 0.5])->judge())->toBe(LabTest::FAIL);
});

test('what cannot be judged says so rather than passing', function () {
    // A written reading with nothing to compare it against.
    expect(result(['value_text' => 'Clear, pale yellow'])->judge())->toBe(LabTest::NOT_JUDGED);

    // A number with no limits set.
    expect(result(['value_number' => 70])->judge())->toBe(LabTest::NOT_JUDGED);
});

test('a reading is shown as given, with its unit', function () {
    expect(result(['value_number' => 70.5000, 'unit' => '%'])->reading())->toBe('70.5 %');
    expect(result(['value_number' => null, 'value_text' => 'Pale yellow'])->reading())->toBe('Pale yellow');
    expect(result(['value_number' => null, 'value_text' => null])->reading())->toBe('—');
});

test('a limit reads the way a person would say it', function () {
    expect((new LabSpecLimit(['min_value' => 68, 'max_value' => 72]))->range())->toBe('68 – 72');
    expect((new LabSpecLimit(['min_value' => 98]))->range())->toBe('min 98');
    expect((new LabSpecLimit(['max_value' => 0.5]))->range())->toBe('max 0.5');
    expect((new LabSpecLimit([]))->range())->toBe('—');
});

test('a batch is only usable once it has been released', function () {
    expect((new LabBatch(['status' => LabBatch::QUARANTINE]))->isUsable())->toBeFalse();
    expect((new LabBatch(['status' => LabBatch::HOLD]))->isUsable())->toBeFalse();
    expect((new LabBatch(['status' => LabBatch::REJECTED]))->isUsable())->toBeFalse();
    expect((new LabBatch(['status' => LabBatch::RELEASED]))->isUsable())->toBeTrue();
});

test('an expired batch is flagged whatever its status says', function () {
    $batch = new LabBatch(['status' => LabBatch::RELEASED, 'expires_on' => now()->subDay()]);

    expect($batch->hasExpired())->toBeTrue();
    expect((new LabBatch(['expires_on' => now()->addDay()]))->hasExpired())->toBeFalse();
    expect((new LabBatch([]))->hasExpired())->toBeFalse();
});

test("a supplier's certificate is kept apart from our own findings", function () {
    expect((new LabTest(['origin' => LabTest::VENDOR_COA]))->isVendorClaim())->toBeTrue();
    expect((new LabTest(['origin' => LabTest::IN_HOUSE]))->isVendorClaim())->toBeFalse();
    expect((new LabTest(['origin' => LabTest::THIRD_PARTY]))->isVendorClaim())->toBeFalse();
});

test('the lab role can run the lab but not release a batch', function () {
    $lab = Policy::legacyRolePermissions()[Role::LAB];

    expect($lab)->toContain('lab.view');
    expect($lab)->toContain('lab.manage');
    expect($lab)->toContain('rnd.manage');

    // Releasing is a separate authority, as granting credit is.
    expect($lab)->not->toContain('lab.release');
});

test('factory can see lab results but not enter them', function () {
    $factory = Policy::legacyRolePermissions()[Role::FACTORY];

    expect($factory)->toContain('lab.view');
    expect($factory)->not->toContain('lab.manage');
    expect($factory)->not->toContain('lab.release');
});

test('sales is not given the lab at all', function () {
    $sales = Policy::legacyRolePermissions()[Role::SALES];

    foreach (['lab.view', 'lab.manage', 'lab.release', 'rnd.manage'] as $key) {
        expect($sales)->not->toContain($key);
    }
});

test('every lab permission is a known key', function () {
    $keys = Policy::defaultPermissionKeys();

    foreach (['lab.view', 'lab.manage', 'lab.release', 'rnd.manage'] as $key) {
        expect($keys)->toContain($key);
    }

    // Admin holds all of them.
    expect(Policy::legacyRolePermissions()[Role::ADMIN])->toContain('lab.release');
});
