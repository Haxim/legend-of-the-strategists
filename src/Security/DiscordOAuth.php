<?php
declare(strict_types=1);

namespace LotGD2\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;

final readonly class DiscordOAuth
{
    public function __construct(
        #[Autowire('%env(default::LOTS_DISCORD_CLIENT_ID)%')]
        private ?string $clientId,
        #[Autowire('%env(default::LOTS_DISCORD_CLIENT_SECRET)%')]
        #[\SensitiveParameter]
        private ?string $clientSecret,
        #[Autowire('%env(default::LOTS_DISCORD_REDIRECT_URI)%')]
        private ?string $redirectUri,
    ) {
    }

    public function enabled(): bool
    {
        return !empty($this->clientId) && !empty($this->clientSecret)
            && str_starts_with($this->redirectUri ?? '', 'https://')
            && filter_var($this->redirectUri, FILTER_VALIDATE_URL) !== false;
    }

    public function authorizeUrl(string $state, bool $reuseApproval = false): string
    {
        return 'https://discord.com/oauth2/authorize?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => 'identify',
            'prompt' => $reuseApproval ? 'none' : 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function discordId(#[\SensitiveParameter] string $code): string
    {
        // Keep the code, secret, and access token out of Symfony's HTTP profiler.
        $http = HttpClient::create(['timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0]);
        $token = $http->request('POST', 'https://discord.com/api/v10/oauth2/token', [
            'body' => [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $this->redirectUri,
                'code' => $code,
            ],
        ])->toArray()['access_token'] ?? null;

        if (!is_string($token) || $token === '') {
            throw new \UnexpectedValueException('Discord did not return an access token.');
        }

        $id = $http->request('GET', 'https://discord.com/api/v10/users/@me', [
            'auth_bearer' => $token,
        ])->toArray()['id'] ?? null;

        if (!is_string($id) || !preg_match('/^[0-9]{17,20}$/D', $id)) {
            throw new \UnexpectedValueException('Discord did not return a valid user ID.');
        }

        return $id;
    }
}
