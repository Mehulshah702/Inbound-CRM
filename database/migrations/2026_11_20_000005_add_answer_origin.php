<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Answers the AI found on the internet are saved as suggestions for the owner to check. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kb_articles', function (Blueprint $t) {
            $t->string('origin', 10)->default('owner');   // owner | web
            $t->string('source_url', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kb_articles', fn (Blueprint $t) => $t->dropColumn(['origin', 'source_url']));
    }
};
