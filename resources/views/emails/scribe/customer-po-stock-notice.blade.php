@use('Baka\Support\Number')
<div style="font-family: -apple-system, Segoe UI, Roboto, sans-serif; color: #111; max-width: 720px;">
    <h1 style="margin-bottom: 4px; font-size: 20px;">Availability for your PO {{ $po }}</h1>
    <p style="color: #555; margin-top: 0;">{{ $company_name }}@if ($customer_name) · {{ $customer_name }}@endif</p>

    <p>Some items on your PO are not fully available. This is the order with what we have today.</p>

    @if ($note)
        <p style="white-space: pre-line;">{{ $note }}</p>
    @endif

    <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
        <thead>
            <tr style="border-bottom: 2px solid #ddd; text-align: left;">
                <th style="padding: 6px;">SKU</th>
                <th style="padding: 6px;">Item</th>
                <th style="padding: 6px; text-align: right;">Ordered</th>
                <th style="padding: 6px; text-align: right;">Available</th>
                <th style="padding: 6px; text-align: right;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($notice['lines'] as $line)
                <tr style="border-bottom: 1px solid #eee;{{ $line['available'] < $line['ordered'] ? ' background: #fff4e5;' : '' }}">
                    <td style="padding: 6px;">{{ $line['sku'] }}</td>
                    <td style="padding: 6px;">{{ $line['description'] }}</td>
                    <td style="padding: 6px; text-align: right;">{{ Number::withoutTrailingZeros($line['ordered']) }}</td>
                    <td style="padding: 6px; text-align: right;">{{ Number::withoutTrailingZeros($line['available']) }}</td>
                    <td style="padding: 6px; text-align: right;">{{ $line['line_total'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p style="text-align: right;">Ordered: {{ $notice['ordered_total'] }}<br>
        <strong>Available: {{ $notice['available_total'] }}</strong></p>
</div>
