<tr><td style="padding:14px 24px;background:#eeebe2;border-bottom:1px solid #cfcabf">
    <div style="font:bold 10px Arial,sans-serif;letter-spacing:1.5px;text-transform:uppercase;color:#66665d">Sponsored · {{ $campaign->sponsor_name }}</div>
    <div style="font:15px/1.5 Arial,sans-serif;margin-top:4px">{{ $campaign->sponsor_text }}@if($campaign->sponsor_url) <a href="{{ $campaign->sponsor_url }}" rel="sponsored" style="color:#8b262c">Learn more</a>@endif</div>
</td></tr>
