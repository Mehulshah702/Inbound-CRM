# Pilot Business Suite — developer handover

Pilot Business Suite is an automated business platform: WhatsApp leads are answered and followed up by AI employees working in a virtual 3D office, alongside human staff. It covers leads (CRM), orders, catalogue, knowledge base, ads, follow-ups, broadcasts, tasks with approvals, a Data room and Google Drive. It runs locally (Mac, Linux, Windows) and can later be hosted on a server.

This file is the starting point for anyone (person or AI tool) continuing the work. `README.md` has the user-facing setup notes. `CHANGELOG.md` and the git history (`git log`) show how it got here.

---

## 1. Stack

| Part | Technology |
|---|---|
| Web app | Laravel 10, PHP 8.1+ (tested on PHP 8.3 and 8.5), Blade views, plain JS/CSS (no build step, no CDN) |
| Database | SQLite by default (`database/database.sqlite`), WAL mode + busy timeout set in `AppServiceProvider`. MySQL works through normal Laravel config. |
| 3D office | three.js 0.170, bundled in `public/assets/vendor/` |
| WhatsApp | Own gateway in `wa-gateway/` — Node 20+, Express, Baileys 7 (WhatsApp Web linked device, QR login). Derived from the earlier SetuCRM "WhatsApp Lite Connector". |
| AI | Claude (Anthropic), OpenAI (Responses API) and Gemini. Key and model are set in Settings. Without a key, a rule-based `LocalBrain` and `LocalCommands` still run. |
| Windows app | Electron 45 shell in `desktop/`, NSIS installer in `windows/` |

---

## 2. Run it locally

**Mac / Linux**

```bash
./start.sh            # creates .env + database on first run, migrates, starts web (:8010), engine, gateway (:3101)
```

Open http://127.0.0.1:8010. A fresh database is a **blank business**: the first screen (`/setup`) creates the Director login and company name. Nothing else is preset.

- Mac background service: `./install-service.sh` installs a LaunchAgent (`com.pilot.businesssuite`) and copies the app to `~/PilotBusinessSuite`, keeping data. Remove it with `./uninstall-service.sh`.
- `start.sh` sets `PHP_CLI_SERVER_WORKERS=6`. This is needed: with one worker, a page waiting on the gateway deadlocks with the gateway's webhook back to Pilot.
- `vendor/` is included, so `composer install` is not needed. If you change dependencies, run `composer install`. The gateway's `node_modules` are installed automatically by `start.sh` (or run `npm ci` in `wa-gateway/`).

**Windows** — see section 7.

---

## 3. Code map

```
app/
  Http/Controllers/
    AuthController      login, logout, first-run /setup (creates Director + company)
    OfficeController    3D floor, live API, tasks (list/detail/retry), approvals (decide), meeting calls, "Tell your team" command
    InboxController     Chats workspace (WhatsApp-Web style): list, thread, send, take over / give back, lead panel, suggest, ask an employee
    CrmController       leads, orders, catalogue, knowledge base
    GrowthController    ads/campaigns, follow-up rules, broadcasts, reports
    ChannelController   WhatsApp numbers: add, QR, status, logout, test phone (simulator)
    TeamController      offices, roles, AI + human employees (with "automatic job"), people/logins
    DataRoomController  Data room documents, export, Google Drive connect
    SettingsController  all settings incl. AI key/model test, working rules, appearance, API token
  Http/Middleware/PilotAccess   role/permission check per area
  Models/               27 Eloquent models (Lead, Contact, Conversation, Message, Agent, Task, Approval, AgentAction, Department, Role, Order, Product, ...)
  Pilot/
    Engine.php          one "work round" (run every 5 s by `php artisan pilot:run`): inbound processing, replies, follow-ups, tasks, reports
    Team.php            office bootstrap (only the Director role is created), JOBS (automatic jobs), routing of commands to an employee
    Settings.php        key/value settings with defaults
    DataRoom.php, GoogleDrive.php, Orders.php, Log.php
    Actions/Actions.php the action registry AI employees can call (14 tools: find_contacts, create_lead, update_lead, send_whatsapp,
                        read_chat, list_chats, assign_chat, schedule_followup, list_products, create_order, web_research,
                        business_numbers, save_to_data_room, hand_to_colleague) + approval rules
    Agents/             SalesDesk (answers chats), Followups, Manager (daily report), AdsAnalyst, TaskRunner (runs tasks, hand-offs),
                        AgentWorker (tool-using AI loop for a task), LocalCommands (no-AI commands), CannotDo
    Ai/                 LlmClient (Claude/OpenAI/Gemini: complete, research with web search, agent tool loop, model discovery, diagnose),
                        Brain (prompts, business brief), LocalBrain (no-AI replies)
    WhatsApp/           GatewayClient (HTTP to gateway), GatewayManager (find/start Node, status, write gateway .env),
                        Inbound (webhook handling), Ingestor, Outbox (queued sends)
routes/web.php          93 routes; routes/console.php has pilot:run, pilot:gateway-env, pilot:demo
resources/views/        Blade: layouts/app (shell, sidebar, tabs, "Tell your team"), office/ (floor, tasks), inbox/ (Chats),
                        crm/, growth/, channels/, team/, dataroom/, settings/, auth/ (login, setup)
public/assets/          pilot.css/js (shell, prefs, tabs, split view), office3d.css/js (3D office), chats.css/js (Chats), vendor/three
database/migrations/    schema (7 migrations); seeders/DatabaseSeeder only creates the Director role
wa-gateway/src/         index.js (Express API), sessions.js (Baileys sessions, QR), webhook.js (HMAC-signed posts to Pilot), config.js, logger.js
desktop/                Electron app: main.js, package.json, set-exe-info.mjs, build-windows.sh
windows/                installer.nsi, pilot.ico, pilot.ps1 + Pilot.vbs (older browser-based launcher, kept for reference)
```

---

## 4. How the main flows work

**WhatsApp in → reply out**
1. The phone is linked by QR (Settings → WhatsApp → Add number → Show QR). The gateway keeps the session in `wa-gateway/data/`.
2. Incoming messages: gateway → `POST /walite/webhook`, signed with HMAC-SHA256 in the `X-WaLite-Signature` header, secret `WEBHOOK_SECRET`. → `Inbound` stores Contact / Conversation / Message (one chat per person) and creates or updates the Lead.
3. The engine round runs `SalesDesk`. It replies only if an AI employee looks after the chat: the one the lead is assigned to, or one holding a chat job (`sales`, `support`, `orders`, `reception`). Otherwise the chat waits for a person.
4. Replies go through `Outbox` → `GatewayClient::send`.

