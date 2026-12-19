<?php

/**
 * The DB_* settings of a .env file for docker/php/entrypoint.sh (the dev
 * image, whose compose file passes no environment), as shell lines that it
 * evaluates: `export DB_HOST='…'`, each value read by phpdotenv, as the
 * application reads the file, and quoted for the shell.
 *
 * Up to 2.18.0 the entrypoint sourced the whole .env with sh: a value that
 * phpdotenv takes but sh does not ended the entrypoint, so the app
 * container restarted without end (LDAP_USER_FILTER=(&(objectClass=user)…)
 * gave `Syntax error: "(" unexpected`), and sh removed the double quotes of
 * a JSON value, so php-fpm got LDAP_ROLE_MAPPING={AnsilumeAdmins:admin} and
 * mapped no group while `php yii` read the file itself and mapped them.
 *
 * Usage: php docker/php/database-env.php /var/www/.env
 * Exits 1 with a message on stderr when the file cannot be read; the
 * message never repeats a value of the file.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$file = $argv[1] ?? '';
$contents = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
if (!is_string($contents)) {
    fwrite(STDERR, "[entrypoint] ERROR: cannot read the .env file {$file}\n");
    exit(1);
}

try {
    $values = Dotenv\Dotenv::parse($contents);
} catch (Dotenv\Exception\ExceptionInterface) {
    fwrite(STDERR, "[entrypoint] ERROR: phpdotenv cannot parse {$file}: quote a value with blanks or special characters in single quotes (docs/ldap.md, \"Configuration\").\n");
    exit(1);
}

foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $name) {
    if (isset($values[$name])) {
        echo 'export ', $name, '=', escapeshellarg((string)$values[$name]), "\n";
    }
}
