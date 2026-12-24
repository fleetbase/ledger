<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body style="margin:0; padding:0; background:#eef2f7; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif; color:#1f2937;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef2f7; padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:680px;">
                    <tr>
                        <td align="center" style="padding:0 0 22px;">
                            @if ($companyLogoUrl)
                                <img src="{{ $companyLogoUrl }}" alt="{{ $companyName }}" style="max-height:48px; max-width:180px; display:block;">
                            @else
                                <div style="font-size:22px; line-height:28px; font-weight:700; color:#111827;">{{ $companyName }}</div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="background:#ffffff; border:1px solid #dce3ec; border-radius:14px; padding:30px 32px 34px;">
                            <div style="font-size:12px; line-height:16px; font-weight:700; color:#64748b;">{{ $kind }}</div>
                            <h1 style="margin:8px 0 8px; font-size:26px; line-height:34px; color:#111827;">{{ $title }}</h1>
                            <p style="margin:0 0 22px; font-size:15px; line-height:24px; color:#475569;">{!! nl2br(e($text)) !!}</p>
                            @if ($facts)
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #dbe3ed;">
                                    @foreach ($facts as $name => $value)
                                        <tr>
                                            <td style="padding:10px 0; border-bottom:1px solid #edf1f5; font-size:14px; line-height:20px; color:#64748b;">{{ $name }}</td>
                                            <td align="right" style="padding:10px 0; border-bottom:1px solid #edf1f5; font-size:14px; line-height:20px; font-weight:600; color:#111827;">{{ $value }}</td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endif
                            @if ($columns)
                                <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                    <thead>
                                        <tr>
                                            @foreach ($columns as $column)
                                                <th align="{{ $loop->last ? 'right' : 'left' }}" style="padding:0 0 10px; border-bottom:1px solid #dbe3ed; font-size:12px; line-height:16px; font-weight:600; color:#64748b;">{{ $column }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($rows as $row)
                                            <tr>
                                                @foreach ($row['cells'] as $cell)
                                                    <td align="{{ $loop->last ? 'right' : 'left' }}" style="padding:12px 0; border-bottom:1px solid #edf1f5; font-size:14px; line-height:21px; white-space:nowrap; color:{{ $row['is_late'] && $loop->index === 2 ? '#b91c1c' : '#111827' }};">
                                                        @if ($loop->first)
                                                            <a href="{{ $row['url'] }}" style="color:#1d4ed8; font-weight:600; text-decoration:none;">{{ $cell }}</a>
                                                        @else
                                                            {{ $cell }}
                                                        @endif
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                            @if ($button)
                                <div style="padding-top:28px; text-align:center;">
                                    <a href="{{ $button[1] }}" style="display:inline-block; background:#111827; color:#ffffff; text-decoration:none; border-radius:7px; padding:12px 20px; font-size:14px; line-height:20px; font-weight:700;">{{ $button[0] }}</a>
                                </div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:18px 10px 0; font-size:12px; line-height:18px; color:#64748b;">Sent by {{ $companyName }}.</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