Pilot → gateway calls use the `X-API-Key` header (`GATEWAY_API_KEY`). Both keys are generated by `php artisan pilot:gateway-env`.

**Tasks / commands**
- "Tell your team" (top bar) → `Team::route()` picks an employee → a Task is created.
- `TaskRunner` runs it:
  - With an AI key: `AgentWorker` runs the tool loop (`LlmClient::agent`) with `Actions`.
  - Without a key: `LocalCommands` handles simple commands.
- Results are saved to the Data room, and the next employee gets a hand-off if one is set.
- Every tool call is logged in `agent_actions` and shown step by step on the Tasks screen.

**Knowledge base** (`app/Pilot/Knowledge/`, `KnowledgeController`, `crm/knowledge.blade.php`, `public/assets/knowledge.*`)
- Sources: written answers (`kb_articles`, up to 20,000 characters, keywords, "always use"), notes and policies (`kb_sources` type `note`, no limit), files (`file`: PDF via the bundled `lib/pdfparser` (smalot/pdfparser, LGPL-3.0), DOCX, XLSX, PPTX, CSV, TXT/MD/JSON, HTML, RTF; pictures are kept as sendable files) and websites (`website`: read a few pages per engine round, uses the sitemap, follows same-site links and linked PDFs, drops paragraphs repeated on every page).
- Everything is split into passages (`kb_chunks`, about 1,100 characters, keeping the heading) and searched with a BM25-style score plus a customer-synonym list (also Hinglish). `Knowledge::forPrompt()` gives the AI the brand-voice and escalation notes plus only the passages that match the conversation (all of it when the base is small).
- Files marked "Customers can receive this file" are listed to the AI; it puts their numbers in `"attachments"` and `SalesDesk` sends them. AI employees have the `search_knowledge` and `send_file` actions (`send_file` follows the same approval rules as messages).
- The Test tab shows the passages found and the reply the AI would write.

**WhatsApp files and extras** (all through the Lite connector, no WhatsApp Business API)
- The gateway downloads photos, videos, voice notes, documents and stickers when they arrive (`data/media/<session>/`, files over 64 MB stay on the phone), and sends locations and contact cards as data. Pilot fetches each file with `GET /sessions/:id/media/:file?remove=1` into `storage/app/whatsapp/<chat>/` (or later, when it is opened). `messages` has `media_mime`, `media_name`, `media_size` and `meta`.
- Chats shows photos (with a viewer), stickers, video and audio players, document cards (Open / Download), map links and contact cards. The composer can attach a file from the computer (button, paste or drag) or a Knowledge file; the typed text becomes the caption.
- Blue ticks: `POST /sessions/:id/read` when a chat is opened or answered. "Typing…" before AI text replies (`typing: true` on send). New chats check the number with `GET /sessions/:id/check/:phone`. Both can be switched off in Settings → Working rules (`wa_read_receipts`, `wa_typing`).
- The AI reads media as text such as "[The customer sent a voice message …]" (`Message::forAi()`).

**Approval rules**
- A WhatsApp message to a contact who never wrote to you is only sent directly if the owner gave the instruction. Otherwise it creates an Approval ("Waiting for your OK").
- Each task has a send cap (`act_send_cap`, default 25).
- Opted-out contacts are never messaged.

**Automatic jobs**
- When you add an AI employee, you pick a job: `sales`, `reception`, `followup`, `orders`, `support`, `ads`, `content`, `manager`, or none (tasks only).
- The job is stored as the agent's `key`. Each job can be held by one employee.

---

## 5. Settings and data

| What | Where |
|---|---|
| Settings | `settings` table via `App\Pilot\Settings`: business name/about, AI provider/key/model, working rules, quick replies, office layout, gateway URL, Google Drive, API token, ... |
| Per-user preferences | `users.prefs` (theme, accent, scale, density, tabs, office toggles) |
| Database | `database/database.sqlite` |
| WhatsApp sessions | `wa-gateway/data/` |
| Data room files | `storage/app/` |
| Logs | `storage/logs/` (`laravel.log`, `wa-gateway.log`, `service.log`; the Windows app adds `desktop.log`, `web-N.log`, `engine.log`) |

---

## 6. Environment variables used by the code

| Variable | Purpose |
|---|---|
| `PILOT_NODE`, `PILOT_NPM` | Paths to a bundled Node/npm (used by the Windows app) |
| `PILOT_WEBHOOK_URL` | Base URL the gateway posts webhooks to (Windows uses a separate PHP server on :8011) |
| `PHP_CLI_SERVER_WORKERS` | Set in `start.sh` |
| `PORT` / `GATEWAY_PORT` | Web port 8010, gateway port 3101 |

---

## 7. Windows desktop app

