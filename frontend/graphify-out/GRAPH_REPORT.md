# Graph Report - frontend  (2026-12-24)

## Corpus Check
- 208 files · ~83,591 words
- Verdict: corpus is large enough that graph structure adds value.
- Unclassified: 2 file(s) not represented in the graph (top: (none) 1, .ico 1)

## Summary
- 1207 nodes · 3137 edges · 105 communities (78 shown, 27 thin omitted)
- Extraction: 99% EXTRACTED · 1% INFERRED · 0% AMBIGUOUS · INFERRED: 44 edges (avg confidence: 0.85)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- Modules Features
- Purchase Orders Features
- Application Routes
- Users Features
- Modules Features
- Frontend Configuration
- Items Features
- Maintenance Features
- Maintenance Features
- Maintenance Features
- Companies Features
- Frontend Utilities
- Application Routes
- Purchase Orders Features
- Maintenance Features
- Frontend Configuration
- Workspace Features
- Frontend Utilities
- Shared Components
- Modules Features
- Frontend Configuration
- Shared Components
- Frontend Roadmap
- Maintenance Features
- Application Routes
- Maintenance Features
- Modules Features
- Frontend Roadmap
- Application Routes
- Workspace Features
- Inventory Features
- Modules Features
- Shared Components
- Workspace Features
- Workspace Features
- Frontend Utilities
- Goods Receipts Features
- Purchase Orders Features
- Modules Features
- Shared Components
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Distributions Features
- Modules Features
- Frontend Roadmap
- Companies Features
- Modules Features
- Workspace Features
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Distributions Features
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Modules Features
- Frontend Configuration
- Application Routes
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Maintenance Features
- Users Features
- Users Features
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Roadmap
- Frontend Configuration
- Frontend Configuration
- Public Assets
- Public Assets
- Public Assets
- Public Assets
- Public Assets
- Public Assets

## God Nodes (most connected - your core abstractions)
1. `Inventaris route referensi` - 125 edges
2. `Button()` - 75 edges
3. `react` - 73 edges
4. `api()` - 60 edges
5. `useSession()` - 59 edges
6. `Icon()` - 57 edges
7. `Modal()` - 57 edges
8. `useApiData()` - 50 edges
9. `ModuleView()` - 41 edges
10. `ApiModuleView()` - 40 edges

## Surprising Connections (you probably didn't know these)
- `require()` --indirect_call--> `formatQuantity()`  [INFERRED]
  features/distributions/tests/distribution-letter.test.mjs → lib/quantity.ts
- `ProfilePage()` --indirect_call--> `roleLabel()`  [INFERRED]
  app/(cms)/profile/page.tsx → features/users/utils/role-label.ts
- `markRead()` --calls--> `api()`  [EXTRACTED]
  components/layouts/NotificationMenu.tsx → lib/api.ts
- `activateCompany()` --calls--> `api()`  [EXTRACTED]
  features/companies/hooks/useCompanies.tsx → lib/api.ts
- `deleteCompany()` --calls--> `api()`  [EXTRACTED]
  features/companies/hooks/useCompanies.tsx → lib/api.ts

## Import Cycles
- None detected.

## Communities (105 total, 27 thin omitted)

### Community 0 - "Modules Features"
Cohesion: 0.06
Nodes (51): ExportButton(), ExportDialog(), Props, usePagination(), Pagination(), Props, item, deleteItem() (+43 more)

### Community 1 - "Purchase Orders Features"
Cohesion: 0.06
Nodes (43): CompanyPoNumberHint(), Company, canCreateStockItem(), decidePurchaseOrder(), OrderForm(), changeLines(), closeWithInput(), resetInput() (+35 more)

### Community 2 - "Application Routes"
Cohesion: 0.08
Nodes (30): Page(), Page(), Page(), Page(), Page(), Page(), Page(), Page() (+22 more)

### Community 3 - "Users Features"
Cohesion: 0.10
Nodes (26): Page(), Page(), AccessChoices(), AccessForm(), Choice, MaintenanceScopeEditor(), Scope, ScopeForm() (+18 more)

