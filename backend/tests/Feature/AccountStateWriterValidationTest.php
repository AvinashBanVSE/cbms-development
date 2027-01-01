<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\AccountIdentity\AccountStateWriter;
use App\Domain\AccountIdentity\AccountState;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AccountStateWriterValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_transition_reason_rejects_unstorable_or_multiline_audit_text(): void
    {
        $account = CanonicalIdentifier::generate();
        DB::table('user_masters')->insert([
            'id' => $account->value,
            'email' => 'account-state-writer@example.test',
            'state' => AccountState::Active->value,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (["invalid-\xff-utf8", "line\nbreak", "line\rbreak", "nul\0byte", "tab\tbyte", "delete\x7fbyte",
            "\nleading line break", "\tleading tab", "trailing line break\n"] as $reason) {
            try {
                DB::transaction(fn () => (new AccountStateWriter)->write(
                    $account,
                    AccountState::Active,
                    AccountState::Suspended,
                    1,
                    'isolated-test-actor',
                    $reason,
                ));
                self::fail('An invalid account lifecycle audit reason was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(AccountState::Active->value, DB::table('user_masters')->where('id', $account->value)->value('state'));
        self::assertSame(0, DB::table('user_account_history')->where('user_id', $account->value)->count());
    }

    public function test_transition_actor_reference_rejects_malformed_or_control_bytes(): void
    {
        $account = CanonicalIdentifier::generate();
        DB::table('user_masters')->insert([
            'id' => $account->value,
            'email' => 'account-state-actor@example.test',
            'state' => AccountState::Active->value,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (["actor\tspoofed", "actor\x7Fspoofed", "actor\xFFspoofed"] as $actor) {
            try {
                DB::transaction(fn () => (new AccountStateWriter)->write(
                    $account, AccountState::Active, AccountState::Suspended, 1, $actor, 'Valid audit reason',
                ));
                self::fail('An invalid account lifecycle actor reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Account transition unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(AccountState::Active->value, DB::table('user_masters')->where('id', $account->value)->value('state'));
        self::assertSame(0, DB::table('user_account_history')->where('user_id', $account->value)->count());
    }
}
