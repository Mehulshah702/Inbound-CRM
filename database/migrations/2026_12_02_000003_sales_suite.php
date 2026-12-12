<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Accounts (Ledger Books on the server), stage automations, lead source, customer types and prices, reorder seasons, targets.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ledger_books')) {
            Schema::create('ledger_books', function (Blueprint $t) {
                $t->id();
                $t->longText('data');            // the whole Ledger Books database (JSON), same shape as the app's own backup file
                $t->unsignedInteger('version')->default(0);
                $t->string('updated_by', 120)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('ledger_reminders')) {
            Schema::create('ledger_reminders', function (Blueprint $t) {
                $t->id();
                $t->string('party_id', 60)->index();
                $t->string('doc_id', 60)->nullable();
                $t->unsignedTinyInteger('step')->default(1);
                $t->decimal('amount', 14, 2)->default(0);
                $t->timestamp('sent_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('stage_rules')) {
            Schema::create('stage_rules', function (Blueprint $t) {
                $t->id();
                $t->string('pipeline', 24)->nullable();          // null = main
                $t->string('stage', 24);
                $t->string('trigger', 20)->default('enter');     // enter | quiet (no reply for N days in this stage) | stay (N days in this stage)
                $t->unsignedInteger('days')->default(0);
                $t->string('action', 20);                        // message | ai_message | file | task | move | temperature | tag | assign | notify
                $t->text('value')->nullable();                   // message text, file id, stage key, tag, agent id …
                $t->boolean('is_active')->default(true);
                $t->unsignedInteger('runs')->default(0);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('stage_rule_runs')) {
            Schema::create('stage_rule_runs', function (Blueprint $t) {
                $t->id();
                $t->foreignId('stage_rule_id')->index();
                $t->foreignId('lead_id')->index();
                $t->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('sales_targets')) {
            Schema::create('sales_targets', function (Blueprint $t) {
                $t->id();
                $t->foreignId('agent_id')->nullable()->index();  // null = whole company
                $t->string('month', 7);                         // 2026-12
                $t->decimal('revenue', 14, 2)->default(0);
                $t->unsignedInteger('won')->default(0);
                $t->timestamps();
            });
        }
        if (! Schema::hasColumn('leads', 'source')) {
            Schema::table('leads', function (Blueprint $t) {
                $t->string('source', 30)->nullable()->index();
                $t->timestamp('stage_at')->nullable();
            });
        }
        \Illuminate\Support\Facades\DB::table('leads')->whereNull('stage_at')->update(['stage_at' => \Illuminate\Support\Facades\DB::raw('updated_at')]);
        \Illuminate\Support\Facades\DB::table('leads')->whereNull('source')->whereNotNull('campaign_id')->update(['source' => 'ad']);
        \Illuminate\Support\Facades\DB::table('leads')->whereNull('source')->whereIn('id', \Illuminate\Support\Facades\DB::table('conversations')->whereNotNull('lead_id')->select('lead_id'))->update(['source' => 'whatsapp']);
        if (! Schema::hasColumn('contacts', 'customer_type')) {
            Schema::table('contacts', fn (Blueprint $t) => $t->string('customer_type', 20)->nullable());
        }
        if (! Schema::hasColumn('products', 'reorder_days')) {
            Schema::table('products', function (Blueprint $t) {
                $t->unsignedSmallInteger('reorder_days')->nullable();
                $t->string('season_months', 40)->nullable();     // "6,7" = remind past buyers in June and July
                $t->json('prices')->nullable();                  // {"retailer": 410, "dealer": 380, "distributor": 350}
                $t->string('hsn', 12)->nullable();
                $t->decimal('gst_rate', 5, 2)->nullable();
                $t->string('unit', 12)->nullable();
            });
        }
        if (! Schema::hasColumn('orders', 'season_asked')) {
            Schema::table('orders', fn (Blueprint $t) => $t->string('season_asked', 12)->nullable());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_books');
        Schema::dropIfExists('ledger_reminders');
        Schema::dropIfExists('stage_rules');
        Schema::dropIfExists('stage_rule_runs');
        Schema::dropIfExists('sales_targets');
    }
};
