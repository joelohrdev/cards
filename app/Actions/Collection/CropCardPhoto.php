<?php

namespace App\Actions\Collection;

use App\Models\ItemImage;
use App\Services\CardIdentification\CardIdentificationFailed;
use App\Services\CardIdentification\CardLocator;

/**
 * Crops a card photo tight to the card, keeping the uploaded photo so the crop can be undone.
 *
 * Claude finds the card's edges in a smaller copy of the photo; the crop keeps a thin margin
 * around them so a box that's slightly off never shaves the card. A box that doesn't look like
 * a card leaves the photo alone.
 */
class CropCardPhoto
{
    /** Longest edge of the copy sent to Claude, which scales larger images down to about this anyway. */
    private const int PREVIEW_EDGE = 1568;

    /** Space kept around the card, as a share of its longer side. */
    private const float MARGIN = 0.015;

    /** Narrowest and widest a card's short side can be against its long side (a standard card is 0.71). */
    private const float MIN_CARD_RATIO = 0.5;

    private const float MAX_CARD_RATIO = 0.9;

    /** A card filling less of the photo than this is more likely a misread than a far-off card. */
    private const float MIN_CARD_SHARE = 0.03;

    /** A crop keeping more of the photo than this isn't worth making. */
    private const float MAX_CROP_SHARE = 0.92;

    public function __construct(
        private CardLocator $cardLocator,
        private StoreCardPhoto $storeCardPhoto,
    ) {}

    /**
     * Crop the uploaded photo to its card, replacing any earlier crop.
     *
     * @return 'cropped'|'no_card'|'already_tight'|'unreadable'
     *
     * @throws CardIdentificationFailed
     */
    public function handle(ItemImage $image): string
    {
        $disk = ItemImage::disk();
        $sourcePath = $image->original_path ?? $image->path;
        $contents = $disk->get($sourcePath);
        $photo = $contents === null ? null : StoreCardPhoto::decodeStored($contents);

        if ($photo === null) {
            $image->update(['crop_checked_at' => now()]);

            return 'unreadable';
        }

        $width = imagesx($photo);
        $height = imagesy($photo);
        $scale = min(1, self::PREVIEW_EDGE / max($width, $height));
        $previewWidth = max(1, (int) round($width * $scale));
        $previewHeight = max(1, (int) round($height * $scale));
        $preview = StoreCardPhoto::encode($photo, self::PREVIEW_EDGE, 80);

        $box = $this->cardLocator->locate($preview, 'image/webp', $previewWidth, $previewHeight);
        $crop = $box === null ? null : $this->cropArea($box, $width / $previewWidth, $height / $previewHeight, $width, $height);

        if ($crop === null || self::MAX_CROP_SHARE * $width * $height < $crop['width'] * $crop['height']) {
            $image->update(['crop_checked_at' => now()]);

            return $crop === null ? 'no_card' : 'already_tight';
        }

        $cropped = imagecrop($photo, ['x' => $crop['x'], 'y' => $crop['y'], 'width' => $crop['width'], 'height' => $crop['height']]);

        if ($cropped === false) {
            $image->update(['crop_checked_at' => now()]);

            return 'unreadable';
        }

        $replaced = $image->isCropped() ? [$image->path, $image->thumb_path] : [$image->thumb_path];

        $image->update([
            ...$this->storeCardPhoto->putVersions($cropped, dirname($sourcePath)),
            'original_path' => $sourcePath,
            'crop_checked_at' => now(),
        ]);

        $disk->delete(array_values(array_filter($replaced)));

        return 'cropped';
    }

    /**
     * Go back to the photo as uploaded.
     */
    public function restore(ItemImage $image): void
    {
        if (! $image->isCropped()) {
            return;
        }

        $disk = ItemImage::disk();
        $original = (string) $image->original_path;
        $contents = $disk->get($original);
        $photo = $contents === null ? null : StoreCardPhoto::decodeStored($contents);
        $replaced = array_values(array_filter([$image->path, $image->thumb_path]));

        $image->update([
            'path' => $original,
            'thumb_path' => $photo === null ? null : $this->storeCardPhoto->putThumbnail($photo, $original),
            'original_path' => null,
        ]);

        $disk->delete($replaced);
    }

    /**
     * The area to keep, in the full photo's pixels, or null when the box doesn't look like a card.
     *
     * @param  array{left: int, top: int, right: int, bottom: int}  $box  In the preview's pixels.
     * @return array{x: int, y: int, width: int, height: int}|null
     */
    private function cropArea(array $box, float $scaleX, float $scaleY, int $width, int $height): ?array
    {
        $left = $box['left'] * $scaleX;
        $top = $box['top'] * $scaleY;
        $cardWidth = ($box['right'] - $box['left']) * $scaleX;
        $cardHeight = ($box['bottom'] - $box['top']) * $scaleY;
        $ratio = min($cardWidth, $cardHeight) / max($cardWidth, $cardHeight);

        if ($ratio < self::MIN_CARD_RATIO || $ratio > self::MAX_CARD_RATIO || $cardWidth * $cardHeight < self::MIN_CARD_SHARE * $width * $height) {
            return null;
        }

        $margin = self::MARGIN * max($cardWidth, $cardHeight);
        $x = max(0, (int) floor($left - $margin));
        $y = max(0, (int) floor($top - $margin));

        return [
            'x' => $x,
            'y' => $y,
            'width' => min($width, (int) ceil($left + $cardWidth + $margin)) - $x,
            'height' => min($height, (int) ceil($top + $cardHeight + $margin)) - $y,
        ];
    }
}
