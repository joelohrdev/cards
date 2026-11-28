<?php

namespace App\Http\Controllers\Catalog;

use App\Actions\Catalog\MergeCardSets;
use App\Http\Controllers\Controller;
use App\Models\CardSet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class SetMergeController extends Controller
{
    /**
     * Move every card in this set into another set, then delete this one.
     */
    public function store(Request $request, CardSet $set, MergeCardSets $mergeCardSets): RedirectResponse
    {
        $validated = $request->validate([
            'into' => ['required', 'integer', Rule::exists('card_sets', 'id'), Rule::notIn([$set->id])],
        ], [
            'into.required' => 'Choose the set to move these cards into.',
            'into.not_in' => 'Choose a different set.',
        ]);

        $into = $mergeCardSets->handle($set, CardSet::query()->whereKey($validated['into'])->firstOrFail());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Moved the cards into {$into->full_name}."]);

        return to_route('sets.show', $into);
    }
}
