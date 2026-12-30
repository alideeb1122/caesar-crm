<?php

namespace App\Reservations;

use RuntimeException;

/**
 * RES-B2-30: an authorized file whose only copy is on B2 cannot be reached right now (circuit open, outage, missing or changed
 * object). Shown as "try again shortly", never as removed; the message names no storage detail.
 */
final class AttachmentTemporarilyUnavailable extends RuntimeException {}
