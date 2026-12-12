<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The shape of a candidate package (POST /packages). A package that does not have this shape is refused with 422
 * before any gate runs, and is not stored. The meaning (sources real, claims traceable ...) is EditorialGates' job.
 */
final class PackageRules
{
    private const ID = 'regex:/^[A-Za-z0-9_-]{1,40}$/';

    /**
     * Validate and normalise a package (booleans as booleans, the image id as an integer, only known keys kept).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function validate(array $input): array
    {
        $max = (int) config('newsroom_api.gates.max_sources');
        /** @var list<string> $keys */
        $keys = (array) config('newsroom_api.gates.neutrality_checklist');
        $data = Validator::make($input, [
            'headline' => ['required', 'string', 'max:300'],
            'summary' => ['required', 'string', 'max:600'],
            'body' => ['required', 'string', 'max:40000'],
            'section' => ['required', 'string', 'max:80'],
            'kind' => ['required', 'string', 'max:20'],
            'event_date' => ['required', 'string', 'max:40'],
            'slug' => ['nullable', 'string', 'max:120'],
            'sources' => ['required', 'array', 'list', 'min:1', 'max:'.$max],
            'sources.*' => ['array:id,url,outlet,title,published_at,excerpt,type,movement'],
            'sources.*.id' => ['required', 'string', self::ID],
            'sources.*.url' => ['required', 'string', 'max:2048'],
            'sources.*.outlet' => ['required', 'string', 'max:160'],
            'sources.*.title' => ['required', 'string', 'max:255'],
            'sources.*.published_at' => ['nullable', 'string', 'max:40'],
            'sources.*.excerpt' => ['required', 'string', 'max:1000'],
            'sources.*.type' => ['nullable', Rule::in(array_keys(ArticleSource::TYPES))],
            // Movements desk (owner decision of 2026-12-12): the movement whose own statement a movement_statement source is.
            'sources.*.movement' => ['nullable', 'string', 'max:160'],
            'claims' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('newsroom_api.gates.max_claims')],
            'claims.*' => ['array:id,text,consequential,source_ids,attributed_to'],
            'claims.*.id' => ['required', 'string', self::ID],
            'claims.*.text' => ['required', 'string', 'max:1000'],
            'claims.*.consequential' => ['required', 'boolean'],
            'claims.*.source_ids' => ['required', 'array', 'list', 'min:1', 'max:'.$max],
            'claims.*.source_ids.*' => ['string', self::ID],
            // Movements desk: a movement story's claim that rests on the movement's own statement, written as its claim.
            'claims.*.attributed_to' => ['nullable', 'string', 'max:160'],
            'quotes' => ['nullable', 'array', 'list', 'max:'.$max],
            'quotes.*' => ['array:text,source_id,speaker'],
            'quotes.*.text' => ['required', 'string', 'max:300'],
            'quotes.*.source_id' => ['required', 'string', self::ID],
            'quotes.*.speaker' => ['required', 'string', 'max:160'],
            'image_media_id' => ['nullable', 'integer', 'min:1'],
            // Global coverage: places the story is about (slugs of config/coverage.php), shown as topics and on country pages.
            'countries' => ['nullable', 'array', 'list', 'max:'.(int) config('newsroom_api.max_countries')],
            'countries.*' => ['string', 'distinct', Rule::in(array_keys((array) config('coverage.countries')))],
            // Global coverage: true for a story about a separatist or autonomist movement (DeskSections movement rules).
            'movement' => ['nullable', 'boolean'],
            // Igbo desk: Igbo pages that also list the story (section and sub-section slugs, App\Support\IgboSection).
            'also_in' => ['nullable', 'array', 'list', 'max:2'],
            'also_in.*' => ['string', 'distinct', Rule::in(\App\Support\IgboSection::slugs())],
            'neutrality' => ['nullable', 'array:'.implode(',', $keys)],
            'neutrality.*' => [function (string $attribute, mixed $value, \Closure $fail) use ($keys): void {
                if (! is_bool($value)) {
                    $fail($attribute.' must be true or false (a JSON boolean). The neutrality checklist has exactly these keys: '.implode(', ', $keys).'.');
                }
            }],
        ], [
            'neutrality.array' => 'neutrality must be an object with only these keys, each true or false: '.implode(', ', $keys).'.',
        ])->validate();

        foreach ($data['claims'] as $i => $claim) {
            $data['claims'][$i]['consequential'] = filter_var($claim['consequential'], FILTER_VALIDATE_BOOLEAN);
            // Kept only when given, so packages without it keep the content hash they had before this field existed.
            if (array_key_exists('attributed_to', $claim) && blank($claim['attributed_to'])) {
                unset($data['claims'][$i]['attributed_to']);
            }
        }
        foreach ($data['sources'] as $i => $source) {
            if (array_key_exists('movement', $source) && blank($source['movement'])) {
                unset($data['sources'][$i]['movement']);
            }
        }
        $data['image_media_id'] = isset($data['image_media_id']) ? (int) $data['image_media_id'] : null;
        $data['quotes'] = array_values((array) ($data['quotes'] ?? []));
        // Only sent when given, so packages without places keep the content hash they had before this field existed.
        if (array_key_exists('countries', $data) && $data['countries'] === null) {
            unset($data['countries']);
        }
        if (array_key_exists('also_in', $data) && ($data['also_in'] === null || $data['also_in'] === [])) {
            unset($data['also_in']);
        }
        // Kept only when true (a real boolean), for the same reason: false or absent leaves the hash unchanged.
        if (array_key_exists('movement', $data) && filter_var($data['movement'], FILTER_VALIDATE_BOOLEAN) === true) {
            $data['movement'] = true;
        } else {
            unset($data['movement']);
        }

        return $data;
    }
}
