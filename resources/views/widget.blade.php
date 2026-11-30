<link rel="preload" as="style" href="{{ $stylesheetUrl }}">
<div data-support-chat @if ($style !== '') style="{{ $style }}" @endif>
    <script type="application/json" data-support-chat-config>{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
</div>
<script src="{{ $scriptUrl }}" defer></script>
