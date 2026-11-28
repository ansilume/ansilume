<?php

declare(strict_types=1);

namespace app\components;

/**
 * The language the reader page highlights a project file in, by the
 * extension of its name: the name of a CodeMirror mode the page loads, or ''
 * for plain text. The extensions are those the files of an Ansible
 * repository have; ansible.cfg is a .cfg file, read as properties (ini).
 */
final class ProjectFileLanguage
{
    private const BY_EXTENSION = [
        'yml' => 'yaml',
        'yaml' => 'yaml',
        'j2' => 'jinja2',
        'jinja' => 'jinja2',
        'jinja2' => 'jinja2',
        'py' => 'python',
        'sh' => 'shell',
        'bash' => 'shell',
        'ini' => 'properties',
        'cfg' => 'properties',
        'conf' => 'properties',
        'toml' => 'toml',
        'md' => 'markdown',
        'json' => 'application/json',
    ];

    /**
     * @param string $path relative to the checkout, '/' separated
     */
    public static function of(string $path): string
    {
        $name = basename($path);
        $dot = strrpos($name, '.');

        return $dot === false ? '' : (self::BY_EXTENSION[strtolower(substr($name, $dot + 1))] ?? '');
    }
}
