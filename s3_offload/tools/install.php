<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/include/boot.php';
CheckDBStruct(dirname(__DIR__) . '/dbstruct');

fwrite(STDOUT, "S3 Offload tables are installed.\n");
