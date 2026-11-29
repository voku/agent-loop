<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use voku\AgentLoop\Run\CanonicalJson;

/**
 * The PHP environment a declared validation command ran in, as far as Loop can observe it.
 *
 * Two validations may share a result only when this identity is equal: the same PHP binary, version and loaded
 * extensions of the Loop process, the same installed Composer dependencies and the same workspace root. It is
 * observed from the Loop process, so it describes the PHP that `vendor/bin` and `composer` scripts resolve through
 * the same host, not every interpreter a command might reach on PATH. When any input is unreadable there is no
 * identity, and a caller must execute rather than reuse.
 *
 * @internal Owner-side validation identity; not an execution-consumer contract.
 */
final readonly class ValidationEnvironmentIdentity
{
    /** @var list<string> */
    public array $extensions;

    /**
     * @param list<string> $extensions
     */
    public function __construct(
        public string $phpBinary,
        public string $phpVersion,
        array $extensions,
        public string $installedPackagesDigest,
        public string $projectRoot,
    ) {
        $sorted = array_values(array_unique(array_map('strtolower', $extensions)));
        sort($sorted, SORT_STRING);
        $this->extensions = $sorted;
    }

    /** Observes the current PHP process and the Composer dependencies installed in `$workspace`; null if any input is unreadable. */
    public static function observe(string $workspace): ?self
    {
        $root = realpath($workspace);
        $binary = realpath(PHP_BINARY);
        if (!is_string($root) || !is_dir($root) || !is_string($binary)) {
            return null;
        }
        $installed = $root . '/vendor/composer/installed.json';
        $digest = is_file($installed) && is_readable($installed) ? hash_file('sha256', $installed) : false;
        if (!is_string($digest)) {
            return null;
        }

        return new self($binary, PHP_VERSION, get_loaded_extensions(), 'sha256:' . $digest, $root);
    }

    /** @return non-empty-string */
    public function digest(): string
    {
        return 'sha256:' . hash('sha256', CanonicalJson::pretty([
            'schema' => 'validation-environment-v1',
            'php_binary' => $this->phpBinary,
            'php_version' => $this->phpVersion,
            'php_extensions' => $this->extensions,
            'installed_packages_digest' => $this->installedPackagesDigest,
            'project_root' => $this->projectRoot,
        ]));
    }

    /**
     * Whether a declared command is a single PHP tool invocation whose result this identity can describe.
     *
     * Only a plain `php`, `composer` or `vendor/bin/*` invocation qualifies; any shell control or substitution
     * character makes the command something else, which is always executed.
     */
    public static function isPhpCommand(string $command): bool
    {
        $command = trim($command);
        if ($command === '' || preg_match('/[;&|<>`$()\r\n\\\\]/', $command) === 1) {
            return false;
        }
        $program = explode(' ', $command, 2)[0];

        return $program === 'php'
            || $program === 'composer'
            || preg_match('~\A(?:\./)?vendor/bin/[A-Za-z0-9._-]+\z~', $program) === 1;
    }
}
