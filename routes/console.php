<?php

use App\Actions\Catalog\MergeCardSets;
use App\Actions\Collection\CaptureValueSnapshot;
use App\Actions\Collection\CropCardPhoto;
use App\Actions\Collection\RecheckCardFromPhotos;
use App\Enums\UserRole;
use App\Models\CardSet;
use App\Models\CollectionItem;
use App\Models\EbayAccount;
use App\Models\ItemImage;
use App\Models\User;
use App\Services\CardIdentification\CardIdentificationFailed;
use App\Services\CardIdentification\CardIdentifier;
use App\Services\CardIdentification\CardLocator;
use App\Services\Ebay\EbayException;
use App\Services\Ebay\OrderSync;
use App\Support\ExistingNames;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('cards:snapshot-values', function (CaptureValueSnapshot $captureValueSnapshot) {
    $captureValueSnapshot->handle();

    $this->info('Captured the collection value snapshot.');
})->purpose('Record the collection\'s total value for the value-over-time chart');

Artisan::command('cards:create-user {email} {name} {--password=}', function (string $email, string $name) {
    $option = $this->option('password');
    $password = is_string($option) && $option !== '' ? $option : Str::password(16);

    $user = User::query()->firstOrNew(['email' => $email]);
    $user->forceFill([
        'name' => $name,
        'password' => Hash::make($password),
        'email_verified_at' => $user->email_verified_at ?? now(),
    ]);

    // Without an admin nobody can invite the other users, so the first account becomes one.
    if (! User::query()->where('role', UserRole::Admin)->exists()) {
        $user->role = UserRole::Admin;
    }

    $user->save();

    $this->info("Account ready for {$email}".($user->isAdmin() ? ' (admin).' : '.'));

    if (! $this->option('password')) {
        $this->line("Temporary password: {$password}");
    }
})->purpose('Create (or reset the password for) a collector account');

Schedule::command('cards:snapshot-values')->dailyAt('23:30')->withoutOverlapping();

Artisan::command('cards:sync-ebay-orders', function (OrderSync $orderSync) {
    EbayAccount::query()->lazyById()->each(function (EbayAccount $account) use ($orderSync): void {
        try {
            $recorded = $orderSync->sync($account);
            $this->info("eBay account {$account->id}: recorded {$recorded} new sales.");
        } catch (EbayException $exception) {
            report($exception);
            $this->error("eBay account {$account->id}: {$exception->getMessage()}");
        }
    });
})->purpose('Record sales for paid eBay orders of listed cards');

Schedule::command('cards:sync-ebay-orders')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('cards:recheck-photos {--apply : Move the copies; without it, only list what would change} {--card=* : Only copies of these checklist card IDs} {--item=* : Only these copy IDs} {--from= : Start at this copy ID, to pick up a run that stopped}', function (RecheckCardFromPhotos $recheck, CardIdentifier $identifier) {
    if (! $identifier->isConfigured()) {
        $this->error('Photo identification isn’t set up. Add ANTHROPIC_API_KEY to the .env file.');

        return 1;
    }

    $apply = (bool) $this->option('apply');
    $cardIds = $this->option('card');
    $itemIds = $this->option('item');
    $fromId = $this->option('from');
    $copies = CollectionItem::query()
        ->has('images')
        ->with(['card.cardSet.manufacturer', 'parallel'])
        ->when($cardIds !== [], fn ($items) => $items->whereIn('card_id', $cardIds))
        ->when($itemIds !== [], fn ($items) => $items->whereKey($itemIds))
        ->when(is_numeric($fromId), fn ($items) => $items->where('id', '>=', (int) $fromId));

    $this->info(($apply ? 'Rechecking' : 'Dry run: rechecking').' '.$copies->count().' copies with photos.');
    $counts = [];

    $copies->lazyById()->each(function (CollectionItem $item) use ($recheck, $apply, &$counts): void {
        $linkedTo = RecheckCardFromPhotos::cardLabel($item->card);
        $result = $recheck->handle($item, $apply);
        $counts[$result['outcome']] = ($counts[$result['outcome']] ?? 0) + 1;

        match ($result['outcome']) {
            'would_move' => $this->line("Copy {$item->id}: {$linkedTo} → <comment>{$result['target']}</comment>"),
            'moved' => $this->line("Copy {$item->id}: {$linkedTo} → <info>{$result['target']}</info>"),
            'unsure' => $this->line("Copy {$item->id}: {$linkedTo} — photos unclear (read: ".($result['reading'] ?: 'nothing').'), left alone'),
            'unreadable' => $this->warn("Copy {$item->id}: {$linkedTo} — couldn’t read the photos, left alone"),
            default => null,
        };
    });

    $this->newLine();
    $this->table(['Result', 'Copies'], collect([
        'correct' => 'Already on the right card',
        'would_move' => 'Would move',
        'moved' => 'Moved',
        'unsure' => 'Photos unclear, left alone',
        'unreadable' => 'Couldn’t read, left alone',
    ])->filter(fn (string $label, string $outcome): bool => isset($counts[$outcome]))
        ->map(fn (string $label, string $outcome): array => [$label, $counts[$outcome]])
        ->values()
        ->all());

    if (! $apply && isset($counts['would_move'])) {
        $this->info('Run again with --apply to move them.');
    }

    return 0;
})->purpose('Read each copy\'s photos again with AI and move copies linked to the wrong checklist card');

