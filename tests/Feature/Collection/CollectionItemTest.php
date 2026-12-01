<?php

use App\Enums\Grader;
use App\Enums\ItemStatus;
use App\Enums\Sport;
use App\Models\Card;
use App\Models\CardSet;
use App\Models\CollectionItem;
use App\Models\Manufacturer;
use App\Models\Parallel;
use App\Models\Player;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

test('guests are redirected to the login page', function () {
    $this->get(route('collection.index'))->assertRedirect(route('login'));
});

test('the collection lists every card, whoever added it', function () {
    $user = User::factory()->create();
    CollectionItem::factory()->for($user)->create();
    CollectionItem::factory()->create();

    $this->actingAs($user)
        ->get(route('collection.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('collection/index')
            ->has('items.data', 2)
            ->where('totals.count', 2));
});

test('the collection hides sold cards unless asked for them', function () {
    $user = User::factory()->create();
    CollectionItem::factory()->for($user)->create();
    CollectionItem::factory()->for($user)->status(ItemStatus::Sold)->create();

    $this->actingAs($user)
        ->get(route('collection.index'))
        ->assertInertia(fn (Assert $page) => $page->has('items.data', 1));

    $this->actingAs($user)
        ->get(route('collection.index', ['status' => ['all']]))
        ->assertInertia(fn (Assert $page) => $page->has('items.data', 2));
});

test('a card can be added with a brand new set, card and parallel', function () {
    $user = User::factory()->create();
    $location = StorageLocation::factory()->for($user)->create();

    $this->actingAs($user)
        ->post(route('collection.store'), [
            'new_set' => ['sport' => 'baseball', 'year' => 1989, 'manufacturer' => 'Upper Deck', 'name' => 'Base'],
            'card' => ['number' => '1', 'name' => 'Ken Griffey Jr.', 'team' => 'Seattle Mariners', 'is_rookie' => true],
            'parallel_name' => 'Gold',
            'parallel_print_run' => 50,
            'serial_number' => 12,
            'is_graded' => true,
            'grader' => 'PSA',
            'grade' => '9',
            'purchase_price' => '120.50',
            'estimated_value' => '$1,200',
            'storage_location_id' => $location->id,
            'tags' => ['PC', 'Mariners'],
        ])
        ->assertSessionHasNoErrors();

    $item = CollectionItem::query()->sole();
    $set = CardSet::query()->sole();

    expect($set->year)->toBe(1989)
        ->and($set->sport)->toBe(Sport::Baseball)
        ->and($set->manufacturer->name)->toBe('Upper Deck')
        ->and($item->user_id)->toBe($user->id)
        ->and($item->card->name)->toBe('Ken Griffey Jr.')
        ->and($item->card->is_rookie)->toBeTrue()
        ->and($item->card->team->name)->toBe('Seattle Mariners')
        ->and($item->card->players->pluck('name')->all())->toBe(['Ken Griffey Jr.'])
        ->and($item->parallel->name)->toBe('Gold')
        ->and($item->parallel->print_run)->toBe(50)
        ->and($item->grader)->toBe(Grader::Psa)
        ->and($item->purchase_price)->toBe(12050)
        ->and($item->estimated_value)->toBe(120000)
        ->and($item->storage_location_id)->toBe($location->id)
        ->and($item->tags->pluck('name')->sort()->values()->all())->toBe(['Mariners', 'PC']);
});

test('several copies of an existing catalog card can be added at once', function () {
    $user = User::factory()->create();
    $card = Card::factory()->create();

    $this->actingAs($user)
        ->post(route('collection.store'), ['card_id' => $card->id, 'quantity' => 3, 'raw_condition' => 'ex'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($user->collectionItems()->where('card_id', $card->id)->count())->toBe(3);
});

test('adding a card requires choosing or describing one', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('collection.store'), [])
        ->assertSessionHasErrors(['card' => 'Choose a card from the catalog or enter a new one.']);
});

test('a parallel from a different set is rejected', function () {
    $card = Card::factory()->create();
    $otherParallel = Parallel::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('collection.store'), ['card_id' => $card->id, 'parallel_id' => $otherParallel->id])
        ->assertSessionHasErrors(['parallel_id' => 'That parallel belongs to a different set.']);
});

test('a card can be stored in a location a teammate created', function () {
    $card = Card::factory()->create();
    $location = StorageLocation::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('collection.store'), ['card_id' => $card->id, 'storage_location_id' => $location->id])
        ->assertSessionHasNoErrors();

    expect($user->collectionItems()->sole()->storage_location_id)->toBe($location->id);
});

