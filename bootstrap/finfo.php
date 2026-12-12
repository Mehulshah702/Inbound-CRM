<?php

/*
 * Stand-in for PHP's "fileinfo" extension, loaded only when it is missing (the PHP bundled with the Windows app
 * has none). Laravel's file storage creates a `finfo` object whenever it opens the disk, so without this every
 * upload — Knowledge files, chat attachments, Data room — failed with "Server Error" on Windows.
 * File types are read from the file's first bytes by App\Support\Mime (the same signatures fileinfo uses).
 */

if (! extension_loaded('fileinfo') && ! class_exists('finfo', false)) {
    foreach (['FILEINFO_NONE' => 0, 'FILEINFO_SYMLINK' => 2, 'FILEINFO_MIME_TYPE' => 16, 'FILEINFO_MIME_ENCODING' => 1024,
        'FILEINFO_MIME' => 1040, 'FILEINFO_DEVICES' => 8, 'FILEINFO_CONTINUE' => 32, 'FILEINFO_PRESERVE_ATIME' => 128,
        'FILEINFO_RAW' => 256, 'FILEINFO_APPLE' => 2048, 'FILEINFO_EXTENSION' => 16777216] as $k => $v) {
        if (! defined($k)) {
            define($k, $v);
        }
    }

    class finfo
    {
        private int $flags;

        public function __construct(int $flags = FILEINFO_NONE, ?string $magic_database = null)
        {
            $this->flags = $flags;
        }

        public function file(string $filename, int $flags = FILEINFO_NONE, $context = null): string|false
        {
            if (! is_file($filename)) {
                return false;
            }
            $type = \App\Support\Mime::sniff($filename) ?? 'application/octet-stream';

            return $this->format($type, $flags ?: $this->flags);
        }

        public function buffer(string $string, int $flags = FILEINFO_NONE, $context = null): string|false
        {
            $tmp = tempnam(sys_get_temp_dir(), 'pfi');
            if ($tmp === false) {
                return false;
            }
            file_put_contents($tmp, substr($string, 0, 65536));
            $type = \App\Support\Mime::sniff($tmp) ?? 'application/octet-stream';
            @unlink($tmp);

            return $this->format($type, $flags ?: $this->flags);
        }

        public function set_flags(int $flags): bool
        {
            $this->flags = $flags;

            return true;
        }

        private function format(string $type, int $flags): string
        {
            $charset = str_starts_with($type, 'text/') ? 'utf-8' : 'binary';
            if (($flags & FILEINFO_MIME) === FILEINFO_MIME) {
                return "$type; charset=$charset";
            }
            if ($flags & FILEINFO_MIME_ENCODING) {
                return $charset;
            }

            return $type;
        }
    }

    if (! function_exists('finfo_open')) {
        function finfo_open(int $flags = FILEINFO_NONE, ?string $magic_database = null): finfo|false
        {
            return new finfo($flags, $magic_database);
        }

        function finfo_file(finfo $finfo, string $filename, int $flags = FILEINFO_NONE, $context = null): string|false
        {
            return $finfo->file($filename, $flags);
        }

        function finfo_buffer(finfo $finfo, string $string, int $flags = FILEINFO_NONE, $context = null): string|false
        {
            return $finfo->buffer($string, $flags);
        }

        function finfo_close(finfo $finfo): bool
        {
            return true;
        }

        function finfo_set_flags(finfo $finfo, int $flags): bool
        {
            return $finfo->set_flags($flags);
        }
    }
    if (! function_exists('mime_content_type')) {
        function mime_content_type($filename): string|false
        {
            return is_string($filename) && is_file($filename) ? (\App\Support\Mime::sniff($filename) ?? 'application/octet-stream') : false;
        }
    }
}
