#!/bin/sh
set -e

# Always run composer install to ensure dependencies are up-to-date.
# This catches missing vendor/, new packages, and failed prior installs.
# flock prevents concurrent composer installs when multiple containers
# (app, runner-1, runner-2, …) start simultaneously on the same volume.
echo "[entrypoint] running composer install..."
if ! cd /var/www || ! flock /var/www/.composer.install.lock composer install --no-interaction --optimize-autoloader; then
    echo "[entrypoint] ERROR: composer install failed" >&2
    echo "[entrypoint] Check disk space and network connectivity." >&2
    exit 1
fi

# Verify autoload works after install
if ! php -r "require '/var/www/vendor/autoload.php';" 2>/dev/null; then
    echo "[entrypoint] ERROR: vendor/autoload.php is broken after composer install" >&2
    echo "[entrypoint] Try removing vendor/ and restarting: rm -rf /var/www/vendor && docker compose restart" >&2
    exit 1
fi

# Create runtime directories required by Yii2 and set permissions for www-data.
# These are git-ignored and must exist on every fresh checkout. The projects,
# artifacts, and logs subdirectories are required by the selftest playbook and
# by ArtifactService / ProjectService before the first job runs.
#
for dir in /var/www/runtime /var/www/runtime/projects /var/www/runtime/artifacts /var/www/runtime/logs /var/www/runtime/ansible-home /var/www/runtime/git-home /var/www/web/assets; do
    if [ ! -d "$dir" ]; then
        echo "[entrypoint] creating $dir"
        mkdir -p "$dir"
    fi
    chown -R www-data:www-data "$dir"
done

# /tmp/ansible is ANSIBLE_HOME. ansible-inventory / ansible-playbook
# create /tmp/ansible/tmp/ansible-local-<pid>-* at run time. If the
# parent /tmp/ansible/tmp is not world-writable they blow up with
# EACCES. Distinct users run ansible through this container
# (www-data via php-fpm, root via `docker compose exec`); chowning to
# one of them is not enough because the other recreates the directory
# after its own runs.
#
# Mirror /tmp's sticky-writable permission (1777) on BOTH /tmp/ansible
# and /tmp/ansible/tmp. The `tmp` subdir is the one ansible actually
# writes under, so forgetting it leaves the bug in place even though
# the parent is shared. This was the root cause of the "Parse Inventory"
# button surfacing a permission error operators frequently missed.
mkdir -p /tmp/ansible/tmp
chmod 1777 /tmp/ansible /tmp/ansible/tmp

# Run database migrations automatically when starting the web/app container.
# Skip for worker/runner containers (they start with a specific command, not php-fpm).
# migrate --interactive=0 is idempotent — safe to run on every start.
if [ "$1" = "php-fpm" ]; then
    # The DB_* settings of .env, read with phpdotenv as the application reads
    # them: in dev the compose file mounts the repo but does not inject DB_*
    # as container environment variables. Never source .env with sh: a value
    # phpdotenv takes, such as LDAP_USER_FILTER=(&(objectClass=user)…), ended
    # the entrypoint, and sh changed others (the quotes of a JSON value) for
    # php-fpm (tests/unit/docker/EntrypointDatabaseEnvTest.php).
    if [ -z "${DB_HOST:-}" ] && [ -f /var/www/.env ]; then
        if ! db_env=$(php /var/www/docker/php/database-env.php /var/www/.env); then
            echo "[entrypoint] ERROR: the database settings of /var/www/.env could not be read" >&2
            exit 1
        fi
        eval "$db_env"
    fi

    echo "[entrypoint] waiting for database..."
    elapsed=0
    while true; do
        if ! db_result=$(php -r "
            try {
                new PDO('mysql:host=' . getenv('DB_HOST') . ';port=' . (getenv('DB_PORT') ?: '3306'),
                        getenv('DB_USER'), getenv('DB_PASSWORD'));
                echo 'ok';
            } catch (PDOException \$e) {
                if (str_contains(\$e->getMessage(), 'Access denied')) {
                    echo 'auth_error';
                } else {
                    echo 'unavailable';
                }
            }
        " 2>/dev/null); then
            echo "[entrypoint] ERROR: the database check could not run (php failed)" >&2
            echo "[entrypoint] Check PHP's error log /var/log/php_errors.log in this container for details." >&2
            exit 1
        fi

        if [ "$db_result" = "ok" ]; then
            break
        fi
        if [ "$db_result" = "auth_error" ]; then
            echo "[entrypoint] ERROR: database credentials rejected (Access denied)" >&2
            echo "[entrypoint] If you re-ran quickstart, choose 'Fresh install' to reset the database." >&2
            exit 1
        fi

        elapsed=$((elapsed + 2))
        if [ $elapsed -ge 60 ]; then
            echo "[entrypoint] ERROR: database not reachable after 60s" >&2
            exit 1
        fi
        sleep 2
    done
    echo "[entrypoint] database is reachable"

    echo "[entrypoint] running migrations..."
    # As www-data, the user of php-fpm's workers: a log file that the
    # migrations create belongs to those who append to it.
    if ! flock /var/www/.migrate.lock gosu www-data php /var/www/yii migrate --interactive=0; then
        echo "[entrypoint] ERROR: database migrations failed" >&2
        echo "[entrypoint] Check the migration output above for details." >&2
        echo "[entrypoint] Common causes: schema conflicts, insufficient permissions, or a stuck lock." >&2
        exit 1
    fi
    echo "[entrypoint] migrations complete"
fi

# The log directory and its files belong to www-data when the command
# starts. php-fpm's workers, the queue-worker, the notification-worker and the
# schedule-runner run as www-data, and Yii silently drops every log line of a
# process that cannot append to its log file, the errors of the web UI and the
# API included.
# Root may have created or rotated a log file since the loop above, such as
# the health check of a compose file of 2.13.1 or older (php yii
# health/check as root). app.log is created as www-data, so that a root
# process that logs later, such as `docker compose exec app php yii ...`,
# appends to it instead of creating it
# (tests/unit/docker/EntrypointLogOwnershipTest.php).
chown -R www-data:www-data /var/www/runtime/logs
gosu www-data touch /var/www/runtime/logs/app.log

# php-fpm needs root for the master process — pool config drops workers
# to www-data automatically. Every other command (queue-worker,
# notification-worker, schedule-runner, one-off `php yii ...` calls) must drop
# privileges up front, otherwise files written by the worker (git clones, .ansible
# cache dirs, artifacts) end up root-owned and the www-data web process
# can't touch them later. The symptom is a "Permission denied" error
# when clicking "Run Lint" on a freshly synced SCM project.
if [ "$1" = "php-fpm" ]; then
    exec "$@"
else
    exec gosu www-data "$@"
fi
