<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Custom fields on the lead card: the owner adds their own fields; values live on each lead.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'custom')) {
            Schema::table('leads', fn (Blueprint $t) => $t->text('custom')->nullable());
        }
    }

    public function down(): void
    {
    }
};
