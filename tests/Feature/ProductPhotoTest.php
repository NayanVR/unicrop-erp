<?php

use App\Models\ProductPhoto;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

test('it generates an app proxy url for product photos', function () {
    URL::forceRootUrl('https://unicroperp.nayan.cloud');
    URL::forceScheme('https');

    $photo = ProductPhoto::make([
        'photo_path' => 'product-photos/our-brand/example.jpg',
    ]);
    $photo->id = 123;

    expect($photo->photo_url)->toBe('https://unicroperp.nayan.cloud/product-photos/123/image');
});

test('it serves product photo bytes through the app domain', function () {
    config()->set('filesystems.default', 's3');
    Storage::fake('s3');
    Storage::disk('s3')->put('product-photos/our-brand/example.jpg', 'image-bytes');

    $user = User::factory()->create();
    $photo = ProductPhoto::create([
        'party_id' => null,
        'our_brand' => 'Ashirwad',
        'party_brand' => null,
        'packing_size' => null,
        'photo_path' => 'product-photos/our-brand/example.jpg',
        'uploaded_by' => $user->id,
    ]);

    $response = $this->actingAs($user)->get(route('product-photos.show', $photo));

    $response->assertOk();
    $response->assertHeader('Content-Type', 'image/jpeg');
    expect($response->getContent())->toBe('image-bytes');
});

test('it answers 304 when the browser already holds the image', function () {
    config()->set('filesystems.default', 's3');
    Storage::fake('s3');
    Storage::disk('s3')->put('product-photos/our-brand/example.jpg', 'image-bytes');

    $user = User::factory()->create();
    $photo = ProductPhoto::create([
        'our_brand'   => 'Ashirwad',
        'photo_path'  => 'product-photos/our-brand/example.jpg',
        'uploaded_by' => $user->id,
    ]);

    $etag = $this->actingAs($user)
        ->get(route('product-photos.show', $photo))
        ->headers->get('ETag');

    $this->actingAs($user)
        ->get(route('product-photos.show', $photo), ['If-None-Match' => $etag])
        ->assertStatus(304);
});

test('it answers 404 when the file is gone from storage', function () {
    config()->set('filesystems.default', 's3');
    Storage::fake('s3');

    $user = User::factory()->create();
    $photo = ProductPhoto::create([
        'our_brand'   => 'Ashirwad',
        'photo_path'  => 'product-photos/our-brand/missing.jpg',
        'uploaded_by' => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('product-photos.show', $photo))
        ->assertNotFound();
});
