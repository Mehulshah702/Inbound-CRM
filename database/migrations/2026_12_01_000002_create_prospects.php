<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A list of possible customers: from an uploaded sheet or a Google search. Also holds its outreach settings.
        Schema::create('prospect_lists', function (Blueprint $t) {
            $t->id();
            $t->string('name', 150);
            $t->string('source', 20);                       // sheet | google
            $t->text('query')->nullable();                  // the search, or the file name
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('outreach', 12)->default('draft');   // draft | sending | paused | done
            $t->unsignedBigInteger('channel_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable(); // the AI employee who handles the replies
            $t->string('message_mode', 10)->default('ai');  // ai | template
            $t->text('template')->nullable();
            $t->text('goal')->nullable();                   // what the first message should achieve
            $t->unsignedInteger('per_day')->default(30);
            $t->boolean('skip_existing')->default(true);
            $t->string('drive_url', 300)->nullable();
            $t->timestamps();
        });

        Schema::create('prospects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('prospect_list_id')->index();
            $t->string('name', 150)->nullable();
            $t->string('company', 150)->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('phone_key', 15)->nullable()->index();
            $t->string('email', 150)->nullable();
            $t->string('city', 120)->nullable();
            $t->string('address', 300)->nullable();
            $t->string('website', 300)->nullable();
            $t->string('category', 150)->nullable();
            $t->text('notes')->nullable();
            $t->string('source_url', 500)->nullable();      // where a Google lead was found
            $t->unsignedTinyInteger('fit')->nullable();     // 0-100, how well they fit the business (AI)
            $t->string('fit_reason', 300)->nullable();
            $t->string('wa', 8)->default('unknown');        // unknown | yes | no
            $t->string('status', 12)->default('new')->index(); // new | existing | queued | contacted | skipped | failed
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->text('message')->nullable();                // the first message that was sent
            $t->string('error', 300)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->json('extra')->nullable();                  // other columns from the sheet
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospects');
        Schema::dropIfExists('prospect_lists');
    }
};
