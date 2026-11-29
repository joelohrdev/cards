<?php

namespace App\Jobs;

use App\Actions\Collection\CropCardPhoto;
use App\Models\ItemImage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Crops a newly uploaded photo to its card, once.
 */
class CropPhotoToCard implements ShouldQueue
{
    use Queueable;

    /**
     * Kept below the database queue's 90 second `retry_after`.
     */
    public int $timeout = 80;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120];

    /**
     * A photo deleted before its turn has nothing left to crop.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public ItemImage $image) {}

    public function handle(CropCardPhoto $cropCardPhoto): void
    {
        if ($this->image->crop_checked_at !== null) {
            return;
        }

        $cropCardPhoto->handle($this->image);
    }
}
