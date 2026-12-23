# Maintenance Frontend Roadmap

Baseline frontend: `cef2dcb` pada `main`. FE-00 dan FE-01 menjadi batas implementasi batch ini. Backend main adalah sumber kontrak; dokumen RPD/master TODO/rundown memuat keputusan historis dan gate sign-off yang tidak digantikan frontend.

## FE-00 — Integration Audit (selesai)

Sumber dicocokkan: frontend/AGENTS.md, backend/AGENTS.md, backend/docs/MAINTENANCE_API_CONTRACT.md, maintenance-routes.json, planning/MAINTENANCE_BACKEND_MASTER_TODO.md, MAINTENANCE_EXECUTION_RUNDOWN.md, RPD_Maintenance_GA_v1.0.md; routes/api/v1.php, MaintenanceGaReportingController, BuildMaintenanceGaDashboard, ResolveMaintenanceCompanyScope, OperationalCalendarInput, ChangeMaintenanceCompanyScope, MaintenanceAssetPolicy, migration permission GA, ApplicationCatalog, dan feature tests terkait.

Kontrak tertulis berbaseline6e04fad dan inventaris150route merupakan referensi historis. Audit main menemukan dashboard/export tersedia tetapi lookup PT Maintenance belum tersedia. Lookup Inventory/master PT memerlukan permission lain dan tidak mengikuti ledger Maintenance. Ditambahkan GET read-only khusus, tanpa mengubah resolver, status, mutation, schema, grant role, atau aturan bisnis.

## FE-01 — Application Foundation & GA Dashboard (selesai implementasi)

| Fitur | Endpoint Laravel | Permission dan scope | Dependensi / status |
|---|---|---|---|
| Katalog Maintenance & GA | GET /api/v1/erp/apps | maintenance.ga-dashboard.view; hanya halaman yang tersedia | config/erp.php + katalog/navigation FE; selesai |
| Dashboard GA | GET /api/v1/maintenance/ga-dashboard | maintenance.ga-dashboard.view; actor aktif, role web, scope PT eksplisit | Controller/query existing; selesai |
| Lookup PT | GET /api/v1/maintenance/ga-dashboard/companies | Permission dashboard, role web, ResolveMaintenanceCompanyScope; super_admin tidak bypass | Tambahan read-only minimal; selesai |
| CSV | GET /api/v1/maintenance/ga-dashboard/export | Dashboard view + maintenance.ga-reports.export + scope PT | Allowlist GET binary BFF spesifik; selesai |

Route FE `/maintenance-dashboard`; `/apps/maintenance` tetap berfungsi melalui fallback AppHome. Ikon settings existing, application key maintenance. Tidak ada route transaksi dummy. Direct URL ditolak DashboardShell dan guard komponen sebelum lookup. Backend tetap otoritas akhir.

Lookup tidak menerima query/body; response `{data:[{id,name}]}` hanya identitas PT yang lolos ledger, private/no-store. Daftar lookup kecil tidak dipaginasi; ini bukan fetch-all tabel transaksi. Resolver existing memvalidasi setiap kandidat; biaya lookup bergantung jumlah PT yang pernah di-scope ke akun. Tidak memakai CompaniesProvider atau menambah companies.view/inventory.view. Request dashboard dibatalkan ketika PT/filter berubah, data lama tidak dirender saat loading/error/mismatchPT. Scope dicabut/403 tidak diperlakukan sebagai nol; akun tanpa scope mendapatkan pesan tersendiri dan tombol muat ulang. Default PT hanya dari daftar sah (default_company_id bila masih sah, selainnya PT pertama), tidak mengasumsikan GA atau semua PT.

Query dashboard: company_id wajib; date_from,date_to,km_date dikirim eksplisit. Default periode bulan saat ini WIB; km_date hari ini WIB. Periode maksimal366hari, minimum1970, km_date tidak masa depan. Backend tetap memvalidasi. Tidak ada polling atau agregasi bisnis ulang di FE.

