<?php

use App\Models\Card;
use App\Models\CardSet;
use App\Models\CollectionItem;
use App\Models\Manufacturer;
use App\Models\Parallel;
use App\Models\PriceComp;
use App\Models\User;
use App\Models\WantListEntry;

beforeEach(function () {
    $topps = Manufacturer::factory()->create(['name' => 'Topps']);
    $this->main = CardSet::factory()->for($topps)->create(['year' => 1968, 'name' => '', 'sport' => 'baseball']);
    $this->allStar = CardSet::factory()->for($topps)->create(['year' => 1968, 'name' => 'The Sporting News All-Star Selection', 'sport' => 'baseball']);
});

test('a subset set’s cards move into the main set, marked with the subset', function () {
    $killebrew = Card::factory()->for($this->allStar)->create(['number' => '361', 'name' => 'Harmon Killebrew', 'subset' => null]);
    $copy = CollectionItem::factory()->for($killebrew)->create();
    $comp = PriceComp::factory()->for($killebrew)->create();

    $this->actingAs(User::factory()->create())
        ->post(route('sets.merge.store', $this->allStar), ['into' => $this->main->id])
        ->assertRedirect(route('sets.show', $this->main));

    expect($killebrew->refresh()->card_set_id)->toBe($this->main->id)
        ->and($killebrew->subset)->toBe('The Sporting News All-Star Selection')
        ->and($copy->refresh()->card_id)->toBe($killebrew->id)
        ->and($comp->refresh()->card_id)->toBe($killebrew->id)
        ->and(CardSet::query()->find($this->allStar->id))->toBeNull();
});

test('a card whose number is already in the other set joins that card with its copies, comps and wants', function () {
    $existing = Card::factory()->for($this->main)->create(['number' => '374', 'name' => 'Bob Clemente', 'subset' => null, 'is_rookie' => false]);
    $duplicate = Card::factory()->for($this->allStar)->create(['number' => '374', 'name' => 'Roberto Clemente', 'is_rookie' => true]);
    $copy = CollectionItem::factory()->for($duplicate)->create();
    $comp = PriceComp::factory()->for($duplicate)->create();
    $user = User::factory()->create();
    WantListEntry::factory()->for($user)->for($existing)->create(['parallel_id' => null]);
    WantListEntry::factory()->for($user)->for($duplicate)->create(['parallel_id' => null]);

    $this->actingAs($user)->post(route('sets.merge.store', $this->allStar), ['into' => $this->main->id]);

    expect(Card::query()->find($duplicate->id))->toBeNull()
        ->and($copy->refresh()->card_id)->toBe($existing->id)
        ->and($comp->refresh()->card_id)->toBe($existing->id)
        ->and(WantListEntry::query()->where('card_id', $existing->id)->count())->toBe(1)
        ->and($existing->refresh()->name)->toBe('Bob Clemente')
        ->and($existing->subset)->toBe('The Sporting News All-Star Selection')
        ->and($existing->is_rookie)->toBeTrue();
});

test('parallels move over, joining a same-named parallel in the other set', function () {
    $mainGold = Parallel::factory()->for($this->main)->create(['name' => 'Gold']);
    $gold = Parallel::factory()->for($this->allStar)->create(['name' => 'gold']);
    $blue = Parallel::factory()->for($this->allStar)->create(['name' => 'Blue']);
    $card = Card::factory()->for($this->allStar)->create(['number' => '1']);
    $goldCopy = CollectionItem::factory()->for($card)->create(['parallel_id' => $gold->id]);
    $blueCopy = CollectionItem::factory()->for($card)->create(['parallel_id' => $blue->id]);

    $this->actingAs(User::factory()->create())->post(route('sets.merge.store', $this->allStar), ['into' => $this->main->id]);

    expect($goldCopy->refresh()->parallel_id)->toBe($mainGold->id)
        ->and($blueCopy->refresh()->parallel_id)->toBe($blue->id)
        ->and($blue->refresh()->card_set_id)->toBe($this->main->id);
});

test('a set named only "Baseball" folds in without giving its cards a subset', function () {
    $baseball = CardSet::factory()->for($this->main->manufacturer)->create(['year' => 1968, 'name' => 'Baseball', 'sport' => 'baseball']);
    $card = Card::factory()->for($baseball)->create(['number' => '1', 'subset' => null]);

    $this->actingAs(User::factory()->create())->post(route('sets.merge.store', $baseball), ['into' => $this->main->id]);

    expect($card->refresh()->card_set_id)->toBe($this->main->id)
        ->and($card->subset)->toBeNull();
});

test('a set can’t be folded into itself', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('sets.merge.store', $this->allStar), ['into' => $this->allStar->id])
        ->assertSessionHasErrors(['into' => 'Choose a different set.']);

    expect(CardSet::query()->find($this->allStar->id))->not->toBeNull();
});

test('the merge command finds sets by their full name and only merges with --apply', function () {
    $killebrew = Card::factory()->for($this->allStar)->create(['number' => '361']);
    CollectionItem::factory()->for($killebrew)->create();

    $this->artisan('cards:merge-set', ['from' => '1968 Topps The Sporting News All-Star Selection', 'into' => '1968 Topps'])
        ->expectsOutputToContain('1 cards, 1 copies')
        ->assertSuccessful();

    expect($killebrew->refresh()->card_set_id)->toBe($this->allStar->id);

    $this->artisan('cards:merge-set', ['from' => '1968 Topps The Sporting News All-Star Selection', 'into' => '1968 Topps', '--apply' => true])
        ->assertSuccessful();

    expect($killebrew->refresh()->card_set_id)->toBe($this->main->id)
        ->and(CardSet::query()->find($this->allStar->id))->toBeNull();
});

test('the merge command finds a main set by a name with "Base" or the sport in it', function () {
    $baseball = CardSet::factory()->for($this->main->manufacturer)->create(['year' => 1968, 'name' => 'Baseball', 'sport' => 'baseball']);

    $this->artisan('cards:merge-set', ['from' => '1968 Topps Baseball', 'into' => '1968 Topps Base', '--apply' => true])
        ->assertSuccessful();

    expect(CardSet::query()->find($baseball->id))->toBeNull()
        ->and(CardSet::query()->find($this->main->id))->not->toBeNull();
});

test('the merge command asks for an ID when a name fits several sets', function () {
    CardSet::factory()->for($this->main->manufacturer)->create(['year' => 1968, 'name' => '', 'sport' => 'football']);

    $this->artisan('cards:merge-set', ['from' => '1968 Topps The Sporting News All-Star Selection', 'into' => '1968 Topps', '--apply' => true])
        ->expectsOutputToContain('Use its ID instead')
        ->assertFailed();

    expect(CardSet::query()->find($this->allStar->id))->not->toBeNull();
});
