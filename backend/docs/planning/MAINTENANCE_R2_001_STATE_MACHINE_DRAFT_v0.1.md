# MGA-R2-001 — Draft state machine Request & Work Order v0.1

Date: 10 December 2026. Status: PROPOSAL FOR REVIEW (not approved). Baseline 792 tests / 7349 assertions, user report on 89e0230. No production change, no migration, no API, no permission grant. D-10/D-11/D-13 formal decisions remain PENDING.

## Source boundaries
RPD_Maintenance_GA_v1.0.md section 8.3 proposes request requested -> reviewed -> approved -> converted_to_work_order and WO draft -> assigned -> in_progress -> completed -> closed; rejected/cancelled are alternatives after approval. FR-06 covers request logs/imports from Smart Salary (VEH-10, AST-03); FR-07 covers work orders and history (VEH-03, AST-06, FAC-02); FR-17 audit. The following additions, actor restrictions, cardinalities and transitions are design proposals, not facts from the RPD. D-07 external integration pending; D-12 part issue pending; D-02/D-03/D-04 preventive/documents pending.

## Request flow (proposal)
```mermaid
stateDiagram-v2
    [*] --> requested
    requested --> reviewed : GA review
    reviewed --> approved : authorized checker
    reviewed --> rejected : authorized checker
    requested --> cancelled : requester or authorized GA
    reviewed --> cancelled : authorized GA
    approved --> cancelled : authorized GA before WO
    approved --> closed_without_wo : authorized GA resolution evidence
    approved --> converted_to_work_order : create draft WO atomically
    converted_to_work_order --> closed : linked WO verified and closed
    converted_to_work_order --> approved : linked WO cancelled before start
```

| From | To | Actor/guard proposal |
|---|---|---|
| new | requested | Local authorized requester (own identity) or GA authorized to record on behalf; external identity may be unresolved, never fabricate a User ID. |
| requested | reviewed | GA permission, asset and scope validated, priority/problem classified; preserve original report. |
| reviewed | approved / rejected | Separate authorized checker; no self-approval, including creator and requester if local; mandatory decision reason. No direct conversion before approval. |
| requested | cancelled | Own local requester or authorized GA; reason required. |
| reviewed / approved | cancelled | Authorized GA only, before conversion / no active WO; reason required. |
| approved | closed_without_wo | Authorized GA resolution without technical work; reason, resolution evidence/note required; prior approval remains. |
| approved | converted_to_work_order | Authorized WO creator; creates draft WO and changes request in same transaction. |
| converted_to_work_order | closed | Only through linked WO completed -> closed verification in same transaction. |
| converted_to_work_order | approved | Only through cancellation of linked draft/assigned WO in same transaction; retain cancelled WO and reason. |

Rejected/cancelled/closed/closed_without_wo terminal; no PATCH status or hard deletion. New linked follow-up request for issues after closure; no reopening closed records. Unidentified asset allowed at submission as text for triage only; approval/conversion requires valid Maintenance asset and owner PT. No auto-create master. Priorities low/normal/high/urgent proposed; urgent is flag for prioritization, not approval bypass. No SLA until agreed.

## Work Order flow (proposal)
```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> assigned
    assigned --> assigned : audited reassignment before start
    assigned --> in_progress
    in_progress --> completed
    completed --> in_progress : verifier returns for rework
    completed --> closed : independent verification
    draft --> cancelled
    assigned --> cancelled
```

| From | To | Actor/guard proposal |
|---|---|---|
| new | draft | Authorized GA; linked approved request, or standalone preventive/corrective/inspection WO with source and asset. Preventive due logic not implemented yet. |
| draft | assigned | Authorized dispatcher; active accountable internal user, planned date, scope. Vendor work tracked by accountable internal user, not vendor login. |
| assigned | assigned | Dispatcher changes assignee before start with reason/history; no silent overwrite. |
| assigned | in_progress | Assigned active user with execution permission. Record server timestamp. |
| in_progress | completed | Assigned active user with completion permission, actual work, result, evidence references when required; record completion timestamp. No reset of service meter without future approved servicing rules. |
| completed | in_progress | Independent verifier returns for rework with reason and audit; preserve earlier completion attempt. |
| completed | closed | Independent authorized verifier, not executing/completing user; confirm result. Linked request closes atomically. |
| draft / assigned | cancelled | Authorized GA, reason, no started work or stock issue. Linked request returns to approved. |

No ordinary cancellation after work starts (exception handling requires separate SOP). No direct closed transition from in_progress or draft. No deletion, silent reassignment after start, reopen closed WO or edits to completed historical evidence. Rework permitted before close. Proposed requester feedback optional, not a mandatory approval gate. External requester may not have ERP account.

