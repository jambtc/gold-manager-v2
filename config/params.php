<?php

// Sender and contacts come from the environment (SIP-0298); the defaults are
// development placeholders.
return [
    'adminEmail' => getenv('GM_ADMIN_EMAIL') ?: 'admin@example.com',
    'senderEmail' => getenv('GM_SENDER_EMAIL') ?: 'noreply@example.com',
    'senderName' => getenv('GM_SENDER_NAME') ?: 'Gold Manager',
    // Full privacy notice linked from /site/privacy; empty = no link.
    'privacyUrl' => getenv('GM_PRIVACY_URL') ?: '',
    // SIP-0315: weather draw weights per season of the kickoff month (relative, not %).
    // Missing or invalid seasons fall back to MatchWeather::DEFAULT_WEIGHTS.
    'matchWeatherWeights' => [
        'winter' => ['sunny' => 15, 'overcast' => 25, 'windy' => 12, 'rain' => 22, 'fog' => 10, 'cold' => 16],
        'spring' => ['sunny' => 30, 'overcast' => 25, 'windy' => 15, 'rain' => 20, 'fog' => 5, 'cold' => 5],
        'summer' => ['sunny' => 55, 'overcast' => 20, 'windy' => 10, 'rain' => 14, 'fog' => 1, 'cold' => 0],
        'autumn' => ['sunny' => 20, 'overcast' => 28, 'windy' => 14, 'rain' => 24, 'fog' => 12, 'cold' => 2],
    ],
];
