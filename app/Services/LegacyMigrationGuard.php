<?php

namespace App\Services;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Migrations\Migrator;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Console\Input\InputInterface;

class LegacyMigrationGuard
{
    private const LEGACY_MIGRATION = '2026_11_02_000001_wasla_core_tables';

    public function __construct(private Migrator $migrator) {}

    public function handle(CommandStarting $event): void
    {
        if (! in_array($event->command, ['migrate:rollback', 'migrate:reset', 'migrate:refresh'], true) || $this->option($event->input, 'pretend', false)) {
            return;
        }
        $this->migrator->usingConnection($this->option($event->input, 'database'), function () use ($event): void {
            $repository = $this->migrator->getRepository();
            if (! $repository->repositoryExists()) {
                return;
            }
            $step = (int) $this->option($event->input, 'step', 0);
            $batch = (int) $this->option($event->input, 'batch', 0);
            $migrations = match (true) {
                $step > 0 => array_column($repository->getMigrations($step), 'migration'),
                $event->command !== 'migrate:rollback' => $repository->getRan(),
                $batch > 0 => array_column($repository->getMigrationsByBatch($batch), 'migration'),
                default => array_column($repository->getLast(), 'migration'),
            };
            if (! in_array(self::LEGACY_MIGRATION, $migrations, true)) {
                return;
            }
            $paths = (array) $this->option($event->input, 'path', []);
            if ($paths !== []) {
                $paths = array_map(fn (string $path): string => $this->option($event->input, 'realpath', false) ? $path : base_path($path), $paths);
                if (! array_key_exists(self::LEGACY_MIGRATION, $this->migrator->getMigrationFiles($paths))) {
                    return;
                }
            }
            throw new LogicException('Automatic rollback of the legacy WASLA core tables is disabled because they may predate this migration. Use a reviewed forward migration to reverse changes. No rollback has started.');
        });
    }

    private function option(InputInterface $input, string $name, mixed $default = null): mixed
    {
        try {
            return $input->getOption($name) ?? $default;
        } catch (InvalidArgumentException) {
            return $default;
        }
    }
}
