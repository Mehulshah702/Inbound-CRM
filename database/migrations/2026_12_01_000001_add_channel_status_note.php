<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $t) {
            $t->string('status_note', 300)->nullable();   // what the gateway says about the connection (why it dropped, what to do)
        });
    }

    public function down(): void
    {
        Schema::table('channels', fn (Blueprint $t) => $t->dropColumn('status_note'));
    }
};
