# S3 Offload for ResourceSpace

**Beta:** A standalone plugin for deliberately offloading selected ResourceSpace originals to Amazon S3.

## How it works

- In a collection's Actions menu, choose **Move originals to S3**, review the eligible photos, and select the originals to offload. Staff can see their requests from the same page.
- On an eligible individual resource page, choose **Move original to S3** to review and request offload for that original. Collection-based path formats use the `collection` folder for individual requests.
- Users with the ResourceSpace **i** permission can use **Admin → S3 offload requests** to approve or reject a fixed batch. An offload reviewer can also approve a new selection directly from the collection.
- The scheduled worker uploads each original in S3 Standard to one S3 bucket and optionally a second distinct bucket. It confirms each version ID, reads each copy to compare SHA-256 against the source, checks Object Lock retention on the optional backup, and saves a per-original recovery receipt in the ResourceSpace database. Only then can it release the active original. A changed original requires fresh review. Transfer errors remain visible and can be retried.
- Search, metadata, previews, and alternative files continue to use the same ResourceSpace resource. The plugin records physical offload status separately from ResourceSpace workflow status. This release handles local primary originals of active resources with previews. StaticSync originals and alternative files stay in their existing storage.
- Eligible users can request an original from its resource page. They choose how long their private staged copy remains available, or select **Restore to ResourceSpace** to return a shared original to the filestore; the duration starts when retrieval finishes. The ordinary ResourceSpace download endpoint applies download permissions, terms and usage settings. The worker tries the independent backup if an immediate download from the primary fails. If a version is in Glacier Flexible Retrieval or Deep Archive, it first requests an S3 restore. Timed retrievals remain in private staging; permanent restores return the verified original to the active filestore.

## Compatibility

The plugin targets ResourceSpace 11 and was integration tested with ResourceSpace 11.0 revision 30253 on PHP 8.3. Other ResourceSpace 11 revisions and major versions have not been verified. The latest version still needs a live end-to-end S3 offload and restore pilot.

## Before you start

Offloading removes the local primary original after the configured S3 copies have been verified and the database receipt has been saved. A single-bucket configuration leaves only one S3 copy. Keep independent, tested backups and run the pilot below with disposable resources before using real originals. This beta has not yet completed a live end-to-end pilot of the latest version.

You need ResourceSpace 11 (tested with 11.0 revision 30253), PHP 8.3 with cURL and XML, Composer 2 to build the package, a working ResourceSpace scheduled CLI cron, and a private versioned S3 general-purpose bucket. A second distinct versioned bucket with Object Lock and default retention is optional. The plugin does not offload alternative files or StaticSync originals.

## Install the plugin

Use the release package or build the plugin from source using the instructions below. Source archives do not include the AWS SDK dependencies.

**Existing S3 Archival installations:** this is a breaking rename, not an automatic upgrade. Stop the old worker and back up the database and S3 receipts before migrating the three `s3_archival_*` tables to `s3_offload_*`. Manually transfer settings to the new plugin and re-enter credentials; the encryption context changed. Update any custom configuration paths and stage directory settings. Preserve existing S3 objects and receipts, and verify retrieval on a test copy before retiring the old installation. Do not run both plugins together.

1. Upload the release archive to a private directory outside all web-accessible directories using your server's File Manager. Extract it there, or run `tar -xzf s3-offload-VERSION.tar.gz`. It contains `s3_offload/`, `s3_offload_runtime/`, the README, and the license. Do not extract the runtime into the web root, even temporarily.
2. Choose a plugin layout:
   - **Direct:** Move `s3_offload/` into the ResourceSpace `plugins/` directory.
   - **Relocated:** Keep `s3_offload/` in a private directory and create a symbolic link named `plugins/s3_offload` pointing to it. In the actual plugin directory, create `bootstrap.local.php` containing `<?php return '/absolute/path/to/resourcespace';` with the absolute ResourceSpace root. The web server must allow the link; the web server and scheduled CLI user must be able to read the plugin and this configuration file. Keep this file when upgrading.
