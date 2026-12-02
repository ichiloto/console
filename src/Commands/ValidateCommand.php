<?php

namespace Ichiloto\Console\Commands;

use Ichiloto\Editor\Actors\ActorIdentityMigration;
use Ichiloto\Console\Support\ProjectMemory;
use Ichiloto\Console\Upgrade\ProjectFormatStatus;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Editor\Validation\ActorReferenceValidator;
use Ichiloto\Editor\Validation\CampaignExitValidator;
use Ichiloto\Editor\Validation\Issue;
use Ichiloto\Editor\Validation\ProjectValidator;
use Ichiloto\Editor\Validation\Severity;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use function Laravel\Prompts\confirm;

#[AsCommand(
  name: 'validate',
  description: 'Check a project for content mistakes.',
)]
class ValidateCommand extends Command
{
  public function configure(): void
  {
    $this
      ->addOption('directory', 'd', InputOption::VALUE_REQUIRED, 'The project directory.')
      ->addOption('strict', 's', InputOption::VALUE_NONE, 'Treat warnings as failures too.')
      ->addOption('map', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
        'Check only what is wrong on these maps, by id; repeat it for more. Fails on their errors.')
      ->addOption('campaign-save', null, InputOption::VALUE_REQUIRED, 'Also check walking access to exits from this saved scene.')
      ->addOption('migrate-actor-ids', null, InputOption::VALUE_NONE, 'Freeze missing actor ids and repair legacy actor references.');
  }

  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $workingDirectory = (string) ($input->getOption('directory') ?? getcwd() ?: '.');

    if (is_not_valid_working_dir($workingDirectory)) {
      $output->writeln('<error>The working directory is not valid: ' . $workingDirectory . '</error>');

      return Command::FAILURE;
    }
    $workingDirectory = realpath($workingDirectory) ?: $workingDirectory;

    $this->bootstrapDependencies($workingDirectory);

    try {
      $formatProblem = ProjectFormatStatus::read($workingDirectory)->problem;
    } catch (Throwable $throwable) {
      $output->writeln('<error>The project could not be read: ' . OutputFormatter::escape($throwable->getMessage()) . '</error>');

      return Command::FAILURE;
    }

    if ($formatProblem !== null) {
      // Older data would only produce misleading errors; the upgrade is what the project needs.
      $output->writeln('');
      $output->writeln('<error> ! </error> ' . OutputFormatter::escape($formatProblem));
      $output->writeln('');

      return Command::FAILURE;
    }

    try {
      $workspace = ProjectWorkspace::fromProject($workingDirectory);
      $pendingActors = ActorIdentityMigration::getPendingActors($workspace->actorDatabase);
      $issues = new ProjectValidator()->validate($workspace);
      $campaignSave = $input->getOption('campaign-save');
      if (is_string($campaignSave)) {
        array_push($issues, ...new CampaignExitValidator()->validate($workspace, $campaignSave));
      }
    } catch (Throwable $throwable) {
      $output->writeln('<error>The project could not be read: ' . $throwable->getMessage() . '</error>');

      return Command::FAILURE;
    }

    $maps = array_values(array_map('strval', (array) $input->getOption('map')));
    if ($maps !== []) {
      $unknown = array_diff($maps, $workspace->mapIds);
      if ($unknown !== []) {
        $output->writeln('<error>The project has no map ' . OutputFormatter::escape(implode(', ', $unknown)) . '.</error>');

        return Command::FAILURE;
      }
      // Only what is wrong on those maps: a gate for a change to them, whatever the rest of the project holds.
      $issues = array_values(array_filter($issues, static fn(Issue $issue): bool => in_array($issue->map, $maps, true)));
      $this->report($output, $workspace->projectName . ' (' . implode(', ', $maps) . ')', $issues);

      return $this->getValidationResult($input, $issues);
    }

    $this->report($output, $workspace->projectName, $issues);

    if ($pendingActors !== []) {
      $output->writeln(sprintf('  %d actor(s) have no explicit stable id:', count($pendingActors)));
      foreach ($pendingActors as $actor) {
        $output->writeln(sprintf('    %s (%s)', $actor->getName(), basename($actor->path)));
      }
    }

