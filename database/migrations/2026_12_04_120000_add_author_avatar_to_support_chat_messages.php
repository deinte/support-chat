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
            // Profile picture of whoever wrote a staff reply; a snapshot, like author_name.
            $table->string('author_avatar', 500)->nullable()->after('author_name');
        });
    }

    public function down(): void
    {
        Schema::table('support_chat_messages', function (Blueprint $table) {
            $table->dropColumn('author_avatar');
        });
    }
};
