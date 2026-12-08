<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/* Email is optional at sign-up: an account made without one signs in with
   its name and PIN instead. */
class SignUpWithoutEmailTest extends TestCase
{
    use RefreshDatabase;

    // Same constraint as AudiobookVisibilityTest: needs a throwaway MySQL database.
    protected function setUp(): void
    {
        if (($_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION')) === 'sqlite') {
            $this->markTestSkipped('Needs a throwaway MySQL database.');
        }
        parent::setUp();
    }

    private function register(array $body)
    {
        return $this->postJson('/api/auth/register', $body + ['pin' => '1234']);
    }

    private function login(array $body)
    {
        return $this->postJson('/api/auth/login', $body + ['pin' => '1234']);
    }

    public function test_sign_up_without_email_then_sign_in_with_name_and_pin(): void
    {
        $this->register(['name' => 'Aiman'])->assertOk();

        $this->login(['name' => 'aiman'])->assertOk()->assertJsonPath('data.caregiver.name', 'Aiman');
        $this->login(['name' => 'Aiman', 'pin' => '9999'])->assertStatus(401);
        $this->login(['name' => 'Nobody'])->assertStatus(401);
    }

    public function test_the_same_name_and_pin_without_email_is_refused(): void
    {
        $this->register(['name' => 'Aiman'])->assertOk();

        $this->register(['name' => 'AIMAN'])->assertStatus(422)->assertJsonPath('error_code', 'NAME_PIN_TAKEN');
        // A different PIN, or adding an email, is fine.
        $this->register(['name' => 'Aiman', 'pin' => '5678'])->assertOk();
        $this->register(['name' => 'Aiman', 'email' => 'aiman@example.test'])->assertOk();

        // Name sign-in still finds the account without email; the other uses its email.
        $this->login(['name' => 'Aiman'])->assertOk()->assertJsonPath('data.caregiver.email', null);
        $this->login(['email' => 'aiman@example.test'])->assertOk();
        $this->login(['name' => 'Aiman', 'pin' => '5678'])->assertOk();
    }
}
