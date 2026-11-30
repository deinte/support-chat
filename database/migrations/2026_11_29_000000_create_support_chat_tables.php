<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 26)->unique();
            $table->string('visitor_token', 64)->unique();
            $table->string('user_id')->nullable()->index();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('status', 16)->default('open')->index();
            $table->string('slack_channel')->nullable();
            $table->string('slack_thread_ts')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('visitor_last_read_at')->nullable();
            $table->timestamp('last_visitor_message_at')->nullable();
            $table->timestamp('last_staff_message_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['slack_channel', 'slack_thread_ts']);
        });

        Schema::create('support_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')
                ->constrained('support_chat_conversations')
                ->cascadeOnDelete();
            $table->string('author', 16);
            $table->text('body');
            $table->string('slack_ts')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'slack_ts']);
        });

        Schema::create('support_chat_proactive_states', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            $table->string('trigger_key', 100);
            $table->unsignedInteger('shown_count')->default(0);
            $table->timestamp('last_shown_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'trigger_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_chat_proactive_states');
        Schema::dropIfExists('support_chat_messages');
        Schema::dropIfExists('support_chat_conversations');
    }
};