test('a storage location that doesn’t exist is rejected', function () {
    $card = Card::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('collection.store'), ['card_id' => $card->id, 'storage_location_id' => 999999])
        ->assertSessionHasErrors('storage_location_id');
});

test('a card can be viewed, updated and deleted by its owner', function () {
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();

    $this->actingAs($user)->get(route('collection.show', $item))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('collection/show')->where('item.id', $item->id));

    $this->actingAs($user)->get(route('collection.edit', $item))->assertOk();

    $this->actingAs($user)
        ->put(route('collection.update', $item), [
            'card_id' => $item->card_id,
            'status' => 'listed',
            'raw_condition' => 'vg',
            'estimated_value' => '15',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('collection.show', $item));

    expect($item->refresh()->status)->toBe(ItemStatus::Listed)
        ->and($item->estimated_value)->toBe(1500);

    $this->actingAs($user)->delete(route('collection.destroy', $item))->assertRedirect(route('collection.index'));

    expect($item->fresh())->toBeNull();
});

test('a copy linked to the wrong card can be moved to another card without changing the others', function (array $moveTo) {
    $leaders = Card::factory()->create(['number' => '215', 'name' => 'N.L. Batting Leaders']);
    $wrong = CollectionItem::factory()->for($leaders)->create();
    $right = CollectionItem::factory()->for($leaders)->create();
    $clemente = Card::factory()->create(['number' => '440', 'name' => 'Bob Clemente']);

    $this->actingAs(User::factory()->create())
        ->put(route('collection.update', $wrong), [
            ...$moveTo === [] ? ['card_id' => $clemente->id] : $moveTo,
            'status' => 'owned',
            'is_graded' => true,
            'grader' => 'SGC',
            'grade' => '5',
        ])
        ->assertSessionHasNoErrors();

    expect($wrong->refresh()->card->name)->toBe('Bob Clemente')
        ->and($wrong->card->number)->toBe('440')
        ->and($right->refresh()->card_id)->toBe($leaders->id)
        ->and($leaders->refresh()->name)->toBe('N.L. Batting Leaders');
})->with([
    'an existing card' => [[]],
    'a card not on any checklist yet' => [[
        'new_set' => ['sport' => 'baseball', 'year' => 1964, 'manufacturer' => 'Topps', 'name' => null],
        'card' => ['number' => '440', 'name' => 'Bob Clemente'],
    ]],
]);

test('a copy’s edit page corrects its checklist card’s details too', function () {
    $card = Card::factory()->create(['number' => 'U-9', 'name' => 'Ken Griffey Jr.', 'is_rookie' => false]);
    $item = CollectionItem::factory()->for($card)->create();
    CollectionItem::factory()->for($card)->create();

    $this->actingAs(User::factory()->create())
        ->get(route('collection.edit', $item))
        ->assertInertia(fn (Assert $page) => $page->where('otherCopies', 1));

    $this->actingAs(User::factory()->create())
        ->put(route('collection.update', $item), [
            'card_id' => $card->id,
            'status' => 'owned',
            'card_details' => [
                'number' => 'U-10',
                'name' => 'Ken Griffey Jr. Highlights',
                'players' => ['Ken Griffey Jr.'],
                'team' => 'Seattle Mariners',
                'is_rookie' => true,
                'print_run' => 99,
            ],
        ])
        ->assertSessionHasNoErrors();

    $card->refresh();

    expect($card->number)->toBe('U-10')
        ->and($card->name)->toBe('Ken Griffey Jr. Highlights')
        ->and($card->is_rookie)->toBeTrue()
        ->and($card->print_run)->toBe(99)
        ->and($card->team->name)->toBe('Seattle Mariners')
        ->and($card->players->pluck('name')->all())->toBe(['Ken Griffey Jr.']);
});

test('a checklist card can’t take a number another card in its set has', function () {
    $card = Card::factory()->create(['number' => '1']);
    Card::factory()->for($card->cardSet)->create(['number' => '2']);
    $item = CollectionItem::factory()->for($card)->create();

    $this->actingAs(User::factory()->create())
        ->put(route('collection.update', $item), [
            'card_id' => $card->id,
            'status' => 'owned',
            'card_details' => ['number' => '2', 'name' => 'Someone'],
        ])
        ->assertSessionHasErrors(['card_details.number' => 'Another card in this set already has that number.']);

    expect($card->refresh()->number)->toBe('1');
});

