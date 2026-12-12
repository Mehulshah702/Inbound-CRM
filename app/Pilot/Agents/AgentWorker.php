<?php

namespace App\Pilot\Agents;

use App\Models\Agent;
use App\Models\AgentAction;
use App\Models\Product;
use App\Models\Task;
use App\Pilot\Actions\Actions;
use App\Pilot\Ai\Brain;
use App\Pilot\Ai\LlmClient;
use App\Pilot\Settings;

/**
 * Runs a task the way a real employee would: reads the instruction, uses actions
 * (find and create leads, send WhatsApp messages, research, save documents, hand work on),
 * and ends with a short report of what was done.
 */
class AgentWorker
{
    public function __construct(private LlmClient $llm)
    {
    }

    /** @return array{text:string, sources:array, web:bool, kind:string} */
    public function run(Task $task, string $material = ''): array
    {
        $agent = $task->agent;
        $acts = new Actions($agent, $task, in_array($task->source, ['owner', 'owner_wa'], true) ? 'owner' : 'agent');
        $team = Agent::where('enabled', true)->where('id', '!=', $agent->id)->get()->map(fn ($a) => "- {$a->name}: {$a->title}".($a->isHuman() ? ' (person)' : ' (AI)'))->implode("\n");
        $products = Product::where('is_active', true)->get()->map(fn ($p) => "- {$p->sku}: {$p->name}, ₹".(float) $p->price)->implode("\n");
        $cap = Settings::int('act_send_cap');

        $system = "You are {$agent->name}, {$agent->title} at the business below. You are an AI employee who gets real work done by using your actions (tools), not by describing what could be done.\n"
            .($agent->persona ? "Your job: {$agent->persona}\n" : '')
            ."\n".\App\Pilot\Ai\Style::TEAM."\nWhen you message a customer with send_whatsapp, write it the way a person at the business would: short, warm, in their language, WhatsApp formatting (*bold*), no AI phrases.\n"
            ."\n".Brain::businessBrief(trim($task->title.' '.$task->details.' '.$material))
            ."\n\nPRODUCTS:\n".($products ?: '(none yet)')
            ."\n\nTEAM:\n".($team ?: '(just you)')
            .(($files = \App\Pilot\Knowledge\Knowledge::sendableList()) !== '' ? "\n\nFILES YOU CAN SEND WITH send_file:\n{$files}" : '')
            ."\n\nHOW TO WORK:\n"
            ."- Do the task with your actions. If asked to create leads, create them. If asked to message people, send the messages.\n"
            ."- Check for an existing lead (find_contacts) before creating one.\n"
            ."- Facts about the business (policies, prices, product details, company information) come from search_knowledge. Never guess them.\n"
            ."- Outside information (shops, suppliers, competitors, phone numbers) comes ONLY from web_research. Never invent a name, phone number, address, price or link.\n"
            ."- WhatsApp messages: one person per send_whatsapp call, short and polite, in the person's language, saying who you are and which business on a first message. No spam, no pressure, no false claims.\n"
            ."- Some messages wait for the owner's approval (people who never wrote to us when it was not the owner's own instruction, or more than {$cap} messages in one task). That is normal: carry on with the rest.\n"
            ."- If something is missing (for example no phone number), do what you can and say exactly what is missing.\n"
            ."- Your last message is your chat reply to the owner, like a colleague answering on WhatsApp. Talk like a person, not a report:\n"
            ."  - A chat, a question, \"talk to X\", \"give this to Y\" or a small job: answer in 1 to 3 short sentences. Say what you did or found, in plain words. Example: \"Done, I messaged Ramesh and asked him for his order quantity. I'll tell you when he replies.\"\n"
            ."  - No headings, no bold labels, no \"Summary:\" or \"Next steps:\" sections, no preamble, no repeating the task back.\n"
            ."  - Only when you produced a list (leads, contacts, prices, more than 3 items) add it as a short table or bullet list under one line of summary. A long write-up goes in the Data room with save_to_data_room; in the chat just say it is saved.\n"
            ."  - Anything waiting for approval or not done: one short line saying what and why.\n"
            ."  - Same language and tone the owner used (Hinglish stays Hinglish).";

        $prompt = "TASK FROM ".(in_array($task->source, ['owner', 'owner_wa'], true) ? 'THE OWNER' : 'A COLLEAGUE').": {$task->title}\n".($task->details ? "DETAILS: {$task->details}\n" : '').$material;

        $out = $this->llm->agent($system, $prompt, Actions::definitions(), fn (string $name, array $input) => $acts->run($name, $input));

        $text = trim($out['text']);
        $done = AgentAction::where('task_id', $task->id)->get();
        if ($text === '') {
            $text = $done->isEmpty() ? 'Nothing was done.' : "Done.\n\n".$done->map(fn ($a) => '- '.$a->result)->implode("\n");
        }

        return ['text' => $text, 'sources' => array_values($acts->sources), 'web' => $acts->web, 'kind' => $acts->web ? 'research' : 'result'];
    }
}
