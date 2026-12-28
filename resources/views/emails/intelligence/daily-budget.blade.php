<div style="font-family: -apple-system, Segoe UI, Roboto, sans-serif; color: #111; max-width: 720px;">
    <h1 style="margin-bottom: 4px;">{{ $title }}</h1>
    <p style="color: #555; margin-top: 0;">{{ $message }}</p>

    @if ($report['departments'] !== [])
        <h3 style="margin-bottom: 4px;">By department</h3>
        <ul style="padding-left: 20px; line-height: 1.6; margin-top: 0;">
            @foreach ($report['departments'] as $department)
                <li>
                    <strong>{{ $department['name'] }}</strong>: {{ $department['spent'] }}
                    @if ($department['daily_budget'] !== null)
                        of {{ $department['daily_budget'] }} ({{ $department['used'] }})
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    <h3 style="margin-bottom: 4px;">By agent</h3>
    <ul style="padding-left: 20px; line-height: 1.6; margin-top: 0;">
        @foreach (array_slice($report['agents'], 0, 10) as $agent)
            <li><strong>{{ $agent['name'] }}</strong>: {{ $agent['spent'] }}</li>
        @endforeach
    </ul>

    @if ($report['models_without_a_price'] !== [])
        <p style="color: #b45309;">
            No price is known for {{ implode(', ', $report['models_without_a_price']) }}, so the real cost is higher.
        </p>
    @endif

    <hr style="border: none; border-top: 1px solid #e5e5e5; margin: 32px 0 16px;">
    <p style="color: #999; font-size: 12px;">
        {{ $report['day'] }}, {{ $report['timezone'] }}. Sent once a day at 80% and once at 100%.
    </p>
</div>
