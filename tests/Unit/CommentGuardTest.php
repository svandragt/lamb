<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Holds src/ to the AGENTS.md comment rules: comment the constraint, not the changelog.
 *
 * Two checks, each a ratchet over a baseline of the files not yet trimmed:
 *  - no comment cites an issue or PR number (`#123`); that history belongs in the
 *    commit message, where `git blame` finds it;
 *  - no docblock runs past MAX_PROSE_LINES of prose (tags excluded); a rationale
 *    that long explains a subsystem and belongs in its README.
 *
 * A baseline entry must match the file exactly, so trimming a file means lowering
 * (or deleting) its entry, and a file not listed must have none. Entries for
 * files that are absent (CI's without-module jobs delete modules) are skipped.
 */
class CommentGuardTest extends TestCase
{
    private const MAX_PROSE_LINES = 20;

    /** File => comments citing an issue number. */
    private const ISSUE_REF_BASELINE = [
        'src/config.php' => 2,
        'src/constants.php' => 2,
        'src/http.php' => 2,
        'src/modules/micropub/micropub.php' => 11,
        'src/modules/network/ingest.php' => 3,
        'src/modules/network/network.php' => 1,
        'src/modules/network/status.php' => 2,
        'src/modules/webmention/webmention.php' => 5,
        'src/response.php' => 5,
        'src/response/auth.php' => 4,
        'src/response/feeds.php' => 4,
        'src/response/posts.php' => 2,
        'src/response/upload.php' => 2,
        'src/security.php' => 1,
        'src/theme.php' => 2,
        'src/theme/formatting.php' => 1,
        'src/themes/base/parts/login.php' => 1,
    ];

    /** File => docblocks longer than MAX_PROSE_LINES. */
    private const LONG_DOCBLOCK_BASELINE = [
        'src/LambDown.php' => 1,
        'src/config.php' => 1,
        'src/modules/known/known.php' => 1,
        'src/response/discovery.php' => 1,
        'src/theme/formatting.php' => 1,
    ];

    public function testNoNewIssueReferencesInComments(): void
    {
        $this->assertSame(
            $this->present(self::ISSUE_REF_BASELINE),
            $this->countPerFile(fn(array $token): int => $this->issueRefs($token[1])),
            'A comment cites an issue number. Move the history to the commit message; '
            . 'if you removed some, lower the file\'s ISSUE_REF_BASELINE entry.'
        );
    }

    public function testNoNewLongDocblocks(): void
    {
        $this->assertSame(
            $this->present(self::LONG_DOCBLOCK_BASELINE),
            $this->countPerFile(fn(array $token): int => (int) (
                $token[0] === T_DOC_COMMENT && $this->proseLines($token[1]) > self::MAX_PROSE_LINES
            )),
            sprintf(
                'A docblock has more than %d prose lines. Move subsystem rationale to the module README; '
                . 'if you trimmed one, lower the file\'s LONG_DOCBLOCK_BASELINE entry.',
                self::MAX_PROSE_LINES
            )
        );
    }

    public function testIssueRefsIgnoreCodeSpansAndEntities(): void
    {
        $this->assertSame(1, $this->issueRefs('// Fixed in #583.'));
        $this->assertSame(1, $this->issueRefs('// see issue #12'));
        $this->assertSame(0, $this->issueRefs('// `[#42](…)` and `&#039;`'));
        $this->assertSame(0, $this->issueRefs('// &amp;#039; or color #005cc5'));
    }

    public function testProseLinesSkipTagsAndDelimiters(): void
    {
        $doc = "/**\n * One.\n *\n * Two.\n * @param int \$a\n *        more\n * @return void\n */";
        $this->assertSame(2, $this->proseLines($doc));
    }

    /**
     * The baseline entries whose file exists.
     *
     * @param array<string, int> $baseline
     * @return array<string, int>
     */
    private function present(array $baseline): array
    {
        $root = dirname(__DIR__, 2);

        return array_filter($baseline, static fn(string $file): bool => is_file("$root/$file"), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Applies $count to every comment token in src/ and sums the result per file.
     *
     * @param callable(array{0: int, 1: string, 2: int}): int $count
     * @return array<string, int> Repo-relative path => total, nonzero entries only, sorted.
     */
    private function countPerFile(callable $count): array
    {
        $root = dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator("$root/src", \FilesystemIterator::SKIP_DOTS)
        );
        $totals = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $total = 0;
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $total += $count($token);
                }
            }
            if ($total > 0) {
                $totals[substr($file->getPathname(), strlen($root) + 1)] = $total;
            }
        }
        ksort($totals);

        return $totals;
    }

    /**
     * Counts `#123` issue references, skipping code spans, HTML entities and hex colours.
     */
    private function issueRefs(string $comment): int
    {
        $prose = (string) preg_replace('/`[^`]*`/', '', $comment);

        return (int) preg_match_all('/(?<![&;\w])#\d{1,5}\b/', $prose);
    }

    /**
     * Counts a docblock's prose lines: not blank, not a delimiter, not a tag or its continuation.
     */
    private function proseLines(string $docblock): int
    {
        $prose = 0;
        $inTag = false;
        foreach (explode("\n", $docblock) as $line) {
            $line = trim((string) preg_replace('#^\s*/?\*+/?#', '', $line));
            if (str_starts_with($line, '@')) {
                $inTag = true;
            }
            if ($line === '' || $line === '/' || $inTag) {
                continue;
            }
            $prose++;
        }

        return $prose;
    }
}
