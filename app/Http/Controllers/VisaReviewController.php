<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\HeadVisaReviews;
use App\Visa\VisaEntryCorrection;
use App\Visa\VisaInitialApproval;
use App\Visa\VisaRequestSearch;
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
 * Head entry-correction screens. HeadVisaReviews authorizes every read and VisaEntryCorrection every command; this
 * controller only maps native form posts to the accepted command payloads and renders the outcome. Each command form
 * carries its own key and the expected round/version it was rendered with; a failed post is redrawn with exactly those.
 */
final class VisaReviewController extends Controller
{
    /**
     * Command route segment => VisaEntryCorrection method. approve is the retired VisaInitialApproval command (D-255, S14): no
     * page offers it, and its route only lets a historical form post replay its original result; a new approval is refused.
     */
    public const COMMANDS = ['return' => 'returnForCorrection', 'claim' => 'claim', 'accept' => 'accept', 'reject' => 'reject', 'approve' => 'approve'];

    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly HeadVisaReviews $reviews,
        private readonly VisaEntryCorrection $entry,
        private readonly VisaInitialApproval $approval,
    ) {}

    /**
     * The department's requests: the ready review queue by default (the HeadVisaReviews::queue contract), or with view=all
     * every request including those whose files are still pending, each with its honest stage and file state.
     */
    public function index(Request $request, VisaRequestSearch $search): Response|RedirectResponse
    {
        ['filters' => $filters, 'invalid' => $invalid] = $search->filters($request->query(), 'head');
        $context = VisaRequestSearch::context($filters);

        return $this->screen($request, function (array $shell) use ($request, $search, $filters, $invalid, $context): Response {
            ['items' => $items, 'options' => $options] = $search->forHead($request->session(), $filters);
            $items->withPath(route('staff.visa-reviews.index'))->appends(['lang' => $shell['locale']] + $context);
            $page = $items->currentPage() > 1 ? ['page' => $items->currentPage()] : [];

            return response()->view('visa.reviews.index', $shell + [
                'items' => $items, 'perPage' => $filters['per_page'], 'filters' => $filters, 'invalid' => $invalid, 'options' => $options,
                'catalogLanguageUrl' => route('staff.visa-reviews.index', ['lang' => $this->otherLocale($request)] + $context + $page),
            ], 200, self::NO_STORE);
        });
    }

    public function show(Request $request, string $publicId): Response|RedirectResponse
    {
        return $this->screen($request, function (array $shell) use ($request, $publicId): Response {
            $item = $this->reviews->detail($request->session(), $publicId);
            abort_if($item === null, 404);

            return $this->page($request, $shell, $item);
        });
    }

    /** One native command post. The page is read before the command, so a failed command is redrawn without reading again. */
    public function command(Request $request, string $publicId, string $command): Response|RedirectResponse
    {
        $old = $this->old($request, $command);
        try {
            $shell = $this->shell($request);
            $item = $this->reviews->detail($request->session(), $publicId);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell ?? [], $error);
        } catch (Throwable $error) {
            Log::warning('visa_review_command_unavailable', ['exception' => $error::class]);

            return response()->view('visa.reviews.unavailable', ['locale' => $this->locale($request), 'direction' => $this->locale($request) === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $this->locale($request)])], 503, self::NO_STORE);
        }
        abort_if($item === null, 404);

        try {
            $result = $command === 'approve'
                ? $this->approval->approve($request->session(), $publicId, $old['key'], $this->payload($command, $old))
                : $this->entry->{self::COMMANDS[$command]}($request->session(), $publicId, $old['key'], $this->payload($command, $old));
        } catch (AuthorizationException $error) {
            return $this->refused($request, $shell, $error);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->refused($request, $shell, $error);
            }

            return $this->page($request, $shell, $item, $old + ['errors' => $error->errors()], 422);
        } catch (Throwable $error) {
            // The command may have committed: never report success, keep the key, log the exception class only.
            Log::warning('visa_review_command_uncertain', ['exception' => $error::class, 'command' => $command]);

            return $this->page($request, $shell, $item, $old + ['outcome' => 'uncertain'], 503);
        }

        // A queued finance notice is reported as queued only; delivery shows in finance tracking, never here.
        // The retired approval only ever returns the replay of a historical command.
        $request->session()->flash('status', $command === 'approve'
            ? __('visa_initial_approval.replayed', ['id' => $result['public_id'], 'version' => $result['version']])
            : __('visa_review_ui.done.'.($result['replayed'] ? 'replayed' : $command), [
                'id' => $result['public_id'], 'round' => $result['round_number'], 'version' => $result['version'],
            ]));

        return redirect()->to(route('staff.visa-reviews.show', ['publicId' => $result['public_id'], 'lang' => $shell['locale']]), 303);
    }

    /**
     * Detail with one fresh key per command. $old (after a failed post) holds that command's key, expected values,
     * typed reason, selected fields and notes, plus the errors or the uncertain outcome.
     */
    private function page(Request $request, array $shell, object $item, array $old = [], int $status = 200): Response
    {
        $keys = [];
        foreach (array_keys(self::COMMANDS) as $command) {
            $keys[$command] = ($old['command'] ?? null) === $command ? $old['key'] : bin2hex(random_bytes(16));
        }

        return response()->view('visa.reviews.show', $shell + [
            'item' => $item, 'keys' => $keys, 'old' => $old, 'outcome' => $old['outcome'] ?? null,
            'errors' => (new ViewErrorBag)->put('default', new MessageBag($old['errors'] ?? [])),
            'catalogLanguageUrl' => route('staff.visa-reviews.show', ['publicId' => $item->public_id, 'lang' => $this->otherLocale($request)]),
        ], $status, self::NO_STORE);
    }

    /** The posted strings of one command form; anything that is not a string is dropped, so the service judges what remains. */
    private function old(Request $request, string $command): array
    {
        $string = fn (mixed $value): ?string => is_string($value) ? $value : null;
        $select = $request->input('select');
        $notes = $request->input('notes');

        return [
            'command' => $command, 'key' => $string($request->input('idempotency_key')) ?? '',
            'expected_round' => $string($request->input('expected_round')), 'expected_version' => $string($request->input('expected_version')),
            'reason' => $string($request->input('reason')),
            'select' => is_array($select) ? array_values(array_unique(array_filter($select, 'is_string'))) : [],
            'notes' => is_array($notes) ? array_filter($notes, fn (mixed $note, mixed $field): bool => is_string($note) && is_string($field), ARRAY_FILTER_USE_BOTH) : [],
        ];
    }

    /** The accepted command payload: exactly the keys VisaEntryCorrection expects for $command. */
    private function payload(string $command, array $old): array
    {
        $fields = [];
        foreach ($old['select'] as $field) {
            $note = $old['notes'][$field] ?? null;
            $fields[$field] = $note === '' ? null : $note;
        }

        return match ($command) {
            'return' => ['expected_version' => $old['expected_version'], 'reason' => $old['reason'], 'fields' => $fields],
            'approve' => ['expected_version' => $old['expected_version']],
            'claim', 'accept' => ['expected_round' => $old['expected_round'], 'expected_version' => $old['expected_version']],
            'reject' => ['expected_round' => $old['expected_round'], 'expected_version' => $old['expected_version'], 'reason' => $old['reason'], 'fields' => $fields],
        };
    }

    /** Session rejection goes to sign-in; a valid session without the head role gets the branded 403. */
    private function refused(Request $request, array $shell, AuthorizationException|ValidationException $error): Response|RedirectResponse
    {
        if ($error instanceof ValidationException || $shell === []) {
            return redirect()->route('login', ['lang' => $this->locale($request)])->withErrors($error instanceof ValidationException ? $error->errors() : []);
        }

        return response()->view('visa.reviews.forbidden', $shell + [
            'message' => __('visa_entry.forbidden'),
            'catalogLanguageUrl' => route('staff.home', ['lang' => $this->otherLocale($request)]),
        ], 403, self::NO_STORE);
    }

    private function screen(Request $request, callable $action): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);

            return $action($shell);
        } catch (AuthorizationException|ValidationException $error) {
            return $this->refused($request, $shell, $error);
        }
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
