<?php

require_once dirname(__DIR__) . '/include/bootstrap.php';
$resourcespaceRoot = s3a_resourcespace_root();
require $resourcespaceRoot . '/include/boot.php';
require $resourcespaceRoot . '/include/authenticate.php';
require_once dirname(__DIR__) . '/include/common.php';
require_once dirname(__DIR__) . '/include/requests.php';

$ref = (int) getval('resource', 0, true);
$resource = $ref > 0 ? get_resource_data($ref) : null;
if (!s3a_enabled() || !is_array($resource) || !s3a_can_download($resource)) {
    http_response_code(403);
    exit('Original download is unavailable.');
}
$item = s3a_archived($resource);
if ($item === null) {
    if (s3a_s3_record($resource) !== null && s3a_file_identity(s3a_original_path($resource)) !== null) {
        header('Location: ' . $baseurl . '/pages/view.php?ref=' . $ref, true, 303);
        exit;
    }
    http_response_code(404);
    exit('This original has not been offloaded to S3.');
}
$restore = s3a_restore_row($item);
$ready = false;
if ($restore !== null && $restore['state'] === 'ready' && (int) $restore['usable'] === 1) {
    try {
        $ready = s3a_file_identity(s3a_stage_file($restore['generation'])) !== null;
    } catch (RuntimeException $exception) {
        $ready = false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!($GLOBALS['CSRF_enabled'] ?? false) || !isValidCSRFToken(
        (string) ($_POST[$GLOBALS['CSRF_token_identifier']] ?? ''),
        $GLOBALS['usersession']
    )) {
        http_response_code(403);
        exit('Reload the page before submitting this request.');
    }
    if (!$ready) {
        if ($restore !== null && $restore['state'] === 'ready' && (int) $restore['usable'] === 1) {
            // The stage volume can be lost independently of the archive.
            ps_query("UPDATE s3_offload_restore SET state = 'failed'
                WHERE batch = ? AND resource = ? AND requester = ? AND generation = ? AND state = 'ready'",
                ['s', $item['batch'], 'i', $ref, 'i', $userref, 's', $restore['generation']]);
        }
        $duration = $_POST['duration'] ?? '';
        $days = $_POST['days'] ?? '';
        if ($duration === 'never') {
            $durationHours = 0;
        } elseif ($duration === 'limited' && is_string($days) && ctype_digit($days) && (int) $days >= 1 && (int) $days <= 3650) {
            $durationHours = (int) $days * 24;
        } else {
            http_response_code(400);
            exit('Choose a duration between 1 and 3650 days, or never expire.');
        }
        s3a_queue_restore($item, $durationHours);
    }
    header('Location: ' . s3a_url('restore', ['resource' => $ref]), true, 303);
    exit;
}

include $resourcespaceRoot . '/include/header.php';
?>
<div class="BasicsBox">
    <h1>Original stored in S3</h1>
    <p><a href="<?= s3a_html($baseurl . '/pages/view.php?ref=' . $ref) ?>">Back to resource <?= $ref ?></a></p>
    <?php if ($ready) {
        $link = s3a_download_url($resource);
        ?>
        <p role="status"><?= $restore['expires_at'] === null ? 'Your original is ready and will not expire.' : 'Your original is ready. It is available until ' . s3a_html($restore['expires_at']) . ' UTC.' ?></p>
        <p><a href="<?= s3a_html($link) ?>">Download original</a></p>
    <?php } elseif ($restore !== null && in_array($restore['state'], ['queued', 'waiting'], true)) { ?>
        <p role="status"><?= $restore['state'] === 'waiting' ? 'S3 is retrieving this original.' : 'Your request is queued.' ?></p>
        <p><a href="<?= s3a_html(s3a_url('restore', ['resource' => $ref])) ?>">Check restore status</a></p>
    <?php } else { ?>
        <?php if (($restore['state'] ?? '') === 'failed') { ?><p role="alert">The original could not be retrieved. You can retry.</p><?php } ?>
        <form action="<?= s3a_html(s3a_url('restore', ['resource' => $ref])) ?>" method="post">
            <?php generateFormToken('s3_offload_restore'); ?>
            <fieldset><legend>How long should your copy remain available?</legend>
                <label><input type="radio" name="duration" value="limited" checked> For</label>
                <label><input type="number" name="days" value="1" min="1" max="3650"> days after retrieval finishes</label><br>
                <label><input type="radio" name="duration" value="never"> Restore to ResourceSpace (available to everyone with normal access; uses local storage)</label>
            </fieldset>
            <button type="submit">Retrieve original</button>
        </form>
    <?php } ?>
</div>
<?php include $resourcespaceRoot . '/include/footer.php';
