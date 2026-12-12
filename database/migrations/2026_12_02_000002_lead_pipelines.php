<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Leads can sit in more than one pipeline ("Dealers", "Farmers"...). Empty means the main sales pipeline.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'pipeline')) {
            Schema::table('leads', function (Blueprint $t) {
                $t->string('pipeline', 24)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'pipeline')) {
            Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('pipeline'));
        }
    }
};
