<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Where a customer is on the map (looked up once from their address or city), for the lead card map and "customers nearby".
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('contacts', 'lat')) {
            Schema::table('contacts', function (Blueprint $t) {
                $t->decimal('lat', 10, 7)->nullable();
                $t->decimal('lon', 10, 7)->nullable();
                $t->string('geo_from', 300)->nullable();   // the text that was looked up (looked up again when it changes)
                $t->boolean('geo_exact')->default(false);
            });
        }
    }

    public function down(): void
    {
    }
};
