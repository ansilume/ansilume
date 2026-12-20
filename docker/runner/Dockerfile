# =============================================================================
# Standalone runner image
#
# Minimal PHP CLI image with Ansible. Communicates with the ansilume server
# exclusively via HTTP API — no database or Redis dependencies.
#
# Can be deployed independently in any network that has HTTP access to the
# ansilume server.
#
# Used by: ghcr.io/ansilume/ansilume-runner
# =============================================================================

# -- Stage 1: Composer dependencies -------------------------------------------
# On the PHP line of the runtime, with the Composer binary copied in: the
# composer image itself runs the newest PHP (it is built FROM php:8-alpine),
# and composer install refuses a lock whose packages do not allow that PHP.
FROM php:8.5-cli AS composer

COPY --from=composer:2.11 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y unzip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

WORKDIR /build
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --optimize-autoloader --prefer-dist

# -- Stage 2: Runtime ---------------------------------------------------------
FROM php:8.5-cli

# The fixes of its Debian release, which the PHP image takes only when it is
# rebuilt: php:8.5 of early December 2026 had OpenSSL 3.5.9-1~deb13u1 while
# Debian 13 had 3.5.10-1~deb13u1 with fixes of high severity, and the release
# scan stopped 2.16.3 (tests/unit/docker/DebianPackageUpgradeTest.php).
# A value of its own for every run of the release pipeline
# (.github/workflows/release.yml: the run's ID and attempt), so that the
# upgrade below never comes from the build cache: up to 2.19.0 the cached
# layer of an earlier build kept the packages of that day, and a re-run of
# 2.18.0 and 2.19.0 after Alpine had fixed busybox still shipped
# 1.37.0-r32 (tests/unit/config/ReleasePackageUpgradeCacheTest.php).
ARG PACKAGE_UPGRADE_RUN
RUN apt-get update && apt-get upgrade -y --no-install-recommends && rm -rf /var/lib/apt/lists/*

# Debian's Python libraries that modules and plugins of playbooks use; Ansible
# itself comes from PyPI below.
RUN apt-get update && apt-get install -y \
    curl \
    git \
    openssh-client \
    sudo \
    python3-cryptography \
    python3-dnspython \
    python3-httplib2 \
    python3-jinja2 \
    python3-jmespath \
    python3-kerberos \
    python3-libcloud \
    python3-netaddr \
    python3-packaging \
    python3-passlib \
    python3-selinux \
    python3-winrm \
    python3-xmltodict \
    python3-yaml \
    python3-pip \
    python3-venv \
    libzip-dev \
    libffi-dev \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Ansible from PyPI, in one virtualenv (/opt/ansible): the community package
# `ansible` with its collections, the ansible-core it was released with, and
# ansible-lint, which so lints with the Ansible that runs the playbooks. Every
# package is pinned with its hash in docker/ansible/requirements.txt
# (tests/unit/docker/AnsibleToolchainTest.php). Up to 2.16.5 the images ran
# Debian's `ansible` (ansible-core 2.19, past its end of life in November
# 2026), and the collections an extra ansible-galaxy step installed, without
# TLS verification, landed in /root/.ansible, which no job read.
# --system-site-packages keeps the Python libraries of the Debian packages
# above (pywinrm, kerberos, selinux, jmespath, netaddr ...) in reach of
# Ansible; --ignore-installed installs every pinned package into the venv,
# whether Debian has it or not. The commands are linked into /usr/local/bin.
# The venv is on PATH, last, for ansible-lint, which otherwise warns "PATH
# altered" on every run: first, interpreter discovery would pick its
# python3.13 for a localhost that the inventory names, which keeps running
# on /usr/bin/python3.13. Ansible's implicit localhost (no such entry) runs
# on the venv's Python, the one that runs ansible-playbook.
COPY docker/ansible/requirements.txt /tmp/ansible-requirements.txt
# pip first, on its own and without --ignore-installed, so that it replaces
# the pip venv takes from Debian: laid over it, that pip's metadata stayed
# (AnsibleToolchainRunTest).
RUN python3 -m venv --system-site-packages /opt/ansible \
    && awk '/^[a-z]/ { p = /^pip==/ } p' /tmp/ansible-requirements.txt > /tmp/pip-requirements.txt \
    && /opt/ansible/bin/pip install --no-cache-dir --require-hashes -r /tmp/pip-requirements.txt \
    && /opt/ansible/bin/pip install --no-cache-dir --require-hashes --ignore-installed \
        -r /tmp/ansible-requirements.txt \
    && rm /tmp/ansible-requirements.txt /tmp/pip-requirements.txt \
    && ln -s /opt/ansible/bin/ansible* /usr/local/bin/
ENV PATH="${PATH}:/opt/ansible/bin"

# Only the extensions the runner actually needs. ffi lets the runner process
# mark itself non-dumpable, so playbooks cannot read its environment through
# /proc. Health check and docker exec processes still carry the container
# environment; see docs/runners.md ("What playbooks can see").
RUN docker-php-ext-install pcntl zip ffi


# Application source
WORKDIR /var/www
COPY . /var/www/

# Composer dependencies from stage 1
COPY --from=composer /build/vendor /var/www/vendor

# Allow www-data to use sudo without a password (needed for ansible become).
RUN echo 'www-data ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/www-data \
    && chmod 0440 /etc/sudoers.d/www-data

# Runtime directories:
#   - /var/www/runtime         — token cache, project checkouts, artifacts
#   - /var/www/runtime/ansible-home — $HOME for ansible-playbook subprocesses
#     so lookup plugins that shell out to CLIs (op, hcloud, aws, …) can
#     write their ~/.config / ~/.cache without hitting the root-owned
#     /var/www. Matching buildProcessEnv() sets HOME to this dir.
#   - /var/www/.ansible        — ansible-compat's isolated cache dir
#   - /var/www/.cache          — ansible-lint's version-check cache (it is
#     created on `ansible-lint --version`; with the root-owned $HOME=/var/www
#     the command died with PermissionError when run as www-data)
RUN mkdir -p /var/www/runtime/ansible-home /var/www/.ansible/tmp /var/www/.cache \
    && chown -R www-data:www-data /var/www/runtime /var/www/.ansible /var/www/.cache

# The runner's own PHP settings (zend.exception_ignore_args = On keeps secret
# arguments out of exception traces). Not docker/php/php.ini: its error_log
# line would move the runner's PHP errors from stderr into a file.
COPY docker/runner/php.ini /usr/local/etc/php/conf.d/ansilume-runner.ini

COPY docker/runner/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

USER www-data

ENTRYPOINT ["entrypoint.sh"]
CMD ["php", "yii", "runner/start"]