### Community 4 - "Modules Features"
Cohesion: 0.05
Nodes (33): OptionSource, active, activeField, apiModules, assetUnits, cancellationPending(), categories, code (+25 more)

### Community 5 - "Frontend Configuration"
Cohesion: 0.07
Nodes (38): eslintConfig, dependencies, @flaticon/flaticon-uicons@^3.3.1, next@16.4.6, react@19.3.0, react-dom@19.3.0, devDependencies, babel-plugin-react-compiler@1.0.0 (+30 more)

### Community 6 - "Items Features"
Cohesion: 0.09
Nodes (25): DashboardPage(), actionLabels, Activity, activityTime(), DashboardView(), LowStock, Overview, sourceLabels (+17 more)

### Community 7 - "Maintenance Features"
Cohesion: 0.13
Nodes (23): Page(), AssetMetadataEditor(), AssetRegistration(), assetTypes, Candidate, EditableAsset, RegistrationForm(), MaintenanceCompany (+15 more)

### Community 8 - "Maintenance Features"
Cohesion: 0.14
Nodes (21): Page(), countEntries(), countLabel(), Counts, dashboardQuery(), day(), defaultCompany(), GaDashboardData (+13 more)

### Community 9 - "Maintenance Features"
Cohesion: 0.14
Nodes (23): Account, canCommitPreview(), canContinueVehicleProfile(), Candidate, importBody(), OpeningFields, openingPayload(), openingTypes (+15 more)

### Community 10 - "Companies Features"
Cohesion: 0.14
Nodes (17): browserProfiles(), CompaniesContext, CompaniesContextValue, CompaniesProvider(), activateCompany(), deleteCompany(), importBrowserCompanies(), refresh() (+9 more)

### Community 11 - "Frontend Utilities"
Cohesion: 0.11
Nodes (8): exports, require(), source, mockProxy(), render(), expand(), scope, typescript

### Community 12 - "Application Routes"
Cohesion: 0.13
Nodes (9): metadata, RootLayout(), Page(), AvailabilityGuard(), Maintenance(), check(), schedule(), brand (+1 more)

### Community 13 - "Purchase Orders Features"
Cohesion: 0.12
Nodes (17): TopNav(), logout(), Check, save(), save(), submit(), PoInvoiceDocument(), upload() (+9 more)

### Community 14 - "Maintenance Features"
Cohesion: 0.16
Nodes (15): Page(), ProfilePage(), useSession(), fields, MaintenanceVehicles(), meterLabel(), meterModes, RegisteredVehicleProfile() (+7 more)

### Community 15 - "Frontend Configuration"
Cohesion: 0.09
Nodes (22): Administration, Application Switcher, Availability Guard, Data browser dari versi sebelumnya, Distribution, Documents, Finance, HttpOnly (+14 more)

### Community 16 - "Workspace Features"
Cohesion: 0.17
Nodes (14): WorkspaceDate(), WorkspacePage(), visibleNavigation(), activeApp(), AppEntry, modules, AppHome(), Apps() (+6 more)

### Community 17 - "Frontend Utilities"
Cohesion: 0.20
Nodes (13): DistributionTransactionNumberDialog(), submit(), TransactionNumberField(), GoodsReceiptCorrectionModal(), reset(), submit(), Input, Line (+5 more)

### Community 18 - "Shared Components"
Cohesion: 0.25
Nodes (12): CompaniesPage(), Icon(), icons, Modal(), PrintPreview(), useCompanies(), CompaniesView(), CompanyForm() (+4 more)

### Community 19 - "Modules Features"
Cohesion: 0.23
Nodes (15): Badge(), DistributionLetter(), assetHolderSummary(), datePart(), get(), records(), Cell(), Details() (+7 more)

### Community 20 - "Frontend Configuration"
Cohesion: 0.10
Nodes (19): compilerOptions, allowImportingTsExtensions, allowJs, esModuleInterop, incremental, isolatedModules, jsx, lib (+11 more)

