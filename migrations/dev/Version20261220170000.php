<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds single-use email account tickets and shared mail rate limits without changing existing accounts.';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('user')->addColumn('email_verified_at', 'integer', ['notnull' => false]);
        $ticket = $schema->createTable('account_mail_ticket');
        $ticket->addColumn('digest', 'string', ['length' => 64]);
        $ticket->addColumn('purpose', 'string', ['length' => 12]);
        $ticket->addColumn('email', 'string', ['length' => 255]);
        $ticket->addColumn('user_id', 'integer', ['notnull' => false]);
        $ticket->addColumn('password_version', 'string', ['length' => 64, 'notnull' => false]);
        $ticket->addColumn('expires_at', 'integer');
        $ticket->setPrimaryKey(['digest']);
        $ticket->addIndex(['expires_at'], 'IDX_ACCOUNT_MAIL_TICKET_EXPIRY');

        $quota = $schema->createTable('account_mail_quota');
        $quota->addColumn('bucket', 'string', ['length' => 64]);
        $quota->addColumn('used', 'integer');
        $quota->addColumn('expires_at', 'integer');
        $quota->setPrimaryKey(['bucket']);
        $quota->addIndex(['expires_at'], 'IDX_ACCOUNT_MAIL_QUOTA_EXPIRY');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('user')->dropColumn('email_verified_at');
        $schema->dropTable('account_mail_ticket');
        $schema->dropTable('account_mail_quota');
    }
}
