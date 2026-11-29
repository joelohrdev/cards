<?php

namespace App\Http\Controllers\Collection;

use App\Enums\CopyGrade;
use App\Http\Controllers\Controller;
use App\Models\CollectionItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CopyGradeController extends Controller
{
    /**
     * Give a copy a letter grade against the other copies of its card, or clear it.
     */
    public function __invoke(Request $request, CollectionItem $item): RedirectResponse
    {
        $validated = $request->validate([
            'copy_grade' => ['nullable', Rule::enum(CopyGrade::class)],
        ]);

        $item->update(['copy_grade' => $validated['copy_grade'] ?? null]);

        return back();
    }
}