test('a teammate can view, update and delete a card someone else added', function () {
    $item = CollectionItem::factory()->create();
    $teammate = User::factory()->create();

    $this->actingAs($teammate)->get(route('collection.show', $item))->assertOk();
    $this->actingAs($teammate)
        ->put(route('collection.update', $item), ['card_id' => $item->card_id, 'status' => 'listed'])
        ->assertSessionHasNoErrors();

    expect($item->refresh()->status)->toBe(ItemStatus::Listed);

    $this->actingAs($teammate)->delete(route('collection.destroy', $item))->assertRedirect(route('collection.index'));

    expect($item->fresh())->toBeNull();
});

test('a card’s page lists the player’s other cards, oldest set first', function () {
    $clemente = Player::factory()->create(['name' => 'Bob Clemente']);
    $cardIn = fn (int $year, string $number): Card => tap(
        Card::factory()->for(CardSet::factory()->state(['year' => $year]))->create(['number' => $number]),
        fn (Card $card) => $card->players()->attach($clemente),
    );

    $card1965 = $cardIn(1965, '160');
    $item = CollectionItem::factory()->for($card1965)->create();
    CollectionItem::factory()->for($card1965)->create();
    $copy1967 = CollectionItem::factory()->for($cardIn(1967, '400'))->create();
    $copy1957 = CollectionItem::factory()->for($cardIn(1957, '76'))->create();
    CollectionItem::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('collection.show', $item))
        ->assertInertia(fn (Assert $page) => $page
            ->has('otherCopies', 1)
            ->has('playerCards', 1)
            ->where('playerCards.0.player.name', 'Bob Clemente')
            ->where('playerCards.0.total', 2)
            ->where('playerCards.0.items.0.id', $copy1957->id)
            ->where('playerCards.0.items.1.id', $copy1967->id));
});

test('a player’s other cards count each card once, bringing every copy of it along', function () {
    $ryan = Player::factory()->create(['name' => 'Nolan Ryan']);
    $topps = Manufacturer::factory()->create();
    $cardIn = fn (int $year): Card => tap(
        Card::factory()->for(CardSet::factory()->for($topps)->state(['year' => $year]))->create(),
        fn (Card $card) => $card->players()->attach($ryan),
    );

    $item = CollectionItem::factory()->for($cardIn(1973))->create();
    $leaders = $cardIn(1979);
    $leaderCopies = CollectionItem::factory()->for($leaders)->count(3)->create();
    $cards = collect(range(1980, 1991))->map(fn (int $year) => CollectionItem::factory()->for($cardIn($year))->create());

    $this->actingAs(User::factory()->create())
        ->get(route('collection.show', $item))
        ->assertInertia(fn (Assert $page) => $page
            ->where('playerCards.0.total', 15)
            ->has('playerCards.0.items', 14)
            ->where('playerCards.0.items', fn ($items) => collect($items)->pluck('id')->all() === [
                ...$leaderCopies->pluck('id')->all(),
                ...$cards->take(11)->pluck('id')->all(),
            ]));
});

test('the add form is shown, optionally pre-filled with a catalog card', function () {
    $card = Card::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('collection.create', ['card' => $card->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('collection/create')->where('prefillCard.id', $card->id));
});

test('a photo sent with a new card becomes its front image', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $card = Card::factory()->create();

    $this->actingAs($user)
        ->post(route('collection.store'), ['card_id' => $card->id, 'photo' => UploadedFile::fake()->image('front.jpg')])
        ->assertSessionHasNoErrors();

    $image = $user->collectionItems()->sole()->images()->sole();

    expect($image->side->value)->toBe('front');
    Storage::disk('public')->assertExists($image->path);
});

test('photos can be uploaded, reordered and deleted on a card', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();

    $this->actingAs($user)
        ->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]])
        ->assertSessionHasNoErrors();

    [$front, $back] = $item->images()->get()->all();
    expect([$front->side->value, $back->side->value])->toBe(['front', 'back']);

    $this->actingAs($user)->patch(route('collection.images.update', [$item, $back]))->assertSessionHasNoErrors();
    expect($item->images()->first()->id)->toBe($back->id);

    $this->actingAs($user)->delete(route('collection.images.destroy', [$item, $front]))->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing([$front->path, $front->thumb_path]);
});

