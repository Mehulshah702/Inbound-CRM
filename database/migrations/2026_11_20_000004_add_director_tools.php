<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Director tools: detailed roles (abilities, which chats and leads they see, discount limit),
 * who each employee reports to, and the reports employees send when they finish work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $t) {
            $t->json('abilities')->nullable();              // null = older role: everything its areas allow
            $t->string('data_scope', 10)->default('all');   // own | all: which chats and leads they see
            $t->unsignedTinyInteger('max_discount')->nullable();
            $t->string('description', 300)->nullable();
            $t->string('color', 9)->nullable();
        });
        Schema::table('agents', function (Blueprint $t) {
            $t->unsignedBigInteger('reports_to_id')->nullable();   // empty = reports to the Director
        });
        Schema::create('director_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id')->nullable()->index();
            $t->unsignedBigInteger('task_id')->nullable()->index();
            $t->unsignedBigInteger('to_agent_id')->nullable();       // who it was reported to (the Director by default)
            $t->string('kind', 12)->default('done');                 // done | failed | note | chat
            $t->string('title');
            $t->text('summary')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('director_reports');
        Schema::table('agents', fn (Blueprint $t) => $t->dropColumn('reports_to_id'));
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn(['abilities', 'data_scope', 'max_discount', 'description', 'color']));
    }
};
