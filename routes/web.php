<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\DataRoomController;
use App\Http\Controllers\GrowthController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

Route::get('login', [AuthController::class, 'show'])->name('login');
Route::get('setup', [AuthController::class, 'setup'])->name('setup');
Route::post('setup', [AuthController::class, 'setupSave'])->middleware('throttle:10,1');
Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('logout', [AuthController::class, 'logout'])->name('logout');
// Quick sign-in on the lock screen: passcode, fingerprint / face (passkeys)
Route::post('login/pin', [\App\Http\Controllers\QuickLoginController::class, 'pin'])->middleware('throttle:10,1')->name('login.pin');
Route::post('login/passkey/options', [\App\Http\Controllers\QuickLoginController::class, 'passkeyOptions'])->middleware('throttle:20,1')->name('login.passkey.options');
Route::post('login/passkey', [\App\Http\Controllers\QuickLoginController::class, 'passkey'])->middleware('throttle:20,1')->name('login.passkey');
// Super admin portal: companies. Its own login, kept in database/companies/companies.json.
Route::prefix('superadmin')->controller(\App\Http\Controllers\SuperAdminController::class)->group(function () {
    Route::get('/', 'show')->name('super');
    Route::post('login', 'login')->middleware('throttle:10,1')->name('super.login');
    Route::post('setup', 'setup')->middleware('throttle:10,1')->name('super.setup');
    Route::post('logout', 'logout')->name('super.logout');
    Route::post('companies', 'create')->name('super.create');
    Route::post('companies/{slug}', 'update')->name('super.update');
    Route::post('companies/{slug}/password', 'password')->name('super.password');
    Route::post('companies/{slug}/enter', 'enter')->name('super.enter');
    Route::post('companies/{slug}/archive', 'archive')->name('super.archive');
    Route::post('me', 'me')->name('super.me');
});
Route::get('c/{slug}', [AuthController::class, 'company'])->where('slug', '[A-Za-z0-9]{2,20}')->name('company.enter');
// Keeps the session and its security token fresh while a page stays open (no more "419 Page Expired").
Route::get('session/ping', fn () => response()->json(['token' => csrf_token(), 'auth' => auth()->check()])->header('Cache-Control', 'no-store'))->name('session.ping');

// WhatsApp Lite gateway webhook. No session or CSRF: verified by HMAC signature (same as SetuCRM's connector).
Route::post('walite/webhook', [ChannelController::class, 'webhook'])->name('webhook')
    ->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class]);

// Read-only live office feed for wall screens and other systems (token from Settings → Office floor).
Route::get('api/office/live', [OfficeController::class, 'liveApi'])->name('api.office')->middleware('throttle:120,1');

