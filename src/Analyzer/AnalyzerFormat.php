<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** The output formats an analyzer in init.json can name. */
enum AnalyzerFormat: string
{
    case Lines = 'lines';
    case PhpStanJson = 'phpstan-json';
    case EslintJson = 'eslint-json';
    case Checkstyle = 'checkstyle';
    case Sarif = 'sarif';

    public function output(): AnalyzerOutput
    {
        return match ($this) {
            self::Lines => new LineOutput(),
            self::PhpStanJson => new PhpStanJsonOutput(),
            self::EslintJson => new EslintJsonOutput(),
            self::Checkstyle => new CheckstyleOutput(),
            self::Sarif => new SarifOutput(),
        };
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_map(static fn (self $format): string => $format->value, self::cases());
    }
}