**Layout after install** (`%LOCALAPPDATA%\PilotBusinessSuite`):
- `Pilot Business Suite.exe` — the Electron shell; its code is `resources\app\main.js`.
- `server\` — the Laravel app, with `runtime\php` (PHP 8.5 for Windows) and `runtime\node\node.exe`.

**What `desktop/main.js` does:**
1. Writes `php.ini` (OPcache on).
2. Creates `.env` (production, debug off) and runs `migrate`, `db:seed`, `pilot:gateway-env`, then `config:cache`, `route:cache`, `view:cache` and `event:cache`.
3. Starts:
   - 4 × `php -S` web workers (:8020–8023);
   - a webhook worker (:8011);
   - the engine (`pilot:run`);
   - the gateway (:3101).
4. Serves :8010 itself: static files come straight from `public/`, and page requests go to the least-busy worker.
5. Shows its own window and a tray icon. Closing the window quits Pilot and stops every part (like a normal app). The tray option "Keep running when the window is closed" (`prefs.json` in userData) hides to the tray instead. "Start with Windows" (registry Run value `PilotBusinessSuite`) starts it hidden in the tray until opened.

**Building (on Linux):** `desktop/build-windows.sh` needs:

| Input | What it is |
|---|---|
| `ELECTRON_DIR` | Unpacked `electron-v45.x-win32-x64.zip` |
| `PHP_DIR` | PHP 8.5 for Windows — in this build taken from conda-forge (`php` + dependencies, plus `libcurl`), only the DLLs `php.exe` imports, the Visual C++ runtime DLLs, and `cacert.pem` |
| `NODE_EXE` | `node.exe` (from the npm package `node-win-x64`) |
| `GW_MODULES` | Gateway modules from `npm ci --omit=dev --os=win32 --cpu=x64` |
| `TOOLS` | npm `resedit` + `pe-library` (to set the exe icon and version) |
| `makensis` | From `apt install nsis` |

Output: `Pilot-Business-Suite-Setup.exe`. The installer is per user (no admin). It keeps data on update, or offers a blank start with a backup. It migrates the older browser-based Windows layout, and its uninstaller asks before deleting data.

**Not yet verified on a real Windows PC:** the bundled PHP running and the full app start. Under Wine, PHP is blocked by Wine's older Visual C++ runtime. The installer, file layout, upgrade/migration, Node.js and the gateway were tested under Wine. The same `main.js` was tested end to end on Linux.

---

## 8. Status

**Done**
- Blank business with first-run setup.
- Offices, roles, people (AI and human) and automatic jobs.
- 3D office: rooms, shared areas, characters, live numbers, meeting calls.
- Chats workspace.
- Action-taking AI employees with approvals.
- Tasks screen with step-by-step actions.
- Data room and Google Drive.
- CRM, orders, catalogue, knowledge base, ads, follow-ups, broadcasts, reports.
- Light and dark themes, tabs and split view, settings.
- Mac service, one-file Mac installer, Windows desktop app.
- 11.5 Director tools:
  - Data center passcode: `app/Pilot/DataCenter.php`, default 95748, changed in Settings → Security.
  - Role abilities and data scope (`Role::ABILITIES`, `User::can_do`).
  - Reports to the Director when a task finishes: `Task::booted` → `director_reports`, shown by the bell in the top bar.
  - Talking to any employee: `DirectorController::talk` and `brief`.
- 11.5 presence, "I'm leaving / I'm back" (`app/Pilot/Presence.php`). It is stored in the `presence` setting.
  - While away, the AI covers the chats you were handling. `SalesDesk` adds the out-of-office prompt.
  - A handoff while away becomes a message for you, not a muted chat. Urgent ones are forwarded to `owner_phones`.
  - When you are back, the chats return to you and a summary report is created.
  - Ways to trigger it: the top-bar button, the command box, walk mode (car / entrance), or WhatsApp from your own number.
  - Messages from your own number are handled by `app/Pilot/Agents/OwnerDesk.php`: status, tasks and presence. Tasks given that way report back on WhatsApp (`source = owner_wa`).
- 11.5 3D office (all in `public/assets/office3d.js`, section "v11.5"):
  - Enterable building with a glass front and sliding doors (`DOORS`). Walking collides with `WALLS`.
  - Outside: parking, cars, security cabin, garden, city skyline.
  - Client lounge: sofa pods, a refreshment bar and a café attendant (`staff`).
    - Waiting clients come from `board.waiting_list`, are named and are clickable.
    - When the lounge is full, the rest queue outside. Visitors are merged with `bake()` to keep draw calls down.
  - Walk mode (`toggleWalk`, `stepPlayer`, `findNear`):
    - Talk panel and info boards.
    - Data-center keypad at the door.
    - Leave by car / back at the entrance.
    - Employees walk to the Director's office to report (`pilot:reports` event from the bell poll).
- 11.6 building with floors (`office3d.js`, section "v11.6"):
  - Setup:
    - `office_floors` setting (1–6, default 3) and `departments.floor` (null = automatic: teams on floor 1+, Director/cabins on the top floor). Add or remove floors with `POST office/floors`.
    - Each storey is a group `FLOORG[level]` at `level * FH`. `setView(level|'all')` hides the floors above.
  - Lift and stairs:
    - The core sits beside the building (`C()`, `buildCore`).
    - NPCs change floors through the lift (`go()` → `p.transfer`).
    - The Director rides the lift (`rideLift`/`tickLift`) or walks the stairs (`inWell`/`stairHeight` in `stepPlayer`).
  - Walking:
    - `findPath` (A* per floor grid built from `WALLS`) and `goTo` (crosses floors via the lift).
    - The "Go to" menu (`G` key).
  - Manners: `startAttend`/`endAttend`. People within 2.3 m stop, stand, face you and greet you.
  - Macs: `macDesk` puts a Mac on every desk, and `drawScreen` draws what the person is doing; the screen also shows in the talk panel.
  - Guests: `board.guests` (live chats from the last 20 minutes plus chats waiting for a person). They walk in or out (`syncGuests`) and are baked into light meshes while seated.
- 11.6 play mode (`initPlay`, `P`):
  - The stage goes full screen.
  - HUD: today's list, a mini-map (click to walk), and a hotbar that opens app pages in an iframe window (`?embed=1`), plus a feed and a pause menu.
- 11.7:
  - Voice:
    - Speech in: `listen()` uses the browser's SpeechRecognition. The desktop app (Electron) has none, so it records and sends to `POST office/transcribe` (OpenAI whisper-1 or Gemini).
    - Replies are spoken with `speechSynthesis` (toggle 🔊).
    - Voice tasks go to the command endpoint.
  - Discussions: `POST office/discuss` handles each round and the final round (`wrap`):
    - Each round: every AI participant replies in turn; jobs become tasks.
    - Wrap: minutes are saved to the Data room, and action items become tasks.
    - Participants are called to the meeting room through `office/call`.
  - Client panel in the office: the chat, a reply box (`inbox.send`), hand to AI (`inbox.mode`), and close (`inbox.action` `close` archives the chat, and the guest walks out). Archived chats are not guests.
  - Sounds: `SFX` and `tickSounds`, all synthesised with WebAudio (no sound files).
  - Coffee and tea: `startDrink` → `giveCup` → `tickDrink`. You take sips, and after 25 s (or E) the cup goes down.
  - The Director (`opts.you`) wears a navy suit.


**11.8 — Apple-style design and motion** (`public/assets/design.css`, `public/assets/motion.js`)
- `design.css` loads last (after page styles). It restyles everything without changing behaviour:
  - Apple system colours (dark and light), the system font, and size-specific tracking (tight for large text, slightly loose for small).
  - Content sits on solid cards. Chrome uses translucent materials: the sidebar, menus, popovers, toasts, and the top bar once the page scrolls.
  - Buttons react on press (`:active` scale), and switches use iOS proportions.
  - It responds to `prefers-reduced-motion` (fades only), `prefers-reduced-transparency` (solid surfaces) and `prefers-contrast: more` (stronger borders).
  - The spring curves are CSS `linear()` easings generated from damping ratio and response (`--spring`, `--spring-bounce`, `--spring-fast`).
- `motion.js` (loaded before `pilot.js`) is a spring engine: `pilotMotion.animate / set / value / flip / project / rubberband`.
  - Animations start from the value on screen and keep their velocity when retargeted, so they can be interrupted.
  - Selection indicators (`.ink`) glide in the sidebar, tab strip, settings menu and segmented controls. The sidebar and tabs continue from the previous screen (sessionStorage).
  - Dialogs grow out of the point you pressed and shrink back into it. This patches `HTMLDialogElement.showModal/close` globally: `close` fires after the exit animation, and reopening mid-close reverses it.
  - Popovers (`.menu`, `.rep-pop`) spring from their button. A MutationObserver watches the `hidden` attribute, keeps the element visible with `.leaving` while it springs out, and leaves the attribute itself true to the code that set it.
  - Toasts go into `#toast-stack`. Any `toast.remove()` now dismisses with motion, holding while the pointer is over the toast. Swiping right dismisses, using momentum projection.
  - Lead board: pointer-based drag replaces HTML5 drag-and-drop. The card follows 1:1 from the point you grabbed, the other cards make room (FLIP), and a flick carries the card to the column it is heading for. Escape cancels. The click after a drag is swallowed; a plain click still opens the chat.
  - The split-view divider rubber-bands past 22–70% and springs back.
