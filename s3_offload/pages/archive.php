<?php

require_once dirname(__DIR__) . '/include/bootstrap.php';
$resourcespaceRoot = s3a_resourcespace_root();
require $resourcespaceRoot . '/include/boot.php';
require $resourcespaceRoot . '/include/authenticate.php';
require_once dirname(__DIR__) . '/include/common.php';
require_once dirname(__DIR__) . '/include/requests.php';

if (!s3a_enabled() || !s3a_internal_user()) {
    http_response_code(403);
    exit('S3 offload access is unavailable.');
}

$collection = (int) getval('collection', 0, true);
$resourceRef = (int) getval('resource', 0, true);
$selectionId = $resourceRef > 0 ? -$resourceRef : $collection;
$batch = getval('batch', '');
$action = $_POST['action'] ?? '';
$error = '';
$selection = [];
$items = [];
$request = null;
$requests = [];
$reviewer = s3a_can_review();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!($GLOBALS['CSRF_enabled'] ?? false) || !isValidCSRFToken(
            (string) ($_POST[$GLOBALS['CSRF_token_identifier']] ?? ''),
            $GLOBALS['usersession']
        )) {
            throw new DomainException('Reload the page before submitting this request.');
        }
        if (in_array($action, ['request', 'archive'], true)) {
            if ($action === 'archive' && !$reviewer) {
                throw new DomainException('Offload approval requires a ResourceSpace administrator.');
            }
            $selection = $resourceRef > 0 ? s3a_resource_selection($resourceRef) : s3a_selection($collection);
            $nonce = $_POST['nonce'] ?? '';
            if (!is_string($nonce) || !preg_match('/^[a-f0-9]{32}$/D', $nonce)
                || !hash_equals(s3a_selection_token($selectionId, $selection, $nonce), (string) ($_POST['selection'] ?? ''))) {
                throw new DomainException('The selection or an original changed. Review the refreshed list and submit again.');
            }
            $posted = $_POST['resources'] ?? [];
            if (!is_array($posted) || array_filter($posted, fn ($value) => !is_string($value) || !ctype_digit($value)) !== []) {
                throw new DomainException('The selection could not be read. Reload the page and try again.');
            }
            $selected = array_intersect_key($selection, array_fill_keys(array_map('intval', $posted), true));
            if ($selected === [] || count($selected) !== count($posted)) {
                throw new DomainException('Select at least one photo.');
            }
            $batch = s3a_create_batch($nonce, $resourceRef > 0 ? 0 : $collection, $selected, $action === 'archive');
            $collection = 0;
        } elseif (in_array($action, ['approve', 'reject', 'retry'], true)) {
            if (!$reviewer || !preg_match('/^[a-f0-9]{32}$/D', $batch)) {
                throw new DomainException('This offload action is unavailable.');
            }
            if ($action === 'retry') {
                ps_query("UPDATE s3_offload_item i JOIN s3_offload_batch b ON b.id = i.batch
                    SET i.state = IF(i.state = 'failed', 'queued', i.state), i.failure = NULL
                    WHERE b.id = ? AND b.state = 'approved'
                        AND (i.state = 'failed' OR (i.state = 'verified' AND i.failure = 'cleanup'))",
                    ['s', $batch]);
            } else {
                s3a_review($batch, $action === 'approve');
            }
        } else {
            throw new DomainException('Unknown offload action.');
        }
        // Redirect after posting so refreshing the status never submits again.
        header('Location: ' . s3a_url('archive', ['batch' => $batch, 'saved' => '1']), true, 303);
        exit;
    }
} catch (DomainException $exception) {
    $error = $exception->getMessage();
}

try {
    if ($resourceRef > 0) {
        $selection = s3a_resource_selection($resourceRef);
    } elseif ($collection > 0) {
        $selection = s3a_selection($collection);
    } elseif (preg_match('/^[a-f0-9]{32}$/D', $batch)) {
        $request = s3a_row('SELECT * FROM s3_offload_batch WHERE id = ?', ['s', $batch]);
        if ($request === null || (!$reviewer && (int) $request['requester'] !== (int) $userref)) {
            http_response_code(404);
            throw new DomainException('This offload request is unavailable.');
        }
        $items = s3a_batch_items($batch);
    } else {
        $requests = $reviewer
            ? ps_query("SELECT * FROM s3_offload_batch ORDER BY (state = 'pending') DESC, created_at DESC LIMIT 100")
            : ps_query('SELECT * FROM s3_offload_batch WHERE requester = ? ORDER BY created_at DESC LIMIT 100',
                ['i', $userref]);
    }
} catch (DomainException $exception) {
    $error = $exception->getMessage();
    $request = null;
}

