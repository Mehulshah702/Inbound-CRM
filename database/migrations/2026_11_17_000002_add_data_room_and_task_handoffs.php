<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The data room (every result an employee produces) and tasks that hand their result to the next employee. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id')->nullable()->index();
            $t->unsignedBigInteger('task_id')->nullable()->index();
            $t->string('title');
            $t->string('kind', 20)->default('result');      // research | writing | analysis | notes | result
            $t->longText('body');                            // Markdown
            $t->json('sources')->nullable();                 // [{title, url}] when the web was searched
            $t->boolean('web')->default(false);              // true when live web search was used
            $t->string('file_path')->nullable();             // copy inside storage/app/dataroom
            $t->string('drive_status', 20)->nullable();      // saved | failed | null (not asked)
            $t->string('drive_ref')->nullable();             // link or path of the copy
            $t->timestamps();
        });

        Schema::table('tasks', function (Blueprint $t) {
            $t->string('kind', 12)->default('auto');         // auto | research | write | analyse
            $t->unsignedBigInteger('next_agent_id')->nullable();   // who gets the result next
            $t->text('next_instructions')->nullable();       // what they should do with it
            $t->unsignedBigInteger('parent_task_id')->nullable();  // the task whose result this one builds on
            $t->unsignedBigInteger('document_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $t) => $t->dropColumn(['kind', 'next_agent_id', 'next_instructions', 'parent_task_id', 'document_id']));
        Schema::dropIfExists('documents');
    }
};
