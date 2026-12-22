import { workspaceToday } from "@/lib/export-period";
import { ITEM_UNITS } from "@/lib/item-units";
import { canCreateStockItem } from "@/features/items/utils/access";
import { formatEffectiveTaxRate } from "@/lib/tax-rate";
import { formatQuantity } from "@/lib/quantity";
import { get, records, type ApiModule, type Column, type Field, type Operation, type OptionSource, type Row } from "../api-types";

const status: Column = { key: "status", label: "Status", format: "status" };
const purchaseOrderStatus: Column = { ...status, statusLabels: { sent: "Dikirim ke supplier", received_by_supplier: "Dikonfirmasi supplier" } };
const orderStatus: Column = { ...status, statusLabels: { confirmed: "Dikonfirmasi supplier", completed: "Barang selesai diterima" } };
const active: Column = { key: "is_active", label: "Status", format: "status" };
const activeField: Field = { key: "is_active", label: "Aktif", type: "boolean" };
const name: Column = { key: "name", label: "Nama" };
const specification: Column = { key: "specification", label: "Spesifikasi" };
const code: Column = { key: "code", label: "Kode" };
const email: Column = { key: "email", label: "Email" };
const notes: Column = { key: "notes", label: "Catatan" };
const nameField: Field = { ...name, required: true };
const codeField: Field = { ...code, required: true, maxLength: 40 };
const emailField: Field = { ...email, type: "email", maxLength: 190 };
const notesField: Field = { ...notes, type: "textarea", maxLength: 5000 };
const lineNotes: Field = { ...notesField, maxLength: 2000 };
const always = () => true;
const draft = (row: Row) => row.status === "draft";
const pending = (row: Row) => row.status === "pending";
const manage = (permission: string) => ({ create: permission, edit: permission, remove: permission });
const cancellationPending = (row: Row) => get(row, "cancellation.status") === "pending";

function options(path: string, idLabel: string, nameLabel = "name"): OptionSource {
  return {
    path,
    options: rows => rows.map(row => ({
      value: String(row.id), label: [get(row, idLabel), get(row, nameLabel)].filter(Boolean).join(" · "),
    })),
  };
}

const departments = options("departments?is_active=1", "code");
const suppliers = options("suppliers?is_active=1", "code");
const items = options("items?is_active=1", "sku");
const categories = options("items/category-options", "code");

const itemField: Field = { key: "item_id", label: "Barang", type: "id", required: true, source: items };
const inventoryCompanies = options("inventory/companies", "name", "");
const assetUnits: Field = {
  key: "asset_ids", label: "Unit aset (khusus Aset Kantor)", type: "multiple", source: {
    path: values => {
      const companyId = values.company_id || values.from_company_id;
      return companyId && values.item_id ? `inventory/asset-options?company_id=${companyId}&item_id=${values.item_id}&status=available` : null;
    },
    options: rows => rows.map(row => ({ value: String(row.id), label: String(row.asset_code) })),
  }
};
const companyItemField: Field = {
  ...itemField, source: {
    path: values => {
      const companyId = values.company_id || values.from_company_id;
      return companyId ? `items?is_active=1&company_id=${companyId}` : null;
    },
    options: rows => rows.filter(row => Number(row.stock_quantity) > 0).map(row => ({ value: String(row.id), label: `${row.sku} · ${row.name}${row.specification ? " · " + row.specification : ""} · tersedia ${formatQuantity(row.stock_quantity)} ${row.unit}` })),
  }
};
const quantity: Field & Column = { key: "quantity", label: "Jumlah", type: "quantity", format: "quantity", required: true, min: 0.001 };
const unitPrice: Field = { key: "unit_price", label: "Harga satuan", type: "money", required: true };
const lineColumns: Column[] = [
  { key: "sku", label: "SKU" }, { key: "name", label: "Barang" }, { key: "unit", label: "Satuan" },
];

const requester: Column = { key: "requested_for_employee_name", label: "Karyawan pemohon" };

