<?php

namespace App\Http\Controllers;

use App\DepartmentFiles\DepartmentFiles;
use App\DepartmentFiles\OnlyOfficeEditor;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Administrative file screens (FIN-WORKSPACE, DEPARTMENT-FILES-EXPANSION). DepartmentFiles and OnlyOfficeEditor authorize every read and command through
 * DepartmentFileAccess; this controller validates the route shape, maps outcomes and serves private bytes as attachments.
 */
final class DepartmentFileController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly StaffSessions $sessions,
        private readonly OwnerSessions $owners,
        private readonly DepartmentFiles $files,
        private readonly OnlyOfficeEditor $editor,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request): Response {
            $folder = $request->query('folder');
            $folder = is_string($folder) && preg_match('/\A[1-9][0-9]{0,17}\z/', $folder) === 1 ? (int) $folder : null;
            $page = $request->query('page');
            $page = is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) === 1 ? (int) $page : 1;
            $workspace = $this->files->workspace($request->session(), $folder, $page);
            abort_if($workspace['missing'], 404, '', self::NO_STORE);
            $workspace['files']->withPath(route('staff.department-files.index'))->appends(['lang' => $shell['locale']] + ($folder === null ? [] : ['folder' => $folder]));

            return response()->view('finance.files.index', $shell + $workspace + [
                'editorEnabled' => $this->editor->enabled(), 'unscannedMode' => $this->files->unscannedMode(),
                'catalogLanguageUrl' => route('staff.department-files.index', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar'] + ($folder === null ? [] : ['folder' => $folder])),
            ], 200, self::NO_STORE);
        });
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $id): Response {
            $detail = $this->files->detail($request->session(), (int) $id);
            abort_if($detail === null, 404, '', self::NO_STORE);

            // The editor opens only the newest version, once it is usable (OnlyOfficeEditor::open decides again under lock).
            $latest = $detail['latest'];

            return response()->view('finance.files.show', $shell + $detail + [
                'unscannedMode' => $this->files->unscannedMode(),
                'canEdit' => $detail['canChange'] && $latest !== null && in_array($latest->state, ['available', 'unscanned'], true) && $this->editor->supports($latest->mime_type),
                'editorWaiting' => $detail['canChange'] && $latest !== null && $latest->state === 'pending_scan' && $this->editor->supports($latest->mime_type),
                'catalogLanguageUrl' => route('staff.department-files.show', ['id' => (int) $id, 'lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 200, self::NO_STORE);
        });
    }

    public function createFolder(Request $request): RedirectResponse|Response
    {
        return $this->command($request, route('staff.department-files.index', ['lang' => $this->locale($request)]),
            function () use ($request): array {
                $id = $this->files->createFolder($request->session(), $request->only(['name', 'parent_id']));

                return [route('staff.department-files.index', ['lang' => $this->locale($request), 'folder' => $id]), __('department_files.folder_created')];
            });
    }

    public function upload(Request $request): RedirectResponse|Response
    {
        return $this->command($request, $this->back($request), function () use ($request): array {
            $id = $this->files->upload($request->session(), $request->only(['folder_id', 'title']), $request->file('file'));

            return [route('staff.department-files.show', ['id' => $id, 'lang' => $this->locale($request)]), __($this->files->unscannedMode() ? 'department_files.uploaded_unscanned' : 'department_files.uploaded')];
        });
    }

    public function blank(Request $request): RedirectResponse|Response
    {
        return $this->command($request, $this->back($request), function () use ($request): array {
            if (! $this->editor->enabled()) {
                throw new AuthorizationException(__('department_files.editor_unavailable'));
            }
            $id = $this->files->createBlank($request->session(), $request->only(['folder_id', 'title', 'kind']));

            return [route('staff.department-files.show', ['id' => $id, 'lang' => $this->locale($request)]), __($this->files->unscannedMode() ? 'department_files.blank_created_unscanned' : 'department_files.blank_created')];
        });
    }

    public function uploadVersion(Request $request, string $id): RedirectResponse|Response
    {
        $target = route('staff.department-files.show', ['id' => (int) $id, 'lang' => $this->locale($request)]);

        return $this->command($request, $target, function () use ($request, $id, $target): array {
            $this->files->uploadVersion($request->session(), (int) $id, $request->file('file'));

            return [$target, __($this->files->unscannedMode() ? 'department_files.version_uploaded_unscanned' : 'department_files.version_uploaded')];
        });
    }

    public function download(Request $request, string $id, string $version): BinaryFileResponse|RedirectResponse
    {
        return $this->serve($request, fn () => $this->files->download($request->session(), (int) $id, (int) $version));
    }

    public function edit(Request $request, string $id): Response|RedirectResponse
    {
        return $this->read($request, function (array $shell) use ($request, $id): Response {
            $editor = $this->editor->open($request->session(), (int) $id, $shell['locale']);

            return response()->view('finance.files.editor', $shell + $editor + [
                'catalogLanguageUrl' => route('staff.department-files.edit', ['id' => (int) $id, 'lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 200, self::NO_STORE);
        });
    }

    /** The earlier /staff/finance/files address: the same path and query under /staff/files, without reading anything here. */
    public function legacyFinance(Request $request, ?string $path = null): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect()->to(url('staff/files'.($path === null ? '' : '/'.$path)).($query === null ? '' : '?'.$query), 308);
    }

    public function ownerIndex(Request $request): Response|RedirectResponse
    {
        return $this->ownerRead($request, function (array $shell) use ($request): Response {
            $page = $request->query('page');
            $page = is_string($page) && preg_match('/\A[1-9][0-9]{0,8}\z/', $page) === 1 ? (int) $page : 1;
            $filters = [];
            foreach (['department', 'creator'] as $name) {
                $value = $request->query($name);
                if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
                    $filters[$name] = (int) $value;
                }
            }
            $overview = $this->files->ownerOverview($request->session(), $page, $filters['department'] ?? null, $filters['creator'] ?? null);
            $overview['files']->withPath(route('owner.department-files.index'))->appends(['lang' => $shell['locale']] + $filters);

            return response()->view('owner.department-files', $shell + $overview + ['filters' => $filters, 'pageTitle' => __('department_files.owner_title'),
                'languageUrl' => route('owner.department-files.index', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar'] + $filters + ($page > 1 ? ['page' => $page] : []))], 200, self::NO_STORE);
        });
    }

    public function ownerShow(Request $request, string $id): Response|RedirectResponse
    {
        return $this->ownerRead($request, function (array $shell) use ($request, $id): Response {
            $detail = $this->files->ownerDetail($request->session(), (int) $id);
            abort_if($detail === null, 404, '', self::NO_STORE);

            return response()->view('owner.department-file-show', $shell + $detail + ['pageTitle' => $detail['file']->title, 'unscannedMode' => $this->files->unscannedMode(),
                'languageUrl' => route('owner.department-files.show', ['id' => (int) $id, 'lang' => $shell['locale'] === 'ar' ? 'en' : 'ar'])], 200, self::NO_STORE);
        });
    }

    public function ownerDownload(Request $request, string $id, string $version): BinaryFileResponse|RedirectResponse
    {
        return $this->serve($request, fn () => $this->files->ownerDownload($request->session(), (int) $id, (int) $version));
    }

    /** A POST command: success redirects with its message, a refused input goes back with errors, a session loss to sign-in. */
    private function command(Request $request, string $back, callable $action): RedirectResponse|Response
    {
        app()->setLocale($this->locale($request));
        try {
            [$target, $message] = $action();

            return redirect()->to($target, 303)->with('status', $message);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return redirect()->to($back, 303)->withErrors($error->errors())->withInput($request->only(['name', 'parent_id', 'folder_id', 'title', 'kind']));
        } catch (AuthorizationException) {
            return $this->read($request, fn (array $shell): Response => throw new AuthorizationException);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('department_file_command_failed', ['exception' => $error::class]);

            return redirect()->to($back, 303)->withErrors(['file' => __('department_files.save_failed')]);
        }
    }

    /** Session rejection goes to sign-in, an account outside the allowed departments gets the branded 403, a failure the static 503. */
    private function read(Request $request, callable $page): Response|RedirectResponse
    {
        $shell = [];
        try {
            $shell = $this->shell($request);

            return $page($shell);
        } catch (ValidationException) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (AuthorizationException) {
            if ($shell === []) {
                return redirect()->route('login', ['lang' => $this->locale($request)]);
            }

            return response()->view('finance.files.forbidden', $shell + [
                'catalogLanguageUrl' => route('staff.home', ['lang' => $shell['locale'] === 'ar' ? 'en' : 'ar']),
            ], 403, self::NO_STORE);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('department_files_unavailable', ['exception' => $error::class]);
            $locale = $this->locale($request);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('staff.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    private function ownerRead(Request $request, callable $page): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());

            return $page(OwnerController::presentation($locale, $this->owners->current($request->session()), 'files'));
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('department_files_owner_unavailable', ['exception' => $error::class]);

            return response()->view('finance.delivery.unavailable', ['locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
                'back' => route('owner.home', ['lang' => $locale])], 503, self::NO_STORE);
        }
    }

    /**
     * Private bytes as an attachment, never cached or sniffed; every refusal is a plain 404 that reveals nothing. A version
     * served through the Staging exception is labelled unscanned in the response as on the screen.
     */
    private function serve(Request $request, callable $read): BinaryFileResponse|RedirectResponse
    {
        app()->setLocale($this->locale($request));
        try {
            $file = $read();
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $this->locale($request)]);
        } catch (AuthorizationException) {
            abort(404);
        }
        abort_if($file === null, 404);

        return response()->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Referrer-Policy' => 'no-referrer',
            ...($file->unscanned ? ['X-Caesar-File-Scan' => 'unscanned'] : []),
        ])->setPrivate();
    }

    private function back(Request $request): string
    {
        $folder = $request->input('folder_id');

        return route('staff.department-files.index', ['lang' => $this->locale($request)] + (is_string($folder) && preg_match('/\A[1-9][0-9]{0,17}\z/', $folder) === 1 ? ['folder' => (int) $folder] : []));
    }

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
        return $request->query('lang') === 'en' || $request->input('lang') === 'en' ? 'en' : 'ar';
    }
}
