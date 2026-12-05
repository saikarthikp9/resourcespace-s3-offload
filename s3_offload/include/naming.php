<?php

function s3a_path_formats(): array
{
    return [
        'date' => ['Date + filename', '2026/12/03/photo.jpeg', 'Simple and easy to browse by offload request date.', 'Duplicate names need a suffix.'],
        'collection' => ['Collection + filename', 'wedding-photos/photo.jpeg', 'Groups photos by the collection used for the request.', 'Collection names may change or be duplicated.'],
        'date_id' => ['Date + filename + resource ID', '2026/12/03/photo--15.jpeg', 'Readable and traceable to ResourceSpace.', 'The resource ID appears in the filename.'],
        'collection_date_id' => ['Collection + date + filename + resource ID', 'wedding-photos/2026-12-03/photo--15.jpeg', 'Groups by collection and date with a ResourceSpace reference.', 'Longer paths; collection names can change.'],
        'date_collision' => ['Date + filename; suffix on collision', '2026/12/03/photo.jpeg', 'Clean filenames when no name is already in use.', 'Names can vary depending on existing objects.'],
    ];
}

function s3a_safe_component(string $value, string $fallback): string
{
    $value = preg_replace('/[^\pL\pN._-]+/u', '-', trim($value));
    $value = trim((string) $value, '.-');
    if ($value === '') { return $fallback; }
    return mb_strcut($value, 0, 180, 'UTF-8');
}

function s3a_path_candidate(array $archive, string $filename, int $ref, string $batch, int $attempt): string
{
    $name = s3a_safe_component($filename, 'resource-' . $ref);
    $format = $archive['format'];
    $date = $archive['date'];
    $collection = s3a_safe_component($archive['collection'], 'collection');
    $withId = in_array($format, ['date_id', 'collection_date_id'], true);
    $suffix = $withId ? '--' . $ref : '';
    if ($attempt > 0) {
        if (!$withId) { $suffix .= '--' . $ref; }
        if ($withId || $attempt > 1) { $suffix .= '-' . substr($batch, 0, 12) . '-' . $attempt; }
    }
    $dot = strrpos($name, '.');
    if ($dot === false || $dot === 0) { $name .= $suffix; }
    else { $name = substr($name, 0, $dot) . $suffix . substr($name, $dot); }
    $dir = match ($format) {
        'collection' => $collection,
        'collection_date_id' => $collection . '/' . $date,
        default => str_replace('-', '/', $date),
    };
    return 's3-offload/' . $dir . '/' . $name;
}
