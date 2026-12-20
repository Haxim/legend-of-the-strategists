<?php
declare(strict_types=1);

namespace LotGD2\Security;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PatronRoomAccess
{
    public const string BOARD = 'patronroom';
    public const string INSIDE = 'lots.patronRoom';

    // A web request or one bot command can check the stage and board more than once.
    private array $decisions = [];

    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(default::LOTS_PATRON_LOOKUP_URL)%')]
        private readonly ?string $lookupUrl,
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    public static function isInside(?Stage $stage): bool
    {
        return $stage?->scene?->getProperty('lots.location') === 'inn'
            && $stage->getProperty(self::INSIDE) === true;
    }

    public function allows(?Character $character): bool
    {
        $id = $character?->account?->getDiscordId();
        if ($id === null || !preg_match('/^[0-9]{17,20}$/D', $id) || $this->secret === ''
            || !in_array($this->lookupUrl, ['http://discord:9797', 'http://127.0.0.1:9797'], true)
        ) {
            return false;
        }

        return $this->decisions[$id] ??= $this->lookup($id);
    }

    private function lookup(string $id): bool
    {
        try {
            $result = $this->http->request('GET', $this->lookupUrl . '/member/' . $id, [
                'headers' => ['X-LOTS-Member-Check' => hash_hmac('sha256', 'lots-discord-role:' . $id, $this->secret)],
                'timeout' => 2,
                'max_duration' => 3,
                'max_redirects' => 0,
            ])->toArray();
            return ($result['allowed'] ?? null) === true;
        } catch (ExceptionInterface) {
            return false;
        }
    }
}
