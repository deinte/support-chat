<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('support-chat::support-chat.expired_title') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; box-sizing: border-box;
               font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: #f4f4f6; color: #1f1f24; }
        main { max-width: 28rem; background: #fff; border-radius: 16px; padding: 32px; box-shadow: 0 1px 3px rgb(0 0 0 / .08); }
        h1 { margin: 0 0 12px; font-size: 1.375rem; }
        p { margin: 0 0 20px; line-height: 1.5; color: #55555f; }
        a { display: inline-block; padding: 10px 18px; border-radius: 999px; background: #1f1f24; color: #fff; text-decoration: none; }
        a:focus-visible { outline: 2px solid #2557d6; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <h1>{{ __('support-chat::support-chat.expired_title') }}</h1>
        <p>{{ __('support-chat::support-chat.expired_body') }}</p>
        <a href="{{ url(config('support-chat.continue.redirect_to', '/')) }}">{{ __('support-chat::support-chat.expired_action') }}</a>
    </main>
</body>
</html>
