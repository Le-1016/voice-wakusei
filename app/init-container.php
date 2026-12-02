<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__.'/bootstrap.php';
require_once __DIR__.'/voice-maintenance-control.php';
require_once __DIR__.'/voice-anti-abuse.php';
require_once __DIR__.'/voice-room-control.php';
require_once __DIR__.'/voice-evidence.php';

vmInit(vmDb());
vrSchema($db);
vaInit($db);
veInit($db);
