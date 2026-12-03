<?php

namespace Tests\Feature;

use Tests\Support\CatchBlocks;
use Tests\TestCase;

/**
 * A controller that catches every error and only answers the browser leaves nothing in the log, so a failure on
 * the server cannot be traced afterwards. Each catch-all must report(), log or rethrow.
 */
class ControllerErrorsAreReportedTest extends TestCase
{
    public function test_every_catch_all_in_a_controller_records_the_error(): void
    {
        $silent = [];
        foreach (CatchBlocks::controllerFiles(base_path()) as $file) {
            foreach (CatchBlocks::generic(file_get_contents($file)) as $block) {
                if (! $block['records']) {
                    $silent[] = str_replace(base_path() . '/', '', $file) . ':' . $block['line'];
                }
            }
        }

        $this->assertSame([], $silent);
    }
}
