<?php

namespace App\Support;

use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Works out what kind of file something is (PDF, photo, Word file…).
 *
 * PHP normally does this with its "fileinfo" extension, but the PHP bundled with the Windows app does not
 * include it, and every upload then failed with "Server Error". This class reads the first bytes of the file
 * (its signature), which is what fileinfo does too, for every type Pilot works with. When fileinfo is
 * available it is used as usual.
 */
class Mime implements MimeTypeGuesserInterface
{
    private const EXT = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'mp4' => 'video/mp4', '3gp' => 'video/3gpp', 'webm' => 'video/webm',
        'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'opus' => 'audio/ogg', 'm4a' => 'audio/mp4',
        'wav' => 'audio/wav', 'aac' => 'audio/aac', 'amr' => 'audio/amr',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
        'csv' => 'text/csv', 'txt' => 'text/plain', 'md' => 'text/markdown', 'markdown' => 'text/markdown', 'json' => 'application/json',
        'html' => 'text/html', 'htm' => 'text/html', 'xml' => 'text/xml', 'rtf' => 'application/rtf', 'zip' => 'application/zip',
        'vcf' => 'text/vcard',
    ];

    /** The type of a file on disk; $name (the original file name) helps for text files and when unsure. */
    public static function of(string $path, ?string $name = null): string
    {
        $byName = self::EXT[strtolower(pathinfo((string) ($name ?? $path), PATHINFO_EXTENSION))] ?? null;
        if (function_exists('finfo_open')) {
            $f = @finfo_open(FILEINFO_MIME_TYPE);
            $t = $f ? @finfo_file($f, $path) : false;
            if ($t && $t !== 'application/octet-stream' && ! ($t === 'text/plain' && $byName)) {
                return $t;
            }
        }
        $sniffed = self::sniff($path);
        if ($sniffed === null || $sniffed === 'text/plain' || $sniffed === 'application/zip') {
            return $byName ?? $sniffed ?? 'application/octet-stream';
        }

        return $sniffed;
    }

    public function isGuesserSupported(): bool
    {
        return true;
    }

    public function guessMimeType(string $path): ?string
    {
        return self::sniff($path);
    }

    /** Reads the file's signature. Returns null when it cannot tell. */
    public static function sniff(string $path): ?string
    {
        $h = @fopen($path, 'rb');
        if (! $h) {
            return null;
        }
        $b = (string) fread($h, 4096);
        fclose($h);
        if ($b === '') {
            return 'application/x-empty';
        }
        $at = fn (int $o, string $s) => substr($b, $o, strlen($s)) === $s;

        return match (true) {
            $at(0, '%PDF') => 'application/pdf',
            $at(0, "\x89PNG") => 'image/png',
            $at(0, "\xFF\xD8\xFF") => 'image/jpeg',
            $at(0, 'GIF8') => 'image/gif',
            $at(0, 'RIFF') && $at(8, 'WEBP') => 'image/webp',
            $at(0, 'RIFF') && $at(8, 'WAVE') => 'audio/wav',
            $at(0, 'OggS') => 'audio/ogg',
            $at(0, 'ID3'), $at(0, "\xFF\xFB"), $at(0, "\xFF\xF3"), $at(0, "\xFF\xF2") => 'audio/mpeg',
            $at(0, '#!AMR') => 'audio/amr',
            $at(4, 'ftyp') => match (true) {
                in_array(substr($b, 8, 3), ['M4A', 'M4B'], true) => 'audio/mp4',
                str_starts_with(substr($b, 8, 4), '3gp') => 'video/3gpp',
                substr($b, 8, 2) === 'qt' => 'video/quicktime',
                default => 'video/mp4',
            },
            $at(0, "\x1A\x45\xDF\xA3") => 'video/webm',
            $at(0, "PK\x03\x04") => self::zipKind($path),
            $at(0, "\xD0\xCF\x11\xE0") => 'application/msword',
            $at(0, '{\rtf') => 'application/rtf',
            (bool) preg_match('/^\s*<svg|^\s*<\?xml[^>]*>\s*<svg/i', $b) => 'image/svg+xml',
            (bool) preg_match('/^\s*(<!doctype html|<html)/i', $b) => 'text/html',
            (bool) preg_match('/^\s*<\?xml/i', $b) => 'text/xml',
            ! str_contains($b, "\0") && mb_check_encoding(substr($b, 0, 4000), 'UTF-8') => 'text/plain',
            default => 'application/octet-stream',
        };
    }

    /** Word, Excel and PowerPoint files are zip files inside; look at what they contain. */
    private static function zipKind(string $path): string
    {
        if (! class_exists(\ZipArchive::class)) {
            return 'application/zip';
        }
        $z = new \ZipArchive();
        if ($z->open($path) !== true) {
            return 'application/zip';
        }
        $kind = match (true) {
            $z->locateName('word/document.xml') !== false => self::EXT['docx'],
            $z->locateName('xl/workbook.xml') !== false => self::EXT['xlsx'],
            $z->locateName('ppt/presentation.xml') !== false => self::EXT['pptx'],
            default => 'application/zip',
        };
        $z->close();

        return $kind;
    }
}
