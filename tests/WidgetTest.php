<?php

declare(strict_types=1);

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Models\ProactiveState;
use Deinte\SupportChat\SupportChat;
use Deinte\SupportChat\View\Components\Widget;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
    config([
        'support-chat.agent' => ['name' => 'Support team', 'role' => 'Usually replies in minutes', 'avatar' => null],
        'support-chat.copy' => ['greeting' => 'Custom greeting'],
        'support-chat.theme' => ['primary' => '#4A1F3D', 'font' => "'Outfit', sans-serif", 'bad;name' => 'x', 'z' => 'red; } body { display:none'],
        'support-chat.proactive.triggers' => [
            ['key' => 'pricing', 'paths' => ['pricing'], 'after_seconds' => 20, 'audience' => 'all', 'message' => 'Questions about pricing?'],
            ['key' => 'members', 'routes' => ['sc-test.*'], 'idle_seconds' => 30, 'audience' => 'auth', 'message' => 'Need a hand?'],
            ['key' => 'guests', 'routes' => ['sc-test.*'], 'after_seconds' => 5, 'audience' => 'guest', 'message' => 'Welcome!'],
        ],
        'support-chat.position.pages' => [['paths' => ['pricing'], 'bottom' => 96, 'avoid' => ['.sticky-bar']]],
    ]);
});

/**
 * Render the component for a page. A synthetic request instead of a test route:
 * a host catch-all registered earlier would win over a route added here.
 */
function scRenderWidget(string $uri, ?string $routeName = null, ?string $cookie = null, string $tag = '<x-support-chat::widget />'): string
{
    $request = Request::create(url($uri), 'GET', [], $cookie === null ? [] : [SupportChat::COOKIE => $cookie]);
    $route = (new Route(['GET'], ltrim(parse_url($uri, PHP_URL_PATH), '/'), fn () => null))->bind($request);

    if ($routeName !== null) {
        $route->name($routeName);
    }

    $request->setRouteResolver(fn () => $route);
    $request->setLaravelSession(app('session')->driver());
    app()->instance('request', $request);

    return Blade::render($tag);
}