    $migrationRequested = (bool) $input->getOption('migrate-actor-ids');
    $hasMigrationCandidate = $pendingActors !== [] || $this->hasUnresolvedActorReferences($issues);
    if ($migrationRequested || ($input->isInteractive() && $hasMigrationCandidate)) {
      try {
        $plan = ActorIdentityMigration::planProject($workingDirectory);
      } catch (Throwable $throwable) {
        $output->writeln('<error>Actor id migration could not be planned: ' . $throwable->getMessage() . '</error>');
        return $migrationRequested ? Command::FAILURE : $this->getValidationResult($input, $issues);
      }

      $plannedPaths = $plan->getChangedPaths();
      if ($plannedPaths !== []) {
        $output->writeln(sprintf('  Actor identity migration would update %d file(s):', count($plannedPaths)));
        foreach ($plannedPaths as $path) {
          $output->writeln('    ' . $path);
        }
      }

      $shouldMigrate = $plannedPaths !== [] && ($migrationRequested
        || ($input->isInteractive() && confirm(
          'Freeze missing actor ids and update their legacy references?',
          false,
        )));

      if ($shouldMigrate) {
        try {
          $changedPaths = $plan->apply();
          $workspace = ProjectWorkspace::fromProject($workingDirectory);
          $issues = new ProjectValidator()->validate($workspace);
          if (is_string($campaignSave)) {
            array_push($issues, ...new CampaignExitValidator()->validate($workspace, $campaignSave));
          }
        } catch (Throwable $throwable) {
          $output->writeln('<error>Actor id migration failed: ' . $throwable->getMessage() . '</error>');
          return Command::FAILURE;
        }

        $output->writeln(sprintf(
          'Added stable ids to %d actor(s) and updated %d file(s); validation after migration:',
          count($pendingActors),
          count($changedPaths),
        ));
        $this->report($output, $workspace->projectName, $issues);
      } elseif ($plannedPaths !== []) {
        $output->writeln('Run validate --migrate-actor-ids to apply this migration non-interactively.');
      }
    } elseif ($pendingActors !== []) {
      $output->writeln('Run validate --migrate-actor-ids to apply this migration non-interactively.');
    }

    return $this->getValidationResult($input, $issues);
  }

  /** @param Issue[] $issues */
  private function hasUnresolvedActorReferences(array $issues): bool
  {
    foreach ($issues as $issue) {
      if ($issue->code === ActorReferenceValidator::UNRESOLVED_ACTOR_REFERENCE) {
        return true;
      }
    }

    return false;
  }

  /** @param Issue[] $issues */
  private function getValidationResult(InputInterface $input, array $issues): int
  {
    $errors = $this->countOf($issues, Severity::ERROR);
    $warnings = $this->countOf($issues, Severity::WARNING);

    return $errors > 0 || ((bool) $input->getOption('strict') && $warnings > 0)
      ? Command::FAILURE
      : Command::SUCCESS;
  }

  /**
   * Prints what was found, grouped by what it is about.
   *
   * @param OutputInterface $output Where to print.
   * @param string $projectName The project's name.
   * @param Issue[] $issues What was found.
   * @return void
   */
  protected function report(OutputInterface $output, string $projectName, array $issues): void
  {
    $output->writeln('');

    if ($issues === []) {
      $output->writeln("<info>✓</info> {$projectName} looks good.");
      $output->writeln('');

      return;
    }

    $grouped = [];

    foreach ($issues as $issue) {
      $grouped[$issue->where][] = $issue;
    }

    foreach ($grouped as $where => $group) {
      $output->writeln("  <comment>{$where}</comment>");

      foreach ($group as $issue) {
        $marker = $issue->severity === Severity::ERROR ? '<error> ! </error>' : '<comment> ? </comment>';
        $output->writeln("    {$marker} {$issue->message}");

        if ($issue->hint !== '') {
          $output->writeln("        <fg=gray>{$issue->hint}</>");
        }
      }

      $output->writeln('');
    }

    $errors = $this->countOf($issues, Severity::ERROR);
    $warnings = $this->countOf($issues, Severity::WARNING);

    $output->writeln(sprintf(
      '  %d %s, %d %s in %s.',
      $errors,
      $errors === 1 ? 'error' : 'errors',
      $warnings,
      $warnings === 1 ? 'warning' : 'warnings',
      $projectName
    ));
    $output->writeln('');
  }

  /**
   * Counts the issues of one severity.
   *
   * @param Issue[] $issues The issues.
   * @param Severity $severity The severity to count.
   * @return int How many there are.
   */
  protected function countOf(array $issues, Severity $severity): int
  {
    return count(array_filter($issues, static fn(Issue $issue): bool => $issue->severity === $severity));
  }

  /**
   * Loads the editor and the engine, which reading a project needs.
   *
   * @param string $workingDirectory The project directory.
   * @return void
   */
  protected function bootstrapDependencies(string $workingDirectory): void
  {
    ProjectMemory::raise();
    load_engine_autoloader($workingDirectory);
  }
}
