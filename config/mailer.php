<?php

/**
 * Mailer shared by the web and console applications (SIP-0298), so queue jobs
 * send like the web. With SMTP_HOST set the mail goes through that SMTP relay,
 * otherwise it is written to runtime/mail (development and tests).
 */

declare(strict_types=1);

$smtpHost = (string) (getenv('SMTP_HOST') ?: '');

$mailer = [
    'class' => \yii\symfonymailer\Mailer::class,
    'viewPath' => '@app/mail',
    'useFileTransport' => $smtpHost === '',
];

if ($smtpHost !== '') {
    $mailer['transport'] = [
        'scheme' => getenv('SMTP_SCHEME') ?: 'smtp',
        'host' => $smtpHost,
        'port' => (int) (getenv('SMTP_PORT') ?: 587),
        'username' => getenv('SMTP_USER') ?: '',
        'password' => getenv('SMTP_PASS') ?: '',
    ];
}

return $mailer;
