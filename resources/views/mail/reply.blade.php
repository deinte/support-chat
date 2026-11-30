<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:24px;background:#f4f4f6;font-family:system-ui,-apple-system,'Segoe UI',sans-serif;color:#1f1f24;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;">
        <tr><td style="padding:28px;">
            <p style="margin:0 0 16px;font-size:16px;line-height:1.5;">
                {{ $visitorName ? \Deinte\SupportChat\SupportChat::text('mail_greeting_named', ['name' => $visitorName]) : \Deinte\SupportChat\SupportChat::text('mail_greeting') }}
            </p>
            <p style="margin:0 0 16px;font-size:16px;line-height:1.5;">{{ \Deinte\SupportChat\SupportChat::text('mail_intro', ['name' => $agentName]) }}</p>
            @foreach ($messages as $message)
                <div style="margin:0 0 12px;padding:14px 16px;background:#f4f4f6;border-radius:12px;font-size:15px;line-height:1.5;white-space:pre-wrap;">{{ $message->body }}</div>
            @endforeach
            <p style="margin:24px 0;">
                <a href="{{ $continueUrl }}" style="display:inline-block;padding:12px 22px;border-radius:999px;background:#1f1f24;color:#ffffff;text-decoration:none;font-size:15px;">{{ \Deinte\SupportChat\SupportChat::text('mail_action') }}</a>
            </p>
            <p style="margin:0;font-size:13px;line-height:1.5;color:#55555f;">{{ \Deinte\SupportChat\SupportChat::text('mail_footer', ['days' => (int) config('support-chat.continue.link_days', 7)]) }}</p>
        </td></tr>
    </table>
</body>
</html>
