<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\DataChart;
use App\Models\Dataset;
use App\Services\Data\CsvImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Data journalism (Stage 3B): datasets from CSV, charts, embedding in stories, public pages and download. */
class DataJournalismTest extends TestCase
{
    use RefreshDatabase;

    private const CSV = "State,Population (m),Unemployment %\nLagos,15.4,\"4.1\"\nKano,\"13,076,892\",3.6\nRivers,7.5,5.2\n\nAbia,4.1,n/a\n";

    private function csv(string $text, string $name = 'states.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'nm').'-'.$name;
        file_put_contents($path, $text);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    private function upload(\App\Models\User $user, string $text = self::CSV): Dataset
    {
        $this->signIn($user)->post('/admin/datasets', ['title' => 'Population and jobs by state', 'source_name' => 'National Bureau of Statistics',
            'source_url' => 'https://nigerianstat.gov.ng/', 'licence' => 'Public record', 'methodology' => 'Figures from the 2023 labour force survey.',
            'csv' => $this->csv($text)])->assertSessionHasNoErrors()->assertRedirect();

        return Dataset::query()->latest('id')->firstOrFail();
    }

    public function test_csv_import_reads_separators_encodings_and_numbers(): void
    {
        $importer = new CsvImporter;
        $table = $importer->parse("\xEF\xBB\xBF".self::CSV);
        $this->assertSame(['State', 'Population (m)', 'Unemployment %'], $table['columns']);
        $this->assertCount(4, $table['rows'], 'blank lines are skipped');
        $this->assertSame(['Kano', '13,076,892', '3.6'], $table['rows'][1]);

        $semicolon = $importer->parse("Year;Rate\n2023;33,3\n");
        $this->assertSame(['2023', '33,3'], $semicolon['rows'][0]);
        $this->assertTrue($semicolon['decimal_comma'], 'semicolon files use decimal commas');
        $this->assertFalse($table['decimal_comma']);
        $this->assertSame(33.3, Dataset::number('33,3', true));
        $this->assertSame(1234.5, Dataset::number('1.234,5', true));
        $this->assertSame(1234.5, Dataset::number('1,234.5'));
        $this->assertNull(Dataset::number('1e400'), 'infinite values are not numbers');
        $this->assertSame(['0', 'Value'], $importer->parse("0,Value\nx,1\n")['columns'], 'a header named 0 is kept');
        $latin = $importer->parse("Name,Value\n".mb_convert_encoding('Café', 'Windows-1252', 'UTF-8').",1\n");
        $this->assertSame('Café', $latin['rows'][0][0]);

        $this->assertSame(13076892.0, Dataset::number('13,076,892'));
        $this->assertSame(-1200.0, Dataset::number('(1,200)'));
        $this->assertSame(4.5, Dataset::number('₦4.5'));
        $this->assertSame(12.0, Dataset::number('12%'));
        $this->assertNull(Dataset::number('n/a'));

        foreach (["only-one-column\nx\n", "A,B\n", '', "A,B\n1,2,3\n", "A,B\n".str_repeat('x', 501).",1\n"] as $bad) {
            try {
                $importer->parse($bad);
                $this->fail('accepted: '.$bad);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('csv', $e->errors());
            }
        }

        // Spreadsheet formulas are neutralised in downloads; negative numbers are left alone.
        $this->assertSame("'=HYPERLINK(\"x\")", CsvImporter::safeCell('=HYPERLINK("x")'));
        $this->assertSame("'@SUM(A1)", CsvImporter::safeCell('@SUM(A1)'));
        $this->assertSame('-12.5', CsvImporter::safeCell('-12.5'));
    }

    public function test_charts_appear_in_stories_only_once_the_dataset_is_published(): void
    {
        $analyst = $this->staff(Role::Analyst);
        $editor = $this->staff(Role::Editor);
        $dataset = $this->upload($analyst);
        $this->assertSame('draft', $dataset->status);
        $this->assertSame(4, $dataset->row_count);

        $this->signIn($analyst)->post('/admin/datasets/'.$dataset->id.'/charts', ['title' => 'Unemployment by state', 'type' => 'bar',
            'label_column' => 0, 'value_columns' => [2], 'unit' => '%', 'caption' => 'Lagos & Rivers <b>lead</b>'])->assertSessionHasNoErrors();
        $chart = DataChart::query()->firstOrFail();
        $this->signIn($analyst)->get('/admin/datasets/'.$dataset->id)->assertOk()->assertSee('[chart:'.$chart->id.']')->assertSee('Unemployment by state');

        $this->published($editor, null, ['slug' => 'jobs-story', 'body_format' => 'markdown',
            'body' => "Unemployment varies widely.\n\n[chart:".$chart->id."]\n\nMore reporting follows."]);
        $page = $this->get('/news/jobs-story')->assertOk();
        $page->assertDontSee('Unemployment by state')->assertDontSee('[chart:', false);

        // Analysts prepare; only editors publish.
        $this->signIn($analyst)->post('/admin/datasets/'.$dataset->id.'/publish')->assertForbidden();
        $this->signIn($editor)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();
        $this->assertTrue($dataset->fresh()->isPublished());

        $html = $this->get('/news/jobs-story')->assertOk()->getContent();
        $this->assertStringContainsString('<figure class="data-chart" id="chart-'.$chart->id.'">', $html);
        $this->assertStringContainsString('<svg class="chart-svg"', $html);
        $this->assertStringContainsString('Lagos &amp; Rivers &lt;b&gt;lead&lt;/b&gt;', $html, 'caption is escaped');
        $this->assertStringContainsString('5.2%', $html);
        $this->assertStringContainsString('no data', $html, 'non-numbers are shown as gaps, not zero');
        $this->assertStringContainsString('Show the numbers', $html);
        $this->assertStringContainsString(route('data.show', $dataset->slug), $html);
        $this->assertStringNotContainsString('[chart:', strip_tags($html));

        // Taking it down removes the chart from the story again.
        $this->signIn($editor)->post('/admin/datasets/'.$dataset->id.'/unpublish');
        $this->get('/news/jobs-story')->assertDontSee('Unemployment by state');
        $this->assertSame(['dataset.created', 'dataset.chart_created', 'dataset.published', 'dataset.unpublished'],
            AuditLog::query()->where('event', 'like', 'dataset.%')->orderBy('id')->pluck('event')->all());
    }

    public function test_public_pages_and_download_only_for_published_datasets(): void
    {
        $editor = $this->staff(Role::Editor);
        $chief = $this->staff(Role::EditorInChief);
        $dataset = $this->upload($editor, "Name,Note\nAda,=1+1\nBola,-5\n");
        $this->get('/data/'.$dataset->slug)->assertNotFound();
        $this->get('/data/'.$dataset->slug.'/download.csv')->assertNotFound();
        $this->get('/data')->assertOk()->assertDontSee('Population and jobs by state');

        $this->signIn($chief)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();
        $this->get('/data')->assertSee('Population and jobs by state');
        $this->get('/data/'.$dataset->slug)->assertOk()->assertSee('National Bureau of Statistics')->assertSee('Figures from the 2023 labour force survey.')->assertSee('Ada');

        $csv = $this->get('/data/'.$dataset->slug.'/download.csv');
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $body = $csv->streamedContent();
        $this->assertStringContainsString("Ada,'=1+1", $body);
        $this->assertStringContainsString('Bola,-5', $body);
    }

    public function test_chart_rules_and_permissions(): void
    {
        $editor = $this->staff(Role::Editor);
        $author = $this->staff(Role::Author);
        $dataset = $this->upload($editor);
        $url = '/admin/datasets/'.$dataset->id.'/charts';

        $this->signIn($author)->get('/admin/datasets')->assertForbidden();
        $this->signIn($author)->post($url, ['title' => 'x', 'type' => 'bar', 'label_column' => 0, 'value_columns' => [1]])->assertForbidden();

        $this->signIn($editor)->post($url, ['title' => 'Too many', 'type' => 'bar', 'label_column' => 0, 'value_columns' => [1, 2]])->assertSessionHasErrors('value_columns');
        $this->signIn($editor)->post($url, ['title' => 'Bad column', 'type' => 'line', 'label_column' => 0, 'value_columns' => [9]])->assertSessionHasErrors('value_columns.0');
        $this->signIn($editor)->post($url, ['title' => 'Only label', 'type' => 'line', 'label_column' => 0, 'value_columns' => [0]])->assertSessionHasErrors('value_columns');
        $this->signIn($editor)->post($url, ['title' => 'Both series', 'type' => 'line', 'label_column' => 0, 'value_columns' => [1, 2]])->assertSessionHasNoErrors();
        $chart = DataChart::query()->firstOrFail();
        $this->assertSame([1, 2], $chart->value_columns);

        // A replacement file must keep the columns the charts use.
        $this->signIn($editor)->put('/admin/datasets/'.$dataset->id, ['title' => 'T', 'source_name' => 'S', 'csv' => $this->csv("A,B\n1,2\n")])->assertSessionHasErrors('csv');
        $this->signIn($editor)->put('/admin/datasets/'.$dataset->id, ['title' => 'T', 'source_name' => 'S', 'csv' => $this->csv("A,B,C\nx,1,2\n")])->assertSessionHasNoErrors();
        $this->assertSame(1, $dataset->fresh()->row_count);

        // A chart of another dataset cannot be edited through this one.
        $other = $this->upload($editor);
        $this->signIn($editor)->delete('/admin/datasets/'.$other->id.'/charts/'.$chart->id)->assertNotFound();
        $this->assertNotNull($chart->fresh());

        // Line chart: one path per series, legend, accessible description.
        $this->signIn($this->staff(Role::EditorInChief))->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();
        $html = $this->get('/data/'.$dataset->fresh()->slug)->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="chart-line'));
        $this->assertStringContainsString('class="chart-legend"', $html);
        $this->assertStringContainsString('role="img"', $html);
        $this->assertStringContainsString('Line chart: Both series.', $html);
    }

    public function test_independent_approval_for_datasets(): void
    {
        config(['newsroom.independent_approval' => true]);
        $editor = $this->staff(Role::Editor);
        $chief = $this->staff(Role::EditorInChief);
        $analyst = $this->staff(Role::Analyst);
        $dataset = $this->upload($editor);

        $this->signIn($editor)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasErrors('publish');
        $this->signIn($chief)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();
        $this->assertTrue($dataset->fresh()->isPublished());

        // Analysts cannot change a published dataset; an editor's change takes it down until someone else republishes.
        $this->signIn($analyst)->post('/admin/datasets/'.$dataset->id.'/charts', ['title' => 'x', 'type' => 'bar', 'label_column' => 0, 'value_columns' => [1]])->assertForbidden();
        $this->signIn($chief)->put('/admin/datasets/'.$dataset->id, ['title' => 'Changed', 'source_name' => 'NBS'])->assertSessionHasNoErrors();
        $this->assertFalse($dataset->fresh()->isPublished());
        $this->signIn($chief)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasErrors('publish');
        $this->signIn($editor)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasErrors('publish');
        $this->signIn($this->staff(Role::ManagingEditor))->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();
        $this->assertTrue($dataset->fresh()->isPublished());
    }

    public function test_hostile_text_is_escaped_everywhere_and_edge_values_do_not_break_charts(): void
    {
        $editor = $this->staff(Role::Editor);
        $chief = $this->staff(Role::EditorInChief);
        $hostile = "\"<script>alert(1)</script>\",\"\"\"><svg onload=alert(2)>\",Other\n"
            ."\"<img src=x onerror=alert(3)>\",5,9e300\n\"B\",5,1e400\n";
        $dataset = $this->upload($editor, $hostile);
        foreach (['line' => [1, 2], 'bar' => [1], 'table' => [1, 2]] as $type => $values) {
            $this->signIn($editor)->post('/admin/datasets/'.$dataset->id.'/charts', ['title' => '<i>'.$type.'</i>', 'type' => $type,
                'label_column' => 0, 'value_columns' => $values, 'unit' => '<u>'])->assertSessionHasNoErrors();
        }
        $this->signIn($chief)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();

        $html = $this->get('/data/'.$dataset->fresh()->slug)->assertOk()->getContent();
        foreach (['<script>alert(1)', '<svg onload', '<img src=x', '<i>line', '<u>'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('NAN', $html);
        $this->assertStringNotContainsString('INF', $html);
        // Equal values and a single huge finite value both draw; 1e400 (infinite) is a gap, never NAN/INF in the markup.
        $this->assertSame(2, substr_count($html, 'class="chart-line'));

        // A one-row dataset with a negative value also draws.
        $single = $this->upload($editor, "Year,Change\n2024,-3.5\n");
        $this->signIn($editor)->post('/admin/datasets/'.$single->id.'/charts', ['title' => 'One', 'type' => 'line', 'label_column' => 0, 'value_columns' => [1]])->assertSessionHasNoErrors();
        $this->signIn($editor)->get('/admin/datasets/'.$single->id)->assertOk()->assertSee('<svg class="chart-svg"', false);
    }

    public function test_charts_in_lists_render_and_story_html_follows_chart_edits(): void
    {
        $editor = $this->staff(Role::Editor);
        $chief = $this->staff(Role::EditorInChief);
        $dataset = $this->upload($editor);
        $this->signIn($editor)->post('/admin/datasets/'.$dataset->id.'/charts', ['title' => 'First title', 'type' => 'bar', 'label_column' => 0, 'value_columns' => [1]]);
        $chart = DataChart::query()->firstOrFail();
        $this->signIn($chief)->post('/admin/datasets/'.$dataset->id.'/publish')->assertSessionHasNoErrors();
        $this->published($editor, null, ['slug' => 'quoted-chart', 'body_format' => 'markdown', 'body' => "Intro.\n\n> [chart:".$chart->id."]\n"]);

        $this->get('/news/quoted-chart')->assertOk()->assertSee('First title');

        // The chief edits the chart on the published dataset: the story shows the new title at once.
        config(['newsroom.independent_approval' => false]);
        $this->signIn($chief)->put('/admin/datasets/'.$dataset->id.'/charts/'.$chart->id, ['title' => 'Second title', 'type' => 'bar', 'label_column' => 0, 'value_columns' => [1]])->assertSessionHasNoErrors();
        $this->get('/news/quoted-chart')->assertSee('Second title')->assertDontSee('First title');

        // Someone without publish rights cannot replace the data of a published dataset.
        $analyst = $this->staff(Role::Analyst);
        $this->signIn($analyst)->put('/admin/datasets/'.$dataset->id, ['title' => 'T', 'source_name' => 'S', 'csv' => $this->csv("A,B,C\nx,1,2\n")])->assertForbidden();
        $this->assertSame(4, $dataset->fresh()->row_count);

        // Decimal commas: the editor can switch the reading; the chart then reads 33,3 as 33.3.
        $european = $this->upload($editor, "Jahr;Quote\n2023;33,3\n");
        $this->assertTrue($european->decimal_comma);
        $this->signIn($editor)->post('/admin/datasets/'.$european->id.'/charts', ['title' => 'Rate', 'type' => 'bar', 'label_column' => 0, 'value_columns' => [1]]);
        $this->signIn($editor)->get('/admin/datasets/'.$european->id)->assertSee('>33.3<', false)->assertDontSee('>333<', false);
    }
}