### Community 21 - "Shared Components"
Cohesion: 0.18
Nodes (14): Inbox, Notice, noticeDate, NotificationMenu(), markRead(), refreshWhenVisible(), workspaceHome(), exportCsv() (+6 more)

### Community 22 - "Frontend Roadmap"
Cohesion: 0.11
Nodes (19): Daftar file implementasi FE-00/FE-01, FE-00 — Integration Audit (selesai), FE-01 — Application Foundation & GA Dashboard (selesai implementasi), FE-02 Assets, asset-candidates, asset-registrations/from-grn, vehicle-profiles, FE-03 vehicle-profiles/{profile}/meter-readings; operational-control/compliance; operational-calendars, FE-04 service-schedules; vehicle-profiles/{profile}/maintenance-plans; service-submissions, FE-05 document-monitoring; document-requirements; document-versions/{version}/file, FE-06 requests; work-orders; my-work-orders (+11 more)

### Community 23 - "Maintenance Features"
Cohesion: 0.22
Nodes (14): meterLabels, meterTimestamp(), MeterType, supportedMeters(), validMeterValue(), formatTime(), MeterDetail(), MeterEvent (+6 more)

### Community 24 - "Application Routes"
Cohesion: 0.18
Nodes (15): Context, DELETE, forward(), GET, json(), LoginData, PATCH, POST (+7 more)

### Community 25 - "Maintenance Features"
Cohesion: 0.21
Nodes (13): Button(), interval(), label(), labels, Pager(), Plan, PlanDetail(), PlanEditor() (+5 more)

### Community 26 - "Modules Features"
Cohesion: 0.14
Nodes (10): ButtonVariant, ApiModule, Column, Field, FormValue, FormValues, Operation, Option (+2 more)

### Community 27 - "Frontend Roadmap"
Cohesion: 0.22
Nodes (17): api/v1/maintenance/document-checks/{check}, api/v1/maintenance/document-checks/{check}/approve, api/v1/maintenance/document-checks/{check}/reject, api/v1/maintenance/document-requirements/{requirement}, api/v1/maintenance/document-requirements/{requirement}/checks, api/v1/maintenance/document-requirements/{requirement}/rules, api/v1/maintenance/document-requirements/{requirement}/versions, api/v1/maintenance/document-rules/{rule} (+9 more)

### Community 28 - "Application Routes"
Cohesion: 0.27
Nodes (11): LoginPage(), LoginProps, LoginScreen(), metadata, Brand(), LoginView(), submit(), NavigationItem (+3 more)

### Community 29 - "Workspace Features"
Cohesion: 0.29
Nodes (12): canAccessModule(), WorkspaceApp, dateLabel(), ModuleOverview(), Report, Summary, outstandingOrders(), overviewActions() (+4 more)

### Community 30 - "Inventory Features"
Cohesion: 0.21
Nodes (8): dialogPath, modulePath, nodes(), text(), InventoryItemType, inventoryItemType(), inventoryItemTypes, inventoryListPath()

### Community 31 - "Modules Features"
Cohesion: 0.24
Nodes (14): ApiRecordEditor(), render(), resetDraft(), submit(), updateField(), EMPTY_FIELDS, initialValues(), Input() (+6 more)

### Community 32 - "Shared Components"
Cohesion: 0.23
Nodes (9): DashboardShell(), subscribe(), isMobile(), serverMobile(), Sidebar(), navigationLink(), subscribeMobile(), Session (+1 more)

### Community 33 - "Workspace Features"
Cohesion: 0.21
Nodes (9): navigation, baseUser, home(), hook(), jsx(), load(), sidebarUser, sidebarView() (+1 more)

### Community 34 - "Workspace Features"
Cohesion: 0.19
Nodes (9): admin, app(), compile(), helpers, navigation, nodes(), permissions, render() (+1 more)

### Community 35 - "Frontend Utilities"
Cohesion: 0.29
Nodes (7): DecimalInput(), Props, OperationDialog(), decimalInputText(), DecimalRules, parseDecimalInput(), formatQuantity()