| Indikator response | Basis yang ditampilkan |
|---|---|
| assets.total/active/active_by_type | Current snapshot register aset |
| km_compliance.statuses/evaluated_obligations/on_time_percent | Tanggal kewajiban KM terpilih; persentase null ditampilkan tidak tersedia, bukan0% |
| service.plan_statuses/assets_due_or_overdue | Snapshot rencana aktif; jumlah aset tidak dihitung ulang dari jumlah rencana |
| documents.validity_statuses/check_statuses | Snapshot masa berlaku dan pemeriksaan terpisah |
| requests.statuses | Snapshot PT hasil review terverifikasi |
| work_orders.statuses/open | Snapshot; open mengikuti backend termasuk completed yang belum closed |
| vehicle_loans.statuses | Snapshot ledger pinjam |
| disposals.statuses | Snapshot dengan scope pemilik dan lokasi terpenuhi |
| atk.total_skus/low_stock_skus | Snapshot batas minimum backend, tanpa penjumlahan kuantitas beda satuan |
| facility.scheduled/completed/cancelled/overdue | scheduled_on dalam periode |
| leases.terms_in_period/due_today/date_passed/checked_in_period | due_date dalam periode; checked memakai event periode; tanggal terlewati bukan bukti belum lunas |

Map status kosong dari PHP dapat berupa `[]`; FE menangani array kosong maupun object counts. Semua nilai kartu berasal dari response backend, bukan total halaman/persentase buatan. Tidak ada link drilldown sebelum route transaksinya tersedia.

BFF menggunakan sesi HttpOnly existing; token tidak berada di localStorage. Ekspor memakai operationalFetch agar system maintenance/automatic recovery tetap aktif, query diteruskan, response CSV harus attachment+text/csv, private/no-store dan nosniff. Path binary lain tidak dibuka. Semua multipart Maintenance tetap ditolak415 pada FE-01; JSON mutasi tetap memakai origin validation existing.

## Urutan lanjutan (belum diimplementasikan; jangan membuka menu)

Scope tidak seragam antar API lama dan baru. Contoh Assets masih memakai policy view+view-all-companies; jangan mengganti gate tersebut dengan scope dashboard atau menganggapnya sebaliknya. Audit policy/FormRequest/Action/Query setiap fase sebelum membuat UI. Permission berikut merupakan petunjuk source, bukan grant otomatis.

| Tahap | Fitur / endpoint existing representatif (prefix /api/v1/maintenance) | Izin/gate sumber dan scope | Dependensi / status |
|---|---|---|---|
| FE-02 | Assets, asset-candidates, asset-registrations/from-grn, vehicle-profiles | maintenance.assets.view + view-all-companies untuk master; registrasi memakai gate terpisah; owner/lokasi baca-only sesuai sumber | FE-01; audit registrasi dan numbering; belum |
| FE-03 | vehicle-profiles/{profile}/meter-readings; operational-control/compliance; operational-calendars | Permission meter/kendaraan/compliance/kalender existing; jangan infer dari role; ledger PT pada control | FE-02; timezone, kalender, idempotensi; belum |
| FE-04 | service-schedules; vehicle-profiles/{profile}/maintenance-plans; service-submissions | Policy plans/evidence/reminder existing; scope owner dan aktor independen | FE-02/03; interval KM/jam/hari, approval existing; belum |
| FE-05 | document-monitoring; document-requirements; document-versions/{version}/file | Permission workflow/files; akses dokumen dan aset sesuai controller/action | FE-02/04; BFF multipart/binary scoped; belum |
| FE-06 | requests; work-orders; my-work-orders | Permission request/WO/assigned, creator/reviewer/assignee independen dan PT | FE-02; expected_sequence_no+idempotency; belum |
| FE-07 | vehicle-loans; my-vehicle-loans; asset-disposals | Permission pinjam/disposal; lokasi dan pemilik serta larangan self-approval | FE-02/06; availability dan ledger; belum |
| FE-08 | atk/summary; atk/low-stock; atk/counts; atk/procurement-proposals | Gate ATK dan inventory transaction existing, scope PT | FE-01; tidak menulis saldo langsung; belum |
| FE-09 | facility-checks; leases; leases/due | maintenance.facility-checks.* dan maintenance.leases.* sesuai aksi; assigned/role web/PT | FE-02/06; checklist, termin monitoring non-Finance; belum |
| FE-10 | ga-reports/audit; notifications; preventive-reminder-signals | maintenance.ga-reports.view/export dan gate notifikasi/reminder; scope masing-masing | FE-01 dan modul terkait; pagination, policy history; belum |
| FE-11 | UAT, akses lintas role/PT, file security, concurrency UI, dokumentasi | Semua permission aktual tanpa grant baru | Fase transaksi selesai dan sign-off operasional; belum |

