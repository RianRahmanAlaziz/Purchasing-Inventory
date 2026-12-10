# MGA-R2-002 — Preventive maintenance rules draft (D-02/D-03)

10 December 2026. REVIEW ONLY. Baseline 792 tests / 7349 assertions. R2-001 six user design preferences confirmed; formal GA and scope gates remain pending. Source RPD Maintenance GA v1.0, VEH-03..06 and FR-04. Source describes Max 10,000 KM and heavy equipment every two months; precise formula and hourmeter combination not specified. All formulas below proposed, not manual facts.

## D-02 — Vehicle KM interval
- Recommend maximum 10,000 KM since last verified qualifying service, not lifetime odometer or fixed multiples. Per-asset plan configurable to shorter interval (positive <= 10000 KM); proposed early warning 1000 KM before threshold configurable, less than interval; no invented calendar requirement.
- Example last service 40,000, interval 10,000, next 50,000. Current 48,999 normal, 49,000 due_soon, 50,000 due, >50,000 overdue. At actual verified service 50,500, next 60,500; no rounding to 60,000 and no auto reset on creating or completing WO. Due remains while WO open; verified closure of qualifying service advances baseline atomically once, not any repair/inspection. Until WO API available, design separately authorized audited historical service entry with evidence; do not fabricate a closed WO.
- Use decimal precision matching existing meter_readings (decimal:3), measured_at determines order, no floating arithmetic for threshold. Snapshot reading ID/value and verified service time; corrections must not silently rewrite baseline, review reconciliation with audit. No reading/baseline, unsupported meter, contradictory history or unverified reset => unknown/configuration_issue, never normal by default. No assumption zero baseline for legacy assets. Verified new-unit commissioning baseline as explicit audited initialization option; initial baseline policy requires review.
- Early warning optional/configurable. Confirm whether 10000 max hard cap per user and whether calendar trigger also required for vehicles. No automatic reminder configured in this package.

## D-03 — Heavy equipment
- Recommend 2 calendar months from last verified qualifying service, configurable by unit; optional hourmeter interval based on manufacturer/SOP (no universal 250/500-hour default). If both enabled, earliest reached trigger governs: OR, not AND. Calendar calculation in Asia/Jakarta local date, not 60 days; no-overflow end-of-month rule, e.g. 31 Dec 2026 + 2 months = 28 Feb 2027. Actual verified service restarts interval; no retroactive adjustment.
- Calendar due on target date (whole day), overdue next day; proposed early warning 14 calendar days, adjustable less than interval. Hourmeter due at exact target, overdue above; optional early warning configured per unit. Example service 10 Dec 2026 at 1200 h, 2 months -> 10 Feb 2027; illustrative 250 h interval -> 1450 h; if 1450 h on 20 Jan 2027, due already. If date reaches 10 Feb before hour threshold, due on date. No postpone to workday automatically: maintenance plan calendar separate from daily operational control; weekend may still be due.
- Combined triggers: proven overdue wins, else proven due, else unknown if an enabled trigger lacks evidence, else due_soon, else normal. Return individual trigger states and missing evidence; known due must not be hidden by unknown meter. No silently infer hourmeter from KM. Support existing odometer_km/hourmeter_hours/both profiles without changing historical mode. Meter replacement/reset separate decision; fail closed.

## Proposed design for ERD review after rule confirmation
Plan master per asset and service task/type; versioned rule with effective date and actor/reason (KM interval, calendar months, hours, threshold warning, mode); explicit baseline and immutable verified service history; due calculation read-only from effective plan and latest valid meter evidence. Distinguish baseline snapshot, due target and planned appointment. Changes prospective with audit; do not silently erase overdue obligations or duplicate active service cycles, exact policy for changing existing due target still review. No stock/payment change, no automatic exemption, no auto WO or notification. Verified qualifying WO link unique to service cycle/plan as appropriate; design atomic linkage at WO implementation. Do not lock enum/schema yet.

## Decisions for confirmation
1. Vehicle: 10,000 KM maximum interval since last qualifying verified service, per-unit shorter configurable; calendar trigger optional or not initially.
2. Heavy equipment: default 2 calendar months, per-unit configurable, optional hourmeter with OR when both.
3. Early warnings: proposed defaults 1,000 KM / 14 days, hour warning configurable without universal default.
4. Baseline: verified service actual meter/date, explicitly evidenced commissioning or legacy history; unknown when missing; only verified qualifying service resets; no automatic reset merely WO completed.
5. Plan revision: prospective audited effective versions; confirm approach to already-due cycles before implementation.

D-04 document expiry vs periodic inspection will be reviewed for R2-005 separately. D-10/D-11 and formal GA approval remain open. No application, DB migration or grant changes. After design choices, prepare technical ERD and acceptance cases, then implement only after relevant gates.

## Confirmed user design preferences — 10 December 2026
A. Vehicle maximum 10000 KM since last verified qualifying service, shorter configurable.
B. Optional calendar trigger configurable per vehicle.
C. Heavy equipment default two calendar months, configurable with optional hourmeter.
D. Combined trigger OR (first reached).
E. Default early warnings 1000 KM / 14 days adjustable, hours configured per unit.
F. Baseline reset based on actual verified service; incomplete evidence unknown.
G. Effective-dated version history with audit; existing overdue cannot be erased.
No additional notes. These are confirmed project design inputs, not formal GA sign-off. D-02/D-03 formal register status remains PENDING. Technical split R2-002A master/version foundation (development branch only) and R2-002B baseline/cycle design. D-10/D-11, correction/reset, active-cycle tightening and formal release gates remain open.
