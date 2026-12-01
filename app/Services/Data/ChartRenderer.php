<?php

namespace App\Services\Data;

use App\Models\DataChart;
use App\Models\Dataset;

/**
 * Draws a chart as accessible HTML: an inline SVG (no JavaScript, colours follow the site theme), a text
 * description for screen readers, the underlying numbers in a table, and the source. Every value that reaches
 * the markup is escaped.
 */
class ChartRenderer
{
    public const MAX_BARS = 30;

    public const MAX_POINTS = 400;

    public const TABLE_ROWS = 100;

    public function render(DataChart $chart, bool $linkToDataset = true): string
    {
        $dataset = $chart->dataset;
        $columns = $dataset->columns;
        $values = array_values(array_filter(array_map('intval', (array) $chart->value_columns), fn (int $i) => isset($columns[$i])));
        if (! isset($columns[$chart->label_column]) || $values === []) {
            return '';
        }
        $id = 'chart-'.$chart->id;
        $rows = $dataset->rows;

        $visual = match ($chart->type) {
            'bar' => $this->bar($chart, $rows, $values[0], $id),
            'line' => $this->line($chart, $rows, array_slice($values, 0, 4), $id),
            default => '',
        };
        $table = $this->table($chart, $dataset, $values);

        $html = '<figure class="data-chart" id="'.$id.'">';
        $html .= '<figcaption><strong class="data-chart-title">'.e($chart->title).'</strong>'
            .($chart->caption ? ' <span class="data-chart-caption">'.e($chart->caption).'</span>' : '').'</figcaption>';
        if ($visual !== '') {
            $html .= $visual.'<details class="data-chart-table"><summary>Show the numbers</summary>'.$table.'</details>';
        } else {
            $html .= $table;
        }
        $html .= '<p class="data-chart-source">Source: '.$this->source($dataset);
        if ($linkToDataset && $dataset->isPublished()) {
            $html .= ' · <a href="'.e(route('data.show', $dataset->slug)).'">Full data and method</a>';
        }

        return $html.'</p></figure>';
    }