Inventaris di bawah berasal dari JSON baseline dan literal permission di controller/policy terkait. Gate dinamis/assignment/ledger tetap wajib diperiksa pada source. Tidak berarti frontend tahap ini mengaktifkan endpoint tersebut.

## Inventaris route referensi

| Method | Path | Controller/action |
|---|---|---|
| GET|HEAD | `api/v1/maintenance/asset-candidates` | `MaintenanceAssetRegistrationController@candidates` |
| GET|HEAD | `api/v1/maintenance/asset-disposals` | `MaintenanceAssetDisposalController@index` |
| POST | `api/v1/maintenance/asset-disposals` | `MaintenanceAssetDisposalController@store` |
| GET|HEAD | `api/v1/maintenance/asset-disposals/{disposal}` | `MaintenanceAssetDisposalController@show` |
| POST | `api/v1/maintenance/asset-disposals/{disposal}/{operation}` | `MaintenanceAssetDisposalController@transition` |
| POST | `api/v1/maintenance/asset-registrations/from-grn` | `MaintenanceAssetRegistrationController@store` |
| GET|HEAD | `api/v1/maintenance/assets` | `MaintenanceAssetController@index` |
| GET|HEAD | `api/v1/maintenance/assets/{asset}` | `MaintenanceAssetController@show` |
| PATCH | `api/v1/maintenance/assets/{asset}` | `MaintenanceAssetController@update` |
| POST | `api/v1/maintenance/atk/counts` | `MaintenanceAtkCountController@store` |
| GET|HEAD | `api/v1/maintenance/atk/counts` | `MaintenanceAtkCountController@index` |
| GET|HEAD | `api/v1/maintenance/atk/low-stock` | `MaintenanceAtkProcurementController@lowStock` |
| GET|HEAD | `api/v1/maintenance/atk/movements` | `MaintenanceAtkReportController@movements` |
| POST | `api/v1/maintenance/atk/procurement-proposals` | `MaintenanceAtkProcurementController@store` |
| GET|HEAD | `api/v1/maintenance/atk/procurement-proposals` | `MaintenanceAtkProcurementController@index` |
| GET|HEAD | `api/v1/maintenance/atk/summary` | `MaintenanceAtkReportController@summary` |
| GET|HEAD | `api/v1/maintenance/companies/{company}/preventive-reminder-configs` | `MaintenancePreventiveReminderController@configs` |
| POST | `api/v1/maintenance/companies/{company}/preventive-reminder-configs` | `MaintenancePreventiveReminderController@publish` |
| GET|HEAD | `api/v1/maintenance/companies/{company}/preventive-reminder-configs/effective` | `MaintenancePreventiveReminderController@effective` |
| GET|HEAD | `api/v1/maintenance/document-checks/{check}` | `MaintenanceDocumentWorkflowController@check` |
| POST | `api/v1/maintenance/document-checks/{check}/approve` | `MaintenanceDocumentWorkflowController@approveCheck` |
| POST | `api/v1/maintenance/document-checks/{check}/reject` | `MaintenanceDocumentWorkflowController@rejectCheck` |
| GET|HEAD | `api/v1/maintenance/document-monitoring` | `MaintenanceDocumentMonitoringController` |
| GET|HEAD | `api/v1/maintenance/document-requirements/{requirement}` | `MaintenanceDocumentWorkflowController@requirement` |
| GET|HEAD | `api/v1/maintenance/document-requirements/{requirement}/checks` | `MaintenanceDocumentWorkflowController@checks` |
| POST | `api/v1/maintenance/document-requirements/{requirement}/checks` | `MaintenanceDocumentWorkflowController@submitCheck` |
| GET|HEAD | `api/v1/maintenance/document-requirements/{requirement}/rules` | `MaintenanceDocumentWorkflowController@rules` |
| GET|HEAD | `api/v1/maintenance/document-requirements/{requirement}/versions` | `MaintenanceDocumentWorkflowController@versions` |
| POST | `api/v1/maintenance/document-requirements/{requirement}/versions` | `MaintenanceDocumentWorkflowController@submitVersion` |
| GET|HEAD | `api/v1/maintenance/document-rules/{rule}` | `MaintenanceDocumentWorkflowController@rule` |
| POST | `api/v1/maintenance/document-rules/{rule}/approve` | `MaintenanceDocumentWorkflowController@approveRule` |
| POST | `api/v1/maintenance/document-rules/{rule}/reject` | `MaintenanceDocumentWorkflowController@rejectRule` |
| GET|HEAD | `api/v1/maintenance/document-versions/{version}` | `MaintenanceDocumentWorkflowController@version` |
| POST | `api/v1/maintenance/document-versions/{version}/approve` | `MaintenanceDocumentWorkflowController@approveVersion` |
| POST | `api/v1/maintenance/document-versions/{version}/file` | `MaintenanceDocumentFileController@store` |
| GET|HEAD | `api/v1/maintenance/document-versions/{version}/file/download` | `MaintenanceDocumentFileController@download` |
| GET|HEAD | `api/v1/maintenance/document-versions/{version}/file/events` | `MaintenanceDocumentFileController@events` |
| POST | `api/v1/maintenance/document-versions/{version}/reject` | `MaintenanceDocumentWorkflowController@rejectVersion` |
| GET|HEAD | `api/v1/maintenance/facility-checks` | `MaintenanceFacilityCheckController@index` |
| POST | `api/v1/maintenance/facility-checks` | `MaintenanceFacilityCheckController@store` |
| GET|HEAD | `api/v1/maintenance/facility-checks/{check}` | `MaintenanceFacilityCheckController@show` |
| POST | `api/v1/maintenance/facility-checks/{check}/cancel` | `MaintenanceFacilityCheckController@cancel` |
| POST | `api/v1/maintenance/facility-checks/{check}/complete` | `MaintenanceFacilityCheckController@complete` |
| POST | `api/v1/maintenance/facility-checks/{check}/followup` | `MaintenanceFacilityCheckController@followup` |
| GET|HEAD | `api/v1/maintenance/ga-dashboard` | `MaintenanceGaReportingController@dashboard` |
| GET|HEAD | `api/v1/maintenance/ga-dashboard/export` | `MaintenanceGaReportingController@dashboardExport` |
| GET|HEAD | `api/v1/maintenance/ga-reports/audit` | `MaintenanceGaReportingController@audit` |
| GET|HEAD | `api/v1/maintenance/ga-reports/audit/export` | `MaintenanceGaReportingController@auditExport` |
| PATCH | `api/v1/maintenance/item-classifications/{item}` | `MaintenanceItemClassificationController` |
| GET|HEAD | `api/v1/maintenance/leases` | `MaintenanceLeaseController@index` |
| POST | `api/v1/maintenance/leases` | `MaintenanceLeaseController@store` |
| GET|HEAD | `api/v1/maintenance/leases/due` | `MaintenanceLeaseController@due` |
| GET|HEAD | `api/v1/maintenance/leases/{lease}` | `MaintenanceLeaseController@show` |
| POST | `api/v1/maintenance/leases/{lease}/files` | `MaintenanceLeaseController@upload` |
| GET|HEAD | `api/v1/maintenance/leases/{lease}/files/{file}/download` | `MaintenanceLeaseController@download` |
| GET|HEAD | `api/v1/maintenance/leases/{lease}/terms/{term}/history` | `MaintenanceLeaseController@history` |
| POST | `api/v1/maintenance/leases/{lease}/terms/{term}/monitor` | `MaintenanceLeaseController@monitor` |
| GET|HEAD | `api/v1/maintenance/maintenance-plans/{plan}/service-cycles` | `MaintenanceServiceEvidenceController@cycles` |
| GET|HEAD | `api/v1/maintenance/maintenance-plans/{plan}/service-records` | `MaintenanceServiceEvidenceController@records` |
| GET|HEAD | `api/v1/maintenance/maintenance-plans/{plan}/service-submissions` | `MaintenanceServiceEvidenceController@forPlan` |
| POST | `api/v1/maintenance/maintenance-plans/{plan}/service-submissions` | `MaintenanceServiceEvidenceController@store` |
| GET|HEAD | `api/v1/maintenance/maintenance-plans/{plan}/versions` | `MaintenancePlanController@versions` |
| POST | `api/v1/maintenance/maintenance-plans/{plan}/versions` | `MaintenancePlanController@publish` |
| GET|HEAD | `api/v1/maintenance/my-vehicle-loans` | `MaintenanceVehicleLoanController@mine` |
| GET|HEAD | `api/v1/maintenance/my-work-orders` | `MaintenanceAssignedWorkOrderController@index` |
| GET|HEAD | `api/v1/maintenance/my-work-orders/{maintenanceWorkOrder}` | `MaintenanceAssignedWorkOrderController@show` |
| GET|HEAD | `api/v1/maintenance/national-holiday-sets` | `MaintenanceNationalHolidayController@index` |
| POST | `api/v1/maintenance/national-holiday-sets` | `MaintenanceNationalHolidayController@store` |
| GET|HEAD | `api/v1/maintenance/national-holiday-sets/{holidaySet}` | `MaintenanceNationalHolidayController@show` |
| GET|HEAD | `api/v1/maintenance/notifications` | `MaintenanceNotificationController@index` |
| PATCH | `api/v1/maintenance/notifications/read-all` | `MaintenanceNotificationController@markAllRead` |
| PATCH | `api/v1/maintenance/notifications/{notification}/read` | `MaintenanceNotificationController@markRead` |
| GET|HEAD | `api/v1/maintenance/operational-calendars` | `MaintenanceOperationalCalendarController@index` |
| POST | `api/v1/maintenance/operational-calendars` | `MaintenanceOperationalCalendarController@store` |
| GET|HEAD | `api/v1/maintenance/operational-calendars/{calendar}/versions` | `MaintenanceOperationalCalendarController@versions` |
| POST | `api/v1/maintenance/operational-calendars/{calendar}/versions` | `MaintenanceOperationalCalendarController@publish` |
| GET|HEAD | `api/v1/maintenance/operational-control` | `MaintenanceOperationalControlController` |
| GET|HEAD | `api/v1/maintenance/operational-control/compliance` | `MaintenanceComplianceController` |
| GET|HEAD | `api/v1/maintenance/preventive-reminder-deliveries` | `MaintenancePreventiveReminderController@deliveries` |
| GET|HEAD | `api/v1/maintenance/preventive-reminder-deliveries/{delivery}` | `MaintenancePreventiveReminderController@delivery` |
| GET|HEAD | `api/v1/maintenance/preventive-reminder-deliveries/{delivery}/events` | `MaintenancePreventiveReminderController@deliveryEvents` |
| GET|HEAD | `api/v1/maintenance/preventive-reminder-signals` | `MaintenancePreventiveReminderController@signals` |
| GET|HEAD | `api/v1/maintenance/preventive-reminder-signals/{signal}` | `MaintenancePreventiveReminderController@signal` |
| GET|HEAD | `api/v1/maintenance/preventive-reminder-signals/{signal}/events` | `MaintenancePreventiveReminderController@signalEvents` |
| GET|HEAD | `api/v1/maintenance/requests` | `MaintenanceRequestController@index` |
| POST | `api/v1/maintenance/requests` | `MaintenanceRequestController@store` |
| GET|HEAD | `api/v1/maintenance/requests/{maintenanceRequest}` | `MaintenanceRequestController@show` |
| POST | `api/v1/maintenance/requests/{maintenanceRequest}/approve` | `MaintenanceRequestDecisionController@approve` |
| POST | `api/v1/maintenance/requests/{maintenanceRequest}/cancel` | `MaintenanceRequestCancellationController` |
| POST | `api/v1/maintenance/requests/{maintenanceRequest}/close-without-wo` | `MaintenanceRequestResolutionController` |
| POST | `api/v1/maintenance/requests/{maintenanceRequest}/convert-to-work-order` | `MaintenanceRequestConversionController` |
| GET|HEAD | `api/v1/maintenance/requests/{maintenanceRequest}/history` | `MaintenanceActivityHistoryController@requestHistory` |
| POST | `api/v1/maintenance/requests/{maintenanceRequest}/reject` | `MaintenanceRequestDecisionController@reject` |
| POST | `api/v1/maintenance/requests/{maintenanceRequest}/review` | `MaintenanceRequestReviewController` |
| GET|HEAD | `api/v1/maintenance/service-schedules` | `MaintenanceServiceScheduleController` |
| GET|HEAD | `api/v1/maintenance/service-submissions` | `MaintenanceServiceEvidenceController@index` |
| GET|HEAD | `api/v1/maintenance/service-submissions/{submission}` | `MaintenanceServiceEvidenceController@show` |
| POST | `api/v1/maintenance/service-submissions/{submission}/approve` | `MaintenanceServiceEvidenceController@approve` |
| POST | `api/v1/maintenance/service-submissions/{submission}/reject` | `MaintenanceServiceEvidenceController@reject` |
| GET|HEAD | `api/v1/maintenance/vehicle-exemptions` | `MaintenanceVehicleExemptionController@index` |
| POST | `api/v1/maintenance/vehicle-exemptions` | `MaintenanceVehicleExemptionController@store` |
| GET|HEAD | `api/v1/maintenance/vehicle-exemptions/{exemption}` | `MaintenanceVehicleExemptionController@show` |
| POST | `api/v1/maintenance/vehicle-exemptions/{exemption}/approve` | `MaintenanceVehicleExemptionController@approve` |
| POST | `api/v1/maintenance/vehicle-exemptions/{exemption}/reject` | `MaintenanceVehicleExemptionController@reject` |
| POST | `api/v1/maintenance/vehicle-loans` | `MaintenanceVehicleLoanController@store` |
| GET|HEAD | `api/v1/maintenance/vehicle-loans` | `MaintenanceVehicleLoanController@index` |
| GET|HEAD | `api/v1/maintenance/vehicle-loans/vehicles` | `MaintenanceVehicleLoanController@vehicles` |
| GET|HEAD | `api/v1/maintenance/vehicle-loans/{loan}` | `MaintenanceVehicleLoanController@show` |
| POST | `api/v1/maintenance/vehicle-loans/{loan}/approve` | `MaintenanceVehicleLoanDecisionController@approve` |
| POST | `api/v1/maintenance/vehicle-loans/{loan}/cancel` | `MaintenanceVehicleLoanDecisionController@cancel` |
| POST | `api/v1/maintenance/vehicle-loans/{loan}/handover` | `MaintenanceVehicleLoanCustodyController@handover` |
| POST | `api/v1/maintenance/vehicle-loans/{loan}/reject` | `MaintenanceVehicleLoanDecisionController@reject` |
| POST | `api/v1/maintenance/vehicle-loans/{loan}/return` | `MaintenanceVehicleLoanCustodyController@receiveReturn` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles` | `MaintenanceVehicleProfileController@index` |
| POST | `api/v1/maintenance/vehicle-profiles` | `MaintenanceVehicleProfileController@store` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}` | `MaintenanceVehicleProfileController@show` |
| PATCH | `api/v1/maintenance/vehicle-profiles/{profile}` | `MaintenanceVehicleProfileController@update` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/document-requirements` | `MaintenanceDocumentWorkflowController@requirements` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/document-rules/{type}` | `MaintenanceDocumentWorkflowController@proposeRule` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/maintenance-plans` | `MaintenancePlanController@index` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/maintenance-plans` | `MaintenancePlanController@store` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/meter-readings` | `MaintenanceMeterReadingController@index` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/meter-readings` | `MaintenanceMeterReadingController@store` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/latest` | `MaintenanceMeterReadingController@latest` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}` | `MaintenanceMeterReadingController@show` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}/corrections` | `MaintenanceMeterReadingController@correct` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/operational-enrollments` | `MaintenanceVehicleOperationalHistoryController@enrollments` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/operational-enrollments` | `MaintenanceVehicleOperationalHistoryController@enroll` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/operational-reminders` | `MaintenanceOperationalReminderController@index` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/operational-reminders` | `MaintenanceOperationalReminderController@store` |
| GET|HEAD | `api/v1/maintenance/vehicle-profiles/{profile}/pic-assignments` | `MaintenanceVehicleOperationalHistoryController@assignments` |
| POST | `api/v1/maintenance/vehicle-profiles/{profile}/pic-assignments` | `MaintenanceVehicleOperationalHistoryController@assign` |
| GET|HEAD | `api/v1/maintenance/work-orders` | `MaintenanceWorkOrderController@index` |
| GET|HEAD | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}` | `MaintenanceWorkOrderController@show` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/assign` | `MaintenanceWorkOrderAssignmentController@assign` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/cancel` | `MaintenanceWorkOrderCancellationController` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/close` | `MaintenanceWorkOrderVerificationController@close` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/complete` | `MaintenanceWorkOrderExecutionController@complete` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence` | `MaintenanceWorkOrderEvidenceController@store` |
| GET|HEAD | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence` | `MaintenanceWorkOrderEvidenceController@index` |
| GET|HEAD | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence/{evidence}/download` | `MaintenanceWorkOrderEvidenceController@download` |
| GET|HEAD | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/history` | `MaintenanceActivityHistoryController@workOrderHistory` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts` | `MaintenanceWorkOrderPartController@store` |
| GET|HEAD | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts` | `MaintenanceWorkOrderPartController@index` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/issue` | `MaintenanceWorkOrderPartController@issue` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/return` | `MaintenanceWorkOrderPartController@returnPart` |
| GET|HEAD | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/parts/{part}/transactions` | `MaintenanceWorkOrderPartController@transactions` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/reassign` | `MaintenanceWorkOrderAssignmentController@reassign` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/return-for-rework` | `MaintenanceWorkOrderVerificationController@returnForRework` |
| POST | `api/v1/maintenance/work-orders/{maintenanceWorkOrder}/start` | `MaintenanceWorkOrderExecutionController@start` |

Tambahan FE-01 main: GET `/api/v1/maintenance/ga-dashboard/companies` -> MaintenanceGaReportingController::companies. Inventaris JSON historical tidak ditulis ulang sebagai baseline baru.

## Kebutuhan file untuk fase selanjutnya (belum dibuka)

- `POST api/v1/maintenance/document-versions/{version}/file` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `GET|HEAD api/v1/maintenance/document-versions/{version}/file/download` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/leases/{lease}/files` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `GET|HEAD api/v1/maintenance/leases/{lease}/files/{file}/download` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/document-rules/{type}` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/maintenance-plans` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/meter-readings` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/meter-readings/{reading}/corrections` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/operational-enrollments` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/operational-reminders` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/vehicle-profiles/{profile}/pic-assignments` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `POST api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.
- `GET|HEAD api/v1/maintenance/work-orders/{maintenanceWorkOrder}/evidence/{evidence}/download` — audit permission, parent ownership, MIME, size, idempotency dan attachment sebelum allowlist spesifik.