### Community 36 - "Goods Receipts Features"
Cohesion: 0.21
Nodes (3): usableQuantity(), apps, nodes()

### Community 37 - "Purchase Orders Features"
Cohesion: 0.32
Nodes (8): company, canDeletePurchaseOrder(), canEditPurchaseOrder(), editPurchaseOrder(), insertPurchaseOrder(), removePurchaseOrder(), submitPurchaseOrder(), validateDraft()

### Community 38 - "Modules Features"
Cohesion: 0.27
Nodes (9): ItemTypeTabs(), ApiModuleView(), act(), clearFilters(), closeSelection(), importPpn(), operationSaved(), refresh() (+1 more)

### Community 39 - "Shared Components"
Cohesion: 0.24
Nodes (6): Option, Props, SearchableSelect(), choose(), keyDown(), show()

### Community 40 - "Frontend Roadmap"
Cohesion: 0.22
Nodes (9): api/v1/maintenance/companies/{company}/preventive-reminder-configs, api/v1/maintenance/companies/{company}/preventive-reminder-configs/effective, api/v1/maintenance/preventive-reminder-deliveries, api/v1/maintenance/preventive-reminder-deliveries/{delivery}, api/v1/maintenance/preventive-reminder-deliveries/{delivery}/events, api/v1/maintenance/preventive-reminder-signals, api/v1/maintenance/preventive-reminder-signals/{signal}, api/v1/maintenance/preventive-reminder-signals/{signal}/events (+1 more)

### Community 41 - "Frontend Roadmap"
Cohesion: 0.25
Nodes (8): api/v1/maintenance/leases, api/v1/maintenance/leases/due, api/v1/maintenance/leases/{lease}, api/v1/maintenance/leases/{lease}/files, api/v1/maintenance/leases/{lease}/files/{file}/download, api/v1/maintenance/leases/{lease}/terms/{term}/history, api/v1/maintenance/leases/{lease}/terms/{term}/monitor, MaintenanceLeaseController

### Community 42 - "Frontend Roadmap"
Cohesion: 0.25
Nodes (8): api/v1/maintenance/maintenance-plans/{plan}/service-cycles, api/v1/maintenance/maintenance-plans/{plan}/service-records, api/v1/maintenance/maintenance-plans/{plan}/service-submissions, api/v1/maintenance/service-submissions, api/v1/maintenance/service-submissions/{submission}, api/v1/maintenance/service-submissions/{submission}/approve, api/v1/maintenance/service-submissions/{submission}/reject, MaintenanceServiceEvidenceController

### Community 43 - "Distributions Features"
Cohesion: 0.25
Nodes (3): ApiError, nodes(), source

### Community 44 - "Modules Features"
Cohesion: 0.25
Nodes (3): nodes(), screen(), text()

### Community 45 - "Frontend Roadmap"
Cohesion: 0.33
Nodes (6): api/v1/maintenance/facility-checks, api/v1/maintenance/facility-checks/{check}, api/v1/maintenance/facility-checks/{check}/cancel, api/v1/maintenance/facility-checks/{check}/complete, api/v1/maintenance/facility-checks/{check}/followup, MaintenanceFacilityCheckController

### Community 46 - "Companies Features"
Cohesion: 0.40
Nodes (4): { CompanyPoNumberHint }, compile(), form(), nodes()

### Community 47 - "Modules Features"
Cohesion: 0.33
Nodes (3): nodes(), options, source

### Community 49 - "Frontend Roadmap"
Cohesion: 0.40
Nodes (5): api/v1/maintenance/ga-dashboard, api/v1/maintenance/ga-dashboard/export, api/v1/maintenance/ga-reports/audit, api/v1/maintenance/ga-reports/audit/export, MaintenanceGaReportingController

### Community 50 - "Frontend Roadmap"
Cohesion: 0.40
Nodes (5): api/v1/maintenance/my-vehicle-loans, api/v1/maintenance/vehicle-loans, api/v1/maintenance/vehicle-loans/{loan}, api/v1/maintenance/vehicle-loans/vehicles, MaintenanceVehicleLoanController