- Fixes in 11.8:
  - Offline AI replies no longer quote other products when a customer asks for one that is not in the catalogue. It says the product is not listed, shows what is, and logs a note for the team (`LocalBrain::unknownProduct`, `SalesDesk` "note").
  - The Data room passcode field was 1438px wide and caused sideways scrolling.
  - Select chevrons were missing in light mode.
  - The login and setup pages loaded stale CSS.


**11.9 — Windows app stability, 419, Knowledge PDFs**
- Desktop launcher (`desktop/main.js`):
  - **Quick start.** Start-up work runs only when something changed: the stamp is the version + `.env` + routes/config/provider times + migrations, kept in `storage/pilot-prepared.txt`. When it does run, it is one PHP start (`php artisan pilot:prepare`: migrate, seed, gateway `.env`, caches), not eight.
  - **Leftovers.** A crashed or force-ended Pilot leaves PHP/Node running. On start, `freePorts()` stops anything running from Pilot's own folder (the PIDs are kept in `storage/pilot-pids.json`; on Windows a PowerShell sweep by executable path).
  - **Lanes.** 4 fast workers serve pages. 2 workers form a slow lane for requests that wait on the AI (`SLOW_PATHS`: talk, discuss, transcribe, brief, command, test-ai, knowledge test, suggest/ask, task retry, simulator). A watchdog restarts a worker that does not answer `/session/ping` within 15 s.
  - **Closing the window quits**, through every path (close, closed, window-all-closed), unless "Keep running" is ticked or the app was started by Windows at sign-in. Reopening after more than 10 minutes in the background reloads the page.
  - `backgroundThrottling` is now on. The 3D office returns early from `frame()` when `document.hidden`; before this, a hidden window kept drawing at full speed.
  - The office measures its frame rate in the first seconds and switches to smooth mode by itself on a slow PC (`autoQuality`; only when the person never chose a mode).
- AI calls (`LlmClient::http`):
  - Every call has a 10 s connect timeout. Inside a page request the total is capped at 75 s; the engine keeps long limits.
  - After a connection failure, AI calls pause for 60 s (`pilot-ai-down` cache key), so chats and pages do not each wait again.
  - `connectionHelp()` explains certificate, DNS and timeout problems separately.
- 419 Page Expired:
  - Sessions last 30 days (`SESSION_LIFETIME=43200`; the launcher also fixes older `.env` files).
  - `public/assets/session.js` loads on every page (layout, login, setup). It renews the token every 10 minutes and when the window comes back, and it always sends the current token (it patches `fetch` and `XMLHttpRequest.setRequestHeader`). A form open longer than 5 minutes gets a fresh token before it is sent, and a 419 is retried once.
  - `GET /session/ping` returns a fresh token.
  - `Exceptions/Handler`: a 419 is never shown as an error page. Scripts get JSON with a new token; pages go back with "This page was open for a long time…"; a stale logout simply logs out.
- Knowledge:
  - PDFs are read first with Mozilla PDF.js on Pilot's own Node (`tools/pdftext/pdftext.mjs`, pdfjs-dist 4.10 legacy build, Apache-2.0, in `tools/pdftext/pdfjs`). It handles PDFs protected against copying or printing, damaged files and more fonts.
  - The PHP reader is the backup. It is also used for mostly Hindi or Gujarati PDFs, where it joins letters correctly.
  - Password-locked, scanned and damaged PDFs get clear messages.
  - Files over 2 MB are read in the background by the engine (`Knowledge::work`, status `queued`, at most 2 attempts). The upload script refreshes the token and retries a 419.
  - Search: a word found in almost every passage keeps a minimum weight (idf ≥ 0.3). Before, a one-brochure knowledge base found nothing for its own product name.
  - `.md` files are read as text, with their headings kept as sections.
- Updater: `desktop/build-windows.sh` also builds `Pilot-Business-Suite-Update.exe` (`windows/updater.nsi`).
  - It contains only the app code (app, config, routes, resources, public, lib, tools, gateway `src`) plus the new `main.js`. PHP, Node, the vendor folder and all data stay as they are.
  - It stops Pilot, backs up `main.js` and the routes, clears the caches, and writes `server/VERSION`. The next start then runs `pilot:prepare`.


**11.9.1 — Windows uploads, chat photos, company processes**
- **Root cause of "Server Error" on upload in the Windows app:** the bundled PHP (conda-forge build) has no `fileinfo` extension, and the package does not offer one. Laravel's storage (Flysystem `FinfoMimeTypeDetector`) creates a `finfo` object whenever it opens a disk, so every upload, every saved WhatsApp photo and every opened chat file crashed with `Class "finfo" not found`. Confirmed by running the real Windows PHP under Wine.
  - `bootstrap/finfo.php` (loaded first by `bootstrap/app.php`, only when the extension is missing) provides a `finfo` class, the `finfo_*` functions and `mime_content_type`. They are backed by `App\Support\Mime`, which reads file signatures: PDF, images, audio, video, Office (by zip contents), RTF, SVG, HTML, text.
  - The code uses `Mime::of($path, $name)` instead of `getMimeType()` / `mime_content_type()`.
  - Knowledge upload: each file is handled in its own try/catch, so one bad file is reported instead of failing the upload. Script (JSON) requests get the real error message instead of "Server Error".
  - PDF.js writes its result to a temporary file instead of the console (more reliable on Windows).
