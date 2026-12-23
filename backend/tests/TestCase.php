<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\MaintenanceAllCompaniesFixtures;

abstract class TestCase extends BaseTestCase
{
    use MaintenanceAllCompaniesFixtures;

    protected function tearDown(): void
    {
        try {
            $this->cleanMaintenanceScopeFixtures();
        } finally {
            parent::tearDown();
        }
    }
}
