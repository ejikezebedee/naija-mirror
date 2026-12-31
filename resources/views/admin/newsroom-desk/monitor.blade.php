<div data-newsroom-snapshot="{{ $asOf }}">
    <div class="table-scroll">
        <table>
            <caption>Engine activity in UTC</caption>
            <thead>
                <tr><th scope="col">Engine</th><th scope="col">Last completed run</th><th scope="col">Next scheduled run</th><th scope="col">Last new story</th><th scope="col">10 min</th><th scope="col">1 hour</th><th scope="col">Today</th></tr>
            </thead>
            <tbody>
            @foreach($engines as $line)
                <tr>
                    <th scope="row">{{ $line['name'] }}<br>{{ $line['status'] }}</th>
                    <td>{{ $line['lastRun'] }}</td><td>{{ $line['nextRun'] }}</td>
                    <td>{{ $line['last'] ?? 'None yet' }}</td>
                    <td>{{ $line['burst'] }}</td><td>{{ $line['hour'] }}</td><td>{{ $line['today'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @foreach($engines as $line)
        @if($line['alert'])
            <p role="alert"><strong>{{ $line['name'] }} · {{ $line['alert'] }}</strong> Review recent stories. Publishing continues.</p>
        @endif
    @endforeach
    <p class="muted">Each engine schedules its next collection 60 seconds after completing a run. A run can finish without a new story. The rolling windows count new publications only. Today includes stories sent for review.</p>
    <h3>Latest submissions</h3>
    <p>Each submission starts at 100. Deductions show where an editor should look. A high score cannot establish the truth of a claim or override a failed check.</p>
    <div class="table-scroll">
        <table>
            <thead><tr><th scope="col">Package</th><th scope="col">Quality</th><th scope="col">Editorial findings</th></tr></thead>
            <tbody>
            @forelse($checks as $row)
                <tr>
                    <th scope="row">#{{ $row['id'] }} · {{ $row['headline'] }}<br><small>{{ $row['status'] }}</small></th>
                    <td>{{ $row['score'] === null ? 'Unavailable' : $row['score'].'/100' }}@if($row['historical'])<br><small>Rechecked</small>@endif</td>
                    <td>
                    @forelse($row['findings'] as $finding)
                        <p>@if($finding['weight'])<strong>−{{ $finding['weight'] }}</strong> @endif{{ $finding['message'] }}</p>
                    @empty
                        No issues detected.
                    @endforelse
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">No submissions yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="muted">Rechecked scores compare older submissions with recent reporting. Scores describe the submitted text. Later corrections may have changed the public article.</p>
</div>
