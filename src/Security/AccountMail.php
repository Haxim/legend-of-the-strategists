<?php
declare(strict_types=1);

namespace LotGD2\Security;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Mapped\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class AccountMail
{
    public const SIGNUP = 'signup';
    public const RESET = 'reset';

    private const TICKET_TABLE = 'account_mail_ticket';
    private const QUOTA_TABLE = 'account_mail_quota';

    public function __construct(
        private AccountMailSettings $settings,
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
        #[AutowireServiceClosure('lots.account_mail_transport')] private Closure $transport,
    ) {}

    public function isAvailable(): bool
    {
        return $this->settings->isAvailable();
    }

    public static function normalize(string $address): ?string
    {
        $email = strtolower(trim($address));
        if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL) || str_ends_with($email, '.invalid')) {
            return null;
        }

        return $email;
    }

    /** False is returned only for publicly observable rate limits, not for per-address limits. */
    public function request(string $purpose, string $email, string $source): bool
    {
        $db = $this->em->getConnection();
        $now = time();

        if (!$this->consume($db, 'request:ip:'.$source, 12, 3600, $now)) {
            return false;
        }

        $db->executeStatement('DELETE FROM '.self::TICKET_TABLE.' WHERE expires_at <= ?', [$now]);
        $db->executeStatement('DELETE FROM '.self::QUOTA_TABLE.' WHERE expires_at <= ?', [$now]);

        if (!$this->consume($db, 'request:global', 120, 3600, $now)) {
            return false;
        }

        if (!$this->consume($db, 'request:address:'.$email, 3, 3600, $now)) {
            return true;
        }

        $accounts = $db->fetchAllAssociative('SELECT id, email, password, email_verified_at FROM '.$this->userTable().' WHERE LOWER(email) = ? LIMIT 2', [$email]);
        if (($purpose === self::SIGNUP && $accounts !== [])
            || ($purpose === self::RESET && (count($accounts) !== 1 || $accounts[0]['email_verified_at'] === null))) {
            return true;
        }

        $account = $accounts[0] ?? null;
        $token = bin2hex(random_bytes(32));
        $digest = hash('sha256', $token);
        $db->insert(self::TICKET_TABLE, [
            'digest' => $digest,
            'purpose' => $purpose,
            'email' => $email,
            'user_id' => $account['id'] ?? null,
            'password_version' => $account === null ? null : hash('sha256', $account['password']),
            'expires_at' => $now + ($purpose === self::SIGNUP ? 3600 : 1800),
        ]);

        $path = $this->urls->generate('lots_email_complete', ['purpose' => $purpose]).'#'.$token;
        $signup = $purpose === self::SIGNUP;
        try {
            // Use the actual transport synchronously. Don't leave a live ticket if SMTP rejects it.
            ($this->transport)()->send((new Email())
                ->from($this->settings->from)
                ->to($account['email'] ?? $email)
                ->subject($signup ? 'Verify your Legend of the Strategists email' : 'Reset your Legend of the Strategists password')
                ->text(($signup ? 'Choose your LOTS password (link expires in one hour):' : 'Reset your LOTS password (link expires in 30 minutes):')
                    ."\n\n".$this->settings->origin.$path
                    ."\n\nIf you didn't request this, you can ignore this email."));
        } catch (TransportExceptionInterface|\InvalidArgumentException) {
            $db->delete(self::TICKET_TABLE, ['digest' => $digest]);
            $this->logger->error('LOTS account email transport failed.');
        }

        return true;
    }

    public function isPending(string $purpose, string $token): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return false;
        }

        return $this->ticket($this->em->getConnection(), $purpose, hash('sha256', $token)) !== false;
    }

    public function complete(string $purpose, string $token, #[\SensitiveParameter] string $password, string $source): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return false;
        }

        $db = $this->em->getConnection();
        if (!$this->consume($db, 'complete:ip:'.$source, 20, 600, time())) {
            return false;
        }

        $digest = hash('sha256', $token);
        $ticket = $this->ticket($db, $purpose, $digest);
        if ($ticket === false) {
            return false;
        }

        $email = $ticket['email'];
        $user = (new User())->setEmail($email)->setRoles(['ROLE_USER']);
        $hash = $this->hasher->hashPassword($user, $password);

        try {
            return $db->transactional(function (Connection $db) use ($ticket, $digest, $hash, $email, $purpose): bool {
                if ($db->executeStatement('DELETE FROM '.self::TICKET_TABLE.' WHERE digest = ? AND expires_at > ?', [$digest, time()]) !== 1) {
                    return false;
                }

                $users = $this->userTable();
                if ($purpose === self::SIGNUP) {
                    if ($db->fetchOne('SELECT id FROM '.$users.' WHERE LOWER(email) = ? LIMIT 1', [$email]) !== false) {
                        return false;
                    }
                    // The user's visible name is chosen in character creation, not here.
                    $db->insert($users, [
                        'name' => 'Player '.bin2hex(random_bytes(16)),
                        'email' => $email,
                        'password' => $hash,
                        'email_verified_at' => time(),
                        'roles' => json_encode(['ROLE_USER'], JSON_THROW_ON_ERROR),
                    ]);

                    return true;
                }

                $account = $db->fetchAssociative('SELECT email, password FROM '.$users.' WHERE id = ?', [$ticket['user_id']]);
                if ($account === false || self::normalize($account['email']) !== $email
                    || !hash_equals($ticket['password_version'], hash('sha256', $account['password']))) {
                    return false;
                }

                // Conditional write serializes different tokens issued for the same old password.
                return $db->update($users, ['password' => $hash], [
                    'id' => $ticket['user_id'],
                    'email' => $account['email'],
                    'password' => $account['password'],
                ]) === 1;
            });
        } catch (UniqueConstraintViolationException) {
            // A simultaneous verification created the account first. Never join/replace that account.
            $db->delete(self::TICKET_TABLE, ['digest' => $digest]);

            return false;
        }
    }

    private function ticket(Connection $db, string $purpose, string $digest): array|false
    {
        return $db->fetchAssociative(
            'SELECT email, user_id, password_version FROM '.self::TICKET_TABLE.' WHERE digest = ? AND purpose = ? AND expires_at > ?',
            [$digest, $purpose, time()],
        );
    }

    private function userTable(): string
    {
        return $this->em->getConnection()->getDatabasePlatform()->quoteSingleIdentifier($this->em->getClassMetadata(User::class)->getTableName());
    }

    private function consume(Connection $db, string $key, int $limit, int $window, int $now): bool
    {
        $bucket = hash('sha256', $key.':'.intdiv($now, $window));
        $sql = 'UPDATE '.self::QUOTA_TABLE.' SET used = used + 1 WHERE bucket = ? AND used < ?';
        if ($db->executeStatement($sql, [$bucket, $limit]) === 1) {
            return true;
        }
        if ($db->fetchOne('SELECT 1 FROM '.self::QUOTA_TABLE.' WHERE bucket = ?', [$bucket]) !== false) {
            return false;
        }

        try {
            $db->insert(self::QUOTA_TABLE, ['bucket' => $bucket, 'used' => 1, 'expires_at' => (intdiv($now, $window) + 1) * $window]);

            return true;
        } catch (UniqueConstraintViolationException) {
            // Concurrent first requests still share the same counter.
            return $db->executeStatement($sql, [$bucket, $limit]) === 1;
        }
    }
}
