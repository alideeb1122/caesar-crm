<?php

namespace App\Http\Controllers;

use App\DepartmentFiles\OnlyOfficeEditor;
use App\DepartmentFiles\OnlyOfficeJwt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Document Server to CRM calls for one editor session (FIN-WORKSPACE). The routes carry Laravel's temporary signature and no
 * browser session; OnlyOfficeEditor verifies the JWT (body, AuthorizationJwt or Authorization) and rechecks the opener, file
 * scope and session on every call.
 */
final class OnlyOfficeController extends Controller
{
    /** A callback body is a small JSON status; anything larger is refused before it is parsed. */
    private const MAX_CALLBACK_BYTES = 1048576;

    public function __construct(private readonly OnlyOfficeEditor $editor) {}

    public function document(Request $request, string $session): BinaryFileResponse
    {
        $file = $this->editor->document((int) $session, $this->tokenHeaders($request), $request->getBaseUrl().$request->getPathInfo());
        abort_if($file === null, 404);

        return response()->download($file->path, $file->name, ['Content-Type' => $file->mime_type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    /** The bytes of a read-only view (FIN-DAILY-REPORT): a signed, version-bound URL plus the header token; no session, no save. */
    public function view(Request $request, string $version): BinaryFileResponse
    {
        $file = $this->editor->viewDocument((int) $version, $this->tokenHeaders($request), $request->getBaseUrl().$request->getPathInfo());
        abort_if($file === null, 404);

        return response()->download($file->path, $file->name, ['Content-Type' => $file->mime_type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    /**
     * ONLYOFFICE expects {"error":0} for an accepted callback; anything else is reported by the Document Server and retried,
     * so a save that was not stored is never answered 0.
     */
    public function callback(Request $request, string $session): JsonResponse
    {
        if (strlen((string) $request->getContent()) > self::MAX_CALLBACK_BYTES) {
            return response()->json(['error' => 1], 413);
        }
        try {
            $outcome = $this->editor->callback((int) $session, $request->json()->all(), $this->tokenHeaders($request));
        } catch (Throwable $error) {
            Log::warning('department_file_editor_callback_failed', ['exception' => $error::class]);
            $outcome = 'not_saved';
        }

        return match ($outcome) {
            'accepted' => response()->json(['error' => 0]),
            'forbidden' => response()->json(['error' => 1], 403),
            default => response()->json(['error' => 1], 500),
        };
    }

    /** @return array<string, ?string> */
    private function tokenHeaders(Request $request): array
    {
        return array_combine(OnlyOfficeJwt::HEADERS, array_map(fn (string $name): ?string => $request->header($name), OnlyOfficeJwt::HEADERS));
    }
}
