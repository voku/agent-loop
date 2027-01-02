<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// Git starts its maintenance in the background after a commit. It outlives the command and removes its lock file while
// a test deletes the same repository. Added to the settings the machine already passes this way, which stay as they are.
(static function (): void {
    $count = (int) getenv('GIT_CONFIG_COUNT');
    $settings = [];
    foreach (['maintenance.auto' => 'false', 'gc.auto' => '0'] as $key => $value) {
        $settings['GIT_CONFIG_KEY_' . $count] = $key;
        $settings['GIT_CONFIG_VALUE_' . $count] = $value;
        ++$count;
    }
    foreach ([...$settings, 'GIT_CONFIG_COUNT' => (string) $count] as $name => $value) {
        putenv($name . '=' . $value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
})();
