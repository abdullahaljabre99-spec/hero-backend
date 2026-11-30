<?php

/*
|--------------------------------------------------------------------------
| Request attachments (F-11)
|--------------------------------------------------------------------------
|
| Documents attached to HR requests (leave certificates, loan evidence, ...) are uploaded to the
| server, stored on a PRIVATE disk under a server-generated key, and referenced by id. Clients can
| never supply a path. Limits are validated against the file CONTENT (finfo), not the client's
| declared type or file name.
*/
return [
    'disk' => env('ATTACHMENTS_DISK', 'hr_private'),

    // Maximum upload size in kilobytes (default 5 MB).
    'max_kb' => (int) env('ATTACHMENTS_MAX_KB', 5120),

    // Allowed content types => the extension stored on disk (never the client-supplied name).
    'allowed_mimes' => [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ],

    // Uploaded-but-never-attached files are abandoned after this many hours and may be pruned.
    'unclaimed_ttl_hours' => 24,
];
