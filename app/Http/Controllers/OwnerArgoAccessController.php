<?php

namespace App\Http\Controllers;

use App\ArgoWorkspace\AccessGrants;
use App\ArgoWorkspace\AccessLog;
use App\ArgoWorkspace\AccessPlaces;
use App\ArgoWorkspace\AccessRoles;
use App\ArgoWorkspace\AccessRows;
use App\ArgoWorkspace\AccessUndo;
use App\ArgoWorkspace\ArgoPermissions;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * ARGO-SPACE-1: the Owner's Argo workspace access screens (owner.argo-access.*): Argo roles, branches and teams, each staff
 * account's scoped grants, and the change history with guarded undo. Every read and command goes through the
 * App\ArgoWorkspace services, which authorize the current Owner session; role and grant saves follow a preview of the same
 * state. Staff have no route here.
 */
final class OwnerArgoAccessController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly OwnerSessions $owners,
        private readonly AccessRoles $roles,
        private readonly AccessPlaces $places,
        private readonly AccessGrants $grants,
        private readonly AccessLog $log,
        private readonly AccessUndo $undo,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell): Response {
            $recent = $this->log->page(1, 8);

            return $this->view('index', $shell + ['staff' => $this->grants->staff(), 'roles' => $this->roles->all(), 'branches' => $this->places->branches(),
                'changes' => $recent['rows'], 'latest' => AccessUndo::latest($recent['rows']), 'templates' => array_keys(ArgoPermissions::TEMPLATES)]);
        });
    }

    public function roleCreate(Request $request): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell) use ($request): Response {
            $template = $request->query('template');

            return $this->roleView($shell, null, $this->roles->blank(is_string($template) ? $template : null), null);
        });
    }

    public function roleEdit(Request $request, string $id): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell) use ($id): Response {
            $role = $this->roles->find((int) $id);

            return $this->roleView($shell, $role, $this->roles->state($role), null);
        });
    }

    /** intent=preview shows the result and the affected grants; intent=save stores the previewed role. */
    public function roleSave(Request $request, ?string $id = null): Response|RedirectResponse
    {
        $id = $id === null ? null : (int) $id;
        $input = $request->only(['template_key', 'name_ar', 'name_en', 'scope', 'permissions', 'reason', 'version', 'preview_token']);
        $back = $id === null ? route('owner.argo-access.roles.create', ['lang' => $this->locale($request)]) : route('owner.argo-access.roles.edit', ['id' => $id, 'lang' => $this->locale($request)]);
        if ($request->input('intent') !== 'save') {
            return $this->page($request, function (array $shell) use ($request, $input, $id, $back): Response|RedirectResponse {
                try {
                    $preview = $this->roles->preview($request->session(), $input, $id);
                } catch (ValidationException $error) {
                    if (isset($error->errors()['login'])) {
                        throw $error;
                    }

                    return $this->invalid($error, $back, $input);
                }

                return $this->roleView($shell, $id === null ? null : $this->roles->find($id), $preview['state'], $preview + ['reason' => $input['reason'] ?? '']);
            });
        }

        return $this->command($request, fn (): int => $this->roles->save($request->session(), $input, $id), $back, $input,
            fn (int $saved): string => route('owner.argo-access.roles.edit', ['id' => $saved, 'lang' => $this->locale($request)]), 'roles.saved');
    }

    public function roleCopy(Request $request, string $id): RedirectResponse
    {
        return $this->command($request, fn (): int => $this->roles->copy($request->session(), (int) $id), $this->home($request), [],
            fn (int $copy): string => route('owner.argo-access.roles.edit', ['id' => $copy, 'lang' => $this->locale($request)]), 'roles.copied');
    }

    public function roleStatus(Request $request, string $id): RedirectResponse
    {
        $active = $request->input('active') === '1';

        return $this->command($request, fn () => $this->roles->setStatus($request->session(), (int) $id, AccessRows::id($request->input('version')), $active, $request->input('reason')),
            $this->home($request), [], null, $active ? 'roles.restored' : 'roles.archived');
    }

    public function branchStore(Request $request): RedirectResponse
    {
        $input = $request->only(['name_ar', 'name_en']);

        return $this->command($request, fn () => $this->places->createBranch($request->session(), $input), $this->home($request, 'places'), $input, null, 'places.created');
    }

    public function teamStore(Request $request): RedirectResponse
    {
        $input = $request->only(['branch_id', 'name_ar', 'name_en']);

        return $this->command($request, fn () => $this->places->createTeam($request->session(), $input), $this->home($request, 'places'), $input, null, 'places.created');
    }

    public function placeStatus(Request $request, string $kind, string $id): RedirectResponse
    {
        $active = $request->input('active') === '1';

        return $this->command($request, fn () => $this->places->setStatus($request->session(), $kind, (int) $id, AccessRows::id($request->input('version')), $active),
            $this->home($request, 'places'), [], null, $active ? 'places.restored' : 'places.archived');
    }

    public function person(Request $request, string $user): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell) use ($request, $user): Response {
            $grant = AccessRows::id($request->query('grant'));

            return $this->personView($shell, (int) $user, $grant, null);
        });
    }

    /** intent=preview shows the grant's effective permissions; intent=save stores the previewed grant. */
    public function grantSave(Request $request, string $user): Response|RedirectResponse
    {
        $input = $request->only(['role_id', 'branch_id', 'team_id', 'allow', 'deny', 'reason', 'version', 'preview_token']);
        $grant = AccessRows::id($request->input('grant_id'));
        $back = route('owner.argo-access.staff', ['user' => $user, 'lang' => $this->locale($request)] + ($grant === null ? [] : ['grant' => $grant]));
        if ($request->input('intent') !== 'save') {
            return $this->page($request, function (array $shell) use ($request, $input, $user, $grant, $back): Response|RedirectResponse {
                try {
                    $preview = $this->grants->preview($request->session(), (int) $user, $input, $grant);
                } catch (ValidationException $error) {
                    if (isset($error->errors()['login'])) {
                        throw $error;
                    }

                    return $this->invalid($error, $back, $input);
                }

                return $this->personView($shell, (int) $user, $grant, $preview + ['reason' => $input['reason'] ?? '']);
            });
        }

        return $this->command($request, fn () => $this->grants->save($request->session(), (int) $user, $input, $grant), $back, $input,
            fn (): string => route('owner.argo-access.staff', ['user' => $user, 'lang' => $this->locale($request)]), 'grants.saved');
    }

    public function grantRevoke(Request $request, string $user, string $grant): RedirectResponse
    {
        $back = route('owner.argo-access.staff', ['user' => $user, 'lang' => $this->locale($request)]);

        return $this->command($request, fn () => $this->grants->revoke($request->session(), (int) $user, (int) $grant, AccessRows::id($request->input('version')), $request->input('reason')),
            $back, [], null, 'grants.revoked');
    }

    public function history(Request $request): Response|RedirectResponse
    {
        return $this->page($request, function (array $shell) use ($request): Response {
            $page = max(1, min(10000, (int) $request->query('page', '1')));
            $changes = $this->log->page($page);

            return $this->view('history', $shell + ['changes' => $changes['rows'], 'latest' => AccessUndo::latest($changes['rows']), 'page' => $page, 'more' => $changes['more']]);
        });
    }

    public function undo(Request $request, string $id): RedirectResponse
    {
        return $this->command($request, fn () => $this->undo->undo($request->session(), (int) $id), route('owner.argo-access.history', ['lang' => $this->locale($request)]), [], null, 'history.undone');
    }

    private function roleView(array $shell, ?object $role, array $state, ?array $preview): Response
    {
        return $this->view('role', $shell + ['role' => $role, 'state' => $state, 'preview' => $preview,
            'pageTitle' => $role === null ? __('argo_workspace.roles.new') : __('argo_workspace.roles.edit'),
            'languageUrl' => $role === null ? route('owner.argo-access.roles.create', ['lang' => $this->other($shell['locale'])] + ($state['template_key'] === null ? [] : ['template' => $state['template_key']]))
                : route('owner.argo-access.roles.edit', ['id' => $role->id, 'lang' => $this->other($shell['locale'])])]);
    }

    private function personView(array $shell, int $userId, ?int $grantId, ?array $preview): Response
    {
        $person = $this->grants->person($userId);
        $grants = $this->grants->of($userId);
        $editing = $grantId === null ? null : (collect($grants)->first(fn (object $grant): bool => (int) $grant->id === $grantId && $grant->status === 'active') ?? abort(404));

        return $this->view('person', $shell + ['person' => $person, 'grants' => $grants, 'editing' => $editing, 'preview' => $preview,
            'roles' => array_values(array_filter($this->roles->all(), fn (object $role): bool => $role->status === 'active')),
            'branches' => array_values(array_filter($this->places->branches(), fn (object $branch): bool => $branch->status === 'active')),
            'pageTitle' => __('argo_workspace.grants.title'),
            'languageUrl' => route('owner.argo-access.staff', ['user' => $userId, 'lang' => $this->other($shell['locale'])] + ($grantId === null ? [] : ['grant' => $grantId]))]);
    }

    private function view(string $name, array $data): Response
    {
        return response()->view('argo-workspace.owner.'.$name, $data + ['pageTitle' => __('argo_workspace.title')], 200, self::NO_STORE);
    }

    /** The Owner shell, then the screen; an ended session goes to sign-in, an unknown subject is 404, a failure the static 503. */
    private function page(Request $request, callable $screen): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());

            return $screen(OwnerController::presentation($locale, $this->owners->current($request->session()), 'argo-access'));
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('owner_argo_access_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    /** A command, then a redirect with its status; a refused command goes back with its messages and the submitted input. */
    private function command(Request $request, callable $action, string $back, array $input, ?callable $next, string $status): RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $result = $action();
        } catch (OwnerReauthenticationRequired) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return $this->invalid($error, $back, $input);
        }

        return redirect()->to($next === null ? $back : $next($result))->with('status', __('argo_workspace.'.$status));
    }

    private function invalid(ValidationException $error, string $back, array $input): RedirectResponse
    {
        return redirect()->to($back)->withErrors($error->errors())->withInput(array_diff_key($input, ['preview_token' => true, 'version' => true]));
    }

    private function home(Request $request, ?string $section = null): string
    {
        return route('owner.argo-access.index', ['lang' => $this->locale($request)]).($section === null ? '' : '#argo-'.$section);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }

    private function other(string $locale): string
    {
        return $locale === 'ar' ? 'en' : 'ar';
    }
}
