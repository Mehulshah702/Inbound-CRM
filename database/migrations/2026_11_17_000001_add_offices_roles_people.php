<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Offices (rooms), roles with permissions, human employees next to AI ones, per-user preferences. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->string('kind', 12)->default('team');      // director | cabin | team
            $t->string('color', 20)->default('#54C8FF');
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->json('permissions')->nullable();           // list of areas this role may open
            $t->boolean('is_system')->default(false);      // the Director role cannot be edited or removed
            $t->timestamps();
        });

        Schema::table('agents', function (Blueprint $t) {
            $t->string('type', 8)->default('ai');          // ai | human
            $t->unsignedBigInteger('department_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index();   // the login of a human employee
            $t->unsignedTinyInteger('look')->default(0);   // which character look to use in the office
        });

        Schema::table('users', function (Blueprint $t) {
            $t->unsignedBigInteger('role_id')->nullable();
            $t->boolean('is_director')->default(false);
            $t->json('prefs')->nullable();                 // appearance and workspace choices
            $t->timestamp('last_seen_at')->nullable();
        });

        Schema::table('leads', function (Blueprint $t) {
            $t->unsignedBigInteger('assigned_agent_id')->nullable()->index();   // the person handling this chat
        });

        \App\Pilot\Team::bootstrapOffice();
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('assigned_agent_id'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role_id', 'is_director', 'prefs', 'last_seen_at']));
        Schema::table('agents', fn (Blueprint $t) => $t->dropColumn(['type', 'department_id', 'user_id', 'look']));
        Schema::dropIfExists('roles');
        Schema::dropIfExists('departments');
    }
};
