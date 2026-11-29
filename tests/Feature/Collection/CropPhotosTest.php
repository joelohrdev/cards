<?php

use App\Jobs\CropPhotoToCard;
use App\Models\CollectionItem;
use App\Models\ItemImage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['services.anthropic.key' => 'sk-test', 'services.anthropic.model' => 'claude-sonnet-5-5']);
    Storage::fake(config('filesystems.card_photos'));
    Http::preventStrayRequests();
});

/**
 * A stored 1000×800 photo of a mat with a 300×420 card on it, 200px from the left and 100px down.
 */
function photoOfCardOnMat(): ItemImage
{
    $photo = imagecreatetruecolor(1000, 800);
    imagefilledrectangle($photo, 200, 100, 499, 519, (int) imagecolorallocate($photo, 240, 240, 240));
    ob_start();
    imagewebp($photo);
    $image = ItemImage::factory()->create(['path' => 'cards/1/mat.webp', 'thumb_path' => 'cards/1/mat-thumb.webp']);
    ItemImage::disk()->put($image->path, (string) ob_get_clean());
    ItemImage::disk()->put($image->thumb_path, 'thumb');

    return $image;
}

/**
 * A Messages API reply placing the card at the given box.
 *
 * @param  array<string, mixed>  $box
 */
function cardBox(array $box): array
{
    return [
        'id' => 'msg_test',
        'type' => 'message',
        'role' => 'assistant',
        'content' => [['type' => 'text', 'text' => json_encode(['found' => true, ...$box])]],
        'stop_reason' => 'end_turn',
    ];
}

test('a photo is cropped to its card with a thin margin, keeping the uploaded photo', function () {
    $image = photoOfCardOnMat();
    Http::fake(['api.anthropic.com/*' => Http::response(cardBox(['left' => 200, 'top' => 100, 'right' => 500, 'bottom' => 520]))]);

    $this->artisan('cards:crop-photos')->expectsOutputToContain('cropped')->assertSuccessful();

    $image->refresh();
    $cropped = imagecreatefromstring((string) ItemImage::disk()->get($image->path));

    expect($image->original_path)->toBe('cards/1/mat.webp')
        ->and($image->path)->not->toBe('cards/1/mat.webp')
        ->and($image->crop_checked_at)->not->toBeNull()
        ->and(imagesx($cropped))->toBe(314)
        ->and(imagesy($cropped))->toBe(434)
        ->and(ItemImage::disk()->exists('cards/1/mat.webp'))->toBeTrue()
        ->and(ItemImage::disk()->exists('cards/1/mat-thumb.webp'))->toBeFalse()
        ->and(ItemImage::disk()->exists($image->thumb_path))->toBeTrue();
});

test('a box that isn’t card shaped leaves the photo alone', function (array $box) {
    $image = photoOfCardOnMat();
    Http::fake(['api.anthropic.com/*' => Http::response(cardBox($box))]);

    $this->artisan('cards:crop-photos')->expectsOutputToContain('no card found')->assertSuccessful();

    $image->refresh();

    expect($image->path)->toBe('cards/1/mat.webp')
        ->and($image->original_path)->toBeNull()
        ->and($image->crop_checked_at)->not->toBeNull();
})->with([
    'too wide' => [['left' => 0, 'top' => 100, 'right' => 900, 'bottom' => 300]],
    'a speck' => [['left' => 10, 'top' => 10, 'right' => 40, 'bottom' => 52]],
    'back to front' => [['left' => 500, 'top' => 520, 'right' => 200, 'bottom' => 100]],
    'not found' => [['found' => false, 'left' => 0, 'top' => 0, 'right' => 0, 'bottom' => 0]],
]);

test('photos already checked are skipped, and a failed call is left for the next run', function () {
    $checked = photoOfCardOnMat();
    $checked->update(['crop_checked_at' => now()]);
    $unchecked = ItemImage::factory()->create(['path' => 'cards/1/other.webp']);
    ItemImage::disk()->put($unchecked->path, ItemImage::disk()->get($checked->path));
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 529)]);

    $this->artisan('cards:crop-photos')
        ->expectsOutputToContain('Cropping 1 photos')
        ->expectsOutputToContain('couldn’t reach Claude')
        ->assertSuccessful();

    expect($unchecked->fresh()->crop_checked_at)->toBeNull();
});

test('a cropped photo can go back to the photo as uploaded', function () {
    $image = photoOfCardOnMat();
    Http::fake(['api.anthropic.com/*' => Http::response(cardBox(['left' => 200, 'top' => 100, 'right' => 500, 'bottom' => 520]))]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('collection.images.crop.store', [$image->collection_item_id, $image]))
        ->assertRedirect();

    $cropped = $image->refresh()->files();

    $this->actingAs($user)
        ->delete(route('collection.images.crop.destroy', [$image->collection_item_id, $image]))
        ->assertRedirect();

    $image->refresh();

    expect($image->path)->toBe('cards/1/mat.webp')
        ->and($image->original_path)->toBeNull()
        ->and(ItemImage::disk()->exists($image->thumb_path))->toBeTrue()
        ->and(ItemImage::disk()->exists($cropped[0]))->toBeFalse()
        ->and(ItemImage::disk()->exists($cropped[1]))->toBeFalse();
});

test('a photo of another copy can’t be cropped through this one', function () {
    $image = photoOfCardOnMat();

    $this->actingAs(User::factory()->create())
        ->post(route('collection.images.crop.store', [CollectionItem::factory()->create(), $image]))
        ->assertNotFound();
});

test('uploaded photos are queued to be cropped when photo reading is set up', function (?string $key, int $queued) {
    config(['services.anthropic.key' => $key]);
    Queue::fake();
    $item = CollectionItem::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('front.jpg', 600, 800)]]);

    Queue::assertPushed(CropPhotoToCard::class, $queued);
})->with([
    'set up' => ['sk-test', 1],
    'not set up' => [null, 0],
]);

test('deleting a cropped photo deletes the uploaded photo too', function () {
    $image = photoOfCardOnMat();
    Http::fake(['api.anthropic.com/*' => Http::response(cardBox(['left' => 200, 'top' => 100, 'right' => 500, 'bottom' => 520]))]);
    $this->artisan('cards:crop-photos');

    $this->actingAs(User::factory()->create())
        ->delete(route('collection.images.destroy', [$image->collection_item_id, $image]));

    expect(ItemImage::disk()->allFiles())->toBe([]);
});