Route::middleware(['auth', 'pilot'])->group(function () {
    // Script errors from a page (e.g. the Lead map in the desktop app) land in storage/logs/laravel.log, so they can be fixed.
    Route::post('client-error', function (\Illuminate\Http\Request $r) {
        \Illuminate\Support\Facades\Log::warning('[Pilot] page script error: '.mb_substr((string) $r->input('page'), 0, 120).' | '.mb_substr((string) $r->input('msg'), 0, 600));
        return response()->noContent();
    })->name('client.error');
    // Office
    Route::get('/', [OfficeController::class, 'floor'])->name('office');
    Route::get('overview', [OfficeController::class, 'office'])->name('overview');
    Route::get('team/{agent}/peek', [OfficeController::class, 'peek'])->name('agent.peek');
    Route::get('pulse', [OfficeController::class, 'pulse'])->name('pulse');
    Route::get('team/{agent}', [OfficeController::class, 'agent'])->name('agent');
    Route::put('team/{agent}', [OfficeController::class, 'agentUpdate'])->name('agent.update');
    Route::post('office/call', [OfficeController::class, 'call'])->name('office.call');
    Route::post('office/layout', [OfficeController::class, 'layoutSave'])->name('office.layout');
    Route::post('office/floors', [OfficeController::class, 'floorsSave'])->name('office.floors');
    Route::get('office/staff', [OfficeController::class, 'staffPlan'])->name('office.staff');
    Route::post('office/staff', [OfficeController::class, 'staffHire'])->name('office.staff.hire');
    Route::post('people/{agent}/avatar', [OfficeController::class, 'avatarSave'])->name('team.avatar');
    Route::post('office/call/end', [OfficeController::class, 'callEnd'])->name('office.call.end');
    Route::get('tasks', [OfficeController::class, 'tasks'])->name('tasks');
    Route::post('tasks', [OfficeController::class, 'taskStore'])->name('tasks.store');
    Route::delete('tasks/{task}', [OfficeController::class, 'taskDelete'])->name('tasks.delete');
    Route::post('tasks/{task}/retry', [OfficeController::class, 'taskRetry'])->name('tasks.retry');
    Route::post('command', [OfficeController::class, 'command'])->name('command')->middleware('throttle:30,1');
    Route::get('approvals', [OfficeController::class, 'approvals'])->name('approvals');
    Route::post('approvals/{approval}', [OfficeController::class, 'decide'])->name('approvals.decide');
    Route::get('reports', [OfficeController::class, 'reports'])->name('reports');
    Route::post('reports', [OfficeController::class, 'reportNow'])->name('reports.now');

    // Data room: everything the team collected or wrote
    Route::post('data-center/unlock', [\App\Http\Controllers\DirectorController::class, 'unlock'])->middleware('throttle:8,1')->name('datacenter.unlock');
    Route::post('data-center/lock', [\App\Http\Controllers\DirectorController::class, 'lock'])->name('datacenter.lock');
    Route::post('data-center/code', [\App\Http\Controllers\DirectorController::class, 'changeCode'])->middleware('throttle:6,1')->name('datacenter.code');
    Route::get('director/reports', [\App\Http\Controllers\DirectorController::class, 'reports'])->name('director.reports');
    Route::post('presence', [\App\Http\Controllers\DirectorController::class, 'presence'])->middleware('throttle:20,1')->name('presence');
    Route::post('director/reports/read', [\App\Http\Controllers\DirectorController::class, 'reportsRead'])->name('director.reports.read');
    Route::post('office/talk/{agent}', [\App\Http\Controllers\DirectorController::class, 'talk'])->middleware('throttle:40,1')->name('office.talk');
    Route::post('office/discuss', [\App\Http\Controllers\DirectorController::class, 'discuss'])->middleware('throttle:30,1')->name('office.discuss');
    Route::post('office/transcribe', [\App\Http\Controllers\DirectorController::class, 'transcribe'])->middleware('throttle:30,1')->name('office.transcribe');
    Route::get('office/brief/{agent}', [\App\Http\Controllers\DirectorController::class, 'brief'])->name('office.brief');
    Route::get('data-room', [DataRoomController::class, 'index'])->name('dataroom');
    Route::post('data-room/folder/choose', [DataRoomController::class, 'chooseFolder'])->name('dataroom.folder.choose');
    Route::post('data-room/folder/save', [DataRoomController::class, 'saveFolder'])->name('dataroom.folder.save');
    Route::post('data-room/folder/copy-all', [DataRoomController::class, 'copyAll'])->name('dataroom.folder.copy');
    Route::post('data-room/folder/open', [DataRoomController::class, 'openFolder'])->name('dataroom.folder.open');
    Route::get('data-room/{document}', [DataRoomController::class, 'show'])->name('dataroom.show');
    Route::get('data-room/{document}/download/{format}', [DataRoomController::class, 'download'])->name('dataroom.download');
    Route::post('data-room/{document}/forward', [DataRoomController::class, 'forward'])->name('dataroom.forward');
    Route::post('data-room/{document}/resync', [DataRoomController::class, 'resync'])->name('dataroom.resync');
    Route::delete('data-room/{document}', [DataRoomController::class, 'destroy'])->name('dataroom.destroy');
    Route::get('google/connect', [DataRoomController::class, 'googleConnect'])->name('google.connect');
    Route::get('google/callback', [DataRoomController::class, 'googleCallback'])->name('google.callback');
    Route::post('google/disconnect', [DataRoomController::class, 'googleDisconnect'])->name('google.disconnect');

    // Inbox
    Route::get('inbox', [InboxController::class, 'index'])->name('inbox');
    Route::get('inbox/api/chats', [InboxController::class, 'chats'])->name('inbox.chats');
    Route::get('inbox/api/chat/{conversation}', [InboxController::class, 'chat'])->name('inbox.chat');
    Route::post('inbox/new', [InboxController::class, 'newChat'])->name('inbox.new')->middleware('throttle:30,1');
    Route::post('inbox/{conversation}/send', [InboxController::class, 'send'])->name('inbox.send')->middleware('throttle:60,1');
    Route::post('inbox/{conversation}/mode', [InboxController::class, 'mode'])->name('inbox.mode');
    Route::post('inbox/{conversation}/lead', [InboxController::class, 'lead'])->name('inbox.lead');
    Route::post('inbox/{conversation}/suggest', [InboxController::class, 'suggest'])->name('inbox.suggest')->middleware('throttle:30,1');
    Route::post('inbox/{conversation}/ask', [InboxController::class, 'ask'])->name('inbox.ask');
    Route::get('inbox/media/{message}', [InboxController::class, 'media'])->name('inbox.media');
    Route::post('inbox/{conversation}/action', [InboxController::class, 'chatAction'])->name('inbox.action');
    Route::post('inbox/{conversation}/older', [InboxController::class, 'older'])->name('inbox.older')->middleware('throttle:20,1');
    Route::post('inbox/{conversation}/remove', [InboxController::class, 'remove'])->name('inbox.remove');
    Route::get('inbox/{conversation}/export', [InboxController::class, 'export'])->name('inbox.export');
    Route::post('inbox/message/{message}/action', [InboxController::class, 'messageAction'])->name('inbox.message.action');
    Route::post('inbox/message/{message}/retry', [InboxController::class, 'retry'])->name('inbox.retry');

    // Lead map: find businesses in a place and pin them on the map
    Route::controller(\App\Http\Controllers\LeadMapController::class)->prefix('leadmap')->name('leadmap')->group(function () {
        Route::get('/', 'index')->name('');
        Route::post('start', 'start')->name('.start');
        Route::post('listings', 'listings')->name('.listings')->middleware('throttle:20,1');
        Route::post('web', 'web')->name('.web')->middleware('throttle:10,1');
        Route::post('google', 'google')->name('.google')->middleware('throttle:20,1');
        Route::post('locate', 'locate')->name('.locate')->middleware('throttle:120,1');
        Route::post('save', 'save')->name('.save');
        Route::post('run', 'run')->name('.run')->middleware('throttle:20,1');
        Route::post('searches/{search}/work', 'work')->name('.work');
        Route::get('searches/{search}', 'show')->name('.show');
        Route::delete('searches/{search}', 'forget')->name('.forget');
        Route::get('history', 'history')->name('.history');
        Route::post('launch', 'launch')->name('.launch');
        Route::post('preview', 'preview')->name('.preview')->middleware('throttle:30,1');
        Route::get('customers', 'customers')->name('.customers');
        Route::post('city', 'city')->name('.city')->middleware('throttle:60,1');
        Route::post('here', 'here')->name('.here');
    });

    // Settings → Security: passcode and fingerprint / face
    Route::post('security/pin', [\App\Http\Controllers\QuickLoginController::class, 'setPin'])->middleware('throttle:10,1')->name('security.pin');
    Route::post('security/pin/remove', [\App\Http\Controllers\QuickLoginController::class, 'removePin'])->name('security.pin.remove');
    Route::post('security/passkey/options', [\App\Http\Controllers\QuickLoginController::class, 'registerOptions'])->name('security.passkey.options');
    Route::post('security/passkey', [\App\Http\Controllers\QuickLoginController::class, 'register'])->name('security.passkey');
    Route::post('security/passkey/{passkey}/remove', [\App\Http\Controllers\QuickLoginController::class, 'removeKey'])->name('security.passkey.remove');

    // Sellbird: cold email outreach app on this Mac (github.com/ethanplusai/sellbird), shown and driven from Pilot
    Route::controller(\App\Http\Controllers\SellbirdController::class)->prefix('sellbird')->name('sellbird')->group(function () {
        Route::get('/', 'index')->name('');
        Route::get('status', 'status')->name('.status');
        Route::post('start', 'start')->name('.start')->middleware('throttle:10,1');
        Route::get('open', 'open')->name('.open');
        Route::post('import', 'import')->name('.import')->middleware('throttle:20,1');
        Route::post('push', 'push')->name('.push')->middleware('throttle:10,1');
        Route::match(['get', 'post'], 'api/{path}', 'api')->where('path', '[A-Za-z0-9/_-]+')->name('.api')->middleware('throttle:240,1');
    });

    // Live work: everything happening now, for its own tab
    Route::get('live', [\App\Http\Controllers\LiveController::class, 'index'])->name('live');
    Route::get('live/data', [\App\Http\Controllers\LiveController::class, 'data'])->name('live.data');

    // Lead Bank: every saved lead, from every list
    Route::controller(\App\Http\Controllers\LeadBankController::class)->prefix('lead-bank')->name('leadbank')->group(function () {
        Route::get('/', 'index')->name('');
        Route::get('data', 'data')->name('.data');
        Route::get('export', 'export')->name('.export');
        Route::get('lists', 'lists')->name('.lists');
        Route::post('lists', 'list')->name('.list');
        Route::post('add', 'store')->name('.store');
        Route::post('bulk', 'bulk')->name('.bulk');
        Route::get('lead/{prospect}', 'show')->name('.show');
        Route::post('lead/{prospect}', 'update')->name('.update');
        Route::post('lead/{prospect}/start', 'start')->name('.start');
        Route::post('scan', 'scan')->name('.scan')->middleware('throttle:30,1');
    });

    // Lead finder: sheets and Google in, Drive and WhatsApp out
    Route::controller(\App\Http\Controllers\LeadFinderController::class)->prefix('leadfinder')->name('leadfinder')->group(function () {
        Route::get('/', 'index')->name('');
        Route::post('upload', 'upload')->name('.upload');
        Route::post('import', 'import')->name('.import');
        Route::post('google', 'google')->name('.google')->middleware('throttle:10,1');
        Route::get('list/{list}', 'show')->name('.show');
        Route::post('list/{list}/add', 'addOne')->name('.add');
        Route::post('list/{list}/check', 'checkWhatsApp')->name('.check');
        Route::post('list/{list}/score', 'score')->name('.score')->middleware('throttle:10,1');
        Route::post('list/{list}/bulk', 'bulk')->name('.bulk');
        Route::get('list/{list}/export', 'export')->name('.export');
        Route::post('list/{list}/drive', 'drive')->name('.drive');
        Route::post('list/{list}/preview', 'preview')->name('.preview')->middleware('throttle:20,1');
        Route::post('list/{list}/start', 'start')->name('.start');
        Route::post('list/{list}/pause', 'pause')->name('.pause');
        Route::post('list/{list}/resume', 'resume')->name('.resume');
        Route::post('list/{list}/stop', 'stop')->name('.stop');
        Route::post('list/{list}/rename', 'rename')->name('.rename');
        Route::post('list/{list}/delete', 'destroy')->name('.delete');
        Route::post('prospect/{prospect}', 'updateProspect')->name('.prospect');
    });

    // Leads, orders, support, catalogue, knowledge
    Route::get('today', [\App\Http\Controllers\MyDayController::class, 'show'])->name('myday');
    Route::get('sales-dashboard', [\App\Http\Controllers\SalesDashboardController::class, 'show'])->name('salesdash');
    Route::post('sales-dashboard/targets', [\App\Http\Controllers\SalesDashboardController::class, 'targets'])->name('salesdash.targets');
    Route::post('sales-dashboard/remind', [\App\Http\Controllers\SalesDashboardController::class, 'remind'])->name('salesdash.remind');
    Route::get('sales-dashboard/digest', [\App\Http\Controllers\SalesDashboardController::class, 'digest'])->name('salesdash.digest');
    Route::post('inbox/{conversation}/staff', [\App\Http\Controllers\StaffController::class, 'mark'])->name('inbox.staff');
    Route::post('inbox/{conversation}/staff/remove', [\App\Http\Controllers\StaffController::class, 'unmark'])->name('inbox.staff.remove');
    Route::post('staff/{agent}/task', [\App\Http\Controllers\StaffController::class, 'task'])->name('staff.task');
    Route::post('staff/tasks/{task}/done', [\App\Http\Controllers\StaffController::class, 'done'])->name('staff.done');
    Route::get('accounts', [\App\Http\Controllers\AccountsController::class, 'page'])->name('accounts');
    Route::get('accounts/app', [\App\Http\Controllers\AccountsController::class, 'show'])->name('accounts.app');
    Route::get('accounts/data', [\App\Http\Controllers\AccountsController::class, 'data'])->name('accounts.data');
    Route::post('accounts/data', [\App\Http\Controllers\AccountsController::class, 'save'])->name('accounts.save');
    Route::post('accounts/send', [\App\Http\Controllers\AccountsController::class, 'send'])->name('accounts.send');
    Route::get('leads', [CrmController::class, 'leads'])->name('leads');
    Route::get('leads/export', [CrmController::class, 'leadsExport'])->name('leads.export');
    Route::post('leads/bulk', [\App\Http\Controllers\PipelineToolsController::class, 'bulk'])->name('leads.bulk');
    Route::post('leads/start-ai', [\App\Http\Controllers\PipelineToolsController::class, 'startAi'])->name('leads.startai');
    Route::get('leads/{lead}/peek', [\App\Http\Controllers\PipelineToolsController::class, 'peek'])->name('leads.peek');
    Route::get('leads/duplicates', [\App\Http\Controllers\PipelineToolsController::class, 'duplicates'])->name('leads.duplicates');
    Route::get('leads/{lead}', [\App\Http\Controllers\LeadCardController::class, 'show'])->whereNumber('lead')->name('leads.show');
    Route::post('leads/{lead}/delete', [\App\Http\Controllers\LeadCardController::class, 'destroy'])->whereNumber('lead')->name('leads.delete');
    Route::get('leads/{lead}/where', [\App\Http\Controllers\LeadCardController::class, 'where'])->whereNumber('lead')->name('leads.where');
    Route::get('leads/{lead}/feed', [\App\Http\Controllers\LeadCardController::class, 'feed'])->whereNumber('lead')->name('leads.feed');
    Route::post('leads/{lead}/task', [\App\Http\Controllers\LeadCardController::class, 'task'])->whereNumber('lead')->name('leads.task');
    Route::post('leads/{lead}/task/done', [\App\Http\Controllers\LeadCardController::class, 'taskDone'])->whereNumber('lead')->name('leads.task.done');
    Route::post('leads/{lead}/custom', [\App\Http\Controllers\LeadCardController::class, 'custom'])->whereNumber('lead')->name('leads.custom');
    Route::post('lead-card/config', [\App\Http\Controllers\LeadCardController::class, 'config'])->name('leadcard.config');
    Route::post('leads/{lead}/note', [\App\Http\Controllers\LeadCardController::class, 'note'])->whereNumber('lead')->name('leads.note');
    Route::post('leads/merge', [\App\Http\Controllers\PipelineToolsController::class, 'merge'])->name('leads.merge');
    Route::post('pipeline/rules', [\App\Http\Controllers\PipelineToolsController::class, 'ruleSave'])->name('pipeline.rules');
    Route::post('pipeline/rules/{rule}/delete', [\App\Http\Controllers\PipelineToolsController::class, 'ruleDelete'])->name('pipeline.rules.delete');
    Route::post('leads/{lead}/stage', [CrmController::class, 'leadStage'])->name('leads.stage');
    Route::post('leads', [CrmController::class, 'leadCreate'])->name('leads.create');
    Route::post('leads/{lead}', [CrmController::class, 'leadUpdate'])->name('leads.update');
    Route::post('pipeline', [CrmController::class, 'pipelineSave'])->name('pipeline.save');
    Route::post('pipeline/delete', [CrmController::class, 'pipelineDelete'])->name('pipeline.delete');
    Route::get('questions', [\App\Http\Controllers\QuestionController::class, 'index'])->name('questions');
    Route::post('questions/{question}/preview', [\App\Http\Controllers\QuestionController::class, 'preview'])->name('questions.preview');
    Route::post('questions/{question}/answer', [\App\Http\Controllers\QuestionController::class, 'answer'])->name('questions.answer');
    Route::post('questions/{question}/dismiss', [\App\Http\Controllers\QuestionController::class, 'dismiss'])->name('questions.dismiss');
    Route::get('orders', [CrmController::class, 'orders'])->name('orders');
    Route::post('orders/{order}', [CrmController::class, 'orderAction'])->name('orders.action');
    Route::get('support', [CrmController::class, 'tickets'])->name('tickets');
    Route::post('support/{ticket}', [CrmController::class, 'ticketUpdate'])->name('tickets.update');
    Route::get('catalog', [CrmController::class, 'catalog'])->name('catalog');
    Route::post('catalog', [CrmController::class, 'productSave'])->name('catalog.save');
    Route::delete('catalog/{product}', [CrmController::class, 'productDelete'])->name('catalog.delete');
    Route::get('knowledge', [KnowledgeController::class, 'index'])->name('knowledge');
    Route::post('knowledge/answers', [KnowledgeController::class, 'answerSave'])->name('knowledge.answer');
    Route::post('knowledge/answers/{article}/toggle', [KnowledgeController::class, 'answerToggle'])->name('knowledge.answer.toggle');
    Route::delete('knowledge/answers/{article}', [KnowledgeController::class, 'answerDelete'])->name('knowledge.answer.delete');
    Route::get('knowledge/answers.csv', [KnowledgeController::class, 'answersExport'])->name('knowledge.answers.export');
    Route::post('knowledge/upload', [KnowledgeController::class, 'upload'])->name('knowledge.upload');
    Route::post('knowledge/website', [KnowledgeController::class, 'website'])->name('knowledge.website');
    Route::post('knowledge/note', [KnowledgeController::class, 'note'])->name('knowledge.note');
    Route::get('knowledge/note/{source}/md', [KnowledgeController::class, 'noteMarkdown'])->name('knowledge.note.md');
    Route::post('knowledge/test', [KnowledgeController::class, 'test'])->middleware('throttle:30,1')->name('knowledge.test');
    Route::get('knowledge/status', [KnowledgeController::class, 'status'])->name('knowledge.status');
    Route::post('knowledge/sources/{source}', [KnowledgeController::class, 'sourceUpdate'])->name('knowledge.source.update');
    Route::post('knowledge/sources/{source}/refresh', [KnowledgeController::class, 'sourceRefresh'])->name('knowledge.source.refresh');
    Route::delete('knowledge/sources/{source}', [KnowledgeController::class, 'sourceDelete'])->name('knowledge.source.delete');
    Route::get('knowledge/sources/{source}/preview', [KnowledgeController::class, 'preview'])->name('knowledge.source.preview');
    Route::get('knowledge/sources/{source}/file', [KnowledgeController::class, 'download'])->name('knowledge.source.file');

    // Growth: ads, follow-ups, broadcasts, content
    Route::get('ads', [GrowthController::class, 'ads'])->name('ads');
    Route::post('ads', [GrowthController::class, 'adSave'])->name('ads.save');
    Route::post('ads/{campaign}/spend', [GrowthController::class, 'spend'])->name('ads.spend');
    Route::delete('ads/{campaign}', [GrowthController::class, 'adDelete'])->name('ads.delete');
    Route::get('followups', [GrowthController::class, 'followups'])->name('followups');
    Route::post('followups', [GrowthController::class, 'ruleSave'])->name('followups.save');
    Route::post('followups/after-sale', [GrowthController::class, 'afterSale'])->name('followups.aftersale');
    Route::delete('followups/{rule}', [GrowthController::class, 'ruleDelete'])->name('followups.delete');
    Route::get('broadcasts', [GrowthController::class, 'broadcasts'])->name('broadcasts');
    Route::post('broadcasts', [GrowthController::class, 'broadcastSave'])->name('broadcasts.save');
    Route::post('broadcasts/{broadcast}/cancel', [GrowthController::class, 'broadcastCancel'])->name('broadcasts.cancel');
    Route::get('content', [GrowthController::class, 'content'])->name('content');
    Route::post('content', [GrowthController::class, 'contentCreate'])->name('content.create');
    Route::delete('content/{draft}', [GrowthController::class, 'contentDelete'])->name('content.delete');

    // WhatsApp numbers and the test phone
    Route::get('whatsapp', [ChannelController::class, 'index'])->name('channels');
    Route::post('whatsapp', [ChannelController::class, 'store'])->name('channels.store');
    Route::post('whatsapp/{channel}/start', [ChannelController::class, 'start'])->name('channels.start');
    Route::get('whatsapp/{channel}/status', [ChannelController::class, 'status'])->name('channels.status');
    Route::post('whatsapp/{channel}/logout', [ChannelController::class, 'logoutNumber'])->name('channels.logout');
    Route::post('whatsapp/{channel}/names', [ChannelController::class, 'syncNames'])->name('channels.names')->middleware('throttle:6,1');
    Route::post('whatsapp/{channel}/toggle', [ChannelController::class, 'toggle'])->name('channels.toggle');
    Route::delete('whatsapp/{channel}', [ChannelController::class, 'destroy'])->name('channels.destroy');
    Route::match(['get', 'post'], 'whatsapp-gateway', [ChannelController::class, 'gateway'])->name('channels.gateway');
    Route::post('whatsapp-test-phone', [ChannelController::class, 'testPhone'])->name('channels.testphone');
    Route::get('simulator', [ChannelController::class, 'simulator'])->name('simulator');
    Route::get('simulator/thread', [ChannelController::class, 'simThread'])->name('simulator.thread');
    Route::post('simulator/send', [ChannelController::class, 'simSend'])->name('simulator.send');

    // Team builder: offices, employees (AI or people) and roles
    Route::get('people', [TeamController::class, 'index'])->name('team');
    Route::post('people/office', [TeamController::class, 'officeSave'])->name('team.office');
    Route::delete('people/office/{department}', [TeamController::class, 'officeDelete'])->name('team.office.delete');
    Route::post('people/employee', [TeamController::class, 'employeeSave'])->name('team.employee');
    Route::delete('people/employee/{agent}', [TeamController::class, 'employeeDelete'])->name('team.employee.delete');
    Route::post('people/role', [TeamController::class, 'roleSave'])->name('team.role');
    Route::delete('people/role/{role}', [TeamController::class, 'roleDelete'])->name('team.role.delete');

    Route::post('prefs', [SettingsController::class, 'prefs'])->name('prefs');
    Route::get('settings', [SettingsController::class, 'show'])->name('settings');
    Route::post('settings/ui', [SettingsController::class, 'uiDefault'])->name('settings.ui');
    Route::post('ai/replies', [\App\Http\Controllers\SettingsController::class, 'aiReplies'])->name('ai.replies');
    Route::post('settings', [SettingsController::class, 'save'])->name('settings.save');
    Route::post('settings/test-ai', [SettingsController::class, 'testAi'])->name('settings.test');
    Route::post('settings/api-token', [SettingsController::class, 'apiToken'])->name('settings.token');
});
