<?php

declare(strict_types=1);

namespace Deinte\SupportChat;

use Deinte\SupportChat\Console\PruneConversations;
use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Contracts\InboundEmailDriver;
use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Contracts\StaffNameResolver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class SupportChatServiceProvider extends ServiceProvider
{
    /** @var array<class-string, string> contract => config key under support-chat.contracts */
    private const CONTRACTS = [
        ContextProvider::class => 'context_provider',
        Availability::class => 'availability',
        ReplyNotifier::class => 'reply_notifier',
        InboundEmailDriver::class => 'inbound_email_driver',
        SlackClient::class => 'slack_client',
        StaffNameResolver::class => 'staff_name_resolver',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/support-chat.php', 'support-chat');

        foreach (self::CONTRACTS as $contract => $key) {
            $this->app->bind($contract, fn ($app) => $app->make(config("support-chat.contracts.{$key}")));
        }
    }

    public function boot(): void
    {
        $root = dirname(__DIR__);

        $this->loadMigrationsFrom("{$root}/database/migrations");
        $this->loadTranslationsFrom("{$root}/lang", 'support-chat');
        $this->loadViewsFrom("{$root}/resources/views", 'support-chat');

        Blade::componentNamespace('Deinte\\SupportChat\\View\\Components', 'support-chat');

        $this->registerRoutes($root);

        if ($this->app->runningInConsole()) {
            $this->commands([PruneConversations::class]);

            $this->publishes(["{$root}/config/support-chat.php" => config_path('support-chat.php')], 'support-chat-config');
            $this->publishes(["{$root}/database/migrations" => database_path('migrations')], 'support-chat-migrations');
            $this->publishes(["{$root}/resources/views" => resource_path('views/vendor/support-chat')], 'support-chat-views');
            $this->publishes(["{$root}/lang" => $this->app->langPath('vendor/support-chat')], 'support-chat-lang');
        }

        // Registered always, run only while active: config can change after boot.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('support-chat:prune')
                ->daily()
                ->when(fn (): bool => SupportChat::active());
        });
    }

    /**
     * Registered from boot(), so before the host's own route files (which the
     * framework loads once the application has booted). A host catch-all such as
     * Route::any('/{any}') therefore never shadows these routes.
     */
    private function registerRoutes(string $root): void
    {
        $group = Route::prefix((string) config('support-chat.routes.prefix', 'support-chat'))
            ->name('support-chat.');

        if (filled($domain = config('support-chat.routes.domain'))) {
            $group->domain((string) $domain);
        }

        $group->group(function () use ($root): void {
            $this->loadRoutesFrom("{$root}/routes/web.php");
            $this->loadRoutesFrom("{$root}/routes/webhooks.php");
        });
    }
}
