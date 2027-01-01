<?php

// Copy to config.php OUTSIDE the docroot (chmod 600). Never commit the filled file.
return [
    'WEBHOOK_RECEIVER_ENABLED' => '0', // '1' only after the Firestore test
    // One Firebase project per integration; the project is the one of the credential.
    'FIRESTORE_CREDENTIALS_IFOOD' => __DIR__ . '/secrets/ifood.json',
    'FIRESTORE_CREDENTIALS_FOOD99' => __DIR__ . '/secrets/food99.json',
    'FIRESTORE_CREDENTIALS_ASAAS' => __DIR__ . '/secrets/asaas.json',
    'FIRESTORE_CREDENTIALS' => __DIR__ . '/secrets/webhook-writer.json', // providers without a project of their own
    'WEBHOOK_SPOOL_DIR' => __DIR__ . '/spool',
    'WHATSAPP_CLOUD_VERIFY_TOKEN' => '', // same value as the API
    // Global HMAC secrets (optional; empty = the API handler validates).
    'WEBHOOK_SECRET_GITHUB' => '', // REQUIRED: without it GitHub deliveries answer 503 (same value as the API)
    'WEBHOOK_SECRET_WHATSAPP' => '', // Meta app secret, /webhook/whatsapp-cloud only
    'WEBHOOK_SECRET_IFOOD' => '', // REQUIRED: KEEPALIVE is answered here (comma separated for more than one app)
    'WEBHOOK_SECRET_UBER' => '',
    'WEBHOOK_SECRET_CLICKSIGN' => '', // REQUIRED: without it Clicksign deliveries answer 503 (same value as the API)
    'WHISPER_CALLBACK_TOKEN' => '', // optional; same value as the API, /webhook/transcription only
];
