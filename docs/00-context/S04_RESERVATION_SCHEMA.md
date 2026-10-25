# S-04-DB1 — reservation storage

2026-10-26: source-reviewed candidate; real MariaDB CI acceptance pending. No live migration or operational save route.

Migrations000046–000048 add `reservation_suppliers`, `air_tickets`, `ticket_fare_lines` with InnoDB/utf8mb4, restrictive real FKs, DECIMAL(18,3), driver guards and refusal to roll back populated tables. Names/snapshots190characters, PNR50, notesTEXT65535UTF-8bytes follow the DDL in `D:/RES/database/schema.sql`; `TicketInput` checks normalized character/byte limits without truncation.

Five operation types share one ticket table; PNR is nonunique and no parent is required. Ordinary refund amounts are zero; full/partial refunds have zero sale/cost and total-only mode. Profit is derived. Independent payment/client axes and optional agency customer names match current input. Counts use the existing arithmetic limit; public IDs use a unique TKT prefix without fixed-width invention.

Fare lines retain count/unit/line totals with exact product checks. A constant per-category discriminator and composite FK to ticket `(id,fare_mode)` forbid lines on total-only/refund parents and changing the mode of a parent with lines. This justified discriminator is the only extra column versus the planned line model. Cross-row sums/count agreement, supplier activity, permissions, identity/department immutability, numbering, idempotent save and loss-confirmation audit remain the future locked create service, not schema guarantees. No seed, SMTP or file-policy change.

Claude6629b6fe-1dec-4d01-b2ee-0b40da235a7e completed scoped implementation after login recovery and released ownership. Codex reviewed all migrations, the complete new DB test and runtime/test/translation diff. Independent local result:227cases,140passed/446assertions,87DBskips(not acceptance); changed-PHP Pint/diff passed. CI runs the new suite initially, after isolated3-step rollback/recreation and after full recreation. Rollback leaves45migrations; recreation48. Old step counts shift3 except the chained single-step rollback, which stays1. Mechanical comparison proved all previous CI lines remain after only expected substitutions; no prior gate/filter/assertion/permission removed.

Real MariaDB10.11.18 and complete CI acceptance pending before operational work. Next: numbering/transactional creation/audit, complete form, files and finance integration, including both refunds. No booking or refund is saved yet.