test('uploaded photos are stored as WebP, capped in size, with a grid thumbnail', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();

    $this->actingAs($user)
        ->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('camera.jpg', 4000, 3000)]])
        ->assertSessionHasNoErrors();

    $image = $item->images()->sole();
    $photo = getimagesizefromstring(Storage::disk('public')->get($image->path));
    $thumb = getimagesizefromstring(Storage::disk('public')->get($image->thumb_path));

    expect($photo)->toMatchArray([0 => 2000, 1 => 1500, 'mime' => 'image/webp'])
        ->and($thumb)->toMatchArray([0 => 480, 1 => 360, 'mime' => 'image/webp']);
});

test('photos go to the disk chosen for card photos, such as Cloudflare R2', function () {
    config(['filesystems.card_photos' => 'r2']);
    Storage::fake('r2');
    Storage::fake('public');
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();

    $this->actingAs($user)
        ->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('front.jpg')]])
        ->assertSessionHasNoErrors();

    $image = $item->images()->sole();

    Storage::disk('r2')->assertExists([$image->path, $image->thumb_path]);
    Storage::disk('public')->assertMissing($image->path);
    expect($image->url)->toBe(Storage::disk('r2')->url($image->path));
});

test('small photos are converted to WebP without being enlarged', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();

    $this->actingAs($user)
        ->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('small.png', 300, 420)]])
        ->assertSessionHasNoErrors();

    $image = $item->images()->sole();

    expect(getimagesizefromstring(Storage::disk('public')->get($image->path)))->toMatchArray([0 => 300, 1 => 420, 'mime' => 'image/webp'])
        ->and(getimagesizefromstring(Storage::disk('public')->get($image->thumb_path)))->toMatchArray([0 => 300, 1 => 420]);
});

test('the collection grid uses the thumbnail and the card page the full photo', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();
    $this->actingAs($user)->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('front.jpg')]]);
    $image = $item->images()->sole();

    $this->actingAs($user)
        ->get(route('collection.index'))
        ->assertInertia(fn (Assert $page) => $page->where('items.data.0.image', Storage::disk('public')->url($image->thumb_path)));

    $this->actingAs($user)
        ->get(route('collection.show', $item))
        ->assertInertia(fn (Assert $page) => $page->where('item.images.0.url', Storage::disk('public')->url($image->path)));
});

test('photos stored before thumbnails existed still show in the grid', function () {
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();
    $image = $item->images()->create(['path' => 'cards/old.jpg', 'side' => 'front', 'position' => 0]);

    $this->actingAs($user)
        ->get(route('collection.index'))
        ->assertInertia(fn (Assert $page) => $page->where('items.data.0.image', $image->url));
});

test('deleting a card removes its photo files and thumbnails', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();
    $this->actingAs($user)->post(route('collection.images.store', $item), ['images' => [UploadedFile::fake()->image('front.jpg')]]);
    $image = $item->images()->sole();

    $this->actingAs($user)->delete(route('collection.destroy', $item))->assertRedirect(route('collection.index'));

    Storage::disk('public')->assertMissing([$image->path, $image->thumb_path]);
});

test('a back photo sent with a new card becomes its back image', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $card = Card::factory()->create();

    $this->actingAs($user)
        ->post(route('collection.store'), [
            'card_id' => $card->id,
            'photo' => UploadedFile::fake()->image('front.jpg'),
            'back_photo' => UploadedFile::fake()->image('back.jpg'),
        ])
        ->assertSessionHasNoErrors();

    $images = $user->collectionItems()->sole()->images()->orderBy('position')->get();

    expect($images->pluck('side.value')->all())->toBe(['front', 'back']);
    Storage::disk('public')->assertExists($images->last()->path);
});

test('removing someone’s account keeps the cards they added', function () {
    $user = User::factory()->create();
    $item = CollectionItem::factory()->for($user)->create();

    $user->delete();

    expect($item->fresh())->not->toBeNull()
        ->and($item->fresh()->user_id)->toBeNull();
});

test('the sport filter lists only sports in the collection, with how many cards each has', function () {
    $user = User::factory()->create();
    $baseball = CardSet::factory()->create(['sport' => Sport::Baseball]);
    $hockey = CardSet::factory()->create(['sport' => Sport::Hockey]);
    CollectionItem::factory()->count(2)->for(Card::factory()->for($baseball))->create();
    CollectionItem::factory()->for(Card::factory()->for($hockey))->create();
    CollectionItem::factory()->for(Card::factory()->for(CardSet::factory()->create(['sport' => Sport::Golf])))->status(ItemStatus::Sold)->create();

    $this->actingAs($user)
        ->get(route('collection.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sports', [
                ['value' => 'baseball', 'label' => 'Baseball', 'count' => 2],
                ['value' => 'hockey', 'label' => 'Hockey', 'count' => 1],
            ]));
});
