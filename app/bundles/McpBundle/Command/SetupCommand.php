<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Command;

use Mautic\McpBundle\OAuth\Service\KeyManager;
use Mautic\McpBundle\OAuth\Service\Settings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'mautic:mcp:setup',
    description: 'Switches the MCP server for AI assistants on or off and creates its keys.'
)]
final class SetupCommand extends Command
{
    public function __construct(
        private readonly KeyManager $keys,
        private readonly Settings $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('disable', null, InputOption::VALUE_NONE, 'Switch the server off')
            ->addOption('rotate-keys', null, InputOption::VALUE_NONE, 'Create new keys and end all connections');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('disable')) {
            $this->keys->disable();
            $io->success('The MCP server is off.');

            return Command::SUCCESS;
        }
        $this->keys->enable();
        if ($input->getOption('rotate-keys')) {
            $this->keys->rotate();
        }
        $io->success('The MCP server is on: '.$this->settings->resource());

        return Command::SUCCESS;
    }
}
