<?php

namespace App\Console\Commands;

use App\Identity\PasswordResetDelivery;
use App\Identity\PasswordResetNoticeDelivery;
use Illuminate\Console\Command;
use Throwable;

final class DeliverPasswordRecoveryEmail extends Command
{
    protected $signature = 'identity:deliver-password-recovery {--limit=10}';

    protected $description = 'Deliver queued staff and Owner reset links, then reset security notices, through SMTP.';

    /** The limit bounds each worker separately; output is counts or a fixed error code only. */
    public function handle(PasswordResetDelivery $links, PasswordResetNoticeDelivery $notices): int
    {
        try {
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > 100) {
                $this->error('email_delivery_invalid_limit');

                return self::FAILURE;
            }
            $this->line(json_encode(['links' => $links->deliverDue($limit), 'notices' => $notices->deliverDue($limit)], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('email_delivery_unavailable');

            return self::FAILURE;
        }
    }
}
