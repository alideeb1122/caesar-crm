<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\EmployeeVisaRequests;
use App\Visa\VisaChangeRequests;
use App\Visa\VisaChangeReviews;
use App\Visa\VisaFileCandidate;
use App\Visa\VisaVersionChange;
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
 * The creator's operational change of an own request (VisaChangeRequests propose/resubmit). A proposal changes only the
 * supplier and/or status the employee ticks (S19); a correction only those the head flagged. Everything else is shown read-only and is
 * never posted as a value. The form posts to its own command route, so a lost response is retried against the same
 * command with the same key and payload whatever the request's state has become; nothing is rebuilt from the current state.
 * The same POST serves the no-JavaScript field selection and catalog picker (intent select/search/page/pick/clear/mode):
 * it redraws the whole form with everything typed and saves nothing. No draft is kept in the session.
 */
final class EmployeeVisaChangeController extends Controller
{
    public const COMMANDS = ['propose', 'resubmit'];

    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    /** Catalog field => picker kind. */
    private const KINDS = ['country_id' => 'country', 'visa_type_id' => 'type', 'service_id' => 'service', 'supplier_id' => 'supplier'];

    /** Same contract as VisaRequestInput: a visa never carries a service, a service never a visa type, other neither. */
    private const NOT_FOR_MODE = ['visa' => ['service_id'], 'service' => ['visa_type_id'], 'other' => ['visa_type_id', 'service_id']];

