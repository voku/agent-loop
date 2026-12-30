<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Apply only explicitly accepted and provenance-checked setup fields. */
final readonly class InitApplyCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        try {
            foreach ($tokens as $token) {
                if (str_starts_with($token, '--answers=')) {
                    return $this->applyAnswers(substr($token, strlen('--answers=')), array_values(array_diff($tokens, [$token])));
                }
            }
            if (in_array('--accept=planning', $tokens, true)) {
                return $this->applyPlanning($tokens);
            }
            $options = $this->parse($tokens);
            $plan = (new InitPlanCommand($this->rootPath))->inspect($options['language']);
            if (!hash_equals($plan['evidence_sha256'], $options['evidence_sha256'])) {
                throw new RuntimeException('Setup evidence changed since review. Generate and review a new setup plan.');
            }

            $status = $options['yes']
                ? (new InitLanguageConfigWriter($this->rootPath))->apply($options['language'], $options['evidence_sha256'])
                : 'dry_run';

            echo json_encode([
                'status' => $status,
                'field' => 'prompting.language',
                'target' => '.agent-loop/init.json',
                'evidence_sha256' => $options['evidence_sha256'],
                'review_diffs' => $plan['review_diffs'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        } catch (InvalidArgumentException | JsonException | RuntimeException $exception) {
            fwrite(\STDERR, '[FAIL] setup apply: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * The project changes of a setup wizard's answers. A preview needs no evidence and prints the digest that `--yes`
     * then has to name, so only the exact result a person saw can be written.
     *
     * @param list<string> $tokens
     */
    private function applyAnswers(string $answersFile, array $tokens): int
    {
        $values = [];
        foreach ($tokens as $token) {
            [$name, $value] = [...explode('=', $token, 2), ''];
            if (!in_array($name, ['--evidence-sha256', '--accept', '--yes', '--dry-run'], true) || isset($values[$name])
                || ($name === '--accept' && $value !== 'answers') || (in_array($name, ['--yes', '--dry-run'], true) && $token !== $name)) {
                throw new InvalidArgumentException('With one --answers=<file> the options are --evidence-sha256, --accept=answers, --dry-run and --yes, each once.');
            }
            $values[$name] = $value;
        }
        $yes = isset($values['--yes']);
        if ($yes && (isset($values['--dry-run']) || !isset($values['--evidence-sha256'], $values['--accept']))) {
            throw new InvalidArgumentException('--yes needs --accept=answers and the --evidence-sha256 of the preview, and excludes --dry-run.');
        }
        $plan = (new InitAnswersPlan($this->rootPath))->inspect($answersFile);
        if (isset($values['--evidence-sha256']) && !hash_equals($plan['evidence_sha256'], $values['--evidence-sha256'])) {
            throw new RuntimeException('The setup config, the answers or the result changed since review; run the preview again.');
        }
        $status = $yes ? (new InitLanguageConfigWriter($this->rootPath))->applyAnswers($answersFile, $plan['evidence_sha256']) : 'dry_run';
        echo json_encode([
            'status' => $status,
            'field' => 'answers',
            'target' => '.agent-loop/init.json',
            'evidence_sha256' => $plan['evidence_sha256'],
            'changes' => $plan['changes'],
            'not_applied' => $plan['not_applied'],
            'instruction' => 'Review and commit .agent-loop/init.json: Contracts read the committed review, planning, workspace and approval settings.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        return 0;
    }

    /** @param list<string> $tokens */
    private function applyPlanning(array $tokens): int
    {
        $values = [];
        foreach ($tokens as $token) {
            if (in_array($token, ['--accept=planning', '--yes', '--dry-run'], true)) {
                if (isset($values[$token])) {
                    throw new InvalidArgumentException('Duplicate setup option.');
                }
                $values[$token] = true;
                continue;
            }
            if (preg_match('/\A--(planning-key|planning-value|evidence-sha256)=(.*)\z/', $token, $match) !== 1 || isset($values[$match[1]])) {
                throw new InvalidArgumentException('Unsupported planning setup option.');
            }
            $values[$match[1]] = $match[2];
        }
        if (!isset($values['planning-key'], $values['planning-value'], $values['evidence-sha256']) || (isset($values['--yes']) && isset($values['--dry-run']))) {
            throw new InvalidArgumentException('Planning key, value and evidence are required; choose either --yes or --dry-run.');
        }
        $key = $values['planning-key'];
        $value = $values['planning-value'];
        $digest = $values['evidence-sha256'];
        $plan = (new InitPlanCommand($this->rootPath))->inspectPlanning($key, $value);
        if (!hash_equals($plan['evidence_sha256'], $digest)) {
            throw new RuntimeException('Setup evidence changed since review. Generate and review a new setup plan.');
        }
        $status = isset($values['--yes']) ? (new InitLanguageConfigWriter($this->rootPath))->applyPlanning($key, $value, $digest) : 'dry_run';
        $configPath = $this->rootPath . '/.agent-loop/init.json';
        $warnings = (new InitConfigLoader($this->rootPath))->load($configPath)['warnings'];
        foreach ($warnings as $warning) {
            if (str_starts_with($warning, '[WARN] setup config: planning') && !str_starts_with($warning, '[WARN] setup config: planning.' . $key . ' ')) {
                fwrite(\STDERR, $warning . '; repair this before starting a governed Run.' . "\n");
            }
        }
        $content = is_file($configPath) ? file_get_contents($configPath) : false;
        $current = is_string($content) ? json_decode($content) : null;
        if ($key !== 'prose_review_profile' && ($current->planning->prose_review_profile ?? null) === 'manual' && !empty($current->review->required_reviewers)) {
            fwrite(\STDERR, '[WARN] planning.prose_review_profile manual conflicts with review.required_reviewers; committed planning recommendations will be unavailable until repaired.' . "\n");
        }
        echo json_encode(['status' => $status, 'field' => 'planning.' . $key, 'target' => '.agent-loop/init.json', 'review_diff' => $plan], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        return 0;
    }

    /**
     * @param list<string> $tokens
     * @return array{language: string, evidence_sha256: string, yes: bool}
     */
    private function parse(array $tokens): array
    {
        $options = [];
        $yes = false;
        $dryRun = false;
        foreach ($tokens as $token) {
            if ($token === '--yes' && !$yes) {
                $yes = true;

                continue;
            }
            if ($token === '--dry-run' && !$dryRun) {
                $dryRun = true;

                continue;
            }
            if (str_starts_with($token, '--language=') && !isset($options['language'])) {
                $options['language'] = substr($token, strlen('--language='));

                continue;
            }
            if (str_starts_with($token, '--evidence-sha256=') && !isset($options['evidence_sha256'])) {
                $options['evidence_sha256'] = substr($token, strlen('--evidence-sha256='));

                continue;
            }
            if ($token === '--accept=prompting.language' && !isset($options['accept'])) {
                $options['accept'] = true;

                continue;
            }

            throw new InvalidArgumentException('supported options are --language, --evidence-sha256, --accept=prompting.language, --dry-run and --yes.');
        }

        return $this->validatedOptions($options, $yes, $dryRun);
    }

    /**
     * @param array{language?: string, evidence_sha256?: string, accept?: true} $options
     * @return array{language: string, evidence_sha256: string, yes: bool}
     */
    private function validatedOptions(array $options, bool $yes, bool $dryRun): array
    {
        if ($yes && $dryRun) {
            throw new InvalidArgumentException('--yes and --dry-run are mutually exclusive.');
        }
        if (!isset($options['language'], $options['evidence_sha256'], $options['accept'])) {
            throw new InvalidArgumentException('language, evidence SHA-256, and explicit --accept=prompting.language are required.');
        }
        if (preg_match('/\A[a-f0-9]{64}\z/', $options['evidence_sha256']) !== 1) {
            throw new InvalidArgumentException('--evidence-sha256 must contain 64 lowercase hexadecimal characters.');
        }
        if (strlen($options['language']) > 35 || preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $options['language']) !== 1) {
            throw new InvalidArgumentException('--language must be a valid BCP 47 language tag.');
        }

        return [
            'language' => strtolower($options['language']),
            'evidence_sha256' => $options['evidence_sha256'],
            'yes' => $yes,
        ];
    }
}
