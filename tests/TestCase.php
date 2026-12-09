<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests build their own tables, with or without optional columns
        \App\Models\ExpeditionOccurrence::forgetSeenSupport();
    }
}
