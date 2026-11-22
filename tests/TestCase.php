<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests must never inherit a developer's local .env URL: all Seller
        // API traffic is faked against the v8 external API root.
        config([
            'connectix_bot.connectix.base_url' => 'https://seller-api.connectix.vip/externel/v1',
        ]);
    }
}
