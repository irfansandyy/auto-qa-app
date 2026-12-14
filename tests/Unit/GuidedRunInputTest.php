<?php

namespace Tests\Unit;

use App\Services\GuidedRunInput;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GuidedRunInputTest extends TestCase
{
    public function test_an_empty_test_account_is_stored_as_null(): void
    {
        $this->assertNull(GuidedRunInput::testAccount('', '', []));
    }

    public function test_email_and_password_are_trimmed_and_kept(): void
    {
        $this->assertSame(
            ['email' => 'tester@shop.test', 'password' => 'Secret-123'],
            GuidedRunInput::testAccount('  tester@shop.test ', 'Secret-123', []),
        );
    }

    public function test_a_username_can_replace_the_email(): void
    {
        $this->assertSame(
            ['username' => 'tester', 'password' => 'Secret-123'],
            GuidedRunInput::testAccount('', 'Secret-123', [], username: ' tester '),
        );
    }

    public function test_an_email_without_a_password_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        GuidedRunInput::testAccount('tester@shop.test', '', []);
    }

    public function test_a_password_without_an_identity_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        GuidedRunInput::testAccount('', 'Secret-123', []);
    }

    public function test_an_invalid_email_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        GuidedRunInput::testAccount('not-an-email', 'Secret-123', []);
    }

    public function test_a_blank_password_keeps_the_previously_saved_one(): void
    {
        $account = GuidedRunInput::testAccount('tester@shop.test', '', [], ['password' => 'Saved-456']);

        $this->assertSame('Saved-456', $account['password']);
    }

    public function test_removing_the_password_drops_it_from_the_account(): void
    {
        $fields = [['label' => 'Store', 'value' => 'Jakarta', 'type' => 'text']];

        $account = GuidedRunInput::testAccount('tester@shop.test', '', $fields, ['password' => 'Saved-456'], removePassword: true);

        $this->assertArrayNotHasKey('password', $account);
        $this->assertSame($fields, $account['fields']);
    }

    public function test_secret_sounding_labels_are_always_stored_as_secrets(): void
    {
        foreach (['API key', 'Access token', 'Kata sandi kedua', 'PIN passcode'] as $label) {
            $account = GuidedRunInput::testAccount('', '', [['label' => $label, 'value' => 'v-1234', 'type' => 'text']]);

            $this->assertSame('secret', $account['fields'][0]['type'], $label);
        }
    }

    public function test_a_blank_secret_field_keeps_its_previous_value(): void
    {
        $previous = ['fields' => [['label' => 'Token', 'value' => 'abc-123', 'type' => 'secret']]];

        $account = GuidedRunInput::testAccount('', '', [['label' => 'Token', 'value' => '', 'type' => 'secret', 'original' => 'Token']], $previous);

        $this->assertSame([['label' => 'Token', 'value' => 'abc-123', 'type' => 'secret']], $account['fields']);
    }

    public function test_duplicate_field_labels_are_rejected_regardless_of_case(): void
    {
        $this->expectException(ValidationException::class);

        GuidedRunInput::testAccount('', '', [
            ['label' => 'Store', 'value' => 'A', 'type' => 'text'],
            ['label' => 'store', 'value' => 'B', 'type' => 'text'],
        ]);
    }

    public function test_too_many_extra_fields_are_rejected(): void
    {
        $fields = array_map(fn (int $n): array => ['label' => "Field {$n}", 'value' => 'x', 'type' => 'text'], range(1, GuidedRunInput::MAX_EXTRA_FIELDS + 1));

        $this->expectException(ValidationException::class);

        GuidedRunInput::testAccount('', '', $fields);
    }

    public function test_the_form_view_never_exposes_secret_values(): void
    {
        $form = GuidedRunInput::accountForForm([
            'email' => 'tester@shop.test',
            'password' => 'Secret-123',
            'fields' => [
                ['label' => 'Token', 'value' => 'abc-123', 'type' => 'secret'],
                ['label' => 'Store', 'value' => 'Jakarta', 'type' => 'text'],
            ],
        ]);

        $this->assertSame([
            'username' => '',
            'email' => 'tester@shop.test',
            'passwordSaved' => true,
            'fields' => [
                ['label' => 'Token', 'type' => 'secret', 'saved' => true, 'value' => ''],
                ['label' => 'Store', 'type' => 'text', 'saved' => false, 'value' => 'Jakarta'],
            ],
        ], $form);
        $this->assertNull(GuidedRunInput::accountForForm(null));
    }

    public function test_secrets_lists_every_non_empty_credential(): void
    {
        $this->assertSame(['tester@shop.test', 'Secret-123', 'abc-123'], GuidedRunInput::secrets([
            'email' => 'tester@shop.test',
            'password' => 'Secret-123',
            'fields' => [['value' => 'abc-123'], ['value' => '']],
        ]));
    }

    public function test_redact_hides_plain_encoded_and_differently_cased_secrets(): void
    {
        $secrets = ['Tester@Shop.test'];

        $this->assertSame('Login as [redacted]', GuidedRunInput::redact('Login as tester@shop.test', $secrets));
        $this->assertSame('/login?u=[redacted]', GuidedRunInput::redact('/login?u=Tester%40Shop.test', $secrets));
    }

    public function test_short_secrets_are_only_redacted_as_whole_words(): void
    {
        $this->assertSame('PIN [redacted], order 51234', GuidedRunInput::redact('PIN 123, order 51234', ['123']));
    }

    public function test_guidance_removes_credential_lines_and_known_secrets(): void
    {
        $guidance = "- email: tester@shop.test\n- password: Secret-123\nLog in as tester, then check the cart total.";

        $this->assertSame(
            'Log in as [redacted], then check the cart total.',
            GuidedRunInput::guidance($guidance, ['username' => 'tester']),
        );
        $this->assertSame('', GuidedRunInput::guidance(null));
    }
}
