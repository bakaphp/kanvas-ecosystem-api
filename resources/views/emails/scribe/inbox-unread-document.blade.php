<div style="font-family: -apple-system, Segoe UI, Roboto, sans-serif; color: #111; max-width: 720px;">
    <h1 style="margin-bottom: 4px; font-size: 20px;">{{ $headline }}</h1>
    <p style="color: #555; margin-top: 0;">{{ $company_name }} · accounting inbox</p>

    <p style="background: #fff4e5; border-left: 3px solid #d97706; padding: 10px 12px; margin: 16px 0;">
        Nothing was created from this document.
    </p>

    <ul style="padding-left: 18px;">
        @if ($subject_line)
            <li style="margin-bottom: 6px;">Email subject: {{ $subject_line }}</li>
        @endif
        @if ($file_name)
            <li style="margin-bottom: 6px;">File: {{ $file_name }}</li>
        @endif
        <li style="margin-bottom: 6px;">{{ $reason }}</li>
        <li style="margin-bottom: 6px;">It is on the inbox log #{{ $inbox_log_id }}.</li>
    </ul>
</div>
