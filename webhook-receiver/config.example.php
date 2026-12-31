<?php

// Copy to config.php OUTSIDE the docroot (chmod 600). Never commit the filled file.
return [
    'WEBHOOK_RECEIVER_ENABLED' => '0', // '1' only after the Firestore test
    'FIRESTORE_PROJECT' => 'controleonline-integrations',
    'FIRESTORE_CREDENTIALS' => __DIR__ . '/secrets/webhook-writer.json',
    'WEBHOOK_SPOOL_DIR' => __DIR__ . '/spool',
    'WHATSAPP_CLOUD_VERIFY_TOKEN' => '', // same value as the API
    // Global HMAC secrets (optional; empty = the API handler validates).
    'WEBHOOK_SECRET_GITHUB' => '',
    'WEBHOOK_SECRET_WHATSAPP' => '', // Meta app secret, /webhook/whatsapp-cloud only
    'WEBHOOK_SECRET_IFOOD' => '', // REQUIRED: KEEPALIVE is answered here (comma separated for more than one app)
    'WEBHOOK_SECRET_UBER' => '',
    'WEBHOOK_SECRET_CLICKSIGN' => '',
    'WHISPER_CALLBACK_TOKEN' => '', // optional; same value as the API, /webhook/transcription only
];
