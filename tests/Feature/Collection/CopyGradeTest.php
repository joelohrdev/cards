<?php

use App\Enums\CopyGrade;
use App\Models\CollectionItem;
use App\Models\User;

test('a copy can be given a letter grade', function () {
    $item = CollectionItem::factory()->create();

    $this->actingAs(User::factory()->create())
        ->patch(route('collection.copy-grade', $item), ['copy_grade' => 'B'])
        ->assertRedirect();

    expect($item->fresh()->copy_grade)->toBe(CopyGrade::B);
});

test('a copy grade can be cleared', function () {
    $item = CollectionItem::factory()->create(['copy_grade' => CopyGrade::A]);

    $this->actingAs(User::factory()->create())
        ->patch(route('collection.copy-grade', $item), ['copy_grade' => null])
        ->assertRedirect();

    expect($item->fresh()->copy_grade)->toBeNull();
});

test('only A to F are accepted as copy grades', function (string $grade) {
    $item = CollectionItem::factory()->create();

    $this->actingAs(User::factory()->create())
        ->patch(route('collection.copy-grade', $item), ['copy_grade' => $grade])
        ->assertSessionHasErrors('copy_grade');

    expect($item->fresh()->copy_grade)->toBeNull();
})->with(['E', 'a+', '10']);

test('guests cannot grade copies', function () {
    $item = CollectionItem::factory()->create();

    $this->patch(route('collection.copy-grade', $item), ['copy_grade' => 'A'])
        ->assertRedirect(route('login'));

    expect($item->fresh()->copy_grade)->toBeNull();
});
