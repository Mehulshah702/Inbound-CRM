<?php

namespace App\Pilot\Knowledge;

/**
 * Turns files and web pages into plain text for the knowledge base.
 * Reads: PDF, Word (.docx), Excel (.xlsx), PowerPoint (.pptx), CSV, text/Markdown, JSON, HTML.
 * Images are kept as sendable files but not read (no OCR).
 */
class Extractor
{
    public const READABLE = ['pdf', 'docx', 'xlsx', 'pptx', 'csv', 'txt', 'md', 'markdown', 'json', 'html', 'htm', 'xml', 'rtf'];

    public const IMAGES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public const MEDIA = ['mp4', 'mp3', 'ogg', 'm4a'];

    /** @return array{text:string, pages:int} */
    public static function file(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match ($ext) {
            'pdf' => self::pdf($path),
            'docx' => ['text' => self::docx($path), 'pages' => 0],
            'xlsx' => ['text' => self::xlsx($path), 'pages' => 0],
            'pptx' => self::pptx($path),
            'csv' => ['text' => self::csv($path), 'pages' => 0],
            'html', 'htm' => ['text' => self::htmlToText((string) file_get_contents($path))['text'], 'pages' => 1],
            'rtf' => ['text' => self::rtf((string) file_get_contents($path)), 'pages' => 0],
            'txt', 'md', 'markdown', 'json', 'xml' => ['text' => self::clean((string) file_get_contents($path)), 'pages' => 0],
            'doc', 'xls', 'ppt' => throw new \RuntimeException("Old .{$ext} files cannot be read. Save it as .{$ext}x or PDF and upload again."),
            default => throw new \RuntimeException("This kind of file (.{$ext}) cannot be read."),
        };
    }

    public static function pdf(string $path): array
    {
        // First choice: PDF.js (Mozilla's reader) on Pilot's own Node.js. It reads PDFs that are protected against
        // copying or printing, repairs many damaged files and handles more fonts. The PHP reader below is the backup.
        $js = self::pdfjs($path);
        if ($js === null) {
            return self::pdfPhp($path);
        }
        // Hindi, Gujarati and other Indian scripts: the PHP reader puts the letters together correctly more often
        // (PDF.js can mix up joined letters), so for such documents use its text when it works.
        if (self::indicShare($js['text']) > 0.15) {
            try {
                $php = self::pdfPhp($path);
                if (self::indicShare($php['text']) > 0.1) {
                    return $php;
                }
            } catch (\Throwable $e) {
                // keep the PDF.js text
            }
        }

        return $js;
    }

    /** Share of letters that are in Indian scripts (Devanagari to Malayalam). */
    private static function indicShare(string $text): float
    {
        $letters = preg_match_all('/\pL/u', $text);
        if (! $letters) {
            return 0.0;
        }

        return preg_match_all('/[\x{0900}-\x{0D7F}]/u', $text) / $letters;
    }

    /** @return array{text:string, pages:int}|null  null when PDF.js is not available or could not read the file. */
    private static function pdfjs(string $path): ?array
    {
        $script = base_path('tools/pdftext/pdftext.mjs');
        $node = is_file($script) ? \App\Pilot\WhatsApp\GatewayManager::find('node') : null;
        if (! $node) {
            return null;
        }
        $result = tempnam(storage_path('app'), 'pdftext');
        try {
            // The result goes to a file, not the console: more reliable on Windows.
            $p = new \Symfony\Component\Process\Process([$node, $script, $path, $result], base_path('tools/pdftext'));
            $p->setTimeout(240);
            $p->run();
            $raw = (string) @file_get_contents($result);
            @unlink($result);
        } catch (\Throwable $e) {
            @unlink($result);
            \Illuminate\Support\Facades\Log::info('[Pilot] PDF.js could not run, using the PHP reader: '.$e->getMessage());

            return null;
        }
        $at = strpos($raw, '@@PILOT@@');
        $j = $at === false ? null : json_decode(substr($raw, $at + 9), true);
        if (! is_array($j)) {
            return null;
        }
        if (isset($j['error'])) {
            if (($j['code'] ?? '') === 'password') {
                throw new \RuntimeException('This PDF needs a password to open. Open it, print it to a new PDF ("Microsoft Print to PDF"), and upload that copy.');
            }

            return null; // let the PHP reader try; it gives its own clear message
        }
        $out = [];
        foreach ((array) ($j['pages'] ?? []) as $i => $t) {
            $t = self::clean((string) $t);
            if ($t !== '') {
                $out[] = '## Page '.($i + 1)."\n".$t;
            }
        }
        if (! $out) {
            throw new \RuntimeException('No text found in this PDF. It may be a scanned image: upload a PDF with selectable text, or type the key points as a note.');
        }

        return ['text' => implode("\n\n", $out), 'pages' => (int) ($j['count'] ?? count($j['pages']))];
    }

