# Pilot Business Suite

A virtual office of AI employees that runs a WhatsApp-led product business: ads bring leads to WhatsApp, the AI team chats, takes orders, follows up, and reports to you.

Laravel 10 · PHP 8.1+ · Blade · no build step, no CDN · SQLite locally, MySQL on a live server · Node.js 20+ for the WhatsApp gateway.

## Start it on this computer

```bash
cd pilot-business-suite
./start.sh
```

Then open http://127.0.0.1:8010. The business starts **completely blank**: the first screen asks you to create your own Director login and company name. After that you build everything yourself: offices, roles, AI and human employees (give an AI employee the job "Answers new leads" so WhatsApp chats get replies), products, knowledge answers, follow-up rules, ads and quick replies.

`start.sh` creates `.env` and the database on first run, then starts the website and the office engine. Stop it with Ctrl+C.

**Windows:** run `Pilot-Business-Suite-Setup.exe`. It installs for your Windows user (no administrator needed) into `%LOCALAPPDATA%\PilotBusinessSuite`, with its own PHP 8.5 and Node.js 22, adds a desktop shortcut, a Start-menu folder (open, stop, data folder, uninstall) and starts Pilot by itself when you sign in. Pilot then runs at http://127.0.0.1:8010. Running the installer again updates Pilot and asks whether to keep your data or start blank (the old data is moved to a backup folder). Uninstalling keeps your data unless you choose to delete it. The installer is built on Linux with `makensis -DSRC=<app folder> windows/installer.nsi`; `windows/pilot.ps1` is the launcher (first-run setup, background web server, separate webhook server on port 8011, office engine and WhatsApp gateway, restarted automatically if they stop). Logs: `storage\logs`.

**One-file install on a Mac:** double-click `Install-Pilot-Business-Suite.command`. It installs Homebrew, PHP and Node.js if needed, puts Pilot in `~/PilotBusinessSuite`, sets it to start by itself and opens it. If Pilot is already installed it asks whether to keep your data or start blank (old data is moved to a backup folder, never deleted).

Want sample leads and orders to explore? Run `php artisan pilot:demo` once.

Manual start, if you prefer:

```bash
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed
php artisan serve --port=8010      # terminal 1: the website
php artisan pilot:run              # terminal 2: keeps the AI team working
```

## The office

The first screen is a 3D office. Each AI employee has a desk in their room (Sales, Orders & Support, Growth, Manager).

- Working now: at the desk, typing, with a bubble saying what they are doing.
- Free: at the desk or on a short walk. Off duty: on the lounge sofa.
- Click an employee (or their name in the team list) to see what they are working on, their recent work, and to assign a task.
- Drag to look around, scroll to zoom. The sun/moon button switches light and dark view.
- The amber "Not live yet" bar lists what is still missing before real customers can be served.

Works without internet: the 3D library (three.js, MIT licence) is bundled in `public/assets/vendor`.

The arrow at the top of the side menu minimises it to icons and brings it back.

**AI service status:** the pill in the top bar shows which AI service is answering. If it turns red and says "AI problem", hover it for the reason (wrong key, no credit, service busy). While that lasts, replies fall back to the basic built-in brain. If you leave "Model name" empty, Pilot tries the current default model and then older ones, and remembers the one that works.

## Open Pilot without the Terminal (Mac)

Run this once:

```bash
./install-service.sh
```

After that Pilot runs in the background, starts by itself every time you log in to the Mac, and restarts if it ever stops. Open http://127.0.0.1:8010 or double-click "Pilot Business Suite" on the Desktop. The WhatsApp gateway and the office engine start with it.

- If Pilot is in Downloads, Desktop or Documents, the installer copies it (with your data) to `~/PilotBusinessSuite` and runs it from there, because macOS does not let background services read those folders. Update that folder from then on.
- **Updating later:** unzip the new version anywhere (for example Downloads) and run its `./install-service.sh`. The new code is copied in and Pilot restarts; your settings, database, WhatsApp logins and data room are kept.
- To stop it starting by itself: `./uninstall-service.sh`.
- If the link does not open, the reason is in `storage/logs/service.log`.
- This installer was written for macOS but could not be run on a Mac while Pilot was built. If it reports a problem, the last lines it prints say why.

This makes Pilot always available on this computer. It is still only reachable from this computer; other people and real ad traffic need a live server (see Going live).

## First things to set up

