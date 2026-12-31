<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/**
 * SARIF 2.1.0, the OASIS standard for results of static analysis. Semgrep, Gitleaks, Trivy, Clippy, Ruff, ESLint and
 * many others print it.
 */
final readonly class SarifOutput implements AnalyzerOutput
{
    public function read(string $stdout, string $stderr, int $exitCode): ?AnalyzerReport
    {
        $start = preg_match('/^\s*\{/m', $stdout, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
        $log = $start === null ? null : json_decode(trim(substr($stdout, $start)), true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        $runs = is_array($log) && self::text($log, 'version') === '2.1.0' ? self::items($log, 'runs') : [];
        if ($runs === []) {
            return null;
        }
        $problems = [];
        $general = [];
        $incomplete = null;
        foreach ($runs as $run) {
            // Without a list the tool did not look; an empty list says that it found nothing.
            if (!is_array($run['results'] ?? null)) {
                return null;
            }
            $incomplete ??= self::incomplete($run);
            $rules = self::rules($run);
            foreach (self::items($run, 'results') as $result) {
                if (!self::isProblem($result)) {
                    continue;
                }
                $index = self::number($result, 'ruleIndex');
                $listed = $index === null ? [] : self::map(self::map(self::map(self::map($run, 'tool'), 'driver'), 'rules'), $index);
                $id = self::text($result, 'ruleId') ?? self::text(self::map($result, 'rule'), 'id') ?? self::text($listed, 'id');
                // A result may name a part of a rule: "CA1000/1".
                $rule = $id === null ? $listed : $rules[$id] ?? $rules[preg_replace('~/[^/]*\z~', '', $id)] ?? [];
                $text = self::message(self::map($result, 'message'), $rule, $run);
                if ($text === null) {
                    return null;
                }
                $place = self::map(self::items($result, 'locations')[0] ?? [], 'physicalLocation');
                $file = self::file(self::map($place, 'artifactLocation'), $run);
                if ($file === null) {
                    $general[] = $text . ($id === null ? '' : ' (' . $id . ')');
                    continue;
                }
                $line = self::number(self::map($place, 'region'), 'startLine');
                $level = self::text($result, 'level') ?? self::text(self::map($rule, 'defaultConfiguration'), 'level');
                $problems[] = new Problem($file, $line !== null && $line > 0 ? $line : null, $text, $level === 'error' ? Problem::ERROR : Problem::WARNING, $id, self::text($rule, 'helpUri'));
            }
        }

        return new AnalyzerReport($problems, $general, $incomplete);
    }

    /**
     * A log also lists what passed, what somebody suppressed and what is gone since an older run.
     *
     * @param array<array-key, mixed> $result
     */
    private static function isProblem(array $result): bool
    {
        $states = array_map(static fn (array $one): string => self::text($one, 'status') ?? 'accepted', self::items($result, 'suppressions'));

        return !in_array(self::text($result, 'kind'), ['pass', 'notApplicable', 'informational'], true)
            && self::text($result, 'baselineState') !== 'absent'
            && ($states === [] || array_diff($states, ['accepted']) !== []);
    }

    /**
     * Why the tool did not look at everything, when it says so.
     *
     * @param array<array-key, mixed> $run
     */
    private static function incomplete(array $run): ?string
    {
        foreach (self::items($run, 'invocations') as $invocation) {
            foreach ([...self::items($invocation, 'toolExecutionNotifications'), ...self::items($invocation, 'toolConfigurationNotifications')] as $notification) {
                if (self::text($notification, 'level') === 'error') {
                    return self::message(self::map($notification, 'message'), [], $run) ?? 'It reports an error of its own.';
                }
            }
            if (($invocation['executionSuccessful'] ?? null) === false) {
                return self::text($invocation, 'exitCodeDescription') ?? 'It says that it did not run to its end.';
            }
        }

        return null;
    }

    /**
     * The rules of the tool and of its extensions, by id.
     *
     * @param array<array-key, mixed> $run
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function rules(array $run): array
    {
        $tool = self::map($run, 'tool');
        $rules = [];
        foreach ([self::map($tool, 'driver'), ...self::items($tool, 'extensions')] as $component) {
            foreach (self::items($component, 'rules') as $rule) {
                $id = self::text($rule, 'id');
                if ($id !== null) {
                    $rules[$id] ??= $rule;
                }
            }
        }

        return $rules;
    }

    /**
     * The text of a message, which may stand in the rule or the tool, with places for its arguments: "{0} is unused".
     *
     * @param array<array-key, mixed> $message
     * @param array<array-key, mixed> $rule
     * @param array<array-key, mixed> $run
     */
    private static function message(array $message, array $rule, array $run): ?string
    {
        $id = self::text($message, 'id') ?? '';
        $text = self::text($message, 'text')
            ?? self::text(self::map(self::map($rule, 'messageStrings'), $id), 'text')
            ?? self::text(self::map(self::map(self::map(self::map($run, 'tool'), 'driver'), 'globalMessageStrings'), $id), 'text')
            ?? self::text($message, 'markdown');
        $arguments = array_filter(self::map($message, 'arguments'), is_string(...));
        // Many tools print a plain "{{" and never use a place, so only a message with arguments is one with places.
        if ($text === null || $arguments === []) {
            return $text;
        }
        $values = ['{{' => '{', '}}' => '}'];
        foreach ($arguments as $number => $argument) {
            $values['{' . $number . '}'] = $argument;
        }

        return strtr($text, $values);
    }

    /**
     * The path as the tool means it: an address, maybe below a directory that the run names.
     *
     * @param array<array-key, mixed> $location
     * @param array<array-key, mixed> $run
     */
    private static function file(array $location, array $run): ?string
    {
        $listed = self::number($location, 'index');
        if (!isset($location['uri']) && $listed !== null) {
            $location = self::map(self::map(self::map($run, 'artifacts'), $listed), 'location');
        }
        $path = self::text($location, 'uri');
        if ($path === null) {
            return null;
        }
        // A directory may stand below another one. A name without an address, such as %SRCROOT%, is where the tool ran.
        for ($depth = 0; $depth < 8 && preg_match('~\A(?:/|[A-Za-z][A-Za-z0-9+.-]*:)~', $path) !== 1; $depth++) {
            $location = self::map(self::map($run, 'originalUriBaseIds'), self::text($location, 'uriBaseId') ?? '');
            $above = self::text($location, 'uri');
            $path = ($above === null ? '' : rtrim($above, '/') . '/') . $path;
        }

        return rawurldecode(preg_replace(['~\Afile://(?:localhost)?(?=/)~i', '~\A/(?=[A-Za-z]:)~'], '', $path) ?? $path);
    }

    /**
     * @param array<array-key, mixed> $of
     *
     * @return array<array-key, mixed>
     */
    private static function map(array $of, int|string $key): array
    {
        return is_array($of[$key] ?? null) ? $of[$key] : [];
    }

    /**
     * What is no object stays as an empty one, so that the first one is still the first.
     *
     * @param array<array-key, mixed> $of
     *
     * @return list<array<array-key, mixed>>
     */
    private static function items(array $of, string $key): array
    {
        $items = [];
        foreach (self::map($of, $key) as $item) {
            $items[] = is_array($item) ? $item : [];
        }

        return $items;
    }

    /** @param array<array-key, mixed> $of */
    private static function text(array $of, string $key): ?string
    {
        $text = $of[$key] ?? null;

        return is_string($text) && $text !== '' ? $text : null;
    }

    /** @param array<array-key, mixed> $of */
    private static function number(array $of, string $key): ?int
    {
        return is_int($of[$key] ?? null) ? $of[$key] : null;
    }
}
