<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\EmployeeVisaRequests;
use App\Visa\VisaEntryCorrection;
use App\Visa\VisaFileCandidate;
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
 * The creator's own entry correction: only the fields the head selected are editable, every other approved value is
 * shown read-only and never posted; VisaEntryCorrection::resubmit enforces exactly the selected keys.
 * The same POST also serves the no-JavaScript catalog picker (intent search/page/pick/clear/mode): it redraws the form
 * with every typed value and the chosen catalog ID, and saves nothing. No draft is kept in the session.
 */
final class EmployeeVisaCorrectionController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    /** Catalog field => picker kind. */
    private const KINDS = ['country_id' => 'country', 'visa_type_id' => 'type', 'service_id' => 'service', 'supplier_id' => 'supplier'];

    /** Same contract as VisaRequestInput: a visa never carries a service, a service never a visa type, other neither. */
    private const NOT_FOR_MODE = ['visa' => ['service_id'], 'service' => ['visa_type_id'], 'other' => ['visa_type_id', 'service_id']];

    private const INTENT = '/\A(?:save|search:(country|type|service|supplier)|page:(country|type|service|supplier):([1-9][0-9]{0,4})|pick:(country|type|service|supplier):([1-9][0-9]{0,18})|clear:(country|type|service|supplier)|mode:(visa|service|other))\z/';

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly EmployeeVisaRequests $requests,
        private readonly VisaEntryCorrection $entry,
    ) {}

    /** The correction form with a fresh key, or the read-only notice when nothing waits for this employee. */
    public function edit(Request $request, string $publicId): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);
            $item = $this->requests->correction($request->session(), $publicId);
            abort_if($item === null, 404);
            $values = $item->round === null || $item->base === null ? [] : $this->initial($item);

            return $this->form($request, $shell, $item, $values + ['key' => bin2hex(random_bytes(16)),
                'expected_round' => (string) ($item->round->round_number ?? ''), 'expected_version' => (string) ($item->round->base_version ?? '')]);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
    }

    public function update(Request $request, string $publicId): Response|RedirectResponse
    {
        $posted = $this->posted($request);
        try {
            $shell = $this->shell($request);
            $item = $this->requests->correction($request->session(), $publicId);
            $chosen = $item === null ? [] : $this->chosen($request, $item, $posted['values']);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('visa_correction_unavailable', ['exception' => $error::class]);

            return response()->view('visa.reviews.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $this->locale($request)])], 503, self::NO_STORE);
        }
        abort_if($item === null, 404);
        $open = $item->round !== null && $item->base !== null;
        if ($posted['intent'] !== 'save') {
            // The picker only redraws an open form. Nothing waiting (or an unsupported shape) shows the honest state instead.
            if (! $open) {
                return $this->form($request, $shell, $item, [], 409);
            }
            if (preg_match(self::INTENT, $posted['intent'], $match) !== 1) {
                return $this->form($request, $shell, $item, $posted + ['errors' => ['form' => [__('visa_entry.invalid')]]], 422);
            }

            return $this->picker($request, $shell, $item, $posted, array_column($item->round->fields, 'key'), $match);
        }

        // A save always reaches the service, even when no round waits here any more: the same key and payload replay a
        // resubmission whose response was lost, and a new key is refused there with its own stale/state error.

        try {
            // A returned file set is posted as the ticked keep_files[] plus new attachments[]; uploads without it are passed on
            // so the service refuses them explicitly.
            $values = $this->submitted($posted['values']);
            // A lost successful response closes the round's editing hint, but a same-key multipart retry must still carry
            // its original keep list. The domain command verifies the historical selection and the complete payload hash.
            if (($open && in_array(VisaFileCandidate::FIELD, array_column($item->round->fields, 'key'), true))
                || $request->input('files_shown') === '1') {
                $values[VisaFileCandidate::FIELD] = $posted['keep'];
            }
            $result = $this->entry->resubmit($request->session(), $publicId, $posted['key'], [
                'expected_round' => $posted['expected_round'], 'expected_version' => $posted['expected_version'], 'values' => $values,
            ], $this->uploads($request));
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->form($request, $shell, $item, $posted + ['errors' => $this->errors($error->errors())], 422, $chosen);
        } catch (Throwable $error) {
            // The save may have committed: never report success, keep the key, log the exception class only.
            Log::warning('visa_correction_uncertain', ['exception' => $error::class]);

            return $this->form($request, $shell, $item, $posted + ['outcome' => 'uncertain'], 503, $chosen);
        }

        $request->session()->flash('status', __($result['replayed'] ? 'visa_review_ui.done.replayed' : 'visa_review_ui.done.resubmit', [
            'id' => $result['public_id'], 'round' => $result['round_number'], 'version' => $result['version'],
        ]));

        return redirect()->to(route('staff.visa-requests.show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    /**
     * No-JavaScript catalog choice. Only selected catalog fields can be picked or cleared and only a selected mode can change;
     * the redraw keeps every typed value, the key and the expected round/version. Nothing is saved.
     */
    private function picker(Request $request, array $shell, object $item, array $posted, array $selected, array $match): Response
    {
        [$action, $kind] = explode(':', $posted['intent']) + [1 => null];
        $field = $kind === null ? null : array_search($kind, self::KINDS, true);
        $allowed = $action === 'mode' ? in_array('request_mode', $selected, true) : in_array($field, $selected, true);
        if (! $allowed) {
            return $this->form($request, $shell, $item, $posted + ['errors' => ['form' => [__('visa_entry.not_selected')]]], 422);
        }
        $values = $posted['values'];
        $picker = null;
        if ($action === 'mode') {
            $values['request_mode'] = $match[7];
            // Like the in-place controls, only a selected type or service that the new mode cannot carry is cleared.
            foreach (self::NOT_FOR_MODE[$match[7]] as $child) {
                if (in_array($child, $selected, true)) {
                    $values[$child] = '';
                }
            }
        } elseif ($action === 'pick' || $action === 'clear') {
            $values[$field] = $action === 'pick' ? $match[5] : '';
            // As in creation, a new country leaves no type or service of the previous one; only selected fields can follow.
            if ($kind === 'country') {
                foreach (['visa_type_id', 'service_id'] as $child) {
                    if (in_array($child, $selected, true)) {
                        $values[$child] = '';
                    }
                }
            }
        } else {
            $page = $action === 'page' ? (int) $match[3] : 1;
            $country = $this->value($item, $values, 'country_id');
            $picker = ['kind' => $kind, 'q' => $posted['q'], 'page' => $page, 'options' => null, 'error' => null];
            if (in_array($kind, ['type', 'service'], true) && ($country === null || preg_match('/\A[1-9][0-9]{0,9}\z/', $country) !== 1)) {
                $picker['error'] = __('visa_request_ui.choose_country_first');
            } else {
                // options() reads its page from the request like every paginator; the posted page button sets it.
                $request->query->set('page', (string) $page);
                try {
                    $picker['options'] = $this->requests->options($request->session(), $kind, $country === null ? null : (int) $country, $posted['q']);
                } catch (ValidationException $error) {
                    if (isset($error->errors()['login'])) {
                        return $this->refused($request, $shell, $error);
                    }
                    $picker['error'] = $error->errors()['q'][0] ?? __('visa_request_ui.lookup_invalid');
                }
            }
        }

        return $this->form($request, $shell, $item, ['values' => $values, 'picker' => $picker] + $posted);
    }

    /** The current value of a field on the form: the posted one when selected, otherwise the approved base. */
    private function value(object $item, array $values, string $field): ?string
    {
        $value = in_array($field, array_column($item->round->fields, 'key'), true) ? ($values[$field] ?? null) : $item->base[$field];

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** Selected fields filled with their approved values as form strings. */
    private function initial(object $item): array
    {
        $values = [];
        foreach ($item->round->fields as $field) {
            if ($field->key === VisaFileCandidate::FIELD) {
                continue;
            }
            $base = $item->base[$field->key];
            $values[$field->key] = $field->key === 'passports' ? implode("\n", $base) : (string) ($base ?? '');
        }

        // Every base file starts ticked; the employee unticks what the new set drops.
        return ['values' => $values, 'keep' => array_map(fn (object $file): string => (string) $file->id, $item->base_files ?? []), 'redrawn' => false];
    }

    /** Posted strings only: intent, key, expected round/version, picker search and the values[] of the form. */
    private function posted(Request $request): array
    {
        $string = fn (mixed $value): ?string => is_string($value) ? $value : null;
        $values = $request->input('values');

        return [
            'intent' => $string($request->input('intent')) ?? 'save', 'key' => $string($request->input('idempotency_key')) ?? '',
            'expected_round' => $string($request->input('expected_round')), 'expected_version' => $string($request->input('expected_version')),
            'q' => $string($request->input('q')),
            'keep' => is_array($request->input('keep_files')) ? array_values(array_filter($request->input('keep_files'), 'is_string')) : [],
            'redrawn' => true,
            // Laravel converts an explicitly empty control to null. Keep that deliberate clear; dropping it would falsely
            // report a missing selected field. Arrays and other unexpected values are still rejected as missing by the service.
            'values' => is_array($values) ? array_map(fn (?string $value): string => $value ?? '',
                array_filter($values, fn (mixed $value, mixed $field): bool => (is_string($value) || $value === null) && is_string($field), ARRAY_FILTER_USE_BOTH)) : [],
        ];
    }

    /** The service payload: passports as one number per line (trailing blank lines are layout), everything else as posted. */
    private function submitted(array $values): array
    {
        if (array_key_exists('passports', $values)) {
            $text = rtrim($values['passports'], " \t\r\n");
            $values['passports'] = $text === '' ? [] : preg_split('/\r\n|\r|\n/', $text);
        }

        return $values;
    }

    /** The posted attachments[] as a list of uploaded files; anything else is passed on for the service to refuse. */
    private function uploads(Request $request): mixed
    {
        $files = $request->file('attachments');

        return $files === null ? [] : (is_array($files) ? array_values($files) : [$files]);
    }

    /** Passport positions become readable line messages on the passports control. */
    private function errors(array $errors): array
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            if (preg_match('/\Aattachments\.[0-9]+\z/', (string) $field) === 1) {
                $mapped['attachments'] = [...($mapped['attachments'] ?? []), ...$messages];

                continue;
            }
            if (preg_match('/\Apassports\.([0-9]+)\z/', (string) $field, $match) === 1) {
                foreach ($messages as $message) {
                    $mapped['passports'][] = __('visa_request_ui.passport_line', ['number' => (int) $match[1] + 1]).' '.$message;
                }

                continue;
            }
            $mapped[$field] = [...($mapped[$field] ?? []), ...$messages];
        }

        return $mapped;
    }

    /** Catalog rows named by the form's current catalog values (posted when selected, approved otherwise), whatever their status. */
    private function chosen(Request $request, object $item, array $values): array
    {
        if ($item->round === null || $item->base === null) {
            return [];
        }
        $ids = [];
        foreach (self::KINDS as $field => $kind) {
            $value = $this->value($item, $values, $field);
            $ids[$kind] = $value !== null && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1 ? (int) $value : null;
        }

        return $this->requests->selection($request->session(), $ids);
    }

    /** $chosen is passed when it was read before a save, so a failed save is redrawn without querying again. */
    private function form(Request $request, array $shell, object $item, array $page, int $status = 200, ?array $chosen = null): Response
    {
        return response()->view('visa.requests.correction', $shell + [
            'item' => $item, 'values' => [], 'picker' => null, 'outcome' => null, 'key' => '', 'expected_round' => '', 'expected_version' => '', ...$page,
            'chosen' => $chosen ?? $this->chosen($request, $item, $page['values'] ?? []),
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($page['errors'] ?? [])),
            'catalogLanguageUrl' => route('staff.visa-requests.correction', ['publicId' => $item->public_id, 'lang' => $this->otherLocale($request)]),
        ], $status, self::NO_STORE);
    }

    /** Session rejection goes to sign-in; a valid session without the employee role gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error instanceof ValidationException ? $error->errors() : []);
        }

        return response()->view('visa.requests.forbidden', $shell + [
            'catalogLanguageUrl' => route('staff.home', ['lang' => $this->otherLocale($request)]),
        ], 403, self::NO_STORE);
    }

    /** Same shell data as the other staff pages, read under the current-session check. */
    private function shell(Request $request): array
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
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
