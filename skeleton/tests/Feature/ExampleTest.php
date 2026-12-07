<?php

declare(strict_types=1);

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     *
     * Since Phase 1 task T5 this is also the proof that the central side is
     * unaffected by the host rule: a relative URI is resolved against APP_URL,
     * which phpunit.xml sets to http://ots.test, so the request lands on the
     * central host. On any other host it would get the neutral not-found page.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }
}
