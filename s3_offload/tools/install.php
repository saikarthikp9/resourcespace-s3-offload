<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/include/bootstrap.php';
require s3a_resourcespace_root() . '/include/boot.php';
CheckDBStruct(dirname(__DIR__) . '/dbstruct');

fwrite(STDOUT, "S3 Offload tables are installed.\n");
