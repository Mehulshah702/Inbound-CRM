<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Names as WhatsApp Web shows them: the name saved in the phone's contacts first, then the person's own WhatsApp name.
        Schema::table('contacts', function (Blueprint $t) {
            $t->string('saved_name', 120)->nullable();    // from the phone's address book
            $t->string('wa_name', 120)->nullable();       // the name they set in WhatsApp ("~Ramesh")
            $t->string('name_source', 10)->nullable();    // phone | wa | user (typed in Pilot: never overwritten)
        });
        // Every name the phone knows, also for people who have not written yet, so a new chat starts with the right name.
        Schema::create('wa_names', function (Blueprint $t) {
            $t->id();
            $t->string('phone_key', 20)->unique();
            $t->string('saved_name', 120)->nullable();
            $t->string('wa_name', 120)->nullable();
            $t->timestamps();
        });
        // Chats removed from Pilot: older history from the phone must not bring them back.
        Schema::create('removed_chats', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('channel_id')->nullable();
            $t->string('phone_key', 20)->index();
            $t->timestamp('removed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('removed_chats');
        Schema::dropIfExists('wa_names');
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn(['saved_name', 'wa_name', 'name_source']));
    }
};