const purchaseOrders: ApiModule = {
  endpoint: "purchase-orders",
  title: "Purchase Order",
  description: "Buat draft, ajukan persetujuan, dan catat pengiriman ke supplier.",
  date: "order_date",
  status: "status",
  loadDetail: true,
  columns: [
    { key: "po_number", label: "No. PO" }, { key: "supplier_name_snapshot", label: "Supplier" },
    { key: "order_date", label: "Tanggal", format: "date" }, { key: "total_amount", label: "Total", format: "money" }, purchaseOrderStatus,
    { key: "cancellation.status", label: "Pembatalan", format: "status" },
  ],
  details: [
    requester, { key: "requested_for_department_name", label: "Departemen pemohon" },
    { key: "company_snapshot.name", label: "PT penerbit" }, { key: "supplier_address", label: "Alamat supplier" },
    { key: "expected_date", label: "Perkiraan datang", format: "date" }, notes,
    { key: "subtotal", label: "Subtotal", format: "money" },
    { key: "discount_total", label: "Diskon", format: "money" },
    { key: "tax_addition_total", label: "Pajak tambahan", format: "money" },
    { key: "tax_withholding_total", label: "Potongan pajak", format: "money" },
  ],
  groups: [
    { key: "items", title: "Rincian barang", columns: [...lineColumns, quantity, { key: unitPrice.key, label: unitPrice.label, format: "money" }, notes] },
    {
      key: "approvals", title: "Tahapan persetujuan", columns: [
        { key: "decided_by_name", label: "Nama pemeriksa" }, status,
        { key: "decided_at", label: "Waktu", format: "datetime" }, { key: "rejection_reason", label: "Alasan" },
      ]
    },
  ],
  fields: [
    { key: "supplier_id", label: "Supplier", type: "id", required: true, source: suppliers },
    { key: "requested_for_employee_name", label: "Karyawan pemohon", required: true, maxLength: 200 },
    { key: "requested_for_department_name", label: "Departemen pemohon", required: true, maxLength: 200 },
    { key: "order_date", label: "Tanggal pemesanan", type: "date", required: true, initial: workspaceToday },
    { key: "expected_date", label: "Perkiraan datang", type: "date" },
    {
      key: "tax_rate_ids", label: "Pajak yang berlaku", type: "multiple",
      from: row => records(row, "taxes").map(tax => String(tax.tax_rate_id)),
      source: {
        path: values => values.order_date ? "taxes/options?date=" + encodeURIComponent(String(values.order_date)) : null,
        options: rows => rows.map(row => ({
          value: String(row.id),
          label: row.label + " · " + formatEffectiveTaxRate(row.rate_percent, row.taxable_base_factor),
        })),
      },
    },
    notesField,
  ],
  lines: { fields: [itemField, quantity, unitPrice, lineNotes], limit: 100 },
  mutations: { create: "po.create", edit: "po.update", remove: "po.update" },
  edit: row => draft(row) && !cancellationPending(row),
  remove: row => !cancellationPending(row) && ["draft", "rejected", "cancelled"].includes(String(row.status)),
  operations: row => {
    if (cancellationPending(row)) return [];
    const actions: Operation[] = [];
    if (row.status === "draft") actions.push({ label: "Ajukan persetujuan", suffix: "submit", permission: "po.submit" });
    if (row.status === "approved") actions.push({ label: "Catat pengiriman ke supplier", suffix: "send", permission: "po.send" });
    if (row.status === "sent") actions.push({ label: "Konfirmasi penerimaan supplier", suffix: "supplier-confirm", permission: "po.supplier-confirm" });
    if (["draft", "pending_approval", "approved"].includes(String(row.status))) {
      actions.push({ label: "Ajukan pembatalan", suffix: "cancel", reason: true, permission: "po.update" });
    }
    return actions;
  },
  print: { label: "Surat PO", available: row => Boolean(row.po_number) },
};

