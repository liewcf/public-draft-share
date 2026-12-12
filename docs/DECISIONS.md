# Decisions

## 2026-12-12

- Only an explicit zero means Never. Missing, invalid and elapsed deadlines deny access. Retire the old token before changing a deadline. If that fails, leave the deadline and purge job intact and report an error. A failed replacement after retirement may leave no active link. This avoids extending access for someone who already has the old link.
- Store each new token and intended deadline together in a versioned `_pds_token` value. Require agreement with `_pds_expires`. Two editors can otherwise change the lifetime of each other’s links. Keep the public token opaque and read legacy tokens without rewriting them. Rolling back to 1.0.2 makes new links unavailable until the corrected code is restored.
- On competing inserts, roll back only the row this request added. Check ownership just before WordPress stores the purge event. Recheck the post and stored pair before returning the link. If revocation succeeds but unscheduling fails, keep the timestamp and a fingerprint of that job in `_pds_expires`. A retry can remove the exact event without duplicating its private URL.
- Apply the site's `pds_can_share_post` decision to viewing existing links and controls in both editors as well as to AJAX changes. The owner chose to keep links private from restricted editors. A valid link still grants read access only for its own post.
- Require a saved, eligible post for creation. Honor registered custom editorial statuses, password sharing by opt-in and the existing publication opt-out. Keep the original token when a post goes to the trash so restoring it can restore a still-valid link.
- Preserve existing enforced Content Security Policy headers. Add a separate policy for missing framing protection or opt-in strict mode. Combining directives could weaken a site's restrictions.
- Use the original timed purge event when a route changes. Never links have no scheduled event, so sites changing routes should clear the old paths during migration. Uninstall clears this plugin's scheduled events and metadata on every site. Deactivation keeps links for reactivation.

## 2026-10-09

- Removed OpenSpec from the repo (`openspec/`, the `AGENTS.md` managed block, the `.gitattributes` entry). This replaces the 2026-05-15 OpenSpec proposal rule. New rule: security or behavior changes need a dated entry here (what and why) before they are merged; plain bug fixes and small docs/config updates don't. Rationale: one-maintainer plugin; the proposal/spec/archive workflow cost more than it gave. The only spec (`share-link-access`) now lives in `docs/PROJECT_CONTEXT.md` under "Share Link Access Rules".

- Release ZIPs are built with `git archive --prefix=public-draft-share/` from the release tag. Rationale: the 1.0.1 ZIP had no top-level folder, so WordPress uploads unpacked it into `public-draft-share-1.0.1/` (a second copy, not an update), and it shipped dev files (`AGENTS.md`, `composer.*`, `phpcs.xml.dist`). `.gitattributes` `export-ignore` is now the single exclusion list (adds `README.md`, `docs/`, `openspec/`).

- Cache purges target every `?v=` variant a visitor may hold, not just the current one: `pre_post_update` records the pre-save version in `_pds_versions` (capped at 20, cleared on disable/regenerate). Rationale: `?v=` is the GMT modified time, which changes on every save and before `transition_post_status`, so purging only the current version missed the first-publish auto-disable path.
- `scheduled_purge_url()` always purges the URL stored with the cron event and adds the `?v=` variants only when that URL still matches the current token, so a missed unschedule never drops the stale URL.
- Share links reject posts in `trash`, `auto-draft`, or `inherit` status (denylist, so custom editorial statuses keep working). Treated as a direct bug fix.
- The `grant_read_cap` read-permission change and the trash rejection are recorded as OpenSpec change `update-share-link-access-checks` (new `share-link-access` capability), written after implementation at the owner's request.
- `get_route_base()` trims slashes and falls back to `pds` when empty, so rewrite rules, self-heal, and generated URLs share one value.

## 2026-05-15

- Initialized repo memory with root `AGENTS.md` plus `docs/PROJECT_CONTEXT.md`, `docs/DECISIONS.md`, `docs/TASKS.md`, and `docs/CHANGELOG_WORK.md`.
- Keep valid shared draft rendering delegated to the active WordPress theme; this plugin owns access checks, headers, routing, and invalid/expired error pages.
- *(Superseded 2026-10-09: OpenSpec removed; see the 2026-10-09 entry.)* Use OpenSpec proposals before new capabilities, breaking changes, architecture changes, or security/performance behavior changes; direct bug fixes and small documentation/config updates can proceed without a proposal.
