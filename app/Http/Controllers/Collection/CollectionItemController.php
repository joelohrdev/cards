<?php

namespace App\Http\Controllers\Collection;

use App\Actions\Catalog\UpdateChecklistCard;
use App\Actions\Collection\SaveCollectionItem;
use App\Actions\Collection\StoreCardPhoto;
use App\Actions\Grading\PlaceNewItemsInGrading;
use App\Enums\GradingStatus;
use App\Enums\ImageSide;
use App\Enums\ItemStatus;
use App\Enums\Sport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collection\CollectionItemRequest;
use App\Http\Resources\CardResource;
use App\Http\Resources\CollectionItemResource;
use App\Models\Card;
use App\Models\CardSet;
use App\Models\CollectionItem;
use App\Models\EbayListing;
use App\Models\GradingSubmission;
use App\Models\ItemImage;
use App\Models\Player;
use App\Models\PriceComp;
use App\Support\CollectionItemSearch;
use App\Support\FormOptions;
use App\Support\StickerCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CollectionItemController extends Controller
{
    /**
     * How many of a player's other cards the card page shows before "See all".
     */
    private const int PLAYER_CARDS_SHOWN = 12;

    /**
     * Filters accepted by the collection browser.
     *
     * @var list<string>
     */
    public const array FILTER_KEYS = [
        'sport', 'year_from', 'year_to', 'set', 'player', 'team', 'tag', 'location', 'status', 'grader',
        'graded', 'rookie', 'autograph', 'memorabilia', 'numbered', 'min_value', 'max_value', 'has_image',
        'has_value', 'sort',
    ];

    /**
     * Browse and search the collection.
     */
    public function index(Request $request): Response
    {
        $query = (string) $request->string('q');
        $filters = array_filter($request->only(self::FILTER_KEYS), fn ($value): bool => $value !== null && $value !== '' && $value !== []);
        $search = new CollectionItemSearch($query, $filters);
        $builder = $search->builder();

        // select() replaces the search's collection_items.* columns, which MySQL rejects alongside aggregates.
        $totals = (clone $builder)->toBase()->reorder()->select(DB::raw(
            'count(*) as item_count, coalesce(sum(collection_items.estimated_value), 0) as total_value, coalesce(sum(collection_items.purchase_price), 0) as total_cost'
        ))->first();

        $items = $builder
            ->with(CollectionItemResource::LIST_RELATIONS)
            ->paginate(48)
            ->withQueryString()
            ->through(fn (CollectionItem $item): array => CollectionItemResource::make($item)->resolve());

        $ownedSets = CardSet::query()
            ->with('manufacturer')
            ->whereIn('id', CollectionItem::query()->join('cards', 'cards.id', '=', 'collection_items.card_id')->select('cards.card_set_id'))
            ->orderByDesc('year')
            ->orderBy('name')
            ->get()
            ->map(fn (CardSet $set): array => ['value' => (string) $set->id, 'label' => $set->full_name]);

        $sportCounts = CollectionItem::query()
            ->join('cards', 'cards.id', '=', 'collection_items.card_id')
            ->join('card_sets', 'card_sets.id', '=', 'cards.card_set_id')
            ->whereIn('collection_items.status', ItemStatus::inHand())
            ->groupBy('card_sets.sport')
            ->pluck(DB::raw('count(*)'), 'card_sets.sport');

        $ownedSports = collect(Sport::cases())
            ->filter(fn (Sport $sport): bool => $sportCounts->has($sport->value))
            ->map(fn (Sport $sport): array => ['value' => $sport->value, 'label' => $sport->label(), 'count' => (int) $sportCounts[$sport->value]])
            ->values();

        return Inertia::render('collection/index', [
            'items' => $items,
            'query' => $query,
            'filters' => (object) $filters,
            'parsed' => $search->parse(),
            'totals' => [
                'count' => (int) ($totals->item_count ?? 0),
                'value' => (int) ($totals->total_value ?? 0),
                'cost' => (int) ($totals->total_cost ?? 0),
            ],
            'sorts' => collect(CollectionItemSearch::SORTS)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values(),
            'sets' => $ownedSets,
            'sports' => $ownedSports,
            'options' => FormOptions::for(),
        ]);
    }

    /**
     * Show the add-a-card form.
     */
    public function create(Request $request): Response
    {
        $prefillCard = null;

        if ($request->filled('card')) {
            $card = Card::query()->with(['cardSet.manufacturer', 'cardSet.parallels', 'players', 'team'])->findOrFail($request->integer('card'));
            $prefillCard = [
                ...CardResource::make($card)->resolve(),
                'parallels' => $card->cardSet->parallels->sortBy('name')->map->only(['id', 'name', 'print_run'])->values(),
            ];
        }

        return Inertia::render('collection/create', [
            'options' => FormOptions::for(),
            'prefillCard' => $prefillCard,
            'gradingSubmissions' => GradingSubmission::query()
                ->open()
                ->withCount('collectionItems')
                ->latest()
                ->latest('id')
                ->get()
                ->map(fn (GradingSubmission $submission): array => [
                    'id' => $submission->id,
                    'grader' => $submission->grader->value,
                    'service_level' => $submission->service_level,
                    'reference' => $submission->reference,
                    'status' => $submission->status->value,
                    'status_label' => $submission->status->label(),
                    'is_sent' => $submission->isWithGrader(),
                    'items_count' => $submission->collection_items_count,
                ]),
            'nextStickerCode' => StickerCodes::next(),
            'gradingStatuses' => array_values(array_filter(
                GradingStatus::options(),
                fn (array $option): bool => ! in_array($option['value'], [GradingStatus::Preparing->value, GradingStatus::Completed->value], true),
            )),
        ]);
    }

    /**
     * Add one or more copies of a card to the collection.
     */
    public function store(CollectionItemRequest $request, SaveCollectionItem $saveCollectionItem, StoreCardPhoto $storeCardPhoto, PlaceNewItemsInGrading $placeInGrading): RedirectResponse
    {
        $data = $request->validated();
        $grading = $data['grading'] ?? null;
        unset($data['grading']);
        $quantity = (int) ($data['quantity'] ?? 1);
        $item = null;
        $added = collect();
        $stickerCodes = filled($data['sticker_code'] ?? null) ? StickerCodes::sequence($data['sticker_code'], $quantity) : [];

        for ($copy = 0; $copy < $quantity; $copy++) {
            $data['sticker_code'] = $stickerCodes[$copy] ?? null;
            $item = $saveCollectionItem->handle($request->user(), $data);
            $added->push($item);
            $data['card_id'] = $item->card_id;
            $data['parallel_id'] = $item->parallel_id;

            foreach (['photo' => ImageSide::Front, 'back_photo' => ImageSide::Back] as $field => $side) {
                if ($request->hasFile($field)) {
                    $storeCardPhoto->handle($item, $request->file($field), $side, $item->images()->count());
                }
            }
        }

        $message = $quantity > 1 ? "Added {$quantity} copies of {$item->title()}." : "Added {$item->title()}.";

        if ($grading !== null) {
            $submission = $placeInGrading->handle($request->user(), $added, $grading);
            $message .= $submission->isWithGrader()
                ? " Marked as sent to {$submission->grader->value}."
                : " Added to your {$submission->grader->value} cards going to send.";
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        if ($request->boolean('add_another')) {
            return to_route('collection.create');
        }

        return to_route('collection.show', $item);
    }

    /**
     * Show a single card in the collection.
     */
    public function show(Request $request, CollectionItem $item): Response
    {
        $item->load([...CollectionItemResource::LIST_RELATIONS, 'images', 'sale', 'card.cardSet.parallels']);

        $otherCopies = CollectionItem::query()
            ->where('card_id', $item->card_id)
            ->whereKeyNot($item->id)
            ->with(CollectionItemResource::LIST_RELATIONS)
            ->get()
            ->map(fn (CollectionItem $copy): array => CollectionItemResource::make($copy)->resolve());

        $playerCards = $item->card->players->map(function (Player $player) use ($item): array {
            $cards = CollectionItem::query()
                ->where('collection_items.card_id', '!=', $item->card_id)
                ->whereHas('card.players', fn ($players) => $players->whereKey($player->id));

            $total = $cards->clone()->count();

            if ($total === 0) {
                return ['player' => $player, 'total' => 0, 'items' => collect()];
            }

            // Copies of one card fill a single slot, so the limit counts distinct cards and every copy comes along.
            $shownCards = $cards->clone()
                ->join('cards', 'cards.id', '=', 'collection_items.card_id')
                ->join('card_sets', 'card_sets.id', '=', 'cards.card_set_id')
                ->groupBy('collection_items.card_id', 'collection_items.parallel_id')
                ->orderByRaw('min(card_sets.year)')
                ->orderByRaw('min(cards.sort_order)')
                ->limit(self::PLAYER_CARDS_SHOWN)
                ->toBase()
                ->select('collection_items.card_id', 'collection_items.parallel_id')
                ->get();

            return [
                'player' => ['id' => $player->id, 'name' => $player->name],
                'total' => $total,
                'items' => $cards
                    ->select('collection_items.*')
                    ->join('cards', 'cards.id', '=', 'collection_items.card_id')
                    ->join('card_sets', 'card_sets.id', '=', 'cards.card_set_id')
                    ->where(fn ($shown) => $shownCards->each(fn (object $card) => $shown->orWhere(fn ($copy) => $copy
                        ->where('collection_items.card_id', $card->card_id)
                        ->where('collection_items.parallel_id', $card->parallel_id))))
                    ->orderBy('card_sets.year')
                    ->orderBy('cards.sort_order')
                    ->orderBy('collection_items.id')
                    ->with(CollectionItemResource::LIST_RELATIONS)
                    ->get()
                    ->map(fn (CollectionItem $copy): array => CollectionItemResource::make($copy)->resolve()),
            ];
        })->filter(fn (array $group): bool => $group['total'] > 0)->values();

        $comps = PriceComp::query()
            ->where('card_id', $item->card_id)
            ->with('parallel')
            ->latest('sold_on')
            ->limit(25)
            ->get()
            ->map(fn (PriceComp $comp): array => [
                'id' => $comp->id,
                'price' => $comp->price,
                'sold_on' => $comp->sold_on->toDateString(),
                'grader' => $comp->grader?->value,
                'grade' => $comp->grade,
                'parallel' => $comp->parallel?->name,
                'source' => $comp->source,
                'url' => $comp->url,
                'notes' => $comp->notes,
                'matches_item' => $comp->parallel_id === $item->parallel_id
                    && $comp->grader === $item->grader
                    && $comp->grade === $item->grade,
            ]);

        return Inertia::render('collection/show', [
            'item' => CollectionItemResource::make($item)->resolve(),
            'parallels' => $item->card->cardSet->parallels->map->only(['id', 'name', 'print_run'])->values(),
            'otherCopies' => $otherCopies,
            'playerCards' => $playerCards,
            'comps' => $comps,
            'sale' => $item->sale ? [
                'id' => $item->sale->id,
                'platform' => $item->sale->platform->label(),
                'sold_on' => $item->sale->sold_on->toDateString(),
                'sale_price' => $item->sale->sale_price,
                'fees' => $item->sale->fees,
                'shipping_cost' => $item->sale->shipping_cost,
                'net' => $item->sale->netProceeds(),
                'buyer' => $item->sale->buyer,
            ] : null,
            'listings' => $item->ebayListings()->latest()->get()->map(fn (EbayListing $listing): array => [
                'id' => $listing->id,
                'title' => $listing->title,
                'price' => $listing->price,
                'status' => $listing->status->value,
                'url' => $listing->url(),
                'published_at' => $listing->published_at?->toIso8601String(),
                'error' => $listing->error,
            ]),
            'gradingSubmissions' => $item->gradingSubmissions()->latest('grading_submissions.created_at')->get()->map(fn (GradingSubmission $submission): array => [
                ...$submission->progress(),
                'id' => $submission->id,
                'grader' => $submission->grader->value,
                'service_level' => $submission->service_level,
                'reference' => $submission->reference,
                'is_completed' => $submission->isCompleted(),
                'resulting_grade' => $submission->getRelation('pivot')->resulting_grade,
            ]),
            'options' => FormOptions::for(),
        ]);
    }

    /**
     * Show the edit form.
     */
    public function edit(Request $request, CollectionItem $item): Response
    {
        $item->load([...CollectionItemResource::LIST_RELATIONS, 'card.cardSet.parallels']);

        return Inertia::render('collection/edit', [
            'item' => CollectionItemResource::make($item)->resolve(),
            'otherCopies' => $item->card->collectionItems()->whereKeyNot($item->id)->count(),
            'parallels' => $item->card->cardSet->parallels->map->only(['id', 'name', 'print_run'])->values(),
            'options' => FormOptions::for(),
        ]);
    }

    /**
     * Update a card in the collection.
     */
    public function update(CollectionItemRequest $request, CollectionItem $item, SaveCollectionItem $saveCollectionItem, UpdateChecklistCard $updateChecklistCard): RedirectResponse
    {
        $data = $request->validated();
        $cardDetails = Arr::pull($data, 'card_details');
        $linkedCardId = $item->card_id;

        DB::transaction(function () use ($request, $data, $item, $cardDetails, $linkedCardId, $saveCollectionItem, $updateChecklistCard): void {
            $saveCollectionItem->handle($request->user(), $data, $item);

            // Checklist details are for the card the copy was on; a copy moved to another card leaves them.
            if (is_array($cardDetails) && $item->card_id === $linkedCardId) {
                $updateChecklistCard->handle($item->card, $cardDetails);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Card updated.']);

        return to_route('collection.show', $item);
    }

    /**
     * Remove a card from the collection.
     */
    public function destroy(CollectionItem $item): RedirectResponse
    {
        $paths = $item->images()->get()->flatMap->files()->all();
        $item->delete();
        ItemImage::disk()->delete($paths);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Card deleted.']);

        return to_route('collection.index');
    }
}