1. **Catalogue**: replace the two sample products with your real Hydrogel products and prices.
2. **Knowledge**: replace the sample answers (usage steps, delivery, returns, objections).
3. **Settings → Business**: name, approved claims, things the AI must never say.
4. **Settings → Payments**: UPI ID, Cash on Delivery, shipping fee, discount limit.
5. **Settings → AI brain**: choose Claude, OpenAI or Gemini and paste the API key, then press "Test saved AI connection". Without a key the built-in offline brain answers with rules and your Knowledge page.
6. **WhatsApp → Open test phone** (optional): play the customer before you connect a real number.

## Connect real WhatsApp

Pilot comes with its own WhatsApp gateway in the `wa-gateway` folder (linked-device method, the same protocol as the SetuCRM WhatsApp Lite connector). `./start.sh` installs it on first run, writes its keys, saves the same keys in Pilot, and starts it on port 3101. It needs Node.js 20 or newer:

```bash
brew install node      # once
./start.sh
```

Then: WhatsApp → Add number → Show QR → on the phone: WhatsApp → Linked devices → Link a device → scan.

- The WhatsApp page says whether the gateway is running. Its log is `storage/logs/wa-gateway.log`.
- Linked logins are stored in `wa-gateway/data`. Back that folder up; if it is lost every number must be scanned again.
- The test phone can be removed from the WhatsApp page once a real number is linked, and added back any time.
- Pilot's session ids are `pilot-<id>`, and it uses port 3101, so it does not clash with SetuCRM's gateway on 3100.

**Status of this part:** the gateway starts, Pilot reaches it, and signed events flow both ways (tested). Scanning a real QR and exchanging real WhatsApp messages could not be tested where Pilot was built, so do that first on your computer. If messages do not appear after linking, check `storage/logs/wa-gateway.log` and `storage/logs/laravel.log`.

**Risk to know:** this is the linked-device method, not the official WhatsApp Business API. WhatsApp can log out or restrict numbers that look automated or that message people in bulk. Pilot uses reply delays, typing gaps, a daily follow-up cap and slow broadcasts to reduce that risk. Use a dedicated business number.

## Your company: offices, employees, roles

Open **Team** (or "Build team" on the office screen).

- **Offices** are rooms on the 3D floor: the Director's office, manager cabins (one desk) and team rooms (as many desks as people). Add, rename, recolour, reorder or remove them; the floor rebuilds itself. Settings → Office floor sets how many offices sit in one row.
- **Employees** are either AI or people.
  - The seven built-in AI employees run the engine (replies, orders, follow-ups, ads, content, reports). They can be renamed, moved, restyled or switched off, not deleted.
  - New AI employees work on the tasks you assign them, guided by the job description you write.
  - People get a login and a role. Chats the AI hands over go to a person in the matching office (Sales or Support), otherwise to the Director. Anyone with Inbox access can take a chat over or assign it.
- **Roles** decide which areas a person may open. The Director role always has full access.
- You are the **Director**: your character sits in the Director's office. Rename yourself under Team.

In the office, a person is at their desk while Pilot is open on their screen, shown as working when chats wait for them, and absent when signed out.

**With or without AI:** with no AI key the team works in rule-based mode (fixed rules plus your Knowledge page). With a key, conversations are natural; if the service fails, rule-based mode takes over. People can always step in.

## Chats (WhatsApp workspace)

Menu → **Chats** works like WhatsApp Web: chat list with search and filters (Unread, Mine, Needs a person, AI handling, Hot), the conversation with ticks and a typing indicator, and a contact panel.

