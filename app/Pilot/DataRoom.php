<?php

namespace App\Pilot;

use App\Models\Agent;
use App\Models\Document;
use App\Models\Task;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log as Logger;
use Illuminate\Support\Str;

/**
 * The data room: every result an employee produces is kept here as a document,
 * copied to a folder of your choice (for example your Google Drive folder) and,
 * when Google Drive is connected, uploaded there as a Google Doc.
 */
class DataRoom
{
    public static function store(?Agent $agent, string $title, string $body, string $kind = 'result', ?Task $task = null, array $sources = [], bool $web = false): Document
    {
        $doc = Document::create(['agent_id' => $agent?->id, 'task_id' => $task?->id, 'title' => mb_substr($title, 0, 250), 'kind' => $kind, 'body' => $body, 'sources' => $sources, 'web' => $web]);

        // Always keep a file inside Pilot.
        try {
            $dir = \App\Support\Tenant::files('dataroom');
            @mkdir($dir, 0775, true);
            $path = $dir.'/'.self::fileName($doc, 'md');
            file_put_contents($path, self::markdown($doc));
            $doc->file_path = $path;
        } catch (\Throwable $e) {
            Logger::warning('[Pilot] data room file not written: '.$e->getMessage());
        }

        self::sync($doc);
        $doc->save();

        return $doc;
    }

    /** Copies to the chosen folder and uploads to Google Drive, whichever is set up. */
    public static function sync(Document $doc): void
    {
        $folder = rtrim(trim((string) Settings::get('drive_folder', '')), '/');
        $notes = [];
        $ok = null;
        if ($folder !== '') {
            try {
                if (! is_dir($folder) && ! @mkdir($folder, 0775, true)) {
                    throw new \RuntimeException('The folder does not exist and could not be created.');
                }
                file_put_contents($folder.'/'.self::fileName($doc, 'md'), self::markdown($doc));
                if ($csv = self::csv($doc)) {
                    file_put_contents($folder.'/'.self::fileName($doc, 'csv'), $csv);
                }
                $ok = true;
                $notes[] = $folder.'/'.self::fileName($doc, 'md');
            } catch (\Throwable $e) {
                $ok = false;
                $notes[] = 'Folder: '.$e->getMessage();
            }
        }
        if (GoogleDrive::connected()) {
            try {
                $notes[] = GoogleDrive::upload($doc);
                $ok = $ok !== false;
            } catch (\Throwable $e) {
                $ok = false;
                $notes[] = 'Google Drive: '.mb_substr($e->getMessage(), 0, 160);
                Logger::warning('[Pilot] Google Drive upload failed: '.$e->getMessage());
            }
        }
        $doc->drive_status = $ok === null ? null : ($ok ? 'saved' : 'failed');
        $doc->drive_ref = $notes ? mb_substr(implode(' | ', $notes), 0, 250) : null;
    }

    /**
     * Checks that Pilot can really write to a folder (creating it if needed). Returns the clean path, or throws
     * with a plain explanation. A real test file is written, because macOS privacy rules can block writing
     * even where the folder looks writable.
     */
    public static function checkFolder(string $folder): string
    {
        $folder = rtrim(trim($folder), '/');
        if (str_starts_with($folder, '~')) {
            $folder = (getenv('HOME') ?: getenv('USERPROFILE') ?: '').substr($folder, 1);
        }
        if ($folder === '' || ! str_starts_with($folder, '/') && ! preg_match('#^[A-Za-z]:[\\\\/]#', $folder)) {
            throw new \RuntimeException('Choose a full folder path, for example /Users/you/Pilot Data Room.');
        }
        if (! is_dir($folder) && ! @mkdir($folder, 0775, true)) {
            throw new \RuntimeException('Pilot could not create that folder: '.$folder);
        }
        $test = $folder.'/.pilot-write-test-'.getmypid();
        if (@file_put_contents($test, 'ok') === false) {
            $mac = PHP_OS_FAMILY === 'Darwin';
            throw new \RuntimeException('Pilot is not allowed to write in '.$folder.'.'.($mac
                ? ' macOS protects Desktop, Documents, Downloads and cloud folders. Either choose a folder elsewhere (for example a new folder in your home folder), or allow it: System Settings → Privacy & Security → Full Disk Access → add "php" (Pilot\'s engine).'
                : ''));
        }
        @unlink($test);

        return $folder;
    }