Artisan::command('cards:merge-set {from : The set to empty, by ID or full name as the site shows it} {into : The set to move its cards into} {--apply : Merge; without it, only show what would happen}', function (string $from, string $into, MergeCardSets $mergeCardSets) {
    /**
     * The one set an ID or full name ("1968 Topps", "1960 Topps Baseball") points to. An exact
     * name wins; otherwise "Base" or the sport's name in a set name counts as no name, and the
     * set with no name is the one meant.
     */
    $find = function (string $search): ?CardSet {
        if (ctype_digit($search)) {
            return CardSet::query()->with('manufacturer')->find((int) $search);
        }

        $sets = CardSet::query()->with('manufacturer')->get();
        $exact = $sets->filter(fn (CardSet $set): bool => ExistingNames::key($set->full_name) === ExistingNames::key($search));
        $mainSetKey = fn (CardSet $set): string => ExistingNames::key(implode(' ', [$set->season ?? $set->year, $set->manufacturer?->name, ExistingNames::setNameWithoutFiller($set->name)]));
        $searchKey = ExistingNames::key($search);

        foreach (ExistingNames::SET_NAME_FILLER as $filler) {
            if (str_ends_with($searchKey, $filler) && $searchKey !== $filler) {
                $searchKey = substr($searchKey, 0, -strlen($filler));

                break;
            }
        }

        $matches = $exact->isNotEmpty() ? $exact : $sets->filter(fn (CardSet $set): bool => $mainSetKey($set) === $searchKey);
        $unnamed = $matches->filter(fn (CardSet $set): bool => $set->name === '');

        // Of "1968 Topps" and "1968 Topps Baseball", a loose "1968 Topps Base" means the plain one.
        if ($exact->isEmpty() && $matches->count() > 1 && $unnamed->count() === 1) {
            $matches = $unnamed;
        }

        if ($matches->count() > 1) {
            $this->error("More than one set is called “{$search}”. Use its ID instead:");
            $matches->each(fn (CardSet $set) => $this->line("  {$set->id}: {$set->full_name} ({$set->sport->value}, {$set->cards()->count()} cards)"));

            return null;
        }

        if ($matches->isEmpty()) {
            $this->error("No set is called “{$search}”.");
        }

        return $matches->first();
    };

    $fromSet = $find($from);
    $intoSet = $find($into);

    if ($fromSet === null || $intoSet === null) {
        return 1;
    }

    if ($fromSet->is($intoSet)) {
        $this->error('Those are the same set.');

        return 1;
    }

    $cardCount = $fromSet->cards()->count();
    $copyCount = CollectionItem::query()->whereIn('card_id', $fromSet->cards()->select('id'))->count();
    $joining = $fromSet->cards()->whereIn('number', $intoSet->cards()->select('number'))->count();
    $summary = "{$fromSet->full_name} (ID {$fromSet->id}) → {$intoSet->full_name} (ID {$intoSet->id}): {$cardCount} cards, {$copyCount} copies"
        .($joining > 0 ? ", {$joining} joining a card already in {$intoSet->full_name}" : '');

    if (! $this->option('apply')) {
        $this->line("Would move {$summary}.");
        $this->info('Run again with --apply to merge.');

        return 0;
    }

    $mergeCardSets->handle($fromSet, $intoSet);
    $this->info("Moved {$summary}. {$fromSet->full_name} is deleted.");

    return 0;
})->purpose('Move every card in one set into another set and delete the emptied set');

Artisan::command('cards:crop-photos {--limit= : Stop after this many photos, to try it on a few first} {--image=* : Only these photo IDs} {--redo : Crop again photos already cropped or checked} {--from= : Start at this photo ID, to pick up a run that stopped}', function (CropCardPhoto $cropCardPhoto, CardLocator $cardLocator) {
    if (! $cardLocator->isConfigured()) {
        $this->error('Photo reading isn’t set up. Add ANTHROPIC_API_KEY to the .env file.');

        return 1;
    }

    $imageIds = $this->option('image');
    $fromId = $this->option('from');
    $limit = $this->option('limit');
    $photos = ItemImage::query()
        ->when(! $this->option('redo'), fn ($images) => $images->whereNull('crop_checked_at'))
        ->when($imageIds !== [], fn ($images) => $images->whereKey($imageIds))
        ->when(is_numeric($fromId), fn ($images) => $images->where('id', '>=', (int) $fromId))
        ->orderBy('id')
        ->when(is_numeric($limit), fn ($images) => $images->limit((int) $limit));

    $this->info('Cropping '.$photos->count().' photos to their cards.');
    $counts = [];

    $photos->get()->each(function (ItemImage $image) use ($cropCardPhoto, &$counts): void {
        try {
            $outcome = $cropCardPhoto->handle($image);
        } catch (CardIdentificationFailed $exception) {
            report($exception);
            $outcome = 'failed';
        }

        $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;

        match ($outcome) {
            'cropped' => $this->line("Photo {$image->id} (copy {$image->collection_item_id}): <info>cropped</info> {$image->url}"),
            'no_card' => $this->line("Photo {$image->id} (copy {$image->collection_item_id}): no card found, left alone"),
            'already_tight' => $this->line("Photo {$image->id} (copy {$image->collection_item_id}): already close to the card, left alone"),
            'unreadable' => $this->warn("Photo {$image->id} (copy {$image->collection_item_id}): couldn’t open the photo, left alone"),
            default => $this->warn("Photo {$image->id} (copy {$image->collection_item_id}): couldn’t reach Claude, left for the next run"),
        };
    });

    $this->newLine();
    $this->table(['Result', 'Photos'], collect([
        'cropped' => 'Cropped',
        'already_tight' => 'Already close to the card',
        'no_card' => 'No card found',
        'unreadable' => 'Couldn’t open',
        'failed' => 'Couldn’t reach Claude',
    ])->filter(fn (string $label, string $outcome): bool => isset($counts[$outcome]))
        ->map(fn (string $label, string $outcome): array => [$label, $counts[$outcome]])
        ->values()
        ->all());

    return 0;
})->purpose('Crop card photos tight to the card with AI, keeping each uploaded photo to undo it');
