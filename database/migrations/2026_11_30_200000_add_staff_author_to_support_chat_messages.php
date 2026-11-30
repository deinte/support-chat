<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_chat_messages', function (Blueprint $table) {
            // Who wrote a staff reply in Slack; the name is a snapshot taken when it arrived.
            $table->string('slack_user_id')->nullable()->after('slack_ts');
            $table->string('author_name')->nullable()->after('slack_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('support_chat_messages', function (Blueprint $table) {
            $table->dropColumn(['slack_user_id', 'author_name']);
        });
    }
};
