<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use SensitiveParameter;

final class GuidedRunInput
{
    public const BROWSER_SECTORS = ['ui', 'ux', 'backend'];

    public const MAX_EXTRA_FIELDS = 6;

    public static function testAccount(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password, #[SensitiveParameter] array $fields, #[SensitiveParameter] array $previous = [], bool $removePassword = false, #[SensitiveParameter] string $username = ''): ?array
    {
        $email = trim($email);
        $username = trim($username);
        $previousFields = array_column($previous['fields'] ?? [], null, 'label');
        $password = $password === '' && ! $removePassword ? ($previous['password'] ?? '') : $password;
        $fields = array_map(function ($field) use ($previousFields) {
            if (! is_array($field) || ! is_string($field['label'] ?? null)) {
                return $field;
            }
            $field['label'] = trim($field['label']);
            $field['type'] = self::fieldType($field);
            $original = is_string($field['original'] ?? null) ? ($previousFields[$field['original']] ?? null) : null;
            if ($original && $field['type'] === 'secret' && self::fieldType($original) === 'secret' && ($field['value'] ?? '') === '') {
                $field['value'] = $original['value'];
            }
            unset($field['original']);

            return $field;
        }, $fields);
        Validator::make(
            ['testEmail' => $email, 'testUsername' => $username, 'testPassword' => $password, 'testFields' => $fields],
            ['testEmail' => ['nullable', 'email:rfc', 'max:254'],
                'testUsername' => ['nullable', 'string', 'max:254', Rule::requiredIf($fields === [] && $password !== '' && $email === '')],
                'testPassword' => ['nullable', Rule::requiredIf($fields === [] && ($email !== '' || $username !== '')), 'max:512'],
                'testFields' => ['array', 'list', 'max:'.self::MAX_EXTRA_FIELDS],
                'testFields.*' => ['array:label,value,type'],
                'testFields.*.label' => ['required', 'string', 'max:160', 'distinct:ignore_case'],
                'testFields.*.value' => ['required', 'string', 'max:512'],
                'testFields.*.type' => ['required', Rule::in(['text', 'secret'])]],
            [],
            ['testEmail' => __('qa-workflow.test_email'), 'testUsername' => __('qa-workflow.test_username'), 'testPassword' => __('qa-workflow.test_password'), 'testFields' => __('qa-workflow.test_fields'),
                'testFields.*.label' => __('qa-workflow.test_field_label'), 'testFields.*.value' => __('qa-workflow.test_field_value')],
        )->validate();
        $account = array_filter(['email' => $email, 'username' => $username, 'password' => $password, 'fields' => $fields]);

        return $account ?: null;
    }

    public static function accountForForm(#[SensitiveParameter] ?array $account): ?array
    {
        if ($account === null) {
            return null;
        }

        return [
            'username' => $account['username'] ?? '',
            'email' => $account['email'] ?? '',
            'passwordSaved' => isset($account['password']),
            'fields' => array_map(function (array $field): array {
                $type = self::fieldType($field);

                return ['label' => $field['label'], 'type' => $type, 'saved' => $type === 'secret',
                    'value' => $type === 'text' ? $field['value'] : ''];
            }, $account['fields'] ?? []),
        ];
    }

    private static function fieldType(array $field): mixed
    {
        if (preg_match('/password|passphrase|passcode|token|api[ _-]?key|secret|kata[ _-]?sandi/iu', $field['label']) === 1) {
            return 'secret';
        }

        return $field['type'] ?? 'secret';
    }

    /** @return list<string> */
    public static function secrets(array $credentials): array
    {
        return array_values(array_filter([
            $credentials['email'] ?? null, $credentials['username'] ?? null, $credentials['password'] ?? null, ...array_column($credentials['fields'] ?? [], 'value'),
        ], fn ($value): bool => is_string($value) && $value !== ''));
    }

    /** @param list<string> $secrets */
    public static function redact(string $value, array $secrets): string
    {
        foreach (array_unique([...$secrets, ...array_map('rawurlencode', $secrets), ...array_map('htmlspecialchars', $secrets)]) as $secret) {
            $value = strlen($secret) < 4
                ? (preg_replace('/(?<![\pL\pN])'.preg_quote($secret, '/').'(?![\pL\pN])/iu', '[redacted]', $value) ?? $value)
                : str_ireplace($secret, '[redacted]', $value);
        }

        return $value;
    }

    public static function guidance(?string $value, ?array $credentials = null): string
    {
        $label = '(?:^[\t ]*(?:[-*•][\t ]+)?|[\t ]+[-*•][\t ]+)';
        $passwordLabel = $label.'\*{0,2}(?:password|passcode|kata[\t ]+sandi)\*{0,2}';
        $password = '(?:`[^`\r\n]*`|"[^"\r\n]*"|[^\s`"]+)';
        $guidance = preg_replace([
            '/'.$label.'\*{0,2}(?:e-?mail|username)\*{0,2}(?:[\t ]*[:=][\t ]*(?:`[^`\r\n]*`|"[^"\r\n]*"|[^\s`"]+)|[\t ]+`?[^\s`@]+@[^\s`@]+`?)/imu',
            '/'.$passwordLabel.'(?:[\t ]*[:=][\t ]*'.$password.'|[\t ]+'.$password.'(?=[\t ]*(?:$|[-*•][\t ]+|QA[\t ]+scenarios\b)))/imu',
        ], '', $value ?? '') ?? '';
        if ($credentials !== null) {
            $guidance = self::redact($guidance, self::secrets($credentials));
        }

        return trim($guidance);
    }
}
