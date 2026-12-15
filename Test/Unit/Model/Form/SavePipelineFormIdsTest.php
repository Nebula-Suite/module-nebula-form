<?php

declare(strict_types=1);

namespace Nebula\Form\Test\Unit\Model\Form;

use PHPUnit\Framework\TestCase;

/**
 * Every form id a controller hands to SavePipeline::around() must be a form
 * that exists.
 *
 * The id is what the `nebula_form_save_before` / `_after` events carry, and
 * what an observer keys on. Two controllers named forms that did not exist
 * (`rating_edit` for `review_rating_edit`, `custom_variable_edit` for
 * `variable_edit`), so an observer written against the definition's own id
 * never fired for those saves and nothing said so — the save itself works
 * either way, which is exactly why this needs a pin rather than a test of the
 * save.
 *
 * Repository-wide on purpose, like the POST-only pin: the next entity-specific
 * save controller gets the same check for free.
 */
class SavePipelineFormIdsTest extends TestCase
{
    public function testEveryPipelineFormIdNamesAnExistingDefinition(): void
    {
        $root = dirname(__DIR__, 6);

        $ids = [];
        foreach (['form', 'form_eav'] as $kind) {
            foreach (glob($root . '/src/*/view/adminhtml/' . $kind . '/*.json') ?: [] as $file) {
                $decoded = json_decode((string) file_get_contents($file), true);
                if (is_array($decoded) && isset($decoded['id']) && is_string($decoded['id'])) {
                    $ids[$decoded['id']] = true;
                }
            }
        }
        self::assertNotEmpty($ids, 'No form definitions found under src/*/view/adminhtml — wrong root?');

        $problems = [];
        $literals = 0;
        foreach ($this->controllers($root) as $file) {
            $source = (string) file_get_contents($file);
            if (!preg_match_all("/savePipeline->around\\(\\s*'([a-z0-9_]+)'/", $source, $matches)) {
                continue;
            }
            foreach ($matches[1] as $formId) {
                $literals++;
                if (!isset($ids[$formId])) {
                    $problems[] = substr($file, strlen($root) + 1) . ' passes "' . $formId . '"';
                }
            }
        }

        self::assertGreaterThan(0, $literals, 'No SavePipeline::around() literal found — the pattern or the callers moved.');
        self::assertSame(
            [],
            $problems,
            "SavePipeline::around() called with a form id no definition declares:\n  " . implode("\n  ", $problems)
        );
    }

    /**
     * @return list<string>
     */
    private function controllers(string $root): array
    {
        $files = [];
        foreach (glob($root . '/src/*/Controller', GLOB_ONLYDIR) ?: [] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $info) {
                if ($info->isFile() && $info->getExtension() === 'php') {
                    $files[] = $info->getPathname();
                }
            }
        }
        sort($files);

        return $files;
    }
}
