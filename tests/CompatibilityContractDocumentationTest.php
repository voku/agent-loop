<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;

final class CompatibilityContractDocumentationTest extends TestCase
{
    public function testCompatibilityContractClassifiesAuthorityWorkingAndDerivedState(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__) . '/docs/compatibility.md');

        self::assertStringContainsString('durable authority', $document);
        self::assertStringContainsString('pruneable, resume-sensitive', $document);
        self::assertStringContainsString('derived/regenerable', $document);
        self::assertStringContainsString('LearningNote', $document);
        self::assertStringContainsString('learning_precedent', $document);
        self::assertStringContainsString('Silent reinterpretation', $document);
        self::assertStringContainsString('issue #328', $document);
    }

    public function testCompatibilityContractDoesNotBlessPrivateStorageOrCliProse(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__) . '/docs/compatibility.md');

        self::assertStringContainsString('Private artifact filenames', $document);
        self::assertStringContainsString('Human CLI prose is never a sibling-package API', $document);
        self::assertStringContainsString('must never salvage it by reconstructing', $document);
        self::assertStringContainsString('already-internal', $document);
    }

    public function testPhpClassesStayOutsideTheOnePointZeroPromise(): void
    {
        $document = (string) file_get_contents(dirname(__DIR__) . '/docs/compatibility.md');

        self::assertStringContainsString('No PHP class or method of `agent-loop` is part of the 1.0 promise', $document);
        self::assertStringContainsString('ships in a minor release', $document);
        self::assertStringNotContainsString('voku\\AgentLoop\\', $document);
        self::assertStringNotContainsString('stable candidate', $document);
    }

    public function testSecurityAndUpgradeDocumentsNameTheOnePointXRule(): void
    {
        foreach (['SECURITY.md', 'UPGRADING.md'] as $file) {
            $document = (string) file_get_contents(dirname(__DIR__) . '/' . $file);

            self::assertStringContainsString('the newest 1.x release', $document, $file);
            self::assertStringContainsString('](docs/compatibility.md)', $document, $file);
        }
    }
}