### Community 51 - "Frontend Roadmap"
Cohesion: 0.40
Nodes (5): api/v1/maintenance/vehicle-exemptions, api/v1/maintenance/vehicle-exemptions/{exemption}, api/v1/maintenance/vehicle-exemptions/{exemption}/approve, api/v1/maintenance/vehicle-exemptions/{exemption}/reject, MaintenanceVehicleExemptionController

### Community 52 - "Frontend Roadmap"
Cohesion: 0.40
Nodes (5): api/v1/maintenance/vehicle-profiles/{profile}/meter-readings, api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/latest, api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}, api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}/corrections, MaintenanceMeterReadingController

### Community 53 - "Frontend Roadmap"
Cohesion: 0.40
Nodes (5): api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/issue, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/return, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/transactions, MaintenanceWorkOrderPartController

### Community 54 - "Distributions Features"
Cohesion: 0.40
Nodes (3): nodes(), source, text()

### Community 55 - "Frontend Roadmap"
Cohesion: 0.50
Nodes (4): api/v1/maintenance/asset-disposals, api/v1/maintenance/asset-disposals/{disposal}, api/v1/maintenance/asset-disposals/{disposal}/{operation}, MaintenanceAssetDisposalController

### Community 56 - "Frontend Roadmap"
Cohesion: 0.50
Nodes (4): api/v1/maintenance/document-versions/{version}/file, api/v1/maintenance/document-versions/{version}/file/download, api/v1/maintenance/document-versions/{version}/file/events, MaintenanceDocumentFileController

### Community 57 - "Frontend Roadmap"
Cohesion: 0.50
Nodes (4): api/v1/maintenance/notifications, api/v1/maintenance/notifications/{notification}/read, api/v1/maintenance/notifications/read-all, MaintenanceNotificationController

### Community 58 - "Frontend Roadmap"
Cohesion: 0.50
Nodes (4): api/v1/maintenance/vehicle-loans/{loan}/approve, api/v1/maintenance/vehicle-loans/{loan}/cancel, api/v1/maintenance/vehicle-loans/{loan}/reject, MaintenanceVehicleLoanDecisionController

### Community 60 - "Frontend Configuration"
Cohesion: 0.67
Nodes (3): Installed Next.js Documentation, Next.js Agent Rules, This is NOT the Next.js you know

### Community 62 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/asset-candidates, api/v1/maintenance/asset-registrations/from-grn, MaintenanceAssetRegistrationController

### Community 63 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/assets, api/v1/maintenance/assets/{asset}, MaintenanceAssetController

### Community 64 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/atk/low-stock, api/v1/maintenance/atk/procurement-proposals, MaintenanceAtkProcurementController

### Community 65 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/atk/movements, api/v1/maintenance/atk/summary, MaintenanceAtkReportController

### Community 66 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/maintenance-plans/{plan}/versions, api/v1/maintenance/vehicle-profiles/{profile}/maintenance-plans, MaintenancePlanController

### Community 67 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/my-work-orders, api/v1/maintenance/my-work-orders/{maintenanceWorkOrder}, MaintenanceAssignedWorkOrderController

### Community 68 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/national-holiday-sets, api/v1/maintenance/national-holiday-sets/{holidaySet}, MaintenanceNationalHolidayController

### Community 69 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/operational-calendars, api/v1/maintenance/operational-calendars/{calendar}/versions, MaintenanceOperationalCalendarController

### Community 70 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/requests, api/v1/maintenance/requests/{maintenanceRequest}, MaintenanceRequestController

### Community 71 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/requests/{maintenanceRequest}/approve, api/v1/maintenance/requests/{maintenanceRequest}/reject, MaintenanceRequestDecisionController

### Community 72 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/requests/{maintenanceRequest}/history, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/history, MaintenanceActivityHistoryController

### Community 73 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/vehicle-loans/{loan}/handover, api/v1/maintenance/vehicle-loans/{loan}/return, MaintenanceVehicleLoanCustodyController

