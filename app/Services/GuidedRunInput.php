<?php

namespace App\Services;

final class GuidedRunInput
{
    public const BROWSER_SECTORS = ['ui', 'ux', 'backend'];

    /** @param array{email: string, password: string}|null $credentials */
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
            $guidance = str_replace(array_values($credentials), '[redacted]', $guidance);
        }

        return trim($guidance);
    }
}
