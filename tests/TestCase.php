<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Http;
use LaravelZero\Framework\Testing\TestCase as BaseTestCase;
use Tests\Support\TemporaryHome;

abstract class TestCase extends BaseTestCase
{
    /** The test's home folder (MCP_GATEWAY_HOME): a new temporary folder, removed after the test. */
    protected string $home;

    protected function setUp(): void
    {
        $this->home = TemporaryHome::use();

        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        TemporaryHome::forget();
    }
}
