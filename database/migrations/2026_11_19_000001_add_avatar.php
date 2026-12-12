<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each employee's own face, hair, clothes (chosen in the 3D office). Empty = use the preset look. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $t) {
            $t->json('avatar')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $t) {
            $t->dropColumn('avatar');
        });
    }
};