### Community 74 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/vehicle-profiles, api/v1/maintenance/vehicle-profiles/{profile}, MaintenanceVehicleProfileController

### Community 75 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/vehicle-profiles/{profile}/operational-enrollments, api/v1/maintenance/vehicle-profiles/{profile}/pic-assignments, MaintenanceVehicleOperationalHistoryController

### Community 76 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/work-orders, api/v1/maintenance/work-orders/{maintenanceWorkOrder}, MaintenanceWorkOrderController

### Community 77 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/work-orders/{maintenanceWorkOrder}/assign, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/reassign, MaintenanceWorkOrderAssignmentController

### Community 78 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/work-orders/{maintenanceWorkOrder}/close, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/return-for-rework, MaintenanceWorkOrderVerificationController

### Community 79 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/work-orders/{maintenanceWorkOrder}/complete, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/start, MaintenanceWorkOrderExecutionController

### Community 80 - "Frontend Roadmap"
Cohesion: 0.67
Nodes (3): api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence, api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence/{evidence}/download, MaintenanceWorkOrderEvidenceController

## Knowledge Gaps
- **55 isolated node(s):** `Next.js Agent Rules`, `Installed Next.js Documentation`, `Next.js`, `Laravel`, `Inventory` (+50 more)
  These have ≤1 connection - possible missing edges or undocumented components. (Counts symbols only; 375 node(s) total have ≤1 connection when file, concept and rationale nodes are included.)
- **27 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `react` connect `Application Routes` to `Modules Features`, `Purchase Orders Features`, `Users Features`, `Frontend Configuration`, `Items Features`, `Maintenance Features`, `Maintenance Features`, `Maintenance Features`, `Companies Features`, `Frontend Utilities`, `Application Routes`, `Purchase Orders Features`, `Maintenance Features`, `Workspace Features`, `Frontend Utilities`, `Shared Components`, `Modules Features`, `Shared Components`, `Maintenance Features`, `Application Routes`, `Maintenance Features`, `Application Routes`, `Workspace Features`, `Modules Features`, `Shared Components`, `Frontend Utilities`, `Shared Components`, `Companies Features`?**
  _High betweenness centrality (0.141) - this node is a cross-community bridge._
- **What connects `Next.js Agent Rules`, `Installed Next.js Documentation`, `Next.js` to the rest of the system?**
  _55 weakly-connected nodes found - possible documentation gaps or missing edges._
- **Should `Modules Features` be split into smaller, more focused modules?**
  _Cohesion score 0.05802469135802469 - nodes in this community are weakly interconnected._
- **Why does `Icon()` connect `Shared Components` to `Modules Features`, `Purchase Orders Features`, `Users Features`, `Items Features`, `Maintenance Features`, `Maintenance Features`, `Application Routes`, `Purchase Orders Features`, `Maintenance Features`, `Workspace Features`, `Modules Features`, `Shared Components`, `Application Routes`, `Workspace Features`, `Modules Features`, `Shared Components`, `Modules Features`, `Shared Components`?**
  _High betweenness centrality (0.050) - this node is a cross-community bridge._
- **Should `Purchase Orders Features` be split into smaller, more focused modules?**
  _Cohesion score 0.06009615384615385 - nodes in this community are weakly interconnected._
- **Why does `next` connect `Application Routes` to `Modules Features`, `Purchase Orders Features`, `Users Features`, `Frontend Configuration`, `Items Features`, `Purchase Orders Features`, `Workspace Features`, `Shared Components`, `Modules Features`, `Shared Components`, `Application Routes`, `Application Routes`, `Workspace Features`, `Shared Components`?**
  _High betweenness centrality (0.043) - this node is a cross-community bridge._
- **Should `Application Routes` be split into smaller, more focused modules?**
  _Cohesion score 0.07656341320864991 - nodes in this community are weakly interconnected._

Semantic token usage is unavailable from the Codex agent tool; zeros are unreported values.
