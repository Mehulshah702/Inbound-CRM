<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Details of files in WhatsApp messages (photos, videos, voice notes, documents) and of locations and contacts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $t) {
            $t->string('media_mime', 120)->nullable();
            $t->string('media_name')->nullable();
            $t->unsignedBigInteger('media_size')->nullable();
            $t->json('meta')->nullable();   // location, contacts, voice-note length, gateway file still to fetch
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $t) {
            $t->dropColumn(['media_mime', 'media_name', 'media_size', 'meta']);
        });
    }
};
