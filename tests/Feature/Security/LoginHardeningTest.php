<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit #11, #15: per-account login cap across IPs; unknown emails cost a hash check too. */
class LoginHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_guesses_for_one_account_are_capped_across_many_ips(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $user] = $this->makeUser('employee', $branch);

        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-' . $i])->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
    }

    public function test_an_unknown_email_gets_the_same_answer_as_a_wrong_password(): void
    {
        $branch = $this->makeBranch($this->makeCompany());
        ['user' => $user] = $this->makeUser('employee', $branch);

        $wrongPassword = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'whatever1'])
            ->assertStatus(422);
        $unknownEmail = $this->postJson('/api/auth/login', ['email' => 'nobody@test.com', 'password' => 'whatever1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');

        $this->assertSame($wrongPassword->json(), $unknownEmail->json());
    }
}
