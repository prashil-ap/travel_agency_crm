<?php

namespace App\Domain\Platform\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Consistent, compressed MySQL backup of the whole platform database (all tenants), with retention.
 *
 *   php artisan backup:database                 # writes storage/app/backups/db-YYYYmmdd-HHiiss.sql.gz
 *   php artisan backup:database --keep=30       # also deletes backups older than 30 days
 *
 * --single-transaction gives a consistent snapshot without locking InnoDB tables. The password is
 * passed through the MYSQL_PWD environment variable, never on the command line. Copy the backup
 * folder off the server (object storage) — a backup on the same disk is not a backup. Restore steps:
 * docs/DEPLOYMENT.md.
 */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database {--keep= : Days of backups to keep (default BACKUP_KEEP_DAYS or 14)}';

    protected $description = 'Dump the database to a compressed, timestamped file and prune old backups';

    public function handle(): int
    {
        $db = config('database.connections.'.config('database.default'));
        if (($db['driver'] ?? null) !== 'mysql' && ($db['driver'] ?? null) !== 'mariadb') {
            $this->error('Only MySQL / MariaDB backups are supported.');

            return self::FAILURE;
        }

        $dir = storage_path('app/backups');
        File::ensureDirectoryExists($dir, 0750);
        $file = $dir.'/db-'.now()->format('Ymd-His').'.sql.gz';
        $dump = env('BACKUP_MYSQLDUMP_PATH', 'mysqldump');

        $process = new Process([
            // No --routines: the app defines none, and it needs a global privilege (SHOW_ROUTINE)
            // the least-privilege app user does not have. --no-tablespaces avoids needing PROCESS.
            $dump, '--single-transaction', '--quick', '--triggers', '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '-h', (string) $db['host'], '-P', (string) $db['port'], '-u', (string) $db['username'], (string) $db['database'],
        ], null, ['MYSQL_PWD' => (string) $db['password']], null, 3600);

        $gz = gzopen($file, 'wb6');
        $process->run(function ($type, $buffer) use ($gz) {
            if ($type === Process::OUT) {
                gzwrite($gz, $buffer);
            }
        });
        gzclose($gz);

        if (! $process->isSuccessful()) {
            @unlink($file);
            $this->error('Backup failed: '.trim($process->getErrorOutput()));

            return self::FAILURE;
        }

        $keep = (int) ($this->option('keep') ?? env('BACKUP_KEEP_DAYS', 14));
        $pruned = 0;
        foreach (File::glob($dir.'/db-*.sql.gz') as $old) {
            if ($keep > 0 && filemtime($old) < now()->subDays($keep)->getTimestamp()) {
                File::delete($old);
                $pruned++;
            }
        }

        $this->info('Backup written: '.basename($file).' ('.number_format(filesize($file) / 1024, 1).' KB)'.($pruned ? ", pruned {$pruned} old backup(s)" : ''));

        return self::SUCCESS;
    }
}
