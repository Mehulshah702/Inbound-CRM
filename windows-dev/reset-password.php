<?php
// Sets a new password for an existing Pilot login (the main company). Nothing else is changed.
// Usage, from the project folder:   php windows-dev\reset-password.php "login@email.com" "NewPassword123"
// To add a NEW login, use Pilot itself: People (Team) > Add employee > Person. See the guide.

if ($argc < 3) {
    fwrite(STDERR, "Usage: php windows-dev\\reset-password.php \"login@email.com\" \"NewPassword123\"\n");
    exit(1);
}
[, $email, $password] = $argv;
if (strlen($password) < 8) {
    fwrite(STDERR, "The password needs at least 8 characters.\n");
    exit(1);
}

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$user = App\Models\User::where('email', $email)->first();
if (! $user) {
    fwrite(STDERR, "No login with that email. Logins in this copy of Pilot: ".implode(', ', App\Models\User::pluck('email')->all())."\n");
    exit(1);
}
// remember_token is renewed so any browser that was already signed in has to sign in again with the new password.
$user->forceFill(['password' => Illuminate\Support\Facades\Hash::make($password), 'remember_token' => Illuminate\Support\Str::random(60)])->save();
echo "Password changed for {$user->email}. Sign in at http://127.0.0.1:8030/login\n";