3. Place `s3_offload_runtime/` alongside the ResourceSpace root, outside all web-accessible directories. For example, with ResourceSpace at `/srv/resourcespace`, the default SDK location is `/srv/s3_offload_runtime/vendor/autoload.php`. If that directory is web-accessible, place the runtime elsewhere and use the SDK override below. The web server and scheduled worker must be able to read it.
4. Sign in as a ResourceSpace system administrator, open **Admin → System → Plugins**, activate **S3 Offload**, and open **Options**. The first visit creates any missing offload tables; existing offload records and indexes are preserved. For deployment automation, an administrator can run `php plugins/s3_offload/tools/install.php` from the ResourceSpace root.
5. Configure the plugin using the steps below, then test with disposable resources before offloading real originals.

When upgrading an existing S3 Offload installation, open **Options** as a system administrator (or run the installation tool) before resuming the worker. This applies the retrieval-duration and history schema changes. Earlier request history that was overwritten before the upgrade cannot be recovered.

If the SDK must live in a different private directory, set `$s3_offload_autoload` in ResourceSpace's configuration to the full path of its `vendor/autoload.php`. The plugin rejects an SDK path inside the ResourceSpace web root.

## Configure S3 Offload

1. Create a private general-purpose S3 bucket and enable versioning. In the plugin's **Options**, enter its bucket name and AWS region; optionally enter a prefix such as `photos/offload`.
2. Optionally enable a second copy and enter a different bucket and its region. Enable versioning, S3 Object Lock, and default retention on that bucket before uploading. Without a second copy, only one S3 copy remains when the local original is removed.
3. Enter an AWS access key ID and secret, or leave the credential fields blank to use the server's AWS SDK credential chain. Saved credentials are encrypted in the database, but the settings page displays them as ordinary text to system administrators. Scope permissions as described in [S3 setup and pilot](#s3-setup-and-pilot).
4. Choose an offload path format. The format, request date and collection name are captured for each new request. Existing requests retain their original naming and recorded objects remain restorable. On collision, the worker adds a suffix and records the selected path before transfer.
5. Select **Test connection**. This checks bucket reachability only; it does not verify versioning, write permissions, or Object Lock. Confirm those separately, then select **Enable S3 offload** and save.
6. Configure the ResourceSpace scheduler to run its standard CLI cron regularly. Run a single worker against a shared staging path and allow enough time for multipart uploads and verification of large files across all enabled buckets.

The worker stages requested originals in a private system temporary directory by default. For a larger restore volume, set `$s3_offload_stage_dir` in ResourceSpace's configuration to a private directory outside the web root and filestore.

## Build the package from source

To create a distributable archive, use PHP 8.3+, Composer 2, and PHP cURL and XML support. From the repository root, run:

```sh
./package.sh
```

