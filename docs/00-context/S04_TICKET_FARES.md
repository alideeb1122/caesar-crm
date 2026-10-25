# S-04-T1 — ordinary ticket fare calculations

Status: implemented and verified locally, 2026-10-25. This is an internal foundation for the next ticket-create input slice, not an exposed booking form or completed S-04 workflow.

## Scope and contract

Source: [reservation workflow](../01-planning/RESERVATIONS_WORKFLOW_SPEC.md), fare breakdown and financial-calculation sections, and [planned ticket model](../02-architecture/data-model/02-reservations-ground-transport.md). No new business decision or schema was introduced.

`App\Reservations\TicketFares::calculate(array $input): array` supports ordinary issued/change/split fare arithmetic. `total_only` retains entered totals and passenger counts without inventing per-person lines. `per_category` derives totals from nonzero adult/child/infant counts and their unit sale/cost strings; posted totals/profit and inactive-category rates are not authoritative. Returned lines retain unit and category totals separately.

Amounts are nonnegative decimal strings with at most15 integer digits and3 fractional digits, returned at scale3. Arithmetic uses integer thousandths with checked products and sums bounded by DECIMAL(18,3); no float, conversion or new dependency. Counts are nonnegative integers or ASCII digit strings with at least one passenger. Internal invalid input raises `InvalidArgumentException`. A negative computed profit is returned with `is_loss`; confirming and auditing it remains the future ticket command's responsibility.

The class has no runtime caller yet: connecting it to the next create-input slice is required before claiming any operational feature. Refund arithmetic, currency validation, localized field errors, authorization, supplier validation, database persistence, files and financial delivery are outside this card. It does not reuse visa approval or extend the visa-only unscanned-file exception.

## Evidence and review

Claude session85f94b48-7809-4796-bc5f-e5dcd6e3df9e implemented only `app/Reservations/TicketFares.php` and `tests/Unit/TicketFaresTest.php`, then exited successfully and released ownership. Codex read both complete files and independently ran:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/TicketFaresTest.php
php vendor/bin/pint --test app/Reservations/TicketFares.php tests/Unit/TicketFaresTest.php
git diff --check
```

PHPUnit42 passed/46 assertions/no skips; Pint and whitespace checks passed. Coverage includes direct totals/no fabricated fares, exact mixed-category totals, fractional arithmetic, inactive stale rates, loss/zero results, amount/count/type rejection, boundary acceptance and product/sum overflow. No mocks or old-test changes. Pure arithmetic only; no database or live-account acceptance claimed. Full application CI was not run for this isolated card. Existing shared-header edits remain separate and uncommitted; no upload or hosted change occurred.

Next: create-input validation and the ordinary-ticket form using legacy fields and approved decisions, then bounded persistence/files/finance integration. Preserve independent payment/client axes and no mandatory head approval before the initial booking financial event.
