<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_chat_conversations', function (Blueprint $table) {
            // When the "visitor is online" reaction went on the Slack thread; null while it is off.
            $table->timestamp('presence_marked_at')->nullable()->after('last_seen_at')->index();
        });

        Schema::table('support_chat_messages', function (Blueprint $table) {
            // Written through the mailed continue link without signing in to the account that owns the chat.
            $table->boolean('via_mail_link')->default(false)->after('author_avatar');
        });
    }

    public function down(): void
    {
        Schema::table('support_chat_conversations', function (Blueprint $table) {
            $table->dropIndex(['presence_marked_at']);
            $table->dropColumn('presence_marked_at');
        });

        Schema::table('support_chat_messages', function (Blueprint $table) {
            $table->dropColumn('via_mail_link');
        });
    }
};