- **AI or Me** at the top of a chat decides who answers. Sending a message yourself takes the chat over; "Give back to AI" hands it back (the AI answers anything left unanswered).
- **Handled by** in the contact panel gives the chat to a person (the AI goes quiet) or to a specific AI employee (that employee answers it).
- **Suggest** asks the AI for a draft you can edit before sending. **/** opens quick replies (edit them in Settings → Working rules).
- **New chat** (+) starts a conversation with a new number and creates the lead.
- **Ask an AI employee** (tasks button) gives an instruction about this chat, e.g. "send him the price list and follow up on Monday". What they do is listed in the contact panel.
- People who are not managers see their own chats plus the ones nobody has taken.
- Photos, voice notes and documents show as placeholders: open them on the phone for now.

## AI employees that take actions

With an AI key, every task is done with real actions, not just written about:

find and create leads, update leads (stage, notes, labels), send WhatsApp messages, read a chat, list chats, give a chat to someone, schedule follow-ups, look up products, create orders, search the web, check the numbers, save to the Data room, and hand work to a colleague.

- **Tell your team** (box in the top bar): type an instruction in plain words; it goes to the best-suited employee. Example: "Add Ramesh 98765 43210 and send him our intro".
- **Tasks** shows each task with what the employee did step by step, the report, anything waiting for your OK (with Send / Don't send buttons), and Run it again.
- **Safety rules** (Settings → Working rules): messages to numbers that never wrote to you are allowed when *you* gave the instruction and otherwise wait for your approval; one task can send at most 25 messages (adjustable) before asking. People who said STOP are never messaged.
- **Without an AI key**, clear instructions still work: "Create lead Kiran 98111 00022 and send 'Namaste…'" creates the lead and sends that exact text; "Follow up on Monday" from a chat sets the follow-up.

## Tasks, research and the Data room

- **Assign a task** to one or several AI employees. Choose the kind of work, and optionally who gets the result next and what they should do with it (for example: Arjun collects shops, then Tara writes an intro message for each).
- You can also give a task while calling people to the meeting room or to your office.
- **Research on the live web** ("collect 10 agri retail stores in Vadodara with phone numbers") uses the AI service's own web search and lists its sources. It works with a Claude, OpenAI or Gemini key. Each web search is billed by the AI provider on top of normal usage.
- **No inventing.** With no AI key, a research task is marked "Could not finish" with the reason, instead of producing made-up names and numbers. Research written without web search carries a warning.
- **Data room** (menu, and a room on the office floor): every finished result is filed there. Search, open, download as .md, download lists as .csv, copy, or give the document to another employee with new instructions.
- **Copies outside Pilot** (Settings → Data room and Drive):
  1. *A folder on this computer.* Point it at a folder inside Google Drive for desktop and results appear in your Drive automatically.
  2. *Google Drive directly.* Paste a Google client ID and secret, press Connect, and results are uploaded as Google Docs to "Pilot Data Room". This sign-in was tested only against a stand-in for Google, so check it once with your own account.
- A message pops up when an employee finishes, with a link to the result. The employee's panel in the office lists their latest results.

## WhatsApp gateway: how to see what is wrong

The WhatsApp page now says exactly where the gateway stands (Node.js found or not, gateway installed or not, running or not), has a **Start the gateway** button that installs and starts it from inside Pilot, and shows the last lines of the gateway's log. Opening the page starts the gateway by itself when Node.js is present. If Node.js is missing, run `brew install node` once.

## Running the office

- **Call the team** (button on the office): send everyone, or chosen people, to the meeting room, or ask them to come to your office. They walk there and stay until you press End or the time is up. Customer chats are still answered meanwhile. When a meeting ends, the office manager writes notes into Tasks.
- **Receptionist** (Anaya, at the front desk) welcomes every new lead. She is an ordinary AI employee: rename, restyle or remove her under Team.
- **Client waiting area:** one visitor sits there for every chat that is waiting for a person.
- **Live displays:** the wall board by the walkway shows today's numbers, the pantry notice board shows what needs attention (WhatsApp not linked, AI problem, approvals waiting), each office has its own team board, the meeting-room TV shows a video meeting while people are in the room, and the reception wall carries your business name.
- **Full office view** shows only the office. The team list folds to a rail of faces with its arrow, and clicking the logo folds the side menu.
- **Settings → Office floor:** choose offices per row and which shared areas exist (reception, pantry, lounge, meeting room, play area).
- **Live office feed (API):** Settings → Office floor gives a read-only address that returns the whole live office as JSON, for a wall screen or another system. Anyone holding the address can read it; "New address" replaces it.

## AI key: if it does not seem to work

Settings → AI and automation: choose the service, paste the key, press **Save and test the AI connection**. The check runs in four steps and shows each one: reach the service, key accepted, model chosen (Pilot asks the service which models your key may use, so no model name has to be typed), test reply. That button saves the key and makes one real call. The status box under it shows the service, the last four characters of the saved key, the model in use, and the result or the exact reason it failed. Common reasons: the key belongs to a different service than the one selected, the account has no credit, or a model name was typed by hand that the account cannot use (clear "Model name" to let Pilot choose).

## Make it yours

- **Settings → Appearance:** light, dark or automatic view; accent colour; screen size 80–125%; comfortable or compact spacing; office speech bubbles, name tags and movement. Saved to each person's login.
- **Top bar:** A− / A+ change the screen size, the corners icon is full screen (shortcut F), the sun/moon switches view.
- **Side menu:** the glowing handle on its edge slides it down to icons and back (shortcut [).
- **Tabs:** every screen you open stays as a tab under the top bar. **Split view** puts a second screen beside the first with a divider you can drag; the arrows button swaps it into the main window.
- **Office:** buttons at the bottom left zoom, show the whole office, show the floor plan from above, and put the office in full screen.

The shared area has a pantry (coffee, tea, snacks, water, fridge), lounge, meeting room, play area (table tennis, foosball, bean bags), reception, printer and lockers. Free employees take short breaks there; a bubble says what they are doing.

## How ad tracking works

Each ad under **Ads** has a reference code (e.g. `IG01`) and a WhatsApp link with a pre-filled message containing that code. Use the link as the ad's button. The first message carries the code, so the lead and every order are credited to that ad. Enter daily spend and Pilot shows cost per lead, cost per sale and return for each ad.

## The AI team

| Employee | Job |
|---|---|
| Aarav – Sales | Replies to leads, answers questions, takes orders |
| Meera – Follow-up | Silent leads, pending payments, review requests, reorder reminders, broadcasts |
| Kabir – Orders | Order confirmation, payment details, tracking and delivery updates |
| Diya – Support | Complaints and returns: opens a ticket and hands the chat to you |
| Vihaan – Ads | Cost per sale for each ad and budget advice |
| Tara – Content | Ad copy, reel scripts, creative briefs, broadcast drafts |
| Arjun – Manager | Daily report and the "Needs you" list |

You can rename them, switch them off, and assign tasks from the Command center.

The AI hands a chat to you (and stays quiet) when the customer asks for a person, complains, asks about bulk/dealer pricing, or asks something it cannot answer. Discounts above your limit and "I have paid" claims come to **Approvals**. Replying yourself, from Pilot or from the phone, also pauses the AI on that chat; press "Hand back to AI" to resume.

## Going live on a server

1. Upload the project; point the domain to the `public/` folder; use HTTPS.
2. `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`, `DB_CONNECTION=mysql` with your database details.
3. `composer install --no-dev --optimize-autoloader`, then `php artisan migrate --seed --force` and `php artisan config:cache route:cache view:cache`.
4. Keep the engine running with one of:
   - cron: `* * * * * cd /path/to/pilot && php artisan schedule:run >> /dev/null 2>&1`
   - or supervisor running `php artisan pilot:run`
   Run it from one place only.
5. Gateway on the server: `php artisan pilot:gateway-env > wa-gateway/.env` (with `APP_URL` set to your domain), `cd wa-gateway && npm install --omit=dev`, then keep `node src/index.js` running with pm2 or supervisor. Keep it on 127.0.0.1.
6. Change the starter password.

## Where things are

```
app/Pilot/Engine.php            one "tick" of work for every employee
app/Pilot/Agents/               SalesDesk, Followups, AdsAnalyst, Manager, TaskRunner
app/Pilot/Ai/                   Brain (chooses service), LlmClient (Claude/OpenAI/Gemini), LocalBrain (offline rules)
app/Pilot/WhatsApp/             GatewayClient, Ingestor (webhook), Inbound, Outbox
wa-gateway/                     the WhatsApp gateway (Node.js, Baileys)
app/Http/Controllers/TeamController.php, app/Pilot/Team.php   offices, employees, roles
app/Pilot/Orders.php            order creation, payment, shipping, delivery messages
app/Http/Controllers/           screens
resources/views/                Blade views;  public/assets/pilot.css + pilot.js  theme and behaviour
public/assets/office3d.js       the 3D office (three.js);  office3d.css  its layout
database/migrations/2026_11_16_000001_create_pilot_tables.php
```

## Not built yet

- Payment gateway (Razorpay/Cashfree) and courier (Shiprocket/Delhivery) integrations: payments are UPI link + your confirmation; tracking numbers are typed in.
- Reading Meta ad spend automatically: spend is entered by hand per day.
- Voice notes and images from customers arrive as `[audio]` / `[image]` markers; the AI does not interpret them yet.
- The official WhatsApp Business API as a second channel type.


XXXXXXXXXXXXXXXXXXXXXXXXXXX
