<?php

namespace App\Http\Controllers\Public;

use App\Models\Dataset;
use App\Services\Data\ChartRenderer;
use App\Services\Data\CsvImporter;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Published datasets: a list, a page per dataset (charts, method, the numbers) and a CSV download. */
class DataController
{
    public function index(): View
    {
        return view('data.index', ['datasets' => Dataset::query()->where('status', 'published')->latest('published_at')
            ->get(['id', 'title', 'slug', 'summary', 'source_name', 'row_count', 'published_at', 'updated_at'])]);
    }

    public function show(string $slug, ChartRenderer $renderer): View
    {
        $dataset = $this->published($slug);

        return view('data.show', [
            'dataset' => $dataset,
            'charts' => $dataset->charts->map(fn ($chart) => $renderer->render($chart->setRelation('dataset', $dataset), false))->filter()->values(),
        ]);
    }

    public function csv(string $slug): StreamedResponse
    {
        $dataset = $this->published($slug);

        return response()->streamDownload(function () use ($dataset) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map([CsvImporter::class, 'safeCell'], $dataset->columns), ',', '"', '');
            foreach ($dataset->rows as $row) {
                fputcsv($out, array_map(fn ($c) => CsvImporter::safeCell((string) $c), $row), ',', '"', '');
            }
            fclose($out);
        }, $dataset->slug.'.csv', ['Content-Type' => 'text/csv; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function published(string $slug): Dataset
    {
        return Dataset::query()->where('slug', $slug)->where('status', 'published')->with('charts')->firstOrFail();
    }
}
