<?php

// Sender and contacts come from the environment (SIP-0298); the defaults are
// development placeholders.
return [
    'adminEmail' => getenv('GM_ADMIN_EMAIL') ?: 'admin@example.com',
    'senderEmail' => getenv('GM_SENDER_EMAIL') ?: 'noreply@example.com',
    'senderName' => getenv('GM_SENDER_NAME') ?: 'Gold Manager',
    // Full privacy notice linked from /site/privacy; empty = no link.
    'privacyUrl' => getenv('GM_PRIVACY_URL') ?: '',
];
