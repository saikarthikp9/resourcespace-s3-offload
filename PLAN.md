# S3 Offload implementation plan

1. Package the extension as a standalone ResourceSpace plugin. Verify its collection, admin, resource view, download, and worker hooks against ResourceSpace 11.0 revision 30253.
2. Add collection selection, immutable request membership, staff submission, and archive-manager approval. Record the identity and ResourceSpace modification time of each selected original to detect replacements between review and execution.
3. Upload and verify originals in two independently owned S3 buckets. Persist a recovery manifest before reclaiming local storage. Keep the catalog, previews, and alternatives available.
4. Add expiring restore requests and deliver files through the ResourceSpace download controller. Exercise failed transfers, altered originals, and backup recovery.
5. Document installation and a pilot against real S3 before enabling the feature in production.
