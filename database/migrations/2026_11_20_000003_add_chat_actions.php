<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WhatsApp chat actions: pin, archive, mark unread, block; replies, reactions and deleted messages. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $t) {
            $t->timestamp('pinned_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->boolean('marked_unread')->default(false);
        });
        Schema::table('contacts', function (Blueprint $t) {
            $t->timestamp('blocked_at')->nullable();
        });
        Schema::table('messages', function (Blueprint $t) {
            $t->unsignedBigInteger('reply_to_id')->nullable();
            $t->json('quote')->nullable();        // {id, text} of the message this one replies to
            $t->json('reactions')->nullable();    // {"customer": "👍", "team": "❤️"}
            $t->timestamp('revoked_at')->nullable();
            $t->boolean('starred')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $t) => $t->dropColumn(['pinned_at', 'archived_at', 'marked_unread']));
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn(['blocked_at']));
        Schema::table('messages', fn (Blueprint $t) => $t->dropColumn(['reply_to_id', 'quote', 'reactions', 'revoked_at', 'starred']));
    }
};