The script installs the locked dependencies, runs the offload tests, and writes `dist/s3-offload-VERSION.tar.gz`, using the version in the plugin manifest. Transfer that archive to the ResourceSpace server and follow [Install the plugin](#install-the-plugin). Package and test on the intended platform before relying on a release.

## Publish a release

From the repository's default branch, open **Actions → Release S3 Offload → Run workflow** and choose a patch, minor, or major increment. The workflow updates the plugin manifest version, installs the locked dependencies, runs the tests, and publishes the archive on a GitHub release tagged `vVERSION`. It commits the version change only if the default branch has not moved during the build. The workflow requires permission to push to the default branch and create tags and releases; branch protection may need to allow GitHub Actions.

The tested archive is also saved as a workflow artifact. If the branch and tag were pushed but publishing the GitHub release failed, download that artifact and create the release for the existing tag with it; do not run the workflow again to recover the same release.

## Daily use

1. On an eligible resource page, choose **Move original to S3**, or open a collection's **Actions** menu and choose **Move originals to S3**. Select the originals and submit the request. A reviewer can instead choose **Approve and offload selected photos**.
2. An offload reviewer with the ResourceSpace **i** permission opens **Admin → S3 offload requests**, reviews the fixed selection and approves or rejects it. Approval queues the work; it does not immediately remove files.
3. The scheduled worker uploads and reads back the copies and saves recovery receipts before removing each local primary original. Check the request page for progress. Searches, previews and metadata remain available.
4. To retrieve an original stored in S3, open the resource and choose **Retrieve** in File information. Choose a duration in days or **Restore to ResourceSpace**. When the worker has staged it, return to the retrieval page and choose **Download original**. File information also links each S3 copy to the AWS console, where AWS sign-in and permissions are required. Your request history appears separately; timed staged copies are private; permanently restored originals are available to users with normal access. Download permissions and terms still apply. For Glacier Flexible Retrieval or Deep Archive, S3 retrieval must finish before staging can complete. The ResourceSpace offline-resource request process does not retrieve S3 originals.

## Troubleshooting and recovery

- **Transfer failed:** Verify the bucket name, region, versioning, IAM and bucket policy, Object Lock on the optional backup, and relevant KMS access. Once corrected, a reviewer can open the request and choose **Retry failed transfers**. The connection test only checks that the bucket responds; it does not verify versioning or write access.
- **Original changed, review required:** The approved snapshot no longer matches the original. Review the resource and submit a new offload request from its collection; do not assume the earlier approval covers the new file.
- **Copies verified, local cleanup failed:** Investigate local file permissions and storage availability, then use **Retry failed transfers**. Retain the existing S3 copies and receipt.
- **Original could not be retrieved:** Retry the request after checking S3 access and restore status. The worker attempts the backup if the primary cannot be downloaded. Glacier restores may take additional time and incur charges.
- **Disaster recovery:** Back up the ResourceSpace database receipts. Each receipt records the resource, original SHA-256, object keys and version IDs for the copies. New uploads do not create adjacent JSON files. With an authorized recovery identity, retrieve the recorded object version from an available bucket, compare its SHA-256 with the receipt, and use the appropriate ResourceSpace recovery procedure to return it to the correct resource. Test this process before relying on the offloaded copies. Do not delete offloaded versions or receipts until recovery is verified.

## S3 setup and pilot

Use a private, versioned general-purpose bucket. A second distinct bucket is optional. Without it, only one S3 copy remains after the original is removed. Both buckets can use the same AWS account. A second account is optional and protects the backup from administrators of the primary account. Enable S3 Object Lock and default retention on the backup bucket before the first upload. Choose the retention duration with the offload owners. Apply an incomplete multipart upload cleanup rule, and keep database backups available. The worker uses the credentials from Options or the SDK’s default credential chain.

Scope the worker to the `s3-offload/` prefix in each bucket. It needs object upload, current and versioned reads, multipart upload permissions, `s3:ListBucket` to distinguish missing keys from denied access, and `s3:GetObjectRetention` for the backup and `s3:GetObjectVersionTagging` and `s3:PutObjectVersionTagging` for all new offloads. Add `s3:RestoreObject` if lifecycle transitions use Flexible Retrieval or Deep Archive, and the relevant KMS permissions if the bucket uses SSE-KMS. The worker does not need object deletion or governance-bypass permission. Grant the worker access in each bucket policy only when the AWS identity operates across accounts.

Pilot with one disposable collection in a test app. Include a large TIFF and a resource with an alternative file. Verify resource previews and searches as staff after offload. Block writes to the backup for another test item and confirm its local original remains. Check that revoking download permission also blocks a staged download. Recover one photo from the backup using its database receipt. Verify the downloaded SHA-256 against the receipt before restoring data. Measure restore turnaround in S3 Standard before setting any lifecycle transition.

Back up the ResourceSpace database, including the catalog and offload receipts, as well as the filestore. Keep the S3 copies independently recoverable: older backups containing local originals can eventually expire. To pause new processing, stop invoking the plugin worker or turn off **Enable S3 offload** in the plugin’s Options. Disabling offload processing also hides the restore interface. To uninstall after offloading real data, recover the originals first and keep the S3 objects and database receipts until that recovery has been verified.

## Local verification

Run `composer install --working-dir=s3_offload`, `php tests/archive.php`, and `php tests/paths.php`. The tests exercise the real AWS SDK command paths against mock S3 responses. Live S3 bucket policies, Object Lock behavior, and production-scale transfer timing need validation in the pilot.

## License

The plugin is available under the [MIT License](LICENSE). Bundled dependencies have their own licenses; see their included notices in the release package.

S3 objects receive `resourcespace-id`, `archive-request`, and `s3-offload-copy` tags for identification and operational filtering. Existing unrelated tags are retained. Image properties and S3 version details are stored in ResourceSpace, not in tags. Back up the ResourceSpace database: S3 tags alone do not replace its recovery records. Existing JSON objects are left untouched.
