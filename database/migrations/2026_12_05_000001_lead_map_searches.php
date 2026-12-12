<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lead map searches are kept: they keep running when you open another page, and you can open old ones again.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lead_map_searches')) {
            return;
        }
        Schema::create('lead_map_searches', function (Blueprint $t) {
            $t->id();
            $t->string('text', 300);
            $t->string('what', 120);
            $t->string('where_name', 120);
            $t->text('place')->nullable();          // centre, box, outline
            $t->text('query')->nullable();          // kinds, words
            $t->text('sources')->nullable();        // google, osm, web, count
            $t->string('status', 12)->default('running')->index(); // running | done | failed
            $t->text('steps')->nullable();
            $t->longText('items')->nullable();
            $t->string('error', 300)->nullable();
            $t->unsignedBigInteger('list_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_map_searches');
    }
};