    /** Opens the Mac's own "Choose folder" window on this computer. Returns the chosen path, or null when cancelled. */
    public static function pickFolder(string $prompt = 'Choose the folder where Pilot saves copies'): ?string
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new \RuntimeException('The folder window is available on the Mac. Type the folder path instead.');
        }
        $script = ['activate', 'POSIX path of (choose folder with prompt '.json_encode($prompt).' default location (path to home folder))'];
        $cmd = 'osascript '.implode(' ', array_map(fn ($l) => '-e '.escapeshellarg($l), $script)).' 2>&1';
        $out = [];
        exec($cmd, $out, $code);
        $text = trim(implode("\n", $out));
        if ($code !== 0) {
            if (str_contains($text, '-128') || stripos($text, 'cancel') !== false) {
                return null;
            }
            throw new \RuntimeException('The folder window could not open: '.mb_substr($text, 0, 160));
        }

        return rtrim($text, '/');
    }

    /** Writes any file (an exported sheet, …) into the chosen folder, in a subfolder. Returns the full path. */
    public static function saveFile(string $subfolder, string $name, string $content): string
    {
        $folder = self::checkFolder((string) Settings::get('drive_folder', ''));
        $sub = trim((string) preg_replace('#[^\w .()&-]+#u', '', $subfolder));
        $dir = $sub !== '' ? $folder.'/'.$sub : $folder;
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir.'/'.preg_replace('#[/\\\\:*?"<>|]+#', '-', $name);
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException('Could not write '.$path);
        }

        return $path;
    }

    public static function fileName(Document $doc, string $ext): string
    {
        return $doc->created_at->format('Y-m-d').' '.(Str::slug(mb_substr($doc->title, 0, 60)) ?: 'document').'-'.$doc->id.'.'.$ext;
    }

    /** The document as a Markdown file, with who made it and the sources at the end. */
    public static function markdown(Document $doc): string
    {
        $out = '# '.$doc->title."\n\n".'_'.($doc->agent?->name ?? 'Pilot').' · '.$doc->created_at->format('d M Y, H:i').($doc->web ? ' · live web search' : '')."_\n\n".trim($doc->body)."\n";
        if ($doc->sources) {
            $out .= "\n## Sources\n\n".collect($doc->sources)->map(fn ($s) => '- ['.str_replace(['[', ']'], '', $s['title']).']('.$s['url'].')')->implode("\n")."\n";
        }

        return $out;
    }

    /** The first Markdown table in the document as CSV (opens in Excel or Google Sheets), or null when there is no table. */
    public static function csv(Document $doc): ?string
    {
        $rows = [];
        foreach (preg_split('/\R/', $doc->body) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '|') && substr_count($line, '|') >= 2) {
                if (preg_match('/^\|[\s:\-|]+\|?$/', $line)) {
                    continue; // the |---|---| separator
                }
                $rows[] = array_map(fn ($c) => trim(preg_replace('/\[([^\]]+)\]\(([^)]+)\)/', '$1 ($2)', str_replace('**', '', $c))), explode('|', trim($line, '|')));
            } elseif ($rows) {
                break;
            }
        }
        if (count($rows) < 2) {
            return null;
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF"); // so Excel reads Hindi and Gujarati text correctly
        foreach ($rows as $r) {
            fputcsv($fh, $r);
        }
        rewind($fh);

        return stream_get_contents($fh);
    }

    /** Small, safe Markdown to HTML: headings, bold, links, lists and tables. Everything else is escaped. */
    public static function html(string $md): string
    {
        $inline = function (string $t): string {
            $t = e($t);
            $t = preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $t);
            $t = preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', fn ($m) => '<a href="'.$m[2].'" target="_blank" rel="noopener noreferrer">'.$m[1].'</a>', $t);

            return preg_replace_callback('/(?<![">])(https?:\/\/[^\s<)]+)/', fn ($m) => '<a href="'.$m[1].'" target="_blank" rel="noopener noreferrer">'.$m[1].'</a>', $t);
        };
        $html = '';
        $list = null;
        $table = [];
        $close = function () use (&$html, &$list, &$table, $inline) {
            if ($list) {
                $html .= "</$list>";
                $list = null;
            }
            if ($table) {
                $html .= '<div class="doc-table"><table class="table"><thead><tr>'.implode('', array_map(fn ($c) => '<th>'.$inline($c).'</th>', $table[0])).'</tr></thead><tbody>';
                foreach (array_slice($table, 1) as $r) {
                    $html .= '<tr>'.implode('', array_map(fn ($c) => '<td>'.$inline($c).'</td>', $r)).'</tr>';
                }
                $html .= '</tbody></table></div>';
                $table = [];
            }
        };
        foreach (preg_split('/\R/', $md) as $line) {
            $t = trim($line);
            if (str_starts_with($t, '|') && substr_count($t, '|') >= 2) {
                if ($list) {
                    $close();
                }
                if (! preg_match('/^\|[\s:\-|]+\|?$/', $t)) {
                    $table[] = array_map('trim', explode('|', trim($t, '|')));
                }

                continue;
            }
            if ($table) {
                $close();
            }
            if ($t === '') {
                $close();
            } elseif (preg_match('/^(#{1,4})\s+(.*)$/', $t, $m)) {
                $close();
                $h = min(4, strlen($m[1]) + 1);
                $html .= "<h$h>".$inline($m[2])."</h$h>";
            } elseif (preg_match('/^[-*•]\s+(.*)$/', $t, $m)) {
                if ($list !== 'ul') {
                    $close();
                    $html .= '<ul>';
                    $list = 'ul';
                }
                $html .= '<li>'.$inline($m[1]).'</li>';
            } elseif (preg_match('/^\d+[.)]\s+(.*)$/', $t, $m)) {
                if ($list !== 'ol') {
                    $close();
                    $html .= '<ol>';
                    $list = 'ol';
                }
                $html .= '<li>'.$inline($m[1]).'</li>';
            } else {
                $close();
                $html .= '<p>'.$inline($t).'</p>';
            }
        }
        $close();

        return $html;
    }
}