- **Testing Windows PHP under Wine:** run Wine with a clean environment (`env -i …`; the sandbox's `MALLOC_*` variables crash Wine) and `WINEDLLOVERRIDES="vcruntime140=n;vcruntime140_1=n;msvcp140=n"`, so PHP uses the bundled Visual C++ runtime. The server must run with `public/` as its folder. Helper scripts used: `/tmp/w.sh` and `/tmp/wsrv.sh`.
- **Chats:** messages sent from the owner's phone had the CSS class `phone`, which is the Test phone mock-up (360×660 black frame). They now have the class `from-phone`: a normal sent bubble with a "Sent from your phone" label.
- **Company processes** (Knowledge → "Company processes" tab):
  - Category `process`. Written processes use the Markdown editor dialog `dlg-kb-process` (Write/Preview, template, open .md file, download .md via `knowledge/note/{source}/md`). An uploaded .md, Word or PDF file goes in with `category=process`; an .md file is titled from its first `#` heading.
  - `Knowledge::forPrompt` puts every active process first as "HOW WE WORK", up to about 4,500 characters. That text reaches every AI use (customer replies, tasks, talking to employees, discussions) through `Brain::businessBrief`. Customers are told only what helps them.

**11.9.2 — Human-sounding messages, window and tabs, voice tasks**
- **Writing skill (`app/Pilot/Ai/Style.php`):**
  - `Style::CUSTOMER` holds the WhatsApp writing rules: short, plain, like a person at the shop, no AI filler, at most one or two emoji, one question at a time. It is added to the sales prompt, follow-ups and broadcasts.
  - `Style::TEAM` sets the tone between colleagues. It is added to AgentWorker, TaskRunner research, and Director talk/discuss.
  - `Style::clean()` runs on every outgoing text (sales replies, follow-ups, broadcasts, the `send_whatsapp` action). It removes filler phrases and turns Markdown into WhatsApp formatting (headings and `**x**` become `*x*`, bullets become `•`, links become `text: url`, tables are dropped).
  - `Style::replies()` splits long blocks (over 320 characters) into at most 3 bubbles. Lists stay in one piece.
- **Sidebar highlight drift:** the app size setting uses `body { zoom }`, and `getBoundingClientRect` returns zoomed pixels. `motion.js` now positions highlights with `offsetLeft/Top/Width/Height`, and uses `pilotMotion.zoomOf()` for popovers, dialogs, flip animations and lead dragging. Checked at 90/100/110/125%.
- **Desktop window (`desktop/main.js`):** frameless title bar (`titleBarStyle: 'hidden'` + `titleBarOverlay`, 40px). The window controls take the rail colour of the theme. `setTheme` logs `pilot:theme:<t>`, which main.js picks up from `console-message`. The window opens maximized, and the page gets `html.desktop-app`. The splash screen was restyled.
- **Open-screen tabs:** browser-style tabs in the window's top band (`--rail`, `--band`). The active tab joins the page with curved feet; the other tabs are quiet with dividers. In the desktop app the band is the drag region and leaves room for the window controls. The old `.tab::before` dot from pilot.css is reset.
- **Voice:**
  - `pilot.listen()` uses the browser's speech recognition. In the desktop app it records and sends the audio to `office.transcribe` (Whisper or Gemini), and stops after 60 seconds.
  - There is a mic button in the command bar.
  - "Assign task" has a "Speak the task" button. It fills in the title and details, ticks the employees named, and sets kind, priority and repeat from keywords in English, Hindi, Hinglish and Gujarati.

**11.9.3 — Chats header fix, slow-request log, quieter gateway**
- On Chats, `.main` clips its content (`overflow: hidden`), so the sticky top bar's `top: var(--band)` was counted again inside it. The top bar slid 40px down over the chat list. It is now `position: relative` there.
- `body:has(#tabs)` was replaced by the class `body.with-tabs`, which the layout sets on the server, so the browser no longer re-checks it on every page change.
- `App\Http\Middleware\SlowLog` (first in the `web` group) writes every request over 1.5 s to `storage/logs/slow.log`: time, ms, method, path and status, with no query string or body. Use it to find what is slow on a machine.
- `wa-gateway/src/quiet.js` (imported first) drops the Signal library's console dumps ("Closing session: …"), which printed private session keys into `wa-gateway.log`.

**11.10 — Sales-first suite, companies, AI that understands customers**
- **Companies** (`app/Support/Tenant.php`, `app/Http/Middleware/SelectCompany.php`, `SuperAdminController`, `resources/views/superadmin/`):
  - Each company has its own database (`database/companies/<code>.sqlite`) and files (`storage/app/companies/<code>/`). The business that existed before is `main`: `database/database.sqlite` and `storage/app`, unchanged.
  - The company list and the super admin login are in `database/companies/companies.json` (password stored as a hash). That folder is ignored by git, and the updater never touches it.
  - Choosing the company for a request: `SelectCompany` runs first in the `web` group.
    - It follows the `pilot_co` cookie, set by `/c/<code>` or by the login form's "Company code" field (shown once a second company exists).
    - WhatsApp webhooks go to the company named in the session (`pilot-<code>-<id>`; plain `pilot-<id>` is main).
    - Each company has its own session cookie, so a login in one company never counts in another.
    - `Tenant::switchTo()` repoints the sqlite connection, the local disk, the file cache, `Settings`, `Team` and `Pipeline`.
  - Stored files go through `Tenant::files($relative)` (replaces `storage_path('app/…')`).
  - The WhatsApp gateway is shared. Its keys (`Settings::SHARED`: gateway_url, gateway_key, webhook_secret) are always read from and written to main's database.
  - `pilot:run` gives every active company a work round. A company database is migrated the first time it is used after an update (`Tenant::ensureMigrated`, which compares migration counts).
  - The super admin portal at `/superadmin`:
    - The first super admin can only be created with a Director login of main.
    - It lists companies with their numbers and creates them, with an optional Director login and the option to share main's AI key.
    - It can rename a company, set a new password for one of its logins, pause and resume it, and archive it (the database moves to `database/companies/archive`).
    - "Open as Director" signs in through a one-time link that works for 60 s (cache key `pilot-enter-<token>`, read by `AuthController::company`).
- **Editable sales pipeline** (`app/Pilot/Pipeline.php`, `crm/leads.blade.php`, `public/assets/leads.js`):
  - Stages are kept in the `pipeline` setting. The six built-in keys (new, engaged, qualified, order_pending, won, lost) can be renamed, recoloured and reordered but not removed. Custom stages use `c_…` keys; the default includes `c_quoted` ("Price shared"). Won and Lost always come last.
  - Each stage has a "meaning". The AI reads it (`Pipeline::forPrompt`) and may move leads into custom stages (`Pipeline::aiKeys`, never new or won).
  - The board:
    - search and owner/temperature filters;
    - column totals for count and deal value;
    - click a card to edit name, city, wants, value, stage, temperature, owner, next follow-up, why lost and notes, and to see the AI's customer profile;
    - "Add lead" by hand;
    - "Edit stages" (Director or Settings access) — leads in a removed stage move to the stage before it.
  - New columns: `leads.value` and `leads.profile`.
- **Side menu:** the everyday screens are always shown (Office, Chats, AI asks you, Sales pipeline, Orders, Approvals). Everything else is in one "All tools" menu, grouped into Marketing, Work and Setup (`layouts/_navlink.blade.php`). It remembers whether it was open and opens by itself on one of its screens.
- **AI that understands customers** (`app/Pilot/Ai/Skills.php`, `MediaReader.php`):
  - Customer profile per lead (who, need, crop, place, language, tone, budget, objections, decision, stage note). The AI returns `profile` updates with every reply; `Skills::merge` keeps known values. The profile is read before the next reply and shown on the pipeline card.
  - Ten sales playbooks: mirror, discover, recommend, price, objection, dealer, problem, close, complaint and reengage. `Skills::choose` picks mirror plus up to three that fit the message, the stage and a return after 3+ days. They can be switched off in Settings → AI → Sales skills, which also has "Your own sales rules" (`sales_rules`).
  - Files customers send are read once and kept in `messages.meta.ai_text`; `Message::forAi()` shows that text to the AI. Photos go through `LlmClient::see` (Claude, OpenAI and Gemini vision). Documents use `Extractor::file`. Voice messages use `LlmClient::hear` (OpenAI whisper-1 or Gemini). At most 4 files are read per round.
  - `Style::CUSTOMER` has a STRUCTURE section: a product card of at most 8 lines, then a separate question. The filler filter now works on every line, including bold text.
  - General questions: the existing web lookup (`Brain::webAnswer`) is unchanged.
- **AI asks you** (`app/Pilot/Questions.php`, `QuestionController`, `questions/index.blade.php`, table `questions`):
  - The AI puts `ask_owner` in its JSON when only the business knows the answer (trade price, special request). It tells the customer it is checking and keeps chatting.
  - Handoffs also create a question, of kind handoff or complaint. There is one open question per chat; new ones are added to it.
  - On the page you answer in your own words. "AI writes the reply" (`Questions::compose`) or "Send my words" sends the answer; a preview can be edited before it goes. Options: "Remember this answer" (a Knowledge FAQ with `origin` = owner) and "Give the chat back to the AI".
  - There is a menu badge (`questions` in the pulse).

**11.10.2 — WhatsApp gateway on the Lite Connector v2 core** (`wa-gateway/README.md`)
- The gateway now runs on the v2 core with Pilot's routes and events, so Pilot's PHP did not need changes for messages.
  - It connects as a macOS desktop (`Browsers.macOS`). That alone was not enough: Baileys rc14 always puts `Platform.WEB` in the login message, and WhatsApp answers that with 405. `session.js` sets `proto.ClientPayload.UserAgent.Platform.WEB` to MACOS at load (env `WA_PLATFORM`). This was confirmed on the Mac on 1 Dec, where both numbers got 405 until the change.
  - Reconnects follow WhatsApp's disconnect code: 401/411 logged out, 403 banned, 440 replaced (stops after 3 tries), 515 restart, anything else retried forever with backoff up to 5 min.
  - Supporting pieces: watchdog, WhatsApp version refresh every 6 h, memory guard, crash-safe login with backup, a disk-backed webhook outbox (404 is retried), a lock against a second copy, and the reason logged on every disconnect.
  - New routes: `/sessions/:id/restart`, `/sessions/:id/stop`, `/sessions/:id/check?phone=`, `/media/:id/:file`, `/sessions/:id/avatar`, and a detailed `/health`. `/start` waits up to 8 s for the first QR code.
  - Status events carry `code`, `reason` and `hint`. New statuses: stopped, replaced, banned.
- Pilot side:
  - `channels.status_note` holds the gateway's explanation (`Ingestor::note`). It shows on the WhatsApp page and in the QR window, and is cleared on connect.
  - Removing a number now logs it out in the gateway too. Before, a removed number kept reconnecting forever.
- Found on the Mac (1 Dec): another app ("Pilot CRM", `com.pilotsoftwares.pilotcrm`) took port 8010, so Pilot Business Suite was moved to 8030 (LaunchAgent `PORT` and `start.sh` default). The gateway's `CRM_WEBHOOK_URL` follows the port on every start.

- 1 Dec, Mac only: **AI replies switch** in the top bar (`SettingsController::aiReplies`, setting `ai_replies`). Off = no AI replies (`SalesDesk::respond`), no follow-ups (`Followups::run`), no lead-finder outreach, and AI messages still queued are cancelled (marked failed "Not sent: AI replies were switched off"). Messages you send yourself, order updates and broadcasts still go out.
- 1 Dec, Mac only: **Lead finder** (`/leadfinder`, nav "Find leads", area `sales`).
  - Tables `prospect_lists` and `prospects` (migration `2026_12_01_000002`). Models `ProspectList`, `Prospect`.
  - `app/Pilot/Leads/Sheet.php`: reads .xlsx (ZipArchive, no library) and .csv (delimiter and encoding detection), writes .xlsx and .csv. Cells starting with = + - @ are escaped.
  - `app/Pilot/Leads/Finder.php`: column guessing (English, Hindi, Gujarati headers, or the values), phone clean-up (`Actions::normalisePhone`, first number in a cell with two), de-duplication by `phone_key`, people already in Pilot marked `existing`. `google()` uses `LlmClient::research` and only keeps entries with a real phone; the prompt forbids invented numbers and asks for the source URL. `score()` rates fit 0-100 in batches of 40. `checkWhatsApp()` uses the gateway's `/check`.
  - `app/Pilot/Leads/Outreach.php`: called from `Engine::tick` (`$stats['outreach']`). One first message per sending list per gap (work hours spread over `per_day`, at least 3 minutes, plus jitter), up to `per_day` (max 100), only in work hours and only while `ai_replies` is on. Each lead becomes Contact + Lead (stage `new`, mode `ai`, `assigned_agent_id` = chosen AI employee, notes with the source) + Conversation, then `Outbox::queue`. Skips: no WhatsApp, opted out, already chatting (when "skip people already in my chats" is on). Message: AI-written per lead (`Style::CUSTOMER` + cold-message rules) or the template with {name} {company} {city} {in_city} {agent} {business}; edited previews are saved per lead.
  - Save: Excel/CSV download; Google Drive via `GoogleDrive::uploadSheet` (CSV converted to a Google Sheet in the Pilot folder; needs Drive connected).
  - "Replied" = an inbound message in that contact's chats after `sent_at`.
  - UI: `resources/views/leadfinder/*`, `public/assets/leadfinder.js`, `leadfinder.css`.

- 2 Dec, Mac only: **WhatsApp names, older chats, remove buttons, Data room folder.**
  - Gateway (`session.js`): handles `messaging-history.set` (sent as `messages` with `history: true`, in batches of 200; history media is not downloaded and shows "open it on the phone"), `messages.upsert` type `append` (history; media downloaded if under 2 days old), and `contacts.upsert` / `contacts.update` (event `contacts` with `{phone, name, notify}`; `name` = saved in the phone's contacts). `@lid` chats are resolved to phone numbers through `signalRepository.lidMapping`. Names are cached in `sessions/<id>/contacts.json`. `syncFullHistory` is on (env `WA_SYNC_HISTORY=false` turns it off). New routes: `POST /sessions/:id/history` (on-demand history for one chat via `fetchMessageHistory`), `GET /sessions/:id/contacts`, `POST /sessions/:id/contacts/refresh` (clears app-state versions and resyncs the contact list).
  - Pilot: `contacts.saved_name`, `wa_name`, `name_source` (phone | wa | user) and table `wa_names` (migration `2026_12_02_000001`). `App\Pilot\WhatsApp\Names` decides the shown name: typed in Pilot > saved on the phone > WhatsApp name. Names typed in Chats, the pipeline card or New chat set `name_source = user`.
  - Chats: messages are ordered by time (`COALESCE(sent_at, created_at)`), polling returns `reload: true` when older messages arrive. "Show older messages" loads more from Pilot, then "Load older messages from the phone" (`inbox.older`). Trash button in the chat header and buttons in the contact panel: `inbox.remove` (remove the lead, the chat, or both; deleting on the phone is optional). Removed chats are recorded in `removed_chats`, so history from the phone does not bring them back. The old "Delete chat" also records there.
  - WhatsApp page: "Sync names from phone" (`channels.names`).
  - Data room: "Folder on this computer" card. "Choose folder…" opens the Mac's own folder window (`osascript choose folder`), plus Type a path, Open in Finder, Copy all documents now, Stop copying. `DataRoom::checkFolder` writes a real test file (macOS privacy can block Desktop/Documents/Downloads/cloud folders for php). Lead finder's "Save to folder" writes an Excel file to `<folder>/Lead lists/` when Google Drive is not connected.

**Open / next**
1. Sending voice notes recorded in the browser (needs conversion to WhatsApp's audio format).
2. Command bar with plan → confirm before acting.
3. Quality checks on AI results.
4. More realistic office and characters (needs licensed 3D models).
   Walk mode has no furniture collision (only walls, doors, cars, trees). The Devices/printer part of the uploaded 3D upgrade folder was not in the folder, so it is not merged.
5. Live server hosting (and evaluating the official WhatsApp Business API for scale).
6. Real-world testing with a live AI key and a real linked WhatsApp number. The code is only tested with stand-ins for the AI services.
7. Business details still to settle: product range, end customers vs dealers, payment gateway, courier.

**Known limits**
- On Windows, PHP's built-in server serves one request per process, hence the workers + proxy.
- The Baileys linked-device method is unofficial WhatsApp Web; heavy bulk sending can get a number banned.

---

## 9. Conventions

- **UI copy:** plain and active ("Save changes", "Add employee"), sentence case. Empty states say what to do next.
- **Themes:** CSS variables per theme (`data-theme` on `<html>`); visual rules live in `design.css` (Apple-style). Check both light and dark, and reduced motion. Bump the `?v=N` cache-buster on asset links when you change CSS or JS.
- **No secrets in logs or code.** AI keys are stored in settings and shown masked.
- **Commits** describe the user-visible change.

## Studio UI, Kommo style, pipelines (2 Dec 2026)
- **Interface switch**: Settings → Appearance → Interface (Company default / Studio / Classic), Style (Clean Pro, Graphite, Unicrop Green, Kommo CRM, Midnight Blue), Animations (Full / Calm / Off). Director sets the company default (also used by the sign-in screen). Code: `app/Support/Ui.php`, `public/assets/studio.css|js` (loaded only when Studio is on), Lucide icons in `resources/icons-lucide.php`.
- **Sign-in**: Mac-style lock screen `resources/views/auth/login-lock.blade.php` when the company default is Studio. Remembers the last person in cookie `pilot_last`; `?switch=1` shows the email field.
- **Pipelines**: main pipeline in setting `pipeline` (+ `pipeline_name`), extra pipelines in `pipelines` (JSON, keys `p_…`). `leads.pipeline` (null = main). Every pipeline keeps the six built-in stages, so orders/payments/AI work everywhere. `Pipeline::stages($pipe)`, `keys($pipe)`, `allKeys()`, `savePipeline()`, `deletePipeline()` (leads go back to main).
- **Pipeline screen** (`crm/leads.blade.php`, `leads.js`): pipeline switcher, board/list view, "Search and filter" panel (quick filters, created/updated, stages, responsible, follow-up, value range, priority, status, source, quiet 3+ days, tags any/all), saved searches (localStorage), CSV export (`leads/export`, same filters), minimized stages (per pipeline, localStorage), stage "+" quick add, customizable cards (fields + compact size, localStorage), tags editor in the lead dialog.
- **Mac app**: Electron (arm64) wrapper, source in the cloud workspace `macapp/src/main.js`; opens http://127.0.0.1:8030 (falls back to 8010), user agent `PilotMac/1.0`, native menus (⌘1–6, ⌘N, ⌘K, ⌘,). Installed by double-clicking `Install Pilot App.command` (ad-hoc signs it on the Mac).

## Accounts, pipeline tools, after-sale reminders, owner tools (2 Dec 2026, Mac only)
- **Accounts = the owner's Ledger Books app** (`resources/accounts/ledger-books.html`, "Pilot360 Accounting Suite": companies, parties, products, PI, invoices, purchases, credit/debit notes, receipts/payments, journals, daybook, ledger, GST split, PDF). `AccountsController::show` serves it with `window.PILOT` injected before its script and `public/assets/accounts-bridge.js` after it.
  - Data: table `ledger_books` (one row per company DB): the app's whole JSON, stored **as raw JSON** (never through PHP arrays — empty `{}` would become `[]` and the app would lose data), with a `version`. The bridge wraps the app's `save()` and POSTs `{db, base, tenant}` to `accounts/data` 0.5 s after each change; 409 = changed in another window → "Load latest copy". Wrong company tab → refused.
  - Opens unlocked (Pilot login protects it); "← Pilot" button in its top bar. jsPDF is served locally (`public/assets/vendor/jspdf`).
  - `?make=pi|invoice&lead=|order=|contact=` → party created/found by phone, lines from the order (or the lead's open order / matched catalogue product, tier price), editor opens filled; the saved doc gets `pilot: {lead_id, order_id, contact_id}`. `#pi` / `#invoice` / `#receipt` open a blank one.
  - "Send on WhatsApp" on a document page: the app's own PDF is captured (jsPDF `save` hooked) and POSTed to `accounts/send` → `Outbox::queueMedia`. A PI moves an early lead to "Price shared" (`c_quoted`) and sets its value.
  - Pilot reads the books in `App\Pilot\Accounts\Books` (balance = the app's partyBalance, `receivables()` with open bills and overdue days, `purchasesByCustomer()`). Area `accounts` in roles; nav "Accounts"; New menu "Proforma invoice"; Make PI / Invoice on lead cards, chat panel and orders; "Owes ₹…" shown on leads and chats.
- **Automate** (Kommo Salesbot-like): `stage_rules` + `stage_rule_runs`, `App\Pilot\Agents\StageRules` (engine tick). Triggers enter / stay N days / no reply N days; actions message, AI message, file, move, priority, tag, assign, hand to person, follow-up, tell owner. Once per lead per visit (`leads.stage_at`, set in `Lead::booted`). Customer messages only for leads arriving after the rule was made; respect AI switch, work hours, opt-out.
- **Bulk actions** (`leads/bulk`): select mode (⋯ menu, or shift/⌘-click; checkboxes in list view) → stage, pipeline, give to, priority, add/remove tag, remove.
- **Lead source** `leads.source` (`Lead::SOURCES`): set by Inbound (whatsapp/ad), Lead finder, AI team, New chat (outgoing), Accounts; chosen by hand otherwise. Filter + list column + dashboard.
- **Duplicates** (`leads/duplicates`, `leads/merge`): same person with several open leads, or same name+city with different numbers. Merge moves chats/orders/tags/notes to the kept lead.
- **Customer types and price lists**: `contacts.customer_type` (farmer/retailer/dealer/distributor), `products.prices` JSON, `Product::priceFor()`. Used by chat orders, PI prefill and the AI prompt (CUSTOMER TYPE line; never share another type's price). Catalogue also has unit, HSN, GST %, reorder days, season months.
- **After the sale** (`App\Pilot\Agents\AfterSale`, switches on Follow-ups, all off by default): payment reminders from Accounts on chosen days after due (spaced, reset when paid; `ledger_reminders`), reorder reminders after a product's reorder days (Pilot orders + Accounts invoices), season reminders in a product's season months. "Remind" button on the dashboard sends one now.
- **Evening summary** (`OwnerDigest`, Follow-ups switch + hour) to `owner_phones`.
- **Sales dashboard** (`/sales-dashboard`, needs "see numbers"): KPIs, weekly in/won, pipeline funnel with days in stage, sources, best products, team leaderboard with monthly targets (`sales_targets`), customers who owe, stuck leads, summary preview.
- Migration `2026_12_02_000003_sales_suite`.

## Rail menu, Accounts in the Pilot window, office staff (2 Dec 2026, evening)
- **Rail menu** (Studio default, pref `menu` = rail|panel; Settings → Appearance → Menu): `layouts/_rail.blade.php`. Icon + short name for the person's chosen screens (pref `rail`, default Office, Chats, AI asks, Pipeline, Orders, Accounts, Dashboard), More opens a panel of every other tool with a one-line description and search. Customize (in More): drag a tool onto the rail or press +, drag to reorder, drag back into the panel or hover → "−" to take off; items shake gently while customizing (still with reduced motion / motion off). Done saves `rail` prefs; Reset = default. AI on/off button at the bottom drives the real switch. "Full list" = old panel.
- **Accounts inside Pilot**: `/accounts` is a normal Pilot page (`accounts/page.blade.php`) with the app in an iframe (`/accounts/app?embed=1`). In embed mode the bridge applies Pilot's style (accent/theme from the Studio style, system font, hides the app's own brand and lock buttons) without saving those look changes into the books. Query (`make=pi&lead=…`) and hash (`#pi`) pass through.
- **Office staff on WhatsApp** (`App\Pilot\Staff\StaffDesk`, `StaffController`, migration `2026_12_02_000004`): in a chat's contact panel "Mark as office staff" → name, department (existing or preset: Accounts, Sales, Dispatch & logistics, Purchase, Production, Marketing, Admin & HR, Field staff, Customer support, Quality — created on first use), job title. Creates a human Agent (`agents.phone`, `agents.contact_id`), sets `contacts.staff_agent_id`, removes open leads for that number. Chats: tabs "Customers" (staff excluded) and "Office staff"; department tag; no AI/Me switch. Inbound from staff: never a lead, no AI reply, no follow-ups/broadcasts.
  - Tasks: "Give a task" in the staff panel (or any Task for a human agent with a phone) is sent on WhatsApp (`Task::created` → `StaffDesk::sendTask`, status working; TaskRunner skips them). Staff reply "done 12" / "ho gaya" / "kar diya"… → task done with their note, thank-you reply, Director report under the bell. "Done" button in the panel too. They appear on the Team page in their department.
