<?php

declare(strict_types=1);

namespace Deinte\SupportChat;

use Deinte\SupportChat\Console\PruneConversations;
use Deinte\SupportChat\Console\SweepVisitorPresence;
use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Contracts\InboundEmailDriver;
use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Contracts\StaffNameResolver;
use Deinte\SupportChat\Slack\SlackConnector;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class SupportChatServiceProvider extends PackageServiceProvider
{
    /** @var array<class-string, string> contract => config key under support-chat.contracts */
    protected const CONTRACTS = [
        ContextProvider::class => 'context_provider',
        Availability::class => 'availability',
        ReplyNotifier::class => 'reply_notifier',
        InboundEmailDriver::class => 'inbound_email_driver',
        SlackClient::class => 'slack_client',
        StaffNameResolver::class => 'staff_name_resolver',
    ];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('support-chat')
            ->hasConfigFile()
            ->hasViews('support-chat')
            ->hasTranslations()
            ->discoversMigrations()
            ->runsMigrations()
            ->hasCommand(PruneConversations::class)
            ->hasCommand(SweepVisitorPresence::class)
            ->hasInstallCommand(function (InstallCommand $command): void {
                $command
                    ->publishConfigFile()
                    ->askToRunMigrations()
                    ->endWith(function (InstallCommand $command): void {
                        $command->info('Next: create the Slack app from the manifest in the README, set SLACK_SUPPORT_BOT_TOKEN,');
                        $command->info('SLACK_SUPPORT_SIGNING_SECRET and SLACK_SUPPORT_CHANNEL, set SUPPORT_CHAT_ENABLED=true and');
                        $command->info('put <x-support-chat::widget /> before </body> in your layouts.');
                    })
                    ->askToStarRepoOnGitHub('deinte/support-chat');
            });
    }

    public function packageRegistered(): void
    {
        foreach (self::CONTRACTS as $contract => $key) {
            $this->app->bind($contract, fn ($app) => $app->make(config("support-chat.contracts.{$key}")));
        }

        // Built per use from config: the token or timeout may change after boot (tests, tenants).
        $this->app->bind(SlackConnector::class, fn (): SlackConnector => SlackConnector::fromConfig());
    }

    public function packageBooted(): void
    {
        Blade::componentNamespace('Deinte\\SupportChat\\View\\Components', 'support-chat');

        $this->registerRoutes();

        // Registered always, run only while active: config can change after boot.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('support-chat:prune')
                ->daily()
                ->when(fn (): bool => SupportChat::active());

            $schedule->command('support-chat:presence')
                ->everyMinute()
                ->when(fn (): bool => SupportChat::active() && SupportChat::presenceEmoji() !== null);
        });
    }

    /**
     * Registered from boot, so before the host's own route files (which the
     * framework loads once the application has booted). A host catch-all such as
     * Route::any('/{any}') therefore never shadows these routes.
     */
    protected function registerRoutes(): void
    {
        $root = dirname(__DIR__);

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
