<?php

declare(strict_types=1);

namespace Ichiloto\Console\Commands;

use Ichiloto\Console\Support\EditorProjectBootstrap;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Editor\Validation\CampaignExitValidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'edit:check-campaign-exit',
    description: 'Return the walking exit report for a saved scene to the editor session host.',
    hidden: true,
)]
final class CheckCampaignExitCommand extends Command
{
    public function configure(): void
    {
        $this->addArgument('save', InputArgument::REQUIRED, 'The campaign save to read.');
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = getcwd();
        if ($root === false || is_not_valid_working_dir($root)) {
            return self::writeFailure($output, 'The project directory could not be opened.');
        }

        try {
            EditorProjectBootstrap::prepare($root);
            $workspace = ProjectWorkspace::fromProject($root);
            $result = new CampaignExitValidator()->describe($workspace, $input->getArgument('save'));
            $output->writeln(json_encode(['schema' => 'ichiloto.campaign-exit/1', 'result' => $result],
                JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (Throwable $error) {
            return self::writeFailure($output, $error->getMessage());
        }
    }

    private static function writeFailure(OutputInterface $output, string $message): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $errors->writeln($message, OutputInterface::OUTPUT_RAW);
        return self::FAILURE;
    }
}
