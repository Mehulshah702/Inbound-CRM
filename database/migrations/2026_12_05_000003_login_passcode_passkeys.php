<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Quick sign-in: a passcode per person (kept hashed, locks after wrong tries) and passkeys (fingerprint / face on a device).
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pin_hash' => fn (Blueprint $t) => $t->string('pin_hash', 100)->nullable(), 'pin_length' => fn (Blueprint $t) => $t->unsignedTinyInteger('pin_length')->nullable(),
            'pin_fails' => fn (Blueprint $t) => $t->unsignedTinyInteger('pin_fails')->default(0), 'pin_locked_until' => fn (Blueprint $t) => $t->timestamp('pin_locked_until')->nullable()] as $col => $add) {
            if (! Schema::hasColumn('users', $col)) {
                Schema::table('users', $add);
            }
        }
        if (! Schema::hasTable('passkeys')) {
            Schema::create('passkeys', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('credential_id', 400)->unique();   // base64url
                $t->text('public_key');                       // PEM
                $t->integer('alg')->default(-7);
                $t->unsignedBigInteger('sign_count')->default(0);
                $t->string('name', 120)->nullable();
                $t->timestamp('last_used_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
