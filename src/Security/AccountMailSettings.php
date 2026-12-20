<?php
declare(strict_types=1);

namespace LotGD2\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AccountMailSettings
{
    public function __construct(
        #[Autowire('%env(bool:LOTS_EMAIL_ACCOUNTS_ENABLED)%')] private bool $enabled,
        #[Autowire('%env(MAILER_DSN)%')] private string $dsn,
        #[Autowire('%env(LOTS_EMAIL_FROM)%')] public string $from,
        #[Autowire('%env(LOTS_EMAIL_PUBLIC_ORIGIN)%')] public string $origin,
    ) {}

    public function isAvailable(): bool
    {
        if (!$this->enabled) {
            return false;
        }

        $smtp = parse_url($this->dsn);
        parse_str(is_array($smtp) ? ($smtp['query'] ?? '') : '', $smtpOptions);
        return is_array($smtp)
            && in_array($smtp['scheme'] ?? '', ['smtp', 'smtps'], true)
            && !empty($smtp['host'])
            && ($smtp['scheme'] === 'smtps' || ($smtpOptions['require_tls'] ?? '') === 'true')
            && !array_key_exists('verify_peer', $smtpOptions)
            && filter_var($this->from, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]+)?\z~i', $this->origin) === 1;
    }
}
