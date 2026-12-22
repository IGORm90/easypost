<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Feedback limits
    |--------------------------------------------------------------------------
    |
    | Bounds for POST /api/feedback. Config rather than class constants so an
    | operator can retune them and so tests can hit the "too big" branches
    | without generating real 50 MB fixtures.
    |
    | A message is a channel to the platform, not a product feature, so none
    | of this is a plan limit (PlanLimitService is deliberately not involved).
    |
    | `max_total_bytes` exists because the whole request, files plus multipart
    | framing, has to fit under the web tier's body limit (nginx
    | `client_max_body_size` / PHP `post_max_size`, both 108M). Five files at
    | the per-file cap would be 250 MB and be refused upstream with an opaque
    | HTML 413 the SPA cannot render; this cap turns that into a validation
    | error the form can show. Keep it below those two limits.
    |
    */

    'max_body_length' => 5000,

    'max_attachments' => 5,

    'max_file_bytes' => (int) env('FEEDBACK_MAX_FILE_BYTES', 50 * 1024 * 1024),

    'max_total_bytes' => (int) env('FEEDBACK_MAX_TOTAL_BYTES', 100 * 1024 * 1024),

    // Messages per person per hour.
    'per_hour' => 5,

    // How long a signed attachment link handed to the operator stays valid.
    'url_ttl_minutes' => 30,

];