function scWidgetConfig(string $html): array
{
    preg_match('#<script type="application/json" data-support-chat-config>(.*?)</script>#s', $html, $m);

    return json_decode($m[1] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
}

it('renders the root element, the bootstrap inside it and the deferred script, but no page stylesheet', function () {
    $html = scRenderWidget('/sc-test/page?support-chat=open', 'sc-test.page');

    expect($html)->toMatch('#<div data-support-chat[^>]*>\s*<script type="application/json" data-support-chat-config>.*?</script>\s*</div>#s')
        ->toMatch('#<script src="[^"]+/support-chat/assets/widget\.[a-f0-9]{16}\.js" defer></script>#')
        ->toContain('rel="preload" as="style"')
        ->not->toContain('rel="stylesheet"');

    $config = scWidgetConfig($html);

    expect($config['endpoints']['messages'])->toEndWith('/support-chat/messages')
        ->and($config['stylesheet'])->toMatch('#/support-chat/assets/widget\.[a-f0-9]{16}\.css$#')
        ->and($config['csrf'])->not->toBe('')
        ->and($config['agent']['name'])->toBe('Support team')
        ->and($config['stylesheets'])->toBe([])
        ->and($config['identified'])->toBeFalse()
        ->and($config['has_conversation'])->toBeFalse()
        ->and($config['open'])->toBeTrue()
        ->and($config['copy']['greeting'])->toBe('Custom greeting')
        ->and($config['copy']['send'])->toBe(SupportChat::text('send'))
        ->and($config['copy'])->not->toHaveKey('slack_anonymous')
        ->and($config['copy'])->not->toHaveKey('mail_subject')
        ->and(array_keys($config))->toBe([
            'endpoints', 'stylesheet', 'stylesheets', 'agent', 'copy', 'quick_replies', 'privacy_url', 'limits', 'timing', 'broadcast',
            'proactive', 'csrf', 'availability', 'identified', 'has_conversation', 'unread', 'position', 'open', 'visible',
        ]);
});

it('has a default for every copy key the widget reads, in every shipped locale', function (string $locale) {
    app()->setLocale($locale);
    config(['support-chat.copy' => []]);

    $copy = scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'))['copy'];

    foreach (Widget::COPY_KEYS as $key) {
        expect($copy[$key] ?? '')->not->toBe('', "Missing copy key {$key} for {$locale}");
    }

    expect($copy['unread'])->toContain(':count');
})->with(['en', 'nl']);

it('renders the theme as --sc custom properties and drops unsafe names and values', function () {
    $html = scRenderWidget('/sc-test/page', 'sc-test.page');

    preg_match('#<div data-support-chat\s+style="([^"]*)"#', $html, $m);
    $style = html_entity_decode($m[1] ?? '', ENT_QUOTES);

    expect($style)->toContain('--sc-primary: #4A1F3D')
        ->toContain("--sc-font: 'Outfit', sans-serif")
        ->not->toContain('bad;name')
        ->not->toContain('}');
});

it('sends only the triggers and position that match the page and audience', function () {
    $guestPage = scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'));
    expect(array_column($guestPage['proactive']['triggers'], 'key'))->toBe(['guests'])
        ->and($guestPage['position']['bottom'])->toBe(20)
        ->and($guestPage['position']['avoid'])->toBe([]);

    $pricing = scWidgetConfig(scRenderWidget('/pricing'));
    expect(array_column($pricing['proactive']['triggers'], 'key'))->toBe(['pricing'])
        ->and($pricing['proactive']['triggers'][0])->toBe([
            'key' => 'pricing', 'after_seconds' => 20, 'idle_seconds' => null, 'audience' => 'all', 'message' => 'Questions about pricing?',
        ])
        ->and($pricing['position']['bottom'])->toBe(96)
        ->and($pricing['position']['avoid'])->toBe(['.sticky-bar']);

    $this->contexts->actingAs(new VisitorContext(userId: '5'));
    $member = scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'));
    expect($member['identified'])->toBeTrue()
        ->and(array_column($member['proactive']['triggers'], 'key'))->toBe(['members']);
});

it('records proactive state for identified users and leaves dismissed or cooling-down triggers out', function () {
    $this->freezeSecond();
    $this->contexts->actingAs(new VisitorContext(userId: '5'));

    $this->postJson(scUrl('proactive'), ['key' => 'members', 'action' => 'dismissed'])->assertNoContent();
    expect(ProactiveState::query()->sole()->dismissed_at)->not->toBeNull();
    expect(scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'))['proactive']['triggers'])->toBe([]);

    $this->travel(31)->days();
    expect(array_column(scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'))['proactive']['triggers'], 'key'))->toBe(['members']);

    $this->postJson(scUrl('proactive'), ['key' => 'pricing', 'action' => 'shown'])->assertNoContent();
    expect(scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'))['proactive']['triggers'])->toBe([]);

    $this->travel(25)->hours();
    expect(array_column(scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page'))['proactive']['triggers'], 'key'))->toBe(['members']);
});

it('stores no proactive state for anonymous visitors and validates the key', function () {
    $this->postJson(scUrl('proactive'), ['key' => 'pricing', 'action' => 'shown'])->assertNoContent();
    $this->postJson(scUrl('proactive'), ['key' => 'unknown', 'action' => 'shown'])->assertStatus(422);

    expect(ProactiveState::query()->count())->toBe(0);
});

it('reports an existing conversation and its unread count in the bootstrap', function () {
    $conversation = scStart();
    scSlackEvent(scThreadReply($conversation, 'Reply'));

    $config = scWidgetConfig(scRenderWidget('/sc-test/page', 'sc-test.page', $conversation->visitor_token));

    expect($config['has_conversation'])->toBeTrue()->and($config['unread'])->toBe(1);
});

it('escapes copy so it cannot close the bootstrap script', function () {
    config(['support-chat.copy' => ['greeting' => '</script><script>alert(1)</script>']]);

    $html = scRenderWidget('/sc-test/page', 'sc-test.page');

    expect($html)->not->toContain('</script><script>alert(1)')
        ->and(scWidgetConfig($html)['copy']['greeting'])->toBe('</script><script>alert(1)</script>');
});

describe('deferred boot', function () {
    beforeEach(fn () => config(['support-chat.boot' => 'deferred']));

    it('renders markup without anything that depends on the visitor or the page', function () {
        $config = scWidgetConfig(scRenderWidget('/pricing?support-chat=open', 'sc-test.page'));

        expect($config['deferred'])->toBeTrue()
            ->and($config['endpoints']['boot'])->toEndWith('/support-chat/boot')
            ->and($config)->not->toHaveKeys(['csrf', 'availability', 'identified', 'has_conversation', 'unread', 'position', 'open', 'visible'])
            ->and($config['proactive'])->not->toHaveKey('triggers');
    });

    it('answers the visitor half for the page the widget reports, uncached', function () {
        $conversation = scStart();

        $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
            ->getJson(scUrl('boot').'?url='.urlencode('https://elsewhere.example/pricing?support-chat=open'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('has_conversation', true)
            ->assertJsonPath('open', true)
            ->assertJsonPath('visible', true)
            ->assertJsonPath('position.bottom', 96)
            ->assertJsonPath('proactive.triggers.0.key', 'pricing');
    });
});

it('hides the bubble on hidden pages, and says so in the boot answer after navigating there', function () {
    config(['support-chat.hidden' => ['routes' => ['sc-test.*'], 'paths' => ['checkout/*']]]);

    expect(scRenderWidget('/sc-test/page', 'sc-test.page'))->toBe('')
        ->and(scRenderWidget('/checkout/pay'))->toBe('')
        ->and(scRenderWidget('/pricing'))->toContain('data-support-chat');

    $this->getJson(scUrl('boot').'?url=/checkout/pay')->assertJsonPath('visible', false);
});

it('gives the widget the name and picture of a staff reply, never for a visitor message', function () {
    $conversation = scStart();
    $conversation->messages()->create([
        'author' => 'staff', 'body' => 'Hi!', 'slack_ts' => '1800000002.000001',
        'author_name' => 'Sam', 'author_avatar' => 'https://example.com/sam.png',
    ]);

    $messages = $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))->json('messages');

    expect($messages[0])->author->toBe('visitor')->author_name->toBeNull()->author_avatar->toBeNull()
        ->and($messages[1])->author_name->toBe('Sam')->author_avatar->toBe('https://example.com/sam.png');
});

it('hands the widget the host stylesheets from the config and the tag, in that order', function () {
    config(['support-chat.stylesheets' => ['/css/chat.css', '', 42]]);

    $html = scRenderWidget('/sc-test/page', 'sc-test.page', tag: <<<'BLADE'
        <x-support-chat::widget :stylesheets="['/css/holiday.css', '/css/chat.css']" />
        BLADE);

    expect(scWidgetConfig($html)['stylesheets'])->toBe(['/css/chat.css', '/css/holiday.css'])
        ->and($html)->not->toContain('rel="stylesheet"');
});
