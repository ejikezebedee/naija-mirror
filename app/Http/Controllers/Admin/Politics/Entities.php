<?php

namespace App\Http\Controllers\Admin\Politics;

use App\Models\Country;
use App\Models\Election;
use App\Models\Legislation;
use App\Models\PoliticalFigure;
use App\Models\PoliticalInstitution;
use App\Models\PoliticalOffice;
use App\Models\PoliticalParty;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use App\Models\BudgetLine;
use App\Support\Accountability;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Registry of the political entity types. One definition drives the list,
 * the form, the validation rules and the audit event names, so the controllers stay generic.
 *
 * Field kinds: text, textarea, url, date, number, select (static options),
 * country | party | figure | institution (options read from the database).
 */
final class Entities
{
    public const TYPES = ['countries', 'parties', 'people', 'institutions', 'offices', 'legislation', 'elections', 'projects', 'promises', 'budgets'];

    /** Types that belong to the Government Accountability Centre (same verification rules, own public pages). */
    public const ACCOUNTABILITY = ['projects', 'promises', 'budgets'];

    private const MONEY_RULES = ['nullable', 'integer', 'min:0', 'max:999999999999999'];

    private const URL_RULES = ['nullable', 'url:https,http', 'max:2048'];

    /** @return array{model: class-string<Model>, singular: string, label: string, plural: string, title: string, editorial: bool, fields: list<array<string, mixed>>} */
    public static function get(string $type): array
    {
        return match ($type) {
            'countries' => [
                'model' => Country::class, 'singular' => 'country', 'label' => 'Country', 'plural' => 'Countries',
                'title' => 'name', 'editorial' => false,
                'fields' => [
                    ['name' => 'name', 'label' => 'Name', 'kind' => 'text', 'rules' => ['required', 'string', 'max:120']],
                    ['name' => 'iso_code', 'label' => 'ISO 3166-1 alpha-2 code', 'kind' => 'text', 'upper' => true,
                        'rules' => fn (?Model $record) => ['required', 'alpha:ascii', 'size:2', Rule::unique('countries', 'iso_code')->ignore($record?->getKey())]],
                    ['name' => 'summary', 'label' => 'Summary by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:5000']],
                    ['name' => 'position', 'label' => 'Display order', 'kind' => 'number', 'default' => 0, 'rules' => ['required', 'integer', 'min:0', 'max:65535']],
                ],
            ],
            'parties' => [
                'model' => PoliticalParty::class, 'singular' => 'party', 'label' => 'Party', 'plural' => 'Parties',
                'title' => 'name', 'editorial' => true,
                'fields' => [
                    ['name' => 'country_id', 'label' => 'Country', 'kind' => 'country', 'rules' => ['required', 'exists:countries,id']],
                    ['name' => 'name', 'label' => 'Name', 'kind' => 'text', 'rules' => ['required', 'string', 'max:200']],
                    ['name' => 'abbreviation', 'label' => 'Abbreviation', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:30']],
                    ['name' => 'summary', 'label' => 'Summary by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:5000']],
                    ['name' => 'official_url', 'label' => 'Official website', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'people' => [
                'model' => PoliticalFigure::class, 'singular' => 'person', 'label' => 'Person', 'plural' => 'People',
                'title' => 'name', 'editorial' => true,
                'fields' => [
                    ['name' => 'country_id', 'label' => 'Country', 'kind' => 'country', 'optional' => true, 'rules' => ['nullable', 'exists:countries,id']],
                    ['name' => 'party_id', 'label' => 'Party', 'kind' => 'party', 'optional' => true, 'rules' => ['nullable', 'exists:political_parties,id']],
                    ['name' => 'name', 'label' => 'Name', 'kind' => 'text', 'rules' => ['required', 'string', 'max:200']],
                    ['name' => 'current_role', 'label' => 'Current role', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:200']],
                    ['name' => 'biography', 'label' => 'Biography (summary by The Naija Mirror)', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:10000']],
                    ['name' => 'official_url', 'label' => 'Official page', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'institutions' => [
                'model' => PoliticalInstitution::class, 'singular' => 'institution', 'label' => 'Institution', 'plural' => 'Institutions',
                'title' => 'name', 'editorial' => true,
                'fields' => [
                    ['name' => 'country_id', 'label' => 'Country', 'kind' => 'country', 'rules' => ['required', 'exists:countries,id']],
                    ['name' => 'name', 'label' => 'Name', 'kind' => 'text', 'rules' => ['required', 'string', 'max:200']],
                    ['name' => 'branch', 'label' => 'Branch', 'kind' => 'select', 'options' => PoliticalInstitution::BRANCHES, 'rules' => ['required', Rule::in(array_keys(PoliticalInstitution::BRANCHES))]],
                    ['name' => 'summary', 'label' => 'Summary by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:5000']],
                    ['name' => 'official_url', 'label' => 'Official website', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'offices' => [
                'model' => PoliticalOffice::class, 'singular' => 'term in office', 'label' => 'Term in office', 'plural' => 'Officeholders',
                'title' => 'title', 'editorial' => true,
                'fields' => [
                    ['name' => 'figure_id', 'label' => 'Person', 'kind' => 'figure', 'rules' => ['required', 'exists:political_figures,id']],
                    ['name' => 'title', 'label' => 'Office (for example "Governor of Lagos State")', 'kind' => 'text', 'rules' => ['required', 'string', 'max:200']],
                    ['name' => 'institution_id', 'label' => 'Institution', 'kind' => 'institution', 'optional' => true, 'rules' => ['nullable', 'exists:political_institutions,id']],
                    ['name' => 'jurisdiction', 'label' => 'State, constituency or area', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:160']],
                    ['name' => 'started_on', 'label' => 'Took office', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'ended_on', 'label' => 'Left office (leave empty if still in office)', 'kind' => 'date', 'rules' => ['nullable', 'date', 'after_or_equal:started_on']],
                    ['name' => 'summary', 'label' => 'Note by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:3000']],
                    ['name' => 'official_url', 'label' => 'Official record', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'legislation' => [
                'model' => Legislation::class, 'singular' => 'bill', 'label' => 'Bill', 'plural' => 'Legislation',
                'title' => 'title', 'editorial' => true,
                'fields' => [
                    ['name' => 'country_id', 'label' => 'Country', 'kind' => 'country', 'rules' => ['required', 'exists:countries,id']],
                    ['name' => 'sponsor_id', 'label' => 'Sponsor', 'kind' => 'figure', 'optional' => true, 'rules' => ['nullable', 'exists:political_figures,id']],
                    ['name' => 'title', 'label' => 'Title', 'kind' => 'text', 'rules' => ['required', 'string', 'max:300']],
                    ['name' => 'bill_number', 'label' => 'Bill number', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:80']],
                    ['name' => 'chamber', 'label' => 'Chamber', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:120']],
                    ['name' => 'current_stage', 'label' => 'Current stage', 'kind' => 'select', 'options' => Legislation::STAGES, 'rules' => ['required', Rule::in(array_keys(Legislation::STAGES))]],
                    ['name' => 'introduced_on', 'label' => 'Introduced on', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'summary', 'label' => 'Summary by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:5000']],
                    ['name' => 'official_url', 'label' => 'Official text or page', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'elections' => [
                'model' => Election::class, 'singular' => 'election', 'label' => 'Election', 'plural' => 'Elections',
                'title' => 'name', 'editorial' => true,
                'fields' => [
                    ['name' => 'country_id', 'label' => 'Country', 'kind' => 'country', 'rules' => ['required', 'exists:countries,id']],
                    ['name' => 'name', 'label' => 'Name', 'kind' => 'text', 'rules' => ['required', 'string', 'max:250']],
                    ['name' => 'election_type', 'label' => 'Type', 'kind' => 'select', 'options' => Election::TYPES, 'rules' => ['required', Rule::in(array_keys(Election::TYPES))]],
                    ['name' => 'scope', 'label' => 'Scope (for example a state or constituency)', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:160']],
                    ['name' => 'election_date', 'label' => 'Election date', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'summary', 'label' => 'Summary by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:5000']],
                    ['name' => 'official_url', 'label' => 'Official results page', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'projects' => [
                'model' => PublicProject::class, 'singular' => 'public project', 'label' => 'Public project', 'plural' => 'Public projects',
                'title' => 'title', 'editorial' => true,
                'fields' => [
                    ['name' => 'title', 'label' => 'Project (for example "Dualisation of the Kano–Maiduguri road, section II")', 'kind' => 'text', 'rules' => ['required', 'string', 'max:250']],
                    ['name' => 'sector', 'label' => 'Sector', 'kind' => 'select', 'options' => Accountability::SECTORS, 'rules' => ['required', Rule::in(array_keys(Accountability::SECTORS))]],
                    ['name' => 'state', 'label' => 'State (or Federal)', 'kind' => 'select', 'options' => Accountability::STATES, 'rules' => ['required', Rule::in(array_keys(Accountability::STATES))]],
                    ['name' => 'lga', 'label' => 'Local government area / place', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:120']],
                    ['name' => 'agency', 'label' => 'Ministry or agency responsible', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:200']],
                    ['name' => 'contractor', 'label' => 'Contractor (as named in official records)', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:200']],
                    ['name' => 'promise_text', 'label' => 'What was promised, in the words of the source (quote it; leave empty if no promise is documented)', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:3000']],
                    ['name' => 'promise_source_url', 'label' => 'Where the promise was made (speech, budget speech, manifesto, official page)', 'kind' => 'url', 'rules' => ['nullable', 'required_with:promise_text', 'url:https,http', 'max:2048']],
                    ['name' => 'figure_id', 'label' => 'Official responsible (from the political database)', 'kind' => 'figure', 'optional' => true, 'rules' => ['nullable', 'exists:political_figures,id']],
                    ['name' => 'project_status', 'label' => 'Where the project stands', 'kind' => 'select', 'options' => Accountability::PROJECT_STATUSES, 'rules' => ['required', Rule::in(array_keys(Accountability::PROJECT_STATUSES))]],
                    ['name' => 'budget_ngn', 'label' => 'Approved budget or contract sum (naira, whole number)', 'kind' => 'number', 'rules' => self::MONEY_RULES],
                    ['name' => 'released_ngn', 'label' => 'Money released so far (naira, documented)', 'kind' => 'number', 'rules' => self::MONEY_RULES],
                    ['name' => 'spent_ngn', 'label' => 'Money spent so far (naira, documented)', 'kind' => 'number', 'rules' => self::MONEY_RULES],
                    ['name' => 'amount_source_url', 'label' => 'Document that states these amounts (budget, contract award, audit report). Readers see the amounts only when this is filled in', 'kind' => 'url', 'rules' => ['nullable', 'required_with:budget_ngn,released_ngn,spent_ngn', 'url:https,http', 'max:2048']],
                    ['name' => 'announced_on', 'label' => 'Announced or awarded on', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'expected_completion_on', 'label' => 'Promised completion date', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'completed_on', 'label' => 'Completed on', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'summary', 'label' => 'What we found (summary by The Naija Mirror)', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:8000']],
                    ['name' => 'official_url', 'label' => 'Official source (budget, contract award, government page)', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'promises' => [
                'model' => PublicCommitment::class, 'singular' => 'promise', 'label' => 'Promise', 'plural' => 'Promises',
                'title' => 'title', 'editorial' => true,
                'fields' => [
                    ['name' => 'title', 'label' => 'The promise in one line (for example "Free maternal care in all general hospitals by 2026")', 'kind' => 'text', 'rules' => ['required', 'string', 'max:250']],
                    ['name' => 'figure_id', 'label' => 'Who made it (from the political database)', 'kind' => 'figure', 'optional' => true, 'rules' => ['nullable', 'exists:political_figures,id']],
                    ['name' => 'made_by', 'label' => '…or name it here if not in the database', 'kind' => 'text', 'rules' => ['nullable', 'required_without:figure_id', 'string', 'max:200']],
                    ['name' => 'made_on', 'label' => 'Made on', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'deadline_on', 'label' => 'Deadline given', 'kind' => 'date', 'rules' => ['nullable', 'date']],
                    ['name' => 'sector', 'label' => 'Sector', 'kind' => 'select', 'options' => Accountability::SECTORS, 'rules' => ['required', Rule::in(array_keys(Accountability::SECTORS))]],
                    ['name' => 'state', 'label' => 'State (or Federal)', 'kind' => 'select', 'options' => Accountability::STATES, 'rules' => ['required', Rule::in(array_keys(Accountability::STATES))]],
                    ['name' => 'commitment_status', 'label' => 'Our assessment', 'kind' => 'select', 'options' => Accountability::COMMITMENT_STATUSES, 'rules' => ['required', Rule::in(array_keys(Accountability::COMMITMENT_STATUSES))]],
                    ['name' => 'quote', 'label' => 'Exact words of the promise (quote the source)', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:3000']],
                    ['name' => 'summary', 'label' => 'Why we reached this assessment', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:8000']],
                    ['name' => 'official_url', 'label' => 'Where the promise was made (video, speech, manifesto, official page)', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            'budgets' => [
                'model' => BudgetLine::class, 'singular' => 'budget line', 'label' => 'Budget line', 'plural' => 'Budget lines',
                'title' => 'title', 'editorial' => true,
                'fields' => [
                    ['name' => 'title', 'label' => 'Budget line as written in the budget', 'kind' => 'text', 'rules' => ['required', 'string', 'max:250']],
                    ['name' => 'fiscal_year', 'label' => 'Budget year', 'kind' => 'number', 'rules' => ['required', 'integer', 'min:1999', 'max:2100']],
                    ['name' => 'state', 'label' => 'Government (Federal or State)', 'kind' => 'select', 'options' => Accountability::STATES, 'rules' => ['required', Rule::in(array_keys(Accountability::STATES))]],
                    ['name' => 'sector', 'label' => 'Sector', 'kind' => 'select', 'options' => Accountability::SECTORS, 'rules' => ['required', Rule::in(array_keys(Accountability::SECTORS))]],
                    ['name' => 'agency', 'label' => 'Ministry, department or agency', 'kind' => 'text', 'rules' => ['nullable', 'string', 'max:200']],
                    ['name' => 'approved_ngn', 'label' => 'Approved allocation (naira)', 'kind' => 'number', 'rules' => self::MONEY_RULES],
                    ['name' => 'released_ngn', 'label' => 'Released (naira, documented)', 'kind' => 'number', 'rules' => self::MONEY_RULES],
                    ['name' => 'spent_ngn', 'label' => 'Spent (naira, documented)', 'kind' => 'number', 'rules' => self::MONEY_RULES],
                    ['name' => 'summary', 'label' => 'Note by The Naija Mirror', 'kind' => 'textarea', 'rules' => ['nullable', 'string', 'max:5000']],
                    ['name' => 'official_url', 'label' => 'Official budget document or implementation report', 'kind' => 'url', 'rules' => self::URL_RULES],
                ],
            ],
            default => abort(404),
        };
    }

    /** With $lock, takes a row lock (call inside DB::transaction) so edits and verification are serialised. */
    public static function find(string $type, int $id, bool $lock = false): Model
    {
        return self::get($type)['model']::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    /** An accountability record (project, promise or budget line); 404 for any other type. */
    public static function findAccountability(string $type, int $id, bool $lock = false): PublicProject|PublicCommitment|BudgetLine
    {
        abort_unless(in_array($type, self::ACCOUNTABILITY, true), 404);
        $record = self::find($type, $id, $lock);
        abort_unless($record instanceof PublicProject || $record instanceof PublicCommitment || $record instanceof BudgetLine, 404);

        return $record;
    }

    /** Upper-case fields (ISO codes) are normalised before validation so uniqueness is case-insensitive. */
    public static function normalise(string $type, array $input): array
    {
        foreach (self::get($type)['fields'] as $field) {
            if (($field['upper'] ?? false) && is_string($input[$field['name']] ?? null)) {
                $input[$field['name']] = strtoupper(trim($input[$field['name']]));
            }
        }

        return $input;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(string $type, ?Model $record): array
    {
        $rules = [];
        foreach (self::get($type)['fields'] as $field) {
            $rules[$field['name']] = $field['rules'] instanceof Closure ? ($field['rules'])($record) : $field['rules'];
        }

        return $rules;
    }

    /** @return array<int|string, string> value => label for select-like fields */
    public static function options(array $field): array
    {
        return match ($field['kind']) {
            'select' => $field['options'],
            'country' => Country::query()->orderBy('name')->pluck('name', 'id')->all(),
            'party' => PoliticalParty::query()->orderBy('name')->pluck('name', 'id')->all(),
            'figure' => PoliticalFigure::query()->orderBy('name')->pluck('name', 'id')->all(),
            'institution' => PoliticalInstitution::query()->orderBy('name')->pluck('name', 'id')->all(),
            default => [],
        };
    }
}
