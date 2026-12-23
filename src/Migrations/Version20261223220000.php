<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow a single vote per voter and proposal';
    }

    public function up(Schema $schema): void
    {
        // Never delete a vote silently: if duplicates already exist, a human must decide.
        $duplicates = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM (SELECT 1 FROM response_type1 GROUP BY user_id_id, proposal_id_id HAVING COUNT(*) > 1) d');
        $this->abortIf($duplicates > 0, "$duplicates duplicate vote(s) found. List them with: SELECT user_id_id, proposal_id_id, array_agg(id ORDER BY id) FROM response_type1 GROUP BY 1, 2 HAVING COUNT(*) > 1; then keep only the oldest of each.");

        $this->addSql('CREATE UNIQUE INDEX uniq_vote_user_proposal ON response_type1 (user_id_id, proposal_id_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_vote_user_proposal');
    }
}
