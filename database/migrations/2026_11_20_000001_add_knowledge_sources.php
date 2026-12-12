<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Knowledge base: files, websites and long notes ("sources"), split into searchable passages ("chunks").
 * Q&A answers (kb_articles) are searched the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kb_sources', function (Blueprint $t) {
            $t->id();
            $t->string('type', 12);                       // file | website | note
            $t->string('title');
            $t->string('category', 20)->default('other');
            $t->string('url', 1000)->nullable();          // website start page
            $t->string('path')->nullable();               // stored file (storage/app/...)
            $t->string('file_name')->nullable();
            $t->string('mime', 120)->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->longText('body')->nullable();             // note text
            $t->text('description')->nullable();          // what a sendable file is, for the AI
            $t->string('status', 12)->default('ready');   // queued | reading | ready | failed
            $t->string('error', 500)->nullable();
            $t->json('meta')->nullable();                 // crawler queue, seen pages, limits
            $t->unsignedInteger('pages')->default(0);
            $t->unsignedInteger('chars')->default(0);
            $t->boolean('is_active')->default(true);
            $t->boolean('shareable')->default(false);     // the AI may send this file to customers
            $t->boolean('always_use')->default(false);    // always given to the AI (tone, key policies)
            $t->unsignedInteger('used_count')->default(0);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });

        Schema::create('kb_chunks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('source_id')->nullable()->index();
            $t->unsignedBigInteger('article_id')->nullable()->index();
            $t->string('title', 300)->nullable();
            $t->string('url', 1000)->nullable();
            $t->text('content');
            $t->text('search');                           // lower-case text used for matching
            $t->unsignedInteger('position')->default(0);
            $t->unsignedInteger('chars')->default(0);
            $t->boolean('active')->default(true)->index();
        });

        Schema::table('kb_articles', function (Blueprint $t) {
            $t->string('keywords', 500)->nullable();
            $t->boolean('always_use')->default(false);
            $t->unsignedInteger('used_count')->default(0);
            $t->timestamp('last_used_at')->nullable();
        });

        // Make the answers already written searchable.
        foreach (\App\Models\KbArticle::all() as $a) {
            \App\Pilot\Knowledge\Knowledge::indexArticle($a);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kb_chunks');
        Schema::dropIfExists('kb_sources');
        Schema::table('kb_articles', function (Blueprint $t) {
            $t->dropColumn(['keywords', 'always_use', 'used_count', 'last_used_at']);
        });
    }
};
