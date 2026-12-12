<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Office staff who message the business WhatsApp number: their chats are kept apart from customers,
// they are human employees in a department, and tasks given to them go out on WhatsApp.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agents', 'phone')) {
            Schema::table('agents', function (Blueprint $t) {
                $t->string('phone', 20)->nullable();
                $t->unsignedBigInteger('contact_id')->nullable()->index();
            });
        }
        if (! Schema::hasColumn('contacts', 'staff_agent_id')) {
            Schema::table('contacts', fn (Blueprint $t) => $t->unsignedBigInteger('staff_agent_id')->nullable()->index());
        }
    }

    public function down(): void
    {
    }
};
