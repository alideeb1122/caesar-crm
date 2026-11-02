<?php

namespace App\Dashboards;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The Owner and head home's executive summary state, from ExecutiveSummary's own fresh reads: ready, invalid (a rejected
 * filter, never a sign-out) or unavailable (an unexpected error, logged by class with an opaque reference, never a zero).
 * A session failure (the login key) is rethrown for the caller's sign-in redirect; an AuthorizationException passes through.
 */
final class DashboardHome
{
    /** The home's own filter keys; any other key except lang reaches ExecutiveSummary and is rejected there. */
    public const FILTERS = ['period', 'from', 'to', 'department'];

    public function __construct(private readonly ExecutiveSummary $summaries) {}

    /**
     * @param  'owner'|'head'  $reader
     * @return array{state: 'ready'|'invalid'|'unavailable', summary: ?array, filters: array<string, string>, invalid: list<string>, reference: ?string}
     */
    public function read(string $reader, Session $session, array $query): array
    {
        unset($query['lang']);
        // Laravel converts empty query fields to null; both spellings mean "not chosen" only for known form fields.
        $query = array_filter($query, fn (mixed $value, int|string $key): bool => ! (in_array($key, self::FILTERS, true) && ($value === '' || $value === null)), ARRAY_FILTER_USE_BOTH);
        $filters = array_filter(array_intersect_key($query, array_flip(self::FILTERS)), 'is_string');
        $state = ['state' => 'ready', 'summary' => null, 'filters' => $filters, 'invalid' => [], 'reference' => null];
        try {
            $state['summary'] = $reader === 'owner' ? $this->summaries->forOwner($session, $query) : $this->summaries->forHead($session, $query);
        } catch (ValidationException $error) {
            if (isset($error->errors()['login'])) {
                throw $error;
            }
            $state['state'] = 'invalid';
            $state['invalid'] = array_map('strval', array_keys($error->errors()));
        } catch (AuthorizationException $error) {
            throw $error;
        } catch (Throwable $error) {
            $state['state'] = 'unavailable';
            $state['reference'] = bin2hex(random_bytes(6));
            Log::warning('executive_summary_unavailable', ['exception' => $error::class, 'reference' => $state['reference']]);
        }

        return $state;
    }
}
