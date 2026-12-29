<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class FatalErrorPageTest extends TestCase
{
    public function test_a_page_that_is_stopped_halfway_becomes_the_error_page_alone(): void
    {
        $program = new Process([PHP_BINARY, '-d', 'display_errors=0', base_path('tests/fixtures/fatal/run.php')], base_path(), [
            'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => config('app.key'), 'APP_RUNNING_IN_CONSOLE' => 'false', 'LOG_CHANNEL' => 'null', 'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'VIEW_COMPILED_PATH' => config('view.compiled'),
        ], timeout: 60);
        $program->run();
        $sent = $program->getOutput();

        $this->assertStringContainsString('Something went wrong on our side', $sent);
        $this->assertStringNotContainsString('THE-FOOTER-BEGINS', $sent);
        $this->assertStringNotContainsString('THE-PAGE', $sent);
        $this->assertSame(1, substr_count(strtolower($sent), '<!doctype'));
    }
}
