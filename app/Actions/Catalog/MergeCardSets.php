<?php

namespace App\Actions\Catalog;

use App\Models\Card;
use App\Models\CardSet;
use App\Models\CollectionItem;
use App\Models\Parallel;
use App\Models\PriceComp;
use App\Models\WantListEntry;
use App\Support\ExistingNames;
use Illuminate\Support\Facades\DB;

/**
 * Fold a set into another: its cards, parallels, copies, comps and want list entries move to
 * the other set, and the emptied set is deleted. For a set that was really a subset of the
 * other ("1968 Topps All-Star" inside 1968 Topps), its name becomes the subset of each card
 * that has none.
 *
 * A card whose number the other set already has joins that card instead of being moved.
 */
class MergeCardSets
{
    public function __construct(private ExistingNames $existingNames) {}

    public function handle(CardSet $from, CardSet $into): CardSet
    {
        return DB::transaction(function () use ($from, $into): CardSet {
            $parallelIds = $from->parallels()->get()
                ->mapWithKeys(fn (Parallel $parallel): array => [$parallel->id => $this->moveParallel($parallel, $into)->id])
                ->all();
            $subset = $this->existingNames->spelling('subset', ExistingNames::setNameWithoutFiller($from->name));

            $from->cards()->with('players')->get()->each(function (Card $card) use ($into, $subset, $parallelIds): void {
                $this->moveCard($card, $into, $subset, $parallelIds);
            });

            $from->delete();

            return $into;
        });
    }

    /**
     * The parallel in the other set: its same-named parallel, or this one moved over.
     */
    private function moveParallel(Parallel $parallel, CardSet $into): Parallel
    {
        $existing = $this->existingNames->parallel($into->id, $parallel->name);

        if ($existing === null) {
            $parallel->update(['card_set_id' => $into->id]);

            return $parallel;
        }

        if ($existing->print_run === null && $parallel->print_run !== null) {
            $existing->update(['print_run' => $parallel->print_run]);
        }

        return $existing;
    }

    /**
     * @param  array<int, int>  $parallelIds  Old parallel ID => its parallel in the other set.
     */
    private function moveCard(Card $card, CardSet $into, ?string $subset, array $parallelIds): void
    {
        $target = Card::query()->where('card_set_id', $into->id)->where('number', $card->number)->first();

        if ($target === null) {
            $card->update([
                'card_set_id' => $into->id,
                'subset' => $card->subset ?? $subset,
            ]);
            $target = $card;
        } else {
            $this->fillGaps($target, $card, $subset);
        }

        foreach ($parallelIds as $oldId => $newId) {
            foreach ([CollectionItem::class, PriceComp::class] as $model) {
                $model::query()->where('card_id', $card->id)->where('parallel_id', $oldId)->update(['parallel_id' => $newId]);
            }

            WantListEntry::query()->where('card_id', $card->id)->where('parallel_id', $oldId)->update(['parallel_id' => $newId]);
        }

        if ($target->is($card)) {
            return;
        }

        CollectionItem::query()->where('card_id', $card->id)->update(['card_id' => $target->id]);
        PriceComp::query()->where('card_id', $card->id)->update(['card_id' => $target->id]);

        WantListEntry::query()->where('card_id', $card->id)->get()->each(function (WantListEntry $entry) use ($target): void {
            $alreadyWanted = WantListEntry::query()
                ->where('card_id', $target->id)
                ->where('user_id', $entry->user_id)
                ->where('parallel_id', $entry->parallel_id)
                ->exists();

            $alreadyWanted ? $entry->delete() : $entry->update(['card_id' => $target->id]);
        });

        $card->delete();
    }

    /**
     * Details the other set's card is missing, taken from the card joining it.
     */
    private function fillGaps(Card $target, Card $card, ?string $subset): void
    {
        $target->subset ??= $card->subset ?? $subset;
        $target->team_id ??= $card->team_id;
        $target->print_run ??= $card->print_run;

        foreach (['is_rookie', 'is_autograph', 'is_memorabilia', 'is_short_print'] as $flag) {
            $target->{$flag} = $target->{$flag} || $card->{$flag};
        }

        $target->save();

        if (! $target->players()->exists()) {
            $target->players()->sync($card->players->modelKeys());
        }
    }
}
