<?php

namespace Tests\Feature;

use App\Models\BreakingAlert;
use App\Models\BudgetLine;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use Tests\Feature\Politics\PoliticsTestCase;

/**
 * MV-10 in the public API (/api/v1): an address staff typed for a record is given only when the site's list allows it
 * (StaffPageText::mayLink, the rule the HTML pages use). A movement's website becomes null, with "<field>_withheld": true,
 * so a reuser can tell a withheld address from a missing one. The same goes for a breaking alert's own link, here and
 * in the bar on every page.
 */
class PublicApiMovementUrlsTest extends PoliticsTestCase
{
    private const MOVEMENT = 'https://www.ipob.org/statement';

    private function live(\Illuminate\Database\Eloquent\Model $record, string $slug): void
    {
        $record->forceFill(['slug' => $slug, 'status' => 'published', 'verified_at' => now(), 'published_at' => now()])->save();
    }

    public function test_accountability_records_withhold_a_movement_website(): void
    {
        $this->live(new PublicProject(['title' => 'Road A', 'sector' => 'roads', 'state' => 'Imo', 'project_status' => 'ongoing', 'budget_ngn' => 1000,
            'official_url' => self::MOVEMENT, 'amount_source_url' => 'https://radiobiafra.co/budget.pdf']), 'road-a');
        $this->live(new PublicProject(['title' => 'Road B', 'sector' => 'roads', 'state' => 'Imo', 'project_status' => 'ongoing',
            'official_url' => 'https://example.gov.ng/road-b']), 'road-b');
        $this->live(new PublicCommitment(['title' => 'Water', 'made_by' => 'Test Government', 'sector' => 'water', 'state' => 'Imo',
            'commitment_status' => 'in_progress', 'official_url' => self::MOVEMENT]), 'water');
        $this->live(new BudgetLine(['title' => 'Line', 'fiscal_year' => 2026, 'state' => 'Imo', 'sector' => 'roads', 'official_url' => self::MOVEMENT]), 'line');

        $projects = $this->getJson('/api/v1/public-projects')->assertOk();
        $this->assertStringNotContainsString('ipob.org', $projects->getContent());
        $this->assertStringNotContainsString('radiobiafra.co', $projects->getContent());
        [$a, $b] = $projects->json('data');
        $this->assertNull($a['official_url']);
        $this->assertTrue($a['official_url_withheld']);
        $this->assertNull($a['amount_source_url']);
        $this->assertTrue($a['amount_source_url_withheld']);
        $this->assertSame('https://example.gov.ng/road-b', $b['official_url']);
        $this->assertFalse($b['official_url_withheld']);
        $this->assertNull($b['amount_source_url']);
        $this->assertFalse($b['amount_source_url_withheld'], 'a missing address is not a withheld one');

        foreach (['/api/v1/promises', '/api/v1/budgets'] as $endpoint) {
            $response = $this->getJson($endpoint)->assertOk();
            $this->assertStringNotContainsString('ipob.org', $response->getContent(), $endpoint);
            $this->assertNull($response->json('data.0.official_url'), $endpoint);
            $this->assertTrue($response->json('data.0.official_url_withheld'), $endpoint);
        }
    }

    public function test_elections_withhold_a_movement_website(): void
    {
        $this->election(['name' => 'Test Election Alpha', 'official_url' => self::MOVEMENT], true);
        $this->election(['name' => 'Test Election Beta', 'official_url' => 'https://example.gov.ng/beta'], true);

        $response = $this->getJson('/api/v1/elections')->assertOk();
        $this->assertStringNotContainsString('ipob.org', $response->getContent());
        $rows = collect($response->json('data'))->keyBy('name');
        $this->assertNull($rows['Test Election Alpha']['official_url']);
        $this->assertTrue($rows['Test Election Alpha']['official_url_withheld']);
        $this->assertSame('https://example.gov.ng/beta', $rows['Test Election Beta']['official_url']);
        $this->assertFalse($rows['Test Election Beta']['official_url_withheld']);
    }

    public function test_a_breaking_alert_linking_a_movement_website_is_shown_unlinked(): void
    {
        $editor = $this->staff();
        BreakingAlert::create(['headline' => 'Statement issued', 'level' => 'alert', 'url' => self::MOVEMENT, 'starts_at' => now()->subMinute(),
            'expires_at' => now()->addHour(), 'created_by' => $editor->id]);

        $response = $this->getJson('/api/v1/breaking-news')->assertOk();
        $this->assertStringNotContainsString('ipob.org', $response->getContent());
        $this->assertSame('Statement issued', $response->json('data.0.headline'));
        $this->assertNull($response->json('data.0.url'));
        $this->assertTrue($response->json('data.0.url_withheld'));

        $this->get('/')->assertOk()->assertSee('Statement issued')->assertDontSee('ipob.org');
    }
}
