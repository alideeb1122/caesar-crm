<?php

namespace App\Console\Commands;

use App\Finance\FinanceDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeliverFinanceNotifications extends Command
{
    protected $signature = 'finance:deliver-notifications {--limit=10}';

    protected $description = 'Deliver due approved finance notifications to their recipient snapshots through SMTP.';

    /** The limit bounds recipient attempts and lease recoveries together; output is counts or a fixed error code only. */
    public function handle(FinanceDelivery $delivery): int
    {
        try {
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > 100) {
                $this->error('finance_delivery_invalid_limit');

                return self::FAILURE;
            }
            $this->line(json_encode($delivery->deliverDue($limit), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            Log::error('finance_delivery_unavailable', ['exception' => $error::class]);
            $this->error('finance_delivery_unavailable');

            return self::FAILURE;
        }
    }
}
