<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

afterEach(fn () => File::delete(config_path('support-chat.php')));

it('publishes the config file and points to the Slack setup', function () {
    File::delete(config_path('support-chat.php'));

    $this->artisan('support-chat:install')
        ->expectsConfirmation('Would you like to run the migrations now?', 'no')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->expectsOutputToContain('SLACK_SUPPORT_BOT_TOKEN')
        ->assertSuccessful();

    expect(File::exists(config_path('support-chat.php')))->toBeTrue();
});
