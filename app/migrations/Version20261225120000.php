<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;

final class Version20261225120000 extends PreUpAssertionMigration
{
    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema) => $schema->hasTable($this->getPrefixedTableName('mcp_clients')),
            'The tables of the MCP server already exist'
        );
    }

    public function up(Schema $schema): void
    {
        $unsigned = 'UNSIGNED' === $this->getColumnTypeSignedOrUnsigned($schema, 'users', 'id');

        $clients = $schema->createTable($this->prefix.'mcp_clients');
        $clients->addColumn('id', 'integer', ['unsigned' => true, 'autoincrement' => true]);
        $clients->addColumn('service_user_id', 'integer', ['unsigned' => $unsigned, 'notnull' => false]);
        $clients->addColumn('public_id', 'string', ['length' => 64]);
        $clients->addColumn('name', 'string', ['length' => 191]);
        $clients->addColumn('redirect_uris', 'json');
        $clients->addColumn('scopes', 'json');
        $clients->addColumn('secret_hash', 'string', ['length' => 64, 'notnull' => false]);
        $clients->addColumn('auth_method', 'string', ['length' => 32]);
        $clients->addColumn('is_dynamic', 'boolean');
        $clients->addColumn('date_added', 'datetime_immutable');
        $clients->addColumn('last_used', 'datetime_immutable', ['notnull' => false]);
        $this->setPrimaryKey($clients, ['id']);
        $clients->addUniqueIndex(['public_id'], $this->prefix.'mcp_client_public_id');
        $clients->addForeignKeyConstraint($this->prefix.'users', ['service_user_id'], ['id'], ['onDelete' => 'CASCADE']);

        $tokens = $schema->createTable($this->prefix.'mcp_tokens');
        $tokens->addColumn('id', 'string', ['length' => 64]);
        $tokens->addColumn('user_id', 'integer', ['unsigned' => $unsigned, 'notnull' => false]);
        $tokens->addColumn('client_id', 'integer', ['unsigned' => true, 'notnull' => false]);
        $tokens->addColumn('type', 'string', ['length' => 16]);
        $tokens->addColumn('name', 'string', ['length' => 191, 'notnull' => false]);
        $tokens->addColumn('scopes', 'json');
        $tokens->addColumn('date_added', 'datetime_immutable');
        $tokens->addColumn('expires_at', 'datetime_immutable');
        $tokens->addColumn('revoked_at', 'datetime_immutable', ['notnull' => false]);
        $tokens->addColumn('last_used', 'datetime_immutable', ['notnull' => false]);
        $tokens->addColumn('last_ip', 'string', ['length' => 45, 'notnull' => false]);
        $this->setPrimaryKey($tokens, ['id']);
        $tokens->addIndex(['expires_at'], $this->prefix.'mcp_token_expires');
        $tokens->addIndex(['type'], $this->prefix.'mcp_token_type');
        $tokens->addForeignKeyConstraint($this->prefix.'users', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);
        $tokens->addForeignKeyConstraint($this->prefix.'mcp_clients', ['client_id'], ['id'], ['onDelete' => 'CASCADE']);

        $sessions = $schema->createTable($this->prefix.'mcp_sessions');
        $sessions->addColumn('id', 'string', ['length' => 36]);
        $sessions->addColumn('data', 'text', ['length' => 16777215]);
        $sessions->addColumn('expires_at', 'integer', ['unsigned' => true]);
        $this->setPrimaryKey($sessions, ['id']);
        $sessions->addIndex(['expires_at'], $this->prefix.'mcp_session_expires');
    }
}
