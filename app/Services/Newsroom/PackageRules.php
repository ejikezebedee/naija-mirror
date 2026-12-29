<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use App\Support\TransferMirror;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
        $input = self::withKnownCountries($input);
        // One spelling of the section for every check: the database matches slugs without regard to case or trailing
        // spaces, the section rules (DeskSections: allowed, closed, human-only, no-opinion) compare exact strings. A
        // "Fact-Check" or "fact-check " must not pass those rules and still land in the section (security review).
        if (isset($input['section']) && is_string($input['section'])) {
            $input['section'] = mb_strtolower(trim($input['section']));
        }
        $max = (int) config('newsroom_api.gates.max_sources');
        /** @var list<string> $keys */
        $keys = (array) config('newsroom_api.gates.neutrality_checklist');
        $data = Validator::make($input, [
            'headline' => ['required', 'string', 'max:300'],
            'summary' => ['required', 'string', 'max:600'],
            'body' => ['required', 'string', 'max:40000'],
            'section' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'kind' => ['required', 'string', 'max:20'],
            'event_date' => ['required', 'string', 'max:40'],
            'slug' => ['nullable', 'string', 'max:120'],
            'sources' => ['required', 'array', 'list', 'min:1', 'max:'.$max],
            'sources.*' => ['array:id,url,outlet,title,published_at,excerpt,english,type,movement,public_url'],
            'sources.*.id' => ['required', 'string', self::ID],
            'sources.*.url' => ['required', 'string', 'max:2048'],
            'sources.*.outlet' => ['required', 'string', 'max:160'],
            'sources.*.title' => ['required', 'string', 'max:255'],
            'sources.*.published_at' => ['nullable', 'string', 'max:40'],
            'sources.*.excerpt' => ['required', 'string', 'max:1000'],
            // false: the page is not in English, so G4 reads the numbers of its excerpt the way it writes them (14.000 is 14,000).
            'sources.*.english' => ['nullable', 'boolean'],
            'sources.*.type' => ['nullable', Rule::in(array_keys(ArticleSource::TYPES))],
            // Movements desk (owner decision of 2026-12-12): the movement whose own statement a movement_statement source is.
            'sources.*.movement' => ['nullable', 'string', 'max:160'],
            // Optional (owner, 2026-12-13): a public copy of a movement's statement on another website (an official body,
            // a court or UN page, an independent outlet's report with the same words). Never required; a copy that is not
            // a movement_statement's, or not a string, is left out with a warning instead of refusing the story. G1 checks
            // it without refusing either (EditorialGates::publicCopyGrounding); only a copy found to carry the excerpt is shown.
            'sources.*.public_url' => ['nullable'],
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
            // A package that updates or corrects a live story of this desk, with the open note readers get (EditorialGates::change).
            'change' => ['nullable', 'array:story,revision,type,note', 'required_array_keys:story,revision,type,note'],
            'change.story' => ['required_with:change', 'integer', 'min:1'],
            'change.revision' => ['required_with:change', 'integer', 'min:1'],
            'change.type' => ['required_with:change', Rule::in(['update', 'correction'])],
            'change.note' => ['required_with:change', 'string', 'min:10', 'max:1000'],
            // Global coverage: places the story is about (slugs of config/coverage.php), shown as topics and on country pages.
            'countries' => ['nullable', 'array', 'list', 'max:'.(int) config('newsroom_api.max_countries')],
            'countries.*' => ['string', 'distinct', Rule::in(array_keys((array) config('coverage.countries')))],
            // Global coverage: true for a story about a separatist or autonomist movement (DeskSections movement rules).
            'movement' => ['nullable', 'boolean'],
            // Igbo desk: Igbo pages that also list the story (section and sub-section slugs, App\Support\IgboSection).
            'also_in' => ['nullable', 'array', 'list', 'max:2'],
            'also_in.*' => ['string', 'distinct', Rule::in(\App\Support\IgboSection::slugs())],
            // Transfer Mirror (/football): what the story is, how far the transfer is, and its facts (self::football).
            'format' => ['nullable', 'string', 'max:40'],
            'transfer_status' => ['nullable', 'string', 'max:40'],
            'deal' => ['nullable', 'array'],
            'neutrality' => ['nullable', 'array:'.implode(',', $keys)],
            'neutrality.*' => [function (string $attribute, mixed $value, \Closure $fail) use ($keys): void {
                if (! is_bool($value)) {
                    $fail($attribute.' must be true or false (a JSON boolean). The neutrality checklist has exactly these keys: '.implode(', ', $keys).'.');
                }
            }],
        ], [
            'neutrality.array' => 'neutrality must be an object with only these keys, each true or false: '.implode(', ', $keys).'.',
            'format.string' => 'format must be a word from the list: '.implode(', ', array_keys(TransferMirror::FORMATS)).'.',
            'transfer_status.string' => 'transfer_status must be a word from the list: '.implode(', ', array_keys(TransferMirror::STATUSES)).'.',
            'deal.array' => 'deal must be an object with only these facts: '.implode(', ', array_keys(TransferMirror::DEAL)).'.',
        ])->validate();
        $data = self::football($data);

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
            // Kept only when usable, so a package without it keeps the content hash it had before this field existed.
            if (array_key_exists('public_url', $source) && self::publicCopyLeftOut($source) !== null) {
                unset($data['sources'][$i]['public_url']);
            }
        }
        $data['image_media_id'] = isset($data['image_media_id']) ? (int) $data['image_media_id'] : null;
        // Kept only when given, so a new story keeps the content hash it had before this field existed.
        if (isset($data['change'])) {
            $data['change'] = ['story' => (int) $data['change']['story'], 'revision' => (int) $data['change']['revision'],
                'type' => $data['change']['type'], 'note' => trim((string) $data['change']['note'])];
        } else {
            unset($data['change']);
        }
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

    /**
     * The football fields, kept only when given, so a package without them keeps the content hash it had before they
     * existed. The rules are TransferMirror's, which the workflow asks again.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private static function football(array $data): array
    {
        if (is_array($data['deal'] ?? null)) {
            $data['deal'] = array_filter($data['deal'], fn ($fact, $name) => $fact !== null && (! is_string($fact) || trim($fact) !== '') && ! ($name === 'free_agent' && $fact === false), ARRAY_FILTER_USE_BOTH);
            foreach ($data['deal'] as $name => $fact) {
                // "9" is a whole number too; everything else is judged as it was sent.
                $whole = array_key_exists($name, TransferMirror::DEAL) && TransferMirror::DEAL[$name][1] === null && is_string($fact) && preg_match('/^\d{1,2}$/D', trim($fact)) === 1;
                $data['deal'][$name] = $whole ? (int) $fact : (is_string($fact) ? trim($fact) : $fact);
            }
        }
        foreach (['format', 'transfer_status', 'deal'] as $field) {
            if (array_key_exists($field, $data) && blank($data[$field])) {
                unset($data[$field]);
            }
        }
        $problems = TransferMirror::problems($data['section'], $data['format'] ?? null, $data['transfer_status'] ?? null, $data['deal'] ?? null);
        if ($problems !== []) {
            throw ValidationException::withMessages(array_map(fn (string $why) => $why.'.', $problems));
        }

        return $data;
    }

    /**
     * The places of a package that the site does not cover (not slugs of config/coverage.php, after the spelling is
     * normalised: "Western Sahara" is "western-sahara"). validate() leaves them out instead of refusing the whole story
     * (movements desk fix of 2026-12-13: "spain" and "germany" refused two movement stories); the API answers them as
     * warnings.
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function unknownCountries(array $input): array
    {
        $unknown = [];
        if (isset($input['countries']) && is_array($input['countries'])) {
            $known = (array) config('coverage.countries');
            foreach ($input['countries'] as $country) {
                if (is_string($country) && ! isset($known[self::countrySlug($country)])) {
                    $unknown[] = mb_substr($country, 0, 80);
                }
            }
        }

        return $unknown;
    }

    /**
     * The warnings to send back with a check or submission (unknownCountries()).
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function warnings(array $input): array
    {
        $warnings = array_map(fn (string $country) => 'countries: "'.$country.'" is not a place the site covers (config/coverage.php), so it was left out; '
            .'tag only the covered places the story is about', self::unknownCountries($input));
        foreach (is_array($input['sources'] ?? null) ? $input['sources'] : [] as $i => $source) {
            if (is_array($source) && ($why = self::publicCopyLeftOut($source)) !== null && ! blank($source['public_url'] ?? null)) {
                $warnings[] = 'sources.'.$i.'.public_url: left out ('.$why.'); the story is not affected';
            }
        }

        return $warnings;
    }

    /**
     * Why a source's optional public copy is left out of the package, or null when it is kept (then G1 checks it). Only a
     * movement's own statement has one: it is the only source readers see unlinked; every other source is linked itself.
     *
     * @param  array<string, mixed>  $source
     */
    private static function publicCopyLeftOut(array $source): ?string
    {
        $copy = $source['public_url'] ?? null;
        if (blank($copy)) {
            return 'empty';
        }
        if (! is_string($copy) || mb_strlen($copy) > 2048) {
            return 'it must be an https address of at most 2,048 characters';
        }

        return DeskSections::isMovementStatement($source) ? null : 'only a source of type "movement_statement" has a public copy; this source is linked itself';
    }

    /**
     * The input with each place written as its slug and the places the site does not cover left out (a list of strings
     * only; anything else is left for validation to refuse). An empty list is left out, like no places.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function withKnownCountries(array $input): array
    {
        if (! isset($input['countries']) || ! is_array($input['countries']) || ! array_is_list($input['countries'])) {
            return $input;
        }
        foreach ($input['countries'] as $country) {
            if (! is_string($country)) {
                return $input;
            }
        }
        $known = (array) config('coverage.countries');
        $kept = array_values(array_filter(array_map(self::countrySlug(...), $input['countries']), fn (string $slug) => isset($known[$slug])));
        if ($kept === []) {
            unset($input['countries']);
        } else {
            $input['countries'] = $kept;
        }

        return $input;
    }

    /** The places of a package as the site keeps them, however they are spelled. @param  array<string, mixed>  $input @return list<string> */
    public static function places(array $input): array
    {
        return array_values(array_filter((array) (self::withKnownCountries($input)['countries'] ?? []), is_string(...)));
    }

    /** A place as a slug: lower case, spaces and underscores as hyphens ("Western Sahara" is "western-sahara"). */
    private static function countrySlug(string $country): string
    {
        return trim((string) preg_replace('/[\s_]+/u', '-', mb_strtolower(trim($country))), '-');
    }
}
