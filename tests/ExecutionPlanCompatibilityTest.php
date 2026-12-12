<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;

/**
 * #1518 slice 1: only a plan prepared for a Contract with a pre-review list freezes a validation policy and routes a
 * failed verify back to build. Every other plan, including plans persisted before the change, keeps its bytes, digest
 * and PASS-only verify.
 */
final class ExecutionPlanCompatibilityTest extends TestCase
{
    private const array POLICY = ['pre_review' => ['composer ci:fast'], 'acceptance' => ['composer install', 'composer ci']];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-plan-compat-' . bin2hex(random_bytes(5));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return iterable<string, array{string, string}> */
    public static function persistedPlans(): iterable
    {
        yield 'standard' => ['standard-plan-before-1518.json', 'standard'];
        yield 'hardened' => ['hardened-plan-before-1518.json', 'hardened'];
    }

    #[DataProvider('persistedPlans')]
    public function testPlanPersistedBeforeTheChangeLoadsWithUnchangedDigestAndPassOnlyVerify(string $fixture, string $profile): void
    {
        $bytes = file_get_contents(__DIR__ . '/fixtures/execution-plans/' . $fixture);
        self::assertIsString($bytes);
        $persisted = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);
        $store = new ExecutionPlanStore($this->root);
        mkdir(dirname($store->path('VER-1')), 0o775, true);
        file_put_contents($store->path('VER-1'), $bytes);

        $plan = $store->load('VER-1');

