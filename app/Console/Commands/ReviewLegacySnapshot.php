<?php

namespace App\Console\Commands;

use App\Domain\Migration\BillingNewBatchPlanner;
use App\Domain\Migration\BillingNewReadiness;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ReviewLegacySnapshot extends Command
{
    protected $signature = 'legacy:review-billingnew {snapshot : Local whitelisted BILLINGNEW snapshot} {output : New private review directory}';

    protected $description = 'List missing migration fields and reconciliation blockers without importing or inferring customer data';

    public function handle(BillingNewReadiness $readiness): int
    {
        $oldMask = umask(0077);
        try {
            $input = $this->argument('snapshot');
            $output = $this->argument('output');
            if (! is_file($input) || ! is_readable($input) || file_exists($output) || is_link($output)) {
                throw new InvalidArgumentException('Use a readable snapshot and a new private output directory.');
            }
            $bytes = file_get_contents($input, false, null, 0, BillingNewBatchPlanner::MAX_INPUT_BYTES + 1);
            if ($bytes === false || strlen($bytes) > BillingNewBatchPlanner::MAX_INPUT_BYTES) {
                throw new InvalidArgumentException('Snapshot exceeds 8 MiB or cannot be read.');
            }
            $snapshot = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($snapshot) || array_is_list($snapshot)) {
                throw new InvalidArgumentException('Expected one JSON snapshot object.');
            }
            $report = $readiness->review($snapshot);
            if (! @mkdir($output, 0700)) {
                throw new RuntimeException('Cannot create private review directory.');
            }
            $this->write($output.'/enrichment-required.json', [
                'format' => 'billingnew-enrichment-review-v1', 'source' => $report['source'], 'source_digest' => $report['source_digest'],
                'instruction' => 'Supply verified values in a new source snapshot. This worksheet is not an import payload; never infer segment or address from coordinates, name or access type.',
                'services' => $report['enrichment_required'],
            ]);
            $this->write($output.'/readiness.json', $report);
        } catch (ValidationException|JsonException) {
            $this->error('Invalid snapshot structure or unapproved fields. No customer values are logged and no import was performed.');

            return self::FAILURE;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            umask($oldMask);
        }
        $this->info($report['status'].': '.$report['blocked_services'].' service(s) require review. Private report and enrichment worksheet written; no database or network changes.');

        return self::SUCCESS;
    }

    private function write(string $path, array $data): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Review output is incomplete; do not use it as an approved snapshot.');
        }
        try {
            $bytes = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $written = fwrite($handle, substr($bytes, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Review output is incomplete.');
                }
                $offset += $written;
            }
        } finally {
            fclose($handle);
        }
    }
}
