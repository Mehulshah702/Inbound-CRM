<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every action an employee carries out (create a lead, send a message…), and notes and labels on leads. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_actions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable()->index();
            $t->unsignedBigInteger('agent_id')->nullable()->index();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->string('action', 40);
            $t->json('input')->nullable();
            $t->text('result')->nullable();          // short, readable summary of what happened
            $t->string('status', 16)->default('done'); // done | failed | waiting (for approval) | refused
            $t->timestamps();
        });

        Schema::table('leads', function (Blueprint $t) {
            $t->text('notes')->nullable();
            $t->json('labels')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn(['notes', 'labels']));
        Schema::dropIfExists('agent_actions');
    }
};
