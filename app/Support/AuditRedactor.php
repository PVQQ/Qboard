<?php

namespace App\Support;

/** Keeps passwords, tokens and keys out of the admin audit log. */
final class AuditRedactor
{
    private const HIDDEN = '[hidden]';
    private const SECRET_NAMES = '/password(?!_limit_)|passwd|secret|token|credential|decryption|plugin_opts|key$/i';

    public static function clean(array $data, string $action): array
    {
        // Every plugin and gateway names its own fields, so their names say nothing about what is secret.
        if (in_array($action, ['plugin.config', 'payment.save'], true)) {
            unset($data['config']);
        }

        // A list filter names its field in "id": {"id": "token", "value": "eq:..."}.
        if (isset($data['id'], $data['value']) && is_string($data['id']) && preg_match(self::SECRET_NAMES, $data['id'])) {
            $data['value'] = self::HIDDEN;
        }

        foreach ($data as $name => $value) {
            if (is_array($value)) {
                // Certificate settings hold DNS provider credentials under the provider's own names.
                $data[$name] = $name === 'cert_config' ? self::HIDDEN : self::clean($value, '');
            } elseif (filled($value) && preg_match(self::SECRET_NAMES, (string) $name)) {
                $data[$name] = self::HIDDEN;
            }
        }

        return $data;
    }
}