    private static function pdfPhp(string $path): array
    {
        require_once base_path('lib/pdfparser/autoload.php');
        $config = new \Smalot\PdfParser\Config();
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(64 * 1024 * 1024);
        // Many everyday PDFs (brochures, invoices, forms) are "protected" only against editing or printing; their
        // text is not locked, so read them anyway. Truly password-locked files give no text and get a clear message.
        $config->setIgnoreEncryption(true);
        @ini_set('memory_limit', '1024M'); // big brochures need room; this applies only while reading
        @set_time_limit(300);
        try {
            $doc = (new \Smalot\PdfParser\Parser([], $config))->parseFile($path);
        } catch (\Throwable $e) {
            $m = strtolower($e->getMessage());
            throw new \RuntimeException(match (true) {
                str_contains($m, 'secured') || str_contains($m, 'encrypt') || str_contains($m, 'password') => 'This PDF is locked with a password. Open it, print it to a new PDF ("Microsoft Print to PDF"), and upload that copy.',
                str_contains($m, 'xref') || str_contains($m, 'corrupt') || str_contains($m, 'invalid') || str_contains($m, 'trailer') => 'This PDF looks damaged. Open it and save or print it to a new PDF, then upload that copy.',
                default => 'Could not read this PDF ('.mb_substr($e->getMessage(), 0, 120).'). Print it to a new PDF ("Microsoft Print to PDF") and upload that copy.',
            }, 0, $e);
        }
        $out = [];
        foreach ($doc->getPages() as $i => $page) {
            $t = self::clean($page->getText());
            if ($t !== '') {
                $out[] = '## Page '.($i + 1)."\n".$t;
            }
        }
        $text = implode("\n\n", $out);
        if (trim(preg_replace('/## Page \d+/', '', $text)) === '') {
            throw new \RuntimeException('No text found in this PDF. It may be a scanned image or password-locked: upload a PDF with selectable text, or type the key points as a note.');
        }

        return ['text' => $text, 'pages' => count($doc->getPages())];
    }

