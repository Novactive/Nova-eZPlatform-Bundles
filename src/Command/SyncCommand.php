<?php

/**
 * eZ Platform Bundles Mono Repo Project.
 *
 * @author    Novactive - Sébastien Morel <s.morel@novactive.com> aka Plopix <morel.seb@gmail.com>
 * @copyright 2020 Novactive
 * @license   MIT
 */

declare(strict_types=1);

namespace Novactive\eZPlatform\Bundles\Command;

use Novactive\eZPlatform\Bundles\Core\Splitter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand('sync')]
final class SyncCommand extends Command
{
    use AskValidLocaleBranch;
    use AskValidComponents;

    protected function configure(): void
    {
        $this->setDescription('Split and Synchronize a branch to its related sub repository');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $process = new Process(['git', 'rev-parse', '--abbrev-ref', 'HEAD']);
        $process->run();
        $currentBranch = trim($process->getOutput());
        $defaultBranch = $process->isSuccessful() && '' !== $currentBranch && 'HEAD' !== $currentBranch
            ? $currentBranch
            : 'master';

        $branch = $this->askValidLocaleBranch(
            'Please enter the name of the branch to sync',
            $defaultBranch,
            $input,
            $output
        );

        $components = $this->askValidComponents(
            'Please enter the name of the component to sync',
            'all',
            $input,
            $output
        );

        $answer = $io->ask(
            "Synchronize <fg=yellow>origin/{$branch}</> accross the specified component. Continue?"
        );

        if ('yes' !== $answer) {
            $io->comment('Ok. Nothing was done');

            return Command::SUCCESS;
        }

        $splitter = new Splitter();
        foreach ($components as $component) {
            $io->section("Component {$component}");
            $splitter($component, $branch);
            $io->success("{$component} has been synced.");
        }

        return Command::SUCCESS;
    }
}
