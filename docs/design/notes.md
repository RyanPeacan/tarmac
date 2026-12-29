# Tarmac — Quiet Signal design notes

Open the HTML files in a browser. The app copies the colours from `tokens.css` to `resources/css/tokens.css`.

All 14 screens share three external assets — `fonts.css`, `tokens.css` and `base.css` — with zero external network requests and zero page-local colours. Every page supports light and dark via `@media (prefers-color-scheme: dark)` plus `?theme=light`, `?theme=dark` and the `System / Light / Dark` switch in Sam's account menu (`System` is default).

## 1. Design tokens (`tokens.css`)

### Surface hierarchy
Dark mode is built on warm obsidian tones rather than inverted light values, with distinct elevation steps so stacked layers never merge:

| Token | Light | Dark | Purpose |
|---|---|---|---|
| `--bg-canvas` | `#F5F2EB` | `#12110F` | Page and board canvas |
| `--bg-recessed` | `#EBE6DA` | `#171512` | Done cards, table header bands, active nav pill, tab tracks |
| `--bg-header` | `#FAF8F3` | `#191714` | Top navigation bar & active filter strip |
| `--bg-quiet` | `#FAF8F3` | `#1D1B17` | Routine board cards, table shells, form sections, card sidebar |
| `--bg-elevated` | `#FFFFFF` | `#27241E` | Signal board cards, card detail body, auth cards, active tabs |
| `--bg-popover` | `#FFFFFF` | `#312D26` | Account menu, Move to… menu, table row menus |
| `--bg-modal` | `#FFFFFF` | `#2C2822` | Dialogs and slide-up mobile sheets (`--bg-modal-header` for bands) |
| `--bg-input` | `#FFFFFF` | `#151310` | Recessed editable fields (darker than cards/modals in dark) |
| `--bg-code` | `#EEEAE0` | `#161411` | Code blocks, recovery codes, one-time tokens, webhook payloads |

### Ink, borders, signals & labels
- **Ink:** `--text-primary`, `--text-secondary`, `--text-muted`, `--text-disabled`, `--text-on-ink` (for charcoal/parchment primary buttons), `--text-on-danger`.
- **Borders:** `--border-soft` (hairlines & table rows), `--border-card` (cards & containers), `--border-meaningful` (inputs, selects, secondary buttons, empty dashed slots; ≥ 3:1 against adjacent surfaces), `--border-popover` and `--border-modal`.
- **Signals:** `--sig-human` (terracotta: needs a person, warnings, expiring tokens), `--sig-agent` (harbor blue: agents in general, selected rows, focus ring; what shows one agent uses the colour picked for that agent), `--sig-wake` (pine: wakes-agent lists), `--sig-danger` (crimson: blocked cards, paused alerts, failed deliveries, destructive actions), `--sig-done` (forest: finished lists, active/healthy badges). Each has `-bg` and `-border` pairs.
- **Labels:** `--lbl-bg`, `--lbl-fg`, `--lbl-border` (neutral labels such as `feature`), plus semantic sets for `security`, `bug` and `docs`. Every label combines a distinct tint with a 1 px border so it reads cleanly on recessed, quiet, elevated and modal surfaces in both themes.
- **Scale:** `--text-xs` (11.5 px) to `--text-3xl` (32 px), `--space-1` (4 px) to `--space-12` (48 px), `--radius-xs` (3 px) to `--radius-pill`, and layered warm shadows (`--shadow-signal`, `--shadow-popover`, `--shadow-modal`, `--shadow-drag`, `--shadow-toast`).

## 2. How Filament 5 parts map to Quiet Signal CSS

Only `board.html` and `card.html` use custom layouts. Every other screen maps directly to standard Filament 5 markup restyled via CSS:

- **Top navigation (`.topbar`, `.nav-links`, `.account-menu`, `.mobile-drawer`):** Filament's top navigation bar uses `--bg-header` with `Source Serif 4` branding, quiet pill active states (`--bg-recessed`), and a vertical hairline dividing member views (`Board`, `Projects`, `Labels`) from admin resources (`Lists`, `Agents`, `Tokens`, `Webhooks`, `Users`, `Activity`). Members (`projects.html?state=member`) only see the first three items. On phones (≤ 767 px), navigation collapses into the round-1 slide-out drawer with the `System / Light / Dark` switch built in.
- **Resource headers & tabs (`.fi-header`, `.fi-tabs`):** `Source Serif 4` page titles with plain sentence-case subtitles and segmented pill tabs (`--bg-recessed` track, `--bg-elevated` active tab).
- **Tables (`.fi-table-card`, `.fi-table`, `.row-menu`, `.fi-pagination`):** Generous row padding on `--bg-quiet` with `--border-soft` horizontal hairlines only, `--bg-recessed` headers, `--bg-row-selected` highlights, and inline-popover row action menus. Below 768 px, tables automatically convert to stacked key/value cards using `data-label` attributes — zero horizontal scrolling and ≥ 44 px tap targets on every control.
- **Forms & sections (`.fi-section`, `.input`, `.select`, `.checkbox`, `.switch`, `.repeater-row`):** Standard Filament `Section`, `Grid` (used on `lists.html` for the 7/5 list-and-edit split), `TextInput`, `Select`, `Toggle`, `Checkbox`, `Radio` and `Repeater` fields styled with recessed `--bg-input` wells and crisp `--border-meaningful` outlines.
- **Modals & notifications (`.modal-backdrop`, `.modal`, `.toast`, `.alert-banner`):** `--bg-modal` over `--bg-scrim`, converting to full-width bottom sheets on phones. Notifications (`Done`, `Problem`, `Note`) use tinted backgrounds, matching borders and non-shrinking 16 px icons.

