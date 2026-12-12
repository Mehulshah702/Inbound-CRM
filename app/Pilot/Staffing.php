<?php

namespace App\Pilot;

use App\Models\Agent;
use App\Models\Department;

/**
 * Fills the office: every office gets the AI employees its name calls for (Purchase → a purchase officer,
 * Production → a production planner…), and every automatic job nobody holds gets someone.
 * New employees without an automatic job only work on tasks you give them, so they cost nothing until used.
 */
class Staffing
{
    /** Office name pattern → roles: [title, job key or custom key, persona]. */
    private const ROLES = [
        'sales|selling|business dev' => [
            ['Sales Executive', 'sales', 'Answers new enquiries on WhatsApp, shares prices and closes orders.'],
            ['Follow-up Specialist', 'followup', 'Follows up leads who went quiet, politely, and runs broadcasts.'],
            ['Lead Researcher', 'leadgen', 'Finds new dealers and shops on the lead map and the web, checks their WhatsApp and prepares intro lists.'],
        ],
        'purchase|procure|buying|sourcing|vendor' => [
            ['Purchase Officer', 'purchase', 'Collects quotes from suppliers, compares prices and delivery, drafts purchase orders and tracks pending supplies.'],
            ['Inventory Controller', 'inventory', 'Watches stock levels, warns before items run out and suggests what to reorder and how much.'],
        ],
        'production|factory|manufactur|plant|workshop' => [
            ['Production Planner', 'production', 'Turns confirmed orders into a daily production plan, tracks batches and flags delays.'],
            ['Quality Inspector', 'quality', 'Keeps the quality checklist, records batch checks and follows up on complaints about product quality.'],
        ],
        'account|finance|billing' => [
            ['Collections Assistant', 'collections', 'Reminds customers about due payments, matches payments to bills and prepares the daily money summary.'],
        ],
        'order|dispatch|logistic|delivery|shipping|warehouse' => [
            ['Order & Delivery Coordinator', 'orders', 'Confirms orders, sends payment details, books dispatch and shares tracking.'],
        ],
        'support|service|care|help' => [
            ['Customer Support', 'support', 'Handles complaints, returns and questions after the sale, kindly and quickly.'],
        ],
        'growth|marketing|ads|brand|digital' => [
            ['Ads Analyst', 'ads', 'Reads ad results, finds wasted spend and suggests what to change.'],
            ['Content Creator', 'content', 'Writes ad copy, posts, reel scripts and broadcast messages.'],
        ],
        'hr|human resource|people|admin' => [
            ['HR & Admin Assistant', 'hr', 'Keeps staff attendance and leave records, drafts offer letters and office notices.'],
        ],
        'manage|operation' => [
            ['Office Manager', 'manager', 'Writes the daily report, runs the morning standup and takes general instructions.'],
        ],
        'reception|front desk|lobby' => [
            ['Receptionist', 'reception', 'Welcomes every new enquiry and hands it to the right person.'],
        ],
    ];

    private const NAMES = ['Riya', 'Kavya', 'Ishaan', 'Rohan', 'Nisha', 'Aditya', 'Pooja', 'Karan', 'Sneha', 'Vivek', 'Ananya', 'Harsh', 'Priya', 'Dev', 'Isha', 'Yash', 'Neel', 'Tanvi', 'Om', 'Mitali', 'Jay', 'Krupa', 'Parth', 'Hetal'];

    private const COLORS = ['#7BE0A4', '#54C8FF', '#F2B36B', '#E58BB5', '#B79CF5', '#6BC5F2', '#F28B82', '#9AD98C', '#FFC46B', '#8AB4F8'];

    /** Who would join, and where: [{name, title, key, department_id, office, persona, job}] */
    public static function plan(): array
    {
        $agents = Agent::all();
        $used = array_flip(array_map('mb_strtolower', $agents->pluck('name')->all()));
        $keys = array_flip($agents->pluck('key')->all());
        $out = [];
        $pick = function () use (&$used) {
            foreach (self::NAMES as $n) {
                if (! isset($used[mb_strtolower($n)])) {
                    $used[mb_strtolower($n)] = true;

                    return $n;
                }
            }

            return 'Asha '.count($used);
        };
        foreach (Department::orderBy('sort')->get() as $d) {
            if ($d->kind === 'director') {
                continue;
            }
            $here = $agents->where('department_id', $d->id);
            $roles = null;
            foreach (self::ROLES as $re => $list) {
                if (preg_match('/'.$re.'/iu', $d->name)) {
                    $roles = $list;
                    break;
                }
            }
            $roles ??= [[$d->name.' Assistant', 'dept-'.$d->id, 'Helps the '.$d->name.' team with its daily work: keeps lists, drafts messages and reports, and follows up on open items.']];
            $aiHere = $here->where('type', 'ai')->count();
            foreach ($roles as [$title, $key, $persona]) {
                if ($aiHere >= 3) {
                    break; // a room holds a few AI employees, not a crowd
                }
                $titleTaken = $here->contains(fn ($a) => similar_text(mb_strtolower($a->title), mb_strtolower($title)) >= max(6, (int) (mb_strlen($title) * 0.6)));
                if ($titleTaken || isset($keys[$key])) {
                    continue; // someone already does this job (here or in another office)
                }
                $out[] = ['name' => $pick(), 'title' => $title, 'key' => $key, 'department_id' => $d->id, 'office' => $d->name, 'persona' => $persona, 'job' => isset(Team::JOBS[$key])];
                $keys[$key] = true;
                $aiHere++;
            }
        }
        // Automatic jobs nobody holds: give them to the office that fits best (or the first team office).
        foreach (Team::JOBS as $job => $label) {
            if (isset($keys[$job])) {
                continue;
            }
            $role = collect(self::ROLES)->flatten(1)->first(fn ($r) => $r[1] === $job);
            if (! $role) {
                continue;
            }
            $dept = Department::where('kind', '!=', 'director')->orderBy('sort')->get()->first(function ($d) use ($job) {
                foreach (self::ROLES as $re => $list) {
                    if (preg_match('/'.$re.'/iu', $d->name) && collect($list)->contains(fn ($r) => $r[1] === $job)) {
                        return true;
                    }
                }

                return false;
            }) ?? Department::where('kind', '!=', 'director')->orderBy('sort')->first();
            if (! $dept || $job === 'reception') {
                continue; // the receptionist sits at the front desk only when you turn reception on
            }
            $out[] = ['name' => $pick(), 'title' => $role[0], 'key' => $job, 'department_id' => $dept->id, 'office' => $dept->name, 'persona' => $role[2], 'job' => true];
            $keys[$job] = true;
        }

        return $out;
    }

    /** Creates the planned employees (all, or only the keys given). Returns who joined. */
    public static function hire(?array $only = null): array
    {
        $joined = [];
        foreach (self::plan() as $i => $p) {
            if ($only !== null && ! in_array($p['key'], $only, true)) {
                continue;
            }
            $a = Agent::create([
                'key' => $p['key'], 'type' => 'ai', 'name' => $p['name'], 'title' => $p['title'], 'persona' => $p['persona'],
                'department_id' => $p['department_id'], 'color' => self::COLORS[(crc32($p['name']) % count(self::COLORS))], 'look' => crc32($p['title']) % 12,
                'enabled' => true, 'status_text' => 'Just joined: setting up the desk',
            ]);
            Log::add($a, 'joined', 'Joined '.$p['office'].' as '.$p['title']);
            $joined[] = $p;
        }
        Team::flush();

        return $joined;
    }
}