Dokumen/lease Maintenance memakai batas10MiB pada endpoint terkait; proxy upload existing hanya6MiB pada path lama dan tidak mendukung path Maintenance. Jangan menaikkan limit global. Validasi kontrak tiap file terlebih dahulu dan pertahankan private/no-store/nosniff serta penanganan413/415/422/403. WO evidence memiliki aturan tersendiri; jangan menyalin aturan lease.

## Gate verifikasi

Backend targeted: ApplicationCatalogApiTest, ApplicationCatalogRbacTest, MaintenanceGaReportingApiTest, MaintenanceCompanyScopeTest; transaksi pada purchasing_test, tanpa reset/migration/productionwrites. Frontend: katalog/permission, directURLguard, mapping seluruh indikator, filter dates/PT, stale response, empty/loading/403/network, BFF CSV exactallowlist, auth/origin/maintenance dan seluruh regression suite sesuai workflow. Jalankan lint, typegen, tsc, build dan browser desktop/mobile. Hasil aktual dilaporkan setelah eksekusi; tidak ada klaim sign-off bisnis/production.

Tidak ada perubahan schema, permission/grant, resolver bisnis, workflow atau mutasi stok. Deploy memerlukan pembaruan backend config+route/controller dan frontend build; bukan migrasi data. Jangan deploy/commit/push sebelum review pengguna.

