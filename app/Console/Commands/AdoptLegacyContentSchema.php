<?php

namespace App\Console\Commands;

use App\Services\LegacySchemaAdoption;
use Illuminate\Console\Command;
use Throwable;

class AdoptLegacyContentSchema extends Command
{
    protected $signature = 'content-schema:adopt {--plan= : Write a dry-run JSON inventory to a new file} {--apply= : Apply an exact reviewed JSON plan} {--approve= : Exact approval_digest from the reviewed plan} {--confirm-provenance : Attest every mapping is application-owned, using independent deployment/backup records}';

    protected $description = 'Inventory and explicitly adopt verified legacy content tables without DDL or data changes';

    public function handle(LegacySchemaAdoption $adoption): int
    {
        try {
            if ($this->option('apply')) {
                if ($this->option('plan') || ! $this->option('confirm-provenance') || ! $this->option('approve')) {
                    throw new \InvalidArgumentException('Apply requires --approve=DIGEST and --confirm-provenance, without --plan.');
                }
                $plan = json_decode(file_get_contents($this->option('apply')), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($plan)) {
                    throw new \InvalidArgumentException('Plan must be a JSON object.');
                }
                $count = $adoption->adopt($plan, $this->option('approve'));
                $this->info("Adopted {$count} tables; all mappings verified (existing matching rows preserved).");
            } else {
                if ($this->option('approve') || $this->option('confirm-provenance')) {
                    throw new \InvalidArgumentException('Approval flags require --apply.');
                }
                $json = json_encode($adoption->plan(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
                if ($path = $this->option('plan')) {
                    $file = fopen($path, 'x');
                    if (! $file) {
                        throw new \InvalidArgumentException('Plan destination must be a new writable file.');
                    }
                    try {
                        if (fwrite($file, $json) !== strlen($json)) {
                            throw new \RuntimeException('Incomplete plan write.');
                        }
                    } finally {
                        fclose($file);
                    }
                    $this->info('Dry-run plan written. Review every mapping and provenance before approval.');
                } else {
                    $this->line($json);
                }
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
