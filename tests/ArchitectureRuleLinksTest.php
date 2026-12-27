<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Context\ArchitectureRules;

/** `itp-context-validate` accepts a rule whose document or test is gone, so the links are checked here. */
final class ArchitectureRuleLinksTest extends TestCase
{
    public function testEveryRuleNamesDocumentsAndChecksThatExist(): void
    {
        foreach (ArchitectureRules::cases() as $rule) {
            $definition = $rule->getDefinition();
            self::assertNotSame([], $definition->verifiedBy, $rule->name . ' names no check');
            foreach ($definition->verifiedBy as $check) {
                self::assertTrue(class_exists($check), $rule->name . ' names a check that does not exist: ' . $check);
            }
            foreach ($definition->refs as $reference) {
                self::assertFileExists(dirname(__DIR__) . '/' . $reference, $rule->name);
            }
        }
    }

    public function testEveryDecisionRecordIsLinkedByARule(): void
    {
        $references = array_merge(...array_map(static fn (ArchitectureRules $rule): array => $rule->getDefinition()->refs, ArchitectureRules::cases()));
        $records = array_map(static fn (string $path): string => 'docs/adr/' . basename($path), glob(dirname(__DIR__) . '/docs/adr/[0-9]*.md') ?: []);

        self::assertNotSame([], $records);
        self::assertSame([], array_values(array_diff($records, $references)), 'No rule links these records to code, so nobody who changes the code finds them.');
    }
}