    /** @param list<list<string>> $rows */
    private function bar(DataChart $chart, array $rows, int $column, string $id): string
    {
        $rows = array_slice($rows, 0, self::MAX_BARS);
        $nums = array_map(fn ($r) => $chart->dataset->value($r[$column] ?? null), $rows);
        $present = array_values(array_filter($nums, fn ($v) => $v !== null));
        $min = min(0.0, $present === [] ? 0.0 : min($present));
        $max = max(0.0, $present === [] ? 1.0 : max($present));
        if ($max == $min) {
            $max = $min + 1;
        }
        $left = 200;
        $right = 560;
        $rowH = 26;
        $height = 12 + count($rows) * $rowH;
        $x = fn (float $v) => $left + ($v - $min) / ($max - $min) * ($right - $left);
        $zero = $x(0.0);

        $svg = '';
        foreach ($rows as $i => $row) {
            $y = 6 + $i * $rowH;
            $label = (string) ($row[$chart->label_column] ?? '');
            $svg .= '<text class="chart-label" x="'.($left - 8).'" y="'.($y + 14).'" text-anchor="end">'.e($this->clip($label, 28)).'</text>';
            $v = $nums[$i];
            if ($v === null) {
                $svg .= '<text class="chart-value" x="'.($zero + 6).'" y="'.($y + 14).'">no data</text>';

                continue;
            }
            $end = $x($v);
            $svg .= '<rect class="chart-s1" x="'.round(min($zero, $end), 1).'" y="'.$y.'" width="'.round(max(1, abs($end - $zero)), 1).'" height="18"><title>'.e($label.': '.$this->format($v, $chart->unit)).'</title></rect>';
            $svg .= '<text class="chart-value" x="'.round(max($zero, $end) + 6, 1).'" y="'.($y + 14).'">'.e($this->format($v, $chart->unit)).'</text>';
        }
        $svg .= '<line class="chart-axis" x1="'.round($zero, 1).'" x2="'.round($zero, 1).'" y1="2" y2="'.($height - 4).'"/>';

        return $this->svg($id, 640, $height, $svg, $this->describe($chart, 'Bar chart', count($rows)));
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  list<int>  $columns
     */
    private function line(DataChart $chart, array $rows, array $columns, string $id): string
    {
        $rows = array_slice($rows, 0, self::MAX_POINTS);
        $n = count($rows);
        $series = [];
        $present = [];
        foreach ($columns as $c) {
            $series[$c] = array_map(fn ($r) => $chart->dataset->value($r[$c] ?? null), $rows);
            $present = array_merge($present, array_filter($series[$c], fn ($v) => $v !== null));
        }
        $lo = $present === [] ? 0.0 : min($present);
        $hi = $present === [] ? 1.0 : max($present);
        if ($lo > 0 && $lo < $hi * 0.5) {
            $lo = 0.0;
        }
        [$lo, $hi, $step] = $this->niceScale($lo, $hi);

        $padL = 64;
        $padR = 16;
        $padT = 14;
        $padB = 40;
        $width = 640;
        $height = 300;
        $plotW = $width - $padL - $padR;
        $plotH = $height - $padT - $padB;
        $x = fn (int $i) => $padL + ($n === 1 ? $plotW / 2 : $i * $plotW / ($n - 1));
        $y = fn (float $v) => $padT + $plotH - ($v - $lo) / ($hi - $lo) * $plotH;

        $svg = '';
        $ticks = (int) round(($hi - $lo) / $step);
        for ($k = 0; $k <= $ticks; $k++) {
            $t = $lo + $k * $step;
            $ty = round($y($t), 1);
            $svg .= '<line class="chart-grid" x1="'.$padL.'" x2="'.($width - $padR).'" y1="'.$ty.'" y2="'.$ty.'"/>';
            $svg .= '<text class="chart-tick" x="'.($padL - 6).'" y="'.($ty + 4).'" text-anchor="end">'.e($this->format($t, null)).'</text>';
        }
        $every = max(1, (int) ceil($n / 6));
        for ($i = 0; $i < $n; $i += $every) {
            $svg .= '<text class="chart-tick" x="'.round($x($i), 1).'" y="'.($height - $padB + 18).'" text-anchor="middle">'.e($this->clip((string) ($rows[$i][$chart->label_column] ?? ''), 14)).'</text>';
        }

        $s = 0;
        foreach ($series as $c => $points) {
            $s++;
            $path = '';
            $pen = 'M';
            foreach ($points as $i => $v) {
                if ($v === null) {
                    $pen = 'M';

                    continue;
                }
                $path .= $pen.round($x($i), 1).' '.round($y($v), 1).' ';
                $pen = 'L';
            }
            if ($path !== '') {
                $svg .= '<path class="chart-line chart-s'.$s.'" d="'.trim($path).'"/>';
            }
            if ($n <= 40) {
                foreach ($points as $i => $v) {
                    if ($v !== null) {
                        $svg .= '<circle class="chart-dot chart-s'.$s.'" cx="'.round($x($i), 1).'" cy="'.round($y($v), 1).'" r="3"><title>'
                            .e(($rows[$i][$chart->label_column] ?? '').' · '.$chart->dataset->columns[$c].': '.$this->format($v, $chart->unit)).'</title></circle>';
                    }
                }
            }
        }

        $legend = '';
        if (count($series) > 1) {
            $legend = '<ul class="chart-legend">';
            $s = 0;
            foreach (array_keys($series) as $c) {
                $s++;
                $legend .= '<li><span class="chart-key chart-s'.$s.'" aria-hidden="true"></span>'.e($chart->dataset->columns[$c]).'</li>';
            }
            $legend .= '</ul>';
        }

        return $this->svg($id, $width, $height, $svg, $this->describe($chart, 'Line chart', $n)).$legend;
    }

    /** @param list<int> $columns */
    private function table(DataChart $chart, Dataset $dataset, array $columns): string
    {
        $unit = $chart->unit ? ' ('.$chart->unit.')' : '';
        $html = '<div class="table-scroll"><table class="data-table"><thead><tr><th scope="col">'.e($dataset->columns[$chart->label_column]).'</th>';
        foreach ($columns as $c) {
            $html .= '<th scope="col">'.e($dataset->columns[$c].$unit).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach (array_slice($dataset->rows, 0, self::TABLE_ROWS) as $row) {
            $html .= '<tr><th scope="row">'.e($row[$chart->label_column] ?? '').'</th>';
            foreach ($columns as $c) {
                $html .= '<td>'.e($row[$c] ?? '').'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';
        if ($dataset->row_count > self::TABLE_ROWS) {
            $html .= '<p class="muted">The first '.self::TABLE_ROWS.' of '.number_format($dataset->row_count).' rows.</p>';
        }

        return $html;
    }

    private function svg(string $id, int $width, int $height, string $body, string $description): string
    {
        return '<svg class="chart-svg" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-labelledby="'.$id.'-d" preserveAspectRatio="xMinYMin meet">'
            .'<desc id="'.$id.'-d">'.e($description).'</desc>'.$body.'</svg>';
    }

    private function describe(DataChart $chart, string $kind, int $points): string
    {
        $columns = $chart->dataset->columns;
        $names = implode(', ', array_map(fn ($c) => $columns[$c] ?? '', array_slice((array) $chart->value_columns, 0, $kind === 'Bar chart' ? 1 : 4)));
        $more = $chart->type === 'bar' && $chart->dataset->row_count > self::MAX_BARS ? ' (the first '.self::MAX_BARS.')' : '';

        return $kind.': '.$chart->title.'. '.$names.' by '.($columns[$chart->label_column] ?? '').', '.$points.' rows'.$more
            .($chart->unit ? ', in '.$chart->unit : '').'. The numbers are in the table under the chart.';
    }

    private function source(Dataset $dataset): string
    {
        $name = e($dataset->source_name);
        if ($dataset->source_url && preg_match('#^https?://#i', $dataset->source_url)) {
            return '<a href="'.e($dataset->source_url).'" rel="noopener noreferrer">'.$name.'</a>';
        }

        return $name;
    }

    public function format(float $value, ?string $unit): string
    {
        $decimals = floor($value) == $value ? 0 : (abs($value) < 10 ? 2 : 1);
        $text = number_format($value, $decimals);
        if ($decimals > 0) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $unit === '%' ? $text.'%' : $text;
    }

    /** @return array{0: float, 1: float, 2: float} */
    private function niceScale(float $lo, float $hi): array
    {
        if ($hi <= $lo) {
            $hi = $lo + max(1.0, abs($lo) * 0.1);
        }
        $raw = ($hi - $lo) / 4;
        $magnitude = $raw > 0 && is_finite($raw) ? 10 ** floor(log10($raw)) : 0.0;
        $step = $magnitude > 0 ? (($raw / $magnitude) <= 1 ? 1 : (($raw / $magnitude) <= 2 ? 2 : (($raw / $magnitude) <= 5 ? 5 : 10))) * $magnitude : 0.0;
        if (! is_finite($step) || $step <= 0) {
            // Values too large or too close together to divide into ticks: one band from low to high.
            return [$lo, $lo == $hi ? $lo + 1 : $hi, $lo == $hi ? 1.0 : $hi - $lo];
        }
        $low = floor($lo / $step) * $step;
        $high = ceil($hi / $step) * $step;

        return $high > $low ? [$low, $high, $step] : [$low, $low + $step, $step];
    }

    private function clip(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1).'…' : $text;
    }
}
