{!! $visitorName ? __('support-chat::support-chat.mail_greeting_named', ['name' => $visitorName]) : __('support-chat::support-chat.mail_greeting') !!}

{!! __('support-chat::support-chat.mail_intro', ['name' => $agentName]) !!}

@foreach ($messages as $message)
{!! $message->body !!}

@endforeach
{!! __('support-chat::support-chat.mail_action') !!}: {!! $continueUrl !!}

{!! __('support-chat::support-chat.mail_footer', ['days' => (int) config('support-chat.continue.link_days', 7)]) !!}
