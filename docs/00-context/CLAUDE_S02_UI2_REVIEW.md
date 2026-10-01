# S-02-UI2: Owner mobile navigation

Date: 2026-10-01. Implementer: Codex. Planner/reviewer: Claude.
Base: d987bc2, code inherited from main 8a7a5cc. User requested a clear hamburger instead of crowded stacked navigation, then continued TOTP and HTTP wiring in separate cards.

## Scope and acceptance

Existing local-only Owner preview, no DB, authentication, business actions or deployment changes. Preserve UI1 content, tokens and unavailable links. Mobile: labelled hamburger below the header, closed by default, vertical in-flow disclosure, keyboard/44px touch support, RTL/LTR. Native details works without JS; tiny local enhancement closes on Escape and prevents focus remaining in hidden navigation. Outside clicks and focus changes do not collapse the in-flow menu. Desktop navigation unchanged. No new package or external asset.

Files: owner preview Blade, owner-preview CSS, owner-navigation JS, ar/en owner_preview translations, OwnerPreviewTest, this reference and TASK_BOARD/PROJECT_STATE/VERIFICATION/CHANGELOG.

References: CLAUDE_S02_UI1_REVIEW.md, PRODUCT.md, UX_DESIGN_BRIEF.md, D-037/D-104/D-109, user approval. No new business decision.

## Planning/review

Claude recommended native details, vertical navigation and small stateless Escape/outside/focusout enhancement. Codex chose an in-flow disclosure in a compact strip directly below the header instead of an overlay: no-JS users do not encounter hidden focused content. Desktop sidebar is hidden only at <=700px. No modal or drawer focus trap needed. Labels and content preserved, including preview label.

Targeted PHPUnit: 30 passed, 119 assertions. Pint and diff-check passed. Browser: 375px Arabic, visible hamburger/vertical open menu; Enter/Tab/Escape closes and restores summary focus; no horizontal overflow. Remaining widths/locales and code review pending. Existing no-script assertion intentionally replaced with exactly one local external script and no inline script. No DB/auth/session boundary weakened.

Claude review faa2716: F1 closing an in-flow menu on pointerdown can move the clicked target before click. Accepted and removed outside dismissal plus focusout (O1), so content never jumps while clicking/tabbing out. Escape and summary toggle remain. O2 uses the exact CSS max-width media query; O3 restores summary focus when a focused desktop sidebar disappears; O5 pins local script/defer. O4 null guard not added: script has one concrete page with mandatory markup.

Claude targeted re-review of 141a0fc: F1/O1 closed, O2/O3 correct, no important new issue or required change. Code review accepted; CI still required before merge. Targeted tests now 30 passed / 121 assertions. Browser Arabic/English at 375px, widths 320/375/700/701/1280 without horizontal overflow; final outside click leaves the menu open and Escape closes it. Mobile-to-desktop focus moves to content. Reverse focus transition has source review but browser result was inconclusive. No actual screen-reader, iOS/Android, disabled-JS or 200% zoom run; native fallback was inspected structurally, not runtime-tested.
