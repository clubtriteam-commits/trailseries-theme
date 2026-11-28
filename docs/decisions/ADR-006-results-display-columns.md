# ADR-006: Public results tables show no Age and no Status column

- Status: Accepted
- Date: 2026-11-27
- Amends: ADR-001 (display part only; storage unchanged)

## Context

ADR-001 fixed one column set for every results table, stored and shown:
Place | First name | Last name | Team | Age | Bib# | Finish Time | Status.
On the redesigned site the owner found two of them of no use to visitors:

- **Status** reads "Finished" on almost every row; the few non-finishers are
  already visible by having no place.
- **Age** is the age typed into the protocol, often empty or inconsistent
  between years, and shown without any grouping.

The owner plans age groups later, which will need the stored ages.

## Decision

- Storage does not change. `TSR_Schema::CORE_COLUMNS`, `TSR_Result_Row` and
  the JSON shape keep `age` and `status`; validation is unchanged.
- Display uses `TSR_Schema::DISPLAY_COLUMNS`: Place | First name |
  Last name | Team | Bib# | Finish Time, then splits. `TSR_Renderer` has no
  other input, so every table still has the same columns by construction.
- A non-finisher's status is shown in the time cell: DNF, DNS, DSQ as the
  code; over the time limit as the time plus "извън лимита"; finished with no
  time as "финиш без време". Rows keep their `tsr-status-*` class.

### Update 2026-11-27 (owner-approved results-table mockup)

Shown columns are now `TSR_Schema::DISPLAY_COLUMNS` = Място | Бегач | № |
Време | Изоставане | мин/км, then splits. "Бегач" is first + last name with
the team on a second line. "Изоставане" (gap to the fastest finisher) and
"мин/км" (time ÷ `_tsr_distance_km`, "-" when the distance is unknown) are
computed by `TSR_Renderer` from the stored times; nothing new is stored.
Places 1–3 get a podium mark. `tsr_results_summary()` gives the theme the
finishers count and winner for section headings.

### Rule 2026-11-28: the gap reads from place 1 (owner)

- "Изоставане" is measured from the finisher in **place 1** with a usable time
  (`TSR_Renderer::winner_seconds()`), never from the fastest time in the
  table. A faster time further down (a runner in the wrong distance table, a
  typo) shows "-" instead of a negative gap. Section headings name the same
  winner (`tsr_results_summary()`).
- `TSR_Result_Checks::check()` flags what does not fit: a time faster than
  the winner, times going backwards by more than 5 s, a finisher with
  0:00:00, a pace outside 2:45–20:00 min/km. It never changes data.
- New results: the admin upload preview lists these as "Проверка: …"
  warnings before publishing; publishing is not blocked.
- Old results: `wp tsr check-results [--report=file]` audits every table
  (first run 2026-11-28: 956 tables, 140 with findings).

## Consequences

- Age is kept for the planned age-group feature (own column or filter, to be
  designed then).
- Status is no longer a column; a script or style that relied on the eighth
  column would break (none existed when this was decided).
