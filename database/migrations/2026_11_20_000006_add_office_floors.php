<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Offices can sit on any floor of the 3D building (null = placed automatically). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('departments', 'floor')) {
            Schema::table('departments', fn (Blueprint $t) => $t->unsignedTinyInteger('floor')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('departments', 'floor')) {
            Schema::table('departments', fn (Blueprint $t) => $t->dropColumn('floor'));
        }
    }
};
