<?php

namespace App\Services;

final class GuidedRunInput
{
    public const BROWSER_SECTORS = ['ui', 'ux', 'backend'];

    public const MAX_EXTRA_FIELDS = 6;

    /** @return list<string> */
    public static function secrets(array $credentials): array
    {
        return array_values(array_filter([
            $credentials['email'] ?? null, $credentials['password'] ?? null, ...array_column($credentials['fields'] ?? [], 'value'),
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
