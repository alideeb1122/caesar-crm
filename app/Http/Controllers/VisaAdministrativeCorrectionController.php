<?php

namespace App\Http\Controllers;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use App\Visa\VisaAdministrativeCorrection;
use App\Visa\VisaAdministrativeCorrectionReads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The administrative correction screen after the lock: the VISA head's page and the Owner's exceptional page over the same
 * VisaAdministrativeCorrection command. VisaAdministrativeCorrectionReads authorizes every read and the command every save;
 * this controller only maps the native form to the command payload. Each field is changed only when its "correct" box is
 * ticked; everything else is never sent as a value. A failed save is redrawn with exactly what was posted (key, expected
 * version and notice, reason, ticks and values). Nothing is kept in the session except the success message.
 */
final class VisaAdministrativeCorrectionController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly VisaAdministrativeCorrectionReads $reads,
        private readonly VisaAdministrativeCorrection $corrections,
    ) {}

    public function edit(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->editing($request, $publicId, false);
    }

    public function update(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->saving($request, $publicId, false);
    }

    /** The Owner's exception: same command, reason and checks; the actor is the Owner. */
    public function ownerEdit(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->editing($request, $publicId, true);
    }

    public function ownerUpdate(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->saving($request, $publicId, true);
    }

    private function editing(Request $request, string $publicId, bool $asOwner): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request, $asOwner);
            $item = $asOwner ? $this->reads->forOwner($request->session(), $publicId) : $this->reads->forHead($request->session(), $publicId);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
        abort_if($item === null, 404);

        return $this->form($request, $shell, $item, [
            'key' => bin2hex(random_bytes(16)), 'expected_version' => (string) $item->current_version,
            'expected_notification_id' => (string) ($item->notice?->id ?? ''),
        ]);
    }

    private function saving(Request $request, string $publicId, bool $asOwner): Response|RedirectResponse
    {
        $posted = $this->posted($request);
        try {
            $shell = $this->shell($request, $asOwner);
            $item = $asOwner ? $this->reads->forOwner($request->session(), $publicId) : $this->reads->forHead($request->session(), $publicId);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('visa_admin_correction_unavailable', ['exception' => $error::class]);

            return response()->view('visa.reviews.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr',
                'back' => route($asOwner ? 'owner.home' : 'staff.home', ['lang' => $this->locale($request)])], 503, self::HEADERS);
        }
        abort_if($item === null, 404);

        // Only ticked fields are sent; a ticked key without a value (or an unknown one) reaches the command and is refused there.
        $values = [];
        foreach ($posted['change'] as $field) {
            $values[$field] = $posted['values'][$field] ?? null;
        }
        if (is_string($values['passports'] ?? null)) {
            $text = rtrim($values['passports'], " \t\r\n");
            $values['passports'] = $text === '' ? [] : preg_split('/\r\n|\r|\n/', $text);
        }
        $payload = ['expected_version' => $posted['expected_version'], 'expected_notification_id' => $posted['expected_notification_id'],
            'reason' => $posted['reason'], 'values' => $values, 'currency_only_confirmed' => $posted['currency_only_confirmed']];
        try {
            $result = $this->corrections->{$asOwner ? 'owner' : 'head'}($request->session(), $publicId, $posted['key'], $payload);
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->form($request, $shell, $item, $posted + ['errors' => $this->errors($error->errors())], 422);
        } catch (Throwable $error) {
            // The save may have committed: never report success, keep the key, log the exception class only.
            Log::warning('visa_admin_correction_uncertain', ['exception' => $error::class]);

            return $this->form($request, $shell, $item, $posted + ['outcome' => 'uncertain'], 503);
        }

        $request->session()->flash('status', __('visa_admin.done.'.($result['replayed'] ? 'replayed' : 'saved'), [
            'id' => $result['public_id'], 'version' => $result['version'],
        ]));

        return redirect()->to(route(($asOwner ? 'owner' : 'staff').'.visa-admin-corrections.edit', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    /** Posted strings only: key, expected numbers, reason, ticked fields, values[] and the currency acknowledgement. */
    private function posted(Request $request): array
    {
        $string = fn (mixed $value): ?string => is_string($value) ? $value : null;
        $values = $request->input('values');
        $change = $request->input('change');

        return [
            'key' => $string($request->input('idempotency_key')) ?? '',
            'expected_version' => $string($request->input('expected_version')),
            'expected_notification_id' => $string($request->input('expected_notification_id')),
            'reason' => $string($request->input('reason')),
            'change' => is_array($change) ? array_values(array_unique(array_filter($change, 'is_string'))) : [],
            // Laravel converts an explicitly empty control to null; that deliberate clear is kept as an empty string.
            'values' => is_array($values) ? array_map(fn (?string $value): string => $value ?? '',
                array_filter($values, fn (mixed $value, mixed $field): bool => (is_string($value) || $value === null) && is_string($field), ARRAY_FILTER_USE_BOTH)) : [],
            'currency_only_confirmed' => $request->input('currency_only_confirmed') === '1',
        ];
    }

    /** values.* selection errors and passport positions become messages on their controls; everything else stays as given. */
    private function errors(array $errors): array
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            if (preg_match('/\Apassports\.([0-9]+)\z/', (string) $field, $match) === 1) {
                $messages = array_map(fn (string $message): string => __('visa_request_ui.passport_line', ['number' => (int) $match[1] + 1]).' '.$message, $messages);
                $field = 'passports';
            } elseif (str_starts_with((string) $field, 'values.')) {
                $field = substr((string) $field, 7);
            }
            $mapped[$field] = [...($mapped[$field] ?? []), ...$messages];
        }

        return $mapped;
    }

    private function form(Request $request, array $shell, object $item, array $page, int $status = 200): Response
    {
        $page = ['change' => [], 'values' => [], 'reason' => null, 'currency_only_confirmed' => false, 'outcome' => null, ...$page];
        $prefix = $shell['asOwner'] ? 'owner' : 'staff';

        return response()->view('visa.admin.correction', [...$shell, ...$page,
            'item' => $item,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($page['errors'] ?? [])),
            'action' => route($prefix.'.visa-admin-corrections.update', ['publicId' => $item->public_id, 'lang' => $shell['locale']]),
            'reload' => route($prefix.'.visa-admin-corrections.edit', ['publicId' => $item->public_id, 'lang' => $shell['locale']]),
            'back' => $shell['asOwner'] ? route('owner.finance-delivery', ['lang' => $shell['locale']])
                : route('staff.visa-changes.show', ['publicId' => $item->public_id, 'lang' => $shell['locale']]),
            'catalogLanguageUrl' => route($prefix.'.visa-admin-corrections.edit', ['publicId' => $item->public_id, 'lang' => $this->otherLocale($request)]),
        ], $status, self::HEADERS);
    }

    /** Session rejection goes to sign-in; a valid staff session without the head role gets the branded 403, the Owner a 404. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        }
        abort_if($shell['asOwner'], 404);

        return response()->view('visa.reviews.forbidden', $shell + [
            'message' => __('visa_admin.forbidden'),
            'catalogLanguageUrl' => route('staff.home', ['lang' => $this->otherLocale($request)]),
        ], 403, self::HEADERS);
    }

    /** The staff shell after the current-session check, or the Owner shell after the Owner's touch-then-current check. */
    private function shell(Request $request, bool $asOwner): array
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        if ($asOwner) {
            $this->owners->touch($request->session());

            return OwnerController::presentation($locale, $this->owners->current($request->session()), 'visa') + [
                'role' => 'owner', 'asOwner' => true, 'shellLayout' => 'owner.layout',
            ];
        }
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'asOwner' => false];
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }

    private function otherLocale(Request $request): string
    {
        return $this->locale($request) === 'ar' ? 'en' : 'ar';
    }
}
