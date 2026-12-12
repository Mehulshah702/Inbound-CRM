<?php

namespace App\Pilot\Leads;

/**
 * Reads lead sheets (Excel .xlsx, .csv, .tsv, .txt) into rows, and writes lists back out as Excel or CSV.
 * No extra library: an .xlsx file is a zip of XML files.
 */
class Sheet
{
    public const MAX_ROWS = 5000;

    /**
     * @return array{sheets: array<string, array<int, array<int, string>>>}  Every sheet's rows (first row is usually the header).
     */
    public static function read(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'xls') {
            throw new \RuntimeException('Old Excel files (.xls) cannot be read. In Excel, choose File → Save As → Excel Workbook (.xlsx) or CSV, then upload that.');
        }
        if (in_array($ext, ['csv', 'tsv', 'txt'], true)) {
            return ['sheets' => ['Sheet 1' => self::csv($path)]];
        }
        if ($ext !== 'xlsx') {
            throw new \RuntimeException('Upload an Excel (.xlsx) or CSV file.');
        }

        return ['sheets' => self::xlsx($path)];
    }

    private static function csv(string $path): array
    {
        $raw = (string) file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);                       // Excel's UTF-8 mark
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($raw, "\n") ?: '';
        $sep = collect([',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t"), '|' => substr_count($first, '|')])->sort()->keys()->last() ?: ',';
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false && count($rows) < self::MAX_ROWS) {
            if ($r === [null]) {
                continue;
            }
            $rows[] = array_map(fn ($v) => trim((string) $v), $r);
        }
        fclose($fh);

        return $rows;
    }

    private static function xml(\ZipArchive $zip, string $entry): ?\DOMDocument
    {
        $xml = $zip->getFromName($entry);
        if ($xml === false) {
            return null;
        }
        $dom = new \DOMDocument();
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $dom;
    }

    private static function xlsx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('This file is damaged or is not a real Excel file.');
        }
        try {
            $shared = [];
            if ($ss = self::xml($zip, 'xl/sharedStrings.xml')) {
                foreach ($ss->getElementsByTagName('si') as $si) {
                    $shared[] = $si->textContent;
                }
            }
            // Sheet names and their files, in workbook order.
            $targets = [];
            if ($rels = self::xml($zip, 'xl/_rels/workbook.xml.rels')) {
                foreach ($rels->getElementsByTagName('Relationship') as $r) {
                    $targets[$r->getAttribute('Id')] = ltrim(preg_replace('#^/?xl/#', '', $r->getAttribute('Target')), '/');
                }
            }
            $sheets = [];
            $wb = self::xml($zip, 'xl/workbook.xml');
            $i = 0;
            foreach ($wb ? $wb->getElementsByTagName('sheet') : [] as $sh) {
                $i++;
                $rid = $sh->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                $file = isset($targets[$rid]) ? 'xl/'.$targets[$rid] : "xl/worksheets/sheet{$i}.xml";
                $sheets[$sh->getAttribute('name') ?: "Sheet {$i}"] = $file;
            }
            if (! $sheets) {
                $sheets = ['Sheet 1' => 'xl/worksheets/sheet1.xml'];
            }
            $out = [];
            $left = self::MAX_ROWS;
            foreach ($sheets as $sheetName => $file) {
                $dom = self::xml($zip, $file);
                if (! $dom) {
                    continue;
                }
                $rows = [];
                foreach ($dom->getElementsByTagName('row') as $row) {
                    if ($left-- <= 0) {
                        break;
                    }
                    $cells = [];
                    foreach ($row->getElementsByTagName('c') as $c) {
                        $col = self::colIndex($c->getAttribute('r')) ?? count($cells);
                        $type = $c->getAttribute('t');
                        $v = $c->getElementsByTagName('v')->item(0)?->textContent;
                        if ($type === 's') {
                            $v = $shared[(int) $v] ?? '';
                        } elseif ($type === 'inlineStr') {
                            $v = $c->getElementsByTagName('is')->item(0)?->textContent;
                        } elseif ($v !== null && preg_match('/^-?\d+(\.\d+)?E\+?\d+$/i', $v)) {
                            $v = number_format((float) $v, 0, '', '');          // 9.87654321E9 → 9876543210 (phone numbers)
                        } elseif ($v !== null && preg_match('/^\d+\.0+$/', $v)) {
                            $v = substr($v, 0, strpos($v, '.'));
                        }
                        $cells[$col] = trim((string) $v);
                    }
                    if (! $cells || ! array_filter($cells, fn ($x) => $x !== '')) {
                        continue;
                    }
                    $max = max(array_keys($cells));
                    $line = [];
                    for ($k = 0; $k <= $max; $k++) {
                        $line[] = $cells[$k] ?? '';
                    }
                    $rows[] = $line;
                }
                if ($rows) {
                    $out[$sheetName] = $rows;
                }
            }

            return $out ?: throw new \RuntimeException('No rows found in this Excel file.');
        } finally {
            $zip->close();
        }
    }

    /** "C12" → 2 */
    private static function colIndex(string $ref): ?int
    {
        if (! preg_match('/^([A-Z]+)\d+$/', strtoupper($ref), $m)) {
            return null;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /** A CSV that opens cleanly in Excel and Google Sheets (UTF-8 with BOM). */
    public static function toCsv(array $header, array $rows): string
    {
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $header, ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($fh, array_map(fn ($v) => self::safeCell((string) $v), $r), ',', '"', '');
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return $csv;
    }

    /** A real .xlsx file (one sheet, bold header, phone numbers kept as text). */
    public static function toXlsx(array $header, array $rows, string $sheetName = 'Leads'): string
    {
        $esc = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = function (int $i): string {
            $s = '';
            for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
                $s = chr(65 + ($i - 1) % 26).$s;
            }

            return $s;
        };
        $xmlRows = '';
        foreach (array_merge([$header], $rows) as $ri => $r) {
            $cells = '';
            foreach (array_values($r) as $ci => $v) {
                $cells .= '<c r="'.$col($ci).($ri + 1).'" t="inlineStr"'.($ri === 0 ? ' s="1"' : '').'><is><t xml:space="preserve">'.$esc(self::safeCell((string) $v)).'</t></is></c>';
            }
            $xmlRows .= '<row r="'.($ri + 1).'">'.$cells.'</row>';
        }
        $widths = '';
        foreach ($header as $ci => $h) {
            $widths .= '<col min="'.($ci + 1).'" max="'.($ci + 1).'" width="'.min(48, max(12, mb_strlen((string) $h) + 6)).'" customWidth="1"/>';
        }
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$esc(mb_substr($sheetName, 0, 31)).'" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="1"><fill><patternFill patternType="none"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf fontId="0"/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>'.$widths.'</cols><sheetData>'.$xmlRows.'</sheetData></worksheet>',
        ];
        $tmp = tempnam(sys_get_temp_dir(), 'pilot-xlsx');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($files as $n => $c) {
            $zip->addFromString($n, $c);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /** Cells starting with = + - @ would run as formulas in Excel: keep them as text. */
    private static function safeCell(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', $v) && ! preg_match('/^\+?\d[\d\s]+$/', $v) ? "'".$v : $v;
    }
}
