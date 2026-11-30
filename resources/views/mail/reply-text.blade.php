{!! $visitorName ? \Deinte\SupportChat\SupportChat::text('mail_greeting_named', ['name' => $visitorName]) : \Deinte\SupportChat\SupportChat::text('mail_greeting') !!}

{!! \Deinte\SupportChat\SupportChat::text('mail_intro', ['name' => $agentName]) !!}

@foreach ($messages as $message)
{!! $message->body !!}

@endforeach
{!! \Deinte\SupportChat\SupportChat::text('mail_action') !!}: {!! $continueUrl !!}

{!! \Deinte\SupportChat\SupportChat::text('mail_footer', ['days' => (int) config('support-chat.continue.link_days', 7)]) !!}
