<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key', 100)->primary();
            $t->longText('value')->nullable();
        });

        // AI employees
        Schema::create('agents', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();          // sales, followup, orders, support, ads, content, manager
            $t->string('name');
            $t->string('title');
            $t->text('persona')->nullable();
            $t->string('color', 20)->default('#7BE0A4');
            $t->boolean('enabled')->default(true);
            $t->string('autonomy', 20)->default('auto'); // auto | approve
            $t->string('status_text')->nullable();
            $t->timestamp('last_active_at')->nullable();
            $t->timestamps();
        });

        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agent_id')->index();
            $t->string('title');
            $t->text('details')->nullable();
            $t->string('status', 20)->default('queued')->index(); // queued, working, done, failed
            $t->string('priority', 10)->default('normal');
            $t->string('source', 20)->default('owner');           // owner | system
            $t->string('repeat', 20)->nullable();                 // null | daily | weekly
            $t->timestamp('due_at')->nullable();
            $t->longText('result')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        Schema::create('activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agent_id')->nullable()->index();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->string('type', 40);
            $t->string('text', 500);
            $t->timestamp('created_at')->nullable()->index();
        });

        // WhatsApp numbers. driver walite = SetuCRM WhatsApp Lite gateway, simulator = built-in test phone.
        Schema::create('channels', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('driver', 20)->default('walite');
            $t->string('session_key', 64)->nullable()->unique();
            $t->string('phone', 32)->nullable();
            $t->string('wa_name')->nullable();
            $t->string('status', 32)->default('idle');
            $t->boolean('is_active')->default(true);
            $t->boolean('ai_enabled')->default(true);
            $t->timestamp('connected_at')->nullable();
            $t->timestamps();
        });

        // Ads
        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('platform', 30)->default('Instagram');
            $t->string('ref_code', 30)->unique();
            $t->string('keyword')->nullable();
            $t->decimal('daily_budget', 12, 2)->default(0);
            $t->string('status', 20)->default('active');
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('campaign_spends', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->index();
            $t->date('date');
            $t->decimal('amount', 12, 2)->default(0);
            $t->unsignedInteger('impressions')->default(0);
            $t->unsignedInteger('clicks')->default(0);
            $t->timestamps();
            $t->unique(['campaign_id', 'date']);
        });

        // CRM
        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('phone', 32)->nullable();
            $t->string('phone_key', 16)->nullable()->index();
            $t->string('language', 20)->nullable();
            $t->string('city')->nullable();
            $t->text('address')->nullable();
            $t->string('pincode', 12)->nullable();
            $t->boolean('opted_out')->default(false);
            $t->timestamps();
        });

        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contact_id')->index();
            $t->unsignedBigInteger('campaign_id')->nullable()->index();
            $t->string('stage', 20)->default('new')->index();  // new, engaged, qualified, order_pending, won, lost
            $t->string('temperature', 10)->default('warm');     // hot, warm, cold
            $t->unsignedTinyInteger('score')->default(30);
            $t->string('interest')->nullable();
            $t->text('summary')->nullable();
            $t->string('mode', 10)->default('ai');              // ai | human
            $t->string('handoff_reason')->nullable();
            $t->json('memory')->nullable();                     // order draft and other working memory
            $t->unsignedTinyInteger('followup_step')->default(0);
            $t->timestamp('next_followup_at')->nullable()->index();
            $t->timestamp('last_inbound_at')->nullable();
            $t->timestamp('last_outbound_at')->nullable();
            $t->timestamp('won_at')->nullable();
            $t->string('lost_reason')->nullable();
            $t->timestamps();
        });

        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->index();
            $t->foreignId('contact_id')->index();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->string('jid', 128);
            $t->unsignedInteger('unread_count')->default(0);
            $t->timestamp('last_message_at')->nullable()->index();
            $t->string('last_preview')->nullable();
            $t->timestamp('reply_due_at')->nullable()->index(); // AI answers when this time passes (lets customers finish typing)
            $t->timestamps();
            $t->unique(['channel_id', 'jid']);
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->index();
            $t->string('wa_message_id', 128)->nullable();
            $t->string('direction', 4);                         // in | out
            $t->string('sender', 12)->default('customer');      // customer, ai, human, phone
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('type', 20)->default('text');
            $t->text('body')->nullable();
            $t->string('media_path')->nullable();
            $t->string('status', 20)->nullable();               // pending, sent, delivered, read, failed
            $t->string('error')->nullable();
            $t->timestamp('send_after')->nullable();
            $t->timestamp('sent_at')->nullable()->index();
            $t->timestamps();
            $t->unique(['conversation_id', 'wa_message_id']);
        });

        // Catalogue and orders
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('sku', 40)->unique();
            $t->decimal('price', 12, 2);
            $t->decimal('mrp', 12, 2)->nullable();
            $t->integer('stock')->default(0);
            $t->text('description')->nullable();
            $t->text('benefits')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->foreignId('contact_id')->index();
            $t->unsignedBigInteger('lead_id')->nullable()->index();
            $t->unsignedBigInteger('campaign_id')->nullable()->index();
            $t->string('status', 24)->default('awaiting_payment')->index(); // awaiting_payment, confirmed, packed, shipped, delivered, cancelled, refunded
            $t->string('payment_method', 12)->default('upi');   // upi | cod
            $t->string('payment_status', 12)->default('pending'); // pending, paid, refunded
            $t->decimal('subtotal', 12, 2)->default(0);
            $t->decimal('discount', 12, 2)->default(0);
            $t->decimal('total', 12, 2)->default(0);
            $t->string('customer_name')->nullable();
            $t->text('address')->nullable();
            $t->string('pincode', 12)->nullable();
            $t->string('courier')->nullable();
            $t->string('tracking_no')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('shipped_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('review_asked_at')->nullable();
            $t->timestamp('reorder_asked_at')->nullable();
            $t->unsignedTinyInteger('payment_reminders')->default(0);
            $t->timestamps();
        });

        Schema::create('order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->index();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->string('name');
            $t->unsignedInteger('qty')->default(1);
            $t->decimal('price', 12, 2);
        });

        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contact_id')->index();
            $t->unsignedBigInteger('lead_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('category', 30)->default('question');
            $t->string('subject');
            $t->text('details')->nullable();
            $t->string('status', 20)->default('open')->index();
            $t->string('priority', 10)->default('normal');
            $t->text('resolution')->nullable();
            $t->timestamps();
        });

        Schema::create('kb_articles', function (Blueprint $t) {
            $t->id();
            $t->string('category', 20)->default('faq'); // faq, objection, policy, script
            $t->string('question');
            $t->text('answer');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('followup_rules', function (Blueprint $t) {
            $t->id();
            $t->string('trigger', 30);        // no_reply, payment_pending, review, reorder
            $t->unsignedTinyInteger('step')->default(1);
            $t->unsignedInteger('delay_minutes');
            $t->text('message');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('approvals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('type', 30);           // discount, refund, broadcast, content, payment_proof
            $t->string('title');
            $t->text('details')->nullable();
            $t->json('payload')->nullable();
            $t->string('status', 12)->default('pending')->index();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });

        Schema::create('broadcasts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('segment', 30)->default('customers'); // customers, leads_open, all
            $t->text('message');
            $t->string('status', 20)->default('draft');      // draft, sending, done, cancelled
            $t->unsignedInteger('total')->default(0);
            $t->unsignedInteger('sent')->default(0);
            $t->timestamps();
        });

        Schema::create('broadcast_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('broadcast_id')->index();
            $t->foreignId('contact_id');
            $t->string('status', 12)->default('pending')->index();
            $t->timestamp('sent_at')->nullable();
        });

        Schema::create('content_drafts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('kind', 30);           // ad_copy, broadcast, reel_script, creative_brief
            $t->string('title');
            $t->longText('body');
            $t->string('status', 12)->default('draft');
            $t->timestamps();
        });

        Schema::create('reports', function (Blueprint $t) {
            $t->id();
            $t->date('date')->index();
            $t->string('kind', 20)->default('daily');
            $t->string('title');
            $t->longText('body');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['reports', 'content_drafts', 'broadcast_recipients', 'broadcasts', 'approvals', 'followup_rules', 'kb_articles', 'tickets',
            'order_items', 'orders', 'products', 'messages', 'conversations', 'leads', 'contacts', 'campaign_spends', 'campaigns',
            'channels', 'activities', 'tasks', 'agents', 'settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
