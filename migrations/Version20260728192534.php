<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260728192534 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop round.submitted_answer: the column was written on every attempt and read by nothing.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE round DROP submitted_answer');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE round ADD submitted_answer VARCHAR(255) DEFAULT NULL');
    }
}
