<div style="font-family: -apple-system, Segoe UI, Roboto, sans-serif; color: #111; max-width: 720px;">
    <h1 style="margin-bottom: 4px; font-size: 20px;">{{ $headline }}</h1>
    <p style="color: #555; margin-top: 0;">{{ $company_name }} · customer PO intake</p>

    @if ($kind !== 'received')
        <p style="background: #fff4e5; border-left: 3px solid #d97706; padding: 10px 12px; margin: 16px 0;">
            {{ $kind === 'quote_failed' ? 'The quote was not created in the ERP.' : 'Nothing was created: the PO needs a person.' }}
        </p>
    @endif

    @if (! empty($details))
        <ul style="padding-left: 18px;">
            @foreach ($details as $detail)
                <li style="margin-bottom: 6px;">{{ $detail }}</li>
            @endforeach
        </ul>
    @endif

    @if ($link)
        <p style="margin-top: 20px;"><a href="{{ $link }}">Open it in Kanvas</a></p>
    @endif
</div>