## Literal permission pada controller (audit referensi, bukan grant)

| Controller | Permission literal dalam source |
|---|---|
| MaintenanceActivityHistoryController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceAssetController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceAssetDisposalController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceAssetRegistrationController | `maintenance.assets.candidates.view`, `maintenance.assets.view-all-companies` |
| MaintenanceAssignedWorkOrderController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceAtkCountController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceAtkProcurementController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceAtkReportController | `maintenance.atk.view`, `maintenance.atk.view-all-companies` |
| MaintenanceComplianceController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceDocumentFileController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceDocumentMonitoringController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceDocumentWorkflowController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceFacilityCheckController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceGaReportingController | `maintenance.ga-dashboard.view`, `maintenance.ga-reports.export`, `maintenance.ga-reports.view` |
| MaintenanceItemClassificationController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceLeaseController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceMeterReadingController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceNationalHolidayController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceNotificationController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceOperationalCalendarController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceOperationalControlController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceOperationalReminderController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenancePlanController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenancePreventiveReminderController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceRequestCancellationController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceRequestController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceRequestConversionController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceRequestDecisionController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceRequestResolutionController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceRequestReviewController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceServiceEvidenceController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceServiceScheduleController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceVehicleExemptionController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceVehicleLoanController | `maintenance.vehicle-loans.create`, `maintenance.vehicle-loans.view`, `maintenance.vehicle-loans.view-own` |
| MaintenanceVehicleLoanCustodyController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceVehicleLoanDecisionController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceVehicleOperationalHistoryController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceVehicleProfileController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderAssignmentController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderCancellationController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderEvidenceController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderExecutionController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderPartController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |
| MaintenanceWorkOrderVerificationController | Gate melalui Policy/FormRequest/Action; lihat source sebelum FE transaksi |

