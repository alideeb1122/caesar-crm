<?php

namespace App\Http\Controllers;

use App\Calendar\GoogleMeet\GoogleMeetConnections;
use App\Calendar\GoogleMeet\GoogleMeetFailure;
use App\Identity\OwnerReauthenticationRequired;
use App\Identity\OwnerSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * CAL-GOOGLE-MEET: the Owner connects the one dedicated organizer account. Only owner.calendar.google-meet.* routes exist; the
 * start is a CSRF POST, the callback the exact registered GET, and GoogleMeetConnections binds both to the same Owner session.
 * Results reach the page as a reason code in the flash, never as a token or Google response.
 */
final class GoogleMeetController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly OwnerSessions $owners, private readonly GoogleMeetConnections $connections) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $locale = $this->locale($request);

        return $this->owner($request, function () use ($request, $locale): Response {
            $shell = OwnerController::presentation($locale, $this->owners->current($request->session()), 'calendar');

            return response()->view('calendar.google-meet', $shell + $this->connections->status() + [
                'pageTitle' => __('google_meet.title'), 'outcome' => $request->session()->get('google_meet_outcome'),
                'errors' => new ViewErrorBag,
            ], 200, self::HEADERS);
        });
    }

    public function start(Request $request): RedirectResponse
    {
        return $this->owner($request, function () use ($request): RedirectResponse {
            try {
                return redirect()->away($this->connections->start($request->session()), 303, self::HEADERS);
            } catch (GoogleMeetFailure $failure) {
                return $this->back($request, $failure->reason);
            }
        });
    }

    /** Google returns here with code and state (or error); the query is consumed once and never echoed. */
    public function callback(Request $request): RedirectResponse
    {
        return $this->owner($request, fn (): RedirectResponse => $this->back($request,
            $this->connections->complete($request->session(), $request->query->all())));
    }

    public function disconnect(Request $request): RedirectResponse
    {
        return $this->owner($request, fn (): RedirectResponse => $this->back($request,
            $this->connections->disconnect($request->session()) ? 'disconnected' : 'not_connected'));
    }

    private function owner(Request $request, callable $action): Response|RedirectResponse
    {
        $locale = $this->locale($request);
        app()->setLocale($locale);
        try {
            $this->owners->touch($request->session());

            return $action();
        } catch (OwnerReauthenticationRequired|ValidationException) {
            return redirect()->route('login', ['lang' => $locale]);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('google_meet_owner_unavailable', ['exception' => $error::class]);

            return $this->back($request, 'unavailable');
        }
    }

    private function back(Request $request, string $outcome): RedirectResponse
    {
        return redirect()->route('owner.calendar.google-meet.show', ['lang' => $this->locale($request)], 303)
            ->with('google_meet_outcome', $outcome)->withHeaders(self::HEADERS);
    }

    private function locale(Request $request): string
    {
        // Google's callback carries no lang; the page language is the reader's choice elsewhere.
        return $request->query('lang') === 'en' ? 'en' : 'ar';
    }
}