        self::assertSame($profile, $plan->profile->value);
        self::assertSame($persisted['digest'], $plan->digest());
        self::assertSame($bytes, CanonicalJson::pretty($plan->toArray()), 'the plan re-encodes to its exact persisted bytes');
        self::assertNull($plan->validationPolicy);
        self::assertSame([StageOutcome::PASS->value => null], $plan->stage('verify')->transitions);
        self::assertSame(['php -l src/Foo.php'], $plan->requiredValidation('pre-review-validation', ['php -l src/Foo.php']));
        self::assertSame(['php -l src/Foo.php'], $plan->requiredValidation('verify', ['php -l src/Foo.php']));
        $this->assertSameStagesAsThePreset($plan, ExecutionProfile::firstParty($plan->profile));
    }

    public function testContractWithoutPreReviewListPreparesAPlanWithoutValidationPolicy(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $fixture->enterWith(ExecutionProfileName::STANDARD);
            $store = new ExecutionPlanStore($fixture->root);
            $persistedBytes = file_get_contents($store->path('VER-1'));
            self::assertIsString($persistedBytes);
            $persisted = json_decode($persistedBytes, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($persisted);

            self::assertArrayNotHasKey('validation_policy', $persisted);
            $plan = $store->load('VER-1');
            self::assertNull($plan->validationPolicy);
            self::assertSame([StageOutcome::PASS->value => null], $plan->stage('verify')->transitions);
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{ExecutionProfile, non-empty-list<string>|null, non-empty-list<string>|null}> */
    public static function profiles(): iterable
    {
        yield 'surgical' => [ExecutionProfile::firstParty(ExecutionProfileName::SURGICAL), null, null];
        yield 'standard' => [ExecutionProfile::firstParty(ExecutionProfileName::STANDARD), null, null];
        yield 'hardened' => [ExecutionProfile::firstParty(ExecutionProfileName::HARDENED), null, null];
        yield 'standard with reviewers' => [ExecutionProfile::firstParty(ExecutionProfileName::STANDARD)->withReviewers(['security', 'correctness']), ['security', 'correctness'], null];
        yield 'hardened with required reviewers' => [ExecutionProfile::firstParty(ExecutionProfileName::HARDENED)->withRequiredReviewers(['security']), null, ['security']];
    }

    /**
     * @param non-empty-list<string>|null $reviewers
     * @param non-empty-list<string>|null $requiredReviewers
     */
    #[DataProvider('profiles')]
    public function testEveryProfileFreezesBothListsAndRoutesOnlyAFailedVerifyToBuild(ExecutionProfile $profile, ?array $reviewers, ?array $requiredReviewers): void
    {
        $without = $this->resolve($profile, null, $reviewers, $requiredReviewers);
        $with = $this->resolve($profile, self::POLICY, $reviewers, $requiredReviewers);

        self::assertArrayNotHasKey('validation_policy', $without->toArray());
        self::assertSame([StageOutcome::PASS->value => null], $without->stage('verify')->transitions);
        self::assertSame(self::POLICY, $with->toArray()['validation_policy']);
        self::assertSame([StageOutcome::PASS->value => null, StageOutcome::FAILED->value => 'build'], $with->stage('verify')->transitions);
        self::assertNotSame($without->digest(), $with->digest());
        foreach ($with->stages as $index => $stage) {
            if ($stage->id !== 'verify') {
                self::assertEquals($without->stages[$index], $stage, 'only verify changes: ' . $stage->id);
            }
        }
        self::assertSame(['composer ci:fast'], $with->requiredValidation('pre-review-validation', ['contract edit']));
        self::assertSame(['composer ci:fast'], $with->requiredValidation('pre-independent-validation', ['contract edit']));
        self::assertSame(['composer install', 'composer ci'], $with->requiredValidation('verify', ['contract edit']));
        // The profile itself is unchanged; only the plan resolved with the policy carries the route.
        $presetVerify = null;
        foreach ($profile->stages as $stage) {
            if ($stage->id === 'verify') {
                $presetVerify = $stage;
            }
        }
        self::assertInstanceOf(ExecutionStage::class, $presetVerify);
        self::assertSame([StageOutcome::PASS->value => null], $presetVerify->transitions);

        $store = new ExecutionPlanStore($this->root);
        mkdir(dirname($store->path('TEST-1518')), 0o775, true);
        file_put_contents($store->path('TEST-1518'), CanonicalJson::pretty($with->toArray()));
        $loaded = $store->load('TEST-1518');
        self::assertSame($with->digest(), $loaded->digest());
        self::assertSame(self::POLICY, $loaded->validationPolicy);
    }

    /** @return iterable<string, array{array<mixed>|string}> */
    public static function malformedPolicies(): iterable
    {
        yield 'not an object' => ['composer ci'];
        yield 'a list, not an object' => [['composer ci']];
        yield 'empty object' => [[]];
        yield 'missing acceptance' => [['pre_review' => ['composer ci:fast']]];
        yield 'unknown key' => [self::POLICY + ['prepare' => ['composer install']]];
        yield 'empty list' => [['pre_review' => [], 'acceptance' => ['composer ci']]];
        yield 'blank command' => [['pre_review' => [' '], 'acceptance' => ['composer ci']]];
        yield 'untrimmed command' => [['pre_review' => ['composer ci:fast '], 'acceptance' => ['composer ci']]];
        yield 'duplicate command' => [['pre_review' => ['composer ci:fast'], 'acceptance' => ['composer ci', 'composer ci']]];
        yield 'non-string command' => [['pre_review' => [1], 'acceptance' => ['composer ci']]];
        yield 'map instead of list' => [['pre_review' => ['a' => 'composer ci:fast'], 'acceptance' => ['composer ci']]];
    }

    /** @param array<mixed>|string $policy */
    #[DataProvider('malformedPolicies')]
    public function testMalformedValidationPolicyIsRefused(array|string $policy): void
    {
        $payload = $this->resolve(ExecutionProfile::firstParty(ExecutionProfileName::STANDARD), self::POLICY)->toArray();
        $payload['validation_policy'] = $policy;
        $this->persistWithRecomputedDigest($payload);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('validation_policy must be');
        (new ExecutionPlanStore($this->root))->load('TEST-1518');
    }

    /** #1724: the frozen remote acceptance coverage round-trips; a plan without it keeps exactly the POLICY payload. */
    public function testRemoteAcceptanceIsFrozenInsideTheValidationPolicyAndRoundTrips(): void
    {
        $remote = ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request', 'push'], 'covers' => ['composer install' => ['tests' => ['Install']], 'composer ci' => ['tests' => ['Run CI'], 'lint' => ['PHPStan', 'CS']]]];
        $profile = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD);
        $without = $this->resolve($profile, self::POLICY);
        $with = $this->resolve($profile, self::POLICY + ['remote_acceptance' => $remote]);

        self::assertNull($without->frozenRemoteAcceptance());
        self::assertSame(self::POLICY, $without->toArray()['validation_policy'], 'a plan without it keeps its payload');
        self::assertSame($remote, $with->frozenRemoteAcceptance());
        self::assertNotSame($without->digest(), $with->digest());
        self::assertEquals($without->stages, $with->stages, 'the coverage changes no stage');

        $store = new ExecutionPlanStore($this->root);
        mkdir(dirname($store->path('TEST-1518')), 0o775, true);
        file_put_contents($store->path('TEST-1518'), CanonicalJson::pretty($with->toArray()));
        $loaded = $store->load('TEST-1518');
        self::assertSame($with->digest(), $loaded->digest());
        // assertEquals: the persisted plan is canonical JSON, whose object keys (here job names) are sorted.
        self::assertEquals($remote, $loaded->frozenRemoteAcceptance());
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function malformedRemoteAcceptance(): iterable
    {
        $valid = ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request'], 'covers' => ['composer install' => ['tests' => ['Install']], 'composer ci' => ['tests' => ['Run CI']]]];
        yield 'not an object' => ['github_actions', 'must be an object'];
        yield 'unknown key' => [$valid + ['jobs' => []], 'exactly provider, workflow, events and covers'];
        yield 'other provider' => [['provider' => 'gitlab'] + $valid, 'provider must be github_actions'];
        yield 'workflow outside .github/workflows' => [['workflow' => 'ci.yml'] + $valid, 'workflow must name'];
        yield 'no events' => [['events' => []] + $valid, 'events must be'];
        yield 'covers a command not in the acceptance list' => [['covers' => ['composer ci' => ['tests' => ['Run CI']]]] + $valid, 'covers must name exactly the acceptance commands'];
        yield 'a job without steps' => [['covers' => ['composer install' => ['tests' => []], 'composer ci' => ['tests' => ['Run CI']]]] + $valid, 'covers.composer install.tests must be'];
        yield 'duplicate step' => [['covers' => ['composer install' => ['tests' => ['Install', 'Install']], 'composer ci' => ['tests' => ['Run CI']]]] + $valid, 'distinct'];
    }

    #[DataProvider('malformedRemoteAcceptance')]
    public function testMalformedRemoteAcceptanceIsRefused(mixed $remote, string $expected): void
    {
        $payload = $this->resolve(ExecutionProfile::firstParty(ExecutionProfileName::STANDARD), self::POLICY)->toArray();
        $payload['validation_policy'] = self::POLICY + ['remote_acceptance' => $remote];
        $this->persistWithRecomputedDigest($payload);

        try {
            (new ExecutionPlanStore($this->root))->load('TEST-1518');
            self::fail('a malformed remote acceptance coverage is refused');
        } catch (RuntimeException $refused) {
            self::assertStringStartsWith('Execution plan validation_policy.remote_acceptance ', $refused->getMessage());
            self::assertStringContainsString($expected, $refused->getMessage());
        }
    }

    public function testFailedVerifyRouteWithoutValidationPolicyIsRefused(): void
    {
        $payload = $this->resolve(ExecutionProfile::firstParty(ExecutionProfileName::STANDARD), self::POLICY)->toArray();
        unset($payload['validation_policy']);
        $this->persistWithRecomputedDigest($payload);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only an execution plan with a frozen validation policy routes a failed verify.');
        (new ExecutionPlanStore($this->root))->load('TEST-1518');
    }

    public function testValidationPolicyWithoutFailedVerifyRouteIsRefused(): void
    {
        $payload = $this->resolve(ExecutionProfile::firstParty(ExecutionProfileName::STANDARD), null)->toArray();
        $payload['validation_policy'] = self::POLICY;
        $this->persistWithRecomputedDigest($payload);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must route a failed verify to build');
        (new ExecutionPlanStore($this->root))->load('TEST-1518');
    }

    /**
     * @param array{pre_review: non-empty-list<string>, acceptance: non-empty-list<string>, remote_acceptance?: array{provider: string, workflow: string, events: non-empty-list<string>, covers: non-empty-array<string, non-empty-array<string, non-empty-list<string>>>}}|null $policy
     * @param non-empty-list<string>|null $reviewers
     * @param non-empty-list<string>|null $requiredReviewers
     */
    private function resolve(ExecutionProfile $profile, ?array $policy, ?array $reviewers = null, ?array $requiredReviewers = null): ExecutionPlan
    {
        return ExecutionPlan::resolve(
            $profile,
            'TEST-1518',
            'run:TEST-1518',
            1,
            ['path' => '.agent-loop/contracts/TEST-1518/contract.json', 'sha256' => 'sha256:' . str_repeat('1', 64)],
            str_repeat('2', 40),
            '2026-12-06T00:00:00+00:00',
            reviewers: $reviewers,
            requiredReviewers: $requiredReviewers,
            validationPolicy: $policy,
        );
    }

    /** @param array<string, mixed> $payload */
    private function persistWithRecomputedDigest(array $payload): void
    {
        unset($payload['digest']);
        $payload['digest'] = 'sha256:' . hash('sha256', CanonicalJson::pretty($payload));
        $store = new ExecutionPlanStore($this->root);
        mkdir(dirname($store->path('TEST-1518')), 0o775, true);
        file_put_contents($store->path('TEST-1518'), CanonicalJson::pretty($payload));
    }

    private function assertSameStagesAsThePreset(ExecutionPlan $plan, ExecutionProfile $preset): void
    {
        self::assertEquals($preset->stages, $plan->stages);
        self::assertEquals($preset->roles, $plan->roles);
    }
}
