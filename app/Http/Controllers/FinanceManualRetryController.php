<?php

namespace App\Http\Controllers;

use App\Finance\FinanceManualRetry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Internal JSON bridge for the future manual resend controls (D-186/D-187). FinanceManualRetry does the fresh session/role
 * check, scope, ledger and audit; this controller only passes the submission key, the notification and the Owner reason.
 * Nothing else from the browser reaches the service. An accepted command only queues the resend for the delivery worker.
 */
final class FinanceManualRetryController extends Controller
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly FinanceManualRetry $retries) {}

    public function head(Request $request, string $id): JsonResponse
    {
        return $this->command($request, fn (string $key): array => $this->retries->head($request->session(), $key, (int) $id));
    }

    public function owner(Request $request, string $id): JsonResponse
    {
        return $this->command($request, fn (string $key): array => $this->retries->owner($request->session(), $key, (int) $id, $request->post('reason')));
    }

    private function command(Request $request, callable $command): JsonResponse
    {
        app()->setLocale($request->query('lang') === 'en' ? 'en' : 'ar');
        $key = $request->post('idempotency_key');
        try {
            // A non-string key is refused by the service's own key validation.
            $result = $command(is_string($key) ? $key : '');
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                return $this->json(['message' => __('login.reauthenticate')], 401);
            }

            return $this->json(['message' => __('finance_retry.invalid'), 'errors' => $error->errors()], 422);
        } catch (AuthorizationException $error) {
            // A notification outside the actor's scope is reported exactly like an unknown one.
            return $error->getCode() === 404
                ? $this->json(['message' => __('finance_retry.not_found')], 404)
                : $this->json(['message' => __('finance_retry.forbidden')], 403);
        } catch (Throwable $error) {
            // The command may have committed: never report success or rollback, the caller retries with the same key.
            Log::warning('finance_manual_retry_uncertain', ['exception' => $error::class]);

            return $this->json(['message' => __('finance_retry.uncertain'), 'outcome' => 'uncertain'], 503);
        }

        return $this->json([
            'id' => $result['id'], 'replayed' => $result['replayed'],
            'message' => __($result['replayed'] ? 'finance_retry.replayed' : 'finance_retry.accepted'),
        ], 200);
    }

    private function json(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status, self::NO_STORE);
    }
}
