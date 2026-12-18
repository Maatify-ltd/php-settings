<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Docs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mechanical checks of the release-facing consumer documentation required by
 * `std-library-presentation` 7.1.0: the files exist, the README follows the template, the badges
 * match the package's real publication state, every link resolves, `llms.txt` has the required
 * shape and the guide's capability map reaches an example for every capability.
 */
final class ConsumerDocumentationTest extends TestCase
{
    private const REQUIRED_FILES = [
        'README.md',
        'SETTINGS_PACKAGE_REFERENCE.md',
        'CHANGELOG.md',
        'SECURITY.md',
        'CONTRIBUTING.md',
        'CODE_OF_CONDUCT.md',
        'LICENSE',
        'composer.json',
        'llms.txt',
        'docs/guides/USAGE_GUIDE.md',
    ];

    /** Durable consumer documents whose links must resolve. */
    private const LINKED_DOCUMENTS = [
        'README.md',
        'SETTINGS_PACKAGE_REFERENCE.md',
        'CHANGELOG.md',
        'SECURITY.md',
        'CONTRIBUTING.md',
        'CODE_OF_CONDUCT.md',
        'docs/guides/USAGE_GUIDE.md',
    ];

    /** @return array<string, array{string}> */
    public static function requiredFiles(): array
    {
        $cases = [];
        foreach (self::REQUIRED_FILES as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    #[DataProvider('requiredFiles')]
    public function testEveryReleaseFacingFileExists(string $file): void
    {
        self::assertFileExists(self::absolute($file));
    }

    public function testRootExamplesExist(): void
    {
        self::assertNotSame([], self::examples(), 'The package must ship root examples.');
    }

    public function testDurableDocumentationIsWrittenInEnglish(): void
    {
        $files = [...self::REQUIRED_FILES, ...array_map(static fn(string $path): string => 'examples/' . basename($path), self::examples())];
        foreach ($files as $file) {
            if (!is_file(self::absolute($file)) || $file === 'LICENSE' || $file === 'composer.json') {
                continue;
            }
            self::assertSame(0, preg_match('/[\x{0600}-\x{06FF}]/u', self::read($file)), $file . ' contains Arabic script; durable documentation is English by default.');
        }
        foreach (['CUSTOM_TYPES.md', 'ENUM_USAGE.md'] as $legacy) {
            self::assertFileDoesNotExist(self::absolute($legacy), $legacy . ' is folded into the Usage Guide.');
        }
    }

    public function testReadmeFollowsTheHeaderTemplateAndSectionOrder(): void
    {
        $readme = self::read('README.md');

        self::assertStringStartsWith("<div align=\"center\">\n\n# Settings\n", $readme);
        self::assertStringContainsString('https://www.maatify.dev/company-profile/maatify_logo_white.svg', $readme);
        self::assertStringContainsString('https://www.maatify.dev/company-profile/maatify_logo_dark.svg', $readme);
        self::assertMatchesRegularExpression('/<\/div>\n\n---\n/', $readme);

        $order = ['## Key Features', '## Requirements', '## Installation', '## Quick Usage', '## Public Runtime API', '## Documentation', '## Quality Status', '## Development', '## License', '## Author'];
        $previous = -1;
        foreach ($order as $heading) {
            $position = strpos($readme, "\n" . $heading . "\n");
            self::assertNotFalse($position, $heading . ' is missing');
            self::assertGreaterThan($previous, $position, $heading . ' is out of order');
            $previous = $position;
        }
    }

    public function testReadmeBadgeRowsFollowTheCanonicalOrder(): void
    {
        $lines = array_values(array_filter(
            explode("\n", self::read('README.md')),
            static fn(string $line): bool => str_starts_with($line, '[!['),
        ));

        self::assertCount(3, $lines, 'The README has exactly three badge rows.');
        self::assertStringContainsString('[![Status]', $lines[0]);
        self::assertStringContainsString('[![Version]', $lines[0]);
        self::assertStringContainsString('[![PHP]', $lines[0]);
        self::assertStringContainsString('[![License]', $lines[0]);
        self::assertStringContainsString('[![PHPStan Level Max]', $lines[0]);
        self::assertStringNotContainsString('Maatify Ecosystem', $lines[0], 'Section 8.3: the ecosystem badge belongs to row 2.');

        $packagistPos = strpos($lines[1], '[![Packagist]');
        $monthlyPos = strpos($lines[1], '[![Monthly Downloads]');
        $totalPos = strpos($lines[1], '[![Total Downloads]');
        $ecosystemPos = strpos($lines[1], '[![Maatify Ecosystem]');
        self::assertNotFalse($packagistPos, 'Section 8.3: row 2 must include the Packagist registry badge.');
        self::assertNotFalse($monthlyPos, 'Section 8.3: row 2 must include the monthly downloads badge.');
        self::assertNotFalse($totalPos, 'Section 8.3: row 2 must include the total downloads badge.');
        self::assertNotFalse($ecosystemPos, 'Section 8.3: row 2 must include the Maatify Ecosystem badge.');
        self::assertLessThan($monthlyPos, $packagistPos);
        self::assertLessThan($totalPos, $monthlyPos);
        self::assertLessThan($ecosystemPos, $totalPos);

        self::assertStringContainsString('[![Usage Guide]', $lines[2]);
        self::assertStringNotContainsString('Maatify Ecosystem', $lines[2]);
    }

    public function testReadDocumentationDoesNotPromiseDatabaseAccessForEveryRepository(): void
    {
        $readme = self::read('README.md');
        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        self::assertStringNotContainsString('each call queries the database', $readme);
        self::assertStringNotContainsString('every read queries the database', $guide);
        self::assertStringContainsString('each read calls the configured repository', $readme);
        self::assertStringContainsString('each read calls the configured repository', $guide);
        self::assertStringContainsString('no cache inside the service', $guide);
    }

    /** @return array<string, array{string}> */
    public static function databaseExamples(): array
    {
        return [
            '01' => ['examples/01-read-values.php'],
            '02' => ['examples/02-update-values.php'],
            '03' => ['examples/03-list-and-search.php'],
            '04' => ['examples/04-custom-type.php'],
        ];
    }

    #[DataProvider('databaseExamples')]
    public function testDatabaseExamplesRequireAnEmptyTableAndNeverReplaceRows(string $example): void
    {
        $source = self::read($example);

        self::assertStringContainsString('requires an empty settings table', $source);
        self::assertStringNotContainsString('REPLACE INTO', $source, 'REPLACE deletes and re-creates an existing row.');
        self::assertStringContainsString('INSERT INTO `maa_settings_settings`', $source);
        self::assertStringNotContainsString('works next to real settings', $source);
    }

    public function testThePackageReferenceDoesNotClaimToBeNetworkFree(): void
    {
        $reference = self::read('SETTINGS_PACKAGE_REFERENCE.md');

        self::assertStringNotContainsString('makes no network calls', $reference, 'PDO may reach a database server over TCP.');
        self::assertStringContainsString('no HTTP requests or other external integrations beyond the configured database connection', $reference);
    }

    public function testTheUsageGuideScopesListBehaviorToEachRepository(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');
        $section = substr($guide, (int) strpos($guide, '## List and search settings'));
        $section = substr($section, 0, (int) strpos($section, "\n## ", 5));

        self::assertStringContainsString('PDO repository', $section);
        self::assertStringContainsStringIgnoringCase('in-memory double', $section);
        self::assertStringContainsString('LogicException', $section, 'The double rejects filters; the list contract must say so.');
        self::assertStringNotContainsString('Boundary:** the search matches the key or the administrator note', $section, 'The PDO behavior must not read as the general contract.');
    }

    public function testReadmeBadgesMatchThePublishedReleaseCandidateState(): void
    {
        $readme = self::read('README.md');

        self::assertStringContainsString('[![Status](https://img.shields.io/badge/Status-Release%20Candidate-blue)](CHANGELOG.md)', $readme);
        self::assertStringContainsString('[![Version](https://img.shields.io/badge/Version-1.0.0--rc.1-blue)](https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1)', $readme);
        self::assertStringContainsString('[![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE)', $readme);
        self::assertStringContainsString('[![Packagist](https://img.shields.io/badge/Registry-Packagist-F28D1A)](https://packagist.org/packages/maatify/php-settings)', $readme);
        self::assertStringContainsString('https://img.shields.io/packagist/dm/maatify/php-settings', $readme);
        self::assertStringContainsString('https://img.shields.io/packagist/dt/maatify/php-settings', $readme);
        self::assertStringContainsString('[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)', $readme);
        self::assertMatchesRegularExpression('/\[!\[PHP\]\(https:\/\/img\.shields\.io\/badge\/PHP-[^)]+-8892BF\)\]\(composer\.json\)/', $readme);

        self::assertStringNotContainsString('Status-Development-', $readme);
        self::assertStringNotContainsString('Status-Stable-', $readme);
        self::assertStringNotContainsString('Unpublished%20at%20Qualification', $readme);
        self::assertStringNotContainsString('Latest%20Version', $readme, 'Section 8.1(B): pre-release version must not be labeled Latest Version.');
        self::assertStringNotContainsString('for-the-badge', $readme, 'The README default badge style is the small Shields style.');
        self::assertStringNotContainsString('img.shields.io/packagist/php-v', $readme, 'PHP badge must use repository-local truth, not Packagist.');
        self::assertStringNotContainsString('img.shields.io/packagist/l/', $readme, 'License badge must use repository-local truth, not Packagist.');
        self::assertStringNotContainsString('img.shields.io/packagist/v/', $readme, 'Pre-release version badge must not use Packagist stable/latest endpoint.');
    }

    public function testReadmePresentsPublishedReleaseCandidateInstallationWithoutStableClaim(): void
    {
        $readme = self::read('README.md');

        self::assertStringContainsString('https://packagist.org/packages/maatify/php-settings', $readme);
        self::assertStringContainsString('https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1', $readme);
        self::assertStringContainsString('composer require maatify/php-settings:1.0.0-rc.1', $readme);
        self::assertStringContainsString('No Stable release is published yet', $readme);
        self::assertStringNotContainsString('Publication State at qualification', $readme);
        self::assertStringNotContainsString('Development availability at qualification', $readme);
        self::assertStringNotContainsString('only after `1.0.0-rc.1` is externally published', $readme);
        self::assertStringNotContainsString('not published to Packagist yet', $readme);
        self::assertDoesNotMatchRegularExpression(
            '/composer\s+require\s+maatify\/php-settings(?!:1\.0\.0-rc\.1\b)/',
            $readme,
            'No unqualified, dev-main, or wrong-target install command may appear.',
        );
    }

    public function testReadmeLicenseSectionStatesTheProprietaryAuthorizationModel(): void
    {
        $license = substr(self::read('README.md'), (int) strpos(self::read('README.md'), "\n## License\n"));

        self::assertStringContainsString('This package is proprietary. Obtain written authorization before use by', $license);
        self::assertStringContainsString('[support@maatify.dev](mailto:support@maatify.dev)', $license);
        self::assertStringContainsString('Maatify Ltd.', $license);
        self::assertStringContainsString('[LICENSE](LICENSE)', $license);
    }

    public function testReadmeEndsWithTheCanonicalAuthorBlockAndFooter(): void
    {
        $readme = self::read('README.md');

        self::assertStringContainsString("## Author\n\nEngineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>\nBackend Lead & Technical Architect<br>\n[https://www.maatify.dev](https://www.maatify.dev)\n", $readme);
        self::assertStringEndsWith("---\n\n<div align=\"center\">\n\n[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)\n\n</div>\n", $readme);
    }

    /** @return array<string, array{string, string}> */
    public static function governanceFiles(): array
    {
        return [
            'SECURITY.md' => ['SECURITY.md', '# Security Policy'],
            'CODE_OF_CONDUCT.md' => ['CODE_OF_CONDUCT.md', '# Code of Conduct — maatify/php-settings'],
        ];
    }

    #[DataProvider('governanceFiles')]
    public function testGovernanceFilesStartWithTheTwoIdentityBadges(string $file, string $heading): void
    {
        $expected = $heading . "\n\n"
            . "[![Maatify PHP Settings](https://img.shields.io/badge/Maatify-PHP_Settings-blue?style=for-the-badge)](https://github.com/Maatify-ltd/php-settings)\n"
            . "[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-9C27B0?style=for-the-badge)](https://github.com/Maatify-ltd)\n";

        self::assertStringStartsWith($expected, self::read($file));
        self::assertSame(2, substr_count(self::read($file), 'img.shields.io'), 'No third badge without a documented decision.');
    }

    public function testSecurityPolicySeparatesPublishedReleaseCandidateFromSupportedStableLines(): void
    {
        $security = self::read('SECURITY.md');

        self::assertStringContainsString('1.0.0-rc.1', $security);
        self::assertStringContainsString('Published pre-release:', $security);
        self::assertStringContainsString('no supported Stable release line', $security);
        self::assertStringContainsString('A Release Candidate does not establish a supported Stable release line.', $security);
        self::assertStringContainsString('mailto:support@maatify.dev', $security);
        self::assertStringNotContainsString('Publication State at qualification', $security);
        self::assertStringNotContainsString('no release candidate is published yet', $security);
        self::assertStringNotContainsString('actively supported release line', $security);
    }

    public function testChangelogRecordsTheDatedPublishedReleaseCandidateAndReleaseLink(): void
    {
        $changelog = self::read('CHANGELOG.md');

        self::assertMatchesRegularExpression('/^## \[1\.0\.0-rc\.1\] - 2026-12-18$/m', $changelog, 'Published RC section must carry its actual Packagist publication date.');
        self::assertStringContainsString('[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1', $changelog);
        self::assertStringNotContainsString('Publication State at qualification', $changelog);
        self::assertStringNotContainsString('## [Unreleased]', $changelog);
        self::assertStringNotContainsString('/compare/', $changelog);
        self::assertStringContainsString('keepachangelog.com', $changelog);
    }

    public function testLlmsTxtFollowsTheRequiredStructure(): void
    {
        $llms = self::read('llms.txt');
        $lines = explode("\n", rtrim($llms, "\n"));

        self::assertMatchesRegularExpression('/^# .+/', $lines[0]);
        self::assertSame(1, preg_match_all('/^# /m', $llms), 'Exactly one H1.');
        self::assertMatchesRegularExpression('/^> .+/m', $llms);
        self::assertStringContainsString('Visible in repository != supported consumer contract', $llms);
        self::assertLessThan(60, count($lines), 'llms.txt is a map, not the territory.');

        $firstSection = strpos($llms, "\n## ");
        self::assertNotFalse($firstSection);
        self::assertStringNotContainsString("\n### ", substr($llms, 0, $firstSection), 'No headings before the link sections.');

        foreach (['README.md', 'SETTINGS_PACKAGE_REFERENCE.md', 'docs/guides/USAGE_GUIDE.md', 'examples/'] as $primary) {
            self::assertStringContainsString('](' . $primary . ')', $llms, $primary . ' must be linked.');
        }
        foreach (['AGENTS.md', '](src/', '](tests/', 'php-engineering-standards', 'docs/decisions'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $llms, $forbidden . ' is not consumer documentation.');
        }
        foreach (explode("\n", $llms) as $line) {
            if (str_starts_with($line, '- ')) {
                self::assertMatchesRegularExpression('/^- \[[^\]]+\]\([^)]+\): .+/', $line, 'Every list item is a described Markdown link.');
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function linkedDocuments(): array
    {
        $cases = [];
        foreach ([...self::LINKED_DOCUMENTS, 'llms.txt'] as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    #[DataProvider('linkedDocuments')]
    public function testEveryRelativeLinkAndAnchorResolves(string $file): void
    {
        $content = self::read($file);
        self::assertNotSame('', $content, $file . ' is empty');
        $directory = dirname(self::absolute($file));

        preg_match_all('/\]\(([^)\s]+)\)/', $content, $matches);
        foreach ($matches[1] as $link) {
            if (preg_match('/^(https?:|mailto:)/', $link) === 1) {
                continue;
            }
            $path = $link;
            $anchor = null;
            if (str_contains($link, '#')) {
                [$path, $anchor] = explode('#', $link, 2);
            }
            $target = $path === '' ? self::absolute($file) : $directory . '/' . $path;
            self::assertFileExists($target, $file . ' links to a missing path: ' . $link);

            if ($anchor !== null && is_file($target) && str_ends_with($target, '.md')) {
                self::assertContains($anchor, self::anchors((string) file_get_contents($target)), $file . ' links to a missing anchor: ' . $link);
            }
        }
    }

    public function testUsageGuideExplainsFitAndMapsEveryCapabilityToAWalkthroughAndAnExample(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        foreach (['## When to use this package', '## Requirements', '## Non-goals', '## Capability map'] as $heading) {
            self::assertStringContainsString("\n" . $heading . "\n", $guide, $heading);
        }
        self::assertStringContainsString('Input → Public Call → Result → Boundary', $guide);

        $map = substr($guide, (int) strpos($guide, "\n## Capability map\n"));
        $rows = array_filter(explode("\n", $map), static fn(string $line): bool => str_starts_with($line, '| ') && !str_contains($line, '---') && !str_contains($line, 'Capability |'));
        self::assertGreaterThanOrEqual(5, count($rows), 'The map must cover every material capability.');

        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/\]\(#[a-z0-9-]+\)/', $row, 'Each capability links to a walkthrough: ' . $row);
            self::assertMatchesRegularExpression('/\]\(\.\.\/\.\.\/examples\/[0-9]{2}-[a-z0-9-]+\.php\)/', $row, 'Each capability links to an example: ' . $row);
        }
        foreach (self::examples() as $example) {
            self::assertStringContainsString('examples/' . basename($example), $guide, basename($example) . ' is not reachable from the guide.');
        }
    }

    public function testExamplesUseTheProductionAutoloadAndThePublicApiOnly(): void
    {
        foreach (self::examples() as $example) {
            $code = (string) file_get_contents($example);
            $name = basename($example);

            self::assertStringContainsString("require __DIR__ . '/../vendor/autoload.php';", $code, $name . ' must use the Composer autoloader.');
            self::assertStringNotContainsString('Maatify\\Settings\\Tests\\', $code, $name);
            self::assertDoesNotMatchRegularExpression('/require(_once)?\s+[^;]*src\//', $code, $name . ' must not include source files directly.');
        }
    }

    public function testPackageReferenceUsageGuideAndLlmsTxtReflectPublishedReleaseCandidateState(): void
    {
        $reference = self::read('SETTINGS_PACKAGE_REFERENCE.md');

        self::assertStringContainsString('1.0.0-rc.1', $reference);
        self::assertStringContainsString('https://packagist.org/packages/maatify/php-settings', $reference);
        self::assertStringContainsString('https://github.com/Maatify-ltd/php-settings/releases/tag/v1.0.0-rc.1', $reference);
        self::assertStringContainsString('No Stable release is published yet', $reference);
        self::assertStringNotContainsString('Publication State at qualification', $reference);
        self::assertStringNotContainsString('`dev-main`', $reference);
        self::assertStringNotContainsString('no version is externally resolvable yet', $reference);
        self::assertStringNotContainsString('The package is in development and is not published.', $reference);
        self::assertStringNotContainsString('$container->get', $reference, 'The package ships no container; examples must not assume one.');

        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        self::assertStringContainsString('1.0.0-rc.1', $guide);
        self::assertStringContainsString('https://packagist.org/packages/maatify/php-settings', $guide);
        self::assertStringContainsString('no Stable release or Stable support line is established', $guide);
        self::assertStringNotContainsString('Publication State at qualification', $guide);
        self::assertStringNotContainsString('`dev-main`', $guide);
        self::assertStringNotContainsString('The package is in development and is not published yet', $guide);

        $llms = self::read('llms.txt');

        self::assertStringContainsString('Release candidate `1.0.0-rc.1` is published on Packagist', $llms);
        self::assertStringContainsString('no Stable release or Stable support line is established', $llms);
        self::assertStringNotContainsString('is not published yet', $llms);
    }

    /** @return list<string> absolute paths of the root examples */
    private static function examples(): array
    {
        $files = glob(self::absolute('examples') . '/[0-9][0-9]-*.php');

        return $files === false ? [] : $files;
    }

    /** @return list<string> GitHub-style heading anchors of a Markdown document */
    private static function anchors(string $markdown): array
    {
        $anchors = [];
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^#{1,6}\s+(.+?)\s*$/', $line, $match) === 1) {
                $slug = strtolower((string) preg_replace('/[^\p{L}\p{N}\s-]/u', '', $match[1]));
                $anchors[] = (string) preg_replace('/\s+/', '-', trim($slug));
            }
        }

        return $anchors;
    }

    private static function absolute(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private static function read(string $relative): string
    {
        $content = file_get_contents(self::absolute($relative));
        if ($content === false) {
            self::fail('Cannot read ' . $relative);
        }

        return $content;
    }
}
