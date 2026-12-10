<?php

return [
    /*
    |--------------------------------------------------------------------------
    | On-Device Face Recognition Model & Matching Thresholds
    |--------------------------------------------------------------------------
    | Embeddings are generated on-device in Flutter using MobileFaceNet
    | (input: 112x112 RGB normalized to [-1, 1], output: 192-d L2 vector).
    | Stored embeddings are scoped strictly by model_version so incompatible
    | models are never compared together.
    */
    'model_version' => env('FACE_MODEL_VERSION', 'mobilefacenet_192_v1'),
    'embedding_dim' => (int) env('FACE_EMBEDDING_DIM', 192),

    // Cosine similarity thresholds for L2-normalized MobileFaceNet 192-d vectors:
    // Genuine same-person faces typically score 0.76 - 0.94; close siblings/relatives often score 0.48 - 0.68.
    'self_threshold' => (float) env('FACE_SELF_THRESHOLD', 0.72),
    'auto_threshold' => (float) env('FACE_AUTO_THRESHOLD', 0.74),

    // Minimum separation between #1 and #2 matching employees in auto-detect mode.
    'auto_margin' => (float) env('FACE_AUTO_MARGIN', 0.09),

    // Minimum consecutive consistent frames & active liveness gate validated on device.
    'min_consistent_frames' => (int) env('FACE_MIN_FRAMES', 3),
    'require_liveness' => (bool) env('FACE_REQUIRE_LIVENESS', true),

    // Per-user / per-IP API rate limit for biometric punch attempts.
    'rate_limit_per_minute' => (int) env('FACE_RATE_LIMIT', 30),
];
