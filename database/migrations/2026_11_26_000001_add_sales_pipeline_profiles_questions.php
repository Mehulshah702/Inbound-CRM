<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $t) {
            $t->decimal('value', 12, 2)->nullable();      // expected deal value
            $t->json('profile')->nullable();              // what the AI has understood about this customer
        });

        // Questions an AI employee asks a person during a chat ("AI asks you"), and the answers.
        Schema::create('questions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id')->nullable()->index();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('kind', 20)->default('question');   // question | handoff | complaint
            $t->text('question');
            $t->text('customer_said')->nullable();         // the customer's message that raised it
            $t->string('status', 12)->default('open')->index(); // open | answered | dismissed
            $t->text('answer')->nullable();                // what the person told the AI
            $t->text('reply')->nullable();                 // what was sent to the customer
            $t->unsignedBigInteger('answered_by')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
        Schema::table('leads', function (Blueprint $t) {
            $t->dropColumn(['value', 'profile']);
        });
    }
};
