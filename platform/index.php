<?php

// Reached only when this folder is the address itself and the rules in .htaccess are not there yet, so on the first visit.
require __DIR__.'/bootstrap/preflight.php';

if (trim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') !== '') {
    bingwa_stop('Bingwa Pap needs its own address', [
        'It cannot run in a folder of another site.',
        'In cPanel, open Domains, make an address such as sell.yourdomain.co.ke, and extract the zip in the folder of that address.',
    ]);
}

if (! bingwa_rules(__DIR__, 'root')) {
    bingwa_stop('The address rules are not used', [
        'This server ignores the file .htaccess. Ask your host to switch on mod_rewrite and .htaccess files (AllowOverride All) for this address.',
        'Or, in cPanel, open Domains and set the document root of this address to the folder '.basename(__DIR__).'/public.',
    ]);
}

header('Cache-Control: no-store');
header('Location: ./');