## Cardinality / identity / scope
- One request has at most one non-cancelled WO; cancelled pre-start WO remains in history and can be replaced by new draft. No parallel child WOs in MVP. Standalone WO may have null request relation. Every WO has one valid asset, owner company snapshot and scope; request may be unlinked during triage but needs an asset for approval. If later work needs separate assets or tasks, create separate linked follow-up requests (future grouping optional).
- Owner company follows R1 preference PT purchaser; usage location does not change ownership. User default_company_id, asset PIC, location, request input and assignment do not grant access. Explicit authorized PT scope and separate cross-PT read/write permission required; exact authorization implementation and matrix D-11 pending. Local requester own records, assigned executor assigned WOs, GA/approver/verifier permission plus allowed PT. No blanket role bypass. External on-behalf capture preserves original requester reference and source, actor from auth.
- Existing roles remain as configured (including classification exception); GA, approver, executor, verifier are functional responsibilities, not new Spatie roles. Actor may hold multiple permissions; transaction guards still separate maker/checker and executor/verifier. No role auto-grant.
- Smart Salary MVP manual entry/import with source namespace + external reference dedupe if reference available; identical replay returns existing with authorization; differing payload conflict; absent reference not automatically deduplicated by name/description. No external API or automatic notifications assumed. Source system access/specification D-07.
- WO cost estimate/actual may be recorded only as information if approved later, not payment, PO, GRN or stock event. D-12/R3 gates actual issue/return; no stock/asset owner or meter mutation in request/WO transitions. Completion alone does not automatically create exemption or satisfy KM compliance. Evidence private and authorized; attachment rules R2-006.

## Candidate permission matrix (not registered)
| Responsibility | Candidate permissions |
|---|---|
| Requester | maintenance.requests.create, maintenance.requests.view-own, maintenance.requests.cancel-own |
| GA operator | maintenance.requests.record-on-behalf, maintenance.requests.view, maintenance.requests.review, maintenance.requests.cancel, maintenance.requests.resolve-without-wo |
| Approver | maintenance.requests.decide |
| WO creator / dispatcher | maintenance.work-orders.create, maintenance.work-orders.view, maintenance.work-orders.assign, maintenance.work-orders.cancel |
| Executor | maintenance.work-orders.view-assigned, maintenance.work-orders.start, maintenance.work-orders.complete |
| Verifier | maintenance.work-orders.verify (close or return) |
| Auditor | authorized request/WO view and audit read, no write |
| Cross-PT | explicit additional per-domain read/write scope, names/allowed-company implementation D-11 pending |

All actions require active account and appropriate record/asset/company scope; possession of permission does not waive scope or state constraints. Exact naming and role mappings pending. No assumption that all HR/super_admin/general_manager receive any permission.

## Transaction and test plan
- Transaction and parent row locks in documented common order (review with R1: asset -> request -> WO -> child audit). Recheck scope/permission/current state after locks; unique DB invariant for at most one non-cancelled WO (design at ERD stage, no schema finalization). Audit actor, action, before/after, reason, time, correlation; append only. Do not derive state transitions from client payload. Idempotent replay/conflict for conversion/completion/close/import; reauthorize replay; no external call within transaction.
- Tests: 401/403 inactive, wrong scope/owner/assignment, maker-checker, verifier separation; missing asset/invalid transition 422/409; duplicate import, concurrent approval/convert/close, cancellation vs start, repeated conversion after cancellation, rework, rollback of WO/request/audit, untouched inventory/finance and meter/compliance, no grant or automatic dispatch. Test cases and API contract once choices agreed.

## Choices for user/GA review
A. Approval mandatory for every accepted request; separate maker/checker.
B. Approved simple requests can close without WO with audited reason/evidence.
C. One active/non-cancelled WO per request, retain cancelled replacements; standalone preventive/corrective/inspection WO allowed.
D. Executor completes, independent authorized verifier closes or returns rework; requester feedback optional.
E. Existing roles, granular permission, no auto grants; owner PT vs usage location, explicit PT authorization; D-11 details still pending.
F. External manual/import first with dedupe reference, internal accountable user for vendor work; no automatic messages or stock mutation. Cancellation only before WO start; new linked request after close.

Confirm or revise these choices as design preferences. Formal approval requires named authorized GA/product owner, date, evidence and affected scope in register. No implementation or formal decision status changed. R2-002..007 require D-02/D-03/D-04; D-10/D-13 and scope decisions required before R2 request/WO code. Release remains blocked as recorded in F3.

## User design confirmation — 10 December 2026
The user explicitly confirmed the six choices presented in the interactive R2-001 review (labels below follow the actual user form, not the differently grouped A–F in the earlier draft):

| Choice | Confirmed design preference |
|---|---|
| A | Mandatory approval by another authorized officer. |
| B | Request may be closed without WO, with reason and audit. |
| C | One non-cancelled WO per request; replacement after cancellation allowed. |
| D | A different verifier closes WO. |
| E | Internal or vendor work, with accountable internal PIC for vendor work. |
| F | Ordinary cancellation only before in_progress. |

No additional user notes. These six preferences are accepted design inputs for subsequent work, not formal GA sign-off. Other draft assumptions (including standalone WO authorization, requester feedback, rework, specific actor grants, company scope, import identity, cost thresholds and exceptional cancellation) remain proposals unless already confirmed elsewhere. D-10/D-11/D-13 formal status remains PENDING. No code, enum, migration, role grant or production changes. Proceed with D-02/D-03 preventive rule review before R2-002 schema implementation.
