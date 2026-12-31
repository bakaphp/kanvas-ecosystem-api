@use('Kanvas\Connectors\SalesAssist\DataTransferObject\EmailVehicle')
@php
    $photos = preg_grep('#^https?://#i', $vehicle->photos);
@endphp
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:580px;border:1px solid #dddddd;border-radius:8px;overflow:hidden;margin:4px 0 20px">
@if (isset($photos[0]))
    <tr>
        <td><a href="{{ $vehicle->link ?? $photos[0] }}" target="_blank" style="display:block;border:0;text-decoration:none"><img src="{{ $photos[0] }}" alt="{{ $vehicle->title }}" width="100%" style="display:block;border:0"></a></td>
    </tr>
@endif
    <tr>
        <td style="font-family:Arial,Helvetica,sans-serif;padding:16px">
            <div style="font-size:13px;color:#666666">The vehicle you asked about</div>
            <div style="font-size:19px;font-weight:bold;color:#1f1f1f;line-height:1.3;padding-top:2px">{{ $vehicle->title }}</div>
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:10px 0 0">
            @foreach ($vehicle->facts() as $name => $value)
                <tr>
                    <td width="38%" style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#666666;padding:4px 0">{{ $name }}</td>
                    <td style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222222;padding:4px 0">{{ $value }}</td>
                </tr>
            @endforeach
            </table>
        @if ($vehicle->link !== null)
            <a href="{{ $vehicle->link }}" style="display:inline-block;margin:14px 0 0;padding:10px 18px;border-radius:6px;background-color:#1f1f1f;color:#ffffff;font-size:14px;font-weight:bold;text-decoration:none">See this vehicle</a>
        @endif
        </td>
    </tr>
@if ($vehicle->comments !== null)
    <tr>
        <td style="font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#444444;padding:0 16px 16px">
            <div style="font-size:16px;font-weight:bold;color:#1f1f1f;padding:0 0 4px">Comments</div>
            {!! nl2br(e($vehicle->comments)) !!}
        </td>
    </tr>
@endif
@if (isset($photos[0]) && count($photos) > 1)
    <tr>
        <td>
            {{-- Outlook ignores the CSS width and draws a picture at its own size without the attribute. --}}
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
            @foreach (array_chunk(array_slice($photos, 1), 3) as $row)
                <tr>
                @foreach (array_pad($row, 3, null) as $photo)
                    <td width="33%" style="padding:1px">@if ($photo !== null)<a href="{{ $vehicle->link ?? $photo }}" target="_blank" style="display:block;border:0;text-decoration:none"><img src="{{ EmailVehicle::thumbnail($photo) }}" alt="{{ $vehicle->title }}, photo {{ $loop->parent->index * 3 + $loop->iteration + 1 }}" width="191" style="display:block;border:0;width:100%"></a>@endif</td>
                @endforeach
                </tr>
            @endforeach
            </table>
        </td>
    </tr>
@endif
@if ($options !== [])
    <tr>
        <td style="font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.45;color:#444444;padding:16px">
            <div style="font-size:16px;font-weight:bold;color:#1f1f1f">Options</div>
        @foreach ($options as $heading => $items)
            <div style="font-size:14px;font-weight:bold;color:#1f1f1f;padding:12px 0 3px">{{ $heading }}</div>
            @foreach ($items as $item)
            <div style="padding:0 0 2px 10px;text-indent:-10px">&bull; {{ $item }}</div>
            @endforeach
        @endforeach
        </td>
    </tr>
@endif
</table>
