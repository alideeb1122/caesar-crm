<?php

namespace App\Http\Controllers;

use App\Identity\StaffSessions;
use App\Visa\CatalogManagement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff screens for the D-149 visa catalog. CatalogManagement authorizes every read and write again;
 * this controller only extracts allowlisted fields and redirects to fixed named routes.
 */
final class VisaCatalogController extends Controller
{
    public const KINDS = ['country', 'supplier', 'type', 'service'];

    private const CHILDREN = ['type', 'service'];

    public function __construct(private readonly StaffSessions $sessions, private readonly CatalogManagement $catalog) {}

    public function index(Request $request, string $kind): Response|RedirectResponse
    {
        return $this->screen($request, $kind, fn (array $shell) => $this->listing($request, $kind, $shell, ['filters' => $this->filters($request, $kind)]),
            fn (ValidationException $error) => redirect()->route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $this->locale($request)])->withErrors($error->errors()));
    }

    /** Advisory similar-name lookup for a create draft; performs no write and re-renders the draft. */
    public function check(Request $request, string $kind): Response|RedirectResponse
    {
        $draft = $this->draft($request, $kind, true);

        return $this->screen($request, $kind, function (array $shell) use ($request, $kind, $draft): Response {
            $similar = [];
            // Always check the Arabic name first, so the service authorizes before reporting an empty-name error.
            $names = [$draft['name_ar'] ?? ''];
            if (is_string($draft['name_en'] ?? null) && $draft['name_en'] !== '') {
                $names[] = $draft['name_en'];
            }
            foreach (array_unique($names) as $name) {
                $lookup = ['name' => $name] + (in_array($kind, self::CHILDREN, true) ? ['country_id' => $draft['country_id'] ?? null] : []);
                foreach ($this->catalog->similar($request->session(), $kind, $lookup) as $row) {
                    $similar[$row['id']] = (object) $row;
                }
            }
            $context = in_array($kind, self::CHILDREN, true) && isset($draft['country_id']) ? ['country_id' => $draft['country_id']] : [];

            return $this->listing($request, $kind, $shell, ['filters' => $context, 'draft' => $draft, 'similar' => array_values($similar)]);
        }, function (ValidationException $error) use ($request, $kind, $draft): RedirectResponse {
            $errors = $error->errors();
            if (isset($errors['name'])) {
                $errors['name_ar'] = $errors['name'];
                unset($errors['name']);
            }

            return redirect()->route('staff.visa-catalog.index', $this->createContext($request, $kind, $draft))->withErrors($errors)->withInput($draft);
        });
    }

    public function store(Request $request, string $kind): Response|RedirectResponse
    {
        $input = $this->draft($request, $kind, true);
        $context = $this->createContext($request, $kind, $input);

        return $this->screen($request, $kind, function () use ($request, $kind, $input, $context): RedirectResponse {
            $this->catalog->create($request->session(), $kind, $input);

            return redirect()->route('staff.visa-catalog.index', $context)->with('status', __('visa_catalog.created'));
        }, fn (ValidationException $error) => redirect()->route('staff.visa-catalog.index', $context)->withErrors($error->errors())->withInput($input));
    }

    public function edit(Request $request, string $kind, string $id): Response|RedirectResponse
    {
        return $this->screen($request, $kind, function (array $shell) use ($request, $kind, $id): Response {
            [$item, $country] = $this->entry($request, $kind, (int) $id);

            return response()->view('visa.catalog.edit', $shell + [
                'kind' => $kind, 'item' => $item, 'country' => $country,
                'catalogLanguageUrl' => route('staff.visa-catalog.edit', ['kind' => $kind, 'id' => $item->id, 'lang' => $this->otherLocale($request)]),
            ]);
        }, fn (ValidationException $error) => $this->toIndex($request, $kind, $error));
    }

    public function update(Request $request, string $kind, string $id): Response|RedirectResponse
    {
        $input = $this->draft($request, $kind, false);
        $edit = ['kind' => $kind, 'id' => (int) $id, 'lang' => $this->locale($request)];

        return $this->screen($request, $kind, function () use ($request, $kind, $id, $input, $edit): RedirectResponse {
            $changed = $this->catalog->update($request->session(), $kind, (int) $id, $input);

            return redirect()->route('staff.visa-catalog.edit', $edit)->with('status', __($changed ? 'visa_catalog.updated' : 'visa_catalog.unchanged'));
        }, fn (ValidationException $error) => isset($error->errors()['catalog'])
            ? $this->toIndex($request, $kind, $error)
            : redirect()->route('staff.visa-catalog.edit', $edit)->withErrors($error->errors())->withInput($input));
    }

    /** S-08-B: the confirmed delete of an unused supplier (the route allows the supplier kind only); refusals return to edit. */
    public function destroy(Request $request, string $kind, string $id): Response|RedirectResponse
    {
        $confirmed = $request->request->get('confirm');

        return $this->screen($request, $kind, function () use ($request, $kind, $id, $confirmed): RedirectResponse {
            $this->catalog->deleteSupplier($request->session(), (int) $id, $confirmed);

            return redirect()->route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $this->locale($request)])->with('status', __('supplier_feedback.deleted'));
        }, fn (ValidationException $error) => isset($error->errors()['catalog'])
            ? $this->toIndex($request, $kind, $error)
            : redirect()->route('staff.visa-catalog.edit', ['kind' => $kind, 'id' => (int) $id, 'lang' => $this->locale($request)])->withErrors($error->errors()));
    }

    public function activity(Request $request, string $kind, string $id): Response|RedirectResponse
    {
        return $this->screen($request, $kind, function (array $shell) use ($request, $kind, $id): Response {
            [$item, $country] = $this->entry($request, $kind, (int) $id);
            $events = $this->catalog->activity($request->session(), $kind, (int) $id)
                ->withPath(route('staff.visa-catalog.activity', ['kind' => $kind, 'id' => $item->id]));
            $page = $events->currentPage() > 1 ? ['page' => $events->currentPage()] : [];

            return response()->view('visa.catalog.activity', $shell + [
                'kind' => $kind, 'item' => $item, 'country' => $country, 'events' => $events,
                'catalogLanguageUrl' => route('staff.visa-catalog.activity', ['kind' => $kind, 'id' => $item->id, 'lang' => $this->otherLocale($request), ...$page]),
            ]);
        }, fn (ValidationException $error) => $this->toIndex($request, $kind, $error));
    }

    /** Lists the kind, or for types/services without a chosen country, the paginated country list used as the parent picker. */
    private function listing(Request $request, string $kind, array $shell, array $listingState): Response
    {
        $filters = $listingState['filters'];
        $draft = $listingState['draft'] ?? [];
        $similar = $listingState['similar'] ?? null;
        $session = $request->session();
        $child = in_array($kind, self::CHILDREN, true);
        $country = $child && isset($filters['country_id']) ? $this->catalog->item($session, 'country', $this->id($filters['country_id'])) : null;
        $listKind = $child && $country === null ? 'country' : $kind;
        $items = $this->catalog->list($session, $listKind, $listKind === $kind ? $filters : array_diff_key($filters, ['country_id' => true]))
            ->withPath(route('staff.visa-catalog.index', ['kind' => $kind]));
        $page = $items->currentPage() > 1 ? ['page' => $items->currentPage()] : [];

        return response()->view('visa.catalog.index', $shell + [
            'kind' => $kind, 'listKind' => $listKind, 'items' => $items, 'country' => $country, 'filters' => $filters,
            'draft' => $draft, 'similar' => $similar,
            'catalogLanguageUrl' => route('staff.visa-catalog.index', ['kind' => $kind, ...$filters, 'lang' => $this->otherLocale($request), ...$page]),
        ]);
    }

    private function entry(Request $request, string $kind, int $id): array
    {
        $item = $this->catalog->item($request->session(), $kind, $id);
        $country = in_array($kind, self::CHILDREN, true) ? $this->catalog->item($request->session(), 'country', (int) $item->country_id) : null;

        return [$item, $country];
    }

    /** Session rejection goes to sign-in, a valid non-VISA-head session gets the branded 403, validation goes to $invalid. */
    private function screen(Request $request, string $kind, callable $action, callable $invalid): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        $shell = [];
        try {
            $shell = $this->shell($request, $locale);

            return $action($shell);
        } catch (AuthorizationException) {
            return response()->view('visa.catalog.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $this->otherLocale($request)]),
            ], 403);
        } catch (ValidationException $error) {
            if ($shell === [] || isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $locale])->withErrors($error->errors());
            }

            return $invalid($error);
        }
    }

    /** Same shell data as StaffController pages; the user row is passed through unchanged. */
    private function shell(Request $request, string $locale): array
    {
        $shell = $this->sessions->transactionAsCurrent($request->session(), fn (object $user): array => [
            'user' => $user,
            'department' => DB::connection('mariadb')->table('departments')->where('id', $user->current_department_id)->first(),
            'role' => DB::connection('mariadb')->table('roles')->where('id', $user->current_role_id)->value('key'),
        ]);
        $this->sessions->touch($request->session());

        return $shell + ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'];
    }

    /** Query filters only; page and lang are read by the paginator and locale helpers. */
    private function filters(Request $request, string $kind): array
    {
        $filters = [];
        foreach (in_array($kind, self::CHILDREN, true) ? ['search', 'status', 'country_id'] : ['search', 'status'] as $key) {
            $value = $request->query($key);
            if ($value !== null && $value !== '') {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }

    /** Allowlisted body fields only (never CSRF or extra keys); non-string values are dropped so the service reports them missing. */
    private function draft(Request $request, string $kind, bool $creating): array
    {
        $fields = ['name_ar', 'name_en', 'status', 'display_order'];
        if ($kind === 'service') {
            $fields[] = 'requires_transport_route';
        }
        if ($creating && in_array($kind, self::CHILDREN, true)) {
            $fields[] = 'country_id';
        }
        $input = [];
        $body = $request->request->all();
        foreach ($fields as $field) {
            $value = $body[$field] ?? null;
            if (array_key_exists($field, $body) && (is_string($value) || $value === null)) {
                $input[$field] = $value;
            }
        }

        return $input;
    }

    private function createContext(Request $request, string $kind, array $input): array
    {
        $country = $input['country_id'] ?? null;
        $valid = in_array($kind, self::CHILDREN, true) && is_string($country) && preg_match('/\A[1-9][0-9]{0,9}\z/', $country) === 1;

        return ['kind' => $kind, 'lang' => $this->locale($request), ...($valid ? ['country_id' => $country] : [])];
    }

    private function toIndex(Request $request, string $kind, ValidationException $error): RedirectResponse
    {
        return redirect()->route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $this->locale($request)])->withErrors($error->errors());
    }

    private function id(mixed $value): int
    {
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1) {
            throw ValidationException::withMessages(['country_id' => __('visa_catalog.country_missing')]);
        }

        return (int) $value;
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
