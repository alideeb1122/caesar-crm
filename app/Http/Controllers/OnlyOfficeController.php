<?php

namespace App\Http\Controllers;

use App\DepartmentFiles\OnlyOfficeEditor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Document Server to CRM calls for one editor session (FIN-WORKSPACE). The routes carry Laravel's temporary signature and no
 * browser session; OnlyOfficeEditor verifies the JWT and rechecks the opener, file scope and session on every call.
 */
final class OnlyOfficeController extends Controller
{
    public function __construct(private readonly OnlyOfficeEditor $editor) {}

    public function document(Request $request, string $session): BinaryFileResponse
    {
        $file = $this->editor->document((int) $session, $request->header('Authorization'));
        abort_if($file === null, 404);

        return response()->download($file->path, $file->name, ['Content-Type' => $file->mime_type, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** ONLYOFFICE expects {"error":0} for an accepted callback; anything else is reported by the Document Server and retried. */
    public function callback(Request $request, string $session): JsonResponse
    {
        try {
            $accepted = $this->editor->callback((int) $session, $request->json()->all(), $request->header('Authorization'));
        } catch (Throwable $error) {
            Log::warning('department_file_editor_callback_failed', ['exception' => $error::class]);
            $accepted = false;
        }

        return response()->json(['error' => $accepted ? 0 : 1], $accepted ? 200 : 403);
    }
}
