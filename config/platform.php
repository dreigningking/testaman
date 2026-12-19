<?php

return [
    'test_submissions' => [
        'max_attachments' => (int) env('TEST_SUBMISSION_MAX_ATTACHMENTS', 5),
        'max_attachment_size_kb' => (int) env('TEST_SUBMISSION_MAX_ATTACHMENT_SIZE_KB', 256000),
        'chunk_size_bytes' => (int) env('TEST_SUBMISSION_CHUNK_SIZE_BYTES', 5 * 1024 * 1024),
    ],
];
