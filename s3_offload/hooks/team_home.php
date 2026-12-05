<?php

require_once dirname(__DIR__) . '/include/common.php';

function HookS3_offloadTeam_homeCustomteamfunction(): void
{
    if (s3a_enabled() && s3a_can_review()) {
        echo '<li><a href="' . s3a_html(s3a_url()) . '"><i class="icon-archive" aria-hidden="true"></i><br />S3 offload requests</a></li>';
    }
}
