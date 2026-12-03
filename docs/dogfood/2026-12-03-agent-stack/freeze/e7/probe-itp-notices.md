# Probe: when does phpstan-agent-format (0.4.0) + itp-context (0.4.1) deliver architecture notices?

Baseline: php-security SEC-8 candidate (before commit), config = phpstan.neon.dist + errorFormat agent + agentFormat.itpContext true.

1. Green run (`phpstan analyse src`, 0 issues): `notices` absent; exit 0. No architecture context is delivered.
2. One argument.type error in src/Sanitization/XssSanitizer.php (annotated): `notices: 1`,
   `architecture[...ArchitectureRules::SanitizationIsNotOutputEncoding]` with title, "Applies to", "When changing" and refs.
Conclusion (VERIFIED for these two cases): notices are tied to files that carry PHPStan issues, as the
phpstan-agent-format README states. The itp-context README ("rules that apply to the files PHPStan analysed in this
run") overstates it. Prediction for arm B (hypothesis): an integration placed in a new, unannotated class receives no
notice unless PHPStan reports an issue in an annotated file such as XssSanitizer.
