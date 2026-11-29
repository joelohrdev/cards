<?php

namespace App\Services\CardIdentification;

use App\Enums\Grader;
use App\Enums\Sport;
use Illuminate\Http\UploadedFile;
use JsonException;

/**
 * Asks Claude (Anthropic Messages API) what sports card is in a photo.
 *
 * The reply is constrained to a JSON schema, but every field is validated and normalized
 * server-side anyway, since a refusal or truncated reply can still break the schema.
 *
 * @phpstan-type CardReading array{sport: string|null, year: int|null, manufacturer: string|null, set_name: string|null, subset: string|null, number: string|null, name: string|null, team: string|null, parallel: string|null, serial_number: int|null, print_run: int|null, is_rookie: bool, is_autograph: bool, is_memorabilia: bool, is_graded: bool, grader: string|null, grade: string|null, cert_number: string|null, confidence: string}
 */
class CardIdentifier
{
    private const string PROMPT = <<<'TEXT'
        Identify the trading card in these photos for a collector's inventory. The first photo is
        the card's front; a second photo, when present, is the same card's back.

        Read what is printed on the card (front and back) and on any grading slab label. The back
        usually carries the card number, the copyright year, the manufacturer and the set's name. Fill each
        field only with what you can see or are confident about from the card's design; use null
        when unsure rather than guessing.

        - year: the set's year (for a season like 2023-24, the first year).
        - manufacturer: the company, e.g. "Topps", "Panini", "Upper Deck".
        - set_name: the product without year or manufacturer, e.g. "Chrome", "Prizm", "Series 1".
          Use null for a manufacturer's main set of the year (1968 Topps, 1987 Fleer), never "Base"
          or the sport's name. A subset printed inside that set (All-Star, League Leaders, World
          Series, Rookie Stars, The Sporting News All-Star Selection) isn't a set: put it in subset.
        - subset: the subset or insert name printed on the card, if any.
        - number: the card number as printed, without "#".
        - name: the player or subject named on the card.
        - parallel: the parallel or refractor name if it isn't the base card, e.g. "Silver", "Gold Refractor".
        - serial_number / print_run: from a stamp like "12/99" (serial 12, print run 99).
        - is_graded, grader, grade, cert_number: from a grading slab label if the card is slabbed.
        - confidence: how sure you are of the card's identity overall.
        TEXT;

    public function __construct(private AnthropicMessages $messages) {}

    public function isConfigured(): bool
    {
        return $this->messages->isConfigured();
    }

    /**
     * Identify the card from a photo of its front and, optionally, its back.
     *
     * @return CardReading
     *
     * @throws CardIdentificationFailed
     */
    public function identify(UploadedFile $front, ?UploadedFile $back = null): array
    {
        $photos = array_map(
            fn (UploadedFile $photo): array => AnthropicMessages::imageBlock((string) $photo->get(), $photo->getMimeType()),
            array_filter([$front, $back]),
        );

        return self::normalize($this->messages->structured([...$photos, ['type' => 'text', 'text' => self::PROMPT]], self::schema()));
    }

    /**
     * Validate the model's JSON and coerce every field into the suggestion shape.
     *
     * @return CardReading
     *
     * @throws CardIdentificationFailed
     */
    public static function normalize(string $json): array
    {
        try {
            $data = json_decode(trim($json), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new CardIdentificationFailed('The model did not return valid JSON.', previous: $exception);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new CardIdentificationFailed('The model did not return a JSON object.');
        }

        $text = function (string $key, int $max = 120) use ($data): ?string {
            $value = $data[$key] ?? null;

            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return null;
            }

            $value = trim((string) $value);

            return $value === '' || strtolower($value) === 'null' ? null : mb_substr($value, 0, $max);
        };

        $integer = function (string $key, int $min, int $max) use ($data): ?int {
            $value = $data[$key] ?? null;

            if (is_string($value) && ctype_digit(trim($value))) {
                $value = (int) trim($value);
            }

            return is_int($value) && $value >= $min && $value <= $max ? $value : null;
        };

        $boolean = fn (string $key): bool => ($data[$key] ?? false) === true;

        $sport = $text('sport');
        $grader = $text('grader');
        $isGraded = $boolean('is_graded');
        $confidence = $text('confidence');
        $printRun = $integer('print_run', 1, 100000);
        $serialNumber = $integer('serial_number', 1, 100000);

        if ($serialNumber !== null && $printRun !== null && $serialNumber > $printRun) {
            $serialNumber = null;
        }

        $matchedGrader = $grader === null ? null : collect(Grader::cases())
            ->first(fn (Grader $case): bool => strcasecmp($case->value, $grader) === 0);

        return [
            'sport' => $sport === null ? null : Sport::tryFrom(strtolower($sport))?->value,
            'year' => $integer('year', 1860, (int) now()->year + 1),
            'manufacturer' => $text('manufacturer'),
            'set_name' => $text('set_name'),
            'subset' => $text('subset'),
            'number' => ($number = $text('number', 20)) === null ? null : ltrim($number, '#'),
            'name' => $text('name'),
            'team' => $text('team'),
            'parallel' => $text('parallel'),
            'serial_number' => $serialNumber,
            'print_run' => $printRun,
            'is_rookie' => $boolean('is_rookie'),
            'is_autograph' => $boolean('is_autograph'),
            'is_memorabilia' => $boolean('is_memorabilia'),
            'is_graded' => $isGraded,
            'grader' => $isGraded ? ($matchedGrader->value ?? ($grader === null ? null : Grader::Other->value)) : null,
            'grade' => $isGraded ? $text('grade', 20) : null,
            'cert_number' => $isGraded ? $text('cert_number', 30) : null,
            'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : 'low',
        ];
    }

    /**
     * JSON schema for the model's answer. Structured outputs require every property listed in
     * `required` and `additionalProperties: false`.
     *
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $nullable = fn (array $schema): array => ['anyOf' => [$schema, ['type' => 'null']]];
        $string = $nullable(['type' => 'string']);
        $integer = $nullable(['type' => 'integer']);
        $boolean = ['type' => 'boolean'];

        $properties = [
            'sport' => $nullable(['type' => 'string', 'enum' => array_map(fn (Sport $sport): string => $sport->value, Sport::cases())]),
            'year' => $integer,
            'manufacturer' => $string,
            'set_name' => $string,
            'subset' => $string,
            'number' => $string,
            'name' => $string,
            'team' => $string,
            'parallel' => $string,
            'serial_number' => $integer,
            'print_run' => $integer,
            'is_rookie' => $boolean,
            'is_autograph' => $boolean,
            'is_memorabilia' => $boolean,
            'is_graded' => $boolean,
            'grader' => $nullable(['type' => 'string', 'enum' => array_map(fn (Grader $grader): string => $grader->value, Grader::cases())]),
            'grade' => $string,
            'cert_number' => $string,
            'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
        ];

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }
}