## 3. Fonts & icons licences

- **Source Serif 4** (weights 500, 600, 400 italic) — SIL Open Font License 1.1 (embedded WOFF2 in `fonts.css`).
- **DM Sans** (weights 400, 500, 600) — SIL Open Font License 1.1 (embedded WOFF2 in `fonts.css`).
- **JetBrains Mono** (weights 400, 500) — SIL Open Font License 1.1 (embedded WOFF2 in `fonts.css`).
- **Icons & illustrations:** Custom inline SVGs (12–24 px, 1.2–1.6 px strokes, including the authenticator QR vector and wireframe attachment preview) created for Tarmac — MIT licence.

## 4. What changed on the board (`board.html`)

1. **Neutral labels in dark mode:** Raised `--lbl-bg` to `#38342C` and added a 1 px `--lbl-border` (`#7B7467` dark / `#B3AA97` light) across all label pills so `feature`, `docs`, `bug` and `security` stand out clearly on quiet, raised and recessed cards.
2. **TAR-40 alert icon sizing:** Set `svg { flex-shrink: 0 }` globally and bumped `.signal-note > svg` to `15 × 15 px` (`min-width: 15px`), fixing the flex-squished icon in TAR-40's "Alerts are paused" box and every other alert/badge.
3. **Filtered state (`?state=filtered`):** Active filter selects highlight in `--sig-agent-bg`; a dedicated active-filters bar displays matching count, removable chips (`Project: Harbor Booking ×`, `Label: feature ×`), and `Clear all filters`; list counts switch to `matched / total`; lists with zero matches show a calm dashed empty-match box with an inline `Clear filters` button (distinct from genuinely empty lists such as `On hold`).
4. **Navigation & account switch (`?state=account`):** Added `Lists` to the admin nav group, separated member vs admin items with the hairline divider, and added the account menu popover (and mobile drawer section) with the `System / Light / Dark` switch.
5. **Added states:** `?state=empty` (fresh board with lists and no cards), `?state=loading` (warm shimmer skeletons respecting `prefers-reduced-motion`), and `?state=error` (concurrent-edit move failure toast + subtle danger outline on TAR-49).

## 5. Decisions made

- **Member vs Admin navigation order:** Placed `Board`, `Projects` and `Labels` ahead of the divider so hiding the six admin-only items (`Lists`, `Agents`, `Tokens`, `Webhooks`, `Users`, `Activity`) in member mode (`projects.html?state=member`) leaves a balanced left-aligned bar with no orphaned divider.
- **`lists.html` layout:** Used a standard Filament 12-column grid (7 columns reorderable table with drag handles + row menu alternative; 5 columns `Edit "To do"` form section) so both the ordered lists and all six list-configuration fields are visible together without inventing non-Filament markup.
- **Card editing & conflict (`card.html`):** Kept title and description clean in default view with inline `Edit` triggers, and showed the active Markdown editor alongside the concurrent-edit banner in `?state=conflict`.
- **Example tokens & IPs:** Used `tarmac_agent_EXAMPLE…` prefixes, `example.com` hosts, and RFC 5737 documentation IP addresses (`198.51.100.*`, `203.0.113.*`, `192.0.2.*`).

## Changes after review (2026-12-27)

- The current page in the navigation has its own token, `--bg-nav-active`, because `--bg-recessed` can't be seen in dark.
- The QR code is always dark on white (`--qr-paper`, `--qr-ink`). Many authenticator apps can't read an inverted one.
- People pick from the app's nine colours (`--pick-*`), the same as `App\Enums\Color`.
- Approving a chat app asks for read-only or full access.
- A failed sign-in never says which part was wrong, because that shows who has an account.
- Row actions on Tokens (edit, replace, revoke) are in a row menu, as on Users.

**Where a screen and the plan differ, the plan decides what is on it and the design decides how it looks.** Known gaps: the webhook form lacks project limits, the secret and "include card text"; the delivery body is simplified; the archived and blocked cards reuse TAR-49's comments.

## Flight Deck refresh (2026-12-28)

- **Logo mark:** Replaced the serif wordmark + floating terracotta dot with a geometric inline SVG **Runway-T** mark (`resources/views/components/brand-logo.blade.php` and `public/favicon.svg`) paired with tight geometric `DM Sans` (`-0.03em`).
- **Palette & surfaces:** Shifted from warm alabaster/stone to Flight Deck **Cool Porcelain** (light) and **Aero Obsidian** (dark) with subtle ambient top glow, frosted navigation bar, specular top inner highlights (`--specular-top`), and recessed board lane trays (`--bg-lane`).
- **Agent telemetry:** Active AI agent cards and the board working badge use an animated radar pulse (respecting `prefers-reduced-motion`). The badge counts several agents, so its pulse stays cyan (`--sig-agent`). A claimed card's border, glow, tint, top hairline sheen, agent strip and pulse, the "Claimed by" box, and the side line, avatar and badge of an agent's comment use the agent's own colour (`--pick`, from `data-color`), with small text at 60% of it mixed with `--text-primary`. Cards also have inline checklist micro-progress bars and tabular mono timestamps.

