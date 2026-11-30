<?php

declare(strict_types=1);

use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    supportChat();
});

it('serves the widget files by content hash with immutable caching', function (string $type, string $mime) {
    $hash = SupportChat::assetHash($type);
    expect($hash)->toBe(substr(hash_file('sha256', SupportChat::assetPath($type)), 0, 16));

    $response = $this->get(scUrl('asset', ['file' => "widget.{$hash}.{$type}"]));

    $response->assertOk()
        ->assertHeader('Content-Type', $mime)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertCookieMissing(config('session.cookie'));
    expect($response->headers->get('Cache-Control'))->toContain('immutable')->toContain('max-age=31536000')
        ->and($response->getContent())->toBe(file_get_contents(SupportChat::assetPath($type)));
})->with([
    ['js', 'text/javascript; charset=utf-8'],
    ['css', 'text/css; charset=utf-8'],
]);

it('serves an outdated hash uncached and refuses other files', function () {
    $this->get(scUrl('asset', ['file' => 'widget.0000000000000000.js']))->assertOk()->assertHeader('Cache-Control', 'no-cache, private');
    $this->get(scUrl('asset', ['file' => 'widget.js']))->assertNotFound();
    $this->get(scUrl('asset', ['file' => 'other.0123456789abcdef.js']))->assertNotFound();
    $this->get(scUrl('asset', ['file' => 'widget.0123456789abcdef.php']))->assertNotFound();
});

it('registers its routes before any catch-all route of the host', function () {
    $routes = array_values(Route::getRoutes()->getRoutes());
    $packageIndexes = [];
    $catchAllIndexes = [];

    foreach ($routes as $index => $route) {
        if (str_starts_with((string) $route->getName(), 'support-chat.')) {
            $packageIndexes[] = $index;
        }

        if (preg_match('#^\{(\w+)\}$#', $route->uri(), $m) && ($route->wheres[$m[1]] ?? null) === '.*') {
            $catchAllIndexes[] = $index;
        }
    }

    expect($packageIndexes)->toHaveCount(9);

    if ($catchAllIndexes !== []) {
        expect(max($packageIndexes))->toBeLessThan(min($catchAllIndexes));
    }
});

it('answers its own JSON on the application host instead of a catch-all page', function () {
    $this->getJson(scUrl('conversation'))->assertOk()->assertJsonStructure(['conversation', 'messages', 'unread', 'availability', 'server_time']);
    $this->postJson(scUrl('slack.events'))->assertForbidden();
});
