<?php

namespace App\Console\Commands;

use App\Identity\FirstOwnerEmailDelivery;
use Illuminate\Console\Command;
use Throwable;

final class DeliverFirstOwnerEmail extends Command
{
    protected $signature = 'identity:deliver-email-verifications {--limit=10}';

    protected $description = 'Deliver queued first-Owner verification emails through SMTP.';

    public function handle(FirstOwnerEmailDelivery $delivery): int
    {
        try {
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > 100) {
                $this->error('email_delivery_invalid_limit');

                return self::FAILURE;
            }
            $this->line(json_encode($delivery->deliverDue($limit), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('email_delivery_unavailable');

            return self::FAILURE;
        }
    }
}
