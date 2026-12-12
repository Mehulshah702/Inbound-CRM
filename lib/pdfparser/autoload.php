<?php
// smalot/pdfparser v2.12.0 (LGPL-3.0, https://github.com/smalot/pdfparser), bundled for reading PDF files in Knowledge.
spl_autoload_register(function (string $class) {
    if (str_starts_with($class, 'Smalot\\PdfParser\\')) {
        $file = __DIR__.'/Smalot/PdfParser/'.str_replace('\\', '/', substr($class, 17)).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
