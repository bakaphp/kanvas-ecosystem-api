@use('Kanvas\Connectors\SalesAssist\DataTransferObject\EmailVehicle')
<div style="font-family:Arial,Helvetica,sans-serif;font-size:17px;font-weight:bold;color:#1f1f1f;padding:0 0 10px">Similar vehicles you may like</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:580px;margin:0 0 4px">
@foreach (array_chunk($vehicles, 2) as $pair)
    <tr>
    @foreach ($pair as $vehicle)
        <td width="50%" valign="top" style="padding:0 {{ $loop->first ? 6 : 0 }}px 14px {{ $loop->first ? 0 : 6 }}px">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #dddddd;border-radius:8px;overflow:hidden">
                <tr>
                    <td>@if ($vehicle->link !== null)<a href="{{ $vehicle->link }}" target="_blank" style="display:block;border:0;text-decoration:none"><img src="{{ EmailVehicle::thumbnail($vehicle->photos[0]) }}" alt="{{ $vehicle->title }}" width="100%" style="display:block;border:0"></a>@else<img src="{{ EmailVehicle::thumbnail($vehicle->photos[0]) }}" alt="{{ $vehicle->title }}" width="100%" style="display:block;border:0">@endif</td>
                </tr>
                <tr>
                    <td style="font-family:Arial,Helvetica,sans-serif;padding:10px 12px 12px">
                        <div style="font-size:15px;font-weight:bold;color:#1f1f1f;line-height:1.3">{{ $vehicle->title }}</div>
                    @foreach (array_filter([$vehicle->mileage, $vehicle->color]) as $fact)
                        <div style="font-size:13px;line-height:1.5;color:#666666">{{ $fact }}</div>
                    @endforeach
                    @if ($vehicle->link !== null)
                        <a href="{{ $vehicle->link }}" style="display:inline-block;padding:8px 0 0;font-size:13px;font-weight:bold;color:#1a56b0">See details</a>
                    @endif
                    </td>
                </tr>
            </table>
        </td>
    @endforeach
    @if (count($pair) === 1)
        <td width="50%"></td>
    @endif
    </tr>
@endforeach
</table>