export const apiModules: Record<string, ApiModule> = {
  "tax-types": {
    endpoint: "tax-types", title: "Jenis Pajak", description: "Kelola jenis pajak tambahan dan potongan.",
    mutations: manage("taxes.manage"), date: "created_at", status: "is_active",
    columns: [code, name, { key: "direction", label: "Jenis", format: "status" }, active],
    details: [{ key: "description", label: "Deskripsi" }],
    fields: [codeField, nameField, {
      key: "direction", label: "Jenis", required: true, choices: [
        { value: "addition", label: "Pajak tambahan" }, { value: "withholding", label: "Pajak potongan" },
      ]
    }, { key: "description", label: "Deskripsi", type: "textarea", maxLength: 5000 }, activeField],
    edit: always, remove: always,
  },
  "tax-rates": {
    endpoint: "tax-rates", title: "Tarif Pajak", description: "Kelola tarif pajak untuk purchase order.",
    mutations: manage("taxes.manage"), date: "created_at", status: "is_active",
    columns: [{ key: "label", label: "Tarif" }, { key: "tax_type.name", label: "Jenis pajak" },
    { key: "rate_percent", label: "Tarif efektif", format: "effective-tax-rate" }, active],
    fields: [{ key: "tax_type_id", label: "Jenis pajak", type: "id", required: true, createOnly: true, source: options("tax-types?is_active=1", "code") },
    { key: "label", label: "Nama tarif", required: true, maxLength: 160 },
    { key: "rate_percent", label: "Tarif nominal (%)", required: true, initial: "0" },
    { key: "taxable_base_factor", label: "Faktor dasar pajak", required: true, initial: "1" }, activeField],
    edit: always, remove: always,
  },
  invoices: {
    endpoint: "invoices", title: "Tagihan Supplier", description: "Catat tagihan dan pantau pelunasan dari pembayaran yang diverifikasi.",
    mutations: manage("invoices.manage"), date: "invoice_date", status: "status", loadDetail: true,
    columns: [{ key: "invoice_number", label: "No. Tagihan" }, { key: "supplier_name", label: "Supplier" },
    { key: "total_amount", label: "Total tagihan", format: "money" }, { key: "paid_amount", label: "Dibayar", format: "money" }, status],
    details: [{ key: "po_number", label: "No. PO" }, { key: "invoice_date", label: "Tanggal", format: "date" },
    { key: "due_date", label: "Jatuh tempo", format: "date" }, { key: "pending_amount", label: "Menunggu verifikasi", format: "money" },
    { key: "remaining_amount", label: "Sisa tagihan", format: "money" }, notes],
    fields: [{ key: "invoice_number", label: "No. Tagihan", required: true, maxLength: 100 },
    { key: "supplier_id", label: "Supplier", type: "id", required: true, source: suppliers },
    {
      key: "purchase_order_id", label: "Purchase Order (opsional)", type: "id", source: {
        path: values => values.supplier_id ? "purchase-orders?view=summary&supplier_id=" + values.supplier_id : null,
        options: rows => rows.filter(row => !["rejected", "cancelled"].includes(String(row.status))).map(row => ({ value: String(row.id), label: String(row.po_number) })),
      }
    }, { key: "invoice_date", label: "Tanggal tagihan", type: "date", required: true, initial: workspaceToday },
    { key: "due_date", label: "Jatuh tempo", type: "date" },
    { key: "total_amount", label: "Total tagihan", type: "money", min: 0.01, required: true }, notesField],
    edit: always, remove: row => row.can_delete === true,
  },
  payments: {
    endpoint: "payments", title: "Pembayaran", description: "Catat pembayaran tagihan dan verifikasi penerimaannya.",
    mutations: manage("payments.manage"), date: "payment_date", status: "status", loadDetail: true,
    columns: [{ key: "payment_number", label: "No. Pembayaran" }, { key: "invoice_number", label: "Tagihan" },
    { key: "supplier_name", label: "Supplier" }, { key: "amount", label: "Nominal", format: "money" }, status],
    details: [{ key: "payment_date", label: "Tanggal pembayaran", format: "date" }, { key: "po_number", label: "No. PO" },
    { key: "reference", label: "Referensi" }, notes, { key: "verified_at", label: "Diputuskan", format: "datetime" }, { key: "rejection_reason", label: "Alasan penolakan" }],
    fields: [{
      key: "invoice_id", label: "Tagihan", type: "id", required: true, createOnly: true, source: {
        path: "invoices", options: rows => rows.filter(row => Number(row.available_amount) > 0)
          .map(row => ({ value: String(row.id), label: row.invoice_number + " · " + row.supplier_name + " · sisa " + row.available_amount })),
      }
    }, { key: "payment_date", label: "Tanggal pembayaran", type: "date", required: true, initial: workspaceToday },
    { key: "amount", label: "Nominal", type: "money", min: 0.01, required: true },
    { key: "reference", label: "Referensi transfer", maxLength: 150 }, notesField],
    edit: row => row.status === "pending_verification", remove: row => row.status === "pending_verification",
    operations: row => row.status === "pending_verification" ? [
      { label: "Verifikasi pembayaran", suffix: "verify", permission: "payments.verify" },
      { label: "Tolak pembayaran", suffix: "reject", reason: true, permission: "payments.verify" },
    ] : [],
  },
  receipts: {
    endpoint: "documents", title: "Kuitansi & Dokumen", description: "Simpan berkas privat dan catat pengiriman, penerimaan, serta verifikasi dokumen.",
    mutations: manage("documents.manage"), date: "document_date", status: "status", loadDetail: true,
    columns: [{ key: "document_number", label: "No. Dokumen" }, { key: "document_type", label: "Jenis dokumen" },
    { key: "supplier_name", label: "Supplier" }, { key: "document_date", label: "Tanggal", format: "date" }, status],
    details: [{ key: "po_number", label: "No. PO" }, { key: "file_name", label: "Berkas" }, notes,
    { key: "sent_at", label: "Dikirim", format: "datetime" }, { key: "received_at", label: "Diterima", format: "datetime" },
    { key: "verified_at", label: "Diverifikasi", format: "datetime" }],
    fields: [{ key: "document_type", label: "Jenis dokumen", required: true, maxLength: 150 },
    { key: "supplier_id", label: "Supplier", type: "id", required: true, source: suppliers },
    {
      key: "purchase_order_id", label: "Purchase Order (opsional)", type: "id", source: {
        path: values => values.supplier_id ? "purchase-orders?view=summary&supplier_id=" + values.supplier_id : null,
        options: rows => rows.map(row => ({ value: String(row.id), label: String(row.po_number) })),
      }
    }, { key: "document_date", label: "Tanggal dokumen", type: "date", required: true, initial: workspaceToday },
    { key: "file", label: "Berkas", type: "file", accept: ".pdf,.png,.jpg,.jpeg,.webp", omitEmpty: true }, notesField],
    edit: row => ["not_uploaded", "uploaded"].includes(String(row.status)), remove: row => ["not_uploaded", "uploaded"].includes(String(row.status)),
    operations: row => row.status === "uploaded" ? [{ label: "Kirim dokumen", suffix: "send", permission: "documents.send" }]
      : row.status === "sent" ? [{ label: "Catat penerimaan dokumen", suffix: "receive", permission: "documents.receive" }]
        : row.status === "received" ? [{ label: "Verifikasi dokumen", suffix: "verify", permission: "documents.verify" }] : [],
  },
  suppliers: {
    endpoint: "suppliers", title: "Supplier", description: "Kelola mitra pengadaan dan informasi kontaknya.",
    mutations: { create: "suppliers.create", edit: "suppliers.update", remove: "suppliers.delete" },
    columns: [code, name, { key: "contact_person", label: "Kontak" }, email, active], date: "created_at", status: "is_active",
    details: [{ key: "phone", label: "Telepon" }, { key: "address", label: "Alamat" }, notes],
    fields: [codeField, nameField, { key: "contact_person", label: "Kontak", maxLength: 150 },
      { key: "phone", label: "Telepon", maxLength: 35 }, emailField, { key: "address", label: "Alamat", type: "textarea", maxLength: 5000 }, notesField, activeField],
    edit: always, remove: always,
  },
  categories: {
    endpoint: "categories", title: "Kategori Produk", description: "Kelola kategori yang dapat dipilih saat menambah atau mengedit barang.",
    mutations: manage("categories.manage"),
    columns: [code, name, { key: "description", label: "Deskripsi" }, active], date: "created_at", status: "is_active",
    fields: [codeField, nameField, { key: "description", label: "Deskripsi", type: "textarea", maxLength: 5000 }, activeField],
    edit: always, remove: always,
  },
  departments: {
    endpoint: "departments", title: "Departemen", description: "Kelola departemen yang digunakan pada data karyawan dan PO.",
    mutations: manage("departments.manage"),
    columns: [code, name, active], date: "created_at", status: "is_active",
    fields: [codeField, nameField, activeField], edit: always, remove: always,
  },
  employees: {
    endpoint: "employees", title: "Karyawan", description: "Kelola data karyawan dan departemennya.",
    mutations: manage("employees.manage"),
    columns: [{ key: "employee_number", label: "Nomor karyawan" }, name, { key: "department.name", label: "Departemen" }, email, active],
    date: "created_at", status: "is_active",
    fields: [
      { key: "employee_number", label: "Nomor karyawan", required: true, maxLength: 60 }, { ...nameField, maxLength: 160 },
      { key: "department_id", from: "department.id", label: "Departemen", type: "id", required: true, source: departments }, emailField,
      activeField,
    ],
    edit: always, remove: always,
  },
  items: {
    endpoint: "items", title: "Stok Barang", description: "Kelola master barang, pantau saldo, dan catat penyesuaian stok.",
    mutations: { ...manage("items.manage"), create: canCreateStockItem }, adminEditAndRemoveOnly: true,
    columns: [{ key: "sku", label: "SKU" }, name, specification, { key: "asset_holders", label: "PIC / Pemegang aset" }, { key: "item_type", label: "Jenis barang", format: "status" }, { key: "category.name", label: "Kategori produk" },
    { key: "stock_quantity", label: "Stok tersedia", format: "quantity" }, { key: "total_stock_quantity", label: "Total seluruh PT", format: "quantity" }, { key: "minimum_stock", label: "Stok minimum", format: "quantity" },
    { key: "maximum_stock", label: "Stok maksimum", format: "quantity" }, { key: "unit", label: "Satuan" },
    { key: "reference_price", label: "Harga acuan", format: "money" }, { key: "last_purchase_price", label: "Harga terakhir", format: "money" },
    { key: "stock_level", label: "Ketersediaan", format: "status" }, active],
    listColumns: ["sku", "name", "specification", "asset_holders", "item_type", "category.name", "stock_quantity", "unit", "minimum_stock", "stock_level", "is_active"],
    date: "created_at", status: "stock_level",
    details: [{ key: "id", label: "ID barang" }, { key: "unallocated_quantity", label: "Stok lama belum dipetakan", format: "quantity" }], loadDetail: true,
    groups: [
      { key: "company_balances", title: "Saldo per PT", columns: [{ key: "company_name", label: "PT" }, { key: "quantity", label: "Stok tersedia", format: "quantity" }] },
      { key: "asset_holders", title: "PIC / Pemegang aset yang digunakan", columns: [{ key: "holder_name", label: "PIC" }, { key: "company_name", label: "PT" }, { key: "quantity", label: "Unit digunakan", format: "quantity" }] },
    ],
    fields: [{ key: "sku", label: "Kode barang (opsional)" }, { ...nameField, maxLength: 200 },
    { ...specification, type: "textarea", maxLength: 2000 },
    { key: "category_id", from: "category.id", label: "Kategori produk", type: "id", required: true, source: categories },
    {
      key: "item_type", label: "Jenis barang", required: true, initial: "consumable", choices: [
        { value: "consumable", label: "Barang Habis Pakai" }, { value: "office_asset", label: "Aset Kantor" },
      ]
    },
    { key: "unit", label: "Satuan", required: true, initial: "pcs", choices: ITEM_UNITS.map(unit => ({ value: unit, label: unit })) },
    { key: "minimum_stock", label: "Stok minimum", type: "quantity", required: true, initial: "0" },
    { key: "maximum_stock", label: "Stok maksimum (opsional)", type: "quantity" },
    { key: "reference_price", label: "Harga acuan per satuan (Rp)", type: "money" }, activeField],
    edit: always, remove: always,
    operations: row => [
      { label: "Sesuaikan stok PT", suffix: "stock-adjustments", adjustment: true, permission: "inventory.adjust" },
      ...(Number(row.unallocated_quantity) > 0 ? [{ label: "Petakan stok lama", reconcile: true, permission: "inventory.reconcile" }] : []),
    ],
  },
  "purchase-orders": purchaseOrders,
  approvals: {
    ...purchaseOrders,
    listEndpoint: "purchase-orders/approvals",
    title: "Persetujuan PO",
    description: "Periksa dan putuskan PO pada tahap HR atau GM sesuai hak akses.",
    columns: [...purchaseOrders.columns, requester],
    details: purchaseOrders.details?.filter(column => column.key !== requester.key),
    fields: undefined, edit: undefined, remove: undefined, mutations: undefined,
    statusValue: row => cancellationPending(row) ? "pending_approval" : String(row.status),
    operations: (row, user) => {
      if (cancellationPending(row)) {
        if (!user.roles.includes("hr") || get(row, "cancellation.requested_by") === user.id) return [];
        const prefix = "cancellations/" + get(row, "cancellation.id");
        return [
          { label: "Setujui pembatalan", variant: "success", suffix: prefix + "/approve", permission: "po.approve.hr" },
          { label: "Tolak pembatalan", variant: "danger", suffix: prefix + "/reject", reason: true, permission: "po.reject.hr" },
        ];
      }
      if (row.status !== "pending_approval" || row.created_by === user.id) return [];
      const approvals = records(row, "approvals");
      const next = approvals.find(step => step.status === "pending");
      if (!next || !["hr", "general_manager"].includes(String(next.step))) return [];
      if (!user.roles.includes("super_admin") && !user.roles.includes(String(next.step))) return [];
      const step = next.step === "general_manager" ? "gm" : "hr";
      if (step === "gm" && approvals.some(approval => approval.step === "hr" && approval.decided_by === user.id)) return [];
      const prefix = "approvals/" + step;
      return [
        { label: "Setuju", variant: "success", suffix: prefix + "/approve", permission: "po.approve." + step },
        { label: "Tolak", variant: "danger", suffix: prefix + "/reject", reason: true, permission: "po.reject." + step },
      ];
    },
  },
  orders: {
    endpoint: "orders", title: "Order Management", description: "Pantau order yang terbentuk setelah PO disetujui.",
    columns: [{ key: "purchase_order.po_number", label: "No. PO" }, { key: "purchase_order.supplier_name", label: "Supplier" },
    { key: "purchase_order.total_amount", label: "Total", format: "money" }, { key: "created_at", label: "Dibuat", format: "date" }, orderStatus,
    { key: "purchase_order.invoice_upload_status", label: "Invoice", format: "status" }],
    date: "created_at", status: "status",
    loadDetail: true,
    details: [{ key: "confirmed_at", label: "Dikonfirmasi supplier", format: "datetime" }, { key: "completed_at", label: "Barang selesai diterima", format: "datetime" },
    { key: "purchase_order.invoice_file_name", label: "Berkas invoice" }],
    groups: [{
      key: "receiving_progress.items", title: "Progres penerimaan", columns: [...lineColumns,
      { key: "ordered_quantity", label: "Dipesan", format: "quantity" }, { key: "usable_received_quantity", label: "Diterima baik", format: "quantity" }, { key: "remaining_quantity", label: "Sisa", format: "quantity" }]
    }],
  },
  "goods-receipts": {
    endpoint: "goods-receipts", title: "Penerimaan Barang", description: "Simpan barang yang diterima untuk langsung menambah stok PT tujuan.",
    mutations: { create: "grn.create", edit: "grn.create" }, loadDetail: true,
    columns: [{ key: "grn_number", label: "No. Penerimaan" }, { key: "po_number", label: "No. PO" },
    { key: "received_date", label: "Tanggal terima", format: "date" }, status],
    date: "received_date", status: "status", details: [notes, { key: "confirmed_at", label: "Dikonfirmasi", format: "datetime" }],
    groups: [{
      key: "items", title: "Rincian barang", columns: [...lineColumns,
      { key: "qty_received", label: "Diterima", format: "quantity" }, { key: "qty_damaged", label: "Rusak", format: "quantity" }, notes]
    }],
    fields: [
      {
        key: "purchase_order_id", label: "Purchase Order", type: "id", required: true, createOnly: true, resetLines: true, source: {
          path: "goods-receipts/purchase-orders",
          options: rows => rows.map(row => ({ value: String(row.id), label: row.po_number + " · " + (row.supplier_name_snapshot ?? row.supplier_name ?? "Supplier") })),
        }
      },
      { key: "company_id", label: "PT tujuan penerimaan", type: "id", required: true, source: inventoryCompanies },
      { key: "received_date", label: "Tanggal penerimaan", type: "date", required: true, initial: workspaceToday }, notesField,
    ],
    lines: {
      limit: 100, fields: [
        {
          key: "purchase_order_item_id", label: "Barang pada PO", type: "id", required: true, source: {
            single: true,
            path: (values, row) => {
              const id = row?.purchase_order_id ?? values.purchase_order_id;
              return /^[1-9][0-9]*$/.test(String(id)) ? "goods-receipts/purchase-orders/" + id : null;
            },
            options: rows => records(rows[0], "items").filter(line => Number(line.remaining_quantity) > 0).map(line => ({ value: String(line.id), label: line.sku + " · " + line.name + " · sisa " + formatQuantity(line.remaining_quantity) + " " + line.unit })),
          }
        },
        { key: "qty_received", label: "Total diterima (termasuk rusak)", type: "quantity", required: true, min: 0.001 },
        { key: "qty_damaged", label: "Jumlah rusak", type: "quantity", required: true, initial: "0" }, lineNotes,
      ]
    },
    edit: pending,
    operations: () => [],
  },
  distributions: {
    endpoint: "distributions", title: "Distribusi Barang", description: "Simpan distribusi untuk langsung menyerahkan barang dan memperbarui stok PT asal.",
    mutations: { create: "distribution.create" },
    loadDetail: true,
    columns: [{ key: "distribution_number", label: "No. Distribusi" }, { key: "transaction_number", label: "No. Transaksi" }, { key: "recipient_name", label: "Penerima" },
    { key: "requested_at", label: "Tanggal distribusi", format: "date" }, status],
    date: "requested_at", status: "status",
    details: [{ key: "company.name", label: "PT asal" }, { key: "purpose", label: "Keperluan" }, { key: "sent_at", label: "Diserahkan", format: "datetime" }],
    fields: [
      { key: "company_id", label: "PT asal distribusi", type: "id", required: true, source: inventoryCompanies, resetLines: true },
      { key: "transaction_number", label: "No. Transaksi", maxLength: 100 },
      { key: "recipient_name", label: "Nama penerima", required: true, maxLength: 200 },
      { key: "purpose", label: "Keperluan", type: "textarea", required: true, maxLength: 5000 },
    ],
    lines: { limit: 50, fields: [companyItemField, quantity, assetUnits, lineNotes] },
    groups: [{ key: "items", title: "Rincian barang", columns: [...lineColumns, quantity, notes] }],
    print: { label: "Surat Jalan", available: row => ["preparing", "sent", "completed", "received_by_employee"].includes(String(row.status)) },
    operations: row => {
      if (row.company_id == null && ["requested", "approved", "preparing"].includes(String(row.status))) {
        return [{ label: "Pilih PT asal", suffix: "location", location: true, permission: "distribution.send" }];
      }
      switch (row.status) {
        case "requested":
        case "approved":
        case "preparing":
        case "sent": return [{ label: "Distribusikan", suffix: "send", permission: "distribution.send" }];
        default: return [];
      }
    },
  },
  "stock-movements": {
    endpoint: "stock-movements", title: "Mutasi Stok", description: "Riwayat penerimaan, distribusi, dan penyesuaian stok yang tercatat di Laravel.",
    columns: [{ key: "created_at", label: "Waktu", format: "datetime" }, { key: "item.sku", label: "SKU" }, { key: "item.name", label: "Barang" },
    { key: "company.name", label: "PT" },
    { key: "movement_type", label: "Jenis mutasi", format: "status" }, { key: "quantity_change", label: "Perubahan", format: "quantity" },
    { key: "balance_before", label: "Saldo awal", format: "quantity" }, { key: "balance_after", label: "Saldo akhir", format: "quantity" }],
    listColumns: ["created_at", "item.sku", "item.name", "company.name", "movement_type", "quantity_change", "balance_after"],
    details: [{ key: "item.unit", label: "Satuan" }, { key: "reason", label: "Alasan" },
    { key: "from_company.name", label: "PT asal" }, { key: "to_company.name", label: "PT tujuan" },
    { key: "transfer.transfer_number", label: "No. Transfer" }, { key: "actor_name", label: "Petugas" },
    { key: "goods_receipt_item_id", label: "ID baris penerimaan" }, { key: "distribution_item_id", label: "ID baris distribusi" },
    { key: "stock_adjustment_id", label: "ID penyesuaian" }],
    date: "created_at", status: "movement_type",
  },
  "inventory-transfers": {
    endpoint: "inventory-transfers", title: "Transfer Antar-PT", description: "Pindahkan barang antar-PT. Stok tujuan bertambah setelah transfer diterima.",
    mutations: { create: "inventory.transfer.create", edit: "inventory.transfer.create" },
    columns: [{ key: "transfer_number", label: "No. Transfer" }, { key: "from_company.name", label: "PT asal" }, { key: "to_company.name", label: "PT tujuan" }, { key: "transfer_date", label: "Tanggal transfer", format: "date" }, status],
    details: [notes, { key: "sent_at", label: "Dikirim", format: "datetime" }, { key: "received_at", label: "Diterima", format: "datetime" }],
    date: "transfer_date", status: "status", loadDetail: true, edit: draft,
    fields: [
      { key: "from_company_id", label: "PT asal", type: "id", required: true, resetLines: true, source: inventoryCompanies },
      { key: "to_company_id", label: "PT tujuan", type: "id", required: true, source: inventoryCompanies },
      { key: "transfer_date", label: "Tanggal transfer", type: "date", required: true, initial: workspaceToday }, notesField,
    ],
    lines: { limit: 100, fields: [companyItemField, quantity, assetUnits] },
    groups: [
      { key: "items", title: "Barang ditransfer", columns: [{ key: "item.sku", label: "SKU" }, { key: "item.name", label: "Barang" }, { key: "quantity", label: "Jumlah", format: "quantity" }] },
      {
        key: "events", title: "Riwayat transfer", columns: [{ key: "action", label: "Aktivitas", format: "status" }, { key: "created_at", label: "Waktu", format: "datetime" },
        { key: "actor.name", label: "Petugas" }, { key: "from_status", label: "Status sebelumnya", format: "status" }, { key: "to_status", label: "Status berikutnya", format: "status" }]
      },
    ],
    operations: row => row.status === "draft" ? [
      { label: "Kirim transfer", suffix: "send", permission: "inventory.transfer.send" },
      { label: "Batalkan draft", suffix: "cancel", permission: "inventory.transfer.create" },
    ] : row.status === "sent" ? [{ label: "Terima transfer", suffix: "receive", permission: "inventory.transfer.receive" }] : [],
  },
  assets: {
    endpoint: "assets", title: "Aset Kantor", description: "Telusuri lokasi, kondisi, dan pemegang aset. Aset dalam perjalanan tetap tercatat di PT asal hingga diterima.",
    columns: [{ key: "asset_code", label: "Kode aset" }, { key: "item.name", label: "Barang" }, { key: "item.specification", label: "Spesifikasi" }, { key: "company.name", label: "PT lokasi" }, status,
    { key: "holder_name", label: "PIC / Pemegang" }, { key: "condition", label: "Kondisi", format: "status" }],
    details: [{ key: "item.sku", label: "SKU" }, { key: "item.category.name", label: "Kategori produk" }, { key: "serial_number", label: "Serial number" }, { key: "source_type", label: "Dokumen asal" }, { key: "source_id", label: "Referensi dokumen" }],
    date: "created_at", status: "status", loadDetail: true,
    groups: [{
      key: "events", title: "Riwayat aset", columns: [{ key: "action", label: "Aktivitas", format: "status" }, { key: "created_at", label: "Waktu", format: "datetime" },
      { key: "from_holder", label: "Pemegang sebelumnya" }, { key: "to_holder", label: "Pemegang berikutnya" },
      { key: "from_company.name", label: "PT asal" }, { key: "to_company.name", label: "PT tujuan" }, { key: "actor.name", label: "Petugas" }, { key: "reason", label: "Alasan" }]
    }],
    operations: row => [
      ...(row.status === "available" ? [{ label: "Tugaskan aset", suffix: "assign", permission: "assets.manage", assetAction: "assign" as const }] : []),
      ...(row.status === "in_use" ? [
        { label: "Kembalikan aset", suffix: "return", permission: "assets.manage", assetAction: "return" as const },
        { label: "Ganti pemegang", suffix: "reassign", permission: "assets.manage", assetAction: "reassign" as const },
      ] : []),
      ...(["available", "damaged"].includes(String(row.status)) ? [{ label: "Periksa kondisi", suffix: "condition", permission: "assets.manage", assetAction: "condition" as const }] : []),
    ],
  },
};
