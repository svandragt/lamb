<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * `.gitignore` ignores every directory under `src/modules/` except the modules
 * Lamb ships, so an author can keep a personal module in their clone without it
 * showing in `git status`. A shipped module missing its `!src/modules/<name>/`
 * line would be ignored too, and `git add` would refuse its new files.
 */
class PersonalModulesGitignoreGuardTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function gitignoreLines(): array
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/.gitignore');

        return array_map('trim', explode("\n", $text));
    }

    public function testUnknownModuleDirectoriesAreIgnored(): void
    {
        $this->assertContains('src/modules/*/', $this->gitignoreLines());
    }

    public function testEveryTrackedModuleIsUnignored(): void
    {
        $root = dirname(__DIR__, 2);
        $tracked = shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -- "src/modules/*/module.php" 2>/dev/null');
        if (!is_string($tracked) || trim($tracked) === '') {
            $this->markTestSkipped('Not a git checkout.');
        }

        $lines = $this->gitignoreLines();
        foreach (array_filter(explode("\n", trim($tracked))) as $file) {
            $name = basename(dirname($file));
            $this->assertContains("!src/modules/$name/", $lines, "Shipped module $name must be un-ignored in .gitignore.");
        }
    }
}
