<?php

namespace App\Http\Controllers\Collection;

use App\Actions\Collection\CropCardPhoto;
use App\Http\Controllers\Controller;
use App\Models\CollectionItem;
use App\Models\ItemImage;
use App\Services\CardIdentification\CardIdentificationFailed;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class ItemImageCropController extends Controller
{
    /**
     * Crop a photo tight to its card now, starting again from the uploaded photo.
     */
    public function store(CollectionItem $item, ItemImage $image, CropCardPhoto $cropCardPhoto): RedirectResponse
    {
        abort_unless($image->collection_item_id === $item->id, 404);

        try {
            $outcome = $cropCardPhoto->handle($image);
        } catch (CardIdentificationFailed $exception) {
            report($exception);
            $outcome = 'failed';
        }

        Inertia::flash('toast', match ($outcome) {
            'cropped' => ['type' => 'success', 'message' => 'Cropped to the card.'],
            'already_tight' => ['type' => 'success', 'message' => 'The photo is already close to the card.'],
            'no_card' => ['type' => 'error', 'message' => 'Couldn’t find the card in this photo.'],
            'unreadable' => ['type' => 'error', 'message' => 'Couldn’t open this photo.'],
            default => ['type' => 'error', 'message' => 'Couldn’t reach the photo reader. Try again in a minute.'],
        });

        return back();
    }

    /**
     * Go back to the photo as uploaded.
     */
    public function destroy(CollectionItem $item, ItemImage $image, CropCardPhoto $cropCardPhoto): RedirectResponse
    {
        abort_unless($image->collection_item_id === $item->id, 404);

        $cropCardPhoto->restore($image);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Showing the photo as uploaded.']);

        return back();
    }
}
