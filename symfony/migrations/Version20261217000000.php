<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'messenger_processed_messages: add message identity and input columns (zenstruck/messenger-monitor-bundle 0.8+)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            <<<SQL
            ALTER TABLE messenger_processed_messages
                ADD COLUMN message_id VARCHAR(255),
                ADD COLUMN correlation_id VARCHAR(255),
                ADD COLUMN causation_id VARCHAR(255),
                ADD COLUMN input JSONB
            SQL
        );

        $this->addSql('CREATE INDEX idx_messenger_processed_messages_message_id ON messenger_processed_messages (message_id)');
        $this->addSql('CREATE INDEX idx_messenger_processed_messages_correlation_id ON messenger_processed_messages (correlation_id)');
    }

    public function down(Schema $schema): void
    {
    }
}
