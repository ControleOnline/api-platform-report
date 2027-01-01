<?php

declare(strict_types=1);

namespace DoctrineMigrations\Report;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** TEST ONLY: never merge. Shows that a migration puts agent:dba on the issue. */
final class Version20270101999999 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS dba_gate_test (id INT NOT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS dba_gate_test');
    }
}