## Hasil pengujian batch FE-00/FE-01

- Backend targeted:27 tests passed,150 assertions pada purchasing_test; tidak ada migration/reset.
- Pint untuk file PHP yang berubah:passed.
- Seluruh frontend regression:182 passed,0 failed,0 skipped.
- ESLint:0error,4warning img existing.
- Next typegen dan TypeScript:passed.
- Production build final setelah revalidasi export403:passed; route maintenance-dashboard tergenerasi, Cache Components/Partial Prefetching tetap aktif.
- Browser akun QA Maintenance-only tanpa companies.view/inventory.view: launcher hanya Maintenance; seluruh indikator terbaca, pergantian PT17ke5menghapus data lama saat loading; CSV terunduh dan isinya mempertahankan company_id.
- Viewport teramati1440/1280/1024/768/390 tanpa horizontal overflow halaman/konten. Navbar sticky, scrollbar konten di bawah header tetap.
- Empty scope,403,API502, tanggal invalid, sesi401, alias/apps/maintenance, penolakan directURL Inventory, guard503 serta automatic recovery terverifikasi.
- Export403 kini memicu reloadlookup/report untuk memeriksa ulang scope; regression test khusus ditambahkan.

Visual memakai fixture read-only memori di luar source aplikasi. Backend authorization dan company isolation diuji terpisah pada database test. Ini bukan UAT data production dan bukan sign-off proses bisnis GA. Tidak melanjutkan FE-02.

## Daftar file implementasi FE-00/FE-01

- backend/config/erp.php
- backend/routes/api/v1.php
- backend/app/Http/Controllers/Api/V1/MaintenanceGaReportingController.php
- backend/tests/Feature/Api/V1/ApplicationCatalogApiTest.php
- backend/tests/Feature/Api/V1/ApplicationCatalogRbacTest.php
- backend/tests/Feature/Api/V1/MaintenanceGaReportingApiTest.php
- frontend/app/(cms)/maintenance-dashboard/page.tsx (baru)
- frontend/features/maintenance/GaDashboard.tsx (baru)
- frontend/features/maintenance/dashboard-data.ts (baru)
- frontend/features/maintenance/maintenance.css (baru)
- frontend/features/maintenance/tests/dashboard.test.mjs (baru)
- frontend/features/dashboard/constants/navigation.ts
- frontend/features/workspace/catalog.ts
- frontend/features/workspace/tests/catalog.test.mjs
- frontend/app/api/[...path]/route.ts
- frontend/lib/tests/maintenance-export-proxy.test.mjs (baru)
- frontend/docs/MAINTENANCE_FRONTEND_ROADMAP.md (baru)
