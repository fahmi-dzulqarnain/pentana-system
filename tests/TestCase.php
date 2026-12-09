<?php

namespace Tests;

use App\Notifications\Channels\ResilientFcmChannel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Static per-process "Firebase is down" flag: never let it leak between tests.
        ResilientFcmChannel::resetTransport();

        // Password::defaults() checks Have I Been Pwned; never call it from tests. An empty range
        // means "not breached", and a test that needs a breached password fakes its own.
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
    }
}