    private const INTENT = '/\A(?:save|select|search:(country|type|service|supplier)|page:(country|type|service|supplier):([1-9][0-9]{0,4})|pick:(country|type|service|supplier):([1-9][0-9]{0,18})|clear:(country|type|service|supplier)|mode:(visa|service|other))\z/';

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly EmployeeVisaRequests $requests,
        private readonly VisaChangeReviews $reviews,
        private readonly VisaChangeRequests $changes,
    ) {}

    /** The proposal or correction form that the request's state allows, with a fresh key; otherwise the honest state and history. */
    public function edit(Request $request, string $publicId): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);
            $item = $this->reviews->forEmployee($request->session(), $publicId);
            abort_if($item === null, 404);
            $command = $item->anchor !== null ? 'resubmit' : 'propose';
            $page = ['key' => bin2hex(random_bytes(16)), 'expected_version' => (string) $item->current_version,
                'expected_proposal' => $item->anchor === null ? '' : (string) end($item->active->proposals)->proposal_number];
            if ($command === 'resubmit') {
                $page['values'] = $this->fill([], $this->selected($item, 'resubmit', []), $item->anchor);
            }
            // Every anchor file starts ticked when the file set is edited; the employee unticks what the new set drops.
            $page['keep'] = array_map(fn (object $file): string => (string) $file->id, $command === 'resubmit' ? ($item->anchor_files ?? []) : $item->files);
            $page['redrawn'] = false;

            return $this->form($request, $shell, $item, $command, $page);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
    }

    public function update(Request $request, string $publicId, string $command): Response|RedirectResponse
    {
        $posted = $this->posted($request);
        try {
            $shell = $this->shell($request);
            $item = $this->reviews->forEmployee($request->session(), $publicId);
            $chosen = $item === null ? [] : $this->chosen($request, $item, $command, $posted);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('visa_change_form_unavailable', ['exception' => $error::class]);

            return response()->view('visa.reviews.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $this->locale($request)])], 503, self::NO_STORE);
        }
        abort_if($item === null, 404);
        $selected = $this->selected($item, $command, $posted['change']);

        if ($posted['intent'] !== 'save') {
            // Redraws only an open form; nothing waiting (or an unsupported shape) shows the honest state instead.
            if (! $this->open($item, $command)) {
                return $this->form($request, $shell, $item, $command, [], 409);
            }
            if (preg_match(self::INTENT, $posted['intent'], $match) !== 1) {
                return $this->form($request, $shell, $item, $command, $posted + ['errors' => ['form' => [__('visa_change_ui.invalid_action')]]], 422);
            }
            if ($posted['intent'] === 'select') {
                // Newly ticked fields start from the approved value; untouched ones keep what was typed. A newly ticked file
                // set starts with every current file kept.
                $keep = ! $posted['files_shown']
                    ? array_map(fn (object $file): string => (string) $file->id, $item->files) : $posted['keep'];

                return $this->form($request, $shell, $item, $command, ['values' => $this->fill($posted['values'], $selected, $item->base), 'keep' => $keep] + $posted);
            }

            return $this->picker($request, $shell, $item, $command, $posted, $selected, $match);
        }

        // A save always reaches the service, even when the form is no longer open: the same key and payload replay a
        // command whose response was lost, and a new key is refused there with its own stale/state error.
        $values = $posted['values'];
        if (in_array(VisaFileCandidate::FIELD, $selected, true)) {
            $values[VisaFileCandidate::FIELD] = $posted['keep'];
        }
        if ($command === 'propose') {
            // The refund pair is drawn with the status; when it was not on the posted form the service asks for it.
            $missing = array_diff($selected, VisaVersionChange::REFUND, array_keys($values));
            if ($missing !== []) {
                return $this->form($request, $shell, $item, $command, $posted + ['errors' => ['form' => [__('visa_change_ui.select_first')]]], 422, $chosen);
            }
            // Unticked supplier/status values are ignored; any other posted key (a closed field, private snapshot keys, derived profit)
            // is not on this form and is passed on for explicit refusal.
            $values = array_intersect_key($values, array_flip($selected)) + array_diff_key($values, array_flip(VisaChangeRequests::EMPLOYEE_FIELDS));
        }
        $payload = ['expected_version' => $posted['expected_version'], 'values' => $this->submitted($values),
            'employee_note' => $posted['employee_note'], 'currency_only_confirmed' => $posted['currency_only_confirmed']];
        if ($command === 'resubmit') {
            $payload = ['expected_proposal' => $posted['expected_proposal']] + $payload;
        }

        try {
            $files = $request->file('attachments');
            $result = $this->changes->{$command}($request->session(), $publicId, $posted['key'], $payload,
                $files === null ? [] : (is_array($files) ? array_values($files) : [$files]));
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->form($request, $shell, $item, $command, $posted + ['errors' => $this->errors($error->errors())], 422, $chosen);
        } catch (Throwable $error) {
            // The save may have committed: never report success, keep the key, log the exception class only.
            Log::warning('visa_change_form_uncertain', ['exception' => $error::class, 'command' => $command]);

            return $this->form($request, $shell, $item, $command, $posted + ['outcome' => 'uncertain'], 503, $chosen);
        }

        $request->session()->flash('status', __('visa_change_ui.done.'.($result['replayed'] ? 'replayed' : $command), [
            'id' => $result['public_id'], 'proposal' => $result['proposal_number'], 'version' => $result['version'],
        ]));

        return redirect()->to(route('staff.visa-requests.change', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    /** Whether $command's form is open on the request as read: a proposal on an unlocked, unguarded current version, a correction on a rejected proposal. */
    private function open(object $item, string $command): bool
    {
        return $command === 'resubmit' ? $item->anchor !== null
            : $item->base !== null && ! $item->locked && ! $item->entry_open && $item->active === null;
    }

    /** Editable fields (S19 supplier and status only): the ticked ones for a proposal, the flagged ones of the latest rejected proposal for a correction. */
    private function selected(object $item, string $command, array $ticked): array
    {
        if ($command === 'propose') {
            return VisaChangeRequests::forEmployee(array_diff($ticked, VisaVersionChange::REFUND));
        }
        if ($item->anchor === null) {
            return [];
        }
        $latest = end($item->active->proposals);

        // A status flagged before S15-VISA-FIN brings its refund pair, as the service accepts it; a field flagged before S19 stays closed.
        return VisaChangeRequests::forEmployee(array_column(array_filter($latest->fields, fn (object $field): bool => $field->flagged), 'key'));
    }

    /** $values with every selected field that has no posted value filled from $from as a form string. */
    private function fill(array $values, array $selected, ?array $from): array
    {
        foreach ($selected as $field) {
            if (! array_key_exists($field, $values) && $from !== null && $field !== VisaFileCandidate::FIELD) {
                $values[$field] = $this->string($from[$field] ?? null);
            }
        }

        return $values;
    }

    private function string(mixed $value): string
    {
        return is_array($value) ? implode("\n", $value) : (string) ($value ?? '');
    }

    /**
     * No-JavaScript catalog choice. Only selected catalog fields can be picked or cleared and only a selected mode can change;
     * the redraw keeps every typed value, the key and the expected numbers. Nothing is saved.
     */
    private function picker(Request $request, array $shell, object $item, string $command, array $posted, array $selected, array $match): Response
    {
        [$action, $kind] = explode(':', $posted['intent']) + [1 => null];
        $field = $kind === null ? null : array_search($kind, self::KINDS, true);
        $allowed = $action === 'mode' ? in_array('request_mode', $selected, true) : in_array($field, $selected, true);
        if (! $allowed) {
            return $this->form($request, $shell, $item, $command, $posted + ['errors' => ['form' => [__('visa_change_ui.not_selected')]]], 422);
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
            // A new country leaves no type or service of the previous one; only selected fields can follow.
            if ($kind === 'country') {
                foreach (['visa_type_id', 'service_id'] as $child) {
                    if (in_array($child, $selected, true)) {
                        $values[$child] = '';
                    }
                }
            }
        } else {
            $page = $action === 'page' ? (int) $match[3] : 1;
            $country = $this->value($item, $command, $selected, $values, 'country_id');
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

        return $this->form($request, $shell, $item, $command, ['values' => $values, 'picker' => $picker] + $posted);
    }

    /** The current value of a field on the form: the posted one when selected, otherwise the read-only context value. */
    private function value(object $item, string $command, array $selected, array $values, string $field): ?string
    {
        $context = $command === 'resubmit' ? $item->anchor : $item->base;
        $value = in_array($field, $selected, true) ? ($values[$field] ?? null) : ($context[$field] ?? null);

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** Posted strings only: intent, key, expected numbers, picker search, ticked fields, values[], the note and the currency acknowledgement. */
    private function posted(Request $request): array
    {
        $string = fn (mixed $value): ?string => is_string($value) ? $value : null;
        $values = $request->input('values');
        $change = $request->input('change');

        return [
            'intent' => $string($request->input('intent')) ?? 'save', 'key' => $string($request->input('idempotency_key')) ?? '',
            'expected_version' => $string($request->input('expected_version')), 'expected_proposal' => $string($request->input('expected_proposal')),
            'q' => $string($request->input('q')),
            'change' => is_array($change) ? array_values(array_unique(array_filter($change, 'is_string'))) : [],
            // Whether the keep checkboxes were on the posted form, so a newly ticked file set can start fully kept.
            'files_shown' => $request->input('files_shown') === '1',
            'keep' => is_array($request->input('keep_files')) ? array_values(array_filter($request->input('keep_files'), 'is_string')) : [],
            'redrawn' => true,
            // Laravel converts an explicitly empty control to null. Keep that deliberate clear; arrays and other unexpected
            // values are dropped and then reported missing by the service. Unsupported keys survive as null so malformed
            // profit/private snapshot values cannot disappear before the domain explicitly refuses their keys.
            'values' => is_array($values) ? array_map(fn (?string $value): string => $value ?? '',
                array_filter($values, fn (mixed $value, mixed $field): bool => (is_string($value) || $value === null) && is_string($field), ARRAY_FILTER_USE_BOTH))
                + array_fill_keys(array_diff(array_keys($values), VisaChangeRequests::FIELDS), null) : [],
            'employee_note' => $string($request->input('employee_note')),
            'currency_only_confirmed' => $request->input('currency_only_confirmed') === '1',
        ];
    }

    /** The service values: passports as one number per line (trailing blank lines are layout), everything else as posted. */
    private function submitted(array $values): array
    {
        if (array_key_exists('passports', $values)) {
            $text = rtrim($values['passports'], " \t\r\n");
            $values['passports'] = $text === '' ? [] : preg_split('/\r\n|\r|\n/', $text);
        }

        return $values;
    }

    /** Passport positions become readable line messages on the passports control; every other key stays as the service gave it. */
    private function errors(array $errors): array
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            if (preg_match('/\A(?:values\.)?attachments\.[0-9]+\z/', (string) $field) === 1) {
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

    /** Catalog rows named by the form's current catalog values (posted when selected, context otherwise), whatever their status. */
    private function chosen(Request $request, object $item, string $command, array $posted): array
    {
        $selected = $this->selected($item, $command, $posted['change']);
        $ids = [];
        foreach (self::KINDS as $field => $kind) {
            $value = $this->value($item, $command, $selected, $posted['values'] ?? [], $field);
            $ids[$kind] = $value !== null && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1 ? (int) $value : null;
        }

        return $this->requests->selection($request->session(), $ids);
    }

    /** $chosen is passed when it was read before a save, so a failed save is redrawn without querying again. */
    private function form(Request $request, array $shell, object $item, string $command, array $page, int $status = 200, ?array $chosen = null): Response
    {
        $page = ['values' => [], 'change' => [], 'picker' => null, 'outcome' => null, 'key' => '', 'expected_version' => '', 'expected_proposal' => '',
            'employee_note' => null, 'currency_only_confirmed' => false, ...$page];

        // Later keys win: the posted errors array is replaced by the view's error bag.
        return response()->view('visa.requests.change', [...$shell, ...$page,
            'item' => $item, 'command' => $command, 'open' => $this->open($item, $command),
            'selected' => $this->selected($item, $command, $page['change']),
            'chosen' => $chosen ?? $this->chosen($request, $item, $command, $page),
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($page['errors'] ?? [])),
            'catalogLanguageUrl' => route('staff.visa-requests.change', ['publicId' => $item->public_id, 'lang' => $this->otherLocale($request)]),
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
