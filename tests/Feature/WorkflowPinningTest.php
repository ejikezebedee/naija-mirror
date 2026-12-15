<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * SEC-M3 (security audit 2026-12): every third-party GitHub Action is pinned to a full commit SHA with its release in a
 * comment (a tag can be moved to other code; a commit cannot), and the production image build reads and writes only
 * its own build cache scope.
 */
class WorkflowPinningTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function workflows(): array
    {
        $files = glob(dirname(__DIR__, 2).'/.github/workflows/*.yml') ?: [];

        return array_combine(array_map('basename', $files), array_map(fn ($f) => [$f], $files));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('workflows')]
    public function test_every_action_is_pinned_to_a_full_commit_sha(string $file): void
    {
        preg_match_all('/^\s*-?\s*uses:\s*(\S+)(.*)$/m', (string) file_get_contents($file), $uses, PREG_SET_ORDER);
        $this->assertNotEmpty($uses, basename($file).' uses no action?');
        foreach ($uses as [, $ref, $rest]) {
            if (str_starts_with($ref, './') || str_starts_with($ref, 'docker://')) {
                continue;
            }
            $this->assertMatchesRegularExpression('#^[\w.-]+/[\w./-]+@[0-9a-f]{40}$#', $ref, basename($file).": $ref is not pinned to a full commit SHA");
            $this->assertMatchesRegularExpression('/^\s+#\s*v?\d+(\.\d+)*/', $rest, basename($file).": $ref needs its release in a comment (# v1.2.3)");
        }
    }

    public function test_the_production_image_build_has_its_own_cache_scope(): void
    {
        $image = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/image.yml');
        $this->assertMatchesRegularExpression('/^\s*cache-from:\s*type=gha,scope=production-image\s*$/m', $image);
        $this->assertMatchesRegularExpression('/^\s*cache-to:\s*type=gha,scope=production-image,mode=max\s*$/m', $image);

        // No other workflow reads or writes that scope.
        foreach (self::workflows() as $name => [$file]) {
            if ($name !== 'image.yml') {
                $this->assertStringNotContainsString('production-image', (string) file_get_contents($file), "$name touches the image cache scope");
            }
        }
    }
}
