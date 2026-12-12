<?php
// Safe mode for exploring Pilot on this PC when the same WhatsApp number may also be used by another computer (for example the Mac).
//
//   php windows-dev\safe-mode.php status   show the current state, change nothing
//   php windows-dev\safe-mode.php on       AI replies OFF, WhatsApp numbers set to inactive, waiting AI messages cancelled
//   php windows-dev\safe-mode.php off      AI replies ON again, the numbers that were active are switched back on
//
// Why: opening any Pilot page makes the web server run the office engine when no background engine is running, and the engine
// starts the WhatsApp gateway for every active number. Safe mode switches off both, so nothing is sent to customers.
// It only changes the settings of THIS copy of the database. Nothing is sent or deleted.

$cmd = $argv[1] ?? 'status';
if (! in_array($cmd, ['status', 'on', 'off'], true)) {
    fwrite(STDERR, "Usage: php windows-dev\\safe-mode.php status|on|off\n");
    exit(1);
}

chdir(dirname(__DIR__));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Channel;
use App\Models\Message;
use App\Pilot\Settings;

$active = fn () => Channel::where('driver', 'walite')->where('is_active', true)->pluck('name', 'id')->all();
$show = function (string $title) use ($active) {
    $on = Settings::get('ai_replies', '1') === '1';
    echo $title."\n";
    echo '  AI replies:              '.($on ? 'ON  (the AI team answers and follows up)' : 'OFF (the AI team stays quiet)')."\n";
    $a = $active();
    echo '  Active WhatsApp numbers: '.($a ? implode(', ', $a) : 'none')."\n";
    $queued = Message::where('direction', 'out')->where('sender', 'ai')->whereIn('status', ['pending', 'sending'])->count();
    echo "  AI messages waiting to be sent: {$queued}\n";
};

if ($cmd === 'status') {
    $show('Current state');
    exit(0);
}

if ($cmd === 'on') {
    $ids = array_keys($active());
    if ($ids) {
        Settings::set('local_safe_channels', json_encode($ids));
        Channel::whereIn('id', $ids)->update(['is_active' => false]);
    }
    Settings::set('ai_replies', '0');
    $cancelled = Message::where('direction', 'out')->where('sender', 'ai')->whereIn('status', ['pending', 'sending'])->whereNull('wa_message_id')
        ->update(['status' => 'failed', 'error' => 'Not sent: safe mode on this PC']);
    $show('Safe mode is ON. Cancelled '.$cancelled.' waiting AI message(s).');
    echo "\nStart Pilot with:  start-pilot.bat -NoGateway -NoEngine   and do not open the WhatsApp page.\n";
    exit(0);
}

$ids = (array) json_decode((string) Settings::get('local_safe_channels', '[]'), true);
if ($ids) {
    Channel::whereIn('id', $ids)->update(['is_active' => true]);
}
Settings::set('local_safe_channels', '[]');
Settings::set('ai_replies', '1');
$show('Safe mode is OFF.');
echo "\nOnly start the gateway and engine on this PC when no other computer uses the same WhatsApp number.\n";