include $resourcespaceRoot . '/include/header.php';
?>
<div class="BasicsBox">
    <h1><?= $collection > 0 || $resourceRef > 0 ? 'Request offload' : 'S3 offload requests' ?></h1>
    <?php if ($collection > 0 || $resourceRef > 0 || $batch !== '') { ?>
        <p><a href="<?= s3a_html(s3a_url()) ?>">S3 offload requests</a></p>
    <?php } ?>
    <?php if ($error !== '') { ?><p role="alert"><?= s3a_html($error) ?></p><?php } ?>
    <?php if (getval('saved', '') === '1' && $request !== null) { ?><p role="status">Request updated.</p><?php } ?>

    <?php if (($collection > 0 || $resourceRef > 0) && $selection !== []) { $nonce = bin2hex(random_bytes(16)); ?>
        <form action="<?= s3a_html(s3a_url('archive', $resourceRef > 0 ? ['resource' => $resourceRef] : ['collection' => $collection])) ?>" method="post" aria-labelledby="ia-review-selection">
            <h2 id="ia-review-selection">Choose originals to offload</h2>
            <?php generateFormToken('s3_offload_selection'); ?>
            <input type="hidden" name="nonce" value="<?= s3a_html($nonce) ?>">
            <input type="hidden" name="selection" value="<?= s3a_html(s3a_selection_token($selectionId, $selection, $nonce)) ?>">
            <fieldset>
                <legend><?= $resourceRef > 0 ? 'Selected resource' : 'Eligible photos in collection ' . $collection ?></legend>
                <?php foreach ($selection as $ref => $snapshot) { ?>
                    <div>
                        <input type="checkbox" id="ia-photo-<?= $ref ?>" name="resources[]" value="<?= $ref ?>" checked>
                        <label for="ia-photo-<?= $ref ?>"><?= s3a_html($snapshot['filename']) ?>
                            (<?= $ref ?>, <?= s3a_html(html_entity_decode(formatfilesize($snapshot['file']['size']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>)</label>
                    </div>
                <?php } ?>
            </fieldset>
            <p>
                <button type="submit" name="action" value="request">Request offload</button>
                <?php if ($reviewer) { ?><button type="submit" name="action" value="archive">Approve and offload selected photos</button><?php } ?>
            </p>
        </form>
    <?php } elseif (($collection > 0 || $resourceRef > 0) && $error === '') { ?>
        <p>No eligible local originals are available for this selection.</p>
    <?php } elseif ($request !== null) { ?>
        <p><?= (int) $request['collection'] > 0 ? 'Collection ' . (int) $request['collection'] : 'Individual resource' ?> · <?= count($items) ?> photos ·
            <?= s3a_html(ucfirst($request['state'])) ?></p>
        <div class="Listview" role="region" tabindex="0" aria-labelledby="ia-batch-caption" style="overflow-x:auto">
            <table class="ListviewStyle">
                <caption id="ia-batch-caption">Originals in this offload request</caption>
                <thead><tr><th scope="col">Resource</th><th scope="col">Original</th><th scope="col">Size</th><th scope="col">Status</th></tr></thead>
                <tbody>
                <?php
                $total = 0;
                $retryable = false;
                foreach ($items as $item) {
                    $resource = get_resource_data((int) $item['resource']);
                    if (!is_array($resource) || !s3a_can_download($resource)) {
                        continue;
                    }
                    $snapshot = json_decode($item['snapshot'], true, flags: JSON_THROW_ON_ERROR);
                    $total += $snapshot['file']['size'];
                    $retryable = $retryable || in_array($item['failure'], ['transfer', 'cleanup'], true);
                    $status = $request['state'] === 'approved' ? match ($item['state']) {
                        'verified' => match ($item['failure']) {
                            'original_changed' => 'Copies verified, local original changed',
                            'cleanup' => 'Copies verified, local cleanup failed',
                            default => 'Copies verified, local cleanup pending'
                        },
                        'changed' => 'Original changed, review required',
                        'archived' => 'Offloaded',
                        'failed' => 'Transfer failed. Check bucket versioning and access, then retry.',
                        default => ucfirst($item['state'])
                    } : ucfirst($request['state']);
                    ?>
                    <tr>
                        <th scope="row"><a href="<?= s3a_html($baseurl . '/pages/view.php?ref=' . $item['resource']) ?>"><?= (int) $item['resource'] ?></a></th>
                        <td><?= s3a_html($snapshot['filename']) ?></td>
                        <td><?= s3a_html(html_entity_decode(formatfilesize($snapshot['file']['size']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?></td>
                        <td><?= s3a_html($status) ?></td>
                    </tr>
                <?php } ?>
                </tbody>
                <tfoot><tr><th scope="row" colspan="2">Total visible</th><td><?= s3a_html(html_entity_decode(formatfilesize($total), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?></td><td></td></tr></tfoot>
            </table>
        </div>
        <?php if ($reviewer && ($request['state'] === 'pending' || $retryable)) { ?>
            <form action="<?= s3a_html(s3a_url('archive', ['batch' => $batch])) ?>" method="post">
                <?php generateFormToken('s3_offload_review'); ?>
                <?php if ($request['state'] === 'pending') { ?>
                    <button type="submit" name="action" value="approve">Approve and offload</button>
                    <button type="submit" name="action" value="reject">Reject request</button>
                <?php } else { ?>
                    <button type="submit" name="action" value="retry">Retry failed transfers</button>
                <?php } ?>
            </form>
        <?php } ?>
    <?php } elseif ($requests !== []) { ?>
        <ul>
            <?php foreach ($requests as $record) { ?>
                <li><a href="<?= s3a_html(s3a_url('archive', ['batch' => $record['id']])) ?>">
                    <?= (int) $record['collection'] > 0 ? 'Collection ' . (int) $record['collection'] : 'Individual resource' ?> · <?= s3a_html($record['created_at']) ?> · <?= s3a_html(ucfirst($record['state'])) ?>
                </a></li>
            <?php } ?>
        </ul>
    <?php } elseif ($error === '') { ?>
        <p>No offload requests yet.</p>
    <?php } ?>
</div>
<?php include $resourcespaceRoot . '/include/footer.php';
