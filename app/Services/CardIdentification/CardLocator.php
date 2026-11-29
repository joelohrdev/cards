<?php

namespace App\Services\CardIdentification;

use JsonException;

/**
 * Asks Claude where the card sits in a photo, so the photo can be cropped tight to it.
 *
 * The answer is a box in the pixels of the image sent, around the card's own edges rather than
 * the holder, slab or mat around it.
 *
 * @phpstan-type CardBox array{left: int, top: int, right: int, bottom: int}
 */
class CardLocator
{
    private const string PROMPT = <<<'TEXT'
        This photo of a trading card is %d pixels wide and %d pixels tall. Find the box around the
        card itself: the outer edges of the printed cardboard card. Leave out the plastic holder,
        top loader, magnetic case or grading slab around it, and the mat or table behind it.

        Give left, top, right and bottom in pixels of this image, measured from its top-left
        corner. Be precise: the box should touch the card's edges on all four sides. When the
        card is tilted, give the smallest box that holds all of it.

        Set found to false, with every edge 0, when there isn't exactly one card clearly in view.
        TEXT;

    public function __construct(private AnthropicMessages $messages) {}

    public function isConfigured(): bool
    {
        return $this->messages->isConfigured();
    }

    /**
     * Find the card in a photo.
     *
     * @return CardBox|null The card's box in the photo's pixels, or null when no single card is clearly in it.
     *
     * @throws CardIdentificationFailed
     */
    public function locate(string $photo, string $mediaType, int $width, int $height): ?array
    {
        $reply = $this->messages->structured([
            AnthropicMessages::imageBlock($photo, $mediaType),
            ['type' => 'text', 'text' => sprintf(self::PROMPT, $width, $height)],
        ], self::schema(), maxTokens: 1024);

        return self::normalize($reply, $width, $height);
    }

    /**
     * Read the model's JSON into a box that lies within the photo, or null when it found no card.
     *
     * @return CardBox|null
     *
     * @throws CardIdentificationFailed
     */
    public static function normalize(string $json, int $width, int $height): ?array
    {
        try {
            $data = json_decode(trim($json), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new CardIdentificationFailed('The model did not return valid JSON.', previous: $exception);
        }

        if (! is_array($data) || ($data['found'] ?? false) !== true) {
            return null;
        }

        $edge = fn (string $key, int $max): ?int => is_int($data[$key] ?? null) || is_float($data[$key] ?? null)
            ? max(0, min($max, (int) round($data[$key])))
            : null;

        $box = [
            'left' => $edge('left', $width),
            'top' => $edge('top', $height),
            'right' => $edge('right', $width),
            'bottom' => $edge('bottom', $height),
        ];

        if (in_array(null, $box, true) || $box['right'] <= $box['left'] || $box['bottom'] <= $box['top']) {
            return null;
        }

        return $box;
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $properties = [
            'found' => ['type' => 'boolean'],
            'left' => ['type' => 'integer'],
            'top' => ['type' => 'integer'],
            'right' => ['type' => 'integer'],
            'bottom' => ['type' => 'integer'],
        ];

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }
}
