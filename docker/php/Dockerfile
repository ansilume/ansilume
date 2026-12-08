FROM php:8.5-fpm

# The fixes of its Debian release, which the PHP image takes only when it is
# rebuilt: php:8.5 of early December 2026 had OpenSSL 3.5.9-1~deb13u1 while
# Debian 13 had 3.5.10-1~deb13u1 with fixes of high severity, and the release
# scan stopped 2.16.3 (tests/unit/docker/DebianPackageUpgradeTest.php).
RUN apt-get update && apt-get upgrade -y --no-install-recommends && rm -rf /var/lib/apt/lists/*

ARG USER_ID=1000
ARG GROUP_ID=1000

# Debian's Python libraries that modules and plugins of playbooks use; Ansible
# itself comes from PyPI below.
RUN apt-get update && apt-get install -y \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    libldap2-dev \
    libffi-dev \
    zip \
    unzip \
    openssh-client \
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
    gosu \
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


# ffi: lets console workers mark themselves non-dumpable (prctl), so child
# processes running repository code cannot read the worker's environment
# through /proc. See components/ProcessHardening.php.
RUN docker-php-ext-install \
    pdo_mysql \
    mbstring \
    exif \
    pcntl \
    bcmath \
    gd \
    zip \
    sockets \
    ldap \
    ffi

RUN pecl install redis && docker-php-ext-enable redis

RUN pecl install pcov && docker-php-ext-enable pcov

# Composer 2.6 printed dozens of deprecations on every install with PHP 8.5.
COPY --from=composer:2.11 /usr/bin/composer /usr/bin/composer

RUN if [ "${USER_ID}" != "0" ]; then \
        groupmod -g ${GROUP_ID} www-data && \
        usermod -u ${USER_ID} -g ${GROUP_ID} www-data; \
    fi

COPY --chown=root:root docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENV ANSIBLE_HOME=/tmp/ansible

WORKDIR /var/www

# Run entrypoint as root so composer install can write vendor/ to the
# volume-mounted source tree regardless of host UID. The entrypoint
# drops back to www-data via php-fpm's own process model for the
# actual application (php-fpm handles user switching via its pool config).
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]
