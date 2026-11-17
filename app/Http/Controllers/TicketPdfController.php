<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Reservations\TicketCreatorAccess;
use App\Reservations\TicketPdfSuggestions;
use App\Reservations\TicketPdfText;
use App\Reservations\TicketPendingUploads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * TKT-PDF-INTAKE: suggested fields from one ticket PDF for the create form, for the same active RESERVATIONS employee or head
 * who may create tickets. The upload passes the ticket attachment checks, is read from its temporary upload only and is never
 * stored, attached, marked scanned or logged; no ticket, file, command or finance notice is written. The employee reviews the
 * suggestions in the form, attaches the files and saves it through the normal create path.
 */
final class TicketPdfController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    /** Form order of the suggested fields and their form labels. */
    private const LABELS = [
        'pnr' => 'reservation_ticket_ui.fields.pnr', 'booking_reference' => 'reservation_ticket_ui.fields.booking_reference',
        'passenger_name' => 'reservation_ticket_ui.fields.passenger_name', 'flight_datetime' => 'reservation_ticket_ui.fields.flight_datetime',
    ];

    public function __construct(
        private readonly TicketCreatorAccess $access,
        private readonly StaffSessions $sessions,
        private readonly TicketPendingUploads $uploads,
        private readonly TicketPdfText $text,
        private readonly TicketPdfSuggestions $suggestions,
    ) {}

    public function read(Request $request): JsonResponse
    {
        app()->setLocale($request->query('lang') === 'en' ? 'en' : 'ar');
        try {
            // Authorized before the file is touched, and outside the session transaction while the PDF is read.
            $this->access->asCreator($request->session(), fn (): null => null);
            $this->sessions->touch($request->session());
        } catch (AuthorizationException) {
            return $this->json(['message' => __('reservation_ticket.forbidden')], 403);
        } catch (ValidationException) {
            return $this->json(['message' => __('reservation_ticket_ui.session_expired')], 401);
        }
        try {
            $file = $this->uploads->inspect([$request->file('pdf')])[0];
        } catch (ValidationException $error) {
            return $this->json(['status' => 'invalid_file', 'message' => $error->errors()['attachments.0'][0] ?? __('reservation_ticket.file_invalid')], 422);
        }
        if ($file['mime_type'] !== 'application/pdf') {
            return $this->json(['status' => 'not_pdf', 'message' => __('reservation_ticket_pdf.not_pdf')], 422);
        }

        try {
            $lines = $this->text->lines((string) file_get_contents($file['path']));
        } catch (Throwable $error) {
            $known = $error instanceof RuntimeException && in_array($error->getCode(), [TicketPdfText::ENCRYPTED, TicketPdfText::MALFORMED, TicketPdfText::TOO_COMPLEX], true);
            if (! $known) {
                // Never the message or trace: they may quote the file's content.
                Log::warning('reservation_ticket_pdf_unreadable', ['exception' => $error::class]);
            }

            return $this->outcome($known && $error->getCode() === TicketPdfText::ENCRYPTED ? 'encrypted' : 'unreadable');
        }
        if ($lines === []) {
            return $this->outcome('no_text');
        }
        $result = $this->suggestions->suggest($lines);
        if ($result['format'] === null) {
            return $this->outcome('unrecognized');
        }

        $fields = [];
        $notes = [];
        foreach (self::LABELS as $field => $label) {
            if (isset($result['fields'][$field])) {
                $fields[] = ['field' => $field, 'label' => __($label), 'value' => $result['fields'][$field]];
            } elseif (isset($result['missing'][$field])) {
                $notes[] = ['field' => $field, 'label' => __($label), 'message' => __('reservation_ticket_pdf.missing.'.$result['missing'][$field], ['field' => __($label)])];
            }
        }
        $partial = array_diff($result['missing'], ['not_in_layout']) !== [];

        return $this->json([
            'status' => $partial ? 'partial' : 'recognized',
            'message' => __('reservation_ticket_pdf.'.($partial ? 'partial' : 'recognized'), ['layout' => __('reservation_ticket_pdf.formats.'.$result['format'])]),
            'fields' => $fields, 'notes' => $notes,
            'reminders' => array_values(array_filter([isset($result['fields']['flight_datetime']) ? __('reservation_ticket_pdf.time_note') : null, __('reservation_ticket_pdf.attach_note')])),
        ]);
    }

    /** A file that yields no suggestions: the form keeps what was typed and the message says why. */
    private function outcome(string $status): JsonResponse
    {
        return $this->json(['status' => $status, 'message' => __('reservation_ticket_pdf.'.$status), 'fields' => [], 'notes' => [], 'reminders' => []]);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, self::HEADERS);
    }
}
