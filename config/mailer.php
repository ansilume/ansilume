<?php

declare(strict_types=1);

// The mailer of the web and the console application: config/web.php and
// config/console.php take this definition as their component 'mailer', so
// both send mail alike (tests/unit/config/OptionalVariablesConfigTest.php).
// config/test.php keeps a mailer of its own that writes every mail to a file.

return [
    'class' => 'yii\symfonymailer\Mailer',
    'viewPath' => '@app/mail',
    'htmlLayout' => '@app/mail/layouts/html',
    'textLayout' => '@app/mail/layouts/text',
    'useFileTransport' => empty($_ENV['SMTP_HOST']),
    // Without SMTP_HOST no transport at all: the mailer builds one of every
    // array it is given, and [] threw, so no mail reached a file
    // (tests/unit/config/OptionalVariablesConfigTest.php).
    ...(empty($_ENV['SMTP_HOST']) ? [] : ['transport' => array_filter([
        'scheme' => ($_ENV['SMTP_ENCRYPTION'] ?? '') === 'ssl' ? 'smtps' : 'smtp',
        'host' => $_ENV['SMTP_HOST'],
        'port' => (int)($_ENV['SMTP_PORT'] ?? 587),
        // Optional, as for a relay that takes mail without a password
        // (tests/unit/config/OptionalVariablesConfigTest.php).
        'username' => ($_ENV['SMTP_USER'] ?? '') ?: null,
        'password' => ($_ENV['SMTP_PASSWORD'] ?? '') ?: null,
    ])]),
];
