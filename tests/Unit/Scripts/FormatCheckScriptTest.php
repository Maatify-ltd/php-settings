<?php

declare(strict_types=1);

namespace Maatify\Settings\Tests\Unit\Scripts;

use Maatify\Settings\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The composite `composer format:check` gate must enforce PER Coding Style 3.1 §8
 * (attribute placement, indentation, and aligned `class` declaration) end-to-end.
 */
final class FormatCheckScriptTest extends TestCase
{
    private string $root;
    private string $package;

    protected function setUp(): void
    {
        $sourceRoot = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir() . '/settings-fmt-' . bin2hex(random_bytes(4));
        $this->package = $this->root . '/package';

        foreach (['scripts/lib', 'src', 'tests', 'examples'] as $dir) {
            mkdir($this->package . '/' . $dir, 0777, true);
        }

        copy($sourceRoot . '/composer.json', $this->package . '/composer.json');
        copy($sourceRoot . '/.php-cs-fixer.php', $this->package . '/.php-cs-fixer.php');
        copy($sourceRoot . '/scripts/verify-per-cs-3-1.php', $this->package . '/scripts/verify-per-cs-3-1.php');
        copy($sourceRoot . '/scripts/lib/PerCs31Verifier.php', $this->package . '/scripts/lib/PerCs31Verifier.php');
        symlink($sourceRoot . '/vendor', $this->package . '/vendor');
    }

    protected function tearDown(): void
    {
        ProcessRunner::run(['rm', '-rf', $this->root], null, ['PATH' => (string) getenv('PATH')]);
    }

    /** @return array<string, array{string}> */
    public static function conformingFixtures(): array
    {
        return [
            'indented attribute and aligned class inside a method' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            #[Marker]\n            class {};\n    }\n}\n",
            ],
            'multiple attributes and aligned readonly class' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            #[First]\n            #[Second]\n            readonly class {};\n    }\n}\n",
            ],
        ];
    }

    #[DataProvider('conformingFixtures')]
    public function testComposerFormatCheckAcceptsConformingAnonymousClassAttributes(string $code): void
    {
        file_put_contents($this->package . '/src/Sample.php', $code);

        $result = $this->runFormatCheck();

        self::assertSame(0, $result['status'], $result['stdout'] . "\n" . $result['stderr']);
    }

    /** @return array<string, array{string, string}> */
    public static function nonConformingFixtures(): array
    {
        return [
            'attribute aligned with return new instead of indented' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n        #[Marker]\n        class {};\n    }\n}\n",
                '8 attributes of an anonymous class must be indented one level',
            ],
            'class aligned with return new while attribute is indented' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            #[Marker]\n        class {};\n    }\n}\n",
                '8 anonymous class declaration must be aligned with its attributes',
            ],
            'class on the same line as the attribute' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            #[Marker] class {};\n    }\n}\n",
                '8 anonymous class declaration must start on a new line',
            ],
            'attribute on the same line as new' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new #[Marker]\n            class {};\n    }\n}\n",
                '8 attributes of an anonymous class must start on the line after new',
            ],
            'blank line between new and attribute' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n\n            #[Marker]\n            class {};\n    }\n}\n",
                '8 attributes of an anonymous class must start on the line immediately after new',
            ],
            'comment line between new and attribute' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            // comment\n            #[Marker]\n            class {};\n    }\n}\n",
                '8 attributes of an anonymous class must start on the line immediately after new',
            ],
            'blank line between attribute and class declaration' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            #[Marker]\n\n            class {};\n    }\n}\n",
                '8 anonymous class declaration must start on the line immediately after the final attribute',
            ],
            'comment line between attribute and class declaration' => [
                "<?php\n\ndeclare(strict_types=1);\n\nfinal class Sample\n{\n    public function anonymous(): object\n    {\n        return new\n            #[Marker]\n            // comment\n            class {};\n    }\n}\n",
                '8 anonymous class declaration must start on the line immediately after the final attribute',
            ],
        ];
    }

    #[DataProvider('nonConformingFixtures')]
    public function testComposerFormatCheckRejectsNonConformingAnonymousClassAttributes(string $code, string $expectedError): void
    {
        file_put_contents($this->package . '/src/Sample.php', $code);

        $result = $this->runFormatCheck();

        self::assertNotSame(0, $result['status'], 'Expected composer format:check to fail.');
        self::assertStringContainsString($expectedError, $result['stderr']);
    }

    /** @return array{status: int, stdout: string, stderr: string} */
    private function runFormatCheck(): array
    {
        return ProcessRunner::run(
            ['composer', 'format:check'],
            $this->package,
            ['PATH' => (string) getenv('PATH'), 'HOME' => $this->root],
        );
    }
}