    private static function zipXml(string $path, string $entry): ?\DOMDocument
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('The file is damaged or not a real Office file.');
        }
        $xml = $zip->getFromName($entry);
        $zip->close();
        if ($xml === false) {
            return null;
        }
        $dom = new \DOMDocument();
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $dom;
    }

    public static function docx(string $path): string
    {
        $dom = self::zipXml($path, 'word/document.xml') ?? throw new \RuntimeException('No document text found in this Word file.');
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $lines = [];
        $body = $xp->query('//w:body')->item(0);
        foreach ($body?->childNodes ?? [] as $node) {
            if ($node->localName === 'p') {
                $lines[] = self::docxParagraph($xp, $node);
            } elseif ($node->localName === 'tbl') {
                foreach ($xp->query('.//w:tr', $node) as $tr) {
                    $cells = [];
                    foreach ($xp->query('./w:tc', $tr) as $tc) {
                        $parts = [];
                        foreach ($xp->query('.//w:p', $tc) as $p) {
                            $parts[] = self::docxParagraph($xp, $p);
                        }
                        $cells[] = trim(implode(' ', $parts));
                    }
                    $lines[] = implode(' | ', $cells);
                }
                $lines[] = '';
            }
        }

        return self::clean(implode("\n", $lines));
    }

    private static function docxParagraph(\DOMXPath $xp, \DOMNode $p): string
    {
        $text = '';
        foreach ($xp->query('.//w:t|.//w:tab|.//w:br', $p) as $n) {
            $text .= match ($n->localName) { 't' => $n->textContent, 'tab' => "\t", default => "\n" };
        }
        $style = $xp->query('./w:pPr/w:pStyle/@w:val', $p)->item(0)?->nodeValue ?? '';
        if ($text !== '' && preg_match('/^(Heading|Title)/i', $style)) {
            $text = '## '.$text;
        } elseif ($text !== '' && $xp->query('./w:pPr/w:numPr', $p)->length) {
            $text = '- '.$text;
        }

        return $text;
    }

    public static function xlsx(string $path): string
    {
        $shared = [];
        if ($ss = self::zipXml($path, 'xl/sharedStrings.xml')) {
            foreach ($ss->getElementsByTagName('si') as $si) {
                $shared[] = $si->textContent;
            }
        }
        $names = [];
        if ($wb = self::zipXml($path, 'xl/workbook.xml')) {
            foreach ($wb->getElementsByTagName('sheet') as $i => $sh) {
                $names[$i + 1] = $sh->getAttribute('name');
            }
        }
        $out = [];
        $rowsLeft = 5000;
        for ($n = 1; $n <= 50 && $rowsLeft > 0; $n++) {
            $sheet = self::zipXml($path, "xl/worksheets/sheet{$n}.xml");
            if (! $sheet) {
                break;
            }
            $out[] = '## Sheet: '.($names[$n] ?? "Sheet {$n}");
            foreach ($sheet->getElementsByTagName('row') as $row) {
                if ($rowsLeft-- <= 0) {
                    break;
                }
                $cells = [];
                foreach ($row->getElementsByTagName('c') as $c) {
                    $v = $c->getElementsByTagName('v')->item(0)?->textContent;
                    $type = $c->getAttribute('t');
                    if ($type === 's') {
                        $v = $shared[(int) $v] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $v = $c->getElementsByTagName('is')->item(0)?->textContent;
                    }
                    $cells[] = trim((string) $v);
                }
                if (array_filter($cells, fn ($x) => $x !== '')) {
                    $out[] = implode(' | ', $cells);
                }
            }
            $out[] = '';
        }

        return self::clean(implode("\n", $out));
    }

    public static function pptx(string $path): array
    {
        $out = [];
        $count = 0;
        for ($n = 1; $n <= 300; $n++) {
            $slide = self::zipXml($path, "ppt/slides/slide{$n}.xml");
            if (! $slide) {
                break;
            }
            $count++;
            $lines = [];
            foreach ($slide->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'p') as $p) {
                $t = trim($p->textContent);
                if ($t !== '') {
                    $lines[] = $t;
                }
            }
            if ($lines) {
                $out[] = "## Slide {$n}\n".implode("\n", $lines);
            }
        }

        return ['text' => self::clean(implode("\n\n", $out)), 'pages' => $count];
    }

    public static function csv(string $path): string
    {
        $out = [];
        if (($h = fopen($path, 'r')) !== false) {
            $n = 0;
            while (($row = fgetcsv($h, 0, ',', '"', '\\')) !== false && $n++ < 5000) {
                $out[] = implode(' | ', array_map('trim', $row));
            }
            fclose($h);
        }

        return self::clean(implode("\n", $out));
    }

    /** Rows of a CSV with "question" and "answer" columns (for importing Q&A). */
    public static function qaRows(string $path): array
    {
        $rows = [];
        if (($h = fopen($path, 'r')) === false) {
            return [];
        }
        $head = array_map(fn ($x) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $x))), fgetcsv($h, 0, ',', '"', '\\') ?: []);
        $q = array_search('question', $head, true);
        $a = array_search('answer', $head, true);
        $c = array_search('category', $head, true);
        $k = array_search('keywords', $head, true);
        if ($q === false || $a === false) {
            fclose($h);

            return [];
        }
        while (($r = fgetcsv($h, 0, ',', '"', '\\')) !== false && count($rows) < 2000) {
            if (trim($r[$q] ?? '') !== '' && trim($r[$a] ?? '') !== '') {
                $rows[] = ['question' => trim($r[$q]), 'answer' => trim($r[$a]), 'category' => $c !== false ? strtolower(trim($r[$c] ?? '')) : '', 'keywords' => $k !== false ? trim($r[$k] ?? '') : ''];
            }
        }
        fclose($h);

        return $rows;
    }

    public static function rtf(string $rtf): string
    {
        $t = preg_replace('/\\\\par[d]?/', "\n", $rtf);
        $t = preg_replace('/\{\\\\\*[^{}]*\}|\\\\[a-z]+-?\d* ?|[{}]/i', '', $t);

        return self::clean($t);
    }

    /**
     * Readable text of an HTML page: headings kept as "## ", list items as "- ", table rows as "a | b".
     *
     * @return array{text:string, title:string, links:string[]}
     */
    public static function htmlToText(string $html, string $baseUrl = ''): array
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xp = new \DOMXPath($dom);
        $title = trim($xp->query('//title')->item(0)?->textContent ?? '') ?: trim($xp->query('//h1')->item(0)?->textContent ?? '');
        $desc = trim($xp->query('//meta[@name="description"]/@content')->item(0)?->nodeValue ?? '');

        $links = [];
        foreach ($xp->query('//a[@href]') as $a) {
            $links[] = $a->getAttribute('href');
        }
        foreach ($xp->query('//script|//style|//noscript|//svg|//iframe|//template|//form|//nav|//*[@aria-hidden="true"]|//*[contains(@class,"cookie")]') as $n) {
            $n->parentNode?->removeChild($n);
        }
        $root = $xp->query('//main')->item(0) ?? $xp->query('//article')->item(0) ?? $xp->query('//body')->item(0) ?? $dom->documentElement;
        $buf = '';
        self::walk($root, $buf);
        $footer = '';
        if ($root && $root->nodeName !== 'body' && ($f = $xp->query('//footer')->item(0))) {
            self::walk($f, $footer);   // contact details often live in the footer
        }
        $text = self::clean(($desc !== '' ? $desc."\n\n" : '').$buf.($footer !== '' ? "\n\n".$footer : ''));

        return ['text' => $text, 'title' => self::clean($title), 'links' => $links];
    }

    private static function walk(?\DOMNode $node, string &$buf): void
    {
        if (! $node) {
            return;
        }
        foreach ($node->childNodes as $c) {
            if ($c instanceof \DOMText) {
                $buf .= preg_replace('/\s+/u', ' ', $c->textContent);

                continue;
            }
            if (! $c instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($c->tagName);
            if (in_array($tag, ['h1', 'h2', 'h3', 'h4'], true)) {
                $buf .= "\n\n## ".trim(preg_replace('/\s+/u', ' ', $c->textContent))."\n";

                continue;
            }
            if ($tag === 'tr') {
                $cells = [];
                foreach ($c->childNodes as $td) {
                    if ($td instanceof \DOMElement) {
                        $cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
                    }
                }
                $buf .= "\n".implode(' | ', $cells);

                continue;
            }
            if ($tag === 'br') {
                $buf .= "\n";

                continue;
            }
            if ($tag === 'img' && trim($c->getAttribute('alt')) !== '') {
                $buf .= ' ['.trim($c->getAttribute('alt')).'] ';

                continue;
            }
            $block = in_array($tag, ['p', 'div', 'section', 'article', 'header', 'footer', 'ul', 'ol', 'table', 'blockquote', 'pre', 'address', 'dl', 'dt', 'dd', 'figure', 'aside', 'main'], true);
            if ($tag === 'li') {
                $buf .= "\n- ";
            } elseif ($block) {
                $buf .= "\n";
            }
            self::walk($c, $buf);
            if ($block) {
                $buf .= "\n";
            }
        }
    }

    /** Valid UTF-8, no control characters, tidy spacing. */
    public static function clean(string $t): string
    {
        if (! mb_check_encoding($t, 'UTF-8')) {
            $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
        }
        $t = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $t);
        $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $t) ?? '';
        $t = preg_replace('/[ \t]+/u', ' ', $t) ?? '';
        $t = preg_replace('/ *\n */u', "\n", $t) ?? '';
        $t = preg_replace("/\n{3,}/u", "\n\n", $t) ?? '';

        return trim($t);
    }
}
