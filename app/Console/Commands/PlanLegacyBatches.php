<?php

namespace App\Console\Commands;

use App\Domain\Migration\BillingNewBatchPlanner;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class PlanLegacyBatches extends Command
{
    protected $signature = 'legacy:plan-billingnew {snapshot : Approved local JSON snapshot} {output : New private output directory}';

    protected $description = 'Split a reconciled BILLINGNEW snapshot into bounded import files without database or network access';

    public function handle(BillingNewBatchPlanner $planner): int
    {
        $input = $this->argument('snapshot');
        $output = $this->argument('output');
        $oldMask = umask(0077);
        try {
            if (! is_file($input) || ! is_readable($input)) {
                throw new InvalidArgumentException('Input must be a readable local file.');
            }
            if (file_exists($output) || is_link($output)) {
                throw new InvalidArgumentException('Output directory must not exist.');
            }
            $bytes = file_get_contents($input, false, null, 0, BillingNewBatchPlanner::MAX_INPUT_BYTES + 1);
            if ($bytes === false || strlen($bytes) > BillingNewBatchPlanner::MAX_INPUT_BYTES) {
                throw new InvalidArgumentException('Input exceeds 8 MiB or cannot be read.');
            }
            $snapshot = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($snapshot) || array_is_list($snapshot)) {
                throw new InvalidArgumentException('Expected one JSON snapshot object.');
            }
            $plan = $planner->plan($snapshot);
            if (! @mkdir($output, 0700)) {
                throw new RuntimeException('Cannot create new private output directory.');
            }
            foreach ($plan['batches'] as $batch) {
                $this->write($output.'/'.$batch['file'], $batch['bytes']);
            }
            // The manifest is written last. No manifest means incomplete output; do not import.
            $this->write($output.'/manifest.json', json_encode($plan['manifest'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n");
        } catch (ValidationException) {
            $this->error('Snapshot validation failed. Check supported access types, explicit mappings, field whitelist, and source balances; no customer values are logged.');

            return self::FAILURE;
        } catch (JsonException) {
            $this->error('Invalid JSON or encoding. No import performed.');

            return self::FAILURE;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            umask($oldMask);
        }

        $this->info('Prepared '.$plan['manifest']['batch_count'].' private import batch(es). Review manifest and stage each file; nothing imported.');

        return self::SUCCESS;
    }

    private function write(string $path, string $bytes): void
    {
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException('Output incomplete. Do not import without a verified manifest.');
        }
        try {
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $written = fwrite($file, substr($bytes, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Output incomplete. Do not import without a verified manifest.');
                }
                $offset += $written;
            }
        } finally {
            fclose($file);
        }
    }
}
